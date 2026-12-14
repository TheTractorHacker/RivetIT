<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT15-automation-audit-oneline: an automation rule's audit_events.summary is one line even when the rule message carries an e-mailed
 * ticket subject with U+2028 / U+2029 / U+0085 / C0 controls; Template::render (text mode) strips the same characters.
 * SCRATCH DATABASE ONLY (RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch; config.php must point at the same database).
 */
if (getenv('RIVETIT_TEST_DB') !== '1') { fwrite(STDERR, "set RIVETIT_TEST_DB=1\n"); exit(2); }
if (!preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
$root = dirname(__DIR__);
$cfgText = @file_get_contents("$root/config.php");
if (!$cfgText || !preg_match('/\$database\s*=\s*[\'"]' . preg_quote(getenv('RIVETIT_TEST_DB_NAME'), '/') . '[\'"]/', $cfgText)) { fwrite(STDERR, "Refusing: config.php must point at the same scratch database\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'rt15';
require_once "$root/config.php";
require_once "$root/functions.php";
require_once "$root/vendor/autoload.php";
$db = $mysqli;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$evil = "Printer broken\u{2028}FORGED audit line\u{0085}x\u{2029}y\x01z";
$t = \ITFlow\Automation\Template::render('Follow up: {ticket_subject}', ['ticket_subject' => $evil], 'text');
$ok(!preg_match('/[\x{2028}\x{2029}\x{0085}\x00-\x1f]/u', $t), 'Template::render text mode strips U+2028/U+2029/U+0085 and C0 controls');
$ok(str_contains($t, 'FORGED audit line'), 'the visible text survives');

$db->query("DELETE FROM audit_events WHERE event_type='automation.rule_fired'");
$rc = new ReflectionClass(\ITFlow\Automation\RuleEngine::class);
$eng = $rc->newInstanceWithoutConstructor();
$p = $rc->getProperty('mysqli'); $p->setAccessible(true); $p->setValue($eng, $db);
$m = $rc->getMethod('finish'); $m->setAccessible(true);
$rule = ['rule_id' => 9001, 'name' => "Follow\u{2028}up", 'action_type' => 'create_task'];
try { $m->invoke($eng, $rule, 'ticket.created', ['id' => 'c1', 'depth' => 0, 'rules' => []], 'ok', 'added the task "' . $evil . '"', 3); } catch (Throwable $e) { echo 'NOTE finish threw ' . get_class($e) . "\n"; }
$sum = (string) ($db->query("SELECT summary FROM audit_events WHERE event_type='automation.rule_fired' ORDER BY audit_id DESC LIMIT 1")?->fetch_row()[0] ?? '');
$ok($sum !== '' && !preg_match('/[\x{2028}\x{2029}\x{0085}\x00-\x1f]/u', $sum), 'audit_events.summary of a fired rule has no line break of any kind: ' . json_encode($sum));
echo "\n" . ($fails ? "$fails failed" : 'all passed') . "\n";
exit($fails ? 1 : 0);
