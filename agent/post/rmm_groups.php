<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Form posts of the Device groups page: create_group, update_group, delete_group, add_members, remove_member.
 *
 * A direct endpoint like agent/post/rmm_automation_scr.php. The prologue checks POST, the CSRF token and the module; each action then calls RivetCore's technician API as the signed-in user,
 * which decides again (administrator ability, client scope, audit) and whose refusal text is shown as it is.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_grp_ui.php';

$ctx = rivetRmmAutoPostBegin($mysqli, '', (int) $session_user_id, (string) $session_name);
$api = static fn (string $method, array $seg, array $query = [], ?array $body = null): array => rivetRmmAutoApi($mysqli, $ctx['uid'], $ctx['name'], $method, $seg, $query, $body);
$ret = $ctx['return'];
$gid = (int) (rivetRmmAutoInt('group_id') ?? 0);
$groupUrl = static fn (int $id): string => '/agent/rmm_groups.php?group_id=' . $id;

switch (rivetRmmAutoStr('action', 40)) {
    case 'create_group':
        $r = $api('POST', ['groups'], [], ['name' => rivetRmmAutoStr('name', 200), 'description' => rivetRmmAutoStr('description', 400)]);
        $new = (int) ($r['data']['group']['group_id'] ?? 0);
        rivetRmmAutoDone($r, 'Group created.', $r['ok'] && $new > 0 ? $groupUrl($new) : '/agent/rmm_groups.php');

    case 'update_group':
        $r = $api('PATCH', ['groups', $gid], [], ['name' => rivetRmmAutoStr('name', 200), 'description' => rivetRmmAutoStr('description', 400)]);
        rivetRmmAutoDone($r, 'Group saved.', $groupUrl($gid));

    case 'delete_group':
        $r = $api('DELETE', ['groups', $gid]);
        rivetRmmAutoDone($r, 'Group deleted.', '/agent/rmm_groups.php');

    case 'add_members':
        $ids = rivetRmmGrpIds($_POST['device_ids'] ?? []);
        if ($ids === []) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Tick at least one device.'], '', $groupUrl($gid));
        }
        if (count($ids) > RIVET_RMM_GRP_BULK_MAX) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Add at most ' . RIVET_RMM_GRP_BULK_MAX . ' devices at a time (you ticked ' . count($ids) . ').'], '', $groupUrl($gid));
        }
        $devs = array_map(static fn (int $i): array => ['device_id' => $i, 'hostname' => 'device #' . $i], $ids);
        $res = rivetRmmGrpRunDevices($api, 'group_add', ['group_id' => $gid], $devs);
        $c = rivetRmmGrpCounts($res);
        $bad = array_values(array_filter($res, static fn (array $x): bool => $x['status'] === 'failed'));
        $msg = $c['done'] . ' added' . ($c['skipped'] ? ', ' . $c['skipped'] . ' already in the group' : '') . ($c['failed'] ? ', ' . $c['failed'] . ' not added (' . $bad[0]['message'] . ')' : '') . '.';
        rivetRmmAutoDone(['ok' => $c['failed'] === 0, 'status' => 422, 'error' => $msg], $msg, $groupUrl($gid));

    case 'remove_member':
        $r = $api('DELETE', ['groups', $gid, 'devices', (int) (rivetRmmAutoInt('device_id') ?? 0)]);
        rivetRmmAutoDone($r, 'Device removed from the group.', $groupUrl($gid));
}
rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Unknown action.'], '', $ret);
