<?php
// IT-RT13 test stub for agent/post/contact.php edit/add: the department-move stub (actor level from RT12_LEVEL) plus the few helpers the handler reaches that the generic runner lacks.
require_once __DIR__ . '/rt12_stub_move.php';
if (!function_exists('mkdirMissing')) { function mkdirMissing($d) { return true; } }
if (!function_exists('queueWebhookEvent')) { function queueWebhookEvent(...$a) {} }
if (!function_exists('customAction')) { function customAction(...$a) {} }
if (!function_exists('portalApiRevokeTokens')) { function portalApiRevokeTokens(...$a) {} }
if (!function_exists('userRevokeBearerCredentials')) { function userRevokeBearerCredentials(...$a) {} }
if (!function_exists('contactLoginEditable')) { function contactLoginEditable($row, $admin) { return is_array($row) && (int) ($row['user_type'] ?? 0) === 2 && (int) ($row['user_role_id'] ?? 0) === 0; } }
if (!function_exists('randomString')) { function randomString($n = 16) { return bin2hex(random_bytes(8)); } }
if (!class_exists('ITFlow\Workflow\LifecycleEvents', false)) { eval('namespace ITFlow\Workflow; class LifecycleEvents { public static function snapshot(...$a) { return null; } public static function afterChange(...$a) {} }'); }
