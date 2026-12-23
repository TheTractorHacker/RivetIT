<?php
// Script schedules for a Core that can also run when a computer starts and read a cron on a time zone (rivet-core #296). Everything here is shown only when
// the installed Core can do it: with the capabilities off the page is byte for byte what it was. No database needed (the capabilities are passed in).
require_once __DIR__ . '/support/test_bootstrap.php';
if (!function_exists('nullable_htmlentities')) { function nullable_htmlentities($s) { return htmlentities((string) $s, ENT_QUOTES, 'UTF-8'); } }
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/rmm_scr_ui.php';

$f = 0;
function t(string $n, $got, $want): void { global $f; $ok = $got === $want; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok ? '' : ' got ' . json_encode($got) . ' want ' . json_encode($want)) . "\n"; if (!$ok) { $f++; } }
function has(string $n, string $hay, string $needle): void { t($n, str_contains($hay, $needle), true); }
function lacks(string $n, string $hay, string $needle): void { t($n, str_contains($hay, $needle), false); }

$GLOBALS['rivet_company_tz_override'] = 'America/Chicago';
$winter = new DateTimeImmutable('2027-01-10 12:00:00', new DateTimeZone('UTC'));
$spring = new DateTimeImmutable('2027-03-20 12:00:00', new DateTimeZone('UTC'));
$choices = [['script' => ['script_id' => 7, 'name' => 'Kiosk reset', 'language' => 'powershell', 'current_version' => 3, 'platform' => 'windows'], 'versions' => [['version' => 3, 'params' => []]]]];
$scope = ['clients' => [], 'sites' => [], 'groups' => [4 => 'Shop kiosks'], 'tags' => [], 'devices' => [], 'policies' => []];
$counts = [4 => ['name' => 'Shop kiosks', 'count' => 12]];
$sched = ['schedule_id' => 5, 'name' => 'Kiosk daily', 'script_id' => 7, 'script_name' => 'Kiosk reset', 'script_version' => 3, 'body_sha256' => str_repeat('a', 64), 'params' => [],
    'target' => ['type' => 'group', 'id' => 4], 'kind' => 'cron', 'interval_s' => null, 'cron' => '0 11 * * *', 'jitter_s' => 0, 'overlap' => 'skip', 'expires_s' => 82800, 'timeout_s' => 900,
    'enabled' => true, 'approval_id' => null, 'approved' => true, 'next_run_at' => null, 'last_run_at' => null, 'execution_context' => 'system', 'user_session' => null];
$off = ['run_on_start' => false, 'time_zone' => false];
$on = ['run_on_start' => true, 'time_zone' => true];
$form = static fn (?array $s, array $caps, ?array $draft = null, ?DateTimeImmutable $now = null): string => rivetRmmScrScheduleForm($s, $choices, $scope, 'tok', $draft, ['group_counts' => $counts, 'now' => $now ?? $winter, 'caps' => $caps]);

// ---- the capabilities are asked of the code, not of a version text
$c = rivetSchedCoreCaps();
t('caps have both keys, as booleans', [is_bool($c['run_on_start']), is_bool($c['time_zone'])], [true, true]);
t('a time zone is offered when CronSchedule can read one', $c['time_zone'], method_exists(\RivetCore\Rmm\Scripts\CronSchedule::class, 'nextIn'));
t('without a database the page cannot tell the columns exist, so it offers nothing', rivetRmmScrScheduleCaps(), $off);

// ---- a Core without them: the page is exactly what it was
$base = rivetRmmScrScheduleForm(null, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
t('caps off: the new form is identical', $form(null, $off), $base);
t('caps off: an old schedule is identical', $form($sched, $off), rivetRmmScrScheduleForm($sched, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]));
lacks('caps off: no start box', $base, 'Also run it when a computer starts');
lacks('caps off: no follow offer', $form($sched, $off), 'Follow local time');
has('caps off: the old daylight-saving text', $base, 'When daylight saving changes, this runs one hour earlier or later until you set the time again.');
has('caps off: cron is UTC', $base, 'Advanced: custom timetable (cron) in UTC');
t('caps off: the cadence is as it was', rivetRmmScrCadence($sched, $winter), 'Every day at 05:00 CST (stored as 11:00 UTC)');

