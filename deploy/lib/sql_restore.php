<?php

declare(strict_types=1);

/*
 * RivetIT - reading a SQL dump on the restore side (and on the dump side). Plain PHP, no dependencies: deploy/restore.sh and backup.sh run it
 * from the root-owned tooling copy; the setup wizard and the in-app backup require it.
 *
 * A dump is split into statements by a small tokenizer that knows strings, backtick names, comments, executable comments (/*!NNNNN ... ) and
 * DELIMITER, so nothing inside quoted data is ever mistaken for SQL. The bytes of a statement are kept exactly. Two things are done with it:
 *   - DEFINER=`user`@`host` in the header of CREATE VIEW / TRIGGER / PROCEDURE / FUNCTION / EVENT becomes DEFINER=CURRENT_USER, so the object
 *     belongs to the account that imports it (on a new server the old account does not exist, and keeping it needs SET USER). Nothing else changes.
 *   - the schema objects the dump creates, and the rows it inserts per table, are listed, so a restore can be checked against them.
 *
 * Usage:
 *   php sql_restore.php rewrite                                  stdin -> stdout, definers rewritten
 *   php sql_restore.php prepare <dump> <out> <inventory.json>    the same into <out>, plus the inventory
 *   php sql_restore.php privileges <database>                    SHOW GRANTS on stdin -> the privilege list held on <database>
 *   php sql_restore.php missing <database>                       SHOW GRANTS on stdin -> what the app's account lacks of what it needs there
 *   php sql_restore.php grant-sql <database> <user@host>         SHOW GRANTS on stdin -> the GRANT that adds it without narrowing anything
 *   php sql_restore.php query objects                            prints the SQL that lists the schema objects of the current database
 *   php sql_restore.php query rows <inventory.json>              prints the SQL that counts the rows of every dumped table
 *   php sql_restore.php check <inventory.json> [--snapshot=<table-snapshot.json>]   query output on stdin; exit 3 and a list if anything is wrong
 */

const RIVET_SQL_OBJECT_TYPES = ['TABLE', 'VIEW', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT'];
/** What the instance's database account holds on its own database (deploy/install.sh grants exactly this; a test keeps them equal). */
const RIVET_SQL_APP_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES', 'LOCK TABLES',
    'CREATE TEMPORARY TABLES', 'CREATE VIEW', 'SHOW VIEW'];
/** Significant tokens kept from the start of a statement: enough for any CREATE / DROP / INSERT header. */
const RIVET_SQL_HEAD = 64;

/**
 * Splits a dump. Every yielded piece is ['sql' => exact bytes, 'delimiter' => the closing delimiter ('' when none), 'head' => tokens,
 * 'rows' => number of VALUES tuples]. 'head' is empty for a piece that holds no statement (a DELIMITER line, trailing comments). Joining every
 * 'sql' gives the input back. A token is [type, text, start, end]: type 'w' word, 'q' backtick name, 's' string, 'p' punctuation.
 *
 * @param resource $fh
 */
