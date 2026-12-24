<?php
/*
 * The Security and Configuration pages, built on the one list pattern in security_list.php. Company-wide by default (every department the user may see, merged); a
 * `client_id` in the address narrows a page to one department and shows as a removable chip. There is no department picker: the department is a column.
 * Required at the end of security_ui.php, which holds the shared pieces (API access, pills, status strip).
 */

require_once __DIR__ . '/security_list.php';

/** The "Department: X" chip when the address narrows the page to one department. @return array<string,string> */
function rivetSecDeptChips(array $clients, int $clientId): array
{
    return $clientId > 0 && isset($clients[$clientId]) ? ['Department: ' . $clients[$clientId] => rivet_url_without('client_id')] : [];
}

/** The Department column, only when the user sees more than one department. @return array<string,array<string,mixed>> */
function rivetSecDeptCol(array $clients, string $key = 'client_id'): array
{
    return count($clients) < 2 ? [] : ['dept' => ['label' => 'Department', 'sort' => static fn (array $r): string => (string) ($clients[(int) ($r[$key] ?? 0)] ?? ''), 'cell' => static fn (array $r): string => rmmH((string) ($clients[(int) ($r[$key] ?? 0)] ?? '-'))]];
}

/** The text a search matches for a row: department name included. */
function rivetSecSearchText(array $r, array $clients, array $keys): string
{
    $t = [(string) ($clients[(int) ($r['client_id'] ?? 0)] ?? '')];
    foreach ($keys as $k) {
        $t[] = is_callable($k) ? (string) $k($r) : (string) ($r[$k] ?? '');
    }

    return implode(' ', $t);
}

/**
 * One call per department the page reads, merged. A department Core refuses is left out when others answered; the error shows only when none did.
 *
 * @param list<string|int> $segments
 * @param array<string,string> $q
 * @return array{items:list<array<string,mixed>>,error:string,partial:bool}
 */
function rivetSecFanOut(array $ctx, int $clientId, array $segments, array $q = [], string $listKey = 'items'): array
{
    $items = [];
    $err = '';
    $ok = 0;
    foreach (rivetSecScopeIds($ctx, $clientId) as $cid) {
        $r = rivetSecApi($ctx, 'GET', $segments, $q + ['client_id' => (string) $cid]);
        if (!$r['ok']) {
            $err = $err !== '' ? $err : ($r['error'] !== '' ? $r['error'] : 'It could not be read.');
            continue;
        }
        ++$ok;
        foreach (is_array($r['data'][$listKey] ?? null) ? $r['data'][$listKey] : [] as $x) {
            $x['client_id'] = (int) ($x['client_id'] ?? $cid);
            $items[] = $x;
        }
    }

    return ['items' => $items, 'error' => $ok === 0 ? $err : '', 'partial' => $ok > 0 && $err !== ''];
}

/** @return string an error alert, or '' */
function rivetSecAlert(string $msg): string
{
    return $msg === '' ? '' : '<div class="alert alert-danger" role="alert">' . rmmH($msg) . '</div>';
}

// ---------------------------------------------------------------- Counts for the tab bars (one read each, remembered for the request)

/** Core's overview for the page's scope, read once per request. @return array<string,mixed> */
function rivetSecOverviewData(array $ctx, int $clientId): array
{
    static $memo = [];
    if (!isset($memo[$clientId])) {
        $r = rivetSecApi($ctx, 'GET', ['security'], $clientId > 0 ? ['client_id' => (string) $clientId] : []);
        $memo[$clientId] = $r['ok'] ? $r['data'] : [];
    }

    return $memo[$clientId];
}

/** The page's department filter from the address (0 = the whole company). */
function rivetSecGetClient(array $ctx): int
{
    $w = isset($_GET['client_id']) && is_string($_GET['client_id']) && ctype_digit($_GET['client_id']) ? (int) $_GET['client_id'] : 0;

    return $w > 0 && isset(rivetRmmLogClients($ctx['mysqli'], $ctx['uid'])[$w]) ? $w : 0;
}

/** @return array<string,int|null> */
function rivetSecSecurityCounts(array $ctx, int $clientId): array
{
    static $memo = [];
    if (isset($memo[$clientId])) {
        return $memo[$clientId];
    }
    $d = rivetSecOverviewData($ctx, $clientId);
    $fin = is_array($d['findings'] ?? null) ? $d['findings'] : [];
    $cov = is_array($d['coverage'] ?? null) ? $d['coverage'] : [];
    $open = rivetSecFanOut($ctx, $clientId, ['security_findings'], ['status' => 'open', 'limit' => '200']);
    $threats = count(array_filter($open['items'], static fn (array $x): bool => in_array((string) ($x['kind'] ?? ''), RIVET_SEC_THREAT_KINDS, true)));
    $quar = rivetSecFanOut($ctx, $clientId, ['clamav', 'quarantine'], ['status' => 'quarantined', 'limit' => '200']);

    return $memo[$clientId] = [
        'findings' => isset($fin['open_total']) ? (int) $fin['open_total'] : null,
        'threats' => $open['error'] === '' ? $threats : null,
        'quarantine' => $quar['error'] === '' ? count($quar['items']) : null,
    ];
}

/**
 * Every Configuration read of the page's scope: profiles, revisions waiting for approval, deployments and open drift (company-wide or one department).
 *
 * @return array{profiles:list<array<string,mixed>>,pending:list<array<string,mixed>>,deployments:list<array<string,mixed>>,drift:list<array<string,mixed>>,error:string}
 */
function rivetSecCfgData(array $ctx, int $clientId): array
{
    static $memo = [];
    if (isset($memo[$clientId])) {
        return $memo[$clientId];
    }
    $p = rivetSecFanOut($ctx, $clientId, ['security_config', 'profiles'], ['limit' => '100']);
    $a = rivetSecFanOut($ctx, $clientId, ['security_config', 'revisions'], ['approval' => 'pending', 'limit' => '100']);
    $d = rivetSecFanOut($ctx, $clientId, ['security_config', 'deployments'], ['limit' => '100']);
    $f = rivetSecFanOut($ctx, $clientId, ['security_config', 'drift'], ['status' => 'open']);

    return $memo[$clientId] = ['profiles' => $p['items'], 'pending' => $a['items'], 'deployments' => $d['items'], 'drift' => $f['items'], 'error' => $p['error']];
}

/** @return array<string,int|null> */
function rivetSecCfgCounts(array $ctx, int $clientId): array
{
    $c = rivetSecCfgData($ctx, $clientId);
    $active = count(array_filter($c['deployments'], static fn (array $x): bool => !in_array((string) ($x['state'] ?? ''), ['successful', 'failed', 'rolled_back', 'canceled', 'draft', 'offline'], true)));

    return ['profiles' => count($c['profiles']), 'approvals' => count($c['pending']), 'deployments' => $active, 'drift' => count($c['drift'])];
}

/** A Configuration page header: the tab bar with counts and the title. */
function rivetSecCfgHead(array $ctx, int $clientId, string $icon, string $title, string $intro = '', string $actionsHtml = ''): string
{
    return rivetSecTabs('configuration', rivetSecCfgCounts($ctx, $clientId)) . rivetSecPageHead($icon, $title, $intro, $actionsHtml)
        . '<p class="small text-muted mb-3">Profiles are per department for now.</p>';
}

/** The page title and its actions; the explanation opens from the "?" button, so the content starts near the top. */
function rivetSecPageHead(string $icon, string $title, string $intro = '', string $actionsHtml = ''): string
{
    $about = $intro === '' ? '' : '<details class="secx-about"><summary class="btn btn-sm btn-outline-secondary" title="About this page"><i class="fas fa-question" aria-hidden="true"></i><span class="visually-hidden">About this page</span></summary><div class="secx-about-pop">' . rmmH($intro) . '</div></details>';

    return rmmxHead($icon, $title, '', $actionsHtml . $about);
}

/** One line, only when the Wazuh connection needs attention. */
function rivetSecConnectionNotice(array $ctx): string
{
    $d = rivetSecOverviewData($ctx, 0);
    $health = null;
    foreach (is_array($d['providers'] ?? null) ? $d['providers'] : [] as $p) {
        if (($p['provider'] ?? '') === 'wazuh' && ($health === null || ($p['status'] ?? '') !== 'ok')) {
            $health = $p;
        }
    }
    $st = rivetSecWazuhState($ctx['mysqli'], $health, true);
    if (!in_array($st['key'], ['down', 'degraded'], true)) {
        return '';
    }

    return '<div class="alert alert-warning py-2" role="status">Wazuh is ' . rmmH(strtolower($st['label'])) . ($st['text'] !== '' ? ': ' . rmmH($st['text']) : '.') . '</div>';
}

/** A Security page header: the tab bar with counts and the title. */
function rivetSecHead(array $ctx, string $icon, string $title, string $intro = '', string $actionsHtml = ''): string
{
    $cid = rivetSecGetClient($ctx);

    return rivetSecTabs('security', rivetSecSecurityCounts($ctx, $cid)) . rivetSecPageHead($icon, $title, $intro, $actionsHtml) . rivetSecConnectionNotice($ctx);
}

// ---------------------------------------------------------------- A line diff for revisions and drafts

/** Changed lines of $b against $a with two lines of context; HTML. Bodies are settings files, so a few hundred lines at most. */
function rivetSecLineDiff(string $a, string $b): string
{
    $x = $a === '' ? [] : explode("\n", str_replace("\r\n", "\n", $a));
    $y = $b === '' ? [] : explode("\n", str_replace("\r\n", "\n", $b));
    if (count($x) > 400 || count($y) > 400) {
        return '<p class="text-muted small mb-0">Too large to compare here.</p>';
    }
    $n = count($x);
    $m = count($y);
    $l = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; --$i) {
        for ($j = $m - 1; $j >= 0; --$j) {
            $l[$i][$j] = $x[$i] === $y[$j] ? $l[$i + 1][$j + 1] + 1 : max($l[$i + 1][$j], $l[$i][$j + 1]);
        }
    }
    $ops = [];
    $i = $j = 0;
    while ($i < $n && $j < $m) {
        if ($x[$i] === $y[$j]) {
            $ops[] = [' ', $x[$i]];
            ++$i;
            ++$j;
        } elseif ($l[$i + 1][$j] >= $l[$i][$j + 1]) {
            $ops[] = ['-', $x[$i++]];
        } else {
            $ops[] = ['+', $y[$j++]];
        }
    }
    while ($i < $n) {
        $ops[] = ['-', $x[$i++]];
    }
    while ($j < $m) {
        $ops[] = ['+', $y[$j++]];
    }
    $changed = array_keys(array_filter($ops, static fn (array $o): bool => $o[0] !== ' '));
    if ($changed === []) {
        return '<p class="text-muted small mb-0">No difference.</p>';
    }
    $show = [];
    foreach ($changed as $k) {
        for ($c = max(0, $k - 2); $c <= min(count($ops) - 1, $k + 2); ++$c) {
            $show[$c] = true;
        }
    }
    $o = '<pre class="secx-diff" aria-label="Changes">';
    $prev = -1;
    foreach (array_keys($show) as $k) {
        if ($prev >= 0 && $k - $prev > 1) {
            $o .= '<span class="secx-diff-gap">...</span>';
        }
        $cls = ['+' => 'secx-diff-add', '-' => 'secx-diff-del', ' ' => 'secx-diff-ctx'][$ops[$k][0]];
        $o .= '<span class="' . $cls . '">' . rmmH($ops[$k][0] . ' ' . $ops[$k][1]) . '</span>';
        $prev = $k;
    }

    return $o . '</pre>';
}

/** One revision with its body (read on demand, remembered). @return ?array<string,mixed> */
function rivetSecRevisionBody(array $ctx, int $clientId, int $revisionId): ?array
{
    static $memo = [];
    $k = $clientId . ':' . $revisionId;
    if (!array_key_exists($k, $memo)) {
        $r = rivetSecApi($ctx, 'GET', ['security_config', 'revisions', $revisionId], ['client_id' => (string) $clientId]);
        $memo[$k] = $r['ok'] ? $r['data'] : null;
    }

    return $memo[$k];
}

