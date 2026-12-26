<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Instant "Run now" - SCRATCH database only: the real RivetCore module and delivery service, the real settings page and handler on php -S.
 * Covers: off by default, admin + CSRF only, needs jobs, the state on the page, no ticket while off, a job queued by a person reaches the waiting agent
 * at once, switching off ends the connection and refuses the ticket, and PHP never answers the agent's request itself.
 */
require __DIR__ . '/support/security_lib.php';

$dir = sys_get_temp_dir() . '/iri_' . bin2hex(random_bytes(4));
mkdir($dir, 0750);
if (!defined('EA_INSTANT_DIR')) { define('EA_INSTANT_DIR', $dir); }   // this process only: the php -S server below stays "not set up", like a fresh server

require_once "$root/includes/rmm_bootstrap.php";
require_once "$root/includes/database_version.php";

use RivetCore\Rmm\Authz\RmmPrincipal;

foreach (['endpoint_agent_jobs', 'endpoint_agent_devices', 'endpoint_agent_enrollment_tokens', 'assets', 'clients', 'users', 'user_roles', 'user_client_permissions', 'user_role_permissions', 'modules'] as $t) { $q("DELETE FROM $t"); }
$q("UPDATE settings SET config_current_database_version = '" . LATEST_DATABASE_VERSION . "', config_module_enable_rmm = 1 WHERE company_id = 1");
$q("INSERT INTO modules SET module_id = 61, module_name = 'module_rmm', module_description = 'x'");
$q("INSERT INTO modules SET module_id = 62, module_name = 'module_assets', module_description = 'x'");
$q("INSERT INTO user_roles SET role_id = 91, role_name = 'Admin', role_is_admin = 1, role_type = 1");
$q("INSERT INTO user_roles SET role_id = 92, role_name = 'Tech', role_is_admin = 0, role_type = 1");
$q("INSERT INTO user_role_permissions SET user_role_id = 92, module_id = 61, user_role_permission_level = 3");
foreach ([951 => 91, 952 => 92] as $id => $role) {
    $q("INSERT INTO users SET user_id = $id, user_name = 'U$id', user_email = 'u$id@example.test', user_password = 'x', user_type = 1, user_status = 1, user_role_id = $role");
    $q("INSERT INTO user_settings SET user_id = $id ON DUPLICATE KEY UPDATE user_id = user_id");
}
$q("INSERT INTO clients SET client_id = 9801, client_name = 'Dept A', client_created_at = NOW()");
$q("UPDATE endpoint_agent_settings SET enabled = 1, features_json = NULL, service_url = 'https://rmm.example.test'");

$rmm = rivetRmmModule($db);
$rmm->settings()->generateSigningKey();
$rmm->settings()->refresh();
$admin = new RmmPrincipal(951, 'U951');
$tok = $rmm->technician()->createToken($admin, 9801, 0, 'stable', 24, 5, 'instant');
$en = $rmm->enrollment()->enroll(['enrollment_token' => (string) ($tok->data['token'] ?? ''), 'device' => ['install_id' => \RivetCore\Rmm\Job\JobService::uuid(), 'machine_guid' => bin2hex(random_bytes(8)), 'hostname' => 'PC-INSTANT', 'os' => 'windows',
    'os_version' => 'Windows 11 23H2', 'arch' => 'amd64', 'serial' => 'SER-INSTANT', 'manufacturer' => 'Dell', 'model' => 'Latitude', 'mac_addresses' => [], 'agent_version' => '1.0.0']], '127.0.0.1');
$dev = (int) ($en['device_id'] ?? 0);
$ok($dev > 0, 'a device is enrolled');

