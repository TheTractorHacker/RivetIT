<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-17: every password / sign-in-method change ends the other logins of the account: browser sessions, remember-me cookies, mobile (api_tokens with the
 * cached vault key) and portal API tokens, MCP grants. Part 1: real helpers against real tables (scratch DB). Part 2: every handler that changes a password,
 * MFA or passkey is checked to call the helpers (so a new path cannot silently skip them).
 * Scratch DB only: DSC_SOCK DSC_DB (must contain 'scratch') [DSC_USER=root] */
$db = getenv('DSC_DB') ?: ''; if (!str_contains($db, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(1); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $db, 0, getenv('DSC_SOCK') ?: null);
$root = dirname(__DIR__);
$sql = (string) file_get_contents($root . '/db.sql');
foreach (['api_tokens', 'remember_tokens', 'user_sessions', 'mcp_oauth_grants', 'mcp_oauth_tokens', 'portal_api_tokens'] as $t) {
    mysqli_query($mysqli, "DROP TABLE IF EXISTS `$t`");
    if (!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $t . '` \(.*?\n\)[^;]*;/s', $sql, $m)) { fwrite(STDERR, "no schema for $t\n"); exit(1); }
    if (!mysqli_query($mysqli, $m[0])) { fwrite(STDERR, "create $t: " . mysqli_error($mysqli) . "\n"); exit(1); }
}
require_once $root . '/includes/security_sessions.php';
require_once $root . '/includes/user_credentials_revoke.php';
require_once $root . '/src/Mcp/OAuth/OAuthStore.php';
$fails = 0; $ok = function (bool $c, string $m) use (&$fails) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };
$count = fn (string $sql) => (int) mysqli_fetch_row(mysqli_query($mysqli, $sql))[0];
$seed = function (int $u) use ($mysqli) {
    foreach ([1, 2] as $i) {
        mysqli_query($mysqli, "INSERT INTO user_sessions SET session_user_id = $u, session_hash = '" . hash('sha256', "s$u-$i-" . microtime()) . "'");
    }
    mysqli_query($mysqli, "INSERT INTO remember_tokens SET remember_token_user_id = $u, remember_token_token = 'x$u'");
    mysqli_query($mysqli, "INSERT INTO api_tokens SET token_user_id = $u, token_hash = '" . hash('sha256', "a$u" . microtime()) . "', token_enc_master_key = 'WRAPPEDKEY'");
    mysqli_query($mysqli, "INSERT INTO portal_api_tokens SET token_user_id = $u, token_contact_id = 1, token_hash = '" . hash('sha256', "p$u" . microtime()) . "'");
    mysqli_query($mysqli, "INSERT INTO mcp_oauth_grants SET client_id = 'c', user_id = $u, scope = 's', resource = 'r', origin_code_hash = UNHEX('" . hash('sha256', 'o' . $u . microtime()) . "'), expires_at = NOW() + INTERVAL 1 DAY");
};
$live = function (int $u) use ($count) {
    return [
        'sessions' => $count("SELECT COUNT(*) FROM user_sessions WHERE session_user_id = $u AND session_revoked_at IS NULL"),
        'remember' => $count("SELECT COUNT(*) FROM remember_tokens WHERE remember_token_user_id = $u"),
        'api'      => $count("SELECT COUNT(*) FROM api_tokens WHERE token_user_id = $u"),
        'portal'   => $count("SELECT COUNT(*) FROM portal_api_tokens WHERE token_user_id = $u"),
        'mcp'      => $count("SELECT COUNT(*) FROM mcp_oauth_grants WHERE user_id = $u AND revoked_at IS NULL"),
    ];
};
// Password change: the two helpers the handlers call together
$seed(10); $seed(11);
secSessionsOnPasswordChange($mysqli, 10, null); userRevokeBearerCredentials($mysqli, 10);
$a = $live(10); $b = $live(11);
$ok($a === ['sessions' => 0, 'remember' => 0, 'api' => 0, 'portal' => 0, 'mcp' => 0], 'password change: sessions, remember-me, mobile token (+ cached vault key), portal token, MCP grant all gone');
$ok($b['sessions'] === 2 && $b['api'] === 1 && $b['mcp'] === 1, 'another user is untouched');
// Self-service keeping the current browser and the calling token
$seed(12); $keep = (int) mysqli_fetch_row(mysqli_query($mysqli, 'SELECT MIN(session_row_id) FROM user_sessions WHERE session_user_id = 12'))[0];
$keepHash = (string) mysqli_fetch_row(mysqli_query($mysqli, 'SELECT token_hash FROM api_tokens WHERE token_user_id = 12'))[0];
secSessionsOnPasswordChange($mysqli, 12, $keep); userRevokeBearerCredentials($mysqli, 12, $keepHash);
$a = $live(12); $ok($a['sessions'] === 1 && $a['api'] === 1 && $a['remember'] === 0 && $a['portal'] === 0 && $a['mcp'] === 0, 'self-service change keeps only the current browser and the calling API token');
// Sign-in-method change helper (passkey add/remove, MFA on/off, sign out everywhere, admin MFA/passkey reset)
$seed(13); $keep = (int) mysqli_fetch_row(mysqli_query($mysqli, 'SELECT MIN(session_row_id) FROM user_sessions WHERE session_user_id = 13'))[0];
$n = userRevokeOtherLogins($mysqli, 13, $keep, 'passkey_added'); $a = $live(13);
$ok($n === 1 && $a['sessions'] === 1 && $a['remember'] === 0 && $a['api'] === 0 && $a['portal'] === 0 && $a['mcp'] === 0, 'userRevokeOtherLogins keeps the acting browser, ends everything else');
$seed(14); userRevokeOtherLogins($mysqli, 14, null, 'mfa_disabled'); $a = $live(14);
$ok($a === ['sessions' => 0, 'remember' => 0, 'api' => 0, 'portal' => 0, 'mcp' => 0], 'an admin MFA reset (no browser kept) ends every login');
// Works when optional tables are absent
mysqli_query($mysqli, 'DROP TABLE portal_api_tokens'); mysqli_query($mysqli, 'DROP TABLE mcp_oauth_grants'); mysqli_query($mysqli, 'DROP TABLE mcp_oauth_tokens');
$seed2 = mysqli_query($mysqli, "INSERT INTO api_tokens SET token_user_id = 15, token_hash = '" . hash('sha256', 'z') . "'");
try { userRevokeOtherLogins($mysqli, 15, null, 'x'); $e = null; } catch (Throwable $t) { $e = $t; }
$ok($e === null && $count('SELECT COUNT(*) FROM api_tokens WHERE token_user_id = 15') === 0, 'missing portal/MCP tables are tolerated, the rest still revoked');

