<?php
/*
 * Shown when an update did not finish installing the PHP packages (no network, or composer was stopped). It must work with an old,
 * half-copied or missing RivetCore, so it uses no layout, no navigation and nothing from vendor/.
 */
require_once __DIR__ . '/composer_install.php';

/** For administrators: what happened and one button that runs the update again. For everyone else: a plain notice. Ends the request. */
function rivetit_render_update_unfinished(bool $admin, string $why): void
{
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES);
    if (!headers_sent()) {
        http_response_code($admin ? 200 : 503);
        header('Cache-Control: no-store');
    }
    // What the last attempt said. Always shown as plain text: it can carry composer or git output, so this page escapes it itself.
    $last = html_entity_decode(strip_tags((string) ($_SESSION['alert_message'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    unset($_SESSION['alert_message'], $_SESSION['alert_type']);

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Update not finished</title><link rel="stylesheet" href="/plugins/tabler/css/tabler.min.css"></head><body>'
        . '<main class="container-tight py-5 px-3"><div class="card"><div class="card-body">';
    if ($admin) {
        // no_backup: this step installs packages for code that is already here and touches no data; Update Database takes its own backup.
        echo '<h1 class="h2">The update is not finished</h1>'
            . '<p>The new code is in place, but its PHP packages were not all installed. Your data has not been changed.</p>'
            . '<p class="text-muted">' . $h($why) . '</p>'
            . ($last !== '' ? '<div class="alert alert-warning">' . $h($last) . '</div>' : '')
            . '<p>Check that this server can reach <strong>github.com</strong>, then press the button. It can take a few minutes. '
            . 'When it has finished, run Update Database if this page offers it.</p>'
            . '<a class="btn btn-primary" href="/admin/post.php?update&amp;no_backup=1&amp;csrf_token=' . $h(urlencode((string) ($_SESSION['csrf_token'] ?? ''))) . '">Finish the update</a>'
            . '<p class="small text-muted mt-3 mb-0">From a shell instead: <code>php update_cli.php --update</code> in the <code>scripts</code> folder.</p>';
    } else {
        echo '<h1 class="h2">RivetIT is being updated</h1><p class="mb-0">The update has not finished yet. Try again in a few minutes. '
            . 'If this stays, ask an administrator to open Administration &gt; Update.</p>';
    }
    echo '</div></div></main></body></html>';
    exit;
}

/**
 * Called after sign-in on every page. Only a RivetCore that does not match the release stops pages (they would fail on it anyway);
 * the update handler and the Update page itself stay reachable.
 */
function rivetit_gate_update_unfinished(bool $admin, string $script): void
{
    if (PHP_SAPI === 'cli' || rivetit_core_version_problem_cached(dirname(__DIR__)) === '') {
        return;
    }
    $script = str_replace('\\', '/', $script);
    if ($admin && preg_match('#/admin/(post|update)\.php$#', $script) === 1) {
        return;
    }
    if ($admin && !headers_sent()) {
        header('Location: /admin/update.php');
        exit;
    }
    rivetit_render_update_unfinished($admin, rivetit_core_version_problem(dirname(__DIR__)));
}
