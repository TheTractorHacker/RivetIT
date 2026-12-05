<?php
/*
 * Comet Backup reports: pure logic and thin API wrappers for the tabbed Backups page (agent/backups.php).
 *
 * Everything here is read-only. Nothing is state-changing. API access goes through a callable ($api, default comet_api()) so tests
 * pass a fake and never reach a Comet server. Endpoint paths and request parameters follow the official Comet PHP SDK
 * (https://github.com/CometBackup/comet-php-sdk, not a dependency): see docs/COMET_BACKUPS.md for the list.
 *
 * Responses come from a remote server and from backup clients: every reader treats a missing or odd-shaped field as "unknown"
 * and never assumes a type. Escaping is done by the renderers (includes/comet_reports_ui.php).
 */

require_once __DIR__ . '/comet.php';

const COMET_RPT_MAX_ROWS     = 500;     // rows rendered per view
const COMET_RPT_MAX_RAW_JOBS = 20000;   // jobs read from one date-range response
const COMET_RPT_MAX_LOG_ROWS = 200;
const COMET_RPT_MAX_LOG_LINE = 300;
const COMET_RPT_MAX_LOG_BYTES = 20000;
const COMET_RPT_CACHE_TTL    = 60;

// ── Small coercions ───────────────────────────────────────────────────────────

function comet_rpt_int($v): int
{
    return is_int($v) ? $v : (is_numeric($v) ? (int) $v : 0);
}

function comet_rpt_str($v, int $max = 200): string
{
    if (!is_scalar($v)) {
        return '';
    }
    $s = (string) $v;
    // control characters (except tab/newline) have no business in a name or message
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? '';
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}

function comet_rpt_arr($v): array
{
    return is_array($v) ? $v : [];
}

function comet_rpt_h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function comet_rpt_bytes($v): string
{
    $n = comet_rpt_int($v);
    return $n > 0 ? comet_fmt_bytes($n) : '0 B';
}

function comet_rpt_duration(int $start, int $end): ?string
{
    if ($start <= 0 || $end <= $start) {
        return null;
    }
    $s = $end - $start;
    if ($s < 60) {
        return $s . ' s';
    }
    if ($s < 3600) {
        return intdiv($s, 60) . ' min ' . ($s % 60) . ' s';
    }
    return intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min';
}

// ── Scope (client permission) ─────────────────────────────────────────────────

/** Permitted client ids for a restricted tech, or null when unrestricted (same rule as the Overview and agent/alerts.php). */
function comet_rpt_access_ids(?string $client_access_string, bool $is_admin): ?array
{
    if ($client_access_string && !$is_admin) {
        return array_values(array_map('intval', explode(',', $client_access_string)));
    }
    return null;
}

/** May this user see data of a Comet username mapped to $client (null = unmapped)? Unmapped users are for unrestricted users only. */
function comet_rpt_visible(?array $client, ?array $access, int $filter_client = 0): bool
{
    if ($filter_client && (!$client || ($client['id'] ?? 0) !== $filter_client)) {
        return false;
    }
    if ($access !== null && (!$client || !in_array((int) ($client['id'] ?? 0), $access, true))) {
        return false;
    }
    return true;
}

/** comet_username => ['id'=>int,'name'=>string] from comet_client_map (raw names; the renderers escape). */
function comet_rpt_client_map($mysqli): array
{
    $out = [];
    $q = @mysqli_query($mysqli, "SELECT m.map_comet_username, c.client_id, c.client_name FROM comet_client_map m JOIN clients c ON m.map_client_id = c.client_id");
    while ($q && ($m = mysqli_fetch_assoc($q))) {
        $out[(string) $m['map_comet_username']] = ['id' => (int) $m['client_id'], 'name' => (string) $m['client_name']];
    }
    return $out;
}

// ── Time range ────────────────────────────────────────────────────────────────

function comet_rpt_range(string $key, int $now): array
{
    $map = ['24h' => [86400, 'Last 24 hours'], '7d' => [7 * 86400, 'Last 7 days'], '30d' => [30 * 86400, 'Last 30 days']];
    if (!isset($map[$key])) {
        $key = '7d';
    }
    return ['key' => $key, 'start' => $now - $map[$key][0], 'end' => $now, 'label' => $map[$key][1]];
}

