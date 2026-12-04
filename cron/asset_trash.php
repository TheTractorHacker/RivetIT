<?php
/*
 * asset_trash.php - the daily Trash job (DB 2.6.251)
 *
 *  - an asset archived for 30 days (ASSET_TRASH_DAYS) that is still archived and not in the Trash: its agent device is retired through RivetCore;
 *  - an asset in the Trash for 30 days: its agent device is revoked through RivetCore ("asset in trash for 30 days"), then the asset is deleted for good.
 *    If Core refuses, or remote management is off, nothing is deleted: the reason is kept on the asset (the Trash page shows "waiting: <reason>") and the
 *    job tries again on the next calendar day.
 * Up to 100 assets per pass per run. Safe to run twice. Every action writes an audit row (logs); a refusal writes an app log row. No notification.
 *
 * WIRING: required from cron/cron.php (it already holds the cron lock; the job is cheap when nothing is due). Also runnable standalone from the CLI as
 * www-data:  php cron/asset_trash.php
 */

$asset_trash_standalone = !isset($mysqli);

if ($asset_trash_standalone) {
    chdir(dirname(__FILE__));

    if (php_sapi_name() !== 'cli') {
        die("This script must be run from the command line.\n");
    }

    require_once "../config.php";
    require_once "../includes/inc_set_timezone.php";
    require_once "../functions.php";
    require_once dirname(__DIR__) . '/includes/redis_guards.php';
    rivetCronGuard('asset_trash', 600);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/includes/rmm_bootstrap.php';
require_once dirname(__DIR__) . '/includes/asset_trash.php';

mysqli_report(MYSQLI_REPORT_OFF);
$asset_trash_rmm = null;
try {
    $asset_trash_rmm = rivetRmmEnabled($mysqli) ? rivetRmmModule($mysqli) : null;
} catch (\Throwable $e) {
    $asset_trash_rmm = null;
}
[$asset_trash_retire, $asset_trash_revoke] = rivetAssetTrashDeviceCalls($asset_trash_rmm);
$asset_trash_stats = rivetAssetTrashRun($mysqli, $asset_trash_retire, $asset_trash_revoke);
if ($asset_trash_stats['retired'] + $asset_trash_stats['purged'] + $asset_trash_stats['waiting'] > 0) {
    logApp('Asset Trash', 'info', 'Daily run: ' . json_encode($asset_trash_stats));
}

if ($asset_trash_standalone) {
    echo 'Asset trash: ' . json_encode($asset_trash_stats) . "\n";
}
