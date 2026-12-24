<?php
declare(strict_types=1);
// Update App on a server too slow for git, a download that fails, files rewritten under vendor/, and device lists above 500.
// A stand-in "git" early in PATH delays one command at a time. Temporary repositories only, no database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/support/test_bootstrap.php';
define('UPDATE_CHECK_GIT_SECONDS', 1);
define('UPDATE_FETCH_SECONDS', 1);
require_once __DIR__ . '/../includes/branding.php';
require_once __DIR__ . '/../includes/release_channel.php';
require_once __DIR__ . '/../includes/update_checks.php';
require_once __DIR__ . '/../includes/rmm_bootstrap.php';
umask(022);   // the update refuses a .git that others can write
$fail = 0;
$ok = function (bool $c, string $n, string $got = '') use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $n . (!$c && $got !== '' ? "  [$got]" : '') . "\n"; $fail += $c ? 0 : 1; };

$root = sys_get_temp_dir() . '/gitslow_' . bin2hex(random_bytes(4));
mkdir($root . '/bin', 0700, true);
$real = trim((string) shell_exec('command -v git'));
$mode = $root . '/mode';
file_put_contents($root . '/bin/git', "#!/bin/sh\nslow=\$(cat " . escapeshellarg($mode) . " 2>/dev/null)\nfor a in \"\$@\"; do [ -n \"\$slow\" ] && [ \"\$a\" = \"\$slow\" ] && exec sleep 5; done\nexec " . escapeshellarg($real) . " \"\$@\"\n");
chmod($root . '/bin/git', 0700);
$git = static function (string $dir, string $args) use ($real): void {
    exec(escapeshellarg($real) . ' -C ' . escapeshellarg($dir) . ' -c user.name=t -c user.email=t@example.test ' . $args . ' 2>&1', $o, $rc);
    if ($rc !== 0) { fwrite(STDERR, "test setup: git $args failed: " . implode(' ', $o) . "\n"); exit(2); }
};
$server = $root . '/server'; mkdir($server);
$git($server, 'init -q');
$git($server, 'checkout -q -b production');
file_put_contents($server . '/a.txt', "one\n");
$git($server, 'add a.txt'); $git($server, 'commit -qm one');
$app = $root . '/app';
$git($root, 'clone -q ' . escapeshellarg($server) . ' ' . escapeshellarg($app));
file_put_contents($server . '/a.txt', "two\n");
$git($server, 'commit -qam two');
putenv('PATH=' . $root . '/bin:' . getenv('PATH'));
$slow = static function (string $what) use ($mode): void { file_put_contents($mode, $what); };
$head = static fn (): string => trim((string) shell_exec(escapeshellarg($real) . ' -C ' . escapeshellarg($app) . ' rev-parse HEAD'));
$post = static fn (): array => ['ok' => true, 'message' => ''];
$update = static fn (bool $force): array => releaseApplyUpdate($app, 'production', $force, $post);
$before = $head();
$find = static function (array $checks, string $id): ?array { foreach ($checks as $c) { if ($c['id'] === $id) { return $c; } } return null; };
$plain = static fn (string $m): bool => str_contains($m, 'The server was too slow') && str_contains($m, 'Nothing was changed');

$slow('');
$usual = array_column(array_filter(updateChecks($app), static fn ($x) => $x['status'] === 'fail'), 'id');   // e.g. no vendor/ in this toy repository
foreach (['--version', 'rev-parse', 'status'] as $cmd) {
    $slow($cmd);
    $checks = updateChecks($app);
    $c = $find($checks, 'slow');
    $ok($c !== null && $c['status'] === 'fail' && $plain($c['detail']), "checks: a slow git $cmd is reported as a slow server", (string) json_encode($checks));
    $bad = array_filter($checks, static fn ($x) => $x['status'] === 'fail' && $x['id'] !== 'slow' && !in_array($x['id'], $usual, true));
    $ok($bad === [], "checks: and nothing else is blamed for it ($cmd)", (string) json_encode(array_values($bad)));
}
$slow('');
$ok($find(updateChecks($app), 'slow') === null, 'checks: no slow line on a normal server');