// ── Cache (Redis if available, fails open; else per-request memo) ─────────────

function comet_rpt_cache(string $key, int $ttl, callable $fn): array
{
    static $memo = [];
    if ($key === '__reset') {   // tests
        $memo = [];
        return [];
    }
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    $redis = null;
    $rkey = null;
    if (function_exists('getRedisClient')) {
        try {
            $redis = getRedisClient();
            $rkey = (function_exists('rivetRedisKeyPrefix') ? rivetRedisKeyPrefix() : 'rivetit:') . 'cometrpt:' . $key;
            if ($redis) {
                $hit = $redis->get($rkey);
                if (is_string($hit) && ($d = json_decode($hit, true)) && is_array($d)) {
                    return $memo[$key] = $d;
                }
            }
        } catch (\Throwable $e) {
            $redis = null;
        }
    }
    $res = $fn();
    if (!empty($res['ok'])) {
        $memo[$key] = $res;
        if ($redis && $rkey) {
            try {
                $redis->setex($rkey, $ttl, json_encode($res));
            } catch (\Throwable $e) {
            }
        }
    }
    return $res;
}

// ── API wrappers ──────────────────────────────────────────────────────────────

/** Normalise one API answer to ['ok'=>bool,'data'=>array,'error'=>string]. null / non-array / {Status>=300,Message} are errors. */
function comet_rpt_call(callable $api, string $endpoint, array $params = []): array
{
    try {
        $r = $api($endpoint, $params);
    } catch (\Throwable $e) {
        return ['ok' => false, 'data' => [], 'error' => 'Request failed'];
    }
    if ($r === null) {
        $err = function_exists('comet_get_last_error') ? comet_get_last_error() : null;
        return ['ok' => false, 'data' => [], 'error' => comet_rpt_str($err ?: 'No answer from the Comet server', 300)];
    }
    if (!is_array($r)) {
        return ['ok' => false, 'data' => [], 'error' => 'Unexpected answer from the Comet server'];
    }
    if (isset($r['Status'], $r['Message']) && is_numeric($r['Status']) && (int) $r['Status'] >= 300) {
        return ['ok' => false, 'data' => [], 'error' => comet_rpt_str($r['Message'], 300)];
    }
    return ['ok' => true, 'data' => $r, 'error' => ''];
}

/** AdminGetJobsForDateRangeRequest: POST get-jobs-for-date-range {Start, End}. Projected to the fields the page uses (no secrets, no progress blobs). */
function comet_rpt_jobs(int $start, int $end, ?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    $start = (int) (floor($start / 60) * 60);   // stable cache key within a minute
    $end   = (int) (floor($end / 60) * 60);
    return comet_rpt_cache("jobs:$start:$end", COMET_RPT_CACHE_TTL, function () use ($api, $start, $end) {
        $r = comet_rpt_call($api, '/api/v1/admin/get-jobs-for-date-range', ['Start' => (string) $start, 'End' => (string) $end]);
        if (!$r['ok']) {
            return $r;
        }
        $raw = array_is_list($r['data']) ? $r['data'] : [];
        $truncated = count($raw) > COMET_RPT_MAX_RAW_JOBS;
        $jobs = [];
        foreach (array_slice($raw, 0, COMET_RPT_MAX_RAW_JOBS) as $j) {
            if ($p = comet_rpt_project_job($j)) {
                $jobs[] = $p;
            }
        }
        return ['ok' => true, 'data' => $jobs, 'error' => '', 'raw_truncated' => $truncated];
    });
}

/** AdminGetJobPropertiesRequest: POST get-job-properties {JobID}. Not cached (single row, scope-checked by the caller). */
function comet_rpt_job_properties(string $job_id, ?callable $api = null): array
{
    $r = comet_rpt_call($api ?? 'comet_api', '/api/v1/admin/get-job-properties', ['JobID' => $job_id]);
    if (!$r['ok']) {
        return $r;
    }
    $p = comet_rpt_project_job($r['data']);
    return $p ? ['ok' => true, 'data' => $p, 'error' => ''] : ['ok' => false, 'data' => [], 'error' => 'Job not found'];
}

