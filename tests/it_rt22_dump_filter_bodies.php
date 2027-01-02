<?php

/**
 * deploy/lib/sql_dump_filter.php: which statements a trigger / routine body may hold, number literals, schema names and messages. No database.
 * The accepted shapes are those of mysqldump, mariadb-dump and the in-app backup. BEFORE: SQL_FILTER_BASE=<path of an older sql_dump_filter.php>.
 * Run: php tests/it_rt22_dump_filter_bodies.php
 */

declare(strict_types=1);

require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)

require_once getenv('SQL_FILTER_BASE') ?: dirname(__DIR__) . '/deploy/lib/sql_dump_filter.php';

$failed = 0;
$run = static function (string $sql, array $deny = ['victimdb']): ?string {
    $fh = fopen('php://memory', 'w+b');
    fwrite($fh, $sql);
    rewind($fh);
    try {
        (new RivetSqlDumpFilter($deny, '11.8.2-MariaDB'))->run($fh);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    } finally {
        fclose($fh);
    }

    return null;
};
$check = static function (bool $ok, string $label) use (&$failed): void {
    echo ($ok ? 'ok    ' : 'FAIL  ') . $label . "\n";
    $failed += $ok ? 0 : 1;
};
$accept = static function (string $label, string $sql) use ($run, $check): void {
    $r = $run($sql);
    $check($r === null, "accepted: $label" . ($r === null ? '' : " ($r)"));
};
$refuse = static function (string $label, string $sql, array $deny = ['victimdb']) use ($run, $check): void {
    $check($run($sql, $deny) !== null, "refused: $label");
};

$block = static fn (string $body): string => "DELIMITER ;;\nCREATE PROCEDURE `p`()\nBEGIN\n$body\nEND ;;\nDELIMITER ;\n";
$one = static fn (string $body): string => "CREATE PROCEDURE `p`() $body;\n";
$trigger = static fn (string $body): string => "CREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW $body;\n";

$other = ['DROP DATABASE otherdb', 'DROP SCHEMA otherdb', 'DROP USER root@localhost', 'CREATE EVENT e ON SCHEDULE EVERY 1 SECOND DO DELETE FROM users',
    'RESET MASTER', 'FLUSH PRIVILEGES', 'ALTER USER root@localhost IDENTIFIED BY \'x\'', 'CREATE USER x@localhost', 'PURGE BINARY LOGS BEFORE \'2030-01-01\'',
    'CHANGE MASTER TO MASTER_HOST=\'h\'', 'STOP SLAVE', 'START SLAVE', 'SHOW DATABASES', 'ANALYZE TABLE `t`', 'CREATE DATABASE otherdb', 'DROP TABLE `t`'];
foreach ($other as $s) {
    $refuse("one-statement procedure: $s", $one($s));
    $refuse("one-statement trigger: $s", $trigger($s));
    $refuse("procedure block: $s", $block("$s;"));
}
foreach ([
    'after THEN' => 'IF 1=1 THEN @S@; END IF;',
    'after ELSE' => 'IF 1=1 THEN SELECT 1; ELSE @S@; END IF;',
    'after ELSEIF' => 'IF 1=0 THEN SELECT 1; ELSEIF 1=1 THEN @S@; END IF;',
    'in a CASE statement' => 'CASE 1 WHEN 1 THEN @S@; END CASE;',
    'in the ELSE of a CASE statement' => 'CASE WHEN 0 THEN SELECT 1; ELSE @S@; END CASE;',
    'after DO' => 'WHILE 1=0 DO @S@; END WHILE;',
    'in LOOP' => 'l: LOOP @S@; LEAVE l; END LOOP;',
    'in REPEAT' => 'REPEAT @S@; UNTIL 1=1 END REPEAT;',
    'in a nested block' => 'BEGIN @S@; END;',
    'as a handler' => 'DECLARE CONTINUE HANDLER FOR NOT FOUND @S@; SELECT 1;',
    'as a handler of several conditions' => "DECLARE EXIT HANDLER FOR SQLSTATE VALUE '23000', 1062, SQLWARNING @S@; SELECT 1;",
    'after a CASE expression' => 'IF CASE WHEN 1 THEN 2 END = 2 THEN @S@; END IF;',
    'after a number and a dot' => 'IF 1=1.THEN @S@; END IF;',
] as $where => $body) {
    $refuse("$where: DROP DATABASE", $block(str_replace('@S@', 'DROP DATABASE otherdb', $body)));
}
$refuse('a trigger with FOLLOWS', $trigger('FOLLOWS `x` DROP DATABASE otherdb'));
$refuse('a function with a one-statement body', "CREATE FUNCTION `f`() RETURNS int DETERMINISTIC DROP DATABASE otherdb;\n");

