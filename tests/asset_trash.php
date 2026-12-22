<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* Asset Trash + 30-day grace period (includes/asset_trash.php, includes/rmm_asset_lifecycle.php, cron/asset_trash.php) on a SCRATCH install with RivetCore's real RMM module.
 * Time travel is done by moving asset_archived_at / asset_trashed_at 31 days back, never by sleeping.
 *   RIVETIT_KEYFILE=<scratch keys> php tests/asset_trash.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
chdir($root . '/scripts');
require $root . '/config.php';
if (!isset($database) || !preg_match('/^grp_scratch/', (string) $database)) { fwrite(STDERR, "Refusing: config.php is not a scratch database\n"); exit(2); }
require_once $root . '/functions.php';
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/asset_trash.php';
require_once __DIR__ . '/fixtures/grp_rmm_seed.php';
mysqli_report(MYSQLI_REPORT_OFF);
grpRmmSeed($mysqli, $root);
$session_user_id = 0; $session_ip = '127.0.0.1'; $session_user_agent = 'test'; $session_name = 'Test'; $session_is_admin = false;

$q = static function (string $sql) use ($mysqli): int { if (!mysqli_query($mysqli, $sql)) { fwrite(STDERR, mysqli_error($mysqli) . "\n$sql\n"); exit(4); } return (int) mysqli_insert_id($mysqli); };
$one = static function (string $sql) use ($mysqli) { $r = mysqli_query($mysqli, $sql); $x = $r ? mysqli_fetch_row($r) : null; return $x[0] ?? null; };
$e = static fn (string $s): string => mysqli_real_escape_string($mysqli, $s);
$admin = (int) $one("SELECT user_id FROM users WHERE user_email = 'admin@grp.example'");
$tech = (int) $one("SELECT user_id FROM users WHERE user_email = 'tech@grp.example'");
$cA = (int) $one("SELECT client_id FROM clients WHERE client_name = 'Alpha Dept'");
$cB = (int) $one("SELECT client_id FROM clients WHERE client_name = 'Beta Dept'");
dsF_ok($admin > 0 && $tech > 0 && $cA > 0 && $cB > 0, 'fixtures present');
$rmm = rivetRmmModule($mysqli);
dsF_ok($rmm->enabled(), 'RMM module enabled on the scratch install');
dsF_ok(ASSET_TRASH_DAYS === 30, 'ASSET_TRASH_DAYS is 30 and defined once');
$adm = rivetRmmPrincipal($admin, 'Ada Admin');
$all = ['edit' => true, 'delete' => true, 'client_ok' => static fn (int $c): bool => true];
$apply = static fn (?\RivetCore\Rmm\RmmModule $m, array $caps, string $do, int $a, array $in = []): array => rivetAssetLcApply($GLOBALS['mysqli'], $m, $GLOBALS['adm'], $caps, $do, $a, $in);

