<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-twin-R20: the shared editor image upload accepts Write on the Knowledge Base OR Support (and still refuses a role with neither). Static. */
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/kb_article_upload.php');
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$ok(str_contains($src, "lookupUserPermission('module_kb') < 2 && (int) lookupUserPermission('module_support') < 2"), 'refuses only when BOTH module_kb and module_support are below Write');
$ok(str_contains($src, "enforceUserPermission('module_kb', 2);   // renders the standard denial"), 'a role with neither gets the standard denial');
$ok(strpos($src, 'lookupUserPermission(') < strpos($src, 'validateCSRFToken((string)'), 'permission is checked before the CSRF/upload work');
// logic table, using the same expression
$allow = fn (int $kb, int $sup): bool => !($kb < 2 && $sup < 2);
$ok($allow(0, 2) && $allow(2, 0) && $allow(3, 1) && !$allow(1, 1) && !$allow(0, 0) && !$allow(1, 0), 'decision table: kb>=2 or support>=2 passes, otherwise denied');
exit($fails === 0 ? 0 : 1);
