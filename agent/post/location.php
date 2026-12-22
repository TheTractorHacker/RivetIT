<?php

/*
 * RivetIT - GET/POST request handler for client physical locations/sites
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if(isset($_POST['add_location'])){

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    require_once 'location_model.php';

    // No department dropdown when adding from the standalone Locations page -
    // a location is an independent entity now; 0 = not owned by any one
    // department (departments can still be optionally linked below).
    $client_id = intval($_POST['client_id'] ?? 0);

    if ($client_id > 0) {
        enforceClientAccess($client_id);
    }

    if(!file_exists("../uploads/clients/$client_id")) {
        mkdirMissing("../uploads/clients/$client_id");
    }

    // Geocoded once here at save time and cached, not looked up again on
    // every page view - see geocodeAddress()'s own doc comment for why.
    $geocoded = geocodeAddress($address, $city, $state, $zip, $country);
    $location_latitude_sql = $geocoded ? $geocoded[0] : 'NULL';
    $location_longitude_sql = $geocoded ? $geocoded[1] : 'NULL';

    mysqli_query($mysqli,"INSERT INTO locations SET location_name = '$name', location_description = '$description', location_country = '$country', location_latitude = $location_latitude_sql, location_longitude = $location_longitude_sql, location_address = '$address', location_city = '$city', location_state = '$state', location_zip = '$zip', location_phone_country_code = '$phone_country_code', location_phone = '$phone', location_phone_extension = '$extension', location_fax_country_code = '$fax_country_code', location_fax = '$fax', location_hours = '$hours', location_wan_ip = '$wan_ip', location_notes = '$notes', location_contact_id = $contact, location_client_id = $client_id");

    $location_id = mysqli_insert_id($mysqli);

    // Add Tags
    if (isset($_POST['tags'])) {
        foreach($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO location_tags SET location_id = $location_id, tag_id = $tag");
        }
    }

    // Optional Departments tab - additional departments that use this
    // location, separate from (and not required to match) the single
    // "owning" location_client_id above.
    if (isset($_POST['departments']) && is_array($_POST['departments'])) {
        foreach ($_POST['departments'] as $department_id) {
            $department_id = intval($department_id);
            if ($department_id > 0) {
                mysqli_query($mysqli, "INSERT IGNORE INTO department_sites SET client_id = $department_id, location_id = $location_id");
            }
        }
    }

    // Update Primary location in clients if primary location is checked
    if ($location_primary == 1) {
        mysqli_query($mysqli,"UPDATE locations SET location_primary = 0 WHERE location_client_id = $client_id");
        mysqli_query($mysqli,"UPDATE locations SET location_primary = 1 WHERE location_id = $location_id");
    }

    if (isset($_FILES['file']['tmp_name'])) {
        if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

            $file_tmp_path = $_FILES['file']['tmp_name'];

            // directory in which the uploaded file will be moved
            $upload_file_dir = "../uploads/clients/$client_id/";
            $dest_path = $upload_file_dir . $new_file_name;

            move_uploaded_file($file_tmp_path, $dest_path);

            mysqli_query($mysqli,"UPDATE locations SET location_photo = '$new_file_name' WHERE location_id = $location_id");

        }
    }

    logAction("Location", "Create", "$session_name created location $name", $client_id, $location_id);

    flash_alert("Location <strong>$name</strong> created.");

    redirect();

}

if (isset($_POST['use_seen_wan_ip'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $location_id = intval($_POST['location_id'] ?? 0);
    $seen_ip = trim((string) ($_POST['seen_ip'] ?? ''));

    $loc = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT location_name, location_client_id, location_wan_ip FROM locations WHERE location_id = $location_id"));
    if (!$loc) {
        flash_alert("Location not found", 'error');
        redirect();
    }
    $client_id = intval($loc['location_client_id']);
    enforceClientAccess();

    // Only an address the location's own devices really report can be adopted (not whatever the request says).
    $seen_now = \ITFlow\Assets\PublicIp::seenAtLocation($mysqli, $location_id);
    if (!isset($seen_now[$seen_ip])) {
        flash_alert("No device at this location reports that IP any more", 'error');
        redirect();
    }
    $list = \ITFlow\Assets\PublicIp::parseList((string) $loc['location_wan_ip']);
    if (!in_array($seen_ip, $list, true)) { $list[] = $seen_ip; }
    $new_value = sanitizeInput(implode(', ', $list));
    $loc_name = sanitizeInput($loc['location_name']);

    mysqli_query($mysqli, "UPDATE locations SET location_wan_ip = '$new_value' WHERE location_id = $location_id");
    logAction("Location", "Edit", "$session_name added WAN IP $seen_ip to location $loc_name (reported by its devices)", $client_id, $location_id);
    flash_alert("WAN IP <strong>" . htmlspecialchars($seen_ip) . "</strong> added to <strong>$loc_name</strong>");
    redirect();

}

if(isset($_POST['edit_location'])){

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    require_once 'location_model.php';

    $location_id = intval($_POST['location_id']);

    // Get old location photo + address/coordinates (the latter so we can
    // skip re-geocoding - and burning a Nominatim request - on a save that
    // doesn't actually change the address, e.g. just editing hours or notes)
    $sql = mysqli_query($mysqli,"SELECT location_photo, location_client_id, location_address, location_city, location_state, location_zip, location_country, location_latitude, location_longitude FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    $existing_file_name = sanitizeInput($row['location_photo']);
    $client_id = intval($row['location_client_id']);
    $address_unchanged = ($row['location_address'] === $address && $row['location_city'] === $city
        && $row['location_state'] === $state && $row['location_zip'] === $zip && $row['location_country'] === $country);

    // Unowned (no primary department) locations skip the check below, same
    // reasoning as the add_location handler above - empty($client_id) in
    // enforceClientAccess() would otherwise deny access outright.
    if ($client_id > 0) {
        enforceClientAccess($client_id);
    }

    if(!file_exists("../uploads/clients/$client_id")) {
        mkdirMissing("../uploads/clients/$client_id");
    }

    // Re-geocode when the address CHANGED, and also when it did not change but we
    // still have no coordinates. Without that second condition a location saved
    // before geocoding existed could never acquire coordinates at all: the address
    // matches itself, so the cached branch ran and wrote NULL over NULL forever.
    // Re-saving the record looked like it should fix the missing map pin, and
    // silently did nothing.
    $has_coords = $row['location_latitude'] !== null && $row['location_longitude'] !== null;
    if ($address_unchanged && $has_coords) {
        $location_latitude_sql = $row['location_latitude'];
        $location_longitude_sql = $row['location_longitude'];
    } else {
        $geocoded = geocodeAddress($address, $city, $state, $zip, $country);
        $location_latitude_sql = $geocoded ? $geocoded[0] : 'NULL';
        $location_longitude_sql = $geocoded ? $geocoded[1] : 'NULL';
    }

    mysqli_query($mysqli,"UPDATE locations SET location_name = '$name', location_description = '$description', location_country = '$country', location_latitude = $location_latitude_sql, location_longitude = $location_longitude_sql, location_address = '$address', location_city = '$city', location_state = '$state', location_zip = '$zip',  location_phone_country_code = '$phone_country_code', location_phone = '$phone', location_phone_extension = '$extension',  location_fax_country_code = '$fax_country_code', location_fax = '$fax', location_hours = '$hours', location_wan_ip = '$wan_ip', location_notes = '$notes', location_contact_id = $contact WHERE location_id = $location_id");

    // Update Primay location in clients if primary location is checked
    if ($location_primary == 1) {
        mysqli_query($mysqli,"UPDATE locations SET location_primary = 0 WHERE location_client_id = $client_id");
        mysqli_query($mysqli,"UPDATE locations SET location_primary = 1 WHERE location_id = $location_id");
    }

    // Tags
    // Delete existing tags
    mysqli_query($mysqli, "DELETE FROM location_tags WHERE location_id = $location_id");

    // Add new tags
    if (isset($_POST['tags'])) {
        foreach($_POST['tags'] as $tag) {
            $tag = intval($tag);
            mysqli_query($mysqli, "INSERT INTO location_tags SET location_id = $location_id, tag_id = $tag");
        }
    }

    // Optional Departments tab - full sync (delete then re-add) since editing
    // can also remove a previously-linked department, unlike the add flow.
    mysqli_query($mysqli, "DELETE FROM department_sites WHERE location_id = $location_id");
    if (isset($_POST['departments']) && is_array($_POST['departments'])) {
        foreach ($_POST['departments'] as $department_id) {
            $department_id = intval($department_id);
            if ($department_id > 0) {
                mysqli_query($mysqli, "INSERT IGNORE INTO department_sites SET client_id = $department_id, location_id = $location_id");
            }
        }
    }

    if ($new_file_name = checkFileUpload($_FILES['file'], array('jpg', 'jpeg', 'gif', 'png', 'webp'))) {

        $file_tmp_path = $_FILES['file']['tmp_name'];

        // directory in which the uploaded file will be moved
        $upload_file_dir = "../uploads/clients/$client_id/";
        $dest_path = $upload_file_dir . $new_file_name;

        move_uploaded_file($file_tmp_path, $dest_path);

        //Delete old file
        if (isUploadReferenceName($existing_file_name)) { unlink("../uploads/clients/$client_id/$existing_file_name"); }

        mysqli_query($mysqli,"UPDATE locations SET location_photo = '$new_file_name' WHERE location_id = $location_id");

    }

    logAction("Location", "Edit", "$session_name edited location $name", $client_id, $location_id);

    flash_alert("Location <strong>$name</strong> updated");

    redirect();

}

if(isset($_GET['archive_location'])){

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $location_id = intval($_GET['archive_location']);

    // Get Location Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    $location_name = sanitizeInput($row['location_name']);
    $client_id = intval($row['location_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE locations SET location_archived_at = NOW() WHERE location_id = $location_id");

    logAction("Location", "Archive", "$session_name archived location $location_name", $client_id, $location_id);

    flash_alert("Location <strong>$location_name</strong> archived", 'error');

    redirect();

}

if(isset($_GET['restore_location'])){

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 2);

    $location_id = intval($_GET['restore_location']);

    // Get Location Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    $location_name = sanitizeInput($row['location_name']);
    $client_id = intval($row['location_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE locations SET location_archived_at = NULL WHERE location_id = $location_id");

    logAction("Location", "Restore", "$session_name restored location $location_name", $client_id, $location_id);

    flash_alert("Location <strong>$location_name</strong> restored");

    redirect();

}

if(isset($_GET['delete_location'])){

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_client', 3);

    $location_id = intval($_GET['delete_location']);

    // Get Location Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
    $row = mysqli_fetch_assoc($sql);
    $location_name = sanitizeInput($row['location_name']);
    $client_id = intval($row['location_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM locations WHERE location_id = $location_id");

    logAction("Location", "Delete", "$session_name deleted location $location_name", $client_id);

    flash_alert("Location <strong>$location_name</strong> deleted", 'error');

    redirect();

}

if (isset($_POST['bulk_assign_location_tags'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    // Assign Tags to Selected
    if (isset($_POST['location_ids'])) {

        // Get Selected Count
        $count = count($_POST['location_ids']);

        foreach($_POST['location_ids'] as $location_id) {
            $location_id = intval($location_id);

            // Get Contact Details for Logging
            $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
            $row = mysqli_fetch_assoc($sql);
            $location_name = sanitizeInput($row['location_name']);
            $client_id = intval($row['location_client_id']);

            enforceClientAccess();

            if($_POST['bulk_remove_tags']) {
                // Delete tags if chosed to do so
                mysqli_query($mysqli, "DELETE FROM location_tags WHERE location_id = $location_id");
            }

            // Add new tags
            if (isset($_POST['bulk_tags'])) {
                foreach($_POST['bulk_tags'] as $tag) {
                    $tag = intval($tag);

                    $sql = mysqli_query($mysqli,"SELECT * FROM location_tags WHERE location_id = $location_id AND tag_id = $tag");
                    if (mysqli_num_rows($sql) == 0) {
                        mysqli_query($mysqli, "INSERT INTO location_tags SET location_id = $location_id, tag_id = $tag");
                    }
                }
            }

            logAction("Location", "Edit", "$session_name assigned tags to location $location_name", $client_id, $location_id);

        } // End Assign Location Loop

        logAction("Location", "Bulk Edit", "$session_name assigned tags to $count location(s)", $client_id);

        flash_alert("Assigned tags for <strong>$count</strong> locations");

    }

    redirect();

}

if (isset($_POST['bulk_archive_locations'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    if (isset($_POST['location_ids'])) {

        $count = 0; // Default 0

        // Cycle through array and archive each contact
        foreach ($_POST['location_ids'] as $location_id) {

            $location_id = intval($location_id);

            // Get Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id, location_primary FROM locations WHERE location_id = $location_id");
            $row = mysqli_fetch_assoc($sql);
            $location_name = sanitizeInput($row['location_name']);
            $location_primary = intval($row['location_primary']);
            $client_id = intval($row['location_client_id']);

            enforceClientAccess();

            if($location_primary == 0) {
                mysqli_query($mysqli,"UPDATE locations SET location_archived_at = NOW() WHERE location_id = $location_id");

                // Individual Contact logging
                logAction("Location", "Archive", "$session_name archived location $location_name", $client_id, $location_id);

                $count++;
            }

        }

        logAction("Location", "Bulk Archive", "$session_name archived $count location(s)");

        flash_alert("Archived <strong>$count</strong> location(s)", 'error');

    }

    redirect();

}

if (isset($_POST['bulk_restore_locations'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    if (isset($_POST['location_ids'])) {

        // Get Selected Count
        $count = count($_POST['location_ids']);

        // Cycle through array and restore
        foreach ($_POST['location_ids'] as $location_id) {

            $location_id = intval($location_id);

            // Get Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
            $row = mysqli_fetch_assoc($sql);
            $location_name = sanitizeInput($row['location_name']);
            $client_id = intval($row['location_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli,"UPDATE locations SET location_archived_at = NULL WHERE location_id = $location_id");

            logAction("Location", "Restore", "$session_name restored location $location_name", $client_id, $location_id);

        }

        logAction("Location", "Bulk Restore", "$session_name restored $count location(s)", $client_id);

        flash_alert("Restored <strong>$count</strong> location(s)");

    }

    redirect();

}

if (isset($_POST['bulk_delete_locations'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 3);

    if (isset($_POST['location_ids'])) {

        // Get Selected Count
        $count = count($_POST['location_ids']);

        // Cycle through array and delete each record
        foreach ($_POST['location_ids'] as $location_id) {

            $location_id = intval($location_id);

            // Get Name and Client ID for logging and alert message
            $sql = mysqli_query($mysqli,"SELECT location_name, location_client_id FROM locations WHERE location_id = $location_id");
            $row = mysqli_fetch_assoc($sql);
            $location_name = sanitizeInput($row['location_name']);
            $client_id = intval($row['location_client_id']);

            enforceClientAccess();

            mysqli_query($mysqli, "DELETE FROM locations WHERE location_id = $location_id AND location_client_id = $client_id");

            logAction("Location", "Delete", "$session_name deleted location $location_name", $client_id);

        }

        logAction("Location", "Bulk Delete", "$session_name deleted $count location(s)", $client_id);

        flash_alert("Deleted <strong>$count</strong> location(s)", 'error');

    }

    redirect();

}

if(isset($_POST['export_locations_csv'])){

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client');

    if ($_POST['client_id']) {
        $client_id = intval($_POST['client_id']);
        enforceClientAccess($client_id);   // before the name goes into the file name
        $client_query = "AND location_client_id = $client_id";
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
    } else {
        $client_query = '';
        $client_id = 0;
        $file_name_prepend = "$session_company_name-";
    }

    //Locations
    $sql = mysqli_query($mysqli,"SELECT * FROM locations LEFT JOIN clients ON client_id = location_client_id WHERE location_archived_at IS NULL AND client_archived_at IS NULL $client_query $access_permission_query ORDER BY location_name ASC");

    $num_rows = mysqli_num_rows($sql);

    if($num_rows > 0) {
        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = sanitize_filename($file_name_prepend . "Locations-" . date('Y-m-d_H-i-s') . ".csv");

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Name', 'Description', 'Address', 'City', 'State', 'Postal Code', 'Phone', 'Hours');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while($row = $sql->fetch_assoc()){
            $lineData = array($row['location_name'], $row['location_description'], $row['location_address'], $row['location_city'], $row['location_state'], $row['location_zip'], $row['location_phone'], $row['location_hours']);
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

    logAction("Location", "Export", "$session_name exported $num_rows location(s) to a CSV file", $client_id);

    exit;

}

if (isset($_POST["import_locations_csv"])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_client', 2);

    $client_id = intval($_POST['client_id']);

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
    if(in_array($file_extension,$allowed_file_extensions) === false){
        $error = true;
        flash_alert("Bad file extension", 'error');
    }

    //Check file isn't empty
    elseif($_FILES["file"]["size"] < 1){
        $error = true;
        flash_alert("Bad file size (empty?)", 'error');
    }

    //(Else)Check column count
    $f = fopen($file_name, "r");
    $f_columns = fgetcsv($f, 1000, ",", '"', '');
    if(!$error & count($f_columns) != 8) {
        $error = true;
        flash_alert("Bad column count.", 'error');
    }

    //Else, parse the file
    if(!$error){
        $file = fopen($file_name, "r");
        fgetcsv($file, 1000, ",", '"', ''); // Skip first line
        $row_count = 0;
        $duplicate_count = 0;
        while(($column = fgetcsv($file, 1000, ",", '"', '')) !== false){
            $duplicate_detect = 0;
            if(isset($column[0])){
                $name = sanitizeInput($column[0]);
                if(mysqli_num_rows(mysqli_query($mysqli,"SELECT * FROM locations WHERE location_name = '$name' AND location_client_id = $client_id")) > 0){
                    $duplicate_detect = 1;
                }
            }
            if(isset($column[1])){
                $description = sanitizeInput($column[1]);
            }
            if(isset($column[2])){
                $address = sanitizeInput($column[2]);
            }
            if(isset($column[3])){
                $city = sanitizeInput($column[3]);
            }
            if(isset($column[4])){
                $state = sanitizeInput($column[4]);
            }
            if(isset($column[5])){
                $zip = sanitizeInput($column[5]);
            }
            if(isset($column[6])){
                $phone = preg_replace("/[^0-9]/", '',$column[6]);
            }
            if(isset($column[7])){
                $hours = sanitizeInput($column[7]);
            }

            // Check if duplicate was detected
            if($duplicate_detect == 0){
                //Add
                mysqli_query($mysqli,"INSERT INTO locations SET location_name = '$name', location_description = '$description', location_address = '$address', location_city = '$city', location_state = '$state', location_zip = '$zip', location_phone = '$phone', location_hours = '$hours', location_client_id = $client_id");
                $row_count = $row_count + 1;
            }else{
                $duplicate_count = $duplicate_count + 1;
            }
        }
        fclose($file);

        logAction("Location", "Import", "$session_name imported $row_count location(s). $duplicate_count duplicate(s) found and not imported", $client_id);

        flash_alert("$row_count Location(s) imported, $duplicate_count duplicate(s) detected and not imported");

        redirect();
    }
    //Check for any errors, if there are notify user and redirect
    if($error) {
        redirect();
    }

}

if(isset($_GET['download_locations_csv_template'])){

    $delimiter = ",";
    $enclosure = '"';
    $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
    $filename = "Locations-Template.csv";

    //create a file pointer
    $f = fopen('php://memory', 'w');

    //set column headers
    $fields = array('Name', 'Description', 'Address', 'City', 'State', 'Postal Code', 'Phone', 'Hours');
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
