<?php

require_once '../../../includes/modal_header.php';

$client_id = intval($_GET['client_id'] ?? 0);
$contact_id = intval($_GET['contact_id'] ?? 0);
$type = nullable_htmlentities(ucwords($_GET['type'] ?? ''));

if ($client_id) {
    $sql_network_select = mysqli_query($mysqli, "SELECT * FROM networks WHERE network_archived_at IS NULL AND network_client_id = $client_id ORDER BY network_name ASC");
    $sql_vendor_select = mysqli_query($mysqli, "SELECT * FROM vendors WHERE vendor_archived_at IS NULL AND " . vendorVisibleSql($client_id) . " ORDER BY vendor_name ASC");
    $sql_location_select = mysqli_query($mysqli, "SELECT location_id, location_name FROM locations WHERE location_archived_at IS NULL AND (location_client_id = $client_id OR EXISTS (SELECT 1 FROM department_sites ds WHERE ds.location_id = locations.location_id AND ds.client_id = $client_id)) ORDER BY location_name ASC");
    $sql_contact_select = mysqli_query($mysqli, "SELECT * FROM contacts WHERE contact_archived_at IS NULL AND contact_client_id = $client_id ORDER BY contact_name ASC");
} else {
    $sql_client_select = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL $access_permission_query ORDER BY client_name ASC");
}

// OS typeahead suggestions
$os_sql = mysqli_query($mysqli, "SELECT DISTINCT asset_os AS label FROM assets WHERE asset_archived_at IS NULL");
if ($os_sql && mysqli_num_rows($os_sql) > 0) {
    $os_arr = [];
    while ($row = mysqli_fetch_assoc($os_sql)) {
        // jQuery UI Autocomplete expects {label: "...", value: "..."}
        $label = $row['label'];
        $os_arr[] = ['label' => $label, 'value' => $label];
    }
    $json_os = json_encode($os_arr, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);   // IT-DS-58: asset_os is stored text inside an inline <script>
}

$sql_tags_select = mysqli_query($mysqli, "SELECT tag_id, tag_name FROM tags WHERE tag_type = 5 ORDER BY tag_name ASC");

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fa fa-fw fa-desktop me-2"></i>New <?php if ($type) { echo $type; } ?> Asset</h5>
    <button type="button" class="close text-white" data-bs-dismiss="modal">
        <span>&times;</span>
    </button>
</div>

