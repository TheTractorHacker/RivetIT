<?php

/*
 * RMM module bootstrap: builds RivetCore\Rmm\RmmModule from RivetIT's adapters (src/Core/Adapter/Endpoint).
 *
 * The endpoint agent's PHP lives in the rivet/rivet-core package since RivetCore 1.0.0-rc.4; this file is the only place RivetIT wires it.
 * Everything here is lazy: nothing touches the database until a function that needs the module is called, and a request that only asks
 * "is the module on" (the menus, the cron block) is answered from the module's state file when there is a valid one.
 *
 * Constants an install may define in config.php (all optional): EA_ALLOW_INSECURE_HTTP (loopback test servers only), EA_BINARY_DIR, EA_TRANSFER_DIR
 * (where file transfers are stored; default backups/endpoint-transfer, inside the denied backups/ area), EA_BINARY_MAX_BYTES, EA_ALLOW_NON_WINDOWS (the agent's Linux test build in the integration harness), RMM_STATE_DIR (see EndpointModuleState).
 */

require_once __DIR__ . '/event_bus.php';   // rivetCoreDb(), rivetWebhookUrlPolicy()
require_once __DIR__ . '/rmm_longpoll_guard.php';   // rivetRmmRawAuthorization()
require_once __DIR__ . '/rmm_instant.php';   // instant "Run now": rivetRmmInstantDir()

use ITFlow\Core\Adapter\Endpoint\EndpointAccessPolicy;
use ITFlow\Core\Adapter\Endpoint\EndpointAssets;
use ITFlow\Core\Adapter\Endpoint\EndpointAudit;
use ITFlow\Core\Adapter\Endpoint\EndpointBridge;
use ITFlow\Core\Adapter\Endpoint\EndpointEscalation;
use ITFlow\Core\Adapter\Endpoint\EndpointEvents;
use ITFlow\Core\Adapter\Endpoint\EndpointMetricSink;
use ITFlow\Core\Adapter\Endpoint\EndpointModuleState;
use ITFlow\Core\Adapter\Endpoint\EndpointSecretBox;
use ITFlow\Core\Adapter\Endpoint\EndpointTenancy;
use RivetCore\Rmm\Authz\RmmPrincipal;
use RivetCore\Rmm\Metrics\CompositeMetricSink;
use RivetCore\Rmm\Metrics\ExternalMetricReader;
use RivetCore\Rmm\Metrics\ExternalMetricSink;
use RivetCore\Rmm\Metrics\VictoriaMetricsStore;
use RivetCore\Rmm\Http\RmmRequest;
use RivetCore\Rmm\RmmModule;
use RivetCore\Rmm\RmmStateFile;

/** Directory of the module's zero-database state file, or null when the fast path is switched off. */
function rivetRmmStateDir(): ?string
{
    return EndpointModuleState::directory();
}

/**
 * The module for this request's database connection (built once per connection).
 *
 * @param \mysqli|null $mysqli defaults to the global connection
 */
