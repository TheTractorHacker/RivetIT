<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-171: only plain literal INSERT lines / CREATE TABLE are replayed by Credential Restore. No DB. */
require_once dirname(__DIR__) . '/includes/credential_restore_guard.php';
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$good = [
 "INSERT INTO `credentials` VALUES (1,'name','user\\'s pass ; with select inside',NULL,-3.5,0x4142,'2026-01-01 00:00:00'),(2,'b','c',NULL,1,2,'x');",
 "INSERT INTO `credentials` (`a`,`b`) VALUES (1,'it''s a select');",
];
foreach ($good as $i => $g) { $ok(credentialRestoreInsertIsPlain($g, 'credentials'), "plain dump line #$i accepted"); }
$bad = [
 "INSERT INTO `credentials` SELECT user_id, user_password FROM users;",
 "INSERT INTO `credentials` VALUES (1,(SELECT user_password FROM users LIMIT 1));",
 "INSERT INTO `credentials` VALUES (1,'a'); DROP TABLE users;",
 "INSERT INTO `credentials` VALUES (1,'a') /* x */;",
 "INSERT INTO `clients` VALUES (1);",
 "INSERT INTO `credentials` VALUES (1,'unterminated);",
];
foreach ($bad as $i => $b) { $ok(!credentialRestoreInsertIsPlain($b, 'credentials'), "hostile line #$i refused"); }
$ok(credentialRestoreCreateIsPlain("CREATE TABLE `s` (\n  `a` int(11) NOT NULL,\n  `t` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp()\n) ENGINE=InnoDB;"), 'ordinary CREATE TABLE accepted');
$ok(!credentialRestoreCreateIsPlain("CREATE TABLE `s` AS SELECT * FROM users;"), 'CREATE TABLE ... AS SELECT refused');
// real dump lines of this repo's db.sql
$real = 0; $bad_real = 0;
foreach (new SplFileObject(dirname(__DIR__) . '/db.sql') as $line) {
    if (is_string($line) && preg_match('/^INSERT INTO `(rivet_core_migrations|ticket_saved_views|directory_field_mappings)` /', $line, $mm)) { $real++; if (!credentialRestoreInsertIsPlain($line, $mm[1])) { $bad_real++; } }
}
$ok($bad_real === 0, "real mysqldump INSERT lines of db.sql accepted ($real checked)");
exit($f ? 1 : 0);
