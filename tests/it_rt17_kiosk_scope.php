<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT17 lane C kiosk: (1) kiosk_asset_options names no other department's device on an in-scope asset; (2) a bulk batch is ONE transaction (a mid-batch failure leaves no orphan code, revokes
 * nothing, writes no audit row) and the same asset twice is refused up front; (3) reissue / set_mode / fleet_list do not return asset or owner names to a role without Assets access;
 * (4) pin_clear_pause / pin_sources_refresh are refused for a scoped user BEHAVIOURALLY (not by reading the source). SCRATCH DATABASE ONLY.
 * (header of the round-16 test follows)
 *   - kiosk_enroll_codes: a batch the per-item rules would refuse (scoped user, unlisted item, no department; past expiry) writes NOTHING, replace:true revokes nothing
 *   - a device of another department on an in-scope asset can neither be replaced nor named (409 without label/kiosk_id)
 *   - pin_clear_pause / pin_sources_refresh really call requireUnscoped (anchored inside each function body) and requireUnscoped refuses a scoped Ctx
 *   - kiosk_list hides asset name / serial / owner name from a role without Assets access (source anchored: needs a web session to run)
 * SCRATCH DATABASE ONLY.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') { fwrite(STDERR, "set RIVETIT_TEST_DB=1\n"); exit(2); }
