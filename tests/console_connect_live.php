<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Rivet Console "Connect" (optional desktop app, RivetCore 1.0.0-rc.82) - SCRATCH database only, real RivetCore module, real HTTP handlers on php -S.
 *
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=rivetit_x_scratch RIVETIT_TEST_DB_SOCK=/path/mysqld.sock RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... RIVETIT_KEYFILE=<scratch keys> php tests/console_connect_live.php
 *
 * config.php in the repo root must point at the same scratch database, define RMM_STATE_DIR as '' and EA_ALLOW_INSECURE_HTTP as getenv('SCRATCH_INSECURE') === '1'
 * (the scratch Mesh is a plain-http loopback stand-in; the lab server turns the switch on, the "production-like" server leaves it off).
 *
 * Covers: settings validation (download link, public address, admin only, CSRF), switch OFF = the launch answer, the page markup and the audit text are exactly the old
 * ones, switch ON = a single-use rivetconsole:// link, the public redeem route (POST/JSON only, no-store, no CORS, bad JSON, rate limit, TLS decided by the trusted
 * proxy rule, forged X-Forwarded-Proto from an untrusted peer), mint -> redeem once -> second redeem refused, and that the one-time code appears in no log,
 * audit row, table or served page.
 */
require __DIR__ . '/support/security_lib.php';
require_once "$root/includes/rmm_bootstrap.php";
require_once "$root/includes/console_connect.php";
require_once "$root/includes/database_version.php";

use RivetCore\Rmm\Authz\RmmPrincipal;

// ---------------------------------------------------------------- pure functions first
[$v, $e] = rivetConsoleValidateDownloadUrl('');
$ok($v === '' && $e === null, 'download link: empty means the default');
[$v, $e] = rivetConsoleValidateDownloadUrl('https://github.com/TheTractorHacker/rivet-console/releases/latest');
$ok($v === 'https://github.com/TheTractorHacker/rivet-console/releases/latest' && $e === null, 'download link: the releases page is accepted');
// The repository was renamed from rivet-mesh (GitHub redirects the old address): a link saved before the rename is still accepted, unchanged and without a message.
[$v, $e] = rivetConsoleValidateDownloadUrl('https://github.com/TheTractorHacker/rivet-mesh/releases/latest');
$ok($v === 'https://github.com/TheTractorHacker/rivet-mesh/releases/latest' && $e === null, 'download link: an old saved rivet-mesh link is still accepted');
[$v, $e] = rivetConsoleValidateDownloadUrl('  https://Downloads.Example.com:8443/rivet/console.msi ');
$ok($v === 'https://downloads.example.com:8443/rivet/console.msi' && $e === null, 'download link: host lower-cased, port and path kept');
foreach (['https://github.com/TheTractorHacker/rivet-console/releases/download/v0.1.0/Rivet-Console-Setup-0.1.0-x64-windows-installer-signed.msi' => 'a long GitHub asset file name',
    'https://example.com/' . str_repeat('a', 44) => 'a 44-character segment', 'https://example.com/' . str_repeat('a', 42) => 'a 42-character segment', 'https://example.com/' . str_repeat('a', 43) . '.msi' => 'a 43-character name with an extension',
    'https://example.com/releases/' . str_repeat('x-', 30) . 'y/latest' => 'a long hyphenated folder'] as $good => $why) {
    [$v, $e] = rivetConsoleValidateDownloadUrl($good);
    $ok($e === null && is_string($v) && $v !== '', "download link accepted: $why");
}
foreach (['http://example.com/x' => 'plain http', 'ftp://example.com/x' => 'ftp', 'https://u:p@example.com/x' => 'user info', 'https://example.com/x?a=1' => 'query', 'https://example.com/x#f' => 'fragment',
    'https://example.com/ x' => 'space', 'javascript:alert(1)' => 'javascript', 'rivetconsole://connect?v=1' => 'deep link', '//example.com/x' => 'scheme-relative', 'https://exa mple.com' => 'space in host',
    'https://example.com/' . str_repeat('A', 43) => 'a launch-code-shaped path', 'https://example.com/download/code=x' => 'code= in the path', 'https://' . str_repeat('a', 260) . '.com' => 'too long',
    'https://bad_host.example.com/x' => 'underscore host', "https://example.com/x\n" . 'y' => 'control character'] as $bad => $why) {
    [$v, $e] = rivetConsoleValidateDownloadUrl($bad);
    $ok($v === null && is_string($e), "download link refused: $why");
}
$ok(rivetConsolePick(['console' => ['url' => 'https://evil.example/x', 'fallback_url' => 'https://m']]) === null, 'pick: a console url that is not rivetconsole:// is dropped');
$ok(rivetConsolePick(['url' => 'https://mesh/x']) === null, 'pick: no console member, nothing');
$ok(rivetConsolePick(['console' => ['url' => 'rivetconsole://connect?v=1&origin=x&code=y', 'fallback_url' => 'https://m', 'extra' => 'SECRET']]) === ['url' => 'rivetconsole://connect?v=1&origin=x&code=y', 'fallback_url' => 'https://m'], 'pick: only url and fallback_url go to the browser');