function rivetSqlStatements($fh): Generator
{
    $delimiter = ';';
    $sql = '';
    $head = [];
    $quote = '';          // the open quote character, or '/*' inside a block comment
    $quoteStart = 0;
    $executable = 0;      // inside "/*! ... */": its content is SQL
    $values = false;      // past VALUES of an INSERT
    $depth = 0;
    $rows = 0;
    $word = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_$' . implode('', array_map('chr', range(128, 255)));
    $add = static function (string $type, string $text, int $start) use (&$head): void {
        if (count($head) < RIVET_SQL_HEAD) {
            $head[] = [$type, $text, $start, $start + strlen($text)];
        }
    };

    while (($line = fgets($fh)) !== false) {
        if ($quote === '' && !$head && preg_match('/^[ \t]*DELIMITER[ \t]+(\S+)\s*$/i', $line, $m)) {
            yield ['sql' => $sql . $line, 'delimiter' => '', 'head' => [], 'rows' => 0];
            [$sql, $delimiter] = ['', $m[1]];
            continue;
        }
        $length = strlen($line);
        $from = 0;                       // first byte of $line not yet appended to $sql
        $base = strlen($sql);            // offset of $line[$from] in $sql
        $i = 0;
        while ($i < $length) {
            if ($quote === '/*') {
                $end = strpos($line, '*/', $i);
                if ($end === false) {
                    break;
                }
                [$quote, $i] = ['', $end + 2];
                continue;
            }
            if ($quote !== '') {
                $i += strcspn($line, $quote === '`' ? '`' : $quote . '\\', $i);
                if ($i >= $length) {
                    break;
                }
                if ($line[$i] === '\\' || ($line[$i + 1] ?? '') === $quote) {   // escaped or doubled quote
                    $i += 2;
                    continue;
                }
                $i++;
                if (count($head) < RIVET_SQL_HEAD) {
                    $text = substr($sql . substr($line, $from, $i - $from), $quoteStart);
                    $add($quote === '`' ? 'q' : 's', $text, $quoteStart);
                }
                $quote = '';
                continue;
            }

            $keyword = $head ? strtoupper($head[0][1]) : '';
            $insert = $keyword === 'INSERT' || $keyword === 'REPLACE';
            // Past the header only quotes, comments, the delimiter (and the parentheses of VALUES) matter: jump to the next of them.
            if (count($head) >= RIVET_SQL_HEAD && (!$insert || $values)) {
                $i += strcspn($line, "'\"`-#/*" . $delimiter[0] . ($values ? '()' : ''), $i);
                if ($i >= $length) {
                    break;
                }
            }
            $c = $line[$i];
            $at = $base + $i - $from;
            if (ctype_space($c)) {
                $i++;
            } elseif (substr_compare($line, $delimiter, $i, strlen($delimiter)) === 0) {
                $i += strlen($delimiter);
                $sql .= substr($line, $from, $i - $from);
                yield ['sql' => $sql, 'delimiter' => $delimiter, 'head' => $head, 'rows' => $rows];
                [$sql, $head, $values, $depth, $rows, $executable] = ['', [], false, 0, 0, 0];
                [$from, $base] = [$i, 0];
            } elseif ($c === '#' || ($c === '-' && ($line[$i + 1] ?? '') === '-' && ctype_space($line[$i + 2] ?? "\n"))) {
                break;
            } elseif ($c === '/' && ($line[$i + 1] ?? '') === '*') {
                if (preg_match('/\G\/\*M?!\d*/', $line, $m, 0, $i)) {
                    $executable++;
                    $i += strlen($m[0]);
                } else {
                    $quote = '/*';
                    $i += 2;
                }
            } elseif ($executable > 0 && $c === '*' && ($line[$i + 1] ?? '') === '/') {
                $executable--;
                $i += 2;
            } elseif ($c === "'" || $c === '"' || $c === '`') {
                [$quote, $quoteStart] = [$c, $at];
                $i++;
            } elseif (($n = strspn($line, $word, $i)) > 0) {
                $text = substr($line, $i, $n);
                $cut = strpos($text, $delimiter);          // "END$$"
                if ($cut !== false && $cut > 0) {
                    [$text, $n] = [substr($text, 0, $cut), $cut];
                }
                $add('w', $text, $at);
                $values = $values || ($insert && strcasecmp($text, 'VALUES') === 0);
                $i += $n;
            } else {
                if ($values && $c === '(') {
                    $rows += $depth++ === 0 ? 1 : 0;
                } elseif ($values && $c === ')') {
                    $depth--;
                }
                $add('p', $c, $at);
                $i++;
            }
        }
        $sql .= substr($line, $from);
    }
    if ($quote !== '') {
        throw new RuntimeException('the SQL dump ends inside a string or comment (truncated or damaged file)');
    }
    if ($sql !== '') {
        yield ['sql' => $sql, 'delimiter' => '', 'head' => $head, 'rows' => $rows];
    }
}

/** The upper-cased word at $i of a token list, '' when it is not a word. */
function rivetSqlWord(array $head, int $i): string
{
    return ($head[$i][0] ?? '') === 'w' ? strtoupper($head[$i][1]) : '';
}

/**
 * The statement's bytes with a named DEFINER replaced by CURRENT_USER. Only the header of CREATE VIEW / TRIGGER / PROCEDURE / FUNCTION / EVENT
 * is looked at; every other statement is returned untouched.
 */
function rivetSqlRewriteDefiner(array $piece): string
{
    $head = $piece['head'];
    if (rivetSqlWord($head, 0) !== 'CREATE') {
        return $piece['sql'];
    }
    $definer = null;
    for ($i = 1, $n = count($head); $i < $n; $i++) {
        $word = rivetSqlWord($head, $i);
        if (in_array($word, RIVET_SQL_OBJECT_TYPES, true)) {
            return $word === 'TABLE' || $definer === null ? $piece['sql'] : substr_replace($piece['sql'], 'CURRENT_USER', $definer[0], $definer[1] - $definer[0]);
        }
        if ($word === 'DEFINER' && ($head[$i + 1][1] ?? '') === '=' && isset($head[$i + 2])) {
            $first = $i + 2;
            $last = ($head[$first + 1][1] ?? '') === '@' && isset($head[$first + 2]) ? $first + 2 : $first;
            if (rivetSqlWord($head, $first) !== 'CURRENT_USER') {
                $definer = [$head[$first][2], $head[$last][3]];
            }
            $i = $last;
        }
    }

    return $piece['sql'];
}

