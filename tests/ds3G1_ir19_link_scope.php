<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR19: link_* handlers check the linked record's department before the name lookup and the write (scratch DB for the helper; handler order checked in source). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
foreach (['contacts', 'assets'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO contacts SET contact_id = 1, contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 2, contact_client_id = 2");
$db->query("INSERT INTO assets SET asset_id = 2, asset_client_id = 2");
$chk = fn (int $cid, int $c) => referencesOutsideClient($db, $cid, ['contact' => ['contacts', 'contact_id', 'contact_client_id', [$c], false]]);
dsF_ok($chk(1, 1) === null && $chk(1, 2) === 'contact' && $chk(1, 0) === null, 'helper: own contact ok, foreign contact refused, 0 (unlink) ok');
$handlers = ['contact.php' => ['link_contact_to_asset' => 'UPDATE assets SET asset_contact_id', 'link_software_to_contact' => 'INSERT INTO software_contacts', 'link_contact_to_credential' => 'UPDATE credentials SET credential_contact_id',
    'link_service_to_contact' => 'INSERT INTO service_contacts', 'link_contact_to_file' => 'INSERT INTO contact_files'],
    'document.php' => ['link_asset_to_document' => 'INSERT INTO asset_documents', 'link_software_to_document' => 'INSERT INTO software_documents', 'move_document' => 'UPDATE documents SET document_folder_id']];
foreach ($handlers as $file => $list) {
    $src = (string) file_get_contents("$root/agent/post/$file");
    foreach ($list as $h => $write) {
        $start = (int) strpos($src, "isset(\$_POST['$h'])");
        $end = (int) strpos($src, "\nif (isset(", $start + 10);
        $body = substr($src, $start, $end - $start);
        $pc = strpos($body, 'referencesOutsideClient(');
        $pn = strpos($body, 'getFieldById(') ?: strpos($body, "SELECT folder_name FROM folders");
        $pw = strpos($body, $write);
        dsF_ok($pc !== false && $pw !== false && $pc < $pw && ($pn === false || $pc < $pn), "$h: department check runs before the name lookup and the write");
    }
}
foreach (['contacts', 'assets'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
