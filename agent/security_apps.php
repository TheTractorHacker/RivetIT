<?php
/*
 * Security > Apps to update (includes/security_apps.php). Needs the RMM module and `security_providers`; each source is read through RivetCore's technician API
 * as the signed-in user, which applies its own switch, ability and department scope.
 */

ob_start();   // buffer the page: a denial can then still answer 403 after the app shell has started
$page_required_module = 'module_rmm';

require_once "includes/inc_all.php";
if (lookupUserPermission('module_rmm') < 1) {
    http_response_code(403);
}
enforceUserPermission('module_rmm');
require_once dirname(__DIR__) . '/includes/security_apps.php';

mysqli_report(MYSQLI_REPORT_OFF);

$ctx = rivetSecPage($mysqli, (int) $session_user_id, (string) $session_name, 'security_providers');   // renders the notice and returns null when off or not allowed
if ($ctx === null) {
    require_once "../includes/footer.php";
    return;
}
$sel = rivetSecClient($ctx, $_GET);
$review = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['review']) && is_string($_POST['review']) ? $_POST['review'] : '';
if (($review === 'approve' || $review === 'decline') && isset($_POST['csrf_token']) && validateCSRFToken($_POST['csrf_token'])) {
    require_once dirname(__DIR__) . '/includes/security_apps_bulk.php';
    $clientId = rivetSecClient($ctx, $_POST)['id'];
    $filter = [];
    foreach (['q', 'severity', 'source'] as $k) {
        $filter[$k] = isset($_POST['f_' . $k]) && is_string($_POST['f_' . $k]) ? mb_substr($_POST['f_' . $k], 0, 100) : '';
    }
    $keep = array_filter(['client_id' => $clientId ?: ''] + $filter, static fn ($v): bool => $v !== '');
    $return = '/agent/security_apps.php' . ($keep === [] ? '' : '?' . http_build_query($keep, '', '&', PHP_QUERY_RFC3986));
    if (rivetSecAppsBadDept($_POST, $clientId)) {
        echo rivetSecAlert('That department is not available to you. Nothing was changed.');
    } elseif (!rivetRmmPatPerm($mysqli, (int) $session_user_id)['manage']) {
        echo rivetSecAlert('You may not approve or decline updates.');
    } else {
        $ids = array_values(array_filter(is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [], 'is_string'));
        $chosen = rivetSecAppsChosen(rivetSecAppsBuild($ctx, $sel['clients'], $clientId)['rows'], $ids, !empty($_POST['all']), $filter);
        echo rivetSecAppsReview($ctx, $sel['clients'], $clientId, $review === 'approve', $chosen, $return);
    }
} else {
    echo rivetSecAppsPage($ctx, $sel['clients'], $sel['id']);
}

require_once "../includes/footer.php";
