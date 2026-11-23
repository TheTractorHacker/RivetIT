<?php
// IT-RT batch B test stub: side-effect helpers agent/post/task.php calls around the approval handlers.
function randomString($n = 32) { return substr(bin2hex(random_bytes($n)), 0, $n); }
function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES); }
function resolveTicketFromIdentity($id) { return ['email' => 'x@example.test', 'name' => 'x']; }
function formatPhoneNumber($p, $c = null) { return (string) $p; }
function addToMailQueue($d) { $GLOBALS['rt']['extra'][] = 'mail'; }
function customAction($t, $e) { return null; }
$config_smtp_host = '';
