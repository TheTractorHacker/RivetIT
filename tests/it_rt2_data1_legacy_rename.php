<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 (IT-DATA-1): the legacy-name rename tool, against the scratch DB and a temp uploads folder. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/legacy_upload_rename.php';
$db = dsF_db();
foreach (['ticket_attachments', 'files', 'ticket_replies', 'tickets'] as $t) { $db->query("DELETE FROM $t"); }
$up = sys_get_temp_dir() . '/rt2_up_' . bin2hex(random_bytes(3));
mkdir("$up/tickets/7", 0777, true); mkdir("$up/clients/3", 0777, true);
$leg = md5('a') . 'Zx.pdf'; $leg2 = md5('b') . 'a-.png'; $inl = md5('c') . 'Qq.png'; $newer = bin2hex(random_bytes(16)) . '.pdf';
foreach (["tickets/7/$leg", "tickets/7/$inl", "tickets/7/$newer", "clients/3/$leg2", "clients/3/thumbnail_$leg2", "clients/3/preview_$leg2"] as $f) { file_put_contents("$up/$f", "data-$f"); }
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 1, ticket_attachment_name = 'a.pdf', ticket_attachment_reference_name = '$leg', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 2, ticket_attachment_name = 'c.png', ticket_attachment_reference_name = '$inl', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 3, ticket_attachment_name = 'n.pdf', ticket_attachment_reference_name = '$newer', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO files SET file_id = 1, file_name = 'b.png', file_reference_name = '$leg2', file_client_id = 3");
$db->query("INSERT INTO ticket_replies SET ticket_reply_id = 1, ticket_reply = '<img src=\"/uploads/tickets/7/$inl\">', ticket_reply_type = 'Public', ticket_reply_by = 1, ticket_reply_ticket_id = 7");
$r = rivetRenameLegacyUploads($db, $up, false);
dsF_ok($r['renamed'] === 0 && count($r['planned']) === 2 && is_file("$up/tickets/7/$leg"), 'dry run plans 2 renames and touches nothing');
dsF_ok(count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'inside ticket text'), 'the inline-referenced file is skipped and reported');
$r = rivetRenameLegacyUploads($db, $up, true);
dsF_ok($r['renamed'] === 2, '--apply renames the two plain legacy files');
$ref = fn (string $sql) => (string) $db->query($sql)->fetch_row()[0];
$n1 = $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 1");
$n2 = $ref("SELECT file_reference_name FROM files WHERE file_id = 1");
dsF_ok(preg_match('/^[0-9a-f]{32}\.pdf$/', $n1) === 1 && is_file("$up/tickets/7/$n1") && !is_file("$up/tickets/7/$leg"), 'ticket attachment: row and file carry the new random name');
dsF_ok(preg_match('/^[0-9a-f]{32}\.png$/', $n2) === 1 && is_file("$up/clients/3/$n2") && is_file("$up/clients/3/thumbnail_$n2") && is_file("$up/clients/3/preview_$n2") && !is_file("$up/clients/3/$leg2"), 'client file: file, thumbnail and preview moved together');
dsF_ok(is_file("$up/tickets/7/$inl") && $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 2") === $inl, 'inline-referenced file untouched');
dsF_ok($ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 3") === $newer && is_file("$up/tickets/7/$newer"), 'an already-random name is untouched');
$r = rivetRenameLegacyUploads($db, $up, true);
dsF_ok($r['renamed'] === 0, 'second run: nothing left to rename (idempotent)');
// IT-RT3 (#81): three rows share one legacy file (a copied attachment): ONE rename, every row follows, nothing is left pointing at a missing name
$sh = md5('shared') . 'Ab.pdf';
file_put_contents("$up/tickets/7/$sh", 'shared-bytes');
foreach ([11, 12, 13] as $i) { $db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = $i, ticket_attachment_name = 's$i.pdf', ticket_attachment_reference_name = '$sh', ticket_attachment_ticket_id = 7"); }
$r = rivetRenameLegacyUploads($db, $up, false);
dsF_ok(count($r['planned']) === 1 && str_contains($r['planned'][0], 'shared by 3 rows'), 'dry run: the shared file is one planned rename and says it is shared by 3 rows');
$r = rivetRenameLegacyUploads($db, $up, true);
$names = [];
$q = $db->query("SELECT DISTINCT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id IN (11,12,13)");
while ($row = $q->fetch_row()) { $names[] = $row[0]; }
dsF_ok($r['renamed'] === 1 && count($names) === 1 && $names[0] !== $sh && is_file("$up/tickets/7/{$names[0]}") && !is_file("$up/tickets/7/$sh"), 'apply: all 3 rows carry the same new name and the file is there under it (no row left on the old name)');
dsF_ok(count($r['mapping']) === 1 && str_contains($r['mapping'][0], $sh) && str_contains($r['mapping'][0], $names[0]), 'the old -> new mapping is reported');
exec('rm -rf ' . escapeshellarg($up));
foreach (['ticket_attachments', 'files', 'ticket_replies', 'tickets'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
