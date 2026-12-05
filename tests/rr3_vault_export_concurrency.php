<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/* RR3-6: the bulk-export cap check (count + N <= limit) and the N reveal events are atomic per user: 8 parallel exports of the same user (8 sessions)
 * with limit 30 and N = 10 grant AT MOST 3. A control run with the lock stubbed out shows the race this closes.
 * Private scratch DB: DSC_SOCK DSC_DB (contains 'scratch') [DSC_USER=root]. Creates and drops its own audit_events table. */
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$connect = static fn () => mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);

if (($role = getenv('RR3_CHILD')) !== false && $role !== '') {
    $db = $connect();
    if ($role === 'nolock') {   // control: what the code did before RR3-6
        function vaultRevealLockAcquire(\mysqli $m, int $u, int $t = 3): bool { return true; }
        function vaultRevealLockRelease(\mysqli $m, int $u): void {}
    }
    require_once $root . '/includes/vault_reveal.php';
    require_once $root . '/includes/vault_page_gate.php';
    require_once $root . '/includes/vault_reveal_guard.php';
    $creds = []; for ($i = 1; $i <= 10; $i++) { $creds[] = ['id' => $i, 'client_id' => 1]; }
    $actor = ['id' => 7, 'name' => 'Pat', 'is_admin' => true, 'has_password' => true];
    $rec = function (string $s, array $m) use ($db): void {
        if (($m['mode'] ?? '') === 'export') { $db->query("INSERT INTO audit_events SET event_type = 'vault.credential_revealed', actor_user_id = 7, action = 'export'"); usleep(15000); }
    };
    $start = (float) getenv('RR3_START');
    while (microtime(true) < $start) { usleep(500); }
    $r = vaultBulkExportGateCore($db, ['vault_stepup_at' => time() - 60], $actor, $creds, 'credential_csv_export', 15, 30, time(), $rec, static fn (int $c): bool => true, static function (string $m): void {});
    echo $r['allowed'] ? "GRANTED\n" : 'DENIED ' . $r['reason'] . "\n";
    exit(0);
}

$db = $connect();
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$db->query('DROP TABLE IF EXISTS audit_events');
$db->query("CREATE TABLE audit_events (audit_id INT AUTO_INCREMENT PRIMARY KEY, event_type VARCHAR(100) NOT NULL, actor_user_id INT, action VARCHAR(50) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT current_timestamp(), KEY(event_type, created_at))");
$round = function (string $role, int $k) use ($db): array {
    $db->query('DELETE FROM audit_events');
    $start = microtime(true) + 1.5;   // all children connect first, then fire together
    $procs = [];
    for ($i = 0; $i < $k; $i++) {
        $env = ['PATH' => (string) getenv('PATH'), 'RR3_CHILD' => $role, 'RR3_START' => sprintf('%.4f', $start), 'DSC_DB' => (string) getenv('DSC_DB'), 'DSC_SOCK' => (string) getenv('DSC_SOCK'), 'DSC_USER' => (string) (getenv('DSC_USER') ?: 'root'), 'DSC_PASS' => (string) getenv('DSC_PASS'), 'RIVETIT_KEYFILE' => (string) getenv('RIVETIT_KEYFILE')];   // IT-RT17: the children are database runs: they name the same scratch key file
        $procs[] = [proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env), $pipes];
    }
    $granted = 0; $denied = 0; $other = '';
    foreach ($procs as [$p, $pipes]) {
        $out = trim(stream_get_contents($pipes[1])); $err = stream_get_contents($pipes[2]); proc_close($p);
        if ($out === 'GRANTED') { $granted++; } elseif (str_starts_with($out, 'DENIED')) { $denied++; } else { $other .= substr($out . $err, 0, 200); }
    }
    $rows = (int) $db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'vault.credential_revealed'")->fetch_row()[0];
    return [$granted, $denied, $rows, $other];
};
[$g, $d, $rows, $other] = $round('lock', 8);
$ok($other === '' && $g + $d === 8, '8 parallel exports all finished' . ($other !== '' ? " ($other)" : ''));
$ok($g <= 3 && $g === 3, "with the per-user lock exactly 3 of 8 are granted (limit 30, N=10): granted $g, denied $d");
$ok($rows === 30, "and only 30 reveal events were recorded (not 80): $rows");
[$g2, , $rows2] = $round('nolock', 8);
$ok($g2 > 3 && $rows2 > 30, "control (lock stubbed out): the race is real, $g2 granted and $rows2 events");
// the lock is released: a lone export after the window is not blocked by a leaked lock
$db->query('DELETE FROM audit_events');
[$g3] = $round('lock', 1);
$ok($g3 === 1, 'a single export afterwards is granted (no leaked lock)');
$db->query('DROP TABLE IF EXISTS audit_events');
exit($f ? 1 : 0);
