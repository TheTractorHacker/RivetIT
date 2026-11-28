<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * IT-DS-6, 10, 26, 27, 44, 45, 47, 118, 119, 120, 121, 122, 123, 124, 125, 126, 127, 129, 130, 168, 175 on the customer portal and the mail parser.
 * The handlers themselves need a web session; this test runs the decision helpers for real (scratch database for the SQL ones) and pins the
 * wiring in client/post.php and friends with source assertions. What only a browser can show is listed in the report.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds_d1_portal_mail.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1') { fwrite(STDERR, "set RIVETIT_TEST_DB=1\n"); exit(2); }
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), (string) getenv('RIVETIT_TEST_DB_NAME'));
$mysqli->set_charset('utf8mb4');
$mysqli->query("SET SESSION sql_mode=''");
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$q = fn (string $s) => $mysqli->query($s);
$src = fn (string $f) => (string) file_get_contents($root . '/' . $f);
$has = fn (string $f, string $needle) => strpos($src($f), $needle) !== false;
require_once $root . '/includes/portal_guard.php';
require_once $root . '/includes/mail_routing_guard.php';
require_once $root . '/includes/cron_guard.php';

// ---- IT-DS-26
$ok(portalLoginIsStaff(['user_type' => 2, 'user_role_id' => 4]) === true, '26: portal login holding an agent role is staff');
$ok(portalLoginIsStaff(['user_type' => 1, 'user_role_id' => 0]) === true, '26: agent account is staff');
$ok(portalLoginIsStaff(['user_type' => 2, 'user_role_id' => 0]) === false && portalLoginIsStaff(null) === false, '26: plain portal login / no login row is editable');
$ok($has('client/post.php', 'portalLoginIsStaff($row)') && $has('client/post.php', 'AND user_type = 2 AND user_role_id = 0 AND user_id != $session_user_id'), '26: edit_contact refuses a staff login and the UPDATE excludes role holders');

// ---- IT-DS-6 / 123 purifiers
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
$doc = portalPurifyDocument('<p>Notes</p><link rel="stylesheet" href="https://attacker.example/r"><img src="http://127.0.0.1:8080/admin/x"><img src="' . $png . '"><script>alert(1)</script>');
$ok(stripos($doc, 'attacker.example') === false && stripos($doc, '127.0.0.1') === false && stripos($doc, '<link') === false && stripos($doc, '<script') === false, '6: remote img/link/script are removed from a portal document');
$ok(strpos($doc, 'data:image/png;base64') !== false && strpos($doc, '<p>Notes</p>') !== false, '6: inline data image and text survive');
$ok($has('client/post.php', 'portalPurifyDocument((string) $_POST[\'document_content\'])'), '6: client_add_document purifies before saving');
$mail = portalPurifyForMail('<p>it\'s "q"</p><b onclick="x()">b</b><script>x</script>');
$ok(strpos($mail, '\\') === false && strpos($mail, 'onclick') === false && stripos($mail, '<script') === false && strpos($mail, "it's") !== false, '123: mail HTML is purified and carries no SQL backslashes');
$ok($has('client/post.php', 'portalPurifyForMail((string) $_POST[\'details\'])'), '123: add_ticket builds the staff mail from purified raw text');

