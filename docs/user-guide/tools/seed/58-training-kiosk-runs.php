<?php

/*
 * Demo seed 58-training-kiosk-runs: two COMPLETE kiosk course runs for the user guide
 * (44-records-sessions-certificates-and-reports.md shows the "Kiosk evidence" card, 46-the-learner-and-trainer-experience.md
 * shows the "Sign to finish" screen).
 *
 * Run it AFTER 55-training-delivery.php (the PINs, the Fab Shop iPad and the runs left part-way):
 *
 *     RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/58-training-kiosk-runs.php
 *
 * It drives the same services the kiosk runs (RunService, AttemptService, AttestService), so every row is hashed and ledgered:
 *   - Liam O'Connor finishes Workplace Safety Basics: all lessons, the exam (one question answered wrong, still a pass), a finger
 *     signature and his PIN. That writes a real record, certificate and kiosk evidence (lesson times, the exam answers, the signature).
 *   - Lena Fischer finishes every lesson and passes the Cybersecurity Awareness exam but does NOT sign: her run waits at "Sign to
 *     finish", the screen the guide shows.
 * Reading time is real: the server credits at most 20 seconds a tick and an article needs a share of its length, so the script
 * waits (a few minutes in all, both learners work side by side).
 *
 * FIXED KEYS the capture script (capture/training-delivery.cjs) relies on: PIN is the demo PIN from seed 55 (481516).
 *
 * IDEMPOTENT: a learner whose run is already finished (or already waiting for the signature) is skipped; a run part-way through is
 * resumed from where it stands.
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this seed from the command line.\n");
}

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
$app = rtrim($app, '/');
if (!is_file($app . '/config.php') || !is_dir($app . '/scripts')) {
    fwrite(STDERR, "seed 58-training-kiosk-runs: '$app' is not an application directory (set RIVETIT_APP_DIR).\n");
    exit(1);
}
chdir($app . '/scripts');

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
require_once "../vendor/autoload.php";

use ITFlow\Training\Api\ApiException;
use ITFlow\Training\Assign\AssignmentService;
use ITFlow\Training\Core\Ctx;
use ITFlow\Training\Core\Db;
use ITFlow\Training\Core\Ledger;
use ITFlow\Training\Core\TrainingSettings;
use ITFlow\Training\Kiosk\Core\KioskAuth;
use ITFlow\Training\Kiosk\Core\KioskCtx;
use ITFlow\Training\Kiosk\Core\KioskKeys;
use ITFlow\Training\Kiosk\Core\KioskSettings;
use ITFlow\Training\Kiosk\Core\RevisionCache;
use ITFlow\Training\Kiosk\Learn\AttemptService;
use ITFlow\Training\Kiosk\Learn\AttestService;
use ITFlow\Training\Kiosk\Learn\RunRepo;
use ITFlow\Training\Kiosk\Learn\RunService;
use ITFlow\Training\Reports\SnapshotService;
use ITFlow\Training\Core\Clock;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli->set_charset('utf8mb4');

const DEMO_PIN = '481516';
const DEVICE_TOKEN = 'ugdeliveryfabshopipadtoken00000000000001abc';   // the Fab Shop Training iPad from seed 55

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

/** A signature the way the kiosk sends it: a 1200 x 400 PNG with some ink on a transparent ground, as a data URL. */
function signaturePng(int $seed): string
{
    $im = imagecreatetruecolor(1200, 400);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
    imagealphablending($im, true);
    $ink = imagecolorallocate($im, 20, 30, 60);
    imagesetthickness($im, 7);
    mt_srand($seed);
    $x = 140; $y = 230;
    for ($i = 0; $i < 26; $i++) {
        $nx = $x + mt_rand(18, 42);
        $ny = max(90, min(320, $y + mt_rand(-70, 70)));
        imageline($im, $x, $y, $nx, $ny, $ink);
        $x = $nx; $y = $ny;
    }
    imageline($im, 130, 330, 1000, 300, $ink);
    ob_start();
    imagepng($im);
    $png = (string) ob_get_clean();
    imagedestroy($im);
    return 'data:image/png;base64,' . base64_encode($png);
}

