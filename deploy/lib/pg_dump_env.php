<?php

/*
 * deploy/backup.sh and restore.sh (via lib/backup_extras.sh): prints shell `export KEY=VALUE` lines for scripts/rmm-postgres-backup.sh /
 * rmm-postgres-restore.sh, read from the RMM data store setting (RivetCore\Rmm\Store\DataStoreSwitch), NEVER from a command-line argument.
 * Writes the password to a 0600 PGPASSFILE (never PGPASSWORD on a command line or in this output) and prints its path too. Prints NOTHING
 * (exit 0) when the data store is not 'postgres' - the caller's `eval "$(php pg_dump_env.php ...)"` is then a no-op.
 *
 * Usage: php deploy/lib/pg_dump_env.php <app-dir>
 */

$appDir = $argv[1] ?? null;
if (!is_string($appDir) || !is_dir($appDir)) {
    fwrite(STDERR, "usage: pg_dump_env.php <app-dir>\n");
    exit(2);
}

// Standard output carries only the export lines below.
ob_start();
require $appDir . '/config.php';
require $appDir . '/vendor/autoload.php';
require $appDir . '/functions.php';   // decryptSetting(): the saved connection's password is sealed with it
require_once $appDir . '/includes/event_bus.php';   // rivetCoreDb()
require_once $appDir . '/includes/rmm_bootstrap.php';
ob_end_clean();

/** @var \mysqli $mysqli set by config.php */
$rmm = rivetRmmModule($mysqli);
if ($rmm->settings()->dataStore() !== \RivetCore\Rmm\Store\RmmDataStoreKind::POSTGRES) {
    exit(0);   // MariaDB: nothing to back up here, the control database dump already covers everything
}

try {
    $cfg = $rmm->dataStoreSwitch()->postgresConfig();
} catch (\Throwable $e) {
    fwrite(STDERR, 'pg_dump_env: the stored PostgreSQL connection could not be read: ' . $e->getMessage() . "\n");
    exit(1);
}
$saved = $rmm->dataStoreSwitch()->connectionSettings();
if ($cfg === null) {
    fwrite(STDERR, $saved === null
        ? "pg_dump_env: the data store is 'postgres' but no connection is saved.\n"
        : "pg_dump_env: the saved PostgreSQL connection's password cannot be opened (damaged value or another settings key). Enter it again in Administration > RMM > Data store.\n");
    exit(1);
}
// A saved password that comes back empty must never pass for a connection without one.
if (($saved['password_set'] ?? false) && $cfg->password() === '') {
    fwrite(STDERR, "pg_dump_env: a PostgreSQL password is saved but could not be read.\n");
    exit(1);
}

$lines = [
    'RIVETCORE_PG_DATABASE' => $cfg->database,
    'RIVETCORE_PG_USER' => $cfg->user,
    'RIVETCORE_PG_HOST' => $cfg->host,
    'RIVETCORE_PG_PORT' => (string) $cfg->port,
    'RIVETCORE_PG_SSLMODE' => $cfg->sslMode,
    'RIVETCORE_PG_SCHEMA' => $cfg->schema,
];

// The password is emitted as a VALUE only. The root-owned caller (lib/backup_extras.sh) validates it and writes the pgpass file itself:
// this helper runs as the web user and must never name a file that root then reads, shreds or deletes (IT-DS-28).
// Peer authentication (same-server, no stored password): no password line at all.
if ($cfg->password() !== '') {
    $lines['RIVETCORE_PG_PASSWORD_B64'] = base64_encode($cfg->password());   // base64: any byte survives shell quoting
}
foreach ($lines as $k => $v) {
    echo 'export ' . $k . '=' . escapeshellarg($v) . "\n";
}
