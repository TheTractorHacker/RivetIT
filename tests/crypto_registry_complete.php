<?php
/*
 * Everything sealed under the key file must be in ITFlow\Crypto\ColumnRegistry: the rewrap moves what is listed there, and "retire"
 * counts what is listed there. No database needed.
 *   php tests/crypto_registry_complete.php
 */
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

use ITFlow\Crypto\ColumnRegistry;

$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$registry = ColumnRegistry::byName();

// 1. Every column of the schema (ours and RivetCore's) whose name says it holds a secret is registered, or listed here with why not.
$notUnderTheKeyFile = [
    // hashes, ids, names and states: nothing to open
    'api_keys.api_key_allowed_ips', 'api_keys.api_key_name', 'api_passkey_challenges.challenge_token', 'api_tokens.token_name',
    'api_tokens.token_fcm_token', 'accounting_entity_map.map_remote_sync_token', 'endpoint_agent_build.token_status',
    'endpoint_agent_enroll_attempts.token_selector', 'integration_client_secrets.secret_hash', 'integration_tokens.token_ip',
    'integration_tokens.token_scope', 'mcp_oauth_tokens.token_kind', 'microsoft_integrations.secret_expiry_source',
    'portal_api_tokens.token_name', 'quality_settings.qs_token_url', 'users.user_password', 'users.user_password_reset_token',
    // random values stored as they are
    'api_keys.api_key_secret', 'remember_tokens.remember_token_token', 'ticket_outtake_forms.outtake_sign_token', 'ticket_worksheets.worksheet_sign_token',
    // sealed under another key: the vault's (scripts/rewrap_cli.php --vault), an API token or key, a user's own, or the config.php key
    'api_keys.api_key_decrypt_hash', 'api_tokens.token_enc_dek', 'api_tokens.token_enc_master_key',
    'credential_restore_staging.credential_otp_secret', 'credential_restore_staging.credential_password',
    'credential_versions.version_previous_password_enc', 'credential_versions.version_previous_username_enc',
    'credentials.credential_otp_secret', 'credentials.credential_password', 'users.user_outlook_access_token',
    'users.user_outlook_refresh_token', 'users.user_passkey_enc_ciphertext', 'users.user_passkey_enc_iv',
];
$sql = (string) file_get_contents("$root/db.sql");
$core = $root . '/vendor/rivet/rivet-core/src';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($core, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'php' && str_contains($code = (string) file_get_contents($f->getPathname()), 'CREATE TABLE')) {
        $sql .= "\n" . $code;
    }
}
preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`\s*\((.*?)\n\s*\)/s', $sql, $tables, PREG_SET_ORDER);
$found = [];
foreach ($tables as [, $table, $body]) {
    preg_match_all('/^\s*`(\w+)`\s+(?:var(?:char|binary)|(?:tiny|medium|long)?(?:text|blob))\b/mi', $body, $cols);
    foreach ($cols[1] as $c) {
        if (preg_match('/(_enc($|_)|_sealed|_wrap|secret|token|passphrase|private_key|_pass$|password|api_key)/', $c)) {
            $found["$table.$c"] = true;
        }
    }
}
$ok(count($found) > 80 && isset($found['security_integration.secrets_enc'], $found['settings.config_vault_dek_wrap']), 'the schema scan sees both schemas (' . count($found) . ' columns)');
$missing = array_values(array_diff(array_keys($found), array_keys($registry), $notUnderTheKeyFile));
$ok($missing === [], 'every secret column is registered or listed as not under the key file' . ($missing ? ': ' . implode(', ', $missing) : ''));
$both = array_values(array_intersect(array_keys($registry), $notUnderTheKeyFile));
$ok($both === [], 'no column is in both lists' . ($both ? ': ' . implode(', ', $both) : ''));

// 2. How often each file seals. A new seal, in a new file or in one listed here, fails until someone has looked at where it is stored:
//    register the column in ColumnRegistry (whatever its name ends in: _enc, _key, _value, _url, _json), then change the number.
$known = [
    '.' => [
        'admin/database_updates.php' => 1,
        'admin/oauth_microsoft_mail_callback.php' => 2,
        'admin/post/ai_provider.php' => 2,
        'admin/post/backup.php' => 2,
        'admin/post/backup_recovery.php' => 1,
        'admin/post/employee_workflow_templates.php' => 1,
        'admin/post/identity_provider.php' => 2,
        'admin/post/mailbox.php' => 4,
        'admin/post/settings_calendar_sync.php' => 1,
        'admin/post/settings_chat.php' => 1,
        'admin/post/settings_comet.php' => 3,
        'admin/post/settings_directory_sync.php' => 4,
        'admin/post/settings_endpoint_agent.php' => 1,
        'admin/post/settings_mail.php' => 12,
        'admin/post/settings_manageengine_mdm.php' => 3,
        'admin/post/settings_redis.php' => 1,
        'admin/post/settings_rmm.php' => 4,
        'admin/post/settings_security.php' => 1,
        'admin/post/settings_unifi.php' => 2,
        'admin/post/settings_webhooks.php' => 1,
        'cron/mail_queue.php' => 2,
        'cron/ticket_email_parser.php' => 2,
        'functions.php' => 2,
        'includes/rmm_agent_build.php' => 1,
        'includes/security_crypto.php' => 5,
        'src/Audit/AuditService.php' => 1,
        'src/Core/Adapter/Endpoint/EndpointSecretBox.php' => 1,
        'src/Core/Adapter/Security/SecurityEnvelope.php' => 1,
        'src/Crypto/FamilyReencryptor.php' => 1,
        'src/Crypto/VaultV3.php' => 3,
        'src/Integration/IntegrationAuth.php' => 1,
        'src/Integrations/ManageEngine/MysqliMdmTokenStore.php' => 1,
        'src/Integrations/Microsoft/MysqliGraphTokenCache.php' => 1,
        'src/KB/MediaToken.php' => 1,
        'src/Oidc/KeyStore.php' => 1,
        'src/Platform/Nightly.php' => 1,
        'src/Quality/QualityConfig.php' => 1,
        'src/Training/Settings/SettingsService.php' => 1,
        'src/Webhooks/DestinationConfig.php' => 1,
        'src/Workflow/LiveActionGateway.php' => 1,
    ],
    'vendor/rivet/rivet-core/src' => [
        'Automation/AutomationRuleStore.php' => 5,   // automation_rule secret_enc: not live in RivetIT (checked below)
        'Crypto/Envelope.php' => 1,
        'Crypto/SettingsVault.php' => 2,
        'Crypto/VaultCipher.php' => 3,
        'Crypto/VaultKeyWrap.php' => 2,
        'Rmm/Admin/RmmAdmin.php' => 1,
        'Rmm/Crypto/Signer.php' => 1,
        'Rmm/Deploy/PackageParams.php' => 1,
        'Rmm/Fields/CustomFieldService.php' => 1,
        'Rmm/Job/JobExtras.php' => 1,
        'Rmm/Store/DataStoreSwitch.php' => 1,
        'Security/SecurityIntegrationStore.php' => 1,
    ],
];
$seal = '/encryptSetting\(|encryptTotp(Seed)?\(|->seal\(|(box|envelope|secretBox|vault)(\(\))?->encrypt\(|SettingsCrypto::encrypt\(/i';
$appDirs = ['admin', 'agent', 'api', 'client', 'cron', 'guest', 'includes', 'kiosk', 'post', 'scripts', 'setup', 'src'];
foreach ($known as $base => $expected) {
    $dir = $base === '.' ? $root : "$root/$base";
    $files = $base === '.' ? glob("$root/*.php") : [];
    foreach ($base === '.' ? array_filter($appDirs, static fn ($d) => is_dir("$root/$d")) : [''] as $sub) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(rtrim("$dir/$sub", '/'), FilesystemIterator::SKIP_DOTS)) as $f) {
            $files[] = $f->getPathname();
        }
    }
    $got = [];
    foreach ($files as $path) {
        $rel = substr($path, strlen($dir) + 1);
        if (!str_ends_with($rel, '.php') || str_starts_with($rel, 'Testing/')) continue;
        $code = '';
        foreach (token_get_all((string) file_get_contents($path)) as $t) {   // comments and strings only talk about sealing
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) continue;
            $code .= is_array($t) ? $t[1] : $t;
        }
        $n = preg_match_all($seal, (string) preg_replace('/function\s+\w+\s*\(/', 'function(', $code));
        if ($n) $got[$rel] = $n;
    }
    $diff = [];
    foreach ($got + $expected as $rel => $unused) {
        if (($got[$rel] ?? 0) !== ($expected[$rel] ?? 0)) $diff[] = "$rel: " . ($expected[$rel] ?? 0) . ' -> ' . ($got[$rel] ?? 0);
    }
    $ok(count($got) > 8 && $diff === [], 'every seal in ' . ($base === '.' ? 'the app' : 'RivetCore') . ' has been looked at' . ($diff ? ': ' . implode(', ', $diff) : ''));
}
$automation = [];
foreach ($appDirs as $sub) {
    foreach (is_dir("$root/$sub") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$sub", FilesystemIterator::SKIP_DOTS)) : [] as $f) {
        if ($f->getExtension() === 'php' && preg_match('/new\s+[\\\w]*AutomationRuleStore\b/', (string) file_get_contents($f->getPathname()))) $automation[] = $f->getPathname();
    }
}
$ok($automation === [], "RivetCore's AutomationRuleStore is not used (its secret_enc would need a registry entry first)");

// 3. Values sealed under a context of their own open only if the registry uses the same one.
preg_match("/RIVET_AGENT_BUILD_CONTEXT = '([^']+)'/", (string) file_get_contents("$root/includes/rmm_agent_build.php"), $m);
$ok($registry['endpoint_agent_build.gh_token']->contextFor('1') === 'settings|' . ($m[1] ?? ''), 'the agent build token keeps its context');
$ok($registry['settings.config_vault_dek_wrap']->contextFor('1') === 'vault-dek|' . \ITFlow\Crypto\VaultV3::WRAP_CONTEXT, 'the vault data key keeps its context');
$ok($registry['security_integration.secrets_enc']->contextFor('[3,"x"]') === \RivetCore\Security\SecurityIntegrationStore::context(3, 'x'), 'a security integration keeps its context');

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
