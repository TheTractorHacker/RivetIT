<?php
require_once "../../config.php";
require_once "../../functions.php";
require_once "../../includes/check_login.php";
require_once '../../plugins/totp/totp.php'; //TOTP MFA Lib

// Get Company Logo
$sql = mysqli_query($mysqli, "SELECT company_logo FROM companies");
$row = mysqli_fetch_assoc($sql);
$company_logo = nullable_htmlentities($row['company_logo']);


// IT-DS-4: an account that already has MFA is never handed a fresh seed here (it would let a session rider replace the factor)
if (!empty($session_token)) {
    header('Location: /agent/user/user_security.php');
    exit;
}

// Only generate the token once and store it in session:
if (empty($_SESSION['mfa_token'])) {
    $token = key32gen();
    $_SESSION['mfa_token'] = $token;
}
$token = $_SESSION['mfa_token'];

// Generate QR Code
// The label is display-only (the authenticator app shows it); the secret alone drives the codes.
// IT-DS-103: the QR is rendered in-process (data: URI) so the seed never travels in a URL / access log
require_once __DIR__ . '/../../includes/qr_data_uri.php';
$data = "otpauth://totp/" . rawurlencode(APP_NAME) . ":$session_email?secret=$token";

?>

<!DOCTYPE html>
<?php
/* ---------------------------------------------------------------------------
   TABLER CENTRED-PAGE SHELL (MFA enrolment enforcement).

   This is a standalone interstitial: an agent who is authenticated but has not
   yet enrolled in TOTP is parked here, so it deliberately includes none of the
   app shell (no header.php, no sidebar, no top nav) and closes everything it
   opens itself.

   It used AdminLTE 4's .login-page / .login-box / .login-card-body /
   .login-box-msg for full-viewport centring. NO first-party CSS ever provided
   those, so dropping adminlte.min.css without a replacement would have left the
   QR card glued to the top left. Tabler's centred-page pattern replaces them:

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

   The TOTP secret handling, the session-pinned token, the CSRF hidden field and
   the POST target are untouched - this is a shell swap.
   --------------------------------------------------------------------------- */
?>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
    <meta name="robots" content="noindex">

    <title>MFA Enforcement | <?php echo $session_company_name; ?></title>

    <!--
    Favicon
    If Fav Icon exists else use the default one
    -->
    <?php if(file_exists('../../uploads/favicon.ico')) { ?>
        <link rel="icon" type="image/x-icon" href="../../uploads/favicon.ico">
    <?php } else { ?>
        <link rel="icon" type="image/svg+xml" href="<?= nullable_htmlentities(APP_FAVICON_URL) ?>">
    <?php } ?>

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="../../plugins/fontawesome-free/css/all.min.css">

    <!-- Core stack: Tabler 1.5 (vendored, self-contained). Tabler bundles its own
         Bootstrap 5 build, so plugins/bootstrap5/css/bootstrap.min.css and
         plugins/adminlte4/css/adminlte.min.css are both gone. Only the CSS is
         Tabler's - plugins/tabler/js/tabler.min.js is NOT shipped (it exports
         window.tabler, not window.bootstrap, and self-wires the data-bs-toggle
         data-api, which would double-wire the tooltips initialised below);
         bootstrap.bundle.min.js is kept. -->
    <link rel="stylesheet" href="../../plugins/tabler/css/tabler.min.css">
    <link href="../../plugins/toastr/toastr.min.css" rel="stylesheet">

    <!-- Theme: BS5 bridge (self-hosted components + app shims) THEN the custom
         theme THEN the design layer. -->
    <link rel="stylesheet" href="../../css/itflow_bs5_bridge.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_bs5_bridge.css') ?>">
    <link rel="stylesheet" href="../../css/itflow_custom.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_custom.css') ?>">
    <link rel="stylesheet" href="../../css/itflow_custom.edition.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_custom.edition.css') ?>">
    <link rel="stylesheet" href="../../css/itflow_design.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_design.css') ?>">
    <link rel="stylesheet" href="../../css/itflow_design.edition.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow_design.edition.css') ?>">

    <!-- Token seam: maps this app's --if-* / --color-* tokens onto Tabler's --tblr-*. -->
    <link rel="stylesheet" href="../../css/itflow.bind-tabler.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/itflow.bind-tabler.css') ?>">

    <!-- jQuery -->
    <script src="../../plugins/jquery/jquery.min.js"></script>
    <script src="../../plugins/toastr/toastr.min.js"></script>

