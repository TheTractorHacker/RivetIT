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
$ins("contact_name='Prim', contact_email='prim@r9appr.test', contact_client_id=$cid, contact_primary=1");
$ins("contact_name='Tech', contact_email='tech@r9appr.test', contact_client_id=$cid, contact_technical=1");
$names = fn(string $t) => array_column(taskClientApprovalRecipients($m, $t, $cid), 'contact_name');
itrtOk($names('technical') === ['Tech'], 'A1: technical approval goes to the flagged contact only, not also to the primary contact (' . implode(',', $names('technical')) . ')');
itrtOk($names('billing') === ['Prim'], 'A2: billing with nobody flagged falls back to the primary contact (' . implode(',', $names('billing')) . ')');
$ins("contact_name='Bill', contact_email='not-an-address', contact_client_id=$cid, contact_billing=1");
itrtOk($names('billing') === ['Prim'], 'A3: a flagged contact without a valid e-mail does not count, the fallback still applies');
mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_smtp_host = 'smtp.example.test' WHERE company_id = 1");   // IT-RT10: set its own precondition (mail on)
itrtOk(taskClientApprovalReachable($m, 'technical', $cid, 0) && taskClientApprovalReachable($m, 'billing', $cid, 0) && !taskClientApprovalReachable($m, 'technical', 0, 0), 'A4: the reachability check follows the same rule');
itrtOk(taskClientApprovalRecipients($m, 'any', $cid) === [] && taskClientApprovalRecipients($m, 'technical', 0) === [], 'A5: other types / no department: nobody');
mysqli_query($m, "DELETE FROM contacts WHERE contact_email LIKE '%r9appr.test'");
mysqli_query($m, "UPDATE settings SET config_smtp_host = '' WHERE company_id = 1");
itrtDone();
