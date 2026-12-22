<?php

// Default Column Sortby/Order Filter
$sort = "client_accessed_at";
$order = "DESC";

$page_extra_css = ['/css/itflow_departments.css'];   // this page's own rules (includes/header.php)
require_once "includes/inc_all.php";

// Perms
enforceUserPermission('module_client');

// Tags Filter
if (isset($_GET['tags']) && is_array($_GET['tags']) && !empty($_GET['tags'])) {
    // Sanitize each element of the tags array
    $sanitizedTags = array_map('intval', $_GET['tags']);
    // Convert the sanitized tags into a comma-separated string
    $tag_filter = implode(",", $sanitizedTags);
    $tag_query = "AND tags.tag_id IN ($tag_filter)";
} else {
    $tag_filter = 0;
    $tag_query = '';
}

// Industry Filter
if (isset($_GET['industry']) & !empty($_GET['industry'])) {
    $industry_query = "AND (clients.client_type  = '" . sanitizeInput($_GET['industry']) . "')";
    $industry_filter = nullable_htmlentities($_GET['industry']);
} else {
    // Default - any
    $industry_query = '';
    $industry_filter = '';
}

// Referral Filter
if (isset($_GET['referral']) & !empty($_GET['referral'])) {
    $referral_query = "AND (clients.client_referral  = '" . sanitizeInput($_GET['referral']) . "')";
    $referral_filter = nullable_htmlentities($_GET['referral']);
} else {
    // Default - any
    $referral_query = '';
    $referral_filter = '';
}

