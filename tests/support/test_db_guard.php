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
            $st = file_exists($s) ? stat($s) : false;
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
            $st = file_exists($eff) ? stat($eff) : false;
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

    /**
     * IT-RT17: why this test run's key file is not an explicit scratch key (null = it is). A test run that names a database (RIVETIT_TEST_DB / DSC_SOCK) must say which key file it uses:
     * KeyStore falls back to the host's LIVE /etc/rivetit/keys.json when RIVETIT_KEYFILE is unset, so a scratch install's settings were encrypted (or decrypted) under the live key.
     * Refused: unset or empty; the default path in any spelling (relative, symlink, ..); anything inside /etc/rivetit; the same file by device+inode. The file is never opened or read.
     */
    function rivetitTestKeyfileReason(?string $value, string $live = '/etc/rivetit/keys.json'): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return 'RIVETIT_KEYFILE is not set, so the key store would use the host\'s live ' . $live;
        }
        $abs = $value[0] === '/' ? $value : (string) getcwd() . '/' . $value;
        $parts = [];
        foreach (explode('/', $abs) as $seg) {
            if ($seg === '' || $seg === '.') { continue; }
            if ($seg === '..') { array_pop($parts); continue; }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        $liveDir = rtrim(dirname($live), '/');
        $candidates = [$norm];
        $real = @realpath($value);
        if ($real !== false) { $candidates[] = $real; }
        $realDir = @realpath(dirname($norm));
        if ($realDir !== false) { $candidates[] = rtrim($realDir, '/') . '/' . basename($norm); }
        foreach ($candidates as $c) {
            if ($c === $live || str_starts_with($c . '/', $liveDir . '/')) {
                return "RIVETIT_KEYFILE=$value is the host's live key location ($live)";
            }
        }
        $st = @stat($live);
        $st2 = @stat($norm);
        if ($st !== false && $st2 !== false && $st['dev'] === $st2['dev'] && $st['ino'] === $st2['ino']) {
            return "RIVETIT_KEYFILE=$value is the same file as the host's live key ($live)";
        }

        return null;
    }

    /** True when this process is a database test run (it names a database to test against). */
    function rivetitTestIsDbRun(): bool
    {
        $a = getenv('RIVETIT_TEST_DB');
        $b = getenv('DSC_SOCK');
        $c = getenv('RIVETIT_TEST_DB_HOST');   // IT-RT18: naming a test database host or socket is a database run too (the bootstrap's own DB guard keys on these)
        $d = getenv('RIVETIT_TEST_DB_SOCK');

        return ($a !== false && $a !== '' && $a !== '0') || ($b !== false && $b !== '') || ($c !== false && $c !== '') || ($d !== false && $d !== '');
    }

    /** Exits 2 when a database test run has no explicit scratch key file. RIVETIT_TEST_ALLOW_LIVE_KEY is deliberately not a thing: use a scratch key. */
    function rivetitTestRequireScratchKey(): void
    {
        if (!rivetitTestIsDbRun()) {
            return;
        }
        $why = rivetitTestKeyfileReason((string) getenv('RIVETIT_KEYFILE'));
        if ($why !== null) {
            fwrite(STDERR, "Refusing: a database test run needs an explicit scratch key file: $why. Export RIVETIT_KEYFILE=<a scratch key file outside /etc/rivetit> (scripts/keys_cli.php generate --path=... makes one).\n");
            exit(2);
        }
        // IT-RT18: a scratch path that does not exist passes (pure DB tests never need it) but a test that encrypts a setting then dies with 'Refusing to store a secret in cleartext'. Say so up front; the file is only stat'ed, never read or written.
        $kf = trim((string) getenv('RIVETIT_KEYFILE'));
        if ($kf !== '' && !file_exists($kf)) {
            fwrite(STDERR, "NOTE: RIVETIT_KEYFILE=$kf does not exist yet; tests that encrypt settings will stop with 'Refusing to store a secret in cleartext'. Create it first: php scripts/keys_cli.php generate --fresh --path=$kf\n");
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
