<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3-NOTIF-SCOPE: the API notification list, count, read and read-all no longer hand every broadcast (user 0) row to every user (scratch DB). */
require __DIR__ . '/dsF_lib.php';
define('FROM_API', true);
$root = dirname(__DIR__);
$mysqli = dsF_db();
require $root . '/api/v1/includes/api_permissions.php';
foreach (['notifications', 'user_client_permissions'] as $t) { $mysqli->query("DELETE FROM $t"); }
$mysqli->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");   // tech_a: Dept A (client 1) only
// 1 own, 2 dept-A broadcast, 3 dept-B broadcast, 4 department-less broadcast (mail failure), 5 someone else's
$ins = fn(int $user, int $client, string $t) => $mysqli->query("INSERT INTO notifications SET notification_type = 'Ticket', notification = '$t', notification_user_id = $user, notification_client_id = $client");
$ins(5, 0, 'own'); $ins(0, 1, 'deptA'); $ins(0, 2, 'deptB'); $ins(0, 0, 'mailfail'); $ins(6, 2, 'other-user');
$vis = function (int $uid) use ($mysqli): array {
    $GLOBALS['api_user_id'] = $uid;
    $r = $mysqli->query("SELECT notification FROM notifications WHERE " . api_notification_scope_sql($uid) . " AND notification_dismissed_at IS NULL ORDER BY notification_id");
    $o = []; while ($x = $r->fetch_row()) { $o[] = $x[0]; } return $o;
};
$legacy = $mysqli->query("SELECT COUNT(*) FROM notifications WHERE (notification_user_id = 5 OR notification_user_id = 0)")->fetch_row()[0];
echo "before (old predicate) tech_a saw $legacy rows\n";
dsF_ok($vis(5) === ['own', 'deptA'], 'restricted tech_a: own row + the broadcast of its own department only (no Dept B, no department-less mail-failure row)');
dsF_ok($vis(6) === ['deptA', 'deptB', 'mailfail', 'other-user'], 'unrestricted user: every broadcast plus own rows');
// read-all as tech_a must not dismiss the rows tech_a cannot see
$GLOBALS['api_user_id'] = 5;
$mysqli->query("UPDATE notifications SET notification_dismissed_at = NOW() WHERE " . api_notification_scope_sql(5) . " AND notification_dismissed_at IS NULL");
$left = []; $r = $mysqli->query("SELECT notification FROM notifications WHERE notification_dismissed_at IS NULL ORDER BY notification_id"); while ($x = $r->fetch_row()) { $left[] = $x[0]; }
dsF_ok($left === ['deptB', 'mailfail', 'other-user'], 'read-all as tech_a leaves other departments\' broadcast rows (and other users\' rows) untouched');
// an API key limited to one department never sees the department-less broadcast
$GLOBALS['api_key_client_ids'] = [2];
$mysqli->query("UPDATE notifications SET notification_dismissed_at = NULL");
dsF_ok($vis(6) === ['deptB', 'other-user'], 'a department-limited API key sees only its department\'s broadcast, never the department-less one');
foreach (['notifications', 'user_client_permissions'] as $t) { $mysqli->query("DELETE FROM $t"); }
// the three call sites use the helper, not the raw OR user 0
foreach (['api/v1/notifications.php', 'api/v1/dashboard.php'] as $f) {
    dsF_ok(!preg_match('/notification_user_id\s*=\s*0\)/', (string) file_get_contents("$root/$f")) && str_contains((string) file_get_contents("$root/$f"), 'api_notification_scope_sql'), "$f scopes broadcast rows through api_notification_scope_sql()");
}
dsF_done();
