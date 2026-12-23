<?php
// openssl's CBC has no integrity check, so some wrong passphrases "decrypt" without an error. The fixture holds one: every place that decrypts a
// backup manifest must still refuse it. No database. Run: php tests/it_manifest_wrong_passphrase.php
require_once __DIR__ . '/support/test_bootstrap.php';
require __DIR__ . '/../src/Recovery/RestoreDrill.php';
require __DIR__ . '/../setup/setup_functions.php';
$fail = 0; $ok = function (string $n, bool $c) use (&$fail) { echo ($c ? 'ok   ' : 'FAIL ') . $n . "\n"; $fail += $c ? 0 : 1; };
$fx = __DIR__ . '/fixtures/manifest_wrong_passphrase';
$right = file_get_contents("$fx/right"); $wrong = file_get_contents("$fx/wrong");
$tmp = sys_get_temp_dir() . '/mwp_' . bin2hex(random_bytes(4)); mkdir($tmp, 0700);
$enc = "$tmp/backup-manifest.json.enc"; copy("$fx/manifest.enc", $enc);
exec('openssl enc -d -aes-256-cbc -pbkdf2 -salt -in ' . escapeshellarg($enc) . ' -out /dev/null -pass file:' . escapeshellarg("$fx/wrong") . ' 2>/dev/null', $o, $rc);
$ok('the fixture is what it says: openssl accepts the wrong passphrase', $rc === 0);
$opens = static fn (string $pass): bool => setupManifestOpens($enc, $pass);
$ok('the wizard\'s check: the right passphrase opens it, the wrong one does not', $opens($right) && !$opens($wrong));
$cfg = "$tmp/config.php"; $before = "<?php\n\$config_settings_enc_key = 'old';\n"; file_put_contents($cfg, $before);
$r = applyManifestSettingsEncKey($tmp, $wrong, $cfg);
$ok('restoring the key: wrong passphrase is decrypt_failed, config.php unchanged', $r['status'] === 'decrypt_failed' && file_get_contents($cfg) === $before);
$ok('restoring the key: the right passphrase applies it', applyManifestSettingsEncKey($tmp, $right, $cfg)['status'] === 'applied');
// a manifest that opens properly but has no key keeps its own answer
mkdir("$tmp/nokey"); file_put_contents("$tmp/nokey/m.json", '{"schema_version":2,"db_name":"d","installation_id":"i","backup_timestamp":"20260101000000"}');
exec('openssl enc -aes-256-cbc -pbkdf2 -salt -in ' . escapeshellarg("$tmp/nokey/m.json") . ' -out ' . escapeshellarg("$tmp/nokey/backup-manifest.json.enc") . ' -pass file:' . escapeshellarg("$fx/right"));
unlink("$tmp/nokey/m.json");
$ok('a manifest without a key still says so', applyManifestSettingsEncKey("$tmp/nokey", $right, $cfg)['status'] === 'no_key');
// the restore drill
$class = new ReflectionClass(\ITFlow\Recovery\RestoreDrill::class);
$drill = $class->newInstanceWithoutConstructor();
$class->getProperty('work')->setValue($drill, $tmp);
$open = $class->getMethod('openManifest');
$ok('restore drill: wrong passphrase is undecryptable, the right one opens', $open->invoke($drill, file_get_contents($enc), $wrong) === '' && $open->invoke($drill, file_get_contents($enc), $right) !== '');
// deploy/restore.sh and restore_admin_zip.sh
$sh = static function (string $passFile) use ($tmp): array {
    exec('bash -c ' . escapeshellarg('source ' . escapeshellarg(dirname(__DIR__) . '/deploy/lib/common.sh') . '; read_manifest_dir ' . escapeshellarg($tmp) . ' ' . escapeshellarg($passFile) . '; echo "KEY=[$MANIFEST_SETTINGS_ENC_KEY]"') . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};
file_put_contents("$tmp/pw", $wrong); chmod("$tmp/pw", 0600);
[$rc, $out] = $sh("$tmp/pw");
$ok('CLI restore: the wrong passphrase is refused', $rc !== 0 && str_contains($out, 'Wrong passphrase') && !str_contains($out, 'KEY=['));
file_put_contents("$tmp/pw", $right);
[$rc, $out] = $sh("$tmp/pw");
$ok('CLI restore: the right passphrase reads the key', $rc === 0 && str_contains($out, 'KEY=[' . str_repeat('a', 64) . ']'));
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