/** The revision's settings, and what changed from the revision before it. */
function rivetSecRevisionDetail(array $ctx, array $v, array $revisionsOfProfile): string
{
    $cid = (int) $v['client_id'];
    $cur = rivetSecRevisionBody($ctx, $cid, (int) $v['id']);
    if ($cur === null) {
        return '<p class="text-muted mb-0">The settings of this revision could not be read.</p>';
    }
    $prev = null;
    foreach ($revisionsOfProfile as $x) {
        if ((int) $x['profile_id'] === (int) $v['profile_id'] && (int) $x['number'] < (int) $v['number'] && ($prev === null || (int) $x['number'] > (int) $prev['number'])) {
            $prev = $x;
        }
    }
    $pb = $prev !== null ? rivetSecRevisionBody($ctx, $cid, (int) $prev['id']) : null;
    $o = '<div class="row g-3"><div class="col-lg-6"><h6>Changes' . ($prev !== null ? ' since revision ' . (int) $prev['number'] : '') . '</h6>'
        . ($prev === null ? '<p class="text-muted small mb-0">First revision: everything below is new.</p>' : rivetSecLineDiff((string) ($pb['body'] ?? ''), (string) ($cur['body'] ?? '')))
        . '</div><div class="col-lg-6"><h6>Settings in this revision</h6><pre class="secx-body">' . rmmH((string) ($cur['body'] ?? '')) . '</pre></div></div>';
    $ap = is_array($v['approval'] ?? null) ? $v['approval'] : [];

    return rivetSecDetailGrid([
        'Fingerprint' => '<span class="font-monospace">' . rmmH((string) ($v['content_hash'] ?? '')) . '</span>',
        'Published by' => rmmH(rivetSecUserNames($ctx['mysqli'], [(int) ($v['created_by'] ?? 0)])[(int) ($v['created_by'] ?? 0)] ?? (string) ($v['created_by_role'] ?? '')),
        'Approval' => rivetSecCfgStatusPill((string) ($ap['status'] ?? '')) . (($ap['reason'] ?? '') !== '' ? ' <span class="small text-muted">' . rmmH((string) $ap['reason']) . '</span>' : ''),
        'Decided' => !empty($ap['decided_at']) ? rmmxWhen((string) $ap['decided_at']) : '',
    ], $o);
}

// ---------------------------------------------------------------- Findings and threat detections

function rivetSecFindingsPage(array $vm, array $ctx, array $clients, bool $threats): string
{
    $page = $threats ? '/agent/security_threats.php' : '/agent/security_findings.php';
    $o = $threats
        ? rivetSecHead($ctx, 'virus', 'Threat detections', 'Malware, virus and intrusion detections reported by your security tools. Acknowledge a detection to say someone is on it, resolve it when it is dealt with, or ignore it when it is a false alarm.')
        : rivetSecHead($ctx, 'clipboard-list', 'Findings', 'Everything the security tools reported for your computers: vulnerabilities, configuration problems, file changes and detections. Each links to the tool that found it; Rivet keeps a summary, not a copy.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    if ($vm['error'] !== '') {
        return $o . rivetSecAlert($vm['error']);
    }
    $devices = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) ($x['device_id'] ?? 0), $vm['items']));
    $rows = array_map(static function (array $x) use ($devices): array {
        $x['_host'] = (string) ($devices[(int) ($x['device_id'] ?? 0)]['hostname'] ?? '');

        return $x;
    }, $vm['items']);
    if ($threats && !isset($_GET['status'])) {
        $rows = array_values(array_filter($rows, static fn (array $x): bool => in_array((string) $x['status'], ['open', 'acknowledged'], true)));
    }
    $rank = array_flip(RIVET_SEC_SEVERITIES);
    $manage = rivetSecCan($ctx, 'security.manage', $vm['client_id']);
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $confirmUsed = false;
    $caps = rivetSecClamavCapabilities($ctx['mysqli'], array_map(static fn (array $x): int => (int) ($x['device_id'] ?? 0), $rows));
    $context = rivetSecFindingContext($ctx['mysqli'], $rows, $devices, array_keys($clients), lookupUserPermission('module_support') >= 1, lookupUserPermission('module_client') >= 1);
    $cols = [
        'severity' => ['label' => 'Severity', 'sort' => static fn (array $x): int => $rank[(string) $x['severity']] ?? 9, 'cell' => static fn (array $x): string => rivetSecSevPill((string) $x['severity'])],
        'title' => ['label' => 'Finding', 'sort' => 'title', 'class' => 'secx-wrap', 'cell' => static fn (array $x): string => rivetSecTitleHtml((string) $x['title']) . rivetSecMarkPill(rivetSecClamavFacts($x)['mark']) . rivetSecRefLink((string) ($x['ref_url'] ?? $x['ref'] ?? '')) . '<div class="small text-muted">' . rmmH((string) ($x['kind'] ?? '')) . '</div>'],
        'device' => ['label' => 'Computer', 'sort' => '_host', 'cell' => static fn (array $x): string => rivetSecDeviceLink($devices, (int) ($x['device_id'] ?? 0))],
    ] + rivetSecDeptCol($clients) + [
        'provider' => ['label' => 'Tool', 'sort' => 'provider', 'cell' => static fn (array $x): string => rmmH(rivetSecProvLabel((string) $x['provider']))],
        'status' => ['label' => 'Status', 'sort' => 'status', 'cell' => static fn (array $x): string => rivetSecStatusPill((string) $x['status'])],
        'last_seen' => ['label' => 'Last seen', 'sort' => 'last_seen', 'cell' => static fn (array $x): string => rmmxWhen($x['last_seen'] ?? null)],
    ];
    if ($manage) {
        $cols['actions'] = ['label' => '', 'class' => 'text-end', 'cell' => static function (array $x) use ($ctx, $return, &$confirmUsed): string {
            $status = (string) $x['status'];
            $btn = static fn (string $to, string $label, string $cls): string => rivetRmmAutoActionForm('security', 'set_finding_status', ['client_id' => (int) $x['client_id'], 'finding_id' => (int) $x['id'], 'status' => $to], $ctx['csrf'], $return, $label, 'btn btn-sm ' . $cls);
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
            $dev = (int) ($x['device_id'] ?? 0);
            if (($status === 'open' || $status === 'acknowledged') && ($x['kind'] ?? '') !== RIVET_SEC_RESULT_LOST && rivetSecClamavFacts($x)['block'] === null) {
                $acts[] = rivetRmmAutoActionForm('security', 'finding_quarantine', ['client_id' => (int) $x['client_id'], 'finding_id' => (int) $x['id']], $ctx['csrf'], $return, 'Quarantine', 'btn btn-sm btn-outline-danger', 'Move the file this finding names into quarantine on the computer? You can restore it later.');
                $confirmUsed = true;
            }

            return rivetSecActionMenu($acts);
        }];
    }
    $o .= rivetSecUnprovenNote($rows);
    $html = rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $vm['client_id']], 'rows' => $rows, 'cols' => $cols, 'sort' => ['severity', 'ASC'], 'per' => 15, 'search_hint' => 'Search findings, computers, departments',
        'search' => static fn (array $x): string => rivetSecSearchText($x, $clients, ['title', 'kind', '_host', 'external_id']),
        'filters' => [
            'status' => ['label' => 'Status', 'options' => array_combine(RIVET_SEC_STATUSES, array_map('ucfirst', RIVET_SEC_STATUSES)), 'get' => 'status'],
            'severity' => ['label' => 'Severity', 'options' => array_combine(RIVET_SEC_SEVERITIES, array_map('ucfirst', RIVET_SEC_SEVERITIES)), 'get' => 'severity'],
            'provider' => ['label' => 'Tool', 'get' => 'provider', 'label_of' => static fn (string $v): string => rivetSecProvLabel($v)],
            'computer' => ['label' => 'Computer', 'get' => '_host', 'label_of' => static fn (string $v): string => $v],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $vm['client_id']),
        'detail' => static function (array $x) use ($devices, $context): string {
            $dev = (int) ($x['device_id'] ?? 0);
            $asset = $dev > 0 ? (int) ($devices[$dev]['asset_id'] ?? 0) : 0;
            $owner = $context['owners'][$asset] ?? '';
            $tickets = '';
            foreach ($context['tickets'][$asset . ':' . (int) $x['client_id']] ?? [] as $t) {
                $tickets .= '<div><a href="/agent/ticket.php?ticket_id=' . (int) $t['ticket_id'] . '">' . rmmH($t['ticket_prefix'] . $t['ticket_number']) . '</a> ' . rmmH((string) $t['ticket_subject']) . '</div>';
            }
            $facts = rivetSecClamavFacts($x);
            $next = rivetSecNextStep((string) $x['provider'], (string) ($x['kind'] ?? ''), $facts['block']);
            $make = '';
            if (lookupUserPermission('module_support') >= 2) {
                // The title and computer name come from the computer: the form's details are HTML, so they go in as escaped text.
                require_once __DIR__ . '/ticket_text.php';
                $q = ['client_id' => (int) $x['client_id'], 'subject' => rivetTicketSubjectText(mb_substr((string) $x['title'], 0, 150)),
                    'details' => rivetTicketTextHtml(rivetSecSeverityWords((string) $x['severity']) . '. ' . (string) $x['title'] . ($dev > 0 ? ' on ' . (string) ($devices[$dev]['hostname'] ?? '') : '') . '. ' . $next)]
                    + ($asset > 0 ? ['asset_id' => $asset] : []);
                $make = '<a href="#" class="btn btn-sm btn-outline-primary ajax-modal" data-modal-url="/agent/modals/ticket/ticket_add.php?' . rmmH(http_build_query($q)) . '" data-modal-size="lg"><i class="fas fa-ticket-alt me-1" aria-hidden="true"></i>Create ticket</a>';
            }
            $ref = rivetSecRefLink((string) ($x['ref_url'] ?? $x['ref'] ?? ''));

            return rivetSecDetailGrid([
                'What was found' => rivetSecTitleHtml((string) $x['title']),
                'Severity' => rmmH(rivetSecSeverityWords((string) $x['severity'])),
                'Computer' => $dev > 0 ? rivetSecDeviceLink($devices, $dev) : '',
                'Used by' => rmmH($owner),
                'First seen' => !empty($x['first_seen']) ? rmmxWhen($x['first_seen']) : '',
                'Last seen' => !empty($x['last_seen']) ? rmmxWhen($x['last_seen']) : '',
                'How sure' => rmmH(rivetSecMarkWords($facts['mark'])),
                'Quarantine' => rmmH($facts['outcome']),
                'What to do next' => rmmH($next),
                'Open tickets for this computer' => $tickets,
                'In the tool' => $ref !== '' ? $ref . ' Open' : '',
                'Ticket' => $make,
            ]);
        },
        'empty' => [$threats ? 'check-circle' : 'clipboard-check', $threats ? 'No detections' : 'No findings', 'Nothing has been reported. If a tool is connected, results arrive after its next sync (every 15 minutes for Wazuh; ClamAV after a check or scan).',
            (!empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_security_connections.php">Security connections</a> ' : '') . '<a class="btn btn-outline-secondary" href="/agent/security_clamav.php">Check ClamAV</a>'],
    ]);

    return $o . $html . ($confirmUsed ? rivetRmmAutoConfirmModal() : '') . ($vm['capped'] ? '<div class="alert alert-warning mt-2" role="status">This list is cut short: ' . ($threats ? 'not every detection could be shown.' : 'only the newest findings of each department are shown, so older ones are missing. The Threat detections tab lists every open detection.') . '</div>' : '');
}

/** A finding's title for people: the tool's agent number is dropped (the computer has its own column). */
function rivetSecPlainTitle(string $title): string
{
    return (string) preg_replace('/\s*\(Wazuh agent [^)]*\)$/', '', $title);
}

