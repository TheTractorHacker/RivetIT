# Endpoint agent: from enrollment to check-ins and jobs

How a computer becomes a managed device, what it tells RivetIT, how work reaches it and how it is switched off. For administrators and technicians.

## In one minute

The endpoint agent is a small program on a Windows or Linux computer. An administrator makes an enrollment token for one department, the installer uses it once, and from then on the agent holds its own credential. The agent calls RivetIT, never the other way round: it reports hardware, software and health at a fixed interval and asks "is there work for me?".

A device is only trusted after it is linked to an asset, either automatically (one clear match) or by a person who approves it. Scripts and other jobs reach the agent as signed instructions that expire if the computer does not pick them up. A lost or retired computer is cut off by revoking its credential.

The whole feature is off until an administrator switches the RMM module on.

## How it works

![A flow chart: an enrollment token is checked, the device is linked or waits for approval, then it checks in on a timer, gets signed checks and update offers, and runs signed jobs that a technician queued after permission and approval checks](diagrams/endpoint-agent-lifecycle.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 1 | admin/post/settings_endpoint_agent.php (token form, 24 hours and 1 use by default); agent/post/rmm_installer.php; rivet-core src/Rmm/Enrollment |
| 2, 3, 4 | api/v1/rmm_gate.php; api/v1/agent_enroll.php; rivet-core src/Rmm/Http/DeviceApi.php, functions enroll and requireTls; EnrollmentService, checkRate, authenticateToken and enroll; RmmProtocol constants ENROLL_RATE_* |
| 5 | EnrollmentService, placeDevice (inserts the device row with token_hash in state pending_approval or linked); RmmProtocol::DEVICE_TOKEN_VALID_DAYS; src/Rmm/Device/DeviceRepository.php, authenticate |
| 6, 7, 8 | EnrollmentService, matchAsset (reasons such as no_match, ambiguous, hostname_only, scope_mismatch), placeDevice, resolvePending; setting unmatched_policy in src/Rmm/Settings/RmmSettings.php; JobService, offer (nothing is offered unless link_state is linked) |
| 9, 10, 11, 12 | src/Rmm/Http/DeviceApi.php, function checkin; src/Rmm/Checkin/CheckinService.php, function handle; api/v1/includes/api_ratelimit.php and includes/redis_guards.php (the per-device limit is a Redis counter); RmmProtocol::RATE_CHECKIN |
| 13, 14 | src/Rmm/Technician/TechnicianActions.php, submitJob; src/Rmm/Exec/ApprovalChain.php; src/Core/Adapter/Endpoint/EndpointAccessPolicy.php; includes/rmm_bootstrap.php |
| 15 | src/Rmm/Job/JobService.php (create, offer, signing); setting job_expiry_s |
| 16, 17, 18 | DeviceApi, function jobs; JobService, report handling and redaction; docs/rmm/PROTOCOL.md in rivet-core, section 3.3 |
| 19 | src/Rmm/Device/DeviceService.php (revoke, retire, rotate, allowReenroll); src/Rmm/Technician/TechnicianActions.php; DeviceRepository, authenticate and CheckinService (401 revoked) |

Code paths are from rivet-core v1.0.0-rc.82.

</details>

### The same flow as text

1. **You:** Make an installer or enrollment token for one department (shown once) → go to step 2.
2. **Agent:** Installer runs on the PC and sends the token to RivetIT over https → go to step 3.
3. **RivetIT:** Module on, https used, token valid and not used up, device limit not reached, not too many tries from this address? (security check) → no: go to step 4; yes: go to step 5.
4. **RivetIT:** Refused with an error code (invalid, revoked, expired or used-up token, too many tries, https required, device limit); nothing is created
5. **Database:** Device record and 64-character credential created at once; only a hash is kept (365 days) (stored data) → go to step 6.
6. **RivetIT:** Exactly one asset matches by serial or MAC, in this department, not owned by another device? Or nothing matched and auto-create is on? → yes: linked: go to step 9; no or unclear: go to step 7.
7. **You:** Device is pending approval: it checks in but gets no jobs until an administrator approves (link or create asset) or rejects → approved: go to step 9; rejected: go to step 8.
8. **RivetIT:** Rejected: the credential is revoked
9. **Agent:** Every check-in interval (default 5 min): send inventory, metrics, check results → go to step 10.
10. **RivetIT:** Credential valid, not revoked or expired, module on, under 40 check-ins per minute (Redis only)? (security check) → yes: go to step 12; no: go to step 11.
11. **RivetIT:** Refused: 401 revoked, invalid or expired, 403 module off, or 429; the agent must enroll again if revoked or expired
12. **RivetIT:** Store the data, raise alerts, reply with signed checks, next interval and any update offer → go to step 13.
13. **RivetIT:** Technician queues a job: role level, suspension and approvals all allow it? (security check) → no: go to step 14; yes: go to step 15.
14. **RivetIT:** Job refused or waits for a second person
15. **Database:** Job queued and signed; offered only to a linked device; dropped if not started in time (default 1 hour) (stored data) → go to step 16.
16. **Agent:** Fetches its own jobs; checks signature, expiry and that the job is for this device (security check) → yes: go to step 18; no: go to step 17.
17. **Agent:** Job refused; the agent executes nothing and reports refused
18. **Agent:** Runs the job and reports; RivetIT hides secrets and caps the output → go to step 9.
19. **You:** Administrator revokes or retires a device: queued jobs are cancelled, its next check-in is refused as revoked

## Details

### Before you start

- An administrator turns on **Turn on the endpoint agent service** (off by default) and sets an https **Service URL**. While the module is off, the device endpoints normally answer `503 module_disabled` (with a one-hour retry delay) from a gate that runs before RivetIT loads its configuration. If the gate's state file (backups/rmm-state/rmm_state.json) is missing, stale or unreadable, the application answers `403 forbidden` instead. Enrolled agents keep their credential and back off to about one attempt an hour. See [Service URL and the master switch](../reference/08-endpoints-and-rmm-a.md#service-url-and-the-master-switch).
- Agent traffic must come over https. A plain-http request is refused with `426 tls_required`. RivetIT treats a request as https when the connection is https, the port is 443, or a private or loopback proxy sends `X-Forwarded-Proto: https`. A proxy on a public address is not trusted, so its requests are refused with 426 even if the outside connection is https. The constant `EA_ALLOW_INSECURE_HTTP` in config.php switches the check off (for tests only).
- Web application firewalls may flag agent traffic, because job text looks like commands. The advice for Cloudflare and ModSecurity is in docs/ENDPOINT_AGENT.md (section on WAFs).

### Enrollment

| Fact | Value |
|---|---|
| Token | Tied to one department (optionally a location) and one ring. Shown once; only a hash is stored. |
| Token life | The token form defaults to 24 hours and 1 use. The department installer card defaults to 72 hours and 25 uses. The Add device page has a **Machines it may enroll** number field that defaults to 1 with 24 hours; the installer dialog's **I am installing on several PCs** switch sets 25. The ceiling is **Longest enrollment token life**, default 72 hours, up to 720. A token can be used 1 to 5000 times. |
| Failed tries | Per address, 10 failures or 60 attempts in 600 seconds, then `429` with a 600-second retry delay. This limit is kept in the database and always applies, with or without Redis. |
| Refusals | Each refusal has its own code: `426` https required, `403` module off or used-up token or `device_limit`, `401` invalid, revoked or expired token, `429` too many tries, `409` conflict. An unknown or wrong token gets one uniform message. A token use is counted even if the device then waits for approval. |
| Matching | By serial number and MAC address (placeholder serials such as "default string" are ignored). A device links automatically only when exactly one asset matches, that asset belongs to the token's department and no other live device already owns it. A hostname alone never links a device. |
| No match | The **A device that matches no asset** setting (wait for an administrator, the default, or create a new asset automatically) applies only when nothing at all matched (no serial, MAC or hostname hit). Every unclear case (several assets, hostname only, another department, an asset that already has a device, a reinstall of a known machine, an identity from another department) waits for approval whatever the setting. |
| Pending device | The device record and credential are created at enrollment, before any approval. A pending device can check in and report, but is offered no jobs until an administrator approves it (links or creates an asset). Rejecting it revokes its credential. |
| Installation limit | A new device over the installation's device limit is refused with `device_limit`. A re-enrollment is not counted against the limit. |

Approve or reject on the [Device approvals](../51-endpoint-agent-installing-and-fleet.md#approve-or-reject-a-new-device) list. Tokens and installers are covered in [Add device](../51-endpoint-agent-installing-and-fleet.md#add-device) and in the reference for [enrollment tokens](../reference/08-endpoints-and-rmm-a.md#enrollment-tokens-and-how-unknown-machines-are-handled).

### What the device credential is

A 64-character random credential, valid 365 days. RivetIT stores only its hash. It stops working when an administrator rotates, revokes or retires the device, or when the device enrolls again. After a revoke or retire the next check-in gets `401 revoked`. After a rotate it gets `401 invalid_token`. After 365 days it gets `401 expired` and the agent must enroll again. Rotating the instance signing key makes every agent reject new jobs until each device is enrolled again; update manifests are signed with the same key. The device id always comes from the credential, never from the request, so one device cannot read or report another device's jobs.

### Check-in

- Default interval 300 seconds (allowed 60 to 3600); a policy can set another interval for a group. A device that has been silent for more than 900 seconds shows **Offline**, and after more than 7 days **Stale**. See [timings](../reference/08-endpoints-and-rmm-a.md#check-in-collect-offline-and-stale-timings).
- Each check-in has a number, so a repeated delivery is not counted twice. Limit: 40 check-ins per minute per device, counted in Redis; without Redis this limit is not applied. The jobs (120 per minute), update (60 per minute) and download (10 per hour) limits work the same way. The body is capped at 1 MiB.
- Under heavy load RivetIT lengthens the interval, and at the highest load level answers `503` with a delay.
- A reading outside a believable range (a CPU above 100 percent) is treated as missing, never stored as zero.
- The reply carries the signed list of checks to run, the next interval, how many jobs wait and any update offer. See [Agent updates and rollout](16-agent-updates-and-rollout.md). In this beta no screen changes a device's ring; the ring is set at enrollment. A device that reported a failed update shows it on the Devices table, where **Clear failed updates** forgets it, and the asset page has an **Agent update** line with a **Push now** button (see that page for the exact rules).

### Jobs

- Queued by a technician, a schedule, a patch or software run, or automation. A device is only offered job types it announced it can run.
- Every job is signed with the instance key. The agent receives at most 5 at a time and refuses a job whose signature, expiry or device binding is wrong, or whose execution context it cannot provide. A refusal is reported as `refused`; the agent executed nothing.
- **Job expires if not started (s)** defaults to 3600 seconds. A job the agent never picked up then shows **expired**. A risky job (every reboot, and any job flagged destructive) is offered once only. Harmless jobs may be offered again, up to **Attempts (harmless jobs)**, default 3, but only if the agent has not started the job within 120 seconds (default) of the last offer. A job that reported running is never offered again; past its deadline it becomes timed out. A job for a context the device did not announce (Restricted or Current user) is refused at queue time with `context_unsupported`, and a Current user job cannot carry secret parameters. See [Job timing and attempts](../reference/08-endpoints-and-rmm-a.md#job-timing-and-attempts).
- Execution contexts: **System** (the default), **Restricted** (a fixed non-administrator account the agent creates) and **Current user**. For a job that is not System the agent must report the context it really ran in; a different or missing answer stores the job as failed with reason `context_mismatch`.
- Output is cleaned of anything shaped like a secret and cut to **Job output limit (bytes)** (default 65536).

### Who must approve

- Permission levels: level 2 of **RMM scripts** runs saved scripts (it also covers reboot, patch approve, scan and dry run, software catalog edits and viewing change records). Level 3 also runs free-form scripts, patch installs and software deployments. Administrators hold all of it. All of it also needs the RMM module permission at level 1 or more and a login that is not module-only. A script in the Current user context needs level 3; System and Restricted need level 2.
- Approving a run (the second person) is for administrators only, unless an administrator ticks **Technicians with RMM scripts level 3 may approve runs** (off by default). Creating tokens and installers, and approving, rejecting, revoking, retiring or rotating devices, are administrator-only.
- A run needs a second person when the script is marked "requires approval" or reaches more devices than **Approval needed above (devices)** (default 0, which means never). Nobody approves their own request. A request lapses after 48 hours by default. See [Approvals and bulk limits](../reference/08-endpoints-and-rmm-b.md#approvals-and-bulk-limits).
- The optional approval chain for System scripts (a second person, then a final approver) and the emergency suspension of script execution are described in [Approval chain and suspension](../reference/08-endpoints-and-rmm-b.md#approval-chain-and-suspension). The chain switch is off after an update; nothing changes until an administrator turns it on.

### Undo and what can go wrong

- **Revoke or retire** a device on its page (administrators only); queued jobs are cancelled and the next check-in gets `401 revoked`. A revoked or retired device cannot enroll again until an administrator allows it.
- **Switching the module off** loses nothing; switching it on resumes.
- A device stuck on "pending approval" is waiting for a person, not broken.
- A device whose clock is far wrong may be refused at check-in because its time stamp is too far in the future (the limit is 900 seconds).
- Windows patch installation: docs/ENDPOINT_AGENT.md states that the Windows install path has never been run on a real machine (the Windows scan has, read only). The Settings page repeats this. Treat the first install as a test: dry run first, then one machine in the pilot ring. The same applies to Windows software installs and to the MSI installer.

## Related guides

- [Installing the agent and the Agent Fleet](../51-endpoint-agent-installing-and-fleet.md)
- [Policies, scripts, schedules and checks](../52-rmm-policies-scripts-schedules-and-checks.md)
- [Patching, software, logs and hypervisors](../53-patching-software-logs-and-hypervisors.md)
- [Administration: Endpoint agent](../56-administration-endpoint-agent.md)
- [Agent updates and rollout](16-agent-updates-and-rollout.md)
- [Scheduled jobs](12-scheduled-jobs.md)
