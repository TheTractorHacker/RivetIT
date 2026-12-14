<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * Deep-scan batch A regressions (agent pages, guest, kiosk) that need no database:
 * IT-DS-3 4 19 20 21 23 40 42 43 56 85 89 90 102 103 104 135 166 183 and the static shape of the rest.
 *   php tests/ds_a_pages.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$src = fn (string $p): string => (string) file_get_contents("$root/$p");

// ---- IT-DS-3: no caller of agent/ajax.php may JSON.parse() what jQuery already parsed (ajax.php answers application/json)
$bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    $rel = substr($p, strlen($root) + 1);
    if (!preg_match('/\.(php|js)$/', $p) || preg_match('#^(vendor|node_modules|tests|plugins|\.git)/#', $rel) || str_contains($rel, '/vendor/')) { continue; }
    $c = (string) file_get_contents($p);
    if (!str_contains($c, 'ajax.php') || !str_contains($c, 'JSON.parse(data)')) { continue; }
    foreach (preg_split('/\R/', $c) as $n => $line) {
        if (str_contains($line, 'JSON.parse(data)') && !str_contains($line, 'typeof data')) { $bad[] = "$rel:" . ($n + 1); }
    }
}
$ok($bad === [], 'IT-DS-3 no unguarded JSON.parse(data) in a caller of ajax.php' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
// string-valued responses (password, TOTP) are used as given
foreach (['agent/js/generate_password.js', 'js/credential_show_otp_via_id.js', 'admin/modals/user/user_add.php', 'admin/modals/portal_user/portal_user_edit.php'] as $f) {
    $ok(!str_contains($src($f), 'JSON.parse(data)'), "IT-DS-3 $f does not re-parse a string");
}
// behaviour: generate_password.js with a jQuery that already parsed the body (a JS string)
$js = $src('agent/js/generate_password.js');
$harness = "global.document = { getElementById: (id) => ({ set value(v){ global.__v = v; }, get value(){ return global.__v; } }), addEventListener(){} };\n"
    . "global.jQuery = { get: (url, params, cb) => cb('Correct-Horse-42') };\n" . $js . "\ngeneratePassword('x'); console.log(global.__v);\n";
$tmp = sys_get_temp_dir() . '/ds_a_gp_' . bin2hex(random_bytes(4)) . '.js';
file_put_contents($tmp, $harness);
$out = trim((string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'));
@unlink($tmp);
$ok($out === 'Correct-Horse-42', "IT-DS-3 generatePassword shows the parsed password (got '$out')");
// TOTP with a leading zero survives
$otp = $src('js/credential_show_otp_via_id.js');
$h2 = "const els = {}; global.document = { getElementById: (id) => (els[id] = els[id] || {}) };\nglobal.jQuery = { get: (u, p, cb) => cb('012345') };\n" . $otp . "\nshowOTPViaCredentialID(7); console.log(els['otp_7'].innerText);\n";
file_put_contents($tmp, $h2);
$out = trim((string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'));
@unlink($tmp);
$ok($out === '012345', "IT-DS-3 a TOTP code with a leading zero is shown (got '$out')");

// ---- IT-DS-19: an HTML-fragment handler cannot retype JSON that an earlier handler printed (real HTTP, php -S)
$dir = sys_get_temp_dir() . '/ds_a_ajax_' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents("$dir/t.php", "<?php\nrequire " . var_export("$root/includes/ajax_response.php", true) . ";\nob_start();\nheader('Content-Type: application/json; charset=utf-8');\n"
    . "if (isset(\$_GET['json'])) { echo json_encode(['assets' => [['asset_name' => '<img src=x onerror=alert(1)>']]]); }\n"
    . "if (isset(\$_GET['html'])) { ajaxHtmlResponseHeader(); echo '<p>fragment</p>'; exit; }\n");
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
$get = function (string $q) use ($port): array {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
    $body = (string) @file_get_contents("http://127.0.0.1:$port/t.php?$q", false, $ctx);
    $ct = ''; foreach ($http_response_header ?? [] as $h) { if (stripos($h, 'content-type:') === 0) { $ct = strtolower(trim(substr($h, 13))); } }
    return [$ct, $body, (string) ($http_response_header[0] ?? '')];
};
[$ct, $body, $st] = $get('json=1&html=1');
$ok(str_starts_with($ct, 'application/json'), "IT-DS-19 chained JSON+HTML request stays application/json (got $ct)");
$ok(!str_contains($body, '<img') && str_contains($st, '400'), 'IT-DS-19 chained request is refused without the earlier output');
[$ct, $body] = $get('html=1');
$ok(str_starts_with($ct, 'text/html') && $body === '<p>fragment</p>', 'IT-DS-19 a lone HTML fragment handler still answers text/html');
[$ct, $body] = $get('json=1');
$ok(str_starts_with($ct, 'application/json'), 'IT-DS-19 a lone JSON handler answers application/json');
proc_terminate($proc); proc_close($proc);
array_map('unlink', glob("$dir/*") ?: []); @rmdir($dir);
$aj = $src('agent/ajax.php');
$ok(!preg_match("/header\('Content-Type: text\/html/", $aj), 'IT-DS-19 agent/ajax.php has no direct text/html header() left');
$ok(substr_count($aj, 'ajaxHtmlResponseHeader();') === 3, 'IT-DS-19 the three HTML branches use ajaxHtmlResponseHeader()');
$ok(strpos($aj, 'ajaxHtmlResponseHeader();', (int) strpos($aj, 'comet_client_status')) > strpos($aj, "enforceClientAccess();", (int) strpos($aj, 'comet_client_status')), 'IT-DS-19 comet switches type only after its permission checks');

// ---- IT-DS-4 / 104: MFA enrolment guard
require_once "$root/includes/mfa_enrol_guard.php";
require_once "$root/plugins/totp/totp.php";
$seed = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
$ok(mfaEnrolRefusal('', false, false, false, false) === 'no_pending_seed', 'IT-DS-4 empty pending seed is refused');
$ok(mfaEnrolRefusal('abc', false, false, false, false) === 'no_pending_seed', 'IT-DS-4 malformed seed is refused');
$ok(mfaEnrolRefusal($seed, true, false, true, true) === 'current_factor_required', 'IT-DS-4 an enrolled user needs a current factor');
$ok(mfaEnrolRefusal($seed, false, false, true, false) === 'password_required', 'IT-DS-4 the account password is required');
$ok(mfaEnrolRefusal($seed, false, false, true, true) === null && mfaEnrolRefusal($seed, true, true, true, true) === null, 'IT-DS-4 valid enrolment proceeds');
$ok(TokenAuth6238::verify('', (string) TokenAuth6238::getTokenCode('')) === false, 'IT-DS-4 verify() with an empty seed is false even for the computable code');
$ok(TokenAuth6238::matchStep('', '123456') === null, 'IT-DS-4 matchStep() with an empty seed is null');
$ok(TokenAuth6238::verify($seed, (string) TokenAuth6238::getTokenCode($seed)) === true, 'IT-DS-4 verify() with a real seed still works');
$p = $src('agent/user/post/profile.php');
$e = strpos($p, "isset(\$_POST['enable_mfa'])");
$ok($e !== false && strpos($p, 'mfaEnrolRefusal(', $e) !== false && strpos($p, 'mfaEnrolRefusal(', $e) < strpos($p, 'TokenAuth6238::verify($token', $e), 'IT-DS-4 enable_mfa consults the guard before verifying the code');
$ok(str_contains($src('agent/user/mfa_enforcement.php'), 'if (!empty($session_token))'), 'IT-DS-4 mfa_enforcement.php does not mint a seed for an enrolled user');
foreach (['agent/user/mfa_enforcement.php', 'agent/user/modals/user_mfa_modal.php'] as $f) {
    $ok(str_contains($src($f), 'name="current_password"'), "IT-DS-4 $f asks for the current password");
}
$ok(substr_count($p, 'reauthCheckPassword(') >= 3, 'IT-DS-104 password change, recovery codes and MFA enrolment use the throttled check');

// ---- IT-DS-103: the seed is not in a URL
foreach (['agent/user/mfa_enforcement.php', 'agent/user/modals/user_mfa_modal.php'] as $f) {
    $ok(!str_contains($src($f), 'barcode.php?') && str_contains($src($f), 'qrPngDataUri('), "IT-DS-103 $f renders the QR as a data URI");
}
require_once "$root/includes/qr_data_uri.php";
$uri = qrPngDataUri('otpauth://totp/x:y?secret=ABCDEFGH');
$png = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);
$ok(str_starts_with($uri, 'data:image/png;base64,') && is_string($png) && str_starts_with($png, "\x89PNG"), 'IT-DS-103 qrPngDataUri() returns a PNG data URI');

// ---- IT-DS-23: passkey endpoints enforce the session and need re-authentication
foreach (['passkey_enroll_start', 'passkey_enroll_finish', 'passkey_delete'] as $f) {
    $c = $src("agent/user/$f.php");
    $ok(str_contains($c, 'secSessionEnforce($mysqli)') && str_contains($c, 'security_sessions.php'), "IT-DS-23 $f.php enforces idle/absolute/revocation");
}
$c = $src('agent/user/passkey_enroll_start.php');
$ok(str_contains($c, "REQUEST_METHOD") && str_contains($c, 'csrf_token') && str_contains($c, 'reauthCheckPassword('), 'IT-DS-23 passkey enrolment is POST + CSRF + current password');

// ---- IT-DS-21 / 18 / 20 wiring
$ok(str_contains($src('includes/modal_header.php'), 'modalClientAccessAllowed('), 'IT-DS-21 modal_header.php checks ?client_id centrally');
$ok(substr_count($src('agent/post/service.php'), 'serviceLinkIdsInDepartment(') === 14, 'IT-DS-21 add/edit service filter all 7 link types');
$ok(str_contains($src('agent/modals/asset/asset_interface_add.php'), 'enforceClientAccess($client_id)'), 'IT-DS-21 asset_interface_add checks the asset department');
$k = $src('agent/kb_articles.php');
$ok(str_contains($k, 'enforceClientAccess($filter_client_id)') && str_contains($k, "clientAccessScopeSql('kb_articles.kb_article_client_id')"), 'IT-DS-18 KB list is department scoped');
foreach (['agent/ajax.php', 'agent/global_search.php'] as $f) {
    $ok(str_contains($src($f), 'kbArticleScopeSql(') && str_contains($src($f), 'kbLikeTerm('), "IT-DS-18 $f scopes KB search and escapes LIKE wildcards");
}
foreach (['agent/modals/credential/credential_view.php', 'agent/modals/credential/credential_edit.php'] as $f) {
    $c = $src($f);
    $ok(!str_contains($c, 'decryptCredentialEntry(') && str_contains($c, 'credentialRevealControl('), "IT-DS-20 $f decrypts nothing (values are fetched on demand)");
}
$ok(substr_count($aj, 'vaultPageGateForSession(') === 2, 'IT-DS-20 share link and TOTP endpoint use the vault gate');

// ---- IT-DS-39: project/ticket task writes use the department of the ticket too
$ok(substr_count($aj, 'taskEnforceAccess($mysqli, $task_id)') === 2 && !str_contains($aj, 'COALESCE(tasks.task_project_id, tickets.ticket_project_id) AS pid'), 'IT-DS-39 schedule and kanban handlers use taskEnforceAccess (ticket and project department)');
$ok(str_contains($aj, "getFieldById('tickets', \$ticket_id, 'ticket_client_id')"), 'IT-DS-39 update_ticket_tasks_order checks the ticket department');
// ---- IT-DS-38
$ok(str_contains($aj, "client_name LIKE '%\$name%'\n        \$access_permission_query") && str_contains($aj, "clientAccessScopeSql('contact_client_id')"), 'IT-DS-38 duplicate checks are department scoped');
// ---- IT-DS-85
$ok(str_contains($aj, 'ticketStatusIdIsActive(') && str_contains($aj, 'ticketOuttakeBlockReason('), 'IT-DS-85 kanban validates the status and obeys the outtake gate');

// ---- IT-DS-40: iCal text
require_once "$root/includes/ical_text.php";
$e1 = icalEscape("Printer\rURL:https://evil.example/x");
$ok(!str_contains($e1, "\r") && str_contains($e1, '\n'), 'IT-DS-40 a bare CR becomes an escaped line break, never a raw CR');
$ok(icalEscape("a\r\nb") === 'a\nb' && icalEscape("a;b,c\\d") === 'a\;b\,c\\\\d', 'IT-DS-40 CRLF normalised; ; , \\ escaped');
$ok(icalEscape("notes\nhttps://x") === 'notes\nhttps://x', 'IT-DS-40 a real line break becomes one \n (no double escaping)');
$folded = icalFold('DESCRIPTION:' . str_repeat('é', 80));
$parts = explode("\r\n ", rtrim($folded, "\r\n"));
$allValid = true; foreach ($parts as $part) { if (!mb_check_encoding($part, 'UTF-8') || strlen($part) > 75) { $allValid = false; } }
$ok(count($parts) > 1 && $allValid && str_replace("\r\n ", '', rtrim($folded, "\r\n")) === 'DESCRIPTION:' . str_repeat('é', 80), 'IT-DS-40 folding is UTF-8 safe, lossless, <= 75 octets');
$cf = $src('agent/calendar_feed.php');
$ok(!str_contains($cf, "'\\n' : ''") && substr_count($cf, '"\\n" : \'\'') === 2, 'IT-DS-40 descriptions no longer pre-append a literal backslash-n');

// ---- IT-DS-42
$rd = $src('agent/rmm_dashboard.php');
preg_match_all('/json_encode\(\$\w+(, [^)]*)?\)/', $rd, $m);
$allHex = $m[0] !== []; foreach ($m[0] as $call) { if (!str_contains($call, 'JSON_HEX_TAG')) { $allHex = false; } }
$ok($allHex, 'IT-DS-42 every inline json_encode on the RMM dashboard uses JSON_HEX_TAG');
$enc = json_encode(['PC<!--<script>'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$ok(!str_contains($enc, '<') && json_decode($enc, true) === ['PC<!--<script>'], 'IT-DS-42 the hostname payload cannot open a script-data escape');
// ---- IT-DS-43 / 56 / 90 / 135 / 89 / 102
$ok(!str_contains($src('agent/rmm_scripts.php'), "mysqli_real_escape_string(\$mysqli, \$name)"), 'IT-DS-43 rmm_scripts does not escape name twice');
$ok(!str_contains($src('guest/guest_post.php'), 'applyCsatRating($mysqli, $ticket_id, $rating, $comment,'), 'IT-DS-56 guest CSAT passes the un-escaped comment');
foreach (['file/file_move', 'file/file_bulk_move', 'document/document_move', 'document/document_bulk_move', 'credential/credential_move', 'credential/credential_bulk_move'] as $f) {
    $ok(!str_contains($src("agent/modals/$f.php"), "nullable_htmlentities(\$folder['folder_name'])"), "IT-DS-90 $f escapes the folder name once");
}
$ok(str_contains($src('guest/guest_view_ticket.php'), "ticket_reply_type IN ('Public', 'Client')"), 'IT-DS-135 guest ticket view shows only Public/Client replies');
$ok(str_contains($src('agent/kb_article_upload.php'), "enforceUserPermission('module_kb', 2)") && str_contains($src('agent/kb_article_upload.php'), 'validateCSRFToken('), 'IT-DS-89 KB upload needs write level and a CSRF token');
$r = $src('agent/user/api_token_revoke.php');
$ok(!str_contains($r, 'require_once "includes/inc_all_user.php"') && str_contains($r, 'ob_end_clean();'), 'IT-DS-102 api_token_revoke.php no longer prints the page shell');
$ok(str_contains($src('agent/user/post/profile.php'), 'userFormError($mysqli, $name, $email, (int) $session_user_id)'), 'IT-DS-166 self-service email change is validated and unique');
$ok(str_contains($src('agent/ticket.php'), "GET_LOCK('\$ii_lock_name', 5)"), 'IT-DS-183 initial issue reply is created under a lock');
$ok(str_contains($src('guest/guest_view_item.php'), 'sharedItemClaimView(') && !str_contains($src('guest/guest_view_item.php'), '$new_item_views'), 'IT-DS-134 share view limit is claimed atomically');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
