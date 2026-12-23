<?php
/**
 * RivetIT Restore Helpers (hardened)
 * - Safe recursive delete with optional root guard
 * - SQL import with DELIMITER and EOF handling
 * - Safe ZIP extraction (blocks traversal, symlinks, junk files)
 * - Config setters (idempotent + atomic)
 * - Uploads ZIP validator/extractor with MIME/signature scan and size caps
 * - Dangerous extension detector & executable content heuristic
 */

// ------------------------------
// deleteDir
// ------------------------------
if (!function_exists('deleteDir')) {
    /**
     * Delete a directory recursively.
     * @param string      $dir          Path to delete
     * @param string|null $mustBeUnder  Optional root path guard; if set, $dir must be within this root
     */
    function deleteDir(string $dir, ?string $mustBeUnder = null): void {
        $dir = rtrim($dir, DIRECTORY_SEPARATOR);
        if ($dir === '' || $dir === DIRECTORY_SEPARATOR) return;

        if ($mustBeUnder !== null) {
            $root = realpath($mustBeUnder);
            $real = realpath($dir);
            if ($root === false || $real === false || strpos($real, $root) !== 0) {
                // Refuse to delete if it's not under the allowed root
                return;
            }
        }

        if (!is_dir($dir)) return;

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $path = $item->getPathname();
            if ($item->isDir()) { @rmdir($path); }
            else { @unlink($path); }
        }
        @rmdir($dir);
    }
}

// ------------------------------
// setupCheckRestoreSql (IT-RT8 / IT-RT9)
// ------------------------------
if (!class_exists('SetupRestoreRefused')) {
    /**
     * IT-RT9: a refusal of the wizard restore. getMessage() is the full reason (for the error log); publicMessage() is what an unauthenticated visitor of the
     * install window may be shown: no schema names, no grant text, no text taken from the server.
     */
    final class SetupRestoreRefused extends RuntimeException
    {
        public function __construct(string $detail, private string $public)
        {
            parent::__construct($detail);
        }

        public function publicMessage(): string
        {
            return $this->public;
        }
    }
}

if (!function_exists('setupServerHasPublicRole')) {
    /**
     * IT-RT17: the version string the dump filter is configured with. The server's own answer to SELECT VERSION(), not the handshake string (mariadbd --version=... and SQL
     * proxies rewrite that one); a MariaDB whose VERSION() lost the word keeps it via @@version_comment. The handshake string is only the fallback when VERSION() is unreadable.
     */
    function setupServerVersionString(string $versionSql, string $handshake, string $versionComment): string {
        $v = $versionSql !== '' ? $versionSql : $handshake;
        if (stripos($v, 'mariadb') === false && stripos($versionComment, 'mariadb') !== false) {
            $v .= '-MariaDB';
        }

        return $v;
    }

    /** IT-RT12: only MariaDB >= 10.11 has the PUBLIC role; MySQL (any version) and older MariaDB cannot. An unreadable version counts as "has it" (fail closed). */
    function setupServerHasPublicRole(string $serverInfo, string $versionComment = ''): bool {
        if (stripos($serverInfo, 'mariadb') === false) {
            // IT-RT14: the handshake string is rewritten by "mariadbd --version=8.0.x" and by SQL proxies; @@version_comment still says what the server is (MariaDB: unknown version, fail closed)
            return trim($serverInfo) === '' || stripos($versionComment, 'mariadb') !== false;
        }
        $v = preg_replace('/^5\.5\.5-/', '', trim($serverInfo));
        if (!preg_match('/^(\d+)\.(\d+)/', (string) $v, $m)) {
            return true;
        }
        return (int) $m[1] > 10 || ((int) $m[1] === 10 && (int) $m[2] >= 11);
    }
}

