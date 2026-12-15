<?php

/*
 * Demo seed 52-training-question-library: more Question Library banks, so the guide can show nesting, "Used by"
 * and a bank no quiz uses yet (42-quizzes-question-library-paths-badges-and-covers.md).
 *
 *   Sub-bank   Phishing and e-mail          under "Cybersecurity core questions" (4 questions)
 *   Bank       Forklift operator questions  top level, not used by any quiz (3 questions)
 *   Sub-bank   Pre-use inspection           under it (4 questions)
 *
 * Needs 50-training-authoring (the two shared banks it creates).
 *
 * The Cybersecurity Awareness exam draws 4 questions from "Cybersecurity core questions" with
 * "Include sub-banks" OFF, so adding a sub-bank under it does not change that exam's pool and does not
 * mark the course as having unpublished changes. Nothing here touches a published course.
 *
 * Applies cleanly to a live demo (no waiting). Idempotent: a bank is skipped when one of that name
 * already sits under the same parent.
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this seed from the command line.\n");
}

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/claude-0/-home-user-RivetIT/8339db22-55d4-5b6a-82d2-15f5d4fccf58/scratchpad/demo-app';
$app = rtrim($app, '/');
if (!is_file($app . '/config.php') || !is_dir($app . '/scripts')) {
    fwrite(STDERR, "seed 52-training-question-library: '$app' is not an application directory (set RIVETIT_APP_DIR).\n");
    exit(1);
}
chdir($app . '/scripts');   // the app uses relative ../ requires, exactly like scripts/setup_cli.php

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
require_once "../vendor/autoload.php";

use ITFlow\Training\Api\ApiContext;
use ITFlow\Training\Api\ApiException;
use ITFlow\Training\Api\CatalogActions;
use ITFlow\Training\Api\CourseActions;
use ITFlow\Training\Api\LessonActions;
use ITFlow\Training\Api\PublishActions;
use ITFlow\Training\Api\QuizActions;
use ITFlow\Training\Authoring\CourseService;
use ITFlow\Training\Authoring\LessonService;
use ITFlow\Training\Core\Ctx;
use ITFlow\Training\Core\TrainingSettings;
use ITFlow\Training\Quiz\QuizService;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli->set_charset('utf8mb4');

// ---- who is "logged in" -----------------------------------------------------------------------------------
$row = $mysqli->query("SELECT user_id FROM users WHERE user_email = 'alex.morgan@summitridge.example' LIMIT 1")->fetch_assoc();
if (!$row) {
    fwrite(STDERR, "seed 52-training-question-library: run 00-core first (Alex Morgan is missing).\n");
    exit(1);
}
$adminId = (int) $row['user_id'];
// logAction() reads these globals, exactly as a web request would have them.
$session_user_id = $adminId;
$session_ip = '127.0.0.1';
$session_user_agent = 'user-guide demo seed';

$mod = $mysqli->query("SELECT config_module_enable_training AS enabled FROM settings WHERE company_id = 1")->fetch_assoc();
if ((int) ($mod['enabled'] ?? 0) !== 1) {
    fwrite(STDERR, "seed 52-training-question-library: the Training module is off (Settings > Modules > Show Training (LMS)).\n");
    exit(1);
}

$host = preg_replace('#^https?://#i', '', trim((string) ($config_base_url ?? 'localhost')));
$ctx = new Ctx($mysqli, $adminId, true, 3, 'https://' . rtrim((string) $host, '/'), TrainingSettings::fromDb($mysqli), 'user-guide demo seed', null);

// =====================================================================================================
// Helpers
// =====================================================================================================

/** Calls one of the Training JSON handlers exactly as agent/training_ajax.php would. */
function act(array $handler, array $input): array
{
    global $ctx;
    return $handler($ctx, new ApiContext('POST', $input, $ctx->settings));
}

function say(string $line): void
{
    echo $line . "\n";
}

function one(string $sql): ?array
{
    global $mysqli;
    $r = $mysqli->query($sql);
    $row = $r ? $r->fetch_assoc() : null;
    return $row ?: null;
}

function q(string $s): string
{
    global $mysqli;
    return "'" . $mysqli->real_escape_string($s) . "'";
}

function categoryId(string $name): int
{
    $r = one('SELECT tcat_id FROM training_categories WHERE tcat_name = ' . q($name) . ' AND tcat_archived_at IS NULL');
    if (!$r) {
        throw new RuntimeException("Training category '$name' is missing.");
    }
    return (int) $r['tcat_id'];
}

