<?php
/*
 * Security > Apps to update: one list of what needs updating, from every source Rivet has. Today: missing operating system updates the agent reports (Core's `patches`
 * route) and software with known vulnerabilities (Core's `vulnerabilities` route). Core's Wazuh package list (`security_apps`) becomes a third source in
 * rivetSecAppsData(); the page reads only the rows built there. Both routes apply the switch, the ability and the user's departments.
 */

require_once __DIR__ . '/security_ui.php';
require_once __DIR__ . '/rmm_pat_ui.php';

const RIVET_SEC_APP_SOURCES = ['updates' => 'System update', 'vulns' => 'Known vulnerability'];
const RIVET_SEC_APP_SEVERITY = [4 => 'critical', 3 => 'high', 2 => 'medium', 1 => 'low', 0 => 'info'];

/**
 * @return array{items:list<array<string,mixed>>,notes:list<string>,errors:list<string>,capped:bool,sources:int} sources = how many are switched on
 */
function rivetSecAppsData(array $ctx, int $clientId): array
{
    $out = ['items' => [], 'notes' => [], 'errors' => [], 'capped' => false, 'sources' => 0];
    $client = $clientId > 0 ? ['client_id' => (string) $clientId] : [];

    if (!rivetRmmFeatureOn('patching', $ctx['mysqli'])) {
        $out['notes']['patch-management'] = 'System updates are not listed: patch management is switched off.';
    } else {
        ++$out['sources'];
        $r = rivetRmmPatApi($ctx, 'GET', ['patches'], ['status' => 'available', 'limit' => '500'] + $client);
        if (!$r['ok']) {
            $out['errors'][] = 'System updates could not be read. ' . (string) $r['error'];
        } else {
            $rows = (array) ($r['data']['items'] ?? []);
            $out['capped'] = (int) ($r['data']['total'] ?? 0) > count($rows);
            $severity = ['critical' => 4, 'important' => 3, 'moderate' => 2, 'low' => 1];
            foreach ($rows as $x) {
                $kind = (string) ($x['kind'] ?? '');
                $out['items'][] = ['source' => 'updates', 'key' => (string) $x['update_id'], 'name' => (string) $x['title'], 'ref' => (string) ($x['kb'] ?? ''),
                    'rank' => $severity[(string) ($x['severity'] ?? '')] ?? ($kind === 'critical' ? 4 : ($kind === 'security' ? 3 : 0)), 'exploited' => false,
                    'computers' => (int) $x['devices'], 'reboot' => !empty($x['reboot_required'])];
            }
        }
    }

    if (!rivetRmmFeatureOn('vulnerability_scan', $ctx['mysqli'])) {
        $out['notes']['vulnerability-scanning'] = 'Vulnerable applications are not listed: vulnerability scanning is switched off.';
    } else {
        require_once __DIR__ . '/rmm_vuln_admin.php';
        if (!rivetVulnHasWindowsList($ctx['mysqli'])) {
            $out['notes']['vulnerability-scanning'] = 'Windows applications are not checked for known problems: no Windows advisory list has been imported. Linux packages are checked.';
        }
        ++$out['sources'];
        $r = rivetRmmAutoApi($ctx['mysqli'], $ctx['uid'], $ctx['name'], 'GET', ['vulnerabilities'], ['limit' => '100'] + $client);
        if (!$r['ok']) {
            $out['errors'][] = 'Vulnerable applications could not be read. ' . (string) $r['error'];
        } else {
            foreach ((array) ($r['data']['top_software'] ?? []) as $x) {
                $out['items'][] = ['source' => 'vulns', 'key' => (string) $x['software_name'], 'name' => (string) $x['software_name'], 'ref' => '',
                    'rank' => (int) ($x['severity_rank'] ?? 0), 'exploited' => !empty($x['exploited']), 'computers' => (int) $x['devices'], 'reboot' => false];
            }
        }
    }
    // what a person should do first: exploited, then severity, then how many computers
    usort($out['items'], static fn (array $a, array $b): int => [$b['exploited'], $b['rank'], $b['computers'], $a['name']] <=> [$a['exploited'], $a['rank'], $a['computers'], $b['name']]);

    return $out;
}

