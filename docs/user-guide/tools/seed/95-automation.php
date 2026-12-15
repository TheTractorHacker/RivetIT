<?php
/*
 * Demo data for the "Automation and event rules" guide page (Summit Ridge Manufacturing).
 *
 *   RIVETIT_APP_DIR=/tmp/rivetit-user-guide-demo php docs/user-guide/tools/seed/95-automation.php
 *
 * Adds eight event rules (saved through the app's own RuleEngine::save() so they are valid), a run log
 * that shows every result the Run log can show (ok, failed with try 1/2/3 of 3 and a manual re-run,
 * throttled, loop_blocked) and a switched-on "Action switches" certificate window.
 * Nothing here runs a rule for real: the run rows are written directly, with made-up events.
 *
 * Idempotent: the rules it owns (by name) and their runs are deleted and recreated each time.
 * Depends on 00-core.sql (technicians, departments) and 15-organization (workflow templates, by name).
 */
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
chdir($app . '/scripts');
require_once $app . '/config.php';
require_once $app . '/functions.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once $app . '/includes/inc_set_timezone.php';

use ITFlow\Automation\RuleEngine;

function q(string $sql) { global $mysqli; $r = mysqli_query($mysqli, $sql); if ($r === false) { fwrite(STDERR, mysqli_error($mysqli) . "\n$sql\n"); exit(1); } return $r; }
function one(string $sql) { $r = mysqli_fetch_row(q($sql)); return $r ? $r[0] : null; }
function esc(string $s): string { global $mysqli; return mysqli_real_escape_string($mysqli, $s); }

$engine = new RuleEngine($mysqli, new \ITFlow\Workflow\LiveActionGateway($mysqli));
$tech = [];
foreach (['alex.morgan', 'priya.nair', 'marcus.lee'] as $e) {
    $id = (int) one("SELECT user_id FROM users WHERE user_email='$e@summitridge.example' AND user_archived_at IS NULL");
    if ($id) { $tech[$e] = $id; }
}
$offboard = (int) one("SELECT workflow_template_id FROM workflow_templates WHERE name='Employee Offboarding' LIMIT 1");

$names = ['Urgent ticket created', 'Reply on a held ticket: raise priority', 'Ticket assigned: email the technician', 'New ticket: assign in rotation',
    'SLA breached: post to chat', 'Laptop assigned to Finance: tell the team', 'Employee terminated: start offboarding', 'Monday 8am: weekly safety check'];
$in = "'" . implode("','", array_map('esc', $names)) . "'";
q("DELETE FROM automation_rule_runs WHERE rule_id IN (SELECT rule_id FROM automation_rules WHERE name IN ($in))");
q("DELETE FROM automation_rules WHERE name IN ($in)");

$all = fn(array $rows) => ['version' => 2, 'mode' => 'all', 'conditions' => $rows];
$c = fn($f, $op, $v) => ['field' => $f, 'op' => $op, 'value' => $v];
$ids = [];
$save = function (string $name, string $event, array $model, string $action, array $input, bool $on, int $prio, int $rate = 30) use ($engine, &$ids) {
    try {
        $ids[$name] = $engine->save(null, $name, $event, $model, $action, $input, $on, $prio, false, $rate);
    } catch (\Throwable $e) {
        fwrite(STDERR, "rule '$name': " . $e->getMessage() . "\n");
        exit(1);
    }
};

