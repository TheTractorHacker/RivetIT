<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT14 lane A (Info): AuditService::record() writes a one-line summary: CR, LF, other control characters and the Unicode line separators become spaces. Scratch DB. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb(); $GLOBALS['mysqli'] = $m; $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
$cols = array_column(mysqli_fetch_all(mysqli_query($m, 'SHOW COLUMNS FROM audit_events'), MYSQLI_ASSOC), 'Field');
$sumCol = in_array('audit_summary', $cols, true) ? 'audit_summary' : (in_array('summary', $cols, true) ? 'summary' : '');
if ($sumCol === '') { fwrite(STDERR, "SKIP: audit_events has no summary column here (" . implode(',', $cols) . ")\n"); exit(77); }
\ITFlow\Audit\AuditService::record('auth.r14_oneline', null, 'user', 1, 'test', "good\r\nFORGED line\x00\x1b[31m end\u{2028}more\u{0085}x");
$row = mysqli_fetch_row(mysqli_query($m, "SELECT $sumCol FROM audit_events WHERE event_type = 'auth.r14_oneline' ORDER BY audit_id DESC LIMIT 1"));
$sum = (string) ($row[0] ?? '');
itrtOk($sum !== '' && !preg_match('/[\x00-\x08\x0a-\x1f\x7f]|\x{2028}|\x{2029}|\x{0085}/u', $sum) && str_contains($sum, 'good') && str_contains($sum, 'FORGED line'), 'A1: no control character or line separator survives in the stored summary (' . json_encode($sum) . ')');
mysqli_query($m, "DELETE FROM audit_events WHERE $sumCol LIKE 'good%FORGED%'");
itrtDone();