function rivetRmmModule($mysqli = null): RmmModule
{
    static $built = [];
    $mysqli ??= $GLOBALS['mysqli'] ?? null;
    if (!$mysqli instanceof \mysqli) {
        throw new \RuntimeException('The RMM module needs the database connection.');
    }
    $key = spl_object_id($mysqli);
    if (isset($built[$key]) && $built[$key][0] === $mysqli) {
        return $built[$key][1];
    }
    $root = dirname(__DIR__);
    $db = rivetCoreDb($mysqli);
    $options = [
        'binary_dir' => defined('EA_BINARY_DIR') ? (string) EA_BINARY_DIR : $root . '/backups/endpoint-agent',
        'allow_insecure_http' => defined('EA_ALLOW_INSECURE_HTTP') && EA_ALLOW_INSECURE_HTTP === true,
        // Linux devices may enroll: the administrator's switch (Administration > Endpoint agent > Overview, on by default); the config.php constant stays as an override that forces it on.
        'allow_linux' => (defined('EA_ALLOW_NON_WINDOWS') && EA_ALLOW_NON_WINDOWS === true) || \ITFlow\Platform\PlatformSettings::bool($mysqli, 'rmm_allow_linux'),
        'host_fallback' => (string) ($GLOBALS['config_base_url'] ?? ''),
        'client_label' => 'department',
        // Instant "Run now": only when root set the service up for this folder (docs/INSTANT_RUN.md); the `instant_jobs` switch is separate and off by default.
        'instant_dir' => rivetRmmInstantDir($root),
        // RivetCore 1.0.0-rc.10 (RMM Phase 3): who delivers escalation notices (in-app and email to people, a ticket for a critical alert). Housekeeping, run by cron,
        // calls it; without it a due step would stay due and never be recorded as sent.
        'escalation' => new EndpointEscalation($mysqli),
    ];
    // RivetCore 1.0.0-rc.80: the rmm.exec.* audit rows (requests, approvals, refusals, suspensions, outcomes) go through the edition's audit writer so they carry the
    // request facts and fan out to the event bus; it writes to the module's own database (the execution audit reader and the outcome reconciliation read audit_events there).
    if (class_exists(\RivetCore\Audit\AuditService::class)) {
        $options['audit_service'] = \ITFlow\Audit\AuditService::coreService($mysqli);
    }
    // RivetCore 1.0.0-rc.44 customizable frameworks: the selected profile's retention minimums. Lazy and tolerant: no profile selected, or the compliance tables
    // not installed yet, means no minimum (RetentionFloors treats a failed read as "none"); it adds nothing until an administrator selects a framework.
    // profilesReady() first: on a database that has not run Core migration 0046 the store read throws (table compliance_profile_selection missing)
    // and every check-in logged "compliance retention floors unavailable" (cron.php already guards the same way).
    if (class_exists(\RivetCore\Compliance\Profile\FrameworkProfileStore::class) && \ITFlow\Compliance\ComplianceService::profilesReady($mysqli)) {
        $options['retention_floors'] = \RivetCore\Compliance\Profile\RetentionFloors::fromStore(\ITFlow\Compliance\ComplianceService::profiles($mysqli));
    }
    if (defined('EA_BINARY_MAX_BYTES')) {
        $options['max_upload_bytes'] = (int) EA_BINARY_MAX_BYTES;
    }
    // RivetCore 1.0.0-rc.11 (RMM Phase 6): file transfers are stored here (a folder private to the web user, outside the web root: backups/ is denied by every web server
    // template). Without a folder transfers answer 409 not_configured. The folder is created on first use (mode 0700) when it does not exist.
    $options['transfer_dir'] = defined('EA_TRANSFER_DIR') ? (string) EA_TRANSFER_DIR : $root . '/backups/endpoint-transfer';
    // RivetCore 1.0.0-rc.11 (scale S8): when Redis answers, the per-client token buckets (off unless a limit is set) and the read-path cache (fleet counters, the capacity panel, the
    // active releases) live in Redis, shared by every web worker and by the cron; both fail open when Redis goes away. Without Redis Core uses its own tables. The decision is made
    // per process from one connection attempt that the rate limiter makes anyway (EndpointRedisProvider loads redis_functions.php itself, so a CLI process agrees with the web).
    $provider = new \ITFlow\Core\Adapter\Endpoint\EndpointRedisProvider();
    if ($provider->client() !== null) {
        $options['redis'] = $provider;
        $options['cache'] = new \RivetCore\Mcp\RedisMetadataCache($provider, 'rivetit:rmm_cache:');
    }
    // RivetCore 1.0.0-rc.86 (Security module, every switch off by default): the sealed-secret envelope over the settings key ring (only with a usable key file, else
    // integrations and Wazuh answer 501 and ClamAV is unaffected) and the approval role resolver (super admin = administrator, manager = RMM scripts level 3 while its switch is on).
    if (\ITFlow\Core\Adapter\Security\SecurityEnvelope::available()) {
        $options['security_envelope'] = new \ITFlow\Core\Adapter\Security\SecurityEnvelope();
    }
    $options['security_roles'] = new \ITFlow\Core\Adapter\Security\SecurityRoles($db);
    // One company, one Wazuh: an agent is linked to the computer with the same host name.
    $options['wazuh_auto_match_by_name'] = true;
    $metrics = new EndpointMetricSink($mysqli);
    $sink = $metrics;
    $ext = rivetRmmExternalStoreConfig($mysqli);
    if ($ext !== null) {
        try {
            // Scale S4, OFF by default: history also goes to a time-series database, through a bounded buffer that never blocks a check-in; reads of history prefer the store and fall
            // back to RivetIT's own metric tables. The store's URLs are vetted by the same UrlPolicy as webhooks (public addresses, https, no redirects, the connection pinned).
            $store = new VictoriaMetricsStore($ext['write_url'], rivetWebhookUrlPolicy($mysqli), null, $ext['read_url'] !== '' ? $ext['read_url'] : null, $ext['token'] !== '' ? $ext['token'] : null, null, 10, rivetRmmExtStoreAllowHttp());
            $sink = new CompositeMetricSink([[$metrics, true], [new ExternalMetricSink($db, new \RivetCore\Support\SystemClock(), $store), false]]);
            $options['metric_reader'] = new ExternalMetricReader($store, $metrics);
        } catch (\Throwable $e) {
            error_log('RMM external metric store not used: ' . get_class($e));
            $sink = $metrics;
        }
    }
    $module = new RmmModule(
        $db,
        new \RivetCore\Support\SystemClock(),
        new EndpointTenancy($db),
        new EndpointAssets($db),
        new EndpointBridge($db, $mysqli),
        new EndpointSecretBox(),
        new EndpointAudit(),
        $sink,   // sink; $metrics is also the reader (RmmMetricReaderInterface): the network bar reads the 24 hour peak from here (or from the external store, option metric_reader)
        new EndpointModuleState(),
        $options,
        null,
        (static function () use ($db): EndpointAccessPolicy {
            EndpointAccessPolicy::resetRequestCache();   // building the module starts a request's worth of work: never reuse a user row from before

            return new EndpointAccessPolicy($db);
        })(),
        rivetWebhookUrlPolicy($mysqli),
        new EndpointEvents($mysqli),   // RivetCore 1.0.0-rc.9: rmm.* events onto the event bus (webhooks, event rules)
    );
    $built[$key] = [$mysqli, $module];

    return $module;
}

