<?php

$rmm_launch_scripts = true;   // includes/footer.php links js/rmm_launch.js (the Connect button opens the Rivet Console or a tab inside the click)

// Default Column Sortby Filter
$sort = "asset_name";
$order = "ASC";

/*
 * WHICH SIDEBAR THIS PAGE RENDERS is a SCOPE decision, taken from the URL
 * alone (same convention as agent/credentials.php):
 *
 *   ?client_id=N    ONE DEPARTMENT -> inc_all_client.php          -> client_side_nav.php
 *   ?scope=company  COMPANY-WIDE   -> inc_client_overview_all.php -> client_overview_side_nav.php
 *   neither         APP-LEVEL      -> inc_all.php                 -> side_nav.php
 *
 * The plain sidebar link (Infrastructure > Assets) is bare, so it lands on
 * APP-LEVEL, not company-wide - matching how Credentials' own top-level link
 * behaves, rather than dropping straight into the company-wide rail.
 */
$scope_url = '';

// Roles audit P4: the department shell needs Departments. An Assets role without it gets the same department's
// assets in the app-level list instead (its Department filter), so "Show this department's assets" and old
// links don't end on a 403. Everyone who holds Departments keeps the department shell (same rule as asset_details.php).
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
if (isset($_GET['client_id']) && intval($_GET['client_id']) > 0 && lookupUserPermission('module_client') < 1 && itflow_can_assets(1)) {
    $_GET['client'] = intval($_GET['client_id']);
    unset($_GET['client_id']);
}

// If client_id is in URI then show client Side Bar and client header.
// client_id=0 ("no department", a real value assets can have) is treated the
// same as client_id being absent - see asset_details.php for why.
if (isset($_GET['client_id']) && intval($_GET['client_id']) > 0) {
    require_once "includes/inc_all_client.php";
    $client_query = "AND asset_client_id = $client_id";
    $client_url = "client_id=$client_id&";
    // Overide Filter Header Archived
    if (isset($_GET['archived']) && $_GET['archived'] == 1) {
        $archived = 1;
        $archive_query = "asset_archived_at IS NOT NULL AND asset_trashed_at IS NULL";   // assets in the Trash are only listed on the Trash page
    } else {
        $archived = 0;
        $archive_query = "asset_archived_at IS NULL";
    }
} else {
    if (isset($_GET['scope']) && $_GET['scope'] === 'company') {
        require_once "includes/inc_client_overview_all.php";
        $scope_url = 'scope=company&';
    } else {
        require_once "includes/inc_all.php";
    }
    $client_query = '';
    $client_url = '';
    // Overide Filter Header Archived
    if (isset($_GET['archived']) && $_GET['archived'] == 1) {
        $archived = 1;
        $archive_query = "(client_archived_at IS NOT NULL OR asset_archived_at IS NOT NULL) AND asset_trashed_at IS NULL";
    } else {
        $archived = 0;
        $archive_query = "(client_archived_at IS NULL AND asset_archived_at IS NULL)";
    }
}

// Perms: the Assets module or Tickets/assets/docs (roles audit P4)
enforceAssetPermission(1);

// Inline edit (agent/js/asset_inline_edit.js): Assigned To / Location /
// Status / Department become click-to-change dropdowns for anyone with
// write access. Captured here, not later - the row loop below reassigns
// $client_id per row, so by then it no longer means "this page's department".
$page_client_id = $client_url ? intval($client_id) : 0;
$can_inline_edit = itflow_can_assets(2);
$assets_can_open_contacts = itflow_modal_allowed('contact/contact_details.php');   // the contact card needs Departments
$inline_edit_data = null;
if ($can_inline_edit) {
    $inline_edit_data = [
        'csrf_token' => $_SESSION['csrf_token'],
        'page_client_id' => $page_client_id,
        'statuses' => [],
        'locations' => [],
        'departments' => [],
    ];

    $sql_inline = mysqli_query($mysqli, "SELECT category_name, category_color FROM categories WHERE category_type = 'asset_status' AND category_archived_at IS NULL ORDER BY category_order ASC, category_name ASC");
    while ($row = mysqli_fetch_assoc($sql_inline)) {
        $inline_color = (string) $row['category_color'];
        $inline_edit_data['statuses'][] = [
            'name' => $row['category_name'],
            'color' => preg_match('/^#[0-9a-fA-F]{3,8}$/', $inline_color) ? $inline_color : '',
            'text_class' => $inline_color !== '' ? tagTextClass($inline_color) : '',
        ];
    }

    // Company-wide sites (location_client_id = 0) plus any department's own
    // the user can reach - the script narrows these per row to "company-wide
    // + this asset's department", the same rule ajax.php enforces on save.
    $sql_inline = mysqli_query($mysqli, "SELECT location_id, location_name, location_client_id FROM locations LEFT JOIN clients ON client_id = location_client_id WHERE location_archived_at IS NULL AND (location_client_id = 0 OR (clients.client_archived_at IS NULL $access_permission_query)) ORDER BY location_name ASC");
    while ($row = mysqli_fetch_assoc($sql_inline)) {
        $inline_edit_data['locations'][] = [
            'id' => intval($row['location_id']),
            'name' => $row['location_name'],
            'client_id' => intval($row['location_client_id']),
        ];
    }

    $sql_inline = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL AND client_lead = 0 $access_permission_query ORDER BY client_name ASC");
    while ($row = mysqli_fetch_assoc($sql_inline)) {
        $inline_edit_data['departments'][] = [
            'id' => intval($row['client_id']),
            'name' => $row['client_name'],
        ];
    }
}

//Asset Type from GET
if (isset($_GET['type']) && ($_GET['type']) == 'workstation') {
    $type_query = "asset_type = 'desktop' OR asset_type = 'laptop'";
    $type_filter = "workstation";
} elseif (isset($_GET['type']) && ($_GET['type']) == 'server') {
    $type_query = "asset_type = 'server'";
    $type_filter = "server";
} elseif (isset($_GET['type']) && ($_GET['type']) == 'virtual') {
    $type_query = "asset_type = 'Virtual Machine'";
    $type_filter = "virtual";
} elseif (isset($_GET['type']) && ($_GET['type']) == 'network') {
    $type_query = "asset_type = 'Switch' OR asset_type = 'Access Point'";
    $type_filter = "network";
} elseif (isset($_GET['type']) && ($_GET['type']) == 'mobile') {
    $type_query = "asset_type IN ('Phone', 'Mobile Phone', 'Tablet')";
    $type_filter = "mobile";
} elseif (isset($_GET['type']) && ($_GET['type']) == 'other') {
    $type_query = "asset_type NOT LIKE 'laptop' AND asset_type NOT LIKE 'desktop' AND asset_type NOT LIKE 'server' AND asset_type NOT LIKE 'virtual machine' AND asset_type NOT LIKE 'firewall/router' AND asset_type NOT LIKE 'switch' AND asset_type NOT LIKE 'access point' AND asset_type NOT LIKE 'phone' AND asset_type NOT LIKE 'mobile phone' AND asset_type NOT LIKE 'tablet'";
    $type_filter = "other";
} else {
    $type_query = "asset_type != 'Firewall/Router'";
    $_GET['type'] = '';
    $type_filter = '';
}

require_once "../includes/list_ui.php";

// Sort whitelist: the header links only ever send these keys; anything else falls back to Name instead of reaching ORDER BY.
$_blank_last = function ($col) use (&$order) { return "(NULLIF($col, '') IS NULL), $col $order"; };
$sort_map = [
    'asset_name'          => fn() => "asset_name $order",
    'asset_type'          => fn() => $_blank_last('asset_type'),
    'asset_make'          => fn() => $_blank_last('asset_make') . ", asset_model $order",
    'interface_ip'        => fn() => "(NULLIF(interface_ip, '') IS NULL), INET_ATON(interface_ip) $order, interface_ip $order",
    'interface_mac'       => fn() => $_blank_last('interface_mac'),
    // The RMM-reported user, taken from the device's first link (the same link the list shows).
    'logged_in_user'      => fn() => "(NULLIF((SELECT arl_s.logged_in_user FROM asset_rmm_links arl_s WHERE arl_s.asset_id = assets.asset_id ORDER BY arl_s.id ASC LIMIT 1), '') IS NULL), (SELECT arl_s.logged_in_user FROM asset_rmm_links arl_s WHERE arl_s.asset_id = assets.asset_id ORDER BY arl_s.id ASC LIMIT 1) $order",
    'asset_purchase_date' => fn() => "(asset_purchase_date IS NULL), asset_purchase_date $order",
    'asset_install_date'  => fn() => "(asset_install_date IS NULL), asset_install_date $order",
    'asset_warranty_expire' => fn() => "(asset_warranty_expire IS NULL), asset_warranty_expire $order",
    'contact_name'        => fn() => $_blank_last('contact_name'),
    'location_name'       => fn() => $_blank_last('location_name'),
    'asset_status'        => fn() => $_blank_last('asset_status'),
    'client_name'         => fn() => $_blank_last('client_name'),
];
if (!isset($sort_map[$sort])) {
    $sort = 'asset_name';
}
$order = ($order === 'DESC') ? 'DESC' : 'ASC';
$order_by = $sort_map[$sort]() . ", asset_name ASC, asset_id ASC";

if (!$client_url) {
    // Client Filter
    if (isset($_GET['client']) & !empty($_GET['client'])) {
        $client_query = 'AND (asset_client_id = ' . intval($_GET['client']) . ')';
        $client = intval($_GET['client']);
    } else {
        // Default - any
        $client_query = '';
        $client = '';
    }
}

