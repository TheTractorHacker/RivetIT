<?php

/*
 * RivetIT - Backup POST/GET handler
 * Actions: backup_download_fresh, backup_save, backup_serve, backup_delete,
 *          save_backup_settings, backup_master_key
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

require_once "../includes/app_version.php";
require_once __DIR__ . '/../../deploy/lib/sql_restore.php';

@set_time_limit(0);
@ini_set('memory_limit', '1024M');

$BACKUP_DIR = $_SERVER['DOCUMENT_ROOT'] . '/backups';

// ── Shared helpers ─────────────────────────────────────────────────────────────

/**
 * Throttle for the manual "build a fresh backup" actions (full DB dump + zip, same build_backup() cost
 * as the cron auto-backup). CSRF + admin-session auth already gate this handler, but neither stops a
 * logged-in admin session (or one riding a stolen session cookie) from repeatedly re-triggering an
 * expensive dump/zip to tie up the PHP worker and disk I/O. Same Redis-backed throttle as the login
 * guards (rivetRateLimit, includes/redis_guards.php) - fails open if Redis is unavailable, since this is
 * an abuse guard, not a hard dependency, and must never block a real backup when Redis is down.
 */
function backup_build_throttle_wait(int $userId): int {
    require_once __DIR__ . '/../../includes/redis_guards.php';
    $r = rivetRateLimit('backup:build:' . $userId, 3, 60);
    return $r['allowed'] ? 0 : max(1, (int) $r['retry_after']);
}

function fwrite_ln($fh, string $s): void {
    $line = $s . PHP_EOL;
    // a full disk writes part of a line, or nothing: that dump must not pass for a backup
    if (fwrite($fh, $line) !== strlen($line)) {
        throw new BackupWriteFailed('The database dump could not be written (is the disk full?). No backup was made.');
    }
}

/** Tables whose structure is backed up but whose rows are not: raw, rebuildable telemetry. */
const BACKUP_SKIP_DATA_TABLES = ['device_metric_samples'];

/**
 * IT-RT6: the bit literal (b'101') for the decimal text mysqli returns for a BIT column. (int) caps at PHP_INT_MAX, so a BIT(64) value of 2^63 or more came
 * out as 63 ones; above 18 digits the decimal string is halved by hand instead (no bcmath / GMP needed).
 */
function backup_bit_literal(string $dec): string {
    if (strlen($dec) <= 18) {
        return "b'" . decbin((int) $dec) . "'";
    }
    $bits = '';
    $dec = ltrim($dec, '0');
    while ($dec !== '') {
        $carry = 0;
        $q = '';
        for ($i = 0, $n = strlen($dec); $i < $n; $i++) {
            $cur = $carry * 10 + (int) $dec[$i];
            $q .= (string) intdiv($cur, 2);
            $carry = $cur % 2;
        }
        $bits = (string) $carry . $bits;
        $dec = ltrim($q, '0');
    }

    return "b'" . ($bits === '' ? '0' : $bits) . "'";
}

/**
 * IT-RT9: SHOW CREATE VIEW text with every string literal emptied ('...' / "..." with backslash escapes and doubled quotes) and every comment removed,
 * `quoted names` kept verbatim. The dependency scan below used to run over the raw text, so a literal such as ',`v_beta`' inside a view looked like a table reference.
 */
function backup_view_sql_skeleton(string $sql): string {
    $out = '';
    $n = strlen($sql);
    for ($i = 0; $i < $n; ) {
        $c = $sql[$i];
        if ($c === '`') {
            $j = $i + 1;
            while ($j < $n) {
                if ($sql[$j] === '`') {
                    if (($sql[$j + 1] ?? '') === '`') { $j += 2; continue; }
                    break;
                }
                $j++;
            }
            $out .= substr($sql, $i, $j - $i + 1);
            $i = $j + 1;
        } elseif ($c === "'" || $c === '"') {
            $j = $i + 1;
            while ($j < $n) {
                if ($sql[$j] === '\\') { $j += 2; continue; }
                if ($sql[$j] === $c) {
                    if (($sql[$j + 1] ?? '') === $c) { $j += 2; continue; }
                    break;
                }
                $j++;
            }
            $out .= $c . $c;
            $i = $j + 1;
        } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
            $e = strpos($sql, '*/', $i + 2);
            $out .= ' ';
            $i = $e === false ? $n : $e + 2;
        } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true)) {
            $e = strpos($sql, "\n", $i);
            $out .= ' ';
            $i = $e === false ? $n : $e;
        } else {
            $out .= $c;
            $i++;
        }
    }

    return $out;
}

/**
 * IT-RT14: renames the keyword FROM of EXTRACT(unit FROM x) / TRIM([BOTH|LEADING|TRAILING] [x] FROM y) to kw_from, so it is not read as a table list. A linear scan
 * with a depth counter (`names` skipped), no regular-expression recursion: a TRIM / EXTRACT argument of any size is handled and nothing can fail into an empty text.
 */
function backup_rename_extract_trim_from(string $t): string {
    if (!preg_match_all('/\b(?:extract|trim)\s*\(/i', $t, $m, PREG_OFFSET_CAPTURE)) {
        return $t;
    }
    $n = strlen($t);
    $at = [];   // offsets of the FROM words to rename
    // IT-RT15: a match INSIDE a `backtick name` (a column called `trim(`) is no call: it used to scan to the end of the text for every such name (quadratic)
    $spans = [];
    if (preg_match_all('/`(?:[^`]|``)*`/', $t, $sp, PREG_OFFSET_CAPTURE)) {
        foreach ($sp[0] as [$stx, $soff]) {
            $spans[] = [$soff, $soff + strlen($stx)];
        }
    }
    $si = 0;
    foreach ($m[0] as [$txt, $off]) {
        while (isset($spans[$si]) && $spans[$si][1] <= $off) {
            $si++;
        }
        if (isset($spans[$si]) && $spans[$si][0] <= $off) {
            continue;
        }
        $i = $off + strlen($txt);
        $depth = 1;
        while ($i < $n) {
            $c = $t[$i];
            if ($c === '`') {
                $e = strpos($t, '`', $i + 1);
                $i = $e === false ? $n : $e + 1;
                continue;
            }
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && ($c === 'f' || $c === 'F') && strncasecmp(substr($t, $i, 4), 'from', 4) === 0
                && ($i === 0 || !preg_match('/[A-Za-z0-9_$]/', $t[$i - 1])) && !preg_match('/[A-Za-z0-9_$]/', $t[$i + 4] ?? ' ')) {
                $at[$i] = true;
                break;
            }
            $i++;
        }
    }
    if ($at === []) {
        return $t;
    }
    ksort($at);
    $out = '';
    $prev = 0;
    foreach (array_keys($at) as $o) {
        $out .= substr($t, $prev, $o - $prev) . 'kw_from';
        $prev = $o + 4;
    }

    return $out . substr($t, $prev);
}

/**
 * IT-RT7: view names in the order they can be created: a view comes after every other view that its definition reads FROM / JOINs.
 * Depth-first; a cycle (only possible through a false text match) is cut at the point it closes. Stable for views that do not depend on each other.
 *
 * @param array<string,string> $viewSql view name => its SHOW CREATE VIEW text
 * @return list<string>
 */
function backup_order_views(array $viewSql): array {
    $out = [];
    $state = [];   // 1 visiting, 2 done
    $skel = array_map('backup_view_sql_skeleton', $viewSql);   // IT-RT9: no string literal or comment can look like a table reference
    // IT-RT13: EXTRACT(unit FROM col) and TRIM([BOTH|LEADING|TRAILING] x FROM col) use the word FROM for something that is not a table list: with a column that has the name
    // of another view it made a false edge, which cut the real dependency as a "cycle". Their FROM is renamed (balanced parentheses allowed before it).
    $skel = array_map('backup_rename_extract_trim_from', $skel);   // IT-RT14: a linear scan (the recursive regex ran out of PCRE JIT stack at about 8 KB of argument and its NULL became an empty skeleton)
    $cte = [];   // IT-RT10: view => [name defined by its own WITH clause => true]
    foreach ($skel as $vn => $text) {
        if (preg_match_all('/(?:\bwith\s+(?:recursive\s+)?|,\s*)(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))\s*(?:\([^()]*\))?\s*as\s*\(/i', $text, $mm)) {
            // IT-RT12: MariaDB prints a CTE name UNQUOTED in SHOW CREATE VIEW (MySQL quotes it): read both spellings
            foreach ($mm[1] as $ix => $nm0) {
                $nm0 = $nm0 !== '' ? str_replace('``', '`', $nm0) : (string) $mm[2][$ix];
                $cte[(string) $vn][$nm0] = true;
            }
        }
    }
    $visit = function (string $v) use (&$visit, &$out, &$state, $viewSql, $skel, $cte): void {
        if (isset($state[$v])) { return; }
        $state[$v] = 1;
        foreach ($viewSql as $other => $_) {
            // IT-RT8: a view is a dependency only where its name is a TABLE reference: after FROM, JOIN or a comma of the FROM list (optionally
            // `db`.-qualified, inside parentheses), never as a column alias (AS `x`) or a qualifier (`x`.`col`); a plain text match let a column
            // alias equal to another view's name reverse a real dependency
            $nm = preg_quote('`' . str_replace('`', '``', (string) $other) . '`', '/');
            // IT-RT10: SHOW CREATE VIEW prints a comma join as "join", so a "," never introduces a table: the old comma alternative read an ORDER BY / GROUP BY
            // alias (",`u_beta`") as a table and cut the real dependency in the wrong place. A name a view defines itself in a WITH clause is not another view.
            if ((string) $other !== $v && !isset($state[$other]) && !isset($cte[$v][(string) $other])
                // IT-RT9: STRAIGHT_JOIN is a join too (\bjoin has no word boundary inside it)
                && preg_match('/\b(?:from|straight_join|join)[\s(]*(?:`(?:[^`]|``)+`\.)?' . $nm . '(?![.(])/i', $skel[$v]) === 1) {
                $visit((string) $other);
            }
        }
        $state[$v] = 2;
        $out[] = $v;
    };
    foreach (array_keys($viewSql) as $v) { $visit((string) $v); }
    return $out;
}

