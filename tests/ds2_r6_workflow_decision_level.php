<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-158: the web workflow decision handler asks module_client level 2, like the chat path. Static check. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$web = (string) file_get_contents("$root/agent/post/workflow_run.php");
$i = strpos($web, "isset(\$_POST['approve_workflow_run_task'])");
$block = substr($web, (int) $i, 700);
$ok(str_contains($block, 'validateCSRFToken('), 'decision handler checks CSRF');
$ok((bool) preg_match("/enforceUserPermission\('module_client', 2\)/", $block), 'decision handler enforces module_client level 2');
$ok(!preg_match("/enforceUserPermission\('module_client'\);/", $block), 'no level-1 check left in the decision handler');
$chat = (string) file_get_contents("$root/src/Chat/ChatActions.php");
$ok(substr_count($chat, "'module_client')") >= 1 && str_contains($chat, "0, 2, 'module_client'"), 'chat path asks level 2');
exit($fails === 0 ? 0 : 1);
