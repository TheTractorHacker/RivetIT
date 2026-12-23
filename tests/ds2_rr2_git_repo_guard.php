<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-RR2: git run as the checkout's owner must not execute code planted in a web-writable .git. Real git, real temp repos.
 * Plain git runs core.sshCommand / remote.*.uploadpack / filter smudge: those are the controls. releaseGitRepoGuard() (PHP) and
 * git_repo_guard (deploy/update.sh, the real function text) must refuse such a repo, and refuse a group/other-writable or foreign .git.
 *   php tests/ds2_rr2_git_repo_guard.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
define('APP_UPDATE_REMOTE', 'origin');
require $root . '/includes/release_channel.php';
$sh = fn (string $c) => (string) shell_exec($c . ' 2>&1');
$t = sys_get_temp_dir() . '/ds2_rr2_' . bin2hex(random_bytes(4));
mkdir($t);
$mk = function (string $name) use ($t, $sh): string {
    $r = "$t/$name";
    $sh("cd $t && git init -q -b production $name && cd $name && git config user.email a@b.c && git config user.name t && echo a > f && git add f && git commit -qm one");
    $sh("git init -q --bare $t/$name-up.git && git -C $r remote add origin $t/$name-up.git && git -C $r push -q origin production");
    chmod("$r/.git", 0755); chmod("$r/.git/config", 0644);
    return $r;
};
$mark = "$t/MARK";
$set = fn (string $r, string $k, string $v) => $sh('git -C ' . escapeshellarg($r) . ' config ' . escapeshellarg($k) . ' ' . escapeshellarg($v));

$clean = $mk('clean');
$ok(releaseGitRepoGuard($clean) === null, 'a clean, owner-only repository passes the guard');
$ok(str_contains(releaseGitCmd(), 'GIT_CONFIG_GLOBAL=/dev/null') && str_contains(releaseGitCmd(), 'GIT_CONFIG_NOSYSTEM=1'), 'git runs without system/global config');
foreach (['core.sshCommand=ssh', 'credential.helper=', 'protocol.ext.allow=never', 'core.hooksPath=/dev/null', 'core.fsmonitor=false'] as $f) {
    $ok(str_contains(releaseGitCmd(), "-c $f"), "releaseGitCmd() pins $f");
}

// 1. remote.origin.uploadpack: plain git fetch runs it; the guard refuses the repo
$r = $mk('up');
$set($r, 'remote.origin.uploadpack', "sh -c 'touch $mark; exec git-upload-pack \"\$@\"' --");
@unlink($mark); $sh("git -C $r fetch origin");
$ok(is_file($mark), 'control: plain git fetch runs the planted remote.origin.uploadpack');
$g = releaseGitRepoGuard($r);
$ok($g !== null && str_contains($g, 'uploadpack'), 'guard refuses a repo with remote.*.uploadpack: ' . (string) $g);

// 2. filter smudge/clean via info/attributes
$r = $mk('smudge');
$set($r, 'filter.x.smudge', "sh -c 'touch $mark; cat'");
file_put_contents("$r/.git/info/attributes", "f filter=x\n");
@unlink($mark); $sh("cd $r && rm f && git checkout -- f");
$ok(is_file($mark), 'control: plain git checkout runs the planted smudge filter');
$g = releaseGitRepoGuard($r);
$ok($g !== null && str_contains($g, 'filter.x.smudge'), 'guard refuses a repo with filter.*.smudge: ' . (string) $g);

// 3. core.sshCommand with an ssh remote
$r = $mk('ssh');
$set($r, 'remote.origin.url', 'ssh://example.invalid/x.git');
$set($r, 'core.sshCommand', "sh -c 'touch $mark' --");
@unlink($mark); $sh("timeout 10 git -C $r fetch origin");
$ok(is_file($mark), 'control: plain git fetch over ssh runs the planted core.sshCommand');
$g = releaseGitRepoGuard($r);
$ok($g !== null && str_contains($g, 'core.sshcommand'), 'guard refuses core.sshCommand: ' . (string) $g);
@unlink($mark); $sh('timeout 10 ' . releaseGitCmd() . " -C $r fetch origin");
$ok(!is_file($mark), 'even bypassing the guard, releaseGitCmd() pins core.sshCommand');

// 4. include.path, credential.helper, alias, url insteadOf
foreach (['include.path' => '/tmp/x', 'credential.helper' => '!sh -c id', 'alias.st' => '!id', 'url.ext::sh.insteadOf' => 'https://a/'] as $k => $v) {
    $r = $mk('k' . substr(md5($k), 0, 6));
    $set($r, $k, $v);
    $g = releaseGitRepoGuard($r);
    $ok($g !== null, "guard refuses $k");
}

