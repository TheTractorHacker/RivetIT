<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-174: PortalFeed honours the portal "Home page sections" switches. Scratch DB.
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/portal_feed_sections_ds174.php */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
date_default_timezone_set('UTC');
$db->query("SET SESSION sql_mode=''");
require dirname(__DIR__) . '/vendor/autoload.php';
use ITFlow\Portal\PortalFeed;
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$q = fn(string $s) => $db->query($s);
$q("INSERT IGNORE INTO settings SET company_id = 1");
$q("DELETE FROM portal_announcements WHERE announcement_id >= 9400"); $q("DELETE FROM ticket_replies WHERE ticket_reply_id >= 9400"); $q("DELETE FROM tickets WHERE ticket_id >= 9400");
$q("DELETE FROM contacts WHERE contact_id >= 9400"); $q("DELETE FROM clients WHERE client_id >= 9400");
$q("INSERT INTO clients SET client_id = 9400, client_name = 'FeedDept'");
$q("INSERT INTO contacts SET contact_id = 9400, contact_name = 'Emp', contact_email = 'emp@feed.test', contact_client_id = 9400");
$q("INSERT INTO portal_announcements SET announcement_id = 9400, announcement_title = 'Planned outage', announcement_body = 'x', announcement_severity = 'info', announcement_client_id = 9400, announcement_pinned = 1, announcement_publish_at = NOW() - INTERVAL 1 HOUR");
$q("INSERT INTO tickets SET ticket_id = 9400, ticket_prefix = 'F', ticket_number = 9400, ticket_subject = 'my request', ticket_client_id = 9400, ticket_contact_id = 9400, ticket_status = 1, ticket_closed_at = NOW() - INTERVAL 1 DAY");
$q("INSERT INTO ticket_replies SET ticket_reply_id = 9400, ticket_reply = 'hello', ticket_reply_type = 'Public', ticket_reply_ticket_id = 9400, ticket_reply_by = 1, ticket_reply_time_worked = '00:00:00'");
$types = function () use ($db): array { return array_values(array_unique(array_map(fn($i) => $i['type'], (new PortalFeed($db))->items(9400, 9400)))); };
$q("UPDATE settings SET config_portal_home_sections = 'requests,approvals,devices,onboarding,training,catalog,announcements,kb' WHERE company_id = 1");
$all = $types();
$ok(in_array('announcement', $all, true) && in_array('reply', $all, true) && in_array('closed', $all, true), 'all sections on: announcements, replies and closures appear');
$q("UPDATE settings SET config_portal_home_sections = 'requests,approvals,devices,onboarding,training,catalog,kb' WHERE company_id = 1");
$t = $types(); $ok(!in_array('announcement', $t, true) && in_array('reply', $t, true), 'announcements off: no announcement items, requests still shown');
$q("UPDATE settings SET config_portal_home_sections = 'announcements' WHERE company_id = 1");
$t = $types(); $ok($t === ['announcement'], 'requests off: no reply or closure items (only announcements left)');
$q("UPDATE settings SET config_portal_home_sections = '' WHERE company_id = 1");
$ok((new PortalFeed($db))->items(9400, 9400) === [] && (new PortalFeed($db))->unreadCount(9400, 9400) === 0, 'every section off: empty feed and unread count 0');
$src = (string) file_get_contents(dirname(__DIR__) . '/src/Portal/PortalFeed.php');
foreach (['approvals', 'onboarding', 'devices'] as $sec) { $ok(str_contains($src, "sectionOn('$sec')"), "feed gates the $sec source on its switch"); }
$q("UPDATE settings SET config_portal_home_sections = 'requests,approvals,devices,onboarding,training,catalog,announcements,kb' WHERE company_id = 1");
$q("DELETE FROM portal_announcements WHERE announcement_id >= 9400"); $q("DELETE FROM ticket_replies WHERE ticket_reply_id >= 9400"); $q("DELETE FROM tickets WHERE ticket_id >= 9400");
$q("DELETE FROM contacts WHERE contact_id >= 9400"); $q("DELETE FROM clients WHERE client_id >= 9400");
exit($fails ? 1 : 0);
