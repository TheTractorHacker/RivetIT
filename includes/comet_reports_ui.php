<?php
/*
 * Renderers for the Comet Backups tabs. Each takes a plain view array (built in agent/backups.php from includes/comet_reports.php) and returns
 * escaped HTML. Every value that came from the Comet server or a backup client goes through comet_rpt_h().
 */

require_once __DIR__ . '/comet_reports.php';
require_once __DIR__ . '/rmm_ui_kit.php';

function comet_ui_url(array $params): string
{
    return '?' . http_build_query(array_filter($params, fn($v) => $v !== '' && $v !== 0 && $v !== null));
}

function comet_ui_tabs(string $active): string
{
    $tabs = ['overview' => ['Overview', 'fa-th-list'], 'jobs' => ['Jobs', 'fa-history'], 'storage' => ['Storage', 'fa-hdd'], 'devices' => ['Devices', 'fa-desktop'], 'verification' => ['Verification', 'fa-shield-alt']];
    $o = '<ul class="nav nav-tabs mb-3 flex-nowrap overflow-auto" role="tablist" aria-label="Backup views">';
    foreach ($tabs as $k => [$label, $icon]) {
        $o .= '<li class="nav-item"><a class="nav-link text-nowrap' . ($k === $active ? ' active' : '') . '" href="' . comet_rpt_h(comet_ui_url(['tab' => $k === 'overview' ? '' : $k])) . '"'
            . ($k === $active ? ' aria-current="page"' : '') . '><i class="fas ' . $icon . ' me-1" aria-hidden="true"></i>' . comet_rpt_h($label) . '</a></li>';
    }
    return $o . '</ul>';
}

function comet_ui_error(string $what, string $detail = ''): string
{
    return '<div class="alert alert-warning" role="alert"><i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>' . comet_rpt_h($what)
        . ($detail !== '' ? '<div class="small text-muted mt-1">' . comet_rpt_h($detail) . '</div>' : '') . '</div>';
}

function comet_ui_when(int $ts): string
{
    if ($ts <= 0) {
        return '<span class="text-muted">-</span>';
    }
    return rmmxWhen(date('Y-m-d H:i:s', $ts));
}

function comet_ui_pill(string $group, int $status): string
{
    $tone = ['success' => 'ok', 'warning' => 'warn', 'failed' => 'danger', 'running' => 'info'][$group] ?? 'neutral';
    return rmmxState(comet_status_label($status), $tone);
}

function comet_ui_truncated(bool $t, int $shown, int $total, string $unit = 'rows'): string
{
    return $t ? '<div class="small text-muted px-3 py-2">Showing the first ' . (int) $shown . ' of ' . (int) $total . ' ' . comet_rpt_h($unit) . '. Narrow the filters to see the rest.</div>' : '';
}

function comet_ui_client_link(?array $c): string
{
    return $c ? '<a href="/agent/client_overview.php?client_id=' . (int) $c['id'] . '">' . comet_rpt_h($c['name']) . '</a>' : '<span class="text-muted">-</span>';
}

