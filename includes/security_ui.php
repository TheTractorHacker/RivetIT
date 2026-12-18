<?php
/*
 * Security module pages (RivetCore rc.86): the shared pieces. Every read and every write goes through RivetCore's technician API as the signed-in user
 * (rivetRmmAutoApi), which applies the switch, device view, department scope and the Security ability in that order, so a page never decides access itself.
 * Secrets are write-only: a page shows "set" and a Replace box, never a value.
 */

require_once __DIR__ . '/rmm_automation.php';
require_once __DIR__ . '/rmm_log_ui.php';   // rivetRmmLogClients: the departments the user may see

/**
 * The first thing a Security page does (after inc_all.php and enforceUserPermission('module_rmm')): module and switch on, the user may view devices. Returns the page
 * context or null after printing the notice (the caller then closes the shell and returns).
 *
 * @return array{uid:int,name:string,csrf:string,perm:array<string,bool>,mysqli:\mysqli}|null
 */
function rivetSecPage(\mysqli $mysqli, int $userId, string $userName, string $feature): ?array
{
    return rivetRmmAutoPage($mysqli, $feature, $userId, $userName);
}

/**
 * One call into Core's Security routes, safe to render from: a database without the Security migrations answers as a plain sentence, never an exception.
 *
 * @param list<string|int> $segments
 * @param array<string,string> $query
 * @param array<string,mixed>|null $body
 * @return array{status:int,ok:bool,data:array<string,mixed>,error:string,code:string}
 */
function rivetSecApi(array $ctx, string $method, array $segments, array $query = [], ?array $body = null): array
{
    try {
        return rivetRmmAutoApi($ctx['mysqli'], $ctx['uid'], $ctx['name'], $method, $segments, $query, $body);
    } catch (\Throwable $e) {
        error_log('Security call failed: ' . get_class($e) . ': ' . $e->getMessage());

        return ['status' => 503, 'ok' => false, 'data' => [], 'error' => 'Security data is not available. Run Update Database (the Security tables come from RivetCore migrations 0066 to 0072).', 'code' => 'unavailable'];
    }
}

/** True when the user holds the super admin approval role (the only role that may change the networks a Wazuh manager may live in). */
function rivetSecIsSuperAdmin(\mysqli $mysqli, int $userId): bool
{
    return (new \ITFlow\Core\Adapter\Security\SecurityRoles(rivetCoreDb($mysqli)))->roleOf($userId, 0) === 'super_admin';
}

/**
 * The department this page is about: the one in the query when the user may see it, else the first visible department.
 *
 * @return array{id:int,clients:array<int,string>} id 0 = all departments (unless `$requireOne`)
 */
function rivetSecClient(array $ctx, array $get, bool $requireOne = false): array
{
    $clients = rivetRmmLogClients($ctx['mysqli'], $ctx['uid']);
    $want = isset($get['client_id']) && is_string($get['client_id']) && ctype_digit($get['client_id']) ? (int) $get['client_id'] : 0;
    $id = isset($clients[$want]) ? $want : 0;   // 0 = all departments: the pages open with company-wide data, the picker only narrows them
    if ($id === 0 && $requireOne && $clients !== []) {
        $id = (int) array_key_first($clients);   // Configuration management is per department: it needs one
    }

    return ['id' => $id, 'clients' => $clients];
}

/** The optional department filter for the page header (a GET form back to the same page); "All departments" is the default. One department shows as a plain label. */
function rivetSecClientPicker(string $page, array $clients, int $selected, bool $withAll = true, string $allLabel = 'All departments'): string
{
    if (count($clients) < 2) {
        return $clients === [] ? '' : '<span class="secx-dept secx-dept-fixed" title="Department"><i class="fas fa-building text-secondary" aria-hidden="true"></i>' . rmmH((string) reset($clients)) . '</span>';
    }
    $o = '<form method="get" action="' . rmmH($page) . '" class="secx-dept"><label for="sec-client" class="visually-hidden">Department</label><i class="fas fa-building text-secondary" aria-hidden="true"></i>'
        . '<select id="sec-client" name="client_id" class="form-select form-select-sm" data-sec-autosubmit>'
        . ($withAll ? '<option value="0"' . ($selected === 0 ? ' selected' : '') . '>' . rmmH($allLabel) . '</option>' : '');
    foreach ($clients as $id => $name) {
        $o .= '<option value="' . (int) $id . '"' . ($id === $selected ? ' selected' : '') . '>' . rmmH($name) . '</option>';
    }

    return $o . '</select><noscript><button class="btn btn-sm btn-outline-secondary">Show</button></noscript></form>'
        . '<script nonce="' . rmmH($GLOBALS['csp_nonce'] ?? '') . '">document.querySelectorAll("[data-sec-autosubmit]").forEach(function(s){s.addEventListener("change",function(){s.form.submit();});});</script>';
}

/**
 * The departments a page reads: the one picked in the filter, else every department the user may see (the company-wide view). Core's Security routes take one
 * department per call, so the company-wide pages ask once per department and merge.
 *
 * @return list<int>
 */
function rivetSecScopeIds(array $ctx, int $clientId): array
{
    return $clientId > 0 ? [$clientId] : array_slice(array_keys(rivetRmmLogClients($ctx['mysqli'], $ctx['uid'])), 0, 200);
}

/** The department name under a computer name, only in the company-wide view (where the department is not obvious). */
function rivetSecDeptNote(int $viewClientId, array $clients, int $clientId): string
{
    return $viewClientId === 0 && isset($clients[$clientId]) ? '<div class="small text-muted">' . rmmH($clients[$clientId]) . '</div>' : '';
}

/** When Core's scheduled ClamAV status pass last ran (security_job_run slot `clamav_status`, every 15 minutes while the ClamAV switch is on), or null when it never has. */
function rivetSecLastStatusPass(\mysqli $mysqli): ?string
{
    try {
        $r = mysqli_query($mysqli, "SELECT last_run_at FROM security_job_run WHERE name = 'clamav_status' LIMIT 1");
        $row = $r ? mysqli_fetch_assoc($r) : null;

        return $row && (string) $row['last_run_at'] !== '' ? (string) $row['last_run_at'] : null;
    } catch (\Throwable) {
        return null;
    }
}

/** One chip of the status strip. */
function rivetSecChip(string $icon, string $label, string $valueHtml, string $sub = '', string $href = ''): string
{
    $in = '<i class="fas ' . rmmH($icon) . '" aria-hidden="true"></i><div class="min-w-0"><div class="secx-chip-l">' . rmmH($label) . '</div><div class="secx-chip-v">' . $valueHtml . '</div>'
        . ($sub !== '' ? '<div class="secx-chip-s" title="' . rmmH($sub) . '">' . rmmH($sub) . '</div>' : '') . '</div>';

    return $href !== '' ? '<a class="secx-chip" href="' . rmmH($href) . '">' . $in . '</a>' : '<div class="secx-chip">' . $in . '</div>';
}

/**
 * The status strip every operational Security page shows under its header: Wazuh connection and health, ClamAV coverage, open findings. One read of Core's overview
 * (what the tools last reported; no provider is called), for the department in the filter or for all of them.
 */
function rivetSecSummary(array $ctx, int $clientId): string
{
    $r = rivetSecApi($ctx, 'GET', ['security'], $clientId > 0 ? ['client_id' => (string) $clientId] : []);
    if (!$r['ok']) {
        return '';
    }
    $d = $r['data'];
    $providers = is_array($d['providers'] ?? null) ? $d['providers'] : [];
    $cov = is_array($d['coverage'] ?? null) ? $d['coverage'] : [];
    $fin = is_array($d['findings'] ?? null) ? $d['findings'] : [];
    $sev = is_array($fin['by_severity'] ?? null) ? $fin['by_severity'] : [];
    $admin = !empty($GLOBALS['session_is_admin']);
    $wz = null;
    $rank = ['down' => 3, 'degraded' => 2, 'unknown' => 1, 'ok' => 0];
    foreach ($providers as $p) {
        if (($p['provider'] ?? '') === 'wazuh' && ($wz === null || ($rank[(string) ($p['status'] ?? 'unknown')] ?? 1) > ($rank[(string) ($wz['status'] ?? 'unknown')] ?? 1))) {
            $wz = $p;
        }
    }
    $conn = $admin ? '/admin/settings_security_connections.php' : '';
    $chips = $wz === null
        ? rivetSecChip('fa-shield-alt', 'Wazuh', rivetRmmUiPill('off', 'Not connected'), $admin ? 'Set it up under Security connections' : 'An administrator sets it up', $conn)
        : rivetSecChip('fa-shield-alt', 'Wazuh', rivetSecHealthPill((string) ($wz['status'] ?? 'unknown')), (string) ($wz['message'] ?? ''), $conn);
    $total = (int) ($cov['devices_total'] ?? 0);
    $clam = (int) (is_array($cov['by_provider'] ?? null) ? ($cov['by_provider']['clamav'] ?? 0) : 0);
    $chips .= rivetSecChip('fa-virus-slash', 'ClamAV', $total === 0 ? rivetRmmUiPill('off', 'No computers') : ($clam === 0 ? rivetRmmUiPill('warn', 'Never checked') : '<span>' . $clam . ' of ' . $total . '</span>'),
        $total === 0 ? '' : (($pass = rivetSecLastStatusPass($ctx['mysqli'])) !== null ? 'Last automatic check ' . strip_tags(rivetRmmAutoUtc($pass)) : ($clam < $total ? 'Use Check all computers on the ClamAV page' : 'computers have reported')), '/agent/security_clamav.php' . ($clientId > 0 ? '?client_id=' . $clientId : ''));
    $crit = (int) ($sev['critical'] ?? 0);
    $chips .= rivetSecChip('fa-clipboard-list', 'Open findings', '<span>' . (int) ($fin['open_total'] ?? 0) . '</span>' . ($crit > 0 ? rivetRmmUiPill('crit', $crit . ' critical', 'rmmx-pill-sev-critical') : ''), '', '/agent/security_findings.php?status=open' . ($clientId > 0 ? '&client_id=' . $clientId : ''));

    return '<div class="secx-strip">' . $chips . '</div>';
}

/** A Security page header: the shared header plus the status strip. */
function rivetSecHead(array $ctx, string $icon, string $title, string $intro = '', string $actionsHtml = ''): string
{
    $cid = isset($_GET['client_id']) && is_string($_GET['client_id']) && ctype_digit($_GET['client_id']) ? (int) $_GET['client_id'] : 0;

    return rmmxHead($icon, $title, $intro, $actionsHtml) . rivetSecSummary($ctx, $cid);
}

/**
 * The status strip of the Configuration pages: profiles, revisions waiting for approval, deployments in flight, computers that drifted. Four small reads of Core, for the department in view.
 */
function rivetSecCfgSummary(array $ctx, int $clientId): string
{
    if ($clientId < 1) {
        return '';
    }
    $q = ['client_id' => (string) $clientId];
    $n = static fn (array $r, string $k = 'items'): int => $r['ok'] && is_array($r['data'][$k] ?? null) ? count($r['data'][$k]) : 0;
    $profiles = $n(rivetSecApi($ctx, 'GET', ['security_config', 'profiles'], $q + ['limit' => '100']));
    $pending = $n(rivetSecApi($ctx, 'GET', ['security_config', 'revisions'], $q + ['approval' => 'pending', 'limit' => '100']));
    $dep = rivetSecApi($ctx, 'GET', ['security_config', 'deployments'], $q + ['limit' => '50']);
    $active = 0;
    foreach ($dep['ok'] && is_array($dep['data']['items'] ?? null) ? $dep['data']['items'] : [] as $x) {
        if (!in_array((string) ($x['state'] ?? ''), ['successful', 'failed', 'rolled_back', 'canceled', 'draft', 'offline'], true)) {
            ++$active;
        }
    }
    $drift = $n(rivetSecApi($ctx, 'GET', ['security_config', 'drift'], $q + ['status' => 'open']));
    $base = '/admin/config_';

    return '<div class="secx-strip secx-cfg-strip">'
        . rivetSecChip('fa-sliders-h', 'Profiles', '<span>' . $profiles . '</span>', '', $base . 'profiles.php?client_id=' . $clientId)
        . rivetSecChip('fa-check-double', 'Waiting for approval', '<span>' . $pending . '</span>' . ($pending > 0 ? rivetRmmUiPill('warn', 'Needs a decision') : ''), '', $base . 'approvals.php?client_id=' . $clientId)
        . rivetSecChip('fa-rocket', 'Deployments in progress', '<span>' . $active . '</span>', '', $base . 'deployments.php?client_id=' . $clientId)
        . rivetSecChip('fa-exchange-alt', 'Computers drifted', '<span>' . $drift . '</span>' . ($drift > 0 ? rivetRmmUiPill('warn', 'Review') : ''), '', $base . 'drift.php?client_id=' . $clientId)
        . '</div>';
}

/** An empty state inside its own card, so the page keeps the same shape with or without data. */
function rivetSecEmpty(string $icon, string $title, string $text = '', string $actionsHtml = ''): string
{
    return '<div class="card secx-empty">' . rmmxEmpty($icon, $title, $text, $actionsHtml) . '</div>';
}

/** Health status as an icon-and-word pill. */
function rivetSecHealthPill(string $status): string
{
    return match ($status) {
        'ok' => rivetRmmUiPill('ok', 'Healthy'),
        'degraded' => rivetRmmUiPill('warn', 'Degraded'),
        'down' => rivetRmmUiPill('crit', 'Down'),
        default => rivetRmmUiPill('off', 'Unknown'),
    };
}

/**
 * The company-wide Wazuh connection (RivetCore rc.88; one connection serves the whole company, there is no per-department connection in RivetIT).
 *
 * @return array{error:string,schema:array<string,array<string,mixed>>,integration:?array<string,mixed>,super:bool,ready:bool,note:string}
 */
