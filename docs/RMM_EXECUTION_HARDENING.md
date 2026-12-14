# RMM execution security hardening (RivetCore 1.0.0-rc.80)

How RivetIT adopts the execution contexts, the approval chain, the emergency suspension and the execution audit of RivetCore rc.80. The contract is
RivetCore's `docs/rmm/EXECUTION_CONTEXTS.md`; the checklist this follows is `docs/rmm/EXEC_EDITION_ADOPTION.md`.

## Rollout (nothing changes until step 4)

1. **Update** (database 2.6.245): applies Core migrations 0056 and 0057 *before* the code serves script jobs (without 0057 Core refuses every script job as
   suspended), and adds the role modules below. `exec_approval_enforcement` stays off: a System run is decided exactly as before.
2. **Roles** (Administration > Roles > RMM): `RMM scripts` level 2 runs System and Restricted scripts, level 3 also Current User and free-form scripts;
   **RMM final approval** makes a role a final approver without making it administrator; **RMM execution control** level 1 reads the execution audit, level 2
   also suspends and resumes. Administrators hold all of it. The audit may be read by a module-only login (Core scopes it to its departments); approving and
   suspending are never for a module-only login.
3. **Automation**: decide whether automation runs Restricted, or as an administrator identity with "administrator may approve his own request".
4. **Switch** (Endpoints > Automation > Execution control > Execution policy): empty the approval queue, then turn on "Enforce the approval chain for System
   scripts". A technician's System run then needs a second technician and a final approval; an administrator's needs one other final approver. Turning it off
   is immediate and audited.

## Where the edition runs scripts, and how each is gated

| Path | Gate |
|---|---|
| Library run, schedule, ad hoc and saved-script run on an agent device | Core (`ScriptActions`, `TechnicianActions::submitJob`): abilities, context capability, chain, suspension, audit. The forms pass `execution_context` and `user_session`. |
| Tactical RMM script run (`agent/post/rmm_script_run.php`) and device command (`agent/post/rmm_action.php`), automation `run_script` | `rivetRmmExecLegacyGate()` (includes/rmm_exec_ui.php): an instance, department or site suspension stops it; while the chain is enforced it is refused (a Tactical run cannot follow it); the decision is written to the execution audit. With the switch off and nothing suspended it behaves as before. Tactical cannot run Restricted or Current User, so those are never offered there. |
| `EndpointBridge::savedPowerShellScript()` | Read only by Core inside `submitJob()`; `tests/exec_hardening_rc80.php` fails if another caller appears. |

Known limit: a Tactical-managed asset has no RivetIT agent device, so a *group* or *device* suspension does not reach it (instance, department and site do).

## Pages and labels

* Execution control (`agent/rmm_exec_control.php`): suspensions list, suspend and resume with a required reason, the policy and the switch with its warning.
* Execution audit (`agent/rmm_exec_audit.php`): read-only, filters event, context, result, device, department, requester, approver, job, dates.
* Job state `refused` (the agent executed nothing) and reason `context_mismatch` (the result is not trusted) are labelled on the device Jobs card and the
  failures list, together with the requested and actual context.

## Audit trail wiring

`includes/rmm_bootstrap.php` passes `audit_service` (`\ITFlow\Audit\AuditService::coreService()`: request facts plus the event bus). The rows are sealed into the
hash chain the next time the chain is extended. `cron/cron.php` raises the audit-pruning horizon with `withAuditFloor(execAuditRetentionDays())`.

## Tests

`RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=<x>_scratch RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/exec_hardening_rc80.php` on a fully migrated scratch database.
