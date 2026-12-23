<?php

/*
 * Device groups (agent/rmm_groups.php, handler agent/post/rmm_groups.php) and the bulk actions of the RMM Assets page (handler agent/post/rmm_assets_bulk.php):
 * add to / remove from a group, assign a policy.
 *
 * Every read and write goes through RivetCore's technician API as the signed-in user (rivetRmmAutoApi): its abilities (creating, renaming, deleting and filling a
 * group needs rmm.device.manage, an administrator ability), client scoping and audit apply, and Core's own refusal text is what the person reads. The only thing
 * read straight from the database is which members were added by hand (rmm_group_devices), because the API does not say; a tag-based member cannot be removed
 * from a group, only by changing the tag. The functions that act on devices take the API as a callable so a test can pass a fake.
 *
 * View-model functions return arrays; renderers return strings (all dynamic text through rmmH()).
 */

require_once __DIR__ . '/rmm_automation.php';

/** The most devices one bulk request changes (Core's own bulk cap is 500; a person reviews a result list, so this is kept smaller). */
const RIVET_RMM_GRP_BULK_MAX = 200;

/**
 * Whole positive ids out of a posted list (anything else is dropped, repeats are removed).
 *
 * @param mixed $raw
 * @return list<int>
 */
function rivetRmmGrpIds($raw): array
{
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $v) {
        if (is_scalar($v) && preg_match('/^\d{1,10}$/', trim((string) $v)) === 1 && (int) trim((string) $v) > 0) {
            $out[(int) trim((string) $v)] = true;
        }
    }

    return array_keys($out);
}

/**
 * The endpoint devices behind a list of assets, limited to assets the user may see (their departments). An asset with no endpoint device (an asset only another
 * RMM integration knows) is reported, never guessed at.
 *
 * @param list<int> $assetIds
 * @return array{devices:list<array{asset_id:int,device_id:int,hostname:string}>,no_agent:list<array{asset_id:int,hostname:string}>,unknown:list<int>}
 */