</head>
<body class="d-flex flex-column">
    <?php require_once "../../includes/inc_alert_feedback.php"; ?>
    <div class="page page-center min-vh-100">
        <div class="container container-tight py-4">

            <?php
            /* Was <div class="login-logo">. AdminLTE's .login-logo was
               font-size:2.1rem; font-weight:300; text-align:center;
               margin-bottom:.9rem - expressed here with Bootstrap utilities so
               it no longer depends on adminlte.min.css. Likewise .text-bold
               (AdminLTE) becomes .fw-bold (Bootstrap 5); neither
               css/itflow_bs5_bridge.css nor Tabler defines .text-bold. */
            ?>
            <div class="text-center fs-2 fw-light mb-3">
                <?php if (!empty($company_logo)) { ?>
                    <img alt="<?= nullable_htmlentities($company_name ?? $session_company_name) ?> logo" style="max-height:110px;max-width:min(100%,380px);width:auto;height:auto" class="img-fluid" src="<?php echo "../../uploads/settings/$company_logo"; ?>">
                <?php } else { ?>
                    <img src="<?= nullable_htmlentities(APP_LOGO_MARK_URL) ?>" alt="" width="40" height="40" class="me-2 align-middle"><span class="fw-bold align-middle"><?= nullable_htmlentities(APP_NAME) ?></span>
                <?php } ?>
            </div>

            <div class="card card-md">
                <div class="card-body text-center">

                    <?php
                    /* Was <p class="login-box-msg">, another AdminLTE-only class
                       (display:block; margin:0; padding:0 20px 20px;
                       text-align:center) with no first-party replacement. */
                    ?>
                    <h2 class="h3 text-center mb-1">Set up two-factor authentication</h2>
                    <p class="text-center text-muted mb-3">Your administrator requires it. Scan the code with an authenticator app, then type the 6-digit code it shows.</p>

                    <form action="post.php" method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?>">

                        <img src="<?php echo htmlspecialchars(qrPngDataUri($data), ENT_QUOTES); ?>" data-bs-toggle="tooltip" title="Scan QR code into your MFA App">

                        <p>
                            <small data-bs-toggle="tooltip" title="Can't Scan? Copy and paste this code into your app"><?php echo $token; ?></small>
                            <button type="button" class='btn btn-sm clipboardjs' data-clipboard-text='<?php echo $token; ?>'><i class='far fa-copy text-secondary'></i></button>
                        </p>

                        <div class="input-group mb-3">
                            <input type="text" class="form-control" inputmode="numeric" pattern="[0-9]*" minlength="6" maxlength="6" name="verify_code" placeholder="Enter 6 digit code to verify MFA" required>
                            <div class="input-group-append">
                                <div class="input-group-text">
                                    <span class="fas fa-lock"></span>
                                </div>
                            </div>
                        </div>

                        <div class="input-group mb-3">
                            <input type="password" class="form-control" name="current_password" autocomplete="current-password" placeholder="Your current password" required>
                        </div>

                        <button type="submit" name="enable_mfa" class="btn btn-primary w-100 mb-3"><i class="fa fa-check me-2"></i>Enable MFA</button>
                    </form>
                    <a href="<?= nullable_htmlentities(logoutUrl('/agent/user/post.php')) ?>" class="small text-muted">Sign out instead</a>

                </div>
                <!-- /.card-body -->
            </div>
            <!-- /.card -->

        </div>
        <!-- /.container-tight -->
    </div>
    <!-- /.page.page-center -->

    <!-- REQUIRED SCRIPTS -->

    <!-- Bootstrap 5 (bundle includes Popper) -->
    <script src="../../plugins/bootstrap5/js/bootstrap.bundle.min.js"></script>
    <script src="../../js/rivet_dialog.js"></script>

    <!-- Custom js-->
    <script src="../../plugins/clipboardjs/clipboard.min.js"></script>

    <script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">

    // Slide alert up after 4 secs
    $("#alert").fadeTo(5000, 500).slideUp(500, function(){
        $("#alert").slideUp(500);
    });

    // Tooltips & popovers (Bootstrap 5, vanilla)
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
        bootstrap.Tooltip.getOrCreateInstance(el);
    });
    document.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
        bootstrap.Popover.getOrCreateInstance(el, { container: 'body' });
    });

    // Clipboard copy with BS5 tooltip feedback
    var clipboard = new ClipboardJS('.clipboardjs');

    function flashTooltip(el, message) {
        var tip = bootstrap.Tooltip.getOrCreateInstance(el, { trigger: 'manual', placement: 'bottom', title: message });
        tip.setContent({ '.tooltip-inner': message });
        tip.show();
        setTimeout(function () { tip.hide(); }, 1000);
    }

    clipboard.on('success', function(e) {
        flashTooltip(e.trigger, 'Copied!');
        e.clearSelection();
    });

    clipboard.on('error', function(e) {
        flashTooltip(e.trigger, 'Failed!');
    });

    </script>

<script src="/js/a11y.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/a11y.js') ?>" defer></script>
</body>

</html>