/** Jobs tab. $v: filters, opts, data(result of comet_rpt_filter_jobs) or null, error, users, range, selected(job view or null), sel_error, log. */
function comet_ui_jobs(array $v): string
{
    $f = $v['filters'];
    $o = '';
    $base = ['tab' => 'jobs', 'range' => $f['range'], 'status' => $f['status'], 'type' => $f['type'], 'client_id' => $f['client_id'], 'device' => $f['device']];

    if (!empty($v['job_requested'])) {
        $o .= comet_ui_job_detail($v);
    }

    $o .= '<form method="get" class="d-flex flex-wrap align-items-end mb-3 rmmx-toolbar" style="gap:8px"><input type="hidden" name="tab" value="jobs">';
    $sel = function (string $name, string $label, array $opts, $cur) {
        $h = '<div><label class="form-label small mb-0" for="cj_' . $name . '">' . comet_rpt_h($label) . '</label><select id="cj_' . $name . '" name="' . $name . '" class="form-select form-select-sm">';
        foreach ($opts as $val => $text) {
            $h .= '<option value="' . comet_rpt_h($val) . '"' . ((string) $val === (string) $cur ? ' selected' : '') . '>' . comet_rpt_h($text) . '</option>';
        }
        return $h . '</select></div>';
    };
    $o .= $sel('range', 'Range', ['24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days'], $f['range']);
    $o .= $sel('client_id', 'Department', ['' => 'All'] + ($v['opts']['clients'] ?? []), $f['client_id'] ?: '');
    $o .= $sel('status', 'Status', ['' => 'All', 'success' => 'Success', 'warning' => 'Warning', 'failed' => 'Failed', 'running' => 'Running'], $f['status']);
    $o .= $sel('type', 'Type', ['' => 'All', 'backup' => 'Backup', 'restore' => 'Restore', 'other' => 'Other'], $f['type']);
    $o .= $sel('device', 'Device', ['' => 'All'] + ($v['opts']['devices'] ?? []), $f['device']);
    $o .= '<div><button class="btn btn-sm btn-secondary" type="submit"><i class="fas fa-filter me-1" aria-hidden="true"></i>Apply</button> <a class="btn btn-sm btn-outline-secondary" href="?tab=jobs">Reset</a></div></form>';

    if (!$v['data']) {
        return $o . comet_ui_error('Job history could not be loaded.', (string) ($v['error'] ?? ''));
    }
    $d = $v['data'];
    $s = $d['summary'];
    $rate = $s['rate'] === null ? '-' : $s['rate'] . '%';
    $o .= rmmxKpiGrid([
        ['icon' => 'fa-percentage', 'label' => 'Success rate', 'value' => $rate, 'sub' => $v['range']['label'], 'tone' => $s['rate'] === null ? 'neutral' : ($s['rate'] >= 95 ? 'ok' : ($s['rate'] >= 80 ? 'warn' : 'danger'))],
        ['icon' => 'fa-check-circle', 'label' => 'Succeeded', 'value' => $s['success'], 'tone' => 'ok'],
        ['icon' => 'fa-exclamation-triangle', 'label' => 'Warnings', 'value' => $s['warning'], 'tone' => 'warn'],
        ['icon' => 'fa-times-circle', 'label' => 'Failed', 'value' => $s['failed'], 'tone' => 'danger'],
        ['icon' => 'fa-spinner', 'label' => 'Running', 'value' => $s['running'], 'tone' => 'info'],
        ['icon' => 'fa-upload', 'label' => 'Uploaded', 'value' => comet_rpt_bytes($s['bytes']), 'tone' => 'neutral'],
    ]);
    if (!empty($v['raw_truncated'])) {
        $o .= comet_ui_error('The server returned more than ' . COMET_RPT_MAX_RAW_JOBS . ' jobs for this range; only the first ' . COMET_RPT_MAX_RAW_JOBS . ' were read, so the figures are partial. Pick a shorter range.');
    }
    if (!$d['rows']) {
        return $o . '<div class="card"><div class="card-body">' . rmmxEmpty('fa-history', 'No jobs match', 'No jobs in this range match the filters (or none are in your departments).') . '</div></div>';
    }
    $o .= '<div class="card"><div class="table-responsive"><table class="table table-sm rmmx-table"><thead><tr><th>Started</th><th>Device</th><th>Department</th><th>Type</th><th>Status</th><th class="text-end">Uploaded</th><th class="text-end">Files</th><th>Duration</th><th></th></tr></thead><tbody>';
    foreach ($d['rows'] as $j) {
        $dev = comet_rpt_device_name($v['users'], $j['username'], $j['device']);
        $o .= '<tr><td class="rmmx-when">' . comet_ui_when($j['start']) . '</td><td class="fw-semibold">' . comet_rpt_h($dev) . '<div class="small text-muted">' . comet_rpt_h($j['username']) . '</div></td>'
            . '<td>' . comet_ui_client_link($j['client']) . '</td><td>' . comet_rpt_h(comet_job_type($j['class'])) . '</td><td>' . comet_ui_pill($j['group'], $j['status']) . '</td>'
            . '<td class="text-end rmmx-num">' . comet_rpt_h(comet_rpt_bytes($j['upload'])) . '</td><td class="text-end rmmx-num">' . (int) $j['files'] . '</td>'
            . '<td class="rmmx-num">' . comet_rpt_h(comet_rpt_duration($j['start'], $j['end']) ?? ($j['group'] === 'running' ? 'running' : '-')) . '</td><td>'
            . ($j['guid'] !== '' && comet_rpt_clean_job_id($j['guid']) !== '' ? '<a class="btn btn-sm btn-outline-secondary" href="' . comet_rpt_h(comet_ui_url($base + ['job' => $j['guid']])) . '">Details</a>' : '') . '</td></tr>';
    }
    $o .= '</tbody></table></div>' . comet_ui_truncated($d['truncated'], count($d['rows']), $d['matched'], 'jobs') . '</div>';
    return $o;
}

