<?php
require_once "includes/inc_all_admin.php";
enforceUserPermission('module_admin');
require_once "../includes/comet.php";

$active_tab = in_array($_GET['tab'] ?? '', ['rmm', 'backups', 'firewalls', 'unifi', 'directorysync', 'odoo', 'devicesync']) ? $_GET['tab'] : 'rmm';

// ─── RMM (non-Sophos) ───────────────────────────────────────────────────────
$sql_rmm_integrations = mysqli_query($mysqli, "SELECT * FROM rmm_integrations WHERE type != 'sophos_central' AND type != 'rivetit_agent' ORDER BY name ASC");
$sql_rmm_clients      = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name ASC");

// ─── Backups (Comet) ────────────────────────────────────────────────────────
$comet_connected = $config_comet_enabled ? comet_test() : null;
$comet_error     = ($config_comet_enabled && !$comet_connected) ? comet_get_last_error() : null;

// ─── Firewalls (Sophos Central) ─────────────────────────────────────────────
$sql_fw_integrations = mysqli_query($mysqli, "SELECT * FROM rmm_integrations WHERE type='sophos_central' ORDER BY name ASC");
$sql_fw_assets       = mysqli_query($mysqli,
    "SELECT arl.*, a.asset_id, a.asset_name, a.asset_client_id, c.client_name
     FROM asset_rmm_links arl
     JOIN assets a ON a.asset_id = arl.asset_id
     LEFT JOIN clients c ON c.client_id = a.asset_client_id
     WHERE a.asset_type = 'Firewall/Router'
     ORDER BY arl.rmm_status ASC, arl.hostname ASC"
);
$sql_fw_clients_tmp = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name ASC");
$all_fw_clients = [];
while ($c = mysqli_fetch_assoc($sql_fw_clients_tmp)) {
    $all_fw_clients[] = ['id' => intval($c['client_id']), 'name' => $c['client_name']];
}

// ─── UniFi ──────────────────────────────────────────────────────────────────
$sql_unifi_integrations = mysqli_query($mysqli, "SELECT * FROM unifi_integrations ORDER BY name ASC");
$sql_unifi_clients_tmp  = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name ASC");
$all_unifi_clients = [];
while ($c = mysqli_fetch_assoc($sql_unifi_clients_tmp)) {
    $all_unifi_clients[] = ['id' => intval($c['client_id']), 'name' => $c['client_name']];
}

// All discovered site mappings, grouped by integration
$sql_unifi_site_maps = mysqli_query($mysqli,
    "SELECT sm.id, sm.integration_id, sm.unifi_site_id, sm.unifi_site_name, sm.client_id,
            i.name AS integration_name, i.type AS integration_type,
            c.client_name AS mapped_client_name,
            ac.client_id AS auto_client_id, ac.client_name AS auto_client_name
     FROM unifi_site_mappings sm
     JOIN unifi_integrations i ON i.id = sm.integration_id
     LEFT JOIN clients c  ON c.client_id  = sm.client_id AND c.client_archived_at IS NULL
     LEFT JOIN clients ac ON LOWER(ac.client_name) = LOWER(sm.unifi_site_name) AND ac.client_archived_at IS NULL
     ORDER BY i.name ASC, sm.unifi_site_name ASC"
);
$unifi_site_maps_by_integration = [];
while ($sm = mysqli_fetch_assoc($sql_unifi_site_maps)) {
    $iid = intval($sm['integration_id']);
    if (!isset($unifi_site_maps_by_integration[$iid])) {
        $unifi_site_maps_by_integration[$iid] = [
            'name' => $sm['integration_name'],
            'type' => $sm['integration_type'] ?? 'local',
            'sites' => [],
        ];
    }
    $unifi_site_maps_by_integration[$iid]['sites'][] = $sm;
}

// ─── Directory Sync (Microsoft / Odoo / Google) ─────────────────────────────
$row_ms = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM microsoft_integrations ORDER BY microsoft_integration_id DESC LIMIT 1")) ?: [];
$ms_id = intval($row_ms['microsoft_integration_id'] ?? 0);
$ms_tenant_id = nullable_htmlentities($row_ms['tenant_id'] ?? '');
$ms_client_id = nullable_htmlentities($row_ms['client_id'] ?? '');
$ms_has_secret = !empty($row_ms['client_secret_enc']);
$ms_enabled = intval($row_ms['enabled'] ?? 0);
$ms_intune_sync_enabled = intval($row_ms['intune_sync_enabled'] ?? 0);
// Separate from intune_sync_enabled - "Sync users from Entra ID" (directory/contact
// sync, this batch) vs "Sync devices from Intune" (device sync, pre-existing).
$ms_directory_sync_enabled = intval($row_ms['directory_sync_enabled'] ?? 0);
$ms_allow_writes = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_entra_allow_writes FROM settings WHERE company_id = 1"))[0] ?? 0);
$ms_last_test_at = $row_ms['last_test_at'] ?? null;
$ms_last_test_success = $row_ms['last_test_success'] ?? null;
$ms_last_test_error = nullable_htmlentities($row_ms['last_test_error'] ?? '');
// What a Graph failure means, in words (codes from ITFlow\Integrations\Microsoft\GraphException).
$ms_error_labels = [
    'auth_failed' => 'Sign-in failed', 'consent_missing' => 'Admin consent missing', 'throttled' => 'Throttled by Microsoft',
    'unreachable' => 'Could not reach Microsoft', 'server_error' => 'Microsoft error', 'tenant_not_applicable' => 'Not available for this tenant',
    'bad_response' => 'Unexpected response', 'time_limit' => 'Time limit reached', 'other' => 'Error',
];
$ms_last_test_error_code = nullable_htmlentities($row_ms['last_test_error_code'] ?? '');
// Entra sync schedule / incremental / extras (DB 2.6.225, 2.6.226; every switch is off by default) and the client-secret expiry.
$ms_cron_enabled = intval($row_ms['directory_cron_enabled'] ?? 0);
$ms_cron_interval = intval($row_ms['directory_cron_interval_min'] ?? 360) ?: 360;
$ms_delta_enabled = intval($row_ms['directory_delta_enabled'] ?? 0);
$ms_delta_at = nullable_htmlentities($row_ms['directory_delta_at'] ?? '');
$ms_groups_enabled = intval($row_ms['groups_sync_enabled'] ?? 0);
$ms_licenses_enabled = intval($row_ms['licenses_sync_enabled'] ?? 0);
$ms_details_enabled = intval($row_ms['intune_details_enabled'] ?? 0);
$ms_extras_interval = intval($row_ms['extras_interval_min'] ?? 1440) ?: 1440;
$ms_secret_expires = (string) ($row_ms['secret_expires_at'] ?? '');
$ms_secret_state = \ITFlow\Integrations\Microsoft\EntraHealth::secretState($ms_secret_expires, time());
$ms_secret_badges = ['none' => ['secondary', 'no date recorded'], 'ok' => ['success', 'valid'], 'warn' => ['warning', 'expires soon'], 'crit' => ['danger', 'expires within 7 days'], 'expired' => ['danger', 'expired']];
$ms_schema_ready = array_key_exists('directory_cron_enabled', $row_ms) || $row_ms === [];

$row_odoo = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM odoo_integrations ORDER BY odoo_integration_id DESC LIMIT 1")) ?: [];
$odoo_id = intval($row_odoo['odoo_integration_id'] ?? 0);
$odoo_base_url = nullable_htmlentities($row_odoo['base_url'] ?? '');
$odoo_database = nullable_htmlentities($row_odoo['database_name'] ?? '');
$odoo_username = nullable_htmlentities($row_odoo['username'] ?? '');
$odoo_has_key = !empty($row_odoo['api_key_enc']);
$odoo_enabled = intval($row_odoo['enabled'] ?? 0);
$odoo_sso_enabled = intval($row_odoo['sso_enabled'] ?? 0);
$odoo_sso_client_id = nullable_htmlentities($row_odoo['sso_client_id'] ?? '');
$odoo_sso_company_id = intval($row_odoo['sso_company_id'] ?? 0);
$odoo_sso_has_secret = !empty($row_odoo['sso_secret_enc']);
$odoo_last_test_at = $row_odoo['last_test_at'] ?? null;
$odoo_last_test_success = $row_odoo['last_test_success'] ?? null;
$odoo_last_test_error = nullable_htmlentities($row_odoo['last_test_error'] ?? '');
// API protocol (odoo_integrations.api_protocol, DB 2.6.91): 'jsonrpc' / 'json2' in
// Automatic mode, 'rpc_pinned' when pinned - see OdooConnectorFactory. A row read
// before the migration has no such key and reads as Automatic/JSON-RPC.
// Until then the protocol select is disabled: the save handler can't store a choice.
$odoo_protocol_column = $row_odoo
    ? \ITFlow\Integrations\Odoo\OdooConnectorFactory::hasProtocolColumn($row_odoo)
    : mysqli_num_rows(mysqli_query($mysqli, "SHOW COLUMNS FROM odoo_integrations LIKE 'api_protocol'")) > 0;
$odoo_protocol_stored = \ITFlow\Integrations\Odoo\OdooConnectorFactory::storedProtocol($row_odoo);
$odoo_protocol_pinned = $odoo_protocol_stored === \ITFlow\Integrations\Odoo\OdooConnectorFactory::STORED_JSONRPC_PINNED;
$odoo_protocol_json2 = $odoo_protocol_stored === \ITFlow\Integrations\Odoo\OdooConnectorFactory::PROTOCOL_JSON2;

// Google Workspace - net new, mirrors microsoft_integrations' shape. No OAuth
// client secret: Google's service-account flow signs its own JWT from the
// pasted key file (src/Integrations/Google/GoogleDirectoryClient.php).
$row_google = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM google_integrations ORDER BY google_integration_id DESC LIMIT 1")) ?: [];
$google_id = intval($row_google['google_integration_id'] ?? 0);
$google_delegated_admin_email = nullable_htmlentities($row_google['delegated_admin_email'] ?? '');
$google_workspace_domain = nullable_htmlentities($row_google['workspace_domain'] ?? '');
$google_has_key = !empty($row_google['service_account_json_enc']);
$google_enabled = intval($row_google['enabled'] ?? 0);
$google_last_test_at = $row_google['last_test_at'] ?? null;
$google_last_test_success = $row_google['last_test_success'] ?? null;
$google_last_test_error = nullable_htmlentities($row_google['last_test_error'] ?? '');

// ─── Field Mapping (directory_field_mappings, via src/Directory/FieldMapping.php) ──
// Canonical source fields per provider - MUST exactly match the literal strings
// each mapper's own sourceValues/extractSourceValue table recognizes (grepped from
// OdooDirectoryMapper::syncEmployee(), MicrosoftDirectoryMapper::buildMappedFieldsSql(),
// and GoogleDirectoryMapper's own docblock/resolveTargetValues() on 2026-09-09) so a
// row saved here actually takes effect the next time that provider syncs. Merged
// below with whatever's actually configured in directory_field_mappings so every
// provider's section is usable even before a single row exists for it - only Odoo's
// 4 rows are seeded by DB update 2.6.79; Microsoft/Google start empty.
$directory_field_canonical = [
    'odoo' => [
        'job_title'    => 'Job Title',
        'work_phone'   => 'Work Phone',
        'mobile_phone' => 'Mobile Phone',
        'work_email'   => 'Work Email (also always used to match/create an employee - this mapping only controls whether it additionally writes to the field chosen below)',
    ],
    'microsoft' => [
        'jobTitle'       => 'Job Title',
        'mobilePhone'    => 'Mobile Phone',
        'businessPhones' => 'Business Phone (first number on the account)',
        'mail'           => 'Mail (also always used to match/create an employee - this mapping only controls whether it additionally writes to the field chosen below)',
    ],
    'google' => [
        'organizations[0].title' => 'Job Title (organizations[0].title)',
        'phones.work'            => 'Work Phone',
        'phones.mobile'          => 'Mobile Phone',
        'primaryEmail'           => 'Primary Email (also always used to match/create an employee - this mapping only controls whether it additionally writes to the field chosen below)',
        'orgUnitPath'            => 'Org Unit Path (also always used for the department link - this mapping only controls whether it additionally writes to the field chosen below)',
    ],
];
$directory_field_target_labels = [];
foreach (\ITFlow\Directory\FieldMapping::ALLOWED_TARGET_FIELDS as $dft) {
    $directory_field_target_labels[$dft] = ucwords(str_replace(['contact_', '_'], ['', ' '], $dft));
}
$directory_field_rows = []; // provider => list of {source_field,label,target_field,enabled}
foreach ($directory_field_canonical as $df_provider => $df_fields) {
    $df_existing = \ITFlow\Directory\FieldMapping::allForProvider($mysqli, $df_provider);
    $df_by_source = [];
    foreach ($df_existing as $df_row) {
        $df_by_source[$df_row['source_field']] = $df_row;
    }
    $df_rows = [];
    foreach ($df_fields as $df_source => $df_label) {
        $df_ex = $df_by_source[$df_source] ?? null;
        $df_rows[] = [
            'source_field' => $df_source,
            'label'        => $df_label,
            'target_field' => $df_ex['target_field'] ?? '',
            'enabled'      => $df_ex ? $df_ex['enabled'] : false,
        ];
        unset($df_by_source[$df_source]);
    }
    // Any row already in the DB for a source field this UI version doesn't otherwise
    // list (a hand-edited row, or a field a future version adds) - stay visible rather
    // than silently hiding an active mapping.
    foreach ($df_by_source as $df_source => $df_ex) {
        $df_rows[] = [
            'source_field' => $df_source,
            'label'        => $df_source,
            'target_field' => $df_ex['target_field'],
            'enabled'      => $df_ex['enabled'],
        ];
    }
    $directory_field_rows[$df_provider] = $df_rows;
}
?>

<style nonce="<?php echo $csp_nonce; ?>">
    /* Card-header rhythm for this page only.
       The six cards on a tab mixed 41px headers (title only) with 45px ones
       (title + button), and both sat 16px short of the 57px headers on the
       sibling Settings pages (Users, Modules, Theme). Padding alone cannot
       reconcile them because a button is taller than a line of text, so pin a
       floor instead: 3.5625rem = 57px, exactly what `card-header py-3` produces
       elsewhere. Scoped to #integrationsPanels so no other page moves. */
    #integrationsPanels .card > .card-header { min-height: 3.5625rem; }
</style>

<div class="it-page-header">
    <div class="it-page-header-row">
        <div>
            <h1 class="it-page-title">Integrations</h1>
            <p class="it-page-subtitle">Connect <?= htmlspecialchars(APP_NAME) ?> to the RMM, backup, firewall, network and directory systems it reads from, including Odoo (Odoo tab).</p>
        </div>
    </div>
</div>

<ul class="nav nav-tabs mb-3" id="integrationsTabs">
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'rmm'       ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-rmm"       data-tabkey="rmm"><i class="fas fa-desktop me-1"></i>RMM</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'backups'   ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-backups"   data-tabkey="backups"><i class="fas fa-cloud-upload-alt me-1"></i>Backups</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'firewalls' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-firewalls" data-tabkey="firewalls"><i class="fas fa-fire-alt me-1"></i>Firewalls</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'unifi'     ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-unifi"     data-tabkey="unifi"><i class="fas fa-wifi me-1"></i>UniFi</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'directorysync' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-directorysync" data-tabkey="directorysync"><i class="fas fa-address-book me-1"></i>Directory Sync</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'odoo' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-odoo" data-tabkey="odoo"><i class="fas fa-cogs me-1"></i>Odoo</a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $active_tab === 'devicesync' ? 'active' : '' ?>" data-bs-toggle="tab" href="#tab-devicesync" data-tabkey="devicesync"><i class="fas fa-laptop me-1"></i>Device Sync</a>
    </li>
</ul>

<div class="tab-content" id="integrationsPanels">

<!-- ═══════════════════════════════════════════════════════════════════════════
     RMM TAB
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'rmm' ? 'show active' : '' ?>" id="tab-rmm">

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-desktop me-2"></i>RMM Integration Settings</h3>
            <?php if ($config_module_enable_rmm): ?>
                <span class="badge text-bg-success"><i class="fas fa-check-circle me-1"></i>Module Enabled</span>
            <?php else: ?>
                <span class="badge text-bg-secondary"><i class="fas fa-times-circle me-1"></i>Module Disabled</span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group mb-2">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="rmm_module_enabled"
                               name="config_module_enable_rmm" value="1" <?= $config_module_enable_rmm ? 'checked' : '' ?>>
                        <label class="form-check-label" for="rmm_module_enabled">Enable RMM module (shows RMM features in asset and department pages)</label>
                    </div>
                </div>
                <button type="submit" name="save_rmm_module_settings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save Module Settings
                </button>
            </form>
        </div>
    </div>

    <?php if ($config_module_enable_rmm): ?>
    <div class="card mb-3">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-desktop me-2"></i>Connect/Remote Preference</h3>
        </div>
        <div class="card-body">
            <p class="text-muted small">When a device is monitored by both Tactical RMM and Level.io at the same time, this controls which integration is used for the Connect button and status display on the asset page and asset list.</p>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group mb-2">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="rmm_prefer_tactical"
                               name="config_rmm_prefer_tactical" value="1" <?= $config_rmm_prefer_tactical ? 'checked' : '' ?>>
                        <label class="form-check-label" for="rmm_prefer_tactical">Prefer Tactical RMM for Connect/Remote when a device is tracked by multiple RMMs</label>
                    </div>
                    <small class="form-text text-muted">When off, no preference is applied and whichever integration synced/linked most recently is shown.</small>
                </div>
                <button type="submit" name="save_rmm_prefer_settings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save Preference
                </button>
            </form>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-ticket-alt me-2"></i>Automatic Ticket Creation</h3>
        </div>
        <div class="card-body">
            <p class="text-muted small">When a new RMM alert comes in with one of the selected severities, a ticket will be created automatically.</p>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <?php
                $auto_ticket_severities = array_filter(explode(',', $config_rmm_auto_ticket_severities));
                foreach (['critical' => 'Critical', 'error' => 'Error', 'warning' => 'Warning', 'info' => 'Info'] as $sev => $label):
                ?>
                <div class="form-check form-check form-check-inline">
                    <input type="checkbox" class="form-check-input" id="rmm_auto_ticket_<?= $sev ?>"
                           name="auto_ticket_severities[]" value="<?= $sev ?>"
                           <?= in_array($sev, $auto_ticket_severities) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="rmm_auto_ticket_<?= $sev ?>"><?= $label ?></label>
                </div>
                <?php endforeach; ?>
                <div class="mt-3">
                    <button type="submit" name="save_rmm_auto_ticket_settings" class="btn btn-primary btn-sm">
                        <i class="fas fa-check me-1"></i>Save Automation Settings
                    </button>
                </div>
            </form>
        </div>
    </div>

