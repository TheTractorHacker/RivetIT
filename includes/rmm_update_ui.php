<?php
/*
 * One computer's agent update controls (administrators): the update ring, and "Update this computer to <version>".
 * Read model and markup only. The actions are agent/post/rmm_agent.php (set_ring, update_push) -> RivetCore TechnicianActions, which check again.
 */

require_once __DIR__ . '/rmm_ui_render.php';   // rmmH()

/**
 * What the card shows for one device row. `target` is the newest version that "push" would accept for this computer (its OS and CPU, hosted
 * here, newer than the running agent), asked of RivetCore's own evaluator so the button cannot promise what the push refuses; null when none.
 *
 * @param array<string,mixed> $dev an endpoint_agent_devices row
 * @return array{ring:string,effective_ring:string,running:string,target:?string,pending:bool}
 */
function rivetRmmAgentUpdateModel(\RivetCore\Rmm\RmmModule $rmm, array $dev): array
{
    $updates = $rmm->updates();
    $running = (string) ($dev['agent_version'] ?? '');
    $now = $updates->explainOffer($dev);
    $versions = [];
    foreach ($now['candidates'] as $c) {
        if ($running !== '' && version_compare((string) $c['version'], $running, '>')) {
            $versions[(string) $c['version']] = true;
        }
    }
    $versions = array_keys($versions);
    usort($versions, static fn ($a, $b): int => version_compare((string) $b, (string) $a));
    $state = json_decode((string) ($dev['update_state_json'] ?? ''), true);
    $state = is_array($state) ? $state : [];
    $target = null;
    foreach ($versions as $v) {
        // Read only: the row is asked about "as if pushed" and nothing is written.
        $probe = ['update_state_json' => json_encode(['forced_version' => (string) $v] + $state)] + $dev;
        foreach ($updates->explainOffer($probe)['candidates'] as $c) {
            if ($c['version'] === (string) $v && $c['forced'] && $c['offered']) {
                $target = (string) $v;
                break 2;
            }
        }
    }
    if (!$rmm->featureOn('updates')) {
        $target = null;
    }

    return [
        'ring' => (string) $dev['ring'],
        'effective_ring' => (string) $updates->withEffectiveRing($dev)['ring'],
        'running' => $running,
        'target' => $target,
        'pending' => $target !== null && ($state['forced_version'] ?? null) === $target,
    ];
}

/** @param array{ring:string,effective_ring:string,running:string,target:?string,pending:bool} $m */
function rivetRmmAgentUpdateCard(array $m, int $deviceId, string $hostname, string $csrf): string
{
    $js = dirname(__DIR__) . '/js/rmm_agent_update.js';
    $options = '';
    foreach (['stable' => 'Stable', 'pilot' => 'Pilot'] as $v => $label) {
        $options .= '<option value="' . $v . '"' . ($m['ring'] === $v ? ' selected' : '') . '>' . $label . '</option>';
    }
    $body = '<p class="small mb-2">Installed agent: <span class="ifm-mono">' . rmmH($m['running'] !== '' ? $m['running'] : 'not reported') . '</span></p>'
        . '<label class="form-label small mb-1" for="rmm-ring">Update ring</label>'
        . '<div class="d-flex gap-2"><select class="form-select form-select-sm w-auto" id="rmm-ring">' . $options . '</select>'
        . '<button type="button" class="btn btn-sm btn-outline-secondary" data-rmm-ring-save>Save ring</button></div>'
        . '<div class="form-text mb-2">Stable computers get stable releases only.<br>Pilot computers also get pilot releases.</div>';
    if ($m['effective_ring'] !== $m['ring']) {
        $body .= '<div class="alert alert-info py-1 px-2 small">A policy puts this computer in the ' . rmmH($m['effective_ring']) . ' ring. The choice here applies only when no policy sets one.</div>';
    }
    if ($m['target'] === null) {
        $body .= '<p class="small text-muted mb-0">No newer version can be sent to this computer.</p>';
    } elseif ($m['pending']) {
        $body .= '<p class="small mb-0">Version ' . rmmH($m['target']) . ' is waiting for the next check-in: the agent then updates and restarts. The computer itself does not restart.</p>';
    } else {
        $body .= '<button type="button" class="btn btn-sm btn-primary" data-rmm-update-to="' . rmmH($m['target']) . '">Update this computer to ' . rmmH($m['target']) . '</button>'
            . '<div class="form-text">At the next check-in the agent updates and restarts. The computer itself does not restart.</div>';
    }

    return '<section class="card card-dark mb-3" id="rmm-agent-update" data-device-id="' . $deviceId . '" data-host="' . rmmH($hostname) . '" data-csrf="' . rmmH($csrf) . '">'
        . '<div class="card-header py-2"><h6 class="mb-0"><i class="fas fa-cloud-download-alt me-2 text-secondary" aria-hidden="true"></i>Agent updates</h6></div>'
        . '<div class="card-body py-2">' . $body . '<div class="small mt-2" data-rmm-update-msg role="status" aria-live="polite"></div></div></section>'
        . '<script src="/js/rmm_agent_update.js?v=' . (file_exists($js) ? filemtime($js) : 0) . '" defer></script>';
}
