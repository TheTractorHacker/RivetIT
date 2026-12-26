<?php
/*
 * Scripts on computers another RMM manages (device_automation_disabled): a schedule that leaves them out says so and can include them with one
 * click, a new one includes them, and Run now reaches them. Real RivetCore on a SCRATCH database (tests/endpoint_agent_lib.php).
 */
require_once __DIR__ . '/support/test_bootstrap.php';
require __DIR__ . '/endpoint_agent_lib.php';
require_once __DIR__ . '/support/rmm_ui_seed.php';
ea_start_server();
$S = rmm_ui_seed(false);
rmm_ui_seed_phase23($S);
require_once "$root/includes/rmm_automation.php";
require_once "$root/includes/rmm_scr_ui.php";

$api = static fn (string $m, array $seg, ?array $body = null): array => rivetRmmAutoApi($db, 1, 'admin', $m, $seg, [], $body);
$win = $S['dev']['WIN1'];
$other = $S['dev']['OFFL'];
$q("UPDATE endpoint_agent_devices SET device_automation_disabled = 1 WHERE device_id = $other");
$g = $api('POST', ['groups'], ['name' => 'Kiosks']);
$gid = (int) ($g['data']['group']['group_id'] ?? 0);
if ($gid === 0) { $q("INSERT INTO rmm_groups SET name='Kiosks', created_by=1, created_at=UTC_TIMESTAMP()"); $gid = (int) $db->insert_id; }
$q("INSERT IGNORE INTO rmm_group_devices (group_id, device_id, created_at) VALUES ($gid, $win, UTC_TIMESTAMP()), ($gid, $other, UTC_TIMESTAMP())");
$s = $api('POST', ['scripts'], ['name' => 'Kiosk reset', 'language' => 'powershell', 'body' => 'Get-Date', 'params' => []]);
$sid = (int) ($s['data']['script']['script_id'] ?? 0);
$ok($sid > 0, 'a script is published (' . ($s['error'] ?? '') . ')');
$new = ['name' => 'Kiosk - Minute', 'library_script_id' => $sid, 'target' => ['type' => 'group', 'id' => $gid], 'kind' => 'interval', 'interval_s' => 3600, 'enabled' => true];
$r = $api('POST', ['schedules'], $new + ['include_other_rmm' => false]);
$id = (int) ($r['data']['schedule']['schedule_id'] ?? 0);
$ok($id > 0, 'a schedule that leaves them out, like one made before this release (' . ($r['error'] ?? '') . ')');
$sch = $api('GET', ['schedules', $id])['data']['schedule'];
$ok((int) $sch['device_count'] === 1 && (int) $sch['skipped_other_rmm'] === 1 && empty($sch['include_other_rmm']), 'it reaches one computer and skips one');
$note = rivetRmmScrOtherRmmNote($sch, 'tok', true, '/agent/rmm_schedules.php?schedule_id=' . $id);
$ok(str_contains($note, 'Skips 1 computer managed by another RMM') && str_contains($note, 'value="include_other_rmm"') && str_contains($note, 'Include them'), 'the page says so, with the button');
$ok(!str_contains(rivetRmmScrOtherRmmNote($sch, 'tok', false, '/x'), 'Include them'), 'no button without the right to edit');
$runNow = rivetRmmScrRunNowForm($sch, ['destructive' => 0], ['groups' => [$gid => 'Kiosks']], [$gid => ['name' => 'Kiosks', 'count' => 2]], 'tok');
$ok(str_contains(html_entity_decode($runNow), '2 computers, 1 of them managed by another RMM'), 'Run now names both computers');

// the Run dialog's live count (agent/post/rmm_automation_scr.php, preview_run)
$p = $api('POST', ['runs', 'preview'], ['library_script_id' => $sid, 'target' => ['type' => 'group', 'id' => $gid]]);
$ok($p['ok'] && rivetRmmScrReachWords((int) $p['data']['device_count'], (int) $p['data']['other_rmm_count']) === '2 computers, 1 of them managed by another RMM', 'the preview counts the computers of the target (' . ($p['error'] ?? '') . ')');
$p = $api('POST', ['runs', 'preview'], ['library_script_id' => $sid, 'target' => ['type' => 'device', 'id' => $win]]);
$ok($p['ok'] && rivetRmmScrReachWords((int) $p['data']['device_count'], (int) $p['data']['other_rmm_count']) === '1 computer', 'one unmarked computer');
$handler = (string) file_get_contents("$root/agent/post/rmm_automation_scr.php");
$ok(str_contains($handler, "['runs', 'preview']") && str_contains((string) file_get_contents("$root/js/rmm_scr.js"), "'preview_run'"), 'the page asks the server for it');
$r = $api('POST', ['runs'], ['library_script_id' => $sid, 'target' => ['type' => 'group', 'id' => $gid], 'params' => (object) []]);
$ok($r['ok'] && (int) ($r['data']['device_count'] ?? 0) === 2, 'Run now reaches both (' . ($r['error'] ?? '') . ')');

$r = $api('PATCH', ['schedules', $id], ['include_other_rmm' => true]);
$sch = $api('GET', ['schedules', $id])['data']['schedule'];
$ok($r['ok'] && !empty($sch['include_other_rmm']) && (int) $sch['device_count'] === 2 && (int) $sch['skipped_other_rmm'] === 0, '"Include them" takes both in (' . ($r['error'] ?? '') . ')');
$ok(str_contains(rivetRmmScrOtherRmmNote($sch, 'tok', true, '/x'), 'Includes 1 computer managed by another RMM') && !str_contains(rivetRmmScrOtherRmmNote($sch, 'tok', true, '/x'), 'Include them'), 'and the page now says it is included');
$ok(rivetRmmScrOtherRmmTotal(['mysqli' => $db, 'uid' => 1]) === 1, 'the count shown where no target is chosen yet');
$r = $api('POST', ['schedules'], ['name' => 'New one'] + $new);
$ok(!empty($r['data']['schedule']['include_other_rmm']), 'a new schedule includes them by itself');
$ok((int) $one("SELECT device_automation_disabled FROM endpoint_agent_devices WHERE device_id = $other") === 1, 'the computer stays marked, so patching and software installs stay off');
exit($fails ? 1 : 0);
