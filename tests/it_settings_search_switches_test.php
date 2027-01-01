<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * The settings search finds switches by their labels, read from the settings pages themselves, so it cannot go stale. Only administrators get results.
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = static function (bool $c, string $what) use (&$fail): void { echo ($c ? '  ok   ' : '  FAIL ') . $what . "\n"; $fail += $c ? 0 : 1; };
require "$root/includes/settings_search_index.php";
require_once "$root/includes/settings_switch_index.php";

$session_is_admin = true;
$config_module_enable_ticketing = $config_module_enable_itdoc = $config_module_enable_rmm = $config_client_portal_enable = 1;
foreach (['vulnerability scanning' => 'ea_sw_vulnerability_scan', 'patch management' => 'ea_sw_patching', 'check-in interval' => 'ea_ci', 'ClamAV' => 'ea_sw_clamav'] as $q => $id) {
    $urls = array_column(searchSettingsIndex($q), 'url');
    $ok(in_array("/admin/settings_endpoint_agent.php#$id", $urls, true), "\"$q\" opens its control (" . ($urls[0] ?? 'nothing') . ')');
}
// every fixed label on every indexed page is found, and the control it points at exists
$missing = [];
$count = 0;
foreach (getSettingsSearchIndex() as $entry) {
    foreach (rivetSettingsPageFiles($entry['url']) as $file) {
        $src = (string) file_get_contents($file);
        foreach (rivetSettingsSwitches($src) as $c) {
            ++$count;
            if (!str_contains($src, 'id="' . $c['id'] . '"')) {
                $missing[] = basename($file) . '#' . $c['id'];
            }
        }
    }
}
$ok($count > 50, "labels read from the pages ($count)");
$ok($missing === [], 'every label has its control on the page' . ($missing === [] ? '' : ': ' . implode(', ', array_slice($missing, 0, 8))));
$many = searchSettingsIndex('enable', 3);
$ok(count($many) <= 3 && count(searchSettingsIndex('show', 5)) <= 5, 'no more results than asked for');
$ok(in_array('/admin/settings_endpoint_agent.php#rmm-parts', array_column(searchSettingsIndex('emergency stop'), 'url'), true), 'the parts card is found');
define('FROM_POST_HANDLER', true);   // the save handler runs with this set: the include must still load
require_once "$root/includes/rmm_parts_admin.php";
$ok(array_keys(RIVET_RMM_PARTS) === ['monitoring', 'metrics', 'jobs', 'updates', 'storage_scan', 'remote_providers'], 'the parts offered (not remote or reports: nothing reads them)');
$off = rivetEaPartsCard(['monitoring' => true], 'x');
$on = rivetEaPartsCard(array_fill_keys(array_keys(RIVET_RMM_PARTS), true), 'x');
$ok(substr_count($off, 'name="confirm_on" value="1" required') === 2 && !str_contains($on, 'confirm_on'), 'jobs and updates: off is one click, on needs a tick');
$ok(str_contains((string) file_get_contents("$root/admin/post/settings_endpoint_agent.php"), 'in_array($part, RIVET_RMM_PARTS_CONFIRM, true) && empty($_POST[\'confirm_on\'])'), 'and the server checks it');
$session_is_admin = false;
$ok(searchSettingsIndex('vulnerability scanning') === [], 'nothing for someone who cannot open the pages');

$card = (string) file_get_contents("$root/includes/rmm_vuln_admin.php");
$post = (string) file_get_contents("$root/admin/post/settings_endpoint_agent.php");
$ok(str_contains($card, 'name="feature_vulnerability_scan"') && str_contains($post, "isset(\$_POST['save_vulnerability_settings'])") && str_contains($post, "validateCSRFToken"), 'the switch has a saving handler');
$ok(str_contains($card, 'Windows applications are not covered yet'), 'and says what it does not cover');

exit($fail === 0 ? 0 : 1);
