<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane A: small static/unit checks. No DB. */
$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$src = (string) file_get_contents($root . '/passkey_auth_complete.php');
$ok(str_contains($src, "'recipient'      => (string) \$userRow['user_email']") && str_contains($src, 'htmlspecialchars($rawName') && str_contains($src, "'from_name'      => (string) \$config_mail_from_name,") && str_contains($src, "'recipient_name_raw' => true") && !str_contains($src, 'mailTemplateUndoSqlEscape'), 'M1: the passkey new-device notice is built from raw values and escaped once per sink (O\'Neil)');
$g = (string) file_get_contents($root . '/includes/redis_guards.php');
$ok(substr_count($g, 'max(1, 1000000 - (int) rivetRateLimit(') === 2, 'M2: the suppressed-refusal counts never say 0 / 1000000 when the store cannot count');
require_once $root . '/includes/redis_guards.php';
$ok(function_exists('rivetRateLimitOpen') && !function_exists('rivetRateLimitProcess'), 'M3: the per-process fallback is gone; the open answer is the single failure result');
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
