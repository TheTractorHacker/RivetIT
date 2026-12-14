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
$GLOBALS['redis_on'] = true;
function rivetRedisGuardsOn() { return $GLOBALS['redis_on']; }
function rivetRedisKeyPrefix() { return 'p:'; }
function rivetRedisProvider() { return new class { public function client() { return new class { public function get($k) { $b = substr($k, strlen('p:rl:')); return isset($GLOBALS['buckets'][$b]) ? (string) $GLOBALS['buckets'][$b] : null; } }; } }; }
// IT-RT14: the block also counts wrong secrets in the database (rivetRecentLogRows / rivetLogRoom) when Redis did not answer; with no database here both are "nothing counted"
function rivetRecentLogRows($db, string $type, string $action, string $ip, int $seconds = 600): int { return 0; }
function rivetLogRoom(...$a): bool { return false; }
function rivetLogRowCount(...$a): int { return 0; }   // IT-RT16: no known sender here (the database half is tests/it_rt16_comet_known_sender.php)
function rivetLogTypeCount(...$a): int { return 0; }
function cometKnownSenderGet(...$a): ?array { return null; }   // IT-RT17: the known-sender store is tests/it_rt16_comet_known_sender.php
function cometKnownSenderTouch(...$a): void {}
function cometKnownSenderFail(...$a): void {}
eval('namespace ITFlow\\Integration { class IntegrationAuth { public static function audit(...$a): void {} } }');
function rivetAddressBucket(string $ip): string { return $ip; }   // IT-RT15: the webhook keys its counters on the address bucket (an IPv4 address is its own bucket)
$mysqli = null;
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
// IT-RT3-COMET-BLOCK: 30 wrong guesses spend the budget; a correct secret from that address is then refused too (no oracle)
$GLOBALS['buckets'] = [];
for ($i = 0; $i < 30; $i++) { $run('wrong' . $i); }
chk('after 30 wrong guesses the CORRECT secret is answered 429 as well (was: 200, the oracle)', $run('topsecretvalue') === 429);
chk('...and a wrong one is still 429', $run('nope') === 429);
$GLOBALS['buckets'] = [];
for ($i = 0; $i < 29; $i++) { $run('wrong' . $i); }
chk('with 29 wrong guesses spent the right secret still works', $run('topsecretvalue') === 200);
$GLOBALS['redis_on'] = false; $GLOBALS['buckets'] = ['comet_ip:203.0.113.9' => 99];
chk('Redis off: fails open (accepted behaviour), correct secret accepted', $run('topsecretvalue') === 200);
$GLOBALS['redis_on'] = true; $GLOBALS['buckets'] = []; $GLOBALS['logged'] = 0;
chk('40 legitimate events with no failures are all accepted', count(array_filter(array_map(fn () => $run('topsecretvalue'), range(1, 40)), fn ($c) => $c === 200)) === 40);
$GLOBALS['buckets'] = []; $GLOBALS['logged'] = 0;
$codes = [];
for ($i = 0; $i < 40; $i++) { $codes[] = $run('wrong' . $i); }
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
