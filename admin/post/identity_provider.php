<?php

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_identity_provider'])) {

    validateCSRFToken($_POST['csrf_token']);

    $azure_client_id = sanitizeInput($_POST['azure_client_id']);
    $azure_secret = trim((string) ($_POST['azure_client_secret'] ?? ''));
    if ($azure_secret !== '') {
        $azure_client_secret = mysqli_real_escape_string($mysqli, encryptSetting($azure_secret));
        mysqli_query($mysqli,"UPDATE settings SET config_azure_client_id = '$azure_client_id', config_azure_client_secret = '$azure_client_secret' WHERE company_id = 1");
    } else {
        mysqli_query($mysqli,"UPDATE settings SET config_azure_client_id = '$azure_client_id' WHERE company_id = 1");
    }

    logAction("Settings", "Edit", "$session_name edited identity provider settings");

    flash_alert("Identity Provider Settings updated");

    redirect();

}

if (isset($_POST['edit_oidc_provider'])) {
    validateCSRFToken($_POST['csrf_token']);
    require_once __DIR__ . '/../../includes/oidc_portal.php';

    $enabled = isset($_POST['oidc_enabled']) ? 1 : 0;
    $linkByEmail = isset($_POST['oidc_link_by_email']) ? 1 : 0;
    $requireVerified = isset($_POST['oidc_require_verified_email']) ? 1 : 0;
    $agentEnabled = isset($_POST['oidc_agent_enabled']) ? 1 : 0;
    $issuer = trim((string) ($_POST['oidc_issuer'] ?? ''));
    $clientId = trim((string) ($_POST['oidc_client_id'] ?? ''));
    $newSecret = trim((string) ($_POST['oidc_client_secret'] ?? ''));
    // IT-DS-179: the allow-list of internal IdP hosts (platform setting, no migration); saved first so the check below can use it
    $allowHosts = preg_split('/[\s,]+/', strtolower(trim((string) ($_POST['oidc_private_hosts_allow'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $allowHosts = array_values(array_unique(array_filter($allowHosts, static fn ($h) => preg_match('/^[a-z0-9]([a-z0-9.\-]{0,251}[a-z0-9])?$/', $h) === 1)));
    \ITFlow\Platform\PlatformSettings::set($mysqli, 'oidc_private_hosts_allow', implode(',', array_slice($allowHosts, 0, 10)));
    $stored = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_oidc_client_secret, config_oidc_issuer FROM settings WHERE company_id = 1"));
    // IT-DS-35: the stored client secret was entered for the old issuer; it is never sent to a different one. Type it again.
    require_once __DIR__ . '/../../includes/integration_retarget.php';
    $oidcRetargeted = integrationRetargeted((string) ($stored['config_oidc_issuer'] ?? ''), $issuer);
    if ($oidcRetargeted && $newSecret === '') {
        $stored['config_oidc_client_secret'] = '';
    }

    if (strlen($issuer) > 255 || strlen($clientId) > 255 || strlen($newSecret) > 1000
        || ($issuer !== '' && !portalOidcIssuerValid($issuer))) {
        flash_alert('Enter a valid HTTPS issuer URL, client ID and secret.', 'error');
        redirect();
    }
    if ($enabled) {
        if ($issuer === '' || $clientId === '' || ($newSecret === '' && empty($stored['config_oidc_client_secret']))) {
            flash_alert('Issuer URL, client ID and client secret are required to enable OpenID Connect.', 'error');
            redirect();
        }
        try {
            portalOidcDiscovery($issuer, true);
        } catch (Throwable $e) {
            flash_alert('Could not verify this provider\'s OpenID discovery document. Settings were not enabled.', 'error');
            redirect();
        }
    }

    $stmt = $mysqli->prepare("UPDATE settings SET config_oidc_enabled = ?, config_oidc_link_by_email = ?, config_oidc_require_verified_email = ?, config_oidc_agent_enabled = ?,
        config_oidc_issuer = ?, config_oidc_client_id = ? WHERE company_id = 1");
    $stmt->bind_param('iiiiss', $enabled, $linkByEmail, $requireVerified, $agentEnabled, $issuer, $clientId);
    $stmt->execute();
    if ($oidcRetargeted && $newSecret === '') {
        $mysqli->query("UPDATE settings SET config_oidc_client_secret = '' WHERE company_id = 1");
        flash_alert('The issuer changed, so the stored client secret was removed. Enter the client secret again.', 'warning');
        redirect();
    }
    if ($newSecret !== '') {
        $encrypted = encryptSetting($newSecret);
        $stmt = $mysqli->prepare("UPDATE settings SET config_oidc_client_secret = ? WHERE company_id = 1");
        $stmt->bind_param('s', $encrypted);
        $stmt->execute();
    }
    logAction('Settings', 'Edit', "$session_name edited OpenID Connect provider settings");
    flash_alert('OpenID Connect settings updated');
    redirect();
}