/** Adds what one statement creates, drops or inserts to the inventory: ['objects' => [type => [name => true]], 'rows' => [table => n]]. */
function rivetSqlInventory(array $piece, array &$inventory): void
{
    $head = $piece['head'];
    $verb = rivetSqlWord($head, 0);
    if (!in_array($verb, ['CREATE', 'DROP', 'INSERT', 'REPLACE'], true)) {
        return;
    }
    $name = static function (int $i) use ($head): string {
        while (in_array(rivetSqlWord($head, $i), ['IF', 'NOT', 'EXISTS', 'IGNORE', 'INTO'], true)) {
            $i++;
        }
        if (($head[$i + 1][1] ?? '') === '.') {
            $i += 2;
        }
        [$type, $text] = [$head[$i][0] ?? '', $head[$i][1] ?? ''];

        return $type === 'q' ? str_replace('``', '`', substr($text, 1, -1)) : $text;
    };
    if ($verb === 'INSERT' || $verb === 'REPLACE') {
        $table = $name(1);
        $inventory['rows'][$table] = ($inventory['rows'][$table] ?? 0) + $piece['rows'];

        return;
    }
    for ($i = 1, $n = count($head); $i < $n; $i++) {
        $type = rivetSqlWord($head, $i);
        if ($type === 'TEMPORARY') {
            return;
        }
        if (!in_array($type, RIVET_SQL_OBJECT_TYPES, true)) {
            continue;
        }
        $object = $name($i + 1);
        $type = strtolower($type);
        if ($verb === 'DROP') {
            unset($inventory['objects'][$type][$object]);
        } else {
            $inventory['objects'][$type][$object] = true;
        }
        if ($type === 'table') {
            unset($inventory['rows'][$object]);
            if ($verb === 'CREATE') {
                $inventory['rows'][$object] = 0;
            }
        }

        return;
    }
}

/** One statement given as a string (SHOW CREATE VIEW / TRIGGER output), definer rewritten. */
function rivetSqlRewriteString(string $sql): string
{
    $fh = fopen('php://temp', 'w+');
    fwrite($fh, $sql);
    rewind($fh);
    $out = '';
    foreach (rivetSqlStatements($fh) as $piece) {
        $out .= rivetSqlRewriteDefiner($piece);
    }
    fclose($fh);

    return $out;
}

/**
 * Copies $in to $out with definers rewritten; returns the inventory.
 *
 * @param resource $in
 * @param resource $out
 */
function rivetSqlPrepare($in, $out): array
{
    $inventory = ['objects' => [], 'rows' => []];
    foreach (rivetSqlStatements($in) as $piece) {
        $sql = rivetSqlRewriteDefiner($piece);
        if (fwrite($out, $sql) !== strlen($sql)) {
            throw new RuntimeException('could not write the SQL file (disk full?)');
        }
        rivetSqlInventory($piece, $inventory);
    }

    return $inventory;
}

/** Lists the schema objects of the current database as (type, name) rows. */
function rivetSqlObjectsQuery(): string
{
    return "SELECT IF(TABLE_TYPE = 'VIEW', 'view', 'table'), TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
        . " UNION ALL SELECT 'trigger', TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()"
        . " UNION ALL SELECT LOWER(ROUTINE_TYPE), ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()"
        . " UNION ALL SELECT 'event', EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()";
}

function rivetSqlRowsQuery(array $inventory): string
{
    $parts = [];
    foreach (array_keys($inventory['rows'] ?? []) as $table) {
        $table = (string) $table;
        $parts[] = "SELECT 'rows', '" . str_replace(['\\', "'"], ['\\\\', "''"], $table) . "', COUNT(*) FROM `" . str_replace('`', '``', $table) . '`';
    }

    return $parts ? implode(' UNION ALL ', $parts) : 'DO 0';
}

