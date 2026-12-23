<?php
/*
 * Does this key open what is sealed with its id? Used by the repair script in docs/KEY_MANAGEMENT.md ("Repairing a removed key"):
 *   echo <64 hex> | sudo -u www-data php scripts/key_probe.php <kid>
 * Prints "TRIED <n> OPENED <m>". Reads only; the key comes on stdin, never as an argument, and is not stored.
 */

if (PHP_SAPI !== 'cli' || $argc !== 2 || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
    fwrite(STDERR, "Run as the web server user, with the key on stdin: php scripts/key_probe.php <kid>\n");
    exit(2);
}
$kid = $argv[1];
$hex = trim((string) stream_get_contents(STDIN));
$root = dirname(__DIR__);
chdir($root);
require $root . '/config.php';
require $root . '/vendor/autoload.php';

use ITFlow\Crypto\RewrapService;
use RivetCore\Crypto\Envelope;
use RivetCore\Crypto\KeyFile;
use RivetCore\Crypto\KeyRing;
use RivetCore\Crypto\SettingsVault;

$ring = KeyRing::single(KeyFile::decodeKey($hex), $kid);
$tried = $opened = 0;
foreach ((new RewrapService($mysqli))->jobs() as $job) {
    $spec = $job['source']->spec();
    $envelope = (new SettingsVault($ring, [], $spec->purpose()))->envelope();
    $cursor = null;
    while ($tried < 50 && ($items = $job['source']->next($cursor, 500)) !== []) {
        foreach ($items as $item) {
            if (Envelope::kidOf($item->ciphertext) !== $kid || $tried >= 50) {
                continue;
            }
            $tried++;
            try {
                $envelope->open($item->ciphertext, $spec->contextFor($item->id));
                $opened++;
            } catch (Throwable) {
            }
        }
        $cursor = $items[count($items) - 1]->id;
    }
}
echo "TRIED $tried OPENED $opened\n";
