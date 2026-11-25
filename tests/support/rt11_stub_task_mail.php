<?php
// IT-RT11 test stub: like rtB_stub_task.php, but addToMailQueue() records each message (subject, body, recipient, names) so a test can read what would be mailed.
function randomString($n = 32) { return substr(bin2hex(random_bytes($n)), 0, $n); }
function nullable_htmlentities($v) { return htmlentities((string) $v, ENT_QUOTES); }
function resolveTicketFromIdentity($id) { global $config_ticket_from_email, $config_ticket_from_name; return ['email' => $config_ticket_from_email, 'name' => $config_ticket_from_name]; }
function formatPhoneNumber($p, $c = null) { return (string) $p; }
function addToMailQueue($d) { foreach ((array) $d as $m) { $GLOBALS['rt']['mails'][] = $m; $GLOBALS['rt']['extra'][] = 'mail'; } }
function customAction($t, $e) { return null; }
$config_smtp_host = 'smtp.example.test';
$config_ticket_from_email = "o'neil.support@example.test";
$config_ticket_from_name = "O'Neil Support";
function enforceAdminPermission() { global $session_is_admin; if (empty($session_is_admin)) { rt_emit('denied'); } return true; }
require_once dirname(__DIR__, 2) . '/includes/task_approval_guard.php';
require_once dirname(__DIR__, 2) . '/includes/access_guard.php';
if (!function_exists("lookupUserPermission")) { function lookupUserPermission($m) { return 3; } }
