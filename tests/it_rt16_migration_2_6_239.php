<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT16 lane D: DB 2.6.239 (recipient-bound client approvals). The block of admin/database_updates.php is cut out of the source and run against a scratch DB that holds the
 * 2.6.238 shape (new table and column dropped) with a POPULATED task_approvals table: it must add the table + column, leave the existing rows untouched as UNBOUND (0), reach version
 * 2.6.239, and be safe to run twice (including after a partial run). db.sql must describe the same objects, LATEST_DATABASE_VERSION must be 2.6.239. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$root = dirname(__DIR__);
$src = (string) file_get_contents($root . '/admin/database_updates.php');
preg_match("/    if \\(\\\$rivetit_db_version\\(\\) == '2\\.6\\.238'\\) \\{.*?\n    \\}\n/s", $src, $mm);
$block = $mm[0] ?? '';
dsF_ok($block !== '' && str_contains($block, "'2.6.239'") && str_contains($block, 'CREATE TABLE IF NOT EXISTS `task_approval_recipients`') && str_contains($block, 'ADD COLUMN IF NOT EXISTS `approval_recipient_bound`'), 'M0: the 2.6.238 -> 2.6.239 block is there and idempotent in shape');
preg_match('/"LATEST_DATABASE_VERSION", "([0-9.]+)"/', (string) file_get_contents($root . '/includes/database_version.php'), $lv);
dsF_ok(version_compare($lv[1] ?? '0', '2.6.239', '>='), 'M0b: LATEST_DATABASE_VERSION is 2.6.239 or later (IT-RT20: later migrations follow)');
$sql = (string) file_get_contents($root . '/db.sql');
dsF_ok(str_contains($sql, 'CREATE TABLE IF NOT EXISTS `task_approval_recipients`') && preg_match('/CREATE TABLE `task_approvals` \(.*?`approval_recipient_bound` tinyint\(1\) NOT NULL DEFAULT 0/s', $sql) === 1, 'M0c: db.sql has the table and the column (fresh installs)');
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$ver = fn() => (string) ($db->query("SELECT config_current_database_version FROM settings WHERE company_id = 1")->fetch_row()[0] ?? '');
$has = fn(string $sqlq) => (int) ($db->query($sqlq)->fetch_row()[0] ?? 0);
$db->query("DROP TABLE IF EXISTS task_approval_recipients");
$db->query("ALTER TABLE task_approvals DROP COLUMN IF EXISTS approval_recipient_bound");
$db->query("DELETE FROM task_approvals");
$db->query("INSERT INTO task_approvals SET approval_id = 501, approval_scope = 'client', approval_type = 'any', approval_status = 'pending', approval_created_by = 1, approval_url_key = 'oldkey', approval_task_id = 9");
$db->query("INSERT INTO task_approvals SET approval_id = 502, approval_scope = 'internal', approval_type = 'any', approval_status = 'approved', approval_created_by = 1, approval_url_key = 'k2', approval_task_id = 9");
$db->query("UPDATE settings SET config_current_database_version = '2.6.238' WHERE company_id = 1");
$rivetit_db_version = fn(): string => $ver();
$mysqli = $db;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // exceptions, like the real updater
$err = '';
try { eval('?>' . "<?php\n" . $block); } catch (\Throwable $e) { $err = $e->getMessage(); }
dsF_ok($err === '' && $ver() === '2.6.239', 'M1: the update runs on a populated table and reaches 2.6.239 (' . $err . ')');
dsF_ok($has("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approval_recipients'") === 1 && $has("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_approvals' AND COLUMN_NAME = 'approval_recipient_bound'") === 1, 'M2: table and column exist');
dsF_ok($has("SELECT COUNT(*) FROM task_approvals WHERE approval_id IN (501,502) AND approval_recipient_bound = 0") === 2 && $has("SELECT COUNT(*) FROM task_approvals WHERE approval_url_key = 'oldkey' AND approval_status = 'pending'") === 1, 'M3: existing approvals are untouched and UNBOUND (0) = the strictest old rule');
$db->query("UPDATE settings SET config_current_database_version = '2.6.238' WHERE company_id = 1");
$err = '';
try { eval('?>' . "<?php\n" . $block); } catch (\Throwable $e) { $err = $e->getMessage(); }
dsF_ok($err === '' && $ver() === '2.6.239', 'M4: running the block a second time (after a partial run) is safe (' . $err . ')');
mysqli_report(MYSQLI_REPORT_OFF);
$db->query("INSERT INTO task_approval_recipients SET recipient_approval_id = 501, recipient_contact_id = 1, recipient_email = 'a@b.test', recipient_key = 'k1'");
$dup = @$db->query("INSERT INTO task_approval_recipients SET recipient_approval_id = 501, recipient_contact_id = 2, recipient_email = 'c@d.test', recipient_key = 'k1'");
dsF_ok($dup === false, 'M5: a link key belongs to ONE recipient row (unique key)');
$db->query("DELETE FROM task_approval_recipients"); $db->query("DELETE FROM task_approvals");
dsF_done();
