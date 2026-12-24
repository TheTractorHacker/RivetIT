<?php
/*
 * The RivetIT side of the RivetCore rc.93 changes, against real Core on a SCRATCH database (tests/endpoint_agent_lib.php): archived departments, a run that
 * reaches nobody, "also when a computer starts" and the time zone of a schedule, "not reported" scan counts, ClamAV reason texts and a lost transaction.
 */
require_once __DIR__ . '/support/test_bootstrap.php';
require __DIR__ . '/endpoint_agent_lib.php';
require_once __DIR__ . '/support/rmm_ui_seed.php';
ea_start_server();
$S = rmm_ui_seed(false);
rmm_ui_seed_phase23($S);
require_once "$root/includes/rmm_automation.php";
require_once "$root/includes/rmm_scr_ui.php";
require_once "$root/includes/security_status.php";
require_once "$root/includes/security_pages.php";
require_once "$root/includes/event_bus.php";
require_once "$root/includes/rmm_exec_ui.php";
require_once "$root/includes/rmm_auto_install_ui.php";

$api = static fn (string $m, array $seg, ?array $body = null): array => rivetRmmAutoApi($db, 1, 'admin', $m, $seg, [], $body);
$win = $S['dev']['WIN1'];
$client = (int) $one("SELECT client_id FROM endpoint_agent_devices WHERE device_id = $win");
$s = $api('POST', ['scripts'], ['name' => 'Kiosk reset', 'language' => 'powershell', 'body' => 'Get-Date', 'params' => []]);
$sid = (int) ($s['data']['script']['script_id'] ?? 0);
$ok($sid > 0, 'a script is published (' . ($s['error'] ?? '') . ')');

// a new schedule: the company zone goes with the cron, "also when a computer starts" is off unless ticked
$tz = 'America/Chicago';
$tm = rivetSchedTimingFromPost(['when' => 'daily', 'at' => '05:00'], $tz, null, ['zone' => true]);
$new = ['name' => 'Morning', 'library_script_id' => $sid, 'target' => ['type' => 'all', 'id' => 0], 'enabled' => true] + $tm['timing'];
$r = $api('POST', ['schedules'], $new);
$id = (int) ($r['data']['schedule']['schedule_id'] ?? 0);
$sch = (array) ($r['data']['schedule'] ?? []);
$ok($id > 0 && ($sch['timezone'] ?? '') === $tz && ($sch['cron'] ?? '') === '0 5 * * *' && empty($sch['on_start']), 'saved on the company clock with its zone, not at computer start (' . ($r['error'] ?? '') . ')');
$ok(str_contains(rivetRmmScrCadence(['on_start' => true] + $sch), 'and when a computer starts'), 'the cadence says so when ticked');
$r = $api('PATCH', ['schedules', $id], ['on_start' => true]);
$ok($r['ok'] && !empty($api('GET', ['schedules', $id])['data']['schedule']['on_start']), '"Also when a computer starts" is stored (' . ($r['error'] ?? '') . ')');

// archived department
$tenancy = new \ITFlow\Core\Adapter\Endpoint\EndpointTenancy(new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($db));
$ok(!in_array($client, $tenancy->archivedClientIds(), true), 'not archived yet');
$before = (int) $api('GET', ['schedules', $id])['data']['schedule']['device_count'];
$q("UPDATE clients SET client_archived_at = NOW() WHERE client_id = $client");
// Core asks for the archived departments once per request: a new connection gets a new module, like the next page load
$db2 = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
$db2->query("SET SESSION sql_mode=''");
$before_api = $api;
$api = static fn (string $m, array $seg, ?array $body = null): array => rivetRmmAutoApi($db2, 1, 'admin', $m, $seg, [], $body);
$ok(in_array($client, $tenancy->archivedClientIds(), true), 'the adapter names the archived department');
$ok($before > 0 && (int) $api('GET', ['schedules', $id])['data']['schedule']['device_count'] < $before, 'Core leaves its computers out of the schedule');
$r = $api('POST', ['runs'], ['library_script_id' => $sid, 'target' => ['type' => 'all', 'id' => 0], 'params' => (object) [], 'confirm' => true]);
$shown = $r['ok'] ? rivetRmmScrNobodySentence((array) $r['data']) : (string) rivetRmmScrWithDetail($r)['error'];
$ok((int) ($r['data']['created'] ?? 0) === 0 && str_contains($shown, 'No computer of this target can run the script'), 'a run that reaches nobody says why: ' . $shown);