/**
 * $ledgerHead (by reference) receives the Training ledger head read INSIDE the dump's
 * consistent snapshot - ['seq' => int, 'hash' => string] - or stays null when the install has
 * no training_ledger_head table (pre-2.6.91) or the read fails. Callers write it into
 * version.txt, which anchors the hash chain outside the database (plan A8): a restored or
 * tampered database whose chain no longer reaches that head is detectable.
 */
/**
 * IT-RT13: true for a column whose value the server computes (cannot be written by INSERT). information_schema.COLUMNS.EXTRA: MariaDB 'VIRTUAL GENERATED' /
 * 'STORED GENERATED' / (old) 'PERSISTENT' / 'VIRTUAL' / 'STORED'; MySQL 8 'VIRTUAL GENERATED' / 'STORED GENERATED'. MySQL 8 also writes 'DEFAULT_GENERATED' (and
 * 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP') for an ordinary DEFAULT expression: that column IS written. GENERATION_EXPRESSION is non-empty only for real ones.
 */
function backup_column_is_generated(string $extra, ?string $generationExpression = null): bool {
    if (trim((string) $generationExpression) !== '') {
        return true;
    }

    return preg_match('/(?<![A-Za-z0-9_])(VIRTUAL|STORED|PERSISTENT)(?![A-Za-z0-9_])/i', $extra) === 1;
}

