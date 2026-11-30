<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-9: delete_ticket_additional_asset enforces the ticket's department and forges no history (scratch DB, real enforceClientAccess). */
require __DIR__ . '/rtB_lib.php';
$db = dsF_db();
$clean = function () use ($db) { foreach (['tickets', 'ticket_statuses', 'ticket_assets', 'ticket_history', 'assets', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); } };
$clean();
$db->query("INSERT INTO ticket_statuses SET ticket_status_id = 1, ticket_status_name = 'Open'");
$db->query("INSERT INTO tickets SET ticket_id = 1, ticket_client_id = 1, ticket_status = 1, ticket_prefix = 'T', ticket_number = 1");
$db->query("INSERT INTO tickets SET ticket_id = 2, ticket_client_id = 2, ticket_status = 1, ticket_prefix = 'T', ticket_number = 2");
$db->query("INSERT INTO assets SET asset_id = 100, asset_name = 'a1', asset_client_id = 1");
$db->query("INSERT INTO ticket_assets SET ticket_id = 1, asset_id = 100");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$hist = fn(int $t) => (int) $db->query("SELECT COUNT(*) FROM ticket_history WHERE ticket_history_ticket_id = $t")->fetch_row()[0];
$run = fn(array $g) => rtB_run('agent/post/ticket.php', $g + ['csrf_token' => 'x'], [], 5, false, ['tests/support/rtB_stub_ticket.php']);
$r = $run(['delete_ticket_additional_asset' => 99999999, 'ticket_id' => 2]);
dsF_ok($r['outcome'] === 'denied' && $hist(2) === 0, 'T9: nonexistent asset id + another department ticket is denied and writes no history');
$r = $run(['delete_ticket_additional_asset' => 100, 'ticket_id' => 2]);
dsF_ok($r['outcome'] === 'denied' && $hist(2) === 0, 'T9: a real asset id on another department ticket is denied');
$r = $run(['delete_ticket_additional_asset' => 99999999, 'ticket_id' => 1]);
dsF_ok($hist(1) === 0, 'T9: own ticket + asset that was never linked writes no forged history');
$r = $run(['delete_ticket_additional_asset' => 100, 'ticket_id' => 1]);
dsF_ok($hist(1) === 1 && (int) $db->query("SELECT COUNT(*) FROM ticket_assets")->fetch_row()[0] === 0, 'T9: own ticket + linked asset removes the link and records history');
$r = $run(['delete_ticket_additional_asset' => 100, 'ticket_id' => 424242]);
dsF_ok(($r['flashes'][0][1] ?? '') === 'Ticket not found.', 'T9: missing ticket is an error');
// IT-RT2: the asset name is escaped once (no stray backslash in the history line)
$db->query("INSERT INTO assets SET asset_id = 101, asset_name = 'O\\'Brien PC', asset_client_id = 1");
$db->query("INSERT INTO ticket_assets SET ticket_id = 1, asset_id = 101");
$run(['delete_ticket_additional_asset' => 101, 'ticket_id' => 1]);
$d = (string) ($db->query("SELECT ticket_history_description FROM ticket_history WHERE ticket_history_description LIKE '%Brien%' LIMIT 1")->fetch_row()[0] ?? '');
dsF_ok(str_contains($d, "removed additional asset O'Brien PC") && !str_contains($d, '\\'), 'T9: asset name with an apostrophe is stored once-escaped (no backslash in history)');
// IT-RT3: the audit-log row. logAction() escapes its description once itself, so it must be handed the RAW name (the runner records what it was given)
$db->query("INSERT INTO assets SET asset_id = 102, asset_name = 'O\\'Brien \"PC\" & Co', asset_client_id = 1");
$db->query("INSERT INTO ticket_assets SET ticket_id = 1, asset_id = 102");
$r = $run(['delete_ticket_additional_asset' => 102, 'ticket_id' => 1]);
$ld = (string) ($r['logs'][0][3] ?? '');
dsF_ok($ld === 'tester removed asset O\'Brien "PC" & Co from ticket T1', 'IT-RT3: the audit log description carries the asset name once-escaped (no backslash before quotes) - got ' . $ld);
$clean();
dsF_done();