<?php
    require_once dirname(__DIR__) . '/includes/rmm_alert_routes.php';
    $at_default = 0; $at_routes = []; $at_ready = false;
    $at_q = @mysqli_query($mysqli, "SELECT config_rmm_alert_ticket_category_id AS c FROM settings WHERE company_id = 1");
    if ($at_q) {
        $at_ready = true;
        $at_default = intval((mysqli_fetch_assoc($at_q) ?: [])['c'] ?? 0);
        $at_rq = @mysqli_query($mysqli, "SELECT * FROM rmm_alert_ticket_routes ORDER BY sort, id");
        while ($at_rq && ($at_r = mysqli_fetch_assoc($at_rq))) { $at_routes[] = $at_r; }
    }
    $at_cats = [];
    $at_cq = mysqli_query($mysqli, "SELECT category_id, category_name FROM categories WHERE category_type = 'Ticket' AND category_archived_at IS NULL ORDER BY category_name ASC");
    while ($at_c = mysqli_fetch_assoc($at_cq)) { $at_cats[intval($at_c['category_id'])] = $at_c['category_name']; }
    $at_has_maint = false;
    foreach ($at_cats as $at_n) { if (strtolower($at_n) === 'maintenance') { $at_has_maint = true; } }
    $at_default_name = $at_cats[$at_default] ?? '';
    $at_sevs = array_filter(explode(',', $config_rmm_auto_ticket_severities));
