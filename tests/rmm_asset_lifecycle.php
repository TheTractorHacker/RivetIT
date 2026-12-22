<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* Asset page lifecycle controls (includes/rmm_asset_lifecycle.php): archive / unarchive / delete / retire / revoke against RivetCore's real RMM module on a SCRATCH install.
 * Needs a scratch install (config.php of this checkout must point at a database named grp_scratch*); the fixtures are tests/fixtures/grp_rmm_seed.php.
 *   RIVETIT_KEYFILE=<scratch keys> php tests/rmm_asset_lifecycle.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
chdir($root . '/scripts');
require $root . '/config.php';
if (!isset($database) || !preg_match('/^grp_scratch/', (string) $database)) { fwrite(STDERR, "Refusing: config.php is not a scratch database\n"); exit(2); }
require_once $root . '/functions.php';
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/rmm_asset_lifecycle.php';
require_once __DIR__ . '/fixtures/grp_rmm_seed.php';
mysqli_report(MYSQLI_REPORT_OFF);
grpRmmSeed($mysqli, $root);
$session_user_id = 0; $session_ip = '127.0.0.1'; $session_user_agent = 'test'; $session_name = 'Test';

$q = static function (string $sql) use ($mysqli): int { if (!mysqli_query($mysqli, $sql)) { fwrite(STDERR, mysqli_error($mysqli) . "\n$sql\n"); exit(4); } return (int) mysqli_insert_id($mysqli); };
$one = static function (string $sql) use ($mysqli) { $r = mysqli_query($mysqli, $sql); $x = $r ? mysqli_fetch_row($r) : null; return $x[0] ?? null; };
$e = static fn (string $s): string => mysqli_real_escape_string($mysqli, $s);
$admin = (int) $one("SELECT user_id FROM users WHERE user_email = 'admin@grp.example'");
$tech = (int) $one("SELECT user_id FROM users WHERE user_email = 'tech@grp.example'");   // department Alpha only, RMM level 1 (no rmm.device.manage)
$cA = (int) $one("SELECT client_id FROM clients WHERE client_name = 'Alpha Dept'");
$cB = (int) $one("SELECT client_id FROM clients WHERE client_name = 'Beta Dept'");
dsF_ok($admin > 0 && $tech > 0 && $cA > 0, 'fixtures present');
$rmm = rivetRmmModule($mysqli);
dsF_ok($rmm->enabled(), 'RMM module enabled on the scratch install');
$adm = rivetRmmPrincipal($admin, 'Ada Admin');
$tch = rivetRmmPrincipal($tech, 'Rhea Restricted');

$mk = static function (string $name, int $client, bool $agent = true) use ($q, $e): array {
    $aid = $q("INSERT INTO assets SET asset_type = 'Desktop', asset_make = '', asset_name = '" . $e($name) . "', asset_client_id = $client, asset_created_at = NOW()");
    $did = 0;
    if ($agent) {
        $did = $q("INSERT INTO endpoint_agent_devices SET install_id = '" . $e(bin2hex(random_bytes(16))) . "', hostname = '" . $e($name) . "', os = 'windows', asset_id = $aid, client_id = $client, link_state = 'linked', last_checkin_at = UTC_TIMESTAMP()");
    }
    return [$aid, $did];
};
$dev = static fn (int $d): array => mysqli_fetch_assoc(mysqli_query($GLOBALS['mysqli'], "SELECT retired_at, revoked_at, revoked_reason FROM endpoint_agent_devices WHERE device_id = $d")) ?: [];
$exists = static fn (int $a): bool => (int) $GLOBALS['one']("SELECT COUNT(*) FROM assets WHERE asset_id = $a") === 1;
$archived = static fn (int $a): bool => $GLOBALS['one']("SELECT asset_archived_at FROM assets WHERE asset_id = $a") !== null;
$all = ['edit' => true, 'delete' => true, 'client_ok' => static fn (int $c): bool => true];
$apply = static fn (?\RivetCore\Rmm\RmmModule $m, $who, array $caps, string $do, int $a, array $in = []): array => rivetAssetLcApply($GLOBALS['mysqli'], $m, $who, $caps, $do, $a, $in);

