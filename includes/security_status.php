<?php

/**
 * What the Security pages can honestly say about their own data: whether the scheduled work can run at all (and which switch stops it), what state the
 * company-wide Wazuh connection is in, and how many computers cannot report ClamAV yet. Every read is guarded: a database without the tables says nothing.
 */

/** A first value of a query, or null when the query fails (a table that is not there yet). */
function rivetSecScalar(\mysqli $mysqli, string $sql): ?string
{
    try {
        $r = mysqli_query($mysqli, $sql);
        $row = $r ? mysqli_fetch_row($r) : null;

        return $row ? ($row[0] === null ? null : (string) $row[0]) : null;
    } catch (\Throwable) {
        return null;
    }
}

/**
 * Why the scheduled Security work is not running, in plain words; empty when nothing stops it. The work runs from cron/cron.php through the endpoint agent's housekeeping.
 *
 * @param list<string> $features the feature switches this page depends on, e.g. ['wazuh']
 * @return list<string>
 */
function rivetSecSchedulerStops(\mysqli $mysqli, array $features = []): array
{
    $stops = [];
    if ((int) rivetSecScalar($mysqli, 'SELECT config_enable_cron FROM settings WHERE company_id = 1') !== 1) {
        $stops[] = 'Cron is switched off (Administration > Settings > Cron).';
    } else {
        $age = rivetSecScalar($mysqli, "SELECT TIMESTAMPDIFF(MINUTE, MAX(app_log_created_at), NOW()) FROM app_logs WHERE app_log_category = 'Cron' AND app_log_details = 'Cron executed successfully'");
        if ($age === null || (int) $age > 30) {
            $stops[] = 'cron.php has ' . ($age === null ? 'never finished successfully' : 'not finished successfully for ' . ((int) $age < 120 ? (int) $age . ' minutes' : ((int) $age < 2880 ? intdiv((int) $age, 60) . ' hours' : intdiv((int) $age, 1440) . ' days'))) . ' (Administration > Settings > Cron).';
        }
    }
    try {
        $settings = rivetRmmModule($mysqli)->settings();
        if ((int) ($settings->get()['enabled'] ?? 0) !== 1) {
            $stops[] = 'The endpoint agent is switched off (Administration > Endpoint agent).';
        }
        $names = ['security_config' => 'Security', 'security_providers' => 'Security providers', 'wazuh' => 'Wazuh', 'clamav' => 'ClamAV'];
        foreach (array_merge(['security_config'], $features) as $f) {
            if (!$settings->featureOn($f)) {
                $stops[] = 'The ' . ($names[$f] ?? $f) . ' switch is off (Administration > Endpoint agent).';
            }
        }
    } catch (\Throwable $e) {
        error_log('Security scheduler state: ' . get_class($e));
    }

    return $stops;
}

/** The warning box for stopped scheduled work, or '' when it runs. */
function rivetSecSchedulerNotice(\mysqli $mysqli, array $features = []): string
{
    $stops = rivetSecSchedulerStops($mysqli, $features);
    if ($stops === []) {
        return '';
    }

    return '<div class="alert alert-warning" role="status"><strong>Scheduled checks are not running.</strong><ul class="mb-0 ps-3">'
        . implode('', array_map(static fn (string $s): string => '<li>' . rmmH($s) . '</li>', $stops)) . '</ul></div>';
}

/**
 * The company-wide Wazuh connection in one of: not configured, switched off, never checked, connected but never synced, connected, degraded, down.
 * `$health` is the health row Core stored (or null); `$synced` says whether a sync has ever run.
 *
 * @param array<string,mixed>|null $health
 * @return array{key:string,tone:string,label:string,text:string}
 */
function rivetSecWazuhState(\mysqli $mysqli, ?array $health, bool $synced): array
{
    $enabled = rivetSecScalar($mysqli, "SELECT enabled FROM security_integration WHERE client_id = 0 AND provider = 'wazuh' LIMIT 1");
    $msg = rivetSecWording(trim((string) ($health['message'] ?? '')));
    if ($enabled === null) {
        return ['key' => 'none', 'tone' => 'off', 'label' => 'Not configured', 'text' => ''];
    }
    if ((int) $enabled !== 1) {
        return ['key' => 'off', 'tone' => 'warn', 'label' => 'Switched off', 'text' => 'The connection is saved but switched off.'];
    }
    $status = (string) ($health['status'] ?? '');
    if ($status === 'down') {
        return ['key' => 'down', 'tone' => 'crit', 'label' => 'Down', 'text' => $msg !== '' ? $msg : 'The manager did not answer.'];
    }
    if ($status === 'degraded') {
        return ['key' => 'degraded', 'tone' => 'warn', 'label' => 'Degraded', 'text' => $msg];
    }
    if ($status === 'ok') {
        return $synced ? ['key' => 'ok', 'tone' => 'ok', 'label' => 'Connected', 'text' => $msg]
            : ['key' => 'unsynced', 'tone' => 'warn', 'label' => 'Connected, not synced yet', 'text' => 'The manager answers; its agents have not been matched to computers yet.'];
    }

    return ['key' => 'configured', 'tone' => 'off', 'label' => 'Configured, not checked yet', 'text' => $msg !== '' ? $msg : 'No check has run since it was saved.'];
}

/** True once the agents have been synced at least once: by the scheduler (its run slot) or by Sync now. */
function rivetSecWazuhSynced(\mysqli $mysqli): bool
{
    return rivetSecScalar($mysqli, "SELECT 1 FROM security_job_run WHERE name = 'wazuh_sync' LIMIT 1") !== null
        || rivetSecScalar($mysqli, "SELECT 1 FROM security_wazuh_link LIMIT 1") !== null
        || (function_exists('rivetSecSyncLast') && rivetSecSyncLast() !== null);
}

/**
 * Computers that cannot report ClamAV because their agent did not announce `clamav:status` (an agent older than the ClamAV support).
 *
 * @param list<int> $clientIds the departments the person may see
 */
function rivetSecAgentsNeedingUpdate(\mysqli $mysqli, array $clientIds): int
{
    $ids = implode(',', array_map('intval', $clientIds));
    if ($ids === '') {
        return 0;
    }

    return (int) rivetSecScalar($mysqli, "SELECT COUNT(*) FROM endpoint_agent_devices d WHERE d.client_id IN ($ids) AND d.revoked_at IS NULL AND d.retired_at IS NULL AND d.link_state <> 'panel'
        AND NOT EXISTS (SELECT 1 FROM rmm_device_state r WHERE r.device_id = d.device_id AND r.capabilities_json LIKE '%\"clamav:status\"%')");
}

/**
 * Computers that actually have ClamAV: they reported a version. A computer that only answered "not installed" is not one of them.
 *
 * @param list<int> $clientIds the departments the person may see
 */
function rivetSecClamavInstalled(\mysqli $mysqli, array $clientIds): int
{
    $ids = implode(',', array_map('intval', $clientIds));
    if ($ids === '') {
        return 0;
    }

    return (int) rivetSecScalar($mysqli, "SELECT COUNT(*) FROM security_device_state s JOIN endpoint_agent_devices d ON d.device_id = s.device_id AND d.client_id = s.client_id
        WHERE s.provider = 'clamav' AND s.installed_version IS NOT NULL AND s.installed_version <> '' AND d.client_id IN ($ids) AND d.revoked_at IS NULL AND d.retired_at IS NULL");
}
