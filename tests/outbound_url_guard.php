<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* AI / UniFi / Tactical addresses: loopback, link-local and metadata refused, private LAN allowed, redirects off, connection pinned.
 * No DB; names are answered by a stub resolver. One throwaway loopback listener proves the guard stops a request.
 *   php tests/outbound_url_guard.php */
$root = dirname(__DIR__);
require_once $root . '/includes/outbound_url_guard.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$dns = static fn (array $ips): Closure => static fn (string $h): array => $ips;

foreach (['http://127.0.0.1:11434/v1', 'http://127.8.9.1', 'http://localhost:8080', 'http://LocalHost.', 'http://a.localhost', 'http://0.0.0.0',
          'http://[::1]/', 'http://[::]/', 'http://[::ffff:127.0.0.1]/', 'http://[fe80::1]/', 'http://169.254.169.254/latest', 'http://100.100.100.200',
          'http://168.63.129.16', 'http://[fd00:ec2::254]', 'http://[fd00:ec2::23]', 'http://[fd20:ce::254]', 'http://[64:ff9b::a9fe:a9fe]', 'http://[2002:7f00:1::]', 'http://metadata.google.internal',
          'http://127.1', 'http://2130706433', 'http://0x7f.0.0.1', 'http://%31%32%37.0.0.1', 'http://user@192.168.1.1', 'http://192.168.1.1\\@127.0.0.1',
          'file:///etc/passwd', 'gopher://192.168.1.1', 'not a url'] as $u) {
    $ok(integrationUrlError($u, $dns(['192.168.1.5'])) !== null, "refused: $u");
}
foreach (['https://10.0.0.5:8443', 'https://172.16.4.4', 'https://192.168.1.1:443', 'http://100.101.102.103', 'https://[fd12:3456::1]:443', 'https://8.8.8.8'] as $u) {
    $ok(integrationUrlError($u) === null, "allowed: $u");
}
$ok(integrationUrlError('https://ai.example/v1', $dns(['127.0.0.1'])) !== null, 'a name that resolves to loopback is refused');
$ok(integrationUrlError('https://ai.example/v1', $dns(['192.168.1.5', '169.254.169.254'])) !== null, 'one bad address among several is enough');
$ok(integrationUrlError('https://unknown.example', $dns([])) === null, 'an unresolved name can be saved');
try { integrationCurlGuard('https://unknown.example', $dns([])); $ok(false, 'an unresolved name is never sent to'); }
catch (RuntimeException $e) { $ok(true, 'an unresolved name is never sent to'); }
$g = integrationCurlGuard('https://ctl.example:8443/x', $dns(['192.168.1.5', 'fd00::5']));
$ok($g[CURLOPT_FOLLOWLOCATION] === false, 'redirects off');
$ok($g[CURLOPT_RESOLVE] === ['ctl.example:8443:192.168.1.5,fd00::5'], 'connection pinned to the checked addresses');
$ok(!isset(integrationCurlGuard('https://192.168.1.5')[CURLOPT_RESOLVE]), 'no pin for an IP literal');

// real clients: a loopback listener must never be reached
$srv = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr((string) stream_socket_get_name($srv, false), ':'), 1);
require_once $root . '/includes/class_tactical_rmm.php';
$t = (new ReflectionClass('TacticalRmmClient'))->newInstanceWithoutConstructor();
foreach (['base_url' => "http://127.0.0.1:$port", 'api_key' => 'k'] as $k => $v) { (new ReflectionProperty('TacticalRmmClient', $k))->setValue($t, $v); }
try { $t->getAgents(); $ok(false, 'Tactical: loopback refused'); } catch (RuntimeException $e) { $ok(str_contains($e->getMessage(), 'not allowed'), 'Tactical: loopback refused'); }
$ok($t->deleteCheck(1) === false, 'Tactical deleteCheck: loopback refused');
$r = [$srv]; $w = $x = null;
$ok(stream_select($r, $w, $x, 0, 200000) === 0, 'no connection reached the loopback listener');

$src = static fn (string $f): string => (string) file_get_contents("$root/$f");
foreach (['includes/ai_functions.php', 'includes/class_unifi.php', 'includes/class_tactical_rmm.php'] as $f) { $ok(str_contains($src($f), 'integrationCurlGuard('), "$f guards its request"); }
foreach (['admin/post/ai_provider.php', 'admin/post/settings_unifi.php', 'admin/post/settings_rmm.php'] as $f) { $ok(str_contains($src($f), 'integrationUrlError('), "$f refuses on save"); }
exit($fails === 0 ? 0 : 1);
