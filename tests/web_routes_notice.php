<?php
// The web server routes notice gives a command only for the root-owned tools, with flags that reach the script; never one that runs from a download or the web folder.
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../vendor/autoload.php';
use ITFlow\Ops\WebRoutes;

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$root = dirname(__DIR__);
$copy = sys_get_temp_dir() . '/wr-' . bin2hex(random_bytes(4));
mkdir("$copy/deploy/lib", 0700, true); mkdir("$copy/src/Ops", 0700, true);
$ok(WebRoutes::applyCommand($root, 'app.example.test', $copy) === '', 'no root-owned tools: no command at all');
file_put_contents("$copy/src/Ops/WebRoutes.php", '<?php'); file_put_contents("$copy/deploy/lib/common.sh", '');
$ok(WebRoutes::applyCommand($root, 'app.example.test', $copy) === '', 'the routes tool itself has to be in the copy');
file_put_contents("$copy/" . WebRoutes::APPLY_SCRIPT, "#!/bin/sh\nprintf '[%s]' \"\$@\"\n");
chmod("$copy/" . WebRoutes::APPLY_SCRIPT, 0700);
$cmd = WebRoutes::applyCommand($root, 'app.example.test', $copy);
$ok($cmd === "sudo $copy/" . WebRoutes::APPLY_SCRIPT . ' --domain app.example.test', 'the command runs the root-owned copy');
// what a shell hands the script for the two commands the notice gives
foreach ([' --dry-run' => '[--domain][app.example.test][--dry-run]', ' --yes-diff-sha abc123' => '[--domain][app.example.test][--yes-diff-sha][abc123]'] as $flags => $want) {
    $ok(shell_exec('sh -c ' . escapeshellarg(substr($cmd, strlen('sudo ')) . $flags)) === $want, "the flags reach the script:$flags");
}
$ok(!str_contains(WebRoutes::applyCommand($root, 'a b;rm -rf /', $copy), ';rm'), 'an odd domain is not put into the command');
// a block of a switched-off feature does not make the installed file count as old
$tpl = file_get_contents("$root/" . WebRoutes::TEMPLATE_PATH);
$without = WebRoutes::withoutOptional($tpl, []);
$ok($without !== $tpl && !str_contains($without, 'agent_instant') && str_contains($without, "# api/v1/.htaccess"), 'the instant block is left out while its switch is off');
$ok(WebRoutes::withoutOptional($tpl, ['instant_on' => true]) === $tpl, 'and kept while it is on');
foreach ([[$without, [], 'current'], [$without, ['instant_on' => true], 'outdated'], [$tpl, [], 'current'], [$tpl, ['instant_on' => true], 'current'], [$without . "# old\n", [], 'outdated']] as $i => [$installed, $ctx, $want]) {
    file_put_contents("$copy/installed.conf", $installed);
    $check = new \ITFlow\Ops\WebRouteCheck($root, 'app.example.test', $ctx, 'https', null, "$copy/installed.conf");
    $ok($check->fileState() === $want, "installed file case $i: $want");
}
shell_exec('rm -rf ' . escapeshellarg($copy));
exit($fails === 0 ? 0 : 1);