<form action="post.php" method="post" enctype="multipart/form-data" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="modal-body ui-front">

        <ul class="nav nav-pills nav-justified mb-3">
            <li class="nav-item">
                <a class="nav-link active" data-bs-toggle="pill" href="#pills-asset-details">Details</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-asset-assignment">Assignment</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-asset-network">Network</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-asset-purchase">Purchase</a>
            </li>
            <?php if (lookupUserPermission('module_credential') >= 2) { // the Login tab creates a Credentials record (agent/post/asset.php) ?>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-asset-login">Login</a>
            </li>
            <?php } ?>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-asset-notes">Notes</a>
            </li>
        </ul>

        <hr>

        <div class="tab-content">

            <div class="tab-pane fade show active" id="pills-asset-details">

                <?php if ($client_id) { ?>
                    <input type="hidden" name="client_id" value="<?= $client_id ?>">
                <?php } else { ?>

                    <!-- Optional: left blank, the asset is saved with no department
                         (client_id 0) - the same "unassigned" state CSV import and the
                         Assets list's inline Department dropdown already produce, and
                         which add_asset in post/asset.php already accepts. -->
                    <div class="form-group">
                        <label>Department</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                            </div>
                            <select class="form-control select2" name="client_id">
                                <option value="0">- No Department -</option>
                                <?php

                                while ($row = mysqli_fetch_assoc($sql_client_select)) {
                                    $client_id_select = intval($row['client_id']);
                                    $client_name = nullable_htmlentities($row['client_name']); ?>
                                    <option <?php if ($client_id == $client_id_select) { echo "selected"; } ?> value="<?= $client_id_select ?>"><?= $client_name ?></option>

                                <?php } ?>
                            </select>
                        </div>
                    </div>

                <?php } ?>

                <div class="row">
                    <div class="col-md-6 form-group">
                        <label for="asset-add-type">Type <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-layer-group"></i></span>
                            </div>
                            <select class="form-control select2" name="type" id="asset-add-type" required>
                                <option value="">Select Type</option>
                                <?php foreach($asset_types_array as $asset_type => $asset_icon) { ?>
                                    <option <?php if ($type !== '' && strcasecmp($type, $asset_type) === 0) { echo 'selected'; } ?>><?= $asset_type ?></option>
                                <?php } ?>
                            </select>
                        </div>
                    </div>

                    <div class="col-md-6 form-group">
                        <label for="asset-add-name">Name <strong class="text-danger">*</strong> / <span class="text-secondary" title="Pin to Overview">Favorite</span></label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                            </div>
                            <input type="text" class="form-control" name="name" id="asset-add-name" placeholder="e.g. SRV-DC01" maxlength="200" required autofocus>
                            <div class="input-group-append">
                                <div class="input-group-text">
                                    <label class="star-toggle mb-0" title="Favorite">
                                        <input type="checkbox" name="favorite" value="1" aria-label="Favorite"><i class="far fa-star"></i>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 form-group js-asset-hw">
                        <label for="asset-add-make">Make</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-building"></i></span>
                            </div>
                            <input type="text" class="form-control" name="make" id="asset-add-make" placeholder="e.g. Dell, HP, Lenovo" maxlength="200">
                        </div>
                    </div>

                    <div class="col-md-6 form-group js-asset-hw">
                        <label for="asset-add-model">Model</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-cube"></i></span>
                            </div>
                            <input type="text" class="form-control" name="model" id="asset-add-model" placeholder="e.g. PowerEdge R740" maxlength="200">
                        </div>
                    </div>

                    <div class="col-md-6 form-group js-asset-hw">
                        <label for="asset-add-serial">Serial Number</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-barcode"></i></span>
                            </div>
                            <input type="text" class="form-control" name="serial" id="asset-add-serial" placeholder="e.g. ABC1234XYZ" maxlength="200">
                        </div>
                    </div>

                    <div class="col-md-6 form-group">
                        <label for="asset-add-tag">Asset Tag</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-barcode"></i></span>
                            </div>
                            <input type="text" class="form-control" name="asset_tag" id="asset-add-tag" placeholder="e.g. 25500" maxlength="100">
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 form-group js-asset-os">
                        <label for="os">Operating System</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fas fa-fw fa-laptop-code"></i></span>
                            </div>
                            <input type="text" class="form-control" name="os" id="os" placeholder="e.g. Windows 11 Pro" maxlength="200">
                        </div>
                    </div>

                    <div class="col-md-6 form-group js-asset-pin">
                        <label for="asset-add-pin">PIN / Passcode</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-key"></i></span>
                            </div>
                            <input type="text" class="form-control" name="pin" id="asset-add-pin" placeholder="Device unlock PIN" maxlength="50">
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label for="asset-add-desc">Description</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-align-left"></i></span>
                        </div>
                        <input type="text" class="form-control" name="description" id="asset-add-desc" placeholder="e.g. Domain controller for HQ" maxlength="255">
                    </div>
                </div>


            </div>

            <div class="tab-pane fade" id="pills-asset-assignment">

                <?php if ($client_id) { ?>
                <div class="form-group">
                    <label>Location</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-building"></i></span>
                        </div>
                        <select class="form-control select2" name="location">
                            <option value="">Select Location</option>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_location_select)) {
                                $location_id = intval($row['location_id']);
                                $location_name = nullable_htmlentities($row['location_name']);
                                ?>
                                <option value="<?= $location_id ?>"><?= $location_name ?></option>
                            <?php } ?>

                        </select>
                    </div>
                </div>
                <?php } else {
                    // Company-wide add (no department chosen yet): still offer a Location dropdown,
                    // every active location labelled with its department.
                    $sql_location_all = mysqli_query($mysqli, "SELECT location_id, location_name, client_name FROM locations LEFT JOIN clients ON client_id = location_client_id WHERE location_archived_at IS NULL ORDER BY location_name ASC, client_name ASC");
                    if ($sql_location_all && mysqli_num_rows($sql_location_all) > 0) { ?>
                <div class="form-group">
                    <label>Location</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-building"></i></span>
                        </div>
                        <select class="form-control select2" name="location">
                            <option value="">Select Location</option>
                            <?php while ($row = mysqli_fetch_assoc($sql_location_all)) {
                                $location_label = nullable_htmlentities($row['location_name']) . ($row['client_name'] ? ' (' . nullable_htmlentities($row['client_name']) . ')' : ''); ?>
                                <option value="<?= intval($row['location_id']) ?>"><?= $location_label ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <?php } } ?>

                <div class="form-group">
                    <label>Physical Location</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-map-marker-alt"></i></span>
                        </div>
                        <input type="text" class="form-control" name="physical_location" placeholder="e.g. Floor 2, Closet B" maxlength="200">
                    </div>
                </div>

                <?php if ($client_id) { ?>
                <div class="form-group">
                    <label>Assign To</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-user-check"></i></span>
                        </div>
                        <select class="form-control select2" name="contact">
                            <option value="">Select Contact</option>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_contact_select)) {
                                $contact_id_select = intval($row['contact_id']);
                                $contact_name = nullable_htmlentities($row['contact_name']);
                                ?>
                                <option
                                    <?php if ($contact_id == $contact_id_select) {
                                    echo "selected"; }
                                    ?>
                                    value="<?= $contact_id_select ?>"><?= $contact_name ?>
                                </option>

                            <?php } ?>

                        </select>
                    </div>
                </div>
                <?php } ?>

                <div class="form-group">
                    <label>Status</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-circle"></i></span>
                        </div>
                        <select class="form-control select2" name="status">
                            <option value="">Select Status</option>
                            <?php
                            $sql_interface_types_select = mysqli_query($mysqli, "
                                SELECT category_name FROM categories
                                WHERE category_type = 'asset_status'
                                AND category_archived_at IS NULL
                                ORDER BY category_order ASC, category_name ASC
                            ");
                            while ($row = mysqli_fetch_assoc($sql_interface_types_select)) {
                                $asset_status_select = nullable_htmlentities($row['category_name']);
                                ?>
                                <option><?= $asset_status_select ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-asset-network">
                <?php if ($client_id) { ?>
                <div class="form-group">
                    <label>Network</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-network-wired"></i></span>
                        </div>
                        <select class="form-control select2" name="network">
                            <option value="">Select Network</option>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_network_select)) {
                                $network_id = intval($row['network_id']);
                                $network_name = nullable_htmlentities($row['network_name']);
                                $network = nullable_htmlentities($row['network']);

                                ?>
                                <option value="<?= $network_id ?>"><?= $network_name ?> - <?= $network ?></option>

                            <?php } ?>
                        </select>
                    </div>
                </div>
                <?php } ?>

                <div class="form-group">
                    <label>IPv4 Address / <span class="text-muted">DHCP</span></label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-ethernet"></i></span>
                        </div>
                        <input type="text" class="form-control" name="ip" placeholder="e.g. 192.168.1.10" data-inputmask="'alias': 'ip'" data-mask>
                        <div class="input-group-append">
                            <div class="input-group-text">
                                <input type="checkbox" name="dhcp" value="1">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label>MAC Address</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-ethernet"></i></span>
                        </div>
                        <input type="text" class="form-control" name="mac" placeholder="e.g. 00:1A:2B:3C:4D:5E" data-inputmask="'alias': 'mac'" maxlength="200" data-mask>
                    </div>
                </div>

                <div class="form-group">
                    <label>IPv6 Address</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-ethernet"></i></span>
                        </div>
                        <input type="text" class="form-control" name="ipv6" placeholder="e.g. 2001:db8::1" maxlength="200">
                    </div>
                </div>

                <div class="form-group">
                    <label>NAT Address</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-exchange-alt"></i></span>
                        </div>
                        <input type="text" class="form-control" name="nat_ip" placeholder="e.g. 203.0.113.10 or 10.0.0.5" data-inputmask="'alias': 'ip'" maxlength="200" data-mask>
                    </div>
                </div>

                <div class="form-group">
                    <label>URI</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-globe"></i></span>
                        </div>
                        <input type="text" class="form-control" name="uri" placeholder="e.g. https:// or ssh://" maxlength="500">
                    </div>
                </div>

                <div class="form-group">
                    <label>URI 2</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-globe"></i></span>
                        </div>
                        <input type="text" class="form-control" name="uri_2" placeholder="e.g. https:// or ssh://" maxlength="500">
                    </div>
                </div>

                <div class="form-group">
                    <label>Department URI</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-globe"></i></span>
                        </div>
                        <input type="text" class="form-control" name="uri_client" placeholder="e.g. https:// or ssh://" maxlength="500">
                    </div>
                    <small class="text-muted">Viewable in department portal.</small>
                </div>

                <div class="form-group">
                    <label>AnyDesk ID</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-desktop"></i></span>
                        </div>
                        <input type="text" class="form-control" name="anydesk_id" placeholder="e.g. 123 456 789" maxlength="50">
                    </div>
                    <small class="text-muted">Adds a one-click Connect button on the asset page.</small>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-asset-purchase">

                <?php if ($client_id) { ?>
                <div class="form-group">
                    <label>Vendor</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-building"></i></span>
                        </div>
                        <select class="form-control select2" name="vendor">
                            <option value="">Select Vendor</option>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_vendor_select)) {
                                $vendor_id = intval($row['vendor_id']);
                                $vendor_name = nullable_htmlentities($row['vendor_name']);
                                ?>
                                <option value="<?php echo $vendor_id; ?>"><?php echo $vendor_name; ?></option>

                            <?php } ?>
                        </select>
                    </div>
                </div>
                <?php } ?>

                <?php if ($type !== 'Virtual') { ?>
                    <div class="form-group">
                        <label>Purchase Reference</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-receipt"></i></span>
                            </div>
                            <input type="text" class="form-control" name="purchase_reference" placeholder="e.g. INV-1045 or PO-7782">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Purchase Date</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-calendar"></i></span>
                            </div>
                            <input type="date" class="form-control" name="purchase_date" max="2999-12-31">
                        </div>
                    </div>
                <?php } ?>

                <div class="form-group">
                    <label>Install Date</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-calendar-check"></i></span>
                        </div>
                        <input type="date" class="form-control" name="install_date" max="2999-12-31">
                    </div>
                </div>

                <?php if ($type !== 'Virtual') { ?>
                    <div class="form-group">
                        <label>Warranty Expire</label>
                        <div class="input-group">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fa fa-fw fa-calendar-times"></i></span>
                            </div>
                            <input type="date" class="form-control" name="warranty_expire" max="2999-12-31">
                        </div>
                    </div>
                <?php } ?>

            </div>

            <?php if (lookupUserPermission('module_credential') >= 2) { ?>
            <div class="tab-pane fade" id="pills-asset-login">

                <div class="form-group">
                    <label>Username</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                        </div>
                        <input type="text" class="form-control" name="username" placeholder="e.g. admin">
                    </div>
                </div>

                <div class="form-group">
                    <label>Password</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-lock"></i></span>
                        </div>
                        <input type="text" class="form-control" name="password" placeholder="Password" autocomplete="off">
                    </div>
                </div>

            </div>
            <?php } ?>

            <div class="tab-pane fade" id="pills-asset-notes">

                <div class="form-group">
                    <textarea class="form-control" rows="8" placeholder="Additional notes or configuration details" name="notes"></textarea>
                </div>

                <div class="form-group">
                    <label>Upload Photo</label>
                    <input type="file" class="form-control-file" name="file" accept="image/*">
                </div>

                <div class="form-group">
                    <label>Tags</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-tags"></i></span>
                        </div>
                        <select class="form-control select2" name="tags[]" data-placeholder="Add some tags" multiple>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_tags_select)) {
                                $tag_id = intval($row['tag_id']);
                                $tag_name = nullable_htmlentities($row['tag_name']);
                                ?>
                                <option value="<?= $tag_id ?>"><?= $tag_name ?></option>
                            <?php } ?>

                        </select>
                        <div class="input-group-append">
                            <button class="btn btn-secondary ajax-modal" type="button"
                                data-modal-url="../admin/modals/tag/tag_add.php?type=5">
                                <i class="fas fa-plus"></i>
                            </button>
                        </div>
                    </div>
                </div>


            </div>

        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_asset" class="btn btn-primary text-bold"><i class="fa fa-check me-2"></i>Create</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
    </div>
