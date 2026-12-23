<?php

/*
 * Which stored secrets can the app open? Run by deploy/keys.sh as the WEB USER, before and after a change of the key file:
 *   php key_check.php <app dir> [<key file to use instead>]
 * It prints ids and results only, never a key or a secret, and changes nothing.
 */

if (PHP_SAPI !== 'cli' || $argc < 2) {
    exit(1);
}
$app = $argv[1];
chdir($app);
require $app . '/config.php';
require $app . '/vendor/autoload.php';
require $app . '/functions.php';

use ITFlow\Crypto\KeyStore;
use ITFlow\Crypto\RewrapService;
use ITFlow\Crypto\SettingsCrypto;

echo 'PATH ', (string) KeyStore::path(), "\n";
if (($argv[2] ?? '') !== '') {
    $GLOBALS['config_keyfile'] = $argv[2];
}
$state = KeyStore::load();
echo 'SOURCE ', $state->source, "\n";

$service = new RewrapService($mysqli);
foreach ($service->jobs() as $job) {
    $source = $job['source'];
    $spec = $source->spec();
    foreach ($source->next(null, 5) as $item) {
        $value = $item->ciphertext;
        $label = SettingsCrypto::vault()->envelope()->label($value);
        if ($label === 'empty' || $label === 'legacy:plaintext') {
            continue;
        }
        try {
            if ($spec->kind === 'totp') {
                $opened = SettingsCrypto::decryptTotp($value, (int) $item->id) !== '';
            } elseif (str_starts_with($label, 'v3:')) {
                SettingsCrypto::vault($spec->purpose())->envelope()->open($value, $spec->contextFor($item->id));
                $opened = true;
            } else {
                $opened = SettingsCrypto::decrypt($value) !== '';
            }
        } catch (Throwable) {
            $opened = false;
        }
        echo $opened ? 'OPEN ' : 'SHUT ', $source->name(), ' ', substr(hash('sha256', (string) $item->id), 0, 12), ' ', $label, "\n";
    }
}
foreach ($service->inventory()['sources'] as $name => $counts) {
    foreach ($counts as $label => $n) {
        if (str_starts_with($label, 'v3:')) {
            echo 'USE ', substr($label, 3), ' ', (int) $n, ' ', str_replace(' ', '_', (string) $name), "\n";
        }
    }
}
// which key wraps the vault's data key ("-": none). No line at all when it cannot be asked: the tool then retires nothing.
try {
    $column = $mysqli->query("SHOW COLUMNS FROM settings LIKE 'config_vault_dek_wrap'");
    $result = $column && $column->num_rows > 0 ? $mysqli->query('SELECT config_vault_dek_wrap AS w FROM settings WHERE company_id = 1') : $column;
    if ($column !== false && $result !== false) {
        $wrap = $column->num_rows > 0 ? (string) ($result->fetch_assoc()['w'] ?? '') : '';
        echo 'VAULT ', preg_match('/^v3:([A-Za-z0-9_.-]+):/', $wrap, $m) === 1 ? $m[1] : '-', "\n";
    }
} catch (Throwable) {
}
if ($state->ring->hasActive()) {
    try {
        $envelope = SettingsCrypto::vault()->envelope();
        $context = SettingsCrypto::contextFor('settings', SettingsCrypto::GENERIC);
        echo 'SEAL ', $envelope->open($envelope->seal('check', $context), $context) === 'check' ? 'ok' : 'failed', "\n";
    } catch (Throwable) {
        echo "SEAL failed\n";
    }
}
if (($argv[2] ?? '') === '') {
    echo 'LEGACY ', base64_encode(KeyStore::legacyKey()), "\n";
}
echo "DONE\n";
