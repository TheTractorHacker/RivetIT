<?php
/*
 * RMM execution security hardening (RivetCore 1.0.0-rc.80): the pieces of UI the edition adds on top of Core's execution contexts, the approval chain,
 * the emergency suspension and the execution audit trail. Everything here is cosmetic gating: Core decides again on every call (context capability,
 * ability, chain, suspension) and refuses what it must.
 *
 *   labels            rivetRmmExecContextLabel(), rivetRmmExecReasonLabel(), rivetRmmExecStatePill() (state `refused`, reason `context_mismatch`, ...)
 *   context selector  rivetRmmExecContextField(): System / Restricted / Current User (+ a session field), non-system options only when offered
 *   who may           rivetRmmExecOffered() (per device or fleet wide: the agent announced it and the viewer holds the ability)
 *   approval chain    rivetRmmExecApprovalChain(): context, chain, stage / next stage and who approved which stage
 *   job context       rivetRmmExecJobContext(): requested / actual context and reason of a job row
 *   legacy gate       rivetRmmExecLegacyGate(): the checks the Tactical (non-Core) script paths must pass (suspension, enforcement, run_system, audit)
 */

use RivetCore\Rmm\Authz\RmmAbility;
use RivetCore\Rmm\Exec\ExecAudit;
use RivetCore\Rmm\Exec\ExecutionContext;

/** The contexts in the order they are offered. */
const RIVET_RMM_EXEC_CONTEXTS = ['system', 'restricted', 'current_user'];

function rivetRmmExecContextLabel(string $context): string
{
    return ['system' => 'System', 'restricted' => 'Restricted', 'current_user' => 'Current User'][$context] ?? ucfirst(str_replace('_', ' ', $context));
}

/** One line on what each context means, for the selector's help text. */
function rivetRmmExecContextHelp(string $context): string
{
    return [
        'system' => 'Runs as the agent itself: root on Linux, Local SYSTEM on Windows (as before).',
        'restricted' => 'Runs as one fixed, non-administrative account the agent creates on the device. It cannot change the system.',
        'current_user' => 'Runs inside the session of the person logged on to the device, with that person\'s rights.',
    ][$context] ?? '';
}

/** Plain words for a job's `reason` / `context_reason` (RivetCore 1.0.0 execution contexts). Unknown reasons keep their own text. */
function rivetRmmExecReasonLabel(?string $reason): string
{
    $reason = (string) $reason;
    $words = [
        'context_mismatch' => 'Context mismatch: the agent reported another context than the one requested (or none), so the result is not trusted',
        'context_unavailable' => 'The device could not provide this context',
        'context_unsupported' => 'The agent does not support this context',
        'session_unavailable' => 'No matching user session on the device',
        'identity_failed' => 'The agent could not take on the identity for this context',
        'policy' => 'Refused by the agent\'s policy',
        'capability_missing' => 'The device does not announce this context',
        'context_invalid' => 'The context is not valid',
        'execution_suspended' => 'Script execution is suspended',
        'session_ended' => 'The user session ended before the job finished',
        'actual_context_differs' => 'The agent ran it in a different context than requested',
        'actual_context_invalid' => 'The agent reported an unknown context',
        'actual_context_missing' => 'The agent did not report the context it used',
        'client_archived' => 'The department is archived',
    ];

    return $words[$reason] ?? $reason;
}

/** The state pill of a job; `refused` (the agent executed nothing) is shown as such, never as Failed. */
function rivetRmmExecStatePill(string $state, ?string $reason = null): string
{
    if ($state === 'refused') {
        return rivetRmmUiPill('crit', 'Refused');
    }
    if ($reason === 'context_mismatch') {
        return rivetRmmUiPill('warn', 'Context mismatch');
    }

    return '';
}

/**
 * The request / actual context and the reason of a job row (Core 1.0.0 `execution_context`, `execution_context_actual`, `context_reason`, `user_session`).
 * Empty for a plain System job.
 *
 * @param array<string,mixed> $job
 */
function rivetRmmExecJobContext(array $job): string
{
    $req = (string) ($job['execution_context'] ?? 'system');
    $act = $job['execution_context_actual'] ?? null;
    $reason = $job['context_reason'] ?? null;
    if ($req === 'system' && $act === null && $reason === null) {
        return '';
    }
    $o = '<div class="small text-muted">Context: ' . rmmH(rivetRmmExecContextLabel($req));
    if ($act !== null && $act !== $req) {
        $o .= ' (ran as ' . rmmH(rivetRmmExecContextLabel((string) $act)) . ')';
    } elseif ($act !== null) {
        $o .= ' (confirmed by the agent)';
    }
    if (!empty($job['user_session'])) {
        $o .= ', session ' . rmmH((string) $job['user_session']);
    }
    if ($reason !== null && $reason !== '') {
        $o .= '<br>' . rmmH(rivetRmmExecReasonLabel((string) $reason));
    }

    return $o . '</div>';
}

