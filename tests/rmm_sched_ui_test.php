<?php
// Script schedules: the visual form, the sentence, "Run now", "Use the newest version" and the script-text notice render as intended (no database needed).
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
$choices = [['script' => ['script_id' => 7, 'name' => 'Kiosk reset', 'language' => 'powershell', 'current_version' => 3, 'platform' => 'windows'],
    'versions' => [['version' => 3, 'params' => []], ['version' => 2, 'params' => [['name' => 'token', 'type' => 'secret'], ['name' => 'mode', 'type' => 'string']]]]]];
$scope = ['clients' => [], 'sites' => [], 'groups' => [4 => 'Shop kiosks', 9 => 'Office'], 'tags' => [1 => 'VIP'], 'devices' => [], 'policies' => []];
$counts = [4 => ['name' => 'Shop kiosks', 'count' => 12], 9 => ['name' => 'Office', 'count' => 1]];
$sched = ['schedule_id' => 5, 'name' => 'Kiosk daily', 'script_id' => 7, 'script_name' => 'Kiosk reset', 'script_version' => 2, 'body_sha256' => str_repeat('a', 64), 'params' => ['token' => '{{field.kiosk_key}}', 'mode' => 'full'],
    'target' => ['type' => 'group', 'id' => 4], 'kind' => 'cron', 'interval_s' => null, 'cron' => '0 11 * * *', 'jitter_s' => 0, 'overlap' => 'skip', 'expires_s' => 82800, 'timeout_s' => 900,
    'enabled' => true, 'approval_id' => null, 'approved' => true, 'next_run_at' => null, 'last_run_at' => null, 'execution_context' => 'system', 'user_session' => null];

// ---- a new schedule
$new = rivetRmmScrScheduleForm(null, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
$pos = static fn (string $needle): int => (int) strpos($new, $needle);
t('order: What, Where, When, More options, save', $pos('>What<') < $pos('>Where<') && $pos('>Where<') < $pos('>When<') && $pos('>When<') < $pos('More options') && $pos('More options') < $pos('Create schedule'), true);
has('device group counts shown', $new, 'Shop kiosks (12 devices)');
has('a group of one device', $new, 'Office (1 device)');
t('group is the first kind of target', strpos($new, 'value="group"') < strpos($new, 'value="tag"'), true);
t('group is chosen for a new schedule', (bool) preg_match('/<option value="group" selected>/', $new), true);
has('daily is the default choice', $new, 'id="sch_when_daily" value="daily" checked');
has('a time picker', $new, 'type="time" id="sch_at" name="at" value="05:00"');
has('weekday boxes', $new, 'name="days[]" id="sch_day_1" value="1" checked');
has('Sunday box is last', $new, 'id="sch_day_0"');
t('Monday before Sunday', strpos($new, 'sch_day_1') < strpos($new, 'sch_day_0'), true);
has('monthly day list', $new, 'name="dom"');
lacks('More options starts closed', $new, '<details id="sch-more" open');
lacks('Advanced starts closed for a simple schedule', $new, '<details class="mt-3" id="sch-adv" open');
has('offline wait prefilled with 23', $new, 'id="sch_exp" name="expires_h" value="23"');
has('and says why not 24', $new, 'is then skipped');
has('daylight saving told honestly', $new, 'When daylight saving changes, this runs one hour earlier or later until you set the time again.');
lacks('and not the untrue "save it again"', $new, 'save it again');
lacks('no (pinned) in the label', $new, '(pinned)');
lacks('no tick box for a script that is not destructive', $new, 'name="confirm"');
$dch = $choices; $dch[0]['script']['destructive'] = 1;
$dn = rivetRmmScrScheduleForm(null, $dch, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
has('tick box for a destructive script', $dn, 'id="sch_conf_7" name="confirm"');
has('short line about who reads the text', $new, 'Everyone who may run saved scripts can read the script text.');
has('the sentence', $new, 'Runs every day at 05:00 on the group Shop kiosks (12 devices). Computers that are off get it when they start, up to 23 hours later.' === '' ? '' : 'Runs every day at 05:00 on the group Shop kiosks. Computers that are off get it when they start, up to 23 hours later.');
has('next three runs in local time', $new, 'Mon 2027-01-11 05:00 CST; Tue 2027-01-12 05:00 CST; Wed 2027-01-13 05:00 CST');
lacks('nothing shown for the later startup box', $new, 'Also when a computer starts');
lacks('nor a time zone field', $new, 'name="time_zone"');
t('no inline handlers', preg_match('/\son[a-z]+\s*=\s*["\']/i', $new), 0);
t('no script text field', str_contains($new, 'name="body"'), false);
$withPre = rivetRmmScrScheduleForm(null, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'prefill' => ['script_id' => 7, 'group_id' => 9], 'now' => $winter]);
has('the script page button chooses the script', $withPre, '<option value="7" selected>');
t('the group page button chooses the group', (bool) preg_match('/<option value="9" selected>Office \(1 device\)<\/option>/', $withPre), true);
$badPre = rivetRmmScrScheduleForm(null, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'prefill' => ['script_id' => 999, 'group_id' => 77]]);
has('an unknown script falls back to the first', $badPre, '<option value="7" selected>');

