<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT4 (r3-lockout account-existence oracle / reg-api #69, #44/#2, #45, #48): the mobile / employee API sign-in gate.
 *  - accent / case variants of one name share one counter (same collation as the account lookup), for a name that exists and one that does not;
 *  - the typed identifier is also capped across ALL addresses, for known and unknown names alike;
 *  - a recognised address keeps working when someone on the same address burns the address-wide cap with invented names;
 *  - the identifier tag is keyed (not a bare SHA-256), and a settled reservation no longer reads as a failure. Scratch DB, Redis down. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';   // IT-RT9: this test is a Redis-down test: force it, whatever the runner's environment offers
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
mysqli_query($m, "DELETE FROM users WHERE user_email IN ('tech@example.test')");
mysqli_query($m, "INSERT INTO users SET user_name='Tech Person', user_email='tech@example.test', user_type=1, user_status=1, user_role_id=3, user_password='x'");
$u = (int) mysqli_insert_id($m);
$clean = fn() => mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.%' OR log_user_id = $u");
$clean();
$GLOBALS['session_user_agent'] = 'x';
$gate = fn(string $ip, string $ident, int $uid, string $email) => rivetApiSigninGate($m, $ip, $ident, $uid, $email, 'password', $uid > 0 ? 'Tech failed password on mobile API login' : 'Mobile API sign-in failed for an unknown account');
// IT-RT6: -2 = answered as a plain wrong password without being checked (the account layer); it is not a 429, so it counts as "proceeds" here
$run = function (array $names, int $uid, string $email, string $ip) use ($gate): array { $o = []; foreach ($names as $n) { $r = $gate($ip, $n, $uid, $email); $o[] = ($r > 0 || $r === -2) ? 200 : 429; } return $o; };

// 1) the oracle: six accent / case variants from one address
$known = $run(['tech@example.test', 'tëch@example.test', 'téch@example.test', 'tèch@example.test', 'TECH@example.test', 'têch@example.test'], $u, 'tech@example.test', '198.18.0.1');
$clean();
$ghost = $run(['ghost@example.test', 'ghöst@example.test', 'ghóst@example.test', 'ghòst@example.test', 'GHOST@example.test', 'ghôst@example.test'], 0, '', '198.18.0.2');
$clean();
echo '  known: ' . json_encode($known) . '  unknown: ' . json_encode($ghost) . "\n";
itrtOk($known === $ghost, 'A: a name that exists and one that does not give the same answers for six accent variants');
itrtOk($ghost[5] === 429 && $known[5] === 429, 'A: both are refused by the 6th request');

// 2) identifier ceiling across addresses (25 / 5 min): known and unknown alike
foreach ([['tech@example.test', $u, 'tech@example.test'], ['nobody@example.test', 0, '']] as [$name, $uid, $email]) {
    for ($a = 0; $a < 5; $a++) { $run([$name, $name, $name, $name, $name], $uid, $email, "198.18.1.$a"); }   // 25 failures over 5 addresses
    $probe = $gate('198.18.1.99', $name, $uid, $email);
    itrtOk($probe <= 0, "B: '$name' typed 25 times over 5 addresses: the 26th, from a new address, is refused without a check (IT-RT6/8: -2 = a plain 401, or 0 = the cheap 429 that now comes first; the same for a real and an invented name; got $probe)");
    $clean();
}

// 2b) IT-RT7: the account-wide total. Rotating the typed spelling (e-mail, display name, case) over many addresses recognised for ANOTHER account never gets more than
// the account ceiling's worth of passwords verified (a gate answer > 0 means "verify the password"); the total is per account, not per typed text
$tot = 0;
for ($a = 0; $a < 12; $a++) {
    mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='198.18.9.$a', log_user_id=" . ($u + 100000) . ", log_created_at = UTC_TIMESTAMP()");
    itrtSeedRecognition($m);   // IT-RT11: the recognition table is what the lookup reads
    foreach (['tech@example.test', 'Tech Person', 'TECH PERSON', 'Tech@Example.test'] as $spell) { for ($k = 0; $k < 5; $k++) { unset($GLOBALS['rivet_addr_recognised']); if ($gate("198.18.9.$a", $spell, $u, 'tech@example.test') > 0) { $tot++; } } }
}
itrtOk($tot <= RIVET_API_SIGNIN_ACCOUNT_LIMIT, "B2: 240 guesses at one account over 12 addresses that another account signed in from: $tot passwords verified in all (account ceiling " . RIVET_API_SIGNIN_ACCOUNT_LIMIT . ')');
$clean();
mysqli_query($m, "DELETE FROM logs WHERE log_ip LIKE '198.18.9.%'");

// 3) shared address: tech is recognised at 198.18.2.7; 25 failures with invented names from that address do not lock tech out
mysqli_query($m, "INSERT INTO logs SET log_type='Login', log_action='Success', log_description='x', log_ip='198.18.2.7', log_user_id=$u");
itrtSeedRecognition($m);
for ($i = 0; $i < 30; $i++) { $gate('198.18.2.7', "invented$i@example.test", 0, ''); }
$addr = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type='API Login' AND log_ip='198.18.2.7'"))[0];
itrtOk($addr >= 25, "C: the shared address has burnt the address-wide cap ($addr failure rows)");
itrtOk($gate('198.18.2.7', 'tech@example.test', $u, 'tech@example.test') > 0, 'C: tech, recognised at that address, still gets to try their password');
// IT-RT5: the exemption is decided from the ADDRESS alone (some account signed in from it), never from the typed name, so a real and an invented name get the same answer
itrtOk($gate('198.18.2.7', 'other-invented@example.test', 0, '') > 0, 'C: IT-RT5: a further invented name from that recognised address is let through too (the answer does not depend on the name)');
for ($i = 0; $i < 5; $i++) { $gate('198.18.2.7', 'repeat@example.test', 0, ''); }
itrtOk($gate('198.18.2.7', 'repeat@example.test', 0, '') === 0, 'C: ...but one typed name is still capped to 5 per address');
$clean();

// 4) keyed tag
$tag = rivetApiSigninIdentTag('hunter2', $m);
itrtOk($tag !== '[k:' . substr(hash('sha256', 'hunter2'), 0, 16) . ']', 'D: the identifier tag is not a bare SHA-256 of the typed text');
itrtOk(rivetApiSigninIdentTag('TËCH@x.test', $m) === rivetApiSigninIdentTag('tech@x.test ', $m), 'D: accent, case and trailing blanks collide');
itrtOk(rivetApiSigninIdentTag('tech@x.test', $m) !== rivetApiSigninIdentTag('tesh@x.test', $m), 'D: different names do not');

// 5) a settled reservation no longer reads as a failure
$res = $gate("198.18.3.3", "tech@example.test", $u, "tech@example.test");
rivetApiSigninSettle($m, $res, 'Password OK');
$row = mysqli_fetch_assoc(mysqli_query($m, "SELECT log_action, log_description FROM logs WHERE log_id = $res"));
itrtOk($row['log_action'] === 'Password OK' && !str_contains($row['log_description'], 'failed'), "E: settled row reads '{$row['log_description']}'");
$clean();
mysqli_query($m, "DELETE FROM users WHERE user_id = $u");
itrtDone();
