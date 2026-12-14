<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-154: the audit trail records the configured client IP (proxy_hops), not the proxy address. Scratch DB only. */
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) exit(2);
$root = dirname(__DIR__);
$_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REMOTE_ADDR'] = '10.0.0.5'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
require_once "$root/config.php"; require_once "$root/functions.php"; require_once "$root/vendor/autoload.php";
if (!preg_match('/scratch/i', (string) $mysqli->query('SELECT DATABASE()')->fetch_row()[0])) exit(2);
use ITFlow\Audit\ClientIp;
use ITFlow\Core\Adapter\Http\ServerRequestContext;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$mysqli->query("UPDATE settings SET config_proxy_hops = 1, config_behind_cloudflare = 0 WHERE company_id = 1");
$ok(ClientIp::resolve() === '198.51.100.7', 'one proxy hop configured: the client address from X-Forwarded-For');
$ok((new ServerRequestContext())->ipAddress() === '198.51.100.7', 'the RivetCore request context agrees');
$s = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];
$ok(ClientIp::resolve($s) === '203.0.113.9', 'a public peer is not believed: its own address');
$ok(ClientIp::resolve([]) === null, 'no REMOTE_ADDR (CLI): null, no exit');
exit($fails ? 1 : 0);