// last_result on the schedule page (a run record is needed first)
$q("INSERT INTO rmm_schedule_runs SET schedule_id = $id, slot_at = UTC_TIMESTAMP(), started_at = UTC_TIMESTAMP()");
$d = $api('GET', ['schedules', $id])['data'];
$note = rivetRmmScrLastResultNote($d['last_result'] ?? null);
$ok(str_contains($note, 'id="sch-last-result"') && str_contains($note, 'archived'), 'the schedule page shows Core\'s last_result: ' . strip_tags($note));
$ok(rivetRmmScrLastResultNote(null) === '', 'nothing for a schedule that never ran');
$q("UPDATE clients SET client_archived_at = NULL WHERE client_id = $client");
$api = $before_api;

// a run of the timetable that nobody could run, and "Run now" for a script no chosen computer can run
$sh = $api('POST', ['scripts'], ['name' => 'Linux tidy', 'language' => 'bash', 'body' => 'true', 'params' => []]);
$shId = (int) ($sh['data']['script']['script_id'] ?? 0);
$r = $api('POST', ['schedules'], ['name' => 'Wrong OS', 'library_script_id' => $shId, 'target' => ['type' => 'device', 'id' => $win], 'enabled' => true, 'kind' => 'interval', 'interval_s' => 3600]);
$wid = (int) ($r['data']['schedule']['schedule_id'] ?? 0);
$q("INSERT INTO rmm_schedule_runs SET schedule_id = $wid, slot_at = UTC_TIMESTAMP(), started_at = UTC_TIMESTAMP(), finished_at = UTC_TIMESTAMP(), state = 'done'");
$ctx = ['mysqli' => $db, 'uid' => 1, 'name' => 'admin', 'csrf' => 'tok', 'perm' => ['admin' => true, 'run_script' => true, 'run_saved' => true]];
$vm = rivetRmmScrScheduleDetail($ctx, ['schedule_id' => $wid]);
$html = rivetRmmScrScheduleDetailPage($vm, $ctx);
$ok((int) ($vm['run_now']['can_run'] ?? -1) === 0 && !str_contains($html, 'value="run_schedule_now"') && str_contains($html, 'id="sch-no-run-now"') && str_contains($html, 'operating system'), '"Run now" is not offered and the page says why');
$ok(str_contains($html, 'Nothing ran') && !str_contains($html, '>Done<'), 'the run that queued nothing says "Nothing ran"');
$list = rivetRmmScrSchedulesView($ctx, []);
foreach ($list['items'] as &$item) {
    if ((int) $item['schedule_id'] === $wid) {   // the run above was inserted by hand: give the row the time the scheduler would have set
        $item['last_run_at'] = '2026-01-01T00:00:00Z';
        $d = $api('GET', ['schedules', $wid])['data'];
        [$item['last_run'], $item['last_result']] = [$d['runs'][0], $d['last_result']];
    }
}
unset($item);
$lh = rivetRmmScrSchedulesPage($list, $ctx);
$ok(str_contains($lh, 'Nothing ran') && str_contains($lh, 'Last run: No computer of this target can run the script') && str_contains($lh, 'words-whole'), 'the list says so too');
$ok(substr_count($html, 'No computer of this target can run the script') >= 1 && !str_contains($html, 'id="sch-last-result"'), 'one warning about nobody, not two');
$ok(str_contains(rivetRmmScrCadenceHtml(['kind' => 'cron', 'cron' => '0 5 * * *', 'timezone' => 'Europe/Berlin']), '<span class="text-nowrap">'), 'the zone name cannot break inside');
$ok(rivetRmmArchivedUnknown($db) === [], 'nothing stopped');
$q("INSERT INTO rmm_scheduler_watch (id, last_pass_at) VALUES (4, UTC_TIMESTAMP())");
$ok(count(rivetRmmArchivedUnknown($db)) === 1 && str_contains(rivetRmmArchivedUnknown($db)[0], 'Software deployment is stopped') && str_contains(rivetRmmScrSchedulesPage($list, $ctx), 'Software deployment is stopped'), 'a stopped scheduler is shown');
$q('DELETE FROM rmm_scheduler_watch WHERE id = 4');
$ok(rivetRmmExecReasonLabel('client_archived') === 'The department is archived' && rivetRmmAutoInstReason('not installed: the client is archived') === 'not installed: the department is archived', 'the archived reasons read as sentences');
$ok(rivetSchedTargetPhrase('group', '') === 'the chosen computers', 'no group yet: no "on the group ."');

