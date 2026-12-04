<?php

require_once '../../../includes/modal_header.php';
require_once '../../../includes/rmm_asset_lifecycle.php';

// The confirm dialog of the asset page's Manage menu: ?id=<asset>&do=archive|restore|delete|retire|revoke. It only shows the question; the decision (permission,
// the user's departments, Core's rules) is made again by agent/post/rmm_asset_lifecycle.php when the form is posted.
enforceAssetPermission(1);

$asset_id = intval($_GET['id'] ?? 0);
$do = is_string($_GET['do'] ?? null) ? $_GET['do'] : '';
$st = in_array($do, RIVET_ASSET_LC_DO, true) ? rivetAssetLcLoad($mysqli, $asset_id) : null;
if ($st === null || !rivetAssetLcClientOk($mysqli, (int) $session_user_id, (bool) $session_is_admin, $st['asset']['asset_client_id'])) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['content' => '<div class="modal-body"><div class="alert alert-danger mb-0">Asset not found.</div></div>']);
    exit;
}
$asset_name = nullable_htmlentities($st['asset']['asset_name']);
$dev = $st['device'];
$host = $dev !== null ? nullable_htmlentities($dev['hostname']) : '';

$titles = ['archive' => ['fa-archive', 'Archive asset', 'Archive'], 'restore' => ['fa-box-open', 'Unarchive asset', 'Unarchive'], 'delete' => ['fa-trash', 'Move asset to the Trash', 'Move to Trash'],
    'trash_restore' => ['fa-trash-restore', 'Restore asset from the Trash', 'Restore'], 'purge' => ['fa-trash', 'Delete asset permanently', 'Delete permanently'],
    'retire' => ['fa-power-off', 'Retire device', 'Retire device'], 'revoke' => ['fa-ban', 'Revoke device', 'Revoke device']];
[$icon, $title, $button] = $titles[$do];
$danger = in_array($do, ['delete', 'purge', 'revoke'], true);
$days = ASSET_TRASH_DAYS;

ob_start();
?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fa fa-fw <?= $icon ?> me-2"></i><?= $title ?>: <strong><?= $asset_name ?></strong></h5>
    <button type="button" class="close text-white" data-bs-dismiss="modal"><span>&times;</span></button>
</div>
<form action="<?= RIVET_ASSET_LC_HANDLER ?>" method="post" autocomplete="off" id="assetLifecycleForm">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="asset_id" value="<?= $asset_id ?>">
    <input type="hidden" name="do" value="<?= $do ?>">
    <?php if (($_GET['from'] ?? '') === 'trash') { ?><input type="hidden" name="from" value="trash"><?php } ?>
    <div class="modal-body">
        <?php if ($do === 'archive') { ?>
            <p>The asset is hidden from the assets list and stays in the archive, with its history. You can unarchive it later.</p>
            <?php if ($dev !== null && !$dev['retired'] && !$dev['revoked']) { ?>
                <div class="alert alert-info mb-0">The computer agent on <strong><?= $host ?></strong> keeps working. If the asset is still archived after <?= $days ?> days it is <strong>retired</strong> automatically (its credential is revoked, queued jobs are cancelled and monitoring stops). Unarchiving before then cancels that. To cut it now, use <em>Retire device</em> in the Manage menu.</div>
            <?php } ?>
        <?php } elseif ($do === 'restore') { ?>
            <p>The asset returns to the assets list.</p>
            <?php if ($dev !== null && ($dev['retired'] || $dev['revoked'])) { ?>
                <div class="alert alert-info mb-0">Its computer agent (<strong><?= $host ?></strong>) stays <?= $dev['retired'] ? 'retired' : 'revoked' ?>. Unarchiving does not bring it back: the computer has to be enrolled again (re-enrol needed).</div>
            <?php } ?>
        <?php } elseif ($do === 'delete' || $do === 'purge') { ?>
            <?php if ($do === 'delete') { ?>
                <div class="alert alert-warning">The asset moves to the <strong>Trash</strong> and is hidden everywhere else. After <strong><?= $days ?> days</strong> it is deleted permanently, with its interfaces, links, notes and history (tickets that mention it stay). Until then you can restore it from the Trash.</div>
                <?php if ($dev !== null && !$dev['revoked'] && !$dev['retired']) { ?>
                    <p>The computer agent on <strong><?= $host ?></strong> keeps working while the asset is in the Trash and is <strong>revoked</strong> when it is deleted for good. Use <em>Revoke device</em> in the Manage menu to cut it now.</p>
                <?php } ?>
            <?php } else { ?>
                <div class="alert alert-danger"><strong>This permanently deletes the asset now and cannot be undone.</strong> Its interfaces, links, notes, history and linked records are removed; tickets that mention it stay.</div>
                <?php if ($dev !== null && !$dev['revoked'] && !$dev['retired']) { ?>
                    <div class="alert alert-warning">The computer agent on <strong><?= $host ?></strong> is <strong>revoked first</strong>, so it can no longer reach this server. If it cannot be revoked, the asset is not deleted.</div>
                <?php } elseif ($dev !== null) { ?>
                    <p class="text-muted">Its computer agent (<?= $host ?>) is already <?= $dev['retired'] ? 'retired' : 'revoked' ?>.</p>
                <?php } ?>
            <?php } ?>
            <div class="mb-0">
                <label class="form-label" for="lcConfirmName">Type the asset name to confirm: <strong><?= $asset_name ?></strong></label>
                <input type="text" class="form-control" id="lcConfirmName" name="confirm_name" required autocomplete="off" placeholder="<?= $asset_name ?>">
            </div>
        <?php } elseif ($do === 'trash_restore') { ?>
            <p>The asset returns to the assets list as an active asset (it is not archived any more).</p>
            <?php if ($dev !== null && ($dev['retired'] || $dev['revoked'])) { ?>
                <div class="alert alert-info mb-0">Its computer agent (<strong><?= $host ?></strong>) was <?= $dev['retired'] ? 'retired' : 'revoked' ?> meanwhile and stays that way. Restoring does not bring it back: the computer has to be enrolled again (re-enrol needed).</div>
            <?php } ?>
        <?php } elseif ($do === 'retire') { ?>
            <p>Use this for a decommissioned computer you want to keep the asset record of. The credential of <strong><?= $host ?></strong> is revoked, queued jobs are cancelled and monitoring stops. The asset is kept.</p>
        <?php } else { ?>
            <div class="alert alert-danger">For a lost or compromised computer. <strong><?= $host ?></strong> can no longer check in or fetch jobs. Queued jobs are cancelled.</div>
            <div class="mb-0">
                <label class="form-label" for="lcReason">Reason</label>
                <input type="text" class="form-control" id="lcReason" name="reason" required maxlength="100" placeholder="e.g. laptop lost">
            </div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <button type="submit" class="btn btn-<?= $danger ? 'danger' : 'primary' ?> text-bold"><i class="fas fa-check me-2"></i><?= $button ?></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fa fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
