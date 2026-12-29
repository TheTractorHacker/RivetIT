<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* Portal add_contact / edit_contact: only the primary contact sets Billing / Technical or creates a login. REAL handler blocks, scratch DB. */
require __DIR__ . '/secauthz_bootstrap.php';
sec_reset_fixture();
sec_fn(['verifyContactTicketAccess'], SECAUTHZ_ROOT . '/client/functions.php');
$q("INSERT INTO contacts SET contact_id = 3, contact_name = 'Primary', contact_email = 'primary@a.example', contact_client_id = 1, contact_primary = 1, contact_user_id = 0");
$q("INSERT INTO contacts SET contact_id = 4, contact_name = 'Tech', contact_email = 'tech@a.example', contact_client_id = 1, contact_technical = 1, contact_user_id = 0");
$q("INSERT INTO contacts SET contact_id = 6, contact_name = 'Payer', contact_email = 'payer@a.example', contact_client_id = 1, contact_billing = 1, contact_user_id = 0");
$prim = ['session_client_id' => 1, 'session_contact_id' => 3, 'session_user_id' => 23, 'session_contact_primary' => 1, 'session_contact_is_technical_contact' => false, 'session_contact_name' => 'Primary'];
$tech = ['session_client_id' => 1, 'session_contact_id' => 4, 'session_user_id' => 24, 'session_contact_primary' => 0, 'session_contact_is_technical_contact' => true, 'session_contact_name' => 'Tech'];
$post = fn(string $key, string $email, array $extra = []) => [$key => 1, 'csrf_token' => 't', 'contact_name' => 'New Person', 'contact_email' => $email, 'contact_auth_method' => 'local', 'contact_technical' => 1, 'contact_billing' => 1] + $extra;
$row = fn(string $email) => mysqli_fetch_row($q("SELECT contact_technical, contact_billing, contact_user_id FROM contacts WHERE contact_email = '$email'"));

$r = sec_run('client/post.php', 'add_contact', $post('add_contact', 'bytech@a.example'), $tech);
$c = $row('bytech@a.example');
$ok($c !== null && (int) $c[0] === 0 && (int) $c[1] === 0 && (int) $c[2] === 0, "technical contact: created without roles or login ($r)");
$ok((int) $one("SELECT COUNT(*) FROM users WHERE user_email = 'bytech@a.example'") === 0, '...and no users row');
sec_run('client/post.php', 'add_contact', $post('add_contact', 'byprim@a.example'), $prim);
$c = $row('byprim@a.example');
$ok($c !== null && (int) $c[0] === 1 && (int) $c[1] === 1 && (int) $c[2] > 0, 'primary contact: roles and login set');

$edit = fn(array $extra = []) => ['edit_contact' => 1, 'csrf_token' => 't', 'contact_id' => 6, 'contact_name' => 'Renamed', 'contact_email' => 'payer@a.example', 'contact_auth_method' => 'local'] + $extra;
sec_run('client/post.php', 'edit_contact', $edit(['contact_technical' => 1]), $tech);   // grant technical, drop billing
$c = $row('payer@a.example');
$ok((int) $c[0] === 0 && (int) $c[1] === 1 && (int) $c[2] === 0, 'technical contact edit: stored flags kept, no login created');
$ok($one("SELECT contact_name FROM contacts WHERE contact_id = 6") === 'Renamed', '...the name is still saved');
sec_run('client/post.php', 'edit_contact', $edit(['contact_technical' => 1]), $prim);
$c = $row('payer@a.example');
$ok((int) $c[0] === 1 && (int) $c[1] === 0 && (int) $c[2] > 0, 'primary contact edit: flags and login applied');

foreach (['contact_add.php', 'contact_edit.php'] as $f) {
    $src = (string) file_get_contents(SECAUTHZ_ROOT . "/client/$f");
    $a = strpos($src, '<?php if ($session_contact_primary == 1) { ?>'); $b = strpos($src, '<?php } else {', (int) $a);
    $inside = substr($src, (int) $a, (int) $b - (int) $a);
    $ok($a !== false && str_contains($inside, 'name="contact_billing"') && str_contains($inside, 'name="contact_technical"') && str_contains($inside, 'name="contact_auth_method"')
        && substr_count($src, 'name="contact_auth_method"') === 1, "$f shows roles and login controls to the primary only");
}
exit($T_fails === 0 ? 0 : 1);
