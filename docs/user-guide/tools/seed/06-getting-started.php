<?php
/*
 * Demo data for the "Start here" pages (signing in, the app shell, your account), group "getting-started".
 *
 *   RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/06-getting-started.php
 *
 * Adds ONE agent login with two-step sign-in switched on, so the guide can show the MFA code screen, recovery
 * codes, active sessions and mobile devices without touching the shared logins:
 *     devon.hart@summitridge.example   Technician, password DemoPass#2026
 *     authenticator secret (fictional)    JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP  (capture/getting-started.cjs computes the code)
 * It also adds a few sign-in and activity log rows and two other "browsers" for that account. Everything is
 * guarded by natural keys, so re-running adds nothing. Depends on 00-core.sql.
 */
if (php_sapi_name() !== 'cli') { exit("Run this from the command line.\n"); }
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_file($app . '/config.php')) { fwrite(STDERR, "06-getting-started: no config.php in '$app'. Set RIVETIT_APP_DIR.\n"); exit(1); }
chdir($app . '/scripts');
require_once '../config.php';
require_once '../functions.php';
require_once '../includes/security_policy.php';
require_once '../includes/security_crypto.php';

// The app writes company-local times (settings.config_timezone); a plain NOW() here would be in the server's clock.
$tz = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_timezone FROM settings WHERE company_id = 1"))[0] ?: 'UTC';
date_default_timezone_set($tz);
mysqli_query($mysqli, "SET time_zone = '" . date('P') . "'");

const DH_EMAIL = 'devon.hart@summitridge.example';
const DH_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
const HASH = '$2y$12$W.TLNA5HWkI38uveTbtJquCC9klTULnJRB5QRCqUpB1XDQ1ugUrL6'; // DemoPass#2026, same as the other demo logins

function q(string $sql) { global $mysqli; $r = mysqli_query($mysqli, $sql); if ($r === false) { fwrite(STDERR, "06-getting-started: " . mysqli_error($mysqli) . "\n"); exit(1); } return $r; }
function one(string $sql) { $r = mysqli_fetch_row(q($sql)); return $r ? $r[0] : null; }

if (!one("SELECT user_id FROM users WHERE user_email = '" . DH_EMAIL . "'")) {
    q("INSERT INTO users SET user_name = 'Devon Hart', user_title = 'Service Technician', user_email = '" . DH_EMAIL . "', user_password = '" . mysqli_real_escape_string($mysqli, HASH) . "', user_type = 1, user_status = 1, user_role_id = 2, user_color = '#e67e22'");
}
$uid = (int) one("SELECT user_id FROM users WHERE user_email = '" . DH_EMAIL . "'");
q("INSERT INTO user_settings (user_id) SELECT $uid WHERE NOT EXISTS (SELECT 1 FROM user_settings WHERE user_id = $uid)");
q("UPDATE user_settings SET user_config_notify_types = '[\"tickets\",\"expirations\",\"training\",\"system\"]' WHERE user_id = $uid AND user_config_notify_types IS NULL");

// two-step sign-in: the secret is stored wrapped, exactly as the app does it
if (one("SELECT COALESCE(user_token,'') FROM users WHERE user_id = $uid") === '') {
    $stored = mysqli_real_escape_string($mysqli, secUserTotpStore(DH_SECRET, $uid));
    q("UPDATE users SET user_token = '$stored' WHERE user_id = $uid");
}
if ((int) one("SELECT COUNT(*) FROM user_recovery_codes WHERE code_user_id = $uid") === 0) {
    secRecoveryCodesGenerate($mysqli, $uid);
}

// other signed-in browsers (the current one is added by the real sign-in)
$sessions = [
    ['seed-session-firefox-windows', '10.20.4.52', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', 3, 90],
    ['seed-session-safari-mac', '10.20.4.71', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15', 9, 600],
];
foreach ($sessions as [$key, $ip, $ua, $days, $mins]) {
    $h = hash('sha256', $key . $uid);
    q("INSERT INTO user_sessions (session_user_id, session_hash, session_ip, session_user_agent, session_created_at, session_last_seen_at)
       SELECT $uid, '$h', '$ip', '" . mysqli_real_escape_string($mysqli, $ua) . "', NOW() - INTERVAL $days DAY, NOW() - INTERVAL $mins MINUTE
       WHERE NOT EXISTS (SELECT 1 FROM user_sessions WHERE session_hash = '$h')");
}

// mobile app devices (fictional tokens)
$devices = [['Devon\'s iPhone', 'seed-mobile-token-iphone', 'demo-push-token-not-real', 2], ['Devon\'s iPad', 'seed-mobile-token-ipad', null, 20]];
foreach ($devices as [$name, $key, $fcm, $days]) {
    $h = hash('sha256', $key);
    $f = $fcm === null ? 'NULL' : "'" . $fcm . "'";
    q("INSERT INTO api_tokens (token_user_id, token_name, token_hash, token_fcm_token, token_last_used_at, token_created_at)
       SELECT $uid, '" . mysqli_real_escape_string($mysqli, $name) . "', '$h', $f, NOW() - INTERVAL $days DAY, NOW() - INTERVAL 40 DAY
       WHERE NOT EXISTS (SELECT 1 FROM api_tokens WHERE token_hash = '$h')");
}

// sign-in history and recent activity for the Activity page
$uas = [
    'win' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
    'mac' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15',
    'iph' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
];
$logins = [['win', '10.20.4.52', 20], ['win', '10.20.4.52', 1500], ['mac', '10.20.4.71', 2900], ['iph', '10.30.8.14', 4400], ['win', '10.20.4.52', 7200]];
foreach ($logins as $i => [$ua, $ip, $mins]) {
    $desc = "Devon Hart successfully logged in with MFA (history $i)";
    q("INSERT INTO logs (log_type, log_action, log_description, log_ip, log_user_agent, log_created_at, log_user_id)
       SELECT 'Login', 'Success', '$desc', '$ip', '" . mysqli_real_escape_string($mysqli, $uas[$ua]) . "', NOW() - INTERVAL $mins MINUTE, $uid
       WHERE NOT EXISTS (SELECT 1 FROM logs WHERE log_description = '$desc')");
}
$acts = [['Ticket', 'Reply', 'Devon Hart replied to a ticket about the badge printer', 45],
         ['Asset', 'Edit', 'Devon Hart edited the asset Dock Scanner 02', 130],
         ['Knowledge Base', 'Create', 'Devon Hart created the article How to reset a scanner', 400],
         ['Ticket', 'Edit', 'Devon Hart changed the status of a ticket to Resolved', 1400],
         ['User Account', 'Edit', 'Devon Hart updated their calendar color', 3000]];
foreach ($acts as [$t, $a, $d, $mins]) {
    $dd = mysqli_real_escape_string($mysqli, $d);
    q("INSERT INTO logs (log_type, log_action, log_description, log_ip, log_user_agent, log_created_at, log_user_id)
       SELECT '$t', '$a', '$dd', '10.20.4.52', '" . mysqli_real_escape_string($mysqli, $uas['win']) . "', NOW() - INTERVAL $mins MINUTE, $uid
       WHERE NOT EXISTS (SELECT 1 FROM logs WHERE log_description = '$dd')");
}
echo "06-getting-started: ok (Devon Hart, user $uid)\n";
