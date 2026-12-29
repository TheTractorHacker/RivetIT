<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* Portal Billing flag is the primary contact's to set; a guest task approval needs a POST; the Add Schedule window checks department access. REAL handler blocks, scratch DB. */
require __DIR__ . '/secauthz_bootstrap.php';
function getIP() { return '203.0.113.9'; }
function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES, 'UTF-8'); }
function logoutAuthorise() {}
require_once SECAUTHZ_ROOT . '/includes/portal_guard.php';
sec_reset_fixture();
$contact = static fn (string $name) => mysqli_fetch_assoc($q("SELECT contact_billing, contact_technical FROM contacts WHERE contact_name = '$name'"));
$GLOBALS['session_client_id'] = 1; $GLOBALS['session_contact_id'] = 500; $GLOBALS['session_contact_name'] = 'Tech'; $GLOBALS['session_contact_is_technical_contact'] = true;
foreach ([0 => 'bytech', 1 => 'byprimary'] as $primary => $name) {
    $GLOBALS['session_contact_primary'] = $primary;
    sec_run('client/post.php', 'add_contact', ['add_contact' => 1, 'csrf_token' => 't', 'contact_name' => $name, 'contact_email' => "$name@example.com", 'contact_billing' => 1, 'contact_technical' => 1]);
}
$ok(($contact('bytech')['contact_billing'] ?? null) === '0' && $contact('bytech')['contact_technical'] === '1', 'technical contact cannot create a billing contact');
$ok(($contact('byprimary')['contact_billing'] ?? null) === '1', 'primary contact can create a billing contact');
$GLOBALS['session_contact_primary'] = 0;
foreach (['bytech' => 1, 'byprimary' => 0] as $name => $post) {
    $id = (int) $one("SELECT contact_id FROM contacts WHERE contact_name = '$name'");
    sec_run('client/post.php', 'edit_contact', ['edit_contact' => 1, 'csrf_token' => 't', 'contact_id' => $id, 'contact_name' => $name, 'contact_email' => "$name@example.com", 'contact_billing' => $post]);
}
$ok($contact('bytech')['contact_billing'] === '0', 'technical contact cannot give Billing access');
$ok($contact('byprimary')['contact_billing'] === '1', 'technical contact cannot remove Billing access');

$handler = (string) file_get_contents(SECAUTHZ_ROOT . '/guest/guest_post.php');
$ok(!str_contains($handler, "\$_GET['approve_ticket_task']") && !str_contains($handler, "\$_GET['approval_url_key']"), 'guest approval is not reachable by GET');
$page = (string) file_get_contents(SECAUTHZ_ROOT . '/guest/guest_approve_ticket_task.php');
$ok(str_contains($page, '<form action="guest_post.php" method="post"') && !str_contains($page, 'guest_post.php?approve_ticket_task'), 'the guest page approves with a POST form');
$modal = (string) file_get_contents(SECAUTHZ_ROOT . '/agent/modals/ticket/ticket_schedule_add.php');
$ok(str_contains($modal, 'if ($client_id) enforceClientAccess();'), 'Add Schedule checks department access');
exit($T_fails ? 1 : 0);