$row = one("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1");
if (!$row) { fwrite(STDERR, "seed 58-training-kiosk-runs: run 00-core first.\n"); exit(1); }
$adminId = (int) $row['user_id'];
$session_user_id = $adminId;
$session_ip = '127.0.0.1';
$session_user_agent = 'user-guide demo seed';

$host = preg_replace('#^https?://#i', '', trim((string) ($config_base_url ?? 'localhost')));
$ctx = new Ctx($mysqli, $adminId, true, 3, 'https://' . rtrim((string) $host, '/'), TrainingSettings::fromDb($mysqli), 'user-guide demo seed', null);
$keys = KioskKeys::fromSecret((string) ($config_settings_enc_key ?? ''));
$ks = KioskSettings::fromDb($mysqli);
$kcore = new Ctx($mysqli, 0, false, 0, $ctx->baseUrl, TrainingSettings::fromDb($mysqli), 'user-guide demo seed', null);
$device = KioskAuth::deviceByTokenHash($mysqli, $ks, KioskAuth::tokenHash(DEVICE_TOKEN));
if ($device === null) { fwrite(STDERR, "seed 58-training-kiosk-runs: run 55-training-delivery first (the Fab Shop iPad is missing).\n"); exit(1); }
$kbase = new KioskCtx($kcore, $ks, $keys, $device, null, 'en', hrtime(true));
$fabId = (int) $device['kiosk_id'];

