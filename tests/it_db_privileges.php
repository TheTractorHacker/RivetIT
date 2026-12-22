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

$d = sys_get_temp_dir() . '/pre_' . bin2hex(random_bytes(4));
mkdir("$d/.git/logs", 0777, true);
file_put_contents("$d/composer.json", '{"require":{"php":">=8.5"}}');
file_put_contents("$d/composer.lock", '{"packages":[{"require":{"php":"^7.4 || ^8.0"}}]}');
$ok('old PHP is named with the packages to install', str_contains(updatePhpProblem($d, '8.4.2'), 'php8.5-fpm'));
$ok('new enough PHP passes', updatePhpProblem($d, '8.5.0') === '');
$ok('no recorded previous version: no go-back text', updateGoBack($d, false) === '');
$line = static fn(string $from, string $to): string => str_repeat($from, 40) . ' ' . str_repeat($to, 40) . " A <a@example.test> 1 +0000\tx\n";
file_put_contents("$d/.git/logs/HEAD", $line('0', 'a') . $line('a', 'b') . $line('b', 'b'));
$ok('go back names the previous commit', str_contains(updateGoBack($d, false), 'reset --keep ' . str_repeat('a', 40)) && !str_contains(updateGoBack($d, false), 'composer install'));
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