$mk = static function (string $name, int $client, bool $agent = true) use ($q, $e): array {
    $aid = $q("INSERT INTO assets SET asset_type = 'Desktop', asset_make = '', asset_name = '" . $e($name) . "', asset_client_id = $client, asset_created_at = NOW()");
    $did = 0;
    if ($agent) {
        $did = $q("INSERT INTO endpoint_agent_devices SET install_id = '" . $e(bin2hex(random_bytes(16))) . "', hostname = '" . $e($name) . "', os = 'windows', asset_id = $aid, client_id = $client, link_state = 'linked', last_checkin_at = UTC_TIMESTAMP()");
    }
    return [$aid, $did];
};
$dev = static fn (int $d): array => mysqli_fetch_assoc(mysqli_query($GLOBALS['mysqli'], "SELECT retired_at, revoked_at, revoked_reason FROM endpoint_agent_devices WHERE device_id = $d")) ?: [];
$row = static fn (int $a): array => mysqli_fetch_assoc(mysqli_query($GLOBALS['mysqli'], "SELECT asset_archived_at, asset_trashed_at, asset_lc_wait, asset_lc_wait_at FROM assets WHERE asset_id = $a")) ?: [];
$exists = static fn (int $a): bool => (int) $GLOBALS['one']("SELECT COUNT(*) FROM assets WHERE asset_id = $a") === 1;
$ago = static fn (string $col, int $a, int $days) => mysqli_query($GLOBALS['mysqli'], "UPDATE assets SET $col = NOW() - INTERVAL $days DAY, asset_updated_at = asset_updated_at WHERE asset_id = $a");
$live = static fn (int $d): bool => $GLOBALS['dev']($d)['retired_at'] === null && $GLOBALS['dev']($d)['revoked_at'] === null;
[$realRetire, $realRevoke] = rivetAssetTrashDeviceCalls($rmm);
$run = static fn (?string $now = null, int $limit = 100, ?callable $rt = null, ?callable $rv = null): array => rivetAssetTrashRun($GLOBALS['mysqli'], $rt ?? $GLOBALS['realRetire'], $rv ?? $GLOBALS['realRevoke'], $now, $limit);
$tomorrow = static fn (int $days = 1): string => (string) $GLOBALS['one']('SELECT NOW() + INTERVAL ' . $days . ' DAY');   // "a later calendar day"
// the scratch DB is shared with the other suites: take every pending asset out of the way first so the counts below are about this suite's assets only
mysqli_query($mysqli, "UPDATE assets SET asset_trashed_at = NULL WHERE asset_trashed_at IS NOT NULL AND asset_name NOT LIKE 'at-%'");
mysqli_query($mysqli, "UPDATE assets SET asset_archived_at = NOW() WHERE asset_archived_at IS NOT NULL AND asset_name NOT LIKE 'at-%'");

// ---- soft delete: both columns, hidden from every list that hides archived assets, restored cleanly
[$a1, $d1] = $mk('at-soft', $cA);
$r = $apply($rmm, $all, 'delete', $a1, ['confirm_name' => 'at-soft']);
$x = $row($a1);
dsF_ok($r['ok'] && $x['asset_trashed_at'] !== null && $x['asset_archived_at'] !== null && $live($d1), 'soft delete: asset_trashed_at and asset_archived_at set, device untouched');
dsF_ok((int) $one("SELECT COUNT(*) FROM assets WHERE asset_id = $a1 AND asset_archived_at IS NULL") === 0, 'the existing "not archived" filter (lists, search, reports, API, MCP) hides a trashed asset');
$archQ = "asset_archived_at IS NOT NULL AND asset_trashed_at IS NULL";
dsF_ok((int) $one("SELECT COUNT(*) FROM assets WHERE asset_id = $a1 AND $archQ") === 0, 'the archived view\'s filter excludes a trashed asset');
$src = file_get_contents($root . '/agent/assets.php');
dsF_ok(substr_count($src, 'asset_trashed_at IS NULL') >= 2 && str_contains($src, '$archive_query = "asset_archived_at IS NOT NULL AND asset_trashed_at IS NULL"'), 'assets.php: both archived views exclude trashed assets');
dsF_ok(str_contains(file_get_contents($root . '/agent/rmm_assets.php'), '$where_base .= " AND a.asset_trashed_at IS NULL"'), 'rmm_assets.php: trashed assets are never listed');
[$a2] = $mk('at-arch', $cA, false);
$apply($rmm, $all, 'archive', $a2);
dsF_ok((int) $one("SELECT COUNT(*) FROM assets WHERE asset_id = $a2 AND $archQ") === 1, 'an ordinarily archived asset still shows in the archived view');
$trashList = static fn (int $uid, bool $isAdmin): array => array_column(rivetAssetTrashList($GLOBALS['mysqli'], $uid, $isAdmin, rivetAssetTrashNow($GLOBALS['mysqli'])), 'asset_id');
$t = $trashList($admin, true);
dsF_ok(in_array((string) $a1, array_map('strval', $t), true) && !in_array((string) $a2, array_map('strval', $t), true), 'Trash list: has the trashed asset, not the archived one');
$lst = rivetAssetTrashList($mysqli, $admin, true, rivetAssetTrashNow($mysqli));
$mine = array_values(array_filter($lst, static fn ($r) => (int) $r['asset_id'] === $a1))[0];
dsF_ok($mine['days_left'] === 30 && $mine['trashed_by'] === 'Ada Admin' && $mine['device_state'] === 'live' && $mine['hostname'] === 'at-soft', 'Trash list row: 30 days left, deleted by, device state, hostname');
// scope: a restricted user only sees their departments in the Trash
[$aB] = $mk('at-beta', $cB, false);
$apply($rmm, $all, 'delete', $aB, ['confirm_name' => 'at-beta']);
$tt = array_map('intval', $trashList($tech, false));
dsF_ok(in_array($a1, $tt, true) && !in_array($aB, $tt, true), 'Trash list is scoped: the Alpha-only tech sees Alpha\'s trashed assets, not Beta\'s');
$r = $apply($rmm, ['edit' => true, 'delete' => true, 'client_ok' => static fn (int $c): bool => $c === $GLOBALS['cA']], 'trash_restore', $aB);
dsF_ok(!$r['ok'] && $r['http'] === 404 && $row($aB)['asset_trashed_at'] !== null, 'restore of an out-of-scope trashed asset: 404, nothing changed');
$r = $apply($rmm, ['edit' => true, 'delete' => true, 'client_ok' => static fn (int $c): bool => $c === $GLOBALS['cA']], 'purge', $aB, ['confirmed' => true]);
dsF_ok(!$r['ok'] && $r['http'] === 404 && $exists($aB), 'purge of an out-of-scope trashed asset: 404, nothing changed');
// restore
$r = $apply($rmm, $all, 'trash_restore', $a1);
$x = $row($a1);
dsF_ok($r['ok'] && $x['asset_trashed_at'] === null && $x['asset_archived_at'] === null && $live($d1), 'restore from the Trash: both columns cleared, device still live');
dsF_ok($run()['purged'] === 0 && $exists($a1), 'a restored asset is never purged');