// ---- permission denied
[$a1, $d1] = $mk('lc-perm <b>x</b>', $cA);
$r = $apply($rmm, $adm, ['edit' => false, 'delete' => false, 'client_ok' => $all['client_ok']], 'archive', $a1);
dsF_ok(!$r['ok'] && $r['http'] === 403 && !$archived($a1) && $dev($d1)['retired_at'] === null, 'archive without the edit level: 403, asset and device untouched');
$r = $apply($rmm, $adm, ['edit' => true, 'delete' => false, 'client_ok' => $all['client_ok']], 'delete', $a1, ['confirm_name' => 'lc-perm <b>x</b>']);
dsF_ok(!$r['ok'] && $r['http'] === 403 && $exists($a1) && $dev($d1)['revoked_at'] === null, 'delete without the delete level: 403, nothing revoked, asset kept');
$r = $apply($rmm, $tch, $all, 'retire', $a1);
dsF_ok(!$r['ok'] && $r['http'] === 403 && $dev($d1)['retired_at'] === null, 'retire by a user without rmm.device.manage: refused by the edition (403)');
$r = $apply($rmm, $tch, $all, 'revoke', $a1, ['reason' => 'x']);
dsF_ok(!$r['ok'] && $dev($d1)['revoked_at'] === null, 'revoke by a user without rmm.device.manage: refused');
dsF_ok(!$apply($rmm, $adm, $all, 'bogus', $a1)['ok'], 'an unknown action is refused');

// ---- scope: an asset outside the user's departments looks like one that does not exist
$scoped = ['edit' => true, 'delete' => true, 'client_ok' => static fn (int $c): bool => $c === $GLOBALS['cB']];
foreach (['archive', 'restore', 'delete', 'retire', 'revoke', 'trash_restore', 'purge'] as $do) {
    $r = $apply($rmm, $adm, $scoped, $do, $a1, ['confirm_name' => 'lc-perm <b>x</b>', 'reason' => 'x']);
    dsF_ok(!$r['ok'] && $r['http'] === 404 && $r['message'] === 'Asset not found.' && $exists($a1) && !$archived($a1) && $dev($d1)['revoked_at'] === null, "scope: $do on another department's asset is 404, nothing changed");
}
dsF_ok(rivetAssetLcClientOk($mysqli, $tech, false, $cA) && !rivetAssetLcClientOk($mysqli, $tech, false, $cB) && rivetAssetLcClientOk($mysqli, $admin, true, $cB), 'rivetAssetLcClientOk: restricted tech sees Alpha only, admin sees all');
dsF_ok(!$apply($rmm, $adm, $all, 'archive', 99999999)['ok'], 'a missing asset id is 404');