function userId(string $email): int
{
    $r = one('SELECT user_id FROM users WHERE user_email = ' . q($email) . ' AND user_status = 1');
    if (!$r) {
        throw new RuntimeException("User $email is missing (run 00-core first).");
    }
    return (int) $r['user_id'];
}

function courseId(string $name): int
{
    $r = one('SELECT course_id FROM training_courses WHERE course_name = ' . q($name) . ' ORDER BY course_id LIMIT 1');
    if (!$r) {
        throw new RuntimeException("Course '$name' does not exist.");
    }
    return (int) $r['course_id'];
}

function courseVersion(int $courseId): int
{
    global $ctx;
    return (int) (new CourseService($ctx))->courseObject($courseId)['version'];
}

function lessonVersion(int $lessonId): int
{
    global $ctx;
    return (int) (new LessonService($ctx))->get($lessonId)['version'];
}

/** One lesson: creates it, then writes its text (the builder makes the same two calls). */
function addLesson(int $courseId, ?int $sectionId, string $type, string $title, ?string $html = null, ?int $afterLessonId = null): array
{
    $input = ['course_id' => $courseId, 'type' => $type, 'lang' => 'en', 'title' => $title];
    if ($sectionId !== null) {
        $input['section_id'] = $sectionId;
    }
    if ($afterLessonId !== null) {
        $input['after_lesson_id'] = $afterLessonId;
    }
    $lesson = act([LessonActions::class, 'lessonCreate'], $input);
    if ($html !== null) {
        $lesson = act([LessonActions::class, 'lessonUpdate'], [
            'lesson_id' => $lesson['id'], 'version' => $lesson['version'], 'lang' => 'en', 'fields' => ['body_html' => $html],
        ]);
    }
    return $lesson;
}

function setLessonText(int $lessonId, string $html): void
{
    act([LessonActions::class, 'lessonUpdate'], [
        'lesson_id' => $lessonId, 'version' => lessonVersion($lessonId), 'lang' => 'en', 'fields' => ['body_html' => $html],
    ]);
}

/**
 * One question. $qd: type single|multi|truefalse, text, options [[label, correct, feedback?], ...]
 * (true/false: 'answer' => true|false instead), explanation?, topic?, points?, critical?
 */
function addQuestion(int $bankId, array $qd): int
{
    $created = act([QuizActions::class, 'questionCreate'], ['bank_id' => $bankId, 'type' => $qd['type'], 'lang' => 'en', 'text' => $qd['text']]);
    $options = [];
    if ($qd['type'] === 'truefalse') {
        foreach ($created['options'] as $i => $o) {
            $options[] = ['id' => $o['id'], 'correct' => $i === ($qd['answer'] ? 0 : 1)];
        }
    } else {
        foreach ($qd['options'] as $i => $o) {
            $entry = ['text' => $o[0], 'correct' => (bool) $o[1]];
            if (!empty($o[2])) {
                $entry['feedback'] = $o[2];
            }
            if (isset($created['options'][$i])) {
                $entry['id'] = $created['options'][$i]['id'];
            }
            $options[] = $entry;
        }
    }
    $text = ['text' => $qd['text']];
    foreach (['explanation', 'topic'] as $k) {
        if (!empty($qd[$k])) {
            $text[$k] = $qd[$k];
        }
    }
    act([QuizActions::class, 'questionUpdate'], [
        'question_id' => $created['id'], 'version' => $created['version'], 'lang' => 'en',
        'text' => $text,
        'structure' => ['points' => (int) ($qd['points'] ?? 1), 'critical' => !empty($qd['critical'])],
        'options' => $options,
    ]);
    return (int) $created['id'];
}

/** Adds questions to the bank of the quiz on $lessonId ("Written for this quiz"). */
function fillQuiz(int $lessonId, array $questions): void
{
    global $ctx;
    $quiz = (new QuizService($ctx))->get($lessonId);
    foreach ($questions as $qd) {
        addQuestion((int) $quiz['own_bank_id'], $qd);
    }
}

/** Creates a shared Question Library bank with its questions (skipped when a bank of that name exists). */
function ensureBank(string $name, string $description, array $questions): int
{
    $r = one('SELECT qbank_id FROM training_question_banks WHERE qbank_name = ' . q($name)
        . ' AND qbank_course_id IS NULL AND qbank_parent_id IS NULL AND qbank_quiz_lesson_id IS NULL');
    if ($r) {
        say("  bank exists, skipped: $name");
        return (int) $r['qbank_id'];
    }
    $bank = act([QuizActions::class, 'bankCreate'], ['name' => $name, 'description' => $description]);
    foreach ($questions as $qd) {
        addQuestion((int) $bank['id'], $qd);
    }
    say("  bank created: $name (" . count($questions) . ' questions)');
    return (int) $bank['id'];
}

