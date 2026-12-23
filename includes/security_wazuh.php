<?php

/*
 * What RivetIT shows about the company-wide Wazuh connection beyond its settings: the last sync as Core stored it, the hold ("the server looks
 * restored or rebuilt"), links that are hidden and pairs that wait for a person. Every number and permission is RivetCore's; nothing here
 * judges a link itself. Used by includes/security_ui.php and includes/security_pages.php.
 */

/**
 * Core's sync state for this person: the company's for someone with no department limit; for someone limited to departments only their own,
 * with the counts of those departments added up (never the company-wide numbers). null when there is none.
 *
 * @return ?array<string,mixed>
 */
function rivetSecWazuhSyncState(array $ctx): ?array
{
    static $known = false;
    if ($known !== false) {
        return $known;
    }
    $limited = empty($GLOBALS['session_is_admin']) && (string) ($GLOBALS['client_access_string'] ?? '') !== '';
    $scopes = $limited ? array_map('intval', array_keys(rivetRmmLogClients($ctx['mysqli'], $ctx['uid']))) : [0];
    $states = [];
    foreach ($scopes as $client) {
        try {
            $state = rivetRmmModule($ctx['mysqli'])->wazuhSyncState((int) $ctx['uid'], $client);
        } catch (\Throwable) {
            continue;   // Core refuses this scope to this person
        }
        if ($state !== null) {
            $states[] = $state;
        }
    }
    if ($states === []) {
        return $known = null;
    }
    $sum = $states[0];
    foreach (array_slice($states, 1) as $more) {
        foreach (['agents_matched', 'hidden_links', 'findings_hidden', 'missing_agents', 'waiting_for_full_sync'] as $k) {
            if (($sum[$k] ?? null) !== null || ($more[$k] ?? null) !== null) {
                $sum[$k] = (int) ($sum[$k] ?? 0) + (int) ($more[$k] ?? 0);
            }
        }
        $sum['hold'] ??= $more['hold'] ?? null;
    }

    return $known = $sum;
}

/** Computers not shown because their agent may be a different computer now, in words; '' for none. */
function rivetSecWazuhWaitingWords(int $n): string
{
    return $n < 1 ? '' : $n . ($n === 1 ? ' computer is' : ' computers are') . ' not shown: ' . ($n === 1 ? 'its' : 'their')
        . ' Wazuh agent may be a different computer now. A full sync of the connection decides.';
}

/** Why one kind of finding was not read completely, in words. */
function rivetSecWazuhKindWords(string $kind, string $reason): string
{
    $what = ['vulnerability' => 'Vulnerabilities', 'sca' => 'Configuration checks', 'fim' => 'File changes'][$kind] ?? ucfirst($kind);
    $why = [
        'index_missing' => 'the Indexer has no index for them',
        'read_failed' => 'they could not be read',
        'manager_degraded' => 'the manager is degraded, so nothing is closed until it is healthy',
    ][$reason] ?? $reason;

    return $what . ': ' . $why . '.';
}

/** The same for a whole sync that read no findings. */
function rivetSecWazuhSyncReason(string $reason): string
{
    return [
        'indexer_unavailable' => 'Findings were not read: no Indexer is set up, or it did not answer.',
        'health_down' => 'Findings were not read: the manager is down.',
        'health_unknown' => 'Findings were not read: the manager\'s state is unknown.',
    ][$reason] ?? '';
}

/**
 * The hidden numbers in words; '' when nothing is hidden or missing.
 *
 * @param array<string,mixed> $n hidden_links, findings_hidden, missing_agents
 */
function rivetSecWazuhHiddenWords(array $n): string
{
    $parts = [];
    $plural = static fn (int $c, string $one, string $many): string => $c . ' ' . ($c === 1 ? $one : $many);
    if (($c = (int) ($n['hidden_links'] ?? 0)) > 0) {
        $parts[] = $plural($c, 'computer link is hidden', 'computer links are hidden');
    }
    if (($c = (int) ($n['findings_hidden'] ?? 0)) > 0) {
        $parts[] = $plural($c, 'open finding is hidden with them', 'open findings are hidden with them');
    }
    if (($c = (int) ($n['missing_agents'] ?? 0)) > 0) {
        $parts[] = $plural($c, 'linked agent is no longer on the manager', 'linked agents are no longer on the manager');
    }

    return $parts === [] ? '' : ucfirst(implode('; ', $parts)) . '.';
}

