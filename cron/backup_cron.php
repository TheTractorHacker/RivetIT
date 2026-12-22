<?php

/*
 * RivetIT - standalone auto-backup runner.
 *
 * Deliberately NOT part of cron/cron.php. This vhost shares its SMTP relay
 * and client data with the live MSP install (see /etc/cron.d/mw-itflow-metrics's
 * own comment on the same subject) - scheduling the FULL cron.php here would
 * send real mail (CSAT surveys, invoice reminders, etc.) from the internal-IT
 * app using that shared relay. This script does exactly one thing: check
 * whether an auto-backup is due (Admin > Backup > Scheduled Backups) and, if
 * so, build one and prune old ones. No email-sending code is required or
 * reachable from here, by construction - not just "not called this run."
 *
 * The backup itself is rivetit_run_auto_backup() (includes/auto_backup.php),
 * the same function cron/cron.php calls: this is a narrower runner, not
 * different logic. (The S3 copy is an HTTPS upload, not mail.)
 */

chdir(dirname(__FILE__));

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";
// Only one copy at a time (Redis lock through RivetCore; skipped if Redis is down).
require_once dirname(__DIR__) . '/includes/redis_guards.php';
rivetCronGuard('backup_cron', 3600);

require_once "../includes/backup_cron_settings.php";

$sql_companies = mysqli_query($mysqli, "SELECT * FROM companies, settings WHERE companies.company_id = settings.company_id AND companies.company_id = 1");
$settings_row = mysqli_fetch_assoc($sql_companies);
rivetit_load_backup_cron_settings($settings_row);

$config_backup_auto_enabled = intval($settings_row['config_backup_auto_enabled'] ?? 0);
$config_backup_frequency    = $settings_row['config_backup_frequency'] ?? 'daily';
$config_backup_retain_count = max(1, intval($settings_row['config_backup_retain_count'] ?? 7));

// The main dispatcher already builds due auto-backups when it is enabled.
// Avoid a second runner racing it to create the same daily/weekly backup.
if (intval($settings_row['config_enable_cron'] ?? 0) !== 0) {
    echo gmdate('Y-m-d\TH:i:s\Z') . " backup_cron: main cron handles auto-backups, skipping\n";
    exit(0);
}

// Recovery watch (stale/failed backup, failing integration syncs, a stopped restore drill). The main cron.php runs the same watcher
// when it is enabled, which is why this sits after the "main cron handles auto-backups" exit above.
try {
    $recovery_found = \ITFlow\Recovery\RecoveryWatch::run($mysqli, dirname(__DIR__), (bool) $config_backup_auto_enabled, (bool) intval($settings_row['config_module_enable_rmm'] ?? 0));
    if (($recovery_found['backup'] ?? 'ok') === 'stale' || ($recovery_found['sync'] ?? []) !== []) {
        echo gmdate('Y-m-d\TH:i:s\Z') . " backup_cron: recovery watch found problems: " . json_encode($recovery_found) . "\n";
    }
} catch (\Throwable $e) {
    echo gmdate('Y-m-d\TH:i:s\Z') . " backup_cron: recovery watch failed: " . $e->getMessage() . "\n";
}

if (!$config_backup_auto_enabled) {
    // A one-line heartbeat on every exit path (same convention as
    // cron/training_kiosk_cron.php), not just when a backup is actually
    // built below - without this, /var/log/itflow_mw_backup.log stays
    // byte-for-byte empty forever even on a perfectly healthy install,
    // since every prior exit path here was silent. An empty, unchanging
    // logfile and a genuinely-stuck cron job used to look identical from
    // the outside (see project history: a missing logfile silently
    // stopped a different cron job for days before anyone noticed); this
    // makes "the job is alive and just has nothing to do" distinguishable
    // from "the job stopped running" by tailing the log's timestamps.
    echo gmdate('Y-m-d\TH:i:s\Z') . " backup_cron: auto-backup disabled (Admin > Backup > Scheduled Backups), skipping\n";
    exit(0);
}

// The same function cron/cron.php calls (includes/auto_backup.php): build, prune, notify, off-site copy.
require_once dirname(__DIR__) . '/includes/auto_backup.php';
$outcome = rivetit_run_auto_backup($mysqli, dirname(__DIR__) . '/backups', $config_backup_frequency, $config_backup_retain_count, 'backup_cron');
if ($outcome === 'not_due') {
    echo gmdate('Y-m-d\TH:i:s\Z') . " backup_cron: an auto-backup already exists for this {$config_backup_frequency} period, skipping\n";
}
exit($outcome === 'refused' ? 1 : 0);