/**
 * Turns the quiz lesson into the course's final exam, sets its rules and intro. The quiz starts with
 * one implicit source that draws every question written for it; $draw adds shared banks as more
 * sources: [[bankId, count], ...] (count 0 = all).
 */
function setupExam(int $lessonId, array $settings, array $draw = [], ?string $intro = null, string $role = 'exam'): void
{
    global $ctx;
    $quiz = (new QuizService($ctx))->get($lessonId);
    $fields = $settings + ['role' => $role];
    if ($intro !== null) {
        $fields['intro'] = $intro;
    }
    act([QuizActions::class, 'quizUpdate'], ['quiz_id' => $quiz['id'], 'version' => $quiz['version'], 'fields' => $fields]);
    foreach ($draw as [$bankId, $count]) {
        act([QuizActions::class, 'quizRuleAdd'], ['quiz_id' => $quiz['id'], 'bank_id' => $bankId, 'include_descendants' => false, 'count' => $count]);
    }
}

function publish(int $courseId, string $note): int
{
    $r = act([PublishActions::class, 'publish'], [
        'course_id' => $courseId, 'change_note' => $note, 'requires_retraining' => false, 'acknowledge_warnings' => true,
    ]);
    return (int) $r['number'];
}

function setCourse(int $courseId, array $fields, array $tags = []): void
{
    act([CourseActions::class, 'courseUpdate'], ['course_id' => $courseId, 'version' => courseVersion($courseId), 'fields' => $fields]);
    if ($tags) {
        act([CourseActions::class, 'courseSetTags'], ['course_id' => $courseId, 'tags' => $tags]);
    }
}

function newCourse(array $in): int
{
    $r = act([CourseActions::class, 'courseCreate'], $in + ['kind' => 'training', 'languages' => ['en']]);
    return (int) $r['course_id'];
}

function section(int $courseId, string $title): int
{
    return (int) act([CourseActions::class, 'sectionCreate'], ['course_id' => $courseId, 'title' => $title])['id'];
}

/**
 * Runs $build for a course that does not exist yet. An existing finished course is skipped; a
 * never-published one with no lessons (an interrupted run) is deleted first. If the build fails
 * before the course was ever published, the half-built draft is deleted so the next run starts clean.
 */
