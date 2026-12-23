<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Security > Apps to update: approve or decline many system updates at once. Selecting happens on the list, a review screen says in plain words what will happen
 * (counted on the server, from the same rows Core changes), and agent/post/security_apps.php does it through Core's bulk patch route, so Core's permissions,
 * department scope and second-person rule apply to every item. Applications with known vulnerabilities have no tick box: Core has no route that updates them.
 */

require_once __DIR__ . '/security_apps.php';

const RIVET_SEC_APPS_BULK_MAX = 200;   // Core's limit of update ids in one call

/**
 * The update rows the person chose, taken from the rows the SERVER built for them: a posted id that is not among them is ignored. With `$all` every update row
 * that matches the search and filters, whatever the page.
 *
 * @param list<array<string,mixed>> $rows
 * @param list<string> $ids
 * @param array{q?:string,severity?:string,source?:string} $filter
 * @return list<array<string,mixed>>
 */
function rivetSecAppsChosen(array $rows, array $ids, bool $all, array $filter): array
{
    $q = trim((string) ($filter['q'] ?? ''));
    $severity = (string) ($filter['severity'] ?? '');
    $source = (string) ($filter['source'] ?? '');
    $want = array_flip($ids);

    return array_values(array_filter($rows, static function (array $x) use ($all, $want, $q, $severity, $source): bool {
        if ($x['source'] !== 'updates') {
            return false;
        }
        if (!$all) {
            return isset($want[$x['key']]);
        }

        return ($severity === '' || $x['_severity'] === $severity) && ($source === '' || $source === 'updates')
            && ($q === '' || mb_stripos($x['name'] . ' ' . $x['ref'] . ' ' . $x['_hosts'], $q) !== false);
    }));
}

/**
 * What approving (or declining) these updates reaches: the computers whose rows Core changes, and for an approval when each of them would install.
 *
 * @param list<string> $ids update ids
 * @param list<int>|null $clientIds the departments to act in; null = no department limit
 * @param list<int> $archived archived departments
 * @param callable(array<string,mixed>):array<string,mixed> $policy a computer's effective patch policy (install_enabled, window.mode, two_person)
 * @return array{computers:int,restart:int,window:int,next:int,no_policy:int,other_rmm:int,cannot:int,again:int,archived:int,two_person:bool}
 */
