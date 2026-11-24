<?php
declare(strict_types=1);
/*
 * IT-RT3 (#91): no test may reach the HOST's own database server (it holds the live databases). One shared check, used by dsF_db(), itrtDb() and
 * i34_bootstrap.php, instead of a path-string comparison in one helper:
 *   - a unix socket is resolved to what it IS (device + inode), so a symlink, a bind mount or a different spelling of /run/mysqld/mysqld.sock is still
 *     the host server; the comparison set is the usual default socket locations that exist on this box;
 *   - host "" / "localhost" with no socket falls back to PHP's mysqli.default_socket (php -d mysqli.default_socket=<private socket> is the way to point
 *     it elsewhere) and is refused when that is a host socket or unknown;
 *   - a loopback host (127.x, ::1, 0.0.0.0, any spelling) on port 3306 is the host server over TCP.
 * RIVETIT_TEST_ALLOW_HOST_DB=1 says it out loud and lets it through. The check never connects to anything.
 */
if (!function_exists('rivetitTestHostDbReason')) {
    /** @return list<string> "dev:ino" of every default host database socket that exists */
    function rivetitTestHostDbSocketIds(): array
    {
        $ids = [];
        foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/run/mysqld/mariadb.sock', '/run/mysqld/mysql.sock', '/tmp/mysql.sock', '/var/lib/mysql/mysql.sock', '/var/lib/mysql/mysqld.sock'] as $s) {
            $st = @stat($s);
            if ($st !== false) {
                $ids[$st['dev'] . ':' . $st['ino']] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return string|null why this target is the host's database server (null = it is not) */
    function rivetitTestHostDbReason(string $host, string $socket, ?int $port = null, ?string $iniSocket = null): ?string
    {
        if (getenv('RIVETIT_TEST_ALLOW_HOST_DB') === '1') {
            return null;
        }
        $host = strtolower(trim($host));
        $iniSocket = $iniSocket ?? (string) ini_get('mysqli.default_socket');
        if ($host === '' || $host === 'localhost') {
            $eff = $socket !== '' ? $socket : $iniSocket;
            if ($eff === '') {
                return 'no socket was given and mysqli.default_socket is empty, so the connection would go to the host\'s default socket';
            }
            $st = @stat($eff);
            if ($st === false) {
                return null;   // nothing there: the connect will simply fail
            }
            if (in_array($st['dev'] . ':' . $st['ino'], rivetitTestHostDbSocketIds(), true)) {
                return "the socket $eff is the host's database server";
            }

            return null;
        }
        require_once __DIR__ . '/redis_isolation.php';
        if (($port === null || $port === 3306) && rivetitTestHostIsLoopback($host)) {
            return "$host:" . ($port ?? 3306) . ' is the host\'s database server over TCP';
        }

        return null;
    }

    /** Exits 2 with a message when the target is the host's database server. */
    function rivetitTestRequirePrivateDb(string $host, string $socket, ?int $port = null): void
    {
        $why = rivetitTestHostDbReason($host, $socket, $port);
        if ($why !== null) {
            fwrite(STDERR, "Refusing: no private test database server: $why. Set RIVETIT_TEST_DB_SOCK (or RIVETIT_TEST_DB_HOST/_PORT) to a private server, or RIVETIT_TEST_ALLOW_HOST_DB=1 to use the host's MariaDB on purpose.\n");
            exit(2);
        }
    }

    /** A usable vendor/ for tests that run the real application code: this checkout's, or the one named by RIVETIT_TEST_VENDOR (a worktree can carry an incomplete one). '' when none. */
    function rivetitTestUsableVendor(string $root): string
    {
        foreach ([$root . '/vendor', (string) getenv('RIVETIT_TEST_VENDOR')] as $cand) {
            if ($cand === '' || !is_file($cand . '/autoload.php')) {
                continue;
            }
            exec(escapeshellcmd(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($cand . '/autoload.php', true) . ';') . ' >/dev/null 2>&1', $o, $rc);
            if ($rc === 0) {
                return $cand;
            }
        }

        return '';
    }
}
