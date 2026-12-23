<?php

declare(strict_types=1);

namespace ITFlow\Core\Adapter\Database;

use RivetCore\Database\DatabaseException;
use RivetCore\Database\DatabaseInterface;
use RivetCore\Database\ExecutionResult;

// This adapter loads on every page, also between an update's new code and its new packages: an older RivetCore has no such interface, and
// naming it directly would be a fatal error there (the page that finishes the update could not open).
if (interface_exists(\RivetCore\Database\TransactionAwareInterface::class)) {
    interface CoreTransactionAware extends \RivetCore\Database\TransactionAwareInterface
    {
    }
} else {
    interface CoreTransactionAware
    {
    }
}

/**
 * RivetIT's DatabaseInterface implementation over the application's existing mysqli connection.
 * Reuses the connection from includes/db.php; never opens a second one. Keep behaviour identical to RivetMSP's adapter.
 *
 * TransactionAwareInterface: Core's audit writer and its RMM module hold separate adapters on one connection, and RivetIT also opens
 * transactions directly on mysqli. Without the true answer Core cannot tell that the database ended a transaction, and its own probe
 * (a nested transaction()) would commit the caller's work.
 */
final class MysqliDatabaseAdapter implements DatabaseInterface, CoreTransactionAware
{
    /** @var \WeakMap<\mysqli,true>|null connections with a transaction opened by transaction(), shared by every adapter */
    private static ?\WeakMap $open = null;

    public function __construct(private \mysqli $mysqli)
    {
    }

    public function inTransaction(): ?bool
    {
        if (isset(self::$open[$this->mysqli])) {
            return true;
        }
        // accepted outside a transaction, refused with error 1568 inside one (also one opened directly on mysqli)
        try {
            if ($this->mysqli->query('SET TRANSACTION READ WRITE') !== false) {
                return false;
            }
        } catch (\mysqli_sql_exception $e) {
            return (int) $e->getCode() === 1568 ? true : null;
        }

        return $this->mysqli->errno === 1568 ? true : null;
    }

    /** The connection this adapter runs on, for edition code that must write on the same one (same transaction). */
    public function connection(): \mysqli
    {
        return $this->mysqli;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        [$rows] = $this->run($sql, $params);

        return $rows[0] ?? null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        [$rows] = $this->run($sql, $params);

        return $rows;
    }

    public function execute(string $sql, array $params = []): ExecutionResult
    {
        [, $result] = $this->run($sql, $params);

        return $result;
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->inTransaction() === true) {
            // Nested call joins the outer transaction; no savepoints. A BEGIN here would commit what the caller has written.
            return $callback();
        }

        self::$open ??= new \WeakMap();
        $this->guard(fn () => $this->mysqli->begin_transaction());
        self::$open[$this->mysqli] = true;
        try {
            $value = $callback();
            $this->guard(fn () => $this->mysqli->commit());

            return $value;
        } catch (\Throwable $e) {
            try {
                $this->mysqli->rollback();
            } catch (\Throwable) {
                // keep the original failure
            }
            throw $e;
        } finally {
            unset(self::$open[$this->mysqli]);
        }
    }

    /** @return array{0: list<array<string,mixed>>, 1: ExecutionResult} */
    private function run(string $sql, array $params): array
    {
        try {
            $stmt = $this->mysqli->prepare($sql);
            if ($stmt === false) {
                throw new DatabaseException('Prepare failed: ' . $this->mysqli->error, (int) $this->mysqli->errno);
            }
            try {
                if ($params !== []) {
                    $values = array_values($params);
                    $types = '';
                    foreach ($values as $i => $v) {
                        if (is_bool($v)) {
                            $values[$i] = (int) $v;
                            $types .= 'i';
                        } elseif (is_int($v)) {
                            $types .= 'i';
                        } elseif (is_float($v)) {
                            $types .= 'd';
                        } elseif ($v === null || is_string($v)) {
                            $types .= 's';
                        } else {
                            throw new \InvalidArgumentException('Unsupported parameter type: ' . get_debug_type($v));
                        }
                    }
                    $stmt->bind_param($types, ...$values);
                }
                if (!$stmt->execute()) {
                    throw new DatabaseException('Execute failed: ' . $stmt->error, (int) $stmt->errno);
                }
                $result = $stmt->get_result();
                $rows = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
                $insertId = $stmt->insert_id > 0 ? (int) $stmt->insert_id : null;
                $affected = $result === false ? max(0, (int) $stmt->affected_rows) : count($rows);

                return [$rows, new ExecutionResult($affected, $insertId)];
            } finally {
                $stmt->close();
            }
        } catch (DatabaseException | \InvalidArgumentException $e) {
            throw $e;
        } catch (\mysqli_sql_exception $e) {
            throw new DatabaseException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    private function guard(callable $fn): void
    {
        try {
            if ($fn() === false) {
                throw new DatabaseException('Transaction control failed: ' . $this->mysqli->error);
            }
        } catch (\mysqli_sql_exception $e) {
            throw new DatabaseException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }
}
