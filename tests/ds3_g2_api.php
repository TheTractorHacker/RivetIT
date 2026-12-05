<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * Review batch G2 API items (IR10 me password keeps own token, IR20 task toggle, IR21 time worked, IR22 outtake gate, IR23 signed worksheets, IR24 approvals level), over REAL HTTP against
 * a `php -S` instance and real API tokens, on a SCRATCH database that holds the fully migrated schema.
 *
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=scratch_x RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds3_g2_api.php
 *
 * config.php in the repo root must point at the SAME scratch database (scripts/setup_cli.php --config-only); the test refuses to run
 * otherwise, so it can never touch a live database. It wipes and reseeds its own rows, and starts/stops its own server.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
$root = dirname(__DIR__);
$cfg = @file_get_contents("$root/config.php");
if (!$cfg || !preg_match('/\$database\s*=\s*[\'"]' . preg_quote(getenv('RIVETIT_TEST_DB_NAME'), '/') . '[\'"]/', $cfg)) {
    fwrite(STDERR, "Refusing: config.php must point at the same scratch database\n"); exit(2);
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
date_default_timezone_set('UTC');
$db->query("SET SESSION sql_mode=''");
$q = fn(string $sql) => $db->query($sql);
$one = fn(string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };

// ------------------------------------------------------------------ seed (own rows; wipes the tables it touches in the scratch DB)
foreach (['api_tokens', 'logs', 'audit_events', 'ticket_replies', 'tickets', 'ticket_outtake_forms', 'ticket_worksheet_responses', 'ticket_worksheets', 'task_approvals', 'tasks',
          'workflow_run_tasks', 'workflow_runs', 'contacts', 'user_client_permissions', 'user_role_permissions', 'modules', 'users', 'user_roles', 'ticket_statuses', 'clients'] as $t) { $q("DELETE FROM $t"); }
$q("UPDATE settings SET config_ticket_prefix='T', config_ticket_next_number=1000 WHERE company_id=1");
foreach ([[1, 'New'], [2, 'Open'], [4, 'Resolved'], [5, 'Closed'], [9, 'Completed']] as [$id, $n]) {
    $q("INSERT INTO ticket_statuses SET ticket_status_id=$id, ticket_status_name='$n', ticket_status_color='#000', ticket_status_active=1, ticket_status_closes_ticket=" . ($n === 'Completed' ? 1 : 0));
}
$q("INSERT INTO clients SET client_id=1, client_name='Dept A'");
foreach (['module_support' => 1, 'module_client' => 2] as $m => $id) { $q("INSERT INTO modules SET module_id=$id, module_name='$m'"); }
foreach ([[2, 'Tech', 0], [4, 'Viewer', 0]] as [$id, $n, $adm]) { $q("INSERT INTO user_roles SET role_id=$id, role_name='$n', role_is_admin=$adm, role_type=1"); }
foreach ([[2, 1, 3], [2, 2, 3], [4, 1, 3], [4, 2, 1]] as [$r, $m, $l]) { $q("INSERT INTO user_role_permissions SET user_role_id=$r, module_id=$m, user_role_permission_level=$l"); }
$OLD = 'Old-Passw0rd-Tech-2026'; $NEW = 'New-Str0ng-Passw0rd-Zq-2026';
$q("INSERT INTO users SET user_id=10, user_name='Tech Ten', user_email='t10@example.test', user_password='" . $db->real_escape_string(password_hash($OLD, PASSWORD_DEFAULT)) . "', user_type=1, user_status=1, user_role_id=2");
$q("INSERT INTO users SET user_id=14, user_name='Viewer', user_email='v14@example.test', user_password='x', user_type=1, user_status=1, user_role_id=4");
$q("INSERT INTO contacts SET contact_id=100, contact_name='Pat Employee', contact_email='pat@example.test', contact_client_id=1, contact_primary=1");
$tokens = [];
foreach (['tech' => 10, 'tech_other_device' => 10, 'viewer' => 14] as $name => $uid) {
    $tokens[$name] = bin2hex(random_bytes(20));
    $q("INSERT INTO api_tokens SET token_user_id=$uid, token_hash='" . hash('sha256', $tokens[$name]) . "', token_created_at=NOW(), token_last_used_at=NOW()");
}
$q("INSERT INTO tickets SET ticket_id=500, ticket_prefix='T', ticket_number=500, ticket_subject='s', ticket_details='d', ticket_status=2, ticket_client_id=1, ticket_contact_id=100, ticket_created_by=10");

// ------------------------------------------------------------------ server
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int) explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$logf = sys_get_temp_dir() . "/mobile_api_server_$port.log";
$proc = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=1M', '-d', 'post_max_size=3M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$logf",
    '-S', "127.0.0.1:$port", "$root/tests/mobile_api_router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logf, 'a'], 2 => ['file', $logf, 'a']], $pipes, $root, array_merge(getenv(), rivetitTestRedisEnv()));   // RR2-3: explicit env, never the live Redis
