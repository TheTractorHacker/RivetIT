<?php

/*
 * Demo seed 57-training-compliance: the COMPLIANCE side of Training for the user guide
 * (43-assignments-rules-and-reminders.md and 44-records-sessions-certificates-and-reports.md).
 *
 * Run it AFTER 55-training-delivery.php (and 56-training-devices.php):
 *
 *     RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/57-training-compliance.php
 *
 * WHAT IT ADDS (fictional, Summit Ridge Manufacturing; "today" = the day you run it):
 *   - Three more Cybersecurity Awareness records made long enough ago that they expire within 30, 60 and 90 days, so the
 *     Overview tile "Expiring in 30 days" and the Reports > Expiring tab have rows (the course is valid 12 months).
 *   - One WAIVED assignment (Helen Brandt, on leave) and one EXTENDED due date (Ben Carter), so those statuses and the history
 *     timeline show something real.
 *   - One LOCKED course (Owen Baker ran out of tries on the Cybersecurity quiz): Training > Locked courses.
 *   - Twelve months of compliance snapshots (one per month end), so the Overview trend line has a shape. Today's snapshot is
 *     captured again at the end so it matches the final data. The older points are copies of today's rows with the "current"
 *     counts scaled down: example history, not measurements.
 *
 * IDEMPOTENT: completions use fixed source keys, the waive and extend only act on a row that is still open and unchanged, the
 * lock only touches an unlocked run, and the history rows are written once per month end (never over an existing day).
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this seed from the command line.\n");
}

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
$app = rtrim($app, '/');
if (!is_file($app . '/config.php') || !is_dir($app . '/scripts')) {
    fwrite(STDERR, "seed 57-training-compliance: '$app' is not an application directory (set RIVETIT_APP_DIR).\n");
    exit(1);
}
chdir($app . '/scripts');

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
require_once "../vendor/autoload.php";

use ITFlow\Training\Api\ApiException;
use ITFlow\Training\Assign\AssignmentService;
use ITFlow\Training\Core\Clock;
use ITFlow\Training\Core\Ctx;
use ITFlow\Training\Core\SystemCtx;
use ITFlow\Training\Core\TrainingSettings;
use ITFlow\Training\Kiosk\Core\RevisionCache;
use ITFlow\Training\Records\CertSecret;
use ITFlow\Training\Records\CompletionService;
use ITFlow\Training\Reports\SnapshotService;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli->set_charset('utf8mb4');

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
function courseId(string $name): int
{
    $r = one('SELECT course_id FROM training_courses WHERE course_name = ' . q($name) . ' ORDER BY course_id LIMIT 1');
    if (!$r) { throw new RuntimeException("Course '$name' does not exist (run 50-training-authoring first)."); }
    return (int) $r['course_id'];
}
function ymd(int $d): string { return Clock::addDays(Clock::todayLocal(), $d); }

$row = one("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1");
if (!$row) { fwrite(STDERR, "seed 57-training-compliance: run 00-core first.\n"); exit(1); }
$adminId = (int) $row['user_id'];
$session_user_id = $adminId;
$session_ip = '127.0.0.1';
$session_user_agent = 'user-guide demo seed';

$host = preg_replace('#^https?://#i', '', trim((string) ($config_base_url ?? 'localhost')));
$ctx = new Ctx($mysqli, $adminId, true, 3, 'https://' . rtrim((string) $host, '/'), TrainingSettings::fromDb($mysqli), 'user-guide demo seed', null);
$certKey = CertSecret::fromGlobals();
$kioskCompletions = new CompletionService(SystemCtx::make($mysqli, 0, 'user-guide demo seed'), $certKey);
$fab = one("SELECT kiosk_id FROM training_kiosks WHERE kiosk_label = 'Fab Shop Training iPad'");
$fabId = $fab ? (int) $fab['kiosk_id'] : null;

try {
    // ---------------------------------------------------------------- records that expire soon
    say('Records that expire soon');
    // [first, last, days ago, minutes, score]: a 12-month course, so 340 days ago expires in about 25 days
    $soon = [['Marco', 'Bellini', 340, 29, '90.00'], ['Nadia', 'Kowalski', 315, 32, '85.00'], ['Raj', 'Patel', 290, 27, '95.00']];
    $n = 0;
    foreach ($soon as [$first, $last, $daysAgo, $minutes, $score]) {
        $n++;
        $email = strtolower($first) . '.' . strtolower($last) . '@summitridge.example';
        $r = $kioskCompletions->issue([
            'contact_id' => contactId($email),
            'course_id' => courseId('Cybersecurity Awareness'),
            'method' => 'online',
            'proof' => 'self_pin_signature',
            'actor_type' => 'contact',
            'actor_contact_id' => contactId($email),
            'kiosk_id' => $fabId,
            'source_key' => 'ugd:expiring-' . $n,
            'completed_on' => ymd(-$daysAgo),
            'score_pct' => $score,
            'pass_mark_pct' => 80,
            'attempts_used' => 1,
            'duration_minutes' => $minutes,
            'language' => 'en',
            'pin_source' => 'local',
        ]);
        if (!$r['duplicate']) {
            say("  online completion: $first $last (" . ($r['cert_number'] ?? '') . ')');
        }
    }

    // ---------------------------------------------------------------- a waiver and an extension
    say('Waiver and extension');
    $assign = new AssignmentService($ctx);
    $cyber = courseId('Cybersecurity Awareness');
    $helen = one('SELECT tassign_id FROM training_assignments WHERE tassign_status = ' . q('open') . ' AND tassign_course_id = ' . $cyber
        . ' AND tassign_contact_id = ' . contactId('helen.brandt@summitridge.example'));
    if ($helen) {
        $assign->waive((int) $helen['tassign_id'], ymd(75), 'On parental leave until the end of January.');
        say('  waived: Helen Brandt, Cybersecurity Awareness');
    }
    $ben = one('SELECT tassign_id, tassign_due_on, tassign_original_due_on FROM training_assignments WHERE tassign_status = ' . q('open') . ' AND tassign_course_id = ' . $cyber
        . ' AND tassign_contact_id = ' . contactId('ben.carter@summitridge.example'));
    if ($ben && $ben['tassign_due_on'] === $ben['tassign_original_due_on']) {
        $assign->extend((int) $ben['tassign_id'], ymd(21), 'Trade-show travel: finishes the week after he is back.');
        say('  extended: Ben Carter, Cybersecurity Awareness');
    }

    // ---------------------------------------------------------------- a locked course
    say('Locked course');
    $owen = contactId('owen.baker@summitridge.example');
    $run = one('SELECT trun_id, trun_revision_id FROM training_runs WHERE trun_contact_id = ' . $owen . ' AND trun_course_id = ' . $cyber . " AND trun_status = 'in_progress' AND trun_locked_at_utc IS NULL ORDER BY trun_id DESC LIMIT 1");
    if ($run) {
        $rev = RevisionCache::get($mysqli, (int) $run['trun_revision_id']);
        $quizUid = '';
        foreach ($rev['doc']['lessons'] as $l) {
            if (($l['type'] ?? '') === 'quiz') { $quizUid = (string) $l['uid']; }
        }
        if ($quizUid !== '') {
            $lockedAt = gmdate('Y-m-d H:i:s', time() - 26 * 3600) . '.000';
            $mysqli->query('UPDATE training_runs SET trun_locked_at_utc = ' . q($lockedAt) . ', trun_locked_lesson_uid = ' . q($quizUid) . ' WHERE trun_id = ' . (int) $run['trun_id']);
            say('  locked: Owen Baker, Cybersecurity Awareness quiz');
        }
    }

    // ---------------------------------------------------------------- snapshots
    say('Compliance snapshots');
    (new AssignmentService($ctx))->reconcile(null, 'reconcile_now');
    $today = Clock::todayLocal();
    SnapshotService::capture($mysqli, $today);
    // Month ends for the previous eleven months, oldest first, with the share of today's "current" pairs that were current then.
    $factors = [0.55, 0.58, 0.62, 0.60, 0.52, 0.58, 0.66, 0.74, 0.82, 0.92, 0.96];
    $monthStart = substr($today, 0, 7) . '-01';
    for ($i = count($factors); $i >= 1; $i--) {
        $factor = $factors[count($factors) - $i];
        $end = Clock::addDays(Clock::addMonths($monthStart, -($i - 1)), -1);   // the last day of the month that is $i months back
        if (one('SELECT tdaily_date FROM training_compliance_daily WHERE tdaily_date = ' . q($end) . ' LIMIT 1')) {
            continue;
        }
        $mysqli->query('INSERT INTO training_compliance_daily (tdaily_date, tdaily_client_id, tdaily_course_id, tdaily_eligible_people, tdaily_required_pairs,
                tdaily_current_pairs, tdaily_overdue_pairs, tdaily_overdue_people, tdaily_expiring_30, tdaily_waived_pairs, tdaily_completions)
            SELECT ' . q($end) . ', tdaily_client_id, tdaily_course_id, tdaily_eligible_people, tdaily_required_pairs,
                FLOOR(tdaily_current_pairs * ' . $factor . '), tdaily_overdue_pairs, tdaily_overdue_people, tdaily_expiring_30, tdaily_waived_pairs, tdaily_completions
            FROM training_compliance_daily WHERE tdaily_date = ' . q($today));
        say("  snapshot written: $end");
    }
    say('Done.');
} catch (ApiException $e) {
    fwrite(STDERR, 'seed 57-training-compliance: ' . $e->getMessage() . ' ' . json_encode($e->fields) . ' ' . json_encode($e->data) . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'seed 57-training-compliance: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    exit(1);
}
