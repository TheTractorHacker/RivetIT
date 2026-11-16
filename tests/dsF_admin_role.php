<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-52: validateAdminRole() follows role_is_admin, not role id 3. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$code = 'const WORDING_ROLECHECK_FAILED = "x"; $_SESSION = []; ' . dsF_function_source($root . '/functions.php', 'validateAdminRole')
      . ' $GLOBALS["session_user_role"] = (int) $argv[1]; $GLOBALS["session_is_admin"] = (bool) (int) $argv[2]; validateAdminRole(); echo "PASSED";';
$run = fn (int $role, int $admin) => shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . " $role $admin 2>/dev/null");
dsF_ok($run(9, 1) === 'PASSED', 'custom admin role (id 9, role_is_admin = 1) is accepted');
dsF_ok($run(3, 1) === 'PASSED', 'built-in Administrator still accepted');
dsF_ok($run(3, 0) !== 'PASSED', 'role id 3 without role_is_admin is no longer enough');
dsF_ok($run(2, 0) !== 'PASSED', 'a technician is refused');
dsF_done();
