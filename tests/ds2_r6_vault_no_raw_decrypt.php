<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-20 (complete): no page under agent/ may put a credential username / password / OTP seed into HTML.
 * Pages render masked placeholders (includes/credential_reveal_markup.php); js/credential_reveal_inline.js fetches a value on demand
 * from agent/credential_reveal.php. Static check, no DB.
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

// The ONLY agent/ files allowed to call the raw decryptors, and the control each must reference. None of them renders a page:
//   ajax.php             share-link creation + TOTP code endpoint (JSON), behind vaultRevealAllowed / vaultPageGateForSession
//   post/credential.php  edit handler (compares old and new, never echoes) and the CSV export, behind vaultBulkExportGate
//   post/client.php     department PDF export, behind vaultBulkExportGate
$allow = [
    'agent/ajax.php'            => 'vaultRevealAllowed(',
    'agent/post/credential.php' => 'vaultBulkExportGate(',
    'agent/post/client.php'     => 'vaultBulkExportGate(',
];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/agent", FilesystemIterator::SKIP_DOTS));
$seen = 0;
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $rel = substr($f->getPathname(), strlen($root) + 1);
    $src = (string) file_get_contents($f->getPathname());
    if (preg_match('/\bvaultGuardedDecrypt(Otp)?\s*\(/', $src)) {
        $ok(false, "$rel decrypts through vaultGuardedDecrypt (a page must not decrypt at all)");
    }
    if (!preg_match('/\bdecrypt(CredentialEntry|OtpSecret)\s*\(/', $src)) { continue; }
    $seen++;
    if (isset($allow[$rel])) {
        $ok(str_contains($src, $allow[$rel]), "$rel decrypts and references {$allow[$rel]}");
    } else {
        $ok(false, "$rel calls decryptCredentialEntry/decryptOtpSecret (allow-list: " . implode(', ', array_keys($allow)) . ')');
    }
}
$ok($seen === count($allow), 'scanned exactly the allow-listed decrypting files (' . $seen . ')');

// every page that lists credentials uses the placeholder helper and carries no secret attributes
$pages = ['agent/client_overview.php', 'agent/asset_details.php', 'agent/contact_details.php', 'agent/global_search.php',
    'agent/modals/asset/asset_details.php', 'agent/modals/contact/contact_details.php', 'agent/modals/credential/credential_view.php', 'agent/modals/credential/credential_edit.php'];
foreach ($pages as $p) {
    $src = (string) file_get_contents("$root/$p");
    $ok(str_contains($src, 'credentialRevealControl('), "$p renders credentials through credentialRevealControl()");
    $ok(str_contains($src, 'credential_reveal_markup.php'), "$p loads the placeholder helper");
    $ok(!preg_match('/data-pw\b|data-content="<\?[^"]*credential_password|data-clipboard-text=["\'](?:<\?[^"\']*)?\$credential_(password|username|otp)/', $src), "$p has no secret in data-pw / popover / clipboard attributes");
}
// the edit form never prefills a secret
$edit = (string) file_get_contents("$root/agent/modals/credential/credential_edit.php");
$ok(!preg_match('/name="(username|password|otp_secret)"[^>]*\bvalue=/', $edit), 'credential_edit.php: username / password / OTP inputs are not prefilled');

// the helper itself: escaped, data-attributes only, no inline handlers, nothing but a mask
require_once "$root/includes/credential_reveal_markup.php";
$_SESSION = ['csrf_token' => 'tok"><script>x'];
$html = credentialRevealControl(42, 'password');
$ok(str_contains($html, 'data-credential-id="42"') && str_contains($html, 'data-field="password"') && str_contains($html, 'js-credx-reveal') && str_contains($html, 'js-credx-copy'), 'helper emits id, field, Reveal and Copy controls');
$ok(!str_contains($html, '<script') && str_contains($html, 'tok&quot;&gt;&lt;script'), 'helper escapes the CSRF token');
$ok(!preg_match('/\son[a-z]+\s*=/i', $html) && !str_contains($html, 'javascript:'), 'helper has no inline event handlers');
$ok(str_contains($html, '&bull;') && !str_contains($html, 'value='), 'helper shows a mask only');
$ok(!str_contains(credentialRevealControl(1, "x\" onclick=\"y"), 'onclick="'), 'helper refuses an unknown field');
$ok(!str_contains(credentialRevealControl(0, 'password'), 'js-credx-reveal'), 'helper refuses a missing credential id');
$js = (string) file_get_contents("$root/js/credential_reveal_inline.js");
$ok(str_contains($js, 'SHOW_MS = 30000') && str_contains($js, 'credential_reveal.php') && str_contains($js, 'stepup') && str_contains($js, 'rate_limited'), 'JS re-masks after 30 s and handles step-up and cap responses');
$ok(str_contains((string) file_get_contents("$root/includes/footer.php"), 'credential_reveal_inline.js'), 'footer loads the reveal script');
exit($fails === 0 ? 0 : 1);