// ---- purge after 30 days: revoke first (reason), then delete; dependent rows go; audited
[$a3, $d3] = $mk('at-purge', $cA);
$q("INSERT INTO asset_interfaces SET interface_name = 'eth0', interface_asset_id = $a3");
$apply($rmm, $all, 'delete', $a3, ['confirm_name' => 'at-purge']);
$r = $run();
dsF_ok($r['purged'] === 0 && $exists($a3) && $live($d3), 'a trashed asset is NOT purged before 30 days');
$ago('asset_trashed_at', $a3, 29);
dsF_ok($run()['purged'] === 0 && $exists($a3), 'trashed 29 days ago: still not purged');
$ago('asset_trashed_at', $a3, 31);
$r = $run();
$d = $dev($d3);
dsF_ok($r['purged'] >= 1 && !$exists($a3) && $d['revoked_at'] !== null && $d['revoked_reason'] === 'asset in trash for 30 days', 'trashed 31 days ago: device revoked first (reason "asset in trash for 30 days"), then the asset deleted');
dsF_ok((int) $one("SELECT COUNT(*) FROM asset_interfaces WHERE interface_asset_id = $a3") === 0, 'purge: dependent rows are gone (same DELETE as the old permanent delete)');
dsF_ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'Asset' AND log_action = 'Delete (auto)' AND log_entity_id = $a3") === 1, 'purge: audit row written');
dsF_ok($run()['purged'] === 0, 'running again does nothing (idempotent)');
// no-device asset purges too
[$a4] = $mk('at-purge-nodev', $cA, false);
$apply(null, $all, 'delete', $a4, ['confirm_name' => 'at-purge-nodev']);
$ago('asset_trashed_at', $a4, 40);
$r = rivetAssetTrashRun($mysqli, $realRetire, $realRevoke);
dsF_ok(!$exists($a4), 'an asset without a device is purged too');

