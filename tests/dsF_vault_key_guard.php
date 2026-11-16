<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-9 + IT-DS-95: encrypting with the vault locked must fail, never use a zero key; OTP import is sealed. No DB.   php tests/dsF_vault_key_guard.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/vault_key_guard.php';
if (!function_exists('randomString')) { function randomString(int $l = 16): string { return substr(bin2hex(random_bytes($l)), 0, $l); } }
foreach (['encryptCredentialEntry', 'encryptOtpSecret', 'decryptCredentialEntry'] as $f) { dsF_load_function($root . '/functions.php', $f); }

// decryptCredentialEntry needs VaultV3::isV3Field; a stand-in keeps this test DB-free.
// (legacy rows are not v3, so the stand-in only has to say "no")
if (!class_exists('ITFlow\\Crypto\\VaultV3', false)) { eval('namespace ITFlow\\Crypto; class VaultV3 { public static function isV3Field($v): bool { return false; } }'); }
$master = 'MasterKeyMasterK'; $k = 'cookiekeycookiek'; $iv = 'ivivivivivivivi1';
$_SESSION = ['user_encryption_session_ciphertext' => openssl_encrypt($master, 'aes-128-cbc', $k, 0, $iv), 'user_encryption_session_iv' => $iv];
$_COOKIE  = ['user_encryption_session_key' => $k];

$enc = encryptCredentialEntry('Sup3rSecret!');
dsF_ok(openssl_decrypt(substr($enc, 16), 'aes-128-cbc', $master, 0, substr($enc, 0, 16)) === 'Sup3rSecret!', 'unlocked: credential encrypted under the real master key (format unchanged: 16-byte IV + ciphertext)');
dsF_ok(decryptCredentialEntry($enc) === 'Sup3rSecret!', 'unlocked: round trip through decryptCredentialEntry');
$otp = encryptOtpSecret('JBSWY3DPEHPK3PXP');
dsF_ok(str_starts_with($otp, 'enc:') && openssl_decrypt(substr($otp, 20), 'aes-128-cbc', $master, 0, substr($otp, 4, 16)) === 'JBSWY3DPEHPK3PXP', 'unlocked: OTP seed sealed with the enc: prefix under the master key');

$cases = [
  'cookie missing'      => [$_SESSION, []],
  'session ct missing'  => [['user_encryption_session_iv' => $iv], $_COOKIE],
  'session iv missing'  => [['user_encryption_session_ciphertext' => $_SESSION['user_encryption_session_ciphertext']], $_COOKIE],
  'wrong cookie key'    => [$_SESSION, ['user_encryption_session_key' => 'wrongwrongwrong1']],
  'empty everything'    => [[], []],
];
foreach ($cases as $label => [$s, $c]) {
    $_SESSION = $s; $_COOKIE = $c;
    foreach (['encryptCredentialEntry' => fn () => encryptCredentialEntry('x'), 'encryptOtpSecret' => fn () => encryptOtpSecret('JBSWY3DP')] as $fn => $call) {
        try { $call(); dsF_ok(false, "locked ($label): $fn must refuse"); }
        catch (VaultLockedException $e) { dsF_ok(true, "locked ($label): $fn refuses with VaultLockedException"); }
    }
    dsF_ok(vaultSessionMasterKey() === null && !vaultIsUnlocked(), "locked ($label): vaultIsUnlocked() is false");
}
// the zero-key ciphertext of the report must not be producible
$_SESSION = []; $_COOKIE = [];
$zero = false;
try { $r = encryptCredentialEntry('Sup3rSecret!'); $zero = openssl_decrypt(substr($r, 16), 'aes-128-cbc', str_repeat("\0", 16), 0, substr($r, 0, 16)) === 'Sup3rSecret!'; } catch (Throwable $e) {}
dsF_ok($zero === false, 'no ciphertext decryptable with the all-zero key is ever produced');

// handlers wired
$cm = file_get_contents($root . '/agent/post/credential_model.php');
dsF_ok(str_contains($cm, 'vaultRequireUnlockedOrRefuse();') && strpos($cm, 'vaultRequireUnlockedOrRefuse') < strpos($cm, 'encryptCredentialEntry'), 'credential_model (add + edit) refuses before encrypting');
$cr = file_get_contents($root . '/agent/post/credential.php');
dsF_ok(strpos($cr, 'vaultRequireUnlockedOrRefuse') < strpos($cr, 'fgetcsv($f'), 'CSV import refuses before reading the file');
dsF_ok(str_contains($cr, 'encryptOtpSecret(trim($column[4]))') && str_contains($cr, 'isset($column[5])'), 'IT-DS-95: import seals the OTP seed and reads the URL from column 5');
dsF_ok(preg_match('/\$name = \'\'; \$description = \'\'; \$username = \'\'; \$password = \'\'; \$totp = \'\'; \$uri = \'\';/', $cr) === 1, 'IT-DS-95: per-row variables are reset');
dsF_ok(str_contains(file_get_contents($root . '/agent/post/asset.php'), '!vaultIsUnlocked()'), 'Add Asset skips the login when the vault is locked');
dsF_done();
