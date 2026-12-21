<?php
/*
 * RivetIT's side of the RivetCore navigation manifest (RivetCore\Navigation, rc.85, edition 'it').
 *
 * The manifest is data only: hubs, entries, tabs. This file is the edition adapter: it maps entry and tab ids to RivetIT pages, answers the
 * manifest's switch / ability / gate questions for the signed-in user, and draws the shared tab strip on the pages that belong to an entry.
 * Counts and badges stay in the page code. Every page and handler still checks permission itself: the manifest only decides what is DRAWN.
 */

use RivetCore\Navigation\ManifestContext;
use RivetCore\Navigation\Navigation;
use RivetCore\Navigation\NavigationManifest;

/**
 * Entry id => ['tabs' => [tab id => URL], 'url' => URL (entry without tabs), 'icon_fa' => Font Awesome class, 'aliases' => [page file => tab id|null]].
 * `aliases` are extra pages that highlight the entry (and a tab) without being a tab themselves (a detail page, the legacy script list).
 * Security (RivetCore rc.86) maps its tabs that have a RivetIT page; a manifest tab without a page (Endpoint security, Reports) is left out.
 *
 * @return array<string,array{detail_pages?:list<string>,sources?:array<string,string>,tabs?:array<string,string>,url?:string,reserved?:string,icon_fa:string,aliases?:array<string,?string>}>
 */
function rivetNavUrls(): array
{
    return [
        'dashboard' => ['url' => '/agent/my_dashboard.php', 'icon_fa' => 'fa-tachometer-alt', 'aliases' => ['dashboard.php' => null]],
        'alerts' => ['icon_fa' => 'fa-bell', 'tabs' => [
            'open' => '/agent/alerts.php', 'agent_alerts' => '/agent/alerts.php?source=agent', 'maintenance' => '/agent/rmm_maintenance.php',
            'escalations' => '/agent/rmm_escalations.php', 'log_rules' => '/agent/rmm_log_rules.php',
        ], 'aliases' => ['rmm_agent_alerts.php' => 'agent_alerts', 'rmm_alerts.php' => 'open']],
        'assets' => ['icon_fa' => 'fa-desktop', 'tabs' => ['active' => '/agent/assets.php', 'trash' => '/agent/asset_trash.php'],
            'aliases' => ['asset_details.php' => 'active', 'rmm_asset.php' => 'active', 'rmm_assets.php' => 'active', 'mdm_devices.php' => 'active', 'intune_devices.php' => 'active', 'rmm_hypervisors.php' => 'active'],
            'detail_pages' => ['asset_details.php', 'rmm_asset.php'], 'sources' => [
                'agent' => '/agent/rmm_fleet.php', 'vendor' => '/agent/rmm_assets.php', 'mobile' => '/agent/mdm_devices.php', 'intune' => '/agent/intune_devices.php',
                'hypervisor' => '/agent/rmm_hypervisors.php', 'unmanaged' => '/agent/assets.php?managed=none']],
        'locations' => ['url' => '/agent/locations.php', 'icon_fa' => 'fa-map-marker-alt'],
        'vendors' => ['url' => '/agent/vendors.php', 'icon_fa' => 'fa-building'],
        'licenses' => ['url' => '/agent/software.php', 'icon_fa' => 'fa-cube'],
        'domains' => ['url' => '/agent/domains.php', 'icon_fa' => 'fa-globe'],
        'certificates' => ['url' => '/agent/certificates.php', 'icon_fa' => 'fa-lock'],
        'networks' => ['url' => '/agent/network.php', 'icon_fa' => 'fa-network-wired', 'aliases' => ['firewalls.php' => null]],
        'endpoint_overview' => ['icon_fa' => 'fa-tachometer-alt', 'tabs' => ['dashboard' => '/agent/rmm_dashboard.php', 'fleet' => '/agent/rmm_fleet.php', 'linux_fleet' => '/agent/rmm_linux_fleet.php']],
        'enrolment' => ['icon_fa' => 'fa-plus-circle', 'tabs' => ['add_device' => '/agent/rmm_add_device.php', 'device_approvals' => '/agent/rmm_device_approvals.php', 'groups' => '/agent/rmm_groups.php']],
        'automation' => ['icon_fa' => 'fa-bolt', 'tabs' => [
            'scripts' => '/agent/rmm_script_library.php', 'schedules' => '/agent/rmm_schedules.php', 'script_approvals' => '/agent/rmm_approvals.php',
            'execution' => '/agent/rmm_exec_control.php', 'execution_audit' => '/agent/rmm_exec_audit.php', 'policies' => '/agent/rmm_policies.php',
            'check_policies' => '/agent/rmm_checks.php', 'custom_fields' => '/agent/rmm_fields.php', 'starter_pack' => '/agent/rmm_starter_pack.php',
        ], 'aliases' => ['rmm_scripts.php' => 'scripts', 'rmm_script_run.php' => 'scripts', 'rmm_check_trends.php' => 'check_policies']],
        'patching_software' => ['icon_fa' => 'fa-box-open', 'tabs' => [
            'patch_compliance' => '/agent/rmm_patches.php', 'patch_approvals' => '/agent/rmm_patch_updates.php', 'patch_policies' => '/agent/rmm_patch_policies.php',
            'catalog' => '/agent/rmm_software.php', 'assignments' => '/agent/rmm_software_assignments.php', 'software_report' => '/agent/rmm_software_report.php',
        ], 'aliases' => ['rmm_software_report_csv.php' => 'software_report']],
        'logs' => ['url' => '/agent/rmm_logs.php', 'icon_fa' => 'fa-scroll'],
        'security' => ['icon_fa' => 'fa-user-shield', 'tabs' => [
            'overview' => '/agent/security.php', 'agents' => '/agent/security_agents.php', 'wazuh' => '/agent/security_wazuh.php', 'clamav' => '/agent/security_clamav.php',
            'threats' => '/agent/security_threats.php', 'quarantine' => '/agent/security_quarantine.php', 'scans' => '/agent/security_scans.php', 'findings' => '/agent/security_findings.php',
        ]],
        'modules' => ['url' => '/admin/modules.php', 'icon_fa' => 'fa-toggle-on'],
        'configuration' => ['icon_fa' => 'fa-sliders-h', 'tabs' => [
            'profiles' => '/admin/config_profiles.php', 'editor' => '/admin/config_editor.php', 'revisions' => '/admin/config_revisions.php',
            'approvals' => '/admin/config_approvals.php', 'deployments' => '/admin/config_deployments.php', 'drift' => '/admin/config_drift.php',
        ]],
        'price_quotes' => ['url' => '/agent/price_quotes.php', 'icon_fa' => 'fa-file-invoice-dollar', 'aliases' => ['price_quote.php' => null]],
    ];
}