/** AdminGetJobLogEntriesRequest: POST get-job-log-entries {JobID} (JSON entries; get-job-log returns plain text, which comet_api() cannot decode). */
function comet_rpt_job_log(string $job_id, ?callable $api = null): array
{
    $r = comet_rpt_call($api ?? 'comet_api', '/api/v1/admin/get-job-log-entries', ['JobID' => $job_id]);
    if (!$r['ok']) {
        return $r;
    }
    return ['ok' => true, 'data' => comet_rpt_log_prepare($r['data']), 'error' => ''];
}

/** AdminListUsersFullRequest: POST list-users-full, reduced to a safe slice (the raw answer holds password hashes, TOTP keys, storage keys: none of that is kept or cached). */
function comet_rpt_users(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('users', 120, function () use ($api) {
        $r = comet_rpt_call($api, '/api/v1/admin/list-users-full');
        if (!$r['ok']) {
            return $r;
        }
        $out = [];
        foreach ($r['data'] as $username => $u) {
            if (!is_array($u)) {
                continue;
            }
            $out[(string) $username] = comet_rpt_user_slice($u);
        }
        return ['ok' => true, 'data' => $out, 'error' => ''];
    });
}

/** AdminStorageListBucketsRequest (storage/list-buckets) projected to id => [org, size, created]; the read/write key is dropped. */
function comet_rpt_buckets(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('buckets', COMET_RPT_CACHE_TTL * 2, function () use ($api) {
        $r = comet_rpt_call($api, '/api/v1/admin/storage/list-buckets');
        if (!$r['ok']) {
            return $r;
        }
        $out = [];
        foreach ($r['data'] as $id => $b) {
            if (!is_array($b)) {
                continue;
            }
            $out[comet_rpt_str($id, 80)] = [
                'org'     => comet_rpt_str($b['OrganizationID'] ?? '', 80),
                'size'    => comet_rpt_int(comet_rpt_arr($b['Size'] ?? null)['Size'] ?? 0),
                'created' => comet_rpt_int($b['CreateTime'] ?? 0),
            ];
        }
        return ['ok' => true, 'data' => $out, 'error' => ''];
    });
}

/** AdminStorageFreeSpaceRequest (storage/free-space), no BucketID: the server's own storage. */
function comet_rpt_free_space(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('freespace', COMET_RPT_CACHE_TTL * 2, function () use ($api) {
        $r = comet_rpt_call($api, '/api/v1/admin/storage/free-space');
        if (!$r['ok']) {
            return $r;
        }
        $d = $r['data'];
        $pct = $d['UsedPercent'] ?? null;
        return ['ok' => true, 'error' => '', 'data' => [
            'unlimited'  => !empty($d['Unlimited']),
            'used_pct'   => is_numeric($pct) ? max(0.0, min(100.0, (float) $pct)) : null,
            'available'  => comet_rpt_int($d['AvailableBytes'] ?? 0),
        ]];
    });
}

/** AdminSquotaListAllRequest (squota/list-all): Entries map of shared storage quotas. */
function comet_rpt_quotas(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('quotas', COMET_RPT_CACHE_TTL * 2, function () use ($api) {
        $r = comet_rpt_call($api, '/api/v1/admin/squota/list-all');
        if (!$r['ok']) {
            return $r;
        }
        $out = [];
        foreach (comet_rpt_arr($r['data']['Entries'] ?? null) as $id => $q) {
            if (is_array($q)) {
                $out[] = ['id' => comet_rpt_str($id, 80), 'name' => comet_rpt_str($q['Description'] ?? '', 120), 'org' => comet_rpt_str($q['OrganizationID'] ?? '', 80), 'limit' => comet_rpt_int($q['LimitBytes'] ?? 0)];
            }
        }
        return ['ok' => true, 'data' => $out, 'error' => ''];
    });
}

