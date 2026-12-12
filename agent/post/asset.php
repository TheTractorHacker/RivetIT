<?php

/*
 * RivetIT - GET/POST request handler for client assets
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    require_once 'asset_model.php';
    require_once 'asset_validate.php';
    if ($name === '') {
        flash_alert('Asset name is required.', 'error');
        redirect();
    }
    assetNetworkFieldsOrBack($ip, $ipv6, $nat_ip, $mac);

    $client_id = intval($_POST['client_id']);

    enforceClientAccess();

    // Tenant isolation: the department's own vendors and shared central vendors only (includes/vendor_sharing.php)
    enforceVendorAssignable($vendor, $client_id);
    // IT-DS-98: contact, location, vendor (central vendors are checked below) and network ids come straight from the form: they must be in this department
    if (($foreign = referencesOutsideClient($mysqli, $client_id, [
        'contact'  => ['contacts', 'contact_id', 'contact_client_id', [$contact], false],
        'location' => ['locations', 'location_id', 'location_client_id', [$location], false],
        'network'  => ['networks', 'network_id', 'network_client_id', [$network], false],
    ])) !== null) {
        flash_alert("The selected $foreign does not belong to this department", 'error');
        redirect();
    }

    $alert_extended = "";

    mysqli_query($mysqli,"INSERT INTO assets SET asset_name = '$name', asset_tag = '$asset_tag', asset_description = '$description', asset_type = '$type', asset_make = '$make', asset_model = '$model', asset_serial = '$serial', asset_pin = '$pin', asset_os = '$os', asset_uri = '$uri', asset_uri_2 = '$uri_2', asset_uri_client = '$uri_client', asset_anydesk_id = '$anydesk_id', asset_location_id = $location, asset_vendor_id = $vendor, asset_contact_id = $contact, asset_status = '$status', asset_purchase_reference = '$purchase_reference', asset_purchase_date = $purchase_date, asset_warranty_expire = $warranty_expire, asset_install_date = $install_date, asset_physical_location = '$physical_location', asset_notes = '$notes', asset_favorite = $favorite, asset_client_id = $client_id");

    $asset_id = mysqli_insert_id($mysqli);
    (new \ITFlow\Links\VendorRoles($mysqli))->mirrorPrimary('asset', intval($asset_id));
    queueWebhookEvent('asset.created', ['asset_id' => intval($asset_id), 'asset_name' => $_POST['name'] ?? '', 'asset_type' => $_POST['type'] ?? '', 'client_id' => $client_id, 'source' => 'agent', 'created_by_user_id' => intval($session_user_id)]);

    (new \ITFlow\Assets\AssetAssignmentService($mysqli))->recordChangeIfNeeded($asset_id, $contact, $session_user_id);

    // Add Tags
    if (isset($_POST['tags'])) {
        foreach($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO asset_tags SET asset_tag_asset_id = $asset_id, asset_tag_tag_id = $tag");
        }
    }

    // Add Photo
    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            $file_tmp_path = $_FILES['file']['tmp_name'];

            // directory in which the uploaded file will be moved
            if (!file_exists("../uploads/clients/$client_id")) {
                mkdirMissing("../uploads/clients/$client_id");
            }
            $upload_file_dir = "../uploads/clients/$client_id/";
            $dest_path = $upload_file_dir . $new_file_name;
            move_uploaded_file($file_tmp_path, $dest_path);

            mysqli_query($mysqli,"UPDATE assets SET asset_photo = '$new_file_name' WHERE asset_id = $asset_id");
        }
    }

    // Add Primary Interface
    mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '01', interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_primary = 1, interface_network_id = $network, interface_asset_id = $asset_id");

    // The optional login becomes a Credentials record: only with Credentials edit access (an Assets-only
    // role cannot create one this way - roles audit P4).
    if (!empty($_POST['username']) && lookupUserPermission('module_credential') >= 2 && !vaultIsUnlocked()) {
        // IT-DS-9: with the vault locked there is no key to seal the login with; save the asset, skip the login, say so.
        $alert_extended = " (the login was not saved because the credential vault is locked; sign in again with your password and add it from the asset)";
    } elseif (!empty($_POST['username']) && lookupUserPermission('module_credential') >= 2) {
        $username = trim(mysqli_real_escape_string($mysqli, encryptCredentialEntry($_POST['username'])));
        $password = trim(mysqli_real_escape_string($mysqli, encryptCredentialEntry($_POST['password'])));

        mysqli_query($mysqli,"INSERT INTO credentials SET credential_name = '$name', credential_username = '$username', credential_password = '$password', credential_asset_id = $asset_id, credential_client_id = $client_id");

        $credential_id = mysqli_insert_id($mysqli);
        \ITFlow\Crypto\VaultV3::finalizeCredential($mysqli, $credential_id);

        logAction("Credential", "Create", "$session_name created login credential for asset $asset_name", $client_id, $credential_id);

        $alert_extended = " along with login credentials";

    }

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name created $name', asset_history_asset_id = $asset_id");

    logAction("Asset", "Create", "$session_name created asset $name", $client_id, $asset_id);

    flash_alert("Asset <strong>$name</strong> created $alert_extended");

    redirect();

}

if (isset($_POST['edit_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    require_once 'asset_model.php';
    require_once 'asset_validate.php';
    if ($name === '') {
        flash_alert('Asset name is required.', 'error');
        redirect();
    }
    assetNetworkFieldsOrBack($ip, $ipv6, $nat_ip, $mac);

    $asset_id = intval($_POST['asset_id']);

    // Get Existing Photo and assigned client_id
    $sql = mysqli_query($mysqli,"SELECT asset_photo, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    $existing_file_name = sanitizeInput($row['asset_photo']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    // Cross-department contact search (agent/js/asset_edit_modal.js) lets
    // "Assign To" pick someone outside this asset's current department -
    // when it does, the department moves with them, via this hidden field
    // rather than a visible Department <select> (this modal never had one).
    // Validated against a real, non-archived department before trusting it,
    // since it's set client-side from a search result rather than picked
    // from a vetted <select> the way client_id elsewhere in this app is.
    $original_client_id = $client_id;
    $resolved_client_id = intval($_POST['resolved_client_id'] ?? $client_id);
    if ($resolved_client_id !== $client_id) {
        $valid_target = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_id FROM clients WHERE client_id = $resolved_client_id AND client_archived_at IS NULL"));
        if ($valid_target) {
            enforceClientAccess($resolved_client_id);
            $client_id = $resolved_client_id;
        }
    }

    // IR1: when the asset moves department, the location / network / vendor posted still belong to the OLD department:
    // clear the ones the new department cannot use instead of refusing the move (the contact is the reason for the move and stays checked).
    if ($client_id !== $original_client_id) {
        $location = assetMoveClearForeign($mysqli, $client_id, 'locations', 'location_id', 'location_client_id', intval($location), false);
        $network  = assetMoveClearForeign($mysqli, $client_id, 'networks', 'network_id', 'network_client_id', intval($network), false);
        $vendor   = assetMoveClearForeign($mysqli, $client_id, 'vendors', 'vendor_id', 'vendor_client_id', intval($vendor), true);
    }

    // IT-DS-98: contact, location (own, company-wide or shared site), vendor (global allowed) and network ids come straight from the form: they must be in this department
    if (($foreign = referencesOutsideClient($mysqli, $client_id, [
        'contact'  => ['contacts', 'contact_id', 'contact_client_id', [$contact], false],
        'location' => ['locations', 'location_id', 'location_client_id', [$location], false],
        'vendor'   => ['vendors', 'vendor_id', 'vendor_client_id', [$vendor], true],
        'network'  => ['networks', 'network_id', 'network_client_id', [$network], false],
    ])) !== null) {
        flash_alert("The selected $foreign does not belong to this department", 'error');
        redirect();
    }

    $old_primary_vendor = intval(getFieldById('assets', $asset_id, 'asset_vendor_id'));
    // Leaving the vendor as it is always saves (history, a vendor since un-shared); a changed vendor must be assignable to the final department.
    enforceVendorAssignable($vendor, $client_id, $client_id === $original_client_id ? $old_primary_vendor : 0);
    mysqli_query($mysqli,"UPDATE assets SET asset_name = '$name', asset_tag = '$asset_tag', asset_description = '$description', asset_type = '$type', asset_make = '$make', asset_model = '$model', asset_serial = '$serial', asset_pin = '$pin', asset_os = '$os', asset_uri = '$uri', asset_uri_2 = '$uri_2', asset_uri_client = '$uri_client', asset_anydesk_id = '$anydesk_id', asset_location_id = $location, asset_vendor_id = $vendor, asset_contact_id = $contact, asset_status = '$status', asset_purchase_reference = '$purchase_reference', asset_purchase_date = $purchase_date, asset_warranty_expire = $warranty_expire, asset_install_date = $install_date, asset_physical_location = '$physical_location', asset_notes = '$notes', asset_favorite = $favorite, asset_client_id = $client_id WHERE asset_id = $asset_id");
    (new \ITFlow\Links\VendorRoles($mysqli))->mirrorPrimary('asset', $asset_id, $old_primary_vendor);
    if ($client_id !== $original_client_id) {
        // The asset moved department with its person: an RMM device behind it follows (jobs, alerts, stored history).
        require_once dirname(__DIR__, 2) . '/includes/event_bus.php';
        require_once dirname(__DIR__, 2) . '/includes/rmm_bootstrap.php';
        rivetRmmAssetMoved($mysqli, $asset_id, $client_id, (int) $session_user_id);
    }

    (new \ITFlow\Assets\AssetAssignmentService($mysqli))->recordChangeIfNeeded($asset_id, $contact, $session_user_id);

    // Before the photo-replacement block below, which looks for the old file
    // in the NEW department's folder.
    moveAssetPhotoToClient($asset_id, $original_client_id, $client_id);

    $sql_interfaces = mysqli_query($mysqli, "SELECT * FROM asset_interfaces WHERE interface_asset_id = $asset_id AND interface_primary = 1");

    if(mysqli_num_rows($sql_interfaces) == 0 ) {
        // Add Primary Interface
        mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '01', interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_primary = 1, interface_network_id = $network, interface_asset_id = $asset_id");
    } else {
        // Update Primary Interface
        mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_network_id = $network WHERE interface_asset_id = $asset_id AND interface_primary = 1");
    }

    // Update Photo
    if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

        // Set directory in which the uploaded file will be moved
        $file_tmp_path = $_FILES['file']['tmp_name'];
        $upload_file_dir = "../uploads/clients/$client_id/";
        $dest_path = $upload_file_dir . $new_file_name;

        move_uploaded_file($file_tmp_path, $dest_path);

        //Delete old file
        if (isUploadReferenceName($existing_file_name)) { unlink("../uploads/clients/$client_id/$existing_file_name"); }

        mysqli_query($mysqli,"UPDATE assets SET asset_photo = '$new_file_name' WHERE asset_id = $asset_id");
    }

    // Tags
    // Delete existing tags
    mysqli_query($mysqli, "DELETE FROM asset_tags WHERE asset_tag_asset_id = $asset_id");

    // Add new tags
    if (isset($_POST['tags'])) {
        foreach($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO asset_tags SET asset_tag_asset_id = $asset_id, asset_tag_tag_id = $tag");
        }
    }

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name updated $name', asset_history_asset_id = $asset_id");

    logAction("Asset", "Edit", "$session_name edited asset $name", $client_id, $asset_id);

    flash_alert("Asset <strong>$name</strong> edited");

    redirect();

}

if (isset($_GET['archive_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $asset_id = intval($_GET['archive_asset']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $asset_id");

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Archived', asset_history_description = '$session_name archived $asset_name', asset_history_asset_id = $asset_id");

    logAction("Asset", "Archive", "$session_name archived asset $asset_name", $client_id, $asset_id);

    flash_alert("Asset <strong>$asset_name</strong> archived", 'error');

    redirect();

}

if (isset($_GET['restore_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $asset_id = intval($_GET['restore_asset']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NULL WHERE asset_id = $asset_id");

    // Add to History
    mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Restored', asset_history_description = '$session_name restored $asset_name', asset_history_asset_id = $asset_id");

    logAction("Asset", "Restore", "$session_name restored asset $asset_name", $client_id, $asset_id);

    flash_alert("Asset <strong>$asset_name</strong> Restored");

    redirect();

}

if (isset($_GET['delete_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceAssetPermission(3);   // Assets or Tickets/assets/docs (roles audit P4)

    $asset_id = intval($_GET['delete_asset']);

    // Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM assets WHERE asset_id = $asset_id");

    logAction("Asset", "Delete", "$session_name deleted asset $asset_name", $client_id);

    flash_alert("Asset <strong>$asset_name</strong> deleted");

    redirect();

}

if (isset($_POST['bulk_assign_asset_tags'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            if($_POST['remove_tags']) {
                mysqli_query($mysqli, "DELETE FROM asset_tags WHERE asset_tag_asset_id = $asset_id");
            }

            if (isset($_POST['tags'])) {
                foreach($_POST['tags'] as $tag) {
                    $tag = intval($tag);

                    $sql = mysqli_query($mysqli,"SELECT * FROM asset_tags WHERE asset_tag_asset_id = $asset_id AND asset_tag_tag_id = $tag");
                    if (mysqli_num_rows($sql) == 0) {
                        mysqli_query($mysqli, "INSERT INTO asset_tags SET asset_tag_asset_id = $asset_id, asset_tag_tag_id = $tag");
                    }
                }
            }

            logAction("Asset", "Edit", "$session_name added tags to asset $asset_name", $client_id, $asset_id);

        }

        logAction("Asset", "Bulk Edit", "$session_name added tags for $asset_count assets", $client_id);

        flash_alert("Assigned tags for <strong>$count</strong> assets");
    }

    redirect();

}

if (isset($_POST['bulk_assign_asset_location'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $location_id = intval($_POST['bulk_location_id']);

    // Get Location name and client id for logging and alert
    $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    $location_name = sanitizeInput($row['location_name']);
    $client_id = intval($row['location_client_id']);

    enforceClientAccess();

    // Assign Location to Selected Assets
    if (isset($_POST['asset_ids'])) {

        // Get Selected Asset Count
        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_location_id = $location_id WHERE asset_id = $asset_id");

            logAction("Asset", "Edit", "$session_name assigned asset $asset_name to location $location_name", $client_id, $asset_id);

        } // End Assign Location Loop

        logAction("Asset", "Bulk Edit", "$session_name assigned $asset_count assets to location $location_name", $client_id);

        flash_alert("You assigned <strong>$asset_count</strong> assets to location <strong>$location_name</strong>");
    }

    redirect();

}

if (isset($_POST['bulk_assign_asset_physical_location'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $physical_location = sanitizeInput($_POST['physical_location']);

    // Assign Physical Location to Selected Assets
    if (isset($_POST['asset_ids'])) {

        // Get Selected Assets Count
        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_physical_location = '$physical_location' WHERE asset_id = $asset_id");

            logAction("Asset", "Edit", "$session_name set asset $asset_name to physical location $physical_location", $client_id, $asset_id);

        } // End Assign Location Loop

        logAction("Asset", "Bulk Edit", "$session_name set $asset_count assets to physical location $physical_location", $client_id);

        flash_alert("You moved <strong>$asset_count</strong> assets to location <strong>$physical_location</strong>");
    }

    redirect();

}

if (isset($_POST['bulk_transfer_client_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $new_client_id = intval($_POST['bulk_client_id']);

    enforceClientAccess($new_client_id);

    // Transfer selected asset to new client
    if (isset($_POST['asset_ids'])) {

        // RivetCore 1.0.0-rc.60: an asset that has an endpoint device (agent) is NOT copied and archived: the copy would be a new asset and the device would stay linked to the
        // archived original, its agent state orphaned in the old department. Each such asset goes through TechnicianActions::transfer() (rmm.device.manage on the old and the new
        // department, checked by Core), which moves the device and the asset together and keeps the agent's credential. Assets without a device take the path below, unchanged.
        require_once dirname(__DIR__, 2) . '/includes/rmm_device_actions.php';
        $device_asset_ids = array_values(array_filter(array_map('intval', (array) $_POST['asset_ids']), static fn (int $i): bool => $i > 0));
        $device_move = rivetRmmBulkTransferAssets($mysqli, rivetRmmModule($mysqli), rivetRmmPrincipal((int) $session_user_id, (string) $session_name), $device_asset_ids, $new_client_id);
        $new_client_name = sanitizeInput(getFieldById('clients', $new_client_id, 'client_name'));
        foreach ($device_move['moved'] as $moved_dev) {
            $moved_name = sanitizeInput(getFieldById('assets', $moved_dev['asset_id'], 'asset_name'));
            if ($moved_dev['from_client_id'] !== $new_client_id) {
                moveAssetPhotoToClient($moved_dev['asset_id'], $moved_dev['from_client_id'], $new_client_id);
                logAction("Asset", "Transfer", "$session_name moved asset $moved_name (with its endpoint agent) to department $new_client_name", $new_client_id, $moved_dev['asset_id']);
            }
        }
        $_POST['asset_ids'] = $device_move['without_device'];

        // Get Count
        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $current_asset_id) {
            $current_asset_id = intval($current_asset_id);

            // Get Asset details and current client ID/Name for logging
            $row = mysqli_fetch_assoc(mysqli_query($mysqli,"SELECT asset_name, asset_notes, asset_client_id, client_name
                FROM assets
                LEFT JOIN clients ON client_id = asset_client_id
                WHERE asset_id = $current_asset_id")
            );
            $asset_name = sanitizeInput($row['asset_name']);
            $asset_notes = sanitizeInput($row['asset_notes']);
            $current_client_id = intval($row['asset_client_id']);
            $current_client_name = sanitizeInput($row['client_name']);

            enforceClientAccess($current_client_id);

            // Get new client name for logging
            $new_client_name = sanitizeInput(getFieldById('clients', $new_client_id, 'client_name'));

            // Create new asset
            mysqli_query($mysqli, "
                INSERT INTO assets (asset_type, asset_name, asset_description, asset_make, asset_model, asset_serial, asset_os, asset_status, asset_purchase_date, asset_warranty_expire, asset_install_date, asset_notes, asset_favorite)
                SELECT asset_type, asset_name, asset_description, asset_make, asset_model, asset_serial, asset_os, asset_status, asset_purchase_date, asset_warranty_expire, asset_install_date, asset_notes, asset_favorite
                FROM assets
                WHERE asset_id = $current_asset_id
            ");
            $new_asset_id = mysqli_insert_id($mysqli);

            // Transfer all Interfaces over too
            $sql_interfaces = mysqli_query($mysqli, "SELECT * FROM asset_interfaces WHERE interface_asset_id = $current_asset_id");

            while ($row = mysqli_fetch_assoc($sql_interfaces)) {
                $interface_name = sanitizeInput($row['interface_name']);
                $interface_mac = sanitizeInput($row['interface_mac']);
                $interface_primary = intval($row['interface_primary']);

                mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '$interface_name', interface_mac = '$interface_mac',  interface_primary = $interface_primary, interface_asset_id = $new_asset_id");

            }

            mysqli_query($mysqli, "UPDATE assets SET asset_client_id = $new_client_id WHERE asset_id = $new_asset_id");

            // Archive/log the current asset
            $notes = $asset_notes . "\r\n\r\n---\r\n* " . date('Y-m-d H:i:s') . ": Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)";
            mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $current_asset_id");
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Transferred', asset_history_description = '$session_name transferred $asset_name to $new_client_name', asset_history_asset_id = $current_asset_id");

            // Log Archive
            logAction("Asset", "Archive", "$session_name archived asset $asset_name (via transfer)", $current_client_id, $current_asset_id);

            // Log Transfer
            logAction("Asset", "Transfer", "$session_name Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)", $current_client_id, $current_asset_id);
            mysqli_query($mysqli, "UPDATE assets SET asset_notes = '$notes' WHERE asset_id = $current_asset_id");

            // Log the new asset
            $notes = $asset_notes . "\r\n\r\n---\r\n* " . date('Y-m-d H:i:s') . ": Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)";
            logAction("Asset", "Create", "$session_name created asset $name (via transfer)", $new_client_id, $new_asset_id);
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Transferred', asset_history_description = '$session_name created asset via transfer from $current_client_name', asset_history_asset_id = $new_asset_id");

            logAction("Asset", "Transfer", "$session_name Transferred asset $asset_name (old asset ID: $current_asset_id) from $current_client_name to $new_client_name (new asset ID: $new_asset_id)", $new_client_id, $new_asset_id);

            mysqli_query($mysqli, "UPDATE assets SET asset_notes = '$notes' WHERE asset_id = $new_asset_id");

        } // End Transfer to Client Loop

        if ($asset_count > 0) {
            logAction("Asset", "Bulk Transfer", "$session_name transferred $asset_count assets to $new_client_name", $new_client_id);
            flash_alert("Transferred <strong>$asset_count</strong> assets to <strong>$new_client_name</strong>.");
        }

        if ($device_move['moved'] || $device_move['refused']) {
            $moved_n = count($device_move['moved']);
            logAction("Asset", "Bulk Transfer", "$session_name moved $moved_n assets with an endpoint agent to $new_client_name; " . count($device_move['refused']) . " refused", $new_client_id);
            if ($moved_n > 0) {
                flash_alert("Moved <strong>$moved_n</strong> computers with an agent to <strong>$new_client_name</strong> (agent, history and asset together).");
            }
            if ($device_move['refused']) {
                $refused_lines = [];
                foreach ($device_move['refused'] as $refused) {
                    $refused_name = nullable_htmlentities((string) getFieldById('assets', $refused['asset_id'], 'asset_name', 'raw'));
                    $refused_lines[] = "<strong>$refused_name</strong>: " . nullable_htmlentities($refused['reason']);
                }
                flash_alert("Not moved (" . count($refused_lines) . "): " . implode('; ', $refused_lines), 'error');
            }
        }
    }

    redirect();

}

if (isset($_POST['bulk_assign_asset_contact'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $contact_id = intval($_POST['bulk_contact_id']);

    // Get Contact name and client id for logging and Notification
    $sql = mysqli_query($mysqli,"SELECT contact_name, contact_client_id FROM contacts WHERE contact_id = $contact_id");
    $row = mysqli_fetch_assoc($sql);
    $contact_name = sanitizeInput($row['contact_name']);
    $client_id = intval($row['contact_client_id']);

    enforceClientAccess();

    // Assign Contact to Selected Assets
    if (isset($_POST['asset_ids'])) {

        // Get Selected Contacts Count
        $asset_count = count($_POST['asset_ids']);

        // Validate EVERY asset first (access + same department as the contact), only then update any of them,
        // so a mismatch part-way through never leaves a half-applied change.
        $valid_assets = [];
        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_client_id = intval($row['asset_client_id'] ?? 0);

            enforceClientAccess($asset_client_id);

            // The contact must belong to the same department as the asset (no cross-department assignment)
            if (!$row || $asset_client_id !== $client_id) {
                flash_alert("Asset #$asset_id is not in the contact's department - nothing was changed", 'error');
                redirect();
            }

            $valid_assets[$asset_id] = sanitizeInput($row['asset_name']);
        }

        foreach($valid_assets as $asset_id => $asset_name) {

            mysqli_query($mysqli,"UPDATE assets SET asset_contact_id = $contact_id WHERE asset_id = $asset_id");

            (new \ITFlow\Assets\AssetAssignmentService($mysqli))->recordChangeIfNeeded($asset_id, $contact_id, $session_user_id);

            logAction("Asset", "Edit", "$session_name assigned asset $asset_name to contact $contact_name", $client_id, $asset_id);

        } // End Assign Contact Loop

        logAction("Asset", "Bulk Edit", "$session_name assigned $asset_count assets to contact $contact_name", $client_id);

        flash_alert("You assigned <strong>$asset_count</strong> assets to contact <strong>$contact_name</strong>");
    }

    redirect();

}

if (isset($_POST['bulk_edit_asset_status'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $status = sanitizeInput($_POST['bulk_status']);

    if (isset($_POST['asset_ids'])) {

        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_status = '$status' WHERE asset_id = $asset_id");

            logAction("Asset", "Edit", "$session_name set status to $status on $asset_name", $client_id, $asset_id);

            // Add to History
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = '$status', asset_history_description = '$session_name updated $asset_name', asset_history_asset_id = $asset_id");

        }

        logAction("Asset", "Bulk Edit", "$session_name set status to $status on $asset_count assets", $client_id);

        flash_alert("You set the status <strong>$status</strong> on <strong>$asset_count</strong> assets.");
    }

    redirect();

}

if (isset($_POST['bulk_edit_asset_type'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $type = sanitizeInput($_POST['bulk_type']);

    if (isset($_POST['asset_ids'])) {

        $asset_count = count($_POST['asset_ids']);

        foreach($_POST['asset_ids'] as $asset_id) {
            $asset_id = intval($asset_id);

            // Get Asset Details for Logging
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_type = '$type' WHERE asset_id = $asset_id");

            logAction("Asset", "Edit", "$session_name set type to $type on $asset_name", $client_id, $asset_id);

        }

        logAction("Asset", "Bulk Edit", "$session_name set type to $type on $asset_count assets", $client_id);

        flash_alert("You set the type <strong>$type</strong> on <strong>$asset_count</strong> assets.");
    }

    redirect();

}

if (isset($_POST['bulk_favorite_assets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_favorite = 1 WHERE asset_id = $asset_id");

            logAction("Asset", "Edit", "$session_name marked asset $asset_name a favorite", $client_id, $asset_id);

        }

        logAction("Asset", "Bulk Edit", "$session_name favorited $count assets", $client_id);

        flash_alert("Favorited <strong>$count</strong> asset(s)");

    }

    redirect();

}

if (isset($_POST['bulk_unfavorite_assets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_favorite = 0 WHERE asset_id = $asset_id");

            logAction("Asset", "Edit", "$session_name unfavorited asset $asset_name", $client_id, $asset_id);

        }

        logAction("Asset", "Bulk Edit", "$session_name unfavorited $count assets", $client_id);

        flash_alert("Unfavorited <strong>$count</strong> asset(s)");

    }

    redirect();

}

if (isset($_POST['bulk_archive_assets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NOW() WHERE asset_id = $asset_id");

            logAction("Asset", "Archive", "$session_name archived asset $asset_name", $client_id, $asset_id);

            // Add to History
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Archived', asset_history_description = '$session_name archived $asset_name', asset_history_asset_id = $asset_id");

        }

        logAction("Asset", "Bulk Archive", "$session_name archived $count assets", $client_id);

        flash_alert("Archived <strong>$count</strong> asset(s)", 'error');

    }

    redirect();

}

if (isset($_POST['bulk_restore_assets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE assets SET asset_archived_at = NULL WHERE asset_id = $asset_id");

            // Individual Asset logging
            logAction("Asset", "Restore", "$session_name restored asset $asset_name", $client_id, $asset_id);

            // Add to History
            mysqli_query($mysqli,"INSERT INTO asset_history SET asset_history_status = 'Restored', asset_history_description = '$session_name restored $asset_name', asset_history_asset_id = $asset_id");

        }

        logAction("Asset", "Bulk Restore", "$session_name restored $count assets");

        flash_alert("Restored $count asset(s)");

    }

    redirect();

}

if (isset($_POST['bulk_delete_assets'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(3);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['asset_ids'])) {

        $count = count($_POST['asset_ids']);

        foreach ($_POST['asset_ids'] as $asset_id) {

            $asset_id = intval($asset_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
            $row = mysqli_fetch_assoc($sql);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"DELETE FROM assets WHERE asset_id = $asset_id");

            logAction("Asset", "Delete", "$session_name deleted asset $asset_name", $client_id, $asset_id);
        }

        logAction("Asset", "Bulk Delete", "$session_name deleted $count assets");

        flash_alert("Deleted <strong>$count</strong> asset(s)", 'error');
    }

    redirect();

}

// BEGIN LINKING

if (isset($_POST['link_software_to_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $software_id = intval($_POST['software_id']);
    $asset_id = intval($_POST['asset_id']);

    // Get software Name and Client ID for logging
    $sql_software = mysqli_query($mysqli,"SELECT software_name, software_client_id FROM software WHERE software_id = $software_id");
    $row = mysqli_fetch_assoc($sql_software);
    $software_name = sanitizeInput($row['software_name']);
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // software's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"INSERT INTO software_assets SET asset_id = $asset_id, software_id = $software_id");

    logAction("Software", "Link", "$session_name added software license $software_name to asset $asset_name", $client_id, $software_id);

    flash_alert("Software <strong>$software_name</strong> licensed for asset <strong>$asset_name</strong>");

    redirect();

}

if (isset($_GET['unlink_software_from_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['asset_id']);
    $software_id = intval($_GET['software_id']);

    // Get software Name and Client ID for logging
    $sql_software = mysqli_query($mysqli,"SELECT software_name, software_client_id FROM software WHERE software_id = $software_id");
    $row = mysqli_fetch_assoc($sql_software);
    $software_name = sanitizeInput($row['software_name']);
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // software's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"DELETE FROM software_assets WHERE asset_id = $asset_id AND software_id = $software_id");

    logAction("software", "Unlink", "$session_name removed software license $software_name from asset $asset_name", $client_id, $software_id);

    flash_alert("Removed Software License <strong>$software_name</strong> for Asset <strong>$asset_name</strong>", 'error');

    redirect();

}

// Right now 1 login and have many assets but not many to many
if (isset($_POST['link_asset_to_credential'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $credential_id = intval($_POST['credential_id']);
    $asset_id = intval($_POST['asset_id']);

    // Get credential Name and Client ID for logging
    $sql_credential = mysqli_query($mysqli,"SELECT credential_name, credential_client_id FROM credentials WHERE credential_id = $credential_id");
    $row = mysqli_fetch_assoc($sql_credential);
    $credential_name = sanitizeInput($row['credential_name']);
    $client_id = intval($row['credential_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // credential's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"UPDATE credentials SET credential_asset_id = $asset_id WHERE credential_id = $credential_id");

    logAction("Credential", "Link", "$session_name linked credential $credential_name to asset $asset_name", $client_id, $credential_id);

    flash_alert("Asset <strong>$asset_name</strong> linked with credential <strong>$crdential_name</strong>");

    redirect();

}

if (isset($_GET['unlink_credential_from_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['asset_id']);
    $credential_id = intval($_GET['credential_id']);

    // Get credential Name and Client ID for logging
    $sql_credential = mysqli_query($mysqli,"SELECT credential_name, credential_client_id FROM credentials WHERE credential_id = $credential_id");
    $row = mysqli_fetch_assoc($sql_credential);
    $credential_name = sanitizeInput($row['credential_name']);
    $client_id = intval($row['credential_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // credential's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"UPDATE credentials SET credential_asset_id = 0 WHERE credential_id = $credential_id");

    logAction("Credential", "Unlink", "$session_name unlinked asset $asset_name from credential $credential_name", $client_id, $credential_id);

    flash_alert("Credential <strong>$credential_name</strong> unlinked from Asset <strong>$asset_name</strong>", 'error');

    redirect();

}

if (isset($_POST['link_service_to_asset'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $service_id = intval($_POST['service_id']);
    $asset_id = intval($_POST['asset_id']);

    // Get service Name and Client ID for logging
    $sql_service = mysqli_query($mysqli,"SELECT service_name, service_client_id FROM services WHERE service_id = $service_id");
    $row = mysqli_fetch_assoc($sql_service);
    $service_name = sanitizeInput($row['service_name']);
    $client_id = intval($row['service_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // service's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"INSERT INTO service_assets SET asset_id = $asset_id, service_id = $service_id");

    logAction("Service", "Link", "$session_name linked asset $asset_name to service $service_name", $client_id, $service_id);

    flash_alert("Service <strong>$service_name</strong> linked with asset <strong>$asset_name</strong>");

    redirect();

}

if (isset($_GET['unlink_service_from_asset'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['asset_id']);
    $service_id = intval($_GET['service_id']);

    // Get service Name and Client ID for logging
    $sql_service = mysqli_query($mysqli,"SELECT service_name, service_client_id FROM services WHERE service_id = $service_id");
    $row = mysqli_fetch_assoc($sql_service);
    $service_name = sanitizeInput($row['service_name']);
    $client_id = intval($row['service_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // service's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"DELETE FROM service_assets WHERE asset_id = $asset_id AND service_id = $service_id");

    logAction("Service", "Unlink", "$session_name unlinked asset $asset_name from service $service_name", $client_id, $service_id);

    flash_alert("Asset <strong>$asset_name</strong> unlinked from service <strong>$service_name</strong>", 'error');

    redirect();

}

if (isset($_POST['link_asset_to_file'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $file_id = intval($_POST['file_id']);
    $asset_id = intval($_POST['asset_id']);

    // Get file Name and Client ID for logging
    $sql_file = mysqli_query($mysqli,"SELECT file_name, file_client_id FROM files WHERE file_id = $file_id");
    $row = mysqli_fetch_assoc($sql_file);
    $file_name = sanitizeInput($row['file_name']);
    $client_id = intval($row['file_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // file's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    // asset add query
    mysqli_query($mysqli,"INSERT INTO asset_files SET asset_id = $asset_id, file_id = $file_id");

    logAction("File", "Link", "$session_name linked asset $asset_name to file $file_name", $client_id, $file_id);

    flash_alert("Asset <strong>$asset_name</strong> linked with File <strong>$file_name</strong>");

    redirect();

}

if (isset($_GET['unlink_asset_from_file'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $asset_id = intval($_GET['asset_id']);
    $file_id = intval($_GET['file_id']);

    // Get file Name and Client ID for logging
    $sql_file = mysqli_query($mysqli,"SELECT file_name, file_client_id FROM files WHERE file_id = $file_id");
    $row = mysqli_fetch_assoc($sql_file);
    $file_name = sanitizeInput($row['file_name']);
    $client_id = intval($row['file_client_id']);

    enforceClientAccess();

    // Get Asset Name for logging, and confirm the target asset also belongs
    // to a client this user can access (the check above only covers the
    // file's client).
    $asset_name = sanitizeInput(getFieldById('assets', $asset_id, 'asset_name'));
    enforceClientAccess(intval(getFieldById('assets', $asset_id, 'asset_client_id')));

    mysqli_query($mysqli,"DELETE FROM asset_files WHERE asset_id = $asset_id AND file_id = $file_id");

    logAction("File", "Unlink", "$session_name unlinked asset $asset_name from file $file_name", $client_id, $file_id);

    flash_alert("Asset <strong>$asset_name</strong> unlinked from file <strong>$file_name</strong>", 'error');

    redirect();

}

// END LINKING


if (isset($_POST["import_assets_csv"])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $client_id = intval($_POST['client_id']);

    enforceClientAccess();

    $file_name = $_FILES["file"]["tmp_name"];

    $error = false;

    if (!empty($_FILES["file"]["tmp_name"])) {
        $file_name = $_FILES["file"]["tmp_name"];
    } else {
        flash_alert("Please select a file to upload.", 'error');
        redirect();
    }

    //Check file is CSV
    $file_extension = strtolower(end(explode('.',$_FILES['file']['name'])));
    $allowed_file_extensions = array('csv');
    if (in_array($file_extension,$allowed_file_extensions) === false) {
        $error = true;
        flash_alert("Bad file extension", 'error');
    }

    //Check file isn't empty
    elseif ($_FILES["file"]["size"] < 1) {
        $error = true;
        flash_alert("Bad file size (empty?)", 'error');
    }

    //(Else)Check column count (name, desc, type, make, model, serial, asset tag, pin, os, purchase date, assigned to, location, physical location, notes)
    $f = fopen($file_name, "r");
    $f_columns = fgetcsv($f, 1000, ",", '"', '');
    if (!$error & count($f_columns) != 14) {
        $error = true;
        flash_alert("Invalid column count.", 'error');
    }

    //Else, parse the file
    if (!$error) {
        $file = fopen($file_name, "r");
        fgetcsv($file, 1000, ",", '"', ''); // Skip first line
        $row_count = 0;
        $duplicate_count = 0;
        while(($column = fgetcsv($file, 1000, ",", '"', '')) !== false) {

            // Default variables (if undefined)
            $description = $type = $make = $model = $serial = $asset_tag = $pin = $os = '';
            $contact_id = $location_id = 0;
            $purchase_date = '0000-00-00';
            // When importing from the "All Departments" view (no single department
            // chosen - $client_id is 0), each row's department is derived from its
            // own Assigned To contact below, rather than importing everything
            // company-wide. A department was already chosen, this just stays that
            // department for every row, unchanged from before.
            $row_client_id = $client_id;

            $duplicate_detect = 0;

            // Name
            if (isset($column[0])) {
                $name = sanitizeInput($column[0]);
            }

            // Desc
            if (!empty($column[1])) {
                $description = sanitizeInput($column[1]);
            }

            // Type
            if (!empty($column[2])) {
                $type = sanitizeInput($column[2]);
            }

            // Make
            if (!empty($column[3])) {
                $make = sanitizeInput($column[3]);
            }

            // Model
            if (!empty($column[4])) {
                $model = sanitizeInput($column[4]);
            }

            // Serial
            if (!empty($column[5])) {
                $serial = sanitizeInput($column[5]);
            }

            // Asset Tag
            if (!empty($column[6])) {
                $asset_tag = sanitizeInput($column[6]);
            }

            // PIN
            if (!empty($column[7])) {
                $pin = sanitizeInput($column[7]);
            }

            // OS
            if (!empty($column[8])) {
                $os = sanitizeInput($column[8]);
            }

            // Purchase date
            if (!empty($column[9])) {
                $purchase_date = sanitizeInput($column[9]);

                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $purchase_date) ||  empty($purchase_date)) {
                    $purchase_date = "NULL";
                } else {
                    $purchase_date = "'" . $purchase_date . "'";
                }
            }

            // Assigned to (contact) - when no department was pre-chosen, search by
            // name across every department instead of one, and adopt whichever
            // department that contact belongs to for this row. A name matching
            // contacts in more than one department picks the first match; get more
            // specific department data (or a Location instead) to disambiguate.
            if (!empty($column[10])) {
                $contact = sanitizeInput($column[10]);
                if ($contact) {
                    if ($client_id === 0) {
                        // Scoped the same way ajax.php's cross-department contact
                        // search already is ($access_permission_query, real/non-
                        // archived departments only) - an out-of-scope match must
                        // not even be returned here. Resolving to a real client_id
                        // regardless and only blocking the later write via
                        // enforceClientAccess() would let a restricted user probe
                        // which employee names exist in departments they can't
                        // see, by reading "Access Denied" vs. a normal success
                        // flash as a per-guess yes/no oracle.
                        $sql_contact = mysqli_query($mysqli,"SELECT contacts.* FROM contacts LEFT JOIN clients ON client_id = contact_client_id WHERE contact_name = '$contact' AND clients.client_lead = 0 AND clients.client_archived_at IS NULL $access_permission_query LIMIT 1");
                    } else {
                        $sql_contact = mysqli_query($mysqli,"SELECT * FROM contacts WHERE contact_name = '$contact' AND contact_client_id = $client_id");
                    }
                    $row = mysqli_fetch_assoc($sql_contact);
                    if ($row) {
                        $contact_id = intval($row['contact_id']);
                        if ($client_id === 0) {
                            $row_client_id = intval($row['contact_client_id']);
                        }
                    }
                }
            }

            enforceClientAccess($row_client_id);

            if (mysqli_num_rows(mysqli_query($mysqli,"SELECT * FROM assets WHERE asset_name = '$name' AND asset_client_id = $row_client_id")) > 0) {
                $duplicate_detect = 1;
            }

            // Location (lookup) - scoped to the row's resolved department, so a
            // company-wide import still matches each department's own locations.
            if (!empty($column[11])) {
                $location = sanitizeInput($column[11]);
                if ($location) {
                    $sql_location = mysqli_query($mysqli,"SELECT * FROM locations WHERE location_name = '$location' AND location_client_id = $row_client_id");
                    $row = mysqli_fetch_assoc($sql_location);
                    $location_id = intval($row['location_id']);
                }
            }

            // Physical location (varchar)
            if (!empty($column[12])) {
                $physical_location = sanitizeInput($column[12]);
            }

            // Notes (varchar)
            if (!empty($column[13])) {
                $notes = sanitizeInput($column[13]);
            }

            // Check if duplicate was detected
            if ($duplicate_detect == 0) {
                //Add
                mysqli_query($mysqli,"INSERT INTO assets SET asset_name = '$name', asset_description = '$description', asset_type = '$type', asset_make = '$make', asset_model = '$model', asset_serial = '$serial', asset_tag = '$asset_tag', asset_pin = '$pin', asset_os = '$os', asset_purchase_date = $purchase_date, asset_physical_location = '$physical_location', asset_notes = '$notes', asset_contact_id = $contact_id, asset_location_id = $location_id, asset_client_id = $row_client_id");

                $asset_id = mysqli_insert_id($mysqli);

                // Add Primary Interface
                mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '1', interface_primary = 1, interface_asset_id = $asset_id");

                $row_count = $row_count + 1;
            } else {
                $duplicate_count = $duplicate_count + 1;
            }
        }
        fclose($file);

        logAction("Asset", "Import", "$session_name imported $row_count asset(s) via CSV file", $client_id);

        flash_alert("$row_count Asset(s) added, $duplicate_count duplicate(s) detected");

        redirect();

    }
    //Check for any errors, if there are notify user and redirect
    if ($error) {
        redirect();
    }

}

if (isset($_GET['download_assets_csv_template'])) {

    $client_id = intval($_GET['download_assets_csv_template']);

    //get records from database
    $sql = mysqli_query($mysqli,"SELECT client_name FROM clients WHERE client_id = $client_id");
    $row = mysqli_fetch_assoc($sql);

    $client_name = $row['client_name'];

    $delimiter = ",";
    $enclosure = '"';
    $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
    $filename = strtoAZaz09($client_name) . "-Assets-Template.csv";

    //create a file pointer
    $f = fopen('php://memory', 'w');

    //set column headers
    $fields = array('Name', 'Description', 'Type', 'Make', 'Model', 'Serial', 'Asset Tag', 'PIN', 'OS', 'Purchase Date', 'Assigned To', 'Location', 'Physical Location', 'Notes');
    fputcsv($f, $fields, $delimiter, $enclosure, $escape);

    //move back to beginning of file
    fseek($f, 0);

    //set headers to download file rather than displayed
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '";');

    //output all remaining data on a file pointer
    fpassthru($f);
    exit;

}

if (isset($_POST['export_assets_csv'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(1);   // Assets or Tickets/assets/docs (roles audit P4)

    if ($_POST['client_id']) {
        $client_id = intval($_POST['client_id']);
        $client_query = "AND asset_client_id = $client_id";

        $client_row = mysqli_fetch_assoc(mysqli_query($mysqli,"SELECT client_name FROM clients WHERE client_id = $client_id"));
        $client_name = $client_row['client_name'];
        $file_name_prepend = "$client_name-";
    } else {
        $client_query = '';
        $client_id = 0; // for Logging
        $file_name_prepend = "$session_company_name-";
    }

    // Get records from database
    $sql = mysqli_query($mysqli,"SELECT * FROM assets LEFT JOIN contacts ON asset_contact_id = contact_id LEFT JOIN locations ON asset_location_id = location_id LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1 LEFT JOIN clients ON asset_client_id = client_id WHERE asset_archived_at IS NULL $client_query $access_permission_query ORDER BY asset_name ASC");
    $num_rows = mysqli_num_rows($sql);

    if ($num_rows > 0) {
        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = sanitize_filename($file_name_prepend . "Assets-" . date('Y-m-d_H-i-s') . ".csv");

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Name', 'Description', 'Type', 'Make', 'Model', 'Serial Number', 'Asset Tag', 'PIN', 'Operating System', 'Purchase Date', 'Warranty Expire', 'Install Date', 'Assigned To', 'Location', 'Physical Location', 'Notes');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while ($row = mysqli_fetch_assoc($sql)) {
            $lineData = array($row['asset_name'], $row['asset_description'], $row['asset_type'], $row['asset_make'], $row['asset_model'], $row['asset_serial'], $row['asset_tag'], $row['asset_pin'], $row['asset_os'], $row['asset_purchase_date'], $row['asset_warranty_expire'], $row['asset_install_date'], $row['contact_name'], $row['location_name'], $row['asset_physical_location'], $row['asset_notes']);
            \ITFlow\Reports\ReportExport::putRow($f, $lineData);   // formula guard + empty escape (IT-DS-twin-R21)
        }

        //move back to beginning of file
        fseek($f, 0);

        //set headers to download file rather than displayed
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '";');

        //output all remaining data on a file pointer
        fpassthru($f);
    }

    logAction("Asset", "Export", "$session_name exported $num_rows asset(s) to a CSV file", $client_id);

    exit;

}

if (isset($_POST['add_asset_interface'])) {

    // 1) Permissions & CSRF

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    // 2) Gather posted values
    $interface_id = intval($_POST['interface_id'] ?? 0);
    $asset_id     = intval($_POST['asset_id']);

    // Defines $name, $mac, $ip, $ipv6, $port, $notes, $network, $connected_to, etc.
    require_once 'asset_interface_model.php';
    require_once 'asset_validate.php';
    assetNetworkFieldsOrBack($ip, $ipv6, $nat_ip, $mac);

    // 3) Fetch asset info for logging and alert
    $sql   = mysqli_query($mysqli, "
        SELECT asset_name, asset_client_id
        FROM assets
        WHERE asset_id = $asset_id
    ");
    $row        = mysqli_fetch_assoc($sql);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id  = intval($row['asset_client_id']);

    enforceClientAccess();

    // 4) Insert new interface into asset_interfaces (using SET syntax)
    $sql_insert = "
        INSERT INTO asset_interfaces SET
            interface_name       = '$name',
            interface_description= '$description',
            interface_type       = '$type',
            interface_mac        = '$mac',
            interface_ip         = '$ip',
            interface_nat_ip     = '$nat_ip',
            interface_ipv6       = '$ipv6',
            $l3_sql
            interface_notes      = '$notes',
            interface_network_id = $network,
            interface_asset_id   = $asset_id
    ";
    mysqli_query($mysqli, $sql_insert);

    $new_interface_id = mysqli_insert_id($mysqli);

    // If Primary Interface Checked set all interfaces primary to 0 then set the new interface as primary with a 1
    if ($primary_interface) {
        mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_primary = 0 WHERE interface_asset_id = $asset_id");
        mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_primary = 1 WHERE interface_id = $new_interface_id");
    }

    // 5) If user selected a connected interface, insert row in asset_interface_links
    if (!empty($connected_to) && intval($connected_to) > 0) {
        $sql_link = "
            INSERT INTO asset_interface_links SET
                interface_a_id = $new_interface_id,
                interface_b_id = $connected_to
        ";
        mysqli_query($mysqli, $sql_link);
    }

    // 6) Logging
    logAction(
        "Asset Interface",
        "Create",
        "$session_name created interface $name for asset $asset_name",
        $client_id,
        $asset_id
    );

    // 7) Alert message + redirect
    flash_alert("Interface <strong>$name</strong> created");

    redirect();

}

if (isset($_POST['add_asset_multiple_interfaces'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $asset_id = intval($_POST['asset_id']);
    $interface_start = intval($_POST['interface_start']);
    $interfaces = intval($_POST['interfaces']);
    $type = sanitizeInput($_POST['type']);
    $name_prefix = sanitizeInput($_POST['name_prefix']);
    $network = intval($_POST['network']);
    $notes = sanitizeInput($_POST['notes']);

    $sql = mysqli_query($mysqli, "SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row  = mysqli_fetch_assoc($sql);
    $asset_name = sanitizeInput($row['asset_name']);
    $client_id  = intval($row['asset_client_id']);

    enforceClientAccess();

    for ($interface_number = $interface_start; $interface_number < $interface_start + $interfaces; $interface_number++) {

        // Format $interface_number as a 2-digit number
        $formatted_interface_number = str_pad($interface_number, 2, '0', STR_PAD_LEFT);

        $sql_insert = "
            INSERT INTO asset_interfaces SET
                interface_name       = '$name_prefix$formatted_interface_number',
                interface_type       = '$type',
                interface_notes      = '$notes',
                interface_network_id = $network,
                interface_asset_id   = $asset_id
        ";
        mysqli_query($mysqli, $sql_insert);

        logAction("Asset Interface", "Create", "$session_name created interface $name for asset $asset_name", $client_id, $asset_id);
    }

    logAction("Asset Interface", "Bulk Create", "$session_name created $interfaces for asset $asset_name", $client_id, $asset_id);

    flash_alert("Created <strong>$interfaces</strong> Interface(s) for asset <strong>$asset_name</strong>");

    redirect();

}

if (isset($_POST['edit_asset_interface'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    // Interface info
    $interface_id = intval($_POST['interface_id']);
    require_once 'asset_interface_model.php';
    require_once 'asset_validate.php';
    assetNetworkFieldsOrBack($ip, $ipv6, $nat_ip, $mac);
    // sets: $name, $mac, $ip, $ipv6, $port, $notes, $network, $connected_to, etc.

    // 1) Get Asset Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli, "
        SELECT asset_name, asset_client_id, asset_id
        FROM asset_interfaces
        LEFT JOIN assets ON asset_id = interface_asset_id
        WHERE interface_id = $interface_id
    ");
    $row       = mysqli_fetch_assoc($sql);
    $asset_id  = intval($row['asset_id']);
    $asset_name= sanitizeInput($row['asset_name']);
    $client_id = intval($row['asset_client_id']);

    enforceClientAccess();

    // 2) Update the interface details in asset_interfaces
    $sql_update = "
        UPDATE asset_interfaces SET
            interface_name       = '$name',
            interface_description= '$description',
            interface_type       = '$type',
            interface_mac        = '$mac',
            interface_ip         = '$ip',
            interface_nat_ip     = '$nat_ip',
            interface_ipv6       = '$ipv6',
            $l3_sql
            interface_notes      = '$notes',
            interface_network_id = $network
        WHERE interface_id = $interface_id
    ";
    mysqli_query($mysqli, $sql_update);

    // If Primary Interface Checked set all interfaces primary to 0 then set the new interface as primary with a 1
    if ($primary_interface) {
        mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_primary = 0 WHERE interface_asset_id = $asset_id");
        mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_primary = 1 WHERE interface_id = $interface_id");
    }

    // 3) Remove any existing link for this interface (one-to-one)
    $sql_delete_link = "
        DELETE FROM asset_interface_links
        WHERE interface_a_id = $interface_id
           OR interface_b_id = $interface_id
    ";
    mysqli_query($mysqli, $sql_delete_link);

    // 4) If user selected a connected interface, create a new link
    if (!empty($connected_to) && intval($connected_to) > 0) {
        $sql_link = "
            INSERT INTO asset_interface_links SET
                interface_a_id = $interface_id,
                interface_b_id = $connected_to
        ";
        mysqli_query($mysqli, $sql_link);
    }

    // 5) Logging
    logAction(
        "Asset Interface",
        "Edit",
        "$session_name edited interface $name for asset $asset_name",
        $client_id,
        $asset_id
    );

    // 6) Alert and redirect
    flash_alert("Interface <strong>$name</strong> edited");

    redirect();

}

if (isset($_GET['delete_asset_interface'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $interface_id = intval($_GET['delete_asset_interface']);

    // 1) Fetch details for logging / alerts
    $sql = mysqli_query($mysqli, "
        SELECT asset_name, interface_name, asset_client_id, asset_id
        FROM asset_interfaces
        LEFT JOIN assets ON asset_id = interface_asset_id
        WHERE interface_id = $interface_id
    ");
    $row = mysqli_fetch_assoc($sql);
    $asset_id       = intval($row['asset_id']);
    $interface_name = sanitizeInput($row['interface_name']);
    $asset_name     = sanitizeInput($row['asset_name']);
    $client_id      = intval($row['asset_client_id']);

    enforceClientAccess();

    // 2) Delete the interface this cascadingly delete asset_interface_links
    mysqli_query($mysqli, "
        DELETE FROM asset_interfaces
        WHERE interface_id = $interface_id
    ");

    // 3) Logging
    logAction(
        "Asset Interface",
        "Delete",
        "$session_name deleted interface $interface_name from asset $asset_name",
        $client_id,
        $asset_id
    );

    // 4) Alert and redirect
    flash_alert("Interface <strong>$interface_name</strong> deleted", 'error');

    redirect();

}

if (isset($_POST['bulk_edit_asset_interface_type'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $type = sanitizeInput($_POST['bulk_type']);

    if (isset($_POST['interface_ids'])) {

        // Get Count
        $interface_count = count($_POST['interface_ids']);

        foreach($_POST['interface_ids'] as $interface_id) {
            $interface_id = intval($interface_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli, "
                SELECT asset_name, asset_client_id, asset_id
                FROM asset_interfaces
                LEFT JOIN assets ON asset_id = interface_asset_id
                WHERE interface_id = $interface_id
            ");
            $row = mysqli_fetch_assoc($sql);
            $asset_id  = intval($row['asset_id']);
            $asset_name= sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            // Update inteface type
            mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_type = '$type' WHERE interface_id = $interface_id");

            logAction("Asset Interface", "Edit", "$session_name set interface type to $type for asset $asset_name", $client_id, $asset_id);
        }

        logAction("Asset Interface", "Bulk Edit", "$session_name set interface type to $type on $interface_count interfaces for asset $asset_name", $client_id);

        flash_alert("Type set to <strong>$type</strong> on <strong>$interface_count</strong> interfaces.");

    }

    redirect();

}

if (isset($_POST['bulk_edit_asset_interface_network'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $network_id = intval($_POST['bulk_network']);

    // Get Network Name for logging
    $network_name = sanitizeInput(getFieldById('networks', $network_id, 'network_name'));

    if (isset($_POST['interface_ids'])) {

        // Get Count
        $interface_count = count($_POST['interface_ids']);

        foreach($_POST['interface_ids'] as $interface_id) {
            $interface_id = intval($interface_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli, "
                SELECT asset_name, asset_client_id, asset_id
                FROM asset_interfaces
                LEFT JOIN assets ON asset_id = interface_asset_id
                WHERE interface_id = $interface_id
            ");
            $row = mysqli_fetch_assoc($sql);
            $asset_id  = intval($row['asset_id']);
            $asset_name= sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            // Update inteface type
            mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_network_id = $network_id WHERE interface_id = $interface_id");

            logAction("Asset Interface", "Edit", "$session_name set network to $network_name for asset $asset_name", $client_id, $asset_id);
        }

        logAction("Asset Interface", "Bulk Edit", "$session_name set network to $network_name on $interface_count interfaces for asset $asset_name", $client_id);

        flash_alert("Network set to <strong>$network_name</strong> on <strong>$interface_count</strong> interfaces.");
    }

        redirect();

}

if (isset($_POST['bulk_edit_asset_interface_ip_dhcp'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['interface_ids'])) {

        // Get Count
        $interface_count = count($_POST['interface_ids']);

        foreach($_POST['interface_ids'] as $interface_id) {
            $interface_id = intval($interface_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli, "
                SELECT asset_name, asset_client_id, asset_id
                FROM asset_interfaces
                LEFT JOIN assets ON asset_id = interface_asset_id
                WHERE interface_id = $interface_id
            ");
            $row = mysqli_fetch_assoc($sql);
            $asset_id  = intval($row['asset_id']);
            $asset_name= sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            // Update inteface type
            mysqli_query($mysqli,"UPDATE asset_interfaces SET interface_ip = 'DHCP' WHERE interface_id = $interface_id");

            logAction("Asset Interface", "Edit", "$session_name set interface IP to DHCP for asset $asset_name", $client_id, $asset_id);
        }

        logAction("Asset Interface", "Bulk Edit", "$session_name set interface IP to DHCP on $interface_count interfaces for asset $asset_name", $client_id);

        flash_alert("Interface IP set to <strong>DHCP</strong> on <strong>$interface_count</strong> interfaces.");

    }

    redirect();

}

if (isset($_POST['bulk_delete_asset_interfaces'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    if (isset($_POST['interface_ids'])) {

        // Get Count
        $interface_count = count($_POST['interface_ids']);

        foreach($_POST['interface_ids'] as $interface_id) {
            $interface_id = intval($interface_id);

            // Get Asset Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli, "
                SELECT asset_name, interface_name, asset_client_id, asset_id
                FROM asset_interfaces
                LEFT JOIN assets ON asset_id = interface_asset_id
                WHERE interface_id = $interface_id
            ");
            $row = mysqli_fetch_assoc($sql);
            $asset_id = intval($row['asset_id']);
            $interface_name = sanitizeInput($row['interface_name']);
            $asset_name = sanitizeInput($row['asset_name']);
            $client_id = intval($row['asset_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli, "DELETE FROM asset_interfaces WHERE interface_id = $interface_id");

            logAction("Asset Interface", "Delete", "$session_name deleted interface $interface_name from asset $asset_name", $client_id, $asset_id);
        }

        logAction("Asset Interface", "Bulk Delete", "$session_name deleted $interface_count interfaces for asset $asset_name", $client_id);

        flash_alert("<strong>$interface_count</strong> interfaces deleted.", 'error');
    }

        redirect();

}

if (isset($_POST["import_client_asset_interfaces_csv"])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(2);   // Assets or Tickets/assets/docs (roles audit P4)

    $asset_id = intval($_POST['asset_id']);
    $file_name = $_FILES["file"]["tmp_name"];

    // Get Asset Details for logging
    $sql_asset = mysqli_query($mysqli,"SELECT * FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql_asset);
    $client_id = intval($row['asset_client_id']);
    $asset_name = sanitizeInput($row['asset_name']);

    enforceClientAccess();

    $error = false;

    if (!empty($_FILES["file"]["tmp_name"])) {
        $file_name = $_FILES["file"]["tmp_name"];
    } else {
        flash_alert("Please select a file to upload.", 'error');
        redirect();
    }

    //Check file is CSV
    $file_extension = strtolower(end(explode('.',$_FILES['file']['name'])));
    $allowed_file_extensions = array('csv');
    if (in_array($file_extension,$allowed_file_extensions) === false) {
        $error = true;
        flash_alert("Bad file extension", 'error');
    }

    //Check file isn't empty
    elseif ($_FILES["file"]["size"] < 1) {
        $error = true;
        flash_alert("Bad file size (empty?)", 'error');
    }

    //(Else)Check column count (Name, Description, Type, MAC, IP, NAT IP, IPv6, Network)
    $f = fopen($file_name, "r");
    $f_columns = fgetcsv($f, 1000, ",", '"', '');
    if (!$error & count($f_columns) != 8) {
        $error = true;
        flash_alert("Bad column count.", 'error');
    }

    //Else, parse the file
    if (!$error) {
        $file = fopen($file_name, "r");
        fgetcsv($file, 1000, ",", '"', ''); // Skip first line
        $row_count = 0;
        $duplicate_count = 0;
        while(($column = fgetcsv($file, 1000, ",", '"', '')) !== false) {

            // Default variables (if undefined)
            $description = $type = $mac = $ip = $nat_ip = $ipv6 = $network = '';
            $network_id = 0;

            $duplicate_detect = 0;
            if (isset($column[0])) {
                $name = sanitizeInput($column[0]);
                if (mysqli_num_rows(mysqli_query($mysqli,"SELECT interface_name FROM asset_interfaces WHERE interface_asset_id = $asset_id AND interface_name = '$name'")) > 0) {
                    $duplicate_detect = 1;
                }
            }
            if (!empty($column[1])) {
                $description = sanitizeInput($column[1]);
            }
            if (!empty($column[2])) {
                $type = sanitizeInput($column[2]);
            }
            if (!empty($column[3])) {
                $mac = sanitizeInput($column[3]);
            }
            if (!empty($column[4])) {
                $ip = sanitizeInput($column[4]);
            }
            if (!empty($column[5])) {
                $nat_ip = sanitizeInput($column[5]);
            }
            if (!empty($column[6])) {
                $ipv6 = sanitizeInput($column[6]);
            }
            if (!empty($column[7])) {
                $network = sanitizeInput($column[7]);
                if ($network) {
                    $sql_network = mysqli_query($mysqli,"SELECT * FROM networks WHERE network_name = '$network' AND network_archived_at IS NULL AND network_client_id = $client_id");
                    $row = mysqli_fetch_assoc($sql_network);
                    $network_id = intval($row['network_id']);
                }
            }

            // Check if duplicate was detected
            if ($duplicate_detect == 0) {
                //Add
                mysqli_query($mysqli,"INSERT INTO asset_interfaces SET interface_name = '$name', interface_description = '$description', interface_type = '$type', interface_mac = '$mac', interface_ip = '$ip', interface_nat_ip = '$nat_ip', interface_ipv6 = '$ipv6', interface_network_id = $network_id, interface_asset_id = $asset_id");

                $row_count = $row_count + 1;
            } else {
                $duplicate_count = $duplicate_count + 1;
            }
        }
        fclose($file);

        logAction("Asset", "Import", "$session_name imported $row_count interfaces(s) to asset $asset_name via CSV file", $client_id);

        flash_alert("<strong>$row_count</strong> Interfaces(s) added to asset <strong>$asset_name</stong>, <strong>$duplicate_count</strong> duplicate(s) detected");

        redirect();

    }

    //Check for any errors, if there are notify user and redirect
    if ($error) {
        redirect();
    }

}

if (isset($_GET['download_client_asset_interfaces_csv_template'])) {
    $asset_id = intval($_GET['download_client_asset_interfaces_csv_template']);

    //get records from database
    $sql = mysqli_query($mysqli,"SELECT asset_name, asset_client_id FROM assets WHERE asset_id = $asset_id");
    $row = mysqli_fetch_assoc($sql);

    $asset_name = $row['asset_name'];

    $delimiter = ",";
    $enclosure = '"';
    $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
    $filename = strtoAZaz09($asset_name) . "-Asset-Interfaces-Template.csv";

    //create a file pointer
    $f = fopen('php://memory', 'w');

    //set column headers
    $fields = array('Name', 'Description', 'Type', 'MAC', 'IP', 'NAT IP', 'IPv6', 'Network');
    fputcsv($f, $fields, $delimiter, $enclosure, $escape);

    //move back to beginning of file
    fseek($f, 0);

    //set headers to download file rather than displayed
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '";');

    //output all remaining data on a file pointer
    fpassthru($f);
    exit;

}

if (isset($_POST['export_client_asset_interfaces_csv'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceAssetPermission(1);   // Assets or Tickets/assets/docs (roles audit P4)

    $asset_id = intval($_POST['asset_id']);

    $client_id = intval(getFieldById('assets', $asset_id, 'asset_client_id'));

    enforceClientAccess();

    //get records from database
    $sql = mysqli_query($mysqli,"SELECT * FROM asset_interfaces LEFT JOIN assets ON asset_id = interface_asset_id LEFT JOIN networks ON interface_network_id = network_id LEFT JOIN clients ON asset_client_id = client_id WHERE asset_id = $asset_id AND interface_archived_at IS NULL ORDER BY interface_name ASC");
    $row = mysqli_fetch_assoc($sql);

    $num_rows = mysqli_num_rows($sql);

    if ($num_rows > 0) {
        mysqli_data_seek($sql, 0); // <— rewind to the start

        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = strtoAZaz09($asset_name) . "-Interfaces-" . date('Y-m-d') . ".csv";

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Name', 'Description', 'Type', 'MAC', 'IP', 'NAT IP', 'IPv6', 'Network');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while($row = mysqli_fetch_assoc($sql)) {
            $lineData = array($row['interface_name'], $row['interface_description'], $row['interface_type'], $row['interface_mac'], $row['interface_ip'], $row['interface_nat_ip'], $row['interface_ipv6'], $row['network_name']);
            \ITFlow\Reports\ReportExport::putRow($f, $lineData);   // formula guard + empty escape (IT-DS-twin-R21)
        }

        //move back to beginning of file
        fseek($f, 0);

        //set headers to download file rather than displayed
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '";');

        //output all remaining data on a file pointer
        fpassthru($f);
    }

    logAction("Asset Interface", "Export", "$session_name exported $num_rows interfaces(s) to a CSV file", $client_id);

    exit;

}
