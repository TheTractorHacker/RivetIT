<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis or the host database)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * RMM device custom name (asset_rmm_links.display_name, DB 2.6.252).
 *   - rivetRmmDeviceLabel() / rivetRmmDeviceSubLabel(): custom name wins, hostname otherwise, empty clears.
 *   - rivetRmmDisplayNameNormalize(): control characters stripped, whitespace collapsed, 100 characters max (refused, not cut), empty = clear.
 *   - the setter writes / clears it, and no sync path overwrites it (EndpointBridge::upsertLink / applyHealth / markOffline run for real; every
 *     INSERT/UPDATE on asset_rmm_links in the source is scanned for display_name).
 *   - the migration is idempotent and db.sql carries the column; the handler carries CSRF, permission, department access and the audit line.
 * SCRATCH database, no live data:
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_HOST=127.0.0.1 RIVETIT_TEST_DB_PORT=<port> RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... RIVETIT_TEST_DB_NAME=rivetit_scratch_x \
 *   RIVETIT_KEYFILE=/path/scratch.key php tests/rmm_display_name.php
 */
$root = dirname(__DIR__);
require_once "$root/includes/rmm_display_name.php";
$fails = 0; $passes = 0;
$ok = function (bool $c, string $l) use (&$fails, &$passes) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $c ? $passes++ : $fails++; };

// ---- label helpers (no database)
$ok(rivetRmmDeviceLabel(['display_name' => 'Front desk', 'hostname' => 'DESKTOP-AB12']) === 'Front desk', 'label: the custom name wins');
$ok(rivetRmmDeviceLabel(['display_name' => '', 'hostname' => 'DESKTOP-AB12']) === 'DESKTOP-AB12', 'label: empty custom name falls back to the hostname');
$ok(rivetRmmDeviceLabel(['display_name' => null, 'hostname' => 'PC1']) === 'PC1', 'label: null custom name falls back to the hostname');
$ok(rivetRmmDeviceLabel(['display_name' => '   ', 'hostname' => 'PC1']) === 'PC1', 'label: blank custom name falls back');
$ok(rivetRmmDeviceLabel(['hostname' => 'PC1']) === 'PC1', 'label: a row without the column (before DB 2.6.252) shows the hostname');
$ok(rivetRmmDeviceLabel(['hostname' => ''], 'asset-name') === 'asset-name', 'label: no name at all uses the caller fallback');
$ok(rivetRmmDeviceSubLabel(['display_name' => 'Front desk', 'hostname' => 'PC1']) === 'PC1', 'sub label: the hostname shows under a custom name');
$ok(rivetRmmDeviceSubLabel(['display_name' => '', 'hostname' => 'PC1']) === '', 'sub label: nothing without a custom name');
$ok(rivetRmmDeviceSubLabel(['display_name' => 'pc1', 'hostname' => 'PC1']) === '', 'sub label: nothing when the custom name is the hostname');

// ---- normalize / validation
$n = rivetRmmDisplayNameNormalize("  Front \t desk\n ");
$ok($n['ok'] && $n['value'] === 'Front desk', 'normalize: trimmed, whitespace collapsed');
$n = rivetRmmDisplayNameNormalize("Bo\x00b\x07's\u{200B}PC");
$ok($n['ok'] && !preg_match('/[\p{Cc}\p{Cf}]/u', (string) $n['value']), 'normalize: control and invisible characters are stripped');
$n = rivetRmmDisplayNameNormalize('');
$ok($n['ok'] && $n['value'] === null, 'normalize: empty clears');
$n = rivetRmmDisplayNameNormalize(" \x00 \t");
$ok($n['ok'] && $n['value'] === null, 'normalize: only control characters / spaces clears');
$n = rivetRmmDisplayNameNormalize(str_repeat('a', 100));
$ok($n['ok'] && mb_strlen((string) $n['value']) === 100, 'normalize: exactly 100 characters is accepted');
$n = rivetRmmDisplayNameNormalize(str_repeat('a', 101));
$ok(!$n['ok'] && $n['error'] !== '', 'normalize: 101 characters is refused');
$n = rivetRmmDisplayNameNormalize(str_repeat("\u{00E9}", 100));
$ok($n['ok'], 'normalize: 100 multibyte characters is accepted (counted in characters, not bytes)');
$n = rivetRmmDisplayNameNormalize("bad \xFF\xFE bytes");
$ok(!$n['ok'], 'normalize: invalid UTF-8 is refused');
$n = rivetRmmDisplayNameNormalize('<script>alert(1)</script> "x" \'y\'');
$ok($n['ok'] && $n['value'] === '<script>alert(1)</script> "x" \'y\'', 'normalize: markup is stored as typed (output is escaped, not the input)');

