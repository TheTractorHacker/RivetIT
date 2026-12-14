<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-4 (IT-DS-20): credential_view.php emits no decrypted secret; username/password/OTP come from credential_reveal.php (step-up, cap, audit). Source scan, no DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$src = (string) file_get_contents($root . '/agent/modals/credential/credential_view.php');
dsF_ok(!preg_match('/decryptCredentialEntry|apiDecrypt|decryptOtp|VaultV3::openField|decryptWith/i', $src), 'credential_view.php never decrypts');
dsF_ok(!str_contains($src, 'data-clipboard-text="<?= $credential_password') && !preg_match('/data-pw=.*\$credential_(password|username)/', $src), 'no plaintext secret in data-pw / data-clipboard-text');
dsF_ok(str_contains($src, 'credential_reveal.php') || str_contains($src, 'credential-reveal') || str_contains($src, 'totp-show'), 'reveal goes through the reveal endpoint / handler');
$rev = (string) file_get_contents($root . '/agent/credential_reveal.php');
dsF_ok(str_contains($rev, 'vaultReveal') || str_contains($rev, 'vault_reveal'), 'credential_reveal.php applies the vault reveal guard (step-up and limit)');
dsF_done();
