<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane D: logAction (1) treats the Unicode line breaks U+2028 / U+2029 / U+0085 like CR / LF (one line per row) and exposes logOneLine() so the log-room de-duplication can
 * compare against what is stored; (2) an agent whose own name has an apostrophe no longer switches the "undo the escape" rule off for the other escaped values of the same line. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$root = dirname(__DIR__);
foreach (['rivetLogClockSql', 'logOneLine', 'logDescriptionStored', 'logAction', 'logPlain'] as $fn) { rtB_load_functions($root . '/functions.php', [$fn]); }
$mysqli = $db; $session_name = 'Tech'; $session_ip = '127.0.0.1'; $session_user_agent = 'x'; $session_user_id = 0;
$last = fn() => (string) $db->query("SELECT log_description FROM logs ORDER BY log_id DESC LIMIT 1")->fetch_row()[0];
$db->query("DELETE FROM logs");
logAction('T', 'A', "line1\u{2028}line2\u{2029}line3\u{0085}line4 \u{00e9}\ttab");
$d = $last();
dsF_ok($d === "line1 line2 line3 line4 \u{00e9}\ttab", '1a: U+2028 / U+2029 / U+0085 become spaces, accents and tab stay (' . json_encode($d) . ')');
dsF_ok(logOneLine("a\r\nb\u{2028}c") === 'a  b c' && logOneLine("x\xff y") === logOneLine(mb_scrub("x\xff y", 'UTF-8')), '1b: logOneLine() is the same normalisation and survives invalid UTF-8');
// 2: the session name with an apostrophe + another escaped value
$mysqli->query("SET NAMES utf8mb4");
$session_name = "Tech O\\'All";
logAction('T', 'A', "$session_name edited ticket - Bob\\'s printer");
dsF_ok($last() === "Tech O'All edited ticket - Bob's printer", '2a: agent name AND the other escaped value both come out as typed (' . $last() . ')');
logAction('T', 'A', "$session_name edited ticket - Bob's raw printer");
dsF_ok($last() === "Tech O'All edited ticket - Bob's raw printer", '2b: a raw bare quote is stored as typed');
logAction('T', 'A', "$session_name edited O\\'Neil - Bob's raw printer");
dsF_ok(str_contains($last(), "O\\'Neil") , '2c: mixed raw + escaped text is still stored as it arrived (the documented limitation) (' . $last() . ')');
dsF_done();
