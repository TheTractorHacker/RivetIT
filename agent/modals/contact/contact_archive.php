<?php if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }   // IT-RT-IT-TENANT-11: a template included by a page, never a request target ?>
<div class="modal" id="archiveContactModal<?php echo $contact_id; ?>" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fa fa-fw fa-archive me-2"></i>Archiving contact: <strong><?php echo $contact_name; ?></strong></h5>
                <button type="button" class="close text-white" data-bs-dismiss="modal">
                    <span>&times;</span>
                </button>
            </div>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="contact_id" value="<?php echo $contact_id; ?>">
                <div class="modal-body">

                    <div class="alert alert-warning">
                        Department Portal Access will be revoked upon archiving
                    </div>

                    <label>Unassign:</label>

                    <div class="form-group">
                        <div class="form-check form-check">
                            <input type="checkbox" class="form-check-input" id="unassignAssetsCheckbox<?php echo $contact_id; ?>" name="unassign_assets" value="1">
                            <label class="form-check-label" for="unassignAssetsCheckbox<?php echo $contact_id; ?>">Assets</label>
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="form-check form-check">
                            <input type="checkbox" class="form-check-input" id="unassignLicensesCheckbox<?php echo $contact_id; ?>" name="unassign_licenses" value="1">
                            <label class="form-check-label" for="unassignLicensesCheckbox<?php echo $contact_id; ?>">Licenses</label>
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="form-check form-check">
                            <input type="checkbox" class="form-check-input" id="unassignDocumentsCheckbox<?php echo $contact_id; ?>" name="unassign_documents" value="1">
                            <label class="form-check-label" for="unassignDocumentsCheckbox<?php echo $contact_id; ?>">Documents</label>
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="form-check form-check">
                            <input type="checkbox" class="form-check-input" id="anonymizeCheckbox<?php echo $contact_id; ?>" name="anonymize_contact" value="1">
                            <label class="form-check-label" for="anonymizeCheckbox<?php echo $contact_id; ?>">Anonymize Contact</label>
                        </div>
                    </div>

                </div>
                <div class="modal-footer">
                    <button type="submit" name="archive_contact" class="btn btn-danger text-bold"><i class="fas fa-check me-2"></i>Arhive</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
