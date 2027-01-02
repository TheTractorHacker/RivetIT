<?php

declare(strict_types=1);

/**
 * RivetIT - SQL dump verifier for deploy/restore.sh and deploy/restore_admin_zip.sh (IT-RT2 / IT-DELTA-10).
 *
 * A backup's db.sql is untrusted: the zip is plain and anyone holding the signing key (or --allow-unsigned) can supply one, and the dump is
 * fed to the mysql client running as ROOT. Line-anchored text checks are easy to get around (a "\!" or "connect" after a comment, a
 * statement split over lines, LOAD DATA inside /*! ... *\/), so this is a real tokenizer that follows the client's own statement splitting
 * (strings, backtick names, -- / # / block comments, executable comments, DELIMITER) and checks every statement against an allowlist:
 *
 *   SET (a short list of session variables, never a global, never a SQL mode that changes quoting), DROP/CREATE/ALTER of table, view,
 *   trigger, procedure, function and index, INSERT, REPLACE, LOCK/UNLOCK TABLES, START TRANSACTION, COMMIT, ROLLBACK, DELIMITER.
 *
 * Refused: any backslash outside a string (every client "\x" command), every other statement (USE, CONNECT, SOURCE, LOAD DATA, SYSTEM, GRANT,
 * CREATE/DROP DATABASE, SELECT ...), a schema-qualified object name in the header of a statement (db.table), LOAD_FILE / OUTFILE / DUMPFILE /
 * INFILE anywhere outside a string, and DELIMITER values that could confuse the splitter. This is defence in depth: the restore scripts also
 * run the client with --sandbox, --binary-mode and --local-infile=0.
 *
 * IT-RT3 (M4): the filter is an EXACT allowlist, not a best-effort tokenizer. Anything it does not recognise is hostile:
 *   - comments: only "-- " line comments (a "--" followed by anything but space/tab/CR/LF, or a control byte, is refused), the one fixed
 *     MariaDB header comment, and executable comments whose version marker is on a short fixed list (the ones mysqldump / mariadb-dump
 *     write). "/*! 99999 ... *" style comments that a server ignores while a naive parser reads them as live SQL are therefore refused, as is
 *     "#", any other block comment, a comment or "--" inside an executable comment, and "*" + "/" inside a quoted string within one;
 *   - DELIMITER only as the first thing on its own line, with exactly ";" ";;" or "$$"; a bare ";" inside a statement is only legal in the
 *     body of CREATE TRIGGER/PROCEDURE/FUNCTION;
 *   - SET: values are plain literals; SQL_MODE / CHARACTER_SET_* / COLLATION_CONNECTION can only be restored from a user variable that was
 *     earlier loaded from that same system variable (SET @OLD_SQL_MODE=@@SQL_MODE ... SET SQL_MODE=@OLD_SQL_MODE); hex/bit literals refused;
 *   - ALTER TABLE only "DISABLE KEYS" / "ENABLE KEYS"; CREATE TABLE must be "CREATE TABLE name (" (no LIKE / AS / SELECT), ENGINE from a short
 *     list, no DIRECTORY / CONNECTION options; INSERT/REPLACE never contain SELECT;
 *   - no "name.name" qualification in INSERT/DROP/LOCK/ALTER/CREATE TABLE/INDEX, and in view/trigger/routine bodies the first part may not be
 *     the name of an existing schema (--deny-schemas-file, one name per line; mysql / information_schema / performance_schema / sys always);
 *   - raw NUL bytes anywhere and control bytes outside strings are refused; CREATE EVENT is refused.
 * The real isolation is still the client flags and, in the restore scripts, the least-privilege account; this is the checked-in allowlist.
 *
 * Usage:   php sql_dump_filter.php [--deny-schemas-file=<file>] [--own-schema=<db> [--own-schema-ci]] [--server-version=<VERSION()>] [--current-user=<CURRENT_USER()> --account-privs=<A,B>] [--definers-file=<out>] <file>   (or "-" for stdin)
 *          php sql_dump_filter.php --check-account --target-db=<db> [--deny-schemas-file=<file>] <SHOW GRANTS output>    (IT-RT6: prints PRIVS=<list>, or the reason on stderr and exit 3)
 * Exit:    0 the dump passed; 3 refused (reason with a line number on stderr); 1 usage / read error.
 * Needs nothing from the application tree (it runs as root from the root-owned tooling copy).
 */

