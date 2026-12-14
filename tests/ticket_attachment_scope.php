<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/dsF_lib.php';
/* Ticket attachment "View": who may open which attachment (agent/includes/ticket_attachment_lookup.php, used by agent/ticket_attachment.php and
 * client/ticket_attachment.php). Runs the real lookup functions against a scratch database (RIVETIT_TEST_DB_*; creates the three small tables it needs
 * if the scratch DB is empty, and removes only its own rows). */
$root = dirname(__DIR__);
$db = dsF_db(); $mysqli = $db;
require_once $root . '/agent/includes/ticket_attachment_lookup.php';

$db->query("CREATE TABLE IF NOT EXISTS tickets (ticket_id INT AUTO_INCREMENT PRIMARY KEY, ticket_client_id INT NOT NULL DEFAULT 0, ticket_contact_id INT NOT NULL DEFAULT 0)");
$db->query("CREATE TABLE IF NOT EXISTS ticket_replies (ticket_reply_id INT AUTO_INCREMENT PRIMARY KEY, ticket_reply_ticket_id INT NOT NULL, ticket_reply_type VARCHAR(20) NOT NULL DEFAULT 'Public', ticket_reply_archived_at DATETIME NULL)");
$db->query("CREATE TABLE IF NOT EXISTS ticket_attachments (ticket_attachment_id INT AUTO_INCREMENT PRIMARY KEY, ticket_attachment_name VARCHAR(255) NOT NULL, ticket_attachment_reference_name VARCHAR(255) NOT NULL, ticket_attachment_created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, ticket_attachment_ticket_id INT NOT NULL, ticket_attachment_reply_id INT NULL)");
$db->query("DELETE FROM ticket_attachments"); $db->query("DELETE FROM ticket_replies"); $db->query("DELETE FROM tickets");

// ticket 1: department 10, raised by contact 100.  ticket 2: department 20, contact 200.  ticket 3: no department (0), contact 0.  ticket 4: dept 10, contact 101.
$db->query("INSERT INTO tickets (ticket_id, ticket_client_id, ticket_contact_id) VALUES (1,10,100),(2,20,200),(3,0,0),(4,10,101)");
$db->query("INSERT INTO ticket_replies (ticket_reply_id, ticket_reply_ticket_id, ticket_reply_type, ticket_reply_archived_at) VALUES
  (11,1,'Public',NULL),(12,1,'Internal',NULL),(13,1,'Client',NULL),(14,1,'Public','2026-01-01 00:00:00'),(15,1,'System',NULL),(16,2,'Public',NULL)");
$db->query("INSERT INTO ticket_attachments (ticket_attachment_id, ticket_attachment_name, ticket_attachment_reference_name, ticket_attachment_ticket_id, ticket_attachment_reply_id) VALUES
  (1,'t1.jpg','r1.jpg',1,NULL),(2,'t2.jpg','r2.jpg',2,NULL),(3,'t3.jpg','r3.jpg',3,NULL),(4,'t4.jpg','r4.jpg',4,NULL),
  (21,'pub.jpg','r21.jpg',1,11),(22,'internal.jpg','r22.jpg',1,12),(23,'client.jpg','r23.jpg',1,13),(24,'archived.jpg','r24.jpg',1,14),(25,'system.jpg','r25.jpg',1,15),
  (26,'cross.jpg','r26.jpg',1,16),(27,'dangling.jpg','r27.jpg',1,999)");

$A = static fn(int $id, string $access) => ticketAttachmentFindForAgent($GLOBALS['mysqli'], $id, $access);
$P = static fn(int $id, int $client, int $contact, bool $all) => ticketAttachmentFindForPortal($GLOBALS['mysqli'], $id, $client, $contact, $all);
$ref = static fn($r) => $r['ticket_attachment_reference_name'] ?? null;

/* ---- agent ---- */
dsF_ok($ref($A(1, '')) === 'r1.jpg' && $ref($A(2, '')) === 'r2.jpg' && $ref($A(3, '')) === 'r3.jpg', 'agent unrestricted: every ticket (own department, other department, no department)');
dsF_ok((int) $A(1, '')['ticket_attachment_ticket_id'] === 1, 'agent: returns the ticket id the file lives under');
dsF_ok($A(1, '10') !== null && $A(3, '10') !== null, 'restricted agent (dept 10): own department and the no-department ticket are open');
dsF_ok($A(2, '10') === null, 'restricted agent (dept 10): a ticket of department 20 is refused');
dsF_ok($A(2, '10,20') !== null && $A(1, '10,20') !== null, 'restricted to two departments: both open');
dsF_ok($A(2, '-1') === null && $A(3, '-1') !== null, 'agent whose only restriction row is department 0 (-1): no real department, only the no-department ticket');
dsF_ok($A(9999, '') === null && $A(0, '') === null && $A(-5, '') === null, 'agent: unknown / zero / negative id -> null');
dsF_ok($A(2, '10) OR (1=1') === null, 'agent: an injected access string does not widen the scope');
dsF_ok($A(21, '') !== null && $A(22, '') !== null, 'agent: sees attachments of Internal replies too (same as the ticket page)');

/* ---- portal ---- */
dsF_ok($ref($P(1, 10, 100, false)) === 'r1.jpg', 'portal: contact opens an attachment of their own ticket');
dsF_ok($P(2, 10, 100, true) === null && $P(2, 10, 100, false) === null, 'portal: another department\'s ticket is refused (id of another ticket)');
dsF_ok($P(4, 10, 100, false) === null, 'portal: a plain contact cannot open a colleague\'s ticket');
dsF_ok($P(4, 10, 100, true) !== null, 'portal: primary / technical contact can open any ticket of their department');
dsF_ok($P(3, 10, 100, true) === null, 'portal: a ticket with no department is not a portal ticket');
dsF_ok($P(21, 10, 100, false) !== null && $P(23, 10, 100, false) !== null, 'portal: attachments of Public and Client replies are open');
dsF_ok($P(22, 10, 100, true) === null, 'portal: attachment of an Internal reply is refused');
dsF_ok($P(25, 10, 100, true) === null, 'portal: attachment of a System reply is refused');
dsF_ok($P(24, 10, 100, true) === null, 'portal: attachment of an archived reply is refused');
dsF_ok($P(26, 10, 100, true) === null, 'portal: attachment whose reply belongs to another ticket is refused');
dsF_ok($P(27, 10, 100, true) === null, 'portal: attachment pointing at a missing reply is refused');
dsF_ok($P(1, 0, 0, true) === null && $P(0, 10, 100, true) === null && $P(9999, 10, 100, true) === null, 'portal: no department / zero id / unknown id -> null');

$db->query("DELETE FROM ticket_attachments"); $db->query("DELETE FROM ticket_replies"); $db->query("DELETE FROM tickets");
dsF_done();
