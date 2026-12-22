<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Form posts of the Security pages (RivetCore rc.86): save_integration, delete_integration, test_integration (the per-client connection of a provider) set_finding_status, finding_quarantine, the Wazuh actions (wazuh_sync, wazuh_group_create, wazuh_group_assign), and the ClamAV actions (clamav_status, clamav_scan, quarantine_restore, quarantine_false_positive, quarantine_delete).
 *
 * A direct endpoint like agent/post/rmm_patch.php: the prologue checks POST, CSRF, the module and the `security_config` switch; every action then calls RivetCore's technician API as
 * the signed-in user, which decides again (the provider's switch, rmm.device.view, the client scope, security.manage, the super-admin rule of allowed_networks, audit).
 * Secrets are only ever sent, never read back. Browser forms get a flash message and a redirect; a request that asks for JSON gets JSON.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_ui.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_sync.php';

$ctx = rivetRmmAutoPostBegin($mysqli, 'security_config', (int) $session_user_id, (string) $session_name);
$ctx['mysqli'] = $mysqli;
$ret = $ctx['return'];
$action = rivetRmmAutoStr('action', 40);
$provider = rivetRmmAutoStr('provider', 20);
$client = rivetRmmAutoInt('client_id') ?? 0;
$globalScope = rivetRmmAutoStr('scope', 10) === 'global';   // a company-wide connection (Core rc.88): no department, `scope=global` in the query
// A department id the person cannot see is refused before anything is read or counted for it.
if (!rivetSecClientVisible(rivetRmmLogClients($mysqli, $ctx['uid']), $client)) {
    rivetRmmAutoDone(['ok' => false, 'status' => 404, 'error' => 'That department was not found.'], '', $ret);
}
if ($action === 'set_finding_status') {
    $fid = rivetRmmAutoInt('finding_id') ?? 0;
    $to = rivetRmmAutoStr('status', 20);
    if ($client < 1 || $fid < 1 || !in_array($to, ['open', 'acknowledged', 'resolved', 'ignored'], true)) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'That finding or status is not valid.'], '', $ret);
    }
    $r = rivetSecApi($ctx, 'POST', ['security_findings', $fid, 'status'], [], ['client_id' => $client, 'status' => $to]);
    rivetRmmAutoDone($r, !empty($r['data']['changed']) ? 'Finding marked ' . $to . '.' : 'It already had that status.', $ret);
}
if ($action === 'finding_quarantine') {
    // Quarantine the file a ClamAV finding names (RivetCore rc.87). The path never comes from this form: Core takes it from the finding itself.
    $fid = rivetRmmAutoInt('finding_id') ?? 0;
    if ($client < 1 || $fid < 1) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a finding first.'], '', $ret);
    }
    $r = rivetSecApi($ctx, 'POST', ['clamav', 'findings', $fid, 'quarantine'], [], ['client_id' => $client]);
    rivetRmmAutoDone($r, 'Quarantine requested. The computer answers at its next check-in; the finding is resolved when it confirms.', $ret);
}
if (($action === 'clamav_status' || $action === 'clamav_status_all') && lookupUserPermission('module_rmm') < 2) {
    rivetRmmAutoDone(['ok' => false, 'status' => 403, 'error' => 'Checking a computer needs more than read-only remote management access.'], '', $ret);
}
if ($action === 'clamav_status_all') {
    // One signed clamav_status job per enrolled computer of the department in view (or of every department the user may see). Core checks the switch, the Jobs switch,
    // security.view and the department on each; a computer that cannot take the job is counted with the first reason Core gave.
    $ids = $client > 0 ? [$client] : array_keys(rivetRmmLogClients($mysqli, $ctx['uid']));
    $queued = 0;
    $waiting = 0;
    $refused = 0;
    $why = '';
    $total = 0;
    if ($ids !== []) {
        $q = mysqli_query($mysqli, 'SELECT device_id FROM endpoint_agent_devices WHERE client_id IN (' . implode(',', array_map('intval', $ids)) . ') AND revoked_at IS NULL AND retired_at IS NULL ORDER BY device_id LIMIT 1000');
        while ($q && ($row = mysqli_fetch_assoc($q))) {
            ++$total;
            $r = rivetSecApi($ctx, 'POST', ['clamav', 'devices', (int) $row['device_id'], 'status']);
            if (!$r['ok']) {
                ++$refused;
                $why = $why !== '' ? $why : rtrim($r['error'] !== '' ? $r['error'] : 'refused', '.');
            } elseif (!empty($r['data']['skipped'])) {
                ++$waiting;
            } else {
                ++$queued;
            }
        }
    }
    $msg = $total === 0 ? 'There are no enrolled computers to check.' : 'Check requested on ' . $queued . ' of ' . $total . ' computers' . ($waiting > 0 ? ' (' . $waiting . ' already had one waiting)' : '') . ($refused > 0 ? ', ' . $refused . ' could not take it: ' . $why : '') . ($queued + $waiting > 0 ? '. Each answers at its next check-in.' : '. Nothing was queued: if the reason is that the agent does not support it, build and publish a newer agent (Administration > Endpoint agent > Agent updates) and let the computers update.');
    rivetRmmAutoDone(['ok' => $total === 0 || $queued + $waiting > 0, 'status' => $queued + $waiting > 0 || $total === 0 ? 200 : 422, 'data' => [], 'error' => $msg], $msg, $ret);
}
if (in_array($action, ['clamav_status', 'clamav_scan', 'quarantine_restore', 'quarantine_false_positive', 'quarantine_delete'], true)) {
    // ClamAV (RivetCore rc.86): signed jobs queued through Core's routes, which check the clamav switch, the device's own client, the scope and security.manage.
    $queued = static fn (array $r): string => !empty($r['data']['skipped']) ? 'A job for this computer is already waiting. Its answer arrives at the next check-in.' : 'Requested. The computer answers at its next check-in.';
    $dev = rivetRmmAutoInt('device_id') ?? 0;
    $item = rivetRmmAutoInt('item_id') ?? 0;
    if ($action === 'clamav_status' || $action === 'clamav_scan') {
        if ($dev < 1) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a computer first.'], '', $ret);
        }
        if ($action === 'clamav_status') {
            $r = rivetSecApi($ctx, 'POST', ['clamav', 'devices', $dev, 'status']);
            rivetRmmAutoDone($r, $queued($r), $ret);
        }
        $paths = array_values(array_filter(array_map('trim', preg_split('/\R/', mb_substr(rivetRmmAutoStr('paths', 4000), 0, 4000)) ?: []), static fn (string $x): bool => $x !== ''));
        if ($paths === []) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Enter at least one folder to scan.'], '', $ret);
        }
        $r = rivetSecApi($ctx, 'POST', ['clamav', 'devices', $dev, 'scan'], [], ['paths' => array_slice($paths, 0, 20), 'recursive' => !empty($_POST['recursive'])]);
        rivetRmmAutoDone($r, $queued($r), $ret);
    }
    if ($client < 1 || $item < 1) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose an item first.'], '', $ret);
    }
    $op = substr($action, strlen('quarantine_'));   // restore | false_positive | delete
    $r = rivetSecApi($ctx, 'POST', ['clamav', 'quarantine', $item, $op], [], ['client_id' => $client]);
    rivetRmmAutoDone($r, $queued($r), $ret);
}
$decisions = ['wazuh_accept_rebuild', 'wazuh_hidden_restore', 'wazuh_hidden_discard', 'wazuh_suggestion_confirm', 'wazuh_suggestion_reject', 'wazuh_unlink', 'wazuh_link_manual'];
if (in_array($action, $decisions, true)) {
    // Company-wide decisions about which agent is which computer (RivetCore): administrators here; Core checks the switch, the abilities and the audit again.
    if (empty($session_is_admin)) {
        rivetRmmAutoDone(['ok' => false, 'status' => 403, 'error' => 'Only an administrator can decide about Wazuh links.'], '', $ret);
    }
    $device = rivetRmmAutoInt('device_id') ?? 0;
    $pair = rivetRmmAutoInt('suggestion_id') ?? 0;
    $agentId = rivetRmmAutoStr('agent_id', 64);
    if ($action === 'wazuh_link_manual') {
        if (ctype_digit($agentId)) {
            $agentId = str_pad($agentId, 3, '0', STR_PAD_LEFT);   // Wazuh writes ids as 001, 002, ...
        }
        if (mysqli_num_rows(mysqli_query($mysqli, 'SELECT 1 FROM security_wazuh_link WHERE client_id = ' . (int) $client . ' AND device_id = ' . (int) $device . ' AND suspended_at IS NULL')) > 0) {
            rivetRmmAutoDone(['ok' => false, 'status' => 409, 'error' => 'This computer is already linked. Unlink it first (Security > Managed agents).'], '', $ret);
        }
    }
    $r = match ($action) {
        'wazuh_accept_rebuild' => rivetSecApi($ctx, 'POST', ['wazuh', 'accept_rebuild'], [], ['client_id' => 0]),
        'wazuh_hidden_restore' => rivetSecApi($ctx, 'POST', ['wazuh', 'hidden_links', $device, 'restore'], [], ['client_id' => $client]),
        'wazuh_hidden_discard' => rivetSecApi($ctx, 'POST', ['wazuh', 'hidden_links', $device, 'discard'], [], ['client_id' => $client]),
        'wazuh_suggestion_confirm' => rivetSecApi($ctx, 'POST', ['wazuh', 'suggestions', $pair, 'confirm']),
        'wazuh_suggestion_reject' => rivetSecApi($ctx, 'POST', ['wazuh', 'suggestions', $pair, 'reject']),
        'wazuh_unlink' => rivetSecApi($ctx, 'POST', ['wazuh', 'devices', $device, 'unlink'], [], ['client_id' => $client]),
        'wazuh_link_manual' => rivetSecApi($ctx, 'POST', ['wazuh', 'devices', $device, 'link'], [], ['client_id' => $client, 'agent_id' => $agentId]),
    };
    // Say which agent the computer is now linked to, as Core reports it, so a wrong id is noticed at once.
    $linked = '';
    if ($action === 'wazuh_link_manual' && $r['ok']) {
        $linked = 'Linked agent id ' . $agentId . '. Check its name under Security > Managed agents.';
        $list = rivetSecApi($ctx, 'GET', ['wazuh', 'agents'], ['client_id' => (string) $client]);
        foreach ($list['ok'] && is_array($list['data']['items'] ?? null) ? $list['data']['items'] : [] as $a) {
            if ((int) ($a['device_id'] ?? 0) === $device) {
                $linked = 'Linked to agent ' . $a['name'] . ' (' . ((string) ($a['ip'] ?? '') !== '' ? $a['ip'] : 'no address') . ', id ' . $a['id'] . '). Unlink it if that is not this computer.';
            }
        }
    }
    rivetRmmAutoDone($r, match ($action) {
        'wazuh_accept_rebuild' => 'Accepted. ' . (int) ($r['data']['adopted'] ?? 0) . ' links were taken over, ' . (int) ($r['data']['waiting'] ?? 0) . ' are waiting for your confirmation under Administration > Settings > Security connections.',
        'wazuh_hidden_restore' => 'Link restored; its findings are shown again.',
        'wazuh_hidden_discard' => 'Link discarded.',
        'wazuh_suggestion_confirm' => 'Linked.',
        'wazuh_link_manual' => $linked,
        'wazuh_suggestion_reject' => 'Not linked. You can still link it later.',
        'wazuh_unlink' => 'Unlinked. To undo, choose Link for this pair under Administration > Settings > Security connections.',
    }, $ret);
}
if (in_array($action, ['wazuh_sync', 'wazuh_group_create', 'wazuh_group_assign'], true)) {
    // Wazuh management (RivetCore rc.86): the switch, client scope, security.manage (sync) or wazuh.manager.edit (groups) are Core's; a manager that does not answer is a sentence.
    if ($action === 'wazuh_sync' && $client < 1) {
        // Company-wide: Core links one department's computers per call, so ask once per department the user may see and combine the answers. An agent is unmatched
        // only when no department had a computer of that name.
        $linked = 0;
        $already = 0;
        $ambiguous = [];
        $unmatched = null;
        $answered = 0;
        $last = ['ok' => false, 'status' => 502, 'data' => [], 'error' => 'The Wazuh manager did not answer.'];
        foreach (array_keys(rivetRmmLogClients($mysqli, $ctx['uid'])) as $cid) {
            $r = rivetSecApi($ctx, 'POST', ['wazuh', 'sync'], [], ['client_id' => $cid]);
            if (!$r['ok']) {
                $last = $r;
                continue;
            }
            ++$answered;
            $d = $r['data'];
            $linked += is_array($d['linked'] ?? null) ? count($d['linked']) : 0;
            $already += is_array($d['already_linked'] ?? null) ? count($d['already_linked']) : 0;
            foreach (is_array($d['ambiguous'] ?? null) ? $d['ambiguous'] : [] as $id => $x) {
                $ambiguous[(string) $id] = true;
            }
            $u = is_array($d['unmatched'] ?? null) ? $d['unmatched'] : [];
            $unmatched = $unmatched === null ? $u : array_intersect_key($unmatched, $u);
        }
        if ($answered === 0) {
            rivetRmmAutoDone($last, '', $ret);
        }
        $unmatched ??= [];
        $names = array_values(array_filter(array_map('strval', $unmatched), static fn (string $n): bool => $n !== ''));
        rivetRmmAutoDone(['ok' => true, 'status' => 200, 'data' => [], 'error' => ''], 'Linked ' . $linked . ', already linked ' . $already . '. Needs a look: ' . count($ambiguous) . ' with a host name that fits computers of more than one department, ' . count($unmatched) . ' with no computer of that name'
            . ($names !== [] ? ' (' . implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ', ...' : '') . ')' : '') . '.', $ret);
    }
    if ($client < 1) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a department first.'], '', $ret);
    }
    if ($action === 'wazuh_sync') {
        $r = rivetSecApi($ctx, 'POST', ['wazuh', 'sync'], [], ['client_id' => $client]);
        $d = $r['data'];
        $n = static fn (string $k): int => is_array($d[$k] ?? null) ? count($d[$k]) : 0;
        rivetRmmAutoDone($r, 'Linked ' . $n('linked') . ', already linked ' . $n('already_linked') . '. Needs a look: ' . $n('ambiguous') . ' with more than one possible computer, ' . $n('unmatched') . ' with no computer of that name.', $ret);
    }
    if ($action === 'wazuh_group_create') {
        $name = rivetRmmAutoStr('name', 64);
        if (preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $name) !== 1) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'A group name uses letters, digits, dot, dash and underscore.'], '', $ret);
        }
        $r = rivetSecApi($ctx, 'POST', ['wazuh', 'groups'], [], ['client_id' => $client, 'name' => $name]);
        rivetRmmAutoDone($r, 'Group created in Wazuh.', $ret);
    }
    $dev = rivetRmmAutoInt('device_id') ?? 0;
    $group = rivetRmmAutoStr('group', 64);
    if ($dev < 1 || preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $group) !== 1) {
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a computer and a group.'], '', $ret);
    }
    $r = rivetSecApi($ctx, 'POST', ['wazuh', 'groups', $group, 'assign'], [], ['client_id' => $client, 'device_id' => $dev]);
    rivetRmmAutoDone($r, 'Added to the group in Wazuh.', $ret);
}
if ($action === 'wazuh_sync_now') {
    // The scheduler's Wazuh work, now (it acts as the system, so the permission is checked here): administrators who are super administrators, like Test connection.
    if (empty($session_is_admin) || !rivetSecIsSuperAdmin($mysqli, $ctx['uid'])) {
        rivetRmmAutoDone(['ok' => false, 'status' => 403, 'error' => 'Only a super administrator can run the Wazuh sync.'], '', $ret);
    }
    $s = rivetSecWazuhSyncNow($mysqli, (int) $ctx['uid']);
    rivetRmmAutoDone(['ok' => $s['ok'], 'status' => $s['status'], 'data' => [], 'error' => $s['error']], 'Synced. ' . $s['matched'] . ' of ' . $s['agents'] . ' Wazuh agents are matched to a computer; ' . (rivetSecWazuhSyncReason($s['reason']) ?: $s['findings'] . ' finding' . ($s['findings'] === 1 ? '' : 's') . ' read.') . ($s['waiting'] > 0 ? ' ' . rivetSecWazuhWaitingWords($s['waiting']) : ''), $ret);
}
if (!$globalScope || $provider !== 'wazuh') {
    rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'The security connection is one for the whole company.'], '', $ret);
}
$segments = ['security_integrations', $provider];
$scopeQuery = $globalScope ? ['scope' => 'global'] : ['client_id' => (string) $client];   // where the connection lives: the company, or one department
$scopeBody = $globalScope ? [] : ['client_id' => $client];

