<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT4: legacy-rename mapping + client-file links in ticket text, guard sweep never writes through a symlink (scratch DB + a temp uploads tree under /tmp). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
require_once $root . '/includes/legacy_upload_rename.php';
foreach (['ticket_attachments', 'files', 'assets', 'contacts', 'locations', 'racks', 'tickets', 'ticket_replies'] as $t) { $db->query("DELETE FROM $t"); }
$up = sys_get_temp_dir() . '/rt4up_' . bin2hex(random_bytes(4));
register_shutdown_function(function () use ($up) { if (is_dir($up)) { exec('rm -rf ' . escapeshellarg($up)); } });
mkdir("$up/clients/1", 0777, true); mkdir("$up/tickets/1", 0777, true);
$c = md5('c') . 'ab.png';
file_put_contents("$up/clients/1/$c", 'x');
$db->query("INSERT INTO files SET file_id = 1, file_name = 'c.png', file_reference_name = '$c', file_client_id = 1");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_subject = 's', ticket_details = '<img src=\"/uploads/clients/1/$c\"> and <img src=\"/uploads/clients/2/$c\">'");
$plan = rivetRenameLegacyUploads($db, $up, false);
dsF_ok(array_key_exists('mapping', $plan) && count($plan['planned']) === 1 && !preg_match('/-> [0-9a-f]{32}/', $plan['planned'][0]), 'dry run returns the mapping key and does not show an illustrative random name');
$r = rivetRenameLegacyUploads($db, $up, true);
dsF_ok($r['renamed'] === 1 && count($r['mapping']) === 1 && str_starts_with($r['mapping'][0], "clients/1/$c -> clients/1/"), '--apply returns old -> new for every renamed file');
$new = basename(explode(' -> ', $r['mapping'][0])[1]);
$body = (string) $db->query("SELECT ticket_details FROM tickets WHERE ticket_id = 1")->fetch_row()[0];
dsF_ok(str_contains($body, "/uploads/clients/1/$new") && !str_contains($body, "/uploads/clients/1/$c"), 'a ticket-text link to uploads/clients/<id>/<legacy name> is rewritten to the new name');
dsF_ok(str_contains($body, "/uploads/clients/2/$c") && count(array_filter($r['skipped'], fn($l) => str_contains($l, "clients/2/$c"))) === 1, 'a link naming ANOTHER client folder is left alone and reported');
// IT-RT5: a client-2 file linked from a client-1 ticket is never rewritten (its new URL would be handed to client 1's readers), reported instead
$x = md5('x') . 'cd.pdf';
mkdir("$up/clients/2", 0777, true); file_put_contents("$up/clients/2/$x", 'y');
$db->query("INSERT INTO files SET file_id = 2, file_name = 'x.pdf', file_reference_name = '$x', file_client_id = 2");
$db->query("INSERT INTO tickets SET ticket_id = 10, ticket_client_id = 1, ticket_subject = 's', ticket_details = '<a href=\"/uploads/clients/2/$x\">x</a>'");
$db->query("INSERT INTO tickets SET ticket_id = 11, ticket_client_id = 2, ticket_subject = 's', ticket_details = '<a href=\"/uploads/clients/2/$x\">x</a>'");
$r2 = rivetRenameLegacyUploads($db, $up, true);
$b10 = (string) $db->query("SELECT ticket_details FROM tickets WHERE ticket_id = 10")->fetch_row()[0];
$b11 = (string) $db->query("SELECT ticket_details FROM tickets WHERE ticket_id = 11")->fetch_row()[0];
dsF_ok(str_contains($b10, "/uploads/clients/2/$x") && count(array_filter($r2['skipped'], fn($l) => str_contains($l, 'cross-client reference') && str_contains($l, "clients/2/$x"))) === 1, 'client 1 ticket naming client 2 file: link left alone and reported as cross-client');
dsF_ok(!str_contains($b11, $x) && str_contains($b11, '/uploads/clients/2/'), 'the same link inside client 2 own ticket is rewritten to the new name');
// CLI no longer warns
$src = (string) file_get_contents($root . '/scripts/rename_legacy_uploads.php');
dsF_ok(str_contains($src, "\$r['mapping']") && array_key_exists('mapping', $r), 'the CLI reads a mapping key the library returns');

// guard sweep: a dangling index.php symlink is never written through
$g = sys_get_temp_dir() . '/rt4guard_' . bin2hex(random_bytes(4));
register_shutdown_function(function () use ($g) { if (is_dir($g)) { exec('rm -rf ' . escapeshellarg($g)); } });
mkdir("$g/up/tickets/3", 0777, true); mkdir("$g/outside", 0777, true); mkdir("$g/up/kb/9", 0777, true);
symlink("$g/outside/target-index", "$g/up/tickets/3/index.php");
symlink("$g/outside/target-htaccess", "$g/up/kb/9/.htaccess");
exec(PHP_BINARY . ' ' . escapeshellarg($root . '/scripts/guard_upload_folders.php') . ' ' . escapeshellarg("$g/up") . ' 2>&1', $o, $rc);
dsF_ok($rc === 1 && !file_exists("$g/outside/target-index") && !file_exists("$g/outside/target-htaccess"), 'guard sweep did not create the targets of dangling index.php / .htaccess symlinks');
dsF_ok(is_file("$g/up/kb/9/index.php") && count(array_filter($o, fn($l) => str_contains($l, 'is a symlink'))) === 2, 'the sweep still guards the folder and reports both symlinks');
foreach (['ticket_attachments', 'files', 'tickets'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
