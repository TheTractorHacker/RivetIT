<?php
declare(strict_types=1);
/*
 * IT-DS-twin-R16: POST /api/v1/tickets/{id}/reply and /time run time_worked through timeWorkedNormalize() (the web rule, IT-DS-41).
 *   php tests/ds2_r16_api_time_worked.php
 */
$root = dirname(__DIR__);
require $root . '/includes/time_worked.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$src = (string) file_get_contents($root . '/api/v1/tickets.php');
foreach (['-800:00:00', '838:59:59', '24:00:00', '1:2:3:4', '-1:00', 'abc', '99:99'] as $bad) {
    $ok(timeWorkedNormalize($bad) === null, "rule rejects '$bad'");
}
$ok(timeWorkedNormalize('01:30') === '01:30:00' && timeWorkedNormalize('0:05:09') === '00:05:09' && timeWorkedNormalize('23:59:59') === '23:59:59', 'rule normalises valid values');
$ok(substr_count($src, 'timeWorkedNormalize(') === 2, 'both API routes (reply and time) call timeWorkedNormalize()');
$ok(!preg_match('/trim\(\$body\[.time_worked.\]/', $src), 'no route trims the raw time_worked into SQL any more');
// order: validation precedes the INSERT in each route
$reply = substr($src, (int) strpos($src, "\$method === 'POST' && \$id !== null && \$sub === 'reply'"), 9000);
$ok(strpos($reply, 'timeWorkedNormalize(') !== false && strpos($reply, 'timeWorkedNormalize(') < strpos($reply, 'INSERT INTO ticket_replies'), 'reply: validated before any write');
$time = substr($src, (int) strpos($src, "\$sub === 'time'"), 1800);
$ok(strpos($time, 'timeWorkedNormalize(') !== false && strpos($time, 'timeWorkedNormalize(') < strpos($time, 'INSERT INTO ticket_replies'), 'time: validated before the INSERT');
exit($fails === 0 ? 0 : 1);
