<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* Device metric retention: nothing is deleted that is not summarized (late samples and interrupted runs included), one cleanup at a time, and
 * samples written meanwhile are not held up. Needs RIVETIT_TEST_DB_SOCK/_NAME/_USER/_PASS. METRIC_TEST_ROWS=5000000 for the volume run. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
foreach (['MetricRollupService', 'MetricRetentionService'] as $class) { require_once "$root/src/Metrics/$class.php"; }
use ITFlow\Metrics\MetricRetentionService as R;
$db = dsF_db();
$db->query("SET time_zone = '+00:00'");
foreach (['device_metric_samples', 'device_metric_rollups', 'device_metric_rollup_state'] as $t) { $db->query("TRUNCATE $t"); }
$one = static fn (string $sql) => $db->query($sql)->fetch_row()[0];
$rows = max(20000, (int) getenv('METRIC_TEST_ROWS'));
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
dsF_ok($total >= 20000 && $old > 0, "$total samples, $old older than 14 days");

// a second connection: the cleanup of another process holds the lock
$other = dsF_db();
$other->query("SELECT GET_LOCK(CONCAT('rivet_metric_prune_', DATABASE()), 0)");
$r = R::fromSettings($db)->prune();
dsF_ok($r['deleted_total'] === 0 && $r['raw']['reason'] === 'another cleanup is running', 'only one cleanup at a time');
$other->query("SELECT RELEASE_LOCK(CONCAT('rivet_metric_prune_', DATABASE()))");

// an interrupted run: a few small batches only
$s = R::fromSettings($db);
$s->chunkSize = 100; $s->maxChunksPerTier = 3;
$r = $s->prune();
dsF_ok($r['raw']['deleted'] === 300 && !$r['raw']['complete'], 'a run can stop half way through an hour');

// simulated check-ins while the cleanup runs, in their own process
$sock = getenv('RIVETIT_TEST_DB_SOCK'); $flag = tempnam(sys_get_temp_dir(), 'mr');
$writer = '$m = new mysqli(null, getenv("RIVETIT_TEST_DB_USER"), getenv("RIVETIT_TEST_DB_PASS"), getenv("RIVETIT_TEST_DB_NAME"), 0, getenv("RIVETIT_TEST_DB_SOCK")); $max = 0.0; $n = 0;
while (file_exists($argv[1])) { $t = microtime(true); $m->query("INSERT INTO device_metric_samples (asset_id, metric_id, instance_id, sampled_at, metric_value) VALUES (" . (1000 + $n % 50) . ", 1, 0, UTC_TIMESTAMP() - INTERVAL " . intdiv($n, 50) . " SECOND, 1) ON DUPLICATE KEY UPDATE metric_value = 1"); $max = max($max, microtime(true) - $t); $n++; usleep(2000); }
echo json_encode([$n, $max]);';
$proc = proc_open([PHP_BINARY, '-r', $writer, '--', $flag], [1 => ['pipe', 'w']], $pipes);
usleep(300000);
$began = microtime(true); $runs = 0; $deleted = 300; $errors = [];
do { $r = R::maintain($db, 60); $runs++; $deleted += $r['raw']['deleted']; $errors = array_merge($errors, $r['errors']); } while ($r['ok'] && !$r['raw']['complete'] && $runs < 500);
$secs = microtime(true) - $began;
unlink($flag);
[$written, $slowest] = json_decode((string) stream_get_contents($pipes[1]), true); proc_close($proc);
printf("      %d rows deleted in %.1f s (%d run(s)) = %d rows/s; %d check-in writes meanwhile, slowest %.3f s\n", $deleted, $secs, $runs, $deleted / $secs, $written, $slowest);
dsF_ok($errors === [], 'no errors: ' . implode('; ', array_slice($errors, 0, 2)));
dsF_ok((int) $one("SELECT COUNT(*) FROM device_metric_samples WHERE sampled_at < '$cut'") === 0 && $deleted === $old, 'every sample older than 14 days is gone');
dsF_ok($written > 0 && $slowest < 5.0, 'check-ins were not held up');
// every deleted sample is in a summary: hour rows up to the cutoff hour account for them all
$summed = (int) $one("SELECT COALESCE(SUM(sample_count), 0) FROM device_metric_rollups WHERE bucket = 'hour' AND asset_id <= 100 AND period_start < '$cutHour'");
dsF_ok($summed === $oldWholeHours, "every sample of the $oldWholeHours deleted before the cutoff hour is in an hour summary ($summed), the interrupted hour included");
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
$st = R::status($db);
dsF_ok($st['oldest'] !== null && $st['oldest'] >= $cut, 'the page shows the oldest sample');
foreach (['device_metric_samples', 'device_metric_rollups', 'device_metric_rollup_state'] as $t) { $db->query("TRUNCATE $t"); }
dsF_done();