function rivetRmmGrpAssetDevices(\mysqli $mysqli, array $assetIds, string $clientAccess, bool $isAdmin): array
{
    $out = ['devices' => [], 'no_agent' => [], 'unknown' => []];
    if ($assetIds === []) {
        return $out;
    }
    $in = implode(',', array_map('intval', $assetIds));
    $scope = ($clientAccess !== '' && !$isAdmin) ? ' AND (a.asset_client_id = 0 OR a.asset_client_id IN (' . preg_replace('/[^0-9,]/', '', $clientAccess) . '))' : '';
    $seen = [];
    $r = mysqli_query($mysqli, "SELECT a.asset_id, a.asset_name, d.device_id, d.hostname FROM assets a LEFT JOIN endpoint_agent_devices d ON d.asset_id = a.asset_id AND d.retired_at IS NULL AND d.revoked_at IS NULL
        WHERE a.asset_id IN ($in)$scope ORDER BY a.asset_id, d.device_id");
    while ($r && ($row = mysqli_fetch_assoc($r))) {
        $aid = (int) $row['asset_id'];
        if (isset($seen[$aid])) {
            continue;
        }
        $seen[$aid] = true;
        if ($row['device_id'] === null) {
            $out['no_agent'][] = ['asset_id' => $aid, 'hostname' => (string) $row['asset_name']];
        } else {
            $out['devices'][] = ['asset_id' => $aid, 'device_id' => (int) $row['device_id'], 'hostname' => (string) $row['hostname']];
        }
    }
    foreach ($assetIds as $id) {
        if (!isset($seen[$id])) {
            $out['unknown'][] = $id;   // missing, or outside the person's departments: never says which
        }
    }

    return $out;
}

/**
 * The group a bulk "add" targets: an existing one by id, or a name (an existing group of that name is reused, otherwise it is created through Core).
 *
 * @param callable(string,array,array,?array):array $api rivetRmmAutoApi() with the user bound
 * @return array{ok:bool,group_id:int,name:string,created:bool,error:string,status:int}
 */
function rivetRmmGrpResolveGroup(callable $api, int $groupId, string $newName): array
{
    $fail = static fn (string $e, int $st = 422): array => ['ok' => false, 'group_id' => 0, 'name' => '', 'created' => false, 'error' => $e, 'status' => $st];
    $list = $api('GET', ['groups'], [], null);
    if (!$list['ok']) {
        return $fail($list['error'] !== '' ? $list['error'] : 'The groups could not be read.', $list['status']);
    }
    $groups = (array) ($list['data']['data'] ?? []);
    if ($groupId > 0) {
        foreach ($groups as $g) {
            if ((int) $g['group_id'] === $groupId) {
                return ['ok' => true, 'group_id' => $groupId, 'name' => (string) $g['name'], 'created' => false, 'error' => '', 'status' => 200];
            }
        }

        return $fail('That group does not exist.', 404);
    }
    $n = trim((string) preg_replace('/\s+/u', ' ', $newName));
    if ($n === '') {
        return $fail('Choose a group or type a name for a new one.');
    }
    foreach ($groups as $g) {
        if (mb_strtolower((string) $g['name']) === mb_strtolower($n)) {
            return ['ok' => true, 'group_id' => (int) $g['group_id'], 'name' => (string) $g['name'], 'created' => false, 'error' => '', 'status' => 200];
        }
    }
    $c = $api('POST', ['groups'], [], ['name' => $n]);
    if (!$c['ok']) {
        return $fail($c['error'] !== '' ? $c['error'] : 'The group could not be created.', $c['status']);
    }

    return ['ok' => true, 'group_id' => (int) ($c['data']['group']['group_id'] ?? 0), 'name' => (string) ($c['data']['group']['name'] ?? $n), 'created' => true, 'error' => '', 'status' => 201];
}

/**
 * Apply one change to each device through Core, one call per device so one refusal does not undo the others and each device gets its own answer.
 *
 * @param callable(string,array,array,?array):array $api
 * @param 'group_add'|'group_remove'|'policy_assign' $op
 * @param array{group_id?:int,policy_id?:int} $params
 * @param list<array{asset_id?:int,device_id:int,hostname:string}> $devices
 * @return list<array{asset_id:int,device_id:int,hostname:string,status:string,message:string}> status is done | skipped | failed
 */
function rivetRmmGrpRunDevices(callable $api, string $op, array $params, array $devices): array
{
    $rows = [];
    $row = static fn (array $d, string $st, string $msg): array => ['asset_id' => (int) ($d['asset_id'] ?? 0), 'device_id' => (int) $d['device_id'], 'hostname' => (string) $d['hostname'], 'status' => $st, 'message' => $msg];
    $assigned = [];
    if ($op === 'policy_assign') {
        $p = $api('GET', ['policies', (int) ($params['policy_id'] ?? 0)], [], null);
        if (!$p['ok']) {
            $why = $p['error'] !== '' ? $p['error'] : 'The policy could not be read.';

            return array_map(static fn (array $d): array => $row($d, 'failed', $why), $devices);
        }
        foreach ((array) ($p['data']['assignments'] ?? []) as $a) {
            if (($a['scope_type'] ?? '') === 'device') {
                $assigned[(int) $a['scope_id']] = true;
            }
        }
    }
    foreach ($devices as $d) {
        $id = (int) $d['device_id'];
        if ($op === 'group_add') {
            $r = $api('POST', ['groups', (int) $params['group_id'], 'devices'], [], ['device_ids' => [$id]]);
            $rows[] = !$r['ok'] ? $row($d, 'failed', $r['error'] !== '' ? $r['error'] : 'Not added.')
                : ((int) ($r['data']['added'] ?? 0) === 0 ? $row($d, 'skipped', 'Already in the group.') : $row($d, 'done', 'Added.'));
        } elseif ($op === 'group_remove') {
            $r = $api('DELETE', ['groups', (int) $params['group_id'], 'devices', $id], [], null);
            $rows[] = $r['ok'] ? $row($d, 'done', 'Removed.')
                : ($r['status'] === 404 ? $row($d, 'skipped', 'Not a member added by hand (it joins through a tag, or is not in the group).') : $row($d, 'failed', $r['error'] !== '' ? $r['error'] : 'Not removed.'));
        } elseif ($op === 'policy_assign') {
            if (isset($assigned[$id])) {
                $rows[] = $row($d, 'skipped', 'The policy is already assigned to this device.');
                continue;
            }
            $r = $api('POST', ['policies', (int) $params['policy_id'], 'assignments'], [], ['scope_type' => 'device', 'scope_id' => $id, 'priority' => 100, 'enforce' => false]);
            $rows[] = $r['ok'] ? $row($d, 'done', 'Assigned.') : $row($d, 'failed', $r['error'] !== '' ? $r['error'] : 'Not assigned.');
            if ($r['ok']) {
                $assigned[$id] = true;
            }
        } else {
            $rows[] = $row($d, 'failed', 'Unknown action.');
        }
    }

    return $rows;
}

/**
 * @param list<array{status:string}> $rows
 * @return array{done:int,skipped:int,failed:int}
 */
function rivetRmmGrpCounts(array $rows): array
{
    $c = ['done' => 0, 'skipped' => 0, 'failed' => 0];
    foreach ($rows as $r) {
        $c[$r['status']] = ($c[$r['status']] ?? 0) + 1;
    }

    return $c;
}

// ------------------------------------------------------------------ the Device groups page

/** The members of a group that were added by hand (the ones that can be removed here). @return array<int,true> */
function rivetRmmGrpStaticMembers(\mysqli $mysqli, int $groupId): array
{
    $out = [];
    $stmt = mysqli_prepare($mysqli, 'SELECT device_id FROM rmm_group_devices WHERE group_id = ?');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $groupId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($res && ($r = mysqli_fetch_row($res))) {
            $out[(int) $r[0]] = true;
        }
        mysqli_stmt_close($stmt);
    }

    return $out;
}

