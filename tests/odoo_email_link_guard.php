<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-33: the Odoo directory sync never creates an identity link from a bare email match when it is ambiguous or the contact owns a login.
 * Scratch DB only, no Odoo call.
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) exit(2);
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($m->connect_errno) exit(2);
$m->query("SET SESSION sql_mode=''");
require __DIR__ . '/../vendor/autoload.php';
$m->query("DELETE FROM contacts"); $m->query("DELETE FROM contact_odoo_links");
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$mapper = new ITFlow\Integrations\Odoo\OdooDirectoryMapper($m, 7);
$sync = fn(int $id, string $email) => $mapper->syncEmployees([['id' => $id, 'name' => "Emp $id", 'work_email' => $email, 'active' => true]], []);
$link = fn(int $id) => (int) $m->query("SELECT COUNT(*) FROM contact_odoo_links WHERE odoo_integration_id=7 AND odoo_employee_id=$id")->fetch_row()[0];

$m->query("INSERT INTO contacts SET contact_name='Plain', contact_email='plain@x.test', contact_created_at=NOW()");
$r = $sync(101, 'plain@x.test');
$ok($r['matched'] === 1 && $link(101) === 1, 'a single contact without a login is still linked by email');

$m->query("INSERT INTO contacts SET contact_name='Login', contact_email='login@x.test', contact_user_id=5, contact_created_at=NOW()");
$r = $sync(102, 'login@x.test');
$ok($r['skipped'] === 1 && $link(102) === 0, 'a contact that owns a portal login is not linked by email');
$ok($m->query("SELECT COUNT(*) FROM contacts WHERE contact_email='login@x.test'")->fetch_row()[0] == 1, 'and no duplicate contact is created');

$m->query("INSERT INTO contacts SET contact_name='A', contact_email='dup@x.test', contact_created_at=NOW()");
$m->query("INSERT INTO contacts SET contact_name='B', contact_email='dup@x.test', contact_created_at=NOW()");
$r = $sync(103, 'dup@x.test');
$ok($r['skipped'] === 1 && $link(103) === 0, 'two contacts with the same email: ambiguous, not linked');

$id = (int) $m->query("SELECT contact_id FROM contacts WHERE contact_email='login@x.test'")->fetch_row()[0];
$m->query("INSERT INTO contact_odoo_links SET contact_id=$id, odoo_integration_id=7, odoo_employee_id=50");
$r = $sync(104, 'login@x.test');
// IR8: an e-mail match must never move an existing identity link (a login-owning, linked peer must not take a new hire's employee id)
$ok($r['skipped'] === 1 && $link(104) === 0, 'IR8: a contact already linked to another employee is NOT relinked to a new employee id by an email match');
$ok($link(50) === 1, 'IR8: its original link is untouched');
$ok($m->query("SELECT contact_name FROM contacts WHERE contact_id=$id")->fetch_row()[0] === 'Login', 'IR8: and it is not renamed / moved to the new hire');
// the employee id held by another contact is refused as well
$m->query("INSERT INTO contacts SET contact_name='Holder', contact_email='holder@x.test', contact_created_at=NOW()");
$hid = (int) $m->insert_id;
$m->query("INSERT INTO contact_odoo_links SET contact_id=$hid, odoo_integration_id=7, odoo_employee_id=60");
$m->query("INSERT INTO contacts SET contact_name='Thief', contact_email='thief@x.test', contact_created_at=NOW()");
$r = $sync(60, 'thief@x.test');
$ok($r['updated'] === 1 && (int) $m->query("SELECT contact_id FROM contact_odoo_links WHERE odoo_employee_id=60")->fetch_row()[0] === $hid, 'IR8: an employee id held by another contact stays with its holder');
exit($fails ? 1 : 0);
