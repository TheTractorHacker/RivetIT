<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
// IT-RT21: approvalContactVetStamp's 4th argument (the SQL-escaped address the handler wrote). Needs a private scratch MariaDB: RIVETIT_TEST_DB_SOCK (+ RIVETIT_TEST_DB_USER / _PASS, default root with no password);
// builds its own tiny schema in a throwaway database. Exit 77 when no scratch socket is given. Never touches the application database.
$sock = getenv('RIVETIT_TEST_DB_SOCK'); if (!$sock) { echo "SKIP: RIVETIT_TEST_DB_SOCK not set\n"; exit(77); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli(null, getenv('RIVETIT_TEST_DB_USER') ?: 'root', getenv('RIVETIT_TEST_DB_PASS') ?: '', null, 0, $sock);
if ($mysqli->connect_errno) { echo "SKIP: cannot connect\n"; exit(77); }
$dbn = 'it_rt21_vet_' . getmypid();
register_shutdown_function(function () use ($mysqli, $dbn) { @$mysqli->query("DROP DATABASE IF EXISTS `$dbn`"); });
$mysqli->query("CREATE DATABASE `$dbn` CHARACTER SET utf8mb4"); $mysqli->select_db($dbn); $mysqli->set_charset('utf8mb4');
$mysqli->query("CREATE TABLE contacts (contact_id INT PRIMARY KEY, contact_email VARCHAR(200), contact_vetted_by INT NULL, contact_vetted_hash CHAR(64) NULL, contact_vetted_at DATETIME NULL)");
$mysqli->query("CREATE TABLE user_roles (role_id INT PRIMARY KEY, role_is_admin TINYINT)");
$mysqli->query("CREATE TABLE modules (module_id INT PRIMARY KEY, module_name VARCHAR(50))");
$mysqli->query("CREATE TABLE user_role_permissions (user_role_id INT, module_id INT, user_role_permission_level INT)");
$mysqli->query("CREATE TABLE users (user_id INT PRIMARY KEY, user_role_id INT)");
$mysqli->query("INSERT INTO user_roles VALUES (1,0),(2,0)"); $mysqli->query("INSERT INTO modules VALUES (1,'module_support')");
$mysqli->query("INSERT INTO user_role_permissions VALUES (1,1,3),(2,1,2)"); $mysqli->query("INSERT INTO users VALUES (10,1),(20,2)");   // user 10 = level 3, user 20 = level 2
require_once __DIR__ . '/../includes/portal_approval_guard.php';
require_once __DIR__ . '/../includes/task_approval_guard.php';
$fail = 0; function t($ok, $m) { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $m . "\n"; if (!$ok) { $fail = 1; } }
$vet = function (int $id) use ($mysqli) { $r = $mysqli->query("SELECT contact_vetted_by, contact_vetted_hash FROM contacts WHERE contact_id=$id")->fetch_row(); return $r; };
$write = function (int $id, string $raw) use ($mysqli) { $esc = $mysqli->real_escape_string($raw); $mysqli->query("REPLACE INTO contacts (contact_id, contact_email) VALUES ($id, '$esc')"); return $esc; };
foreach ([[1, "o'brien@Example.test"], [2, 'ÜMLAUT.user@exämple.test'], [3, 'Mixed.Case@EXAMPLE.test'], [4, "b@ex.test' OR '1'='1"]] as [$id, $raw]) {
    $esc = $write($id, $raw);
    t(approvalContactVetStamp($mysqli, $id, 10, $esc) === true, "level 3 stamps #$id ($raw)");
    $v = $vet($id); t($v && (int) $v[0] === 10 && $v[1] === hash('sha256', strtolower(trim($raw))), "hash of the lower-cased address for #$id");
}
// a level-2 user does not stamp, and clears a stale hash only when the address changed
$esc = $write(5, 'x@ex.test'); t(approvalContactVetStamp($mysqli, 5, 20, $esc) === false && $vet(5)[0] === null, 'level 2 never stamps');
// foreign UPDATE between the handler's write and the stamp: no stamp, and ANOTHER user's valid vet is not wiped
$esc = $write(6, 'first@ex.test'); approvalContactVetStamp($mysqli, 6, 10, $esc); $good = $vet(6);
$mysqli->query("UPDATE contacts SET contact_email='second@ex.test' WHERE contact_id=6");   // another save changed it
t(approvalContactVetStamp($mysqli, 6, 10, $esc) === false, 'foreign UPDATE then a stamp with the old address returns false');
t($vet(6) == $good, 'the existing vet row was left untouched (not wiped, not re-stamped)');
// second stamp with the NEW address works
t(approvalContactVetStamp($mysqli, 6, 10, $mysqli->real_escape_string('second@ex.test')) === true && $vet(6)[1] === hash('sha256', 'second@ex.test'), 'a stamp with the address now stored succeeds');
// the helper never interpolates the caller's string: a hostile "escaped" argument only fails to match
$mysqli->query("UPDATE contacts SET contact_vetted_by=NULL, contact_vetted_hash=NULL WHERE contact_id=1");
t(approvalContactVetStamp($mysqli, 1, 10, "x' OR '1'='1") === false && $vet(1)[0] === null, 'a hostile argument stamps nothing');
exit($fail);
