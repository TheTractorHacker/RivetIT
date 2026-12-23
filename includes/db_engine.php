<?php
/*
 * RivetIT needs MariaDB 10.6 or newer: db.sql aside, the database updates use statements MySQL does not have (ADD COLUMN IF NOT EXISTS
 * and others), so on MySQL an update would stop half way, and an install could never be updated. Setup, install.sh and every way an
 * update starts refuse before anything changes. No dependencies: setup and the old-PHP checks load it early.
 */

const DB_ENGINE_HEADLINE = 'RivetIT needs MariaDB';

function dbEngineSafe(string $version): string
{
    return (string) preg_replace('/[^A-Za-z0-9 ._+~()-]/', '?', substr($version, 0, 60));
}

/** Why a server that is MySQL is refused. */
function dbEngineProblemText(string $version): string
{
    $version = dbEngineSafe($version);

    return DB_ENGINE_HEADLINE . " 10.6 or newer. This database server is not MariaDB (it reports \"$version\"), and RivetIT's database updates do not run on it.\n"
        . 'How to move to MariaDB: docs/DEPLOYMENT.md, "RivetIT needs MariaDB".';
}

/**
 * 'mariadb', 'mysql' or 'unclear', from what the server answered. The name alone never refuses a server: a proxy or `--version=` can
 * rewrite it. So one of MariaDB's own features is enough to accept, and only a server that answered everything and has none of them is MySQL.
 *
 * @param ?string $executable the answer to the query with MariaDB's executable comment below ("1" on MariaDB, which runs that comment); null when it could not be asked
 * @param ?bool   $aria       whether the server has the variable of MariaDB's own storage engine; null when it could not be asked
 */
function dbEngineKind(string $version, ?string $executable, ?bool $aria): string
{
    if (stripos($version, 'mariadb') !== false || $executable === '1' || $aria === true) {
        return 'mariadb';
    }

    return $version !== '' && $executable === '0' && $aria === false ? 'mysql' : 'unclear';
}

/**
 * '' to go on, otherwise why this server is refused. Asked with queries, not mysqli's server_info: that is the greeting of whatever the
 * connection goes to first, and a proxy has its own. A server it cannot tell about is let through with a line in the error log.
 */
function dbEngineProblem(mysqli $db): string
{
    $ask = static function (string $sql) use ($db): ?array {
        try {
            $r = mysqli_query($db, $sql);

            return $r ? (mysqli_fetch_row($r) ?? []) : null;
        } catch (\Throwable) {
            return null;
        }
    };
    $row = $ask('SELECT VERSION()');
    $version = (string) ($row[0] ?? '');
    if (stripos($version, 'mariadb') !== false) {
        return '';
    }
    $row = $ask('SELECT 0 /*M! +1 */');
    $executable = isset($row[0]) ? (string) $row[0] : null;
    $row = $ask("SHOW VARIABLES LIKE 'aria_block_size'");
    $aria = $row === null ? null : $row !== [];
    $kind = dbEngineKind($version, $executable, $aria);
    if ($kind === 'unclear') {
        error_log('RivetIT needs MariaDB and could not tell whether this database server is one (version "' . dbEngineSafe($version) . '"); going on.');
    }

    return $kind === 'mysql' ? dbEngineProblemText($version) : '';
}
