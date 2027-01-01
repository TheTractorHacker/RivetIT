<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * Review IR39: the Server page's root commands must name the root-owned tooling copy (they refuse to run from the web folder), and offer the
 * host step that installs it. Real ServerStatus::rootTasks(); the mysqli is never touched.
 *   php tests/ds3_ir39_server_tasks_paths.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
require_once $root . '/src/Ops/ServerStatus.php';
$class = \ITFlow\Ops\ServerStatus::class;
$app = sys_get_temp_dir();
$svc = (new ReflectionClass($class))->newInstanceWithoutConstructor();
(new ReflectionProperty($class, 'appRoot'))->setValue($svc, $app);
(new ReflectionProperty($class, 'cronConfigDir'))->setValue($svc, '/nonexistent');
(new ReflectionProperty($class, 'cronHelper'))->setValue($svc, '/nonexistent');
(new ReflectionProperty($class, 'webRoutes'))->setValue($svc, null);
$tasks = $svc->rootTasks();
$cmds = implode("\n", array_column($tasks, 'command'));
$tool = '/usr/local/lib/rivetit/deploy';
foreach (['backup.sh', 'update.sh', 'harden.sh', 'restore.sh'] as $s) {
    $ok(str_contains($cmds, "sudo bash $tool/$s"), "$s is run from the root-owned copy");
    $ok(!str_contains($cmds, "$app/deploy/$s"), "$s is not run from the app folder");
}
$first = $tasks[0] ?? [];
$ok(str_contains((string) ($first['command'] ?? ''), 'install-trusted-tooling.sh --web-user=') && str_contains((string) $first['command'], '--repoint-units'), 'first task is the host step that installs the copy and records the web user');
$ok(str_contains((string) ($first['why'] ?? ''), '--refresh-tooling --trust-commit'), 'the host step explains how to refresh the copy from a verified commit');
$ok(($tasks[0]['caution'] ?? '') !== '', 'the host step warns to review the tree first');
foreach ([$root . '/admin/update.php'] as $f) {
    $ok(preg_match('/trustedToolingCommands\([^\n]*posix_getpwuid\(posix_geteuid\(\)\)/', (string) file_get_contents($f)) === 1, 'Update page host step passes the account the app runs as');
}
$ok(!str_contains($cmds, "sudo bash $app/") && !str_contains((string) $first['command'], "$app/deploy/"), 'the host step runs nothing from the app folder');
$copy = sys_get_temp_dir() . '/tool_' . bin2hex(random_bytes(4)); mkdir($copy); touch("$copy/update.sh");
$ok(str_contains(trustedToolingCommands('www-data', $app, $copy), 'git clone'), 'an older copy that cannot fetch from the app folder is replaced by a fresh download');
mkdir("$copy/lib"); file_put_contents("$copy/lib/common.sh", "upload=(\"--upload-pack=runuser -u x -- git-upload-pack\")\n");
$ok(str_starts_with(trustedToolingCommands('www-data', $app, $copy), "$copy/update.sh --app-dir=") && str_contains(trustedToolingCommands('www-data', $app, $copy), '--trust-commit=<commit id from the release page>'), 'with a root-owned copy, the copy refreshes itself');
unlink("$copy/update.sh"); unlink("$copy/lib/common.sh"); rmdir("$copy/lib"); rmdir($copy);
$ok(str_contains(trustedToolingCommands('www-data', $app, '/nonexistent'), 'git clone') && str_contains(trustedToolingCommands('www-data', $app, '/nonexistent'), '--web-user='), 'without one, a fresh download made by root');
// the web server routes task has a command only with the root-owned tools; without them it is left out, never an empty box
require_once $root . '/vendor/autoload.php';
$check = (new ReflectionClass(\ITFlow\Ops\WebRouteCheck::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(\ITFlow\Ops\WebRouteCheck::class, 'appRoot'))->setValue($check, $root);
(new ReflectionProperty(\ITFlow\Ops\WebRouteCheck::class, 'host'))->setValue($check, 'app.example.test');
(new ReflectionProperty($class, 'webRoutes'))->setValue($svc, $check);
$tasks = $svc->rootTasks();
$ok(!in_array('', array_column($tasks, 'command'), true), 'no task has an empty command');
$routes = array_values(array_filter($tasks, static fn (array $t): bool => $t['title'] === 'Bring the web server routes up to date'));
if ($check->command() === '') {
    $ok($routes === [] && str_contains($tasks[0]['why'], 'Install it first to bring the web server routes up to date'), 'without the tools the routes task is left out and the install task says so');
} else {
    $ok(count($routes) === 1 && $routes[0]['command'] === $check->command(), 'with the tools the routes task gives the command');
}
exit($fails > 0 ? 1 : 0);