$slow('config');
$r = $update(false);
$ok(!$r['ok'] && $plain($r['message']) && !str_contains($r['message'], 'could not read') && substr_count($r['message'], 'Nothing was changed') === 1, 'a slow repository check is not called an unreadable one', $r['message']);
foreach ([false, true] as $force) {
    $slow('fetch');
    $r = $update($force);
    $label = $force ? 'force update' : 'update';
    $ok(!$r['ok'] && $plain($r['message']) && str_contains($r['message'], 'within 1 seconds'), "$label: a download that hits the limit says so", $r['message']);
    $ok($head() === $before, "$label: and changes nothing");
}

// a download that fails must stop there, or a force update resets to the old refs and reports success
$slow('');
$git($app, 'remote set-url origin ' . escapeshellarg($root . '/gone'));
$r = $update(true);
$ok(!$r['ok'] && str_contains($r['message'], 'could not be downloaded') && $head() === $before, 'a force update with an unreachable source is not a success', $r['message']);
$git($app, 'remote set-url origin ' . escapeshellarg($server));

// the file-changing step is local and has no time limit
$slow('pull');
$r = $update(false);
$ok($r['ok'] && $head() !== $before, 'after the download no second trip to the source is needed', $r['message']);
$slow('');

// tracked files under vendor/ and plugins/vendor/ that an install rewrote are put back and named; nothing else is touched
foreach (['vendor/composer', 'plugins/vendor/x'] as $d) { mkdir($server . '/' . $d, 0755, true); }
foreach (['vendor/autoload.php', 'vendor/composer/installed.php', 'vendor/pkg.php', 'plugins/vendor/x/y.php', 'mine.txt'] as $f) { file_put_contents($server . '/' . $f, "released\n"); }
$git($server, 'add -A'); $git($server, 'commit -qm vendor');
$update(false);
foreach (['vendor/autoload.php', 'vendor/composer/installed.php', 'vendor/pkg.php', 'plugins/vendor/x/y.php', 'mine.txt'] as $f) { file_put_contents($app . '/' . $f, "local\n"); }
file_put_contents($server . '/vendor/pkg.php', "newer\n"); $git($server, 'commit -qam newer');
$r = $update(false);
$ok($r['ok'] && file_get_contents($app . '/vendor/pkg.php') === "newer\n", 'a rewritten file under vendor/ does not stop the update', $r['message']);
$restored = $r['restored'] ?? [];
sort($restored);
$ok($restored === ['plugins/vendor/x/y.php', 'vendor/autoload.php', 'vendor/composer/installed.php', 'vendor/pkg.php'], 'and the restored files are named', implode(',', $restored));
$ok(file_get_contents($app . '/mine.txt') === "local\n", 'a change outside vendor/ is left alone');

// more than 500 devices: RivetCore hands out 500 at a time
$read = new class {
    public function listDevices(array $filters, ?array $visible, int $limit, int $offset): array
    {
        $all = [];
        for ($i = 0; $i < 1203; $i++) { $all[] = ['device_id' => $i, 'link_state' => $i === 700 ? 'panel' : 'linked']; }

        return ['items' => array_slice($all, $offset, $limit), 'total' => count($all)];
    }
};
$ok(count(rivetRmmAllDevices($read)) === 1202, 'every device is counted, above 500 too');

$src = (string) file_get_contents(__DIR__ . '/../admin/post/update.php');
$ok(str_contains($src, "'treewrite', 'slow'"), 'the button stops on a slow server');
$done = strpos($src, 'The database already matches the installed version ');
$ok($done !== false && $done < strpos($src, 'Database structure update successful'), 'Update Database with nothing to apply does not claim a successful update');
$ok(str_contains((string) file_get_contents(__DIR__ . '/../admin/settings_endpoint_agent.php'), 'rivetRmmAllDevices($read'), 'the endpoint agent device list reads them all');
$ok(str_contains((string) file_get_contents(__DIR__ . '/../admin/database_updates.php'), '->updates()->releasesChanged()'), 'the database step that switches releases off clears the cached list');

exec('rm -rf ' . escapeshellarg($root));
exit($fail ? 1 : 0);