function dump_database_streaming(mysqli $mysqli, string $sqlFile, ?array &$ledgerHead = null): void {
    $fh = fopen($sqlFile, 'wb');
    if (!$fh) { http_response_code(500); exit("Cannot open dump file"); }

    fwrite_ln($fh, "-- " . APP_NAME . " DB Dump | Generated: " . date('Y-m-d H:i:s'));
    fwrite_ln($fh, "SET NAMES 'utf8mb4';");
    // IT-RT16: TIMESTAMP columns are dumped as text in the SESSION's zone; the web session runs in the company's zone, and the CLI import is pinned to UTC, so the same
    // dump restored through two tools gave different instants. The dump is read in UTC and says so (the restore tools pin '+00:00' as well).
    fwrite_ln($fh, "SET TIME_ZONE = '+00:00';");
    fwrite_ln($fh, "SET FOREIGN_KEY_CHECKS = 0;");
    fwrite_ln($fh, "SET UNIQUE_CHECKS = 0;");
    fwrite_ln($fh, "SET AUTOCOMMIT = 0;");
    fwrite_ln($fh, "");

    // One consistent read view for the whole dump. Without it every table's
    // SELECT ran in its own autocommit snapshot, so a backup taken while
    // people were working could capture a child row whose parent was written
    // a moment later (or a counter ahead of the rows it counts) - a restore
    // then brings back data that never existed together. All tables are
    // InnoDB, and a consistent-snapshot read takes no locks, so writers are
    // never blocked by a backup.
    $mysqli->query("SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $prevTz = null;
    $tzRes = $mysqli->query("SELECT @@session.time_zone");
    if ($tzRes) { $tzRow = $tzRes->fetch_row(); $prevTz = isset($tzRow[0]) ? (string) $tzRow[0] : null; $tzRes->close(); }
    $mysqli->query("SET SESSION time_zone = '+00:00'");
    $mysqli->query("START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY");
    // IT-RT17: a query that throws midway (strict mysqli reporting) used to leave the request session in UTC, inside an open read-only snapshot: the rest of the request then ran in the wrong zone
    try {

    $tables = []; $views = [];
    $res = $mysqli->query("SHOW FULL TABLES");
    while ($row = $res->fetch_array(MYSQLI_NUM)) {
        strtoupper($row[1] ?? '') === 'VIEW' ? ($views[] = $row[0]) : ($tables[] = $row[0]);
    }
    $res->close();

    foreach ($tables as $table) {
        $qt = '`' . str_replace('`', '``', (string) $table) . '`';   // IT-RT14: a backtick in a table name is doubled everywhere it is quoted
        $cr = $mysqli->query("SHOW CREATE TABLE {$qt}");
        if (!$cr) continue;
        $createSQL = array_values($cr->fetch_assoc())[1] ?? '';
        $cr->close();
        fwrite_ln($fh, "DROP TABLE IF EXISTS {$qt};");
        fwrite_ln($fh, $createSQL . ";");
        fwrite_ln($fh, "");
        // Raw telemetry is rebuildable and huge (device_metric_samples: ~11M rows / ~1 GB on a busy install). Reading it
        // held a PHP worker for minutes and starved the pool (Cloudflare 524), so the dump keeps the table's structure
        // and skips its rows. Restores bring the table back empty; agents repopulate it on their next check-in.
        if (in_array($table, BACKUP_SKIP_DATA_TABLES, true)) {
            fwrite_ln($fh, "-- rows of `{$table}` are intentionally not backed up (raw telemetry)");
            fwrite_ln($fh, "");
            continue;
        }
                // IT-RT12: a generated column (VIRTUAL / STORED / PERSISTENT) cannot be given a value by INSERT, so a table that has one could never be restored: leave those columns out.
        // IT-RT13: judged by backup_column_is_generated() (the exact EXTRA words, never a LIKE '%GENERATED%': MySQL 8 says DEFAULT_GENERATED for DEFAULT CURRENT_TIMESTAMP),
        // and the SELECT / INSERT use an explicit column list so INVISIBLE columns are dumped too ("SELECT *" leaves them out)
        $dumpCols = [];
        $gr = $mysqli->query("SELECT COLUMN_NAME, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $mysqli->real_escape_string($table)
            . "' ORDER BY ORDINAL_POSITION");
        if ($gr) {
            while ($g = $gr->fetch_row()) {
                if (!backup_column_is_generated((string) $g[1], $g[2] === null ? null : (string) $g[2])) { $dumpCols[] = '`' . str_replace('`', '``', (string) $g[0]) . '`'; }
            }
            $gr->close();
        }
        $selList = $dumpCols ? implode(', ', $dumpCols) : '*';
        $dr = $mysqli->query("SELECT {$selList} FROM {$qt}", MYSQLI_USE_RESULT);
        if ($dr) {
            // IT-RT5: a BIT column comes back as decimal text ('21'), which does not load into a bit(5); it is written as a bit literal (b'10101')
            $bitCols = [];
            foreach ($dr->fetch_fields() as $fld) {
                if ($fld->type === MYSQLI_TYPE_BIT) { $bitCols[$fld->name] = true; }
            }
            while ($row = $dr->fetch_assoc()) {
                $cols = array_map(fn($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row));   // IT-RT14: a backtick is doubled (real_escape_string does not)
                $vals = [];
                foreach ($row as $cn => $v) {
                    $vals[] = is_null($v) ? 'NULL' : (isset($bitCols[$cn]) && ctype_digit((string) $v) ? backup_bit_literal((string) $v) : "'" . $mysqli->real_escape_string($v) . "'");
                }
                fwrite_ln($fh, "INSERT INTO {$qt} (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");");
            }
            $dr->close();
            fwrite_ln($fh, "");
        }
    }

    $tr = $mysqli->query("SHOW TRIGGERS");
    if ($tr) {
        while ($t = $tr->fetch_assoc()) {
            $qtr = '`' . str_replace('`', '``', (string) $t['Trigger']) . '`';   // IT-RT15: a backtick in an object name is doubled everywhere it is quoted
            $cr2 = $mysqli->query("SHOW CREATE TRIGGER {$qtr}");
            if ($cr2) {
                $row = $cr2->fetch_assoc();
                $sql = rivetSqlRewriteString($row['SQL Original Statement'] ?? ($row['Create Trigger'] ?? ''));
                $cr2->close();
                // IT-RT4: a BEGIN ... END body has bare ";" inside, so it needs its own delimiter (like the routines below)
                fwrite_ln($fh, "DROP TRIGGER IF EXISTS {$qtr};");
                fwrite_ln($fh, "DELIMITER $$");
                fwrite_ln($fh, $sql);
                fwrite_ln($fh, '$$');   // IT-RT5: on its own line - a body ending in a "-- comment" would swallow a "$$" glued to it
                fwrite_ln($fh, "DELIMITER ;");
                fwrite_ln($fh, "");
            }
        }
        $tr->close();
    }

    // Stored procedures/functions - parity with deploy/backup.sh's mysqldump, which is run with
    // --routines. This install currently defines none (verified via information_schema.ROUTINES),
    // but the two backup tools must stay equivalent regardless of what any given install has, or a
    // routine added later would silently vanish from every admin-panel backup while still showing
    // up fine in a deploy/backup.sh one. DEFINER account names are written as CURRENT_USER
    // (deploy/lib/sql_restore.php), so the dump imports on a server with another account.
    $dbNameRow = $mysqli->query('SELECT DATABASE() AS db')?->fetch_assoc();
    $dbName = $dbNameRow['db'] ?? '';
    if ($dbName !== '') {
        foreach (['PROCEDURE', 'FUNCTION'] as $routineType) {
            $rr = $mysqli->query("SHOW {$routineType} STATUS WHERE Db = '" . $mysqli->real_escape_string($dbName) . "'");
            if (!$rr) continue;
            while ($routine = $rr->fetch_assoc()) {
                $rName = $routine['Name'];
                $qrn = '`' . str_replace('`', '``', (string) $rName) . '`';
                $cr3 = $mysqli->query("SHOW CREATE {$routineType} {$qrn}");
                if (!$cr3) continue;
                $row = $cr3->fetch_assoc();
                // MySQL/MariaDB names this column "Create Function"/"Create Procedure" (title case),
                // NOT "Create FUNCTION"/"Create PROCEDURE" (matching $routineType's own all-caps
                // casing) - array keys are case-sensitive, so looking it up with $routineType's raw
                // casing silently missed on every row, always falling through to '' and skipping
                // every routine without ever raising an error. Confirmed empirically (this was NOT
                // caught by testing, since the install this was written against had zero routines to
                // exercise it against - see the comment above this loop).
                $sql = $row['Create ' . ucfirst(strtolower($routineType))] ?? '';
                $cr3->close();
                if ($sql === '') continue;
                $sql = rivetSqlRewriteString($sql);
                fwrite_ln($fh, "DROP {$routineType} IF EXISTS {$qrn};");
                fwrite_ln($fh, "DELIMITER $$");
                fwrite_ln($fh, $sql);
                fwrite_ln($fh, '$$');   // IT-RT5: own line (see the trigger loop)
                fwrite_ln($fh, "DELIMITER ;");
                fwrite_ln($fh, "");
            }
            $rr->close();
        }
    }

    // IT-RT5: views come AFTER the triggers and routines: a view may call a stored function, which must exist when the view is created.
    // IT-RT7: and after the views they select from (a view over another view failed to restore when its name sorted first): read every definition,
    // then write each view after the views its text names (a name inside backticks; a false match only adds an ordering, a cycle is cut where it closes).
    $viewSql = [];
    foreach ($views as $view) {
        $vr = $mysqli->query("SHOW CREATE VIEW `" . str_replace('`', '``', (string) $view) . "`");
        if ($vr) {
            $row = $vr->fetch_assoc();
            $viewSql[$view] = rivetSqlRewriteString((string) ($row['Create View'] ?? ''));
            $vr->close();
        }
    }
    foreach (backup_order_views($viewSql) as $view) {
        fwrite_ln($fh, "DROP VIEW IF EXISTS `" . str_replace('`', '``', (string) $view) . "`;");
        fwrite_ln($fh, $viewSql[$view] . ";");
        fwrite_ln($fh, "");
    }

    // Training ledger head, from the same snapshot as the rows dumped above.
    $ledgerHead = null;
    if (in_array('training_ledger_head', $tables, true)) {
        try {
            $lh = $mysqli->query("SELECT lhead_last_seq, lhead_last_hash FROM training_ledger_head WHERE lhead_id = 1");
            $lhRow = $lh ? $lh->fetch_assoc() : null;
            if ($lh) { $lh->close(); }
            if ($lhRow) {
                $ledgerHead = ['seq' => (int) $lhRow['lhead_last_seq'], 'hash' => (string) $lhRow['lhead_last_hash']];
            }
        } catch (\Throwable $e) {
            $ledgerHead = null;
        }
    }

    } finally {
        // Ends the read-only snapshot opened above (nothing to commit), whether the dump finished or threw.
        try { $mysqli->query("COMMIT"); } catch (\Throwable $e) { /* the connection is gone: nothing to restore */ }
        if ($prevTz !== null && preg_match('/^(SYSTEM|[+-]\d{1,2}:\d{2}|[A-Za-z0-9_\/+-]{1,64})$/', $prevTz)) {
            try { $mysqli->query("SET SESSION time_zone = '" . $mysqli->real_escape_string($prevTz) . "'"); } catch (\Throwable $e) { /* see above */ }   // the rest of the request keeps the company's zone
        }
    }

    fwrite_ln($fh, "SET FOREIGN_KEY_CHECKS = 1;");
    fwrite_ln($fh, "SET UNIQUE_CHECKS = 1;");
    fwrite_ln($fh, "COMMIT;");
    if (!fclose($fh)) {
        throw new BackupWriteFailed('The database dump could not be written (is the disk full?). No backup was made.');
    }
}

function zip_uploads(string $uploadsPath, string $zipFilePath): void {
    $zip = new ZipArchive();
    if ($zip->open($zipFilePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new BackupWriteFailed('The uploaded files could not be packed (is the disk full?). No backup was made.');
    }
    $real = realpath($uploadsPath);
    if (!$real || !is_dir($real)) { @$zip->close(); return; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $file) {
        if ($file->isDir() || $file->isLink()) continue;
        $fp = $file->getRealPath();
        if (!$fp || strpos($fp, $real . DIRECTORY_SEPARATOR) !== 0) continue;
        $rel = substr($fp, strlen($real) + 1);
        $zip->addFile($fp, $rel);
        // Training media (MP4, JPEG, PDF) is already compressed - deflating it again only
        // burns CPU on every backup. Store those entries as-is.
        if (strpos($rel, 'training/') === 0) {
            $zip->setCompressionName($rel, ZipArchive::CM_STORE);
        }
    }
    if (!@$zip->close()) {
        throw new BackupWriteFailed('The uploaded files could not be packed (is the disk full?). No backup was made.');
    }
}

/** Raised when a backup is requested without a usable backup passphrase. Callers show message(); cron logs it. */
class BackupPassphraseRequired extends RuntimeException {}
/** A store that this install keeps (the RMM PostgreSQL data store) could not be put into the backup: the run is recorded as FAILED and nothing is written. */
class BackupStoreFailed extends RuntimeException {}
/** The backup could not be written in full (full disk, a folder that cannot be written). A BackupStoreFailed: every caller already says so and keeps the older backups. */
class BackupWriteFailed extends BackupStoreFailed {}

/** Shortest backup passphrase the app accepts (the key that unlocks the settings key and every secret in a restore). */
const BACKUP_PASSPHRASE_MIN_LENGTH = 16;

/**
 * The saved backup passphrase if it is usable (set and at least BACKUP_PASSPHRASE_MIN_LENGTH characters), else null.
 * Reads the decrypted global (admin pages load it through load_global_settings; cron through backup_cron_settings).
 */
function backup_passphrase_or_null(): ?string {
    $p = (string) ($GLOBALS['config_backup_passphrase'] ?? '');
    return strlen($p) >= BACKUP_PASSPHRASE_MIN_LENGTH ? $p : null;
}

/** Refuses (throws) when no usable passphrase is configured. Every backup path goes through build_backup(), which calls this. */
function backup_require_passphrase(): string {
    $p = backup_passphrase_or_null();
    if ($p === null) {
        throw new BackupPassphraseRequired(
            'A backup passphrase of at least ' . BACKUP_PASSPHRASE_MIN_LENGTH . ' characters is required before any backup can be built. '
            . 'Set one under Admin > Backup > Backup encryption passphrase, and store it somewhere other than this server.'
        );
    }
    return $p;
}

/** Short, non-reversible identifier for the settings key, written to manifests so a restore can tell which key a backup needs. */
function backup_settings_key_fingerprint(string $key): string {
    return $key === '' ? '' : substr(hash('sha256', 'rivetit-settings-key-fingerprint|v1|' . $key), 0, 16);
}

/**
 * The one thing db.sql + uploads.zip never carried: config.php's $config_settings_enc_key. Without
 * it, restoring this backup onto a different config.php (a fresh install's own freshly generated
 * key) leaves every SMTP/IMAP password, RMM/webhook secret and the wrapped credentials-vault master
 * key in db.sql undecryptable - the backup has the bytes but isn't actually restorable.
 *
 * The key is written ONLY inside the passphrase-encrypted manifest (backup-manifest.json.enc). A
 * manifest that cannot be encrypted (no passphrase passed) carries a key FINGERPRINT only, never the
 * key itself; a restore from such a manifest needs the operator to supply the key. build_backup()
 * never takes that path (it refuses to run without a passphrase); it exists for callers and tests.
 * Same shape as deploy/backup.sh's own manifest (schema_version, db_name, installation_id,
 * backup_timestamp), so deploy/restore.sh's key-recovery step can read either tool's file, and the
 * same admin-set passphrase decrypts either.
 *
 * @return array{name: string, path: string} the temp file to add to the zip, and its entry name
 *         (backup-manifest.json.enc, or backup-manifest.json when $passphrase is empty)
 */
function build_backup_manifest(mysqli $mysqli, string $baseName, ?string $passphrase): array {
    $manifestFile = tempnam(sys_get_temp_dir(), $baseName . '_man_');
    @chmod($manifestFile, 0600);

    $dbNameRow = $mysqli->query('SELECT DATABASE() AS db')?->fetch_assoc();
    $settingsKey = (string) ($GLOBALS['config_settings_enc_key'] ?? '');
    $encrypted   = $passphrase !== null && $passphrase !== '';
    $data = [
        'schema_version'               => 2,
        'db_name'                      => $dbNameRow['db'] ?? 'N/A',
        'installation_id'              => $GLOBALS['installation_id'] ?? 'N/A',
        'settings_enc_key_fingerprint' => backup_settings_key_fingerprint($settingsKey),
        'backup_timestamp'             => date('YmdHis'),
    ];
    // The key file's keys by kid and fingerprint (no key material): lets a restore see which key file the secrets in this backup need.
    if (class_exists(\ITFlow\Crypto\KeyStore::class)) {
        $ks = \ITFlow\Crypto\KeyStore::load();
        if ($ks->source === 'file' && $ks->ring->hasActive()) {
            $data['keyring'] = [];
            foreach ($ks->ring->kids() as $kid) {
                $data['keyring'][$kid] = $ks->ring->fingerprint($kid);
            }
            $data['keyring_active'] = $ks->ring->activeKid();
        }
    }
    // The key itself only ever goes into a manifest that is about to be encrypted.
    if ($encrypted) {
        $data['settings_enc_key'] = $settingsKey;
    }
    file_put_contents($manifestFile, json_encode($data, JSON_PRETTY_PRINT));

    if (!$encrypted) {
        return ['name' => 'backup-manifest.json', 'path' => $manifestFile];
    }

    // Same scheme as deploy/backup.sh: openssl enc -aes-256-cbc -pbkdf2 -salt -pass file:<tmp>.
    // Shelling out to the real openssl binary (rather than reimplementing its salted-header +
    // PBKDF2 framing in PHP) is what guarantees deploy/restore.sh's `openssl enc -d` can decrypt
    // this exact file with the exact same command it already uses.
    $passFile = tempnam(sys_get_temp_dir(), $baseName . '_pass_');
    @chmod($passFile, 0600);
    file_put_contents($passFile, $passphrase);
    $encFile = $manifestFile . '.enc';
    $cmd = sprintf(
        'openssl enc -aes-256-cbc -pbkdf2 -salt -in %s -out %s -pass file:%s 2>&1',
        escapeshellarg($manifestFile),
        escapeshellarg($encFile),
        escapeshellarg($passFile)
    );
    exec($cmd, $out, $exitCode);
    @unlink($passFile);
    @unlink($manifestFile);
    if ($exitCode !== 0 || !is_file($encFile)) {
        // Never silently fall back to plaintext when the admin explicitly opted into encryption -
        // fail the whole backup instead, the same way a failed mysqli/zip open does above.
        error_log('Backup: openssl manifest encryption failed: ' . implode(' ', $out));
        throw new BackupWriteFailed('The backup manifest could not be encrypted (is the disk full?). No backup was made.');
    }
    @chmod($encFile, 0600);
    return ['name' => 'backup-manifest.json.enc', 'path' => $encFile];
}


/**
 * RivetCore 1.0.0-rc.41 (issue #89 phase 4) RivetCore\Rmm\Store\BackupHook: when the RMM data store setting is 'postgres', dump that second database
 * into $outFile (a pg_dump custom-format file, the same member name deploy/backup.sh uses: rmm-postgres.dump).
 * Connection details come only from the stored data store setting; the password reaches the process through a 0600 PGPASSFILE that is shredded
 * afterwards (peer authentication needs none) - never an argument, never logged, never in an error message.
 *
 * @return ?bool null: the store is MariaDB, nothing to dump. true: dumped. false: the store is PostgreSQL and the dump failed ($error says why, without secrets).
 */
function backup_rmm_postgres_dump(mysqli $mysqli, string $outFile, ?string &$error = null): ?bool {
    $error = null;
    $passFile = null;
    try {
        require_once dirname(__DIR__, 2) . '/includes/event_bus.php';
        require_once dirname(__DIR__, 2) . '/includes/rmm_bootstrap.php';
        $rmm = rivetRmmModule($mysqli);
        if ($rmm->settings()->dataStore() !== \RivetCore\Rmm\Store\RmmDataStoreKind::POSTGRES) {
            return null;
        }
        $cfg = $rmm->dataStoreSwitch()->postgresConfig();
        if ($cfg === null) {
            $error = 'the RMM data store is PostgreSQL but no connection is saved';
            return false;
        }
        $cmd = \RivetCore\Rmm\Store\BackupHook::command('postgres', $cfg, dirname(__DIR__, 2) . '/vendor/rivet/rivet-core');
        $env = $cmd['env'] + ['PATH' => '/usr/local/bin:/usr/bin:/bin'];
        if (!is_file($cmd['argv'][0]) || !is_readable($cmd['argv'][0])) {
            $error = 'the PostgreSQL dump script is missing or cannot be read (' . $cmd['argv'][0] . '). Run "composer install --no-dev" in the install folder';
            return false;
        }
        if ($cfg->password() !== '') {
            $passFile = tempnam(sys_get_temp_dir(), 'rivetit-pgpass-');
            @chmod($passFile, 0600);
            $esc = static fn (string $v): string => str_replace([':', '\\'], ['\\:', '\\\\'], $v);
            file_put_contents($passFile, $esc($cfg->host) . ':' . $cfg->port . ':' . $esc($cfg->database) . ':' . $esc($cfg->user) . ':' . $esc($cfg->password()) . "\n");
            $env['PGPASSFILE'] = $passFile;
        }
        $out = @fopen($outFile, 'wb');
        if ($out === false) {
            $error = 'the PostgreSQL dump file could not be created';
            return false;
        }
        @chmod($outFile, 0600);
        // Through bash, so that the backup does not depend on the file mode composer or the installer left on the script.
        $proc = proc_open(array_merge(['/bin/bash'], $cmd['argv']), [0 => ['file', '/dev/null', 'r'], 1 => $out, 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            fclose($out);
            $error = 'the PostgreSQL dump script could not be started with /bin/bash';
            return false;
        }
        $stderr = stream_get_contents($pipes[2], 4096) ?: '';
        fclose($pipes[2]);
        $rc = proc_close($proc);
        fclose($out);
        if ($rc !== 0 || !is_file($outFile) || filesize($outFile) === 0) {
            // The exit status and a short, single-line tail of pg_dump's own message (it never prints the password).
            $error = backup_rmm_postgres_reason($rc, $stderr);
            return false;
        }
        return true;
    } catch (\Throwable $e) {
        $error = 'the RMM PostgreSQL store could not be dumped: ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '', 0, 200);
        return false;
    } finally {
        if ($passFile !== null) {
            @file_put_contents($passFile, str_repeat("\0", 256));
            @unlink($passFile);
        }
    }
}

/** Why the PostgreSQL dump failed, in words an administrator can act on, followed by the tool's own message. */
function backup_rmm_postgres_reason(int $rc, string $stderr): string
{
    $tail = trim(preg_replace('/\s+/', ' ', $stderr) ?? '');
    $why = 'pg_dump of the RMM store failed (exit ' . $rc . ')';
    if (str_contains($tail, 'not found on PATH')) {
        $why = 'pg_dump is not installed on this server (install the PostgreSQL client package)';
    } elseif (str_contains($tail, 'server version mismatch')) {
        $why = 'the installed pg_dump is older than the PostgreSQL server (install the client package of the server\'s major version)';
    }

    return $why . ($tail !== '' ? ': ' . substr($tail, 0, 200) : '');
}

/**
 * '' when there is room for a backup, else why not. The dump and the uploads zip are made in the temp folder, the final zip (and ZipArchive's
 * own working copy) in the backups folder. A server that will not say how much is free is not refused: the writes are checked anyway.
 */
function backup_space_problem(int $dbBytes, int $uploadBytes, string $tmpDir, string $backupDir, ?callable $free = null): string {
    $free ??= static fn (string $dir) => function_exists('disk_free_space') ? @disk_free_space($dir) : false;
    $one = $dbBytes + $uploadBytes + 20 * 1048576;
    $sameDisk = (@stat($tmpDir)['dev'] ?? 0) === (@stat($backupDir)['dev'] ?? -1);
    foreach ($sameDisk ? [$backupDir => 2 * $one] : [$tmpDir => $one, $backupDir => $one] as $dir => $need) {
        $has = $free($dir);
        if ($has !== false && $has < $need) {
            return 'Not enough free disk space for a backup in ' . $dir . ': about ' . (int) ceil($need / 1048576) . ' MB are needed, '
                . (int) floor($has / 1048576) . ' MB are free. No backup was made.';
        }
    }

    return '';
}

/**
 * Removes what a killed or timed-out backup run left in the backups folder: its hidden partial zip (and ZipArchive's working copy of it). Only
 * files older than a day, so a run that is going on is never touched.
 */
function backup_remove_stale_partials(string $backupDir): void {
    foreach (@scandir($backupDir) ?: [] as $name) {
        $path = "$backupDir/$name";
        if (preg_match('/^\.itflow_\d{14}_(manual|auto)\.partial(\.[A-Za-z0-9]{6})?$/D', $name) && is_file($path) && !is_link($path)
            && (int) @filemtime($path) < time() - 86400) {
            @unlink($path);
        }
    }
}

/** Database (without the tables whose rows the dump leaves out) and uploaded files, in bytes, as the space check counts them. @return array{0:int,1:int} */
function backup_source_bytes(mysqli $mysqli, string $uploadsPath): array {
    $skip = implode(',', array_map(static fn (string $t): string => "'" . $mysqli->real_escape_string($t) . "'", BACKUP_SKIP_DATA_TABLES));
    $r = $mysqli->query("SELECT COALESCE(SUM(data_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name NOT IN ($skip)");
    $db = $r ? (int) ($r->fetch_row()[0] ?? 0) : 0;
    $files = 0;
    $real = realpath($uploadsPath);
    if ($real !== false && is_dir($real)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && !$f->isLink()) { $files += (int) $f->getSize(); }
        }
    }

    return [$db, $files];
}

/**
 * '' when the finished zip opens, holds the named entries, every entry reads back whole and the database dump ends with its last line; else what
 * is wrong.
 *
 * @param list<string> $expected
 */
function backup_zip_problem(string $path, array $expected = ['db.sql']): string {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return 'the zip does not open';
    }
    $why = '';
    foreach ($expected as $name) {
        if ($zip->locateName($name) === false) { $why = "it lacks $name"; break; }
    }
    for ($i = 0; $why === '' && $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = (string) ($stat['name'] ?? '');
        $in = @$zip->getStream($name);
        if ($in === false) {
            $why = "$name cannot be read";
            break;
        }
        $read = 0;
        $tail = '';
        while (!feof($in)) {
            $chunk = @fread($in, 1 << 20);
            if ($chunk === false || $chunk === '') { break; }
            $read += strlen($chunk);
            $tail = substr($tail . substr($chunk, -64), -64);
        }
        fclose($in);
        if ($read !== (int) ($stat['size'] ?? -1)) {
            $why = "$name is cut short";
        } elseif ($name === 'db.sql' && !str_ends_with(rtrim($tail), 'COMMIT;')) {
            $why = 'the database dump has no end line';
        }
    }
    $zip->close();

    return $why;
}