/** The edition access policy over the request's connection (the one the RMM module is built with), for the Security abilities the manifest and the pages ask about. */
function rivetNavSecurityPolicy(): \ITFlow\Core\Adapter\Endpoint\EndpointAccessPolicy
{
    require_once __DIR__ . '/event_bus.php';   // rivetCoreDb

    return new \ITFlow\Core\Adapter\Endpoint\EndpointAccessPolicy(rivetCoreDb($GLOBALS['mysqli']));
}

/** The URL an entry (or one of its tabs) is served at, or null when RivetIT has none. */
function rivetNavUrl(string $entryId, ?string $tabId = null): ?string
{
    $u = rivetNavUrls()[$entryId] ?? null;
    if ($u === null) {
        return null;
    }
    if (isset($u['reserved'])) { // no RivetIT pages: the entry's switches are never on, so this is never linked from the sidebar
        return $u['reserved'] . ($tabId !== null ? '?tab=' . rawurlencode($tabId) : '');
    }
    if (isset($u['tabs'])) {
        return $tabId !== null ? ($u['tabs'][$tabId] ?? null) : (reset($u['tabs']) ?: null);
    }

    return $u['url'] ?? null;
}

/**
 * Which entry and tab a page file belongs to: [entry id, tab id|null] or null. `$query` is the request's GET array (the Alerts "Agent alerts" tab
 * is the same page with source=agent).
 *
 * @param array<string,mixed> $query
 * @return array{0:string,1:?string}|null
 */
function rivetNavLocate(string $pageFile, array $query = []): ?array
{
    foreach (rivetNavUrls() as $entry => $u) {
        foreach ($u['tabs'] ?? [] as $tab => $url) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (basename($path) !== $pageFile) {
                continue;
            }
            if ($entry === 'alerts' && $tab === 'open' && (($query['source'] ?? '') === 'agent')) {
                return ['alerts', 'agent_alerts'];
            }
            if ($entry === 'alerts' && $tab === 'agent_alerts') {
                continue; // same file as "open"; handled above
            }

            return [$entry, $tab];
        }
        if (isset($u['url']) && basename((string) parse_url($u['url'], PHP_URL_PATH)) === $pageFile) {
            return [$entry, null];
        }
        if (array_key_exists($pageFile, $u['aliases'] ?? [])) {
            return [$entry, $u['aliases'][$pageFile]];
        }
    }

    return null;
}

