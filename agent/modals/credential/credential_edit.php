<?php

require_once '../../../includes/modal_header.php';
require_once '../../../includes/credential_reveal_markup.php';

enforceUserPermission('module_credential', 2);

$credential_id = intval($_GET['id']);

// IT-DS-20: the same step-up and reveal cap as agent/credential_reveal.php, before anything is decrypted
require_once '../../../includes/vault_page_gate.php';
$vault_gate = vaultPageGateForSession($mysqli);
if ($vault_gate !== null) {
    echo json_encode(['content' => vaultPageGateModalHtml($vault_gate)]);
    exit;
}


$sql = mysqli_query($mysqli, "SELECT * FROM credentials WHERE credential_id = $credential_id LIMIT 1");

$row = mysqli_fetch_assoc($sql);
$client_id = intval($row['credential_client_id']);
$credential_type = in_array($row['credential_type'] ?? '', ['Login', 'API Key'], true) ? $row['credential_type'] : 'Login';
$credential_name = nullable_htmlentities($row['credential_name']);
$credential_description = nullable_htmlentities($row['credential_description']);
$credential_uri = nullable_htmlentities($row['credential_uri']);
$credential_uri_2 = nullable_htmlentities($row['credential_uri_2']);
$credential_uri_link = sanitize_url($row['credential_uri']);
$credential_uri_2_link = sanitize_url($row['credential_uri_2']);
// IT-DS-20: no secret is decrypted into this form. The username, password and OTP seed inputs start empty and a blank input keeps the stored
// value (keep_* flags, cleared client-side as soon as the field is typed in); the current username / password can be revealed on demand
// through agent/credential_reveal.php (step-up, reveal cap and audit apply there).
$credential_has_otp = trim((string) ($row['credential_otp_secret'] ?? '')) !== '';
$credential_note = nullable_htmlentities($row['credential_note']);
$credential_created_at = nullable_htmlentities($row['credential_created_at']);
$credential_archived_at = nullable_htmlentities($row['credential_archived_at']);
$credential_favorite = intval($row['credential_favorite']);
$credential_contact_id = intval($row['credential_contact_id']);
$credential_asset_id = intval($row['credential_asset_id']);
$credential_rotation_due_at = nullable_htmlentities($row['credential_rotation_due_at']);

// Tags
$credential_tag_id_array = array();
$sql_credential_tags = mysqli_query($mysqli, "SELECT tag_id FROM credential_tags WHERE credential_id = $credential_id");
while ($row = mysqli_fetch_assoc($sql_credential_tags)) {
    $credential_tag_id = intval($row['tag_id']);
    $credential_tag_id_array[] = $credential_tag_id;
}

enforceClientAccess();