if (!function_exists('setupCheckRestoreSql')) {
    /**
     * IT-RT8: the wizard restore used to feed db.sql to the server as config.php's account with no check at all. Same gates as deploy/restore_admin_zip.sh and
     * the restore drill: the account must be confined to its own schema (RivetRestoreAccount, the SHOW GRANTS allowlist, PUBLIC grants included, no role, no
     * other visible schema) and the whole file must pass the exact-allowlist dump filter (deploy/lib/sql_dump_filter.php), which refuses other schemas,
     * GRANT / USE / CREATE USER, LOAD_FILE, SLEEP and the rest. Throws SetupRestoreRefused (a RuntimeException) with the reason; nothing has been changed when
     * it does. The session is then pinned the way the filter models it (utf8mb4, plain sql_mode, a per-statement limit on MariaDB).
     *
     * IT-RT9: returns the context importSqlFile() needs to split the file with the SAME scan (so what runs is exactly what was checked). A server without
     * SHOW GRANTS FOR PUBLIC (MySQL, MariaDB before 10.11) throws under mysqli's exception mode: that is "no PUBLIC", not a refusal. The binary-log gate of the
     * CLI (a trigger or function cannot be created by an account without SUPER when log_bin_trust_function_creators=0) and the target's max_allowed_packet
     * are checked here too, before anything is dropped. There is no test import in the wizard (it has no private server to run one on).
     *
     * @return array{schemas:list<string>,version:string,cur:string,privs:?array,binlog:bool,packet:int}
     */
    function setupCheckRestoreSql(object $mysqli, string $sqlPath, ?string $filterPath = null): array {
        $filterPath = $filterPath ?? (__DIR__ . '/../deploy/lib/sql_dump_filter.php');
        if (!is_file($filterPath)) {
            throw new SetupRestoreRefused('the dump checker (deploy/lib/sql_dump_filter.php) is missing, so db.sql is not imported', 'the dump checker is missing, so db.sql is not imported');
        }
        require_once $filterPath;
        // one value of one query; any failure (a statement this server does not know) is "no value", never a thrown error
        $one = static function (string $q) use ($mysqli): ?string {
            try {
                $r = $mysqli->query($q);
                $row = $r ? $r->fetch_row() : null;
                return $row === null || $row === false ? null : (string) ($row[0] ?? '');
            } catch (Throwable $e) {
                return null;
            }
        };
        $all = static function (string $q) use ($mysqli): ?array {
            try {
                $r = $mysqli->query($q);
                if (!$r) {
                    return null;
                }
                $out = [];
                while (($row = $r->fetch_row())) {
                    $out[] = $row;
                }
                return $out;
            } catch (Throwable $e) {
                return null;
            }
        };
        // IT-RT10: like $one, but a FAILURE is told apart from "no row": [ok, value, errno]. A statement this server does not know (an old MySQL has no CURRENT_ROLE,
        // no APPLICABLE_ROLES) is "not applicable"; any other error (a denied or broken probe) must not read as "no role" / "no other schema"
        $probe = static function (string $q) use ($mysqli): array {
            try {
                $r = $mysqli->query($q);
                if ($r === false) {
                    return [false, null, (int) ($mysqli->errno ?? 0)];
                }
                if (!is_object($r)) {
                    return [true, null, 0];
                }
                $row = $r->fetch_row();
                return [true, $row === null || $row === false ? null : (string) ($row[0] ?? ''), 0];
            } catch (Throwable $e) {
                return [false, null, (int) $e->getCode()];
            }
        };
        $absent = static fn (int $errno): bool => in_array($errno, [1064, 1109, 1146, 1305, 1630], true);   // syntax, unknown table in information_schema, no such table / function
        $db = (string) $one('SELECT DATABASE()');
        if ($db === '') {
            throw new SetupRestoreRefused('no database is selected', 'no database is selected');
        }
        $schemas = [];
        // IT-RT10: under --skip-show-database SHOW DATABASES fails (ERROR 1227) although other schemas stay readable through grants SHOW GRANTS does not list
        // (an anonymous ''@'%' row): a failed listing used to be an EMPTY listing, which switched both the visible-schema check and the filter's deny list off.
        // information_schema.SCHEMATA is the second source; with neither, nothing is imported.
        $listed = $all('SHOW DATABASES') ?? $all('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA');
        if ($listed === null) {
            throw new SetupRestoreRefused('the schema list cannot be read', 'the schemas the database account can see cannot be listed, so it cannot be shown to be limited to the application schema; restore with deploy/restore_admin_zip.sh');
        }
        foreach ($listed as $r) {
            $schemas[] = (string) $r[0];
        }
        $grants = [];
        $rows = $all('SHOW GRANTS');
        if ($rows === null) {
            throw new SetupRestoreRefused('SHOW GRANTS failed', 'the database account\'s privileges cannot be read');
        }
        foreach ($rows as $r) {
            $grants[] = (string) $r[0];
        }
        // MariaDB >= 10.11: grants made TO PUBLIC apply to every account. Every other server has no PUBLIC and the statement is a syntax error, which mysqli
        // THROWS by default since PHP 8.1 (IT-RT9: this used to turn every legitimate restore on such a server into a refusal): it means "no such grants".
        // IT-RT12: a failure of this statement means "no PUBLIC grants" ONLY on a server that cannot have a PUBLIC role: MySQL (any version) and MariaDB < 10.11
        // (they answer 1064, 1141, 1147, 1227 ...; refusing there refused every legitimate restore). On MariaDB >= 10.11, where PUBLIC exists, only a plain
        // syntax error (1064, "no such feature") is tolerated; any other failure could be hiding table- or routine-level PUBLIC grants, so it refuses.
        $pubRows = null;
        $pubErr = 0;
        try {
            $pr = $mysqli->query('SHOW GRANTS FOR PUBLIC');
            if (is_object($pr)) {
                $pubRows = [];
                while (($row = $pr->fetch_row())) {
                    $pubRows[] = $row;
                }
            } elseif ($pr === false) {
                $pubErr = (int) ($mysqli->errno ?? 0);
            }
        } catch (Throwable $e) {
            $pubErr = (int) $e->getCode();
            $pubRows = null;
        }
        if ($pubRows === null && $pubErr !== 1064 && setupServerHasPublicRole(method_exists($mysqli, 'rt12ServerInfo') ? (string) $mysqli->rt12ServerInfo() : (string) ($mysqli->server_info ?? ''), (string) ($one('SELECT @@version_comment') ?? ''))) {
            throw new SetupRestoreRefused('SHOW GRANTS FOR PUBLIC failed (error ' . $pubErr . ')', 'the privileges granted to every account (PUBLIC) cannot be read; restore with deploy/restore_admin_zip.sh');
        }
        foreach ($pubRows ?? [] as $r) {
            $grants[] = (string) $r[0];
        }
        [$why, $privs] = RivetRestoreAccount::judge($grants, $db, $schemas);
        if ($why !== null) {
            throw new SetupRestoreRefused('the database account in config.php is not limited to the application schema (' . $why . ')',
                'the database account in config.php is not limited to the application schema; restore with deploy/restore_admin_zip.sh instead, or use the account install.sh created');
        }
        // parity with deploy/lib/common.sh _restore_account_reason: a role carries privileges SHOW GRANTS does not list, and another visible schema means the account is not confined
        [$roleOk, $role, $roleErr] = $probe("SELECT IFNULL(CURRENT_ROLE(), '')");
        if (!$roleOk && !$absent($roleErr)) {
            throw new SetupRestoreRefused('the active role cannot be read (error ' . $roleErr . ')', 'the database account\'s active role cannot be read; restore with deploy/restore_admin_zip.sh');
        }
        if ($role !== null && $role !== '' && strtoupper($role) !== 'NONE') {
            throw new SetupRestoreRefused('the restore session has an active role (' . $role . ')', 'the database account has an active role, which carries privileges that cannot be checked; restore with deploy/restore_admin_zip.sh');
        }
        [$rolesOk, $roles, $rolesErr] = $probe('SELECT COUNT(*) FROM information_schema.APPLICABLE_ROLES');
        if (!$rolesOk && !$absent($rolesErr)) {
            throw new SetupRestoreRefused('the usable roles cannot be read (error ' . $rolesErr . ')', 'the roles of the database account cannot be read; restore with deploy/restore_admin_zip.sh');
        }
        if ($roles !== null && ctype_digit($roles) && (int) $roles > 0) {
            throw new SetupRestoreRefused('the restore account can use ' . $roles . ' role(s)', 'the database account can use roles, which carry privileges that cannot be checked; restore with deploy/restore_admin_zip.sh');
        }
        $extra = array_values(array_filter($schemas, static fn (string $n): bool => !in_array(strtolower($n), ['information_schema', 'performance_schema', strtolower($db)], true)));
        if ($extra !== []) {
            throw new SetupRestoreRefused('the restore account can see other schemas (' . implode(', ', array_slice($extra, 0, 3)) . ')', 'the database account can see other schemas, so it is not limited to the application schema; restore with deploy/restore_admin_zip.sh');
        }
        $cur = (string) $one('SELECT CURRENT_USER()');
        $version = setupServerVersionString((string) ($one('SELECT VERSION()') ?? ''), (string) $mysqli->server_info, (string) ($one('SELECT @@version_comment') ?? ''));
        $lb = $all('SELECT @@global.log_bin, @@global.log_bin_trust_function_creators');
        $binlog = $lb !== null && isset($lb[0]) && (string) $lb[0][0] === '1' && (string) ($lb[0][1] ?? '') === '0';
        $packet = (int) $one('SELECT @@max_allowed_packet');
        // IT-RT14: the application's OWN schema stays on the deny list; the filter is told its name and lets a CREATE VIEW (only) qualify with it, with the exact spelling
        // (schema names are case-sensitive unless lower_case_table_names is 1 or 2). The old exclusion let trigger / routine bodies name it as well.
        $lctn = $all('SELECT @@lower_case_table_names');
        $ctx = ['schemas' => $schemas, 'deny' => $schemas, 'own' => $db, 'ownCi' => $lctn !== null && isset($lctn[0]) && in_array((string) $lctn[0][0], ['1', '2'], true), 'version' => $version, 'cur' => $cur, 'privs' => $privs, 'binlog' => $binlog, 'packet' => $packet];
        $fh = @fopen($sqlPath, 'rb');
        if (!$fh) {
            throw new SetupRestoreRefused('cannot read db.sql', 'cannot read db.sql');
        }
        $maxLen = 0;
        try {
            $f = setupRestoreFilter($ctx);
            // IT-RT12: the same cap importSqlFile applies (min(packet - 16, 256 MB)), so a statement the import would refuse is refused BEFORE the drop-all
            $stmtCap = $packet > 16 ? min(256 * 1024 * 1024, $packet - 16) : 256 * 1024 * 1024;
            $f->setSinkMaxBytes($stmtCap);   // IT-RT10: a statement the server would refuse stops the scan before it is held in memory
            // IT-RT11: length only: this pass needs the longest statement, not its text (a 600 MB INSERT no longer pins memory while it is only measured)
            $f->setStatementLengthSink(static function (int $len) use (&$maxLen): void {
                $maxLen = max($maxLen, $len);
            });
            $f->run($fh);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'max_allowed_packet') && $stmtCap >= 256 * 1024 * 1024 && $packet - 16 >= 256 * 1024 * 1024) {
                // IT-RT14: the binding cap is the wizard's own 256 MB, not the server's packet: telling the admin to raise max_allowed_packet would not help
                throw new SetupRestoreRefused('a statement exceeds the wizard\'s statement limit (' . $stmtCap . '): ' . substr($e->getMessage(), 0, 200),
                    'db.sql holds a statement larger than the browser restore accepts (256 MB); restore with deploy/restore_admin_zip.sh');
            }
            if (str_contains($e->getMessage(), 'max_allowed_packet')) {
                throw new SetupRestoreRefused('a statement exceeds the target\'s max_allowed_packet (' . $packet . '): ' . substr($e->getMessage(), 0, 200),
                    'db.sql holds a statement larger than the database server accepts (max_allowed_packet); raise it or restore with deploy/restore_admin_zip.sh');
            }
            $line = preg_match('/^line (\d+):/', $e->getMessage(), $m) ? ' (line ' . $m[1] . ')' : '';
            throw new SetupRestoreRefused('db.sql was refused by the dump checker: ' . substr($e->getMessage(), 0, 300),
                'db.sql was refused by the dump checker' . $line . '; nothing was changed. The reason is in the server\'s error log.');
        } finally {
            fclose($fh);
        }
        if ($maxLen > $stmtCap) {
            throw new SetupRestoreRefused('a statement of ' . $maxLen . ' bytes exceeds the wizard\'s statement limit (' . $stmtCap . ')',
                'db.sql holds a statement larger than the browser restore accepts (256 MB or the server\'s max_allowed_packet); restore with deploy/restore_admin_zip.sh');
        }
        if ($packet > 0 && $maxLen + 16 > $packet) {
            throw new SetupRestoreRefused('a statement of ' . $maxLen . ' bytes exceeds the target\'s max_allowed_packet (' . $packet . ')',
                'db.sql holds a statement larger than the database server accepts (max_allowed_packet); raise it or restore with deploy/restore_admin_zip.sh');
        }
        $mysqli->query("SET NAMES utf8mb4");
        $mysqli->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        if (stripos($version, 'mariadb') !== false) {
            try {
                $mysqli->query('SET SESSION max_statement_time = 900');
            } catch (Throwable $e) {
            }
        }

        return $ctx;
    }
}

if (!function_exists('setupRestoreFilter')) {
    /** @param array{schemas:list<string>,version:string,cur:string,privs:?array,binlog:bool} $ctx a filter configured exactly as setupCheckRestoreSql checked the file */
    function setupRestoreFilter(array $ctx): RivetSqlDumpFilter {
        $f = new RivetSqlDumpFilter($ctx['deny'] ?? $ctx['schemas'], $ctx['version'], $ctx['cur'], $ctx['privs']);
        $f->setBinlogNoTrust($ctx['binlog']);
        if (($ctx['own'] ?? '') !== '') {
            $f->setOwnSchema((string) $ctx['own'], !empty($ctx['ownCi']));   // IT-RT14
        }

        return $f;
    }
}

// ------------------------------
// importSqlFile
// ------------------------------
if (!function_exists('importSqlFile')) {
    /**
     * Import a SQL file via mysqli. IT-RT9: the file is split by the dump checker's OWN scan (RivetSqlDumpFilter with a statement sink), not by a line rule of
     * this function: the checker and the importer used to disagree about where a statement ends ("DROP TABLE x -- y;" is a comment to the checker and the
     * server, but ended a statement here), so what ran was not what was checked. Handles DELIMITER blocks and a last statement without a delimiter exactly like
     * the mysql client. $ctx is what setupCheckRestoreSql() returned; without it the file is scanned with a plain filter (same boundaries for any file the
     * checker accepts; a file it refuses stops the import at that point).
     *
     * @param array{schemas:list<string>,version:string,cur:string,privs:?array,binlog:bool}|null $ctx
     */
    function importSqlFile(object $mysqli, string $path, ?array $ctx = null): void {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("SQL file not found or unreadable: $path");
        }
        require_once __DIR__ . '/../deploy/lib/sql_dump_filter.php';
        $fh = fopen($path, 'rb');
        if (!$fh) throw new RuntimeException("Failed to open SQL file");

        $filter = setupRestoreFilter($ctx ?? ['schemas' => [], 'version' => (string) ($mysqli->server_info ?? ''), 'cur' => '', 'privs' => null, 'binlog' => false]);
        // IT-RT10: ONE statement per query() (never multi_query): the checker lets a ";" through only inside one trigger / routine BEGIN ... END body, and the
        // server itself then refuses any text after that compound statement, whatever a future misjudgment of a body's end would have let through
        // IT-RT11: a statement is captured whole only up to min(packet - 16, 256 MB): a target with a huge max_allowed_packet no longer lets one request hold ~1 GB
        $capture = 256 * 1024 * 1024;
        if (($ctx['packet'] ?? 0) > 16) {
            $capture = min($capture, (int) $ctx['packet'] - 16);
        }
        $filter->setSinkMaxBytes($capture);
        $filter->setStatementSink(static function (string $sql) use ($mysqli): void {
            if ($sql === '') {
                return;
            }
            if ($mysqli->query($sql) === false) {
                throw new RuntimeException("SQL error: " . $mysqli->error);
            }
        });
        $done = false;
        try {
            $filter->run($fh);
            $done = true;
        } finally {
            fclose($fh);
            // IT-RT10: the in-app dump writes SET AUTOCOMMIT = 0 and never sets it back: the connection would stay in a transaction that is rolled back at the
            // end of the request (the 'Backup Restore' log row and every later write of the wizard were lost). Commit what was imported, or undo a failed tail.
            try {
                $mysqli->query($done ? 'COMMIT' : 'ROLLBACK');
                $mysqli->query('SET autocommit = 1');
            } catch (Throwable $e) {
            }
        }
    }
}

