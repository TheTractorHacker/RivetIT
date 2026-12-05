<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* Device groups, the RMM Assets bulk actions and Device approvals (scratch DB for the asset-to-device mapping; everything else uses a fake Core API).
 *   RIVETIT_TEST_DB_HOST=127.0.0.1 RIVETIT_TEST_DB_PORT=3399 RIVETIT_TEST_DB_NAME=grp_scratch RIVETIT_TEST_DB_USER=.. RIVETIT_TEST_DB_PASS=.. php tests/rmm_device_groups.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/rmm_dapp_ui.php';   // loads rmm_grp_ui.php, rmm_automation.php, rmm_ui_render.php
if (!function_exists('nullable_htmlentities')) { function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES, 'UTF-8'); } }

// ---- ids: only whole positive numbers, repeats removed
dsF_ok(rivetRmmGrpIds(['3', 4, '4', '-1', 'x', '1e3', '', null, [5], '0', ' 7 ']) === [3, 4, 7], 'rivetRmmGrpIds keeps whole positive ids once');
dsF_ok(rivetRmmGrpIds('nope') === [], 'a non-list posts no ids');

// ---- a fake Core: groups 1 "Alpha" (device 10 already a member), 2 "Tagged"; device 13 is refused by Core; policy 5 already on device 10
$calls = [];
$api = function (string $m, array $seg, array $q = [], ?array $b = null) use (&$calls): array {
    $calls[] = [$m, $seg, $b];
    $ok = static fn (array $d = [], int $st = 200): array => ['status' => $st, 'ok' => true, 'data' => $d, 'error' => '', 'code' => 'ok'];
    $no = static fn (int $st, string $e): array => ['status' => $st, 'ok' => false, 'data' => [], 'error' => $e, 'code' => 'x'];
    $key = $m . ' ' . implode('/', $seg);
    if ($key === 'GET groups') { return $ok(['data' => [['group_id' => 1, 'name' => 'Alpha', 'device_count' => 1], ['group_id' => 2, 'name' => 'Tagged', 'device_count' => 0]]]); }
    if ($key === 'POST groups') { return ($b['name'] ?? '') === 'dup' ? $no(422, 'A group with that name already exists.') : $ok(['group' => ['group_id' => 9, 'name' => $b['name']]], 201); }
    if ($m === 'POST' && ($seg[2] ?? '') === 'devices') { $d = $b['device_ids'][0]; return $d === 13 ? $no(404, 'Device not found.') : $ok(['added' => $d === 10 ? 0 : 1]); }
    if ($m === 'DELETE' && ($seg[2] ?? '') === 'devices') { $d = (int) $seg[3]; return $d === 10 ? $ok(['ok' => true]) : ($d === 13 ? $no(403, 'Administrator access is required.') : $no(404, 'That device is not a member added by hand.')); }
    if ($key === 'GET policies/5') { return $ok(['policy' => ['policy_id' => 5], 'assignments' => [['scope_type' => 'device', 'scope_id' => 10], ['scope_type' => 'client', 'scope_id' => 11]]]); }
    if ($key === 'GET policies/6') { return $no(404, 'Policy not found.'); }
    if ($m === 'POST' && ($seg[2] ?? '') === 'assignments') { return $b['scope_id'] === 13 ? $no(403, 'Administrator access is required.') : $ok(['assignment' => ['assignment_id' => 1]], 201); }
    return $no(404, 'no route ' . $key);
};
$devs = [['asset_id' => 1, 'device_id' => 10, 'hostname' => 'a'], ['asset_id' => 2, 'device_id' => 11, 'hostname' => 'b'], ['asset_id' => 3, 'device_id' => 13, 'hostname' => 'c']];
$st = static fn (array $rows): string => implode(',', array_column($rows, 'status'));