/** The database version for version.txt. The cron jobs do not load CURRENT_DATABASE_VERSION, so it is read from the settings table there. */
function backup_database_version(mysqli $mysqli): string {
    if (defined('CURRENT_DATABASE_VERSION')) {
        return (string) CURRENT_DATABASE_VERSION;
    }
    $r = $mysqli->query('SELECT config_current_database_version FROM settings WHERE company_id = 1 LIMIT 1');
    $version = $r ? (string) ($r->fetch_row()[0] ?? '') : '';

    return $version === '' ? 'N/A' : $version;
}

/**
 * Build a complete backup zip. Returns path to the zip (caller must delete temp files).
 * $type: 'manual' or 'auto'
 */
function build_backup(mysqli $mysqli, string $type, string $backupDir): array {
    // Refuse before any temp file or dump is created. Throws BackupPassphraseRequired.
    $passphrase   = backup_require_passphrase();
    backup_remove_stale_partials($backupDir);   // first: the room they take is room this run may need
    // Status record (Recovery): a failed or interrupted run is alerted, see src/Recovery/BackupStatus.php.
    $statusId     = \ITFlow\Recovery\BackupStatus::begin($mysqli, $type === 'auto' ? 'app_auto' : 'app_manual');
    $tmp = [];   // every temporary file of this run, the unfinished zip included
    try {
        return backup_write_zip($mysqli, $type, $backupDir, $passphrase, $statusId, $tmp);
    } catch (\Throwable $e) {
        \ITFlow\Recovery\BackupStatus::finish($mysqli, $statusId, ['ok' => false, 'error' => $e instanceof BackupWriteFailed || !($e instanceof BackupStoreFailed)
            ? $e->getMessage() : 'the RMM PostgreSQL store was not included: ' . $e->getMessage()]);
        throw $e instanceof BackupStoreFailed ? $e : new BackupWriteFailed($e->getMessage(), 0, $e);
    } finally {
        foreach ($tmp as $f) { @unlink($f); }
    }
}

