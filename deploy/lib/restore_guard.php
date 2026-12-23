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
 * Lower-case names of the tables, views and routines the application under $root can create: db.sql, its own code, the numbered updates and RivetCore.
 *
 * @return array<string,true>
 */
function rivetDatabaseKnownTables(string $root): array
{
    $files = ["$root/db.sql"];
    foreach (['admin', 'agent/includes', 'api/v1', 'includes', 'src', 'vendor/rivet/rivet-core/src'] as $dir) {
        if (!is_dir("$root/$dir")) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
            if (preg_match('/\.(php|sql)$/', $f->getFilename())) {
                $files[] = $f->getPathname();
            }
        }
    }
    $known = [];
    foreach ($files as $file) {
        if (is_file($file) && preg_match_all('/CREATE\b[^;(\'"]{0,200}?\b(?:TABLE|VIEW|PROCEDURE|FUNCTION|EVENT)\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)/i', (string) file_get_contents($file), $m)) {
            foreach ($m[1] as $name) {
                $known[strtolower($name)] = true;
            }
        }
        // RivetCore's reporting views are declared by name in its catalogue, not in a CREATE statement.
        if (is_file($file) && preg_match_all('/[\'"](rpt_[a-z0-9_]+)[\'"]/', (string) file_get_contents($file), $m)) {
            foreach ($m[1] as $name) {
                $known[$name] = true;
            }
        }
    }

    return $known;
}

/**
 * The names in $tables that the application under $root does not create.
 *
 * @param list<string> $tables
 * @return list<string>
 */
function rivetDatabaseUnknownNames(array $tables, string $root): array
{
    $known = rivetDatabaseKnownTables($root);

    return array_values(array_filter($tables, static fn (string $t): bool => $t !== '' && !isset($known[strtolower($t)])));
}

/** @return list<string> the tables, views, routines and events of the connected database that are not this application's */
function rivetDatabaseUnknownTables(mysqli $db, ?string $root = null): array
{
    $names = [];
    $result = $db->query('SELECT table_name AS n FROM information_schema.tables WHERE table_schema = DATABASE()'
        . ' UNION SELECT routine_name FROM information_schema.routines WHERE routine_schema = DATABASE()'
        . ' UNION SELECT event_name FROM information_schema.events WHERE event_schema = DATABASE() ORDER BY n');
    while ($row = $result->fetch_row()) {
        $names[] = (string) $row[0];
    }

    return rivetDatabaseUnknownNames($names, $root ?? dirname(__DIR__, 2));
}

/**
 * True when the connected database may be overwritten without asking: it holds nothing, or it carries this installation's mark (or the mark
 * of a setup that did not finish). A database that holds tables of something else, one of the server itself, or one that cannot be read, never.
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
    if (rivetDatabaseUnknownTables($db) !== []) {
        return false;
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

/**
 * Marks the connected database as this installation's when it carries no mark at all (an installation set up before marks were written). Call
 * only after a database update that succeeded. Only a database with the application's own core tables and nothing foreign is marked.
 */
function rivetDatabaseAdopt(mysqli $db, string $installationId): void
{
    $name = (string) rivetDatabaseValue($db, 'SELECT DATABASE()');
    if ($installationId === '' || $name === '' || rivetDatabaseIsSystem($name)) {
        return;
    }
    $core = rivetDatabaseValue($db, 'SELECT (SELECT COUNT(*) FROM settings WHERE config_current_database_version IS NOT NULL AND config_current_database_version <> \'\') > 0'
        . ' AND (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (\'users\', \'tickets\')) = 2');
    if ($core !== '1' || rivetDatabaseUnknownTables($db) !== []) {
        return;
    }
    if (rivetDatabaseValue($db, 'SELECT schema_comment FROM information_schema.schemata WHERE schema_name = DATABASE()') === '') {
        rivetDatabaseSetMark($db, rivetDatabaseMark($installationId, $name));
    }
}

/** Marks an unmarked database after a database update, and only after one that finished: every step ran and the version is the newest. */
function rivetDatabaseAdoptAfterUpdate(mysqli $db, string $installationId, bool $coreOk, string $version, string $latest): void
{
    if ($coreOk && $version === $latest) {
        rivetDatabaseAdopt($db, $installationId);
    }
}

// restore_guard.sh: table names on standard input, the application folder as argument; prints those that are not the application's.
if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__ && ($argv[1] ?? '') === 'unknown') {
    foreach (rivetDatabaseUnknownNames(preg_split('/\r?\n/', (string) stream_get_contents(STDIN), -1, PREG_SPLIT_NO_EMPTY), (string) ($argv[2] ?? '')) as $name) {
        echo preg_replace('/[^A-Za-z0-9_$-]/', '?', $name), "\n";
    }
}
