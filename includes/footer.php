<?php
// Scheduled report render (scripts/report_render.php, CLI): no page shell was opened, so there is nothing to close.
if (defined('RIVETIT_REPORT_HEADLESS') && PHP_SAPI === 'cli') { return; }
require_once "inc_confirm_modal.php";
?>

<?php
if (basename(dirname($_SERVER['REQUEST_URI'])) === 'admin') { ?>
    <?php /* Docs / Source only when that link is published (empty while APP_REPO_PUBLIC is 0: includes/branding.php). */ ?>
    <p class="text-end fw-light"><?= htmlspecialchars(APP_NAME) ?> <?= htmlspecialchars(APP_VERSION) ?><?php if (APP_DOCS_URL !== '') { ?> &nbsp; · &nbsp; <a target="_blank" rel="noopener" href="<?= htmlspecialchars(APP_DOCS_URL) ?>">Docs</a><?php } ?><?php if (APP_SOURCE_URL !== '') { ?> &nbsp; · &nbsp; <a target="_blank" rel="noopener" href="<?= htmlspecialchars(APP_SOURCE_URL) ?>">Source</a><?php } ?></p>
    <br>
<?php } ?>
<?php
if (basename(dirname($_SERVER['REQUEST_URI'])) === 'guest') { ?>
<p class="text-center">
    <?php echo nullable_htmlentities($session_company_name); ?>
</p>
<?php } ?>

<?php
/* ============================================================================
   TABLER SHELL - part 3 of 3. Closes everything the other two parts opened.

   *** THE NESTING-DEPTH INVARIANT ***

   This file closes FOUR structural levels below <body>, then </body></html>.
   That number - not the class names - is the contract. 209 files require this
   file; if the count ever stops matching what the header + wrapper opened,
   nothing errors, the layout just silently breaks on every one of them.

   The two shells that reach this file, and how they add up to four:

     AGENT / ADMIN  (includes/header.php + includes/inc_wrapper.php)
       1  <div class="page">              header.php
       2  <div class="page-wrapper">      inc_wrapper.php
       3  <div class="page-body">         inc_wrapper.php
       4  <div class="container-xl">      inc_wrapper.php

     GUEST          (guest/includes/guest_header.php + guest/includes/inc_wrapper.php)
       1  <div class="page">              guest_header.php
       2  <div class="page-wrapper">      guest/includes/inc_wrapper.php
       3  <div class="page-body">         guest/includes/inc_wrapper.php
       4  <div class="container">         guest/includes/inc_wrapper.php
                                          ^^^^^^^^^^ NOTE: the guest wrapper opens
                                          .container, NOT .container-xl. Different
                                          class, SAME depth - which is the only
                                          thing this file cares about. Both are a
                                          plain <div>, so the four </div>s below
                                          close both shells correctly.

   Everything else in the shell is internally balanced and contributes no depth:
   every side_nav (<aside> ... </aside>), and the horizontal top navbar, which
   includes/top_nav.php buffers and includes/inc_wrapper.php flushes inside
   .page-wrapper.

   (Previously these four were container-fluid / app-content / app-main /
   app-wrapper from AdminLTE 4. Same depth, different names.)
   ============================================================================ */
?>
</main><!-- /#main-content.container-xl (guest: .container - same depth, see note above) -->
</div><!-- /.page-body -->
</div><!-- /.page-wrapper -->
</div><!-- /.page -->

