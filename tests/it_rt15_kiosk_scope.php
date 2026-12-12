<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT15-kiosk-scope: department scope of the Training kiosk admin actions the round-14 review found open.
 *   - kiosk_clear_cooldown (PinAdmin::clearCooldown): another department's device answers 404 (same as a missing id) and keeps its cooldown
 *   - pin_odoo_bulk_unblock (PinAdmin::bulkUnblockOdoo): only people of the caller's departments are considered; an active trainer needs level 3
 *   - kiosk_enroll_codes (DeviceEnrollment::issueCodes): another department's asset looks exactly like a missing one, nothing is half-written
 *   - an unlisted device of a scoped user must carry a department (otherwise the creator could neither list nor revoke it)
 *   - pin_clear_pause / pin_sources_refresh are install-wide: refused for a department-scoped user
 * SCRATCH DATABASE ONLY (RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch ...; config.php must point at the same database).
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
$_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'rt15-test';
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

$q = fn(string $sql) => $db->query($sql);
$one = fn(string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$fails = 0; $passes = 0;
$ok = function (bool $c, string $l) use (&$fails, &$passes) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $c ? $passes++ : $fails++; };
register_shutdown_function(function () use (&$fails, &$passes) { echo "\n$passes passed, $fails failed\n"; if ($fails) { exit(1); } });
$thrown = function (callable $fn): ?ApiException { try { $fn(); } catch (ApiException $e) { return $e; } return null; };

$base = 'https://scratch.local';
$admin = new Ctx($db, 1, true, 3, $base, TrainingSettings::fromDb($db), 'test');
$scoped = new Ctx($db, 7, false, 2, $base, TrainingSettings::fromDb($db), 'test');   // kiosk level 2 user limited to Dept A
$keys = KioskKeys::fromSecret(str_repeat('k', 48));

