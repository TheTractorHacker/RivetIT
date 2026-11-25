<?php
// IT-RT14 test stub for agent/post/task.php: the rt11 task-mail stub with the actor's module_support level taken from RT12_LEVEL (default 3).
function lookupUserPermission($module) { $l = getenv('RT12_LEVEL'); return $l === false || $l === '' ? 3 : (int) $l; }
require_once __DIR__ . '/rt11_stub_task_mail.php';
