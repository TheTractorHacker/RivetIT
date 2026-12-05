<?php if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }   // IT-RT-IT-TENANT-11: a template included by a page, never a request target ?>
<div class="modal" id="editTicketTemplateModal" tabindex="-1">

    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fa fa-fw fa-life-ring me-2"></i>Editing Ticket Template: <?php echo $ticket_template_name; ?></h5>
                <button type="button" class="close text-white" data-bs-dismiss="modal">
                    <span>&times;</span>
                </button>
            </div>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="ticket_template_id" value="<?php echo $ticket_template_id; ?>">

                <div class="modal-body">

                    <div class="form-group">
                        <label>Template Name <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-life-ring"></i></span>
                            </div>
                            <input type="text" class="form-control" name="name" maxlength="200" value="<?php echo $ticket_template_name; ?>" placeholder="Template name" required autofocus>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Subject</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-angle-right"></i></span>
                            </div>
                            <input type="text" class="form-control" name="subject" maxlength="500" value="<?php echo $ticket_template_subject; ?>" placeholder="Subject">
                        </div>
                    </div>

                    <div class="form-group">
                        <textarea class="form-control tinymceTicket" name="details"><?php echo $ticket_template_details; ?></textarea>
                    </div>

                    <div class="form-group">
                        <label>Description</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-angle-right"></i></span>
                            </div>
                            <input type="text" class="form-control" name="description" value="<?php echo $ticket_template_description; ?>" placeholder="Short description">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Worksheet <span class="text-muted small">(added to every ticket made from this template)</span></label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-clipboard-list"></i></span>
                            </div>
                            <select class="form-control select2" name="worksheet_template_id">
                                <option value="0">- None -</option>
                                <?php $ws_r = @mysqli_query($mysqli, "SELECT ticket_template_worksheet_id FROM ticket_templates WHERE ticket_template_id = " . intval($ticket_template_id)); $ws_sel = $ws_r ? intval((mysqli_fetch_row($ws_r)[0] ?? 0)) : 0; $ws_q = mysqli_query($mysqli, "SELECT worksheet_template_id, worksheet_template_name FROM worksheet_templates WHERE worksheet_template_archived_at IS NULL ORDER BY worksheet_template_name ASC"); while ($ws = mysqli_fetch_assoc($ws_q)) { ?>
                                    <option value="<?= intval($ws['worksheet_template_id']) ?>"<?= $ws_sel === intval($ws['worksheet_template_id']) ? ' selected' : '' ?>><?= nullable_htmlentities($ws['worksheet_template_name']) ?></option>
                                <?php } ?>
                            </select>
                        </div>
                    </div>

                </div>
                <div class="modal-footer">
                    <button type="submit" name="edit_ticket_template" class="btn btn-primary text-bold"><i class="fa fa-check me-2"></i>Save</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
