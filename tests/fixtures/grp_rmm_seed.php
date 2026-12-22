<?php
declare(strict_types=1);
/*
 * Fixtures for tests/asset_trash.php and tests/rmm_asset_lifecycle.php, on a SCRATCH install (database name grp_scratch*): two departments, an administrator,
 * a technician limited to "Alpha Dept", a user without RMM, the RMM module switched on, and a few invented devices. Everything here is made up; the passwords
 * are random and never printed. Call after config.php and functions.php are loaded. Does nothing when the fixtures are already there.
 */
function grpRmmSeed(mysqli $mysqli, string $root): void
{
    global $database;
    if (!preg_match('/^grp_scratch/', (string) $database)) { fwrite(STDERR, "Refusing: not a scratch database\n"); exit(2); }
    require_once "$root/includes/security_policy.php";
    require_once "$root/includes/rmm_bootstrap.php";
    require_once "$root/includes/rmm_automation.php";
    $q = static function (string $sql) use ($mysqli): int { if (!mysqli_query($mysqli, $sql)) { fwrite(STDERR, 'fixture SQL failed: ' . mysqli_error($mysqli) . "\n$sql\n"); exit(4); } return (int) mysqli_insert_id($mysqli); };
    $e = static fn ($s): string => mysqli_real_escape_string($mysqli, (string) $s);
    $one = static function (string $sql) use ($mysqli) { $r = mysqli_query($mysqli, $sql); return $r ? (mysqli_fetch_row($r)[0] ?? null) : null; };
    if ((int) $one("SELECT COUNT(*) FROM users WHERE user_email = 'tech@grp.example'") > 0) { return; }
    // the install's first user becomes the fixture administrator
    $adminId = (int) $one("SELECT user_id FROM users WHERE user_type = 1 AND user_status = 1 ORDER BY user_id LIMIT 1");
    $q("UPDATE users SET user_name = 'Ada Admin', user_email = 'admin@grp.example' WHERE user_id = $adminId");
    $who = rivetRmmPrincipal($adminId, 'Ada Admin');
    $mod = static fn (string $n): int => (int) $one("SELECT module_id FROM modules WHERE module_name = '$n'");

    $cA = $q("INSERT INTO clients SET client_name = 'Alpha Dept', client_currency_code = 'USD', client_net_terms = 30");
    $cB = $q("INSERT INTO clients SET client_name = 'Beta Dept', client_currency_code = 'USD', client_net_terms = 30");
    $role = $q("INSERT INTO user_roles SET role_name = 'RMM Viewer Tech', role_description = 'scratch: module_rmm 1', role_is_admin = 0");
    foreach (['module_client' => 2, 'module_support' => 2, 'module_assets' => 2, 'module_rmm' => 1, 'module_rmm_sync' => 1] as $m => $lvl) {
        if ($mod($m) > 0) { $q("INSERT INTO user_role_permissions SET user_role_id = $role, module_id = " . $mod($m) . ", user_role_permission_level = $lvl"); }
    }
    $noRmm = $q("INSERT INTO user_roles SET role_name = 'No RMM', role_description = 'scratch', role_is_admin = 0");
    $q("INSERT INTO user_role_permissions SET user_role_id = $noRmm, module_id = " . $mod('module_client') . ", user_role_permission_level = 1");
    $master = getCanonicalVaultKey($mysqli);
    foreach ([['Rhea Restricted', 'tech@grp.example', $role, true], ['Nora NoRmm', 'norm@grp.example', $noRmm, false]] as [$n, $em, $rl, $restrict]) {
        $pw = 'Fx-' . bin2hex(random_bytes(12));
        $u = $q("INSERT INTO users SET user_name = '" . $e($n) . "', user_email = '$em', user_password = '" . $e(secPasswordHash($pw)) . "', user_specific_encryption_ciphertext = '" . $e(setupFirstUserSpecificKey($pw, $master)) . "', user_role_id = $rl, user_type = 1, user_status = 1");
        $q("INSERT INTO user_settings SET user_id = $u");
        if ($restrict) { $q("INSERT INTO user_client_permissions SET user_id = $u, client_id = $cA"); }
    }
    $rmm = rivetRmmModule($mysqli);
    $rmm->admin()->enable($who);
    $rmm->syncState();
    $q("UPDATE settings SET config_module_enable_rmm = 1 WHERE company_id = 1");
    $intg = $q("INSERT INTO rmm_integrations SET name = 'Scratch Tactical', type = 'tactical_rmm', api_url = 'https://tactical.invalid', api_key_enc = 'x', enabled = 1");
    $device = static function (array $d) use ($q, $e): int {
        $sets = ["install_id = '" . $e(sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff))) . "'"];
        foreach ($d as $k => $v) { $sets[] = "`$k` = " . ($v === null ? 'NULL' : (is_string($v) && str_starts_with($v, '=') ? substr($v, 1) : "'" . $e($v) . "'")); }

        return $q('INSERT INTO endpoint_agent_devices SET ' . implode(', ', $sets));
    };
    $mk = static function (string $h, int $client, string $os = 'windows', bool $agent = true, string $state = 'linked') use ($q, $e, $device, $intg): void {
        $aid = $q("INSERT INTO assets SET asset_type = 'Desktop', asset_name = '" . $e($h) . "', asset_make = '', asset_client_id = $client, asset_created_at = NOW()");
        $q("INSERT INTO asset_rmm_links SET asset_id = $aid, integration_id = $intg, hostname = '" . $e($h) . "', rmm_status = 'online', last_seen = NOW(), os_name = '" . ($os === 'linux' ? 'Ubuntu 24.04' : 'Windows 11 Pro') . "', rmm_disk_percent = 40");
        if ($agent) { $device(['hostname' => $h, 'os' => $os, 'os_version' => $os === 'linux' ? 'Ubuntu 24.04' : 'Windows 11', 'arch' => 'amd64', 'agent_version' => '1.9.0', 'asset_id' => $aid, 'client_id' => $client, 'link_state' => $state, 'last_checkin_at' => '=UTC_TIMESTAMP() - INTERVAL 1 MINUTE']); }
    };
    foreach (['alpha-pc-01', 'alpha-pc-02', 'alpha-pc-03'] as $h) { $mk($h, $cA); }
    $mk('alpha-srv-01', $cA, 'linux');
    foreach (['beta-pc-01', 'beta-pc-02'] as $h) { $mk($h, $cB); }
    $mk('legacy-noagent', $cA, 'windows', false);
    $mk('xss<b>pc</b>', $cA);
    $mk('pending-pc-01', $cA, 'windows', true, 'pending_approval');
    $q("UPDATE endpoint_agent_devices SET match_reason = 'hostname_match', match_candidates_json = '[{\"asset_id\":1,\"name\":\"alpha-pc-01\"}]' WHERE hostname = 'pending-pc-01'");
    $mk('pending-pc-02', $cB, 'linux', true, 'pending_approval');

    $features = $rmm->readModel()->settingsSummary()['features'];
    foreach (['scripts', 'policies'] as $name) { $features[$name] = true; }
    $rmm->admin()->saveSettings($who, ['features_json' => $features]);
    $rmm->syncState();
    rivetRmmAutoApi($mysqli, $adminId, 'Ada Admin', 'POST', ['policies'], [], ['name' => 'Workstation baseline', 'description' => 'scratch', 'settings' => new stdClass()]);
}
