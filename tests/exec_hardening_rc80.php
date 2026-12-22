<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * RMM execution security hardening (RivetCore 1.0.0-rc.80) in the edition: the pin and migrations, the six abilities, the audit service and floor, the legacy
 * script paths (Tactical, automation, saved scripts) behind Core's gate, suspension, the context selector and the labels, the new pages.
 *
 * SCRATCH database only (fully migrated; config.php points at it):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/exec_hardening_rc80.php
 */
require __DIR__ . '/support/security_lib.php';
require_once "$root/includes/event_bus.php";
require_once "$root/includes/rmm_bootstrap.php";
require_once "$root/includes/rmm_exec_pages.php";

use ITFlow\Core\Adapter\Endpoint\EndpointAccessPolicy;
use RivetCore\Rmm\Authz\RmmAbility;

$src = static fn (string $p): string => (string) file_get_contents("$root/$p");

// ---------------------------------------------------------------- 1. the pin and the migration step
$composer = json_decode($src('composer.json'), true);
$ok(preg_match('/rc\.(\d+)/', (string) ($composer['require']['rivet/rivet-core'] ?? ''), $m) === 1 && (int) $m[1] >= 80, 'composer.json requires RivetCore rc.80 or newer');
$ok(class_exists(\RivetCore\Rmm\Exec\ExecutionContext::class) && class_exists(\RivetCore\Rmm\Suspension\ExecutionGate::class), 'the installed RivetCore has the execution contexts and the suspension');
require_once "$root/includes/database_version.php";
$ver = (string) \constant('LATEST_DATABASE_VERSION');
$ok(version_compare($ver, '2.6.249', '>='), "the database version is 2.6.249 or newer ($ver)");
$upd = $src('admin/database_updates.php');
$p = strpos($upd, "if (\$rivetit_db_version() == '2.6.248')");
$block = $p === false ? '' : substr($upd, $p, 2500);
$ok($p !== false && str_contains($block, 'CoreMigrations::all()') && str_contains($block, "'2.6.249'"), 'DB step 2.6.249 runs CoreMigrations::all() and records the version');
$ok(str_contains($block, 'module_rmm_exec_final') && str_contains($block, 'WHERE NOT EXISTS'), 'the step seeds its two role modules idempotently');
$applied = (int) $one('SELECT COUNT(*) FROM rivet_core_migrations');
$ok((bool) $one("SELECT 1 FROM rivet_core_migrations WHERE migration_id LIKE '0056%'") && (bool) $one("SELECT 1 FROM rivet_core_migrations WHERE migration_id LIKE '0057%'"), 'Core migrations 0056 and 0057 are applied');
$ok((bool) $one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rmm_exec_suspensions'") && (bool) $one("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'endpoint_agent_jobs' AND COLUMN_NAME = 'execution_context_requested'"), 'the suspension table and the job context columns exist');
$ok((int) $one('SELECT exec_approval_enforcement FROM rmm_exec_policy WHERE client_id = 0') === 0, 'exec_approval_enforcement is off after the migration');
(new \RivetCore\Migration\MigrationRunner(new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($db), \RivetCore\Migration\CoreMigrations::all(), new \RivetCore\Support\SystemClock()))->run();
$ok((int) $one('SELECT COUNT(*) FROM rivet_core_migrations') === $applied, 'running the Core migrations again applies nothing');
// the edition step itself, run again through the real updater: version back one step, run, nothing duplicates
$q("UPDATE settings SET config_current_database_version = '2.6.248'");
[$code, $outp] = sec_sh(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/scripts/update_cli.php") . ' --update_db');
$ok($code === 0 && (string) $one('SELECT config_current_database_version FROM settings') === $ver, 'the updater re-applies 2.6.249 without error');
$ok((int) $one("SELECT COUNT(*) FROM modules WHERE module_name IN ('module_rmm_exec_final', 'module_rmm_exec_control')") === 2 && (int) $one('SELECT COUNT(*) FROM rivet_core_migrations') === $applied, 'and nothing is duplicated');

// ---------------------------------------------------------------- 2. the six abilities in the access policy
// a rerun on the same scratch database: remove the fixtures of an earlier run first
$q("DELETE urp FROM user_role_permissions urp JOIN user_roles r ON r.role_id = urp.user_role_id WHERE r.role_name LIKE 'x80\\_%'");
$q("DELETE FROM users WHERE user_name LIKE 'x80\\_%'");
$q("DELETE FROM user_roles WHERE role_name LIKE 'x80\\_%'");
$q("UPDATE rmm_exec_policy SET exec_approval_enforcement = 0 WHERE client_id = 0");
$modId = static function (string $n) use ($one, $q, $db): int {   // other suites delete modules from the shared scratch database: recreate what is missing
    $id = (int) $one("SELECT module_id FROM modules WHERE module_name = '" . $db->real_escape_string($n) . "'");
    if ($id === 0) {
        $q("INSERT INTO modules SET module_name = '" . $db->real_escape_string($n) . "', module_description = 'x80 fixture'");
        $id = (int) $db->insert_id;
    }

    return $id;
};
$mkUser = static function (string $name, array $levels, bool $admin = false) use ($q, $one, $db, $modId): int {
    $q("INSERT INTO user_roles SET role_name = '$name', role_is_admin = " . ($admin ? 1 : 0));
    $role = (int) $db->insert_id;
    foreach ($levels as $mod => $lvl) {
        $q("INSERT INTO user_role_permissions SET user_role_id = $role, module_id = " . $modId($mod) . ", user_role_permission_level = $lvl");
    }
    $q("INSERT INTO users SET user_name = '$name', user_email = '$name@example.test', user_password = 'x', user_role_id = $role, user_type = 1, user_status = 1");

    return (int) $db->insert_id;
};
$admin = $mkUser('x80_admin', [], true);
$tech2 = $mkUser('x80_tech2', ['module_client' => 1, 'module_rmm' => 1, 'module_rmm_scripts' => 2]);
$tech3 = $mkUser('x80_tech3', ['module_client' => 1, 'module_rmm' => 1, 'module_rmm_scripts' => 3]);
$viewer = $mkUser('x80_viewer', ['module_client' => 1, 'module_rmm' => 1]);
$final = $mkUser('x80_final', ['module_client' => 1, 'module_rmm' => 1, 'module_rmm_exec_final' => 1]);
$ctl = $mkUser('x80_ctl', ['module_client' => 1, 'module_rmm' => 1, 'module_rmm_exec_control' => 2]);
$aud = $mkUser('x80_aud', ['module_client' => 1, 'module_rmm' => 1, 'module_rmm_exec_control' => 1]);
$lim = $mkUser('x80_limited', ['module_rmm' => 1, 'module_rmm_scripts' => 3, 'module_rmm_exec_final' => 1, 'module_rmm_exec_control' => 2]);
$policy = new EndpointAccessPolicy(new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($db));
$can = static fn (int $u, string $a): bool => $policy->can($u, $a);
$six = [RmmAbility::SCRIPT_RUN_SYSTEM, RmmAbility::SCRIPT_RUN_RESTRICTED, RmmAbility::SCRIPT_RUN_CURRENT_USER, RmmAbility::SCRIPT_APPROVE_FINAL, RmmAbility::EXEC_SUSPEND, RmmAbility::AUDIT_READ];
$ok(array_reduce($six, static fn (bool $c, string $a): bool => $c && $can($admin, $a), true), 'an administrator holds all six new abilities');
$ok($can($tech2, RmmAbility::SCRIPT_RUN_SYSTEM) && $can($tech2, RmmAbility::SCRIPT_RUN_RESTRICTED) && !$can($tech2, RmmAbility::SCRIPT_RUN_CURRENT_USER), 'a level 2 script technician: System and Restricted, not Current User');
$ok($can($tech3, RmmAbility::SCRIPT_RUN_SYSTEM) && $can($tech3, RmmAbility::SCRIPT_RUN_RESTRICTED) && $can($tech3, RmmAbility::SCRIPT_RUN_CURRENT_USER), 'a level 3 script technician: all three run contexts');
$ok(!$can($tech3, RmmAbility::SCRIPT_APPROVE_FINAL) && !$can($tech3, RmmAbility::EXEC_SUSPEND) && !$can($tech3, RmmAbility::AUDIT_READ), 'a technician holds neither final approval, suspension nor the audit by default');
$ok(!$can($viewer, RmmAbility::SCRIPT_RUN_SYSTEM) && !$can($viewer, RmmAbility::SCRIPT_RUN_RESTRICTED), 'a view-only role runs nothing');
$ok($can($final, RmmAbility::SCRIPT_APPROVE_FINAL) && !$can($final, RmmAbility::SCRIPT_RUN_SYSTEM) && !$can($final, RmmAbility::EXEC_SUSPEND), 'the final-approval grant is separate: approve_final only');
$ok($can($ctl, RmmAbility::EXEC_SUSPEND) && $can($ctl, RmmAbility::AUDIT_READ) && !$can($ctl, RmmAbility::SCRIPT_APPROVE_FINAL), 'execution control level 2: suspend and audit, not approve');
$ok(!$can($aud, RmmAbility::EXEC_SUSPEND) && $can($aud, RmmAbility::AUDIT_READ), 'execution control level 1: the audit only');
$ok(!$can($lim, RmmAbility::SCRIPT_RUN_SYSTEM) && !$can($lim, RmmAbility::SCRIPT_APPROVE_FINAL) && !$can($lim, RmmAbility::EXEC_SUSPEND) && $can($lim, RmmAbility::AUDIT_READ), 'a module-only login never runs, approves or suspends (it may read the audit, scoped by Core)');
$ok(!$can(0, RmmAbility::AUDIT_READ) && !$can(99999, RmmAbility::EXEC_SUSPEND), 'no user, an unknown user: denied');
$ok($can($tech2, RmmAbility::JOB_RUN_SAVED) && !$can($tech2, RmmAbility::JOB_RUN_SCRIPT) && $can($tech3, RmmAbility::JOB_RUN_SCRIPT), 'the legacy run abilities still map as before');

// ---------------------------------------------------------------- 3. the module on, a device that announces the contexts
foreach (['endpoint_agent_jobs', 'endpoint_agent_devices', 'rmm_device_state', 'rmm_exec_suspensions', 'assets', 'clients'] as $t) { $q("DELETE FROM $t"); }
$q("UPDATE endpoint_agent_settings SET enabled = 1, features_json = '{\"scripts\":true}' WHERE id = 1");
rivetRmmModule($db)->settings()->refresh();
rivetRmmSyncState($db);   // the state file (in the worktree's own backups/rmm-state) must agree with the scratch database
$q("INSERT INTO clients SET client_id = 9801, client_name = 'Dept X', client_created_at = NOW()");
$q("INSERT INTO assets SET asset_id = 9810, asset_type = 'Laptop', asset_name = 'X-1', asset_client_id = 9801, asset_created_at = NOW()");
$cols = array_column($rows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'endpoint_agent_devices' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'"), 'COLUMN_NAME');
$set = ['client_id' => 9801, 'asset_id' => 9810, 'hostname' => "'x-1'"];
foreach ($cols as $c) { if (!isset($set[$c])) { $set[$c] = "''"; } }
$q('INSERT INTO endpoint_agent_devices SET ' . implode(', ', array_map(fn ($k, $v) => "`$k` = $v", array_keys($set), $set)));
$dev = (int) $one('SELECT device_id FROM endpoint_agent_devices WHERE asset_id = 9810');
$ok($dev > 0 && rivetRmmEnabled($db) && rivetRmmFeatureOn('scripts', $db), 'the scratch module is on with a linked device');
$rmm = rivetRmmModule($db);
$ok($rmm->authorizer() !== null && rivetRmmModule($db) === $rmm, 'the module builds with the audit service option');

// ---------------------------------------------------------------- 4. the context selector and what is offered
$ok(rivetRmmExecOffered($db, $admin, $dev) === ['system'], 'a device that announces nothing is offered System only');
$q("INSERT INTO rmm_device_state SET device_id = $dev, platform = 'linux', capabilities_json = '[\"exec:restricted\"]'");
$ok(rivetRmmExecOffered($db, $admin, $dev) === ['system', 'restricted'], 'exec:restricted announced: Restricted is offered, Current User is not');
$ok(rivetRmmExecOffered($db, $viewer, $dev) === ['system'], 'a role without the ability is not offered the context');
$q("UPDATE rmm_device_state SET capabilities_json = '[\"exec:restricted\",\"exec:current_user\"]' WHERE device_id = $dev");
$ok(rivetRmmExecOffered($db, $admin, $dev) === ['system', 'restricted', 'current_user'], 'both announced: all three are offered');
$h = rivetRmmExecContextField('t', ['system'], 'system');
$ok(!str_contains($h, '<select') && str_contains($h, 'type="hidden"') && str_contains($h, 'value="system"'), 'only System offered: no selector, a hidden System field');
$h = rivetRmmExecContextField('t', ['system', 'restricted'], 'system');
$ok(str_contains($h, '<select') && str_contains($h, 'value="restricted"') && !str_contains($h, 'value="current_user"') && !str_contains($h, 'name="user_session"'), 'Restricted offered: a selector without Current User and without a session field');
$h = rivetRmmExecContextField('t', ['system', 'restricted', 'current_user'], 'current_user', 'alice', 'execution_context', 'Run as', 'col-md-6', 'The version\'s default');
$ok(str_contains($h, 'value="current_user" selected') && str_contains($h, 'name="user_session"') && str_contains($h, 'value="alice"') && !str_contains($h, '_sess_wrap" hidden') && str_contains($h, 'The version&#039;s default') , 'Current User picked: the session field is shown and filled, with a default option');
$h = rivetRmmExecContextField('t', ['system', 'restricted', 'current_user'], 'system');
$ok(str_contains($h, '_sess_wrap" hidden') && !str_contains($h, '<script'), 'the session field starts hidden and no inline script is used (CSP)');
$h = rivetRmmExecContextField('t', ['system'], '', '', 'execution_context', 'Run as', 'col-md-6', 'default');
$ok($h === '', 'a default-capable form with only System offered shows nothing and posts nothing');
$_POST = ['execution_context' => 'current_user', 'user_session' => '  bob '];
$ok(rivetRmmExecReadPost() === ['execution_context' => 'current_user', 'user_session' => 'bob'], 'a posted Current User context carries its session');
$_POST = ['execution_context' => 'restricted', 'user_session' => 'x'];
$ok(rivetRmmExecReadPost() === ['execution_context' => 'restricted', 'user_session' => null], 'a session is dropped for any other context');
$_POST = ['execution_context' => ''];
$ok(rivetRmmExecReadPost() === [] && rivetRmmExecReadPost('nope') === [], 'an empty or missing context leaves the body alone (the version\'s default applies)');
$_POST = ['execution_context' => 'root'];
$ok(rivetRmmExecReadPost() === [], 'an unknown context is never passed on');
$_POST = [];

// ---------------------------------------------------------------- 5. labels
$ok(str_contains(rivetRmmExecReasonLabel('context_mismatch'), 'not trusted') && rivetRmmExecReasonLabel('execution_suspended') !== 'execution_suspended' && rivetRmmExecReasonLabel('session_ended') !== 'session_ended', 'context_mismatch, execution_suspended and session_ended have labels');
foreach (['context_unavailable', 'context_unsupported', 'session_unavailable', 'identity_failed', 'policy'] as $r) {
    $ok(rivetRmmExecReasonLabel($r) !== $r, "the refusal reason $r has a label");
}
$ok(str_contains(rivetRmmExecStatePill('refused'), 'Refused') && str_contains(rivetRmmExecStatePill('failed', 'context_mismatch'), 'Context mismatch') && rivetRmmExecStatePill('succeeded') === '', 'the pill labels refused and context_mismatch');
$ok(str_contains(rivetRmmScrJobPill('refused'), 'Refused'), 'the script pages label the state refused');
$j = rivetRmmExecJobContext(['execution_context' => 'restricted', 'execution_context_actual' => 'system', 'context_reason' => 'context_mismatch', 'user_session' => null]);
$ok(str_contains($j, 'Restricted') && str_contains($j, 'ran as System') && str_contains($j, 'not trusted'), 'a job page shows requested, actual and the reason');
$ok(rivetRmmExecJobContext(['execution_context' => 'system']) === '', 'a plain System job shows nothing extra');
$ch = rivetRmmExecApprovalChain(['execution_context' => 'system', 'chain' => 'second_final', 'stage' => 1, 'next_stage' => 'final', 'steps' => [['stage' => 'second', 'by' => $tech2, 'at' => null, 'decision' => 'approve']]], [$tech2 => 'Tech Two']);
$ok(str_contains($ch, 'Final approval') && str_contains($ch, 'Tech Two') && str_contains($ch, 'rmm.script.approve_final'), 'the approval view shows the context, the chain, the waiting stage and who approved which');

// ---------------------------------------------------------------- 6. suspension and the legacy script paths
$api = static fn (int $u, string $m, array $seg, array $query = [], ?array $body = null): array => rivetRmmAutoApi($db, $u, 'T', $m, $seg, $query, $body);
$legacy = static fn (int $u = 0): ?string => rivetRmmExecLegacyGate($db, $u, 9810, 9801, 0, 'x80 run', 'tactical_legacy');
$ok($legacy($tech2) === null, 'switch off, nothing suspended: a legacy System run is decided as before');
$r = $api($tech3, 'POST', ['suspensions'], [], ['scope_type' => 'client', 'scope_id' => 9801, 'reason' => 'x80']);
$ok(!$r['ok'] && $r['status'] === 403, 'a technician without rmm.exec.suspend cannot suspend');
$r = $api($ctl, 'POST', ['suspensions'], [], ['scope_type' => 'client', 'scope_id' => 9801, 'reason' => '']);
$ok(!$r['ok'], 'a suspension needs a reason');
$r = $api($admin, 'POST', ['suspensions'], [], ['scope_type' => 'client', 'scope_id' => 9801, 'reason' => 'x80 incident']);
$sid = (int) ($r['data']['suspension']['suspension_id'] ?? 0);
$ok($r['ok'] && $sid > 0, 'an administrator suspends a client');
$ok(str_contains((string) $legacy($tech2), 'suspended') && str_contains((string) rivetRmmExecLegacyGate($db, 0, 9810, 9801, 0, 'automation', 'automation'), 'suspended'), 'a suspension stops the legacy Tactical path and the automation path');
$ok((int) $one("SELECT COUNT(*) FROM audit_events WHERE event_type = 'rmm.exec.run_refused' AND metadata_json LIKE '%tactical_legacy%'") >= 1, 'the refusal is in the execution audit trail');
$GLOBALS['session_user_id'] = $admin;
$ok(str_contains(rivetRmmExecDeviceBanner($dev), 'suspended'), 'a device page shows the suspension banner');
$ok(str_contains(rivetRmmExecDeviceBanner($dev), 'x80 incident'), 'the banner carries the reason');
$r = $api($admin, 'GET', ['suspensions']);
$ok($r['ok'] && count((array) $r['data']['data']) === 1, 'the suspension is listed');
$r = $api($tech3, 'POST', ['suspensions', $sid, 'resume'], [], ['reason' => 'x']);
$ok(!$r['ok'] && $r['status'] === 403, 'a technician cannot resume');
$r = $api($ctl, 'POST', ['suspensions', $sid, 'resume'], [], ['reason' => 'all clear']);
$ok($r['ok'], 'a holder of execution control resumes it, with a reason');
$ok($legacy($tech2) === null, 'after the resume the legacy path runs again');
// the switch on: the chain cannot be followed by a Tactical run
$r = $api($tech3, 'PUT', ['exec_policy'], [], ['client_id' => 0, 'exec_approval_enforcement' => true]);
$ok(!$r['ok'], 'a technician cannot turn the switch on');
$r = $api($admin, 'PUT', ['exec_policy'], [], ['client_id' => 0, 'exec_approval_enforcement' => true]);
$ok($r['ok'], 'an administrator turns exec_approval_enforcement on');
$ok(str_contains((string) $legacy($tech2), 'approval chain') && str_contains((string) rivetRmmExecLegacyGate($db, 0, 9810, 9801, 0, 'automation', 'automation'), 'approval chain'), 'switch on: the legacy Tactical and automation paths are refused');
$ok((int) $one("SELECT COUNT(*) FROM audit_events WHERE event_type = 'rmm.exec.policy_changed'") >= 1, 'the policy change is audited');
$r = $api($admin, 'PUT', ['exec_policy'], [], ['client_id' => 0, 'exec_approval_enforcement' => false]);
$ok($r['ok'] && $legacy($tech2) === null, 'switched off again: the legacy path is as before');

// the call sites: the gate comes before the vendor call, and the saved-script text is read by Core only
foreach (['agent/post/rmm_script_run.php' => 'runScript(', 'includes/automation_functions.php' => 'runScript(', 'agent/post/rmm_action.php' => 'runCommand('] as $file => $call) {
    $t = $src($file);
    $g = strpos($t, 'rivetRmmExecLegacyGate(');
    $c = strpos($t, '->' . $call);
    $ok($g !== false && $c !== false && $g < $c, "$file: the execution gate comes before the vendor call");
}
$callers = [];
$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = (string) $f;
    if (!str_ends_with($path, '.php') || str_contains($path, '/vendor/') || str_contains($path, '/tests/') || str_contains($path, '/backups/') || str_contains($path, '/uploads/') || str_contains($path, '/node_modules/')) { continue; }
    if (str_contains((string) file_get_contents($path), 'savedPowerShellScript(') && !str_ends_with($path, 'EndpointBridge.php')) { $callers[] = $path; }
}
$ok($callers === [], 'nothing in the edition calls savedPowerShellScript() (only Core reads it, inside submitJob)');

// ---------------------------------------------------------------- 7. the pages
$GLOBALS['session_user_id'] = $admin;
$ctx = ['uid' => $admin, 'name' => 'Admin', 'csrf' => 'tok', 'perm' => rivetRmmAutoPerm($db, $admin), 'mysqli' => $db];
$page = rivetRmmExecControlPage(rivetRmmExecControlView($ctx), $ctx);
$ok(str_contains($page, 'Execution control') && str_contains($page, 'exec_approval_enforcement') && str_contains($page, 'cannot follow the chain') && str_contains($page, 'name="reason"'), 'the control page shows the switch, its warning and the suspend form with a reason');
$ctx2 = ['uid' => $ctl, 'name' => 'Ctl', 'csrf' => 'tok', 'perm' => rivetRmmAutoPerm($db, $ctl), 'mysqli' => $db];
$page2 = rivetRmmExecControlPage(rivetRmmExecControlView($ctx2), $ctx2);
$ok(!str_contains($page2, 'exec_approval_enforcement') && str_contains($page2, 'value="suspend"'), 'execution control without rmm.admin: suspension controls, no policy switch');
$ctx3 = ['uid' => $viewer, 'name' => 'V', 'csrf' => 'tok', 'perm' => rivetRmmAutoPerm($db, $viewer), 'mysqli' => $db];
$page3 = rivetRmmExecControlPage(rivetRmmExecControlView($ctx3), $ctx3);
$ok(!str_contains($page3, 'value="suspend"') && str_contains($page3, 'cannot suspend'), 'a viewer sees the list but no suspend controls');
$audit = rivetRmmExecAuditPage(rivetRmmExecAuditView($ctx, []), $ctx);
$ok(str_contains($audit, 'Execution audit') && str_contains($audit, 'Execution suspended') && str_contains($audit, 'Execution resumed') && str_contains($audit, 'Run refused'), 'the audit page lists the suspension, the resume and the refusals, read-only');
$ok(!str_contains($audit, '<form method="post"'), 'the audit page has no write form');
$av = rivetRmmExecAuditView($ctx, ['event' => 'suspended']);
$ok($av['error'] === '' && $av['total'] >= 1 && count(array_filter($av['rows'], fn ($r) => $r['event'] !== 'suspended')) === 0, 'the audit filters by event');
$ctxv = ['uid' => $viewer, 'name' => 'V', 'csrf' => 't', 'perm' => rivetRmmAutoPerm($db, $viewer), 'mysqli' => $db];
$ok(rivetRmmExecAuditView($ctxv, [])['error'] !== '', 'a role without rmm.audit.read gets a refusal from Core');
$nav = rivetRmmAutoNav($admin);
$ok(in_array('/agent/rmm_exec_control.php', array_column($nav, 'href'), true) && in_array('/agent/rmm_exec_audit.php', array_column($nav, 'href'), true), 'the Endpoints menu lists both pages for an administrator');
$ok(!in_array('/agent/rmm_exec_audit.php', array_column(rivetRmmAutoNav($viewer), 'href'), true), 'and hides the audit from a role without the ability');
$ok(str_contains($src('includes/rmm_ui_render.php'), "'refused' => ['crit', 'Refused']"), 'the device Jobs card labels a refused job');

// ---------------------------------------------------------------- 8. the audit service and the retention floor
$svc = \ITFlow\Audit\AuditService::coreService($db);
$ok($svc instanceof \RivetCore\Audit\AuditService, 'the edition builds RivetCore\'s AuditService for the module');
$ok(str_contains($src('includes/rmm_bootstrap.php'), "\$options['audit_service']"), 'the module is built with the audit_service option');
$cron = $src('cron/cron.php');
$ok(str_contains($cron, 'withAuditFloor(rivetRmmModule($mysqli)->execAuditRetentionDays())') && strpos($cron, 'withAuditFloor') < strpos($cron, '$retention_service->prune('), 'the audit-pruning cron applies withAuditFloor() before pruning');
$ok($rmm->execAuditRetentionDays() >= 30, 'the execution trail floor is at least 30 days');
