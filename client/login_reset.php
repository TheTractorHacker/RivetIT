<?php
/*
 * Client Portal
 * Password reset page
 */

header("Content-Security-Policy: default-src 'self'");

require_once '../config.php';
require_once '../functions.php';
require_once '../includes/load_global_settings.php';
require_once '../includes/portal_guard.php';


// IT-RT15: mail is configured when EITHER an SMTP host OR an OAuth provider (Microsoft 365 / Google) is set; the page was unreachable on OAuth-mail installs
if (empty($config_smtp_host) && empty($config_smtp_provider)) {
    header("Location: /login.php");
    exit();
}

// Check to see if client portal is enabled
if($config_client_portal_enable == 0) {
    echo "Department Portal is Disabled";
    exit();
}

if (!isset($_SESSION)) {
    // HTTP Only cookies
    ini_set('session.use_strict_mode', '1');   // IT-RT-IT-AUTH-9: never adopt a session id the browser made up
    ini_set("session.cookie_httponly", true);
    if ($config_https_only) {
        // Tell client to only send cookie(s) over HTTPS
        ini_set("session.cookie_secure", true);
    }
    session_start();
}

// Set Timezone after session
require_once "../includes/inc_set_timezone.php";

$ip = sanitizeInput(getIP());
$user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT']);

// Get Company Info
$company_sql = mysqli_query($mysqli, "SELECT company_name, company_phone FROM companies WHERE company_id = 1");
$company_results = mysqli_fetch_assoc($company_sql);
$company_name = sanitizeInput($company_results['company_name']);
$company_phone = sanitizeInput(formatPhoneNumber($company_results['company_phone']));
$company_name_display = $company_results['company_name'];

// Get settings from load_global_settings.php and sanitize them
$config_ticket_from_name = sanitizeInput($config_ticket_from_name);
$config_ticket_from_email = sanitizeInput($config_ticket_from_email);
$config_mail_from_name = sanitizeInput($config_mail_from_name);
$config_mail_from_email = sanitizeInput($config_mail_from_email);
$config_base_url = sanitizeInput($config_base_url);

DEFINE("WORDING_ERROR", "Something went wrong! Your link may have expired. Please request a new password reset e-mail.");