/** Every switch id the manifest names, so the adapter can ask the module state once per id. @return list<string> */
function rivetNavSwitchIds(): array
{
    $ids = [];
    foreach (NavigationManifest::entries() as $e) {
        $ids[] = $e->switch;
        foreach ($e->tabs as $t) {
            $ids[] = $t->switch;
        }
    }
    foreach (NavigationManifest::deviceTabs() as $t) {
        $ids[] = $t->switch;
    }

    return array_values(array_unique(array_filter($ids)));
}

/** Labels RivetIT draws itself, outside the manifest (top-level sections and the sub-groups under them), for the manifest's label-clash check. @return list<string> */
function rivetNavReservedLabels(): array
{
    return ['Organization', 'Service Desk', 'Work', 'Knowledge', 'Training', 'Payroll', 'Backups', 'People', 'Reports', 'Departments', 'Tickets', 'Projects', 'Training overview',
        'Courses', 'Calendar', 'Credentials', 'Requests', 'Approvals', 'Workflows', 'Problems', 'Changes', 'Printers', 'Network Drives'];
}

/**
 * The context for the signed-in user. The three closures are injectable so a test can build the same context without a session.
 *
 * @param null|\Closure(string):bool $switchOn  is a manifest switch id on (default: the RMM module state file)
 * @param null|\Closure(string):bool $ability   manifest ability string ('alert.manage') for the viewer (default: RivetCore's RMM authorizer)
 * @param null|\Closure(string):bool $gate      edition gate key (default: RivetIT permission checks)
 * @param array<string,bool>         $deviceFacts
 */
function rivetNavContext(?\Closure $switchOn = null, ?\Closure $ability = null, ?\Closure $gate = null, array $deviceFacts = []): ManifestContext
{
    $switchOn ??= static function (string $s): bool {
        if (!function_exists('rivetRmmFeatureOn')) {
            require_once __DIR__ . '/rmm_bootstrap.php';   // the module state file; pages that never loaded the RMM bootstrap (the Administration menu) need it too
        }

        return rivetRmmFeatureOn($s);
    };
    $on = [];
    foreach (rivetNavSwitchIds() as $id) {
        if ($switchOn($id)) {
            $on[] = $id;
        }
    }
    $ability ??= static function (string $a): bool {
        $uid = (int) ($GLOBALS['session_user_id'] ?? 0);
        if ($uid <= 0 || !function_exists('rivetRmmModule')) {
            return false;
        }
        try {
            if (in_array($a, \RivetCore\Security\SecurityAbility::all(), true)) {
                // Security module abilities: the role-level question (department 0) through the edition's own policy, the one Core asks
                return rivetNavSecurityPolicy()->can($uid, $a, 'client', 0);
            }
            $full = str_starts_with($a, 'rmm.') ? $a : 'rmm.' . $a;
            $authz = rivetRmmModule()->authorizer();

            return $authz->allowed($uid, \RivetCore\Rmm\Authz\RmmAbility::DEVICE_VIEW, 0) && $authz->allowed($uid, $full, 0);
        } catch (\Throwable) {
            return false;
        }
    };
    $gate ??= static function (string $key): bool {
        switch ($key) {
            case 'assets.level3':
                return function_exists('itflow_can_assets') && itflow_can_assets(3);
            case 'module.client':
                return lookupUserPermission('module_client') >= 1;
            case 'admin':
                return !empty($GLOBALS['session_is_admin']);
            case 'installer.allowed':
                if (!function_exists('rivetRmmInstallerAllowed')) {
                    require_once __DIR__ . '/rmm_installer.php';
                }

                return rivetRmmInstallerAllowed($GLOBALS['mysqli'], (int) ($GLOBALS['session_user_id'] ?? 0));
            case 'vendor_rmm':
                return !empty($GLOBALS['config_module_enable_rmm']) && lookupUserPermission('module_rmm') >= 1;
            case 'intune':
                return !empty($GLOBALS['config_module_enable_intune']) && lookupUserPermission('module_client') >= 1;
            case 'mdm':
                try {
                    return lookupUserPermission('module_client') >= 1 && \ITFlow\Integrations\ManageEngine\MdmClientFactory::isEnabled($GLOBALS['mysqli']);
                } catch (\Throwable) {
                    return false;
                }
            default:
                return false;
        }
    };

    return new ManifestContext('it', $on, $ability, $gate, rivetNavReservedLabels(), $deviceFacts);
}

