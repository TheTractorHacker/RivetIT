<?php
// CI (install-schema job) or a private scratch server only: includes/db_privileges.php and install.sh's account handling against a REAL
// MariaDB, for several kinds of accounts. Needs SCHEMA_SOCKET (root without a password; never the host's).
require dirname(__DIR__, 2) . '/includes/db_privileges.php';

$sock = (string) getenv('SCHEMA_SOCKET');
if ($sock === '' || realpath($sock) === '/run/mysqld/mysqld.sock') { fwrite(STDERR, "set SCHEMA_SOCKET to a private MariaDB socket\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$root = new mysqli('localhost', 'root', '', '', 0, $sock);
$fail = 0;
$ok = static function (string $name, bool $cond, string $more = '') use (&$fail): void { echo ($cond ? 'ok   ' : 'FAIL ') . $name . ($cond ? '' : "  $more") . "\n"; $fail += $cond ? 0 : 1; };

const OLD = 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, LOCK TABLES, CREATE TEMPORARY TABLES';
$dbs = ['shop_db', 'shopxdb', 'shop2', 'gr_app', 'grxapp'];
$reset = static function () use ($root, $dbs): void {
    foreach ($dbs as $d) { $root->query("DROP DATABASE IF EXISTS `$d`"); $root->query("CREATE DATABASE `$d`"); $root->query("CREATE TABLE `$d`.t (a INT)"); }
    $root->query('DROP USER IF EXISTS gr@localhost');
    $root->query('DROP ROLE IF EXISTS gr_role');
    $root->query("CREATE USER gr@localhost IDENTIFIED BY 'scratch-only'");
};
$connect = static fn(string $d): mysqli => new mysqli('localhost', 'gr', 'scratch-only', $d, 0, $sock);
// what the server itself lets the account do
$can = static function (string $d, string $sql) use ($connect): bool {
    try { $connect($d)->query($sql); return true; } catch (\mysqli_sql_exception) { return false; }
};
$views = static function (string $d) use ($can, $root): bool {
    $r = $can($d, 'CREATE OR REPLACE VIEW v AS SELECT a FROM t') && $can($d, 'SHOW CREATE VIEW v');
    $root->query("DROP VIEW IF EXISTS `$d`.v");
    return $r;
};

// name => [database, grant statements, whether the views already work]
$cases = [
    'the earlier installer (unescaped name)' => ['gr_app', ['GRANT ' . OLD . ' ON `gr_app`.* TO gr@localhost'], false],
    'escaped name' => ['gr_app', ['GRANT ' . OLD . ' ON `gr\_app`.* TO gr@localhost'], false],
    'a pattern grant' => ['shop_db', ['GRANT ' . OLD . ' ON `shop%`.* TO gr@localhost'], false],
    'an escaped prefix pattern' => ['shop_db', ['GRANT ' . OLD . ' ON `shop\_%`.* TO gr@localhost'], false],
    'exact entry shadows a richer pattern' => ['shop_db', ['GRANT ALL ON `shop%`.* TO gr@localhost', 'GRANT ' . OLD . ' ON `shop\_db`.* TO gr@localhost'], false],
    'longer prefix shadows a richer pattern' => ['shop_db', ['GRANT ALL ON `shop%`.* TO gr@localhost', 'GRANT ' . OLD . ' ON `shop\_%`.* TO gr@localhost'], false],
    'longer prefix holds them, shorter does not' => ['shop_db', ['GRANT ' . OLD . ' ON `shop%`.* TO gr@localhost', 'GRANT ALL ON `shop\_%`.* TO gr@localhost'], true],
    'rights from a default role' => ['shop_db', ['CREATE ROLE gr_role', 'GRANT ALL ON `shop\_db`.* TO gr_role', 'GRANT gr_role TO gr@localhost', 'SET DEFAULT ROLE gr_role FOR gr@localhost'], true],
    'data rights from a role, no views' => ['shop_db', ['CREATE ROLE gr_role', 'GRANT ' . OLD . ' ON `shop\_db`.* TO gr_role', 'GRANT gr_role TO gr@localhost', 'SET DEFAULT ROLE gr_role FOR gr@localhost'], false],
    'global rights' => ['shop_db', ['GRANT ALL ON *.* TO gr@localhost'], true],
];
foreach ($cases as $name => [$db, $grants, $expected]) {
    $reset();
    foreach ($grants as $sql) { $root->query($sql); }
    $others = array_values(array_filter($dbs, static fn($d) => $can($d, 'SELECT a FROM t')));
    $ok("$name: the server agrees about the starting point", $views($db) === $expected);
    $problem = dbPrivilegeProblem($connect($db));
    $ok("$name: the check says the same", ($problem === '') === $expected, $problem);
    if ($problem !== '') {
        preg_match("/sudo mysql -e '(.*)'$/m", $problem, $m);
        foreach (array_filter(array_map('trim', explode(';', $m[1] ?? ''))) as $sql) { $root->query(str_replace("'\\''", "'", $sql)); }
        $ok("$name: after the printed command the views work", $views($db), $m[1] ?? '');
        $ok("$name: and the check is satisfied", dbPrivilegeProblem($connect($db)) === '');
    }
    $lost = array_filter($others, static fn($d) => !$can($d, 'SELECT a FROM t') || !$can($d, 'INSERT INTO t VALUES (1)'));
    $ok("$name: no database it could use was lost", $lost === [], implode(',', $lost));
}

// install.sh on a re-run without config.php: provision_database() taken from the script, with mysql pointed at this server.
$app = sys_get_temp_dir() . '/grants_' . bin2hex(random_bytes(4));
mkdir("$app/app", 0777, true);
mkdir("$app/other", 0777, true);
$repo = dirname(__DIR__, 2);
$provision = static function (string $password) use ($repo, $sock, $app): array {
    $script = 'set -euo pipefail; source ' . escapeshellarg("$repo/deploy/lib/common.sh") . '; mysql() { [[ "${1:-}" != --defaults-extra-file=* ]] || shift; command mariadb --no-defaults --skip-ssl -uroot -S ' . escapeshellarg($sock) . ' "$@"; }; '
        . 'eval "$(sed -n \'/^provision_database()/,/^}/p\' ' . escapeshellarg("$repo/deploy/install.sh") . ')"; '
        . 'eval "$(declare -f db_account_reusable | sed \'1s/db_account_reusable/real_reusable/\')"; db_account_reusable() { real_reusable "$1" "$2" ' . escapeshellarg("$app/*/config.php") . '; }; '
        . 'APP_DIR=' . escapeshellarg("$app/app") . "; DB_NAME=gr_app; DB_PASSWORD=$password; provision_database";
    exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};
$login = static function (string $password) use ($sock): bool {
    try { new mysqli('localhost', 'gr_app', $password, 'gr_app', 0, $sock); return true; } catch (\mysqli_sql_exception) { return false; }
};
$clean = static function () use ($root, $reset): void { $reset(); $root->query('DROP DATABASE gr_app'); $root->query('DROP USER IF EXISTS gr_app@localhost'); };

$clean();
[$rc, $out] = $provision('first');
$ok('new install provisions', $rc === 0 && $login('first'), $out);
$ok('"_" in the name is not a wildcard', $root->query("SHOW GRANTS FOR gr_app@localhost")->fetch_all()[1][0] !== '' && !(static function () use ($sock): bool {
    try { new mysqli('localhost', 'gr_app', 'first', 'grxapp', 0, $sock); return true; } catch (\mysqli_sql_exception) { return false; }
})());
[$rc, $out] = $provision('second');
$ok('a re-run after a failure sets the new password', $rc === 0 && $login('second'), $out);
$root->query('GRANT ' . OLD . ' ON `gr_app`.* TO gr_app@localhost');   // as the earlier installer left it
[$rc, $out] = $provision('third');
$ok('a re-run replaces the old wildcard grant', $rc === 0 && $login('third') && !str_contains(implode(' ', array_column($root->query('SHOW GRANTS FOR gr_app@localhost')->fetch_all(), 0)), 'ON `gr_app`.*'), $out);

file_put_contents("$app/other/config.php", "<?php\n\$dbusername = 'gr_app';\n");
[$rc, $out] = $provision('fourth');
$ok('a user another config.php uses is left alone', $rc !== 0 && $login('third') && str_contains($out, 'other/config.php'), $out);
unlink("$app/other/config.php");
$root->query('GRANT SELECT ON shop2.* TO gr_app@localhost');
[$rc, $out] = $provision('fifth');
$ok('a user with rights elsewhere is left alone', $rc !== 0 && $login('third'), $out);
$root->query('REVOKE SELECT ON shop2.* FROM gr_app@localhost');
$root->query('CREATE TABLE gr_app.data (a INT)');
[$rc, $out] = $provision('sixth');
$ok('a database with tables is left alone', $rc !== 0 && $login('third'), $out);

$clean();
$reset();
foreach ($dbs as $d) { $root->query("DROP DATABASE IF EXISTS `$d`"); }
$root->query('DROP USER IF EXISTS gr@localhost');
$root->query('DROP ROLE IF EXISTS gr_role');
shell_exec('rm -rf ' . escapeshellarg($app));
exit($fail ? 1 : 0);
