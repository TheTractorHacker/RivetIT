<?php

/*
 * Demo seed 56-training-devices: more of the DEVICES & PINs side of Training for the user guide
 * (45-kiosks-devices-pins-and-fleet-links.md and 46-the-learner-and-trainer-experience.md).
 *
 * Run it AFTER 55-training-delivery.php (it needs the Fab Shop iPad, Carlos Mendoza as a trainer and the PINs):
 *
 *     RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/56-training-devices.php
 *
 * WHAT IT ADDS (all fictional, nothing here talks to a real tablet or MDM):
 *   - Devices: a PERSONAL device (the laptop LT-WHSE-01, assigned to Frank Delgado), a SHARED device that is in Assets
 *     (the desktop DT-WHSE-05) and a TEMPORARY unlisted device ("Trainer laptop (borrowed)", good for 24 hours).
 *   - Fleet links: "Warehouse tablets - MDM rollout" (require approval) with three tablets waiting for approval (one serial
 *     matches an Asset, two do not) and "Production iPads - auto-enroll" (auto-enroll when the serial matches). The tablets
 *     are made the way a real one is: through FleetEnrollment::redeem, as the kiosk page would run it.
 *   - A hard-locked training PIN (Raj Patel), a person with failed tries (Tom Kessler) and a printed-slip pending state for Nina.
 *   - Trainers: Carlos Mendoza gets a TRAINER PIN (TRAINER_PIN below; the capture script signs in with it) and a second
 *     trainer, Nadia Kowalski, is limited to the Production department and one course. A job group "Forklift operators".
 *
 * FIXED KEYS the capture script (capture/training-delivery.cjs) relies on - keep the two files in step:
 *   TRAINER_PIN ......... Carlos Mendoza's trainer PIN
 *   FLEET_LINK_LABEL .... the name of the first fleet link
 *
 * IDEMPOTENT: devices are looked up by label, fleet links by name, PINs and trainers by person. Re-running changes nothing
 * once everything exists. Never deletes anything.
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this seed from the command line.\n");
}

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
$app = rtrim($app, '/');
if (!is_file($app . '/config.php') || !is_dir($app . '/scripts')) {
    fwrite(STDERR, "seed 56-training-devices: '$app' is not an application directory (set RIVETIT_APP_DIR).\n");
    exit(1);
}
chdir($app . '/scripts');

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
require_once "../vendor/autoload.php";

use ITFlow\Training\Api\ApiException;
use ITFlow\Training\Core\Ctx;
use ITFlow\Training\Core\TrainingSettings;
use ITFlow\Training\Kiosk\Core\KioskAuth;
use ITFlow\Training\Kiosk\Core\KioskCtx;
use ITFlow\Training\Kiosk\Core\KioskKeys;
use ITFlow\Training\Kiosk\Core\KioskSettings;
use ITFlow\Training\Kiosk\Core\KTime;
use ITFlow\Training\Kiosk\Device\DeviceEnrollment;
use ITFlow\Training\Kiosk\Device\FleetEnrollment;
use ITFlow\Training\Kiosk\Device\FleetLinks;
use ITFlow\Training\Kiosk\Pin\TrainerPinAdmin;
use ITFlow\Training\People\JobGroupService;
use ITFlow\Training\Records\TrainerService;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli->set_charset('utf8mb4');

const TRAINER_PIN = '739204';
const FLEET_LINK_LABEL = 'Warehouse tablets - MDM rollout';
const FLEET_AUTO_LABEL = 'Production iPads - auto-enroll';

function say(string $line): void { echo $line . "\n"; }
function one(string $sql): ?array
{
    global $mysqli;
    $r = $mysqli->query($sql);
    $row = $r ? $r->fetch_assoc() : null;
    return $row ?: null;
}
function q(string $s): string { global $mysqli; return "'" . $mysqli->real_escape_string($s) . "'"; }
function contactId(string $email): int
{
    $r = one('SELECT contact_id FROM contacts WHERE contact_email = ' . q($email));
    if (!$r) { throw new RuntimeException("Person $email is missing (run 00-core first)."); }
    return (int) $r['contact_id'];
}
function deptId(string $name): int
{
    $r = one('SELECT client_id FROM clients WHERE client_name = ' . q($name));
    if (!$r) { throw new RuntimeException("Department $name is missing (run 00-core first)."); }
    return (int) $r['client_id'];
}
function courseId(string $name): int
{
    $r = one('SELECT course_id FROM training_courses WHERE course_name = ' . q($name) . ' ORDER BY course_id LIMIT 1');
    if (!$r) { throw new RuntimeException("Course '$name' does not exist (run 50-training-authoring first)."); }
    return (int) $r['course_id'];
}
function assetId(string $name): ?int
{
    $r = one('SELECT asset_id FROM assets WHERE asset_name = ' . q($name) . ' AND asset_archived_at IS NULL ORDER BY asset_id LIMIT 1');
    return $r ? (int) $r['asset_id'] : null;
}

$row = one("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1");
if (!$row) { fwrite(STDERR, "seed 56-training-devices: run 00-core first.\n"); exit(1); }
$adminId = (int) $row['user_id'];
$session_user_id = $adminId;
$session_ip = '127.0.0.1';
$session_user_agent = 'user-guide demo seed';

$host = preg_replace('#^https?://#i', '', trim((string) ($config_base_url ?? 'localhost')));
$ctx = new Ctx($mysqli, $adminId, true, 3, 'https://' . rtrim((string) $host, '/'), TrainingSettings::fromDb($mysqli), 'user-guide demo seed', null);
$keys = KioskKeys::fromSecret((string) ($config_settings_enc_key ?? ''));
$ks = KioskSettings::fromDb($mysqli);

try {
    // ----------------------------------------------------------------------------- devices
    say('Devices');
    $enroll = new DeviceEnrollment($ctx, $keys);
    $frankLaptop = assetId('LT-WHSE-01');
    $dock = assetId('DT-WHSE-05');
    if ($frankLaptop !== null && !one('SELECT kiosk_id FROM training_kiosks WHERE kiosk_asset_id = ' . $frankLaptop . " AND kiosk_status = 'active'")) {
        $enroll->enrollHere($frankLaptop, 'LT-WHSE-01', deptId('Warehouse & Logistics'), false);
        say('  personal device: LT-WHSE-01');
    }
    if ($dock !== null && !one('SELECT kiosk_id FROM training_kiosks WHERE kiosk_asset_id = ' . $dock . " AND kiosk_status = 'active'")) {
        $enroll->enrollHere($dock, 'Receiving Dock PC', deptId('Warehouse & Logistics'), false);
        say('  shared device in Assets: Receiving Dock PC');
    }
    if (!one('SELECT kiosk_id FROM training_kiosks WHERE kiosk_label = ' . q('Trainer laptop (borrowed)'))) {
        $enroll->enrollHere(null, 'Trainer laptop (borrowed)', deptId('Production'), false, KTime::plus(24 * 3600));
        say('  temporary device: Trainer laptop (borrowed)');
    }
    // The device last seen a while ago, so the cards do not all say "Just now".
    $mysqli->query("UPDATE training_kiosks SET kiosk_last_seen_at_utc = " . q(KTime::plus(-2 * 3600)) . ", kiosk_last_user_agent = 'Mozilla/5.0 (Windows NT 10.0) Edge/130'
        WHERE kiosk_label IN ('Receiving Dock PC') AND kiosk_last_seen_at_utc IS NULL");
    $mysqli->query("UPDATE training_kiosks SET kiosk_last_seen_at_utc = " . q(KTime::plus(-26 * 3600)) . ", kiosk_last_user_agent = 'Mozilla/5.0 (Windows NT 10.0) Edge/130'
        WHERE kiosk_label IN ('Warehouse Break Room PC') AND kiosk_last_seen_at_utc IS NULL");
    $mysqli->query("UPDATE training_kiosks SET kiosk_last_seen_at_utc = " . q(KTime::plus(-35 * 60)) . ", kiosk_last_user_agent = 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) Safari/604.1'
        WHERE kiosk_label IN ('LT-WHSE-01') AND kiosk_last_seen_at_utc IS NULL");

    // ----------------------------------------------------------------------------- fleet links
    say('Fleet links');
    $fleet = new FleetLinks($ctx);
    $links = [
        [FLEET_LINK_LABEL, 'Warehouse & Logistics', 'require', 45, 25],
        [FLEET_AUTO_LABEL, 'Production', 'auto_match', 60, 20],
    ];
    $made = [];
    foreach ($links as [$label, $dept, $approval, $days, $max]) {
        $e = one('SELECT fleet_id FROM training_fleet_links WHERE fleet_label = ' . q($label));
        if ($e) {
            say("  link exists, skipped: $label");
            continue;
        }
        $made[$label] = $fleet->create($label, deptId($dept), $approval, KTime::plus($days * 86400), $max);
        say("  link created: $label");
    }
    // Three tablets ask to enrol through the first link. A real tablet does this with the MDM's serial in the URL; here the
    // same code runs from the command line, so no cookie header can be sent (suppressed).
    if (isset($made[FLEET_LINK_LABEL])) {
        $kcore = new Ctx($mysqli, 0, false, 0, $ctx->baseUrl, TrainingSettings::fromDb($mysqli), 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) Safari/604.1', null);
        $anon = new KioskCtx($kcore, $ks, $keys, null, null, 'en', hrtime(true));
        foreach (['R52X30LQPM', 'SRDEMO-IPAD-2199', 'SRDEMO-IPAD-2200'] as $sn) {
            $_COOKIE = [];
            $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1';
            try {
                @FleetEnrollment::redeem($anon, $made[FLEET_LINK_LABEL]['token'], $sn);
                say("  tablet waiting for approval: $sn");
            } catch (ApiException $e) {
                say('  tablet ' . $sn . ' skipped: ' . $e->getMessage());
            }
        }
    }

    // ----------------------------------------------------------------------------- PIN states
    say('PIN states');
    $raj = contactId('raj.patel@summitridge.example');
    $jake = one('SELECT tcred_pin_hash FROM training_learner_credentials WHERE tcred_contact_id = ' . contactId('jake.sullivan@summitridge.example'));
    if ($jake && $jake['tcred_pin_hash'] !== null) {
        // A PIN that was typed wrong ten times: locked until an agent unlocks it. (The hash is a copy of a demo PIN's; nobody signs in as Raj.)
        $mysqli->query('UPDATE training_learner_credentials SET tcred_pin_hash = COALESCE(tcred_pin_hash, ' . q((string) $jake['tcred_pin_hash']) . "),
            tcred_set_method = COALESCE(tcred_set_method, 'setup_code'), tcred_set_at_utc = COALESCE(tcred_set_at_utc, " . q(KTime::plus(-20 * 86400)) . "),
            tcred_setup_code_hash = NULL, tcred_setup_code_expires_at_utc = NULL, tcred_failed_count = 10, tcred_hard_locked = 1,
            tcred_locked_until_utc = NULL WHERE tcred_contact_id = $raj AND tcred_hard_locked = 0");
        if ($mysqli->affected_rows === 0 && !one('SELECT tcred_contact_id FROM training_learner_credentials WHERE tcred_contact_id = ' . $raj)) {
            $mysqli->query('INSERT INTO training_learner_credentials (tcred_contact_id, tcred_source, tcred_pin_hash, tcred_set_method, tcred_set_at_utc, tcred_failed_count, tcred_hard_locked)
                VALUES (' . $raj . ", 'local', " . q((string) $jake['tcred_pin_hash']) . ", 'setup_code', " . q(KTime::plus(-20 * 86400)) . ', 10, 1)');
        }
        $tom = contactId('tom.kessler@summitridge.example');
        if (!one('SELECT tcred_contact_id FROM training_learner_credentials WHERE tcred_contact_id = ' . $tom)) {
            $mysqli->query('INSERT INTO training_learner_credentials (tcred_contact_id, tcred_source, tcred_pin_hash, tcred_set_method, tcred_set_at_utc, tcred_failed_count, tcred_last_success_at_utc)
                VALUES (' . $tom . ", 'local', " . q((string) $jake['tcred_pin_hash']) . ", 'setup_code', " . q(KTime::plus(-12 * 86400)) . ', 3, ' . q(KTime::plus(-9 * 86400)) . ')');
        }
        say('  Raj Patel locked, Tom Kessler 3 failed tries');
    }

    // ----------------------------------------------------------------------------- trainers
    say('Trainers');
    $carlos = contactId('carlos.mendoza@summitridge.example');
    $pinAdmin = new TrainerPinAdmin($ctx, $keys);
    $has = one('SELECT trainer_pin_hash FROM training_trainers WHERE trainer_contact_id = ' . $carlos);
    if ($has && $has['trainer_pin_hash'] === null) {
        $pinAdmin->setPin($carlos, TRAINER_PIN, TRAINER_PIN);
        say('  trainer PIN set: Carlos Mendoza');
    }
    $nadia = contactId('nadia.kowalski@summitridge.example');
    if (!one('SELECT trainer_contact_id FROM training_trainers WHERE trainer_contact_id = ' . $nadia)) {
        (new TrainerService($ctx))->save($nadia, null, [
            'title' => 'Production line lead',
            'flags' => ['can_train' => true, 'can_evaluate' => false, 'can_setup_pins' => true, 'can_unlock' => false, 'can_view_team' => false],
            'all_courses' => false, 'all_departments' => false,
            'course_ids' => [courseId('Workplace Safety Basics')], 'client_ids' => [deptId('Production')],
            'qualifications' => 'Runs the weekly toolbox talk on the Production line.',
            'active' => true,
        ]);
        say('  trainer added: Nadia Kowalski');
    }

    // ----------------------------------------------------------------------------- job group
    say('Job group');
    $jg = new JobGroupService($ctx);
    $exists = one("SELECT jobgroup_id FROM training_job_groups WHERE jobgroup_name = 'Forklift operators'");
    if (!$exists) {
        $jg->save(null, null, [
            'name' => 'Forklift operators',
            'description' => 'Everyone who drives a powered industrial truck, across departments.',
            'titles' => ['Forklift Operator'],
            'members' => [contactId('frank.delgado@summitridge.example')],
        ]);
        say('  job group created: Forklift operators');
    }
    say('Done.');
} catch (ApiException $e) {
    fwrite(STDERR, 'seed 56-training-devices: ' . $e->getMessage() . ' ' . json_encode($e->fields) . ' ' . json_encode($e->data) . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'seed 56-training-devices: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    exit(1);
}
