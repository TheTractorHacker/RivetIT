<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* API reports follow the same department access as the report pages. Scratch database (see tests/i34_bootstrap.php). */

require __DIR__ . '/i34_bootstrap.php';
defined('FROM_API') || define('FROM_API', true);
require_once __DIR__ . '/../api/v1/includes/api_permissions.php';

$q('SET FOREIGN_KEY_CHECKS=0');
$clean = static function () use ($q): void {
    $q('DELETE FROM user_client_permissions WHERE user_id BETWEEN 990001 AND 990009');
    $q('DELETE FROM users WHERE user_id BETWEEN 990001 AND 990009');
    $q('DELETE FROM user_role_permissions WHERE user_role_id BETWEEN 990001 AND 990009');
    $q('DELETE FROM user_roles WHERE role_id BETWEEN 990001 AND 990009');
};
$clean();
$q("INSERT INTO user_roles SET role_id=990001, role_name='t-admin', role_description='', role_is_admin=1");
$q("INSERT INTO user_roles SET role_id=990002, role_name='t-tech', role_description='', role_is_admin=0");
$q("INSERT INTO user_roles SET role_id=990003, role_name='t-noreports', role_description='', role_is_admin=0");
foreach ([990001 => 990001, 990002 => 990002, 990003 => 990002, 990004 => 990003, 990005 => 990002] as $uid => $role) {
    $q("INSERT INTO users SET user_id=$uid, user_name='t$uid', user_email='t$uid@example.test', user_password='', user_type=1, user_status=1, user_role_id=$role");
}
foreach (['module_reporting', 'module_support'] as $m) {
    $q("INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT 990002, module_id, 1 FROM modules WHERE module_name='$m'");
}
$q("INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT 990003, module_id, 1 FROM modules WHERE module_name='module_support'");
$q('INSERT INTO user_client_permissions SET user_id=990003, client_id=17');
$q('INSERT INTO user_client_permissions SET user_id=990001, client_id=17');   // an administrator is never limited

$as = static function (int $uid, ?array $token = ['token' => 1], ?array $integration = null, ?array $keyIds = null): void {
    $GLOBALS['api_user_id'] = $uid;
    $GLOBALS['api_token_row'] = $token;
    $GLOBALS['integration_client'] = $integration;
    $GLOBALS['api_key_client_ids'] = $keyIds;
    $GLOBALS['api_key_client_id'] = $keyIds === null ? null : (count($keyIds) === 1 ? $keyIds[0] : -1);
};

$as(990001);
$ok(api_report_departments() === null && api_report_filter('ticket_client_id') === '' && api_report_client() === null, 'administrator: every department');
$as(990002);
$ok(api_report_departments() === null, 'technician without department limits: every department');
$as(990003);
$ok(api_report_departments() === [17] && api_report_filter('t.ticket_client_id') === ' AND t.ticket_client_id = 17', 'one-department technician: that department only');
$ok(api_report_client() === 17, 'and the shared report functions get the same limit');
$q('INSERT INTO user_client_permissions SET user_id=990005, client_id=0');   // rows that name no real department
$as(990005);
$ok(api_report_departments() === [0] && api_report_filter('t.ticket_client_id') === ' AND t.ticket_client_id = 0' && api_report_client() === 0, 'rows naming no real department: not every department');
$as(990004);
$ok(!api_has_module_permission($mysqli, 990004, 'module_reporting'), 'a technician without report rights is refused');
$as(990002, null);
$ok(api_report_departments() === [] && str_contains(api_report_filter('ticket_client_id'), '1 = 0'), 'an unknown kind of caller: nothing');
$as(0);
$ok(api_report_departments() === [], 'no user: nothing');
$as(990009);
$ok(api_report_departments() === [], 'a user that cannot be read: nothing');
$as(990002, null, ['client_id' => 'x'], null);
$ok(api_report_departments() === null, 'integration key without a department limit: every department');
$as(990002, null, ['client_id' => 'x'], [16, 18]);
$ok(api_report_departments() === [16, 18], 'integration key with a department limit: those only');
$as(990002, null, ['client_id' => 'x'], []);
$ok(api_report_departments() === [] && str_contains(api_report_filter('ticket_client_id'), '1 = 0'), 'integration key limited to none: nothing');

$clean();
$dir = __DIR__ . '/../api/v1';
$plain = array_filter(glob("$dir/reports/*.php"), static fn (string $f): bool => preg_match('/api_key_report_client|api_key_client_filter/', file_get_contents($f)) === 1);
$ok($plain === [], 'no report uses the key-only limit: ' . implode(', ', array_map('basename', $plain)));
$time = file_get_contents("$dir/reports/time.php");
$ok(str_contains($time, "api_has_module_permission(\$mysqli, \$api_user_id, 'module_sales')") && str_contains($time, '$mine || $own_only'), "colleagues' hours need the right the web page asks for");
$ok((bool) preg_match('/SELECT DISTINCT a\.asset_type .*?AND \$asset_client_scope_clause/s', file_get_contents(dirname($dir) . '/v1/assets.php')), 'the asset type list follows the department limit');
$ok(str_contains(file_get_contents("$dir/reports.php"), "api_require_module_permission(\$mysqli, \$api_user_id, 'module_reporting');"), 'every report needs report rights first');

echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
