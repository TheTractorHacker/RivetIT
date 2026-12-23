<?php

/*
 * Removes the device metric samples older than the retention period, hour by hour until none are left. The cron jobs do the same a little at a
 * time; this is for a large backlog. It can be stopped at any time (Ctrl+C): each hour is finished or not touched. CLI only, as the web user.
 *
 *   sudo -u www-data php scripts/metrics_cleanup.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
chdir(__DIR__);
require_once '../config.php';
require_once '../functions.php';

use ITFlow\Metrics\MetricRetentionService;

$left = MetricRetentionService::status($mysqli)['left'];
echo 'Old samples to remove: about ' . number_format($left) . "\n";
$total = 0;
$started = microtime(true);
while (true) {
    $result = MetricRetentionService::maintain($mysqli, 60);
    $total += $result['raw']['deleted'];
    if (!$result['ok']) {
        fwrite(STDERR, 'Stopped: ' . implode('; ', $result['errors']) . "\n");
        exit(1);
    }
    if ($result['raw']['reason'] === 'another cleanup or import is running') {
        echo "Another cleanup or import is running; waiting.\n";
        sleep(20);
        continue;
    }
    if ($result['raw']['complete'] && $result['hour_rollups']['complete']) {
        break;
    }
    sleep(2);   // lets a waiting import or roll-up go first
    printf("removed %s so far, %d s, about %s left\n", number_format($total), microtime(true) - $started, number_format(MetricRetentionService::status($mysqli)['left']));
}
if ($total > 0) {
    logApp('Cron-Metrics', 'info', "Device metrics retention: $total raw sample(s) deleted (metrics_cleanup.php)");
}
echo 'Done: ' . number_format($total) . " rows removed.\n";