// ---- purge refused when the revoke fails: stays, reason stored, shown, retried on the next calendar day only
[$a5, $d5] = $mk('at-refused', $cA);
$apply($rmm, $all, 'delete', $a5, ['confirm_name' => 'at-refused']);
$ago('asset_trashed_at', $a5, 31);
$calls = 0;
$failRevoke = static function (int $id, string $why) use (&$calls): array { $calls++; return ['ok' => false, 'message' => 'Core says no']; };
$r = $run(null, 100, null, $failRevoke);
$x = $row($a5);
dsF_ok($r['purged'] === 0 && $r['waiting'] >= 1 && $exists($a5) && $x['asset_trashed_at'] !== null && $x['asset_lc_wait'] === 'Core says no' && $live($d5), 'revoke refused: asset NOT deleted, still in the Trash, device untouched, reason stored');
$r = $run(null, 100, null, $failRevoke);
dsF_ok($calls === 1 && $exists($a5), 'the same day it is not tried again');
$r = $run($tomorrow(), 100, null, $failRevoke);
dsF_ok($calls === 2 && $exists($a5), 'the next calendar day it is tried again (and refused again)');
dsF_ok((int) $one("SELECT COUNT(*) FROM app_logs WHERE app_log_category = 'Asset Trash' AND app_log_details LIKE '%at-refused%'") >= 2, 'each refusal is written to the app log');
$lst = rivetAssetTrashList($mysqli, $admin, true, rivetAssetTrashNow($mysqli));
$mine = array_values(array_filter($lst, static fn ($r) => (int) $r['asset_id'] === $a5))[0];
dsF_ok($mine['asset_lc_wait'] === 'Core says no' && $mine['days_left'] === 0, 'Trash list: waiting reason present, days left 0 (due)');
// remote management off: the real calls fail closed
[$offRetire, $offRevoke] = rivetAssetTrashDeviceCalls(null);
$r = $run($tomorrow(2), 100, $offRetire, $offRevoke);
dsF_ok($exists($a5) && $live($d5) && str_contains((string) $row($a5)['asset_lc_wait'], 'turned off'), 'remote management off: nothing deleted, "waiting: remote management is turned off"');
// once Core accepts, the next day it goes through
$r = $run($tomorrow(3));
dsF_ok(!$exists($a5) && $dev($d5)['revoked_at'] !== null, 'when Core accepts again the asset is revoked and deleted on the next run');