// ---- static: migration, db.sql, handler, every write to asset_rmm_links
$mig = file_get_contents("$root/admin/database_updates.php");
$ok(preg_match("/== '2\.6\.251'\) \{.*?ALTER TABLE `asset_rmm_links` ADD COLUMN IF NOT EXISTS `display_name` varchar\(100\) DEFAULT NULL.*?'2\.6\.252'/s", $mig) === 1, 'migration 2.6.252 adds display_name idempotently');
$ok(preg_match('/LATEST_DATABASE_VERSION",\s*"([0-9.]+)"/', (string) file_get_contents("$root/includes/database_version.php"), $lv) === 1 && version_compare($lv[1], '2.6.252', '>='), 'LATEST_DATABASE_VERSION is 2.6.252 or later');
$dbsql = file_get_contents("$root/db.sql");
$ok(preg_match('/CREATE TABLE `asset_rmm_links` \(.*?`hostname` varchar\(200\) DEFAULT NULL,\s*`display_name` varchar\(100\) DEFAULT NULL,/s', $dbsql) === 1, 'db.sql carries display_name on asset_rmm_links');
$h = file_get_contents("$root/agent/post/rmm_display_name.php");
$ok(strpos($h, 'validateCSRFToken') !== false && strpos($h, "enforceUserPermission('module_rmm', 2)") !== false && strpos($h, 'enforceClientAccess') !== false && strpos($h, 'logAction(') !== false && strpos($h, "'POST'") !== false, 'handler: POST only, CSRF, permission, department access and audit');
$writers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php') || preg_match('#/(vendor|tests|node_modules|docs|\.git)/#', $p)) { continue; }
    $src = file_get_contents($p);
    if (preg_match_all('/(UPDATE\s+asset_rmm_links\s+SET|INSERT\s+INTO\s+asset_rmm_links)\b(.{0,900})/s', $src, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $stmt = preg_split('/;\s*\n|"\s*\)|\'\s*,\s*\[|"\s*,\s*\[/', $m[2])[0];
            $writers[] = [$p, $stmt];
        }
    }
}
$bad = [];
foreach ($writers as [$p, $stmt]) { if (stripos($stmt, 'display_name') !== false && !str_ends_with($p, 'includes/rmm_display_name.php')) { $bad[] = $p; } }
$ok(count($writers) >= 8, 'scan: found the sync write statements (' . count($writers) . ')');
$ok($bad === [], 'scan: no INSERT/UPDATE on asset_rmm_links outside the setter names display_name' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
$ok(strpos(file_get_contents("$root/includes/rmm_display_name.php"), 'UPDATE asset_rmm_links SET display_name = ? WHERE id = ?') !== false, 'the setter is the only writer of display_name');

// ---- scratch database
if (getenv('RIVETIT_TEST_DB') === '1') {
    if (!preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = new mysqli((string) getenv('RIVETIT_TEST_DB_HOST'), (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), (string) getenv('RIVETIT_TEST_DB_NAME'), (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306));
    if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
    $one = fn(string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
    // The table exactly as db.sql defines it, but WITHOUT the new column: the migration statement must add it, twice without harm.
    $db->query('DROP TABLE IF EXISTS asset_rmm_links');
    preg_match('/CREATE TABLE `asset_rmm_links` \(.*?\n\) ENGINE=[^;]+;/s', $dbsql, $ct);
    $ddl = preg_replace('/\s*`display_name` varchar\(100\) DEFAULT NULL,/', '', $ct[0]);
    $ok($db->query($ddl) === true, 'scratch: asset_rmm_links created from db.sql (without the new column)');
    preg_match('/mysqli_query\(\$mysqli, "(ALTER TABLE `asset_rmm_links` ADD COLUMN IF NOT EXISTS[^"]+)"\)/', $mig, $alter);
    $ok($db->query($alter[1]) === true && $db->query($alter[1]) === true, 'scratch: the migration ALTER runs twice without error');
    $ok($one("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_rmm_links' AND COLUMN_NAME = 'display_name'") == 100, 'scratch: display_name is varchar(100)');
    $ok($one("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_rmm_links' AND COLUMN_NAME = 'display_name'") === $one("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_rmm_links' AND COLUMN_NAME = 'hostname'"), 'scratch: display_name has the same collation as hostname');

    // the setter
    $db->query("INSERT INTO asset_rmm_links SET id = 501, asset_id = 9001, integration_id = 7, tactical_agent_id = 'rivetit:77', hostname = 'DESKTOP-AB12'");
    $nm = rivetRmmDisplayNameNormalize("  Front desk  ");
    $ok(rivetRmmDisplayNameSave($db, 501, $nm['value']) && $one('SELECT display_name FROM asset_rmm_links WHERE id = 501') === 'Front desk', 'setter: stores the cleaned name');
    $ok($one('SELECT hostname FROM asset_rmm_links WHERE id = 501') === 'DESKTOP-AB12', 'setter: the hostname is untouched');
    $ok(rivetRmmDisplayNameSave($db, 501, null) && $one('SELECT display_name IS NULL FROM asset_rmm_links WHERE id = 501') == 1, 'setter: clearing stores NULL');
    $ok(rivetRmmDisplayNameSave($db, 501, "O'Brien \"x\"; DROP TABLE x") && $one('SELECT display_name FROM asset_rmm_links WHERE id = 501') === "O'Brien \"x\"; DROP TABLE x", 'setter: quotes are data, not SQL');

    // sync must not overwrite it: the real EndpointBridge statements
    require_once (rivetitTestUsableVendor($root) ?: "$root/vendor") . '/autoload.php';   // a worktree can carry an incomplete vendor/ (RIVETIT_TEST_VENDOR names a usable one)
    spl_autoload_register(static function (string $c) use ($root): void {   // but the edition classes under test are always this checkout's
        if (str_starts_with($c, 'ITFlow\\') && is_file($f = "$root/src/" . str_replace('\\', '/', substr($c, 7)) . '.php')) { require_once $f; }
    }, true, true);
    $db->query('DROP TABLE IF EXISTS rmm_integrations');
    $db->query("CREATE TABLE rmm_integrations (id int AUTO_INCREMENT PRIMARY KEY, name varchar(100), type varchar(50), api_url varchar(200), web_url varchar(200), api_key_enc varchar(200), enabled tinyint)");
    $adapter = new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($db);
    $bridge = new \ITFlow\Core\Adapter\Endpoint\EndpointBridge($adapter, $db);
    $intg = $bridge->ensureIntegration('rivetit_agent', 'RivetIT agent');
    rivetRmmDisplayNameSave($db, 501, null);
    $db->query("UPDATE asset_rmm_links SET integration_id = $intg WHERE id = 501");
    rivetRmmDisplayNameSave($db, 501, 'Front desk');
    $facts = ['hostname' => 'RENAMED-HOST', 'os_name' => 'Windows 11', 'os_version' => '23H2', 'manufacturer' => 'Dell', 'model' => 'OptiPlex'];
    $bridge->upsertLink($intg, 9001, 'rivetit:77', $facts);
    $ok($one('SELECT display_name FROM asset_rmm_links WHERE id = 501') === 'Front desk' && $one('SELECT hostname FROM asset_rmm_links WHERE id = 501') === 'RENAMED-HOST', 'sync: upsertLink updates the hostname and keeps the custom name');
    $health = ['hostname' => 'RENAMED-AGAIN', 'os_version' => '24H2', 'manufacturer' => 'Dell', 'model' => 'OptiPlex', 'cpu' => 'i5', 'ram_gb' => '16', 'logged_in_user' => 'bob', 'cpu_pct' => 5, 'ram_pct' => 40, 'disk_pct' => 50, 'needs_reboot' => 0, 'last_boot' => null];
    $bridge->applyHealth($intg, 9001, $health);
    $ok($one('SELECT display_name FROM asset_rmm_links WHERE id = 501') === 'Front desk' && $one('SELECT hostname FROM asset_rmm_links WHERE id = 501') === 'RENAMED-AGAIN', 'sync: applyHealth updates the hostname and keeps the custom name');
    $bridge->markOffline($intg, ['rivetit:77']);
    $ok($one('SELECT display_name FROM asset_rmm_links WHERE id = 501') === 'Front desk', 'sync: markOffline keeps the custom name');
    $db->query('DROP TABLE IF EXISTS rmm_integrations');
    $db->query('DROP TABLE IF EXISTS asset_rmm_links');
} else {
    echo "SKIP  scratch-database checks (RIVETIT_TEST_DB is not set)\n";
}
echo "\n$passes passed, $fails failed\n";
exit($fails > 0 ? 1 : 0);