/**
 * @param array{uid:int,name:string,csrf:string,perm:array<string,bool>,mysqli:\mysqli} $ctx
 * @param array<string,mixed> $get
 * @return array<string,mixed>
 */
function rivetRmmGrpView(array $ctx, array $get): array
{
    $api = static fn (string $m, array $s, array $q = [], ?array $b = null): array => rivetRmmAutoApi($ctx['mysqli'], $ctx['uid'], $ctx['name'], $m, $s, $q, $b);
    $vm = ['mode' => 'list', 'perm' => $ctx['perm'], 'error' => '', 'groups' => [], 'group' => null, 'members' => [], 'total' => 0, 'static' => [], 'page' => 1, 'q' => '', 'candidates' => [], 'clients' => []];
    $list = $api('GET', ['groups']);
    if (!$list['ok']) {
        $vm['error'] = $list['error'] !== '' ? $list['error'] : 'The groups could not be read.';

        return $vm;
    }
    $vm['groups'] = array_values((array) ($list['data']['data'] ?? []));
    $gid = isset($get['group_id']) && is_scalar($get['group_id']) ? (int) $get['group_id'] : 0;
    if ($gid <= 0) {
        return $vm;
    }
    $page = max(1, (int) ($get['page'] ?? 1));
    $r = $api('GET', ['groups', $gid], ['limit' => '50', 'offset' => (string) (($page - 1) * 50)]);
    if (!$r['ok']) {
        $vm['mode'] = 'missing';
        $vm['error'] = $r['status'] === 404 ? 'That group does not exist (or has been deleted).' : ($r['error'] !== '' ? $r['error'] : 'The group could not be read.');

        return $vm;
    }
    $vm['mode'] = 'detail';
    $vm['group'] = (array) ($r['data']['group'] ?? []);
    $vm['members'] = array_values((array) ($r['data']['devices'] ?? []));
    $vm['total'] = (int) ($r['data']['total'] ?? count($vm['members']));
    $vm['page'] = $page;
    $vm['static'] = rivetRmmGrpStaticMembers($ctx['mysqli'], $gid);
    $vm['q'] = mb_substr(trim((string) ($get['q'] ?? '')), 0, 100);
    $ids = array_column($vm['members'], 'client_id');
    $vm['clients'] = rivetRmmGrpClientNames($ctx['mysqli'], $ids);
    if ($ctx['perm']['manage'] && $vm['q'] !== '') {
        // Devices the user may see that match the search and are not yet in the group (the read model is the one the scope picker uses, scoped to the user's departments).
        $rmm = rivetRmmModule($ctx['mysqli']);
        $visible = $rmm->authorizer()->visibleClientIds($ctx['uid']);
        $found = $rmm->readModel()->listDevices(['q' => $vm['q']], $visible, 60, 0, false)['items'];
        $in = [];
        foreach ($found as $d) {
            $in[(int) $d['device_id']] = $d;
        }
        $member = [];
        $m = $api('GET', ['groups', $gid], ['limit' => '200']);
        foreach ((array) ($m['data']['devices'] ?? []) as $d) {
            $member[(int) $d['device_id']] = true;
        }
        $vm['candidates'] = array_values(array_filter($in, static fn (array $d): bool => !isset($member[(int) $d['device_id']]) && ($d['link_state'] ?? '') === 'linked'));
        $vm['clients'] += rivetRmmGrpClientNames($ctx['mysqli'], array_column($vm['candidates'], 'client_id'));
    }

    return $vm;
}

