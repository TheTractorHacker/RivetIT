<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * Issue #95: pending RivetCore migrations run on every database update, whatever the database version number, and a failure says why.
 *
 *   RIVETIT_KEYFILE=<scratch file> DSC_SOCK=<private mariadb socket> DSC_USER=root DSC_DB=i95_scratch php tests/core_pending_migrations_i95.php
 *
 * Creates the DSC_DB database itself (and drops it first). Needs vendor/ (composer install).
 */
$root = dirname(__DIR__);
$db = getenv('DSC_DB') ?: ''; $sock = getenv('DSC_SOCK') ?: '';
if (!str_contains($db, 'scratch') || $sock === '') { fwrite(STDERR, "Refusing: DSC_SOCK (private server) and DSC_DB containing 'scratch' are required.\n"); exit(1); }
if (!is_file("$root/vendor/autoload.php")) { echo "SKIP vendor/ is not installed\n"; exit(77); }
rivetitTestRequirePrivateDb('', $sock);
require_once "$root/vendor/autoload.php";
require_once "$root/includes/core_migrations.php";

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$user = getenv('DSC_USER') ?: 'root'; $pass = getenv('DSC_PASS') ?: '';
$admin = new mysqli(null, $user, $pass, '', 0, $sock);
$admin->query("DROP DATABASE IF EXISTS `$db`");
$admin->query("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
$admin->select_db($db);
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };

// The schema of a real install: db.sql first, then Core's migrations on top.
$admin->multi_query((string) file_get_contents("$root/db.sql"));
do { if ($r = $admin->store_result()) { $r->free(); } } while ($admin->more_results() && $admin->next_result());

$pending = rivetitCoreMigrationsPending($admin);
$ok(is_array($pending) && $pending !== [], 'a fresh schema has pending Core migrations and says so');
$first = rivetitRunCoreMigrations($admin);
$ok($first['ok'] && $first['applied'] === $pending, 'running applies exactly the pending migrations');
$ok(rivetitCoreMigrationsPending($admin) === [], 'nothing is pending afterwards');
$again = rivetitRunCoreMigrations($admin);
$ok($again['ok'] && $again['applied'] === [], 'running again is a no-op');

// A Core bump with no numbered RivetIT step: one migration is missing from the ledger, the version number is unchanged.
$last = $pending[array_key_last($pending)];
$admin->query("DELETE FROM rivet_core_migrations WHERE migration_id = '" . $admin->real_escape_string($last) . "'");
$ok(rivetitCoreMigrationsPending($admin) === [$last], 'one missing ledger row is reported as pending');

// A failure stops with its reason, and the same run succeeds once the cause is gone.
$lim = 'i95_limited';
$admin->query("CREATE OR REPLACE USER '$lim'@'localhost' IDENTIFIED BY 'i95-scratch'");
$admin->query("GRANT SELECT ON `$db`.* TO '$lim'@'localhost'");
$restricted = new mysqli(null, $lim, 'i95-scratch', $db, 0, $sock);
$bad = rivetitRunCoreMigrations($restricted);
$ok(!$bad['ok'] && str_contains($bad['message'], 'RivetCore migrations stopped:') && stripos($bad['message'], 'denied') !== false, 'a failed migration reports the reason');
$ok(rivetitCoreMigrationsPending($admin) === [$last], 'and stays pending');
$fixed = rivetitRunCoreMigrations($admin);
$ok($fixed['ok'] && $fixed['applied'] === [$last], 'running again after the fix applies it');

// Wiring: the Update page offers the button for pending Core migrations, and every caller reports a throwing step.
$page = (string) file_get_contents("$root/admin/update.php");
$ok(str_contains($page, 'rivetitCoreMigrationsPending($mysqli)') && str_contains($page, "\$db_update_pending = \$db_cmp > 0 || (\$db_cmp === 0 && \$core_pending !== []);"), 'the Update page counts pending Core migrations as a database update');
foreach (['admin/post/update.php', 'scripts/update_cli.php'] as $file) {
    $src = (string) file_get_contents("$root/$file");
    $ok(str_contains($src, 'rivetitRunCoreMigrations(') && preg_match('/try \{\s*require_once \(?[\'"][^\'"]*database_updates\.php/', $src) === 1, "$file runs Core migrations and catches a failing step");
}

$admin->query("DROP USER '$lim'@'localhost'");
$admin->query("DROP DATABASE `$db`");
exit($f ? 1 : 0);
