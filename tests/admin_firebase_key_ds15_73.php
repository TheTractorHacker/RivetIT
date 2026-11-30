<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-15: the Firebase service-account key is written 0600 into a config/ that denies web access. IT-DS-73: .htaccess routes OIDC. No DB. */
define('FROM_POST_HANDLER', 1);
class StopRedirect extends Exception {}
function validateCSRFToken($t) {}
function sanitizeInput($v) { return $v; }
function logAction(...$a) {}
function flash_alert(string $m, string $t = 'success') {}
function redirect() { throw new StopRedirect(); }
$root = dirname(__DIR__); $cfgDir = $root . '/config';
if (is_dir($cfgDir)) { fwrite(STDERR, "Refusing: config/ already exists in the worktree\n"); exit(1); }
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$session_name = 't'; $mysqli = null;
$_POST = ['save_firebase_config' => '1', 'csrf_token' => 'x', 'firebase_service_account_json' => json_encode(['type' => 'service_account', 'project_id' => 'p', 'private_key' => 'FAKE-TEST-KEY', 'client_email' => 'a@b.test'])];
umask(0022);
try { include $root . '/admin/post/settings_notification.php'; } catch (StopRedirect $e) {}
$p = $cfgDir . '/firebase_service_account.json';
$ok(is_file($p) && (fileperms($p) & 0777) === 0600, 'key file written with mode 0600 even under umask 022');
$ok(is_file($cfgDir . '/.htaccess') && str_contains((string) file_get_contents($cfgDir . '/.htaccess'), 'Require all denied'), 'config/.htaccess denies web access');
shell_exec('rm -rf ' . escapeshellarg($cfgDir));
$h = (string) file_get_contents($root . '/.htaccess');
$ok(str_contains($h, 'config/)') && str_contains($h, '^oidc/ oidc/index.php') && str_contains($h, 'openid-configuration$ oidc/index.php'), 'root .htaccess hides config/ and routes /oidc/ and discovery');
exit($f ? 1 : 0);
