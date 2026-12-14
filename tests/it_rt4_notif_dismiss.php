<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4-NOTIF-DISMISS: read / read-all dismiss only the caller's own rows; only an administrator dismisses a shared (user 0) row, and both honour the role's type filter (scratch DB). */
require __DIR__ . '/dsF_lib.php';
define('FROM_API', true);
$root = dirname(__DIR__);
$mysqli = dsF_db();
require $root . '/api/v1/includes/api_permissions.php';
foreach (['notifications', 'user_client_permissions', 'users', 'user_roles'] as $t) { $mysqli->query("DELETE FROM $t"); }
$mysqli->query("INSERT INTO user_roles SET role_id = 1, role_name = 'Admin', role_is_admin = 1");
$mysqli->query("INSERT INTO user_roles SET role_id = 2, role_name = 'Tech', role_is_admin = 0");
foreach ([[1, 1, 'admin'], [5, 2, 'tech_a'], [6, 2, 'tech_ab']] as [$id, $role, $n]) {
    $mysqli->query("INSERT INTO users SET user_id = $id, user_name = '$n', user_email = '$n@example.test', user_password = 'x', user_type = 1, user_status = 1, user_role_id = $role");
}
$mysqli->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$ins = fn(int $user, int $client, string $t, string $type = 'Ticket') => $mysqli->query("INSERT INTO notifications SET notification_type = '$type', notification = '$t', notification_user_id = $user, notification_client_id = $client");
$ins(5, 0, 'own-a'); $ins(6, 0, 'own-b'); $ins(0, 1, 'broadcast-A');
$left = function () use ($mysqli): array { $o = []; $r = $mysqli->query("SELECT notification FROM notifications WHERE notification_dismissed_at IS NULL ORDER BY notification_id"); while ($x = $r->fetch_row()) { $o[] = $x[0]; } return $o; };
$GLOBALS['api_user_id'] = 5;
$mysqli->query("UPDATE notifications SET notification_dismissed_at = NOW() WHERE " . api_notification_dismiss_scope_sql(5) . " AND notification_dismissed_at IS NULL");
dsF_ok($left() === ['own-b', 'broadcast-A'], 'tech_a read-all dismisses only tech_a\'s own row: the shared broadcast row stays for everyone else');
$GLOBALS['api_user_id'] = 1;
$mysqli->query("UPDATE notifications SET notification_dismissed_at = NOW() WHERE " . api_notification_dismiss_scope_sql(1) . " AND notification_dismissed_at IS NULL");
dsF_ok($left() === ['own-b'], 'an administrator dismisses the shared broadcast row; another user\'s own row is untouched');
$mysqli->query("UPDATE notifications SET notification_dismissed_at = NULL");
$sq = $mysqli->query("SELECT notification FROM notifications WHERE " . api_notification_dismiss_scope_sql(1))->num_rows;
dsF_ok($sq === 1, 'admin dismiss scope is the broadcast rows in scope only (own rows of other users are never touched)');
$src = (string) file_get_contents($root . '/api/v1/notifications.php');
dsF_ok(substr_count($src, 'api_notification_dismiss_scope_sql($uid)') === 2 && substr_count($src, '$notif_types_sql') >= 4, 'read and read-all use the dismiss scope and the role\'s notification-type filter');
foreach (['notifications', 'user_client_permissions', 'users', 'user_roles'] as $t) { $mysqli->query("DELETE FROM $t"); }
dsF_done();
