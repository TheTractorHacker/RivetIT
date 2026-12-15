<?php
/*
 * RMM execution control and execution audit pages (RivetCore 1.0.0-rc.80, docs/rmm/EXEC_EDITION_ADOPTION.md step 5).
 *
 *   rivetRmmExecControlPage()  the execution policy (the exec_approval_enforcement switch, approval modes, admin self-approval) and the emergency suspension
 *                              (list, suspend with a reason, resume with a reason). Posts go to agent/post/rmm_exec.php, which calls Core's technician API as the user.
 *   rivetRmmExecAuditPage()    a read-only, filterable, paged view of the execution audit trail (GET endpoint_devices/exec_audit).
 *
 * Every read and write goes through RivetCore as the signed-in user; the buttons shown here are cosmetic gating and Core decides again.
 */

require_once __DIR__ . '/rmm_scr_ui.php';

const RIVET_RMM_EXEC_HANDLER = 'rmm_exec';
const RIVET_RMM_EXEC_SCOPES = ['all', 'client', 'site', 'group', 'device'];

/** Words for the approval modes of Restricted and Current User. */
function rivetRmmExecModeWords(): array
{
    return ['none' => 'One person: the requester needs the run permission', 'second' => 'A second person must approve', 'chain' => 'The full chain: a second person, then a final approver'];
}

/** Plain words for an audit event (`rmm.exec.<event>` without the prefix). */
function rivetRmmExecEventLabel(string $event): string
{
    $w = ['denied' => 'Denied', 'approval_requested' => 'Approval requested', 'approval_step' => 'Approval step', 'approval_granted' => 'Approved', 'approval_rejected' => 'Rejected',
        'approval_tampered' => 'Approval tampered with', 'self_approved' => 'Self-approved (administrator)', 'flag_lowered' => 'Approval flag lowered', 'policy_changed' => 'Policy changed',
        'policy_denied' => 'Policy change denied', 'run_queued' => 'Run queued', 'run_refused' => 'Run refused', 'job_finished' => 'Job finished', 'job_refused' => 'Job refused by the agent',
        'context_failure' => 'Context failure', 'suspended' => 'Execution suspended', 'resumed' => 'Execution resumed', 'suspension_denied' => 'Suspension denied'];

    return $w[$event] ?? ucfirst(str_replace('_', ' ', $event));
}

/** @return array{policy:?array<string,mixed>,suspensions:list<array<string,mixed>>,error:string,can_suspend:bool,can_admin:bool,scope:array<string,array<int,string>>,names:array<int,string>,instance:?array<string,mixed>} */
function rivetRmmExecControlView(array $ctx): array
{
    $mysqli = $ctx['mysqli'];
    $authz = rivetRmmModule($mysqli)->authorizer();
    $vm = ['policy' => null, 'suspensions' => [], 'error' => '', 'can_suspend' => $authz->allowed($ctx['uid'], \RivetCore\Rmm\Authz\RmmAbility::EXEC_SUSPEND, 0), 'can_admin' => $ctx['perm']['admin'],
        'scope' => rivetRmmAutoScopeData($mysqli, $ctx['uid']), 'names' => [], 'instance' => null];
    if ($vm['can_admin']) {
        $p = rivetRmmScrApi($ctx, 'GET', ['exec_policy']);
        $vm['policy'] = $p['ok'] ? (array) ($p['data']['policy'] ?? []) : null;
        if (!$p['ok']) {
            $vm['error'] = $p['error'];
        }
    }
    $s = rivetRmmScrApi($ctx, 'GET', ['suspensions'], ['limit' => '100', 'include_lifted' => '1']);
    if ($s['ok']) {
        $vm['suspensions'] = (array) ($s['data']['data'] ?? []);
        foreach ($vm['suspensions'] as $row) {
            if (($row['scope_type'] ?? '') === 'instance' && empty($row['lifted_at'])) {   // a lifted instance suspension is history, not a banner
                $vm['instance'] = $row;
            }
        }
    } elseif ($vm['error'] === '') {
        $vm['error'] = $s['error'];
    }
    $ids = [];
    foreach ($vm['suspensions'] as $row) {
        $ids[] = (int) ($row['created_by'] ?? 0);
        $ids[] = (int) ($row['lifted_by'] ?? 0);
    }
    $vm['names'] = rivetRmmScrUserNames($mysqli, $ids);

    return $vm;
}

