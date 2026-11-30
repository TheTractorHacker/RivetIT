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
rivetitTestRequireScratchKey();               // IT-RT17: nor is the host's live key file: a database test run names its own scratch key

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
if ((getenv('RIVETIT_TEST_DB') === '1' || getenv('RIVETIT_TEST_DB_SOCK') !== false || getenv('RIVETIT_TEST_DB_HOST') !== false) && getenv('RIVETIT_TEST_ALLOW_HOST_DB') !== '1' && PHP_SAPI === 'cli') {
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

/*
 * IT-RT8 (#91): the check above only ran for a test that set RIVETIT_TEST_DB=1 (or named a private server). A test that connects with a bare
 * new mysqli('localhost', ...) and none of those variables used the host's default socket (the LIVE databases). Every test requires this file first
 * (tests/redis_isolation_scan.php enforces it), so the pin is unconditional here: when php's default mysqli socket is the host's (or empty), it is pointed at
 * a path that does not exist, in this process and, through PHP_INI_SCAN_DIR, in every child. A test that really means the host's server says so with
 * RIVETIT_TEST_ALLOW_HOST_DB=1. A test that names its own socket (explicit argument, or php -d mysqli.default_socket=<private>) is not affected.
 *
 * The same private ini folder gives every child php -S server its own session.save_path (they all used the shared /tmp: 90,000+ sess_* files); it is
 * removed, sessions included, when this process ends.
 */
if (PHP_SAPI === 'cli' && !defined('RIVETIT_TEST_BOOT_PINNED')) {
    define('RIVETIT_TEST_BOOT_PINNED', 1);
    $rtLines = [];
    $rtDsc = (string) getenv('DSC_SOCK');   // the DSC_* family names its private server this way (DSC_DB / DSC_USER / DSC_PASS / DSC_SOCK)
    if ($rtDsc !== '' && getenv('RIVETIT_TEST_ALLOW_HOST_DB') !== '1' && getenv('RIVETIT_TEST_DB_SOCK') === false && getenv('RIVETIT_TEST_DB_HOST') === false) {
        rivetitTestRequirePrivateDb('', $rtDsc, null);
        ini_set('mysqli.default_socket', $rtDsc);
        $rtLines[] = 'mysqli.default_socket="' . $rtDsc . '"';
    } elseif (getenv('RIVETIT_TEST_ALLOW_HOST_DB') !== '1' && getenv('RIVETIT_TEST_DB_SOCK') === false && getenv('RIVETIT_TEST_DB_HOST') === false
        && rivetitTestHostDbReason('', '', null) !== null) {
        ini_set('mysqli.default_socket', '/nonexistent/rivetit-test-no-host-socket');
        $rtLines[] = 'mysqli.default_socket="/nonexistent/rivetit-test-no-host-socket"';
    }
    $rtDir = sys_get_temp_dir() . '/rivetit-test-sess-' . bin2hex(random_bytes(6));
    if (@mkdir($rtDir . '/sess', 0700, true)) {
        ini_set('session.save_path', $rtDir . '/sess');
        $rtLines[] = 'session.save_path="' . $rtDir . '/sess"';
        file_put_contents($rtDir . '/zz-rivetit-test-sess.ini', implode("\n", $rtLines) . "\n");
        $rtScan = (string) (getenv('PHP_INI_SCAN_DIR') ?: PHP_CONFIG_FILE_SCAN_DIR);
        putenv('PHP_INI_SCAN_DIR=' . ($rtScan !== '' ? $rtScan . ':' : '') . $rtDir);
        $rtClean = static function () use ($rtDir): void {
            foreach ((array) @glob($rtDir . '/sess/*') as $f) { @unlink($f); }
            @rmdir($rtDir . '/sess'); @unlink($rtDir . '/zz-rivetit-test-sess.ini'); @rmdir($rtDir);
        };
        register_shutdown_function($rtClean);
        if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT, SIGHUP] as $rtSig) { pcntl_signal($rtSig, static function () use ($rtClean): void { $rtClean(); exit(143); }); }
        }
        unset($rtScan, $rtClean, $rtSig);
    }
    unset($rtLines, $rtDir, $rtDsc);
}