/**
 * Plain http to the external metric store is for the automated tests only: it needs BOTH the install constant that already exists for loopback test servers
 * (EA_ALLOW_INSECURE_HTTP, set by the scratch config.php and never in production) AND the webhook policy's private-address switch in the environment
 * (RIVETIT_WEBHOOK_ALLOW_PRIVATE=1). Nothing else enables it; a production install has neither, so the store is https only.
 */
function rivetRmmExtStoreAllowHttp(): bool
{
    return defined('EA_ALLOW_INSECURE_HTTP') && EA_ALLOW_INSECURE_HTTP === true && getenv('RIVETIT_WEBHOOK_ALLOW_PRIVATE') === '1';
}

/**
 * The external metric store's settings (RMM scale S4), or null while it is off, unconfigured or unreadable. Read from the settings row the request already loaded
 * (includes/load_global_settings.php), or with one query when nothing loaded it (cron, tests). The values are encrypted with encryptSetting(); a value that cannot be
 * decrypted counts as not configured.
 *
 * @return array{write_url:string,read_url:string,token:string}|null
 */
function rivetRmmExternalStoreConfig($mysqli = null): ?array
{
    $raw = $GLOBALS['config_rmm_extstore_raw'] ?? false;
    $on = $GLOBALS['config_rmm_extstore_enabled'] ?? null;
    $state = RmmStateFile::read(rivetRmmStateDir());
    if ($state !== null && !$state['enabled']) {
        return null;   // the module is off: nothing is ingested, so no store is wired and no statement is spent finding out
    }
    if ($on === null || ($on === 1 && !is_array($raw))) {
        $raw = null;
        $mysqli ??= $GLOBALS['mysqli'] ?? null;
        if ($mysqli instanceof \mysqli) {
            try {
                $res = mysqli_query($mysqli, 'SELECT config_rmm_extstore_enabled AS e, config_rmm_extstore_write_url AS w, config_rmm_extstore_read_url AS r, config_rmm_extstore_token AS t FROM settings WHERE company_id = 1');
                $row = $res ? mysqli_fetch_assoc($res) : null;
                if ($row && (int) $row['e'] === 1) {
                    $raw = ['write_url' => (string) $row['w'], 'read_url' => (string) $row['r'], 'token' => (string) $row['t']];
                }
            } catch (\Throwable) {
                $raw = null;   // the column is not there yet (new code, old schema)
            }
        }
    } elseif ($on !== 1) {
        return null;
    }
    if (!is_array($raw)) {
        return null;
    }
    $write = trim(decryptSetting($raw['write_url']));
    if ($write === '') {
        return null;
    }

    return ['write_url' => $write, 'read_url' => trim(decryptSetting($raw['read_url'])), 'token' => decryptSetting($raw['token'])];
}