function rivetRmmExecScopeText(array $row, array $scopeData): string
{
    $type = (string) ($row['scope_type'] ?? '');

    return $type === 'instance' ? 'All devices (the whole instance)' : rivetRmmAutoScopeLabel($type, (int) ($row['scope_id'] ?? 0), $scopeData);
}

function rivetRmmExecControlPage(array $vm, array $ctx): string
{
    $csrf = $ctx['csrf'];
    $self = '/agent/rmm_exec_control.php';
    $h = static fn (string $action, string $extra = ''): string => '<form method="post" action="/agent/post/' . RIVET_RMM_EXEC_HANDLER . '.php" data-rmm-once="1">' . rivetRmmAutoHidden($csrf, $self)
        . '<input type="hidden" name="action" value="' . $action . '">' . $extra;
    $o = rivetRmmAutoHeader('Execution control', 'shield-alt', '<a class="btn btn-outline-secondary" href="/agent/rmm_exec_audit.php"><i class="fas fa-clipboard-list me-1" aria-hidden="true"></i>Execution audit</a>',
        'The emergency stop and the approval policy for scripts that run on devices. Suspending stops new script jobs (queued ones are cancelled); check-ins, monitoring and inventory carry on.');
    if ($vm['error'] !== '') {
        $o .= '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($vm['instance'] !== null) {
        $o .= '<div class="alert alert-danger" role="alert"><i class="fas fa-ban me-1" aria-hidden="true"></i><strong>Script execution is suspended for the whole instance</strong> (suspension #' . (int) $vm['instance']['suspension_id'] . '): ' . rmmH((string) $vm['instance']['reason']) . '</div>';
    }

    // ---- suspensions
    $rows = '';
    foreach ($vm['suspensions'] as $s) {
        $lifted = !empty($s['lifted_at']);
        $by = $vm['names'][(int) ($s['created_by'] ?? 0)] ?? ('user #' . (int) ($s['created_by'] ?? 0));
        $act = '';
        if (!$lifted && $vm['can_suspend']) {
            $act = $h('resume', '<input type="hidden" name="suspension_id" value="' . (int) $s['suspension_id'] . '">')
                . '<div class="input-group input-group-sm"><label class="visually-hidden" for="res_' . (int) $s['suspension_id'] . '">Reason to resume</label><input class="form-control" type="text" id="res_' . (int) $s['suspension_id'] . '" name="reason" maxlength="500" required placeholder="Reason to resume">'
                . '<button class="btn btn-outline-success" type="submit">Resume</button></div></form>';
        }
        $rows .= '<tr><td class="ps-3">#' . (int) $s['suspension_id'] . '</td><td>' . rmmH(rivetRmmExecScopeText($s, $vm['scope'])) . '</td><td>' . rmmH((string) $s['reason']) . '</td><td>' . rmmH($by) . '<div class="small text-muted">' . rivetRmmUiTime((string) $s['created_at']) . '</div></td>'
            . '<td>' . ($lifted ? rivetRmmUiPill('off', 'Lifted') . '<div class="small text-muted">' . rmmH(trim((isset($s['lifted_by']) && $s['lifted_by'] !== null ? 'by ' . ($vm['names'][(int) $s['lifted_by']] ?? 'user #' . (int) $s['lifted_by']) . ': ' : '') . (string) ($s['lift_reason'] ?? ''))) . '</div>' : rivetRmmUiPill('crit', 'Suspended') . '<div class="small text-muted">' . (int) ($s['cancelled_jobs'] ?? 0) . ' queued job(s) cancelled</div>') . '</td>'
            . '<td class="pe-3">' . $act . '</td></tr>';
    }
    $table = $rows === '' ? rivetRmmUiEmpty('fas fa-play-circle', 'Nothing is suspended', 'Script execution is running everywhere you can see.')
        : '<div class="table-responsive"><table class="table table-sm mb-0"><caption class="visually-hidden">Suspensions</caption>' . rivetRmmUiThead(['#', 'Scope', 'Reason', 'Suspended by', 'State', '']) . '<tbody>' . $rows . '</tbody></table></div>';
    $o .= rivetRmmUiCard('Suspensions', 'pause-circle', $table, $vm['instance'] !== null ? 'danger' : '', '<span class="small text-muted">' . count($vm['suspensions']) . ' shown</span>', true, 'exec-suspensions');

    if ($vm['can_suspend']) {
        $form = $h('suspend') . '<div class="row g-3"><div class="col-md-6">' . rivetRmmAutoScopePicker('sus', RIVET_RMM_EXEC_SCOPES, 'device', 0, $vm['scope'], 'Suspend script execution for')
            . '<div class="form-text">A group, and the whole instance, need access to every department; the instance also needs an administrator.</div></div>'
            . '<div class="col-md-6"><label class="form-label" for="sus_reason">Reason (required, kept in the audit trail)</label><textarea class="form-control" id="sus_reason" name="reason" rows="3" maxlength="500" required></textarea></div>'
            . '<div class="col-12"><button type="submit" class="btn btn-danger" data-rmm-confirm="Suspend script execution for this scope? Queued script jobs on it are cancelled and nothing new runs until it is resumed." data-rmm-confirm-label="Suspend"><i class="fas fa-pause me-1" aria-hidden="true"></i>Suspend execution</button></div></div></form>';
        $o .= rivetRmmUiCard('Suspend script execution', 'hand-paper', $form, 'warning');
    } else {
        $o .= '<p class="small text-muted"><i class="fas fa-lock me-1" aria-hidden="true"></i>Your role cannot suspend or resume script execution (<code>rmm.exec.suspend</code>).</p>';
    }

    // ---- policy
    if ($vm['can_admin'] && is_array($vm['policy'])) {
        $p = $vm['policy'];
        $on = !empty($p['exec_approval_enforcement']);
        $modeSel = static function (string $name, string $cur): string {
            $x = '<select class="form-select" name="' . $name . '" id="pol_' . $name . '">';
            foreach (rivetRmmExecModeWords() as $k => $w) {
                $x .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . rmmH($w) . '</option>';
            }

            return $x . '</select>';
        };
        $pf = $h('save_policy') . '<div class="row g-3"><div class="col-12"><div class="alert ' . ($on ? 'alert-warning' : 'alert-secondary') . ' mb-2" role="note"><i class="fas fa-exclamation-triangle me-1" aria-hidden="true"></i>'
            . '<strong>Approval chain for System scripts: ' . ($on ? 'ON' : 'off') . '.</strong> While it is on, every System script run by a technician needs a second technician and then a final approval, and an administrator\'s run needs one other final approver. '
            . 'Scripts run through Tactical RMM and by automations cannot follow the chain and are refused. Before turning it on: empty the approval queue, decide how automations run, and grant the final-approval role permission to the people who will give it. '
            . 'Turning it off is immediate and audited; requests asked while it was on keep their chain.</div>'
            . '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="pol_enf" name="exec_approval_enforcement" value="1"' . ($on ? ' checked' : '') . '><label class="form-check-label" for="pol_enf">Enforce the approval chain for System scripts (<code>exec_approval_enforcement</code>)</label></div></div>'
            . '<div class="col-md-6"><label class="form-label" for="pol_restricted_approval">Restricted context</label>' . $modeSel('restricted_approval', (string) ($p['restricted_approval'] ?? 'none')) . '</div>'
            . '<div class="col-md-6"><label class="form-label" for="pol_current_user_approval">Current User context</label>' . $modeSel('current_user_approval', (string) ($p['current_user_approval'] ?? 'none')) . '</div>'
            . '<div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="pol_self" name="allow_admin_self_approval" value="1"' . (!empty($p['allow_admin_self_approval']) ? ' checked' : '') . '><label class="form-check-label" for="pol_self">An administrator may approve his own request (needed for automation that runs as an administrator identity)</label></div></div>'
            . '<div class="col-12"><button type="submit" class="btn btn-primary" data-rmm-confirm="Save the execution policy? ' . ($on ? 'The approval chain is currently ON.' : 'Turning the approval chain on changes how every System script run is approved.') . '" data-rmm-confirm-label="Save"><i class="fas fa-save me-1" aria-hidden="true"></i>Save the policy</button></div></div></form>';
        $o .= rivetRmmUiCard('Execution policy (instance default)', 'user-shield', $pf, $on ? 'warning' : '');
    } elseif ($vm['can_admin']) {
        $o .= '<p class="small text-muted">The execution policy could not be read.</p>';
    }

    return $o . rivetRmmAutoConfirmModal() . rivetRmmAutoScriptsOn();
}

