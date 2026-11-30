<?php
/* IT-RT8 child process: one API sign-in gate call from a fresh PHP process (the parallel-burst test). argv: ip ident uid email. Prints the gate's answer. Scratch DB only (DSC_*). */
declare(strict_types=1);
require_once __DIR__ . '/it_rt_d.php';
define('FROM_API', 1);
$root = dirname(__DIR__, 2);
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/redis_guards.php';
$GLOBALS['session_user_agent'] = 'x';
$GLOBALS['session_user_id'] = 0;
[, $ip, $ident, $uid, $email] = $argv;
echo rivetApiSigninGate($m, $ip, $ident, (int) $uid, $email, 'password', 'Race Eight failed password on mobile API login'), "\n";