/** The work of build_backup(). @param list<string> $tmp filled with the temporary files; build_backup() removes them however this ends. */
function backup_write_zip(mysqli $mysqli, string $type, string $backupDir, string $passphrase, ?int $statusId, array &$tmp): array {
    $timestamp    = date('YmdHis');
    $baseName     = "itflow_{$timestamp}_{$type}";
    $sqlFile      = tempnam(sys_get_temp_dir(), $baseName . '_sql_');
    $uploadsZip   = tempnam(sys_get_temp_dir(), $baseName . '_upl_');
    $versionFile  = tempnam(sys_get_temp_dir(), $baseName . '_ver_');
    $finalZip     = $backupDir . "/{$baseName}.zip";
    // written under a name the list and the retention do not see, and renamed only once it has been read back
    $partZip      = $backupDir . "/.{$baseName}.partial";
    array_push($tmp, $sqlFile, $uploadsZip, $versionFile, $partZip);

    foreach ([$sqlFile, $uploadsZip, $versionFile] as $f) @chmod($f, 0600);

    [$dbBytes, $uploadBytes] = backup_source_bytes($mysqli, dirname(__DIR__, 2) . '/uploads');
    $noRoom = backup_space_problem($dbBytes, $uploadBytes, sys_get_temp_dir(), $backupDir, $GLOBALS['backup_free_space'] ?? null);
    if ($noRoom !== '') {
        throw new BackupWriteFailed($noRoom);
    }

    $ledgerHead = null;
    dump_database_streaming($mysqli, $sqlFile, $ledgerHead);
    $restorable = backup_dump_restorable($mysqli, $sqlFile);
    zip_uploads(dirname(__DIR__, 2) . '/uploads', $uploadsZip);

    $commitHash = trim(@shell_exec('git log -1 --format=%H 2>/dev/null') ?: 'N/A');
    $dbSha      = hash_file('sha256', $sqlFile) ?: 'N/A';
    $upSha      = hash_file('sha256', $uploadsZip) ?: 'N/A';

    $meta  = APP_NAME . " Backup Metadata\n";
    $meta .= "Generated: " . date('Y-m-d H:i:s') . "\n";
    $meta .= "Type: $type\n";
    $meta .= "Git Commit: $commitHash\n";
    $meta .= APP_NAME . " Version: " . (defined('APP_VERSION') ? APP_VERSION : 'N/A') . "\n";
    $meta .= "DB Version: " . backup_database_version($mysqli) . "\n";
    $meta .= "SHA256 db.sql: $dbSha\n";
    $meta .= "SHA256 uploads.zip: $upSha\n";
    if ($ledgerHead !== null) {
        $meta .= "Training ledger head: #{$ledgerHead['seq']} {$ledgerHead['hash']}\n";
    }

    $manifest   = build_backup_manifest($mysqli, $baseName, $passphrase);
    $meta      .= "Manifest: {$manifest['name']} (encrypted with the saved backup passphrase)\n";
    $tmp[] = $manifest['path'];
    if (file_put_contents($versionFile, $meta) !== strlen($meta)) {
        throw new BackupWriteFailed('The backup could not be written (is the disk full?). No backup was made.');
    }

    $final = new ZipArchive();
    if ($final->open($partZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new BackupWriteFailed('The backup zip could not be created in the backups folder. No backup was made.');
    }
    $final->addFile($sqlFile,         'db.sql');
    $final->addFile($uploadsZip,      'uploads.zip');
    $final->addFile($versionFile,     'version.txt');
    $final->addFile($manifest['path'], $manifest['name']);
    // The RMM PostgreSQL store (only when the data store setting says so). A dump that was expected and did not happen fails the whole run.
    $pgFile = null;
    $stores = ['control_db'];
    $pgDump = null;
    if (class_exists(\RivetCore\Rmm\Store\BackupHook::class)) {
        $pgFile = tempnam(sys_get_temp_dir(), $baseName . '_pg_');
        @chmod($pgFile, 0600);
        $tmp[] = $pgFile;
        $pgError = null;
        $pgDump = backup_rmm_postgres_dump($mysqli, $pgFile, $pgError);
        if ($pgDump === false) {
            @$final->close();
            throw new BackupStoreFailed('The backup was NOT written: ' . $pgError);
        }
        if ($pgDump === true) {
            $final->addFile($pgFile, 'rmm-postgres.dump');
            $stores[] = 'rmm_postgres';
        }
    }
    // Table snapshot for the restore drill (table-snapshot.json, counts only, no secrets). Separate from the manifest on purpose.
    $snapshotFile = \ITFlow\Recovery\TableSnapshot::toTempFile($mysqli, $baseName);
    if ($snapshotFile !== null) {
        $tmp[] = $snapshotFile;
        $final->addFile($snapshotFile, \ITFlow\Recovery\TableSnapshot::ENTRY);
    }
    // IT-DS-8: sign every entry (name + SHA-256) with an HMAC keyed from the settings key, in its own clear-text entry, so deploy/restore_admin_zip.sh
    // can refuse a zip whose db.sql / uploads.zip / manifest / file list was altered after this point. Written last: it covers everything above.
    $signed = ['db.sql' => $sqlFile, 'uploads.zip' => $uploadsZip, 'version.txt' => $versionFile, $manifest['name'] => $manifest['path']];
    if ($pgFile !== null && $pgDump === true) { $signed['rmm-postgres.dump'] = $pgFile; }
    if ($snapshotFile !== null) { $signed[\ITFlow\Recovery\TableSnapshot::ENTRY] = $snapshotFile; }
    $integrityJson = \ITFlow\Recovery\BackupIntegrity::build($signed, (string) ($GLOBALS['config_settings_enc_key'] ?? ''));
    if ($integrityJson !== null) {
        $final->addFromString(\ITFlow\Recovery\BackupIntegrity::ENTRY, $integrityJson);
    } else {
        error_log('Backup: no settings key available, the zip is not signed (restore_admin_zip.sh will need --allow-unsigned).');
    }
    if (!@$final->close()) {
        throw new BackupWriteFailed('The backup zip could not be written out (is the disk full, or a file gone from uploads/?). No backup was made.');
    }
    $problem = backup_zip_problem($partZip, array_keys($signed));
    if ($problem !== '') {
        throw new BackupWriteFailed("The backup zip is not usable: $problem. No backup was made.");
    }
    @chmod($partZip, 0640);
    if (!@rename($partZip, $finalZip)) {
        throw new BackupWriteFailed('The finished backup could not be given its name in the backups folder. No backup was made.');
    }

    $zipOk = is_file($finalZip) && filesize($finalZip) > 0;
    if ($zipOk && $restorable === null) {
        @unlink($finalZip . '.unrestorable');   // IT-RT16: a stale marker of an earlier, refused run of the same name must not make a good zip look refused
    }
    if ($zipOk && $restorable !== null) {
        @touch($finalZip . '.unrestorable');   // IT-RT14: prune_backups() and the pre-update "recent backup" reuse must not count this zip as a safety net
        @chmod($finalZip . '.unrestorable', 0640);
    }
    \ITFlow\Recovery\BackupStatus::finish($mysqli, $statusId, [
        'ok'     => $zipOk && $restorable === null,   // IT-RT9: a dump the restore tools would refuse is a failed backup, found today and not on the day of the restore
        'file'   => $finalZip,
        'size'   => $zipOk ? filesize($finalZip) : null,
        'sha256' => $zipOk ? (hash_file('sha256', $finalZip) ?: null) : null,
        'stores' => $stores,
        'error'  => !$zipOk ? 'the backup zip could not be finalized (disk full or permissions on the backups folder)' : $restorable,
    ]);

    return ['path' => $finalZip, 'name' => basename($finalZip), 'restorable' => $restorable === null, 'restorable_reason' => $restorable];   // IT-RT10: callers can tell the admin
}

/**
 * IT-RT9: the restore tools (deploy/restore_admin_zip.sh, the setup wizard, the restore drill) read db.sql through deploy/lib/sql_dump_filter.php and refuse what
 * it does not accept (for example a /* comment *\/ inside a trigger or routine body); that used to show only on the day of the restore. The fresh dump is run
 * through the same checker now. Returns null when it passes (or the checker is not installed), else the reason, which names the line and the statement type.
 */
function backup_dump_restorable(mysqli $mysqli, string $sqlFile): ?string {
    $filter = dirname(__DIR__, 2) . '/deploy/lib/sql_dump_filter.php';
    if (!is_file($filter)) {
        return null;
    }
    require_once $filter;
    $fh = @fopen($sqlFile, 'rb');
    if (!$fh) {
        return null;
    }
    try {
        // IT-RT14: the schemas on the server (other than this one) and this schema's own name go to the checker, as the restore tools give them. The DEFINER / privilege checks
        // (which need the account the restore will use, unknown here) are NOT part of this check: it passes what the statement allowlist accepts, and those two run at restore time.
        $deny = [];
        $own = '';
        $ci = false;
        try {
            $own = (string) ($mysqli->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
            foreach ($mysqli->query('SHOW DATABASES') as $r) {
                $deny[] = (string) reset($r);
            }
            $ci = in_array((string) ($mysqli->query('SELECT @@lower_case_table_names')->fetch_row()[0] ?? '0'), ['1', '2'], true);
        } catch (\Throwable $e) {
            $deny = [];
        }
        $f = new RivetSqlDumpFilter($deny, (string) $mysqli->server_info);
        if ($own !== '' && method_exists($f, 'setOwnSchema')) {
            $f->setOwnSchema($own, $ci);
        }
        $t0 = microtime(true);
        $f->run($fh);
        // IT-RT15: the DEFINER check needs the account the restore will use (unknown here), so it cannot refuse; a definer that is not this connection's account is logged,
        // because the restore tools will refuse it unless they run as that account (or with RIVETIT_RESTORE_ALLOW_PRIVILEGED=1)
        try {
            $cu = strtolower((string) ($mysqli->query('SELECT CURRENT_USER()')->fetch_row()[0] ?? ''));
            foreach ($f->definers() as $d) {
                if ($cu !== '' && strtolower((string) $d) !== $cu) {
                    error_log('Backup: db.sql has an object with DEFINER ' . substr((string) $d, 0, 80) . ' (this account is ' . substr($cu, 0, 80) . '): the restore tools refuse it unless run as that account');
                    break;
                }
            }
        } catch (\Throwable $e) {
        }
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if ($ms > 5000) {
            error_log('Backup: restore check of db.sql took ' . $ms . ' ms (' . (int) @filesize($sqlFile) . ' bytes)');   // IT-RT14: the check re-reads the whole dump (about 9 MB/s)
        }

        return null;
    } catch (RuntimeException $e) {
        $why = 'the backup was written, but its db.sql would be refused by the restore tools: ' . substr($e->getMessage(), 0, 300) . ' (open db.sql at that line, fix the object it names and back up again)';
        error_log('Backup: ' . $why);

        return $why;
    } finally {
        fclose($fh);
    }
}

function prune_backups(string $backupDir, int $retainCount): void {
    $files = glob($backupDir . '/itflow_*.zip') ?: [];
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a)); // newest first
    // IT-RT14: a zip the restore tools would refuse (marker "<zip>.unrestorable", written by build_backup) does not take a retention slot: a run of refused nightly dumps used to
    // push every restorable backup out. Restorable zips are counted among themselves; a refused one is kept only while it is among the newest $retainCount files overall.
    // IT-RT16: and at most half the retention count (at least one) of them, so a run of refused backups holds at most 1.5x the retention on a disk-tight host
    $restorableSeen = 0;
    $refusedKept = 0;
    $refusedMax = max(1, intdiv($retainCount, 2));
    foreach ($files as $i => $f) {
        $marked = is_file($f . '.unrestorable');
        if ($marked ? ($i < $retainCount && ++$refusedKept <= $refusedMax) : ++$restorableSeen <= $retainCount) {
            continue;
        }
        @unlink($f);
        @unlink($f . '.unrestorable');
    }
    foreach (glob($backupDir . '/itflow_*.zip.unrestorable') ?: [] as $m) {
        if (!is_file(substr($m, 0, -strlen('.unrestorable')))) {
            @unlink($m);   // the zip is gone (deleted by hand or by an older prune)
        }
    }
}

