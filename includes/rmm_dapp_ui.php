<?php

/*
 * Device approvals (agent/rmm_device_approvals.php, handler agent/post/rmm_device_approvals.php): the enrolled devices that wait for an administrator to link them to an asset, create
 * an asset for them or reject them. The list is RivetCore's own (RmmReadModel::pendingApprovals, scoped to the user's departments, with the reason in words); every decision is
 * TechnicianActions::resolvePending() as the signed-in user, which checks rmm.device.manage for the device's department, writes the audit line and refuses a device that is
 * no longer waiting. The functions that decide take the resolver as a callable so a test can pass a fake.
 *
 * The count of waiting devices is not shown as a badge in the menu: it is not in the module's state file, and the menu is built on every page.
 */

require_once __DIR__ . '/rmm_grp_ui.php';

/** The most devices one "Approve selected" decides. */
const RIVET_RMM_DAPP_BULK_MAX = 100;

/**
 * @param array{uid:int,name:string,csrf:string,perm:array<string,bool>,mysqli:\mysqli} $ctx
 * @return array{perm:array<string,bool>,items:list<array<string,mixed>>,clients:array<int,string>,error:string}
 */
function rivetRmmDappView(array $ctx): array
{
    $vm = ['perm' => $ctx['perm'], 'items' => [], 'clients' => [], 'error' => ''];
    try {
        $rmm = rivetRmmModule($ctx['mysqli']);
        $vm['items'] = $rmm->readModel()->pendingApprovals($rmm->authorizer()->visibleClientIds($ctx['uid']), 200);
    } catch (\Throwable $e) {
        $vm['error'] = 'The waiting devices could not be read.';

        return $vm;
    }
    $vm['clients'] = rivetRmmGrpClientNames($ctx['mysqli'], array_column($vm['items'], 'client_id'));

    return $vm;
}

/** How "Approve selected" decides for one waiting device: link to its only candidate, create an asset when there is none, never guess between several. @return array{0:string,1:?int,2:string} action, asset id, skip reason */
function rivetRmmDappBulkChoice(array $pending): array
{
    $usable = [];
    foreach ((array) ($pending['candidates'] ?? []) as $c) {
        if (!empty($c['in_scope']) && empty($c['owned_by_device_id'])) {
            $usable[] = (int) $c['asset_id'];
        }
    }
    $all = count((array) ($pending['candidates'] ?? []));
    if ($all === 0) {
        return ['create_asset', null, ''];
    }
    if ($all === 1 && count($usable) === 1) {
        return ['link', $usable[0], ''];
    }

    return ['', null, $all === 1 ? 'Its one matching asset is in another department or already owned: decide it on its own row.' : 'Several assets match: choose one on its own row.'];
}

/**
 * Decide the selected waiting devices (the bulk "Approve selected"). Only a device that is in $pending (what the user may see and is still waiting) is touched.
 *
 * @param list<array<string,mixed>> $pending rivetRmmDappView()['items']
 * @param list<int> $deviceIds
 * @param callable(int,string,?int):array{ok:bool,message:string,mesh_note?:string} $resolve
 * @return list<array{device_id:int,hostname:string,status:string,message:string}>
 */
function rivetRmmDappApproveMany(array $pending, array $deviceIds, callable $resolve): array
{
    $by = [];
    foreach ($pending as $p) {
        $by[(int) $p['device_id']] = $p;
    }
    $out = [];
    foreach ($deviceIds as $id) {
        $p = $by[$id] ?? null;
        if ($p === null) {
            $out[] = ['device_id' => $id, 'hostname' => 'device ' . $id, 'status' => 'failed', 'message' => 'Not waiting for approval any more, or not one you can see.'];
            continue;
        }
        [$action, $asset, $why] = rivetRmmDappBulkChoice($p);
        if ($action === '') {
            $out[] = ['device_id' => $id, 'hostname' => (string) $p['hostname'], 'status' => 'skipped', 'message' => $why];
            continue;
        }
        $r = $resolve($id, $action, $asset);
        $out[] = ['device_id' => $id, 'hostname' => (string) $p['hostname'], 'status' => $r['ok'] ? 'done' : 'failed',
            'message' => ($r['ok'] ? ($action === 'link' ? 'Linked to its matching asset. ' : 'Approved with a new asset. ') : '') . $r['message'] . (!empty($r['mesh_note']) ? ' ' . $r['mesh_note'] : '')];
    }

    return $out;
}

