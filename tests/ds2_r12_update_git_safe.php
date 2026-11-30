<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R12: every git the update paths run ignores the checkout's own hooks and fsmonitor command (they are writable by whoever
 * shares .git). Real git, temp repository: the planted fsmonitor/hook leave a marker with plain git and must not with releaseGit().
 *   php tests/ds2_r12_update_git_safe.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
define('APP_UPDATE_REMOTE', 'origin');
require $root . '/includes/release_channel.php';

$t = sys_get_temp_dir() . '/ds2_r12_' . bin2hex(random_bytes(4));
mkdir($t);
$sh = fn (string $c) => shell_exec($c . ' 2>&1');
$sh("cd $t && git init -q -b production repo && cd repo && git config user.email a@b.c && git config user.name t && echo a > f && git add f && git commit -qm one");
$repo = "$t/repo";
$mark = "$t/MARK";
file_put_contents("$repo/.git/hooks/reference-transaction", "#!/bin/sh\ntouch $mark\n");
file_put_contents("$repo/.git/hooks/post-checkout", "#!/bin/sh\ntouch $mark\n");
chmod("$repo/.git/hooks/reference-transaction", 0755); chmod("$repo/.git/hooks/post-checkout", 0755);
$fsm = "$t/fsm.sh";
file_put_contents($fsm, "#!/bin/sh\ntouch $mark\nprintf '/\\0'\n");
chmod($fsm, 0755);
$sh("git -C $repo config core.fsmonitor $fsm");

// control: plain git does run them
@unlink($mark);
$sh("git -C $repo status");
$ok(is_file($mark), 'control: plain `git status` runs the planted fsmonitor command');
@unlink($mark);
$sh("git -C $repo checkout -q -b ctl");
$ok(is_file($mark), 'control: plain `git checkout` runs the planted hook');

// releaseGit() (every update-path call goes through it) must not
@unlink($mark);
[$code] = releaseGit($repo, 'status');
$ok($code === 0 && !is_file($mark), 'releaseGit(status) ignores the planted fsmonitor command');
[$code] = releaseGit($repo, 'checkout -q -b safe');
$ok($code === 0 && !is_file($mark), 'releaseGit(checkout) ignores the planted hook');
$cmd = releaseGitCmd();
foreach (['core.hooksPath=/dev/null', 'core.fsmonitor=false', 'protocol.ext.allow=never'] as $f) {
    $ok(str_contains($cmd, $f), "releaseGitCmd() carries $f");
}
// the ext:: transport (runs a command) is refused
$o = (string) shell_exec(releaseGitCmd() . " -C $repo ls-remote " . escapeshellarg("ext::sh -c 'touch $mark'") . ' 2>&1');
$ok(!is_file($mark) && str_contains($o, 'ext'), 'ext:: remote helper is refused');

// no update-path source starts a bare `git ` command line any more
$bare = [];
foreach (['functions.php', 'includes/release_channel.php', 'includes/update_checks.php', 'admin/update.php', 'admin/post/update.php', 'scripts/update_cli.php'] as $f) {
    foreach (preg_split('/\R/', (string) file_get_contents("$root/$f")) as $n => $line) {
        if (preg_match('/^\s*(\/\/|\*|#)/', $line)) { continue; }
        if (preg_match('/(exec|shell_exec)\([^;]*[\'"](timeout \d+ )?git [^\'"]*[\'"]/', $line) && !str_contains($line, 'releaseGitCmd')) { $bare[] = "$f:" . ($n + 1); }
    }
}
$ok($bare === [], 'no update-path exec() runs a bare `git`' . ($bare ? ' (' . implode(', ', $bare) . ')' : ''));
$ok(str_contains((string) file_get_contents("$root/scripts/update_cli.php"), "putenv('GIT_CONFIG_KEY_0=core.hooksPath')"), 'update_cli.php sets GIT_CONFIG_* for every git it starts');
$us = (string) file_get_contents("$root/deploy/update.sh");
$ok(substr_count($us, 'GIT_SAFE_ENV[@]') >= 2 && str_contains($us, 'git "${GIT_SAFE_FLAGS[@]}" -C'), 'update.sh passes the safe git config to update_cli.php and its own git calls');

// the environment form used by update.sh/update_cli.php really overrides the repository config
@unlink($mark);
$env = 'GIT_CONFIG_COUNT=3 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null GIT_CONFIG_KEY_1=core.fsmonitor GIT_CONFIG_VALUE_1=false GIT_CONFIG_KEY_2=protocol.ext.allow GIT_CONFIG_VALUE_2=never';
$sh("$env git -C $repo status");
$sh("$env git -C $repo checkout -q -b envsafe");
$ok(!is_file($mark), 'GIT_CONFIG_* environment overrides the planted fsmonitor and hook');

$sh("rm -rf " . escapeshellarg($t));
exit($fails === 0 ? 0 : 1);
