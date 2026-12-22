<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
// includes/db_privileges.php: the missing view privileges, the PHP check, the way back and the Update page headline. No database.
require dirname(__DIR__) . '/includes/db_privileges.php';

$fail = 0;
$ok = static function (string $name, bool $cond) use (&$fail): void { echo ($cond ? 'ok   ' : 'FAIL ') . $name . "\n"; $fail += $cond ? 0 : 1; };

$old = ["GRANT USAGE ON *.* TO `app_db`@`localhost`", "GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP ON `app_db`.* TO `app_db`@`localhost`"];
$new = ["GRANT SELECT, CREATE VIEW, SHOW VIEW ON `app\\_db`.* TO `app_db`@`localhost`"];
$all = ["GRANT ALL PRIVILEGES ON *.* TO `root`@`localhost` WITH GRANT OPTION"];
$other = ["GRANT ALL PRIVILEGES ON `elsewhere`.* TO `app_db`@`localhost`"];

$ok('old installer grants: both missing', dbMissingPrivileges($old, 'app_db') === ['CREATE VIEW', 'SHOW VIEW']);
$ok('escaped database name', dbMissingPrivileges($new, 'app_db') === []);
$ok('ALL PRIVILEGES on *.*', dbMissingPrivileges($all, 'app_db') === []);
$ok('a grant on another database does not count', count(dbMissingPrivileges($other, 'app_db')) === 2);

$me = '`app_db`@`localhost`';
$pattern = ["GRANT SELECT, INSERT ON `shop%`.* TO $me"];
$ok('the GRANT goes on the pattern the account has, never a narrower name', dbViewGrantSql($pattern, 'shop_db', 'app_db@localhost') === 'GRANT CREATE VIEW, SHOW VIEW ON `shop%`.* TO "app_db"@"localhost";');
$ok('only the most specific entry counts', dbMissingPrivileges(["GRANT SELECT ON `shop_db`.* TO $me", "GRANT ALL PRIVILEGES ON `shop%`.* TO $me"], 'shop_db') === ['CREATE VIEW', 'SHOW VIEW']);
$ok('a role adds to the account', dbMissingPrivileges([...$pattern, 'GRANT CREATE VIEW, SHOW VIEW ON `shop_db`.* TO `views_role`'], 'shop_db') === []);
$ok('a new entry escapes _', str_contains(dbViewGrantSql([], 'ex_com', 'u@localhost'), 'ON `ex\\_com`.*'));

$d = sys_get_temp_dir() . '/pre_' . bin2hex(random_bytes(4));
mkdir($d);
file_put_contents("$d/composer.json", '{"require":{"php":">=8.5"}}');
file_put_contents("$d/composer.lock", '{"packages":[{"require":{"php":"^7.4 || ^8.0"}}]}');
$ok('old PHP is named with the packages to install', str_contains(updatePhpProblem($d, '8.4.2'), 'php8.5-fpm'));
$ok('new enough PHP passes', updatePhpProblem($d, '8.5.0') === '');
$ok('no recorded previous version: no go-back text', updateGoBack($d, false, '1.0.0') === '');
$git = 'git -C ' . escapeshellarg($d) . ' -c user.name=t -c user.email=t@example.test ';
mkdir("$d/includes");
file_put_contents("$d/includes/database_version.php", '<?php DEFINE("LATEST_DATABASE_VERSION", "1.0.0");');
shell_exec("rm -rf " . escapeshellarg("$d/.git") . "; $git init -q; $git add -A; $git commit -qm a; $git commit -qm b --allow-empty");
$old = trim((string) shell_exec("$git rev-parse HEAD~1"));
$ok('go back names the previous commit when the database matches it', str_contains(updateGoBack($d, false, '1.0.0'), "reset --keep $old") && !str_contains(updateGoBack($d, false, '1.0.0'), 'composer install'));
$ok('no go-back command onto a newer database', !str_contains(updateGoBack($d, false, '1.0.1'), 'reset --keep') && str_contains(updateGoBack($d, false, '1.0.1'), 'Do not move'));
shell_exec('rm -rf ' . escapeshellarg($d));

$ok('missing privilege is never "Up to date"', updateDatabaseHeadline([], 'x')[0] === 'crit');
$ok('unanswerable migration question is not "Up to date"', updateDatabaseHeadline(null, '')[1] === 'Could not check for pending migrations');
$ok('waiting migration is not "Up to date"', updateDatabaseHeadline(['0047'], '')[1] === 'Database update needed');
$ok('clean database leaves the headline to the page', updateDatabaseHeadline([], '') === null);
$page = (string) file_get_contents(dirname(__DIR__) . '/admin/update.php');
$ok('the Update page asks before it says "Up to date"', ($a = strpos($page, "updateDatabaseHeadline(\$core_check, ''")) !== false && $a < strpos($page, "'ok', 'Up to date'"));

$install = (string) file_get_contents(dirname(__DIR__) . '/deploy/install.sh');
$ok('install.sh grants what the check asks for', preg_match('/^GRANT ([A-Z, ]+) ON /m', $install, $m) === 1 && dbMissingPrivileges(["GRANT $m[1] ON `app`.* TO `app`@`localhost`"], 'app') === []);
$ok('install.sh fails when the database update does', str_contains($install, 'run_db_migrations || die'));

exit($fail ? 1 : 0);