function safe_backup_filename(string $name): string {
    // Strip any directory traversal and ensure it matches expected pattern
    $base = basename($name);
    if (!preg_match('/^itflow_\d{14}_(manual|auto)\.zip$/', $base)) return '';
    return $base;
}

// ── Remote Storage (S3-compatible) ──────────────────────────────────────────

/**
 * Builds an S3Client from an explicit config array (not globals), so the
 * same code path serves both the real save/upload flow (already-persisted
 * settings) and "Test Connection" (whatever is currently in the form,
 * possibly not saved yet). $cfg keys: endpoint, region, access_key,
 * secret_key, path_style.
 */
function backup_s3_client(array $cfg): \Aws\S3\S3Client {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

    $args = [
        'version'                 => 'latest',
        'region'                  => $cfg['region'] ?: 'us-east-1',
        'credentials'             => [
            'key'    => $cfg['access_key'] ?? '',
            'secret' => $cfg['secret_key'] ?? '',
        ],
        'use_path_style_endpoint' => !empty($cfg['path_style']),
        // RustFS answers 503 "quota check unavailable" for a while after it starts; retry with backoff.
        'retries'                 => ['mode' => 'standard', 'max_attempts' => 8],
    ];
    // Only AWS itself resolves without one - a self-hosted service (RustFS,
    // MinIO, etc.) always needs its own API URL here.
    if (!empty($cfg['endpoint'])) {
        $args['endpoint'] = $cfg['endpoint'];
    }

    return new \Aws\S3\S3Client($args);
}

/**
 * Uploads one backup zip to the configured S3-compatible bucket. Reads the
 * already-saved, already-decrypted config_backup_s3_* globals (loaded by
 * includes/load_global_settings.php) - not meant for "Test Connection",
 * which builds its own $cfg from the submitted form instead. Returns true
 * on success, null when the off-site copy is off or has no bucket (nothing was
 * attempted), false when it was attempted and failed; $GLOBALS['backup_s3_last_reason']
 * then holds a short reason that names no endpoint, bucket or key. Failures are
 * logged, never thrown - a broken remote-storage config must not stop the local
 * backup that already succeeded.
 */
function backup_upload_to_s3(string $filePath, string $fileName, bool $manual = false): ?bool {
    global $mysqli, $config_backup_s3_enabled, $config_backup_s3_endpoint, $config_backup_s3_region,
           $config_backup_s3_bucket, $config_backup_s3_access_key, $config_backup_s3_secret_key,
           $config_backup_s3_path_style, $config_backup_s3_prefix;

    // A manual upload is an explicit request, so it goes ahead even when the "upload every backup"
    // switch is off; it still needs a bucket saved.
    $GLOBALS['backup_s3_last_error'] = '';
    $GLOBALS['backup_s3_last_reason'] = '';
    if ((!$manual && empty($config_backup_s3_enabled)) || empty($config_backup_s3_bucket)) {
        \ITFlow\Recovery\RecoveryAlerts::clear($mysqli, \ITFlow\Recovery\BackupStatus::OFFSITE_KEY_APP);   // switched off: a later failure alerts at once
        return null;
    }

    try {
        $client = backup_s3_client([
            'endpoint'    => $config_backup_s3_endpoint,
            'region'      => $config_backup_s3_region,
            'access_key'  => $config_backup_s3_access_key,
            'secret_key'  => $config_backup_s3_secret_key,
            'path_style'  => $config_backup_s3_path_style,
        ]);

        $key = ltrim(($config_backup_s3_prefix ?: '') . $fileName, '/');

        $client->putObject([
            'Bucket'     => $config_backup_s3_bucket,
            'Key'        => $key,
            'SourceFile' => $filePath,
        ]);

        logApp('Backup', 'info', "Uploaded backup $fileName to S3 bucket {$config_backup_s3_bucket} (key: $key)");
        \ITFlow\Recovery\BackupStatus::noteOffsite($mysqli, $fileName, "ok: s3://{$config_backup_s3_bucket}/$key", \ITFlow\Recovery\BackupStatus::OFFSITE_KEY_APP);
        return true;
    } catch (\Throwable $e) {
        $GLOBALS['backup_s3_last_error'] = $e instanceof \Aws\Exception\AwsException && $e->getAwsErrorMessage()
            ? ($e->getAwsErrorCode() . ': ' . $e->getAwsErrorMessage())
            : strtok($e->getMessage(), "\n");
        $GLOBALS['backup_s3_last_reason'] = \ITFlow\Recovery\OffsiteStatus::failureReason($e);
        logApp('Backup', 'error', "Off-site copy FAILED for $fileName: {$GLOBALS['backup_s3_last_reason']} (" . $e->getMessage() . ')');
        \ITFlow\Recovery\BackupStatus::noteOffsite($mysqli, $fileName, 'failed: ' . $GLOBALS['backup_s3_last_error'], \ITFlow\Recovery\BackupStatus::OFFSITE_KEY_APP, $GLOBALS['backup_s3_last_reason']);
        return false;
    }
}