/**
 * Drop the module's remembered access answers (RivetCore 1.0.0-rc.6: RmmAuthorizer memoizes policy and client-scope answers for the life of the
 * object). The module is built once per request, so a page never needs this; call it after changing a role, a role permission or a user's client
 * scope inside the same request (or in a long-lived process such as a test or a worker) when something later must see the change.
 */
function rivetRmmForgetAccess(?int $userId = null, $mysqli = null): void
{
    rivetRmmModule($mysqli)->authorizer()->forget($userId);
}

/**
 * Is the module on? Answered from the state file when it holds a valid verdict (no database), from the settings row otherwise.
 * A missing or damaged file is "unknown", never "off".
 */
function rivetRmmEnabled($mysqli = null): bool
{
    $state = RmmStateFile::read(rivetRmmStateDir());
    if ($state !== null) {
        return $state['enabled'];
    }
    try {
        return rivetRmmModule($mysqli)->enabled();
    } catch (\Throwable) {
        return false;
    }
}

/**
 * Is a sub-switch (`policies`, `scripts`, `alerting`, `inventory_software`, ...) on? True only while the module itself is on. Answered from the module's state
 * file when it holds a valid verdict, so a page, a menu or the cron block asks the database NOTHING while the module is off; a missing or damaged file falls
 * back to the settings row (a missing file is "unknown", never "off").
 */
function rivetRmmFeatureOn(string $feature, $mysqli = null): bool
{
    $state = RmmStateFile::read(rivetRmmStateDir());
    if ($state !== null) {
        return $state['enabled'] && !empty($state['features'][$feature]);
    }
    try {
        return rivetRmmModule($mysqli)->featureOn($feature);
    } catch (\Throwable) {
        return false;
    }
}

/**
 * The Endpoints menu entries of RMM Phase 2 and 3 (RivetCore 1.0.0-rc.10), each shown only while the module AND its sub-switch are on. Answered from the
 * state file: no database query, and no module is built, while anything is off. The caller has already checked the RMM module grant. With a user id the Logs entries
 * (the only ones that need an ability beyond viewing) are left out for a user who lacks it; that check builds the module, and only while the `logs` switch is on.
 *
 * @return list<array{href:string,label:string,icon:string,pages:list<string>,group:string}>
 */
