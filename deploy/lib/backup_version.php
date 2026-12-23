<?php
/**
 * Is a backup's database version supported by the installed code? Reads the dump as text: nothing is imported or executed.
 *
 * Used by deploy/lib/version_check.sh (CLI) and by anything that restores from PHP (require this file).
 *
 *   php backup_version.php <dump.sql> <app-dir>/includes/database_version.php   (installed Core migration ids on stdin, one per line)
 *
 * Prints three lines: verdict (newer|older|same|unknown), the backup's version, what the installed code supports.
 */

/** @return array{db: ?string, core: list<string>} the database version and applied Core migration ids found in the dump */
function backupVersionRead(string $dump): array
{
    $found = ['db' => null, 'core' => []];
    $fh = @fopen($dump, 'r');
    if ($fh === false) {
        return $found;
    }
    $columns = [];         // column names per table, from CREATE TABLE (mysqldump's INSERTs do not name them)
    $creating = null;
    while (($line = fgets($fh)) !== false) {
        if ($creating !== null) {
            if (preg_match('/^\s*`([A-Za-z0-9_]+)`/', $line, $m)) {
                $columns[$creating][] = $m[1];
            } elseif (str_starts_with($line, ')')) {
                $creating = null;
            }
            continue;
        }
        if (preg_match('/^CREATE TABLE `(settings|rivet_core_migrations)`/', $line, $m)) {
            $creating = $m[1];
            $columns[$creating] = [];
            continue;
        }
        if (!preg_match('/^INSERT INTO `(settings|rivet_core_migrations)`(?: \(([^)]*)\))? VALUES/', $line, $m)) {
            continue;
        }
        [$head, $table] = $m;
        $names = isset($m[2]) ? array_map(static fn ($c) => trim($c, " `"), explode(',', $m[2])) : ($columns[$table] ?? []);
        // Newer mariadb-dump puts each row on its own line. Strings never hold a raw newline, so ";" at a line end closes it.
        $statement = $line;
        while (!str_ends_with(rtrim($statement), ';') && ($more = fgets($fh)) !== false) {
            $statement .= $more;
        }
        foreach (backupVersionRows(substr($statement, strlen($head))) as $values) {
            if (count($values) !== count($names)) {
                continue;
            }
            $row = array_combine($names, $values);
            if ($table === 'rivet_core_migrations') {
                if (isset($row['migration_id'])) {
                    $found['core'][] = $row['migration_id'];
                }
            } elseif (($row['company_id'] ?? '1') === '1' && preg_match('/^\d+(\.\d+){1,3}$/', $row['config_current_database_version'] ?? '')) {
                $found['db'] = $row['config_current_database_version'];
            }
        }
    }
    fclose($fh);

    return $found;
}

/** @return list<list<string>> the rows of an INSERT's VALUES list, quotes removed (enough for version numbers and migration ids) */
function backupVersionRows(string $values): array
{
    preg_match_all("/'(?:[^'\\\\]++|\\\\.|'')*+'|[(),;]|[^'(),;\\s]++/s", $values, $m);
    $rows = [];
    $row = [];
    $depth = 0;
    foreach ($m[0] as $token) {
        if ($token === '(') {
            $depth++;
        } elseif ($token === ')') {
            if (--$depth === 0) {
                $rows[] = $row;
                $row = [];
            }
        } elseif ($depth > 0 && $token !== ',') {
            $row[] = $token[0] === "'" ? substr($token, 1, -1) : $token;
        }
    }

    return $rows;
}

/** LATEST_DATABASE_VERSION of includes/database_version.php, read as text (the file is never executed here). */
function backupVersionOfCode(string $file): ?string
{
    return preg_match('/LATEST_DATABASE_VERSION[\'"]\s*,\s*[\'"](\d+(?:\.\d+){1,3})[\'"]/', (string) @file_get_contents($file), $m) ? $m[1] : null;
}

/**
 * @param array{db: ?string, core: list<string>} $backup
 * @param list<string> $codeCore ids the installed rivet-core knows; empty when that list could not be read
 * @return array{verdict: string, backup: string, code: string}
 */
function backupVersionCompare(array $backup, ?string $codeDb, array $codeCore): array
{
    $db = $backup['db'];
    $unknownCore = $codeCore === [] ? [] : array_values(array_diff($backup['core'], $codeCore));
    $result = static fn (string $verdict): array => [
        'verdict' => $verdict,
        'backup' => 'database version ' . ($db ?? 'unreadable') . ($unknownCore === [] ? '' : ', Core migration(s) ' . implode(' ', $unknownCore)),
        'code' => 'database version ' . ($codeDb ?? 'unreadable') . ($codeCore === [] ? ', Core migration list unreadable' : ''),
    ];
    if ($unknownCore !== [] || ($db !== null && $codeDb !== null && version_compare($db, $codeDb, '>'))) {
        return $result('newer');
    }
    if ($db === null || $codeDb === null || ($backup['core'] !== [] && $codeCore === [])) {
        return $result('unknown');
    }

    return $result(version_compare($db, $codeDb, '<') || array_diff($codeCore, $backup['core']) !== [] ? 'older' : 'same');
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $codeCore = array_values(array_filter(array_map('trim', (array) file('php://stdin'))));
    echo implode("\n", backupVersionCompare(backupVersionRead($argv[1] ?? ''), backupVersionOfCode($argv[2] ?? ''), $codeCore)), "\n";
}
