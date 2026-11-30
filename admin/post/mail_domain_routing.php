<?php
declare(strict_types=1);

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/*
 * Mail domain routing allow list (IT-DS-27). Loaded by admin/post.php for administrators when the referring page is mail_domain_routing.php.
 */
require_once __DIR__ . '/../../includes/mail_routing_guard.php';

if (isset($_POST['add_mail_domain_routing'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceAdminPermission();

    $client_id = intval($_POST['routing_client_id'] ?? 0);
    $domain = strtolower(trim((string) ($_POST['routing_domain'] ?? '')));
    $domain = preg_replace('~^.*@~', '', $domain);            // accept "user@example.com"
    $domain = rtrim((string) $domain, '.');

    $valid = strlen($domain) <= 190 && preg_match('/^(?=.{1,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain);
    $client = $client_id > 0 ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_id = $client_id AND client_archived_at IS NULL")) : null;

    if (!$client) {
        flash_alert('Choose a department.', 'error');
    } elseif (!$valid) {
        flash_alert('That is not a valid domain name.', 'error');
    } elseif (mailDomainIsFreeProvider($domain)) {
        flash_alert('Public mail providers cannot be used for routing: anyone can have an address there.', 'error');
    } else {
        $domain_esc = mysqli_real_escape_string($mysqli, $domain);
        mysqli_query($mysqli, "INSERT IGNORE INTO mail_domain_routing (routing_client_id, routing_domain, routing_created_by) VALUES ($client_id, '$domain_esc', " . intval($session_user_id) . ")");
        if (mysqli_affected_rows($mysqli) === 1) {
            logAction("Mail Routing", "Create", "$session_name allowed mail from unknown senders at $domain to be filed into department " . $client['client_name'], $client_id);
            flash_alert("Mail from <strong>" . nullable_htmlentities($domain) . "</strong> is now filed into <strong>" . nullable_htmlentities($client['client_name']) . "</strong>");
        } else {
            flash_alert('That department and domain are already listed.', 'warning');
        }
    }

    redirect();
}

if (isset($_POST['remove_mail_domain_routing'])) {

    validateCSRFToken($_POST['csrf_token']);
    enforceAdminPermission();

    $routing_id = intval($_POST['routing_id'] ?? 0);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT routing_client_id, routing_domain FROM mail_domain_routing WHERE routing_id = $routing_id"));
    if ($row) {
        mysqli_query($mysqli, "DELETE FROM mail_domain_routing WHERE routing_id = $routing_id");
        logAction("Mail Routing", "Delete", "$session_name removed mail domain routing for " . $row['routing_domain'], intval($row['routing_client_id']));
        flash_alert('Mail domain routing removed', 'error');
    }

    redirect();
}
