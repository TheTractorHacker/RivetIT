<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * Rewrap and retire: the rewrap moves every value sealed under the key file, and a key is retired only when nothing is left on it.
 * Scratch database only (tests/support/security_lib.php); the keys are a throwaway file of its own.
 */
require __DIR__ . '/support/security_lib.php';

use ITFlow\Crypto\KeyAdmin;
use ITFlow\Crypto\KeyStore;
use ITFlow\Crypto\RewrapService;
use ITFlow\Crypto\SettingsCrypto;
use ITFlow\Crypto\VaultV3;

$tmp = sys_get_temp_dir() . '/retire_vault_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
register_shutdown_function(static function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
$GLOBALS['config_keyfile'] = "$tmp/keys.json";
$GLOBALS['config_settings_enc_key'] = bin2hex(random_bytes(32));
KeyStore::reset();
KeyAdmin::generate("$tmp/keys.json", true);
$first = (string) KeyStore::load()->ring->activeKid();

$one = static function (string $sql, string $value) use ($db) { $s = $db->prepare($sql); $s->bind_param('s', $value); $s->execute(); $s->close(); };
$one('UPDATE settings SET config_vault_canonical_key = ? WHERE company_id = 1', encryptSetting('0123456789abcdef', 'settings.vault_canonical_key'));
$db->query('UPDATE settings SET config_vault_dek_wrap = NULL WHERE company_id = 1');
$ok(VaultV3::prepare($db)['status'] === 'created', 'the vault data key is prepared the way an install does it');
VaultV3::forget();
$dek = VaultV3::instanceDek($db);
$one('UPDATE settings SET config_lifecycle_okta_token = ? WHERE company_id = 1', encryptSetting('okta-value'));
$db->query('INSERT IGNORE INTO endpoint_agent_build (id) VALUES (1)');
$one('UPDATE endpoint_agent_build SET gh_token = ? WHERE id = 1', encryptSetting('build-value', 'agent_build.github_token'));
$ctx = \RivetCore\Security\SecurityIntegrationStore::context(0, 'wazuh');
$one("INSERT INTO security_integration (client_id, provider, enabled, secrets_enc, created_at, updated_at) VALUES (0, 'wazuh', 1, ?, NOW(), NOW())", SettingsCrypto::vault()->envelope()->seal('integration-value', $ctx));
$stored = static fn (string $sql): string => (string) ($db->query($sql)->fetch_row()[0] ?? '');
$all = [
    'the vault data key' => 'SELECT config_vault_dek_wrap FROM settings WHERE company_id = 1',
    'the Okta token' => 'SELECT config_lifecycle_okta_token FROM settings WHERE company_id = 1',
    'the agent build token' => 'SELECT gh_token FROM endpoint_agent_build WHERE id = 1',
    'the integration secret' => "SELECT secrets_enc FROM security_integration WHERE client_id = 0 AND provider = 'wazuh'",
];
foreach ($all as $what => $sql) { $ok(str_starts_with($stored($sql), "v3:$first:"), "$what is sealed with the first key"); }

KeyAdmin::addKey(true);
$second = (string) KeyStore::load()->ring->activeKid();
$uses = static function () use ($db, $first): int { return (int) ((new RewrapService($db))->inventory()['totals']["v3:$first"] ?? 0); };
$ok($uses() >= 4, 'all four are counted as uses of the old key (' . $uses() . ')');
$refused = static function (array $usage, bool $force) use ($first): string { try { KeyAdmin::retire($first, $usage, $force); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };
$ok(str_contains($refused([], false), 'vault'), 'retire is refused while the vault data key is on the key, whatever the caller counted');
$ok(str_contains($refused([], true), 'vault'), 'also with force');
$ok(KeyStore::load()->ring->has($first), 'the key is still there');

(new RewrapService($db))->run();
KeyStore::reset();
foreach ($all as $what => $sql) { $ok(str_starts_with($stored($sql), "v3:$second:"), "the rewrap moved $what"); }
$ok($uses() === 0, 'nothing is left on the old key (' . $uses() . ')');
$ok($refused([], false) === '', 'then the old key is retired');
VaultV3::forget();
$ok($dek !== null && VaultV3::instanceDek($db) === $dek, 'the vault data key still opens, and is the same one');
$ok(decryptSetting($stored($all['the Okta token'])) === 'okta-value' && decryptSetting($stored($all['the agent build token']), 'agent_build.github_token') === 'build-value', 'both tokens open');
$ok(SettingsCrypto::vault()->envelope()->open($stored($all['the integration secret']), $ctx) === 'integration-value', 'the integration secret opens');

exit($fails === 0 ? 0 : 1);
