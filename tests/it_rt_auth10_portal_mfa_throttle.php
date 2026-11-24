<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-AUTH-10: the department-portal MFA step is throttled per account and address like the agent step, under its own key ('pmfa:'),
 * so a fresh password POST (fresh pending state) no longer resets the guess budget. Private redis; the login.php branch is checked in source. */
$root = dirname(__DIR__);
$src = (string) file_get_contents($root . '/login.php');
$blk = substr($src, (int) strpos($src, "isset(\$_POST['portal_mfa_login'])"), 6000);
$thr = strpos($blk, 'rivetWebMfaGate($mysqli, \'pmfa:\''); $ver = strpos($blk, 'TokenAuth6238::verifyOnce');
itrtOk($thr !== false && $ver !== false && $thr < $ver, 'login.php: the portal MFA branch calls the throttle gate rivetWebMfaGate(pmfa:...) before verifying the code');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $rport = (int) explode(':', (string) stream_socket_get_name($sock, false))[1]; fclose($sock);
$rproc = proc_open(['redis-server', '--port', (string) $rport, '--save', '', '--appendonly', 'no', '--bind', '127.0.0.1'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($rproc): void { @proc_terminate($rproc); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $rport); $i++) { usleep(100000); }
foreach (['RIVETIT_REDIS_HOST' => '127.0.0.1', 'RIVETIT_REDIS_PORT' => (string) $rport] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }
require_once $root . '/vendor/autoload.php'; require_once $root . '/functions.php';
$GLOBALS['mysqli'] = itrtDb();
require_once $root . '/includes/redis_guards.php';
if (!rivetRedisGuardsOn()) { echo "SKIP: redis module off\n"; exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
$r = []; for ($i = 0; $i < 12; $i++) { $r[] = rivetLoginThrottle('pmfa:p@example.test', '203.0.113.9'); }
itrtOk($r[9] === 0 && $r[10] > 0, 'the 11th portal MFA guess from one address is refused (about 10 per 5 minutes, not 50)');
itrtOk(rivetLoginThrottle('mfa:p@example.test', '203.0.113.9') === 0, 'the agent MFA bucket for the same address is untouched (separate key)');
itrtDone();
