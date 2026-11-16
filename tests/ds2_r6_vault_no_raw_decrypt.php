<?php
declare(strict_types=1);
/* IT-DS-20 remainder: no page under agent/ may decrypt a credential outside the vault guard. Static check, no DB. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
// files allowed to call the raw decryptors, and what they must reference instead
$allow = [
    'agent/credential_reveal.php'                => 'vaultReveal(',
    'agent/ajax.php'                             => 'vaultRevealAllowed(',
    'agent/modals/credential/credential_view.php' => 'vaultRevealRequireOrDenyModal(',
    'agent/modals/credential/credential_edit.php' => 'vaultRevealRequireOrDenyModal(',
    'agent/post/credential.php'                  => 'vaultRevealAllowed(',
    'agent/post/client.php'                      => 'vaultRevealAllowed(',
];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/agent", FilesystemIterator::SKIP_DOTS));
$seen = 0;
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $rel = substr($f->getPathname(), strlen($root) + 1);
    $src = (string) file_get_contents($f->getPathname());
    if (!preg_match('/\bdecrypt(CredentialEntry|OtpSecret)\s*\(/', $src)) { continue; }
    $seen++;
    if (isset($allow[$rel])) {
        $ok(str_contains($src, $allow[$rel]), "$rel decrypts and references {$allow[$rel]}");
    } else {
        $ok(false, "$rel calls decryptCredentialEntry/decryptOtpSecret outside the guard");
    }
}
$ok($seen >= 4, 'scanned the allow-listed decrypting files');
foreach (['agent/client_overview.php', 'agent/asset_details.php', 'agent/contact_details.php', 'agent/global_search.php', 'agent/modals/asset/asset_details.php', 'agent/modals/contact/contact_details.php'] as $p) {
    $src = (string) file_get_contents("$root/$p");
    $ok(str_contains($src, 'vaultGuardedDecrypt('), "$p reads credentials through vaultGuardedDecrypt");
    $ok(!preg_match('/vaultGuardedDecrypt(Otp)?\([^;]*,\s*true\)/', $src), "$p never counts a list render against the reveal cap");
    $ok(str_contains($src, 'vault_reveal_guard.php'), "$p loads the guard");
}
exit($fails === 0 ? 0 : 1);
