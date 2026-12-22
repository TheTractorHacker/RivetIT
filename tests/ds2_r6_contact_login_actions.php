<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-93 / IT-DS-109 / IT-DS-17 (agent/post/contact.php): archive, restore, delete and anonymise touch a linked login only when it is a plain
 * portal login; archive, delete, anonymise and auth-method / password changes end the login's API tokens. Scratch DB for the helper; static checks for wiring.
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$src = (string) file_get_contents("$root/agent/post/contact.php");
$ok(substr_count($src, 'contactPlainPortalLogin(') === 7, 'seven action sites (bulk archive/restore/delete, anonymise, archive, restore, delete) resolve the login through contactPlainPortalLogin');
preg_match_all('/UPDATE users SET user_(?:archived_at|name)|DELETE FROM users/', $src, $m);
$ok(count($m[0]) === 9, 'every archive/restore/delete/edit of a linked user is accounted for (9 statements; IT-RT14 added the level-2 name-only update, guarded by contactLoginEditable + user_type = 2)');
// every such statement sits inside a block guarded by the helper
foreach (explode("\n", $src) as $i => $line) {
    if (!str_contains($line, "user_name = '\$name'") && preg_match('/UPDATE users SET (user_archived_at|user_name = \'Archived)|DELETE FROM users/', $line)) {
        $before = implode("\n", array_slice(explode("\n", $src), max(0, $i - 8), 8));
        $ok(str_contains($before, 'contactPlainPortalLogin('), 'line ' . ($i + 1) . ' is guarded by contactPlainPortalLogin');
    }
}
$ok(substr_count($src, 'userRevokeBearerCredentials(') === 7, 'bulk archive, bulk delete, anonymise, archive, delete, "No Access" and the agent-set password: 7 revoke calls');
$ok(str_contains($src, "user_auth_method FROM users WHERE user_id = \$contact_user_id") && str_contains($src, 'a changed sign-in method ends employee API tokens'), 'auth-method change revokes tokens');
$ok(str_contains($src, 'userRevokeBearerCredentials($mysqli, (int) $contact_user_id);   // IT-DS-109'), 'password change revokes tokens');

$dbName = (string) getenv('RIVETIT_TEST_DB_NAME');
if (getenv('RIVETIT_TEST_DB') === '1' && str_contains($dbName, 'scratch')) {
    require_once "$root/includes/access_guard.php";
    $db = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $dbName);
    $db->query('DROP TABLE IF EXISTS users');
    $db->query('CREATE TABLE users (user_id INT PRIMARY KEY, user_type INT, user_role_id INT)');
    $db->query('INSERT INTO users VALUES (1,2,0),(2,1,3),(3,2,5),(4,1,0)');
    $ok(contactPlainPortalLogin($db, 1) === 1, 'plain portal login (type 2, no role) is acted on');
    $ok(contactPlainPortalLogin($db, 2) === 0, 'agent user (type 1) is left alone');
    $ok(contactPlainPortalLogin($db, 3) === 0, 'portal login carrying an agent role is left alone');
    $ok(contactPlainPortalLogin($db, 4) === 0, 'admin-type user is left alone');
    $ok(contactPlainPortalLogin($db, 99) === 0 && contactPlainPortalLogin($db, 0) === 0, 'missing / zero id yields 0');
    $db->query('DROP TABLE users');
} else {
    echo "SKIP  DB helper checks (set RIVETIT_TEST_DB=1 and RIVETIT_TEST_DB_NAME/USER/PASS to a scratch DB)\n";
}
exit($fails === 0 ? 0 : 1);
