<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
// CI-EMPTY-DB: needs a database with no tables (it creates its own)
/* RR4-7: EVERY reveal path takes the per-user GET_LOCK (RR3-6), not only the guard and the bulk export. A per-row list reveal (vaultReveal) racing a
 * bulk export (limit 30, N = 10, user already at 20) and other reveals never takes the total past 30; a control run with the lock stubbed out shows
 * the overshoot. Source checks cover the API reveal (api/v1/credentials.php) and the share-link reveal (agent/ajax.php).
 * Private scratch DB: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root]. Creates and drops its own tables. */
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$connect = static fn () => mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);

if (($role = getenv('RR4_CHILD')) !== false && $role !== '') {
    [$mode, $variant] = explode(':', $role);
    $db = $connect();
    $GLOBALS['rr4db'] = $db;
    if ($variant === 'nolock') {   // control: what the per-row / API paths did before RR4-7 (and everything before RR3-6)
        function vaultRevealLockAcquire(\mysqli $m, int $u, int $t = 3): bool { return true; }
        function vaultRevealLockRelease(\mysqli $m, int $u): void {}
    }
    function decryptCredentialEntry($stored, $id, $field) { return 'plain-' . $field; }
    function logAction(...$a): void {}
    eval('namespace ITFlow\Audit; class AuditService { public static function record(string $type, int $actor, string $ot, int $oid, string $action, string $summary = "", array $meta = []): void { if ($type === "vault.credential_revealed") { usleep(20000); $GLOBALS["rr4db"]->query("INSERT INTO audit_events SET event_type = \'vault.credential_revealed\', actor_user_id = $actor, action = \'$action\'"); } } }');
    require_once $root . '/includes/vault_reveal.php';
    require_once $root . '/includes/vault_page_gate.php';
    require_once $root . '/includes/vault_reveal_guard.php';
    $start = (float) getenv('RR4_START');
    while (microtime(true) < $start) { usleep(500); }
    if ($mode === 'export') {
        $creds = []; for ($i = 1; $i <= 10; $i++) { $creds[] = ['id' => $i, 'client_id' => 1]; }
        $actor = ['id' => 7, 'name' => 'Pat', 'is_admin' => true, 'has_password' => true];
        $rec = function (string $s, array $m) use ($db): void {
            if (($m['mode'] ?? '') === 'export') { $db->query("INSERT INTO audit_events SET event_type = 'vault.credential_revealed', actor_user_id = 7, action = 'export'"); usleep(15000); }
        };
        $r = vaultBulkExportGateCore($db, ['vault_stepup_at' => time() - 60], $actor, $creds, 'credential_csv_export', 15, 30, time(), $rec, static fn (int $c): bool => true, static function (string $m): void {});
        echo $r['allowed'] ? "GRANTED\n" : 'DENIED ' . $r['reason'] . "\n";
    } else {   // the per-row list reveal, the real vaultReveal()
        $session = ['vault_stepup_at' => time() - 60];
        $r = vaultReveal($db, $session, ['id' => 7, 'name' => 'Pat', 'is_admin' => true, 'perm' => 3, 'has_password' => true], ['credential_id' => 1, 'field' => 'password', 'mode' => 'reveal']);
        echo $r['status'] === 200 ? "GRANTED\n" : 'DENIED ' . $r['status'] . "\n";
    }
    exit(0);
}