function rivetSecWazuhView(array $ctx): array
{
    $vm = ['error' => '', 'schema' => [], 'integration' => null, 'super' => rivetSecIsSuperAdmin($ctx['mysqli'], $ctx['uid']), 'ready' => false, 'note' => ''];
    $provider = null;
    try {
        $provider = rivetRmmModule($ctx['mysqli'])->securityProviders()->get('wazuh');
    } catch (\Throwable $e) {
        error_log('Wazuh provider unavailable: ' . get_class($e));
    }
    if ($provider === null) {
        $vm['note'] = \ITFlow\Core\Adapter\Security\SecurityEnvelope::available()
            ? 'The Wazuh provider is not available right now.'
            : 'Connections are stored sealed, and this install has no encryption key file yet, so Wazuh cannot be connected. An administrator creates the key file under Administration > Security > Encryption keys.';

        return $vm;
    }
    $vm['ready'] = true;
    $vm['schema'] = $provider->configSchema();
    $r = rivetSecApi($ctx, 'GET', ['security_integrations', 'wazuh'], ['scope' => 'global']);
    if ($r['ok']) {
        $vm['integration'] = $r['data'];
    } elseif ($r['status'] !== 404) {
        $vm['error'] = $r['error'] !== '' ? $r['error'] : 'Could not read the connection.';
    }

    return $vm;
}

/**
 * The live state of the connection for the status card: the worst Wazuh health Core has stored, and how many computers are matched to agents. Reads what was last stored; the
 * Test connection button is the one that asks the manager now.
 *
 * @return array{health:?array<string,mixed>,matched:int,total:int}
 */
function rivetSecWazuhLive(array $ctx): array
{
    $out = ['health' => null, 'matched' => 0, 'total' => 0];
    $r = rivetSecApi($ctx, 'GET', ['security']);
    if (!$r['ok']) {
        return $out;
    }
    $rank = ['down' => 3, 'degraded' => 2, 'unknown' => 1, 'ok' => 0];
    foreach (is_array($r['data']['providers'] ?? null) ? $r['data']['providers'] : [] as $p) {
        if (($p['provider'] ?? '') === 'wazuh' && ($out['health'] === null || ($rank[(string) ($p['status'] ?? 'unknown')] ?? 1) > ($rank[(string) ($out['health']['status'] ?? 'unknown')] ?? 1))) {
            $out['health'] = $p;
        }
    }
    $cov = is_array($r['data']['coverage'] ?? null) ? $r['data']['coverage'] : [];
    $out['total'] = (int) ($cov['devices_total'] ?? 0);
    $out['matched'] = (int) (is_array($cov['by_provider'] ?? null) ? ($cov['by_provider']['wazuh'] ?? 0) : 0);

    return $out;
}

/**
 * The Wazuh connection. `$editable` is the Administration page (admin/settings_security_connections.php), where the one company-wide connection is configured (super administrator
 * only) and agents are linked to computers; on the Security > Wazuh tab it is a read-only status with a link there for administrators.
 */
