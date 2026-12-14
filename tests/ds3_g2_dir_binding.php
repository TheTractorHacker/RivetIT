<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IR9 (IT-DS-14 / IT-DS-164): the Entra and Odoo actions that change another person's account are bound to the directory identity LINK of the
 * contact the run is for, not to a department NAME (clients.client_name can be renamed by a department-restricted agent).
 * Real LiveActionGateway + real EntraAccountService on a scratch DB; Odoo is an in-process mock, Graph a stub client. No network.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds3_g2_dir_binding.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "scratch DB only\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) { exit(2); }
$db->query("SET SESSION sql_mode=''");
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../functions.php';

use ITFlow\Integrations\ExternalUser;
use ITFlow\Integrations\Microsoft\EntraAccountService;
use ITFlow\Integrations\Microsoft\GraphClient;
use ITFlow\Workflow\LiveActionGateway;

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$throws = function (callable $f, string $needle) { try { $f(); } catch (\Throwable $e) { return str_contains($e->getMessage(), $needle); } return false; };

foreach (['contacts', 'clients', 'contact_odoo_links', 'microsoft_directory_users'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("UPDATE settings SET config_lifecycle_odoo_actions = 1 WHERE company_id = 1");
$db->query("INSERT INTO clients SET client_id = 1, client_name = 'Warehouse', client_currency_code='USD', client_net_terms=30, client_created_at=NOW()");
$db->query("INSERT INTO clients SET client_id = 2, client_name = 'Executive', client_currency_code='USD', client_net_terms=30, client_created_at=NOW()");
// the attacker's contact: in the attacker's department (which has been RENAMED 'Executive'), e-mail set to the victim's
$db->query("INSERT INTO contacts SET contact_id = 10, contact_name = 'Mallory', contact_email = 'ceo@corp.test', contact_client_id = 1, contact_created_at = NOW()");
// the real CEO contact, linked by the directory syncs
$db->query("INSERT INTO contacts SET contact_id = 20, contact_name = 'CEO', contact_email = 'ceo@corp.test', contact_client_id = 2, contact_created_at = NOW()");
$db->query("UPDATE clients SET client_name = 'Executive' WHERE client_id = 1");   // the rename
$db->query("INSERT INTO microsoft_directory_users SET microsoft_integration_id = 1, entra_id = 'entra-ceo', contact_id = 20, last_seen_at = NOW()");
$db->query("INSERT INTO contact_odoo_links SET contact_id = 20, odoo_integration_id = 1, odoo_employee_id = 500");

// ---------------------------------------------------------------- Entra
class StubGraph extends GraphClient
{
    public array $calls = [];
    public function findUserByEmail(string $email): ?ExternalUser { return new ExternalUser('entra-ceo', $email, $email, true, ['id' => 'entra-ceo', 'department' => 'Executive']); }
    public function setAccountEnabled(string $userId, bool $enabled): void { $this->calls[] = ['enable', $userId, $enabled]; }
    public function revokeSignInSessions(string $userId): void { $this->calls[] = ['revoke', $userId]; }
}
$graph = (new ReflectionClass(StubGraph::class))->newInstanceWithoutConstructor();
$gw = new LiveActionGateway($db);
$verifier = (new ReflectionMethod($gw, 'entraTargetVerifier'));
$mk = function (int $bound) use ($gw, $graph) {
    $gw->bindContact($bound);
    $svc = new EntraAccountService($graph, function (): void {}, fn (string $s): bool => true);
    $svc->setTargetVerifier((new ReflectionMethod($gw, 'entraTargetVerifier'))->invoke($gw));
    return $svc;
};
$svc = $mk(10);   // Mallory's contact (department name now matches 'Executive')
$ok($throws(fn () => $svc->disableAccount('ceo@corp.test', true, 'Executive'), 'not the directory account linked') && $graph->calls === [], 'IR9: renaming a department to the victim\'s directory department no longer lets another contact disable the victim\'s Entra account');
$svc = $mk(0);
$ok($throws(fn () => $svc->disableAccount('ceo@corp.test', true, 'Executive'), 'cannot be tied to a person') && $graph->calls === [], 'IR9: with no person bound the change is refused (fail closed)');
$svc = $mk(20);
$svc->disableAccount('ceo@corp.test', true, 'Executive');
$ok($graph->calls === [['enable', 'entra-ceo', false], ['revoke', 'entra-ceo']], 'the linked contact itself (same department) can still have its own account disabled');

// ---------------------------------------------------------------- Odoo
class MockOdoo implements \ITFlow\Integrations\Odoo\OdooConnectorInterface
{
    public array $calls = [];
    public array $employees = [['id' => 500, 'active' => true, 'work_email' => 'ceo@corp.test', 'department_id' => [8, 'Executive']]];
    public function call(string $model, string $method, array $args = [], array $kwargs = [], array $opts = []): mixed
    {
        $this->calls[] = [$method, $kwargs];
        if ($method === 'search_read') {
            foreach ($kwargs['domain'] as $d) {
                if ($d[0] === 'id') { return array_values(array_filter($this->employees, fn ($e) => $e['id'] === $d[2])); }
                if ($d[0] === 'work_email') { return $this->employees; }   // what the old e-mail search did
            }
        }
        if ($method === 'write') { $this->employees[0]['active'] = $kwargs['vals']['active']; return true; }
        return null;
    }
    public function serverVersion(): ?array { return null; }
    public function protocol(): string { return 'json2'; }
}
$odoo = new MockOdoo();
$og = new class($db, ['odoo_connector' => $odoo]) extends LiveActionGateway { public function audit(string $e, ?int $a, string $t, $i, string $ac, string $s, array $m = []): void {} };
$og->bindContact(10);
$ok($throws(fn () => $og->odooDisableEmployee('ceo@corp.test', 1, 'Executive'), 'not linked to exactly one Odoo employee') && $odoo->employees[0]['active'] === true, 'IR9: Mallory\'s contact (renamed department, victim\'s e-mail) cannot archive the victim\'s Odoo employee');
$og->bindContact(0);
$ok($throws(fn () => $og->odooDisableEmployee('ceo@corp.test', 1, 'Executive'), 'cannot be tied to a person') && $odoo->employees[0]['active'] === true, 'IR9: no bound person: nothing archived');
$og->bindContact(20);
$res = $og->odooDisableEmployee('ceo@corp.test', 1, 'Executive');
$ok(str_contains($res, '#500 archived') && $odoo->employees[0]['active'] === false, 'the linked contact\'s own employee is archived (looked up by the stored Odoo id)');
$ok(!array_filter($odoo->calls, fn ($c) => $c[0] === 'search_read' && json_encode($c[1]['domain']) !== '[["id","=",500]]'), 'the employee is found by id, never by an e-mail search');

echo $fails ? "FAILED $fails\n" : "ALL PASS\n";
exit($fails ? 1 : 0);
