<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Cross-batch integration checks for the IT-DS merge (A..F). Scratch DB only:
 *   RIVETIT_TEST_DB_NAME=<x_scratch> RIVETIT_TEST_DB_USER=.. RIVETIT_TEST_DB_PASS=.. php tests/integration_ds_all.php
 */
require_once __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$src = fn(string $f): string => (string) file_get_contents("$root/$f");

// --- IT-DS-20: one vault decision for the page gate (batch A) and the reveal guard (batch F) ------------------------------------
require_once "$root/includes/vault_reveal.php";
require_once "$root/includes/security_policy.php";
require_once "$root/includes/vault_page_gate.php";
function notifyUser(...$a) {}   // the cap announcement notifies admins; not under test here
require_once "$root/includes/vault_reveal_guard.php";
$uid = 987001;
$db->query("DELETE FROM audit_events WHERE actor_user_id = $uid");
$now = 1_800_000_000;
$stale = ['vault_stepup_at' => $now - 3600];
$fresh = ['vault_stepup_at' => $now - 10];
$actor = ['id' => $uid, 'name' => 'Scratch', 'is_admin' => false, 'has_password' => true];
dsF_ok(vaultGateDecision($db, $stale, $uid, true, 15, 3, $now) === 'stepup', 'gate decision: lapsed step-up window');
dsF_ok(vaultRevealGuardCore($db, $stale, $actor, 1, 0, 't', false, 15, 3, $now)['reason'] === 'stepup', 'guard core agrees: stepup');
dsF_ok(vaultGateDecision($db, $fresh, $uid, true, 15, 3, $now) === null, 'gate decision: fresh window allowed');
$rec = 0; $count = function () use (&$rec) { $rec++; };
for ($i = 0; $i < 3; $i++) { dsF_ok(vaultRevealGuardCore($db, $fresh, $actor, 5, 0, 't', true, 15, 3, $now, function ($s, $m) use ($db, $uid) {
    $db->query("INSERT INTO audit_events SET event_type = 'vault.credential_revealed', actor_user_id = $uid, created_at = NOW()");
})['allowed'], "guard reveal #" . ($i + 1) . ' allowed'); }
dsF_ok(vaultGateDecision($db, $fresh, $uid, true, 15, 3, $now) === 'rate_limited', 'gate decision: cap reached after 3 counted reveals');
dsF_ok(vaultRevealGuardCore($db, $fresh, $actor, 5, 0, 't', true, 15, 3, $now)['reason'] === 'rate_limited', 'guard core agrees: rate_limited');
dsF_ok(vaultGateDecision($db, $stale, $uid, false, 15, 3, $now) === 'rate_limited', 'SSO account (no local password) skips the step-up on both paths, cap still applies');
$db->query("DELETE FROM audit_events WHERE actor_user_id = $uid");
$aj = $src('agent/ajax.php');
dsF_ok(str_contains($aj, "vaultRevealAllowed(\$mysqli, intval(\$item_id), intval(\$client_id), 'share_link'"), 'share links count one reveal through the guard');
dsF_ok(str_contains($src('includes/vault_reveal_guard.php'), 'vaultGateDecision('), 'guard core calls the shared decision (no second copy of the rules)');

