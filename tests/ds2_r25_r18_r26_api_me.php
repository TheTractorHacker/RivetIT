<?php
declare(strict_types=1);
// CI-EMPTY-DB: needs a database with no tables (it creates its own)
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R25 / R18 / R26:
 *  R25 a changed display name / e-mail must not equal another active staff user's name or e-mail (mobile sign-in matches both);
 *  R18 ... but an UNCHANGED shared display name must not block saving other profile fields;
 *  R26 api/v1/me.php: an unreadable stored MFA seed is "MFA unavailable" (403), never "MFA off" (both the biometric enrolment and the
 *      password/e-mail change paths).
 * Needs a scratch table users (user_id, user_type, user_archived_at, user_name, user_email):
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=<scratch> RIVETIT_TEST_DB_USER=.. RIVETIT_TEST_DB_PASS=.. php tests/ds2_r25_r18_r26_api_me.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$me = (string) file_get_contents("$root/api/v1/me.php");
$ok(substr_count($me, "(string) (\$bio_user['user_token'] ?? '') !== ''") === 1 && str_contains($me, "api_error(403, 'Two-factor authentication is unavailable"), 'R26 biometric enrolment refuses an unreadable MFA seed');
$ok(substr_count($me, "(string) (\$user['user_token'] ?? '') !== ''") === 1, 'R26 password/e-mail change refuses an unreadable MFA seed');
$ok(strpos($me, "empty(\$bio_totp_secret) && (string)") < strpos($me, 'if (!empty($bio_totp_secret)) {'), 'R26 the unreadable-seed check comes before the "seed present" branch');
$prof = (string) file_get_contents("$root/agent/user/post/profile.php");
$ok(strpos($prof, 'accountIdentifierClash(') !== false && strpos($prof, 'accountIdentifierClash(') < strpos($prof, 'addToMailQueue($data)') && strpos($prof, 'accountIdentifierClash(') < strpos($prof, "'avatar'"), 'R19/R25 the clash check runs before the e-mail notice and the avatar change');
$ok(str_contains($me, 'accountIdentifierClash(') && !str_contains($me, "user_email = '\$name') LIMIT 1"), 'R25 API /me uses the shared name+e-mail check');

if (getenv('RIVETIT_TEST_DB') === '1') {
    $dbn = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!preg_match('/scratch/i', $dbn)) { fwrite(STDERR, "Refusing: DB name must contain 'scratch'\n"); exit(2); }
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $dbn);
    if ($mysqli->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
    $mysqli->query('CREATE TABLE IF NOT EXISTS users (user_id INT PRIMARY KEY, user_type INT NOT NULL DEFAULT 1, user_archived_at DATETIME NULL, user_name VARCHAR(200), user_email VARCHAR(200))');
    $mysqli->query('DELETE FROM users');
    $mysqli->query("INSERT INTO users VALUES (3, 1, NULL, 'Agent A', 'a@x.test'), (9, 1, NULL, 'jsmith', 'b@x.test'), (10, 1, NULL, 'Agent A', 'c@x.test'), (11, 1, '2026-01-01', 'gone', 'gone@x.test'), (12, 2, NULL, 'portal', 'p@x.test')");
    require_once "$root/includes/api_account_proof.php";
    $clash = fn (int $id, string $n, string $e, bool $nc, bool $ec) => accountIdentifierClash($mysqli, $id, $n, $e, $nc, $ec);
    $ok($clash(3, 'jsmith', 'a@x.test', true, false) === true, "R25 taking a colleague's display name is refused");
    $ok($clash(3, 'Agent A', 'a@x.test', false, false) === false, 'R18 an unchanged display name shared with another agent does not block the save');
    $ok($clash(10, 'Agent A', 'c@x.test', false, false) === false, 'R18 the other holder of the shared name can save too');
    $ok($clash(3, 'b@x.test', 'a@x.test', true, false) === true, "R25 a name equal to another user's e-mail is refused");
    $ok($clash(3, 'Agent A', 'jsmith', false, true) === true, "R25 an e-mail equal to another user's display name is refused");
    $ok($clash(3, 'Agent A', 'b@x.test', false, true) === true, "an e-mail already used by another user is refused");
    $ok($clash(3, 'gone', 'gone@x.test', true, true) === false, 'an archived colleague cannot sign in, so it is not a clash');
    $ok($clash(3, 'portal', 'p@x.test', true, true) === false, 'portal (type 2) logins are not matched by the staff sign-in');
    $ok($clash(3, 'Brand New', 'new@x.test', true, true) === false, 'an unused name and e-mail pass');
    $mysqli->query('DROP TABLE users');
}
exit($fails === 0 ? 0 : 1);