// request builder: TLS only from https, port 443, or a proxy on a LOCAL/PRIVATE peer that says so
$save = $_SERVER;
$mk = function (array $s): bool { foreach (['HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO', 'REMOTE_ADDR'] as $k) { unset($_SERVER[$k]); } foreach ($s as $k => $v) { $_SERVER[$k] = $v; } return rivetRmmRequest('endpoint_console', ['redeem'])->secureTransport; };
$ok($mk(['REMOTE_ADDR' => '203.0.113.9']) === false, 'tls: a plain public request is not secure');
$ok($mk(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https']) === false, 'tls: a forged X-Forwarded-Proto from a public peer does not count');
$ok($mk(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']) === true, 'tls: a local proxy saying https counts');
$ok($mk(['REMOTE_ADDR' => '10.1.0.31', 'HTTP_X_FORWARDED_PROTO' => 'https']) === true, 'tls: a private-network proxy saying https counts');
$ok($mk(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http']) === false, 'tls: a local proxy saying http does not');
$_SERVER = $save;

// ---------------------------------------------------------------- fixtures (scratch database)
foreach (['endpoint_agent_jobs', 'endpoint_agent_devices', 'endpoint_agent_installer_options', 'endpoint_agent_enrollment_tokens', 'assets', 'clients', 'locations', 'users', 'user_roles', 'user_client_permissions', 'user_role_permissions', 'modules'] as $t) { $q("DELETE FROM $t"); }
$q("DELETE FROM platform_settings WHERE setting_key = 'console_download_url'");
$q("DELETE FROM rmm_console_codes"); $q("DELETE FROM rmm_console_sessions"); $q("DELETE FROM audit_events");
$q("UPDATE settings SET config_current_database_version = '" . LATEST_DATABASE_VERSION . "'");
$q("INSERT INTO modules SET module_id = 61, module_name = 'module_rmm', module_description = 'x'");
$q("INSERT INTO modules SET module_id = 62, module_name = 'module_assets', module_description = 'x'");
$q("INSERT INTO user_roles SET role_id = 91, role_name = 'Admin', role_is_admin = 1, role_type = 1");
$q("INSERT INTO user_roles SET role_id = 92, role_name = 'Tech', role_is_admin = 0, role_type = 1");
$q("INSERT INTO user_roles SET role_id = 93, role_name = 'NoRmm', role_is_admin = 0, role_type = 1");
$q("INSERT INTO user_role_permissions SET user_role_id = 92, module_id = 61, user_role_permission_level = 3");
$q("INSERT INTO user_role_permissions SET user_role_id = 92, module_id = 62, user_role_permission_level = 2");
$q("UPDATE settings SET config_rmm_remote_manage_lvl3 = 1, config_module_enable_rmm = 1 WHERE company_id = 1");
foreach ([951 => 91, 952 => 92, 953 => 93] as $id => $role) {
    $q("INSERT INTO users SET user_id = $id, user_name = 'U$id', user_email = 'u$id@example.test', user_password = 'x', user_type = 1, user_status = 1, user_role_id = $role");
    $q("INSERT INTO user_settings SET user_id = $id ON DUPLICATE KEY UPDATE user_id = user_id");
}
$q("INSERT INTO clients SET client_id = 9801, client_name = 'Dept A', client_created_at = NOW()");
$q("UPDATE endpoint_agent_settings SET enabled = 1, service_url = 'https://rmm.example.test'");

$rmm = rivetRmmModule($db);
$rmm->settings()->generateSigningKey();
$admin = new RmmPrincipal(951, 'U951');
// a re-run on the same scratch database starts from the shipped defaults: switch off, no public address
$q("DELETE FROM logs WHERE log_type = 'RMM'");
$rmm->remoteActions()->updateSettings($admin, ['features' => ['remote_console' => false], 'console_public_url' => '']);
$q("DELETE FROM audit_events"); $q("DELETE FROM rmm_console_codes"); $q("DELETE FROM rmm_console_sessions");
$rmm->settings()->refresh(); $rmm->consoleSettings()->refresh();
$ok($rmm->enabled(), 'the RMM module is on in the scratch database');

$meshPort = (int) (function () { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) explode(':', stream_socket_get_name($s, false))[1]; fclose($s); return $p; })();
$mockMesh = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', "127.0.0.1:$meshPort", getenv('MOCK_MESH_PHP') ?: (dirname(__DIR__) . '/tests/support/mock_mesh_central.php')], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']], $pipes);
// PHP 8.5: proc_open() may return a Process object, not a resource, so these tests do not rely on is_resource() to stop the servers they started.
$stopProc = function ($p): void { if ($p !== false && $p !== null) { try { proc_terminate($p, 9); proc_close($p); } catch (\Throwable) { /* already stopped */ } } };
register_shutdown_function(function () use ($mockMesh, $stopProc) { $stopProc($mockMesh); foreach ($GLOBALS['__sec_server_procs'] ?? [] as $p) { $stopProc($p); } });
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $meshPort); $i++) { usleep(100000); }
$r = $rmm->admin()->saveMesh($admin, ['mesh_enabled' => 1, 'mesh_url' => "http://127.0.0.1:$meshPort", 'mesh_login_key' => \RivetCore\Rmm\Mesh\MeshCookie::newLoginKey(), 'mesh_account_template' => 'rv-{user_id}']);
$ok($r->ok, 'Mesh settings saved (' . $r->message . ')');

