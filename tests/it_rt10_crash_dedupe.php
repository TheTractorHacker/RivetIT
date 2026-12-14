<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: a crash report retried while the install-wide ceiling refuses is not answered 'logged' without being stored: the repeat allowance is looked at first
 * and spent only after the ceiling said yes (api_crash_report_is_new($peek)). No DB; needs Redis down. */
define('FROM_API', 1);
$root = dirname(__DIR__);
require_once $root . '/includes/redis_guards.php';
require_once $root . '/api/v1/includes/api_ratelimit.php';
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
if (rivetRedisGuardsOn()) { fwrite(STDERR, "SKIP: Redis is on; the test needs it down\n"); exit(77); }
if ((string) getenv('RIVETIT_RL_LOCAL_DIR') === '') { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$trace = "java.lang.IllegalStateException: boom\n\tat app.Foo.bar(Foo.kt:12)\n";
$ip = '203.0.113.50';
// the install-wide ceiling is spent
for ($i = 0; $i < 201; $i++) { api_rate_limit('crash_all', 200, 600, false, true); }
$ok(api_crash_report_global_ok(0) === false, 'D1: the install-wide ceiling refuses');
// the handler's order: peek, ceiling, spend. Seven refused retries must not use up the repeat allowance
for ($i = 0; $i < 7; $i++) { if (api_crash_report_is_new($trace, $ip, 0, true) && !api_crash_report_global_ok(0)) { /* 429, nothing spent */ } }
$ok(api_crash_report_is_new($trace, $ip, 0, true) === true, 'D2: after 7 refused retries the crash is still "new" (before: the allowance was spent, retries answered 201 and dropped)');
// once the ceiling frees, the report is stored and spends the allowance
$n = 0; for ($i = 0; $i < 6; $i++) { if (api_crash_report_is_new($trace, $ip, 0)) { $n++; } }
$ok($n === 5, "D3: five stored per hour, the sixth is a duplicate ($n)");
$ok(api_crash_report_is_new($trace, $ip, 0, true) === false, 'D4: the peek now reports it spent');
$src = (string) file_get_contents($root . '/api/v1/crash_reports.php');
$ok(strpos($src, "(int) \$api_user_id, true)") < strpos($src, 'api_crash_report_global_ok') && strpos($src, 'api_crash_report_global_ok') < strrpos($src, 'api_crash_report_is_new'), 'D5: handler order is peek, ceiling, spend');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