final class RivetSqlDumpFilter
{
    private const SAFE_VARS = [
        'FOREIGN_KEY_CHECKS', 'UNIQUE_CHECKS', 'AUTOCOMMIT', 'SQL_MODE', 'TIME_ZONE', 'SQL_NOTES', 'NOTE_VERBOSITY', 'SQL_QUOTE_SHOW_CREATE',
        'SQL_LOG_BIN', 'SQL_WARNINGS', 'CHARACTER_SET_CLIENT', 'CHARACTER_SET_RESULTS', 'CHARACTER_SET_CONNECTION', 'COLLATION_CONNECTION',
    ];
    /** IT-RT5: utf8-family, binary and ascii only: latin1 and every multi-byte set stay refused (the import session is pinned to utf8mb4 anyway). */
    private const SAFE_CHARSETS = ['UTF8', 'UTF8MB3', 'UTF8MB4', 'BINARY', 'ASCII'];
    private const SAFE_MODES = ['NO_AUTO_VALUE_ON_ZERO', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'NO_ZERO_IN_DATE', 'NO_ZERO_DATE', 'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_AUTO_CREATE_USER', 'NO_ENGINE_SUBSTITUTION', 'TRADITIONAL', 'ONLY_FULL_GROUP_BY', 'ALLOW_INVALID_DATES', 'NO_UNSIGNED_SUBTRACTION', 'REAL_AS_FLOAT',
        'PAD_CHAR_TO_FULL_LENGTH', 'SIMULTANEOUS_ASSIGNMENT', 'TIME_ROUND_FRACTIONAL'];
    private const DENY_WORDS = ['LOAD_FILE', 'OUTFILE', 'DUMPFILE', 'INFILE', 'DIRECTORY', 'CONNECTION', 'DELIMITER', 'GRANT', 'REVOKE', 'PREPARE',
        'EXECUTE', 'GLOBAL', 'SHUTDOWN', 'KILL', 'INSTALL', 'UNINSTALL', 'LOAD', 'RENAME', 'SONAME', 'PERSIST', 'PERSIST_ONLY', 'SLEEP', 'BENCHMARK', 'GET_LOCK',
        // IT-RT7: functions that block for as long as they are told to (a trigger body calling one holds the import; the server thread outlives a killed client)
        'MASTER_GTID_WAIT', 'MASTER_POS_WAIT', 'SOURCE_POS_WAIT', 'WAIT_FOR_EXECUTED_GTID_SET', 'WAIT_UNTIL_SQL_THREAD_AFTER_GTIDS', 'RELEASE_ALL_LOCKS'];
    /** IT-RT8: functions that block, read a file or look at the environment; refused when written as a backtick-quoted call (`SLEEP`(5)): the server runs the native function. */
    private const QUOTED_FUNC_DENY = ['LOAD_FILE', 'SLEEP', 'BENCHMARK', 'GET_LOCK', 'MASTER_GTID_WAIT', 'MASTER_POS_WAIT', 'SOURCE_POS_WAIT',
        'WAIT_FOR_EXECUTED_GTID_SET', 'WAIT_UNTIL_SQL_THREAD_AFTER_GTIDS', 'RELEASE_ALL_LOCKS', 'CONNECTION_ID', 'VERSION', 'UUID_SHORT',
        // IT-RT12: state of the target that a private test server does not share (binlog, locks, time-zone tables, collation of the connection)
        'BINLOG_GTID_POS', 'IS_USED_LOCK', 'IS_FREE_LOCK', 'RELEASE_LOCK', 'COLLATION', 'CHARSET', 'COERCIBILITY'];   // IT-RT13: RELEASE_LOCK tells whether a lock of that name exists (and who holds it)
    /** IT-RT8: environment functions refused in a trigger / routine body, quoted or not (the test import runs in another schema and as another account). */
    private const BODY_ENV_FUNCS = ['DATABASE', 'SCHEMA', 'USER', 'CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER', 'UUID_SHORT'];
    /** IT-RT10: functions whose value differs between the private test server and the target (or between two runs): refused in every expression of a CREATE TABLE (DEFAULT, generated column, CHECK, PARTITION BY), quoted or not, with or without parentheses */
    private const TABLE_EXPR_DENY = ['CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER', 'USER', 'DATABASE', 'SCHEMA', 'CONNECTION_ID', 'VERSION', 'UUID_SHORT', 'UUID', 'UUID_V4', 'UUID_V7', 'SYS_GUID', 'RAND', 'RANDOM_BYTES', 'SYSDATE', 'LAST_INSERT_ID', 'ROW_COUNT', 'FOUND_ROWS', 'LOAD_FILE', 'SLEEP', 'BENCHMARK', 'GET_LOCK', 'RELEASE_ALL_LOCKS', 'MASTER_GTID_WAIT', 'MASTER_POS_WAIT', 'SOURCE_POS_WAIT', 'WAIT_FOR_EXECUTED_GTID_SET', 'WAIT_UNTIL_SQL_THREAD_AFTER_GTIDS', 'BINLOG_GTID_POS', 'IS_USED_LOCK', 'IS_FREE_LOCK', 'RELEASE_LOCK', 'COLLATION', 'CHARSET', 'COERCIBILITY', 'CONVERT_TZ', 'UNIX_TIMESTAMP', 'FROM_UNIXTIME'];   // IT-RT14: + the session-time-zone dependent number/time conversions. IT-RT13: + the R12 body-only names (a call only: "DEFAULT CHARSET=x" has no "("), WSREP_* by prefix below
    /** The only "function" a row of the app's own schema file (db.sql) uses as a value: the clock, no side effects (CURRENT_TIMESTAMP, NOW(), CURRENT_TIMESTAMP(6) ...). */
    private const CLOCK_WORDS = 'CURRENT_TIMESTAMP|NOW|CURRENT_DATE|CURRENT_TIME|UTC_TIMESTAMP|CURDATE|CURTIME';
    private const ENGINES = ['INNODB', 'MYISAM', 'ARIA', 'MEMORY', 'HEAP'];
    /**
     * Version markers of the executable comments mariadb-dump writes ("/*!NNNNN ... *" and "/*M!NNNNNN ... *"). Exact match, nothing else, and
     * only versions a MariaDB server really EXECUTES: it ignores "/*!50700" .. "/*!99999" (MySQL 5.7 / 8.0 features), so the MySQL-only markers
     * 50717 / 80000 / 80016 that mysqldump writes are refused here (IT-RT5): a filter that read them as SQL would check text the server never runs
     * and, as a comment, hide whatever follows a "*" + "/" it does not see.
     */
    private const EXEC_VERSIONS = ['40000', '40014', '40101', '40103', '40111', '50001', '50003', '50013', '50017', '50106', '50112', '50117', '50503', '50606'];
    private const EXEC_M_VERSIONS = ['100616'];
    private const SANDBOX_COMMENT_OLD = '/*!999999\\- enable the sandbox mode */';
    private const SANDBOX_COMMENT = '/*M!999999\\- enable the sandbox mode */';
    private const ALWAYS_DENIED_SCHEMAS = ['mysql', 'information_schema', 'performance_schema', 'sys'];
    private const SYSVAR_RESTORE = ['SQL_MODE', 'CHARACTER_SET_CLIENT', 'CHARACTER_SET_RESULTS', 'CHARACTER_SET_CONNECTION', 'COLLATION_CONNECTION'];
    private const OBJECTS = ['TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'INDEX'];
    private const DELIMS = [';', ';;', '$$'];
    private const CREATE_SKIP = ['OR', 'REPLACE', 'TEMPORARY', 'ALGORITHM', 'UNDEFINED', 'MERGE', 'TEMPTABLE', 'SQL', 'SECURITY', 'DEFINER', 'INVOKER',
        'UNIQUE', 'FULLTEXT', 'SPATIAL', 'ONLINE', 'OFFLINE', 'AGGREGATE'];

    private string $delim = ';';
    private string $buf = '';
    private int $pos = 0;
    private int $lineBase = 1;
    private bool $exec = false;
    private int $state = 0;         // 0 normal, 1 inside a quoted string/name, 2 line comment, 3 block comment
    private string $q = '';
    private bool $esc = false;
    private string $sraw = '';
    /** @var list<array{0:string,1:string}> [type, text]: W word (uppercased), Q backtick name, S string, V variable, P punctuation */
    private array $tok = [];
    private int $stmtLine = 1;
    private int $stmtPos = -1;      // buffer offset of the statement's first token (-1 = already converted to $stmtLine)
    private int $tokOverflow = 0;
    /** IT-RT15: paren depth of the CREATE statement being read, and whether a body-opening BEGIN (depth 0, not an alias / column / name) has been seen: kept while reading, so a "-- " comment line does not rescan the tokens (it was quadratic) and a bare column named begin cannot switch the check off */
    private int $stmtDepth = 0;
    private bool $stmtBegin = false;
    /** IT-RT15: identifiers of a CREATE statement seen AFTER the 4096-token cap (names of views a long view / trigger / routine reads must still reach noteNames) */
    private array $ovNames = [];
    /** IT-RT16: more than 200000 distinct identifiers after the token cap: the statement's name set is incomplete */
    private bool $ovFull = false;
    /** IT-RT16: column names that carry a DEFAULT uuid_v4()/uuid_v7(); a trigger / routine body or a WITH CHECK OPTION view may not name one */
    private array $uuidCols = [];
    /** @var array<string,bool> views written WITH CHECK OPTION (their reads are evaluated by an INSERT through them) */
    private array $checkViews = [];
    /** IT-RT13: state of the CONVERT_TZ( call being read in a view: depth, argument index, tokens seen in the current zone argument (null = none) */
    private ?array $ctz = null;
    /** IT-RT14: the current statement called CONVERT_TZ( (set in token(), read and cleared by endStatement()) */
    private bool $stmtCtz = false;
    /** @var array<string,true> IT-RT14: lower-cased views whose body calls CONVERT_TZ */
    private array $ctzViews = [];
    /** @var array<string,array<string,true>> IT-RT14: view => names its body mentions (a view over a CONVERT_TZ view is one too) */
    private array $viewRefs = [];
    /** @var array<string,true> IT-RT14: names mentioned by any trigger / routine / event body */
    private array $bodyNames = [];
    /** @var array<string,true> IT-RT14: names in the head of an INSERT / REPLACE (rows written through a view evaluate its CONVERT_TZ at import) */
    private array $dmlNames = [];
    /** @var array<string,true> IT-RT14: user variables that hold @@TIME_ZONE as saved by the dump (SET @OLD_TIME_ZONE=@@TIME_ZONE) */
    private array $tzSaved = [];
    private string $ownSchema = '';
    private bool $ownSchemaCi = false;
    private int $tableOverflow = 0;   // IT-RT11: tokens of a CREATE TABLE beyond the 200000 kept
    private bool $lineClean = true; // only whitespace since the last newline
    private string $prevStr = '';   // last byte of the previous string segment (a "*" + "/" pair split across segments)
    private int $strLen = 0;
    /** @var array<string,true> lower-cased schema names a view/trigger/routine body may not qualify a name with */
    private array $deny = [];
    /** @var array<string,string> lower-cased user variable => the system variable it was loaded from (SET @x=@@sql_mode) */
    private array $prov = [];
    /** @var array<string,true> lower-cased user variables a view/trigger/routine body mentioned (IT-RT5: none of them may later hold a saved system variable) */
    private array $bodyVars = [];
    /** @var array{0:string,1:string}|null */
    private ?array $l1 = null;
    /** @var array{0:string,1:string}|null */
    private ?array $l2 = null;
    private bool $sawSelect = false;
    private bool $sawQual = false;
    private bool $sawSemi = false;
    private int $insDepth = 0;          // IT-RT5: INSERT/REPLACE row groups after VALUES: 0 between groups, 1 inside "( ... )"
    private string $insPrev = 's';      // s start (right after VALUES), o "(", v a value, c ",", x ")"
    private bool $insClock = false;     // inside the "(" of a clock function (NOW(), CURRENT_TIMESTAMP(6))
    private bool $sawValues = false;   // INSERT/REPLACE: the VALUES keyword was seen (literal-only mode from there on)
    /** IT-RT6: an executable comment or the sandbox header sits in the client's buffer since the last statement end (a DELIMITER line then is not read as one) */
    private bool $clientDirty = false;
    /** IT-RT6: the target server is MariaDB >= 10.6.16, so it EXECUTES "/*M!100616" comments (older MariaDB and MySQL ignore them) */
    private bool $m100616 = false;
    /** IT-RT6: CURRENT_USER() of the restore account ('' = do not compare DEFINER clauses) */
    private string $currentUser = '';
    /** @var array<string,true> IT-RT7: every DEFINER (user@host, host lower-cased) the dump names, for the caller to compare with the target's accounts */
    private array $definers = [];
    /** @var list<string>|null IT-RT6: privileges the restore account holds on the target schema (upper case; "ALL" = all); null = do not check */
    private ?array $accountPrivs = null;
    /** IT-RT8: the target has log_bin=1 and log_bin_trust_function_creators=0 and the account has no SUPER: no trigger / function can be created */
    private bool $binlogNoTrust = false;

    public function setBinlogNoTrust(bool $on): void
    {
        $this->binlogNoTrust = $on;
    }

    /** IT-RT9: when set, every statement the checker split off (the raw text, delimiter removed) is handed to it as soon as it ends: the setup wizard imports exactly those. */
    private ?\Closure $sink = null;
    private string $capBuf = '';   // raw text of the current statement from earlier chunks
    private int $capFrom = 0;      // offset in $buf where the current statement's raw text starts
    private bool $lenOnly = false;   // IT-RT11: the sink gets each statement's LENGTH, no text is captured
    private int $capLen = 0;
    private int $sinkMax = 0;      // IT-RT10: refuse as soon as the statement being captured is longer than this (0 = no limit)

    /**
     * IT-RT9: the wizard's importer used to split db.sql with its own line rules, so a line such as "DROP TABLE x -- y;" ended a statement for the importer
     * while this checker (like the mysql client) read the comment to the end of the line and checked a LONGER statement. The importer now runs the SAME
     * scan again with a sink and executes only what the scan itself delimited. Empty statements (comments only) are not handed over.
     */
    public function setStatementSink(?callable $sink): void
    {
        $this->sink = $sink === null ? null : \Closure::fromCallable($sink);
        $this->capBuf = '';
        $this->capFrom = 0;
        $this->lenOnly = false;
        $this->capLen = 0;
    }

    /**
     * IT-RT11: like setStatementSink() but the callback gets only the byte length of each statement (the raw length, delimiter excluded) and the text is never
     * captured: the setup wizard's CHECK pass only needs the longest statement, and capturing every statement whole let one huge INSERT pin memory for nothing.
     */
    public function setStatementLengthSink(?callable $sink): void
    {
        $this->setStatementSink($sink);
        $this->lenOnly = $sink !== null;
        $this->capLen = 0;
    }

    /**
     * IT-RT10: stop at once when the statement being captured for the sink passes $bytes (the target's max_allowed_packet): the capture used to be measured only
     * after the whole statement had been read into memory, so one 600 MB INSERT exhausted the memory of the (unauthenticated) wizard request.
     */
    public function setSinkMaxBytes(int $bytes): void
    {
        $this->sinkMax = max(0, $bytes);
    }

    private function capGuard(int $extra): void
    {
        if ($this->sinkMax > 0 && ($this->lenOnly ? $this->capLen : strlen($this->capBuf)) + $extra > $this->sinkMax) {
            $this->fail('a statement is longer than ' . $this->sinkMax . ' bytes (the target\'s max_allowed_packet)');
        }
    }

    /** the raw text of the statement that ends at buffer offset $to (null when it holds no token: comments only); call BEFORE endStatement() resets the tokens. In length-only mode its byte length (int) instead of the text. */
    private function takeStatement(int $to): string|int|null
    {
        $this->capGuard(max(0, $to - $this->capFrom));
        if ($this->lenOnly) {
            $len = $this->capLen + max(0, $to - $this->capFrom);
            $this->capLen = 0;

            return $this->tok !== [] ? $len : null;
        }
        $raw = $this->capBuf . substr($this->buf, $this->capFrom, max(0, $to - $this->capFrom));
        $this->capBuf = '';

        return $this->tok !== [] ? trim($raw) : null;
    }

    /**
     * @param list<string> $denySchemas existing schema names (any case) that bodies must not reference
     * @param string $serverVersion the target's VERSION() ("11.8.2-MariaDB-ubu2404"); empty/unknown = only the exact mariadb-dump header shapes of
     *                              "/*M!100616" are accepted (IT-RT6: an older MariaDB or any MySQL ignores that comment while this check would read it)
     * @param string $currentUser   CURRENT_USER() of the restoring account; when set, a DEFINER that is another account is refused up front
     * @param list<string>|null $accountPrivs schema privileges of that account; when set, CREATE TRIGGER / VIEW / ROUTINE need TRIGGER / CREATE VIEW / CREATE ROUTINE
     */
    public function __construct(array $denySchemas = [], string $serverVersion = '', string $currentUser = '', ?array $accountPrivs = null)
    {
        $this->m100616 = self::mariaAtLeast($serverVersion, '10.6.16');
        $this->currentUser = $currentUser;
        $this->accountPrivs = $accountPrivs === null ? null : array_map('strtoupper', $accountPrivs);
        foreach (array_merge(self::ALWAYS_DENIED_SCHEMAS, $denySchemas) as $n) {
            $n = strtolower(trim((string) $n));
            if ($n !== '') {
                $this->deny[$n] = true;
            }
        }
    }

    /** @return list<string> IT-RT7: the DEFINER accounts the dump creates objects for (user@host) */
    public function definers(): array
    {
        return array_keys($this->definers);
    }

    /**
     * IT-RT7: the real import runs as the confined account, so EVERY statement of the dump needs its privilege on the target schema, not only the
     * CREATE TRIGGER / VIEW / ROUTINE ones (a missing INSERT / DROP / LOCK TABLES / ALTER / INDEX / CREATE failed midway, after the drop).
     */
    private function needPriv(string $priv, string $what): void
    {
        if ($this->accountPrivs !== null && !in_array('ALL', $this->accountPrivs, true) && !in_array($priv, $this->accountPrivs, true)) {
            $this->fail('the dump needs ' . $priv . ' for ' . $what . ' but the restore account has no such privilege on the target schema; grant it, restore as a privileged account (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1) or leave it out; nothing was changed');
        }
    }

    /** True only for a string that says MariaDB and a version number at or above $min ("11.8.2-MariaDB", "5.5.5-10.11.6-MariaDB-log"). Anything else is false. */
    public static function mariaAtLeast(string $v, string $min): bool
    {
        if (stripos($v, 'mariadb') === false) {
            return false;
        }
        $v = (string) preg_replace('/^5\.5\.5-/', '', trim($v));   // the replication-compatible prefix older MariaDB clients/servers report
        if (!preg_match('/^(\d+\.\d+\.\d+)/', $v, $m)) {
            return false;
        }

        return version_compare($m[1], $min, '>=');
    }

    private const WORD = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$';
    private const HOLD = 96;   // bytes kept back at a chunk edge so every lookahead (delimiter, "--x", "*/", doubled quote) is complete

    /** Line of the current scan position: only called when refusing, so counting newlines from the start of the buffer is fine. */
    private function line(): int
    {
        return $this->lineBase + substr_count($this->buf, "\n", 0, min($this->pos, strlen($this->buf)));
    }

    private function stmtLineNo(): int
    {
        return $this->stmtPos >= 0 ? $this->lineBase + substr_count($this->buf, "\n", 0, min($this->stmtPos, strlen($this->buf))) : $this->stmtLine;
    }

    public function fail(string $why): never
    {
        // $why may quote the file: what reaches a terminal or a page is printable and bounded (the longest own message is about 450).
        $why = (string) preg_replace('/[^\x20-\x7e]/', '?', $why);
        throw new RuntimeException('line ' . $this->line() . ': ' . (strlen($why) > 700 ? substr($why, 0, 697) . '...' : $why));
    }

    /** @param resource $fh */
    public function run($fh): void
    {
        $eof = false;
        $wordMask = self::WORD;   // IT-RT4: no high bytes in words; the scan refuses a byte >= 0x80 outside a string
        while (true) {
            if (!$eof) {
                $chunk = fread($fh, 1 << 20);
                if ($chunk === false || $chunk === '') {
                    $eof = true;
                } else {
                    if (str_contains($chunk, "\0")) {
                        $this->pos = 0;
                        $this->buf .= $chunk;
                        $this->pos = strpos($this->buf, "\0") ?: 0;
                        $this->fail('a NUL byte');
                    }
                    $this->buf .= $chunk;
                }
            }
            $len = strlen($this->buf);
            $end = $eof ? $len : $len - self::HOLD;
            if ($end > 0 || $eof) {
                $this->scan($end, $len, $eof, $wordMask);
                // $this->pos is where scanning stopped (may be a little past $end, never past $len)
                if ($this->stmtPos >= 0) {
                    $this->stmtLine = $this->stmtLineNo();   // the statement's first token is about to leave the buffer
                    $this->stmtPos = -1;
                }
                $this->lineBase += substr_count($this->buf, "\n", 0, $this->pos);
                if ($this->sink !== null) {
                    $this->capGuard(max(0, $this->pos - $this->capFrom));
                    if ($this->lenOnly) {
                        $this->capLen += max(0, $this->pos - $this->capFrom);
                    } else {
                        $this->capBuf .= substr($this->buf, $this->capFrom, max(0, $this->pos - $this->capFrom));
                    }
                    $this->capFrom = 0;
                }
                $this->buf = (string) substr($this->buf, $this->pos);
                $this->pos = 0;
            }
            if ($eof) {
                break;
            }
        }
        if ($this->state === 1) {
            $this->fail('unterminated string');
        }
        if ($this->state === 3) {
            $this->fail('unterminated comment');
        }
        if ($this->exec) {
            $this->fail('unterminated executable comment');
        }
        $last = $this->sink !== null ? $this->takeStatement(0) : null;   // a last statement without a delimiter: the client sends it at EOF
        $this->endStatement();
        $this->finish();
        if ($last !== null) {
            ($this->sink)($last);
        }
    }

    private function scan(int $end, int $len, bool $eof, string $wordMask): void
    {
        $b = &$this->buf;
        $p = &$this->pos;
        $dl = strlen($this->delim);
        $d0 = $this->delim[0];
        while ($p < $end) {
            if ($this->state === 1) {
                if ($this->esc) {
                    $this->esc = false;
                    if ($this->exec) {
                        // IT-RT4: a server that ignores this comment ends it at the raw "*" + "/" whatever the backslash before it meant
                        if ($b[$p] === '*' && ($b[$p + 1] ?? '') === '/') {
                            $this->fail('a "*" + "/" hidden behind a backslash inside a string in an executable comment');
                        }
                        $this->prevStr = $b[$p];
                    }
                    $p++;
                    continue;
                }
                $stop = $this->q === '`' ? $this->q : $this->q . '\\';
                $sp = strcspn($b, $stop, $p, $end - $p);
                $this->sraw .= strlen($this->sraw) < 400 ? substr($b, $p, $sp) : '';
                if ($this->exec && $sp > 0) {
                    // a server that ignores this executable comment (version above its own) ends it at the first "*" + "/", even inside a quote
                    if (str_contains($this->prevStr . substr($b, $p, $sp), '*/')) {
                        $this->fail('a "*" + "/" inside a quoted string within an executable comment');
                    }
                    $this->prevStr = $b[$p + $sp - 1];
                }
                $this->strLen += $sp;
                if ($this->strLen > (1 << 28)) {
                    $this->fail('a quoted string or name longer than 256 MB');
                }
                $p += $sp;
                if ($p >= $end) {
                    break;
                }
                if ($b[$p] === '\\') {
                    $this->sraw .= strlen($this->sraw) < 400 ? '\\' : '';
                    $this->esc = true;
                    $this->prevStr = '\\';
                    $p++;
                    continue;
                }
                if (($b[$p + 1] ?? '') === $this->q) {
                    $this->sraw .= $this->q . $this->q;
                    $this->prevStr = '';
                    $p += 2;
                    continue;
                }
                $raw = $this->q . $this->sraw . $this->q;
                $kind = $this->q === '`' ? 'Q' : 'S';
                $this->state = 0;
                $this->sraw = '';
                $p++;
                $this->token($kind, strlen($raw) > 400 ? substr($raw, 0, 400) . '~' : $raw);
                continue;
            }
            if ($this->state === 2) {
                $nl = strpos($b, "\n", $p);
                if ($nl === false || $nl >= $end) {
                    $p = $end;
                    break;
                }
                $p = $nl;
                $this->state = 0;
                continue;
            }
            if ($this->state === 3) {
                $e = strpos($b, '*/', $p);
                if ($e === false || $e >= $end) {
                    $p = max($p, $end);
                    break;
                }
                $p = $e + 2;
                $this->state = 0;
                continue;
            }
            $c = $b[$p];
            if ($c === $d0 && ($dl === 1 || substr($b, $p, $dl) === $this->delim)) {
                if ($this->exec) {
                    // IT-RT13: the client ends the statement at the delimiter even inside an executable comment, so the server gets an unterminated "/*!40101 ..." and
                    // refuses it (after the wizard's drop-all). mysqldump / mariadb-dump never write the delimiter inside one (routine bodies use "DELIMITER ;;").
                    $this->fail('the statement delimiter (' . $this->delim . ') inside an executable comment: the client ends the statement there and the server refuses what is left');
                }
                $this->lineClean = false;
                $raw = null;
                if ($this->sink !== null) {
                    $raw = $this->takeStatement($p);
                    $this->capFrom = $p + $dl;
                }
                $p += $dl;
                $this->endStatement();   // the checks first: a statement reaches the sink only after it passed them
                if ($raw !== null) {
                    ($this->sink)($raw);
                }
                continue;
            }
            if ($c === ' ' || $c === "\t" || $c === "\r") {
                $p++;
                continue;
            }
            if ($c === "\n") {
                $this->lineClean = true;
                $p++;
                continue;
            }
            $atLine = $this->lineClean;
            $this->lineClean = false;
            if (ord($c) < 32 || $c === "\x7f") {
                $this->fail('a control byte (0x' . bin2hex($c) . ') outside a string');
            }
            if (ord($c) >= 0x80) {
                // IT-RT4: with character_set_client=latin1 the server reads 0xA0 as whitespace ("--" + 0xA0 is a comment there, word bytes
                // here). mysqldump and the in-app dump quote every identifier, so a real dump has no high byte outside a string or `name`.
                $this->fail('a byte >= 0x80 outside a quoted string or `name` (a client character set can read it as whitespace)');
            }
            if ($c === '\\') {
                $this->fail('a backslash outside a string (a mysql client command such as "\\!")');
            }
            if ($c === '#') {
                $this->fail('a "#" comment is not accepted in a backup dump');
            }
            if ($c === '-' && ($b[$p + 1] ?? '') === '-') {
                $n = $b[$p + 2] ?? "\n";
                if ($n === ' ' || $n === "\t" || $n === "\r" || $n === "\n") {
                    if ($this->exec) {
                        $this->fail('a "--" comment inside an executable comment');
                    }
                    if (($this->tok[0][1] ?? '') === 'CREATE' && count($this->tok) > 3) {
                        // IT-RT14: a routine / trigger WITHOUT a BEGIN takes ONE statement as its body, and the client does not end a statement at a delimiter inside a
                        // "-- " comment: "CREATE PROCEDURE p() INSERT ...\n-- c;\nCALL p();" is one statement to this scan and a syntax error (1064, after the
                        // wizard's drop-all) to the server. The same text with a BEGIN block is fine, and so is a comment without the delimiter.
                        $kind = self::createHead($this->tok)[0];
                        if (in_array($kind, ['PROCEDURE', 'FUNCTION', 'TRIGGER'], true)) {
                            $hasBegin = $this->bodyIsBlock($kind);
                            $nl = strpos($b, "\n", $p);
                            $line = substr($b, $p, ($nl === false ? $len : $nl) - $p);
                            if (!$hasBegin && str_contains($line, $this->delim)) {
                                $this->fail('the statement delimiter (' . $this->delim . ') inside a "-- " comment of a routine / trigger body without BEGIN: the server reads the rest as a second statement and refuses it');
                            }
                        }
                    }
                    $this->state = 2;
                    $p += 2;
                    continue;
                }
                if (ord($n) < 32 || $n === "\x7f") {
                    $this->fail('"--" followed by a control byte (a server treats it as a comment, a parser may not)');
                }
            }
            if ($c === '/' && ($b[$p + 1] ?? '') === '*') {
                if ($this->exec) {
                    $this->fail('a comment inside an executable comment (mariadb-dump writes a trigger / routine whose body holds a /* comment */ this way, so this file cannot be restored as it is: the plain mysql client the restore uses ends the executable comment at the first star-slash, although a client run with --comments can load it; use a -- comment in the routine body, or remove it, and dump again)');
                }
                if (substr($b, $p, strlen(self::SANDBOX_COMMENT)) === self::SANDBOX_COMMENT) {
                    $p += strlen(self::SANDBOX_COMMENT);   // mariadb-dump's first line, a comment on every server
                    $this->clientDirty = true;
                    continue;
                }
                if (substr($b, $p, strlen(self::SANDBOX_COMMENT_OLD)) === self::SANDBOX_COMMENT_OLD) {
                    $p += strlen(self::SANDBOX_COMMENT_OLD);   // the same line as mid-2024 mariadb-dump releases (10.11.8 / 11.4.2) wrote it, without the "M"
                    $this->clientDirty = true;
                    continue;
                }
                if (substr($b, $p, 21) === '/*!80023 INVISIBLE */' && ($this->tok[0][1] ?? '') === 'CREATE' && ($this->tok[1][1] ?? '') === 'TABLE' && !$this->exec) {
                    // IT-RT14: MySQL 8.0.23+ writes an invisible column (and a generated primary key) this way; MariaDB reads a comment, MySQL the one keyword INVISIBLE
                    $p += 21;
                    $this->clientDirty = true;
                    continue;
                }
                $a = $b[$p + 2] ?? '';
                if ($a === '!' || ($a === 'M' && ($b[$p + 3] ?? '') === '!')) {
                    $m = $a === 'M';
                    if ($this->inBody()) {
                        // IT-RT6: a server that ignores this comment (MySQL-only version, MariaDB older than the marker) reads the BEGIN / END inside it as
                        // nothing, so the depth this check counts is not the server's; the chained statement after a "real" END then runs unchecked.
                        // mysqldump / mariadb-dump wrap a whole trigger, routine or view body in ONE comment (a comment inside it is refused below),
                        // so no executable comment is ever legitimate once the object word has been read outside one.
                        $this->fail('an executable comment inside a view/trigger/routine body is not accepted in a backup dump');
                    }
                    $p += $m ? 4 : 3;
                    $ds = $p;
                    while (isset($b[$p]) && ctype_digit($b[$p])) {
                        $p++;
                    }
                    $ver = substr($b, $ds, $p - $ds);
                    if (!in_array($ver, $m ? self::EXEC_M_VERSIONS : self::EXEC_VERSIONS, true)) {
                        $this->fail('the executable comment /*' . ($m ? 'M' : '') . '!' . substr($ver, 0, 10) . ' is not one a backup tool writes (a server may ignore it while this check would read it as SQL)');
                    }
                    if ($m && !$this->m100616 && !preg_match('/\G (?:SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0|SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY) \*\//', $b, $mm, 0, $p)) {
                        // IT-RT6: MariaDB older than 10.6.16 and every MySQL ignore "/*M!100616"; only the two exact lines mariadb-dump writes (which do
                        // nothing there) are accepted unless the target is known to be MariaDB >= 10.6.16 (--server-version / the constructor).
                        $this->fail('the executable comment /*M!' . $ver . ' is only accepted as the two exact mariadb-dump NOTE_VERBOSITY lines unless the target server is known to be MariaDB 10.6.16 or newer (an older MariaDB or MySQL ignores it while this check would read it as SQL)');
                    }
                    $this->clientDirty = true;
                    $this->exec = true;
                    $this->prevStr = '';
                    continue;
                }
                $this->fail('a block comment is not accepted in a backup dump');
            }
            if ($c === '*' && $this->exec && ($b[$p + 1] ?? '') === '/') {
                $this->exec = false;
                $p += 2;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $this->state = 1;
                $this->q = $c;
                $this->sraw = '';
                $this->esc = false;
                $this->prevStr = '';
                $this->strLen = 0;
                $p++;
                continue;
            }
            if ($c === '@') {
                $e = $p + 1;
                while ($e < $len && ($b[$e] === '@' || ctype_alnum($b[$e]) || $b[$e] === '_' || $b[$e] === '.')) {
                    $e++;
                }
                // IT-RT4: a '$' ends the variable token (it used to be swallowed, so "@x$$" hid the "$$" delimiter from this scan while the
                // client split there). The delimiter itself is then found by the top of the loop; any other '$' in a variable name is refused.
                if ($e < $len && $b[$e] === '$' && substr($b, $e, $dl) !== $this->delim) {
                    $this->fail('a "$" inside a user variable name');
                }
                if ($e - $p > 65536) {
                    $this->fail('a variable name longer than 64 KB');
                }
                if ($e >= $len && !$eof) {
                    break;   // a name touching the buffer edge: rescan once more data arrived
                }
                $this->token('V', substr($b, $p, $e - $p));
                $p = $e;
                continue;
            }
            if (strspn($c, $wordMask) === 1) {
                $e = $p + strspn($b, $wordMask, $p);
                if ($e - $p > 65536) {
                    $this->fail('an identifier or keyword longer than 64 KB');
                }
                if ($e >= $len && !$eof) {
                    break;   // a word touching the buffer edge
                }
                $word = substr($b, $p, $e - $p);
                // a word never swallows the start of the delimiter ("END$$")
                $cut = strpos($word, $this->delim);
                if ($cut !== false && $cut > 0) {
                    $word = substr($word, 0, $cut);
                    $e = $p + $cut;
                }
                if ($atLine && strcasecmp($word, 'DELIMITER') === 0) {
                    if ($this->exec || $this->tok !== [] || $this->clientDirty) {
                        // IT-RT6: an executable comment (or the sandbox header) still sits in the client's buffer; the client then sends
                        // "/*!40101 */ DELIMITER $$ ..." as ONE statement with the old delimiter, so the filter's delimiter would differ from the client's
                        $this->fail('DELIMITER inside a statement, an executable comment, or right after one that has not been closed by a statement end');
                    }
                    $nl = strpos($b, "\n", $e);
                    if ($nl === false) {
                        if (!$eof) {
                            break;   // need the rest of the line
                        }
                        $nl = $len;
                    }
                    // IT-RT5: the RAW line decides, before the filter's own delimiter changes. The client reads "DELIMITER" only when it is followed
                    // by blanks and an argument; "delimiter;" is refused by the client, which then KEEPS its old delimiter (and exits 0), while a
                    // filter that switched to ";" would be checking different statement boundaries than the client runs.
                    $rawArg = substr($b, $e, $nl - $e);
                    if ($rawArg === '' || ($rawArg[0] !== ' ' && $rawArg[0] !== "\t")) {
                        $this->fail('DELIMITER must be followed by a space and ";" ";;" or "$$" (the client refuses "delimiter;" and keeps its old delimiter)');
                    }
                    // IT-RT7: the client takes everything up to the end of the line as the delimiter, so a TAB (or VT / FF) after the argument is part
                    // of ITS delimiter: only spaces and a CR may follow it (anything else leaves the argument off the list below).
                    // IT-RT8: and the client strips ONE trailing CR, so "$$\r\r" is the delimiter "$$\r" there: spaces, then at most one CR, nothing after it
                    $arg = preg_match('/^[ \t]+(;;|;|\$\$) *\r?$/', $rawArg, $dm) === 1 ? $dm[1] : '';
                    if (!in_array($arg, self::DELIMS, true)) {
                        $this->fail('DELIMITER may only be set to ";" ";;" or "$$"');
                    }
                    $this->delim = $arg;
                    $dl = strlen($arg);
                    $d0 = $arg[0];
                    $p = $nl;
                    $this->capBuf = '';
                    $this->capLen = 0;
                    $this->capFrom = $nl;   // the DELIMITER line itself is never part of a statement
                    continue;
                }
                $this->checkNumberWord($word);
                $this->token('W', strtoupper($word));
                $p = $e;
                continue;
            }
            $this->token('P', $c);
            $p++;
        }
    }

    /** A bare word may not be a number with letters written directly after it: the server can read that as two tokens. Quote such a name. */
    private function checkNumberWord(string $word): void
    {
        $bad = preg_match('/^\d+[eE]\d+[A-Za-z_$]/', $word) === 1;
        if (!$bad && $this->l1 !== null && $this->l2 !== null && $this->l1[0] === 'P') {
            // the rest of a decimal ("1." / ".") or of a signed exponent ("1e+")
            $fraction = $this->l1[1] === '.' && !($this->l2[0] === 'Q' || ($this->l2[0] === 'W' && !ctype_digit($this->l2[1][0])));
            $exponent = ($this->l1[1] === '+' || $this->l1[1] === '-') && $this->l2[0] === 'W' && preg_match('/^\d*E$/', $this->l2[1]) === 1;
            $bad = ($fraction || $exponent) && preg_match('/^(\d+|[eE]\d+)[A-Za-z_$]/', $word) === 1 && preg_match('/^\d+([eE]\d*)?$/', $word) !== 1;
        }
        if ($bad) {
            $this->fail('a number with letters written directly after it ("' . substr($word, 0, 40) . '") is not accepted in a backup dump');
        }
    }

    /**
     * IT-RT6: the current statement is a CREATE of a view, trigger, procedure or function whose object word has already been read OUTSIDE a comment, so
     * whatever comes next is (part of) its body. The kind word is looked for before the first "(" (a table's column list) so a column called `view` does
     * not count; "DEFINER=CURRENT_USER()" has a "(" of its own that is skipped.
     */
    private function inBody(): bool
    {
        if (($this->tok[0][0] ?? '') !== 'W' || $this->tok[0][1] !== 'CREATE') {
            return false;
        }
        $n = count($this->tok);
        for ($i = 1; $i < $n; $i++) {
            [$ty, $tx] = $this->tok[$i];
            if ($ty === 'P' && $tx === '(') {
                if (($this->tok[$i - 1][1] ?? '') === 'CURRENT_USER' && ($this->tok[$i + 1][1] ?? '') === ')') {
                    $i++;
                    continue;
                }
                return false;
            }
            if ($ty === 'W' && in_array($tx, ['TRIGGER', 'PROCEDURE', 'FUNCTION', 'VIEW'], true)) {
                return true;
            }
            if ($ty === 'W' && $tx === 'TABLE') {
                return false;
            }
        }

        return false;
    }

    /** IT-RT13: validates the arguments of a CONVERT_TZ( call opened by token(): arg 1 is any expression without a sub-select or @variable, args 2 and 3 are ONE string literal each */
    private function ctzStep(string $type, string $text): void
    {
        if ($this->ctz === null) {
            return;
        }
        $c = &$this->ctz;
        $prev = (string) $c['prev'];
        $c['prev'] = $type === 'W' ? $text : '';
        // IT-RT15: FROM is the keyword of TRIM(BOTH x FROM a) / EXTRACT(YEAR FROM a), not a sub-select: allowed only directly inside those two calls (SELECT is refused everywhere)
        $fromOk = $text === 'FROM' && $type === 'W' && $c['d'] >= 2 && in_array(end($c['st']), ['TRIM', 'EXTRACT'], true);
        if ($type === 'V' || ($type === 'W' && !$fromOk && in_array($text, ['SELECT', 'FROM', 'WITH', 'VALUES', 'TABLE'], true))) {
            $this->fail('CONVERT_TZ() arguments may not hold a sub-select or a variable');
        }
        if ($type === 'P' && $text === '(') {
            if ($c['a'] > 0) {
                $this->fail('CONVERT_TZ() zone arguments must be string literals');
            }
            $c['d']++;
            $c['st'][] = $prev;
            return;
        }
        if ($type === 'P' && $text === ')') {
            if ($c['d'] > 1) {
                array_pop($c['st']);
            }
            $c['d']--;
            if ($c['d'] === 0) {
                $ok = $c['a'] === 2 && $c['n'] === 1;
                $this->ctz = null;
                if (!$ok) {
                    $this->fail('CONVERT_TZ() needs exactly three arguments, the last two string literals');
                }
            }
            return;
        }
        if ($c['d'] === 1 && $type === 'P' && $text === ',') {
            if ($c['a'] > 0 && $c['n'] !== 1) {
                $this->fail('CONVERT_TZ() zone arguments must be string literals');
            }
            $c['a']++;
            $c['n'] = 0;
            if ($c['a'] > 2) {
                $this->fail('CONVERT_TZ() takes three arguments');
            }
            return;
        }
        if ($c['a'] > 0) {
            if ($type !== 'S' || $c['n'] > 0 || !preg_match('/^([\'"])[A-Za-z0-9_\/+:\-]{1,64}\1$/D', $text)) {
                $this->fail('CONVERT_TZ() zone arguments must be one plain string literal each (a zone name or an offset)');
            }
            if (strtolower(trim($text, '\'"')) === 'system') {
                $this->fail("CONVERT_TZ() zone 'SYSTEM' follows the operating system's time zone of the server (it differs between the test server and the target)");
            }
            $c['n']++;
        }
    }

    /**
     * IT-RT14: the kind word of a CREATE statement, read from its HEAD only: CREATE [OR REPLACE] [ALGORITHM=x] [DEFINER=x] [SQL SECURITY x] [AGGREGATE | TEMPORARY ...] KIND.
     * (isViewStatement() used to look for the word VIEW anywhere before the first "(", so "BEGIN DECLARE view INT; ..." made a trigger a view and a
     * "DEFINER=CURRENT_USER()" view not one.) Returns [KIND, index of the token after it] or ['', 0] when the head does not parse.
     * @param list<array{0:string,1:string}> $t
     * @return array{0:string,1:int}
     */
    private static function createHead(array $t): array
    {
        $n = count($t);
        $i = 1;
        while ($i < $n) {
            [$ty, $tx] = $t[$i];
            if ($ty !== 'W') {
                return ['', 0];
            }
            if (in_array($tx, ['VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT', 'TABLE', 'INDEX', 'DATABASE', 'SCHEMA', 'USER', 'ROLE', 'SEQUENCE', 'SERVER'], true)) {
                $at = $i + 1;
                // IT-RT15: an optional IF NOT EXISTS sits between the kind word and the object name (noteNames() recorded the view as "if")
                if (($t[$at][0] ?? '') === 'W' && $t[$at][1] === 'IF' && ($t[$at + 1][1] ?? '') === 'NOT' && ($t[$at + 2][1] ?? '') === 'EXISTS') {
                    $at += 3;
                }
                return [$tx, $at];
            }
            $i++;
            if ($tx === 'DEFINER' && ($t[$i - 2][1] ?? '') === 'SECURITY') {
                continue;   // SQL SECURITY DEFINER
            }
            if ($tx === 'DEFINER') {
                if (($t[$i][1] ?? '') !== '=') {
                    return ['', 0];
                }
                $i++;   // the account: `u`@`h` / 'u'@'h' / u@h / CURRENT_USER / CURRENT_USER()
                if (!isset($t[$i]) || !in_array($t[$i][0], ['W', 'Q', 'S'], true)) {
                    return ['', 0];
                }
                $i++;
                if (($t[$i][0] ?? '') === 'V' && ($t[$i][1] ?? '') === '@') {
                    $i += 2;
                } elseif (($t[$i][0] ?? '') === 'V' && str_starts_with($t[$i][1], '@')) {
                    $i++;   // user@host: the host lexes as a variable
                } elseif (($t[$i][1] ?? '') === '(' && ($t[$i + 1][1] ?? '') === ')') {
                    $i += 2;
                }
            } elseif ($tx === 'ALGORITHM') {
                if (($t[$i][1] ?? '') !== '=') {
                    return ['', 0];
                }
                $i += 2;
            } elseif (!in_array($tx, self::CREATE_SKIP, true)) {
                return ['', 0];
            }
        }

        return ['', 0];
    }

    /** IT-RT9/IT-RT14: the current CREATE statement is a view (decided from the statement head, see createHead()) */
    private function isViewStatement(): bool
    {
        return self::createHead($this->tok)[0] === 'VIEW';
    }

    /** IT-RT14: the lower-cased name a token stands for (backtick name or bare word), or null */
    private static function identKey(array $tk): ?string
    {
        if ($tk[0] === 'Q') {
            return strtolower(str_replace('``', '`', substr($tk[1], 1, max(0, strlen($tk[1]) - 2))));
        }
        if ($tk[0] === 'W') {
            return strtolower($tk[1]);
        }

        return null;
    }

    /**
     * IT-RT14: the application's OWN schema may be named only inside a CREATE VIEW (a body of a trigger / routine / event is run, so a reference to the target's own
     * schema would resolve on the real import and not under the rcheck_ name of an operator scratch server), and only with the exact spelling (schema names are
     * case-sensitive on a server with lower_case_table_names=0; the caller says when they are not).
     */
    public function setOwnSchema(string $name, bool $caseInsensitive = false): void
    {
        $this->ownSchema = $name;
        $this->ownSchemaCi = $caseInsensitive;
        if ($name !== '') {
            $this->deny[strtolower($name)] = true;
        }
    }

    private function isOwnSchemaInView(string $name, bool $quoted = true): bool
    {
        if ($this->ownSchema === '' || !$this->isViewStatement()) {
            return false;
        }

        // IT-RT15: a bare word reaches here upper-cased: its spelling is unknown, so an exact-case match is only possible for a `quoted` name (an all-caps target schema let `rivetit`.t through)
        if (!$quoted && !$this->ownSchemaCi) {
            return false;
        }

        return $this->ownSchemaCi ? strcasecmp($name, $this->ownSchema) === 0 : $name === $this->ownSchema;
    }

    private function token(string $type, string $text): void
    {
        if ($this->tok === [] && $this->stmtPos < 0 && $this->l1 === null) {
            $this->stmtPos = $this->pos;
        }
        if ($type === 'W') {
            if (in_array($text, self::DENY_WORDS, true)) {
                $this->fail("{$text} is not accepted in a backup dump");
            }
            if ($text === 'SELECT') {
                $this->sawSelect = true;
            }
        }
        if ($type === 'P' && $text === ';') {
            $this->sawSemi = true;
        }
        if ($type === 'P' && $text === '(') {
            $this->stmtDepth++;
        } elseif ($type === 'P' && $text === ')' && $this->stmtDepth > 0) {
            $this->stmtDepth--;
        } elseif ($type === 'W' && $text === 'BEGIN' && !$this->stmtBegin && $this->stmtDepth === 0 && ($this->tok[0][1] ?? '') === 'CREATE') {
            $pv = $this->l1;
            $alias = $pv !== null && (($pv[0] === 'W' && in_array($pv[1], ['AS', 'SELECT', 'DISTINCT', 'ALL', 'FROM', 'WHERE', 'BY', 'ON', 'AND', 'OR', 'NOT', 'SET', 'INTO', 'JOIN', 'TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EXISTS'], true))
                || ($pv[0] === 'P' && in_array($pv[1], [',', '.', '=', '+', '-', '*', '/'], true)));
            if (!$alias) {
                $this->stmtBegin = true;
            }
        }
        if ($type === 'P' && $text === '(' && $this->l1 !== null && $this->l1[0] === 'Q'
            && !($this->l2 !== null && $this->l2[0] === 'P' && $this->l2[1] === '.')
            // a NAME that is followed by "(" after TABLE / INTO / KEY ... is a table, key or stored-routine name, not a call
            && !($this->l2 !== null && $this->l2[0] === 'W' && in_array($this->l2[1], ['TABLE', 'EXISTS', 'INTO', 'KEY', 'INDEX', 'FUNCTION', 'PROCEDURE', 'TRIGGER', 'VIEW'], true))
            // IT-RT9: only where a call can be: inside a view / trigger / routine body. A column list, an index prefix ("KEY `k` (`version`(10))") or a foreign key
            // ("REFERENCES `version` (`id`)") of a CREATE TABLE or an INSERT column list names things that merely look like a call; they were refused as a call
            && ($this->tok[0][1] ?? '') === 'CREATE' && $this->inBody()
            && (in_array(strtoupper(trim($this->l1[1], '`')), self::QUOTED_FUNC_DENY, true) || str_starts_with(strtoupper(trim($this->l1[1], '`')), 'WSREP_'))) {   // IT-RT13: `WSREP_x`() too
            // IT-RT8: "`SLEEP`(5)" is the native function to the server, but the tokenizer calls it a quoted name, so DENY_WORDS never saw it
            $this->fail(trim($this->l1[1], '`') . '() is not accepted in a backup dump (a quoted function name is still the function)');
        }
        if ($type === 'P' && $text === '(' && $this->l1 !== null && $this->l1[0] === 'W'
            && (in_array($this->l1[1], ['CONNECTION_ID', 'VERSION', 'UUID_SHORT', 'BINLOG_GTID_POS', 'IS_USED_LOCK', 'IS_FREE_LOCK', 'RELEASE_LOCK', 'COLLATION', 'CHARSET', 'COERCIBILITY'], true)
                || str_starts_with($this->l1[1], 'WSREP_'))   // IT-RT12: binlog / Galera / lock / time-zone-table / collation state differs between the test server and the target
            && ($this->tok[0][1] ?? '') === 'CREATE') {
            $this->fail($this->l1[1] . '() in a view/trigger/routine body is not accepted (the value differs between the test server and the target)');
        }
        $this->ctzStep($type, $text);
        if ($type === 'P' && $text === '(' && $this->l1 !== null && in_array($this->l1[0], ['W', 'Q'], true)
            && strtoupper(trim($this->l1[1], '`')) === 'CONVERT_TZ' && !($this->l2 !== null && $this->l2[0] === 'P' && $this->l2[1] === '.')
            && ($this->tok[0][1] ?? '') === 'CREATE') {
            // IT-RT13: the application's own reporting views (src/Reporting/EditionViews.php) use CONVERT_TZ(col, 'Zone/Name', 'UTC'), a view's SELECT is not run at
            // import, so a VIEW may call it when both zones are plain string literals. In a trigger, routine, table expression it stays refused (the value
            // depends on the time zone tables of the server: the private test server and the target differ).
            if (!$this->isViewStatement() || $this->ctz !== null) {
                $this->fail('CONVERT_TZ() is only accepted in a view, with the zone names as string literals (the value differs between the test server and the target)');
            }
            $this->ctz = ['d' => 1, 'a' => 0, 'n' => 0, 'st' => [], 'prev' => ''];
            $this->stmtCtz = true;
        }
        if ($type === 'P' && $text === '(' && $this->l1 !== null && in_array($this->l1[0], ['W', 'Q'], true)
            && in_array(strtoupper(trim($this->l1[1], '`')), self::BODY_ENV_FUNCS, true) && !($this->l2 !== null && $this->l2[0] === 'P' && $this->l2[1] === '.')
            && ($this->tok[0][1] ?? '') === 'CREATE' && $this->inBody() && $this->isViewStatement()) {
            // IT-RT9: views too (the trigger / routine checks run at the end of the statement and only for those): the test import runs as another account in a schema of another server
            $this->fail('an environment function (' . trim($this->l1[1], '`') . '()) in a view body is not accepted (the test import runs as another account)');
        }
        if ($type === 'W' && in_array($text, ['CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER'], true) && ($this->tok[0][1] ?? '') === 'CREATE'
            && $this->inBody() && $this->isViewStatement() && !($this->l1 !== null && $this->l1[0] === 'P' && $this->l1[1] === '.')) {
            // IT-RT10: CURRENT_USER needs no parentheses: a view that selects it runs as the test account in the test import and as the real one later
            $this->fail('an environment function (' . $text . ') in a view body is not accepted (the test import runs as another account)');
        }
        if ($type === 'W' && $text === 'DIAGNOSTICS' && ($this->tok[0][1] ?? '') === 'CREATE' && $this->inBody()
            && !($this->l1 !== null && $this->l1[0] === 'P' && $this->l1[1] === '.')) {
            // IT-RT9: GET DIAGNOSTICS hands a body the server's own error text (which names the schema, the version, the paths), so a body can branch on where it runs.
            // (SIGNAL ... SET MESSAGE_TEXT only writes a message and stays legal.) The application's own schema has no such body.
            $this->fail('GET DIAGNOSTICS in a view/trigger/routine body is not accepted (the error text differs between the test server and the target)');
        }
        $l1 = $this->l1;
        $l2 = $this->l2;
        $first = ($this->tok[0][0] ?? '') === 'W' ? $this->tok[0][1] : '';
        if ($type === 'V' && str_starts_with($text, '@@')) {
            // IT-RT4: no system variable is ever written (or reached through a trigger / function body) by a dump; "@@global.x", "@@persist.x"
            // and any qualified "@@a.b" are refused everywhere, bodies included. Plain session reads at top level are checked by checkSet().
            $sv = strtolower(preg_replace('/^@@(session\.|local\.)?/i', '', $text) ?? '');
            if (str_contains($sv, '.') || str_starts_with(strtolower($text), '@@global') || str_starts_with(strtolower($text), '@@persist')) {
                $this->fail('a global or qualified system variable (' . substr($text, 0, 40) . ') is not accepted in a backup dump');
            }
            // IT-RT8: a body or view may read only values that are the same on the private test server and on the real target; @@skip_networking, @@socket,
            // @@datadir, @@hostname, @@port, @@server_id ... tell the two apart, so a trigger could behave only in the real import (after the drop)
            // IT-RT9: only the SESSION variables the import itself pins (or the dump writes); @@collation_database / _server, @@character_set_database / _server / _system
            // and the rest depend on the schema's default collation or on the server's configuration, which the test import cannot reproduce for every setup
            if ($first === 'CREATE' && !preg_match('/^(sql_mode|autocommit|foreign_key_checks|unique_checks|sql_notes|sql_quote_show_create|character_set_client|character_set_connection|character_set_results)$/', $sv)) {
                $this->fail('@@' . substr($sv, 0, 30) . ' in a view/trigger/routine body is not accepted (only sql_mode and the client / connection / results character set may be read; time_zone and collation_connection follow the own configuration of the target: the others differ between the test server and the target)');
            }
            // IT-RT7: a plain session READ inside a body or view is harmless and legitimate (SET x = @@session.sql_mode); every way to WRITE one is refused
            // by checkBodySet() (only NEW.col / @user_var / a parameter / a DECLAREd local may be assigned, SET STATEMENT and SET CHARSET are refused).
        }
        if ($type === 'W' && $first === 'CREATE' && ($text === 'NAMES' || in_array($text, self::SYSVAR_RESTORE, true)) && !($l1 !== null && $l1[0] === 'P' && $l1[1] === '.')) {
            // IT-RT5: a body never sets the session's SQL mode / character sets (a server restores them after a trigger, but a dump has no reason to try)
            $this->fail($text . ' inside a view/trigger/routine body is not accepted in a backup dump');
        }
        if ($type === 'V' && !str_starts_with($text, '@@') && $first === 'CREATE') {
            // IT-RT5: a trigger / routine body runs at import time (a literal INSERT fires it) and can rewrite a user variable the dump saved a
            // system variable into (SET @OLD_SQL_MODE = 'NO_BACKSLASH_ESCAPES'), so that a later "SET SQL_MODE=@OLD_SQL_MODE" or
            // "SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT" installs the attacker's value. A body may not touch such a variable, whichever
            // comes first in the dump (the body, or the SET that saves the system variable).
            $uv = strtolower($text);
            if ($uv === '@' && $l1 !== null && in_array($l1[0], ['Q', 'S'], true) && $l2 !== null && $l2[0] === 'P' && $l2[1] === '=') {
                $this->bodyVars[$uv] = true;   // DEFINER = `user`@`host`: the "@" is the account separator, not a variable
            } elseif ($uv === '@') {
                $this->fail('a quoted user-variable name (@`x` / @\'x\') is not accepted in a view/trigger/routine body');
            }
            if ($uv !== '@' && (isset($this->prov[$uv]) || isset($this->tzSaved[$uv]))) {
                $this->fail('a view/trigger/routine body uses ' . substr($text, 0, 40) . ', which holds a saved system variable (it could rewrite it before the dump restores it)');
            }
            if ($uv !== '@') {
                $this->bodyVars[$uv] = true;
            }
        }
        if ($this->sawValues && ($first === 'INSERT' || $first === 'REPLACE')) {
            $this->checkLiteral($type, $text, $l1);
            $this->insertStep($type, $text);
        } elseif (($first === 'INSERT' || $first === 'REPLACE') && $type === 'W' && ($text === 'VALUES' || $text === 'VALUE')) {
            $this->checkInsertHeader($this->tok);
            $this->sawValues = true;
            $this->insDepth = 0;
            $this->insPrev = 's';
        }
        if ($l1 !== null && $l1[0] === 'P' && $l1[1] === '.' && $l2 !== null) {
            // name . name : a qualified reference. First part = schema (or a table/alias/NEW/OLD, which is fine unless it is an existing schema).
            // IT-RT4: the deny list is checked for ANY word before a ".", digit-led names ("1db.users") included; a real number never equals a schema.
            $schema = $l2[0] === 'Q' ? str_replace('``', '`', substr($l2[1], 1, max(0, strlen($l2[1]) - 2))) : $l2[1];
            if (($key = self::identKey($l2)) !== null && isset($this->deny[$key]) && !$this->isOwnSchemaInView($schema, $l2[0] === 'Q')) {
                $this->fail('a reference to the schema "' . substr($schema, 0, 40) . '" (another database on this server)');
            }
            if ($this->isIdent($l2) && ($this->isIdent([$type, $text]) || ($type === 'P' && $text === '*'))) {
                $this->sawQual = true;
            }
        }
        if ($type !== 'P' || $text !== '=') {
            // ENGINE=<name> / ENGINE <name>
            if (($l1 !== null && $l1[0] === 'W' && $l1[1] === 'ENGINE') || ($l1 !== null && $l1[1] === '=' && $l2 !== null && $l2[0] === 'W' && $l2[1] === 'ENGINE')) {
                $eng = strtoupper(trim($text, "'\"` "));
                if (!in_array($eng, self::ENGINES, true)) {
                    $this->fail('table engine "' . substr($eng, 0, 20) . '" is not accepted (only ' . implode('/', self::ENGINES) . ')');
                }
            }
        }
        $this->l2 = $l1;
        $this->l1 = [$type, $text];
        if ($type === 'P' && $text === '=' && ($this->tok[count($this->tok) - 1] ?? ['', ''])[1] === ':' && ($this->tok[0][1] ?? '') !== 'CREATE') {
            // ":=" outside a routine/trigger body: could poison a user variable later used in SET sql_mode
            if (count($this->tok) < 6 || ($this->tok[0][1] ?? '') !== 'SET') {
                $this->fail('":=" is not accepted outside a routine body');
            }
        }
        // IT-RT11: a CREATE TABLE keeps up to 200000 tokens (not 4096): checkTableExpressions() must see EVERY token of a wide table, or a call hidden after the
        // 4096th token skipped the environment checks. Beyond that the statement is refused (see endStatement). Everything else keeps the 4096 cap.
        if (count($this->tok) < 4096 || (count($this->tok) < 200000 && $this->isTableCreate())) {
            $this->tok[] = [$type, $text];
        } else {
            $this->tokOverflow++;
            if (($this->tok[0][1] ?? '') === 'CREATE') {
                // IT-RT16/17: a bare number is never an object name (it only filled the set); a name that does not fit under the cap is NOT dropped silently:
                // ovFull makes endStatement() refuse a view / trigger / routine / event (fail closed), or the CONVERT_TZ-view closure could be padded around.
                $k = $this->isIdent([$type, $text]) ? self::identKey([$type, $text]) : null;   // IT-RT17: a name that merely STARTS with a digit (1zv) is a name; only a pure number is not
                if ($k !== null && !isset($this->ovNames[$k])) {
                    if (count($this->ovNames) < 200000) {
                        $this->ovNames[$k] = true;
                    } else {
                        $this->ovFull = true;
                    }
                }
            }
        }
    }

    /**
     * IT-RT16: does the body of the CREATE TRIGGER / PROCEDURE / FUNCTION read so far start with BEGIN? Decided by the FIRST body token (the first word, after the header,
     * that is BEGIN or opens a statement), never by a bare word BEGIN that turns up later (a column, an implicit alias, a parameter): that fooled the old flag.
     */
    private function bodyIsBlock(string $kind): bool
    {
        $t = $this->tok;
        $n = count($t);
        $k = 1;
        if ($kind === 'TRIGGER') {
            for (; $k + 2 < $n; $k++) {
                if ($t[$k][0] === 'W' && $t[$k][1] === 'FOR' && $t[$k + 1][1] === 'EACH' && $t[$k + 2][1] === 'ROW') {
                    $k += 3;
                    break;
                }
            }
            if ($k + 2 >= $n && ($t[$k - 1][1] ?? '') !== 'ROW') {
                return false;
            }
        } else {
            $depth = 0;
            $seen = false;
            for (; $k < $n; $k++) {
                if ($t[$k][0] === 'P' && $t[$k][1] === '(') {
                    $depth++;
                    $seen = true;
                } elseif ($t[$k][0] === 'P' && $t[$k][1] === ')') {
                    $depth--;
                    if ($seen && $depth === 0) {
                        $k++;
                        break;
                    }
                }
            }
        }
        $depth = 0;
        for (; $k < $n; $k++) {
            [$ty, $tx] = $t[$k];
            if ($ty === 'P' && $tx === '(') {
                $depth++;
            } elseif ($ty === 'P' && $tx === ')') {
                $depth--;
            } elseif ($ty === 'W' && $depth === 0) {
                if ($tx === 'BEGIN') {
                    return true;
                }
                if (in_array($tx, ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'SET', 'CALL', 'IF', 'WHILE', 'RETURN', 'LOOP', 'REPEAT', 'CASE', 'DECLARE', 'WITH', 'DO', 'SIGNAL', 'RESIGNAL', 'TRUNCATE', 'DROP', 'CREATE', 'ALTER', 'LOCK'], true)) {
                    return false;
                }
            }
        }

        return false;
    }