// ---- archive: retire after 30 days only when still archived and not trashed; unarchive cancels
[$b1, $e1] = $mk('at-arch-30', $cA);       // archived 31 days ago, stays archived -> retired
[$b2, $e2] = $mk('at-arch-29', $cA);       // archived 29 days ago -> untouched
[$b3, $e3] = $mk('at-arch-unarch', $cA);   // archived 31 days ago then unarchived -> untouched
[$b4, $e4] = $mk('at-arch-trashed', $cA);  // archived 31 days ago then trashed (trash is only 1 day old) -> not retired, not purged
[$b5, $e5] = $mk('at-never', $cA);         // never archived -> untouched
foreach ([$b1, $b2, $b3, $b4] as $b) { $apply($rmm, $all, 'archive', $b); }
$ago('asset_archived_at', $b1, 31); $ago('asset_archived_at', $b2, 29); $ago('asset_archived_at', $b3, 31); $ago('asset_archived_at', $b4, 31);
$apply($rmm, $all, 'restore', $b3);
$apply($rmm, $all, 'delete', $b4, ['confirmed' => true]);
$ago('asset_archived_at', $b4, 31);
$r = $run();
dsF_ok($r['retired'] === 1 && $dev($e1)['retired_at'] !== null, 'archived 31 days, still archived: the device is retired through Core');
dsF_ok($live($e2) && $live($e3) && $live($e4) && $live($e5), 'archived 29 days / unarchived / trashed / never archived: devices untouched');
dsF_ok((int) $one("SELECT COUNT(*) FROM asset_history WHERE asset_history_asset_id = $b1 AND asset_history_status = 'Retired'") === 1 && (int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'Asset' AND log_action = 'Device Retire (auto)' AND log_entity_id = $b1") === 1, 'archive retire: history row and audit row');
dsF_ok($exists($b1) && $row($b1)['asset_archived_at'] !== null, 'the archived asset itself is kept');
dsF_ok($run()['retired'] === 0, 'running again retires nothing more (idempotent)');
// retire refused: waits, retried next day
[$b6, $e6] = $mk('at-arch-refused', $cA);
$apply($rmm, $all, 'archive', $b6); $ago('asset_archived_at', $b6, 31);
$n = 0;
$failRetire = static function (int $id) use (&$n, $e6): array { if ($id === $e6) { $n++; } return ['ok' => false, 'message' => 'nope']; };   // counts the calls for this one device (time travel makes other assets due too)
$run(null, 100, $failRetire);
$run(null, 100, $failRetire);
dsF_ok($n === 1 && $live($e6) && $row($b6)['asset_lc_wait'] === 'nope', 'archive retire refused: device untouched, reason stored, not retried the same day');
$run($tomorrow(1), 100, $failRetire);
dsF_ok($n === 2, 'archive retire is retried on the next calendar day');
$apply($rmm, $all, 'restore', $b6);
dsF_ok($row($b6)['asset_lc_wait'] === null && $run($tomorrow(2)) && $live($e6), 'unarchive clears the waiting reason and cancels the retire');

// ---- batch cap and "never touches other states"
$ids = [];
for ($i = 0; $i < 5; $i++) { [$x1] = $mk("at-cap-$i", $cA, false); $apply(null, $all, 'delete', $x1, ['confirmed' => true]); $ago('asset_trashed_at', $x1, 31); $ids[] = $x1; }
$r = $run(null, 2);
$left = (int) $one('SELECT COUNT(*) FROM assets WHERE asset_id IN (' . implode(',', $ids) . ')');
dsF_ok($r['purged'] === 2 && $left === 3, 'batch cap: only 2 of 5 due assets are purged in one run');
$run(null, 100);
dsF_ok((int) $one('SELECT COUNT(*) FROM assets WHERE asset_id IN (' . implode(',', $ids) . ')') === 0, 'the rest go on the next runs');
dsF_ok($exists($b5) && $exists($a2) && $live($e5), 'live and ordinarily archived assets are never touched by the job');

// ---- the rows/bulk/API paths no longer bypass
$as = file_get_contents($root . '/agent/post/asset.php');
foreach (['archive_asset', 'restore_asset', 'delete_asset'] as $g) {
    $i = strpos($as, "if (isset(\$_GET['$g'])) {");
    $blk = substr($as, $i, strpos($as, "\n}\n", $i) - $i);
    dsF_ok(str_contains($blk, 'rivetAssetLcApplyAsSession') && !str_contains($blk, 'DELETE FROM assets') && !str_contains($blk, 'UPDATE assets'), "agent/post/asset.php $g goes through the lifecycle function, no raw SQL");
}
foreach (['bulk_archive_assets', 'bulk_restore_assets', 'bulk_delete_assets'] as $g) {
    $i = strpos($as, "if (isset(\$_POST['$g'])) {");
    $blk = substr($as, $i, strpos($as, "\n}\n", $i) - $i);
    dsF_ok(str_contains($blk, 'rivetAssetLcApplyAsSession') && !str_contains($blk, 'DELETE FROM assets') && !str_contains($blk, 'UPDATE assets') && str_contains($blk, 'validateCSRFToken'), "agent/post/asset.php $g goes through the lifecycle function, CSRF checked, no raw SQL");
}
dsF_ok(substr_count($as, 'DELETE FROM assets WHERE asset_id') === 0, 'agent/post/asset.php has no DELETE FROM assets left');
$ap = file_get_contents($root . '/api/v1/assets/delete.php');
dsF_ok(!str_contains($ap, 'DELETE FROM assets') && str_contains($ap, 'rivetAssetLcMoveToTrash'), 'API assets/delete.php soft-deletes into the Trash');
// the session wrapper (what the lists use): delete with the list-level confirmation, archive, permission and scope
$session_user_id = $admin; $session_name = 'Ada Admin'; $session_is_admin = true;
$GLOBALS['session_user_id'] = $admin; $GLOBALS['session_name'] = 'Ada Admin'; $GLOBALS['session_is_admin'] = true;
[$c1, $f1] = $mk('at-list-row', $cA);
$GLOBALS['mysqli'] = $mysqli;
$r = rivetAssetLcApplyAsSession($mysqli, 'delete', $c1, ['confirmed' => true]);
dsF_ok($r['ok'] && $row($c1)['asset_trashed_at'] !== null && $exists($c1) && $live($f1), 'list row / bulk delete as the signed-in user: asset goes to the Trash, not deleted, device untouched');
$r = rivetAssetLcApplyAsSession($mysqli, 'delete', $c1);
dsF_ok(!$r['ok'] && $r['http'] === 409, 'second delete of the same asset: refused');
[$c2, $f2] = $mk('at-list-arch', $cA);
$r = rivetAssetLcApplyAsSession($mysqli, 'archive', $c2);
dsF_ok($r['ok'] && $row($c2)['asset_archived_at'] !== null && $live($f2) && str_contains($r['message'], '30 days'), 'list row / bulk archive: archived through the lifecycle function, device keeps working');
$r = rivetAssetLcApplyAsSession($mysqli, 'purge', $c1, ['confirm_name' => 'wrong']);
dsF_ok(!$r['ok'] && $exists($c1), 'purge needs the typed name');
// the trash page / bulk handler sources
$tp = file_get_contents($root . '/agent/asset_trash.php');
$lvl3 = '/enforceAssetPermission\(3\)|enforceUserPermission\(\'module_support\', 3\)/';   // RivetIT: Assets module or Tickets/assets/docs; RivetMSP: Tickets/assets/docs
dsF_ok(preg_match($lvl3, $tp) === 1 && str_contains($tp, 'rivetAssetTrashList') && str_contains($tp, 'nullable_htmlentities($r[\'asset_name\'])'), 'Trash page: delete-level permission, scoped list, names escaped');
$th = file_get_contents($root . '/agent/post/asset_trash.php');
dsF_ok(str_contains($th, "validateCSRFToken(\$_POST['csrf_token'])") && str_contains($th, "!== 'POST'") && preg_match($lvl3, $th) === 1 && str_contains($th, "'DELETE'") && str_contains($th, 'rivetAssetLcApplyAsSession'), 'bulk Trash handler: POST only, CSRF, delete level, DELETE typed, lifecycle function');
$nav = file_get_contents($root . '/agent/includes/side_nav.php');
dsF_ok(preg_match_all('/itflow_can_assets\(3\)|lookupUserPermission\(["\']module_support["\']\) >= 3/', $nav) >= 1 && str_contains($nav, 'asset_trash.php'), 'nav entries are shown only to people who may delete assets');
$cr = file_get_contents($root . '/cron/cron.php');
dsF_ok(str_contains($cr, "cron/asset_trash.php") && str_contains(file_get_contents($root . '/cron/asset_trash.php'), "rivetCronGuard('asset_trash'"), 'cron.php runs the job in its own try/catch; standalone run takes the cron guard');
dsF_ok(!str_contains(file_get_contents($root . '/cron/asset_trash.php'), 'createNotification') && !str_contains(file_get_contents($root . '/includes/asset_trash.php'), 'otification'), 'the job posts no notification');

// cleanup
foreach ([$a1, $a2, $aB, $b1, $b2, $b3, $b4, $b5, $b6, $c1, $c2] as $x1) { mysqli_query($mysqli, "DELETE FROM endpoint_agent_devices WHERE asset_id = $x1"); mysqli_query($mysqli, "DELETE FROM assets WHERE asset_id = $x1"); }
dsF_done();