$db = $connect();
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$db->query('DROP TABLE IF EXISTS audit_events'); $db->query('DROP TABLE IF EXISTS credentials');
$db->query("CREATE TABLE audit_events (audit_id INT AUTO_INCREMENT PRIMARY KEY, event_type VARCHAR(100) NOT NULL, actor_user_id INT, action VARCHAR(50) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT current_timestamp(), KEY(event_type, created_at))");
$db->query("CREATE TABLE credentials (credential_id INT PRIMARY KEY, credential_name VARCHAR(100), credential_client_id INT, credential_username TEXT, credential_password TEXT, credential_archived_at DATETIME NULL)");
$db->query("INSERT INTO credentials VALUES (1, 'srv', 1, 'u', 'p', NULL)");
$round = function (string $variant, int $reveals) use ($db): array {
    $db->query('DELETE FROM audit_events');
    for ($i = 0; $i < 20; $i++) { $db->query("INSERT INTO audit_events SET event_type = 'vault.credential_revealed', actor_user_id = 7, action = 'reveal'"); }
    $start = microtime(true) + 1.5;
    $procs = [];
    foreach (array_merge(['export'], array_fill(0, $reveals, 'row')) as $mode) {
        $env = ['PATH' => (string) getenv('PATH'), 'RR4_CHILD' => "$mode:$variant", 'RR4_START' => sprintf('%.4f', $start), 'DSC_DB' => (string) getenv('DSC_DB'), 'DSC_SOCK' => (string) getenv('DSC_SOCK'), 'DSC_USER' => (string) (getenv('DSC_USER') ?: 'root'), 'DSC_PASS' => (string) getenv('DSC_PASS'), 'RIVETIT_KEYFILE' => (string) getenv('RIVETIT_KEYFILE')];   // IT-RT17: the children are database runs: they name the same scratch key file
        $procs[] = [$mode, proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env), $pipes];
    }
    $granted = 0; $other = '';
    foreach ($procs as [$mode, $p, $pipes]) {
        $out = trim(stream_get_contents($pipes[1])); $err = stream_get_contents($pipes[2]); proc_close($p);
        if ($out === 'GRANTED') { $granted++; } elseif (!str_starts_with($out, 'DENIED')) { $other .= substr($out . $err, 0, 200); }
    }
    $rows = (int) $db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'vault.credential_revealed' AND actor_user_id = 7")->fetch_row()[0];
    return [$granted, $rows, $other];
};
for ($n = 1; $n <= 3; $n++) {
    [$g, $rows, $other] = $round('lock', 6);
    $ok($other === '', "round $n: all children finished" . ($other !== '' ? " ($other)" : ''));
    $ok($rows <= 30, "round $n: a bulk export (N=10) racing 6 per-row reveals from a user at 20 never exceeds the cap of 30: $rows events");
    $ok($rows === 30 || $rows === 26, "round $n: and the room is used, not wasted (30 events when the export won it, 26 when the six reveals did; $g granted)");
}
[$gc, $rowsc] = $round('nolock', 6);
$ok($rowsc > 30, "control (lock stubbed out): the race is real, $rowsc events recorded for a cap of 30");

// the API reveal and the share-link reveal: count + event under the same lock (source order)
$api = (string) file_get_contents("$root/api/v1/credentials.php");
$pa = strpos($api, 'vaultRevealLockAcquire('); $pc = strpos($api, 'vaultRevealCount('); $pr = strpos($api, "record(\n    'vault.credential_revealed'"); $pl = strrpos($api, 'vaultRevealLockRelease(');
$ok($pa !== false && $pa < $pc && $pc < $pr && $pr < $pl, 'api/v1/credentials.php: lock taken before the count, released after the reveal event');
$ok(str_contains($api, "if (!vaultRevealLockAcquire(\$mysqli, (int) \$api_user_id)) {") && preg_match('/vaultRevealLockAcquire[^\n]*\n\s*header\(.Retry-After[^\n]*\n\s*api_error\(429/', $api) === 1, 'the API fails closed (429) when the lock cannot be taken');
$ajax = (string) file_get_contents("$root/agent/ajax.php");
$sa = strpos($ajax, 'vaultRevealLockAcquire('); $ss = strpos($ajax, "'vault.credential_revealed', \$session_user_id, 'credential', \$item_id, 'shared'");
$ok($sa !== false && $ss !== false && $sa < $ss && str_contains($ajax, '$share_reveal_ok'), 'agent/ajax.php share link: the counted reveal event is recorded under the lock after a fresh count, and refused if the lock is not obtained');
$rv = (string) file_get_contents("$root/includes/vault_reveal.php");
$ok(substr_count($rv, 'vaultRevealLockAcquire(') >= 2 && !str_contains((string) file_get_contents("$root/includes/vault_reveal_guard.php"), 'function vaultRevealLockAcquire'), 'the lock helpers live in includes/vault_reveal.php (loaded by the API and the web alike)');
// every site that records a counted reveal event is inside a lock
$unlocked = [];
foreach (['includes', 'agent', 'api', 'client', 'guest', 'admin', 'src'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php') { continue; }
        $src = (string) file_get_contents($file->getPathname());
        if (preg_match("/record\(\s*'vault\.credential_revealed'/", $src) || preg_match("/record\(\s*\\\$isSummary \? 'vault.bulk_export' : 'vault.credential_revealed'/", $src)) {
            if (!str_contains($src, 'vaultRevealLockAcquire(')) { $unlocked[] = substr($file->getPathname(), strlen($root) + 1); }
        }
    }
}
$ok($unlocked === [], 'every file that records vault.credential_revealed also takes the per-user lock' . ($unlocked ? ': ' . implode(', ', $unlocked) : ''));
$db->query('DROP TABLE IF EXISTS audit_events'); $db->query('DROP TABLE IF EXISTS credentials');
exit($f ? 1 : 0);
