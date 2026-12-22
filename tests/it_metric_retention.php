<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* Device metric retention: nothing is deleted that is not summarized (late samples and interrupted runs included), one cleanup at a time, and
 * samples written meanwhile are not held up. Needs RIVETIT_TEST_DB_SOCK/_NAME/_USER/_PASS. METRIC_TEST_ROWS=5000000 for the volume run. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once "$root/src/Recovery/RecoverySettings.php";
foreach (['MetricRegistry', 'MetricSample', 'MetricInstanceResolver', 'MetricIngestService', 'MetricRollupService', 'MetricRetentionService'] as $class) { require_once "$root/src/Metrics/$class.php"; }
use ITFlow\Metrics\MetricRetentionService as R;
$db = dsF_db();
$db->query("SET time_zone = '+00:00'");
foreach (['device_metric_samples', 'device_metric_rollups', 'device_metric_rollup_state'] as $t) { $db->query("TRUNCATE $t"); }
$db->query("DELETE FROM recovery_settings WHERE setting_key = 'metrics_pruned_through'");
$one = static fn (string $sql) => $db->query($sql)->fetch_row()[0];
$rows = max(250000, (int) getenv('METRIC_TEST_ROWS'));
$days = 30;
// $rows samples, evenly over $days days, 100 devices x 5 metrics
$step = $days * 86400 / ($rows / 500);
$db->query('SET SESSION max_recursive_iterations = 100000000');
$per = intdiv($rows, 500);
for ($asset = 1; $asset <= 100; $asset++) {
    $db->query("INSERT INTO device_metric_samples (asset_id, metric_id, instance_id, sampled_at, metric_value)
        WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < $per - 1), m(k) AS (SELECT 1 UNION ALL SELECT k + 1 FROM m WHERE k < 5)
        SELECT $asset, m.k, 0, UTC_TIMESTAMP() - INTERVAL FLOOR(n.i * $step) SECOND, n.i % 100 FROM n, m");
}
$total = (int) $one('SELECT COUNT(*) FROM device_metric_samples');
$cut = gmdate('Y-m-d H:i:s', time() - 14 * 86400);
$old = (int) $one("SELECT COUNT(*) FROM device_metric_samples WHERE sampled_at < '$cut'");
$cutHour = substr($cut, 0, 13) . ':00:00';
$oldWholeHours = (int) $one("SELECT COUNT(*) FROM device_metric_samples WHERE sampled_at < '$cutHour'");
dsF_ok($total >= 250000 && $old > 0, "$total samples, $old older than 14 days");

// a second connection: the cleanup of another process holds the lock
$other = dsF_db();
$other->query("SELECT GET_LOCK(CONCAT('rivet_metric_prune_', DATABASE()), 0)");
$p = R::fromSettings($db);
$p->lockWaitSeconds = 0;
$r = $p->prune();
dsF_ok($r['deleted_total'] === 0 && $r['raw']['reason'] === 'another cleanup or import is running', 'only one cleanup at a time');
$other->query("SELECT RELEASE_LOCK(CONCAT('rivet_metric_prune_', DATABASE()))");

// an interrupted run: a few small batches only
$s = R::fromSettings($db);
$s->maxChunksPerTier = 3;
$r = $s->prune();
$first = $r['raw']['deleted'];
dsF_ok($first > 0 && !$r['raw']['complete'] && $r['hour_rollups']['reason'] === 'kept until the sample cleanup has finished', 'a run can stop after some hours, and keeps the hour summaries until it is done');