try {
    // [first, last, course, sign?]
    $plans = [
        ['Liam', "O'Connor", 'Workplace Safety Basics', true],
        ['Lena', 'Fischer', 'Cybersecurity Awareness', false],
    ];
    $active = [];
    foreach ($plans as [$first, $last, $course, $sign]) {
        $email = strtolower($first) . '.' . strtolower(str_replace("'", '', $last)) . '@summitridge.example';
        $cid = contactId($email);
        $courseId = courseId($course);
        $done = one("SELECT trun_id FROM training_runs WHERE trun_contact_id = $cid AND trun_course_id = $courseId
            AND trun_status IN ('completed', 'awaiting_signature') ORDER BY trun_id DESC LIMIT 1");
        if ($done && ($sign || true)) {
            say("  already finished or waiting to sign, skipped: $first $last - $course");
            continue;
        }
        $started = Db::tx($mysqli, static function () use ($mysqli, $device, $cid, $ks): array {
            $st = KioskAuth::startSession($mysqli, $device, $cid, 'learner', ['ks' => $ks, 'source' => 'local', 'lang' => 'en']);
            foreach (KioskAuth::startEvents($st, 'user-guide demo seed') as $e) {
                Ledger::append($mysqli, $e);
            }
            return $st;
        });
        $person = one('SELECT c.contact_name, cl.client_name FROM contacts c LEFT JOIN clients cl ON cl.client_id = c.contact_client_id WHERE c.contact_id = ' . $cid);
        $k = $kbase->withKsess($started['row'] + ['contact_name' => $person['contact_name'], 'first' => $first, 'dept' => (string) $person['client_name']]);
        $rs = new RunService($k);
        $state = $rs->start($courseId);
        $rev = RevisionCache::get($mysqli, (int) $state['revision_id']);
        $byUid = RunRepo::lessons($rev['doc']);
        $order = RunRepo::order($rev['doc']);
        $content = array_values(array_filter($order, static fn(string $u) => in_array((string) ($byUid[$u]['type'] ?? ''), ['article', 'document', 'image'], true)));
        $quizUid = '';
        foreach ($order as $u) {
            if ((string) ($byUid[$u]['type'] ?? '') === 'quiz') { $quizUid = $u; }
        }
        $doneNow = (array) $state['done'];
        $active[] = ['k' => $k, 'rs' => $rs, 'run' => (int) $state['run_id'], 'todo' => array_values(array_filter($content, static fn(string $u) => !isset($doneNow[$u]))),
                     'quiz' => $quizUid, 'rev' => $rev, 'sign' => $sign, 'ksess' => (int) $started['row']['ksess_id'], 'name' => "$first $last - $course", 'cid' => $cid, 'seed' => crc32($email)];
    }

    // Learners read side by side: open, wait for the credited reading time, finish.
    for ($round = 0; ; $round++) {
        $open = [];
        foreach ($active as $i => $a) {
            if (isset($a['todo'][$round])) {
                $a['rs']->lessonOpen($a['run'], $a['todo'][$round]);
                $open[] = $i;
            }
        }
        if ($open === []) {
            break;
        }
        say('  round ' . ($round + 1) . ': waiting for reading time...');
        for ($tries = 0; $tries < 40 && $open !== []; $tries++) {
            sleep(15);
            foreach ($open as $j => $i) {
                $a = $active[$i];
                $uid = $a['todo'][$round];
                $gate = $a['rs']->tick($a['run'], $uid, ['visible' => true, 'active' => true, 'playing' => false, 'pages_seen' => []]);
                if (!empty($gate['can_complete'])) {
                    $a['rs']->lessonComplete($a['run'], $uid, []);
                    unset($open[$j]);
                }
            }
        }
        if ($open !== []) {
            throw new RuntimeException('A lesson never reached its reading-time gate.');
        }
    }

    foreach ($active as $a) {
        $k = $a['k'];
        if ($a['quiz'] !== '') {
            $att = new AttemptService($k);
            $p = $att->start($a['run'], $a['quiz']);
            $questions = $a['rev']['doc']['questions'];
            $answers = [];
            $missed = !$a['sign'] ? true : false;   // Liam misses one question, Lena gets everything right
            foreach ($p['questions'] as $pq) {
                $quid = (string) $pq['uid'];
                $opts = $questions[$quid]['options'] ?? [];
                $right = [];
                $wrong = [];
                foreach ($opts as $o) {
                    if (!empty($o['correct'])) { $right[] = (string) $o['uid']; } else { $wrong[] = (string) $o['uid']; }
                }
                if (!$missed && empty($questions[$quid]['critical']) && $wrong !== []) {
                    $answers[$quid] = [$wrong[0]];
                    $missed = true;
                } else {
                    $answers[$quid] = $right;
                }
            }
            foreach ($answers as $quid => $sel) {
                $att->saveAnswer((int) $p['attempt_id'], (string) $quid, $sel);
            }
            $res = $att->submit((int) $p['attempt_id'], $answers);
            say('  exam submitted: ' . $a['name'] . ' (' . json_encode($res['result'] ?? ($res['passed'] ?? '')) . ')');
        }
        if ($a['sign']) {
            $r = (new AttestService($k))->attest($a['run'], signaturePng($a['seed']), DEMO_PIN);
            say('  signed and recorded: ' . $a['name'] . ' ' . json_encode($r['cert_number'] ?? ($r['record']['number'] ?? '')));
        } else {
            say('  waiting at Sign to finish: ' . $a['name']);
        }
        KioskAuth::endSessionAs($mysqli, $a['ksess'], 'done', ['actor_type' => 'kiosk', 'kiosk_id' => $fabId, 'user_agent' => 'user-guide demo seed']);
    }

    if ($active !== []) {
        (new AssignmentService($ctx))->reconcile(null, 'reconcile_now');
        SnapshotService::capture($mysqli, Clock::todayLocal());
    }
    say('Done.');
} catch (ApiException $e) {
    fwrite(STDERR, 'seed 58-training-kiosk-runs: ' . $e->getMessage() . ' ' . json_encode($e->fields) . ' ' . json_encode($e->data) . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'seed 58-training-kiosk-runs: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    exit(1);
}