// ---- group resolution
$r = rivetRmmGrpResolveGroup($api, 1, '');
dsF_ok($r['ok'] && $r['name'] === 'Alpha' && !$r['created'], 'resolve: an existing group id');
dsF_ok(!rivetRmmGrpResolveGroup($api, 77, '')['ok'], 'resolve: a missing group id is refused');
$r = rivetRmmGrpResolveGroup($api, 0, '  alpha ');
dsF_ok($r['ok'] && $r['group_id'] === 1 && !$r['created'], 'resolve: a typed name matching an existing group (any case) reuses it');
$r = rivetRmmGrpResolveGroup($api, 0, 'Brand new');
dsF_ok($r['ok'] && $r['created'] && $r['group_id'] === 9, 'resolve: a new name creates the group through Core');
$r = rivetRmmGrpResolveGroup($api, 0, 'dup');
dsF_ok(!$r['ok'] && str_contains($r['error'], 'already exists'), 'resolve: Core\'s refusal text is passed on');
dsF_ok(!rivetRmmGrpResolveGroup($api, 0, '   ')['ok'], 'resolve: neither a group nor a name is refused');

// ---- per-device results (partial failure, already-members, tag-only members)
$res = rivetRmmGrpRunDevices($api, 'group_add', ['group_id' => 1], $devs);
dsF_ok($st($res) === 'skipped,done,failed' && $res[2]['message'] === 'Device not found.', 'group_add: already member skipped, new added, Core refusal shown per device');
dsF_ok(rivetRmmGrpCounts($res) === ['done' => 1, 'skipped' => 1, 'failed' => 1], 'group_add: counts');
$calls = [];
rivetRmmGrpRunDevices($api, 'group_add', ['group_id' => 1], $devs);
dsF_ok(count($calls) === 3 && $calls[0][2] === ['device_ids' => [10]], 'group_add: one Core call per device');
$res = rivetRmmGrpRunDevices($api, 'group_remove', ['group_id' => 1], $devs);
dsF_ok($st($res) === 'done,skipped,failed' && str_contains($res[1]['message'], 'tag'), 'group_remove: hand member removed, tag-only member explained, refusal shown');
$res = rivetRmmGrpRunDevices($api, 'policy_assign', ['policy_id' => 5], $devs);
dsF_ok($st($res) === 'skipped,done,failed' && str_contains($res[0]['message'], 'already assigned'), 'policy_assign: device already assigned is skipped; one assignment per device; Core refusal shown');
$calls = [];
rivetRmmGrpRunDevices($api, 'policy_assign', ['policy_id' => 5], $devs);
dsF_ok(in_array(['POST', ['policies', 5, 'assignments'], ['scope_type' => 'device', 'scope_id' => 11, 'priority' => 100, 'enforce' => false]], $calls, true), 'policy_assign: device-scope assignment body');
$res = rivetRmmGrpRunDevices($api, 'policy_assign', ['policy_id' => 6], $devs);
dsF_ok($st($res) === 'failed,failed,failed' && $res[0]['message'] === 'Policy not found.', 'policy_assign: an unreadable policy fails every device with Core\'s text');
dsF_ok($st(rivetRmmGrpRunDevices($api, 'wipe', [], $devs)) === 'failed,failed,failed', 'an unknown action does nothing');
$res = rivetRmmGrpRunDevices($api, 'policy_assign', ['policy_id' => 5], [['device_id' => 11, 'hostname' => 'dup'], ['device_id' => 11, 'hostname' => 'dup']]);
dsF_ok($st($res) === 'done,skipped', 'policy_assign: the same device twice in one request is assigned once');