$tok = $rmm->technician()->createToken($admin, 9801, 0, 'stable', 24, 20, 'plain');
$ok($tok->ok, 'enrollment token');
$q("INSERT INTO assets SET asset_type = 'Laptop', asset_name = 'PC-CON', asset_serial = 'SER-CON', asset_client_id = 9801, asset_created_at = NOW()");
$en = $rmm->enrollment()->enroll(['enrollment_token' => (string) $tok->data['token'], 'device' => ['install_id' => \RivetCore\Rmm\Job\JobService::uuid(), 'machine_guid' => bin2hex(random_bytes(8)), 'hostname' => 'PC-CON', 'os' => 'windows',
    'os_version' => 'Windows 11 23H2', 'arch' => 'amd64', 'serial' => 'SER-CON', 'manufacturer' => 'Dell', 'model' => 'Latitude', 'mac_addresses' => [], 'agent_version' => '1.0.0']], '127.0.0.1');
$dev = (int) $en['device_id'];
$ok($rmm->devices()->setMeshNode($dev, 'node//' . str_repeat('B', 24) . $dev, 951), 'node mapped');
$assetId = (int) $one("SELECT asset_id FROM assets WHERE asset_name = 'PC-CON'");
$q("UPDATE endpoint_agent_devices SET last_checkin_at = UTC_TIMESTAMP() WHERE device_id = $dev");

