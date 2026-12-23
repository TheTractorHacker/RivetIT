<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Security > Apps to update: the confirmed bulk approve / decline (includes/security_apps_bulk.php). The ids are matched against the rows this user sees, the
 * decision is made by RivetCore's technician API as that user (permissions, department scope, second person), and every item gets its own audit entry.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_apps_bulk.php';

$post = rivetRmmAutoPostBegin($mysqli, 'patching', (int) $session_user_id, (string) $session_name);
$return = $post['return'];
$fail = static function (string $why) use ($return): never {
    rivetRmmAutoDone(['ok' => false, 'status' => 422, 'error' => $why], '', $return);
};
$action = rivetRmmAutoStr('action', 10);
if ($action !== 'approve' && $action !== 'decline') {
    $fail('Unknown action.');
}
if (lookupUserPermission('module_rmm') < 1 || !rivetRmmPatPerm($mysqli, $post['uid'])['manage']) {
    $fail('You may not approve or decline updates.');
}
$ids = array_values(array_unique(array_filter(is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [], static fn ($v): bool => is_string($v) && $v !== '' && strlen($v) <= 120)));
if ($ids === [] || count($ids) > RIVET_SEC_APPS_BULK_MAX) {
    $fail('Select between 1 and ' . RIVET_SEC_APPS_BULK_MAX . ' updates.');
}
$ctx = ['mysqli' => $mysqli, 'uid' => $post['uid'], 'name' => $post['name']];
$sel = rivetSecClient($ctx + ['perm' => []], $_POST);
$clientId = $sel['id'];
if (rivetSecAppsBadDept($_POST, $clientId)) {
    $fail('That department is not available to you. Nothing was changed.');
}
$chosen = rivetSecAppsChosen(rivetSecAppsBuild($ctx, $sel['clients'], $clientId)['rows'], $ids, false, []);
if ($chosen === []) {
    $fail('Those updates are no longer waiting. Nothing was changed.');
}
$names = array_column($chosen, 'name', 'key');
$ids = array_keys($names);
$ids = array_map('strval', $ids);
// computers per item for the audit entry and the message: the listed ones (no extra query per item)
$counts = array_map(static fn (array $x): int => (int) $x['computers'], array_column($chosen, null, 'key'));
$reach = [];
foreach ($chosen as $x) {
    $reach += $x['_computers'];
}
$computers = count($reach);
$call = static fn (array $some): array => rivetRmmAutoApi($mysqli, $post['uid'], $post['name'], 'POST', ['patches', $action], [], ['update_ids' => $some] + ($clientId > 0 ? ['client_id' => $clientId] : []));

$done = [];
$waiting = [];
$failed = [];
$r = $call($ids);
if ($r['ok']) {
    if (($r['data']['state'] ?? '') === 'pending_approval') {
        $waiting = $ids;
    } else {
        $done = $ids;
    }
} elseif (in_array((int) ($r['status'] ?? 0), [404, 409, 422], true)) {
    // one item can spoil the whole call: do them one by one and say which did not go through
    foreach ($ids as $id) {
        $one = $call([$id]);
        if (!$one['ok']) {
            $failed[$id] = (int) ($one['status'] ?? 0) === 409 ? 'the computers do not agree on what this update is; decide it per department' : (string) ($one['error'] ?? 'it did not work');
        } elseif (($one['data']['state'] ?? '') === 'pending_approval') {
            $waiting[] = $id;
        } else {
            $done[] = $id;
        }
    }
} else {
    $fail((string) ($r['error'] ?? 'That did not work.'));
}

$past = $action === 'approve' ? 'approved' : 'declined';
foreach ($done as $id) {
    logAction('Patch', ucfirst($action), mysqli_real_escape_string($mysqli, $session_name . ' ' . $past . ' update ' . $names[$id] . ' (' . $id . ') on ' . rivetSecAppsN($counts[$id], 'computer') . ' from Apps to update'), $clientId);
}
foreach ($waiting as $id) {
    logAction('Patch', 'Approval Requested', mysqli_real_escape_string($mysqli, $session_name . ' asked for a second person to approve update ' . $names[$id] . ' (' . $id . ') from Apps to update'), $clientId);
}
$msg = [];
if ($done !== []) {
    $msg[] = ucfirst($past) . ' ' . rivetSecAppsN(count($done), 'update') . ($failed === [] && $waiting === [] ? ' on ' . rivetSecAppsN($computers, 'computer') : '') . '.'
        . ($action === 'approve' ? ' Nothing is installed yet: each computer follows its patch policy.' : '');
}
if ($waiting !== []) {
    $msg[] = rivetSecAppsN(count($waiting), 'update') . ' wait' . (count($waiting) === 1 ? 's' : '') . ' under Patch approvals for a second person.';
}
foreach (array_slice($failed, 0, 5, true) as $id => $why) {
    $msg[] = 'Not ' . $past . ': ' . $names[$id] . ' (' . rtrim($why, '.') . ').';
}
if (count($failed) > 5) {
    $msg[] = 'And ' . (count($failed) - 5) . ' more were not ' . $past . '.';
}
$ok = $done !== [] || $waiting !== [];
rivetRmmAutoDone(['ok' => $ok, 'status' => $ok ? 200 : 422, 'error' => implode(' ', $msg)], implode(' ', $msg), $return);
