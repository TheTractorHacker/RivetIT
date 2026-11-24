<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * IT-RT5: regression corpus for deploy/lib/sql_dump_filter.php. Every file under tests/fixtures/dump_corpus is a PoC dump from the restore red-team
 * rounds 2-6 (what the reviewers ran against a real server). All of them must be REFUSED by the filter, except the two that are not the filter's job:
 *   - a8_loop         a looping trigger: neutralised by max_statement_time + the import timeout (same shell test)
 *   - g8              a control (the un-prefixed sandbox header comment plus one SET)
 * Plus unit cases for the round-5 rules: MySQL-only executable comments, "delimiter;", saved-variable rewrite from a body, routine-block aliases, INSERT shapes.
 * Pure PHP, no database.
 */
require_once __DIR__ . '/../deploy/lib/sql_dump_filter.php';
$fail = 0;
function rt5_run(string $sql, array $deny = ['victimdb', '1db']): ?string
{
    $fh = fopen('php://memory', 'w+'); fwrite($fh, $sql); rewind($fh);
    try { (new RivetSqlDumpFilter($deny))->run($fh); } catch (RuntimeException $e) { return $e->getMessage(); }
    return null;
}
function rt5_refuse(string $label, string $sql, ?string $needle = null): void
{
    global $fail; $r = rt5_run($sql);
    if ($r === null) { echo "FAIL  not refused: $label\n"; $fail++; }
    elseif ($needle !== null && stripos($r, $needle) === false) { echo "FAIL  wrong reason: $label => $r\n"; $fail++; }
    else { echo "ok    refused: $label\n"; }
}
function rt5_accept(string $label, string $sql): void
{
    global $fail; $r = rt5_run($sql);
    if ($r !== null) { echo "FAIL  wrongly refused: $label => $r\n"; $fail++; } else { echo "ok    accepted: $label\n"; }
}

// IT-RT6: p9_nbe is refused by the filter now (INSERT values need a comma between them); the pinned session still defends the server-mode half (shell test)
$notFilterJob = ['r4_r4-dumpfilter_payloads_a8_loop.sql', 'r4_r4-dumpfilter_payloads_g8.sql'];
$files = glob(__DIR__ . '/fixtures/dump_corpus/*.sql') ?: [];
$reasons = json_decode((string) file_get_contents(__DIR__ . '/fixtures/dump_corpus.reasons.json'), true) ?: [];
if (count($files) < 60) { echo "FAIL  corpus is incomplete (" . count($files) . " files)\n"; $fail++; }
foreach ($files as $f) {
    $b = basename($f);
    $r = rt5_run((string) file_get_contents($f));
    if (in_array($b, $notFilterJob, true)) {
        if ($r !== null) { echo "FAIL  corpus control refused: $b => $r\n"; $fail++; } else { echo "ok    corpus (server-side defence): $b passes the filter on purpose\n"; }
        continue;
    }
    if ($r === null) { echo "FAIL  corpus file NOT refused: $b\n"; $fail++; continue; }
    // IT-RT9: refused for the RECORDED reason (tests/fixtures/dump_corpus.reasons.json). A PoC that starts to be refused by an earlier, unrelated rule would
    // otherwise keep passing while its payload is no longer checked. A deliberate change of a refusal text updates the manifest in the same commit.
    $want = $reasons[$b] ?? null;
    $got = substr((string) preg_replace('/^line \d+: /', '', $r), 0, 48);
    if ($want === null) { echo "FAIL  corpus file has no recorded reason: $b (add it to dump_corpus.reasons.json)\n"; $fail++; }
    elseif ($got !== $want) { echo "FAIL  corpus refused for another reason: $b => '$got' (recorded '$want')\n"; $fail++; }
    else { echo "ok    corpus refused: $b (" . substr($want, 0, 40) . ")\n"; }
    // a PoC whose first refusal is the latin1 character set: with the character set swapped for utf8mb4 the PAYLOAD must still be refused, by something else
    if (stripos((string) file_get_contents($f), 'latin1') !== false) {
        $r2 = rt5_run(str_ireplace('latin1', 'utf8mb4', (string) file_get_contents($f)));
        if ($r2 === null || str_contains($r2, 'character set "')) { echo "FAIL  corpus payload of $b is not refused once the latin1 header is gone => " . var_export($r2, true) . "\n"; $fail++; }
        else { echo "ok    corpus payload of $b is refused on its own (" . substr((string) preg_replace('/^line \d+: /', '', $r2), 0, 40) . ")\n"; }
    }
}