/** The warning while Core holds the connection, with the accept action for an administrator. '' when there is no hold. */
function rivetSecWazuhHold(array $ctx, string $return): string
{
    $hold = rivetSecWazuhSyncState($ctx)['hold'] ?? null;
    if ($hold === null) {
        return '';
    }
    $count = (int) ($hold['count'] ?? 0);
    $o = '<div class="alert alert-danger" role="alert"><h4 class="alert-title mb-1">The Wazuh server looks restored or rebuilt</h4>'
        . '<div>Since ' . rmmxWhen($hold['since']) . ' nothing is imported from Wazuh, not even critical findings' . ($count > 0 ? ' (' . $count . ' link' . ($count === 1 ? '' : 's') . ' no longer match)' : '') . '. What you see here is from before that.</div>';
    if (!empty($GLOBALS['session_is_admin'])) {
        $o .= '<div class="mt-2">' . rivetRmmAutoActionForm('security', 'wazuh_accept_rebuild', [], $ctx['csrf'], $return, 'This is the new server: accept', 'btn btn-danger btn-sm',
            'Accept the rebuilt Wazuh server? Agents whose name matches their computer are taken over, the others wait for your confirmation, and importing starts again. Only accept if you rebuilt or restored the server yourself.') . '</div>';
    } else {
        $o .= '<div class="mt-2">An administrator has to check the server and accept it.</div>';
    }

    return $o . '</div>';
}

/** The rows of the status card that describe the last sync. */
function rivetSecWazuhSyncRows(array $ctx): string
{
    $s = rivetSecWazuhSyncState($ctx);
    if ($s === null) {
        return '<div><dt>Last sync</dt><dd><span class="text-muted">Not synced yet</span></dd></div>';
    }
    $row = static fn (string $label, string $html, bool $wide = false): string => '<div' . ($wide ? ' style="grid-column:1/-1"' : '') . '><dt>' . $label . '</dt><dd' . ($wide ? ' class="fw-normal"' : '') . '>' . $html . '</dd></div>';
    $o = $row('Last sync', $s['last_success_at'] !== null ? rmmxWhen($s['last_success_at']) : '<span class="text-muted">never succeeded</span>');
    if ($s['agents_matched'] !== null) {
        $o .= $row('Computers matched', (int) $s['agents_matched'] . ($s['agents_total'] !== null ? ' of ' . (int) $s['agents_total'] . ' Wazuh agents' : ''));
    }
    $problems = [];
    if ((string) ($s['last_error'] ?? '') !== '') {
        $problems[] = 'Last attempt (' . rmmxWhen($s['last_attempt_at']) . '): ' . rmmH(rivetSecWazuhSyncReason((string) $s['last_error']) ?: rivetSecWording((string) $s['last_error']));
    }
    foreach ((array) ($s['kinds'] ?? []) as $kind => $reason) {
        if ($reason !== 'ok') {
            $problems[] = rmmH(rivetSecWazuhKindWords((string) $kind, (string) $reason));
        }
    }
    if ($problems !== []) {
        $o .= $row('Not complete', implode('<br>', $problems), true);
    }
    $waiting = rivetSecWazuhWaitingWords((int) ($s['waiting_for_full_sync'] ?? 0));
    if ($waiting !== '') {
        $o .= $row('Waiting for a full sync', rmmH($waiting), true);
    }
    $hidden = rivetSecWazuhHiddenWords($s);
    if ($hidden !== '') {
        $o .= $row('Not shown', rmmH($hidden), true);
    }

    return $o;
}

/** The agent the manager lists under a row's id now, next to the stored name (Core adds it for administrators). */
function rivetSecWazuhNowAgent(array $r): string
{
    $state = (string) ($r['current_agent_state'] ?? 'unknown');
    $name = (string) ($r['current_agent_name'] ?? '');
    $address = (string) ($r['current_agent_ip'] ?? '');
    $o = $name === '' ? '' : rmmH($name) . ' <span class="small text-muted">' . rmmH($address !== '' ? $address : 'no address') . '</span><div>';

    return '<span class="secx-nowagent">' . $o . match ($state) {
        'same' => rivetRmmUiPill('info', 'Same name'),   // only the name: another department's computer may carry it too
        'different' => rivetRmmUiPill('crit', 'This agent is a different computer now'),
        'gone' => rivetRmmUiPill('off', 'Not on the manager any more'),
        default => rivetRmmUiPill('off', 'Could not be compared'),
    } . ($name === '' ? '' : '</div>') . '</span>';
}