// ------------------------------
// safeExtractZip
// ------------------------------
if (!function_exists('setupZipBudgetReason')) {
    /**
     * IT-RT10: the decompressed size an uploaded archive DECLARES (an early, cheap refusal only: IT-RT11 enforces the real bytes in setupExtractOuterZip), added up from the central directory BEFORE anything is extracted (a 614 KB upload expanded to
     * 601 MB in the temp dir of an unauthenticated visitor; deflate reaches about 1000:1). Returns a refusal text, or null when the archive is fine: at most
     * 6 GB (IT-RT11: db.sql + uploads.zip) and 20000 entries, no more than 64 times the archive's own size (plus 64 MB), and room on the temp disk (twice the size) when that can be read.
     */
    function setupZipBudgetReason(ZipArchive $zip, int $archiveBytes, string $tmpDir): ?string {
        $n = (int) $zip->numFiles;
        if ($n > 20000) {
            return 'the backup holds too many files (' . $n . ')';
        }
        $total = 0;
        $read = ['db.sql' => 1, 'uploads.zip' => 1, 'version.txt' => 1, 'backup-manifest.json' => 1, 'backup-manifest.json.enc' => 1];   // IT-RT12: only what setupExtractOuterZip writes
        for ($i = 0; $i < $n; $i++) {
            $st = $zip->statIndex($i);
            if (!is_array($st) || !isset($read[(string) ($st['name'] ?? '')])) {
                continue;
            }
            $total += max(0, (int) ($st['size'] ?? 0));
            if ($total > 6 * 1024 * 1024 * 1024) {   // IT-RT11: db.sql plus uploads.zip together (each up to 4 GB on its own, streamed against the real-bytes budget)
                return 'the backup would expand to more than 6 GB';
            }
        }
        if ($total > 64 * max(0, $archiveBytes) + 64 * 1024 * 1024) {
            return 'the backup would expand to ' . (int) ($total / 1048576) . ' MB, which is out of proportion to its size';
        }
        $free = @disk_free_space($tmpDir);
        if ($free !== false && $total * 2 > $free) {
            return 'there is not enough free space in the temporary directory to unpack the backup';
        }

        return null;
    }
}

if (!class_exists('SetupDiskBudget', false)) {
    /**
     * IT-RT11: the REAL bytes an install-window restore writes. setupZipBudgetReason() above only reads the sizes a zip DECLARES (an attacker patches them;
     * extractTo() then writes the true inflated size), so the streaming extractors below count what they actually write against one budget:
     *  - a hard byte ceiling for this request;
     *  - a free-space floor on the temp disk, re-read every chunk (disk_free_space), so the disk is never driven under the floor;
     *  - a small lock file shared by every concurrent request holding the bytes each one has reserved AHEAD of its writes, so N parallel uploads cannot
     *    each pass the free-space test against the same free bytes.
     */
    final class SetupDiskBudget
    {
        public const CHUNK = 16 * 1024 * 1024;

        private string $lockFile;
        private string $token;
        private int $ahead = 0;
        private int $used = 0;
        private bool $released = false;

        public function __construct(private string $tmpDir, private int $cap, private ?int $floor = null)
        {
            // IT-RT12: the lock lives in a private per-user directory (0700, owned by the effective uid), not under a fixed name in the shared temp dir where
            // another local account could pre-create, symlink or forge it and block every restore; and the free-space floor is 10% of the disk, 256 MB to 1 GB
            $this->lockFile = rtrim($tmpDir, '/\\') . '/rivetit-setup-' . (function_exists('posix_geteuid') ? posix_geteuid() : 'u') . '/inflight.json';
            $this->token = bin2hex(random_bytes(8));
            if ($this->floor === null) {
                $total = @disk_total_space($tmpDir);
                $this->floor = $total === false ? 1024 * 1024 * 1024 : (int) min(1024 * 1024 * 1024, max(256 * 1024 * 1024, $total / 10));
            }
        }

        /** IT-RT12: the staging (uploads.zip contents) gets its own byte allowance, so db.sql + uploads.zip are not counted a second time; floor and reservation stay shared. */
        public function startPhase(int $cap): void
        {
            $this->used = 0;
            $this->cap = $cap;
        }

        /** The lock file's directory, created 0700 and verified: a directory (not a link) owned by this user. Null when it cannot be trusted. */
        private function lockDirOk(bool $create): bool
        {
            $dir = dirname($this->lockFile);
            if ($create && !is_link($dir) && !is_dir($dir)) {
                @mkdir($dir, 0700);
            }
            $st = @lstat($dir);
            if ($st === false || is_link($dir) || !is_dir($dir) || (function_exists('posix_geteuid') && (int) $st['uid'] !== posix_geteuid())) {
                return false;
            }
            return ((int) $st['mode'] & 0022) === 0;
        }

        public function used(): int
        {
            return $this->used;
        }

        /** Count $bytes just about to be written. Returns a refusal text, or null while the request is inside its budget. */
        public function account(int $bytes): ?string
        {
            $this->used += $bytes;
            if ($this->used > $this->cap) {
                return 'the backup expanded to more than ' . (int) ($this->cap / 1048576) . ' MB while it was being unpacked, which is more than this server can unpack here (limit ' . (int) ($this->cap / 1048576) . ' MB); restore with deploy/restore_admin_zip.sh';
            }
            $this->ahead -= $bytes;
            if ($this->ahead < self::CHUNK / 2) {
                return $this->reserve();
            }
            return null;
        }

        /** IT-RT13: this request's next chunk against the live free space and the floor only (no shared reservation file). */
        private function reserveUnshared(): ?string
        {
            $free = @disk_free_space($this->tmpDir);
            $want = self::CHUNK - max(0, $this->ahead);
            if ($free !== false && ($free - $this->floor) < $want) {
                return 'there is not enough free space in the temporary directory to unpack the backup';
            }
            $this->ahead = self::CHUNK;
            return null;
        }

        /** Reserve the next chunk against the live free space minus what every other running request has reserved. */
        private function reserve(): ?string
        {
            // IT-RT13: the shared reservation file only coordinates CONCURRENT requests. When it cannot be trusted (another local account pre-created the directory,
            // a link, a file it owns) the request used to be refused, so one local account could block every setup restore. It now falls back to the live free-space
            // floor alone (this request's own chunk against the real free space; the byte caps are unchanged): other requests are no longer counted, but nobody is locked out.
            // IT-RT14: without the posix extension the owner of the directory / file cannot be checked and the directory name would be one shared name ("rivetit-setup-u"): no shared file then
            if (!function_exists('posix_geteuid') || !$this->lockDirOk(true) || is_link($this->lockFile)) {
                return $this->reserveUnshared();
            }
            $fh = @fopen($this->lockFile, 'c+');
            if ($fh === false) {
                return $this->reserveUnshared();
            }
            // IT-RT14: the inode / owner / link checks come BEFORE any chmod (a chmod follows a link that was swapped in after the open)
            $fst = @fstat($fh);
            $lst = @lstat($this->lockFile);
            if ($fst === false || $lst === false || (int) $fst['ino'] !== (int) $lst['ino'] || is_link($this->lockFile) || (int) $fst['uid'] !== posix_geteuid()) {
                fclose($fh);
                return $this->reserveUnshared();
            }
            @chmod($this->lockFile, 0600);
            try {
                if (!flock($fh, LOCK_EX)) {
                    return $this->reserveUnshared();
                }
                $raw = stream_get_contents($fh);
                $map = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
                $map = is_array($map) ? $map : [];
                $others = 0;
                $now = time();
                foreach ($map as $k => $e) {
                    $alive = is_array($e) && ($now - (int) ($e['t'] ?? 0)) < 21600
                        && (!function_exists('posix_kill') || !isset($e['pid']) || @posix_kill((int) $e['pid'], 0));   // (the file is only used with posix present)
                    if (!$alive || $k === $this->token) {
                        unset($map[$k]);
                        continue;
                    }
                    $others += max(0, (int) ($e['ahead'] ?? 0));
                }
                $free = @disk_free_space($this->tmpDir);
                $want = self::CHUNK - max(0, $this->ahead);
                if ($free !== false && ($free - $others - $this->floor) < $want) {
                    return 'there is not enough free space in the temporary directory to unpack the backup';
                }
                $this->ahead = self::CHUNK;
                $map[$this->token] = ['ahead' => $this->ahead, 'pid' => getmypid(), 't' => $now];
                $json = (string) json_encode($map);
                ftruncate($fh, 0);
                rewind($fh);
                // IT-RT12: a failed write (full disk) must not leave an emptied map (it failed open): refuse instead
                if (fwrite($fh, $json) !== strlen($json) || !fflush($fh)) {
                    $this->ahead = 0;
                    return 'the unpack budget cannot be tracked in the temporary directory';
                }
            } finally {
                @flock($fh, LOCK_UN);
                fclose($fh);
            }
            return null;
        }

        /** Give the reservation back (idempotent; also run from a shutdown function, so a fatal does not strand it). */
        public function release(): void
        {
            if ($this->released) {
                return;
            }
            $this->released = true;
            if (!$this->lockDirOk(false) || is_link($this->lockFile) || !is_file($this->lockFile)) {
                return;   // IT-RT12: never follow a link or create the file just to remove an entry
            }
            $fh = @fopen($this->lockFile, 'r+');
            if ($fh === false) {
                return;
            }
            if (flock($fh, LOCK_EX)) {
                $raw = stream_get_contents($fh);
                $map = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
                if (is_array($map) && isset($map[$this->token])) {
                    unset($map[$this->token]);
                    ftruncate($fh, 0);
                    rewind($fh);
                    fwrite($fh, (string) json_encode($map));
                    fflush($fh);
                }
                flock($fh, LOCK_UN);
            }
            fclose($fh);
        }
    }
}

