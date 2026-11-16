<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-20 (+ IT-DS-92): the shared reveal guard (step-up window and 30-per-10-minutes cap) and its wiring (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/vault_reveal_guard.php';
$db = dsF_db();
$db->query("DELETE FROM audit_events");
$actor = ['id' => 5, 'name' => 'tech', 'is_admin' => false, 'has_password' => true];
$now = 1_800_000_000;
$fresh = ['vault_stepup_at' => $now - 60];
$stale = ['vault_stepup_at' => $now - 3600];
$record = function (string $summary, array $meta) use ($db): void { $db->query("INSERT INTO audit_events SET event_type = 'vault.credential_revealed', actor_user_id = 5, action = 'reveal'"); };
$g = fn (array $s, bool $count = true, int $limit = 30, array $a = null) => vaultRevealGuardCore($db, $s, $a ?? $actor, 1, 0, 'test', $count, 15, $limit, $now, $record);

$r = $g($stale);
dsF_ok(!$r['allowed'] && $r['reason'] === 'stepup', 'password step-up lapsed: reveal refused (credential_view used to ignore this)');
$r = $g($fresh);
dsF_ok($r['allowed'] && vaultRevealCount($db, 5) === 1, 'within the step-up window: allowed and counted as one reveal');
$g($fresh, false);
dsF_ok(vaultRevealCount($db, 5) === 1, 'check-only mode does not count');
for ($i = 0; $i < 29; $i++) { $g($fresh); }
dsF_ok(vaultRevealCount($db, 5) === 30, '30 reveals recorded');
$r = $g($fresh);
dsF_ok(!$r['allowed'] && $r['reason'] === 'rate_limited' && vaultRevealCount($db, 5) === 30, 'the 31st in 10 minutes is refused and not recorded');
$r = vaultRevealGuardCore($db, $stale, ['id' => 6, 'name' => 'sso', 'is_admin' => false, 'has_password' => false], 1, 0, 'test', true, 15, 30, $now, $record);
dsF_ok($r['allowed'], 'accounts without a local password (SSO) are exempt from the step-up, as in the list reveal');
$db->query("DELETE FROM audit_events");

// wiring: no decrypt in the guarded folders without going through the guard
$bad = [];
foreach (['agent/modals', 'agent/post'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php') { continue; }
        $src = (string) file_get_contents($f->getPathname());
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (in_array($rel, ['agent/post/credential.php'], true)) { continue; }   // add/edit/import (old values for the version snapshot) + CSV export: checked below
        if (preg_match('/\bdecrypt(CredentialEntry|OtpSecret)\(/', $src) && !preg_match('/vaultBulkExportGate|vaultReveal(Allowed|RequireOrDenyModal)|vaultGuardedDecrypt/', $src)) { $bad[] = $rel; }
    }
}
dsF_ok($bad === [], 'every agent/modals and agent/post file that decrypts credentials calls the guard' . ($bad ? ': ' . implode(', ', $bad) : ''));
$cr = (string) file_get_contents("$root/agent/post/credential.php");
dsF_ok(str_contains($cr, "vaultBulkExportGate(\$mysqli,") && str_contains($cr, "'credential_csv_export'"), 'CSV export is gated once for the whole file (IR2/IR7)');
foreach (['credential_view', 'credential_edit'] as $m) {
    $mod = (string) file_get_contents("$root/agent/modals/credential/$m.php");
    dsF_ok(!preg_match('/\bdecrypt(CredentialEntry|OtpSecret)\(/', $mod) && str_contains($mod, 'credentialRevealControl('), "$m modal decrypts nothing (IT-DS-20 complete: masked placeholders, reveal on demand)");
}
$cl = (string) file_get_contents("$root/agent/post/client.php");
dsF_ok(str_contains($cl, "'client_pdf_export'") && str_contains($cl, 'decryptOtpSecret((string) ($row[\'credential_otp_secret\']'), 'PDF export gated once (IR2) and prints the decrypted TOTP seed (IT-DS-92), not the ciphertext');
dsF_ok(str_contains((string) file_get_contents("$root/functions.php"), 'vault_reveal_guard.php'), 'functions.php loads the guard for every page');
dsF_done();
