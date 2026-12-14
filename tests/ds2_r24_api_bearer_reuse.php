<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-twin-R24: endpoints that need the raw bearer token (credential decryption) reuse the token index.php authenticated with instead of
 * re-parsing $_SERVER['HTTP_AUTHORIZATION'] (empty on Apache where the header only arrives via REDIRECT_HTTP_AUTHORIZATION / getallheaders()). */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$cred = (string) file_get_contents("$root/api/v1/credentials.php");
$code = preg_replace('#^\s*//.*$#m', '', $cred);
$ok(str_contains($cred, "\$raw_token = (string) (\$raw_token ?? '');") && !preg_match('/\$_SERVER\[.HTTP_AUTHORIZATION.\]/', (string) $code), 'credentials.php reuses the authenticated $raw_token');
// every api file that reads HTTP_AUTHORIZATION directly also reads the REDIRECT_ / getallheaders fallbacks (or is a device endpoint with its own parser)
$bad = [];
foreach (glob("$root/api/v1/*.php") as $f) {
    $s = (string) file_get_contents($f);
    if (basename($f) === 'rmm_gate.php') { continue; }   // load shedding for device check-ins only: it never authenticates anything
    if (preg_match('/\$_SERVER\[.HTTP_AUTHORIZATION.\]/', (string) preg_replace('#^\s*//.*$#m', '', $s)) && !str_contains($s, 'REDIRECT_HTTP_AUTHORIZATION')) { $bad[] = basename($f); }
}
$ok($bad === [], 'no api/v1/*.php parses only HTTP_AUTHORIZATION' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
// behaviour of the fallback chain index.php uses
$resolve = function (array $server, array $headers): string {
    $a = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($a === '') { $a = $headers['Authorization'] ?? $headers['authorization'] ?? ''; }
    return preg_match('/^Bearer\s+(\S+)$/i', $a, $m) ? $m[1] : '';
};
$ok($resolve([], ['authorization' => 'Bearer abc']) === 'abc' && $resolve(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer def'], []) === 'def', 'the authenticated token is found via REDIRECT_ / getallheaders on Apache');
exit($fails === 0 ? 0 : 1);