if ($_SERVER['REQUEST_METHOD'] == "POST") {

    /*
     * Send password reset email
     */
    if (isset($_POST['password_reset_email_request'])) {

        $email_raw = trim((string) ($_POST['email'] ?? ''));   // raw value: compared and mailed as-is; $email below is the SQL-escaped copy (IR36)
        $email = sanitizeInput($email_raw);

        // Throttle (IT-DS-121): a request mails the account and replaces its reset token, so an unthrottled caller could flood an inbox or
        // keep every pending link of an account dead. Per address and per account; the answer shown never changes, so this is no oracle.
        require_once '../includes/redis_guards.php';
        // IT-RT12: the address budget is charged first, per address BUCKET (an IPv6 client owns its /64), and the per-account counter only when the address was allowed: a flood of
        // POSTs with invented e-mails from one address used to charge an account counter for every one of them (a hashed key, so with Redis down it filled the local table).
        // Both local counters belong to the requesting source (rivetRateLimitSource), so one address can only ever spend its own slice.
        $reset_src = rivetAddressBucket((string) getIP());
        $reset_ip_ok = rivetRateLimit('portal_reset:ip:' . $reset_src, 20, 900, false, true, $reset_src)['allowed'];
        $reset_acct_ok = $reset_ip_ok && rivetRateLimit('portal_reset:acct:' . hash('sha256', strtolower($email_raw)), 3, 900, false, true, $reset_src)['allowed'];

        $row = null;
        if ($reset_ip_ok && $reset_acct_ok) {
            $sql = mysqli_query($mysqli, "SELECT contact_id, contact_name, user_email, contact_client_id, user_id, (user_password_reset_token_expire > NOW() + INTERVAL 58 MINUTE) AS reset_just_sent FROM users LEFT JOIN contacts ON user_id = contact_user_id WHERE user_email = '$email' AND user_auth_method = 'local' AND user_type = 2 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1");
            $row = mysqli_fetch_assoc($sql);
            // IT-RT13: the database-counted per-account ceiling (the local counter above fails open when it cannot count): a reset mail is sent at most once per 2 minutes per account, read from the
            // token expiry the last mail stamped (1 hour ahead). The answer shown never changes, so this is no oracle (the same decoy work runs below).
            if ($row && !empty($row['reset_just_sent'])) {
                $row = null;
            }
            // IT-RT16: and at most THREE reset mails per account per 15 minutes in the database, whatever the sources and whether Redis answers: the per-account counter above is per source with
            // Redis down (N addresses sent 3N mails and kept the real owner's link dead). The count is keyed on the account's own stored address, not on how the caller typed it.
            // IT-RT17: the count runs for EVERY request (an unknown address is counted on the text as typed): it ran only for a real account, a mail-free timing oracle for account existence
            $reset_sent_for = $row ? (string) $row['user_email'] : $email_raw;
            if (rivetLogRowCount($mysqli, 'Contact', 'Modify', 'Sent a portal password reset e-mail for ' . $reset_sent_for . '.', 900) >= 3 && $row) {
                $row = null;
            }
        }

        // IT-RT-IT-AUTH-7: the token write, the log row, the template render and the mail-queue insert only happen for a real account, so they would
        // make a known address slower to answer than an unknown one. They run after the answer is sent (a shutdown function that ends the
        // request first with fastcgi_finish_request() where PHP-FPM provides it), so both cases answer after the same single SELECT.
        $reset_job = null;
        // IT-RT14: the 2-minute per-account ceiling above was check-then-act (the stamp it reads was written later, by the job after the answer), so a burst of parallel requests
        // from many sources all passed it. The stamp is now CLAIMED here with one atomic UPDATE (affected rows 1 = this request owns the send); every other request, and an unknown
        // address, runs the same single UPDATE statement (against no row) so the answer time does not tell them apart.
        if ($row && portalResetEmailMatches((string) $row['user_email'], $email_raw)) {
            $claim_id = (int) $row['user_id'];
            mysqli_query($mysqli, "UPDATE users SET user_password_reset_token_expire = (NOW() + INTERVAL 1 HOUR) WHERE user_id = $claim_id AND (user_password_reset_token_expire IS NULL OR user_password_reset_token_expire <= NOW() + INTERVAL 58 MINUTE)");
            if (mysqli_affected_rows($mysqli) !== 1) {
                $row = null;
            }
        } else {
            mysqli_query($mysqli, "UPDATE users SET user_password_reset_token_expire = (NOW() + INTERVAL 1 HOUR) WHERE user_id = 0 AND (user_password_reset_token_expire IS NULL OR user_password_reset_token_expire <= NOW() + INTERVAL 58 MINUTE)");
        }
        if ($row && portalResetEmailMatches((string) $row['user_email'], $email_raw)) {
          $reset_job = static function () use ($mysqli, $row, $email, $email_raw, $ip, $user_agent, $config_base_url, $company_name, $company_phone, $config_ticket_from_email, $config_mail_from_email, $config_mail_from_name): void {
            $id = intval($row['contact_id']);
            $user_id = intval($row['user_id']);
            $name = sanitizeInput($row['contact_name']);
            $client = intval($row['contact_client_id']);

            $token = randomString(32);
            $token_hash = hash('sha256', $token);
            // http_build_query: a '+' (plus-addressing), '&' or '#' in the address must survive the round trip (IT-DS-122). $email is SQL-escaped, so use the stored value.
            $url = "https://$config_base_url/client/login_reset.php?" . http_build_query(['email' => $row['user_email'], 'token' => $token, 'client' => $client]);
            // IT-RT-IT-AUTH-2: the link is good for one hour (the nightly cron still clears every token as a backstop).
            mysqli_query($mysqli, "UPDATE users SET user_password_reset_token = '$token_hash', user_password_reset_token_expire = (NOW() + INTERVAL 1 HOUR) WHERE user_id = $user_id LIMIT 1");
            mysqli_query($mysqli, "INSERT INTO logs SET log_type = 'Contact', log_action = 'Modify', log_description = 'Sent a portal password reset e-mail for " . mysqli_real_escape_string($mysqli, (string) $row['user_email']) . ".', log_ip = '$ip', log_user_agent = '$user_agent', log_client_id = $client" . rivetLogClockSql($mysqli));

            // Send reset email
            $mt = renderMailTemplate($mysqli, 'password_reset', [
                'contact_name' => $name, 'company_name' => $company_name, 'company_phone' => $company_phone,
                'from_email' => $config_ticket_from_email, 'portal_link' => $url,
            ]);
            $subject = $mt['subject'] ?? '';
            $body = $mt['body'] ?? '';

            if ($mt !== null) {
                $data = [
                    [
                        'from' => $config_mail_from_email,
                        'from_name' => $config_mail_from_name,
                        'recipient' => $row['user_email'],
                        'recipient_name' => $name,
                        'subject' => $subject,
                        'body' => $body
                    ]
                ];
                $mail = addToMailQueue($data);
            } else {
                $mail = true; // the template is disabled - nothing to send, and nothing to report as a failure either
            }

            // Error handling
            if ($mail !== true) {
                mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Mail', notification = 'Failed to send email to $email'");
                mysqli_query($mysqli, "INSERT INTO logs SET log_type = 'Mail', log_action = 'Error', log_description = 'Failed to send email to $email regarding $subject. $mail'" . rivetLogClockSql($mysqli));
            }
            //End Mail IF
          };
        }

        // IT-RT2-AUTH-7: without fastcgi_finish_request() (php -S, Apache mod_php) the deferred job still delays the response of a known address. An unknown
        // (or throttled) address then runs a decoy of the same shape: the same kinds of statement against user 0, which change nothing.
        if ($reset_job === null && !function_exists('fastcgi_finish_request')) {
            $reset_job = static function () use ($mysqli, $company_name, $company_phone, $config_ticket_from_email): void {
                $dummy = hash('sha256', randomString(32));
                mysqli_query($mysqli, "UPDATE users SET user_password_reset_token = '$dummy', user_password_reset_token_expire = (NOW() + INTERVAL 1 HOUR) WHERE user_id = 0 LIMIT 1");
                mysqli_query($mysqli, "INSERT INTO logs (log_type, log_action, log_description) SELECT 'Contact', 'Modify', 'decoy' FROM DUAL WHERE 1 = 0");
                renderMailTemplate($mysqli, 'password_reset', ['contact_name' => 'x', 'company_name' => $company_name, 'company_phone' => $company_phone, 'from_email' => $config_ticket_from_email, 'portal_link' => 'https://example.invalid/']);
                mysqli_query($mysqli, "SELECT COUNT(*) FROM email_queue WHERE email_id = 0");
            };
        }
        $_SESSION['login_message'] = "If your account exists, a reset link is on its way. Please allow a few minutes for it to reach you.";
        if ($reset_job !== null) {
            register_shutdown_function(static function () use ($reset_job): void {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                try {
                    $reset_job();
                } catch (\Throwable $e) { /* nothing to show the visitor; the mail queue / log rows are the record */ }
            });
        }

    /*
     * Link is being used - Perform password reset
     */
    } elseif (isset($_POST['password_reset_set_password'])) {

        $reset_fields_ok = isset($_POST['new_password']) && isset($_POST['email']) && isset($_POST['token']) && isset($_POST['client']);
        if (!$reset_fields_ok) {
            $_SESSION['login_message'] = WORDING_ERROR;
        }

        $token = sanitizeInput($_POST['token'] ?? '');
        $token_hash = mysqli_real_escape_string($mysqli, hash('sha256', $token));
        $email = sanitizeInput($_POST['email'] ?? '');
        $client = intval($_POST['client'] ?? 0);

        // Query user
        $sql = mysqli_query($mysqli, "SELECT * FROM users LEFT JOIN contacts ON user_id = contact_user_id WHERE user_email = '$email' AND user_password_reset_token = '$token_hash' AND user_password_reset_token_expire > NOW() AND contact_client_id = $client AND user_auth_method = 'local' AND user_type = 2 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1");
        $user_row = mysqli_fetch_assoc($sql);
        $contact_id = intval($user_row['contact_id'] ?? 0);
        $user_id = intval($user_row['user_id'] ?? 0);
        $name = sanitizeInput($user_row['contact_name'] ?? '');

        // Ensure the token is correct
        if ($reset_fields_ok && $user_row && hash_equals((string)$user_row['user_password_reset_token'], hash('sha256', $token))) {

            // The reset must meet the same password policy as a signed-in change (IT-DS-44). A rejected password keeps the link valid so the
            // person can try again; the link is only spent by a successful reset.
            require_once '../includes/security_policy.php';
            $reset_password = (string) $_POST['new_password'];
            $reset_policy_error = $reset_password === '' ? 'Enter a new password.' : secPasswordPolicyError($reset_password, ['name' => $user_row['contact_name'] ?? '', 'email' => $user_row['user_email'] ?? '', 'username' => $user_row['user_email'] ?? ''], $mysqli);
            if ($reset_policy_error !== null) {
                $_SESSION['login_message'] = $reset_policy_error;
                goto reset_page;
            }

            // Set password, invalidate token, logging. IT-RT-IT-AUTH-2: the UPDATE is keyed on the token itself and spends it in the same statement, so of
            // several parallel POSTs with one link exactly one changes the password (the others see 0 affected rows and are refused).
            $password = secPasswordHash($reset_password);
            $spent_hash = mysqli_real_escape_string($mysqli, hash('sha256', $token));
            mysqli_query($mysqli, "UPDATE users SET user_password = '$password', user_password_reset_token = NULL, user_password_reset_token_expire = NULL WHERE user_id = $user_id AND user_password_reset_token = '$spent_hash' AND user_password_reset_token_expire > NOW() LIMIT 1");
            if (mysqli_affected_rows($mysqli) !== 1) {
                $_SESSION['login_message'] = WORDING_ERROR;
                goto reset_page;
            }
            // A reset ends every existing session of this login and its remember-me tokens (IT-DS-118).
            require_once '../includes/security_sessions.php';
            secSessionsOnPasswordChange($mysqli, $user_id, null);
            userRevokeBearerCredentials($mysqli, (int) $user_id);   // employee API tokens end with the old password (IT-DS-109, IT-DS-17)
            mysqli_query($mysqli, "INSERT INTO logs SET log_type = 'Contact User', log_action = 'Modify', log_description = 'Reset portal password for $email.', log_ip = '$ip', log_user_agent = '$user_agent', log_client_id = $client, log_user_id = $user_id" . rivetLogClockSql($mysqli));

            // Send confirmation email
            $mt = renderMailTemplate($mysqli, 'password_changed', [
                'contact_name' => $name, 'company_name' => $company_name, 'company_phone' => $company_phone,
                'from_email' => $config_ticket_from_email,
            ]);
            $subject = $mt['subject'] ?? '';
            $body = $mt['body'] ?? '';

            if ($mt !== null) {
                $data = [
                    [
                        'from' => $config_mail_from_email,
                        'from_name' => $config_mail_from_name,
                        'recipient' => (string) ($user_row['user_email'] ?? ''),
                        'recipient_name' => $name,
                        'subject' => $subject,
                        'body' => $body
                    ]
                ];

                $mail = addToMailQueue($data);
            } else {
                $mail = true;
            }

            // Error handling
            if ($mail !== true) {
                mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Mail', notification = 'Failed to send email to $email'");
                mysqli_query($mysqli, "INSERT INTO logs SET log_type = 'Mail', log_action = 'Error', log_description = 'Failed to send email to $email regarding $subject. $mail'" . rivetLogClockSql($mysqli));
            }

            // Redirect to login page
            $_SESSION['login_message'] = "Password reset successfully!";
            header("Location: /login.php");
            exit();

        } else {
            $_SESSION['login_message'] = WORDING_ERROR;
        }

    }

}

