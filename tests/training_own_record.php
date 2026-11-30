<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-163: the own-record rule recognises an agent's own employee contact (by email) and is applied to extend/waive/reset/retake/unwaive/unlock/award.
 *
 * SCRATCH DATABASE ONLY (same refusal rules as tests/endpoint_agent_lib.php):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/training_own_record.php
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





use ITFlow\Training\Records\RecordRules;
foreach (['contacts', 'users'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO users SET user_id=5, user_name='Agent Al', user_email='al@x.test', user_password='x', user_type=1, user_status=1");
$q("INSERT INTO contacts SET contact_id=80, contact_name='Agent Al', contact_email='AL@x.test', contact_user_id=0");
$q("INSERT INTO contacts SET contact_id=81, contact_name='Other', contact_email='other@x.test', contact_user_id=0");
$q("INSERT INTO contacts SET contact_id=82, contact_name='Linked', contact_email='zz@x.test', contact_user_id=5");
$l2 = new Ctx($db, 5, false, 2, $base, TrainingSettings::fromDb($db), 'test');
$l3 = new Ctx($db, 5, false, 3, $base, TrainingSettings::fromDb($db), 'test');
$own = fn(Ctx $c, int $cid, ?string $n) => $thrown(fn() => RecordRules::notOwn($c, $db, $cid, $n));
$e = $own($l2, 80, 'whatever long note');
$ok($e !== null && $e->errCode === 'own_record', 'IT-DS-163: a level-2 agent is refused on their own employee contact (matched by email)');
$ok($own($l2, 82, null) !== null, 'the contact_user_id link still counts');
$ok($own($l2, 81, null) === null, 'another person is fine');
$ok($own($l3, 80, 'short') !== null && $own($l3, 80, 'a proper explanation note') === null, 'level 3 needs a note of at least 10 characters on their own record');
$src = fn(string $f) => (string) file_get_contents(__DIR__ . '/../src/Training/Api/' . $f);
foreach (['AssignActions.php', 'AssignResetActions.php', 'RunAdminActions.php', 'AwardActions.php'] as $f) {
    $ok(str_contains($src($f), 'notOwn('), "IT-DS-163: $f applies the own-record rule");
}
