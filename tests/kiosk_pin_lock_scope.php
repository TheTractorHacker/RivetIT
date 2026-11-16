<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-70: a learner-PIN hard lock must not end trainer/check-in/hand-off kiosk sessions, and a setup-code try against a person with no live slip
 * is not charged to their credential.
 *
 * SCRATCH DATABASE ONLY (same refusal rules as tests/endpoint_agent_lib.php):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/kiosk_pin_lock_scope.php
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


use ITFlow\Training\Kiosk\Core\Eligibility;
use ITFlow\Training\Kiosk\Pin\PinService;
foreach (['training_kiosk_sessions', 'training_kiosks', 'training_learner_credentials', 'training_rate_buckets', 'clients', 'contacts'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO contacts SET contact_id=70, contact_name='Trainer T', contact_email='t@x.test', contact_client_id=0");
$q("INSERT INTO contacts SET contact_id=71, contact_name='NoSlip N', contact_email='n@x.test', contact_client_id=0");
$q("INSERT INTO training_learner_credentials SET tcred_contact_id=70, tcred_hard_locked=1");
$ref = new ReflectionProperty(Eligibility::class, 'memo'); $ref->setAccessible(true); $ref->setValue(null, [70 => true, 71 => true]);
$device = ['kiosk_id' => 1, 'kiosk_label' => 'T1'];
$k = $kctx($device);
$m = new ReflectionMethod(KioskAuth::class, 'sessionEndReason'); $m->setAccessible(true);
$row = fn(string $role) => ['ksess_kiosk_id' => 1, 'ksess_contact_id' => 70, 'ksess_role' => $role, 'ksess_last_seen_at_utc' => KTime::now(), 'ksess_idle_limit_s' => 600, 'ksess_absolute_until_utc' => KTime::plus(3600), 'contact_archived_at' => null];
foreach (['trainer', 'checkin', 'handoff'] as $role) {
    $ok($m->invoke(null, $k, $row($role)) === null, "a learner-PIN hard lock does not end a $role session");
}
$ok($m->invoke(null, $k, $row('learner')) === 'pin_locked', 'a learner session is still ended by the learner-PIN hard lock');

// setup-code try against a person with no live slip: not charged
$svc = new PinService($kctx($device));
for ($i = 0; $i < 12; $i++) { $e = $thrown(fn() => $svc->setupCodeVerify(71, '1000000' . ($i % 10))); }
$ok((int) $one("SELECT COALESCE(SUM(tcred_failed_count),0) FROM training_learner_credentials WHERE tcred_contact_id=71") === 0, 'wrong setup codes against a person with no slip are not counted');
$ok((int) $one("SELECT COALESCE(SUM(tcred_hard_locked),0) FROM training_learner_credentials WHERE tcred_contact_id=71") === 0, 'so they cannot hard-lock that person');
