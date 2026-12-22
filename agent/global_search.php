<?php
require_once __DIR__ . '/../includes/ticket_access.php';

require_once "includes/inc_all.php";
require_once __DIR__ . '/../includes/credential_reveal_markup.php'; // IT-DS-20: masked placeholders, values fetched on demand

// Initialize the HTML Purifier to prevent XSS
require "../plugins/htmlpurifier/HTMLPurifier.standalone.php";
require_once "../plugins/htmlpurifier/rivet_html_policy.php";

$purifier_config = HTMLPurifier_Config::createDefault();

rivet_html_policy_apply($purifier_config, 'strict');
$purifier_config->set('URI.AllowedSchemes', ['data' => true, 'src' => true, 'http' => true, 'https' => true]);
$purifier = new HTMLPurifier($purifier_config);

$gs_term = isset($_GET['query']) && is_string($_GET['query']) ? trim($_GET['query']) : '';

// The page's own search field: the only one there is on a phone (the top bar's is hidden below md and its magnifier leads here), and what
// shows at any width before anything has been searched for.
?>
<form class="gs-form mb-3<?= $gs_term !== '' ? ' d-md-none' : '' ?>" action="global_search.php" role="search">
    <div class="input-group">
        <input type="search" class="form-control" name="query" value="<?= nullable_htmlentities($gs_term) ?>" placeholder="Name, ticket number, serial number..." aria-label="Search everywhere" enterkeyhint="search"<?= $gs_term === '' ? ' autofocus' : '' ?>>
        <button class="btn btn-primary" type="submit"><i class="fas fa-search me-1" aria-hidden="true"></i>Search</button>
    </div>
</form>
<?php

