<?php

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

use ITFlow\Directory\FieldMapping;
use ITFlow\Integrations\Google\GoogleDirectoryClient;
use ITFlow\Integrations\Google\GoogleDirectoryMapper;
use ITFlow\Integrations\Microsoft\GraphClient;
use ITFlow\Integrations\Microsoft\IntuneAssetMapper;
use ITFlow\Integrations\Microsoft\MicrosoftDirectoryMapper;
use ITFlow\Integrations\Odoo\OdooConnectorFactory;
use ITFlow\Integrations\Odoo\OdooDirectoryMapper;

// Save module on/off toggle (nav visibility only - independent of
// microsoft_integrations' own enabled/intune_sync_enabled flags below)
if (isset($_POST['save_intune_module_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    $enabled = isset($_POST['config_module_enable_intune']) ? 1 : 0;
    mysqli_query($mysqli, "UPDATE settings SET config_module_enable_intune=$enabled WHERE company_id=1");
    logAction('Settings', 'Edit', "$session_name " . ($enabled ? 'enabled' : 'disabled') . " the Intune Devices module");
    flash_alert($enabled ? 'Intune Devices module enabled' : 'Intune Devices module disabled');
    redirect();
}

// Separate, off-by-default switch for account WRITES (workflow Entra actions). Administrators only: it widens what the app registration is used for.
if (isset($_POST['save_entra_write_setting'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    if (empty($session_is_admin)) {
        flash_alert('Only an administrator can change this setting', 'error');
        redirect();
    }
    $allow = isset($_POST['config_entra_allow_writes']) ? 1 : 0;
    mysqli_query($mysqli, "UPDATE settings SET config_entra_allow_writes = $allow WHERE company_id = 1");
    logAction('Settings', 'Edit', "$session_name " . ($allow ? 'ALLOWED' : 'disallowed') . (" " . APP_NAME . " to change Entra accounts"));
    flash_alert($allow ? (APP_NAME . ' may now change Entra accounts through lifecycle workflow tasks') : 'Entra account changes are switched off', $allow ? 'warning' : 'success');
    redirect();
}

if (isset($_POST['save_microsoft_integration'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $tenant_id = sanitizeInput($_POST['tenant_id'] ?? '');
    $client_id = sanitizeInput($_POST['client_id'] ?? '');
    // Each of these three is a REAL checkbox (submitted only when checked,
    // literal "1") on the tab that owns it, and a HIDDEN passthrough
    // (always submitted, literal "1" or "0") on the OTHER tab's form - see
    // admin/settings_integrations.php around msDirectorySyncEnabled/
    // msIntuneSyncEnabled. A hidden field is present in $_POST regardless
    // of its value, so isset() alone is always true for it - checking only
    // presence made saving EITHER tab silently force the OTHER tab's
    // setting back to enabled even when its hidden value was "0". Checking
    // the actual submitted value (not just presence) is correct for both
    // shapes: a checked checkbox submits "1", an unchecked one is absent
    // (isset false -> 0), and a hidden passthrough submits its real "1"/"0"
    // literally either way.
    $enabled = (isset($_POST['enabled']) && $_POST['enabled'] === '1') ? 1 : 0;
    $intune_sync_enabled = (isset($_POST['intune_sync_enabled']) && $_POST['intune_sync_enabled'] === '1') ? 1 : 0;
    $directory_sync_enabled = (isset($_POST['directory_sync_enabled']) && $_POST['directory_sync_enabled'] === '1') ? 1 : 0;

    $existing = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT microsoft_integration_id FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));

    $secret_sql = '';
    $ms_secret_dropped = false;
    $expiry_sql = '';
    if (!empty($_POST['client_secret'])) {
        $secret_enc = mysqli_real_escape_string($mysqli, encryptSetting(trim($_POST['client_secret'])));
        $secret_sql = ", client_secret_enc = '$secret_enc'";
        // The recorded expiry belonged to the OLD secret: forget it unless a new date comes with this form.
        $expiry_sql = ", secret_expires_at = NULL, secret_expiry_source = NULL";
    }
    // The connection form carries the expiry date of the client secret (the Intune tab's slim form does not, and then leaves it alone).
    if (isset($_POST['secret_expires_at'])) {
        $posted_expiry = trim((string) $_POST['secret_expires_at']);
        if ($posted_expiry === '') {
            $expiry_sql = ", secret_expires_at = NULL, secret_expiry_source = NULL";
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $posted_expiry) && strtotime($posted_expiry) !== false) {
            $expiry_sql = ", secret_expires_at = '" . mysqli_real_escape_string($mysqli, $posted_expiry) . "', secret_expiry_source = 'manual'";
        }
    }

    if ($existing) {
        $id = intval($existing['microsoft_integration_id']);
        // A new secret or a different tenant/client must never reuse the old app's cached access token.
        $prev_ms = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT tenant_id, client_id FROM microsoft_integrations WHERE microsoft_integration_id = $id"));
        // IT-DS-35: the stored client secret belongs to one tenant and application. When either changes it is not reused for the new ones: it is removed
        // (and the integration switched off) unless a new secret came with this form.
        if ($secret_sql === '' && $prev_ms && (strcasecmp((string) $prev_ms['tenant_id'], $tenant_id) !== 0 || strcasecmp((string) $prev_ms['client_id'], $client_id) !== 0)) {
            $secret_sql = ", client_secret_enc = NULL";
            $enabled = 0;
            $intune_sync_enabled = 0;
            $directory_sync_enabled = 0;
            $ms_secret_dropped = true;
        }
        if ($secret_sql !== '' || ($prev_ms && ($prev_ms['tenant_id'] !== $tenant_id || $prev_ms['client_id'] !== $client_id))) {
            $secret_sql .= ", token_cache_enc = NULL, token_expires_at = NULL";
            // A different tenant has its own users: the saved delta token is meaningless there.
            if ($prev_ms && $prev_ms['tenant_id'] !== $tenant_id) {
                $secret_sql .= ", directory_delta_link = NULL, directory_delta_at = NULL";
            }
        }
        mysqli_query($mysqli, "UPDATE microsoft_integrations SET tenant_id = '$tenant_id', client_id = '$client_id', enabled = $enabled, intune_sync_enabled = $intune_sync_enabled, directory_sync_enabled = $directory_sync_enabled $secret_sql $expiry_sql WHERE microsoft_integration_id = $id");
    } else {
        mysqli_query($mysqli, "INSERT INTO microsoft_integrations SET tenant_id = '$tenant_id', client_id = '$client_id', enabled = $enabled, intune_sync_enabled = $intune_sync_enabled, directory_sync_enabled = $directory_sync_enabled $secret_sql $expiry_sql");
    }

    logAction("Settings", "Edit", "$session_name updated the Microsoft/Entra integration settings" . ($ms_secret_dropped ? ' (tenant or application changed: stored client secret removed)' : ''));
    flash_alert($ms_secret_dropped ? "Microsoft integration settings saved. The tenant or application changed, so the stored client secret was removed and the syncs switched off: enter the client secret again." : "Microsoft integration settings saved", $ms_secret_dropped ? 'warning' : 'success');
    redirect();
}

if (isset($_POST['test_microsoft_integration'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['microsoft_integration_id']) : null;

    if (!$row || empty($row['tenant_id']) || empty($row['client_id']) || empty($row['client_secret_enc'])) {
        flash_alert('Save a tenant ID, client ID, and client secret before testing.', 'error');
        redirect();
    }

    // Probe the features that are switched on, so a missing admin consent is reported by permission name.
    $features = [];
    if (!empty($row['directory_sync_enabled'])) { $features[] = 'users'; }
    if (!empty($row['intune_sync_enabled'])) { $features[] = 'devices'; }
    if (!empty($row['groups_sync_enabled'])) { $features[] = 'groups'; }
    if (!empty($row['licenses_sync_enabled'])) { $features[] = 'licenses'; }
    $client = \ITFlow\Integrations\Microsoft\GraphClientFactory::forRow($mysqli, $row, time() + 60);
    $result = $client->testConnection($features);

    $success = $result->success ? 1 : 0;
    $error_sql = $result->error ? "'" . mysqli_real_escape_string($mysqli, substr($result->error, 0, 500)) . "'" : 'NULL';
    $code_sql = !empty($result->details['error_code']) ? "'" . mysqli_real_escape_string($mysqli, (string) $result->details['error_code']) . "'" : 'NULL';
    mysqli_query($mysqli, "UPDATE microsoft_integrations SET last_test_at = NOW(), last_test_success = $success, last_test_error = $error_sql, last_test_error_code = $code_sql WHERE microsoft_integration_id = $id");

    \ITFlow\Audit\AuditService::record('integration.microsoft.test', $session_user_id, 'microsoft_integration', $id, $result->success ? 'success' : 'failed', $result->error);

    flash_alert($result->success ? 'Connection successful' : 'Connection failed: ' . nullable_htmlentities($result->error), $result->success ? 'success' : 'error');
    redirect();
}

// New (this batch) - Microsoft USER/contact directory sync, the counterpart to
// sync_intune_devices below but for people rather than devices. Reuses the same
// GraphClient/tenant/client/secret sync_intune_devices already uses - Directory
// Sync and Device Sync are two independent on/off switches (directory_sync_enabled
// vs intune_sync_enabled) against the one connection.
if (isset($_POST['sync_microsoft_directory']) || isset($_POST['preview_microsoft_directory']) || isset($_POST['fullresync_microsoft_directory'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['microsoft_integration_id']) : null;

    if (!$row) {
        flash_alert('No Microsoft integration is configured yet.', 'error');
        redirect();
    }
    if (empty($row['enabled'])) {
        flash_alert('Enable the Microsoft integration before syncing the directory.', 'error');
        redirect();
    }
    if (empty($row['client_secret_enc'])) {
        flash_alert('Save a tenant ID, client ID, and client secret before syncing the directory.', 'error');
        redirect();
    }
    if (empty($row['directory_sync_enabled'])) {
        flash_alert('Enable "Sync users from Entra ID" before syncing.', 'error');
        redirect();
    }

    // Same service as cron: overlapping-run lock, sync log, delta (incremental) or full read, dry run, classified errors, shared token cache.
    $dry = isset($_POST['preview_microsoft_directory']);
    $full = isset($_POST['fullresync_microsoft_directory']);
    $run = \ITFlow\Integrations\Microsoft\EntraDirectorySyncService::run($mysqli, $row, $session_user_id, 180, ['dry_run' => $dry, 'force_full' => $full]);

    if ($run['stats'] !== null) {
        $st = $run['stats'];
        logAction("Settings", "Edit", "$session_name " . ($dry ? 'previewed' : ($full ? 'fully re-synced' : 'synced')) . " Microsoft directory ({$st['mode']}): departments {$st['departments']['created']} created/{$st['departments']['updated']} updated/{$st['departments']['matched']} matched, employees {$st['employees']['created']} created/{$st['employees']['updated']} updated/{$st['employees']['matched']} matched" . ($st['users_removed'] ? ", {$st['users_removed']} archived (deleted in Entra)" : ''));
        flash_alert(nullable_htmlentities($run['message']), $run['ok'] ? 'success' : 'error');
    } else {
        logAction("Settings", "Edit", "$session_name ran a Microsoft directory sync that failed" . ($run['error_code'] ? " ({$run['error_code']})" : ""));
        flash_alert(nullable_htmlentities($run['message']), 'error');
    }

    redirect();
}

// Scheduled sync, incremental (delta) sync and the extra syncs (groups, licenses). All OFF unless ticked. Administrators with client-module access.
if (isset($_POST['save_entra_sync_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    $cron = isset($_POST['directory_cron_enabled']) ? 1 : 0;
    $delta = isset($_POST['directory_delta_enabled']) ? 1 : 0;
    $groups = isset($_POST['groups_sync_enabled']) ? 1 : 0;
    $licenses = isset($_POST['licenses_sync_enabled']) ? 1 : 0;
    $interval = max(15, min(10080, intval($_POST['directory_cron_interval_min'] ?? 360)));
    $extras = max(60, min(10080, intval($_POST['extras_interval_min'] ?? 1440)));
    $existing = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT microsoft_integration_id, directory_delta_enabled FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    if (!$existing) {
        flash_alert('Save the Microsoft connection first.', 'error');
        redirect();
    }
    $id = intval($existing['microsoft_integration_id']);
    // Switching incremental sync off drops the saved token, so switching it on later starts clean.
    $drop = (!$delta && !empty($existing['directory_delta_enabled'])) ? ', directory_delta_link = NULL, directory_delta_at = NULL' : '';
    mysqli_query($mysqli, "UPDATE microsoft_integrations SET directory_cron_enabled = $cron, directory_delta_enabled = $delta, groups_sync_enabled = $groups, licenses_sync_enabled = $licenses, directory_cron_interval_min = $interval, extras_interval_min = $extras $drop WHERE microsoft_integration_id = $id");
    logAction('Settings', 'Edit', "$session_name changed the Entra sync schedule: directory cron " . ($cron ? "on every $interval min" : 'off') . ', incremental ' . ($delta ? 'on' : 'off') . ', groups ' . ($groups ? 'on' : 'off') . ', licenses ' . ($licenses ? 'on' : 'off'));
    flash_alert('Entra sync schedule saved');
    redirect();
}

if (isset($_POST['save_intune_details_setting'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    $on = isset($_POST['intune_details_enabled']) ? 1 : 0;
    $existing = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT microsoft_integration_id FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    if (!$existing) {
        flash_alert('Save the Microsoft connection first.', 'error');
        redirect();
    }
    mysqli_query($mysqli, "UPDATE microsoft_integrations SET intune_details_enabled = $on WHERE microsoft_integration_id = " . intval($existing['microsoft_integration_id']));
    logAction('Settings', 'Edit', "$session_name " . ($on ? 'enabled' : 'disabled') . ' Intune compliance policy and app detail sync');
    flash_alert($on ? 'Intune compliance and app detail sync is on' : 'Intune compliance and app detail sync is off');
    redirect();
}

// "Sync now" / "Preview" for groups, licenses and Intune details. Button value = "<kind>" or "<kind>:dry".
if (isset($_POST['run_entra_extra'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    [$extra_kind, $extra_mode] = array_pad(explode(':', (string) $_POST['run_entra_extra'], 2), 2, '');
    $extra_dry = $extra_mode === 'dry';

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    if (!$row || empty($row['enabled']) || empty($row['client_secret_enc'])) {
        flash_alert('Save and enable the Microsoft connection first.', 'error');
        redirect();
    }
    $switch = ['groups' => 'groups_sync_enabled', 'licenses' => 'licenses_sync_enabled', 'intune_details' => 'intune_details_enabled'][$extra_kind] ?? null;
    if ($switch === null) {
        flash_alert('Unknown sync.', 'error');
        redirect();
    }
    if (empty($row[$switch]) || ($extra_kind === 'intune_details' && empty($row['intune_sync_enabled']))) {
        flash_alert('Switch this sync on (and save) before running it.', 'error');
        redirect();
    }
    $run = \ITFlow\Integrations\Microsoft\EntraExtrasSync::run($mysqli, $extra_kind, $row, $session_user_id, 120, ['dry_run' => $extra_dry]);
    logAction('Settings', 'Edit', "$session_name ran an Entra $extra_kind sync" . ($extra_dry ? ' as a preview' : '') . ($run['ok'] ? '' : ' that failed' . ($run['error_code'] ? " ({$run['error_code']})" : '')));
    flash_alert(nullable_htmlentities($run['message']), $run['ok'] ? 'success' : 'error');
    redirect();
}

// Look the client secret's expiry up in Entra (needs the optional Application.Read.All permission).
if (isset($_POST['check_entra_secret_expiry'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    if (!$row || empty($row['client_secret_enc'])) {
        flash_alert('Save a tenant ID, client ID, and client secret first.', 'error');
        redirect();
    }
    $res = \ITFlow\Integrations\Microsoft\EntraScheduler::refreshSecretExpiry($mysqli, $row);
    logAction('Settings', 'Edit', "$session_name looked up the Entra client secret expiry: " . ($res['ok'] ? $res['message'] : 'failed'));
    flash_alert(nullable_htmlentities($res['ok'] ? 'Client secret ' . $res['message'] : $res['message']), $res['ok'] ? 'success' : 'warning');
    redirect();
}

if (isset($_POST['sync_intune_devices']) || isset($_POST['preview_intune_devices'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['microsoft_integration_id']) : null;

    if (!$row) {
        flash_alert('No Microsoft integration is configured yet.', 'error');
        redirect();
    }
    if (empty($row['enabled'])) {
        flash_alert('Enable the Microsoft integration before syncing Intune devices.', 'error');
        redirect();
    }
    if (empty($row['client_secret_enc'])) {
        flash_alert('Save a tenant ID, client ID, and client secret before syncing Intune devices.', 'error');
        redirect();
    }
    if (empty($row['intune_sync_enabled'])) {
        flash_alert('Enable "Sync devices from Intune" before syncing.', 'error');
        redirect();
    }

    // Same service as cron: overlapping-run lock, sync log, 120 s time limit, classified errors, shared token cache.
    // "Preview" runs the same sync inside a transaction that is rolled back: real counts, nothing changed.
    $intune_dry = isset($_POST['preview_intune_devices']);
    $run = \ITFlow\Integrations\Microsoft\IntuneSyncService::run($mysqli, $row, $session_user_id, 120, [], $intune_dry);

    if ($run['stats'] !== null) {
        $stats = $run['stats'];
        logAction("Settings", "Edit", "$session_name " . ($intune_dry ? 'previewed' : 'synced') . " Intune devices: {$stats['created']} created, {$stats['updated']} updated, {$stats['matched']} matched, {$stats['skipped']} skipped");
        flash_alert(nullable_htmlentities($run['message']), $run['ok'] ? 'success' : 'error');
    } else {
        logAction("Settings", "Edit", "$session_name ran an Intune device sync that failed" . ($run['error_code'] ? " ({$run['error_code']})" : ""));
        flash_alert(nullable_htmlentities($run['message']), 'error');
    }

    redirect();
}

if (isset($_POST['save_odoo_integration'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $base_url = sanitizeInput($_POST['base_url'] ?? '');
    $database_name = sanitizeInput($_POST['database_name'] ?? '');
    $username = sanitizeInput($_POST['username'] ?? '');
    $enabled = isset($_POST['enabled']) ? 1 : 0;
    // Whitelisted: "auto" (JSON-2 once Test Connection proves it, JSON-RPC until then)
    // or "jsonrpc_pinned" (always legacy JSON-RPC). Anything else is treated as auto.
    $api_protocol_choice = ($_POST['api_protocol'] ?? 'auto') === 'jsonrpc_pinned' ? 'jsonrpc_pinned' : 'auto';

    $existing = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1"));
    $server_changed = $existing && (
        rtrim(strtolower(trim((string) $existing['base_url'])), '/') !== rtrim(strtolower(trim((string) ($_POST['base_url'] ?? ''))), '/')
        || trim((string) $existing['database_name']) !== trim((string) ($_POST['database_name'] ?? ''))
    );

    // IT-DS-35: the stored Odoo API key was issued for the old server address; it is never sent to a new one. Type the key again.
    require_once __DIR__ . '/../../includes/integration_retarget.php';
    if ($existing && empty($_POST['api_key']) && integrationRetargeted((string) $existing['base_url'], (string) ($_POST['base_url'] ?? ''))) {
        flash_alert('The Odoo address changed, so the stored API key cannot be reused: enter the API key again. Nothing was saved.', 'warning');
        redirect();
    }

    $key_sql = '';
    if (!empty($_POST['api_key'])) {
        $key_enc = mysqli_real_escape_string($mysqli, encryptSetting(trim($_POST['api_key'])));
        $key_sql = ", api_key_enc = '$key_enc'";
    }

    // api_protocol (DB 2.6.91). Only written once the column exists - a row
    // read before the migration simply has no such key, and a first-ever
    // INSERT checks the table itself.
    $protocol_sql = '';
    $protocol_note = '';
    $has_protocol_column = $existing
        ? OdooConnectorFactory::hasProtocolColumn($existing)
        : mysqli_num_rows(mysqli_query($mysqli, "SHOW COLUMNS FROM odoo_integrations LIKE 'api_protocol'")) > 0;

    if ($has_protocol_column) {
        $current_protocol = $existing ? OdooConnectorFactory::storedProtocol($existing) : OdooConnectorFactory::PROTOCOL_JSONRPC;

        if ($api_protocol_choice === 'jsonrpc_pinned') {
            $new_protocol = OdooConnectorFactory::STORED_JSONRPC_PINNED;
        } else {
            // Automatic. JSON-2 stays selected only while it still points at the
            // server it was tested against: a different base URL or database is
            // an untested server, so fall back to JSON-RPC until Test Connection
            // passes there. (A new API key alone doesn't matter - the same key
            // works on both protocols, so a bad one fails either way.)
            $plain = static fn($v) => rtrim(strtolower(trim(strip_tags((string) $v))), '/');
            $same_server = $existing
                && $plain($_POST['base_url'] ?? '') === $plain($existing['base_url'] ?? '')
                && trim(strip_tags((string) ($_POST['database_name'] ?? ''))) === trim((string) ($existing['database_name'] ?? ''));

            $new_protocol = ($current_protocol === OdooConnectorFactory::PROTOCOL_JSON2 && $same_server)
                ? OdooConnectorFactory::PROTOCOL_JSON2
                : OdooConnectorFactory::PROTOCOL_JSONRPC;

            if ($new_protocol === OdooConnectorFactory::PROTOCOL_JSONRPC && $current_protocol !== OdooConnectorFactory::PROTOCOL_JSONRPC) {
                $protocol_note = ' - run Test Connection to switch to JSON-2 where available';
            }
        }

        $protocol_sql = ", api_protocol = '" . mysqli_real_escape_string($mysqli, $new_protocol) . "'";
    }

    if ($existing) {
        $id = intval($existing['odoo_integration_id']);
        // IT-DS-35: the dedicated SSO secret was agreed with the old Odoo server (health check and sign-in send it): a new server gets none until it is typed again.
        $sso_sql = $server_changed ? ", sso_enabled = 0, sso_secret_enc = ''" : '';
        mysqli_query($mysqli, "UPDATE odoo_integrations SET base_url = '$base_url', database_name = '$database_name', username = '$username', enabled = $enabled $key_sql $protocol_sql $sso_sql WHERE odoo_integration_id = $id");
    } else {
        mysqli_query($mysqli, "INSERT INTO odoo_integrations SET base_url = '$base_url', database_name = '$database_name', username = '$username', enabled = $enabled $key_sql $protocol_sql");
    }

    logAction("Settings", "Edit", "$session_name updated the Odoo integration settings");
    flash_alert("Odoo integration settings saved$protocol_note");
    redirect();
}

if (isset($_POST['save_odoo_sso'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    require_once __DIR__ . '/../../includes/odoo_portal.php';

    $row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT * FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1"));
    if (!$row) {
        flash_alert('Configure the Odoo integration before enabling sign-in.', 'error');
        redirect();
    }
    $client_id = trim((string) ($_POST['sso_client_id'] ?? ''));
    $company_id = filter_var($_POST['sso_company_id'] ?? null, FILTER_VALIDATE_INT);
    $secret = trim((string) ($_POST['sso_secret'] ?? ''));
    $enabled = isset($_POST['sso_enabled']) ? 1 : 0;
    if (!preg_match('/^[A-Za-z0-9._:-]{8,200}$/D', $client_id)
        || ($company_id !== false && $company_id < 1)
        || ($secret !== '' && (strlen($secret) < 32 || strlen($secret) > 256
            || !preg_match('/^[\x21-\x7e]+$/D', $secret)))) {
        flash_alert('Enter a valid integration ID, Odoo company ID, and a random 32–256 character secret.', 'error');
        redirect();
    }
    $existing_secret = (string) ($row['sso_secret_enc'] ?? '');
    $stored_secret = $secret !== '' ? encryptSetting($secret) : $existing_secret;
    if ($enabled && ((int) $row['enabled'] !== 1
        || portalOdooBaseUrl((string) $row['base_url']) === null
        || empty($row['database_name']) || !$company_id || $stored_secret === '')) {
        flash_alert('Enable and configure the HTTPS Odoo directory integration, company ID, and dedicated secret first.', 'error');
        redirect();
    }
    $id = (int) $row['odoo_integration_id'];
    $company_value = $company_id ?: null;
    $stmt = $mysqli->prepare("UPDATE odoo_integrations SET sso_enabled = ?, sso_client_id = ?,
        sso_secret_enc = ?, sso_company_id = ? WHERE odoo_integration_id = ?");
    $stmt->bind_param('issii', $enabled, $client_id, $stored_secret, $company_value, $id);
    $stmt->execute();
    logAction('Settings', 'Edit', "$session_name updated Odoo Department Portal sign-in settings");
    flash_alert('Odoo Department Portal sign-in settings saved.');
    redirect();
}

if (isset($_POST['test_odoo_sso'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);
    require_once __DIR__ . '/../../includes/odoo_portal.php';
    $row = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT base_url, database_name, sso_client_id, sso_secret_enc, sso_company_id
         FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1")) ?: [];
    try {
        $issuer = portalOdooBaseUrl((string) ($row['base_url'] ?? ''));
        $secret = decryptSetting((string) ($row['sso_secret_enc'] ?? ''));
        if ($issuer === null || strlen($secret) < 32) {
            throw new RuntimeException('invalid_config');
        }
        $result = portalOdooHealthCheck($issuer, (string) $row['database_name'],
            (string) $row['sso_client_id'], $secret);
        if (($result['issuer'] ?? null) !== $issuer
            || ($result['database'] ?? null) !== (string) $row['database_name']
            || ($result['company_id'] ?? null) !== (int) $row['sso_company_id']) {
            throw new RuntimeException('identity_mismatch');
        }
        logAction('Settings', 'Test', "$session_name verified the Odoo SSO connection");
        flash_alert('Odoo sign-in connection verified. No user was signed in.');
    } catch (Throwable $error) {
        logAction('Settings', 'Failed', 'Odoo SSO connection test failed');
        flash_alert('Odoo sign-in test failed. Check the addon, integration ID, secret, issuer, database, and company ID.', 'error');
    }
    redirect();
}

if (isset($_POST['test_odoo_integration'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['odoo_integration_id']) : null;

    if (!$row || empty($row['base_url']) || empty($row['database_name']) || empty($row['username']) || empty($row['api_key_enc'])) {
        flash_alert('Save a base URL, database name, username, and API key before testing.', 'error');
        redirect();
    }

    // Protocol auto-detect (LMS plan A7). Unless an admin pinned JSON-RPC, try
    // JSON-2 first; api_protocol becomes 'json2' ONLY when that test passes -
    // the directory sync (here and in cron) just reads the stored value, so
    // this is the one place the live protocol ever changes. When JSON-2 fails
    // the legacy protocol is tested and kept, and the reason is shown.
    $has_protocol_column = OdooConnectorFactory::hasProtocolColumn($row);
    $pinned = $has_protocol_column && OdooConnectorFactory::isPinned($row);
    $previous_protocol = OdooConnectorFactory::storedProtocol($row);

    $json2_error = null;
    $result = null;
    if ($has_protocol_column && !$pinned) {
        $json2_client = OdooConnectorFactory::clientFromRow($row, OdooConnectorFactory::PROTOCOL_JSON2);
        $json2_result = $json2_client->testConnection();
        if (!$json2_result->success) {
            $json2_error = $json2_result->error;
        } else {
            // Passing here moves every later sync onto JSON-2, so the key
            // working is not enough: the sync's own reads (fields, access,
            // the archived-employees context) must work over JSON-2 too.
            try {
                $json2_client->verifyDirectoryReads();
                $result = $json2_result;
            } catch (\RuntimeException $e) {
                $json2_error = 'connected, but the directory sync check failed: ' . $e->getMessage();
            }
        }
    }
    if ($result === null) {
        $result = OdooConnectorFactory::clientFromRow($row, OdooConnectorFactory::PROTOCOL_JSONRPC)->testConnection();
    }

    $tested_protocol = $result->details['protocol'] ?? OdooConnectorFactory::PROTOCOL_JSONRPC;
    $protocol_label = OdooConnectorFactory::label($tested_protocol) . ($pinned ? ' (pinned)' : '');
    $server_version = $result->details['server_version'] ?? null;
    $version_text = $server_version ? " (Odoo $server_version)" : '';

    // What last_test_error keeps: the failure, or - on a JSON-RPC success after
    // a JSON-2 failure - why JSON-2 isn't in use (the card shows that as a warning).
    if (!$result->success) {
        $stored_error = $result->error . ($json2_error !== null ? " (JSON-2 also failed: $json2_error)" : '');
    } elseif ($json2_error !== null) {
        $stored_error = "JSON-2 failed: $json2_error; using JSON-RPC";
    } else {
        $stored_error = null;
    }

    $success = $result->success ? 1 : 0;
    $error_sql = $stored_error !== null ? "'" . mysqli_real_escape_string($mysqli, mb_substr($stored_error, 0, 500)) . "'" : 'NULL';
    $protocol_sql = '';
    $new_protocol = $previous_protocol;
    if ($has_protocol_column && !$pinned) {
        $new_protocol = ($result->success && $tested_protocol === OdooConnectorFactory::PROTOCOL_JSON2)
            ? OdooConnectorFactory::PROTOCOL_JSON2
            : OdooConnectorFactory::PROTOCOL_JSONRPC;
        $protocol_sql = ", api_protocol = '$new_protocol'";
    }
    mysqli_query($mysqli, "UPDATE odoo_integrations SET last_test_at = NOW(), last_test_success = $success, last_test_error = $error_sql $protocol_sql WHERE odoo_integration_id = $id");

    if ($new_protocol !== $previous_protocol) {
        logAction("Settings", "Edit", "$session_name's Odoo connection test switched the Odoo API protocol to " . OdooConnectorFactory::label($new_protocol));
    }

    // audit_events.summary is varchar(500) and strict mode throws on overflow;
    // both protocols' errors together can exceed that.
    \ITFlow\Audit\AuditService::record('integration.odoo.test', $session_user_id, 'odoo_integration', $id, $result->success ? 'success' : 'failed', $stored_error !== null ? mb_substr($stored_error, 0, 500) : null, [
        'protocol' => $tested_protocol,
        'pinned' => $pinned,
        'server_version' => $server_version,
        'json2_error' => $json2_error,
    ]);

    // toastr renders the message as HTML - Odoo's error text is escaped.
    if (!$result->success) {
        flash_alert('Connection failed: ' . nullable_htmlentities($stored_error), 'error');
    } elseif ($json2_error !== null) {
        flash_alert(nullable_htmlentities("Connection successful via JSON-RPC$version_text. JSON-2 failed: $json2_error; using JSON-RPC"), 'warning');
    } else {
        flash_alert(nullable_htmlentities("Connection successful via $protocol_label$version_text"));
    }
    redirect();
}

if (isset($_POST['sync_odoo_directory'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['odoo_integration_id']) : null;

    if (!$row) {
        flash_alert('No Odoo integration is configured yet.', 'error');
        redirect();
    }
    if (empty($row['enabled'])) {
        flash_alert('Enable the Odoo integration before syncing the directory.', 'error');
        redirect();
    }
    if (empty($row['base_url']) || empty($row['database_name']) || empty($row['username']) || empty($row['api_key_enc'])) {
        flash_alert('Save a base URL, database name, username, and API key before syncing.', 'error');
        redirect();
    }

    // Guard against overlapping runs (e.g. this button clicked while the cron
    // job is mid-sync) - same 60-second running-lock pattern sync_intune_devices uses.
    $recent = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT id FROM odoo_sync_log WHERE odoo_integration_id=$id
         AND started_at > DATE_SUB(NOW(), INTERVAL 60 SECOND) AND status='running' LIMIT 1"
    ));
    if ($recent) {
        flash_alert('A sync is already running. Please wait 60 seconds.', 'error');
        redirect();
    }

    // Training (Phase 2, plan A22): never sync against a different Odoo database until the links are checked,
    // and never overlap a training-side Odoo job. Fail-open only when the Phase 2 code/schema is absent or errors.
    if (class_exists(\ITFlow\Training\Directory\OdooTarget::class)) {
        try {
            $tr_guard = \ITFlow\Training\Directory\OdooTarget::guard($mysqli, $row);
            if (!$tr_guard['ok']) {
                flash_alert(nullable_htmlentities($tr_guard['message']), 'error');   // "The Odoo connection now points at a different database. Open Admin > Training > Employee links (Odoo) and run Check now first."
                redirect();
            }
            if (!\ITFlow\Training\Core\Db::lock($mysqli, 'trodoo', 0)) {
                flash_alert('A sync is already running. Please wait a minute.', 'error');
                redirect();
            }
        } catch (\Throwable $e) {
            error_log('Training Odoo guard: ' . $e->getMessage());
        }
    }

    // The protocol the last passing Test Connection settled on (legacy JSON-RPC
    // until one has passed on JSON-2). Never changed from here.
    $client = OdooConnectorFactory::clientFromRow($row);
    $protocol_label = OdooConnectorFactory::label($client->protocol());
    $mapper = new OdooDirectoryMapper($mysqli, $id, $session_user_id);
    $log_id = $mapper->startSyncLog();

    try {
        $departments = $client->listDepartments();
        $deptStats = $mapper->syncDepartments($departments);

        $employees = $client->listEmployees();
        $empStats = $mapper->syncEmployees($employees, $deptStats['idMap']);

        $mapper->finishSyncLog($log_id, $deptStats, $empStats);

        // Training: departments this sync created, renamed or archived get their department job group in step.
        // Guarded like every Training hook here: module on, schema ready, never fails the sync.
        try { if (($config_module_enable_training ?? 0) == 1 && class_exists(\ITFlow\Training\People\DepartmentGroups::class)) { \ITFlow\Training\People\DepartmentGroups::safeSync($mysqli, 'directory_sync'); } }
        catch (\Throwable $e) { error_log('Training: department job group sync failed: ' . $e->getMessage()); }

        // Training (Phase 2, M4): link-state bookkeeping always; attributes only after a clean sync with the module on.
        $tr_note = '';
        if (class_exists(\ITFlow\Training\Directory\OdooTrainingSync::class)) {
            try {
                $tr_clean = empty($deptStats['errors']) && empty($empStats['errors']);
                $tr_sync = (new \ITFlow\Training\Directory\OdooTrainingSync($mysqli, $id, $session_user_id))->run($client, $row, $employees, $tr_clean);
                if (!empty($tr_sync['schema_ready'])) {
                    $tr_note = ' Training: ' . \ITFlow\Training\Directory\OdooTrainingSync::summary($tr_sync) . '.';
                    if (($config_module_enable_training ?? 0) == 1) {
                        (new \ITFlow\Training\Assign\AssignmentService(\ITFlow\Training\Core\Access::ctx($mysqli)))->reconcile(null, 'directory_sync');
                    }
                }
            } catch (\Throwable $e) {
                error_log('Training Odoo extension: ' . $e->getMessage());
                $tr_note = ' Training attributes were not updated (see the error log).';
            }
        }

        logAction("Settings", "Edit", "$session_name synced Odoo directory ($protocol_label): departments {$deptStats['created']} created/{$deptStats['updated']} updated/{$deptStats['matched']} matched, employees {$empStats['created']} created/{$empStats['updated']} updated/{$empStats['matched']} matched");
        // toastr renders HTML; the training summary can quote Odoo error text.
        flash_alert("Odoo sync complete via $protocol_label: departments {$deptStats['created']} created, {$deptStats['updated']} updated; employees {$empStats['created']} created, {$empStats['updated']} updated" . nullable_htmlentities($tr_note));
    } catch (\RuntimeException $e) {
        mysqli_query($mysqli, "UPDATE odoo_sync_log SET finished_at=NOW(), status='failed', errors='" .
            mysqli_real_escape_string($mysqli, $e->getMessage()) . "' WHERE id=$log_id");
        // toastr renders HTML; the message can quote Odoo's own error text.
        flash_alert(nullable_htmlentities("Odoo sync failed via $protocol_label: " . $e->getMessage()), 'error');
    }

    redirect();
}

// ═══════════════════════════════════════════════════════════════════════════
// Google Workspace - net new (this batch). Mirrors the Odoo/Microsoft
// save/test/sync trio above exactly, except there's no client_secret - Google's
// service account auth signs its own JWT from the pasted key file
// (src/Integrations/Google/GoogleDirectoryClient.php), so "the secret" here is
// the whole JSON key file's contents, stored the same encrypted, blank-means-
// keep-current way client_secret_enc/api_key_enc already work above.
// ═══════════════════════════════════════════════════════════════════════════

if (isset($_POST['save_google_integration'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $delegated_admin_email = sanitizeInput($_POST['delegated_admin_email'] ?? '');
    $workspace_domain = sanitizeInput($_POST['workspace_domain'] ?? '');
    $enabled = isset($_POST['enabled']) ? 1 : 0;

    $existing = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT google_integration_id FROM google_integrations ORDER BY google_integration_id DESC LIMIT 1"));

    $json_sql = '';
    if (!empty($_POST['service_account_json'])) {
        $raw_json = trim($_POST['service_account_json']);
        // Fail fast with a clear message rather than saving something
        // GoogleDirectoryClient will only reject later, at test/sync time -
        // same two fields it itself requires (parseServiceAccount()).
        $decoded_json = json_decode($raw_json, true);
        if (!is_array($decoded_json) || empty($decoded_json['client_email']) || empty($decoded_json['private_key'])) {
            flash_alert('That does not look like a valid Google service account JSON key file - it must include "client_email" and "private_key". Paste the full, unmodified contents of the downloaded key file.', 'error');
            redirect();
        }
        $json_enc = mysqli_real_escape_string($mysqli, encryptSetting($raw_json));
        $json_sql = ", service_account_json_enc = '$json_enc'";
    }

    if ($existing) {
        $id = intval($existing['google_integration_id']);
        mysqli_query($mysqli, "UPDATE google_integrations SET delegated_admin_email = '$delegated_admin_email', workspace_domain = '$workspace_domain', enabled = $enabled $json_sql WHERE google_integration_id = $id");
    } else {
        mysqli_query($mysqli, "INSERT INTO google_integrations SET delegated_admin_email = '$delegated_admin_email', workspace_domain = '$workspace_domain', enabled = $enabled $json_sql");
    }

    logAction("Settings", "Edit", "$session_name updated the Google Workspace integration settings");
    flash_alert("Google Workspace integration settings saved");
    redirect();
}

if (isset($_POST['test_google_integration'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM google_integrations ORDER BY google_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['google_integration_id']) : null;

    if (!$row || empty($row['service_account_json_enc']) || empty($row['delegated_admin_email'])) {
        flash_alert('Save a service account JSON key and delegated admin email before testing.', 'error');
        redirect();
    }

    $client = new GoogleDirectoryClient(decryptSetting($row['service_account_json_enc']), $row['delegated_admin_email'], $row['workspace_domain'] ?: null);
    $result = $client->testConnection();

    $success = $result->success ? 1 : 0;
    $error_sql = $result->error ? "'" . mysqli_real_escape_string($mysqli, substr($result->error, 0, 500)) . "'" : 'NULL';
    mysqli_query($mysqli, "UPDATE google_integrations SET last_test_at = NOW(), last_test_success = $success, last_test_error = $error_sql WHERE google_integration_id = $id");

    \ITFlow\Audit\AuditService::record('integration.google.test', $session_user_id, 'google_integration', $id, $result->success ? 'success' : 'failed', $result->error);

    flash_alert($result->success ? 'Connection successful' : 'Connection failed: ' . $result->error, $result->success ? 'success' : 'error');
    redirect();
}

if (isset($_POST['sync_google_directory'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM google_integrations ORDER BY google_integration_id DESC LIMIT 1"));
    $id = $row ? intval($row['google_integration_id']) : null;

    if (!$row) {
        flash_alert('No Google Workspace integration is configured yet.', 'error');
        redirect();
    }
    if (empty($row['enabled'])) {
        flash_alert('Enable the Google Workspace integration before syncing the directory.', 'error');
        redirect();
    }
    if (empty($row['service_account_json_enc']) || empty($row['delegated_admin_email'])) {
        flash_alert('Save a service account JSON key and delegated admin email before syncing.', 'error');
        redirect();
    }

    // Guard against overlapping runs - same 60-second running-lock pattern
    // sync_odoo_directory/sync_intune_devices already use.
    $recent = mysqli_fetch_assoc(mysqli_query($mysqli,
        "SELECT id FROM google_sync_log WHERE google_integration_id=$id
         AND started_at > DATE_SUB(NOW(), INTERVAL 60 SECOND) AND status='running' LIMIT 1"
    ));
    if ($recent) {
        flash_alert('A sync is already running. Please wait 60 seconds.', 'error');
        redirect();
    }

    $client = new GoogleDirectoryClient(decryptSetting($row['service_account_json_enc']), $row['delegated_admin_email'], $row['workspace_domain'] ?: null);
    $mapper = new GoogleDirectoryMapper($mysqli, $id, $session_user_id);
    $log_id = $mapper->startSyncLog();

    try {
        $orgUnits = $client->listOrgUnits();
        $deptStats = $mapper->syncDepartments($orgUnits);

        $users = $client->listUsers();
        $empStats = $mapper->syncEmployees($users, $deptStats['idMap']);

        $mapper->finishSyncLog($log_id, $deptStats, $empStats);

        // Training: departments this sync created, renamed or archived get their department job group in step, and
        // people it moved between departments are reconciled now (as the Odoo sync does), not at the nightly cron.
        // Guarded like every Training hook here: module on, schema ready, never fails the sync.
        try { if (($config_module_enable_training ?? 0) == 1 && class_exists(\ITFlow\Training\People\DepartmentGroups::class)) { \ITFlow\Training\People\DepartmentGroups::afterDirectorySync(\ITFlow\Training\Core\Access::ctx($mysqli)); } }
        catch (\Throwable $e) { error_log('Training: after the directory sync, failed: ' . $e->getMessage()); }

        logAction("Settings", "Edit", "$session_name synced Google Workspace directory: departments {$deptStats['created']} created/{$deptStats['updated']} updated/{$deptStats['matched']} matched, employees {$empStats['created']} created/{$empStats['updated']} updated/{$empStats['matched']} matched");
        flash_alert("Google Workspace sync complete: departments {$deptStats['created']} created, {$deptStats['updated']} updated; employees {$empStats['created']} created, {$empStats['updated']} updated");
    } catch (\RuntimeException $e) {
        mysqli_query($mysqli, "UPDATE google_sync_log SET finished_at=NOW(), status='failed', errors='" .
            mysqli_real_escape_string($mysqli, $e->getMessage()) . "' WHERE id=$log_id");
        flash_alert($e->getMessage(), 'error');
    }

    redirect();
}

// ═══════════════════════════════════════════════════════════════════════════
// Field Mapping (directory_field_mappings) - net new (this batch). One form on
// the Directory Sync tab posts every provider's rows together (see
// admin/settings_integrations.php's "mapping[<key>][provider|source_field|
// target_field|enabled]" fields, <key> a plain per-row index, never the raw
// source_field string itself - some source fields, e.g. Google's
// "organizations[0].title", contain '[' ']' '.' characters that would corrupt
// PHP's own array-in-form-field-name parsing if used as the bracket key
// directly, so source_field always travels as a hidden field's VALUE instead).
// ═══════════════════════════════════════════════════════════════════════════

if (isset($_POST['save_field_mapping'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('module_client', 3);

    $mapping_rows = $_POST['mapping'] ?? [];
    $saved_count = 0;
    $skipped_count = 0;

    if (is_array($mapping_rows)) {
        foreach ($mapping_rows as $mapping_row) {
            if (!is_array($mapping_row)) {
                continue;
            }

            $provider = sanitizeInput($mapping_row['provider'] ?? '');
            $source_field = trim((string) ($mapping_row['source_field'] ?? ''));
            $target_field = trim((string) ($mapping_row['target_field'] ?? ''));
            $enabled = isset($mapping_row['enabled']) ? 1 : 0;

            // Never trust provider or target_field as bare values here either -
            // FieldMapping::forProvider() re-checks target_field again at every
            // READ (see its own docblock on why), but this is the point they're
            // actually WRITTEN, so reject anything invalid before it ever
            // reaches SQL rather than relying solely on that later filter.
            if ($provider === '' || !in_array($provider, FieldMapping::VALID_PROVIDERS, true) || $source_field === '') {
                $skipped_count++;
                continue;
            }

            $provider_esc = mysqli_real_escape_string($mysqli, $provider);
            $source_esc = mysqli_real_escape_string($mysqli, $source_field);

            if ($target_field === '') {
                // "— Not mapped —" selected: remove any existing row outright
                // rather than leaving a disabled/blank-target row behind - this
                // is the "turn a field off" action the settings UI offers.
                mysqli_query($mysqli, "DELETE FROM directory_field_mappings WHERE provider='$provider_esc' AND source_field='$source_esc'");
                continue;
            }

            if (!FieldMapping::isValidTargetField($target_field)) {
                $skipped_count++;
                continue;
            }

            $target_esc = mysqli_real_escape_string($mysqli, $target_field);

            mysqli_query($mysqli, "INSERT INTO directory_field_mappings (provider, source_field, target_field, enabled)
                VALUES ('$provider_esc', '$source_esc', '$target_esc', $enabled)
                ON DUPLICATE KEY UPDATE target_field = '$target_esc', enabled = $enabled");
            $saved_count++;
        }
    }

    logAction("Settings", "Edit", "$session_name updated directory sync field mappings ($saved_count saved)");
    flash_alert("Field mappings saved" . ($skipped_count > 0 ? " ($skipped_count row(s) skipped - invalid provider or target field)" : ""), $skipped_count > 0 ? 'error' : 'success');
    redirect();
}