// --- IT-DS-17 / 109: bearer credential revocation ------------------------------------------------------------------------------
require_once "$root/includes/user_credentials_revoke.php";
require_once "$root/includes/portal_api_tokens.php";
$u = 987002;
$db->query("DELETE FROM api_tokens WHERE token_user_id = $u");
$db->query("INSERT INTO api_tokens SET token_user_id = $u, token_hash = '" . str_repeat('a', 64) . "'");
$db->query("INSERT INTO api_tokens SET token_user_id = $u, token_hash = '" . str_repeat('b', 64) . "'");
userRevokeBearerCredentials($db, $u, str_repeat('a', 64));
$left = $db->query("SELECT token_hash FROM api_tokens WHERE token_user_id = $u")->fetch_all(MYSQLI_ASSOC);
dsF_ok(count($left) === 1 && $left[0]['token_hash'] === str_repeat('a', 64), 'keep-token option ends every other mobile token and keeps the caller\'s');
userRevokeBearerCredentials($db, $u);
dsF_ok($db->query("SELECT COUNT(*) FROM api_tokens WHERE token_user_id = $u")->fetch_row()[0] == 0, 'no keep hash: all mobile tokens end');
foreach ([['agent/user/post/profile.php', 'userRevokeBearerCredentials('], ['api/v1/me.php', 'userRevokeBearerCredentials('],
          ['client/post.php', 'userRevokeBearerCredentials('], ['client/login_reset.php', 'userRevokeBearerCredentials('], ['agent/post/contact.php', 'userRevokeBearerCredentials(']] as [$f, $needle]) {
    dsF_ok(str_contains($src($f), $needle), "$f revokes bearer credentials");
}
dsF_ok(substr_count($src('client/post.php'), 'userRevokeBearerCredentials(') + substr_count($src('client/post.php'), 'userRevokeOtherLogins(') === 3, 'portal password change, 2FA enable and 2FA disable each end employee API tokens');
$f = $src('functions.php');
dsF_ok(str_contains($f, 'includes/user_credentials_revoke.php') && str_contains($f, 'includes/portal_api_tokens.php') && str_contains($f, 'includes/ticket_outtake_gate.php'), 'functions.php loads the revoke and outtake helpers');

// --- IT-DS-85: outtake gate on every resolving path ----------------------------------------------------------------------------
require_once "$root/includes/ticket_outtake_gate.php";
$t = $src('agent/post/ticket.php');
$gate = substr_count($t, 'ticketOuttakeBlockReason(');
dsF_ok($gate >= 5, "agent/post/ticket.php: the five newly gated paths call the helper ($gate calls; resolve_ticket and close_ticket keep their own inline checks)");
foreach (['isset($_POST[\'quick_status_ticket\'])', 'isset($_POST[\'bulk_resolve_tickets\'])', 'isset($_POST[\'add_ticket_reply\'])', 'isset($_POST[\'bulk_ticket_reply\'])', 'isset($_POST[\'edit_ticket_status\'])'] as $h) {
    $a = strpos($t, $h); $b = strpos($t, 'ticketOuttakeBlockReason(', $a);
    $next = strpos($t, "\nif (isset(\$_", $a + 10);
    dsF_ok($a !== false && $b !== false && ($next === false || $b < $next), "gate inside handler $h");
}
$add = substr($t, strpos($t, "isset(\$_POST['add_ticket_reply'])"), 9000);
dsF_ok(strpos($add, 'ticketOuttakeBlockReason(') < strpos($add, 'UPDATE tickets SET ticket_status = $ticket_status'), 'Submit & Resolved is refused before the status is written');
// the gate itself against real rows
$tid = 987003;
$db->query("DELETE FROM ticket_outtake_forms WHERE outtake_ticket_id = $tid");
dsF_ok(ticketOuttakeBlockReason($db, $tid) === null, 'no outtake rows: resolvable');
$db->query("INSERT INTO ticket_outtake_forms SET outtake_ticket_id = $tid, outtake_signed_at = NULL");
dsF_ok(ticketOuttakeBlockReason($db, $tid) !== null, 'unsigned outtake form blocks');
$db->query("DELETE FROM ticket_outtake_forms WHERE outtake_ticket_id = $tid");

// --- IT-DS-7: force-create of a recurring ticket with an unreadable legacy frequency/date is skipped before the ticket is raised ---
require_once "$root/includes/recurring_validation.php";
$rt = $src('agent/post/recurring_ticket.php');
$force = substr($rt, strpos($rt, "recurring_ticket_ids"));
dsF_ok(strpos($force, 'recurringTicketFrequencyCanonical($frequency) === null') !== false
    && strpos($force, 'recurringTicketFrequencyCanonical($frequency) === null') < strpos($force, 'INSERT INTO tickets'), 'force-create skips an unknown frequency before inserting the ticket');
foreach (['three days', 'weekly', 'biweekly', 'monthly', 'quarterly', 'biannually', 'annually'] as $fq) {
    require_once "$root/includes/cron_guard.php";
    dsF_ok(recurringTicketFrequencyCanonical($fq) !== null && cronRecurringNextRun($fq) !== null, "frequency '$fq' is accepted by both the form validator and cron");
}
dsF_done();