// ---------------------------------------------------------------- servers: LAB (insecure http allowed, full flow) and STRICT (a production-like TLS rule)
$sdir = sys_get_temp_dir() . '/ccl_sess_' . bin2hex(random_bytes(3));
mkdir($sdir, 0700);
$logDir = sys_get_temp_dir() . '/ccl_log_' . bin2hex(random_bytes(3));
mkdir($logDir, 0700);
register_shutdown_function(function () use ($sdir, $logDir) { foreach (array_merge(glob("$sdir/*") ?: [], glob("$logDir/*") ?: []) as $f) { @unlink($f); } @rmdir($sdir); @rmdir($logDir); });
$serve = function (string $insecure, string $tag) use ($root, $sdir, $logDir): string {
    $s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) explode(':', stream_socket_get_name($s, false))[1]; fclose($s);
    $log = "$logDir/$tag.log";
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$log", '-d', "session.save_path=$sdir", '-S', "127.0.0.1:$port", "$root/tests/mobile_api_router.php"],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log . '.out', 'a'], 2 => ['file', $log . '.out', 'a']], $pipes, $root, array_merge(getenv(), ['SCRATCH_INSECURE' => $insecure, 'RIVETIT_WEBHOOK_ALLOW_PRIVATE' => '1']));
    $GLOBALS['__sec_server_procs'][] = $proc;
    for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(100000); }

    return "http://127.0.0.1:$port";
};
$lab = $serve('1', 'lab');
$strict = $serve('0', 'strict');
$csrf = 'csrftok12345678';
$isOn = function () use ($rmm, $db): bool { $rmm->settings()->refresh(); return !empty($rmm->settings()->features()['remote_console']); };   // the stored switch (the state object of THIS process is cached; the pages below prove what a fresh request sees)
$sess = fn (int $uid) => sec_forge_session($sdir, ['logged' => true, 'user_id' => $uid, 'csrf_token' => $csrf, 'sec_created' => time(), 'sec_last' => time()]);
$sAdmin = $sess(951); $sTech = $sess(952); $sNo = $sess(953);
$launch = function (string $sid, array $f = []) use ($lab, $csrf): array {
    [$c, $body] = sec_web($lab, 'POST', '/agent/post/rmm_agent.php', $sid, ['action' => 'remote', 'device_id' => $GLOBALS['dev'], 'csrf_token' => $csrf] + $f);

    return [$c, json_decode($body, true) ?? ['raw' => substr($body, 0, 200)]];
};
$settingsPost = function (string $sid, array $f, bool $withCsrf = true) use ($strict, $csrf): array {   // the production-like server: a plain http public address is refused there
    [$c, $body, $h] = sec_web($strict, 'POST', '/admin/post.php', $sid, $withCsrf ? $f + ['csrf_token' => $csrf] : $f, [], ['Referer: ' . $strict . '/admin/settings_endpoint_agent.php']);

    return [$c, $body, $h];
};
$msgAfter = function (string $sid) use ($strict): string {   // the card's message is kept in the session and shown on the next page load
    [, $b] = sec_web($strict, 'GET', '/admin/settings_endpoint_agent.php', $sid);
    preg_match('#id="rivet-console".*?<div class="alert[^>]*data-rmm-scale-msg>(.*?)</div>#s', $b, $m);

    return html_entity_decode(strip_tags((string) ($m[1] ?? '')));
};

