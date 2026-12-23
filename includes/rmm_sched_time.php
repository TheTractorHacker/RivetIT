<?php

/*
 * Script schedules: the visual "When" of the schedule form.
 *
 * RivetCore (rc.90) knows two timings only: an interval in seconds and a five-field cron expression in UTC. People think in "every day at 05:00" in the company
 * time zone, so this file turns a simple choice (every day / on chosen weekdays / monthly on a day, with a time of day) into the UTC cron expression Core
 * takes, and turns a cron expression of those shapes back into the simple choice. The page and the post handler call these; nothing here talks to the
 * database, so it is unit tested without one.
 *
 * Honest limit (a Core without time zones): the cron expression is fixed in UTC. The conversion uses the offset in force at the next run, so when daylight saving time starts or ends the
 * computers run one hour earlier or later by the wall clock until the time is set again (opening it shows the shifted time). A rule of "which UTC day is it"
 * is handled: a local 01:00 in New York is 06:00 UTC the same day, a local 21:00 is 02:00 UTC the NEXT day, and a weekday list moves with it.
 */

require_once __DIR__ . '/rivet_time.php';

use RivetCore\Rmm\Scripts\CronSchedule;

const RIVET_SCHED_DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
/** The order the weekday boxes are drawn in (Monday first); the values are cron weekdays, 0 = Sunday. */
const RIVET_SCHED_DAY_ORDER = [1, 2, 3, 4, 5, 6, 0];
/** A monthly schedule is offered for days 1 to 28 only: every month has them. */
const RIVET_SCHED_DOM_MAX = 28;

/**
 * What a newer RivetCore can do for a schedule (rivet-core #296: `on_start`, `timezone`, `trigger` in runs and history, and `start_notice` / `held_back` for starts held back). Both lists are the ONE place that
 * names Core's fields, so a change in Core's draft is a change here and nowhere else. The features are found by asking the installed code whether it has them
 * (a method of the class that does the work), never by a version text, so a Core that lacks them leaves every page exactly as it was.
 */
const RIVET_SCHED_CORE_FIELDS = ['on_start' => 'on_start', 'timezone' => 'timezone', 'trigger' => 'trigger', 'start_notice' => 'start_notice', 'held_back' => 'held_back'];

/** Where the short explanation of Windows Fast Startup is (docs/ENDPOINT_AGENT.md, section 27). */
const RIVET_SCHED_FASTSTART_DOC = 'https://github.com/TheTractorHacker/RivetIT/blob/beta/docs/ENDPOINT_AGENT.md#27-windows-fast-startup-and-schedules-that-run-when-a-computer-starts';

/** @return array{run_on_start:bool,time_zone:bool} what the installed Core's code can do; the database part is checked by the caller (rivetRmmScrScheduleCaps) */
function rivetSchedCoreCaps(): array
{
    return [
        'run_on_start' => class_exists(\RivetCore\Rmm\Scripts\DeviceStart::class) && method_exists(\RivetCore\Rmm\Settings\RmmSettings::class, 'startSchedules'),
        'time_zone' => method_exists(CronSchedule::class, 'nextIn') && method_exists(CronSchedule::class, 'zone'),
    ];
}

function rivetSchedZone(string $tz): \DateTimeZone
{
    try {
        return new \DateTimeZone($tz);
    } catch (\Throwable) {
        return new \DateTimeZone('UTC');
    }
}

/** "05:00" from a posted time ("5:00", "05:00:00" are accepted), or null. */
function rivetSchedClock(string $at): ?array
{
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/D', trim($at), $m) !== 1) {
        return null;
    }

    return [(int) $m[1], (int) $m[2]];
}

/** The local weekdays in a posted list, as sorted unique 0 (Sunday) to 6; anything else is dropped. @return list<int> */
function rivetSchedDays($days): array
{
    $out = [];
    foreach (is_array($days) ? $days : [] as $d) {
        if (is_string($d) && preg_match('/^[0-7]$/D', $d) === 1) {
            $out[((int) $d) % 7] = ((int) $d) % 7;
        } elseif (is_int($d) && $d >= 0 && $d <= 7) {
            $out[$d % 7] = $d % 7;
        }
    }
    sort($out);

    return array_values($out);
}

/**
 * The next local moment (on or after $now) that fits a spec, in the zone: used to read the UTC offset that will really apply to the next run.
 *
 * @param array{mode:string,at:string,days?:list<int>,dom?:int} $spec
 */
