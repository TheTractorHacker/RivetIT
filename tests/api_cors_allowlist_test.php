<?php
// IT-DATA-3
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../includes/api_cors.php';
$f = 0;
function t(string $n, $got, $want) { global $f; if ($got !== $want) { echo "FAIL $n: " . var_export($got, true) . "\n"; $f++; } else { echo "ok   $n\n"; } }
t('foreign origin denied', rivetApiCorsOrigin('https://evil.example', 'it.example.com', null), null);
t('same origin allowed', rivetApiCorsOrigin('https://it.example.com', 'it.example.com', null), 'https://it.example.com');
t('lookalike host denied', rivetApiCorsOrigin('https://it.example.com.evil.test', 'it.example.com', null), null);
t('null origin denied', rivetApiCorsOrigin('null', 'it.example.com', null), null);
t('no origin (native app) no header', rivetApiCorsOrigin(null, 'it.example.com', null), null);
t('allow-list entry', rivetApiCorsOrigin('https://portal.example', 'it.example.com', 'https://a.test, https://portal.example'), 'https://portal.example');
t('allow-list is exact', rivetApiCorsOrigin('https://portal.example:8443', 'it.example.com', 'https://portal.example'), null);
$src = file_get_contents(__DIR__ . '/../api/v1/index.php');
t('no wildcard in index.php', strpos($src, "Allow-Origin: *") === false, true);
// IT-RT2: api/v2 and every other api file use the allow-list too
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../api', FilesystemIterator::SKIP_DOTS));
$wild = [];
foreach ($it as $file) { if (str_ends_with((string) $file, '.php') && preg_match('/Access-Control-Allow-Origin:\s*\*/i', (string) file_get_contents((string) $file))) { $wild[] = basename((string) $file); } }
t('no wildcard CORS anywhere under api/', $wild, []);
$v2 = (string) file_get_contents(__DIR__ . '/../api/v2/index.php');
t('api/v2 uses the allow-list helper, read-only methods', str_contains($v2, "rivetApiSendCorsHeaders('GET, OPTIONS')"), true);
$base = (string) file_get_contents(__DIR__ . '/../docs/security/EDITION_BASELINE.json');
t('COMM-04 no longer says wildcard', stripos($base, 'Allow-Origin: *') === false, true);
t('origin rebuilt, not echoed raw', rivetApiCorsOrigin('https://IT.example.com', 'it.example.com', null), 'https://it.example.com');
t('userinfo refused', rivetApiCorsOrigin('http://u@it.example.com', 'it.example.com', null), null);
t('fragment refused', rivetApiCorsOrigin('http://it.example.com#x', 'it.example.com', null), null);
t('http origin refused on an https request', rivetApiCorsOrigin('http://it.example.com', 'it.example.com', null, true), null);
t('https origin allowed on an https request', rivetApiCorsOrigin('https://it.example.com', 'it.example.com', null, true), 'https://it.example.com');
t('http origin allowed when the request is plain http', rivetApiCorsOrigin('http://it.example.com', 'it.example.com', null, false), 'http://it.example.com');
exit($f ? 1 : 0);
