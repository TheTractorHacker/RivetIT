<?php
declare(strict_types=1);
/*
 * RR2-3: no test may reach the LIVE Redis (127.0.0.1:6380, the built-in default of RedisSettings / includes/redis_functions.php).
 *
 * A `php -S` server or a child process started by a test inherits the test's environment; with no RIVETIT_REDIS_* set the app falls back to the
 * live default and writes rivetit:* keys there (rate-limit counters, event channels, locks) that real users share. Requiring this file at
 * the top of a test (before any child is started)
 *   - REFUSES to run when RIVETIT_REDIS_HOST/PORT explicitly name the live default (host 127.0.0.1/localhost, port 6380);
 *   - otherwise, when no Redis target was given, points the whole process tree at an UNREACHABLE port (127.0.0.1:1), so the Redis guards fail open;
 *   - a test that needs a working Redis starts its own throwaway server with rivetitTestStartRedis() and passes that port.
 * Children given an explicit environment array must add rivetitTestRedisEnv() to it (they do not inherit putenv()).
 */
if (!function_exists('rivetitTestRedisEnv')) {
    function rivetitTestIsLiveRedis(string $host, string $port): bool
    {
        $h = strtolower(trim($host));
        $p = trim($port);

        return ($h === '' || in_array($h, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)) && ($p === '' || (int) $p === 6380);
    }

    /** Apply the isolation to this process and return the entries to put in an explicit child environment. @return array<string,string> */
    function rivetitTestRedisEnv(): array
    {
        $host = (string) (getenv('RIVETIT_REDIS_HOST') ?: '');
        $port = (string) (getenv('RIVETIT_REDIS_PORT') ?: '');
        if ($port !== '' && rivetitTestIsLiveRedis($host, $port)) {
            $msg = "Refusing: RIVETIT_REDIS_PORT=$port names the live Redis (127.0.0.1:6380). Tests must use their own redis-server or an unreachable port.";
            if (defined('STDERR')) {
                fwrite(STDERR, $msg . "\n");
            } else {
                error_log($msg);   // php -S router: no STDERR constant
                http_response_code(500);
            }
            exit(2);
        }
        if ($port === '') {
            $host = '127.0.0.1';
            $port = '1';   // unreachable: the guards fail open and nothing is written anywhere
        }
        if ($host === '') {
            $host = '127.0.0.1';
        }
        putenv("RIVETIT_REDIS_HOST=$host");
        putenv("RIVETIT_REDIS_PORT=$port");
        $_ENV['RIVETIT_REDIS_HOST'] = $host;
        $_ENV['RIVETIT_REDIS_PORT'] = $port;

        return ['RIVETIT_REDIS_HOST' => $host, 'RIVETIT_REDIS_PORT' => $port];
    }

    /**
     * Start a throwaway redis-server on a random high port (no persistence), wait for it, point this process tree at it and stop it at exit.
     * @return array{port:int, env:array<string,string>}|null null when redis-server is not installed or did not start
     */
    function rivetitTestStartRedis(): ?array
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
        if ($sock === false) {
            return null;
        }
        $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1];
        fclose($sock);
        $proc = @proc_open(['redis-server', '--port', (string) $port, '--save', '', '--appendonly', 'no', '--bind', '127.0.0.1'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        register_shutdown_function(static function () use ($proc): void { proc_terminate($proc); });
        for ($i = 0; $i < 50; $i++) {
            if (($c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2)) !== false) {
                fclose($c);
                putenv('RIVETIT_REDIS_HOST=127.0.0.1');
                putenv("RIVETIT_REDIS_PORT=$port");
                $_ENV['RIVETIT_REDIS_HOST'] = '127.0.0.1';
                $_ENV['RIVETIT_REDIS_PORT'] = (string) $port;

                return ['port' => $port, 'env' => ['RIVETIT_REDIS_HOST' => '127.0.0.1', 'RIVETIT_REDIS_PORT' => (string) $port]];
            }
            usleep(100000);
        }
        proc_terminate($proc);

        return null;
    }

    rivetitTestRedisEnv();
}
