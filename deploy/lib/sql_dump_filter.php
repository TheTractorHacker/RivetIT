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
 * Usage:   php sql_dump_filter.php <file>        (or "-" for stdin)
 * Exit:    0 the dump passed; 3 refused (reason with a line number on stderr); 1 usage / read error.
 * Needs nothing from the application tree (it runs as root from the root-owned tooling copy).
 */

final class RivetSqlDumpFilter
{
    private const SAFE_VARS = [
        'FOREIGN_KEY_CHECKS', 'UNIQUE_CHECKS', 'AUTOCOMMIT', 'SQL_MODE', 'TIME_ZONE', 'SQL_NOTES', 'NOTE_VERBOSITY', 'SQL_QUOTE_SHOW_CREATE',
        'SQL_LOG_BIN', 'SQL_WARNINGS', 'CHARACTER_SET_CLIENT', 'CHARACTER_SET_RESULTS', 'CHARACTER_SET_CONNECTION', 'COLLATION_CONNECTION',
    ];
    private const SAFE_CHARSETS = ['UTF8', 'UTF8MB3', 'UTF8MB4', 'LATIN1', 'BINARY', 'ASCII'];
    private const DENY_WORDS = ['LOAD_FILE', 'OUTFILE', 'DUMPFILE', 'INFILE'];
    private const OBJECTS = ['TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'INDEX'];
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
    private int $tokOverflow = 0;

    private const WORD = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$';
    private const HOLD = 32;   // bytes kept back at a chunk edge so every lookahead (delimiter, "--x", "*/", doubled quote) is complete

    private function line(): int
    {
        return $this->lineBase + substr_count($this->buf, "\n", 0, min($this->pos, strlen($this->buf)));
    }

    public function fail(string $why): never
    {
        throw new RuntimeException('line ' . $this->line() . ': ' . $why);
    }

    /** @param resource $fh */
    public function run($fh): void
    {
        $eof = false;
        $wordMask = self::WORD . implode('', array_map('chr', range(128, 255)));
        while (true) {
            if (!$eof) {
                $chunk = fread($fh, 1 << 20);
                if ($chunk === false || $chunk === '') {
                    $eof = true;
                } else {
                    $this->buf .= $chunk;
                }
            }
            $len = strlen($this->buf);
            $end = $eof ? $len : $len - self::HOLD;
            if ($end > 0 || $eof) {
                $this->scan($end, $len, $eof, $wordMask);
                // $this->pos is where scanning stopped (may be a little past $end, never past $len)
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
                    $p++;
                    continue;
                }
                $stop = $this->q === '`' ? $this->q : $this->q . '\\';
                $sp = strcspn($b, $stop, $p, $end - $p);
                if ($this->q !== '`' || true) {
                    $this->sraw .= strlen($this->sraw) < 400 ? substr($b, $p, $sp) : '';
                }
                $p += $sp;
                if ($p >= $end) {
                    break;
                }
                if ($b[$p] === '\\') {
                    $this->sraw .= strlen($this->sraw) < 400 ? '\\' : '';
                    $this->esc = true;
                    $p++;
                    continue;
                }
                if (($b[$p + 1] ?? '') === $this->q) {
                    $this->sraw .= $this->q . $this->q;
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
                $p += $dl;
                $this->endStatement();
                continue;
            }
            if ($c === ' ' || $c === "\n" || $c === "\t" || $c === "\r" || $c === "\f" || $c === "\v" || $c === "\0") {
                $p++;
                continue;
            }
            if ($c === '\\') {
                $this->fail('a backslash outside a string (a mysql client command such as "\\!")');
            }
            if ($c === '#') {
                $this->state = 2;
                $p++;
                continue;
            }
            if ($c === '-' && ($b[$p + 1] ?? '') === '-') {
                $n = $b[$p + 2] ?? "\n";
                if (ord($n) <= 32) {
                    $this->state = 2;
                    $p += 2;
                    continue;
                }
            }
            if ($c === '/' && ($b[$p + 1] ?? '') === '*') {
                $a = $b[$p + 2] ?? '';
                if ($a === '!' || ($a === 'M' && ($b[$p + 3] ?? '') === '!')) {
                    if ($this->exec) {
                        $this->fail('nested executable comment');
                    }
                    $p += $a === '!' ? 3 : 4;
                    $ds = $p;
                    while (isset($b[$p]) && ctype_digit($b[$p])) {
                        $p++;
                    }
                    if ($a === 'M' && substr($b, $ds, $p - $ds) === '999999') {
                        // MariaDB-only and version-gated out on every real server (mariadb-dump's "/*M!999999\- enable the sandbox mode */" first line): a plain comment
                        $this->state = 3;
                        continue;
                    }
                    $this->exec = true;
                    continue;
                }
                $this->state = 3;
                $p += 2;
                continue;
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
                $p++;
                continue;
            }
            if ($c === '@') {
                $e = $p + 1;
                while ($e < $len && ($b[$e] === '@' || ctype_alnum($b[$e]) || $b[$e] === '_' || $b[$e] === '$' || $b[$e] === '.')) {
                    $e++;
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
                if ($this->tok === [] && strcasecmp($word, 'DELIMITER') === 0) {
                    if ($this->exec) {
                        $this->fail('DELIMITER inside an executable comment');
                    }
                    $nl = strpos($b, "\n", $e);
                    if ($nl === false) {
                        if (!$eof) {
                            break;   // need the rest of the line
                        }
                        $nl = $len;
                    }
                    $arg = trim(substr($b, $e, $nl - $e));
                    if (!preg_match('/^[^\s\\\\\'"`#]{1,16}$/', $arg) || str_starts_with($arg, '/*') || str_starts_with($arg, '--')) {
                        $this->fail('an unusual DELIMITER value is not accepted');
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
        if ($this->tok === []) {
            $this->stmtLine = $this->line();
        }
        if ($type === 'W' && in_array($text, self::DENY_WORDS, true)) {
            $this->fail("{$text} is not accepted in a backup dump");
        }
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

    private function endStatement(): void
    {
        $t = $this->tok;
        $over = $this->tokOverflow;
        $this->tok = [];
        $this->tokOverflow = 0;
        if ($t === []) {
            return;
        }
        $first = $t[0][0] === 'W' ? $t[0][1] : '';
        switch ($first) {
            case 'SET':
                if ($over > 0) {
                    $this->fail('SET statement too long');
                }
                $this->checkSet($t);
                return;
            case 'DROP':
                $this->need($t, 1, ['TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION'], 'DROP');
                foreach ($t as $x) {
                    if ($x[0] === 'P' && $x[1] === '.') {
                        $this->fail('a schema-qualified name in DROP');
                    }
                }
                return;
            case 'CREATE':
                $this->checkCreate($t);
                return;
            case 'ALTER':
                $this->need($t, 1, ['TABLE'], 'ALTER');
                $this->noQualifiedAt($t, 2);
                return;
            case 'INSERT':
            case 'REPLACE':
                $i = 1;
                while (isset($t[$i]) && $t[$i][0] === 'W' && in_array($t[$i][1], ['LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'IGNORE', 'INTO'], true)) {
                    $i++;
                }
                $this->noQualifiedAt($t, $i);
                return;
            case 'LOCK':
                $this->need($t, 1, ['TABLES', 'TABLE'], 'LOCK');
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
        $this->fail('statement type "' . substr($shown, 0, 40) . '" is not allowed in a backup dump (started on line ' . $this->stmtLine . ')');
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
    private function checkCreate(array $t): void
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
    }

    /** @param list<array{0:string,1:string}> $t */
    private function checkSet(array $t): void
    {
        $i = 1;
        $n = count($t);
        if (($t[1][1] ?? '') === 'NAMES' || (($t[1][1] ?? '') === 'CHARACTER' && ($t[2][1] ?? '') === 'SET')) {
            $i = ($t[1][1] === 'NAMES') ? 2 : 3;
            $this->charsetValue($t[$i] ?? ['', '']);
            $i++;
            if (($t[$i][1] ?? '') === 'COLLATE') {
                $i += 2;
            }
            if ($i < $n) {
                $this->fail('unexpected text after SET NAMES');
            }
            return;
        }
        while ($i < $n) {
            $name = '';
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
            if ($name === 'SQL_MODE') {
                // a plain string literal, or a saved user variable
                if ($vt === 'S') {
                    // fine, checked below
                } elseif ($vt === 'V' && ($vx === '@@sql_mode' || (str_starts_with($vx, '@') && !str_starts_with($vx, '@@')))) {
                    // the dump's own saved value: a user variable can only have been set by a checked SET (":=" is refused elsewhere)
                } else {
                    $this->fail('SQL_MODE may only be set to a plain string literal');
                }
            }
            if ($vt === 'S') {
                if (!preg_match('/^(\'|")[A-Za-z0-9_,:+\-\/ .]*\1$/', $vx)) {
                    $this->fail('an unusual string value in SET is not accepted');
                }
                if (preg_match('/ANSI|ORACLE|DB2|MSSQL|POSTGRES|MAXDB|NO_BACKSLASH|NO_ZERO|MYSQL3|MYSQL4|PIPES/i', $vx) && $name === 'SQL_MODE') {
                    // NO_ZERO_* etc are harmless; refuse only the modes that change quoting/escaping
                    if (preg_match('/ANSI|ORACLE|DB2|MSSQL|POSTGRES|MAXDB|NO_BACKSLASH/i', $vx)) {
                        $this->fail('a SQL mode that changes quoting or escaping is not accepted');
                    }
                }
                if (preg_match('/ANSI|ORACLE|DB2|MSSQL|POSTGRES|MAXDB|NO_BACKSLASH/i', $vx)) {
                    $this->fail('a value that could change quoting or escaping is not accepted in SET');
                }
                if (str_starts_with($name, 'CHARACTER_SET') || $name === 'COLLATION_CONNECTION') {
                    if ($name !== 'COLLATION_CONNECTION') {
                        $this->charsetValue($t[$i]);
                    }
                }
            } elseif ($vt === 'W') {
                if (str_starts_with($name, 'CHARACTER_SET')) {
                    $this->charsetValue($t[$i]);
                } elseif (!preg_match('/^(ON|OFF|TRUE|FALSE|NULL|DEFAULT|\d+|[A-Z0-9_]+)$/', $vx)) {
                    $this->fail('an unusual value in SET is not accepted');
                }
                if ($name === 'SQL_MODE') {
                    $this->fail('SQL_MODE may only be set to a plain string literal');
                }
            } elseif ($vt === 'P' && $vx === '-' && ($t[$i + 1][0] ?? '') === 'W') {
                $i++;
            } elseif ($vt !== 'V') {
                $this->fail('an unusual value in SET is not accepted');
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
    $path = $argv[1] ?? '';
    if ($path === '') {
        fwrite(STDERR, "usage: php sql_dump_filter.php <file|->\n");
        exit(1);
    }
    $fh = $path === '-' ? STDIN : @fopen($path, 'rb');
    if (!is_resource($fh)) {
        fwrite(STDERR, "cannot read {$path}\n");
        exit(1);
    }
    try {
        (new RivetSqlDumpFilter())->run($fh);
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'REFUSED: ' . $e->getMessage() . "\n");
        exit(3);
    }
    exit(0);
}