/**
 * Names that differ only in case or outer spaces are one app. The database compares the columns directly (so an index can be used); its general_ci collation
 * already ignores case and trailing spaces, and a spelling with a leading space is its own row from Core, so it is asked for as it is.
 */
function rivetSecAppsKey(string $name): string
{
    return mb_strtolower(trim($name));
}

/**
 * The computers behind the rows Core returned: the one rule for both the number shown and the list behind it (live computers only).
 *
 * @param list<array<string,mixed>> $items
 * @param list<int>|null $clientIds the departments the user sees; null = no department limit (includes computers without a department)
 * @return array{by:array<string,array<int,array{device_id:int,client_id:int,hostname:string,asset_id:int,version:string}>>,cut:array<string,bool>} by: "source|name" => device id => computer
 */
function rivetSecAppsComputers(\mysqli $mysqli, array $items, ?array $clientIds, int $max = 20000): array
{
    $out = ['by' => [], 'cut' => []];
    if ($clientIds === []) {
        return $out;
    }
    $scope = $clientIds === null ? '' : ' AND d.client_id IN (' . implode(',', array_map('intval', $clientIds)) . ')';
    foreach (['updates' => ['rmm_patch_available', 'update_id', "p.status = 'available'", 'p.current_version'], 'vulns' => ['rmm_vuln_finding', 'software_name', "p.status = 'open'", 'p.installed_version']] as $source => [$table, $col, $where, $version]) {
        $keys = [];
        foreach ($items as $i) {
            if ($i['source'] === $source) {
                $keys[] = "'" . mysqli_real_escape_string($mysqli, $i['key']) . "'";
            }
        }
        if ($keys === []) {
            continue;
        }
        $r = mysqli_query($mysqli, "SELECT p.$col AS k, $version AS v, d.device_id, d.client_id, d.hostname, d.asset_id, d.last_checkin_at FROM $table p JOIN endpoint_agent_devices d ON d.device_id = p.device_id
            WHERE $where AND p.$col IN (" . implode(',', $keys) . ")$scope AND d.revoked_at IS NULL AND d.retired_at IS NULL ORDER BY d.hostname LIMIT " . ($max + 1));
        $n = 0;
        while ($r && ($x = mysqli_fetch_assoc($r))) {
            if (++$n > $max) {
                $out['cut'][$source] = true;
                break;
            }
            $out['by'][$source . '|' . rivetSecAppsKey((string) $x['k'])][(int) $x['device_id']] = ['device_id' => (int) $x['device_id'], 'client_id' => (int) $x['client_id'], 'hostname' => (string) $x['hostname'],
                'asset_id' => (int) $x['asset_id'], 'version' => (string) $x['v'], 'seen' => (string) $x['last_checkin_at']];
        }
    }

    return $out;
}

/**
 * Core's rows joined to their computers. Rows that name the same app are one row; the count is the listed computers, so the two never disagree. A row with no live
 * computer is dropped. When the computer list was cut off the count is a lower bound (`atleast`), and a row the cut left empty keeps Core's number.
 *
 * @param list<array<string,mixed>> $items
 * @param array{by:array<string,array<int,array<string,mixed>>>,cut:array<string,bool>} $computers
 * @return list<array<string,mixed>>
 */
function rivetSecAppsRows(array $items, array $computers): array
{
    $rows = [];
    foreach ($items as $i) {
        $k = $i['source'] . '|' . rivetSecAppsKey($i['key']);
        if (isset($rows[$k])) {
            $rows[$k]['rank'] = max($rows[$k]['rank'], $i['rank']);
            $rows[$k]['exploited'] = $rows[$k]['exploited'] || $i['exploited'];
            continue;
        }
        $cut = !empty($computers['cut'][$i['source']]);
        $list = $computers['by'][$k] ?? [];
        if ($list === [] && !$cut) {
            continue;
        }
        $i['name'] = trim($i['name']);
        $i['atleast'] = $cut && $list !== [];
        $i['computers'] = $list === [] ? (int) $i['computers'] : count($list);
        $i['_computers'] = $list;
        $rows[$k] = $i;
    }
    $rows = array_values($rows);
    usort($rows, static fn (array $a, array $b): int => [$b['exploited'], $b['rank'], $b['computers'], $a['name']] <=> [$a['exploited'], $a['rank'], $a['computers'], $b['name']]);

    return $rows;
}

/**
 * The rows of the list as this person sees them, with their computers. Core's department scope: null means no limit, which includes computers without a department.
 *
 * @param array<string,mixed>|null $data rivetSecAppsData() when it was already read
 * @return array{rows:list<array<string,mixed>>,all:array<int,array<string,mixed>>,computers:array<string,mixed>}
 */
function rivetSecAppsBuild(array $ctx, array $clients, int $clientId, ?array $data = null): array
{
    $data ??= rivetSecAppsData($ctx, $clientId);
    $visible = rivetRmmModule($ctx['mysqli'])->authorizer()->visibleClientIds($ctx['uid']);
    $computers = rivetSecAppsComputers($ctx['mysqli'], $data['items'], $clientId > 0 ? [$clientId] : ($visible === null ? null : array_keys($clients)));
    $all = [];
    $rows = [];
    foreach (rivetSecAppsRows($data['items'], $computers) as $i) {
        $i['_hosts'] = implode(' ', array_column($i['_computers'], 'hostname'));
        $i['_severity'] = RIVET_SEC_APP_SEVERITY[$i['rank']] ?? 'info';
        $all += $i['_computers'];
        $rows[] = $i;
    }

    return ['rows' => $rows, 'all' => $all, 'computers' => $computers];
}

function rivetSecAppsPage(array $ctx, array $clients, int $clientId): string
{
    $page = '/agent/security_apps.php';
    $o = rivetSecHead($ctx, 'arrow-circle-up', 'Apps to update', 'What needs updating on your computers: missing system updates the agent reports, and applications with known vulnerabilities. Installing follows your patch policy and its maintenance window.',
        rivetRmmFeatureOn('patching', $ctx['mysqli']) ? '<a class="btn btn-sm btn-outline-secondary" href="/agent/rmm_patch_updates.php"><i class="fas fa-check-double me-1" aria-hidden="true"></i>Approve updates</a>' : '');
    if ($clients === []) {
        return $o . rivetSecEmpty('building', 'No department to show', 'You do not have access to any department.');
    }
    $data = rivetSecAppsData($ctx, $clientId);
    if ($data['sources'] === 0) {   // nothing feeds the list: say what to switch on, never an empty table that reads as "all up to date"
        $admin = !empty($GLOBALS['session_is_admin']);

        return $o . rivetSecEmpty('arrow-circle-up', 'Nothing can be listed yet', 'Switch on patch management to list missing system updates, or vulnerability scanning to list applications with known problems.' . ($admin ? '' : ' An administrator can do that.'),
            $admin ? '<a class="btn btn-primary" href="/admin/settings_endpoint_agent.php">Endpoint agent settings</a>' : '');
    }
    foreach ($data['errors'] as $e) {
        $o .= rivetSecAlert($e);
    }
    foreach ($data['notes'] as $anchor => $n) {
        $o .= '<div class="alert alert-info py-2" role="status">' . rmmH($n) . (!empty($GLOBALS['session_is_admin']) ? ' <a href="/admin/settings_endpoint_agent.php#' . rmmH($anchor) . '">Endpoint agent settings</a>' : '') . '</div>';
    }
    ['rows' => $rows, 'all' => $all, 'computers' => $computers] = rivetSecAppsBuild($ctx, $clients, $clientId, $data);
    $atleast = $computers['cut'] !== [] ? 'at least ' : '';
    if ($rows !== []) {
        $crit = count(array_filter($rows, static fn (array $x): bool => $x['rank'] === 4));
        $o .= '<p class="secx-headline">' . count($rows) . (count($rows) === 1 ? ' item needs' : ' items need') . ' updating on ' . $atleast . count($all) . (count($all) === 1 ? ' computer' : ' computers')
            . ($crit > 0 ? ', <span class="text-danger">' . $crit . ' critical</span>' : '') . '.</p>';
    }
    // Approve on the row, for people who may: the same post as Patch approvals, for the departments this page shows
    $approve = null;
    if (in_array('updates', array_column($rows, 'source'), true) && rivetRmmPatPerm($ctx['mysqli'], $ctx['uid'])['manage']) {
        $GLOBALS['rmm_auto_scripts'] = true;   // the confirm dialog
        $return = $page . ($clientId > 0 ? '?client_id=' . $clientId : '');
        $scopeWord = $clientId > 0 ? 'in ' . ($clients[$clientId] ?? 'this department') : 'in every department you can see';
        $approve = static function (array $x) use ($ctx, $return, $scopeWord, $clientId): string {
            if ($x['source'] !== 'updates') {
                return '';
            }

            return '<form method="post" action="/agent/post/' . RIVET_RMM_PAT_HANDLER . '.php" class="d-inline" data-rmm-once="1">' . rivetRmmAutoHidden($ctx['csrf'], $return)
                . '<input type="hidden" name="update_ids[]" value="' . rmmH($x['key']) . '">' . ($clientId > 0 ? '<input type="hidden" name="client_id" value="' . $clientId . '">' : '')
                . '<button type="submit" name="action" value="approve" class="btn btn-sm btn-outline-success" data-rmm-confirm="' . rmmH('Approve "' . $x['name'] . '" on every device ' . $scopeWord . ' that lists it? Nothing is installed by approving; installation follows each device\'s patch policy.') . '" data-rmm-confirm-label="Approve">Approve</button></form>';
        };
    }
    $manage = in_array('updates', array_column($rows, 'source'), true) && rivetRmmPatPerm($ctx['mysqli'], $ctx['uid'])['manage'];
    $list = [
        'base' => $page, 'keep' => ['client_id' => $clientId], 'rows' => $rows, 'sort' => ['severity', 'DESC'], 'per' => 25, 'search_hint' => 'Search apps, updates, computers',
        'cols' => ($manage ? ['pick' => ['label' => 'Select', 'class' => 'secx-pick', 'cell' => static fn (array $x): string => $x['source'] === 'updates'
            ? '<input type="checkbox" class="form-check-input" form="secapps-bulk" name="ids[]" value="' . rmmH($x['key']) . '" data-secapps="' . rmmH(implode(',', array_keys($x['_computers']))) . '" aria-label="' . rmmH('Select ' . $x['name']) . '">'
            : '<span class="text-muted" title="Rivet cannot update this app itself yet"><i class="fas fa-minus" aria-hidden="true"></i><span class="visually-hidden">' . rmmH($x['name'] . ' cannot be selected: Rivet cannot update this app itself yet') . '</span></span>']] : []) + [
            'severity' => ['label' => 'Severity', 'sort' => static fn (array $x): int => ($x['exploited'] ? 10 : 0) + $x['rank'], 'cell' => static fn (array $x): string => $x['rank'] > 0 ? rivetSecSevPill($x['_severity']) : '<span class="text-muted">-</span>'],
            'name' => ['label' => 'App or update', 'sort' => 'name', 'class' => 'secx-wrap', 'cell' => static fn (array $x): string => rmmH($x['name'])
                . ($x['exploited'] ? ' <span class="badge text-bg-danger">Exploited now</span>' : '')
                . '<div class="small text-muted">' . rmmH(implode(' · ', array_filter([$x['ref'], $x['reboot'] ? 'Needs a restart' : '', $manage && $x['source'] !== 'updates' ? 'Cannot be updated from here yet' : '']))) . '</div>'],
            'computers' => ['label' => 'Computers', 'sort' => 'computers', 'cell' => static fn (array $x): string => ($x['atleast'] ? '<span class="small text-muted">at least</span> ' : '') . '<strong>' . (int) $x['computers'] . '</strong>'],
            'source' => ['label' => 'Source', 'sort' => 'source', 'cell' => static fn (array $x): string => rmmH(RIVET_SEC_APP_SOURCES[$x['source']])],
        ] + ($approve === null ? [] : ['actions' => ['label' => '', 'class' => 'text-end', 'cell' => $approve]]),
        'search' => static fn (array $x): string => $x['name'] . ' ' . $x['ref'] . ' ' . $x['_hosts'],
        'filters' => [
            'severity' => ['label' => 'Severity', 'options' => array_combine(RIVET_SEC_SEVERITIES, array_map('ucfirst', RIVET_SEC_SEVERITIES)), 'get' => '_severity'],
            'source' => ['label' => 'Source', 'options' => RIVET_SEC_APP_SOURCES, 'get' => 'source'],
        ],
        'extra_chips' => rivetSecDeptChips($clients, $clientId),
        'detail' => static function (array $x) use ($clients): string {
            $dept = static fn (int $c): string => $c === 0 ? 'No department' : (string) ($clients[$c] ?? 'Archived department');
            $list = $x['_computers'];
            uasort($list, static fn (array $a, array $b): int => strnatcasecmp($dept($a['client_id']), $dept($b['client_id'])) ?: strnatcasecmp($a['hostname'], $b['hostname']));
            $li = '';
            foreach (array_slice($list, 0, 100, true) as $d) {
                $url = $d['asset_id'] > 0 ? '/agent/asset_details.php?asset_id=' . $d['asset_id'] : '/agent/rmm_agent_device.php?device_id=' . $d['device_id'];
                $seen = $d['seen'] !== '' ? rmmxWhen(str_replace(' ', 'T', substr($d['seen'], 0, 19)) . 'Z') : 'never';
                $li .= '<li><a href="' . rmmH($url) . '">' . rmmH($d['hostname'] !== '' ? $d['hostname'] : 'Device ' . $d['device_id']) . '</a><span class="small text-muted">'
                    . rmmH(implode(' · ', array_filter([$dept($d['client_id']), $d['version'] !== '' ? 'has ' . $d['version'] : '']))) . '</span><span class="small text-muted">Last seen ' . $seen . '</span></li>';
            }
            $more = count($x['_computers']) - 100;

            return $li === '' ? '<p class="text-muted mb-0">The computer list was cut off before this row.</p>' : '<ul class="secx-hosts">' . $li . '</ul>' . ($more > 0 ? '<p class="small text-muted mb-0">And ' . $more . ' more.</p>' : '');
        },
        'empty' => ['check-circle', 'Nothing reported', 'No computer has reported a missing update or a vulnerable application. A computer that has not been scanned yet is not counted, so this does not mean every computer is up to date.'],
    ];
    if ($manage) {
        require_once __DIR__ . '/security_apps_bulk.php';
        $run = rivetSecListRun($list);
        $filter = ['q' => $run['q'], 'severity' => (string) ($run['active']['severity'] ?? ''), 'source' => (string) ($run['active']['source'] ?? '')];
        $matching = rivetSecAppsChosen($rows, [], true, $filter);
        if ($matching !== []) {
            $reach = [];
            foreach ($matching as $x) {
                $reach += $x['_computers'];
            }
            $o .= rivetSecAppsBar($ctx, $clientId, count($matching), count($reach), $filter);
        }
    }
    $o .= rivetSecList($list);
    if ($manage && in_array('vulns', array_column($rows, 'source'), true)) {
        $o .= '<p class="small text-muted mt-2">Known-vulnerability rows cannot be selected: Rivet cannot update those applications itself yet. Update them on the computer or with a software deployment.</p>';
    }

    $vulnCut = count(array_filter($data['items'], static fn (array $x): bool => $x['source'] === 'vulns')) >= 100;

    return $o . ($approve !== null ? rivetRmmAutoConfirmModal() : '') . ($data['capped'] ? '<p class="small text-muted">Only the first 500 system updates are shown.</p>' : '')
        . ($vulnCut ? '<p class="small text-muted">Only the 100 vulnerable applications on the most computers are listed.</p>' : '');
}