// simulated check-ins while the cleanup runs, in their own process
$sock = getenv('RIVETIT_TEST_DB_SOCK'); $flag = tempnam(sys_get_temp_dir(), 'mr');
$writer = '$m = new mysqli(null, getenv("RIVETIT_TEST_DB_USER"), getenv("RIVETIT_TEST_DB_PASS"), getenv("RIVETIT_TEST_DB_NAME"), 0, getenv("RIVETIT_TEST_DB_SOCK")); $max = 0.0; $n = 0;
while (file_exists($argv[1])) { $t = microtime(true); $m->query("INSERT INTO device_metric_samples (asset_id, metric_id, instance_id, sampled_at, metric_value) VALUES (" . (1000 + $n % 50) . ", 1, 0, UTC_TIMESTAMP() - INTERVAL " . intdiv($n, 50) . " SECOND, 1) ON DUPLICATE KEY UPDATE metric_value = 1"); $max = max($max, microtime(true) - $t); $n++; usleep(2000); }
echo json_encode([$n, $max]);';
$proc = proc_open([PHP_BINARY, '-r', $writer, '--', $flag], [1 => ['pipe', 'w']], $pipes);
usleep(300000);
$began = microtime(true); $runs = 0; $deleted = $first; $errors = [];
do { $r = R::maintain($db, 60); $runs++; $deleted += $r['raw']['deleted']; $errors = array_merge($errors, $r['errors']); } while ($r['ok'] && !$r['raw']['complete'] && $runs < 500);
$secs = microtime(true) - $began;
unlink($flag);
[$written, $slowest] = json_decode((string) stream_get_contents($pipes[1]), true); proc_close($proc);
printf("      %d rows deleted in %.1f s (%d run(s)) = %d rows/s; %d check-in writes meanwhile, slowest %.3f s\n", $deleted, $secs, $runs, $deleted / $secs, $written, $slowest);
dsF_ok($errors === [], 'no errors: ' . implode('; ', array_slice($errors, 0, 2)));
dsF_ok((int) $one("SELECT COUNT(*) FROM device_metric_samples WHERE sampled_at < '$cutHour'") === 0 && $deleted === $oldWholeHours, 'every sample older than 14 days (whole hours) is gone');
dsF_ok($written > 0 && $slowest < 5.0, 'check-ins were not held up');
// every deleted sample is in a summary: hour rows up to the cutoff hour account for them all
$summed = (int) $one("SELECT COALESCE(SUM(sample_count), 0) FROM device_metric_rollups WHERE bucket = 'hour' AND asset_id <= 100 AND period_start < '$cutHour'");
dsF_ok($summed === $oldWholeHours, "every sample of the $oldWholeHours deleted before the cutoff hour is in an hour summary ($summed), stopped run included");
$dayN = (int) $one("SELECT COALESCE(SUM(sample_count), 0) FROM device_metric_rollups WHERE bucket = 'day' AND asset_id <= 100");
dsF_ok($dayN >= $oldWholeHours, "day summaries count them too ($dayN)");