/** @param list<mixed> $ids @return array<int,string> */
function rivetRmmGrpClientNames(\mysqli $mysqli, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
    $out = [];
    if ($ids !== []) {
        $r = mysqli_query($mysqli, 'SELECT client_id, client_name FROM clients WHERE client_id IN (' . implode(',', $ids) . ')');
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            $out[(int) $row['client_id']] = (string) $row['client_name'];
        }
    }

    return $out;
}

/** The manage notice for a viewer who may not change groups. */
function rivetRmmGrpReadOnlyNote(array $perm): string
{
    return $perm['manage'] ? '' : '<div class="alert alert-info" role="note">Only an administrator can create, change or fill device groups. You can see the groups and their members.</div>';
}

/** @param array<string,mixed> $vm @param array{csrf:string,perm:array<string,bool>} $ctx */
function rivetRmmGrpPage(array $vm, array $ctx): string
{
    $csrf = $ctx['csrf'];
    $manage = (bool) $ctx['perm']['manage'];
    $o = '';
    if ($vm['mode'] === 'detail') {
        return rivetRmmGrpDetail($vm, $ctx);
    }
    $o .= rivetRmmAutoHeader('Device groups', 'layer-group', '', 'A group collects devices so a policy, a script run or a report can target them together. Add devices here or from the RMM Assets page.');
    $o .= rivetRmmGrpReadOnlyNote($ctx['perm']);
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($manage) {
        $o .= '<form method="post" action="/agent/post/rmm_groups.php" class="card card-dark mb-3" data-rmm-once="1"><div class="card-body">' . rivetRmmAutoHidden($csrf, '/agent/rmm_groups.php')
            . '<input type="hidden" name="action" value="create_group"><div class="row g-2 align-items-end"><div class="col-md-4"><label class="form-label" for="grp_name">New group name</label>'
            . '<input class="form-control" id="grp_name" name="name" maxlength="100" required placeholder="e.g. Front desk PCs"></div><div class="col-md-5"><label class="form-label" for="grp_desc">Description (optional)</label>'
            . '<input class="form-control" id="grp_desc" name="description" maxlength="200"></div><div class="col-md-3"><button class="btn btn-primary w-100" type="submit"><i class="fas fa-plus me-1" aria-hidden="true"></i>Create group</button></div></div></div></form>';
    }
    if ($vm['groups'] === []) {
        return $o . rivetRmmUiCard('Groups', 'layer-group', rivetRmmUiEmpty('fas fa-layer-group', 'No device groups yet', $manage ? 'Create one above, then add devices to it.' : 'An administrator can create groups.'), '', '', true);
    }
    $rows = '';
    foreach ($vm['groups'] as $g) {
        $id = (int) $g['group_id'];
        $tags = '';
        foreach ((array) ($g['tags'] ?? []) as $t) {
            $tags .= rivetRmmUiTagChip($t, false) . ' ';
        }
        $acts = '<a class="btn btn-sm btn-outline-primary" href="/agent/rmm_groups.php?group_id=' . $id . '"><i class="fas fa-' . ($manage ? 'edit' : 'eye') . ' me-1" aria-hidden="true"></i>' . ($manage ? 'Open' : 'View') . '</a>';
        if ($manage) {
            $acts .= ' ' . rivetRmmAutoActionForm('rmm_groups', 'delete_group', ['group_id' => $id], $csrf, '/agent/rmm_groups.php', '<i class="fas fa-trash" aria-hidden="true"></i><span class="visually-hidden">Delete ' . rmmH($g['name']) . '</span>',
                'btn btn-sm btn-outline-danger', 'Delete the group "' . $g['name'] . '"? The devices stay as they are; policies and scripts that point at the group lose that target.', 'Delete this group');
        }
        $rows .= '<tr><td class="ps-3"><a class="fw-bold" href="/agent/rmm_groups.php?group_id=' . $id . '">' . rmmH($g['name']) . '</a></td><td>' . rivetRmmUiOrNoData($g['description'] ?? '', '-') . '</td>'
            . '<td>' . (int) ($g['device_count'] ?? 0) . '</td><td>' . ($tags !== '' ? $tags : '<span class="text-muted">-</span>') . '</td><td class="text-nowrap">' . $acts . '</td></tr>';
    }
    $table = '<div class="table-responsive"><table class="table table-sm mb-0" id="rmm-groups-table"><caption class="visually-hidden">Device groups</caption>' . rivetRmmUiThead(['Group', 'Description', 'Devices', 'Follows tags', 'Actions']) . '<tbody>' . $rows . '</tbody></table></div>';

    return $o . rivetRmmUiCard('Groups', 'layer-group', $table, '', '<span class="small text-muted">' . count($vm['groups']) . ' in all</span>', true) . rivetRmmAutoConfirmModal() . rivetRmmAutoScriptsOn();
}