$sdir = sys_get_temp_dir() . '/iri_sess_' . bin2hex(random_bytes(3));
mkdir($sdir, 0700);
$hub = proc_open([PHP_BINARY, "$root/vendor/rivet/rivet-core/scripts/rmm-instant-hub.php", "--dir=$dir", '--max-connections=10'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']], $pipes);
register_shutdown_function(function () use ($hub, $dir, $sdir) {
    if ($hub) { proc_terminate($hub, 15); proc_close($hub); }
    foreach (array_merge(glob("$dir/*") ?: [], glob("$sdir/*") ?: []) as $f) { @unlink($f); }
    @rmdir($dir); @rmdir($sdir);
});
for ($i = 0; $i < 100 && !(glob("$dir/status-*.json") && is_file("$dir/key")); $i++) { usleep(50000); }

$base = sec_start_server($sdir);
$csrf = 'csrftok12345678';
$sess = fn (int $uid) => sec_forge_session($sdir, ['logged' => true, 'user_id' => $uid, 'csrf_token' => $csrf, 'sec_created' => time(), 'sec_last' => time()]);
$sAdmin = $sess(951); $sTech = $sess(952);
$save = function (string $sid, bool $on, bool $withCsrf = true) use ($base, $csrf): void {
    sec_web($base, 'POST', '/admin/post.php', $sid, ['save_instant_delivery' => 1] + ($on ? ['feature_instant_jobs' => 1] : []) + ($withCsrf ? ['csrf_token' => $csrf] : []), [], ['Referer: ' . $base . '/admin/settings_endpoint_agent.php']);
};
$isOn = function () use ($rmm): bool { $rmm->settings()->refresh(); return !empty($rmm->settings()->features()['instant_jobs']); };
$card = function () use ($base, $sAdmin): string {
    [, $b] = sec_web($base, 'GET', '/admin/settings_endpoint_agent.php', $sAdmin);
    return preg_match('#<div class="card mb-3" id="instant-run">.*?</details>#s', $b, $m) === 1 ? $m[0] : '';
};
/** The agent's waiting request, straight to the service's socket (nginx is not part of this test). */
$open = function (string $ticket) use ($dir) {
    $s = stream_socket_client("unix://$dir/agents.sock", $no, $why, 2);
    fwrite($s, "GET /api/v1/agent_instant?hold=30 HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer $ticket\r\n\r\n");
    stream_set_timeout($s, 5);
    return $s;
};
$answer = static function ($s): string { $r = (string) stream_get_contents($s); fclose($s); return $r; };

// ---------------------------------------------------------------- off (the default)
$ok(!$isOn(), 'the switch is off by default');
$ok($rmm->instantDelivery()->health()['state'] === 'off' && $rmm->instantDelivery()->offer($dev, 300) === null, 'off: no ticket is handed out');
$html = $card();
$ok($html !== '' && str_contains($html, '>Off<') && !preg_match('/id="ea_sw_instant"[^>]*checked/', $html), 'the settings card shows Off, unticked');
$save($sTech, true);
$ok(!$isOn(), 'a technician cannot switch it on');
$save($sAdmin, true, false);
$ok(!$isOn(), 'no CSRF token, nothing saved');
[$c, $b] = sec_web($base, 'GET', '/api/v1/agent_instant', $sAdmin, [], [], ['Authorization: Bearer not-a-token']);
$ok($c === 404 && (json_decode($b, true)['error'] ?? '') === 'Not found', "PHP never serves the agent's request: 404, not a token refusal ($c)");

// ---------------------------------------------------------------- on
$save($sAdmin, true);
$ok($isOn(), 'the administrator switches it on');
$ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'Endpoint Agent' AND log_action = 'Instant Run Now Enabled'") === 1, 'the change is in the activity log');
$html = $card();
$ok(str_contains($html, '>Not reachable<') && str_contains($html, 'not been set up'), 'a server without the service shows Not reachable');
$ok(!preg_match('#sudo\s+(?!/usr/local/lib/rivetit/)#', strip_tags($html)), 'every root command on the card runs the root-owned copy');
$ok(rivetRmmInstantState($rmm->instantDelivery()->health(), true)['label'] === 'On', 'with the service running the state is On');
$offer = $rmm->instantDelivery()->offer($dev, 300);
$ok(is_array($offer) && $offer['ticket'] !== '', 'a check-in hands out a ticket');
$ticket = (string) ($offer['ticket'] ?? '');

$waiting = $open($ticket);
usleep(300000);
$row = $rmm->devices()->find($dev);
$job = $rmm->jobs()->create($row, 'powershell', 'Get-Date', [], 60, false, 951);
$ok(!empty($job['ok']), 'a person queues a script (' . ($job['error'] ?? 'ok') . ')');
$got = $answer($waiting);
$ok(str_contains($got, '200 OK') && str_contains($got, '"check_jobs":true') && !str_contains($got, 'Get-Date') && !str_contains($got, (string) ($job['job_id'] ?? '-')), 'the waiting agent is told to check at once, with no job id or script');

// ---------------------------------------------------------------- off again
$waiting = $open($ticket);
usleep(300000);
$save($sAdmin, false);
$ok(!$isOn(), 'the administrator switches it off');
rivetRmmInstantSync($rmm, $db);   // what the handler does on a server where the service is set up
$got = $answer($waiting);
$ok(str_contains($got, '200 OK'), 'switched off: the held request is ended');
$ok(str_contains($answer($open($ticket)), '401 '), 'switched off: the ticket handed out before is refused');
$ok($rmm->instantDelivery()->offer($dev, 300) === null, 'switched off: no new ticket');

// ---------------------------------------------------------------- it needs jobs
$features = $rmm->settings()->features();
$features['jobs'] = false;
$rmm->admin()->saveSettings($admin, ['features_json' => $features]);
$save($sAdmin, true);
$ok(!$isOn(), 'with jobs switched off it cannot be switched on');
$q("UPDATE endpoint_agent_settings SET features_json = NULL");
