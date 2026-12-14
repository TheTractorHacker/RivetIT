<?php
require_once '../validate_api_key.php';


require_once '../require_post_method.php';


// Parse ID
$asset_id = intval($_POST['asset_id']);

// Default
$delete_count = false;

if (!empty($asset_id)) {
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM assets WHERE asset_id = $asset_id AND asset_client_id = $client_id AND asset_trashed_at IS NULL LIMIT 1"));
    $asset_name = $row['asset_name'] ?? '';

    /*
     * "Delete" is a soft delete: the asset goes to the Trash (asset_trashed_at + asset_archived_at) and the daily job (cron/asset_trash.php) deletes it for good
     * after ASSET_TRASH_DAYS days, revoking its agent device first. Restoring is done by a person on the Trash page. Interfaces etc. are deleted by the database
     * (foreign keys ON DELETE CASCADE) when the asset is finally deleted; the old note about the unscoped interface delete still applies: nothing else is touched here.
     */
    require_once dirname(__DIR__, 3) . '/includes/rmm_asset_lifecycle.php';
    if (!empty($asset_name) && rivetAssetLcMoveToTrash($mysqli, $asset_id)) {
        $delete_count = 1;
        $api_by = "API ($api_key_name)";
        $api_by_sql = mysqli_real_escape_string($mysqli, $api_by);
        $asset_name_sql = mysqli_real_escape_string($mysqli, $asset_name);
        mysqli_query($mysqli, "INSERT INTO asset_history SET asset_history_status = 'Trashed', asset_history_description = '$api_by_sql moved $asset_name_sql to the Trash', asset_history_asset_id = $asset_id");
        logAction("Asset", "Trash", "$asset_name moved to the Trash via API ($api_key_name)", $client_id, $asset_id);
    }
}

// Output
require_once '../delete_output.php';