function comet_ui_job_detail(array $v): string
{
    $j = $v['job'] ?? null;
    if (!$j) {
        return '<div class="card mb-3"><div class="card-body">' . comet_ui_error('That job was not found, or it is not in one of your departments.') . '</div></div>';
    }
    $dev = comet_rpt_device_name($v['users'], $j['username'], $j['device']);
    $rows = [
        'Device' => comet_rpt_h($dev), 'User' => comet_rpt_h($j['username']), 'Department' => comet_ui_client_link($j['client']), 'Type' => comet_rpt_h(comet_job_type($j['class'])),
        'Status' => comet_ui_pill($j['group'], $j['status']), 'Started' => comet_ui_when($j['start']), 'Duration' => comet_rpt_h(comet_rpt_duration($j['start'], $j['end']) ?? '-'),
        'Uploaded' => comet_rpt_h(comet_rpt_bytes($j['upload'])), 'Downloaded' => comet_rpt_h(comet_rpt_bytes($j['download'])), 'Total size' => comet_rpt_h(comet_rpt_bytes($j['size'])),
        'Files / folders' => (int) $j['files'] . ' / ' . (int) $j['dirs'], 'Client version' => comet_rpt_h($j['version'] !== '' ? $j['version'] : '-'),
    ];
    $o = '<div class="card mb-3"><div class="card-header d-flex align-items-center"><h3 class="card-title mb-0 me-auto">Job detail</h3><a class="btn btn-sm btn-outline-secondary" href="' . comet_rpt_h((string) ($v['close_url'] ?? '?tab=jobs')) . '">Close</a></div><div class="card-body"><dl class="row mb-0">';
    foreach ($rows as $k => $val) {
        $o .= '<dt class="col-6 col-md-3 small text-muted">' . comet_rpt_h($k) . '</dt><dd class="col-6 col-md-3">' . $val . '</dd>';
    }
    $o .= '</dl>';
    if ($j['error'] !== '') {
        $o .= '<div class="mt-2 text-danger small" style="overflow-wrap:anywhere">' . comet_rpt_h($j['error']) . '</div>';
    }
    if (in_array($j['group'], ['failed', 'warning'], true)) {
        $o .= '<h4 class="h6 mt-3">Job log</h4>';
        $log = $v['log'] ?? null;
        if (!$log) {
            $o .= comet_ui_error('The job log could not be loaded.', (string) ($v['log_error'] ?? ''));
        } elseif (!$log['entries']) {
            $o .= '<div class="text-muted small">No log entries.</div>';
        } else {
            $o .= '<div class="table-responsive" style="max-height:24rem"><table class="table table-sm mb-0"><tbody>';
            foreach ($log['entries'] as $e) {
                $tone = $e['sev'] === 'E' ? 'text-danger' : ($e['sev'] === 'W' ? 'text-warning' : 'text-muted');
                $o .= '<tr><td class="text-nowrap small ' . $tone . '">' . comet_rpt_h($e['sev']) . '</td><td class="text-nowrap small text-muted">' . ($e['time'] > 0 ? comet_rpt_h(date('Y-m-d H:i:s', $e['time'])) : '') . '</td><td class="small" style="overflow-wrap:anywhere;white-space:pre-wrap">' . comet_rpt_h($e['msg']) . '</td></tr>';
            }
            $o .= '</tbody></table></div>' . ($log['truncated'] ? '<div class="small text-muted mt-1">Log shortened: warnings and errors first, ' . count($log['entries']) . ' of ' . (int) $log['total'] . ' lines shown.</div>' : '');
        }
    }
    return $o . '</div></div>';
}

