<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-14: the event-rule Entra actions bind the target to the contact's RivetIT department (clients.client_name),
 * not to the free-text contacts.contact_department. Scratch DB + recording fake gateway; no Graph, no network.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/automation_entra_dept_binding.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
$mysqli->query("SET SESSION sql_mode=''");
require __DIR__ . '/../vendor/autoload.php';
use ITFlow\Automation\Actions\EntraDisableRuleAction;
use ITFlow\Workflow\ActionGateway;
use ITFlow\Workflow\DirectoryActionGateway;

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };

class DeptFake implements ActionGateway, DirectoryActionGateway {
    public array $dept = [];
    public function createTicket(string $s, string $d, string $p, int $c, string $src): int { return 1; }
    public function queueMail(string $to, string $n, string $s, string $b): void {}
    public function notifyUser(int $u, string $t, string $m, ?string $a, int $c, int $e): void {}
    public function emitEvent(string $ev, array $d): void {}
    public function audit(string $ev, ?int $a, string $et, $eid, string $act, string $sum, array $meta = []): void {}
    public function disablePortalLogin(int $c): string { return ''; }
    public function entraWritesAllowed(): bool { return true; }
    public function entraDisableAccount(string $email, bool $r, int $t, string $d = ''): string { $this->dept[] = $d; return 'ok'; }
    public function entraCreateAccount(array $s, int $t): string { return ''; }
    public function entraAddToGroups(string $e, array $g, int $t, string $d = ''): string { return ''; }
    public function entraChangeLicenses(string $e, array $a, array $r, int $t, string $d = ''): string { return ''; }
    public function entraSetAutoReply(string $e, string $m, int $t, string $d = ''): string { return ''; }
}
$mysqli->query("INSERT INTO clients SET client_name='Finance', client_created_at=NOW()");
$cl = $mysqli->insert_id;
$mysqli->query("INSERT INTO contacts SET contact_name='Eve', contact_email='eve@x.test', contact_department='Sales', contact_client_id=$cl, contact_created_at=NOW()");
$cid = $mysqli->insert_id;
$mysqli->query("INSERT INTO contacts SET contact_name='Orphan', contact_email='o@x.test', contact_department='Sales', contact_client_id=0, contact_created_at=NOW()");
$oid = $mysqli->insert_id;

$g = new DeptFake();
$a = new EntraDisableRuleAction();
$a->execute($mysqli, $g, ['revoke_sessions' => 1], ['contact_id' => $cid], ['name' => 't'], false);
$ok($g->dept === ['Finance'], 'department passed to the Entra check is the RivetIT department, not the free-text field');
$g->dept = [];
$a->execute($mysqli, $g, ['revoke_sessions' => 1], ['contact_id' => $oid], ['name' => 't'], false);
$ok($g->dept === [''], 'a contact with no department passes an empty department (the service then refuses)');
exit($fails ? 1 : 0);
