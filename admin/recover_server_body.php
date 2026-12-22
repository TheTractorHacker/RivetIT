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
            <?php /* The plain text is what shows without JavaScript; js/recover_server.js turns it into headings, tables and commands with copy buttons. */ ?>
            <pre id="recover-source" class="mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere"><?= nullable_htmlentities($recover_text) ?></pre>
            <div id="recover-page" class="recover-page"></div>
            <style nonce="<?= htmlspecialchars($csp_nonce ?? '', ENT_QUOTES) ?>">
                .recover-page { max-width: 60rem; }
                .recover-page h1 { font-size: 1.5rem; } .recover-page h2 { font-size: 1.2rem; margin-top: 1.75rem; } .recover-page h1:first-child { margin-top: 0; }
                .recover-page .recover-cmd { position: relative; margin-bottom: 1rem; }
                .recover-page pre { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; padding: .75rem 5rem .75rem .9rem; }
                .recover-page .recover-copy { position: absolute; top: .4rem; right: .4rem; }
                .recover-page .table-responsive { margin-bottom: 1rem; }
                .recover-page td, .recover-page th, .recover-page td code { white-space: normal !important; overflow-wrap: anywhere !important; word-break: break-word; }
                @media print { .recover-page .recover-copy { display: none; } .recover-page pre { color: #000 !important; background: #fff !important; border: 1px solid #999; padding-right: .9rem; } }
            </style>
            <script nonce="<?= htmlspecialchars($csp_nonce ?? '', ENT_QUOTES) ?>" src="/js/recover_server.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/js/recover_server.js') ?>"></script>
        <?php endif; ?>
    </div>
</div>
