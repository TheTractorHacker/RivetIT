<?php
declare(strict_types=1);
/* IT-DS-145: kiosk tokens are accepted from a POST body / header (out of the URL), the query form still works and logs a deprecation,
 * and the log-hygiene templates exist.  php tests/kiosk_token_transport_ds145.php   (no DB, no web server) */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once $root . '/src/Training/Kiosk/Core/KioskAuth.php';
require_once $root . '/src/Training/Kiosk/Device/FleetLinks.php';

$src = (string) file_get_contents($root . '/kiosk/index.php');
$a = strpos($src, '$k_src = null;');
$b = strpos($src, '$k_dev = kiosk_require_device();');
dsF_ok($a !== false && $b !== false && $a < $b, 'found the token-transport block in kiosk/index.php');
$block = substr($src, $a, $b - $a);
$block = str_replace(['header(', 'exit;', 'error_log('], ['k_test_header(', 'return;', 'k_test_log('], $block);
$block = 'use ITFlow\Training\Kiosk\Core\KioskAuth; ' . $block;
$GLOBALS['hdr'] = []; $GLOBALS['logs'] = [];
function k_test_header(string $h, bool $replace = true, int $code = 0): void { $GLOBALS['hdr'][] = [$h, $code]; }
function k_test_log(string $m): void { $GLOBALS['logs'][] = $m; }
$run = function (string $method, array $get, array $post, array $server) use ($block): array {
    $GLOBALS['hdr'] = []; $GLOBALS['logs'] = [];
    $_GET = $get; $_POST = $post; $_SERVER = ['REQUEST_METHOD' => $method] + $server;
    (static function () use ($block) { eval($block); })();
    $loc = ''; $code = 0;
    foreach ($GLOBALS['hdr'] as [$h, $c]) { if (str_starts_with($h, 'Location: ')) { $loc = substr($h, 10); $code = $c; } }
    return [$loc, $code, $GLOBALS['logs']];
};
$tok = str_repeat('A', 43);
$fleet = 'rvkf1_' . str_repeat('B', 43);

[$loc, $code, $log] = $run('GET', ['d' => $tok], [], []);
dsF_ok($loc === "/kiosk/#d=$tok" && $code === 302, 'legacy ?d= still redirects to the fragment form');
dsF_ok(count($log) === 1 && str_contains($log[0], 'DEPRECATED') && !str_contains($log[0], $tok), 'legacy ?d= logs a deprecation without the token');
[$loc, $code, $log] = $run('GET', ['e' => $fleet, 'sn' => 'SN 1'], [], []);
dsF_ok($loc === "/kiosk/#e=$fleet&sn=SN%201" && $code === 302 && count($log) === 1 && !str_contains($log[0], $fleet), 'legacy ?e= still works, deprecation logged, no token in the log');
[$loc, $code, $log] = $run('POST', [], ['d' => $tok], []);
dsF_ok($loc === "/kiosk/#d=$tok" && $code === 303 && $log === [], 'POST body d= redirects (303), no deprecation');
[$loc, $code, $log] = $run('POST', [], ['e' => $fleet, 'sn' => 'Z9'], []);
dsF_ok($loc === "/kiosk/#e=$fleet&sn=Z9" && $code === 303 && $log === [], 'POST body e= + sn redirects');
[$loc, $code, $log] = $run('GET', [], [], ['HTTP_X_KIOSK_DEVICE_TOKEN' => $tok]);
dsF_ok($loc === "/kiosk/#d=$tok" && $code === 302 && $log === [], 'X-Kiosk-Device-Token header redirects, no deprecation');
[$loc, $code, $log] = $run('GET', [], [], ['HTTP_X_KIOSK_FLEET_TOKEN' => $fleet, 'HTTP_X_KIOSK_SERIAL' => 'S1']);
dsF_ok($loc === "/kiosk/#e=$fleet&sn=S1" && $log === [], 'X-Kiosk-Fleet-Token header redirects');
[$loc] = $run('POST', [], ['d' => 'bad token'], []);
dsF_ok($loc === '/kiosk/', 'a malformed token just goes home');
[$loc] = $run('GET', ['d' => ['x']], [], []);
dsF_ok($loc === '/kiosk/', 'an array value just goes home');
[$loc, $code] = $run('GET', [], [], []);
dsF_ok($loc === '' && $code === 0, 'no token: falls through to the normal page');
dsF_ok(!str_contains($block, 'echo') && !str_contains($block, '$_COOKIE'), 'the hop renders nothing and sets no state');

$ng = (string) file_get_contents($root . '/deploy/templates/nginx-kiosk-log.conf');
dsF_ok(str_contains($ng, 'map $uri $rivetit_log_request') && str_contains($ng, '"$request_method $uri $server_protocol"') && str_contains($ng, 'log_format rivetit_kiosk_safe'), 'nginx template logs /kiosk/ without $args');
$ap = (string) file_get_contents($root . '/deploy/templates/apache-kiosk-log.conf');
dsF_ok(str_contains($ap, 'SetEnvIf Request_URI "^/kiosk(/|$)" rivetit_kiosk') && str_contains($ap, '%m %U %H') && !preg_match('/^LogFormat.*%r/m', $ap), 'apache template logs /kiosk/ with %U (no query) and never %r');
$dk = (string) file_get_contents($root . '/docker/nginx.conf');
dsF_ok(str_contains($dk, 'access_log /var/log/nginx/access.log rivetit_kiosk_safe;'), 'docker nginx uses the safe log format');
dsF_ok(is_file($root . '/docs/KIOSK_LOG_HYGIENE.md'), 'docs/KIOSK_LOG_HYGIENE.md exists');
dsF_done();