// ---- a new schedule on a Core with both
$n = $form(null, $on);
has('the start box', $n, 'type="checkbox" id="sch_onstart" name="on_start" value="1">');
has('it says sleep of 15 minutes counts', $n, 'Waking up after 15 minutes or more of sleep counts as a start too.');
has('and warns about a script that restarts the computer', $n, 'Do not use this for a script that restarts the computer: it would run again after every restart.');
lacks('the start box is not ticked for a new schedule', $n, 'id="sch_onstart" name="on_start" value="1" checked');
t('the start box sits under When, before Advanced', strpos($n, 'id="sch_onstart"') > strpos($n, '>When<') && strpos($n, 'id="sch_onstart"') < strpos($n, 'id="sch-adv"'), true);
has('daylight saving is handled', $n, 'Daylight saving is handled for you');
lacks('the "earlier or later" note is gone', $n, 'one hour earlier or later');
lacks('a new schedule has nothing to follow', $n, 'Follow local time');
has('Advanced picks the zone', $n, 'name="cron_zone"');
has('company time is the default zone of a new cron', $n, '<option value="company" data-label="America/Chicago" selected>');
lacks('Advanced is no longer UTC only', $n, 'Advanced: custom timetable (cron) in UTC');
t('no inline handlers', preg_match('/\son[a-z]+\s*=\s*["\']/i', $n), 0);

// ---- an old UTC schedule: it opens with its local time and is offered the move
$o = $form($sched, $on);
has('opens at its local time', $o, 'name="at" value="05:00"');
has('the follow offer', $o, 'name="follow_local" value="1">');
lacks('not ticked by itself', $o, 'name="follow_local" value="1" checked');
has('says it may need approving again', $o, 'a second person may have to approve it again');
has('the UTC note is shown', $o, 'id="sch_dst">Times are in the company time zone');
has('the local note is hidden until ticked', $o, 'form-text d-none" id="sch_dst_local"');
$ticked = $form($sched, $on, ['when_form' => ['when' => 'daily', 'at' => '05:00', 'follow_local' => true, 'on_start' => true]]);
has('after a refused save the box stays ticked', $ticked, 'name="follow_local" value="1" checked');
has('and the local note is the shown one', $ticked, 'form-text" id="sch_dst_local"');
has('and the start box stays ticked', $ticked, 'name="on_start" value="1" checked');
$spring1 = $form($sched, $on, null, $spring);
has('in spring the same UTC schedule shows the shifted time', $spring1, 'name="at" value="06:00"');

// ---- a schedule already kept on the company clock: no shift, no offer
$loc = ['cron' => '0 5 * * *', 'timezone' => 'America/Chicago', 'on_start' => true] + $sched;
foreach ([['winter', $winter], ['spring', $spring]] as [$label, $now]) {
    $lf = $form($loc, $on, null, $now);
    has("local schedule opens at 05:00 in $label", $lf, 'name="at" value="05:00"');
    lacks("and has no follow offer in $label", $lf, 'Follow local time');
    has("and its start box is ticked in $label", $lf, 'id="sch_onstart" name="on_start" value="1" checked');
    lacks("and no UTC note in $label", $lf, 'one hour earlier or later');
}
t('cadence of a local schedule', rivetRmmScrCadence($loc, $winter), 'Every day at 05:00 (America/Chicago), and when a computer starts');
t('cadence with a start on an interval', rivetRmmScrCadence(['kind' => 'interval', 'interval_s' => 3600, 'on_start' => true], $winter), 'Every 1 hour, and when a computer starts');
t('cadence of an old UTC schedule that also runs at start', rivetRmmScrCadence(['on_start' => true] + $sched, $winter), 'Every day at 05:00 CST (stored as 11:00 UTC), and when a computer starts');
t('cadence of another zone stays in Advanced words', rivetRmmScrCadence(['cron' => '30 2 * * *', 'timezone' => 'Europe/Berlin'] + $sched, $winter), 'Every day at 02:30 Europe/Berlin (cron 30 2 * * *)');
$foreign = $form(['cron' => '30 2 * * *', 'timezone' => 'Europe/Berlin'] + $sched, $on);
has('another zone opens in Advanced', $foreign, '<details class="mt-3" id="sch-adv" open>');
has('and keeps its zone as an option', $foreign, '<option value="keep" data-label="Europe/Berlin" selected>Europe/Berlin (as saved)</option>');
$utcAdv = $form(['cron' => '*/15 6-9 * * *'] + $sched, $on);
has('an old advanced cron stays in UTC', $utcAdv, '<option value="UTC" data-label="UTC" selected>UTC</option>');

// ---- the sentence
has('the sentence says it also runs at start', $form(null, $on, ['when_form' => ['when' => 'daily', 'at' => '05:00', 'on_start' => true]]), 'Runs every day at 05:00, and also when a computer starts, on the group Shop kiosks.');
t('sentence helper', rivetSchedSentence('every day at 05:00', 'the group X', null, true), 'Runs every day at 05:00, and also when a computer starts, on the group X.');
t('sentence helper unchanged without it', rivetSchedSentence('every day at 05:00', 'the group X', 82800), 'Runs every day at 05:00 on the group X. Computers that are off get it when they start, up to 23 hours later.');