foreach (['training_kiosk_sessions', 'training_kiosks', 'training_learner_credentials', 'assets', 'contacts', 'user_client_permissions', 'clients'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO clients SET client_id=1, client_name='Dept A'"); $q("INSERT INTO clients SET client_id=2, client_name='Dept B'");
$q("INSERT INTO user_client_permissions SET user_id=7, client_id=1");
$q("INSERT INTO assets SET asset_id=11, asset_type='Tablet', asset_name='A-tab', asset_serial='SA1', asset_client_id=1");
$q("INSERT INTO assets SET asset_id=12, asset_type='Tablet', asset_name='B-tab', asset_serial='SB1', asset_client_id=2");
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$hash = KioskAuth::tokenHash(KioskAuth::newToken());
$q("INSERT INTO training_kiosks SET kiosk_id=21, kiosk_asset_id=12, kiosk_label='B kiosk', kiosk_status='active', kiosk_default_client_id=2, kiosk_token_hash='$hash', kiosk_enrolled_at_utc='" . KTime::now() . "', kiosk_enroll_method='setup_code', kiosk_cooldown_until_utc='$future', kiosk_cooldown_reason='fail_cap'");
$hash2 = KioskAuth::tokenHash(KioskAuth::newToken());
$q("INSERT INTO training_kiosks SET kiosk_id=22, kiosk_asset_id=11, kiosk_label='A kiosk', kiosk_status='active', kiosk_default_client_id=1, kiosk_token_hash='$hash2', kiosk_enrolled_at_utc='" . KTime::now() . "', kiosk_enroll_method='setup_code', kiosk_cooldown_until_utc='$future', kiosk_cooldown_reason='fail_cap'");

// ---- clear cooldown
$e = $thrown(fn() => (new PinAdmin($scoped, $keys))->clearCooldown(21, 'cross department clear'));
$ok($e !== null && $e->http === 404, 'clear_cooldown: another department\'s device answers 404');
$ok($one("SELECT kiosk_cooldown_until_utc FROM training_kiosks WHERE kiosk_id=21") !== null, 'clear_cooldown: the other department\'s cooldown is untouched');
$e2 = $thrown(fn() => (new PinAdmin($scoped, $keys))->clearCooldown(9999, 'missing id for comparison'));
$ok($e2 !== null && $e2->http === 404 && $e2->getMessage() === $e->getMessage(), 'clear_cooldown: out-of-scope and missing ids look the same (no existence oracle)');
$ok((new PinAdmin($scoped, $keys))->clearCooldown(22, 'own department clear') === true && $one("SELECT kiosk_cooldown_until_utc FROM training_kiosks WHERE kiosk_id=22") === null, 'clear_cooldown: own department still works');
$ok((new PinAdmin($admin, $keys))->clearCooldown(21, 'admin clear') === true, 'clear_cooldown: an unscoped admin can still clear any device');

// ---- bulk Odoo unblock: only in-scope people are even considered
$q("INSERT INTO contacts SET contact_id=101, contact_name='Alice A', contact_client_id=1");
$q("INSERT INTO contacts SET contact_id=201, contact_name='Bob B', contact_client_id=2");
$q("INSERT INTO contacts SET contact_id=202, contact_name='Cara B', contact_client_id=2");
foreach ([101, 201, 202] as $cid) { $q("INSERT INTO training_learner_credentials SET tcred_contact_id=$cid, tcred_source='odoo', tcred_odoo_blocked=1"); }
$r = (new PinAdmin($scoped, $keys))->bulkUnblockOdoo('bulk test reason');
$ok(($r['unblocked'] + $r['skipped']) === 1, 'bulk_unblock: a department-scoped user only touches their own department (1 person considered, not 3), got ' . json_encode($r));
$ok((int) $one("SELECT COUNT(*) FROM training_learner_credentials WHERE tcred_odoo_blocked=1 AND tcred_contact_id IN (201,202)") === 2, 'bulk_unblock: the other department\'s blocked people stay blocked');
$r = (new PinAdmin($admin, $keys))->bulkUnblockOdoo('bulk test reason');
$ok(($r['unblocked'] + $r['skipped']) === 3, 'bulk_unblock: an unscoped admin still considers everyone, got ' . json_encode($r));
$ok(array_key_exists('trainers', $r), 'bulk_unblock: the result lists the trainers it unblocked (for the slip alert)');
$src = file_get_contents("$root/src/Training/Kiosk/Pin/PinAdmin.php");
$ok(str_contains($src, 'isActiveTrainer') && str_contains($src, '$this->c->level < 3'), 'bulk_unblock: the trainer rule (level 3 or admin) is applied per person');

// ---- kiosk_enroll_codes precheck
$before = (int) $one("SELECT COUNT(*) FROM training_kiosks");
$e = $thrown(fn() => (new DeviceEnrollment($scoped, $keys))->issueCodes([['label' => 'probe', 'asset_id' => 12]], 1, null, false));
$eMissing = $thrown(fn() => (new DeviceEnrollment($scoped, $keys))->issueCodes([['label' => 'probe', 'asset_id' => 9999]], 1, null, false));
$ok($e !== null && $e->http === 422 && $eMissing !== null && json_encode($e->fields ?? $e->getMessage()) === json_encode($eMissing->fields ?? $eMissing->getMessage()), 'enroll_codes: another department\'s enrolled asset looks exactly like a missing one (no label leak, no 409)');
$e = $thrown(fn() => (new DeviceEnrollment($scoped, $keys))->issueCodes([['label' => 'mix-ok'], ['label' => 'x', 'asset_id' => 12]], 1, null, true));
$ok($e !== null && (int) $one("SELECT COUNT(*) FROM training_kiosks") === $before, 'enroll_codes: a mixed batch with a foreign asset writes nothing (no orphan pending code)');
$e = $thrown(fn() => (new DeviceEnrollment($scoped, $keys))->issueCodes([['label' => 'mix-ok']], 2, null, false));
$ok($e !== null && (int) $one("SELECT COUNT(*) FROM training_kiosks") === $before, 'enroll_codes: a department outside the scope is refused before anything is written');

// ---- unlisted device must carry a department for a scoped user
$e = $thrown(fn() => (new DeviceEnrollment($scoped, $keys))->enrollHere(null, 'orphan', 0, true));
$ok($e !== null && $e->http === 422 && (int) $one("SELECT COUNT(*) FROM training_kiosks WHERE kiosk_label='orphan'") === 0, 'enroll: a scoped user cannot create an unlisted device with no department');

// ---- install-wide controls
$src = file_get_contents("$root/src/Training/Api/KioskAdminActions.php");
// IT-RT16: anchored inside each function body (the old regexes also matched the later requireUnscoped definition, so they passed with the calls removed)
$bodyOf = function (string $fn) use ($src): string {
    $p = strpos($src, "function $fn("); $o = strpos($src, '{', (int) $p); $d = 0;
    for ($i = (int) $o, $n = strlen($src); $i < $n; $i++) { if ($src[$i] === '{') { $d++; } elseif ($src[$i] === '}' && --$d === 0) { return substr($src, $o, $i - $o + 1); } }
    return '';
};
$ok(str_contains($bodyOf('pinClearPause'), 'self::requireUnscoped($c)') && str_contains($bodyOf('pinSourcesRefresh'), 'self::requireUnscoped($c)'), 'pin_clear_pause and pin_sources_refresh refuse a department-scoped user');