// ── Download fresh backup (stream to browser) ─────────────────────────────────
// Builds via the exact same build_backup() the "Save to Server" and cron
// auto-backup paths use (into a scratch temp directory instead of $BACKUP_DIR,
// so nothing is left on the server afterward), then streams that file and
// deletes it. Previously this duplicated build_backup()'s whole zip-assembly
// (db.sql + uploads.zip + version.txt + manifest) inline with its own,
// slightly different version.txt content - one source of truth now, so a
// future fix to what a backup contains can't be applied to one path and
// forgotten on the other.
if (isset($_GET['backup_download_fresh'])) {
    validateCSRFToken($_GET['csrf_token']);

    if (($wait = backup_build_throttle_wait($session_user_id)) > 0) {
        header("HTTP/1.1 429 Too Many Requests");
        header("Retry-After: $wait");
        flash_alert('Too many backups requested. Please wait a minute and try again.', 'error');
        redirect();
    }

    try {
        $result = build_backup($mysqli, 'manual', sys_get_temp_dir());
    } catch (BackupPassphraseRequired | BackupStoreFailed $e) {
        flash_alert(htmlspecialchars($e->getMessage(), ENT_QUOTES), 'error');
        redirect();
    }
    register_shutdown_function(function() use ($result) { @unlink($result['path']); @unlink($result['path'] . '.unrestorable'); });   // IT-RT15: the marker too (it was left behind in the temp directory)

    if (empty($result['restorable'])) {
        // IT-RT13: a download cannot carry a flash message: say it in the header and the audit log
        header('X-Backup-Restorable: no');
        logAction('System', 'Backup Download', "$session_name downloaded a manual backup that the restore tools would REFUSE (" . substr((string) ($result['restorable_reason'] ?? ''), 0, 200) . ')');
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $result['name'] . '"');
    header('Content-Length: ' . filesize($result['path']));
    header('Pragma: public');
    header('Cache-Control: must-revalidate');
    readfile($result['path']);

    logAction('System', 'Backup Download', "$session_name downloaded a manual backup");
    exit;
}

// ── Save backup to server ─────────────────────────────────────────────────────
if (isset($_GET['backup_save'])) {
    validateCSRFToken($_GET['csrf_token']);
    if (($wait = backup_build_throttle_wait($session_user_id)) > 0) {
        header("HTTP/1.1 429 Too Many Requests");
        header("Retry-After: $wait");
        flash_alert('Too many backups requested. Please wait a minute and try again.', 'error');
        redirect();
    }
    try {
        $result = build_backup($mysqli, 'manual', $BACKUP_DIR);
    } catch (BackupPassphraseRequired | BackupStoreFailed $e) {
        flash_alert(htmlspecialchars($e->getMessage(), ENT_QUOTES), 'error');
        redirect();
    }
    logAction('System', 'Backup Save', "$session_name saved backup {$result['name']} to server");
    $s3_ok = backup_upload_to_s3($result['path'], $result['name']);
    $s3_note = $s3_ok === null ? '' : ($s3_ok ? ' and uploaded to remote storage' : ' (remote storage upload failed - check Admin > Backup)');
    if (!empty($result['restorable'])) {   // IT-RT17: a backup the restore tools would refuse is never announced as a plain success first
        flash_alert("Backup <strong>{$result['name']}</strong> saved to server$s3_note");
    }
    if (empty($result['restorable'])) {
        // IT-RT10: written, but the restore tools would refuse its db.sql: say so instead of a bare success
        flash_alert('Backup ' . htmlspecialchars((string) $result['name'], ENT_QUOTES) . $s3_note . ' was written, but the restore tools would refuse its database dump: ' . htmlspecialchars((string) ($result['restorable_reason'] ?? ''), ENT_QUOTES), 'error');
    }
    redirect();
}

// ── Manual S3: fresh backup straight to remote storage ───────────────────────
// Same build_backup() as every other path, built in a scratch directory, uploaded, then removed -
// nothing is kept on this server (use Save to Server for a local copy as well).
if (isset($_GET['backup_s3_now'])) {
    validateCSRFToken($_GET['csrf_token']);
    if (empty($config_backup_s3_bucket)) {
        flash_alert('Remote storage is not configured - save a bucket under Remote Storage first.', 'error');
        redirect();
    }
    if (($wait = backup_build_throttle_wait($session_user_id)) > 0) {
        header("HTTP/1.1 429 Too Many Requests");
        header("Retry-After: $wait");
        flash_alert('Too many backups requested. Please wait a minute and try again.', 'error');
        redirect();
    }
    try {
        $result = build_backup($mysqli, 'manual', sys_get_temp_dir());
    } catch (BackupPassphraseRequired | BackupStoreFailed $e) {
        flash_alert(htmlspecialchars($e->getMessage(), ENT_QUOTES), 'error');
        redirect();
    }
    $s3_ok = backup_upload_to_s3($result['path'], $result['name'], true);
    @unlink($result['path']);
    @unlink($result['path'] . '.unrestorable');   // IT-RT15
    if ($s3_ok) {
        logAction('System', 'Backup S3', "$session_name backed up {$result['name']} to remote storage");
        if (!empty($result['restorable'])) { flash_alert("Backup <strong>{$result['name']}</strong> uploaded to remote storage"); }   // IT-RT17
        if (empty($result['restorable'])) {
            // IT-RT13: uploaded, but the restore tools would refuse its db.sql: not a bare success
            flash_alert('This backup was uploaded, but the restore tools would refuse its database dump: ' . htmlspecialchars((string) ($result['restorable_reason'] ?? ''), ENT_QUOTES), 'error');
        }
    } else {
        flash_alert('Remote storage upload failed: ' . htmlspecialchars($GLOBALS['backup_s3_last_error'] ?: 'unknown error', ENT_QUOTES), 'error');
    }
    redirect();
}

// ── Manual S3: upload an existing stored backup ──────────────────────────────
if (isset($_GET['backup_s3_upload'])) {
    validateCSRFToken($_GET['csrf_token']);
    $safe = safe_backup_filename($_GET['backup_s3_upload'] ?? '');
    if (!$safe) { flash_alert('Invalid backup filename', 'error'); redirect(); }
    $path = $BACKUP_DIR . '/' . $safe;
    if (!is_file($path)) { flash_alert('Backup file not found', 'error'); redirect(); }
    if (backup_upload_to_s3($path, $safe, true)) {
        logAction('System', 'Backup S3', "$session_name uploaded stored backup $safe to remote storage");
        flash_alert("Backup <strong>$safe</strong> uploaded to remote storage");
    } else {
        flash_alert($GLOBALS['backup_s3_last_error'] === '' ? 'Remote storage is not configured - save a bucket under Remote Storage first.'
            : 'Remote storage upload failed: ' . htmlspecialchars($GLOBALS['backup_s3_last_error'], ENT_QUOTES), 'error');
    }
    redirect();
}

// ── Serve stored backup file ──────────────────────────────────────────────────
if (isset($_GET['backup_serve'])) {
    validateCSRFToken($_GET['csrf_token']);
    $safe = safe_backup_filename($_GET['backup_serve'] ?? '');
    if (!$safe) { flash_alert('Invalid backup filename', 'error'); redirect(); }
    $path = $BACKUP_DIR . '/' . $safe;
    if (!is_file($path)) { flash_alert('Backup file not found', 'error'); redirect(); }

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $safe . '"');
    header('Content-Length: ' . filesize($path));
    header('Pragma: public');
    header('Cache-Control: must-revalidate');
    readfile($path);
    logAction('System', 'Backup Download', "$session_name re-downloaded stored backup $safe");
    exit;
}

// ── Delete stored backup ──────────────────────────────────────────────────────
if (isset($_GET['backup_delete'])) {
    validateCSRFToken($_GET['csrf_token']);
    $safe = safe_backup_filename($_GET['backup_delete'] ?? '');
    if (!$safe) { flash_alert('Invalid backup filename', 'error'); redirect(); }
    $path = $BACKUP_DIR . '/' . $safe;
    if (is_file($path)) {
        @unlink($path);
        @unlink($path . '.unrestorable');   // IT-RT16: the marker goes with its zip
        logAction('System', 'Backup Delete', "$session_name deleted backup $safe");
        flash_alert("Backup <strong>$safe</strong> deleted", 'error');
    }
    redirect();
}

