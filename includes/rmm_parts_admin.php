<?php
/*
 * Administration > Endpoint agent > Parts of the RMM: the feature switches of RivetCore that had no control of their own (until now only the presets of the
 * module switch set them). `remote` and `reports` are not offered: nothing reads them, and a switch that does nothing would mislead.
 * "Jobs" and "agent updates" are also emergency stops: one click switches them off, switching them on needs a ticked confirmation (checked on the server).
 */

/** feature => [name, what it does, what stops when off, what depends on it] */
const RIVET_RMM_PARTS = [
    'monitoring' => ['Health and checks', 'Evaluates each computer\'s checks and keeps its online state up to date.', 'Check results are ignored and the state on assets stops updating.', 'Alerts that come from checks.'],
    'metrics' => ['Performance readings', 'Stores processor, memory and disk readings.', 'No new readings are stored and the graphs stop.', 'Only the graphs and reports built on those readings.'],
    'jobs' => ['Jobs (sending work to computers)', 'Lets Rivet run scripts, commands and installs on computers.', 'Nothing new can be started, waiting jobs are not handed out, and results of jobs already running are lost.', 'Scripts and schedules, patch installs, software deployment and disk space scans.'],
    'updates' => ['Agent updates', 'Offers computers a newer version of the Rivet agent.', 'Computers keep the agent version they have. Windows and Linux patching is separate and not affected.', 'Nothing else.'],
    'storage_scan' => ['Disk space scans', 'Finds which folders fill a computer\'s disk, when asked.', 'No scans are run.', 'Needs Jobs. RivetIT has no screen for it yet.'],
    'remote_providers' => ['Other remote access tools', 'Lets a department use a remote access tool other than MeshCentral.', 'Every department uses MeshCentral.', 'RivetIT has no screen to choose another tool yet.'],
];

/** Switching one of these on again must be confirmed. */
const RIVET_RMM_PARTS_CONFIRM = ['jobs', 'updates'];

/** @param array<string,mixed> $features */
function rivetEaPartsCard(array $features, string $csrf): string
{
    $h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
    $o = '<div class="card mb-3" id="rmm-parts"><div class="card-header"><h4 class="card-title mb-0">Parts of the RMM</h4></div><div class="list-group list-group-flush">';
    foreach (RIVET_RMM_PARTS as $key => [$name, $does, $stops, $needs]) {
        $on = !empty($features[$key]);
        $confirm = !$on && in_array($key, RIVET_RMM_PARTS_CONFIRM, true);
        $o .= '<div class="list-group-item" id="rmm-part-' . $key . '"><div class="d-flex flex-wrap gap-3 align-items-start justify-content-between">'
            . '<div class="flex-grow-1" style="min-width:16rem;max-width:52rem"><div class="fw-semibold">' . $h($name) . ' <span class="badge bg-' . ($on ? 'success' : 'secondary') . ' ms-1">' . ($on ? 'On' : 'Off') . '</span></div>'
            . '<div class="small">' . $h($does) . '</div><div class="small text-muted"><strong>When off:</strong> ' . $h($stops) . ' <strong>Depends on it:</strong> ' . $h($needs) . '</div></div>'
            . '<form method="post" action="post.php" class="d-flex flex-wrap align-items-center gap-2"><input type="hidden" name="csrf_token" value="' . $h($csrf) . '"><input type="hidden" name="rmm_part" value="' . $key . '"><input type="hidden" name="part_on" value="' . ($on ? '0' : '1') . '">'
            . ($confirm ? '<label class="form-check mb-0 small"><input type="checkbox" class="form-check-input" name="confirm_on" value="1" required><span class="form-check-label">Yes, switch it on again</span></label>' : '')
            . '<button type="submit" name="save_rmm_part" class="btn btn-sm ' . ($on ? 'btn-outline-danger' : 'btn-outline-success') . '" aria-label="' . $h(($on ? 'Switch off ' : 'Switch on ') . $name) . '">' . ($on ? 'Switch off' : 'Switch on') . '</button></form></div></div>';
    }

    return $o . '</div></div>';
}