// ---- asset -> device mapping and department scoping (scratch DB)
if (getenv('RIVETIT_TEST_DB_NAME')) {
    $db = dsF_db();
    $clean = static function () use ($db): void { $db->query('DELETE FROM assets WHERE asset_id BETWEEN 9001 AND 9004'); $db->query("DELETE FROM endpoint_agent_devices WHERE install_id LIKE 'tgrp-%'"); };
    $clean();
    foreach ([[9001, 'in-A', 1], [9002, 'in-B', 2], [9003, 'no-agent', 1], [9004, 'retired', 1]] as [$id, $n, $c]) { $db->query("INSERT INTO assets SET asset_id = $id, asset_name = '$n', asset_client_id = $c"); }
    $db->query("INSERT INTO endpoint_agent_devices SET install_id = 'tgrp-1', asset_id = 9001, client_id = 1, hostname = 'in-A-host'");
    $db->query("INSERT INTO endpoint_agent_devices SET install_id = 'tgrp-2', asset_id = 9002, client_id = 2, hostname = 'in-B-host'");
    $db->query("INSERT INTO endpoint_agent_devices SET install_id = 'tgrp-4', asset_id = 9004, client_id = 1, hostname = 'retired-host', retired_at = NOW()");
    $m = rivetRmmGrpAssetDevices($db, [9001, 9002, 9003, 9004, 99], '1', false);   // a technician limited to department 1
    dsF_ok(array_column($m['devices'], 'hostname') === ['in-A-host'], 'mapping: only the visible asset with an agent becomes a device');
    dsF_ok($m['unknown'] === [9002, 99], 'mapping: an asset in another department and a missing one are both "unknown" (never says which)');
    dsF_ok(array_column($m['no_agent'], 'asset_id') === [9003, 9004], 'mapping: an asset with no agent (or only a retired one) is reported as no-agent');
    $m = rivetRmmGrpAssetDevices($db, [9001, 9002], '1', true);
    dsF_ok(count($m['devices']) === 2, 'mapping: an administrator sees every department');
    dsF_ok(rivetRmmGrpAssetDevices($db, [], '1', false) === ['devices' => [], 'no_agent' => [], 'unknown' => []], 'mapping: nothing selected, nothing returned');
    $m = rivetRmmGrpAssetDevices($db, [9001, 9001], '', false);
    dsF_ok(count($m['devices']) === 1, 'mapping: a repeated asset id yields one device');
    $clean();
} else {
    echo "SKIP  mapping tests (no RIVETIT_TEST_DB_NAME)\n";
}

// ---- renderers: escaping and read-only
$evil = '<img src=x onerror=alert(1)>';
$vm = ['mode' => 'list', 'perm' => ['manage' => true], 'error' => '', 'groups' => [['group_id' => 1, 'name' => $evil, 'description' => $evil, 'device_count' => 2, 'tags' => [['tag_id' => 1, 'name' => $evil]]]], 'group' => null, 'members' => [], 'total' => 0, 'static' => [], 'page' => 1, 'q' => '', 'candidates' => [], 'clients' => []];
$h = rivetRmmGrpPage($vm, ['csrf' => 'TOK', 'perm' => ['manage' => true]]);
dsF_ok(!str_contains($h, $evil) && str_contains($h, '&lt;img') && str_contains($h, 'name="csrf_token" value="TOK"'), 'list: names, descriptions and tags are escaped; forms carry the CSRF token');
dsF_ok(str_contains($h, 'delete_group') && str_contains($h, 'data-rmm-confirm'), 'list: delete asks first');
$h = rivetRmmGrpPage($vm, ['csrf' => 'TOK', 'perm' => ['manage' => false]]);
dsF_ok(!str_contains($h, 'create_group') && !str_contains($h, 'delete_group') && str_contains($h, 'Only an administrator'), 'list: a viewer gets no create or delete forms and an explanation');
$vm['mode'] = 'detail';
$vm['group'] = ['group_id' => 1, 'name' => $evil, 'description' => $evil, 'tags' => []];
$vm['members'] = [['device_id' => 5, 'hostname' => $evil, 'client_id' => 1, 'status' => 'online', 'asset_id' => null, 'agent_version' => '1', 'last_checkin_at' => null], ['device_id' => 6, 'hostname' => 'tagged', 'client_id' => 1, 'status' => 'online', 'asset_id' => null, 'agent_version' => '1', 'last_checkin_at' => null]];
$vm['total'] = 2; $vm['static'] = [5 => true]; $vm['clients'] = [1 => $evil];
$h = rivetRmmGrpPage($vm, ['csrf' => 'TOK', 'perm' => ['manage' => true]]);
dsF_ok(!str_contains($h, $evil), 'detail: nothing unescaped');
dsF_ok(substr_count($h, 'remove_member') === 1, 'detail: only the member added by hand has a Remove button');
$h = rivetRmmGrpPage($vm, ['csrf' => 'TOK', 'perm' => ['manage' => false]]);
dsF_ok(!str_contains($h, 'remove_member') && !str_contains($h, 'add_members') && !str_contains($h, 'update_group'), 'detail: a viewer has no write forms');
$vm['error'] = 'Boom ' . $evil; $vm['mode'] = 'list';
dsF_ok(!str_contains(rivetRmmGrpPage($vm, ['csrf' => 'T', 'perm' => ['manage' => false]]), $evil), 'an error message is escaped');