/**
 * What is wrong with a restored database: objects the backup lists (the dump's own CREATE statements plus, when the backup has one, the object
 * list of its table snapshot) that do not exist, and, for rows given as ('rows', table, n), tables whose row count differs from the dump.
 *
 * @param list<array<int,string>> $actual rows of the objects query and, optionally, of the rows query
 * @param array<string,list<string>> $snapshotObjects
 * @return list<string>
 */
function rivetSqlCheck(array $inventory, array $actual, array $snapshotObjects = []): array
{
    $have = [];
    $counts = [];
    foreach ($actual as $row) {
        if ($row[0] === 'rows') {
            $counts[$row[1]] = (int) $row[2];
        } else {
            $have[$row[0]][$row[1]] = true;
        }
    }
    $want = $inventory['objects'] ?? [];
    foreach ($snapshotObjects as $type => $names) {
        foreach ((array) $names as $name) {
            $want[$type][(string) $name] = true;
        }
    }
    $problems = [];
    foreach ($want as $type => $names) {
        foreach (array_keys($names) as $name) {
            if (!isset($have[$type][$name])) {
                $problems[] = "missing $type $name";
            }
        }
    }
    foreach ($counts as $table => $n) {
        $expected = (int) ($inventory['rows'][$table] ?? 0);
        if ($n !== $expected) {
            $problems[] = "table $table has $n rows, the dump inserts $expected";
        }
    }

    return $problems;
}

/** The object list stored in a backup's table-snapshot.json ([] for a backup made before it had one). */
function rivetSqlSnapshotObjects(string $file): array
{
    $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

    return is_array($data) && is_array($data['objects'] ?? null) ? $data['objects'] : [];
}

/*
 * The grant rules below are those of includes/db_privileges.php (this file runs from the root-owned tooling copy and cannot load the app's
 * code; a test keeps the two in step): MariaDB does not add up every database entry that matches, only the most specific one counts, and a
 * grant on a more specific name than the account's own would REPLACE it for this database.
 */

/** SHOW GRANTS lines as [grantee => ['global' => privileges, 'db' => [[pattern, privileges]]]]; the grantee is the account, a role or PUBLIC. */
function rivetSqlGrantees(array $grants): array
{
    $out = [];
    foreach ($grants as $line) {
        if (!preg_match('/^GRANT (.+?) ON (\*\.\*|`((?:[^`]|``)+)`\.\*) TO (PUBLIC|`(?:[^`]|``)*`(?:@`(?:[^`]|``)*`)?)/', (string) $line, $m)) {
            continue;
        }
        $privileges = array_map(static fn ($p) => strtoupper(trim($p)), explode(',', $m[1]));
        $out[$m[4]] ??= ['global' => [], 'db' => []];
        if ($m[2] === '*.*') {
            $out[$m[4]]['global'] = array_merge($out[$m[4]]['global'], $privileges);
        } else {
            $out[$m[4]]['db'][] = [str_replace('``', '`', $m[3]), $privileges];
        }
    }

    return $out;
}

/** The database-level entries used for $database from one grantee's list: no wildcard first, then the longest literal start; ties all. */
function rivetSqlEffectiveEntries(array $entries, string $database): array
{
    $best = [];
    $bestRank = -1;
    foreach ($entries as $entry) {
        preg_match_all('/\\\\.|./su', $entry[0], $chars);   // \_ and \% are literal, _ and % are wildcards
        $re = '';
        $literal = 0;
        $wild = false;
        foreach ($chars[0] as $c) {
            if ($c === '%' || $c === '_') {
                $wild = true;
                $re .= $c === '%' ? '.*' : '.';
                continue;
            }
            $re .= preg_quote(strlen($c) > 1 && $c[0] === '\\' ? substr($c, 1) : $c, '/');
            $literal += $wild ? 0 : 1;
        }
        if (!preg_match('/^' . $re . '$/ui', $database)) {
            continue;
        }
        $rank = $wild ? $literal : PHP_INT_MAX;
        if ($rank > $bestRank) {
            [$best, $bestRank] = [[], $rank];
        }
        if ($rank === $bestRank) {
            $best[] = $entry;
        }
    }

    return $best;
}

/** Every privilege name the account has on $database. */
function rivetSqlHeld(array $grants, string $database): array
{
    $held = [];
    foreach (rivetSqlGrantees($grants) as $grantee) {
        $held = array_merge($held, $grantee['global']);
        $best = array_column(rivetSqlEffectiveEntries($grantee['db'], $database), 1);
        if ($best) {
            $held = array_merge($held, count($best) > 1 ? array_intersect(...$best) : $best[0]);
        }
    }

    return $held;
}

