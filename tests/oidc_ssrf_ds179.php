<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/* IT-DS-179: OIDC client only talks to vetted public addresses (resolver stubbed, no network), discovery/JWKS cache, throttle wiring.
 * Run from a tree with vendor/. With RIVETIT_TEST_DB=1 and a scratch DB the cache cases run too. */
$root = dirname(__DIR__);
mysqli_report(MYSQLI_REPORT_OFF);
require_once $root . '/includes/oidc_portal.php';
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$throws = function (callable $fn): ?string { try { $fn(); } catch (Throwable $e) { return $e->getMessage(); } return null; };
foreach (['127.0.0.1', '10.0.0.5', '172.16.3.4', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', '64:ff9b::7f00:1', '198.18.0.1', 'not-an-ip'] as $ip) {
    $ok(portalOidcIpIsPublic($ip) === false, "refused: $ip");
}
foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34', '2606:4700:4700::1111', '::ffff:8.8.8.8'] as $ip) {
    $ok(portalOidcIpIsPublic($ip) === true, "allowed: $ip");
}
$DNS = ['idp.public.example' => ['93.184.216.34'], 'idp.internal.example' => ['10.1.2.3'], 'rebind.example' => ['93.184.216.34', '127.0.0.1'], 'meta.example' => ['169.254.169.254'], 'v6.example' => ['2606:4700:4700::1111']];
$GLOBALS['portal_oidc_resolver'] = fn (string $h): array => $DNS[$h] ?? [];
$GLOBALS['portal_oidc_allow_override'] = '';
$ok(portalOidcVetHost('idp.public.example') === ['93.184.216.34'], 'public host vetted and pinned to its address');
$ok(portalOidcVetHost('v6.example') === ['2606:4700:4700::1111'], 'public IPv6 host vetted');
$ok($throws(fn () => portalOidcVetHost('idp.internal.example')) !== null, 'private host refused');
$ok($throws(fn () => portalOidcVetHost('rebind.example')) !== null, 'public+loopback answer set refused (rebinding), all-or-nothing');
$ok($throws(fn () => portalOidcVetHost('meta.example')) !== null, 'cloud metadata address refused');
$ok($throws(fn () => portalOidcVetHost('nxdomain.example')) !== null, 'unresolvable host refused');
$ok($throws(fn () => portalOidcVetHost('127.0.0.1')) !== null && $throws(fn () => portalOidcVetHost('[::1]')) !== null, 'IP literals checked too');
$GLOBALS['portal_oidc_allow_override'] = 'idp.internal.example, other.example';
$ok(portalOidcVetHost('idp.internal.example') === ['10.1.2.3'], 'admin allow-listed internal host passes (still pinned)');
$ok($throws(fn () => portalOidcVetHost('meta.example')) !== null, 'allow-list is per host: another internal host still refused');
$GLOBALS['portal_oidc_allow_override'] = '';
// the HTTP layer refuses before any socket is opened
$m = $throws(fn () => portalOidcHttp('https://idp.internal.example/.well-known/openid-configuration'));
$ok($m !== null && str_contains($m, 'not allowed'), 'portalOidcHttp: internal host refused before connecting');
$ok($throws(fn () => portalOidcHttp('http://idp.public.example/x')) !== null, 'portalOidcHttp: plain http refused');
$ok($throws(fn () => portalOidcHttp('https://user:pw@idp.public.example/x')) !== null, 'portalOidcHttp: userinfo refused');
$src = (string) file_get_contents($root . '/includes/oidc_portal.php');
$ok(str_contains($src, 'CURLOPT_RESOLVE') && str_contains($src, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($src, 'CURLPROTO_HTTPS'), 'curl: pinned with CURLOPT_RESOLVE, no redirects, https only');
$lg = (string) file_get_contents($root . '/client/login_oidc.php');
$ok(str_contains($lg, "rivetRateLimit('oidc:init:'") && str_contains($lg, 'portalOidcJwks('), 'login_oidc.php: per-IP throttle on initiation, JWKS through the cache');
$ok(str_contains((string) file_get_contents($root . '/admin/post/identity_provider.php'), 'oidc_private_hosts_allow'), 'admin save stores the allow-list in the platform setting store (no migration)');
// cache (needs the scratch DB)
if (getenv('RIVETIT_TEST_DB') === '1' && preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) {
    $GLOBALS['mysqli'] = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
    $GLOBALS['mysqli']->query("DELETE FROM platform_settings WHERE setting_key LIKE 'oidc_%'");
    $url = 'https://idp.internal.example/.well-known/openid-configuration';   // would be refused if it were fetched
    portalOidcCachePut($url, ['issuer' => 'https://idp.internal.example', 'cached' => true]);
    $ok((portalOidcCachedGet($url)['cached'] ?? false) === true, 'cache hit: no outbound request (the fetch would have been refused)');
    $ok($throws(fn () => portalOidcCachedGet($url, true)) !== null, 'fresh=true skips the cache and fetches (here refused)');
    $k = 'oidc_cache_' . substr(sha1($url), 0, 30);
    $GLOBALS['mysqli']->query("UPDATE platform_settings SET setting_value = REPLACE(setting_value, '\"t\":" . time() . "', '\"t\":1') WHERE setting_key = '$k'");
    $stale = json_encode(['t' => time() - 700, 'd' => ['cached' => true]]);
    \ITFlow\Platform\PlatformSettings::set($GLOBALS['mysqli'], $k, (string) $stale);
    $ok($throws(fn () => portalOidcCachedGet($url)) !== null, 'entry older than 10 minutes is not served; a refetch is attempted');
    $GLOBALS['mysqli']->query("DELETE FROM platform_settings WHERE setting_key LIKE 'oidc_%'");
} else { echo "SKIP  cache cases (no scratch DB)\n"; }
exit($f ? 1 : 0);
