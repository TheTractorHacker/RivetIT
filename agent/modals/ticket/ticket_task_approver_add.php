<?php

require_once '../../../includes/modal_header.php';

$task_id = intval($_GET['id']);

require_once '../../../includes/project_tasks.php';

// IT-RT2: department from the task's ticket AND project (a project-only task has no ticket)
$ctx = taskEnforceAccess($mysqli, $task_id);
if (!$ctx) {
    flash_alert("That task no longer exists", 'error');
    redirect();
}
$row = $ctx['row'];
$client_id = $ctx['client_id'];
$task_name = nullable_htmlentities($row['task_name']);

// IT-RT6: which department approvals could reach anybody (the same rule agent/post/task.php enforces): technical / billing contacts need the ticket's own department
// (a global ticket has none); "ticket contact" needs a ticket with a contact (a project-only task has neither)
$ap_ticket_id = intval($row['task_ticket_id'] ?? 0);
$ap_contacts_client = $ap_ticket_id > 0 ? intval($row['ticket_client_id'] ?? 0) : intval($client_id);
$ap_cid = 0;
if ($ap_ticket_id > 0) {
    $ap_cr = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_contact_id FROM tickets WHERE ticket_id = $ap_ticket_id LIMIT 1"));
    $ap_cid = intval($ap_cr['ticket_contact_id'] ?? 0);
}
// IT-RT8: the same reachability the save handler enforces (flagged or primary contacts with a valid e-mail)
$ap_contact_ok = $ap_cid > 0 && taskClientApprovalReachable($mysqli, 'any', 0, $ap_cid, $ap_ticket_id > 0);
$ap_can_tech = taskClientApprovalReachable($mysqli, 'technical', $ap_contacts_client, $ap_cid, $ap_ticket_id > 0);
$ap_can_bill = taskClientApprovalReachable($mysqli, 'billing', $ap_contacts_client, $ap_cid, $ap_ticket_id > 0);
$ap_can_dept = $ap_can_tech || $ap_can_bill;
// IT-RT16: asking a customer's sign-off is a level-3 action (agent/post/task.php refuses it below that): the option is not offered to a level-2 user
$ap_level3 = lookupUserPermission('module_support') >= 3;

// IT-RT17: the asker is SHOWN who a department sign-off would reach (name, e-mail, roles, how it arrives, who last changed the contact and when) before it is asked, and confirms the list
$ap_review = [];
if ($ap_level3) {
    foreach (['any', 'technical', 'billing'] as $ap_t) {
        $ap_set = taskClientApprovalRecipientSet($mysqli, $ap_t, $ap_contacts_client, $ap_cid, $ap_ticket_id > 0);
        $ap_review[$ap_t] = ['rows' => taskApprovalRecipientReview($mysqli, $ap_set, $ap_cid), 'digest' => taskApprovalRecipientDigest($ap_set)];
    }
}
$ap_type_label = ['any' => 'Ticket contact', 'technical' => 'Technical contacts', 'billing' => 'Billing contacts'];

// Generate the HTML form content using output buffering.
ob_start();