// ---- archive keeps the device working (the daily job retires it after 30 days); unarchive changes nothing about it
[$a2, $d2] = $mk('lc-archive', $cA);
$r = $apply($rmm, $adm, $all, 'archive', $a2);
$d = $dev($d2);
dsF_ok($r['ok'] && $archived($a2) && $d['retired_at'] === null && $d['revoked_at'] === null && $r['to'] === 'list' && str_contains($r['message'], 'keeps working'), 'archive: asset archived, its device is NOT touched (keeps working), message says it is retired after 30 days');
dsF_ok((int) $one("SELECT COUNT(*) FROM asset_history WHERE asset_history_asset_id = $a2 AND asset_history_status = 'Archived'") === 1
    && (int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'Asset' AND log_action = 'Archive' AND log_entity_id = $a2") === 1, 'archive: history row and asset audit entry');
$r = $apply($rmm, $adm, $all, 'archive', $a2);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'archiving twice is refused (409)');
$r = $apply($rmm, $adm, $all, 'restore', $a2);
$d = $dev($d2);
dsF_ok($r['ok'] && !$archived($a2) && $d['retired_at'] === null && $d['revoked_at'] === null, 'unarchive: asset back, device still working');
$r = $apply($rmm, $adm, $all, 'restore', $a2);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'unarchiving an asset that is not archived is refused');
// a device retired meanwhile stays retired on unarchive, with the re-enrol note
[$a2b, $d2b] = $mk('lc-archive-retired', $cA);
$apply($rmm, $adm, $all, 'archive', $a2b);
$apply($rmm, $adm, $all, 'retire', $a2b);
$r = $apply($rmm, $adm, $all, 'restore', $a2b);
$d = $dev($d2b);
dsF_ok($r['ok'] && $d['retired_at'] !== null && str_contains($r['message'], 're-enrol needed'), 'unarchive after the device was retired: stays retired, message says re-enrol needed');

// ---- archive needs no device right and no remote management (it does not touch the device)
[$a3, $d3] = $mk('lc-archive-nodevice-right', $cA);
$r = $apply($rmm, $tch, $all, 'archive', $a3);
dsF_ok($r['ok'] && $archived($a3) && $dev($d3)['retired_at'] === null, 'archive by a user without rmm.device.manage works (device untouched)');
$r = $apply(null, $adm, $all, 'restore', $a3);
dsF_ok($r['ok'] && !$archived($a3), 'unarchive with remote management off works');