/** @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int,error:string,filters:array<string,string>,names:array<int,string>} */
function rivetRmmExecAuditView(array $ctx, array $get): array
{
    $filters = [];
    foreach (\RivetCore\Rmm\Exec\ExecAuditReader::FILTERS as $k) {
        $v = $get[$k] ?? '';
        if (is_string($v) && trim($v) !== '') {
            $filters[$k] = trim($v);
        }
    }
    $page = max(1, (int) ($get['page'] ?? 1));
    $r = rivetRmmScrApi($ctx, 'GET', ['exec_audit'], $filters + ['page' => (string) $page, 'per_page' => '50']);
    $vm = ['rows' => [], 'total' => 0, 'page' => $page, 'pages' => 1, 'error' => '', 'filters' => $filters, 'names' => []];
    if (!$r['ok']) {
        $vm['error'] = $r['error'] !== '' ? $r['error'] : 'The execution audit trail could not be read.';

        return $vm;
    }
    $vm['rows'] = (array) ($r['data']['data'] ?? []);
    $vm['total'] = (int) ($r['data']['total'] ?? 0);
    $vm['pages'] = max(1, (int) ($r['data']['pages'] ?? 1));
    $ids = [];
    foreach ($vm['rows'] as $row) {
        $ids[] = (int) ($row['actor_user_id'] ?? 0);
    }
    $vm['names'] = rivetRmmScrUserNames($ctx['mysqli'], $ids);

    return $vm;
}