/** The title cell: "4916 vulnerabilities (78 critical, 1364 high, ...)" reads as the total with one chip per severity. */
function rivetSecTitleHtml(string $title): string
{
    $t = rivetSecPlainTitle($title);
    if (preg_match('/^(\d+ vulnerabilit(?:y|ies)) \(((?:\d+ (?:critical|high|medium|low)(?:, )?)+)\)$/', $t, $m) !== 1) {
        return rmmH($t);
    }
    $chips = '';
    foreach (explode(', ', $m[2]) as $part) {
        [$n, $sev] = explode(' ', $part);
        $chips .= '<span class="secx-count-chip"><span class="secx-dot secx-s-' . rmmH($sev) . '" aria-hidden="true"></span>' . (int) $n . ' ' . rmmH($sev) . '</span>';
    }

    return rmmH($m[1]) . '<span class="secx-count-chips">' . $chips . '</span>';
}

// ---------------------------------------------------------------- ClamAV

function rivetSecClamavPage(array $vm, array $ctx, array $clients): string
{
    $page = '/agent/security_clamav.php';
    $mayCheck = lookupUserPermission('module_rmm') >= 2;   // asking a computer is an action: read-only users only look
    $o = rivetSecHead($ctx, 'virus-slash', 'ClamAV', 'On-demand and scheduled virus scans through the endpoint agent. ClamAV stays a separate program on each computer; Rivet starts it, reads what it finds and, when a person asks, moves one file into quarantine. It is not real-time protection. A computer shows "Never checked" until it has answered a check; use Check all computers after the agent is updated.',
        $mayCheck ? rivetRmmAutoActionForm('security', 'clamav_status_all', ['client_id' => $vm['client_id']], $ctx['csrf'], (string) ($_SERVER['REQUEST_URI'] ?? $page), '<i class="fas fa-sync-alt me-1" aria-hidden="true"></i>Check all computers', 'btn btn-sm btn-outline-primary', '', 'Ask every computer in view which ClamAV version and signatures it has') : '');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    if ($vm['error'] !== '') {
        return $o . rivetSecAlert($vm['error']);
    }
    $manage = rivetSecCan($ctx, 'security.manage', $vm['client_id']);
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $o .= rivetSecSchedulerNotice($ctx['mysqli'], ['clamav']);
    $o .= rivetSecClamavLine(rivetSecClamavBreakdown($ctx['mysqli'], $scope = $vm['client_id'] > 0 ? [$vm['client_id']] : array_keys($clients)), !empty($GLOBALS['session_is_admin']));
    $caps = rivetSecClamavCapabilities($ctx['mysqli'], array_map(static fn (array $d): int => (int) $d['device_id'], $vm['devices']));
    $rows = array_map(static function (array $d) use ($caps): array {
        $d['_stale'] = $d['reported'] && $d['sig_age'] !== null && $d['sig_age'] > RIVET_SEC_SIGNATURES_STALE ? 'stale' : '';
        $row = rivetSecClamavRow($d, $caps[(int) $d['device_id']] ?? ['status' => false, 'scan' => false]);
        $d['_state'] = $row['state'];
        $d['_check'] = $row['check'];
        $d['_scan'] = $row['scan'];

        return $d;
    }, $vm['devices']);
    $stateLabels = RIVET_SEC_CLAMAV_STATES;
    $cols = [
        'host' => ['label' => 'Computer', 'sort' => 'hostname', 'cell' => static function (array $d): string {
            $name = rmmH($d['hostname'] !== '' ? $d['hostname'] : 'Device ' . $d['device_id']);

            return ($d['asset_id'] > 0 ? '<a href="/agent/asset_details.php?asset_id=' . $d['asset_id'] . '">' . $name . '</a>' : $name) . '<div class="small text-muted">' . rmmH($d['os']) . '</div>';
        }],
    ] + rivetSecDeptCol($clients) + [
        'version' => ['label' => 'ClamAV', 'sort' => static fn (array $d): string => (string) ($d['version'] ?? ''), 'cell' => static fn (array $d): string => !$d['reported'] ? '<span class="text-muted">-</span>' : ($d['version'] !== null ? rmmH((string) $d['version']) : '<span class="text-muted">Not installed</span>')],
        'state' => ['label' => 'State', 'sort' => '_state', 'cell' => static function (array $d): string {
            return match ($d['_state']) {
                'healthy' => rivetRmmUiPill('ok', 'Healthy'),
                'problem' => $d['health'] === 'ok' ? rivetRmmUiPill('warn', 'Old signatures') : ($d['health'] === 'unknown' ? rivetRmmUiPill('warn', 'Installed with a problem') : rivetSecHealthPill((string) $d['health'])),
                'missing' => rivetRmmUiPill('off', 'Not installed'),
                'update' => rivetRmmUiPill('warn', 'Needs agent update') . (!empty($GLOBALS['session_is_admin']) ? ' <a class="small ms-1" href="/admin/settings_endpoint_agent.php#tab-updates">Agent builds</a>' : ''),
                default => rivetRmmUiPill('off', 'Never checked'),
            };
        }],
        'sig' => ['label' => 'Signatures', 'sort' => static fn (array $d): string => $d['sig_age'] === null ? '' : (string) $d['sig_age'], 'cell' => static fn (array $d): string => $d['sig_age'] === null ? '<span class="text-muted">-</span>' : rmmH(rivetSecAge($d['sig_age'])) . ' old' . ($d['sig_age'] > 259200 ? ' ' . rivetRmmUiPill('warn', 'Stale') : '')],
        'last' => ['label' => 'Last reported', 'sort' => static fn (array $d): string => (string) $d['last_seen'], 'cell' => static fn (array $d): string => $d['last_seen'] !== '' ? rmmxWhen($d['last_seen']) : '<span class="text-muted">-</span>'],
        'actions' => ['label' => '', 'class' => 'text-nowrap', 'cell' => static function (array $d) use ($ctx, $return, $manage, $mayCheck): string {
            $check = !$mayCheck || !$d['_check'] ? '' : rivetRmmAutoActionForm('security', 'clamav_status', ['client_id' => $d['client_id'], 'device_id' => $d['device_id']], $ctx['csrf'], $return, 'Check now', 'btn btn-sm btn-outline-secondary', '', 'Ask the computer what ClamAV version and signatures it has');
            if (!$manage || !$d['_scan']) {
                return $check;
            }
            // A status check only reads (security.view); a scan is security.manage.
            return $check . ' <details class="d-inline-block align-top"><summary class="btn btn-sm btn-outline-secondary">Scan...</summary>'
                . '<form method="post" action="/agent/post/security.php" class="card card-body mt-1 position-absolute shadow secx-pop">' . rivetRmmAutoHidden($ctx['csrf'], $return)
                . '<input type="hidden" name="action" value="clamav_scan"><input type="hidden" name="client_id" value="' . $d['client_id'] . '"><input type="hidden" name="device_id" value="' . $d['device_id'] . '">'
                . '<label class="form-label small" for="sp' . $d['device_id'] . '">Folders to scan (one full path per line)</label>'
                . '<textarea class="form-control form-control-sm" rows="3" id="sp' . $d['device_id'] . '" name="paths" required placeholder="' . ($d['os'] === 'windows' ? 'C:\\Users' : '/home') . '"></textarea>'
                . '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="recursive" value="1" checked id="sr' . $d['device_id'] . '"><label class="form-check-label small" for="sr' . $d['device_id'] . '">Include subfolders</label></div>'
                . '<button class="btn btn-sm btn-primary mt-2">Start scan</button><div class="form-text">Nothing is moved or deleted by a scan.</div></form></details>';
        }],
    ];

    return $o . rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $vm['client_id']], 'rows' => $rows, 'cols' => $cols, 'sort' => ['version', 'DESC'], 'per' => 15, 'search_hint' => 'Search computers, systems, departments',
        'search' => static fn (array $d): string => rivetSecSearchText($d, $clients, ['hostname', 'os', 'version']),
        'filters' => [
            'state' => ['label' => 'State', 'get' => '_state', 'options' => $stateLabels],
            'os' => ['label' => 'System', 'get' => 'os', 'label_of' => static fn (string $v): string => ucfirst($v)],
            'signatures' => ['label' => 'Signatures', 'get' => '_stale', 'options' => ['stale' => 'Out of date']],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $vm['client_id']),
        'detail' => static fn (array $d): string => rivetSecDetailGrid([
            'Computer' => rmmH($d['hostname']),
            'System' => rmmH($d['os']),
            'ClamAV version' => !$d['reported'] ? 'Never checked: the computer has not answered a status check yet.' : ($d['version'] !== null ? rmmH((string) $d['version']) : 'Not installed (the computer answered).'),
            'Service' => $d['reported'] ? rivetSecHealthPill((string) $d['health']) : '',
            'Signatures' => $d['sig_age'] !== null ? rmmH(rivetSecAge($d['sig_age'])) . ' old' : '',
            'Last reported' => $d['last_seen'] !== '' ? rmmxWhen($d['last_seen']) : '',
            'Department' => rmmH((string) ($clients[(int) $d['client_id']] ?? '')),
        ]),
        'empty' => ['desktop', 'No enrolled computers', 'Enrol a computer with the endpoint agent first.', (!empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_endpoint_agent.php">Endpoint agent setup</a>' : '')],
    ]) . ($vm['capped'] ? '<p class="small text-muted mt-2">Showing the first 200 computers.</p>' : '')
        . '<p class="small text-muted mt-2">A check or a scan is a signed job; the computer answers at its next check-in and the result appears here and under Threat detections. Needs the Jobs switch and an agent built with ClamAV support.</p>';
}

// ---------------------------------------------------------------- Quarantine

function rivetSecQuarantineView(array $ctx, array $get, int $clientId): array
{
    $f = rivetSecFanOut($ctx, $clientId, ['clamav', 'quarantine'], ['limit' => '200']);
    $items = $f['items'];

    return ['error' => $f['error'], 'client_id' => $clientId, 'items' => $items, 'status' => ''];
}

