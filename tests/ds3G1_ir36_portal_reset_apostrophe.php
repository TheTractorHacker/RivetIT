<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR36: portal reset for an address with an apostrophe (O'Brien): the SQL lookup finds the row and the comparison must too (scratch DB: users). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$mysqli = dsF_db();   // sanitizeInput() reads the global $mysqli
dsF_load_function($root . '/functions.php', 'sanitizeInput');
require_once $root . '/includes/portal_guard.php';
$mysqli->query('DELETE FROM users');
$mysqli->query("INSERT INTO users SET user_email = 'pat.o\\'brien@corp.com'");
$posted = "Pat.O'Brien@corp.com";
$esc = sanitizeInput($posted);
$row = $mysqli->query("SELECT user_email FROM users WHERE user_email = '$esc' LIMIT 1")->fetch_assoc();
dsF_ok($row !== null && $row['user_email'] === "pat.o'brien@corp.com", 'the SQL lookup with the escaped value finds the apostrophe address');
dsF_ok(($row['user_email'] == $esc) === false, 'control: the OLD comparison (stored == SQL-escaped input) is false, so no token / mail was produced');
dsF_ok(portalResetEmailMatches($row['user_email'], $posted) === true, 'new comparison on the raw value matches (case-insensitive)');
dsF_ok(portalResetEmailMatches($row['user_email'], "other@corp.com") === false && portalResetEmailMatches($row['user_email'], "o'brien@corp.com") === false, 'a different address does not match');
dsF_ok(portalResetEmailMatches('', '') === false, 'empty never matches');
// the link round trip: the hidden field carries the RAW stored address; escaping it once finds the same row
$hidden = $row['user_email'];
$again = $mysqli->query("SELECT user_email FROM users WHERE user_email = '" . sanitizeInput($hidden) . "'")->fetch_assoc();
dsF_ok($again !== null, 'set-password step: the raw hidden value escaped once finds the account');
$src = (string) file_get_contents($root . '/client/login_reset.php');
dsF_ok(str_contains($src, 'portalResetEmailMatches((string) $row[\'user_email\'], $email_raw)') && !str_contains($src, "\$row['user_email'] == \$email"), 'handler uses the raw comparison');
$mysqli->query('DELETE FROM users');
dsF_done();