    /** IT-RT11: the statement being read is CREATE [OR REPLACE] [TEMPORARY] TABLE (its first tokens are CREATE ... TABLE with only modifiers between). */
    private function isTableCreate(): bool
    {
        if (($this->tok[0][1] ?? '') !== 'CREATE') {
            return false;
        }
        // IT-RT12: exactly CREATE [OR REPLACE] [TEMPORARY] TABLE; "TABLE" anywhere in the first 8 tokens (CREATE PROCEDURE p() DROP TABLE x ...) kept 200000 tokens
        // for a routine and made the body checks quadratic
        $i = 1;
        if (($this->tok[$i][1] ?? '') === 'OR' && ($this->tok[$i + 1][1] ?? '') === 'REPLACE') {
            $i += 2;
        }
        if (($this->tok[$i][1] ?? '') === 'TEMPORARY') {
            $i++;
        }
        return ($this->tok[$i][1] ?? '') === 'TABLE';
    }

    /** @param array{0:string,1:string} $t a Q token or a word that is not a number (1, 1.5, 1E5, 0x1F are not qualified names; "1db" is a name) */
    /**
     * IT-RT15: a name accepted in DROP / LOCK TABLES: a backtick name only. Every dumper (mysqldump, mariadb-dump, the in-app dump) quotes them, and any bare
     * word that is not on a hand-kept list ("ORDER", "GROUP", "LIMIT", "UNION" ...) is a syntax error (1064) for the server, after the wizard's drop-all.
     */
    private static function plainTableName(array $t): bool
    {
        if ($t[0] !== 'Q') {
            return false;
        }
        // IT-RT16: a name the server accepts: 1 to 64 characters, no trailing space ("``", a 65-character name and "`a `" are 1103 / 1059 / 1280 errors AFTER the wizard's drop-all)
        $name = str_replace('``', '`', substr($t[1], 1, max(0, strlen($t[1]) - 2)));
        $len = function_exists('mb_strlen') ? @mb_strlen($name, 'UTF-8') : strlen($name);

        return $name !== '' && $len !== false && $len <= 64 && !str_ends_with($name, ' ');
    }

