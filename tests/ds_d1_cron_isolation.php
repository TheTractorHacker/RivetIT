<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * IT-DS-7 / 11 / 12 / 13 / 31 / 46 / 128 / 168: cron/cron.php keeps running when a row or a section misbehaves.
 *   - pure helpers (includes/cron_guard.php): frequency -> next run, newest Comet job per device, safe automation action
 *   - the REAL cron/cron.php, run twice in a throwaway copy of this tree against a SCRATCH database:
 *       an unknown recurring-ticket frequency raises no ticket, no mail, and does not stop the later sections (platform tasks line);
 *       a valid recurring ticket is raised exactly once per due day and its next run advances;
 *       a contact of another department is dropped from the recurring ticket.
 *   - static: the legacy webhook branch no longer uses file_get_contents / $http_response_header
 *
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... RIVETIT_TEST_VENDOR=/path/to/vendor php tests/ds_d1_cron_isolation.php
 * The scratch database must hold this app's schema (db.sql) plus companies/settings row 1 with config_enable_cron = 1 and a timezone.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') { fwrite(STDERR, "set RIVETIT_TEST_DB=1\n"); exit(2); }
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$root = dirname(__DIR__);
require_once $root . '/includes/cron_guard.php';

// ---------------------------------------------------------------- pure helpers
$base = new DateTimeImmutable('2026-01-31');
$ok(cronRecurringNextRun('weekly', $base) === '2026-02-07', 'weekly = +1 week');
$ok(cronRecurringNextRun('  Three Days ', $base) === '2026-02-03', 'case and spaces normalised');
$ok(cronRecurringNextRun('biweekly', $base) === '2026-02-14' && cronRecurringNextRun('annually', $base) === '2027-01-31', 'biweekly, annually');
foreach (['daily', '', 'Hourly', 'every day', '0', 'weekly;drop'] as $bad) {
    $ok(cronRecurringNextRun($bad, $base) === null, 'unknown frequency ' . json_encode($bad) . ' is null (never a stale or fatal value)');
}
$jobs = [
    ['Username' => 'a', 'DeviceID' => 'd1', 'StartTime' => 100, 'Status' => 5000],
    ['Username' => 'a', 'DeviceID' => 'd1', 'StartTime' => 200, 'Status' => 6000],
    ['Username' => 'a', 'DeviceID' => 'd2', 'StartTime' => 50,  'Status' => 7000],
    'junk',
];
$new = cronNewestJobPerDevice($jobs);
$byDev = []; foreach ($new as $j) { $byDev[$j['DeviceID']] = $j['StartTime']; }
$ok(count($new) === 2 && $byDev['d1'] === 200 && $byDev['d2'] === 50, 'comet: only the newest job per device survives (failed-then-success no longer replays)');

function automationExecuteAction($mysqli, array $action, array &$context, array $rule): ?string { if (($action['boom'] ?? false)) { throw new mysqli_sql_exception('ticket_reply_by'); } $context['n'] = ($context['n'] ?? 0) + 1; return 'ok'; }
$ctx = [];
$ok(cronSafeAutomationAction(null, ['boom' => true], $ctx, ['rule_id' => 3]) === null, 'automation: a throwing action is swallowed and logged');
$ok(cronSafeAutomationAction(null, [], $ctx, ['rule_id' => 3]) === 'ok' && $ctx['n'] === 1, 'automation: a good action still runs and updates the context by reference');

// ---------------------------------------------------------------- static checks on cron.php
$cron = file_get_contents($root . '/cron/cron.php');
$ok(strpos($cron, '$next_run->format') === false, 'cron.php: no unguarded $next_run->format()');
$ok(strpos($cron, 'http_response_header') === false && strpos($cron, 'file_get_contents($wq_url') === false, 'cron.php: legacy webhook branch no longer reads a stale $http_response_header or follows redirects (IT-DS-46, IT-DS-128)');
$ok(substr_count($cron, 'cronSectionFailed(') >= 15, 'cron.php: every section is isolated (' . substr_count($cron, 'cronSectionFailed(') . ' guards)');
$ok(strpos($cron, "empty(\$_SERVER['DOCUMENT_ROOT'])") !== false, 'cron.php: DOCUMENT_ROOT is set for includes/comet.php (IT-DS-12)');