function rivetSecWazuhPage(array $vm, array $ctx, bool $editable = false): string
{
    $o = rmmxHead('shield-alt', $editable ? 'Security connections' : 'Wazuh', 'One Wazuh manager serves the whole company. Rivet reads its health, agents and findings, and changes nothing on the manager except groups (administrators only). Agents are matched to computers by host name.');
    if ($vm['note'] !== '') {
        return $o . '<div class="alert alert-warning" role="alert">' . rmmH($vm['note']) . '</div>';
    }
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    $cur = $vm['integration'];
    $live = $cur === null ? ['health' => null, 'matched' => 0, 'total' => 0] : rivetSecWazuhLive($ctx);
    $h = $live['health'];
    $mgr = $cur === null ? '' : rmmH((string) ($cur['settings']['manager_url'] ?? ''));
    $enabled = $cur !== null && !empty($cur['enabled']);
    $statusPill = $cur === null ? rivetRmmUiPill('off', 'Not connected') : (!$enabled ? rivetRmmUiPill('warn', 'Switched off') : ($h === null ? rivetRmmUiPill('off', 'Not checked yet') : rivetSecHealthPill((string) ($h['status'] ?? 'unknown'))));
    $return = '/admin/settings_security_connections.php';
    $canWrite = $vm['super'];

    // ---- Status card: what is connected right now and the two buttons that check it.
    $o .= '<div class="card mb-3"><div class="card-header d-flex align-items-center flex-wrap" style="gap:.5rem"><h4 class="card-title mb-0 me-auto"><i class="fas fa-heartbeat text-secondary me-2" aria-hidden="true"></i>Connection status</h4>'
        . ($editable && $canWrite && $cur !== null ? rivetRmmAutoActionForm('security', 'test_integration', ['provider' => 'wazuh', 'scope' => 'global'], $ctx['csrf'], $return, '<i class="fas fa-plug me-1" aria-hidden="true"></i>Test connection', 'btn btn-sm btn-outline-primary', '', 'Asks the manager for its health now') : '')
        . '</div><div class="card-body">';
    if ($cur === null) {
        $o .= rmmxEmpty('plug', 'Wazuh is not connected', $editable ? ($canWrite ? 'Fill in the steps below. Rivet needs the manager API address and an API user; the indexer is optional.' : 'A super administrator sets up the connection.') : 'An administrator sets it up under Administration > Settings > Security connections.',
            !$editable && !empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_security_connections.php">Set up the connection</a>' : '');
    } else {
        $o .= '<dl class="secx-live mb-0"><div><dt>Status</dt><dd>' . $statusPill . '</dd></div><div><dt>Manager</dt><dd><code>' . $mgr . '</code></dd></div>'
            . '<div><dt>Last check</dt><dd>' . ($h !== null && !empty($h['checked_at']) ? rmmxWhen($h['checked_at']) : '<span class="text-muted">never</span>') . '</dd></div>'
            . '<div><dt>Computers matched</dt><dd>' . $live['matched'] . ' of ' . $live['total'] . '</dd></div>'
            . ($h !== null && (string) ($h['message'] ?? '') !== '' ? '<div style="grid-column:1/-1"><dt>Message</dt><dd class="fw-normal">' . rmmH((string) $h['message']) . '</dd></div>' : '') . '</dl>'
            . (!$editable && !empty($GLOBALS['session_is_admin']) ? '<p class="mt-3 mb-0"><a class="btn btn-sm btn-outline-primary" href="/admin/settings_security_connections.php"><i class="fas fa-cog me-1" aria-hidden="true"></i>Change the connection</a></p>' : '');
    }
    $o .= '</div></div>';
    if (!$editable) {
        return $o;
    }
    if (!$canWrite) {
        return $o . '<p class="text-muted small">Only a super administrator can change the connection.</p>';
    }

    // ---- The form, as four steps.
    $settings = is_array($cur['settings'] ?? null) ? $cur['settings'] : [];
    $secretNames = is_array($cur['secret_names'] ?? null) ? $cur['secret_names'] : [];
    $help = [
        'manager_url' => 'The Wazuh server API, for example https://wazuh.example.local:55000.',
        'api_user' => 'A Wazuh API user with read access. Rivet only reads, except for groups.',
        'api_password' => 'Stored sealed. Never shown again; leave empty to keep the stored one.',
        'indexer_url' => 'Optional. Needed for findings (vulnerabilities, configuration checks, file changes). Without it only health and agents show.',
        'indexer_user' => 'Read access to the Wazuh state indices.',
        'indexer_password' => 'Stored sealed.',
        'dashboard_url' => 'Optional. Lets each finding link to the Wazuh dashboard.',
        'dashboard_link_template' => 'Optional. Use {agent_id} and {kind} where they belong in the link.',
        'ca_pem' => 'Only for a manager with its own certificate authority. Empty uses the system store; certificates are always verified.',
        'allowed_networks' => 'The network the manager lives in, for example 10.0.0.0/8. An internal manager is refused unless its address is inside one of these. Loopback, link-local and cloud-metadata addresses are never allowed.',
    ];
    $field = static function (string $name) use ($vm, $settings, $secretNames, $cur, $help): string {
        $f = $vm['schema'][$name] ?? null;
        if ($f === null) {
            return '';
        }
        $id = 'sec_f_' . $name;
        $req = !empty($f['required']) && $cur === null ? ' required' : '';
        $o = '<div class="' . ($name === 'ca_pem' || $name === 'allowed_networks' ? 'col-md-6' : 'col-md-6') . '"><label class="form-label" for="' . rmmH($id) . '">' . rmmH((string) ($f['label'] ?? $name)) . (!empty($f['required']) ? ' <span class="text-danger" aria-hidden="true">*</span>' : '') . '</label>';
        if (!empty($f['secret'])) {
            $isSet = in_array($name, $secretNames, true);
            $o .= '<input type="password" class="form-control" id="' . rmmH($id) . '" name="secret_' . rmmH($name) . '" autocomplete="new-password" maxlength="1024"' . ($isSet ? '' : $req) . ' placeholder="' . ($isSet ? 'Set. Leave empty to keep it.' : 'Not set') . '" aria-describedby="' . rmmH($id) . '_h">';
            if ($isSet) {
                $o .= '<div class="form-check mt-1"><input type="checkbox" class="form-check-input" id="' . rmmH($id) . '_clear" name="clear_' . rmmH($name) . '" value="1"><label class="form-check-label small" for="' . rmmH($id) . '_clear">Remove the stored value</label></div>';
            }
        } elseif (($f['type'] ?? 'string') === 'list') {
            $val = implode("\n", array_map('strval', is_array($settings[$name] ?? null) ? $settings[$name] : []));
            $o .= '<textarea class="form-control" rows="3" id="' . rmmH($id) . '" name="' . rmmH($name) . '" placeholder="10.0.0.0/24" aria-describedby="' . rmmH($id) . '_h">' . rmmH($val) . '</textarea>';
        } elseif ($name === 'ca_pem') {
            $o .= '<textarea class="form-control font-monospace" rows="3" id="' . rmmH($id) . '" name="' . rmmH($name) . '" placeholder="-----BEGIN CERTIFICATE-----" aria-describedby="' . rmmH($id) . '_h">' . rmmH((string) ($settings[$name] ?? '')) . '</textarea>';
        } else {
            $o .= '<input type="text" class="form-control" id="' . rmmH($id) . '" name="' . rmmH($name) . '" value="' . rmmH((string) ($settings[$name] ?? '')) . '" maxlength="2048"' . $req . ' aria-describedby="' . rmmH($id) . '_h">';
        }

        return $o . '<div class="form-text" id="' . rmmH($id) . '_h">' . rmmH($help[$name] ?? '') . ($name === 'allowed_networks' ? ' One per line.' : '') . '</div></div>';
    };
    $step = static function (int $n, string $title, string $desc, array $names) use ($field): string {
        $fields = '';
        foreach ($names as $nm) {
            $fields .= $field($nm);
        }

        return '<div class="card mb-3"><div class="card-body"><div class="secx-step"><div class="secx-step-n" aria-hidden="true">' . $n . '</div><div class="secx-step-b"><h5 class="secx-step-h">' . rmmH($title) . '</h5><p class="secx-step-d">' . rmmH($desc) . '</p><div class="row g-3">' . $fields . '</div></div></div></div></div>';
    };
    $o .= '<form method="post" action="/agent/post/security.php" autocomplete="off" class="secx-form">' . rivetRmmAutoHidden($ctx['csrf'], $return)
        . '<input type="hidden" name="action" value="save_integration"><input type="hidden" name="provider" value="wazuh"><input type="hidden" name="scope" value="global">'
        . $step(1, 'Manager API', 'How Rivet reaches the Wazuh manager.', ['manager_url', 'api_user', 'api_password'])
        . $step(2, 'Indexer (optional)', 'Findings come from the Wazuh indexer. Skip this step to see only health and agents.', ['indexer_url', 'indexer_user', 'indexer_password'])
        . $step(3, 'Network and certificate', 'Which networks the manager may be in, and how its certificate is trusted.', ['allowed_networks', 'ca_pem'])
        . $step(4, 'Dashboard links (optional)', 'So a finding can open the Wazuh dashboard.', ['dashboard_url', 'dashboard_link_template'])
        . '<div class="card mb-3"><div class="card-body"><div class="form-check form-switch mb-0"><input type="checkbox" class="form-check-input" id="sec_enabled" name="enabled" value="1"' . ($cur === null || $enabled ? ' checked' : '') . '><label class="form-check-label" for="sec_enabled">Connection enabled</label><div class="form-text">Switched off, Rivet stops reading Wazuh for every department; stored settings stay.</div></div></div></div>'
        . '<div class="secx-actionbar"><button type="submit" class="btn btn-primary"><i class="fas fa-save me-1" aria-hidden="true"></i>' . ($cur === null ? 'Connect' : 'Save changes') . '</button><span class="text-muted small">Then use Test connection above.</span>'
        . ($cur !== null ? '<span class="ms-auto">' . rivetRmmAutoActionForm('security', 'delete_integration', ['provider' => 'wazuh', 'scope' => 'global'], $ctx['csrf'], $return, '<i class="fas fa-trash me-1" aria-hidden="true"></i>Remove connection', 'btn btn-outline-danger', 'Remove the Wazuh connection? Stored passwords are deleted and Wazuh stops being read for every department. Linked agents and findings stay.') . '</span>' : '')
        . '</div></form>' . ($cur !== null ? rivetRmmAutoConfirmModal() : '');
    if ($cur !== null && $enabled) {
        $o .= '<div class="card mt-3"><div class="card-body"><div class="secx-step"><div class="secx-step-n" aria-hidden="true">5</div><div class="secx-step-b"><h5 class="secx-step-h">Match computers</h5><p class="secx-step-d">Wazuh agents are matched to RivetIT computers by host name across the whole company. A host name that fits computers of two departments is listed for review and never linked; an agent with no computer of that name is listed and never creates one. This also runs by itself every 15 minutes.</p>'
            . rivetRmmAutoActionForm('security', 'wazuh_sync', ['client_id' => 0], $ctx['csrf'], $return, '<i class="fas fa-link me-1" aria-hidden="true"></i>Link agents', 'btn btn-outline-primary', '', 'Match every Wazuh agent to the computer with the same host name. Nothing is created.')
            . ' <a class="btn btn-link" href="/agent/security_agents.php">View managed agents</a></div></div></div></div>';
    }

    return $o;
}

// ---------------------------------------------------------------- Overview, Findings, Threats

/** Severity (critical, high, medium, low, info) as an icon-and-word pill. */
function rivetSecSevPill(string $sev): string
{
    return match ($sev) {
        'critical' => rivetRmmUiPill('crit', 'Critical', 'rmmx-pill-sev-critical'),
        'high' => rivetRmmUiPill('crit', 'High'),
        'medium' => rivetRmmUiPill('warn', 'Medium'),
        'low' => rivetRmmUiPill('info', 'Low'),
        default => rivetRmmUiPill('off', ucfirst($sev !== '' ? $sev : 'info')),
    };
}

/** A finding's status as a pill. */
function rivetSecStatusPill(string $status): string
{
    return match ($status) {
        'open' => rivetRmmUiPill('warn', 'Open'),
        'acknowledged' => rivetRmmUiPill('info', 'Acknowledged'),
        'resolved' => rivetRmmUiPill('ok', 'Resolved'),
        'ignored' => rivetRmmUiPill('off', 'Ignored'),
        default => rivetRmmUiPill('off', ucfirst($status)),
    };
}

/**
 * Host name and asset page for device ids that Core already returned for this user (so no scope decision is made here).
 *
 * @param list<int> $ids
 * @return array<int,array{hostname:string,asset_id:int}>
 */
function rivetSecDevices(\mysqli $mysqli, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
    if ($ids === []) {
        return [];
    }
    $out = [];
    $r = mysqli_query($mysqli, 'SELECT device_id, hostname, asset_id FROM endpoint_agent_devices WHERE device_id IN (' . implode(',', array_slice($ids, 0, 500)) . ')');
    while ($r && ($row = mysqli_fetch_assoc($r))) {
        $out[(int) $row['device_id']] = ['hostname' => (string) $row['hostname'], 'asset_id' => (int) $row['asset_id']];
    }

    return $out;
}

/** A device name, linked to its asset page when it has one. */
function rivetSecDeviceLink(array $devices, int $deviceId): string
{
    $d = $devices[$deviceId] ?? null;
    if ($d === null) {
        return $deviceId > 0 ? '<span class="text-muted">Device ' . $deviceId . '</span>' : '<span class="text-muted">-</span>';
    }
    $name = rmmH($d['hostname'] !== '' ? $d['hostname'] : 'Device ' . $deviceId);

    return $d['asset_id'] > 0 ? '<a href="/agent/asset_details.php?asset_id=' . $d['asset_id'] . '">' . $name . '</a>' : $name;
}

/** UI hint only (Core decides again on every action): may this user change security data of this client? */
function rivetSecCan(array $ctx, string $ability, int $clientId): bool
{
    require_once __DIR__ . '/nav_manifest.php';

    return rivetNavSecurityPolicy()->can($ctx['uid'], $ability, 'client', $clientId);
}

/** A link on the finding to the provider's own console, only when it is a plain web address. */
function rivetSecRefLink(string $ref): string
{
    return preg_match('#^https://[^\s"<>]+$#', $ref) === 1 ? ' <a href="' . rmmH($ref) . '" target="_blank" rel="noopener noreferrer" title="Open in the provider\'s console"><i class="fas fa-external-link-alt small" aria-hidden="true"></i><span class="visually-hidden">Open in console</span></a>' : '';
}

/**
 * The Overview: one read of Core's dashboard (no network call to any provider), for one department or for every department the user may see.
 *
 * @return array{error:string,client_id:int,data:array<string,mixed>}
 */
function rivetSecOverviewView(array $ctx, array $get, array $clients): array
{
    $want = isset($get['client_id']) && is_string($get['client_id']) && ctype_digit($get['client_id']) ? (int) $get['client_id'] : 0;
    $cid = isset($clients[$want]) ? $want : 0;
    $r = rivetSecApi($ctx, 'GET', ['security'], $cid > 0 ? ['client_id' => (string) $cid] : []);

    return ['error' => $r['ok'] ? '' : ($r['error'] !== '' ? $r['error'] : 'The overview could not be read.'), 'client_id' => $cid, 'data' => $r['ok'] ? $r['data'] : []];
}

function rivetSecAge(?int $seconds): string
{
    if ($seconds === null) {
        return '-';
    }

    return $seconds < 3600 ? intdiv($seconds, 60) . ' min' : ($seconds < 172800 ? intdiv($seconds, 3600) . ' h' : intdiv($seconds, 86400) . ' d');
}

/** The severity colours of the bars; the same four steps as the pills (critical strong, then red, amber, blue, grey). */
const RIVET_SEC_SEV_CLASS = ['critical' => 'secx-s-critical', 'high' => 'secx-s-high', 'medium' => 'secx-s-medium', 'low' => 'secx-s-low', 'info' => 'secx-s-info'];

/**
 * Two cards under the KPIs: open findings by severity (one stacked bar and a legend that links to the filtered list) and by tool.
 *
 * @param array<string,mixed> $sev severity => count
 * @param array<string,mixed> $byProvider provider => {total, critical, high, ...}
 * @param array<string,mixed> $covByProvider provider => devices covered
 */
function rivetSecOverviewCharts(array $sev, array $byProvider, array $covByProvider, int $openTotal, string $clientQuery): string
{
    $bar = static function (array $parts, int $total): string {
        if ($total < 1) {
            return '<div class="secx-bar secx-bar-empty" role="img" aria-label="No open findings"></div>';
        }
        $b = '<div class="secx-bar" role="img" aria-label="' . rmmH(implode(', ', array_map(static fn (string $k, int $n): string => $n . ' ' . $k, array_keys($parts), $parts))) . '">';
        foreach ($parts as $k => $n) {
            if ($n > 0) {
                $b .= '<span class="' . RIVET_SEC_SEV_CLASS[$k] . '" style="width:' . round($n * 100 / $total, 2) . '%" title="' . rmmH(ucfirst($k) . ': ' . $n) . '"></span>';
            }
        }

        return $b . '</div>';
    };
    $parts = [];
    foreach (RIVET_SEC_SEVERITIES as $k) {
        $parts[$k] = max(0, (int) ($sev[$k] ?? 0));
    }
    $legend = '<ul class="secx-legend">';
    foreach ($parts as $k => $n) {
        $legend .= '<li class="' . ($n === 0 ? 'is-zero' : '') . '"><a href="/agent/security_findings.php?min_severity=' . $k . '&status=open' . $clientQuery . '"><span class="secx-dot ' . RIVET_SEC_SEV_CLASS[$k] . '" aria-hidden="true"></span>' . rmmH(ucfirst($k)) . '<strong>' . $n . '</strong></a></li>';
    }
    $legend .= '</ul>';
    $left = '<div class="card h-100"><div class="card-header"><h4 class="card-title mb-0">Open findings by severity</h4><span class="ms-auto text-muted small">' . $openTotal . ' open</span></div><div class="card-body">'
        . $bar($parts, array_sum($parts)) . $legend . '</div></div>';

    $rows = '';
    foreach ($byProvider as $prov => $x) {
        if (!is_array($x)) {
            continue;
        }
        $p = [];
        foreach (RIVET_SEC_SEVERITIES as $k) {
            $p[$k] = max(0, (int) ($x[$k] ?? 0));
        }
        $rows .= '<div class="secx-tool"><div class="secx-tool-head"><span>' . rmmH(rivetSecProvLabel((string) $prov)) . '</span><span class="text-muted small">' . (int) ($x['total'] ?? array_sum($p)) . ' open &middot; ' . (($cd = (int) ($covByProvider[$prov] ?? 0)) . ($cd === 1 ? ' device' : ' devices')) . '</span></div>' . $bar($p, array_sum($p)) . '</div>';
    }
    if ($rows === '') {
        $rows = '<p class="text-muted mb-0">No tool has reported findings yet.</p>';
    }
    $right = '<div class="card h-100"><div class="card-header"><h4 class="card-title mb-0">By tool</h4></div><div class="card-body">' . $rows . '</div></div>';

    return '<div class="row g-3 mb-3"><div class="col-lg-6">' . $left . '</div><div class="col-lg-6">' . $right . '</div></div>';
}

function rivetSecOverviewPage(array $vm, array $ctx, array $clients): string
{
    $page = '/agent/security.php';
    $o = rmmxHead('shield-alt', 'Security overview', 'How the security tools on your endpoints are doing: connections, coverage, open findings and stale signatures. Read from what the tools last reported; nothing here calls a provider.', rivetSecClientPicker($page, $clients, $vm['client_id'], true));
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    $d = $vm['data'];
    $ps = is_array($d['provider_summary'] ?? null) ? $d['provider_summary'] : [];
    $cov = is_array($d['coverage'] ?? null) ? $d['coverage'] : [];
    $fin = is_array($d['findings'] ?? null) ? $d['findings'] : [];
    $sev = is_array($fin['by_severity'] ?? null) ? $fin['by_severity'] : [];
    $stale = is_array($d['stale'] ?? null) ? $d['stale'] : [];
    $providers = is_array($d['providers'] ?? null) ? $d['providers'] : [];
    if ($providers === [] && (int) ($cov['devices_covered'] ?? 0) === 0 && (int) ($fin['open_total'] ?? 0) === 0) {
        return $o . rivetSecEmpty('shield-alt', 'Nothing connected yet', 'Connect a department to Wazuh, or switch on ClamAV, and the first results appear here.',
            '<a class="btn btn-primary" href="/agent/security_wazuh.php' . ($vm['client_id'] > 0 ? '?client_id=' . $vm['client_id'] : '') . '">Open Wazuh</a>');
    }
    $down = (int) ($ps['down'] ?? 0) + (int) ($ps['degraded'] ?? 0);
    $pct = $cov['percent'] ?? null;
    $o .= rmmxKpiGrid([
        ['icon' => 'fa-plug', 'value' => (string) (int) ($ps['ok'] ?? 0) . '/' . count($providers), 'label' => 'Connections healthy', 'tone' => $down > 0 ? 'warn' : 'ok', 'sub' => $down > 0 ? $down . ' need attention' : ''],
        ['icon' => 'fa-desktop', 'value' => $pct === null ? '-' : rtrim(rtrim(number_format((float) $pct, 1), '0'), '.') . '%', 'label' => 'Devices covered', 'tone' => 'neutral',
            'sub' => (int) ($cov['devices_covered'] ?? 0) . ' of ' . (int) ($cov['devices_total'] ?? 0)],
        ['icon' => 'fa-bug', 'value' => (string) (int) ($sev['critical'] ?? 0), 'label' => 'Critical findings', 'tone' => (int) ($sev['critical'] ?? 0) > 0 ? 'danger' : 'neutral', 'sub' => (int) ($sev['high'] ?? 0) . ' high'],
        ['icon' => 'fa-clipboard-list', 'value' => (string) (int) ($fin['open_total'] ?? 0), 'label' => 'Open findings', 'tone' => 'neutral'],
        ['icon' => 'fa-hourglass-half', 'value' => (string) (int) ($stale['signatures_count'] ?? 0), 'label' => 'Stale signatures', 'tone' => (int) ($stale['signatures_count'] ?? 0) > 0 ? 'warn' : 'neutral',
            'sub' => (int) ($stale['rules_count'] ?? 0) . ' stale rule sets'],
    ]);
    $pass = rivetSecLastStatusPass($ctx['mysqli']);
    $o .= '<p class="small text-muted mb-3"><i class="fas fa-sync-alt me-1" aria-hidden="true"></i>ClamAV status pass: ' . ($pass !== null ? 'last ran ' . rmmH(strip_tags(rivetRmmAutoUtc($pass))) . '; it runs every 15 minutes and asks computers that never answered, or last answered over a day ago.' : 'has not run yet (it runs every 15 minutes once ClamAV is switched on and a computer reports ClamAV support).') . '</p>';
    $q = $vm['client_id'] > 0 ? '&client_id=' . $vm['client_id'] : '';
    $o .= rivetSecOverviewCharts($sev, is_array($fin['by_provider'] ?? null) ? $fin['by_provider'] : [], is_array($cov['by_provider'] ?? null) ? $cov['by_provider'] : [], (int) ($fin['open_total'] ?? 0), $q);
    $ids = [];
    foreach (['top_devices', 'recent_threats'] as $k) {
        foreach (is_array($d[$k] ?? null) ? $d[$k] : [] as $x) {
            $ids[] = (int) ($x['device_id'] ?? 0);
        }
    }
    foreach (['signatures', 'rules'] as $k) {
        foreach (is_array($stale[$k] ?? null) ? $stale[$k] : [] as $x) {
            $ids[] = (int) ($x['device_id'] ?? 0);
        }
    }
    $devices = rivetSecDevices($ctx['mysqli'], $ids);
    $cname = static fn (int $id): string => rmmH($clients[$id] ?? ('Client ' . $id));
    $card = static fn (string $title, string $body, string $actions = ''): string => '<div class="card mb-3"><div class="card-header d-flex align-items-center"><h4 class="card-title mb-0 me-auto">' . rmmH($title) . '</h4>' . $actions . '</div>' . $body . '</div>';
    if ($providers !== []) {
        $t = '<div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Department</th><th>Provider</th><th>State</th><th>Checked</th><th>Message</th></tr></thead><tbody>';
        foreach ($providers as $p) {
            $t .= '<tr><td>' . $cname((int) $p['client_id']) . '</td><td>' . rmmH(ucfirst((string) $p['provider'])) . (empty($p['enabled']) ? ' <span class="text-muted small">(disabled)</span>' : '') . '</td><td>' . rivetSecHealthPill((string) ($p['status'] ?? 'unknown'))
                . (!empty($p['stale']) ? ' <span class="small text-muted">out of date</span>' : '') . '</td><td>' . rmmxWhen($p['checked_at'] ?? null) . '</td><td class="small secx-wrap">' . rmmH((string) ($p['message'] ?? '')) . '</td></tr>';
        }
        $o .= $card('Connections', $t . '</tbody></table></div>');
    }
    $top = is_array($d['top_devices'] ?? null) ? $d['top_devices'] : [];
    if ($top !== []) {
        $t = '<div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Device</th><th>Department</th><th>Critical</th><th>High</th><th>Medium</th><th>Low</th><th>Open</th></tr></thead><tbody>';
        foreach ($top as $x) {
            $t .= '<tr><td>' . rivetSecDeviceLink($devices, (int) $x['device_id']) . '</td><td>' . $cname((int) $x['client_id']) . '</td><td>' . (int) $x['critical'] . '</td><td>' . (int) $x['high'] . '</td><td>' . (int) $x['medium'] . '</td><td>' . (int) $x['low'] . '</td><td><strong>' . (int) $x['open_total'] . '</strong></td></tr>';
        }
        $o .= $card('Devices with the most open findings', $t . '</tbody></table></div>', '<a class="small" href="/agent/security_findings.php' . ($vm['client_id'] > 0 ? '?client_id=' . $vm['client_id'] : '') . '">All findings</a>');
    }
    $threats = is_array($d['recent_threats'] ?? null) ? $d['recent_threats'] : [];
    if ($threats !== []) {
        $t = '<div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Severity</th><th>Detection</th><th>Device</th><th>Department</th><th>Seen</th></tr></thead><tbody>';
        foreach ($threats as $x) {
            $t .= '<tr><td>' . rivetSecSevPill((string) $x['severity']) . '</td><td class="secx-wrap">' . rmmH((string) $x['title']) . rivetSecRefLink((string) ($x['ref'] ?? '')) . '</td><td>' . rivetSecDeviceLink($devices, (int) $x['device_id']) . '</td><td>' . $cname((int) $x['client_id']) . '</td><td>' . rmmxWhen($x['last_seen'] ?? null) . '</td></tr>';
        }
        $o .= $card('Recent detections', $t . '</tbody></table></div>', '<a class="small" href="/agent/security_threats.php' . ($vm['client_id'] > 0 ? '?client_id=' . $vm['client_id'] : '') . '">Threat detections</a>');
    }
    $st = [];
    foreach (['signatures' => 'Signatures', 'rules' => 'Rules'] as $k => $label) {
        foreach (is_array($stale[$k] ?? null) ? $stale[$k] : [] as $x) {
            $st[] = '<tr><td>' . rivetSecDeviceLink($devices, (int) $x['device_id']) . '</td><td>' . $cname((int) $x['client_id']) . '</td><td>' . rmmH(ucfirst((string) $x['provider'])) . '</td><td>' . $label . '</td><td>' . rmmH(rivetSecAge((int) $x['age_seconds'])) . ' old</td></tr>';
        }
    }
    if ($st !== []) {
        $o .= $card('Out-of-date signatures and rules', '<div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Device</th><th>Department</th><th>Provider</th><th>Kind</th><th>Age</th></tr></thead><tbody>' . implode('', $st) . '</tbody></table></div>');
    }
    $dep = is_array($d['deployments'] ?? null) ? $d['deployments'] : [];
    if (!empty($dep['available']) && !empty($dep['items'])) {
        $t = '<div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Deployment</th><th>Department</th><th>Device</th><th>State</th><th>Created</th></tr></thead><tbody>';
        foreach ($dep['items'] as $x) {
            $t .= '<tr><td>#' . (int) $x['id'] . '</td><td>' . $cname((int) $x['client_id']) . '</td><td>' . rivetSecDeviceLink($devices, (int) ($x['device_id'] ?? 0)) . '</td><td>' . rmmH((string) $x['state']) . '</td><td>' . rmmxWhen($x['created_at'] ?? null) . '</td></tr>';
        }
        $o .= $card('Configuration deployments', $t . '</tbody></table></div>');
    }

    return $o;
}

const RIVET_SEC_THREAT_KINDS = ['threat', 'malware', 'virus', 'detection', 'intrusion'];
const RIVET_SEC_SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];
const RIVET_SEC_STATUSES = ['open', 'acknowledged', 'resolved', 'ignored'];

