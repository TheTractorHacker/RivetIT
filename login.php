<?php

// Unified login (Agent + Client) using one email & password

$csp_nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$csp_nonce' https://static.cloudflareinsights.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https://*.foleyit.com; connect-src 'self' https://cloudflareinsights.com");
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: strict-origin-when-cross-origin");

if (!file_exists('config.php')) {
    header("Location: /setup");
    exit();
}

require_once "config.php";
require_once "functions.php";
require_once "plugins/totp/totp.php";
require_once "includes/security_crypto.php";
require_once "includes/security_policy.php";
require_once "includes/security_sessions.php";

if (session_status() === PHP_SESSION_NONE) {
    // HttpOnly, Secure on HTTPS, strict mode, SameSite=Lax; cookie lifetime = the absolute session lifetime.
    secSessionIniApply($mysqli ?? null, ($config_https_only || !isset($config_https_only)));

    session_start();
}

if (!isset($config_enable_setup) || $config_enable_setup == 1) {
    header("Location: /setup");
    exit();
}

if (
    $config_https_only
    && (!isset($_SERVER['HTTPS']) || $_SERVER['HTTPS'] !== 'on')
    && (!isset($_SERVER['HTTP_X_FORWARDED_PROTO']) || $_SERVER['HTTP_X_FORWARDED_PROTO'] !== 'https')
) {
    echo "Login is restricted as " . htmlspecialchars(APP_NAME) . " defaults to HTTPS-only for enhanced security. To login using HTTP, modify the config.php file by setting config_https_only to false. However, this is strongly discouraged, especially when accessing from potentially unsafe networks like the internet.";
    exit;
}

require_once "includes/inc_set_timezone.php";

$session_ip = sanitizeInput(getIP());
$session_user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT'] ?? '');

// IMPORTANT (Option B support): ensure this exists in this scope so logAction() can use it
$session_user_id = intval($_SESSION['user_id'] ?? 0);

require_once __DIR__ . '/includes/redis_guards.php';
$login_log_floor = rivetLogsFloorIdSince($mysqli, 600);   // IT-RT3: the rows of the last ten minutes, found by time on the primary key (this count used to scan the whole table)
$failed_login_count = rivetLoginAddressFailures($mysqli, (string) $session_ip, $login_log_floor, 600);   // IT-RT5: per address bucket (an IPv6 /64), on the company clock

// IT-RT8: the address lockout never blocks a GET (the page stays reachable, so a host sharing the /64 or the NAT cannot make the form unreachable for everybody) and
// lets a POST through for an e-mail this address has signed in to before; the per-pair, per-address and per-account limits of rivetLoginThrottle() still apply to that POST.
// IT-RT9: that relief is rivetLoginAddressRelief(): a budget per address bucket for the lookups, a database-counted ceiling per (account, address), and it reads the
// e-mail of the second-factor and role steps from their pending session (they post no e-mail).
// IT-RT9: two tiers. One ADDRESS (a /128, or an IPv4 address) is blocked at 15 failures in 10 minutes; its whole /64 only at 60: one host of a shared /64 used to lock all of its
// neighbours out with 15 failures, and a guesser rotating addresses inside its /64 is still stopped (and by the per-account budgets).
$failed_login_exact = $failed_login_count >= 15 ? rivetLoginAddressFailures($mysqli, (string) $session_ip, $login_log_floor, 600, true) : 0;
$login_addr_blocked = ($failed_login_exact >= 15 || $failed_login_count >= 60) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($login_addr_blocked) {
    // IT-RT9: the e-mail of this POST, RAW (an apostrophe is part of it): the password step posts it, the second-factor and role steps carry it in their pending session
    $typed_for_recog = trim((string) ($_POST['email'] ?? ''));
    if ($typed_for_recog === '') {
        $typed_for_recog = trim((string) ($_SESSION['pending_mfa_login']['email'] ?? $_SESSION['pending_dual_login']['email'] ?? ''));
    }
    if ($typed_for_recog === '' && !empty($_SESSION['pending_portal_mfa']['user_id'])) {
        $pm_rec = mysqli_fetch_row(mysqli_query($mysqli, 'SELECT user_email FROM users WHERE user_id = ' . intval($_SESSION['pending_portal_mfa']['user_id'])));
        $typed_for_recog = (string) ($pm_rec[0] ?? '');
    }
    if (rivetLoginAddressRelief($mysqli, strtolower($typed_for_recog), (string) $session_ip)) {
        $login_addr_blocked = false;
    }
}
if ($login_addr_blocked) {
    // Make sure global session_user_id is not required here (will be 0 anyway)
    // IT-RT3: one 'Blocked' row per address per ten minutes. Every GET of this page from a blocked address used to write a log row and an audit event
    // (1000 rows in 7 s), which let anyone fill the log table with noise and push real failures out of every row-bounded counter.
    // IT-RT5: through rivetLogRoom, so the one row is per /64 (not per exact address) and the rows of all addresses together have a ceiling.
    // IT-RT12: the row text is passed as the dedupe description, so the refused repeats are counted into this row ("at least N refused in this window"); the per-bucket cap of
    // rivetLogRoom (one row per /64 per window) still decides whether a row is written at all
    $login_blk_desc = "$session_ip was blocked access to login due to IP lockout";
    if (rivetLogRoom($mysqli, 'Login', 'Blocked', (string) $session_ip, 1, 600, $login_blk_desc)) {
        logAction("Login", "Blocked", $login_blk_desc);
        \ITFlow\Audit\AuditService::record('auth.login_blocked', null, 'user', null, 'blocked', "$session_ip blocked after repeated failed logins");
    }
    header("HTTP/1.1 429 Too Many Requests");
    exit("<h2>$config_app_name</h2>Your IP address has been blocked due to repeated failed login attempts. Please try again later. <br><br>This action has been logged.");
}