// ClamAV
$ok(rivetSecScanUncounted(['kind' => 'scan', 'scanned_files' => null, 'infected_files' => 0]), 'an applied scan without a count is "not reported"');
$ok(!rivetSecScanUncounted(['kind' => 'scan', 'scanned_files' => null, 'infected_files' => null]) && !rivetSecScanUncounted(['kind' => 'scan', 'scanned_files' => 3, 'infected_files' => 0]), 'not for a waiting or a counted scan');
foreach (['restore_incomplete', 'permissions_not_restored'] as $code) {
    $said = 'restore refused, its permissions could not be given; restore again';
    $ok(rivetSecJobReason(['state' => 'failed', 'reason' => '', 'output' => json_encode(['ok' => false, 'error' => $code, 'message' => $said]), 'exit_code' => 1]) === $said, "$code: the agent's sentence is shown");
}
$ok(rivetSecJobReason(['state' => 'failed', 'reason' => '', 'output' => '{"error":"Plain words.","message":"other"}', 'exit_code' => 1]) === 'Plain words.', 'a sentence in error stays');

// A REAL deadlock, so that the database really ends the transaction: another connection holds what a trigger on audit_events needs, and waits for what
// the caller holds. The other one has changed more rows, so the database gives up on the caller.
$conn = \ITFlow\Database\Connection::get();
$GLOBALS['mysqli'] = $mysqli = $conn;   // logAction writes on the global connection, the audit on Connection::get(): one connection in the app
$q('CREATE TABLE rc93_lock (id int PRIMARY KEY, n int NOT NULL DEFAULT 0) ENGINE=InnoDB');
$q('INSERT INTO rc93_lock (id) VALUES (1), (2)');
$q('CREATE TABLE rc93_heavy (id int PRIMARY KEY, n int NOT NULL DEFAULT 0) ENGINE=InnoDB');
$q('INSERT INTO rc93_heavy (id) SELECT seq FROM seq_1_to_500');
$other = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
$deadlocking = static function (callable $call) use ($conn, $other): callable {
    return static function () use ($call, $conn, $other): void {
        $conn->query('SET SESSION innodb_lock_wait_timeout = 5');
        $other->query('SET SESSION innodb_lock_wait_timeout = 5');
        $other->begin_transaction();
        $other->query('UPDATE rc93_heavy SET n = n + 1');
        $other->query('UPDATE rc93_lock SET n = n + 1 WHERE id = 2');
        $conn->query('UPDATE rc93_lock SET n = n + 1 WHERE id = 1');
        $other->query('UPDATE rc93_lock SET n = n + 1 WHERE id = 1', MYSQLI_ASYNC);
        usleep(300000);
        try {
            $call();
        } finally {
            try { $other->reap_async_query(); } catch (\Throwable) { }
            $other->rollback();
        }
    };
};
$ways = [
    'inside a Core transaction' => static fn (callable $c) => (new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($conn))->transaction($c),
    'inside a transaction opened on mysqli' => static function (callable $c) use ($conn): void {
        $conn->begin_transaction();
        try { $c(); } finally { $conn->rollback(); }
    },
];
$calls = ['rivetAudit' => static fn () => rivetAudit('test.lost', 1, 'test', 1, 'test', 'x'), 'logAction' => static fn () => logAction('Settings', 'Edit', 'x'),
    'an audit-only catch (reauth)' => static function (): void { require_once __DIR__ . '/../includes/reauth_throttle.php'; reauthRecordFailure(1, 'test'); }];
