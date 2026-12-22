<?php

declare(strict_types=1);

/*
 * RivetIT - which database setup and a restore may overwrite. The bash counterpart is restore_guard.sh.
 */

/** Marks a database whose setup has started; replaced by the installation's own mark when it completes. */
const RIVET_DATABASE_SETUP_MARK = 'rivetit-setup';

/** The database comment by which an installation knows its own database (same value as restore_database_mark() in restore_guard.sh). */
function rivetDatabaseMark(string $installationId, string $database): string
{
    return 'rivetit:' . substr(hash('sha256', "rivetit-database-v1|$installationId|$database"), 0, 32);
}

/** The first column of the first row, or null when the query fails. */
function rivetDatabaseValue(mysqli $db, string $sql): ?string
{
    try {
        $result = $db->query($sql);
        $row = $result instanceof mysqli_result ? $result->fetch_row() : null;

        return $row ? (string) $row[0] : null;
    } catch (mysqli_sql_exception $e) {
        return null;
    }
}

/** A database of the server itself: never a restore target, whatever name was typed. */
function rivetDatabaseIsSystem(string $database): bool
{
    return in_array(strtolower($database), ['mysql', 'sys', 'information_schema', 'performance_schema'], true);
}

/**
 * True when the connected database may be overwritten without asking: it holds nothing, or it carries this installation's mark (or the mark
 * of a setup that did not finish). A database of the server itself, or one that cannot be read, never.
 */
function rivetDatabaseIsOwnOrEmpty(mysqli $db, string $installationId): bool
{
    $name = (string) rivetDatabaseValue($db, 'SELECT DATABASE()');
    if ($name === '' || rivetDatabaseIsSystem($name)) {
        return false;
    }
    $objects = rivetDatabaseValue($db, 'SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE())'
        . ' + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE())'
        . ' + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = DATABASE())');
    if ($objects === '0') {
        return true;
    }
    $comment = (string) rivetDatabaseValue($db, 'SELECT schema_comment FROM information_schema.schemata WHERE schema_name = DATABASE()');

    return $objects !== null && ($comment === RIVET_DATABASE_SETUP_MARK || ($installationId !== '' && $comment === rivetDatabaseMark($installationId, $name)));
}

/** Writes the mark on the connected database; a server without database comments (MySQL) is left unmarked. */
function rivetDatabaseSetMark(mysqli $db, string $mark): void
{
    $name = (string) rivetDatabaseValue($db, 'SELECT DATABASE()');
    try {
        $db->query('ALTER DATABASE `' . str_replace('`', '``', $name) . "` COMMENT = '" . $db->real_escape_string($mark) . "'");
    } catch (mysqli_sql_exception $e) {
        error_log('Could not mark the database: ' . $e->getMessage());
    }
}

/** Marks the connected database as this installation's when it carries no mark at all (an installation set up before marks were written). */
function rivetDatabaseAdopt(mysqli $db, string $installationId): void
{
    $name = (string) rivetDatabaseValue($db, 'SELECT DATABASE()');
    if ($installationId === '' || $name === '' || rivetDatabaseIsSystem($name)) {
        return;
    }
    if (rivetDatabaseValue($db, 'SELECT schema_comment FROM information_schema.schemata WHERE schema_name = DATABASE()') === '') {
        rivetDatabaseSetMark($db, rivetDatabaseMark($installationId, $name));
    }
}
