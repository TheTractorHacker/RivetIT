<?php
/*
 * One computer's agent update (ring selector and "Update this computer"): real RivetCore, real check-in and web handlers, SCRATCH database
 * (tests/endpoint_agent_lib.php). A release published to the pilot ring only reaches no stable computer; the push reaches exactly one;
 * 0.10.0 is newer than 0.9.8; an older version is never sent; only an administrator may change the ring or push.
 */
require_once __DIR__ . '/support/test_bootstrap.php';
require __DIR__ . '/endpoint_agent_lib.php';
require_once __DIR__ . '/support/rmm_ui_seed.php';
require_once "$root/includes/rmm_bootstrap.php";
require_once "$root/includes/rmm_ui_render.php";

use RivetCore\Rmm\Authz\RmmPrincipal;

ea_reset();
ea_seed_users();
$q("INSERT INTO user_role_permissions SET user_role_id=2, module_id=6, user_role_permission_level=2");   // the technician may open and edit assets
$rmm = rivetRmmModule($db);
$admin = new RmmPrincipal(1, 'admin');
$rmm->admin()->enable($admin);
$features = $rmm->settings()->features();
$features['updates'] = true;
$r = $rmm->admin()->saveSettings($admin, ['features_json' => $features, 'service_url' => 'https://rmm.example.test']);
$ok($r->ok, 'module on, updates on, https service URL (' . $r->message . ')');

$sdir = sys_get_temp_dir() . '/one_sess_' . bin2hex(random_bytes(3));
mkdir($sdir, 0700);
register_shutdown_function(static function () use ($sdir) { foreach (glob("$sdir/*") ?: [] as $f) { @unlink($f); } @rmdir($sdir); });
$EA = ea_start_server([], ["session.save_path=$sdir"]);
$base = "http://127.0.0.1:{$EA['port']}";

// ---------------------------------------------------------------- computers, all on 0.9.8 and in the stable ring
$tok = (string) $rmm->technician()->createToken($admin, 1, 0, 'stable', 24, 20, 'one')->data['token'];
$dev = $cred = $asset = [];
foreach (['WIN-A' => ['windows', 'amd64'], 'WIN-B' => ['windows', 'amd64'], 'WIN-ARM' => ['windows', 'arm64'], 'LNX-A' => ['linux', 'amd64']] as $name => [$os, $arch]) {
    $q("INSERT INTO assets SET asset_type='Laptop', asset_name='$name', asset_serial='SER-$name', asset_client_id=1, asset_status='Active'");
    $asset[$name] = (int) $db->insert_id;
    [$c, , $j] = ea_enroll($tok, ea_dev(['hostname' => $name, 'serial' => "SER-$name", 'os' => $os, 'arch' => $arch, 'os_version' => $os === 'linux' ? 'Ubuntu 24.04' : 'Windows 11', 'agent_version' => '0.9.8']));
    $ok($c === 201, "$name enrolls ($c)");
    $dev[$name] = (int) ($j['device_id'] ?? 0);
    $cred[$name] = (string) ($j['device_token'] ?? '');
}
$running = array_fill_keys(array_keys($dev), '0.9.8');
/** The version the server offers this computer at a real check-in, or null. */
$offered = static function (string $n) use (&$running, &$cred): ?string {
    [$c, , $j] = ea_checkin($cred[$n], ['agent_version' => $running[$n]]);

    return $c === 200 ? ($j['update']['version'] ?? null) : "check-in failed $c";
};

$keys = array_values(array_unique(array_column($rows('SHOW INDEX FROM endpoint_agent_releases WHERE Non_unique = 0'), 'Key_name')));
sort($keys);
$ok($keys === ['PRIMARY', 'uniq_version_ring_arch_os'], 'a release is unique per operating system (a Linux build cannot overwrite the Windows row): ' . implode(', ', $keys));