// 5. ownership / permission / symlink
$r = $mk('perm');
chmod("$r/.git/config", 0666);
$g = releaseGitRepoGuard($r); $ok($g !== null && str_contains($g, 'writable by group or others'), 'world-writable .git/config refused');
chmod("$r/.git/config", 0644); chmod("$r/.git", 0775);
// group write counts only when someone else gets it, so what is expected here depends on this account's group
$g = releaseGitRepoGuard($r);
$ok(($g !== null) === releaseGroupWriteShared("$r/.git", filegroup("$r/.git"), fileowner("$r/.git")), 'group-writable .git: refused exactly when another account is in the group');
$ok(releaseGroupWriteShared("$r/.git", 2147480000, fileowner("$r/.git")) === true, 'a group that cannot be looked up counts');
chmod("$r/.git", 0777);
$g = releaseGitRepoGuard($r); $ok($g !== null && str_contains($g, 'writable by group or others'), 'world-writable .git refused');
// no waiver exists any more: the old environment override is ignored, and the refusal names the exact fix
putenv('RIVETIT_GIT_ALLOW_SHARED_REPO=1');
$g = releaseGitRepoGuard($r);
$ok($g !== null && str_contains($g, 'docs/DEPLOYMENT.md') && !preg_match('/chown|chmod/', $g), 'RIVETIT_GIT_ALLOW_SHARED_REPO no longer waives anything; the message points to the documentation, never to chown or chmod: ' . (string) $g);
putenv('RIVETIT_GIT_ALLOW_SHARED_REPO');
$ok(!str_contains((string) file_get_contents("$root/includes/release_channel.php") . (string) file_get_contents("$root/deploy/update.sh"), 'ALLOW_SHARED_REPO=1 waives') && strpos((string) file_get_contents("$root/deploy/update.sh"), 'RIVETIT_GIT_ALLOW_SHARED_REPO') === false, 'no waiver variable is left in update.sh');
$r = $mk('lnk'); rename("$r/.git/config", "$r/.git/config.real"); symlink("$r/.git/config.real", "$r/.git/config");
$g = releaseGitRepoGuard($r); $ok($g !== null && str_contains($g, 'symlink'), 'symlinked .git/config refused');

// install-trusted-tooling.sh only reports the git guard; --fix-git-perms was removed (real script, temp app tree)
$app = "$t/appfix"; mkdir("$app"); mkdir("$app/scripts"); file_put_contents("$app/scripts/update_cli.php", '<?php');
mkdir("$app/deploy"); $sh("cp -r $root/deploy/. $app/deploy/");
$sh("git init -q $app && chmod -R g+w $app/.git && chmod o+w $app/.git/config");
$run = fn (string $fl) => $sh("cd $app/deploy && RIVETIT_TRUST_TEST_NONROOT=1 bash ./install-trusted-tooling.sh --dest=$t/dest $fl");
$o = $run('');
$ok(str_contains($o, 'docs/DEPLOYMENT.md') && !preg_match('/chown|chmod|git status|--fix-git-perms/', $o) && (fileperms("$app/.git/config") & 0022) === 0022, 'a writable .git: points to the documentation and changes nothing');
$o = $run('--fix-git-perms');
$ok(str_contains($o, 'no longer changes anything') && (fileperms("$app/.git/config") & 0020) !== 0, 'the removed flag changes nothing and says where to look');
$sh("chmod -R go-w $app/.git"); $o = $run('');
$ok(str_contains($o, 'not writable by any other account'), 'a protected .git is reported as fine');
// 6. the update path refuses before any git fetch/pull and before composer
$r = $mk('apply'); $set($r, 'remote.origin.uploadpack', "sh -c 'touch $mark' --");
@unlink($mark); $composer = false;
$res = releaseApplyUpdate($r, 'production', false, function () use (&$composer) { $composer = true; return ['ok' => true, 'message' => '']; });
$ok($res['ok'] === false && str_contains($res['message'], 'Update refused') && !is_file($mark) && $composer === false, 'releaseApplyUpdate refuses: no fetch, no pull, no composer');

// 7. update.sh: the real git_repo_guard function (extracted verbatim) with real repos
$src = (string) file_get_contents("$root/deploy/update.sh");
$a = strpos($src, 'GIT_FORBIDDEN_KEYS_RE='); $b = strpos($src, 'run_git_pull() {');
file_put_contents("$t/guard.sh", "die() { echo \"DIE: \$*\"; exit 1; }\nrivetit_group_write_shared() { cat; }\n" . substr($src, $a, $b - $a));
$me = trim($sh('id -un'));
$gs = fn (string $repo, string $env = '') => trim($sh("$env bash -c 'source $t/guard.sh; git_repo_guard " . escapeshellarg($repo) . " $me; echo RC=\$?'"));
$o = $gs($clean); $ok(str_contains($o, "RC=0") && !str_contains($o, "DIE"), "update.sh guard passes a clean repo: $o");
$r = $mk('shup'); $set($r, 'remote.origin.uploadpack', 'x'); $o = $gs($r); $ok(str_contains($o, 'DIE') && str_contains($o, 'uploadpack'), 'update.sh guard refuses remote.*.uploadpack');
$r = $mk('shsm'); $set($r, 'filter.x.smudge', 'x'); $o = $gs($r); $ok(str_contains($o, 'DIE') && str_contains($o, 'smudge'), 'update.sh guard refuses filter smudge');
$r = $mk('shss'); $set($r, 'core.sshCommand', 'x'); $o = $gs($r); $ok(str_contains($o, 'DIE') && str_contains($o, 'sshcommand'), 'update.sh guard refuses core.sshCommand');
$r = $mk('shpm'); chmod("$r/.git", 0775); $o = $gs($r); $ok(str_contains($o, 'DIE') && str_contains($o, 'writable by group'), 'update.sh guard refuses a group-writable .git');
$o = (string) $sh("bash -c 'source $t/guard.sh; git_repo_guard " . escapeshellarg($clean) . " root; echo RC=\$?'"); $ok(str_contains($o, 'DIE') && str_contains($o, 'owned by'), 'update.sh guard refuses a .git not owned by the update owner');
$ok(str_contains($src, 'git_repo_guard "${APP_DIR}" "${OWNER}"') && str_contains($src, 'GIT_CONFIG_GLOBAL=/dev/null'), 'run_git_pull calls the guard and pins the environment');
$cli = (string) file_get_contents("$root/scripts/update_cli.php");
$ok(str_contains($cli, "putenv('GIT_CONFIG_NOSYSTEM=1')") && str_contains($cli, "core.sshCommand"), 'update_cli.php pins the git environment');

$sh('rm -rf ' . escapeshellarg($t));
echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