reset_page:
?>

<!DOCTYPE html>
<?php
/* ---------------------------------------------------------------------------
   TABLER CENTRED-PAGE SHELL (client portal password reset).

   This page used AdminLTE 4's .login-page / .login-box / .login-card-body /
   .login-box-msg for full-viewport centring. NO first-party CSS ever provided
   those, so removing adminlte.min.css without a replacement would have left the
   card unstyled at the top left. Tabler's centred-page pattern replaces them:

       body.d-flex.flex-column
         > div.page.page-center.min-vh-100   <- .page is display:flex/column,
                                                .page-center adds
                                                justify-content:center, and
                                                .min-vh-100 supplies the viewport
                                                height to centre within (Tabler's
                                                .page uses min-height:100%, which
                                                needs an explicit height chain
                                                this standalone page lacks).
           > div.container.container-tight   <- narrow centred column

   *** WHY THIS PAGE USES CLASSES ONLY, NEVER INLINE CSS ***
   Line 7 of this file sends `Content-Security-Policy: default-src 'self'` with
   no style-src of its own, so style-src falls back to default-src = 'self'.
   That forbids BOTH <style> blocks and style="" attributes on this page (unlike
   login.php, which explicitly allows 'unsafe-inline' for styles). Every rule
   below therefore has to come from a linked stylesheet, which is why this page
   accepts Tabler's stock .container-tight width instead of the 400px override
   login.php applies in its own <style> block. Do not add inline CSS here - it
   will be silently dropped by the browser, and the layout will look broken only
   in production where the header is actually sent.

   The reset logic above (token verification, hash_equals, mail queue, logging)
   and the two form branches below are untouched - this is a shell swap.
   .btn-block and .input-group-append are self-hosted in css/itflow_bs5_bridge.css
   (lines ~248 and ~262), not AdminLTE, so the inputs and buttons need no edit.
   --------------------------------------------------------------------------- */