function rivetSecAppsPlan(\mysqli $mysqli, array $ids, ?array $clientIds, array $archived, bool $approve, bool $archivedLeftOut, callable $policy): array
{
    $out = ['computers' => 0, 'restart' => 0, 'window' => 0, 'next' => 0, 'no_policy' => 0, 'other_rmm' => 0, 'cannot' => 0, 'again' => 0, 'archived' => 0, 'two_person' => false];
    if ($ids === [] || $clientIds === []) {
        return $out;
    }
    $in = implode(',', array_map(static fn (string $v): string => "'" . mysqli_real_escape_string($mysqli, $v) . "'", $ids));
    $scope = $clientIds === null ? '' : ' AND p.client_id IN (' . implode(',', array_map('intval', $clientIds)) . ')';
    $states = $approve ? "'available','declined','failed'" : "'available','approved','failed'";   // the rows Core's decision changes
    $r = mysqli_query($mysqli, "SELECT d.*, p.status AS p_status, p.reboot_required AS p_reboot, s.capabilities_json FROM rmm_patch_available p
        JOIN endpoint_agent_devices d ON d.device_id = p.device_id LEFT JOIN rmm_device_state s ON s.device_id = p.device_id
        WHERE p.update_id IN ($in) AND p.status IN ($states)$scope AND d.revoked_at IS NULL AND d.retired_at IS NULL");
    $devices = [];
    while ($r && ($x = mysqli_fetch_assoc($r))) {
        $id = (int) $x['device_id'];
        $devices[$id] ??= ['row' => $x, 'restart' => false, 'again' => false];
        $devices[$id]['restart'] = $devices[$id]['restart'] || !empty($x['p_reboot']);
        $devices[$id]['again'] = $devices[$id]['again'] || $x['p_status'] !== 'available';
    }
    foreach ($devices as $d) {
        $dev = $d['row'];
        if (in_array((int) $dev['client_id'], $archived, true)) {
            ++$out['archived'];
            if ($archivedLeftOut) {
                continue;
            }
        }
        ++$out['computers'];
        $out['restart'] += $d['restart'] ? 1 : 0;
        $out['again'] += $d['again'] ? 1 : 0;
        $eff = $policy($dev);
        $out['two_person'] = $out['two_person'] || !empty($eff['two_person']);
        // why a computer does not install, first reason that applies
        if ((int) ($dev['device_automation_disabled'] ?? 0) === 1) {
            ++$out['other_rmm'];
        } elseif (empty($eff['install_enabled'])) {
            ++$out['no_policy'];
        } elseif (!str_contains((string) ($dev['capabilities_json'] ?? ''), '"patch:install"') || ($dev['link_state'] ?? '') !== 'linked') {
            ++$out['cannot'];
        } elseif (($eff['window']['mode'] ?? 'none') !== 'none') {
            ++$out['window'];
        } else {
            ++$out['next'];
        }
    }

    return $out;
}

/** "1 computer" / "3 computers". */
function rivetSecAppsN(int $n, string $one): string
{
    return $n . ' ' . $one . ($n === 1 ? '' : 's');
}

/**
 * The departments a bulk action reaches (null = every department, and computers without one). This is Core's scope, not the department picker's list: that list
 * leaves archived departments out, while a decision without a department still changes their rows.
 */
function rivetSecAppsScope(array $ctx, int $clientId): ?array
{
    return $clientId > 0 ? [$clientId] : rivetRmmModule($ctx['mysqli'])->authorizer()->visibleClientIds($ctx['uid']);
}

/** A posted department that is not one of the person's must stop the action: falling back to "all departments" would widen it. */
function rivetSecAppsBadDept(array $post, int $resolved): bool
{
    $asked = $post['client_id'] ?? '';

    return $asked !== '' && $asked !== '0' && (!is_string($asked) || $asked !== (string) $resolved);
}

/** @return array<string,int> rivetSecAppsPlan() with the installation's policies and archived departments */
function rivetSecAppsPlanFor(array $ctx, array $ids, ?array $scope, bool $approve): array
{
    $archived = [];
    $r = mysqli_query($ctx['mysqli'], 'SELECT client_id FROM clients WHERE client_archived_at IS NOT NULL');
    while ($r && ($x = mysqli_fetch_row($r))) {
        $archived[] = (int) $x[0];
    }
    // Core leaves archived departments out only when the app tells it which they are
    $leftOut = is_subclass_of(\ITFlow\Core\Adapter\Endpoint\EndpointTenancy::class, 'RivetCore\\Rmm\\Contracts\\RmmArchivedClientsInterface');
    $store = rivetRmmModule($ctx['mysqli'])->patchPolicies();

    return rivetSecAppsPlan($ctx['mysqli'], $ids, $scope, $archived, $approve, $leftOut, static fn (array $dev): array => $store->effectiveFor($dev)) + ['archived_left_out' => $leftOut];
}

/** The review screen: nothing has been changed yet. */
function rivetSecAppsReview(array $ctx, array $clients, int $clientId, bool $approve, array $chosen, string $return): string
{
    $o = rivetSecHead($ctx, $approve ? 'check-double' : 'ban', $approve ? 'Approve updates' : 'Decline updates', 'Nothing is changed until you confirm below.');
    $back = '<a class="btn btn-outline-secondary" href="' . rmmH($return) . '">Back to the list</a>';
    if ($chosen === []) {
        return $o . rivetSecAlert('No update was selected. Tick at least one system update.') . $back;
    }
    if (count($chosen) > RIVET_SEC_APPS_BULK_MAX) {
        return $o . rivetSecAlert('You selected ' . count($chosen) . ' updates. At most ' . RIVET_SEC_APPS_BULK_MAX . ' can be done at once: narrow the list with the filters and repeat.') . $back;
    }
    $ids = array_column($chosen, 'key');
    $p = rivetSecAppsPlanFor($ctx, $ids, rivetSecAppsScope($ctx, $clientId), $approve);
    $what = rivetSecAppsN(count($ids), 'update');
    $lines = [];
    if ($approve) {
        $when = array_filter([
            $p['window'] ? rivetSecAppsN($p['window'], 'computer') . ': in the next maintenance window of the patch policy' : '',
            $p['next'] ? rivetSecAppsN($p['next'], 'computer') . ': at the next patch run (the policy has no maintenance window)' : '',
        ]);
        $not = array_filter([
            $p['no_policy'] ? rivetSecAppsN($p['no_policy'], 'computer') . ': no patch policy installs updates there' : '',
            $p['other_rmm'] ? rivetSecAppsN($p['other_rmm'], 'computer') . ': managed by another management tool' : '',
            $p['cannot'] ? rivetSecAppsN($p['cannot'], 'computer') . ': the agent cannot install updates (or is not linked to an asset)' : '',
        ]);
        $lines['When they install'] = $when === [] ? 'None of these computers installs by itself.' : implode('<br>', array_map('rmmH', $when));
        if ($not !== []) {
            $lines['Approved, but will not install by itself'] = implode('<br>', array_map('rmmH', $not));
        }
        if ($p['restart']) {
            $lines['Restart needed'] = rmmH(rivetSecAppsN($p['restart'], 'computer') . '. Whether it restarts by itself follows the patch policy.');
        }
        if ($p['again']) {
            $lines['Declined or failed before'] = rmmH(rivetSecAppsN($p['again'], 'computer') . ': approved again');
        }
    }
    if ($p['archived']) {
        $lines['Archived departments'] = rmmH(rivetSecAppsN($p['archived'], 'computer') . (!empty($p['archived_left_out']) ? ': left out' : ': included'));
    }
    $dl = '';
    foreach ($lines as $k => $v) {
        $dl .= '<dt class="col-sm-4">' . rmmH($k) . '</dt><dd class="col-sm-8">' . $v . '</dd>';
    }
    $li = '';
    foreach ($chosen as $x) {
        $li .= '<li>' . rmmH($x['name']) . ' <span class="text-muted small">' . rmmH(rivetSecAppsN((int) $x['computers'], 'computer')) . '</span></li>';
    }
    $hidden = rivetRmmAutoHidden($ctx['csrf'], $return) . ($clientId > 0 ? '<input type="hidden" name="client_id" value="' . $clientId . '">' : '');
    foreach ($ids as $id) {
        $hidden .= '<input type="hidden" name="ids[]" value="' . rmmH($id) . '">';
    }
    $verb = $approve ? 'Approve' : 'Decline';

    return $o . '<div class="card"><div class="card-body">'
        . '<p class="secx-headline">' . rmmH($verb . ' ' . $what . ' on ' . rivetSecAppsN($p['computers'], 'computer') . '?') . '</p>'
        . '<p>' . rmmH($approve ? 'Approving does not install anything right now.' : 'Declined updates are not installed, and no rule approves them again. You can still approve them later.') . '</p>'
        . ($approve && $p['two_person'] ? '<div class="alert alert-warning py-2" role="status">A patch policy asks for a second person: nothing is approved until someone else confirms it under Patch approvals.</div>' : '')
        . '<dl class="row mb-2">' . $dl . '</dl><h3 class="h5">The ' . rmmH($what) . '</h3><ul class="mb-3">' . $li . '</ul>'
        . '<form method="post" action="/agent/post/security_apps.php" data-rmm-once="1" class="d-flex flex-wrap gap-2">' . $hidden
        . '<button type="submit" name="action" value="' . ($approve ? 'approve' : 'decline') . '" class="btn ' . ($approve ? 'btn-success' : 'btn-danger') . '">' . rmmH($verb . ' ' . $what) . '</button>' . $back . '</form></div></div>';
}

/**
 * The bar above the list. The tick boxes in the rows belong to its form (form="secapps-bulk"), so no form is nested; without script the buttons still work.
 *
 * @param array<string,string> $filter the search and filters now on the list
 */
function rivetSecAppsBar(array $ctx, int $clientId, int $matching, int $matchingComputers, array $filter): string
{
    $hidden = '<input type="hidden" name="csrf_token" value="' . rmmH($ctx['csrf']) . '">' . ($clientId > 0 ? '<input type="hidden" name="client_id" value="' . $clientId . '">' : '');
    foreach (['q', 'severity', 'source'] as $k) {
        $hidden .= '<input type="hidden" name="f_' . $k . '" value="' . rmmH((string) ($filter[$k] ?? '')) . '">';
    }
    $n = rmmH((string) ($GLOBALS['csp_nonce'] ?? ''));

    return '<form method="post" action="/agent/security_apps.php' . ($clientId > 0 ? '?client_id=' . $clientId : '') . '" id="secapps-bulk" class="card card-body py-2 mb-2 secx-bulk">' . $hidden
        . '<div class="d-flex flex-wrap align-items-center gap-3">'
        . '<label class="form-check mb-0"><input type="checkbox" class="form-check-input" id="secapps-page"><span class="form-check-label">Select this page</span></label>'
        . '<label class="form-check mb-0"><input type="checkbox" class="form-check-input" id="secapps-all" name="all" value="1" data-updates="' . $matching . '" data-computers="' . $matchingComputers . '"><span class="form-check-label">Select all ' . rmmH(rivetSecAppsN($matching, 'matching update')) . '</span></label>'
        . '<span class="small text-muted" id="secapps-count" role="status" aria-live="polite">Nothing selected</span>'
        . '<span class="ms-auto d-flex flex-wrap gap-2"><button class="btn btn-sm btn-success" name="review" value="approve" data-secapps-go><i class="fas fa-check me-1" aria-hidden="true"></i>Approve selected</button>'
        . '<button class="btn btn-sm btn-outline-danger" name="review" value="decline" data-secapps-go><i class="fas fa-ban me-1" aria-hidden="true"></i>Decline selected</button></span></div></form>'
        . '<script nonce="' . $n . '">document.addEventListener("DOMContentLoaded",function(){var f=document.getElementById("secapps-bulk");if(!f)return;var all=document.getElementById("secapps-all"),page=document.getElementById("secapps-page"),out=document.getElementById("secapps-count");'
        . 'var boxes=function(){return Array.prototype.slice.call(document.querySelectorAll("input[data-secapps]"));};'
        . 'var words=function(n,w){return n+" "+w+(n===1?"":"s");};'
        . 'var show=function(){var on=boxes().filter(function(b){return b.checked;}),set={},u=on.length,c;on.forEach(function(b){(b.getAttribute("data-secapps")||"").split(",").forEach(function(i){if(i)set[i]=1;});});c=Object.keys(set).length;'
        . 'if(all.checked){u=+all.getAttribute("data-updates");c=+all.getAttribute("data-computers");}out.textContent=u?words(u,"update")+" on "+words(c,"computer")+" selected":"Nothing selected";'
        . 'f.querySelectorAll("[data-secapps-go]").forEach(function(b){b.disabled=!u;});};'
        . 'document.addEventListener("change",function(e){if(e.target===page){boxes().forEach(function(b){b.checked=page.checked;});all.checked=false;}else if(e.target===all){boxes().forEach(function(b){b.checked=all.checked;});page.checked=all.checked;}else if(e.target.hasAttribute&&e.target.hasAttribute("data-secapps")){all.checked=false;page.checked=boxes().every(function(b){return b.checked;});}else{return;}show();});'
        . 'show();});</script>';
}
