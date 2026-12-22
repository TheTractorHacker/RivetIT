<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT20 lane D: DB 2.6.248 (explicit contact vetting). The block of admin/database_updates.php is cut out of the source and run against a scratch DB at the 2.6.247 shape
 * (vetting columns dropped) with POPULATED contacts: it must add the three columns, leave every existing contact UNVETTED (NULL), reach 2.6.248, be safe to run twice (also after a
 * partial run), and db.sql must describe the same columns. LATEST_DATABASE_VERSION must be 2.6.248 or later. */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$root = dirname(__DIR__);
$src = (string) file_get_contents($root . '/admin/database_updates.php');
preg_match("/    if \\(\\\$rivetit_db_version\\(\\) == '2\\.6\\.247'\\) \\{.*?\n    \\}\n/s", $src, $mm);
$block = $mm[0] ?? '';
dsF_ok($block !== '' && str_contains($block, "'2.6.248'") && str_contains($block, 'ADD COLUMN IF NOT EXISTS `contact_vetted_hash` char(64)'), 'M0: the 2.6.247 -> 2.6.248 block is there and idempotent in shape');
dsF_ok(preg_match('/LATEST_DATABASE_VERSION",\s*"([0-9.]+)"/', (string) file_get_contents($root . '/includes/database_version.php'), $lv) === 1 && version_compare($lv[1], '2.6.248', '>='), 'M0b: LATEST_DATABASE_VERSION is 2.6.248 or later');
dsF_ok(preg_match('/CREATE TABLE `contacts` \(.*?`contact_vetted_by` int\(11\) DEFAULT NULL,\s+`contact_vetted_hash` char\(64\) DEFAULT NULL,\s+`contact_vetted_at` datetime DEFAULT NULL/s', (string) file_get_contents($root . '/db.sql')) === 1, 'M0c: db.sql has the three columns (fresh installs)');
$db->query("INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.247' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$ver = fn() => (string) ($db->query("SELECT config_current_database_version FROM settings WHERE company_id = 1")->fetch_row()[0] ?? '');
$cols = fn() => (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME LIKE 'contact_vetted_%'")->fetch_row()[0];
$db->query("ALTER TABLE contacts DROP COLUMN IF EXISTS contact_vetted_by, DROP COLUMN IF EXISTS contact_vetted_hash, DROP COLUMN IF EXISTS contact_vetted_at");
$db->query("DELETE FROM contacts");
$db->query("INSERT INTO contacts SET contact_id = 601, contact_name = 'Old', contact_email = 'old@cust.test', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 602, contact_name = 'Old2', contact_email = '', contact_client_id = 1");
$db->query("UPDATE settings SET config_current_database_version = '2.6.247' WHERE company_id = 1");
$rivetit_db_version = fn(): string => $ver();
$mysqli = $db;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$err = '';
try { eval('?>' . "<?php\n" . $block); } catch (\Throwable $e) { $err = $e->getMessage(); }
dsF_ok($err === '' && $ver() === '2.6.248' && $cols() === 3, 'M1: the update runs on populated contacts and reaches 2.6.248 with three columns (' . $err . ')');
dsF_ok((int) $db->query("SELECT COUNT(*) FROM contacts WHERE contact_id IN (601,602) AND contact_vetted_by IS NULL AND contact_vetted_hash IS NULL AND contact_vetted_at IS NULL")->fetch_row()[0] === 2, 'M2: every existing contact starts UNVETTED');
$db->query("UPDATE settings SET config_current_database_version = '2.6.247' WHERE company_id = 1");
$db->query("ALTER TABLE contacts DROP COLUMN contact_vetted_at");   // a partial earlier run
$err = '';
try { eval('?>' . "<?php\n" . $block); } catch (\Throwable $e) { $err = $e->getMessage(); }
dsF_ok($err === '' && $ver() === '2.6.248' && $cols() === 3, 'M3: running the block again after a partial run is safe (' . $err . ')');
mysqli_report(MYSQLI_REPORT_OFF);
$db->query("DELETE FROM contacts");
dsF_done();
