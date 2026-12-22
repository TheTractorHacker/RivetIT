<?php
/*
 * "Last backup run" value of the Recovery status card (included by admin/backup_recovery_panel.php, an administrator page).
 * Needs $rec_last_run (BackupStatus::last), $rec_offsite_failure (OffsiteStatus::lastFailure) and $rec_ago.
 * A failed off-site copy is never shown as a plain green OK, and its raw error stays inside "Technical details".
 */

if (!isset($rec_ago) || !array_key_exists('rec_last_run', get_defined_vars())) { http_response_code(404); exit; }
?>
<?php if ($rec_last_run): ?>
    <?php if ($rec_last_run['run_ok'] && $rec_offsite_failure): ?>
        <span class="badge text-bg-warning">OK, off-site failed</span>
    <?php else: ?>
        <span class="badge text-bg-<?= $rec_last_run['run_ok'] ? 'success' : 'danger' ?>"><?= $rec_last_run['run_ok'] ? 'OK' : 'Failed' ?></span>
    <?php endif; ?>
    <?= nullable_htmlentities($rec_ago((int) $rec_last_run['age_seconds'])) ?>
    <?php $rec_offsite_text = (string) $rec_last_run['run_offsite_result']; ?>
    <small class="text-muted d-block"><?= nullable_htmlentities($rec_last_run['run_kind']) ?><?= $rec_last_run['run_size'] ? ', ' . round($rec_last_run['run_size'] / 1048576, 1) . ' MB' : '' ?><?= $rec_offsite_text !== '' && !str_starts_with($rec_offsite_text, 'failed') ? ', off-site: ' . nullable_htmlentities($rec_offsite_text) : '' ?></small>
    <?php if (!$rec_last_run['run_ok'] && $rec_last_run['run_error']): ?><small class="text-danger d-block"><?= nullable_htmlentities($rec_last_run['run_error']) ?></small><?php endif; ?>
<?php else: ?>
    <span class="text-muted">none recorded yet</span>
<?php endif; ?>
<?php if ($rec_offsite_failure): ?>
    <div class="alert alert-warning small fw-normal py-1 px-2 mt-1 mb-0" role="status">
        <?= $rec_last_run && $rec_last_run['run_ok'] ? 'Backup OK, last' : 'Last' ?> off-site copy failed on <?= nullable_htmlentities(substr($rec_offsite_failure['at'], 0, 16)) ?>: <?= nullable_htmlentities($rec_offsite_failure['reason']) ?>.
        <details class="mt-1">
            <summary>Technical details</summary>
            <div class="font-monospace text-break"><?= nullable_htmlentities($rec_offsite_failure['file']) ?><br><?= nullable_htmlentities($rec_offsite_failure['raw']) ?></div>
        </details>
    </div>
<?php endif; ?>
