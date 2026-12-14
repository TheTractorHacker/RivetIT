<?php

declare(strict_types=1);

/*
 * IT-DS-40: text helpers for agent/calendar_feed.php (RFC 5545).
 *  - icalEscape(): normalises CR / CRLF to a line break first, so a bare CR in a ticket subject, address or appointment note can no
 *    longer start a new content line, drops other control characters, then escapes \ , ; and line breaks.
 *  - icalFold(): folds at 75 octets on character boundaries (never inside a multi-byte UTF-8 character).
 */

if (!function_exists('icalEscape')) {

    function icalEscape(string $str): string
    {
        $str = str_replace(["\r\n", "\r"], "\n", $str);
        $str = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $str);
        $str = str_replace('\\', '\\\\', $str);
        $str = str_replace(',', '\,', $str);
        $str = str_replace(';', '\;', $str);
        $str = str_replace("\n", '\n', $str);
        return $str;
    }

    function icalFold(string $line): string
    {
        $out = '';
        $limit = 75;
        while (strlen($line) > $limit) {
            $cut = mb_strcut($line, 0, $limit, 'UTF-8');
            if ($cut === '') {            // a single character wider than the limit cannot happen with UTF-8 (max 4 octets)
                $cut = substr($line, 0, $limit);
            }
            $out .= $cut . "\r\n ";
            $line = substr($line, strlen($cut));
            $limit = 74;                  // continuation lines start with one space
        }
        return $out . $line . "\r\n";
    }
}