function rivetSecQuarantinePage(array $vm, array $ctx, array $clients): string
{
    $page = '/agent/security_quarantine.php';
    $o = rivetSecHead($ctx, 'lock', 'Quarantine', 'Files ClamAV found that have been moved into quarantine on your computers. The file stays on its computer, locked away from running; Rivet keeps only a record. Restore puts it back where it was, "Not a threat" restores it and records that the scanner was wrong, Delete removes it for good.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    if ($vm['error'] !== '') {
        return $o . rivetSecAlert($vm['error']);
    }
    $devices = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $vm['items']));
    $rows = array_map(static function (array $x) use ($devices): array {
        $x['_host'] = (string) ($devices[(int) $x['device_id']]['hostname'] ?? '');

        return $x;
    }, $vm['items']);
    $manage = rivetSecCan($ctx, 'security.manage', $vm['client_id']);
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $words = ['quarantined' => ['warn', 'In quarantine'], 'restored' => ['info', 'Restored'], 'false_positive' => ['ok', 'Not a threat'], 'deleted' => ['off', 'Deleted']];
    $cols = [
        'threat' => ['label' => 'Threat', 'sort' => 'threat', 'cell' => static fn (array $x): string => rmmH((string) $x['threat'])],
        'path' => ['label' => 'File', 'sort' => 'original_path', 'class' => 'secx-wrap small font-monospace text-break', 'cell' => static fn (array $x): string => rmmH((string) $x['original_path'])],
        'device' => ['label' => 'Computer', 'sort' => '_host', 'cell' => static fn (array $x): string => rivetSecDeviceLink($devices, (int) $x['device_id'])],
    ] + rivetSecDeptCol($clients) + [
        'size' => ['label' => 'Size', 'sort' => 'size_bytes', 'cell' => static fn (array $x): string => rmmH(number_format(((int) $x['size_bytes']) / 1024, 1)) . ' KB'],
        'status' => ['label' => 'Status', 'sort' => 'status', 'cell' => static function (array $x) use ($words): string {
            [$k, $w] = $words[(string) $x['status']] ?? ['off', (string) $x['status']];

            return rivetRmmUiPill($k, $w);
        }],
        'since' => ['label' => 'Since', 'sort' => 'quarantined_at', 'cell' => static fn (array $x): string => rmmxWhen($x['quarantined_at'] ?? null)],
    ];
    if ($manage) {
        $cols['actions'] = ['label' => '', 'class' => 'text-nowrap', 'cell' => static function (array $x) use ($ctx, $return): string {
            if ($x['status'] !== 'quarantined') {
                return '';
            }
            $f = ['client_id' => (int) $x['client_id'], 'item_id' => (int) $x['id']];

            return rivetSecActionMenu([
                rivetRmmAutoActionForm('security', 'quarantine_restore', $f, $ctx['csrf'], $return, 'Restore', 'btn btn-sm btn-outline-secondary', 'Put this file back where it was? It will be able to run again.'),
                rivetRmmAutoActionForm('security', 'quarantine_false_positive', $f, $ctx['csrf'], $return, 'Not a threat', 'btn btn-sm btn-outline-success', 'Restore this file and record that ClamAV was wrong about it?'),
                rivetRmmAutoActionForm('security', 'quarantine_delete', $f, $ctx['csrf'], $return, 'Delete', 'btn btn-sm btn-outline-danger', 'Delete this file from the computer for good? This cannot be undone.'),
            ]);
        }];
    }

    return $o . rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $vm['client_id']], 'rows' => $rows, 'cols' => $cols, 'sort' => ['since', 'DESC'], 'per' => 15, 'search_hint' => 'Search threats, files, computers',
        'search' => static fn (array $x): string => rivetSecSearchText($x, $clients, ['threat', 'original_path', '_host']),
        'filters' => [
            'status' => ['label' => 'Status', 'get' => 'status', 'options' => array_map(static fn (array $w): string => $w[1], $words)],
            'computer' => ['label' => 'Computer', 'get' => '_host', 'label_of' => static fn (string $v): string => $v],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $vm['client_id']),
        'detail' => static fn (array $x): string => rivetSecDetailGrid([
            'Threat' => rmmH((string) $x['threat']),
            'Original file' => '<span class="font-monospace small text-break">' . rmmH((string) $x['original_path']) . '</span>',
            'Computer' => rivetSecDeviceLink($devices, (int) $x['device_id']),
            'Department' => rmmH((string) ($clients[(int) $x['client_id']] ?? '')),
            'Size' => rmmH(number_format(((int) $x['size_bytes']) / 1024, 1)) . ' KB',
            'Status' => rivetRmmUiPill(($words[(string) $x['status']] ?? ['off'])[0], ($words[(string) $x['status']] ?? [1 => (string) $x['status']])[1]),
            'Quarantined' => rmmxWhen($x['quarantined_at'] ?? null),
            'Last change' => !empty($x['updated_at']) ? rmmxWhen((string) $x['updated_at']) : '',
        ]),
        'empty' => ['lock-open', 'Nothing in quarantine', 'Files appear here once they have been quarantined. Quarantine is offered on a ClamAV detection under Threat detections.', '<a class="btn btn-outline-secondary" href="/agent/security_threats.php">Threat detections</a>'],
    ]) . rivetRmmAutoConfirmModal() . '<p class="small text-muted mt-2">A restore or delete is a signed job. The record changes when the computer confirms it, at its next check-in.</p>';
}

// ---------------------------------------------------------------- Managed agents (Wazuh)

function rivetSecAgentsPage(array $vm, array $ctx, array $clients, bool $manage, bool $managerEdit): string
{
    $page = '/agent/security_agents.php';
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $link = rivetSecWazuhState($ctx['mysqli'], null, false);
    $wzNow = rivetSecOverviewData($ctx, 0);
    foreach (is_array($wzNow['providers'] ?? null) ? $wzNow['providers'] : [] as $p) {
        if (($p['provider'] ?? '') === 'wazuh') {
            $link = rivetSecWazuhState($ctx['mysqli'], $p, rivetSecWazuhSynced($ctx['mysqli']));
            break;
        }
    }
    $ready = in_array($link['key'], ['ok', 'degraded', 'unsynced'], true);
    if ($manage && !$vm['none'] && !$ready) {
        $why = $link['key'] === 'down' ? 'The manager is not answering.' : 'The connection has not been tested yet.';
    }
    $head = $manage && !$vm['none'] && $ready ? rivetRmmAutoActionForm('security', 'wazuh_sync', ['client_id' => $vm['client_id']], $ctx['csrf'], $return, '<i class="fas fa-link me-1" aria-hidden="true"></i>Link agents to computers', 'btn btn-sm btn-outline-secondary', '', 'Match agents to computers by host name' . ($vm['client_id'] > 0 ? ' in this department' : ' across the company') . '. Nothing is created.') : ($manage && !$vm['none'] ? '<button type="button" class="btn btn-sm btn-outline-secondary" disabled><i class="fas fa-link me-1" aria-hidden="true"></i>Link agents to computers</button><div class="small text-muted mt-1">' . rmmH($why ?? '') . (!empty($GLOBALS['session_is_admin']) ? ' <a href="/admin/settings_security_connections.php">Test the connection</a>' : ' An administrator tests the connection.') . '</div>' : '');
    $o = rivetSecHead($ctx, 'network-wired', 'Managed agents', 'The Wazuh agents of the company and the computers they belong to. Rivet links an agent to a computer only when exactly one computer has the same host name; it never creates a computer and never guesses.', $head);
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    if ($vm['none']) {
        $wz = rivetSecWazuhState($ctx['mysqli'], null, false);

        return $o . rivetSecEmpty('plug', $wz['key'] === 'off' ? 'Wazuh is switched off' : 'Wazuh is not connected', !empty($GLOBALS['session_is_admin']) ? 'Set up the company\'s Wazuh connection first.' : 'An administrator sets up the company\'s Wazuh connection first.',
            (!empty($GLOBALS['session_is_admin']) ? '<a class="btn btn-primary" href="/admin/settings_security_connections.php">Set up the connection</a>' : ''));
    }
    if (!empty($vm['deferred'])) {
        return $o . rivetSecAgentsDeferred($ctx, $clients);
    }
    if ($vm['error'] !== '') {
        return $o . rivetSecAlert($vm['error']);
    }
    $workClient = $vm['client_id'] > 0 ? $vm['client_id'] : (int) array_key_first($clients);   // the manager's groups are company-wide: any department the user sees will do
    $devices = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $a): int => (int) ($a['device_id'] ?? 0), $vm['agents']));
    $groupNames = array_values(array_filter(array_map(static fn (array $g): string => (string) ($g['name'] ?? ''), $vm['groups']), static fn (string $n): bool => $n !== ''));
    $rows = array_map(static function (array $a) use ($devices): array {
        $a['_linked'] = (int) ($a['device_id'] ?? 0) > 0 ? 'linked' : 'unlinked';
        $a['_host'] = (string) ($devices[(int) ($a['device_id'] ?? 0)]['hostname'] ?? '');
        $a['_groups'] = implode(', ', array_map('strval', is_array($a['groups'] ?? null) ? $a['groups'] : []));

        return $a;
    }, $vm['agents']);
    $cols = [
        'name' => ['label' => 'Agent', 'sort' => 'name', 'cell' => static fn (array $a): string => rmmH((string) ($a['name'] ?? '')) . '<div class="small text-muted">' . rmmH(implode(' · ', array_filter([(string) ($a['ip'] ?? ''), (string) ($a['os'] ?? ''), (string) ($a['version'] ?? '')], static fn (string $v): bool => $v !== ''))) . '</div>'],
        'status' => ['label' => 'Status', 'sort' => 'status', 'cell' => static fn (array $a): string => rivetSecAgentStatusPill((string) ($a['status'] ?? '')) . '<div class="small text-muted">' . rmmxWhen($a['last_keep_alive'] ?? null) . '</div>'],
        'computer' => ['label' => 'Computer', 'sort' => '_host', 'cell' => static fn (array $a): string => (int) ($a['device_id'] ?? 0) > 0 ? rivetSecDeviceLink($devices, (int) $a['device_id']) : rivetRmmUiPill('off', 'Not linked')],
    ] + rivetSecDeptCol($clients) + [
        'groups' => ['label' => 'Groups', 'sort' => '_groups', 'cell' => static fn (array $a): string => $a['_groups'] === '' ? '<span class="text-muted">-</span>' : rmmH($a['_groups'])],
    ];
    if (!empty($GLOBALS['session_is_admin'])) {
        $cols['unlink'] = ['label' => '', 'class' => 'text-end', 'cell' => static fn (array $a): string => (int) ($a['device_id'] ?? 0) < 1 ? '' : rivetRmmAutoActionForm('security', 'wazuh_unlink',
            ['device_id' => (int) $a['device_id'], 'client_id' => (int) ($a['client_id'] ?? 0)], $ctx['csrf'], $return, 'Unlink', 'btn btn-sm btn-outline-secondary', 'Unlink this agent from the computer? You can link the pair again under Administration.')];
    }
    if ($managerEdit && $groupNames !== []) {
        $cols['actions'] = ['label' => '', 'cell' => static function (array $a) use ($ctx, $return, $groupNames): string {
            $did = (int) ($a['device_id'] ?? 0);
            if ($did < 1) {
                return '';
            }
            $c = '<form method="post" action="/agent/post/security.php" class="d-flex" style="gap:4px">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="action" value="wazuh_group_assign"><input type="hidden" name="client_id" value="' . (int) ($a['client_id'] ?? 0) . '"><input type="hidden" name="device_id" value="' . $did . '">'
                . '<label class="visually-hidden" for="ag' . $did . '">Group</label><select class="form-select form-select-sm w-auto" id="ag' . $did . '" name="group" required><option value="" selected disabled>Choose group…</option>';
            foreach ($groupNames as $n) {
                $c .= '<option value="' . rmmH($n) . '">' . rmmH($n) . '</option>';
            }

            return $c . '</select><button class="btn btn-sm btn-outline-secondary" title="Add this computer\'s agent to the group in Wazuh">Add</button></form>';
        }];
    }
    $o .= rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $vm['client_id']] + (isset($_GET['agents']) ? ['agents' => 'all'] : []), 'rows' => $rows, 'cols' => $cols, 'sort' => ['name', 'ASC'], 'per' => 15, 'search_hint' => 'Search agents, addresses, computers',
        'search' => static fn (array $a): string => rivetSecSearchText($a, $clients, ['name', 'ip', 'id', '_host', '_groups', 'os']),
        'filters' => [
            'status' => ['label' => 'Status', 'get' => 'status', 'label_of' => static fn (string $v): string => ucfirst(str_replace('_', ' ', $v))],
            'link' => ['label' => 'Link', 'get' => '_linked', 'options' => ['linked' => 'Linked to a computer', 'unlinked' => 'Not linked']],
            'group' => ['label' => 'Group', 'get' => static fn (array $a): string => (string) (is_array($a['groups'] ?? null) && $a['groups'] !== [] ? $a['groups'][0] : ''), 'label_of' => static fn (string $v): string => $v],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $vm['client_id']),
        'detail' => static fn (array $a): string => rivetSecDetailGrid([
            'Agent' => rmmH((string) ($a['name'] ?? '')) . ' <span class="small text-muted">(' . rmmH((string) ($a['id'] ?? '')) . ')</span>',
            'Status' => rivetSecAgentStatusPill((string) ($a['status'] ?? '')),
            'Last keep-alive' => rmmxWhen($a['last_keep_alive'] ?? null),
            'Address' => rmmH((string) ($a['ip'] ?? '')),
            'System' => rmmH((string) ($a['os'] ?? '')),
            'Version' => rmmH((string) ($a['version'] ?? '')),
            'Groups' => rmmH($a['_groups']),
            'Computer' => (int) ($a['device_id'] ?? 0) > 0 ? rivetSecDeviceLink($devices, (int) $a['device_id']) : 'Not linked: no computer has exactly this host name.',
            'Department' => rmmH((string) ($clients[(int) ($a['client_id'] ?? 0)] ?? '')),
        ]),
        'empty' => ['network-wired', 'No agents linked yet', 'Agents show here once they are linked to a computer with the same host name. Use Link agents to match them now.'],
    ]) . ($vm['capped'] ? '<p class="small text-muted">Showing the first 500 agents.</p>' : '');
    $o .= '<div class="card mt-3"><div class="card-header"><h4 class="card-title mb-0">Groups</h4></div><div class="card-body">';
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

    return $o . '</div></div>' . (!empty($GLOBALS['session_is_admin']) ? rivetRmmAutoConfirmModal() : '');
}