if (!function_exists('setupExtractOuterZip')) {
    /**
     * IT-RT11: unpack ONLY the outer entries the restore reads (db.sql, uploads.zip, version.txt, the manifest) by streaming each through getStream() and
     * counting the bytes really written. Everything else in the archive is ignored: nothing the visitor names (uploads_stage/..., a stray index.php) reaches
     * the temp dir. A real size that differs from the declared one is a refusal (the declared size is attacker-controlled).
     *
     * @return string|null a refusal text, or null when every allowed entry was written inside the budget
     */
    function setupExtractOuterZip(ZipArchive $zip, string $destDir, int $archiveBytes, SetupDiskBudget $budget): ?string {
        $allowed = [
            'db.sql' => 4 * 1024 * 1024 * 1024,
            'uploads.zip' => 4 * 1024 * 1024 * 1024,
            'version.txt' => 1024 * 1024,
            'backup-manifest.json' => 1024 * 1024,
            'backup-manifest.json.enc' => 1024 * 1024,
        ];
        $ratioCap = 64 * max(0, $archiveBytes) + 64 * 1024 * 1024;
        $seen = [];
        $real = 0;
        for ($i = 0; $i < (int) $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $name = is_array($st) ? (string) $st['name'] : '';
            if (!isset($allowed[$name]) || isset($seen[$name])) {
                continue;   // not an entry the restore reads (or a duplicate of one): never written
            }
            $seen[$name] = true;
            $in = $zip->getStream($name);
            if ($in === false) {
                return 'the entry ' . $name . ' cannot be read';
            }
            $out = @fopen($destDir . '/' . $name, 'wb');
            if ($out === false) {
                fclose($in);
                return 'the temporary directory cannot be written';
            }
            $n = 0;
            $why = null;
            while (!feof($in)) {
                $chunk = fread($in, 1 << 16);
                if ($chunk === false) {
                    $why = 'the entry ' . $name . ' could not be read to the end';
                    break;
                }
                $len = strlen($chunk);
                if ($len === 0) {
                    continue;
                }
                $n += $len;
                $real += $len;
                if ($n > $allowed[$name]) {
                    $why = 'the entry ' . $name . ' is larger than a backup file can be';
                    break;
                }
                if ($real > $ratioCap) {
                    $why = 'the backup expanded to more than ' . (int) ($ratioCap / 1048576) . ' MB, which is out of proportion to its size';
                    break;
                }
                $why = $budget->account($len);
                if ($why !== null) {
                    break;
                }
                if (fwrite($out, $chunk) !== $len) {
                    $why = 'the temporary directory is full';
                    break;
                }
            }
            fclose($in);
            fclose($out);
            if ($why !== null) {
                return $why;
            }
            if ($n !== (int) ($st['size'] ?? -1)) {
                return 'the entry ' . $name . ' does not match the size the archive declares for it (' . $n . ' bytes, declared ' . (int) ($st['size'] ?? 0) . ')';
            }
        }
        return null;
    }
}

if (!function_exists('safeExtractZip')) {
    /**
     * Extract a zip safely to $destDir.
     * - Blocks absolute paths and drive letters
     * - Normalizes ".." before writing anything
     * - Skips junk (e.g., __MACOSX/, .DS_Store, Thumbs.db)
     * - Verifies boundary after writes and blocks symlinks
     */
    function safeExtractZip(ZipArchive $zip, string $destDir): void {
        if (!is_dir($destDir) && !mkdir($destDir, 0700, true)) {
            throw new RuntimeException("Failed to create temp dir");
        }
        $rootReal = realpath($destDir);
        if ($rootReal === false) {
            throw new RuntimeException("Failed to resolve destination");
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            // Skip junk/system entries
            if ($name === '' ||
                str_starts_with($name, '__MACOSX/') ||
                preg_match('#/\.DS_Store$#i', $name) ||
                preg_match('#/Thumbs\.db$#i', $name)
            ) {
                continue;
            }

            // Reject absolute paths / drive letters
            if (preg_match('#^(?:/|\\\\|[a-zA-Z]:[\\\\/])#', $name)) {
                throw new RuntimeException("Invalid absolute/drive path in zip: $name");
            }

            // Normalize path segments (handle .. and .)
            $norm = [];
            foreach (preg_split('#[\\\\/]#', $name) as $seg) {
                if ($seg === '' || $seg === '.') continue;
                if ($seg === '..') { array_pop($norm); continue; }
                $norm[] = $seg;
            }
            $safeRel = implode(DIRECTORY_SEPARATOR, $norm);
            if ($safeRel === '') continue;

            $isDir  = str_ends_with($name, '/');
            $target = $rootReal . DIRECTORY_SEPARATOR . $safeRel;
            $parent = dirname($target);

            // Create parent and verify boundary
            if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
                throw new RuntimeException("Failed to create $parent");
            }
            $parentReal = realpath($parent);
            if ($parentReal === false || strpos($parentReal, $rootReal) !== 0) {
                throw new RuntimeException("Path traversal detected (parent) for $name");
            }

            if ($isDir) {
                if (!is_dir($target) && !mkdir($target, 0700, true)) {
                    throw new RuntimeException("Failed to mkdir $target");
                }
                $dirReal = realpath($target);
                if ($dirReal === false || strpos($dirReal, $rootReal) !== 0) {
                    @rmdir($target);
                    throw new RuntimeException("Boundary check failed (dir) for $name");
                }
                continue;
            }

            // Regular file
            $fp = $zip->getStream($name);
            if ($fp === false) {
                throw new RuntimeException("Failed to read $name from zip");
            }
            $out = fopen($target, 'wb');
            if (!$out) { fclose($fp); throw new RuntimeException("Failed to create $target"); }
            stream_copy_to_stream($fp, $out);
            fclose($fp);
            fclose($out);
            @chmod($target, 0640);

            $real = realpath($target);
            if ($real === false || !str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
                @unlink($target);
                throw new RuntimeException("Boundary check failed (file) for $name");
            }
            if (is_link($real)) {
                @unlink($real);
                throw new RuntimeException("Symlink detected in archive: $name");
            }
        }
    }
}

