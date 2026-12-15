<?php
/*
 * Demo data for the "Audit, compliance and trust" guide page (Administration > Audit trail, Compliance,
 * Compliance status, Compliance framework).
 *
 * Why PHP: audit events are hash-chained and a compliance snapshot is a computed assessment, so the app's own
 * code writes them (AuditService, ComplianceService), exactly as the screens do.
 *
 * Re-runnable: the audit events are only added when the marker event is missing; manual reviews, the snapshot,
 * the framework choice and the preset are only set when nothing is there yet.
 * Locate the app with RIVETIT_APP_DIR.
 */
if (php_sapi_name() !== 'cli') { exit("Run this script from the command line.\n"); }
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
if (!is_file($app . '/config.php') || !is_dir($app . '/scripts')) {
    fwrite(STDERR, "82-audit-compliance.php: no RivetIT app at '$app'. Set RIVETIT_APP_DIR.\n");
    exit(1);
}
chdir($app . '/scripts');
require_once '../config.php';
require_once '../functions.php';
$mysqli->set_charset('utf8mb4');
// The app keeps company-local time (America/Chicago in the demo); a CLI session would otherwise write UTC.
date_default_timezone_set('America/Chicago');
$mysqli->query("SET time_zone = '" . date('P') . "'");

$uid = static function (string $email) use ($mysqli): int {
    $s = $mysqli->prepare('SELECT user_id FROM users WHERE user_email = ? LIMIT 1');
    $s->bind_param('s', $email); $s->execute();
    $r = $s->get_result()->fetch_row(); $s->close();
    return $r ? (int) $r[0] : 0;
};
$alex = $uid('alex.morgan@summitridge.example');

// ---- Audit trail events ------------------------------------------------------------------------------
$marker = $mysqli->query("SELECT COUNT(*) FROM audit_events WHERE summary = 'Role of Jordan Ellis changed'")->fetch_row()[0] ?? 0;
if ((int) $marker === 0 && $alex > 0) {
    $jordan = $uid('jordan.ellis@summitridge.example');
    $casey = $uid('casey.brooks@summitridge.example');
    \ITFlow\Audit\AuditService::record('user.role_changed', $alex, 'user', $jordan, 'update', 'Role of Jordan Ellis changed',
        ['user_id' => $jordan, 'role_before_name' => 'Technician', 'role_after_name' => 'Help Desk Lead']);
    \ITFlow\Audit\AuditService::record('user.department_access_changed', $alex, 'user', $casey, 'update', 'Department access of Casey Brooks changed',
        ['user_id' => $casey, 'note' => 'empty = every department']);
    \ITFlow\Audit\AuditService::record('settings.security_policy_changed', $alex, 'settings', 'security_policy', 'edit', 'Alex Morgan changed the sign-in policy',
        ['changes' => ['mfa_grace_days: 7 -> 14', 'session_idle_minutes: 480 -> 240']]);
    \ITFlow\Audit\AuditService::record('compliance.review_recorded', $alex, 'compliance', 'access_review', 'create', 'Compliance review recorded', ['item' => 'access_review']);
    \ITFlow\Audit\AuditService::record('crypto.key_added', $alex, 'key', 'k1', 'rotate', 'Alex Morgan added encryption key k1 and made it active', ['kid' => 'k1']);
}

// ---- Compliance: manual reviews, one snapshot, a framework, a preset -------------------------------------------
if (\ITFlow\Compliance\ComplianceService::ready($mysqli)) {
    $att = \ITFlow\Compliance\ComplianceService::attestations($mysqli);
    $have = $att->latestPerItem();
    $today = new DateTimeImmutable('today');
    $reviews = [
        ['access_review', 40, 'Quarterly review with department heads: two leavers removed, no other changes.'],
        ['security_awareness', 25, 'Annual course completed by 20 of 21 people; one on leave. Records in Training.'],
        ['backup_restore_test', 160, 'Restore drill to a spare server; results filed in the IT share.'],
        ['supplier_review', 10, 'Printer and RMM vendors reviewed; agreements on file.'],
    ];
    foreach ($reviews as [$item, $daysAgo, $note]) {
        if (!isset($have[$item])) {
            $att->record($item, $alex ?: null, 'Alex Morgan', $today->modify("-$daysAgo days")->format('Y-m-d'), null, $note);
        }
    }
    if (\ITFlow\Compliance\ComplianceService::snapshots($mysqli)->latestTakenAt() === null) {
        \ITFlow\Compliance\ComplianceService::snapshots($mysqli)->save(\ITFlow\Compliance\ComplianceService::assess($mysqli), $alex ?: null, 'manual', defined('APP_VERSION') ? APP_VERSION : null);
    }
}
if (\ITFlow\Compliance\ComplianceService::profilesReady($mysqli)) {
    $store = \ITFlow\Compliance\ComplianceService::profiles($mysqli);
    if ($store->selectedKey() === null) {
        $keys = array_map(static fn ($p) => $p->key, $store->list());
        $pick = in_array('iso27001', $keys, true) ? 'iso27001' : ($keys[0] ?? null);
        if ($pick !== null) { $store->select($pick, $alex ?: null, 'Alex Morgan'); }
    }
}
$mysqli->query("UPDATE settings SET config_compliance_profile = 'iso27001' WHERE company_id = 1 AND config_compliance_profile = 'none'");

// Seal and check the chain so the Integrity panel reads "Intact".
try { \ITFlow\Platform\Nightly::verifyAuditChain($mysqli); } catch (\Throwable $e) { fwrite(STDERR, "verifyAuditChain: " . $e->getMessage() . "\n"); }
echo "82-audit-compliance.php: done\n";