// ---------------------------------------------------------------- the real cron.php on a scratch DB
$vendor = (string) getenv('RIVETIT_TEST_VENDOR');
if ($vendor === '' || !is_dir($vendor)) { echo "SKIP  integration run (set RIVETIT_TEST_VENDOR)\n"; exit($fails ? 1 : 0); }
$app = sys_get_temp_dir() . '/ds_d1_cron_' . bin2hex(random_bytes(4));
mkdir($app, 0700);
register_shutdown_function(function () use ($app) { exec('rm -rf ' . escapeshellarg($app)); });
exec('rsync -a --exclude .git --exclude vendor --exclude uploads --exclude backups --exclude node_modules ' . escapeshellarg($root . '/') . ' ' . escapeshellarg($app . '/') . ' 2>&1', $o, $rc);
exec('cp -r ' . escapeshellarg($vendor) . ' ' . escapeshellarg($app . '/vendor'));
$h = 'localhost'; $u = (string) getenv('RIVETIT_TEST_DB_USER'); $p = (string) getenv('RIVETIT_TEST_DB_PASS'); $d = (string) getenv('RIVETIT_TEST_DB_NAME');
file_put_contents($app . '/config.php', "<?php\n\$dbhost = " . var_export($h, true) . ";\n\$dbusername = " . var_export($u, true) . ";\n\$dbpassword = " . var_export($p, true) . ";\n\$database = " . var_export($d, true) . ";\n\$mysqli = mysqli_connect(\$dbhost, \$dbusername, \$dbpassword, \$database) or die('db');\n\$config_app_name = 'Scratch';\n\$config_base_url = 'scratch.invalid';\n\$config_https_only = FALSE;\n\$repo_branch = 'beta';\n\$installation_id = 'scratch';\n\$config_enable_setup = 0;\n\$config_settings_enc_key = 'base64:' . base64_encode(str_repeat('k', 32));\n");
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli($h, $u, $p, $d);
$db->query("SET SESSION sql_mode=''");
$q = fn (string $sql) => $db->query($sql);
$one = fn (string $sql) => ($r = $db->query($sql)) ? ($r->fetch_row()[0] ?? null) : null;
foreach (['recurring_tickets', 'tickets', 'email_queue', 'contacts', 'clients', 'app_logs'] as $t) { $q("DELETE FROM $t"); }
$q("UPDATE settings SET config_enable_cron = 1, config_ticket_next_number = 1, config_timezone = 'UTC' WHERE company_id = 1");
$q("SET time_zone = '+00:00'");   // the same "today" as cron.php, which runs on the company clock
$q("INSERT INTO clients SET client_id = 1, client_name = 'Dept A'");
$q("INSERT INTO clients SET client_id = 2, client_name = 'Dept B'");
$q("INSERT INTO contacts SET contact_id = 1, contact_name = 'A One', contact_email = 'a1@example.test', contact_client_id = 1");
$q("INSERT INTO contacts SET contact_id = 2, contact_name = 'B One', contact_email = 'b1@example.test', contact_client_id = 2");
$today = (string) $one("SELECT CURDATE()");
$mk = function (int $id, string $subj, string $freq, int $contact) use ($q, $today) {
    $q("INSERT INTO recurring_tickets SET recurring_ticket_id = $id, recurring_ticket_subject = '$subj', recurring_ticket_details = 'x', recurring_ticket_priority = 'Low', recurring_ticket_frequency = '$freq', recurring_ticket_start_date = '$today', recurring_ticket_next_run = '$today', recurring_ticket_client_id = 1, recurring_ticket_contact_id = $contact");
};
$mk(1, 'Crafted', 'Daily', 1);         // the launch-blocker row: not a frequency the form offers
$mk(2, 'Weekly check', 'Weekly', 1);   // a good row AFTER the bad one
$mk(3, 'Moved contact', 'Monthly', 2); // contact belongs to another department

$run = function () use ($app): array {
    $cmd = 'cd ' . escapeshellarg($app . '/cron') . ' && php cron.php 2>&1';
    exec($cmd, $out, $code);
    return [$code, implode("\n", $out)];
};
[$c1, $o1] = $run();
[$c2, $o2] = $run();
$ok($c1 === 0 && $c2 === 0, "cron.php exits 0 on both runs (codes $c1, $c2)");
$ok(strpos($o1, 'Fatal error') === false && strpos($o2, 'Fatal error') === false, 'no PHP fatal on either run');
$ok((int) $one("SELECT COUNT(*) FROM app_logs WHERE app_log_category = 'Cron' AND app_log_details = 'Cron executed successfully'") === 2, 'cron ran to its last line on both runs (the closing log line is written twice)');
$ok((int) $one("SELECT COUNT(*) FROM tickets WHERE ticket_subject = 'Crafted'") === 0, 'the crafted-frequency row raised no ticket (and so no duplicate per run)');
$ok((int) $one("SELECT COUNT(*) FROM tickets WHERE ticket_subject = 'Weekly check'") === 1, 'the valid row raised exactly one ticket over two runs');
$ok($one("SELECT recurring_ticket_next_run FROM recurring_tickets WHERE recurring_ticket_id = 2") === date('Y-m-d', strtotime($today . ' +1 week')), 'the valid row advanced to +1 week');
$ok($one("SELECT recurring_ticket_next_run FROM recurring_tickets WHERE recurring_ticket_id = 1") === $today, 'the crafted row is left alone (visible, not silently rewritten)');
$ok((int) $one("SELECT COUNT(*) FROM tickets WHERE ticket_subject = 'Moved contact' AND ticket_contact_id = 0 AND ticket_client_id = 1") === 1, 'a contact from another department is not attached to the ticket (IT-DS-168)');
$ok((int) $one("SELECT COUNT(*) FROM app_logs WHERE app_log_category = 'Cron' AND app_log_type = 'error' AND app_log_details LIKE '%unknown frequency%'") >= 1, 'the skipped row is logged');

$q("DELETE FROM recurring_tickets"); $q("DELETE FROM tickets"); $q("DELETE FROM contacts"); $q("DELETE FROM clients"); $q("DELETE FROM email_queue");
echo $fails ? "\nFAILED: $fails\n" : "\nOK\n";
exit($fails ? 1 : 0);
