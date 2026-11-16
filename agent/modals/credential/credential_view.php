<?php

require_once '../../../includes/modal_header.php';
require_once '../../../includes/credential_reveal_markup.php';

enforceUserPermission('module_credential');

$credential_id = intval($_GET['id']);

$sql = mysqli_query($mysqli, "SELECT * FROM credentials WHERE credential_id = $credential_id LIMIT 1");
$row = mysqli_fetch_assoc($sql);
$client_id               = intval($row['credential_client_id']);
$credential_type         = in_array($row['credential_type'] ?? '', ['Login', 'API Key'], true) ? $row['credential_type'] : 'Login';
$is_api_key              = ($credential_type === 'API Key');
$credential_name         = nullable_htmlentities($row['credential_name']);
$credential_description  = nullable_htmlentities($row['credential_description']);
$credential_uri          = nullable_htmlentities($row['credential_uri']);
$credential_uri_2        = nullable_htmlentities($row['credential_uri_2']);
$credential_uri_link     = sanitize_url($row['credential_uri']);
$credential_uri_2_link   = sanitize_url($row['credential_uri_2']);
// IT-DS-20: no secret is decrypted into this page. Username and password are masked placeholders fetched on demand from
// agent/credential_reveal.php (step-up, reveal cap and audit apply there); only whether an OTP seed exists is read here.
$credential_has_otp      = trim((string) ($row['credential_otp_secret'] ?? '')) !== '';
$credential_note         = nullable_htmlentities($row['credential_note']);
$credential_created_at   = nullable_htmlentities($row['credential_created_at']);

if (!$credential_has_otp) {
    $otp_display = '<span class="text-muted">—</span>';
} else {
    $otp_display = "<span class='otp-reveal-trigger' data-credential-id='$credential_id'><span id='otp_$credential_id'><button type='button' class='btn btn-sm btn-outline-secondary totp-show' data-totp-show='$credential_id' title='Show the one-time code'><i class='fas fa-shield-alt me-1' aria-hidden='true'></i>Show code</button></span></span>";
}

enforceClientAccess();

ob_start();
?>

<div class="modal-header bg-dark text-white">
    <div class="d-flex align-items-center flex-grow-1">
        <i class="fas fa-fw fa-key fa-2x me-3"></i>
        <div>
            <h5 class="modal-title mb-0">
                <?= $credential_name ?>
                <?php if ($is_api_key) { ?>
                    <span class="badge bg-info text-dark ms-1">API Key</span>
                <?php } ?>
            </h5>
            <?php if ($credential_description) { ?>
                <small class="text-muted"><?= $credential_description ?></small>
            <?php } ?>
        </div>
    </div>
    <button type="button" class="close text-white ms-auto" data-bs-dismiss="modal"><span>&times;</span></button>
</div>

<div class="modal-body">

    <table class="table table-sm table-borderless mb-0">
        <tbody>

            <tr>
                <td class="text-muted" style="width:130px;white-space:nowrap;"><i class="fas fa-fw fa-user me-1"></i><?= $is_api_key ? 'Key ID' : 'Username' ?></td>
                <td>
                    <?= credentialRevealControl($credential_id, 'username') ?>
                </td>
            </tr>

            <tr>
                <td class="text-muted"><i class="fas fa-fw fa-lock me-1"></i><?= $is_api_key ? 'API Key' : 'Password' ?></td>
                <td>
                    <?= credentialRevealControl($credential_id, 'password') ?>
                </td>
            </tr>

            <?php if (!$is_api_key) { ?>
            <tr>
                <td class="text-muted"><i class="fas fa-fw fa-shield-alt me-1"></i>TOTP</td>
                <td><?= $otp_display ?></td>
            </tr>
            <?php } ?>

            <tr>
                <td class="text-muted"><i class="fas fa-fw fa-link me-1"></i><?= $is_api_key ? 'Base URL' : 'URI' ?></td>
                <td>
                    <?php if ($credential_uri) { ?>
                        <span class="cred-cell">
                            <a class="cred-text" href="<?= $credential_uri_link ?>" target="_blank" rel="noopener noreferrer"><?= $credential_uri ?></a>
                            <button class="btn btn-sm cred-btn clipboardjs" type="button" title="Copy URI" data-clipboard-text="<?= $credential_uri ?>"><i class="far fa-copy"></i></button>
                        </span>
                    <?php } else { ?>
                        <span class="text-muted">—</span>
                    <?php } ?>
                </td>
            </tr>

            <?php if ($credential_uri_2) { ?>
            <tr>
                <td class="text-muted"><i class="fas fa-fw fa-link me-1"></i><?= $is_api_key ? 'Docs / Console URL' : 'URI 2' ?></td>
                <td>
                    <span class="cred-cell">
                        <a class="cred-text" href="<?= $credential_uri_2_link ?>" target="_blank" rel="noopener noreferrer"><?= $credential_uri_2 ?></a>
                        <button class="btn btn-sm cred-btn clipboardjs" type="button" title="Copy URI 2" data-clipboard-text="<?= $credential_uri_2 ?>"><i class="far fa-copy"></i></button>
                    </span>
                </td>
            </tr>
            <?php } ?>

            <?php if ($credential_note) { ?>
            <tr>
                <td class="text-muted align-top"><i class="fas fa-fw fa-sticky-note me-1"></i>Notes</td>
                <td style="white-space:pre-wrap;"><?= $credential_note ?></td>
            </tr>
            <?php } ?>

            <tr>
                <td class="text-muted"><i class="fas fa-fw fa-calendar-alt me-1"></i>Created</td>
                <td class="text-muted"><?= $credential_created_at ?></td>
            </tr>

        </tbody>
    </table>

    <?php
    $sql_history = mysqli_query($mysqli, "SELECT * FROM credential_history WHERE history_credential_id = $credential_id ORDER BY history_created_at DESC LIMIT 5");
    if (mysqli_num_rows($sql_history) > 0) {
    ?>
    <hr>
    <h6 class="text-muted"><i class="fas fa-fw fa-history me-1"></i>Recent History</h6>
    <table class="table table-sm table-borderless mb-0">
        <tbody>
        <?php while ($hr = mysqli_fetch_assoc($sql_history)) {
            $h_field = nullable_htmlentities($hr['history_field']);
            $h_by    = nullable_htmlentities($hr['history_user_name']);
            $h_when  = timeAgo($hr['history_created_at']);
        ?>
            <tr>
                <td class="text-muted text-nowrap" title="<?= nullable_htmlentities($hr['history_created_at']) ?>"><?= $h_when ?></td>
                <td><strong><?= $h_field ?></strong> changed</td>
                <td class="text-muted text-nowrap"><?= $h_by ?></td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
    <?php } ?>

</div>

<div class="modal-footer">
    <?php if (lookupUserPermission('module_credential') >= 2) { ?>
    <a href="#" class="btn btn-outline-secondary ajax-modal"
        data-modal-url="modals/credential/credential_edit.php?id=<?= $credential_id ?>">
        <i class="fas fa-edit me-1"></i>Edit
    </a>
    <?php } ?>
    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="fas fa-times me-1"></i>Close</button>
</div>

<script src="js/credential_show_otp_via_id.js"></script>

<?php
require_once '../../../includes/modal_footer.php';
