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
 * Usage:   php sql_dump_filter.php [--deny-schemas-file=<file>] <file>        (or "-" for stdin)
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
        'EXECUTE', 'GLOBAL', 'SHUTDOWN', 'KILL', 'INSTALL', 'UNINSTALL', 'LOAD', 'RENAME', 'SONAME', 'PERSIST', 'PERSIST_ONLY', 'SLEEP', 'BENCHMARK', 'GET_LOCK'];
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

    /** @param list<string> $denySchemas existing schema names (any case) that bodies must not reference */
    public function __construct(array $denySchemas = [])
    {
        foreach (array_merge(self::ALWAYS_DENIED_SCHEMAS, $denySchemas) as $n) {
            $n = strtolower(trim((string) $n));
            if ($n !== '') {
                $this->deny[$n] = true;
            }
        }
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
        throw new RuntimeException('line ' . $this->line() . ': ' . $why);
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
        $this->endStatement();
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
                $this->lineClean = false;
                $p += $dl;
                $this->endStatement();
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
                    $this->fail('a comment inside an executable comment');
                }
                if (substr($b, $p, strlen(self::SANDBOX_COMMENT)) === self::SANDBOX_COMMENT) {
                    $p += strlen(self::SANDBOX_COMMENT);   // mariadb-dump's first line, a comment on every server
                    continue;
                }
                if (substr($b, $p, strlen(self::SANDBOX_COMMENT_OLD)) === self::SANDBOX_COMMENT_OLD) {
                    $p += strlen(self::SANDBOX_COMMENT_OLD);   // the same line as mid-2024 mariadb-dump releases (10.11.8 / 11.4.2) wrote it, without the "M"
                    continue;
                }
                $a = $b[$p + 2] ?? '';
                if ($a === '!' || ($a === 'M' && ($b[$p + 3] ?? '') === '!')) {
                    $m = $a === 'M';
                    $p += $m ? 4 : 3;
                    $ds = $p;
                    while (isset($b[$p]) && ctype_digit($b[$p])) {
                        $p++;
                    }
                    $ver = substr($b, $ds, $p - $ds);
                    if (!in_array($ver, $m ? self::EXEC_M_VERSIONS : self::EXEC_VERSIONS, true)) {
                        $this->fail('the executable comment /*' . ($m ? 'M' : '') . '!' . substr($ver, 0, 10) . ' is not one a backup tool writes (a server may ignore it while this check would read it as SQL)');
                    }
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
                    if ($this->exec || $this->tok !== []) {
                        $this->fail('DELIMITER inside a statement or an executable comment');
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
                    $arg = rtrim($rawArg, " \t\r");
                    $arg = ltrim($arg, " \t");
                    if (!in_array($arg, self::DELIMS, true)) {
                        $this->fail('DELIMITER may only be set to ";" ";;" or "$$"');
                    }
                    $this->delim = $arg;
                    $dl = strlen($arg);
                    $d0 = $arg[0];
                    $p = $nl;
                    continue;
                }
                $this->token('W', strtoupper($word));
                $p = $e;
                continue;
            }
            $this->token('P', $c);
            $p++;
        }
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
            if ($first === 'CREATE') {
                $this->fail('a system variable (' . substr($text, 0, 40) . ') inside a view/trigger/routine body is not accepted in a backup dump');
            }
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
            if ($uv !== '@' && isset($this->prov[$uv])) {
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
            if (($l2[0] === 'Q' || $l2[0] === 'W') && isset($this->deny[strtolower(trim($l2[1], '`'))])) {
                $this->fail('a reference to the schema "' . substr(trim($l2[1], '`'), 0, 40) . '" (another database on this server)');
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
        if (count($this->tok) < 4096) {
            $this->tok[] = [$type, $text];
        } else {
            $this->tokOverflow++;
        }
    }

    /** @param array{0:string,1:string} $t a Q token or a word that is not a number (1, 1.5, 1E5, 0x1F are not qualified names; "1db" is a name) */
    private function isIdent(array $t): bool
    {
        return $t[0] === 'Q' || ($t[0] === 'W' && !preg_match('/^(\d+(E\d*)?|0X[0-9A-F]+)$/', $t[1]));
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
        // a value token (checkLiteral already limited it to a literal)
        $this->insPrev = 'v';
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

    private function endStatement(): void
    {
        $t = $this->tok;
        $over = $this->tokOverflow;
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
            $routine = $this->checkCreate($t, $sel, $qual);
        }
        if ($semi && !$routine) {
            // only possible after a DELIMITER change: a bare ";" glued into one statement hides the statements after it from this check
            $this->fail('a bare ";" inside a statement is only accepted in the body of CREATE TRIGGER/PROCEDURE/FUNCTION');
        }
        if ($semi) {
            $this->checkRoutineBlock($t, $over);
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
                if ($qual || $over > 0) {
                    $this->fail('a schema-qualified name (or an overlong list) in DROP');
                }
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
                return;
            case 'INSERT':
            case 'REPLACE':
                $i = 1;
                while (isset($t[$i]) && $t[$i][0] === 'W' && in_array($t[$i][1], ['IGNORE', 'INTO'], true)) {
                    $i++;
                }
                $this->noQualifiedAt($t, $i);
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
                if ($qual || $over > 0) {
                    $this->fail('a schema-qualified name (or an overlong list) in LOCK TABLES');
                }
                foreach ($t as $x) {
                    if ($x[0] === 'P' && $x[1] === '.') {
                        $this->fail('a schema-qualified name in LOCK TABLES');
                    }
                }
                return;
            case 'UNLOCK':
                $this->need($t, 1, ['TABLES', 'TABLE'], 'UNLOCK');
                return;
            case 'START':
                $this->need($t, 1, ['TRANSACTION'], 'START');
                return;
            case 'COMMIT':
            case 'ROLLBACK':
            case 'BEGIN':
                return;
        }
        $shown = $first !== '' ? $first : $t[0][1];
        $this->fail('statement type "' . substr($shown, 0, 40) . '" is not allowed in a backup dump (started on line ' . ($startPos >= 0 ? $this->lineBase + substr_count($this->buf, "\n", 0, min($startPos, strlen($this->buf))) : $this->stmtLine) . ')');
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
                $i++;                                  // user name (word, `name` or 'string')
                if (($t[$i][1] ?? '') === '@') {       // "@" is part of a V token when attached; handled below
                    $i += 2;
                }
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

    /** Words that may sit between a routine's parameter list and its body: return type, charset/collation and the characteristic clauses. */
    private const ROUTINE_HEADER_WORDS = ['RETURNS', 'UNSIGNED', 'SIGNED', 'ZEROFILL', 'CHARSET', 'CHARACTER', 'SET', 'COLLATE', 'BINARY', 'ASCII', 'UNICODE',
        'COMMENT', 'LANGUAGE', 'SQL', 'NOT', 'DETERMINISTIC', 'CONTAINS', 'NO', 'READS', 'MODIFIES', 'DATA', 'SECURITY', 'DEFINER', 'INVOKER',
        'BIT', 'BOOL', 'BOOLEAN', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INTEGER', 'BIGINT', 'DECIMAL', 'DEC', 'NUMERIC', 'FIXED', 'FLOAT',
        'DOUBLE', 'PRECISION', 'REAL', 'DATE', 'TIME', 'DATETIME', 'TIMESTAMP', 'YEAR', 'CHAR', 'VARCHAR', 'NCHAR', 'NVARCHAR', 'VARBINARY',
        'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'ENUM', 'JSON', 'LONG', 'VARYING', 'NATIONAL'];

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
                $prev = $t[$k - 1][1] ?? '';
                $ok = $ty === 'S' || ($ty === 'P' && in_array($tx, ['(', ')', ','], true))
                    || ($ty === 'W' && (in_array($tx, self::ROUTINE_HEADER_WORDS, true) || preg_match('/^\d+$/', $tx)
                        || in_array($prev, ['CHARSET', 'SET', 'COLLATE'], true) && preg_match('/^[A-Z][A-Z0-9_]*$/', $tx)));
                if ($ty === 'W' && $tx === 'SET' && $prev !== 'CHARACTER' && ($t[$k + 1][1] ?? '') !== '(') {
                    $ok = false;
                }
                if (!$ok) {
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
        $opened = [$bs => true];
        $ss = $bs + 1;   // index of the first token of the current statement
        for ($k = $bs; $k < $n; $k++) {
            [$ty, $tx] = $t[$k];
            $prevT = $t[$k - 1] ?? ['', ''];
            $prevIsSemi = $prevT[0] === 'P' && $prevT[1] === ';';
            if ($ty === 'W' && $tx === 'BEGIN') {
                if (($t[$k + 1][0] ?? '') === 'P' && ($t[$k + 1][1] ?? '') === ':') {
                    $this->fail($why . ' (a label named BEGIN)');
                }
                if ($k !== $bs) {
                    $labelled = $prevT[0] === 'P' && $prevT[1] === ':' && in_array($t[$k - 2][0] ?? '', ['W', 'Q'], true)
                        && (($t[$k - 3][0] ?? '') === 'P' && ($t[$k - 3][1] ?? '') === ';');
                    if (!$prevIsSemi && !$labelled && !$this->isHandlerBlockStart($t, $ss, $k)) {
                        $this->fail($why . ' (a BEGIN that is not at the start of a statement, which a server may read as an alias; nested blocks after THEN / ELSE are not accepted)');
                    }
                    $opened[$k] = true;
                }
                $depth++;
                $ss = $k + 1;
            } elseif ($ty === 'W' && $tx === 'END') {
                $closes = ($prevIsSemi || isset($opened[$k - 1]))
                    && !(in_array($t[$k + 1][1] ?? '', ['IF', 'LOOP', 'WHILE', 'REPEAT', 'CASE'], true) && ($t[$k + 1][0] ?? '') === 'W');
                if (!$closes) {
                    continue;
                }
                $depth--;
                if ($depth < 0) {
                    $this->fail($why);
                }
                if ($depth === 0) {
                    $rest = $n - $k - 1;
                    if ($rest > 1 || ($rest === 1 && !in_array($t[$k + 1][0], ['W', 'Q'], true))) {
                        $this->fail($why . ' (text after the closing END)');
                    }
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
                    if (str_contains($src, '.') || !in_array($src, self::SAFE_VARS, true) || ($restore && $src !== $name)) {
                        $this->fail('SET from the variable ' . substr($vx, 0, 40) . ' is not accepted');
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
                    // user variable = user variable: no provenance is carried over, and the target loses the one it had (IT-RT5: it used to keep it)
                }
            } elseif ($vt === 'S') {
                if (!preg_match('/^(\'|")[A-Za-z0-9_,:+\-\/ .]*\1$/', $vx)) {
                    $this->fail('an unusual string value in SET is not accepted');
                }
                if (preg_match('/ANSI|ORACLE|DB2|MSSQL|POSTGRES|MAXDB|NO_BACKSLASH/i', $vx)) {
                    $this->fail('a value that could change quoting or escaping is not accepted in SET');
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
                    $this->charsetValue($t[$i]);
                }
            } elseif ($vt === 'W') {
                if (str_starts_with($name, 'CHARACTER_SET')) {
                    $this->charsetValue($t[$i]);
                } elseif (!preg_match('/^(ON|OFF|TRUE|FALSE|NULL|DEFAULT|\d+|[A-Z][A-Z0-9_]*)$/', $vx)) {
                    $this->fail('an unusual value in SET is not accepted (hex and bit literals are refused)');
                }
                if ($name === 'SQL_MODE') {
                    $this->fail('SQL_MODE may only be set to a plain string literal');
                }
            } elseif ($vt === 'P' && $vx === '-' && ($t[$i + 1][0] ?? '') === 'W' && ctype_digit($t[$i + 1][1])) {
                $i++;
            } else {
                $this->fail('an unusual value in SET is not accepted');
            }
            if ($userVar !== '') {
                unset($this->prov[$userVar]);   // overwritten with something that is not a saved system variable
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

    /** @param array{0:string,1:string} $t */
    private function charsetValue(array $t): void
    {
        $v = strtoupper(trim($t[1], "'\" `"));
        if (!in_array($v, self::SAFE_CHARSETS, true)) {
            $this->fail('character set "' . substr($v, 0, 20) . '" is not accepted (multi-byte sets can hide a backslash)');
        }
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    ini_set('memory_limit', '512M');
    $deny = [];
    $path = '';
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--deny-schemas-file=')) {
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
        (new RivetSqlDumpFilter($deny))->run($fh);
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'REFUSED: ' . $e->getMessage() . "\n");
        exit(3);
    }
    exit(0);
}