/** The company-wide view before anything is asked of the manager: what the last sync stored, and the two ways to see the agents. */
function rivetSecAgentsDeferred(array $ctx, array $clients): string
{
    $page = '/agent/security_agents.php';
    $cov = rivetSecOverviewData($ctx, 0)['coverage'] ?? [];
    $linked = is_array($cov['by_provider'] ?? null) ? (int) ($cov['by_provider']['wazuh'] ?? 0) : 0;
    $o = '<div class="card mb-3"><div class="card-body"><dl class="secx-live mb-3"><div><dt>Computers with Wazuh results</dt><dd>' . $linked . '</dd></div>' . rivetSecWazuhSyncRows($ctx) . '</dl>'
        . '<div class="d-flex flex-wrap align-items-center" style="gap:.75rem"><a class="btn btn-primary" href="' . $page . '?agents=all" data-sec-load="Asking the Wazuh manager…"><i class="fas fa-list me-1" aria-hidden="true"></i>Show all agents</a>'
        . '<span class="text-muted">or one department:</span>' . rivetSecClientPicker($page, $clients, 0, true, 'Choose a department') . '</div>'
        . '<p class="small text-muted mb-0 mt-2">The list is read from the Wazuh manager when you ask, so showing every department takes longer.</p></div></div>';

    return $o . '<script nonce="' . rmmH((string) ($GLOBALS['csp_nonce'] ?? '')) . '">document.querySelectorAll("[data-sec-load]").forEach(function(a){a.addEventListener("click",function(){a.classList.add("disabled");a.innerHTML=\'<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>\';a.appendChild(document.createTextNode(a.dataset.secLoad));});});</script>';
}

// ---------------------------------------------------------------- Scan history

/** A scan whose report was applied but did not say how many files it looked at (a scan through a running clamd never does): "not reported", never 0. */
function rivetSecScanUncounted(array $x): bool
{
    return ($x['kind'] ?? '') === 'scan' && ($x['scanned_files'] ?? null) === null && ($x['infected_files'] ?? null) !== null;
}

function rivetSecScansPage(array $ctx, array $clients, int $clientId, array $get): string
{
    $page = '/agent/security_scans.php';
    $o = rivetSecHead($ctx, 'history', 'Scan history', 'Every ClamAV request sent to your computers, newest first: scans, status checks and quarantine jobs, and how each ended. File names and threat names are on the Threat detections and Quarantine tabs.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $f = rivetSecFanOut($ctx, $clientId, ['clamav', 'scans'], ['limit' => '200']);
    if ($f['error'] !== '') {
        return $o . rivetSecAlert($f['error']);
    }
    $names = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $f['items']));
    $why = rivetSecJobReasons($ctx['mysqli'], array_map(static fn (array $x): string => (string) ($x['id'] ?? ''), $f['items']));
    $rows = array_map(static function (array $x) use ($names, $why): array {
        $x['_host'] = (string) ($names[(int) $x['device_id']]['hostname'] ?? '');
        // Core's summary is only the state word unless files were counted: show the reason for a failure, and nothing where there is nothing to add
        $summary = (string) ($x['summary'] ?? '');
        $x['summary'] = ($why[(string) ($x['id'] ?? '')] ?? '') !== '' ? $why[(string) $x['id']] : (($x['scanned_files'] ?? null) !== null || rivetSecScanUncounted($x) ? $summary : '');
        if (($x['result'] ?? '') === 'apply_failed') {   // the computer answered, but what it found was lost: never shown as a success
            $x['state'] = 'apply_failed';
            $x['summary'] = 'Result could not be saved - scan again';
        }

        return $x;
    }, $f['items']);
    $pill = static fn (string $st): string => match ($st) { 'succeeded' => rivetRmmUiPill('ok', 'Succeeded'), 'apply_failed' => rivetRmmUiPill('crit', 'Result not saved'), 'failed', 'timed_out', 'refused' => rivetRmmUiPill('crit', ucfirst(str_replace('_', ' ', $st))), '' => rivetRmmUiPill('off', 'Unknown'), default => rivetRmmUiPill('warn', ucfirst(str_replace('_', ' ', $st))) };
    $cols = [
        'requested' => ['label' => 'Requested', 'sort' => 'requested_at', 'cell' => static fn (array $x): string => rmmxWhen($x['requested_at'] ?? null)],
        'device' => ['label' => 'Computer', 'sort' => '_host', 'cell' => static fn (array $x): string => rivetSecDeviceLink($names, (int) $x['device_id'])],
    ] + rivetSecDeptCol($clients) + [
        'kind' => ['label' => 'Kind', 'sort' => 'kind', 'cell' => static fn (array $x): string => rmmH(ucfirst((string) $x['kind']))],
        'source' => ['label' => 'Source', 'sort' => 'source', 'cell' => static fn (array $x): string => rmmH(ucfirst((string) ($x['source'] ?? '')))],
        'state' => ['label' => 'Result', 'sort' => 'state', 'cell' => static fn (array $x): string => $pill((string) ($x['state'] ?? ''))],
        'files' => ['label' => 'Files', 'sort' => static fn (array $x): string => (string) ($x['scanned_files'] ?? ''), 'cell' => static function (array $x): string {
            $inf = $x['infected_files'] ?? null;

            $files = ($x['scanned_files'] ?? null) !== null ? (string) (int) $x['scanned_files'] : (rivetSecScanUncounted($x) ? 'not reported' : '-');

            return $files . ($inf ? ' <span class="text-danger">(' . (int) $inf . ' infected)</span>' : '');
        }],
        'summary' => ['label' => 'Details', 'class' => 'secx-wrap small', 'cell' => static fn (array $x): string => rmmH(mb_substr((string) ($x['summary'] ?? ''), 0, 200))],
    ];

    return $o . rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $clientId], 'rows' => $rows, 'cols' => $cols, 'sort' => ['requested', 'DESC'], 'per' => 15, 'search_hint' => 'Search computers and summaries',
        'search' => static fn (array $x): string => rivetSecSearchText($x, $clients, ['_host', 'summary']),
        'filters' => [
            'kind' => ['label' => 'Kind', 'get' => 'kind', 'options' => ['scan' => 'Scan', 'status' => 'Status check', 'quarantine' => 'Quarantine']],
            'state' => ['label' => 'Result', 'get' => 'state', 'label_of' => static fn (string $v): string => ucfirst(str_replace('_', ' ', $v))],
            'computer' => ['label' => 'Computer', 'get' => '_host', 'label_of' => static fn (string $v): string => $v],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $clientId),
        'detail' => static fn (array $x): string => rivetSecDetailGrid([
            'Requested by' => rmmH(ucfirst((string) ($x['source'] ?? ''))),
            'Started' => !empty($x['started_at']) ? rmmxWhen($x['started_at']) : '',
            'Finished' => !empty($x['finished_at']) ? rmmxWhen($x['finished_at']) : '',
            'Files scanned' => ($x['scanned_files'] ?? null) !== null ? (string) (int) $x['scanned_files'] : (rivetSecScanUncounted($x) ? 'not reported' : ''),
            'Infected files' => ($x['infected_files'] ?? null) !== null ? (string) (int) $x['infected_files'] : '',
            'Details' => rmmH((string) ($x['summary'] ?? '')),
        ]),
        'empty' => ['history', 'Nothing yet', 'Scans and checks appear here after they are requested.', '<a class="btn btn-primary" href="/agent/security_clamav.php">Open ClamAV</a>'],
    ]);
}

// ---------------------------------------------------------------- Configuration: profiles

function rivetSecCfgProfilesPage(array $ctx, array $clients, int $clientId): string
{
    $page = '/admin/config_profiles.php';
    $o = rivetSecCfgHead($ctx, $clientId, 'sliders-h', 'Profiles and templates', 'Configuration management keeps the settings of ClamAV and Wazuh on your computers as profiles, so a change is reviewed before it reaches anything. Write a profile as a draft, validate it, then publish a numbered revision; a technician\'s revision waits for a super administrator or manager to approve it.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $d = rivetSecCfgData($ctx, $clientId);
    if ($d['error'] !== '') {
        return $o . rivetSecAlert($d['error']);
    }
    $canAny = false;
    foreach (array_keys($clients) as $cid) {
        $canAny = $canAny || rivetSecCan($ctx, 'config.edit', (int) $cid);
    }
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $prov = rivetSecCfgProviders($ctx);
    $cols = [
        'name' => ['label' => 'Name', 'sort' => 'name', 'cell' => static fn (array $p): string => '<strong>' . rmmH((string) $p['name']) . '</strong>'],
        'provider' => ['label' => 'Tool', 'sort' => 'provider', 'cell' => static fn (array $p): string => rmmH(rivetSecProvLabel((string) $p['provider']))],
        'layer' => ['label' => 'Applies to', 'sort' => 'layer', 'cell' => static fn (array $p): string => rmmH(rivetSecLayerLabel($p))],
    ] + rivetSecDeptCol($clients) + [
        'format' => ['label' => 'Format', 'sort' => 'format', 'cell' => static fn (array $p): string => rmmH(strtoupper((string) $p['format']))],
        'status' => ['label' => 'State', 'sort' => 'status', 'cell' => static fn (array $p): string => rivetSecCfgStatusPill((string) $p['status'])],
        'updated' => ['label' => 'Changed', 'sort' => 'updated_at', 'cell' => static fn (array $p): string => rmmxWhen($p['updated_at'] ?? null)],
        'actions' => ['label' => '', 'class' => 'text-nowrap', 'cell' => static function (array $p) use ($ctx, $return): string {
            $q = '?client_id=' . (int) $p['client_id'] . '&profile_id=' . (int) $p['id'];
            $edit = rivetSecCan($ctx, 'config.edit', (int) $p['client_id']);

            return '<a class="btn btn-sm btn-outline-secondary" href="/admin/config_editor.php' . $q . '">' . ($edit ? 'Edit' : 'View') . '</a> ' . rivetSecActionMenu([
                '<a class="btn btn-sm btn-outline-secondary" href="/admin/config_revisions.php' . $q . '">Revisions</a>',
                $edit ? rivetRmmAutoActionForm('config_mgmt', 'config_profile_delete', ['client_id' => (int) $p['client_id'], 'profile_id' => (int) $p['id']], $ctx['csrf'], $return, 'Delete', 'btn btn-sm btn-outline-danger', 'Delete the profile "' . (string) $p['name'] . '"? Published revisions stay.') : '',
            ], 'More');
        }],
    ];
    $o .= rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $clientId], 'rows' => $d['profiles'], 'cols' => $cols, 'sort' => ['name', 'ASC'], 'per' => 15, 'search_hint' => 'Search profiles and settings',
        'search' => static fn (array $p): string => rivetSecSearchText($p, $clients, ['name', 'provider', 'body']),
        'filters' => [
            'provider' => ['label' => 'Tool', 'get' => 'provider', 'label_of' => static fn (string $v): string => rivetSecProvLabel($v)],
            'status' => ['label' => 'State', 'get' => 'status', 'label_of' => static fn (string $v): string => ucfirst($v)],
            'layer' => ['label' => 'Applies to', 'all' => 'Any scope', 'get' => 'layer', 'label_of' => static fn (string $v): string => ucfirst($v)],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $clientId),
        'detail' => static fn (array $p): string => rivetSecDetailGrid([
            'Name' => rmmH((string) $p['name']),
            'Tool' => rmmH(rivetSecProvLabel((string) $p['provider'])),
            'Applies to' => rmmH(rivetSecLayerLabel($p)),
            'Department' => rmmH((string) ($clients[(int) $p['client_id']] ?? '')),
            'State' => rivetSecCfgStatusPill((string) $p['status']),
            'Created' => rmmxWhen($p['created_at'] ?? null),
            'Changed' => rmmxWhen($p['updated_at'] ?? null),
        ], '<h6 class="mt-3">Draft settings</h6><pre class="secx-body">' . rmmH((string) ($p['body'] ?? '')) . '</pre>'),
        'empty' => ['file-code', 'No profiles yet', $canAny ? 'Create the first one with New profile below.' : 'Nothing has been configured yet.'],
    ]) . rivetRmmAutoConfirmModal();
    if (!$canAny) {
        return $o;
    }
    $o .= '<details class="mt-3 secx-new"><summary class="btn btn-primary"><i class="fas fa-plus me-1" aria-hidden="true"></i>New profile</summary><div class="card mt-2"><div class="card-body"><form method="post" action="/agent/post/config_mgmt.php" autocomplete="off">' . rivetRmmAutoHidden($ctx['csrf'], $return)
        . '<input type="hidden" name="action" value="config_profile_create"><div class="row g-3">'
        . '<div class="col-md-3"><label class="form-label" for="np_name">Name</label><input class="form-control" id="np_name" name="name" maxlength="120" required></div>'
        . '<div class="col-md-3"><label class="form-label" for="np_prov">Tool</label><select class="form-select" id="np_prov" name="provider">';
    foreach ($prov as $id => $label) {
        $o .= '<option value="' . rmmH($id) . '">' . rmmH($label) . '</option>';
    }
    $o .= '</select></div><div class="col-md-3"><label class="form-label" for="np_fmt">Format</label><select class="form-select" id="np_fmt" name="format"><option value="json">JSON</option></select><div class="form-text">ClamAV settings are JSON: {"clamd.MaxThreads": 8}.</div></div>'
        . '<div class="col-md-3"><label class="form-label" for="np_client">Applies to</label><select class="form-select" id="np_client" name="client_id" required><option value="">Choose a department</option>';
    foreach ($clients as $id => $name) {
        if (rivetSecCan($ctx, 'config.edit', (int) $id)) {
            $o .= '<option value="' . (int) $id . '"' . ($id === $clientId ? ' selected' : '') . '>' . rmmH($name) . '</option>';
        }
    }
    $o .= '</select><div class="form-text">The computers of this department.</div></div>'
        . '<div class="col-12"><label class="form-label" for="np_body">Settings</label><textarea class="form-control font-monospace" id="np_body" name="body" rows="8" required>{}</textarea></div></div>'
        . '<button class="btn btn-primary mt-3"><i class="fas fa-plus me-1" aria-hidden="true"></i>Create draft</button><div class="form-text">Passwords never go in a profile.</div></form></div></div></details>';

    return $o;
}