</form>

<!-- JSON Autocomplete / type ahead -->
<link rel="stylesheet" href="/plugins/jquery-ui/jquery-ui.min.css">
<script src="/plugins/jquery-ui/jquery-ui.min.js"></script>
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
    $(function() {
        var operatingSystems = <?php echo $json_os; ?>;
        $("#os").autocomplete({
            source: operatingSystems,  // Should be an array of objects with 'label' and 'value'
            select: function(event, ui) {
                $("#os").val(ui.item.label); // Set the input field value to the selected label
                return false;
            }
        });
    });
</script>

<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
    // Show only the fields that make sense for the chosen type (same rules the page used to apply server-side).
    (function () {
        var form = document.getElementById('asset-add-type').form;
        var sel = document.getElementById('asset-add-type');
        function apply() {
            var t = (sel.value || '').toLowerCase();
            var noHw = (t === 'virtual');
            var noOs = (t === 'network' || t === 'other');
            [['.js-asset-hw', noHw], ['.js-asset-pin', noHw], ['.js-asset-os', noOs]].forEach(function (r) {
                form.querySelectorAll(r[0]).forEach(function (el) {
                    el.classList.toggle('d-none', r[1]);
                    el.querySelectorAll('input').forEach(function (i) { i.disabled = r[1]; });
                });
            });
        }
        sel.addEventListener('change', apply);
        if (window.jQuery) { window.jQuery(sel).on('change', apply); }
        apply();
    })();
</script>
<script src="/agent/js/modal_form_ux.js"></script>

<?php

require_once '../../../includes/modal_footer.php';
