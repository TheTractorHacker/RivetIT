<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-35 (all integrations): a stored secret never follows a changed address. Unit cases for the shared rule + wiring checks per handler. No DB. */
$root = dirname(__DIR__);
require_once $root . '/includes/integration_retarget.php';
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$ok(integrationRetargeted('https://a.example.com', 'https://evil.example') === true, 'URL: other host -> retargeted');
$ok(integrationRetargeted('https://a.example.com/api', 'https://A.example.com/other') === false, 'URL: same host, other path/case -> kept');
$ok(integrationRetargeted('https://a.example.com', 'http://a.example.com') === true, 'URL: scheme change -> retargeted');
$ok(integrationRetargeted('https://a.example.com', 'https://a.example.com:8443') === true, 'URL: port change -> retargeted');
$ok(integrationRetargeted('https://a.example.com', 'https://a.example.com:443/') === false, 'URL: explicit default port -> kept');
$ok(integrationRetargeted('https://a.example.com', '') === false, 'cleared address sends nothing -> kept');
$ok(integrationRetargeted('', 'https://a.example.com') === true, 'address set where there was none -> retargeted');
$ok(integrationRetargeted('redis.local', 'redis.local', 6379, 6379) === false && integrationRetargeted('redis.local', 'REDIS.local', 6379, 6379) === false, 'host: same -> kept');
$ok(integrationRetargeted('redis.local', 'redis.local', 6379, 6380) === true, 'host: port change -> retargeted');
$ok(integrationRetargeted('redis.local', 'other.local', 6379, 6379) === true, 'host: host change -> retargeted');
$ok(integrationRetargeted('https://a.example.com', 'https://a.example.com.evil.net') === true, 'look-alike suffix host -> retargeted');
$ok(integrationRetargeted('https://a.example.com', 'https://user@evil.net') === true, 'userinfo trick -> retargeted');
foreach (['admin/post/settings_redis.php', 'admin/post/settings_comet.php', 'admin/post/ai_provider.php', 'admin/post/settings_rmm.php', 'admin/post/identity_provider.php',
          'admin/post/settings_mail.php', 'admin/post/settings_directory_sync.php', 'admin/post/settings_mesh_wizard.php', 'admin/post/settings_endpoint_agent.php', 'src/Webhooks/DestinationConfig.php'] as $h) {
    $ok(str_contains((string) file_get_contents("$root/$h"), 'integrationRetargeted('), "$h applies the re-target rule");
}
$ok(str_contains((string) file_get_contents("$root/admin/post/settings_calendar_sync.php"), '$cal_moved'), 'settings_calendar_sync.php drops the secret when the tenant/app changes');
$ok(str_contains((string) file_get_contents("$root/admin/post/quality.php"), 'qualityConnectionRetargeted('), 'quality.php (batch C) still applies its rule');
$r = (string) file_get_contents("$root/admin/post/settings_redis.php");
$ok(strpos($r, 'integrationRetargeted') < strpos($r, "'password' => \$password"), 'redis: retarget decided before the password is used for the test connection');
exit($f ? 1 : 0);