// ---------------------------------------------------------------- 1. switch OFF (the default): the old behaviour
$postRaw = function (string $base, string $path, string $body, array $headers = ['Content-Type: application/json'], string $method = 'POST'): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $raw = curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $c = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);

    return [$c, (string) substr((string) $raw, $hs), (string) substr((string) $raw, 0, $hs)];
};
[$c, $b, $h] = $postRaw($lab, '/api/v1/endpoint_console/redeem', '{"code":"' . str_repeat('A', 43) . '"}');
$ok($c === 404 && stripos($h, 'cache-control: no-store') !== false && stripos($h, 'access-control-') === false && (json_decode($b, true)['error'] ?? '') === 'not_found', "switch off: redeem is a 404 JSON, no-store, no CORS ($c)");
[$c] = $postRaw($lab, '/api/v1/endpoint_console/events', '{}', ['Content-Type: application/json', 'Authorization: Bearer ' . str_repeat('x', 43)]);
$ok($c === 404, "switch off: events is a 404 too ($c)");
$ok((int) $one("SELECT COUNT(*) FROM audit_events WHERE action LIKE 'console_%'") === 0, 'switch off: the closed route wrote no audit row');
$ok(!$isOn(), 'the switch is OFF by default');
[$c, $off] = $launch($sAdmin);
$ok($c === 200 && !empty($off['success']) && isset($off['url'], $off['session_id']) && !array_key_exists('console', $off), "switch off: stock launch (200), url + session_id, no console member");
[$c, $offAsked] = $launch($sAdmin, ['console' => '1']);
$ok($c === 200 && !array_key_exists('console', $offAsked) && array_keys($offAsked) === array_keys($off), 'switch off: asking for the console changes nothing in the answer');
$ok((int) $one("SELECT COUNT(*) FROM rmm_console_codes") === 0, 'switch off: no console code was minted');
$ok(!str_contains((string) $one("SELECT GROUP_CONCAT(summary SEPARATOR ' | ') FROM audit_events WHERE action = 'remote_session'"), 'Rivet Console'), 'switch off: the audit text has no console wording');
[$pc, $pageOff, $ph] = sec_web($lab, 'GET', '/agent/asset_details.php?client_id=9801&asset_id=' . $assetId, $sAdmin);
$ok(str_contains($pageOff, '/js/rmm_launch.js') && !str_contains($pageOff, 'data-console') && !str_contains($pageOff, 'rivetconsole'), 'switch off: the page markup carries nothing about the console');
$ok(preg_match('#<script src="/js/rmm_launch\.js\?v=\d+" defer></script>#', $pageOff) === 1, 'switch off: the launch script tag is exactly the old one');

// ---------------------------------------------------------------- 2. settings (admin only, validated, audited)
[$c, $b] = sec_web($strict, 'GET', '/admin/settings_endpoint_agent.php', $sAdmin);
$ok($c === 200 && str_contains($b, 'id="rivet-console"') && str_contains($b, 'name="console_public_url"') && str_contains($b, 'name="console_download_url"') && preg_match('/id="rc_on"[^>]*name="feature_remote_console"[^>]*>/', $b, $mm) === 1 && !str_contains($mm[0], 'checked'), "settings: the administrator's page has the Rivet Console card, switch unticked by default ($c)");
[$c] = $settingsPost($sTech, ['save_console_settings' => 1, 'feature_remote_console' => 1, 'console_public_url' => 'https://rmm.scratch.test']);
$ok(!$isOn() && (int) $one("SELECT COUNT(*) FROM rmm_console_settings WHERE public_url <> ''") === 0, "settings: a technician cannot save them ($c)");
[$c] = $settingsPost($sNo, ['save_console_settings' => 1, 'feature_remote_console' => 1, 'console_public_url' => 'https://rmm.scratch.test']);
$ok(!$isOn(), "settings: a user without the module cannot save them ($c)");
[$c, $b] = $settingsPost($sAdmin, ['save_console_settings' => 1, 'feature_remote_console' => 1, 'console_public_url' => 'https://rmm.scratch.test'], false);
$ok(!$isOn() && $one("SELECT COUNT(*) FROM rmm_console_settings WHERE public_url <> ''") == 0, 'settings: no CSRF token, nothing saved');
foreach (['http://rmm.scratch.test' => 'plain http public address', 'https://rmm.scratch.test/path' => 'public address with a path', 'https://user:pw@rmm.scratch.test' => 'public address with user info', 'https://rmm.scratch.test?x=1' => 'public address with a query'] as $bad => $why) {
    $sid = $sess(951);
    $settingsPost($sid, ['save_console_settings' => 1, 'feature_remote_console' => 1, 'console_public_url' => $bad, 'console_download_url' => '']);
    $msg = $msgAfter($sid);
    $ok(str_contains($msg, 'console_public_url') && !$isOn() && $one("SELECT COUNT(*) FROM rmm_console_settings WHERE public_url <> ''") == 0, "settings refused ($why): Core's text is shown, nothing is written");
}
foreach (['http://dl.example.com/x' => 'plain http download link', 'https://dl.example.com/x?code=abc' => 'download link with a query', 'https://dl.example.com/' . str_repeat('Q', 43) => 'download link shaped like a launch code'] as $bad => $why) {
    $sid = $sess(951);
    $settingsPost($sid, ['save_console_settings' => 1, 'feature_remote_console' => 1, 'console_public_url' => 'https://rmm.scratch.test', 'console_download_url' => $bad]);
    $msg = $msgAfter($sid);
    $ok(str_contains($msg, 'console_download_url') && !$isOn() && PlatformSettingsGet($db) === '', "settings refused ($why): the whole form is refused, even the valid public address and switch");
}
function PlatformSettingsGet($db): string { return \ITFlow\Platform\PlatformSettings::get($db, 'console_download_url', ''); }
$sid = $sess(951);
$settingsPost($sid, ['save_console_settings' => 1, 'feature_remote_console' => 1, 'console_public_url' => 'https://RMM.scratch.test/', 'console_download_url' => 'https://dl.example.com/rivet/console']);
$rmm->settings()->refresh(); $rmm->consoleSettings()->refresh();
$ok($isOn(), 'settings: the administrator turns the switch on');
$ok(($rmm->consoleSettings()->refresh() ?? true) && $rmm->consoleSettings()->get()['public_url'] === 'https://rmm.scratch.test', 'settings: the public address is stored normalised (Core)');
$ok(rivetConsoleDownloadUrl($db) === 'https://dl.example.com/rivet/console', 'settings: the download link is stored');
$ok((int) $one("SELECT COUNT(*) FROM audit_events WHERE action = 'remote_settings_changed'") >= 1, 'settings: Core audited the switch and the public address');
$ok((int) $one("SELECT COUNT(*) FROM logs WHERE log_type = 'RMM' AND log_action = 'Settings Changed' AND log_description LIKE '%Rivet Console download link%dl.example.com%'") === 1, 'settings: the download link change is in the activity log');