/**
 * Findings of one department, filtered; `threats` keeps only the detection kinds and hides resolved/ignored unless a status is chosen.
 *
 * @return array{error:string,client_id:int,items:list<array<string,mixed>>,filters:array<string,string>,capped:bool}
 */
function rivetSecFindingsView(array $ctx, array $get, int $clientId, bool $threats): array
{
    $pick = static fn (string $k, array $allowed): string => isset($get[$k]) && is_string($get[$k]) && in_array($get[$k], $allowed, true) ? $get[$k] : '';
    $f = ['status' => $pick('status', RIVET_SEC_STATUSES), 'min_severity' => $pick('min_severity', RIVET_SEC_SEVERITIES), 'provider' => $pick('provider', ['wazuh', 'clamav'])];
    $vm = ['error' => '', 'client_id' => $clientId, 'items' => [], 'filters' => $f, 'capped' => false];
    $ids = rivetSecScopeIds($ctx, $clientId);
    $per = count($ids) > 1 ? 150 : 500;
    $items = [];
    foreach ($ids as $cid) {
        $q = ['client_id' => (string) $cid, 'limit' => (string) $per];
        foreach (['status', 'min_severity'] as $k) {
            if ($f[$k] !== '') {
                $q[$k] = $f[$k];
            }
        }
        $r = rivetSecApi($ctx, 'GET', ['security_findings'], $q);
        if (!$r['ok']) {
            if (count($ids) === 1) {
                $vm['error'] = $r['error'] !== '' ? $r['error'] : 'Findings could not be read.';

                return $vm;
            }
            continue;   // company-wide: a department Core refuses or cannot read is left out, the rest still show
        }
        $got = is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
        $vm['capped'] = $vm['capped'] || count($got) >= $per;
        array_push($items, ...$got);
    }
    $items = array_values(array_filter($items, static function (array $x) use ($f, $threats): bool {
        if ($f['provider'] !== '' && ($x['provider'] ?? '') !== $f['provider']) {
            return false;
        }
        if ($threats && !in_array((string) ($x['kind'] ?? ''), RIVET_SEC_THREAT_KINDS, true)) {
            return false;
        }

        return !$threats || $f['status'] !== '' || in_array((string) ($x['status'] ?? ''), ['open', 'acknowledged'], true);
    }));
    $rank = array_flip(RIVET_SEC_SEVERITIES);
    usort($items, static fn (array $a, array $b): int => [$rank[$a['severity'] ?? 'info'] ?? 9, (string) ($b['last_seen'] ?? '')] <=> [$rank[$b['severity'] ?? 'info'] ?? 9, (string) ($a['last_seen'] ?? '')]);   // most severe first, newest first
    $vm['items'] = array_slice($items, 0, 200);
    $vm['capped'] = $vm['capped'] || count($items) > 200;

    return $vm;
}

function rivetSecFindingsPage(array $vm, array $ctx, array $clients, bool $threats): string
{
    $page = $threats ? '/agent/security_threats.php' : '/agent/security_findings.php';
    $picker = rivetSecClientPicker($page, $clients, $vm['client_id']);
    $o = $threats
        ? rivetSecHead($ctx, 'virus', 'Threat detections', 'Malware, virus and intrusion detections reported by your security tools. Acknowledge a detection to say someone is on it, resolve it when it is dealt with, or ignore it when it is a false alarm.', $picker)
        : rivetSecHead($ctx, 'clipboard-list', 'Findings', 'Everything the security tools reported for your computers: vulnerabilities, configuration problems, file changes and detections. Each links to the tool that found it; Rivet keeps a summary, not a copy.', $picker);
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $f = $vm['filters'];
    $sel = static function (string $name, string $label, array $opts, string $cur): string {
        $h = '<label class="secx-filter" for="sf_' . $name . '"><span>' . rmmH($label) . '</span><select class="form-select form-select-sm" id="sf_' . $name . '" name="' . $name . '"><option value="">Any</option>';
        foreach ($opts as $v) {
            $h .= '<option value="' . rmmH($v) . '"' . ($v === $cur ? ' selected' : '') . '>' . rmmH(ucfirst($v)) . '</option>';
        }

        return $h . '</select></label>';
    };
    $o .= '<form method="get" action="' . $page . '" class="secx-toolbar"><input type="hidden" name="client_id" value="' . $vm['client_id'] . '">'
        . $sel('status', 'Status', RIVET_SEC_STATUSES, $f['status']) . $sel('min_severity', 'At least', RIVET_SEC_SEVERITIES, $f['min_severity']) . $sel('provider', 'Tool', ['wazuh', 'clamav'], $f['provider'])
        . '<button class="btn btn-sm btn-outline-primary"><i class="fas fa-filter me-1" aria-hidden="true"></i>Filter</button>' . (array_filter($f) !== [] ? '<a class="btn btn-sm btn-link" href="' . $page . '?client_id=' . $vm['client_id'] . '">Clear</a>' : '') . '</form>';
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($vm['items'] === []) {
        return $o . rivetSecEmpty($threats ? 'check-circle' : 'clipboard-check', $threats ? 'No detections' : 'No findings', 'Nothing matches. If a tool is connected, results arrive after its next sync (every 15 minutes for Wazuh; ClamAV after a check or scan).', (!empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_security_connections.php">Security connections</a> ' : '') . '<a class="btn btn-outline-secondary" href="/agent/security_clamav.php">Check ClamAV</a>');
    }
    $devices = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) ($x['device_id'] ?? 0), $vm['items']));
    $manage = rivetSecCan($ctx, 'security.manage', $vm['client_id']);
    $return = $page . '?' . http_build_query(array_filter(['client_id' => $vm['client_id']] + $f, static fn ($v): bool => $v !== '' && $v !== null));
    $t = '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Severity</th><th>Finding</th><th>Device</th><th>Tool</th><th>Status</th><th>Last seen</th>' . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
    $confirmUsed = false;
    foreach ($vm['items'] as $x) {
        $status = (string) $x['status'];
        $t .= '<tr><td>' . rivetSecSevPill((string) $x['severity']) . '</td><td class="secx-wrap">' . rmmH((string) $x['title']) . rivetSecRefLink((string) ($x['ref'] ?? '')) . '<div class="small text-muted">' . rmmH((string) ($x['kind'] ?? '')) . '</div></td><td>'
            . rivetSecDeviceLink($devices, (int) ($x['device_id'] ?? 0)) . rivetSecDeptNote($vm['client_id'], $clients, (int) $x['client_id']) . '</td><td>' . rmmH(ucfirst((string) $x['provider'])) . '</td><td>' . rivetSecStatusPill($status) . '</td><td>' . rmmxWhen($x['last_seen'] ?? null) . '</td>';
        if ($manage) {
            $btn = static function (string $to, string $label, string $cls) use ($x, $ctx, $return): string {
                return rivetRmmAutoActionForm('security', 'set_finding_status', ['client_id' => (int) $x['client_id'], 'finding_id' => (int) $x['id'], 'status' => $to], $ctx['csrf'], $return, $label, 'btn btn-sm ' . $cls);
            };
            $acts = [];
            if ($status === 'open') {
                $acts[] = $btn('acknowledged', 'Acknowledge', 'btn-outline-secondary');
            }
            if ($status === 'open' || $status === 'acknowledged') {
                $acts[] = $btn('resolved', 'Resolve', 'btn-outline-success');
                $acts[] = $btn('ignored', 'Ignore', 'btn-outline-secondary');
            } else {
                $acts[] = $btn('open', 'Reopen', 'btn-outline-secondary');
            }
            if ($x['provider'] === 'clamav' && (int) ($x['device_id'] ?? 0) > 0 && ($status === 'open' || $status === 'acknowledged')) {
                $acts[] = rivetRmmAutoActionForm('security', 'finding_quarantine', ['client_id' => (int) $x['client_id'], 'finding_id' => (int) $x['id']], $ctx['csrf'], $return, 'Quarantine', 'btn btn-sm btn-outline-danger', 'Move the file this finding names into quarantine on the computer? You can restore it later.');
                $confirmUsed = true;
            }
            $t .= '<td class="text-nowrap">' . implode(' ', $acts) . '</td>';
        }
        $t .= '</tr>';
    }

    return $o . $t . '</tbody></table></div></div>' . ($confirmUsed ? rivetRmmAutoConfirmModal() : '') . ($vm['capped'] ? '<p class="small text-muted mt-2">Showing the most severe 200. Narrow the filters to see the rest.</p>' : '');
}

// ---------------------------------------------------------------- ClamAV and Quarantine

/**
 * The department's enrolled devices with ClamAV's last reported state. The department was chosen from the user's visible departments (rivetSecClient), the state store applies security.view,
 * and the scan and status buttons go through Core's routes, which check the device's own department again.
 *
 * @return array{error:string,client_id:int,devices:list<array<string,mixed>>,capped:bool}
 */
function rivetSecClamavView(array $ctx, int $clientId): array
{
    $vm = ['error' => '', 'client_id' => $clientId, 'devices' => [], 'capped' => false];
    $ids = rivetSecScopeIds($ctx, $clientId);
    if ($ids === []) {
        return $vm;
    }
    try {
        $states = [];
        foreach ($ids as $cid) {
            $sr = rivetSecApi($ctx, 'GET', ['security_state', 'devices'], ['client_id' => (string) $cid, 'provider' => 'clamav', 'limit' => '200']);
            if (!$sr['ok']) {
                if (count($ids) === 1) {
                    $vm['error'] = $sr['error'] !== '' ? $sr['error'] : 'ClamAV data could not be read.';

                    return $vm;
                }
                continue;
            }
            foreach (is_array($sr['data']['items'] ?? null) ? $sr['data']['items'] : [] as $s) {
                $states[(int) $s['device_id']] = $s;
            }
        }
        $r = mysqli_query($ctx['mysqli'], 'SELECT device_id, client_id, hostname, os, asset_id FROM endpoint_agent_devices WHERE client_id IN (' . implode(',', array_map('intval', $ids)) . ') AND revoked_at IS NULL AND retired_at IS NULL ORDER BY hostname LIMIT 201');
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            if (count($vm['devices']) >= 200) {
                $vm['capped'] = true;
                break;
            }
            $s = $states[(int) $row['device_id']] ?? null;
            $vm['devices'][] = ['device_id' => (int) $row['device_id'], 'client_id' => (int) $row['client_id'], 'hostname' => (string) $row['hostname'], 'os' => (string) $row['os'], 'asset_id' => (int) $row['asset_id'],
                'reported' => $s !== null, 'version' => $s['installed_version'] ?? null, 'health' => (string) ($s['service_health'] ?? 'unknown'), 'sig_age' => isset($s['signatures_age_seconds']) ? (int) $s['signatures_age_seconds'] : null,
                'last_seen' => !empty($s['last_seen']) ? gmdate('Y-m-d H:i:s', (int) strtotime((string) $s['last_seen'])) . ' UTC' : ''];
        }
    } catch (\Throwable $e) {
        error_log('ClamAV view failed: ' . get_class($e) . ': ' . $e->getMessage());
        $vm['error'] = 'ClamAV data could not be read. Run Update Database (the ClamAV tables come from RivetCore migration 0068).';
    }

    return $vm;
}

