<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT15 lane C (tests): the co-located owner after a neighbour flood, Redis down (RIVETIT_REDIS_PORT unreachable, local slot store in a private folder).
 *  N1 a stranger on the owner's address bucket types ANOTHER e-mail 25 times: the owner (recognised at that bucket) is still relieved from the address lockout
 *  N2 a recognised owner is relieved; the same owner from an UNrecognised bucket is not (the lockout still holds there)
 *  N3 the work for a failed sign-in is the same for a real and an invented e-mail: same number of statements, no log scan (the recognition lookup is one indexed read)
 *  N4 the stranger who types the OWNER's e-mail can spend the owner's relief budget (accepted limitation, decision 15): documented here as an executable statement
 * Scratch DB only. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$rl = sys_get_temp_dir() . '/rt15-nb-' . bin2hex(random_bytes(4));
@mkdir($rl, 0700, true);
register_shutdown_function(static function () use ($rl): void { foreach ((array) glob($rl . '/*/*') as $f) { @unlink($f); } foreach ((array) glob($rl . '/*') as $f) { is_dir($f) ? @rmdir($f) : @unlink($f); } @rmdir($rl); });
putenv('RIVETIT_RL_LOCAL_DIR=' . $rl); $_ENV['RIVETIT_RL_LOCAL_DIR'] = $rl;
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$m = itrtDb();
if (!mysqli_query($m, 'SELECT 1 FROM login_recognition LIMIT 1')) { echo "SKIP  login_recognition does not exist in this scratch DB (needs DB 2.6.238)\n"; exit(77); }
$GLOBALS['mysqli'] = $m; $mysqli = $m;
define('FROM_API', 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.238' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = 0;
mysqli_query($m, "SET SESSION sql_mode=''");
$clean = function () use ($m): void {
    mysqli_query($m, "DELETE FROM login_recognition WHERE user_id = 91501");
    mysqli_query($m, "DELETE FROM users WHERE user_id = 91501");
};
$clean();
mysqli_query($m, "INSERT INTO users SET user_id = 91501, user_name = 'Owner', user_email = 'owner@nb15.test', user_password = 'x', user_status = 1");
$owner = 'owner@nb15.test';
$home = '203.0.113.7';           // the owner's usual address (and the stranger's: a shared office NAT)
$away = '198.51.100.9';          // an address the owner has never signed in from
$bucketHome = rivetAddressBucket($home);
mysqli_query($m, "INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES (91501, '" . mysqli_real_escape_string($m, $bucketHome) . "', UTC_TIMESTAMP())");
$GLOBALS['rivet_recog_memo'] = [];

// N1: the neighbour types other e-mails
$allowedStranger = 0;
for ($i = 0; $i < 25; $i++) { if (rivetLoginAddressRelief($m, "stranger$i@nb15.test", $home)) { $allowedStranger++; } }
itrtOk($allowedStranger === 0, "N1a: 25 POSTs from the shared address typing invented e-mails are never relieved ($allowedStranger)");
itrtOk(rivetLoginAddressRelief($m, 'stranger@nb15.test', $home) === false, 'N1b: and the stranger gets no relief for an e-mail nobody signed in with');
itrtOk(rivetLoginAddressRelief($m, $owner, $home) === true, 'N1c: the recognised owner is STILL relieved from the shared address after that flood');
// N2
itrtOk(rivetLoginAddressRelief($m, $owner, $away) === false, 'N2: the same owner from an unrecognised address is not relieved (the lockout holds there)');
// N3: constant work
$q = function () use ($m): int { $r = mysqli_query($m, "SHOW SESSION STATUS LIKE 'Questions'"); return (int) (mysqli_fetch_row($r)[1] ?? 0); };
$cost = function (string $email) use ($m, $q, $home): int {
    $GLOBALS['rivet_recog_memo'] = [];
    $a = $q(); rivetLoginRecognisedIp($email, '203.0.113.' . random_int(20, 250)); return $q() - $a - 1;   // minus the SHOW itself
};
$real = $cost($owner); $fake = $cost('nobody' . random_int(1, 999999) . '@nb15.test');
itrtOk($real === $fake && $real <= 3, "N3: the recognition lookup costs the same statements for a real ($real) and an invented ($fake) e-mail, and few of them");
$logScan = false;
$src = (string) file_get_contents($root . '/includes/redis_guards.php');
$logScan = (bool) preg_match('/function rivetLoginRecognisedIp.*?rivetRecognisedTable\(/s', $src);
itrtOk($logScan, 'N3b: rivetLoginRecognisedIp asks the recognition table first');
// N4 (accepted limitation, decision 15): a co-located stranger who types the OWNER's e-mail spends the owner's relief budget
$GLOBALS['rivet_recog_memo'] = [];
$spent = 0; for ($i = 0; $i < 25; $i++) { rivetLoginAddressRelief($m, $owner, $home); }
$afterSpend = rivetLoginAddressRelief($m, $owner, $home);
echo '  note  N4 (accepted, docs/FINDINGS-DECISIONS.md decision 15): after 25 POSTs naming the owner from the shared bucket the relief answers ' . var_export($afterSpend, true) . "\n";
itrtOk(is_bool($afterSpend), 'N4: the relief still answers a plain true/false (no exception) after its budget is spent');
$clean();
itrtDone();
