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
        $r = rivetRmmAutoApi($ctx['mysqli'], $ctx['uid'], $ctx['name'], $method, $segments, $query, $body);
        $r['error'] = rivetSecWording((string) $r['error']);

        return $r;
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
    $o = ($editable ? '' : rivetSecTabs('security', rivetSecSecurityCounts($ctx, 0))) . rmmxHead('shield-alt', $editable ? 'Security connections' : 'Wazuh', 'One Wazuh manager serves the whole company. Rivet reads its health, agents and findings, and changes nothing on the manager except groups (administrators only). Agents are matched to computers by host name.');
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
    $state = rivetSecWazuhState($ctx['mysqli'], $h, rivetSecWazuhSynced($ctx['mysqli']));
    $statusPill = rivetRmmUiPill($state['tone'], $state['label']);
    $return = '/admin/settings_security_connections.php';
    $canWrite = $vm['super'];

    if ($cur !== null) {
        $o .= rivetSecSchedulerNotice($ctx['mysqli'], ['security_providers', 'wazuh']) . rivetSecWazuhHold($ctx, $editable ? $return : '/agent/security_wazuh.php');
    }

    // ---- Status card: what is connected right now and the two buttons that check it.
    $o .= '<div class="card mb-3"><div class="card-header d-flex align-items-center flex-wrap" style="gap:.5rem"><h4 class="card-title mb-0 me-auto"><i class="fas fa-heartbeat text-secondary me-2" aria-hidden="true"></i>Connection status</h4>'
        . ($editable && $canWrite && $cur !== null && $enabled ? rivetRmmAutoActionForm('security', 'wazuh_sync_now', ['provider' => 'wazuh', 'scope' => 'global'], $ctx['csrf'], $return, '<i class="fas fa-sync me-1" aria-hidden="true"></i>Sync now', 'btn btn-sm btn-primary', '', 'Checks the manager and matches its agents to computers now, instead of waiting for the schedule') : '')
        . ($editable && $canWrite && $cur !== null ? rivetRmmAutoActionForm('security', 'test_integration', ['provider' => 'wazuh', 'scope' => 'global'], $ctx['csrf'], $return, '<i class="fas fa-plug me-1" aria-hidden="true"></i>Test connection', 'btn btn-sm btn-outline-primary', '', 'Asks the manager for its health now') : '')
        . '</div><div class="card-body">';
    if ($cur === null) {
        $o .= rmmxEmpty('plug', 'Wazuh is not connected', $editable ? ($canWrite ? 'Fill in the steps below. Rivet needs the manager API address and an API user; the indexer is optional.' : 'A super administrator sets up the connection.') : 'An administrator sets it up under Administration > Settings > Security connections.',
            !$editable && !empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_security_connections.php">Set up the connection</a>' : '');
    } else {
        $o .= '<dl class="secx-live mb-0"><div><dt>Status</dt><dd>' . $statusPill . '</dd></div><div><dt>Manager</dt><dd><code>' . $mgr . '</code></dd></div>'
            . '<div><dt>Last check</dt><dd>' . ($h !== null && !empty($h['checked_at']) ? rmmxWhen($h['checked_at']) : '<span class="text-muted">never</span>') . '</dd></div>'
            . rivetSecWazuhSyncRows($ctx)
            . ($h !== null && (string) ($h['message'] ?? '') !== '' ? '<div style="grid-column:1/-1"><dt>Message</dt><dd class="fw-normal">' . rmmH(rivetSecWording((string) $h['message'])) . '</dd></div>' : '') . '</dl>'
            . (!$editable && !empty($GLOBALS['session_is_admin']) ? '<p class="mt-3 mb-0"><a class="btn btn-sm btn-outline-primary" href="/admin/settings_security_connections.php"><i class="fas fa-cog me-1" aria-hidden="true"></i>Change the connection</a></p>' : '');
    }
    $o .= '</div></div>';
    if (!$editable && $cur !== null && $enabled && $vm['super'] && rivetSecWazuhSyncState($ctx) === null) {
        $o .= '<div class="alert alert-info d-flex flex-wrap align-items-center" role="status" style="gap:.75rem"><span class="me-auto">No sync has run yet, so no agent is matched to a computer.</span>'
            . rivetRmmAutoActionForm('security', 'wazuh_sync_now', ['provider' => 'wazuh', 'scope' => 'global'], $ctx['csrf'], '/agent/security_wazuh.php', '<i class="fas fa-sync me-1" aria-hidden="true"></i>Sync now', 'btn btn-sm btn-primary') . '</div>';
    }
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
        'manager_url' => 'The Wazuh server API, for example https://wazuh.example.local:55000. Wazuh 5.0.0 or newer is required.',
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
        . '<div class="secx-actionbar"><button type="submit" class="btn btn-primary"><i class="fas fa-save me-1" aria-hidden="true"></i>' . ($cur === null ? 'Connect' : 'Save changes') . '</button><span class="text-muted small">' . ($cur === null ? 'Test connection appears after connecting.' : 'Then use Test connection above.') . '</span>'
        . '</div></form>'
        // its own form, after the settings form: a form inside a form is dropped by the browser, and its action then went out with "Save changes"
        . ($cur !== null ? '<div class="text-end mb-3">' . rivetRmmAutoActionForm('security', 'delete_integration', ['provider' => 'wazuh', 'scope' => 'global'], $ctx['csrf'], $return, '<i class="fas fa-trash me-1" aria-hidden="true"></i>Remove connection', 'btn btn-outline-danger', 'Remove the Wazuh connection? Stored passwords are deleted and Wazuh stops being read for every department. Linked agents and findings stay.') . '</div>' . rivetRmmAutoConfirmModal() : '');
    if ($cur !== null && $enabled) {
        $o .= '<div class="card mt-3"><div class="card-body"><div class="secx-step"><div class="secx-step-n" aria-hidden="true">5</div><div class="secx-step-b"><h5 class="secx-step-h">Match computers</h5><p class="secx-step-d">Wazuh agents are matched to RivetIT computers by host name across the whole company. A host name that fits computers of two departments is listed for review and never linked; an agent with no computer of that name is listed and never creates one. This also runs by itself every 15 minutes.</p>'
            . rivetRmmAutoActionForm('security', 'wazuh_sync', ['client_id' => 0], $ctx['csrf'], $return, '<i class="fas fa-link me-1" aria-hidden="true"></i>Link agents', 'btn btn-outline-primary', '', 'Match every Wazuh agent to the computer with the same host name. Nothing is created.')
            . ' <a class="btn btn-link" href="/agent/security_agents.php">View managed agents</a></div></div></div></div>';
    }
    $o .= rivetSecWazuhDecisions($ctx, $return);

    return $o;
}

