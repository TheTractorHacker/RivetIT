<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * The same endpoint agent check-in delivered twice adds its samples once: before the cleanup, after it, and after the server restarted.
 * That is why check-in samples, and only they, are added to summaries of hours whose raw rows are gone. Scratch database only:
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=scratch_x RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/it_metric_checkin_repeat.php
 */
require __DIR__ . '/endpoint_agent_lib.php';

use ITFlow\Metrics\MetricRetentionService;

ea_reset();
$q("DELETE FROM recovery_settings WHERE setting_key = 'metrics_pruned_through'");
$q('DELETE FROM device_metric_rollup_state');
ea_seed_users();
$enrolled = ea_enroll(ea_token(), ea_dev());
$token = $enrolled[2]['device_token'] ?? '';
$q("INSERT INTO assets SET asset_id = 77, asset_name = 'WS', asset_type = 'Laptop', asset_client_id = 1");
$q("UPDATE endpoint_agent_devices SET link_state = 'linked', asset_id = 77, client_id = 1");
$ok($token !== '', 'a device is enrolled and linked (' . $enrolled[0] . ')');

$old = ['seq' => 500, 'metrics' => ['cpu_pct' => 10.0], 'buffered' => [['collected_at' => ea_ts(-20 * 86400), 'metrics' => ['cpu_pct' => 50.0]]]];
$body = array_merge($old, ['collected_at' => ea_ts()]);
$cpu = (int) $one("SELECT metric_id FROM device_metric_defs WHERE metric_key = 'cpu.utilization'");
$oldRows = static fn () => (int) $one("SELECT COUNT(*) FROM device_metric_samples WHERE asset_id = 77 AND sampled_at < NOW() - INTERVAL 14 DAY AND metric_id = (SELECT metric_id FROM device_metric_defs WHERE metric_key = 'cpu.utilization')");
$summed = static fn () => (int) $one("SELECT COALESCE(SUM(sample_count), 0) FROM device_metric_rollups r JOIN device_metric_defs d ON d.metric_id = r.metric_id AND d.metric_key = 'cpu.utilization' WHERE asset_id = 77 AND bucket = 'hour' AND period_start < NOW() - INTERVAL 14 DAY");

$r = ea_checkin($token, $body);
$ok($r[0] === 200 && $oldRows() === 1, "a check-in with a 20 day old buffered sample stores it ({$r[0]})");
ea_checkin($token, $body);
$ok($oldRows() === 1, 'sent again: still once');
MetricRetentionService::maintain($db, 60);
$ok($oldRows() === 0 && $summed() === 1, 'cleaned up into the summary, counted once');
ea_checkin($token, $body);
MetricRetentionService::maintain($db, 60);
$ok($oldRows() === 0 && $summed() === 1, 'sent again after the cleanup: skipped by its sequence number');
$EA2 = ea_start_server();
$base = "http://127.0.0.1:{$EA2['port']}";
$r = ea_checkin($token, $body);
MetricRetentionService::maintain($db, 60);
$ok($r[0] === 200 && $summed() === 1, 'and again after a server restart');
// a new check-in that brings another old sample (the agent was offline) is added
ea_checkin($token, ['seq' => 501, 'buffered' => [['collected_at' => ea_ts(-20 * 86400 + 30), 'metrics' => ['cpu_pct' => 70.0]]]]);
MetricRetentionService::maintain($db, 60);
$ok($summed() === 2, 'a new late sample is added (' . $summed() . ')');
ea_reset();
$q("DELETE FROM recovery_settings WHERE setting_key = 'metrics_pruned_through'");
exit($fails === 0 ? 0 : 1);