?>

    <div class="modal-header bg-dark">
        <h5 class="modal-title"><i class="fa fa-fw fa-shield-alt me-2"></i>New approver for task <?=$task_name?></h5>
        <button type="button" class="close text-white" data-bs-dismiss="modal">
            <span>&times;</span>
        </button>
    </div>
    <form action="post.php" method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
        <input type="hidden" name="task_id" value="<?php echo $task_id; ?>">

        <div class="modal-body">

            <div class="form-group">
                <label>Approval scope <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-layer-group"></i></span>
                    </div>
                    <select class="form-control" name="approval_scope" id="approval_scope" required>
                        <option value="">Select scope...</option>
                        <option value="internal">Internal</option>
                        <?php if ($ap_level3 && ($ap_can_dept || $ap_contact_ok)) { ?><option value="client">Department</option><?php } ?>
                    </select>
                </div>
            </div>


            <div class="form-group d-none" id="approval_type_wrapper">
                <label>Who can approve? <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-user-check"></i></span>
                    </div>
                    <select class="form-control" name="approval_type" id="approval_type" required>
                        <!-- JS -->
                    </select>
                </div>
            </div>


            <div class="form-group d-none" id="specific_user_wrapper">
                <label>Select specific internal approver <strong class="text-danger">*</strong></label>
                <div class="input-group">
                    <div class="input-group-prepend">
                        <span class="input-group-text"><i class="fa fa-fw fa-user-circle"></i></span>
                    </div>
                    <select class="form-control select2" name="approval_required_user_id" id="specific_user_select">
                        <option value="">Select user...</option>
                    </select>
                </div>
            </div>


            <?php foreach ($ap_review as $ap_t => $ap_r) { ?>
                <input type="hidden" name="recipients_digest_<?= $ap_t ?>" value="<?= htmlspecialchars($ap_r['digest']) ?>" disabled>
                <div class="d-none ap-review" data-type="<?= $ap_t ?>">
                    <p class="mb-1"><strong>This sign-off (<?= htmlspecialchars($ap_type_label[$ap_t]) ?>) reaches:</strong></p>
                    <?php if (!$ap_r['rows']) { ?><p class="text-muted">Nobody.</p><?php } else { ?>
                    <div class="table-responsive"><table class="table table-sm table-bordered mb-2">
                        <thead><tr><th>Contact</th><th>E-mail</th><th>Roles</th><th>Arrives</th><th>Last changed</th></tr></thead>
                        <tbody>
                        <?php foreach ($ap_r['rows'] as $rr) { ?>
                            <tr>
                                <td><?= nullable_htmlentities($rr['contact_name']) ?></td>
                                <td><?= nullable_htmlentities($rr['contact_email']) ?></td>
                                <td><?= nullable_htmlentities(implode(' / ', array_filter([$rr['primary'] ? 'primary' : '', $rr['technical'] ? 'technical' : '', $rr['billing'] ? 'billing' : '']))) ?: '-' ?></td>
                                <td><?= $rr['mail'] ? 'e-mail link' : 'portal only' ?><?= !empty($rr['has_login']) ? ' + portal login' : '' ?></td>
                                <td><?= nullable_htmlentities(($rr['last_by'] !== '' ? $rr['last_by'] . ', ' : '') . $rr['last_at']) ?>
                                    <?php if (!empty($rr['unvetted'])) { ?><br><span class="badge bg-danger">not vetted: <?= nullable_htmlentities($rr['unvetted_reason']) ?>. The sign-off is refused until a level-3 user opens the contact, checks the address and saves it.</span><?php } ?>
                                    <?php if (!empty($rr['last_below3'])) { ?><br><span class="badge bg-warning text-dark">changed by a user below level 3: check the address</span><?php } ?>
                                    <?php if (!empty($rr['agent_below3'])) { ?><br><span class="badge bg-danger">this address belongs to an agent below level 3: the sign-off cannot be saved</span><?php } ?>
                                    <?php if (!empty($rr['is_ticket_contact'])) { ?><br><span class="badge bg-secondary">ticket contact (set on the ticket, not vetted here)</span><?php } ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table></div>
                    <?php } ?>
                </div>
            <?php } ?>
            <div class="form-check d-none" id="recipients_confirm_wrapper">
                <input class="form-check-input" type="checkbox" name="recipients_confirm" id="recipients_confirm" value="1">
                <label class="form-check-label" for="recipients_confirm">I have checked this list: these people may sign this off for the customer.</label>
            </div>
            <input type="hidden" name="recipients_digest" id="recipients_digest" value="">

        </div>

        <div class="modal-footer">
            <button type="submit" name="add_ticket_task_approver" class="btn btn-primary text-bold"><i class="fa fa-check me-2"></i>Save</button>
            <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
        </div>

    </form>


<!-- JS to make the correct boxes appear depending on if internal/client approval) -->
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
    $('#approval_scope').on('change', function() {
        const scope = $(this).val();
        const typeSelect = $('#approval_type');
        const wrapper = $('#approval_type_wrapper');

        typeSelect.empty();
        $('#specific_user_wrapper').addClass('d-none');

        if (!scope) {
            wrapper.addClass('d-none');
            return;
        }

        wrapper.removeClass('d-none');

        if (scope === 'internal') {
            typeSelect.append('<option value="">Select...</option>');
            typeSelect.append('<option value="any">Any internal reviewer</option>');
            typeSelect.append('<option value="specific">Specific agent</option>');
        }

        if (scope === 'client') {
            typeSelect.append('<option value="">Select...</option>');
            <?php if ($ap_contact_ok) { ?>typeSelect.append('<option value="any">Ticket contact</option>');<?php } ?>
            <?php if ($ap_can_tech) { ?>typeSelect.append('<option value="technical">Technical contacts</option>');<?php } ?>
            <?php if ($ap_can_bill) { ?>typeSelect.append('<option value="billing">Billing contacts</option>');<?php } ?>
        }
    });

    // IT-RT17: the recipient list of the chosen department type, and the confirmation (required by the server)
    function showRecipients() {
        const type = $('#approval_type').val();
        const scope = $('#approval_scope').val();
        $('.ap-review').addClass('d-none');
        const box = $('#recipients_confirm_wrapper');
        if (scope === 'client' && type) {
            $('.ap-review[data-type="' + type + '"]').removeClass('d-none');
            $('#recipients_digest').val($('input[name="recipients_digest_' + type + '"]').val());
            box.removeClass('d-none');
            $('#recipients_confirm').prop('required', true);
        } else {
            box.addClass('d-none');
            $('#recipients_confirm').prop({required: false, checked: false});
            $('#recipients_digest').val('');
        }
    }
    $('#approval_scope, #approval_type').on('change', showRecipients);

    // Specific user (internal only for now)
    $('#approval_type').on('change', function() {
        const type = $(this).val();
        const scope = $('#approval_scope').val();
        const userSelect = $('#specific_user_select');

        if (type !== 'specific' || scope !== 'internal') {
            $('#specific_user_wrapper').addClass('d-none');
            return;
        }

        $('#specific_user_wrapper').removeClass('d-none');
        userSelect.empty().append('<option value="">Loading...</option>');

        $.getJSON('ajax.php?get_internal_users=true&task_id=<?= intval($task_id) ?>', function(data) {
            userSelect.empty().append('<option value="">Select user...</option>');
            data.users.forEach(function(u) {
                userSelect.append(`<option value="${u.user_id}">${u.user_name}</option>`);
            });
        });
    });

</script>

<?php

require_once '../../../includes/modal_footer.php';