// ---------------------------------------------------------------- 3. switch ON: the Connect launch mints a single-use link
[, $pageOn] = sec_web($lab, 'GET', '/agent/asset_details.php?client_id=9801&asset_id=' . $assetId, $sAdmin);
$ok(str_contains($pageOn, 'data-console="1"') && str_contains($pageOn, 'data-console-download="https://dl.example.com/rivet/console"') && !str_contains($pageOn, 'rivetconsole://'), 'switch on: the launch script tag carries the download link and no code');
[$c, $on] = $launch($sAdmin);
$ok($c === 200 && !array_key_exists('console', $on) && array_keys($on) === array_keys($off), 'switch on, page did not ask: the answer is still the stock one');
[$c, $on] = $launch($sAdmin, ['console' => '1']);
$ok($c === 200 && !empty($on['console']['url']) && str_starts_with($on['console']['url'], 'rivetconsole://connect?v=1&origin=https%3A%2F%2Frmm.scratch.test&code='), "switch on: the link is rivetconsole://connect?v=1&origin=<configured https origin>&code=... ($c)");
$ok(array_keys($on['console']) === ['url', 'fallback_url'] && $on['console']['fallback_url'] === $on['url'], 'switch on: only url and fallback_url reach the browser; the fallback is the stock Mesh link');
preg_match('/code=([A-Za-z0-9_-]{43})$/', (string) $on['console']['url'], $m);
$code = $m[1] ?? '';
$ok(strlen($code) === 43, 'switch on: the code is 43 base64url characters');
$ok(!str_contains($code, 'rmm.scratch.test'), 'the origin is the configured one, not the request host (the request came from 127.0.0.1)');
$ok((int) $one("SELECT COUNT(*) FROM rmm_console_codes") === 1 && $one("SELECT COUNT(*) FROM rmm_console_codes WHERE code_hash = '" . $esc($code) . "'") == 0, 'the database holds a hash, never the code');
[$c, $j] = $launch($sNo, ['console' => '1']);
$ok($c !== 200 && empty($j['success']) && !isset($j['console']), "a user without RMM access gets no link ($c)");
$ok((int) $one("SELECT COUNT(*) FROM rmm_console_codes") === 1, 'a refused launch minted nothing');
$ok(str_contains((string) $one("SELECT GROUP_CONCAT(summary SEPARATOR ' | ') FROM audit_events WHERE action = 'remote_session'"), 'Rivet Console link, desktop'), 'the audit row says a console link was issued (no code in it)');

