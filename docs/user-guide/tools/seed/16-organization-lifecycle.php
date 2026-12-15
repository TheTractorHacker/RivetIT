<?php
/*
 * Demo data for the "People import, lifecycle workflows and org chart" guide page (group "organization").
 *
 *   RIVETIT_APP_DIR=<app dir> php docs/user-guide/tools/seed/16-organization-lifecycle.php
 *
 * Depends on 00-core and 15-organization.sql. Adds, through the app's own services (so every row is valid):
 *   - one onboarding template that uses the advanced options: an onboarding form, an approval task, tasks that wait
 *     for other tasks, due dates, a condition ("only if a laptop is needed"), automated tasks and a delayed one;
 *   - one role-change template and one department-transfer template;
 *   - a new pre-hire (Hannah Brooks, Sales & Marketing) with a run of that template in progress;
 *
 * Nothing is sent: the run is started with an inert gateway, so the "automated" tasks complete without creating a
 * ticket, queuing mail or notifying anyone. Idempotent: everything is looked up by name first.
 */

if (php_sapi_name() !== 'cli') {
    exit("Run this from the command line.\n");
}
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_file($app . '/config.php')) {
    fwrite(STDERR, "16-organization-lifecycle: no config.php in '$app'. Set RIVETIT_APP_DIR.\n");
    exit(1);
}
chdir($app . '/scripts');
require_once '../config.php';
require_once '../functions.php';
require_once '../vendor/autoload.php';

use ITFlow\Workflow\ActionGateway;
use ITFlow\Workflow\TemplateTaskService;
use ITFlow\Workflow\WorkflowService;

/** Does nothing in the outside world; hands back plausible values. */
final class InertGateway implements ActionGateway
{
    public function createTicket(string $subject, string $detailsHtml, string $priority, int $clientId, string $source): int { return 0; }
    public function queueMail(string $to, string $toName, string $subject, string $bodyHtml): void {}
    public function notifyUser(int $userId, string $type, string $message, ?string $action, int $clientId, int $entityId): void {}
    public function emitEvent(string $event, array $data): void {}
    public function audit(string $event, ?int $actor, string $entityType, $entityId, string $action, string $summary, array $metadata = []): void {}
    public function disablePortalLogin(int $contactId): string { return 'demo'; }
}

function q(string $sql) { global $mysqli; $r = mysqli_query($mysqli, $sql); if ($r === false) { fwrite(STDERR, mysqli_error($mysqli) . "\n$sql\n"); exit(1); } return $r; }
function one(string $sql) { $row = mysqli_fetch_row(q($sql)); return $row ? $row[0] : null; }
function e(string $s): string { global $mysqli; return mysqli_real_escape_string($mysqli, $s); }

// Releases from 26.10.88 keep onboarding/offboarding workflows OFF by default (hires and leavers are requests/tickets). The guide documents the
// workflow feature, so the demo switches it on (Administration > Employee Workflow Templates > Use workflows for onboarding and offboarding).
q("UPDATE settings SET config_workflows_hire_leave = 1 WHERE company_id = 1");

$uid = fn(string $mail) => (int) one("SELECT user_id FROM users WHERE user_email = '" . e($mail) . "'");
$priya = $uid('priya.nair@summitridge.example');
$marcus = $uid('marcus.lee@summitridge.example');
$alex = $uid('alex.morgan@summitridge.example');
$tasks = new TemplateTaskService($mysqli);

function ensureTemplate(string $name, string $type, string $desc, ?array $vars, int $by): int
{
    $id = (int) one("SELECT workflow_template_id FROM workflow_templates WHERE name = '" . e($name) . "' AND archived_at IS NULL");
    if ($id) { return $id; }
    $json = $vars ? e(json_encode($vars)) : null;
    q("INSERT INTO workflow_templates (name, type, description, is_active, created_by, variables_json) VALUES ('" . e($name) . "', '$type', '" . e($desc) . "', 1, $by, " . ($json === null ? 'NULL' : "'$json'") . ")");
    return (int) mysqli_insert_id($GLOBALS['mysqli']);
}

