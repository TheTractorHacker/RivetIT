<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane D: the MCP token endpoint's DB guess ceiling is kept PER (address bucket, client_id): a disabled / misconfigured client behind a shared egress address no longer
 * refuses every other client's valid token request from that address (it used to lock the whole bucket, also with Redis up); a flood of made-up client ids still hits a higher
 * bucket-wide ceiling; and when the install-wide row cap is full the OLDEST rows are removed instead of the write being skipped (about 160 buckets switched the brake off).
 * OAuthHttp methods, scratch DB, Redis unreachable. */
require_once __DIR__ . '/dsF_lib.php';
require_once __DIR__ . '/rtB_lib.php';
$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';
$db = dsF_db();
mysqli_report(MYSQLI_REPORT_OFF);
rtB_load_functions($root . '/functions.php', ['rivetLogClockSql']);
require_once $root . '/includes/redis_guards.php';
use ITFlow\Mcp\OAuth\OAuthHttp;
$db->query("DELETE FROM logs");
$db->query("INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$db->query("UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$from = function (string $ip) { $_SERVER['REMOTE_ADDR'] = $ip; unset($GLOBALS['session_ip']); };
$rows = fn() => (int) $db->query("SELECT COUNT(*) FROM logs WHERE log_type = 'MCP OAuth' AND log_action = 'Failed'")->fetch_row()[0];
$from('203.0.113.9');
for ($i = 0; $i < 20; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'disabled-client'); }
dsF_ok(OAuthHttp::guessCeilingSpent($db, 'disabled-client'), '1a: 20 failures of ONE client_id refuse that client from this address');
dsF_ok(!OAuthHttp::guessCeilingSpent($db, 'claude-client') && !OAuthHttp::guessCeilingSpent($db), '1b: ... but NOT another client_id on the same address, and not the bucket-wide check made before the body is read');
$from('198.51.100.1');
dsF_ok(!OAuthHttp::guessCeilingSpent($db, 'disabled-client'), '1c: another address is unaffected');
$from('203.0.113.9');
for ($i = 0; $i < 45; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'made-up-' . $i); }
dsF_ok(OAuthHttp::guessCeilingSpent($db), '2: a flood of made-up client ids (60 failures of any ids) refuses the whole bucket before any lookup');
// install-wide cap: oldest rows are removed, a fresh bucket is still counted
$db->query("DELETE FROM logs");
for ($i = 0; $i < OAuthHttp::GUESS_ALL_ROWS; $i++) { $db->query("INSERT INTO logs SET log_type = 'MCP OAuth', log_action = 'Failed', log_description = 'Token request refused (invalid_client)', log_ip = '192.0.2." . ($i % 250) . "'"); }
$before = $rows();
$from('203.0.113.77');
for ($i = 0; $i < 20; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'x-client'); }
dsF_ok($before === OAuthHttp::GUESS_ALL_ROWS && $rows() <= OAuthHttp::GUESS_ALL_ROWS + 20 && OAuthHttp::guessCeilingSpent($db, 'x-client'), '3: with the install-wide cap full a FRESH address is still counted (the oldest rows were removed): ' . $rows() . ' rows');
$t = (string) file_get_contents($root . '/oauth/token.php');
dsF_ok(str_contains($t, 'guessCeilingSpent($mysqli, $clientId)') && str_contains($t, 'recordGuessFailure($mysqli, (string) $body[\'error\'], (string) $clientId)'), '4: oauth/token.php passes the client_id to both calls');
$db->query("DELETE FROM logs");
dsF_done();