// ---------------------------------------------------------------- releases: 0.9.7 and 0.10.0, pilot ring only, not for new installers
$publish = static function (string $version, string $os, string $arch, array $opts) use ($rmm, $admin): void {
    global $ok;
    $f = tempnam(sys_get_temp_dir(), 'agent');
    $bytes = $os === 'linux'
        ? "\x7fELF\x02\x01\x01" . str_repeat("\0", 9) . pack('vv', 2, 62) . str_repeat("\0", 100) . "rivetit-agent $version"
        : 'MZ' . str_repeat("\0", 58) . pack('V', 64) . "PE\0\0" . pack('v', $arch === 'arm64' ? 0xAA64 : 0x8664) . str_repeat("\0", 16) . pack('v', 0x22) . "rivetit-agent $version";
    file_put_contents($f, str_pad($bytes, 4096, "\0"));
    $r = $rmm->admin()->uploadBinary($admin, $f, $version, $arch, $opts + ['os' => $os]);
    $ok($r->ok, "$version $os $arch stored" . (empty($opts['release_ring']) ? '' : " and offered to {$opts['release_ring']}") . ' (' . $r->message . ')');
    unlink($f);
};
$publish('0.9.8', 'windows', 'amd64', ['activate' => true, 'release_ring' => 'pilot', 'rollout_pct' => 100]);
foreach (['0.9.7', '0.10.0'] as $v) {
    foreach ([['windows', 'amd64'], ['linux', 'amd64']] as [$os, $arch]) {
        $publish($v, $os, $arch, ['activate' => false, 'release_ring' => 'pilot', 'rollout_pct' => 100]);
    }
}
$ok(($rmm->readModel()->currentBinaries()['amd64']['version'] ?? '') === '0.9.8', 'new installers still get 0.9.8');
foreach (array_keys($dev) as $n) {
    $ok($offered($n) === null, "pilot-only release: stable computer $n is offered nothing");
}

// ---------------------------------------------------------------- what the card offers
$model = static fn (string $n): array => rivetRmmAgentUpdateModel($rmm, $rmm->devices()->find($dev[$n]) ?? $rmm->technician()->visibleDevice(1, $dev[$n]));
$ok($model('WIN-A')['target'] === '0.10.0' && $model('LNX-A')['target'] === '0.10.0', 'Windows and Linux x64 computers can be sent 0.10.0');
$ok($model('WIN-ARM')['target'] === null, 'no ARM64 build is published, so the ARM64 computer gets no button');
$ok($offered('WIN-A') === null, 'asking what could be pushed changes nothing');

// ---------------------------------------------------------------- the real handler: administrators only, CSRF
$sess = static function (int $uid) use ($sdir): string {
    $sid = 'one' . $uid . bin2hex(random_bytes(5));
    $t = time();
    file_put_contents("$sdir/sess_$sid", 'logged|b:1;user_id|i:' . $uid . ';csrf_token|s:8:"csrftok1";sec_created|i:' . $t . ';sec_last|i:' . $t . ';');

    return $sid;
};
$sAdmin = $sess(1);
$sTech = $sess(10);
$hit = static function (string $sid, array $f, bool $csrf = true) use ($base): array {
    [$c, $body] = web($base, 'POST', '/agent/post/rmm_agent.php', $sid, $f + ($csrf ? ['csrf_token' => 'csrftok1'] : []));

    return [$c, json_decode($body, true) ?? ['error' => substr($body, 0, 200)]];
};
$ring = static fn (string $n): string => (string) $one("SELECT ring FROM endpoint_agent_devices WHERE device_id = {$dev[$n]}");
[$c, $j] = $hit($sTech, ['action' => 'update_push', 'device_id' => $dev['WIN-A'], 'version' => '0.10.0']);
$ok($c === 403 && $offered('WIN-A') === null, "a technician cannot push ($c)");
[$c, $j] = $hit($sTech, ['action' => 'set_ring', 'device_id' => $dev['WIN-A'], 'ring' => 'pilot']);
$ok($c === 403 && $ring('WIN-A') === 'stable', "a technician cannot change the ring ($c)");
[$c] = $hit($sAdmin, ['action' => 'update_push', 'device_id' => $dev['WIN-A'], 'version' => '0.10.0'], false);
$ok($c === 403 && $offered('WIN-A') === null, 'no CSRF token, no push');
[$c] = $hit($sAdmin, ['action' => 'set_ring', 'device_id' => $dev['WIN-A'], 'ring' => 'pilot'], false);
$ok($c === 403 && $ring('WIN-A') === 'stable', 'no CSRF token, no ring change');

// ---------------------------------------------------------------- older and same versions are refused
foreach (['0.9.7', '0.9.8'] as $v) {
    [$c, $j] = $hit($sAdmin, ['action' => 'update_push', 'device_id' => $dev['WIN-A'], 'version' => $v]);
    $ok($c === 422 && ($j['code'] ?? '') === 'not_newer', "$v cannot be pushed to a computer on 0.9.8 ($c " . ($j['code'] ?? '') . ')');
}