    /**
     * IT-RT17: a name the server accepts for ANY object (backtick or bare): 1 to 64 characters, no trailing space. CREATE and INSERT names were not given the rule DROP / LOCK got
     * in round 16, so "CREATE TABLE ``", a 65-character name or "`a `" passed the checker and failed in the server AFTER the wizard's drop-all.
     *
     * @param array{0:string,1:string} $t
     */
    private static function validObjectName(array $t): bool
    {
        if ($t[0] === 'Q') {
            return self::plainTableName($t);
        }
        $len = function_exists('mb_strlen') ? @mb_strlen($t[1], 'UTF-8') : strlen($t[1]);

        return $t[0] === 'W' && $t[1] !== '' && $len !== false && $len <= 64;
    }

    private function isIdent(array $t): bool
    {
        return $t[0] === 'Q' || ($t[0] === 'W' && !preg_match('/^(\d+(E\d+)?|0X[0-9A-F]+)$/i', $t[1]));   // IT-RT18: 12e / 1e are names (1e5 is a number)
    }

    /**
     * IT-RT5: the only INSERT / REPLACE shape the backup tools write: "INSERT [IGNORE] INTO name [(col, col, ...)] VALUES (...), (...)" (or REPLACE INTO
     * ...). Nothing may sit between the verb and VALUES except that, so an option word, a PARTITION list, a second table or a SELECT cannot hide there.
     *
     * @param list<array{0:string,1:string}> $t the tokens before VALUES
     */
    private function checkInsertHeader(array $t): void
    {
        $why = 'INSERT / REPLACE must be "INSERT [IGNORE] INTO name [(columns)] VALUES (...)" in a backup dump';
        $i = 1;
        if (($t[0][1] ?? '') === 'INSERT' && ($t[$i][1] ?? '') === 'IGNORE' && ($t[$i][0] ?? '') === 'W') {
            $i++;
        }
        if (($t[$i][0] ?? '') !== 'W' || ($t[$i][1] ?? '') !== 'INTO') {
            $this->fail($why . ' (no INTO after the verb)');
        }
        $i++;
        if (!in_array($t[$i][0] ?? '', ['Q', 'W'], true)) {
            $this->fail($why . ' (no table name after INTO)');
        }
        if (!self::validObjectName($t[$i]) || (($t[$i + 1][1] ?? '') === '.' && isset($t[$i + 2]) && !self::validObjectName($t[$i + 2]))) {
            $this->fail($why . ' (the table name is not one the server accepts: empty, over 64 characters or ending in a space)');
        }
        $i++;
        if (($t[$i][0] ?? '') === 'P' && ($t[$i][1] ?? '') === '(') {
            $i++;
            while (true) {
                if (!in_array($t[$i][0] ?? '', ['Q', 'W'], true)) {
                    $this->fail($why . ' (a column list holds only names)');
                }
                $i++;
                if (($t[$i][0] ?? '') === 'P' && ($t[$i][1] ?? '') === ',') {
                    $i++;
                    continue;
                }
                if (($t[$i][0] ?? '') === 'P' && ($t[$i][1] ?? '') === ')') {
                    $i++;
                    break;
                }
                $this->fail($why . ' (malformed column list)');
            }
        }
        if ($i !== count($t)) {
            $this->fail($why . ' (unexpected "' . substr((string) ($t[$i][1] ?? ''), 0, 30) . '" before VALUES)');
        }
    }

    /** IT-RT5: row groups after VALUES: "(" value {"," value} ")" {"," "(" ... ")"}; no nesting, no expression between groups. */
    private function insertStep(string $type, string $text): void
    {
        $why = 'a backup dump only inserts literal rows: VALUES (...),(...)';
        if ($type === 'P' && $text === '(') {
            if ($this->insDepth === 0 && ($this->insPrev === 's' || $this->insPrev === 'c')) {
                $this->insDepth = 1;
                $this->insPrev = 'o';
                return;
            }
            if ($this->insDepth === 1 && $this->insPrev === 'v' && !$this->insClock) {
                $this->insClock = true;   // NOW( / CURRENT_TIMESTAMP( : checkLiteral already limited what may precede it
                return;
            }
            $this->fail($why . ' (unexpected "(")');
        }
        if ($type === 'P' && $text === ')') {
            if ($this->insClock) {
                $this->insClock = false;
                return;
            }
            if ($this->insDepth === 1 && $this->insPrev === 'v') {
                $this->insDepth = 0;
                $this->insPrev = 'x';
                return;
            }
            $this->fail($why . ' (unexpected ")")');
        }
        if ($type === 'P' && $text === ',') {
            if ($this->insClock) {
                $this->fail($why);
            }
            if ($this->insDepth === 1 && $this->insPrev === 'v') {
                $this->insPrev = 'c1';   // a value must follow
                return;
            }
            if ($this->insDepth === 0 && $this->insPrev === 'x') {
                $this->insPrev = 'c';
                return;
            }
            $this->fail($why . ' (unexpected ",")');
        }
        if ($this->insClock) {
            if ($type === 'W' && preg_match('/^\d+$/', $text)) {
                return;   // CURRENT_TIMESTAMP(6)
            }
            $this->fail($why);
        }
        if ($this->insDepth !== 1) {
            $this->fail($why . ' (a value outside a row)');
        }
        // A value token (checkLiteral already limited it to a literal). IT-RT6: "," must separate values: a value may only follow the start of a row, a
        // comma or a sign, or continue ITSELF (_charset / X / B / N introducer + string, "1" "." "5", "1E" "-" "3"); two adjacent values ('a' 'b' - the
        // server concatenates them, 1 2 3, the p9 shape ('a\\', 'b')) were read by the filter as one value and only stopped by the server's parse.
        $prev = $this->l1;
        $starts = in_array($this->insPrev, ['o', 'c1', 'sg'], true);
        if ($type === 'P') {   // "-", "+", "."
            if ($starts) {
                $this->insPrev = $text === '.' ? 'v' : 'sg';
                return;
            }
            if ($this->insPrev === 'v' && $prev !== null && $prev[0] === 'W') {
                if ($text === '.' && preg_match('/^\d+$/', $prev[1])) {
                    return;   // 1.5
                }
                if (($text === '-' || $text === '+') && preg_match('/^\d+E$/', $prev[1])) {
                    $this->insPrev = 'sg';   // 1E-5, 1.5E+3
                    return;
                }
            }
            $this->fail($why . ' (a sign or "." where a value cannot continue)');
        }
        if ($starts) {
            $this->insPrev = 'v';
            return;
        }
        if ($this->insPrev === 'v' && $prev !== null
            && (($type === 'S' && $prev[0] === 'W' && preg_match('/^(X|B|N|_[A-Z0-9]+)$/', $prev[1]))
                || ($type === 'W' && $prev[0] === 'P' && $prev[1] === '.'))) {
            return;
        }
        $this->fail($why . ' (a "," is missing between two values)');
    }

    /**
     * IT-RT4: after VALUES an INSERT/REPLACE of a backup holds only literals: strings, numbers, NULL / TRUE / FALSE / DEFAULT, 0x.. / X'..' / b'..'
     * hex and bit literals, _charset introducers, a sign, parentheses and commas. A user variable, a system variable or any function call
     * ("VALUES (f())", "ON DUPLICATE KEY UPDATE ...", "SLEEP(9)") would run code in the import. Streaming: every token is checked, not only the
     * first 4096.
     *
     * @param array{0:string,1:string}|null $prev
     */
    private function checkLiteral(string $type, string $text, ?array $prev): void
    {
        if ($type === 'S') {
            return;
        }
        if ($type === 'W') {
            if (!preg_match('/^(\d[0-9A-Z_]*|NULL|TRUE|FALSE|DEFAULT|X|B|N|_[A-Z0-9]+|' . self::CLOCK_WORDS . ')$/', $text)) {
                $this->fail('"' . substr($text, 0, 30) . '" after VALUES is not a literal (a backup dump only inserts literal rows)');
            }
            return;
        }
        if ($type === 'P' && in_array($text, ['(', ')', ',', '-', '+', '.'], true)) {
            if ($text === '(' && $prev !== null && $prev[0] === 'W' && !in_array($prev[1], ['VALUES', 'VALUE'], true) && !preg_match('/^(' . self::CLOCK_WORDS . ')$/', $prev[1])) {
                $this->fail('a function call after VALUES (a backup dump only inserts literal rows)');
            }
            return;
        }
        $this->fail('"' . substr($text, 0, 30) . '" after VALUES is not a literal (a backup dump only inserts literal rows)');
    }

    /**
     * IT-RT14: remember which views call CONVERT_TZ (and which views read such a view) and which names trigger / routine / event bodies mention. A view's SELECT is not run
     * at import, but a trigger that reads the view, a routine, or an INSERT through a WITH CHECK OPTION view evaluates it THEN, where the private test server (no
     * time-zone tables) and the target (with them) differ: finish() refuses that combination whatever the statement order.
     * @param list<array{0:string,1:string}> $t
     */
    private function noteNames(array $t, bool $hadCtz, array $ovNames = [], bool $over = false): void
    {
        [$kind, $at] = self::createHead($t);
        if (!in_array($kind, ['VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT'], true)) {
            return;
        }
        $names = [];
        $own = '';
        $n = count($t);
        for ($i = $at; $i < $n; $i++) {
            $k = self::identKey($t[$i]);
            if ($k === null) {
                continue;
            }
            if ($i === $at) {
                $own = $k;
                if (($t[$i + 1][1] ?? '') === '.' && isset($t[$i + 2])) {
                    $own = self::identKey($t[$i + 2]) ?? $k;
                }
            }
            $names[$k] = true;
        }
        $names += $ovNames;
        if ($kind === 'VIEW') {
            // IT-RT15: merged, not replaced: a later CREATE OR REPLACE VIEW of the same name must not forget what an earlier definition read (INSERT through the first one)
            $this->viewRefs[$own] = ($this->viewRefs[$own] ?? []) + $names;
            $isCheck = $over;
            for ($i = $at; $i + 1 < $n && !$isCheck; $i++) {
                $isCheck = ($t[$i][1] ?? '') === 'CHECK' && ($t[$i + 1][1] ?? '') === 'OPTION' && $t[$i][0] === 'W';
            }
            if ($isCheck) {
                $this->checkViews[$own] = true;
            }
            if ($hadCtz) {
                $this->ctzViews[$own] = true;
            }
        } else {
            $this->bodyNames += $names;
        }
    }