$save($names[0], 'ticket.created', $all([$c('ticket_priority', 'in', 'High,Critical')]), 'notify_user', ['message' => 'Urgent ticket {ticket_number}: {ticket_subject} ({client_name})'], true, 10);
$save($names[1], 'ticket.replied', $all([$c('ticket_status', 'eq', 'On Hold')]), 'set_ticket_field', ['priority' => 'High'], true, 20);
$save($names[2], 'ticket.assigned', $all([]), 'send_mail', ['to_type' => 'assignee', 'subject' => 'Assigned to you: {ticket_number}', 'body' => '{ticket_number} "{ticket_subject}" for {client_name} was assigned to you.'], true, 10);
if (count($tech) >= 2) {
    $save($names[3], 'ticket.created', $all([$c('assigned_to_user_id', 'eq', '0')]), 'assign_ticket', ['mode' => 'round_robin', 'pool' => array_values($tech)], true, 30);
}
$save($names[5], 'asset.assigned', $all([$c('asset_type', 'eq', 'Laptop'), $c('department', 'eq', 'Finance & Accounting')]), 'notify_user', ['message' => '{asset_name} was assigned to {contact_name} in {department}'], true, 10);
if ($offboard) {
    $save($names[6], 'employee.terminated', $all([]), 'start_workflow', ['template_id' => $offboard], true, 10);
}
$save($names[7], 'schedule.hourly', $all([$c('weekday', 'eq', '1'), $c('hour', 'eq', '8')]), 'create_ticket', ['subject' => 'Weekly safety check: {date}', 'details' => 'Walk the plant-floor safety checklist.', 'priority' => 'Medium'], false, 10);

