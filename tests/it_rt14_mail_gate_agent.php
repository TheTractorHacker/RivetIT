<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT14 lane D: every "is mail on?" gate under agent/ treats config_smtp_host OR config_smtp_provider as mail on (a Google / Microsoft OAuth install keeps the host empty). Static. */
$root = dirname(__DIR__);
$fails = 0; $ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/agent", FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    foreach (file($f->getPathname()) as $n => $line) {
        if (preg_match('/!empty\(\$config_smtp_host\)|\$config_smtp_host\s*(\)|&&|\?)/', $line) && !str_contains($line, 'config_smtp_provider') && !preg_match('/^\s*(\/\/|\*)/', $line)) {
            $bad[] = substr($f->getPathname(), strlen($root) + 1) . ':' . ($n + 1);
        }
    }
}
$ok($bad === [], 'no agent/ file gates mail on config_smtp_host alone' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
$ok(substr_count((string) file_get_contents("$root/agent/user/post/profile.php"), 'config_smtp_provider') >= 3, 'profile.php: password / e-mail / MFA notices test host OR provider (already so since R13)');
exit($fails ? 1 : 0);