// Generate the HTML form content using output buffering.
ob_start();
?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class='fas fa-fw fa-key me-2'></i>Editing credential: <strong><?php echo $credential_name; ?></strong></h5>
    <button type="button" class="close text-white" data-bs-dismiss="modal">
        <span>&times;</span>
    </button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="credential_id" value="<?php echo $credential_id; ?>">
    <div class="modal-body">

        <ul class="nav nav-pills nav-justified mb-3">
            <li class="nav-item">
                <a class="nav-link active" data-bs-toggle="pill" href="#pills-credential-details<?php echo $credential_id; ?>">Details</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-credential-relation<?php echo $credential_id; ?>">Relation</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-credential-notes<?php echo $credential_id; ?>">Notes</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-bs-toggle="pill" href="#pills-credential-history<?php echo $credential_id; ?>">History</a>
            </li>
        </ul>

        <hr>

        <div class="tab-content" <?php if (lookupUserPermission('module_credential') <= 1) { echo 'inert'; } ?>>

            <div class="tab-pane fade show active" id="pills-credential-details<?php echo $credential_id; ?>">

                <div class="form-group">
                    <label>Type</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-list"></i></span>
                        </div>
                        <select class="form-control select2 js-credential-type" name="type">
                            <option value="Login" <?php if ($credential_type === 'Login') { echo 'selected'; } ?>>Login</option>
                            <option value="API Key" <?php if ($credential_type === 'API Key') { echo 'selected'; } ?>>API Key</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Name <strong class="text-danger">*</strong> / <span class="text-secondary">Important?</span></label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-key"></i></span>
                        </div>
                        <input type="text" class="form-control" name="name" placeholder="Name of Credential" maxlength="200" value="<?php echo $credential_name; ?>" required>
                        <div class="input-group-append">
                            <div class="input-group-text">
                                <label class="star-toggle mb-0" title="Favorite">
                                    <input type="checkbox"
                                            name="favorite"
                                            value="1"
                                            <?php if($credential_favorite) { echo 'checked'; } ?>>
                                    <i class="far fa-star"></i>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Description</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-align-left"></i></span>
                        </div>
                        <input type="text" class="form-control" name="description" placeholder="Description" value="<?php echo $credential_description; ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label class="js-credential-username-label">Username / ID</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                        </div>
                        <input type="hidden" name="keep_username" value="1">
                        <input type="text" class="form-control" name="username" placeholder="Unchanged (type to replace)" maxlength="350" autocomplete="off" data-credx-keep="username">
                    </div>
                    <div class="small mt-1">Current: <?= credentialRevealControl($credential_id, 'username') ?></div>
                </div>

                <div class="form-group">
                    <label class="js-credential-password-label">Password / Key</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-lock"></i></span>
                        </div>
                        <input type="hidden" name="keep_password" value="1">
                        <input type="password" class="form-control" data-toggle="password" name="password" placeholder="Unchanged (type to replace)" maxlength="350" autocomplete="new-password" data-credx-keep="password">
                        <div class="input-group-append">
                            <span class="input-group-text"><i class="fa fa-fw fa-eye"></i></span>
                        </div>
                    </div>
                    <div class="small mt-1">Current: <?= credentialRevealControl($credential_id, 'password') ?></div>
                </div>

                <div class="form-group">
                    <label>Rotation Due</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-history"></i></span>
                        </div>
                        <input type="date" class="form-control" name="rotation_due_at" max="2999-12-31" value="<?php echo $credential_rotation_due_at; ?>">
                    </div>
                </div>

                <div class="form-group js-credential-otp-group">
                    <label>OTP</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-key"></i></span>
                        </div>
                        <input type="hidden" name="keep_otp_secret" value="1">
                        <input type="password" class="form-control" data-toggle="password" name="otp_secret" maxlength="200" placeholder="<?php echo $credential_has_otp ? 'Unchanged (type to replace)' : 'Insert secret key'; ?>" autocomplete="off" data-credx-keep="otp_secret">
                        <div class="input-group-append">
                            <span class="input-group-text"><i class="fa fa-fw fa-eye"></i></span>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="js-credential-uri-label">URI</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-link"></i></span>
                        </div>
                        <input type="text" class="form-control" name="uri" placeholder="ex. http://192.168.1.1" maxlength="500" value="<?php echo $credential_uri; ?>">
                        <div class="input-group-append">

                            <a href="<?php echo $credential_uri_link; ?>" target="_blank" class="input-group-text"><i class="fa fa-fw fa-link"></i></a>
                        </div>
                        <div class="input-group-append">
                            <button class="input-group-text clipboardjs" type="button" data-clipboard-text="<?php echo $credential_uri; ?>"><i class="fa fa-fw fa-copy"></i></button>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="js-credential-uri2-label">URI 2</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-link"></i></span>
                        </div>
                        <input type="text" class="form-control" name="uri_2" placeholder="ex. https://server.company.com:5001" maxlength="500" value="<?php echo $credential_uri_2; ?>">
                        <div class="input-group-append">
                            <a href="<?php echo $credential_uri_2_link; ?>" target="_blank" class="input-group-text"><i class="fa fa-fw fa-link"></i></a>
                        </div>
                        <div class="input-group-append">
                            <button class="input-group-text clipboardjs" type="button" data-clipboard-text="<?php echo $credential_uri_2; ?>"><i class="fa fa-fw fa-copy"></i></button>
                        </div>
                    </div>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-credential-relation<?php echo $credential_id; ?>">

                <div class="form-group">
                    <label>Contact</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                        </div>
                        <select class="form-control select2" name="contact">
                            <option value="">Select Contact</option>
                            <?php

                            $sql_contacts = mysqli_query($mysqli, "SELECT contact_id, contact_name FROM contacts WHERE contact_client_id = $client_id ORDER BY contact_name ASC");
                            while ($row = mysqli_fetch_assoc($sql_contacts)) {
                                $contact_id_select = intval($row['contact_id']);
                                $contact_name_select = nullable_htmlentities($row['contact_name']);
                                ?>
                                <option <?php if ($credential_contact_id == $contact_id_select) { echo "selected"; } ?> value="<?php echo $contact_id_select; ?>"><?php echo $contact_name_select; ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Asset</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-tag"></i></span>
                        </div>
                        <select class="form-control select2" name="asset">
                            <option value="0">- Select Asset -</option>
                            <?php

                            $sql_assets = mysqli_query($mysqli, "SELECT asset_id, asset_name, location_name  FROM assets LEFT JOIN locations on asset_location_id = location_id WHERE asset_client_id = $client_id AND asset_archived_at IS NULL ORDER BY asset_name ASC");
                            while ($row = mysqli_fetch_assoc($sql_assets)) {
                                $asset_id_select = intval($row['asset_id']);
                                $asset_name_select = nullable_htmlentities($row['asset_name']);
                                $asset_location_select = nullable_htmlentities($row['location_name']);

                                $asset_select_display_string = $asset_name_select;
                                if (!empty($asset_location_select)) {
                                    $asset_select_display_string = "$asset_name_select ($asset_location_select)";
                                }

                                ?>
                                <option <?php if ($credential_asset_id == $asset_id_select) { echo "selected"; } ?> value="<?php echo $asset_id_select; ?>"><?php echo $asset_select_display_string; ?></option>

                            <?php } ?>
                        </select>
                    </div>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-credential-notes<?php echo $credential_id; ?>">

                <div class="form-group">
                    <textarea class="form-control" rows="12" placeholder="Enter some notes" name="note"><?php echo $credential_note; ?></textarea>
                </div>

                <div class="form-group">
                    <label>Tags</label>
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa fa-fw fa-tags"></i></span>
                        </div>
                        <select class="form-control select2" name="tags[]" data-placeholder="Add some tags" multiple>
                            <?php

                            $sql_tags_select = mysqli_query($mysqli, "SELECT tag_id, tag_name FROM tags WHERE tag_type = 4 ORDER BY tag_name ASC");
                            while ($row = mysqli_fetch_assoc($sql_tags_select)) {
                                $tag_id_select = intval($row['tag_id']);
                                $tag_name_select = nullable_htmlentities($row['tag_name']);
                                ?>
                                <option value="<?php echo $tag_id_select; ?>" <?php if (in_array($tag_id_select, $credential_tag_id_array)) { echo "selected"; } ?>><?php echo $tag_name_select; ?></option>
                            <?php } ?>

                        </select>
                        <div class="input-group-append">
                            <button class="btn btn-secondary ajax-modal" type="button"
                                data-modal-url="../admin/modals/tag/tag_add.php?type=4">
                                <i class="fas fa-plus"></i>
                            </button>
                        </div>
                    </div>
                </div>

            </div>

            <div class="tab-pane fade" id="pills-credential-history<?php echo $credential_id; ?>">
                <?php
                $sql_history = mysqli_query($mysqli, "SELECT * FROM credential_history WHERE history_credential_id = $credential_id ORDER BY history_created_at DESC LIMIT 100");
                if (mysqli_num_rows($sql_history) == 0) { ?>
                    <p class="text-muted text-center mt-3"><i class="fas fa-history me-2"></i>No changes recorded yet.</p>
                <?php } else { ?>
                <table class="table table-sm table-borderless mt-2">
                    <thead class="text-secondary">
                        <tr><th>When</th><th>By</th><th>Field</th><th>Old</th><th>New</th></tr>
                    </thead>
                    <tbody>
                    <?php while ($hr = mysqli_fetch_assoc($sql_history)) {
                        $h_field = nullable_htmlentities($hr['history_field']);
                        $h_old   = $hr['history_old_value'] !== null ? nullable_htmlentities($hr['history_old_value']) : '<em class="text-muted">—</em>';
                        $h_new   = $hr['history_new_value'] !== null ? nullable_htmlentities($hr['history_new_value']) : '<em class="text-muted">—</em>';
                        $h_by    = nullable_htmlentities($hr['history_user_name']);
                        $h_when  = timeAgo($hr['history_created_at']);
                        if ($h_field === 'Password') {
                            $h_old = '<em class="text-muted">hidden</em>';
                            $h_new = '<em class="text-muted">hidden</em>';
                        }
                    ?>
                        <tr>
                            <td class="text-nowrap text-secondary" title="<?= nullable_htmlentities($hr['history_created_at']) ?>"><?= $h_when ?></td>
                            <td class="text-nowrap"><?= $h_by ?></td>
                            <td><strong><?= $h_field ?></strong></td>
                            <td class="text-danger" style="max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= strip_tags($h_old) ?>"><?= $h_old ?></td>
                            <td class="text-success" style="max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= strip_tags($h_new) ?>"><?= $h_new ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
                <?php } ?>
            </div>

        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_credential" class="btn btn-primary text-bold"><i class="fa fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
    </div>
</form>

<script src="/agent/js/credential_type_toggle.js"></script>

<script src="/agent/js/modal_form_ux.js"></script>

<?php
require_once '../../../includes/modal_footer.php';
