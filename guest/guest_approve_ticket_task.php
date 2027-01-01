<?php

require_once "includes/inc_all_guest.php";
require_once __DIR__ . '/../includes/portal_approval_guard.php';   // IT-RT16

//Initialize the HTML Purifier to prevent XSS
require_once "../plugins/htmlpurifier/HTMLPurifier.standalone.php";
require_once "../plugins/htmlpurifier/rivet_html_policy.php";

$purifier_config = HTMLPurifier_Config::createDefault();

rivet_html_policy_apply($purifier_config, 'strict');
$purifier_config->set('Cache.DefinitionImpl', null); // Disable cache by setting a non-existent directory or an invalid one
$purifier_config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);
$purifier = new HTMLPurifier($purifier_config);

if (!isset($_GET['task_approval_id'], $_GET['url_key'])) {
    echo "<br><h2>Oops, something went wrong! Please raise a ticket if you believe this is an error.</h2>";
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit();
}

// Company info
$company_sql_row = mysqli_fetch_assoc(mysqli_query($mysqli, "
    SELECT
        company_phone,
        company_phone_country_code,
        company_website
    FROM
        companies,
        settings
    WHERE
        companies.company_id = settings.company_id
        AND companies.company_id = 1"
));

$company_phone_country_code = nullable_htmlentities($company_sql_row['company_phone_country_code']);
$company_phone = nullable_htmlentities(formatPhoneNumber($company_sql_row['company_phone'], $company_phone_country_code));
$company_website = nullable_htmlentities($company_sql_row['company_website']);

$approval_id = intval($_GET['task_approval_id']);
$url_key = sanitizeInput($_GET['url_key']);

$task_row = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT * FROM task_approvals
        LEFT JOIN tasks ON approval_task_id = task_id
        LEFT JOIN tickets on task_ticket_id = ticket_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
    WHERE approval_id = $approval_id AND " . guestApprovalKeyCondition($mysqli, $url_key) . " AND approval_scope = 'client'
    LIMIT 1"
));

if (!$task_row) {
    // Invalid
    echo "<br><h2>Oops, something went wrong! Please raise a ticket if you believe this is an error.</h2>";
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
    exit();
}


$task_id = intval($task_row['task_id']);
$task_name = nullable_htmlentities($task_row['task_name']);
$approval_scope = nullable_htmlentities($task_row['approval_scope']);
$approval_type = nullable_htmlentities($task_row['approval_type']);
$approval_status = nullable_htmlentities($task_row['approval_status']);

$ticket_prefix = nullable_htmlentities($task_row['ticket_prefix']);
$ticket_number = intval($task_row['ticket_number']);
$ticket_status = nullable_htmlentities($task_row['ticket_status_name']);
$ticket_priority = nullable_htmlentities($task_row['ticket_priority']);
$ticket_subject = nullable_htmlentities($task_row['ticket_subject']);
$ticket_details = $purifier->purify($task_row['ticket_details']);

// IT-RT11: an answered approval's link no longer shows the ticket (its subject and details): the link was e-mailed, it is unauthenticated, and the ticket may have moved on to
// another department or contact since. Only a pending approval needs the ticket's content to be decided.
if ($approval_status !== 'pending') {
    $ticket_subject = '(shown only while the approval is pending)';
    $ticket_status = '';
    $ticket_priority = '';
    $ticket_details = '';
}

?>

    <div class="card mt-3">
        <div class="card-header bg-dark text-center">
            <h4 class="mt-1 text-white">
                <?php echo $ticket_number > 0 ? 'Task Approval for Ticket ' . $ticket_prefix . $ticket_number : 'Task Approval: ' . $task_name; ?><?php /* IT-RT8: a project-only task has no ticket */ ?>
            </h4>
        </div>

        <div class="card-body prettyContent">
            <?php if ($ticket_number > 0) { /* IT-RT12: a project-only task has no ticket: no empty Subject / State / Priority block */ ?>
            <h5><strong>Subject:</strong> <?php echo $ticket_subject ?></h5>
            <p>
                <strong>State:</strong> <?php echo $ticket_status ?>
                <br>
                <strong>Priority:</strong> <?php echo $ticket_priority ?>
                <br>
            </p>
            <?php echo $ticket_details ?>
            <hr>
            <?php } ?>
            <h5>Task Approval</h5>
            <p>
                <strong>Task Name: </strong><?= ucfirst($task_name); ?>
                <br>
                <strong>Scope/Type:</strong> <?= ucfirst($approval_scope) . " - " . ucfirst($approval_type)?>
                <br>
                <strong>Status:</strong> <?= ucfirst($approval_status)?>
                <br>
                <?php
                // IT-RT16: the same answer rule as guest_post.php: no button for a link that would be refused (the recipient changed, or a technician asked the sign-off)
                $guest_refusal = $approval_status == 'pending' ? clientApprovalAnswerReason($mysqli, $task_row, 'guest', ['recipient_key' => (string) $_GET['url_key']]) : '';
                if ($approval_status == 'pending' && $guest_refusal !== '') { ?>
                    <strong>Action: </strong>This approval cannot be answered from this link. Please contact us.
                <?php } elseif ($approval_status == 'pending') { ?>
                    <strong>Action: </strong>
                    <form action="guest_post.php" method="post" class="d-inline">
                        <input type="hidden" name="approval_id" value="<?= $approval_id ?>">
                        <input type="hidden" name="approval_url_key" value="<?= nullable_htmlentities($_GET['url_key']) ?>">
                        <button type="submit" name="approve_ticket_task" value="<?= $task_id ?>" class="btn btn-success btn-sm">Approve Task</button>
                    </form>
                <?php } ?>
            </p>

        </div>
    </div>

    <hr>

    <div class="card-footer">
        <?php echo "<i class='fas fa-phone fa-fw me-2'></i>$company_phone | <i class='fas fa-globe fa-fw me-2 ms-2'></i>$company_website"; ?>
    </div>

<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/footer.php';