/** AdminDispatcherListActiveRequest (dispatcher/list-active): live connections, projected (the client IP address is not kept). */
function comet_rpt_live(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('live', 30, function () use ($api) {
        $r = comet_rpt_call($api, '/api/v1/admin/dispatcher/list-active');
        if (!$r['ok']) {
            return $r;
        }
        $out = [];
        foreach ($r['data'] as $c) {
            if (is_array($c) && isset($c['DeviceID'])) {
                $out[comet_rpt_str($c['Username'] ?? '', 120) . "\0" . comet_rpt_str($c['DeviceID'], 80)] = [
                    'version'  => comet_rpt_str($c['ReportedVersion'] ?? '', 40),
                    'platform' => comet_rpt_str($c['ReportedPlatform'] ?? '', 40),
                    'since'    => comet_rpt_int($c['ConnectionTime'] ?? 0),
                ];
            }
        }
        return ['ok' => true, 'data' => $out, 'error' => ''];
    });
}

/** AdminPoliciesListRequest (policies/list): id => name. Failure is not fatal for the caller. */
function comet_rpt_policies(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('policies', 300, function () use ($api) {
        $r = comet_rpt_call($api, '/api/v1/admin/policies/list');
        if (!$r['ok']) {
            return $r;
        }
        $out = [];
        foreach ($r['data'] as $id => $name) {
            if (is_scalar($name)) {
                $out[comet_rpt_str($id, 80)] = comet_rpt_str($name, 120);
            }
        }
        return ['ok' => true, 'data' => $out, 'error' => ''];
    });
}

/** AdminConstellationStatusRequest + AdminConstellationLastReportRequest. 'enabled' is false when the server answers with an error (Constellation not licensed or not enabled). */
function comet_rpt_constellation(?callable $api = null): array
{
    $api = $api ?? 'comet_api';
    return comet_rpt_cache('constellation', COMET_RPT_CACHE_TTL * 2, function () use ($api) {
        $s = comet_rpt_call($api, '/api/v1/admin/constellation/status');
        if (!$s['ok']) {
            return ['ok' => true, 'error' => '', 'data' => ['enabled' => false, 'reason' => $s['error']]];
        }
        $d = $s['data'];
        $stats = comet_rpt_arr($d['Stats'] ?? null);
        $names = [];
        foreach (comet_rpt_arr($d['TargetNames'] ?? null) as $n) {
            if (is_scalar($n)) {
                $names[] = comet_rpt_str($n, 120);
            }
        }
        $out = [
            'enabled'          => true,
            'reason'           => '',
            'deletion_enabled' => !empty($d['DeletionEnabled']),
            'targets'          => count(comet_rpt_arr($d['Targets'] ?? null)),
            'target_names'     => array_slice($names, 0, 20),
            'last_check_start' => comet_rpt_int($stats['LastCheckStart'] ?? 0),
            'checks_started'   => comet_rpt_int($stats['TotalChecksStarted'] ?? 0),
            'buckets_deleted'  => comet_rpt_int($stats['TotalBucketsDeleted'] ?? 0),
            'checks_active'    => comet_rpt_int($stats['ChecksCurrentlyActive'] ?? 0),
            'report'           => null,
            'report_error'     => '',
        ];
        $rep = comet_rpt_call($api, '/api/v1/admin/constellation/last-report');
        if ($rep['ok']) {
            $rd = $rep['data'];
            $out['report'] = [
                'started'   => comet_rpt_int($rd['CheckStarted'] ?? 0),
                'completed' => comet_rpt_int($rd['CheckCompleted'] ?? 0),
                'usage'     => count(comet_rpt_arr($rd['Usage'] ?? null)),
            ];
        } else {
            $out['report_error'] = $rep['error'];
        }
        return ['ok' => true, 'error' => '', 'data' => $out];
    });
}

// ── Job projection, status groups, filtering ──────────────────────────────────

/** BackupJobDetail -> the fields the page uses. Null when not a job object. */
function comet_rpt_project_job($j): ?array
{
    if (!is_array($j) || $j === []) {
        return null;
    }
    $start = comet_rpt_int($j['StartTime'] ?? 0);
    $end   = comet_rpt_int($j['EndTime'] ?? 0);
    return [
        'guid'     => comet_rpt_str($j['GUID'] ?? '', 64),
        'username' => comet_rpt_str($j['Username'] ?? '', 120),
        'device'   => comet_rpt_str($j['DeviceID'] ?? '', 80),
        'class'    => comet_rpt_int($j['Classification'] ?? 0),
        'status'   => comet_rpt_int($j['Status'] ?? 0),
        'start'    => $start,
        'end'      => $end,
        'files'    => comet_rpt_int($j['TotalFiles'] ?? 0),
        'dirs'     => comet_rpt_int($j['TotalDirectories'] ?? 0),
        'size'     => comet_rpt_int($j['TotalSize'] ?? 0),
        'upload'   => comet_rpt_int($j['UploadSize'] ?? 0),
        'download' => comet_rpt_int($j['DownloadSize'] ?? 0),
        'version'  => comet_rpt_str($j['ClientVersion'] ?? '', 40),
        'error'    => comet_rpt_str($j['ErrorString'] ?? '', 300),
    ];
}

