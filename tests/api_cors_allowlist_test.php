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
exit($f ? 1 : 0);
