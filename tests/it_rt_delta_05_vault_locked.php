<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-5 (IT-DS-9): a locked vault (no cookie / session ciphertext) never encrypts under the all-zero key; every writer refuses first. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/vault_key_guard.php';
dsF_ok(vaultSessionMasterKey([], []) === null, 'no session ciphertext and no cookie: locked');
dsF_ok(vaultSessionMasterKey(['user_encryption_session_ciphertext' => 'x', 'user_encryption_session_iv' => 'y'], []) === null, 'cookie absent: locked');
dsF_ok(vaultSessionMasterKey(['user_encryption_session_ciphertext' => 'AAAA', 'user_encryption_session_iv' => str_repeat('a', 16)], ['user_encryption_session_key' => 'k']) === null, 'a cookie that does not unwrap: locked');
$threw = false; $_SESSION = []; $_COOKIE = [];
try { vaultMasterKeyOrFail(); } catch (VaultLockedException $e) { $threw = true; }
dsF_ok($threw, 'vaultMasterKeyOrFail throws instead of returning a zero key');
$fn = (string) file_get_contents($root . '/functions.php');
dsF_ok(preg_match('/function encryptCredentialEntry\(.*?vaultMasterKeyOrFail\(\)/s', $fn) === 1 && preg_match('/function encryptOtpSecret\(.*?vaultMasterKeyOrFail\(\)/s', $fn) === 1, 'encryptCredentialEntry and encryptOtpSecret take the key through the throwing guard');
foreach (['agent/post/credential_model.php', 'agent/post/asset.php', 'agent/post/credential.php', 'admin/post/credential_restore.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    dsF_ok(preg_match('/vaultRequireUnlockedOrRefuse|vaultIsUnlocked|VaultLockedException/', $s) === 1, "$f checks the vault is unlocked before it writes");
}
dsF_done();
