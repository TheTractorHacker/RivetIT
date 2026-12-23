<?php
// Script schedules: the visual "When" is turned into a UTC cron expression (and back) correctly, including a UTC day that differs from the local day.
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/rmm_sched_time.php';

$f = 0;
function t(string $n, $got, $want): void { global $f; $ok = $got === $want; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok ? '' : ' got ' . json_encode($got) . ' want ' . json_encode($want)) . "\n"; if (!$ok) { $f++; } }
$utc = new DateTimeZone('UTC');
$winter = new DateTimeImmutable('2027-01-10 12:00:00', $utc);   // Chicago is UTC-6
$summer = new DateTimeImmutable('2027-07-10 12:00:00', $utc);   // Chicago is UTC-5
$ch = 'America/Chicago';

// daily, the owner's case: 05:00 local
t('daily 05:00 winter', rivetSchedBuildCron(['mode' => 'daily', 'at' => '05:00'], $ch, $winter)['cron'] ?? '', '0 11 * * *');
t('daily 05:00 summer', rivetSchedBuildCron(['mode' => 'daily', 'at' => '05:00'], $ch, $summer)['cron'] ?? '', '0 10 * * *');
t('daily 05:30 in Kolkata', rivetSchedBuildCron(['mode' => 'daily', 'at' => '05:30'], 'Asia/Kolkata', $winter)['cron'] ?? '', '0 0 * * *');
t('daily 5:00 accepted', rivetSchedBuildCron(['mode' => 'daily', 'at' => '5:00'], $ch, $winter)['cron'] ?? '', '0 11 * * *');
t('bad time refused', rivetSchedBuildCron(['mode' => 'daily', 'at' => '25:00'], $ch, $winter)['ok'], false);
t('no mode refused', rivetSchedBuildCron(['mode' => 'x', 'at' => '05:00'], $ch, $winter)['ok'], false);

// weekdays where the UTC day is the NEXT day: Chicago 21:00 winter = 03:00 UTC next day
$r = rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '21:00', 'days' => [1, 3, 5]], $ch, $winter);
t('Mon Wed Fri 21:00 local = Tue Thu Sat 03:00 UTC', $r['cron'] ?? '', '0 3 * * 2,4,6');
t('shift +1', $r['shift'] ?? null, 1);
// Sunday evening becomes Monday UTC; Saturday evening becomes Sunday (0)
t('Sat+Sun 21:00 local wraps the week', rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '21:00', 'days' => [6, 0]], $ch, $winter)['cron'] ?? '', '0 3 * * 0,1');
// the UTC day is the PREVIOUS day: Auckland (UTC+13 in January) 05:00 Monday = 16:00 UTC Sunday
$r = rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '05:00', 'days' => [1, 2, 3, 4, 5]], 'Pacific/Auckland', $winter);
t('Mon-Fri 05:00 Auckland = Sun-Thu 16:00 UTC', $r['cron'] ?? '', '0 16 * * 0-4');
t('shift -1', $r['shift'] ?? null, -1);
t('Mon-Fri same day written as a range', rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '12:00', 'days' => [1, 2, 3, 4, 5]], $ch, $winter)['cron'] ?? '', '0 18 * * 1-5');
t('all seven days is every day', rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '12:00', 'days' => [0, 1, 2, 3, 4, 5, 6]], $ch, $winter)['cron'] ?? '', '0 18 * * *');
t('no day refused', rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '12:00', 'days' => []], $ch, $winter)['ok'], false);
t('junk days dropped', rivetSchedBuildCron(['mode' => 'weekdays', 'at' => '12:00', 'days' => ['9', 'x', '2']], $ch, $winter)['cron'] ?? '', '0 18 * * 2');

// monthly
t('monthly 15th 05:00', rivetSchedBuildCron(['mode' => 'monthly', 'at' => '05:00', 'dom' => 15], $ch, $winter)['cron'] ?? '', '0 11 15 * *');
t('monthly evening moves to the next UTC day', rivetSchedBuildCron(['mode' => 'monthly', 'at' => '21:00', 'dom' => 15], $ch, $winter)['cron'] ?? '', '0 3 16 * *');
t('monthly on the 1st with a UTC day before is refused', rivetSchedBuildCron(['mode' => 'monthly', 'at' => '05:00', 'dom' => 1], 'Pacific/Auckland', $winter)['ok'], false);
t('monthly on the 28th with a UTC day after is refused', rivetSchedBuildCron(['mode' => 'monthly', 'at' => '21:00', 'dom' => 28], $ch, $winter)['ok'], false);
t('monthly day 31 refused', rivetSchedBuildCron(['mode' => 'monthly', 'at' => '05:00', 'dom' => 31], $ch, $winter)['ok'], false);

