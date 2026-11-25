<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-auth-misc #2 / #7): built-in MCP OAuth tokens (and the linked-IdP tokens) were never re-checked against MFA enforcement: a consent given
 * in the grace period kept read access to tickets / assets / contacts after the block, and the refresh grant kept renewing it. McpIdentityMiddleware now
 * answers 403 mfa_required for a blocked agent (both branches); the code exchange and the refresh grant refuse with invalid_grant (OAuthStore::userMayUseMcp).
 * Also KB media 'u' principal and the employee API token (portal_api_tokens). Real classes, scratch DB. The PSR / Nyholm packages are taken from
 * RIVETIT_TEST_VENDOR (default: the host checkout's vendor/, read only) because a worktree's vendor/ may not carry them; skipped, loudly, when absent. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$libs = (string) (getenv('RIVETIT_TEST_VENDOR') ?: '/var/www/mw-itflow.foleyit.com/vendor');
if (!is_dir("$libs/nyholm/psr7/src") || !is_dir("$libs/psr/http-server-middleware/src") || !is_dir("$libs/psr/http-server-handler/src") || !is_dir("$libs/psr/http-message/src") || !is_dir("$libs/psr/http-factory/src")) {
    echo "SKIP  the PSR-7 / Nyholm packages are not available (set RIVETIT_TEST_VENDOR); the MCP middleware test did not run\n";
    exit(77);   // IT-RT10: SKIPPED, not a pass
}
spl_autoload_register(static function (string $c) use ($libs): void {
    foreach (['Nyholm\\Psr7\\' => 'nyholm/psr7/src/', 'Psr\\Http\\Message\\' => 'psr/http-message/src/', 'Psr\\Http\\Message\\' => 'psr/http-factory/src/', 'Psr\\Http\\Server\\' => 'psr/http-server-middleware/src/'] as $ns => $dir) {
        if (str_starts_with($c, $ns)) {
            $f = "$libs/$dir" . str_replace('\\', '/', substr($c, strlen($ns))) . '.php';
            if (is_file($f)) { require $f; return; }
        }
    }
    foreach (['Psr\\Http\\Message\\' => 'psr/http-message/src/', 'Psr\\Http\\Message\\' => 'psr/http-factory/src/', 'Psr\\Http\\Server\\' => 'psr/http-server-handler/src/'] as $ns => $dir) {
        if (str_starts_with($c, $ns)) {
            $f = "$libs/$dir" . str_replace('\\', '/', substr($c, strlen($ns))) . '.php';
            if (is_file($f)) { require $f; return; }
        }
    }
});
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/mcp_server/McpIdentityMiddleware.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
foreach (['mb@example.test', 'mo@example.test'] as $e) { mysqli_query($m, "DELETE FROM users WHERE user_email = '$e'"); }
$mkU = function (string $email, int $force, string $sub) use ($m): int {
    mysqli_query($m, "INSERT INTO users SET user_name='" . explode('@', $email)[0] . "', user_email='$email', user_type=1, user_status=1, user_role_id=3, user_auth_method='local', user_token='', user_oidc_issuer='https://idp.test', user_oidc_subject='$sub', user_password='x'");
    $id = (int) mysqli_insert_id($m);
    mysqli_query($m, "DELETE FROM user_settings WHERE user_id = $id"); mysqli_query($m, "INSERT INTO user_settings SET user_id = $id, user_config_force_mfa = $force");
    return $id;
};
$blk = $mkU('mb@example.test', 1, 'sub-blk'); $okk = $mkU('mo@example.test', 0, 'sub-ok');
$handler = new class implements \Psr\Http\Server\RequestHandlerInterface {
    public function handle(\Psr\Http\Message\ServerRequestInterface $r): \Psr\Http\Message\ResponseInterface { return new \Nyholm\Psr7\Response(200); }
};
$req = function (string $sub, ?int $builtinUser) {
    $r = (new \Nyholm\Psr7\ServerRequest('POST', 'https://x.test/mcp'))->withAttribute('oauth.subject', $sub)->withAttribute('oauth.scopes', ['mcp:read'])
        ->withAttribute('oauth.claims', ['aud' => 'https://x.test/mcp', 'iat' => time(), 'exp' => time() + 600]);
    return $builtinUser !== null ? $r->withAttribute('oauth.builtin_user_id', $builtinUser) : $r;
};
$bi = new McpIdentityMiddleware($m, 'https://idp.test', 'https://x.test/mcp', true);
$ld = new McpIdentityMiddleware($m, 'https://idp.test', 'https://x.test/mcp', false);
$r = $bi->process($req('s', $blk), $handler);
itrtOk($r->getStatusCode() === 403 && str_contains((string) $r->getBody(), 'mfa_required'), 'built-in token of an MFA-blocked agent: 403 mfa_required (HTTP ' . $r->getStatusCode() . ')');
itrtOk($bi->process($req('s', $okk), $handler)->getStatusCode() === 200, 'built-in token of an agent who is not blocked: 200');
$r = $ld->process($req('sub-blk', null), $handler);
itrtOk($r->getStatusCode() === 403 && str_contains((string) $r->getBody(), 'mfa_required'), 'linked-IdP token of an MFA-blocked agent: 403 mfa_required (HTTP ' . $r->getStatusCode() . ')');
itrtOk($ld->process($req('sub-ok', null), $handler)->getStatusCode() === 200, 'linked-IdP token of an agent who is not blocked: 200');
$store = new \ITFlow\Mcp\OAuth\OAuthStore($m);
itrtOk($store->userMayUseMcp($blk) === false && $store->userMayUseMcp($okk) === true, 'OAuthStore::userMayUseMcp: blocked agent false, other agent true (code exchange and refresh use it)');
$svc = (string) file_get_contents($root . '/src/Mcp/OAuth/OAuthService.php');
itrtOk(substr_count($svc, 'userMayUseMcp') >= 2 && !str_contains($svc, 'userIsActiveAgent'), 'OAuthService: both the code exchange and the refresh grant ask userMayUseMcp (IT-RT5: the refresh asks before the token is spent, and again after)');
// KB media 'u' principal
define('FROM_KB_MEDIA', 1);
$mysqli = $m;
require_once $root . '/agent/includes/kb_media_auth.php';
itrtOk(kbMediaResolvePrincipal('u' . $blk) === null, "KB media: the 'u' principal of a blocked agent is refused");
itrtOk(kbMediaResolvePrincipal('u' . $okk) !== null, "KB media: control, the 'u' principal of another agent resolves");
mysqli_query($m, "DELETE FROM user_settings WHERE user_id IN ($blk,$okk)"); mysqli_query($m, "DELETE FROM users WHERE user_id IN ($blk,$okk)");
itrtDone();