/** success | warning | failed | running | other */
function comet_rpt_status_group(int $s): string
{
    if (comet_is_success($s)) {
        return 'success';
    }
    if ($s === COMET_JOB_FAILED_WARNING) {
        return 'warning';
    }
    if (comet_is_failed($s)) {
        return 'failed';
    }
    if (comet_is_running($s)) {
        return 'running';
    }
    return 'other';
}

/** 4001 backup, 4002 restore, anything else other (matches comet_job_type()). */
function comet_rpt_type_key(int $c): string
{
    return $c === 4001 ? 'backup' : ($c === 4002 ? 'restore' : 'other');
}

/** Whitelist the GET filters of the Jobs tab. */
function comet_rpt_clean_filters(array $get, array $permitted_client_ids): array
{
    $status = (string) ($get['status'] ?? '');
    $type   = (string) ($get['type'] ?? '');
    $client = (int) ($get['client_id'] ?? 0);
    $device = (string) ($get['device'] ?? '');
    return [
        'range'     => in_array($get['range'] ?? '', ['24h', '7d', '30d'], true) ? (string) $get['range'] : '7d',
        'status'    => in_array($status, ['success', 'warning', 'failed', 'running'], true) ? $status : '',
        'type'      => in_array($type, ['backup', 'restore', 'other'], true) ? $type : '',
        'client_id' => in_array($client, $permitted_client_ids, true) ? $client : 0,
        'device'    => preg_match('/^[A-Za-z0-9._-]{1,80}$/', $device) ? $device : '',
    ];
}

/** Job ids are GUIDs; anything else is dropped before it reaches the API. */
function comet_rpt_clean_job_id($v): string
{
    $s = is_string($v) ? $v : '';
    return preg_match('/^[A-Za-z0-9-]{8,64}$/', $s) ? $s : '';
}

/**
 * Apply scope + filters to projected jobs. Returns rows (newest first, capped), the success-rate summary over ALL matching jobs (not just the
 * capped rows), the matching total and whether the view was truncated. Jobs of unmapped or non-permitted users are dropped for restricted users.
 */
function comet_rpt_filter_jobs(array $jobs, array $client_for, ?array $access, array $f, int $cap = COMET_RPT_MAX_ROWS): array
{
    $rows = [];
    $sum = ['total' => 0, 'success' => 0, 'warning' => 0, 'failed' => 0, 'running' => 0, 'other' => 0, 'bytes' => 0];
    foreach ($jobs as $j) {
        if (!is_array($j)) {
            continue;
        }
        $client = $client_for[(string) ($j['username'] ?? '')] ?? null;
        if (!comet_rpt_visible($client, $access, (int) ($f['client_id'] ?? 0))) {
            continue;
        }
        $g = comet_rpt_status_group((int) ($j['status'] ?? 0));
        if (($f['status'] ?? '') !== '' && $g !== $f['status']) {
            continue;
        }
        if (($f['type'] ?? '') !== '' && comet_rpt_type_key((int) ($j['class'] ?? 0)) !== $f['type']) {
            continue;
        }
        if (($f['device'] ?? '') !== '' && ($j['device'] ?? '') !== $f['device']) {
            continue;
        }
        $sum['total']++;
        $sum[$g]++;
        $sum['bytes'] += max(0, (int) ($j['upload'] ?? 0));
        $j['client'] = $client;
        $j['group'] = $g;
        $rows[] = $j;
    }
    usort($rows, fn($a, $b) => ($b['start'] ?? 0) <=> ($a['start'] ?? 0));
    $matched = count($rows);
    $sum['rate'] = comet_rpt_success_rate($sum['success'], $sum['warning'], $sum['failed']);
    return ['rows' => array_slice($rows, 0, max(0, $cap)), 'summary' => $sum, 'matched' => $matched, 'truncated' => $matched > $cap];
}