// ---------------------------------------------------------------- 4. the public redeem route
$post = function (string $base, string $path, string $body, array $headers = ['Content-Type: application/json'], string $method = 'POST'): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $raw = curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $c = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);

    return [$c, (string) substr((string) $raw, $hs), (string) substr((string) $raw, 0, $hs)];
};
$redeem = fn (string $base, string $code, array $h = ['Content-Type: application/json']) => $post($base, '/api/v1/endpoint_console/redeem', json_encode(['code' => $code, 'client' => ['app' => 'rivet-console', 'version' => '0.1.0', 'platform' => 'win32']]), $h);

[$c, $b, $h] = $post($lab, '/api/v1/endpoint_console/redeem', '', [], 'GET');
$ok($c === 405 && stripos($h, 'Allow: POST') !== false && stripos($h, 'cache-control: no-store') !== false, "redeem: GET is 405 with Allow: POST and no-store ($c)");
[$c, $b, $h] = $post($lab, '/api/v1/endpoint_console/redeem', '{"code":"x"}', ['Content-Type: text/plain']);
$ok($c === 415, "redeem: a non-JSON content type is 415 ($c)");
[$c, $b, $h] = $post($lab, '/api/v1/endpoint_console/redeem', '{not json');
$ok($c === 400 && (json_decode($b, true)['error'] ?? '') === 'invalid_or_expired' && stripos($h, 'cache-control: no-store') !== false, "redeem: bad JSON is the generic 400, no-store ($c)");
[$c, $b, $h] = $post($lab, '/api/v1/endpoint_console/redeem', '{"code":"' . str_repeat('A', 43) . '"}', ['Content-Type: application/json', 'Origin: ' . $lab]);
$ok($c === 400 && stripos($h, 'access-control-') === false, 'redeem: an unknown code is the generic 400 and no CORS header is ever sent (even with a same-origin Origin)');
[$c, $b, $h] = $post($lab, '/api/v1/endpoint_console/nope', '{}');
$ok($c === 404, "redeem: an unknown sub-path is 404 ($c)");
[$c, $b, $h] = $post($lab, '/api/v1/endpoint_console/events', '{}');
$ok($c === 401, "events: no bearer token is 401 ($c)");

[$c, $b, $h] = $redeem($lab, $code);
$jr = json_decode($b, true) ?: [];
$ok($c === 200 && ($jr['ok'] ?? false) === true && stripos($h, 'cache-control: no-store') !== false && stripos($h, 'access-control-') === false, "MINT -> REDEEM: the first redeem succeeds ($c), no-store, no CORS");
$ok(isset($jr['mesh']['server'], $jr['mesh']['cookie']) && isset($jr['report']['token']) && ($jr['provider'] ?? '') === 'mesh' && isset($jr['technician']['username']), 'redeem: the answer carries the Mesh login, the report token and the technician');
$reportToken = (string) ($jr['report']['token'] ?? '');
[$c, $b, $h] = $redeem($lab, $code);
$ok($c === 400 && (json_decode($b, true)['error'] ?? '') === 'invalid_or_expired', "REPLAY: the second redeem of the same code is refused ($c)");
[$c, $b] = $post($lab, '/api/v1/endpoint_console/events', json_encode(['session_id' => (string) ($jr['session_id'] ?? 'x'), 'events' => [['type' => 'session_start', 'at' => gmdate('c'), 'kind' => 'desktop']]]), ['Content-Type: application/json', 'Authorization: Bearer ' . $reportToken]);
$ok(in_array($c, [200, 400], true) && $c !== 401, "events: the report token is accepted ($c)");
[$c, $b] = $post($lab, '/api/v1/endpoint_console/events', '{}', ['Content-Type: application/json', 'Authorization: Bearer ' . str_repeat('x', 43)]);
$ok($c === 401, 'events: a wrong token is 401');
$ok((int) $one("SELECT COUNT(*) FROM audit_events WHERE action = 'console_link_redeemed'") === 1 && (int) $one("SELECT COUNT(*) FROM audit_events WHERE action = 'console_link_denied'") >= 1, 'redeem: one "Console Link Redeemed" and at least one "Denied" audit row');

