<?php
declare(strict_types=1);
/*
 * RR4-9: the ONE bootstrap every PHP test file under tests/ requires as its first statement (tests/redis_isolation_scan.php enforces it).
 * It loads tests/support/redis_isolation.php, which refuses the LIVE Redis (127.0.0.1:6380, in any spelling) and otherwise points this
 * process and every child it starts at an unreachable port, so no test can write rivetit:* keys to the live Redis by accident.
 * A test that needs a working Redis starts its own throwaway server (rivetitTestStartRedis()).
 * Shell tests (*.sh) and node runners that launch php / redis export RIVETIT_REDIS_PORT=1 (or their own port) instead.
 */
require_once __DIR__ . '/redis_isolation.php';
require_once __DIR__ . '/test_db_guard.php';   // IT-RT3: the host's own database server is never a test target

/*
 * IT-RT4 (#91): every test that opens a database does it under RIVETIT_TEST_DB=1, and ~90 of them connect straight with new mysqli('localhost', ...)
 * (the default socket) instead of through dsF_db() / itrtDb(), so the host-DB check in dsF_db() never ran for them. The bootstrap is the one file every
 * test already requires first, so the check runs here for all of them:
 *   - the target named by RIVETIT_TEST_DB_HOST / _PORT / _SOCK must not be the host's own database server (exit 2);
 *   - a direct 'localhost' connect uses mysqli.default_socket, so that setting is pointed at RIVETIT_TEST_DB_SOCK (socket mode), or at a path that does
 *     not exist (TCP mode), instead of whatever php.ini says (the host's /run/mysqld/mysqld.sock);
 *   - RIVETIT_TEST_ALLOW_HOST_DB=1 says out loud that the host's server is meant.
 * Children a test starts do not inherit ini_set(); they need -d mysqli.default_socket=... or their own RIVETIT_TEST_DB_* handling.
 */
if (getenv('RIVETIT_TEST_DB') === '1' && getenv('RIVETIT_TEST_ALLOW_HOST_DB') !== '1' && PHP_SAPI === 'cli') {
    $rtHost = (string) getenv('RIVETIT_TEST_DB_HOST');
    $rtSock = (string) getenv('RIVETIT_TEST_DB_SOCK');
    rivetitTestRequirePrivateDb($rtHost, $rtSock, $rtHost !== '' ? (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306) : null);
    if ($rtHost !== '') {
        ini_set('mysqli.default_socket', '/nonexistent/rivetit-test-no-host-socket');
    } elseif ($rtSock !== '') {
        ini_set('mysqli.default_socket', $rtSock);
    }
    // IT-RT5: ini_set() is not inherited by the php -S servers and cron children a test starts (they would connect to the host's default socket with the
    // scratch credentials). A one-line ini in a private folder, appended to PHP_INI_SCAN_DIR (which every child inherits), pins them as well.
    $rtPin = $rtHost !== '' ? '/nonexistent/rivetit-test-no-host-socket' : $rtSock;
    if ($rtPin !== '') {
        $rtDir = sys_get_temp_dir() . '/rivetit-test-ini-' . bin2hex(random_bytes(6));
        if (@mkdir($rtDir, 0700) && @file_put_contents($rtDir . '/zz-rivetit-test-db.ini', "mysqli.default_socket=\"" . $rtPin . "\"\n") !== false) {
            $rtScan = (string) (getenv('PHP_INI_SCAN_DIR') ?: PHP_CONFIG_FILE_SCAN_DIR);
            putenv('PHP_INI_SCAN_DIR=' . ($rtScan !== '' ? $rtScan . ':' : '') . $rtDir);
            register_shutdown_function(static function () use ($rtDir): void {
                @unlink($rtDir . '/zz-rivetit-test-db.ini');
                @rmdir($rtDir);
            });
        }
        unset($rtDir, $rtScan);
    }
    unset($rtHost, $rtSock, $rtPin);
}

// IT-RT8: the Redis-less fallback counters (rivetRateLimitLocal) are files; a test run gets a folder of its own (inherited by the servers it starts), so a counter
// left by the previous run, or by another test, never decides this run's result. Removed at exit.
if (getenv('RIVETIT_RL_LOCAL_DIR') === false || getenv('RIVETIT_RL_LOCAL_DIR') === '') {
    $rtRl = sys_get_temp_dir() . '/rivetit-test-rl-' . bin2hex(random_bytes(6));
    if (@mkdir($rtRl, 0700)) {
        putenv('RIVETIT_RL_LOCAL_DIR=' . $rtRl);
        $_ENV['RIVETIT_RL_LOCAL_DIR'] = $rtRl;
        register_shutdown_function(static function () use ($rtRl): void {
            foreach ((array) glob($rtRl . '/*/*') as $f) { @unlink($f); }
            foreach ((array) glob($rtRl . '/*', GLOB_ONLYDIR) as $d) { @rmdir($d); }
            @rmdir($rtRl);
        });
    }
    unset($rtRl);
}
