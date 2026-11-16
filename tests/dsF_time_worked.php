<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-41: ticket reply time cannot be negative or oversized. No DB.  php tests/dsF_time_worked.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/time_worked.php';
dsF_ok(timeWorkedFromParts('-100', '0', '0') === null, 'hours=-100 is refused (was stored as -100:00:00)');
dsF_ok(timeWorkedFromParts('1', '-5', '0') === null && timeWorkedFromParts('1', '0', '-1') === null, 'negative minutes / seconds refused');
dsF_ok(timeWorkedFromParts('0', '99', '0') === null && timeWorkedFromParts('24', '0', '0') === null, 'minutes > 59 and hours > 23 refused');
dsF_ok(timeWorkedFromParts('abc', '0', '0') === null && timeWorkedFromParts([], '0', '0') === null, 'non-numeric refused');
dsF_ok(timeWorkedFromParts('1', '30', '5') === '01:30:05' && timeWorkedFromParts('', '', '') === '00:00:00' && timeWorkedFromParts(2, 0, 0) === '02:00:00', 'valid and empty values still work');
dsF_ok(timeWorkedNormalize('-838:59:59') === null && timeWorkedNormalize('838:59:59') === null && timeWorkedNormalize('-00:30:00') === null, 'edit/bulk: TIME extremes and negatives refused');
dsF_ok(timeWorkedNormalize('01:30:00') === '01:30:00' && timeWorkedNormalize('1:5') === '01:05:00' && timeWorkedNormalize('') === '00:00:00' && timeWorkedNormalize('23:59:59') === '23:59:59', 'edit/bulk: valid values normalised');
dsF_ok(timeWorkedNormalize("01:00:00'; DROP TABLE x;--") === null, 'garbage refused');
$t = (string) file_get_contents($root . '/agent/post/ticket.php');
dsF_ok(substr_count($t, 'timeWorkedNormalize(') === 3 && substr_count($t, 'timeWorkedFromParts(') === 1 && !preg_match('/ticket_reply_time_worked = sanitizeInput/', $t), 'all four handlers validate (add, edit, two bulk)');
dsF_done();
