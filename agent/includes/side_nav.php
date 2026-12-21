<?php
// Current page, used below to (a) mark individual links active (unchanged,
// pre-existing pattern) and (b) decide which collapsible section should
// start expanded, so navigating never lands you inside a collapsed group
// hiding the very page you're on.
//
// This map is the whole reason the sidebar does not bury the page you are on,
// and it is resolved SERVER-SIDE: the correct group is emitted already open
// (.show on the toggle + menu, .active on the <li>), so it is correct on the
// first paint and stays correct even if js/shell.js has not run yet.
$current_page = basename($_SERVER["PHP_SELF"]);
$in_reports_section = (strpos($_SERVER["PHP_SELF"], '/agent/reports/') !== false);

$section_pages = [
    'organization'  => ['clients.php', 'org_chart.php'],
    'crm'           => ['pipeline.php', 'opportunities.php', 'campaigns.php', 'segments.php'],
    'service_desk'  => ['tickets.php', 'ticket.php', 'recurring_tickets.php', 'service_catalog.php', 'service_catalog_approvals.php', 'hr_requests.php', 'workflows.php', 'workflow_run.php', 'csat.php', 'mail_requests.php', 'problems.php', 'problem_details.php', 'changes.php', 'change_details.php'],
    'work'          => ['projects.php', 'project_details.php', 'calendar.php', 'todo.php'],
    'knowledge'     => ['kb_articles.php', 'kb_article.php', 'kb_article_versions.php', 'credentials.php', 'printers.php', 'network_drives.php'],
    'training'      => ['training.php', 'training_courses.php', 'training_course.php', 'training_quiz.php', 'training_banks.php', 'training_paths.php', 'training_achievements.php', 'training_cover_library.php', 'training_preview.php', 'training_dashboard.php', 'training_reports.php', 'training_transcript.php', 'training_assignments.php', 'training_rule.php', 'training_records.php', 'training_record.php', 'training_session.php', 'training_people.php', 'training_item_analysis.php', 'training_revision_compare.php'],
    'infrastructure'=> ['assets.php', 'asset_details.php', 'asset_trash.php', 'locations.php', 'vendors.php', 'software.php', 'domains.php', 'certificates.php', 'price_quotes.php', 'price_quote.php'],
    'endpoint'      => ['intune_devices.php', 'mdm_devices.php', 'rmm_dashboard.php', 'rmm_fleet.php', 'rmm_add_device.php', 'rmm_groups.php', 'rmm_device_approvals.php', 'rmm_assets.php', 'rmm_asset.php', 'rmm_alerts.php', 'rmm_scripts.php', 'rmm_checks.php', 'network.php', 'firewalls.php',
        // RMM Phase 2 and 3 pages (shown only while the module and the sub-switch are on)
        'rmm_policies.php', 'rmm_script_library.php', 'rmm_schedules.php', 'rmm_approvals.php', 'rmm_exec_control.php', 'rmm_exec_audit.php', 'rmm_fields.php', 'rmm_agent_alerts.php', 'rmm_maintenance.php', 'rmm_escalations.php',
        // RMM Phase 8 (sub-switch `logs`)
        'rmm_logs.php', 'rmm_log_rules.php',
        // RMM Phase 4 (sub-switch `patching`)
        'rmm_patches.php', 'rmm_patch_updates.php', 'rmm_patch_policies.php', 'rmm_linux_fleet.php',
        // RMM Phase 5 (sub-switch `software_deploy`)
        'rmm_software.php', 'rmm_software_assignments.php', 'rmm_software_report.php',
        // RivetCore 1.0.0-rc.29 (sub-switch `hypervisor`)
        'rmm_hypervisors.php'],
    'backups'       => ['backups.php'],
];
$section_pages['training'] = array_merge($section_pages['training'], ['training_devices.php', 'training_device_setup.php', 'training_device_bulk.php', 'training_device_fleet.php', 'training_device_slips.php', 'training_pin_slips.php', 'training_locked.php', 'training_awards.php', 'training_settings.php']);

// Roles audit P0: a module-only (limited) login - no Departments, Tickets/assets/docs or Assets - sees only
// the modules its role holds: no Dashboard, no Work group, no custom links, and the logo goes to its own
// home. Everyone else keeps the sidebar exactly as it was.
$nav_limited = itflow_is_limited_user();
$nav_home_url = $nav_limited ? itflow_home_url() : '/agent/my_dashboard.php';
$section_open = [];
foreach ($section_pages as $key => $pages) {
    $section_open[$key] = in_array($current_page, $pages, true);
}
?>
<!-- Main Sidebar (Tabler vertical navbar).
     data-bs-theme="dark" keeps the sidebar dark in both app themes, exactly as the
     AdminLTE 4 shell did.

     Collapsible groups use Tabler's .nav-item.dropdown shape but deliberately carry
     NO data-bs-toggle="dropdown": bootstrap.bundle.min.js would then wire them
     itself and fight js/shell.js, which owns this toggle. The hook shell.js binds
     is a.nav-link.dropdown-toggle[data-if-toggle="submenu"]; it flips .show on the
     toggle and on its #id-matched .dropdown-menu sibling, .active on the parent
     <li>, and aria-expanded on the toggle. -->
