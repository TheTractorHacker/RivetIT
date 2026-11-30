<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-101 (project/vendor department checks) and IT-DS-100 (guest link rotation wiring) (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
$db->query("DELETE FROM projects");
$db->query("INSERT INTO projects SET project_id = 1, project_name = 'a', project_client_id = 1");
$db->query("INSERT INTO projects SET project_id = 2, project_name = 'b', project_client_id = 2");
$db->query("INSERT INTO projects SET project_id = 3, project_name = 'g', project_client_id = 0");
dsF_ok(!ticketProjectOutsideClient($db, 1, 1), 'own-department project ok');
dsF_ok(ticketProjectOutsideClient($db, 1, 2), 'another department\'s project refused (name is no longer echoed back)');
dsF_ok(!ticketProjectOutsideClient($db, 1, 3) && !ticketProjectOutsideClient($db, 1, 0), 'global project and clearing the link ok');
dsF_ok(ticketProjectOutsideClient($db, 1, 99), 'unknown project refused');
$t = (string) file_get_contents($root . '/agent/post/ticket.php');
dsF_ok(substr_count($t, 'ticketProjectOutsideClient(') >= 2, 'edit_ticket_project and bulk_add_ticket_project both check (more in IR18)');
dsF_ok(preg_match('/IT-DS-101: the vendor must be global.*?ticketReferenceOutsideClient\(\$client_id, 0, 0, 0, \$vendor_id\)/s', $t) === 1, 'edit_ticket_vendor checks the vendor');
dsF_ok(substr_count($t, 'ticketRotateGuestKey(') >= 3 && str_contains($t, 'IT-DS-100'), 'watcher removal and contact change rotate ticket_url_key');
$db->query("DELETE FROM projects");
dsF_done();