$sql = mysqli_query(
    $mysqli,
    "
    SELECT SQL_CALC_FOUND_ROWS clients.*, contacts.*, locations.*, GROUP_CONCAT(tag_name)
    FROM clients
    LEFT JOIN contacts ON clients.client_id = contacts.contact_client_id AND contact_primary = 1
    LEFT JOIN (
        SELECT ds.client_id, MIN(ds.location_id) AS location_id
        FROM department_sites ds
        GROUP BY ds.client_id
    ) ds_primary ON ds_primary.client_id = clients.client_id
    LEFT JOIN locations ON locations.location_id = ds_primary.location_id
    LEFT JOIN client_tags ON client_tags.client_id = clients.client_id
    LEFT JOIN tags ON tags.tag_id = client_tags.tag_id
    WHERE (client_name LIKE '%$q%' OR client_abbreviation LIKE '%$q%' OR client_type LIKE '%$q%' OR client_referral LIKE '%$q%'
           OR contact_email LIKE '%$q%' OR contact_name LIKE '%$q%' OR contact_phone LIKE '%$phone_query%'
           OR contact_mobile LIKE '%$phone_query%' OR location_address LIKE '%$q%'
           OR location_city LIKE '%$q%' OR location_state LIKE '%$q%' OR location_zip LIKE '%$q%' OR location_country LIKE '%$q%'
           OR tag_name LIKE '%$q%' OR client_tax_id_number LIKE '%$q%')
      AND client_$archive_query
      AND DATE(client_created_at) BETWEEN '$dtf' AND '$dtt'
      $access_permission_query
      $tag_query
      $industry_query
      $referral_query
    GROUP BY client_id
    ORDER BY $sort $order
    LIMIT $record_from, $record_to
");

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

?>

<div class="card">
    <div class="card-header py-2">
        <h3 class="card-title mt-2"><i class="fa fa-fw fa-user-friends me-2"></i>Departments</h3>
        <div class="card-tools">
            <?php if (lookupUserPermission("module_client") >= 2) { ?>
                <div class="btn-group">
                    <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/client/client_add.php">
                        <i class="fas fa-plus me-2"></i>New Department
                    </button>
                    <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown"></button>
                    <div class="dropdown-menu">
                        <a class="dropdown-item text-dark ajax-modal" href="#"
                            data-modal-url="modals/client/client_import.php">
                            <i class="fa fa-fw fa-upload me-2"></i>Import
                        </a>
                        <div class="dropdown-divider"></div>
                        <a class="dropdown-item text-dark ajax-modal" href="#"
                            data-modal-url="modals/client/client_export.php">
                            <i class="fa fa-fw fa-download me-2"></i>Export
                        </a>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
    <div class="card-body">
        <form autocomplete="off">
            <input type="hidden" name="archived" value="<?php echo $archived; ?>">
            <div class="row">
                <div class="col-md-4">
                    <div class="input-group mb-3 mb-md-0">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(nullable_htmlentities($q)); } ?>" placeholder="Search departments">
                        <button class="btn btn-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#advancedFilter" aria-label="Advanced filters"><i class="fas fa-filter"></i></button>
                        <button class="btn btn-dark" type="submit" aria-label="Search"><i class="fa fa-search"></i></button>
                    </div>
                </div>
                <div class="col-md-8">
                    <div class="btn-toolbar mb-3 mb-md-0 float-end">
                        <div class="btn-group">
                            <a href="?<?php echo $url_query_strings_sort ?>&archived=<?php if($archived == 1){ echo 0; } else { echo 1; } ?>"
                                class="btn btn-<?php if ($archived == 1) { echo "primary"; } else { echo "default"; } ?>">
                                <i class="fa fa-fw fa-archive me-2"></i>Archived
                            </a>
                            <div class="dropdown ms-2" id="bulkActionButton" hidden>
                                <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-fw fa-layer-group"></i><span class="d-none d-sm-inline ms-2">Action</span> (<span id="selectedCount">0</span>)
                                </button>
                                <div class="dropdown-menu">
                                   <?php if (itflow_modal_allowed('client/client_bulk_add_ticket.php')) { // also needs Tickets, assets & docs ?>
                                   <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_add_ticket.php"
                                        data-modal-size="lg"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-life-ring me-2"></i>Open Tickets
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <?php } ?>
                                    <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_edit_hourly_rate.php"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-clock me-2"></i>Set Hourly Rate
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_edit_net_terms.php"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-calendar me-2"></i>Set Net Terms
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_edit_industry.php"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-briefcase me-2"></i>Set Industry
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_edit_referral.php"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-link me-2"></i>Set Referral
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_assign_tags.php"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-tags me-2"></i>Assign Tags
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item ajax-modal" href="#"
                                        data-modal-url="modals/client/client_bulk_email.php"
                                        data-modal-size="lg"
                                        data-bulk="true">
                                        <i class="fas fa-fw fa-paper-plane me-2"></i>Send Email
                                    </a>
                                    <?php if ($archived) { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-info"
                                        type="submit" form="bulkActions" name="bulk_unarchive_clients">
                                        <i class="fas fa-fw fa-redo me-2"></i>Restore
                                    </button>
                                    <?php } else { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger confirm-link"
                                        type="submit" form="bulkActions" name="bulk_archive_clients">
                                        <i class="fas fa-fw fa-archive me-2"></i>Archive
                                    </button>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div
                class="collapse
                    <?php
                    if (!$date_range->isAllTime()
                        || $industry_filter
                        || $referral_filter
                        || (isset($_GET['tags']) && is_array($_GET['tags']))
                    )
                    { echo "show"; }
                    ?>
                "
                id="advancedFilter"
            >
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group mb-3">
                            <label>Date range</label>
                            <?php echo dateRangePickerField($date_range); ?>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group mb-3">
                            <label>Tag</label>
                            <select class="form-control select2 auto-submit-select" name="tags[]" data-placeholder="- Select Tags -" multiple>
                                <?php
                                $sql_tags_filter = mysqli_query($mysqli, "
                                    SELECT tags.tag_id, tags.tag_name
                                    FROM tags
                                    LEFT JOIN client_tags ON client_tags.tag_id = tags.tag_id
                                    WHERE tag_type = 1
                                    GROUP BY tags.tag_id
                                    HAVING COUNT(client_tags.client_id) > 0 OR tags.tag_id IN ($tag_filter)
                                ");
                                while ($row = mysqli_fetch_assoc($sql_tags_filter)) {
                                    $tag_id = intval($row['tag_id']);
                                    $tag_name = nullable_htmlentities($row['tag_name']); ?>

                                    <option value="<?php echo $tag_id ?>" <?php if (isset($_GET['tags']) && is_array($_GET['tags']) && in_array($tag_id, $_GET['tags'])) { echo 'selected'; } ?>> <?php echo $tag_name ?> </option>

                                <?php } ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-sm-2">
                        <div class="form-group mb-3">
                            <label>Industry</label>
                            <select class="form-control select2 auto-submit-select" name="industry">
                                <option value="">All Industries</option>

                                <?php
                                $sql_industries_filter = mysqli_query($mysqli, "SELECT DISTINCT client_type FROM clients WHERE 1 = 1 AND client_$archive_query $access_permission_query AND client_type != '' ORDER BY client_type ASC");
                                while ($row = mysqli_fetch_assoc($sql_industries_filter)) {
                                    $industry_name = nullable_htmlentities($row['client_type']);
                                ?>
                                    <option <?php if ($industry_name == $industry_filter) { echo "selected"; } ?>><?php echo $industry_name; ?></option>
                                <?php
                                }
                                ?>

                            </select>
                        </div>
                    </div>
                    <div class="col-sm-2">
                        <div class="form-group mb-3">
                            <label>Referral</label>
                            <select class="form-control select2 auto-submit-select" name="referral">
                                <option value="">All Referrals</option>

                                <?php
                                $sql_referrals_filter = mysqli_query($mysqli, "SELECT DISTINCT client_referral FROM clients WHERE 1 = 1 AND client_$archive_query $access_permission_query AND client_referral != '' ORDER BY client_referral ASC");
                                while ($row = mysqli_fetch_assoc($sql_referrals_filter)) {
                                    $referral_name = nullable_htmlentities($row['client_referral']);
                                ?>
                                    <option <?php if ($referral_name == $referral_filter) { echo "selected"; } ?>><?php echo $referral_name; ?></option>
                                <?php
                                }
                                ?>

                            </select>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <form id="bulkActions" action="post.php" method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?>">
        <div class="table-responsive">
            <table class="table table-hover mb-0 dept-table">
                <thead class="<?php if ($num_rows[0] == 0) { echo "d-none"; } ?> bg-light">
                <tr>
                    <td class="checkbox-column">
                        <div class="form-check">
                            <input class="form-check-input" id="selectAllCheckbox" type="checkbox" aria-label="Select all departments">
                        </div>
                    </td>
                    <th>
                        <a class="text-dark" href="?<?php echo $url_query_strings_sort; ?>&sort=client_name&order=<?php echo sortLinkOrder('client_name'); ?>">
                            Department Name <?php if ($sort == 'client_name') { echo $order_icon; } ?>
                        </a>
                    </th>
                    <th>
                        <a class="text-dark" href="?<?php echo $url_query_strings_sort; ?>&sort=contact_name&order=<?php echo sortLinkOrder('contact_name'); ?>">
                            Primary Contact
                            <?php if ($sort == 'contact_name') { echo $order_icon; } ?>
                        </a>
                    </th>
                    <th>
                        <a class="text-dark" href="?<?php echo $url_query_strings_sort; ?>&sort=location_city&order=<?php echo sortLinkOrder('location_city'); ?>">
                            Primary Location <?php if ($sort == 'location_city') { echo $order_icon; } ?>
                        </a>
                    </th>
                    <th>Health</th>
                    <th class="text-center">Records</th>
                    <?php if (lookupUserPermission("module_client") >= 2) { ?>
                    <th class="text-center">Action</th>
                    <?php } ?>
                </tr>
                </thead>
                <tbody>
                <?php

                while ($row = mysqli_fetch_assoc($sql)) {
                    $client_id = intval($row['client_id']);
                    $client_name = nullable_htmlentities($row['client_name']);
                    $client_type = nullable_htmlentities($row['client_type']);
                    $location_id = intval($row['location_id']);
                    $location_country = nullable_htmlentities($row['location_country']);
                    $location_address = nullable_htmlentities($row['location_address']);
                    $location_city = nullable_htmlentities($row['location_city']);
                    $location_state = nullable_htmlentities($row['location_state']);
                    $location_zip = nullable_htmlentities($row['location_zip']);
                    if (empty($location_address) && empty($location_city) && empty($location_state) && empty($location_zip)) {
                        $location_address_display = "<span class='text-secondary'>&mdash;</span>";
                    } else {
                        $location_address_display = "<div class='d-flex'><i class='fa fa-fw fa-map-marker-alt text-secondary mt-1 me-2'></i><div class='flex-grow-1'>$location_address<div>$location_city $location_state $location_zip</div><div><small>$location_country</small></div></div></div>";
                    }
                    $contact_id = intval($row['contact_id']);
                    $contact_name = nullable_htmlentities($row['contact_name']);
                    $contact_title = nullable_htmlentities($row['contact_title']);
                    $contact_phone_country_code = nullable_htmlentities($row['contact_phone_country_code']);
                    $contact_phone = nullable_htmlentities(formatPhoneNumber($row['contact_phone'], $contact_phone_country_code));
                    $contact_extension = nullable_htmlentities($row['contact_extension']);
                    $contact_mobile_country_code = nullable_htmlentities($row['contact_mobile_country_code']);
                    $contact_mobile = nullable_htmlentities(formatPhoneNumber($row['contact_mobile'], $contact_mobile_country_code));
                    $contact_email = nullable_htmlentities($row['contact_email']);
                    $client_website = nullable_htmlentities($row['client_website']);
                    $client_rate = floatval($row['client_rate']);
                    $client_currency_code = nullable_htmlentities($row['client_currency_code']);
                    $client_net_terms = intval($row['client_net_terms']);
                    $client_tax_id_number = nullable_htmlentities($row['client_tax_id_number']);
                    $client_referral = nullable_htmlentities($row['client_referral']);
                    $client_abbreviation = nullable_htmlentities($row['client_abbreviation']);
                    $client_notes = nullable_htmlentities($row['client_notes']);
                    $client_created_at = date('Y-m-d', strtotime($row['client_created_at']));
                    $client_updated_at = nullable_htmlentities($row['client_updated_at']);
                    $client_archived_at = nullable_htmlentities($row['client_archived_at']);

                    // Abbreviation
                    if (empty($client_abbreviation)) {
                        $client_abbreviation = shortenClient($client_name);
                    }

                    // Counts

                    // Contact Count
                    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('contact_id') AS num FROM contacts WHERE contact_client_id = $client_id AND contact_archived_at IS NULL"));
                    $contact_count = $row['num'];
                    if ($contact_count) {
                        $contact_count_display = "<a href='contacts.php?client_id=$client_id'><i class='fas fa-fw fa-users text-dark me-2'></i><strong>$contact_count</strong> Contacts</a>";
                    } else {
                        $contact_count_display = '';
                    }

                    // Vendors Count
                    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('vendor_id') AS num FROM vendors WHERE " . vendorVisibleSql($client_id) . " AND vendor_archived_at IS NULL"));
                    $vendor_count = $row['num'];
                    if ($vendor_count) {
                        $vendor_count_display = "<a href='vendors.php?client_id=$client_id'><i class='fas fa-fw fa-building text-dark me-2'></i><strong>$vendor_count</strong> Vendors</a>";
                    } else {
                        $vendor_count_display = '';
                    }

                    // Asset Count
                    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('asset_id') AS num FROM assets WHERE asset_client_id = $client_id AND asset_archived_at IS NULL"));
                    $asset_count = $row['num'];
                    if ($asset_count) {
                        $asset_count_display = "<a href='assets.php?client_id=$client_id'><i class='fas fa-fw fa-desktop text-dark me-2'></i><strong>$asset_count</strong> Assets</a>";
                    } else {
                        $asset_count_display = '';
                    }

                    // Credential Count
                    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('credential_id') AS num FROM credentials WHERE credential_client_id = $client_id AND credential_archived_at IS NULL"));
                    $credential_count = $row['num'];
                    if ($credential_count) {
                        $credential_count_display = "<a href='credentials.php?client_id=$client_id'><i class='fas fa-fw fa-key text-dark me-2'></i><strong>$credential_count</strong> Credentials</a>";
                    } else {
                        $credential_count_display = '';
                    }

                    // Software Count
                    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('software_id') AS num FROM software WHERE software_client_id = $client_id AND software_archived_at IS NULL"));
                    $software_count = $row['num'];
                    if ($software_count) {
                        $software_count_display = "<a href='software.php?client_id=$client_id'><i class='fas fa-fw fa-cube text-dark me-2'></i><strong>$software_count</strong> Software</a>";
                    } else {
                        $software_count_display = '';
                    }

                    // Ticket Count
                    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT COUNT('ticket_id') AS num FROM tickets WHERE ticket_client_id = $client_id AND ticket_archived_at IS NULL"));
                    $ticket_count = $row['num'];
                    if ($ticket_count) {
                        $ticket_count_display = "<a href='tickets.php?client_id=$client_id'><i class='fas fa-fw fa-life-ring text-dark me-2'></i><strong>$ticket_count</strong> Tickets</a>";
                    } else {
                        $ticket_count_display = '';
                    }

                    // Health at a glance: open / stale tickets and expired or soon-to-expire items
                    $health_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT
                        COUNT(*) AS open_n,
                        COALESCE(SUM(ticket_updated_at < CURRENT_DATE - INTERVAL 7 DAY), 0) AS stale_n
                        FROM tickets WHERE ticket_client_id = $client_id AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL AND ticket_archived_at IS NULL" . ticketNotParkedSql($mysqli)));
                    $health_open = intval($health_row['open_n']);
                    $health_stale = intval($health_row['stale_n']);
                    $health_exp = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT
                        (SELECT COUNT(*) FROM domains WHERE domain_client_id = $client_id AND domain_archived_at IS NULL AND domain_expire < CURRENT_DATE)
                      + (SELECT COUNT(*) FROM certificates WHERE certificate_client_id = $client_id AND certificate_archived_at IS NULL AND certificate_expire < CURRENT_DATE)
                      + (SELECT COUNT(*) FROM software WHERE software_client_id = $client_id AND software_archived_at IS NULL AND software_expire < CURRENT_DATE) AS expired_n,
                        (SELECT COUNT(*) FROM domains WHERE domain_client_id = $client_id AND domain_archived_at IS NULL AND domain_expire >= CURRENT_DATE AND domain_expire < CURRENT_DATE + INTERVAL 45 DAY)
                      + (SELECT COUNT(*) FROM certificates WHERE certificate_client_id = $client_id AND certificate_archived_at IS NULL AND certificate_expire >= CURRENT_DATE AND certificate_expire < CURRENT_DATE + INTERVAL 45 DAY)
                      + (SELECT COUNT(*) FROM software WHERE software_client_id = $client_id AND software_archived_at IS NULL AND software_expire >= CURRENT_DATE AND software_expire < CURRENT_DATE + INTERVAL 45 DAY) AS expiring_n"));
                    $health_expired = intval($health_exp['expired_n']);
                    $health_expiring = intval($health_exp['expiring_n']);

                    // Client Tags
                    $client_tag_name_display_array = array();
                    $client_tag_id_array = array();
                    $sql_client_tags = mysqli_query($mysqli, "SELECT * FROM client_tags LEFT JOIN tags ON client_tags.tag_id = tags.tag_id WHERE client_id = $client_id ORDER BY tag_name ASC");
                    while ($row = mysqli_fetch_assoc($sql_client_tags)) {
                        $client_tag_id = intval($row['tag_id']);
                        $client_tag_name = nullable_htmlentities($row['tag_name']);
                        $client_tag_color = nullable_htmlentities($row['tag_color']);
                        if (empty($client_tag_color)) {
                            $client_tag_color = "dark";
                        }
                        $client_tag_icon = nullable_htmlentities($row['tag_icon']);
                        if (empty($client_tag_icon)) {
                            $client_tag_icon = "tag";
                        }

                        $client_tag_id_array[] = $client_tag_id;
                        $client_tag_name_display_array[] = "<a href='clients.php?tags[]=$client_tag_id'><span class='mt-1 badge rounded-pill " . tagTextClass($client_tag_color) . " p-2 me-1' style='background-color: $client_tag_color;'><i class='fas fa-$client_tag_icon fa-fw me-1'></i>$client_tag_name</span></a>";
                    }
                    $client_tags_display = implode('', $client_tag_name_display_array);

                    ?>
                    <tr>
                        <td class="checkbox-column bg-light">
                            <div class="form-check">
                                <input class="form-check-input bulk-select" type="checkbox" name="client_ids[]" value="<?php echo $client_id ?>" aria-label="Select <?= $client_name ?>">
                            </div>
                        </td>
                        <td class="d-name">
                            <a href="client_overview.php?client_id=<?= $client_id ?>"
                                class="text-dark text-decoration-none"
                                data-bs-toggle="popover"
                                data-bs-trigger="hover"
                                data-bs-placement="right"
                                data-bs-html="true"
                                data-bs-delay='{"show": 800, "hide": 200}'
                                title="<?= $client_name ?>"
                                data-bs-content="
                                    <strong>Created:</strong> <?= $client_created_at ?><br>
                                    <strong>Short name:</strong> <?= $client_abbreviation ?><br>
                                    <strong>ID:</strong> <?= $client_id ?>
                                ">
                                <div class="d-flex">
                                    <i class="fas fa-fw fa-2x fa-user text-dark me-2"></i>
                                    <div class="flex-grow-1">
                                        <div class="fw-bold"><?= $client_name ?></div>
                                        <div class="text-dark"><?= $client_type ?></div>

                                    </div>
                                </div>
                            </a>
                            <!-- Tag pills are themselves <a> links (see $client_tag_name_display_array
                                 above) - kept outside the client-name <a> above so they don't nest
                                 inside it (invalid HTML5; browsers reparse/close the outer anchor
                                 early, which was breaking both this cell's layout and its click target). -->
                            <?php if ($client_tags_display) { ?>
                            <div class="ms-2 mt-1"><?php echo $client_tags_display; ?></div>
                            <?php } ?>
                        </td>
                        <td class="d-contact<?= empty($contact_name) && empty($contact_phone) && empty($contact_mobile) && empty($contact_email) ? ' d-none-phone' : '' ?>">
                            <?php
                            // Single empty state: this guard used to be followed by a second
                            // "-" in the name else-branch below, so contact-less rows printed
                            // "--". It also tested $client_email, which does not exist in this
                            // scope - $contact_email is the column actually selected above.
                            if (empty($contact_name) && empty($contact_phone) && empty($contact_mobile) && empty($contact_email)) {
                                echo "<span class='text-secondary'>&mdash;</span>";
                            }

                            if (!empty($contact_name)) { ?>
                                <div class="fw-bold">
                                    <i class="fa fa-fw fa-user text-secondary me-2 mb-2"></i><a class="ajax-modal text-dark" href="#"
                                        data-modal-url="modals/contact/contact_details.php?client_id=<?= $client_id ?>&id=<?= $contact_id ?>" data-modal-size="lg"><?= $contact_name; ?>

                                     </a>
                                </div>
                            <?php }

                            if (!empty($contact_phone)) { ?>
                                <div class="mt-1 text-dark">
                                    <i class="fa fa-fw fa-phone text-secondary me-2 mb-2"></i><?php echo $contact_phone; ?> <?php if (!empty($contact_extension)) { echo "x$contact_extension"; } ?>
                                </div>
                            <?php }

                            if (!empty($contact_mobile)) { ?>
                                <div class="mt-1 text-dark">
                                    <i class="fa fa-fw fa-mobile-alt text-secondary me-2"></i><?php echo $contact_mobile; ?>
                                </div>
                            <?php }

                            if (!empty($contact_email)) { ?>
                                <div class="mt-1 text-dark text-nowrap">
                                    <i class="fa fa-fw fa-envelope text-secondary me-2"></i><a class="text-dark" href="mailto:<?php echo $contact_email; ?>"><?php echo $contact_email; ?></a><button class='btn btn-sm clipboardjs' type="button" data-clipboard-text='<?php echo $contact_email; ?>'><i class='far fa-copy text-secondary'></i></button>
                                </div>
                            <?php } ?>
                        </td>
                        <td class="d-loc<?= in_array(trim(html_entity_decode(strip_tags((string) $location_address_display))), ['', '-', "\u{2014}"], true) ? ' d-none-phone' : '' ?>"><?php echo $location_address_display; ?></td>
                        <td class="d-health">
                            <div class="d-flex flex-wrap gap-1" style="min-width:9rem">
                                <?php if ($health_open) { ?><a class="badge bg-blue-lt text-nowrap" href="tickets.php?client_id=<?= $client_id ?>" title="Open tickets"><i class="fas fa-ticket-alt me-1"></i><?= $health_open ?> open</a><?php } ?>
                                <?php if ($health_stale) { ?><a class="badge bg-orange-lt text-nowrap" href="client_overview.php?client_id=<?= $client_id ?>#dept-attention" title="Open tickets with no activity for 7+ days"><i class="fas fa-clock me-1"></i><?= $health_stale ?> stale</a><?php } ?>
                                <?php if ($health_expired) { ?><a class="badge bg-red-lt text-nowrap" href="client_overview.php?client_id=<?= $client_id ?>#dept-attention" title="Expired domains, certificates or licenses"><i class="fas fa-times-circle me-1"></i><?= $health_expired ?> expired</a><?php } ?>
                                <?php if ($health_expiring) { ?><a class="badge bg-yellow-lt text-nowrap" href="client_overview.php?client_id=<?= $client_id ?>#dept-attention" title="Domains, certificates or licenses expiring within 45 days"><i class="fas fa-hourglass-half me-1"></i><?= $health_expiring ?> expiring</a><?php } ?>
                                <?php if (!$health_open && !$health_expired && !$health_expiring) { ?><span class="badge bg-green-lt text-nowrap"><i class="fas fa-check me-1"></i>All clear</span><?php } ?>
                            </div>
                        </td>
                        <td class="text-center d-rec">
                            <a href="#"
                                class="text-secondary"
                                aria-label="Related records"
                                data-bs-toggle="popover"
                                data-bs-trigger="hover"
                                data-bs-placement="right"
                                data-bs-html="true"
                                data-bs-delay='{"hide": 1800}'
                                title="<?= $client_name ?>"
                                data-bs-content="
                                    <div><?= $contact_count_display ?></div>
                                    <div><?= $asset_count_display ?></div>
                                    <div><?= $vendor_count_display ?></div>
                                    <div><?= $credential_count_display ?></div>
                                    <div><?= $software_count_display ?></div>
                                    <div><?= $ticket_count_display ?></div>
                                ">
                                <i class="fas fa-fw fa-lg fa-info-circle"></i>
                            </a>
                        </td>
                        <!-- Actions -->
                        <?php if (lookupUserPermission("module_client") >= 2) { ?>
                            <td class="d-act">
                                <div class="dropdown dropstart text-center">
                                    <button class="btn btn-secondary btn-sm" type="button" data-bs-toggle="dropdown">
                                        <i class="fas fa-ellipsis-h" aria-hidden="true"></i><span class="visually-hidden">Actions for <?= $client_name ?></span>
                                    </button>
                                    <div class="dropdown-menu">
                                        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/client/client_edit.php?id=<?= $client_id ?>">
                                            <i class="fas fa-fw fa-edit me-2"></i>Edit
                                        </a>

                                        <?php if ($client_archived_at) { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-info confirm-link" href="post.php?restore_client=<?php echo $client_id; ?>&csrf_token=<?php echo $_SESSION['csrf_token'] ?>">
                                            <i class="fas fa-fw fa-redo me-2"></i>Restore
                                        </a>
                                        <?php } else { ?>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item text-danger confirm-link" href="post.php?archive_client=<?php echo $client_id; ?>&csrf_token=<?php echo $_SESSION['csrf_token'] ?>">
                                            <i class="fas fa-fw fa-archive me-2"></i>Archive
                                        </a>
                                        <?php } ?>
                                    </div>
                                </div>
                            </td>
                        <?php } ?>
                    </tr>

                    <?php
                } ?>

                </tbody>
            </table>
        </div>
    </form>
     <!-- Ends Card Body -->
    <?php require_once "../includes/filter_footer.php"; ?>

</div> <!-- End Card -->

<script src="../js/bulk_actions.js"></script>

<?php
require_once "../includes/footer.php";