// Location Filter
if (isset($_GET['location']) && !empty($_GET['location'])) {
    $location_query = 'AND (asset_location_id = ' . intval($_GET['location']) . ')';
    $location_filter = intval($_GET['location']);
} else {
    // Default - any
    $location_query = '';
    $location_filter = 0;
}

// Extra filters (multi-select arrays are whitelisted by value against the data itself in the query, never trusted as columns).
$_get_list = function ($key) {
    $v = $_GET[$key] ?? [];
    if (!is_array($v)) { $v = [$v]; }
    $out = [];
    foreach ($v as $item) {
        if (is_scalar($item) && trim((string) $item) !== '' && mb_strlen((string) $item) <= 120) { $out[] = trim((string) $item); }
    }
    return array_slice(array_values(array_unique($out)), 0, 50);
};
$_in_list = function (array $vals) { return "'" . implode("','", array_map('sanitizeInput', $vals)) . "'"; };

$f_status   = $_get_list('status');
$f_type     = $_get_list('atype');
$f_make     = $_get_list('make');
$f_os       = $_get_list('os');
$f_assigned = isset($_GET['assigned']) && is_scalar($_GET['assigned']) ? (string) $_GET['assigned'] : '';
$f_warranty = isset($_GET['warranty']) && in_array($_GET['warranty'], ['expired', '90', 'none'], true) ? $_GET['warranty'] : '';
$f_managed  = isset($_GET['managed']) && in_array($_GET['managed'], ['mdm', 'rmm', 'none'], true) ? $_GET['managed'] : '';

// Ids that arrive in the URL are checked against the user's departments BEFORE they are used: a restricted user who types another
// department's id gets neither the name (chip) nor the filter. $access_permission_query is empty for admins.
$_chip_names = ['client' => '', 'location' => '', 'assigned' => ''];
if (!$client_url && $client) {
    $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = " . intval($client) . " $access_permission_query LIMIT 1"));
    if ($r) { $_chip_names['client'] = $r['client_name']; } else { $client = ''; $client_query = ''; }
}
if ($location_filter) {
    $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT location_name FROM locations LEFT JOIN clients ON client_id = location_client_id WHERE location_id = " . intval($location_filter) . " AND (location_client_id = 0 OR 1=1 $access_permission_query) LIMIT 1"));
    if ($r) { $_chip_names['location'] = $r['location_name']; } else { $location_filter = 0; $location_query = ''; }
}
if ($f_assigned === 'none') {
    $_chip_names['assigned'] = 'Unassigned';
} elseif (ctype_digit($f_assigned) && intval($f_assigned) > 0) {
    $r = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name FROM contacts LEFT JOIN clients ON client_id = contact_client_id WHERE contact_id = " . intval($f_assigned) . " AND (contact_client_id = 0 OR 1=1 $access_permission_query) LIMIT 1"));
    if ($r) { $_chip_names['assigned'] = $r['contact_name']; } else { $f_assigned = ''; }
} else {
    $f_assigned = '';
}

$filter_query = '';
if ($f_status) {
    $parts = [];
    $named = array_values(array_diff($f_status, ['__none']));
    if ($named) { $parts[] = 'asset_status IN (' . $_in_list($named) . ')'; }
    if (in_array('__none', $f_status, true)) { $parts[] = "(asset_status = '' OR asset_status IS NULL)"; }
    $filter_query .= ' AND (' . implode(' OR ', $parts) . ')';
}
if ($f_type)  { $filter_query .= ' AND asset_type IN (' . $_in_list($f_type) . ')'; }
if ($f_make)  { $filter_query .= ' AND asset_make IN (' . $_in_list($f_make) . ')'; }
if ($f_os)    { $filter_query .= ' AND asset_os IN (' . $_in_list($f_os) . ')'; }
if ($f_assigned === 'none') { $filter_query .= ' AND (asset_contact_id = 0 OR asset_contact_id IS NULL)'; }
elseif ($f_assigned !== '') { $filter_query .= ' AND asset_contact_id = ' . intval($f_assigned); }
if ($f_warranty === 'expired') { $filter_query .= ' AND asset_warranty_expire IS NOT NULL AND asset_warranty_expire < CURDATE()'; }
elseif ($f_warranty === '90')  { $filter_query .= ' AND asset_warranty_expire BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 90 DAY)'; }
elseif ($f_warranty === 'none') { $filter_query .= ' AND asset_warranty_expire IS NULL'; }
if ($f_managed) {
    $has_tbl = function ($t) use ($mysqli) { $r = mysqli_query($mysqli, "SHOW TABLES LIKE '" . mysqli_real_escape_string($mysqli, $t) . "'"); return $r && mysqli_num_rows($r) > 0; };
    $mdm_exists = $has_tbl('asset_mdm_links') ? 'EXISTS (SELECT 1 FROM asset_mdm_links WHERE asset_mdm_links.asset_id = assets.asset_id)' : '0';
    $rmm_exists = $has_tbl('asset_rmm_links') ? 'EXISTS (SELECT 1 FROM asset_rmm_links WHERE asset_rmm_links.asset_id = assets.asset_id)' : '0';
    if ($f_managed === 'mdm') { $filter_query .= " AND $mdm_exists"; }
    elseif ($f_managed === 'rmm') { $filter_query .= " AND $rmm_exists"; }
    else { $filter_query .= " AND NOT $mdm_exists AND NOT $rmm_exists"; }
}

// Tags Filter
if (isset($_GET['tags']) && is_array($_GET['tags']) && !empty($_GET['tags'])) {
    // Sanitize each element of the tags array
    $sanitizedTags = array_map('intval', $_GET['tags']);
    // Convert the sanitized tags into a comma-separated string
    $tag_filter = implode(",", $sanitizedTags);
    $tag_query = "AND tag_id IN ($tag_filter)";
} else {
    $tag_filter = 0;
    $tag_query = '';
}

//Get Asset Counts
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "
    SELECT
        SUM(CASE WHEN asset_type != 'Firewall/Router' THEN 1 ELSE 0 END) AS all_count,
        SUM(CASE WHEN asset_type IN ('laptop', 'desktop') THEN 1 ELSE 0 END) AS workstation_count,
        SUM(CASE WHEN asset_type = 'server' THEN 1 ELSE 0 END) AS server_count,
        SUM(CASE WHEN asset_type = 'virtual machine' THEN 1 ELSE 0 END) AS virtual_count,
        SUM(CASE WHEN asset_type IN ('switch', 'access point') THEN 1 ELSE 0 END) AS network_count,
        SUM(CASE WHEN asset_type IN ('phone', 'mobile phone', 'tablet') THEN 1 ELSE 0 END) AS mobile_count,
        SUM(CASE WHEN asset_type NOT IN ('laptop', 'desktop', 'server', 'virtual machine', 'Firewall/Router', 'switch', 'access point', 'phone', 'mobile phone', 'tablet') THEN 1 ELSE 0 END) AS other_count
    FROM (
        SELECT assets.* FROM assets
        LEFT JOIN clients ON client_id = asset_client_id
        LEFT JOIN contacts ON asset_contact_id = contact_id
        LEFT JOIN locations ON asset_location_id = location_id
        LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
        LEFT JOIN asset_tags ON asset_tag_asset_id = asset_id
        LEFT JOIN tags ON tag_id = asset_tag_tag_id
        WHERE $archive_query
        $tag_query
        $access_permission_query
        $client_query
        GROUP BY asset_id
    ) AS filtered_assets;
"));

//All Asset Count
$all_count = intval($row['all_count']);

//Workstation Count
$workstation_count = intval($row['workstation_count']);

//Server Count
$server_count = intval($row['server_count']);

//Virtual Server Count
$virtual_count = intval($row['virtual_count']);

//Network Device Count
$network_count = intval($row['network_count']);

//Mobile Device Count
$mobile_count = intval($row['mobile_count']);

//Other Count
$other_count = intval($row['other_count']);

$sql = mysqli_query(
    $mysqli,
    "SELECT SQL_CALC_FOUND_ROWS *, status_cat.category_color AS asset_status_color
    FROM assets
    LEFT JOIN clients ON asset_client_id = client_id
    LEFT JOIN contacts ON asset_contact_id = contact_id
    LEFT JOIN locations ON asset_location_id = location_id
    LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
    LEFT JOIN asset_tags ON asset_tag_asset_id = asset_id
    LEFT JOIN tags ON tag_id = asset_tag_tag_id
    LEFT JOIN categories AS status_cat ON status_cat.category_name = assets.asset_status AND status_cat.category_type = 'asset_status' AND status_cat.category_archived_at IS NULL
    WHERE $archive_query
    $tag_query
    AND (asset_name LIKE '%$q%' OR asset_description LIKE '%$q%' OR asset_type LIKE '%$q%' OR interface_ip LIKE '%$q%' OR interface_ipv6 LIKE '%$q%' OR interface_mac LIKE '%$q%' OR asset_make LIKE '%$q%' OR asset_model LIKE '%$q%' OR asset_serial LIKE '%$q%' OR asset_os LIKE '%$q%' OR contact_name LIKE '%$q%' OR location_name LIKE '%$q%' OR client_name LIKE '%$q%' OR tag_name LIKE '%$q%')
    AND ($type_query)
    $access_permission_query
    $location_query
    $client_query
    $filter_query
    GROUP BY asset_id
    ORDER BY $order_by LIMIT $record_from, $record_to"
);

$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));

