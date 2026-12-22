<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4-RMM-DASH (R2#60): tiles, Offline / Unhealthy / Patch-pending panels and the per-department rollup all use ONE link per asset (scratch DB; the page's own code is extracted and run). */
require __DIR__ . '/dsF_lib.php';
require_once dirname(__DIR__) . '/includes/rmm_display_name.php';   // used by the extracted page code
require_once dirname(__DIR__) . '/includes/ticket_parked.php';
$root = dirname(__DIR__);
$mysqli = dsF_db();
foreach (['asset_rmm_links', 'rmm_integrations', 'assets', 'clients', 'rmm_alerts', 'tickets'] as $t) { $mysqli->query("DELETE FROM $t"); }
$src = (string) file_get_contents($root . '/agent/rmm_dashboard.php');
$cut = function (string $from, string $to) use ($src): string { $a = strpos($src, $from); $b = strpos($src, $to, $a); if ($a === false || $b === false) { fwrite(STDERR, "marker missing: $from\n"); exit(2); } return substr($src, $a, $b - $a); };
$code = $cut('// STATS-BEGIN', '// STATS-END') . $cut('// IT-RT4 (R2#60)', '$open_tickets = intval') . $cut('// Offline assets', '// Active alerts') . $cut('// Client health', '// Integrations for sync selector');
$mysqli->query("INSERT INTO clients SET client_id = 1, client_name = 'DeptA'");
$mysqli->query("INSERT INTO rmm_integrations SET id = 1, name = 'tac', type = 'tactical_rmm', enabled = 1");
$mysqli->query("INSERT INTO rmm_integrations SET id = 2, name = 'lvl', type = 'level', enabled = 1");
foreach ([[1, 'srv-two-links'], [2, 'srv-single-offline']] as [$id, $n]) { $mysqli->query("INSERT INTO assets SET asset_id = $id, asset_name = '$n', asset_client_id = 1"); }
// asset 1: Tactical link ONLINE & healthy, Level link OFFLINE with reboot + 95% disk + patches pending (the link the tiles ignore)
$mysqli->query("INSERT INTO asset_rmm_links SET id = 1, asset_id = 1, integration_id = 1, rmm_status = 'online', rmm_needs_reboot = 0, rmm_patches_pending = 0, rmm_disk_percent = 10, hostname = 'h1'");
$mysqli->query("INSERT INTO asset_rmm_links SET id = 2, asset_id = 1, integration_id = 2, rmm_status = 'offline', rmm_needs_reboot = 1, rmm_patches_pending = 1, rmm_disk_percent = 95, hostname = 'h1b'");
// asset 2: one Tactical link, offline
$mysqli->query("INSERT INTO asset_rmm_links SET id = 3, asset_id = 2, integration_id = 1, rmm_status = 'offline', hostname = 'h2', last_seen = NOW()");
$run = function () use ($mysqli, $code): array {
    $config_rmm_prefer_tactical = 1; $client_access_string = ''; $session_is_admin = true; $rmm_scoped = false; $rmm_asset_scope = '';
    eval($code);
    return compact('stats', 'offline_rows', 'unhealthy_rows', 'patch_pending_rows', 'client_health_rows');
};
$o = $run();
dsF_ok($o['stats']['online'] === 1 && $o['stats']['offline'] === 1 && $o['stats']['total'] === 2, 'tiles: 2 assets, 1 online (chosen Tactical link), 1 offline');
dsF_ok(count($o['offline_rows']) === 1 && (int) $o['offline_rows'][0]['asset_id'] === 2, 'Offline panel lists 1 asset (the tile says 1), not the two-link asset whose chosen link is online');
dsF_ok(count($o['unhealthy_rows']) === 0, 'Unhealthy panel ignores the non-chosen link\'s reboot / disk values');
dsF_ok(count($o['patch_pending_rows']) === 0, 'Patch-pending panel ignores the non-chosen link\'s pending flag');
dsF_ok(count($o['client_health_rows']) === 1 && (int) $o['client_health_rows'][0]['total'] === 2 && (int) $o['client_health_rows'][0]['online'] === 1 && (int) $o['client_health_rows'][0]['offline'] === 1, 'department rollup counts per asset: total 2 / online 1 / offline 1 (was 3 / 1 / 2 over raw links)');
foreach (['asset_rmm_links', 'rmm_integrations', 'assets', 'clients'] as $t) { $mysqli->query("DELETE FROM $t"); }
dsF_done();
