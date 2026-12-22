<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* The collector asks each device only for what it is missing: three devices with history, one with a two day gap, one new, one that never
 * reports, over three runs, with the real TacticalMetricsProvider and a fake RMM over HTTP. Needs RIVETIT_TEST_DB_SOCK/_NAME/_USER/_PASS.
 * METRIC_OLD_COLLECTOR=<an older cron/metrics_collect.php> prints what that one asked for, for comparison. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
foreach (['MetricRegistry', 'MetricSample', 'MetricInstanceResolver', 'MetricIngestService', 'MetricRollupService', 'MetricRetentionService', 'MetricsProviderInterface', 'ProviderCapabilities'] as $class) {
    require_once "$root/src/Metrics/$class.php";
}
require_once "$root/src/Metrics/Providers/TacticalMetricsProvider.php";
require_once "$root/src/Recovery/RecoverySettings.php";
require_once "$root/includes/class_tactical_rmm.php";
use ITFlow\Metrics\MetricIngestService;
use ITFlow\Metrics\Providers\TacticalMetricsProvider;

$db = dsF_db();
$db->query("SET time_zone = '+00:00'");
foreach (['device_metric_samples', 'device_metric_instances', 'device_metric_rollups', 'device_metric_collection_state'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("DELETE FROM recovery_settings WHERE setting_key = 'metrics_pruned_through'");
\ITFlow\Metrics\MetricRegistry::syncToDatabase($db);

// the fake RMM: one CPU check per agent with a point every hour; it answers ?days=N with the points of the last N days up to its own clock
$top = intdiv(time(), 3600) * 3600 - 3 * 3600;
$work = sys_get_temp_dir() . '/mcb_' . bin2hex(random_bytes(4));
mkdir($work);
file_put_contents("$work/clock", (string) $top);
file_put_contents("$work/server.php", '<?php $d = __DIR__; $now = (int) file_get_contents("$d/clock"); $check = (int) $_GET["check"]; $days = (int) $_GET["days"];
file_put_contents("$d/log", "$check $days\n", FILE_APPEND); $out = [];
if ($check !== 6) { for ($t = $now; $t > time() - $days * 86400; $t -= 3600) { $out[] = ["x" => gmdate("Y-m-d\TH:i:s\Z", $t), "y" => 10 + $check]; } }
echo json_encode($out);');
$port = rivetitTestFreePort(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$work/server.php"], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server, $work): void { @proc_terminate($server); exec('rm -rf ' . escapeshellarg($work)); });
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }
$client = new class ($port) extends TacticalRmmClient {
    public function __construct(private int $port) {}
    public function getAgent(string $agent_id): array { return []; }
    public function getAgentChecks(string $agent_id): array { return [['id' => (int) substr($agent_id, 1), 'check_type' => 'cpuload']]; }
    public function getCheckHistory(int $check_id, int $days = 1): array { return json_decode((string) file_get_contents("http://127.0.0.1:{$this->port}/?check=$check_id&days=$days"), true) ?: []; }
};

// devices 1-3: history up to an hour before the clock; 4: a gap of two days; 5: new; 6: never has anything
$devices = [];
foreach (range(1, 6) as $n) { $devices[] = ['asset_id' => 8000 + $n, 'agent_id' => "a$n", 'hostname' => "h$n"]; }
$ingest = new MetricIngestService($db);
$seed = static function (int $n, int $until) use ($ingest): void {
    $samples = [];
    for ($t = $until; $t > $until - 3 * 86400; $t -= 3600) { $samples[] = \ITFlow\Metrics\MetricSample::of(8000 + $n, 'cpu.utilization', null, 10 + $n, new DateTimeImmutable('@' . $t)); }
    $ingest->ingest($samples, 1);
};
foreach ([1, 2, 3] as $n) { $seed($n, $top - 3600); }
$seed(4, $top - 2 * 86400);
$state = $db->query('SELECT COUNT(*) FROM device_metric_collection_state WHERE last_sample_at IS NOT NULL')->fetch_row()[0];
dsF_ok((int) $state === 4, 'four devices have history');

$source = getenv('METRIC_OLD_COLLECTOR') ?: "$root/cron/metrics_collect.php";
$mysqli = $db;
if (getenv('METRIC_OLD_COLLECTOR')) {
    eval(dsF_function_source($source, 'metricsCronSince'));
    function metricsCronBatches(mysqli $m, int $i, array $d): array { return [[$d, metricsCronSince($m, $i, $d)]]; }
} else {
    eval(dsF_function_source($source, 'metricsCronBatches'));
}

$asked = [];
foreach ([0, 1, 2] as $run) {
    file_put_contents("$work/clock", (string) ($top + $run * 3600));
    file_put_contents("$work/log", '');
    $provider = new TacticalMetricsProvider($client, 1, $db);
    $samples = [];
    foreach (metricsCronBatches($db, 1, $devices) as [$batch, $since]) { $samples = array_merge($samples, $provider->collect($batch, $since)); }
    $ingest->ingest($samples, 1);
    $requests = [];
    foreach (file("$work/log", FILE_IGNORE_NEW_LINES) as $line) { [$check, $days] = explode(' ', $line); $requests[(int) $check][] = (int) $days; }
    ksort($requests);
    $asked[$run] = $requests;
    echo '      run ' . ($run + 1) . ': days asked per device ' . implode(' ', array_map(static fn ($c, $d) => "$c:" . implode('+', $d), array_keys($requests), $requests)) . ' = ' . array_sum(array_map('count', $requests)) . " history requests\n";
}
if (getenv('METRIC_OLD_COLLECTOR')) { exit(0); }

$once = static fn (array $days): bool => count($days) === 1;
dsF_ok(array_filter($asked, static fn ($r) => count($r) !== 6 || array_filter($r, $once) !== $r) === [], 'one history request per device per run');
dsF_ok($asked[0][5][0] === 30 && $asked[0][6][0] === 30 && max($asked[0][1][0], $asked[0][4][0]) <= 3, 'run 1: the full range only for the two without history; the others share the oldest of theirs (the two day gap)');
dsF_ok($asked[1][6][0] === 30 && $asked[1][5][0] === 1 && max($asked[1][1][0], $asked[1][4][0]) === 1 && $asked[2][6][0] === 30 && $asked[2][1][0] === 1, 'runs 2 and 3: a day each; only the device that never reports is asked for everything');
// nothing missing: every hour from the first stored one to the last clock, once per device
$hours = static fn (int $n) => $db->query("SELECT COUNT(*), TIMESTAMPDIFF(HOUR, MIN(sampled_at), MAX(sampled_at)) + 1, MAX(sampled_at) FROM device_metric_samples WHERE asset_id = " . (8000 + $n))->fetch_row();
$whole = true;
foreach ([1, 2, 3, 4, 5] as $n) { [$rows, $span, $last] = $hours($n); $whole = $whole && (int) $rows === (int) $span && $last === gmdate('Y-m-d H:i:s', $top + 7200); }
dsF_ok($whole, 'no hour is missing or double, up to the last run, the gap included');
dsF_ok((int) $hours(5)[0] >= 29 * 24 && (int) $hours(6)[0] === 0, 'the new device got its 30 days');
foreach (['device_metric_samples', 'device_metric_instances', 'device_metric_rollups', 'device_metric_collection_state'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
