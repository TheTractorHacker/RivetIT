<?php
declare(strict_types=1);
/*
 * RR2-3: no test may reach the LIVE Redis (127.0.0.1:6380, the built-in default of RedisSettings / includes/redis_functions.php).
 *
 * A `php -S` server or a child process started by a test inherits the test's environment; with no RIVETIT_REDIS_* set the app falls back to the
 * live default and writes rivetit:* keys there (rate-limit counters, event channels, locks) that real users share. Requiring this file at
 * the top of a test (before any child is started)
 *   - REFUSES to run when RIVETIT_REDIS_HOST/PORT explicitly name the live default (any loopback / unspecified / v4-mapped spelling of the host: 127.1, 0.0.0.0, 2130706433, localhost., ip6-localhost, ::ffff:127.0.0.1 ..., port 6380);
 *   - otherwise, when no Redis target was given, points the whole process tree at an UNREACHABLE port (127.0.0.1:1), so the Redis guards fail open;
 *   - a test that needs a working Redis starts its own throwaway server with rivetitTestStartRedis() and passes that port.
 * Children given an explicit environment array must add rivetitTestRedisEnv() to it (they do not inherit putenv()).
 */
if (!function_exists('rivetitTestRedisEnv')) {
    /**
     * RR4-8: the host as an address, whatever way it is spelled: IPv4 in decimal / octal / hex and short forms (127.1, 2130706433, 0x7f.1,
     * 017700000001), IPv6 (::1, ::, ::ffff:127.0.0.1 and the v4-compatible form), a trailing dot, brackets, a zone id, names (localhost,
     * ip6-localhost, anything else through the resolver). True when ANY address it names is loopback, unspecified (0.0.0.0, ::) or a
     * v4-mapped one of those: on Linux every one of them reaches the live listener on 127.0.0.1 / ::1.
     */
    function rivetitTestHostIsLoopback(string $host): bool
    {
        $h = strtolower(trim($host));
        $h = (string) preg_replace('/%.*$/', '', trim($h, "[] \t"));   // brackets, zone id
        $h = rtrim($h, '.');
        if ($h === '' || str_starts_with($h, 'unix:') || str_starts_with($h, '/')) {
            return true;   // empty = the default (live); a socket path is refused outright: a test never needs one
        }
        $v4 = static function (string $a): ?int {   // inet_aton rules: 1-4 parts, each decimal / 0octal / 0xhex, the last part fills the rest
            $parts = explode('.', $a);
            if (count($parts) > 4 || in_array('', $parts, true)) {
                return null;
            }
            $n = [];
            foreach ($parts as $p) {
                if (preg_match('/^0x[0-9a-f]+$/', $p)) {
                    $n[] = (int) hexdec($p);
                } elseif (preg_match('/^0[0-7]*$/', $p)) {
                    $n[] = (int) octdec($p);
                } elseif (preg_match('/^[1-9][0-9]*$/', $p)) {
                    $n[] = (int) $p;
                } else {
                    return null;
                }
            }
            $last = array_pop($n);
            $max = 256 ** (4 - count($n)) - 1;
            foreach ($n as $x) {
                if ($x > 255) {
                    return null;
                }
            }
            if ($last > $max) {
                return null;
            }
            $v = $last;
            foreach ($n as $i => $x) {
                $v += $x * (256 ** (3 - $i));
            }

            return $v;
        };
        $v4Loop = static fn (int $v): bool => ($v >> 24) === 127 || ($v >> 24) === 0;   // 127.0.0.0/8 and 0.0.0.0/8
        if (($n = $v4($h)) !== null) {
            return $v4Loop($n);
        }
        if (str_contains($h, ':')) {
            $bin = @inet_pton($h);
            if ($bin === false || strlen($bin) !== 16) {
                return true;   // not parseable as an address: fail closed
            }
            if ($bin === str_repeat("\0", 15) . "\1" || $bin === str_repeat("\0", 16)) {
                return true;   // ::1, ::
            }
            if (strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0 || strncmp($bin, str_repeat("\0", 12), 12) === 0) {   // ::ffff:a.b.c.d, ::a.b.c.d
                return $v4Loop((int) unpack('N', substr($bin, 12, 4))[1]);
            }

            return false;
        }
        if ($h === 'localhost' || str_ends_with($h, '.localhost') || in_array($h, ['ip6-localhost', 'ip6-loopback', 'localhost.localdomain'], true)) {
            return true;
        }
        foreach ((array) @gethostbynamel($h) as $ip) {
            if (($n = $v4((string) $ip)) !== null && $v4Loop($n)) {
                return true;
            }
        }

        return false;
    }

    function rivetitTestIsLiveRedis(string $host, string $port): bool
    {
        $p = trim($port);

        return ($p === '' || (int) $p === 6380) && rivetitTestHostIsLoopback($host);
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
