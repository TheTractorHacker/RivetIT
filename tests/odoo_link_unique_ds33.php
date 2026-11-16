<?php

declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)

// IT-DS-33 follow-up: with UNIQUE(odoo_integration_id, odoo_employee_id) (DB 2.6.237) the nightly sync's upsertEmployeeLink() must not throw
// when another contact already holds the Odoo employee: it leaves that link alone, logs, and the sync carries on.
// Needs a scratch DB with only the contact_odoo_links table (created here): RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... USER/PASS.

if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) {
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // the app runs with mysqli exceptions on
$m = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), (string) getenv('RIVETIT_TEST_DB_NAME'));
$m->query('DROP TABLE IF EXISTS contact_odoo_links');
$m->query('CREATE TABLE contact_odoo_links (id int AUTO_INCREMENT PRIMARY KEY, contact_id int NOT NULL, odoo_integration_id int NOT NULL, odoo_employee_id int NOT NULL,
    UNIQUE KEY integration_employee (odoo_integration_id, odoo_employee_id)) ENGINE=InnoDB');

$logged = [];
function logApp(string $t, string $l, string $d): void { global $logged; $logged[] = "$t/$l: $d"; }

require __DIR__ . '/../src/Integrations/Odoo/OdooDirectoryMapper.php';
$rc = new ReflectionClass(\ITFlow\Integrations\Odoo\OdooDirectoryMapper::class);
$mapper = $rc->newInstanceWithoutConstructor();
foreach (['mysqli' => $m, 'odooIntegrationId' => 7] as $prop => $val) {
    $p = $rc->getProperty($prop);
    $p->setAccessible(true);
    $p->setValue($mapper, $val);
}
$call = $rc->getMethod('upsertEmployeeLink');
$call->setAccessible(true);

$fails = 0;
$ok = static function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $fails += $c ? 0 : 1; };
$count = static fn (string $w): int => (int) $m->query("SELECT COUNT(*) FROM contact_odoo_links WHERE $w")->fetch_row()[0];

$call->invoke($mapper, 1, 500);
$ok($count('contact_id=1 AND odoo_employee_id=500') === 1, 'a free Odoo employee is linked');
$call->invoke($mapper, 2, 500);   // another contact claims the same employee: must not throw
$ok($count('odoo_employee_id=500') === 1 && $count('contact_id=2') === 0, 'a second contact is NOT linked to an already-held employee, and nothing throws');
$ok($logged !== [] && str_contains($logged[0], 'already linked to contact #1'), 'the refusal is logged');
$call->invoke($mapper, 1, 501);   // rehire: same contact, new employee id
$ok($count('contact_id=1 AND odoo_employee_id=501') === 1 && $count('odoo_employee_id=500') === 0, 'a rehire (same contact, new employee id) still relinks');

$m->query('DROP TABLE contact_odoo_links');
echo $fails === 0 ? "all passed\n" : "$fails failed\n";
exit($fails === 0 ? 0 : 1);