// ---- delete = into the Trash (device untouched); permanent delete from the Trash revokes first and refuses when the revoke fails
[$a4, $d4] = $mk('lc-delete', $cA);
$r = $apply($rmm, $adm, $all, 'delete', $a4, ['confirm_name' => 'wrong']);
dsF_ok(!$r['ok'] && $r['http'] === 422 && $exists($a4) && !$archived($a4) && $dev($d4)['revoked_at'] === null, 'delete: wrong typed confirmation is refused, nothing changed');
$r = $apply($rmm, $adm, $all, 'purge', $a4, ['confirm_name' => 'lc-delete']);
dsF_ok(!$r['ok'] && $r['http'] === 409 && $exists($a4), 'purge of an asset that is not in the Trash is refused');
$r = $apply($rmm, $adm, $all, 'delete', $a4, ['confirm_name' => ' lc-delete ']);
dsF_ok($r['ok'] && $exists($a4) && $archived($a4) && $one("SELECT asset_trashed_at FROM assets WHERE asset_id = $a4") !== null && $dev($d4)['revoked_at'] === null && $r['to'] === 'list' && str_contains($r['message'], 'Trash'), 'delete: asset_trashed_at and asset_archived_at set, device NOT revoked');
dsF_ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'Asset' AND log_action = 'Trash' AND log_entity_id = $a4") === 1 && (int) $one("SELECT COUNT(*) FROM asset_history WHERE asset_history_asset_id = $a4 AND asset_history_status = 'Trashed'") === 1, 'delete: audit entry and history row written');
$r = $apply($rmm, $adm, $all, 'delete', $a4, ['confirm_name' => 'lc-delete']);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'delete of an asset already in the Trash: 409');
$r = $apply($rmm, $adm, $all, 'archive', $a4);
dsF_ok(!$r['ok'] && $r['http'] === 409 && str_contains($r['message'], 'Trash'), 'archive of a trashed asset: refused');
$r = $apply($rmm, $adm, $all, 'restore', $a4);
dsF_ok(!$r['ok'] && $r['http'] === 409 && str_contains($r['message'], 'Trash'), 'unarchive of a trashed asset: refused (restore it from the Trash)');
$r = $apply($rmm, $adm, $all, 'purge', $a4, ['confirm_name' => 'wrong']);
dsF_ok(!$r['ok'] && $r['http'] === 422 && $exists($a4) && $dev($d4)['revoked_at'] === null, 'purge: wrong typed confirmation is refused');
$r = $apply($rmm, $adm, ['edit' => true, 'delete' => false, 'client_ok' => $all['client_ok']], 'purge', $a4, ['confirm_name' => 'lc-delete']);
dsF_ok(!$r['ok'] && $r['http'] === 403 && $exists($a4) && $dev($d4)['revoked_at'] === null, 'purge without the delete level: 403');
$r = $apply($rmm, $tch, $all, 'purge', $a4, ['confirm_name' => 'lc-delete']);
dsF_ok(!$r['ok'] && $exists($a4) && $dev($d4)['revoked_at'] === null && str_contains($r['message'], 'stays in the Trash'), 'purge: revoke refused (no rmm.device.manage) -> asset stays in the Trash, device untouched');
$r = $apply(null, $adm, $all, 'purge', $a4, ['confirm_name' => 'lc-delete']);
dsF_ok(!$r['ok'] && $exists($a4) && $dev($d4)['revoked_at'] === null, 'purge: remote management off with a live device -> refused, asset kept');
$r = $apply($rmm, $adm, $all, 'purge', $a4, ['confirm_name' => 'lc-delete']);
$d = $dev($d4);
dsF_ok($r['ok'] && !$exists($a4) && $d['revoked_at'] !== null && $d['revoked_reason'] === 'asset deleted by Ada Admin' && $r['to'] === 'trash', 'purge: device revoked first (reason "asset deleted by <user>"), then the asset deleted');
dsF_ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'Asset' AND log_action = 'Delete' AND log_entity_id = $a4") === 1, 'purge: asset audit entry written');
// already retired device: purge needs no new revoke and still works with the module off
[$a5, $d5] = $mk('lc-delete-retired', $cA);
$apply($rmm, $adm, $all, 'retire', $a5);
$apply(null, $adm, $all, 'delete', $a5, ['confirm_name' => 'lc-delete-retired']);
$r = $apply(null, $adm, $all, 'purge', $a5, ['confirm_name' => 'lc-delete-retired']);
dsF_ok($r['ok'] && !$exists($a5), 'purge: a device that is already retired does not block the delete');
// restore from the Trash
[$a5b, $d5b] = $mk('lc-trash-restore', $cA);
$apply($rmm, $adm, $all, 'archive', $a5b);
$apply($rmm, $adm, $all, 'delete', $a5b, ['confirm_name' => 'lc-trash-restore']);
$r = $apply($rmm, $adm, ['edit' => true, 'delete' => false, 'client_ok' => $all['client_ok']], 'trash_restore', $a5b);
dsF_ok(!$r['ok'] && $r['http'] === 403, 'restore from the Trash needs the delete level');
$apply($rmm, $adm, $all, 'revoke', $a5b, ['reason' => 'lost']);
$r = $apply($rmm, $adm, $all, 'trash_restore', $a5b);
dsF_ok($r['ok'] && $one("SELECT asset_trashed_at IS NULL AND asset_archived_at IS NULL FROM assets WHERE asset_id = $a5b") == 1 && $dev($d5b)['revoked_at'] !== null && str_contains($r['message'], 're-enrol needed'), 'restore from the Trash: both columns cleared, a revoked device stays revoked, "re-enrol needed"');
$r = $apply($rmm, $adm, $all, 'trash_restore', $a5b);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'restore of an asset that is not in the Trash: 409');

