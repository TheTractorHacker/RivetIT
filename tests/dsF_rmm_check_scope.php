<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-97: cross-department RMM policy actions need an unrestricted account (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
$db->query("DELETE FROM user_client_permissions");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
dsF_ok(!userIsDepartmentUnrestricted($db, 5, false), 'department-restricted agent is not unrestricted');
dsF_ok(userIsDepartmentUnrestricted($db, 6, false), 'agent without restriction rows is');
dsF_ok(userIsDepartmentUnrestricted($db, 5, true), 'administrator always is');
dsF_ok(!userIsDepartmentUnrestricted($db, 0, false), 'no user is not');
$s = (string) file_get_contents($root . '/agent/post/rmm_check.php');
dsF_ok(substr_count($s, 'userIsDepartmentUnrestricted(') === 3, 'push, remove and delete policy are gated');
$db->query("DELETE FROM user_client_permissions");
dsF_done();