/** Administration: hidden links (restore or discard) and pairs that wait for a person or were turned down. '' when there is nothing. */
function rivetSecWazuhDecisions(array $ctx, string $return): string
{
    if (empty($GLOBALS['session_is_admin'])) {
        return '';
    }
    $failed = [];   // a list that cannot be read is said, never shown as empty
    $read = static function (array $segments, array $q = []) use ($ctx, &$failed): array {
        $r = rivetSecApi($ctx, 'GET', $segments, $q);
        if (!$r['ok']) {
            $failed[(string) ($r['error'] !== '' ? $r['error'] : 'It could not be read.')] = true;

            return [];
        }

        return is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
    };
    $hidden = $read(['wazuh', 'hidden_links']);
    $pairs = array_merge($read(['wazuh', 'suggestions'], ['state' => 'pending']), $read(['wazuh', 'suggestions'], ['state' => 'rejected']));
    $o = $failed === [] ? '' : '<div class="alert alert-warning mt-3" role="status">Links waiting for a decision could not be listed: ' . rmmH(implode(' ', array_keys($failed))) . '</div>';
    if ($hidden === [] && $pairs === []) {
        return $o;
    }
    $clients = rivetRmmLogClients($ctx['mysqli'], $ctx['uid']);
    $button = static fn (string $action, array $fields, string $label, string $cls, string $confirm = ''): string => rivetRmmAutoActionForm('security', $action, $fields, $ctx['csrf'], $return, $label, 'btn btn-sm ' . $cls, $confirm);
    $table = static function (string $title, string $help, array $heads, string $body): string {
        return '<div class="card mt-3 rv-stack"><div class="card-header"><h4 class="card-title mb-0">' . $title . '</h4></div><div class="card-body pb-0"><p class="text-muted small mb-2">' . $help . '</p></div>'
            . '<div class="table-responsive"><table class="table table-vcenter card-table"><thead><tr><th>' . implode('</th><th>', $heads) . '</th><th>Actions</th></tr></thead><tbody>' . $body . '</tbody></table></div></div>';
    };
    $names = static fn (array $r): array => [(string) ($r['device_hostname'] ?? 'Computer ' . $r['device_id']), (string) ($clients[(int) $r['client_id']] ?? 'Department ' . $r['client_id'])];
    // Computers that already have a link Core is using: a manual link would answer "done" and change nothing.
    $active = [];
    $q = mysqli_query($ctx['mysqli'], 'SELECT client_id, device_id FROM security_wazuh_link WHERE suspended_at IS NULL');
    while ($q && ($r = mysqli_fetch_assoc($q))) {
        $active[$r['client_id'] . ':' . $r['device_id']] = true;
    }
    // A person names the agent by its id in Wazuh (Core cannot list unlinked agents yet). The row's own id is filled in when the manager lists it.
    $byHand = static function (array $r) use ($ctx, $return, $names, $active): string {
        if (isset($active[(int) $r['client_id'] . ':' . (int) $r['device_id']])) {
            return '<div class="small text-muted mt-1">To link another agent by hand, unlink this computer first (Security &gt; Managed agents).</div>';
        }
        [$computer, $department] = $names($r);
        $name = (string) ($r['current_agent_name'] ?? '');
        $address = (string) ($r['current_agent_ip'] ?? '');
        $listed = $name === '' ? 'The manager lists no agent under id ' . $r['agent_id'] . ' now.'
            : 'Under id ' . $r['agent_id'] . ' the manager lists ' . $name . ' (' . ($address !== '' ? $address : 'no address') . ').';
        $key = (int) $r['client_id'] . '-' . (int) $r['device_id'] . '-' . preg_replace('/\W/', '', (string) $r['agent_id']);

        return '<form method="post" action="/agent/post/security.php" class="d-flex align-items-center justify-content-end flex-wrap gap-1 mt-1">' . rivetRmmAutoHidden($ctx['csrf'], $return)
            . '<input type="hidden" name="action" value="wazuh_link_manual"><input type="hidden" name="client_id" value="' . (int) $r['client_id'] . '"><input type="hidden" name="device_id" value="' . (int) $r['device_id'] . '">'
            . '<label class="small text-muted" for="aid' . $key . '">Agent id in Wazuh</label><input class="form-control form-control-sm w-auto" id="aid' . $key . '" name="agent_id" inputmode="numeric" pattern="[0-9]{1,10}" size="6" required value="' . rmmH($name === '' ? '' : (string) $r['agent_id']) . '">'
            . '<button type="submit" class="btn btn-sm btn-outline-secondary" data-rmm-confirm="' . rmmH('Link by hand? Department: ' . $department . '. Computer: ' . $computer . '. ' . $listed
                . ' Only do this if the id you entered is really this computer: check it in Wazuh.') . '">Link by hand</button></form>';
    };

    // Host names that computers of more than one department carry: why such a link is never matched by itself.
    $shared = [];
    $q = mysqli_query($ctx['mysqli'], "SELECT LOWER(hostname) AS h FROM endpoint_agent_devices WHERE hostname <> '' GROUP BY LOWER(hostname) HAVING COUNT(DISTINCT client_id) > 1");
    while ($q && ($r = mysqli_fetch_assoc($q))) {
        $shared[(string) $r['h']] = true;
    }
    $why = static function (array $r) use ($shared, $names): string {
        $lines = [];
        if ((string) $r['agent_name'] === '') {
            $lines[] = 'This link was made before names were stored, so it cannot be restored: link it by hand.';
        }
        [$computer] = $names($r);
        if (isset($shared[mb_strtolower($computer)])) {
            $lines[] = 'Another department also has a computer called ' . $computer . ', so it is not matched by name.';
        }

        return $lines === [] ? '' : '<div class="small text-muted">' . rmmH(implode(' ', $lines)) . '</div>';
    };
    $help = ' Two departments with a computer of the same name are never matched automatically after a rebuild: link those by hand. A link from before this update that has no stored name can only be linked by hand.';
    if ($hidden !== []) {
        $body = '';
        foreach ($hidden as $h) {
            $ids = ['device_id' => (int) $h['device_id'], 'client_id' => (int) $h['client_id']];
            [$computer, $department] = $names($h);
            $body .= '<tr><td>' . rmmH((string) $h['agent_name'] !== '' ? (string) $h['agent_name'] : 'No name stored') . $why($h) . '</td><td>' . rivetSecWazuhNowAgent($h) . '</td><td>' . rmmH($computer) . '</td><td>' . rmmH($department) . '</td><td>' . (int) $h['findings_hidden'] . '</td>'
                . '<td class="text-end">' . ((string) $h['agent_name'] === '' ? '' : $button('wazuh_hidden_restore', $ids, 'Restore', 'btn-primary')) . $byHand($h) . ' ' . $button('wazuh_hidden_discard', $ids, 'Discard', 'btn-outline-danger', 'Discard this link? Its hidden findings are not shown again.') . '</td></tr>';
        }
        $o .= $table('Hidden links', 'These links and their findings are not shown until a person decides. Restore or link one only if the agent really is that computer. To link by hand, look up the agent id in Wazuh.' . $help, ['Stored agent name', 'Agent on the manager now', 'Computer', 'Department', 'Hidden findings'], $body);
    }
    if ($pairs !== []) {
        $body = '';
        foreach ($pairs as $p) {
            $rejected = ($p['state'] ?? '') === 'rejected';
            [$computer, $department] = $names($p);
            $body .= '<tr><td>' . rmmH((string) $p['agent_name']) . '</td><td>' . rivetSecWazuhNowAgent($p) . '</td><td>' . rmmH($computer) . '</td><td>' . rmmH($department) . '</td><td>' . ($rejected ? 'Turned down' : 'Waiting') . '</td>'
                . '<td class="text-end">' . $button('wazuh_suggestion_confirm', ['suggestion_id' => (int) $p['id']], 'Link', 'btn-primary') . $byHand($p)
                . ($rejected ? '' : ' ' . $button('wazuh_suggestion_reject', ['suggestion_id' => (int) $p['id']], 'Do not link', 'btn-outline-secondary')) . '</td></tr>';
        }
        $o .= $table('Agents and computers to confirm', 'Nothing is linked until you choose Link. A pair you turned down stays here, so it can still be linked.' . ($hidden === [] ? $help : ''), ['Stored agent name', 'Agent on the manager now', 'Computer', 'Department', 'State'], $body);
    }

    return $o . rivetRmmAutoConfirmModal();
}

/**
 * Wazuh coverage as Core counts it, with what is hidden said next to it.
 *
 * @param array<string,mixed> $coverage the `coverage` of the security overview
 */
function rivetSecWazuhCoverage(array $coverage): string
{
    $c = $coverage['providers']['wazuh'] ?? null;
    $hidden = rivetSecWazuhHiddenWords((array) ($coverage['hidden'] ?? []));
    if (!is_array($c) && $hidden === '') {
        return '';
    }
    $parts = [];
    foreach (['installed_ok' => 'working', 'installed_problem' => 'with a problem', 'not_installed' => 'not installed', 'never_checked' => 'never checked', 'unsupported' => 'not supported'] as $k => $label) {
        if ((int) ($c[$k] ?? 0) > 0) {
            $parts[] = (int) $c[$k] . ' ' . $label;
        }
    }

    return '<p class="small mb-3"><i class="fas fa-shield-alt text-secondary me-1" aria-hidden="true"></i>' . ($parts === [] ? '' : 'Wazuh on computers: ' . rmmH(implode(', ', $parts)) . '. ')
        . ($hidden === '' ? '' : '<strong>' . rmmH($hidden) . '</strong>') . '</p>';
}