function rivetRmmAutoNav(?int $userId = null): array
{
    $all = [
        ['policies', '/agent/rmm_policies.php', 'Policies', 'fa-sliders-h', ['rmm_policies.php'], 'automation'],
        // one Scripts entry: the library tab, and the legacy list's tab (rmm_scripts.php, "Synced from <provider>") live under it
        ['scripts', '/agent/rmm_script_library.php', 'Scripts', 'fa-file-code', ['rmm_script_library.php', 'rmm_scripts.php'], 'automation'],
        // RivetCore 1.0.0-rc.13: the starter pack (administrators; the entry is left out for anyone else when the caller names the user, and the page checks again)
        ['scripts', '/agent/rmm_starter_pack.php', 'Starter pack', 'fa-box-open', ['rmm_starter_pack.php'], 'automation'],
        ['scripts', '/agent/rmm_schedules.php', 'Schedules', 'fa-clock', ['rmm_schedules.php'], 'automation'],
        ['scripts', '/agent/rmm_approvals.php', 'Approvals', 'fa-user-check', ['rmm_approvals.php'], 'automation'],
        // RivetCore 1.0.0-rc.80: the emergency suspension and the execution policy (everyone who views devices sees the suspensions), and the execution audit (rmm.audit.read)
        ['scripts', '/agent/rmm_exec_control.php', 'Execution control', 'fa-shield-alt', ['rmm_exec_control.php'], 'automation'],
        ['scripts', '/agent/rmm_exec_audit.php', 'Execution audit', 'fa-clipboard-list', ['rmm_exec_audit.php'], 'automation'],
        ['scripts', '/agent/rmm_fields.php', 'Custom fields', 'fa-tags', ['rmm_fields.php'], 'automation'],
        ['alerting', '/agent/rmm_agent_alerts.php', 'Agent alerts', 'fa-bell', ['rmm_agent_alerts.php'], 'alerting'],
        ['alerting', '/agent/rmm_maintenance.php', 'Maintenance windows', 'fa-wrench', ['rmm_maintenance.php'], 'alerting'],
        ['alerting', '/agent/rmm_escalations.php', 'Escalation policies', 'fa-level-up-alt', ['rmm_escalations.php'], 'alerting'],
        // RMM Phase 8 (RivetCore 1.0.0-rc.11), sub-switch `logs` (off by default): the search needs the ability that reads job output, the rules the alert-management ability.
        ['logs', '/agent/rmm_logs.php', 'Logs', 'fa-scroll', ['rmm_logs.php'], 'logs'],
        ['logs', '/agent/rmm_log_rules.php', 'Log rules', 'fa-bullhorn', ['rmm_log_rules.php'], 'logs'],
        // RMM Phase 4 (RivetCore 1.0.0-rc.20), sub-switch `patching` (off by default): compliance and update approval need the patch-view ability (any RMM viewer), the policies page shows to
        // viewers read-only and lets whoever has rmm.patch.manage change them; the page and every handler check again.
        ['patching', '/agent/rmm_patches.php', 'Patch compliance', 'fa-shield-alt', ['rmm_patches.php'], 'patching'],
        ['patching', '/agent/rmm_patch_updates.php', 'Patch approvals', 'fa-check-double', ['rmm_patch_updates.php'], 'patching'],
        ['patching', '/agent/rmm_linux_fleet.php', 'Linux fleet', 'fa-server', ['rmm_linux_fleet.php'], 'patching'],
        ['patching', '/agent/rmm_patch_policies.php', 'Patch policies', 'fa-calendar-check', ['rmm_patch_policies.php'], 'patching'],
        // RMM Phase 5 (RivetCore 1.0.0-rc.21), sub-switch `software_deploy` (off by default): the catalog, the assignments and the deployed-versus-expected report need the software-view
        // ability (any RMM viewer sees them read-only; the buttons need rmm.software.manage / deploy). The pages and every handler check again.
        ['software_deploy', '/agent/rmm_software.php', 'Software catalog', 'fa-box-open', ['rmm_software.php'], 'software'],
        ['software_deploy', '/agent/rmm_software_assignments.php', 'Software assignments', 'fa-boxes', ['rmm_software_assignments.php'], 'software'],
        ['software_deploy', '/agent/rmm_software_report.php', 'Software report', 'fa-clipboard-check', ['rmm_software_report.php'], 'software'],
        // RivetCore 1.0.0-rc.29, sub-switch `hypervisor` (off by default): Proxmox VE and Hyper-V hosts. Needs the hypervisor-view ability on top of
        // the ordinary device-view every entry here already needs; the page and every handler check again.
        ['hypervisor', '/agent/rmm_hypervisors.php', 'Hypervisors', 'fa-server', ['rmm_hypervisors.php'], 'hypervisor'],
    ];
    $abilities = ['/agent/rmm_logs.php' => \RivetCore\Rmm\Authz\RmmAbility::JOB_RUN_SAVED, '/agent/rmm_log_rules.php' => \RivetCore\Rmm\Authz\RmmAbility::ALERT_MANAGE,
        '/agent/rmm_starter_pack.php' => \RivetCore\Rmm\Authz\RmmAbility::ADMIN,
        '/agent/rmm_exec_audit.php' => \RivetCore\Rmm\Authz\RmmAbility::AUDIT_READ,
        '/agent/rmm_patches.php' => \RivetCore\Rmm\Authz\RmmAbility::PATCH_VIEW, '/agent/rmm_patch_updates.php' => \RivetCore\Rmm\Authz\RmmAbility::PATCH_VIEW, '/agent/rmm_patch_policies.php' => \RivetCore\Rmm\Authz\RmmAbility::PATCH_VIEW,
        '/agent/rmm_linux_fleet.php' => \RivetCore\Rmm\Authz\RmmAbility::PATCH_VIEW,
        '/agent/rmm_software.php' => \RivetCore\Rmm\Authz\RmmAbility::SOFTWARE_VIEW, '/agent/rmm_software_assignments.php' => \RivetCore\Rmm\Authz\RmmAbility::SOFTWARE_VIEW, '/agent/rmm_software_report.php' => \RivetCore\Rmm\Authz\RmmAbility::SOFTWARE_VIEW,
        '/agent/rmm_hypervisors.php' => \RivetCore\Rmm\Authz\RmmAbility::HYPERVISOR_VIEW];
    $out = [];
    foreach ($all as [$feature, $href, $label, $icon, $pages, $group]) {
        if (rivetRmmFeatureOn($feature)) {
            // an entry that needs an ability is drawn only for a user who has it (when the caller names the user); the page and the handler check again
            if ($userId !== null && isset($abilities[$href])) {
                $authz = rivetRmmModule()->authorizer();
                if (!$authz->allowed($userId, \RivetCore\Rmm\Authz\RmmAbility::DEVICE_VIEW, 0) || !$authz->allowed($userId, $abilities[$href], 0)) {
                    continue;
                }
            }
            $out[] = ['href' => $href, 'label' => $label, 'icon' => $icon, 'pages' => $pages, 'group' => $group];
        }
    }

    return $out;
}

