<?php
/*
 * "What to do when the server is gone", shown inside the application from docs/RECOVER_A_LOST_SERVER.md, so it always matches
 * the installed version. Included by admin/recover_server.php (an administrator page); a direct request shows nothing.
 */

if (!function_exists('nullable_htmlentities')) { http_response_code(404); exit; }

$recover_text = @file_get_contents(dirname(__DIR__) . '/docs/RECOVER_A_LOST_SERVER.md');
?>
<div class="card mb-3">
    <div class="card-header py-2 d-flex align-items-center">
        <h3 class="card-title me-auto"><i class="fas fa-fw fa-life-ring me-2"></i>If this server is lost</h3>
        <a href="backup.php" class="btn btn-sm btn-outline-secondary ms-auto">Back to Backup</a>
    </div>
    <div class="card-body">
        <p class="text-muted small">Print this page or save a copy somewhere else: you will need it when this server is not there.</p>
        <?php if ($recover_text === false): ?>
            <div class="alert alert-warning mb-0">docs/RECOVER_A_LOST_SERVER.md is missing from this installation.</div>
        <?php else: ?>
            <pre class="mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere"><?= nullable_htmlentities($recover_text) ?></pre>
        <?php endif; ?>
    </div>
</div>