/** Storage tab. $v: restricted(bool), fs, buckets, quotas (each ['ok','data','error'] or null), usage (comet_rpt_user_usage), usage_error, sort, base. */
function comet_ui_storage(array $v): string
{
    $o = '';
    if (!$v['restricted']) {
        $kpis = [];
        if ($v['fs']['ok'] ?? false) {
            $fs = $v['fs']['data'];
            $flag = comet_rpt_space_flag($fs);
            $kpis[] = ['icon' => 'fa-hdd', 'label' => 'Server storage used', 'value' => $fs['unlimited'] ? 'Unlimited' : ($fs['used_pct'] === null ? '-' : $fs['used_pct'] . '%'),
                'sub' => $fs['unlimited'] ? '' : comet_rpt_bytes($fs['available']) . ' free', 'tone' => ['crit' => 'danger', 'warn' => 'warn', 'ok' => 'ok'][$flag] ?? 'neutral'];
            if ($flag === 'crit' || $flag === 'warn') {
                $o .= '<div class="alert alert-' . ($flag === 'crit' ? 'danger' : 'warning') . '" role="alert"><i class="fas fa-exclamation-triangle me-2" aria-hidden="true"></i>Low free space on the Comet server: ' . comet_rpt_h($fs['used_pct']) . '% used, ' . comet_rpt_h(comet_rpt_bytes($fs['available'])) . ' left.</div>';
            }
        } else {
            $o .= comet_ui_error('Server free space could not be loaded.', (string) ($v['fs']['error'] ?? ''));
        }
        if ($v['buckets']['ok'] ?? false) {
            $b = $v['buckets']['data'];
            $kpis[] = ['icon' => 'fa-database', 'label' => 'Storage buckets', 'value' => count($b), 'sub' => comet_rpt_bytes(array_sum(array_column($b, 'size'))) . ' stored', 'tone' => 'info'];
        }
        if ($v['quotas']['ok'] ?? false) {
            $kpis[] = ['icon' => 'fa-ruler', 'label' => 'Shared quotas', 'value' => count($v['quotas']['data']), 'tone' => 'neutral'];
        }
        if ($kpis) {
            $o .= rmmxKpiGrid($kpis);
        }
        if (($v['quotas']['ok'] ?? false) && $v['quotas']['data']) {
            $o .= '<div class="card mb-3"><div class="card-header"><h3 class="card-title mb-0">Shared storage quotas</h3></div><div class="table-responsive"><table class="table table-sm rmmx-table"><thead><tr><th>Name</th><th>Organization</th><th class="text-end">Limit</th></tr></thead><tbody>';
            foreach (array_slice($v['quotas']['data'], 0, COMET_RPT_MAX_ROWS) as $q) {
                $o .= '<tr><td>' . comet_rpt_h($q['name'] !== '' ? $q['name'] : $q['id']) . '</td><td class="rmmx-mono">' . comet_rpt_h($q['org']) . '</td><td class="text-end rmmx-num">' . ($q['limit'] > 0 ? comet_rpt_h(comet_rpt_bytes($q['limit'])) : 'Unlimited') . '</td></tr>';
            }
            $o .= '</tbody></table></div></div>';
        } elseif (!($v['quotas']['ok'] ?? false)) {
            $o .= comet_ui_error('Shared quotas could not be loaded.', (string) ($v['quotas']['error'] ?? ''));
        }
    } else {
        $o .= '<p class="small text-muted">Server-wide storage figures are shown to technicians with access to every department. Below are the figures for your departments.</p>';
    }

    if (!($v['usage'] ?? null)) {
        return $o . comet_ui_error('Per-user usage could not be loaded.', (string) ($v['usage_error'] ?? ''));
    }
    $u = $v['usage'];
    $th = function (string $key, string $label, string $cls = '') use ($v) {
        return '<th class="' . $cls . '"><a href="' . comet_rpt_h(comet_ui_url(['tab' => 'storage', 'sort' => $key])) . '" class="text-reset text-decoration-none">' . comet_rpt_h($label) . ($v['sort'] === $key ? ' <i class="fas fa-sort-down" aria-hidden="true"></i>' : '') . '</a></th>';
    };
    $o .= '<div class="card"><div class="card-header"><h3 class="card-title mb-0">Usage per backup user</h3></div>';
    if (!$u['rows']) {
        return $o . '<div class="card-body">' . rmmxEmpty('fa-hdd', 'No backup users', 'No backup users to show.') . '</div></div>';
    }
    $o .= '<div class="table-responsive"><table class="table table-sm rmmx-table"><thead><tr>' . $th('name', 'Backup user') . $th('client', 'Department') . '<th class="text-end">Devices</th>' . $th('usage', 'Used', 'text-end') . '<th class="text-end">Limit</th>' . $th('pct', 'Of limit', 'text-end') . '</tr></thead><tbody>';
    foreach ($u['rows'] as $r) {
        $pct = $r['pct'];
        $pill = $pct === null ? '<span class="text-muted">-</span>' : rmmxState($pct . '%', $pct >= 100 ? 'danger' : ($pct >= 85 ? 'warn' : 'ok'));
        $o .= '<tr><td class="fw-semibold">' . comet_rpt_h($r['username']) . ($r['suspended'] ? ' <span class="badge text-bg-secondary">Suspended</span>' : '') . '</td><td>' . comet_ui_client_link($r['client']) . '</td><td class="text-end rmmx-num">' . (int) $r['devices'] . '</td>'
            . '<td class="text-end rmmx-num">' . comet_rpt_h(comet_rpt_bytes($r['used'])) . '</td><td class="text-end rmmx-num">' . ($r['quota'] > 0 ? comet_rpt_h(comet_rpt_bytes($r['quota'])) : '<span class="text-muted">none</span>') . '</td><td class="text-end">' . $pill . '</td></tr>';
    }
    return $o . '</tbody></table></div>' . comet_ui_truncated($u['truncated'], count($u['rows']), $u['total'], 'users') . '</div>';
}

