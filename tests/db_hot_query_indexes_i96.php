<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * Issue #96: the hot-query indexes. SCRATCH DB ONLY (name must contain "scratch").
 *
 *   DSC_DB=idx96_scratch DSC_USER=... DSC_PASS=... php tests/db_hot_query_indexes_i96.php
 *
 * Loads nothing itself: point it at a schema-only copy of db.sql from BEFORE the step (or the new db.sql, both work, since the migration
 * is idempotent). It finds the real step out of admin/database_updates.php, runs it twice, and checks that the indexes exist
 * and that the hot queries use them.
 */
$root = dirname(__DIR__);
$db = getenv('DSC_DB') ?: ''; $user = getenv('DSC_USER') ?: ''; $pass = getenv('DSC_PASS') ?: '';
if (!str_contains($db, 'scratch') || $user === '') { fwrite(STDERR, "Refusing: a scratch DB (name contains 'scratch') is required.\n"); exit(1); }
$m = mysqli_connect('localhost', $user, $pass, $db);
if (!$m) { fwrite(STDERR, "Cannot connect\n"); exit(1); }
$f = 0; $ok = function (bool $c, string $msg) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $msg . "\n"; if (!$c) { $f++; } };

// Pull the exact ALTER statements out of the migration step so the test cannot drift from what ships.
$src = (string) file_get_contents("$root/admin/database_updates.php");
// Found by its comment, not by a number: the step was renumbered once when it merged, and the number differs between editions.
$found = preg_match('/\/\/ DB (\d+\.\d+\.\d+): indexes for hot queries/', $src, $vm, PREG_OFFSET_CAPTURE);
$ok((bool) $found, 'the hot-query index migration step exists');
$version = $found ? $vm[1][0] : '';
$start = $found ? $vm[0][1] : 0;
$end = $found ? strpos($src, "'$version'", $start + 20) : false;
$block = $end !== false ? substr($src, $start, $end - $start) : '';
preg_match_all('/mysqli_query\(\$mysqli, "(ALTER TABLE[^"]+)"\)/s', $block, $mm);
$alters = $mm[1] ?? [];
$ok(count($alters) === 2, 'the step runs two ALTER TABLE statements (notifications, tickets)');
preg_match('/"(\d+\.\d+\.\d+)"/', (string) file_get_contents("$root/includes/database_version.php"), $latest);
$ok($version !== '' && version_compare($latest[1] ?? '0', $version, '>='), "LATEST_DATABASE_VERSION is at least the step's $version");

$run = function () use ($m, $alters) { foreach ($alters as $q) { if (!mysqli_query($m, $q)) { return mysqli_error($m); } } return ''; };
$ok($run() === '', 'migration applies on the scratch schema');
$ok($run() === '', 'migration is idempotent (second run, no error)');

$has = function (string $t, string $idx) use ($m): bool {
    $r = mysqli_query($m, "SHOW INDEX FROM `$t` WHERE Key_name = '$idx'");
    return $r && mysqli_num_rows($r) > 0;
};
$ok($has('notifications', 'idx_notifications_user_dismissed'), 'notifications index exists');
$ok($has('tickets', 'idx_tickets_assigned_closed'), 'tickets (assigned,closed) index exists');
$ok($has('tickets', 'idx_tickets_contact'), 'tickets contact index exists');
$ok($has('tickets', 'idx_tickets_number'), 'tickets number index exists');

// Give the optimiser something to chew on (scratch only), then EXPLAIN the hot queries.
mysqli_query($m, "INSERT IGNORE INTO tickets (ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_details, ticket_status, ticket_assigned_to, ticket_contact_id, ticket_client_id) "
    . "SELECT seq, 'T', seq, 's', 'd', 1, seq % 40, seq % 500, seq % 100 FROM (SELECT a.n + b.n*10 + c.n*100 + d.n*1000 + 1 AS seq FROM "
    . "(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a, "
    . "(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b, "
    . "(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c, "
    . "(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) d) t");
mysqli_query($m, "ANALYZE TABLE tickets");
$key = function (string $sql) use ($m): string {
    $r = mysqli_query($m, "EXPLAIN $sql");
    $row = $r ? mysqli_fetch_assoc($r) : [];
    return (string) ($row['key'] ?? '');
};
$ok($key("SELECT ticket_id FROM tickets WHERE ticket_assigned_to = 7 AND ticket_closed_at IS NULL") === 'idx_tickets_assigned_closed', 'EXPLAIN: assigned + open uses idx_tickets_assigned_closed');
$ok($key("SELECT ticket_id FROM tickets WHERE ticket_contact_id = 42") === 'idx_tickets_contact', 'EXPLAIN: by contact uses idx_tickets_contact');
$ok($key("SELECT ticket_id FROM tickets WHERE ticket_number = 123") === 'idx_tickets_number', 'EXPLAIN: by number uses idx_tickets_number');
mysqli_query($m, "INSERT INTO notifications (notification_type, notification, notification_user_id) SELECT 'x','y', ticket_id % 10 FROM tickets");
mysqli_query($m, "ANALYZE TABLE notifications");
$ok($key("SELECT notification_id FROM notifications WHERE notification_user_id = 3 AND notification_dismissed_at IS NULL ORDER BY notification_timestamp DESC") === 'idx_notifications_user_dismissed', 'EXPLAIN: notification bell uses idx_notifications_user_dismissed');

exit($f ? 1 : 0);
