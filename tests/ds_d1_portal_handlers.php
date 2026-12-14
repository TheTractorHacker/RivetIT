<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-26 / 124 / 125: the REAL client/post.php handler blocks (secauthz harness) on a scratch DB. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_reset_fixture();
sec_fn(['verifyContactTicketAccess'], SECAUTHZ_ROOT . '/client/functions.php');
foreach (['user_roles', 'service_catalog_requests'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO user_roles SET role_id = 5, role_name = 'Training supervisor', role_is_admin = 0, role_type = 1");
$q("INSERT INTO users SET user_id = 22, user_name = 'Victim', user_email = 'victim@a.example', user_password = 'x', user_type = 2, user_auth_method = 'local', user_role_id = 5");   // portal login WITH an agent role
$q("INSERT INTO users SET user_id = 25, user_name = 'Plain', user_email = 'plain@a.example', user_password = 'x', user_type = 2, user_auth_method = 'local', user_role_id = 0");
$q("INSERT INTO users SET user_id = 23, user_name = 'Primary', user_email = 'primary@a.example', user_password = 'x', user_type = 2, user_auth_method = 'local'");
$q("INSERT INTO users SET user_id = 26, user_name = 'Outsider', user_email = 'out@b.example', user_password = 'x', user_type = 1");
$q("INSERT INTO contacts SET contact_id = 2, contact_name = 'Victim', contact_email = 'victim@a.example', contact_client_id = 1, contact_user_id = 22");
$q("INSERT INTO contacts SET contact_id = 6, contact_name = 'Plain', contact_email = 'plain@a.example', contact_client_id = 1, contact_user_id = 25");
$q("INSERT INTO contacts SET contact_id = 3, contact_name = 'Primary', contact_email = 'primary@a.example', contact_client_id = 1, contact_primary = 1, contact_technical = 1, contact_user_id = 23");
$q("INSERT INTO contacts SET contact_id = 7, contact_name = 'Bee', contact_email = 'bee@b.example', contact_client_id = 2, contact_user_id = 0");
$prim = ['session_client_id' => 1, 'session_contact_id' => 3, 'session_user_id' => 23, 'session_contact_primary' => 1, 'session_contact_is_technical_contact' => true, 'session_contact_name' => 'Primary'];
$edit = fn(int $id, string $email, string $auth = 'local') => ['edit_contact' => 1, 'csrf_token' => 't', 'contact_id' => $id, 'contact_name' => 'Renamed', 'contact_email' => $email, 'contact_auth_method' => $auth, 'contact_technical' => 1];
$u = fn(int $id) => mysqli_fetch_assoc($q("SELECT user_email, user_auth_method, user_role_id, user_password_reset_token FROM users WHERE user_id = $id"));

// ---- IT-DS-26
$r = sec_run('client/post.php', 'edit_contact', $edit(2, 'attacker@evil.example', 'local'), $prim);
$ok($u(22)['user_email'] === 'victim@a.example', "26: primary cannot rewrite the email of a login that holds an agent role ($r)");
sec_run('client/post.php', 'edit_contact', $edit(2, 'victim@a.example', 'azure'), $prim);
$ok($u(22)['user_auth_method'] === 'local' && (int) $u(22)['user_role_id'] === 5, '26: ...nor its auth method, and the role is untouched');
$ok($one("SELECT contact_name FROM contacts WHERE contact_id = 2") === 'Victim', '26: ...nor the contact row of that login');
$q("UPDATE users SET user_password_reset_token = 'oldtoken' WHERE user_id = 25");
sec_run('client/post.php', 'edit_contact', $edit(6, 'plain2@a.example', 'local'), $prim);
$ok($u(25)['user_email'] === 'plain2@a.example', '26: a plain portal login can still be edited by the primary');
$ok($u(25)['user_password_reset_token'] === null, '26: a login-identity change kills a pending reset link');

// ---- IT-DS-125
$r = sec_run('client/post.php', 'edit_contact', $edit(6, 'bee@b.example', 'local'), $prim);
$ok($u(25)['user_email'] === 'plain2@a.example', "125: editing to an address held by another department's contact is refused ($r)");
$r = sec_run('client/post.php', 'edit_contact', $edit(6, 'out@b.example', 'local'), $prim);
$ok($u(25)['user_email'] === 'plain2@a.example', '125: ...and one that already has a login (agent) is refused');
$add = ['add_contact' => 1, 'csrf_token' => 't', 'contact_name' => 'New', 'contact_email' => 'bee@b.example', 'contact_auth_method' => 'local'];
sec_run('client/post.php', 'add_contact', $add, $prim);
$ok((int) $one("SELECT COUNT(*) FROM contacts WHERE contact_email = 'bee@b.example' AND contact_client_id = 1") === 0, "125: add_contact refuses another department's address");
$add['contact_email'] = 'fresh@a.example';
sec_run('client/post.php', 'add_contact', $add, $prim);
$ok((int) $one("SELECT COUNT(*) FROM contacts WHERE contact_email = 'fresh@a.example' AND contact_client_id = 1") === 1, '125: a genuinely new address is still added');

// ---- IT-DS-124
$q("INSERT INTO tickets SET ticket_id = 50, ticket_prefix = 'T', ticket_number = 50, ticket_subject = 's', ticket_details = 'd', ticket_status = 1, ticket_client_id = 1, ticket_contact_id = 3");
$q("INSERT INTO service_catalog_requests SET catalog_item_id = 1, ticket_id = 50, client_id = 1, status = 'pending_approval'");
foreach (['reopen_ticket', 'resolve_ticket', 'close_ticket'] as $h) {
    $r = sec_run('client/post.php', $h, ['__get' => [$h => 50, 'csrf_token' => 't']], $prim);
    $ok($one("SELECT ticket_status FROM tickets WHERE ticket_id = 50") === '1' && $one("SELECT ticket_closed_at FROM tickets WHERE ticket_id = 50") === null, "124: $h leaves a held request alone ($r)");
}
$ok((int) $one("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id = 50") === 0, '124: and writes no reply');
$q("DELETE FROM service_catalog_requests"); $q("DELETE FROM user_roles");
exit($T_fails ? 1 : 0);