function rivetRmmExecAuditPage(array $vm, array $ctx): string
{
    $self = '/agent/rmm_exec_audit.php';
    $o = rivetRmmAutoHeader('Execution audit', 'clipboard-list', '<a class="btn btn-outline-secondary" href="/agent/rmm_exec_control.php"><i class="fas fa-shield-alt me-1" aria-hidden="true"></i>Execution control</a>',
        'Who asked to run which script where, in which context and with what result; who approved it, and every denial, refusal, context failure and suspension. Read-only. Script text, parameters and output are never kept here.');
    $f = $vm['filters'];
    $in = static fn (string $name, string $label, string $type = 'text', string $ph = ''): string => '<div class="col-md-3 col-sm-6"><label class="form-label small" for="ea_' . $name . '">' . rmmH($label) . '</label><input class="form-control form-control-sm" type="' . $type . '" id="ea_' . $name . '" name="' . $name . '" value="' . rmmH($f[$name] ?? '') . '"' . ($ph !== '' ? ' placeholder="' . rmmH($ph) . '"' : '') . '></div>';
    $sel = static function (string $name, string $label, array $opts) use ($f): string {
        $x = '<div class="col-md-3 col-sm-6"><label class="form-label small" for="ea_' . $name . '">' . rmmH($label) . '</label><select class="form-select form-select-sm" id="ea_' . $name . '" name="' . $name . '"><option value="">Any</option>';
        foreach ($opts as $k => $w) {
            $x .= '<option value="' . rmmH((string) $k) . '"' . (($f[$name] ?? '') === (string) $k ? ' selected' : '') . '>' . rmmH((string) $w) . '</option>';
        }

        return $x . '</select></div>';
    };
    $ctxs = ['system' => 'System', 'restricted' => 'Restricted', 'current_user' => 'Current User'];
    $events = [];
    foreach (\RivetCore\Rmm\Exec\ExecAudit::EVENTS as $e) {
        $events[$e] = rivetRmmExecEventLabel($e);
    }
    $o .= '<form method="get" action="' . $self . '" class="card card-dark mb-3"><div class="card-body"><div class="row g-2 align-items-end">'
        . $sel('event', 'Event', $events) . $sel('context', 'Context requested', $ctxs) . $sel('actual_context', 'Context it ran as', $ctxs)
        . $sel('result', 'Result', ['succeeded' => 'Succeeded', 'failed' => 'Failed', 'timed_out' => 'Timed out', 'refused' => 'Refused', 'cancelled' => 'Cancelled'])
        . $in('device_id', 'Device id', 'number') . $in('client_id', 'Department id', 'number') . $in('requested_by', 'Requested by (user id)', 'number') . $in('approver_id', 'Approver (user id)', 'number')
        . $in('job_id', 'Job id') . $in('from', 'From', 'date') . $in('to', 'To', 'date')
        . '<div class="col-md-3 col-sm-6"><button type="submit" class="btn btn-primary btn-sm">Filter</button> <a class="btn btn-outline-secondary btn-sm" href="' . $self . '">Clear</a></div></div></div></form>';
    if ($vm['error'] !== '') {
        return $o . '<div class="alert alert-danger" role="alert">' . rmmH($vm['error']) . '</div>';
    }
    if ($vm['rows'] === []) {
        return $o . rivetRmmUiCard('Events', 'clipboard-list', rivetRmmUiEmpty('fas fa-clipboard-list', 'No events match', 'Try a wider date range or clear the filters.'));
    }
    $rows = '';
    foreach ($vm['rows'] as $r) {
        $d = (array) ($r['data'] ?? []);
        $actor = $r['actor_user_id'] !== null ? ($vm['names'][(int) $r['actor_user_id']] ?? 'user #' . (int) $r['actor_user_id']) : 'system';
        $bits = [];
        foreach (['context' => 'requested', 'execution_context' => 'requested', 'actual_context' => 'ran as'] as $k => $word) {
            if (!empty($d[$k]) && is_string($d[$k])) {
                $bits[] = $word . ' ' . rivetRmmExecContextLabel($d[$k]);
            }
        }
        foreach (['result' => 'result', 'reason' => 'reason', 'context_reason' => 'reason', 'device_id' => 'device', 'job_id' => 'job', 'approval_id' => 'approval', 'suspension_id' => 'suspension', 'script_id' => 'script'] as $k => $word) {
            if (isset($d[$k]) && $d[$k] !== '' && $d[$k] !== null && !is_array($d[$k])) {
                $val = (string) $d[$k];
                $bits[] = $word . ' ' . ($k === 'reason' || $k === 'context_reason' ? rivetRmmExecReasonLabel($val) : ($k === 'job_id' ? substr($val, 0, 8) : $val));
            }
        }
        $rows .= '<tr><td class="ps-3 text-nowrap">' . rivetRmmUiTime((string) $r['created_at']) . '</td><td>' . rmmH(rivetRmmExecEventLabel((string) $r['event'])) . '</td><td>' . rmmH($actor) . '</td>'
            . '<td>' . rmmH((string) ($r['summary'] ?? '')) . ($bits !== [] ? '<div class="small text-muted">' . rmmH(implode(' · ', $bits)) . '</div>' : '') . '</td></tr>';
    }
    $url = static fn (int $p): string => $self . '?' . http_build_query($vm['filters'] + ($p > 1 ? ['page' => $p] : []));
    $table = '<div class="table-responsive"><table class="table table-sm mb-0"><caption class="visually-hidden">Execution audit trail</caption>' . rivetRmmUiThead(['When', 'Event', 'By', 'What']) . '<tbody>' . $rows . '</tbody></table></div>'
        . '<div class="px-3 pb-3">' . rivetRmmScrPager($vm['page'], $vm['total'], 50, $url) . '</div>';

    return $o . rivetRmmUiCard('Events', 'clipboard-list', $table, '', '<span class="small text-muted">' . (int) $vm['total'] . ' in all</span>', true);
}