    /** IT-RT14: checks that need the whole file */
    private function finish(): void
    {
        if ($this->uuidCols !== []) {
            $hit = array_keys(array_intersect_key($this->uuidCols, $this->bodyNames));
            if ($hit !== []) {
                $this->fail('a trigger / routine / event body mentions the column `' . substr((string) $hit[0], 0, 40) . '`, which has a DEFAULT uuid_v4()/uuid_v7() (a random value it could branch on: the test import and the real one differ)');
            }
            foreach (array_keys($this->checkViews) as $v) {
                $hit = array_keys(array_intersect_key($this->uuidCols, $this->viewRefs[$v] ?? []));
                if ($hit !== []) {
                    $this->fail('the WITH CHECK OPTION view `' . substr((string) $v, 0, 40) . '` names the column `' . substr((string) $hit[0], 0, 40) . '`, which has a DEFAULT uuid_v4()/uuid_v7() (an INSERT through the view evaluates it against a random value)');
                }
            }
            // IT-RT17: matching by column NAME misses an alias, a positional read or SELECT * / NEW.* of the uuid table: a random DEFAULT uuid_v4()/uuid_v7() and any trigger, routine,
            // event or WITH CHECK OPTION view in the same dump cannot be told apart from "the body reads the random value", so that combination is refused outright
            if ($this->bodyNames !== [] || $this->checkViews !== []) {
                $this->fail('a dump with a column DEFAULT uuid_v4()/uuid_v7() may not also hold a trigger, routine, event or WITH CHECK OPTION view (they could read the random value, and the test import and the real one differ)');
            }
        }
        if ($this->ctzViews === []) {
            return;
        }
        $set = $this->ctzViews;
        do {
            $grew = false;
            foreach ($this->viewRefs as $v => $refs) {
                if (!isset($set[$v]) && array_intersect_key($refs, $set) !== []) {
                    $set[$v] = true;
                    $grew = true;
                }
            }
        } while ($grew);
        $hit = array_keys(array_intersect_key($set, $this->bodyNames));
        if ($hit !== []) {
            $this->fail('a trigger / routine / event body mentions the view `' . substr((string) $hit[0], 0, 40) . '`, which calls CONVERT_TZ (its value is read when the object runs, and depends on the time-zone tables of the server: the private test server and the target differ)');
        }
        $hit = array_keys(array_intersect_key($set, $this->dmlNames));
        if ($hit !== []) {
            $this->fail('rows are written through the view `' . substr((string) $hit[0], 0, 40) . '`, which calls CONVERT_TZ (a WITH CHECK OPTION view evaluates it at import; the private test server and the target differ)');
        }
    }

    private function endStatement(): void
    {
        $this->clientDirty = false;
        $t = $this->tok;
        $over = $this->tokOverflow;
        $ovNames = $this->ovNames;
        $ovFull = $this->ovFull;
        $this->ovNames = [];
        $this->ovFull = false;
        $sel = $this->sawSelect;
        $qual = $this->sawQual;
        $semi = $this->sawSemi;
        $values = $this->sawValues;
        $insOk = $this->insDepth === 0 && !$this->insClock && $this->insPrev === 'x';
        $this->insDepth = 0;
        $this->insPrev = 's';
        $this->insClock = false;
        $this->tok = [];
        $this->tokOverflow = 0;
        $this->stmtDepth = 0;
        $this->stmtBegin = false;
        $hadCtz = $this->stmtCtz;
        $this->stmtCtz = false;
        if ($this->ctz !== null) {
            $this->ctz = null;
            $this->fail('CONVERT_TZ( is not closed before the end of the statement');
        }
        $this->sawSelect = $this->sawQual = $this->sawSemi = $this->sawValues = false;
        $this->l1 = $this->l2 = null;
        $startPos = $this->stmtPos;
        $this->stmtPos = -1;
        if ($t === []) {
            return;
        }
        $first = $t[0][0] === 'W' ? $t[0][1] : '';
        $routine = false;
        if ($first === 'CREATE') {
            $this->tableOverflow = $over;
            $routine = $this->checkCreate($t, $sel, $qual);
            [$ck, $cat] = self::createHead($t);
            if (in_array($ck, ['TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT'], true) && isset($t[$cat])) {
                // IT-RT17: the object name (and a "db". qualifier) must be one the server accepts
                if (!self::validObjectName($t[$cat]) || (($t[$cat + 1][1] ?? '') === '.' && isset($t[$cat + 2]) && !self::validObjectName($t[$cat + 2]))) {
                    $this->fail('CREATE ' . $ck . ' names an object the server refuses (empty, over 64 characters or ending in a space); that would fail AFTER the wizard\'s drop-all');
                }
            }
            if ($ovFull && in_array(self::createHead($t)[0], ['VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT'], true)) {
                $this->fail('a CREATE VIEW / TRIGGER / PROCEDURE / FUNCTION / EVENT with more than 200000 distinct names after its 4096th token is not accepted (the views it reads cannot all be recorded)');
            }
            $this->noteNames($t, $hadCtz, $ovNames, $over > 0);
        } elseif ($first === 'INSERT' || $first === 'REPLACE') {
            foreach (array_slice($t, 1, 6) as $tk) {
                $k = self::identKey($tk);
                if ($k !== null) {
                    $this->dmlNames[$k] = true;
                }
            }
        }
        if ($semi && !$routine) {
            // only possible after a DELIMITER change: a bare ";" glued into one statement hides the statements after it from this check
            $this->fail('a bare ";" inside a statement is only accepted in the body of CREATE TRIGGER/PROCEDURE/FUNCTION');
        }
        if ($semi) {
            $this->checkRoutineBlock($t, $over);
        } elseif ($routine) {
            $this->checkSimpleBody($t, $over);
        }
        switch ($first) {
            case 'SET':
                if ($over > 0) {
                    $this->fail('SET statement too long');
                }
                $this->checkSet($t);
                return;
            case 'DROP':
                $this->need($t, 1, ['TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION'], 'DROP');
                $this->needPriv(['TRIGGER' => 'TRIGGER', 'PROCEDURE' => 'ALTER ROUTINE', 'FUNCTION' => 'ALTER ROUTINE'][$t[1][1]] ?? 'DROP', 'DROP ' . $t[1][1]);
                if ($qual || $over > 0) {
                    $this->fail('a schema-qualified name (or an overlong list) in DROP');
                }
                // IT-RT10: exactly "DROP <kind> [IF EXISTS] name" (the server refuses anything else, after the earlier drops have run)
                $di = 2;
                if (($t[$di][1] ?? '') === 'IF' && ($t[$di + 1][1] ?? '') === 'EXISTS' && ($t[$di][0] ?? '') === 'W') {
                    $di += 2;
                }
                if (!isset($t[$di]) || !$this->isIdent($t[$di]) || !self::plainTableName($t[$di])) {
                    $this->fail('DROP is only accepted as "DROP <kind> [IF EXISTS] name" (a backtick name of 1 to 64 characters with no trailing space)');
                }
                // IT-RT11: DROP TABLE / VIEW accept a list ("DROP TABLE IF EXISTS a, b": the server takes it, and only with IF EXISTS, and a dump a person assembled may hold it)
                $de = $di + 1;
                if (in_array($t[1][1], ['TABLE', 'VIEW'], true) && $di === 4) {   // only with IF EXISTS: without it the second name may not exist and the server stops after the first drop
                    while (($t[$de][0] ?? '') === 'P' && ($t[$de][1] ?? '') === ',' && isset($t[$de + 1]) && $this->isIdent($t[$de + 1]) && self::plainTableName($t[$de + 1]) && !in_array($t[$de + 1][1], ['EXISTS', 'IF', 'RESTRICT', 'CASCADE', 'TEMPORARY', 'WAIT', 'NOWAIT', 'TABLE', 'VIEW', 'SELECT', 'FROM', 'WHERE'], true)) {
                        $de += 2;
                    }
                }
                $this->exactly($t, $de, 'DROP <kind> [IF EXISTS] name');
                foreach ($t as $x) {
                    if ($x[0] === 'P' && $x[1] === '.') {
                        $this->fail('a schema-qualified name in DROP');
                    }
                }
                return;
            case 'CREATE':
                return;
            case 'ALTER':
                // mysqldump writes exactly: ALTER TABLE `t` DISABLE KEYS / ENABLE KEYS
                if (count($t) !== 5 || $over > 0 || ($t[1][1] ?? '') !== 'TABLE' || !in_array($t[2][0], ['Q', 'W'], true) || !in_array($t[3][1] ?? '', ['DISABLE', 'ENABLE'], true) || ($t[4][1] ?? '') !== 'KEYS') {
                    $this->fail('ALTER is only accepted as "ALTER TABLE name DISABLE KEYS" / "ENABLE KEYS"');
                }
                $this->needPriv('ALTER', 'ALTER TABLE ... DISABLE/ENABLE KEYS');
                return;
            case 'INSERT':
            case 'REPLACE':
                $i = 1;
                while (isset($t[$i]) && $t[$i][0] === 'W' && in_array($t[$i][1], ['IGNORE', 'INTO'], true)) {
                    $i++;
                }
                $this->noQualifiedAt($t, $i);
                $this->needPriv('INSERT', $first);
                if ($first === 'REPLACE') {
                    $this->needPriv('DELETE', 'REPLACE');
                }
                if ($sel) {
                    $this->fail('SELECT inside ' . $first . ' (a backup dump only inserts literal rows)');
                }
                if (!$values) {
                    $this->fail($first . ' without VALUES (a backup dump only inserts literal rows; the SET form is refused)');
                }
                if (!$insOk) {
                    $this->fail($first . ' ... VALUES is not a complete list of row groups (a backup dump only inserts literal rows)');
                }
                if ($qual) {
                    $this->fail('a schema-qualified name inside ' . $first);
                }
                return;
            case 'LOCK':
                $this->need($t, 1, ['TABLES', 'TABLE'], 'LOCK');
                $this->needPriv('LOCK TABLES', 'LOCK TABLES');
                $this->needPriv('SELECT', 'LOCK TABLES');
                if ($qual || $over > 0) {
                    $this->fail('a schema-qualified name (or an overlong list) in LOCK TABLES');
                }
                // IT-RT10: "LOCK TABLES `a` WRITE, `b` READ LOCAL ..." and nothing else (the server refuses the rest after the drops)
                $li = 2;
                $nt = count($t);
                $lockNames = [];
                while (true) {
                    if (!isset($t[$li]) || !self::plainTableName($t[$li])) {
                        $this->fail('LOCK TABLES is only accepted as "LOCK TABLES `name` [READ [LOCAL] | [LOW_PRIORITY] WRITE], ..."');
                    }
                    // IT-RT14: a name twice in one statement is error 1066 on the server
                    $lk = strtolower(trim($t[$li][1], '`'));
                    if (isset($lockNames[$lk])) {
                        $this->fail('LOCK TABLES names `' . substr($lk, 0, 40) . '` twice (the server refuses it)');
                    }
                    $lockNames[$lk] = true;
                    $li++;
                    $hasType = in_array($t[$li][1] ?? '', ['READ', 'WRITE', 'LOW_PRIORITY'], true);
                    if (!$hasType) {
                        $this->fail('LOCK TABLES needs READ or WRITE after every table name (the server refuses it)');
                    }
                    if (($t[$li][1] ?? '') === 'READ') {
                        $li++;
                        if (($t[$li][1] ?? '') === 'LOCAL') {
                            $li++;
                        }
                    } elseif (($t[$li][1] ?? '') === 'LOW_PRIORITY' && ($t[$li + 1][1] ?? '') === 'WRITE') {
                        $li += 2;
                    } elseif (($t[$li][1] ?? '') === 'WRITE') {
                        $li++;
                    }
                    if ($li >= $nt) {
                        break;
                    }
                    if (($t[$li][1] ?? '') !== ',' || ($t[$li][0] ?? '') !== 'P') {
                        $this->fail('LOCK TABLES is only accepted as "LOCK TABLES `name` [READ [LOCAL] | [LOW_PRIORITY] WRITE], ..."');
                    }
                    $li++;
                }
                foreach ($t as $x) {
                    if ($x[0] === 'P' && $x[1] === '.') {
                        $this->fail('a schema-qualified name in LOCK TABLES');
                    }
                }
                return;
            case 'UNLOCK':
                $this->need($t, 1, ['TABLES', 'TABLE'], 'UNLOCK');
                $this->exactly($t, 2, 'UNLOCK TABLES');
                return;
            case 'START':
                $this->need($t, 1, ['TRANSACTION'], 'START');
                $this->exactly($t, 2, 'START TRANSACTION');
                return;
            case 'COMMIT':
            case 'ROLLBACK':
            case 'BEGIN':
                // IT-RT7: nothing may follow ("COMMIT AND CHAIN", "ROLLBACK TO SAVEPOINT x", "COMMIT RELEASE", "BEGIN WORK" ...): a backup writes the bare word
                $this->exactly($t, 1, $first);
                return;
        }
        $shown = $first !== '' ? $first : $t[0][1];
        $this->fail('statement type "' . substr($shown, 0, 40) . '" is not allowed in a backup dump (started on line ' . ($startPos >= 0 ? $this->lineBase + substr_count($this->buf, "\n", 0, min($startPos, strlen($this->buf))) : $this->stmtLine) . ')');
    }

    /** @param list<array{0:string,1:string}> $t IT-RT7: the statement is exactly $n tokens (nothing follows)  */
    private function exactly(array $t, int $n, string $what): void
    {
        if (count($t) !== $n) {
            $this->fail($what . ' is only accepted as exactly that statement, with nothing after it');
        }
    }

    /** @param list<array{0:string,1:string}> $t */
    private function need(array $t, int $i, array $allowed, string $what): void
    {
        if (!isset($t[$i]) || $t[$i][0] !== 'W' || !in_array($t[$i][1], $allowed, true)) {
            $this->fail("{$what} " . ($t[$i][1] ?? '') . ' is not allowed in a backup dump (only ' . implode('/', $allowed) . ')');
        }
    }

    /** The object name at index $i (a word or `name`) must not be followed by "." (db.table). IF [NOT] EXISTS is skipped. */
    private function noQualifiedAt(array $t, int $i): void
    {
        if (isset($t[$i][1]) && $t[$i][0] === 'W' && $t[$i][1] === 'IF') {
            $i++;
            if (($t[$i][1] ?? '') === 'NOT') {
                $i++;
            }
            $i++;   // EXISTS
        }
        if (($t[$i + 1][1] ?? '') === '.' && ($t[$i + 1][0] ?? '') === 'P') {
            $this->fail('a schema-qualified object name (db.table) is not allowed here');
        }
    }

    /** @param list<array{0:string,1:string}> $t */
    private function checkCreate(array $t, bool $sel, bool $qual): bool
    {
        $i = 1;
        $n = count($t);
        $definer = '';
        while ($i < $n) {
            [$ty, $tx] = $t[$i];
            if ($ty === 'W' && $tx === 'DEFINER' && ($t[$i + 1][1] ?? '') === '=') {
                // DEFINER = user@host | CURRENT_USER[()]
                $i++;
                if (($t[$i][1] ?? '') === '=') {
                    $i++;
                }
                if (($t[$i][1] ?? '') === 'CURRENT_USER') {
                    $i++;
                    if (($t[$i][1] ?? '') === '(' && ($t[$i + 1][1] ?? '') === ')') {
                        $i += 2;
                    }
                    continue;
                }
                $duser = $this->nameText($t[$i] ?? ['', '']);   // user name (word, `name` or 'string')
                $i++;
                $dhost = '';
                if (($t[$i][0] ?? '') === 'V' && $t[$i][1] === '@') {         // `user`@`host`
                    $dhost = $this->nameText($t[$i + 1] ?? ['', '']);
                    $i += 2;
                } elseif (($t[$i][0] ?? '') === 'V' && str_starts_with($t[$i][1], '@')) {   // user@host (the host lexes as a variable)
                    $dhost = substr($t[$i][1], 1);
                    $i++;
                } elseif (($t[$i][1] ?? '') === '@') {
                    $i += 2;
                }
                $definer = $duser . '@' . strtolower($dhost);
                continue;
            }
            if ($ty === 'V' && str_starts_with($tx, '@')) {   // `user`@`host` : the "@host" part lexes as a variable token
                $i++;
                continue;
            }
            if ($ty === 'P' && ($tx === '=' || $tx === '@')) {
                $i++;
                continue;
            }
            if ($ty === 'W' && in_array($tx, self::CREATE_SKIP, true)) {
                $i++;
                continue;
            }
            if (($ty === 'Q' || $ty === 'S') && $i < 12) {
                $i++;
                continue;
            }
            break;
        }
        if (!isset($t[$i]) || $t[$i][0] !== 'W' || !in_array($t[$i][1], self::OBJECTS, true)) {
            $this->fail('CREATE ' . ($t[$i][1] ?? '') . ' is not allowed in a backup dump (only table, view, trigger, procedure, function, index)');
        }
        $type = $t[$i][1];
        $this->checkObjectRights($type, $definer);
        if ($type === 'TABLE') {
            $this->needPriv('CREATE', 'CREATE TABLE');
        } elseif ($type === 'INDEX') {
            $this->needPriv('INDEX', 'CREATE INDEX');
        }
        $j = $i + 1;
        if (($t[$j][1] ?? '') === 'IF' && ($t[$j + 1][1] ?? '') === 'NOT' && ($t[$j + 2][1] ?? '') === 'EXISTS') {
            $j += 3;
        }
        if (($t[$j + 1][0] ?? '') === 'P' && ($t[$j + 1][1] ?? '') === '.') {
            $this->fail('a schema-qualified object name (db.name) is not allowed in the CREATE header');
        }
        if ($type === 'TABLE') {
            // "CREATE TABLE name (" only: no LIKE, AS, SELECT (a copy of another schema's rows) and no qualified name anywhere in the definition
            if (($t[$j + 1][0] ?? '') !== 'P' || ($t[$j + 1][1] ?? '') !== '(' || $sel || $qual) {
                $this->fail('CREATE TABLE must be "CREATE TABLE name (...)" with no LIKE / AS / SELECT / schema-qualified name');
            }
        }
        if ($type === 'TABLE') {
            if ($this->tableOverflow > 0) {
                $this->fail('a CREATE TABLE longer than 200000 tokens is not accepted (its DEFAULT / generated / CHECK expressions cannot all be checked)');
            }
            $this->checkTableExpressions($t, $j + 1);
        }
        if ($type === 'INDEX' && $qual) {
            $this->fail('a schema-qualified name in CREATE INDEX');
        }
        if ($type === 'TRIGGER' || $type === 'INDEX') {
            // CREATE TRIGGER name ... ON table: the table must not be qualified (it could attach a trigger to another schema's table)
            for ($k = $j; $k < min(count($t), $j + 12); $k++) {
                if ($t[$k][0] === 'W' && $t[$k][1] === 'ON') {
                    if (($t[$k + 2][0] ?? '') === 'P' && ($t[$k + 2][1] ?? '') === '.') {
                        $this->fail('a schema-qualified ON table is not allowed');
                    }
                    break;
                }
            }
        }

        return $type === 'TRIGGER' || $type === 'PROCEDURE' || $type === 'FUNCTION';
    }