function buildCourse(string $name, callable $build): void
{
    global $ctx;
    $c = one('SELECT c.course_id, c.course_current_revision_id, (SELECT COUNT(*) FROM training_lessons l WHERE l.lesson_course_id = c.course_id) AS lessons
        FROM training_courses c WHERE c.course_name = ' . q($name) . ' ORDER BY c.course_id LIMIT 1');
    if ($c !== null) {
        if ($c['course_current_revision_id'] === null && (int) $c['lessons'] === 0) {
            (new CourseService($ctx))->deleteDraft((int) $c['course_id']);
            say("  removed an empty leftover draft of: $name");
        } else {
            say("  course exists, skipped: $name");
            return;
        }
    }
    try {
        $build();
    } catch (\Throwable $e) {
        $c = one('SELECT course_id, course_current_revision_id FROM training_courses WHERE course_name = ' . q($name) . ' ORDER BY course_id LIMIT 1');
        if ($c !== null && $c['course_current_revision_id'] === null) {
            try {
                (new CourseService($ctx))->deleteDraft((int) $c['course_id']);
            } catch (\Throwable $ignored) {
            }
        }
        throw $e;
    }
}


// =====================================================================================================
// Build
// =====================================================================================================

/** A shared bank (or sub-bank under $parentId) with its questions; skipped when it already exists there. */
function ensureShared(string $name, string $description, array $questions, ?int $parentId = null): int
{
    $parentSql = $parentId === null ? 'qbank_parent_id IS NULL' : 'qbank_parent_id = ' . (int) $parentId;
    $r = one('SELECT qbank_id FROM training_question_banks WHERE qbank_name = ' . q($name)
        . ' AND qbank_course_id IS NULL AND qbank_quiz_lesson_id IS NULL AND ' . $parentSql);
    if ($r) {
        say("  bank exists, skipped: $name");
        return (int) $r['qbank_id'];
    }
    $input = ['name' => $name, 'description' => $description];
    if ($parentId !== null) {
        $input['parent_id'] = $parentId;
    }
    $bank = act([QuizActions::class, 'bankCreate'], $input);
    foreach ($questions as $qd) {
        addQuestion((int) $bank['id'], $qd);
    }
    say("  bank created: $name (" . count($questions) . ' questions)');
    return (int) $bank['id'];
}

say('Training question library seed');

try {
    $cyber = one("SELECT qbank_id FROM training_question_banks WHERE qbank_name = 'Cybersecurity core questions' AND qbank_parent_id IS NULL AND qbank_course_id IS NULL");
    if (!$cyber) {
        throw new RuntimeException("The shared bank 'Cybersecurity core questions' is missing (run 50-training-authoring first).");
    }

    ensureShared('Phishing and e-mail', 'Spotting and reporting suspicious messages.', [
        ['type' => 'single', 'topic' => 'Phishing', 'text' => 'Which detail is the best sign that an e-mail from "IT Support" is a fake?',
         'options' => [['The real sender address belongs to an unrelated website', true], ['It was sent in the morning', false],
                       ['It has the company logo', false], ['It is addressed to you by name', false]],
         'explanation' => 'Anyone can type "IT Support" as a display name. The address behind it is what counts.'],
        ['type' => 'truefalse', 'topic' => 'Phishing', 'text' => 'An e-mail that threatens to close your account in one hour is probably genuine, because it is urgent.', 'answer' => false,
         'explanation' => 'Urgency is a pressure tactic. Stop, check, and report it.'],
        ['type' => 'multi', 'topic' => 'Phishing', 'text' => 'Which of these should make you suspicious of an attachment? Select all that apply.',
         'options' => [['You were not expecting it', true], ['It asks you to enable macros', true], ['It is a PDF from a colleague you were just talking to', false], ['The sender urges you to open it now', true]],
         'explanation' => 'Unexpected files, requests to enable macros and pressure to open them are classic warning signs.'],
        ['type' => 'single', 'topic' => 'Reporting', 'text' => 'You received a suspicious e-mail. What do you do?',
         'options' => [['Use the Report phishing button, then delete it', true], ['Reply and ask whether it is real', false], ['Forward it to everyone as a warning', false], ['Ignore it and leave it in your inbox', false]]],
    ], (int) $cyber['qbank_id']);

    $forklift = ensureShared('Forklift operator questions', 'Powered industrial truck questions for refreshers and sign-off exams.', [
        ['type' => 'single', 'topic' => 'Operation', 'text' => 'You are carrying a load up a ramp. Which way do the forks face?',
         'options' => [['Downhill, behind you', false], ['Uphill, with the load in front of you', true], ['Sideways', false], ['It does not matter', false]],
         'explanation' => 'Loaded forks always point uphill, so the load cannot slide off.'],
        ['type' => 'truefalse', 'topic' => 'Operation', 'text' => 'You may let a coworker ride on the forks to reach a high shelf.', 'answer' => false,
         'critical' => true, 'points' => 2, 'explanation' => 'Nobody rides on the forks. Use an approved platform or a lift.'],
        ['type' => 'single', 'topic' => 'Pedestrians', 'text' => 'A pedestrian steps into your path. What do you do?',
         'options' => [['Sound the horn and keep moving', false], ['Stop, sound the horn if needed, and wait until they are clear', true], ['Swerve around them', false]]],
    ]);
    ensureShared('Pre-use inspection', 'The daily walk-around before the truck leaves the charging bay.', [
        ['type' => 'single', 'topic' => 'Inspection', 'text' => 'Before you start a shift, the forklift horn does not work. What do you do?',
         'options' => [['Use it anyway and shout', false], ['Tag it out of service and report it', true], ['Fix it yourself', false]],
         'critical' => true, 'explanation' => 'A truck with a defect is taken out of service until it is repaired.'],
        ['type' => 'multi', 'topic' => 'Inspection', 'text' => 'Which items are part of the daily pre-use check? Select all that apply.',
         'options' => [['Tires and wheels', true], ['Forks and mast chains', true], ['Seat belt', true], ['The radio', false]]],
        ['type' => 'truefalse', 'topic' => 'Inspection', 'text' => 'You only need to complete the checklist when you suspect a problem.', 'answer' => false],
        ['type' => 'single', 'topic' => 'Inspection', 'text' => 'Where do you record the result of the pre-use check?',
         'options' => [['On the truck\'s daily checklist', true], ['Nowhere, if everything is fine', false], ['In a personal notebook', false]]],
    ], (int) $forklift);

    say('Done.');
} catch (ApiException $e) {
    fwrite(STDERR, 'seed 52-training-question-library: ' . $e->getMessage() . ' ' . json_encode($e->fields) . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'seed 52-training-question-library: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    exit(1);
}