/**
 * Which non-system contexts may be offered. For one device: the agent announced the capability (`exec:restricted`, `exec:current_user`). For a fleet wide form
 * (`$deviceId` 0: a target, a schedule, a script's default): at least one device announced it. Either way the viewer must hold the context's ability.
 * `system` is always offered.
 *
 * @return list<string>
 */
function rivetRmmExecOffered(\mysqli $mysqli, int $userId, int $deviceId = 0): array
{
    $offered = ['system'];
    try {
        $rmm = rivetRmmModule($mysqli);
        foreach (['restricted', 'current_user'] as $c) {
            if (!$rmm->authorizer()->allowed($userId, (string) ExecutionContext::ability($c), 0)) {
                continue;
            }
            $has = $deviceId > 0 ? $rmm->execPolicy()->deviceSupports($deviceId, $c) : rivetRmmExecFleetAnnounces($mysqli, $c);
            if ($has) {
                $offered[] = $c;
            }
        }
    } catch (\Throwable) {
        // Core decides again; nothing here may break the page
    }

    return $offered;
}

/** Has any device announced the context's capability (one indexed-free LIKE over the small rmm_device_state table, once per request)? */
function rivetRmmExecFleetAnnounces(\mysqli $mysqli, string $context): bool
{
    static $memo = [];
    $cap = ExecutionContext::capability($context);
    if ($cap === null) {
        return true;
    }
    if (!isset($memo[$cap])) {
        $memo[$cap] = false;
        $r = @mysqli_query($mysqli, "SELECT 1 FROM rmm_device_state WHERE capabilities_json LIKE '%" . mysqli_real_escape_string($mysqli, $cap) . "%' LIMIT 1");
        $memo[$cap] = $r instanceof \mysqli_result && mysqli_num_rows($r) > 0;
    }

    return $memo[$cap];
}

/**
 * The execution context selector: a select (System / Restricted / Current User, only the offered ones) and, for Current User, the session field. When only
 * System is offered a hidden field keeps the form complete and nothing else is shown.
 *
 * @param list<string> $offered rivetRmmExecOffered()
 * @param string $name the field name of the context (`execution_context`); the session field is `user_session`
 */
function rivetRmmExecContextField(string $idp, array $offered, string $selected = 'system', string $session = '', string $name = 'execution_context', string $label = 'Run as', string $colClass = 'col-md-6', ?string $defaultLabel = null): string
{
    if ($defaultLabel !== null && $selected !== '' && !in_array($selected, $offered, true)) {
        $selected = '';
    } elseif ($defaultLabel === null && !in_array($selected, $offered, true)) {
        $selected = 'system';
    }
    if (count($offered) < 2) {
        return $defaultLabel !== null ? '' : '<input type="hidden" name="' . rmmH($name) . '" value="system">';
    }
    $opts = $defaultLabel !== null ? '<option value=""' . ($selected === '' ? ' selected' : '') . '>' . rmmH($defaultLabel) . '</option>' : '';
    $help = '';
    foreach (RIVET_RMM_EXEC_CONTEXTS as $c) {
        if (!in_array($c, $offered, true)) {
            continue;
        }
        $opts .= '<option value="' . $c . '"' . ($c === $selected ? ' selected' : '') . '>' . rmmH(rivetRmmExecContextLabel($c)) . '</option>';
        $help .= '<li><strong>' . rmmH(rivetRmmExecContextLabel($c)) . '</strong>: ' . rmmH(rivetRmmExecContextHelp($c)) . '</li>';
    }
    $showSession = $selected === 'current_user';

    return '<div class="' . rmmH($colClass) . ' rmm-exec-context" data-rmm-exec-context="' . rmmH($idp) . '"><label class="form-label" for="' . rmmH($idp) . '_ctx">' . rmmH($label) . '</label>'
        . '<select class="form-select select2" id="' . rmmH($idp) . '_ctx" name="' . rmmH($name) . '" data-rmm-exec-select="' . rmmH($idp) . '">' . $opts . '</select>'
        . (in_array('current_user', $offered, true)
            ? '<div class="mt-2" id="' . rmmH($idp) . '_sess_wrap"' . ($showSession ? '' : ' hidden') . '><label class="form-label small" for="' . rmmH($idp) . '_sess">Session (optional)</label>'
                . '<input class="form-control" type="text" maxlength="64" id="' . rmmH($idp) . '_sess" name="user_session" value="' . rmmH($session) . '" placeholder="empty = the one signed-in user" autocomplete="off">'
                . '<div class="form-text">An account name or session id. Leave it empty when one person is signed in at the console.</div></div>'
            : '')
        . '<details class="small text-muted mt-1"><summary>What the contexts mean</summary><ul class="mb-0 ps-3">' . $help . '</ul></details>'
        . '</div>';
}