// ------------------------------
// setConfigFlag (idempotent)
// ------------------------------
if (!function_exists('setConfigFlag')) {
    /**
     * Idempotently set/append a PHP config flag like $config_enable_setup = 0;
     */
    function setConfigFlag(string $file, string $key, $value): void {
        // $key becomes a literal PHP variable name written straight into config.php, which
        // executes on every request - an unvalidated $key (e.g. containing a semicolon and more
        // PHP) would be a config injection primitive. Both callers today pass a fixed literal, but
        // this guard makes that a documented invariant instead of an unenforced assumption.
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1) {
            throw new InvalidArgumentException("setConfigFlag: '$key' is not a valid PHP variable name");
        }
        $cfg = @file_get_contents($file);
        if ($cfg === false) throw new RuntimeException("Cannot read $file");
        $cfg = str_replace("\r\n", "\n", $cfg);

        $pattern = '/^\s*\$' . preg_quote($key, '/') . '\s*=\s*.*?;\s*$/m';
        $line    = '$' . $key . ' = ' . (is_bool($value) ? ($value ? 'true' : 'false') : var_export($value, true)) . ';';

        if (preg_match($pattern, $cfg)) {
            $cfg = preg_replace($pattern, $line, $cfg, 1);
        } else {
            if (preg_match('/\?>\s*$/', $cfg)) {
                $cfg = preg_replace('/\?>\s*$/', "\n$line\n?>\n", $cfg, 1);
            } else {
                if ($cfg !== '' && substr($cfg, -1) !== "\n") $cfg .= "\n";
                $cfg .= $line . "\n";
            }
        }

        if (file_put_contents($file, $cfg, LOCK_EX) === false) {
            throw new RuntimeException("Failed to update $file");
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}

// ------------------------------
// setConfigFlagAtomic (preferred)
// ------------------------------
if (!function_exists('setConfigFlagAtomic')) {
    /**
     * Atomic variant of setConfigFlag to avoid partial writes.
     */
    function setConfigFlagAtomic(string $file, string $key, $value): void {
        // Same config-injection guard as setConfigFlag() above - $key is written verbatim as a PHP
        // variable name into config.php.
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1) {
            throw new InvalidArgumentException("setConfigFlagAtomic: '$key' is not a valid PHP variable name");
        }
        clearstatcache(true, $file);
        if (!file_exists($file))  throw new RuntimeException("config.php not found: $file");
        if (!is_readable($file))  throw new RuntimeException("config.php not readable: $file");
        if (!is_writable($file))  throw new RuntimeException("config.php not writable: $file");

        $cfg = file_get_contents($file);
        if ($cfg === false) throw new RuntimeException("Failed to read config.php");
        $cfg = str_replace("\r\n", "\n", $cfg);

        $scalar = is_bool($value) ? ($value ? 'true' : 'false') : var_export($value, true);
        $line   = '$' . $key . ' = ' . $scalar . ';';

        $pattern = '/^\s*\$' . preg_quote($key, '/') . '\s*=\s*.*?;\s*$/m';
        if (preg_match($pattern, $cfg)) {
            $cfg = preg_replace($pattern, $line, $cfg, 1);
        } else {
            if (preg_match('/\?>\s*$/', $cfg)) {
                $cfg = preg_replace('/\?>\s*$/', "\n$line\n?>\n", $cfg, 1);
            } else {
                if ($cfg !== '' && substr($cfg, -1) !== "\n") $cfg .= "\n";
                $cfg .= $line . "\n";
            }
        }

        $dir  = dirname($file);
        // A copy of config.php: a dot name (refused by the web server rules, cleared by update.sh if left), private until just before the rename.
        $tmp  = $dir . '/.config.php.' . bin2hex(random_bytes(4));
        register_shutdown_function(static function () use ($tmp): void { if (is_file($tmp)) { @unlink($tmp); } });
        $umask = umask(0077);
        $h = @fopen($tmp, 'x');
        umask($umask);
        if ($h === false) throw new RuntimeException("Failed to create temp file in $dir");
        fclose($h);
        if (file_put_contents($tmp, $cfg, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException("Failed to write temp config");
        }
        $perms = @fileperms($file);
        if ($perms !== false) @chmod($tmp, $perms & 0777);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to atomically replace config.php");
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}

// ------------------------------
// hasDangerousExtension
// ------------------------------
if (!function_exists('hasDangerousExtension')) {
    /**
     * Return true if a filename has a disallowed extension or looks like a double-extension trick.
     */
    function hasDangerousExtension(string $name, array $blockedExts): bool {
        $lower = strtolower($name);

        // Block config-like dotfiles that can affect server behavior
        if (preg_match('/(^|\/)\.(htaccess|user\.ini|env|apache2?\.conf|nginx\.conf)$/i', $lower)) return true;

        $ext = strtolower(pathinfo($lower, PATHINFO_EXTENSION));
        if ($ext === '') return false;

        // Merge user blocklist with common server-parsed types
        $blocked = array_flip($blockedExts) + array_flip([
            'shtml','stm','shtm',   // server-parsed HTML (SSI)
            'ctp',                  // CakePHP template
            'pht','phtm',          // treated as PHP on misconfigs
        ]);
        if (isset($blocked[$ext])) return true;

        // Double extension like .jpg.php or .png.sh (cap first ext to 10 chars)
        if (preg_match('/\.[a-z0-9]{1,10}\.(php[0-9]?|phtml|phar|cgi|pl|sh|exe|dll|bat|cmd|com|ps1|vb|vbs|jar|jsp|asp|aspx|s?html)$/i', $lower)) {
            return true;
        }

        return false;
    }
}

// ------------------------------
// contentLooksExecutable
// ------------------------------
if (!function_exists('contentLooksExecutable')) {
    /**
     * Heuristic content scan for executable code. Reads head/tail of file.
     * Uses finfo when available; falls back to signature scan.
     */
    function contentLooksExecutable(string $tmpPath): bool {
        $mime = '';
        if (class_exists('finfo')) {
            $fi = new finfo(FILEINFO_MIME_TYPE);
            $mime = $fi->file($tmpPath) ?: '';
            if (preg_match('#^(application/x-(php|elf|sharedlib|mach-o)|text/x-(php|script|shell))#i', $mime)) {
                return true;
            }
        }

        $fp = @fopen($tmpPath, 'rb');
        if (!$fp) return false;

        $head = fread($fp, 4096) ?: '';
        $tail = '';
        $stat = fstat($fp);
        if ($stat && ($stat['size'] ?? 0) > 4096) {
            fseek($fp, -4096, SEEK_END);
            $tail = fread($fp, 4096) ?: '';
        }
        fclose($fp);

        $blob = $head . $tail;

        // Execution markers (limited to reduce false positives)
        $markers = [
            '<?php', '<?=',
            '#!/usr/bin/env php', '#!/usr/bin/php',
            '#!/bin/bash', '#!/bin/sh', '#!/usr/bin/env bash',
            'shell_exec(', 'proc_open(', 'popen(', 'system(', 'passthru(',
            'eval(', 'assert(', 'base64_decode(',
        ];
        foreach ($markers as $m) {
            if (stripos($blob, $m) !== false) return true;
        }

        return false;
    }
}

// ------------------------------
// isKnownSafeUploadsPlaceholder
// ------------------------------
if (!function_exists('isKnownSafeUploadsPlaceholder')) {
    /**
     * True if $name/$content is one of this app's own uploads/ placeholders
     * that hasDangerousExtension() would otherwise reject purely by name:
     * the empty `index.php` directory-listing-denial file every uploads/*
     * subdirectory gets (deploy/install.sh's setup_upload_dirs()), or the
     * `.htaccess` that disables script execution in uploads/. Both are
     * legitimate parts of every real backup's uploads.zip - only a real
     * restore ever hits this, not a fresh install (which creates its own
     * copies directly, never through this validator).
     *
     * Checked by content, not just name, so this can never be used to
     * smuggle in an actual malicious index.php or .htaccess disguised under
     * a familiar filename: an index.php must be empty, and a .htaccess must
     * consist ENTIRELY of recognized execution-DISABLING directives - one
     * unrecognized line (e.g. a real AddHandler/SetHandler that turns
     * something ON) fails the whole file, same as any other upload.
     */
    function isKnownSafeUploadsPlaceholder(string $name, string $content): bool {
        $base = basename($name);
        $trimmed = trim($content);

        if ($base === 'index.php') {
            return $trimmed === '';
        }

        if ($base === '.htaccess') {
            if ($trimmed === '') {
                return false;
            }
            // 'x' modifier: whitespace/newlines here are formatting only,
            // ignored by PCRE - no manual stripping needed before matching.
            $safe_line = '/^(
                Options(?:\s+-(?:ExecCGI|Indexes|Includes|MultiViews|FollowSymLinks))+
                |\#.*
                |<IfModule\s+!?mod_[\w.]+\.c>
                |<\/IfModule>
                |Order\s+deny,\s*allow
                |php_flag\s+engine\s+off
                |Remove(?:Handler|Type)(?:\s+\.\w+)+
                |<FilesMatch\b[^>]*>
                |<\/FilesMatch>
                |<Files\b[^>]*>
                |<\/Files>
                |Require\s+all\s+denied
                |Deny\s+from\s+all
            )$/ix';
            foreach (preg_split('/\r\n|\r|\n/', $trimmed) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                if (!preg_match($safe_line, $line)) {
                    return false;
                }
            }
            return true;
        }

        return false;
    }
}

// ------------------------------
// extractUploadsZipWithValidationReport
// ------------------------------
if (!function_exists('extractUploadsZipWithValidationReport')) {
    /**
     * Extract uploads.zip to $destDir with validation & reporting.
     * - Validates each entry (boundary, extension, MIME/signatures, size)
     * - Collects all issues instead of failing fast
     * - If any issues are found, NOTHING is extracted and an array of problems is returned
     *
     * @return array{ok: bool, issues?: array<int, array{path: string, reason: string}>}
     */
    function extractUploadsZipWithValidationReport(ZipArchive $zip, string $destDir, array $options = []): array {
        $maxFileBytes  = $options['max_file_bytes']  ?? (200 * 1024 * 1024);  // 200MB per-file
        $maxTotalBytes = $options['max_total_bytes'] ?? (4   * 1024 * 1024 * 1024); // 4GB per-archive
        $blockedExts   = $options['blocked_exts']    ?? [
            'php','php3','php4','php5','php7','php8','phtml','phar',
            'cgi','pl','sh','bash','zsh','exe','dll','bat','cmd','com',
            'ps1','vbs','vb','jar','jsp','asp','aspx','so','dylib','bin'
        ];

        // IR30: 'content_scan' => false skips the content heuristic (contentLooksExecutable). The browser restore uses it: a real backup holds
        // ordinary text / script attachments (.txt with "system(", .md snippets, .sh, .js) that the heuristic rejects, so the restore could
        // never finish. There the extension block list (server-executable types), the path / size / symlink checks and the uploads/
        // placeholder rules are the control; the CLI path (deploy/lib/safe_zip_extract.php) works the same way.
        $contentScan = $options['content_scan'] ?? true;
        // 'skip_runnable' => true (the restore): files that could run and unknown guard files do not fail the archive, they are left out of the
        // staging directory and reported (deploy/lib/upload_guard.php).
        $skipRunnable = !empty($options['skip_runnable']);

        // IT-RT11: the staging is a second unbounded write: an entry cap, the shared counted budget (SetupDiskBudget: real bytes, free-space floor, reserved
        // across concurrent requests) and the scratch files under the caller's own temp dir (so its shutdown cleanup covers them after a fatal or a kill)
        $maxEntries = (int) ($options['max_entries'] ?? 200000);
        $budget     = $options['budget'] ?? null;
        $scratchDir = (string) ($options['temp_dir'] ?? sys_get_temp_dir());
        if ($zip->numFiles > $maxEntries) {
            return ['ok' => false, 'issues' => [['path' => '(archive)', 'reason' => 'The archive holds too many entries (' . $zip->numFiles . ') for the browser restore (limit ' . $maxEntries . '); restore it with deploy/restore_admin_zip.sh']]];
        }

        $issues   = [];
        if (!is_dir($destDir) && !mkdir($destDir, 0700, true)) {
            return ['ok' => false, 'issues' => [['path' => '(staging)', 'reason' => 'Failed to create staging directory']]];
        }
        $rootReal = realpath($destDir);
        if ($rootReal === false) {
            return ['ok' => false, 'issues' => [['path' => '(staging)', 'reason' => 'Failed to resolve staging directory']]];
        }

        $pending    = []; // list of ['tmp','target','name']
        $dirSeen    = [];
        $totalBytes = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            // Skip junk/system entries
            if ($name === '' ||
                str_starts_with($name, '__MACOSX/') ||
                preg_match('#/\.DS_Store$#i', $name) ||
                preg_match('#/Thumbs\.db$#i', $name)
            ) {
                continue;
            }

            // Absolute / drive-lettered paths
            if (preg_match('#^(?:/|\\\\|[a-zA-Z]:[\\\\/])#', $name)) {
                $issues[] = ['path' => $name, 'reason' => 'Invalid absolute or drive path'];
                continue;
            }

            // A `..` segment is never legitimate in a backup (IT-DS-153)
            if (in_array('..', preg_split('#[\\\\/]#', $name) ?: [], true)) {
                $issues[] = ['path' => $name, 'reason' => 'Path traversal segment (..)'];
                continue;
            }

            // Directories: defer creation to commit phase
            if (str_ends_with($name, '/')) continue;

            // IT-RT12: a name is at most 512 bytes and 24 segments deep, and every distinct directory it implies costs the budget one filesystem block
            // (a 1 KB upload made 60,000 directories: the commit phase mkdir()s every chain and the byte budget never saw them); at most 200,000 directories (IT-RT13: was 50,000, which refused a real tree with one uploads/tickets/<id>/ per ticket; each is charged a block, so the budget is the real limit)
            if (strlen($name) > 512 || substr_count($name, '/') > 24) {
                $issues[] = ['path' => substr($name, 0, 120), 'reason' => 'The path is too long or too deep for a backup'];
                continue;
            }
            $dirPath = '';
            foreach (array_slice(explode('/', $name), 0, -1) as $seg) {
                $dirPath .= $seg . '/';
                if (isset($dirSeen[$dirPath])) {
                    continue;
                }
                $dirSeen[$dirPath] = true;
                if (count($dirSeen) > 200000) {
                    $issues[] = ['path' => '(archive)', 'reason' => 'The archive holds too many directories for the browser restore; restore it with deploy/restore_admin_zip.sh'];
                    break 2;
                }
                if ($budget !== null && ($why = $budget->account(4096)) !== null) {
                    $issues[] = ['path' => substr($name, 0, 120), 'reason' => ucfirst($why)];
                    break 2;
                }
            }

            // The app's own uploads/ placeholders (every subdirectory's empty
            // index.php, and .htaccess disabling script execution there) are
            // a normal part of every real backup, but would otherwise be
            // rejected below purely by name - checked by content too, so
            // this can't be used to smuggle in anything actually dangerous
            // under a familiar filename (see isKnownSafeUploadsPlaceholder).
            $base_name = basename($name);
            if ($base_name === 'index.php' || $base_name === '.htaccess') {
                // IT-RT11: a placeholder is a few lines; read at most 1 KB (IT-RT12: was 64 KB, and the bytes were never counted: 2000 whitespace index.php entries
                // of 64 KB each bypassed the ratio cap, the floor and the reservation) through a stream. A longer one is not a placeholder and falls to the
                // ordinary path below (which refuses it by extension).
                $placeholder_content = false;
                $ps = $zip->getStream($name);
                if ($ps !== false) {
                    $placeholder_content = stream_get_contents($ps, 1025);
                    fclose($ps);
                    if ($placeholder_content !== false && strlen($placeholder_content) > 1024) {
                        $placeholder_content = false;
                    }
                }
                if ($placeholder_content !== false && isKnownSafeUploadsPlaceholder($name, $placeholder_content)) {
                    // IT-RT12: every staged byte goes through the budget (ratio cap, free-space floor, reservation) BEFORE it is written
                    if ($budget !== null && ($why = $budget->account(strlen($placeholder_content) + 4096)) !== null) {
                        $issues[] = ['path' => $name, 'reason' => ucfirst($why)];
                        break;
                    }
                    $tmp = tempnam($scratchDir, 'uplscan_');
                    if ($tmp === false) { $issues[] = ['path' => $name, 'reason' => 'Failed to create temp file']; continue; }
                    if (file_put_contents($tmp, $placeholder_content) === false) {
                        @unlink($tmp);
                        $issues[] = ['path' => $name, 'reason' => 'Failed to write temp file'];
                        continue;
                    }
                    $totalBytes += strlen($placeholder_content);
                    if ($totalBytes > $maxTotalBytes) {
                        @unlink($tmp);
                        $issues[] = ['path' => $name, 'reason' => 'Archive exceeds total size limit'];
                        continue;
                    }
                    $pending[] = ['tmp' => $tmp, 'target' => $rootReal . DIRECTORY_SEPARATOR . $name, 'name' => $name];
                    continue;
                }
            }

            $stream = $zip->getStream($name);
            if ($stream === false) {
                $issues[] = ['path' => $name, 'reason' => 'Unable to read entry from ZIP'];
                continue;
            }

            // Extension/double-extension checks
            if (!$skipRunnable && hasDangerousExtension($name, $blockedExts)) {
                fclose($stream);
                $issues[] = ['path' => $name, 'reason' => 'Dangerous or disallowed file extension'];
                continue;
            }

            // IT-RT13: every staged file costs a filesystem block and an inode whatever its length (200,000 one-byte files were charged 200 KB and wrote 800 MB):
            // charge 4 KB per file BEFORE the scratch file exists, on top of the bytes counted below
            if ($budget !== null && ($why = $budget->account(4096)) !== null) {
                fclose($stream);
                $issues[] = ['path' => substr($name, 0, 120), 'reason' => ucfirst($why)];
                break;
            }

            // Buffer to temp with per-file & total size caps
            $tmp = tempnam($scratchDir, 'uplscan_');
            if ($tmp === false) { fclose($stream); $issues[] = ['path' => $name, 'reason' => 'Failed to create temp file']; continue; }

            $out = fopen($tmp, 'wb');
            if (!$out) { fclose($stream); @unlink($tmp); $issues[] = ['path' => $name, 'reason' => 'Failed to write temp file']; continue; }

            $bytes = 0; $err = null;
            while (!feof($stream)) {
                $chunk = fread($stream, 1 << 15);
                if ($chunk === false) { $err = 'Read error while extracting'; break; }
                $len = strlen($chunk);
                $bytes      += $len;
                $totalBytes += $len;

                if ($bytes > $maxFileBytes)  { $err = 'File exceeds per-file size limit'; break; }
                if ($totalBytes > $maxTotalBytes) { $err = 'Archive exceeds total size limit'; break; }
                if ($budget !== null && ($why = $budget->account($len)) !== null) { $err = ucfirst($why); break; }
                if (fwrite($out, $chunk) === false) { $err = 'Write error while buffering'; break; }
            }
            fclose($stream);
            fclose($out);

            if ($err !== null) {
                @unlink($tmp);
                $issues[] = ['path' => $name, 'reason' => $err];
                continue;
            }

            // MIME/signature check
            if ($contentScan && contentLooksExecutable($tmp)) {
                @unlink($tmp);
                $issues[] = ['path' => $name, 'reason' => 'Executable/script content detected'];
                continue;
            }

            // Record as candidate
            $target = $rootReal . DIRECTORY_SEPARATOR . $name;
            $pending[] = ['tmp' => $tmp, 'target' => $target, 'name' => $name];
        }

        // Any issues? clean up and report
        if (!empty($issues)) {
            foreach ($pending as $p) { @unlink($p['tmp']); }
            return ['ok' => false, 'issues' => $issues];
        }

        // Commit: create dirs and move files
        foreach ($pending as $p) {
            $finalDir = dirname($p['target']);
            if (!is_dir($finalDir) && !mkdir($finalDir, 0700, true)) {
                foreach ($pending as $r) { @unlink($r['tmp']); }
                return ['ok' => false, 'issues' => [['path' => $p['name'], 'reason' => 'Failed to create destination directory']]];
            }

            $realFinalDir = realpath($finalDir);
            if ($realFinalDir === false || ($realFinalDir !== $rootReal && !str_starts_with($realFinalDir, $rootReal . DIRECTORY_SEPARATOR))) {
                foreach ($pending as $r) { @unlink($r['tmp']); }
                return ['ok' => false, 'issues' => [['path' => $p['name'], 'reason' => 'Path traversal detected at commit phase']]];
            }

            if (!rename($p['tmp'], $p['target'])) {
                if (!copy($p['tmp'], $p['target'])) {
                    @unlink($p['tmp']);
                    foreach ($pending as $r) { @unlink($r['tmp']); }
                    return ['ok' => false, 'issues' => [['path' => $p['name'], 'reason' => 'Failed to place file in destination']]];
                }
                @unlink($p['tmp']);
            }

            @chmod($p['target'], 0640);
            $real = realpath($p['target']);
            if ($real === false || !str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
                @unlink($p['target']);
                foreach ($pending as $r) { @unlink($r['tmp']); }
                return ['ok' => false, 'issues' => [['path' => $p['name'], 'reason' => 'Boundary check failed after write']]];
            }
            if (is_link($real)) {
                @unlink($real);
                foreach ($pending as $r) { @unlink($r['tmp']); }
                return ['ok' => false, 'issues' => [['path' => $p['name'], 'reason' => 'Symlink detected in destination']]];
            }
        }

        if (!$skipRunnable) {
            return ['ok' => true];
        }
        try {
            $quarantine = (string) ($options['quarantine'] ?? setupQuarantineDir());

            return ['ok' => true, 'quarantine' => $quarantine] + rivetUploadSanitize($rootReal, $quarantine, !empty($options['browser_rules']));
        } catch (\Throwable $e) {
            return ['ok' => false, 'issues' => [['path' => '(staging)', 'reason' => $e->getMessage()]]];
        }
    }
}