// ---- device approvals
$pend = [
    ['device_id' => 1, 'hostname' => 'none', 'candidates' => []],
    ['device_id' => 2, 'hostname' => 'one', 'candidates' => [['asset_id' => 50, 'in_scope' => true, 'owned_by_device_id' => null]]],
    ['device_id' => 3, 'hostname' => 'two', 'candidates' => [['asset_id' => 51, 'in_scope' => true], ['asset_id' => 52, 'in_scope' => true]]],
    ['device_id' => 4, 'hostname' => 'owned', 'candidates' => [['asset_id' => 53, 'in_scope' => true, 'owned_by_device_id' => 9]]],
    ['device_id' => 5, 'hostname' => 'refused', 'candidates' => []],
];
$seen = [];
$resolve = function (int $id, string $action, ?int $asset) use (&$seen): array { $seen[] = [$id, $action, $asset]; return $id === 5 ? ['ok' => false, 'message' => 'Administrator access is required.'] : ['ok' => true, 'message' => 'Done.', 'mesh_note' => $id === 1 ? 'Its Mesh node was approved too.' : '']; };
$res = rivetRmmDappApproveMany($pend, [1, 2, 3, 4, 5, 99], $resolve);
dsF_ok($st($res) === 'done,done,skipped,skipped,failed,failed', 'approve many: none -> new asset, one -> link, several/owned left alone, Core refusal and unknown id reported');
dsF_ok($seen === [[1, 'create_asset', null], [2, 'link', 50], [5, 'create_asset', null]], 'approve many: Core is called only for the devices it may decide');
dsF_ok(str_contains($res[0]['message'], 'Mesh node was approved too') && !isset($res[5]['mesh_note']), 'approve many: Core\'s mesh_note is shown when returned');
dsF_ok(str_contains($res[5]['message'], 'Not waiting for approval'), 'approve many: a device not in the visible waiting list is refused');
$vm = ['perm' => ['manage' => true], 'items' => [['device_id' => 1, 'hostname' => $evil, 'client_id' => 1, 'manufacturer' => $evil, 'model' => '', 'os_version' => $evil, 'first_seen_at' => '2026-12-01T10:00:00Z', 'match_reason_text' => $evil, 'candidates' => [['asset_id' => 7, 'asset_name' => $evil, 'matched_by' => ['serial'], 'in_scope' => true]]]], 'clients' => [1 => $evil], 'error' => ''];
$h = rivetRmmDappPage($vm, ['csrf' => 'TOK', 'perm' => ['manage' => true]]);
dsF_ok(!str_contains($h, $evil) && str_contains($h, 'approve_selected') && str_contains($h, 'value="TOK"'), 'approvals page: escaped, has Approve selected and the CSRF token');
$h = rivetRmmDappPage($vm, ['csrf' => 'TOK', 'perm' => ['manage' => false]]);
dsF_ok(!str_contains($h, 'approve_selected') && !str_contains($h, 'value="reject"') && str_contains($h, 'Only an administrator'), 'approvals page: a viewer sees the list but no decision controls');
dsF_ok(str_contains(rivetRmmDappPage(['perm' => ['manage' => true], 'items' => [], 'clients' => [], 'error' => ''], ['csrf' => 't', 'perm' => ['manage' => true]]), 'No device is waiting'), 'approvals page: empty state');

// ---- sources: every handler checks CSRF and the module first, and nothing destructive is offered in bulk
foreach (['agent/post/rmm_groups.php', 'agent/post/rmm_device_approvals.php'] as $f) {
    $src = (string) file_get_contents($root . '/' . $f);
    dsF_ok(str_contains($src, "rivetRmmAutoPostBegin(\$mysqli, ''"), "$f: starts with the shared prologue (POST, CSRF, module)");
}
$src = (string) file_get_contents($root . '/agent/post/rmm_assets_bulk.php');
dsF_ok(str_contains($src, 'validateCSRFToken') && str_contains($src, 'RIVET_RMM_GRP_BULK_MAX') && !preg_match('/delete|revoke|retire|submitJob|run_script/i', substr($src, strpos($src, '$op = '))), 'bulk handler: CSRF, cap, no destructive action');
dsF_done();
