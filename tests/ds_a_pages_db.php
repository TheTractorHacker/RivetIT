<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/*
 * Deep-scan batch A regressions that need a database: IT-DS-18 21 85 104 134 and the department-scope helpers.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=<scratch db> RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds_a_pages_db.php
 * Schema-only scratch database (db.sql); inserts fictional rows only.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') { fwrite(STDERR, "set RIVETIT_TEST_DB=1\n"); exit(2); }
$dbn = (string) getenv('RIVETIT_TEST_DB_NAME');
if (!preg_match('/scratch/i', $dbn)) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
$root = dirname(__DIR__);
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $dbn);
if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
$mysqli->query("SET SESSION sql_mode = ''");
$q = fn (string $sql) => $mysqli->query($sql);
$one = fn (string $sql) => ($r = $mysqli->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

// the real clientAccessScopeSql() from functions.php (functions.php itself needs the whole app bootstrap)
$fsrc = (string) file_get_contents("$root/functions.php");
preg_match('/function clientAccessScopeSql\(string \$column\): string \{.*?\n\}\n/s', $fsrc, $m);
eval($m[0]);

require_once "$root/includes/service_link_scope.php";
require_once "$root/includes/kb_search_scope.php";
require_once "$root/includes/modal_client_guard.php";
require_once "$root/includes/shared_item_views.php";
require_once "$root/includes/reauth_throttle.php";
require_once "$root/includes/ticket_outtake_gate.php";

foreach (['contacts', 'assets', 'shared_items', 'audit_events', 'user_client_permissions', 'ticket_outtake_forms', 'ticket_worksheets', 'ticket_statuses'] as $t) { $q("DELETE FROM $t"); }

// ---- IT-DS-21: service links keep only same-department (or company-wide) records
$q("INSERT INTO contacts SET contact_id = 101, contact_name = 'A1', contact_client_id = 1");
$q("INSERT INTO contacts SET contact_id = 102, contact_name = 'B1', contact_client_id = 2");
$q("INSERT INTO assets SET asset_id = 201, asset_name = 'a-pc', asset_client_id = 1, asset_type = 'Desktop'");
$q("INSERT INTO assets SET asset_id = 202, asset_name = 'b-pc', asset_client_id = 2, asset_type = 'Desktop'");
$q("INSERT INTO assets SET asset_id = 203, asset_name = 'shared', asset_client_id = 0, asset_type = 'Desktop'");
$ids = serviceLinkIdsInDepartment($mysqli, 'contacts', ['101', '102', 'x', '-5', '101'], 1);
$ok($ids === [101], 'IT-DS-21 a foreign contact id is dropped, duplicates collapsed');
$ids = serviceLinkIdsInDepartment($mysqli, 'assets', ['201', '202', '203'], 1);
sort($ids);
$ok($ids === [201, 203], 'IT-DS-21 foreign asset dropped, company-wide asset kept');
$ok(serviceLinkIdsInDepartment($mysqli, 'assets', 'not-an-array', 1) === [] && serviceLinkIdsInDepartment($mysqli, 'users', ['1'], 1) === [], 'IT-DS-21 non-array / unknown type yields nothing');

// ---- IT-DS-21: modal department rule = enforceClientAccess
$q("INSERT INTO user_client_permissions SET user_id = 9, client_id = 1");
$ok(modalClientAccessAllowed($mysqli, 9, false, 1) === true, 'IT-DS-21 restricted agent may open own department');
$ok(modalClientAccessAllowed($mysqli, 9, false, 2) === false, 'IT-DS-21 restricted agent may not open another department');
$ok(modalClientAccessAllowed($mysqli, 9, false, 0) === true && modalClientAccessAllowed($mysqli, 9, true, 2) === true, 'IT-DS-21 department 0 and admins are allowed');
$ok(modalClientAccessAllowed($mysqli, 10, false, 2) === true, 'IT-DS-21 an unrestricted agent (no rows) may open any department');
$ok(modalIsAgentPopup('/agent/modals/service/service_add.php') && !modalIsAgentPopup('/admin/modals/x.php'), 'IT-DS-21 modal guard applies to agent pop-ups only');

// ---- IT-DS-18: KB scope + literal wildcards
$GLOBALS['session_is_admin'] = 0; $GLOBALS['client_access_string'] = '1,3';
$sc = kbArticleScopeSql();
$ok($sc === ' AND (kb_articles.kb_article_client_id = 0 OR kb_articles.kb_article_client_id IN (1,3))', 'IT-DS-18 restricted agent gets a department clause');
$GLOBALS['session_is_admin'] = 1;
$ok(kbArticleScopeSql() === '', 'IT-DS-18 admin is unscoped');
$term = kbLikeTerm($mysqli, '%');
$ok($one("SELECT 'secret body' LIKE '%$term%'") == 0, 'IT-DS-18 a lone % is a literal, not a match-everything wildcard');
$term = kbLikeTerm($mysqli, 'sec_et');
$ok($one("SELECT 'secret body' LIKE '%$term%'") == 0 && $one("SELECT 'sec_et body' LIKE '%$term%'") == 1, 'IT-DS-18 _ matches only a literal underscore');
$term = kbLikeTerm($mysqli, "it's <b>x</b>");
$ok($one("SELECT 'it\\'s x' LIKE '%$term%'") == 1, 'IT-DS-18 quotes are SQL-safe, tags stripped');

// ---- IT-DS-134: a view-limited share cannot be claimed twice, even in parallel
$q("INSERT INTO shared_items SET item_id = 1, item_active = 1, item_key = 'k1', item_type = 'Document', item_related_id = 1, item_views = 0, item_view_limit = 1, item_expire_at = NULL, item_client_id = 1");
$ok(sharedItemClaimView($mysqli, 1) === true && sharedItemClaimView($mysqli, 1) === false, 'IT-DS-134 view limit 1: second claim is refused');
$ok((int) $one('SELECT item_views FROM shared_items WHERE item_id = 1') === 1, 'IT-DS-134 the counter equals the views granted');
$q("INSERT INTO shared_items SET item_id = 2, item_active = 1, item_key = 'k2', item_type = 'Document', item_related_id = 1, item_views = 0, item_view_limit = 0, item_expire_at = NULL, item_client_id = 1");
$ok(sharedItemClaimView($mysqli, 2) && sharedItemClaimView($mysqli, 2), 'IT-DS-134 limit 0 is unlimited');
$q("INSERT INTO shared_items SET item_id = 3, item_active = 1, item_key = 'k3', item_type = 'Document', item_related_id = 1, item_views = 0, item_view_limit = 5, item_expire_at = NOW() - INTERVAL 1 HOUR, item_client_id = 1");
$q("INSERT INTO shared_items SET item_id = 4, item_active = 0, item_key = 'k4', item_type = 'Document', item_related_id = 1, item_views = 0, item_view_limit = 5, item_expire_at = NULL, item_client_id = 1");
$ok(!sharedItemClaimView($mysqli, 3) && !sharedItemClaimView($mysqli, 4), 'IT-DS-134 expired or inactive shares cannot be claimed');
// parallel: 8 processes race for a limit-3 share
$q("INSERT INTO shared_items SET item_id = 5, item_active = 1, item_key = 'k5', item_type = 'Document', item_related_id = 1, item_views = 0, item_view_limit = 3, item_expire_at = NULL, item_client_id = 1");
$worker = sys_get_temp_dir() . '/ds_a_claim_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($worker, "<?php mysqli_report(MYSQLI_REPORT_OFF); \$m = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME')); require " . var_export("$root/includes/shared_item_views.php", true) . "; while (time() < (int) getenv('GO_AT')) { usleep(1000); } echo sharedItemClaimView(\$m, 5) ? '1' : '0';");
$procs = []; $goAt = time() + 2;
for ($i = 0; $i < 8; $i++) {
    $procs[] = proc_open([PHP_BINARY, $worker], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pp, null, array_merge(getenv(), ['GO_AT' => (string) $goAt]));
    $pipes[] = $pp;
}
$granted = 0; foreach ($procs as $i => $pr) { $granted += (int) stream_get_contents($pipes[$i][1]); proc_close($pr); }
@unlink($worker);
$ok($granted === 3 && (int) $one('SELECT item_views FROM shared_items WHERE item_id = 5') === 3, "IT-DS-134 8 parallel claims on a limit-3 share grant exactly 3 (granted $granted)");

// ---- IT-DS-104: wrong current passwords lock the check
$hash = password_hash('correct horse 42', PASSWORD_DEFAULT);
// reauthRecordFailure() goes through AuditService (needs the app): the DB-only harness records the failure rows directly
$q("DELETE FROM audit_events");
$ok(reauthFailureCount($mysqli, 7) === 0, 'IT-DS-104 no failures recorded yet');
for ($i = 0; $i < 5; $i++) { $q("INSERT INTO audit_events SET event_type = 'auth.reauth_failed', actor_user_id = 7, entity_type = 'user', entity_id = '7', action = 'failed', created_at = NOW()"); }
$ok(reauthIsLocked($mysqli, 7), 'IT-DS-104 five failures lock the account');
$ok(reauthCheckPassword($mysqli, 7, $hash, 'correct horse 42', 'test') === 'locked', 'IT-DS-104 even the right password is refused while locked');
$ok(!reauthIsLocked($mysqli, 8) && reauthCheckPassword($mysqli, 8, $hash, 'correct horse 42', 'test') === 'ok', 'IT-DS-104 another user is unaffected; the right password passes');
$q("UPDATE audit_events SET created_at = NOW() - INTERVAL 1 HOUR");
$ok(!reauthIsLocked($mysqli, 7), 'IT-DS-104 the lock expires after the window');

// ---- IT-DS-85: outtake gate + status validation
$q("INSERT INTO ticket_statuses SET ticket_status_id = 1, ticket_status_name = 'New', ticket_status_color = 'x', ticket_status_active = 1");
$q("INSERT INTO ticket_statuses SET ticket_status_id = 2, ticket_status_name = 'Old', ticket_status_color = 'x', ticket_status_active = 0");
$ok(ticketStatusIdIsActive($mysqli, 1) && !ticketStatusIdIsActive($mysqli, 2) && !ticketStatusIdIsActive($mysqli, 999) && !ticketStatusIdIsActive($mysqli, 0), 'IT-DS-85 only existing active statuses are accepted');
$ok(ticketOuttakeBlockReason($mysqli, 50) === null, 'IT-DS-85 a ticket with no outtake form can be resolved');
$q("INSERT INTO ticket_outtake_forms SET outtake_ticket_id = 50, outtake_signed_at = NULL");
$ok(ticketOuttakeBlockReason($mysqli, 50) !== null, 'IT-DS-85 an unsigned outtake form blocks resolving');
$q("UPDATE ticket_outtake_forms SET outtake_signed_at = NOW() WHERE outtake_ticket_id = 50");
$ok(ticketOuttakeBlockReason($mysqli, 50) === null, 'IT-DS-85 a signed form releases it');
$q("INSERT INTO ticket_worksheets SET worksheet_ticket_id = 51, worksheet_is_outtake = 1, worksheet_completed_at = NULL");
$ok(ticketOuttakeBlockReason($mysqli, 51) !== null, 'IT-DS-85 an unfinalized outtake worksheet blocks resolving');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
