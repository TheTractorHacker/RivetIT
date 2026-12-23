<?php
defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

// Master on/off switch only. Deliberately touches nothing but config_comet_enabled, so it can be flipped
// without the URL/user/password/TOTP fields and never wipes saved credentials or mappings.
if (isset($_POST['save_comet_module_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $enabled = isset($_POST['config_comet_enabled']) ? 1 : 0;
    mysqli_query($mysqli, "UPDATE settings SET config_comet_enabled=$enabled WHERE company_id=1");
    logAction('Settings', 'Edit', "$session_name " . ($enabled ? 'enabled' : 'disabled') . " Comet Backup integration");
    flash_alert($enabled ? 'Comet Backup integration enabled' : 'Comet Backup integration disabled');
    redirect();
}

if (isset($_POST['save_comet_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $url        = sanitizeInput($_POST['config_comet_server_url']);
    $user       = sanitizeInput($_POST['config_comet_admin_user']);
    $auto_ticket= isset($_POST['config_comet_auto_ticket']) ? 1 : 0;

    // Webhook secret is shown/edited as plain text (the admin needs to copy it into
    // Comet Server's webhook config), so it's always saved as submitted - encrypted
    // at rest, unlike password/TOTP which are write-only (blank = keep existing).
    $webhook_secret = mysqli_real_escape_string($mysqli, encryptSetting(sanitizeInput($_POST['config_comet_webhook_secret'] ?? '')));

    // a secret that can't be read was shown as an empty field: empty keeps it
    require_once __DIR__ . '/../../includes/security_crypto.php';
    $stored_hook = (string) (mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_comet_webhook_secret FROM settings WHERE company_id=1"))['config_comet_webhook_secret'] ?? '');
    if (trim((string) ($_POST['config_comet_webhook_secret'] ?? '')) === '' && secUnreadable($stored_hook)) {
        $webhook_secret = mysqli_real_escape_string($mysqli, $stored_hook);
    }

    // IT-DS-35: the stored admin password / TOTP secret were entered for the old Comet address; a new address never receives them. Type them again.
    require_once __DIR__ . '/../../includes/integration_retarget.php';
    $old_comet = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_comet_server_url FROM settings WHERE company_id=1"));
    $comet_retargeted = integrationRetargeted((string) ($old_comet['config_comet_server_url'] ?? ''), (string) $_POST['config_comet_server_url']);

    // Build SET clause — only update password/totp if provided (blank = keep existing)
    $set = "config_comet_server_url='$url', config_comet_admin_user='$user', config_comet_auto_ticket=$auto_ticket, config_comet_webhook_secret='$webhook_secret'";

    if (!empty(trim($_POST['config_comet_admin_pass']))) {
        $pass = mysqli_real_escape_string($mysqli, encryptSetting(trim($_POST['config_comet_admin_pass'])));
        $set .= ", config_comet_admin_pass='$pass'";
    }
    if (!empty(trim($_POST['config_comet_totp_secret']))) {
        $totp = mysqli_real_escape_string($mysqli, encryptSetting(trim($_POST['config_comet_totp_secret'])));
        $set .= ", config_comet_totp_secret='$totp'";
    }
    if ($comet_retargeted) {
        if (empty(trim($_POST['config_comet_admin_pass']))) { $set .= ", config_comet_admin_pass=''"; }
        if (empty(trim($_POST['config_comet_totp_secret']))) { $set .= ", config_comet_totp_secret=''"; }
    }
    mysqli_query($mysqli, "UPDATE settings SET $set WHERE company_id=1");
    // IT-DS-136: certificate verification switch and optional CA bundle path (platform settings)
    \ITFlow\Platform\PlatformSettings::set($mysqli, 'comet_verify_tls', isset($_POST['comet_verify_tls']) ? '1' : '0');
    $ca_bundle = trim((string) ($_POST['comet_ca_bundle'] ?? ''));
    if ($ca_bundle !== '' && (strlen($ca_bundle) > 500 || !preg_match('~^/[A-Za-z0-9._/\-]+$~', $ca_bundle) || str_contains($ca_bundle, '..'))) {
        flash_alert('CA bundle path not saved: use an absolute path such as /etc/ssl/certs/comet-ca.pem', 'error');
        $ca_bundle = '';
    }
    \ITFlow\Platform\PlatformSettings::set($mysqli, 'comet_ca_bundle', $ca_bundle);
    // Clear cached session key so it's re-fetched with new credentials
    mysqli_query($mysqli, "DELETE FROM comet_session_cache WHERE id=1");
    logAction('Settings', 'Edit', "$session_name updated Comet Backup settings");
    flash_alert($comet_retargeted && (empty(trim($_POST['config_comet_admin_pass'])) || empty(trim($_POST['config_comet_totp_secret'])))
        ? 'Comet settings saved. The server address changed, so the stored admin password and 2FA secret were removed. Enter them again.' : 'Comet settings saved', $comet_retargeted ? 'warning' : 'success');
    redirect();
}

if (isset($_POST['save_comet_maps'])) {
    validateCSRFToken($_POST['csrf_token']);
    // Delete all existing maps then re-insert
    mysqli_query($mysqli, "DELETE FROM comet_client_map");
    foreach (($_POST['comet_map'] ?? []) as $client_id => $comet_username) {
        $cid  = intval($client_id);
        $uname = sanitizeInput($comet_username);
        if ($cid > 0 && !empty($uname)) {
            mysqli_query($mysqli, "INSERT INTO comet_client_map SET map_client_id=$cid, map_comet_username='$uname' ON DUPLICATE KEY UPDATE map_comet_username='$uname'");
        }
    }
    logAction('Settings', 'Edit', "$session_name updated Comet client mappings");
    flash_alert('Department mappings saved');
    redirect();
}