<!-- Set the browser window title to the clients name -->
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
document.title = <?php echo json_encode("$tab_title - $page_title", JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
// Exposes this request's CSP nonce so AJAX-injected modal content (whose
// <script> tags arrive via innerHTML and are otherwise inert) can carry a
// valid nonce when re-executed - see executeInjectedScripts() in ajax_modal.js.
// Standard practice for CSP + dynamic script injection (cf. webpack's
// __webpack_nonce__); does not weaken CSP, since a script already needs the
// nonce ATTRIBUTE on its own tag to run at all, independent of this value.
window.CSP_NONCE = <?php echo json_encode($csp_nonce ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.RIVETIT_UPLOAD_LIMITS = <?php echo json_encode(['file' => ini_get('upload_max_filesize'), 'request' => ini_get('post_max_size')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>

<!-- REQUIRED SCRIPTS -->

<!-- All deferred: fetched in parallel without blocking the parser, still execute in
     document order right before DOMContentLoaded - the same guarantee plain blocking
     <script> tags gave, just without forcing 2.5MB of JS to download+run serially on
     every page load. Safe because every consumer already gates its real work behind
     DOMContentLoaded or a later event/click handler (app.js, ajax_modal.js) - the only
     exceptions were dashboard.php/rmm_dashboard.php's Chart.js init blocks, which ran
     immediately at parse time and have been wrapped in DOMContentLoaded listeners to match. -->

<!-- Bootstrap 5 (bundle includes Popper).
     KEPT DELIBERATELY. Tabler ships plugins/tabler/js/tabler.min.js, which is a
     Bootstrap re-implementation exporting window.tabler (NOT window.bootstrap) and
     which self-wires the data-bs-toggle data-api at load. This app has 22 existing
     window.bootstrap.* call sites, so tabler.min.js is NOT loaded - shipping both
     would double-wire every dropdown, tab and dismiss. Only Tabler's CSS is used. -->
<script src="/plugins/bootstrap5/js/bootstrap.bundle.min.js" defer></script>

<!-- Vanilla plugins (BS5 stack) -->
<script src="/plugins/tom-select/js/tom-select.complete.min.js" defer></script>
<script src="/plugins/litepicker/js/litepicker.js" defer></script>
<script src="/plugins/tempus-dominus/js/tempus-dominus.min.js" defer></script>
<script src="/plugins/simple-datatables/js/simple-datatables.js" defer></script>
<script src="/plugins/inputmask5/dist/inputmask.min.js" defer></script>

<!-- Custom js (kept, version-agnostic) -->
<script src="/plugins/moment/moment.min.js" defer></script>
<script src="/plugins/chart.js/chart.umd.min.js" defer></script>
<script src="/plugins/tinymce/tinymce.min.js" referrerpolicy="origin" defer></script>
<script src="/js/tinymce_theme.js" defer></script>
<script src="/plugins/marked/marked.min.js" defer></script>
<script src="/plugins/turndown/turndown.js" defer></script>
<script src="/plugins/turndown/turndown-plugin-gfm.js" defer></script>
<script src="/plugins/clipboardjs/clipboard.min.js" defer></script>
<script src="/js/keepalive.js" defer></script>
<script src="/js/list_ui.js" defer></script>
<script src="/js/command_palette.js" defer></script>
<script src="/plugins/intl-tel-input/js/intlTelInput.min.js" defer></script>

<!-- plugins/adminlte4/js/adminlte.min.js is GONE. Nothing outside plugins/ ever
     called the adminlte.* JS API; only PushMenu (sidebar toggle) and Treeview
     (submenu expand) were ever exercised, and both are reimplemented in
     js/shell.js, which is loaded by the versioned first-party loop below. -->
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">window.csrfToken = <?= json_encode($_SESSION['csrf_token'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;window.PHONE_FORMAT_DEFAULT_COUNTRY_CODE = <?= json_encode($config_phone_default_country_code ?? '1', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php
// Cache-bust first-party JS on every edit (falls back to the request time if the
// file is somehow missing) so a stale Cloudflare/browser cache can't keep serving
// an old copy after a deploy - static assets otherwise have no way to know they changed.
// The date-range filter is the shared picker in date_range_picker.js (the old #dateFilter box and date_filter.js are gone).
// shell.js is first in the list: it owns the sidebar toggle + treeview behaviour that
// used to come from adminlte.min.js, and nothing else in the list depends on it, so
// wiring the chrome before the page-level scripts run is the sane order. All entries are
// deferred, so list order IS execution order.
// asset_metrics.js is global but inert: it does nothing unless the page contains a
// [data-asset-metrics] element, which only agent/asset_details.php emits. It is last
// because it reads the Chart.defaults that chart_theme.js sets, and it must also land
// after plugins/chart.js above - both hold with defer, which preserves document order.
foreach (['rivet_dialog.js', 'shell.js', 'chart_theme.js', 'app.js', 'a11y.js', 'file_upload.js', 'ajax_modal.js', 'confirm_modal.js', 'asset_metrics.js', 'phone_format.js', 'icon_picker.js', 'date_range_picker.js', 'event_picker.js', 'webhook_form.js', 'credential_reveal_inline.js'] as $__asset) {
    $__asset_path = __DIR__ . '/../js/' . $__asset;
    $__asset_version = file_exists($__asset_path) ? filemtime($__asset_path) : time();
    echo '<script src="/js/' . $__asset . '?v=' . $__asset_version . '" defer></script>' . "\n";
}
// js/rmm_panel.js (RMM asset panel and agent fleet page) is linked only by a page that rendered RMM markup. With the RMM module off no page sets
// $rmm_ui_scripts, so the script is not even requested.
if (!empty($rmm_ui_scripts)) {
    $__rmm_js = __DIR__ . '/../js/rmm_panel.js';
    echo '<script src="/js/rmm_panel.js?v=' . (file_exists($__rmm_js) ? filemtime($__rmm_js) : time()) . '" defer></script>' . "\n";
}
// js/rmm_display_name.js (the device custom name's pencil): the asset page's RMM panel, the RMM Assets list and the vendor RMM card draw it.
if (!empty($rmm_ui_scripts) || !empty($rmm_name_scripts)) {
    $__rmm_name_js = __DIR__ . '/../js/rmm_display_name.js';
    echo '<script src="/js/rmm_display_name.js?v=' . (file_exists($__rmm_name_js) ? filemtime($__rmm_name_js) : time()) . '" defer></script>' . "\n";
}
// js/rmm_device_move.js ("Move to Department", RivetCore 1.0.0-rc.60): the asset page's RMM panel draws the button, so it loads with the panel script.
if (!empty($rmm_ui_scripts) || !empty($rmm_move_scripts)) {
    $__rmm_move_js = __DIR__ . '/../js/rmm_device_move.js';
    echo '<script src="/js/rmm_device_move.js?v=' . (file_exists($__rmm_move_js) ? filemtime($__rmm_move_js) : time()) . '" defer></script>' . "\n";
}
// js/rmm_launch.js (opening a remote session in a tab opened inside the click): the pages that launch one (the asset panel, the agent device page, the Remote tab, the
// legacy asset page) all load it before their own script. Pages that do not launch a session never request it.
if (!empty($rmm_ui_scripts) || !empty($rmm_rem_scripts) || !empty($rmm_launch_scripts)) {
    $__rmm_launch_js = __DIR__ . '/../js/rmm_launch.js';
    // Optional Rivet Console: the tag carries data-console / data-console-download only while the administrator has the switch on (includes/console_connect.php); with it off the tag is exactly as before.
    require_once __DIR__ . '/console_connect.php';
    echo '<script src="/js/rmm_launch.js?v=' . (file_exists($__rmm_launch_js) ? filemtime($__rmm_launch_js) : time()) . '"' . rivetConsoleScriptAttrs($mysqli ?? null) . ' defer></script>' . "\n";
}
// js/rmm_automation.js (RMM Phase 2 and 3 pages: policies, script library, schedules, approvals, fields, alerts, maintenance, escalation): only a page that set $rmm_auto_scripts.
if (!empty($rmm_auto_scripts)) {
    $__rmm_auto_js = __DIR__ . '/../js/rmm_automation.js';
    echo '<script src="/js/rmm_automation.js?v=' . (file_exists($__rmm_auto_js) ? filemtime($__rmm_auto_js) : time()) . '" defer></script>' . "\n";
    // A page may add its own script after it: $rmm_auto_extra_js = ['rmm_pol.js'] (a file name in /js starting with rmm_, nothing else).
    foreach ((array) ($rmm_auto_extra_js ?? []) as $__rmm_extra) {
        if (is_string($__rmm_extra) && preg_match('/^rmm_[a-z0-9_]+\.js$/', $__rmm_extra) === 1 && is_file(__DIR__ . '/../js/' . $__rmm_extra)) {
            echo '<script src="/js/' . $__rmm_extra . '?v=' . filemtime(__DIR__ . '/../js/' . $__rmm_extra) . '" defer></script>' . "\n";
        }
    }
}
// RMM Phase 6 and 8 and the scale settings (RivetCore 1.0.0-rc.11): one script per area, linked only by a page that set its flag ($rmm_rem_scripts: the Remote tab of the asset
// page; $rmm_log_scripts: the Logs tab and the Logs and Log rules pages; $rmm_scale_scripts: the RMM administration page; $rmm_mesh_push_scripts, RivetCore 1.0.0-rc.16: the pushed Mesh agent install buttons and the fleet's bulk dialog).
foreach (['rmm_rem_scripts' => 'rmm_remote.js', 'rmm_log_scripts' => 'rmm_logs.js', 'rmm_pat_scripts' => 'rmm_patches.js', 'rmm_sw_scripts' => 'rmm_software.js', 'rmm_scale_scripts' => 'rmm_scale.js', 'rmm_mesh_push_scripts' => 'rmm_mesh_push.js'] as $__flag => $__file) {
    if (!empty($$__flag) && is_file(__DIR__ . '/../js/' . $__file)) {
        echo '<script src="/js/' . $__file . '?v=' . filemtime(__DIR__ . '/../js/' . $__file) . '" defer></script>' . "\n";
    }
}
// js/rmm_installer.js (the "Add device" / "Download installer" dialog) likewise: only a page that rendered the dialog (module on, user may issue installers).
if (!empty($rmm_installer_scripts)) {
    $__rmm_inst_js = __DIR__ . '/../js/rmm_installer.js';
    echo '<script src="/js/rmm_installer.js?v=' . (file_exists($__rmm_inst_js) ? filemtime($__rmm_inst_js) : time()) . '" defer></script>' . "\n";
}
?>

</body>
</html>

<?php

// Calculate Execution time Uncomment for test

//$time_end = microtime(true);
//$execution_time = ($time_end - $time_start);
//echo '<h2>Total Execution Time: '.number_format((float) $execution_time, 10) .' seconds</h2>';