function rivetSecClamavPage(array $vm, array $ctx, array $clients): string
{
    $page = '/agent/security_clamav.php';
    $o = rivetSecHead($ctx, 'virus-slash', 'ClamAV', 'On-demand and scheduled virus scans through the endpoint agent. ClamAV stays a separate program on each computer; Rivet starts it, reads what it finds and, when a person asks, moves one file into quarantine. It is not real-time protection. A computer shows "Never checked" until it has answered a check; use Check all computers after the agent is updated.', rivetSecClientPicker($page, $clients, $vm['client_id'])
        . rivetRmmAutoActionForm('security', 'clamav_status_all', ['client_id' => $vm['client_id']], $ctx['csrf'], $page . '?client_id=' . $vm['client_id'], '<i class="fas fa-sync-alt me-1" aria-hidden="true"></i>Check all computers', 'btn btn-sm btn-outline-primary', '', 'Ask every computer in view which ClamAV version and signatures it has'));
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($vm['devices'] === []) {
        return $o . rivetSecEmpty('desktop', 'No enrolled computers', 'Enrol a computer with the endpoint agent first.', (!empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_endpoint_agent.php">Endpoint agent setup</a>' : ''));
    }
    $manage = rivetSecCan($ctx, 'security.manage', $vm['client_id']);
    $return = $page . '?client_id=' . $vm['client_id'];
    $t = '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Computer</th><th>ClamAV</th><th>State</th><th>Signatures</th><th>Last reported</th><th></th></tr></thead><tbody>';
    foreach ($vm['devices'] as $d) {
        $name = rmmH($d['hostname'] !== '' ? $d['hostname'] : 'Device ' . $d['device_id']);
        $host = ($d['asset_id'] > 0 ? '<a href="/agent/asset_details.php?asset_id=' . $d['asset_id'] . '">' . $name . '</a>' : $name) . rivetSecDeptNote($vm['client_id'], $clients, (int) $d['client_id']);
        if (!$d['reported']) {
            $state = rivetRmmUiPill('off', 'Never checked');
            $ver = '<span class="text-muted">-</span>';
            $sig = '<span class="text-muted">-</span>';
        } else {
            $state = rivetSecHealthPill($d['health']);
            $ver = $d['version'] !== null ? rmmH($d['version']) : '<span class="text-muted">Not installed (the computer answered)</span>';
            $sig = $d['sig_age'] === null ? '<span class="text-muted">-</span>' : rmmH(rivetSecAge($d['sig_age'])) . ' old' . ($d['sig_age'] > 259200 ? ' ' . rivetRmmUiPill('warn', 'Stale') : '');
        }
        $t .= '<tr><td>' . $host . '<div class="small text-muted">' . rmmH($d['os']) . '</div></td><td>' . $ver . '</td><td>' . $state . '</td><td>' . $sig . '</td><td>' . ($d['last_seen'] !== '' ? rmmxWhen($d['last_seen']) : '<span class="text-muted">-</span>') . '</td>';
        // A status check only reads (security.view); a scan is security.manage.
        $check = rivetRmmAutoActionForm('security', 'clamav_status', ['client_id' => $d['client_id'], 'device_id' => $d['device_id']], $ctx['csrf'], $return, 'Check now', 'btn btn-sm btn-outline-secondary', '', 'Ask the computer what ClamAV version and signatures it has');
        $scan = '';
        if ($manage) {
            $scan = '<details class="d-inline-block align-top"><summary class="btn btn-sm btn-outline-secondary">Scan...</summary>'
                . '<form method="post" action="/agent/post/security.php" class="card card-body mt-1 position-absolute shadow" style="z-index:5;min-width:300px">' . rivetRmmAutoHidden($ctx['csrf'], $return)
                . '<input type="hidden" name="action" value="clamav_scan"><input type="hidden" name="client_id" value="' . $d['client_id'] . '"><input type="hidden" name="device_id" value="' . $d['device_id'] . '">'
                . '<label class="form-label small" for="sp' . $d['device_id'] . '">Folders to scan (one full path per line)</label>'
                . '<textarea class="form-control form-control-sm" rows="3" id="sp' . $d['device_id'] . '" name="paths" required placeholder="' . ($d['os'] === 'windows' ? 'C:\\Users' : '/home') . '"></textarea>'
                . '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="recursive" value="1" checked id="sr' . $d['device_id'] . '"><label class="form-check-label small" for="sr' . $d['device_id'] . '">Include subfolders</label></div>'
                . '<button class="btn btn-sm btn-primary mt-2">Start scan</button><div class="form-text">Nothing is moved or deleted by a scan.</div></form></details>';
        }
        $t .= '<td class="text-nowrap">' . $check . $scan . '</td>';
        $t .= '</tr>';
    }

    return $o . $t . '</tbody></table></div></div>' . ($vm['capped'] ? '<p class="small text-muted mt-2">Showing the first 200 computers.</p>' : '')
        . '<p class="small text-muted mt-2">A check or a scan is a signed job; the computer answers at its next check-in and the result appears here and under Threat detections. Needs the Jobs switch and an agent built with ClamAV support.</p>';
}

/**
 * Quarantine records of one department (a quarantined file is held on its computer, never copied to the server).
 *
 * @return array{error:string,client_id:int,items:list<array<string,mixed>>,status:string}
 */
function rivetSecQuarantineView(array $ctx, array $get, int $clientId): array
{
    $status = isset($get['status']) && is_string($get['status']) && in_array($get['status'], ['quarantined', 'restored', 'false_positive', 'deleted'], true) ? $get['status'] : '';
    $vm = ['error' => '', 'client_id' => $clientId, 'items' => [], 'status' => $status];
    $ids = rivetSecScopeIds($ctx, $clientId);
    foreach ($ids as $cid) {
        $q = ['client_id' => (string) $cid, 'limit' => count($ids) > 1 ? '100' : '200'];
        if ($status !== '') {
            $q['status'] = $status;
        }
        $r = rivetSecApi($ctx, 'GET', ['clamav', 'quarantine'], $q);
        if (!$r['ok']) {
            if (count($ids) === 1) {
                $vm['error'] = $r['error'] !== '' ? $r['error'] : 'Quarantine could not be read.';

                return $vm;
            }
            continue;
        }
        array_push($vm['items'], ...(is_array($r['data']['items'] ?? null) ? $r['data']['items'] : []));
    }
    usort($vm['items'], static fn (array $a, array $b): int => strcmp((string) ($b['quarantined_at'] ?? ''), (string) ($a['quarantined_at'] ?? '')));
    $vm['items'] = array_slice($vm['items'], 0, 200);

    return $vm;
}

function rivetSecQuarantinePage(array $vm, array $ctx, array $clients): string
{
    $page = '/agent/security_quarantine.php';
    $o = rivetSecHead($ctx, 'lock', 'Quarantine', 'Files ClamAV found that have been moved into quarantine on your computers. The file stays on its computer, locked away from running; Rivet keeps only a record. Restore puts it back where it was, "Not a threat" restores it and records that the scanner was wrong, Delete removes it for good.', rivetSecClientPicker($page, $clients, $vm['client_id']));
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $o .= '<form method="get" action="' . $page . '" class="secx-toolbar"><input type="hidden" name="client_id" value="' . $vm['client_id'] . '"><label class="secx-filter" for="qs"><span>Status</span><select class="form-select form-select-sm" id="qs" name="status"><option value="">Any</option>';
    foreach (['quarantined' => 'In quarantine', 'restored' => 'Restored', 'false_positive' => 'Not a threat', 'deleted' => 'Deleted'] as $v => $l) {
        $o .= '<option value="' . $v . '"' . ($vm['status'] === $v ? ' selected' : '') . '>' . rmmH($l) . '</option>';
    }
    $o .= '</select></label><button class="btn btn-sm btn-outline-primary"><i class="fas fa-filter me-1" aria-hidden="true"></i>Filter</button></form>';
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($vm['items'] === []) {
        return $o . rivetSecEmpty('lock-open', 'Nothing in quarantine', 'Files appear here once they have been quarantined. Quarantine is offered on a ClamAV detection under Threat detections.', '<a class="btn btn-outline-secondary" href="/agent/security_threats.php">Threat detections</a>');
    }
    $devices = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $vm['items']));
    $manage = rivetSecCan($ctx, 'security.manage', $vm['client_id']);
    $return = $page . '?' . http_build_query(array_filter(['client_id' => $vm['client_id'], 'status' => $vm['status']], static fn ($v): bool => $v !== ''));
    $words = ['quarantined' => ['warn', 'In quarantine'], 'restored' => ['info', 'Restored'], 'false_positive' => ['ok', 'Not a threat'], 'deleted' => ['off', 'Deleted']];
    $t = '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Threat</th><th>File</th><th>Computer</th><th>Size</th><th>Status</th><th>Since</th>' . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
    foreach ($vm['items'] as $x) {
        [$k, $w] = $words[(string) $x['status']] ?? ['off', (string) $x['status']];
        $t .= '<tr><td>' . rmmH((string) $x['threat']) . '</td><td class="small font-monospace text-break secx-wrap">' . rmmH((string) $x['original_path']) . '</td><td>' . rivetSecDeviceLink($devices, (int) $x['device_id']) . rivetSecDeptNote($vm['client_id'], $clients, (int) $x['client_id']) . '</td><td>'
            . rmmH(number_format(((int) $x['size_bytes']) / 1024, 1)) . ' KB</td><td>' . rivetRmmUiPill($k, $w) . '</td><td>' . rmmxWhen($x['quarantined_at'] ?? null) . '</td>';
        if ($manage) {
            $acts = '';
            if ($x['status'] === 'quarantined') {
                $f = ['client_id' => (int) $x['client_id'], 'item_id' => (int) $x['id']];
                $acts = rivetRmmAutoActionForm('security', 'quarantine_restore', $f, $ctx['csrf'], $return, 'Restore', 'btn btn-sm btn-outline-secondary', 'Put this file back where it was? It will be able to run again.')
                    . ' ' . rivetRmmAutoActionForm('security', 'quarantine_false_positive', $f, $ctx['csrf'], $return, 'Not a threat', 'btn btn-sm btn-outline-success', 'Restore this file and record that ClamAV was wrong about it?')
                    . ' ' . rivetRmmAutoActionForm('security', 'quarantine_delete', $f, $ctx['csrf'], $return, 'Delete', 'btn btn-sm btn-outline-danger', 'Delete this file from the computer for good? This cannot be undone.');
            }
            $t .= '<td class="text-nowrap">' . $acts . '</td>';
        }
        $t .= '</tr>';
    }

    return $o . $t . '</tbody></table></div></div>' . rivetRmmAutoConfirmModal() . '<p class="small text-muted mt-2">A restore or delete is a signed job. The record changes when the computer confirms it, at its next check-in.</p>';
}

// ---------------------------------------------------------------- Managed agents (Wazuh)

/**
 * The Wazuh agents of one department and their groups, as the manager reports them now (a network call to the manager, only on this page and only for one department).
 *
 * @return array{error:string,none:bool,client_id:int,agents:list<array<string,mixed>>,groups:list<array<string,mixed>>,capped:bool}
 */
function rivetSecAgentsView(array $ctx, int $clientId): array
{
    $vm = ['error' => '', 'none' => false, 'client_id' => $clientId, 'agents' => [], 'groups' => [], 'capped' => false];
    $ids = rivetSecScopeIds($ctx, $clientId);
    if ($ids === []) {
        return $vm;
    }
    $answered = 0;
    $firstError = '';
    foreach ($ids as $cid) {
        // Under the company-wide connection each department lists the agents linked to its own computers; a department with no connection at all answers 404.
        $a = rivetSecApi($ctx, 'GET', ['wazuh', 'agents'], ['client_id' => (string) $cid]);
        if (!$a['ok']) {
            if ($a['status'] !== 404 && $a['status'] !== 501) {
                $firstError = $a['error'] !== '' ? $a['error'] : 'The Wazuh manager did not answer.';
                break;   // one manager serves every department: do not wait for it once per department
            }
            continue;
        }
        ++$answered;
        foreach (is_array($a['data']['items'] ?? null) ? $a['data']['items'] : [] as $it) {
            $it['client_id'] = $cid;
            $vm['agents'][] = $it;
        }
        if ($vm['groups'] === []) {
            $g = rivetSecApi($ctx, 'GET', ['wazuh', 'groups'], ['client_id' => (string) $cid]);   // the manager's own list: the same for every department
            $vm['groups'] = $g['ok'] && is_array($g['data']['items'] ?? null) ? $g['data']['items'] : [];
        }
    }
    if ($answered === 0) {
        $vm['none'] = $firstError === '';
        $vm['error'] = $firstError;

        return $vm;
    }
    usort($vm['agents'], static fn (array $x, array $y): int => strcasecmp((string) ($x['name'] ?? ''), (string) ($y['name'] ?? '')));
    $vm['capped'] = count($vm['agents']) > 500;
    $vm['agents'] = array_slice($vm['agents'], 0, 500);

    return $vm;
}

function rivetSecAgentStatusPill(string $status): string
{
    return match ($status) {
        'active' => rivetRmmUiPill('ok', 'Active'),
        'disconnected' => rivetRmmUiPill('crit', 'Disconnected'),
        'pending' => rivetRmmUiPill('warn', 'Pending'),
        'never_connected' => rivetRmmUiPill('off', 'Never connected'),
        default => rivetRmmUiPill('off', ucfirst(str_replace('_', ' ', $status !== '' ? $status : 'unknown'))),
    };
}

