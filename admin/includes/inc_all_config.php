<?php
/*
 * Page shell of Administration > Configuration management. Administrators get the Administration shell; a manager (includes/security_roles_guard.php) gets the
 * same pages in the agent shell, so no other Administration page or menu opens to them. Anyone else is refused.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
if (!empty($session_is_admin)) {
    require_once __DIR__ . '/inc_all_admin.php';
    return;
}
ob_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/page_title.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_roles_guard.php';
if (!rivetSecConfigAllowed($mysqli, (int) $session_user_id)) {
    itflow_render_denied('Configuration management is for administrators and managers.', "You don't have access to this page");
}
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/header.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/top_nav.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/agent/includes/get_side_nav_counts.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/agent/includes/side_nav.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/inc_wrapper.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/inc_alert_feedback.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/filter_header.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/app_version.php';
