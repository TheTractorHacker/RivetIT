<?php
/*
 * The choices of one scope type for the policy page's lazy pickers (Assign to, Explain a device), so the page does not build lists of every device,
 * tag and group when it loads. A read-only JSON endpoint on the session, like agent/rmm_job_output.php.
 *
 *   GET /agent/rmm_scope_options.php?type=client|site|group|tag|device&q=TEXT
 *
 * The same visibility rules as the old full picker (rivetRmmAutoScopeData): only the departments the user may see. The module and the policies switch
 * being off, or a role that cannot view agent devices, answer 404 without listing anything.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_global_settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/load_user_session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/vendor/autoload.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_bootstrap.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/rmm_automation.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_OFF);

$fail = static function (int $code): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => 'Not found.']);
    exit;
};

$uid = (int) $session_user_id;
$type = (string) ($_GET['type'] ?? '');
if (!rivetRmmEnabled($mysqli) || !in_array($type, ['client', 'site', 'group', 'tag', 'device'], true)
    || lookupUserPermission('module_rmm') < 1 || !rivetRmmAutoPerm($mysqli, $uid)['view']) {
    $fail(404);
}
$r = rivetRmmAutoScopeOptions($mysqli, $uid, $type, is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
echo json_encode(['success' => true, 'options' => $r['options'], 'more' => $r['more']], JSON_INVALID_UTF8_SUBSTITUTE);