/**
 * Make the state file agree with the database (after the updater, a restore, or the switch changed outside the module). Safe to call anywhere;
 * never throws. Returns false when there is no usable state directory.
 */
function rivetRmmSyncState($mysqli = null): bool
{
    try {
        return rivetRmmModule($mysqli)->syncState();
    } catch (\Throwable $e) {
        error_log('RMM state sync skipped: ' . $e->getMessage());

        return false;
    }
}

/** The RMM job handlers (queued ingest) on a job worker. Does nothing, and loads nothing, while the state file says the module is off. */
function rivetRmmRegisterHandlers(\RivetCore\Jobs\JobWorker $worker, $mysqli): void
{
    if (!RmmStateFile::enabled(rivetRmmStateDir())) {
        return;
    }
    try {
        rivetRmmModule($mysqli)->registerHandlers($worker);
    } catch (\Throwable $e) {
        error_log('RMM job handlers not registered: ' . $e->getMessage());
    }
}

/**
 * Housekeeping from cron/cron.php. Skipped entirely, with no module load, while the state file says the module is off; a file that disagrees
 * with the settings row (a restore, a manual edit) is corrected first, so the file never stays wrong for longer than one cron tick.
 *
 * @return array<string,int>
 */
function rivetRmmHousekeeping($mysqli): array
{
    $dir = rivetRmmStateDir();
    $row = mysqli_query($mysqli, 'SELECT enabled FROM endpoint_agent_settings WHERE id = 1');
    $dbOn = $row && (int) (mysqli_fetch_row($row)[0] ?? 0) === 1;
    if (!$dbOn && !RmmStateFile::enabled($dir)) {
        return [];
    }
    if ($dir !== null && RmmStateFile::enabled($dir) !== $dbOn) {
        rivetRmmSyncState($mysqli);
    }
    if (!$dbOn) {
        return [];
    }

    return rivetRmmModule($mysqli)->housekeeping()->run();
}