/** Share of finished jobs that succeeded, one decimal; null when nothing finished. A warning is not a success. */
function comet_rpt_success_rate(int $success, int $warning, int $failed): ?float
{
    $done = $success + $warning + $failed;
    return $done > 0 ? round($success * 100 / $done, 1) : null;
}

/** Distinct devices (id => label) and permitted clients for the filter dropdowns. */
function comet_rpt_filter_options(array $jobs, array $client_for, ?array $access, array $users): array
{
    $clients = [];
    foreach ($client_for as $u => $c) {
        if (comet_rpt_visible($c, $access)) {
            $clients[$c['id']] = $c['name'];
        }
    }
    asort($clients, SORT_NATURAL | SORT_FLAG_CASE);
    $devices = [];
    foreach ($jobs as $j) {
        $client = $client_for[(string) ($j['username'] ?? '')] ?? null;
        if (!is_array($j) || ($j['device'] ?? '') === '' || !comet_rpt_visible($client, $access)) {
            continue;
        }
        $devices[$j['device']] = comet_rpt_device_name($users, (string) $j['username'], (string) $j['device']);
        if (count($devices) >= 300) {
            break;
        }
    }
    asort($devices, SORT_NATURAL | SORT_FLAG_CASE);
    return ['clients' => $clients, 'devices' => $devices];
}

function comet_rpt_device_name(array $users, string $username, string $device_id): string
{
    $n = $users[$username]['devices'][$device_id]['name'] ?? '';
    return is_string($n) && $n !== '' ? $n : $device_id;
}

/**
 * Drill-down guard: a job may be shown only if its user maps to a client the viewer may see (unrestricted viewers also see unmapped users).
 * Returns the job row plus its client, or null. Same answer for "no such job" and "not allowed" so job ids cannot be probed.
 */
function comet_rpt_authorize_job(?array $job, array $client_for, ?array $access): ?array
{
    if (!$job) {
        return null;
    }
    $client = $client_for[(string) ($job['username'] ?? '')] ?? null;
    if (!comet_rpt_visible($client, $access)) {
        return null;
    }
    $job['client'] = $client;
    $job['group'] = comet_rpt_status_group((int) ($job['status'] ?? 0));
    return $job;
}

/** Log entries: warnings and errors first, capped by rows, line length and total bytes. Text is kept raw (untrusted); the renderer escapes. */
function comet_rpt_log_prepare(array $entries): array
{
    $rank = fn($sev) => in_array(strtoupper(substr((string) $sev, 0, 1)), ['E', 'W'], true) ? 0 : 1;
    $rows = [];
    foreach ($entries as $e) {
        if (!is_array($e)) {
            continue;
        }
        $msg = comet_rpt_str($e['Message'] ?? '', COMET_RPT_MAX_LOG_LINE);
        if ($msg === '') {
            continue;
        }
        $sev = strtoupper(substr(comet_rpt_str($e['Severity'] ?? '', 8), 0, 1));
        $rows[] = ['time' => comet_rpt_int($e['Time'] ?? 0), 'sev' => in_array($sev, ['E', 'W', 'I', 'D'], true) ? $sev : '?', 'msg' => $msg, 'r' => $rank($sev)];
    }
    $total = count($rows);
    usort($rows, fn($a, $b) => [$a['r'], $a['time']] <=> [$b['r'], $b['time']]);
    $out = [];
    $bytes = 0;
    foreach ($rows as $r) {
        $bytes += strlen($r['msg']);
        if (count($out) >= COMET_RPT_MAX_LOG_ROWS || $bytes > COMET_RPT_MAX_LOG_BYTES) {
            break;
        }
        unset($r['r']);
        $out[] = $r;
    }
    return ['entries' => $out, 'total' => $total, 'truncated' => $total > count($out)];
}

// ── Users slice, storage, devices ─────────────────────────────────────────────

