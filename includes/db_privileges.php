<?php

/*
 * Does the app's database account hold what the schema needs? RivetCore's migration 0047 and db.sql create the rpt_* views, and
 * deploy/backup.sh dumps them. Accounts made by an earlier deploy/install.sh lack CREATE VIEW and SHOW VIEW, so an update would stop
 * halfway through Update Database. Plain PHP with no dependencies (it runs before any app code is loaded). Roles are not followed.
 */

/**
 * SHOW GRANTS lines as [grantee => ['global' => privileges, 'db' => [[pattern, privileges]]]]. The grantee is the account, a role
 * (plain SHOW GRANTS lists the active role's grants too) or PUBLIC.
 *
 * @param list<string> $grants
 */
function dbGrantEntries(array $grants): array
{
    $out = [];
    foreach ($grants as $line) {
        if (!preg_match('/^GRANT (.+?) ON (\*\.\*|`((?:[^`]|``)+)`\.\*) TO (PUBLIC|`(?:[^`]|``)*`(?:@`(?:[^`]|``)*`)?)/', (string) $line, $m)) {
            continue;
        }
        $privileges = array_map(static fn($p) => strtoupper(trim($p)), explode(',', $m[1]));
        $out[$m[4]] ??= ['global' => [], 'db' => []];
        if ($m[2] === '*.*') {
            $out[$m[4]]['global'] = array_merge($out[$m[4]]['global'], $privileges);
        } else {
            $out[$m[4]]['db'][] = [str_replace('``', '`', $m[3]), $privileges];
        }
    }

    return $out;
}

/**
 * The database-level entries MariaDB actually uses for $database from one grantee's list. It does NOT add up everything that matches:
 * only the most specific entry counts (no wildcard first, then the longest literal start). Entries that tie are all returned.
 *
 * @param list<array{0:string,1:list<string>}> $entries
 * @return list<array{0:string,1:list<string>}>
 */
function dbEffectiveEntries(array $entries, string $database): array
{
    $best = [];
    $bestRank = -1;
    foreach ($entries as $entry) {
        // \_ and \% are literal, _ and % are wildcards
        preg_match_all('/\\\\.|./su', $entry[0], $chars);
        $re = '';
        $literal = 0;
        $wild = false;
        foreach ($chars[0] as $c) {
            if ($c === '%' || $c === '_') {
                $wild = true;
                $re .= $c === '%' ? '.*' : '.';
                continue;
            }
            $re .= preg_quote(strlen($c) > 1 && $c[0] === '\\' ? substr($c, 1) : $c, '/');
            $literal += $wild ? 0 : 1;
        }
        if (!preg_match('/^' . $re . '$/ui', $database)) {
            continue;
        }
        $rank = $wild ? $literal : PHP_INT_MAX;
        if ($rank > $bestRank) {
            $best = [];
            $bestRank = $rank;
        }
        if ($rank === $bestRank) {
            $best[] = $entry;
        }
    }

    return $best;
}

/**
 * The privileges from $needed that the account does not have on $database: each grantee gives its global privileges plus those of its
 * effective database entry (all of the tied ones, if it cannot be told which).
 *
 * @param list<string> $grants
 * @param list<string> $needed
 * @return list<string>
 */
function dbMissingPrivileges(array $grants, string $database, array $needed = ['CREATE VIEW', 'SHOW VIEW']): array
{
    $held = [];
    foreach (dbGrantEntries($grants) as $grantee) {
        $held = array_merge($held, $grantee['global']);
        $best = array_column(dbEffectiveEntries($grantee['db'], $database), 1);
        if ($best) {
            $held = array_merge($held, count($best) > 1 ? array_intersect(...$best) : $best[0]);
        }
    }

    return in_array('ALL PRIVILEGES', $held, true) ? [] : array_values(array_diff($needed, $held));
}

/**
 * The GRANT statements that add the view privileges to $account ("user@host") without taking anything away. A grant on a name more
 * specific than the account's existing one would REPLACE that one for this database, so the privileges are added to the very entry
 * (pattern included) MariaDB uses now. Only when the account has no database entry of its own is a new one made, for this name alone.
 *
 * @param list<string> $grants
 */