/**
 * Whether the viewer may see an entry at all, on top of the manifest's own rules: the edition-level module checks the old sidebar made.
 * The pages and handlers check again.
 */
function rivetNavEntryAllowed(string $entryId): bool
{
    $rmm = !empty($GLOBALS['config_module_enable_rmm']) && lookupUserPermission('module_rmm') >= 1;
    switch ($entryId) {
        case 'alerts':
            return lookupUserPermission('module_rmm_alerts') >= 1;
        case 'endpoint_overview':
        case 'enrolment':
        case 'automation':
        case 'patching_software':
        case 'logs':
            if (!$rmm) {
                return false;
            }
            require_once __DIR__ . '/rmm_bootstrap.php';

            return rivetRmmEnabled($GLOBALS['mysqli']);
        case 'assets':
        case 'locations':
        case 'vendors':
        case 'licenses':
        case 'domains':
        case 'certificates':
        case 'networks':
            return !empty($GLOBALS['config_module_enable_itdoc']) && itflow_can_assets(1);
        case 'price_quotes':
            return lookupUserPermission('module_client') >= 1;
        case 'security':
            if (empty($GLOBALS['config_module_enable_rmm']) || lookupUserPermission('module_rmm') < 1) {
                return false;
            }
            require_once __DIR__ . '/rmm_bootstrap.php';

            return rivetRmmEnabled($GLOBALS['mysqli']);
        case 'configuration': // Administration > Configuration management: administrators and managers; the pages and Core check again
            require_once __DIR__ . '/security_roles_guard.php';
            if ((empty($GLOBALS['session_is_admin']) && !rivetSecConfigAllowed($GLOBALS['mysqli'], (int) ($GLOBALS['session_user_id'] ?? 0))) || empty($GLOBALS['config_module_enable_rmm']) || lookupUserPermission('module_rmm') < 1) {
                return false;
            }
            require_once __DIR__ . '/rmm_bootstrap.php';

            return rivetRmmEnabled($GLOBALS['mysqli']);
        default:
            return true;
    }
}


/**
 * Abilities RivetIT requires on top of the manifest, per entry (key '*') or per tab: the manifest carries no abilities for these, the old sidebar
 * and pages did check them. Same ability strings as the manifest ('patch.view' means rmm.patch.view).
 *
 * @return array<string,array<string,string>>
 */
function rivetNavExtraAbilities(): array
{
    return [
        'patching_software' => ['patch_compliance' => 'patch.view', 'patch_approvals' => 'patch.view', 'patch_policies' => 'patch.view',
            'catalog' => 'software.view', 'assignments' => 'software.view', 'software_report' => 'software.view'],
        'logs' => ['*' => 'job.run_saved'],
        'security' => ['*' => 'security.view'],
    ];
}

/**
 * The entries of the manifest as RivetIT draws them: Core's visibility rules (switch, ability, gate, "an entry with tabs needs one visible tab",
 * a hub with nothing visible is absent) plus RivetIT's own module checks and extra abilities. Same shape as Navigation::visible(), except that
 * `tabs` always lists every visible tab (the caller decides whether a one-tab entry draws a strip).
 *
 * @return list<array{id:string,label:string,order:int,plain_link:bool,entries:list<array{id:string,label:string,icon:string,order:int,pages:list<string>,first_tab:?string,tabs:list<array{id:string,label:string}>}>}>
 */
