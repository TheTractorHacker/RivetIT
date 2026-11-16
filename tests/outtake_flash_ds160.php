<?php
declare(strict_types=1);
/* IT-DS-160 (outtake): the "signing link emailed" flash escapes the contact email. Static, no DB. */
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/post/outtake.php');
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$ok(!preg_match('/flash_alert\([^\n]*\{\$row/', $src), 'no raw $row interpolation in a flash');
$ok(preg_match('/flash_alert\("Signing link emailed to <strong>" \. htmlspecialchars\(\(string\) \$row\[\'contact_email\'\], ENT_QUOTES/', $src) === 1, 'contact_email is htmlspecialchars-escaped');
exit($f ? 1 : 0);
