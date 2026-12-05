<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-156 (a rule action is the INTERSECTION of the run-as technician and the rule's author) and IT-DS-155 (legacy assign_to / escalate respect the
 * department restriction). Real src/Automation code on a scratch DB; RMM dispatch is a recording fake.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/automation_author_ds156_155.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
date_default_timezone_set('UTC');
$mysqli->query("SET SESSION sql_mode=''");
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require $root . '/includes/event_bus.php';
require $root . '/includes/automation_functions.php';
use ITFlow\Automation\Actions\{ActionRegistry, RunScriptAction};
use ITFlow\Automation\{RmmScriptDispatcher, RmmAuthorScope, RuleEngine};
use ITFlow\Workflow\ActionGateway;

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$q = fn(string $sql) => $mysqli->query($sql);
$one = fn(string $sql) => ($r = $mysqli->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
$throws = function (callable $f): ?string { try { $f(); } catch (\Throwable $e) { return $e->getMessage(); } return null; };
$LOG = [];
if (!function_exists('logAction')) { function logAction($t, $e, $d, $c = 0, $x = 0) { $GLOBALS['LOG'][] = "$t|$e|$d"; } }
if (!function_exists('appNotify')) { function appNotify(...$a) {} }
if (!function_exists('resolveTicketStatusId')) { function resolveTicketStatusId($i) { return $i; } }
final class Gw implements ActionGateway {
    public array $calls = [];
    public function createTicket(string $s, string $d, string $p, int $c, string $src): int { return 0; }
    public function queueMail(string $to, string $n, string $s, string $b): void {}
    public function notifyUser(int $u, string $t, string $m, ?string $a, int $c, int $e): void { $this->calls[] = ['notify', $u]; }
    public function emitEvent(string $ev, array $d): void {}
    public function audit(string $ev, ?int $a, string $et, $eid, string $act, string $sum, array $meta = []): void { $this->calls[] = ['audit', $ev, $act]; }
    public function disablePortalLogin(int $c): string { return ''; }
}
final class FakeScript implements RmmScriptDispatcher, RmmAuthorScope {
    public array $sent = []; public array $authorDenied = [];
    public function scriptName(int $uid, string $un, int $sid): ?string { return $sid === 77 ? 'Restart spooler' : null; }
    public function authorMayRun(int $uid, int $dev): bool { return !in_array($uid, $this->authorDenied, true); }
    public function dispatch(int $uid, string $un, int $dev, int $sid, array $params, ?int $t): array { $this->sent[] = [$uid, $dev, $sid]; return ['queued' => true, 'pending_approval' => false, 'message' => 'queued']; }
}
$gw = new Gw();

$q("INSERT IGNORE INTO settings SET company_id = 1");
// ---- fixtures (ids >= 9100)
foreach (['automation_rule_runs', 'automation_rules'] as $t) { $q("DELETE FROM $t"); }
$q("DELETE FROM user_client_permissions WHERE user_id >= 9100"); $q("DELETE FROM users WHERE user_id >= 9100"); $q("DELETE FROM tickets WHERE ticket_id >= 9100");
$q("DELETE FROM clients WHERE client_id >= 9100"); $q("DELETE FROM user_roles WHERE role_id >= 9100");
$q("INSERT INTO user_roles SET role_id = 9101, role_name = 'ds156 admin', role_is_admin = 1, role_type = 1");
$q("INSERT INTO user_roles SET role_id = 9102, role_name = 'ds156 tech', role_is_admin = 0, role_type = 1");
$u = fn(int $id, string $n, int $role) => $q("INSERT INTO users SET user_id = $id, user_name = '$n', user_email = '$n@x.test', user_password = 'x', user_type = 1, user_status = 1, user_role_id = $role");
$u(9100, 'adminA', 9101); $u(9101, 'adminB_restricted', 9101); $u(9102, 'techB', 9102); $u(9103, 'techC_restricted', 9102); $u(9104, 'plainTech', 9102);
$q("INSERT INTO clients SET client_id = 9100, client_name = 'Dept1'"); $q("INSERT INTO clients SET client_id = 9101, client_name = 'Dept2'");
$q("INSERT INTO user_client_permissions SET user_id = 9101, client_id = 9101");   // admin B only sees Dept2
$q("INSERT INTO user_client_permissions SET user_id = 9103, client_id = 9101");   // tech C only sees Dept2
$q("INSERT INTO ticket_statuses SET ticket_status_id = 9100, ticket_status_name = 'New', ticket_status_color = '#000', ticket_status_active = 1");
$q("INSERT INTO tickets SET ticket_id = 9100, ticket_prefix = 'T', ticket_number = 9100, ticket_subject = 'dept1 ticket', ticket_client_id = 9100, ticket_status = 9100, ticket_assigned_to = 0");
$q("INSERT INTO tickets SET ticket_id = 9101, ticket_prefix = 'T', ticket_number = 9101, ticket_subject = 'dept2 ticket', ticket_client_id = 9101, ticket_status = 9100, ticket_assigned_to = 0");
$rule = ['rule_id' => 0, 'name' => 'ds156', 'trigger_event' => 'ticket.created'];
$assign = ActionRegistry::get('assign_ticket');

// ---- RuleEngine::save stamps the author (web session)
$_SESSION['user_id'] = 9100;
$engine = new RuleEngine($mysqli, $gw);
$rid = $engine->save(null, 'stamp test', 'ticket.created', ['mode' => 'all', 'conditions' => []], 'assign_ticket', ['mode' => 'user', 'user_id' => 9104], false);
$cfg = json_decode((string) $one("SELECT action_config_json FROM automation_rules WHERE rule_id = $rid"), true);
$ok(($cfg['_author_user_id'] ?? 0) === 9100, 'save stamps the saving administrator as _author_user_id');

// ---- assign: intersection of assignee and author
$cfgOk = ['mode' => 'user', 'user_id' => 9104, '_author_user_id' => 9100];
$ok($throws(fn() => $assign->execute($mysqli, $gw, $cfgOk, ['ticket_id' => 9100], $rule, true)) === null, 'unrestricted author + unrestricted assignee: allowed (Dept1)');
$m = $throws(fn() => $assign->execute($mysqli, $gw, ['mode' => 'user', 'user_id' => 9104, '_author_user_id' => 9101], ['ticket_id' => 9100], $rule, true));
$ok($m !== null && str_contains($m, 'cannot access this department'), 'author restricted to another department: refused even though the assignee could take it');
$m = $throws(fn() => $assign->execute($mysqli, $gw, ['mode' => 'user', 'user_id' => 9103, '_author_user_id' => 9100], ['ticket_id' => 9100], $rule, true));
$ok($m !== null && str_contains($m, 'cannot access'), 'assignee restricted to another department: refused (IT-DS-155 unchanged)');
$m = $throws(fn() => $assign->execute($mysqli, $gw, ['mode' => 'user', 'user_id' => 9104, '_author_user_id' => 9102], ['ticket_id' => 9100], $rule, true));
$ok($m !== null && str_contains($m, 'no longer an administrator'), 'author who is no longer an administrator: refused');
$ok($throws(fn() => $assign->execute($mysqli, $gw, ['mode' => 'user', 'user_id' => 9104, '_author_user_id' => 9101], ['ticket_id' => 9101], $rule, true)) === null, 'restricted author, ticket in the author\'s own department: allowed');
$ok($throws(fn() => $assign->execute($mysqli, $gw, ['mode' => 'user', 'user_id' => 9104], ['ticket_id' => 9100], $rule, true)) === null, 'legacy rule with no recorded author: assignee check only (unchanged)');
// ---- set_ticket_field assignee
$set = ActionRegistry::get('set_ticket_field');
$m = $throws(fn() => $set->execute($mysqli, $gw, ['assignee' => 9104, '_author_user_id' => 9101], ['ticket_id' => 9100], $rule, true));
$ok($m !== null && str_contains($m, 'refused'), 'set_ticket_field assignee: refused when the author lacks the department');

// ---- run_script: run-as + author
$q("UPDATE settings SET config_automation_run_script_enabled = 1 WHERE company_id = 1");
$fs = new FakeScript(); RunScriptAction::useDispatcher($fs);
$run = ActionRegistry::get('run_script');
$base = ['script_id' => 77, 'run_as_user_id' => 9102, 'params' => []];
$m = $throws(fn() => $run->execute($mysqli, $gw, $base, ['device_id' => '5'], $rule, false));
$ok($m !== null && str_contains($m, 'no recorded author') && $fs->sent === [], 'run_script: a rule with no recorded author is refused (save it again)');
$m = $throws(fn() => $run->execute($mysqli, $gw, $base + ['_author_user_id' => 9102], ['device_id' => '5'], $rule, false));
$ok($m !== null && str_contains($m, 'no longer an administrator') && $fs->sent === [], 'run_script: author must be a current administrator');
$r = $run->execute($mysqli, $gw, $base + ['_author_user_id' => 9100], ['device_id' => '5'], $rule, false);
$ok($fs->sent === [[9102, 5, 77]] && str_contains($r, 'queued'), 'run_script: administrator author + run-as technician: queued as the technician');
$fs->sent = []; $fs->authorDenied = [9100];
$m = $throws(fn() => $run->execute($mysqli, $gw, $base + ['_author_user_id' => 9100], ['device_id' => '5'], $rule, false));
$ok($m !== null && str_contains($m, 'may not run scripts on this device') && $fs->sent === [], 'run_script: author lacking the RMM ability/department on the device: refused, nothing sent');
$ok((bool) array_filter($GLOBALS['LOG'], fn($l) => str_contains($l, 'Automation|Refused')), 'the refusal is logged');
$ok((bool) array_filter($gw->calls, fn($c) => $c[0] === 'audit' && ($c[2] ?? '') === 'refused'), 'the refusal is audited');
$fs->authorDenied = [];
$r = $run->execute($mysqli, $gw, ['script_id' => 77, 'run_as_user_id' => 9100, '_author_user_id' => 9100, 'params' => []], ['device_id' => '5'], $rule, false);
$ok(str_contains($r, 'queued'), 'author = run-as technician: allowed');

// ---- IT-DS-155 legacy assign_to / escalate
$ctx = fn(int $tid, int $cid) => ['tid' => $tid, 'client_id' => $cid];
$lr = ['rule_name' => 'legacy'];
$c = $ctx(9100, 9100); $out = automationExecuteAction($mysqli, ['action' => 'assign_to', 'value' => '9103'], $c, $lr);
$ok(str_starts_with((string) $out, 'refused') && (int) $one("SELECT ticket_assigned_to FROM tickets WHERE ticket_id = 9100") === 0, 'legacy assign_to: a technician restricted to another department is refused');
$c = $ctx(9100, 9100); $out = automationExecuteAction($mysqli, ['action' => 'assign_to', 'value' => '9104'], $c, $lr);
$ok((int) $one("SELECT ticket_assigned_to FROM tickets WHERE ticket_id = 9100") === 9104, 'legacy assign_to: an unrestricted technician still gets it');
$q("UPDATE tickets SET ticket_assigned_to = 0 WHERE ticket_id = 9100");
$c = $ctx(9101, 9101); automationExecuteAction($mysqli, ['action' => 'assign_to', 'value' => '9103'], $c, $lr);
$ok((int) $one("SELECT ticket_assigned_to FROM tickets WHERE ticket_id = 9101") === 9103, 'legacy assign_to: a restricted technician gets a ticket of THEIR department');
$q("UPDATE tickets SET ticket_assigned_to = 0 WHERE ticket_id = 9101");
$c = $ctx(9100, 9100); $out = automationExecuteAction($mysqli, ['action' => 'escalate', 'value' => '9103:high'], $c, $lr);
$ok((int) $one("SELECT ticket_assigned_to FROM tickets WHERE ticket_id = 9100") === 0 && $one("SELECT ticket_priority FROM tickets WHERE ticket_id = 9100") === 'high', 'legacy escalate: assignee refused, the priority part still applies');
$c = $ctx(9100, 9100); automationExecuteAction($mysqli, ['action' => 'assign_to', 'value' => '999999'], $c, $lr);
$ok((int) $one("SELECT ticket_assigned_to FROM tickets WHERE ticket_id = 9100") === 0, 'legacy assign_to: an unknown/inactive user is refused');
// cleanup
foreach (['automation_rules'] as $t) { $q("DELETE FROM $t"); }
$q("DELETE FROM user_client_permissions WHERE user_id >= 9100"); $q("DELETE FROM users WHERE user_id >= 9100"); $q("DELETE FROM tickets WHERE ticket_id >= 9100"); $q("DELETE FROM clients WHERE client_id >= 9100");
$q("DELETE FROM user_roles WHERE role_id >= 9100"); $q("DELETE FROM ticket_statuses WHERE ticket_status_id = 9100");
exit($fails ? 1 : 0);