// ---------------------------------------------------------------- Overview, Findings, Threats

/** Severity (critical, high, medium, low, info) as an icon-and-word pill. */
function rivetSecSevPill(string $sev): string
{
    return match ($sev) {
        'critical' => rivetRmmUiPill('crit', 'Critical', 'rmmx-pill-sev-critical'),
        'high' => rivetRmmUiPill('warn', 'High', 'rmmx-pill-sev-high'),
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

/** Core's mark of a ClamAV detection, in words; '' for anything else. */
function rivetSecMarkWords(string $mark): string
{
    return match ($mark) {
        'confirmed' => 'Confirmed: the agent proved it with a second scan of that file.',
        'unverified' => 'Unverified: the agent has not proven that this file holds it.',
        'unlisted' => 'Not listed: the computer has detections the scan could not list.',
        default => '',
    };
}

function rivetSecMarkPill(string $mark): string
{
    $label = ['confirmed' => 'Confirmed', 'unverified' => 'Unverified', 'unlisted' => 'Not listed'][$mark] ?? '';

    return $label === '' ? '' : ' <span title="' . rmmH(rivetSecMarkWords($mark)) . '">' . rivetRmmUiPill($mark === 'confirmed' ? 'ok' : 'warn', $label) . '</span>';
}

/**
 * How many of the open ClamAV detections on this list are not proven, in words above it.
 *
 * @param list<array<string,mixed>> $rows finding rows
 */
function rivetSecUnprovenNote(array $rows): string
{
    $open = array_values(array_filter($rows, static fn (array $x): bool => ($x['provider'] ?? '') === 'clamav' && ($x['kind'] ?? '') !== RIVET_SEC_RESULT_LOST
        && in_array((string) ($x['status'] ?? ''), ['open', 'acknowledged'], true)));
    $unproven = 0;
    foreach (array_slice($open, 0, 200) as $x) {
        $unproven += rivetSecClamavFacts($x)['mark'] === 'confirmed' ? 0 : 1;
    }
    if ($unproven === 0) {
        return '';
    }

    return '<div class="alert alert-warning py-2" role="status">' . (count($open) > 200 ? 'At least ' : '') . $unproven . ' of ' . count($open) . ' open ClamAV detection' . (count($open) === 1 ? '' : 's')
        . ($unproven === 1 ? ' is' : ' are') . ' not confirmed. A scan by an up-to-date agent confirms what is really there.</div>';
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
    foreach (array_chunk($ids, 500) as $chunk) {
        $r = mysqli_query($mysqli, 'SELECT device_id, hostname, asset_id FROM endpoint_agent_devices WHERE device_id IN (' . implode(',', $chunk) . ')');
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            $out[(int) $row['device_id']] = ['hostname' => (string) $row['hostname'], 'asset_id' => (int) $row['asset_id']];
        }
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
        $legend .= '<li class="' . ($n === 0 ? 'is-zero' : '') . '"><a href="/agent/security_findings.php?severity=' . $k . '&status=open' . $clientQuery . '"><span class="secx-dot ' . RIVET_SEC_SEV_CLASS[$k] . '" aria-hidden="true"></span>' . rmmH(ucfirst($k)) . '<strong>' . $n . '</strong></a></li>';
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
        $rows .= '<div class="secx-tool"><div class="secx-tool-head"><span>' . rmmH(rivetSecProvLabel((string) $prov)) . '</span><span class="text-muted small">' . (int) ($x['total'] ?? array_sum($p)) . ' open' . (($cd = (int) ($covByProvider[$prov] ?? 0)) > 0 ? ' &middot; ' . $cd . ($cd === 1 ? ' device' : ' devices') : '') . '</span></div>' . $bar($p, array_sum($p)) . '</div>';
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
    $o = rivetSecTabs('security', rivetSecSecurityCounts($ctx, $vm['client_id'])) . rivetSecPageHead('shield-alt', 'Security overview', 'How the security tools on your endpoints are doing: connections, coverage, open findings and stale signatures. Read from what the tools last reported; nothing here calls a provider.');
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
    // one company-wide connection is one row and one state, not a row per department
    $global = [];
    $own = [];
    $gr = mysqli_query($ctx['mysqli'], 'SELECT client_id, provider, enabled FROM security_integration');
    while ($gr && ($g = mysqli_fetch_assoc($gr))) {
        if ((int) $g['client_id'] === 0) {
            if ((int) $g['enabled'] === 1) {
                $global[] = (string) $g['provider'];
            }
        } else {
            $own[(string) $g['provider']][] = (int) $g['client_id'];
        }
    }
    $providers = rivetSecOneRowPerConnection($providers, $global, $own);
    $ps = ['ok' => count(array_filter($providers, static fn (array $p): bool => ($p['status'] ?? '') === 'ok')), 'down' => count(array_filter($providers, static fn (array $p): bool => ($p['status'] ?? '') === 'down')), 'degraded' => count(array_filter($providers, static fn (array $p): bool => ($p['status'] ?? '') === 'degraded'))];
    $o .= rivetSecSchedulerNotice($ctx['mysqli'], ['security_providers']) . rivetSecWazuhHold($ctx, $page);
    if ($providers === [] && (int) ($cov['devices_covered'] ?? 0) === 0 && (int) ($fin['open_total'] ?? 0) === 0) {
        $wz = rivetSecWazuhState($ctx['mysqli'], null, rivetSecWazuhSynced($ctx['mysqli']));
        return $o . rivetSecEmpty('shield-alt', $wz['key'] === 'none' ? 'Nothing connected yet' : 'No results yet',
            $wz['key'] === 'none' ? 'Connect Wazuh, or switch on ClamAV, and the first results appear here.' : 'Wazuh is set up (' . strtolower($wz['label']) . '). Results appear after the next check.',
            '<a class="btn btn-primary" href="/agent/security_wazuh.php">Open Wazuh</a> <a class="btn btn-outline-secondary" href="/agent/security_clamav.php">Open ClamAV</a>');
    }
    $down = (int) ($ps['down'] ?? 0) + (int) ($ps['degraded'] ?? 0);
    $pct = $cov['percent'] ?? null;
    // no tile for connections when there are none, and none for "devices covered": it counted computers that only answered, next to the ClamAV numbers below
    $o .= rmmxKpiGrid(array_merge(count($providers) > 0 ? [['icon' => 'fa-plug', 'value' => (string) (int) ($ps['ok'] ?? 0) . '/' . count($providers), 'label' => 'Connections healthy', 'tone' => $down > 0 ? 'warn' : ((int) ($ps['ok'] ?? 0) === count($providers) ? 'ok' : ((int) ($ps['ok'] ?? 0) === 0 ? 'neutral' : 'warn')), 'sub' => $down > 0 ? $down . ' need attention' : '']] : [], [
        ['icon' => 'fa-bug', 'value' => (string) (int) ($sev['critical'] ?? 0), 'label' => 'Critical findings', 'tone' => (int) ($sev['critical'] ?? 0) > 0 ? 'danger' : 'neutral', 'sub' => (int) ($sev['high'] ?? 0) > 0 ? (int) $sev['high'] . ' high' : ''],
        ['icon' => 'fa-clipboard-list', 'value' => (string) (int) ($fin['open_total'] ?? 0), 'label' => 'Open findings', 'tone' => 'neutral'],
        ['icon' => 'fa-hourglass-half', 'value' => (string) (int) ($stale['signatures_count'] ?? 0), 'label' => 'Stale signatures', 'tone' => (int) ($stale['signatures_count'] ?? 0) > 0 ? 'warn' : 'neutral',
            'sub' => (int) ($stale['rules_count'] ?? 0) > 0 ? (int) $stale['rules_count'] . ' stale rule sets' : ''],
    ]));
    $pass = rivetSecLastStatusPass($ctx['mysqli']);
    $o .= '<p class="small text-muted mb-3"><i class="fas fa-sync-alt me-1" aria-hidden="true"></i>ClamAV status pass: ' . ($pass !== null ? 'last ran ' . rmmH(strip_tags(rivetRmmAutoUtc($pass))) . '; it runs every 15 minutes and asks computers that never answered, or last answered over a day ago.' : 'has not run yet (it runs every 15 minutes once ClamAV is switched on and a computer reports ClamAV support).') . '</p>';
    $q = $vm['client_id'] > 0 ? '&client_id=' . $vm['client_id'] : '';
    $clam = rivetSecClamavBreakdown($ctx['mysqli'], $vm['client_id'] > 0 ? [$vm['client_id']] : array_keys($clients));
    if (is_array($cov['by_provider'] ?? null) && isset($cov['by_provider']['clamav'])) {
        $cov['by_provider']['clamav'] = $clam['installed'];   // installed, not merely answered
    }
    $o .= rivetSecClamavLine($clam, !empty($GLOBALS['session_is_admin'])) . rivetSecWazuhCoverage($cov);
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
        $t = '<div class="table-responsive"><table class="table table-vcenter card-table secx-table stack-cards"><thead><tr><th>Applies to</th><th>Provider</th><th>State</th><th>Checked</th><th>Message</th></tr></thead><tbody>';
        foreach ($providers as $p) {
            $t .= '<tr><td>' . ((int) $p['client_id'] === 0 ? 'Company-wide' : $cname((int) $p['client_id'])) . '</td><td>' . rmmH(ucfirst((string) $p['provider'])) . (empty($p['enabled']) ? ' <span class="text-muted small">(disabled)</span>' : '') . '</td><td>' . ((int) $p['client_id'] === 0 && $p['provider'] === 'wazuh'
                    ? rivetRmmUiPill(($wzs = rivetSecWazuhState($ctx['mysqli'], $p, rivetSecWazuhSynced($ctx['mysqli'])))['tone'], $wzs['label'])
                    : rivetSecHealthPill((string) ($p['status'] ?? 'unknown')))
                . (!empty($p['stale']) ? ' <span class="small text-muted">out of date</span>' : '') . '</td><td>' . rmmxWhen($p['checked_at'] ?? null) . '</td><td class="small secx-wrap">' . rmmH(rivetSecWording((string) ($p['message'] ?? ''))) . '</td></tr>';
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
    $viewable = [];
    foreach ($ids as $cid) {
        // detections: Core only answers whether this department may be viewed; the list itself is read in full below
        $q = ['client_id' => (string) $cid, 'limit' => $threats ? '1' : (string) $per];   // the page filters, sorts and pages what Core returns
        $r = rivetSecApi($ctx, 'GET', ['security_findings'], $q);
        if (!$r['ok']) {
            if (count($ids) === 1) {
                $vm['error'] = $r['error'] !== '' ? $r['error'] : 'Findings could not be read.';

                return $vm;
            }
            continue;   // company-wide: a department Core refuses or cannot read is left out, the rest still show
        }
        $viewable[] = (int) $cid;
        if ($threats) {
            continue;
        }
        $got = is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
        $vm['capped'] = $vm['capped'] || count($got) >= $per;
        array_push($items, ...$got);
    }
    if ($threats) {
        $found = rivetSecDetections($ctx['mysqli'], $viewable, RIVET_SEC_THREAT_KINDS, $f['status'] !== '' ? [$f['status']] : (isset($get['status']) ? RIVET_SEC_STATUSES : ['open', 'acknowledged']));
        $items = $found['items'];
        $vm['capped'] = $found['capped'];
    }
    $rank = array_flip(RIVET_SEC_SEVERITIES);
    usort($items, static fn (array $a, array $b): int => [$rank[$a['severity'] ?? 'info'] ?? 9, (string) ($b['last_seen'] ?? '')] <=> [$rank[$b['severity'] ?? 'info'] ?? 9, (string) ($a['last_seen'] ?? '')]);   // most severe first, newest first
    $vm['items'] = $threats ? $items : array_slice($items, 0, 600);   // detections are never cut here; the list pages them
    $vm['capped'] = $vm['capped'] || (!$threats && count($items) > 600);

    return $vm;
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
    // The same states as the strip and the connection card: without a connection that is switched on there are no agents to ask for.
    if (in_array(rivetSecWazuhState($ctx['mysqli'], null, false)['key'], ['none', 'off'], true)) {
        $vm['none'] = true;

        return $vm;
    }
    // Each department is a live read of the manager: with several, the company-wide view asks only when told to.
    if ($clientId === 0 && count($ids) > 1 && !isset($_GET['agents'])) {
        $vm['deferred'] = true;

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
    if (count($ids) > 1) {
        $vm['groups'] = rivetSecGroupCounts($vm['groups'], $vm['agents']);
    }
    usort($vm['agents'], static fn (array $x, array $y): int => strcasecmp((string) ($x['name'] ?? ''), (string) ($y['name'] ?? '')));
    $vm['capped'] = count($vm['agents']) > 500;
    $vm['agents'] = array_slice($vm['agents'], 0, 500);

    return $vm;
}

/**
 * Under one company-wide connection Core counts a group per department, so the list read from the first department is only that department's. Across departments
 * the count is taken from the agents listed; a larger number the manager itself reports is kept.
 *
 * @param list<array<string,mixed>> $groups
 * @param list<array<string,mixed>> $agents
 * @return list<array{name:string,agent_count:int}>
 */
function rivetSecGroupCounts(array $groups, array $agents): array
{
    $listed = [];
    foreach ($agents as $a) {
        foreach (is_array($a['groups'] ?? null) ? $a['groups'] : [] as $g) {
            $listed[(string) $g] = ($listed[(string) $g] ?? 0) + 1;
        }
    }
    $out = [];
    foreach ($groups as $g) {
        $out[(string) ($g['name'] ?? '')] = max((int) ($g['agent_count'] ?? 0), $listed[(string) ($g['name'] ?? '')] ?? 0);
    }
    foreach ($listed as $name => $n) {
        $out[$name] = max($out[$name] ?? 0, $n);
    }
    unset($out['']);
    ksort($out);

    return array_map(static fn (string $name, int $n): array => ['name' => $name, 'agent_count' => $n], array_map('strval', array_keys($out)), array_values($out));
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


/** Display name of a security tool id. */
function rivetSecProvLabel(string $id): string
{
    return ['clamav' => 'ClamAV', 'wazuh' => 'Wazuh'][$id] ?? ucfirst($id);
}

// ---------------------------------------------------------------- Configuration management: profiles, editor, revisions, approvals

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





// ---------------------------------------------------------------- Configuration management: deployments and drift






// ---------------------------------------------------------------- ClamAV scan history (RivetCore rc.87: GET clamav/scans)

require_once __DIR__ . '/security_pages.php';
require_once __DIR__ . '/security_sync.php';
require_once __DIR__ . '/security_wazuh.php';
require_once __DIR__ . '/security_guards.php';
require_once __DIR__ . '/security_status.php';
