<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-9 (regression; already fixed on the base by IT-DS-21): every agent pop-up addressed with ?client_id= is gated by the
 * central guard in includes/modal_header.php, and the guard decides like enforceClientAccess() (scratch DB). */
require __DIR__ . '/rtB_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
require_once $root . '/includes/modal_client_guard.php';
$db->query("DELETE FROM user_client_permissions");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
dsF_ok(modalClientAccessAllowed($db, 5, false, 1) === true, 'D9: restricted agent may open own department modals');
dsF_ok(modalClientAccessAllowed($db, 5, false, 2) === false, 'D9: restricted agent is refused another department (service_add?client_id=<Bravo>)');
dsF_ok(modalClientAccessAllowed($db, 5, false, 0) === true && modalClientAccessAllowed($db, 5, false, -1) === false, 'D9: department 0 passes, negative ids refused');
dsF_ok(modalClientAccessAllowed($db, 9, false, 2) === true, 'D9: an unrestricted agent (no permission rows) may open any department');
dsF_ok(modalClientAccessAllowed($db, 5, true, 2) === true, 'D9: admin may open any department');
dsF_ok(modalIsAgentPopup('/agent/modals/service/service_add.php') && !modalIsAgentPopup('/admin/modals/x.php'), 'D9: agent pop-up path detection');
$hdr = (string) file_get_contents($root . '/includes/modal_header.php');
dsF_ok(str_contains($hdr, "isset(\$_GET['client_id'])") && str_contains($hdr, 'modalClientAccessAllowed(') && str_contains($hdr, 'http_response_code(403)'), 'D9: modal_header.php applies the guard and answers 403');
// Every pop-up that reads ?client_id must pass through modal_header.php (static fragments included by a page are not pop-ups).
$bad = [];
// client_credit_add.php is a static template included by a department page (it renders $credit_balance from that page); it queries nothing.
$static_fragments = ['agent/modals/client/client_credit_add.php'];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/agent/modals', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $s = (string) file_get_contents($f->getPathname());
    if (preg_match('/\$_(GET|REQUEST)\[[\'"]client_id[\'"]\]/', $s) && !str_contains($s, 'modal_header.php') && !in_array(substr($f->getPathname(), strlen($root) + 1), $static_fragments, true)) { $bad[] = substr($f->getPathname(), strlen($root) + 1); }
}
dsF_ok($bad === [], 'D9: no agent pop-up reads ?client_id without modal_header.php' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));
$db->query("DELETE FROM user_client_permissions");
dsF_done();