function rivetSecAgentsPage(array $vm, array $ctx, array $clients, bool $manage, bool $managerEdit): string
{
    $page = '/agent/security_agents.php';
    $o = rivetSecHead($ctx, 'network-wired', 'Managed agents', 'The Wazuh agents of the company and the computers they belong to (pick a department to narrow the list). Rivet links an agent to a computer only when exactly one computer has the same host name; it never creates a computer and never guesses.', rivetSecClientPicker($page, $clients, $vm['client_id']));
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    if ($vm['none']) {
        return $o . rivetSecEmpty('plug', 'Wazuh is not connected', 'Connect the company\'s Wazuh manager first.', (!empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_security_connections.php">Open Security connections</a>' : ''));
    }
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    $return = $page . '?client_id=' . $vm['client_id'];
    $workClient = $vm['client_id'] > 0 ? $vm['client_id'] : (int) array_key_first($clients);   // the manager's groups are company-wide: any department the user sees will do
    $head = '';
    if ($manage) {
        $head = rivetRmmAutoActionForm('security', 'wazuh_sync', ['client_id' => $vm['client_id']], $ctx['csrf'], $return, '<i class="fas fa-link me-1" aria-hidden="true"></i>Link agents to computers', 'btn btn-sm btn-outline-secondary', '', 'Match agents to computers by host name' . ($vm['client_id'] > 0 ? ' in this department' : ' across the company') . '. Nothing is created.');
    }
    $devices = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $a): int => (int) ($a['device_id'] ?? 0), $vm['agents']));
    $groupNames = array_values(array_filter(array_map(static fn (array $g): string => (string) ($g['name'] ?? ''), $vm['groups']), static fn (string $n): bool => $n !== ''));
    $o .= '<div class="card mb-3"><div class="card-header d-flex align-items-center"><h4 class="card-title mb-0 me-auto">Agents (' . count($vm['agents']) . ')</h4>' . $head . '</div>';
    if ($vm['agents'] === []) {
        $o .= '<div class="card-body">' . rmmxEmpty('network-wired', 'No agents linked yet', 'Agents show here once they are linked to a computer with the same host name. Use Link agents to match them now.') . '</div></div>';
    } else {
        $o .= '<div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Agent</th><th>Address</th><th>Status</th><th>Version</th><th>Groups</th><th>Computer</th>' . ($managerEdit ? '<th></th>' : '') . '</tr></thead><tbody>';
        foreach ($vm['agents'] as $a) {
            $did = (int) ($a['device_id'] ?? 0);
            $o .= '<tr><td>' . rmmH((string) ($a['name'] ?? '')) . '<div class="small text-muted">' . rmmH((string) ($a['id'] ?? '')) . (($a['os'] ?? '') !== '' ? ' · ' . rmmH((string) $a['os']) : '') . '</div></td><td>' . rmmH((string) ($a['ip'] ?? '')) . '</td><td>'
                . rivetSecAgentStatusPill((string) ($a['status'] ?? '')) . '<div class="small text-muted">' . rmmxWhen($a['last_keep_alive'] ?? null) . '</div></td><td class="small">' . rmmH((string) ($a['version'] ?? '')) . '</td><td class="small">'
                . rmmH(implode(', ', array_map('strval', is_array($a['groups'] ?? null) ? $a['groups'] : []))) . '</td><td>' . ($did > 0 ? rivetSecDeviceLink($devices, $did) . rivetSecDeptNote($vm['client_id'], $clients, (int) ($a['client_id'] ?? 0)) : rivetRmmUiPill('off', 'Not linked')) . '</td>';
            if ($managerEdit) {
                $cell = '';
                if ($did > 0 && $groupNames !== []) {
                    $cell = '<form method="post" action="/agent/post/security.php" class="d-flex" style="gap:4px">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="action" value="wazuh_group_assign"><input type="hidden" name="client_id" value="' . $d['client_id'] . '"><input type="hidden" name="device_id" value="' . $did . '">'
                        . '<label class="visually-hidden" for="ag' . $did . '">Group</label><select class="form-select form-select-sm w-auto" id="ag' . $did . '" name="group">';
                    foreach ($groupNames as $n) {
                        $cell .= '<option value="' . rmmH($n) . '">' . rmmH($n) . '</option>';
                    }
                    $cell .= '</select><button class="btn btn-sm btn-outline-secondary" title="Add this computer\'s agent to the group in Wazuh">Add to group</button></form>';
                }
                $o .= '<td>' . $cell . '</td>';
            }
            $o .= '</tr>';
        }
        $o .= '</tbody></table></div></div>' . ($vm['capped'] ? '<p class="small text-muted">Showing the first 500 agents.</p>' : '');
    }
    $o .= '<div class="card mb-3"><div class="card-header"><h4 class="card-title mb-0">Groups</h4></div><div class="card-body">';
    if ($vm['groups'] === []) {
        $o .= '<p class="text-muted mb-2">No groups reported.</p>';
    } else {
        $o .= '<ul class="list-inline mb-2">';
        foreach ($vm['groups'] as $g) {
            $o .= '<li class="list-inline-item"><span class="badge text-bg-secondary">' . rmmH((string) ($g['name'] ?? '')) . ' <span class="opacity-75">' . (int) ($g['agent_count'] ?? 0) . '</span></span></li>';
        }
        $o .= '</ul>';
    }
    if ($managerEdit) {
        $o .= '<form method="post" action="/agent/post/security.php" class="d-flex align-items-end" style="gap:8px">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="action" value="wazuh_group_create"><input type="hidden" name="client_id" value="' . $workClient . '">'
            . '<div><label class="form-label small mb-0" for="gn">New group</label><input class="form-control form-control-sm" id="gn" name="name" maxlength="64" required pattern="[A-Za-z0-9_.\-]+" placeholder="servers"></div><button class="btn btn-sm btn-outline-secondary">Create in Wazuh</button></form>'
            . '<div class="form-text">Changing groups changes the Wazuh manager, so it is limited to administrators.</div>';
    }

    return $o . '</div></div>';
}

/** Display name of a security tool id. */
function rivetSecProvLabel(string $id): string
{
    return ['clamav' => 'ClamAV', 'wazuh' => 'Wazuh'][$id] ?? ucfirst($id);
}

// ---------------------------------------------------------------- Configuration management: profiles, editor, revisions, approvals

/** The page frame of a configuration page: the department chooser and the common read of one department's profiles. */
function rivetSecCfgProfiles(array $ctx, int $clientId): array
{
    if ($clientId < 1) {
        return ['error' => '', 'items' => []];
    }
    $r = rivetSecApi($ctx, 'GET', ['security_config', 'profiles'], ['client_id' => (string) $clientId, 'limit' => '100']);

    return ['error' => $r['ok'] ? '' : ($r['error'] !== '' ? $r['error'] : 'Profiles could not be read.'), 'items' => $r['ok'] && is_array($r['data']['items'] ?? null) ? $r['data']['items'] : []];
}

/** @return array<string,string> provider id => label, of the providers that are switched on */
function rivetSecCfgProviders(array $ctx): array
{
    $out = [];
    try {
        foreach (rivetRmmModule($ctx['mysqli'])->securityProviders()->all() as $p) {
            $out[$p->id()] = $p->label();
        }
    } catch (\Throwable $e) {
        error_log('Security providers unavailable: ' . get_class($e));
    }

    return $out;
}

function rivetSecCfgStatusPill(string $status): string
{
    return match ($status) {
        'draft' => rivetRmmUiPill('off', 'Draft'),
        'validated' => rivetRmmUiPill('ok', 'Validated'),
        'published' => rivetRmmUiPill('ok', 'Published'),
        'pending' => rivetRmmUiPill('warn', 'Waiting for approval'),
        'approved', 'not_required' => rivetRmmUiPill('ok', $status === 'approved' ? 'Approved' : 'No approval needed'),
        'rejected' => rivetRmmUiPill('crit', 'Rejected'),
        default => rivetRmmUiPill('off', ucfirst(str_replace('_', ' ', $status))),
    };
}

