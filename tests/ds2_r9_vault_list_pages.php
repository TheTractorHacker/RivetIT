<?php
declare(strict_types=1);
/*
 * IT-DS-twin-R9: pages that loop over credentials must not consume the reveal cap or die half-way. In RivetIT the list pages call the
 * guard with count:false (check only, no audit row, no cap use) and a denial only blanks the value; counted calls are the per-credential
 * exports (which answer "[withheld]" per row) and the single-credential modals. Static check, no DB.
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$guard = (string) file_get_contents("$root/includes/vault_reveal_guard.php");
$ok(!preg_match('/\b(exit|die|denyAccess)\s*[(;]/', preg_replace('#/\*.*?\*/#s', '', substr($guard, 0, strpos($guard, 'function vaultRevealRequireOrDenyModal')) ?: '') ?? ''), 'guard core and helpers never exit or call denyAccess (only the single-credential modal helper does)');
$loopPages = ['agent/modals/asset/asset_details.php', 'agent/modals/contact/contact_details.php'];
foreach ($loopPages as $p) {
    $src = (string) file_get_contents("$root/$p");
    preg_match_all('/vault(?:Guarded(?:Decrypt|DecryptOtp)|RevealAllowed)\(([^;]*)\);/', $src, $m);
    $counted = array_filter($m[1], fn ($a) => !preg_match("/,\s*false\)+\s*$/", trim($a)) && !preg_match("/,\s*false\)+\)?\s*\.?/", trim($a)));
    $ok($m[1] !== [] && $counted === [], "$p: every guard call inside the credential loop is check-only (count:false)");
}
foreach (['agent/modals/credential/credential_view.php', 'agent/modals/credential/credential_edit.php'] as $p) {
    $ok(substr_count((string) file_get_contents("$root/$p"), 'vaultRevealRequireOrDenyModal(') === 1, "$p: one counted reveal for the single credential shown");
}
// the exports count per row and answer per row, never abort the file
$csv = (string) file_get_contents("$root/agent/post/credential.php");
$ok(str_contains($csv, 'vaultBulkExportGate(') && !str_contains($csv, "'[withheld]', '[withheld]'"), 'credential CSV export is refused as a whole (never placeholder rows) when the gate says no (IR2/IR7)');
$pdf = (string) file_get_contents("$root/agent/post/client.php");
$ok(str_contains($pdf, "'client_pdf_export')") && !str_contains($pdf, '$credential_username = $credential_password = \'[withheld]\';'), 'client PDF export gates the credentials section once (IR2), no placeholder rows');
// guard memoises: decrypting username+password+otp of one credential counts once
$ok(str_contains($guard, 'static $memo = [];') && str_contains($guard, 'isset($memo[$key])'), 'repeat calls for one credential in a request are memoised');
exit($fails === 0 ? 0 : 1);