/** @param array<string,mixed> $vm @param array{csrf:string,perm:array<string,bool>} $ctx */
function rivetRmmDappPage(array $vm, array $ctx): string
{
    $csrf = $ctx['csrf'];
    $manage = (bool) $ctx['perm']['manage'];
    $self = '/agent/rmm_device_approvals.php';
    $o = rivetRmmAutoHeader('Device approvals', 'user-clock', '', 'A newly enrolled computer that matches no asset, several assets, or only a hostname waits here. It is never linked or merged on its own.');
    if (!$manage) {
        $o .= '<div class="alert alert-info" role="note">Only an administrator can approve or reject devices. You can see what is waiting.</div>';
    }
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($vm['items'] === []) {
        return $o . rivetRmmUiCard('Waiting for approval', 'user-clock', rivetRmmUiEmpty('fas fa-check-circle', 'No device is waiting', 'New computers that need a decision appear here.'), '', '', true);
    }
    $rows = '';
    foreach ($vm['items'] as $d) {
        $id = (int) $d['device_id'];
        $cands = (array) ($d['candidates'] ?? []);
        $act = '<span class="text-muted small">Administrator only</span>';
        if ($manage) {
            $opts = '<option value="0">Choose an asset...</option>';
            foreach ($cands as $c) {
                $opts .= '<option value="' . (int) $c['asset_id'] . '">' . rmmH($c['asset_name'] ?? ('#' . (int) $c['asset_id'])) . ' (matched by ' . rmmH(implode('+', (array) ($c['matched_by'] ?? []))) . (empty($c['in_scope']) ? ', other department' : '') . (!empty($c['owned_by_device_id']) ? ', already owned' : '') . ')</option>';
            }
            $act = '<form method="post" action="/agent/post/rmm_device_approvals.php" class="d-flex flex-column gap-1" data-rmm-once="1">' . rivetRmmAutoHidden($csrf, $self) . '<input type="hidden" name="device_id" value="' . $id . '">'
                . '<label class="visually-hidden" for="dapp_a_' . $id . '">Asset to link ' . rmmH($d['hostname']) . ' to</label><select class="form-select form-select-sm select2" id="dapp_a_' . $id . '" name="asset_id">' . $opts . '</select>'
                . '<div class="d-flex flex-wrap gap-1"><button class="btn btn-sm btn-success" name="action" value="link">Link to asset</button>'
                . '<button class="btn btn-sm btn-outline-primary" name="action" value="create_asset">New asset</button>'
                . '<button class="btn btn-sm btn-outline-danger" name="action" value="reject" data-rmm-confirm="Reject ' . rmmH($d['hostname']) . ' and revoke its credential? It would have to enroll again.">Reject</button></div></form>';
        }
        $rows .= '<tr>' . ($manage ? '<td class="ps-3"><input class="form-check-input dapp-pick" type="checkbox" form="dapp-bulk" name="device_ids[]" value="' . $id . '" aria-label="Select ' . rmmH($d['hostname']) . '"></td>' : '')
            . '<td' . ($manage ? '' : ' class="ps-3"') . '><span class="fw-bold">' . rmmH($d['hostname']) . '</span><div class="small text-muted">' . rmmH(trim(($d['manufacturer'] ?? '') . ' ' . ($d['model'] ?? ''))) . ' ' . rmmH($d['os_version'] ?? '') . '</div></td>'
            . '<td>' . rmmH($vm['clients'][(int) $d['client_id']] ?? '-') . '</td><td class="small text-nowrap">' . rivetRmmUiTime((string) $d['first_seen_at']) . '</td>'
            . '<td class="small">' . rmmH($d['match_reason_text']) . (count($cands) > 0 ? '<div class="text-muted">' . count($cands) . ' possible asset' . (count($cands) === 1 ? '' : 's') . '</div>' : '') . '</td><td>' . $act . '</td></tr>';
    }
    $head = rivetRmmUiThead(array_merge($manage ? ['Pick'] : [], ['Device', 'Department', 'First seen', 'Why it waits', 'Decision']));
    $bulk = '';
    if ($manage) {
        $bulk = '<form method="post" action="/agent/post/rmm_device_approvals.php" id="dapp-bulk" class="d-flex flex-wrap align-items-center gap-2 p-3 border-bottom" data-rmm-once="1">' . rivetRmmAutoHidden($csrf, $self) . '<input type="hidden" name="action" value="approve_selected">'
            . '<div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="dapp-all"><label class="form-check-label" for="dapp-all">Select all</label></div>'
            . '<button class="btn btn-sm btn-success" type="submit"><i class="fas fa-check me-1" aria-hidden="true"></i>Approve selected</button>'
            . '<span class="small text-muted">A device with one matching asset is linked to it, one with none gets a new asset, one with several matches is left for you to choose. At most ' . RIVET_RMM_DAPP_BULK_MAX . ' at a time.</span></form>';
    }
    $table = $bulk . '<div class="table-responsive"><table class="table table-sm mb-0" id="rmm-device-approvals"><caption class="visually-hidden">Devices waiting for approval</caption>' . $head . '<tbody>' . $rows . '</tbody></table></div>';
    $js = $manage ? '<script nonce="' . rmmH($GLOBALS['csp_nonce'] ?? '') . '">(function(){var a=document.getElementById("dapp-all");if(a){a.addEventListener("change",function(){document.querySelectorAll(".dapp-pick").forEach(function(c){c.checked=a.checked;});});}})();</script>' : '';

    return $o . rivetRmmUiCard('Waiting for approval', 'user-clock', $table, '', '<span class="small text-muted">' . count($vm['items']) . ' waiting</span>', true) . rivetRmmAutoConfirmModal() . rivetRmmAutoScriptsOn() . $js;
}
