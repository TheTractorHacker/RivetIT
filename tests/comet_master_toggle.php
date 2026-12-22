<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
// Plain-PHP check (no DB): the Comet master toggle handler only changes config_comet_enabled,
// the credentials handler no longer writes it, and every Comet consumer carries the flag guard.
// Run: php tests/comet_master_toggle.php
$root = dirname(__DIR__);
$fail = 0;
function chk($ok, $msg) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $msg . "\n"; if (!$ok) { $fail++; } }
$src = fn($p) => file_get_contents("$root/$p");

$h = $src('admin/post/settings_comet.php');
$p1 = strpos($h, "isset(\$_POST['save_comet_module_settings'])");
$p2 = strpos($h, "isset(\$_POST['save_comet_settings'])");
chk($p1 !== false && $p2 !== false && $p1 < $p2, 'module handler exists before credentials handler');
$mod = substr($h, $p1, $p2 - $p1);
chk(strpos($mod, 'validateCSRFToken') !== false, 'module handler validates CSRF');
chk(strpos($mod, 'logAction(') !== false, 'module handler audit-logs');
preg_match_all('/UPDATE settings SET ([^"]+) WHERE/', $mod, $m);
chk(count($m[1]) === 1 && trim($m[1][0]) === 'config_comet_enabled=$enabled', 'module handler UPDATE sets only config_comet_enabled');
chk(strpos($mod, 'config_comet_server_url') === false && strpos($mod, 'admin_pass') === false && strpos($mod, 'totp') === false && strpos($mod, 'DELETE') === false, 'module handler never touches credentials/mappings');
$cred = substr($h, $p2);
chk(strpos($cred, 'config_comet_enabled') === false, 'credentials handler no longer writes config_comet_enabled');

$ui = $src('admin/settings_integrations.php');
chk(substr_count($ui, 'name="config_comet_enabled"') === 1, 'exactly one enable switch in the page');
chk(strpos($ui, 'name="save_comet_module_settings"') !== false, 'module Save button present');
chk(strpos($ui, 'Turn the integration on to configure it') !== false, 'off-state note present');

foreach ([
    'admin/comet_status.php', 'agent/backups.php', 'agent/ajax.php', 'agent/includes/side_nav.php',
    'agent/client_overview.php', 'agent/post/comet_alert.php', 'api/v1/alerts.php', 'comet_webhook.php',
] as $f) {
    chk(strpos($src($f), 'config_comet_enabled') !== false, "$f checks config_comet_enabled");
}
$cron = $src('cron/cron.php');
chk(preg_match('/if \(\$config_comet_enabled && !empty\(\$config_comet_server_url\)\)/', $cron) === 1, 'cron Comet block gated on flag');
$alerts = is_file("$root/includes/alerts_central.php") ? $src('includes/alerts_central.php') : $src('agent/alerts.php');
chk(strpos($alerts, 'config_comet_enabled') !== false, 'alerts listing gated on flag');
$w = $src('comet_webhook.php');
chk(strpos($w, 'hash_equals') < strpos($w, 'config_comet_enabled'), 'webhook: auth check precedes the disabled check');
exit($fail ? 1 : 0);