// ---- IT-DS-124 / 125 (SQL)
$q("DELETE FROM service_catalog_requests WHERE request_id >= 9000"); $q("DELETE FROM contacts WHERE contact_id >= 9000"); $q("DELETE FROM users WHERE user_id >= 9000"); $q("DELETE FROM user_client_permissions WHERE user_id >= 9000"); $q("DELETE FROM user_roles WHERE role_id >= 9000");
$q("INSERT INTO service_catalog_requests SET request_id = 9000, catalog_item_id = 1, ticket_id = 9100, status = 'pending_approval'");
$q("INSERT INTO service_catalog_requests SET request_id = 9001, catalog_item_id = 1, ticket_id = 9101, status = 'approved'");
$ok(portalTicketHeldForApproval($mysqli, 9100) === true && portalTicketHeldForApproval($mysqli, 9101) === false && portalTicketHeldForApproval($mysqli, 9102) === false, '124: only a ticket with a pending_approval request is held');
foreach (['resolve_ticket', 'reopen_ticket', 'close_ticket'] as $h) {
    $s = $src('client/post.php'); $i = strpos($s, "if (isset(\$_GET['$h']))"); $j = strpos($s, 'portalTicketHeldForApproval', (int) $i);
    $ok($i !== false && $j !== false && $j - $i < 1400, "124: $h checks the approval hold");
}
$q("INSERT INTO users SET user_id = 9000, user_name = 'X', user_email = 'taken@example.test', user_password = 'x', user_type = 1");
$q("INSERT INTO contacts SET contact_id = 9000, contact_name = 'Other dept', contact_email = 'outsider@example.test', contact_client_id = 9002");
$q("INSERT INTO contacts SET contact_id = 9001, contact_name = 'Mine', contact_email = 'mine@example.test', contact_client_id = 9001");
$ok(portalEmailClaimable($mysqli, 'new@example.test') === true, '125: a fresh address can be added');
$ok(portalEmailClaimable($mysqli, 'outsider@example.test') === false, '125: an address held by a contact of another department is refused');
$ok(portalEmailClaimable($mysqli, 'taken@example.test') === false, '125: an address with a login is refused (same answer: no oracle)');
$ok(portalEmailClaimable($mysqli, 'mine@example.test', 9001) === true, '125: editing a contact does not collide with itself');

// ---- IT-DS-126 / 175 / 122 / 44 / 121 / 120 / 118 / 119 / 127 / 117 / 45 / 130 source wiring
$s = $src('client/post.php'); $i = strpos($s, "isset(\$_GET['client_serve_contract_doc'])");
$ok($i !== false && strpos($s, '$session_contact_primary == 0 && !$session_contact_is_technical_contact', $i) - $i < 400 && strpos($s, 'contract_archived_at IS NULL', $i) !== false, '126: contract document download has the role gate and the archived filter');
$ok($has('client/post.php', 'mysqli_real_escape_string($mysqli, (string) $task_name)') || $has('client/post.php', '$note_text = mysqli_real_escape_string($mysqli, mb_strcut('), '175: notification text is SQL-escaped, not only HTML-escaped');   // IT-RT15: now built from the raw name as one escaped $note_text
$ok($has('client/login_reset.php', "http_build_query(['email'") && $has('client/login_reset.php', 'secPasswordPolicyError($reset_password') && $has('client/login_reset.php', "rivetRateLimit('portal_reset:acct:'"), '122/44/121: reset link encoded, password policy enforced, request throttled');
$ok($has('client/login_microsoft.php', "'response_mode' => 'query'") && !$has('client/login_microsoft.php', "'form_post'"), '120: Entra callback returns by query string (Lax session cookie is sent)');
$ok($has('client/includes/check_login.php', 'secSessionEnforce($mysqli)') && $has('client/includes/check_login.php', 'cl.client_archived_at IS NULL') && $has('client/post.php', 'secSessionsOnPasswordChange'), '118/119: portal sessions are enforced, tied to a live contact, revoked on password change');
require_once $root . '/client/includes/portal_sse_filter.php';
$ok(portalSseEventIsVisible('{"type":"reply","reply_type":"Client"}') && portalSseEventIsVisible('{"type":"status","status_id":3}') && !portalSseEventIsVisible('{"type":"reply","reply_type":"Internal","by":"Ann"}') && !portalSseEventIsVisible('garbage') && $has('client/includes/sse_portal_stream.php', 'portalSseEventIsVisible((string) $message->payload)'), '127: portal SSE drops internal-note events');
$ok($has('client/allowance.php', 'AND ticket_client_id = " . intval($session_client_id)'), '117: allowance lists only this department\'s tickets');
$ok($has('client/training_manage.php', 'Csv::send(') && !$has('client/training_manage.php', 'fputcsv'), '45: training export uses the RFC-quoting writer');
$ok(!$has('cron/training_kiosk_cron.php', 'sys_get_temp_dir()') && $has('cron/training_kiosk_cron.php', 'uploads/cron_state'), '130: kiosk cron lock and stamp are not in /tmp');
// 45 behaviour: the shared writer keeps a value with \" in one cell
require_once $root . '/src/Training/Core/Csv.php';
$tmp = tempnam(sys_get_temp_dir(), 'csv'); 
$code = '<?php require ' . var_export($root . '/src/Training/Core/Csv.php', true) . '; \ITFlow\Training\Core\Csv::send("t.csv", ["a","b"], [["x\\\\\\"=cmd()", "ok"]]);';
file_put_contents($tmp, $code); $out = (string) shell_exec('php ' . escapeshellarg($tmp)); @unlink($tmp);
$rows = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", substr($out, 3)))));
$ok(count($rows) === 2 && count($rows[1]) === 2 && $rows[1][1] === 'ok', '45: a cell containing a backslash and a quote does not break out into a new cell');