// ---- retire / revoke
[$a6, $d6] = $mk('lc-device', $cA);
$r = $apply($rmm, $adm, $all, 'revoke', $a6, ['reason' => '   ']);
dsF_ok(!$r['ok'] && $r['http'] === 422 && $dev($d6)['revoked_at'] === null, 'revoke: a reason is required');
$r = $apply($rmm, $adm, $all, 'revoke', $a6, ['reason' => str_repeat('r', 300)]);
$d = $dev($d6);
dsF_ok($r['ok'] && $d['revoked_at'] !== null && $d['retired_at'] === null && strlen((string) $d['revoked_reason']) === 100 && $exists($a6) && !$archived($a6), 'revoke: device revoked with the reason (cut to 100), asset untouched');
$r = $apply($rmm, $adm, $all, 'revoke', $a6, ['reason' => 'again']);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'revoke twice is refused (409)');
$r = $apply($rmm, $adm, $all, 'retire', $a6);
dsF_ok($r['ok'] && $dev($d6)['retired_at'] !== null && $exists($a6) && !$archived($a6), 'retire after revoke works and keeps the asset');
$r = $apply($rmm, $adm, $all, 'retire', $a6);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'retire twice is refused (409)');

// ---- non-agent asset: only the ordinary asset actions
[$a7, $d7] = $mk('lc-noagent', $cA, false);
$r = $apply($rmm, $adm, $all, 'retire', $a7);
dsF_ok(!$r['ok'] && $r['http'] === 422, 'retire on an asset without a device: refused (422)');
$items = rivetAssetLcItems(rivetAssetLcLoad($mysqli, $a7), $all, $rmm, $admin);
dsF_ok(array_column($items, 'do') === ['archive', 'delete'], 'menu of a non-agent asset: Archive and Delete only');
$r = $apply(null, $adm, $all, 'archive', $a7);
dsF_ok($r['ok'] && $archived($a7), 'non-agent asset archives with remote management off');
$r = $apply(null, $adm, $all, 'restore', $a7);
dsF_ok($r['ok'] && !$archived($a7) && !str_contains($r['message'], 're-enrol'), 'non-agent asset unarchives, no device note');
$r = $apply(null, $adm, $all, 'delete', $a7, ['confirm_name' => 'lc-noagent']);
dsF_ok($r['ok'] && $exists($a7), 'non-agent asset goes to the Trash with remote management off');
$r = $apply(null, $adm, $all, 'purge', $a7, ['confirm_name' => 'lc-noagent']);
dsF_ok($r['ok'] && !$exists($a7), 'non-agent asset is deleted permanently from the Trash with remote management off (no device to revoke)');

