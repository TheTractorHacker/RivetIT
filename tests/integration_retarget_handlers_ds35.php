<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/*
 * IT-DS-35 (handlers): every settings handler that stores a write-only secret drops it when the destination changes, and keeps it when it does not.
 * Each case runs the REAL handler file in a child process (handlers declare functions and exit through redirect()) against a SCRATCH database.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=x_scratch_y php tests/integration_retarget_handlers_ds35.php     (config.php must point at the same scratch DB)
 * Tables needed (schema only): settings (+1 row), unifi_integrations, mailboxes, microsoft_integrations, odoo_integrations,
 * manageengine_mdm_integrations, recovery_settings. Nothing is sent anywhere: the handlers only write rows.
 */
$root = dirname(__DIR__);
if (getenv('RIVETIT_TEST_DB') !== '1' || !preg_match('/scratch/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "scratch DB only (RIVETIT_TEST_DB=1, name contains 'scratch')\n"); exit(2); }
$cfgText = (string) @file_get_contents("$root/config.php");
if (!preg_match('/\$database\s*=\s*[\'"]' . preg_quote((string) getenv('RIVETIT_TEST_DB_NAME'), '/') . '[\'"]/', $cfgText)) { fwrite(STDERR, "config.php must point at the same scratch DB\n"); exit(2); }

// ---------------------------------------------------------------- child: run one handler
if (($case = getenv('DS35_CASE')) !== false && $case !== '') {
    mysqli_report(MYSQLI_REPORT_OFF);
    $spec = json_decode((string) getenv('DS35_SPEC'), true);
    require "$root/config.php";
    require "$root/vendor/autoload.php";
    if (!preg_match('/scratch/i', (string) $mysqli->query('SELECT DATABASE()')->fetch_row()[0])) { exit(2); }
    $mysqli->query("SET SESSION sql_mode=''");
    define('FROM_POST_HANDLER', true);
    final class DS35Redirect extends Exception {}
    $GLOBALS['ds35_flash'] = [];
    function validateCSRFToken($t = null) {}
    function flash_alert($m, $type = 'success') { $GLOBALS['ds35_flash'][] = [(string) $m, (string) $type]; }
    function redirect($u = '') { throw new DS35Redirect(); }
    function logAction(...$a) {}
    require_once "$root/includes/event_bus.php";
    function appNotify(...$a) {}
    function enforceUserPermission(...$a) {}
    function nullable_htmlentities($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
    function sanitizeInput($v) { return trim(strip_tags((string) $v)); }
    function encryptSetting(string $v): string { return 'ENC:' . base64_encode($v); }
    function decryptSetting($v): string { return is_string($v) && str_starts_with($v, 'ENC:') ? (string) base64_decode(substr($v, 4)) : ''; }
    function randomString($n = 8) { return 'x'; }
    $session_name = 'tester'; $session_user_id = 1; $session_is_admin = true;
    $row = $mysqli->query('SELECT * FROM settings WHERE company_id = 1')->fetch_assoc() ?: [];
    foreach ($row as $k => $v) { $GLOBALS[$k] = in_array($k, ['config_backup_s3_secret_key', 'config_mail_oauth_client_secret', 'config_mail_oauth_refresh_token', 'config_mail_oauth_access_token'], true) ? decryptSetting($v) : $v; }
    $config_unifi_default_integration_id = 1;
    $_POST = $spec['post'] + ['csrf_token' => 'x'];
    $_SERVER['DOCUMENT_ROOT'] = $root; $_SERVER['REQUEST_METHOD'] = 'POST';
    chdir("$root/admin");
    try { require "$root/admin/post/{$spec['handler']}.php"; } catch (DS35Redirect $e) { }
    echo json_encode(['flash' => $GLOBALS['ds35_flash']]);
    exit(0);
}

// ---------------------------------------------------------------- parent
mysqli_report(MYSQLI_REPORT_OFF);
require "$root/config.php";
if (!preg_match('/scratch/i', (string) $mysqli->query('SELECT DATABASE()')->fetch_row()[0])) { exit(2); }
$mysqli->query("SET SESSION sql_mode=''");
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$q = fn (string $s) => $mysqli->query($s);
$one = fn (string $s) => ($r = $mysqli->query($s)) ? ($r->fetch_row()[0] ?? null) : null;
$enc = fn (string $v) => 'ENC:' . base64_encode($v);
$run = function (string $handler, array $post) use ($root): array {
    $env = ['DS35_CASE' => $handler, 'DS35_SPEC' => json_encode(['handler' => $handler, 'post' => $post]), 'RIVETIT_TEST_DB' => '1', 'RIVETIT_TEST_DB_NAME' => (string) getenv('RIVETIT_TEST_DB_NAME'), 'PATH' => (string) getenv('PATH')] + rivetitTestRedisEnv();
    $p = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); proc_close($p);
    $j = json_decode($out, true);
    if (!is_array($j)) { echo "  (child output: " . substr($out . $err, 0, 400) . ")\n"; return ['flash' => []]; }
    return $j;
};

// ---- UniFi
$q('DELETE FROM unifi_integrations');
$q("INSERT INTO unifi_integrations SET id=1, name='C', type='local', host='unifi.lan', port=8443, verify_ssl=1, api_key_enc='" . $enc('KEY1') . "', enabled=1, created_by=1");
$base = ['save_unifi_integration' => '1', 'integration_id' => '1', 'integration_name' => 'C', 'integration_type' => 'local', 'integration_host' => 'unifi.lan', 'integration_port' => '8443', 'integration_enabled' => '1', 'integration_verify_ssl' => '1', 'integration_api_key' => ''];
$run('settings_unifi', ['integration_name' => 'Renamed'] + $base);
$ok($one('SELECT api_key_enc FROM unifi_integrations WHERE id=1') === $enc('KEY1') && $one('SELECT enabled FROM unifi_integrations WHERE id=1') === '1', 'UniFi: same host, blank key -> stored key kept, still enabled');
$r = $run('settings_unifi', ['integration_host' => 'evil.example'] + $base);
$ok($one('SELECT api_key_enc FROM unifi_integrations WHERE id=1') === '' && $one('SELECT enabled FROM unifi_integrations WHERE id=1') === '0', 'UniFi: other host, blank key -> stored key removed and connection switched off');
$ok(isset($r['flash'][0]) && $r['flash'][0][1] === 'warning', 'UniFi: the administrator is told to enter the key again');
$q("UPDATE unifi_integrations SET api_key_enc='" . $enc('KEY1') . "', enabled=1, host='unifi.lan', port=8443");
$run('settings_unifi', ['integration_port' => '9443'] + $base);
$ok($one('SELECT api_key_enc FROM unifi_integrations WHERE id=1') === '', 'UniFi: other port -> key removed');
$q("UPDATE unifi_integrations SET api_key_enc='" . $enc('KEY1') . "', enabled=1, host='unifi.lan', port=8443");
$run('settings_unifi', ['integration_host' => 'evil.example', 'integration_api_key' => 'NEWKEY'] + $base);
$ok($one('SELECT api_key_enc FROM unifi_integrations WHERE id=1') === $enc('NEWKEY') && $one('SELECT host FROM unifi_integrations WHERE id=1') === 'evil.example', 'UniFi: other host with a newly typed key -> the new key is stored');
$q("UPDATE unifi_integrations SET api_key_enc='" . $enc('KEY1') . "', enabled=1, host='unifi.lan', port=8443, type='local'");
$run('settings_unifi', ['integration_type' => 'cloud'] + $base);
$ok($one('SELECT api_key_enc FROM unifi_integrations WHERE id=1') === '', 'UniFi: local -> cloud type change, blank key -> key removed');

// ---- Mailbox (IMAP)
$q('DELETE FROM mailboxes');
$q("INSERT INTO mailboxes SET mailbox_id=1, mailbox_name='M', mailbox_email='m@x.test', mailbox_type='standard_imap', mailbox_imap_host='imap.x.test', mailbox_imap_port=993, mailbox_imap_encryption='ssl', mailbox_imap_username='m@x.test', mailbox_imap_password_enc='" . $enc('PW') . "', mailbox_active=1");
$mb = ['edit_mailbox' => '1', 'mailbox_id' => '1', 'mailbox_name' => 'M', 'mailbox_email' => 'm@x.test', 'mailbox_type' => 'standard_imap', 'mailbox_imap_host' => 'imap.x.test', 'mailbox_imap_port' => '993', 'mailbox_imap_encryption' => 'ssl', 'mailbox_imap_username' => 'm@x.test', 'mailbox_imap_password' => '', 'mailbox_active' => '1'];
$run('mailbox', ['mailbox_name' => 'Renamed'] + $mb);
$ok($one('SELECT mailbox_imap_password_enc FROM mailboxes WHERE mailbox_id=1') === $enc('PW') && $one('SELECT mailbox_active FROM mailboxes WHERE mailbox_id=1') === '1', 'Mailbox: same server, blank password -> kept');
$run('mailbox', ['mailbox_imap_host' => 'imap.evil.test'] + $mb);
$ok($one('SELECT mailbox_imap_password_enc FROM mailboxes WHERE mailbox_id=1') === null && $one('SELECT mailbox_active FROM mailboxes WHERE mailbox_id=1') === '0', 'Mailbox: other IMAP host, blank password -> password removed, mailbox off');
$q("UPDATE mailboxes SET mailbox_imap_password_enc='" . $enc('PW') . "', mailbox_imap_host='imap.x.test', mailbox_active=1");
$run('mailbox', ['mailbox_imap_username' => 'other@x.test'] + $mb);
$ok($one('SELECT mailbox_imap_password_enc FROM mailboxes WHERE mailbox_id=1') === null, 'Mailbox: other account user name -> password removed');
$q("UPDATE mailboxes SET mailbox_imap_password_enc='" . $enc('PW') . "', mailbox_imap_username='m@x.test'");
$run('mailbox', ['mailbox_imap_host' => 'imap.evil.test', 'mailbox_imap_password' => 'NEWPW'] + $mb);
$ok($one('SELECT mailbox_imap_password_enc FROM mailboxes WHERE mailbox_id=1') === $enc('NEWPW'), 'Mailbox: other host with a typed password -> stored');

// ---- Teams bot (chat settings)
$q("UPDATE settings SET config_teams_app_id='11111111-1111-1111-1111-111111111111', config_teams_tenant_id='22222222-2222-2222-2222-222222222222', config_teams_app_secret='" . $enc('TSECRET') . "', config_teams_bot_enabled=1 WHERE company_id=1");
$chat = ['save_chat_settings' => '1', 'config_teams_app_id' => '11111111-1111-1111-1111-111111111111', 'config_teams_tenant_id' => '22222222-2222-2222-2222-222222222222', 'config_teams_bot_enabled' => '1'];
$run('settings_chat', $chat);
$ok($one('SELECT config_teams_app_secret FROM settings WHERE company_id=1') === $enc('TSECRET') && $one('SELECT config_teams_bot_enabled FROM settings WHERE company_id=1') === '1', 'Teams: same app and tenant -> secret kept');
$run('settings_chat', ['config_teams_tenant_id' => '33333333-3333-3333-3333-333333333333'] + $chat);
$ok($one('SELECT config_teams_app_secret FROM settings WHERE company_id=1') === '' && $one('SELECT config_teams_bot_enabled FROM settings WHERE company_id=1') === '0', 'Teams: other tenant, no new secret -> secret removed, bot off');
$q("UPDATE settings SET config_teams_app_secret='" . $enc('TSECRET') . "', config_teams_tenant_id='22222222-2222-2222-2222-222222222222', config_teams_bot_enabled=1 WHERE company_id=1");
$run('settings_chat', ['config_teams_app_id' => '44444444-4444-4444-4444-444444444444', 'config_teams_app_secret' => 'NewSecretValue1'] + $chat);
$ok($one('SELECT config_teams_app_secret FROM settings WHERE company_id=1') === $enc('NewSecretValue1'), 'Teams: other app id with a typed secret -> new secret stored');

// ---- Okta (workflow settings)
$q("UPDATE settings SET config_lifecycle_okta_domain='acme.okta.com', config_lifecycle_okta_token='" . $enc('OKTA') . "', config_lifecycle_okta_actions=1 WHERE company_id=1");
$ok_ = ['save_okta_settings' => '1', 'okta_domain' => 'acme.okta.com', 'lifecycle_okta_actions' => '1', 'okta_token' => ''];
$run('employee_workflow_templates', $ok_);
$ok($one('SELECT config_lifecycle_okta_token FROM settings WHERE company_id=1') === $enc('OKTA'), 'Okta: same domain -> token kept');
$run('employee_workflow_templates', ['okta_domain' => 'attacker.okta.com'] + $ok_);
$ok($one('SELECT config_lifecycle_okta_token FROM settings WHERE company_id=1') === null && $one('SELECT config_lifecycle_okta_actions FROM settings WHERE company_id=1') === '0', 'Okta: other domain, no new token -> token removed, actions off');
$q("UPDATE settings SET config_lifecycle_okta_domain='acme.okta.com', config_lifecycle_okta_token='" . $enc('OKTA') . "', config_lifecycle_okta_actions=1 WHERE company_id=1");
$run('employee_workflow_templates', ['okta_domain' => 'attacker.okta.com', 'okta_token' => 'NEWTOKEN'] + $ok_);
$ok($one('SELECT config_lifecycle_okta_token FROM settings WHERE company_id=1') === $enc('NEWTOKEN'), 'Okta: other domain with a typed token -> stored');

// ---- Microsoft / Entra / Intune integration
$q('DELETE FROM microsoft_integrations');
$q("INSERT INTO microsoft_integrations SET microsoft_integration_id=1, tenant_id='t-1', client_id='c-1', client_secret_enc='" . $enc('MSSECRET') . "', enabled=1, intune_sync_enabled=1, directory_sync_enabled=1");
$ms = ['save_microsoft_integration' => '1', 'tenant_id' => 't-1', 'client_id' => 'c-1', 'enabled' => '1', 'intune_sync_enabled' => '1', 'directory_sync_enabled' => '1', 'client_secret' => ''];
$run('settings_directory_sync', $ms);
$ok($one('SELECT client_secret_enc FROM microsoft_integrations WHERE microsoft_integration_id=1') === $enc('MSSECRET'), 'Microsoft: same tenant and app -> secret kept');
$run('settings_directory_sync', ['tenant_id' => 't-evil'] + $ms);
$ok($one('SELECT client_secret_enc FROM microsoft_integrations WHERE microsoft_integration_id=1') === null && $one('SELECT enabled FROM microsoft_integrations WHERE microsoft_integration_id=1') === '0', 'Microsoft: other tenant, no new secret -> secret removed, integration off');
$q("UPDATE microsoft_integrations SET tenant_id='t-1', client_id='c-1', client_secret_enc='" . $enc('MSSECRET') . "', enabled=1");
$run('settings_directory_sync', ['client_id' => 'c-evil'] + $ms);
$ok($one('SELECT client_secret_enc FROM microsoft_integrations WHERE microsoft_integration_id=1') === null, 'Microsoft: other application id -> secret removed');
$q("UPDATE microsoft_integrations SET tenant_id='t-1', client_id='c-1', client_secret_enc='" . $enc('MSSECRET') . "', enabled=1");
$run('settings_directory_sync', ['tenant_id' => 't-2', 'client_secret' => 'NEWSEC'] + $ms);
$ok($one('SELECT client_secret_enc FROM microsoft_integrations WHERE microsoft_integration_id=1') === $enc('NEWSEC'), 'Microsoft: other tenant with a typed secret -> stored');

// ---- Odoo SSO secret follows the server
$q('DELETE FROM odoo_integrations');
$q("INSERT INTO odoo_integrations SET odoo_integration_id=1, base_url='https://odoo.example.com', database_name='db1', username='u', api_key_enc='" . $enc('K') . "', enabled=1, sso_enabled=1, sso_secret_enc='" . $enc(str_repeat('s', 40)) . "'");
$od = ['save_odoo_integration' => '1', 'base_url' => 'https://odoo.example.com', 'database_name' => 'db2', 'username' => 'u', 'api_key' => 'K2', 'enabled' => '1', 'api_protocol' => 'auto'];
$run('settings_directory_sync', $od);
$ok($one('SELECT sso_secret_enc FROM odoo_integrations WHERE odoo_integration_id=1') === '' && $one('SELECT sso_enabled FROM odoo_integrations WHERE odoo_integration_id=1') === '0', 'Odoo: server/database changed -> the dedicated SSO secret is removed and SSO switched off');

// ---- ManageEngine MDM
$q('DELETE FROM manageengine_mdm_integrations');
$q("INSERT INTO manageengine_mdm_integrations SET id=1, edition='onprem', enabled=1, server_url='https://8.8.8.8', api_key_enc='" . $enc('MDMKEY') . "'");
$me = ['save_mdm_connection' => '1', 'edition' => 'onprem', 'enabled' => '1', 'server_url' => 'https://8.8.8.8', 'api_key' => '', 'tls_verify' => '1'];
$run('settings_manageengine_mdm', $me);
$ok($one('SELECT api_key_enc FROM manageengine_mdm_integrations WHERE id=1') === $enc('MDMKEY') && $one('SELECT enabled FROM manageengine_mdm_integrations WHERE id=1') === '1', 'ManageEngine: same server -> API key kept');
$run('settings_manageengine_mdm', ['server_url' => 'https://1.1.1.1'] + $me);
$ok($one('SELECT api_key_enc FROM manageengine_mdm_integrations WHERE id=1') === null && $one('SELECT enabled FROM manageengine_mdm_integrations WHERE id=1') === '0', 'ManageEngine: other server, no new key -> key removed and integration off');
$q("UPDATE manageengine_mdm_integrations SET api_key_enc='" . $enc('MDMKEY') . "', server_url='https://8.8.8.8', enabled=1");
$run('settings_manageengine_mdm', ['server_url' => 'https://1.1.1.1', 'api_key' => 'NEWMDM'] + $me);
$ok($one('SELECT api_key_enc FROM manageengine_mdm_integrations WHERE id=1') === $enc('NEWMDM'), 'ManageEngine: other server with a typed key -> stored');
$q("UPDATE manageengine_mdm_integrations SET edition='cloud', data_center='us', client_id='cid', client_secret_enc='" . $enc('CS') . "', refresh_token_enc='" . $enc('RT') . "', api_key_enc=NULL, server_url='', enabled=1");
$cl = ['save_mdm_connection' => '1', 'edition' => 'cloud', 'enabled' => '1', 'data_center' => 'us', 'client_id' => 'cid', 'client_secret' => '', 'refresh_token' => ''];
$run('settings_manageengine_mdm', $cl);
$ok($one('SELECT client_secret_enc FROM manageengine_mdm_integrations WHERE id=1') === $enc('CS') && $one('SELECT refresh_token_enc FROM manageengine_mdm_integrations WHERE id=1') === $enc('RT'), 'ManageEngine cloud: same client and data center -> secret and refresh token kept');
$run('settings_manageengine_mdm', ['client_id' => 'other-client'] + $cl);
$ok($one('SELECT client_secret_enc FROM manageengine_mdm_integrations WHERE id=1') === null && $one('SELECT refresh_token_enc FROM manageengine_mdm_integrations WHERE id=1') === null && $one('SELECT enabled FROM manageengine_mdm_integrations WHERE id=1') === '0', 'ManageEngine cloud: other client id -> secret and refresh token removed, integration off');

// ---- Mail OAuth app (tenant / client)
$q("UPDATE settings SET config_mail_oauth_client_id='app-1', config_mail_oauth_tenant_id='ten-1', config_mail_oauth_client_secret='" . $enc('MAILSEC') . "', config_mail_oauth_refresh_token='" . $enc('RTK') . "' WHERE company_id=1");
$mo = ['oauth_connect_microsoft_mail' => '1', 'config_imap_provider' => 'microsoft_oauth', 'config_imap_username' => 'x@x.test', 'config_mail_oauth_client_id' => 'app-1', 'config_mail_oauth_tenant_id' => 'ten-1'];
$run('settings_mail', $mo);
$ok($one('SELECT config_mail_oauth_client_secret FROM settings WHERE company_id=1') === $enc('MAILSEC'), 'Mail OAuth: same tenant and app -> secret kept');
$run('settings_mail', ['config_mail_oauth_tenant_id' => 'ten-evil'] + $mo);
$ok($one('SELECT config_mail_oauth_client_secret FROM settings WHERE company_id=1') === null && $one('SELECT config_mail_oauth_refresh_token FROM settings WHERE company_id=1') === null, 'Mail OAuth: other tenant, nothing retyped -> secret and refresh token removed');

// ---- S3 offsite storage + restore-drill database
$q("UPDATE settings SET config_backup_s3_endpoint='https://s3.mine.example', config_backup_s3_region='us-east-1', config_backup_s3_bucket='b', config_backup_s3_secret_key='" . $enc('S3SEC') . "', config_backup_s3_enabled=1 WHERE company_id=1");
$s3 = ['save_backup_s3_settings' => '1', 'config_backup_s3_enabled' => '1', 'config_backup_s3_endpoint' => 'https://s3.mine.example', 'config_backup_s3_region' => 'us-east-1', 'config_backup_s3_bucket' => 'b', 'config_backup_s3_access_key' => 'AK', 'config_backup_s3_secret_key' => ''];
$run('backup', $s3);
$ok($one('SELECT config_backup_s3_secret_key FROM settings WHERE company_id=1') === $enc('S3SEC') && $one('SELECT config_backup_s3_enabled FROM settings WHERE company_id=1') === '1', 'S3: same endpoint -> secret key kept');
$run('backup', ['config_backup_s3_endpoint' => 'https://s3.attacker.example'] + $s3);
$ok($one('SELECT config_backup_s3_secret_key FROM settings WHERE company_id=1') === null && $one('SELECT config_backup_s3_enabled FROM settings WHERE company_id=1') === '0', 'S3: other endpoint, no new key -> key removed and offsite copies off');
$q("UPDATE settings SET config_backup_s3_endpoint='', config_backup_s3_region='us-east-1', config_backup_s3_secret_key='" . $enc('S3SEC') . "', config_backup_s3_enabled=1 WHERE company_id=1");
$run('backup', ['config_backup_s3_endpoint' => '', 'config_backup_s3_region' => 'eu-west-1'] + $s3);
$ok($one('SELECT config_backup_s3_secret_key FROM settings WHERE company_id=1') === null, 'S3: AWS region change (other regional host) -> key removed');
$q("UPDATE settings SET config_backup_s3_endpoint='https://s3.mine.example', config_backup_s3_region='us-east-1', config_backup_s3_secret_key='" . $enc('S3SEC') . "', config_backup_s3_enabled=1 WHERE company_id=1");
$r = $run('backup', ['backup_s3_test' => '1', 'config_backup_s3_bucket' => 'b', 'config_backup_s3_endpoint' => 'https://s3.attacker.example', 'config_backup_s3_region' => 'us-east-1', 'config_backup_s3_access_key' => 'AK', 'config_backup_s3_secret_key' => '']);
$ok(isset($r['flash'][0]) && str_contains($r['flash'][0][0], 'saved secret key is not used'), 'S3 test: a different endpoint never gets the saved key (refused before any request)');

$q("DELETE FROM recovery_settings");
$q("INSERT INTO recovery_settings (setting_key, setting_value) VALUES ('drill_db_host','db1.lan'),('drill_db_user','drill'),('drill_db_pass','" . $enc('DRILLPW') . "'),('drill_enabled','1')");
$rc = ['save_recovery_settings' => '1', 'drill_enabled' => '1', 'drill_db_host' => 'db1.lan', 'drill_db_user' => 'drill', 'drill_db_pass' => ''];
$run('backup_recovery', $rc);
$ok($one("SELECT setting_value FROM recovery_settings WHERE setting_key='drill_db_pass'") === $enc('DRILLPW'), 'Restore drill: same host/user -> password kept');
$run('backup_recovery', ['drill_db_host' => 'db2.attacker'] + $rc);
$ok($one("SELECT setting_value FROM recovery_settings WHERE setting_key='drill_db_pass'") === '' && $one("SELECT setting_value FROM recovery_settings WHERE setting_key='drill_enabled'") === '0', 'Restore drill: other host, no new password -> password removed and drill off');

// wiring of the earlier handlers (round 2) is checked by tests/integration_retarget_ds35.php
exit($f ? 1 : 0);
