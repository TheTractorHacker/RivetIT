<?php
/*
 * The Security tab of a computer (asset page, RMM panel). One read of RivetCore's technician API (GET endpoint_devices/{id}/security) as the signed-in user; the tab and pane are
 * drawn only while the `security_config` switch is on, the viewer may see the computer, and the API answers. Read-only: acting on findings stays on the Security pages.
 */

function rivetRmmSecurityPanelSection(array $vm, \mysqli $mysqli, string $csrf): string
{
    if (!rivetRmmEnabled($mysqli) || !rivetRmmFeatureOn('security_config', $mysqli)) {
        return '';
    }
    require_once __DIR__ . '/security_ui.php';
    $uid = (int) $vm['user_id'];
    $dev = (int) $vm['device_id'];
    $r = rivetSecApi(['mysqli' => $mysqli, 'uid' => $uid, 'name' => (string) ($GLOBALS['session_name'] ?? '')], 'GET', [(string) $dev, 'security'], ['limit' => '25']);
    if (!$r['ok']) {
        return '';   // off, not allowed, not found or unavailable: no tab
    }
    $d = $r['data'];
    $client = (int) ($d['device']['client_id'] ?? $vm['client_id']);
    $o = '<div id="rmm-security"><p class="small text-muted">What the security tools report for this computer. Read-only here; the Security pages are where findings are handled.</p>';
    if (empty($d['covered'])) {
        $o .= '<p class="text-muted mb-2">ClamAV has never been checked on this computer, and no other security tool reports for it yet.</p>'
            . rivetRmmAutoActionForm('security', 'clamav_status', ['client_id' => $client, 'device_id' => $dev], $csrf, (string) ($_SERVER['REQUEST_URI'] ?? '/agent/security.php'), '<i class="fas fa-sync-alt me-1" aria-hidden="true"></i>Check ClamAV now', 'btn btn-sm btn-outline-primary', '', 'Ask this computer which ClamAV version and signatures it has; the answer arrives at its next check-in');
    } else {
        $o .= '<div class="table-responsive mb-3"><table class="table table-sm mb-0"><caption class="visually-hidden">Security tools on this computer</caption><thead><tr><th>Tool</th><th>Version</th><th>Health</th><th>Updated</th><th>Last seen</th></tr></thead><tbody>';
        foreach ((array) $d['providers'] as $p) {
            $age = !empty($p['signatures_updated_at']) ? $p['signatures_updated_at'] : ($p['rules_updated_at'] ?? null);
            $stale = !empty($p['signatures_stale']) || !empty($p['rules_stale']);
            $o .= '<tr><td>' . rmmH(rivetSecProvLabel((string) $p['provider'])) . '</td><td>' . rmmH((string) ($p['installed_version'] ?? '')) . '</td><td>' . rivetSecHealthPill((string) $p['service_health']) . '</td><td>' . ($age ? rivetRmmUiTime((string) $age) : '-')
                . ($stale ? ' ' . rivetRmmUiPill('warn', 'Stale') : '') . '</td><td>' . (!empty($p['last_seen']) ? rivetRmmUiTime((string) $p['last_seen']) : '-') . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    $f = (array) ($d['findings'] ?? []);
    $items = is_array($f['items'] ?? null) ? $f['items'] : [];
    $o .= '<h4 class="h5">Findings <span class="text-muted small">' . (int) ($f['open_total'] ?? 0) . ' open</span></h4>';
    if ($items === []) {
        $o .= '<p class="text-muted mb-0">No open findings for this computer.</p>';
    } else {
        $o .= '<div class="table-responsive"><table class="table table-sm mb-0"><caption class="visually-hidden">Open findings on this computer, most severe first</caption><thead><tr><th>Severity</th><th>Finding</th><th>Tool</th><th>State</th><th>Last seen</th></tr></thead><tbody>';
        foreach ($items as $x) {
            $o .= '<tr><td>' . rivetSecSevPill((string) $x['severity']) . '</td><td class="rmm-wrap">' . rmmH(mb_substr((string) $x['title'], 0, 200)) . rivetSecRefLink((string) ($x['ref'] ?? '')) . '</td><td>' . rmmH(rivetSecProvLabel((string) $x['provider'])) . '</td><td>' . rivetSecStatusPill((string) $x['status']) . '</td><td>' . (!empty($x['last_seen']) ? rivetRmmUiTime((string) $x['last_seen']) : '-') . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    $o .= '<p class="mt-3 mb-0"><a class="btn btn-sm btn-outline-secondary" href="/agent/security_findings.php?client_id=' . $client . '">All findings of this department</a></p>';

    return $o . '</div>';
}
