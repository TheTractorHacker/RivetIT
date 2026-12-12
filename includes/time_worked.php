<?php
declare(strict_types=1);

/*
 * IT-DS-41: ticket reply time is a MySQL TIME that reports sum. sprintf('%02d', -100) gave '-100:00:00' and the raw "time" field of
 * the edit / bulk handlers accepted anything TIME can hold (-838:59:59 .. 838:59:59), which hides or inflates project and
 * technician hours. Accepted range: 00:00:00 .. 23:59:59 for one entry.
 */

if (!function_exists('timeWorkedFromParts')) {
    /** HH:MM:SS from three posted numbers, or null when any is out of range (hours 0-23, minutes and seconds 0-59). */
    function timeWorkedFromParts(mixed $hours, mixed $minutes, mixed $seconds): ?string
    {
        foreach ([$hours, $minutes, $seconds] as $p) {
            if (!is_int($p) && !(is_string($p) && preg_match('/^\s*-?\d+\s*$/', $p))) {
                if ($p === null || $p === '') {
                    continue;   // an empty field counts as 0, like intval('')
                }
                return null;
            }
        }
        $h = (int) $hours;
        $m = (int) $minutes;
        $s = (int) $seconds;
        if ($h < 0 || $h > 23 || $m < 0 || $m > 59 || $s < 0 || $s > 59) {
            return null;
        }

        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }

    /** A posted "HH:MM[:SS]" value normalised to HH:MM:SS, or null when it is not a time in 00:00:00 .. 23:59:59. Empty means no time. */
    function timeWorkedNormalize(mixed $value): ?string
    {
        $v = trim((string) $value);
        if ($v === '') {
            return '00:00:00';
        }
        if (!preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $v, $m)) {
            return null;
        }

        return timeWorkedFromParts((int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
    }
}
