<?php
// IT-RT14 test stub for agent/post/task.php: the rt11 task-mail stub with the actor's module_support level taken from RT12_LEVEL (default 3).
function lookupUserPermission($module) { $l = getenv('RT12_LEVEL'); return $l === false || $l === '' ? 3 : (int) $l; }
require_once __DIR__ . '/rt11_stub_task_mail.php';
if (getenv('RT13_EMAIL') !== false && getenv('RT13_EMAIL') !== '') { $session_email = (string) getenv('RT13_EMAIL'); }   // IT-RT15: the actor's own e-mail (the ask-time self-recipient check)
