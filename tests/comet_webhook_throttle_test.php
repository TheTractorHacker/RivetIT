<?php
// IT-RMM-6 / IT-RT2: comet_webhook.php compares the secret first; only wrong-secret attempts count against the 30/min guess limit, so a legitimate
// burst of job events is never answered 429 by it. Runs the real throttle block (extracted) with stubbed rate limiter / logger. No DB.
require_once __DIR__ . '/support/test_bootstrap.php';
$s = file_get_contents(__DIR__ . '/../comet_webhook.php');
$fail = 0;
function chk(string $n, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $n . "\n"; if (!$ok) { $fail++; } }
$a = strpos($s, '// IT-RMM-6 / IT-RT2'); $b = strpos($s, '$raw_body = file_get_contents');
chk('throttle block found', $a !== false && $b !== false);
$block = str_replace(['require_once __DIR__ . \'/includes/redis_guards.php\';', 'exit;'], ['', 'throw new RuntimeException("exit");'], substr($s, $a, $b - $a));
$GLOBALS['buckets'] = []; $GLOBALS['logged'] = 0;
function getIP() { return '203.0.113.9'; }
function logApp(...$a) { $GLOBALS['logged']++; }
function rivetRateLimit(string $bucket, int $limit, int $window): array { $n = ($GLOBALS['buckets'][$bucket] = ($GLOBALS['buckets'][$bucket] ?? 0) + 1); return ['allowed' => $n <= $limit]; }
$config_comet_webhook_secret = 'topsecretvalue';
$run = function (string $received) use ($block, &$config_comet_webhook_secret): int {
    $GLOBALS['code'] = 200; $comet_ip = null;
    if (!function_exists('http_response_code_stub')) { /* http_response_code works in CLI only after headers; capture via the stub below */ }
    try { ob_start(); eval($block); ob_end_clean(); return 200; } catch (RuntimeException $e) { $out = ob_get_clean(); return (int) (json_decode((string) $out, true)['error'] ?? '') === 0 ? (str_contains((string) $out, 'Too many') ? 429 : (str_contains((string) $out, 'Unauthorized') ? 401 : 0)) : 0; }
};
error_reporting(E_ALL & ~E_WARNING);   // http_response_code()/header() warn after output started in CLI
$ok = 0; $tooMany = 0;
for ($i = 0; $i < 200; $i++) { $c = $run('topsecretvalue'); if ($c === 200) { $ok++; } elseif ($c === 429) { $tooMany++; } }
chk('200 correct-secret events in a minute are all accepted (was: refused after 30)', $ok === 200 && $tooMany === 0);
$GLOBALS['buckets'] = [];
$codes = [];
for ($i = 0; $i < 40; $i++) { $codes[] = $run('wrong' . $i); }
chk('wrong secrets: 401 for the first 30 attempts', count(array_filter(array_slice($codes, 0, 30), fn ($c) => $c === 401)) === 30);
chk('wrong secrets: 429 after 30 attempts', count(array_filter(array_slice($codes, 30), fn ($c) => $c === 429)) === 10);
chk('wrong secrets are logged at most once a minute per IP', $GLOBALS['logged'] === 1);
$config_comet_webhook_secret = ''; $GLOBALS['buckets'] = [];
chk('an unconfigured secret rejects everything, even an empty header', $run('') === 401);
$GLOBALS['buckets'] = ['comet_ok:203.0.113.9' => 600];
$config_comet_webhook_secret = 'topsecretvalue';
chk('authenticated flood ceiling (600/min) still answers 429', $run('topsecretvalue') === 429);
$pos = static fn (string $n) => strpos($s, $n);
chk('the secret compare comes before any counting of failures', $pos('$comet_secret_ok = ') < $pos("rivetRateLimit('comet_ip:'"));
chk('failure logged before the 401', $pos('logApp(') !== false && $pos('logApp(') < $pos('http_response_code(401)'));
chk('body cap kept', $pos('413') !== false && $pos('1048577') !== false);
exit($fail ? 1 : 0);