// ---- menu and pills
[$a8, $d8] = $mk('lc-menu <i>"q"</i>', $cA);
$st = rivetAssetLcLoad($mysqli, $a8);
dsF_ok(array_column(rivetAssetLcItems($st, $all, $rmm, $admin), 'do') === ['archive', 'retire', 'revoke', 'delete'], 'menu of a live agent asset (admin): archive, retire, revoke, delete');
dsF_ok(array_column(rivetAssetLcItems($st, $all, $rmm, $tech), 'do') === ['archive', 'delete'], 'device actions are hidden from a user without rmm.device.manage');
dsF_ok(array_column(rivetAssetLcItems($st, ['edit' => false, 'delete' => false, 'client_ok' => $all['client_ok']], $rmm, $admin), 'do') === ['retire', 'revoke'], 'without asset levels only the device actions show');
dsF_ok(array_column(rivetAssetLcItems($st, $all, null, $admin), 'do') === ['archive', 'delete'], 'with remote management off the device actions are hidden');
$html = rivetAssetLcControl($mysqli, $a8, $all, $rmm, $admin, true);
dsF_ok(!str_contains($html, 'data-lc-pill') && str_contains($html, 'data-lc-do="retire"') && str_contains($html, 'data-lc-do="revoke"') && !str_contains($html, 'disabled'), 'live asset: no state pill, every action enabled');
$apply($rmm, $adm, $all, 'archive', $a8);
$apply($rmm, $adm, $all, 'retire', $a8);
$html = rivetAssetLcControl($mysqli, $a8, $all, $rmm, $admin, true);
dsF_ok(str_contains($html, 'data-lc-pill="archived"') && str_contains($html, 'data-lc-pill="retired"') && str_contains($html, 'Unarchive asset') && !str_contains($html, 'Archive asset'), 'archived + retired: Archived and Retired pills, the menu says Unarchive');
dsF_ok(preg_match('/data-lc-do="retire"[^>]*aria-disabled="true"/', $html) === 1 && preg_match('/data-lc-do="revoke"[^>]*aria-disabled="true"/', $html) === 1, 'already-applied device actions are disabled with a reason');
dsF_ok(!str_contains(rivetAssetLcControl($mysqli, $a8, $all, $rmm, $admin, false), 'data-lc-pill="retired"'), 'device pills are left to the device strip when it is shown');
[$a9, $d9] = $mk('lc-revoked', $cA);
$apply($rmm, $adm, $all, 'revoke', $a9, ['reason' => 'lost']);
$html = rivetAssetLcControl($mysqli, $a9, $all, $rmm, $admin, true);
dsF_ok(str_contains($html, 'data-lc-pill="revoked"') && preg_match('/data-lc-do="revoke"[^>]*aria-disabled="true"/', $html) === 1 && preg_match('/data-lc-do="retire"[^>]*href|<a[^>]*data-lc-do="retire"/', $html) === 1, 'revoked: Revoked pill, Revoke disabled, Retire still available');
dsF_ok($html === '' || !str_contains($html, '<script'), 'control html has no raw script');
$apply($rmm, $adm, $all, 'delete', $a9, ['confirm_name' => 'lc-revoked']);
$html = rivetAssetLcControl($mysqli, $a9, $all, $rmm, $admin, true);
dsF_ok(str_contains($html, 'data-lc-pill="trashed"') && !str_contains($html, 'data-lc-pill="archived"') && str_contains($html, 'Restore from Trash') && str_contains($html, 'Delete permanently') && !str_contains($html, 'Unarchive') && !str_contains($html, 'Archive asset') && !str_contains($html, 'Move to Trash'), 'trashed asset: In the Trash pill, menu offers Restore from Trash / Delete permanently only (plus device actions)');
$names = rivetAssetLcControl($mysqli, $a8, $all, $rmm, $admin, true);
dsF_ok(!str_contains($names, '<i>"q"</i>'), 'asset names are never written raw into the menu');
dsF_ok(rivetAssetLcControl($mysqli, 99999999, $all, $rmm, $admin) === '' && rivetAssetLcControl($mysqli, $a1, ['edit' => false, 'delete' => false], null, $tech) === '', 'nothing to show -> empty string');

// ---- handler / modal sources: CSRF, POST only, escaping
$h = file_get_contents($root . '/agent/post/rmm_asset_lifecycle.php');
dsF_ok(str_contains($h, "validateCSRFToken(\$_POST['csrf_token'])") && str_contains($h, "!== 'POST'") && str_contains($h, "defined('FROM_POST_HANDLER')"), 'handler: POST only, CSRF token validated, skipped when included by post.php');
dsF_ok(str_contains($h, 'htmlspecialchars($lc_r[\'message\']'), 'handler: the flash message (incl. Core\'s text) is escaped');
$m = file_get_contents($root . '/agent/modals/asset/asset_lifecycle.php');
dsF_ok(str_contains($m, 'nullable_htmlentities($st[\'asset\'][\'asset_name\'])') && str_contains($m, 'csrf_token') && str_contains($m, 'rivetAssetLcClientOk'), 'modal: names escaped, CSRF field, department check');
foreach ([$a1, $a2, $a2b, $a3, $a5b, $a6, $a8, $a9] as $leftover) { mysqli_query($mysqli, "DELETE FROM endpoint_agent_devices WHERE asset_id = $leftover"); mysqli_query($mysqli, "DELETE FROM assets WHERE asset_id = $leftover"); }
dsF_done();