// ── Save backup settings ──────────────────────────────────────────────────────
if (isset($_POST['save_backup_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $auto    = isset($_POST['config_backup_auto_enabled']) ? 1 : 0;
    $freq    = in_array($_POST['config_backup_frequency'] ?? '', ['daily','weekly']) ? $_POST['config_backup_frequency'] : 'daily';
    $retain  = max(1, min(90, intval($_POST['config_backup_retain_count'] ?? 7)));
    $set = "config_backup_auto_enabled = $auto, config_backup_frequency = '$freq', config_backup_retain_count = $retain";
    // Blank = keep whatever's already saved (same convention as the S3 secret key below it on this form).
    if (trim($_POST['config_backup_passphrase'] ?? '') !== '') {
        $new_passphrase = trim($_POST['config_backup_passphrase']);
        if (strlen($new_passphrase) < BACKUP_PASSPHRASE_MIN_LENGTH) {
            flash_alert('The backup passphrase must be at least ' . BACKUP_PASSPHRASE_MIN_LENGTH . ' characters. Nothing was saved.', 'error');
            redirect();
        }
        $passphrase = mysqli_real_escape_string($mysqli, encryptSetting($new_passphrase));
        $set .= ", config_backup_passphrase = '$passphrase'";
    }
    mysqli_query($mysqli, "UPDATE settings SET $set WHERE company_id = 1");
    logAction('Settings', 'Edit', "$session_name updated backup settings");
    flash_alert('Backup settings saved');
    redirect();
}

// IT-DS-35: where the S3 secret key would be sent: the custom endpoint, else the regional AWS host.
function backupS3Retargeted(string $oldEndpoint, string $oldRegion, string $newEndpoint, string $newRegion): bool {
    require_once __DIR__ . '/../../includes/integration_retarget.php';
    $dest = static fn (string $e, string $r): string => trim($e) !== '' ? $e : 's3.' . strtolower(trim($r) ?: 'us-east-1') . '.amazonaws.com';
    return integrationRetargeted($dest($oldEndpoint, $oldRegion), $dest($newEndpoint, $newRegion));
}

// ── Save Remote Storage (S3) settings ──────────────────────────────────────────
if (isset($_POST['save_backup_s3_settings'])) {
    validateCSRFToken($_POST['csrf_token']);

    $s3_enabled    = isset($_POST['config_backup_s3_enabled']) ? 1 : 0;
    $s3_endpoint   = mysqli_real_escape_string($mysqli, sanitizeInput($_POST['config_backup_s3_endpoint'] ?? ''));
    $s3_region     = mysqli_real_escape_string($mysqli, sanitizeInput($_POST['config_backup_s3_region'] ?? '') ?: 'us-east-1');
    $s3_bucket     = mysqli_real_escape_string($mysqli, sanitizeInput($_POST['config_backup_s3_bucket'] ?? ''));
    $s3_access_key = mysqli_real_escape_string($mysqli, sanitizeInput($_POST['config_backup_s3_access_key'] ?? ''));
    $s3_path_style = isset($_POST['config_backup_s3_path_style']) ? 1 : 0;
    $s3_prefix     = mysqli_real_escape_string($mysqli, sanitizeInput($_POST['config_backup_s3_prefix'] ?? ''));

    $set = "config_backup_s3_enabled = $s3_enabled, config_backup_s3_endpoint = '$s3_endpoint', config_backup_s3_region = '$s3_region', config_backup_s3_bucket = '$s3_bucket', config_backup_s3_access_key = '$s3_access_key', config_backup_s3_path_style = $s3_path_style, config_backup_s3_prefix = '$s3_prefix'";

    // Blank = keep whatever's already saved (same "don't overwrite a secret
    // with nothing" convention as Comet's admin password).
    $s3_secret_dropped = false;
    if (trim($_POST['config_backup_s3_secret_key'] ?? '') !== '') {
        $s3_secret = mysqli_real_escape_string($mysqli, encryptSetting(trim($_POST['config_backup_s3_secret_key'])));
        $set .= ", config_backup_s3_secret_key = '$s3_secret'";
    } elseif ($config_backup_s3_secret_key !== '' && backupS3Retargeted((string) $config_backup_s3_endpoint, (string) $config_backup_s3_region, sanitizeInput($_POST['config_backup_s3_endpoint'] ?? ''), sanitizeInput($_POST['config_backup_s3_region'] ?? '') ?: 'us-east-1')) {
        // IT-DS-35: the stored secret key belongs to the storage service it was entered for. A different endpoint (or region, for AWS) never receives it:
        // it is removed, offsite copies are switched off, and the key is typed again.
        $set .= ", config_backup_s3_secret_key = NULL, config_backup_s3_enabled = 0";
        $s3_secret_dropped = true;
    }

    mysqli_query($mysqli, "UPDATE settings SET $set WHERE company_id = 1");
    logAction('Settings', 'Edit', "$session_name updated backup remote storage (S3) settings" . ($s3_secret_dropped ? ' (storage address changed: stored secret key removed, offsite copies switched off)' : ''));
    flash_alert($s3_secret_dropped ? 'Remote storage settings saved. The storage address changed, so the stored secret key was removed and offsite copies switched off: enter the secret key again.' : 'Remote storage settings saved', $s3_secret_dropped ? 'warning' : 'success');
    redirect();
}

// ── Test Remote Storage (S3) connection ────────────────────────────────────────
if (isset($_POST['backup_s3_test'])) {
    validateCSRFToken($_POST['csrf_token']);

    $test_bucket = sanitizeInput($_POST['config_backup_s3_bucket'] ?? '');
    if ($test_bucket === '') {
        flash_alert('Enter a bucket name before testing', 'error');
        redirect();
    }

    // Uses whatever is in the form right now (so a not-yet-saved change can be
    // tested before committing it) - falls back to the already-saved secret
    // key when the field was left blank, same "blank = keep existing" as the
    // save handler above.
    $test_secret = trim($_POST['config_backup_s3_secret_key'] ?? '');
    if ($test_secret === '') {
        // IT-DS-35: the saved key is only ever used against the address it was saved for.
        if (backupS3Retargeted((string) $config_backup_s3_endpoint, (string) $config_backup_s3_region, sanitizeInput($_POST['config_backup_s3_endpoint'] ?? ''), sanitizeInput($_POST['config_backup_s3_region'] ?? '') ?: 'us-east-1')) {
            flash_alert('The storage address is different from the saved one, so the saved secret key is not used for this test. Enter the secret key to test it.', 'warning');
            redirect();
        }
        $test_secret = $config_backup_s3_secret_key;
    }

    try {
        $client = backup_s3_client([
            'endpoint'   => sanitizeInput($_POST['config_backup_s3_endpoint'] ?? ''),
            'region'     => sanitizeInput($_POST['config_backup_s3_region'] ?? '') ?: 'us-east-1',
            'access_key' => sanitizeInput($_POST['config_backup_s3_access_key'] ?? ''),
            'secret_key' => $test_secret,
            'path_style' => isset($_POST['config_backup_s3_path_style']),
        ]);
        $client->headBucket(['Bucket' => $test_bucket]);
        flash_alert("Connected to bucket <strong>" . nullable_htmlentities($test_bucket) . "</strong> successfully");
    } catch (\Throwable $e) {
        flash_alert('Connection failed: ' . nullable_htmlentities($e->getMessage()), 'error');
    }
    redirect();
}

// ── Recovery settings + "Run drill now" (restore drill, backup/sync alerts) ───
require_once __DIR__ . '/backup_recovery.php';

// ── Master key reveal ─────────────────────────────────────────────────────────
if (isset($_POST['backup_master_key'])) {
    validateCSRFToken($_POST['csrf_token']);
    $password = (string) ($_POST['password'] ?? '');
    $uid = intval($session_user_id);
    // Password-guessing lock (IT-DS-74): five wrong passwords in 15 minutes stop this form for that account.
    $recent_fail = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM logs WHERE log_type = 'Master Key' AND log_user_id = $uid AND log_description LIKE '%failed to retrieve%' AND log_created_at > (NOW() - INTERVAL 15 MINUTE)"));
    if (intval($recent_fail[0] ?? 0) >= 5) {
        flash_alert('Too many incorrect passwords. Try again in 15 minutes.', 'error');
        redirect();
    }
    $sql = mysqli_query($mysqli, "SELECT * FROM users WHERE user_id = $uid");
    $row = mysqli_fetch_assoc($sql);
    if (password_verify($password, $row['user_password'])) {
        $site_encryption_master_key = decryptUserSpecificKey($row['user_specific_encryption_ciphertext'], $password);
        if (!is_string($site_encryption_master_key) || $site_encryption_master_key === '') {
            // Vault v3 wraps cannot be opened by this legacy path: never print an empty key and never log it as retrieved (IT-DS-75).
            flash_alert('This account uses the newer credential vault key format, which cannot be exported here. Nothing was revealed. Use the key-file tooling (docs/KEY_MANAGEMENT.md) for disaster-recovery escrow.', 'error');
            redirect();
        }
        logAction('Master Key', 'Download', "$session_name retrieved the master encryption key");
        appNotify('Master Key', "$session_name retrieved the master encryption key");
        echo "<div class='alert alert-warning mt-2'><strong>Master Encryption Key:</strong><br><code>" . htmlspecialchars($site_encryption_master_key, ENT_QUOTES) . "</code></div>";
        exit;
    } else {
        logAction('Master Key', 'Download', "$session_name failed to retrieve the master encryption key");
        flash_alert('Incorrect password.', 'error');
        redirect();
    }
}

// ── Cron-triggered auto-backup (called from cron.php) ────────────────────────
if (isset($_GET['cron_backup']) && php_sapi_name() === 'cli') {
    // Only callable from CLI (cron)
    try {
        $result = build_backup($mysqli, 'auto', $BACKUP_DIR);
    } catch (BackupPassphraseRequired | BackupStoreFailed $e) {
        logApp('Backup', 'error', 'Auto-backup refused: ' . $e->getMessage());
        fwrite(STDERR, 'Auto-backup refused: ' . $e->getMessage() . "\n");
        exit(1);
    }
    prune_backups($BACKUP_DIR, $config_backup_retain_count);
    if (empty($result['restorable'])) {
        // IT-RT14: never log "completed" and print "saved" for a dump the restore tools would refuse (BackupStatus recorded the run as failed)
        logApp('Backup', 'error', 'Auto-backup ' . $result['name'] . ' was written but would be refused by the restore tools: ' . (string) ($result['restorable_reason'] ?? ''));
        fwrite(STDERR, "Auto-backup written but NOT restorable: {$result['name']}\n");
        exit(1);
    }
    logApp('Backup', 'info', "Auto-backup completed: {$result['name']}");
    echo "Auto-backup saved: {$result['name']}\n";
    exit;
}