// ------------------------------
// Restore helpers: definers, object check, uploads, backup passphrase
// ------------------------------
require_once __DIR__ . '/../deploy/lib/sql_restore.php';
require_once __DIR__ . '/../deploy/lib/upload_guard.php';

if (!function_exists('setupPrepareDump')) {
    /**
     * Rewrites DEFINER account names in $sqlPath to CURRENT_USER (deploy/lib/sql_restore.php), so a backup from another server imports.
     * Returns what the dump creates, for setupRestoreProblems(). Runs BEFORE the dump checker, which judges the bytes that will be imported.
     */
    function setupPrepareDump(string $sqlPath): array {
        $in = fopen($sqlPath, 'rb');
        $out = fopen($sqlPath . '.prepared', 'wb');
        if (!$in || !$out) {
            throw new RuntimeException('cannot open the database dump');
        }
        $inventory = rivetSqlPrepare($in, $out);
        fclose($in);
        if (!fclose($out) || !rename($sqlPath . '.prepared', $sqlPath)) {
            throw new RuntimeException('could not write the database dump (disk full?)');
        }

        return $inventory;
    }
}

if (!function_exists('setupRestoreProblems')) {
    /** What the backup lists (the dump's CREATE statements and its table snapshot) and the restored database does not have. */
    function setupRestoreProblems(object $mysqli, array $inventory, string $snapshotFile): array {
        $actual = $mysqli->query(rivetSqlObjectsQuery())->fetch_all(MYSQLI_NUM);

        return rivetSqlCheck($inventory, $actual, rivetSqlSnapshotObjects($snapshotFile));
    }
}

if (!function_exists('setupQuarantineDir')) {
    /**
     * Where the wizard (running as the web user) puts files that do not go into uploads/: /var/lib/rivetit/restore-quarantine (made by
     * deploy/install.sh, mode 0700, outside the web root), else the system temporary folder. Both are outside the web root, so no request
     * reaches them; the temporary folder may be emptied at a restart, which the restore's message says.
     */
    function setupQuarantineDir(string $preferred = '/var/lib/rivetit/restore-quarantine'): string {
        $name = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(16));

        // never a name someone else on the machine could have made first
        return is_dir($preferred) && is_writable($preferred) ? "$preferred/$name" : sys_get_temp_dir() . "/rivetit-restore-quarantine-$name";
    }
}

if (!function_exists('setupPublishQuarantine')) {
    /** Moves the files set aside from the private staging folder to where they are kept. Only called once the restore has gone through. */
    function setupPublishQuarantine(string $staged, string $final): void {
        if (!is_dir($staged)) {
            return;
        }
        $mask = umask(0077);
        try {
            $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staged, FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                $to = $final . substr($file->getPathname(), strlen($staged));
                if (!(is_dir(dirname($to)) || mkdir(dirname($to), 0700, true)) || !copy($file->getPathname(), $to)) {
                    throw new RuntimeException("cannot keep the set-aside files in $final");
                }
                chmod($to, 0600);
            }
        } finally {
            umask($mask);
        }
    }
}

