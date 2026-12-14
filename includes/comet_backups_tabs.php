<?php
/*
 * Controller for the Jobs / Storage / Devices / Verification tabs of agent/backups.php (the Overview stays in the page itself).
 * Included from the page after enforceUserPermission('module_rmm'); expects $tab, $mysqli and $access_client_ids (null = unrestricted).
 * Each tab loads only its own API calls; a failed call renders an inline error and never stops the page.
 */

if (!isset($tab, $mysqli) || !defined('COMET_RPT_MAX_ROWS')) {
    return;
}

$cb_client_for = comet_rpt_client_map($mysqli);
$cb_now = time();
$cb_restricted = $access_client_ids !== null;

echo '<div class="mb-2 small text-muted">Read-only view of the Comet server. Figures are cached for about a minute.</div>';

if ($tab === 'jobs') {
    $cb_clients_visible = [];
    foreach ($cb_client_for as $c) {
        if (comet_rpt_visible($c, $access_client_ids)) {
            $cb_clients_visible[] = $c['id'];
        }
    }
    $f = comet_rpt_clean_filters($_GET, $cb_clients_visible);
    $range = comet_rpt_range($f['range'], $cb_now);
    $jobs = comet_rpt_jobs($range['start'], $range['end']);
    $users = comet_rpt_users();   // device names; failure only costs the friendly names
    $users_data = $users['ok'] ? $users['data'] : [];
    $v = ['filters' => $f, 'range' => $range, 'users' => $users_data, 'data' => null, 'error' => $jobs['error'], 'opts' => ['clients' => [], 'devices' => []], 'raw_truncated' => !empty($jobs['raw_truncated'])];
    if ($jobs['ok']) {
        $v['data'] = comet_rpt_filter_jobs($jobs['data'], $cb_client_for, $access_client_ids, $f);
        $v['opts'] = comet_rpt_filter_options($jobs['data'], $cb_client_for, $access_client_ids, $users_data);
    }
    $job_id = comet_rpt_clean_job_id($_GET['job'] ?? '');
    if ($job_id !== '') {
        $v['job_requested'] = true;
        $v['close_url'] = comet_ui_url(['tab' => 'jobs', 'range' => $f['range'], 'status' => $f['status'], 'type' => $f['type'], 'client_id' => $f['client_id'], 'device' => $f['device']]);
        $p = comet_rpt_job_properties($job_id);
        // The scope check happens BEFORE the log is requested, on the job's own Username, whatever filters or range are active.
        $v['job'] = $p['ok'] ? comet_rpt_authorize_job($p['data'], $cb_client_for, $access_client_ids) : null;
        if ($v['job'] && in_array($v['job']['group'], ['failed', 'warning'], true)) {
            $lg = comet_rpt_job_log($job_id);
            $v['log'] = $lg['ok'] ? $lg['data'] : null;
            $v['log_error'] = $lg['error'];
        }
    }
    echo comet_ui_jobs($v);
} elseif ($tab === 'storage') {
    $sort = comet_rpt_clean_sort($_GET['sort'] ?? '');
    $users = comet_rpt_users();
    $buckets = comet_rpt_buckets();
    $v = ['restricted' => $cb_restricted, 'sort' => $sort, 'fs' => null, 'buckets' => null, 'quotas' => null, 'usage' => null, 'usage_error' => $users['error']];
    if (!$cb_restricted) {   // server-wide figures are not attributable to a department
        $v['fs'] = comet_rpt_free_space();
        $v['buckets'] = $buckets;
        $v['quotas'] = comet_rpt_quotas();
    }
    if ($users['ok']) {
        $v['usage'] = comet_rpt_user_usage($users['data'], $buckets['ok'] ? $buckets['data'] : [], $cb_client_for, $access_client_ids, $sort);
    }
    echo comet_ui_storage($v);
} elseif ($tab === 'devices') {
    $users = comet_rpt_users();
    $v = ['data' => null, 'error' => $users['error'], 'live_ok' => false, 'live_error' => ''];
    if ($users['ok']) {
        $live = comet_rpt_live();
        $jobs = comet_rpt_jobs($cb_now - 7 * 86400, $cb_now);
        $pol = comet_rpt_policies();
        $v['live_ok'] = $live['ok'];
        $v['live_error'] = $live['error'];
        $v['data'] = comet_rpt_devices($users['data'], $live['ok'] ? $live['data'] : null, $jobs['ok'] ? comet_rpt_last_job_by_device($jobs['data']) : null, $cb_client_for, $access_client_ids, $pol['ok'] ? $pol['data'] : [], $cb_now);
        if (!$jobs['ok']) {
            echo comet_ui_error('Job history could not be loaded, so "no recent backup" is not shown.', $jobs['error']);
        }
    }
    echo comet_ui_devices($v);
} else {
    echo comet_ui_verification(['restricted' => $cb_restricted, 'res' => $cb_restricted ? null : comet_rpt_constellation()]);
}
