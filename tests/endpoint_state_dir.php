<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-182: RMM_STATE_DIR 'none' means off, and a relative value is anchored to the install root. Subprocesses (a constant cannot be redefined). */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$dir = function (?string $const) use ($root): string {
    $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';' . ($const === null ? '' : 'define("RMM_STATE_DIR", ' . var_export($const, true) . ');') . 'var_export(\ITFlow\Core\Adapter\Endpoint\EndpointModuleState::directory());';
    return trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
};
$ok($dir('none') === 'NULL' && $dir('') === 'NULL' && $dir('OFF') === 'NULL', "'none', 'OFF' and '' disable the state directory");
$ok($dir('state/x') === var_export($root . '/state/x', true), 'a relative path is anchored to the install root');
$ok($dir('/var/lib/rivet/state') === var_export('/var/lib/rivet/state', true), 'an absolute path is used as written');
$ok(str_ends_with($dir(null), "/backups/rmm-state'"), 'the default is unchanged');
$ok(str_contains((string) file_get_contents($root . '/.gitignore'), '**/rmm_state.json') && !is_file($root . '/admin/none/rmm_state.json') && !is_file($root . '/none/rmm_state.json'), 'rmm_state.json is ignored by git and the stray tracked copies are gone');
exit($fails ? 1 : 0);
