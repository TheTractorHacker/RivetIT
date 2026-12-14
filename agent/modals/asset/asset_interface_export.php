<?php if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }   // IT-RT-IT-TENANT-11: a template included by a page, never a request target ?>
<div class="modal" id="exportAssetInterfaceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fas fa-fw fa-download me-2"></i>Export Interfaces to CSV</h5>
                <button type="button" class="close text-white" data-bs-dismiss="modal">
                    <span>&times;</span>
                </button>
            </div>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="asset_id" value="<?php echo $asset_id; ?>">

                <div class="modal-body">
        <p class="mb-0 text-secondary">Download everything you can see here as a CSV file that opens in Excel or any spreadsheet.</p>
    </div>
                <div class="modal-footer">
                    <button type="submit" name="export_client_asset_interfaces_csv" class="btn btn-primary text-bold"><i class="fas fa-fw fa-download me-2"></i>Download CSV</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