/** Devices tab. $v: data (comet_rpt_devices), live_ok(bool), live_error, error, users_error. */
function comet_ui_devices(array $v): string
{
    if (!$v['data']) {
        return comet_ui_error('Devices could not be loaded.', (string) ($v['error'] ?? ''));
    }
    $d = $v['data'];
    $c = $d['counts'];
    $o = '';
    if (!$v['live_ok']) {
        $o .= comet_ui_error('Live connection status is unavailable, so online or offline is not shown.', (string) ($v['live_error'] ?? ''));
    }
    $o .= rmmxKpiGrid([
        ['icon' => 'fa-desktop', 'label' => 'Devices', 'value' => $c['total'], 'tone' => 'neutral'],
        ['icon' => 'fa-plug', 'label' => 'Online now', 'value' => $v['live_ok'] ? $c['online'] : '-', 'tone' => 'ok'],
        ['icon' => 'fa-ban', 'label' => 'Nothing protected', 'value' => $c['gap'], 'sub' => 'No protected items', 'tone' => 'danger'],
        ['icon' => 'fa-clock', 'label' => 'No recent backup', 'value' => $c['stale'], 'sub' => 'None in 7 days', 'tone' => 'warn'],
    ]);
    if (!$d['rows']) {
        return $o . '<div class="card"><div class="card-body">' . rmmxEmpty('fa-desktop', 'No devices', 'No backup devices to show.') . '</div></div>';
    }
    $o .= '<div class="card"><div class="table-responsive"><table class="table table-sm rmmx-table"><thead><tr><th>Device</th><th>Department</th><th>Live</th><th>Agent</th><th>Last backup (7d)</th><th class="text-end">Protected items</th><th>Policy</th><th>Health</th></tr></thead><tbody>';
    foreach ($d['rows'] as $r) {
        $live = $r['online'] === null ? '<span class="text-muted">?</span>' : ($r['online'] ? rmmxState('Online', 'ok') : rmmxState('Offline', 'neutral'));
        $health = ['gap' => rmmxState('Nothing protected', 'danger'), 'stale' => rmmxState('No backup in 7 days', 'warn'), 'ok' => rmmxState('OK', 'ok')][$r['state']];
        $o .= '<tr><td class="fw-semibold">' . comet_rpt_h($r['name']) . '<div class="small text-muted">' . comet_rpt_h($r['username']) . '</div></td><td>' . comet_ui_client_link($r['client']) . '</td><td>' . $live . '</td>'
            . '<td class="rmmx-num">' . comet_rpt_h($r['version'] !== '' ? $r['version'] : '-') . ($r['platform'] !== '' ? '<div class="small text-muted">' . comet_rpt_h($r['platform']) . '</div>' : '') . '</td>'
            . '<td class="rmmx-when">' . comet_ui_when($r['last_job']) . '</td><td class="text-end rmmx-num">' . (int) $r['items'] . '</td>'
            . '<td>' . ($r['no_policy'] ? '<span class="text-muted">None</span>' : comet_rpt_h($r['policy'])) . '</td><td>' . $health . '</td></tr>';
    }
    return $o . '</tbody></table></div>' . comet_ui_truncated($d['truncated'], count($d['rows']), $c['total'], 'devices') . '</div>';
}

