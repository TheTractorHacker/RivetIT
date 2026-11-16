<?php

if (isset($_POST['save_outlook_cal_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('admin', 3);

    $tenant_id     = sanitizeInput($_POST['outlook_cal_tenant_id']);
    $client_id     = sanitizeInput($_POST['outlook_cal_client_id']);
    // Azure tenant and application IDs are GUIDs; refuse anything else instead of saving junk (blank clears).
    $guid = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';
    foreach (['outlook_cal_tenant_id' => 'Tenant ID', 'outlook_cal_client_id' => 'Application (Client) ID'] as $guid_field => $guid_label) {
        $guid_value = trim((string) ($_POST[$guid_field] ?? ''));
        if ($guid_value !== '' && !preg_match($guid, $guid_value)) {
            flash_alert("$guid_label must look like xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx (copy it from the Azure Overview page). Nothing was saved.", 'error');
            redirect();
        }
    }
    $client_secret = mysqli_real_escape_string($mysqli, encryptSetting(trim($_POST['outlook_cal_client_secret'] ?? '')));

    if ($client_secret) {
        mysqli_query($mysqli, "UPDATE settings SET
            config_outlook_cal_tenant_id     = '$tenant_id',
            config_outlook_cal_client_id     = '$client_id',
            config_outlook_cal_client_secret = '$client_secret'
            WHERE company_id = 1");
    } else {
        // Don't overwrite existing secret if field left blank - unless the tenant or application changed (IT-DS-35: the stored secret belongs
        // to the old application and is never sent for a different one; type it again)
        $old_cal = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_outlook_cal_tenant_id AS t, config_outlook_cal_client_id AS c FROM settings WHERE company_id = 1"));
        $cal_moved = $old_cal && (strcasecmp((string) $old_cal['t'], (string) $tenant_id) !== 0 || strcasecmp((string) $old_cal['c'], (string) $client_id) !== 0);
        $drop_secret = $cal_moved ? ", config_outlook_cal_client_secret = ''" : '';
        mysqli_query($mysqli, "UPDATE settings SET
            config_outlook_cal_tenant_id = '$tenant_id',
            config_outlook_cal_client_id = '$client_id'
            $drop_secret
            WHERE company_id = 1");
        if ($cal_moved) { flash_alert('The tenant or application changed, so the stored client secret was removed. Enter the client secret again.', 'warning'); redirect(); }
    }

    logAction("Settings", "Edit", "Updated Outlook Calendar Sync credentials");
    flash_alert("Outlook Calendar Sync credentials saved.");
    redirect();
}

if (isset($_POST['sync_all_outlook'])) {
    validateCSRFToken($_POST['csrf_token']);
    enforceUserPermission('admin', 3);

    set_time_limit(120);

    $scope = ($_POST['sync_scope'] ?? 'future') === 'all' ? 'all' : 'future';
    $date_clause = ($scope === 'all') ? '1=1' : "ts.schedule_start >= CURDATE()";

    $sql = mysqli_query($mysqli,
        "SELECT ts.schedule_id FROM ticket_schedules ts
         INNER JOIN users u ON ts.schedule_tech_id = u.user_id
         WHERE $date_clause
           AND ts.schedule_archived_at IS NULL
           AND u.user_outlook_refresh_token IS NOT NULL
           AND u.user_outlook_refresh_token != ''
         ORDER BY ts.schedule_start ASC");

    $synced = 0;
    $skipped = 0;
    $failed = 0;

    while ($row = mysqli_fetch_assoc($sql)) {
        $result = syncScheduleEntryToOutlook($row['schedule_id']);
        if ($result === 'synced')       $synced++;
        elseif ($result === 'failed')   $failed++;
        else                            $skipped++;
    }

    $total = $synced + $skipped + $failed;
    $msg = "Outlook sync complete: $synced synced";
    if ($skipped) $msg .= ", $skipped skipped (tech not connected)";
    if ($failed)  $msg .= ", $failed failed (check PHP error log)";

    logAction("Settings", "Edit", "Bulk synced $total appointments to Outlook ($scope)");
    flash_alert($msg, $failed ? 'warning' : 'success');
    redirect();
}

if (isset($_GET['clear_outlook_cal_settings'])) {
    validateCSRFToken($_GET['csrf_token']);
    enforceUserPermission('admin', 3);

    mysqli_query($mysqli, "UPDATE settings SET
        config_outlook_cal_tenant_id     = NULL,
        config_outlook_cal_client_id     = NULL,
        config_outlook_cal_client_secret = NULL
        WHERE company_id = 1");

    logAction("Settings", "Edit", "Cleared Outlook Calendar Sync credentials");
    flash_alert("Outlook Calendar Sync credentials cleared.");
    redirect();
}