?>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo nullable_htmlentities($company_name_display); ?> | Password Reset</title>

    <!-- Tell the browser to be responsive to screen width -->
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">

    <!-- Font Awesome -->
    <link rel="stylesheet" href="../plugins/fontawesome-free/css/all.min.css">

    <!--
    Favicon
    If Fav Icon exists else use the default one
    -->
    <?php if(file_exists('../uploads/favicon.ico')) { ?>
        <link rel="icon" type="image/x-icon" href="../uploads/favicon.ico">
    <?php } else { /* no uploaded favicon: the product icon (includes/branding.php) */ ?>
        <link rel="icon" href="/favicon.ico" sizes="32x32">
        <link rel="icon" href="<?= htmlspecialchars(APP_FAVICON_URL) ?>" type="image/svg+xml">
    <?php } ?>

    <!-- Core stack: Tabler 1.5 (vendored, self-contained - zero @font-face, and
         all 28 url() refs are inline data: SVGs. That self-containment is what
         makes it usable under this page's strict default-src 'self' policy,
         which permits no external font or image host at all).
         Tabler bundles its own Bootstrap 5 build, so
         plugins/bootstrap5/css/bootstrap.min.css and
         plugins/adminlte4/css/adminlte.min.css are both gone. -->
    <link rel="stylesheet" href="../plugins/tabler/css/tabler.min.css">

    <!-- Theme: BS5 bridge (self-hosted components + app shims) THEN the custom
         theme THEN the design layer. -->
    <link rel="stylesheet" href="../css/itflow_bs5_bridge.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_bs5_bridge.css') ?>">
    <link rel="stylesheet" href="../css/itflow_custom.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_custom.css') ?>">
    <link rel="stylesheet" href="../css/itflow_custom.edition.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_custom.edition.css') ?>">
    <link rel="stylesheet" href="../css/itflow_design.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_design.css') ?>">
    <link rel="stylesheet" href="../css/itflow_design.edition.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_design.edition.css') ?>">

    <!-- Token seam: maps this app's --if-* / --color-* tokens onto Tabler's --tblr-*. -->
    <link rel="stylesheet" href="../css/itflow.bind-tabler.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow.bind-tabler.css') ?>">

