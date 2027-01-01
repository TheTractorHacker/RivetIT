<?php
// Instant "Run now": when the service counts as set up, what the settings card says, and that the root-side validator accepts proxy_pass only as the one exact block.
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/rmm_instant.php';
use ITFlow\Ops\NginxConf;
use ITFlow\Ops\WebRoutes;

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/instant-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

// ---- set up for THIS folder only
$rec = "$tmp/instant.conf";
$ok(rivetRmmInstantDir($root, $rec) === null, 'no record: not set up');
file_put_contents($rec, "app_dir=$root\n");
$ok(rivetRmmInstantDir($root, $rec) === '/run/rivetit-instant', 'the record names this folder');
file_put_contents($rec, "app_dir=$tmp\n");
$ok(rivetRmmInstantDir($root, $rec) === null, 'the record names another folder: not set up');
file_put_contents($rec, "app_dir=/nonexistent\n");
$ok(rivetRmmInstantDir($root, $rec) === null, 'the record names a folder that is gone');

// ---- the route
$template = (string) file_get_contents("$root/" . WebRoutes::TEMPLATE_PATH);
file_put_contents("$tmp/routes", $template);
$ok(rivetRmmInstantRouteApplied("$tmp/routes"), 'the shipped routes file has the location');
file_put_contents("$tmp/old", "location / { }\n# location = /api/v1/agent_instant {\n");
$ok(!rivetRmmInstantRouteApplied("$tmp/old"), 'an older routes file does not (a comment is not a location)');
$ok(rivetRmmInstantRouteApplied("$tmp/none"), 'no managed routes file: nothing to judge');

$keys = array_values(array_filter(array_map(static fn ($n) => NginxConf::locationKey($n), NginxConf::locations(NginxConf::parse($template)))));
$ok($keys === WebRoutes::keys(), 'the route registry and the template agree, in order');

// ---- on, off, not reachable
$h = static fn (string $s, int $n = 0): array => ['state' => $s, 'summary' => '', 'detail' => 'why', 'connected' => $n, 'limit' => 0, 'capable' => 0];
foreach (['off' => 'Off', 'not_set_up' => 'Not reachable', 'not_running' => 'Not reachable', 'not_reachable' => 'Not reachable', 'waiting' => 'On', 'working' => 'On', 'full' => 'On'] as $state => $label) {
    $ok(rivetRmmInstantState($h($state), true)['label'] === $label, "state $state shows $label");
}
$ok(rivetRmmInstantState($h('waiting'), false)['label'] === 'Not reachable', 'route missing and no agent yet: not reachable');
$ok(rivetRmmInstantState($h('working', 3), false)['label'] === 'On', 'connected agents prove the route, whatever the installed file says');
$ok(rivetRmmInstantState($h('not_running'), false)['detail'] === 'why', 'service stopped: that is what the card says, not the route');
$ok(rivetRmmInstantState($h('off'), false)['label'] === 'Off', 'off stays off without the route');

// ---- the root-side validator
$sh = (string) file_get_contents("$root/deploy/apply-web-routes.sh");
$ok(preg_match("/^read -r -d '' PY_VALIDATOR <<'PYEOF' \\|\\| true\n(.*?)^PYEOF$/ms", $sh, $m) === 1, 'the validator is found');
file_put_contents("$tmp/v.py", $m[1] ?? '');
file_put_contents("$tmp/keys", implode("\n", WebRoutes::keys()) . "\n");
$verdict = static function (string $routes) use ($tmp): int {
    file_put_contents("$tmp/candidate", $routes);
    exec('python3 -I ' . escapeshellarg("$tmp/v.py") . ' routes ' . escapeshellarg("$tmp/candidate") . ' ' . escapeshellarg("$tmp/keys") . ' 2>&1', $out, $rc);
    return $rc;
};
$ok($verdict($template) === 0, 'the shipped routes file is accepted');
$sock = 'proxy_pass http://unix:/run/rivetit-instant/agents.sock;';
$mutations = [
    'another target' => [$sock, 'proxy_pass http://127.0.0.1:9000;'],
    'another socket' => [$sock, 'proxy_pass http://unix:/run/mysqld/mysqld.sock;'],
    'a variable target' => [$sock, 'proxy_pass $arg_to;'],
    'a path on the target' => [$sock, 'proxy_pass http://unix:/run/rivetit-instant/agents.sock:/x;'],
    'an extra directive' => [$sock, "$sock\n    access_log /etc/cron.d/x;"],
    'a nested location' => [$sock, "$sock\n    location /x { return 404; }"],
    'the request body passed on' => ['proxy_pass_request_body off;', 'proxy_pass_request_body on;'],
    'a prefix match instead of exact' => ['location = /api/v1/agent_instant {', 'location /api/v1/agent_instant {'],
    'proxy_pass in another location' => ['location /api/v1/ {', "location /api/v1/ {\n    $sock"],
];
foreach ($mutations as $label => [$from, $to]) {
    $bad = str_replace($from, $to, $template);
    $ok($bad !== $template && $verdict($bad) !== 0, "refused: $label");
}

// ---- nothing applies it by itself
$auto = (string) file_get_contents("$root/deploy/auto-refresh-tooling.sh");
$ok(!str_contains($auto, 'apply-web-routes') && !str_contains($auto, 'install-instant-delivery'), 'the automatic tool refresh neither applies routes nor sets the service up');
$installer = (string) file_get_contents("$root/deploy/install-instant-delivery.sh");
$ok(!preg_match('/^\s*[^#\n]*(systemctl (re)?(load|start)[^\n]*nginx"?\s*$|nginx -s )/m', str_replace('gpasswd -a ${NGINX_USER} ${WEB_GROUP} && systemctl restart nginx', '', $installer)), 'the service installer does not touch nginx');

array_map('unlink', glob("$tmp/*") ?: []);
rmdir($tmp);
exit($fails === 0 ? 0 : 1);
