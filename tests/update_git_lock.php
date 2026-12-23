<?php
// Update App and git's lock: what a failure says, one update at a time, and when a leftover index.lock may be removed. No database.
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../includes/branding.php';
require_once __DIR__ . '/../includes/release_channel.php';

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$dir = sys_get_temp_dir() . '/gl-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
exec('git init -q ' . escapeshellarg($dir));
$lock = "$dir/.git/index.lock";
$empty = sys_get_temp_dir() . '/proc-' . bin2hex(random_bytes(4));   // a stand-in for /proc
mkdir("$empty/1", 0700, true); file_put_contents("$empty/1/comm", "php-fpm\n");

$ok(str_contains(releaseGitCmd($dir), 'GIT_OPTIONAL_LOCKS=0'), 'git run by the app takes no optional locks');
$said = releaseGitErrorText(['From https://example.test/repo', ' * branch beta -> FETCH_HEAD', "fatal: Unable to create '/x/.git/index.lock': File exists.", 'Another git process seems to be running.']);
$ok(str_starts_with($said, 'fatal: Unable to create') && !str_contains($said, 'FETCH_HEAD'), 'a failure shows the error, not the download report');
$ok(releaseGitErrorText(['one', 'two', 'three', 'four']) === 'two three four', 'with no error line, the last lines');

$ok(releaseIndexLock($dir, $empty) === null, 'no lock, nothing to say');
file_put_contents($lock, '');
$ok(releaseIndexLock($dir, $empty)['removable'] === false && !releaseRemoveIndexLock($dir, $empty) && is_file($lock), 'a fresh lock is left alone');
touch($lock, time() - 420);
$ok(releaseIndexLock($dir, $empty)['removable'] === false, 'seven minutes is not old enough');
touch($lock, time() - 3600);
file_put_contents("$empty/1/comm", "git\n");
$ok(releaseIndexLock($dir, $empty)['removable'] === false, 'an old lock stays while a git process runs');
$ok(releaseIndexLock($dir, "$empty/nothing")['removable'] === false, 'and when processes cannot be seen');
file_put_contents("$empty/1/comm", "php-fpm\n");
file_put_contents($lock, 'something'); touch($lock, time() - 3600);
$ok(releaseIndexLock($dir, $empty)['removable'] === false, 'a lock with content is not the leftover kind');
unlink($lock); symlink('/etc/hostname', $lock);
$ok(!releaseRemoveIndexLock($dir, $empty) && is_link($lock), 'a link is never removed');
unlink($lock); file_put_contents($lock, ''); touch($lock, time() - 3600);
$ok(releaseRemoveIndexLock($dir, $empty) && !file_exists($lock), 'an old empty lock with no git running is removed');

$held = fopen("$dir/.git/rivetit-update.lock", 'c'); flock($held, LOCK_EX);
$ran = false;
$r = releaseApplyUpdate($dir, 'beta', false, function () use (&$ran) { $ran = true; return ['ok' => true, 'message' => '']; });
$ok($r['ok'] === false && str_contains($r['message'], 'already running') && !$ran, 'a second update does nothing while one runs');
fclose($held);
shell_exec('rm -rf ' . escapeshellarg($dir) . ' ' . escapeshellarg($empty));
exit($fails === 0 ? 0 : 1);
