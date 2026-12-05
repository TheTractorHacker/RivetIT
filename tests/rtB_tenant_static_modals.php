<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-11: static pop-up templates answer 403 (and print nothing) when requested directly, and still render when a page includes them;
 * the public trust page names the release series, not the exact build. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$files = ['agent/modals/asset/asset_documents.php', 'agent/modals/asset/asset_interface_export.php', 'agent/modals/asset/asset_interface_import.php',
    'agent/modals/asset/asset_interface_multiple_add.php', 'agent/modals/calendar/calendar_event_add.php', 'agent/modals/client/client_credit_add.php',
    'agent/modals/client/client_delete.php', 'agent/modals/client/client_download_pdf.php', 'agent/modals/contact/contact_archive.php',
    'agent/modals/contact/contact_invite.php', 'agent/modals/document/document_add_file_relation.php', 'agent/modals/file/file_delete.php',
    'agent/modals/file/file_link_asset.php', 'agent/modals/file/file_view.php', 'agent/modals/share_modal.php', 'agent/modals/top_nav_tickets_modal.php',
    'agent/modals/vendor/vendor_contact_add.php', 'agent/modals/vendor/vendor_contact_edit.php', 'admin/modals/custom_field/custom_field_create.php',
    'admin/modals/custom_field/custom_field_edit.php', 'admin/modals/ticket_template/ticket_template_edit.php', 'agent/user/modals/user_mfa_disable_modal.php',
    'agent/user/modals/user_mfa_modal.php'];
$leaky = [];
foreach ($files as $f) {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg("$root/$f") . ' 2>/dev/null');
    if (trim($out) !== '') { $leaky[] = $f; }
}
dsF_ok($leaky === [], 'T11: a direct request to ' . count($files) . ' static pop-up templates prints nothing' . ($leaky ? ' (leaks: ' . implode(', ', $leaky) . ')' : ''));
// included by a page (script is a different file): the template still renders
$wrapper0 = tempnam(sys_get_temp_dir(), 'rtbw'); $wrapper = $wrapper0 . '.php';   // IT-RT9: the base file is removed too
file_put_contents($wrapper, '<?php $client_id = 1; $asset_id = 1; $asset_name = "x"; $device_icon = "x"; $file_id = 1; include ' . var_export("$root/agent/modals/client/client_delete.php", true) . ';');
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($wrapper) . ' 2>/dev/null'); @unlink($wrapper); @unlink($wrapper0);
dsF_ok(str_contains($out, 'deleteClientModal1'), 'T11: the same template renders normally when a page includes it');
$trust = (string) file_get_contents($root . '/trust.php');
dsF_ok(str_contains($trust, "preg_replace('/^(\\d+\\.\\d+)\\..*\$/', '\$1', APP_VERSION)"), 'T11: trust.php passes only the release series');
require_once $root . '/src/Security/TrustPage.php';
$page = new \ITFlow\Security\TrustPage($root);
$html = $page->html(preg_replace('/^(\d+\.\d+)\..*$/', '$1', '26.10.86') . ' series', false);
dsF_ok(str_contains($html, '26.10 series') && !str_contains($html, '26.10.86'), 'T11: the rendered public page carries the series and not the exact build');
dsF_done();