/** UserProfileConfig -> only what the Storage and Devices tabs need. Secrets (PasswordHash, TOTPKey, keys on destinations) are never copied. */
function comet_rpt_user_slice(array $u): array
{
    $devices = [];
    foreach (comet_rpt_arr($u['Devices'] ?? null) as $id => $d) {
        if (is_array($d)) {
            $devices[comet_rpt_str($id, 80)] = ['name' => comet_rpt_str($d['FriendlyName'] ?? '', 120), 'version' => comet_rpt_str($d['ClientVersion'] ?? '', 40), 'registered' => comet_rpt_int($d['RegistrationTime'] ?? 0)];
        }
    }
    $owned = [];
    $items = 0;
    $policy_items = 0;
    foreach (comet_rpt_arr($u['Sources'] ?? null) as $s) {
        if (!is_array($s)) {
            continue;
        }
        $items++;
        if (comet_rpt_str($s['PolicySourceID'] ?? '', 80) !== '') {
            $policy_items++;
        }
        $owner = comet_rpt_str($s['OwnerDevice'] ?? '', 80);
        if ($owner !== '') {
            $owned[$owner] = ($owned[$owner] ?? 0) + 1;
        }
    }
    $dest = [];
    foreach (comet_rpt_arr($u['Destinations'] ?? null) as $d) {
        if (!is_array($d)) {
            continue;
        }
        $dest[] = [
            'bucket'  => comet_rpt_str($d['CometBucket'] ?? '', 80),
            'size'    => comet_rpt_int(comet_rpt_arr(comet_rpt_arr($d['Statistics'] ?? null)['ClientProvidedSize'] ?? null)['Size'] ?? 0),
            'limit'   => !empty($d['StorageLimitEnabled']) ? comet_rpt_int($d['StorageLimitBytes'] ?? 0) : 0,
        ];
    }
    return [
        'devices'      => $devices,
        'items'        => $items,
        'policy_items' => $policy_items,
        'owned'        => $owned,
        'dest'         => $dest,
        'policy_id'    => comet_rpt_str($u['PolicyID'] ?? '', 80),
        'suspended'    => !empty($u['IsSuspended']),
        'quota'        => !empty($u['AllProtectedItemsQuotaEnabled']) ? comet_rpt_int($u['AllProtectedItemsQuotaBytes'] ?? 0) : 0,
        'max_devices'  => comet_rpt_int($u['MaxDevices'] ?? $u['MaximumDevices'] ?? 0),
    ];
}

/**
 * Per-user storage usage for the visible users. Usage = sum over the user's destinations of the Comet bucket size when the destination
 * is a known bucket, else the size the client reported. Returns rows sorted by $sort (usage|name|pct|client), capped.
 */
function comet_rpt_user_usage(array $users, array $buckets, array $client_for, ?array $access, string $sort = 'usage', int $cap = COMET_RPT_MAX_ROWS): array
{
    $rows = [];
    foreach ($users as $username => $u) {
        $client = $client_for[(string) $username] ?? null;
        if (!comet_rpt_visible($client, $access)) {
            continue;
        }
        $used = 0;
        $limit = 0;
        foreach (comet_rpt_arr($u['dest'] ?? null) as $d) {
            $b = $buckets[$d['bucket'] ?? ''] ?? null;
            $used += $b ? (int) $b['size'] : (int) ($d['size'] ?? 0);
            $limit += (int) ($d['limit'] ?? 0);
        }
        $quota = (int) ($u['quota'] ?? 0);
        $cap_bytes = $quota > 0 ? $quota : $limit;
        $rows[] = [
            'username' => (string) $username,
            'client'   => $client,
            'used'     => $used,
            'quota'    => $cap_bytes,
            'pct'      => $cap_bytes > 0 ? round($used * 100 / $cap_bytes, 1) : null,
            'devices'  => count(comet_rpt_arr($u['devices'] ?? null)),
            'suspended' => !empty($u['suspended']),
        ];
    }
    $cmp = match ($sort) {
        'name'   => fn($a, $b) => strcasecmp($a['username'], $b['username']),
        'client' => fn($a, $b) => strcasecmp($a['client']['name'] ?? "\u{10FFFF}", $b['client']['name'] ?? "\u{10FFFF}") ?: strcasecmp($a['username'], $b['username']),
        'pct'    => fn($a, $b) => ($b['pct'] ?? -1) <=> ($a['pct'] ?? -1),
        default  => fn($a, $b) => $b['used'] <=> $a['used'],
    };
    usort($rows, $cmp);
    return ['rows' => array_slice($rows, 0, $cap), 'total' => count($rows), 'truncated' => count($rows) > $cap, 'used' => array_sum(array_column($rows, 'used'))];
}

