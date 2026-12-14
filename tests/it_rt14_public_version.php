<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14: the PUBLIC-role gate decides from VERSION() AND @@version_comment, in the wizard (setupServerHasPublicRole) and in deploy/lib/common.sh (_restore_server_has_public_role).
 * BEFORE: RIVETIT_RT14_OLD_ROOT=<dir holding setup/setup_functions.php and deploy/lib/common.sh of 02be8df52>. */
$root = getenv('RIVETIT_RT14_OLD_ROOT') ?: dirname(__DIR__);
$fail = 0; $ok = function (bool $c, string $l) use (&$fail): void { echo ($c ? 'ok    ' : 'FAIL  ') . $l . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents($root . '/setup/setup_functions.php');
preg_match('/if \(!function_exists\(\'setupServerHasPublicRole\'\)\) \{.*?\n}\n/s', $src, $m) || exit("FAIL setupServerHasPublicRole not found\n");
eval($m[0]);
$cases = [   // [server_info, version_comment, has PUBLIC role]
    ['11.8.6-MariaDB-ubu2404', 'mariadb.org binary distribution', true],
    ['10.11.6-MariaDB', 'mariadb.org binary distribution', true],
    ['10.5.23-MariaDB', 'mariadb.org binary distribution', false],     // genuinely old: still no PUBLIC role
    ['5.5.5-10.6.12-MariaDB', 'MariaDB Server', false],
    ['8.4.2', 'MySQL Community Server - GPL', false],
    ['8.0.30', 'mariadb.org binary distribution', true],               // "mariadbd --version=8.0.30" / a proxy: the handshake lies, the comment does not
    ['8.0.30', 'Debian 11.8.6+maria~ubu2404 MariaDB Server', true],
    ['', '', true],                                                    // unreadable: fail closed
];
foreach ($cases as [$si, $vc, $want]) {
    $ok(setupServerHasPublicRole($si, $vc) === $want, "wizard: server_info='$si' comment='$vc' => " . ($want ? 'has PUBLIC' : 'no PUBLIC'));
}
$sh = $root . '/deploy/lib/common.sh';
foreach ($cases as [$si, $vc, $want]) {
    $cmd = 'bash -c ' . escapeshellarg('eval "$(sed -n "/^_restore_server_has_public_role() {/,/^}/p" ' . $sh . ')"; _restore_server_has_public_role "$1" "$2"; echo $?') . ' _ ' . escapeshellarg($si) . ' ' . escapeshellarg($vc);
    $r = trim((string) shell_exec($cmd));
    $ok($r === ($want ? '0' : '1'), "common.sh: version='$si' comment='$vc' => " . ($want ? 'has PUBLIC' : 'no PUBLIC') . " (got $r)");
}
echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n"; exit($fail === 0 ? 0 : 1);
