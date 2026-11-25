<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane D (source-level; the modal needs a full session to render): the ticket edit form tells a DELETED location / vendor (row gone) from one of another department,
 * offers it as value 0 so Save clears it, and marks an archived current entry "(archived)". */
require __DIR__ . '/dsF_lib.php';
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/modals/ticket/ticket_edit.php');
dsF_ok(str_contains($src, 'Deleted location - will be cleared') && str_contains($src, 'Deleted vendor - will be cleared'), '1a: deleted location / vendor have their own label');
dsF_ok(preg_match('/\$location_gone.*?elseif \(intval\(\$location_id\) > 0 && ticketReferenceOutsideClient/s', $src) === 1 && preg_match('/\$vendor_gone.*?elseif \(intval\(\$vendor_id\) > 0 && ticketReferenceOutsideClient/s', $src) === 1, '1b: the "another department / keep" label applies only when the row still exists');
dsF_ok(preg_match('/Deleted location - will be cleared<\/option>/', $src) === 1 && preg_match_all("/<option selected value=\"0\">Deleted/", $src) === 2, '1c: the deleted entry posts value 0 (Save clears it)');
dsF_ok(str_contains($src, 'location_archived_at') && str_contains($src, "(archived)") && str_contains($src, 'vendor_archived_at'), '1d: archived current entries are marked');
dsF_done();