/** "Client", "Group 4" ... in words. */
function rivetSecLayerLabel(array $p): string
{
    $l = (string) ($p['layer'] ?? 'client');
    $ref = (string) ($p['layer_ref'] ?? '');

    return $l === 'client' ? 'Whole department' : ucfirst($l) . ($ref !== '' ? ' ' . $ref : '');
}

// ---------------------------------------------------------------- Configuration: editor

function rivetSecCfgEditorPage(array $ctx, array $clients, int $clientId, int $profileId): string
{
    $page = '/admin/config_editor.php';
    $o = rivetSecCfgHead($ctx, $clientId, 'edit', 'Editor', 'Edit the draft, check it with Validate, and Publish to make a numbered revision. Nothing reaches a computer until a revision is approved and deployed.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $r = $profileId > 0 && $clientId > 0 ? rivetSecApi($ctx, 'GET', ['security_config', 'profiles', $profileId], ['client_id' => (string) $clientId]) : null;
    if ($r === null || !$r['ok']) {
        $msg = $r !== null ? rivetSecAlert($r['error'] !== '' ? $r['error'] : 'That profile was not found.') : '';
        $d = rivetSecCfgData($ctx, 0);
        $cols = [
            'name' => ['label' => 'Profile', 'sort' => 'name', 'cell' => static fn (array $p): string => '<strong>' . rmmH((string) $p['name']) . '</strong>'],
            'provider' => ['label' => 'Tool', 'sort' => 'provider', 'cell' => static fn (array $p): string => rmmH(rivetSecProvLabel((string) $p['provider']))],
        ] + rivetSecDeptCol($clients) + [
            'status' => ['label' => 'State', 'sort' => 'status', 'cell' => static fn (array $p): string => rivetSecCfgStatusPill((string) $p['status'])],
            'updated' => ['label' => 'Changed', 'sort' => 'updated_at', 'cell' => static fn (array $p): string => rmmxWhen($p['updated_at'] ?? null)],
            'open' => ['label' => '', 'cell' => static fn (array $p): string => '<a class="btn btn-sm btn-primary" href="' . $page . '?client_id=' . (int) $p['client_id'] . '&profile_id=' . (int) $p['id'] . '">Open in editor</a>'],
        ];

        return $o . $msg . '<h5 class="mb-2">Choose a profile to edit</h5>' . rivetSecList([
            'base' => $page, 'rows' => $d['profiles'], 'cols' => $cols, 'sort' => ['name', 'ASC'], 'per' => 15, 'search_hint' => 'Search profiles',
            'search' => static fn (array $p): string => rivetSecSearchText($p, $clients, ['name', 'provider']),
            'filters' => ['provider' => ['label' => 'Tool', 'get' => 'provider', 'label_of' => static fn (string $v): string => rivetSecProvLabel($v)], 'status' => ['label' => 'State', 'get' => 'status', 'label_of' => static fn (string $v): string => ucfirst($v)]],
            'empty' => ['file-code', 'No profiles yet', 'Create one under Profiles and templates.', '<a class="btn btn-primary" href="/admin/config_profiles.php">Profiles and templates</a>'],
        ]);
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
    $revs = rivetSecApi($ctx, 'GET', ['security_config', 'profiles', $profileId, 'revisions'], ['client_id' => (string) $clientId]);
    $items = $revs['ok'] && is_array($revs['data']['items'] ?? null) ? $revs['data']['items'] : [];
    usort($items, static fn (array $a, array $b): int => (int) $b['number'] <=> (int) $a['number']);
    $last = $items[0] ?? null;
    $lastBody = $last !== null ? rivetSecRevisionBody($ctx, $clientId, (int) $last['id']) : null;
    $left = '<div class="card"><div class="card-header d-flex align-items-center"><h4 class="card-title mb-0 me-auto">' . rmmH((string) $p['name']) . '</h4>' . rivetSecCfgStatusPill((string) $p['status']) . '</div><div class="card-body">'
        . rivetSecDetailGrid(['Tool' => rmmH(rivetSecProvLabel((string) $p['provider'])), 'Format' => rmmH(strtoupper((string) $p['format'])), 'Applies to' => rmmH(rivetSecLayerLabel($p)) . ' of ' . rmmH((string) ($clients[$clientId] ?? '')), 'Changed' => rmmxWhen($p['updated_at'] ?? null)])
        . '<form method="post" action="/agent/post/config_mgmt.php" autocomplete="off">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="client_id" value="' . $clientId . '"><input type="hidden" name="profile_id" value="' . $profileId . '">'
        . '<label class="form-label" for="cfg_body">Settings</label><textarea class="form-control font-monospace" id="cfg_body" name="body" rows="16"' . ($edit ? '' : ' readonly') . ' spellcheck="false">' . rmmH((string) $p['body']) . '</textarea>' . $hint;
    if ($edit) {
        // Publishing is bound to the draft shown here: Core refuses (409) when somebody changed it in the meantime. The button says whether publishing also approves it.
        $out = rivetSecApi($ctx, 'GET', ['security_config', 'profiles', $profileId, 'publish_outcome'], ['client_id' => (string) $clientId]);
        $publish = $out['ok'] && ($out['data']['outcome'] ?? '') === 'approved' ? 'Approve and publish' : 'Publish';
        $left .= '<input type="hidden" name="content_hash" value="' . rmmH((string) ($p['content_hash'] ?? '')) . '"><div class="mt-3 d-flex flex-wrap" style="gap:8px"><button class="btn btn-primary" name="action" value="config_profile_save"><i class="fas fa-save me-1" aria-hidden="true"></i>Save draft</button>'
            . '<button class="btn btn-outline-secondary" name="action" value="config_profile_validate">Validate</button>'
            . '<button class="btn btn-outline-success" name="action" value="config_profile_publish" title="Make a numbered revision from the saved draft shown here">' . $publish . '</button></div>'
            . '<div class="form-text">Validate and Publish use the saved draft: save first.</div>';
    }
    $left .= '</form></div></div>';
    $right = '<div class="card mb-3"><div class="card-header"><h4 class="card-title mb-0">Draft against ' . ($last !== null ? 'revision ' . (int) $last['number'] : 'nothing published') . '</h4></div><div class="card-body">'
        . ($last === null ? '<p class="text-muted small mb-0">Nothing has been published from this profile yet.</p>' : rivetSecLineDiff((string) ($lastBody['body'] ?? ''), (string) $p['body'])) . '</div></div>'
        . '<div class="card"><div class="card-header"><h4 class="card-title mb-0">Revisions</h4><a class="ms-auto small" href="/admin/config_revisions.php?client_id=' . $clientId . '&profile_id=' . $profileId . '">All</a></div>';
    if ($items === []) {
        $right .= '<div class="card-body text-muted small">No revisions yet. Publish the draft to make the first one.</div>';
    } else {
        $right .= '<ul class="list-group list-group-flush">';
        foreach (array_slice($items, 0, 6) as $v) {
            $right .= '<li class="list-group-item d-flex align-items-center" style="gap:8px"><strong>#' . (int) $v['number'] . '</strong><span class="small text-muted me-auto">' . rmmxWhen($v['created_at'] ?? null) . '</span>' . rivetSecCfgStatusPill((string) ($v['approval']['status'] ?? '')) . '</li>';
        }
        $right .= '</ul>';
    }

    return $o . '<div class="row g-3"><div class="col-xl-8">' . $left . '</div><div class="col-xl-4">' . $right . '</div></div></div>';
}

// ---------------------------------------------------------------- Configuration: revisions

function rivetSecCfgRevisionsPage(array $ctx, array $clients, int $clientId, int $profileId, int $revisionId): string
{
    $page = '/admin/config_revisions.php';
    $o = rivetSecCfgHead($ctx, $clientId, 'history', 'Revisions', 'Published revisions never change. Each one shows who published it and whether it has been approved; open one to see what it changed.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $profiles = rivetSecCfgData($ctx, $clientId);
    $names = [];
    foreach ($profiles['profiles'] as $p) {
        $names[(int) $p['id']] = $p;
    }
    $all = [];
    $err = '';
    foreach ($profiles['profiles'] as $p) {
        if ($profileId > 0 && (int) $p['id'] !== $profileId) {
            continue;
        }
        $r = rivetSecApi($ctx, 'GET', ['security_config', 'profiles', (int) $p['id'], 'revisions'], ['client_id' => (string) $p['client_id']]);
        if (!$r['ok']) {
            $err = $err !== '' ? $err : ($r['error'] !== '' ? $r['error'] : 'Revisions could not be read.');
            continue;
        }
        foreach (is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [] as $v) {
            $v['client_id'] = (int) $p['client_id'];
            $v['profile_id'] = (int) ($v['profile_id'] ?? $p['id']);
            $v['_profile'] = (string) $p['name'];
            $v['_approval'] = (string) ($v['approval']['status'] ?? '');
            $all[] = $v;
        }
    }
    $names = rivetSecUserNames($ctx['mysqli'], array_map(static fn (array $v): int => (int) ($v['created_by'] ?? 0), $all));
    foreach ($all as $i => $v) {
        $all[$i]['_by'] = $names[(int) ($v['created_by'] ?? 0)] ?? 'Unknown user';
    }
    if ($all === [] && $err !== '') {
        return $o . rivetSecAlert($err);
    }
    $chips = rivetSecDeptChips($clients, $clientId);
    if ($profileId > 0 && isset($names[$profileId])) {
        $chips['Profile: ' . $names[$profileId]['name']] = rivet_url_without('profile_id');
    }
    $cols = [
        'number' => ['label' => 'Revision', 'sort' => static fn (array $v): int => (int) $v['number'], 'cell' => static fn (array $v): string => '<strong>#' . (int) $v['number'] . '</strong>'],
        'profile' => ['label' => 'Profile', 'sort' => '_profile', 'cell' => static fn (array $v): string => rmmH((string) $v['_profile']) . '<div class="small text-muted">' . rmmH(rivetSecProvLabel((string) $v['provider'])) . '</div>'],
    ] + rivetSecDeptCol($clients) + [
        'by' => ['label' => 'Published by', 'sort' => '_by', 'cell' => static fn (array $v): string => rmmH((string) $v['_by']) . '<div class="small text-muted">' . rmmH(ucfirst(str_replace('_', ' ', (string) ($v['created_by_role'] ?? '')))) . '</div>'],
        'when' => ['label' => 'When', 'sort' => 'created_at', 'cell' => static fn (array $v): string => rmmxWhen($v['created_at'] ?? null)],
        'hash' => ['label' => 'Fingerprint', 'cell' => static fn (array $v): string => '<span class="font-monospace small">' . rmmH(substr((string) $v['content_hash'], 0, 12)) . '</span>'],
        'approval' => ['label' => 'Approval', 'sort' => '_approval', 'cell' => static fn (array $v): string => rivetSecCfgStatusPill((string) $v['_approval']) . (($v['approval']['reason'] ?? '') !== '' ? '<div class="small text-muted">' . rmmH((string) $v['approval']['reason']) . '</div>' : '')],
    ];

    return $o . rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $clientId, 'profile_id' => $profileId], 'rows' => $all, 'cols' => $cols, 'sort' => ['when', 'DESC'], 'per' => 15, 'search_hint' => 'Search profiles and publishers',
        'search' => static fn (array $v): string => rivetSecSearchText($v, $clients, ['_profile', 'provider', '_by']),
        'filters' => [
            'provider' => ['label' => 'Tool', 'get' => 'provider', 'label_of' => static fn (string $v): string => rivetSecProvLabel($v)],
            'approval' => ['label' => 'Approval', 'get' => '_approval', 'label_of' => static fn (string $v): string => ucfirst(str_replace('_', ' ', $v))],
        ],
        'extra_chips' => $chips,
        'detail' => static fn (array $v): string => rivetSecRevisionDetail($ctx, $v, $all),
        'empty' => ['history', 'No revisions yet', 'Publish a draft in the Editor to make the first one.', '<a class="btn btn-primary" href="/admin/config_profiles.php">Profiles and templates</a>'],
    ]);
}