/** Profiles list and the new-profile form. */
function rivetSecCfgProfilesPage(array $ctx, array $clients, int $clientId): string
{
    $page = '/admin/config_profiles.php';
    $o = rmmxHead('sliders-h', 'Profiles and templates', 'Configuration management keeps the settings of ClamAV and Wazuh on your computers as profiles, so a change is reviewed before it reaches anything. A profile is the configuration of a security tool for one department. Write it as a draft, validate it, then publish a numbered revision; a technician\'s revision waits for a super administrator or manager to approve it.', rivetSecClientPicker($page, $clients, $clientId, false));
    $o .= rivetSecCfgSummary($ctx, $clientId);
    if ($clientId < 1) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $v = rivetSecCfgProfiles($ctx, $clientId);
    if ($v['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($v['error']) . '</div>';
    }
    $edit = rivetSecCan($ctx, 'config.edit', $clientId);
    $return = $page . '?client_id=' . $clientId;
    if ($v['items'] === []) {
        $o .= rivetSecEmpty('file-code', 'No profiles yet', 'Create the first one below.');
    } else {
        $o .= '<div class="card mb-3"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Name</th><th>Tool</th><th>Applies to</th><th>Format</th><th>State</th><th>Changed</th><th></th></tr></thead><tbody>';
        foreach ($v['items'] as $p) {
            $q = '?client_id=' . $clientId . '&profile_id=' . (int) $p['id'];
            $o .= '<tr><td>' . rmmH((string) $p['name']) . '</td><td>' . rmmH(rivetSecProvLabel((string) $p['provider'])) . '</td><td>' . rmmH(ucfirst((string) $p['layer'])) . (($p['layer_ref'] ?? '') !== '' ? ' ' . rmmH((string) $p['layer_ref']) : '') . '</td><td>' . rmmH(strtoupper((string) $p['format'])) . '</td><td>'
                . rivetSecCfgStatusPill((string) $p['status']) . '</td><td>' . rmmxWhen($p['updated_at'] ?? null) . '</td><td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="/admin/config_editor.php' . $q . '">' . ($edit ? 'Edit' : 'View') . '</a> '
                . '<a class="btn btn-sm btn-outline-secondary" href="/admin/config_revisions.php' . $q . '">Revisions</a>'
                . ($edit ? ' ' . rivetRmmAutoActionForm('config_mgmt', 'config_profile_delete', ['client_id' => $clientId, 'profile_id' => (int) $p['id']], $ctx['csrf'], $return, 'Delete', 'btn btn-sm btn-outline-danger', 'Delete the profile "' . (string) $p['name'] . '"? Published revisions stay.') : '') . '</td></tr>';
        }
        $o .= '</tbody></table></div></div>' . rivetRmmAutoConfirmModal();
    }
    if ($edit) {
        $prov = rivetSecCfgProviders($ctx);
        $o .= '<div class="card"><div class="card-header"><h4 class="card-title mb-0">New profile</h4></div><div class="card-body"><form method="post" action="/agent/post/config_mgmt.php" autocomplete="off">' . rivetRmmAutoHidden($ctx['csrf'], $return)
            . '<input type="hidden" name="action" value="config_profile_create"><input type="hidden" name="client_id" value="' . $clientId . '"><div class="row g-3">'
            . '<div class="col-md-4"><label class="form-label" for="np_name">Name</label><input class="form-control" id="np_name" name="name" maxlength="120" required></div>'
            . '<div class="col-md-4"><label class="form-label" for="np_prov">Tool</label><select class="form-select" id="np_prov" name="provider">';
        foreach ($prov as $id => $label) {
            $o .= '<option value="' . rmmH($id) . '">' . rmmH($label) . '</option>';
        }
        $o .= '</select></div><div class="col-md-4"><label class="form-label" for="np_fmt">Format</label><select class="form-select" id="np_fmt" name="format"><option value="json">JSON</option></select><div class="form-text">ClamAV settings are JSON: {"clamd.MaxThreads": 8}.</div></div>'
            . '<div class="col-12"><label class="form-label" for="np_body">Settings</label><textarea class="form-control font-monospace" id="np_body" name="body" rows="8" required>{}</textarea></div></div>'
            . '<button class="btn btn-primary mt-3"><i class="fas fa-plus me-1" aria-hidden="true"></i>Create draft</button><div class="form-text">Applies to every computer of this department. Passwords never go in a profile.</div></form></div></div>';
    }

    return $o;
}

/** The editor of one profile: body, validate, publish. */
function rivetSecCfgEditorPage(array $ctx, array $clients, int $clientId, int $profileId): string
{
    $page = '/admin/config_editor.php';
    $o = rmmxHead('edit', 'Editor', 'Edit the draft, check it with Validate, and Publish to make a numbered revision. Nothing reaches a computer until a revision is approved and deployed.', rivetSecClientPicker($page, $clients, $clientId, false));
    if ($clientId < 1) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $r = $profileId > 0 ? rivetSecApi($ctx, 'GET', ['security_config', 'profiles', $profileId], ['client_id' => (string) $clientId]) : null;
    if ($r === null || !$r['ok']) {
        return $o . ($r === null ? rivetSecEmpty('file-code', 'Choose a profile', 'Open one from Profiles and templates.', '<a class="btn btn-primary" href="/admin/config_profiles.php?client_id=' . $clientId . '">Profiles</a>')
            : '<div class="alert alert-danger" role="alert">' . rmmH($r['error'] !== '' ? $r['error'] : 'That profile was not found.') . '</div>');
    }
    $p = $r['data'];
    $edit = rivetSecCan($ctx, 'config.edit', $clientId);
    $return = $page . '?client_id=' . $clientId . '&profile_id=' . $profileId;
    $hint = '';
    try {
        $prov = rivetRmmModule($ctx['mysqli'])->securityProviders()->get((string) $p['provider']);
        if ($prov !== null) {
            $keys = [];
            foreach ($prov->configSchema() as $k => $f) {
                $keys[] = '<code>' . rmmH($k) . '</code>';
            }
            $hint = '<details class="mt-2"><summary class="small">Settings this tool accepts</summary><p class="small mt-1">' . implode(' ', array_slice($keys, 0, 80)) . '</p></details>';
        }
    } catch (\Throwable $e) {
        error_log('Provider schema unavailable: ' . get_class($e));
    }
    $o .= '<div class="card"><div class="card-header d-flex align-items-center"><h4 class="card-title mb-0 me-auto">' . rmmH((string) $p['name']) . ' <span class="text-muted small">' . rmmH(rivetSecProvLabel((string) $p['provider'])) . ' · ' . rmmH(strtoupper((string) $p['format'])) . '</span></h4>' . rivetSecCfgStatusPill((string) $p['status']) . '</div><div class="card-body">'
        . '<form method="post" action="/agent/post/config_mgmt.php" autocomplete="off">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="client_id" value="' . $clientId . '"><input type="hidden" name="profile_id" value="' . $profileId . '">'
        . '<label class="form-label" for="cfg_body">Settings</label><textarea class="form-control font-monospace" id="cfg_body" name="body" rows="16"' . ($edit ? '' : ' readonly') . ' spellcheck="false">' . rmmH((string) $p['body']) . '</textarea>' . $hint;
    if ($edit) {
        $o .= '<div class="mt-3 d-flex flex-wrap" style="gap:8px"><button class="btn btn-primary" name="action" value="config_profile_save"><i class="fas fa-save me-1" aria-hidden="true"></i>Save draft</button>'
            . '<button class="btn btn-outline-secondary" name="action" value="config_profile_validate">Validate</button>'
            . '<button class="btn btn-outline-success" name="action" value="config_profile_publish" title="Make a numbered revision from the saved draft">Publish revision</button></div>'
            . '<div class="form-text">Validate and Publish use the saved draft: save first.</div>';
    }

    return $o . '</form></div></div>';
}

/** Revisions of one profile and the body of one revision. */
function rivetSecCfgRevisionsPage(array $ctx, array $clients, int $clientId, int $profileId, int $revisionId): string
{
    $page = '/admin/config_revisions.php';
    $o = rmmxHead('history', 'Revisions', 'Published revisions never change. Each one shows who published it and whether it has been approved.', rivetSecClientPicker($page, $clients, $clientId, false));
    $o .= rivetSecCfgSummary($ctx, $clientId);
    if ($clientId < 1) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $profiles = rivetSecCfgProfiles($ctx, $clientId);
    $o .= '<form method="get" action="' . $page . '" class="secx-toolbar"><input type="hidden" name="client_id" value="' . $clientId . '"><label class="secx-filter" for="rp"><span>Profile</span><select class="form-select form-select-sm" id="rp" name="profile_id" data-sec-autosubmit>';
    $o .= '<option value="0">Choose...</option>';
    foreach ($profiles['items'] as $p) {
        $o .= '<option value="' . (int) $p['id'] . '"' . ((int) $p['id'] === $profileId ? ' selected' : '') . '>' . rmmH((string) $p['name']) . ' (' . rmmH((string) $p['provider']) . ')</option>';
    }
    $o .= '</select></label><noscript><button class="btn btn-sm btn-outline-secondary">Show</button></noscript></form><script nonce="' . rmmH($GLOBALS['csp_nonce'] ?? '') . '">document.querySelectorAll("[data-sec-autosubmit]").forEach(function(s){s.addEventListener("change",function(){s.form.submit();});});</script>';
    if ($profileId < 1) {
        return $o . rivetSecEmpty('history', 'Choose a profile', 'Pick one above to see its revisions.');
    }
    $r = rivetSecApi($ctx, 'GET', ['security_config', 'profiles', $profileId, 'revisions'], ['client_id' => (string) $clientId]);
    if (!$r['ok']) {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($r['error'] !== '' ? $r['error'] : 'Revisions could not be read.') . '</div>';
    }
    $items = is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
    if ($items === []) {
        return $o . rivetSecEmpty('history', 'No revisions yet', 'Publish the draft in the Editor to make the first one.');
    }
    $o .= '<div class="card mb-3"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>#</th><th>Published by</th><th>When</th><th>Fingerprint</th><th>Approval</th><th></th></tr></thead><tbody>';
    foreach ($items as $v) {
        $ap = is_array($v['approval'] ?? null) ? $v['approval'] : [];
        $o .= '<tr><td><strong>' . (int) $v['number'] . '</strong></td><td>' . rmmH((string) ($v['created_by_role'] ?? '')) . '</td><td>' . rmmxWhen($v['created_at'] ?? null) . '</td><td class="font-monospace small">' . rmmH(substr((string) $v['content_hash'], 0, 12)) . '</td><td>'
            . rivetSecCfgStatusPill((string) ($ap['status'] ?? '')) . (($ap['reason'] ?? '') !== '' ? '<div class="small text-muted">' . rmmH((string) $ap['reason']) . '</div>' : '') . '</td><td><a class="btn btn-sm btn-outline-secondary" href="' . $page . '?client_id=' . $clientId . '&profile_id=' . $profileId . '&revision_id=' . (int) $v['id'] . '">View</a></td></tr>';
    }
    $o .= '</tbody></table></div></div>';
    if ($revisionId > 0) {
        $rv = rivetSecApi($ctx, 'GET', ['security_config', 'revisions', $revisionId], ['client_id' => (string) $clientId]);
        if ($rv['ok'] && (int) ($rv['data']['profile_id'] ?? 0) === $profileId) {
            $o .= '<div class="card"><div class="card-header"><h4 class="card-title mb-0">Revision ' . (int) $rv['data']['number'] . '</h4></div><div class="card-body"><pre class="mb-0" style="white-space:pre-wrap">' . rmmH((string) ($rv['data']['body'] ?? '')) . '</pre></div></div>';
        }
    }

    return $o;
}

/** Revisions waiting for a decision, across the department's profiles. */
function rivetSecCfgApprovalsPage(array $ctx, array $clients, int $clientId): string
{
    $page = '/admin/config_approvals.php';
    $o = rmmxHead('check-double', 'Pending approvals', 'A technician\'s revision needs a super administrator or manager. You can never approve or reject your own.', rivetSecClientPicker($page, $clients, $clientId, false));
    $o .= rivetSecCfgSummary($ctx, $clientId);
    if ($clientId < 1) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $q = rivetSecApi($ctx, 'GET', ['security_config', 'revisions'], ['client_id' => (string) $clientId, 'approval' => 'pending', 'limit' => '100']);
    if (!$q['ok']) {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($q['error'] !== '' ? $q['error'] : 'Approvals could not be read.') . '</div>';
    }
    $rows = [];
    foreach (is_array($q['data']['items'] ?? null) ? $q['data']['items'] : [] as $v) {
        $rows[] = [['id' => (int) $v['profile_id'], 'name' => (string) ($v['profile_name'] ?? 'Profile removed'), 'provider' => (string) $v['provider']], $v];
    }
    if ($rows === []) {
        return $o . rivetSecEmpty('check-circle', 'Nothing waiting', 'Revisions that need approval appear here.');
    }
    $decide = rivetSecCan($ctx, 'config.approve', $clientId);
    $return = $page . '?client_id=' . $clientId;
    $o .= '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Profile</th><th>Revision</th><th>Published by</th><th>When</th><th></th></tr></thead><tbody>';
    foreach ($rows as [$p, $v]) {
        $own = (int) ($v['created_by'] ?? 0) === $ctx['uid'];
        $o .= '<tr><td>' . rmmH((string) $p['name']) . '<div class="small text-muted">' . rmmH(rivetSecProvLabel((string) $p['provider'])) . '</div></td><td>#' . (int) $v['number'] . ' <a class="small" href="/admin/config_revisions.php?client_id=' . $clientId . '&profile_id=' . (int) $p['id'] . '&revision_id=' . (int) $v['id'] . '">View</a></td><td>' . rmmH((string) ($v['created_by_role'] ?? '')) . '</td><td>' . rmmxWhen($v['created_at'] ?? null) . '</td><td>';
        if ($own) {
            $o .= '<span class="text-muted small">Your own change: someone else decides.</span>';
        } elseif ($decide) {
            $o .= '<form method="post" action="/agent/post/config_mgmt.php" class="d-flex align-items-center" style="gap:6px">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="client_id" value="' . $clientId . '"><input type="hidden" name="revision_id" value="' . (int) $v['id'] . '">'
                . '<label class="visually-hidden" for="rs' . (int) $v['id'] . '">Reason</label><input class="form-control form-control-sm" id="rs' . (int) $v['id'] . '" name="reason" maxlength="200" placeholder="Reason (optional)">'
                . '<button class="btn btn-sm btn-success" name="action" value="config_revision_approve">Approve</button><button class="btn btn-sm btn-outline-danger" name="action" value="config_revision_reject">Reject</button></form>';
        }
        $o .= '</td></tr>';
    }

    return $o . '</tbody></table></div></div>';
}

// ---------------------------------------------------------------- Configuration management: deployments and drift

function rivetSecDepStatePill(string $s): string
{
    $kind = match ($s) {
        'successful' => 'ok',
        'failed', 'rolled_back' => 'crit',
        'canceled', 'draft', 'offline' => 'off',
        default => 'warn',
    };

    return rivetRmmUiPill($kind, ucfirst(str_replace('_', ' ', $s)));
}

function rivetSecCfgDeploymentsPage(array $ctx, array $clients, int $clientId, int $depId): string
{
    $page = '/admin/config_deployments.php';
    $o = rmmxHead('rocket', 'Deployments', 'A deployment sends one approved revision to chosen computers. With test computers it goes to them first and waits for you to promote it to the rest. Each computer checks the result and reports back.', rivetSecClientPicker($page, $clients, $clientId, false));
    $o .= rivetSecCfgSummary($ctx, $clientId);
    if ($clientId < 1) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $deploy = rivetSecCan($ctx, 'config.deploy', $clientId);
    $return = $page . '?client_id=' . $clientId;
    if ($depId > 0) {
        return $o . rivetSecCfgDeploymentDetail($ctx, $clientId, $depId, $deploy, $page);
    }
    $rv = rivetSecApi($ctx, 'GET', ['security_config', 'revisions'], ['client_id' => (string) $clientId, 'approval' => 'all', 'limit' => '200']);
    $revMap = [];
    foreach ($rv['ok'] && is_array($rv['data']['items'] ?? null) ? $rv['data']['items'] : [] as $v) {
        $revMap[(int) $v['id']] = $v;
    }
    $dl = rivetSecApi($ctx, 'GET', ['security_config', 'deployments'], ['client_id' => (string) $clientId, 'limit' => '50']);
    if (!$dl['ok']) {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($dl['error'] !== '' ? $dl['error'] : 'Deployments could not be read.') . '</div>';
    }
    $rows = [];
    foreach (is_array($dl['data']['items'] ?? null) ? $dl['data']['items'] : [] as $d) {
        $r0 = $revMap[(int) $d['revision_id']] ?? null;
        $rows[] = ['id' => (int) $d['id'], 'state' => (string) $d['state'], 'scheduled_at' => $d['scheduled_at'] ?? '', 'created_at' => $d['created_at'] ?? null, 'number' => $r0['number'] ?? null,
            'name' => $r0 !== null ? ($r0['profile_name'] ?? null) : null, 'provider' => $r0['provider'] ?? ''];
    }
    if ($rows === []) {
        $o .= rivetSecEmpty('rocket', 'No deployments yet', $deploy ? 'Create one below from an approved revision.' : 'Nothing has been deployed for this department.');
    } else {
        $o .= '<div class="card mb-3"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>#</th><th>Profile</th><th>Revision</th><th>State</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($rows as $d) {
            $o .= '<tr><td>' . (int) $d['id'] . '</td><td>' . rmmH((string) ($d['name'] ?? 'Profile removed')) . '<div class="small text-muted">' . rmmH(rivetSecProvLabel((string) ($d['provider'] ?? ''))) . '</div></td><td>' . ($d['number'] !== null ? '#' . (int) $d['number'] : '-') . '</td><td>' . rivetSecDepStatePill((string) $d['state'])
                . (($d['scheduled_at'] ?? '') !== '' && $d['state'] === 'scheduled' ? '<div class="small text-muted">' . rmmxWhen($d['scheduled_at']) . '</div>' : '') . '</td><td>' . rmmxWhen($d['created_at']) . '</td><td><a class="btn btn-sm btn-outline-secondary" href="' . $page . '?client_id=' . $clientId . '&deployment_id=' . (int) $d['id'] . '">Open</a></td></tr>';
        }
        $o .= '</tbody></table></div></div>';
    }
    if (!$deploy) {
        return $o;
    }
    // Create: approved revisions of this department's profiles and the department's computers.
    $revs = [];
    foreach ($revMap as $v) {
        if (in_array((string) ($v['approval']['status'] ?? ''), ['approved', 'not_required'], true)) {
            $revs[] = [['name' => (string) ($v['profile_name'] ?? 'Profile removed'), 'provider' => (string) $v['provider']], $v];
        }
    }
    $devs = [];
    $st = $ctx['mysqli']->prepare("SELECT device_id, hostname FROM endpoint_agent_devices WHERE client_id = ? AND link_state = 'linked' ORDER BY hostname LIMIT 300");
    if ($st) {
        $st->bind_param('i', $clientId);
        $st->execute();
        $res = $st->get_result();
        while ($res && ($row = $res->fetch_assoc())) {
            $devs[(int) $row['device_id']] = (string) $row['hostname'];
        }
        $st->close();
    }
    if ($revs === [] || $devs === []) {
        return $o . '<div class="card"><div class="card-body text-muted">To deploy you need an approved revision (Revisions) and at least one enrolled computer of this department.</div></div>';
    }
    $o .= '<div class="card"><div class="card-header"><h4 class="card-title mb-0">New deployment</h4></div><div class="card-body"><form method="post" action="/agent/post/config_mgmt.php" autocomplete="off">' . rivetRmmAutoHidden($ctx['csrf'], $return)
        . '<input type="hidden" name="action" value="config_deployment_create"><input type="hidden" name="client_id" value="' . $clientId . '"><div class="mb-3"><label class="form-label" for="dp_rev">Revision</label><select class="form-select" id="dp_rev" name="revision_id">';
    foreach ($revs as [$p, $v]) {
        $o .= '<option value="' . (int) $v['id'] . '">' . rmmH((string) $p['name']) . ' (' . rmmH((string) $p['provider']) . ') revision ' . (int) $v['number'] . '</option>';
    }
    $o .= '</select></div><fieldset class="mb-3"><legend class="form-label">Computers</legend><div class="form-text mb-1">Tick "Test first" to send to those computers first; the rest wait until you promote.</div>';
    foreach ($devs as $id => $h) {
        $o .= '<div class="d-flex align-items-center" style="gap:16px"><label class="form-check mb-1"><input class="form-check-input" type="checkbox" name="device_ids[]" value="' . $id . '"><span class="form-check-label">' . rmmH($h !== '' ? $h : 'Device ' . $id) . '</span></label>'
            . '<label class="form-check mb-1 text-muted small"><input class="form-check-input" type="checkbox" name="test_device_ids[]" value="' . $id . '"><span class="form-check-label">Test first</span></label></div>';
    }
    $o .= '</fieldset><button class="btn btn-primary"><i class="fas fa-plus me-1" aria-hidden="true"></i>Create draft deployment</button><div class="form-text">Creating does not send anything. Start it from the deployment page.</div></form></div></div>';

    return $o;
}