function dbViewGrantSql(array $grants, string $database, string $account): string
{
    $at = (int) strrpos($account, '@');
    $user = substr($account, 0, $at);
    $host = substr($account, $at + 1);
    $own = dbGrantEntries($grants)['`' . str_replace('`', '``', $user) . '`@`' . str_replace('`', '``', $host) . '`']['db'] ?? [];
    $patterns = array_column(dbEffectiveEntries($own, $database), 0) ?: [addcslashes($database, '_%\\')];
    $sql = array_map(static fn($pattern) => 'GRANT CREATE VIEW, SHOW VIEW ON `' . str_replace('`', '``', $pattern) . '`.* TO "' . $user . '"@"' . $host . '";', $patterns);

    return implode(' ', $sql);
}

/** '' when the account is good, otherwise what is missing and the exact command to run. */
function dbGrantProblem(array $grants, string $database, string $account): string
{
    $missing = dbMissingPrivileges($grants, $database);
    if (!$missing) {
        return '';
    }

    return "The database account $account lacks " . implode(' and ', $missing) . " on $database, which this release needs. Run this on the server, then run the update again:\n"
        . "  sudo mysql -e '" . str_replace("'", "'\\''", dbViewGrantSql($grants, $database, $account)) . "'";
}

/** dbGrantProblem() for the connected account; '' when it cannot be asked. */
function dbPrivilegeProblem(mysqli $db): string
{
    require_once __DIR__ . '/db_engine.php';   // every update check comes through here: on MySQL nothing else matters
    if (($engine = dbEngineProblem($db)) !== '') {
        return $engine;
    }
    try {
        [$database, $account] = mysqli_fetch_row(mysqli_query($db, 'SELECT DATABASE(), CURRENT_USER()'));
        // plain SHOW GRANTS: it includes an active (default) role, which "FOR CURRENT_USER()" leaves out
        $grants = array_column(mysqli_fetch_all(mysqli_query($db, 'SHOW GRANTS')), 0);
    } catch (\Throwable $e) {
        return '';
    }

    return dbGrantProblem($grants, (string) $database, (string) $account);
}

/** '' when this PHP satisfies the installed code's composer.json / composer.lock, otherwise what to install. */
function updatePhpProblem(string $dir, string $phpVersion = PHP_VERSION): string
{
    $lock = json_decode((string) @file_get_contents($dir . '/composer.lock'), true);
    $packages = array_merge($lock['packages'] ?? [], [json_decode((string) @file_get_contents($dir . '/composer.json'), true) ?: []]);
    $need = '';
    foreach ($packages as $package) {
        // the lowest version each constraint allows; the highest of those is what the platform check enforces
        if (preg_match_all('/(?:>=|\^|~)\s*(\d+\.\d+)/', (string) ($package['require']['php'] ?? ''), $m)) {
            usort($m[1], 'version_compare');
            $need = version_compare($m[1][0], $need ?: '0', '>') ? $m[1][0] : $need;
        }
    }
    if ($need === '' || version_compare($phpVersion, $need, '>=')) {
        return '';
    }

    return "This release needs PHP $need or newer, but this server ran it with PHP $phpVersion. Install it first (docs/UPDATING.md, PHP version):\n"
        . "  sudo apt-get install php$need-fpm php$need-cli php$need-mysql php$need-curl php$need-gd php$need-mbstring php$need-intl php$need-xml php$need-zip php$need-bcmath";
}

/**
 * How to return to the code this server ran before its last change, or '' when git did not record one. The HEAD reflog has it after a
 * pull, a reset or a channel switch, also when an OLD updater made the change (which is when this matters: the new code is already in
 * place and only the database step can still refuse). Older code on a newer database is not safe, so the command is given only when
 * the database is exactly at that code's version. $composer: the edition does not track vendor/.
 */
