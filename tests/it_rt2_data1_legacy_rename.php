<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 (IT-DATA-1) + IT-RT3: the legacy-name rename tool, against the scratch DB and a temp uploads folder. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/legacy_upload_rename.php';
$db = dsF_db();
$tables = ['ticket_attachments', 'files', 'ticket_replies', 'tickets', 'assets', 'contacts'];
foreach ($tables as $t) { $db->query("DELETE FROM $t"); }
$up = sys_get_temp_dir() . '/rt2_up_' . bin2hex(random_bytes(3));
foreach (['tickets/7', 'tickets/8', 'clients/3', 'clients/4'] as $d) { mkdir("$up/$d", 0777, true); }
$leg = md5('a') . 'Zx.pdf'; $leg2 = md5('b') . 'a-.png'; $inl = md5('c') . 'Qq.png'; $newer = bin2hex(random_bytes(16)) . '.pdf';
$tiny = md5('t') . 'Tm.png'; $dupe = md5('d') . 'Dd.pdf'; $orph = md5('o') . 'Or.pdf'; $photo = md5('p') . 'Ph.png'; $own0 = md5('z') . 'Zz.pdf'; $unref = md5('u') . 'Un.png';
foreach (["tickets/7/$leg", "tickets/7/$inl", "tickets/7/$newer", "tickets/7/$tiny", "tickets/7/$dupe", "tickets/8/$dupe", "clients/3/$leg2", "clients/3/thumbnail_$leg2", "clients/3/preview_$leg2", "clients/3/$photo", "clients/3/$unref", "tickets/7/$own0"] as $f) { file_put_contents("$up/$f", "data-$f"); }
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 1, ticket_attachment_name = 'a.pdf', ticket_attachment_reference_name = '$leg', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 2, ticket_attachment_name = 'c.png', ticket_attachment_reference_name = '$inl', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 3, ticket_attachment_name = 'n.pdf', ticket_attachment_reference_name = '$newer', ticket_attachment_ticket_id = 7");
// two attachment rows that point at the SAME file (restored/imported data), and the same bytes in ticket 8's own folder
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 4, ticket_attachment_name = 'd1.pdf', ticket_attachment_reference_name = '$dupe', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 5, ticket_attachment_name = 'd2.pdf', ticket_attachment_reference_name = '$dupe', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 6, ticket_attachment_name = 'd3.pdf', ticket_attachment_reference_name = '$dupe', ticket_attachment_ticket_id = 8");
// a row with no owner, a row whose file is gone
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 7, ticket_attachment_name = 'z.pdf', ticket_attachment_reference_name = '$own0', ticket_attachment_ticket_id = 0");
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 8, ticket_attachment_name = 'o.pdf', ticket_attachment_reference_name = '$orph', ticket_attachment_ticket_id = 7");
$db->query("INSERT INTO files SET file_id = 1, file_name = 'b.png', file_reference_name = '$leg2', file_client_id = 3");
$db->query("INSERT INTO assets SET asset_id = 1, asset_name = 'pc', asset_client_id = 3, asset_photo = '$photo'");
$db->query("INSERT INTO tickets SET ticket_id = 7, ticket_client_id = 3, ticket_subject = 's', ticket_details = '<p>see <a href=\"/uploads/tickets/7/$leg\">doc</a></p>'");
$db->query("INSERT INTO ticket_replies SET ticket_reply_id = 1, ticket_reply = '<img src=\"/uploads/tickets/7/$inl\"> and <img src=\"/uploads/tickets/7/$tiny\"> and again <img src=\"/uploads/tickets/7/$tiny\">', ticket_reply_type = 'Public', ticket_reply_by = 1, ticket_reply_ticket_id = 7");
// ticket 8's text names ITS OWN copy of the shared name, and ticket 9's text names ticket 7's folder
$db->query("INSERT INTO ticket_replies SET ticket_reply_id = 2, ticket_reply = '<a href=\"/uploads/tickets/8/$dupe\">mine</a>', ticket_reply_type = 'Public', ticket_reply_by = 1, ticket_reply_ticket_id = 8");
// ticket 9's reply names ticket 7's file: a cross-ticket reference, reported and never rewritten
$db->query("INSERT INTO ticket_replies SET ticket_reply_id = 3, ticket_reply = '<a href=\"/uploads/tickets/7/$leg\">other ticket</a>', ticket_reply_type = 'Public', ticket_reply_by = 1, ticket_reply_ticket_id = 9");
$r = rivetRenameLegacyUploads($db, $up, false);
dsF_ok(str_contains(implode("\n", $r['skipped']), 'ticket_replies#3 (ticket 9) names tickets/7/') && str_contains(implode("\n", $r['skipped']), 'cross-ticket'), 'dry run reports the cross-ticket reference for manual review');
dsF_ok($r['renamed'] === 0 && is_file("$up/tickets/7/$leg") && is_file("$up/tickets/7/$tiny"), 'dry run touches nothing');
// planned: leg, inl, dupe(7), dupe(8), leg2, photo, tiny (no row)  = 7
dsF_ok(count($r['planned']) === 7, 'dry run plans one rename per FILE, including the TinyMCE image with no row and the shared one (got ' . count($r['planned']) . ')');
dsF_ok(count(array_filter($r['planned'], fn ($l) => str_contains($l, 'shared by several rows'))) === 1, 'dry run says which file is shared by several rows');
$sk = implode("\n", $r['skipped']);
dsF_ok(str_contains($sk, 'has no owner') && str_contains($sk, "$orph: file not found") && str_contains($sk, "clients/3/$unref: legacy name, but no row"), 'dry run reports: owner-0 row, missing file, and an unreferenced legacy file');
$r = rivetRenameLegacyUploads($db, $up, true);
dsF_ok(str_contains((string) $db->query("SELECT ticket_reply FROM ticket_replies WHERE ticket_reply_id = 3")->fetch_row()[0], "/uploads/tickets/7/$leg"), 'ticket 9\'s text naming ticket 7\'s folder is left exactly as it was');
dsF_ok($r['renamed'] === 7, '--apply renames 7 files');
// IT-RT4: the library returns the old -> new mapping the CLI prints (a merge dropped it: "Undefined array key mapping" on every run)
dsF_ok(count($r['mapping']) === 7 && count(array_filter($r['mapping'], fn ($l) => preg_match('~^[a-z]+/\d+/[0-9a-f]{32}[A-Za-z0-9_-]{2}\.[a-z]+ -> [a-z]+/\d+/[0-9a-f]{32}\.[a-z]+$~', $l) === 1)) === 7, '--apply returns an old -> new mapping line for every renamed file');
$ref = fn (string $sql) => (string) $db->query($sql)->fetch_row()[0];
$n1 = $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 1");
$n2 = $ref("SELECT file_reference_name FROM files WHERE file_id = 1");
dsF_ok(preg_match('/^[0-9a-f]{32}\.pdf$/', $n1) === 1 && is_file("$up/tickets/7/$n1") && !is_file("$up/tickets/7/$leg"), 'ticket attachment: row and file carry the new random name');
dsF_ok(str_contains($ref("SELECT ticket_details FROM tickets WHERE ticket_id = 7"), "/uploads/tickets/7/$n1\"") && !str_contains($ref("SELECT ticket_details FROM tickets WHERE ticket_id = 7"), $leg), 'the link in the ticket text was rewritten with it');
dsF_ok(preg_match('/^[0-9a-f]{32}\.png$/', $n2) === 1 && is_file("$up/clients/3/$n2") && is_file("$up/clients/3/thumbnail_$n2") && is_file("$up/clients/3/preview_$n2") && !is_file("$up/clients/3/$leg2"), 'client file: file, thumbnail and preview moved together');
$n3 = $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 2");
dsF_ok($n3 !== $inl && is_file("$up/tickets/7/$n3") && str_contains($ref("SELECT ticket_reply FROM ticket_replies WHERE ticket_reply_id = 1"), "/uploads/tickets/7/$n3"), 'inline-referenced attachment is renamed and its <img> rewritten (was: skipped)');
$reply1 = $ref("SELECT ticket_reply FROM ticket_replies WHERE ticket_reply_id = 1");
preg_match_all('~/uploads/tickets/7/([0-9a-f]{32}\.png)~', $reply1, $mt);
dsF_ok(!str_contains($reply1, $tiny) && count($mt[1]) === 3 && $mt[1][1] === $mt[1][2] && is_file("$up/tickets/7/{$mt[1][1]}") && !is_file("$up/tickets/7/$tiny"), 'TinyMCE image with no attachment row: file renamed, BOTH references in the reply rewritten to the same new name');
$d4 = $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 4");
dsF_ok($d4 === $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 5") && $d4 !== $dupe && is_file("$up/tickets/7/$d4"), 'two rows naming the same file: renamed once, BOTH rows updated (second no longer dangles)');
$d6 = $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 6");
dsF_ok($d6 !== $d4 && is_file("$up/tickets/8/$d6") && !is_file("$up/tickets/8/$dupe") && str_contains($ref("SELECT ticket_reply FROM ticket_replies WHERE ticket_reply_id = 2"), "/uploads/tickets/8/$d6"), 'the same bytes in ticket 8: its own file, row and link renamed; ticket 7\'s rename did not touch them');
dsF_ok(preg_match('/^[0-9a-f]{32}\.png$/', $ref("SELECT asset_photo FROM assets WHERE asset_id = 1")) === 1 && !is_file("$up/clients/3/$photo"), 'an asset photo under uploads/clients is renamed with its row');
dsF_ok(is_file("$up/tickets/7/$newer") && $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 3") === $newer, 'an already-random name is untouched');
dsF_ok(is_file("$up/clients/3/$unref") && is_file("$up/tickets/7/$own0"), 'unreferenced and owner-less files are left in place');
$r = rivetRenameLegacyUploads($db, $up, true);
dsF_ok($r['renamed'] === 0, 'second run: nothing left to rename (idempotent)');
// a failed database update undoes the file rename
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 20, ticket_attachment_name = 'r.pdf', ticket_attachment_reference_name = '" . md5('r') . "Rr.pdf', ticket_attachment_ticket_id = 7");
file_put_contents("$up/tickets/7/" . md5('r') . 'Rr.pdf', 'x');
$db->query("CREATE TRIGGER rt3_fail BEFORE UPDATE ON ticket_attachments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
$r = rivetRenameLegacyUploads($db, $up, true);
$db->query("DROP TRIGGER rt3_fail");
dsF_ok($r['renamed'] === 0 && is_file("$up/tickets/7/" . md5('r') . 'Rr.pdf') && $ref("SELECT ticket_attachment_reference_name FROM ticket_attachments WHERE ticket_attachment_id = 20") === md5('r') . 'Rr.pdf', 'a failed row update moves the file back and leaves the row alone');
// IT-RT4: the CLI itself, run in a throwaway app tree (config.php hands it this scratch connection): no PHP warnings, and the renamed list is printed
$app = sys_get_temp_dir() . '/rt4_cli_' . bin2hex(random_bytes(3));
mkdir("$app/scripts", 0777, true); mkdir("$app/includes", 0777, true); mkdir("$app/uploads/tickets/7", 0777, true);
copy($root . '/scripts/rename_legacy_uploads.php', "$app/scripts/rename_legacy_uploads.php");
copy($root . '/includes/legacy_upload_rename.php', "$app/includes/legacy_upload_rename.php");
file_put_contents("$app/functions.php", "<?php\n");
file_put_contents("$app/config.php", "<?php\nrequire_once " . var_export(__DIR__ . '/dsF_lib.php', true) . ";\n\$GLOBALS['mysqli'] = dsF_db();\n");
$cliLeg = md5('cli') . 'Cl.pdf';
file_put_contents("$app/uploads/tickets/7/$cliLeg", 'x');
$db->query("INSERT INTO ticket_attachments SET ticket_attachment_id = 30, ticket_attachment_name = 'c.pdf', ticket_attachment_reference_name = '$cliLeg', ticket_attachment_ticket_id = 7");
$cli = fn (string $args) => (string) shell_exec(PHP_BINARY . ' -d mysqli.default_socket=' . escapeshellarg((string) ini_get('mysqli.default_socket')) . ' ' . escapeshellarg("$app/scripts/rename_legacy_uploads.php") . " $args 2>&1");
$dry = $cli('');
dsF_ok(!preg_match('/warning|deprecated|notice|undefined/i', $dry) && str_contains($dry, "would rename  tickets/7/$cliLeg (") && str_contains($dry, '1 file(s) would be renamed'), 'CLI dry run: lists the planned rename, no PHP warnings');
$out = $cli('--apply');
dsF_ok(!preg_match('/warning|deprecated|notice|undefined/i', $out) && preg_match('~renamed       tickets/7/' . preg_quote($cliLeg, '~') . ' -> tickets/7/[0-9a-f]{32}\.pdf~', $out) === 1 && str_contains($out, 'Renamed 1 file(s)'), 'CLI --apply: prints the old -> new list and the total, no PHP warnings');
exec('rm -rf ' . escapeshellarg($app));
exec('rm -rf ' . escapeshellarg($up));
foreach ($tables as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
