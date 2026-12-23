<?php

/*
 * Does this key open what is sealed with its id? Run by deploy/keys.sh restore-key as the WEB USER:
 *   php key_probe.php <app dir> <kid>     with the key as 64 hex characters on stdin, never as an argument
 * Prints "TRIED <n> OPENED <m>". Reads only; neither the key nor a secret is printed or stored.
 */

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}
$app = $argv[1];
$kid = $argv[2];
$hex = trim((string) stream_get_contents(STDIN));
chdir($app);
require $app . '/config.php';
require $app . '/vendor/autoload.php';
require $app . '/functions.php';

use ITFlow\Crypto\RewrapService;
use ITFlow\Crypto\SettingsCrypto;
use RivetCore\Crypto\Envelope;
use RivetCore\Crypto\KeyFile;
use RivetCore\Crypto\KeyPurpose;
use RivetCore\Crypto\KeyRing;
use RivetCore\Crypto\SettingsVault;

$ring = KeyRing::single(KeyFile::decodeKey($hex), $kid);
$settings = (new SettingsVault($ring, [], KeyPurpose::SETTINGS))->envelope();
$tried = $opened = 0;
foreach ((new RewrapService($mysqli))->jobs() as $job) {
    $spec = $job['source']->spec();
    $envelope = (new SettingsVault($ring, [], $spec->purpose()))->envelope();
    $cursor = null;
    $here = 0;   // a few of each kind, so one column full of junk cannot use up the whole sample
    while ($here < 10 && ($items = $job['source']->next($cursor, 500)) !== []) {
        foreach ($items as $item) {
            if ($here >= 10 || Envelope::kidOf($item->ciphertext) !== $kid) {
                continue;
            }
            $here++;
            $tried++;
            try {
                $envelope->open($item->ciphertext, $spec->contextFor($item->id));
                $opened++;
                continue;
            } catch (Throwable) {
            }
            if ($spec->kind === 'totp') {
                // a two-factor seed written while only the settings were on v3 is sealed as a setting
                try {
                    $settings->open($item->ciphertext, SettingsCrypto::contextFor(KeyPurpose::SETTINGS, SettingsCrypto::GENERIC));
                    $opened++;
                } catch (Throwable) {
                }
            }
        }
        $cursor = $items[count($items) - 1]->id;
    }
}
echo "TRIED $tried OPENED $opened\n";