function updateGoBack(string $dir, bool $composer, string $databaseVersion): string
{
    $previous = '';
    foreach (array_reverse(@file($dir . '/.git/logs/HEAD') ?: []) as $line) {
        if (preg_match('/^([0-9a-f]{40,64}) ([0-9a-f]{40,64}) /', $line, $m) && $m[1] !== $m[2] && trim($m[1], '0') !== '') {
            $previous = $m[1];
            break;
        }
    }
    if ($previous === '') {
        return '';
    }
    $file = [];
    @exec('git -c core.fsmonitor=false -c core.hooksPath=/dev/null -C ' . escapeshellarg($dir) . ' show ' . escapeshellarg($previous . ':includes/database_version.php') . ' 2>/dev/null', $file);
    if (!preg_match('/LATEST_DATABASE_VERSION[\'"]\s*,\s*[\'"]([0-9.]+)/', implode("\n", $file), $v) || $v[1] !== $databaseVersion) {
        return "Do not move the files back to the earlier release: the database (version $databaseVersion) is not known to match it. Finish this update, or restore the backup taken before it.";
    }
    $owner = 'www-data';
    if (function_exists('posix_getpwuid') && ($info = posix_getpwuid((int) @fileowner($dir . '/scripts/update_cli.php')))) {
        $owner = $info['name'];
    }
    $as = 'sudo -u ' . $owner . ' ';
    $git = $as . 'git -C ' . escapeshellarg($dir) . ' ';

    return "The files on this server are already the new release while the database is still the old one, so some pages can fail until the update has run.\n"
        . "To go back to the version you had before instead:\n  " . $git . "checkout -- vendor/composer 2>/dev/null; " . $git . "reset --keep $previous"
        . ($composer ? " && " . $as . "composer install --no-dev --working-dir=" . escapeshellarg($dir) : '')
        . " && sudo systemctl reload php" . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . "-fpm";
}

/** Why the update must not run because the database is newer than this code; '' when it is not. */
function updateNewerDatabaseProblem(string $current, string $dir): string
{
    preg_match('/LATEST_DATABASE_VERSION[\'"]\s*,\s*[\'"]([0-9.]+)/', (string) @file_get_contents($dir . '/includes/database_version.php'), $m);
    $code = $m[1] ?? '';
    if ($code === '' || $current === '' || version_compare($current, $code, '<=')) {
        return '';
    }

    return "Stopped: the database is newer than this code (database version $current, this code supports $code). The database was not changed. Install the beta branch, or a newer release, then run the database update again.";
}

/** The check made before the first database step: PHP and database privileges. '' when the update may run. */
function updatePreflight(mysqli $db, string $dir, bool $composer): string
{
    // Older code must not run against a newer database: nothing to go back from here, the way out is newer code.
    try {
        $row = mysqli_fetch_row(mysqli_query($db, 'SELECT config_current_database_version FROM settings LIMIT 1'));
    } catch (\Throwable $e) {
        $row = null;   // no readable version: nothing to compare
    }
    if (($newer = updateNewerDatabaseProblem((string) ($row[0] ?? ''), $dir)) !== '') {
        return $newer;
    }

    $problems = array_filter([updatePhpProblem($dir), dbPrivilegeProblem($db)]);
    if (!$problems) {
        return '';
    }

    try {
        $version = (string) (mysqli_fetch_row(mysqli_query($db, 'SELECT config_current_database_version FROM settings LIMIT 1'))[0] ?? '');
    } catch (\Throwable $e) {
        $version = '';
    }

    return "Stopped before the first database step; the database was not changed.\n" . implode("\n", $problems) . "\n" . updateGoBack($dir, $composer, $version);
}

/**
 * The Update page headline when the database stands in the way of "Up to date": a missing privilege, or Core migrations that are
 * waiting (a failed one stays waiting) or could not be asked about. null when the database is not the problem.
 *
 * @param ?list<string> $corePending null = the question could not be answered
 * @return ?array{0:string,1:string,2:string}
 */
function updateDatabaseHeadline(?array $corePending, string $dbProblem): ?array
{
    if (str_starts_with($dbProblem, 'RivetIT needs MariaDB')) {
        return ['crit', 'This database server is not MariaDB', 'RivetIT needs MariaDB 10.6 or newer, so updates cannot run here. See Checks below.'];
    }
    if ($dbProblem !== '') {
        return ['crit', 'The database account lacks a privilege', 'Database updates cannot run until it is granted. The exact command is under Checks below.'];
    }
    if ($corePending === null) {
        return ['warn', 'Could not check for pending migrations', 'This page could not ask RivetCore which migrations have been applied, so it cannot say the database is up to date. Check the PHP error log, and that the PHP libraries are installed.'];
    }
    if ($corePending !== []) {
        return ['warn', 'Database update needed', count($corePending) . ' RivetCore migration' . (count($corePending) === 1 ? ' has' : 's have') . ' not been applied. Run the database update to finish installing this release.'];
    }

    return null;
}
