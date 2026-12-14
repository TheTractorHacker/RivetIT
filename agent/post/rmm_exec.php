<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Form posts of the execution control page (RivetCore 1.0.0-rc.80): suspend, resume, save_policy.
 *
 * A direct endpoint like agent/post/rmm_automation_scr.php: the prologue checks POST, the CSRF token, the module and the `scripts` sub-switch; every action
 * then calls RivetCore's technician API as the signed-in user, which decides again (rmm.exec.suspend, rmm.admin, client scope, audit). A reason is required.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_exec_pages.php';

$ctx = rivetRmmAutoPostBegin($mysqli, 'scripts', (int) $session_user_id, (string) $session_name);
$api = static fn (string $method, array $seg, array $query = [], ?array $body = null): array => rivetRmmAutoApi($mysqli, $ctx['uid'], $ctx['name'], $method, $seg, $query, $body);
$ret = '/agent/rmm_exec_control.php';
$id = static fn (string $k): int => rivetRmmAutoInt($k) ?? 0;

switch (rivetRmmAutoStr('action', 40)) {
    case 'suspend':
        $reason = rivetRmmAutoStr('reason', 500);
        if ($reason === '') {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'A reason is required.'], '', $ret);
        }
        $sc = rivetRmmAutoReadScope('sus', RIVET_RMM_EXEC_SCOPES);
        $body = ['scope_type' => $sc['type'] === 'all' ? 'instance' : $sc['type'], 'reason' => $reason];
        if ($sc['type'] !== 'all') {
            $body['scope_id'] = $sc['id'];
        }
        if ($sc['type'] === 'site') {
            // a site is always asked for together with its department
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT location_client_id FROM locations WHERE location_id = ' . (int) $sc['id']));
            $body['client_id'] = (int) ($row['location_client_id'] ?? 0);
        }
        $r = $api('POST', ['suspensions'], [], $body);
        $n = (int) ($r['data']['cancelled_jobs'] ?? 0);
        rivetRmmAutoDone($r, 'Script execution suspended. ' . $n . ' queued script job' . ($n === 1 ? '' : 's') . ' cancelled.', $ret);

    case 'resume':
        $reason = rivetRmmAutoStr('reason', 500);
        if ($reason === '') {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'A reason is required.'], '', $ret);
        }
        $r = $api('POST', ['suspensions', $id('suspension_id'), 'resume'], [], ['reason' => $reason]);
        rivetRmmAutoDone($r, 'Script execution resumed.', $ret);

    case 'save_policy':
        $mode = static fn (string $k): string => in_array(rivetRmmAutoStr($k, 10), ['none', 'second', 'chain'], true) ? rivetRmmAutoStr($k, 10) : 'none';
        $body = ['client_id' => 0, 'restricted_approval' => $mode('restricted_approval'), 'current_user_approval' => $mode('current_user_approval'),
            'allow_admin_self_approval' => !empty($_POST['allow_admin_self_approval']), 'exec_approval_enforcement' => !empty($_POST['exec_approval_enforcement'])];
        $r = $api('PUT', ['exec_policy'], [], $body);
        rivetRmmAutoDone($r, 'Execution policy saved.', $ret);

    default:
        rivetRmmAutoDone(['ok' => false, 'status' => 400, 'error' => 'Unknown action.'], '', $ret);
}
