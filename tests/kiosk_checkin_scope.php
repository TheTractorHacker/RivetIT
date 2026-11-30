<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-162: PIN self check-in / attendee check-in refuse people outside the trainer's departments (checked before the PIN).
 *
 * SCRATCH DATABASE ONLY (same refusal rules as tests/endpoint_agent_lib.php):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/kiosk_checkin_scope.php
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
use ITFlow\Training\Kiosk\Trainer\CheckinService;
foreach (['training_trainers', 'training_trainer_departments', 'training_trainer_courses', 'clients', 'contacts'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO clients SET client_id=1, client_name='Dept A'"); $q("INSERT INTO clients SET client_id=2, client_name='Dept B'");
$q("INSERT INTO contacts SET contact_id=60, contact_name='Trainer T', contact_email='t@x.test', contact_client_id=1");
$q("INSERT INTO contacts SET contact_id=61, contact_name='In A', contact_email='a@x.test', contact_client_id=1");
$q("INSERT INTO contacts SET contact_id=62, contact_name='In B', contact_email='b@x.test', contact_client_id=2");
$q("INSERT INTO training_trainers SET trainer_contact_id=60, trainer_active=1, trainer_can_train=1");
$q("INSERT INTO training_trainer_departments SET ttdept_contact_id=60, ttdept_client_id=1");
$ref = new ReflectionProperty(Eligibility::class, 'memo'); $ref->setAccessible(true); $ref->setValue(null, [60 => true, 61 => true, 62 => true]);
$k = $kctx(['kiosk_id' => 1, 'kiosk_label' => 'T1']);
$svc = new CheckinService($k);
$m = new ReflectionMethod(CheckinService::class, 'record'); $m->setAccessible(true);
$s = ['tsession_id' => 1, 'tsession_trainer_contact_id' => 60, 'tsession_course_id' => 1, 'tsession_revision_id' => 1];
$try = function (int $cid) use ($m, $svc, $s, $k) { try { $m->invoke($svc, $s, $cid, $k->keys->pickSig($k->kioskId(), $cid), '1234', null); return null; } catch (\Throwable $e) { return $e; } };
$e = $try(62);
$ok($e instanceof ApiException && $e->http === 404, 'IT-DS-162: a person outside the trainer\'s departments is refused (404) before any PIN is read');
$e = $try(61);
$ok(!($e instanceof ApiException && $e->http === 404 && str_contains($e->getMessage(), 'That person was not found')), 'a person inside the trainer\'s departments passes the scope check');

// ---- IT-DS-162 part 2: SessionBridge::finalize re-checks scope for every present attendee ---------------------------------------------
use ITFlow\Training\Core\Db;
use ITFlow\Training\Kiosk\Bridge\SessionBridge;
foreach (['training_sessions', 'training_session_attendees', 'training_cert_counters'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO training_cert_counters SET certctr_year=0, certctr_last_seq=0");
$q("INSERT INTO training_sessions SET tsession_id=1, tsession_course_id=1, tsession_revision_id=1, tsession_status='open', tsession_held_on=CURDATE(), tsession_trainer_contact_id=60, tsession_trainer_name='Trainer T', tsession_channel='kiosk'");
$att = function (int $id, int $cid) use ($q) { $q("INSERT INTO training_session_attendees SET tattendee_id=$id, tattendee_tsession_id=1, tattendee_contact_id=$cid, tattendee_proof='self_pin', tattendee_attendance='present', tattendee_practical='not_evaluated', tattendee_checked_in_at_utc=UTC_TIMESTAMP()"); };
$att(1, 62);   // a person from Dept B joined (e.g. before this fix, or by another route)
$sb = new SessionBridge($k->core, ['actor_type' => 'contact', 'actor_contact_id' => 60]);
$e = null;
try { Db::tx($db, fn() => $sb->finalize(1, 60, 1, 1)); } catch (\Throwable $x) { $e = $x; }
$ok($e instanceof ApiException && $e->http === 422, 'IT-DS-162: finalize with only an out-of-scope attendee is refused (nobody in scope), no completion path reached');
$e = null;
try { Db::tx($db, function () use ($sb, $db) {
    $rows = Db::all($db, 'SELECT * FROM training_session_attendees WHERE tattendee_tsession_id = 1');
    $sb->finalize(1, 60, 1, 1);
}); } catch (\Throwable $x) { $e = $x; }
$ok($e instanceof ApiException && $e->http === 422, 'repeat: still refused');
$att(2, 61);   // plus one inside the scope
$out = null;
Db::tx($db, function () use ($sb, $db, &$out) {
    $rows = Db::all($db, "SELECT * FROM training_session_attendees WHERE tattendee_tsession_id = 1 AND tattendee_removed_at_utc IS NULL ORDER BY tattendee_id");
    $out = $sb->splitByTrainerScope($rows, 60);
});
$ok($out !== null && count($out[0]) === 1 && (int) $out[0][0]['tattendee_contact_id'] === 61 && $out[1] === [62], 'split: Dept A person kept, Dept B person out of scope');
$rm = $db->query('SELECT tattendee_removed_reason FROM training_session_attendees WHERE tattendee_id = 1')->fetch_row()[0] ?? null;
$ok($rm === 'outside_department_scope', 'the out-of-scope row is taken off the roster with a reason (so it gets no completion and no digest entry)');
$q("DELETE FROM training_trainer_departments"); $q("UPDATE training_trainers SET trainer_all_departments=1 WHERE trainer_contact_id=60");
$q("UPDATE training_session_attendees SET tattendee_removed_at_utc=NULL, tattendee_removed_reason=NULL");
Db::tx($db, function () use ($sb, $db, &$out) { $rows = Db::all($db, 'SELECT * FROM training_session_attendees WHERE tattendee_tsession_id = 1'); $out = $sb->splitByTrainerScope($rows, 60); });
$ok(count($out[0]) === 2 && $out[1] === [], 'a trainer with all departments keeps everyone');
$q("UPDATE training_trainers SET trainer_active=0 WHERE trainer_contact_id=60");
Db::tx($db, function () use ($sb, $db, &$out) { $rows = Db::all($db, 'SELECT * FROM training_session_attendees WHERE tattendee_tsession_id = 1 AND tattendee_removed_at_utc IS NULL'); $out = $sb->splitByTrainerScope($rows, 60); });
$ok($out[0] === [] && count($out[1]) === 2, 'fail-closed: an inactive trainer record keeps nobody');
