<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-178: the agent/admin CSP has form-action 'self' with an explicit, minimal allow-list. Static check, no DB. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$hdr = (string) file_get_contents("$root/includes/header.php");
$ok(preg_match('/\$csp_form_action = "([^"]*)";/', $hdr, $m) === 1, 'header.php defines $csp_form_action');
$list = preg_split('/\s+/', trim($m[1] ?? ''));
$ok(($list[0] ?? '') === "'self'", "form-action starts with 'self'");
$ok(array_slice($list, 1) === ['https://login.microsoftonline.com'], 'the only extra origin is the Microsoft OAuth consent host (admin mailbox / mail settings connect)');
$ok(!preg_grep('/\*|unsafe|^https?:$|^data:|^http:/', $list), 'no wildcard, no scheme-only, no plain http in the allow-list');
$ok(str_contains($hdr, 'form-action $csp_form_action;') && str_contains($hdr, "base-uri 'self'; object-src 'none'; form-action"), 'the CSP header string carries form-action next to base-uri and object-src');
// Every external origin a form POST can end on must be in the list: the two admin handlers redirect to MICROSOFT_OAUTH_BASE_URL.
foreach (['admin/post/mailbox.php', 'admin/post/settings_mail.php'] as $p) {
    $ok(str_contains((string) file_get_contents("$root/$p"), "'https://login.microsoftonline.com/'"), "$p still redirects only to login.microsoftonline.com");
}
// A template that posts a form to an absolute external URL would need a new allow-list entry: fail so someone decides.
$bad = [];
foreach (['agent', 'admin', 'includes', 'modals'] as $dir) {
    if (!is_dir("$root/$dir")) { continue; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') { continue; }
        if (preg_match('/<form[^>]*\baction=["\']https?:\/\//i', (string) file_get_contents($f->getPathname()))) { $bad[] = substr($f->getPathname(), strlen($root) + 1); }
    }
}
$ok($bad === [], 'no agent/admin template posts a form to an absolute URL' . ($bad ? ': ' . implode(', ', $bad) : ''));
exit($fails === 0 ? 0 : 1);