// RMM: bulk-load status for all visible assets in one query
$rmm_status_map    = [];
$rmm_alert_map     = [];
$rmm_link_map      = [];
if ($config_module_enable_rmm && lookupUserPermission('module_rmm') >= 1) {
    $sql_rmm_bulk = mysqli_query($mysqli,
        "SELECT arl.asset_id, arl.rmm_status, arl.logged_in_user, arl.id AS rmm_link_id, arl.tactical_agent_id, arl.mesh_node_id,
                i.type AS integration_type,
                (SELECT COUNT(*) FROM rmm_alerts ra WHERE ra.asset_id=arl.asset_id AND ra.status IN ('new','ticket_failed')) as alert_cnt
         FROM asset_rmm_links arl
         LEFT JOIN rmm_integrations i ON i.id = arl.integration_id
         WHERE arl.asset_id IN (SELECT asset_id FROM assets
             LEFT JOIN clients ON asset_client_id=client_id
             WHERE $archive_query $client_query
             GROUP BY asset_id)"
    );
    if ($sql_rmm_bulk) {
        while ($rr = mysqli_fetch_assoc($sql_rmm_bulk)) {
            $rmm_asset_id = intval($rr['asset_id']);
            // An asset can have simultaneous links to more than one RMM
            // integration (e.g. Tactical RMM + Level.io on the same
            // physical device). Without this guard, whichever row this
            // while-loop hit last silently overwrote the map entry. When
            // config_rmm_prefer_tactical is on, don't let a later
            // non-tactical row clobber an already-set tactical_rmm entry.
            $already_tactical = isset($rmm_link_map[$rmm_asset_id])
                && ($rmm_link_map[$rmm_asset_id]['integration_type'] ?? null) === 'tactical_rmm';
            if ($config_rmm_prefer_tactical && $already_tactical && $rr['integration_type'] !== 'tactical_rmm') {
                continue;
            }
            $rmm_status_map[$rmm_asset_id] = $rr['rmm_status'];
            $rmm_alert_map[$rmm_asset_id]  = intval($rr['alert_cnt']);
            $rmm_link_map[$rmm_asset_id]   = [
                'id'                => intval($rr['rmm_link_id']),
                'tactical_agent_id' => $rr['tactical_agent_id'],
                'mesh_node_id'      => $rr['mesh_node_id'],
                'integration_type'  => $rr['integration_type'],
                'logged_in_user'    => trim((string) ($rr['logged_in_user'] ?? '')),
            ];
        }
    }
}
$can_rmm_remote_connect = lookupUserPermission('module_rmm_remote_connect') >= 1;
// "Last signed in" is the user the RMM agent last saw on the computer, so it needs the RMM data loaded above.
$show_last_signed_in = $config_module_enable_rmm && lookupUserPermission('module_rmm') >= 1
    && isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Last_Signed_In', $_GET['show_column']);

// ManageEngine MDM: one query for the visible assets, shown as a small badge (read-only data from the cloud sync).
$mdm_badge_map = [];
if (lookupUserPermission('module_client') >= 1) {
    try {
        $sql_mdm_bulk = mysqli_query($mysqli,
            "SELECT l.asset_id, l.platform, l.is_lost_mode, l.passcode_compliant, l.is_rooted, l.enrollment_status, l.last_contact_at, i.stale_days
             FROM asset_mdm_links l JOIN manageengine_mdm_integrations i ON i.id = l.integration_id AND i.enabled = 1
             WHERE l.asset_id IN (SELECT asset_id FROM assets
                 LEFT JOIN clients ON asset_client_id=client_id
                 WHERE $archive_query $client_query
                 GROUP BY asset_id)"
        );
        while ($sql_mdm_bulk && ($mr = mysqli_fetch_assoc($sql_mdm_bulk))) {
            $mdm_badge_map[(int) $mr['asset_id']] = \ITFlow\Integrations\ManageEngine\MdmDeviceStatus::classify($mr, (int) $mr['stale_days']);
        }
    } catch (\Throwable $e) {
        $mdm_badge_map = [];   // tables not installed yet
    }
}

?>

<div class="col-sm-12 mb-3">
    <div class="btn-toolbar">
        <div class="btn-group btn-block asset-types">
            <?php if($all_count) { ?>
            <a href="?<?php echo $url_query_strings_sort; ?>&type=" class="btn <?php if ($_GET['type'] == 'all' || empty($_GET['type'])) { echo 'btn-primary'; } else { echo 'btn-default'; } ?>">All Assets<span class="right badge text-bg-light ms-2"><?php echo $all_count; ?></span></a>
            <?php } ?>
            <?php
            if ($workstation_count > 0) { ?>
                <a href="?<?php echo $url_query_strings_sort; ?>&type=workstation" class="btn <?php if ($_GET['type'] == 'workstation') { echo 'btn-primary'; } else { echo 'btn-default'; } ?>"><i class="fa fa-fw fa-desktop me-2"></i>Workstations<span class="right badge text-bg-light ms-2"><?php echo $workstation_count; ?></span></a>
                <?php
            }
            if ($server_count > 0) { ?>
                <a href="?<?php echo $url_query_strings_sort; ?>&type=server" class="btn <?php if ($_GET['type'] == 'server') { echo 'btn-primary'; } else { echo 'btn-default'; } ?>"><i class="fa fa-fw fa-server me-2"></i>Servers<span class="right badge text-bg-light ms-2"><?php echo $server_count; ?></span></a>
                <?php
            }
            if ($virtual_count > 0) { ?>
                <a href="?<?php echo $url_query_strings_sort; ?>&type=virtual" class="btn <?php if ($_GET['type'] == 'virtual') { echo 'btn-primary'; } else { echo 'btn-default'; } ?>"><i class="fa fa-fw fa-cloud me-2"></i>Virtual<span class="right badge text-bg-light ms-2"><?php echo $virtual_count; ?></span></a>
                <?php
            }
            if ($network_count > 0) { ?>
                <a href="?<?php echo $url_query_strings_sort; ?>&type=network" class="btn <?php if ($_GET['type'] == 'network') { echo 'btn-primary'; } else { echo 'btn-default'; } ?>"><i class="fa fa-fw fa-network-wired me-2"></i>Network<span class="right badge text-bg-light ms-2"><?php echo $network_count; ?></span></a>
                <?php
            }
            if ($mobile_count > 0) { ?>
                <a href="?<?php echo $url_query_strings_sort; ?>&type=mobile" class="btn <?php if ($_GET['type'] == 'mobile') { echo 'btn-primary'; } else { echo 'btn-default'; } ?>"><i class="fa fa-fw fa-mobile-alt me-2"></i>Mobile<span class="right badge text-bg-light ms-2"><?php echo $mobile_count; ?></span></a>
                <?php
            }
            if ($other_count > 0) { ?>
                <a href="?<?php echo $url_query_strings_sort; ?>&type=other" class="btn <?php if ($_GET['type'] == 'other') { echo 'btn-primary'; } else { echo 'btn-default'; } ?>"><i class="fa fa-fw fa-tag me-2"></i>Other<span class="right badge text-bg-light ms-2"><?php echo $other_count; ?></span></a>
                <?php
            } ?>
        </div>
    </div>
</div>

<?php
// Needs-attention views: one click to the assets that usually need a person (counts honour the department/archive/access scope, not the type tabs).
$_att = ['warranty_expired' => 0, 'warranty_soon' => 0, 'unassigned' => 0, 'unmanaged' => 0];
$_att_rmm = mysqli_query($mysqli, "SHOW TABLES LIKE 'asset_rmm_links'") && mysqli_num_rows(mysqli_query($mysqli, "SHOW TABLES LIKE 'asset_rmm_links'")) > 0
    ? 'EXISTS (SELECT 1 FROM asset_rmm_links WHERE asset_rmm_links.asset_id = assets.asset_id)' : '0';
$_att_mdm = mysqli_query($mysqli, "SHOW TABLES LIKE 'asset_mdm_links'") && mysqli_num_rows(mysqli_query($mysqli, "SHOW TABLES LIKE 'asset_mdm_links'")) > 0
    ? 'EXISTS (SELECT 1 FROM asset_mdm_links WHERE asset_mdm_links.asset_id = assets.asset_id)' : '0';
