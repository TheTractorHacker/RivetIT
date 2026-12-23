<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * Administration > Endpoint agent > Vulnerability scanning: the `vulnerability_scan` switch of RivetCore's engine (docs/rmm/VULNERABILITIES.md in the package),
 * what switching it on does, and what it has really checked so far. "Not checked" is never shown as "no problems".
 */

/** Core's Windows matching needs an imported advisory list (accuracy limit 4); Rivet downloads none. */
function rivetVulnHasWindowsList(\mysqli $mysqli): bool
{
    $r = mysqli_query($mysqli, "SELECT 1 FROM rmm_vuln_affected WHERE ecosystem = 'CPE' LIMIT 1");

    return $r instanceof \mysqli_result && mysqli_num_rows($r) > 0;
}

/** @return array{active:int,checked:int,nothing:int,waiting:int} computers: with at least one package checked, scanned with nothing checkable, not scanned yet */
function rivetVulnCoverage(\mysqli $mysqli): array
{
    $r = mysqli_query($mysqli, 'SELECT COUNT(*) AS active, COALESCE(SUM(v.covered > 0), 0) AS checked, COALESCE(SUM(v.device_id IS NOT NULL AND v.covered = 0), 0) AS nothing
        FROM endpoint_agent_devices d LEFT JOIN rmm_vuln_device_state v ON v.device_id = d.device_id WHERE d.retired_at IS NULL AND d.revoked_at IS NULL');
    $x = $r instanceof \mysqli_result ? (array) mysqli_fetch_assoc($r) : [];
    $active = (int) ($x['active'] ?? 0);
    $checked = (int) ($x['checked'] ?? 0);
    $nothing = (int) ($x['nothing'] ?? 0);

    return ['active' => $active, 'checked' => $checked, 'nothing' => $nothing, 'waiting' => max(0, $active - $checked - $nothing)];
}

/** @param array<string,mixed> $features */
function rivetEaVulnCard(\mysqli $mysqli, $rmm, array $features, string $csrf): string
{
    $h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
    $on = !empty($features['vulnerability_scan']);
    $inventory = !empty($features['inventory_software']);
    $o = '<div class="card mb-3" id="vulnerability-scanning"><div class="card-header d-flex align-items-center justify-content-between"><h4 class="card-title mb-0">Vulnerability scanning</h4>'
        . '<span class="badge bg-' . ($on ? 'success' : 'secondary') . '">' . ($on ? 'On' : 'Off') . '</span></div><div class="card-body">'
        . '<p class="small text-muted mb-2">Compares the installed software of your computers with public lists of known security problems, and shows what needs updating under Security &gt; Apps to update.</p>'
        . '<ul class="small text-muted">'
        . '<li>Needs the software inventory above.</li>'
        . '<li>Downloads public advisory lists about once a day, from <code>osv-vulnerabilities.storage.googleapis.com</code> and <code>www.cisa.gov</code>. The comparison happens on this server: nothing about your computers is sent, except which Linux releases to download lists for.</li>'
        . '<li>Runs from the scheduled tasks. The first load can take several days.</li>'
        . '<li>Covers Linux packages (Debian, Ubuntu, Rocky Linux, AlmaLinux). <strong>Windows applications are not covered yet:</strong> that needs an imported advisory list, and RivetIT has no screen for importing one.</li></ul>'
        . '<form action="post.php" method="post" autocomplete="off"><input type="hidden" name="csrf_token" value="' . $h($csrf) . '">'
        . '<div class="form-check form-switch mb-2"><input type="checkbox" class="form-check-input" id="ea_sw_vulnerability_scan" name="feature_vulnerability_scan" value="1"' . ($on ? ' checked' : '') . ($on || $inventory ? '' : ' disabled') . '>'
        . '<label class="form-check-label fw-semibold" for="ea_sw_vulnerability_scan">Vulnerability scanning (<code>vulnerability_scan</code>)</label>'
        . ($on || $inventory ? '' : '<div class="form-text text-warning-emphasis">Switch on "Collect installed software" first (the card above).</div>') . '</div>'
        . '<button type="submit" name="save_vulnerability_settings" class="btn btn-primary"' . ($on || $inventory ? '' : ' disabled') . '><i class="fas fa-save me-1"></i>Save vulnerability scanning</button></form>';
    if (!$on) {
        return $o . '</div></div>';
    }
    if (!$inventory) {
        $o .= '<div class="alert alert-warning mt-3 mb-0">The software inventory is switched off, so nothing new is checked.</div>';
    }
    $feed = $rmm->vulnerabilityReader()->feed();
    $c = rivetVulnCoverage($mysqli);
    $o .= '<hr><h5 class="h6">So far</h5><p class="mb-1">Last list loaded: <strong>' . ($feed['last_success_at'] === null ? 'not yet' : $h($feed['last_success_at']) . ' UTC') . '</strong>'
        . ($feed['stale'] && $feed['last_success_at'] !== null ? ' <span class="badge bg-warning text-dark">out of date</span>' : '') . '</p>'
        . '<p class="mb-2">' . $c['active'] . ' computers: <strong>' . $c['checked'] . '</strong> checked, <strong>' . $c['nothing'] . '</strong> with nothing that can be checked (for example Windows), <strong>' . $c['waiting'] . '</strong> not looked at yet.</p>';
    if ($feed['sources'] === []) {
        return $o . '<p class="small text-muted mb-0">No list has been requested yet. That happens with the next run of the scheduled tasks.</p></div></div>';
    }
    $rows = '';
    foreach ($feed['sources'] as $s) {
        $rows .= '<tr><td>' . $h($s['source'] . ' ' . $s['scope']) . '</td><td>' . (int) $s['advisory_count'] . '</td><td>' . ($s['last_success_at'] === null ? 'not finished yet' : $h($s['last_success_at']) . ' UTC') . '</td><td>' . $h($s['last_error'] ?? '') . '</td></tr>';
    }

    return $o . '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>List</th><th>Entries</th><th>Loaded</th><th>Last problem</th></tr></thead><tbody>' . $rows . '</tbody></table></div></div></div>';
}
