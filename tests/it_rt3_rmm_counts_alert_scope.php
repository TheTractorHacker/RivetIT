<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3: RMM Assets rows agree with the tiles for assets with several links; the RMM dashboard counts assets, not links; alerts of a
 * department-less device are in a restricted agent's scope (scratch DB; page code extracted from agent/rmm_assets.php, agent/rmm_dashboard.php). */
require __DIR__ . '/dsF_lib.php';
require_once dirname(__DIR__) . '/includes/rmm_display_name.php';   // used by the extracted page code
require_once dirname(__DIR__) . '/includes/ticket_parked.php';
$root = dirname(__DIR__);
$db = dsF_db();
foreach (['assets', 'asset_rmm_links', 'rmm_integrations', 'rmm_alerts', 'clients'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO rmm_integrations SET id = 1, name = 'tac', type = 'tactical_rmm', enabled = 1");
$db->query("INSERT INTO rmm_integrations SET id = 2, name = 'lvl', type = 'level', enabled = 1");
// asset 1 (Alpha) tactical online + level offline; asset 2 (no department) level offline first, then tactical online; asset 3 (Bravo) one online link; asset 4 (Alpha) one offline link
foreach ([[1, 1], [2, 0], [3, 2], [4, 1]] as [$id, $c]) { $db->query("INSERT INTO assets SET asset_id = $id, asset_name = 'A$id', asset_client_id = $c"); }
$lk = fn(int $a, int $i, string $st) => $db->query("INSERT INTO asset_rmm_links SET asset_id = $a, integration_id = $i, rmm_status = '$st', hostname = 'h$a'");
$lk(1, 1, 'online'); $lk(1, 2, 'offline'); $lk(2, 2, 'offline'); $lk(2, 1, 'online'); $lk(3, 1, 'online'); $lk(4, 1, 'offline');
$src = (string) file_get_contents($root . '/agent/rmm_assets.php');
preg_match('~// ROWS-BEGIN\n(.*?)// ROWS-END~s', $src, $m); $rowsCode = $m[1] ?? '';
preg_match('~// TILES-BEGIN\n(.*?)// TILES-END~s', $src, $m); $tilesCode = $m[1] ?? '';
dsF_ok($rowsCode !== '' && $tilesCode !== '', 'page blocks found');
$page = function (array $q, bool $prefer, string $access = '', bool $admin = true) use ($db, $rowsCode, $tilesCode): array {
    $mysqli = $db; $client_access_string = $access; $session_is_admin = $admin; $config_rmm_prefer_tactical = $prefer ? 1 : 0;
    $f_q = ''; $f_status = $q['status'] ?? ''; $f_client = 0; $f_intg = 0; $f_seen = ''; $f_os = ''; $f_remote = ''; $f_arch = ''; $f_make = ''; $f_model = ''; $f_health = $q['health'] ?? [];
    $f_sort = 'status'; $f_order = 'asc'; $per_page = 250; $page = 1;
    $esc = static fn ($v): string => mysqli_real_escape_string($mysqli, (string) $v);
    $like = static fn ($v): string => "'%" . $esc((string) $v) . "%'";
    eval($rowsCode); eval($tilesCode);
    return ['rows' => count($rmm_link_rows), 'ids' => array_map(fn($r) => (int) $r['asset_id'], $rmm_link_rows), 'cnt' => $cnt];
};
foreach ([true, false] as $prefer) {
    $t = $page([], $prefer)['cnt'];
    foreach (['online', 'offline'] as $st) {
        $r = $page(['status' => $st], $prefer);
        dsF_ok($r['rows'] === $t[$st], "prefer_tactical=" . (int) $prefer . ": the $st tile ({$t[$st]}) equals the rows behind it ({$r['rows']})");
    }
    dsF_ok($page([], $prefer)['rows'] === $t['total'], "prefer_tactical=" . (int) $prefer . ": unfiltered rows equal the total tile");
}
// the original report: Online tile 2 vs 4 rows listed (an asset in both lists)
$on = $page(['status' => 'online'], true); $off = $page(['status' => 'offline'], true);
dsF_ok(count(array_intersect($on['ids'], $off['ids'])) === 0, 'an asset is never listed under both online and offline');
dsF_ok($on['ids'] === [1, 2, 3] || (function () use ($on) { $x = $on['ids']; sort($x); return $x === [1, 2, 3]; })(), 'prefer tactical: assets 1, 2 and 3 are online (tactical links), asset 4 offline');
// health filter applies to the chosen link too
$db->query("UPDATE asset_rmm_links SET rmm_needs_reboot = 1 WHERE asset_id = 1 AND integration_id = 2");   // the level link of asset 1 needs a reboot, the chosen tactical one does not
dsF_ok($page(['health' => ['reboot']], true)['rows'] === 0 && $page(['health' => ['reboot']], true)['cnt']['reboot'] === 0, 'a health filter judges the chosen link only, and the reboot tile agrees');
$alpha = $page([], true, '1', false);
dsF_ok($alpha['cnt']['total'] === 3 && $alpha['rows'] === 3, 'restricted to Alpha: Alpha assets + the department-less asset (3), tiles = rows');

// dashboard stats
$d = (string) file_get_contents($root . '/agent/rmm_dashboard.php');
preg_match('~// STATS-BEGIN\n(.*?)// STATS-END~s', $d, $m); $statsCode = $m[1] ?? '';
dsF_ok($statsCode !== '', 'dashboard stats block found');
$dash = function (bool $prefer, string $scopeSql) use ($db, $statsCode): array {
    $mysqli = $db; $config_rmm_prefer_tactical = $prefer ? 1 : 0; $rmm_asset_scope = $scopeSql;
    eval($statsCode);
    return ['stats' => array_map('intval', $stats), 'health' => array_map('intval', $health)];
};
$s = $dash(true, '')['stats'];
dsF_ok($s['total'] === 4 && $s['online'] === 3 && $s['offline'] === 1 && $s['unknown'] === 0, 'dashboard (admin): 4 assets, not 6 links; online 3 / offline 1 - ' . json_encode($s));
$s = $dash(false, '')['stats'];
dsF_ok($s['total'] === 4 && $s['online'] + $s['offline'] + $s['unknown'] === 4, 'dashboard without prefer_tactical: still one link per asset, statuses add up');
$s = $dash(true, "AND asset_id IN (SELECT asset_id FROM assets WHERE (asset_client_id = 0 OR asset_client_id IN (1)))")['stats'];
dsF_ok($s['total'] === 3, 'dashboard (restricted to Alpha): 3 assets (A1, A2, A4), was 5 links - ' . json_encode($s));
dsF_ok($dash(true, '')['health']['needs_reboot'] === 0, 'dashboard health uses the chosen link (the level link of asset 1 is not the representative)');

// alert scope
require_once $root . '/includes/rmm_alert_scope.php';
$db->query("INSERT INTO rmm_alerts SET id = 1, asset_id = 1, client_id = 1, integration_id = 1, status = 'new'");        // Alpha
$db->query("INSERT INTO rmm_alerts SET id = 2, asset_id = 3, client_id = 2, integration_id = 1, status = 'new'");        // Bravo
$db->query("INSERT INTO rmm_alerts SET id = 3, asset_id = 2, client_id = NULL, integration_id = 1, status = 'new'");     // department-less device (EndpointBridge stores NULL)
$db->query("INSERT INTO rmm_alerts SET id = 4, asset_id = NULL, client_id = NULL, integration_id = 1, status = 'new'");  // no asset, no department
$db->query("INSERT INTO rmm_alerts SET id = 5, asset_id = 3, client_id = NULL, integration_id = 1, status = 'new'");     // NULL client but the asset is Bravo's
$ids = fn(?array $c, string $p = '') => array_map(fn($r) => (int) $r[0], $db->query("SELECT " . ($p === '' ? '' : 'a.') . "id FROM rmm_alerts" . ($p === '' ? '' : ' a') . " WHERE 1=1" . rivetRmmAlertScopeSql($p, $c) . " ORDER BY 1")->fetch_all());
dsF_ok($ids([1]) === [1, 3], 'restricted to Alpha: its own alert + the department-less device\'s alert (not Bravo\'s, not the asset-less NULL one, not a NULL row on a Bravo asset)');
dsF_ok($ids(null) === [1, 2, 3, 4, 5], 'unrestricted: everything');
dsF_ok($ids([]) === [3], 'restricted to nothing: only the department-less device\'s alert');
dsF_ok($ids([1], 'a.') === [1, 3], 'works with a table alias');
dsF_ok(rivetRmmAlertScopeSql("a.' OR 1=1 --", [1]) === ' AND 1=0', 'an untrusted prefix fails closed');
foreach (['assets', 'asset_rmm_links', 'rmm_integrations', 'rmm_alerts'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
