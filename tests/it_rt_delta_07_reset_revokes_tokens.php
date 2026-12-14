<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-7 (IT-DS-17): after ANY password change / reset (including the IR "reset ALL passwords" action) the user's mobile bearer tokens (api_tokens with the cached
 * vault key), portal API tokens and MCP grants are gone, so /api/v1/me no longer authenticates. Scratch DB: RIVETIT_TEST_DB_NAME/USER/PASS. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$sql = (string) file_get_contents($root . '/db.sql');
foreach (['api_tokens', 'remember_tokens', 'user_sessions', 'mcp_oauth_grants', 'mcp_oauth_tokens', 'portal_api_tokens'] as $t) {
    $db->query("DROP TABLE IF EXISTS `$t`");
    if (!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $t . '` \(.*?\n\)[^;]*;/s', $sql, $m) || !$db->query($m[0])) { fwrite(STDERR, "schema $t\n"); exit(2); }
}
require_once $root . '/includes/security_sessions.php';
require_once $root . '/includes/user_credentials_revoke.php';
require_once $root . '/src/Mcp/OAuth/OAuthStore.php';
$raw = bin2hex(random_bytes(32)); $hash = hash('sha256', $raw);
$db->query("INSERT INTO api_tokens SET token_user_id = 930, token_hash = '$hash', token_enc_master_key = 'WRAPPED'");
$db->query("INSERT INTO portal_api_tokens SET token_user_id = 930, token_contact_id = 1, token_hash = '" . hash('sha256', 'p') . "'");
// the lookup api/v1/index.php performs for a bearer token
$auth = fn () => (int) $db->query("SELECT COUNT(*) FROM api_tokens WHERE token_hash = '$hash'")->fetch_row()[0];
dsF_ok($auth() === 1, 'BEFORE: the token authenticates');
// exactly what the IR reset-all handler runs per user
secSessionsOnPasswordChange($db, 930, null); userRevokeBearerCredentials($db, 930);
dsF_ok($auth() === 0 && (int) $db->query('SELECT COUNT(*) FROM portal_api_tokens WHERE token_user_id = 930')->fetch_row()[0] === 0, 'AFTER: api_tokens (and the wrapped vault key) and portal tokens are deleted');
// every site that writes users.user_password for a LOGIN account revokes bearer credentials right after it
$files = ['admin/post/users.php', 'agent/user/post/profile.php', 'api/v1/me.php', 'client/post.php', 'client/login_reset.php', 'admin/post/portal_users.php', 'agent/post/contact.php'];
foreach ($files as $f) {
    $lines = file("$root/$f");
    foreach ($lines as $i => $l) {
        if (preg_match('/secSessionsOnPasswordChange\(/', $l)) {
            $near = implode('', array_slice($lines, $i, 8));
            dsF_ok(str_contains($near, 'userRevokeBearerCredentials('), "$f:" . ($i + 1) . ' password-change session revoke is paired with userRevokeBearerCredentials');
        }
    }
}
$u = (string) file_get_contents($root . '/admin/post/users.php');
dsF_ok(preg_match('/reset ALL user passwords/', $u) === 1 && preg_match('/userRevokeBearerCredentials\(\$mysqli, \$user_id\);\s*\n\s*echo "<br><br>";/', $u) === 1, 'IR reset-all loop revokes bearer credentials for every user it resets');
$me = (string) file_get_contents($root . '/api/v1/me.php');
dsF_ok(str_contains($me, '$keep_token_hash') , 'self-service change via the API keeps only the calling token');
foreach (['api_tokens', 'remember_tokens', 'user_sessions', 'mcp_oauth_grants', 'mcp_oauth_tokens', 'portal_api_tokens'] as $t) { $db->query("DELETE FROM `$t`"); }
dsF_done();
