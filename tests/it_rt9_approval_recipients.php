<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT9 lane C: department technical / billing approval recipients = flagged contacts; the primary contact only as the fallback when none is flagged. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $m;
define('FROM_API', 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
require_once $root . '/includes/project_tasks.php';
$ins = function (string $set) use ($m): void { if (!mysqli_query($m, "INSERT INTO contacts SET $set")) { fwrite(STDERR, 'setup insert failed: ' . mysqli_error($m) . "\n"); exit(2); } };
mysqli_query($m, "DELETE FROM contacts WHERE contact_email LIKE '%r9appr.test'");
$cid = 93001;
mysqli_query($m, "DELETE FROM clients WHERE client_id = $cid");
mysqli_query($m, "INSERT INTO clients SET client_id = $cid, client_name = 'r9appr dept'");   // IT-RT11: the portal gate also needs a live (unarchived) department
$ins("contact_name='Prim', contact_email='prim@r9appr.test', contact_client_id=$cid, contact_primary=1");
$ins("contact_name='Tech', contact_email='tech@r9appr.test', contact_client_id=$cid, contact_technical=1");
$names = fn(string $t) => array_column(taskClientApprovalRecipients($m, $t, $cid), 'contact_name');
itrtOk($names('technical') === ['Tech'], 'A1: technical approval goes to the flagged contact only, not also to the primary contact (' . implode(',', $names('technical')) . ')');
itrtOk($names('billing') === ['Prim'], 'A2: billing with nobody flagged falls back to the primary contact (' . implode(',', $names('billing')) . ')');
$ins("contact_name='Bill', contact_email='not-an-address', contact_client_id=$cid, contact_billing=1");
itrtOk($names('billing') === ['Prim'], 'A3: a flagged contact without a valid e-mail does not count, the fallback still applies');
$set = fn(string $host, int $portal) => mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)") && mysqli_query($m, "UPDATE settings SET config_smtp_host = '$host', config_smtp_provider = '', config_client_portal_enable = $portal WHERE company_id = 1");
$oldSet = mysqli_fetch_assoc(mysqli_query($m, 'SELECT config_smtp_host, config_smtp_provider, config_client_portal_enable FROM settings WHERE company_id = 1')) ?: null;
$set('smtp.example.test', 1);
itrtOk(taskClientApprovalReachable($m, 'technical', $cid, 0) && taskClientApprovalReachable($m, 'billing', $cid, 0) && !taskClientApprovalReachable($m, 'technical', 0, 0), 'A4a: mail on: the reachability check follows the same rule (flagged, then primary, valid e-mail)');
// A4b-A4g: mail off (IT-RT10): only an ACTIVE department login, portal on, on a ticket task; billing needs a contact the portal lets open the ticket
$set('', 1);
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9appr.test'");
foreach ([81 => 1, 82 => 0] as $uid => $status) { mysqli_query($m, "INSERT INTO users SET user_id = $uid, user_name = 'u$uid', user_email = 'u$uid@r9appr.test', user_type = 2, user_status = $status, user_password = 'x'"); }
mysqli_query($m, "UPDATE contacts SET contact_user_id = 81 WHERE contact_client_id = $cid AND contact_name = 'Tech'");
itrtOk(taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4b: mail off: a technical contact with an active portal login is reachable on a ticket task');
itrtOk(!taskClientApprovalReachable($m, 'technical', $cid, 0, false), 'A4c: mail off: nobody on a project-only task (no ticket, so no portal list)');
itrtOk(!taskClientApprovalReachable($m, 'billing', $cid, 0, true), 'A4d: mail off: billing, the only login is technical-flagged "Tech" but Bill (billing) has none and the primary has no login: refused');
mysqli_query($m, "UPDATE contacts SET contact_billing = 1, contact_technical = 0, contact_primary = 0 WHERE contact_client_id = $cid AND contact_name = 'Tech'");
itrtOk(!taskClientApprovalReachable($m, 'billing', $cid, 0, true), 'A4e: mail off: a billing-only login that is not primary / technical / the ticket contact cannot open the ticket: refused');
itrtOk(taskClientApprovalReachable($m, 'billing', $cid, (int) mysqli_fetch_row(mysqli_query($m, "SELECT contact_id FROM contacts WHERE contact_client_id = $cid AND contact_name = 'Tech'"))[0], true), 'A4f: mail off: the same billing login IS reachable when it is the ticket\'s own contact');
mysqli_query($m, "UPDATE contacts SET contact_billing = 0, contact_technical = 1 WHERE contact_client_id = $cid AND contact_name = 'Tech'");
mysqli_query($m, "UPDATE users SET user_status = 0 WHERE user_id = 81");
itrtOk(!taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4g: mail off: a disabled login does not count');
mysqli_query($m, "UPDATE users SET user_status = 1, user_archived_at = NOW() WHERE user_id = 81");
itrtOk(!taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4h: mail off: an archived login does not count');
mysqli_query($m, "UPDATE users SET user_archived_at = NULL WHERE user_id = 81");
$set('', 0);
itrtOk(!taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4i: mail off and the client portal switched off: nobody');
$set('', 1);
itrtOk(taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4j: mail off, portal on, active login: reachable again');
mysqli_query($m, "UPDATE clients SET client_archived_at = NOW() WHERE client_id = $cid");
itrtOk(!taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4k: IT-RT11 mail off: an archived department\'s login cannot sign in (check_login.php), so it does not count');
mysqli_query($m, "UPDATE clients SET client_archived_at = NULL WHERE client_id = $cid");
itrtOk(taskClientApprovalReachable($m, 'technical', $cid, 0, true), 'A4l: the department unarchived: reachable again');
mysqli_query($m, "DELETE FROM users WHERE user_email LIKE '%r9appr.test'");
mysqli_query($m, "DELETE FROM clients WHERE client_id = $cid");
if ($oldSet) { mysqli_query($m, "UPDATE settings SET config_smtp_host = '" . mysqli_real_escape_string($m, (string) $oldSet['config_smtp_host']) . "', config_smtp_provider = '" . mysqli_real_escape_string($m, (string) $oldSet['config_smtp_provider']) . "', config_client_portal_enable = " . intval($oldSet['config_client_portal_enable']) . ' WHERE company_id = 1'); }
itrtOk(taskClientApprovalRecipients($m, 'any', $cid) === [] && taskClientApprovalRecipients($m, 'technical', 0) === [], 'A5: other types / no department: nobody');
mysqli_query($m, "DELETE FROM contacts WHERE contact_email LIKE '%r9appr.test'");
itrtDone();
