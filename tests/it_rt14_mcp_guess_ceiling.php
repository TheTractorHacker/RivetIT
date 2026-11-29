<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: the MCP OAuth token endpoint's guess counters live in Redis / the local slot file and fail open; a DATABASE-counted ceiling stands behind them:
 * OAuthHttp::recordGuessFailure() writes a capped 'MCP OAuth'/'Failed' row per failed grant and OAuthHttp::guessCeilingSpent() refuses an address bucket that has 20 inside
 * 10 minutes, independent of any shared row budget. Redis is unreachable here (port 1). Scratch DB. */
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
$rows = fn() => (int) $db->query("SELECT COUNT(*) FROM logs WHERE log_type = 'MCP OAuth' AND log_action = 'Failed'")->fetch_row()[0];
$from = function (string $ip) { $_SERVER['REMOTE_ADDR'] = $ip; unset($GLOBALS['session_ip']); };
$from('203.0.113.9');
dsF_ok(!OAuthHttp::guessCeilingSpent($db, 'cid-A'), '1a: a fresh address is not refused');
for ($i = 0; $i < 19; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'cid-A'); }
dsF_ok(!OAuthHttp::guessCeilingSpent($db, 'cid-A') && $rows() === 19, '1b: 19 failed grants are counted and still allowed (' . $rows() . ' rows)');
OAuthHttp::recordGuessFailure($db, 'invalid_client', 'cid-A');
dsF_ok(OAuthHttp::guessCeilingSpent($db, 'cid-A'), '1c: the 20th failed grant makes the address bucket refused (counted in the database, Redis is down)');
for ($i = 0; $i < 100; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'cid-A'); }
dsF_ok($rows() === OAuthHttp::GUESS_BUCKET_ROWS, '1d: rows are capped per bucket (' . $rows() . ' <= ' . OAuthHttp::GUESS_BUCKET_ROWS . '): a flood cannot write a row per request');
$from('198.51.100.7');
dsF_ok(!OAuthHttp::guessCeilingSpent($db, 'cid-A'), '1e: another address is not affected');
// another address of the same IPv6 /64 shares the bucket
$from('2001:db8:1:2::5');
for ($i = 0; $i < 20; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'cid-A'); }
$from('2001:db8:1:2:aaaa:bbbb:cccc:dddd');
dsF_ok(OAuthHttp::guessCeilingSpent($db, 'cid-A'), '1f: an IPv6 /64 is ONE bucket');
// independent of any shared "room": rows of a full install-wide family for ANOTHER log type do not suppress counting here
$db->query("DELETE FROM logs");
for ($i = 0; $i < 500; $i++) { $db->query("INSERT INTO logs SET log_type = 'Integration Token', log_action = 'Failed', log_description = 'x', log_ip = '192.0.2." . ($i % 250) . "'"); }
$from('203.0.113.50');
for ($i = 0; $i < 20; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'cid-A'); }
dsF_ok(OAuthHttp::guessCeilingSpent($db, 'cid-A'), '1g: other families\' rows (a full Integration Token family) do not stop this bucket being counted');
// the install-wide cap bounds the table
$db->query("DELETE FROM logs");
for ($b = 1; $b <= 170; $b++) { $from('10.' . intdiv($b, 250) . '.' . ($b % 250) . '.1'); for ($i = 0; $i < 25; $i++) { OAuthHttp::recordGuessFailure($db, 'invalid_client', 'cid-A'); } }   // IT-RT16: the oldest rows are removed when full
dsF_ok($rows() <= OAuthHttp::GUESS_ALL_ROWS, '1h: the install-wide row cap bounds the table (' . $rows() . ' rows from 170 addresses)');
$from('10.0.1.1');
dsF_ok(OAuthHttp::guessCeilingSpent($db, 'cid-A') && $rows() === OAuthHttp::GUESS_ALL_ROWS, '1i: IT-RT17: the FIRST address (counted before the cap filled) is still locked: nothing is evicted to make room (rows ' . $rows() . ')');
$from('10.0.170.1');
dsF_ok(!OAuthHttp::guessCeilingSpent($db, 'cid-A'), '1j: IT-RT17: a bucket that arrives after the install-wide cap is full has no counted rows (the per-minute counters still apply to it): the accepted residual, about 160 buckets at 25 rows');
// static: the token endpoint uses both
$t = (string) file_get_contents($root . '/oauth/token.php');
dsF_ok(str_contains($t, 'guessCeilingSpent($mysqli)') && str_contains($t, 'guessCeilingSpent($mysqli, $clientId)') && str_contains($t, 'recordGuessFailure($mysqli') && str_contains($t, 'countsAsGuess('), '2: oauth/token.php checks the ceiling before any lookup and records failed grants');
// IT-RT15: invalid_grant (a legitimate client's stale refresh token / used code) does not count; only a failed client authentication does
dsF_ok(OAuthHttp::countsAsGuess('invalid_client') && !OAuthHttp::countsAsGuess('invalid_grant') && !OAuthHttp::countsAsGuess('invalid_request') && !OAuthHttp::countsAsGuess(''), '3a: only invalid_client counts toward the DB ceiling');
dsF_ok(!str_contains($t, "['invalid_grant', 'invalid_client']"), '3b: oauth/token.php no longer records invalid_grant');
dsF_done();
