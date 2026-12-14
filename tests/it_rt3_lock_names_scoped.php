<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT3: GET_LOCK names are server-wide and beta, prod and the demos share one MariaDB, so one install's audit-chain / agent-feed / OIDC-key / quality-outbox /
 * initial-issue lock stalled the others. The names carry a digest of the database name now. Proof with two scratch databases on this server: a lock held by
 * install A does not block install B, and still blocks a second connection of A. */
$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';
$a = itrtDb();
mysqli_query($a, 'CREATE DATABASE IF NOT EXISTS itflow_scratch_lockb');
$b = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', 'itflow_scratch_lockb', 0, getenv('DSC_SOCK') ?: null);
$a2 = itrtDb();
// 1. the audit chain
$chA = new \ITFlow\Audit\AuditChain($a, 'k'); $chB = new \ITFlow\Audit\AuditChain($b, 'k'); $chA2 = new \ITFlow\Audit\AuditChain($a2, 'k');
itrtOk($chA->lock(0) === true, 'audit chain: install A takes its lock');
itrtOk($chB->lock(0) === true, 'audit chain: install B (another database, same server) is NOT blocked by A');
itrtOk($chA2->lock(0) === false, 'audit chain: a second connection of A is still serialised');
$chA->unlock(); $chB->unlock();
// 2. the agent-feed lock expression
require_once $root . '/includes/rmm_agent_feed.php';
$sql = RIVET_AGENT_FEED_LOCK_SQL;
$get = fn(mysqli $c) => (int) mysqli_fetch_row(mysqli_query($c, "SELECT GET_LOCK($sql, 0)"))[0];
itrtOk($get($a) === 1 && $get($b) === 1 && $get($a2) === 0, 'agent feed: A and B each get the lock, A\'s second connection does not');
foreach ([$a, $b] as $c) { mysqli_query($c, "SELECT RELEASE_LOCK($sql)"); }
// 3. the remaining names are scoped in source (their code paths need an OIDC key store / QMS / a ticket)
foreach (['src/Oidc/KeyStore.php' => 'rivetit_oidc_key', 'src/Quality/Outbox.php' => 'rivetit_quality_outbox'] as $f => $n) {
    $s = (string) file_get_contents("$root/$f");
    itrtOk(!preg_match("/GET_LOCK\\('/", $s) && str_contains($s, "SHA1(DATABASE())") && str_contains($s, ":$n"), "$f: lock name '$n' is database-scoped");
}
$s = (string) file_get_contents($root . '/agent/ticket.php');
itrtOk(str_contains($s, "':rivet_initial_issue_'") && str_contains($s, "SELECT DATABASE()"), 'agent/ticket.php: the initial-issue lock name is database-scoped');
mysqli_query($a, 'DROP DATABASE IF EXISTS itflow_scratch_lockb');
itrtDone();