// back again: what the form shows when it opens a saved schedule
foreach ([[['mode' => 'daily', 'at' => '05:00'], $winter], [['mode' => 'daily', 'at' => '05:00'], $summer], [['mode' => 'weekdays', 'at' => '21:00', 'days' => [1, 3, 5]], $winter],
    [['mode' => 'weekdays', 'at' => '23:45', 'days' => [6, 0]], $summer], [['mode' => 'monthly', 'at' => '21:00', 'dom' => 15], $winter]] as $i => [$spec, $now]) {
    $c = rivetSchedBuildCron($spec, $ch, $now)['cron'];
    $back = rivetSchedParseCron($c, $ch, $now);
    t("round trip $i ($c)", [$back['mode'] ?? '', $back['at'] ?? '', $back['days'] ?? [], $back['dom'] ?? 0], [$spec['mode'], $spec['at'], rivetSchedDays($spec['days'] ?? []), $spec['dom'] ?? 0]);
}
$b = rivetSchedParseCron('0 3 * * 2,4,6', $ch, $winter);
t('UTC Tue Thu Sat 03:00 shows as local Mon Wed Fri 21:00', [$b['days'], $b['at']], [[1, 3, 5], '21:00']);
t('UTC time kept for the list', $b['utc'], '03:00');
t('every UTC day is daily', rivetSchedParseCron('0 3 * * 0-6', $ch, $winter)['mode'] ?? '', 'daily');
foreach (['*/15 * * * *', '0 */2 * * *', '0 6 * * MON', '0 6 1 1 *', '0 6 15 * 1', '0 6,18 * * *', '30 2 31 * *', 'nonsense', '0 6 * * 1-5/2'] as $odd) {
    t("not a simple shape: $odd", rivetSchedParseCron($odd, $ch, $winter), null);
}
t('monthly on a day that has no local day 1..28 stays advanced', rivetSchedParseCron('0 3 1 * *', $ch, $winter), null);

// daylight saving: the same UTC cron shows an hour later by the wall clock after the clocks change (documented limit)
$mar = new DateTimeImmutable('2027-03-20 12:00:00', $utc);
t('a cron saved in winter shows 06:00 local once summer time is the next run', rivetSchedParseCron('0 11 * * *', $ch, $mar)['at'] ?? '', '06:00');

// words and sentence
t('words daily', rivetSchedWhenWords(['mode' => 'daily', 'at' => '05:00']), 'every day at 05:00');
t('words Mon-Fri', rivetSchedWhenWords(['mode' => 'weekdays', 'at' => '05:00', 'days' => [1, 2, 3, 4, 5]]), 'every Monday to Friday at 05:00');
t('words some days', rivetSchedWhenWords(['mode' => 'weekdays', 'at' => '05:00', 'days' => [0, 3, 1]]), 'every Monday, Wednesday and Sunday at 05:00');
t('words monthly', rivetSchedWhenWords(['mode' => 'monthly', 'at' => '05:00', 'dom' => 3]), 'on day 3 of every month at 05:00');
t('words interval hours', rivetSchedWhenWords(['mode' => 'interval', 'seconds' => 14400]), 'every 4 hours');
t('words interval minute', rivetSchedWhenWords(['mode' => 'interval', 'seconds' => 60]), 'every minute');
t('the owner\'s sentence', rivetSchedSentence('every day at 05:00', rivetSchedTargetPhrase('group', 'Shop kiosks'), 82800), 'Runs every day at 05:00 on the group Shop kiosks. Computers that are off get it when they start, up to 23 hours later.');
t('no wait, no second sentence', rivetSchedSentence('every day at 05:00', 'all devices', null), 'Runs every day at 05:00 on all devices.');

// next runs in local time
$runs = rivetSchedNextRuns('0 11 * * *', $ch, 3, $winter);
t('three next runs in local time', array_map(static fn ($d) => $d->format('Y-m-d H:i'), $runs), ['2027-01-11 05:00', '2027-01-12 05:00', '2027-01-13 05:00']);

// what the handler builds from a post: the cron comes from the fields, never from a typed string
$p = rivetSchedTimingFromPost(['when' => 'daily', 'at' => '05:00', 'cron' => '* * * * *', 'days' => ['1']], $ch, $winter);
t('posted daily ignores a cron string', [$p['ok'], $p['timing']], [true, ['kind' => 'cron', 'cron' => '0 11 * * *']]);
$p = rivetSchedTimingFromPost(['when' => 'weekdays', 'at' => '05:00', 'days' => ['1', '2', '3', '4', '5'], 'cron' => '* * * * *'], $ch, $winter);
t('posted weekdays', $p['timing']['cron'] ?? '', '0 11 * * 1-5');
$p = rivetSchedTimingFromPost(['when' => 'interval', 'interval_value' => '4', 'interval_unit' => 'hour', 'cron' => '* * * * *', 'start_in_min' => '5'], $ch, $winter);
t('posted interval', $p['timing'], ['kind' => 'interval', 'interval_s' => 14400, 'start_in_s' => 300]);
t('posted interval zero refused', rivetSchedTimingFromPost(['when' => 'interval', 'interval_value' => '0', 'interval_unit' => 'hour'], $ch, $winter)['ok'], false);
$p = rivetSchedTimingFromPost(['when' => 'cron', 'cron' => '30 2 * * *'], $ch, $winter);
t('posted advanced cron', $p['timing'], ['kind' => 'cron', 'cron' => '30 2 * * *']);
t('empty advanced cron refused', rivetSchedTimingFromPost(['when' => 'cron', 'cron' => ' '], $ch, $winter)['ok'], false);
t('an old post with kind=cron still works', rivetSchedTimingFromPost(['kind' => 'cron', 'cron' => '5 4 * * *'], $ch, $winter)['timing'], ['kind' => 'cron', 'cron' => '5 4 * * *']);
t('an array in place of text is ignored', rivetSchedTimingFromPost(['when' => 'daily', 'at' => ['x']], $ch, $winter)['ok'], false);

// Core accepts every expression the builder makes
foreach (['0 11 * * *', '0 3 * * 2,4,6', '0 16 * * 0-4', '0 3 16 * *'] as $c) {
    try { RivetCore\Rmm\Scripts\CronSchedule::parse($c); t("Core parses $c", true, true); } catch (Throwable $e) { t("Core parses $c", $e->getMessage(), true); }
}
echo $f ? "FAILED\n" : "ok\n";
exit($f ? 1 : 0);
