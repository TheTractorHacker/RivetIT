<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT12 lane D: logAction stores ONE line: CR / LF / NUL / ESC typed by anybody (an unauthenticated sign-in e-mail with a quoted pair, a ticket subject) become spaces in the
 * type, action and description (and in the audit summary, which gets the same string); tab and ordinary text are untouched. Real logAction on the scratch DB. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$root = dirname(__DIR__);
$val = fn(string $sql) => $db->query($sql)->fetch_row()[0] ?? null;
foreach (['rivetLogClockSql', 'logOneLine', 'logDescriptionStored', 'logAction', 'logPlain'] as $fn) { rtB_load_functions($root . '/functions.php', [$fn]); }
if (!function_exists('mb_scrub')) { function mb_scrub($s, $e = null) { return $s; } }
$mysqli = $db; $session_name = 'Tech'; $session_ip = '127.0.0.1'; $session_user_agent = 'x'; $session_user_id = 0;
$db->query("DELETE FROM logs");
logAction("Login\r\nForged", "Fail\x00ure", "Failed sign-in for a@x.test\r\n2026-01-01 00:00:00 Login Success admin\x1b[2J\tkept");
$row = $db->query("SELECT log_type, log_action, log_description FROM logs ORDER BY log_id DESC LIMIT 1")->fetch_assoc();
dsF_ok(!preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $row['log_type'] . $row['log_action'] . str_replace("\t", '', $row['log_description'])), '1a: no CR / LF / NUL / ESC in a stored log row (' . json_encode($row) . ')');
dsF_ok(str_contains($row['log_description'], "\tkept") && str_starts_with($row['log_description'], 'Failed sign-in for a@x.test  2026-01-01'), '1b: the text and a tab survive, the line break became spaces');
dsF_done();
