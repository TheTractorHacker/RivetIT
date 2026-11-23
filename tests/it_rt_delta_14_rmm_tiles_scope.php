<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-14: the RMM Assets stat tiles are department-scoped (a restricted agent's tile counts = the rows they can see). The tile statement is extracted from the page
 * source and executed, so the test follows whatever the file contains. It is run against this branch's page and, when present, origin/beta's page (the merge target).
 * Scratch DB: RIVETIT_TEST_DB_NAME/USER/PASS.  Env RT_TILE_SOURCE=<file> overrides the page under test (used for the before/after proof). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
foreach (['assets', 'asset_rmm_links'] as $t) { $db->query("DELETE FROM $t"); }
// Alpha (1): 2 assets (1 online, 1 offline+reboot); Bravo (2): 3 assets (online, online+patches, offline)
$rows = [[1, 1, 'online', 0, 0], [2, 1, 'offline', 1, 0], [3, 2, 'online', 0, 0], [4, 2, 'online', 0, 1], [5, 2, 'offline', 0, 0]];
foreach ($rows as [$id, $c, $st, $rb, $pp]) {
    $db->query("INSERT INTO assets SET asset_id = $id, asset_name = 'a$id', asset_client_id = $c");
    $db->query("INSERT INTO asset_rmm_links SET asset_id = $id, integration_id = 1, rmm_status = '$st', rmm_needs_reboot = $rb, rmm_patches_pending = $pp");
}
$run = function (string $src, string $access, bool $admin, int $intg) use ($db): array {
    if (!preg_match('/\$cnt = mysqli_fetch_assoc\(mysqli_query\(\$mysqli,.*?\n\)\);/s', $src, $m)) { throw new RuntimeException('tile statement not found'); }
    $mysqli = $db; $client_access_string = $access; $session_is_admin = $admin; $f_intg = $intg;
    eval($m[0]);
    return array_map('intval', $cnt);
};
$sources = ['this branch' => (string) (getenv('RT_TILE_SOURCE') ? file_get_contents((string) getenv('RT_TILE_SOURCE')) : file_get_contents($root . '/agent/rmm_assets.php'))];
$beta = shell_exec('cd ' . escapeshellarg($root) . ' && git show origin/beta:agent/rmm_assets.php 2>/dev/null');
if (is_string($beta) && $beta !== '' && !getenv('RT_TILE_SOURCE')) { $sources['origin/beta page (informational: has not got the fix until merged)'] = $beta; }
foreach ($sources as $name => $src) {
    $alpha = $run($src, '1', false, 0);
    $adm = $run($src, '', true, 0);
    $unr = $run($src, '', false, 0);
    echo "-- $name: alpha-restricted total={$alpha['total']} admin total={$adm['total']}\n";
    $ok = $alpha['total'] === 2 && $alpha['online'] === 1 && $alpha['offline'] === 1 && $alpha['reboot'] === 1 && $alpha['patches'] === 0;
    if ($name === 'this branch') { dsF_ok($ok, "$name: restricted agent sees only Alpha's counts"); } else { echo ($ok ? 'INFO  beta page already scoped' : 'INFO  beta page NOT scoped (total=' . $alpha['total'] . ')') . "\n"; }
    if ($name === 'this branch') {
        dsF_ok($adm['total'] === 5 && $unr['total'] === 5, "$name: admin and unrestricted agents still see the whole fleet");
        dsF_ok($run($src, '1', false, 1)['total'] === 2 && $run($src, '1', false, 99)['total'] === 0, "$name: the integration filter still narrows the tiles");
    }
}
foreach (['assets', 'asset_rmm_links'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
