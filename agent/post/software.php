<?php

/*
 * RivetIT - GET/POST request handler for client software & licenses
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_software_from_template'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    // GET POST Data
    $client_id = intval($_POST['client_id']);
    $software_template_id = intval($_POST['software_template_id']);

    enforceClientAccess();

    // GET Software Template Info
    $sql_software_templates = mysqli_query($mysqli,"SELECT * FROM software_templates WHERE software_template_id = $software_template_id");
    $row = mysqli_fetch_assoc($sql_software_templates);
    $name = sanitizeInput($row['software_template_name']);
    $version = sanitizeInput($row['software_template_version']);
    $description = sanitizeInput($row['software_template_description']);
    $type = sanitizeInput($row['software_template_type']);
    $license_type = sanitizeInput($row['software_template_license_type']);
    $notes = sanitizeInput($row['software_template_notes']);
    $vendor = intval($_POST['vendor'] ?? 0);

    // Tenant isolation: the department's own vendors and shared central vendors only (includes/vendor_sharing.php)
    enforceVendorAssignable($vendor, $client_id);

    // Software add query
    mysqli_query($mysqli,"INSERT INTO software SET software_name = '$name', software_version = '$version', software_description = '$description', software_type = '$type', software_license_type = '$license_type', software_notes = '$notes', software_vendor_id = $vendor, software_client_id = $client_id");

    $software_id = mysqli_insert_id($mysqli);
    (new \ITFlow\Links\VendorRoles($mysqli))->mirrorPrimary('software', intval($software_id));

    logAction("Software", "Create", "$session_name created software $name using template", $client_id, $software_id);

    flash_alert("Software <strong>$name</strong> created from template");

    redirect();

}

if (isset($_POST['add_software'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $client_id = intval($_POST['client_id']);
    $name = sanitizeInput($_POST['name']);
    $version = sanitizeInput($_POST['version']);
    $description = sanitizeInput($_POST['description']);
    $type = sanitizeInput($_POST['type']);
    $license_type = sanitizeInput($_POST['license_type']);
    $notes = sanitizeInput($_POST['notes']);
    // The license key is stored wrapped (encryptSetting), like every other stored secret.
    require_once __DIR__ . '/../../includes/security_crypto.php';
    $key = mysqli_real_escape_string($mysqli, secWrapIfPlain(trim(strip_tags((string) ($_POST['key'] ?? '')))));
    $seats = intval($_POST['seats']);
    $purchase_reference = sanitizeInput($_POST['purchase_reference']);
    $purchase = sanitizeInput($_POST['purchase']);
    if (empty($purchase)) {
        $purchase = "NULL";
    } else {
        $purchase = "'" . $purchase . "'";
    }
    $expire = sanitizeInput($_POST['expire']);
    if (empty($expire)) {
        $expire = "NULL";
    } else {
        $expire = "'" . $expire . "'";
    }
    $notes = sanitizeInput($_POST['notes']);
    $vendor = intval($_POST['vendor'] ?? 0);

    enforceClientAccess();

    enforceVendorAssignable($vendor, $client_id);

    mysqli_query($mysqli,"INSERT INTO software SET software_name = '$name', software_version = '$version', software_description = '$description', software_type = '$type', software_key = '$key', software_license_type = '$license_type', software_seats = $seats, software_purchase_reference = '$purchase_reference', software_purchase = $purchase, software_expire = $expire, software_notes = '$notes', software_vendor_id = $vendor, software_client_id = $client_id");

    $software_id = mysqli_insert_id($mysqli);
    (new \ITFlow\Links\VendorRoles($mysqli))->mirrorPrimary('software', intval($software_id));

    $alert_extended = "";

    // Add Asset Licenses
    if (isset($_POST['assets'])) {
        foreach($_POST['assets'] as $asset) {
            $asset_id = intval($asset);
            // Only assets of the license's own department can be linked (a forged id from another department is ignored)
            mysqli_query($mysqli,"INSERT IGNORE INTO software_assets (software_id, asset_id) SELECT $software_id, asset_id FROM assets WHERE asset_id = $asset_id AND asset_client_id = $client_id");
        }
    }

    // Add Contact Licenses
    if (isset($_POST['contacts'])) {
        foreach($_POST['contacts'] as $contact) {
            $contact = intval($contact);
            mysqli_query($mysqli,"INSERT IGNORE INTO software_contacts (software_id, contact_id) SELECT $software_id, contact_id FROM contacts WHERE contact_id = $contact AND contact_client_id = $client_id");
        }
    }

    logAction("Software", "Create", "$session_name created software $name", $client_id, $software_id);

    flash_alert("Software <strong>$name</strong> created $alert_extended");

    redirect();

}

if (isset($_POST['edit_software'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support', 2);

    $software_id = intval($_POST['software_id']);
    $name = sanitizeInput($_POST['name']);
    $version = sanitizeInput($_POST['version']);
    $description = sanitizeInput($_POST['description']);
    $type = sanitizeInput($_POST['type']);
    $license_type = sanitizeInput($_POST['license_type']);
    $notes = sanitizeInput($_POST['notes']);
    // The license key is stored wrapped (encryptSetting), like every other stored secret.
    require_once __DIR__ . '/../../includes/security_crypto.php';
    $key = mysqli_real_escape_string($mysqli, secWrapIfPlain(trim(strip_tags((string) ($_POST['key'] ?? '')))));
    $seats = intval($_POST['seats']);
    $purchase_reference = sanitizeInput($_POST['purchase_reference']);
    $purchase = sanitizeInput($_POST['purchase']);
    if (empty($purchase)) {
        $purchase = "NULL";
    } else {
        $purchase = "'" . $purchase . "'";
    }
    $expire = sanitizeInput($_POST['expire']);
    if (empty($expire)) {
        $expire = "NULL";
    } else {
        $expire = "'" . $expire . "'";
    }
    $notes = sanitizeInput($_POST['notes']);
    $vendor = intval($_POST['vendor'] ?? 0);

    $client_id = intval(getFieldById('software', $software_id, 'software_client_id'));

    enforceClientAccess();

    $old_primary_vendor = intval(getFieldById('software', $software_id, 'software_vendor_id'));
    enforceVendorAssignable($vendor, $client_id, $old_primary_vendor);   // an unchanged vendor always saves (history, a vendor since un-shared)
    // a key that can't be read was shown as an empty field: empty keeps it
    $stored_key = (string) (mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT software_key FROM software WHERE software_id = $software_id"))['software_key'] ?? '');
    if (trim((string) ($_POST['key'] ?? '')) === '' && secUnreadable($stored_key)) {
        $key = mysqli_real_escape_string($mysqli, $stored_key);
    }
    mysqli_query($mysqli,"UPDATE software SET software_name = '$name', software_version = '$version', software_description = '$description', software_type = '$type', software_key = '$key', software_license_type = '$license_type', software_seats = $seats, software_purchase_reference = '$purchase_reference', software_purchase = $purchase, software_expire = $expire, software_notes = '$notes', software_vendor_id = $vendor WHERE software_id = $software_id");
    (new \ITFlow\Links\VendorRoles($mysqli))->mirrorPrimary('software', $software_id, $old_primary_vendor);


    // Update Asset Licenses
    mysqli_query($mysqli,"DELETE software_assets FROM software_assets JOIN assets ON assets.asset_id = software_assets.asset_id WHERE software_assets.software_id = $software_id AND assets.asset_client_id = $client_id");
    if (isset($_POST['assets'])) {
        foreach($_POST['assets'] as $asset) {
            $asset = intval($asset);
            mysqli_query($mysqli,"INSERT IGNORE INTO software_assets (software_id, asset_id) SELECT $software_id, asset_id FROM assets WHERE asset_id = $asset AND asset_client_id = $client_id");
        }
    }

    // Update Contact Licenses
    mysqli_query($mysqli,"DELETE software_contacts FROM software_contacts JOIN contacts ON contacts.contact_id = software_contacts.contact_id WHERE software_contacts.software_id = $software_id AND contacts.contact_client_id = $client_id");
    if (isset($_POST['contacts'])) {
        foreach($_POST['contacts'] as $contact) {
            $contact = intval($contact);
            mysqli_query($mysqli,"INSERT IGNORE INTO software_contacts (software_id, contact_id) SELECT $software_id, contact_id FROM contacts WHERE contact_id = $contact AND contact_client_id = $client_id");
        }
    }

    logAction("Software", "Edit", "$session_name edited software $name", $client_id, $software_id);

    flash_alert("Software <strong>$name</strong> updated");

    redirect();

}

if (isset($_GET['archive_software'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 2);

    $software_id = intval($_GET['archive_software']);

    // Get Software Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT software_name, software_client_id FROM software WHERE software_id = $software_id");
    $row = mysqli_fetch_assoc($sql);
    $software_name = sanitizeInput($row['software_name']);
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"UPDATE software SET software_archived_at = NOW() WHERE software_id = $software_id");

    // Remove Software Relations
    mysqli_query($mysqli,"DELETE FROM software_contacts WHERE software_id = $software_id");
    mysqli_query($mysqli,"DELETE FROM software_assets WHERE software_id = $software_id");

    logAction("Software", "Archive", "$session_name archived software $software_name and removed all device/user license associations", $client_id, $software_id);

    flash_alert("Software <strong>$software_name</strong> archived and removed all device/user license associations", 'error');

    redirect();

}

if (isset($_GET['delete_software'])) {

    validateCSRFToken($_GET['csrf_token']);

    enforceUserPermission('module_support', 3);

    $software_id = intval($_GET['delete_software']);

    // Get Software Name and Client ID for logging and alert message
    $sql = mysqli_query($mysqli,"SELECT software_name, software_client_id FROM software WHERE software_id = $software_id");
    $row = mysqli_fetch_assoc($sql);
    $software_name = sanitizeInput($row['software_name']);
    $client_id = intval($row['software_client_id']);

    enforceClientAccess();

    mysqli_query($mysqli,"DELETE FROM software WHERE software_id = $software_id");

    logAction("Software", "Delete", "$session_name deleted software $software_name and removed all device/user license associations", $client_id);

    flash_alert("Software <strong>$software_name</strong> deleted and removed all device/user license associations", 'error');

    redirect();

}

if (isset($_POST['export_software_csv'])) {

    validateCSRFToken($_POST['csrf_token']);

    enforceUserPermission('module_support');

    if ($_POST['client_id']) {
        $client_id = intval($_POST['client_id']);
        $client_query = "AND software_client_id = $client_id";
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
        enforceClientAccess();
    } else {
        $client_query = '';
        $client_id = 0; //Logging
        $file_name_prepend = "$session_company_name-";
    }

    $sql = mysqli_query($mysqli,"SELECT * FROM software LEFT JOIN clients ON client_id = software_client_id WHERE software_archived_at IS NULL $client_query $access_permission_query ORDER BY software_name ASC");

    $num_rows = mysqli_num_rows($sql);

    if ($num_rows > 0) {
        $delimiter = ",";
        $enclosure = '"';
        $escape    = '';   // RFC 4180, no backslash escape (IT-DS-twin-R21)
        $filename = sanitize_filename($file_name_prepend . "Software-" . date('Y-m-d_H-i-s') . ".csv");

        //create a file pointer
        $f = fopen('php://memory', 'w');

        //set column headers
        $fields = array('Name', 'Version', 'Description', 'Type', 'License Type', 'Seats', 'Key', 'Assets', 'Contacts', 'Purchased', 'Expires', 'Notes');
        fputcsv($f, $fields, $delimiter, $enclosure, $escape);

        //output each row of the data, format line as csv and write to file pointer
        while($row = $sql->fetch_assoc()) {

            // Generate asset & user license list for this software

            // Asset licenses
            $assigned_to_assets = '';
            $asset_licenses_sql = mysqli_query($mysqli,"SELECT software_assets.asset_id, assets.asset_name
                FROM software_assets
                LEFT JOIN assets
                    ON software_assets.asset_id = assets.asset_id
                WHERE software_id = $row[software_id]"
            );
            while($asset_row = mysqli_fetch_assoc($asset_licenses_sql)) {
                $assigned_to_assets .= $asset_row['asset_name'] . ", ";
            }

            // Contact Licenses
            $assigned_to_contacts = '';
            $contact_licenses_sql = mysqli_query($mysqli,"SELECT software_contacts.contact_id, contacts.contact_name
                FROM software_contacts
                LEFT JOIN contacts
                  ON software_contacts.contact_id = contacts.contact_id
                WHERE software_id = $row[software_id]"
            );

            while($contact_row = mysqli_fetch_assoc($contact_licenses_sql)) {
                $assigned_to_contacts .= $contact_row['contact_name'] . ", ";
            }

            $lineData = array($row['software_name'], $row['software_version'], $row['software_description'], $row['software_type'], $row['software_license_type'], $row['software_seats'], decryptSetting((string) ($row['software_key'] ?? '')), $assigned_to_assets, $assigned_to_contacts, $row['software_purchase'], $row['software_expire'], $row['software_notes']);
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

    logAction("Software", "Export", "$session_name exported $num_rows software(s) $software_name to a CSV file", $client_id);

    exit;

}