// a sample that arrives late, long after its hour was summarized and passed by the forward roll-up (an agent that was offline)
$db->query("INSERT INTO device_metric_samples VALUES (7777, 1, 0, UTC_TIMESTAMP() - INTERVAL 20 DAY, 42)");
R::maintain($db, 60);
dsF_ok((int) $one('SELECT COUNT(*) FROM device_metric_samples WHERE asset_id = 7777') === 0 && (int) $one("SELECT COUNT(*) FROM device_metric_rollups WHERE asset_id = 7777 AND max_value = 42") === 2, 'a late sample is summarized (hour and day) before it is deleted');
// a run that wrote the hour and stopped before the day: the next one still writes the day before deleting
$db->query("INSERT INTO device_metric_samples VALUES (8888, 1, 0, UTC_TIMESTAMP() - INTERVAL 20 DAY, 7)");
$db->query("INSERT INTO device_metric_rollups SELECT 'hour', asset_id, metric_id, instance_id, DATE_FORMAT(sampled_at, '%Y-%m-%d %H:00:00'), 7, 7, 7, 1 FROM device_metric_samples WHERE asset_id = 8888");
R::maintain($db, 60);
dsF_ok((int) $one("SELECT COUNT(*) FROM device_metric_rollups WHERE asset_id = 8888 AND bucket = 'day'") === 1, 'an hour summarized without its day gets the day');
$q = static fn (string $bucket, int $asset) => $db->query("SELECT COALESCE(SUM(sample_count),0), COALESCE(SUM(sum_value),0), MIN(min_value), MAX(max_value) FROM device_metric_rollups WHERE bucket = '$bucket' AND asset_id = $asset")->fetch_row();
$late = static fn (int $asset, int $instant, float $v) => $db->query("INSERT INTO device_metric_samples VALUES ($asset, 1, 0, '" . gmdate('Y-m-d H:i:s', $instant) . "', $v)");
$when = intdiv(time() - 16 * 86400, 3600) * 3600 + 60;
// a finished hour with three samples gets fewer, then more: each is added, none replaces
foreach ([[0, 10.0], [1, 20.0], [2, 30.0]] as [$i, $v]) { $late(9999, $when + $i, $v); }
R::maintain($db, 60);
$late(9999, $when + 10, 5.0); R::maintain($db, 60);
foreach (range(20, 25) as $i) { $late(9999, $when + $i, 100.0); }
R::maintain($db, 60);
foreach (['hour', 'day'] as $bucket) {
    [$n, $sum, $min, $max] = $q($bucket, 9999);
    dsF_ok((int) $n === 10 && (float) $sum === 665.0 && (float) $min === 5.0 && (float) $max === 100.0, "late samples are added to the $bucket summary (count $n, sum $sum)");
}
// a sample written between the summary and the delete cannot get in
$late(9998, $when, 1.0);
$blocked = null;
$p = R::fromSettings($db);
$p->beforeDelete = static function () use ($other, $when, &$blocked): void {
    $other->query('SET SESSION innodb_lock_wait_timeout = 1');
    try { $blocked = $other->query("INSERT INTO device_metric_samples VALUES (9998, 1, 0, '" . gmdate('Y-m-d H:i:s', $when + 5) . "', 2)") === false; }
    catch (mysqli_sql_exception $e) { $blocked = true; }
};
$p->prune();
dsF_ok($blocked === true, 'a check-in for the hour being removed waits for it to finish');
// an error in the summary keeps the hour and the hour summaries
$late(9997, $when, 3.0);
$p = R::fromSettings($db);
$p->beforeDelete = static function (): void { throw new RuntimeException('boom'); };
$res = $p->prune();
dsF_ok($res['raw']['error'] !== null && $res['hour_rollups']['ran'] === false && (int) $one('SELECT COUNT(*) FROM device_metric_samples WHERE asset_id = 9997') === 1 && (int) $q('hour', 9997)[0] === 0, 'a failed hour is rolled back completely');
// disk space
$db->query("INSERT INTO device_metric_samples SELECT asset_id + 20000, metric_id, instance_id, sampled_at - INTERVAL 20 DAY, metric_value FROM device_metric_samples LIMIT 200000");
$p = R::fromSettings($db);
$p->freeBytes = static fn (): float => 1000.0;
$before = (int) $one('SELECT COUNT(*) FROM device_metric_samples');
$res = $p->prune();
if ((int) $res['raw']['deleted'] === 0 && $res['raw']['error'] !== null) {
    dsF_ok(str_contains($res['raw']['error'], 'not enough disk space') && (int) $one('SELECT COUNT(*) FROM device_metric_samples') === $before, 'short of disk space: nothing is removed, and it says why');
} else {
    dsF_ok($before < 100000, 'disk check is skipped for a small cleanup');
}
// a collector that brings the same 30 days again on every run: what is already cleaned up is dropped, so nothing grows
\ITFlow\Metrics\MetricRegistry::syncToDatabase($db);
$instant = static fn (int $daysAgo, int $i): DateTimeImmutable => new DateTimeImmutable('@' . (intdiv(time() - $daysAgo * 86400, 3600) * 3600 + 60 * $i));
$history = [];
foreach ([25, 20, 2] as $daysAgo) { for ($i = 0; $i < 12; $i++) { $history[] = \ITFlow\Metrics\MetricSample::of(5555, 'cpu.utilization', null, 40, $instant($daysAgo, $i)); } }
$count = static fn () => (int) $one("SELECT COALESCE(SUM(sample_count),0) FROM device_metric_rollups WHERE bucket = 'hour' AND asset_id = 5555 AND period_start < '$cutHour'");
$collector = new \ITFlow\Metrics\MetricIngestService($db);
R::maintain($db, 60);   // the mark is set
$firstRun = $collector->ingest($history);
for ($run = 0; $run < 4; $run++) { $again = $collector->ingest($history); R::maintain($db, 60); }
dsF_ok($count() === 24 && ($again['reject_reasons']['already_cleaned_up'] ?? 0) === 24 && $again['rejected'] === 24, "repeated history for cleaned hours is dropped and counted ({$again['rejected']}), summaries do not grow (" . $count() . ')');
dsF_ok((int) $one('SELECT COUNT(*) FROM device_metric_samples WHERE asset_id = 5555') === 12, 'recent history is stored once');
// before the first cleanup of an hour, history is stored, and summarized exactly once however often it comes
$db->query("DELETE FROM recovery_settings WHERE setting_key = 'metrics_pruned_through'");
$db->query('DELETE FROM device_metric_rollups WHERE asset_id = 5555');
$collector->ingest($history); $collector->ingest($history);
for ($run = 0; $run < 4; $run++) { R::maintain($db, 60); $collector->ingest($history); }
dsF_ok($count() === 24, 'first import of old history, then four more runs: each sample counted once (' . $count() . ' of 24)');
// the agent path adds
$agent = new \ITFlow\Metrics\MetricIngestService($db);
$agent->addToCleanedHours = true;
$agent->ingest([\ITFlow\Metrics\MetricSample::of(5555, 'cpu.utilization', null, 80, $instant(20, 30))]);
R::maintain($db, 60);
dsF_ok($count() === 25, 'a late agent sample is added (' . $count() . ' of 25)');
// the forward roll-up does not run beside a cleanup: it would write late rows over a finished hour, and they would be added again
$other->query("SELECT GET_LOCK(CONCAT('rivet_metric_prune_', DATABASE()), 0)");
$roll = new \ITFlow\Metrics\MetricRollupService($db);
$roll->lockWaitSeconds = 0;
dsF_ok($roll->run()['hour']['reason'] === 'a cleanup or import is running', 'the roll-up waits for a running cleanup');
$other->query("SELECT RELEASE_LOCK(CONCAT('rivet_metric_prune_', DATABASE()))");