function rivetNavResolve(?ManifestContext $ctx = null, bool $checkEdition = true): array
{
    $ctx ??= rivetNavContext();
    $extra = rivetNavExtraAbilities();
    $ability = static fn (string $a): bool => $ctx->passes(null, $a, null);
    $hubs = NavigationManifest::hubs();
    $byHub = [];
    foreach (NavigationManifest::entries() as $e) {
        if (($e->editions !== 'both' && $e->editions !== 'it') || !$ctx->passes($e->switch, $e->ability, $e->gate)) {
            continue;
        }
        if (isset($extra[$e->id]['*']) && !$ability($extra[$e->id]['*'])) {
            continue;
        }
        if ($checkEdition && !rivetNavEntryAllowed($e->id)) {
            continue;
        }
        $tabs = [];
        $sorted = $e->tabs;
        usort($sorted, static fn ($a, $b): int => [$a->order, $a->id] <=> [$b->order, $b->id]);
        foreach ($sorted as $t) {
            if (rivetNavUrl($e->id, $t->id) !== null && $ctx->passes($t->switch, $t->ability, $t->gate) && (!isset($extra[$e->id][$t->id]) || $ability($extra[$e->id][$t->id]))) {
                $tabs[] = ['id' => $t->id, 'label' => $t->label];
            }
        }
        if ($e->tabs !== [] && $tabs === []) {
            continue;
        }
        $byHub[$e->hub][] = ['id' => $e->id, 'label' => $e->label, 'icon' => $e->icon, 'order' => $e->order, 'pages' => $e->pages, 'first_tab' => $tabs[0]['id'] ?? null, 'tabs' => $tabs];
    }
    $out = [];
    foreach ($hubs as $id => $hub) {
        $entries = $byHub[$id] ?? [];
        if ($entries === []) {
            continue;
        }
        usort($entries, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        $out[] = ['id' => $id, 'label' => $hub['label'], 'order' => $hub['order'], 'plain_link' => count($entries) === 1, 'entries' => $entries];
    }

    return $out;
}

/**
 * The tab strip for the page being shown: a row of links to the other tabs of its entry. '' when the page is not in the manifest, the entry
 * has fewer than two visible tabs, or the viewer may not see the entry. `$entryIds` limits the strip to entries already moved onto the
 * manifest (the rest still use their old navigation until their step lands).
 *
 * @param array<string,mixed> $query
 */
function rivetNavTabStrip(string $pageFile, array $query = [], ?ManifestContext $ctx = null): string
{
    $loc = rivetNavLocate($pageFile, $query);
    if ($loc !== null && in_array($loc[0], ['security', 'configuration'], true)) {
        return '';   // these pages draw their own tab bar with counts (includes/security_list.php rivetSecTabs)
    }
    if ($loc === null || !in_array($loc[0], rivetNavMigrated(), true) || in_array($pageFile, rivetNavUrls()[$loc[0]]['detail_pages'] ?? [], true)) {
        return '';
    }
    foreach (rivetNavResolve($ctx) as $hub) {
        foreach ($hub['entries'] as $e) {
            if ($e['id'] !== $loc[0] || count($e['tabs']) < 2) {
                continue;
            }
            $html = '<ul class="nav nav-tabs mb-3 nav-manifest-tabs" aria-label="' . htmlspecialchars($e['label'], ENT_QUOTES) . ' sections">';
            foreach ($e['tabs'] as $tab) {
                $url = rivetNavUrl($e['id'], $tab['id']);
                if ($url === null) {
                    continue;
                }
                $active = $tab['id'] === $loc[1];
                $html .= '<li class="nav-item"><a class="nav-link' . ($active ? ' active' : '') . '" href="' . htmlspecialchars($url, ENT_QUOTES) . '"'
                    . ($active ? ' aria-current="page"' : '') . '>' . htmlspecialchars($tab['label'], ENT_QUOTES) . '</a></li>';
            }

            return $html . '</ul>' . rivetNavSourceBar($e['id'], $pageFile, $ctx);
        }
    }

    return '';
}

/**
 * The Assets "Source" filter: a row of chips, one per source the viewer is offered (Core's fixed AssetSources list). Each source has its own
 * device list in RivetIT (the vendor RMM, mobile, Intune and hypervisor lists carry columns the plain assets list does not), so a chip opens that
 * list; the list you are on is marked. '' for entries other than Assets, for detail pages, and when only one source is offered.
 */
function rivetNavSourceBar(string $entryId, string $pageFile, ?ManifestContext $ctx = null): string
{
    $u = rivetNavUrls()[$entryId] ?? [];
    if (!isset($u['sources']) || in_array($pageFile, $u['detail_pages'] ?? [], true) || $pageFile === 'asset_trash.php') {
        return '';
    }
    $ctx ??= rivetNavContext();
    $rmmOn = !empty($GLOBALS['config_module_enable_rmm']) && lookupUserPermission('module_rmm') >= 1 && function_exists('rivetRmmEnabled') && rivetRmmEnabled($GLOBALS['mysqli'] ?? null);
    $current = null;
    $managed = $_GET['managed'] ?? '';
    foreach ($u['sources'] as $id => $url) {
        $file = basename((string) parse_url($url, PHP_URL_PATH));
        if ($file === $pageFile && ($id !== 'unmanaged' || $managed === 'none')) {
            $current = $id;
        }
    }
    $chips = '';
    foreach (\RivetCore\Navigation\AssetSources::offered($ctx) as $src) {
        if (!isset($u['sources'][$src['id']]) || (in_array($src['id'], ['agent', 'vendor', 'hypervisor'], true) && !$rmmOn)) {
            continue;
        }
        $on = $src['id'] === $current;
        $chips .= '<a class="btn btn-sm rounded-pill ' . ($on ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . htmlspecialchars($u['sources'][$src['id']], ENT_QUOTES) . '"' . ($on ? ' aria-current="true"' : '') . '>'
            . htmlspecialchars($src['label'], ENT_QUOTES) . '</a>';
    }

    return $chips === '' ? '' : '<div class="d-flex flex-wrap align-items-center gap-2 mb-3 nav-source-bar" role="group" aria-label="Source"><span class="small text-muted text-uppercase fw-bold me-1">Source</span>'
        . '<a class="btn btn-sm rounded-pill ' . ($current === null ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . htmlspecialchars(rivetNavUrl($entryId, 'active') ?? '#', ENT_QUOTES) . '"' . ($current === null ? ' aria-current="true"' : '') . '>All</a>'
        . $chips . '</div>';
}

/**
 * Entries drawn from the manifest so far. Each navigation PR adds the entries it moves; the old hand-written sidebar skips the pages of these
 * entries. When the last step lands the list is every entry and the old code is gone.
 *
 * @return list<string>
 */
function rivetNavMigrated(): array
{
    return ['alerts', 'automation', 'patching_software', 'logs', 'assets', 'security', 'configuration'];
}

/**
 * Pages (file names) of every entry already on the manifest, so the old sidebar can leave them out.
 *
 * @return array<string,true>
 */
function rivetNavMigratedPages(): array
{
    $out = [];
    foreach (rivetNavMigrated() as $id) {
        if (!rivetNavEntryAllowed($id)) {
            continue; // the viewer does not get this entry from the manifest, so the old list keeps its items
        }
        $u = rivetNavUrls()[$id] ?? [];
        foreach ($u['tabs'] ?? [] as $url) {
            $out[basename((string) parse_url($url, PHP_URL_PATH))] = true;
        }
        if (isset($u['url'])) {
            $out[basename((string) parse_url($u['url'], PHP_URL_PATH))] = true;
        }
        foreach (array_keys($u['aliases'] ?? []) as $file) {
            $out[$file] = true;
        }
    }

    return $out;
}

/**
 * Entries of one hub for the sidebar, resolved for the signed-in viewer and limited to migrated entries.
 *
 * @return list<array{id:string,label:string,icon:string,url:string,pages:list<string>}>
 */
function rivetNavSidebarEntries(string $hubId, ?ManifestContext $ctx = null): array
{
    $out = [];
    foreach (rivetNavResolve($ctx) as $hub) {
        if ($hub['id'] !== $hubId) {
            continue;
        }
        foreach ($hub['entries'] as $e) {
            if (!in_array($e['id'], rivetNavMigrated(), true)) {
                continue;
            }
            $url = rivetNavUrl($e['id'], $e['first_tab']);
            if ($url === null) {
                continue;
            }
            $pages = [];
            foreach (rivetNavUrls()[$e['id']]['tabs'] ?? [] as $tabUrl) {
                $pages[] = basename((string) parse_url($tabUrl, PHP_URL_PATH));
            }
            if (isset(rivetNavUrls()[$e['id']]['url'])) {
                $pages[] = basename((string) parse_url(rivetNavUrls()[$e['id']]['url'], PHP_URL_PATH));
            }
            $pages = array_merge($pages, array_keys(rivetNavUrls()[$e['id']]['aliases'] ?? []));
            $out[] = ['id' => $e['id'], 'label' => $e['label'], 'icon' => rivetNavUrls()[$e['id']]['icon_fa'], 'url' => $url, 'pages' => array_values(array_unique($pages))];
        }
    }

    return $out;
}