if (!function_exists('setupUploadsTargetProblem')) {
    /** Why the staged files cannot be put into $uploadDir, or null. Called before anything is changed. */
    function setupUploadsTargetProblem(string $uploadDir, string $stageDir, int $linkOwner = 0): ?string {
        $uploadDir = rtrim($uploadDir, '/');
        // A linked uploads folder: the same rule and words as rivetit_uploads_link_problem() in deploy/lib/common.sh.
        if (is_link($uploadDir)) {
            clearstatcache();
            $me = fileowner($stageDir);   // the staging folder was just made by this process
            $real = realpath($uploadDir);
            $link = lstat($uploadDir);
            if ($link['uid'] !== $linkOwner || $real === false || !is_dir($real) || fileowner($real) !== $me
                || str_starts_with(realpath(dirname($uploadDir)) . '/', rtrim($real, '/') . '/')) {
                return 'uploads is a link that cannot be used: the link must belong to root and lead to a folder of the web server account that does not hold the app. Look where it points first (readlink -f on the link); only if that is the folder you meant, run chown -h root:root on the link';
            }
        }
        if (!is_dir($uploadDir)) {
            return is_writable(dirname($uploadDir)) ? null : 'the uploads folder does not exist and cannot be created';
        }
        if (!is_writable($uploadDir)) {
            return "the web server cannot write to $uploadDir";
        }
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($walk as $node) {
            if ($node->isDir() && !$node->isLink() && (!$node->isWritable() || !$node->isReadable())) {
                return 'the web server cannot write to ' . $node->getPathname();
            }
        }
        $bytes = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS)) as $node) {
            $bytes += $node->getSize();
        }
        // Folders that stay (they hold a guard of the server's own) and folders the guard files are written into cannot become files.
        $folders = [];
        foreach (RIVET_UPLOAD_FOLDERS as $folder) {
            $folders[$folder] = true;
        }
        foreach ($walk as $node) {
            if ($node->isFile() && setupKeepUploadGuard($node->getPathname(), $uploadDir)) {
                for ($dir = dirname($node->getPathname()); strlen($dir) > strlen($uploadDir); $dir = dirname($dir)) {
                    $folders[substr($dir, strlen($uploadDir) + 1)] = true;
                }
            }
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS)) as $node) {
            $rel = substr($node->getPathname(), strlen(rtrim($stageDir, '/')) + 1);
            if (!$node->isDir() && isset($folders[$rel])) {
                return 'a file in the backup has the name of a folder the server keeps: uploads/' . rivetUploadPrintable($rel);
            }
        }
        $free = @disk_free_space($uploadDir);

        return $free !== false && $free < $bytes + 64 * 1024 * 1024 ? 'there is not enough free disk space for the uploaded files' : null;
    }
}

if (!function_exists('setupPublishUploads')) {
    /**
     * Empties $uploadDir except the server's guard files and copies the staged files in. Guard files are written before anything is copied,
     * and nothing goes into a private folder that does not hold its deny-all file. A failure does not stop the rest.
     *
     * @return list<string> what could not be put back (empty when everything is)
     */
    function setupPublishUploads(string $stageDir, string $uploadDir, array $guards, ?callable $copy = null): array {
        $copy ??= static fn (string $from, string $to): bool => @copy($from, $to);
        $uploadDir = rtrim($uploadDir, '/');
        $stageDir = rtrim((string) realpath($stageDir), '/');
        $failed = [];
        $ownHtaccess = is_file("$uploadDir/.htaccess") && !is_link("$uploadDir/.htaccess") ? file_get_contents("$uploadDir/.htaccess") : false;
        unset($guards['.htaccess']);   // uploads/.htaccess is never taken from a backup
        if ($ownHtaccess !== false) {
            $guards['.htaccess'] = $ownHtaccess;   // the server's own stays untouched; the shipped one never takes its place
        }
        $writeGuards = static function () use ($uploadDir, $guards, &$failed): void {
            try {
                rivetUploadWriteGuards($uploadDir, $guards);
            } catch (Throwable $e) {
                error_log('RivetIT setup restore: ' . $e->getMessage());
                $failed['guard files (' . rivetUploadPrintable($e->getMessage()) . ')'] = true;
            }
        };
        $denied = static function (string $dir): bool {
            $file = "$dir/.htaccess";
            if (!is_file($file) || !str_contains((string) file_get_contents($file), 'Require all denied')) {
                @file_put_contents($file, RIVET_UPLOAD_PRIVATE_HTACCESS);
            }
            clearstatcache();

            return is_file($file) && str_contains((string) file_get_contents($file), 'Require all denied');
        };

        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0750, true);
        } else {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($item->getPathname());
                } elseif (!setupKeepUploadGuard($item->getPathname(), $uploadDir)) {
                    @unlink($item->getPathname());
                }
            }
        }
        if (is_dir($uploadDir)) {
            $writeGuards();
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $node) {
            if ($node->isLink()) continue;
            $rel = substr($node->getPathname(), strlen($stageDir) + 1);
            $dest = "$uploadDir/$rel";
            $private = preg_match(RIVET_UPLOAD_PRIVATE, $node->isDir() ? "$rel/" : $rel) === 1;
            if ($node->isDir()) {
                if ((is_dir($dest) || @mkdir($dest, 0750, true)) && $private) $denied($dest);
                continue;
            }
            if ((!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0750, true)) || ($private && !$denied(dirname($dest)))) {
                $failed["uploads/$rel"] = true;
                continue;
            }
            if (!$copy($node->getPathname(), $dest)) {
                @unlink($dest);   // no half-written file stays
                $failed["uploads/$rel"] = true;
                continue;
            }
            @chmod($dest, 0640);
        }
        if (is_dir($uploadDir)) {
            $writeGuards();
        }

        return array_map(static fn ($path): string => rivetUploadPrintable((string) $path), array_keys($failed));
    }
}

if (!function_exists('setupFinishRestoreHtml')) {
    /**
     * How to put the files back after a restore that could not copy them all. The command names the root-owned copy of deploy/ only: nothing in
     * this web folder is to be run as root. Without that copy the page points to the documentation.
     */
    function setupFinishRestoreHtml(string $appDir, string $copy = '/usr/local/lib/rivetit/deploy'): string {
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $intro = '<p>To finish, fix the cause (for example free disk space), copy the same backup zip to the server';
        $again = ' It restores the database and the files again from that zip, so do it before anyone starts working.';
        if (is_file("$copy/restore_admin_zip.sh")) {
            $html = $intro . ' and run this there, in a root shell.' . $again . '</p><pre>'
                . $h("$copy/restore_admin_zip.sh --app-dir=" . escapeshellarg($appDir) . ' --backup=/path/to/the-backup.zip --passphrase-file=/root/backup.pass --confirm-restore')
                . '</pre>';
        } else {
            $html = $intro . ' and follow "Finishing a restore without the root-owned tools" in deploy/README.md of the RivetIT repository on GitHub: '
                . 'it downloads the tools into a root-only folder. Do not run scripts from this web folder as root.' . $again . '</p>';
        }

        return $html . '<p>/root/backup.pass is a file holding the backup passphrase, readable by root only (chmod 600). Delete it afterwards: <code>rm /root/backup.pass</code></p>';
    }
}

if (!function_exists('setupKeepUploadGuard')) {
    /** A guard file of the server's own, which a restore keeps: uploads/.htaccess, and every index.php that holds only a known guard. */
    function setupKeepUploadGuard(string $path, string $uploadDir): bool {
        if ($path === "$uploadDir/.htaccess") {
            return true;
        }

        return basename($path) === 'index.php' && is_file($path) && !is_link($path) && filesize($path) < 100
            && in_array((string) file_get_contents($path), RIVET_UPLOAD_INDEX_GUARDS, true);
    }
}

if (!function_exists('setupQuarantineReport')) {
    /** The sentence about files left out of uploads/: where they are and, where the database says so, which record each belongs to. */
    function setupQuarantineReport(object $mysqli, array $skipped, string $quarantine): string {
        if (!$skipped) {
            return '';
        }
        $records = [];
        try {
            $columns = $mysqli->query(rivetUploadColumnsQuery())->fetch_all(MYSQLI_NUM);
            if (($sql = rivetUploadRecordsQuery($quarantine, $columns)) !== '') {
                foreach ($mysqli->query($sql)->fetch_all(MYSQLI_NUM) as [$name, $record]) {
                    $records[rivetUploadPrintable($name)][] = $record;
                }
            }
        } catch (\Throwable $e) {
            error_log('Restore: could not look up the records of quarantined files: ' . $e->getMessage());
        }
        $lines = [];
        foreach ($skipped as $name => $reason) {
            $line = "$name ($reason" . (isset($records[basename($name)]) ? ', record ' . implode(', ', $records[basename($name)]) : '') . ')';
            error_log("Restore: not put into uploads/: $line; quarantine folder $quarantine");
            $lines[] = $line;
        }
        $temporary = str_starts_with($quarantine, sys_get_temp_dir() . '/') ? ' This is a temporary folder: copy what you need before the server restarts.' : '';

        return ' Not put back into uploads (' . count($lines) . '), kept in ' . $quarantine . ': ' . implode(', ', array_slice($lines, 0, 20))
            . (count($lines) > 20 ? ', ... (the full list is in the error log)' : '') . '.' . $temporary;
    }
}

if (!function_exists('setupIsManifest')) {
    /** A JSON object with the fields every backup writes. A wrong passphrase can still "decrypt" (CBC has no integrity check), to garbage. */
    function setupIsManifest(string $json): bool {
        $data = json_decode($json, true);

        return is_array($data) && !array_diff_key(array_flip(['schema_version', 'db_name', 'installation_id', 'backup_timestamp']), $data);
    }
}

if (!function_exists('setupManifestOpens')) {
    /** Does the backup passphrase open backup-manifest.json.enc? Asked before anything is changed. */
    function setupManifestOpens(string $enc, string $passphrase): bool {
        if ($passphrase === '') {
            return false;
        }
        $passFile = tempnam(sys_get_temp_dir(), 'restman_pass_');
        $plain = tempnam(sys_get_temp_dir(), 'restman_dec_');
        @chmod($passFile, 0600);
        @chmod($plain, 0600);
        file_put_contents($passFile, $passphrase);
        exec(sprintf('openssl enc -d -aes-256-cbc -pbkdf2 -salt -in %s -out %s -pass file:%s 2>&1',
            escapeshellarg($enc), escapeshellarg($plain), escapeshellarg($passFile)), $out, $exitCode);
        clearstatcache();
        $opens = $exitCode === 0 && setupIsManifest((string) file_get_contents($plain));
        @unlink($passFile);
        @unlink($plain);

        return $opens;
    }
}

