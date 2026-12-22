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
            . '<div class="table-responsive"><table class="table table-vcenter card-table"><thead><tr><th>' . implode('</th><th>', $heads) . '</th><th></th></tr></thead><tbody>' . $body . '</tbody></table></div></div>';
    };
    if ($hidden !== []) {
        $body = '';
        foreach ($hidden as $h) {
            $ids = ['device_id' => (int) $h['device_id'], 'client_id' => (int) $h['client_id']];
            $body .= '<tr><td>' . rmmH((string) $h['agent_name']) . '</td><td>' . rmmH((string) ($h['device_hostname'] ?? 'Computer ' . $h['device_id'])) . '</td><td>' . rmmH((string) ($clients[(int) $h['client_id']] ?? '')) . '</td><td>' . (int) $h['findings_hidden'] . '</td>'
                . '<td class="text-end text-nowrap">' . $button('wazuh_hidden_restore', $ids, 'Restore', 'btn-primary') . ' ' . $button('wazuh_hidden_discard', $ids, 'Discard', 'btn-outline-danger', 'Discard this link? Its hidden findings are not shown again.') . '</td></tr>';
        }
        $o .= $table('Hidden links', 'These links and their findings are not shown until a person decides. Restore only if the agent still is that computer.', ['Agent', 'Computer', 'Department', 'Hidden findings'], $body);
    }
    if ($pairs !== []) {
        $body = '';
        foreach ($pairs as $p) {
            $rejected = ($p['state'] ?? '') === 'rejected';
            $body .= '<tr><td>' . rmmH((string) $p['agent_name']) . '</td><td>' . rmmH((string) ($p['device_hostname'] ?? 'Computer ' . $p['device_id'])) . '</td><td>' . rmmH((string) ($clients[(int) $p['client_id']] ?? '')) . '</td><td>' . ($rejected ? 'Turned down' : 'Waiting') . '</td>'
                . '<td class="text-end text-nowrap">' . $button('wazuh_suggestion_confirm', ['suggestion_id' => (int) $p['id']], 'Link', 'btn-primary')
                . ($rejected ? '' : ' ' . $button('wazuh_suggestion_reject', ['suggestion_id' => (int) $p['id']], 'Do not link', 'btn-outline-secondary')) . '</td></tr>';
        }
        $o .= $table('Agents and computers to confirm', 'Nothing is linked until you choose Link. A pair you turned down stays here, so it can still be linked.', ['Agent', 'Computer', 'Department', 'State'], $body);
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
