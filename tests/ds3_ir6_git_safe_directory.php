<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * Review IR6: releaseGitCmd() ignores system/global git config, so the web user's safe.directory entry never applied and every update
 * check failed with "dubious ownership" on a checkout owned by another account. The command now names the checkout itself.
 * Real git, temp repo, GIT_TEST_ASSUME_DIFFERENT_OWNER=1 (git's own switch to simulate a checkout owned by another uid).
 *   php tests/ds3_ir6_git_safe_directory.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
define('APP_UPDATE_REMOTE', 'origin');
require $root . '/includes/release_channel.php';

$t = sys_get_temp_dir() . '/ds3_ir6_' . bin2hex(random_bytes(4));
mkdir($t);
shell_exec("cd $t && git init -q -b production repo && cd repo && git config user.email a@b.c && git config user.name t && echo a > f && git add f && git commit -qm one 2>&1");
$repo = "$t/repo";
putenv('GIT_TEST_ASSUME_DIFFERENT_OWNER=1');
putenv('GIT_CONFIG_GLOBAL=/dev/null'); putenv('GIT_CONFIG_NOSYSTEM=1');   // a CI runner's global safe.directory=* would break the control
$real = realpath($repo);

$o = (string) shell_exec("git -C $repo rev-parse HEAD 2>&1");
$ok(str_contains($o, 'dubious ownership'), 'control: plain git refuses the "other owner" checkout');
// the old command (no safe.directory) fails the same way
$old = 'env GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 git -c core.hooksPath=/dev/null';
$o = (string) shell_exec("$old -C $repo rev-parse HEAD 2>&1");
$ok(str_contains($o, 'dubious ownership'), 'control: the old releaseGitCmd() shape fails with dubious ownership');

[$code, $out] = releaseGit($repo, 'rev-parse HEAD');
$ok($code === 0 && preg_match('/^[0-9a-f]{40}$/', trim((string) $out[0])) === 1, 'releaseGit() works on the other-owner checkout');
$o = shell_exec(releaseGitCmdIn($repo) . ' rev-parse --abbrev-ref HEAD 2>&1');
$ok(trim((string) $o) === 'production', 'releaseGitCmdIn() works too (callers that had no -C)');

$cmd = releaseGitCmd($repo);
$ok(str_contains($cmd, escapeshellarg('safe.directory=' . $real)), 'the command names exactly the checkout');
$ok(!str_contains($cmd, 'safe.directory=*') && !str_contains(releaseGitCmd(), 'safe.directory'), 'never a wildcard; no directory, no safe.directory');
$ok(str_contains($cmd, 'GIT_CONFIG_NOSYSTEM=1') && str_contains($cmd, 'GIT_CONFIG_GLOBAL=/dev/null'), 'system/global config still ignored');
$ok(releaseGitSafeDirectoryArg('/nonexistent/' . bin2hex(random_bytes(3))) === '' && releaseGitSafeDirectoryArg('/') === '', 'unresolvable path or / yields no safe.directory');

// a different checkout is NOT covered
shell_exec("cd $t && git init -q -b production other 2>&1");
$o = (string) shell_exec(releaseGitCmd($repo) . " -C $t/other status 2>&1");
$ok(str_contains($o, 'dubious ownership'), 'safe.directory covers only the named checkout');
// a repository cannot add itself to the list
shell_exec("git -C $t/other config safe.directory '*' 2>&1");
$o = (string) shell_exec(releaseGitCmd($repo) . " -C $t/other status 2>&1");
$ok(str_contains($o, 'dubious ownership'), 'safe.directory written in the repo config is not honoured');

foreach (['functions.php', 'admin/update.php', 'admin/post/update.php', 'includes/update_checks.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    $ok(!str_contains($s, 'releaseGitCmd()'), "$f passes the checkout to releaseGitCmd");
}
$ok(!str_contains((string) file_get_contents($root . '/includes/update_checks.php'), 'git config --system --add safe.directory'), 'update_checks.php no longer advises the (ignored) system safe.directory');
shell_exec('rm -rf ' . escapeshellarg($t));
exit($fails > 0 ? 1 : 0);
