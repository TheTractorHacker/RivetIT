<?php if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }   // IT-RT-IT-TENANT-11: a template included by a page, never a request target ?>
<div class="modal" id="assetDocumentsModal<?php echo $asset_id; ?>" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fa fa-fw fa-<?php echo $device_icon; ?> me-2"></i><?php echo $asset_name; ?> Documents</h5>
                <button type="button" class="close text-white" data-bs-dismiss="modal">
                    <span>&times;</span>
                </button>
            </div>

            <div class="modal-body">
                <?php
                while ($row = mysqli_fetch_assoc($sql_related_documents)) {
                    $related_document_id = intval($row['document_id']);
                    $related_document_name = nullable_htmlentities($row['document_name']);
                    ?>
                    <p>
                        <i class="fas fa-fw fa-file-alt text-secondary"></i>
                        <?php echo $related_document_name; ?> <a href="client_documents.php?q=<?php echo $related_document_name; ?>"><?php echo $related_document_name; ?></a>
                    </p>
                <?php } ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
            </div>

        </div>
    </div>
</div>