// Connecting a tool (save, test, remove a connection) is configuration: it lives in Administration (admin/settings_security_connections.php), for administrators. Core still checks
// security.manage / wazuh.manager.edit and the department scope on top of this.
if (in_array($action, ['save_integration', 'delete_integration', 'test_integration'], true) && empty($session_is_admin)) {
    rivetRmmAutoDone(['ok' => false, 'status' => 403, 'error' => 'Only an administrator can change a security connection (Administration > Settings > Security connections).'], '', $ret);
}

switch ($action) {
    case 'save_integration':
        $schema = rivetRmmModule($mysqli)->securityProviders()->get($provider)?->configSchema();
        if ($schema === null) {
            rivetRmmAutoDone(['ok' => false, 'status' => 404, 'error' => 'That provider is not available.'], '', $ret);
        }
        $cur = rivetSecApi($ctx, 'GET', $segments, $scopeQuery);
        $exists = $cur['ok'];
        if (!$exists && $cur['status'] !== 404) {
            rivetRmmAutoDone($cur, '', $ret);
        }
        $super = rivetSecIsSuperAdmin($mysqli, $ctx['uid']);
        $old = $exists && is_array($cur['data']['settings'] ?? null) ? $cur['data']['settings'] : [];
        $settings = [];
        $secrets = [];
        foreach ($schema as $name => $f) {
            if (!empty($f['secret'])) {
                $val = $_POST['secret_' . $name] ?? '';
                $val = is_string($val) ? mb_substr($val, 0, 1024) : '';
                if (!empty($_POST['clear_' . $name])) {
                    $secrets[$name] = '';   // an empty value removes the stored one
                } elseif ($val !== '') {
                    $secrets[$name] = $val;
                }
                continue;
            }
            if ($name === 'allowed_networks' && !$super) {
                if (isset($old[$name])) {
                    $settings[$name] = $old[$name];   // unchanged: only a super administrator may change it
                }
                continue;
            }
            $raw = $_POST[$name] ?? '';
            $raw = is_string($raw) ? $raw : '';
            if (($f['type'] ?? 'string') === 'list') {
                $items = array_values(array_filter(array_map('trim', preg_split('/\R/', mb_substr($raw, 0, 4000)) ?: []), static fn (string $x): bool => $x !== ''));
                if ($items !== []) {
                    $settings[$name] = array_slice($items, 0, 50);
                }
            } else {
                $v = trim(mb_substr($raw, 0, $name === 'ca_pem' ? 16000 : 2048));
                if ($v !== '') {
                    $settings[$name] = $v;
                }
            }
        }
        $body = $scopeBody + ['enabled' => !empty($_POST['enabled']), 'settings' => $settings];
        if ($secrets !== []) {
            $body['secrets'] = $secrets;
        }
        if ($exists) {
            $r = rivetSecApi($ctx, 'PUT', $segments, $scopeQuery, $body);
        } else {
            $r = rivetSecApi($ctx, 'POST', ['security_integrations'], $globalScope ? ['scope' => 'global'] : [], $body + ['provider' => $provider]);
        }
        if (!$r['ok'] && !empty($r['data']['problems']) && is_array($r['data']['problems'])) {
            $r['error'] = 'The settings are not valid: ' . implode(' ', array_map('strval', array_slice($r['data']['problems'], 0, 5)));
        }
        rivetRmmAutoDone($r, $exists ? 'Connection saved.' : 'Connected. Use Test connection to check it.', $ret);

    case 'delete_integration':
        $r = rivetSecApi($ctx, 'DELETE', $segments, $scopeQuery);
        rivetRmmAutoDone($r, 'Connection removed.', $ret);

    case 'test_integration':
        $r = rivetSecApi($ctx, 'POST', array_merge($segments, ['test']), $globalScope ? ['scope' => 'global'] : [], $scopeBody);
        if ($r['ok'] && $globalScope) {
            rivetSecRecordHealth($mysqli);   // the answer is stored too, so the status card shows when it was checked
        }
        $st = (string) ($r['data']['status'] ?? '');
        $why = trim((string) ($r['data']['message'] ?? ''));
        // Core says why (not configured / switched off / incomplete / unreachable); show its sentence rather than a bare status word.
        $msg = $st === 'ok' ? 'The manager answered and looks healthy.' : ($why !== '' ? ($st === 'unknown' ? $why : 'The manager is ' . $st . ': ' . $why) : 'The manager reports: ' . ($st !== '' ? $st : 'no answer') . '.');
        // A connection that answers but is not healthy is information, not a failed request.
        rivetRmmAutoDone($r, $msg, $ret);

    default:
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Unknown action.'], '', $ret);
}
