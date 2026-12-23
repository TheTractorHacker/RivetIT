<?php
/*
 * RivetIT needs MariaDB 10.6 or newer: db.sql aside, the database updates use statements MySQL does not have (ADD COLUMN IF NOT EXISTS
 * and others), so on MySQL an update would stop half way, and an install could never be updated. Setup, install.sh and every way an
 * update starts refuse before anything changes. No dependencies: setup and the old-PHP checks load it early.
 */

const DB_ENGINE_HEADLINE = 'RivetIT needs MariaDB';

/** '' for MariaDB (or when there is nothing to judge), otherwise why this server is refused. $version is what SELECT VERSION() returns. */
function dbEngineProblemText(string $version): string
{
    // MariaDB names itself in the version, also in the form old clients need ("5.5.5-10.11.6-MariaDB")
    if ($version === '' || stripos($version, 'mariadb') !== false) {
        return '';
    }
    $version = (string) preg_replace('/[^A-Za-z0-9 ._+~()-]/', '?', substr($version, 0, 60));

    return DB_ENGINE_HEADLINE . " 10.6 or newer. This database server is not MariaDB (it reports \"$version\"), and RivetIT's database updates do not run on it.\n"
        . 'How to move to MariaDB: docs/DEPLOYMENT.md, "RivetIT needs MariaDB".';
}

/**
 * Asked with a query, not mysqli's server_info: that is the greeting of whatever the connection goes to first, and a proxy has its own.
 * A server that cannot be asked is not refused here (the next statement fails with its own reason).
 */
function dbEngineProblem(mysqli $db): string
{
    try {
        $r = mysqli_query($db, 'SELECT VERSION()');
        $version = (string) ($r ? (mysqli_fetch_row($r)[0] ?? '') : '');
    } catch (\Throwable) {
        return '';
    }

    return dbEngineProblemText($version);
}