function rivetSecCfgDeploymentDetail(array $ctx, int $clientId, int $depId, bool $deploy, string $page): string
{
    $back = '<a class="btn btn-sm btn-outline-secondary mb-3" href="' . $page . '?client_id=' . $clientId . '">All deployments</a>';
    $r = rivetSecApi($ctx, 'GET', ['security_config', 'deployments', $depId], ['client_id' => (string) $clientId]);
    if (!$r['ok']) {
        return $back . '<div class="alert alert-danger" role="alert">' . rmmH($r['error'] !== '' ? $r['error'] : 'That deployment was not found.') . '</div>';
    }
    $d = $r['data'];
    $state = (string) ($d['state'] ?? '');
    $devs = is_array($d['devices'] ?? null) ? $d['devices'] : [];
    $names = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $devs));
    $return = $page . '?client_id=' . $clientId . '&deployment_id=' . $depId;
    $btn = static fn (string $act, string $label, string $cls, array $extra = [], string $confirm = ''): string => rivetRmmAutoActionForm('config_mgmt', $act, ['client_id' => $clientId, 'deployment_id' => $depId] + $extra, $ctx['csrf'], $return, $label, 'btn btn-sm ' . $cls, $confirm);
    $o = $back . '<div class="card mb-3"><div class="card-header d-flex align-items-center"><h4 class="card-title mb-0 me-auto">Deployment #' . $depId . '</h4>' . rivetSecDepStatePill($state) . '</div><div class="card-body">';
    $counts = [];
    foreach ((array) ($d['counts'] ?? []) as $k => $n) {
        $counts[] = rmmH(ucfirst(str_replace('_', ' ', (string) $k))) . ': ' . (int) $n;
    }
    $o .= '<p class="text-muted mb-2">' . ($counts !== [] ? implode(' · ', $counts) : 'No computers.') . '</p>';
    if ($deploy) {
        $o .= '<div class="d-flex flex-wrap" style="gap:8px">';
        if ($state === 'draft') {
            $o .= $btn('config_deployment_start', 'Start', 'btn-primary', [], 'Start this deployment? Computers will be asked to apply the revision.');
        }
        if (in_array($state, ['successful', 'applying', 'verifying', 'queued', 'downloading', 'validating'], true) && array_filter($devs, static fn (array $x): bool => ($x['wave'] ?? '') === 'main' && ($x['state'] ?? '') === 'draft') !== []) {
            $o .= $btn('config_deployment_promote', 'Promote to the rest', 'btn-success', [], 'Promote? The remaining computers will be asked to apply the revision.');
        }
        if (!in_array($state, ['successful', 'failed', 'rolled_back', 'canceled'], true)) {
            $o .= $btn('config_deployment_cancel', 'Cancel', 'btn-outline-danger', [], 'Cancel this deployment? Computers that have not applied it yet will not.');
        }
        $o .= '</div>';
    }
    $o .= '</div></div>';
    if ($devs !== []) {
        $o .= '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Computer</th><th>Wave</th><th>State</th><th>Detail</th><th></th></tr></thead><tbody>';
        foreach ($devs as $x) {
            $did = (int) $x['device_id'];
            $o .= '<tr><td>' . rivetSecDeviceLink($names, $did) . '</td><td>' . rmmH(ucfirst((string) $x['wave'])) . '</td><td>' . rivetSecDepStatePill((string) $x['state']) . '</td><td class="small secx-wrap">' . rmmH((string) ($x['error'] ?? '')) . '</td><td class="text-nowrap">';
            if ($deploy && ($x['state'] ?? '') === 'failed') {
                $o .= $btn('config_deployment_retry', 'Retry', 'btn-outline-secondary', ['device_id' => $did]) . ' ';
            }
            if ($deploy && ($x['state'] ?? '') === 'successful' && ($x['previous_revision_id'] ?? null) !== null) {
                $o .= $btn('config_deployment_rollback', 'Roll back', 'btn-outline-danger', ['device_id' => $did], 'Roll this computer back to its previous revision?');
            }
            $o .= '</td></tr>';
        }
        $o .= '</tbody></table></div></div>' . rivetRmmAutoConfirmModal();
    }

    return $o;
}

function rivetSecCfgDriftPage(array $ctx, array $clients, int $clientId, string $status): string
{
    $page = '/admin/config_drift.php';
    $o = rmmxHead('exchange-alt', 'Drift', 'A computer drifts when the configuration it reports differs from the revision deployed to it. Accept the change to keep it, or ignore it; the next deployment puts the approved revision back.', rivetSecClientPicker($page, $clients, $clientId, false));
    $o .= rivetSecCfgSummary($ctx, $clientId);
    if ($clientId < 1) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $status = in_array($status, ['open', 'accepted', 'ignored', 'resolved', 'all'], true) ? $status : 'open';
    $o .= '<ul class="nav nav-pills mb-3">';
    foreach (['open' => 'Open', 'accepted' => 'Accepted', 'ignored' => 'Ignored', 'resolved' => 'Resolved', 'all' => 'All'] as $k => $l) {
        $o .= '<li class="nav-item"><a class="nav-link' . ($k === $status ? ' active' : '') . '" href="' . $page . '?client_id=' . $clientId . '&status=' . $k . '">' . $l . '</a></li>';
    }
    $o .= '</ul>';
    $r = rivetSecApi($ctx, 'GET', ['security_config', 'drift'], ['client_id' => (string) $clientId, 'status' => $status]);
    if (!$r['ok']) {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($r['error'] !== '' ? $r['error'] : 'Drift could not be read.') . '</div>';
    }
    $items = is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
    if ($items === []) {
        return $o . rivetSecEmpty('check-circle', 'No drift', 'Every computer matches what was deployed to it.');
    }
    $names = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $items));
    $can = rivetSecCan($ctx, 'config.deploy', $clientId);
    $return = $page . '?client_id=' . $clientId . '&status=' . $status;
    $o .= '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Computer</th><th>Expected</th><th>Reported</th><th>Last seen</th><th>State</th><th></th></tr></thead><tbody>';
    foreach ($items as $x) {
        $o .= '<tr><td>' . rivetSecDeviceLink($names, (int) $x['device_id']) . '</td><td class="font-monospace small">' . rmmH(substr((string) $x['expected_hash'], 0, 12)) . '</td><td class="font-monospace small">' . rmmH(substr((string) $x['reported_hash'], 0, 12)) . '</td><td>' . rmmxWhen($x['last_seen'] ?? null) . '</td><td>' . rivetSecCfgStatusPill((string) $x['status']) . '</td><td class="text-nowrap">';
        if ($can && ($x['status'] ?? '') === 'open') {
            $f = ['client_id' => $clientId, 'drift_id' => (int) $x['id']];
            $o .= rivetRmmAutoActionForm('config_mgmt', 'config_drift_accept', $f, $ctx['csrf'], $return, 'Accept', 'btn btn-sm btn-outline-secondary') . ' ' . rivetRmmAutoActionForm('config_mgmt', 'config_drift_ignore', $f, $ctx['csrf'], $return, 'Ignore', 'btn btn-sm btn-outline-secondary');
        }
        $o .= '</td></tr>';
    }

    return $o . '</tbody></table></div></div>';
}


// ---------------------------------------------------------------- ClamAV scan history (RivetCore rc.87: GET clamav/scans)

function rivetSecScansPage(array $ctx, array $clients, int $clientId, array $get): string
{
    $page = '/agent/security_scans.php';
    $o = rivetSecHead($ctx, 'history', 'Scan history', 'Every ClamAV request sent to your computers, newest first: scans, status checks and quarantine jobs, and how each ended. File names and threat names are on the Threat detections and Quarantine tabs.', rivetSecClientPicker($page, $clients, $clientId));
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $kind = in_array($get['kind'] ?? '', ['scan', 'status', 'quarantine'], true) ? (string) $get['kind'] : '';
    $state = in_array($get['state'] ?? '', ['queued', 'running', 'succeeded', 'failed', 'timed_out', 'cancelled', 'expired', 'refused'], true) ? (string) $get['state'] : '';
    $off = isset($get['offset']) && is_string($get['offset']) && ctype_digit($get['offset']) ? min((int) $get['offset'], 100000) : 0;
    $limit = 50;
    $o .= '<form method="get" action="' . $page . '" class="secx-toolbar"><input type="hidden" name="client_id" value="' . $clientId . '">';
    foreach (['kind' => ['Kind', ['scan' => 'Scan', 'status' => 'Status check', 'quarantine' => 'Quarantine'], $kind], 'state' => ['Result', ['queued' => 'Queued', 'running' => 'Running', 'succeeded' => 'Succeeded', 'failed' => 'Failed', 'timed_out' => 'Timed out', 'cancelled' => 'Cancelled', 'expired' => 'Expired', 'refused' => 'Refused'], $state]] as $name => [$label, $opts, $cur]) {
        $o .= '<label class="secx-filter" for="sc_' . $name . '"><span>' . $label . '</span><select class="form-select form-select-sm" id="sc_' . $name . '" name="' . $name . '"><option value="">Any</option>';
        foreach ($opts as $v => $l) {
            $o .= '<option value="' . $v . '"' . ($v === $cur ? ' selected' : '') . '>' . $l . '</option>';
        }
        $o .= '</select></label>';
    }
    $o .= '<button class="btn btn-sm btn-outline-primary"><i class="fas fa-filter me-1" aria-hidden="true"></i>Filter</button></form>';
    $ids = rivetSecScopeIds($ctx, $clientId);
    $items = [];
    $total = 0;
    foreach ($ids as $cid) {
        // One department: Core pages it. Company-wide: take the newest (offset + page) of each department, merge, and cut the page out.
        $q = count($ids) === 1 ? ['limit' => (string) $limit, 'offset' => (string) $off] : ['limit' => (string) min(200, $off + $limit), 'offset' => '0'];
        $q['client_id'] = (string) $cid;
        if ($kind !== '') { $q['kind'] = $kind; }
        if ($state !== '') { $q['state'] = $state; }
        $r = rivetSecApi($ctx, 'GET', ['clamav', 'scans'], $q);
        if (!$r['ok']) {
            if (count($ids) === 1) {
                return $o . '<div class="alert alert-danger" role="alert">' . rmmH($r['error'] !== '' ? $r['error'] : 'Scan history could not be read.') . '</div>';
            }
            continue;
        }
        $got = is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
        foreach ($got as $g) {
            $g['client_id'] = $cid;
            $items[] = $g;
        }
        $total += (int) ($r['data']['total'] ?? count($got));
    }
    if (count($ids) > 1) {
        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['requested_at'] ?? ''), (string) ($a['requested_at'] ?? '')));
        $items = array_slice($items, $off, $limit);
    }
    if ($items === []) {
        return $o . rivetSecEmpty('history', 'Nothing yet', 'Scans and checks appear here after they are requested.', '<a class="btn btn-primary" href="/agent/security_clamav.php">Open ClamAV</a>');
    }
    $names = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $items));
    $o .= '<div class="card"><div class="table-responsive"><table class="table table-vcenter card-table secx-table"><thead><tr><th>Requested</th><th>Computer</th><th>Kind</th><th>Source</th><th>Result</th><th>Files</th><th>Summary</th></tr></thead><tbody>';
    foreach ($items as $x) {
        $st = (string) ($x['state'] ?? '');
        $pill = match ($st) { 'succeeded' => rivetRmmUiPill('ok', 'Succeeded'), 'failed', 'timed_out', 'refused' => rivetRmmUiPill('crit', ucfirst(str_replace('_', ' ', $st))), '' => rivetRmmUiPill('off', 'Unknown'), default => rivetRmmUiPill('warn', ucfirst(str_replace('_', ' ', $st))) };
        $inf = $x['infected_files'] ?? null;
        $o .= '<tr><td>' . rmmxWhen($x['requested_at'] ?? null) . '</td><td>' . rivetSecDeviceLink($names, (int) $x['device_id']) . rivetSecDeptNote($clientId, $clients, (int) $x['client_id']) . '</td><td>' . rmmH(ucfirst((string) $x['kind'])) . '</td><td>' . rmmH(ucfirst((string) ($x['source'] ?? ''))) . '</td><td>' . $pill . '</td><td>'
            . (($x['scanned_files'] ?? null) !== null ? (int) $x['scanned_files'] . ($inf ? ' <span class="text-danger">(' . (int) $inf . ' infected)</span>' : '') : '-') . '</td><td class="small secx-wrap">' . rmmH(mb_substr((string) ($x['summary'] ?? ''), 0, 200)) . '</td></tr>';
    }
    $o .= '</tbody></table></div></div>';
    $base = $page . '?' . http_build_query(array_filter(['client_id' => $clientId, 'kind' => $kind, 'state' => $state], static fn ($v): bool => $v !== '' && $v !== null));
    $o .= '<div class="d-flex mt-2" style="gap:8px">' . ($off > 0 ? '<a class="btn btn-sm btn-outline-secondary" href="' . $base . '&offset=' . max(0, $off - $limit) . '">Newer</a>' : '')
        . ($off + $limit < $total ? '<a class="btn btn-sm btn-outline-secondary" href="' . $base . '&offset=' . ($off + $limit) . '">Older</a>' : '') . '<span class="text-muted small align-self-center">' . $total . ' in all</span></div>';

    return $o;
}