/**
 * RivetCore stops a scheduler for everybody while it cannot tell which departments are archived (the housekeeping counters `*_archived_unknown`), and
 * keeps that state in rows 2 to 4 of rmm_scheduler_watch until a pass works again. @return list<string> what is stopped now, as sentences
 */
function rivetRmmArchivedUnknown(\mysqli $mysqli): array
{
    $what = [2 => 'Script schedules are', 3 => 'Automatic updates are', 4 => 'Software deployment is'];
    try {
        $res = mysqli_query($mysqli, 'SELECT id, last_pass_at FROM rmm_scheduler_watch WHERE id IN (2, 3, 4) ORDER BY id');
        $out = [];
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $out[] = $what[(int) $row['id']] . ' stopped for all departments since ' . $row['last_pass_at'] . ' UTC: it cannot be determined which departments are archived. The server error log names the cause.';
        }

        return $out;
    } catch (\Throwable) {
        return [];   // the table is not there yet (database not updated)
    }
}

/** IT-RMM-4 interim guard (see ScriptLibraryPolicy::blocksRestrictedWrite()): true when this request would create a fleet-wide library script as a client-restricted user. @param list<string|int> $segments */
function rivetRmmScriptCreateBlocked(\mysqli $mysqli, int $userId, string $method, array $segments): bool
{
    if (strtoupper($method) !== 'POST' || count($segments) !== 1 || (string) $segments[0] !== 'scripts') {
        return false;
    }
    $visible = (new \ITFlow\Core\Adapter\Endpoint\EndpointTenancy(rivetCoreDb($mysqli)))->visibleClientIds($userId);

    return \ITFlow\Core\Adapter\Endpoint\ScriptLibraryPolicy::blocksRestrictedWrite($method, $segments, $visible);
}

/** IT-RT2 (IT-RMM-4): true when this user is restricted to some clients and so may not write to the shared scripts (legacy page, its import and the sync). */
function rivetRmmLegacyScriptWriteBlocked(\mysqli $mysqli, int $userId): bool
{
    $visible = (new \ITFlow\Core\Adapter\Endpoint\EndpointTenancy(rivetCoreDb($mysqli)))->visibleClientIds($userId);

    return \ITFlow\Core\Adapter\Endpoint\ScriptLibraryPolicy::blocksRestrictedLegacyWrite($visible);
}

/** The authenticated technician for the REST API and the web handlers. */
function rivetRmmPrincipal(int $userId, string $userName): RmmPrincipal
{
    return new RmmPrincipal($userId, $userName);
}

/**
 * Build the request object from the PHP superglobals. TLS and proxy trust stay RivetIT's decision: TLS is required unless the connection is https,
 * on port 443, or relayed by a proxy on this host / private network that says so (X-Forwarded-Proto: https).
 *
 * @param list<string> $pathSegments segments after the resource (technician API)
 */