// ---- IT-DS-129
$q("INSERT INTO user_roles SET role_id = 9000, role_name = 'T', role_is_admin = 0"); $q("INSERT INTO user_roles SET role_id = 9001, role_name = 'A', role_is_admin = 1");
$q("INSERT INTO users SET user_id = 9010, user_name = 'R', user_email = 'r@example.test', user_password = 'x', user_type = 1, user_role_id = 9000"); $q("INSERT INTO user_client_permissions SET user_id = 9010, client_id = 5");
$q("INSERT INTO users SET user_id = 9011, user_name = 'F', user_email = 'f@example.test', user_password = 'x', user_type = 1, user_role_id = 9000");
$q("INSERT INTO users SET user_id = 9012, user_name = 'Ad', user_email = 'ad@example.test', user_password = 'x', user_type = 1, user_role_id = 9001"); $q("INSERT INTO user_client_permissions SET user_id = 9012, client_id = 5");
$ok(cronScheduleOwnerIsDepartmentRestricted($mysqli, 9010) === true && cronScheduleOwnerIsDepartmentRestricted($mysqli, 9011) === false && cronScheduleOwnerIsDepartmentRestricted($mysqli, 9012) === false, '129: department-restricted non-admin owner is detected; unrestricted and admin owners are not');
$ok($has('cron/report_scheduler.php', 'cronScheduleOwnerIsDepartmentRestricted($mysqli, $owner_id)'), '129: scheduler skips restricted owners for the company-wide summary');