foreach (['SELECT 1e0mysql.user', 'SELECT 1E5CHECK', 'IF 1=1.5THEN DROP DATABASE otherdb; END IF', 'IF 1=.5THEN DROP DATABASE otherdb; END IF',
    'IF 1=1.e5THEN DROP DATABASE otherdb; END IF', 'IF 1=1e+5THEN DROP DATABASE otherdb; END IF'] as $s) {
    $refuse("number against a word: $s", $block("$s;"));
}
$refuse('number against a word outside a body', "INSERT INTO `t` VALUES (1e0mysql);\n");
$accept('numbers, hex and bit literals in a body', $block("SELECT 1e5, 1.5e3, 1.5e+3, 1e-3, .5, 0x1E5A, 0b1010, x'1F', b'1' FROM `t`;"));
$accept('quoted names that look like numbers', "CREATE TABLE `1e5abc` (`2e4f` int);\nINSERT INTO `1e5abc` (`2e4f`) VALUES (1e5);\n");

$refuse('a schema name holding a backtick', "CREATE VIEW `v` AS select * from `od``d`.`t`;\n", ['od`d']);
$refuse('the same in a trigger body', $trigger('SET NEW.`a` = (SELECT 1 FROM `od``d`.`t`)'), ['od`d']);

$msg = (string) $run("\x1b]0;x\x07" . str_repeat('A', 2000) . ";\n");
$msg2 = (string) $run('CREATE TABLE `t` (`a` int) ENGINE=`' . "\x1b[31m" . "`;\n");
foreach ([$msg, $msg2] as $m) {
    $check($m !== '' && preg_match('/[^\x20-\x7e]/', $m) === 0 && strlen($m) < 730, 'a message is printable and short');
}

// A dotted CASE is a name, whatever stands before the dot: the statements after it are still checked.
foreach (['SELECT 1a.case FROM `t` AS 1a', 'SELECT 1e.case FROM `t` AS 1e', 'SELECT 1 FROM `t`, .case', 'SELECT `a`.case FROM `t` AS `a`', 'SELECT case.case FROM `t` AS `case`', 'SELECT case.id FROM `case`'] as $s) {
    $refuse("after a dotted CASE ($s)", $block("$s;\nIF 1=1 THEN DROP DATABASE otherdb; END IF;"));
}
$refuse('a CASE left open', $block('SELECT CASE WHEN 1 THEN 2;'));
$accept('a CASE on a leading-dot number, balanced CASE expressions', $block("SET @x = CASE WHEN 1 THEN CASE 2 WHEN 2 THEN 3 END ELSE 4 END;\nCASE @x WHEN 3 THEN SELECT CASE WHEN 1 THEN 2 END; END CASE;"));
$refuse('SET STATEMENT around another statement', $block('SET STATEMENT max_statement_time=0 FOR DROP DATABASE otherdb;'));
$accept('a column named case, qualified', $block("SELECT 1a.case, t.case FROM `t`;\nIF 1=1 THEN SET @x = CASE WHEN 1 THEN 2 END; END IF;"));

// Shapes that backups write, with the statements an application routine normally holds.
$accept('mysqldump trigger', "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN IF NEW.`a` IS NULL THEN SET NEW.`a` = 0; ELSE UPDATE `u` SET `n` = `n` + 1; END IF; END */;;\nDELIMITER ;\n");
$accept('in-app backup trigger, one statement', "DROP TRIGGER IF EXISTS `tr`;\nCREATE DEFINER=`u`@`localhost` TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.`a` = UPPER(NEW.`a`);\n");
$accept('one-statement routines', "CREATE PROCEDURE `p`(IN x int) SELECT x;\nCREATE FUNCTION `f`(x int) RETURNS varchar(20) CHARSET utf8mb4 COLLATE utf8mb4_general_ci DETERMINISTIC COMMENT 'c' RETURN x;\nCREATE PROCEDURE `q`() INSERT INTO `t` VALUES (1);\nCREATE PROCEDURE `r`() SQL SECURITY INVOKER (SELECT 1) UNION (SELECT 2);\n");
$accept('every body statement kind', $block(<<<'SQL'
  DECLARE done INT DEFAULT 0;
  DECLARE n INT DEFAULT 0;
  DECLARE c CURSOR FOR SELECT `id` FROM `t`;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;
  SAVEPOINT a;
  RELEASE SAVEPOINT a;
  OPEN c;
  l: LOOP
    FETCH c INTO n;
    IF done = 1 THEN LEAVE l; ELSEIF n = 0 THEN ITERATE l; ELSE INSERT INTO `u` (`id`) VALUES (n) ON DUPLICATE KEY UPDATE `id` = n; END IF;
  END LOOP l;
  CLOSE c;
  WHILE n < 10 DO SET n = n + 1; END WHILE;
  REPEAT SET n = n - 1; UNTIL n < 1 END REPEAT;
  CASE n WHEN 0 THEN DELETE FROM `u`; ELSE UPDATE `u` SET `id` = CASE WHEN `id` > 1 THEN 2 ELSE 3 END; END CASE;
  REPLACE INTO `u` (`id`) VALUES (IF(n > 1, 2, 3));
  WITH w AS (SELECT 1 AS `x`) SELECT `x` INTO n FROM w;
  (SELECT 1) UNION (SELECT 2);
  DO 1;
  CALL `q`();
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no';
  COMMIT;
SQL));

exit($failed === 0 ? 0 : 1);