// ---- what is posted
$post = ['when' => 'daily', 'at' => '05:00', 'days' => [], 'dom' => '1'];
$z = static fn (array $p, array $o = ['zone' => true]): array => rivetSchedTimingFromPost($p, 'America/Chicago', $winter, $o);
t('zone-aware daily: the local expression and the zone', $z($post)['timing'], ['kind' => 'cron', 'cron' => '0 5 * * *', 'timezone' => 'America/Chicago']);
t('zone-aware weekdays: local days, no shift', $z(['when' => 'weekdays', 'at' => '21:00', 'days' => ['1', '3', '5']] + $post)['timing'], ['kind' => 'cron', 'cron' => '0 21 * * 1,3,5', 'timezone' => 'America/Chicago']);
t('zone-aware monthly at 21:00 is allowed (UTC could not)', $z(['when' => 'monthly', 'at' => '21:00', 'dom' => '28'] + $post)['timing']['cron'], '0 21 28 * *');
t('an old UTC schedule not moved: a UTC expression and the zone UTC', $z($post, ['zone' => true, 'local' => false])['timing'], ['kind' => 'cron', 'cron' => '0 11 * * *', 'timezone' => 'UTC']);
t('without zone support nothing about a zone is posted', $z($post, [])['timing'], ['kind' => 'cron', 'cron' => '0 11 * * *']);
t('an interval has no zone', $z(['when' => 'interval', 'interval_value' => '4', 'interval_unit' => 'hour'] + $post)['timing'], ['kind' => 'interval', 'interval_s' => 14400]);
t('advanced cron on company time', $z(['when' => 'cron', 'cron' => '30 2 * * *', 'cron_zone' => 'company'])['timing'], ['kind' => 'cron', 'cron' => '30 2 * * *', 'timezone' => 'America/Chicago']);
t('advanced cron on UTC', $z(['when' => 'cron', 'cron' => '30 2 * * *', 'cron_zone' => 'UTC'])['timing']['timezone'], 'UTC');
t('advanced cron on the zone it was saved with', $z(['when' => 'cron', 'cron' => '30 2 * * *', 'cron_zone' => 'keep'], ['zone' => true, 'keep_zone' => 'Europe/Berlin'])['timing']['timezone'], 'Europe/Berlin');
t('an unknown choice falls back to UTC, never to a guess', $z(['when' => 'cron', 'cron' => '30 2 * * *', 'cron_zone' => 'Mars/Base'])['timing']['timezone'], 'UTC');
t('advanced cron without zone support: as before', $z(['when' => 'cron', 'cron' => '30 2 * * *'], [])['timing'], ['kind' => 'cron', 'cron' => '30 2 * * *']);
if (method_exists(\RivetCore\Rmm\Scripts\CronSchedule::class, 'nextIn')) {   // only a Core with time zones can compute them; the page offers none otherwise
    t('the next runs of a local cron follow the zone', array_map(static fn ($d) => $d->format('Y-m-d H:i T'), rivetSchedNextRuns('0 5 * * *', 'America/Chicago', 2, $winter, 'America/Chicago')), ['2027-01-11 05:00 CST', '2027-01-12 05:00 CST']);
}

// ---- the last runs say why they happened
t('a run at its time', rivetRmmScrTriggerWords(['trigger' => 'time']), 'Scheduled time');
t('a run because a computer started', rivetRmmScrTriggerWords(['trigger' => 'start']), 'A computer started');
t('starts held back, whatever the reason', rivetRmmScrTriggerWords(['trigger' => 'held']), 'Held back');
has('the hint names Fast Startup and links the docs', $n, 'turn Windows Fast Startup off on them so that every start counts (<a href="' . RIVET_SCHED_FASTSTART_DOC . '"');
has('the link goes to the docs section', RIVET_SCHED_FASTSTART_DOC, 'ENDPOINT_AGENT.md#27-windows-fast-startup-and-schedules-that-run-when-a-computer-starts');
t('the docs have that section, with the command and the hibernation note', (bool) preg_match('/^## 27\. Windows Fast Startup and schedules that run when a computer starts$/m', $docs = file_get_contents(__DIR__ . '/../docs/ENDPOINT_AGENT.md')) && str_contains($docs, 'powercfg /h off') && str_contains($docs, 'also turns off hibernation'), true);
lacks('caps off: the hint is not there', $base, 'Fast Startup');
t('an old Core says nothing and means its time', rivetRmmScrTriggerWords([]), 'Scheduled time');
t('the field names live in one place', array_keys(RIVET_SCHED_CORE_FIELDS), ['on_start', 'timezone', 'trigger', 'start_notice', 'held_back']);

echo $f === 0 ? "ok\n" : "$f FAILED\n";
exit($f === 0 ? 0 : 1);