register_shutdown_function(function () use ($proc) { if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); } });
for ($i = 0; $i < 50; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }
$base = "http://127.0.0.1:$port";

/** @return array{0:int,1:array,2:mixed,3:string} status, lowercased headers, decoded JSON (or null), raw body */
function http(string $method, string $path, ?string $token, $body = null, array $headers = []): array {
    global $base;
    $ch = curl_init($base . $path);
    $h = $headers;
    if ($token) $h[] = "Authorization: Bearer $token";
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60]);
    if ($body !== null) {
        if (is_array($body) && !isset($body['__multipart'])) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
        elseif (is_array($body)) { unset($body['__multipart']); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        else { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $head = substr((string) $raw, 0, $hs); $content = substr((string) $raw, $hs);
    $hdrs = [];
    foreach (explode("\r\n", $head) as $line) { if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $hdrs[strtolower(trim($k))][] = trim($v); } }
    return [$code, $hdrs, json_decode($content, true), $content];
}
$T = $tokens;
$tokOk = fn(string $name) => (int) $one("SELECT COUNT(*) FROM api_tokens WHERE token_hash='" . hash('sha256', $T[$name]) . "'");

// ------------------------------------------------------------------ IR21: time worked
$cnt = fn() => (int) $one("SELECT COUNT(*) FROM ticket_replies WHERE ticket_reply_ticket_id=500");
$n0 = $cnt();
foreach (['-100:00:00', '838:59:59', '24:00:00', '99:00', '1.5', 'abc', '12:61:00', '-0:30'] as $bad) {
    [$c1] = http('POST', '/api/v1/tickets/500/time', $T['tech'], ['time_worked' => $bad]);
    [$c2] = http('POST', '/api/v1/tickets/500/reply', $T['tech'], ['reply' => 'x', 'time_worked' => $bad]);
    $ok($c1 === 400 && $c2 === 400, "IR21: time_worked '$bad' -> 400 on /time and /reply ($c1/$c2)");
}
$ok($cnt() === $n0, 'IR21: nothing was stored for any refused value');
foreach (['01:30:00' => '01:30:00', '1:30' => '01:30:00', '00:15' => '00:15:00', '23:59:59' => '23:59:59', '00:00:00' => '00:00:00'] as $in => $out) {
    [$c1] = http('POST', '/api/v1/tickets/500/time', $T['tech'], ['time_worked' => $in]);
    $stored = $one("SELECT ticket_reply_time_worked FROM ticket_replies WHERE ticket_reply_ticket_id=500 ORDER BY ticket_reply_id DESC LIMIT 1");
    $ok($c1 === 201 && $stored === $out, "IR21: '$in' accepted on /time and stored as $out ($c1, $stored)");
}
[$c] = http('POST', '/api/v1/tickets/500/reply', $T['tech'], ['reply' => 'with time', 'time_worked' => '00:45:00']);
$ok($c === 201 && $one("SELECT ticket_reply_time_worked FROM ticket_replies WHERE ticket_reply = 'with time'") === '00:45:00', 'IR21: /reply with HH:MM:SS still works');
[$c] = http('POST', '/api/v1/tickets/500/reply', $T['tech'], ['reply' => 'no time']);
$ok($c === 201 && $one("SELECT ticket_reply_time_worked FROM ticket_replies WHERE ticket_reply = 'no time'") === null, 'IR21: /reply without time_worked still stores NULL');

// ------------------------------------------------------------------ IR22: outtake gate on the API close / resolve paths
$q("INSERT INTO ticket_outtake_forms SET outtake_ticket_id=500");   // unsigned
foreach ([[5, 'Closed'], [4, 'Resolved'], [9, 'counts-as-closed']] as [$sid, $label]) {
    [$c] = http('POST', '/api/v1/tickets/500/status', $T['tech'], ['status_id' => $sid]);
    $st = $db->query("SELECT ticket_status, ticket_closed_at FROM tickets WHERE ticket_id=500")->fetch_assoc();
    $ok($c === 409 && (int) $st['ticket_status'] === 2 && $st['ticket_closed_at'] === null, "IR22: POST /status $label with an unsigned outtake -> 409, ticket untouched ($c)");
}
$nr = $cnt();
[$c] = http('POST', '/api/v1/tickets/500/reply', $T['tech'], ['reply' => 'closing', 'status_id' => 5]);
$st = $db->query("SELECT ticket_status, ticket_closed_at FROM tickets WHERE ticket_id=500")->fetch_assoc();
$ok($c === 409 && $cnt() === $nr && $st['ticket_closed_at'] === null, "IR22: a reply with a closing status_id with an unsigned outtake -> 409, nothing saved ($c)");
[$c] = http('POST', '/api/v1/tickets/500/reply', $T['tech'], ['reply' => 'just a note', 'status_id' => 1]);
$ok($c === 201, 'IR22: a reply with a non-closing status still works');
$q("UPDATE ticket_outtake_forms SET outtake_signed_at=NOW() WHERE outtake_ticket_id=500");
[$c] = http('POST', '/api/v1/tickets/500/status', $T['tech'], ['status_id' => 9]);
$ok($c === 200 && $one("SELECT ticket_closed_at FROM tickets WHERE ticket_id=500") !== null, "IR22: once the outtake is signed the close goes through ($c)");

// ------------------------------------------------------------------ IR20: API task toggle respects a pending / declined approval
$q("INSERT INTO tasks SET task_id=900, task_name='needs sign-off', task_ticket_id=500, task_progress=0");
$q("INSERT INTO task_approvals SET approval_task_id=900, approval_status='pending'");
[$c, , $j] = http('POST', '/api/v1/tasks/900/toggle', $T['tech']);
$ok($c === 409 && $one("SELECT task_completed_at FROM tasks WHERE task_id=900") === null, "IR20: toggle on a task with a pending approval -> 409, not completed ($c)");
[$c] = http('PATCH', '/api/v1/tasks/900', $T['tech'], ['status' => 'Done']);
$ok($c === 409 && $one("SELECT task_completed_at FROM tasks WHERE task_id=900") === null, "IR20: PATCH status Done likewise ($c)");
$q("UPDATE task_approvals SET approval_status='declined' WHERE approval_task_id=900");
[$c] = http('POST', '/api/v1/tasks/900/toggle', $T['tech']); $ok($c === 409, "IR20: a declined approval blocks too ($c)");
$q("UPDATE task_approvals SET approval_status='approved' WHERE approval_task_id=900");
[$c] = http('POST', '/api/v1/tasks/900/toggle', $T['tech']);
$ok($c === 200 && $one("SELECT task_completed_at FROM tasks WHERE task_id=900") !== null, "IR20: once approved the toggle completes it ($c)");

// ------------------------------------------------------------------ IR23: a signed worksheet is read-only through the API
$q("INSERT INTO ticket_worksheets SET worksheet_id=700, worksheet_ticket_id=500, worksheet_template_id=1, worksheet_is_outtake=0, worksheet_sign_token='t700', worksheet_created_by=10");
$q("INSERT INTO ticket_worksheets SET worksheet_id=701, worksheet_ticket_id=500, worksheet_template_id=1, worksheet_is_outtake=0, worksheet_sign_token='t701', worksheet_created_by=10, worksheet_signed_name='Customer', worksheet_signed_at=NOW()");
[$c] = http('POST', '/api/v1/worksheets/701/responses', $T['tech'], ['responses' => [['field_id' => 1, 'value' => 'rewritten']]]);
$ok($c === 409 && (int) $one("SELECT COUNT(*) FROM ticket_worksheet_responses WHERE response_worksheet_id=701") === 0, "IR23: responses on a signed worksheet -> 409, nothing written ($c)");
[$c] = http('POST', '/api/v1/worksheets/701/sign', $T['tech'], ['signed_name' => 'Someone Else']);
$ok($c === 409 && $one("SELECT worksheet_signed_name FROM ticket_worksheets WHERE worksheet_id=701") === 'Customer', "IR23: re-sign -> 409, the first signature is kept ($c)");
[$c] = http('DELETE', '/api/v1/worksheets/701', $T['tech']);
$ok($c === 409 && (int) $one("SELECT COUNT(*) FROM ticket_worksheets WHERE worksheet_id=701") === 1, "IR23: DELETE a signed worksheet -> 409 ($c)");
[$c] = http('POST', '/api/v1/worksheets/700/responses', $T['tech'], ['responses' => [['field_id' => 1, 'value' => 'ok']]]);
$ok($c === 200, "IR23: an unsigned worksheet still takes responses ($c)");
[$c] = http('POST', '/api/v1/worksheets/700/sign', $T['tech'], ['signed_name' => 'Pat']);
$ok($c === 200 && $one("SELECT worksheet_signed_name FROM ticket_worksheets WHERE worksheet_id=700") === 'Pat', "IR23: ...and can be signed once ($c)");
[$c] = http('DELETE', '/api/v1/worksheets/700', $T['tech']);
$ok($c === 409, "IR23: once signed it can no longer be deleted ($c)");

// ------------------------------------------------------------------ IR24: workflow approvals need Departments level 2 on the API
$q("INSERT INTO workflow_runs SET run_id=1, contact_id=100, type='onboarding', status='in_progress', started_by=1");
$q("INSERT INTO workflow_run_tasks SET run_task_id=4, run_id=1, title='Manager sign-off', instructions='x', status='pending', task_type='approval', assignee_user_id=NULL, sort_order=4, approver_type='user', approver_user_id=14, approval_status='pending', approval_notified_at=NOW()");
$q("INSERT INTO workflow_run_tasks SET run_task_id=5, run_id=1, title='Second sign-off', instructions='x', status='pending', task_type='approval', assignee_user_id=NULL, sort_order=5, approver_type='user', approver_user_id=10, approval_status='pending', approval_notified_at=NOW()");
[$c] = http('POST', '/api/v1/approvals.php', $T['viewer'], ['kind' => 'workflow_task', 'id' => 4, 'decision' => 'approve']);
$ok($c === 403 && $one("SELECT approval_status FROM workflow_run_tasks WHERE run_task_id=4") === 'pending', "IR24: a named approver whose role has read-only Departments cannot decide via the API ($c)");
[$c, , $j] = http('GET', '/api/v1/approvals.php', $T['viewer']);
$ok(!array_filter($j['items'] ?? [], fn($x) => ($x['kind'] ?? '') === 'workflow_task'), 'IR24: ...and the list does not offer it');
[$c] = http('POST', '/api/v1/approvals.php', $T['tech'], ['kind' => 'workflow_task', 'id' => 5, 'decision' => 'approve']);
$ok($c === 200 && $one("SELECT approval_status FROM workflow_run_tasks WHERE run_task_id=5") === 'approved', "IR24: an approver with Departments edit can still decide ($c)");

// ------------------------------------------------------------------ IR10: password change keeps the caller's own token, ends the others
[$c, , $j] = http('PUT', '/api/v1/me', $T['tech'], ['name' => 'Tech Ten', 'email' => 't10@example.test', 'current_password' => $OLD, 'new_password' => $NEW]);
$ok($c === 200 && ($j['ok'] ?? false) === true, "IR10: PUT /me with a new password -> 200 ($c)");
$ok($tokOk('tech') === 1, 'IR10: the token that made the call is NOT revoked (the app is not logged out mid-request)');
$ok($tokOk('tech_other_device') === 0, 'IR10: the other device\'s token is revoked');
[$c] = http('GET', '/api/v1/me', $T['tech']); $ok($c === 200, 'IR10: the same token still works on the next request');

exit($fails ? 1 : 0);
