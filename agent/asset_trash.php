<?php

/*
 * Asset Trash: the assets that were deleted, for ASSET_TRASH_DAYS days before the daily job (cron/asset_trash.php) revokes their computer agent and deletes them
 * for good. Restore, Delete permanently (typed name; the device is revoked first), and the same two for a selection. Only for people who may delete assets
 * (the same rule as the permanent delete), and only the assets of the user's departments. Every decision is in includes/rmm_asset_lifecycle.php.
 */

require_once "includes/inc_all.php";
require_once dirname(__DIR__) . '/includes/asset_trash.php';

enforceAssetPermission(3);

$trash_now = rivetAssetTrashNow($mysqli);
$trash_rows = rivetAssetTrashList($mysqli, (int) $session_user_id, (bool) $session_is_admin, $trash_now);
$trash_days = ASSET_TRASH_DAYS;
$trash_rmm_on = false;
try {
    $trash_rmm_on = rivetRmmEnabled($mysqli);
} catch (\Throwable $e) {
    $trash_rmm_on = false;
}
$trash_pill = static function (?string $state, ?string $hostname): string {
    if ($hostname === null || $hostname === '') {
        return '<span class="text-muted">No agent</span>';
    }
    return ['retired' => '<span class="badge text-bg-secondary">Retired</span>', 'revoked' => '<span class="badge text-bg-danger">Revoked</span>'][(string) $state]
        ?? '<span class="badge text-bg-success">Working</span>';
};
?>
<div class="card card-dark" id="assetTrash">
    <div class="card-header py-2 d-flex flex-wrap align-items-center" style="gap:8px">
        <h3 class="card-title mt-2 me-auto"><i class="fas fa-fw fa-trash me-2"></i>Asset Trash</h3>
        <a href="/agent/assets.php" class="btn btn-outline-secondary btn-sm bg-white"><i class="fas fa-arrow-left me-1"></i>Assets</a>
    </div>
    <div class="card-body">
        <p class="text-muted mb-3">Deleted assets stay here for <strong><?= $trash_days ?> days</strong>. After that the computer agent (if any) is revoked and the asset is deleted permanently, with its interfaces, links, notes and history. <strong>Restore</strong> puts an asset back as an active asset; it never brings a revoked or retired agent back (the computer must be enrolled again).</p>

        <?php if (!$trash_rows) { ?>
            <div class="text-center text-muted py-5" data-trash-empty><i class="fas fa-trash fa-2x mb-2"></i><div>The Trash is empty.</div></div>
        <?php } else { ?>
        <form id="trashBulk" action="/agent/post/asset_trash.php" method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
            <div class="d-flex flex-wrap align-items-center mb-2" style="gap:8px" id="trashBulkBar">
                <span class="text-muted small" id="trashSelCount">0 selected</span>
                <button type="submit" name="do" value="restore" class="btn btn-sm btn-outline-primary" id="trashBulkRestore" disabled><i class="fas fa-trash-restore me-1"></i>Restore selected</button>
                <input type="text" class="form-control form-control-sm" style="width:12rem" name="confirm_word" id="trashConfirmWord" placeholder="type DELETE to enable" aria-label="Type DELETE to confirm deleting the selected assets permanently">
                <button type="submit" name="do" value="purge" class="btn btn-sm btn-danger" id="trashBulkPurge" disabled><i class="fas fa-trash me-1"></i>Delete selected permanently</button>
            </div>
            <div class="table-responsive">
                <table class="table border table-hover align-middle" id="trashTable">
                    <thead class="thead-light text-nowrap">
                    <tr>
                        <td class="bg-light" style="width:2rem"><input class="form-check-input" type="checkbox" id="trashSelectAll" aria-label="Select all"></td>
                        <th>Name</th><th>Type</th><th>Department</th><th>Deleted by</th><th>Deleted at</th><th>Days left</th><th>Agent</th><th>Status</th><th class="text-center d-none d-md-table-cell">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($trash_rows as $r) {
                        $id = (int) $r['asset_id'];
                        $nm = nullable_htmlentities($r['asset_name']);
                        $wait = (string) ($r['asset_lc_wait'] ?? '');
                        ?>
                    <tr data-asset-id="<?= $id ?>">
                        <td><input class="form-check-input trash-select" type="checkbox" name="asset_ids[]" value="<?= $id ?>" aria-label="Select <?= $nm ?>"></td>
                        <td class="text-bold" style="min-width:8rem"><?= $nm ?>
                            <div class="d-md-none mt-2 text-nowrap"><a class="btn btn-sm btn-outline-primary ajax-modal" href="#" data-trash-act="trash_restore" data-modal-url="modals/asset/asset_lifecycle.php?id=<?= $id ?>&amp;do=trash_restore&amp;from=trash" title="Restore"><i class="fas fa-trash-restore"></i><span class="d-none d-md-inline ms-1">Restore</span></a>                             <a class="btn btn-sm btn-outline-danger ajax-modal" href="#" data-trash-act="purge" data-modal-url="modals/asset/asset_lifecycle.php?id=<?= $id ?>&amp;do=purge&amp;from=trash" title="Delete permanently"><i class="fas fa-trash"></i><span class="d-none d-md-inline ms-1">Delete</span></a></div></td>
                        <td class="text-nowrap"><?= nullable_htmlentities($r['asset_type']) ?></td>
                        <td><?= (int) $r['asset_client_id'] > 0 ? nullable_htmlentities((string) $r['client_name']) : '<span class="text-muted">None</span>' ?></td>
                        <td><?= nullable_htmlentities((string) $r['trashed_by']) ?: '<span class="text-muted">Unknown</span>' ?></td>
                        <td class="text-nowrap"><?= nullable_htmlentities((string) $r['asset_trashed_at']) ?></td>
                        <td class="text-nowrap" data-days-left="<?= (int) $r['days_left'] ?>"><?= (int) $r['days_left'] === 0 ? '<span class="text-danger">due now</span>' : (int) $r['days_left'] . ' ' . ((int) $r['days_left'] === 1 ? 'day' : 'days') ?></td>
                        <td><?= $trash_pill($r['device_state'] ?? null, $r['hostname'] ?? null) ?></td>
                        <td data-trash-status style="min-width:13rem"><?php if ($wait !== '') { ?><span class="badge text-bg-warning text-wrap text-start" style="white-space:normal;max-width:18rem" title="Tried <?= nullable_htmlentities((string) $r['asset_lc_wait_at']) ?>. It is tried again tomorrow.">waiting: <?= nullable_htmlentities($wait) ?></span><?php } elseif ((int) $r['days_left'] === 0) { ?><span class="text-muted small">due, next daily run</span><?php } else { ?><span class="text-muted">&mdash;</span><?php } ?></td>
                        <td class="text-center text-nowrap d-none d-md-table-cell">
                            <a class="btn btn-sm btn-outline-primary ajax-modal" href="#" data-trash-act="trash_restore" data-modal-url="modals/asset/asset_lifecycle.php?id=<?= $id ?>&amp;do=trash_restore&amp;from=trash" title="Restore"><i class="fas fa-trash-restore"></i><span class="d-none d-md-inline ms-1">Restore</span></a>
                            <a class="btn btn-sm btn-outline-danger ajax-modal" href="#" data-trash-act="purge" data-modal-url="modals/asset/asset_lifecycle.php?id=<?= $id ?>&amp;do=purge&amp;from=trash" title="Delete permanently"><i class="fas fa-trash"></i><span class="d-none d-md-inline ms-1">Delete</span></a>
                        </td>
                    </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </form>
        <?php } ?>
        <?php if (!$trash_rmm_on && array_filter($trash_rows, static fn ($r) => ($r['device_state'] ?? '') === 'live')) { ?>
            <div class="alert alert-warning mt-3 mb-0">Remote management is turned off. Assets with a working computer agent cannot be deleted until it is turned on again, because the agent has to be revoked first.</div>
        <?php } ?>
    </div>
</div>
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
(function () {
    var form = document.getElementById('trashBulk');
    if (!form) { return; }
    var boxes = function () { return Array.prototype.slice.call(form.querySelectorAll('.trash-select')); };
    var word = document.getElementById('trashConfirmWord');
    var sync = function () {
        var n = boxes().filter(function (b) { return b.checked; }).length;
        document.getElementById('trashSelCount').textContent = n + ' selected';
        document.getElementById('trashBulkRestore').disabled = n === 0;
        document.getElementById('trashBulkPurge').disabled = n === 0 || word.value.trim() !== 'DELETE';
    };
    form.addEventListener('change', function (e) { if (e.target.id === 'trashSelectAll') { boxes().forEach(function (b) { b.checked = e.target.checked; }); } sync(); });
    word.addEventListener('input', sync);
    sync();
})();
</script>
<?php
require_once "../includes/footer.php";