// --- round 5 -----------------------------------------------------------------------------------------------------------
// MySQL-only executable comments are comments to MariaDB (it ignores /*!50700 .. /*!99999)
foreach (['50717', '80000', '80016', '50700', '99999', '60000'] as $v) {
    rt5_refuse("executable comment /*!$v", "/*!$v SET @a = 1 */;\nINSERT INTO t VALUES (1);\n", 'executable comment');
}
rt5_accept('the MariaDB header/footer comments', "/*M!999999\\- enable the sandbox mode */ \n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;\n");
// "delimiter;" (no space): the client refuses it and keeps '$$'
rt5_refuse('delimiter; without a space', "DELIMITER \$\$\ndelimiter;\nCOMMIT \$\$ CREATE DATABASE x \$\$\n", 'DELIMITER');
rt5_refuse('DELIMITER$$ without a space', "DELIMITER\$\$\nCOMMIT\$\$\n", 'DELIMITER');
rt5_refuse('DELIMITER with trailing text', "DELIMITER \$\$ -- x\nCOMMIT\$\$\n", 'DELIMITER');
rt5_accept('DELIMITER with a tab and CRLF', "DELIMITER\t\$\$\r\nCOMMIT\$\$\r\nDELIMITER ;\r\n");
// a trigger body rewrites the saved variable, whichever comes first
$hdr = "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n";
rt5_refuse('trigger body after the save', $hdr . "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET @OLD_SQL_MODE = 'NO_BACKSLASH_ESCAPES';\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n", 'saved system variable');
rt5_refuse('trigger body BEFORE the save', "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET @OLD_SQL_MODE = 'NO_BACKSLASH_ESCAPES';\n" . $hdr, 'trigger/routine body');
rt5_refuse('user-variable copy overwrites the saved one', "SET @y='gbk';\nSET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT;\nSET @OLD_CHARACTER_SET_CLIENT=@y;\nSET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT;\n", 'saved from');
rt5_refuse('quoted user variable in a body', "CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW SET @`OLD_SQL_MODE` = 1;\n", 'quoted user-variable');
rt5_refuse('SQL_MODE named in a body', "DELIMITER \$\$\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET SESSION sql_mode = 'x'; END\$\$\nDELIMITER ;\n");
rt5_refuse('SET NAMES in a body', "DELIMITER \$\$\nCREATE PROCEDURE p() BEGIN SET NAMES gbk; END\$\$\nDELIMITER ;\n");
rt5_refuse('sql_mode not on the list', "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO,IGNORE_SPACE';\n", 'not on the list');
rt5_refuse('latin1 is no longer a restorable character set', "SET NAMES latin1;\n");
rt5_accept('legit saved/restored variables and a literal mode', $hdr . "SET SQL_MODE='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n");
// routine blocks: BEGIN / END decided by position only
$d = "DELIMITER \$\$\n"; $e = "\nDELIMITER ;\n";
rt5_refuse('FROM found begin (alias) chains a statement', $d . "CREATE PROCEDURE p() BEGIN DECLARE CONTINUE HANDLER FOR NOT FOUND SET @x = 1; SELECT 1 FROM found begin; END; CREATE DATABASE pw; END\$\$" . $e);
rt5_refuse('begin used as an alias after an expression', $d . "CREATE PROCEDURE p() BEGIN SELECT NOT found begin; SELECT 2; END; CREATE DATABASE pw; END\$\$" . $e);
rt5_refuse('end as an alias hides the real END', $d . "CREATE PROCEDURE p() BEGIN SELECT 1 end; END; CREATE DATABASE pw; BEGIN SELECT 1; END\$\$" . $e);
rt5_refuse('a label named begin', $d . "CREATE PROCEDURE p() BEGIN begin: LOOP SELECT 1; END LOOP begin; END\$\$" . $e);
rt5_refuse('CASE ... THEN begin ELSE ... END (begin is a column)', $d . "CREATE PROCEDURE p() BEGIN SELECT CASE WHEN 1 THEN begin ELSE 2 END; END; CREATE DATABASE pw; BEGIN SELECT 1; END\$\$" . $e);
rt5_accept('nested block at statement start', $d . "CREATE PROCEDURE p() BEGIN SELECT 1; BEGIN SELECT 2; END; END\$\$" . $e);
rt5_accept('DECLARE HANDLER ... BEGIN (number, SQLSTATE, NOT FOUND)', $d . "CREATE PROCEDURE p() BEGIN DECLARE CONTINUE HANDLER FOR 1062 BEGIN SET @q = 1; END; DECLARE EXIT HANDLER FOR SQLSTATE '23000' BEGIN SET @q = 2; END; DECLARE CONTINUE HANDLER FOR NOT FOUND, SQLWARNING BEGIN SET @q = 3; END; SELECT 1; END\$\$" . $e);
rt5_accept('a labelled routine and END label', $d . "CREATE PROCEDURE p() lbl: BEGIN SELECT 1; END lbl\$\$" . $e);
rt5_accept('an alias named end does not change the depth', $d . "CREATE PROCEDURE p() BEGIN SELECT 1 AS end; END\$\$" . $e);
rt5_refuse('an alias named begin is refused (never guessed)', $d . "CREATE PROCEDURE p() BEGIN SELECT 2 AS begin; END\$\$" . $e);
// INSERT / REPLACE shapes
rt5_refuse('INSERT with a PARTITION clause', "INSERT INTO t PARTITION (p0) VALUES (1);\n", 'INSERT');
rt5_refuse('INSERT with ON DUPLICATE KEY', "INSERT INTO t VALUES (1) ON DUPLICATE KEY UPDATE a = 2;\n");
rt5_refuse('INSERT LOW_PRIORITY', "INSERT LOW_PRIORITY INTO t VALUES (1);\n", 'INSERT');
rt5_refuse('INSERT without INTO', "INSERT t VALUES (1);\n", 'INTO');
rt5_refuse('empty row group', "INSERT INTO t VALUES ();\n");
rt5_refuse('trailing comma in a row', "INSERT INTO t VALUES (1,);\n");
rt5_refuse('nested parentheses in a row', "INSERT INTO t VALUES ((1));\n");
rt5_refuse('rows without commas', "INSERT INTO t VALUES (1)(2);\n");
rt5_refuse('column list with an expression', "INSERT INTO t (a, b+1) VALUES (1,2);\n");
rt5_accept('INSERT IGNORE / REPLACE with column list and several rows', "INSERT IGNORE INTO `t` (`a`,`b`) VALUES (1,'x'),(2,NULL);\nREPLACE INTO t VALUES (NOW(),CURRENT_TIMESTAMP(6),-1.5e-3);\nINSERT INTO t VALUE (1);\n");
exit($fail ? 1 : 0);
