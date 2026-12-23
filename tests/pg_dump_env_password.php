<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * deploy/lib/pg_dump_env.php, the helper backup.sh and restore.sh ask for the PostgreSQL connection, run as they run it (its own PHP process)
 * on a SCRATCH database: a saved password comes through; one that cannot be opened is an error, never an empty password. No PostgreSQL server
 * is needed.   RIVETIT_TEST_DB=1 ... php tests/pg_dump_env_password.php
 */
require __DIR__ . '/support/security_lib.php';
require_once "$root/includes/event_bus.php";
require_once "$root/includes/rmm_bootstrap.php";

$rmm = rivetRmmModule($mysqli);
$before = $rmm->settings()->dataStore();
$run = function () use ($root): array {
    $p = proc_open([PHP_BINARY, "$root/deploy/lib/pg_dump_env.php", $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    return [proc_close($p), (string) $out, (string) $err];
};
$password = 'pg secret ' . bin2hex(random_bytes(6));
$errors = $rmm->dataStoreSwitch()->saveConnection(['host' => '127.0.0.1', 'port' => 5432, 'database' => 'rmm_scratch', 'user' => 'rmm', 'password' => $password, 'sslmode' => 'prefer', 'schema' => 'public']);
$ok($errors === [], 'connection saved: ' . implode('; ', $errors));
$rmm->settings()->set(['data_store' => \RivetCore\Rmm\Store\RmmDataStoreKind::POSTGRES]);
[$rc, $out, $err] = $run();
$ok($rc === 0 && preg_match("/^export RIVETCORE_PG_PASSWORD_B64='([^']+)'/m", $out, $m) === 1 && base64_decode($m[1]) === $password, "the saved password comes through (exit $rc) " . trim($err));
$ok($rc === 0 && preg_replace('/^export RIVETCORE_PG_[A-Z0-9_]+=\'[^\']*\'\n/m', '', $out) === '', 'standard output holds only export lines');
$mysqli->query("UPDATE rmm_data_store_connection SET password_sealed = 'ENC3:damaged'");
[$rc, $out, $err] = $run();
$ok($rc !== 0 && $out === '' && str_contains($err, 'cannot be opened'), "a password that cannot be opened is an error, and nothing is printed (exit $rc) " . trim($err));
$rmm->settings()->set(['data_store' => $before]);
[$rc, $out] = $run();
$ok($rc === 0 && $out === '', 'on the MariaDB store it prints nothing');
$mysqli->query('DELETE FROM rmm_data_store_connection');
exit($fails > 0 ? 1 : 0);
