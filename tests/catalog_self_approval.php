<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-159: a requester who is the only named approver does not approve their own request while an administrator exists. Scratch DB only. */
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) exit(2);
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) exit(2);
$db->query("SET SESSION sql_mode=''");
require __DIR__ . '/../vendor/autoload.php';
use ITFlow\ITSM\ServiceCatalogService;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$db->query("DELETE FROM users"); $db->query("DELETE FROM user_roles");
$db->query("INSERT INTO user_roles (role_id, role_name, role_is_admin, role_type) VALUES (1,'Admin',1,1),(2,'Tech',0,1)");
foreach ([[10, 1], [11, 2], [12, 2]] as [$id, $role]) { $db->query("INSERT INTO users SET user_id=$id, user_name='u$id', user_email='u$id@x.test', user_password='x', user_type=1, user_status=1, user_role_id=$role"); }
$svc = new ServiceCatalogService($db);
$ids = fn(array $a) => array_map(fn($x) => $x['user'], $a);
$ok($ids($svc->resolveApprovers(['approver_type' => 'user', 'approver_id' => 11], 0, 0, 11)) === [10], 'requester is the only named approver: the administrator decides instead');
$ok($ids($svc->resolveApprovers(['approver_type' => 'user', 'approver_id' => 11], 0, 0, 12)) === [11], 'a different requester: the named approver as before');
$ok($ids($svc->resolveApprovers(['approver_type' => 'role', 'approver_id' => 2], 0, 0, 11)) === [12], 'role approvers: the requester is dropped when others remain');
$ok($ids($svc->resolveApprovers(['approver_type' => 'role', 'approver_id' => 1], 0, 0, 10)) === [10], 'the only administrator may still approve (nobody else can)');
exit($fails ? 1 : 0);