/** Verification tab. $v: restricted(bool), res (comet_rpt_constellation result). */
function comet_ui_verification(array $v): string
{
    if ($v['restricted']) {
        return '<div class="card"><div class="card-body">' . rmmxEmpty('fa-lock', 'Server-wide view', 'Constellation covers the whole Comet server, not one department, so it is shown only to technicians with access to every department.') . '</div></div>';
    }
    $res = $v['res'];
    if (!($res['ok'] ?? false)) {
        return comet_ui_error('Constellation status could not be loaded.', (string) ($res['error'] ?? ''));
    }
    $d = $res['data'];
    if (!$d['enabled']) {
        return '<div class="card"><div class="card-body">' . rmmxEmpty('fa-shield-alt', 'Constellation is not enabled', 'Constellation is Comet\'s check for unused or orphaned storage. This server has no Constellation role, or it is not available to this account.') . ($d['reason'] !== '' ? '<div class="small text-muted text-center">Server said: ' . comet_rpt_h($d['reason']) . '</div>' : '') . '</div></div>';
    }
    $o = rmmxKpiGrid([
        ['icon' => 'fa-shield-alt', 'label' => 'Constellation', 'value' => 'Enabled', 'sub' => $d['deletion_enabled'] ? 'Deletes unused buckets' : 'Report only', 'tone' => 'ok'],
        ['icon' => 'fa-bullseye', 'label' => 'Targets', 'value' => $d['targets'], 'tone' => 'neutral'],
        ['icon' => 'fa-search', 'label' => 'Checks run', 'value' => $d['checks_started'], 'sub' => $d['checks_active'] . ' active now', 'tone' => 'info'],
        ['icon' => 'fa-trash-alt', 'label' => 'Buckets deleted', 'value' => $d['buckets_deleted'], 'tone' => 'neutral'],
    ]);
    $o .= '<div class="card"><div class="card-header"><h3 class="card-title mb-0">Last check</h3></div><div class="card-body">';
    $lcs = $d['last_check_start'];
    $o .= '<dl class="row mb-0"><dt class="col-6 col-md-3 small text-muted">Last check started</dt><dd class="col-6 col-md-3">' . comet_ui_when($lcs) . '</dd>';
    if ($d['report']) {
        $r = $d['report'];
        $o .= '<dt class="col-6 col-md-3 small text-muted">Last report</dt><dd class="col-6 col-md-3">' . ($r['completed'] > 0 ? 'Finished ' . comet_ui_when($r['completed']) : ($r['started'] > 0 ? 'Started ' . comet_ui_when($r['started']) . ', not finished' : 'Empty')) . '</dd>'
            . '<dt class="col-6 col-md-3 small text-muted">Usage entries</dt><dd class="col-6 col-md-3">' . (int) $r['usage'] . '</dd>';
    } else {
        $o .= '<dt class="col-6 col-md-3 small text-muted">Last report</dt><dd class="col-6 col-md-3 text-muted">' . comet_rpt_h($d['report_error'] !== '' ? 'Not available' : 'None yet') . '</dd>';
    }
    $o .= '</dl>';
    if ($d['target_names']) {
        $o .= '<div class="mt-2 small text-muted">Targets: ' . comet_rpt_h(implode(', ', $d['target_names'])) . '</div>';
    }
    return $o . '</div></div>';
}