/** rivetRmmExecOffered() for the signed-in user of the current request (the renderers of the script pages have no user in their arguments). @return list<string> */
function rivetRmmExecOfferedHere(int $deviceId = 0): array
{
    $mysqli = $GLOBALS['mysqli'] ?? null;

    return $mysqli instanceof \mysqli ? rivetRmmExecOffered($mysqli, (int) ($GLOBALS['session_user_id'] ?? 0), $deviceId) : ['system'];
}

/** Read `execution_context` and `user_session` from a POST into the keys of a Core request body (the context is left out for System: Core defaults to the version's). */
function rivetRmmExecReadPost(string $name = 'execution_context'): array
{
    $ctx = (string) ($_POST[$name] ?? '');
    if (!in_array($ctx, RIVET_RMM_EXEC_CONTEXTS, true)) {
        return [];
    }
    $out = ['execution_context' => $ctx];
    if ($ctx === 'current_user') {
        $s = trim((string) ($_POST['user_session'] ?? ''));
        $out['user_session'] = $s === '' ? null : mb_substr($s, 0, 64);
    } else {
        $out['user_session'] = null;
    }

    return $out;
}

/**
 * The approval's execution part: the context, the chain, the stage waiting and who approved which stage. The approval row is Core's (`execution_context`,
 * `chain`, `stage`, `next_stage`, `steps`); for an adhoc request the frozen text is shown by the caller.
 *
 * @param array<string,mixed> $a an approval row
 * @param array<int,string> $names user id => name
 */
function rivetRmmExecApprovalChain(array $a, array $names = []): string
{
    $ctx = (string) ($a['execution_context'] ?? 'system');
    $chain = (string) ($a['chain'] ?? 'single');
    $steps = (array) ($a['steps'] ?? []);
    $next = $a['next_stage'] ?? null;
    $words = ['single' => 'One approval', 'second' => 'A second person', 'final' => 'A final approver', 'second_final' => 'A second person, then a final approver'];
    $o = '<div class="small mt-2"><span class="text-muted">Context:</span> ' . rmmH(rivetRmmExecContextLabel($ctx)) . ' &middot; <span class="text-muted">Chain:</span> ' . rmmH($words[$chain] ?? $chain);
    if (!empty($a['user_session'])) {
        $o .= ' &middot; <span class="text-muted">Session:</span> ' . rmmH((string) $a['user_session']);
    }
    if ($next !== null && $next !== '') {
        $o .= ' &middot; <span class="text-muted">Waiting for:</span> ' . rivetRmmUiPill('warn', $next === 'final' ? 'Final approval' : 'Second approval');
    }
    $o .= '</div>';
    if ($steps !== []) {
        $o .= '<ul class="small mb-0 mt-1 ps-3">';
        foreach ($steps as $st) {
            $by = $names[(int) ($st['by'] ?? 0)] ?? ('user #' . (int) ($st['by'] ?? 0));
            $o .= '<li>' . rmmH(($st['stage'] ?? '') === 'final' ? 'Final stage' : 'Second stage') . ': ' . rmmH((string) ($st['decision'] ?? '')) . 'd by ' . rmmH($by) . ($st['at'] ?? null ? ' <span class="text-muted">' . rivetRmmUiTime((string) $st['at']) . '</span>' : '') . '</li>';
        }
        $o .= '</ul>';
    }
    if ($next === 'final') {
        $o .= '<p class="small text-muted mb-0 mt-1"><i class="fas fa-info-circle me-1" aria-hidden="true"></i>The final approval needs an administrator or someone granted <code>rmm.script.approve_final</code>. Nobody approves their own request.</p>';
    }

    return $o;
}