function rivetSchedNextLocal(array $spec, string $tz, ?\DateTimeImmutable $now = null): ?\DateTimeImmutable
{
    $clock = rivetSchedClock((string) ($spec['at'] ?? ''));
    if ($clock === null) {
        return null;
    }
    $zone = rivetSchedZone($tz);
    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $day = $now->setTimezone($zone)->setTime(0, 0);
    for ($i = 0; $i < 400; ++$i, $day = $day->modify('+1 day')) {
        $cand = $day->setTime($clock[0], $clock[1]);
        if ($cand <= $now) {
            continue;
        }
        $mode = (string) ($spec['mode'] ?? '');
        if ($mode === 'weekdays' && !in_array((int) $cand->format('w'), $spec['days'] ?? [], true)) {
            continue;
        }
        if ($mode === 'monthly' && (int) $cand->format('j') !== (int) ($spec['dom'] ?? 0)) {
            continue;
        }

        return $cand;
    }

    return null;
}

/** "1-5" for Monday to Friday, "0,6" for the weekend: consecutive runs of three or more days become a range. @param list<int> $days cron weekdays 0-6 */
function rivetSchedCronDays(array $days): string
{
    $days = array_values(array_unique($days));
    sort($days);
    if (count($days) === 7) {
        return '*';
    }
    // Monday to Saturday is written 1-6; a run that touches Sunday (0) stays a plain list, which every cron reader understands
    $parts = [];
    $i = 0;
    while ($i < count($days)) {
        $j = $i;
        while ($j + 1 < count($days) && $days[$j + 1] === $days[$j] + 1) {
            ++$j;
        }
        $parts[] = $j - $i >= 2 ? $days[$i] . '-' . $days[$j] : implode(',', array_slice($days, $i, $j - $i + 1));
        $i = $j + 1;
    }

    return implode(',', $parts);
}

/**
 * The UTC cron expression for a simple choice in the company time zone.
 *
 * @param array{mode:string,at:string,days?:list<int>,dom?:int} $spec mode is `daily`, `weekdays` (local days 0 Sunday to 6) or `monthly` (local day of month 1 to 28)
 * @return array{ok:true,cron:string,utc:string,shift:int,offset_min:int}|array{ok:false,error:string}
 */
function rivetSchedBuildCron(array $spec, string $tz, ?\DateTimeImmutable $now = null): array
{
    $mode = (string) ($spec['mode'] ?? '');
    if (!in_array($mode, ['daily', 'weekdays', 'monthly'], true)) {
        return ['ok' => false, 'error' => 'Choose when it should run.'];
    }
    $clock = rivetSchedClock((string) ($spec['at'] ?? ''));
    if ($clock === null) {
        return ['ok' => false, 'error' => 'Enter the time of day as hours and minutes, for example 05:00.'];
    }
    $days = rivetSchedDays($spec['days'] ?? []);
    if ($mode === 'weekdays' && $days === []) {
        return ['ok' => false, 'error' => 'Tick at least one day of the week.'];
    }
    $dom = (int) ($spec['dom'] ?? 0);
    if ($mode === 'monthly' && ($dom < 1 || $dom > RIVET_SCHED_DOM_MAX)) {
        return ['ok' => false, 'error' => 'A monthly schedule runs on day 1 to ' . RIVET_SCHED_DOM_MAX . ' of the month (every month has those days).'];
    }
    $spec = ['mode' => $mode, 'at' => sprintf('%02d:%02d', $clock[0], $clock[1]), 'days' => $days, 'dom' => $dom];
    // the offset that applies at the next run decides the UTC time
    $ref = rivetSchedNextLocal($spec, $tz, $now) ?? ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(rivetSchedZone($tz));
    $offset = intdiv($ref->getOffset(), 60);
    $total = $clock[0] * 60 + $clock[1] - $offset;
    $shift = (int) floor($total / 1440);   // -1: the UTC time falls on the day before the local day, 1: on the day after
    $utcMin = $total - $shift * 1440;
    $hh = intdiv($utcMin, 60);
    $mm = $utcMin % 60;
    if ($mode === 'monthly') {
        $utcDom = $dom + $shift;
        if ($utcDom < 1 || $utcDom > RIVET_SCHED_DOM_MAX) {
            return ['ok' => false, 'error' => 'At ' . $spec['at'] . ' local time the run falls on a different date in UTC (' . ($shift < 0 ? 'the day before' : 'the day after') . '), and day ' . $dom
                . ' cannot move to another date and still be the same every month. Choose a day from ' . ($shift < 0 ? '2' : '1') . ' to ' . ($shift < 0 ? (string) RIVET_SCHED_DOM_MAX : (string) (RIVET_SCHED_DOM_MAX - 1)) . ', or another time of day.'];
        }
        $cron = $mm . ' ' . $hh . ' ' . $utcDom . ' * *';
    } elseif ($mode === 'weekdays') {
        $cron = $mm . ' ' . $hh . ' * * ' . rivetSchedCronDays(array_map(static fn (int $d): int => (($d + $shift) % 7 + 7) % 7, $days));
    } else {
        $cron = $mm . ' ' . $hh . ' * * *';
    }

    return ['ok' => true, 'cron' => $cron, 'utc' => sprintf('%02d:%02d', $hh, $mm), 'shift' => $shift, 'offset_min' => $offset];
}