function comet_rpt_clean_sort($v): string
{
    return in_array($v, ['usage', 'name', 'pct', 'client'], true) ? (string) $v : 'usage';
}

/** ok | warn | crit | unknown for the server's free space. Unlimited storage never alarms. */
function comet_rpt_space_flag(array $fs): string
{
    if (!empty($fs['unlimited'])) {
        return 'ok';
    }
    $p = $fs['used_pct'] ?? null;
    if ($p === null) {
        return 'unknown';
    }
    return $p >= 95 ? 'crit' : ($p >= 85 ? 'warn' : 'ok');
}

/** Newest job start per user+device from projected jobs. */
function comet_rpt_last_job_by_device(array $jobs): array
{
    $last = [];
    foreach ($jobs as $j) {
        if (!is_array($j) || ($j['device'] ?? '') === '' || ($j['class'] ?? 0) !== 4001) {
            continue;
        }
        $k = ($j['username'] ?? '') . "\0" . $j['device'];
        if (!isset($last[$k]) || ($j['start'] ?? 0) > $last[$k]['start']) {
            $last[$k] = ['start' => (int) ($j['start'] ?? 0), 'status' => (int) ($j['status'] ?? 0)];
        }
    }
    return $last;
}

/**
 * Device rows for the Devices tab. state: gap (no protected items), stale (has items, no backup job in the window), ok.
 * $live: from comet_rpt_live() or null when that call failed (online then shows as unknown).
 */
function comet_rpt_devices(array $users, ?array $live, ?array $last_jobs, array $client_for, ?array $access, array $policies, int $now, int $stale_after = 7 * 86400, int $cap = COMET_RPT_MAX_ROWS): array
{
    $rows = [];
    foreach ($users as $username => $u) {
        $client = $client_for[(string) $username] ?? null;
        if (!comet_rpt_visible($client, $access)) {
            continue;
        }
        foreach (comet_rpt_arr($u['devices'] ?? null) as $id => $d) {
            $key = $username . "\0" . $id;
            $conn = $live[$key] ?? null;
            $last = $last_jobs[$key]['start'] ?? 0;   // $last_jobs null = job history unavailable: never claim "stale"
            $owned = (int) ($u['owned'][$id] ?? 0);
            $state = $owned === 0 ? 'gap' : ($last_jobs === null || ($last > 0 && $now - $last <= $stale_after) ? 'ok' : 'stale');
            $pid = (string) ($u['policy_id'] ?? '');
            $rows[] = [
                'username'  => (string) $username,
                'client'    => $client,
                'device_id' => (string) $id,
                'name'      => ($d['name'] ?? '') !== '' ? $d['name'] : (string) $id,
                'online'    => $live === null ? null : $conn !== null,
                'version'   => $conn['version'] ?? ($d['version'] ?? ''),
                'platform'  => $conn['platform'] ?? '',
                'since'     => (int) ($conn['since'] ?? 0),
                'last_job'  => $last,
                'items'     => $owned,
                'policy'    => $pid === '' ? ($u['policy_items'] ?? 0 ? 'Policy items' : '') : ($policies[$pid] ?? $pid),
                'no_policy' => $pid === '' && (int) ($u['policy_items'] ?? 0) === 0,
                'state'     => $state,
            ];
        }
    }
    $rank = ['gap' => 0, 'stale' => 1, 'ok' => 2];
    usort($rows, fn($a, $b) => ($rank[$a['state']] <=> $rank[$b['state']]) ?: strcasecmp($a['name'], $b['name']));
    $counts = ['total' => count($rows), 'gap' => 0, 'stale' => 0, 'online' => 0];
    foreach ($rows as $r) {
        if ($r['state'] !== 'ok') {
            $counts[$r['state']]++;
        }
        if ($r['online']) {
            $counts['online']++;
        }
    }
    return ['rows' => array_slice($rows, 0, $cap), 'counts' => $counts, 'truncated' => count($rows) > $cap];
}
