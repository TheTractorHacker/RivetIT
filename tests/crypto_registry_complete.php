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

// 2. A new file that seals anything has to be looked at: register what it writes, then add it here.
$seals = [
    'admin/database_updates.php', 'admin/oauth_microsoft_mail_callback.php', 'admin/post/ai_provider.php', 'admin/post/backup.php',
    'admin/post/backup_recovery.php', 'admin/post/employee_workflow_templates.php', 'admin/post/identity_provider.php',
    'admin/post/mailbox.php', 'admin/post/quality.php', 'admin/post/settings_calendar_sync.php', 'admin/post/settings_chat.php',
    'admin/post/settings_comet.php', 'admin/post/settings_directory_sync.php', 'admin/post/settings_endpoint_agent.php',
    'admin/post/settings_mail.php', 'admin/post/settings_manageengine_mdm.php', 'admin/post/settings_redis.php',
    'admin/post/settings_rmm.php', 'admin/post/settings_security.php', 'admin/post/settings_unifi.php',
    'admin/post/settings_webhooks.php', 'cron/mail_queue.php', 'cron/ticket_email_parser.php', 'functions.php',
    'includes/rmm_agent_build.php', 'includes/rmm_bootstrap.php', 'includes/rmm_store_cli_bootstrap.php', 'includes/security_crypto.php',
    'scripts/setup_cli.php', 'setup/index.php', 'src/Chat/ChatSettings.php', 'src/Core/Adapter/Endpoint/EndpointSecretBox.php',
    'src/Core/Adapter/Security/SecurityEnvelope.php', 'src/Crypto/', 'src/Integration/IntegrationAuth.php',
    'src/Integrations/ManageEngine/MysqliMdmTokenStore.php', 'src/Integrations/Microsoft/MysqliGraphTokenCache.php',
    'src/KB/MediaToken.php', 'src/Oidc/KeyStore.php', 'src/Quality/QualityConfig.php', 'src/Recovery/RecoverySettings.php',
    'src/Training/Settings/SettingsService.php', 'src/Webhooks/DestinationConfig.php', 'src/Workflow/LiveActionGateway.php',
];
$new = [];
foreach (['admin', 'agent', 'api', 'client', 'cron', 'guest', 'includes', 'kiosk', 'plugins_local', 'post', 'scripts', 'setup', 'src', '.'] as $dir) {
    if (!is_dir("$root/$dir")) continue;
    $files = $dir === '.' ? new ArrayIterator(array_map(static fn ($p) => new SplFileInfo($p), glob("$root/*.php")))
        : new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($files as $f) {
        if ($f->getExtension() !== 'php') continue;
        $rel = ltrim(str_replace([$root . '/./', $root . '/'], '', $f->getPathname()), '/');
        if (!preg_match('/encryptSetting\(|encryptTotp(Seed)?\(|->seal\(|(box|envelope|secretBox)(\(\))?->encrypt\(|SettingsCrypto::encrypt\(/i', (string) file_get_contents($f->getPathname()))) continue;
        if (in_array($rel, $seals, true) || str_starts_with($rel, 'src/Crypto/') || in_array($rel, ['src/Audit/AuditService.php', 'src/Platform/Nightly.php'], true)) continue;
        $new[] = $rel;
    }
}
$ok($new === [], 'no unreviewed file seals a secret' . ($new ? ': ' . implode(', ', $new) : ''));

// 3. Values sealed under a context of their own open only if the registry uses the same one.
preg_match("/RIVET_AGENT_BUILD_CONTEXT = '([^']+)'/", (string) file_get_contents("$root/includes/rmm_agent_build.php"), $m);
$ok($registry['endpoint_agent_build.gh_token']->contextFor('1') === 'settings|' . ($m[1] ?? ''), 'the agent build token keeps its context');
$ok($registry['settings.config_vault_dek_wrap']->contextFor('1') === 'vault-dek|' . \ITFlow\Crypto\VaultV3::WRAP_CONTEXT, 'the vault data key keeps its context');
$ok($registry['security_integration.secrets_enc']->contextFor('[3,"x"]') === \RivetCore\Security\SecurityIntegrationStore::context(3, 'x'), 'a security integration keeps its context');

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