// ---------------------------------------------------------------- push reaches exactly one computer
$ok(version_compare('0.10.0', '0.9.8', '>'), 'PHP: 0.10.0 is newer than 0.9.8');
[$c, $j] = $hit($sAdmin, ['action' => 'update_push', 'device_id' => $dev['WIN-A'], 'version' => '0.10.0']);
$ok($c === 200 && !empty($j['success']), 'the administrator pushes 0.10.0 to WIN-A (' . ($j['message'] ?? $j['error'] ?? '') . ')');
$ok($model('WIN-A')['pending'], 'the card now says it is waiting for the check-in');
$ok($offered('WIN-A') === '0.10.0', 'WIN-A is offered 0.10.0');
foreach (['WIN-B', 'WIN-ARM', 'LNX-A'] as $n) {
    $ok($offered($n) === null, "$n is still offered nothing");
}
$audited = (int) $one("SELECT COUNT(*) FROM audit_events WHERE CONCAT_WS(' ', event_type, action, summary) LIKE '%Agent Update Pushed%' OR CONCAT_WS(' ', event_type, action, summary) LIKE '%update 0.10.0 pushed%'")
    + (int) $one("SELECT COUNT(*) FROM logs WHERE log_action LIKE '%Agent Update Pushed%' OR log_description LIKE '%update 0.10.0 pushed%'");
$ok($audited > 0, 'the push is audited');
$running['WIN-A'] = '0.10.0';
$ok($offered('WIN-A') === null, 'once on 0.10.0 it is offered nothing, 0.9.8 included');
$ok($model('WIN-A')['target'] === null, 'and has no button');
[$c, $j] = $hit($sAdmin, ['action' => 'update_push', 'device_id' => $dev['WIN-A'], 'version' => '0.9.8']);
$ok($c === 422 && empty($j['success']), "0.9.8 cannot be pushed to a computer on 0.10.0 ($c)");

// ---------------------------------------------------------------- the ring
[$c] = $hit($sAdmin, ['action' => 'set_ring', 'device_id' => $dev['WIN-B'], 'ring' => 'canary']);
$ok($c === 422 && $ring('WIN-B') === 'stable', "an unknown ring is refused ($c)");
[$c, $j] = $hit($sAdmin, ['action' => 'set_ring', 'device_id' => $dev['WIN-B'], 'ring' => 'pilot']);
$ok($c === 200 && $ring('WIN-B') === 'pilot', 'the administrator puts WIN-B in the pilot ring (' . ($j['message'] ?? $j['error'] ?? '') . ')');
$ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_action = 'Update Ring Changed' AND log_description LIKE '%WIN-B%pilot%'") === 1, 'the ring change is audited');
$ok($offered('WIN-B') === '0.10.0', 'a pilot computer is offered the pilot release');
$ok($offered('LNX-A') === null, 'the other stable computer still is not');

// ---------------------------------------------------------------- lists and pages
$fleet = rivetRmmUiFleet($db, 1, ['version' => '0.10.0']);
$ok(array_column($fleet['list']['items'], 'hostname') === ['WIN-A'] && $fleet['list']['total'] === 1, 'fleet list filtered to 0.10.0 shows only WIN-A');
$ok(array_keys($fleet['versions']) === ['0.10.0', '0.9.8'], 'versions are listed newest first');
$ok(array_column(rivetRmmUiFleet($db, 1, ['ring' => 'pilot'])['list']['items'], 'hostname') === ['WIN-B'], 'ring filter');
$html = rivetRmmUiFleetPage($fleet, 'x');
$ok(str_contains($html, 'name="version"') && str_contains($html, '<option value="0.10.0" selected>'), 'the fleet page has the version filter');
$get = static fn (string $sid, string $path): string => web($base, 'GET', $path, $sid)[1];
$table = static fn (string $page): string => (string) strstr((string) strstr($page, 'id="devices"'), '</table>', true);
$t = $table($get($sAdmin, '/admin/settings_endpoint_agent.php?dev_version=0.10.0'));
$ok(str_contains($t, 'WIN-A') && !str_contains($t, 'WIN-B') && !str_contains($t, 'LNX-A'), 'Administration device list filters by version');
$t = $table($get($sAdmin, '/admin/settings_endpoint_agent.php?dev_ring=pilot'));
$ok(str_contains($t, 'WIN-B') && !str_contains($t, 'WIN-A'), 'and by ring');
$page = $get($sAdmin, '/agent/asset_details.php?client_id=1&asset_id=' . $asset['LNX-A']);
$ok(str_contains($page, 'Update this computer to 0.10.0') && str_contains($page, 'id="rmm-ring"') && str_contains($page, 'rmm_agent_update.js'), 'the computer page shows the ring and the button to an administrator');
$page = $get($sTech, '/agent/asset_details.php?client_id=1&asset_id=' . $asset['LNX-A']);
$ok(str_contains($page, 'rmm-panel') && !str_contains($page, 'rmm-agent-update'), 'and neither to a technician');
exit($fails ? 1 : 0);
