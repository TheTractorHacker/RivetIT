<?php
// IT-RMM-6 (source-level; no DB): comet_webhook.php throttles per IP before the secret compare, logs wrong-secret attempts and caps the body.
require_once __DIR__ . '/support/test_bootstrap.php';
$s = file_get_contents(__DIR__ . '/../comet_webhook.php');
$fail = 0;
$pos = static fn (string $n) => strpos($s, $n);
foreach ([
    'rate limit' => "rivetRateLimit('comet_ip:'",
    'compare' => 'hash_equals($config_comet_webhook_secret',
] as $k => $n) { if ($pos($n) === false) { echo "FAIL missing $k\n"; $fail++; } }
if ($pos("rivetRateLimit('comet_ip:'") > $pos('hash_equals(')) { echo "FAIL throttle after compare\n"; $fail++; }
if ($pos('logApp(') === false || $pos('logApp(') > $pos('http_response_code(401)')) { echo "FAIL failure not logged before 401\n"; $fail++; }
if ($pos('413') === false || $pos('1048577') === false) { echo "FAIL no body cap\n"; $fail++; }
echo $fail ? "FAILED\n" : "ok\n"; exit($fail ? 1 : 0);