// ---------------------------------------------------------------- Configuration: approvals

function rivetSecCfgApprovalsPage(array $ctx, array $clients, int $clientId): string
{
    $page = '/admin/config_approvals.php';
    $o = rivetSecCfgHead($ctx, $clientId, 'check-double', 'Pending approvals', 'A technician\'s revision needs a super administrator or manager. You can never approve or reject your own. Open a row to see what the revision changes before you decide.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $d = rivetSecCfgData($ctx, $clientId);
    $names = rivetSecUserNames($ctx['mysqli'], array_map(static fn (array $v): int => (int) ($v['created_by'] ?? 0), $d['pending']));
    $rows = array_map(static function (array $v) use ($names): array {
        $v['_profile'] = (string) ($v['profile_name'] ?? 'Profile removed');
        $v['_by'] = $names[(int) ($v['created_by'] ?? 0)] ?? 'Unknown user';

        return $v;
    }, $d['pending']);
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $cols = [
        'profile' => ['label' => 'Profile', 'sort' => '_profile', 'cell' => static fn (array $v): string => rmmH($v['_profile']) . '<div class="small text-muted">' . rmmH(rivetSecProvLabel((string) $v['provider'])) . '</div>'],
        'number' => ['label' => 'Revision', 'sort' => static fn (array $v): int => (int) $v['number'], 'cell' => static fn (array $v): string => '#' . (int) $v['number']],
    ] + rivetSecDeptCol($clients) + [
        'by' => ['label' => 'Published by', 'sort' => '_by', 'cell' => static fn (array $v): string => rmmH((string) $v['_by']) . '<div class="small text-muted">' . rmmH(ucfirst(str_replace('_', ' ', (string) ($v['created_by_role'] ?? '')))) . '</div>'],
        'when' => ['label' => 'Waiting since', 'sort' => 'created_at', 'cell' => static fn (array $v): string => rmmxWhen($v['created_at'] ?? null)],
        'decide' => ['label' => 'Decision', 'class' => 'secx-decide', 'cell' => static function (array $v) use ($ctx, $return): string {
            if ((int) ($v['created_by'] ?? 0) === $ctx['uid']) {
                return '<span class="text-muted small">Your own change: someone else decides.</span>';
            }
            if (!rivetSecCan($ctx, 'config.approve', (int) $v['client_id'])) {
                return '<span class="text-muted small">Needs a super administrator or manager.</span>';
            }

            return '<form method="post" action="/agent/post/config_mgmt.php" class="d-flex align-items-center" style="gap:6px">' . rivetRmmAutoHidden($ctx['csrf'], $return) . '<input type="hidden" name="client_id" value="' . (int) $v['client_id'] . '"><input type="hidden" name="revision_id" value="' . (int) $v['id'] . '">'
                . '<label class="visually-hidden" for="rs' . (int) $v['id'] . '">Reason</label><input class="form-control form-control-sm" id="rs' . (int) $v['id'] . '" name="reason" maxlength="200" placeholder="Reason (optional)">'
                . '<button class="btn btn-sm btn-success" name="action" value="config_revision_approve">Approve</button><button class="btn btn-sm btn-outline-danger" name="action" value="config_revision_reject">Reject</button></form>';
        }],
    ];

    return $o . rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $clientId], 'rows' => $rows, 'cols' => $cols, 'sort' => ['when', 'ASC'], 'per' => 15, 'search_hint' => 'Search profiles and publishers',
        'search' => static fn (array $v): string => rivetSecSearchText($v, $clients, ['_profile', 'provider', '_by']),
        'filters' => ['provider' => ['label' => 'Tool', 'get' => 'provider', 'label_of' => static fn (string $v): string => rivetSecProvLabel($v)], 'by' => ['label' => 'Published by', 'get' => '_by', 'label_of' => static fn (string $v): string => $v]],
        'extra_chips' => rivetSecDeptChips($clients, $clientId),
        'detail' => static function (array $v) use ($ctx, $d): string {
            $siblings = [];
            $r = rivetSecApi($ctx, 'GET', ['security_config', 'profiles', (int) $v['profile_id'], 'revisions'], ['client_id' => (string) $v['client_id']]);
            foreach ($r['ok'] && is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [] as $x) {
                $x['client_id'] = (int) $v['client_id'];
                $x['profile_id'] = (int) ($x['profile_id'] ?? $v['profile_id']);
                $siblings[] = $x;
            }

            return rivetSecRevisionDetail($ctx, $v, $siblings);
        },
        'empty' => ['check-circle', 'Nothing waiting', 'Revisions that need approval appear here.'],
    ]);
}

// ---------------------------------------------------------------- Configuration: deployments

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
    $o = rivetSecCfgHead($ctx, $clientId, 'rocket', 'Deployments', 'A deployment sends one approved revision to chosen computers. With test computers it goes to them first and waits for you to promote it to the rest. Each computer checks the result and reports back; open a row to see every computer\'s result.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $d = rivetSecCfgData($ctx, $clientId);
    if ($d['error'] !== '') {
        return $o . rivetSecAlert($d['error']);
    }
    $rv = rivetSecFanOut($ctx, $clientId, ['security_config', 'revisions'], ['approval' => 'all', 'limit' => '200']);
    $revMap = [];
    foreach ($rv['items'] as $v) {
        $revMap[(int) $v['id']] = $v;
    }
    $rows = array_map(static function (array $x) use ($revMap): array {
        $r0 = $revMap[(int) $x['revision_id']] ?? null;
        $x['_name'] = (string) ($r0['profile_name'] ?? 'Profile removed');
        $x['_provider'] = (string) ($r0['provider'] ?? '');
        $x['_number'] = $r0['number'] ?? null;

        return $x;
    }, $d['deployments']);
    // ?deployment_id=N (after creating or acting on one): show that deployment, opened, with a way back to all of them.
    $only = $depId > 0 ? array_values(array_filter($rows, static fn (array $x): bool => (int) $x['id'] === $depId)) : [];
    if ($only !== []) {
        $rows = $only;
        $o .= '<p class="mb-2">Showing deployment #' . $depId . '. <a href="' . $page . ($clientId > 0 ? '?client_id=' . $clientId : '') . '">Show all deployments</a></p>';
    } elseif ($depId > 0) {
        $o .= '<div class="alert alert-warning" role="status">Deployment #' . $depId . ' was not found. All deployments are shown.</div>';
    }
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $cols = [
        'id' => ['label' => '#', 'sort' => static fn (array $x): int => (int) $x['id'], 'cell' => static fn (array $x): string => '<strong>' . (int) $x['id'] . '</strong>'],
        'profile' => ['label' => 'Profile', 'sort' => '_name', 'cell' => static fn (array $x): string => rmmH($x['_name']) . '<div class="small text-muted">' . rmmH(rivetSecProvLabel($x['_provider'])) . '</div>'],
        'rev' => ['label' => 'Revision', 'sort' => static fn (array $x): int => (int) ($x['_number'] ?? 0), 'cell' => static fn (array $x): string => $x['_number'] !== null ? '#' . (int) $x['_number'] : '-'],
    ] + rivetSecDeptCol($clients) + [
        'state' => ['label' => 'State', 'sort' => 'state', 'cell' => static fn (array $x): string => rivetSecDepStatePill((string) $x['state']) . (($x['scheduled_at'] ?? '') !== '' && $x['state'] === 'scheduled' ? '<div class="small text-muted">' . rmmxWhen((string) $x['scheduled_at']) . '</div>' : '')],
        'created' => ['label' => 'Created', 'sort' => 'created_at', 'cell' => static fn (array $x): string => rmmxWhen($x['created_at'] ?? null)],
    ];
    $o .= rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $clientId], 'rows' => $rows, 'cols' => $cols, 'sort' => ['created', 'DESC'], 'per' => 15, 'search_hint' => 'Search profiles',
        'search' => static fn (array $x): string => rivetSecSearchText($x, $clients, ['_name', '_provider', 'id']),
        'filters' => ['state' => ['label' => 'State', 'get' => 'state', 'label_of' => static fn (string $v): string => ucfirst(str_replace('_', ' ', $v))], 'provider' => ['label' => 'Tool', 'get' => '_provider', 'label_of' => static fn (string $v): string => rivetSecProvLabel($v)]],
        'extra_chips' => rivetSecDeptChips($clients, $clientId),
        'detail' => static fn (array $x): string => rivetSecCfgDeploymentDetail($ctx, (int) $x['client_id'], (int) $x['id'], rivetSecCan($ctx, 'config.deploy', (int) $x['client_id']), $return),
        'open' => $only !== [],
        'empty' => ['rocket', 'No deployments yet', 'Create one below from an approved revision.'],
    ]) . rivetRmmAutoConfirmModal();
    // Create: approved revisions and the computers of one department.
    $targets = [];
    foreach (array_keys($clients) as $cid) {
        if (rivetSecCan($ctx, 'config.deploy', (int) $cid)) {
            $targets[(int) $cid] = $clients[$cid];
        }
    }
    if ($targets === []) {
        return $o;
    }
    $for = isset($_GET['for']) && is_string($_GET['for']) && ctype_digit($_GET['for']) ? (int) $_GET['for'] : 0;
    $pick = isset($targets[$for]) ? $for : ($clientId > 0 && isset($targets[$clientId]) ? $clientId : (int) array_key_first($targets));
    $revs = [];
    foreach ($revMap as $v) {
        if ((int) $v['client_id'] === $pick && in_array((string) ($v['approval']['status'] ?? ''), ['approved', 'not_required'], true)) {
            $revs[] = $v;
        }
    }
    $devs = [];
    $st = $ctx['mysqli']->prepare("SELECT device_id, hostname FROM endpoint_agent_devices WHERE client_id = ? AND link_state = 'linked' ORDER BY hostname LIMIT 300");
    if ($st) {
        $st->bind_param('i', $pick);
        $st->execute();
        $res = $st->get_result();
        while ($res && ($row = $res->fetch_assoc())) {
            $devs[(int) $row['device_id']] = (string) $row['hostname'];
        }
        $st->close();
    }
    $card = '<div class="card mt-3"><div class="card-header d-flex align-items-center flex-wrap" style="gap:.75rem"><h4 class="card-title mb-0 me-auto">New deployment</h4>';
    if (count($targets) > 1) {
        $card .= '<form method="get" action="' . $page . '" class="d-flex align-items-center" style="gap:.4rem"><label class="small text-muted mb-0" for="dp_for">For</label><select class="form-select form-select-sm w-auto" id="dp_for" name="for" data-sec-autosubmit>';
        foreach ($targets as $id => $name) {
            $card .= '<option value="' . $id . '"' . ($id === $pick ? ' selected' : '') . '>' . rmmH((string) $name) . '</option>';
        }
        $card .= '</select></form>';
    }
    $card .= '</div><div class="card-body">';
    if ($revs === [] || $devs === []) {
        return $o . $card . '<p class="text-muted mb-0">To deploy you need an approved revision (Revisions) and at least one enrolled computer of this department.</p></div></div>';
    }
    $card .= '<form method="post" action="/agent/post/config_mgmt.php" autocomplete="off">' . rivetRmmAutoHidden($ctx['csrf'], $return)
        . '<input type="hidden" name="action" value="config_deployment_create"><input type="hidden" name="client_id" value="' . $pick . '"><div class="mb-3"><label class="form-label" for="dp_rev">Revision</label><select class="form-select" id="dp_rev" name="revision_id">';
    foreach ($revs as $v) {
        $card .= '<option value="' . (int) $v['id'] . '">' . rmmH((string) ($v['profile_name'] ?? 'Profile removed')) . ' (' . rmmH((string) $v['provider']) . ') revision ' . (int) $v['number'] . '</option>';
    }
    $card .= '</select></div><fieldset class="mb-3"><legend class="form-label">Computers</legend><div class="form-text mb-1">Tick "Test first" to send to those computers first; the rest wait until you promote.</div>';
    foreach ($devs as $id => $h) {
        $card .= '<div class="d-flex align-items-center" style="gap:16px"><label class="form-check mb-1"><input class="form-check-input" type="checkbox" name="device_ids[]" value="' . $id . '"><span class="form-check-label">' . rmmH($h !== '' ? $h : 'Device ' . $id) . '</span></label>'
            . '<label class="form-check mb-1 text-muted small"><input class="form-check-input" type="checkbox" name="test_device_ids[]" value="' . $id . '"><span class="form-check-label">Test first</span></label></div>';
    }

    return $o . $card . '</fieldset><button class="btn btn-primary"><i class="fas fa-plus me-1" aria-hidden="true"></i>Create draft deployment</button><div class="form-text">Creating does not send anything. Start it from the row above.</div></form></div></div>';
}

