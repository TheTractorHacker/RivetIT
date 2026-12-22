<?php

/*
 * Does the app's database account hold what the schema needs? RivetCore's migration 0047 and db.sql create the rpt_* views, and
 * deploy/backup.sh dumps them. Accounts made by an earlier deploy/install.sh lack CREATE VIEW and SHOW VIEW, so an update would stop
 * halfway through Update Database. Plain PHP with no dependencies (it runs before any app code is loaded). Roles are not followed.
 */

/**
 * The privileges from $needed that the SHOW GRANTS lines do not give on database $database.
 *
 * @param list<string> $grants
 * @param list<string> $needed
 * @return list<string>
 */
function dbMissingPrivileges(array $grants, string $database, array $needed = ['CREATE VIEW', 'SHOW VIEW']): array
{
    $held = [];
    foreach ($grants as $line) {
        if (!preg_match('/^GRANT (.+?) ON (\*\.\*|`((?:[^`]|``)+)`\.\*) TO /', (string) $line, $m)) {
            continue;
        }
        if ($m[2] !== '*.*') {
            // a database-level grant may be a LIKE pattern: \_ and \% are literal, _ and % are wildcards
            $re = '';
            preg_match_all('/\\\\.|./su', str_replace('``', '`', $m[3]), $chars);
            foreach ($chars[0] as $c) {
                $re .= $c === '%' ? '.*' : ($c === '_' ? '.' : preg_quote(strlen($c) > 1 && $c[0] === '\\' ? substr($c, 1) : $c, '/'));
            }
            if (!preg_match('/^' . $re . '$/u', $database)) {
                continue;
            }
        }
        foreach (explode(',', $m[1]) as $priv) {
            $held[strtoupper(trim($priv))] = true;
        }
    }

    return isset($held['ALL PRIVILEGES']) ? [] : array_values(array_filter($needed, static fn($p) => !isset($held[$p])));
}

/** '' when the connected account is good (or cannot be asked), otherwise what is missing and the exact GRANT to run. */
function dbPrivilegeProblem(mysqli $db): string
{
    try {
        $row = mysqli_fetch_row(mysqli_query($db, 'SELECT DATABASE(), CURRENT_USER()'));
        $grants = array_column(mysqli_fetch_all(mysqli_query($db, 'SHOW GRANTS FOR CURRENT_USER()')), 0);
    } catch (\Throwable $e) {
        return '';
    }
    [$database, $account] = $row;
    $missing = dbMissingPrivileges($grants, (string) $database);
    if (!$missing) {
        return '';
    }
    $at = strrpos((string) $account, '@');

    $sql = 'GRANT CREATE VIEW, SHOW VIEW ON `' . str_replace('`', '``', (string) $database) . '`.* TO "' . substr((string) $account, 0, $at) . '"@"' . substr((string) $account, $at + 1) . '";';

    return "The database account $account lacks " . implode(' and ', $missing) . " on $database, which this release needs. Run this on the server, then run the update again:\n"
        . "  sudo mysql -e '" . $sql . "'";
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
 * place and only the database step can still refuse). $composer: the edition does not track vendor/.
 */
function updateGoBack(string $dir, bool $composer): string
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

/** The check made before the first database step: PHP and database privileges. '' when the update may run. */
function updatePreflight(mysqli $db, string $dir, bool $composer): string
{
    $problems = array_filter([updatePhpProblem($dir), dbPrivilegeProblem($db)]);
    if (!$problems) {
        return '';
    }

    return "Stopped before the first database step; the database was not changed.\n" . implode("\n", $problems) . "\n" . updateGoBack($dir, $composer);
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