/** The database-level privileges held on $database, as a list usable in a GRANT on another database ('' when none). */
function rivetSqlHeldPrivileges(array $grants, string $database): string
{
    $grantable = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'REFERENCES', 'INDEX', 'ALTER', 'CREATE TEMPORARY TABLES', 'LOCK TABLES',
        'EXECUTE', 'CREATE VIEW', 'SHOW VIEW', 'CREATE ROUTINE', 'ALTER ROUTINE', 'EVENT', 'TRIGGER'];
    $held = rivetSqlHeld($grants, $database);

    return in_array('ALL PRIVILEGES', $held, true) ? 'ALL PRIVILEGES' : implode(', ', array_values(array_intersect($grantable, $held)));
}

/** What the app's account lacks of RIVET_SQL_APP_PRIVILEGES on $database. */
function rivetSqlMissingPrivileges(array $grants, string $database): array
{
    $held = rivetSqlHeld($grants, $database);

    return in_array('ALL PRIVILEGES', $held, true) ? [] : array_values(array_diff(RIVET_SQL_APP_PRIVILEGES, $held));
}

/**
 * The GRANT statements that add what is missing to $account ("user@host") without taking anything away: on the very entry (pattern included)
 * MariaDB uses for it now, and only when it has none on a new entry for this database name alone ("_" and "%" escaped). '' when nothing is missing.
 */
function rivetSqlGrantSql(array $grants, string $database, string $account): string
{
    $missing = rivetSqlMissingPrivileges($grants, $database);
    if (!$missing) {
        return '';
    }
    $at = (int) strrpos($account, '@');
    $quote = static fn (string $v): string => '`' . str_replace('`', '``', $v) . '`';
    $who = $quote(substr($account, 0, $at)) . '@' . $quote(substr($account, $at + 1));
    $patterns = array_column(rivetSqlEffectiveEntries(rivetSqlGrantees($grants)[$who]['db'] ?? [], $database), 0) ?: [addcslashes($database, '_%\\')];

    return implode(' ', array_map(static fn ($pattern) => 'GRANT ' . implode(', ', $missing) . ' ON ' . $quote($pattern) . ".* TO $who;", $patterns));
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit((static function (array $argv): int {
        $json = static function (string $file): array {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                throw new RuntimeException("cannot read $file");
            }

            return $data;
        };
        try {
            switch ($argv[1] ?? '') {
                case 'rewrite':
                    rivetSqlPrepare(STDIN, STDOUT);

                    return 0;
                case 'prepare':
                    $in = fopen($argv[2], 'rb');
                    $out = fopen($argv[3], 'wb');
                    if (!$in || !$out) {
                        throw new RuntimeException('cannot open the dump or its output file');
                    }
                    $inventory = rivetSqlPrepare($in, $out);
                    if (!fclose($out) || file_put_contents($argv[4], json_encode($inventory)) === false) {
                        throw new RuntimeException('could not write the SQL file (disk full?)');
                    }

                    return 0;
                case 'privileges':
                    echo rivetSqlHeldPrivileges(explode("\n", (string) stream_get_contents(STDIN)), $argv[2]), "\n";

                    return 0;
                case 'missing':
                    echo implode(', ', rivetSqlMissingPrivileges(explode("\n", (string) stream_get_contents(STDIN)), $argv[2])), "\n";

                    return 0;
                case 'grant-sql':
                    echo rivetSqlGrantSql(explode("\n", (string) stream_get_contents(STDIN)), $argv[2], $argv[3]), "\n";

                    return 0;
                case 'query':
                    echo ($argv[2] ?? '') === 'rows' ? rivetSqlRowsQuery($json($argv[3])) : rivetSqlObjectsQuery(), ";\n";

                    return 0;
                case 'check':
                    $actual = [];
                    foreach (explode("\n", (string) stream_get_contents(STDIN)) as $line) {
                        if ($line !== '') {
                            $actual[] = explode("\t", $line);
                        }
                    }
                    $snapshot = str_starts_with($argv[3] ?? '', '--snapshot=') ? rivetSqlSnapshotObjects(substr($argv[3], 11)) : [];
                    $problems = rivetSqlCheck($json($argv[2]), $actual, $snapshot);
                    echo $problems ? implode("\n", $problems) . "\n" : '';

                    return $problems ? 3 : 0;
            }
            fwrite(STDERR, "usage: sql_restore.php rewrite|prepare|privileges|query|check (see the file header)\n");

            return 2;
        } catch (Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 1;
        }
    })($argv));
}