$_att_row = mysqli_fetch_assoc(mysqli_query($mysqli, "
    SELECT
        SUM(asset_warranty_expire IS NOT NULL AND asset_warranty_expire < CURDATE()) AS warranty_expired,
        SUM(asset_warranty_expire BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 90 DAY)) AS warranty_soon,
        SUM(asset_contact_id = 0 OR asset_contact_id IS NULL) AS unassigned,
        SUM(NOT $_att_rmm AND NOT $_att_mdm) AS unmanaged
    FROM assets
    LEFT JOIN clients ON client_id = asset_client_id
    WHERE $archive_query AND asset_type != 'Firewall/Router'
    $access_permission_query
    $client_query
"));
if ($_att_row) { foreach ($_att as $_k => $_v) { $_att[$_k] = intval($_att_row[$_k]); } }
$_att_base = ($client_url ? $client_url . '&' : '') . ($scope_url ?? '');
$_att_views = [
    ['warranty=expired', 'fa-shield-alt', 'Warranty expired', $_att['warranty_expired'], 'danger', $f_warranty === 'expired'],
    ['warranty=90', 'fa-hourglass-half', 'Warranty ends in 90 days', $_att['warranty_soon'], 'warning', $f_warranty === '90'],
    ['assigned=none', 'fa-user-slash', 'Not assigned to anyone', $_att['unassigned'], 'secondary', $f_assigned === 'none'],
    ['managed=none', 'fa-plug', 'Not managed by RMM or MDM', $_att['unmanaged'], 'secondary', $f_managed === 'none'],
];
if (array_sum($_att)) { ?>
<div class="asset-attention mb-3" role="group" aria-label="Needs attention">
    <span class="asset-attention-label"><i class="fas fa-bullseye me-1" aria-hidden="true"></i>Needs attention</span>
    <?php foreach ($_att_views as [$_q, $_ic, $_lbl, $_n, $_tone, $_on]) { if ($_n < 1 && !$_on) { continue; } ?>
        <a class="asset-attention-chip tone-<?= $_tone ?><?= $_on ? ' active' : '' ?>" href="?<?= htmlspecialchars(trim($_att_base, '&') . '&' . ($_on ? '' : $_q), ENT_QUOTES) ?>"<?= $_on ? ' aria-current="true" title="Click to clear this view"' : '' ?>>
            <i class="fas <?= $_ic ?>" aria-hidden="true"></i><?= $_lbl ?><span class="asset-attention-n"><?= $_n ?></span>
        </a>
    <?php } ?>
</div>
<style nonce="<?= htmlspecialchars($csp_nonce ?? '', ENT_QUOTES) ?>">
    .asset-attention { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
    .asset-attention-label { font-size: .75rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--if-muted, #6c757d); margin-right: .25rem; }
    .asset-attention-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .3rem .75rem; border: 1px solid var(--if-border, #dee2e6); border-radius: 999px; font-size: .875rem; text-decoration: none; white-space: nowrap; color: inherit; background: var(--if-surface, #fff); }
    .asset-attention-chip:hover { border-color: currentColor; text-decoration: none; }
    .asset-attention-chip.tone-danger i { color: #dc3545; }
    .asset-attention-chip.tone-warning i { color: #d98c00; }
    .asset-attention-chip.tone-secondary i { color: #6c757d; }
    .asset-attention-chip.active { background: #0d6efd; border-color: #0d6efd; color: #fff; }
    .asset-attention-chip.active i { color: #fff; }
    .asset-attention-n { font-weight: 700; padding: 0 .45rem; border-radius: 999px; background: rgba(127,127,127,.18); }
    .asset-inline-cell, .asset-inline-cell .asset-inline-link { white-space: nowrap; }
    td:has(> div > .dropdown.d-inline) { white-space: nowrap; }
    td .dropdown.d-inline { display: inline-block !important; }
    td .dropdown.d-inline .btn-tool { padding: 0 .35rem; }
</style>
<?php } ?>

<style nonce="<?= htmlspecialchars($csp_nonce ?? '', ENT_QUOTES) ?>">
    /* QA3: keep the Name column readable (it was collapsing to one character per line) */
    .assets-table > tbody > tr > td:nth-child(2) { min-width: 170px; }
    .assets-table > tbody > tr > td:nth-child(2) .media-body { min-width: 0; overflow-wrap: anywhere; }
    .assets-table > tbody > tr > td:nth-child(2) .media > i { flex: 0 0 auto; }
    .assets-table > thead th:nth-child(4), .assets-table > tbody > tr > td:nth-child(4) { min-width: 110px; }
    /* tighten so Status, Department and the Action menu stay on screen at laptop widths */
    .assets-table > :not(caption) > * > * { padding-left: .5rem; padding-right: .5rem; }
</style>
<div class="card card-dark">
    <div class="card-header py-2">
        <h3 class="card-title mt-2"><i class="fas fa-fw fa-desktop me-2"></i>Assets</h3>
        <div class="card-tools">
            <?php if (itflow_can_assets(2)) { ?>
            <div class="btn-group">
                <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/asset/asset_add.php?<?= $client_url ?>&type=<?= $type_filter ?>">
                    <i class="fas fa-plus me-2"></i>New <?php if ($type_filter) { echo ucwords($type_filter); } else { echo "Asset"; } ?>
                </button>
                <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown"></button>
                <div class="dropdown-menu">
                    <a class="dropdown-item text-dark ajax-modal" href="#"
                        data-modal-url="modals/asset/asset_import.php?<?= $client_url ?>">
                        <i class="fa fa-fw fa-upload me-2"></i>Import
                    </a>
                    <div class="dropdown-divider"></div>
                    <?php if ($num_rows[0] > 0) { ?>

                        <a class="dropdown-item text-dark ajax-modal" href="#"
                            data-modal-url="modals/asset/asset_export.php?<?= $client_url ?>">
                            <i class="fa fa-fw fa-download me-2"></i>Export
                        </a>
                    <?php } ?>
                </div>
            </div>
            <?php } ?>
        </div>
    </div>
    <div class="card-body">
        <form autocomplete="off">
            <?php if ($client_url) { ?>
            <input type="hidden" name="client_id" value="<?php echo $client_id; ?>">
            <?php } ?>
            <?php if ($scope_url) { ?>
            <!-- Keeps the company-wide rail after a filter submit; without it the GET
                 form rebuilds the URL bare and the sidebar swaps back to the app rail. -->
            <input type="hidden" name="scope" value="company">
            <?php } ?>
            <input type="hidden" name="type" value="<?php echo stripslashes(nullable_htmlentities($_GET['type'])); ?>">
            <input type="hidden" name="archived" value="<?php echo $archived; ?>">
            <div class="row">
                <div class="col-md-3">
                    <div class="input-group mb-3 mb-md-0">
                        <input type="search" class="form-control" name="q" value="<?php if (isset($q)) { echo stripslashes(nullable_htmlentities($q)); } ?>" placeholder="Search <?php if (!empty($_GET['type'])) { echo ucwords(stripslashes(nullable_htmlentities($_GET['type']))); } else { echo "Asset"; } ?>s">
                        <div class="input-group-append">
                            <button class="btn btn-dark"><i class="fa fa-search"></i></button>
                        </div>
                    </div>
                </div>
                <?php if ($client_url) { ?>
                <div class="col-md-3">
                    <div class="input-group mb-3 mb-md-0">
                        <select class="form-control select2 auto-submit-select" name="location">
                            <option value="">All Locations</option>

                            <?php
                            $sql_locations_filter = mysqli_query($mysqli, "
                                SELECT DISTINCT location_id, location_name
                                FROM locations
                                WHERE location_client_id = $client_id
                                AND ( EXISTS (SELECT 1 FROM assets WHERE asset_location_id = location_id  AND $archive_query) OR location_id = $location_filter)
                                ORDER BY location_name ASC
                            ");
                            while ($row = mysqli_fetch_assoc($sql_locations_filter)) {
                                $location_id = intval($row['location_id']);
                                $location_name = nullable_htmlentities($row['location_name']);
                            ?>
                                <option <?php if ($location_filter == $location_id) { echo "selected"; } ?> value="<?php echo $location_id; ?>"><?php echo $location_name; ?></option>
                            <?php
                            }
                            ?>

                        </select>
                    </div>
                </div>
                <?php } else { ?>
                <div class="col-md-3">
                    <div class="input-group mb-3 mb-md-0">
                        <select class="form-control select2 auto-submit-select" name="client">
                            <option value="" <?php if ($client == "") { echo "selected"; } ?>>- All Departments -</option>

                            <?php
                            $sql_clients_filter = mysqli_query($mysqli, "
                                SELECT DISTINCT client_id, client_name
                                FROM clients
                                JOIN assets ON asset_client_id = client_id
                                WHERE $archive_query
                                $access_permission_query
                                ORDER BY client_name ASC
                            ");
                            while ($row = mysqli_fetch_assoc($sql_clients_filter)) {
                                $client_id = intval($row['client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);
                            ?>
                                <option <?php if ($client == $client_id) { echo "selected"; } ?> value="<?php echo $client_id; ?>"><?php echo $client_name; ?></option>
                            <?php
                            }
                            ?>

                        </select>
                    </div>
                </div>
                <?php } ?>
                <div class="col-md-2">
                    <div class="input-group mb-3 mb-md-0">
                        <select class="form-control select2 auto-submit-select" name="tags[]" data-placeholder="- Select Tags -" multiple>

                            <?php
                            $sql_tags_filter = mysqli_query($mysqli, "
                                SELECT tag_id, tag_name
                                FROM tags
                                LEFT JOIN asset_tags ON asset_tag_tag_id = tag_id
                                LEFT JOIN assets ON asset_tag_asset_id = asset_id
                                WHERE tag_type = 5
                                $client_query OR tag_id IN ($tag_filter)
                                GROUP BY tag_id
                                HAVING COUNT(asset_tag_asset_id) > 0 OR tag_id IN ($tag_filter)
                            ");
                            while ($row = mysqli_fetch_assoc($sql_tags_filter)) {
                                $tag_id = intval($row['tag_id']);
                                $tag_name = nullable_htmlentities($row['tag_name']); ?>

                                <option value="<?php echo $tag_id ?>" <?php if (isset($_GET['tags']) && in_array($tag_id, $_GET['tags'])) { echo 'selected'; } ?>> <?php echo $tag_name ?> </option>

                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="form-group">
                        <select class="form-control select2 auto-submit-select" name="show_column[]" data-placeholder="- Show Columns -" multiple>
                            <option
                                <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Mac_Address', $_GET['show_column'])) { echo 'selected'; } ?>>Mac_Address
                            </option>
                            <?php if ($config_module_enable_rmm && lookupUserPermission('module_rmm') >= 1) { ?>
                            <option
                                <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Last_Signed_In', $_GET['show_column'])) { echo 'selected'; } ?>>Last_Signed_In
                            </option>
                            <?php } ?>
                            <option
                                <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Purchase_Date', $_GET['show_column'])) { echo 'selected'; } ?>>Purchase_Date
                            </option>
                            <option
                                <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Install_Date', $_GET['show_column'])) { echo 'selected'; } ?>>Install_Date
                            </option>
                            <option
                                <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Warranty_Expire', $_GET['show_column'])) { echo 'selected'; } ?>>Warranty_Expire
                            </option>
                        </select>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="d-flex flex-wrap justify-content-end gap-2 assets-head-actions">
                        <a href="?<?php echo $client_url . $scope_url; ?>&archived=<?php if($archived == 1){ echo 0; } else { echo 1; } ?>"
                            class="btn btn-<?php if($archived == 1){ echo "primary"; } else { echo "default"; } ?>">
                            <i class="fa fa-fw fa-archive me-2"></i>Archived
                        </a>
                        <div class="dropdown" id="bulkActionButton" hidden>
                            <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount"></span>)
                            </button>
                            <div class="dropdown-menu">
                                <button class="dropdown-item"
                                    type="submit" form="bulkActions" name="bulk_favorite_assets">
                                    <i class="fas fa-fw fa-star text-warning me-2"></i>Favorite
                                </button>
                                <div class="dropdown-divider"></div>
                                <button class="dropdown-item"
                                    type="submit" form="bulkActions" name="bulk_unfavorite_assets">
                                    <i class="far fa-fw fa-star me-2"></i>Unfavorite
                                </button>
                                <div class="dropdown-divider"></div>
                                <?php if ($client_url) { ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_assign_contact.php?<?= $client_url ?>"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-user me-2"></i>Assign Contact
                                </a>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_assign_location.php?<?= $client_url ?>"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-map-marker-alt me-2"></i>Assign Location
                                </a>
                                <div class="dropdown-divider"></div>
                                <?php } ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_assign_tags.php"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-tags me-2"></i>Assign Tags
                                </a>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_assign_physical_location.php"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-map-marker-alt me-2"></i>Set Physical Location
                                </a>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_edit_status.php"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-info me-2"></i>Set Status
                                </a>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_edit_type.php"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-layer-group me-2"></i>Set Type
                                </a>
                                <div class="dropdown-divider"></div>
                                <?php if (lookupUserPermission('module_support') >= 2) { // tickets: Tickets/assets/docs only ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_add_ticket.php"
                                    data-modal-size="lg"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-life-ring me-2"></i>Create Tickets
                                </a>
                                <div class="dropdown-divider"></div>
                                <?php } ?>
                                <a class="dropdown-item ajax-modal" href="#"
                                    data-modal-url="modals/asset/asset_bulk_transfer_client.php?<?= $client_url ?>"
                                    data-bulk="true">
                                    <i class="fas fa-fw fa-arrow-right me-2"></i>Transfer to Department
                                </a>
                                <?php if ($archived) { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-info"
                                        type="submit" form="bulkActions" name="bulk_restore_assets">
                                        <i class="fas fa-fw fa-redo me-2"></i>Restore
                                    </button>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger text-bold confirm-link"
                                        type="submit" form="bulkActions" name="bulk_delete_assets">
                                        <i class="fas fa-fw fa-trash me-2"></i>Move to Trash
                                    </button>
                                <?php } else { ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger confirm-link"
                                        type="submit" form="bulkActions" name="bulk_archive_assets">
                                        <i class="fas fa-fw fa-archive me-2"></i>Archive
                                    </button>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <?php
            $_active_filter_count = count($f_status) + count($f_type) + count($f_make) + count($f_os) + ($f_assigned !== '' ? 1 : 0) + ($f_warranty !== '' ? 1 : 0) + ($f_managed !== '' ? 1 : 0) + (!$client_url && $location_filter ? 1 : 0);
            $_render_opts = function (array $values, array $selected) {
                foreach (array_values(array_unique(array_merge($values, $selected))) as $val) {
                    $v = nullable_htmlentities($val);
                    echo "<option value=\"$v\"" . (in_array($val, $selected, true) ? ' selected' : '') . ">$v</option>";
                }
            };
            $opt_base = "FROM assets LEFT JOIN clients ON client_id = asset_client_id WHERE $archive_query $access_permission_query $client_query";
            ?>
            <div class="d-md-none mt-3">
                <button type="button" class="btn btn-default w-100" data-bs-toggle="collapse" data-bs-target="#assetMoreFilters" aria-expanded="<?= $_active_filter_count ? 'true' : 'false' ?>" aria-controls="assetMoreFilters">
                    <i class="fas fa-fw fa-sliders-h me-2"></i>Filters<?= $_active_filter_count ? " ($_active_filter_count)" : '' ?>
                </button>
            </div>
            <div class="collapse<?= $_active_filter_count ? ' show' : '' ?> mt-md-3" id="assetMoreFilters">
                <div class="row g-2 asset-filter-row">
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="atype[]" data-placeholder="Type" aria-label="Filter by type" multiple>
                            <?php $r = mysqli_query($mysqli, "SELECT DISTINCT asset_type $opt_base AND asset_type != '' AND asset_type != 'Firewall/Router' ORDER BY asset_type LIMIT 100"); $vals = []; while ($r && ($o = mysqli_fetch_assoc($r))) { $vals[] = $o['asset_type']; } $_render_opts($vals, $f_type); ?>
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="status[]" data-placeholder="Status" aria-label="Filter by status" multiple>
                            <option value="__none"<?= in_array('__none', $f_status, true) ? ' selected' : '' ?>>(No status)</option>
                            <?php $r = mysqli_query($mysqli, "SELECT category_name FROM categories WHERE category_type = 'asset_status' AND category_archived_at IS NULL ORDER BY category_order ASC, category_name ASC"); $vals = []; while ($r && ($o = mysqli_fetch_assoc($r))) { $vals[] = $o['category_name']; } $r = mysqli_query($mysqli, "SELECT DISTINCT asset_status $opt_base AND asset_status != '' ORDER BY asset_status LIMIT 100"); while ($r && ($o = mysqli_fetch_assoc($r))) { $vals[] = $o['asset_status']; } $_render_opts($vals, array_diff($f_status, ['__none'])); ?>
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="assigned" aria-label="Filter by assigned person">
                            <option value="">Assignee</option>
                            <option value="none"<?= $f_assigned === 'none' ? ' selected' : '' ?>>Unassigned</option>
                            <?php $r = mysqli_query($mysqli, "SELECT DISTINCT contact_id, contact_name FROM assets JOIN contacts ON asset_contact_id = contact_id LEFT JOIN clients ON client_id = asset_client_id WHERE $archive_query $access_permission_query $client_query ORDER BY contact_name LIMIT 500");
                            while ($r && ($o = mysqli_fetch_assoc($r))) { $v = intval($o['contact_id']); echo "<option value=\"$v\"" . ($f_assigned === (string) $v ? ' selected' : '') . ">" . nullable_htmlentities($o['contact_name']) . "</option>"; } ?>
                        </select>
                    </div>
                    <?php if (!$client_url) { ?>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="location" aria-label="Filter by location">
                            <option value="">All locations</option>
                            <?php $r = mysqli_query($mysqli, "SELECT DISTINCT location_id, location_name, client_name FROM assets JOIN locations ON asset_location_id = location_id LEFT JOIN clients ON client_id = asset_client_id WHERE $archive_query $access_permission_query $client_query ORDER BY location_name LIMIT 500");
                            while ($r && ($o = mysqli_fetch_assoc($r))) { $v = intval($o['location_id']); echo "<option value=\"$v\"" . ($location_filter === $v ? ' selected' : '') . ">" . nullable_htmlentities($o['location_name'] . ($o['client_name'] ? ' - ' . $o['client_name'] : '')) . "</option>"; } ?>
                        </select>
                    </div>
                    <?php } ?>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="make[]" data-placeholder="Manufacturer" aria-label="Filter by manufacturer" multiple>
                            <?php $r = mysqli_query($mysqli, "SELECT DISTINCT asset_make $opt_base AND asset_make != '' ORDER BY asset_make LIMIT 200"); $vals = []; while ($r && ($o = mysqli_fetch_assoc($r))) { $vals[] = $o['asset_make']; } $_render_opts($vals, $f_make); ?>
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="os[]" data-placeholder="Operating system" aria-label="Filter by operating system" multiple>
                            <?php $r = mysqli_query($mysqli, "SELECT DISTINCT asset_os $opt_base AND asset_os != '' ORDER BY asset_os LIMIT 200"); $vals = []; while ($r && ($o = mysqli_fetch_assoc($r))) { $vals[] = $o['asset_os']; } $_render_opts($vals, $f_os); ?>
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="warranty" aria-label="Filter by warranty">
                            <option value="">Any warranty</option>
                            <option value="expired"<?= $f_warranty === 'expired' ? ' selected' : '' ?>>Warranty expired</option>
                            <option value="90"<?= $f_warranty === '90' ? ' selected' : '' ?>>Expires in 90 days</option>
                            <option value="none"<?= $f_warranty === 'none' ? ' selected' : '' ?>>No warranty date</option>
                        </select>
                    </div>
                    <div class="col-md-4 col-lg-3 col-xxl">
                        <select class="form-control select2 auto-submit-select" name="managed" aria-label="Filter by management">
                            <option value="">Managed</option>
                            <option value="mdm"<?= $f_managed === 'mdm' ? ' selected' : '' ?>>In MDM</option>
                            <option value="rmm"<?= $f_managed === 'rmm' ? ' selected' : '' ?>>In RMM</option>
                            <option value="none"<?= $f_managed === 'none' ? ' selected' : '' ?>>Not managed</option>
                        </select>
                    </div>
                </div>
            </div>
        </form>

        <?php
        // Active filters as removable chips, a result count and Clear all.
        $_chips = [];
        if ($q !== '') { $_chips[] = rivet_filter_chip('Search: <strong>' . stripslashes(nullable_htmlentities($q)) . '</strong>', rivet_url_without('q')); }
        if (!$client_url && $client) { $_chips[] = rivet_filter_chip('Department: <strong>' . nullable_htmlentities($_chip_names['client']) . '</strong>', rivet_url_without('client')); }
        if ($location_filter) { $_chips[] = rivet_filter_chip('Location: <strong>' . nullable_htmlentities($_chip_names['location']) . '</strong>', rivet_url_without('location')); }
        if ($tag_filter) { $r = mysqli_query($mysqli, "SELECT tag_id, tag_name FROM tags WHERE tag_type = 5 AND tag_id IN ($tag_filter)"); while ($r && ($o = mysqli_fetch_assoc($r))) { $_chips[] = rivet_filter_chip('Tag: <strong>' . nullable_htmlentities($o['tag_name']) . '</strong>', rivet_url_without('tags', $o['tag_id'])); } }
        foreach ($f_type as $v) { $_chips[] = rivet_filter_chip('Type: <strong>' . nullable_htmlentities($v) . '</strong>', rivet_url_without('atype', $v)); }
        foreach ($f_status as $v) { $_chips[] = rivet_filter_chip('Status: <strong>' . ($v === '__none' ? '(none)' : nullable_htmlentities($v)) . '</strong>', rivet_url_without('status', $v)); }
        if ($f_assigned !== '') { $_chips[] = rivet_filter_chip('Assigned: <strong>' . nullable_htmlentities($_chip_names['assigned']) . '</strong>', rivet_url_without('assigned')); }
        foreach ($f_make as $v) { $_chips[] = rivet_filter_chip('Manufacturer: <strong>' . nullable_htmlentities($v) . '</strong>', rivet_url_without('make', $v)); }
        foreach ($f_os as $v) { $_chips[] = rivet_filter_chip('OS: <strong>' . nullable_htmlentities($v) . '</strong>', rivet_url_without('os', $v)); }
        if ($f_warranty !== '') { $_chips[] = rivet_filter_chip('Warranty: <strong>' . ['expired' => 'expired', '90' => 'expires in 90 days', 'none' => 'no date'][$f_warranty] . '</strong>', rivet_url_without('warranty')); }
        if ($f_managed !== '') { $_chips[] = rivet_filter_chip('Managed: <strong>' . ['mdm' => 'in MDM', 'rmm' => 'in RMM', 'none' => 'not managed'][$f_managed] . '</strong>', rivet_url_without('managed')); }
        $_clear_q = array_filter(['client_id' => $client_url ? $client_id : null, 'scope' => $scope_url ? 'company' : null, 'type' => $_GET['type'] ?: null, 'archived' => $archived ?: null]);
        $_clear_href = '?' . http_build_query($_clear_q);
        ?>
        <div class="filter-summary d-flex flex-wrap align-items-center gap-2 mt-3 mb-2" aria-live="polite">
            <span class="text-secondary small"><strong><?= intval($num_rows[0]) ?></strong> <?= $num_rows[0] == 1 ? 'asset' : 'assets' ?><?= $_chips ? ' match' : '' ?></span>
            <?= implode('', $_chips) ?>
            <?php if (count($_chips) > 0) { ?><a class="small ms-1" href="<?= htmlspecialchars($_clear_href) ?>">Clear all</a><?php } ?>
        </div>
        <form id="bulkActions" action="post.php" method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?>">

            <div class="table-responsive table-sticky-head">
                <table class="table border table-hover assets-table stack-cards">
                    <thead class="thead-light <?php if (!$num_rows[0]) { echo "d-none"; } ?> text-nowrap">
                    <tr>
                        <td class="bg-light checkbox-column">
                            <div class="form-check">
                                <input class="form-check-input" id="selectAllCheckbox" type="checkbox" aria-label="Select all assets on this page">
                            </div>
                        </td>
                        <?= rivet_sortable_th('Name', 'asset_name') ?>
                        <?= rivet_sortable_th('Type', 'asset_type', 'asset-col-type') ?>
                        <?php if ($_GET['type'] !== 'virtual') { echo rivet_sortable_th('Model', 'asset_make'); } ?>
                        <?= rivet_sortable_th('IP', 'interface_ip') ?>
                        <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Mac_Address', $_GET['show_column'])) { echo rivet_sortable_th('MAC Address', 'interface_mac'); } ?>
                        <?php if ($show_last_signed_in) { echo rivet_sortable_th('Last Signed In', 'logged_in_user'); } ?>
                        <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Purchase_Date', $_GET['show_column'])) { echo rivet_sortable_th('Purchase Date', 'asset_purchase_date'); } ?>
                        <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Install_Date', $_GET['show_column'])) { echo rivet_sortable_th('Install Date', 'asset_install_date'); } ?>
                        <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Warranty_Expire', $_GET['show_column'])) { echo rivet_sortable_th('Warranty Expire', 'asset_warranty_expire'); } ?>
                        <?php if ($_GET['type'] !== 'network' && $_GET['type'] !== 'server' && $_GET['type'] !== 'other') { echo rivet_sortable_th('Assigned To', 'contact_name'); } ?>
                        <?= rivet_sortable_th('Location', 'location_name') ?>
                        <?= rivet_sortable_th('Status', 'asset_status') ?>
                        <?php if (!$client_url) { echo rivet_sortable_th('Department', 'client_name'); } ?>
                        <th class="text-center">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php

                    while ($row = mysqli_fetch_assoc($sql)) {
                        $client_id = intval($row['client_id']);
                        $client_name = nullable_htmlentities($row['client_name']);
                        $asset_id = intval($row['asset_id']);
                        $asset_type = nullable_htmlentities($row['asset_type']);
                        $asset_name = nullable_htmlentities($row['asset_name']);
                        $asset_description = nullable_htmlentities($row['asset_description']);
                        if ($asset_description) {
                            $asset_description_display = $asset_description;
                        } else {
                            $asset_description_display = "-";
                        }
                        $asset_make = nullable_htmlentities($row['asset_make']);
                        $asset_model = nullable_htmlentities($row['asset_model']);
                        $asset_serial = nullable_htmlentities($row['asset_serial']);
                        if ($asset_serial) {
                            $asset_serial_display = "<span class='text-monospace'>$asset_serial</span>";
                        } else {
                            $asset_serial_display = "-";
                        }
                        $asset_tag_display = getFallBack(nullable_htmlentities($row['asset_tag']));
                        $asset_pin_display = getFallBack(nullable_htmlentities($row['asset_pin']));
                        $asset_os = nullable_htmlentities($row['asset_os']);
                        $asset_ip = getFallBack(nullable_htmlentities($row['interface_ip']));
                        $asset_ipv6 = nullable_htmlentities($row['interface_ipv6']);
                        $asset_nat_ip = nullable_htmlentities($row['interface_nat_ip']);
                        $asset_mac = nullable_htmlentities(getFallBack($row['interface_mac']));
                        $asset_uri = sanitize_url($row['asset_uri']);
                        $asset_uri_2 = sanitize_url($row['asset_uri_2']);
                        $asset_uri_client = sanitize_url($row['asset_uri_client']);
                        $asset_status = nullable_htmlentities($row['asset_status']);
                        // Hex only: it lands in a style="" attribute, where
                        // HTML-escaping alone doesn't stop CSS injection.
                        $asset_status_color = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $row['asset_status_color']) ? $row['asset_status_color'] : '';
                        $asset_purchase_reference = nullable_htmlentities($row['asset_purchase_reference']);
                        $asset_purchase_date = nullable_htmlentities($row['asset_purchase_date']);
                        if ($asset_purchase_date) {
                            $asset_purchase_date_display = $asset_purchase_date;
                        } else {
                            $asset_purchase_date_display = "-";
                        }
                        $asset_warranty_expire = nullable_htmlentities($row['asset_warranty_expire']);
                        if ($asset_warranty_expire) {
                            $asset_warranty_expire_display = $asset_warranty_expire;
                        } else {
                            $asset_warranty_expire_display = "-";
                        }
                        $asset_install_date = nullable_htmlentities($row['asset_install_date']);
                        if ($asset_install_date) {
                            $asset_install_date_display = $asset_install_date;
                        } else {
                            $asset_install_date_display = "-";
                        }
                        $asset_photo = nullable_htmlentities($row['asset_photo']);
                        $asset_physical_location = nullable_htmlentities($row['asset_physical_location']);
                        if ($asset_physical_location) {
                            $asset_physical_location_display = "<div class='text-secondary'>$asset_physical_location</div>";
                        } else {
                            $asset_physical_location_display = "";
                        }
                        $asset_notes = nullable_htmlentities($row['asset_notes']);
                        $asset_favorite = intval($row['asset_favorite']);
                        $asset_created_at = nullable_htmlentities($row['asset_created_at']);
                        $asset_archived_at = nullable_htmlentities($row['asset_archived_at']);
                        $asset_vendor_id = intval($row['asset_vendor_id']);
                        $asset_location_id = intval($row['asset_location_id']);
                        $asset_contact_id = intval($row['asset_contact_id']);
                        $asset_network_id = intval($row['interface_network_id']);

                        $device_icon = getAssetIcon($asset_type);

                        $contact_archived_at = nullable_htmlentities($row['contact_archived_at']);
                        if ($contact_archived_at) {
                            $contact_archive_display = "<span class='text-danger'>(Archived)</span>";
                        } else {
                            $contact_archive_display = '';
                        }
                        $contact_name = nullable_htmlentities($row['contact_name']);
                        if ($contact_name && !$assets_can_open_contacts) {
                            $contact_name_display = "$contact_name $contact_archive_display";   // no Departments: the name, no contact card (roles audit P4)
                        } elseif ($contact_name) {
                            $contact_name_display = "<a class='ajax-modal' href='#' data-modal-url='modals/contact/contact_details.php?id=$asset_contact_id' data-modal-size='lg'>$contact_name $contact_archive_display</a>";
                        } else {
                            $contact_name_display = "-";
                        }

                        $location_name = nullable_htmlentities($row['location_name']);
                        if (empty($location_name)) {
                            $location_name = "-";
                        }
                        $location_archived_at = nullable_htmlentities($row['location_archived_at']);
                        if ($location_archived_at) {
                            $location_name_display = "<div class='text-danger' title='Archived'><s>$location_name</s></div>";
                        } else {
                            $location_name_display = $location_name;
                        }

                        $sql_credentials = mysqli_query($mysqli, "SELECT * FROM credentials WHERE credential_asset_id = $asset_id");
                        $credential_count = mysqli_num_rows($sql_credentials);

                        // Tags
                        $asset_tag_name_display_array = array();
                        $asset_tag_id_array = array();
                        $sql_asset_tags = mysqli_query($mysqli, "SELECT * FROM asset_tags LEFT JOIN tags ON asset_tag_tag_id = tag_id WHERE asset_tag_asset_id = $asset_id ORDER BY tag_name ASC");
                        while ($row = mysqli_fetch_assoc($sql_asset_tags)) {

                            $asset_tag_id = intval($row['tag_id']);
                            $asset_tag_name = nullable_htmlentities($row['tag_name']);
                            $asset_tag_color = nullable_htmlentities($row['tag_color']);
                            if (empty($asset_tag_color)) {
                                $asset_tag_color = "dark";
                            }
                            $asset_tag_icon = nullable_htmlentities($row['tag_icon']);
                            if (empty($asset_tag_icon)) {
                                $asset_tag_icon = "tag";
                            }

                            $asset_tag_id_array[] = $asset_tag_id;
                            $asset_tag_name_display_array[] = "<a href='assets.php?$client_url$scope_url tags[]=$asset_tag_id'><span class='badge " . tagTextClass($asset_tag_color) . " p-1 me-1' style='background-color: $asset_tag_color;'><i class='fa fa-fw fa-$asset_tag_icon me-1'></i>$asset_tag_name</span></a>";
                        }
                        $asset_tags_display = implode('', $asset_tag_name_display_array);

                        ?>
                        <tr data-asset-id="<?= $asset_id ?>" data-client-id="<?= $client_id ?>">
                            <td class="bg-light checkbox-column">
                                <div class="form-check">
                                    <input class="form-check-input bulk-select" type="checkbox" name="asset_ids[]" value="<?= $asset_id ?>" aria-label="Select <?= $asset_name ?>">
                                </div>
                            </td>
                            <td>
                                <a class="text-dark" href="asset_details.php?<?= $client_id ? "client_id=$client_id&" : '' ?>asset_id=<?= $asset_id ?>">
                                    <div class="media">
                                        <i class="fa fa-fw fa-2x fa-<?= $device_icon ?> me-3 mt-1 asset-icon"></i>
                                        <div class="media-body">
                                            <div>
                                                <?= $asset_name ?>

                                                <?php if ($asset_favorite) { echo "<i class='fas fa-fw fa-star text-warning' title='Favorite'></i>"; } ?>
                                                <?php if (isset($rmm_status_map[$asset_id])): $rs = $rmm_status_map[$asset_id]; ?>
                                                <span class="badge badge-<?= $rs === 'online' ? 'success' : 'secondary' ?> ms-1" title="RMM: <?= htmlspecialchars($rs) ?>"><?= $rs === 'online' ? 'Online' : 'Offline' ?></span>
                                                <?php endif; ?>
                                                <?php if (isset($mdm_badge_map[$asset_id])): $ms = $mdm_badge_map[$asset_id]; ?>
                                                <span class="badge badge-<?= $ms['class'] ?> text-bg-<?= $ms['class'] ?> ms-1" title="ManageEngine MDM: <?= htmlspecialchars($ms['label']) ?>"><i class="fas fa-tablet-alt me-1"></i>MDM<?= $ms['state'] === 'ok' || $ms['state'] === 'unknown' ? '' : ': ' . htmlspecialchars($ms['label']) ?></span>
                                                <?php endif; ?>
                                                </div>
                                            <div><small class="text-secondary"><?= $asset_description ?></small></div>
                                            <?php if ($asset_tags_display) { echo $asset_tags_display; } ?>
                                        </div>
                                    </div>
                                </a>
                                <?php // laptop widths have no Type column: the same facts as one small line under the name ?>
                                <div class="asset-type-line small text-secondary"><?= $asset_type ?><?= $asset_os ? ' &middot; ' . $asset_os : '' ?><?php foreach ([$asset_uri, $asset_uri_2, $asset_uri_client] as $_u) { if ($_u) { ?> <a href="<?= $_u ?>" target="_blank" rel="noopener" title="<?= $_u ?>" aria-label="Open link"><i class="fas fa-external-link-alt" aria-hidden="true"></i></a><?php } } ?></div>
                            </td>

                            <td class="asset-col-type">
                                <div>
                                    <?= $asset_type ?>
                                    <?php if ( !empty($asset_uri) || !empty($asset_uri_2) || !empty($asset_uri_client)) { ?>
                                    <div class="dropdown d-inline">
                                        <button class="btn btn-tool" type="button" data-bs-toggle="dropdown">
                                            <i class="fas fa-external-link-alt"></i>
                                        </button>
                                        <div class="dropdown-menu">
                                            <?php if ($asset_uri) { ?>
                                            <a href="<?php echo $asset_uri; ?>" alt="<?php echo $asset_uri; ?>" target="_blank" class="dropdown-item" >
                                                <i class="fa fa-fw fa-external-link-alt me-2"></i><?php echo truncate($asset_uri,40); ?>
                                            </a>
                                            <?php } ?>
                                            <?php if ($asset_uri_2) { ?>
                                            <div class="dropdown-divider"></div>
                                            <a href="<?php echo $asset_uri_2; ?>" target="_blank" class="dropdown-item" >
                                                <i class="fa fa-fw fa-external-link-alt me-2"></i><?php echo truncate($asset_uri_2,40); ?>
                                            </a>
                                            <?php } ?>
                                            <?php if ($asset_uri_client) { ?>
                                            <div class="dropdown-divider"></div>
                                            <a href="<?php echo $asset_uri_client; ?>" target="_blank" class="dropdown-item" >
                                                <i class="fa fa-fw fa-external-link-alt me-2"></i>Department URI: <?php echo truncate($asset_uri_client,40); ?>
                                            </a>
                                            <?php } ?>
                                        </div>
                                    </div>
                                    <?php } ?>
                                </div>
                                <div><small class="text-secondary"><?= $asset_os ?></small></div>
                            </td>

                            <?php if ($_GET['type'] !== 'virtual') { ?>
                                <td>
                                    <div><?php echo "$asset_make $asset_model"; ?></div>
                                    <div><small class="text-secondary"><?php echo $asset_serial_display; ?></small></div>
                                    <?php if ($_GET['type'] === 'mobile') { ?>
                                    <div><small class="text-secondary">Tag: <?= $asset_tag_display ?> &middot; PIN: <?= $asset_pin_display ?></small></div>
                                    <?php } ?>
                                </td>
                            <?php } ?>
                                <td class="text-nowrap">
                                    <?php echo $asset_ip; ?>
                                    <div class="text-secondary"><small><?php echo $asset_ipv6; ?></small></div>
                                </td>
                            <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Mac_Address', $_GET['show_column'])) { ?>
                                <td><?php echo $asset_mac; ?></td>
                            <?php } ?>
                            <?php if ($show_last_signed_in) { $lsi_user = $rmm_link_map[$asset_id]['logged_in_user'] ?? ''; ?>
                                <td><?php if ($lsi_user !== '') { ?><span class="text-break"><?= str_replace('\\', '\\<wbr>', nullable_htmlentities($lsi_user)) ?></span><?php } else { ?><span class="text-secondary">-</span><?php } ?></td>
                            <?php } ?>
                            <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Purchase_Date', $_GET['show_column'])) { ?>
                                <td><?php echo $asset_purchase_date_display; ?></td>
                            <?php } ?>
                            <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Install_Date', $_GET['show_column'])) { ?>
                                <td><?php echo $asset_install_date_display; ?></td>
                            <?php } ?>
                            <?php if (isset($_GET['show_column']) && is_array($_GET['show_column']) && in_array('Warranty_Expire', $_GET['show_column'])) { ?>
                                <td><?php echo $asset_warranty_expire_display; ?></td>
                            <?php } ?>
                            <?php if ($can_inline_edit) { ?>
                                <?php /* Click-to-change cells - markup mirrored by agent/js/asset_inline_edit.js's render(), keep the two in step. */ ?>
                                <?php if ($_GET['type'] !== 'network' && $_GET['type'] !== 'other' && $_GET['type'] !== 'server') { ?>
                                <td class="asset-inline-cell" data-field="contact" data-value="<?= $asset_contact_id ?>" data-label="<?= $contact_name ?>">
                                    <button type="button" class="asset-inline-trigger" title="Change who this is assigned to" aria-label="Change assigned person for <?= $asset_name ?>">
                                        <span class="asset-inline-text<?= $contact_name ? '' : ' text-secondary' ?>"><?= $contact_name ?: '-' ?></span><?php if ($contact_name && $contact_archived_at) { ?><span class="asset-inline-note text-danger ms-1">(Archived)</span><?php } ?><i class="fas fa-chevron-down asset-inline-caret" aria-hidden="true"></i>
                                    </button>
                                    <?php /* The name itself is now the dropdown - this keeps the contact card one click away. */ ?>
                                    <?php if ($assets_can_open_contacts) { ?>
                                    <a href="#" class="asset-inline-link ajax-modal<?= $contact_name ? '' : ' d-none' ?>" data-modal-url="modals/contact/contact_details.php?id=<?= $asset_contact_id ?>" data-modal-size="lg" title="Open contact card" aria-label="Open contact card for <?= $contact_name ?>"><i class="far fa-id-card" aria-hidden="true"></i></a>
                                    <?php } ?>
                                </td>
                                <?php } ?>
                                <td class="asset-inline-cell" data-field="location" data-value="<?= $asset_location_id ?>" data-label="<?= $location_name === '-' ? '' : $location_name ?>" data-archived="<?= $location_archived_at ? 1 : 0 ?>">
                                    <button type="button" class="asset-inline-trigger" title="Change location" aria-label="Change location of <?= $asset_name ?>">
                                        <span class="asset-inline-text<?= $location_name === '-' ? ' text-secondary' : ($location_archived_at ? ' text-danger text-decoration-line-through' : '') ?>"><?= $location_name ?></span><i class="fas fa-chevron-down asset-inline-caret" aria-hidden="true"></i>
                                    </button>
                                    <div><small><?php echo $asset_physical_location_display; ?></small></div>
                                </td>
                                <td class="asset-inline-cell" data-field="status" data-value="<?= $asset_status ?>" data-label="<?= $asset_status ?>">
                                    <button type="button" class="asset-inline-trigger" title="Change status" aria-label="Change status of <?= $asset_name ?> (now: <?= $asset_status !== '' ? $asset_status : 'none' ?>)">
                                        <?= rivet_status_badge($asset_status, $asset_status_color, 'asset-inline-badge') ?><i class="fas fa-chevron-down asset-inline-caret" aria-hidden="true"></i>
                                    </button>
                                </td>
                                <?php if (!$client_url) { ?>
                                <td class="asset-inline-cell" data-field="client" data-value="<?= $client_id ?>" data-label="<?= $client_id ? $client_name : '' ?>">
                                    <button type="button" class="asset-inline-trigger" title="Change department" aria-label="Change department of <?= $asset_name ?>">
                                        <span class="asset-inline-text<?= $client_id ? '' : ' text-secondary' ?>"><?= $client_id ? $client_name : '-' ?></span><i class="fas fa-chevron-down asset-inline-caret" aria-hidden="true"></i>
                                    </button>
                                    <a href="assets.php?client_id=<?= $client_id ?>" class="asset-inline-link<?= $client_id ? '' : ' d-none' ?>" title="Show this department's assets" aria-label="Show assets of <?= $client_name ?>"><i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                                </td>
                                <?php } ?>
                            <?php } else { ?>
                            <?php if ($_GET['type'] !== 'network' && $_GET['type'] !== 'other' && $_GET['type'] !== 'server') { ?>
                                <td><?php echo $contact_name_display; ?></td>
                            <?php } ?>
                            <td>
                                <div><?php echo $location_name_display; ?></div>
                                <div><small><?php echo $asset_physical_location_display; ?></small></div>
                            </td>
                            <td><?= $asset_status !== '' ? rivet_status_badge($asset_status, $asset_status_color) : '<span class="text-secondary">-</span>' ?></td>
                            <?php if (!$client_url) { ?>
                            <td><?php if ($client_id) { ?><a href="assets.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a><?php } else { ?><span class="text-secondary">-</span><?php } ?></td>
                            <?php } ?>
                            <?php } ?>
                            <td class="text-center">
                                <div class="btn-group">
                                    <?php $rmm_link_row = $rmm_link_map[$asset_id] ?? null; ?>
                                    <?php if ($can_rmm_remote_connect && !empty($rmm_link_row['tactical_agent_id'])) { ?>
                                        <button type="button" class="btn btn-success btn-sm" data-rmm-action="connect" data-link-id="<?= intval($rmm_link_row['id']) ?>" data-rmm-type="tactical" title="Remote Connect">
                                            <i class="fas fa-desktop"></i>
                                        </button>
                                        <?php if (!empty($rmm_link_row['mesh_node_id'])) { ?>
                                        <button type="button" class="btn btn-success btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" data-boundary="window"></button>
                                        <div class="dropdown-menu">
                                            <a class="dropdown-item" href="#" data-rmm-action="connect" data-link-id="<?= intval($rmm_link_row['id']) ?>" data-rmm-type="mesh">
                                                <i class="fas fa-tv me-2"></i>MeshCentral Remote Desktop
                                            </a>
                                        </div>
                                        <?php } ?>
                                    <?php } ?>
                                    <div class="dropdown dropleft text-center">
                                        <button class="btn btn-secondary btn-sm" type="button" data-bs-toggle="dropdown" data-boundary="window" aria-label="Actions for <?= $asset_name ?>"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></button>
                                        <div class="dropdown-menu">
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/asset/asset_edit.php?id=<?= $asset_id ?>">
                                                <i class="fas fa-fw fa-edit me-2"></i>Edit
                                            </a>
                                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/asset/asset_copy.php?id=<?= $asset_id ?>">
                                                <i class="fas fa-fw fa-copy me-2"></i>Copy
                                            </a>
                                            <?php if (itflow_can_assets(2)) { // same levels as the post handler: Archive and Restore need Modify, Move to Trash needs Full ?>
                                                <?php if ($asset_archived_at) { ?>
                                                <a class="dropdown-item text-info" href="post.php?restore_asset=<?php echo $asset_id; ?>&csrf_token=<?php echo $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-redo me-2"></i>Restore
                                                </a>
                                                <?php if (itflow_can_assets(3)) { ?>
                                                <a class="dropdown-item text-danger text-bold confirm-link" href="post.php?delete_asset=<?php echo $asset_id; ?>&csrf_token=<?php echo $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-trash me-2"></i>Move to Trash
                                                </a>
                                                <?php } ?>
                                                <?php } else { ?>
                                                <a class="dropdown-item text-danger confirm-link" href="post.php?archive_asset=<?php echo $asset_id; ?>&csrf_token=<?php echo $_SESSION['csrf_token'] ?>">
                                                    <i class="fas fa-fw fa-archive me-2"></i>Archive
                                                </a>
                                                <?php } ?>

                                            <?php } ?>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>

                        <?php

                    }

                    ?>

                    </tbody>
                </table>
                <?php if (!$num_rows[0]) { ?>
                <div class="text-center text-secondary py-5">
                    <i class="fas fa-2x fa-desktop mb-3 d-block" aria-hidden="true"></i>
                    <?php if ($_chips) { ?>
                        <p class="mb-1"><strong>No assets match these filters.</strong></p>
                        <p class="mb-3 small">Remove a filter above, or clear them all.</p>
                        <a class="btn btn-default" href="<?= htmlspecialchars($_clear_href) ?>">Clear all filters</a>
                    <?php } else { ?>
                        <p class="mb-1"><strong>No assets here yet.</strong></p>
                        <p class="mb-0 small">Use New Asset or Import to add the first one.</p>
                    <?php } ?>
                </div>
                <?php } ?>
            </div>
        </form>
        <?php require_once "../includes/filter_footer.php"; ?>
    </div>
</div>

<script src="../js/bulk_actions.js"></script>

<?php if ($inline_edit_data !== null) { ?>
<!-- Option lists for the inline-edit cells: a data block, not code, so the
     CSP nonce rule for executable inline scripts doesn't apply to it. -->
<script type="application/json" id="assetInlineEditData"><?= json_encode($inline_edit_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="/agent/js/asset_inline_edit.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/agent/js/asset_inline_edit.js') ?>"></script>
<?php } ?>

<?php if ($config_module_enable_rmm && $can_rmm_remote_connect) { ?>
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
function rmmConnect(linkId, type) {
    // js/rmm_launch.js opens the Rivet Console when it is switched on, otherwise the stock tab (a tab opened inside the click, so a browser does not block it).
    window.RivetRmmLaunch.connect({linkId: linkId, type: type, csrf: '<?= $_SESSION["csrf_token"] ?>'});
}

// Delegated wiring (CSP forbids inline onclick= attributes)
document.addEventListener('click', function (e) {
    const el = e.target.closest('[data-rmm-action="connect"]');
    if (!el) return;
    e.preventDefault();
    rmmConnect(parseInt(el.dataset.linkId, 10), el.dataset.rmmType);
});
</script>
<?php } ?>

<?php
require_once "../includes/footer.php";