    /**
     * IT-RT10: a CREATE TABLE expression (DEFAULT, generated column AS, CHECK, PARTITION BY) is evaluated by the server at INSERT time, so a call to
     * something environment-dependent (USER(), `CONNECTION_ID`(), `UUID_SHORT`(), VERSION(), CURRENT_USER ...) lets a dump pass the test import and fail in
     * the real one after the drop. Refused quoted or not, with or without parentheses; only name positions (REFERENCES `version` (...), a key part list
     * "KEY `k` (`version`(10))") are left alone: they sit outside an expression, which starts at DEFAULT / AS / CHECK / PARTITION and ends at the next
     * comma (or closing parenthesis) of the same level.
     *
     * @param list<array{0:string,1:string}> $t
     */
    private function checkTableExpressions(array $t, int $open): void
    {
        $n = count($t);
        $depth = 0;
        $exprAt = -1;   // the depth the current expression started at, -1 = not in an expression
        $uuidDefault = false;
        for ($k = $open; $k < $n; $k++) {
            [$ty, $tx] = $t[$k];
            if ($ty === 'P') {
                if ($tx === '(') {
                    $depth++;
                } elseif ($tx === ')') {
                    $depth--;
                    if ($exprAt >= 0 && $depth < $exprAt) {
                        $exprAt = -1;
                    }
                } elseif ($tx === ',' && $exprAt >= 0 && $depth === $exprAt) {
                    $exprAt = -1;
                }
                continue;
            }
            if ($ty === 'W' && $tx === 'DEFAULT' && $exprAt < 0) {
                // IT-RT11: "DEFAULT uuid()" / "DEFAULT (uuid_v7())" ... as the WHOLE default is a common legitimate column; the value cannot steer anything (the dump's
                // INSERTs name every value) and there is nothing to branch on. Any operator, IF()/CASE or another call around it stays refused.
                $q = $k + 1;
                $paren = ($t[$q][0] ?? '') === 'P' && ($t[$q][1] ?? '') === '(';
                if ($paren) {
                    $q++;
                }
                if (in_array(strtoupper(trim((string) ($t[$q][1] ?? ''), '`')), ['UUID_V4', 'UUID_V7'], true) && in_array($t[$q][0] ?? '', ['W', 'Q'], true)
                    && ($t[$q + 1][1] ?? '') === '(' && ($t[$q + 2][1] ?? '') === ')') {
                    $q += 3;
                    if ($paren && ($t[$q][0] ?? '') === 'P' && ($t[$q][1] ?? '') === ')') {
                        $q++;
                    } elseif ($paren) {
                        $q = -1;
                    }
                    $after = $q >= 0 ? ($t[$q] ?? ['P', ')']) : ['', ''];
                    if ($q >= 0 && (($after[0] === 'P' && in_array($after[1], [',', ')'], true)) || ($after[0] === 'W' && in_array($after[1], ['NOT', 'NULL', 'COMMENT', 'UNIQUE', 'PRIMARY', 'KEY', 'REFERENCES', 'COLLATE', 'INVISIBLE', 'WITH', 'WITHOUT'], true)))) {
                        $uuidDefault = true;
                        // the column's own name: the token after the nearest "," / "(" that opens this column definition
                        $ck = null;
                        for ($j = $k - 1, $dd = 0; $j >= 0; $j--) {
                            if ($t[$j][0] === 'P' && $t[$j][1] === ')') {
                                $dd++;
                            } elseif ($t[$j][0] === 'P' && ($t[$j][1] === '(' || $t[$j][1] === ',') && $dd === 0) {
                                $ck = isset($t[$j + 1]) ? self::identKey($t[$j + 1]) : null;
                                break;
                            } elseif ($t[$j][0] === 'P' && $t[$j][1] === '(') {
                                $dd--;
                            }
                        }
                        if ($ck !== null) {
                            $this->uuidCols[$ck] = true;
                        }
                        // IT-RT15: CHECK is no longer a keyword that may follow it; see the scan after the loop
                        $k = $q - 1;
                        continue;
                    }
                }
            }
            if ($ty === 'W' && in_array($tx, ['DEFAULT', 'AS', 'CHECK', 'PARTITION'], true) && $exprAt < 0) {
                // "DEFAULT CHARSET=utf8mb4" after the column list is a table option; harmless (no call follows) and handled the same way
                $exprAt = $tx === 'PARTITION' ? 0 : $depth;
                continue;
            }
            if ($exprAt < 0 || !in_array($ty, ['W', 'Q'], true)) {
                continue;
            }
            $name = strtoupper(trim($tx, '`'));
            if (!in_array($name, self::TABLE_EXPR_DENY, true) && !str_starts_with($name, 'WSREP_')) {
                continue;
            }
            $prev = $t[$k - 1] ?? ['', ''];
            if ($prev[0] === 'P' && $prev[1] === '.') {
                continue;   // t.`version`: a column of a table
            }
            if ($prev[0] === 'W' && in_array($prev[1], ['REFERENCES', 'TABLE', 'INTO'], true)) {
                continue;
            }
            $call = ($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === '(';
            if ($ty === 'Q' && !$call) {
                continue;   // a quoted name that is not called is a column
            }
            if ($ty === 'W' && !$call && !in_array($name, ['CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER'], true)) {
                continue;
            }
            $this->fail($name . ' in a CREATE TABLE expression (DEFAULT / generated column / CHECK) is not accepted in a backup dump (its value differs between the test import and the real one)');
        }
        if ($uuidDefault) {
            // IT-RT15: a random / time-based DEFAULT uuid_v4()/uuid_v7() "cannot steer anything" only while nothing reads the column: a CHECK or a generated column in the same
            // table can (an INSERT that omits the column then passes or fails by chance, or by when it runs), so the table may hold neither
            foreach ($t as $tk) {
                if ($tk[0] === 'W' && in_array($tk[1], ['CHECK', 'GENERATED', 'AS'], true)) {
                    $this->fail('a CREATE TABLE with a DEFAULT uuid_v4()/uuid_v7() column may not also hold a CHECK or a generated column (they could read the random value)');
                }
            }
        }
    }

    /** The text of a name token: `name` and 'name' unquoted (doubled quotes folded), a word as it is. */
    private function nameText(array $t): string
    {
        $x = $t[1] ?? '';
        if (($t[0] ?? '') === 'Q' || ($t[0] ?? '') === 'S') {
            $q = $x[0] ?? '';
            $x = str_replace([$q . $q, '\\' . $q], [$q, $q], substr($x, 1, max(0, strlen($x) - 2)));
        }

        return $x;
    }

    /**
     * IT-RT6: the real import runs as the confined restore account, not as the root of the test-import server, so a trigger / view / routine whose
     * DEFINER is another account (SET USER privilege needed) or that needs TRIGGER / CREATE VIEW / CREATE ROUTINE the account lacks fails MIDWAY, after
     * the safety backup and (restore_admin_zip.sh) after every table was dropped. Both are decided here, before anything is touched.
     */
    private function checkObjectRights(string $type, string $definer): void
    {
        if ($definer !== '' && in_array($type, ['TRIGGER', 'VIEW', 'PROCEDURE', 'FUNCTION'], true)) {
            $this->definers[$definer] = true;
        }
        if ($this->currentUser !== '' && $definer !== '' && in_array($type, ['TRIGGER', 'VIEW', 'PROCEDURE', 'FUNCTION'], true)) {
            $at = strrpos($this->currentUser, '@');
            $cur = $at === false ? $this->currentUser : substr($this->currentUser, 0, $at) . '@' . strtolower(substr($this->currentUser, $at + 1));
            if ($definer !== $cur) {
                $this->fail('the ' . strtolower($type) . ' has DEFINER ' . substr($definer, 0, 60) . ' but the restore account is ' . substr($cur, 0, 60)
                    . ' (creating it as another account needs the SET USER privilege): restore as a privileged account (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1) or remove the DEFINER from the dump; nothing was changed');
            }
        }
        if ($this->binlogNoTrust && in_array($type, ['TRIGGER', 'FUNCTION'], true)) {
            // IT-RT8: on a binlogged target with log_bin_trust_function_creators=0 an account without SUPER cannot create a trigger or a non-deterministic function
            // (ERROR 1419 / 1418); the private test server has no binlog, so the test import passed and the real import died after the drops
            $this->fail('the dump creates a ' . strtolower($type) . ', but the target server has the binary log on and log_bin_trust_function_creators=0, so the restore account (no SUPER) cannot create it'
                . ' (ERROR 1419 / 1418 after the tables were dropped): set log_bin_trust_function_creators=1, restore as a privileged account (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1) or leave the object out; nothing was changed');
        }
        if ($this->accountPrivs !== null) {
            $need = ['TRIGGER' => 'TRIGGER', 'VIEW' => 'CREATE VIEW', 'PROCEDURE' => 'CREATE ROUTINE', 'FUNCTION' => 'CREATE ROUTINE'][$type] ?? '';
            if ($need !== '' && !in_array('ALL', $this->accountPrivs, true) && !in_array($need, $this->accountPrivs, true)) {
                $this->fail('the dump creates a ' . strtolower($type) . ' but the restore account has no ' . $need . ' privilege on the target schema; grant it, restore as a privileged account (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1) or leave the object out; nothing was changed');
            }
        }
    }

    /** Words that may sit between a routine's parameter list and its body: return type, charset/collation and the characteristic clauses. */
    private const ROUTINE_HEADER_WORDS = ['RETURNS', 'UNSIGNED', 'SIGNED', 'ZEROFILL', 'CHARSET', 'CHARACTER', 'SET', 'COLLATE', 'BINARY', 'ASCII', 'UNICODE',
        'COMMENT', 'LANGUAGE', 'SQL', 'NOT', 'DETERMINISTIC', 'CONTAINS', 'NO', 'READS', 'MODIFIES', 'DATA', 'SECURITY', 'DEFINER', 'INVOKER',
        'BIT', 'BOOL', 'BOOLEAN', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INTEGER', 'BIGINT', 'DECIMAL', 'DEC', 'NUMERIC', 'FIXED', 'FLOAT',
        'DOUBLE', 'PRECISION', 'REAL', 'DATE', 'TIME', 'DATETIME', 'TIMESTAMP', 'YEAR', 'CHAR', 'VARCHAR', 'NCHAR', 'NVARCHAR', 'VARBINARY',
        'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'ENUM', 'JSON', 'LONG', 'VARYING', 'NATIONAL'];

    /**
     * IT-RT6: a trigger / routine whose body is ONE statement (no BEGIN ... END, so no ";" inside) gets the same body rules as a block: SET only assigns
     * NEW.column / @user_variable / a parameter, and no DATABASE() / USER() style function.
     *
     * @param list<array{0:string,1:string}> $t
     */
    private function checkSimpleBody(array $t, int $over): void
    {
        $n = count($t);
        if ($over > 0) {
            $this->fail('a trigger/routine statement too long');
        }
        $kind = '';
        for ($k = 1; $k < $n; $k++) {
            if ($t[$k][0] === 'W' && in_array($t[$k][1], ['TRIGGER', 'PROCEDURE', 'FUNCTION'], true)) {
                $kind = $t[$k][1];
                break;
            }
        }
        if ($kind === '') {
            return;
        }
        $locals = [];
        $bs = $k + 1;
        if ($kind === 'TRIGGER') {
            for (; $k + 2 < $n; $k++) {
                if ($t[$k][0] === 'W' && $t[$k][1] === 'FOR' && $t[$k + 1][1] === 'EACH' && $t[$k + 2][1] === 'ROW') {
                    $bs = $k + 3;
                    break;
                }
            }
            if ($bs <= $k) {
                $this->fail('a trigger without FOR EACH ROW');
            }
        } else {
            $depth = 0;
            for ($k++; $k < $n; $k++) {
                if ($t[$k][0] === 'P' && $t[$k][1] === '(') {
                    $depth++;
                } elseif ($t[$k][0] === 'P' && $t[$k][1] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($depth === 1 && in_array($t[$k][0], ['W', 'Q'], true)
                    && (($t[$k - 1][0] === 'P' && in_array($t[$k - 1][1], ['(', ','], true)) || ($t[$k - 1][0] === 'W' && in_array($t[$k - 1][1], ['IN', 'OUT', 'INOUT'], true)))) {
                    $locals[strtolower(trim($t[$k][1], '`'))] = true;
                }
            }
            $bs = $k + 1;
        }
        for ($k = $bs; $k < $n; $k++) {
            if ($t[$k][0] === 'Q' && ($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === '(' && !(($t[$k - 1][0] ?? '') === 'P' && ($t[$k - 1][1] ?? '') === '.')
                && !(($t[$k - 1][0] ?? '') === 'W' && ($t[$k - 1][1] ?? '') === 'INTO')   // IT-RT10: INSERT INTO `user` (`id`) names a table
                && in_array(strtoupper(trim($t[$k][1], '`')), self::BODY_ENV_FUNCS, true)) {
                $this->fail('a quoted environment function (' . trim($t[$k][1], '`') . '()) in a trigger/routine body is not accepted (the test import runs in a differently named schema and as another account)');
            }
            if ($t[$k][0] !== 'W') {
                continue;
            }
            if ($t[$k][1] === 'SET') {
                $this->checkBodySet($t, $k, $bs, $locals);
            } elseif (in_array($t[$k][1], ['DATABASE', 'SCHEMA'], true) && ($t[$k + 1][1] ?? '') === '(' && !$this->afterInto($t, $k)) {
                $this->fail('DATABASE() / SCHEMA() in a trigger/routine body is not accepted (the test import runs in a differently named schema)');
            } elseif (in_array($t[$k][1], ['CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER'], true) || ($t[$k][1] === 'USER' && ($t[$k + 1][1] ?? '') === '(' && !$this->afterInto($t, $k))) {
                $this->fail('a user function in a trigger/routine body is not accepted (the test import runs as another account)');
            }
        }
        if ($kind === 'TRIGGER') {
            if (($t[$bs][0] ?? '') === 'W' && in_array($t[$bs][1], ['FOLLOWS', 'PRECEDES'], true)) {
                $bs += 2;
            }
        } else {
            while ($bs < $n && $this->isRoutineHeaderToken($t, $bs)) {
                $bs++;
            }
        }
        if ($bs >= $n) {
            $this->fail('a trigger/routine without a recognised body statement');
        }
        $this->checkBodyStatements($t, $bs);
    }

    /** A token that may stand between a routine's parameter list and its body. */
    private function isRoutineHeaderToken(array $t, int $k): bool
    {
        [$ty, $tx] = $t[$k];
        $prev = $t[$k - 1][1] ?? '';
        if ($ty === 'W' && $tx === 'SET' && $prev !== 'CHARACTER' && ($t[$k + 1][1] ?? '') !== '(') {
            return false;
        }

        return $ty === 'S' || ($ty === 'P' && in_array($tx, ['(', ')', ','], true))
            || ($ty === 'W' && (in_array($tx, self::ROUTINE_HEADER_WORDS, true) || preg_match('/^\d+$/', $tx)
                || in_array($prev, ['CHARSET', 'SET', 'COLLATE'], true) && preg_match('/^[A-Z][A-Z0-9_]*$/', $tx)));
    }

    /** The only words a statement inside a trigger / routine body may start with (START and RELEASE: see checkBodyStatements). */
    private const BODY_STATEMENT_WORDS = ['BEGIN', 'END', 'DECLARE', 'SET', 'IF', 'ELSEIF', 'ELSE', 'CASE', 'WHEN', 'WHILE', 'LOOP', 'REPEAT', 'UNTIL', 'FOR', 'LEAVE',
        'ITERATE', 'RETURN', 'CALL', 'DO', 'SELECT', 'WITH', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'SIGNAL', 'RESIGNAL', 'OPEN', 'FETCH', 'CLOSE', 'COMMIT', 'ROLLBACK',
        'SAVEPOINT'];

    /**
     * Allowlist: finds every place a statement can start in the body that begins at token $bs and checks its first word. A statement starts at
     * the body, after ";", after a block BEGIN, after THEN / ELSE (outside a CASE expression), after DO / LOOP / REPEAT of a loop, after a
     * "label:" and after the condition list of DECLARE ... HANDLER FOR. Anything not recognised is refused.
     *
     * @param list<array{0:string,1:string}> $t
     */
    private function checkBodyStatements(array $t, int $bs): void
    {
        $n = count($t);
        $cases = [];    // one entry per open CASE: true = CASE statement, false = CASE expression
        $start = true;
        $head = '';
        // The END that closes a BEGIN block body (a label may follow it) is left out, so that it cannot pass for the END of a CASE left open.
        $stop = $n;
        foreach ([$n - 1, $n - 2] as $e) {
            if (($t[$bs][1] ?? '') === 'BEGIN' && ($t[$e][0] ?? '') === 'W' && $t[$e][1] === 'END') {
                $stop = $e;
                break;
            }
        }
        for ($i = $bs; $i < $stop; $i++) {
            $atStart = $start;
            $start = false;
            if ($atStart) {
                if (in_array($t[$i][0], ['W', 'Q'], true) && ($t[$i + 1][1] ?? '') === ':' && ($t[$i + 2][0] ?? '') === 'W'
                    && in_array($t[$i + 2][1], ['BEGIN', 'LOOP', 'WHILE', 'REPEAT', 'FOR'], true)) {
                    $i += 2;   // "label:"
                }
                $f = $i;
                while (($t[$f][0] ?? '') === 'P' && $t[$f][1] === '(') {
                    $f++;   // "(SELECT ...) UNION ..."
                }
                $head = ($t[$f][0] ?? '') === 'W' ? $t[$f][1] : '';
                $next = ($t[$f + 1][0] ?? '') === 'W' ? $t[$f + 1][1] : '';
                $ok = $f > $i ? ($head === 'SELECT' || $head === 'WITH')
                    : ((in_array($head, self::BODY_STATEMENT_WORDS, true) && !($head === 'SET' && $next === 'STATEMENT'))
                        || ($head === 'START' && $next === 'TRANSACTION') || ($head === 'RELEASE' && $next === 'SAVEPOINT'));
                if (!$ok) {
                    $this->fail('a statement starting with "' . substr((string) ($t[$f][1] ?? ''), 0, 40) . '" is not accepted inside a trigger/routine body');
                }
            }
            [$ty, $tx] = $t[$i];
            if ($ty === 'P' && $tx === ';') {
                $start = true;
                continue;
            }
            if ($ty !== 'W') {
                continue;
            }
            // "alias.end" is a column name; "1.end" is a number followed by the keyword. "x.case" is always a name, whatever x looks like: counting it
            // as an opening CASE would leave the later THEN / ELSE unchecked (so would "case.x", below).
            if (($t[$i - 1][1] ?? '') === '.' && ($tx === 'CASE' || ($t[$i - 2][0] ?? '') === 'Q' || (($t[$i - 2][0] ?? '') === 'W' && !ctype_digit($t[$i - 2][1][0])))) {
                continue;
            }
            $inExpression = $cases !== [] && end($cases) === false;
            switch ($tx) {
                case 'CASE':
                    // "case.x" is a name to the server too. "CASE .5 ..." stays the keyword.
                    if (($t[$i + 1][1] ?? '') !== '.' || ctype_digit((string) ($t[$i + 2][1] ?? ''))) {
                        $cases[] = $atStart;
                    }
                    break;
                case 'END':
                    $next = ($t[$i + 1][0] ?? '') === 'W' ? $t[$i + 1][1] : '';
                    if ($inExpression) {
                        array_pop($cases);
                    } elseif ($next === 'CASE') {
                        array_pop($cases);
                        $i++;
                    } elseif (in_array($next, ['IF', 'LOOP', 'WHILE', 'REPEAT', 'FOR'], true)) {
                        $i++;
                    }
                    break;
                case 'BEGIN':
                    if ($atStart) {
                        if (($t[$i + 1][1] ?? '') === 'NOT' && ($t[$i + 2][1] ?? '') === 'ATOMIC') {
                            $i += 2;
                        }
                        $start = true;
                    }
                    break;
                case 'THEN':
                case 'ELSE':
                    $start = !$inExpression;
                    break;
                case 'DO':
                    $start = !$atStart && !$inExpression;
                    break;
                case 'LOOP':
                case 'REPEAT':
                    $start = $atStart;
                    break;
                case 'HANDLER':
                    if ($head === 'DECLARE' && ($t[$i + 1][1] ?? '') === 'FOR') {
                        $j = $i + 2;
                        while ($j < $n) {
                            $w = $t[$j][1];
                            $j += $w === 'NOT' ? 2 : ($w === 'SQLSTATE' ? (($t[$j + 1][1] ?? '') === 'VALUE' ? 3 : 2) : 1);
                            if (($t[$j][1] ?? '') !== ',') {
                                break;
                            }
                            $j++;
                        }
                        $i = $j - 1;
                        $start = true;
                    }
                    break;
            }
        }
        // While a CASE expression is open, THEN / ELSE do not start a statement: one still open here means the body was not read as the server reads it.
        if ($cases !== []) {
            $this->fail('a CASE without its END in a trigger/routine body');
        }
    }

    /** IT-RT10: the word at $k is a table name: it follows INTO ("INSERT INTO user (id) ..."), so the "(" is a column list, not a call */
    private function afterInto(array $t, int $k): bool
    {
        return ($t[$k - 1][0] ?? '') === 'W' && ($t[$k - 1][1] ?? '') === 'INTO';
    }

    /** IT-RT6: the first word of a statement; a BEGIN after THEN / ELSE / DO / LOOP / REPEAT is a block only when one of these follows (an expression cannot continue with them). */
    /** IT-RT8: words that start a SET option (SET SESSION x = .., SET LOCAL ..): a local or parameter of this name never counts as an assignable variable. */
    private const SET_OPTION_WORDS = ['session', 'local', 'global', 'statement', 'names', 'charset', 'character', 'password', 'transaction', 'role', 'default', 'persist', 'persist_only'];
    private const BLOCK_FIRST_WORDS = ['DECLARE', 'SET', 'IF', 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WHILE', 'LOOP', 'REPEAT', 'CASE', 'CALL', 'LEAVE',
        'ITERATE', 'RETURN', 'SIGNAL', 'RESIGNAL', 'OPEN', 'FETCH', 'CLOSE', 'BEGIN', 'FOR', 'GET'];

    /**
     * IT-RT6: a SET inside a trigger / routine body may only assign NEW.col, a user variable (@x), a routine parameter or a variable DECLAREd in the
     * outermost block. Anything else is a system variable ("SET max_statement_time = 0" removed the pinned time limit for the rest of the import,
     * "SET default_storage_engine = 'CSV'" walked round the ENGINE list, "SET CHARACTER SET gbk" / "SET CHARSET" / "SET SESSION x" / "SET STATEMENT x=1 FOR ..."
     * the pinned session). UPDATE / INSERT / REPLACE ... SET col = value (a column list, not a variable), SIGNAL ... SET MESSAGE_TEXT and a SET data type are not assignments.
     *
     * @param list<array{0:string,1:string}> $t
     * @param array<string,true> $locals
     */
    private function checkBodySet(array $t, int $k, int $bs, array $locals): void
    {
        $n = count($t);
        $prev = $t[$k - 1] ?? ['', ''];
        if (($prev[0] === 'W' && in_array($prev[1], ['CHARACTER', 'CHARSET'], true)) || (($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === '(')) {
            return;   // "CHARACTER SET utf8" of a type, SET('a','b') type
        }
        $startsStmt = static function (int $x) use ($t): bool {
            $q = $t[$x - 1] ?? null;

            return $q === null || ($q[0] === 'P' && ($q[1] === ';' || $q[1] === ':')) || ($q[0] === 'W' && in_array($q[1], ['BEGIN', 'THEN', 'ELSE', 'DO', 'LOOP', 'REPEAT'], true));
        };
        for ($i = $k - 1; $i >= $bs; $i--) {
            if ($t[$i][0] === 'P' && $t[$i][1] === ';') {
                break;
            }
            if ($t[$i][0] === 'W' && in_array($t[$i][1], ['UPDATE', 'INSERT', 'REPLACE', 'SIGNAL', 'RESIGNAL'], true)
                && !(($t[$i + 1][0] ?? '') === 'P' && ($t[$i + 1][1] ?? '') === '(') && $startsStmt($i)) {
                return;   // "UPDATE t SET a = 1", "INSERT t SET a = 1", "SIGNAL ... SET MESSAGE_TEXT = ..." (a function INSERT(...) / REPLACE(...) does not count)
            }
        }
        $i = $k + 1;
        while ($i < $n) {
            $tk = $t[$i];
            $ok = false;
            if ($tk[0] === 'V' && strlen($tk[1]) > 1 && $tk[1][0] === '@' && $tk[1][1] !== '@') {
                $ok = true;
            } elseif ($tk[0] === 'W' || $tk[0] === 'Q') {
                $nm = strtolower(trim($tk[1], '`'));
                $ok = (in_array($nm, ['new', 'old'], true) && ($t[$i + 1][0] ?? '') === 'P' && ($t[$i + 1][1] ?? '') === '.')
                    || (isset($locals[$nm]) && !in_array($nm, self::SET_OPTION_WORDS, true));
            }
            // IT-RT8: the name must be followed by "=" or ":=" (or, for NEW / OLD, ".column ="): "SET session max_statement_time = 0" with a DECLAREd
            // local called "session" is a SET SESSION of a system variable to the server, not an assignment to the local
            if ($ok) {
                $j = $i + 1;
                if (in_array(strtolower(trim($tk[1], '`')), ['new', 'old'], true) && $tk[0] !== 'V') {
                    $j = $i + 3;   // NEW . column
                } elseif ($tk[0] !== 'V' && ($t[$i + 1][0] ?? '') === 'P' && ($t[$i + 1][1] ?? '') === '.') {
                    $j = $i + 3;   // IT-RT10: a field of a DECLAREd ROW variable ("SET r.a = 1")
                }
                $nx = $t[$j] ?? ['', ''];
                $ok = $nx[0] === 'P' && ($nx[1] === '=' || ($nx[1] === ':' && ($t[$j + 1][0] ?? '') === 'P' && ($t[$j + 1][1] ?? '') === '='));
            }
            if (!$ok) {
                $this->fail('SET of "' . substr($tk[1], 0, 40) . '" inside a trigger/routine body is not accepted: only NEW.column, @user_variable, a parameter or a variable DECLAREd in the outermost block may be assigned (a system variable, SET STATEMENT, SET CHARACTER SET / CHARSET changes the import session for everything after it)');
            }
            $d = 0;
            for ($i++; $i < $n; $i++) {
                if ($t[$i][0] === 'P') {
                    if ($t[$i][1] === '(') {
                        $d++;
                    } elseif ($t[$i][1] === ')') {
                        $d--;
                    } elseif ($t[$i][1] === ';') {
                        return;
                    } elseif ($t[$i][1] === ',' && $d <= 0) {
                        break;
                    }
                }
            }
            $i++;
        }
    }

    /**
     * IT-RT4 (IT-DELTA-10): a CREATE TRIGGER/PROCEDURE/FUNCTION chunk that contains a bare ";" (only possible under DELIMITER $$ / ;;) is sent by
     * the client as one packet with multi-statements on, so a ";" the SERVER reads as the end of the CREATE starts a new, unchecked statement.
     * Accept a ";" only inside one BEGIN ... END block that starts right after the header and ends the chunk. The header (after the parameter
     * list or FOR EACH ROW) may hold only type / characteristic words, so no single-statement body can end early; every BEGIN must sit where
     * only a block can start (a "BEGIN" after an expression is an alias to the server); END IF / LOOP / WHILE / REPEAT do not close the block;
     * CASE opens, END closes (END CASE once).
     *
     * @param list<array{0:string,1:string}> $t
     */
    private function checkRoutineBlock(array $t, int $over): void
    {
        $why = 'a ";" inside a trigger/routine is only accepted in one BEGIN ... END block that starts right after the header and ends the statement';
        $n = count($t);
        if ($over > 0) {
            $this->fail($why . ' (statement too long)');
        }
        $kind = '';
        $k = 1;
        for (; $k < $n; $k++) {
            if ($t[$k][0] === 'W' && in_array($t[$k][1], ['TRIGGER', 'PROCEDURE', 'FUNCTION'], true)) {
                $kind = $t[$k][1];
                break;
            }
        }
        if ($kind === '') {
            $this->fail($why);
        }
        $bs = -1;
        $locals = [];   // IT-RT6: lower-cased names SET may assign inside the body (routine parameters, DECLAREs of the outermost block)
        if ($kind === 'TRIGGER') {
            for ($k = 1; $k + 2 < $n; $k++) {
                if ($t[$k][1] === 'FOR' && $t[$k + 1][1] === 'EACH' && $t[$k + 2][1] === 'ROW' && $t[$k][0] === 'W') {
                    $bs = $k + 3;
                    break;
                }
            }
            if ($bs < 0 || ($t[$bs][1] ?? '') !== 'BEGIN' || ($t[$bs][0] ?? '') !== 'W') {
                $this->fail($why);
            }
            for ($k = 1; $k < $bs; $k++) {
                if ($t[$k][0] === 'P' && $t[$k][1] === ';') {
                    $this->fail($why);
                }
            }
        } else {
            // name, optional IF NOT EXISTS, then "(" params ")"
            $k++;
            if (($t[$k][1] ?? '') === 'IF' && ($t[$k + 1][1] ?? '') === 'NOT' && ($t[$k + 2][1] ?? '') === 'EXISTS') {
                $k += 3;
            }
            $k++;   // the name
            if (($t[$k][0] ?? '') !== 'P' || ($t[$k][1] ?? '') !== '(') {
                $this->fail($why);
            }
            $depth = 0;
            for (; $k < $n; $k++) {
                if ($t[$k][0] === 'P' && $t[$k][1] === '(') {
                    $depth++;
                } elseif ($t[$k][0] === 'P' && $t[$k][1] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($t[$k][0] === 'P' && $t[$k][1] === ';') {
                    $this->fail($why);
                } elseif ($depth === 1 && in_array($t[$k][0], ['W', 'Q'], true)
                    && (($t[$k - 1][0] === 'P' && in_array($t[$k - 1][1], ['(', ','], true)) || ($t[$k - 1][0] === 'W' && in_array($t[$k - 1][1], ['IN', 'OUT', 'INOUT'], true)))) {
                    $locals[strtolower(trim($t[$k][1], '`'))] = true;   // a parameter name
                }
            }
            for ($k++; $k < $n; $k++) {
                [$ty, $tx] = $t[$k];
                if ($ty === 'W' && $tx === 'BEGIN') {
                    $bs = $k;
                    break;
                }
                if (in_array($ty, ['W', 'Q'], true) && ($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === ':' && ($t[$k + 2][0] ?? '') === 'W' && ($t[$k + 2][1] ?? '') === 'BEGIN') {
                    $k++;   // "label: BEGIN" (the label is a name, the colon cannot start anything else here)
                    continue;
                }
                if (!$this->isRoutineHeaderToken($t, $k)) {
                    $this->fail($why . ' (unexpected "' . substr($tx, 0, 30) . '" between the parameter list and BEGIN)');
                }
            }
            if ($bs < 0) {
                $this->fail($why);
            }
        }
        // IT-RT5: the structure is decided by statement POSITION only, never by guessing what an identifier is. BEGIN opens a block only as the
        // first body token, or at the start of a statement (right after a ";" or after "label:"), or as the statement of a DECLARE ... HANDLER FOR
        // <conditions> clause. END closes a block only at the start of a statement (right after a ";", or right after the BEGIN it closes) and not
        // when END IF / LOOP / WHILE / REPEAT / CASE follows. Everywhere else BEGIN / END are aliases or names to the server ("SELECT 1 end",
        // "FROM found begin", "CASE WHEN 1 THEN begin ELSE 2 END"), so they never change the depth. Nested blocks in other positions
        // (IF .. THEN BEGIN, ELSE BEGIN) are refused rather than guessed.
        $depth = 0;
        $scopes = [];   // IT-RT8: depth => DECLAREd names of the block open at that depth
        $opened = [$bs => true];
        $ss = $bs + 1;   // index of the first token of the current statement
        for ($k = $bs; $k < $n; $k++) {
            [$ty, $tx] = $t[$k];
            $prevT = $t[$k - 1] ?? ['', ''];
            $prevIsSemi = $prevT[0] === 'P' && $prevT[1] === ';';
            // IT-RT6: a statement starts after ";", after a BEGIN this scan opened, and after THEN / ELSE / DO / LOOP / REPEAT of a flow-control statement
            $startsAt = static fn (int $x): bool => $x >= 0 && isset($t[$x])
                && (($t[$x][0] === 'P' && $t[$x][1] === ';') || isset($opened[$x]) || ($t[$x][0] === 'W' && in_array($t[$x][1], ['THEN', 'ELSE', 'DO', 'LOOP', 'REPEAT'], true)));
            if ($ty === 'W' && $tx === 'BEGIN') {
                if (($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === ':') {
                    $this->fail($why . ' (a label named BEGIN)');
                }
                if ($k !== $bs) {
                    $labelled = $prevT[0] === 'P' && $prevT[1] === ':' && in_array($t[$k - 2][0] ?? '', ['W', 'Q'], true) && $startsAt($k - 3);
                    // IF .. THEN BEGIN / ELSE BEGIN / WHILE .. DO BEGIN / LOOP BEGIN / REPEAT BEGIN: a real block only when a statement keyword follows,
                    // which no expression can ("CASE WHEN 1 THEN begin ELSE 2 END", "THEN begin + 1", "THEN begin END" stay aliases)
                    $afterKw = $prevT[0] === 'W' && in_array($prevT[1], ['THEN', 'ELSE', 'DO', 'LOOP', 'REPEAT'], true)
                        && ($t[$k + 1][0] ?? '') === 'W' && in_array($t[$k + 1][1], self::BLOCK_FIRST_WORDS, true);
                    if (!$prevIsSemi && !$labelled && !$afterKw && !isset($opened[$k - 1]) && !$this->isHandlerBlockStart($t, $ss, $k)) {
                        $this->fail($why . ' (a BEGIN that is not at the start of a statement, which a server may read as an alias)');
                    }
                    $opened[$k] = true;
                }
                $depth++;
                $scopes[$depth] = [];
                $ss = $k + 1;
            } elseif ($ty === 'W' && $tx === 'DECLARE' && $depth >= 1 && ($prevIsSemi || isset($opened[$k - 1]))) {
                // IT-RT8: names a SET may assign: the DECLAREs of every block that is still open (a scope per BEGIN, dropped at its END). Only a name
                // declared WITH A DATA TYPE counts: DECLARE x CONDITION FOR ... / CURSOR FOR ... / HANDLER are not variables ("SET x = 0" would then be
                // a system variable of that name, which is how max_statement_time was switched off)
                $m = $k + 1;
                if (!in_array($t[$m][1] ?? '', ['CONTINUE', 'EXIT', 'UNDO'], true)) {
                    $names = [];
                    while (isset($t[$m]) && in_array($t[$m][0], ['W', 'Q'], true)) {
                        $names[] = strtolower(trim($t[$m][1], '`'));
                        if (($t[$m + 1][0] ?? '') === 'P' && ($t[$m + 1][1] ?? '') === ',') {
                            $m += 2;
                            continue;
                        }
                        break;
                    }
                    if (!in_array($t[$m + 1][1] ?? '', ['CONDITION', 'CURSOR', 'HANDLER'], true)) {
                        foreach ($names as $nm) {
                            $scopes[$depth][$nm] = true;
                        }
                    }
                }
            } elseif ($ty === 'Q' && ($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === '(' && !($prevT[0] === 'P' && $prevT[1] === '.')
                && !($prevT[0] === 'W' && $prevT[1] === 'INTO')   // IT-RT10: INSERT INTO `user` (`id`) names a table
                && in_array(strtoupper(trim($tx, '`')), self::BODY_ENV_FUNCS, true)) {
                $this->fail($why . ' (a quoted environment function ' . trim($tx, '`') . '() in a body: the test import runs in another schema and as another account)');
            } elseif ($ty === 'W' && $tx === 'SET') {
                $visible = $locals;
                foreach ($scopes as $sc) {
                    $visible += $sc;
                }
                $this->checkBodySet($t, $k, $bs, $visible);
            } elseif ($ty === 'W' && in_array($tx, ['DATABASE', 'SCHEMA'], true) && ($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === '(' && !$this->afterInto($t, $k)) {
                $this->fail($why . ' (DATABASE() / SCHEMA() in a body: the test import runs in a differently named schema, so a body could behave differently there)');
            } elseif ($ty === 'W' && (in_array($tx, ['CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER'], true) || ($tx === 'USER' && ($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === '(' && !$this->afterInto($t, $k)))) {
                $this->fail($why . ' (a user function in a body: the test import runs as another account, so a body could behave differently there)');
            } elseif ($ty === 'W' && $tx === 'END') {
                $closes = ($prevIsSemi || isset($opened[$k - 1]))
                    && !(in_array($t[$k + 1][1] ?? '', ['IF', 'LOOP', 'WHILE', 'REPEAT', 'CASE', 'FOR'], true) && ($t[$k + 1][0] ?? '') === 'W');
                if (!$closes) {
                    continue;
                }
                unset($scopes[$depth]);
                $depth--;
                if ($depth < 0) {
                    $this->fail($why);
                }
                if ($depth === 0) {
                    $rest = $n - $k - 1;
                    if ($rest > 1 || ($rest === 1 && !in_array($t[$k + 1][0], ['W', 'Q'], true))) {
                        $this->fail($why . ' (text after the closing END)');
                    }
                    $this->checkBodyStatements($t, $bs);
                    return;
                }
                $ss = $k + 1;
            } elseif ($ty === 'P' && $tx === ';') {
                if ($depth === 0) {
                    $this->fail($why);
                }
                $ss = $k + 1;
            }
        }
        $this->fail($why . ' (no closing END)');
    }

    /**
     * DECLARE (CONTINUE|EXIT|UNDO) HANDLER FOR <condition list> BEGIN: the statement starting at $ss begins with DECLARE, has HANDLER FOR, and
     * everything between FOR and the BEGIN at $k is a condition list (numbers, SQLSTATE [VALUE] 'xxxxx', names, SQLWARNING, SQLEXCEPTION,
     * NOT FOUND, commas), so the BEGIN after it is the handler's statement, not an alias.
     *
     * @param list<array{0:string,1:string}> $t
     */
    private function isHandlerBlockStart(array $t, int $ss, int $k): bool
    {
        if (($t[$ss][0] ?? '') !== 'W' || $t[$ss][1] !== 'DECLARE') {
            return false;
        }
        $h = -1;
        for ($i = $ss + 1; $i < $k && $i <= $ss + 4; $i++) {
            if ($t[$i][0] === 'W' && $t[$i][1] === 'HANDLER' && ($t[$i + 1][0] ?? '') === 'W' && ($t[$i + 1][1] ?? '') === 'FOR') {
                $h = $i + 2;
                break;
            }
        }
        if ($h < 0 || $h >= $k) {
            return false;
        }
        $expectItem = true;   // an item (or a continuation word) may come next; after an item only "," may follow
        for ($i = $h; $i < $k; $i++) {
            [$ty, $tx] = $t[$i];
            if ($ty === 'P' && $tx === ',') {
                if ($expectItem) {
                    return false;
                }
                $expectItem = true;
                continue;
            }
            if ($ty === 'W' && in_array($tx, ['SQLSTATE', 'VALUE', 'NOT'], true)) {
                continue;   // modifiers of the item that follows
            }
            if ($ty === 'S' || $ty === 'Q' || ($ty === 'W' && preg_match('/^[A-Z0-9_]+$/', $tx))) {
                if (!$expectItem && !($ty === 'W' && $tx === 'FOUND') && !($t[$i - 1][0] === 'W' && in_array($t[$i - 1][1], ['SQLSTATE', 'VALUE', 'NOT'], true))) {
                    return false;
                }
                $expectItem = false;
                continue;
            }
            return false;
        }

        return !$expectItem;
    }

    /** @param list<array{0:string,1:string}> $t */
    private function checkSet(array $t): void
    {
        $i = 1;
        $n = count($t);
        if (($t[1][1] ?? '') === 'NAMES' || (($t[1][1] ?? '') === 'CHARACTER' && ($t[2][1] ?? '') === 'SET')) {
            $i = ($t[1][1] === 'NAMES') ? 2 : 3;
            if (($t[$i][0] ?? '') === 'V') {
                $this->fail('SET NAMES from a variable is not accepted');
            }
            $this->charsetValue($t[$i] ?? ['', '']);
            $i++;
            if (($t[$i][1] ?? '') === 'COLLATE') {
                if (($t[$i + 1][0] ?? '') !== 'W' || !preg_match('/^[A-Z][A-Z0-9_]*$/', $t[$i + 1][1])) {
                    $this->fail('an unusual collation in SET NAMES');
                }
                $this->collationValue($t[$i + 1][1]);
                $i += 2;
            }
            if ($i < $n) {
                $this->fail('unexpected text after SET NAMES');
            }
            return;
        }
        while ($i < $n) {
            $name = '';
            $userVar = '';
            if ($t[$i][0] === 'V') {
                $v = $t[$i][1];
                if (str_starts_with($v, '@@')) {
                    $name = strtoupper(substr($v, 2));
                    $name = preg_replace('/^(SESSION|LOCAL)\./', '', $name) ?? '';
                    if (str_contains($name, '.')) {
                        $this->fail('SET of a global or qualified variable (' . substr($v, 0, 40) . ') is not allowed');
                    }
                } else {
                    $name = '@';
                    $userVar = strtolower($v);
                }
            } elseif ($t[$i][0] === 'W') {
                $name = $t[$i][1];
                if (($name === 'SESSION' || $name === 'LOCAL') && isset($t[$i + 1]) && $t[$i + 1][0] === 'W') {
                    $i++;
                    $name = $t[$i][1];
                }
            }
            if ($name !== '@' && !in_array($name, self::SAFE_VARS, true)) {
                $this->fail('SET of "' . substr($t[$i][1], 0, 40) . '" is not allowed in a backup dump');
            }
            if ($name === 'SQL_LOG_BIN' && $this->accountPrivs !== null) {
                $this->fail('SET SQL_LOG_BIN needs SUPER / BINLOG ADMIN, which a restore account limited to the target schema does not have (the real import would stop here, after the drop); restore as a privileged account (RIVETIT_RESTORE_ALLOW_PRIVILEGED=1) or remove the line; nothing was changed');
            }
            $i++;
            if (($t[$i][1] ?? '') === ':') {
                $i++;
            }
            if (($t[$i][1] ?? '') !== '=') {
                $this->fail('malformed SET statement');
            }
            $i++;
            if (!isset($t[$i])) {
                $this->fail('malformed SET statement');
            }
            [$vt, $vx] = $t[$i];
            $restore = in_array($name, self::SYSVAR_RESTORE, true);
            if ($vt === 'V') {
                if (str_starts_with($vx, '@@')) {
                    $src = preg_replace('/^(SESSION|LOCAL)\./', '', strtoupper(substr($vx, 2))) ?? '';
                    if (str_contains($src, '.') || !in_array($src, self::SAFE_VARS, true) || (($restore || $name === 'TIME_ZONE') && $src !== $name)) {
                        $this->fail('SET from the variable ' . substr($vx, 0, 40) . ' is not accepted');
                    }
                    if ($userVar !== '' && $src === 'TIME_ZONE') {
                        // IT-RT14: SET @OLD_TIME_ZONE=@@TIME_ZONE; only such a variable may be handed back to TIME_ZONE
                        if (isset($this->bodyVars[$userVar])) {
                            $this->fail('the user variable ' . substr($userVar, 0, 40) . ' is also used inside a trigger/routine body, so it cannot hold the saved time zone');
                        }
                        $this->tzSaved[$userVar] = true;
                        $userVar = '';
                    }
                    if ($userVar !== '' && in_array($src, self::SYSVAR_RESTORE, true)) {
                        if (isset($this->bodyVars[$userVar])) {
                            $this->fail('the user variable ' . substr($userVar, 0, 40) . ' is also used inside a trigger/routine body, so it cannot hold a saved system variable');
                        }
                        $this->prov[$userVar] = $src;
                        $userVar = '';
                    }
                } else {
                    // a user variable: for a sensitive system variable it must be one loaded from that same system variable earlier in this dump
                    if ($restore && ($this->prov[strtolower($vx)] ?? '') !== $name) {
                        $this->fail($name . ' may only be set to a literal or to a user variable saved from @@' . strtolower($name) . ' earlier in the dump');
                    }
                    if ($name === 'TIME_ZONE' && !isset($this->tzSaved[strtolower($vx)])) {
                        $this->fail('TIME_ZONE may only be set to \'+00:00\' or to a user variable saved from @@time_zone earlier in the dump');
                    }
                    // user variable = user variable: no provenance is carried over, and the target loses the one it had (IT-RT5: it used to keep it)
                }
            } elseif ($vt === 'S') {
                if (!preg_match('/^(\'|")[A-Za-z0-9_,:+\-\/ .]*\1$/', $vx)) {
                    $this->fail('an unusual string value in SET is not accepted');
                }
                if (preg_match('/ANSI|ORACLE|DB2|MSSQL|POSTGRES|MAXDB|NO_BACKSLASH/i', $vx)) {
                    $this->fail('a value that could change quoting or escaping is not accepted in SET');
                }
                if ($name === 'TIME_ZONE' && $vx !== "'+00:00'" && $vx !== '"+00:00"') {
                    // IT-RT14: 'SYSTEM' follows the server's OS zone, a named zone needs the zone tables: the test server and the target differ. mysqldump writes '+00:00' (its --tz-utc)
                    $this->fail('TIME_ZONE may only be set to \'+00:00\' (or restored from the variable that saved it), not ' . substr($vx, 0, 40));
                }
                if ($name === 'SQL_MODE') {
                    // IT-RT5: an allowlist of mode names (an unknown or future mode could change how the server reads quotes or backslashes)
                    foreach (explode(',', strtoupper(trim($vx, '\'"'))) as $mode) {
                        if ($mode !== '' && !in_array(trim($mode), self::SAFE_MODES, true)) {
                            $this->fail('SQL mode "' . substr($mode, 0, 40) . '" is not on the list a backup dump may set');
                        }
                    }
                }
                if (str_starts_with($name, 'CHARACTER_SET')) {
                    $this->charsetValue($t[$i], true);
                }
                if ($name === 'COLLATION_CONNECTION') {
                    $this->collationValue($t[$i][1], true);
                }
            } elseif ($vt === 'W') {
                if ($name === 'TIME_ZONE') {
                    $this->fail('TIME_ZONE may only be set to \'+00:00\' (or restored from the variable that saved it)');
                }
                if ($name === 'COLLATION_CONNECTION') {
                    $this->collationValue($vx, true);
                } elseif (str_starts_with($name, 'CHARACTER_SET')) {
                    $this->charsetValue($t[$i], true);
                } elseif (!preg_match('/^(ON|OFF|TRUE|FALSE|NULL|DEFAULT|\d+|[A-Z][A-Z0-9_]*)$/', $vx)) {
                    $this->fail('an unusual value in SET is not accepted (hex and bit literals are refused)');
                }
                if ($name === 'SQL_MODE') {
                    $this->fail('SQL_MODE may only be set to a plain string literal');
                }
            } elseif ($vt === 'P' && $vx === '-' && ($t[$i + 1][0] ?? '') === 'W' && ctype_digit($t[$i + 1][1])) {
                if ($name === 'TIME_ZONE') {
                    $this->fail('TIME_ZONE may only be set to \'+00:00\' (or restored from the variable that saved it), not a number');   // IT-RT15: SET time_zone = -5 passed here and the server refuses it
                }
                if ($restore) {
                    // IT-RT6: "SET SQL_MODE = -1" (and a negative character set / collation id) skipped every check of the value
                    $this->fail($name . ' may only be set to a plain string literal or a saved user variable');
                }
                $i++;
            } else {
                $this->fail('an unusual value in SET is not accepted');
            }
            if ($userVar !== '') {
                unset($this->prov[$userVar], $this->tzSaved[$userVar]);   // overwritten with something that is not a saved system variable
            }
            $i++;
            if ($i < $n) {
                if ($t[$i][1] !== ',') {
                    $this->fail('malformed SET statement');
                }
                $i++;
            }
        }
    }

    /** IT-RT6: a collation implies a character set; only the utf8 family, ascii and binary ones are accepted (28 / gbk_chinese_ci made a gbk session). */
    private function collationValue(string $v, bool $latin1 = false): void
    {
        $v = strtolower(trim($v, "'\" `"));
        if (!preg_match($latin1 ? '/^(utf8mb4|utf8mb3|utf8|ascii|binary|latin1)(_[a-z0-9_]+)?$/' : '/^(utf8mb4|utf8mb3|utf8|ascii|binary)(_[a-z0-9_]+)?$/', $v)) {
            $this->fail('collation "' . substr($v, 0, 30) . '" is not accepted (only utf8 / utf8mb3 / utf8mb4 / ascii / binary collations)');
        }
    }

    /** @param array{0:string,1:string} $t */
    private function charsetValue(array $t, bool $latin1 = false): void
    {
        $v = strtoupper(trim($t[1], "'\" `"));
        // IT-RT7: "SET character_set_client = latin1" is what mariadb-dump writes around a view / trigger / routine that was created over a latin1 client
        // connection (a legitimate backup that was refused). latin1 is a single-byte set in which a quote, a backslash and "*/" are only themselves, and
        // a byte >= 0x80 outside a string or `name` (where latin1 reads 0xA0 as a blank) is refused by the scan anyway. SET NAMES stays utf8-only.
        if (!in_array($v, self::SAFE_CHARSETS, true) && !($latin1 && $v === 'LATIN1')) {
            $this->fail('character set "' . substr($v, 0, 20) . '" is not accepted (multi-byte sets can hide a backslash)');
        }
    }
}

/**
 * IT-RT6: is this restore account confined to the target schema? Judged from SHOW GRANTS FOR CURRENT_USER() as an ALLOWLIST of exact shapes, never as
 * "no line matches ON *.*" (a role, a wildcard schema, the mysql schema and a global GRANT OPTION all slipped through that):
 *   GRANT USAGE ON *.* TO ...                      (no WITH GRANT OPTION)
 *   GRANT <privileges> ON `<target>`.* | `<target>`.`t` | PROCEDURE/FUNCTION `<target>`.`r` TO ...   (the target schema, spelled exactly; no GRANT OPTION)
 * Everything else is refused: any role line, PROXY, a grant on another schema or on a pattern ("%" always; an unescaped "_" only when no other existing
 * schema matches it), a global privilege. Returns the schema privileges of the account for the DEFINER / object-privilege check of the dump.
 */
final class RivetRestoreAccount
{
    /**
     * @param list<string> $grants   lines of SHOW GRANTS
     * @param list<string> $schemas  names of the schemas that exist on the target server (as the account sees them)
     * @return array{0:?string,1:list<string>} [reason it is not confined or null, upper-case privileges it holds on the target schema ("ALL" for all)]
     */
    public static function judge(array $grants, string $db, array $schemas): array
    {
        $privs = [];
        foreach ($grants as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^GRANT (.+?) ON (?:(TABLE|PROCEDURE|FUNCTION|PACKAGE BODY|PACKAGE) )?(\*\.\*|`(?:[^`]|``)+`\.(?:\*|`(?:[^`]|``)+`)) TO (.*)$/s', $line, $m)) {
                return ['the account holds a role, proxy or other grant that is not a plain grant on the application schema (' . self::quoteGrant($line) . ')', []];
            }
            [, $plist, , $obj, $tail] = $m;
            if (stripos($tail, 'WITH GRANT OPTION') !== false || preg_match('/(^|,)\s*GRANT OPTION\s*(,|$)/i', $plist)) {
                return ['the account has GRANT OPTION (' . self::quoteGrant($line) . ')', []];
            }
            if ($obj === '*.*') {
                if (strtoupper(trim($plist)) !== 'USAGE') {
                    return ['the restore account has server-wide privileges (' . substr(preg_replace('/\s+/', ' ', $plist) ?? '', 0, 60) . ' ON *.*)', []];
                }
                continue;
            }
            if (!preg_match('/^`((?:[^`]|``)+)`\.(\*|`(?:[^`]|``)+`)$/', $obj, $om)) {
                return ['unrecognised grant (' . self::quoteGrant($line) . ')', []];
            }
            $schema = str_replace('``', '`', $om[1]);
            $why = self::schemaMatches($schema, $db, $schemas);
            if ($why !== null) {
                return ['the account has privileges beyond the application schema (' . $why . ')', []];
            }
            if ($om[2] === '*' && ($m[2] ?? '') === '') {
                foreach (explode(',', $plist) as $pv) {
                    $pv = strtoupper(trim((string) preg_replace('/\s*\(.*$/', '', $pv)));
                    $privs[] = $pv === 'ALL PRIVILEGES' || $pv === 'ALL' ? 'ALL' : $pv;
                }
            }
        }

        return [null, array_values(array_unique($privs))];
    }

    /** IT-RT8: the part of a SHOW GRANTS line that may be shown in a message: "GRANT <privs> ON <object>", never the grantee or its IDENTIFIED BY PASSWORD hash. */
    private static function quoteGrant(string $line): string
    {
        $cut = preg_split('/\s+TO\s+/i', $line, 2);

        return substr((string) ($cut[0] ?? ''), 0, 60);
    }

    /** null when the (possibly escaped / patterned) grant schema is exactly the target; otherwise why not. */
    private static function schemaMatches(string $spec, string $db, array $schemas): ?string
    {
        $lit = '';
        $wild = false;
        $re = '';
        $n = strlen($spec);
        for ($i = 0; $i < $n; $i++) {
            $c = $spec[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $c = $spec[++$i];
                $lit .= $c;
                $re .= preg_quote($c, '/');
            } elseif ($c === '%') {
                return 'a "%" pattern schema `' . substr($spec, 0, 40) . '`';
            } elseif ($c === '_') {
                $wild = true;
                $lit .= $c;
                $re .= '.';
            } else {
                $lit .= $c;
                $re .= preg_quote($c, '/');
            }
        }
        if ($lit !== $db) {
            return 'schema `' . substr($spec, 0, 40) . '` is not `' . substr($db, 0, 40) . '`';
        }
        if ($wild) {
            // an unescaped "_" matches any one character: fine only while no OTHER schema on the server fits the pattern
            foreach ($schemas as $sc) {
                $sc = trim($sc);
                if ($sc !== '' && $sc !== $db && preg_match('/^' . $re . '$/s', $sc)) {
                    return 'the pattern `' . substr($spec, 0, 40) . '` also matches the schema `' . substr($sc, 0, 40) . '` (write the grant with an escaped underscore)';
                }
            }
        }

        return null;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    ini_set('memory_limit', '512M');
    $deny = [];
    $path = '';
    $serverVersion = '';
    $currentUser = '';
    $privs = null;
    $checkAccount = false;
    $targetDb = '';
    $definersFile = '';
    $binlogNoTrust = false;
    $ownSchema = '';
    $ownCi = false;
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--own-schema=')) {
            $ownSchema = substr($arg, 13);   // IT-RT14: the target's own schema: nameable in a CREATE VIEW only, exact spelling
        } elseif ($arg === '--own-schema-ci') {
            $ownCi = true;
        } elseif ($arg === '--check-account') {
            $checkAccount = true;
        } elseif (str_starts_with($arg, '--target-db=')) {
            $targetDb = substr($arg, 12);
        } elseif (str_starts_with($arg, '--server-version=')) {
            $serverVersion = substr($arg, 17);
        } elseif ($arg === '--binlog-no-trust') {
            $binlogNoTrust = true;
        } elseif (str_starts_with($arg, '--definers-file=')) {
            $definersFile = substr($arg, 16);
        } elseif (str_starts_with($arg, '--current-user=')) {
            $currentUser = substr($arg, 15);
        } elseif (str_starts_with($arg, '--account-privs=')) {
            $privs = array_values(array_filter(explode(',', substr($arg, 16)), static fn ($x) => $x !== ''));
        } elseif (str_starts_with($arg, '--deny-schemas-file=')) {
            $df = substr($arg, 20);
            $lines = @file($df, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                fwrite(STDERR, "cannot read the schema list {$df}\n");
                exit(1);
            }
            $deny = array_merge($deny, $lines);
        } elseif ($path === '') {
            $path = $arg;
        }
    }
    if ($path === '') {
        fwrite(STDERR, "usage: php sql_dump_filter.php [--deny-schemas-file=<file>] <file|->\n");
        exit(1);
    }
    $fh = $path === '-' ? STDIN : @fopen($path, 'rb');
    if (!is_resource($fh)) {
        fwrite(STDERR, "cannot read {$path}\n");
        exit(1);
    }
    try {
        if ($checkAccount) {
            // --check-account --target-db=DB [--deny-schemas-file=<schemas the account sees>] <file with SHOW GRANTS lines>
            [$why, $got] = RivetRestoreAccount::judge((array) file($path, FILE_IGNORE_NEW_LINES), $targetDb, $deny);
            if ($why !== null) {
                fwrite(STDERR, $why . "\n");
                exit(3);
            }
            echo 'PRIVS=' . implode(',', $got) . "\n";
            exit(0);
        }
        $filter = new RivetSqlDumpFilter($deny, $serverVersion, $currentUser, $privs);
        $filter->setBinlogNoTrust($binlogNoTrust);
        if ($ownSchema !== '') {
            $filter->setOwnSchema($ownSchema, $ownCi);
        }
        $filter->run($fh);
        if ($definersFile !== '' && @file_put_contents($definersFile, implode("\n", $filter->definers()) . "\n") === false) {
            fwrite(STDERR, "cannot write {$definersFile}\n");
            exit(1);
        }
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'REFUSED: ' . $e->getMessage() . "\n");
        exit(3);
    }
    exit(0);
}
