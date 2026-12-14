<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT16 lane A: the log-room dedupe normalised the description twice (not idempotent) and compared a text that is not the stored one for descriptions over the column cut, so a
 * repeated refusal wrote a row per attempt instead of one row with a count. Redis down (local counters), scratch DB. Descriptions: plain, 950 bytes, 1200 bytes, backslash-quote. */
define('FROM_API', 1);
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC' WHERE company_id = 1");
$GLOBALS['session_user_agent'] = 'x'; $GLOBALS['session_user_id'] = 0; $GLOBALS['session_name'] = '';
$libs = rtl_dir();
function rtl_dir(): string { return (string) getenv('RIVETIT_RL_LOCAL_DIR'); }
$cases = [
    'plain'          => 'RT16 plain refusal for user@example.test',
    '950 bytes'      => 'RT16 long ' . str_repeat('a', 940),
    '1200 bytes'     => 'RT16 longer ' . str_repeat('b', 1188),
    'backslash-quote' => "RT16 name a\\\\'b@x.test",
];
$n = 0;
foreach ($cases as $label => $desc) {
    $n++;
    $ip = '198.18.16.' . $n;
    mysqli_query($m, "DELETE FROM logs WHERE log_type = 'RT16 Room'");
    $GLOBALS['session_ip'] = $ip;
    $written = 0;
    for ($i = 0; $i < 20; $i++) {
        if (rivetLogRoom($m, 'RT16 Room', 'Blocked', $ip, 10, 300, $desc, 400)) {
            logAction('RT16 Room', 'Blocked', $desc);
            $written++;
        }
        rivetSigninLockRelease($m, 'logroom:RT16 Room|Blocked|' . rivetAddressBucket($ip));
    }
    $rows = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM logs WHERE log_type = 'RT16 Room'"))[0];
    $text = (string) (mysqli_fetch_row(mysqli_query($m, "SELECT log_description FROM logs WHERE log_type = 'RT16 Room' ORDER BY log_id LIMIT 1"))[0] ?? '');
    itrtOk($written === 1 && $rows === 1, "L1 [$label]: 20 identical refusals write ONE row (written=$written rows=$rows)");
    itrtOk(str_contains($text, 'refused in this window'), "L2 [$label]: that row carries the refusal count (" . substr($text, -45) . ')');
    $sz = strlen($text);
    itrtOk($sz <= 1000, "L3 [$label]: the rewritten row still fits the column ($sz bytes)");
}
mysqli_query($m, "DELETE FROM logs WHERE log_type = 'RT16 Room'");
itrtDone();