// a newly linked device: its old history has no summary yet, so it is kept, summarized once, and not a second time
$db->query("INSERT INTO recovery_settings (setting_key, setting_value) VALUES ('metrics_pruned_through', '$cutHour') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$linked = [];
for ($i = 0; $i < 12; $i++) { $linked[] = \ITFlow\Metrics\MetricSample::of(5556, 'cpu.utilization', null, 40, $instant(20, $i)); }
$collector->ingest($linked);
R::maintain($db, 60);
$again = $collector->ingest($linked);
R::maintain($db, 60);
$n5556 = (int) $one("SELECT COALESCE(SUM(sample_count),0) FROM device_metric_rollups WHERE bucket = 'hour' AND asset_id = 5556");
dsF_ok($n5556 === 12 && $again['rejected'] === 12, "a new device's old history is kept and counted once ($n5556 of 12)");
// while a cleanup holds the lock, old history is held back whole, fresh samples are stored
$other->query("SELECT GET_LOCK(CONCAT('rivet_metric_prune_', DATABASE()), 0)");
$busy = new \ITFlow\Metrics\MetricIngestService($db);
$busy->lockWaitSeconds = 0;
$held = $busy->ingest([\ITFlow\Metrics\MetricSample::of(5557, 'cpu.utilization', null, 1, $instant(20, 0)), \ITFlow\Metrics\MetricSample::of(5557, 'cpu.utilization', null, 1, $instant(1, 0))]);
$fresh = $busy->ingest([\ITFlow\Metrics\MetricSample::of(5558, 'cpu.utilization', null, 1, $instant(1, 0))]);
// many devices with only fresh samples while the lock is held: no device waits for it
$quick = new \ITFlow\Metrics\MetricIngestService($db);   // the default wait, 10 s
$t = microtime(true); $stored = 0;
for ($d = 0; $d < 200; $d++) { $stored += $quick->ingest([\ITFlow\Metrics\MetricSample::of(40000 + $d, 'cpu.utilization', null, 1, $instant(0, 0))])['inserted']; }
$took = microtime(true) - $t;
printf("      200 devices with fresh samples while a cleanup holds the lock: %.2f s\n", $took);
dsF_ok($stored === 200 && $took < 9, 'fresh samples never wait for a cleanup');
$other->query("SELECT RELEASE_LOCK(CONCAT('rivet_metric_prune_', DATABASE()))");
dsF_ok(($held['reject_reasons']['cleanup_running'] ?? 0) === 2 && (int) $one('SELECT COUNT(*) FROM device_metric_samples WHERE asset_id = 5557') === 0 && $fresh['inserted'] === 1, 'during a cleanup: old history waits for the next run, a fresh sample is stored');

$db->query("INSERT INTO device_metric_samples VALUES (6666, 1, 0, UTC_TIMESTAMP() - INTERVAL 30 DAY, 1)");
$st = R::status($db);
dsF_ok($st['left'] > 0, "the page says how much is left ({$st['left']} rows)");
for ($i = 0; $i < 50 && R::status($db)['left'] > 0; $i++) { R::maintain($db, 60); }
$st = R::status($db);
dsF_ok($st['left'] === 0 && $st['oldest'] !== null && $st['oldest'] >= $cutHour, 'the page shows the oldest sample, and nothing left to remove');
foreach (['device_metric_samples', 'device_metric_rollups', 'device_metric_rollup_state'] as $t) { $db->query("TRUNCATE $t"); }
$db->query("DELETE FROM recovery_settings WHERE setting_key = 'metrics_pruned_through'");
dsF_done();