// Settings
$sql_settings = mysqli_query($mysqli, "
    SELECT settings.*, companies.company_name, companies.company_logo
    FROM settings
    LEFT JOIN companies ON settings.company_id = companies.company_id
    WHERE settings.company_id = 1
");
$row = mysqli_fetch_assoc($sql_settings);
secLazyRewrapSettings($mysqli, $row ?: []);

$company_name          = $row['company_name'];
$company_logo          = $row['company_logo'];
$config_start_page     = nullable_htmlentities($row['config_start_page']);
$config_login_message  = nullable_htmlentities($row['config_login_message']);

$config_smtp_provider   = $row['config_smtp_provider'];
$config_smtp_host       = $row['config_smtp_host'];
$config_smtp_port       = intval($row['config_smtp_port']);
$config_smtp_encryption = $row['config_smtp_encryption'];
$config_smtp_username   = $row['config_smtp_username'];
$config_smtp_password   = decryptSetting($row['config_smtp_password'] ?? '');
$config_mail_from_email = sanitizeInput($row['config_mail_from_email']);
$config_mail_from_name  = sanitizeInput($row['config_mail_from_name']);

$config_client_portal_enable     = intval($row['config_client_portal_enable']);
$login_training_enabled          = intval($row['config_module_enable_training'] ?? 0) === 1;
$config_login_remember_me_expire = max(30, intval($row['config_login_remember_me_expire']));

$config_login_key_required = $row['config_login_key_required'];
$config_login_key_secret   = decryptSetting((string) ($row['config_login_key_secret'] ?? ''));

// IT-RT-IT-AUTH-8: a valid post-sign-out pass cookie (post/logout.php) counts as the key having been presented, without it being in the URL.
if ($config_login_key_required && !isset($_GET['key']) && !empty($_COOKIE['rivet_lk'])) {
    require_once __DIR__ . '/includes/security_policy.php';
    if (secLoginKeyPassValid((string) $config_login_key_secret, (string) $_COOKIE['rivet_lk'])) {
        $_GET['key'] = (string) $config_login_key_secret;   // IT-RT2-AUTH-8: the pass has a fixed lifetime; it is not re-issued here (it used to slide forever)
    }
}

$azure_client_id = $row['config_azure_client_id'] ?? null;
$oidc_enabled = intval($row['config_oidc_enabled'] ?? 0) === 1
    && !empty($row['config_oidc_issuer']) && !empty($row['config_oidc_client_id'])
    && !empty($row['config_oidc_client_secret']);
$odoo_sso_row = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT enabled, sso_enabled, sso_client_id, sso_secret_enc, sso_company_id
     FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1")) ?: [];
$odoo_sso_enabled = (int) ($odoo_sso_row['enabled'] ?? 0) === 1
    && (int) ($odoo_sso_row['sso_enabled'] ?? 0) === 1
    && !empty($odoo_sso_row['sso_client_id']) && !empty($odoo_sso_row['sso_secret_enc'])
    && (int) ($odoo_sso_row['sso_company_id'] ?? 0) > 0;

$config_theme = nullable_htmlentities($row['config_theme'] ?? 'teal');

// Map AdminLTE theme name → RGB for the login-page gradient
$_theme_rgb_map = [
    'teal'      => '13, 148, 136',
    'primary'   => '0, 123, 255',
    'lightblue' => '60, 141, 188',
    'blue'      => '0, 123, 255',
    'green'     => '40, 167, 69',
    'cyan'      => '23, 162, 184',
    'yellow'    => '255, 193, 7',
    'red'       => '220, 53, 69',
    'orange'    => '253, 126, 20',
    'purple'    => '111, 66, 193',
    'indigo'    => '102, 16, 242',
    'pink'      => '232, 62, 140',
    'black'     => '52, 58, 64',
    'gray-dark' => '52, 58, 64',
    'gray'      => '108, 117, 125',
];
$_login_accent_rgb = $_theme_rgb_map[$config_theme] ?? '13, 148, 136';

// Custom accent hex / card radius from Admin > Appearance: same rule as the agent shell, portal and kiosk.
require_once "includes/theme_accent.php";
$_login_accent_hex = itflow_theme_accent_hex($config_theme, $row['config_theme_accent_custom'] ?? null);
if ($_login_accent_hex !== '') {
    $_login_accent_rgb = hexdec(substr($_login_accent_hex, 1, 2)) . ', ' . hexdec(substr($_login_accent_hex, 3, 2)) . ', ' . hexdec(substr($_login_accent_hex, 5, 2));
}
$_login_mix = static function (string $rgb, float $k): string {
    $c = array_map('intval', explode(',', $rgb));
    return implode(', ', array_map(static fn($v) => (int) round($v * $k), $c));
};
$_login_btn_rgb = $_login_mix($_login_accent_rgb, .72);
$_login_btn_hover_rgb = $_login_mix($_login_accent_rgb, .6);
// Backing behind the company logo so a dark logo stays visible on the dark backdrop: white by default,
// 'none' = no backing, otherwise a validated #RRGGBB from Admin > Appearance.
$_login_logo_bg = itflow_logo_bg($row['config_login_logo_bg'] ?? null);
$_login_theme_css = itflow_theme_accent_css($_login_accent_hex, (string) ($row['config_theme_card_radius'] ?? ''));

$response         = null;
$login_notice_html = '';
if (!empty($_SESSION['login_notice'])) {
    // why the previous session ended (idle timeout, maximum length, signed out elsewhere); kept apart from $response, which gates sign-in
    $login_notice_html = "<div class='alert alert-info'>" . htmlspecialchars((string) $_SESSION['login_notice'], ENT_QUOTES) . "</div>";
    unset($_SESSION['login_notice']);
}
$token_field      = null;
$show_role_choice = false;
$show_portal_mfa_form = false;

$email    = '';
$password = ''; // only ever used in the initial POST request

// Helpers
function pendingExpired($sess, $ttl_seconds = 120) {
    return !$sess || empty($sess['created']) || (time() - intval($sess['created']) > $ttl_seconds);
}

// Finishes a department (portal) login once the password - and the authenticator code, when the
// account has 2FA - have been verified. Sets the portal session, logs it and redirects.
function portalCompleteLogin(int $user_id, int $client_id, int $contact_id, string $user_email, string $portal_role, bool $needs_mfa_enrollment, string $extended_log = ''): void {
    global $session_user_id, $login_training_enabled;

    $_SESSION['client_logged_in'] = true;
    $_SESSION['client_id']        = $client_id;
    $_SESSION['user_id']          = $user_id;
    $_SESSION['user_type']        = 2;
    $_SESSION['contact_id']       = $contact_id;
    $_SESSION['login_method']     = "local";
    // When and how this portal sign-in happened: the SSO provider (oidc/authorize.php) asks for a fresh sign-in once it is older than its configured age, and reports amr.
    $_SESSION['portal_auth_time'] = time();
    $_SESSION['portal_amr']       = str_contains($extended_log, 'MFA') ? 'pwd,otp,mfa' : 'pwd';

    // IT-DS-twin-R31: start THIS sign-in's idle/absolute clocks and Active-sessions row. session_regenerate_id() keeps $_SESSION, so the
    // clocks of whoever used this browser before (still in the session) would otherwise sign the new person out on their first request.
    unset($_SESSION['sec_row'], $_SESSION['sec_seen_db']);
    $_SESSION['sec_created'] = time();
    $_SESSION['sec_last']    = time();

    // Keep consistent with agent flow (helps any shared session checks)
    $_SESSION['logged']     = true;
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = randomString(32);

    // Option B: set session_user_id BEFORE logAction()
    $session_user_id = $user_id;
    logAction("Department Login", "Success", "Department contact $user_email successfully logged in locally$extended_log", $client_id, $user_id);

    // Clear any pending sessions (avoid stale dual-role/MFA state)
    unset($_SESSION['pending_dual_login']);
    unset($_SESSION['pending_mfa_login']);
    unset($_SESSION['pending_portal_mfa']);

    if ($needs_mfa_enrollment) {
        // Admin required 2FA for this login: it must enroll before anything else (client/includes/check_login.php).
        $portal_landing = "client/profile.php";
    } elseif ($portal_role !== 'none' && $login_training_enabled) {
        // Supervisors and managers (set in Admin > Users > Department logins) land on their team's training.
        $portal_landing = "client/training.php";
    } else {
        $portal_landing = "client/index.php";
    }
    header("Location: $portal_landing");
    exit();
}

// -----------------------------------
// DEPARTMENT LOGIN: 2FA CODE SUBMIT
// -----------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['portal_mfa_login'])) {

    $posted_token = $_POST['pending_portal_mfa_token'] ?? '';
    $sess = $_SESSION['pending_portal_mfa'] ?? null;

    if (pendingExpired($sess, 300) || empty($posted_token) || empty($sess['token']) || !hash_equals($sess['token'], (string) $posted_token)) {
        unset($_SESSION['pending_portal_mfa']);
        header("HTTP/1.1 401 Unauthorized");
        $response = "
          <div class='alert alert-danger'>
            Your 2FA session expired. Please sign in again.
          </div>";
    } else {
        $pm_user_id = intval($sess['user_id']);
        $pm_row = mysqli_fetch_assoc(mysqli_query($mysqli, "
            SELECT users.user_id, users.user_email, users.user_token, user_settings.user_config_force_mfa,
                   contacts.contact_id, contacts.contact_client_id, contacts.contact_portal_role
            FROM users
            LEFT JOIN user_settings ON users.user_id = user_settings.user_id
            INNER JOIN contacts     ON users.user_id = contacts.contact_user_id
            INNER JOIN clients      ON contacts.contact_client_id = clients.client_id
            WHERE users.user_id = $pm_user_id
              AND users.user_type = 2
              AND users.user_status = 1
              AND users.user_archived_at IS NULL
              AND users.user_auth_method = 'local'
              AND clients.client_archived_at IS NULL
            LIMIT 1
        "));

        $pm_code = trim((string) ($_POST['current_code'] ?? ''));

        // IT-RT-IT-AUTH-10: a fresh password POST makes fresh pending state, so the 5 attempts per pending session alone allowed about 50 guesses per
        // 5 minutes. Same per-account and per-address throttle as the agent MFA step, under a key of its own ('pmfa:') so the two lockouts stay separate.
        $pm_wait = 0;
        if ($pm_row && $pm_code !== '') {
            require_once __DIR__ . '/includes/redis_guards.php';
            // IT-RT3: count/verify/record one request at a time per account (same reason as the agent MFA step)
            // IT-RT4: cheap refusal first without the lock, then the lock shared with the API second-factor step (rivetWebMfaGate)
            $pm_busy = false;
            $pm_wait = rivetWebMfaGate($mysqli, 'pmfa:' . (string) $pm_row['user_email'], (int) $pm_row['user_id'], (string) getIP(), $pm_busy);
        }

        if ($pm_wait > 0) {
            header("HTTP/1.1 429 Too Many Requests");
            header("Retry-After: $pm_wait");
            $pm_thr_desc = "Too many department MFA attempts for " . $pm_row['user_email'];   // IT-RT9: raw (logAction escapes once)
            if (!$pm_busy && rivetLogRoomWide('Login', 'Throttled', $pm_thr_desc, 'Department MFA lock: further refused attempts in this window are not logged one by one (first row per account, then this summary)')) {   // IT-RT11: one row per account + one summary per window, not one per attacker address
                logAction("Login", "Throttled", $pm_thr_desc);
            }
            // IT-RT5: a busy lock (another code check for the same account is running) is not a throttle: say so, the person can retry at once
            $response = "
              <div class='alert alert-" . ($pm_busy ? 'warning' : 'danger') . "'>
                " . ($pm_busy ? 'The server is busy. Please try again in a moment.' : 'Too many attempts. Please wait a few minutes and try again.') . "
              </div>";
            $show_portal_mfa_form = true;
            // IT-RT2: the pending state must outlive the wait, or the form shown here is dead when the person comes back. Anchored to the end of the wait
            // (it can only move with the throttle's own clock, so repeated hits do not extend it).
            $_SESSION['pending_portal_mfa']['created'] = time() + $pm_wait;
        } elseif (!$pm_row || $config_client_portal_enable != 1 || empty($pm_row['user_token'])) {
            unset($_SESSION['pending_portal_mfa']);
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Incorrect username or password.
              </div>";
        } elseif (strlen($pm_code) === 6 && ctype_digit($pm_code) && secUserTotpSecret($pm_row['user_token'], $pm_user_id) !== '' && TokenAuth6238::verifyOnce(secUserTotpSecret($pm_row['user_token'], $pm_user_id), $pm_code)) {
            portalCompleteLogin(
                $pm_user_id,
                intval($pm_row['contact_client_id']),
                intval($pm_row['contact_id']),
                sanitizeInput($pm_row['user_email']),
                (string) ($pm_row['contact_portal_role'] ?? 'none'),
                false,
                ' with MFA'
            );
        } else {
            $session_user_id = $pm_user_id;
            logAction("Login", "MFA Failed", $pm_row['user_email'] . " failed department 2FA", intval($pm_row['contact_client_id']), $pm_user_id);
            $_SESSION['pending_portal_mfa']['attempts'] = intval($sess['attempts'] ?? 0) + 1;
            header("HTTP/1.1 401 Unauthorized");
            if ($_SESSION['pending_portal_mfa']['attempts'] >= 5) {
                unset($_SESSION['pending_portal_mfa']);
                $response = "
                  <div class='alert alert-danger'>
                    Too many incorrect codes. Please sign in again.
                  </div>";
            } else {
                $_SESSION['pending_portal_mfa']['created'] = time();
                $show_portal_mfa_form = true;
                $response = "
                  <div class='alert alert-danger'>
                    Please enter a valid 2FA code.
                  </div>";
            }
        }
    }
}

// POST handling
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['login']) || isset($_POST['role_choice']) || isset($_POST['mfa_login']))) {

    $role_choice = $_POST['role_choice'] ?? null;

    $is_login_step = isset($_POST['login']);
    $is_role_step  = isset($_POST['role_choice']) && !$is_login_step && !isset($_POST['mfa_login']);
    $is_mfa_step   = isset($_POST['mfa_login']);

    // -----------------------------------
    // STEP 2: ROLE CHOICE (no email/pass)
    // -----------------------------------
    if ($is_role_step) {

        $posted_token = $_POST['pending_login_token'] ?? '';
        $sess = $_SESSION['pending_dual_login'] ?? null;

        if (pendingExpired($sess) || empty($posted_token) || empty($sess['token']) || !hash_equals($sess['token'], $posted_token)) {
            unset($_SESSION['pending_dual_login']);
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Your login session expired. Please sign in again.
              </div>";
        } else {
            $email_raw = trim((string) ($sess['email'] ?? ''));   // IT-RT9: the RAW address is what the throttles and counters see; SQL gets the escaped form
            $email = sanitizeInput($email_raw);
        }
    }

    // -----------------------------------
    // STEP 3: MFA SUBMIT (no email/pass)
    // -----------------------------------
    if ($is_mfa_step && empty($response)) {

        $posted_token = $_POST['pending_mfa_token'] ?? '';
        $sess = $_SESSION['pending_mfa_login'] ?? null;

        if (pendingExpired($sess) || empty($posted_token) || empty($sess['token']) || !hash_equals($sess['token'], $posted_token)) {
            unset($_SESSION['pending_mfa_login']);
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Your MFA session expired. Please sign in again.
              </div>";
        } else {
            $email_raw = trim((string) ($sess['email'] ?? ''));
            $email = sanitizeInput($email_raw);
            $role_choice = 'agent';
        }
    }

    // -----------------------------------
    // STEP 1: INITIAL CREDENTIALS
    // -----------------------------------
    if ($is_login_step && empty($response)) {
        $email    = sanitizeInput($_POST['email'] ?? '');
        $email_raw = trim(strip_tags((string) ($_POST['email'] ?? '')));   // IT-RT9: the same value without the SQL escape: every throttle, counter and failure row uses this one
        $password = $_POST['password'] ?? '';

        // IT-RT8: the RAW address is validated (sanitizeInput() puts a backslash before an apostrophe, which made every o'brien@... address invalid)
        if (empty($email) || empty($password) || !filter_var(trim((string) ($_POST['email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
            header("HTTP/1.1 401 Unauthorized");
            $response = "
              <div class='alert alert-danger'>
                Incorrect username or password.
              </div>";
        } else {
            // Password-guessing throttle (Redis through RivetCore; open if Redis is unavailable).
            require_once __DIR__ . '/includes/redis_guards.php';
            // IT-RT4: a keyless attempt (login key required, key not presented) is charged to its address only, never to the account
            $keyless_attempt = $config_login_key_required
                && ((string) $config_login_key_secret === '' || !isset($_GET['key']) || !hash_equals((string) $config_login_key_secret, (string) $_GET['key']));
            // IT-RT5: the key only applies to agents. A department contact's password IS verified without it, so a keyless attempt for an e-mail that is not an
            // agent keeps the full path (the account-wide bucket is charged). The lookup runs for every keyless attempt, whatever the name, so the work is the same.
            if ($keyless_attempt) {
                $kl_email = mysqli_real_escape_string($mysqli, strtolower($email_raw));
                $kl_agent = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM users WHERE user_email = '$kl_email' AND user_type = 1 LIMIT 1"));
                $keyless_attempt = (bool) $kl_agent;
            }
            $login_wait = rivetLoginThrottle($email_raw, (string) getIP(), $keyless_attempt);
            if ($login_wait > 0) {
                header("HTTP/1.1 429 Too Many Requests");
                header("Retry-After: $login_wait");
                // IT-RT4: one row per (address, account) per window, at most 10 per address (a refused POST used to write a row every time)
                if (rivetLogRoom($mysqli, 'Login', 'Throttled', (string) $session_ip, 10, 300, "Too many sign-in attempts for $email_raw", 400, 'Too many sign-in attempts for %')) {
                    logAction("Login", "Throttled", "Too many sign-in attempts for $email_raw");
                }
                $response = "
                  <div class='alert alert-danger'>
                    Too many sign-in attempts. Please wait a few minutes and try again.
                  </div>";
            }
        }
    }

    // Continue only if no response error
    if (empty($response)) {

        // Query all possible matches for that email
        $sql = mysqli_query($mysqli, "
            SELECT users.*,
                   user_settings.*,
                   contacts.*,
                   clients.*,
                   users.user_id AS user_id
            FROM users
            LEFT JOIN user_settings ON users.user_id = user_settings.user_id
            LEFT JOIN contacts       ON users.user_id = contacts.contact_user_id
            LEFT JOIN clients        ON contacts.contact_client_id = clients.client_id
            WHERE user_email = '$email'
              AND user_archived_at IS NULL
              AND user_status = 1
              AND (
                    user_type = 1
                    OR (user_type = 2 AND client_archived_at IS NULL)
                  )
        ");

        $agentRow  = null;
        $clientRow = null;

        // Step 1: verify password. Step 2/3: use stored allowed ids.
        $allowed_agent_id  = null;
        $allowed_client_id = null;

        if ($is_role_step) {
            $sess = $_SESSION['pending_dual_login'] ?? null;
            $allowed_agent_id  = isset($sess['agent_user_id']) ? intval($sess['agent_user_id']) : null;
            $allowed_client_id = isset($sess['client_user_id']) ? intval($sess['client_user_id']) : null;
        }

        if ($is_mfa_step) {
            $sess = $_SESSION['pending_mfa_login'] ?? null;
            $allowed_agent_id = isset($sess['agent_user_id']) ? intval($sess['agent_user_id']) : null;
        }

        // An unknown e-mail must cost the same as a known one (IT-DS-146): one dummy hash + verify when nothing matched.
        if ($is_login_step && mysqli_num_rows($sql) === 0) {
            secDummyPasswordVerify($password);   // fixed precomputed hash (IR31): never hash on the request path
        }

        $failed_account_id = 0;   // IT-RT2: an existing account that this password attempt failed against (its failure row carries the id, for the per-account counter)
        while ($r = mysqli_fetch_assoc($sql)) {

            $ut = intval($r['user_type']);

            if ($is_login_step) {
                // The hidden-login key is checked BEFORE any agent password is verified, so without it a correct password looks
                // exactly like a wrong one and this page is not a password oracle (IT-DS-147).
                if ($ut === 1 && $config_login_key_required
                    && ((string) $config_login_key_secret === '' || !isset($_GET['key']) || !hash_equals((string) $config_login_key_secret, (string) $_GET['key']))) {
                    secDummyPasswordVerify($password);   // fixed precomputed hash (IR31): never hash on the request path
                    // IT-RT3: no account id on a keyless attempt: the key was never presented, so the attempt is not a guess at this account's password and
                    // must not count toward its per-account ceiling (a keyless flood locked key-holding users out of the mobile app).
                    continue;
                }
                // Only Step 1 checks password
                if (!password_verify($password, $r['user_password'])) {
                    $failed_account_id = $failed_account_id ?: intval($r['user_id']);
                    continue;
                }
                // Staff hashes move to Argon2id (and stronger parameters) on the first successful sign-in after the change.
                // IT-RT2-AUTH-6: portal (user_type 2) hashes too, so the old bcrypt rows stop being a timing oracle for which contacts exist.
                if ($ut === 1 || $ut === 2) {
                    secPasswordRehashIfNeeded($mysqli, intval($r['user_id']), $password, (string) $r['user_password']);
                }
            } else {
                // Step 2/3: restrict to ids we previously verified
                if ($ut === 1 && $allowed_agent_id !== null && intval($r['user_id']) !== $allowed_agent_id) {
                    continue;
                }
                if ($ut === 2 && $allowed_client_id !== null && intval($r['user_id']) !== $allowed_client_id) {
                    continue;
                }
            }

            if ($ut === 1 && $agentRow === null) {
                $agentRow = $r;
            }
            if ($ut === 2 && $clientRow === null) {
                $clientRow = $r;
            }
        }

        if ($agentRow === null && $clientRow === null) {
            header("HTTP/1.1 401 Unauthorized");

            // Option B not possible here (we don't know user_id reliably)
            $session_user_id = $failed_account_id;   // 0 when the e-mail matches no account
            logAction("Login", "Failed", "Failed login attempt using " . ($email_raw ?? $email), 0, 0);   // IT-RT9: raw (logAction escapes once); the typed-name counter matches this text
            \ITFlow\Audit\AuditService::record('auth.login_failed', null, 'user', null, 'failed', "Failed login attempt using " . ($email_raw ?? $email));

            $response = "
              <div class='alert alert-danger'>
                Incorrect username or password.
              </div>";
        } else {

            $selectedRow  = null;
            $selectedType = null; // 1 agent, 2 client

            // Dual role
            if ($agentRow !== null && $clientRow !== null) {

                if ($role_choice === 'agent') {
                    $selectedRow  = $agentRow;
                    $selectedType = 1;
                } elseif ($role_choice === 'client') {
                    $selectedRow  = $clientRow;
                    $selectedType = 2;
                } else {
                    // Show role choice screen
                    $show_role_choice = true;

                    // If this is the first time (Step 1), we need to stash allowed ids and (optional) decrypted agent encryption key
                    // WITHOUT storing password.
                    if ($is_login_step) {

                        $pending_token = bin2hex(random_bytes(32));

                        // If agent has user-specific encryption ciphertext, decrypt it NOW while password is present.
                        $agent_master_key = null;
                        $agent_cipher = $agentRow['user_specific_encryption_ciphertext'] ?? null;
                        if (!empty($agent_cipher)) {
                            $agent_master_key = vaultLoginMasterKey($mysqli, intval($agentRow['user_id']), $agent_cipher, $password);
                        }

                        $_SESSION['pending_dual_login'] = [
                            'email'            => $email_raw ?? $email,   // IT-RT9: raw; it is escaped once where it is read
                            'agent_user_id'    => intval($agentRow['user_id']),
                            'client_user_id'   => intval($clientRow['user_id']),
                            'agent_master_key' => $agent_master_key, // may be null
                            'token'            => $pending_token,
                            'created'          => time()
                        ];
                    }
                }

            } else {
                // Single role
                if ($agentRow !== null) {
                    $selectedRow  = $agentRow;
                    $selectedType = 1;
                } else {
                    $selectedRow  = $clientRow;
                    $selectedType = 2;
                }
            }

            // Proceed if selected
            if ($selectedRow !== null && $selectedType !== null) {

                // Cache pending sessions BEFORE unsetting anything (needed for role->MFA and MFA success)
                $pending_dual = $_SESSION['pending_dual_login'] ?? null;
                $pending_mfa  = $_SESSION['pending_mfa_login'] ?? null;

                // NOTE: do NOT unset pending_dual_login here anymore; we may still need agent_master_key for MFA or role-step agent login

                $user_id    = intval($selectedRow['user_id']);
                $user_email = sanitizeInput($selectedRow['user_email']);

                // =========================
                // AGENT FLOW
                // =========================
                if ($selectedType === 1) {

                    if ($config_login_key_required) {
                        if ((string) $config_login_key_secret === "" || !isset($_GET["key"]) || !hash_equals((string) $config_login_key_secret, (string) $_GET['key'])) {
                            redirect();
                        }
                    }

                    $user_name                  = sanitizeInput($selectedRow['user_name']);
                    $token                      = secUserTotpSecret($selectedRow['user_token'] ?? null, $user_id);   // wrapped or legacy plaintext
                    $force_mfa                  = intval($selectedRow['user_config_force_mfa']);
                    $user_encryption_ciphertext = $selectedRow['user_specific_encryption_ciphertext'];

                    $current_code = 0;
                    if (isset($_POST['current_code'])) {
                        $current_code = intval($_POST['current_code']);
                    }

                    $mfa_is_complete = false;
                    $extended_log    = '';

                    // IT-DS-113: 2FA is on when a seed is STORED. A seed that cannot be read (key file unreadable, a rotation that dropped the
                    // old key) decrypts to '' and must not become "no 2FA configured": refuse the sign-in (same as api/v1/auth.php).
                    if (empty($token) && (string) ($selectedRow['user_token'] ?? '') !== '') {
                        logAction("Login", "Failed", "$user_name could not sign in: the stored 2FA seed cannot be read", 0, $user_id);
                        unset($_SESSION['pending_mfa_login'], $_SESSION['pending_dual_login']);
                        $_SESSION['alert_type']    = 'danger';
                        $_SESSION['alert_message'] = 'Two-factor authentication is unavailable for this account. Contact an administrator.';
                        redirect();
                    }
                    if (empty($token)) {
                        $mfa_is_complete = true; // no MFA configured
                    }

                    // remember-me cookie allows bypass - but never for an administrator or a user with vault access, unless
                    // the "allow remember-me to skip MFA" setting is on (Admin > Settings > Security)
                    if (isset($_COOKIE['rememberme']) && secRememberMeMaySkipMfa($mysqli, $user_id)) {
                        $remember_tokens = mysqli_query($mysqli, "
                            SELECT remember_token_token
                            FROM remember_tokens
                            WHERE remember_token_user_id = $user_id
                              AND remember_token_created_at > (NOW() - INTERVAL $config_login_remember_me_expire DAY)
                        ");
                        while ($remember_row = mysqli_fetch_assoc($remember_tokens)) {
                            if (hash_equals($remember_row['remember_token_token'], hash('sha256', $_COOKIE['rememberme']))) {
                                $mfa_is_complete = true;
                                $extended_log    = 'with 2FA remember-me cookie';
                                break;
                            }
                        }
                    }

                    // Per-account throttle on MFA code / recovery code guesses (same Redis throttle as the
                    // password step above) - the password step's rivetLoginThrottle() call does not run
                    // again here, so without this an attacker who already has a session token from the
                    // role-choice/password step could brute-force the 6-digit code with no per-account limit
                    // (only the IP-wide 15-per-10-min lockout at the top of this file would eventually catch it).
                    $mfa_throttled = false;
                    if ($is_mfa_step && (!empty($current_code) || trim((string) ($_POST['recovery_code'] ?? '')) !== '')) {
                        require_once __DIR__ . '/includes/redis_guards.php';
                        // IT-RT3: count, verify and record one request at a time per account. With Redis down the only account budget is the count
                        // of failure rows, and 30 parallel guesses all read the same count before any of them wrote a row (14 codes checked
                        // against a budget of 10). A TOTP check is cheap, so the lock is held to the end of the request.
                        // IT-RT4: the cheap refusal runs WITHOUT the lock and the lock is shared with the API step (rivetWebMfaGate); a busy lock answers
                        // "retry in a moment" with a 1 s Retry-After and is not logged as Throttled.
                        $mfa_busy = false;
                        $mfa_wait = rivetWebMfaGate($mysqli, 'mfa:' . (string) $selectedRow['user_email'], (int) $user_id, (string) getIP(), $mfa_busy);
                        if ($mfa_wait > 0) {
                            $mfa_throttled = true;
                            header("HTTP/1.1 429 Too Many Requests");
                            header("Retry-After: $mfa_wait");
                            if (!$mfa_busy && rivetLogRoomWide('Login', 'Throttled', "Too many MFA attempts for " . $selectedRow['user_email'], 'MFA lock: further refused attempts in this window are not logged one by one (first row per account, then this summary)')) {   // IT-RT11: one row per account + one summary per window   // IT-RT4: deduped like the password step
                                logAction("Login", "Throttled", "Too many MFA attempts for " . $selectedRow['user_email']);
                            }
                            $response = "
                              <div class='alert alert-" . ($mfa_busy ? 'warning' : 'danger') . "'>
                                " . ($mfa_busy ? 'The server is busy. Please try again in a moment.' : 'Too many attempts. Please wait a few minutes and try again.') . "
                              </div>";
                        }
                    }

                    // Validate MFA code
                    if (!$mfa_throttled && !$mfa_is_complete && !empty($current_code) && TokenAuth6238::verifyOnce($token, $current_code)) {
                        $mfa_is_complete = true;
                        $extended_log    = 'with MFA';
                        secUserTotpRewrap($mysqli, $user_id, $selectedRow['user_token'] ?? null);   // lazily wrap a legacy plaintext seed
                    }

                    // A single-use recovery code in place of the authenticator code (only on the MFA step, only when MFA is set up)
                    $recovery_input = trim((string) ($_POST['recovery_code'] ?? ''));
                    $used_recovery_code = false;
                    if (!$mfa_throttled && !$mfa_is_complete && $is_mfa_step && !empty($token) && $recovery_input !== '' && secRecoveryCodeConsume($mysqli, $user_id, $recovery_input, (string) getIP())) {
                        $mfa_is_complete    = true;
                        $used_recovery_code = true;
                        $extended_log       = 'with a MFA recovery code';
                    }

                    if ($mfa_is_complete) {

                        // Remember me token creation
                        if (isset($_POST['remember_me'])) {
                            $newRememberToken = bin2hex(random_bytes(64));
                            setcookie('rememberme', $newRememberToken, time() + 86400 * $config_login_remember_me_expire, "/", null, true, true);

                            $hashedToken = hash('sha256', $newRememberToken);
                            mysqli_query($mysqli, "
                                INSERT INTO remember_tokens
                                SET remember_token_user_id = $user_id,
                                    remember_token_token   = '$hashedToken'
                            ");
                            $extended_log .= ", generated a new remember-me token";
                        }

                        // Suspicious login checks / email notify
                        $sql_ip_prev_logins = mysqli_fetch_assoc(mysqli_query($mysqli, "
                            SELECT COUNT(log_id) AS ip_previous_logins
                            FROM logs
                            WHERE log_type = 'Login'
                              AND log_action IN ('Success', 'Success (API)')
                              AND log_ip = '$session_ip'
                              AND log_user_id = $user_id
                        "));
                        $ip_previous_logins = sanitizeInput($sql_ip_prev_logins['ip_previous_logins']);

                        $sql_ua_prev_logins = mysqli_fetch_assoc(mysqli_query($mysqli, "
                            SELECT COUNT(log_id) AS ua_previous_logins
                            FROM logs
                            WHERE log_type = 'Login'
                              AND log_action IN ('Success', 'Success (API)')
                              AND log_user_agent = '$session_user_agent'
                              AND log_user_id = $user_id
                        "));
                        $ua_prev_logins = sanitizeInput($sql_ua_prev_logins['ua_previous_logins']);

                        if ((!empty($config_smtp_host) || !empty($config_smtp_provider)) && $ip_previous_logins == 0 && $ua_prev_logins == 0) {
                            $subject = "$config_app_name new login for $user_name";
                            $body    = "Hi $user_name, <br><br>A recent successful login to your $config_app_name account was considered a little unusual. If this was you, you can safely ignore this email!<br><br>IP Address: $session_ip<br> User Agent: $session_user_agent <br><br>If you did not perform this login, your credentials may be compromised. <br><br>Thanks, <br>$config_app_name";

                            $data = [[
                                'from'           => $config_mail_from_email,
                                'from_name'      => mailTemplateUndoSqlEscape((string) $config_mail_from_name),   // IT-RT11: the settings value was sanitizeInput()'d (O\'Neil); the queue binds it, so it goes in raw
                                'recipient'      => (string) $selectedRow['user_email'],   // IT-RT10: raw (the queue binds it as a parameter; the SQL-escaped copy mailed o\'brien@...)
                                'recipient_name' => $user_name,
                                'subject'        => mailTemplateUndoSqlEscape($subject),   // IT-RT11: $user_name is the SQL-escaped copy: undo it once, the queue binds the values
                                'body'           => mailTemplateUndoSqlEscape($body)
                            ]];
                            addToMailQueue($data);
                        }

                        // Option B: set session_user_id BEFORE logAction()
                        $session_user_id = $user_id;
                        logAction("Login", "Success", "$user_name successfully logged in $extended_log", 0, $user_id);
                        \ITFlow\Audit\AuditService::record('auth.login_success', $user_id, 'user', $user_id, 'success', "$user_name logged in", ['ip' => $session_ip]);

                        $_SESSION['user_id']    = $user_id;
                        $_SESSION['csrf_token'] = randomString(32);
                        $_SESSION['logged']     = true;
                        $_SESSION['user_type']  = 1;   // clears a stale department-login marker (index.php routes on it)
                        // IT-RT2-AUTH-8: this session itself presented the login key; only such a session gets the post-sign-out pass (post/logout.php)
                        if ($config_login_key_required) {
                            $_SESSION['login_key_presented'] = true;
                        }
                        // When and how this agent sign-in happened: the SSO provider (oidc/authorize.php) asks an administrator for a fresh sign-in once it is older than its configured age.
                        $_SESSION['agent_auth_time'] = time();
                        $_SESSION['agent_amr']       = str_contains($extended_log, 'MFA') ? 'pwd,otp,mfa' : 'pwd';
                        session_regenerate_id(true);
                        secSessionStart($mysqli, $user_id);   // idle / absolute clocks and the Active sessions row

                        if ($used_recovery_code) {
                            $recovery_left = secRecoveryCodesRemaining($mysqli, $user_id);
                            logAction("Login", "MFA Recovery Code", "$user_name signed in with a MFA recovery code ($recovery_left left)", 0, $user_id);
                            \ITFlow\Audit\AuditService::record('auth.recovery_code_used', $user_id, 'user', $user_id, 'success', "$user_name used a MFA recovery code", ['remaining' => $recovery_left, 'ip' => $session_ip]);
                            if ((!empty($config_smtp_host) || !empty($config_smtp_provider))) {
                                addToMailQueue([[
                                    'from'           => $config_mail_from_email,
                                    'from_name'      => mailTemplateUndoSqlEscape((string) $config_mail_from_name),   // IT-RT11: the settings value was sanitizeInput()'d (O\'Neil); the queue binds it, so it goes in raw
                                    'recipient'      => (string) $selectedRow['user_email'],   // IT-RT10: raw (the queue binds it as a parameter; the SQL-escaped copy mailed o\'brien@...)
                                    'recipient_name' => $user_name,
                                    'subject'        => mailTemplateUndoSqlEscape("$config_app_name: a recovery code was used to sign in as $user_name"),   // IT-RT11
                                    'body'           => mailTemplateUndoSqlEscape("Hi $user_name, <br><br>A two-factor recovery code was just used to sign in to your $config_app_name account. You have $recovery_left recovery code(s) left. If this was not you, change your password and regenerate your recovery codes now.<br><br>IP Address: $session_ip<br> User Agent: $session_user_agent<br><br>Thanks, <br>$config_app_name"),   // IT-RT11
                                ]]);
                            }
                            $_SESSION['alert_message'] = $recovery_left <= 3
                                ? "You signed in with a recovery code. You have $recovery_left left - generate new ones under Account > Security."
                                : 'You signed in with a recovery code.';
                        }

                        $mfa_state = secMfaEnforcementState($mysqli, $user_id);
                        if ($mfa_state['blocked'] || ($force_mfa == 1 && $token == NULL)) {
                            // required (per-user flag or the global policy), not enrolled and out of grace: enrolment is the only page
                            $config_start_page = "user/mfa_enforcement.php";
                        } elseif (($login_limited_home = itflow_limited_home_url_for_user(intval($user_id))) !== null) {
                            // Roles audit P0: a module-only login (e.g. Training only) lands on its own module,
                            // not the IT start page. Everyone else: the start-page setting, as before.
                            $config_start_page = substr($login_limited_home, strlen('/agent/'));
                        }

                        // Setup encryption session key WITHOUT PASSWORD IN SESSION
                        $site_encryption_master_key = null;

                        if ($is_mfa_step) {
                            // Step 3: MFA submit
                            $sess = $pending_mfa ?? ($_SESSION['pending_mfa_login'] ?? null);
                            if ($sess && !empty($sess['agent_master_key'])) {
                                $site_encryption_master_key = $sess['agent_master_key'];
                            }

                        } elseif ($is_role_step) {
                            // Step 2: role choice (no password available)
                            $sess = $pending_dual ?? ($_SESSION['pending_dual_login'] ?? null);
                            if ($sess && !empty($sess['agent_master_key'])) {
                                $site_encryption_master_key = $sess['agent_master_key'];
                            }

                        } else {
                            // Step 1: initial login (password available in this request)
                            if (!empty($user_encryption_ciphertext)) {
                                $site_encryption_master_key = vaultLoginMasterKey($mysqli, $user_id, $user_encryption_ciphertext, $password);
                            }

                            // The password-wrapped ciphertext exists but didn't yield a
                            // usable master key (decrypt failed, or - as with a known
                            // corruption pattern - succeeded but unwrapped to ''). Try to
                            // recover the real master key from the passkey-wrapped copy and
                            // re-wrap it under this (verified-correct) password, repairing
                            // user_specific_encryption_ciphertext in place. Existing
                            // credentials stay readable since they're encrypted under this
                            // same recovered key.
                            if (empty($site_encryption_master_key) && !empty($user_encryption_ciphertext)) {
                                $recovered_key = recoverMasterKeyFromPasskeyEnc($selectedRow);
                                if (!empty($recovered_key)) {
                                    $site_encryption_master_key = $recovered_key;
                                    repairUserSpecificKeyWithKnownKey($mysqli, $user_id, $password, $recovered_key);
                                }
                            }

                            // Self-heal only when this account has no vault at all yet.
                            // If a ciphertext exists but doesn't decrypt with the current
                            // password, leave it alone - regenerating it here would orphan
                            // every existing credential encrypted under the real master key.
                            if (empty($site_encryption_master_key) && empty($user_encryption_ciphertext)) {
                                $site_encryption_master_key = repairUserSpecificKey($mysqli, $user_id, $password);
                            }
                        }

                        if (!empty($site_encryption_master_key)) {
                            generateUserSessionKey($site_encryption_master_key);
                            storePasskeyEncKey($mysqli, $user_id, $site_encryption_master_key, $config_https_only, PASSKEY_ENC_KEY_LIFETIME);
                        }

                        // NOW safe to clear pending sessions AFTER we used them
                        unset($_SESSION['pending_mfa_login']);
                        unset($_SESSION['pending_dual_login']);

                        // Redirect. A sign-in that was started by "Open Quality" (the SSO provider) goes straight back to it.
                        require_once __DIR__ . '/vendor/autoload.php';
                        if (($oidc_resume = \ITFlow\Oidc\PortalResume::agentResumeUrl($mysqli, $_COOKIE, intval($user_id))) !== null) {
                            redirect($oidc_resume);
                        }
                        if (isset($_GET['last_visited']) && (str_starts_with(base64_decode($_GET['last_visited']), '/agent') || str_starts_with(base64_decode($_GET['last_visited']), '/admin') || str_starts_with(base64_decode($_GET['last_visited']), '/oauth/authorize.php?'))) {
                            redirect($_SERVER["REQUEST_SCHEME"] . "://" . $config_base_url . base64_decode($_GET['last_visited']));
                        } else {
                            redirect("agent/$config_start_page");
                        }

                    } else {

                        // MFA required — store *only what we need*, not password
                        $pending_mfa_token = bin2hex(random_bytes(32));

                        // If we arrived here from role-choice step, the agent master key may be in cached pending_dual
                        // If we arrived from initial login step, decrypt now (password in memory) and store master key.
                        $agent_master_key = null;

                        if ($is_role_step) {
                            $sess = $pending_dual ?? ($_SESSION['pending_dual_login'] ?? null);
                            if ($sess && array_key_exists('agent_master_key', $sess)) {
                                $agent_master_key = $sess['agent_master_key'];
                            }
                        } elseif ($is_mfa_step) {
                            // MFA code retry: no password in this request - keep whatever
                            // Step 1 already computed instead of recomputing (and possibly
                            // self-healing) with an empty password, which would generate a
                            // brand-new master key wrapped under an empty-string "password"
                            // and orphan every existing credential.
                            $sess = $pending_mfa ?? ($_SESSION['pending_mfa_login'] ?? null);
                            if ($sess && array_key_exists('agent_master_key', $sess)) {
                                $agent_master_key = $sess['agent_master_key'];
                            }
                        } else {
                            if (!empty($user_encryption_ciphertext)) {
                                $agent_master_key = vaultLoginMasterKey($mysqli, $user_id, $user_encryption_ciphertext, $password);
                            }

                            // See matching branch above: recover the real master key from
                            // the passkey-wrapped copy and repair
                            // user_specific_encryption_ciphertext in place if the
                            // password-wrapped copy didn't yield one.
                            if (empty($agent_master_key) && !empty($user_encryption_ciphertext)) {
                                $recovered_key = recoverMasterKeyFromPasskeyEnc($selectedRow);
                                if (!empty($recovered_key)) {
                                    $agent_master_key = $recovered_key;
                                    repairUserSpecificKeyWithKnownKey($mysqli, $user_id, $password, $recovered_key);
                                }
                            }

                            // Self-heal only when this account has no vault at all yet.
                            // If a ciphertext exists but doesn't decrypt with the current
                            // password, leave it alone - regenerating it here would orphan
                            // every existing credential encrypted under the real master key.
                            if (empty($agent_master_key) && empty($user_encryption_ciphertext)) {
                                $agent_master_key = repairUserSpecificKey($mysqli, $user_id, $password);
                            }
                        }

                        $_SESSION['pending_mfa_login'] = [
                            'email'            => (string) $selectedRow['user_email'],   // IT-RT9: raw; it is escaped once where it is read
                            'agent_user_id'    => $user_id,
                            'agent_master_key' => $agent_master_key, // may be null
                            'token'            => $pending_mfa_token,
                            'created'          => time()
                        ];

                        // Now that we've transferred what we need, it's safe to clear the dual-role pending session.
                        unset($_SESSION['pending_dual_login']);

                        $token_field = "
                            <div class='input-group mb-3'>
                                <input type='text' inputmode='numeric' pattern='[0-9]*' maxlength='6'
                                       class='form-control' placeholder='Verify your 2FA code'
                                       name='current_code' autofocus>
                                <div class='input-group-append'>
                                  <div class='input-group-text'>
                                    <span class='fas fa-key'></span>
                                  </div>
                                </div>
                            </div>
                            <details class='mb-3'>
                                <summary class='small text-muted'>Lost your authenticator? Use a recovery code</summary>
                                <input type='text' class='form-control mt-2' name='recovery_code' maxlength='24'
                                       autocomplete='off' autocapitalize='none' spellcheck='false' placeholder='xxxxx-xxxxx'>
                            </details>";

                        // IT-RT3: a throttled attempt checked no code, so it is not a failed code: no 'MFA Failed' row (those rows are what the
                        // account budget counts, so every retry during a lock used to extend it), no e-mail to the user, and the 429 message stays.
                        if (!$mfa_throttled && ($current_code !== 0 || trim((string) ($_POST['recovery_code'] ?? '')) !== '')) {

                            // Option B: set session_user_id BEFORE logAction()
                            $session_user_id = $user_id;
                            logAction("Login", "MFA Failed", $selectedRow['user_email'] . " failed MFA", 0, $user_id);   // IT-RT9: raw (logAction escapes once)
                            \ITFlow\Audit\AuditService::record('auth.mfa_failed', $user_id, 'user', $user_id, 'failed', $selectedRow['user_email'] . " failed MFA");

                            if ((!empty($config_smtp_host) || !empty($config_smtp_provider))) {
                                $subject = "Important: $config_app_name failed 2FA login attempt for $user_name";
                                $body    = "Hi $user_name, <br><br>A recent login to your $config_app_name account was unsuccessful due to an incorrect 2FA code. If you did not attempt this login, your credentials may be compromised. <br><br>Thanks, <br>$config_app_name";
                                $data    = [[
                                    'from'           => $config_mail_from_email,
                                    'from_name'      => mailTemplateUndoSqlEscape((string) $config_mail_from_name),   // IT-RT11: the settings value was sanitizeInput()'d (O\'Neil); the queue binds it, so it goes in raw
                                    'recipient'      => (string) $selectedRow['user_email'],   // IT-RT10: raw (the queue binds it as a parameter; the SQL-escaped copy mailed o\'brien@...)
                                    'recipient_name' => $user_name,
                                    'subject'        => mailTemplateUndoSqlEscape($subject),   // IT-RT11
                                    'body'           => mailTemplateUndoSqlEscape($body)
                                ]];
                                addToMailQueue($data);
                            }

                            $response = "
                                  <div class='alert alert-danger'>
                                    Please enter a valid 2FA code or recovery code.
                                  </div>";
                        }
                    }

                // =========================
                // CLIENT FLOW
                // =========================
                } elseif ($selectedType === 2) {

                    if ($config_client_portal_enable != 1) {
                        header("HTTP/1.1 401 Unauthorized");

                        logAction("Department Login", "Failed", "Department portal disabled; login attempt using $email");

                        $response = "
                          <div class='alert alert-danger'>
                            Incorrect username or password.
                          </div>";
                    } else {

                        // Client login user id can be clobbered by SELECT users.*, contacts.*, clients.* collisions.
                        // Prefer contact_user_id (ties to the portal user), fallback to user_id if present.
                        $user_id = intval($selectedRow['contact_user_id'] ?? 0);
                        if ($user_id === 0) {
                            $user_id = intval($selectedRow['user_id'] ?? 0);
                        }

                        $client_id        = intval($selectedRow['contact_client_id'] ?? 0);
                        $contact_id       = intval($selectedRow['contact_id'] ?? 0);
                        $user_auth_method = sanitizeInput($selectedRow['user_auth_method'] ?? '');

                        if ($client_id && $contact_id && $user_auth_method === 'local') {

                            $portal_role      = (string) ($selectedRow['contact_portal_role'] ?? 'none');
                            $portal_token     = (string) ($selectedRow['user_token'] ?? '');
                            $portal_force_mfa = intval($selectedRow['user_config_force_mfa'] ?? 0) === 1;

                            if ($portal_token !== '') {
                                // 2FA is on for this login: hold the session back until the code checks out.
                                unset($_SESSION['pending_dual_login']);
                                $_SESSION['pending_portal_mfa'] = [
                                    'user_id'  => $user_id,
                                    'token'    => bin2hex(random_bytes(32)),
                                    'created'  => time(),
                                    'attempts' => 0
                                ];
                                $show_portal_mfa_form = true;
                            } else {
                                portalCompleteLogin($user_id, $client_id, $contact_id, $user_email, $portal_role, $portal_force_mfa);
                            }

                        } else {

                            // if we have a users.user_id, log it
                            $session_user_id = $user_id ?: 0;
                            logAction(
                                "Department Login",
                                "Failed",
                                "Failed department portal login attempt using $email (invalid auth method or missing contact/department)",
                                $client_id ?? 0,
                                $user_id
                            );

                            header("HTTP/1.1 401 Unauthorized");
                            $response = "
                              <div class='alert alert-danger'>
                                Incorrect username or password.
                              </div>";
                        }
                    }
                }
            }
        }
    }
}

// Agent signed in through company SSO and has local two-factor: client/login_oidc.php stored the pending state and
// sent the browser here. Show the same code step a password sign-in shows; submitting it runs the existing MFA step.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['sso_mfa']) && empty($token_field)) {
    $sso_pending = $_SESSION['pending_mfa_login'] ?? null;
    if (!empty($sso_pending['sso']) && !pendingExpired($sso_pending)) {
        $token_field = "
            <div class='input-group mb-3'>
                <input type='text' inputmode='numeric' pattern='[0-9]*' maxlength='6'
                       class='form-control' placeholder='Verify your 2FA code'
                       name='current_code' autofocus>
                <div class='input-group-append'>
                  <div class='input-group-text'>
                    <span class='fas fa-key'></span>
                  </div>
                </div>
            </div>
            <details class='mb-3'>
                <summary class='small text-muted'>Lost your authenticator? Use a recovery code</summary>
                <input type='text' class='form-control mt-2' name='recovery_code' maxlength='24'
                       autocomplete='off' autocapitalize='none' spellcheck='false' placeholder='xxxxx-xxxxx'>
            </details>";
    }
}

// Form state
$show_mfa_form   = (isset($token_field) && !empty($token_field));
$show_login_form = (!$show_role_choice && !$show_mfa_form && !$show_portal_mfa_form);

?>
<!DOCTYPE html>
<?php
/* ---------------------------------------------------------------------------
   TABLER CENTRED-PAGE SHELL (login).

   This page is standalone: it shares no include with the agent, client or guest
   shells, so the markup below opens and closes everything itself.

   It used to depend on AdminLTE 4's .login-page / .login-box / .login-card-body
   / .login-box-msg for full-viewport centring. NO first-party CSS ever provided
   those, so dropping adminlte.min.css would have left the card glued to the top
   left. Tabler's own centred-page pattern replaces them:

       body.d-flex.flex-column
         > div.page.page-center.min-vh-100      <- .page is display:flex/column,
                                                   .page-center adds
                                                   justify-content:center,
                                                   .min-vh-100 gives it the
                                                   viewport height to centre
                                                   within (Tabler's .page uses
                                                   min-height:100%, which needs
                                                   an explicit height chain this
                                                   page does not have).
           > div.container.container-tight      <- narrow centred column

   NOTE ON <html>: data-bs-theme is deliberately NOT set, so Tabler resolves to
   its light palette and the card stays light - exactly as today. The dark look
   comes only from the page background painted in the <style> block below, which
   is the same dark backdrop + accent gradient this page has always had. Setting
   data-bs-theme="dark" here would flip the card dark too and change the page.

   The form markup, every auth branch, the CSRF/pending-token hidden fields and
   the passkey button are byte-for-byte what they were - this is a shell swap.
   .btn-block and .input-group-append are self-hosted in css/itflow_bs5_bridge.css
   (lines ~248 and ~262), not AdminLTE, so the inputs and buttons need no edit.
   --------------------------------------------------------------------------- */
?>
<html lang="en" data-accent="<?= nullable_htmlentities($config_theme) ?>">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo nullable_htmlentities($company_name); ?> | Login</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">

    <link rel="stylesheet" href="plugins/fontawesome-free/css/all.min.css">

    <?php if(file_exists('uploads/favicon.ico')) { ?>
        <link rel="icon" type="image/x-icon" href="/uploads/favicon.ico">
    <?php } else { /* no uploaded favicon: the product icon (includes/branding.php) */ ?>
        <link rel="icon" href="/favicon.ico" sizes="32x32">
        <link rel="icon" href="<?= htmlspecialchars(APP_FAVICON_URL) ?>" type="image/svg+xml">
    <?php } ?>

    <!-- Core stack: Tabler 1.5 (vendored, self-contained - zero @font-face, all
         url() refs are inline data: SVGs, which matters here because this page's
         CSP is default-src 'self' with img-src 'self' data:).
         Tabler bundles its own Bootstrap 5 build, so
         plugins/bootstrap5/css/bootstrap.min.css and
         plugins/adminlte4/css/adminlte.min.css are both gone. Only the CSS is
         Tabler's - plugins/tabler/js/tabler.min.js is NOT shipped (it exports
         window.tabler, not window.bootstrap, and self-wires the data-bs-toggle
         data-api); bootstrap.bundle.min.js is kept below. -->
    <link rel="stylesheet" href="plugins/tabler/css/tabler.min.css">

    <!-- Theme: BS5 bridge (self-hosted components + app shims) THEN the custom
         theme THEN the design layer. -->
    <!-- Compatibility shims. These were split out of css/itflow_bs5_bridge.css and
         MUST be linked: 55 selectors the app still emits live only in these files
         now, so without them .info-box, .small-box, .card-tools, .form-group,
         .form-row, .input-group-prepend/-append, .btn-block and friends have no
         styling at all under Tabler. Both load anywhere after tabler.min.css, and
         both must precede css/itflow.bind-tabler.css (shim-adminlte's .small-box
         .icon rule depends on winning against bind-tabler's .icon reset). -->
    <link rel="stylesheet" href="css/itflow.shim-bs4.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow.shim-bs4.css') ?>">
    <link rel="stylesheet" href="css/itflow.shim-adminlte.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow.shim-adminlte.css') ?>">

    <link rel="stylesheet" href="css/itflow_bs5_bridge.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_bs5_bridge.css') ?>">
    <link rel="stylesheet" href="css/itflow_custom.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_custom.css') ?>">
    <link rel="stylesheet" href="css/itflow_custom.edition.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_custom.edition.css') ?>">
    <link rel="stylesheet" href="css/itflow_design.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_design.css') ?>">
    <link rel="stylesheet" href="css/itflow_design.edition.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_design.edition.css') ?>">

    <!-- Motion layer. Owns every animation in the app, including the single global
         prefers-reduced-motion guard, so no later rule can forget it. Must sit AFTER
         itflow_design.css (it reads --if-* tokens and retunes Tabler's own .card /
         .nav-link / .modal transitions, winning on cascade order) and BEFORE
         itflow.compat-color.css / itflow_metrics.css / itflow.bind-tabler.css. -->
    <link rel="stylesheet" href="css/itflow_motion.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_motion.css') ?>">

    <!-- --color-* -> --if-* alias. MUST come after BOTH itflow_custom.css (which
         declares --color-*) and itflow_design.css (which declares --if-*): it is a
         pure alias layer and linked any earlier it silently does nothing. Keeps the
         ~500 existing var(--color-...) reads resolving to one source of truth, and
         fixes card headers rendering a different grey than their own card body in
         dark mode. -->
    <link rel="stylesheet" href="css/itflow.compat-color.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow.compat-color.css') ?>">

    <!-- Token seam: maps this app's --if-* / --color-* tokens onto Tabler's --tblr-*. -->
    <link rel="stylesheet" href="css/itflow.bind-tabler.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow.bind-tabler.css') ?>">

    <?php
    /* The page-local style block, reconciled with the Tabler shell.

       Was                              Now
       -------------------------------  ------------------------------------------
       body.login-page {background}     body {background} - plus the accent radial
                                        gradient that used to be a style="" attribute
                                        on <body>. Both were always inline CSS and
                                        this page's CSP is style-src 'self'
                                        'unsafe-inline', so folding the attribute
                                        into this block changes nothing about what
                                        the policy has to allow, and keeps all the
                                        page's styling in one place.
       .login-box {width:400px}         .page-center .container-tight {max-width:25rem}
                                        Tabler's .container-tight is 32rem/512px;
                                        25rem is the same 400px the card has always
                                        been.
       .login-logo {...}                .login-brand {...} - identical declarations,
                                        renamed off the AdminLTE class name.
       .login-box .card {...}           .page-center .card {...} - unchanged rules.
       .login-box .card .card-body{...} .page-center .card .card-body {...}
       .login-box-branding {...}        unchanged - it was already page-local, never
                                        AdminLTE.
       (.login-box-msg)                 dropped. It was an AdminLTE class used once,
                                        for the optional login message; that <p> now
                                        carries plain .text-center utilities. */
    ?>
    <style>
<?= $_login_theme_css ?>        body {
            background-color: #343A40;
            background-image:
                radial-gradient(circle at 30% 20%, rgba(<?= $_login_accent_rgb ?>, .35), transparent 55%),
                radial-gradient(circle at 80% 90%, rgba(<?= $_login_accent_rgb ?>, .20), transparent 50%);
        }
        .page-center .container-tight {
            max-width: 25rem;
        }
        .login-brand {
            color: #fff;
            margin-bottom: 1.25rem;
            text-align: center;
        }
        .page-center .card {
            border: none;
            border-radius: var(--card-radius);
            box-shadow: 0 6px 24px -6px rgba(0,0,0,.45);
        }
        .page-center .card .card-body {
            border-radius: var(--card-radius);
            padding: 1.75rem;
        }
        .login-box-branding {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: .5rem;
        }
        .login-box-branding .brand-mark img {
            display: block;
            width: 52px;
            height: 52px;
        }
<?php if ($_login_logo_bg !== '') { ?>
        .login-box-branding .brand-logo {
            background: <?= $_login_logo_bg ?>;
            padding: .6rem .9rem;
            border-radius: calc(var(--card-radius) * .7);
            box-shadow: 0 4px 14px -4px rgba(0,0,0,.4);
        }
<?php } ?>
        .login-box-branding .brand-logo img {
            max-height: 52px;
            max-width: 200px;
            object-fit: contain;
        }
        .login-box-branding .brand-name {
            font-size: 1.5rem;
            font-weight: 700;
            color: #fff;
            margin: 0;
            max-width: 320px;
            overflow-wrap: break-word;
            /* A very long company name takes at most three lines instead of pushing the sign-in card off a phone screen. */
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 3;
            line-clamp: 3;
            overflow: hidden;
        }
        .login-box-branding .brand-sub {
            font-size: .8rem;
            color: rgba(255,255,255,.6);
            margin: 0;
        }
        /* Sign in uses a deepened accent (the raw accent is glaring on a white card) and a soft focus ring. */
        .page-center .card .btn-primary {
            --tblr-btn-bg: rgb(<?= $_login_btn_rgb ?>);
            --tblr-btn-border-color: rgb(<?= $_login_btn_rgb ?>);
            --tblr-btn-hover-bg: rgb(<?= $_login_btn_hover_rgb ?>);
            --tblr-btn-hover-border-color: rgb(<?= $_login_btn_hover_rgb ?>);
            --tblr-btn-active-bg: rgb(<?= $_login_btn_hover_rgb ?>);
            --tblr-btn-active-border-color: rgb(<?= $_login_btn_hover_rgb ?>);
            background: rgb(<?= $_login_btn_rgb ?>);
            border-color: rgb(<?= $_login_btn_rgb ?>);
            color: #fff;
            font-weight: 600;
            letter-spacing: .01em;
            padding-top: .6rem;
            padding-bottom: .6rem;
            box-shadow: 0 1px 2px rgba(0,0,0,.18);
            transition: background-color .15s ease, box-shadow .15s ease;
        }
        .page-center .card .btn-primary:hover,
        .page-center .card .btn-primary:active {
            background: rgb(<?= $_login_btn_hover_rgb ?>);
            border-color: rgb(<?= $_login_btn_hover_rgb ?>);
            box-shadow: 0 2px 6px rgba(<?= $_login_btn_rgb ?>, .35);
        }
        .page-center .card .btn-primary:focus-visible,
        .page-center .card .btn-dark:focus-visible {
            box-shadow: 0 0 0 .2rem rgba(<?= $_login_accent_rgb ?>, .28);
        }
        .page-center .card .btn-dark {
            padding-top: .6rem;
            padding-bottom: .6rem;
            font-weight: 600;
        }
        .page-center .card .form-control:focus {
            border-color: rgba(<?= $_login_accent_rgb ?>, .65);
            box-shadow: none;
        }
        .page-center .card .input-group {
            border-radius: var(--tblr-border-radius, .5rem);
        }
        .page-center .card .input-group:focus-within {
            box-shadow: 0 0 0 .2rem rgba(<?= $_login_accent_rgb ?>, .16);
        }
        .page-center .card .input-group:focus-within .input-group-text {
            border-color: rgba(<?= $_login_accent_rgb ?>, .65);
        }
        .page-center .card form > .d-flex.align-items-center.mb-3 { margin-bottom: 1.25rem !important; }
        .page-center .card form > .d-flex.align-items-center hr { margin: 0; }
        .page-center .card .form-check-input:checked {
            background-color: rgb(<?= $_login_btn_rgb ?>);
            border-color: rgb(<?= $_login_btn_rgb ?>);
        }
        .page-center .card a { color: rgb(<?= $_login_btn_rgb ?>); }
    </style>
</head>
<body class="d-flex flex-column accent-<?= nullable_htmlentities($config_theme) ?>">

<div class="page page-center min-vh-100">
    <div class="container container-tight py-4">

    <div class="login-brand">
        <div class="login-box-branding">
            <?php if (!empty($company_logo)) { ?>
                <div class="brand-logo">
                    <img alt="<?= nullable_htmlentities($company_name) ?> logo" src="uploads/settings/<?= nullable_htmlentities($company_logo) ?>" height="52" style="max-height:52px;max-width:200px;width:auto;object-fit:contain;">
                </div>
            <?php } else { ?>
                <div class="brand-mark"><img src="<?= htmlspecialchars(APP_LOGO_MARK_URL) ?>" alt="<?= htmlspecialchars(APP_NAME) ?>" width="52" height="52"></div>
            <?php } ?>
            <div class="brand-name" title="<?= nullable_htmlentities($company_name) ?>"><?= nullable_htmlentities($company_name) ?></div>
            <div class="brand-sub">Welcome to <?= htmlspecialchars(APP_NAME) ?></div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">

            <?php if (!empty($config_login_message)){ ?>
                <p class="text-center px-0"><?php echo nl2br($config_login_message); ?></p>
            <?php } ?>

            <?php if (!empty($_SESSION['oidc_login_error'])) { ?>
                <div class="alert alert-danger" role="alert"><?= nullable_htmlentities($_SESSION['oidc_login_error']) ?></div>
                <?php unset($_SESSION['oidc_login_error']); ?>
            <?php } ?>
            <?php if (!empty($_SESSION['odoo_login_error'])) { ?>
                <div class="alert alert-danger" role="alert"><?= nullable_htmlentities($_SESSION['odoo_login_error']) ?></div>
                <?php unset($_SESSION['odoo_login_error']); ?>
            <?php } ?>

            <?php echo $login_notice_html; ?>
            <?php if (isset($response)) { ?>
                <p><?php echo $response; ?></p>
            <?php } ?>

            <form method="post">

                <?php if ($show_login_form): ?>
                    <!-- Passkey — primary, no email needed -->
                    <button type="button" class="btn btn-dark btn-block mb-3" id="passkeySignInBtn">
                        <i class="fas fa-fingerprint mr-2"></i>Sign in with a Passkey
                    </button>

                    <?php if ($oidc_enabled && !empty($row['config_oidc_agent_enabled']) && !$config_login_key_required): ?>
                        <a class="btn btn-outline-dark btn-block mb-3" href="client/login_oidc.php?as=agent">
                            <i class="fas fa-building mr-2"></i>Sign in with company SSO
                        </a>
                    <?php endif; ?>

                    <div class="d-flex align-items-center mb-3">
                        <hr class="flex-grow-1">
                        <span class="px-2 text-muted small">or sign in with password</span>
                        <hr class="flex-grow-1">
                    </div>

                    <!-- STEP 1: Email + Password -->
                    <div class="input-group mb-3">
                        <input type="email" class="form-control"
                            placeholder="<?php if ($config_login_key_required) { if (!isset($_GET['key']) || !hash_equals((string) $config_login_key_secret, (string) $_GET['key'])) { echo "Department "; } } echo "Email"; ?>"
                            name="email"
                            value="<?php echo htmlspecialchars($email ?? '', ENT_QUOTES); ?>"
                            required autofocus
                        >
                        <div class="input-group-append">
                            <div class="input-group-text">
                                <span class="fas fa-envelope"></span>
                            </div>
                        </div>
                    </div>

                    <div class="input-group mb-3">
                        <input type="password" class="form-control" placeholder="Password" name="password" required>
                        <div class="input-group-append">
                            <div class="input-group-text">
                                <span class="fas fa-lock"></span>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="remember_me" name="remember_me">
                            <label class="form-check-label" for="remember_me">Stay signed in</label>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block" name="login">Sign In</button>
                <?php endif; ?>

                <?php if ($show_role_choice): ?>
                    <!-- STEP 2: Role choice only -->
                    <input type="hidden" name="pending_login_token"
                           value="<?php echo htmlspecialchars($_SESSION['pending_dual_login']['token'] ?? '', ENT_QUOTES); ?>">

                    <div class="mb-2 text-center">
                        <button type="submit" class="btn btn-dark btn-block mb-2" name="role_choice" value="agent">
                            Log in as Agent
                        </button>
                        <button type="submit" class="btn btn-light btn-block" name="role_choice" value="client">
                            Log in as Department
                        </button>
                    </div>
                <?php endif; ?>

                <?php if ($show_portal_mfa_form): ?>
                    <!-- Department login: 2FA code -->
                    <div class='input-group mb-3'>
                        <input type='text' inputmode='numeric' pattern='[0-9]*' maxlength='6' autocomplete='one-time-code'
                               class='form-control' placeholder='Verify your 2FA code'
                               name='current_code' required autofocus>
                        <div class='input-group-append'>
                            <div class='input-group-text'>
                                <span class='fas fa-key'></span>
                            </div>
                        </div>
                    </div>

                    <input type="hidden" name="pending_portal_mfa_token"
                           value="<?php echo htmlspecialchars($_SESSION['pending_portal_mfa']['token'] ?? '', ENT_QUOTES); ?>">

                    <button type="submit" class="btn btn-dark btn-block mb-3" name="portal_mfa_login">Verify & Sign In</button>
                <?php endif; ?>

                <?php if ($show_mfa_form): ?>
                    <!-- STEP 3: MFA only -->
                    <?php echo $token_field; ?>

                    <input type="hidden" name="pending_mfa_token"
                           value="<?php echo htmlspecialchars($_SESSION['pending_mfa_login']['token'] ?? '', ENT_QUOTES); ?>">

                    <div class="mb-3">
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="remember_me" name="remember_me">
                            <label class="form-check-label" for="remember_me">Remember Me</label>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-dark btn-block mb-3" name="mfa_login">Verify & Sign In</button>
                <?php endif; ?>

            </form>

            <?php if($config_client_portal_enable == 1 && ((!empty($config_smtp_host) || !empty($config_smtp_provider)) || !empty($azure_client_id) || $oidc_enabled || $odoo_sso_enabled)){ ?>
                <hr>
                <?php if ((!empty($config_smtp_host) || !empty($config_smtp_provider))) { ?>
                    <a href="client/login_reset.php">Forgot password?</a>
                <?php } ?>
                <?php if (!empty($azure_client_id)) { ?>
                    <div class="col text-center mt-2">
                        <a href="client/login_microsoft.php">
                            <button type="button" class="btn btn-secondary">Login with Microsoft Entra</button>
                        </a>
                    </div>
                <?php } ?>
                <?php if ($oidc_enabled) { ?>
                    <div class="col text-center mt-2">
                        <a class="btn btn-secondary" href="client/login_oidc.php">Login with company SSO</a>
                    </div>
                <?php } ?>
                <?php if ($odoo_sso_enabled) { ?>
                    <div class="col text-center mt-2">
                        <a class="btn btn-secondary" href="client/login_odoo.php">Login with Odoo</a>
                    </div>
                <?php } ?>
            <?php } ?>

        </div>
    </div>

    </div><!-- /.container-tight -->
</div><!-- /.page.page-center -->

<script src="plugins/jquery/jquery.min.js"></script>
<script src="plugins/bootstrap5/js/bootstrap.bundle.min.js"></script>
<script src="js/rivet_dialog.js"></script>
<?php
/* plugins/adminlte4/js/adminlte.min.js is GONE. It only ever exported CardWidget,
   DirectChat, FullScreen, Layout, PushMenu and Treeview - none of which exist on
   a login page (no sidebar, no treeview, no cards with tools), and nothing here
   ever called the adminlte.* API. Its CSS is replaced by Tabler above. */
?>
<script src="js/login_prevent_resubmit.js"></script>
<script src="js/webauthn_signin.js"></script>

<script src="/js/a11y.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/a11y.js') ?>" defer></script>
</body>
</html>
