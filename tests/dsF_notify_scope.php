<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-30 + IT-DS-55: appNotify respects department restrictions; a long multi-byte notice is cut on a character boundary (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$mysqli = dsF_db();
function itflow_notification_allowed_for_user($u, $t) { return true; }
function notify_allowed_for_user($u, $t) { return true; }
function push_allowed_for_user($u, $t) { return false; }
function publishUserNotification($u, $p) {}
function firebase_send_push_to_user(...$a) {}
dsF_load_function($root . '/functions.php', 'appNotify');
foreach (['notifications', 'user_client_permissions', 'users', 'user_roles'] as $t) { $mysqli->query("DELETE FROM $t"); }
$mysqli->query("INSERT INTO user_roles SET role_id = 1, role_name = 'Admin', role_is_admin = 1");
$mysqli->query("INSERT INTO user_roles SET role_id = 2, role_name = 'Tech', role_is_admin = 0");
foreach ([[1, 1, 'admin'], [5, 2, 'restricted-A'], [6, 2, 'unrestricted'], [7, 2, 'restricted-B']] as [$id, $role, $n]) {
    if (!$mysqli->query("INSERT INTO users SET user_id = $id, user_name = '$n', user_email = '$n@example.test', user_password = 'x', user_type = 1, user_status = 1, user_role_id = $role")) { fwrite(STDERR, $mysqli->error . "\n"); exit(2); }
}
$mysqli->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$mysqli->query("INSERT INTO user_client_permissions SET user_id = 7, client_id = 2");
$got = function (): array { $r = $GLOBALS['mysqli']->query("SELECT notification_user_id FROM notifications ORDER BY 1"); $o = []; while ($x = $r->fetch_row()) { $o[] = (int) $x[0]; } return $o; };

appNotify('Ticket', 'Email parser: boss@dept-b.example raised a new ticket - Secret subject', null, 2);
dsF_ok($got() === [1, 6, 7], 'dept-2 notice reaches the admin, the unrestricted agent and the dept-2 agent, NOT the agent restricted to dept 1');
$mysqli->query("DELETE FROM notifications");
appNotify('System', 'No department', null, 0);
dsF_ok($got() === [1, 5, 6, 7], 'a notice with no department still reaches everyone (unchanged)');
$mysqli->query("DELETE FROM notifications");
$long = str_repeat('Я', 700);   // 1400 bytes, 700 characters
appNotify('Alert', $long, null, 0);
$r = $mysqli->query("SELECT notification FROM notifications LIMIT 1")->fetch_row()[0];
dsF_ok(mb_check_encoding($r, 'UTF-8') && strlen($r) <= 1000 && strlen($r) >= 998, 'multi-byte notice is truncated at a character boundary and stored (no invalid UTF-8 / no exception)');
$mysqli->query("DELETE FROM notifications");
appNotify('Alert', "bad byte \xD0 here " . str_repeat('Я', 800) . "\xFF", null, 0);
$r = $mysqli->query("SELECT notification FROM notifications LIMIT 1");
dsF_ok($r && ($row = $r->fetch_row()) && mb_check_encoding($row[0], 'UTF-8'), 'invalid UTF-8 in device text is scrubbed (no insert exception)');
foreach (['notifications', 'user_client_permissions', 'users', 'user_roles'] as $t) { $mysqli->query("DELETE FROM $t"); }
dsF_done();