<aside class="navbar navbar-vertical navbar-expand-lg d-print-none" data-bs-theme="dark" aria-label="Main navigation">
    <div class="container-fluid">

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar-menu" aria-controls="sidebar-menu" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="navbar-brand w-100">
            <a href="<?php echo nullable_htmlentities($nav_home_url); ?>" class="d-flex align-items-center gap-2 w-100 text-reset text-decoration-none" style="min-width:0;">
                <?php if (!empty($session_company_logo)) { ?>
                    <?php
                    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/theme_accent.php';
                    $nav_logo_bg = itflow_logo_bg($config_login_logo_bg ?? null);
                    $nav_logo_style = 'max-height:33px;width:auto;object-fit:contain;' . ($nav_logo_bg !== '' ? 'background:' . $nav_logo_bg . ';padding:3px 6px;border-radius:6px;box-sizing:content-box;' : '');
                    ?>
                    <img src="/uploads/settings/<?php echo nullable_htmlentities($session_company_logo); ?>" style="<?php echo $nav_logo_style; ?>" alt="">
                <?php } else { ?>
                    <i class="fas fa-building fa-lg"></i>
                <?php } ?>
                <span class="text-truncate" title="<?php echo nullable_htmlentities($session_company_name); ?>"><?php echo nullable_htmlentities($session_company_name); ?></span>
            </a>
        </div>

        <div class="collapse navbar-collapse" id="sidebar-menu">
            <ul class="navbar-nav pt-lg-2">

                <?php if (!$nav_limited) { ?>
                <?php // Dashboard and My dashboard merged into one page (agent/my_dashboard.php) - agent/dashboard.php
                      // is now just a redirect stub, same pattern as agent/it_dashboard.php, so old links/the
                      // Start Page setting still work. The nav highlights active on either page name. ?>
                <li class="nav-item<?php if (in_array($current_page, ['dashboard.php', 'my_dashboard.php'], true)) { echo " active"; } ?>">
                    <a href="/agent/my_dashboard.php" class="nav-link<?php if (in_array($current_page, ['dashboard.php', 'my_dashboard.php'], true)) { echo " active"; } ?>">
                        <span class="nav-link-icon"><i class="fas fa-tachometer-alt"></i></span>
                        <span class="nav-link-title">Dashboard</span>
                    </a>
                </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_rmm_alerts") >= 1) { ?>
                <?php require_once dirname(__DIR__, 2) . '/includes/nav_manifest.php'; $nav_alert_pages = array_merge(['alerts.php'], array_keys(rivetNavUrls()['alerts']['aliases']), array_map(static fn ($u) => basename((string) parse_url($u, PHP_URL_PATH)), rivetNavUrls()['alerts']['tabs'])); $nav_alerts_active = in_array($current_page, $nav_alert_pages, true); ?>
                <li class="nav-item<?php if ($nav_alerts_active) { echo " active"; } ?>">
                    <a href="/agent/alerts.php" class="nav-link<?php if ($nav_alerts_active) { echo " active"; } ?>"<?php if ($nav_alerts_active) { echo ' aria-current="page"'; } ?>>
                        <span class="nav-link-icon"><i class="fas fa-bell"></i></span>
                        <span class="nav-link-title">Alerts</span>
                        <?php
                        require_once dirname(__DIR__, 2) . '/includes/alerts_central.php';
                        $num_central_alerts = alertsCentralOpenCriticalCount($mysqli, ($client_access_string && !$session_is_admin) ? array_values(array_filter(array_map('intval', explode(',', (string) $client_access_string)))) : null);
                        if ($num_central_alerts) { ?>
                            <span class="ms-auto badge text-bg-danger" data-bs-toggle="tooltip" title="Open critical and error alerts, all sources"><?php echo $num_central_alerts; ?><span class="visually-hidden"> open critical and error alerts</span></span>
                        <?php } ?>
                    </a>
                </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_client") >= 1) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['organization'] ? ' active' : ''; ?>">
                    <a href="#nav-group-organization" class="nav-link dropdown-toggle<?php echo $section_open['organization'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-organization" aria-expanded="<?php echo $section_open['organization'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-sitemap"></i></span>
                        <span class="nav-link-title">Organization</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['organization'] ? ' show' : ''; ?>" id="nav-group-organization">
                        <a href="/agent/clients.php" class="dropdown-item<?php if ($current_page == "clients.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-users"></i></span>
                            <span class="text-truncate">Departments</span>
                            <?php if ($num_active_clients) { ?>
                                <span class="ms-auto badge text-light" data-bs-toggle="tooltip" title="Active Departments"><?php echo $num_active_clients; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/org_chart.php" class="dropdown-item<?php if ($current_page == "org_chart.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-project-diagram"></i></span>
                            <span class="text-truncate">Org Chart</span>
                        </a>
                    </div>
                </li>
                <?php } ?>

                <?php if (!$nav_limited && $config_module_enable_crm == 1 && lookupUserPermission("module_sales") >= 1) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['crm'] ? ' active' : ''; ?>">
                    <a href="#nav-group-crm" class="nav-link dropdown-toggle<?php echo $section_open['crm'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-crm" aria-expanded="<?php echo $section_open['crm'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-funnel-dollar"></i></span>
                        <span class="nav-link-title">CRM</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['crm'] ? ' show' : ''; ?>" id="nav-group-crm">
                        <a href="/agent/pipeline.php" class="dropdown-item<?php if ($current_page == "pipeline.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-stream"></i></span>
                            <span class="text-truncate">Pipeline</span>
                        </a>
                        <a href="/agent/opportunities.php" class="dropdown-item<?php if ($current_page == "opportunities.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-funnel-dollar"></i></span>
                            <span class="text-truncate">Opportunities</span>
                        </a>
                        <a href="/agent/campaigns.php" class="dropdown-item<?php if ($current_page == "campaigns.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-paper-plane"></i></span>
                            <span class="text-truncate">Campaigns</span>
                        </a>
                        <a href="/agent/segments.php" class="dropdown-item<?php if ($current_page == "segments.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-layer-group"></i></span>
                            <span class="text-truncate">Segments</span>
                        </a>
                    </div>
                </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_support") >= 1 && $config_module_enable_ticketing == 1) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['service_desk'] ? ' active' : ''; ?>">
                    <a href="#nav-group-service-desk" class="nav-link dropdown-toggle<?php echo $section_open['service_desk'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-service-desk" aria-expanded="<?php echo $section_open['service_desk'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-life-ring"></i></span>
                        <span class="nav-link-title">Service Desk</span>
                        <?php if ($num_active_tickets) { ?>
                            <span class="ms-auto badge text-light" data-bs-toggle="tooltip" title="Open Tickets"><?php echo $num_active_tickets; ?></span>
                        <?php } ?>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['service_desk'] ? ' show' : ''; ?>" id="nav-group-service-desk">
                        <a href="/agent/tickets.php" class="dropdown-item<?php if ($current_page == "tickets.php" || $current_page == "ticket.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-life-ring"></i></span>
                            <span class="text-truncate">Tickets</span>
                            <?php if ($num_active_tickets) { ?>
                                <span class="ms-auto badge text-light" data-bs-toggle="tooltip" title="Open Tickets"><?php echo $num_active_tickets; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/recurring_tickets.php" class="dropdown-item<?php if ($current_page == "recurring_tickets.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-redo-alt"></i></span>
                            <span class="text-truncate">Recurring Tickets</span>
                            <?php if ($num_recurring_tickets) { ?>
                                <span class="ms-auto badge text-light" data-bs-toggle="tooltip" title="Active Recurring Tickets"><?php echo $num_recurring_tickets; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/service_catalog.php" class="dropdown-item<?php if ($current_page == "service_catalog.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-th-large"></i></span>
                            <span class="text-truncate">Request service</span>
                        </a>
                        <a href="/agent/service_catalog_approvals.php" class="dropdown-item<?php if ($current_page == "service_catalog_approvals.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-user-check"></i></span>
                            <span class="text-truncate">Approvals</span>
                        </a>
                        <?php if (lookupUserPermission("module_client") >= 1) { ?>
                        <a href="/agent/workflows.php" class="dropdown-item<?php if ($current_page == "workflows.php" || $current_page == "workflow_run.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-tasks"></i></span>
                            <span class="text-truncate">Workflows</span>
                        </a>
                        <?php } ?>
                        <?php if (lookupUserPermission("module_client") >= 2 && !empty($config_portal_hr_requests)) { ?>
                        <a href="/agent/hr_requests.php" class="dropdown-item<?php if ($current_page == "hr_requests.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-user-clock"></i></span>
                            <span class="text-truncate">HR requests</span>
                        </a>
                        <?php } ?>
                        <?php if (!empty($config_ticket_csat_enable)) { ?>
                        <a href="/agent/csat.php" class="dropdown-item<?php if ($current_page == "csat.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-star"></i></span>
                            <span class="text-truncate">CSAT Ratings</span>
                        </a>
                        <?php } ?>
                        <a href="/agent/mail_requests.php" class="dropdown-item<?php if ($current_page == "mail_requests.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-envelope-open-text"></i></span>
                            <span class="text-truncate">Requests</span>
                            <?php if ($num_mail_requests) { ?>
                                <span class="ms-auto badge text-light" data-bs-toggle="tooltip" title="Unknown-sender emails awaiting review"><?php echo $num_mail_requests; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/problems.php" class="dropdown-item<?php if ($current_page == "problems.php" || $current_page == "problem_details.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-exclamation-circle"></i></span>
                            <span class="text-truncate">Problems</span>
                        </a>
                        <a href="/agent/changes.php" class="dropdown-item<?php if ($current_page == "changes.php" || $current_page == "change_details.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-exchange-alt"></i></span>
                            <span class="text-truncate">Changes</span>
                        </a>
                    </div>
                </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_support") >= 1) { // Work = Projects + Calendar, both Tickets/assets/docs (roles audit P1c) ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['work'] ? ' active' : ''; ?>">
                    <a href="#nav-group-work" class="nav-link dropdown-toggle<?php echo $section_open['work'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-work" aria-expanded="<?php echo $section_open['work'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-calendar-alt"></i></span>
                        <span class="nav-link-title">Work</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['work'] ? ' show' : ''; ?>" id="nav-group-work">
                        <?php if (lookupUserPermission("module_support") >= 1 && $config_module_enable_ticketing == 1) { ?>
                        <a href="/agent/projects.php" class="dropdown-item<?php if ($current_page == "projects.php" || $current_page == "project_details.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-project-diagram"></i></span>
                            <span class="text-truncate">Projects</span>
                            <?php if ($num_active_projects) { ?>
                                <span class="ms-auto badge text-light" data-bs-toggle="tooltip" title="Open Projects"><?php echo $num_active_projects; ?></span>
                            <?php } ?>
                        </a>
                        <?php } ?>
                        <a href="/agent/calendar.php" class="dropdown-item<?php if ($current_page == "calendar.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-calendar-alt"></i></span>
                            <span class="text-truncate">Calendar</span>
                        </a>
                        <?php require_once dirname(__DIR__, 2) . '/includes/todo_functions.php'; if (rivetTodoCanUse() && rivetTodoAvailable($mysqli)) { $todo_overdue = rivetTodoOverdueCount($mysqli, intval($session_user_id)); ?>
                        <a href="/agent/todo.php" class="dropdown-item<?php if ($current_page == "todo.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-check-double"></i></span>
                            <span class="text-truncate">My to-do</span>
                            <?php if ($todo_overdue) { ?>
                                <span class="ms-auto badge text-bg-danger" data-bs-toggle="tooltip" title="Overdue to-dos"><?php echo intval($todo_overdue); ?></span>
                            <?php } ?>
                        </a>
                        <?php } ?>
                    </div>
                </li>
                <?php } ?>

                <?php if (($config_module_enable_itdoc == 1 && lookupUserPermission("module_support") >= 1 && lookupUserPermission("module_credential") >= 1) || ($config_module_enable_kb == 1 && lookupUserPermission("module_kb") >= 1) || ($config_module_enable_itdoc == 1 && lookupUserPermission("module_support") >= 1)) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['knowledge'] ? ' active' : ''; ?>">
                    <a href="#nav-group-knowledge" class="nav-link dropdown-toggle<?php echo $section_open['knowledge'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-knowledge" aria-expanded="<?php echo $section_open['knowledge'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-book"></i></span>
                        <span class="nav-link-title">Knowledge</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['knowledge'] ? ' show' : ''; ?>" id="nav-group-knowledge">
                        <?php if ($config_module_enable_kb == 1 && lookupUserPermission("module_kb") >= 1) { ?>
                        <a href="/agent/kb_articles.php" class="dropdown-item<?php if ($current_page == "kb_articles.php" || $current_page == "kb_article.php" || $current_page == "kb_article_versions.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-book"></i></span>
                            <span class="text-truncate">Knowledge Base</span>
                        </a>
                        <?php } ?>
                        <?php if ($config_module_enable_itdoc == 1 && lookupUserPermission("module_support") >= 1 && lookupUserPermission("module_credential") >= 1) { ?>
                        <a href="/agent/credentials.php" class="dropdown-item<?php if ($current_page == "credentials.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-key"></i></span>
                            <span class="text-truncate">Credentials</span>
                            <?php if ($num_credentials_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_credentials_all; ?></span>
                            <?php } ?>
                        </a>
                        <?php } ?>
                        <?php if ($config_module_enable_itdoc == 1 && lookupUserPermission("module_support") >= 1) { ?>
                        <a href="/agent/printers.php" class="dropdown-item<?php if ($current_page == "printers.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-print"></i></span>
                            <span class="text-truncate">Printers</span>
                            <?php if ($num_printers_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_printers_all; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/network_drives.php" class="dropdown-item<?php if ($current_page == "network_drives.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-hdd"></i></span>
                            <span class="text-truncate">Network Drives</span>
                            <?php if ($num_network_drives_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_network_drives_all; ?></span>
                            <?php } ?>
                        </a>
                        <?php } ?>
                    </div>
                </li>
                <?php } ?>

                <?php if (($config_module_enable_training ?? 0) == 1 && lookupUserPermission("module_training") >= 1) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['training'] ? ' active' : ''; ?>">
                    <a href="#nav-group-training" class="nav-link dropdown-toggle<?php echo $section_open['training'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-training" aria-expanded="<?php echo $section_open['training'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-hard-hat"></i></span>
                        <span class="nav-link-title">Training</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['training'] ? ' show' : ''; ?>" id="nav-group-training">
                        <a href="/agent/training.php" class="dropdown-item<?php if (in_array($current_page, ['training.php', 'training_dashboard.php'], true)) { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-chart-pie"></i></span>
                            <span class="text-truncate">Training overview</span>
                        </a>
                        <a href="/agent/training_courses.php" class="dropdown-item<?php if (in_array($current_page, ['training_courses.php', 'training_course.php', 'training_quiz.php', 'training_preview.php'], true)) { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-graduation-cap"></i></span>
                            <span class="text-truncate">Courses</span>
                            <?php if (!empty($num_training_unpublished)) { ?>
                                <span class="ms-auto badge text-bg-warning" title="Unpublished changes"><?php echo intval($num_training_unpublished); ?></span>
                            <?php } ?>
                        </a>
                        <?php if (lookupUserPermission("module_training") >= 2) { ?>
                        <a href="/agent/training_banks.php" class="dropdown-item<?php if ($current_page == "training_banks.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-layer-group"></i></span>
                            <span class="text-truncate">Question Library</span>
                        </a>
                        <?php } ?>
                        <a href="/agent/training_paths.php" class="dropdown-item<?php if ($current_page == "training_paths.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-route"></i></span>
                            <span class="text-truncate">Learning Paths</span>
                        </a>
                        <a href="/agent/training_assignments.php<?php if (!empty($num_training_overdue) && $num_training_overdue > 0) { echo '?status=overdue'; } ?>" class="dropdown-item<?php if (in_array($current_page, ['training_assignments.php', 'training_rule.php'], true)) { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-tasks"></i></span>
                            <span class="text-truncate">Assignments</span>
                            <?php if (!empty($num_training_overdue) && $num_training_overdue > 0) { ?>
                                <span class="ms-auto badge text-bg-danger" title="Overdue"><?php echo intval($num_training_overdue); ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/training_records.php" class="dropdown-item<?php if (in_array($current_page, ['training_records.php', 'training_record.php', 'training_session.php', 'training_transcript.php'], true)) { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-id-card"></i></span>
                            <span class="text-truncate">Records &amp; sessions</span>
                        </a>
                        <a href="/agent/training_reports.php" class="dropdown-item<?php if (in_array($current_page, ['training_reports.php', 'training_item_analysis.php', 'training_revision_compare.php'], true)) { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-chart-bar"></i></span>
                            <span class="text-truncate">Reports</span>
                        </a>
                        <?php if (lookupUserPermission("module_training") >= 2) { ?>
                        <a href="/agent/training_achievements.php" class="dropdown-item<?php if ($current_page == "training_achievements.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-award"></i></span>
                            <span class="text-truncate">Achievements</span>
                        </a>
                        <a href="/agent/training_cover_library.php" class="dropdown-item<?php if ($current_page == "training_cover_library.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-images"></i></span>
                            <span class="text-truncate">Cover Library</span>
                        </a>
                        <?php } ?>
                        <a href="/agent/training_people.php" class="dropdown-item<?php if ($current_page == "training_people.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-users"></i></span>
                            <span class="text-truncate">People</span>
                        </a>
                        <?php if (lookupUserPermission("module_training_kiosk") >= 1) { ?>
                        <a href="/agent/training_devices.php" class="dropdown-item<?php if (in_array($current_page, ['training_devices.php', 'training_device_setup.php', 'training_device_bulk.php', 'training_device_fleet.php', 'training_device_slips.php', 'training_pin_slips.php'], true)) { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-tablet-alt"></i></span>
                            <span class="text-truncate">Devices &amp; PINs</span>
                        </a>
                        <?php } ?>
                        <?php if (lookupUserPermission("module_training") >= 2) { ?>
                        <a href="/agent/training_locked.php" class="dropdown-item<?php if ($current_page == "training_locked.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-lock"></i></span>
                            <span class="text-truncate">Locked courses</span>
                        </a>
                        <a href="/agent/training_awards.php" class="dropdown-item<?php if ($current_page == "training_awards.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-award"></i></span>
                            <span class="text-truncate">Awarded badges</span>
                        </a>
                        <?php } ?>
                        <?php if (lookupUserPermission("module_training") >= 3 && empty($session_is_admin)) { // Training level 3 without admin (admins keep Admin > Training; their sidebar is unchanged) ?>
                        <a href="/agent/training_settings.php" class="dropdown-item<?php if ($current_page == "training_settings.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-sliders-h"></i></span>
                            <span class="text-truncate">Training settings</span>
                        </a>
                        <?php } ?>
                    </div>
                </li>
                <?php } ?>

                <?php if ($config_module_enable_itdoc == 1 && lookupUserPermission("module_support") < 1 && itflow_can_assets(1)) { // P4: the Assets module alone ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['infrastructure'] ? ' active' : ''; ?>">
                    <a href="#nav-group-infrastructure" class="nav-link dropdown-toggle<?php echo $section_open['infrastructure'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-infrastructure" aria-expanded="<?php echo $section_open['infrastructure'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-server"></i></span>
                        <span class="nav-link-title">Infrastructure</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['infrastructure'] ? ' show' : ''; ?>" id="nav-group-infrastructure">
                        <?php require_once dirname(__DIR__, 2) . '/includes/nav_manifest.php'; foreach (rivetNavSidebarEntries('infrastructure') as $nav_m) { // Assets: one entry (Active / Trash tabs, Source filter) from the RivetCore navigation manifest
                            $nav_m_active = in_array($current_page, $nav_m['pages'], true); ?>
                        <a href="<?php echo nullable_htmlentities($nav_m['url']); ?>" class="dropdown-item<?php echo $nav_m_active ? ' active' : ''; ?>"<?php echo $nav_m_active ? ' aria-current="page"' : ''; ?>>
                            <span class="dropdown-item-icon"><i class="fas <?php echo nullable_htmlentities($nav_m['icon']); ?>"></i></span>
                            <span class="text-truncate"><?php echo nullable_htmlentities($nav_m['label']); ?></span>
                        </a>
                        <?php } ?>
                    </div>
                </li>
                <?php } ?>

                <?php if ($config_module_enable_itdoc == 1 && lookupUserPermission("module_support") >= 1) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['infrastructure'] ? ' active' : ''; ?>">
                    <a href="#nav-group-infrastructure" class="nav-link dropdown-toggle<?php echo $section_open['infrastructure'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-infrastructure" aria-expanded="<?php echo $section_open['infrastructure'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-server"></i></span>
                        <span class="nav-link-title">Infrastructure</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['infrastructure'] ? ' show' : ''; ?>" id="nav-group-infrastructure">
                        <?php require_once dirname(__DIR__, 2) . '/includes/nav_manifest.php'; foreach (rivetNavSidebarEntries('infrastructure') as $nav_m) { // Assets: one entry (Active / Trash tabs, Source filter) from the RivetCore navigation manifest
                            $nav_m_active = in_array($current_page, $nav_m['pages'], true); ?>
                        <a href="<?php echo nullable_htmlentities($nav_m['url']); ?>" class="dropdown-item<?php echo $nav_m_active ? ' active' : ''; ?>"<?php echo $nav_m_active ? ' aria-current="page"' : ''; ?>>
                            <span class="dropdown-item-icon"><i class="fas <?php echo nullable_htmlentities($nav_m['icon']); ?>"></i></span>
                            <span class="text-truncate"><?php echo nullable_htmlentities($nav_m['label']); ?></span>
                        </a>
                        <?php } ?>
                        <a href="/agent/locations.php" class="dropdown-item<?php if ($current_page == "locations.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-map-marker-alt"></i></span>
                            <span class="text-truncate">Locations</span>
                            <?php if ($num_locations_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_locations_all; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/vendors.php" class="dropdown-item<?php if ($current_page == "vendors.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-building"></i></span>
                            <span class="text-truncate">Vendors</span>
                        </a>
                        <a href="/agent/software.php" class="dropdown-item<?php if ($current_page == "software.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-cube"></i></span>
                            <span class="text-truncate">Licenses</span>
                            <?php if ($num_software_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_software_all; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/domains.php" class="dropdown-item<?php if ($current_page == "domains.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-globe"></i></span>
                            <span class="text-truncate">Domains</span>
                            <?php if ($num_domains_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_domains_all; ?></span>
                            <?php } ?>
                        </a>
                        <a href="/agent/certificates.php" class="dropdown-item<?php if ($current_page == "certificates.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-lock"></i></span>
                            <span class="text-truncate">Certificates</span>
                            <?php if ($num_certificates_all) { ?>
                                <span class="ms-auto badge text-light"><?php echo $num_certificates_all; ?></span>
                            <?php } ?>
                        </a>
                        <?php if (lookupUserPermission("module_client") >= 1) { ?>
                        <a href="/agent/price_quotes.php" class="dropdown-item<?php if ($current_page == "price_quotes.php" || $current_page == "price_quote.php") { echo " active"; } ?>">
                            <span class="dropdown-item-icon"><i class="fas fa-file-invoice-dollar"></i></span>
                            <span class="text-truncate">Price Quotes</span>
                        </a>
                        <?php } ?>
                    </div>
                </li>
                <?php } ?>

                <?php if ($config_module_enable_payroll && $session_is_admin) { ?>
                <li class="nav-item<?php if ($current_page == "payroll_periods.php" || $current_page == "payroll_period.php") { echo " active"; } ?>">
                    <a href="/admin/payroll_periods.php" class="nav-link">
                        <span class="nav-link-icon"><i class="fas fa-money-check"></i></span>
                        <span class="nav-link-title">Payroll</span>
                    </a>
                </li>
                <?php } ?>

                <?php $nav_intune = $config_module_enable_intune && lookupUserPermission("module_client") >= 1; // roles audit P1i ?>
                <?php $nav_mdm = false; try { $nav_mdm = lookupUserPermission("module_client") >= 1 && \ITFlow\Integrations\ManageEngine\MdmClientFactory::isEnabled($mysqli); } catch (\Throwable $e) { $nav_mdm = false; } // ManageEngine MDM: only while switched on ?>
                <?php if (($config_module_enable_rmm && lookupUserPermission("module_rmm") >= 1) || $nav_intune || $nav_mdm) { ?>
                <li class="nav-item dropdown mt-2<?php echo $section_open['endpoint'] ? ' active' : ''; ?>">
                    <a href="#nav-group-endpoints" class="nav-link dropdown-toggle<?php echo $section_open['endpoint'] ? ' show' : ''; ?>" data-if-toggle="submenu" role="button" aria-controls="nav-group-endpoints" aria-expanded="<?php echo $section_open['endpoint'] ? 'true' : 'false'; ?>">
                        <span class="nav-link-icon"><i class="fas fa-desktop"></i></span>
                        <span class="nav-link-title">Managed devices</span>
                    </a>
                    <div class="dropdown-menu<?php echo $section_open['endpoint'] ? ' show' : ''; ?>" id="nav-group-endpoints">
                        <?php
                        // Managed devices, grouped. Every page stays reachable in two clicks (open the section, open the group); the group with the current page
                        // is open, the others remember their state in this browser (js below). Permission and module-off hiding is exactly the old rules.
                        $nav_ep = ['overview' => [], 'devices' => [], 'automation' => [], 'patching' => [], 'settings' => []];
                        require_once dirname(__DIR__, 2) . '/includes/nav_manifest.php';
                        $nav_moved = rivetNavMigratedPages(); // pages of entries drawn from the navigation manifest: the old lists leave them out
                        $nav_add = static function (string $g, string $href, string $label, string $icon, array $pages) use (&$nav_ep, $nav_moved): void { if (isset($nav_moved[basename($href)])) { return; } $nav_ep[$g][] = [$href, $label, $icon, $pages]; };
                        $nav_rmm_on = $config_module_enable_rmm && lookupUserPermission("module_rmm") >= 1;
                        if ($nav_rmm_on) {
                            $nav_add('overview', '/agent/rmm_dashboard.php', 'RMM Dashboard', 'fa-tachometer-alt', ['rmm_dashboard.php']);
                        }
                        if ($nav_rmm_on) {
                            require_once dirname(__DIR__, 2) . '/includes/rmm_bootstrap.php';
                            if (rivetRmmEnabled($mysqli)) { // the agent module's state file: no query
                                $nav_add('overview', '/agent/rmm_fleet.php', 'Agent Fleet', 'fa-satellite', ['rmm_fleet.php']);
                                require_once dirname(__DIR__, 2) . '/includes/rmm_installer.php';
                                if (rivetRmmInstallerAllowed($mysqli, (int) $session_user_id)) { $nav_add('devices', '/agent/rmm_add_device.php', 'Add device', 'fa-plus-circle', ['rmm_add_device.php']); }
                                $nav_add('devices', '/agent/rmm_groups.php', 'Device groups', 'fa-layer-group', ['rmm_groups.php']);
                                $nav_add('devices', '/agent/rmm_device_approvals.php', 'Device approvals', 'fa-user-clock', ['rmm_device_approvals.php']);   // no count badge: the count is not in the state file and the menu is built on every page
                                $nav_group_of = ['policies' => 'automation', 'scripts' => 'automation', 'alerting' => 'automation', 'logs' => 'automation', 'patching' => 'patching', 'software' => 'patching', 'hypervisor' => 'devices'];
                                foreach (rivetRmmAutoNav((int) $session_user_id) as $nav_auto) { // policies / scripts / patching / software / hypervisor sub-switches (state file; no query)
                                    if ($nav_auto['href'] === '/agent/rmm_script_library.php') { $nav_scripts_unified = true; } // the one Scripts entry (library + legacy tabs)
                                    if ($nav_auto['href'] === '/agent/rmm_agent_alerts.php') { continue; } // merged into the one Alerts item
                                    $g = $nav_group_of[$nav_auto['group']] ?? 'automation';
                                    if ($nav_auto['href'] === '/agent/rmm_fields.php' || $nav_auto['href'] === '/agent/rmm_logs.php') { $g = 'settings'; }
                                    if ($nav_auto['href'] === '/agent/rmm_approvals.php') { $g = 'devices'; } // the queue people with approval rights work from sits with the devices, not buried under Automation
                                    $nav_add($g, $nav_auto['href'], $nav_auto['label'], $nav_auto['icon'], $nav_auto['pages']);
                                }
                            }
                            $nav_add('devices', '/agent/rmm_assets.php', 'Assets', 'fa-desktop', ['rmm_assets.php', 'rmm_asset.php']);
                            if (itflow_can_assets(3)) { $nav_add('devices', '/agent/asset_trash.php', 'Asset Trash', 'fa-trash', ['asset_trash.php']); }
                            if (empty($nav_scripts_unified)) { $nav_add('automation', '/agent/rmm_scripts.php', 'Scripts', 'fa-code', ['rmm_scripts.php']); }
                            $nav_add('automation', '/agent/rmm_checks.php', 'Check Policies', 'fa-heartbeat', ['rmm_checks.php']);
                            $nav_add('devices', '/agent/network.php', 'Network', 'fa-network-wired', ['network.php', 'firewalls.php']);
                        }
                        if ($nav_mdm) { $nav_add('devices', '/agent/mdm_devices.php', 'Mobile devices', 'fa-tablet-alt', ['mdm_devices.php']); }
                        if ($nav_intune) { $nav_add('devices', '/agent/intune_devices.php', 'Intune Devices', 'fa-laptop', ['intune_devices.php']); }
                        foreach (rivetNavSidebarEntries('endpoints') as $nav_m) { // entries drawn from the RivetCore navigation manifest (includes/nav_manifest.php)
                            $nav_m_active = in_array($current_page, $nav_m['pages'], true); ?>
                        <a href="<?php echo nullable_htmlentities($nav_m['url']); ?>" class="dropdown-item<?php echo $nav_m_active ? ' active' : ''; ?>"<?php echo $nav_m_active ? ' aria-current="page"' : ''; ?>>
                            <span class="dropdown-item-icon"><i class="fas <?php echo nullable_htmlentities($nav_m['icon']); ?>"></i></span>
                            <span class="text-truncate"><?php echo nullable_htmlentities($nav_m['label']); ?></span>
                        </a>
                        <?php }
                        $nav_titles = ['overview' => 'Overview', 'devices' => 'Devices', 'automation' => 'Automation', 'patching' => 'Patching & software', 'settings' => 'Settings & logs'];
                        foreach ($nav_ep as $gk => $items) {
                            if (!$items) { continue; }
                            $g_active = false;
                            foreach ($items as $it) { if (in_array($current_page, $it[3], true)) { $g_active = true; } }
                            ?>
                        <details class="nav-subgroup" data-nav-group="endpoint-<?php echo $gk; ?>"<?php echo ($g_active || $gk === 'overview') ? ' open' : ''; ?>>
                            <summary class="nav-subgroup-title"><span><?php echo nullable_htmlentities($nav_titles[$gk]); ?></span><i class="fas fa-chevron-down nav-subgroup-chevron" aria-hidden="true"></i></summary>
                            <?php foreach ($items as [$it_href, $it_label, $it_icon, $it_pages]) { ?>
                            <a href="<?php echo nullable_htmlentities($it_href); ?>" class="dropdown-item<?php if (in_array($current_page, $it_pages, true)) { echo ' active'; } ?>">
                                <span class="dropdown-item-icon"><i class="fas <?php echo nullable_htmlentities($it_icon); ?>"></i></span>
                                <span class="text-truncate"><?php echo nullable_htmlentities($it_label); ?></span>
                            </a>
                            <?php } ?>
                        </details>
                        <?php } ?>
                        <script nonce="<?php echo htmlspecialchars($csp_nonce ?? ''); ?>">
                        (function () {
                            document.querySelectorAll('details.nav-subgroup[data-nav-group]').forEach(function (d) {
                                var k = 'rivetit.nav.' + d.getAttribute('data-nav-group');
                                try { var v = localStorage.getItem(k); if (v === '1' && !d.hasAttribute('data-keep')) { d.open = true; } else if (v === '0' && !d.querySelector('.dropdown-item.active')) { d.open = false; } } catch (e) {}
                                d.addEventListener('toggle', function () { try { localStorage.setItem(k, d.open ? '1' : '0'); } catch (e) {} });
                            });
                        })();
                        </script>
                    </div>
                </li>
                <?php } ?>

                <?php require_once dirname(__DIR__, 2) . '/includes/nav_manifest.php';
                // Security (RivetCore rc.86): drawn from the navigation manifest only while the switches are on, the user holds security.view and a page is available.
                foreach (rivetNavSidebarEntries('security') as $nav_m) {
                    $nav_m_active = in_array($current_page, $nav_m['pages'], true); ?>
                <li class="nav-item mt-2<?php echo $nav_m_active ? ' active' : ''; ?>">
                    <a href="<?php echo nullable_htmlentities($nav_m['url']); ?>" class="nav-link<?php echo $nav_m_active ? ' active' : ''; ?>"<?php echo $nav_m_active ? ' aria-current="page"' : ''; ?>>
                        <span class="nav-link-icon"><i class="fas <?php echo nullable_htmlentities($nav_m['icon']); ?>"></i></span>
                        <span class="nav-link-title"><?php echo nullable_htmlentities($nav_m['label']); ?></span>
                    </a>
                </li>
                <?php } ?>

                <?php // Managers have no Administration menu: their one entry there, Configuration management, is drawn here.
                foreach (empty($session_is_admin) ? rivetNavSidebarEntries('administration') : [] as $nav_m) {
                    if ($nav_m['id'] !== 'configuration') { continue; }
                    $nav_m_active = in_array($current_page, $nav_m['pages'], true); ?>
                <li class="nav-item<?php echo $nav_m_active ? ' active' : ''; ?>">
                    <a href="<?php echo nullable_htmlentities($nav_m['url']); ?>" class="nav-link<?php echo $nav_m_active ? ' active' : ''; ?>"<?php echo $nav_m_active ? ' aria-current="page"' : ''; ?>>
                        <span class="nav-link-icon"><i class="fas fa-clipboard-check"></i></span>
                        <span class="nav-link-title">Security config</span>
                    </a>
                </li>
                <?php } ?>

                <?php if (!empty($config_comet_enabled) && lookupUserPermission("module_rmm") >= 1) { ?>
                <li class="nav-item mt-3<?php if ($current_page == 'backups.php') { echo ' active'; } ?>">
                    <a href="/agent/backups.php" class="nav-link<?php if ($current_page == 'backups.php') { echo ' active'; } ?>">
                        <span class="nav-link-icon"><i class="fas fa-cloud-upload-alt"></i></span>
                        <span class="nav-link-title">Backups</span>
                    </a>
                </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_client") >= 1) { ?>
                <li class="nav-item mt-3">
                    <a href="/agent/contacts.php" class="nav-link">
                        <span class="nav-link-icon"><i class="fas fa-users"></i></span>
                        <span class="nav-link-title">People</span>
                        <i class="fas fa-angle-right ms-auto"></i>
                    </a>
                </li>
                <?php } ?>

                <?php if (lookupUserPermission("module_reporting") >= 1) { ?>
                    <li class="nav-item<?php echo (lookupUserPermission("module_client") >= 1) ? '' : ' mt-3'; ?><?php if ($in_reports_section) { echo " active"; } ?>">
                        <a href="/agent/reports/" class="nav-link<?php if ($in_reports_section) { echo " active"; } ?>">
                            <span class="nav-link-icon"><i class="fas fa-chart-line"></i></span>
                            <span class="nav-link-title">Reports</span>
                            <i class="fas fa-angle-right ms-auto"></i>
                        </a>
                    </li>
                <?php } ?>

                <?php
                // Custom links are IT links (docs sites, Odoo, ...): hidden from module-only (limited) logins,
                // shown to everyone else as before (roles audit P1i; per-link visibility would need a column).
                $sql_custom_links = $nav_limited ? false : mysqli_query($mysqli, "SELECT * FROM custom_links WHERE custom_link_location = 1 AND custom_link_archived_at IS NULL
                    ORDER BY custom_link_order ASC, custom_link_name ASC"
                );

                while ($sql_custom_links && $row = mysqli_fetch_assoc($sql_custom_links)) {
                    $custom_link_name = nullable_htmlentities($row['custom_link_name']);
                    $custom_link_uri = sanitize_url($row['custom_link_uri']);
                    $custom_link_icon_class = itflow_nav_icon_class($row['custom_link_icon']);
                    $custom_link_new_tab = intval($row['custom_link_new_tab']);
                    if ($custom_link_new_tab == 1) {
                        $target = "target='_blank' rel='noopener noreferrer'";
                    } else {
                        $target = "";
                    }

                    ?>

                <li class="nav-item<?php if ($current_page == basename($custom_link_uri)) { echo " active"; } ?>">
                    <a href="<?php echo $custom_link_uri; ?>" <?php echo $target; ?> class="nav-link<?php if ($current_page == basename($custom_link_uri)) { echo " active"; } ?>">
                        <span class="nav-link-icon"><i class="fas <?php echo $custom_link_icon_class; ?>"></i></span>
                        <span class="nav-link-title"><?php echo $custom_link_name; ?></span>
                        <i class="fas fa-angle-right ms-auto"></i>
                    </a>
                </li>

                <?php } ?>

            </ul>
            <div class="mb-3"></div>
        </div>
        <!-- /.navbar-collapse -->

    </div>
</aside>