/**
 * The simple choice a cron expression stands for, or null when it is another shape (steps, ranges of hours, a month list, both day fields...) and has to stay
 * in the Advanced part of the form.
 *
 * @return array{mode:string,at:string,days:list<int>,dom:int,utc:string,shift:int}|null
 */
function rivetSchedParseCron(string $cron, string $tz, ?\DateTimeImmutable $now = null): ?array
{
    $p = preg_split('/\s+/', trim($cron)) ?: [];
    if (count($p) !== 5 || preg_match('/^\d{1,2}$/D', $p[0]) !== 1 || preg_match('/^\d{1,2}$/D', $p[1]) !== 1 || $p[3] !== '*') {
        return null;
    }
    [$mi, $h, $dom, , $dow] = $p;
    if ((int) $mi > 59 || (int) $h > 23) {
        return null;
    }
    $utcDays = [];
    if ($dom === '*' && $dow !== '*') {
        foreach (explode(',', $dow) as $item) {
            if (preg_match('/^([0-7])-([0-7])$/D', $item, $m) === 1 && (int) $m[1] <= (int) $m[2]) {
                for ($d = (int) $m[1]; $d <= (int) $m[2]; ++$d) {
                    $utcDays[$d % 7] = $d % 7;
                }
            } elseif (preg_match('/^[0-7]$/D', $item) === 1) {
                $utcDays[((int) $item) % 7] = ((int) $item) % 7;
            } else {
                return null;
            }
        }
        $mode = 'weekdays';
    } elseif ($dom === '*' && $dow === '*') {
        $mode = 'daily';
    } elseif (preg_match('/^\d{1,2}$/D', $dom) === 1 && $dow === '*' && (int) $dom >= 1 && (int) $dom <= 31) {
        $mode = 'monthly';
    } else {
        return null;
    }
    try {
        $next = CronSchedule::parse($cron)->next($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    } catch (\InvalidArgumentException) {
        return null;
    }
    if ($next === null) {
        return null;
    }
    $offset = intdiv(rivetSchedZone($tz)->getOffset($next), 60);
    $total = (int) $h * 60 + (int) $mi + $offset;
    $shift = (int) floor($total / 1440);
    $local = $total - $shift * 1440;
    $localDom = 0;
    if ($mode === 'monthly') {
        $localDom = (int) $dom + $shift;
        if ($localDom < 1 || $localDom > RIVET_SCHED_DOM_MAX) {
            return null;
        }
    }
    $days = [];
    foreach ($utcDays as $d) {
        $days[] = (($d + $shift) % 7 + 7) % 7;
    }
    sort($days);
    if ($mode === 'weekdays' && count($days) === 7) {
        $mode = 'daily';
        $days = [];
    }

    return ['mode' => $mode, 'at' => sprintf('%02d:%02d', intdiv($local, 60), $local % 60), 'days' => $days, 'dom' => $localDom, 'utc' => sprintf('%02d:%02d', (int) $h, (int) $mi), 'shift' => $shift];
}

/** @param list<int> $days local weekdays 0-6 */
function rivetSchedDaysWords(array $days): string
{
    $days = array_values(array_unique($days));
    sort($days);
    if ($days === [1, 2, 3, 4, 5]) {
        return 'Monday to Friday';
    }
    if ($days === [0, 6]) {
        return 'Saturday and Sunday';
    }
    $names = array_map(static fn (int $d): string => RIVET_SCHED_DAY_NAMES[$d % 7], array_values(array_filter(RIVET_SCHED_DAY_ORDER, static fn (int $d): bool => in_array($d, $days, true))));
    if (count($names) <= 1) {
        return $names[0] ?? '';
    }

    return implode(', ', array_slice($names, 0, -1)) . ' and ' . $names[count($names) - 1];
}

/** "every day at 05:00", "every Monday to Friday at 05:00", "on day 15 of every month at 05:00", "every 4 hours" for a spec (mode `interval` takes `seconds`). */
function rivetSchedWhenWords(array $spec): string
{
    $at = (string) ($spec['at'] ?? '');
    switch ($spec['mode'] ?? '') {
        case 'daily':
            return 'every day at ' . $at;
        case 'weekdays':
            return 'every ' . rivetSchedDaysWords((array) ($spec['days'] ?? [])) . ' at ' . $at;
        case 'monthly':
            return 'on day ' . (int) ($spec['dom'] ?? 0) . ' of every month at ' . $at;
        case 'interval':
            $s = (int) ($spec['seconds'] ?? 0);
            foreach ([[86400, 'day'], [3600, 'hour'], [60, 'minute']] as [$u, $w]) {
                if ($s % $u === 0 && $s >= $u) {
                    $n = intdiv($s, $u);

                    return 'every ' . ($n === 1 ? $w : $n . ' ' . $w . 's');
                }
            }

            return 'every ' . $s . ' seconds';
    }

    return '';
}

/** "the group Shop kiosks" and the like, for the sentence. */
function rivetSchedTargetPhrase(string $type, string $name): string
{
    if ($name === '' && $type !== 'all') {
        return 'the chosen computers';   // nothing chosen yet (for example there is no group)
    }

    return match ($type) {
        'group' => 'the group ' . $name,
        'tag' => 'the devices tagged ' . $name,
        'client' => 'the department ' . $name,
        'site' => 'the site ' . $name,
        'device' => 'the computer ' . $name,
        'policy' => 'the devices of the policy ' . $name,
        default => 'all devices',
    };
}

/** "up to 23 hours" / "up to 90 minutes" for the offline wait in seconds. */
function rivetSchedWaitWords(int $seconds): string
{
    if ($seconds >= 3600 && $seconds % 3600 === 0) {
        $h = intdiv($seconds, 3600);

        return $h . ' hour' . ($h === 1 ? '' : 's');
    }
    $m = max(1, (int) round($seconds / 60));

    return $m . ' minute' . ($m === 1 ? '' : 's');
}

/** The plain sentence under the form: what runs when, where, and what a computer that is off gets. */
function rivetSchedSentence(string $when, string $targetPhrase, ?int $waitSeconds, bool $onStart = false): string
{
    $s = 'Runs ' . $when . ($onStart ? ', and also when a computer starts,' : '') . ' on ' . $targetPhrase . '.';
    if ($waitSeconds !== null && $waitSeconds > 0) {
        $s .= ' Computers that are off get it when they start, up to ' . rivetSchedWaitWords($waitSeconds) . ' later.';
    }

    return $s;
}

/**
 * The next runs of a cron expression, shown in the company zone. `$cronZone` names the zone the expression is read on (null or UTC: UTC).
 *
 * @return list<\DateTimeImmutable>
 */
function rivetSchedNextRuns(string $cron, string $tz, int $n = 3, ?\DateTimeImmutable $now = null, ?string $cronZone = null): array
{
    $out = [];
    try {
        $c = CronSchedule::parse($cron);
    } catch (\InvalidArgumentException) {
        return [];
    }
    $at = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $zone = rivetSchedZone($tz);
    $cz = $cronZone !== null && $cronZone !== 'UTC' && method_exists($c, 'nextIn') ? CronSchedule::zone($cronZone) : null;   // a cron read on a zone's wall clock (Core with time zones)
    for ($i = 0; $i < $n; ++$i) {
        $next = $cz !== null ? $c->nextIn($at, $cz) : $c->next($at);
        if ($next === null) {
            break;
        }
        $out[] = $next->setTimezone($zone);
        $at = $next;
    }

    return $out;
}

/**
 * The timing part of a schedule post, built on the server from the posted fields. A cron expression is made here for the simple choices; a cron string typed
 * in the form is used only for `when=cron` (Advanced). Old posts without `when` keep their `kind` (interval or cron).
 *
 * With `$opts['zone']` (a Core that reads a cron on a time zone) the simple choices are saved as the LOCAL cron expression together with the company zone
 * (`timing['timezone']`), so Core follows daylight saving itself; Advanced reads the cron on the zone chosen in `cron_zone` (`company`, `UTC`, or `keep`, which is
 * `$opts['keep_zone']`). Without it the timing is exactly what it was: a UTC cron.
 *
 * @param array<string,mixed> $post
 * `$opts['local']` (default: the value of `zone`) says whether the simple choices are saved on the local clock; an old UTC schedule that is not moved to local
 * time keeps `local` false and is saved as a UTC cron, with `timezone` UTC.
 *
 * @param array{zone?:bool,local?:bool,keep_zone?:?string} $opts
 * @return array{ok:true,when:string,timing:array<string,mixed>,words:string,utc:?string}|array{ok:false,error:string}
 */
function rivetSchedTimingFromPost(array $post, string $tz, ?\DateTimeImmutable $now = null, array $opts = []): array
{
    $zoneMode = !empty($opts['zone']);
    $local = $zoneMode && ($opts['local'] ?? true);
    $str = static fn (string $k, int $max = 100): string => is_string($post[$k] ?? null) ? mb_substr(trim((string) $post[$k]), 0, $max) : '';
    $when = $str('when', 12);
    if ($when === '') {
        $when = $str('kind', 10) === 'cron' ? 'cron' : 'interval';
    }
    if ($when === 'interval') {
        $unit = ['minute' => 60, 'hour' => 3600, 'day' => 86400][$str('interval_unit', 8)] ?? 60;
        $n = preg_match('/^\d{1,6}$/D', $str('interval_value', 8)) === 1 ? (int) $str('interval_value', 8) : 0;
        if ($n < 1) {
            return ['ok' => false, 'error' => 'Enter how many minutes or hours between runs.'];
        }
        $timing = ['kind' => 'interval', 'interval_s' => $n * $unit];
        $startIn = $str('start_in_min', 8);
        if ($startIn !== '' && preg_match('/^\d{1,6}$/D', $startIn) === 1) {
            $timing['start_in_s'] = (int) $startIn * 60;
        }

        return ['ok' => true, 'when' => 'interval', 'timing' => $timing, 'words' => rivetSchedWhenWords(['mode' => 'interval', 'seconds' => $n * $unit]), 'utc' => null];
    }
    if ($when === 'cron') {
        $cron = $str('cron', 100);
        if ($cron === '') {
            return ['ok' => false, 'error' => 'Enter a cron expression, or choose one of the simple options.'];
        }

        $cz = 'UTC';
        if ($zoneMode) {
            $pick = $str('cron_zone', 8);
            $cz = $pick === 'company' ? $tz : ($pick === 'keep' && is_string($opts['keep_zone'] ?? null) && $opts['keep_zone'] !== '' ? (string) $opts['keep_zone'] : 'UTC');
        }

        return ['ok' => true, 'when' => 'cron', 'timing' => ['kind' => 'cron', 'cron' => $cron] + ($zoneMode ? [RIVET_SCHED_CORE_FIELDS['timezone'] => $cz] : []), 'words' => 'on the cron timetable ' . $cron . ' (' . $cz . ')', 'utc' => null];
    }
    // a zone-aware Core is given the local expression (no shift: "0 5 * * *" is 05:00 on the company clock) and the zone's name
    $built = rivetSchedBuildCron(['mode' => $when, 'at' => $str('at', 8), 'days' => $post['days'] ?? [], 'dom' => (int) $str('dom', 3)], $local ? 'UTC' : $tz, $now);
    if (!$built['ok']) {
        return $built;
    }
    $spec = ['mode' => $when, 'at' => sprintf('%02d:%02d', ...(rivetSchedClock($str('at', 8)) ?? [0, 0])), 'days' => rivetSchedDays($post['days'] ?? []), 'dom' => (int) $str('dom', 3)];

    return ['ok' => true, 'when' => $when, 'timing' => ['kind' => 'cron', 'cron' => $built['cron']] + ($zoneMode ? [RIVET_SCHED_CORE_FIELDS['timezone'] => $local ? $tz : 'UTC'] : []), 'words' => rivetSchedWhenWords($spec), 'utc' => $local ? null : $built['utc']];
}