// The webhook rule: the URL host is a made-up .example name that cannot resolve here, so the app's address check would refuse it; insert directly.
$cfg = esc(json_encode(['url' => 'https://hooks.summitridge.example/services/rivetit-sla', 'secret' => ''], JSON_UNESCAPED_SLASHES));
$cond = esc(json_encode(new stdClass()));
q("INSERT INTO automation_rules (name, trigger_event, condition_json, action_type, action_config_json, is_enabled, priority, stop_on_match, rate_limit_per_min)
   VALUES ('" . esc($names[4]) . "', 'ticket.sla_breached', NULL, 'send_webhook', '$cfg', 1, 10, 0, 30)");
$ids[$names[4]] = mysqli_insert_id($mysqli);

// ---- run log ------------------------------------------------------------------------------------------
function run(int $rule, string $event, string $status, string $msg, int $ms, string $ago, int $attempt = 1, string $src = 'event', ?int $retryOf = null, ?array $ctx = null, ?string $chain = null, int $depth = 0): int
{
    $act = esc(json_encode([['ok' => $status === 'ok', 'message' => $msg]]));
    $m = esc($msg);
    $cx = $ctx === null ? 'NULL' : "'" . esc(json_encode($ctx, JSON_UNESCAPED_SLASHES)) . "'";
    $ro = $retryOf === null ? 'NULL' : (string) $retryOf;
    $ch = $chain === null ? 'NULL' : "'" . esc($chain) . "'";
    q("INSERT INTO automation_rule_runs (rule_id, event_type, matched, status, actions_json, message, duration_ms, chain_id, chain_depth, created_at, context_json, attempt, trigger_source, retry_of_run_id)
       VALUES ($rule, '" . esc($event) . "', 1, '$status', '$act', '$m', $ms, $ch, $depth, NOW() - INTERVAL $ago, $cx, $attempt, '$src', $ro)");
    return (int) mysqli_insert_id($GLOBALS['mysqli']);
}
$r0 = $ids[$names[0]]; $r1 = $ids[$names[1]]; $r2 = $ids[$names[2]]; $r4 = $ids[$names[4]]; $r5 = $ids[$names[5]];
// Rows are inserted oldest first so that run ids rise with time (the Run log sorts by id).
$ctx = ['event' => 'ticket.sla_breached', 'ticket_id' => 0, 'ticket_number' => 'SRM-1032', 'ticket_subject' => 'Label printer offline on line 3', 'ticket_priority' => 'High', 'sla_clock' => 'resolution', 'client_id' => 20];
$jobs = [];   // [minutes ago, key, callable args]
for ($i = 0; $i < 9; $i++) {
    $jobs[] = [(8 - $i) * 300 + 120, null, [$r0, 'ticket.created', 'ok', 'notified all technicians: "Urgent ticket #' . (1040 + $i) . '"', 40 + $i * 3]];
}
for ($i = 0; $i < 5; $i++) {
    $jobs[] = [(4 - $i) * 420 + 60, null, [$r2, 'ticket.assigned', 'ok', 'queued an email to Priya Nair', 55]];
}
$jobs[] = [180, null, [$r1, 'ticket.replied', 'ok', 'priority High (was Medium); internal note added', 70]];
$jobs[] = [1560, null, [$r5, 'asset.assigned', 'ok', 'notified all technicians: "LT-FIN-02 was assigned to Dana Whitfield in Finance & Accounting"', 38]];
$jobs[] = [320, 'f1', [$r4, 'ticket.sla_breached', 'failed', 'webhook: HTTP 503 from hooks.summitridge.example', 1240, 1, 'event', null, $ctx]];
$jobs[] = [315, 'f2', [$r4, 'ticket.sla_breached', 'failed', 'webhook: HTTP 503 from hooks.summitridge.example', 1190, 2, 'event', null, $ctx]];
$jobs[] = [255, 'f3', [$r4, 'ticket.sla_breached', 'failed', 'webhook: HTTP 503 from hooks.summitridge.example', 1302, 3, 'event', null, $ctx]];
$jobs[] = [120, 'm', [$r4, 'ticket.sla_breached', 'ok', 'POSTed the event to hooks.summitridge.example (signed)', 410, 1, 'manual', 'f3']];
$jobs[] = [1800, null, [$r0, 'ticket.created', 'throttled', 'throttled: more than 30 runs in the last minute', 0]];
$jobs[] = [1790, null, [$r2, 'ticket.assigned', 'loop_blocked', 'blocked: this rule already ran earlier in the same chain of events (it would trigger itself)', 0, 1, 'event', null, null, 'a1b2c3d4e5f60718', 2]];
$jobs[] = [20, null, [$r4, 'ticket.sla_breached', 'failed', 'webhook: HTTP 503 from hooks.summitridge.example', 1275, 1, 'event', null, array_merge($ctx, ['ticket_number' => 'SRM-1051', 'ticket_subject' => 'Shipping scale will not calibrate'])]];
usort($jobs, fn($x, $y) => $y[0] <=> $x[0]);
$byKey = [];
foreach ($jobs as [$mins, $key, $a]) {
    if (isset($a[7]) && is_string($a[7])) { $a[7] = $byKey[$a[7]]; }
    $id = run($a[0], $a[1], $a[2], $a[3], $a[4], $mins . ' MINUTE', $a[5] ?? 1, $a[6] ?? 'event', $a[7] ?? null, $a[8] ?? null, $a[9] ?? null, $a[10] ?? 0);
    if ($key) { $byKey[$key] = $id; }
}

// A legacy ticket rule that CAN be converted (asset offline -> notify the assignee), so the Convert button has something to show.
q("INSERT INTO ticket_automation_rules (rule_name, rule_enabled, rule_trigger, rule_run_once, rule_cond_field, rule_cond_op, rule_cond_value, rule_conditions_json, rule_action, rule_action_value, rule_actions_json, rule_order)
   SELECT 'Tell the assignee when a plant server goes offline', 1, 'asset_offline', 0, 'hostname', 'contains', 'SRV-',
          '[{\"field\":\"hostname\",\"op\":\"contains\",\"value\":\"SRV-\"}]', 'notify_assignee', '', '[{\"action\":\"notify_assignee\",\"value\":\"\"}]', 50
   WHERE NOT EXISTS (SELECT 1 FROM ticket_automation_rules WHERE rule_name = 'Tell the assignee when a plant server goes offline')");

q("UPDATE settings SET config_automation_enabled = 1, config_automation_cert_days = 30");
echo "95-automation: rules " . count($ids) . "\n";
