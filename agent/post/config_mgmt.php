<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Form posts of the Configuration management pages (RivetCore rc.86): config_profile_create, config_profile_save, config_profile_validate, config_profile_publish, config_profile_delete,
 * config_revision_approve, config_revision_reject, config_deployment_create/start/promote/cancel/retry/rollback, config_drift_accept/ignore.
 *
 * Like agent/post/security.php: CSRF, the module and the `config_management` switch are checked here; every action then calls RivetCore's technician API as the signed-in user,
 * which decides again (config.edit / config.approve, the client scope, the approval rule: an author never approves their own revision, a technician's change needs a super admin or manager).
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_ui.php';

$ctx = rivetRmmAutoPostBegin($mysqli, 'config_management', (int) $session_user_id, (string) $session_name);
$ctx['mysqli'] = $mysqli;
$ret = $ctx['return'];
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_roles_guard.php';
if (!rivetSecConfigAllowed($mysqli, (int) $session_user_id)) {
    rivetRmmAutoDone(['ok' => false, 'status' => 403, 'error' => 'Configuration management is for administrators and managers (Administration > Configuration).'], '', $ret);
}
$action = rivetRmmAutoStr('action', 40);
$client = rivetRmmAutoInt('client_id') ?? 0;
$pid = rivetRmmAutoInt('profile_id') ?? 0;
$rid = rivetRmmAutoInt('revision_id') ?? 0;
$bodyText = static function (): string {
    $b = $_POST['body'] ?? '';

    return is_string($b) ? mb_substr(str_replace("\r\n", "\n", $b), 0, 1048576) : '';
};
$base = ['security_config'];
if ($client < 1) {
    rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a department first.'], '', $ret);
}
$q = ['client_id' => (string) $client];
$editor = '/admin/config_editor.php?client_id=' . $client . '&profile_id=' . $pid;

switch ($action) {
    case 'config_profile_create':
        $name = rivetRmmAutoStr('name', 120);
        $provider = rivetRmmAutoStr('provider', 20);
        if ($name === '' || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $provider) !== 1) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Give the profile a name and choose a tool.'], '', $ret);
        }
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['profiles']), [], ['client_id' => $client, 'provider' => $provider, 'name' => $name, 'format' => 'json', 'layer' => 'client', 'layer_ref' => '', 'body' => $bodyText()]);
        if (!$r['ok'] && !empty($r['data']['problems']) && is_array($r['data']['problems'])) {
            $r['error'] = 'The settings are not valid: ' . implode(' ', array_map('strval', array_slice($r['data']['problems'], 0, 5)));
        }
        rivetRmmAutoDone($r, 'Draft created. Validate it, then publish a revision.', $r['ok'] ? '/admin/config_editor.php?client_id=' . $client . '&profile_id=' . (int) ($r['data']['id'] ?? 0) : $ret);

    case 'config_profile_save':
        $r = rivetSecApi($ctx, 'PUT', array_merge($base, ['profiles', $pid]), [], ['client_id' => $client, 'body' => $bodyText()]);
        rivetRmmAutoDone($r, 'Draft saved.', $editor);

    case 'config_profile_validate':
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['profiles', $pid, 'validate']), [], ['client_id' => $client]);
        $problems = is_array($r['data']['problems'] ?? null) ? $r['data']['problems'] : [];
        if ($r['ok'] && empty($r['data']['valid'])) {
            $r['ok'] = false;
            $r['error'] = 'Not valid: ' . implode(' ', array_map('strval', array_slice($problems, 0, 5)));
        }
        rivetRmmAutoDone($r, 'The saved draft is valid.', $editor);

    case 'config_profile_publish':
        $reviewed = rivetRmmAutoStr('content_hash', 64);
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['profiles', $pid, 'publish']), [], ['client_id' => $client] + (preg_match('/^[0-9a-f]{64}$/', $reviewed) === 1 ? ['content_hash' => $reviewed] : []));
        if (!$r['ok'] && (int) $r['status'] === 409) {
            $r['error'] = 'Somebody changed this draft. Reload it.';
        }
        $unchanged = !empty($r['data']['unchanged']);
        rivetRmmAutoDone($r, $unchanged ? 'Nothing changed since the last revision, so no new revision was made.' : 'Revision ' . (int) ($r['data']['number'] ?? 0) . ' published.' . (($r['data']['approval']['status'] ?? '') === 'pending' ? ' It waits for approval.' : ''),
            $r['ok'] ? '/admin/config_revisions.php?client_id=' . $client . '&profile_id=' . $pid : $editor);

    case 'config_profile_delete':
        $r = rivetSecApi($ctx, 'DELETE', array_merge($base, ['profiles', $pid]), $q);
        rivetRmmAutoDone($r, 'Profile deleted.', '/admin/config_profiles.php?client_id=' . $client);

    case 'config_revision_approve':
    case 'config_revision_reject':
        $verb = $action === 'config_revision_approve' ? 'approve' : 'reject';
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['revisions', $rid, $verb]), [], ['client_id' => $client, 'reason' => rivetRmmAutoStr('reason', 200)]);
        rivetRmmAutoDone($r, $verb === 'approve' ? 'Revision approved.' : 'Revision rejected.', '/admin/config_approvals.php?client_id=' . $client);

    case 'config_deployment_create':
        $ids = static function (string $k): array {
            $v = $_POST[$k] ?? [];

            return is_array($v) ? array_values(array_unique(array_filter(array_map('intval', array_map('strval', array_filter($v, 'is_scalar'))), static fn (int $i): bool => $i > 0))) : [];
        };
        $devs = $ids('device_ids');
        if ($rid < 1 || $devs === []) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a revision and at least one computer.'], '', $ret);
        }
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['deployments']), [], ['client_id' => $client, 'revision_id' => $rid, 'device_ids' => $devs, 'test_device_ids' => array_values(array_intersect($ids('test_device_ids'), $devs))]);
        rivetRmmAutoDone($r, 'Draft deployment created. Open it to start.', $r['ok'] ? '/admin/config_deployments.php?client_id=' . $client . '&deployment_id=' . (int) ($r['data']['id'] ?? 0) : $ret);

    case 'config_deployment_start':
    case 'config_deployment_promote':
    case 'config_deployment_cancel':
    case 'config_deployment_retry':
    case 'config_deployment_rollback':
        $did = rivetRmmAutoInt('deployment_id') ?? 0;
        $verb = substr($action, strlen('config_deployment_'));
        $dev = rivetRmmAutoInt('device_id') ?? 0;
        if ($did < 1 || (in_array($verb, ['retry', 'rollback'], true) && $dev < 1)) {
            rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Choose a deployment' . ($dev < 1 && in_array($verb, ['retry', 'rollback'], true) ? ' and a computer' : '') . '.'], '', $ret);
        }
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['deployments', $did, $verb]), [], ['client_id' => $client] + ($dev > 0 ? ['device_id' => $dev] : []));
        $to = '/admin/config_deployments.php?client_id=' . $client . '&deployment_id=' . $did;
        if ($verb === 'rollback' && $r['ok'] && isset($r['data']['rollback_deployment_id'])) {
            $to = '/admin/config_deployments.php?client_id=' . $client . '&deployment_id=' . (int) $r['data']['rollback_deployment_id'];
        }
        rivetRmmAutoDone($r, ['start' => rivetSecStartMessage((string) ($r['data']['state'] ?? '')), 'promote' => 'Promoted to the remaining computers.', 'cancel' => 'Deployment canceled.', 'retry' => 'Retry queued.', 'rollback' => 'Rollback started.'][$verb], $to);

    case 'config_drift_accept':
    case 'config_drift_ignore':
        $dr = rivetRmmAutoInt('drift_id') ?? 0;
        $r = rivetSecApi($ctx, 'POST', array_merge($base, ['drift', $dr, 'resolve']), [], ['client_id' => $client, 'decision' => $action === 'config_drift_accept' ? 'accepted' : 'ignored']);
        rivetRmmAutoDone($r, 'Recorded.', $ret);

    default:
        rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => 'Unknown action.'], '', $ret);
}