// ---- IT-DS-27 / 47 / 10
$ok(mailDomainIsFreeProvider('GMAIL.com') && mailDomainIsFreeProvider('outlook.com') && !mailDomainIsFreeProvider('acme.example'), '27: free-mail providers recognised');
$allow = [['client_id' => 7, 'domain' => 'Acme.example']];
$ok(mailDomainRoutingAllowed(null, 7, 'acme.example', []) === false, '27: a domain merely listed on a department is NOT consent (empty allow-list)');
$ok(mailDomainRoutingAllowed(null, 7, 'acme.example', $allow) === true && mailDomainRoutingAllowed(null, 8, 'acme.example', $allow) === false, '27: only the admin-listed department/domain pair routes');
$ok(mailDomainRoutingAllowed(null, 7, 'gmail.com', [['client_id' => 7, 'domain' => 'gmail.com']]) === false, '27: a free-mail provider never routes, even if listed');
$ok($has('cron/ticket_email_parser.php', 'mailDomainRoutingAllowed($mysqli, intval($rowd[\'domain_client_id\'])') && $has('cron/ticket_email_parser.php', 'mailDomainRoutingAllowed($mysqli, intval($domain_row[\'domain_client_id\'])'), '27: both the new-contact step and the fuzzy-thread step use it');
$ok(mailAddressesMatchExactly('John@Example.com', 'john@example.com') && !mailAddressesMatchExactly('john@exämple.com', 'john@example.com') && !mailAddressesMatchExactly('', ''), '47: exact match ignores ASCII case only');
$q("DELETE FROM contacts WHERE contact_id IN (9020, 9021)");
$q("INSERT INTO contacts SET contact_id = 9020, contact_name = 'Accent', contact_email = 'jose@exämple.test', contact_client_id = 9001");
$q("INSERT INTO contacts SET contact_id = 9021, contact_name = 'Plain', contact_email = 'jose@example.test', contact_client_id = 9001");
$r = $q("SELECT * FROM contacts WHERE contact_email = 'jose@example.test' AND contact_id IN (9020, 9021) ORDER BY contact_id");
$pick = mailPickExactContact($r, 'jose@example.test');
$ok($pick !== null && (int) $pick['contact_id'] === 9021, '47: SQL folds accents but the exact contact is picked');
$r = $q("SELECT * FROM contacts WHERE contact_id = 9020"); 
$ok(mailPickExactContact($r, 'jose@example.test') === null, '47: an accent-folded lookalike alone is not a known contact');
$ok(mailPlainText("O'Brien <b>x</b> ") === "O'Brien x" && strpos(mailPlainText("a\\b"), '\\') !== false, "10: intake keeps O'Brien unescaped (sinks escape once)");
$ok(!$has('cron/ticket_email_parser.php', '$subject = sanitizeInput($norm') && $has('cron/ticket_email_parser.php', 'mailPlainText((string) $norm[\'subject\'])'), '10: parser intake no longer pre-escapes subject/from');

// ---- IT-DS-103 / 104 (portal twins)
$qr = portalQrDataUri('otpauth://totp/Portal:a@b.test?secret=JBSWY3DPEHPK3PXP&issuer=Portal');
$ok(strpos($qr, 'data:image/png;base64,') === 0 && strlen($qr) > 200, '103: the QR code is a data: URI drawn in-process');
$ok(!$has('client/profile.php', 'barcode.php?') && $has('client/profile.php', 'portalQrDataUri($mfa_uri)'), '103: the portal profile no longer puts the seed in a barcode.php URL');
// IT-RT3: every handler that asks for the current password is throttled by its OWN call (a count of call sites passed with one removed)
$cp = $src('client/post.php');
$blockOf = function (string $needle) use ($cp): string { $a = strpos($cp, $needle); if ($a === false) { return ''; } $b = strpos($cp, "\nif (isset(\$_POST[", $a + strlen($needle)); return substr($cp, $a, ($b === false ? strlen($cp) : $b) - $a); };
foreach (['edit_profile' => 'password change', 'enable_portal_mfa' => '2FA enrolment', 'disable_portal_mfa' => '2FA disable'] as $h => $what) {
    $ok(substr_count($blockOf("if (isset(\$_POST['$h']))"), 'portalReauthAllowed((int) $session_user_id)') === 1, "104: portal $what ($h) is throttled by its own portalReauthAllowed() call");
}
$ok(substr_count($cp, 'portalReauthAllowed((int) $session_user_id)') === 3, '104: exactly the three password-confirming portal handlers are throttled');
$ok($has('client/post.php', 'TokenAuth6238::verify($mfa_seed, $mfa_code)') && $has('client/profile.php', 'name="mfa_code"'), '104: turning portal 2FA off needs a current authenticator code as well as the password');

foreach (['service_catalog_requests', 'contacts', 'users', 'user_client_permissions', 'user_roles'] as $t) { $col = ['service_catalog_requests' => 'request_id', 'contacts' => 'contact_id', 'users' => 'user_id', 'user_client_permissions' => 'user_id', 'user_roles' => 'role_id'][$t]; $q("DELETE FROM $t WHERE $col >= 9000"); }
echo $fails ? "\nFAILED: $fails\n" : "\nOK\n";
exit($fails ? 1 : 0);
