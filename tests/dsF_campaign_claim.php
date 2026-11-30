<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-91: only one send can claim a campaign (scratch DB). */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/campaign_claim.php';
$db = dsF_db();
$db->query("DELETE FROM crm_campaigns");
$db->query("INSERT INTO crm_campaigns SET campaign_id = 1, campaign_name = 'c', campaign_status = 'draft'");
$db->query("INSERT INTO crm_campaigns SET campaign_id = 2, campaign_name = 'd', campaign_status = 'sent'");
dsF_ok(campaignClaimForSending($db, 1) === true, 'first send claims a draft campaign');
dsF_ok(campaignClaimForSending($db, 1) === false, 'a second (concurrent / double-click) send loses the claim');
dsF_ok(campaignClaimForSending($db, 2) === false, 'an already sent campaign cannot be claimed');
dsF_ok(campaignClaimForSending($db, 99) === false, 'unknown campaign');
$src = (string) file_get_contents($root . '/agent/post/campaign.php');
dsF_ok(strpos($src, 'campaignClaimForSending(') < strpos($src, 'INSERT INTO crm_campaign_recipients'), 'handler claims before materialising recipients or queueing mail');
$db->query("DELETE FROM crm_campaigns");
dsF_done();
