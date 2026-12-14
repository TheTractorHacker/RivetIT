<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3-PANEL-GUARD: the endpoint-panel attachment path and the one-time sweep guard uploads/ folders (scratch DB + RAM dir). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
// vendor/rivet-core may be absent in a scratch checkout: stub just the interface the gateway implements
if (!interface_exists('RivetCore\\Panel\\Contracts\\PanelTicketGatewayInterface')) { eval('namespace RivetCore\\Panel\\Contracts; interface PanelTicketGatewayInterface {}'); }
require_once $root . '/src/Core/Adapter/Endpoint/EndpointPanelGateway.php';
$db = dsF_db();
$tmp = sys_get_temp_dir() . '/rt3guard_' . bin2hex(random_bytes(4));
mkdir($tmp, 0755, true);
// 1) the gateway's storeAttachments, through its own test override, creating a brand-new ticket folder
putenv('RIVETIT_PANEL_TEST_UPLOADS_DIR=' . $tmp);
$gw = new \ITFlow\Core\Adapter\Endpoint\EndpointPanelGateway($db);
$m = new ReflectionMethod($gw, 'storeAttachments'); $m->setAccessible(true);
$m->invoke($gw, 777001, 1, [['filename' => 'a.png', 'content_type' => 'image/png', 'bytes' => "\x89PNG"]]);
$files = array_values(array_diff(scandir("$tmp/tickets/777001") ?: [], ['.', '..']));
dsF_ok(is_file("$tmp/tickets/777001/index.php") && count($files) === 2, 'panel attachment folder has the index.php guard next to the random-named file (was: file only) - ' . implode(',', $files));
dsF_ok(is_file("$tmp/tickets/index.php"), 'the uploads/tickets parent is guarded too');
$db->query("DELETE FROM ticket_attachments WHERE ticket_attachment_ticket_id = 777001");
// 2) the sweep
$up = "$tmp/sweep"; foreach (['clients/5/docs', 'kb/9', 'tickets/3', 'task_attachments'] as $d) { mkdir("$up/$d", 0755, true); }
file_put_contents("$up/tickets/3/f.bin", 'x'); file_put_contents("$up/tickets/3/index.php", 'KEEP');
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/guard_upload_folders.php');
exec("$cmd --dry-run " . escapeshellarg($up), $o, $rc);
dsF_ok($rc === 0 && !is_file("$up/clients/5/index.php"), 'sweep --dry-run changes nothing');
exec("$cmd " . escapeshellarg($up), $o, $rc);
dsF_ok($rc === 0 && is_file("$up/index.php") && is_file("$up/clients/5/docs/index.php") && is_file("$up/kb/9/index.php") && is_file("$up/tickets/3/index.php"), 'sweep guards every folder, including the root');
dsF_ok(file_get_contents("$up/tickets/3/index.php") === 'KEEP', 'an existing guard file is never overwritten');
dsF_ok(is_file("$up/kb/9/.htaccess") && is_file("$up/task_attachments/.htaccess") && !is_file("$up/clients/5/.htaccess"), 'kb / task_attachments folders also get Require all denied; others do not');
exec("$cmd " . escapeshellarg($up) . " 2>&1", $o2, $rc);
dsF_ok(str_contains(implode("\n", $o2), '0 change(s) made'), 'a second run is a no-op');
exec("$cmd " . escapeshellarg($tmp . '/nope') . ' 2>&1', $o3, $rc3);
dsF_ok($rc3 === 2, 'a missing folder is refused with exit 2');
// IT-RT4: a dangling symlink planted at index.php / .htaccess is never written through (it used to create the link's target anywhere the user can write)
$sw = "$tmp/sweep2"; $outside = "$tmp/outside"; mkdir($outside, 0755, true);
foreach (['clients/9', 'kb/sub', 'training'] as $d) { mkdir("$sw/$d", 0755, true); }
symlink('../../../outside/created-index.php', "$sw/clients/9/index.php");
symlink('../../../outside/sudoers-zz', "$sw/kb/sub/.htaccess");
symlink('../../outside/dangling-ht', "$sw/training/.htaccess");
exec("$cmd " . escapeshellarg($sw) . ' 2>&1', $o4, $rc4);
dsF_ok(!file_exists("$outside/created-index.php") && !file_exists("$outside/sudoers-zz") && !file_exists("$outside/dangling-ht") && is_link("$sw/clients/9/index.php"), 'sweep: dangling symlinks at index.php / .htaccess are not written through');
dsF_ok($rc4 === 1 && str_contains(implode("\n", $o4), 'left alone'), 'sweep: exits 1 and says which links it left alone (so the restore warns)');
dsF_ok(is_file("$sw/kb/sub/index.php") && is_file("$sw/kb/index.php"), 'sweep: the other folders are still guarded');
// refuses to run as root
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    exec("$cmd " . escapeshellarg($sw) . ' 2>&1', $o5, $rc5);
    dsF_ok($rc5 === 2 && str_contains(implode("\n", $o5), 'sudo -u www-data'), 'sweep: refuses to run as root');
} else { echo "SKIP  root refusal (not running as root)\n"; }
dsF_ok(str_contains((string) file_get_contents($root . '/scripts/guard_upload_folders.php'), 'posix_geteuid() === 0'), 'sweep: the script carries the as-root refusal');
exec('rm -rf ' . escapeshellarg($tmp));
dsF_done();