// Part 2: handler coverage matrix
$need = [
    ['agent/user/post/profile.php', 'secSessionsOnPasswordChange', 'agent self-service password'],
    ['agent/user/post/profile.php', "'mfa_enabled'", 'agent MFA enable'], ['agent/user/post/profile.php', "'mfa_disabled'", 'agent MFA disable'],
    ['agent/user/post/profile.php', "'passkey_removed'", 'agent passkey remove'], ['agent/user/post/profile.php', "'sign_out_everywhere'", 'sign out everywhere'],
    ['agent/user/passkey_delete.php', "'passkey_removed'", 'passkey remove (AJAX)'], ['agent/user/passkey_enroll_finish.php', "'passkey_added'", 'passkey add'],
    ['api/v1/me.php', 'userRevokeBearerCredentials', 'API /me password'],
    ['admin/post/users.php', "'mfa_disabled'", 'admin MFA reset'], ['admin/post/users.php', "'passkey_removed'", 'admin passkey remove'],
    ['admin/post/users.php', 'userRevokeBearerCredentials($mysqli, $user_id);   // mobile', 'admin password reset'],
    ['admin/post/portal_users.php', 'secSessionsOnPasswordChange', 'admin-set portal password'], ['admin/post/portal_users.php', "'mfa_disabled'", 'admin portal MFA reset'],
    ['agent/post/contact.php', 'secSessionsOnPasswordChange', 'agent-set portal password'],
    ['client/post.php', 'secSessionsOnPasswordChange', 'portal self-service password'], ['client/post.php', "'mfa_enabled'", 'portal MFA enable'], ['client/post.php', "'mfa_disabled'", 'portal MFA disable'],
    ['client/login_reset.php', 'userRevokeBearerCredentials', 'portal emailed reset'],
];
foreach ($need as [$f, $needle, $label]) { $ok(str_contains((string) file_get_contents("$root/$f"), $needle), "$label: $f calls the revoke helpers"); }
// Every UPDATE of user_password in a handler is followed (within 12 lines) by a revoke call
foreach (['agent/user/post/profile.php', 'admin/post/users.php', 'admin/post/portal_users.php', 'agent/post/contact.php', 'client/post.php', 'client/login_reset.php', 'api/v1/me.php'] as $f) {
    $lines = file("$root/$f"); 
    foreach ($lines as $i => $l) {
        if (preg_match('/UPDATE users SET[^"]*user_password\s*=/', $l) && !str_contains($l, 'user_status = 0')) {
            $blk = implode('', array_slice($lines, $i, 14));
            $ok(str_contains($blk, 'userRevokeBearerCredentials') || str_contains($blk, 'userRevokeOtherLogins') || preg_match('/\$set\b/', $l), "$f:" . ($i + 1) . ' password write is followed by a credential revoke');
        }
    }
}
exit($fails ? 1 : 0);