$lost = static function (callable $run, callable $call) use ($deadlocking): bool {
    try {
        $run($deadlocking($call));
    } catch (\RivetCore\Database\TransactionLostException) {
        return true;
    } catch (\Throwable $e) {
        echo get_class($e) . ': ' . $e->getMessage() . "\n";
    }

    return false;
};
$q('CREATE TRIGGER rc93_lost BEFORE INSERT ON audit_events FOR EACH ROW UPDATE rc93_lock SET n = n + 1 WHERE id = 2');
foreach ($ways as $way => $run) {
    foreach ($calls as $name => $call) {
        $ok($lost($run, $call), "$name lets TransactionLostException pass $way");
    }
}
$q('DROP TRIGGER rc93_lost');
// the chain seal is RivetIT's own write after Core's: a transaction lost there is reported too
\ITFlow\Platform\PlatformSettings::set($conn, 'audit_chain_seal_enabled', '1');
$q('CREATE TRIGGER rc93_seal BEFORE UPDATE ON audit_events FOR EACH ROW UPDATE rc93_lock SET n = n + 1 WHERE id = 2');
$ok($lost($ways['inside a transaction opened on mysqli'], $calls['rivetAudit']), 'a transaction lost while the chain is sealed is reported');
$q('DROP TRIGGER rc93_seal');
$q("CREATE TRIGGER rc93_soft BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
$quiet = true;
try { rivetAudit('test.soft', 1, 'test', 1, 'test', 'x'); $conn->begin_transaction(); rivetAudit('test.soft', 1, 'test', 1, 'test', 'x'); $conn->rollback(); } catch (\Throwable) { $quiet = false; }
$ok($quiet, 'an audit write that fails and leaves the transaction open is still tolerated');
$q('DROP TRIGGER rc93_soft');
// an audit entry written inside the caller's transaction does not commit it
$conn->begin_transaction();
$conn->query("INSERT INTO rc93_lock (id) VALUES (77)");
rivetAudit('test.join', 1, 'test', 1, 'test', 'x');
logAction('Settings', 'Edit', 'x');
$conn->rollback();
$ok((int) $one('SELECT COUNT(*) FROM rc93_lock WHERE id = 77') === 0, 'audit entries join the caller\'s transaction and leave it uncommitted');
$a1 = new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($conn);
$a2 = new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($conn);
$ok($a1->inTransaction() === false && $a1->transaction(static fn () => $a2->inTransaction()) === true && $a2->inTransaction() === false, 'two adapters on one connection agree about the transaction');
// asking whether a transaction is open leaves a read only session read only
$conn->query('SET SESSION TRANSACTION READ ONLY');
$a1->inTransaction();
$refused = false;
try { $refused = $conn->query('INSERT INTO rc93_lock (id) VALUES (78)') === false; } catch (\mysqli_sql_exception) { $refused = true; }
$conn->query('SET SESSION TRANSACTION READ WRITE');
$ok($refused, 'a read only session stays read only');
// the editor's hint about a param() block the installed agent ignores
foreach (["param($a)", "  Param (\n[string]$a)", "# note\n<#\n help\n#>\nusing namespace System.IO\n[CmdletBinding()]\nparam()", "[Diagnostics.CodeAnalysis.SuppressMessageAttribute('x', '')]\nparam($a)"] as $body) {
    $ok(rivetRmmScrHasParamBlock($body), 'a param block at the top: ' . json_encode($body));
}
foreach (["Get-Date", "function f { param($a) }", "# param($a)\nGet-Date", "<# param($a) #>\nGet-Date", "$x = 1\nparam($x)", ''] as $body) {
    $ok(!rivetRmmScrHasParamBlock($body), 'no param block at the top: ' . json_encode($body));
}
$ed = ['script_id' => 1, 'name' => 'x', 'language' => 'powershell', 'current' => ['body' => 'param($a)']];
$editor = static fn (array $s): string => rivetRmmScrEditor($s, 'tok', ['mysqli' => $db, 'uid' => 1, 'perm' => ['admin' => true, 'run_script' => true, 'run_saved' => true]]);
$ok(preg_match('/mt-2" id="scr_param_hint"/', $editor($ed)) === 1, 'the editor shows the hint');
$ok(str_contains($editor(['current' => ['body' => 'Get-Date']] + $ed), 'd-none" id="scr_param_hint"') && str_contains($editor(['language' => 'bash'] + $ed), 'd-none" id="scr_param_hint"'), 'and only then, and only for PowerShell');

exit($fails ? 1 : 0);