// ---- 1. Office onboarding with approvals and automation ---------------------------------------------------
$vars = \ITFlow\Workflow\TemplateVariables::normalizeDefinitions([
    ['name' => 'needs_laptop', 'label' => 'Does the new hire need a laptop?', 'type' => 'yes_no', 'required' => 1, 'default' => 'yes'],
    ['name' => 'building', 'label' => 'Which building?', 'type' => 'select', 'options' => 'Headquarters, Plant 1, Distribution Center', 'required' => 0],
]);
$tid = ensureTemplate('Office Onboarding with Approvals', 'onboarding', 'Office and hybrid roles: manager approval, accounts, laptop, welcome email and a 30-day access review.', $vars, $alex);
if (!(int) one("SELECT COUNT(*) FROM workflow_template_tasks WHERE workflow_template_id = $tid")) {
    $t1 = $tasks->add($tid, ['title' => 'Manager confirms the first-day plan', 'category' => 'Approval', 'default_owner' => 'Manager', 'instructions' => 'The manager checks the start date, desk location and equipment list.',
        'task_type' => 'approval', 'approver_type' => 'manager', 'due_offset_days' => -3, 'due_anchor' => 'start', 'required' => 1]);
    $t2 = $tasks->add($tid, ['title' => 'Create the network account and mailbox', 'category' => 'Identity', 'default_owner' => 'IT', 'instructions' => 'Use first.last as the sign-in name.',
        'task_type' => 'manual', 'depends_on' => [$t1], 'assignee_user_id' => $priya, 'due_offset_days' => -1, 'due_anchor' => 'start', 'required' => 1]);
    $t3 = $tasks->add($tid, ['title' => 'Assign a laptop from stock', 'category' => 'Equipment', 'default_owner' => 'IT', 'task_type' => 'action', 'action_type' => 'assign_asset',
        'action_config' => ['asset_type' => 'Laptop', 'from_status' => 'Ready to Deploy', 'to_status' => 'Deployed'], 'depends_on' => [$t1], 'due_offset_days' => -1, 'due_anchor' => 'start',
        'condition' => ['variables' => ['needs_laptop' => ['yes']]], 'required' => 1]);
    $t4 = $tasks->add($tid, ['title' => 'Email the welcome pack to the new hire', 'category' => 'Communication', 'default_owner' => 'IT', 'task_type' => 'action', 'action_type' => 'send_mail',
        'action_config' => ['to' => 'employee', 'subject' => 'Welcome to {{department}}, {{employee_name}}', 'body' => '<p>Your first day is {{start_date}}. Your manager is {{manager_name}}.</p>'],
        'depends_on' => [$t2], 'required' => 1]);
    $tasks->add($tid, ['title' => 'Walk the new hire through MFA enrolment', 'category' => 'Identity', 'default_owner' => 'IT', 'task_type' => 'manual', 'depends_on' => [$t2],
        'assignee_user_id' => $marcus, 'due_offset_days' => 1, 'due_anchor' => 'start', 'required' => 1]);
    $tasks->add($tid, ['title' => 'Open a ticket to review access after 30 days', 'category' => 'Review', 'default_owner' => 'IT', 'task_type' => 'action', 'action_type' => 'create_ticket',
        'action_config' => ['subject' => '30-day access review for {{employee_name}}', 'details' => 'Check that access still matches the job.', 'priority' => 'Low'],
        'delay_days' => 30, 'due_anchor' => 'start', 'required' => 0]);
}

// ---- 2. Role change and transfer templates ----------------------------------------------------------------
$rid = ensureTemplate('Role Change', 'role_change', 'New job title or new responsibilities for an existing employee.', null, $alex);
if (!(int) one("SELECT COUNT(*) FROM workflow_template_tasks WHERE workflow_template_id = $rid")) {
    $a = $tasks->add($rid, ['title' => 'Manager approves the access change', 'category' => 'Approval', 'task_type' => 'approval', 'approver_type' => 'manager', 'required' => 1]);
    $tasks->add($rid, ['title' => 'Update group memberships and shared-drive access', 'category' => 'Access', 'default_owner' => 'IT', 'task_type' => 'manual', 'depends_on' => [$a], 'required' => 1]);
    $tasks->add($rid, ['title' => 'Notify the new manager', 'category' => 'Communication', 'default_owner' => 'IT', 'task_type' => 'action', 'action_type' => 'send_mail',
        'action_config' => ['to' => 'manager', 'subject' => 'Role change: {{employee_name}}', 'body' => '<p>{{employee_name}} now has a new role.</p>'], 'depends_on' => [$a], 'required' => 1]);
}
$xid = ensureTemplate('Department Transfer', 'transfer', 'An employee moves to another department.', null, $alex);
if (!(int) one("SELECT COUNT(*) FROM workflow_template_tasks WHERE workflow_template_id = $xid")) {
    $tasks->add($xid, ['title' => 'Move shared-drive and application access', 'category' => 'Access', 'default_owner' => 'IT', 'task_type' => 'manual', 'required' => 1]);
    $tasks->add($xid, ['title' => 'Collect devices that belong to the old department', 'category' => 'Equipment', 'default_owner' => 'IT', 'task_type' => 'action', 'action_type' => 'collect_assets',
        'action_config' => ['to_status' => 'Ready to Deploy'], 'required' => 1]);
}

// ---- 3. A pre-hire with a run in progress -------------------------------------------------------------------
$email = 'hannah.brooks@summitridge.example';
if (!(int) one("SELECT contact_id FROM contacts WHERE contact_email = '$email'")) {
    $cl = (int) one("SELECT client_id FROM clients WHERE client_name = 'Sales & Marketing'");
    $mgr = (int) one("SELECT contact_id FROM contacts WHERE contact_email = 'nina.rossi@summitridge.example'");
    $loc = (int) one("SELECT contact_location_id FROM contacts WHERE contact_id = $mgr");
    q("INSERT INTO contacts (contact_name, contact_employee_id, contact_employee_type, contact_employment_status, contact_work_arrangement, contact_start_date, contact_title, contact_email, contact_phone,
        contact_extension, contact_department, contact_client_id, contact_location_id, contact_manager_id, contact_created_at)
        VALUES ('Hannah Brooks', 'E1061', 'employee', 'pre-hire', 'hybrid', CURDATE() + INTERVAL 9 DAY, 'Account Executive', '$email', '6085550161', '161', 'Sales & Marketing', $cl, $loc, $mgr, NOW() - INTERVAL 2 DAY)");
}
$cid = (int) one("SELECT contact_id FROM contacts WHERE contact_email = '$email'");
if (!(int) one("SELECT COUNT(*) FROM workflow_runs WHERE contact_id = $cid AND workflow_template_id = $tid")) {
    (new WorkflowService($mysqli, new InertGateway()))->startRun($tid, $cid, $alex, false, ['needs_laptop' => 'yes', 'building' => 'Headquarters']);
}

echo "16-organization-lifecycle: done\n";
