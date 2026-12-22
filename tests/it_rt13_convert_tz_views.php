<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common bootstrap (the isolation scan requires it first)
require_once __DIR__ . '/../deploy/lib/sql_restore.php';   // used by the dump functions eval'd below
/*
 * IT-RT13 helper for tests/it_rt13_convert_tz_restore.sh (also usable alone): modes against a PRIVATE scratch server.
 *   php it_rt13_convert_tz_views.php build  SOCK DB USER PW   load db.sql, create the six rpt_ views with CONVERT_TZ('America/Chicago') as USER, add rows
 *   php it_rt13_convert_tz_views.php dump   SOCK DB USER PW OUT   write the in-app dump (admin/post/backup.php dump_database_streaming)
 *   php it_rt13_convert_tz_views.php count  SOCK DB USER PW   print "views=N rows=M conv=K" (views present, tickets rows, views whose text has convert_tz)
 */
$mode = $argv[1] ?? ''; $sock = (string) ($argv[2] ?? ''); $db = (string) ($argv[3] ?? ''); $u = (string) ($argv[4] ?? ''); $pw = (string) ($argv[5] ?? '');
if ($mode === '') { echo "helper for tests/it_rt13_convert_tz_restore.sh (modes: build | dump | count); run on its own it does nothing\n"; exit(0); }   // the suite and the launch gate run every tests/it_rt1*_*.php
if (!str_starts_with($sock, '/tmp/') || !str_contains($db, 'scratch')) { fwrite(STDERR, "refusing: socket must be under /tmp and the schema name must contain 'scratch'\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', $u, $pw, $db, 0, $sock);
if ($m->connect_errno) { fwrite(STDERR, 'connect: ' . $m->connect_error . "\n"); exit(2); }
$m->set_charset('utf8mb4');
$root = dirname(__DIR__);
if ($mode === 'build') {
    require_once $root . '/src/Reporting/EditionViews.php';
    $sql = (string) file_get_contents($root . '/db.sql');
    $tmp = tempnam('/tmp', 'rt13db'); file_put_contents($tmp, $sql);
    exec('mariadb -S ' . escapeshellarg($sock) . ' -u' . escapeshellarg($u) . ' -p' . escapeshellarg($pw) . ' ' . escapeshellarg($db) . ' < ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc);
    @unlink($tmp);
    if ($rc !== 0) { fwrite(STDERR, "db.sql load failed: " . implode(' ', array_slice($o, 0, 3)) . "\n"); exit(2); }
    $m->query("SET SESSION sql_mode=''");
    if (!$m->query("INSERT INTO clients (client_name, client_currency_code, client_created_at) VALUES ('A', 'USD', '2026-07-01 08:00:00'), ('B', 'USD', '2026-01-01 09:00:00')")) { fwrite(STDERR, 'clients row: ' . $m->error . "\n"); exit(2); }
    foreach (\ITFlow\Reporting\EditionViews::statements('America/Chicago') as $name => $st) {
        if (!$m->query($st)) { fwrite(STDERR, "view $name: " . $m->error . "\n"); exit(2); }
    }
    $r = $m->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(VIEW_DEFINITION) LIKE '%convert_tz(%'")->fetch_row();
    echo "viewsWithConvertTz=" . $r[0] . "\n";
    exit((int) $r[0] >= 3 ? 0 : 3);
}
if ($mode === 'dump') {
    define('APP_NAME', 'RivetIT');
    $src = (string) file_get_contents($root . '/admin/post/backup.php');
    $a = strpos($src, 'function fwrite_ln('); $b = strpos($src, 'function zip_uploads(');
    eval(substr($src, $a, $b - $a));
    dump_database_streaming($m, (string) $argv[6]);
    exit(0);
}
if ($mode === 'count') {
    $v = $m->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'rpt\\_%'")->fetch_row()[0];
    $c = $m->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(VIEW_DEFINITION) LIKE '%convert_tz(%'")->fetch_row()[0];
    $r = $m->query('SELECT created_at FROM rpt_clients ORDER BY client_id')->fetch_all();   // CONVERT_TZ is evaluated here: Chicago 08:00 CDT = 13:00 UTC
    echo "views=$v conv=$c rpt_clients=" . implode(',', array_column($r, 0)) . "\n";
    exit(0);
}
fwrite(STDERR, "mode?\n"); exit(2);