// ------------------------------
// applyManifestSettingsEncKey
// ------------------------------
if (!function_exists('applyManifestSettingsEncKey')) {
    /**
     * Reads backup-manifest.json (or backup-manifest.json.enc, decrypted with $passphrase)
     * out of an extracted admin-zip backup, and rewrites $configPath's
     * $config_settings_enc_key line to match - the same reconciliation deploy/restore.sh
     * performs (see apply_settings_enc_key() in deploy/lib/common.sh) after a CLI restore.
     *
     * Without this, restoring this .zip onto config.php with a DIFFERENT
     * $config_settings_enc_key (any config.php that wasn't this exact backup's own source
     * instance - e.g. a fresh box provisioned by deploy/install.sh / scripts/setup_cli.php)
     * leaves every SMTP/IMAP password, RMM/webhook secret and the wrapped credential-vault
     * master key permanently undecryptable after the restore completes, with no warning -
     * db.sql's rows import fine (they're just ciphertext bytes to MySQL), but nothing that
     * decrypts them afterward will work. Restoring back onto this backup's OWN unchanged
     * config.php (the common case: same box, same install, disaster was "the database got
     * wiped") is unaffected either way, since the key would already match.
     *
     * @return array{status: string, message: string} status is one of:
     *   'applied'         - manifest found, key recovered and written to config.php
     *   'not_found'       - no backup-manifest.json[.enc] in this backup (pre-manifest backup)
     *   'decrypt_failed'  - backup-manifest.json.enc present but $passphrase didn't decrypt it
     *   'passphrase_needed' - .enc present, no $passphrase was submitted
     *   'bad_key'         - the key was not a hex string; refused, config.php untouched
     *   'no_key'          - manifest read fine but had no usable settings_enc_key
     *   'no_config_line'  - config.php has no $config_settings_enc_key line to replace
     */
    function applyManifestSettingsEncKey(string $tempDir, ?string $passphrase, string $configPath, ?string $suppliedKey = null): array {
        $plain = $tempDir . '/backup-manifest.json';
        $enc   = $tempDir . '/backup-manifest.json.enc';
        $manifestFile = null;
        $decryptedTmp = null;

        // An encrypted manifest always wins: a plaintext one sitting next to it can only be a tampering attempt (or a stale
        // leftover), so it is never read. (IT-WEB-4)
        if (is_file($enc)) {
            $wrongPassphrase = "This backup's manifest (backup-manifest.json.enc) could not be decrypted with the passphrase entered - it's either wrong, or the file is corrupt. Settings-encryption-key recovery was skipped; SMTP/IMAP passwords, RMM/webhook secrets and the credential vault may not decrypt correctly.";
            if ($passphrase === null || $passphrase === '') {
                return ['status' => 'passphrase_needed', 'message' => "This backup's manifest is encrypted (a backup passphrase was set in Admin > Backup when it was taken) - enter that passphrase to recover its settings-encryption key, or SMTP/IMAP passwords, RMM/webhook secrets and the credential vault will not decrypt after this restore."];
            }
            $passFile = tempnam(sys_get_temp_dir(), 'restman_pass_');
            @chmod($passFile, 0600);
            file_put_contents($passFile, $passphrase);
            $decryptedTmp = tempnam(sys_get_temp_dir(), 'restman_dec_');
            @chmod($decryptedTmp, 0600);
            $cmd = sprintf(
                'openssl enc -d -aes-256-cbc -pbkdf2 -salt -in %s -out %s -pass file:%s 2>&1',
                escapeshellarg($enc),
                escapeshellarg($decryptedTmp),
                escapeshellarg($passFile)
            );
            exec($cmd, $out, $exitCode);
            @unlink($passFile);
            if ($exitCode !== 0 || !setupIsManifest((string) @file_get_contents($decryptedTmp))) {
                @unlink($decryptedTmp);
                return ['status' => 'decrypt_failed', 'message' => $wrongPassphrase];
            }
            $manifestFile = $decryptedTmp;
        } elseif (is_file($plain)) {
            $manifestFile = $plain;
        } else {
            return ['status' => 'not_found', 'message' => "This backup has no backup-manifest.json (it predates settings-encryption-key capture). config_settings_enc_key was left as-is; if this isn't a restore onto its own original config.php, SMTP/IMAP passwords, RMM/webhook secrets and the credential vault will need to be re-entered by hand."];
        }

        $data = json_decode((string) file_get_contents($manifestFile), true);
        if ($decryptedTmp !== null) { @unlink($decryptedTmp); }
        // The encryption carries no check value: about one wrong passphrase in 256 "decrypts" to garbage without openssl noticing.
        if ($decryptedTmp !== null && !is_array($data)) {
            return ['status' => 'decrypt_failed', 'message' => $wrongPassphrase];
        }

        $key = is_array($data) ? (string) ($data['settings_enc_key'] ?? '') : '';
        // A plaintext manifest never carries a key since 26.10.30, so a key in one is forged: ignore it and use only the key the
        // operator supplies, checked against the fingerprint. (IT-DS-64)
        if ($manifestFile === $plain) {
            $key = '';
        }
        // Even with an encrypted manifest, a key the operator typed wins, but only when it matches the manifest's fingerprint.
        if ($key !== '' && $suppliedKey !== null && trim($suppliedKey) !== '') {
            $fp = is_array($data) ? (string) ($data['settings_enc_key_fingerprint'] ?? '') : '';
            $sk = trim($suppliedKey);
            if (!preg_match('/^[0-9a-fA-F]{32,128}\z/', $sk) || ($fp !== '' && !hash_equals($fp, substr(hash('sha256', 'rivetit-settings-key-fingerprint|v1|' . $sk), 0, 16)))) {
                return ['status' => 'key_mismatch', 'message' => 'The settings-encryption key you entered does not match this backup. config_settings_enc_key was left as-is.'];
            }
            $key = $sk;
        }
        if ($key === '') {
            // A manifest written since 26.10.30 carries only a fingerprint when it is not encrypted; the operator supplies the key
            // (kept from the original config.php or from the separate key file next to a deploy/backup.sh archive).
            $fingerprint = is_array($data) ? (string) ($data['settings_enc_key_fingerprint'] ?? '') : '';
            $suppliedKey = $suppliedKey === null ? '' : trim($suppliedKey);
            if ($suppliedKey !== '') {
                if (!preg_match('/^[0-9a-fA-F]{32,128}$/', $suppliedKey)) {
                    return ['status' => 'bad_supplied_key', 'message' => 'The settings-encryption key you entered is not a hex string (the value of $config_settings_enc_key in the original config.php). config_settings_enc_key was left as-is.'];
                }
                if ($fingerprint !== '' && !hash_equals($fingerprint, substr(hash('sha256', 'rivetit-settings-key-fingerprint|v1|' . $suppliedKey), 0, 16))) {
                    return ['status' => 'key_mismatch', 'message' => "The settings-encryption key you entered does not match this backup (its fingerprint is $fingerprint). config_settings_enc_key was left as-is."];
                }
                $key = $suppliedKey;
            } else {
                $need = $fingerprint !== '' ? " It needs the key with fingerprint $fingerprint." : '';
                return ['status' => 'no_key', 'message' => "This backup's manifest does not contain the settings-encryption key.$need Enter the original \$config_settings_enc_key to keep SMTP/IMAP passwords, RMM/webhook secrets and the credential vault readable; until then config_settings_enc_key was left as-is."];
            }
        }

        // The key ends up inside config.php, which is PHP code: it must be exactly a hex string (what bin2hex() produces),
        // whatever came from the manifest or the operator. \z, not $, so a trailing newline does not slip through. (IT-WEB-4)
        if (!preg_match('/^[0-9a-fA-F]{32,128}\z/', $key)) {
            return ['status' => 'bad_key', 'message' => "The settings-encryption key in this backup's manifest is not a hex string, so it was NOT written to config.php (a tampered or corrupt manifest). config_settings_enc_key was left as-is."];
        }

        $configContents = @file_get_contents($configPath);
        if ($configContents === false || !preg_match('/^\$config_settings_enc_key = \'.*\';$/m', $configContents)) {
            return ['status' => 'no_config_line', 'message' => "config.php has no \$config_settings_enc_key line to update - this instance's config.php may predate that setting. Investigate before trusting restored SMTP/IMAP/RMM/webhook secrets."];
        }

        // var_export() quotes the (already validated) value as a PHP string literal; the callback form keeps preg_replace from
        // interpreting $ or \ in the replacement.
        $newLine = '$config_settings_enc_key = ' . var_export($key, true) . ';';
        $newContents = preg_replace_callback(
            '/^\$config_settings_enc_key = \'.*\';$/m',
            static fn(array $m): string => $newLine,
            $configContents,
            1
        );
        if ($newContents === null || @file_put_contents($configPath, $newContents, LOCK_EX) === false) {
            return ['status' => 'no_config_line', 'message' => "Found this backup's settings-encryption key but failed to write it to config.php (check file permissions). SMTP/IMAP passwords, RMM/webhook secrets and the credential vault may not decrypt correctly until this is applied by hand."];
        }

        return ['status' => 'applied', 'message' => "Settings-encryption key recovered from this backup's manifest and applied to config.php - SMTP/IMAP passwords, RMM/webhook secrets and the credential vault should decrypt normally."];
    }
}

if (!function_exists('setupBackupVersionGate')) {
    /**
     * Compare the extracted dump's database version with this code, before the restore changes anything.
     *
     * @return array{refusal: string, warning: string} refusal: why not to restore ('' to go on); warning: what to say afterwards
     */
    function setupBackupVersionGate(string $sqlPath, string $appDir, bool $unknownOk): array
    {
        require_once __DIR__ . '/../deploy/lib/backup_version.php';
        $codeCore = [];
        if (class_exists(\RivetCore\Migration\CoreMigrations::class)) {
            foreach (\RivetCore\Migration\CoreMigrations::all() as $migration) {
                $codeCore[] = $migration->id();
            }
        }
        $v = backupVersionCompare(backupVersionRead($sqlPath), backupVersionOfCode($appDir . '/includes/database_version.php'), $codeCore);
        $both = "Backup: {$v['backup']}. Installed code: {$v['code']}.";
        $update = "Run the database update now: cd $appDir/scripts && sudo -u www-data php update_cli.php --update_db";
        if ($v['verdict'] === 'newer') {
            return ['refusal' => "Restore refused: this backup is newer than the installed code. $both Nothing was changed. Install the beta branch, or a newer release, then restore again.", 'warning' => ''];
        }
        if ($v['verdict'] === 'unknown' && !$unknownOk) {
            return ['refusal' => "Restore refused: the version cannot be compared. $both Nothing was changed. If you know this backup is not newer than the installed code, tick \"Restore even if the version is unknown\" and try again.", 'warning' => ''];
        }

        return ['refusal' => '', 'warning' => $v['verdict'] === 'same' ? '' : ($v['verdict'] === 'older' ? "This backup is older than the installed code. $both " : "The backup's version was not compared. $both ") . $update];
    }
}