// TLS rule on a production-like server (no insecure http): a TLS-terminating proxy on the same host / private network is trusted, nothing else is
[$c, $b] = $redeem($strict, str_repeat('B', 43));
$ok($c === 403 && (json_decode($b, true)['error'] ?? '') === 'tls_required', "tls: plain http with no proxy header is 403 tls_required ($c)");
[$c, $b] = $redeem($strict, str_repeat('B', 43), ['Content-Type: application/json', 'X-Forwarded-Proto: https']);
$ok($c === 400 && (json_decode($b, true)['error'] ?? '') === 'invalid_or_expired', "tls: through the local TLS-terminating proxy (X-Forwarded-Proto: https) the request is served, not 403 ($c)");
[$c, $b] = $redeem($strict, str_repeat('B', 43), ['Content-Type: application/json', 'X-Forwarded-Proto: http']);
$ok($c === 403, "tls: the proxy saying http is still refused ($c)");

// rate limit: 20 requests per address per minute (Core), counted before the body is looked at
$rl = rivetitTestStartRedis();
if ($rl === null) {
    echo "SKIP  rate limit: no redis-server on this machine\n";
} else {
    $lab2 = $serve('1', 'lab2');   // inherits RIVETIT_REDIS_* from this process
    $codes = [];
    for ($i = 0; $i < 30; $i++) { [$c] = $redeem($lab2, str_repeat('C', 43)); $codes[] = $c; }
    $ok(in_array(429, $codes, true) && $codes[0] === 400 && array_search(429, $codes, true) >= 19, 'rate limit: 429 after the per-address budget (' . implode(',', array_unique($codes)) . ')');
    // the edition ceiling (60 a minute per address bucket) covers /events as well, which Core only limits per session
    $ev = [];
    for ($i = 0; $i < 70; $i++) { [$c] = $post($lab2, '/api/v1/endpoint_console/events', '{}', ['Content-Type: application/json', 'Authorization: Bearer ' . str_repeat('x', 43)]); $ev[] = $c; }
    $ok(in_array(401, $ev, true) && in_array(429, $ev, true), 'rate limit: the edition per-address ceiling also stops /events (' . implode(',', array_unique($ev)) . ')');
    [$c, $b, $h] = $redeem($lab2, str_repeat('C', 43));
    $ok($c === 429 && stripos($h, 'retry-after') !== false && stripos($h, 'cache-control: no-store') !== false && (json_decode($b, true)['error'] ?? '') === 'rate_limited', 'rate limit: the 429 has Retry-After and no-store');
}

// ---------------------------------------------------------------- 5. nothing logs the code
$needle = [$code, $reportToken];
$hay = '';
foreach (glob("$logDir/*") ?: [] as $f) { $hay .= (string) file_get_contents($f); }
$tablesWithText = [];
$rs = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
$leak = [];
while ($rs && ($t = $rs->fetch_row())) {
    $tbl = $t[0];
    $cols = [];
    $cr = $db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$tbl' AND data_type IN ('char','varchar','text','mediumtext','longtext','tinytext','blob','mediumblob','longblob','varbinary')");
    while ($cr && ($cc = $cr->fetch_row())) { $cols[] = "`$cc[0]` LIKE '%%%s%%'"; }
    foreach ($needle as $n) {
        if ($n === '' || $cols === []) { continue; }
        $w = implode(' OR ', array_map(fn ($c) => sprintf($c, $db->real_escape_string($n)), $cols));
        if ((int) $one("SELECT COUNT(*) FROM `$tbl` WHERE $w") > 0) { $leak[] = $tbl; }
    }
}
$ok($leak === [], 'the one-time code and the report token are in no table, in clear (' . implode(',', array_unique($leak)) . ')');
$ok($code !== '' && !str_contains($hay, $code) && ($reportToken === '' || !str_contains($hay, $reportToken)), 'the one-time code and the report token are in no server log');
$ok(!str_contains($hay, 'rivetconsole://'), 'no deep link in any server log');

echo "\n";
