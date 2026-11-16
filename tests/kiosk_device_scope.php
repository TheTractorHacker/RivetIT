<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-161: Devices & PINs actions respect the user's department scope (asset picker, enroll, revoke, reissue, expiry, list).
 *
 * SCRATCH DATABASE ONLY (same refusal rules as tests/endpoint_agent_lib.php):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/kiosk_device_scope.php
 * config.php must point at the same scratch database. Never run against a live database.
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
$_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'pinlock-test';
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
use ITFlow\Training\Kiosk\Core\KioskCtx;
use ITFlow\Training\Kiosk\Core\KioskKeys;
use ITFlow\Training\Kiosk\Core\KioskSettings;
use ITFlow\Training\Kiosk\Core\KTime;
use ITFlow\Training\Kiosk\Device\FleetEnrollment;
use ITFlow\Training\Kiosk\Device\FleetLinks;

$q = fn(string $sql) => $db->query($sql);
$one = fn(string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$fails = 0; $passes = 0;
$ok = function (bool $c, string $l) use (&$fails, &$passes) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $c ? $passes++ : $fails++; };
register_shutdown_function(function () use (&$fails, &$passes) { echo "\n$passes passed, $fails failed\n"; });
/** The ApiException a closure throws, or null. */
$thrown = function (callable $fn): ?ApiException { try { $fn(); } catch (ApiException $e) { return $e; } return null; };

$base = 'https://scratch.local';
$admin = new Ctx($db, 1, true, 3, $base, TrainingSettings::fromDb($db), 'test');
$scoped = new Ctx($db, 7, false, 1, $base, TrainingSettings::fromDb($db), 'test');   // level 1: sees only user_client_permissions departments
$ks = KioskSettings::fromDb($db);
$keys = KioskKeys::fromSecret(str_repeat('k', 48));
$kctx = fn(?array $device = null) => new KioskCtx(new Ctx($db, 0, false, 0, $base, TrainingSettings::fromDb($db), 'fleet-test-ua'), $ks, $keys, $device, null, 'en', (int) hrtime(true));
$redeem = fn($token, $sn = null, ?array $device = null) => FleetEnrollment::redeem($kctx($device), $token, $sn);



use ITFlow\Training\Kiosk\Device\DeviceEnrollment;
foreach (['training_kiosk_sessions', 'training_kiosks', 'assets', 'user_client_permissions', 'clients'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO clients SET client_id=1, client_name='Dept A'"); $q("INSERT INTO clients SET client_id=2, client_name='Dept B'");
$q("INSERT INTO user_client_permissions SET user_id=7, client_id=1");
$q("INSERT INTO assets SET asset_id=11, asset_type='Tablet', asset_name='A-tab', asset_serial='SA1', asset_client_id=1");
$q("INSERT INTO assets SET asset_id=12, asset_type='Tablet', asset_name='B-tab', asset_serial='SB1', asset_client_id=2");
$tok = KioskAuth::newToken();
$q("INSERT INTO training_kiosks SET kiosk_id=21, kiosk_asset_id=12, kiosk_label='B kiosk', kiosk_status='active', kiosk_default_client_id=2, kiosk_token_hash='" . KioskAuth::tokenHash($tok) . "', kiosk_enrolled_at_utc='" . KTime::now() . "', kiosk_enroll_method='code'");
$scopedDev = new DeviceEnrollment($scoped, $keys);
$adminDev = new DeviceEnrollment($admin, $keys);
$names = fn(array $rows) => array_column($rows, 'name');
$ok($names($scopedDev->assetOptions('tab')) === ['A-tab'], 'IT-DS-161: the asset picker lists only the scoped user\'s departments');
$ok(count($adminDev->assetOptions('tab')) === 2, 'an unscoped user still sees every department');
$e = $thrown(fn() => $scopedDev->enrollHere(12, 'x', 0, true));
$ok($e !== null && $e->http === 404, 'IT-DS-161: cannot enroll (or replace) another department\'s asset');
$e = $thrown(fn() => $scopedDev->revoke(21, 'no reason given'));
$ok($e !== null && $e->http === 404 && $one("SELECT kiosk_status FROM training_kiosks WHERE kiosk_id=21") === 'active', 'IT-DS-161: cannot revoke another department\'s device');
$e = $thrown(fn() => $scopedDev->reissue(21));
$ok($e !== null && $e->http === 404, 'IT-DS-161: cannot re-key another department\'s device');
$adminDev->revoke(21, 'admin revoke test');
$ok($one("SELECT kiosk_status FROM training_kiosks WHERE kiosk_id=21") === 'revoked', 'an unscoped user can still revoke');