function rivetRmmRequest(string $endpoint, array $pathSegments = []): RmmRequest
{
    $headers = [];
    foreach ($_SERVER as $k => $v) {
        if (is_string($v) && strncmp($k, 'HTTP_', 5) === 0) {
            $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
        }
    }
    if (isset($_SERVER['CONTENT_TYPE'])) {
        $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
    }
    $auth = rivetRmmRawAuthorization();
    if ($auth !== '') {
        $headers['authorization'] = (string) $auth;
    }
    $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    $port443 = (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $peerIsLocal = filter_var($peer, FILTER_VALIDATE_IP) !== false
        && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    $proxied = $peerIsLocal && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $query = [];
    foreach ($_GET as $k => $v) {
        $query[(string) $k] = is_string($v) ? $v : '';
    }
    $len = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : null;

    return new RmmRequest(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        $endpoint,
        $pathSegments,
        $query,
        $headers,
        getIP(),
        isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null,
        $https || $port443 || $proxied,
        $len,
        fopen('php://input', 'rb') ?: null,
    );
}

/**
 * Drops RivetPanel devices (link_state = 'panel', RivetCore\Panel\PanelProtocol::LINK_STATE) from an
 * RmmReadModel::listDevices()/summary() items array. Core's listDevices() has no kind/link_state exclusion
 * filter (added in 1.0.0-rc.35 for Panel, not retrofitted into the device-list query), so every RMM-facing
 * fleet list, device picker and automation dropdown in this app would otherwise also offer panel devices -
 * entries that can never run a script, never generate an RMM alert and have no checks/jobs/logs, since they
 * only ever exist for RivetPanel's own ticket/chat API. Not a security issue (automations already require
 * link_state = 'linked', which a panel device never has) - purely "don't show something that can't do
 * anything here". Panel devices have their own page, agent/panel_deploy.php.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function rivetRmmExcludePanelDevices(array $items): array
{
    return array_values(array_filter($items, static fn (array $d): bool => ($d['link_state'] ?? null) !== 'panel'));
}

/**
 * Every device matching $filters, without RivetPanel ones. RivetCore returns at most 500 per call, so a count or filter made on one
 * call is wrong on a larger fleet.
 *
 * @param object $read RivetCore's RmmReadModel
 * @return list<array<string,mixed>>
 */
function rivetRmmAllDevices(object $read, array $filters = [], ?array $visibleClientIds = null): array
{
    $all = [];
    $off = 0;
    do {
        $chunk = $read->listDevices($filters, $visibleClientIds, 500, $off);
        $all = array_merge($all, rivetRmmExcludePanelDevices($chunk['items']));
        $off += 500;
    } while ($chunk['items'] !== [] && $off < $chunk['total']);

    return $all;
}


/**
 * An asset changed department (client) outside RivetCore's own transfer: the RMM device behind it must follow, or its jobs, open alerts and (with the
 * PostgreSQL data store) its stored log and change history keep the old client and a department's technicians would keep seeing a device that is no
 * longer theirs. Routes through DeviceService::transfer(), which also repeats the history move later if the hot store is down. Never throws; does
 * nothing for an asset that has no device or whose device is already in that department.
 *
 * @return bool true when a device was moved
 */
function rivetRmmAssetMoved($mysqli, int $assetId, int $clientId, int $userId = 0): bool
{
    try {
        $stmt = mysqli_prepare($mysqli, 'SELECT device_id, client_id FROM endpoint_agent_devices WHERE asset_id = ? AND client_id <> ?');
        if (!$stmt) {
            return false;
        }
        mysqli_stmt_bind_param($stmt, 'ii', $assetId, $clientId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $moved = false;
        while ($res && ($d = mysqli_fetch_assoc($res))) {
            $moved = rivetRmmModule($mysqli)->deviceService()->transfer((int) $d['device_id'], $clientId, 0, $userId) || $moved;
        }

        return $moved;
    } catch (\Throwable $e) {
        error_log('rivetRmmAssetMoved: ' . get_class($e) . ': ' . $e->getMessage());

        return false;
    }
}