if (!preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
$root = dirname(__DIR__);
$cfgText = @file_get_contents("$root/config.php");
if (!$cfgText || !preg_match('/\$database\s*=\s*[\'"]' . preg_quote(getenv('RIVETIT_TEST_DB_NAME'), '/') . '[\'"]/', $cfgText)) {
    fwrite(STDERR, "Refusing: config.php must point at the same scratch database\n"); exit(2);
}
mysqli_report(MYSQLI_REPORT_OFF);
date_default_timezone_set('UTC');
$_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'rt17-test';
require_once "$root/config.php";
require_once "$root/functions.php";
require_once "$root/vendor/autoload.php";
$db = $mysqli;
if (!preg_match('/scratch/i', (string) ($db->query('SELECT DATABASE()')->fetch_row()[0] ?? ''))) { fwrite(STDERR, "Refusing: connected database is not a scratch one\n"); exit(2); }
$db->query("SET SESSION sql_mode=''");
$GLOBALS['mysqli'] = $db;
$session_user_id = 0; $session_ip = '127.0.0.1'; $session_user_agent = 'test';
require_once "$root/includes/database_version.php";

use ITFlow\Training\Api\ApiException;
use ITFlow\Training\Core\Ctx;
use ITFlow\Training\Core\TrainingSettings;
use ITFlow\Training\Kiosk\Core\KioskAuth;
use ITFlow\Training\Kiosk\Core\KioskKeys;
use ITFlow\Training\Kiosk\Core\KTime;
use ITFlow\Training\Kiosk\Device\DeviceEnrollment;
use ITFlow\Training\Kiosk\Pin\PinAdmin;
use ITFlow\Training\Api\ApiContext;
use ITFlow\Training\Api\KioskAdminActions;

$q = fn(string $sql) => $db->query($sql);
$one = fn(string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$fails = 0; $passes = 0;
$ok = function (bool $c, string $l) use (&$fails, &$passes) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $c ? $passes++ : $fails++; };
register_shutdown_function(function () use (&$fails, &$passes) { echo "\n$passes passed, $fails failed\n"; if ($fails) { exit(1); } });

$base = 'https://scratch.local';
$admin = new Ctx($db, 1, true, 3, $base, TrainingSettings::fromDb($db), 'test');
$scoped = new Ctx($db, 7, false, 2, $base, TrainingSettings::fromDb($db), 'test');
$keys = KioskKeys::fromSecret(str_repeat('k', 48));
$de = new DeviceEnrollment($scoped, $keys);
$adm = new DeviceEnrollment($admin, $keys);

foreach (['training_kiosk_sessions', 'training_kiosks', 'training_learner_credentials', 'assets', 'contacts', 'user_client_permissions', 'clients'] as $t) { $q("DELETE FROM $t"); }
$q("DROP TRIGGER IF EXISTS rt17_boom");
register_shutdown_function(function () use ($q) { $q("DROP TRIGGER IF EXISTS rt17_boom"); foreach (['training_kiosks', 'assets', 'contacts', 'user_client_permissions', 'clients'] as $t) { $q("DELETE FROM $t"); } $q("DELETE FROM user_role_permissions WHERE user_role_id IN (9171, 9172)"); $q("DELETE FROM user_roles WHERE role_id IN (9171, 9172)"); $q("DELETE FROM logs WHERE log_description LIKE '%RT17%'"); });
$q("INSERT INTO clients SET client_id=1, client_name='Dept A'"); $q("INSERT INTO clients SET client_id=2, client_name='Dept B'");
$q("INSERT INTO user_client_permissions SET user_id=7, client_id=1");
foreach ([[11, 1, 'A-tab', 'SA1'], [12, 2, 'B-tab', 'SB1'], [13, 1, 'A-tab2', 'SA2'], [14, 1, 'A-tab3', 'SA3'], [15, 1, 'A-tab4', 'SA4'], [16, 1, 'A-tab5', 'SA5']] as [$id, $cl, $nm, $sn]) {
    $q("INSERT INTO assets SET asset_id=$id, asset_type='Tablet', asset_name='$nm', asset_serial='$sn', asset_client_id=$cl");
}
$hashOf = fn() => KioskAuth::tokenHash(KioskAuth::newToken());
// 22: Dept A device on asset 11 (in scope). 23: a Dept-B-default device sitting on Dept A asset 13.
$q("INSERT INTO training_kiosks SET kiosk_id=22, kiosk_asset_id=11, kiosk_label='RT17 A kiosk', kiosk_status='active', kiosk_default_client_id=1, kiosk_token_hash='" . $hashOf() . "', kiosk_enrolled_at_utc='" . KTime::now() . "', kiosk_enroll_method='setup_code'");
$q("INSERT INTO training_kiosks SET kiosk_id=23, kiosk_asset_id=13, kiosk_label='RT17 B-default secret', kiosk_status='active', kiosk_default_client_id=2, kiosk_token_hash='" . $hashOf() . "', kiosk_enrolled_at_utc='" . KTime::now() . "', kiosk_enroll_method='setup_code'");
$thrown = function (callable $fn): ?\Throwable { try { $fn(); } catch (\Throwable $e) { return $e; } return null; };
$cnt = fn() => (int) $one("SELECT COUNT(*) FROM training_kiosks");
$st = fn(int $id) => (string) $one("SELECT kiosk_status FROM training_kiosks WHERE kiosk_id=$id");
$auditRows = fn() => (int) $one("SELECT COUNT(*) FROM logs WHERE log_description LIKE '%setup code for training device \"RT17%'");

// ---- 1. asset_options: no other department's device is named
$byId = function (array $rows): array { $o = []; foreach ($rows as $r) { $o[$r['asset_id']] = $r; } return $o; };
$a = $byId($de->assetOptions(''));
$ok(isset($a[13]) && !str_contains(json_encode($a[13]['active_kiosk']), 'secret') && ($a[13]['active_kiosk']['elsewhere'] ?? false) === true && ($a[13]['active_kiosk']['id'] ?? -1) === 0,
    'O1: a scoped user sees asset 13 as enrolled elsewhere, with no label and no kiosk id of the other department\'s device');
$ok(isset($a[11]) && ($a[11]['active_kiosk']['label'] ?? '') === 'RT17 A kiosk' && ($a[11]['active_kiosk']['id'] ?? 0) === 22, 'O2: an in-scope device keeps its label and id');
$b = $byId($adm->assetOptions(''));
$ok(($b[13]['active_kiosk']['label'] ?? '') === 'RT17 B-default secret', 'O3: an unscoped admin still sees every device label');

// ---- 2. the same asset twice
$before = $cnt();
$e = $thrown(fn() => $de->issueCodes([['label' => 'RT17 dup1', 'asset_id' => 14], ['label' => 'RT17 dup2', 'asset_id' => 14]], 1, null, false));
$ok($e instanceof ApiException && $e->http === 422 && $cnt() === $before, 'D1: the same asset listed twice is refused (422) and nothing is written');
$e = $thrown(fn() => $de->issueCodes([['label' => 'RT17 dup1', 'asset_id' => 14], ['label' => 'RT17 dup2', 'asset_id' => 14]], 1, null, true));
$ok($e instanceof ApiException && $e->http === 422 && $cnt() === $before, 'D2: ... also with replace');

// ---- 3. a failure AFTER the prechecks rolls the whole batch back (a trigger stands in for an asset archived by another admin between the precheck and the loop)
$q("CREATE TRIGGER rt17_boom BEFORE INSERT ON training_kiosks FOR EACH ROW BEGIN IF NEW.kiosk_label = 'RT17 boom' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rt17 boom'; END IF; END");
$auditBefore = $auditRows();
$e = $thrown(fn() => $de->issueCodes([['label' => 'RT17 ok-1', 'asset_id' => 14], ['label' => 'RT17 ok-2', 'asset_id' => 15], ['label' => 'RT17 boom']], 1, null, false));
$ok($e !== null, 'T1: the batch fails at its last item (' . ($e ? get_class($e) : 'no error') . ')');
$ok($cnt() === $before, 'T2: ... and the earlier items left NO orphan pending code (rows ' . $cnt() . ' vs ' . $before . ')');
$e = $thrown(fn() => $de->issueCodes([['label' => 'RT17 repl', 'asset_id' => 11], ['label' => 'RT17 boom']], 1, null, true));
$ok($e !== null && $st(22) === 'active', 'T3: with replace, the earlier item did not revoke the live device on asset 11 (status ' . $st(22) . ')');
$ok($auditRows() === $auditBefore, 'T4: a rolled-back batch wrote no "Issued a setup code" audit/log row');
$e = $thrown(fn() => $de->issueCodes([['label' => 'RT17 good-1', 'asset_id' => 14], ['label' => 'RT17 good-2', 'asset_id' => 15]], 1, null, false));
$ok($e === null && $cnt() === $before + 2, 'T5: a clean batch still commits both items');
$ok($auditRows() === $auditBefore + 2, 'T6: ... and writes one audit/log row per item after the commit (' . ($auditRows() - $auditBefore) . ')');
$q("DROP TRIGGER IF EXISTS rt17_boom");

// ---- 4. owner / asset names for a role without Assets access (real roles in the scratch DB; module_training_kiosk full for both, Assets only for the first)
$q("DELETE FROM user_role_permissions WHERE user_role_id IN (9171, 9172)"); $q("DELETE FROM user_roles WHERE role_id IN (9171, 9172)");
// the modules table is seeded by db.sql but an earlier test of a gate run may have emptied it: make the two rows this test needs exist, and remove the ones it made
$madeModules = [];
foreach (['module_training_kiosk', 'module_assets'] as $mn) {
    if ((int) $one("SELECT COUNT(*) FROM modules WHERE module_name = '$mn'") === 0) { $q("INSERT INTO modules SET module_name = '$mn', module_description = 'rt17'"); $madeModules[] = $mn; }
}
register_shutdown_function(function () use ($q, &$madeModules) { foreach ($madeModules as $mn) { $q("DELETE FROM modules WHERE module_name = '$mn'"); } });
$mod = fn(string $n) => (int) $one("SELECT module_id FROM modules WHERE module_name = '$n'");
$q("INSERT INTO user_roles SET role_id = 9171, role_name = 'RT17 kiosk+assets', role_is_admin = 0");
$q("INSERT INTO user_roles SET role_id = 9172, role_name = 'RT17 kiosk only', role_is_admin = 0");
foreach ([9171, 9172] as $rid) { $q("INSERT INTO user_role_permissions SET user_role_id = $rid, module_id = " . $mod('module_training_kiosk') . ", user_role_permission_level = 3"); }
$q("INSERT INTO user_role_permissions SET user_role_id = 9171, module_id = " . $mod('module_assets') . ", user_role_permission_level = 1");
$GLOBALS['session_is_admin'] = false;
$scrub = new ReflectionMethod(KioskAdminActions::class, 'scrubPersonal'); $scrub->setAccessible(true);
$GLOBALS['session_user_role'] = 9171;
$ok($scrub->invoke(null, ['id' => 5, 'name' => 'Pat Owner']) === ['id' => 5, 'name' => 'Pat Owner'], 'P1: a role with Assets access gets the owner name');
$GLOBALS['session_user_role'] = 9172;
$ok($scrub->invoke(null, ['id' => 5, 'name' => 'Pat Owner']) === ['id' => 5, 'name' => ''] && $scrub->invoke(null, null) === null, 'P2: a kiosk-only role gets the contact id and a blank name (reissue / set_mode)');
// fleet_list: a pending fleet device that matched an asset
$q("INSERT INTO training_kiosks SET kiosk_id=31, kiosk_asset_id=14, kiosk_label='RT17 fleet dev', kiosk_status='pending', kiosk_enroll_method='fleet', kiosk_default_client_id=1, kiosk_fleet_serial='FSN1'");
$a0 = new ApiContext('GET', []);
$fl = KioskAdminActions::fleetList($admin, $a0);
$p = array_values(array_filter($fl['pending'], fn($r) => $r['id'] === 31))[0] ?? null;
$ok($fl['can_assets'] === false && $p !== null && ($p['asset']['name'] ?? 'x') === '' && ($p['asset']['id'] ?? 0) === 14 && ($p['serial'] ?? '') === 'FSN1', 'P3: fleet_list for a kiosk-only role: the matched asset\'s name is blank, its id and the device serial stay');
$GLOBALS['session_user_role'] = 9171;
$fl = KioskAdminActions::fleetList($admin, $a0);
$p = array_values(array_filter($fl['pending'], fn($r) => $r['id'] === 31))[0] ?? null;
$ok($fl['can_assets'] === true && ($p['asset']['name'] ?? '') === 'A-tab3', 'P4: ... with Assets access the name is shown');

// ---- 5. the install-wide PIN controls refuse a scoped user when CALLED (the round-15/16 tests read the source for this)
$GLOBALS['session_user_role'] = 9172;
$r = $thrown(fn() => KioskAdminActions::pinClearPause($scoped, new ApiContext('POST', ['reason' => 'rt17 behavioural check'])));
$ok($r instanceof ApiException && $r->http === 403, 'R1: pin_clear_pause called with a scoped Ctx is refused with 403');
$r = $thrown(fn() => KioskAdminActions::pinSourcesRefresh($scoped, new ApiContext('POST', [])));
$ok($r instanceof ApiException && $r->http === 403, 'R2: pin_sources_refresh called with a scoped Ctx is refused with 403 (before any Odoo call)');