if ($gs_term !== '') {

    $query = sanitizeInput($_GET['query']);

    $phone_query = preg_replace("/[^0-9]/", '', $query);
    if (empty($phone_query)) {
        $phone_query = $query;
    }

    $ticket_num_query = str_replace("$config_ticket_prefix", "", "$query");

    // Roles audit P1a: each section only for the module that owns it. Departments and contacts need
    // Departments; tickets, replies, recurring tickets, documents, files, domains and vendors need
    // Tickets/assets/docs; assets need Assets or Tickets/assets/docs;
    // credentials need Credentials (below). A section the role lacks is never queried.
    $gs_clients = lookupUserPermission('module_client') >= 1;
    $gs_support = lookupUserPermission('module_support') >= 1;
    $gs_assets  = itflow_can_assets(1);

    $sql_clients = !($gs_clients) ? null : mysqli_query($mysqli, "SELECT * FROM clients
        LEFT JOIN (
            SELECT ds.client_id, MIN(ds.location_id) AS location_id
            FROM department_sites ds
            GROUP BY ds.client_id
        ) ds_primary ON ds_primary.client_id = clients.client_id
        LEFT JOIN locations ON locations.location_id = ds_primary.location_id
        WHERE client_archived_at IS NULL
            AND (client_name LIKE '%$query%' OR client_abbreviation LIKE '%$query%')
            $access_permission_query
        ORDER BY clients.client_id DESC LIMIT 5"
    );

    $sql_contacts = !($gs_clients) ? null : mysqli_query($mysqli, "SELECT * FROM contacts
        LEFT JOIN clients ON client_id = contact_client_id
        WHERE contact_archived_at IS NULL
            AND (contact_name LIKE '%$query%'
            OR contact_title LIKE '%$query%'
            OR contact_email LIKE '%$query%'
            OR contact_phone LIKE '%$phone_query%'
            OR contact_mobile LIKE '%$phone_query%')
            $access_permission_query
        ORDER BY contact_id DESC LIMIT 5"
    );

    // Platform search (ITFlow\Links\PlatformSearch): software, networks, services, vendor roles and linked records.
    $gs_actor = \ITFlow\Links\LinkActor::fromSession($mysqli);
    $gs_platform = new \ITFlow\Links\PlatformSearch($mysqli);
    // A query that is a role word ("reseller") also finds the vendors that hold that role on an asset or software title.
    $gs_role_vendor_ids = $gs_platform->vendorIdsWithRole($query);
    $vendor_role_clause = $gs_role_vendor_ids ? ' OR vendor_id IN (' . implode(',', $gs_role_vendor_ids) . ')' : '';

    $sql_vendors = !($gs_support) ? null : mysqli_query($mysqli, "SELECT * FROM vendors
        LEFT JOIN clients ON vendor_client_id = client_id
        WHERE vendor_archived_at IS NULL
            AND (vendor_name LIKE '%$query%' OR vendor_phone LIKE '%$phone_query%'$vendor_role_clause)
            " . vendorAccessScopeSql($access_permission_query) . "
        ORDER BY vendor_id DESC LIMIT 5"
    );

    $sql_domains = !($gs_support) ? null : mysqli_query($mysqli, "SELECT * FROM domains
        LEFT JOIN clients ON domain_client_id = client_id
        WHERE domain_archived_at IS NULL
            AND domain_name LIKE '%$query%'
            $access_permission_query
        ORDER BY domain_id DESC LIMIT 5"
    );

    $sql_documents = !($gs_support) ? null : mysqli_query($mysqli, "SELECT * FROM documents
        LEFT JOIN clients on document_client_id = clients.client_id
        WHERE document_archived_at IS NULL
            AND MATCH(document_content_raw) AGAINST ('$query')
            $access_permission_query
        ORDER BY document_id DESC LIMIT 5"
    );

    $sql_files = !($gs_support) ? null : mysqli_query($mysqli, "SELECT * FROM files
        LEFT JOIN clients ON file_client_id = client_id
        LEFT JOIN folders ON folder_id = file_folder_id
        WHERE file_archived_at IS NULL
            AND (file_name LIKE '%$query%'
            OR file_description LIKE '%$query%')
            $access_permission_query
        ORDER BY file_id DESC LIMIT 5"
    );

    $sql_tickets = !($gs_support) ? null : mysqli_query($mysqli, "SELECT * FROM tickets
        LEFT JOIN clients on tickets.ticket_client_id = clients.client_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_archived_at IS NULL
            AND (ticket_subject LIKE '%$query%'
            OR ticket_details LIKE '%$query%'
            OR CONCAT(ticket_prefix,ticket_number) LIKE '%$query%'
            OR ticket_number = '$ticket_num_query')
            " . ticketAccessSql('tickets.ticket_client_id') . "
        ORDER BY ticket_id DESC LIMIT 5"
    );

    $sql_recurring_tickets = !($gs_support) ? null : mysqli_query($mysqli, "SELECT * FROM recurring_tickets
        LEFT JOIN clients ON recurring_ticket_client_id = client_id
        WHERE (recurring_ticket_subject LIKE '%$query%'
            OR recurring_ticket_details LIKE '%$query%')
            $access_permission_query
        ORDER BY recurring_ticket_id DESC LIMIT 5"
    );

    $sql_credentials = !(lookupUserPermission('module_credential') >= 1) ? null : mysqli_query($mysqli, "SELECT * FROM credentials
        LEFT JOIN contacts ON credential_contact_id = contact_id
        LEFT JOIN clients ON credential_client_id = client_id
        WHERE credential_archived_at IS NULL
            AND (credential_name LIKE '%$query%' OR credential_description LIKE '%$query%')
            $access_permission_query
        ORDER BY credential_id DESC LIMIT 5"
    );

    $sql_assets = !($gs_assets) ? null : mysqli_query($mysqli,"SELECT * FROM assets
        LEFT JOIN contacts ON asset_contact_id = contact_id
        LEFT JOIN locations ON asset_location_id = location_id
        LEFT JOIN clients ON asset_client_id = client_id
        LEFT JOIN asset_interfaces ON interface_asset_id = asset_id AND interface_primary = 1
        WHERE asset_archived_at IS NULL
            AND (asset_name LIKE '%$query%' OR asset_description LIKE '%$query%' OR asset_type LIKE '%$query%' OR asset_make LIKE '%$query%' OR asset_model LIKE '%$query%' OR asset_serial LIKE '%$query%' OR asset_os LIKE '%$query%' OR interface_ip LIKE '%$query%' OR interface_nat_ip LIKE '%$query%' OR interface_mac LIKE '%$query%' OR asset_status LIKE '%$query%')
            $access_permission_query
        ORDER BY asset_name DESC LIMIT 5"
    );

    $sql_ticket_replies = !($gs_support) ? null : mysqli_query($mysqli,"SELECT * FROM ticket_replies
        LEFT JOIN tickets ON ticket_reply_ticket_id = ticket_id
        LEFT JOIN clients ON ticket_client_id = client_id
        WHERE ticket_reply_archived_at IS NULL
            AND (ticket_reply LIKE '%$query%')
            $access_permission_query
        ORDER BY ticket_id DESC, ticket_reply_id ASC LIMIT 20"
    );

    // Knowledge base articles - not client-scoped by $access_permission_query,
    // matching agent/kb_articles.php's own central-list query.
    $sql_kb_articles = null;
    if (!empty($config_module_enable_kb) && lookupUserPermission('module_kb') >= 1) {
        // IT-DS-18: department scope + literal wildcards
        require_once __DIR__ . '/../includes/kb_search_scope.php';
        $kb_like = kbLikeTerm($mysqli, (string) $_GET['query']);
        $kb_scope = kbArticleScopeSql('kb_articles.kb_article_client_id');
        $sql_kb_articles = mysqli_query($mysqli, "SELECT kb_article_id, kb_article_title FROM kb_articles
            WHERE kb_article_archived_at IS NULL $kb_scope
                AND (kb_article_title LIKE '%$query%' OR kb_article_content_raw LIKE '%$kb_like%')
            ORDER BY kb_article_updated_at DESC LIMIT 5"
        );
    }

    $gs_software = $gs_support ? $gs_platform->software($gs_actor, $_GET['query'], 5) : [];
    $gs_networks = $gs_support ? $gs_platform->networks($gs_actor, $_GET['query'], 5) : [];
    $gs_services = $gs_support ? $gs_platform->services($gs_actor, $_GET['query'], 5) : [];
    $gs_linked = $gs_platform->linkedRecords($gs_actor, $_GET['query'], 10);

    // Settings - not database rows, matched against a static PHP index (see
    // includes/settings_search_index.php), admin-only.
    require_once "../includes/settings_search_index.php";
    $settings_matches = searchSettingsIndex($_GET['query']);

    $q = nullable_htmlentities($_GET['query']);

    ?>

<div class="card card-dark">
    <div class="card-header mb-3">
        <h4 class="card-title text-center"><i class="fas fa-fw fa-search me-2"></i>Global Search</h4>
    </div>

    <div class="card-body rv-stack">

    <?php ob_start(); // result cards are buffered so a search with no hits can say so instead of rendering an empty card ?>
    <div class="row">
        <?php if ($sql_clients && mysqli_num_rows($sql_clients) > 0) { ?>

            <!-- Clients-->

            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-users me-2"></i>Departments</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Name</th>
                                <th>Phone</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_clients)) {
                                $client_id = intval($row['client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);
                                $location_phone_country_code = nullable_htmlentities($row['location_phone_country_code']);
                                $location_phone = nullable_htmlentities(formatPhoneNumber($row['location_phone'], $location_phone_country_code));
                                $client_website = nullable_htmlentities($row['client_website']);

                                ?>
                                <tr>
                                    <td><a href="client_overview.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a></td>
                                    <td><?php echo $location_phone; ?></td>
                                </tr>

                            <?php } ?>

                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_contacts && mysqli_num_rows($sql_contacts) > 0) { ?>

            <!-- Contacts-->

            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-users me-2"></i>Contacts</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Phone</th>
                                <th>Cell</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_contacts)) {
                                $contact_id = intval($row['contact_id']);
                                $contact_name = nullable_htmlentities($row['contact_name']);
                                $contact_title = nullable_htmlentities($row['contact_title']);
                                $contact_phone_country_code = nullable_htmlentities($row['contact_phone_country_code']);
                                $contact_phone = nullable_htmlentities(formatPhoneNumber($row['contact_phone'], $contact_phone_country_code));
                                $contact_extension = nullable_htmlentities($row['contact_extension']);
                                $contact_mobile_country_code = nullable_htmlentities($row['contact_mobile_country_code']);
                                $contact_mobile = nullable_htmlentities(formatPhoneNumber($row['contact_mobile'], $contact_mobile_country_code));
                                $contact_email = nullable_htmlentities($row['contact_email']);
                                $client_id = intval($row['client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);
                                $contact_department = nullable_htmlentities($row['contact_department']);

                                ?>
                                <tr>
                                    <td><a href="contact_details.php?client_id=<?php echo $client_id; ?>&contact_id=<?php echo $contact_id; ?>"><?php echo $contact_name; ?></a>
                                        <br><small class="text-secondary"><?php echo $contact_title; ?></small>
                                    </td>
                                    <td><?php echo $contact_email; ?></td>
                                    <td><?php echo "$contact_phone $contact_extension"; ?></td>
                                    <td><?php echo $contact_mobile; ?></td>
                                    <td><a href="client_overview.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a></td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_vendors && mysqli_num_rows($sql_vendors) > 0) { ?>

            <!-- Vendors -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-building me-2"></i>Vendors</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Name</th>
                                <th>Description</th>
                                <th>Phone</th>
                                <th>Roles</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            $gs_vendor_rows = [];
                            while ($row = mysqli_fetch_assoc($sql_vendors)) { $gs_vendor_rows[] = $row; }
                            $gs_vendor_roles = $gs_platform->vendorRoleSummary(array_map(static fn ($r) => (int) $r['vendor_id'], $gs_vendor_rows));
                            foreach ($gs_vendor_rows as $row) {
                                $vendor_roles_display = '';
                                foreach ($gs_vendor_roles[(int) $row['vendor_id']] ?? [] as $gs_role => $gs_n) {
                                    if ($gs_n > 0) { $vendor_roles_display .= '<span class="badge text-bg-light border me-1">' . nullable_htmlentities($gs_role) . ' ' . intval($gs_n) . '</span>'; }
                                }
                                $vendor_name = nullable_htmlentities($row['vendor_name']);
                                $vendor_description = nullable_htmlentities($row['vendor_description']);
                                $vendor_phone_country_code = nullable_htmlentities($row['vendor_phone_country_code']);
                                $vendor_phone = nullable_htmlentities(formatPhoneNumber($row['vendor_phone'], $vendor_phone_country_code));
                                $client_id = intval($row['client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);

                                ?>
                                <tr>
                                    <td><a href="vendors.php?q=<?php echo $q ?>"><?php echo $vendor_name; ?></a></td>
                                    <td><?php echo $vendor_description; ?></td>
                                    <td><?php echo $vendor_phone; ?></td>
                                    <td data-gs-vendor-roles="1"><?php echo $vendor_roles_display; ?></td>
                                    <td><a href="vendors.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a></td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_domains && mysqli_num_rows($sql_domains) > 0) { ?>

            <!-- Domains -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-globe me-2"></i>Domains</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Name</th>
                                <th>Expiry</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_domains)) {
                                $domain_name = nullable_htmlentities($row['domain_name']);
                                $domain_expiry = nullable_htmlentities($row['domain_expire']);
                                $domain_id = intval($row['domain_id']);
                                $client_id = intval($row['client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);

                                ?>
                                <tr>
                                    <td><a href="domains.php?client_id=<?php echo $client_id; ?>&domain_id=<?php echo $domain_id; ?>"><?php echo $domain_name; ?></a>
                                    <td><?php echo $domain_expiry; ?></td>
                                    <td><a href="client_overview.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a></td>
                                </tr>

                            <?php } ?>

                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_documents && mysqli_num_rows($sql_documents) > 0) { ?>

            <!-- Documents -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-file-alt me-2"></i>Documents</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Document</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_documents)) {
                                $document_id = intval($row['document_id']);
                                $document_name = nullable_htmlentities($row['document_name']);
                                $client_id = intval($row['document_client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);

                                ?>
                                <tr>
                                    <td><a href="document_details.php?client_id=<?php echo $client_id ?>&document_id=<?php echo $document_id; ?>"><?php echo $document_name; ?></a></td>
                                    <td>
                                        <a href="files.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a>
                                    </td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_files && mysqli_num_rows($sql_files) > 0) { ?>

            <!-- Files -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-paperclip me-2"></i>Files</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>File Name</th>
                                <th>Description</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_files)) {
                                $file_id = intval($row['file_id']);
                                $file_name = nullable_htmlentities($row['file_name']);
                                $file_reference_name = nullable_htmlentities($row['file_reference_name']);
                                $file_description = nullable_htmlentities($row['file_description']);
                                $folder_id = intval($row['folder_id']);
                                $folder_name = nullable_htmlentities($row['folder_name']);
                                $client_id = intval($row['file_client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);

                                ?>
                                <tr>
                                    <td><a href="../uploads/clients/<?php echo $client_id; ?>/<?php echo $file_reference_name; ?>" download="<?php echo $file_name; ?>"><?php echo "$folder_name/$file_name"; ?></a></td>
                                    <td><?php echo $file_description; ?></td>
                                    <td>
                                        <a href="files.php?client_id=<?php echo $client_id; ?>&folder_id=<?php echo $folder_id; ?>"><?php echo $client_name; ?></a>
                                    </td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_tickets && mysqli_num_rows($sql_tickets) > 0) { ?>

            <!-- Tickets -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-life-ring me-2"></i>Tickets</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Ticket ID</th>
                                <th>Description</th>
                                <th>Status</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_tickets)) {
                                $ticket_id = intval($row['ticket_id']);
                                $ticket_prefix = nullable_htmlentities($row['ticket_prefix']);
                                $ticket_number = intval($row['ticket_number']);
                                $ticket_subject = nullable_htmlentities($row['ticket_subject']);
                                $ticket_status_name = nullable_htmlentities($row['ticket_status_name']);
                                $client_name = nullable_htmlentities($row['client_name']);
                                $client_id = intval($row['ticket_client_id']);

                                ?>
                                <tr>
                                    <td><a href="ticket.php?client_id=<?= $client_id ?>&ticket_id=<?= $ticket_id ?>"><?= $ticket_prefix . $ticket_number ?></a></td>
                                    <td><?= $ticket_subject ?></td>
                                    <td><?= $ticket_status_name ?></td>
                                    <td><a href="tickets.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>


        <?php if ($sql_recurring_tickets && mysqli_num_rows($sql_recurring_tickets) > 0) { ?>

            <!-- Recurring Tickets -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-undo-alt me-2"></i>Recurring Tickets</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Subject</th>
                                <th>Frequency</th>
                                <th>Next</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_recurring_tickets)) {
                                $recurring_ticket_id = intval($row['recurring_ticket_id']);
                                $recurring_ticket_subject = nullable_htmlentities($row['recurring_ticket_subject']);
                                $recurring_ticket_frequency = nullable_htmlentities($row['recurring_ticket_frequency']);
                                $recurring_ticket_next_run = nullable_htmlentities($row['recurring_ticket_next_run']);
                                $client_name = nullable_htmlentities($row['client_name']);
                                $client_id = intval($row['client_id']);

                                ?>
                                <tr>
                                    <td><a href="recurring_tickets.php"><?php echo $recurring_ticket_subject; ?></a></td>
                                    <td><?php echo $recurring_ticket_frequency; ?></td>
                                    <td><?php echo $recurring_ticket_next_run; ?></td>
                                    <td><a href="recurring_tickets.php?client_id=<?php echo $client_id ?>"><?php echo $client_name; ?></a></td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>


        <?php if (lookupUserPermission('module_credential') && $sql_credentials && mysqli_num_rows($sql_credentials) > 0) { // Begin Credential Enforcement ?>

            <!-- Credentials -->
            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fas fa-fw fa-key me-2"></i>Credentials</h3>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Name</th>
                                <th>Description</th>
                                <th>Username</th>
                                <th>Password</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_credentials)) {
                                $credential_name = nullable_htmlentities($row['credential_name']);
                                $credential_description = nullable_htmlentities($row['credential_description']);
                                $credential_client_id = intval($row['credential_client_id']);
                                $credential_id = (int) $row['credential_id'];
                                $client_id = intval($row['client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);

                                ?>
                                <tr>
                                    <td><a href="credentials.php?client_id=<?php echo $credential_client_id ?>&q=<?php echo $q ?>"><?php echo $credential_name; ?></a></td>
                                    <td><?php echo $credential_description; ?></td>
                                    <td><?php echo credentialRevealControl($credential_id, 'username'); ?></td>
                                    <td><?php echo credentialRevealControl($credential_id, 'password'); ?></td>
                                    <td><a href="credentials.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a></td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_assets && mysqli_num_rows($sql_assets) > 0) { ?>

            <!-- Contacts-->

            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-desktop me-2"></i>Assets</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Asset</th>
                                <th>Type</th>
                                <th>Serial</th>
                                <th>Department</th>
                                <th>Assigned</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php

                            while ($row = mysqli_fetch_assoc($sql_assets)) {
                                $client_id = intval($row['asset_client_id']);
                                $client_name = nullable_htmlentities($row['client_name']);
                                $asset_id = intval($row['asset_id']);
                                $asset_type = nullable_htmlentities($row['asset_type']);
                                $asset_name = nullable_htmlentities($row['asset_name']);
                                $asset_description = nullable_htmlentities($row['asset_description']);
                                if (empty($asset_description)) {
                                    $asset_description_display = "-";
                                } else {
                                    $asset_description_display = $asset_description;
                                }
                                $asset_make = nullable_htmlentities($row['asset_make']);
                                $asset_model = nullable_htmlentities($row['asset_model']);
                                $asset_serial = nullable_htmlentities($row['asset_serial']);
                                if (empty($asset_serial)) {
                                    $asset_serial_display = "-";
                                } else {
                                    $asset_serial_display = $asset_serial;
                                }
                                $asset_uri = nullable_htmlentities($row['asset_uri']);
                                $asset_status = nullable_htmlentities($row['asset_status']);
                                $asset_created_at = nullable_htmlentities($row['asset_created_at']);
                                $asset_location_id = intval($row['asset_location_id']);
                                $asset_contact_id = intval($row['asset_contact_id']);
                                $device_icon = getAssetIcon($asset_type);

                                $contact_name = nullable_htmlentities($row['contact_name']);
                                $contact_id = nullable_htmlentities($row['contact_id']);
                                if (empty($contact_name)) {
                                    $contact_name_display = "-";
                                }else{
                                    $contact_name_display = "<a href='contact_details.php?client_id=$client_id&contact_id=$contact_id'>$contact_name</a>";
                                }
                                $contact_archived_at = nullable_htmlentities($row['contact_archived_at']);
                                if (empty($contact_archived_at)) {
                                    $contact_archived_display = "";
                                } else {
                                    $contact_archived_display = "Archived - ";
                                }

                                ?>
                                <tr>
                                    <td>
                                        <i class="fa fa-fw text-secondary fa-<?php echo $device_icon; ?> me-2"></i><a href="asset_details.php?client_id=<?php echo $client_id; ?>&asset_id=<?php echo $asset_id; ?>"><?php echo $asset_name; ?></a>
                                        <?php if(!empty($asset_uri)){ ?>
                                            <a href="<?php echo $asset_uri; ?>" target="_blank"><i class="fas fa-fw fa-external-link-alt ms-2"></i></a>
                                        <?php } ?>
                                    </td>
                                    <td><?php echo $asset_type; ?></td>
                                    <td><?php echo $asset_serial_display; ?></td>
                                    <td><a href="assets.php?client_id=<?php echo $client_id; ?>"><?php echo $client_name; ?></a></td>
                                    <td><?php echo $contact_name_display; ?></td>
                                </tr>

                            <?php } ?>


                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($sql_ticket_replies && mysqli_num_rows($sql_ticket_replies) > 0) { ?>

            <!-- Ticket Replies -->

            <div class="col-sm-6">

                <div class="card card-dark">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-reply me-2"></i>Ticket Replies</h6>
                    </div>
                    <div class="card-body gs-replies-body">

                    <?php
                    $last_ticket_id = null; // Track the last ticket ID processed

                    while ($row = mysqli_fetch_assoc($sql_ticket_replies)) {
                        $ticket_id = intval($row['ticket_id']);

                        // Only output the ticket header if we're at a new ticket
                        if ($ticket_id !== $last_ticket_id) {
                            if ($last_ticket_id !== null) {
                                // Close the previous ticket's card (except for the very first ticket)
                                echo '</div></div>';
                            }

                            $ticket_prefix = nullable_htmlentities($row['ticket_prefix']);
                            $ticket_number = intval($row['ticket_number']);
                            $ticket_subject = nullable_htmlentities($row['ticket_subject']);
                            $client_id = intval($row['ticket_client_id']);
                            $client_name = nullable_htmlentities($row['client_name']);

                            // Output the ticket header
                            ?>
                            <div class="card card-outline">
                                <div class="card-header">
                                    <h3 class="card-title">
                                        <?php echo "$client_name - $ticket_prefix$ticket_number - $ticket_subject"; ?>
                                    </h3>
                                    <div class="card-tools">
                                        <a href="ticket.php?client_id=<?= $client_id ?>&ticket_id=<?= $ticket_id ?>" target="_blank">Open <i class="fa fa-fw fa-external-link-alt"></i></a>
                                    </div>
                                </div>
                                <div class="card-body prettyContent">
                            <?php
                        }

                        $ticket_reply = $purifier->purify($row['ticket_reply']);

                        // Output the ticket reply
                        ?>
                        <div class="media">
                            <i class="fas fa-fw fa-reply me-3"></i>
                            <div class="media-body">
                                <?php echo $ticket_reply; ?>
                            </div>
                        </div>
                        <hr>
                        <?php

                        $last_ticket_id = $ticket_id; // Update the last ticket ID
                    }

                    if ($last_ticket_id !== null) {
                        // Close the last ticket's card
                        echo '</div></div>';
                    }
                    ?>

                    </div>

                </div>

            </div>
        </div>

        <?php } ?>

        <?php if ($sql_kb_articles && mysqli_num_rows($sql_kb_articles) > 0) { ?>

            <!-- Knowledge Base Articles -->

            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-book me-2"></i>Knowledge Base</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Title</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php
                            while ($row = mysqli_fetch_assoc($sql_kb_articles)) {
                                $kb_article_id = intval($row['kb_article_id']);
                                $kb_article_title = nullable_htmlentities($row['kb_article_title']);
                            ?>
                                <tr>
                                    <td><a href="kb_article.php?id=<?php echo $kb_article_id; ?>"><?php echo $kb_article_title; ?></a></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php
        $gs_h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $gs_sections = [
            ['Software', 'fa-cube', $gs_software, 'gs-software'],
            ['Networks', 'fa-network-wired', $gs_networks, 'gs-networks'],
            ['Services', 'fa-concierge-bell', $gs_services, 'gs-services'],
        ];
        foreach ($gs_sections as [$gs_title, $gs_icon, $gs_rows, $gs_id]) {
            if (!$gs_rows) { continue; } ?>

            <!-- <?php echo $gs_title; ?> -->
            <div class="col-sm-6" id="<?php echo $gs_id; ?>">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw <?php echo $gs_icon; ?> me-2"></i><?php echo $gs_title; ?></h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Name</th>
                                <th>Details</th>
                                <th>Department</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($gs_rows as $gs_row) { ?>
                                <tr>
                                    <td><a href="<?php echo $gs_h($gs_row['url']); ?>"><?php echo $gs_h($gs_row['name']); ?></a></td>
                                    <td><?php echo $gs_h($gs_row['detail']); ?></td>
                                    <td><?php echo $gs_h($gs_row['client_name']); ?></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if ($gs_linked) { ?>

            <!-- Linked records -->
            <div class="col-sm-6" id="gs-linked">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-project-diagram me-2"></i>Linked records</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Record</th>
                                <th>Linked to</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($gs_linked as $gs_row) { ?>
                                <tr>
                                    <td><i class="fas fa-fw <?php echo $gs_h($gs_row['icon']); ?> me-1 text-muted"></i><span class="text-muted small me-1"><?php echo $gs_h($gs_row['label']); ?></span><a href="<?php echo $gs_h($gs_row['url']); ?>"><?php echo $gs_h($gs_row['name']); ?></a></td>
                                    <td class="text-muted"><?php echo $gs_h($gs_row['relation']); ?> <?php echo $gs_h($gs_row['linked_to']); ?></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

        <?php if (!empty($settings_matches)) { ?>

            <!-- Settings -->

            <div class="col-sm-6">
                <div class="card card-dark mb-3">
                    <div class="card-header">
                        <h6 class="card-title"><i class="fas fa-fw fa-cog me-2"></i>Settings</h6>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive"><table class="table table-striped table-borderless">
                            <thead>
                            <tr>
                                <th>Section</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($settings_matches as $setting_match) { ?>
                                <tr>
                                    <td><a href="<?php echo htmlspecialchars($setting_match['url'], ENT_QUOTES); ?>"><?php echo nullable_htmlentities($setting_match['title']); ?></a></td>
                                </tr>
                            <?php } ?>
                            </tbody>
                        </table></div>
                    </div>
                </div>
            </div>

        <?php } ?>

    </div>
    <?php
    $gs_results_html = ob_get_clean();
    if (strpos($gs_results_html, 'card-title') === false) { ?>
        <div class="text-center text-secondary py-5">
            <i class="fas fa-fw fa-search fa-2x mb-3" aria-hidden="true"></i>
            <p class="mb-1"><strong>No results for &ldquo;<?php echo $q; ?>&rdquo;</strong></p>
            <p class="small mb-0">Check the spelling, try fewer or different words, or search by a ticket number, asset name or contact.</p>
        </div>
    <?php } else { echo $gs_results_html; ?>
    <style nonce="<?= htmlspecialchars($csp_nonce ?? '', ENT_QUOTES) ?>">
        /* Result cards pack into two balanced columns, so a long Ticket Replies list no longer leaves a blank hole beside short cards. */
        .gs-masonry { display: block !important; column-count: 2; column-gap: 1rem; margin: 0; }
        .gs-masonry > [class*="col-"] { width: 100%; max-width: none; padding: 0; break-inside: avoid; display: inline-block; }
        @media (max-width: 991px) { .gs-masonry { column-count: 1; } }
        .gs-jump a { text-decoration: none; }
        .gs-replies-body { max-height: 26rem; overflow-y: auto; }
        .gs-masonry td { overflow-wrap: normal !important; }
        .gs-jump .badge { font-weight: 600; }
    </style>
    <script nonce="<?= htmlspecialchars($csp_nonce ?? '', ENT_QUOTES) ?>">
    // "Jump to" chips: one per result group with its hit count, so a search that returns six kinds of things is navigable at a glance.
    (function () {
        var row = document.querySelector('.card-body > .row'); if (!row) { return; }
        row.classList.add('gs-masonry');
        var cols = row.querySelectorAll(':scope > [class*="col-"]'), bar = document.createElement('div');
        bar.className = 'gs-jump d-flex flex-wrap gap-2 mb-3'; bar.setAttribute('aria-label', 'Jump to a result group');
        cols.forEach(function (col, i) {
            var title = col.querySelector('.card-title'); if (!title) { return; }
            col.id = 'gs-group-' + i;
            var n = col.querySelectorAll('tbody tr').length || col.querySelectorAll('.card .card, .card-body > a, li').length;
            var a = document.createElement('a'); a.href = '#gs-group-' + i; a.className = 'btn btn-sm btn-outline-secondary';
            a.appendChild(document.createTextNode(title.textContent.trim() + ' '));
            if (n) { var b = document.createElement('span'); b.className = 'badge text-bg-secondary ms-1'; b.textContent = n; a.appendChild(b); }
            bar.appendChild(a);
        });
        if (bar.children.length > 1) { row.parentNode.insertBefore(bar, row); }
    })();
    </script>
    <?php } ?>

</div>

</div>

<?php

}

require_once "../includes/footer.php";

?>

<script src="../js/pretty_content.js"></script>