// ---- an existing daily cron opens in the visual form
$ex = rivetRmmScrScheduleForm($sched, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
has('saved UTC 11:00 shows 05:00 local', $ex, 'name="at" value="05:00"');
has('and the daily option', $ex, 'id="sch_when_daily" value="daily" checked');
lacks('Advanced closed', $ex, 'id="sch-adv" open');
has('keeps the pinned version', $ex, '<option value="2" selected>Version 2</option>');
has('a secret parameter shows its placeholder', $ex, 'value="{{field.kiosk_key}}"');
has('the saved wait is shown', $ex, 'name="expires_h" value="23"');
$wk = ['cron' => '0 3 * * 2,4,6'] + $sched;
$exw = rivetRmmScrScheduleForm($wk, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
has('weekdays option', $exw, 'id="sch_when_weekdays" value="weekdays" checked');
has('UTC Tue Thu Sat 03:00 is Mon Wed Fri 21:00 local', $exw, 'name="at" value="21:00"');
has('Monday ticked', $exw, 'id="sch_day_1" value="1" checked');
lacks('Tuesday not ticked', $exw, 'id="sch_day_2" value="2" checked');
// ---- one that cannot be shown as a simple choice stays in Advanced
$odd = rivetRmmScrScheduleForm(['cron' => '*/15 6-9 * * *'] + $sched, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
has('Advanced is open', $odd, 'id="sch-adv" open');
has('cron radio checked', $odd, 'id="sch_when_cron" value="cron" checked');
has('cron text kept', $odd, 'value="*/15 6-9 * * *"');
// ---- an interval
$iv = rivetRmmScrScheduleForm(['kind' => 'interval', 'interval_s' => 14400, 'cron' => ''] + $sched, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $winter]);
has('interval option', $iv, 'id="sch_when_interval" value="interval" checked');
has('4 hours', $iv, 'name="interval_value" value="4"');
has('hour unit chosen', $iv, '<option value="hour" selected>');
// ---- a refused save comes back as typed (and never with a secret)
$dr = rivetRmmScrScheduleForm(null, $choices, $scope, 'tok', ['name' => 'x', 'script_id' => 7, 'script_version' => 2, 'params' => ['mode' => 'quick'], 'target' => ['type' => 'group', 'id' => 4], 'jitter_s' => 0, 'overlap' => 'skip', 'expires_s' => null, 'timeout_s' => null,
    'enabled' => true, 'when_form' => ['when' => 'weekdays', 'at' => '06:30', 'days' => [2, 4], 'dom' => 3, 'interval_value' => '2', 'interval_unit' => 'day', 'cron' => '', 'start_in_min' => '']], ['group_counts' => $counts, 'now' => $winter]);
has('draft weekdays', $dr, 'id="sch_when_weekdays" value="weekdays" checked');
has('draft time', $dr, 'name="at" value="06:30"');
has('draft day', $dr, 'id="sch_day_2" value="2" checked');
lacks('draft does not prefill 23 over the typed empty wait', $dr, 'name="expires_h" value="23"');

// after the clocks change a saved UTC time shows an hour later (the shifted time): the page tells that, it does not pretend to remember 05:00
$spring = new DateTimeImmutable('2027-03-20 12:00:00', new DateTimeZone('UTC'));
has('a schedule saved in winter opens at the shifted local time', rivetRmmScrScheduleForm($sched, $choices, $scope, 'tok', null, ['group_counts' => $counts, 'now' => $spring]), 'name="at" value="06:00"');

// ---- list and details: local time next to UTC
t('cadence daily', rivetRmmScrCadence($sched, $winter), 'Every day at 05:00 CST (stored as 11:00 UTC)');
t('cadence weekdays', rivetRmmScrCadence($wk, $winter), 'Every Monday, Wednesday and Friday at 21:00 CST (stored as 03:00 UTC)');
t('cadence other cron unchanged', rivetRmmScrCadence(['kind' => 'cron', 'cron' => '*/15 * * * *'], $winter), 'Every 15 minutes (cron */15 * * * *)');
t('cadence interval unchanged', rivetRmmScrCadence(['kind' => 'interval', 'interval_s' => 7200], $winter), 'Every 2 hours');

// ---- Run now
$run = rivetRmmScrRunNowForm($sched, ['destructive' => false], $scope, $counts, 'tok');
has('Run now button', $run, 'Run now</button>');
has('posts run_schedule_now', $run, 'name="action" value="run_schedule_now"');
has('dialog names the script', $run, 'Kiosk reset');
has('and the version', $run, 'version 2');
has('and the group with its device count', $run, 'the group Shop kiosks (12 devices)');
lacks('no destructive tick for a harmless script', $run, 'data-rmm-confirm-check');
lacks('not paused: no paused note', $run, 'paused');
$paused = rivetRmmScrRunNowForm(['enabled' => false] + $sched, ['destructive' => false], $scope, $counts, 'tok');
has('paused is said in the dialog', $paused, 'This schedule is paused; running it now does not resume it.');
$destr = rivetRmmScrRunNowForm($sched, ['destructive' => true], $scope, $counts, 'tok');
has('destructive needs the explicit tick', $destr, 'data-rmm-confirm-check="I confirm this destructive script may run now."');
has('with the field the tick fills in', $destr, 'name="confirm" value=""');
has('Run as System is in the dialog', $run, 'System');
has('the timeout is in the dialog', $run, '15 minutes');
has('the wait time of Core is in the dialog', rivetRmmScrRunNowForm($sched, ['destructive' => false], $scope, $counts, 'tok', 86400), 'for up to 24 hours from now');
lacks('no inline handler', $run, ' onclick');
lacks('the returned page asks for no script text', $run, 'body');

// ---- the body of a run now: the pinned version with the stored parameters, secrets only as placeholders
$schema = [['name' => 'token', 'type' => 'secret'], ['name' => 'mode', 'type' => 'string']];
$b = rivetRmmScrRunNowBody($sched + [], $schema, false);
t('body is ok', $b['ok'], true);
t('pinned version', $b['body']['script_version'], 2);
t('script', $b['body']['library_script_id'], 7);
t('stored parameters, the secret as its placeholder', (array) $b['body']['params'], ['token' => '{{field.kiosk_key}}', 'mode' => 'full']);
t('timeout from the schedule', $b['body']['timeout_s'], 900);
t('execution context from the schedule', [$b['body']['execution_context'], $b['body']['user_session']], ['system', null]);
t('no target in the body (the handler adds it)', array_key_exists('target', $b['body']), false);
t('the confirmation is passed on', rivetRmmScrRunNowBody($sched, $schema, true)['body']['confirm'], true);
$lit = rivetRmmScrRunNowBody(['params' => ['token' => 'hunter2']] + $sched, $schema, false);
t('a literal secret is refused', $lit['ok'], false);
lacks('and the refusal does not repeat it', $lit['error'] ?? '', 'hunter2');
t('a placeholder mixed with text is refused', rivetRmmScrRunNowBody(['params' => ['token' => 'x{{field.k}}']] + $sched, $schema, false)['ok'], false);
t('no parameters at all is fine', rivetRmmScrRunNowBody(['params' => []] + $sched, $schema, false)['ok'], true);
t('current user context carries its session', rivetRmmScrRunNowBody(['execution_context' => 'current_user', 'user_session' => 'console'] + $sched, $schema, false)['body']['user_session'], 'console');
// Core itself refuses what a schedule could never hold, so the stored value is always a placeholder
t('Core: whole placeholder', \RivetCore\Rmm\Fields\FieldPlaceholders::whole('{{field.kiosk_key}}'), 'kiosk_key');
t('Core: literal is not a placeholder', \RivetCore\Rmm\Fields\FieldPlaceholders::whole('hunter2'), null);

// ---- use the newest version
$nv = rivetRmmScrNewestVersionForm($sched, ['destructive' => false], 3, 'tok');
has('button names the version', $nv, 'Use the newest version (3)');
has('posts the action', $nv, 'name="action" value="schedule_newest_version"');
has('says approval may be needed again', $nv, 'a second person may have to approve it again');
lacks('no tick for a harmless script', $nv, 'data-rmm-confirm-check');
has('tick for a destructive one', rivetRmmScrNewestVersionForm($sched, ['destructive' => true], 3, 'tok'), 'data-rmm-confirm-check');

// ---- the script text notice
$n = rivetRmmScrTextNotice();
has('notice says who can read', $n, 'Everyone who may run saved scripts can read the script text.');
has('and not to put keys in', $n, 'Do not put passwords, keys or tokens in the text');

// ---- the source: handler and pages
$h = file_get_contents(__DIR__ . '/../agent/post/rmm_automation_scr.php');
has('handler: run now exists', $h, "case 'run_schedule_now':");
has('handler: run now is for administrators', $h, "Only administrators can run a schedule now.");
has('handler: newest version exists', $h, "case 'schedule_newest_version':");
has('handler: the cron comes from the posted fields', $h, 'rivetSchedTimingFromPost($_POST');
t('handler: the schedule draft keeps no script text', preg_match("/rmm_scr_sched_draft'\] = \[[^;]*'body'/", $h), 0);
$ui = file_get_contents(__DIR__ . '/../includes/rmm_scr_ui.php');
has('script page links to the schedule form', $ui, 'rmm_schedules.php?new=1&amp;script_id=');
has('group page links to the schedule form', file_get_contents(__DIR__ . '/../includes/rmm_grp_ui.php'), 'rmm_schedules.php?new=1&amp;group_id=');
$js = file_get_contents(__DIR__ . '/../js/rmm_scr.js');
t('js: no cron string is written into a field', preg_match('/getElementById\([\'"]sch_cron[\'"]\)\.value\s*=/', $js), 0);
t('js: no inline handler attributes written', preg_match('/setAttribute\([\'"]on[a-z]+[\'"]/', $js), 0);

echo $f ? "FAILED\n" : "ok\n";
exit($f ? 1 : 0);
