<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT16-kiosk-scope: residuals of the round-15 kiosk scope work.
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
$_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'rt16-test';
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


// a Dept-B-default device sitting on a Dept A asset (13), another plain Dept A asset (14)
$q("INSERT INTO assets SET asset_id=13, asset_type='Tablet', asset_name='A-tab2', asset_serial='SA2', asset_client_id=1");
$q("INSERT INTO assets SET asset_id=14, asset_type='Tablet', asset_name='A-tab3', asset_serial='SA3', asset_client_id=1");
$hash3 = KioskAuth::tokenHash(KioskAuth::newToken());
$q("INSERT INTO training_kiosks SET kiosk_id=23, kiosk_asset_id=13, kiosk_label='B-default kiosk on A asset', kiosk_status='active', kiosk_default_client_id=2, kiosk_token_hash='$hash3', kiosk_enrolled_at_utc='" . KTime::now() . "', kiosk_enroll_method='setup_code'");
$cnt = fn() => (int) $one("SELECT COUNT(*) FROM training_kiosks");
$st = fn(int $id) => (string) $one("SELECT kiosk_status FROM training_kiosks WHERE kiosk_id=$id");
$de = new DeviceEnrollment($scoped, $keys);

// ---- 1. the bulk page's exact batch: [in-scope asset, unlisted], department 'None', replace on
$before = $cnt();
$e = $thrown(fn() => $de->issueCodes([['label' => 'mixA-asset', 'asset_id' => 11], ['label' => 'mixA-unlisted']], 0, null, true));
$ok($e !== null && $e->http === 422, 'enroll_codes: [asset, unlisted] with no department is refused (422)');
$ok($cnt() === $before, 'enroll_codes: ... and NOTHING is written (no orphan pending code)');
$ok($st(22) === 'active', 'enroll_codes: ... and the device on asset 11 is NOT revoked by the refused batch');

// ---- 2. a past expiry refuses the whole batch before the first item
$e = $thrown(fn() => $de->issueCodes([['label' => 'exp-a', 'asset_id' => 14], ['label' => 'exp-b', 'asset_id' => 11]], 1, gmdate('Y-m-d H:i:s', time() - 600), true));
$ok($e !== null && $cnt() === $before && $st(22) === 'active', 'enroll_codes: a past expiry refuses the batch with nothing written and nothing revoked');

// ---- 3. another department's device on an in-scope asset
$e = $thrown(fn() => $de->issueCodes([['label' => 'steal', 'asset_id' => 13]], 1, null, false));
$ok($e !== null && $e->http === 409 && !str_contains(json_encode([$e->getMessage(), $e->data ?? null]), 'B-default'), 'enroll_codes: a foreign-department device on an in-scope asset answers 409 without its label');
$e = $thrown(fn() => $de->issueCodes([['label' => 'steal', 'asset_id' => 13]], 1, null, true));
$ok($e !== null && $e->http === 409 && $st(23) === 'active' && $cnt() === $before, 'enroll_codes: replace:true does NOT revoke the other department\'s device');
$e = $thrown(fn() => $de->enrollHere(13, 'steal-here', 1, true));
$ok($e !== null && $e->http === 409 && $st(23) === 'active', 'enroll_here: replace:true does NOT revoke the other department\'s device');
$e = $thrown(fn() => $de->issueCodes([['label' => 'ok-a', 'asset_id' => 14]], 1, null, true));
$ok($e === null && $cnt() === $before + 1, 'enroll_codes: a clean in-scope batch still works');
$adm = new DeviceEnrollment($admin, $keys);
$e = $thrown(fn() => $adm->issueCodes([['label' => 'admin-takes', 'asset_id' => 13]], 2, null, true));
$ok($e === null && $st(23) === 'revoked', 'enroll_codes: an unscoped admin can still replace any device');

// ---- 4. install-wide PIN controls: behavioural + anchored
$m = new ReflectionMethod(\ITFlow\Training\Api\KioskAdminActions::class, 'requireUnscoped');
$m->setAccessible(true);
$e = $thrown(fn() => $m->invoke(null, $scoped));
$ok($e !== null && $e->http === 403, 'requireUnscoped refuses a department-scoped user');
$e = $thrown(fn() => $m->invoke(null, $admin));
$ok($e === null, 'requireUnscoped lets an unscoped admin through');
$src = file_get_contents("$root/src/Training/Api/KioskAdminActions.php");
$body = function (string $fn) use ($src): string {
    $p = strpos($src, "function $fn(");
    $o = strpos($src, '{', $p);
    $d = 0;
    for ($i = $o, $n = strlen($src); $i < $n; $i++) { if ($src[$i] === '{') { $d++; } elseif ($src[$i] === '}' && --$d === 0) { return substr($src, $o, $i - $o + 1); } }
    return '';
};
$ok(str_contains($body('pinClearPause'), 'self::requireUnscoped($c)'), 'pin_clear_pause body calls requireUnscoped (anchored in the function body)');
$ok(str_contains($body('pinSourcesRefresh'), 'self::requireUnscoped($c)'), 'pin_sources_refresh body calls requireUnscoped (anchored in the function body)');
$ok(!str_contains($body('requireUnscoped'), 'requireUnscoped('), 'sanity: the anchored body is not the definition');

// ---- 5. kiosk_list asset data needs Assets access
$kl = $body('kioskList');
$ok(str_contains($kl, "\$canAssets ? (string) (\$r['asset_name']") && str_contains($kl, "\$canAssets ? (string) (\$r['asset_serial']") && str_contains($kl, "\$canAssets ? (string) (\$r['personal_name']"), 'kiosk_list: asset name, serial and owner name are blank without Assets access');