</head>

<body class="d-flex flex-column">
<div class="page page-center min-vh-100">
    <div class="container container-tight py-4">

        <div class="text-center mb-4">
            <div class="h2 mb-1"><b><?php echo nullable_htmlentities($company_name_display); ?></b></div>
            <div class="text-muted">Password Reset</div>
        </div>

        <div class="card card-md">
            <div class="card-body">

            <form method="post">

                <?php
                /*
                 * Password reset form
                 */
                if (isset($_GET['token']) && isset($_GET['email']) && isset($_GET['client'])) {

                    $token = sanitizeInput($_GET['token']);
                    $email = sanitizeInput($_GET['email']);
                    $client = intval($_GET['client']);

                    $token_hash_get = mysqli_real_escape_string($mysqli, hash('sha256', $token));
                    $sql = mysqli_query($mysqli, "SELECT * FROM users LEFT JOIN contacts ON user_id = contact_user_id WHERE user_email = '$email' AND user_password_reset_token = '$token_hash_get' AND user_password_reset_token_expire > NOW() AND contact_client_id = $client LIMIT 1");
                    $user_row = mysqli_fetch_assoc($sql);

                    // Sanity check
                    if ($user_row && hash_equals((string)$user_row['user_password_reset_token'], hash('sha256', $token))) { ?>

                        <p class="text-secondary small">Choose a new password. It must be at least 8 characters.</p>

                        <div class="input-group mb-3">
                            <input type="password" class="form-control" placeholder="New Password" aria-label="New password" name="new_password" required minlength="8" autocomplete="new-password" autofocus>
                            <div class="input-group-append">
                                <div class="input-group-text">
                                    <span class="fas fa-lock"></span>
                                </div>
                            </div>
                        </div>

                        <input type="hidden" name="token" value="<?php echo nullable_htmlentities($token); ?>">
                        <input type="hidden" name="email" value="<?php echo nullable_htmlentities((string) $user_row['user_email']); ?>">
                        <input type="hidden" name="client" value="<?php echo $client; ?>">

                        <button type="submit" class="btn btn-primary w-100 mb-3" name="password_reset_set_password">Reset password</button>


                    <?php } else {

                        $_SESSION['login_message'] = WORDING_ERROR;

                    }


                    /*
                     * Else: Just show the form to request a reset token email
                     */
                } else { ?>

                    <p class="text-secondary small">Enter the email address on your department portal account. If it matches, we will email you a link to choose a new password.</p>

                    <div class="input-group mb-3">
                        <input type="email" class="form-control" placeholder="Registered Department Email" aria-label="Registered department email" name="email" required autofocus>
                        <div class="input-group-append">
                            <div class="input-group-text">
                                <span class="fas fa-envelope"></span>
                            </div>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 mb-3" name="password_reset_email_request">Reset my password</button>

                <?php }
                ?>

            </form>

            <?php
            /* Was <p class="login-box-msg text-danger">. .login-box-msg was an
               AdminLTE class (display:block; margin:0; padding:0 20px 20px;
               text-align:center) with no first-party replacement, so it is
               expressed with Bootstrap utilities instead. Same look, no
               dependency on adminlte.min.css. */
            ?>
            <?php
            // Show feedback from session: the two good-news messages in green, everything else (errors) in red
            $login_msg = (string) ($_SESSION['login_message'] ?? '');
            unset($_SESSION['login_message']);
            $login_msg_ok = ($login_msg !== '' && $login_msg !== WORDING_ERROR && (str_starts_with($login_msg, 'If your account exists') || str_starts_with($login_msg, 'Password reset successfully')));
            if ($login_msg !== '') { ?>
                <p class="text-center <?= $login_msg_ok ? 'text-success' : 'text-danger' ?>" role="alert"><?= nullable_htmlentities($login_msg) ?></p>
            <?php } ?>

            <a href="/login.php">Back to login</a>


            </div>
            <!-- /.card-body -->

        </div>
        <!-- /.card -->

    </div>
    <!-- /.container-tight -->
</div>
<!-- /.page.page-center -->

<!-- jQuery -->
<script src="../plugins/jquery/jquery.min.js"></script>

<!-- Bootstrap 5 (bundle includes Popper) -->
<script src="../plugins/bootstrap5/js/bootstrap.bundle.min.js"></script>
<script src="../js/rivet_dialog.js"></script>

<?php
/* plugins/adminlte4/js/adminlte.min.js is GONE. It only ever exported
   CardWidget, DirectChat, FullScreen, Layout, PushMenu and Treeview - none of
   which exist on a password-reset page - and nothing here ever called the
   adminlte.* API. Its CSS is replaced by Tabler above. */
?>

<!-- Prevents resubmit on refresh or back -->
<script src="../js/login_prevent_resubmit.js"></script>

<script src="/js/a11y.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/a11y.js') ?>" defer></script>
</body>
</html>