?>
    <div class="card mb-3" id="alert-ticket-card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-folder-open me-2"></i>Alert tickets</h3>
        </div>
        <div class="card-body">
            <?php if (!$at_ready): ?>
                <p class="text-muted mb-0">Run the database update (Administration &gt; Database updates) to choose a category for alert tickets.</p>
            <?php else: ?>
            <p class="text-muted small">Pick the ticket category that tickets made from RMM alerts go into, both the automatic ones above and the ones you create by hand from an alert.
                Leave it on &quot;No category&quot; to keep today&rsquo;s behaviour.</p>
            <form action="post.php" method="post" autocomplete="off" id="alert-ticket-form">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="mb-3" style="max-width:28rem">
                    <label class="form-label" for="alert_ticket_category_id">Category for alert tickets</label>
                    <select class="form-select" id="alert_ticket_category_id" name="alert_ticket_category_id">
                        <option value="0">No category</option>
                        <?= ticketCategoryOptions($mysqli, $at_default) ?>
                    </select>
                </div>

                <h4 class="h6">Different category for some alerts <span class="text-muted fw-normal">(optional)</span></h4>
                <p class="text-muted small mb-2">The most specific route wins: the kind of check first, then where the alert came from, then its severity, then the category above.</p>
                <div class="table-responsive">
                <table class="table table-sm align-middle" id="alert-route-table">
                    <thead><tr><th>When the alert is</th><th>Use this category</th><th>Priority</th><th class="text-end"></th></tr></thead>
                    <tbody id="alert-route-rows">
                    <?php
                    $at_when_opts = function ($sel) {
                        $o = '<option value="">Choose...</option><optgroup label="Kind of check">';
                        foreach (RMM_ALERT_ROUTE_FAMILIES as $k => $d) { $v = "check_prefix:$k"; $o .= '<option value="' . $v . '"' . ($sel === $v ? ' selected' : '') . '>' . htmlspecialchars($d[0]) . '</option>'; }
                        $o .= '</optgroup><optgroup label="Where it came from">';
                        foreach (RMM_ALERT_ROUTE_SOURCES as $k => $l) { $v = "source:$k"; $o .= '<option value="' . $v . '"' . ($sel === $v ? ' selected' : '') . '>' . htmlspecialchars($l) . '</option>'; }
                        $o .= '</optgroup><optgroup label="Severity">';
                        foreach (RMM_ALERT_ROUTE_SEVERITIES as $k => $l) { $v = "severity:$k"; $o .= '<option value="' . $v . '"' . ($sel === $v ? ' selected' : '') . '>' . htmlspecialchars($l) . '</option>'; }
                        return $o . '</optgroup>';
                    };
                    $at_row = function ($when, $cat, $prio) use ($at_when_opts) {
                        $h = '<tr class="alert-route-row"><td><select class="form-select form-select-sm" name="route_when[]" aria-label="When the alert is">' . $at_when_opts($when) . '</select></td>';
                        $h .= '<td><select class="form-select form-select-sm" name="route_category[]" aria-label="Category"><option value="">Choose...</option>' . ticketCategoryOptions($GLOBALS['mysqli'], $cat) . '</select></td>';
                        $h .= '<td><select class="form-select form-select-sm" name="route_priority[]" aria-label="Priority"><option value="">Keep the usual</option>';
                        foreach (RMM_ALERT_ROUTE_PRIORITIES as $p) { $h .= '<option value="' . $p . '"' . ($prio === $p ? ' selected' : '') . '>' . $p . '</option>'; }
                        return $h . '</select></td><td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger alert-route-remove"><i class="fas fa-trash-alt me-1"></i>Remove</button></td></tr>';
                    };
                    foreach ($at_routes as $at_r) { echo $at_row($at_r['match_type'] . ':' . $at_r['match_value'], intval($at_r['category_id']), (string) $at_r['priority']); }
                    ?>
                    </tbody>
                </table>
                </div>
                <template id="alert-route-template"><?= $at_row('', 0, '') ?></template>
                <button type="button" class="btn btn-outline-secondary btn-sm mb-3" id="alert-route-add"><i class="fas fa-plus me-1"></i>Add a route</button>

                <p class="mb-3" id="alert-ticket-note" aria-live="polite">
                    <i class="fas fa-info-circle me-1 text-muted"></i><span id="alert-ticket-note-text"><?= htmlspecialchars(rmmAlertRouteSummary($at_sevs, $at_default_name, count($at_routes))) ?></span>
                </p>

                <button type="submit" name="save_rmm_alert_ticket_settings" class="btn btn-primary btn-sm"><i class="fas fa-check me-1"></i>Save alert ticket settings</button>
            </form>
            <?php if (!$at_has_maint): ?>
            <form action="post.php" method="post" class="mt-3">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <button type="submit" name="create_rmm_alert_maintenance_category" class="btn btn-outline-secondary btn-sm"><i class="fas fa-wrench me-1"></i>Create a Maintenance category and use it</button>
                <span class="text-muted small ms-2">There is no ticket category called Maintenance yet.</span>
            </form>
            <?php endif; ?>
            <script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
            (function () {
                var rows = document.getElementById('alert-route-rows'), tpl = document.getElementById('alert-route-template');
                var add = document.getElementById('alert-route-add');
                var cat = document.getElementById('alert_ticket_category_id'), text = document.getElementById('alert-ticket-note-text');
                if (!rows || !tpl || !add || !cat || !text) { return; }
                function names() {
                    var out = [], boxes = document.querySelectorAll('input[name="auto_ticket_severities[]"]:checked');
                    for (var i = 0; i < boxes.length; i++) { out.push(boxes[i].value); }
                    return out;
                }
                function update() {
                    var s = names(), n = rows.querySelectorAll('tr').length;
                    var sev = s.length > 1 ? s.slice(0, -1).join(', ') + ' and ' + s[s.length - 1] : (s[0] || '');
                    var c = cat.value !== '0' ? cat.options[cat.selectedIndex].text : '';
                    if (!sev) { text.textContent = 'Automatic ticket creation is off (no severity is selected above). Tickets made by hand from an alert still use these categories.'; return; }
                    text.textContent = 'New alerts at severity ' + sev + ' create a ticket ' + (c ? 'in the "' + c + '" category' : 'with no category') + (n ? ', except where one of the routes below applies (' + n + ').' : '.');
                }
                add.addEventListener('click', function () { rows.appendChild(tpl.content.cloneNode(true)); update(); });
                rows.addEventListener('click', function (e) {
                    var b = e.target.closest ? e.target.closest('.alert-route-remove') : null;
                    if (b) { var tr = b.closest('tr'); tr.parentNode.removeChild(tr); update(); }
                });
                cat.addEventListener('change', update);
                document.addEventListener('change', function (e) { if (e.target && e.target.name === 'auto_ticket_severities[]') { update(); } });
                update();
            })();
            </script>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-chart-line me-2"></i>Device Metrics</h3>
            <?php if ($config_enable_device_metrics): ?>
                <span class="badge text-bg-success"><i class="fas fa-check-circle me-1"></i>Collecting</span>
            <?php else: ?>
                <span class="badge text-bg-secondary"><i class="fas fa-pause-circle me-1"></i>Paused</span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-3">
                Records CPU, memory, disk and network history from devices running the built-in agent and draws it on the
                <strong>Performance</strong> tab of each asset. For devices managed by Tactical RMM only uptime and pending
                restart are recorded. Turning this off stops collection from connected
                RMMs; devices running the built-in agent keep reporting, and old samples are still summarized and
                removed. Collection runs from <span class="text-monospace">cron/metrics_collect.php</span>; if that
                cron entry is not installed, nothing is collected from connected RMMs.
            </p>
            <?php $metric_status = \ITFlow\Metrics\MetricRetentionService::status($mysqli); ?>
            <p class="small mb-3">
                Stored samples: about <?= number_format($metric_status['rows']) ?> rows,
                <?= number_format($metric_status['bytes'] / 1048576) ?> MB.
                Oldest: <?= $metric_status['oldest'] !== null ? htmlspecialchars($metric_status['oldest']) . ' UTC' : 'none' ?>.
                Last cleanup: <?= $metric_status['last_cleanup'] !== null ? htmlspecialchars($metric_status['last_cleanup']) : 'none recorded' ?>.
                <?php if ($metric_status['left'] > 0): ?>
                <span class="d-block"><strong>Cleaning up, about <?= number_format($metric_status['left']) ?> rows left.</strong>
                    It continues in the background with each cron run. To finish it sooner, run this on the server in the install folder
                    (it can be stopped at any time): <code>sudo -u www-data php scripts/metrics_cleanup.php</code></span>
                <?php endif; ?>
                <span class="text-muted d-block">The database file does not shrink after a cleanup; the space is used again for new data.</span>
            </p>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group mb-3">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="enable_device_metrics"
                               name="config_enable_device_metrics" value="1" <?= $config_enable_device_metrics ? 'checked' : '' ?>>
                        <label class="form-check-label" for="enable_device_metrics">Collect device performance metrics</label>
                    </div>
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="small text-muted mb-1" for="metrics_interval">Collection interval (seconds)</label>
                        <input type="number" class="form-control form-control-sm" id="metrics_interval"
                               name="config_metrics_collect_interval_seconds" min="60" max="3600" step="30"
                               value="<?= intval($config_metrics_collect_interval_seconds) ?>">
                        <small class="form-text text-muted">The cron entry is the real floor &mdash; a 300s interval on a 15-minute cron collects every 15 minutes.</small>
                    </div>
                    <div class="col-md-4">
                        <label class="small text-muted mb-1" for="metrics_raw_days">Keep full-resolution samples (days)</label>
                        <input type="number" class="form-control form-control-sm" id="metrics_raw_days"
                               name="config_metrics_raw_retention_days" min="1" max="365"
                               value="<?= intval($config_metrics_raw_retention_days) ?>">
                        <small class="form-text text-muted">Older samples are rolled up to hourly, not deleted outright.</small>
                    </div>
                    <div class="col-md-4">
                        <label class="small text-muted mb-1" for="metrics_hour_days">Keep hourly rollups (days)</label>
                        <input type="number" class="form-control form-control-sm" id="metrics_hour_days"
                               name="config_metrics_hour_retention_days" min="1" max="3650"
                               value="<?= intval($config_metrics_hour_retention_days) ?>">
                        <small class="form-text text-muted">Daily rollups are kept indefinitely; they are tiny.</small>
                    </div>
                </div>
                <button type="submit" name="save_device_metrics_settings" class="btn btn-primary btn-sm mt-2">
                    <i class="fas fa-check me-1"></i>Save Metrics Settings
                </button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-plug me-2"></i>RMM Integrations</h3>
            <button class="btn btn-primary btn-sm js-rmm-reset-modal" data-bs-toggle="modal" data-bs-target="#rmm_addIntegrationModal">
                <i class="fas fa-plus me-1"></i>Add Integration
            </button>
        </div>
        <div class="card-body p-0">
            <?php if (mysqli_num_rows($sql_rmm_integrations) == 0): ?>
                <div class="it-empty-state">
                    <div class="it-empty-icon"><i class="fas fa-plug"></i></div>
                    <p class="it-empty-title">No integrations configured</p>
                    <p class="it-empty-subtitle">Add a Tactical RMM, Level.io or Action1 connection to start syncing devices into Assets.</p>
                    <div class="it-empty-actions">
                        <button class="btn btn-primary btn-sm js-rmm-reset-modal" data-bs-toggle="modal" data-bs-target="#rmm_addIntegrationModal">
                            <i class="fas fa-plus me-1"></i>Add Integration
                        </button>
                    </div>
                </div>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Name</th>
                        <th>Provider</th>
                        <th>API URL</th>
                        <th>Status</th>
                        <th>Last Sync</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                mysqli_data_seek($sql_rmm_integrations, 0);
                while ($intg = mysqli_fetch_assoc($sql_rmm_integrations)):
                    $intg_id   = intval($intg['id']);
                    $intg_type = $intg['type'] ?? 'tactical_rmm';
                    $last_sync_row = mysqli_fetch_assoc(mysqli_query($mysqli,
                        "SELECT MAX(finished_at) as ls FROM rmm_sync_log WHERE integration_id=$intg_id LIMIT 1"
                    ));
                    $provider_label = ['tactical_rmm' => 'Tactical RMM', 'level' => 'Level.io', 'action1' => 'Action1'][$intg_type] ?? $intg_type;
                    $provider_color = ['tactical_rmm' => 'info',         'level' => 'primary',   'action1' => 'warning'][$intg_type] ?? 'secondary';
                ?>
                <tr>
                    <td class="ps-3 fw-bold"><?= nullable_htmlentities($intg['name']) ?></td>
                    <td><span class="badge text-bg-<?= $provider_color ?>"><?= $provider_label ?></span></td>
                    <td class="text-muted small"><?= nullable_htmlentities($intg['api_url']) ?></td>
                    <td><?= $intg['enabled'] ? '<span class="badge text-bg-success">Enabled</span>' : '<span class="badge text-bg-secondary">Disabled</span>' ?></td>
                    <td class="text-muted small"><?= $last_sync_row['ls'] ? nullable_htmlentities($last_sync_row['ls']) : 'Never' ?></td>
                    <td class="text-end pe-3" style="white-space:nowrap">
                        <button class="btn btn-xs btn-info js-rmm-test" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-plug me-1"></i>Test
                        </button>
                        <button class="btn btn-xs btn-success js-rmm-sync" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-sync me-1"></i>Sync Now
                        </button>
                        <button class="btn btn-xs btn-secondary js-rmm-edit"
                                data-intg='<?= jsonForScript([
                                    "id"              => $intg_id,
                                    "name"            => $intg['name'],
                                    "type"            => $intg_type,
                                    "api_url"         => $intg['api_url'],
                                    "web_url"         => $intg['web_url'] ?? '',
                                    "enabled"         => intval($intg['enabled']),
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'>
                            <i class="fas fa-edit"></i>
                        </button>
                        <form action="post.php" method="post" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="integration_id" value="<?= $intg_id ?>">
                            <button type="submit" name="delete_rmm_integration" class="btn btn-xs btn-danger confirm-link">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // Client mapping queue, stale-asset settings and review queue (src/Integrations/ClientMap.php, src/Assets/StaleAssets.php)
    $rmm_map = new \ITFlow\Integrations\ClientMap($mysqli);
    $rmm_map_pending = $rmm_map->rows('pending');
    $rmm_map_mapped  = array_merge($rmm_map->rows('mapped'), $rmm_map->rows('ignored'));
    $rmm_stale = new \ITFlow\Assets\StaleAssets($mysqli);
    $rmm_stale_queue = $rmm_stale->pending();
    $rmm_clients_list = [];
    mysqli_data_seek($sql_rmm_clients, 0);
    while ($rc = mysqli_fetch_assoc($sql_rmm_clients)) { $rmm_clients_list[] = ['id' => intval($rc['client_id']), 'name' => $rc['client_name']]; }
    ?>

    <div class="card mb-3" id="client-mapping">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-link me-2"></i>Client mapping</h3>
            <?php if ($rmm_map_pending): ?><span class="badge text-bg-warning"><?= count($rmm_map_pending) ?> need mapping</span><?php else: ?><span class="badge text-bg-success">Nothing waiting</span><?php endif; ?>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-3">An RMM names its own clients or groups. A name that matches a department exactly is used as before. A name that matches nothing is no longer skipped silently: it waits here until you map it to a department or ignore it, and the next sync uses your answer.</p>
            <?php if ($rmm_map_pending): ?>
            <div class="table-responsive mb-3">
                <table class="table table-sm align-middle mb-0" data-mapping-queue="1">
                    <thead class="text-muted small"><tr><th>RMM client / group</th><th>Integration</th><th>Seen</th><th>Example device</th><th style="min-width:260px">Map to</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rmm_map_pending as $mp): ?>
                        <tr>
                            <td class="fw-bold"><?= nullable_htmlentities($mp['external_name']) ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($mp['integration_name'] ?? ('#' . $mp['integration_id'])) ?></td>
                            <td class="text-muted small"><?= intval($mp['seen_count']) ?>x, last <?= nullable_htmlentities($mp['last_seen_at']) ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($mp['sample_host'] ?? '') ?></td>
                            <td colspan="2">
                                <form action="post.php" method="post" class="d-flex gap-2 align-items-center">
                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                    <input type="hidden" name="map_id" value="<?= intval($mp['map_id']) ?>">
                                    <select name="client_id" class="form-select form-select-sm" required>
                                        <option value="">Choose a department...</option>
                                        <?php foreach ($rmm_clients_list as $rc): ?><option value="<?= $rc['id'] ?>"><?= nullable_htmlentities($rc['name']) ?></option><?php endforeach; ?>
                                    </select>
                                    <button type="submit" name="map_integration_client" class="btn btn-sm btn-primary text-nowrap"><i class="fas fa-check me-1"></i>Map</button>
                                    <button type="submit" name="ignore_integration_client" class="btn btn-sm btn-outline-secondary text-nowrap" formnovalidate>Ignore</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php if ($rmm_map_mapped): ?>
            <h6 class="text-muted text-uppercase small mb-2">Saved answers</h6>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <tbody>
                    <?php foreach ($rmm_map_mapped as $mm): ?>
                        <tr>
                            <td class="fw-bold"><?= nullable_htmlentities($mm['external_name']) ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($mm['integration_name'] ?? ('#' . $mm['integration_id'])) ?></td>
                            <td><?= $mm['map_status'] === 'mapped' ? '<i class="fas fa-arrow-right text-muted me-1"></i>' . nullable_htmlentities($mm['client_name'] ?? '') : '<span class="badge text-bg-secondary">Ignored</span>' ?></td>
                            <td class="text-end">
                                <form action="post.php" method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                    <input type="hidden" name="map_id" value="<?= intval($mm['map_id']) ?>">
                                    <button type="submit" name="reopen_integration_client" class="btn btn-xs btn-outline-secondary">Ask again</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php elseif (!$rmm_map_pending): ?>
                <p class="text-muted small mb-0">No client names have needed mapping.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-3" id="stale-assets">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-archive me-2"></i>Stale assets</h3>
            <?php if ($rmm_stale_queue): ?><span class="badge text-bg-warning"><?= count($rmm_stale_queue) ?> to review</span><?php endif; ?>
        </div>
        <div class="card-body">
            <form action="post.php" method="post" class="row g-2 align-items-center mb-3">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="col-auto">
                    <div class="form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="stale_asset_retire_enabled" name="stale_asset_retire_enabled" value="1" <?= \ITFlow\Platform\PlatformSettings::bool($mysqli, 'stale_asset_retire_enabled') ? 'checked' : '' ?>>
                        <label class="form-check-label" for="stale_asset_retire_enabled">Retire assets whose RMM agent has been silent for</label>
                    </div>
                </div>
                <div class="col-auto"><input type="number" class="form-control form-control-sm" style="width:6rem" name="stale_asset_retire_days" min="7" max="3650" value="<?= \ITFlow\Platform\PlatformSettings::int($mysqli, 'stale_asset_retire_days', 7, 3650) ?>"></div>
                <div class="col-auto">days</div>
                <div class="col-auto"><button type="submit" name="save_stale_asset_settings" class="btn btn-sm btn-primary"><i class="fas fa-check me-1"></i>Save</button></div>
                <div class="col-12 text-muted small">Off by default. A retired asset is archived, not deleted, and appears below for review. A device that reports in again is restored automatically.</div>
            </form>
            <?php if ($rmm_stale_queue): ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" data-stale-queue="1">
                    <thead class="text-muted small"><tr><th>Asset</th><th>Department</th><th>Last seen</th><th>Retired</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($rmm_stale_queue as $sq): ?>
                        <tr>
                            <td class="fw-bold"><?= nullable_htmlentities($sq['asset_name']) ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($sq['client_name'] ?? '') ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($sq['last_seen']) ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($sq['created_at']) ?></td>
                            <td class="text-end text-nowrap">
                                <form action="post.php" method="post" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                    <input type="hidden" name="queue_id" value="<?= intval($sq['queue_id']) ?>">
                                    <button type="submit" name="restore_retired_asset" class="btn btn-xs btn-outline-primary">Restore</button>
                                    <button type="submit" name="confirm_retired_asset" class="btn btn-xs btn-outline-secondary">Confirm</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Sync Log</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_rmm_log = mysqli_query($mysqli,
                "SELECT l.*, i.name as integration_name, i.type as integration_type, u.user_name AS triggered_name
                 FROM rmm_sync_log l
                 LEFT JOIN users u ON u.user_id = l.triggered_by AND l.triggered_by > 0
                 LEFT JOIN rmm_integrations i ON i.id = l.integration_id
                 WHERE i.type IN ('tactical_rmm','level','action1') OR i.id IS NULL
                 ORDER BY l.id DESC LIMIT 20"
            );
            if (mysqli_num_rows($sql_rmm_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No sync history yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Integration</th>
                        <th>Started</th>
                        <th>Run</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th>Updated</th>
                        <th>Matched</th>
                        <th>Skipped</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php while ($lr = mysqli_fetch_assoc($sql_rmm_log)):
                    $badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-warning'];
                ?>
                <tr>
                    <td class="ps-3">
                        <?= nullable_htmlentities($lr['integration_name']) ?>
                        <?php $tp = $lr['integration_type'] ?? ''; if ($tp): ?>
                        <span class="badge text-bg-secondary ms-1" style="font-size:10px"><?= ['level' => 'Level.io', 'action1' => 'Action1'][$tp] ?? 'Tactical' ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                    <td class="small"><?= intval($lr['triggered_by'] ?? 0) > 0 ? '<span class="badge text-bg-light border" title="Started by ' . nullable_htmlentities($lr['triggered_name'] ?? 'a user') . '">Manual</span>' : '<span class="badge text-bg-info">Auto</span>' ?></td>
                    <td><span class="badge <?= $badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= htmlspecialchars($lr['status']) ?></span></td>
                    <td><?= intval($lr['assets_created']) ?></td>
                    <td><?= intval($lr['assets_updated']) ?></td>
                    <td><?= intval($lr['assets_matched']) ?></td>
                    <td><?= intval($lr['assets_skipped']) ?></td>
                    <td class="text-muted small" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= nullable_htmlentities($lr['errors']) ?>"><?php if (!empty($lr['error_code'])) { ?><span class="badge text-bg-warning"><?= nullable_htmlentities($ms_error_labels[$lr['error_code']] ?? $lr['error_code']) ?></span> <?php } ?><?= nullable_htmlentities($lr['errors']) ?></td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Add/Edit RMM Integration Modal -->
    <div class="modal fade" id="rmm_addIntegrationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="rmm_integrationModalTitle">Add RMM Integration</h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <form action="post.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <input type="hidden" name="integration_id" id="rmm_edit_integration_id" value="">
                    <div class="modal-body">

                        <div class="form-group">
                            <label class="small">Provider Type</label>
                            <div class="btn-group btn-group-sm w-100" role="group">
                                <input type="radio" class="btn-check js-rmm-type-radio" name="integration_type" id="rmm_type_tactical"
                                       value="tactical_rmm" checked>
                                <label class="btn btn-outline-info flex-fill" for="rmm_type_tactical" id="rmm_lbl_tactical"
                                       style="border-radius:4px 0 0 0">
                                    <i class="fas fa-server me-1"></i>Tactical RMM
                                </label>
                                <input type="radio" class="btn-check js-rmm-type-radio" name="integration_type" id="rmm_type_level"
                                       value="level">
                                <label class="btn btn-outline-primary flex-fill" for="rmm_type_level" id="rmm_lbl_level">
                                    <i class="fas fa-layer-group me-1"></i>Level.io
                                </label>
                                <input type="radio" class="btn-check js-rmm-type-radio" name="integration_type" id="rmm_type_action1"
                                       value="action1">
                                <label class="btn btn-outline-warning flex-fill" for="rmm_type_action1" id="rmm_lbl_action1"
                                       style="border-radius:0 4px 4px 0">
                                    <i class="fas fa-shield-alt me-1"></i>Action1
                                </label>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="small">Integration Name</label>
                            <input type="text" class="form-control form-control-sm" name="integration_name" id="rmm_integration_name" required
                                   placeholder="e.g. Primary Tactical RMM">
                        </div>

                        <div class="form-group">
                            <label class="small" id="rmm_label_api_url">API URL</label>
                            <input type="url" class="form-control form-control-sm" name="integration_api_url" id="rmm_integration_api_url"
                                   placeholder="https://api.yourdomain.com" required>
                            <small class="text-muted" id="rmm_help_api_url">
                                Tactical RMM: enter API server base URL (no trailing slash).
                            </small>
                        </div>

                        <div class="form-group">
                            <label class="small" id="rmm_label_web_url">Dashboard / Web URL</label>
                            <input type="url" class="form-control form-control-sm" name="integration_web_url" id="rmm_integration_web_url"
                                   placeholder="https://rmm.yourdomain.com">
                            <small class="text-muted" id="rmm_help_web_url">Browser-accessible dashboard URL (used for Connect button).</small>
                        </div>

                        <div class="form-group">
                            <label class="small" id="rmm_label_api_key">API Key</label>
                            <input type="password" class="form-control form-control-sm" name="integration_api_key" id="rmm_integration_api_key"
                                   autocomplete="new-password" placeholder="(leave blank to keep existing when editing)">
                            <small class="text-muted" id="rmm_help_api_key">
                                Stored encrypted. Generate in Tactical RMM → Settings → Global Settings → API Keys.
                            </small>
                        </div>

                        <div class="form-group" id="rmm_client_secret_group" style="display:none">
                            <label class="small">Client Secret</label>
                            <input type="password" class="form-control form-control-sm" name="integration_client_secret" id="rmm_integration_client_secret"
                                   autocomplete="new-password" placeholder="(leave blank to keep existing when editing)">
                            <small class="text-muted">Stored encrypted.</small>
                        </div>

                        <div class="form-check form-check form-switch">
                            <input type="checkbox" class="form-check-input" id="rmm_integration_enabled"
                                   name="integration_enabled" value="1" checked>
                            <label class="form-check-label" for="rmm_integration_enabled">Enabled</label>
                        </div>

                        <div id="rmm_test_result" class="mt-3"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="save_rmm_integration" class="btn btn-primary btn-sm">
                            <i class="fas fa-check me-1"></i>Save Integration
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

</div><!-- /#tab-rmm -->

<!-- ═══════════════════════════════════════════════════════════════════════════
     BACKUPS (COMET) TAB
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'backups' ? 'show active' : '' ?>" id="tab-backups">

    <div class="card mb-3">
        <div class="card-header py-2"><h3 class="card-title"><i class="fas fa-fw fa-power-off me-2"></i>Comet Backup Module</h3></div>
        <div class="card-body">
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group mb-2">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="comet_enabled"
                               name="config_comet_enabled" value="1" <?= $config_comet_enabled ? 'checked' : '' ?>>
                        <label class="form-check-label" for="comet_enabled">Enable Comet Backup integration</label>
                    </div>
                    <small class="text-muted">When off, the Backups page, alerts, polling and webhook are inactive. Saved credentials and mappings are kept.</small>
                </div>
                <button type="submit" name="save_comet_module_settings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save Module Settings
                </button>
            </form>
        </div>
    </div>
<?php if (!$config_comet_enabled): ?>
    <div class="alert alert-secondary py-2 mb-3"><i class="fas fa-info-circle me-1"></i>Turn the integration on to configure it.</div>
<?php endif; ?>
    <div id="comet_config_wrap" class="<?= $config_comet_enabled ? '' : 'opacity-50' ?>">

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-cloud-upload-alt me-2"></i>Comet Backup Integration</h3>
            <?php if ($config_comet_enabled): ?>
                <?php if ($comet_connected): ?>
                    <span class="badge text-bg-success"><i class="fas fa-check-circle me-1"></i>Connected</span>
                <?php else: ?>
                    <span class="badge text-bg-danger"><i class="fas fa-times-circle me-1"></i>Cannot reach server</span>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($comet_error): ?>
        <div class="px-3 pt-2">
            <div class="small text-danger"><i class="fas fa-exclamation-triangle me-1"></i><?= nullable_htmlentities($comet_error) ?></div>
        </div>
        <?php endif; ?>
        <div class="card-body">
<?php
require_once __DIR__ . '/../includes/security_crypto.php';
$comet_hook_unreadable = secUnreadable(mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_comet_webhook_secret FROM settings WHERE company_id = 1"))[0] ?? '');
?>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

                <?php $comet_tls_on = comet_verify_tls_enabled(); $comet_ca_bundle = \ITFlow\Platform\PlatformSettings::get($mysqli, 'comet_ca_bundle', ''); ?>
                <?php if (!$comet_tls_on): ?>
                <div class="alert alert-warning small" role="alert">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    <strong>TLS certificate verification is OFF.</strong> The admin password, TOTP code and session key sent to the Comet server can be read or altered by anyone on the network path. Tick "Verify the Comet server's TLS certificate" below and save (if the server uses a private CA or a self-signed certificate, enter its CA bundle path first). A warning is logged on every cron run until this is on.
                </div>
                <?php endif; ?>
                <fieldset <?= $config_comet_enabled ? '' : 'disabled' ?>>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="text-muted small mb-1">Server URL</label>
                            <input type="text" class="form-control form-control-sm" name="config_comet_server_url"
                                   value="<?= nullable_htmlentities($config_comet_server_url) ?>" placeholder="http://10.1.0.35:8060">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="text-muted small mb-1">Admin Username</label>
                            <input type="text" class="form-control form-control-sm" name="config_comet_admin_user" autocomplete="off"
                                   value="<?= nullable_htmlentities($config_comet_admin_user) ?>">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label class="text-muted small mb-1">Admin Password</label>
                            <input type="password" class="form-control form-control-sm" name="config_comet_admin_pass" autocomplete="new-password"
                                   placeholder="<?= $config_comet_admin_pass ? '(saved — leave blank to keep)' : '' ?>">
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="text-muted small mb-1">TOTP Secret <small>(for 2FA admin accounts — base32 secret from your authenticator)</small></label>
                            <input type="password" class="form-control form-control-sm font-monospace"
                                   name="config_comet_totp_secret" autocomplete="new-password"
                                   placeholder="<?= $config_comet_totp_secret ? '(saved)' : 'JBSWY3DPEHPK3PXP...' ?>">
                            <small class="text-muted">Leave blank to keep existing. Stored to generate TOTP codes automatically.</small>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="text-muted small mb-1">Webhook Secret</label>
                            <input type="text" class="form-control form-control-sm font-monospace"
                                   name="config_comet_webhook_secret" autocomplete="off"
                                   value="<?= nullable_htmlentities($config_comet_webhook_secret) ?>"
                                   placeholder="<?= $comet_hook_unreadable ? 'Stored, but can\'t be read' : 'random-secret-string' ?>">
                            <small class="text-muted">Comet sends this in the <code>X-Comet-Secret</code> header. Leave blank to skip verification.</small>
                            <?php if ($comet_hook_unreadable) { ?><small class="form-text text-danger">The stored secret can't be read. It is kept while this field stays empty; type a secret to replace it.</small><?php } ?>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <div class="form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="comet_verify_tls" name="comet_verify_tls" value="1" <?= $comet_tls_on ? 'checked' : '' ?>>
                        <label class="form-check-label" for="comet_verify_tls">Verify the Comet server's TLS certificate (recommended)</label>
                    </div>
                    <small class="text-muted">Applies to https:// server URLs.</small>
                </div>
                <div class="form-group">
                    <label for="comet_ca_bundle" class="small">CA bundle path (optional)</label>
                    <input type="text" class="form-control form-control-sm" id="comet_ca_bundle" name="comet_ca_bundle" value="<?= nullable_htmlentities($comet_ca_bundle) ?>" placeholder="/etc/ssl/certs/comet-ca.pem" autocomplete="off">
                    <small class="text-muted">PEM file with the CA (or the self-signed certificate) that signed the Comet server's certificate. Leave empty to use the system trust store.</small>
                </div>
                <div class="form-group">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="comet_auto_ticket"
                               name="config_comet_auto_ticket" value="1" <?= $config_comet_auto_ticket ? 'checked' : '' ?>>
                        <label class="form-check-label" for="comet_auto_ticket">
                            Auto-create tickets on a failed or missed backup (one ticket per device, closed automatically when a backup succeeds). Off: the alert still shows on the Backups page but no ticket is opened.
                        </label>
                    </div>
                </div>

                <?php if (!empty($config_base_url)): ?>
                <div class="alert alert-secondary py-2 mb-3">
                    <strong><i class="fas fa-link me-1"></i>Webhook URL</strong> — add this in Comet Server → Admin → Server Settings → Webhooks:<br>
                    <code>https://<?= nullable_htmlentities($config_base_url) ?>/comet_webhook.php</code><br>
                    <small class="text-muted">Event: <strong>Job Completed (4201)</strong> &middot; Custom Header: <strong>X-Comet-Secret</strong></small>
                </div>
                <?php endif; ?>

                </fieldset>
                <hr>
                <button type="submit" name="save_comet_settings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save &amp; Test Connection
                </button>
                <?php if ($config_comet_enabled): ?>
                <a href="comet_status.php" class="btn btn-secondary btn-sm ms-2">
                    <i class="fas fa-th-list me-1"></i>View Backup Status
                </a>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- Client mapping -->
    <div class="card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-link me-2"></i>Department → Comet User Mapping</h3>
        </div>
        <div class="card-body p-0">
            <?php if (!$config_comet_enabled || !$comet_connected): ?>
                <p class="text-muted text-center py-3 mb-0">
                    <?= !$config_comet_enabled ? 'Turn the integration on to configure it.' : 'Cannot reach Comet server. Check connection settings.' ?>
                </p>
            <?php else:
                $comet_users = array_keys(comet_get_users() ?: []);
                sort($comet_users);
                $sql_comet_clients = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name");
                $sql_comet_maps    = mysqli_query($mysqli, "SELECT map_client_id, map_comet_username FROM comet_client_map");
                $comet_maps = [];
                while ($m = mysqli_fetch_assoc($sql_comet_maps)) {
                    $comet_maps[intval($m['map_client_id'])] = $m['map_comet_username'];
                }
            ?>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="table-responsive">
                <table class="table table-sm table-borderless table-hover mb-0">
                    <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                        <tr>
                            <th class="ps-3"><?= htmlspecialchars(APP_NAME) ?> Department</th>
                            <th>Comet Username</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php while ($client = mysqli_fetch_assoc($sql_comet_clients)):
                        $cid    = intval($client['client_id']);
                        $cname  = nullable_htmlentities($client['client_name']);
                        $mapped = $comet_maps[$cid] ?? '';
                    ?>
                        <tr>
                            <td class="ps-3"><?= $cname ?></td>
                            <td style="width:55%;">
                                <select class="form-control form-control-sm" name="comet_map[<?= $cid ?>]">
                                    <option value="">— Not mapped —</option>
                                    <?php foreach ($comet_users as $cu): ?>
                                        <option value="<?= htmlspecialchars($cu) ?>" <?= $mapped === $cu ? 'selected' : '' ?>><?= htmlspecialchars($cu) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
                </div>
                <div class="card-footer py-2">
                    <button type="submit" name="save_comet_maps" class="btn btn-primary btn-sm">
                        <i class="fas fa-check me-1"></i>Save Mappings
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

    </div><!-- /#comet_config_wrap -->
</div><!-- /#tab-backups -->

<!-- ═══════════════════════════════════════════════════════════════════════════
     FIREWALLS (SOPHOS CENTRAL) TAB
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'firewalls' ? 'show active' : '' ?>" id="tab-firewalls">

    <!-- Sophos Central connections -->
    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-fire-alt me-2"></i>Sophos Central Connections</h3>
            <button class="btn btn-primary btn-sm js-fw-reset-modal" data-bs-toggle="modal" data-bs-target="#fw_addModal">
                <i class="fas fa-plus me-1"></i>Add Connection
            </button>
        </div>
        <div class="card-body p-0">
            <?php if (mysqli_num_rows($sql_fw_integrations) == 0): ?>
                <div class="it-empty-state">
                    <div class="it-empty-icon"><i class="fas fa-fire-alt"></i></div>
                    <p class="it-empty-title">No Sophos Central connections</p>
                    <p class="it-empty-subtitle">Add a Sophos Central API credential (Client ID + Secret) to start syncing firewall inventory.</p>
                    <div class="it-empty-actions">
                        <button class="btn btn-primary btn-sm js-fw-reset-modal" data-bs-toggle="modal" data-bs-target="#fw_addModal">
                            <i class="fas fa-plus me-1"></i>Add Connection
                        </button>
                    </div>
                </div>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Name</th>
                        <th>Status</th>
                        <th>Last Sync</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                mysqli_data_seek($sql_fw_integrations, 0);
                while ($intg = mysqli_fetch_assoc($sql_fw_integrations)):
                    $intg_id = intval($intg['id']);
                    $last_sync_row = mysqli_fetch_assoc(mysqli_query($mysqli,
                        "SELECT MAX(finished_at) as ls FROM rmm_sync_log WHERE integration_id=$intg_id LIMIT 1"
                    ));
                ?>
                <tr>
                    <td class="ps-3 fw-bold"><?= nullable_htmlentities($intg['name']) ?></td>
                    <td><?= $intg['enabled'] ? '<span class="badge text-bg-success">Enabled</span>' : '<span class="badge text-bg-secondary">Disabled</span>' ?></td>
                    <td class="text-muted small"><?= $last_sync_row['ls'] ? nullable_htmlentities($last_sync_row['ls']) : 'Never' ?></td>
                    <td class="text-end pe-3" style="white-space:nowrap">
                        <button class="btn btn-xs btn-info js-fw-test" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-plug me-1"></i>Test
                        </button>
                        <button class="btn btn-xs btn-success js-fw-sync" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-sync me-1"></i>Sync Now
                        </button>
                        <button class="btn btn-xs btn-secondary js-fw-edit"
                                data-intg='<?= jsonForScript([
                                    "id"               => $intg_id,
                                    "name"             => $intg['name'],
                                    "api_url"          => $intg['api_url'] ?? 'https://api.central.sophos.com',
                                    "web_url"          => $intg['web_url'] ?? '',
                                    "default_client_id"=> intval($intg['default_client_id'] ?? 0),
                                    "enabled"          => intval($intg['enabled']),
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'>
                            <i class="fas fa-edit"></i>
                        </button>
                        <form action="post.php" method="post" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="integration_id" value="<?= $intg_id ?>">
                            <button type="submit" name="delete_rmm_integration" class="btn btn-xs btn-danger confirm-link">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Firewall → Client Mapping -->
    <div class="card mb-3">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-link me-2"></i>Firewall &rarr; Department Mapping</h3>
        </div>
        <div class="card-body p-0">
            <?php if (mysqli_num_rows($sql_fw_assets) === 0): ?>
                <div class="it-empty-state">
                    <div class="it-empty-icon"><i class="fas fa-fire-alt"></i></div>
                    <p class="it-empty-title">No firewalls synced yet</p>
                    <p class="it-empty-subtitle mb-0">Add a Sophos Central connection above and click <strong>Sync Now</strong> to import firewall inventory.</p>
                </div>
            <?php else: ?>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="table-responsive">
                <table class="table table-sm table-borderless table-hover mb-0">
                    <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                        <tr>
                            <th class="ps-3" style="width:28px;"></th>
                            <th>Device</th>
                            <th>Model</th>
                            <th>Firmware</th>
                            <th>Assigned Department</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php while ($fw = mysqli_fetch_assoc($sql_fw_assets)):
                        $st = $fw['rmm_status'] ?: 'unknown';
                        $sc = ['online' => 'success', 'offline' => 'danger', 'unknown' => 'secondary'][$st] ?? 'secondary';
                        $si = ['online' => 'check-circle', 'offline' => 'times-circle', 'unknown' => 'question-circle'][$st] ?? 'question-circle';
                    ?>
                        <tr>
                            <td class="ps-3 text-center"><i class="fas fa-<?= $si ?> text-<?= $sc ?>"></i></td>
                            <td class="fw-bold small">
                                <a href="/agent/asset_details.php?asset_id=<?= intval($fw['asset_id']) ?>">
                                    <?= nullable_htmlentities($fw['hostname'] ?: $fw['asset_name']) ?>
                                </a>
                            </td>
                            <td class="text-muted small"><?= nullable_htmlentities($fw['model']) ?: '—' ?></td>
                            <td class="text-muted small"><?= nullable_htmlentities($fw['os_version']) ?: '—' ?></td>
                            <td style="min-width:200px;">
                                <select class="form-control form-control-sm" name="fw_client_map[<?= intval($fw['asset_id']) ?>]">
                                    <option value="0">— Not assigned —</option>
                                    <?php foreach ($all_fw_clients as $cl): ?>
                                        <option value="<?= $cl['id'] ?>" <?= intval($fw['asset_client_id']) === $cl['id'] ? 'selected' : '' ?>>
                                            <?= nullable_htmlentities($cl['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
                </div>
                <div class="card-footer py-2">
                    <button type="submit" name="save_firewall_client_mappings" class="btn btn-primary btn-sm">
                        <i class="fas fa-check me-1"></i>Save Mappings
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Sophos sync log -->
    <div class="card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Sync Log</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_fw_log = mysqli_query($mysqli,
                "SELECT l.*, i.name as integration_name, u.user_name AS triggered_name
                 FROM rmm_sync_log l
                 LEFT JOIN users u ON u.user_id = l.triggered_by AND l.triggered_by > 0
                 INNER JOIN rmm_integrations i ON i.id = l.integration_id AND i.type = 'sophos_central'
                 ORDER BY l.id DESC LIMIT 20"
            );
            if (mysqli_num_rows($sql_fw_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No sync history yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Connection</th>
                        <th>Started</th>
                        <th>Run</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th>Updated</th>
                        <th>Matched</th>
                        <th>Skipped</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php while ($lr = mysqli_fetch_assoc($sql_fw_log)):
                    $badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-warning'];
                ?>
                <tr>
                    <td class="ps-3"><?= nullable_htmlentities($lr['integration_name']) ?></td>
                    <td class="text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                    <td class="small"><?= intval($lr['triggered_by'] ?? 0) > 0 ? '<span class="badge text-bg-light border" title="Started by ' . nullable_htmlentities($lr['triggered_name'] ?? 'a user') . '">Manual</span>' : '<span class="badge text-bg-info">Auto</span>' ?></td>
                    <td><span class="badge <?= $badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= htmlspecialchars($lr['status']) ?></span></td>
                    <td><?= intval($lr['assets_created']) ?></td>
                    <td><?= intval($lr['assets_updated']) ?></td>
                    <td><?= intval($lr['assets_matched']) ?></td>
                    <td><?= intval($lr['assets_skipped']) ?></td>
                    <td class="text-muted small" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= nullable_htmlentities($lr['errors']) ?></td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Add/Edit Sophos Connection Modal -->
    <div class="modal fade" id="fw_addModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="fw_modalTitle">Add Sophos Central Connection</h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <form action="post.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <input type="hidden" name="integration_id" id="fw_edit_id" value="">
                    <input type="hidden" name="integration_type" value="sophos_central">
                    <div class="modal-body">

                        <div class="form-group">
                            <label class="small">Connection Name</label>
                            <input type="text" class="form-control form-control-sm" name="integration_name" id="fw_name" required
                                   placeholder="e.g. Sophos Central Firewalls">
                        </div>

                        <div class="form-group">
                            <label class="small">API Entry Point</label>
                            <input type="url" class="form-control form-control-sm" name="integration_api_url" id="fw_api_url"
                                   value="https://api.central.sophos.com" required>
                            <small class="text-muted">Fixed Sophos Central endpoint — leave as-is.</small>
                        </div>

                        <div class="form-group">
                            <label class="small">Client ID</label>
                            <input type="password" class="form-control form-control-sm" name="integration_api_key" id="fw_client_id"
                                   autocomplete="new-password" placeholder="(leave blank to keep existing when editing)">
                            <small class="text-muted">From Sophos Central → Global Settings → API Credentials. Single-tenant credentials only.</small>
                        </div>

                        <div class="form-group">
                            <label class="small">Client Secret</label>
                            <input type="password" class="form-control form-control-sm" name="integration_client_secret" id="fw_client_secret"
                                   autocomplete="new-password" placeholder="(leave blank to keep existing when editing)">
                            <small class="text-muted">Stored encrypted.</small>
                        </div>

                        <div class="form-group">
                            <label class="small">Default Department</label>
                            <select class="form-control form-control-sm" name="integration_default_client_id" id="fw_default_client_id">
                                <option value="0">— None —</option>
                                <?php foreach ($all_fw_clients as $cl): ?>
                                <option value="<?= $cl['id'] ?>"><?= nullable_htmlentities($cl['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">Newly-synced firewalls are auto-assigned to this department. Override per-device in the mapping table.</small>
                        </div>

                        <div class="form-check form-check form-switch">
                            <input type="checkbox" class="form-check-input" id="fw_enabled"
                                   name="integration_enabled" value="1" checked>
                            <label class="form-check-label" for="fw_enabled">Enabled</label>
                        </div>

                        <div id="fw_test_result" class="mt-3"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="save_rmm_integration" class="btn btn-primary btn-sm">
                            <i class="fas fa-check me-1"></i>Save Connection
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

</div><!-- /#tab-firewalls -->

<!-- ═══════════════════════════════════════════════════════════════════════════
     UNIFI TAB
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'unifi' ? 'show active' : '' ?>" id="tab-unifi">

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-wifi me-2"></i>UniFi Integration Settings</h3>
            <?php if ($config_module_enable_unifi): ?>
                <span class="badge text-bg-success"><i class="fas fa-check-circle me-1"></i>Module Enabled</span>
            <?php else: ?>
                <span class="badge text-bg-secondary"><i class="fas fa-times-circle me-1"></i>Module Disabled</span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <p class="text-muted small">
                Syncs UniFi access points/switches to Assets, Wi-Fi SSIDs to Credentials, and networks (VLANs/subnets)
                to Networks. UniFi sites are matched to <?= htmlspecialchars(APP_NAME) ?> departments by name (case-insensitive).
            </p>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group mb-2">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="unifi_module_enabled"
                               name="config_module_enable_unifi" value="1" <?= $config_module_enable_unifi ? 'checked' : '' ?>>
                        <label class="form-check-label" for="unifi_module_enabled">Enable UniFi module</label>
                    </div>
                </div>
                <button type="submit" name="save_unifi_module_settings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save Module Settings
                </button>
            </form>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-plug me-2"></i>UniFi Controllers</h3>
            <button class="btn btn-primary btn-sm js-unifi-reset-modal" data-bs-toggle="modal" data-bs-target="#unifi_addIntegrationModal">
                <i class="fas fa-plus me-1"></i>Add Controller
            </button>
        </div>
        <div class="card-body p-0">
            <?php if (mysqli_num_rows($sql_unifi_integrations) == 0): ?>
                <div class="it-empty-state">
                    <div class="it-empty-icon"><i class="fas fa-wifi"></i></div>
                    <p class="it-empty-title">No UniFi controllers configured</p>
                    <p class="it-empty-subtitle">Add a UniFi OS controller to sync access points, switches, SSIDs and VLANs.</p>
                    <div class="it-empty-actions">
                        <button class="btn btn-primary btn-sm js-unifi-reset-modal" data-bs-toggle="modal" data-bs-target="#unifi_addIntegrationModal">
                            <i class="fas fa-plus me-1"></i>Add Controller
                        </button>
                    </div>
                </div>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Name</th>
                        <th>Type</th>
                        <th>Host / Endpoint</th>
                        <th>Status</th>
                        <th>Last Sync</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                mysqli_data_seek($sql_unifi_integrations, 0);
                while ($intg = mysqli_fetch_assoc($sql_unifi_integrations)):
                    $intg_id   = intval($intg['id']);
                    $intg_type = $intg['type'] ?? 'local';
                    $last_sync_row = mysqli_fetch_assoc(mysqli_query($mysqli,
                        "SELECT MAX(finished_at) as ls FROM unifi_sync_log WHERE integration_id=$intg_id LIMIT 1"
                    ));
                    $host_display = $intg_type === 'cloud'
                        ? 'api.ui.com (Cloud)'
                        : nullable_htmlentities($intg['host']) . ':' . intval($intg['port']);
                ?>
                <tr>
                    <td class="ps-3 fw-bold"><?= nullable_htmlentities($intg['name']) ?></td>
                    <td>
                        <?php if ($intg_type === 'cloud'): ?>
                            <span class="badge text-bg-info"><i class="fas fa-cloud me-1"></i>Cloud</span>
                        <?php else: ?>
                            <span class="badge text-bg-secondary"><i class="fas fa-server me-1"></i>Local</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted small"><?= $host_display ?></td>
                    <td><?= $intg['enabled'] ? '<span class="badge text-bg-success">Enabled</span>' : '<span class="badge text-bg-secondary">Disabled</span>' ?></td>
                    <td class="text-muted small"><?= $last_sync_row['ls'] ? nullable_htmlentities($last_sync_row['ls']) : 'Never' ?></td>
                    <td class="text-end pe-3" style="white-space:nowrap">
                        <button class="btn btn-xs btn-info js-unifi-test" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-plug me-1"></i>Test
                        </button>
                        <button class="btn btn-xs btn-success js-unifi-sync" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-sync me-1"></i>Sync Now
                        </button>
                        <button class="btn btn-xs btn-primary js-unifi-open-sites" data-intg-id="<?= $intg_id ?>" data-intg-name="<?= htmlspecialchars($intg['name'], ENT_QUOTES) ?>">
                            <i class="fas fa-sitemap me-1"></i>Sites
                        </button>
                        <?php if ($intg_type === 'cloud'): ?>
                        <button class="btn btn-xs btn-warning js-unifi-inspect-sites" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-bug me-1"></i>Inspect Hosts
                        </button>
                        <button class="btn btn-xs btn-warning js-unifi-inspect-devices" data-intg-id="<?= $intg_id ?>">
                            <i class="fas fa-hdd me-1"></i>Inspect Devices
                        </button>
                        <?php endif; ?>
                        <button class="btn btn-xs btn-secondary js-unifi-edit"
                                data-intg='<?= jsonForScript([
                                    "id"         => $intg_id,
                                    "name"       => $intg['name'],
                                    "type"       => $intg_type,
                                    "host"       => $intg['host'],
                                    "port"       => intval($intg['port']),
                                    "verify_ssl" => intval($intg['verify_ssl']),
                                    "enabled"    => intval($intg['enabled']),
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'>
                            <i class="fas fa-edit"></i>
                        </button>
                        <form action="post.php" method="post" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="integration_id" value="<?= $intg_id ?>">
                            <button type="submit" name="delete_unifi_integration" class="btn btn-xs btn-danger confirm-link">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                    </td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Sync Log</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_unifi_log = mysqli_query($mysqli,
                "SELECT l.*, i.name as integration_name, u.user_name AS triggered_name
                 FROM unifi_sync_log l
                 LEFT JOIN users u ON u.user_id = l.triggered_by AND l.triggered_by > 0
                 LEFT JOIN unifi_integrations i ON i.id = l.integration_id
                 ORDER BY l.id DESC LIMIT 20"
            );
            if (mysqli_num_rows($sql_unifi_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No sync history yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Controller</th>
                        <th>Started</th>
                        <th>Run</th>
                        <th>Status</th>
                        <th>Devices</th>
                        <th>Wi-Fi</th>
                        <th>Networks</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php while ($lr = mysqli_fetch_assoc($sql_unifi_log)):
                    $badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-warning'];
                ?>
                <tr>
                    <td class="ps-3"><?= nullable_htmlentities($lr['integration_name']) ?></td>
                    <td class="text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                    <td class="small"><?= intval($lr['triggered_by'] ?? 0) > 0 ? '<span class="badge text-bg-light border" title="Started by ' . nullable_htmlentities($lr['triggered_name'] ?? 'a user') . '">Manual</span>' : '<span class="badge text-bg-info">Auto</span>' ?></td>
                    <td><span class="badge <?= $badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= htmlspecialchars($lr['status']) ?></span></td>
                    <td class="text-muted small">+<?= intval($lr['devices_created']) ?> / ~<?= intval($lr['devices_updated']) ?> / -<?= intval($lr['devices_skipped']) ?></td>
                    <td class="text-muted small">+<?= intval($lr['wifi_created']) ?> / ~<?= intval($lr['wifi_updated']) ?> / -<?= intval($lr['wifi_skipped']) ?></td>
                    <td class="text-muted small">+<?= intval($lr['networks_created']) ?> / ~<?= intval($lr['networks_updated']) ?> / -<?= intval($lr['networks_skipped']) ?></td>
                    <td class="text-muted small" style="max-width:250px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= nullable_htmlentities($lr['errors']) ?></td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Site → Client Mappings (all controllers) ─────────────────────── -->
    <div class="card mt-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-sitemap me-2"></i>Site &rarr; Department Mappings</h3>
            <button type="button" class="btn btn-secondary btn-sm js-unifi-refresh-all-sites">
                <i class="fas fa-sync me-1"></i>Refresh All Sites
            </button>
        </div>
        <?php if (empty($unifi_site_maps_by_integration)): ?>
        <div class="card-body it-empty-state">
            <div class="it-empty-icon"><i class="fas fa-sitemap"></i></div>
            <p class="it-empty-title">No sites discovered yet</p>
            <p class="it-empty-subtitle mb-0">Click <strong>Sync Now</strong> on a controller above, or <strong>Refresh All Sites</strong>, to import site data.</p>
        </div>
        <?php else: ?>
        <form action="post.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <?php $_unifi_intg_idx = 0; foreach ($unifi_site_maps_by_integration as $intg_id => $intg_data):
                $type_badge = $intg_data['type'] === 'cloud'
                    ? '<span class="badge text-bg-info ms-1"><i class="fas fa-cloud me-1"></i>Cloud</span>'
                    : '<span class="badge text-bg-secondary ms-1"><i class="fas fa-server me-1"></i>Local</span>';
            ?>
            <div class="px-3 pt-3 pb-1">
                <div class="d-flex align-items-center mb-2">
                    <strong class="me-2"><?= nullable_htmlentities($intg_data['name']) ?></strong>
                    <?= $type_badge ?>
                    <button type="button" class="btn btn-xs btn-outline-secondary ms-auto js-unifi-refresh-sites"
                            data-intg-id="<?= $intg_id ?>">
                        <i class="fas fa-sync me-1"></i>Refresh
                    </button>
                </div>
                <div class="table-responsive">
                <table class="table table-sm table-borderless mb-2" style="background:transparent">
                    <thead class="text-muted small" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                        <tr>
                            <th style="width:30%">UniFi Site</th>
                            <th style="width:25%">Auto-Match</th>
                            <th>Department Mapping</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($intg_data['sites'] as $sm):
                        $map_id = intval($sm['id']);
                        if ($sm['client_id'] === null) {
                            $selected = 'auto';
                        } elseif (intval($sm['client_id']) === 0) {
                            $selected = 'skip';
                        } else {
                            $selected = strval(intval($sm['client_id']));
                        }
                    ?>
                    <tr>
                        <td class="small fw-bold align-middle"><?= nullable_htmlentities($sm['unifi_site_name']) ?></td>
                        <td class="small text-muted align-middle">
                            <?php if ($sm['auto_client_name']): ?>
                                <i class="fas fa-check-circle text-success me-1"></i><?= nullable_htmlentities($sm['auto_client_name']) ?>
                            <?php else: ?>
                                <span class="text-muted"><em>no match</em></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <select class="form-control form-control-sm" name="site_map[<?= $map_id ?>]">
                                <option value="auto" <?= $selected === 'auto' ? 'selected' : '' ?>>Auto (match by name)</option>
                                <option value="skip" <?= $selected === 'skip' ? 'selected' : '' ?>>Skip (don't sync)</option>
                                <?php foreach ($all_unifi_clients as $cl): ?>
                                <option value="<?= $cl['id'] ?>" <?= $selected === strval($cl['id']) ? 'selected' : '' ?>>
                                    <?= nullable_htmlentities($cl['name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <?php if (++$_unifi_intg_idx < count($unifi_site_maps_by_integration)): ?>
            <hr class="my-0">
            <?php endif; ?>
            <?php endforeach; unset($_unifi_intg_idx); ?>
            <div class="card-footer py-2">
                <button type="submit" name="save_all_unifi_site_mappings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save All Mappings
                </button>
            </div>
        </form>
        <?php endif; ?>
    </div>

    <!-- Add/Edit UniFi Controller Modal -->
    <div class="modal fade" id="unifi_addIntegrationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="unifi_integrationModalTitle">Add UniFi Connection</h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <form action="post.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <input type="hidden" name="integration_id" id="unifi_edit_integration_id" value="">
                    <div class="modal-body">

                        <input type="hidden" name="integration_type" id="unifi_integration_type" value="local">
                        <div class="form-group">
                            <label class="small mb-2">Connection Type</label>
                            <div class="d-flex" style="gap:10px">
                                <div id="unifi_card_local" data-unifi-type="local"
                                     class="js-unifi-select-type flex-fill text-center rounded py-3 px-2"
                                     style="cursor:pointer;border:2px solid #6c757d;background:rgba(108,117,125,.15);transition:border-color .15s,background .15s;">
                                    <i class="fas fa-server d-block mb-1" style="font-size:1.3rem"></i>
                                    <div class="fw-bold" style="font-size:.85rem">Local Controller</div>
                                    <div class="text-muted" style="font-size:11px">UDM / CloudKey / etc.</div>
                                </div>
                                <div id="unifi_card_cloud" data-unifi-type="cloud"
                                     class="js-unifi-select-type flex-fill text-center rounded py-3 px-2"
                                     style="cursor:pointer;border:2px solid transparent;background:transparent;transition:border-color .15s,background .15s;">
                                    <i class="fas fa-cloud d-block mb-1 text-info" style="font-size:1.3rem"></i>
                                    <div class="fw-bold" style="font-size:.85rem">Cloud Site Manager</div>
                                    <div class="text-muted" style="font-size:11px">api.ui.com</div>
                                </div>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="small">Name</label>
                            <input type="text" class="form-control form-control-sm" name="integration_name" id="unifi_integration_name" required
                                   placeholder="e.g. Main Office UniFi">
                        </div>

                        <div id="unifi_local_fields">
                            <div class="form-group">
                                <label class="small">Controller Host / IP</label>
                                <input type="text" class="form-control form-control-sm" name="integration_host" id="unifi_integration_host"
                                       placeholder="10.1.0.30">
                                <small class="text-muted">Hostname or IP of your UniFi OS device (UDM, CloudKey, etc.)</small>
                            </div>

                            <div class="form-group">
                                <label class="small">Port</label>
                                <input type="number" class="form-control form-control-sm" name="integration_port" id="unifi_integration_port"
                                       placeholder="443" min="1" max="65535" value="443">
                            </div>

                            <div class="form-check form-check form-switch mb-3">
                                <input type="checkbox" class="form-check-input" id="unifi_integration_verify_ssl"
                                       name="integration_verify_ssl" value="1">
                                <label class="form-check-label" for="unifi_integration_verify_ssl">Verify SSL certificate</label>
                            </div>
                        </div>

                        <div id="unifi_cloud_info" style="display:none">
                            <div class="alert alert-info py-2 mb-3">
                                <i class="fas fa-cloud me-1"></i>
                                <strong>UniFi Site Manager</strong> — connects to <code>api.ui.com</code> and syncs devices from
                                <em>all</em> sites in your account. Each UniFi site is matched to a <?= htmlspecialchars(APP_NAME) ?> department by name.<br>
                                <small class="text-muted mt-1 d-block">Devices sync from the cloud API for all sites. Wi-Fi SSIDs/passwords and networks sync via each host's <code>*.id.ui.direct</code> local proxy — works for controllers on the same network as this server or with remote access enabled.</small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="small">API Key</label>
                            <input type="password" class="form-control form-control-sm" name="integration_api_key" id="unifi_integration_api_key"
                                   autocomplete="new-password" placeholder="(leave blank to keep existing when editing)">
                            <small class="text-muted" id="unifi_api_key_help">Stored encrypted. Generate in UniFi OS &rarr; Settings &rarr; Control Plane &rarr; Integrations &rarr; API Key.</small>
                        </div>

                        <div class="form-check form-check form-switch">
                            <input type="checkbox" class="form-check-input" id="unifi_integration_enabled"
                                   name="integration_enabled" value="1" checked>
                            <label class="form-check-label" for="unifi_integration_enabled">Enabled</label>
                        </div>

                        <div id="unifi_test_result" class="mt-3"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="save_unifi_integration" class="btn btn-primary btn-sm">
                            <i class="fas fa-check me-1"></i>Save
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Cloud API Inspect Modal -->
    <div class="modal fade" id="unifi_inspectModal" tabindex="-1">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h5 class="modal-title"><i class="fas fa-bug me-2"></i><span id="unifi_inspectTitle">Raw API Response</span></h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small mb-2" id="unifi_inspectDesc"></p>
                    <pre id="unifi_inspectBody" class="p-3 rounded small" style="background:var(--if-bg);border:1px solid var(--if-border-strong);max-height:500px;overflow:auto;white-space:pre-wrap;word-break:break-all;">Loading...</pre>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Site Mapping Modal -->
    <div class="modal fade" id="unifi_siteMappingModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Site &rarr; Department Mapping <span id="unifi_siteMappingIntgName" class="text-muted"></span></h5>
                    <button type="button" class="close" data-bs-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">
                        By default, each UniFi site is matched to a <?= htmlspecialchars(APP_NAME) ?> department by name (case-insensitive).
                        Use this to override that match, or skip syncing a site entirely.
                    </p>
                    <div id="unifi_siteMappingBody">
                        <div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin me-1"></i>Loading sites...</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm js-unifi-save-site-mappings" id="unifi_saveSiteMappingBtn" disabled>
                        <i class="fas fa-check me-1"></i>Save Mapping
                    </button>
                </div>
            </div>
        </div>
    </div>

</div><!-- /#tab-unifi -->

<!-- ═══════════════════════════════════════════════════════════════════════════
     DIRECTORY SYNC (MICROSOFT / ODOO / GOOGLE + FIELD MAPPING) TAB
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'directorysync' ? 'show active' : '' ?>" id="tab-directorysync">

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fab fa-fw fa-microsoft me-2"></i>Microsoft 365 / Entra ID</h3>
            <?php if ($ms_last_test_at) { ?>
                <span class="badge <?= $ms_last_test_success ? 'text-bg-success' : 'text-bg-danger' ?>">
                    Last test: <?= $ms_last_test_success ? 'Success' : 'Failed' ?> (<?= nullable_htmlentities($ms_last_test_at) ?>)
                </span>
            <?php } ?>
        </div>
        <div class="card-body">
            <?php if ($ms_last_test_error) { ?>
                <div class="alert alert-danger"><?php if ($ms_last_test_error_code !== '') { ?><strong><?= nullable_htmlentities($ms_error_labels[$row_ms['last_test_error_code']] ?? 'Error') ?>.</strong> <?php } ?><?= $ms_last_test_error ?></div>
            <?php } ?>
            <p class="text-muted small">
                This is the one Microsoft 365 connection <?= htmlspecialchars(APP_NAME) ?> uses - both "Sync users from Entra ID"
                below and Intune device sync (<a href="?tab=devicesync">Device Sync tab</a>) authenticate against
                this same tenant/client/secret. Configure it here; the Device Sync tab only has its own on/off switch.
            </p>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <!-- Intune device sync's own toggle now lives on the Device Sync tab (see below) -
                     passed through unchanged here so saving this form never resets it. -->
                <input type="hidden" name="intune_sync_enabled" value="<?= $ms_intune_sync_enabled ? '1' : '0' ?>">

                <div class="form-group">
                    <label>Tenant ID</label>
                    <input type="text" class="form-control" name="tenant_id" value="<?= $ms_tenant_id ?>" placeholder="e.g. 72f988bf-86f1-41af-91ab-2d7cd011db47">
                </div>
                <div class="form-group">
                    <label>Application (Client) ID</label>
                    <input type="text" class="form-control" name="client_id" value="<?= $ms_client_id ?>">
                </div>
                <div class="form-group">
                    <label>Client Secret</label>
                    <input type="password" class="form-control" name="client_secret" placeholder="<?= $ms_has_secret ? 'Stored - leave blank to keep current' : 'Enter client secret' ?>" autocomplete="new-password">
                </div>
                <?php if ($ms_schema_ready) { ?>
                <div class="form-group">
                    <label>Client secret expires on <span class="badge text-bg-<?= $ms_secret_badges[$ms_secret_state['state']][0] ?> ms-1"><?= nullable_htmlentities($ms_secret_badges[$ms_secret_state['state']][1]) ?></span></label>
                    <input type="date" class="form-control" name="secret_expires_at" value="<?= nullable_htmlentities($ms_secret_expires) ?>">
                    <small class="text-muted">Optional but recommended: the administrators get an alert 30 days and 7 days before it expires, and when it has. Saving a new secret clears the old date. <button type="submit" name="check_entra_secret_expiry" value="1" class="btn btn-link btn-sm p-0 align-baseline">Look up expiry in Entra</button> (needs the optional <code>Application.Read.All</code> permission).</small>
                </div>
                <?php } ?>
                <div class="form-check form-switch mb-3">
                    <input type="checkbox" class="form-check-input" name="enabled" value="1" id="msEnabled" <?= $ms_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msEnabled">Enabled</label>
                </div>

                <hr>

                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="directory_sync_enabled" value="1" id="msDirectorySyncEnabled" <?= $ms_directory_sync_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msDirectorySyncEnabled">Sync users from Entra ID</label>
                </div>
                <small class="text-muted d-block mb-3">
                    Requires the <code>User.Read.All</code> Application permission on this same app registration - grant it in Entra ID → App registrations → (your app) → API permissions → Add a permission → Microsoft Graph → Application permissions, then Grant admin consent. This is a DIFFERENT permission from <code>DeviceManagementManagedDevices.Read.All</code> (needed for Intune device sync, on the Device Sync tab) - grant both separately if you want both. This app cannot grant either for you; they must be added in the Azure/Entra portal.
                </small>

                <button type="submit" name="save_microsoft_integration" class="btn btn-primary text-bold me-1"><i class="fas fa-check me-2"></i>Save</button>
                <button type="submit" name="test_microsoft_integration" class="btn btn-secondary me-1"><i class="fas fa-plug me-2"></i>Test Connection</button>
                <?php if ($ms_enabled && $ms_directory_sync_enabled && $ms_has_secret): ?>
                <button type="submit" name="sync_microsoft_directory" class="btn btn-success"><i class="fas fa-sync me-2"></i>Sync Now</button>
                <button type="submit" name="preview_microsoft_directory" value="1" class="btn btn-outline-secondary"><i class="fas fa-eye me-2"></i>Preview</button>
                <?php endif; ?>
                <a class="btn btn-link" href="/admin/entra_status.php"><i class="fas fa-chart-line me-1"></i>Sync status</a>
            </form>

            <hr>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="config_entra_allow_writes" value="1" id="msAllowWrites" <?= $ms_allow_writes ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msAllowWrites">Allow <?= htmlspecialchars(defined('APP_NAME') ? APP_NAME : 'RivetIT') ?> to change Entra accounts</label>
                </div>
                <small class="text-muted d-block mb-2">
                    <strong>Off by default; everything above only reads.</strong> When on, employee lifecycle workflow tasks can create an Entra account,
                    disable a sign-in and revoke sessions, and add a user to groups. It needs two MORE Application permissions on the app registration, with
                    admin consent: <code>User.ReadWrite.All</code> and <code>Group.ReadWrite.All</code>. These let the app registration change (or disable) any
                    user and group in your tenant, so protect its client secret accordingly. <?= htmlspecialchars(defined('APP_NAME') ? APP_NAME : 'RivetIT') ?> never deletes accounts. Every change is audited. See docs/ENTRA_INTUNE_SETUP.md.
                </small>
                <button type="submit" name="save_entra_write_setting" class="btn btn-outline-primary btn-sm"><i class="fas fa-check me-1"></i>Save</button>
            </form>
        </div>
    </div>

    <?php if ($ms_schema_ready) { ?>
    <div class="card mb-3" id="entra-schedule">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-clock me-2"></i>Entra scheduled and incremental sync</h3>
            <a class="btn btn-sm btn-outline-secondary" href="/admin/entra_status.php">Sync status</a>
        </div>
        <div class="card-body">
            <p class="text-muted small">
                Everything below is <strong>off by default</strong> and only reads from Microsoft. Nothing runs from cron until you switch it on and save. The Intune device sync keeps its own
                schedule (the Device Sync tab). Live behaviour is unverified: use <strong>Preview</strong> on the sync status page first.
            </p>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="directory_cron_enabled" value="1" id="msCronEnabled" <?= $ms_cron_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msCronEnabled">Run the directory sync automatically (needs "Sync users from Entra ID" above)</label>
                </div>
                <div class="row g-2 mb-3 ms-0 align-items-center">
                    <div class="col-auto"><label class="col-form-label" for="msCronInterval">How often</label></div>
                    <div class="col-auto">
                        <select class="form-select form-select-sm" name="directory_cron_interval_min" id="msCronInterval">
                            <?php foreach ([60 => 'every hour', 180 => 'every 3 hours', 360 => 'every 6 hours', 720 => 'every 12 hours', 1440 => 'once a day'] as $mins => $lab) { ?>
                                <option value="<?= $mins ?>" <?= $ms_cron_interval === $mins ? 'selected' : '' ?>><?= $lab ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="directory_delta_enabled" value="1" id="msDeltaEnabled" <?= $ms_delta_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msDeltaEnabled">Incremental sync (Graph delta query)</label>
                </div>
                <small class="text-muted d-block mb-3">
                    The first run reads every user and saves a delta token<?= $ms_delta_at !== '' ? ' (saved ' . $ms_delta_at . ')' : '' ?>; later runs read only what changed, and a user deleted in Entra is archived the way a disabled one is.
                    If Microsoft says the token is no longer valid, the run starts over with a full read by itself. Off: every run reads every user.
                </small>
                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="groups_sync_enabled" value="1" id="msGroupsEnabled" <?= $ms_groups_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msGroupsEnabled">Sync Entra groups and their members</label>
                </div>
                <small class="text-muted d-block mb-2">Needs the <code>Group.Read.All</code> Application permission with admin consent.</small>
                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="licenses_sync_enabled" value="1" id="msLicensesEnabled" <?= $ms_licenses_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msLicensesEnabled">Sync license SKUs and who holds them</label>
                </div>
                <small class="text-muted d-block mb-2">Needs <code>Organization.Read.All</code> (counts) and the <code>User.Read.All</code> already granted for the directory sync (assignments).</small>
                <div class="row g-2 mb-3 ms-0 align-items-center">
                    <div class="col-auto"><label class="col-form-label" for="msExtrasInterval">Groups, licenses and Intune details run</label></div>
                    <div class="col-auto">
                        <select class="form-select form-select-sm" name="extras_interval_min" id="msExtrasInterval">
                            <?php foreach ([360 => 'every 6 hours', 720 => 'every 12 hours', 1440 => 'once a day', 10080 => 'once a week'] as $mins => $lab) { ?>
                                <option value="<?= $mins ?>" <?= $ms_extras_interval === $mins ? 'selected' : '' ?>><?= $lab ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <button type="submit" name="save_entra_sync_settings" value="1" class="btn btn-primary btn-sm"><i class="fas fa-check me-1"></i>Save schedule</button>
                <?php if ($ms_enabled && $ms_has_secret) { ?>
                    <?php if ($ms_groups_enabled) { ?>
                        <button type="submit" name="run_entra_extra" value="groups" class="btn btn-success btn-sm"><i class="fas fa-sync me-1"></i>Sync groups</button>
                        <button type="submit" name="run_entra_extra" value="groups:dry" class="btn btn-outline-secondary btn-sm"><i class="fas fa-eye me-1"></i>Preview groups</button>
                    <?php } ?>
                    <?php if ($ms_licenses_enabled) { ?>
                        <button type="submit" name="run_entra_extra" value="licenses" class="btn btn-success btn-sm"><i class="fas fa-sync me-1"></i>Sync licenses</button>
                        <button type="submit" name="run_entra_extra" value="licenses:dry" class="btn btn-outline-secondary btn-sm"><i class="fas fa-eye me-1"></i>Preview licenses</button>
                    <?php } ?>
                <?php } ?>
            </form>
        </div>
    </div>
    <?php } ?>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fab fa-fw fa-google me-2"></i>Google Workspace</h3>
            <?php if ($google_last_test_at) { ?>
                <span class="badge <?= $google_last_test_success ? 'text-bg-success' : 'text-bg-danger' ?>">
                    Last test: <?= $google_last_test_success ? 'Success' : 'Failed' ?> (<?= nullable_htmlentities($google_last_test_at) ?>)
                </span>
            <?php } ?>
        </div>
        <div class="card-body">
            <?php if ($google_last_test_error) { ?>
                <div class="alert alert-danger"><?= $google_last_test_error ?></div>
            <?php } ?>
            <p class="text-muted small">
                Authenticates as a Google Cloud service account with domain-wide delegation - paste the full
                contents of that service account's downloaded JSON key file below. Requires a GCP project with
                the Admin SDK API enabled, a service account, and domain-wide delegation authorized in the
                Workspace Admin console for the <code>admin.directory.user.readonly</code> and
                <code>admin.directory.orgunit.readonly</code> scopes - see
                <code>src/Integrations/Google/GoogleDirectoryClient.php</code> for the exact steps. This app
                cannot grant any of that for you; it must be configured in the Google Cloud/Workspace consoles.
            </p>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

                <div class="form-group">
                    <label>Service Account JSON</label>
                    <textarea class="form-control font-monospace" name="service_account_json" rows="4" autocomplete="off"
                              placeholder="<?= $google_has_key ? 'Stored - leave blank to keep current' : 'Paste the full contents of the downloaded service account key file' ?>"></textarea>
                    <small class="text-muted">Stored encrypted, the same as a Client Secret field above - never re-displayed. <?= $google_has_key ? 'A key is currently saved; leave this blank to keep it.' : '' ?></small>
                </div>
                <div class="form-group">
                    <label>Delegated Admin Email</label>
                    <input type="email" class="form-control" name="delegated_admin_email" value="<?= $google_delegated_admin_email ?>" placeholder="admin@yourcompany.com">
                    <small class="text-muted">A real, non-suspended Workspace super admin - Google requires this identity for domain-wide delegation to work at all.</small>
                </div>
                <div class="form-group">
                    <label>Workspace Domain <small class="text-muted">(optional)</small></label>
                    <input type="text" class="form-control" name="workspace_domain" value="<?= $google_workspace_domain ?>" placeholder="yourcompany.com">
                    <small class="text-muted">Leave blank to sync every domain in this Workspace customer.</small>
                </div>
                <div class="form-check form-switch mb-3">
                    <input type="checkbox" class="form-check-input" name="enabled" value="1" id="googleEnabled" <?= $google_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="googleEnabled">Enabled</label>
                </div>

                <button type="submit" name="save_google_integration" class="btn btn-primary text-bold me-1"><i class="fas fa-check me-2"></i>Save</button>
                <button type="submit" name="test_google_integration" class="btn btn-secondary me-1"><i class="fas fa-plug me-2"></i>Test Connection</button>
                <?php if ($google_enabled && $google_has_key): ?>
                <button type="submit" name="sync_google_directory" class="btn btn-success"><i class="fas fa-sync me-2"></i>Sync Now</button>
                <?php endif; ?>
            </form>
        </div>
    </div>


    <?php $fm_providers = ['microsoft', 'google']; require __DIR__ . '/includes/directory_field_mapping.php'; ?>

    <div class="card mb-3">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Microsoft Directory Syncs</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_ms_dir_log = mysqli_query($mysqli,
                "SELECT * FROM microsoft_directory_sync_log WHERE microsoft_integration_id = $ms_id ORDER BY id DESC LIMIT 5"
            );
            if (!$sql_ms_dir_log || mysqli_num_rows($sql_ms_dir_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No syncs yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Started</th>
                        <th>Status</th>
                        <th>Mode</th>
                        <th>Departments</th>
                        <th>Employees</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $ms_dir_log_badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-secondary'];
                while ($lr = mysqli_fetch_assoc($sql_ms_dir_log)):
                ?>
                    <tr>
                        <td class="ps-3 text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                        <td><span class="badge <?= $ms_dir_log_badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= nullable_htmlentities($lr['status']) ?></span><?php if (!empty($lr['dry_run'])) { ?> <span class="badge text-bg-info">preview</span><?php } ?></td>
                        <td class="text-muted small"><?= nullable_htmlentities((string) ($lr['sync_mode'] ?? '')) ?><?= isset($lr['users_seen']) && (int) $lr['users_seen'] > 0 ? ', ' . (int) $lr['users_seen'] . ' users' : '' ?><?= !empty($lr['users_removed']) ? ', ' . (int) $lr['users_removed'] . ' removed' : '' ?></td>
                        <td class="text-muted small"><?= intval($lr['departments_created']) ?> created / <?= intval($lr['departments_updated']) ?> updated / <?= intval($lr['departments_matched']) ?> matched / <?= intval($lr['departments_skipped']) ?> skipped</td>
                        <td class="text-muted small"><?= intval($lr['employees_created']) ?> created / <?= intval($lr['employees_updated']) ?> updated / <?= intval($lr['employees_matched']) ?> matched / <?= intval($lr['employees_skipped']) ?> skipped</td>
                        <td class="text-muted small" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= !empty($lr['error_code']) ? '<strong>' . nullable_htmlentities($ms_error_labels[$lr['error_code']] ?? 'Error') . '.</strong> ' : '' ?><?= nullable_htmlentities($lr['errors']) ?></td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Google Syncs</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_google_log = mysqli_query($mysqli,
                "SELECT * FROM google_sync_log WHERE google_integration_id = $google_id ORDER BY id DESC LIMIT 5"
            );
            if (!$sql_google_log || mysqli_num_rows($sql_google_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No syncs yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Started</th>
                        <th>Status</th>
                        <th>Departments</th>
                        <th>Employees</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $google_log_badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-secondary'];
                while ($lr = mysqli_fetch_assoc($sql_google_log)):
                ?>
                    <tr>
                        <td class="ps-3 text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                        <td><span class="badge <?= $google_log_badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= nullable_htmlentities($lr['status']) ?></span></td>
                        <td class="text-muted small"><?= intval($lr['departments_created']) ?> created / <?= intval($lr['departments_updated']) ?> updated / <?= intval($lr['departments_matched']) ?> matched / <?= intval($lr['departments_skipped']) ?> skipped</td>
                        <td class="text-muted small"><?= intval($lr['employees_created']) ?> created / <?= intval($lr['employees_updated']) ?> updated / <?= intval($lr['employees_matched']) ?> matched / <?= intval($lr['employees_skipped']) ?> skipped</td>
                        <td class="text-muted small" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= nullable_htmlentities($lr['errors']) ?></td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div><!-- /#tab-directorysync -->

<!-- ═══════════════════════════════════════════════════════════════════════════
     ODOO TAB: connection, employee and department sync, employee links, Department Portal sign-in
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'odoo' ? 'show active' : '' ?>" id="tab-odoo">

    <?php
    $odoo_sum = ['employees' => 0, 'departments' => 0, 'unlinked' => 0, 'logins' => 0, 'log' => null];
    if ($odoo_id) {
        $odoo_sum['employees'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM contact_odoo_links WHERE odoo_integration_id = $odoo_id"))[0] ?? 0);
        $odoo_sum['departments'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM client_odoo_links WHERE odoo_integration_id = $odoo_id"))[0] ?? 0);
        $odoo_sum['unlinked'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM contacts WHERE contact_archived_at IS NULL
            AND contact_id NOT IN (SELECT contact_id FROM contact_odoo_links WHERE odoo_integration_id = $odoo_id)"))[0] ?? 0);
        $odoo_sum['logins'] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM users WHERE user_type = 2 AND user_auth_method = 'odoo'"))[0] ?? 0);
        $odoo_sum['log'] = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT status, started_at FROM odoo_sync_log WHERE odoo_integration_id = $odoo_id ORDER BY id DESC LIMIT 1"));
    }
    ?>
    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body py-3">
            <div class="text-muted small text-uppercase">Employees linked</div>
            <div class="fs-3 fw-bold"><?= $odoo_sum['employees'] ?></div>
            <div class="small text-muted"><?= $odoo_sum['unlinked'] ?> contact(s) without an Odoo link</div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body py-3">
            <div class="text-muted small text-uppercase">Departments linked</div>
            <div class="fs-3 fw-bold"><?= $odoo_sum['departments'] ?></div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body py-3">
            <div class="text-muted small text-uppercase">Odoo sign-in logins</div>
            <div class="fs-3 fw-bold"><?= $odoo_sum['logins'] ?></div>
            <div class="small text-muted">Department Logins set to Odoo employee</div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body py-3">
            <div class="text-muted small text-uppercase">Last sync</div>
            <?php if ($odoo_sum['log']) { ?>
                <div class="fs-6 fw-bold"><span class="badge <?= ['success' => 'text-bg-success', 'failed' => 'text-bg-danger'][$odoo_sum['log']['status']] ?? 'text-bg-secondary' ?>"><?= nullable_htmlentities($odoo_sum['log']['status']) ?></span></div>
                <div class="small text-muted"><?= nullable_htmlentities($odoo_sum['log']['started_at']) ?></div>
            <?php } else { ?>
                <div class="fs-6 text-muted">Never</div>
            <?php } ?>
        </div></div></div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-cogs me-2"></i>Odoo</h3>
            <?php if ($odoo_id) { ?>
                <span class="badge text-bg-secondary me-2" title="API protocol the directory sync uses">
                    <?= $odoo_protocol_json2 ? 'JSON-2' : ($odoo_protocol_pinned ? 'JSON-RPC (pinned)' : 'JSON-RPC') ?>
                </span>
            <?php } ?>
            <?php if ($odoo_last_test_at) { ?>
                <span class="badge <?= $odoo_last_test_success ? 'text-bg-success' : 'text-bg-danger' ?>">
                    Last test: <?= $odoo_last_test_success ? 'Success' : 'Failed' ?> (<?= nullable_htmlentities($odoo_last_test_at) ?>)
                </span>
            <?php } ?>
        </div>
        <div class="card-body">
            <?php if ($odoo_last_test_error) { ?>
                <?php // A successful test can still carry a note - "JSON-2 failed: ...; using JSON-RPC". ?>
                <div class="alert <?= $odoo_last_test_success ? 'alert-warning' : 'alert-danger' ?>"><?= $odoo_last_test_error ?></div>
            <?php } ?>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

                <div class="form-group">
                    <label>Base URL</label>
                    <input type="text" class="form-control" name="base_url" value="<?= $odoo_base_url ?>" placeholder="e.g. https://yourcompany.odoo.com">
                </div>
                <div class="form-group">
                    <label>Database Name</label>
                    <input type="text" class="form-control" name="database_name" value="<?= $odoo_database ?>">
                </div>
                <div class="form-group">
                    <label>Username</label>
                    <input type="text" class="form-control" name="username" value="<?= $odoo_username ?>" placeholder="e.g. admin@yourcompany.com">
                </div>
                <div class="form-group">
                    <label>API Key</label>
                    <input type="password" class="form-control" name="api_key" placeholder="<?= $odoo_has_key ? 'Stored - leave blank to keep current' : 'Enter API key' ?>" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label for="odooApiProtocol">API Protocol</label>
                    <select class="form-control" name="api_protocol" id="odooApiProtocol" <?= $odoo_protocol_column ? '' : 'disabled' ?>>
                        <option value="auto" <?= $odoo_protocol_pinned ? '' : 'selected' ?>>Automatic (JSON-2 when available)</option>
                        <option value="jsonrpc_pinned" <?= $odoo_protocol_pinned ? 'selected' : '' ?>>JSON-RPC (legacy, pinned)</option>
                    </select>
                    <small class="text-muted">
                        <?php if (!$odoo_protocol_column) { ?>
                            Available once the database is updated (Maintenance &rsaquo; Update &rsaquo; Update Database). Until then the sync uses JSON-RPC.
                        <?php } else { ?>
                            Automatic keeps using JSON-RPC until <strong>Test Connection</strong> succeeds over JSON-2 (Odoo 19 or later, <code>https://</code> base URL) - including a check that the directory sync's own reads work there - then syncs over JSON-2.
                            If the JSON-2 test fails, JSON-RPC stays in use and the reason is shown; pin JSON-RPC to stop trying JSON-2.
                            Currently: <strong><?= $odoo_protocol_json2 ? 'JSON-2' : 'JSON-RPC' ?></strong>.
                        <?php } ?>
                    </small>
                </div>
                <div class="form-check form-switch mb-3">
                    <input type="checkbox" class="form-check-input" name="enabled" value="1" id="odooEnabled" <?= $odoo_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="odooEnabled">Enabled</label>
                </div>

                <button type="submit" name="save_odoo_integration" class="btn btn-primary text-bold me-1"><i class="fas fa-check me-2"></i>Save</button>
                <button type="submit" name="test_odoo_integration" class="btn btn-secondary me-1"><i class="fas fa-plug me-2"></i>Test Connection</button>
                <?php if ($odoo_enabled && $odoo_has_key): ?>
                <button type="submit" name="sync_odoo_directory" class="btn btn-success"><i class="fas fa-sync me-2"></i>Sync Now</button>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-sign-in-alt me-2"></i>Odoo Department Portal sign-in</h3>
        </div>
        <div class="card-body">
            <p class="text-muted"><strong>Off by default.</strong> Needs the <code>rivetit_sso</code> addon installed in Odoo 19 or 20 (ready-made zips are in <code>odoo_addons/</code>; see <code>docs/ODOO_PORTAL_SSO.md</code>). Without it, employees can still sign in through the Identity provider page and a plain link to <code>/client/login_oidc.php</code>. This handoff uses a dedicated server-side secret; the directory-sync API key is never used for sign-in. Link each person through Odoo Directory Sync, then select Odoo as their Department Login method.</p>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group">
                    <label for="odooSsoClientId">Integration ID</label>
                    <input id="odooSsoClientId" class="form-control" name="sso_client_id" value="<?= $odoo_sso_client_id ?>" maxlength="200" placeholder="rivetit-department-portal">
                </div>
                <div class="form-group">
                    <label for="odooSsoCompanyId">Odoo company ID</label>
                    <input id="odooSsoCompanyId" class="form-control" type="number" min="1" name="sso_company_id" value="<?= $odoo_sso_company_id ?: '' ?>" placeholder="1">
                    <small class="text-muted">Only active employees in this Odoo company can sign in.</small>
                </div>
                <div class="form-group">
                    <label for="odooSsoSecret">Dedicated integration secret</label>
                    <input id="odooSsoSecret" class="form-control" type="password" name="sso_secret" minlength="32" maxlength="256" placeholder="<?= $odoo_sso_has_secret ? 'Stored — leave blank to keep current' : 'Enter a 32+ character random secret' ?>" autocomplete="new-password">
                    <small class="text-muted">In Odoo (Settings > <?= htmlspecialchars(defined('APP_NAME') ? APP_NAME : 'RivetIT') ?> SSO) use <strong>Generate a secret</strong> and paste it here, or paste the same value into Odoo's secret field. Enter a new value here to rotate it.</small>
                </div>
                <p class="small text-muted mb-2"><?= htmlspecialchars(defined('APP_NAME') ? APP_NAME : 'RivetIT') ?> address to enter in Odoo: <code>https://<?= nullable_htmlentities($config_base_url) ?></code> (callback <code>https://<?= nullable_htmlentities($config_base_url) ?>/client/login_odoo.php</code>)</p>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" name="sso_enabled" value="1" id="odooSsoEnabled" <?= $odoo_sso_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="odooSsoEnabled">Enable Odoo sign-in</label>
                </div>
                <button type="submit" name="save_odoo_sso" class="btn btn-primary">Save Odoo sign-in</button>
                <?php if ($odoo_sso_has_secret && $odoo_sso_client_id) { ?>
                    <button type="submit" name="test_odoo_sso" class="btn btn-secondary">Test connection</button>
                <?php } ?>
            </form>
        </div>
    </div>

    <?php $fm_providers = ['odoo']; require __DIR__ . '/includes/directory_field_mapping.php'; ?>

    <div class="mb-3">
        <?php require __DIR__ . '/includes/odoo_employee_links.php'; ?>
    </div>

    <div class="card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Odoo Syncs</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_odoo_log = mysqli_query($mysqli,
                "SELECT * FROM odoo_sync_log WHERE odoo_integration_id = $odoo_id ORDER BY id DESC LIMIT 5"
            );
            if (!$sql_odoo_log || mysqli_num_rows($sql_odoo_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No syncs yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Started</th>
                        <th>Status</th>
                        <th>Departments</th>
                        <th>Employees</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $odoo_log_badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-secondary'];
                while ($lr = mysqli_fetch_assoc($sql_odoo_log)):
                ?>
                    <tr>
                        <td class="ps-3 text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                        <td><span class="badge <?= $odoo_log_badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= nullable_htmlentities($lr['status']) ?></span></td>
                        <td class="text-muted small"><?= intval($lr['departments_created']) ?> created / <?= intval($lr['departments_updated']) ?> updated / <?= intval($lr['departments_matched']) ?> matched / <?= intval($lr['departments_skipped']) ?> skipped</td>
                        <td class="text-muted small"><?= intval($lr['employees_created']) ?> created / <?= intval($lr['employees_updated']) ?> updated / <?= intval($lr['employees_matched']) ?> matched / <?= intval($lr['employees_skipped']) ?> skipped</td>
                        <td class="text-muted small" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= nullable_htmlentities($lr['errors']) ?></td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div><!-- /#tab-odoo -->


<!-- ═══════════════════════════════════════════════════════════════════════════
     DEVICE SYNC (INTUNE) TAB
     ═══════════════════════════════════════════════════════════════════════════ -->
<div class="tab-pane <?= $active_tab === 'devicesync' ? 'show active' : '' ?>" id="tab-devicesync">

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fas fa-fw fa-laptop me-2"></i>Intune Devices Module</h3>
            <?php if ($config_module_enable_intune): ?>
                <span class="badge text-bg-success"><i class="fas fa-check-circle me-1"></i>Module Enabled</span>
            <?php else: ?>
                <span class="badge text-bg-secondary"><i class="fas fa-times-circle me-1"></i>Module Disabled</span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-group mb-2">
                    <div class="form-check form-check form-switch">
                        <input type="checkbox" class="form-check-input" id="intune_module_enabled"
                               name="config_module_enable_intune" value="1" <?= $config_module_enable_intune ? 'checked' : '' ?>>
                        <label class="form-check-label" for="intune_module_enabled">Enable Intune Devices module (shows the "Intune Devices" menu item for technicians)</label>
                    </div>
                </div>
                <small class="text-muted d-block mb-3">
                    Independent of the Microsoft 365 connection below - browsing this menu doesn't require sync to already be configured, and turning sync on doesn't require showing the menu.
                </small>
                <button type="submit" name="save_intune_module_settings" class="btn btn-primary btn-sm">
                    <i class="fas fa-check me-1"></i>Save Module Settings
                </button>
            </form>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <h3 class="card-title me-auto"><i class="fab fa-fw fa-microsoft me-2"></i>Intune Sync</h3>
            <?php if (!$ms_has_secret): ?>
                <span class="badge text-bg-secondary">No Connection</span>
            <?php else: ?>
                <span class="badge <?= $ms_enabled ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $ms_enabled ? 'Connection Configured' : 'Connection Disabled' ?></span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-3">
                Uses the Microsoft 365 connection configured under <a href="?tab=directorysync">Directory Sync</a>
                - tenant ID, client ID and secret live there as the one source of truth. This just turns Intune
                device sync on or off against that connection.
            </p>
            <?php
            $ms_last_intune = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT status, errors, error_code, started_at FROM intune_sync_log WHERE microsoft_integration_id = $ms_id ORDER BY id DESC LIMIT 1"));
            if ($ms_last_intune && $ms_last_intune['status'] === 'failed') { ?>
                <div class="alert alert-danger small">
                    <strong>Last sync failed<?= !empty($ms_last_intune['error_code']) ? ': ' . nullable_htmlentities($ms_error_labels[$ms_last_intune['error_code']] ?? 'Error') : '' ?>.</strong>
                    <?= nullable_htmlentities($ms_last_intune['errors']) ?>
                </div>
            <?php } ?>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <!-- These belong to the Microsoft 365 connection configured on the Directory Sync tab -
                     passed through unchanged so saving this slim form never touches them. -->
                <input type="hidden" name="tenant_id" value="<?= $ms_tenant_id ?>">
                <input type="hidden" name="client_id" value="<?= $ms_client_id ?>">
                <input type="hidden" name="enabled" value="<?= $ms_enabled ? '1' : '0' ?>">
                <input type="hidden" name="directory_sync_enabled" value="<?= $ms_directory_sync_enabled ? '1' : '0' ?>">

                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="intune_sync_enabled" value="1" id="msIntuneSyncEnabled" <?= $ms_intune_sync_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msIntuneSyncEnabled">Sync devices from Intune</label>
                </div>
                <small class="text-muted d-block mb-3">
                    Requires the <code>DeviceManagementManagedDevices.Read.All</code> Application permission on the app registration configured under Directory Sync - grant it in Entra ID → App registrations → (your app) → API permissions → Add a permission → Microsoft Graph → Application permissions, then Grant admin consent.
                </small>

                <button type="submit" name="save_microsoft_integration" class="btn btn-primary btn-sm"><i class="fas fa-check me-1"></i>Save</button>
                <?php if ($ms_enabled && $ms_intune_sync_enabled && $ms_has_secret): ?>
                <button type="submit" name="sync_intune_devices" class="btn btn-success btn-sm"><i class="fas fa-sync me-1"></i>Sync Now</button>
                <button type="submit" name="preview_intune_devices" value="1" class="btn btn-outline-secondary btn-sm"><i class="fas fa-eye me-1"></i>Preview</button>
                <small class="text-muted ms-2">Runs now with a 2 minute limit; Preview changes nothing. The result is shown above and in Recent Intune Syncs.</small>
                <?php endif; ?>
                <a class="btn btn-link btn-sm" href="/admin/entra_status.php"><i class="fas fa-chart-line me-1"></i>Sync status</a>
            </form>
            <?php if ($ms_schema_ready) { ?>
            <hr>
            <form action="post.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="form-check form-switch mb-1">
                    <input type="checkbox" class="form-check-input" name="intune_details_enabled" value="1" id="msIntuneDetails" <?= $ms_details_enabled ? 'checked' : '' ?>>
                    <label class="form-check-label" for="msIntuneDetails">Also read compliance policy states and detected apps per device</label>
                </div>
                <small class="text-muted d-block mb-2">
                    Off by default. One extra pair of Graph calls per device, so each run reads up to <?= (int) \ITFlow\Integrations\Microsoft\EntraExtrasSync::MAX_DEVICE_DETAIL_READS ?> devices (never-read first, then the oldest) on the schedule set on the
                    Directory Sync tab. Uses the same <code>DeviceManagementManagedDevices.Read.All</code> permission. Shown on the device and on the sync status page.
                </small>
                <button type="submit" name="save_intune_details_setting" value="1" class="btn btn-primary btn-sm"><i class="fas fa-check me-1"></i>Save</button>
                <?php if ($ms_enabled && $ms_intune_sync_enabled && $ms_has_secret && $ms_details_enabled) { ?>
                    <button type="submit" name="run_entra_extra" value="intune_details" class="btn btn-success btn-sm"><i class="fas fa-sync me-1"></i>Read details now</button>
                    <button type="submit" name="run_entra_extra" value="intune_details:dry" class="btn btn-outline-secondary btn-sm"><i class="fas fa-eye me-1"></i>Preview</button>
                <?php } ?>
            </form>
            <?php } ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header py-2">
            <h3 class="card-title"><i class="fas fa-fw fa-history me-2"></i>Recent Intune Syncs</h3>
        </div>
        <div class="card-body p-0">
            <?php
            $sql_intune_log = mysqli_query($mysqli,
                "SELECT * FROM intune_sync_log WHERE microsoft_integration_id = $ms_id ORDER BY id DESC LIMIT 5"
            );
            if (!$sql_intune_log || mysqli_num_rows($sql_intune_log) == 0): ?>
                <p class="text-muted text-center py-3 mb-0">No syncs yet.</p>
            <?php else: ?>
            <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-muted small border-bottom" style="font-size:11px;text-transform:uppercase;letter-spacing:.4px;">
                    <tr>
                        <th class="ps-3">Started</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th>Updated</th>
                        <th>Matched</th>
                        <th>Skipped</th>
                        <th>Errors</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $intune_log_badge = ['success' => 'text-bg-success', 'failed' => 'text-bg-danger', 'running' => 'text-bg-secondary'];
                while ($lr = mysqli_fetch_assoc($sql_intune_log)):
                ?>
                    <tr>
                        <td class="ps-3 text-muted small"><?= nullable_htmlentities($lr['started_at']) ?></td>
                        <td><span class="badge <?= $intune_log_badge[$lr['status']] ?? 'text-bg-secondary' ?>"><?= nullable_htmlentities($lr['status']) ?></span><?php if (!empty($lr['dry_run'])) { ?> <span class="badge text-bg-info">preview</span><?php } ?></td>
                        <td><?= intval($lr['devices_created']) ?></td>
                        <td><?= intval($lr['devices_updated']) ?></td>
                        <td><?= intval($lr['devices_matched']) ?></td>
                        <td><?= intval($lr['devices_skipped']) ?></td>
                        <td class="text-muted small" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= nullable_htmlentities($lr['errors']) ?></td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php require __DIR__ . '/includes/mdm_settings_panel.php'; ?>

</div><!-- /#tab-devicesync -->

</div><!-- /.tab-content -->

<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
const CSRF = '<?= $_SESSION['csrf_token'] ?>';

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

$('#integrationsTabs a').on('shown.bs.tab', function (e) {
    const tab = e.target.getAttribute('data-tabkey');
    const url = new URL(window.location);
    url.searchParams.set('tab', tab);
    history.replaceState(null, '', url);
});

/* ═══════════════════════════════════════════════════════════════════════════
   RMM
   ═══════════════════════════════════════════════════════════════════════════ */

const RMM_TYPE_HINTS = {
    tactical_rmm: {
        placeholder_name:    'e.g. Primary Tactical RMM',
        placeholder_api_url: 'https://api.yourdomain.com',
        help_api_url:        'API server base URL. Older installs: <code>https://api.yourdomain.com</code>. Newer (v0.18+): <code>https://api.yourdomain.com/api/v3</code>',
        label_web_url:       'Dashboard URL',
        placeholder_web_url: 'https://rmm.yourdomain.com',
        help_web_url:        'Browser dashboard URL (used for Connect button).',
        help_api_key:        'Generate in Tactical RMM → Settings → Global Settings → API Keys.',
    },
    level: {
        placeholder_name:    'e.g. Level.io RMM',
        placeholder_api_url: 'https://api.level.io',
        help_api_url:        'Level.io API server. Enter <code>https://api.level.io</code> — the <code>/v2</code> prefix is added automatically.',
        label_web_url:       'Organization ID (optional)',
        placeholder_web_url: 'your-org-id',
        help_web_url:        'Your Level.io organization slug (leave blank if unsure).',
        help_api_key:        'Generate in Level.io → Settings → API Keys.',
    },
    action1: {
        placeholder_name:    'e.g. Action1 RMM',
        placeholder_api_url: 'https://app.action1.com/api/3.0',
        help_api_url:        'Action1 API base URL. e.g. <code>https://app.action1.com/api/3.0</code>',
        label_web_url:       'Dashboard URL',
        placeholder_web_url: 'https://app.action1.com',
        help_web_url:        'Browser dashboard URL (used for Connect button).',
        label_api_key:       'Client ID',
        help_api_key:        'Generate in Action1 → Automation → API → Add API Credential.',
    },
};

function rmmUpdateModalLabels(type) {
    const h = RMM_TYPE_HINTS[type] || RMM_TYPE_HINTS.tactical_rmm;
    document.getElementById('rmm_integration_name').placeholder    = h.placeholder_name;
    document.getElementById('rmm_integration_api_url').placeholder = h.placeholder_api_url;
    document.getElementById('rmm_help_api_url').innerHTML          = h.help_api_url;
    document.getElementById('rmm_label_web_url').textContent       = h.label_web_url || 'Dashboard / Web URL';
    document.getElementById('rmm_integration_web_url').placeholder = h.placeholder_web_url;
    document.getElementById('rmm_help_web_url').innerHTML          = h.help_web_url;
    document.getElementById('rmm_label_api_key').textContent       = h.label_api_key || 'API Key';
    document.getElementById('rmm_help_api_key').innerHTML          = h.help_api_key;

    document.getElementById('rmm_lbl_tactical').className = type === 'tactical_rmm'
        ? 'btn btn-info flex-fill' : 'btn btn-outline-info flex-fill';
    document.getElementById('rmm_lbl_level').className = type === 'level'
        ? 'btn btn-primary flex-fill' : 'btn btn-outline-primary flex-fill';
    document.getElementById('rmm_lbl_action1').className = type === 'action1'
        ? 'btn btn-warning flex-fill' : 'btn btn-outline-warning flex-fill';

    document.getElementById('rmm_lbl_tactical').style.borderRadius = '4px 0 0 0';
    document.getElementById('rmm_lbl_level').style.borderRadius    = '0';
    document.getElementById('rmm_lbl_action1').style.borderRadius  = '0 4px 4px 0';

    document.getElementById('rmm_client_secret_group').style.display = type === 'action1' ? '' : 'none';
}

function rmmResetModal() {
    document.getElementById('rmm_integrationModalTitle').textContent = 'Add RMM Integration';
    document.getElementById('rmm_edit_integration_id').value = '';
    document.getElementById('rmm_integration_name').value    = '';
    document.getElementById('rmm_integration_api_url').value = '';
    document.getElementById('rmm_integration_web_url').value = '';
    document.getElementById('rmm_integration_api_key').value = '';
    document.getElementById('rmm_integration_client_secret').value = '';
    document.getElementById('rmm_integration_api_key').placeholder = '(leave blank to keep existing when editing)';
    document.getElementById('rmm_integration_enabled').checked = true;
    document.getElementById('rmm_type_tactical').checked = true;
    document.getElementById('rmm_test_result').innerHTML = '';
    rmmUpdateModalLabels('tactical_rmm');
}

function rmmEditIntegration(data) {
    document.getElementById('rmm_integrationModalTitle').textContent = 'Edit Integration';
    document.getElementById('rmm_edit_integration_id').value    = data.id;
    document.getElementById('rmm_integration_name').value       = data.name;
    document.getElementById('rmm_integration_api_url').value    = data.api_url;
    document.getElementById('rmm_integration_web_url').value    = data.web_url || '';
    document.getElementById('rmm_integration_api_key').value    = '';
    document.getElementById('rmm_integration_client_secret').value = '';
    document.getElementById('rmm_integration_api_key').placeholder = '(leave blank to keep existing)';
    document.getElementById('rmm_integration_client_secret').placeholder = '(leave blank to keep existing)';
    document.getElementById('rmm_integration_enabled').checked  = data.enabled == 1;
    document.getElementById('rmm_test_result').innerHTML = '';

    const typeIds = {level: 'rmm_type_level', action1: 'rmm_type_action1', tactical_rmm: 'rmm_type_tactical'};
    const typeRadio = document.getElementById(typeIds[data.type] || 'rmm_type_tactical');
    if (typeRadio) typeRadio.checked = true;
    rmmUpdateModalLabels(data.type || 'tactical_rmm');

    $('#rmm_addIntegrationModal').modal('show');
}

function rmmTestConnection(integrationId) {
    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Testing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&test_rmm_connection=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        if (d.success) {
            btn.innerHTML = '<i class="fas fa-check me-1"></i>Connected';
            btn.classList.replace('btn-info', 'btn-success');
        } else {
            btn.innerHTML = '<i class="fas fa-times me-1"></i>Failed';
            btn.classList.replace('btn-info', 'btn-danger');
            RivetDialog.alert('Connection failed: ' + (d.error || 'Unknown error'));
        }
        setTimeout(() => {
            btn.innerHTML = '<i class="fas fa-plug me-1"></i>Test';
            btn.className = btn.className.replace(/btn-(success|danger)/g, 'btn-info');
            btn.disabled = false;
        }, 3000);
    })
    .catch(() => { btn.innerHTML = '<i class="fas fa-times me-1"></i>Error'; btn.disabled = false; });
}

function rmmSyncNow(integrationId) {
    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Syncing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&sync_rmm_now=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-sync me-1"></i>Sync Now';
        if (d.success) { location.reload(); } else { RivetDialog.alert('Sync failed: ' + (d.error || 'Unknown error')); }
    })
    .catch(() => { btn.disabled = false; btn.innerHTML = '<i class="fas fa-sync me-1"></i>Sync Now'; });
}

/* ═══════════════════════════════════════════════════════════════════════════
   FIREWALLS (SOPHOS CENTRAL)
   ═══════════════════════════════════════════════════════════════════════════ */

function fwResetModal() {
    document.getElementById('fw_modalTitle').textContent = 'Add Sophos Central Connection';
    document.getElementById('fw_edit_id').value          = '';
    document.getElementById('fw_name').value             = '';
    document.getElementById('fw_api_url').value          = 'https://api.central.sophos.com';
    document.getElementById('fw_client_id').value        = '';
    document.getElementById('fw_client_secret').value    = '';
    document.getElementById('fw_client_id').placeholder  = '(required)';
    document.getElementById('fw_client_secret').placeholder = '(required)';
    document.getElementById('fw_default_client_id').value = '0';
    document.getElementById('fw_enabled').checked        = true;
    document.getElementById('fw_test_result').innerHTML  = '';
}

function fwEditIntegration(data) {
    document.getElementById('fw_modalTitle').textContent    = 'Edit Sophos Connection';
    document.getElementById('fw_edit_id').value             = data.id;
    document.getElementById('fw_name').value                = data.name;
    document.getElementById('fw_api_url').value             = data.api_url || 'https://api.central.sophos.com';
    document.getElementById('fw_client_id').value           = '';
    document.getElementById('fw_client_secret').value       = '';
    document.getElementById('fw_client_id').placeholder     = '(leave blank to keep existing)';
    document.getElementById('fw_client_secret').placeholder = '(leave blank to keep existing)';
    document.getElementById('fw_default_client_id').value   = data.default_client_id || '0';
    document.getElementById('fw_enabled').checked           = data.enabled == 1;
    document.getElementById('fw_test_result').innerHTML     = '';
    $('#fw_addModal').modal('show');
}

function fwTestConnection(integrationId) {
    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Testing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&test_rmm_connection=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        if (d.success) {
            btn.innerHTML = '<i class="fas fa-check me-1"></i>Connected';
            btn.classList.replace('btn-info', 'btn-success');
        } else {
            btn.innerHTML = '<i class="fas fa-times me-1"></i>Failed';
            btn.classList.replace('btn-info', 'btn-danger');
            RivetDialog.alert('Connection failed: ' + (d.error || 'Unknown error'));
        }
        setTimeout(() => {
            btn.innerHTML = '<i class="fas fa-plug me-1"></i>Test';
            btn.className = btn.className.replace(/btn-(success|danger)/g, 'btn-info');
            btn.disabled = false;
        }, 3000);
    })
    .catch(err => {
        btn.innerHTML = '<i class="fas fa-times me-1"></i>Error';
        btn.disabled = false;
        RivetDialog.alert('Connection test error: ' + err.message);
    });
}

function fwSyncNow(integrationId) {
    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Syncing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&sync_rmm_now=1&integration_id=' + integrationId
    })
    .then(r => {
        if (!r.ok) throw new Error('HTTP ' + r.status + ' — check server logs');
        return r.json();
    })
    .then(d => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-sync me-1"></i>Sync Now';
        if (d.success) {
            location.reload();
        } else {
            RivetDialog.alert('Sync failed: ' + (d.error || 'Unknown error'));
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-sync me-1"></i>Sync Now';
        RivetDialog.alert('Sync error: ' + err.message);
    });
}

/* ═══════════════════════════════════════════════════════════════════════════
   UNIFI
   ═══════════════════════════════════════════════════════════════════════════ */

const UNIFI_ALL_CLIENTS = <?= jsonForScript($all_unifi_clients) ?>;
let unifiSiteMappingIntegrationId = null;

function unifiSelectType(type) {
    const isCloud = type === 'cloud';
    document.getElementById('unifi_integration_type').value = type;

    // Card highlight
    const localCard = document.getElementById('unifi_card_local');
    const cloudCard = document.getElementById('unifi_card_cloud');
    localCard.style.borderColor  = !isCloud ? '#6c757d' : 'transparent';
    localCard.style.background   = !isCloud ? 'rgba(108,117,125,.15)' : 'transparent';
    cloudCard.style.borderColor  = isCloud  ? '#17a2b8' : 'transparent';
    cloudCard.style.background   = isCloud  ? 'rgba(23,162,184,.12)' : 'transparent';

    // Field visibility
    document.getElementById('unifi_local_fields').style.display = isCloud ? 'none' : '';
    document.getElementById('unifi_cloud_info').style.display   = isCloud ? '' : 'none';
    document.getElementById('unifi_integration_host').required  = !isCloud;

    document.getElementById('unifi_api_key_help').innerHTML = isCloud
        ? 'Stored encrypted. Generate at <strong>unifi.ui.com</strong> &rarr; Account &rarr; API Keys.'
        : 'Stored encrypted. Generate in UniFi OS &rarr; Settings &rarr; Control Plane &rarr; Integrations &rarr; API Key.';
}

function unifiResetModal() {
    document.getElementById('unifi_integrationModalTitle').textContent = 'Add UniFi Connection';
    document.getElementById('unifi_edit_integration_id').value = '';
    document.getElementById('unifi_integration_name').value = '';
    document.getElementById('unifi_integration_host').value = '';
    document.getElementById('unifi_integration_port').value = '443';
    document.getElementById('unifi_integration_api_key').value = '';
    document.getElementById('unifi_integration_api_key').placeholder = '(required)';
    document.getElementById('unifi_integration_verify_ssl').checked = false;
    document.getElementById('unifi_integration_enabled').checked = true;
    document.getElementById('unifi_test_result').innerHTML = '';
    unifiSelectType('local');
}

function unifiEditIntegration(data) {
    document.getElementById('unifi_integrationModalTitle').textContent = 'Edit UniFi Connection';
    document.getElementById('unifi_edit_integration_id').value = data.id;
    document.getElementById('unifi_integration_name').value = data.name;
    document.getElementById('unifi_integration_host').value = data.host || '';
    document.getElementById('unifi_integration_port').value = data.port || 443;
    document.getElementById('unifi_integration_api_key').value = '';
    document.getElementById('unifi_integration_api_key').placeholder = '(leave blank to keep existing)';
    document.getElementById('unifi_integration_verify_ssl').checked = data.verify_ssl == 1;
    document.getElementById('unifi_integration_enabled').checked = data.enabled == 1;
    document.getElementById('unifi_test_result').innerHTML = '';
    unifiSelectType(data.type || 'local');
    $('#unifi_addIntegrationModal').modal('show');
}

function unifiTestConnection(integrationId) {
    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Testing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&test_unifi_connection=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        if (d.success) {
            btn.innerHTML = '<i class="fas fa-check me-1"></i>Connected';
            btn.classList.replace('btn-info', 'btn-success');
        } else {
            btn.innerHTML = '<i class="fas fa-times me-1"></i>Failed';
            btn.classList.replace('btn-info', 'btn-danger');
            RivetDialog.alert('Connection failed: ' + (d.error || 'Unknown error'));
        }
        setTimeout(() => {
            btn.innerHTML = '<i class="fas fa-plug me-1"></i>Test';
            btn.className = btn.className.replace(/btn-(success|danger)/g, 'btn-info');
            btn.disabled = false;
        }, 3000);
    })
    .catch(() => { btn.innerHTML = '<i class="fas fa-times me-1"></i>Error'; btn.disabled = false; });
}

function unifiSyncNow(integrationId) {
    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Syncing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&sync_unifi_now=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-sync me-1"></i>Sync Now';
        if (d.success) { location.reload(); } else { RivetDialog.alert('Sync failed: ' + (d.error || 'Unknown error')); }
    })
    .catch(() => { btn.disabled = false; btn.innerHTML = '<i class="fas fa-sync me-1"></i>Sync Now'; });
}

function unifiOpenSiteMappings(integrationId, integrationName) {
    unifiSiteMappingIntegrationId = integrationId;
    document.getElementById('unifi_siteMappingIntgName').textContent = '- ' + integrationName;
    document.getElementById('unifi_saveSiteMappingBtn').disabled = true;
    document.getElementById('unifi_siteMappingBody').innerHTML =
        '<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin me-1"></i>Loading sites...</div>';

    $('#unifi_siteMappingModal').modal('show');

    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&load_unifi_sites=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        if (!d.success) {
            document.getElementById('unifi_siteMappingBody').innerHTML =
                '<div class="alert alert-danger mb-0">' + escapeHtml(d.error || 'Failed to load sites') + '</div>';
            return;
        }
        unifiRenderSiteMappings(d.sites);
        document.getElementById('unifi_saveSiteMappingBtn').disabled = false;
    })
    .catch(() => {
        document.getElementById('unifi_siteMappingBody').innerHTML =
            '<div class="alert alert-danger mb-0">Failed to load sites</div>';
    });
}

function unifiRenderSiteMappings(sites) {
    if (!sites.length) {
        document.getElementById('unifi_siteMappingBody').innerHTML =
            '<p class="text-muted text-center mb-0">No sites found on this controller.</p>';
        return;
    }

    let html = '<table class="table table-sm table-hover mb-0"><thead class="text-muted small">' +
        '<tr><th>UniFi Site</th><th>Auto-Match</th><th>Mapping</th></tr></thead><tbody>';

    sites.forEach(site => {
        const siteId  = site.unifi_site_id;
        const current = site.client_id;
        const autoName = site.auto_client_name;

        let selected = 'auto';
        if (current !== null) {
            selected = (current === '0' || current === 0) ? 'skip' : String(current);
        }

        let options = `<option value="auto" ${selected === 'auto' ? 'selected' : ''}>Auto (match by name)</option>`;
        options += `<option value="skip" ${selected === 'skip' ? 'selected' : ''}>Skip (don't sync)</option>`;
        UNIFI_ALL_CLIENTS.forEach(c => {
            options += `<option value="${c.id}" ${selected === String(c.id) ? 'selected' : ''}>${escapeHtml(c.name)}</option>`;
        });

        html += '<tr>' +
            `<td>${escapeHtml(site.unifi_site_name)}</td>` +
            `<td class="text-muted small">${autoName ? escapeHtml(autoName) : '<em>no match</em>'}</td>` +
            `<td><select class="form-control form-control-sm unifi-site-mapping-select" data-site-id="${escapeHtml(siteId)}">${options}</select></td>` +
            '</tr>';
    });

    html += '</tbody></table>';
    document.getElementById('unifi_siteMappingBody').innerHTML = html;
}

// Refresh a single controller's sites then reload page so inline table updates
function unifiRefreshSites(integrationId, btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Refreshing...';
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&load_unifi_sites=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) { location.reload(); }
        else {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-sync me-1"></i>Refresh';
            RivetDialog.alert('Failed to load sites: ' + (d.error || 'Unknown error'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-sync me-1"></i>Refresh';
    });
}

// Refresh ALL controllers in sequence then reload
function unifiRefreshAllSites(btn) {
    const ids = <?= jsonForScript(array_keys($unifi_site_maps_by_integration) ?: []) ?>;

    // Also pick up integrations that have no sites yet
    <?php
    mysqli_data_seek($sql_unifi_integrations, 0);
    $all_intg_ids = [];
    while ($r = mysqli_fetch_assoc($sql_unifi_integrations)) $all_intg_ids[] = intval($r['id']);
    mysqli_data_seek($sql_unifi_integrations, 0);
    ?>
    const allIds = <?= jsonForScript($all_intg_ids) ?>;
    const toRefresh = [...new Set([...allIds, ...ids])];

    if (!toRefresh.length) { location.reload(); return; }

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Refreshing...';

    const chain = toRefresh.reduce((p, id) =>
        p.then(() => fetch('/admin/post.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'csrf_token=' + CSRF + '&load_unifi_sites=1&integration_id=' + id
        }).then(r => r.json())),
    Promise.resolve());

    chain.then(() => location.reload()).catch(() => location.reload());
}

function unifiInspectCloudSites(integrationId) {
    document.getElementById('unifi_inspectTitle').textContent = 'Raw API Response — api.ui.com/ea/hosts';
    document.getElementById('unifi_inspectDesc').textContent  = 'Raw JSON from /ea/hosts. Each object is a UDM/gateway/CloudKey in your account.';
    document.getElementById('unifi_inspectBody').textContent  = 'Loading...';
    $('#unifi_inspectModal').modal('show');
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&inspect_unifi_cloud_sites=1&integration_id=' + integrationId
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            document.getElementById('unifi_inspectBody').textContent =
                'HTTP ' + d.http_status + '\n\n' + JSON.stringify(d.raw, null, 2);
        } else {
            document.getElementById('unifi_inspectBody').textContent = 'Error: ' + (d.error || 'Unknown');
        }
    })
    .catch(e => { document.getElementById('unifi_inspectBody').textContent = 'Request failed: ' + e.message; });
}

function unifiInspectCloudDevices(integrationId) {
    document.getElementById('unifi_inspectTitle').textContent = 'Raw API Response — api.ui.com/ea/devices';
    document.getElementById('unifi_inspectDesc').textContent  = 'Raw JSON from /v1/devices. Response is nested: data[].devices[]. Each outer object is a host; devices[] contains the actual network gear.';
    document.getElementById('unifi_inspectBody').textContent  = 'Loading...';
    $('#unifi_inspectModal').modal('show');
    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'csrf_token=' + CSRF + '&inspect_unifi_cloud_devices=1&integration_id=' + integrationId + '&host_id='
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            const count = (d.raw && d.raw.data) ? d.raw.data.length : 0;
            document.getElementById('unifi_inspectBody').textContent =
                'HTTP ' + d.http_status + ' — URL: ' + d.url + '\n' +
                'Devices returned: ' + count + '\n\n' +
                JSON.stringify(d.raw, null, 2);
        } else {
            document.getElementById('unifi_inspectBody').textContent = 'Error: ' + (d.error || 'Unknown');
        }
    })
    .catch(e => { document.getElementById('unifi_inspectBody').textContent = 'Request failed: ' + e.message; });
}

function unifiSaveSiteMappings() {
    const btn = document.getElementById('unifi_saveSiteMappingBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Saving...';

    const params = new URLSearchParams();
    params.append('csrf_token', CSRF);
    params.append('save_unifi_site_mapping', '1');
    params.append('integration_id', unifiSiteMappingIntegrationId);

    document.querySelectorAll('.unifi-site-mapping-select').forEach(sel => {
        params.append('mapping[' + sel.dataset.siteId + ']', sel.value);
    });

    fetch('/admin/post.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: params.toString()
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-check me-1"></i>Save Mapping';
        if (d.success) { $('#unifi_siteMappingModal').modal('hide'); }
        else { RivetDialog.alert('Failed to save mapping: ' + (d.error || 'Unknown error')); }
    })
    .catch(() => { btn.disabled = false; btn.innerHTML = '<i class="fas fa-check me-1"></i>Save Mapping'; });
}

// Delegated wiring (CSP forbids inline onclick=/onchange= attributes): every
// button above used to call its handler directly via an inline attribute,
// silently blocked by this app's CSP - none of them did anything.
document.addEventListener('click', function (e) {
    let el;
    if ((el = e.target.closest('.js-rmm-reset-modal')))        { rmmResetModal(); return; }
    if ((el = e.target.closest('.js-rmm-test')))                { rmmTestConnection(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-rmm-sync')))                { rmmSyncNow(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-rmm-edit')))                { rmmEditIntegration(JSON.parse(el.dataset.intg)); return; }
    if ((el = e.target.closest('.js-fw-reset-modal')))          { fwResetModal(); return; }
    if ((el = e.target.closest('.js-fw-test')))                 { fwTestConnection(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-fw-sync')))                 { fwSyncNow(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-fw-edit')))                 { fwEditIntegration(JSON.parse(el.dataset.intg)); return; }
    if ((el = e.target.closest('.js-unifi-reset-modal')))       { unifiResetModal(); return; }
    if ((el = e.target.closest('.js-unifi-test')))              { unifiTestConnection(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-unifi-sync')))              { unifiSyncNow(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-unifi-open-sites')))        { unifiOpenSiteMappings(parseInt(el.dataset.intgId, 10), el.dataset.intgName); return; }
    if ((el = e.target.closest('.js-unifi-inspect-sites')))     { unifiInspectCloudSites(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-unifi-inspect-devices')))   { unifiInspectCloudDevices(parseInt(el.dataset.intgId, 10)); return; }
    if ((el = e.target.closest('.js-unifi-edit')))              { unifiEditIntegration(JSON.parse(el.dataset.intg)); return; }
    if ((el = e.target.closest('.js-unifi-refresh-all-sites'))) { unifiRefreshAllSites(el); return; }
    if ((el = e.target.closest('.js-unifi-refresh-sites')))     { unifiRefreshSites(parseInt(el.dataset.intgId, 10), el); return; }
    if ((el = e.target.closest('.js-unifi-select-type')))       { unifiSelectType(el.dataset.unifiType); return; }
    if ((el = e.target.closest('.js-unifi-save-site-mappings'))){ unifiSaveSiteMappings(); return; }
});

document.addEventListener('change', function (e) {
    if (e.target.closest('.js-rmm-type-radio')) { rmmUpdateModalLabels(e.target.value); }
});
</script>

<?php require __DIR__ . '/includes/section_index.php'; ?>
<?php require_once "../includes/footer.php"; ?>