/**
 * A banner for a device page while script execution is suspended for it (any scope that reaches it). Core's own check; an unreadable state counts as suspended.
 */
function rivetRmmExecDeviceBanner(int $deviceId): string
{
    $mysqli = $GLOBALS['mysqli'] ?? null;
    if ($deviceId <= 0 || !$mysqli instanceof \mysqli) {
        return '';
    }
    try {
        $rmm = rivetRmmModule($mysqli);
        $dev = $rmm->technician()->visibleDevice((int) ($GLOBALS['session_user_id'] ?? 0), $deviceId);
        $s = $dev === null ? null : $rmm->executionGate()->check($dev);
    } catch (\Throwable) {
        return '';
    }
    if ($s === null) {
        return '';
    }

    return '<div class="alert alert-danger d-flex align-items-start" role="alert" id="rmm-exec-suspended"><i class="fas fa-ban me-2 mt-1" aria-hidden="true"></i><div><strong>Script execution is suspended for this device</strong>'
        . (!empty($s['unreadable']) ? ' (the suspension state could not be read, so scripts are held)' : ' (suspension #' . (int) $s['suspension_id'] . ', ' . rmmH((string) $s['scope_type']) . ' scope): ' . rmmH((string) $s['reason']))
        . '<div class="small">Script jobs are refused and queued ones were cancelled. Check-ins, monitoring and inventory carry on. <a href="/agent/rmm_exec_control.php">Execution control</a></div></div></div>';
}

/**
 * The gate every edition script path that does NOT go through Core's job queue must pass (the legacy Tactical runs and the automation `run_script` action).
 * Returns null when the run may go ahead, else the text to show. Every refusal and every allowed run is written to the execution audit trail.
 *
 * With `exec_approval_enforcement` off a System run is decided exactly as before; only an active suspension (instance, client or site scope, as the asset
 * belongs to no Core agent device) stops it. With the switch on, a Tactical run cannot follow the approval chain, so it is refused: the same script must be
 * run through the RivetIT agent, where the chain applies.
 *
 * @param int $userId the user the run acts as (0: an automation without one)
 */
function rivetRmmExecLegacyGate(\mysqli $mysqli, int $userId, int $assetId, int $clientId, int $locationId, string $what, string $origin): ?string
{
    try {
        if (!class_exists(\RivetCore\Rmm\RmmModule::class) || !rivetRmmEnabled($mysqli)) {
            return null;
        }
        $rmm = rivetRmmModule($mysqli);
        $audit = $rmm->execAudit();
        $meta = ['source' => $origin, 'requested_by' => $userId, 'asset_id' => $assetId, 'context' => 'system', 'device_id' => 0];
        $s = $rmm->executionGate()->check(['device_id' => 0, 'client_id' => $clientId, 'location_id' => $locationId]);
        if ($s !== null) {
            $audit->event(ExecAudit::EVENT_RUN_REFUSED, 'Job Refused (Execution Suspended)', "$what was refused: script execution is suspended (suspension #" . (int) $s['suspension_id'] . ')', $userId, $clientId, $assetId,
                'rmm_job', null, $meta + ['reason' => 'suspended', 'suspension_id' => (int) $s['suspension_id']]);

            return 'Script execution is suspended (suspension #' . (int) $s['suspension_id'] . '). Nothing was run.';
        }
        if ($rmm->execPolicy()->enforced()) {
            $why = $userId > 0 ? $rmm->execPolicy()->runDenial($userId, 'system', $clientId) : 'An automation cannot ask for an approval.';
            $audit->event(ExecAudit::EVENT_RUN_REFUSED, 'Job Refused (Approval Chain)', "$what was refused: the approval chain is enforced and a Tactical RMM run cannot follow it", $userId, $clientId, $assetId, 'rmm_job', null,
                $meta + ['reason' => 'chain_not_possible', 'detail' => $why ?? 'enforced']);

            return 'The approval chain is switched on, and a script run through Tactical RMM cannot follow it. Run the script through the RivetIT agent instead.';
        }
        $audit->event(ExecAudit::EVENT_RUN_QUEUED, null, "$what was allowed (legacy Tactical RMM path)", $userId, $clientId, $assetId, 'rmm_job', null, $meta + ['via' => 'tactical']);
    } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) {
        error_log('rmm exec legacy gate: ' . get_class($e));
        // fail closed only on the part that can be read: an unreadable suspension table is reported by Core as a suspension (unreadable) above; anything else lets the legacy run proceed as before
    }

    return null;
}
