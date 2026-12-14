<?php
declare(strict_types=1);
/*
 * IT-RT4-RTB-DB-GUARD: the ONE way the rtB child processes (tests/rtB_lib.php, tests/support/rtB_runner.php) open the scratch database.
 * It goes through rivetitTestRequirePrivateDb() like dsF_db(), so a child can never fall back to the host's own MariaDB socket, and it
 * reads the same variable names (RIVETIT_TEST_DB_SOCK, _HOST, _PORT; the old RIVETIT_TEST_DB_SOCKET is still accepted).
 */
require_once __DIR__ . '/test_db_guard.php';

/** The unix socket the tests were pointed at ('' when none was named). */
function rtB_db_socket(): string
{
    return (string) (getenv('RIVETIT_TEST_DB_SOCK') ?: getenv('RIVETIT_TEST_DB_SOCKET') ?: ini_get('mysqli.default_socket'));
}

/** Open the scratch DB or exit(2): the name must contain "scratch" and the server must be a private one. */
function rtB_open_db(): \mysqli
{
    $n = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!preg_match('/scratch/i', $n)) {
        fwrite(STDERR, "Refusing: not a scratch DB\n");
        exit(2);
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    $host = (string) getenv('RIVETIT_TEST_DB_HOST');
    $port = (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306);
    $sock = rtB_db_socket();
    rivetitTestRequirePrivateDb($host, $sock, $host !== '' ? $port : null);
    $db = $host !== ''
        ? new mysqli($host, (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n, $port)
        : new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n, 0, $sock !== '' ? $sock : null);
    if ($db->connect_errno) {
        fwrite(STDERR, "connect failed\n");
        exit(2);
    }

    return $db;
}