/** @param array<string,mixed> $vm @param array{csrf:string,perm:array<string,bool>} $ctx */
function rivetRmmGrpDetail(array $vm, array $ctx): string
{
    $csrf = $ctx['csrf'];
    $manage = (bool) $ctx['perm']['manage'];
    $g = $vm['group'];
    $gid = (int) $g['group_id'];
    $self = '/agent/rmm_groups.php?group_id=' . $gid;
    $o = rivetRmmAutoHeader((string) $g['name'], 'layer-group', '<a class="btn btn-outline-secondary btn-sm" href="/agent/rmm_groups.php"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>All groups</a>'
        . (!empty($ctx['perm']['admin']) && rivetRmmFeatureOn('scripts') ? ' <a class="btn btn-primary btn-sm" href="/agent/rmm_schedules.php?new=1&amp;group_id=' . $gid . '"><i class="fas fa-clock me-1" aria-hidden="true"></i>Schedule a script</a>' : ''),
        (string) ($g['description'] ?? '') !== '' ? (string) $g['description'] : 'Devices in this group.');
    $o .= rivetRmmGrpReadOnlyNote($ctx['perm']);
    if ($manage) {
        $o .= '<form method="post" action="/agent/post/rmm_groups.php" class="card card-dark mb-3" data-rmm-once="1"><div class="card-body">' . rivetRmmAutoHidden($csrf, $self)
            . '<input type="hidden" name="action" value="update_group"><input type="hidden" name="group_id" value="' . $gid . '"><div class="row g-2 align-items-end"><div class="col-md-4"><label class="form-label" for="grp_name">Name</label>'
            . '<input class="form-control" id="grp_name" name="name" maxlength="100" required value="' . rmmH($g['name']) . '"></div><div class="col-md-5"><label class="form-label" for="grp_desc">Description</label>'
            . '<input class="form-control" id="grp_desc" name="description" maxlength="200" value="' . rmmH($g['description'] ?? '') . '"></div><div class="col-md-3"><button class="btn btn-primary w-100" type="submit"><i class="fas fa-save me-1" aria-hidden="true"></i>Save</button></div></div></div></form>';
    }
    $tags = '';
    foreach ((array) ($g['tags'] ?? []) as $t) {
        $tags .= rivetRmmUiTagChip($t, false) . ' ';
    }
    if ($tags !== '') {
        $o .= '<p class="small text-muted mb-2">Also includes every device carrying: ' . $tags . '</p>';
    }
    // members
    $rows = '';
    foreach ($vm['members'] as $d) {
        $did = (int) $d['device_id'];
        $by = isset($vm['static'][$did]) ? 'Added by hand' : 'By tag';
        $rm = $manage && isset($vm['static'][$did])
            ? rivetRmmAutoActionForm('rmm_groups', 'remove_member', ['group_id' => $gid, 'device_id' => $did], $csrf, $self, '<i class="fas fa-times me-1" aria-hidden="true"></i>Remove', 'btn btn-sm btn-outline-danger',
                'Remove ' . $d['hostname'] . ' from this group?', 'Remove from the group') : '';
        $rows .= '<tr><td class="ps-3">' . rivetRmmUiDeviceLink($d) . '</td><td>' . rmmH($vm['clients'][(int) $d['client_id']] ?? '-') . '</td><td>' . rivetRmmUiStatusPill((string) $d['status']) . '</td><td>' . $by . '</td><td class="text-nowrap">' . $rm . '</td></tr>';
    }
    $pager = '';
    if ($vm['total'] > 50) {
        $pages = (int) ceil($vm['total'] / 50);
        $pager = '<div class="px-3 pb-3 d-flex gap-2 align-items-center"><span class="small text-muted">Page ' . $vm['page'] . ' of ' . $pages . '</span>'
            . ($vm['page'] > 1 ? '<a class="btn btn-sm btn-outline-secondary" href="' . $self . '&page=' . ($vm['page'] - 1) . '">Previous</a>' : '')
            . ($vm['page'] < $pages ? '<a class="btn btn-sm btn-outline-secondary" href="' . $self . '&page=' . ($vm['page'] + 1) . '">Next</a>' : '') . '</div>';
    }
    $body = $vm['members'] === [] ? rivetRmmUiEmpty('fas fa-desktop', 'No devices in this group', $manage ? 'Search below to add some.' : '')
        : '<div class="table-responsive"><table class="table table-sm mb-0" id="rmm-group-members"><caption class="visually-hidden">Members</caption>' . rivetRmmUiThead(['Device', 'Department', 'Status', 'Member', '']) . '<tbody>' . $rows . '</tbody></table></div>' . $pager;
    $o .= rivetRmmUiCard('Members', 'desktop', $body, '', '<span class="small text-muted">' . (int) $vm['total'] . ' device' . ($vm['total'] === 1 ? '' : 's') . '</span>', true);
    if ($manage) {
        $add = '<form method="get" action="/agent/rmm_groups.php" class="row g-2 align-items-end mb-3"><input type="hidden" name="group_id" value="' . $gid . '"><div class="col-sm-8 col-md-6"><label class="form-label" for="grp_q">Find devices by name or serial</label>'
            . '<input class="form-control" type="search" id="grp_q" name="q" maxlength="100" value="' . rmmH($vm['q']) . '"></div><div class="col-auto"><button class="btn btn-outline-primary" type="submit"><i class="fas fa-search me-1" aria-hidden="true"></i>Search</button></div></form>';
        if ($vm['q'] !== '') {
            if ($vm['candidates'] === []) {
                $add .= '<p class="text-muted mb-0">No device matches "' . rmmH($vm['q']) . '" that is not already in the group.</p>';
            } else {
                $add .= '<form method="post" action="/agent/post/rmm_groups.php" data-rmm-once="1">' . rivetRmmAutoHidden($csrf, $self) . '<input type="hidden" name="action" value="add_members"><input type="hidden" name="group_id" value="' . $gid . '">'
                    . '<div class="list-group mb-3" style="max-height:20rem;overflow:auto">';
                foreach ($vm['candidates'] as $d) {
                    $add .= '<label class="list-group-item d-flex align-items-center gap-2"><input class="form-check-input mt-0" type="checkbox" name="device_ids[]" value="' . (int) $d['device_id'] . '"><span class="me-auto">' . rmmH($d['hostname'])
                        . '<span class="small text-muted ms-2">' . rmmH($vm['clients'][(int) $d['client_id']] ?? '') . '</span></span>' . rivetRmmUiStatusPill((string) $d['status']) . '</label>';
                }
                $add .= '</div><button class="btn btn-primary" type="submit"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add selected (up to ' . RIVET_RMM_GRP_BULK_MAX . ')</button></form>';
            }
        } else {
            $add .= '<p class="text-muted small mb-0">You can also tick devices on the <a href="/agent/rmm_assets.php">RMM Assets</a> page and choose Add to group.</p>';
        }
        $o .= rivetRmmUiCard('Add devices', 'plus-circle', $add);
    }

    return $o . rivetRmmAutoConfirmModal() . rivetRmmAutoScriptsOn();
}
