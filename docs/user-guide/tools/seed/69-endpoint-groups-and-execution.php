<?php
/*
 * Demo data for the Device groups, Linux fleet and Execution audit pages of the "Managed devices" guide (Summit Ridge Manufacturing).
 * EXAMPLE DATA, NOT A LIVE CONNECTION. Needs 61-endpoint-agent.php (the devices) and 62-endpoint-automation.php (the "Pilot users" group and the tags).
 *
 * Added for the 26.10.91 beta (the pages did not exist when seeds 60 to 64 were written):
 *   - a device group "Linux servers" (the two Linux machines), so the Linux fleet page has a cluster to show;
 *   - a device group "Shop floor PCs" that follows the "Shop floor" tag plus one device added by hand (shows "By tag" and "Added by hand" members and "Follows tags");
 *   - one past execution suspension, set and lifted again through the application's own code, so Execution control lists a lifted
 *     suspension and Execution audit has a few events besides the pending approval. Nothing stays suspended.
 *
 *   - one desktop (DT-HR-33) that "announces" the Restricted and Current User execution contexts, so the "Run as" selector shows on the script,
 *     schedule and device Jobs pages (no demo agent announces them otherwise; a real agent does it at check-in).
 *
 * Idempotent: a group is looked up by name, the suspension by its reason text; nothing is duplicated or removed.
 */

$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
chdir($app . '/scripts');
require_once $app . '/config.php';
require_once $app . '/functions.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once $app . '/includes/inc_set_timezone.php';
require_once $app . '/includes/rmm_bootstrap.php';

function one(string $sql): ?array
{
    global $mysqli;
    $r = mysqli_query($mysqli, $sql);
    $row = $r ? mysqli_fetch_assoc($r) : null;
    return $row ?: null;
}
function e($v): string
{
    global $mysqli;
    return mysqli_real_escape_string($mysqli, (string) $v);
}

$uid = (int) (one("SELECT user_id u FROM users WHERE user_email = 'alex.morgan@summitridge.example'")['u'] ?? 0);
if ($uid === 0 || !one('SELECT device_id FROM endpoint_agent_devices LIMIT 1')) {
    fwrite(STDERR, "69: run 61-endpoint-agent.php first\n");
    exit(1);
}
$rmm = rivetRmmModule($mysqli);
$who = rivetRmmPrincipal($uid, 'Alex Morgan');
$dev = static fn (string $h): int => (int) (one("SELECT device_id d FROM endpoint_agent_devices WHERE hostname = '" . e($h) . "'")['d'] ?? 0);
$groups = $rmm->groups();

// 1. groups
if (!one("SELECT group_id FROM rmm_groups WHERE name = 'Linux servers'")) {
    $g = $groups->create('Linux servers', 'The Linux machines (the clusters of the Linux fleet page)', $uid);
    foreach (['SRV-LNX-01', 'PVE-HOST-01'] as $h) {
        if ($dev($h)) {
            $groups->addDevices((int) $g['group_id'], [$dev($h)]);
        }
    }
    echo "69: group Linux servers created\n";
}
if (!one("SELECT group_id FROM rmm_groups WHERE name = 'Shop floor PCs'")) {
    $g = $groups->create('Shop floor PCs', 'Every PC tagged Shop floor (follows the tag)', $uid);
    $tag = one("SELECT tag_id t FROM rmm_tags WHERE name = 'Shop floor'");
    if ($tag) {
        $groups->setTags((int) $g['group_id'], [(int) $tag['t']]);
    }
    echo "69: group Shop floor PCs created\n";
}
// one member added by hand next to the ones that join through the tag (addDevices ignores a device that is already a member)
$sf = one("SELECT group_id g FROM rmm_groups WHERE name = 'Shop floor PCs'");
if ($sf && $dev('DT-WHSE-38') && !one('SELECT 1 x FROM rmm_group_devices WHERE group_id = ' . (int) $sf['g'] . ' AND device_id = ' . $dev('DT-WHSE-38'))) {
    $groups->addDevices((int) $sf['g'], [$dev('DT-WHSE-38')]);
    echo "69: DT-WHSE-38 added to Shop floor PCs by hand\n";
}

// 2. a suspension that was set and lifted again (a stale, quiet device: nothing else in the demo runs on it)
$reason = 'Investigating a failed account-rotation run';
if (!one("SELECT suspension_id FROM rmm_exec_suspensions WHERE reason = '" . e($reason) . "'") && $dev('DT-WHSE-38')) {
    $r = $rmm->suspensionActions()->suspend($who, ['scope_type' => 'device', 'scope_id' => $dev('DT-WHSE-38'), 'reason' => $reason]);
    echo '69: suspend: ' . ($r->ok ? 'ok' : 'NOT OK ' . $r->message) . "\n";
    $sid = (int) ($r->data['suspension']['suspension_id'] ?? 0);
    if ($r->ok && $sid > 0) {
        $r2 = $rmm->suspensionActions()->resume($who, $sid, ['reason' => 'Cause found and fixed; scripts may run again']);
        echo '69: resume: ' . ($r2->ok ? 'ok' : 'NOT OK ' . $r2->message) . "\n";
    }
}

// 3. a device that announces the non-System execution contexts (a real agent lists them in its check-in capabilities)
$hr = $dev('DT-HR-33');
if ($hr) {
    $row = one('SELECT capabilities_json c FROM rmm_device_state WHERE device_id = ' . $hr);
    $caps = $row ? json_decode((string) $row['c'], true) : null;
    if (is_array($caps) && !in_array('exec:restricted', $caps, true)) {
        $caps = array_values(array_unique(array_merge($caps, ['exec:restricted', 'exec:current_user'])));
        sort($caps);
        mysqli_query($mysqli, "UPDATE rmm_device_state SET capabilities_json = '" . e(json_encode($caps)) . "' WHERE device_id = " . $hr);
        mysqli_query($mysqli, 'DELETE FROM rmm_cache');
        echo "69: DT-HR-33 announces the Restricted and Current User contexts\n";
    }
}
