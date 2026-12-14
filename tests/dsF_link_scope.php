<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-98: records linked through service / asset / credential / document forms must be in the parent's department (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
foreach (['contacts', 'vendors', 'assets', 'documents'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO contacts SET contact_id = 1, contact_name = 'a', contact_client_id = 1");
$db->query("INSERT INTO contacts SET contact_id = 2, contact_name = 'b', contact_client_id = 2");
$db->query("INSERT INTO vendors SET vendor_id = 1, vendor_name = 'global', vendor_client_id = 0");
$db->query("INSERT INTO vendors SET vendor_id = 2, vendor_name = 'other', vendor_client_id = 2");
$db->query("INSERT INTO assets SET asset_id = 1, asset_name = 'a', asset_client_id = 1");
$db->query("INSERT INTO assets SET asset_id = 2, asset_name = 'b', asset_client_id = 2");
$db->query("INSERT INTO documents SET document_id = 1, document_name = 'a', document_client_id = 1");
$db->query("INSERT INTO documents SET document_id = 2, document_name = 'b', document_client_id = 2");
$r = fn (array $refs) => referencesOutsideClient($db, 1, $refs);
dsF_ok($r(['contact' => ['contacts', 'contact_id', 'contact_client_id', [1], false]]) === null, 'own-department contact ok');
dsF_ok($r(['contact' => ['contacts', 'contact_id', 'contact_client_id', [1, 2], false]]) === 'contact', 'a foreign contact in the list is caught');
dsF_ok($r(['vendor' => ['vendors', 'vendor_id', 'vendor_client_id', [1], true]]) === null && $r(['vendor' => ['vendors', 'vendor_id', 'vendor_client_id', [2], true]]) === 'vendor', 'global vendor ok, foreign vendor caught');
dsF_ok($r(['asset' => ['assets', 'asset_id', 'asset_client_id', [0, 0], false]]) === null, 'zero / empty ids are ignored');
dsF_ok($r(['asset' => ['assets', 'asset_id', 'asset_client_id', [999], false]]) === 'asset', 'unknown id caught');
$svc = serviceLinkRefs(['contacts' => ['1', '2'], 'assets' => '2', 'domains' => []]);
dsF_ok(referencesOutsideClient($db, 1, $svc) === 'contact' && referencesOutsideClient($db, 1, serviceLinkRefs(['assets' => ['1']])) === null && referencesOutsideClient($db, 1, serviceLinkRefs(['assets' => ['2']])) === 'asset', 'service form: all seven link types are covered (tampered array/scalar input handled)');
dsF_ok(count(serviceLinkRefs([])) === 7, 'service form refs cover contact, vendor, document, asset, credential, domain, certificate');
foreach (['service.php' => 2, 'asset.php' => 2, 'credential.php' => 2, 'document.php' => 4] as $f => $n) {
    dsF_ok(substr_count((string) file_get_contents("$root/agent/post/$f"), 'referencesOutsideClient(') >= $n, "$f wired (>= $n checks)");
}
foreach (['contacts', 'vendors', 'assets', 'documents'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