/** One deployment, expanded in its row: counts, the actions, and each computer's result. */
function rivetSecCfgDeploymentDetail(array $ctx, int $clientId, int $depId, bool $deploy, string $return): string
{
    $r = rivetSecApi($ctx, 'GET', ['security_config', 'deployments', $depId], ['client_id' => (string) $clientId]);
    if (!$r['ok']) {
        return rivetSecAlert($r['error'] !== '' ? $r['error'] : 'That deployment was not found.');
    }
    $d = $r['data'];
    $state = (string) ($d['state'] ?? '');
    $devs = is_array($d['devices'] ?? null) ? $d['devices'] : [];
    $names = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $devs));
    $btn = static fn (string $act, string $label, string $cls, array $extra = [], string $confirm = ''): string => rivetRmmAutoActionForm('config_mgmt', $act, ['client_id' => $clientId, 'deployment_id' => $depId] + $extra, $ctx['csrf'], $return, $label, 'btn btn-sm ' . $cls, $confirm);
    $counts = [];
    foreach ((array) ($d['counts'] ?? []) as $k => $n) {
        $counts[] = rmmH(ucfirst(str_replace('_', ' ', (string) $k))) . ': <strong>' . (int) $n . '</strong>';
    }
    $acts = '';
    $can = rivetSecDeploymentActions($state, $devs);
    if ($deploy) {
        if (in_array('start', $can['deployment'], true)) {
            $acts .= $btn('config_deployment_start', 'Start', 'btn-primary', [], 'Start this deployment? Computers will be asked to apply the revision.' . ($state === 'awaiting_approval' ? ' It stays waiting until the revision is approved.' : '')) . ' ';
        }
        if (in_array('promote', $can['deployment'], true)) {
            $acts .= $btn('config_deployment_promote', 'Promote to the rest', 'btn-success', [], 'Promote? The remaining computers will be asked to apply the revision.') . ' ';
        }
        if (in_array('cancel', $can['deployment'], true)) {
            $acts .= $btn('config_deployment_cancel', 'Cancel', 'btn-outline-danger', [], 'Cancel this deployment? Computers that have not applied it yet will not.');
        }
    }
    $o = rivetSecDetailGrid(['State' => rivetSecDepStatePill($state), 'Computers' => $counts !== [] ? implode(' &middot; ', $counts) : 'No computers.', 'Promoted' => !empty($d['promoted_at']) ? rmmxWhen((string) $d['promoted_at']) : '', 'Actions' => $acts]);
    if ($devs === []) {
        return $o;
    }
    $o .= '<div class="table-responsive"><table class="table table-sm secx-table mb-0"><thead><tr><th>Computer</th><th>Wave</th><th>Result</th><th>Detail</th><th>Updated</th><th></th></tr></thead><tbody>';
    foreach ($devs as $x) {
        $did = (int) $x['device_id'];
        $o .= '<tr><td>' . rivetSecDeviceLink($names, $did) . '</td><td>' . rmmH(ucfirst((string) $x['wave'])) . '</td><td>' . rivetSecDepStatePill((string) $x['state']) . '</td><td class="small secx-wrap">' . rmmH((string) ($x['error'] ?? '')) . (!empty($x['verified_hash']) ? '<span class="font-monospace text-muted">verified ' . rmmH(substr((string) $x['verified_hash'], 0, 12)) . '</span>' : '') . '</td><td>' . rmmxWhen($x['updated_at'] ?? null) . '</td><td class="text-nowrap">';
        if ($deploy && in_array('retry', $can['devices'][$did] ?? [], true)) {
            $o .= $btn('config_deployment_retry', 'Retry', 'btn-outline-secondary', ['device_id' => $did]) . ' ';
        }
        if ($deploy && in_array('rollback', $can['devices'][$did] ?? [], true)) {
            $o .= $btn('config_deployment_rollback', 'Roll back', 'btn-outline-danger', ['device_id' => $did], 'Roll this computer back to its previous revision?');
        }
        $o .= '</td></tr>';
    }

    return $o . '</tbody></table></div>';
}

// ---------------------------------------------------------------- Configuration: drift

function rivetSecCfgDriftPage(array $ctx, array $clients, int $clientId, string $status): string
{
    $page = '/admin/config_drift.php';
    $o = rivetSecCfgHead($ctx, $clientId, 'exchange-alt', 'Drift', 'A computer drifts when the configuration it reports differs from the revision deployed to it. Accept the change to keep it, or ignore it; the next deployment puts the approved revision back.');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $f = rivetSecFanOut($ctx, $clientId, ['security_config', 'drift'], ['status' => 'all']);
    if ($f['error'] !== '') {
        return $o . rivetSecAlert($f['error']);
    }
    $names = rivetSecDevices($ctx['mysqli'], array_map(static fn (array $x): int => (int) $x['device_id'], $f['items']));
    $profiles = [];
    foreach (rivetSecCfgData($ctx, $clientId)['profiles'] as $p) {
        $profiles[(int) $p['id']] = (string) $p['name'];
    }
    $rows = array_map(static function (array $x) use ($names, $profiles): array {
        $x['_host'] = (string) ($names[(int) $x['device_id']]['hostname'] ?? '');
        $x['_profile'] = (string) ($profiles[(int) ($x['profile_id'] ?? 0)] ?? '');

        return $x;
    }, $f['items']);
    $return = (string) ($_SERVER['REQUEST_URI'] ?? $page);
    $cols = [
        'host' => ['label' => 'Computer', 'sort' => '_host', 'cell' => static fn (array $x): string => rivetSecDeviceLink($names, (int) $x['device_id'])],
        'profile' => ['label' => 'Profile', 'sort' => '_profile', 'cell' => static fn (array $x): string => rmmH($x['_profile'] !== '' ? $x['_profile'] : 'Profile ' . (int) ($x['profile_id'] ?? 0))],
    ] + rivetSecDeptCol($clients) + [
        'expected' => ['label' => 'Expected', 'cell' => static fn (array $x): string => '<span class="font-monospace small">' . rmmH(substr((string) $x['expected_hash'], 0, 12)) . '</span>'],
        'reported' => ['label' => 'Reported', 'cell' => static fn (array $x): string => '<span class="font-monospace small">' . rmmH(substr((string) $x['reported_hash'], 0, 12)) . '</span>'],
        'last' => ['label' => 'Last seen', 'sort' => 'last_seen', 'cell' => static fn (array $x): string => rmmxWhen($x['last_seen'] ?? null)],
        'status' => ['label' => 'State', 'sort' => static fn (array $x): int => ['open' => 0, 'accepted' => 1, 'ignored' => 2, 'resolved' => 3][(string) $x['status']] ?? 9, 'cell' => static fn (array $x): string => rivetSecCfgStatusPill((string) $x['status'])],
        'actions' => ['label' => '', 'class' => 'text-nowrap', 'cell' => static function (array $x) use ($ctx, $return): string {
            if (($x['status'] ?? '') !== 'open' || !rivetSecCan($ctx, 'config.deploy', (int) $x['client_id'])) {
                return '';
            }
            $f = ['client_id' => (int) $x['client_id'], 'drift_id' => (int) $x['id']];

            return rivetSecActionMenu([rivetRmmAutoActionForm('config_mgmt', 'config_drift_accept', $f, $ctx['csrf'], $return, 'Accept', 'btn btn-sm btn-outline-secondary'),
                rivetRmmAutoActionForm('config_mgmt', 'config_drift_ignore', $f, $ctx['csrf'], $return, 'Ignore', 'btn btn-sm btn-outline-secondary')]);
        }],
    ];

    return $o . rivetSecList([
        'base' => $page, 'keep' => ['client_id' => $clientId], 'rows' => $rows, 'cols' => $cols, 'sort' => ['status', 'ASC'], 'per' => 15, 'search_hint' => 'Search computers and profiles',
        'search' => static fn (array $x): string => rivetSecSearchText($x, $clients, ['_host', '_profile']),
        'filters' => [
            'status' => ['label' => 'State', 'options' => ['open' => 'Open', 'accepted' => 'Accepted', 'ignored' => 'Ignored', 'resolved' => 'Resolved'], 'get' => 'status'],
            'computer' => ['label' => 'Computer', 'get' => '_host', 'label_of' => static fn (string $v): string => $v],
            'profile' => ['label' => 'Profile', 'get' => '_profile', 'label_of' => static fn (string $v): string => $v],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $clientId),
        'detail' => static fn (array $x): string => rivetSecDetailGrid([
            'Computer' => rivetSecDeviceLink($names, (int) $x['device_id']),
            'Profile' => rmmH($x['_profile']),
            'State' => rivetSecCfgStatusPill((string) $x['status']),
            'Expected fingerprint' => '<span class="font-monospace small text-break">' . rmmH((string) $x['expected_hash']) . '</span>',
            'Reported fingerprint' => '<span class="font-monospace small text-break">' . rmmH((string) $x['reported_hash']) . '</span>',
            'First seen' => rmmxWhen($x['first_seen'] ?? null),
            'Last seen' => rmmxWhen($x['last_seen'] ?? null),
            'Resolved' => !empty($x['resolved_at']) ? rmmxWhen((string) $x['resolved_at']) : '',
            'Revision' => '<a href="/admin/config_revisions.php?client_id=' . (int) $x['client_id'] . '&profile_id=' . (int) ($x['profile_id'] ?? 0) . '">Revision history</a>',
        ]),
        'empty' => ['check-circle', 'No drift', 'Every computer matches what was deployed to it.'],
    ]);
}
