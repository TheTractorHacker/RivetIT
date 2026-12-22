// Adds Rich Text / Markdown / HTML tabs around a TinyMCE editor whose
// underlying textarea has the "tinymce-builder" class. TinyMCE stays the
// canonical source of truth: switching tabs always syncs edits made in the
// Markdown/HTML boxes back into the editor first, then regenerates the
// target box from the editor's current content.

// Does this content contain interactive KB blocks? The tab bar below needs to
// know, because ONE of its three tabs destroys them. See docBuilderBlocksMarkdown().
// The attribute name is the vocabulary's own marker - \ITFlow\KB\InteractiveBlocks
// and js/tinymce_ikb.js both key on data-ikb - and matching the attribute rather
// than the class means content that lost its classes is still recognised.
//
// Tests the PARSED document (a real element carrying the attribute), not a
// substring match on the serialised markup. A substring match also fires on
// an article that merely MENTIONS the vocabulary - e.g. a <pre><code> sample
// showing how to write one, in an article documenting this very feature -
// where getBody().querySelector('[data-ikb]') is null because the text sits
// inside a <code> block as escaped characters, not as a real attribute on a
// real element. Querying the live body is also cheaper than serialising the
// whole article with getContent() on every SetContent.
function docBuilderHasInteractiveBlocks(root) {
    return !!(root && root.querySelector
        && root.querySelector('[data-ikb], [data-ikb-part], [data-ikb-node]'));
}

// THE MARKDOWN TAB DESTROYS INTERACTIVE BLOCKS, COMPLETELY AND SILENTLY.
//
// Measured, headless Chromium, this repo's own plugins/turndown/turndown.js and
// plugins/marked/marked.min.js, on the full vocabulary (a checklist, a decision
// tree, a copy marker and an embed):
//
//   turndown(getContent())  ->  data-ikb present: NO
//   marked.parse(that)      ->  data-ikb present: NO
//   every one of data-ikb="sequence", data-ikb-part, data-ikb="tree",
//   data-ikb-go, data-ikb="copy", data-ikb="embed" and class="ikb-label": GONE.
//
// The WORDS all survive - the round trip leaves a readable document - but every
// block, every part key and therefore every reader's saved progress is gone,
// with no error and nothing on screen to say it happened. Turndown has never
// heard of .ikb-part and never will; a Turndown passthrough rule would only
// survive a clean there-and-back, not an agent editing the Markdown around a
// block, which is the whole reason the tab exists.
//
// So the tab is refused while the article contains blocks. That is a usability
// regression, deliberately chosen over silent destruction. The HTML tab stays
// open and is the escape hatch for hand-editing: it round-trips through
// editor.setContent(), which re-runs editor.parser, so the tinymce_ikb guard is
// re-applied on the way back and the vocabulary survives byte-for-byte
// (measured, proof p6).
function docBuilderBlocksMarkdown(editor) {
    return docBuilderHasInteractiveBlocks(editor.getBody());
}

function initDocBuilder(editor) {
    var textarea = editor.getElement();
    if (!textarea.classList.contains('tinymce-builder') || editor.docBuilderInitialized) {
        return;
    }
    editor.docBuilderInitialized = true;

    var container = editor.getContainer();

    var tabBar = document.createElement('div');
    tabBar.className = 'btn-group btn-group-sm doc-builder-tabs mb-2';
    tabBar.setAttribute('role', 'group');
    tabBar.innerHTML =
        '<button type="button" class="btn btn-outline-secondary active" data-mode="richtext">Rich Text</button>' +
        '<button type="button" class="btn btn-outline-secondary" data-mode="markdown">Markdown</button>' +
        '<button type="button" class="btn btn-outline-secondary" data-mode="html">HTML</button>';

    var mdTextarea = document.createElement('textarea');
    mdTextarea.className = 'form-control doc-builder-source';
    mdTextarea.rows = 14;
    mdTextarea.style.display = 'none';
    mdTextarea.style.fontFamily = 'monospace';
    mdTextarea.placeholder = 'Write Markdown here...';

    var htmlTextarea = document.createElement('textarea');
    htmlTextarea.className = 'form-control doc-builder-source';
    htmlTextarea.rows = 14;
    htmlTextarea.style.display = 'none';
    htmlTextarea.style.fontFamily = 'monospace';
    htmlTextarea.placeholder = 'Raw HTML...';

    container.parentNode.insertBefore(tabBar, container);
    container.parentNode.insertBefore(mdTextarea, container.nextSibling);
    container.parentNode.insertBefore(htmlTextarea, mdTextarea.nextSibling);

    var turndownService = null;
    function getTurndown() {
        if (!turndownService) {
            turndownService = new TurndownService({ headingStyle: 'atx', codeBlockStyle: 'fenced', bulletListMarker: '-' });
            if (window.turndownPluginGfm) {
                turndownService.use(turndownPluginGfm.gfm);
            }
        }
        return turndownService;
    }

    var currentMode = 'richtext';

    function showMode(mode) {
        container.style.display = (mode === 'richtext') ? '' : 'none';
        mdTextarea.style.display = (mode === 'markdown') ? '' : 'none';
        htmlTextarea.style.display = (mode === 'html') ? '' : 'none';

        tabBar.querySelectorAll('button').forEach(function(btn) {
            btn.classList.toggle('active', btn.dataset.mode === mode);
        });
    }

    // Pull fresh content INTO a source tab from the editor (the canonical model)
    function syncFromEditor(mode) {
        if (mode === 'markdown') {
            mdTextarea.value = getTurndown().turndown(editor.getContent());
        } else if (mode === 'html') {
            htmlTextarea.value = editor.getContent();
        }
    }

    // Push edits FROM a source tab back into the editor (the canonical model)
    function syncToEditor(mode) {
        if (mode === 'markdown') {
            editor.setContent(marked.parse(mdTextarea.value || ''));
            editor.save();
        } else if (mode === 'html') {
            editor.setContent(htmlTextarea.value || '');
            editor.save();
        }
    }

    // Keep the Markdown tab's appearance honest about whether it can be used.
    // Deliberately NOT the `disabled` attribute: a dead button that swallows the
    // click can never explain itself, and "why is Markdown greyed out" is a
    // support question. It stays clickable, looks unavailable, carries the reason
    // in its tooltip, and says the reason out loud if clicked.
    var MARKDOWN_REASON = 'This article contains interactive blocks. Markdown cannot represent them, '
        + 'and converting would delete every block and every reader\'s saved progress. '
        + 'Use the HTML tab to hand-edit instead.';

    var markdownBtn = tabBar.querySelector('button[data-mode="markdown"]');

    function refreshMarkdownAvailability() {
        if (!markdownBtn) {
            return false;
        }
        var blocked = docBuilderBlocksMarkdown(editor);
        markdownBtn.classList.toggle('disabled', blocked);
        markdownBtn.setAttribute('aria-disabled', blocked ? 'true' : 'false');
        markdownBtn.title = blocked ? MARKDOWN_REASON : '';
        return blocked;
    }

    // Exposed so js/tinymce_ikb.js can re-check availability after the two
    // Interactive-menu actions that mutate the block DOM WITHOUT firing
    // SetContent (markCopy(), and the "Show this block as" mode flip) - both
    // run inside undoManager.transact() with no reparse, so the SetContent/
    // Undo/Redo binding below never sees them and this button would otherwise
    // go stale until something else happened to trigger one of those events.
    // Guarded with typeof on the caller's side, since not every .tinymce
    // editor this plugin loads into has a Doc Builder (or the tinymce-ikb
    // menu) at all.
    editor.ikbRefreshTabs = refreshMarkdownAvailability;

    // The states that can add or remove a block are all of these: the article
    // being loaded in, the ikb plugin's own inserts (which end in setContent),
    // undo/redo, and a round trip through the HTML tab. NodeChange is
    // deliberately not in the list - it fires on every caret move and would run
    // getContent() over the whole article each time.
    editor.on('SetContent Undo Redo', refreshMarkdownAvailability);
    refreshMarkdownAvailability();

    tabBar.addEventListener('click', function(e) {
        var btn = e.target.closest('button[data-mode]');
        if (!btn || btn.dataset.mode === currentMode) {
            return;
        }

        var nextMode = btn.dataset.mode;

        if (currentMode !== 'richtext') {
            syncToEditor(currentMode);
        }

        // Checked AFTER syncToEditor, so a block pasted into the HTML tab and not
        // yet pushed into the editor is still seen. This is the hard stop; the
        // greyed-out button above is only the signposting.
        if (nextMode === 'markdown' && refreshMarkdownAvailability()) {
            editor.notificationManager.open({ text: MARKDOWN_REASON, type: 'warning', timeout: 8000 });
            showMode(currentMode);
            return;
        }

        if (nextMode !== 'richtext') {
            syncFromEditor(nextMode);
        }

        showMode(nextMode);
        currentMode = nextMode;
    });

    // Whatever tab the user was last typing in, make sure it lands in the
    // hidden textarea TinyMCE posts, even if they never switch back to Rich Text.
    var form = textarea.form;
    if (form) {
        form.addEventListener('submit', function() {
            if (currentMode !== 'richtext') {
                syncToEditor(currentMode);
            }
        });
    }
}

// Auto-submit filter selects/checkboxes app-wide. These used to be ~50 separate
// inline onchange="this.form.submit()" attributes across every list/report page -
// silently blocked by this app's strict CSP (no unsafe-inline), so every filter
// dropdown in the app did nothing when changed. One delegated listener replaces
// all of them; mark any auto-submitting control with the auto-submit-select class.
// This script re-runs on every AJAX modal load; bind the delegated handlers once so a confirm is not fired twice.
if (!window.__rivetAppDelegatesBound) {
window.__rivetAppDelegatesBound = true;
document.addEventListener('change', function (e) {
    var el = e.target.closest ? e.target.closest('.auto-submit-select') : null;
    if (el && el.form) {
        el.form.submit();
    }
});

// "Select all" checkbox that toggles every .<data-target-class> checkbox within
// the same .tab-pane (software license assignment, etc).
document.addEventListener('click', function (e) {
    var el = e.target.closest ? e.target.closest('.js-select-all-in-tab-pane') : null;
    if (!el) { return; }
    var pane = el.closest('.tab-pane');
    if (!pane) { return; }
    pane.querySelectorAll('.' + el.dataset.targetClass).forEach(function (cb) { cb.checked = el.checked; });
});

// RivetDialog confirm gate for delete links nested inside another modal,
// where .confirm-link's own modal-on-modal stacking doesn't work.
// This script is re-executed on every AJAX modal load, so bind the document listener only once: a second copy
// would see the first one's approval already consumed and ask for the confirmation a second time.
if (!window.__rivetConfirmNativeBound) {
    window.__rivetConfirmNativeBound = true;
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('.js-confirm-native') : null;
        if (el) { RivetDialog.gate(e, el, el.dataset.confirmMessage || 'Are you sure?', { variant: el.dataset.confirmVariant || 'danger' }); }
    });
}

// Force-uppercase as-you-type (client abbreviation field, etc).
document.addEventListener('input', function (e) {
    if (e.target.closest && e.target.closest('.js-uppercase-input')) {
        e.target.value = e.target.value.toUpperCase();
    }
});
}

function initSelect2Widgets() {
    // Initialize select boxes (Tom Select replaces Select2). Deliberately NOT
    // gated behind DOMContentLoaded below: this whole script is re-executed
    // every time an AJAX modal loads (ajax_modal.js's executeInjectedScripts
    // re-runs modal_footer.php's <script src="/js/app.js">), but
    // DOMContentLoaded only ever fires once per page - a listener added after
    // it has already fired never runs, so every modal-loaded .select2
    // (including multi-selects like a client's Tags field) was silently stuck
    // as a plain native <select>, where clicking a second option without
    // holding Ctrl/Cmd deselects the first. Calling this directly re-runs it
    // on every modal load and picks up newly-added elements; the el.tomselect
    // guard makes repeat calls safe for ones already initialized.
    //
    // 'select.select2, input.select2', NOT bare '.select2': TomSelect copies
    // the source element's own classList onto the wrapper it builds
    // (measured: a <select class="select2"> wrapped by TomSelect produces
    // <div class="ts-wrapper ... select2 ...">) - a bare '.select2' query
    // re-matches that WRAPPER on every later call to this function (every
    // AJAX modal load, per the comment above), including for a <select>
    // some other script already wrapped in its own custom TomSelect config
    // before this ran (agent/js/tickets_add_modal.js's #contactSelect does
    // exactly this). new TomSelect() on a wrapper <div> - not a real form
    // control - is nonsense input, and el.tomselect above cannot save this,
    // since it is a property of the ORIGINAL <select>, not its wrapper.
    // Scoping to real form elements makes a wrapper structurally impossible
    // to match here, for this case and any future one shaped the same way.
    document.querySelectorAll('select.select2, input.select2').forEach(function (el) {
        if (el.tomselect) { return; }
        var opts = {
            plugins: el.multiple ? ['remove_button'] : [],
            allowEmptyOption: true,
            // Keep the browser's native option order rather than re-sorting
            sortField: { field: '$order' }
        };
        var ph = el.getAttribute('data-placeholder');
        if (ph) { opts.placeholder = ph; }
        // Inside a scrolling table (.table-responsive) the open list would be clipped by the table, so attach it to the page body instead.
        if (el.closest('.table-responsive') && !el.closest('.modal')) { opts.dropdownParent = 'body'; }
        if (!el.multiple && el.tagName === 'SELECT') {
            // A single select must behave like a dropdown, not like a text box:
            //  - an empty-valued "- Choose a Template -" row is a placeholder, not a choice, so it is not listed again in the open list
            //    (a filter's "All ..." row is a real choice and stays);
            //  - short lists have no caret and no typing at all (click anywhere opens the list, arrows/Enter work);
            //  - long lists keep search, but the caret lives in the search box inside the open list, never in the closed control.
            var emptyOpt = el.querySelector('option[value=""]');
            var allChoice = emptyOpt && /^\s*[-\u2013\u2014]?\s*(All|Any|Everyone|Anyone|No\s+filter)\b/i.test(emptyOpt.textContent);   // "- All Departments -" is a real filter choice, not a placeholder
            var placeholderRow = emptyOpt && !allChoice && (el.required || /^\s*[-\u2013\u2014].*[-\u2013\u2014]\s*$/.test(emptyOpt.textContent) || /^(Department|Contact|Select|Choose)\b/i.test(emptyOpt.textContent.trim()));
            if (placeholderRow) {
                if (!opts.placeholder) { opts.placeholder = emptyOpt.textContent.trim(); }
                opts.allowEmptyOption = false;
                if (!el.required && !el.disabled) { opts.plugins = opts.plugins.concat(['clear_button']); }
            }
            // "- Choose a Template -" with value 0 is a placeholder too (value 0 must still submit, so it stays in the data), just not drawn in the open list.
            var firstOpt = el.options[0];
            if (firstOpt && firstOpt.value === '0' && /^\s*-\s*(Choose|Select|Pick)\b.*-\s*$/i.test(firstOpt.textContent)) {
                opts.render = { option: function (data, escape) {
                    return '<div class="option' + (data.value === '0' ? ' ts-placeholder-row' : '') + '">' + escape(data.text) + '</div>';
                } };
            }
            var realOptions = el.querySelectorAll('option:not([value=""])').length;
            var searchable = el.getAttribute('data-searchable');
            if (searchable === '0' || (searchable !== '1' && realOptions <= 12)) {
                opts.controlInput = null;
            } else {
                opts.plugins = opts.plugins.concat(['dropdown_input']);
            }
        }
        // data-searchable="0" - a plain click-to-pick dropdown, no typeahead
        // text box. For short, fixed option lists (ticket filter pills, etc.)
        // the search input is friction, not help - clicking should show the
        // full list immediately, not ask the user to type first.
        if (el.multiple && el.getAttribute('data-searchable') === '0') { opts.controlInput = null; }
        try {
            var tsInstance = new TomSelect(el, opts);
            // A closed single select without a text input (controlInput: null) cannot show TomSelect's placeholder, so draw it from the control itself.
            if (opts.placeholder && !el.multiple && opts.controlInput === null && tsInstance && tsInstance.control) {
                tsInstance.control.setAttribute('data-ts-ph', opts.placeholder);
            }
            // Inside a modal the body scrolls and would hide most of an open list near its bottom edge, so scroll the list into view when it opens.
            if (tsInstance && el.closest('.modal-body')) {
                tsInstance.on('dropdown_open', function () { setTimeout(function () { if (tsInstance.dropdown) { tsInstance.dropdown.scrollIntoView({ block: 'nearest' }); } }, 0); });
            }
        } catch (err) { /* noop */ }
    });
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSelect2Widgets);
} else {
    initSelect2Widgets();
}

document.addEventListener('DOMContentLoaded', function() {
    // Prevents resubmit on forms
    if (window.history.replaceState) {
        window.history.replaceState(null, null, window.location.href);
    }

    // Slide alert up after 4 secs (jQuery kept as a coexistence shim)
    if (window.jQuery) {
        jQuery("#alert").fadeTo(5000, 500).slideUp(500, function() {
            jQuery("#alert").slideUp(500);
        });
    }
});

function initTinyMCEEditors() {
    // Initialize every TinyMCE editor on the page. Deliberately NOT gated
    // behind DOMContentLoaded (see initSelect2Widgets above for the full
    // explanation): this whole script re-executes on every AJAX modal load,
    // but DOMContentLoaded only fires once per page, so any .tinymce* field
    // inside a modal (document/contract/ticket templates, canned responses,
    // the ticket-reply-edit modal, etc.) silently stayed a plain unstyled
    // <textarea> instead of a rich-text editor. Calling this directly re-runs
    // it on every modal load. Safe to call repeatedly: tinymce.init() skips
    // elements that already have an active editor attached (verified live -
    // re-running this while the ticket page's own editor is open does not
    // duplicate or disturb it).

    // Not every page that loads app.js also loads tinymce.min.js (e.g.
    // setup/index.php has its own trimmed script list) - skip quietly
    // instead of throwing on those pages.
    if (typeof tinymce === 'undefined') {
        return;
    }

    // Initialize TinyMCE
    tinymce.init({
        selector: '.tinymce-simple',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 300,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'alignment', items: ['alignleft', 'aligncenter', 'alignright', 'alignjustify'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'table', items: ['table'] },
            { name: 'extra', items: ['code', 'fullscreen'] }
        ],
        mobile: {
            menubar: false,
            plugins: 'autosave lists autolink',
            toolbar: 'bold italic styles'
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize',
        autoresize_bottom_margin: 12,   // the plugin's default 50px left a blank band under the last line
        setup: function (editor) {
            editor.on('init', function() {
                window.onbeforeunload = function() {
                    // If editor is dirty AND not inside a visible modal → warn
                    const inVisibleModal = editor.getContainer()?.closest('.modal.show');
                    if (!inVisibleModal && editor.isDirty()) {
                        return "You have unsaved changes. Are you sure you want to leave?";
                    }
                };

                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }
            });
        },
        license_key: 'gpl'
    });

    // Initialize TinyMCE with AI
    tinymce.init({
        selector: '.tinymce',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 300,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            // 'ikb' is the interactive-KB authoring menu (js/tinymce_ikb.js). The
            // plugin registers it ONLY on the KB's two editors - isKbEditor() in
            // that file decides - and TinyMCE silently omits a toolbar item that
            // nothing registered, so the other 14 .tinymce editors in the app
            // (ticket replies, bulk email, contract/document templates) get no
            // new button and no empty group. Verified in headless Chromium.
            //
            // BESIDE THE LIST BUTTONS, AND THAT POSITION IS MEASURED, NOT TASTE.
            // The KB editor opens in a modal-lg, which makes the editor 766px
            // wide, and TinyMCE's floating toolbar overflows there after
            // 'Justify': in the real modal, everything from 'indentation'
            // rightwards - table, image, source, fullscreen, undo, redo - sits
            // behind the "Reveal or hide additional toolbar items" chevron. Put
            // in the 'extra' group, the one control this whole feature exists
            // for would have been invisible until an agent went looking for it.
            // Next to the list buttons it is both visible and where it belongs:
            // its highest-value action turns the list you are standing in into a
            // saved-progress runbook.
            { name: 'lists', items: ['bullist', 'numlist', 'ikb'] },
            { name: 'alignment', items: ['alignleft', 'aligncenter', 'alignright', 'alignjustify'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'table', items: ['table'] },
            { name: 'media', items: ['image'] },
            { name: 'extra', items: ['code', 'fullscreen'] },
            { name: 'ai', items: ['reword', 'undo', 'redo'] }
        ],
        mobile: {
            menubar: false,
            plugins: 'autosave lists autolink',
            toolbar: 'bold italic styles'
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize',
        autoresize_bottom_margin: 12,   // the plugin's default 50px left a blank band under the last line
        // The interactive-KB authoring plugin: the structural guard that stops a
        // stray Backspace destroying a block, plus the Interactive menu. This is
        // a plain same-origin <script src> TinyMCE creates for us, so it is legal
        // under this shell's script-src 'self' (includes/header.php:13) - no build
        // step, no npm, no CDN.
        //
        // Deliberately NO valid_elements / extended_valid_elements: measured on
        // this repo's own TinyMCE 8.5.0, the default schema already round-trips
        // the whole data-ikb vocabulary byte-for-byte, and valid_elements would
        // REPLACE the schema for every editor sharing this init.
        external_plugins: { ikb: '/js/tinymce_ikb.js' },
        // Make an interactive block LOOK like one while it is being edited.
        // Without this it is a heading and some paragraphs, and the first thing
        // an agent notices about it is that parts of it will not take a caret -
        // which is the guard working, and reads as the editor being broken.
        // Generated content only: ::before is not in the DOM, so getContent() is
        // untouched and nothing here can reach storage. Injected by TinyMCE into
        // its own iframe, which inherits this page's CSP, and the agent shell
        // sends style-src 'self' 'unsafe-inline' (includes/header.php:13), so it
        // is legal. The selectors match nothing in the other 15 .tinymce editors.
        content_style:
            '[data-ikb="sequence"],[data-ikb="tree"],[data-ikb="embed"]{'
            + 'position:relative;border:1px dashed #adb5bd;border-radius:4px;'
            + 'padding:2.1rem .75rem .75rem;margin:1rem 0;}'
            + '[data-ikb="sequence"]::before,[data-ikb="tree"]::before,[data-ikb="embed"]::before{'
            + 'content:attr(data-ikb-mode) " interactive block - use the Interactive toolbar button to edit it";'
            + 'position:absolute;top:.3rem;left:.75rem;font:11px/1.4 system-ui,sans-serif;'
            + 'letter-spacing:.02em;text-transform:uppercase;color:#6c757d;}'
            + '[data-ikb="tree"]::before{content:"decision tree - use the Interactive toolbar button to edit it";}'
            + '[data-ikb="embed"]::before{content:"embedded tool";}'
            + 'pre[data-ikb="copy"]{border-left:3px solid #adb5bd;padding-left:.6rem;}',
        images_upload_url: '/agent/kb_article_upload.php',
        images_upload_credentials: true,
        license_key: 'gpl',
        setup: function(editor) {
            editor.on('init', function() {
                window.onbeforeunload = function() {
                    // If editor is dirty AND not inside a visible modal → warn
                    const inVisibleModal = editor.getContainer()?.closest('.modal.show');
                    if (!inVisibleModal && editor.isDirty()) {
                        return "You have unsaved changes. Are you sure you want to leave?";
                    }
                };

                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }

                initDocBuilder(editor);
            });

            var rewordButtonApi;

            editor.ui.registry.addButton('reword', {
                icon: 'ai',
                tooltip: 'Reword Text',
                onAction: function() {
                    var content = editor.getContent();

                    // Disable the Reword button
                    rewordButtonApi.setEnabled(false);

                    // Show the progress indicator
                    editor.setProgressState(true);

                    fetch('/agent/ajax.php?ai_reword', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify({ text: content, csrf_token: window.csrfToken }),
                    })
                        .then(response => {
                            if (!response.ok) {
                                throw new Error('Network response was not ok');
                            }
                            return response.json();
                        })
                        .then(data => {
                            editor.setProgressState(false);
                            rewordButtonApi.setEnabled(true);

                            if (data.ok && data.rewordedText) {
                                editor.undoManager.transact(function() {
                                    editor.setContent(data.rewordedText);
                                });
                                editor.notificationManager.open({
                                    text: 'Text reworded successfully!',
                                    type: 'success',
                                    timeout: 3000
                                });
                            } else {
                                // Leave the editor's existing content untouched on failure.
                                editor.notificationManager.open({
                                    text: data.error || 'Could not reword the text.',
                                    type: 'error',
                                    timeout: 5000
                                });
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            editor.setProgressState(false);
                            rewordButtonApi.setEnabled(true);
                            editor.notificationManager.open({
                                text: 'An error occurred while rewording the text.',
                                type: 'error',
                                timeout: 5000
                            });
                        });
                },
                onSetup: function(buttonApi) {
                    rewordButtonApi = buttonApi;
                    return function() {};
                }
            });
        }
    });

    // Initialize TinyMCE AI for Tickets
    tinymce.init({
        selector: '.tinymceTicket',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 88,   // about three lines: a one-line note no longer sits in a 130px box with a hundred pixels of dead space (autoresize grows it as you type)
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'ai', items: ['reword', 'undo', 'redo'] },
            { name: 'custom', items: ['redactButton'] },
            { name: 'code', items: ['code'] },
        ],
        mobile: {
            menubar: false,
            toolbar: [
                { name: 'styles', items: ['styles'] },
                { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
                { name: 'link', items: ['link'] },
                { name: 'lists', items: ['bullist', 'numlist'] },
                { name: 'indentation', items: ['outdent', 'indent'] },
                { name: 'ai', items: ['reword', 'undo', 'redo'] },
                { name: 'custom', items: ['redactButton'] },
                { name: 'code', items: ['code'] },
            ],
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize code',
        autoresize_bottom_margin: 12,   // the plugin's default 50px left a blank band under the last line
        license_key: 'gpl',
        setup: function(editor) {
            editor.on('init', function() {
                window.onbeforeunload = function() {
                    // If editor is dirty AND not inside a visible modal → warn
                    const inVisibleModal = editor.getContainer()?.closest('.modal.show');
                    if (!inVisibleModal && editor.isDirty()) {
                        return "You have unsaved changes. Are you sure you want to leave?";
                    }
                };

                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }

            });

            var rewordButtonApi;

            editor.ui.registry.addButton('reword', {
                icon: 'ai',
                tooltip: 'Reword Text',
                onAction: function() {
                    var content = editor.getContent();
                    rewordButtonApi.setEnabled(false);
                    editor.setProgressState(true);

                    fetch('/agent/ajax.php?ai_reword', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ text: content, csrf_token: window.csrfToken }),
                    })
                        .then(response => {
                            if (!response.ok) throw new Error('Network response was not ok');
                            return response.json();
                        })
                        .then(data => {
                            editor.setProgressState(false);
                            rewordButtonApi.setEnabled(true);

                            if (data.ok && data.rewordedText) {
                                editor.undoManager.transact(function() {
                                    editor.setContent(data.rewordedText);
                                });
                                editor.notificationManager.open({
                                    text: 'Text reworded successfully!',
                                    type: 'success',
                                    timeout: 3000
                                });
                            } else {
                                // Leave the editor's existing content untouched on failure.
                                editor.notificationManager.open({
                                    text: data.error || 'Could not reword the text.',
                                    type: 'error',
                                    timeout: 5000
                                });
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            editor.setProgressState(false);
                            rewordButtonApi.setEnabled(true);
                            editor.notificationManager.open({
                                text: 'An error occurred while rewording the text.',
                                type: 'error',
                                timeout: 5000
                            });
                        });
                },
                onSetup: function(buttonApi) {
                    rewordButtonApi = buttonApi;
                    return function() {};
                }
            });

            editor.ui.registry.addButton('redactButton', {
                icon: 'permanent-pen',
                tooltip: 'Redact Text',
                onAction: function() {
                    var selectedText = editor.selection.getContent({ format: 'text' });
                    if (selectedText) {
                        var newContent = '<span style="font-weight: bold; color: red;">[REDACTED]</span>';
                        editor.selection.setContent(newContent);
                    } else {
                        RivetDialog.alert('Please select a word to redact');
                    }
                }
            });
        }
    });

    // Initialize TinyMCE for the ticket reply/note editor - same as .tinymceTicket above,
    // but with a screenshot-paste-to-upload flow layered in. Only the actual reply box on
    // an existing ticket carries this class (it needs a real ticket_id to upload into), so
    // canned responses/ticket templates/new-ticket forms above are untouched.
    tinymce.init({
        selector: '.tinymceTicketReply',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 88,   // about three lines: a one-line note no longer sits in a 130px box with a hundred pixels of dead space (autoresize grows it as you type)
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            { name: 'styles', items: ['styles'] },
            { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
            { name: 'link', items: ['link'] },
            { name: 'lists', items: ['bullist', 'numlist'] },
            { name: 'indentation', items: ['outdent', 'indent'] },
            { name: 'media', items: ['image'] },
            { name: 'ai', items: ['reword', 'undo', 'redo'] },
            { name: 'custom', items: ['redactButton'] },
            { name: 'code', items: ['code'] },
        ],
        mobile: {
            menubar: false,
            toolbar: [
                { name: 'styles', items: ['styles'] },
                { name: 'formatting', items: ['bold', 'italic', 'forecolor'] },
                { name: 'link', items: ['link'] },
                { name: 'lists', items: ['bullist', 'numlist'] },
                { name: 'indentation', items: ['outdent', 'indent'] },
                { name: 'media', items: ['image'] },
                { name: 'ai', items: ['reword', 'undo', 'redo'] },
                { name: 'custom', items: ['redactButton'] },
                { name: 'code', items: ['code'] },
            ],
        },
        convert_urls: false,
        plugins: 'link image lists table code codesample fullscreen autoresize code',
        autoresize_bottom_margin: 12,   // the plugin's default 50px left a blank band under the last line
        license_key: 'gpl',
        // Let a pasted screenshot (e.g. clipboard from Win+Shift+S / Cmd+Shift+4) through
        // as a blob instead of being silently dropped - images_upload_handler below then
        // ships that blob to the server and swaps it for a real <img src> pointing at the
        // uploaded file, same as typing/dragging one in via the toolbar image button.
        paste_data_images: true,
        images_upload_handler: function (blobInfo) {
            return new Promise(function (resolve, reject) {
                var editorEl = document.getElementById('ticket-reply-editor');
                var ticketId = editorEl ? editorEl.getAttribute('data-ticket-id') : null;
                var csrfInput = document.querySelector('#ticketReplyForm input[name="csrf_token"]');

                if (!ticketId || !csrfInput) {
                    reject('Image upload is not available here.');
                    return;
                }

                var formData = new FormData();
                formData.append('file', blobInfo.blob(), blobInfo.filename());
                formData.append('ticket_id', ticketId);
                formData.append('csrf_token', csrfInput.value);

                fetch('ticket_attachment_upload.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                })
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        if (data && data.location) {
                            resolve(data.location);
                        } else {
                            reject((data && data.error && data.error.message) || 'Image upload failed.');
                        }
                    })
                    .catch(function () {
                        reject('Image upload failed.');
                    });
            });
        },
        setup: function(editor) {
            // The editor only takes images. A PDF or other file dropped on it opens the ticket's Upload Attachment pop-up with that
            // file already chosen (a ticket attachment, not part of the reply, so it is not emailed) instead of TinyMCE's
            // "Dropped file type is not supported" error.
            editor.on('drop', function(e) {
                var dt = e.dataTransfer;
                if (!dt || !dt.files || !dt.files.length) { return; }
                var others = Array.prototype.filter.call(dt.files, function(f) { return !/^image\//.test(f.type); });
                if (!others.length) { return; }
                var trigger = document.querySelector('.ajax-modal[data-modal-url*="ticket_attachment_add.php"]');
                if (!trigger) { return; }
                e.preventDefault();
                e.stopPropagation();
                window.__ticketDroppedFiles = Array.prototype.slice.call(dt.files);
                trigger.click();
            });
            editor.on('init', function() {
                window.onbeforeunload = function() {
                    // If editor is dirty AND not inside a visible modal → warn
                    const inVisibleModal = editor.getContainer()?.closest('.modal.show');
                    if (!inVisibleModal && editor.isDirty()) {
                        return "You have unsaved changes. Are you sure you want to leave?";
                    }
                };

                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }

            });

            var rewordButtonApi;

            editor.ui.registry.addButton('reword', {
                icon: 'ai',
                tooltip: 'Reword Text',
                onAction: function() {
                    var content = editor.getContent();
                    rewordButtonApi.setEnabled(false);
                    editor.setProgressState(true);

                    fetch('ajax.php?ai_reword', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ text: content, csrf_token: window.csrfToken }),
                    })
                        .then(response => {
                            if (!response.ok) throw new Error('Network response was not ok');
                            return response.json();
                        })
                        .then(data => {
                            editor.setProgressState(false);
                            rewordButtonApi.setEnabled(true);

                            if (data.ok && data.rewordedText) {
                                editor.undoManager.transact(function() {
                                    editor.setContent(data.rewordedText);
                                });
                                editor.notificationManager.open({
                                    text: 'Text reworded successfully!',
                                    type: 'success',
                                    timeout: 3000
                                });
                            } else {
                                // Leave the editor's existing content untouched on failure.
                                editor.notificationManager.open({
                                    text: data.error || 'Could not reword the text.',
                                    type: 'error',
                                    timeout: 5000
                                });
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            editor.setProgressState(false);
                            rewordButtonApi.setEnabled(true);
                            editor.notificationManager.open({
                                text: 'An error occurred while rewording the text.',
                                type: 'error',
                                timeout: 5000
                            });
                        });
                },
                onSetup: function(buttonApi) {
                    rewordButtonApi = buttonApi;
                    return function() {};
                }
            });

            editor.ui.registry.addButton('redactButton', {
                icon: 'permanent-pen',
                tooltip: 'Redact Text',
                onAction: function() {
                    var selectedText = editor.selection.getContent({ format: 'text' });
                    if (selectedText) {
                        var newContent = '<span style="font-weight: bold; color: red;">[REDACTED]</span>';
                        editor.selection.setContent(newContent);
                    } else {
                        RivetDialog.alert('Please select a word to redact');
                    }
                }
            });
        }
    });

    // Initialize TinyMCE for the email signature editor. Deliberately separate from
    // .tinymceTicket above - that toolbar has no font size or clear-formatting control
    // (fine for short ticket replies), but a signature often gets pasted in from
    // Outlook/Word with inconsistent inline font sizes that need fixing, so this one
    // gets real sizing/formatting/paste-cleanup tools instead.
    tinymce.init({
        selector: '.tinymceSignature',
        browser_spellcheck: true,
        // Unlike .tinymceTicket, this stays enabled - pasted signatures (Outlook/Word)
        // often bring empty spacer rows/cells along, and right-click > table row/column
        // controls is the most direct way to clean those out.
        contextmenu: 'link image table',
        resize: true,
        min_height: 150,
        max_height: 500,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: [
            { name: 'fonts', items: ['fontfamily', 'fontsize'] },
            { name: 'formatting', items: ['bold', 'italic', 'underline', 'forecolor'] },
            { name: 'align', items: ['alignleft', 'aligncenter', 'alignright'] },
            { name: 'clear', items: ['removeformat'] },
            { name: 'table', items: ['tableinsertrowbefore', 'tableinsertrowafter', 'tabledeleterow', 'tabledeletecol', 'tabledelete'] },
            { name: 'insert', items: ['link', 'image'] },
            { name: 'history', items: ['undo', 'redo'] },
            { name: 'code', items: ['code'] },
        ],
        mobile: {
            menubar: false,
            toolbar: [
                { name: 'fonts', items: ['fontfamily', 'fontsize'] },
                { name: 'formatting', items: ['bold', 'italic', 'underline', 'forecolor'] },
                { name: 'clear', items: ['removeformat'] },
                { name: 'table', items: ['tabledeleterow', 'tabledeletecol'] },
                { name: 'insert', items: ['link', 'image'] },
                { name: 'code', items: ['code'] },
            ],
        },
        convert_urls: false,
        content_style: 'body{font-family:Arial,Helvetica,sans-serif;font-size:13px;}',
        // Strip Word/Outlook cruft (mso-* styles, conditional comments, stray <font> tags)
        // on paste so a pasted signature starts from something the toolbar can actually control.
        paste_remove_styles_if_webkit: true,
        paste_webkit_styles: 'none',
        paste_word_valid_elements: 'p,br,span,strong,b,em,i,u,a[href],img[src|alt|width|height],table,tr,td,th,tbody,thead',
        font_size_formats: '8pt 9pt 10pt 11pt 12pt 14pt 16pt 18pt 24pt 36pt',
        plugins: 'link image lists table code',
        license_key: 'gpl',
        // The single biggest reason pasted Outlook/Word signatures "can't be resized": every
        // word/line carries its own explicit inline font-size/font-family, which then fights
        // the toolbar's font-size control (it sets a wrapping style, but the more specific
        // nested style underneath still wins visually). Strip those two properties - and
        // legacy <font size/face> tags - on the way in, so what lands in the editor is plain
        // text you can actually resize/style with the toolbar. Bold/italic/color/links/images
        // are left alone.
        paste_preprocess: function (plugin, args) {
            // &quot; (an HTML entity for a literal quote inside style="...") itself contains
            // a semicolon, which breaks a naive split(';') mid-entity - decode before
            // splitting, re-encode before reinserting into the attribute.
            function decodeQuotes(s) { return s.replace(/&quot;/gi, '"'); }
            function encodeQuotes(s) { return s.replace(/"/g, '&quot;'); }

            args.content = args.content
                .replace(/<font[^>]*>/gi, '<span>')
                .replace(/<\/font>/gi, '</span>')
                .replace(/style\s*=\s*"([^"]*)"/gi, function (match, styleStr) {
                    var kept = decodeQuotes(styleStr).split(';').filter(function (rule) {
                        var prop = rule.split(':')[0].trim().toLowerCase();
                        return prop
                            && prop.indexOf('font-size') !== 0
                            && prop.indexOf('font-family') !== 0
                            && prop.indexOf('line-height') !== 0
                            && prop.indexOf('mso-') !== 0
                            && prop !== 'font';
                    }).join(';');
                    return kept.trim() ? 'style="' + encodeQuotes(kept) + '"' : '';
                });
        },
    });

    // Initialize TinyMCE Redact-only
    tinymce.init({
        selector: '.tinymceRedact',
        browser_spellcheck: true,
        contextmenu: false,
        resize: true,
        min_height: 300,
        max_height: 600,
        promotion: false,
        branding: false,
        menubar: false,
        statusbar: false,
        toolbar: 'redactButton',
        mobile: {
            menubar: false,
            plugins: 'autosave lists autolink',
            toolbar: 'redactButton'
        },
        convert_urls: false,
        plugins: 'link image lists table code fullscreen autoresize',
        autoresize_bottom_margin: 12,   // the plugin's default 50px left a blank band under the last line
        license_key: 'gpl',
        setup: function(editor) {

            editor.on('init', function() {
                window.onbeforeunload = function() {
                    // If editor is dirty AND not inside a visible modal → warn
                    const inVisibleModal = editor.getContainer()?.closest('.modal.show');
                    if (!inVisibleModal && editor.isDirty()) {
                        return "You have unsaved changes. Are you sure you want to leave?";
                    }
                };

                // When the modal closes, mark editor clean
                const modal = editor.getContainer()?.closest('.modal');
                if (modal) {
                    modal.addEventListener('hidden.bs.modal', () => {
                        editor.undoManager.clear();
                        editor.setDirty(false);
                    });
                }
            });

            editor.on('keydown', function(e) {
                e.preventDefault();
            });

            editor.ui.registry.addButton('redactButton', {
                icon: 'permanent-pen',
                tooltip: 'Redact',
                text: 'REDACT',
                onAction: function() {
                    var selectedText = editor.selection.getContent({ format: 'text' });
                    if (selectedText) {
                        var newContent = '<span style="font-weight: bold; color: red;">[REDACTED]</span>';
                        editor.selection.setContent(newContent);
                    } else {
                        RivetDialog.alert('Please select a word to redact');
                    }
                }
            });
        }
    });
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTinyMCEEditors);
} else {
    initTinyMCEEditors();
}

document.addEventListener('DOMContentLoaded', function() {
    // ---- Date/time pickers (Tempus Dominus 6) ----
    document.querySelectorAll('.datetimepicker').forEach(function (el) {
        try { new tempusDominus.TempusDominus(el); } catch (err) { /* noop */ }
    });

    // ---- Input masks (vanilla Inputmask 5) ----
    if (window.Inputmask) {
        Inputmask().mask(document.querySelectorAll('[data-mask]'));
    }

    // ---- Tooltips & popovers (Bootstrap 5) ----
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
        bootstrap.Tooltip.getOrCreateInstance(el);
    });
    document.querySelectorAll('[data-bs-toggle="popover"]').forEach(function (el) {
        bootstrap.Popover.getOrCreateInstance(el, { container: 'body' });
    });

    // ---- Clipboard copy with BS5 tooltip feedback ----
    // Own handler instead of ClipboardJS: its hidden textarea is appended to <body>, which a
    // Bootstrap modal's focus trap rejects, so copy buttons inside modals silently did nothing.
    var flashTooltip = function (el, message) {
        var tip = bootstrap.Tooltip.getOrCreateInstance(el, { trigger: 'manual', placement: 'bottom', title: message });
        tip.setContent({ '.tooltip-inner': message });
        tip.show();
        setTimeout(function () { tip.hide(); }, 1000);
    };
    var legacyCopy = function (text, trigger) {
        var host = trigger.closest('.modal') || document.body;
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0;';
        host.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
        host.removeChild(ta);
        trigger.focus();
        return ok;
    };
    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('.clipboardjs');
        if (!trigger) { return; }
        var text = trigger.getAttribute('data-clipboard-text') || '';
        var done = function (ok) { flashTooltip(trigger, ok ? 'Copied!' : 'Failed!'); };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(legacyCopy(text, trigger)); });
        } else {
            done(legacyCopy(text, trigger));
        }
    });

    // ---- Tables (simple-datatables) ----
    document.querySelectorAll('.dataTables').forEach(function (el) {
        try { new simpleDatatables.DataTable(el, { searchable: true, perPageSelect: [10, 25, 50, 100] }); } catch (err) { /* noop */ }
    });

    // (Date-range filters are the shared picker in js/date_range_picker.js.)

    // ---- .table-responsive dropdown reparent so menus aren't clipped (BS5, vanilla) ----
    initTableResponsiveDropdowns();

    // ---- BS4 -> BS5 attribute coexistence shims for un-ported markup ----
    initLegacyBootstrapShims();

    // ---- toastr fallback (BS5 toasts) + password show/hide toggle ----
    initToastrShim();
    initPasswordToggles();
    initButtonGroupToggle();
    initPrintButtons();
    initSortHeaderDirection();
});

/* ============================================================
   Helpers (hoisted; called from the DOMContentLoaded block above)
   ============================================================ */

// Dropdowns inside a .table-responsive scroll container get clipped. BS5's Popper
// flips but can't escape the ancestor's overflow, so reparent the menu to <body>
// on show (before BS5 creates its Popper) and restore it on hide.
function initTableResponsiveDropdowns() {
    document.addEventListener('show.bs.dropdown', function (e) {
        var toggle = e.target;
        if (!toggle || !toggle.closest) { return; }
        var dropdown = toggle.closest('.dropdown');
        if (!dropdown || !dropdown.closest('.table-responsive')) { return; }
        var menu = dropdown.querySelector(':scope > .dropdown-menu');
        if (!menu) { return; }

        var placeholder = document.createComment('trf-menu');
        menu.parentNode.insertBefore(placeholder, menu.nextSibling);
        menu.style.maxHeight = '70vh';
        menu.style.overflowY = 'auto';
        toggle._trfMenu = menu;
        menu._trfPlaceholder = placeholder;
        document.body.appendChild(menu);
    });

    document.addEventListener('hidden.bs.dropdown', function (e) {
        var toggle = e.target;
        var menu = toggle && toggle._trfMenu;
        if (menu && menu._trfPlaceholder && menu._trfPlaceholder.parentNode) {
            menu.style.position = '';
            menu.style.inset = '';
            menu.style.transform = '';
            menu.style.margin = '';
            menu.style.maxHeight = '';
            menu.style.overflowY = '';
            menu._trfPlaceholder.parentNode.insertBefore(menu, menu._trfPlaceholder);
            menu._trfPlaceholder.remove();
            menu._trfPlaceholder = null;
            toggle._trfMenu = null;
        }
    });
}

// Keep un-ported (BS4-attribute) markup functional during the migration sweep.
// Only fires for legacy attributes that BS5 no longer recognizes.
function initLegacyBootstrapShims() {
    document.addEventListener('click', function (e) {
        var el = e.target.closest && e.target.closest(
            '[data-dismiss="modal"], [data-toggle="modal"], [data-toggle="dropdown"], [data-toggle="tab"], [data-toggle="pill"], [data-toggle="collapse"]'
        );
        if (!el || el.getAttribute('data-bs-toggle') || el.getAttribute('data-bs-dismiss')) { return; }

        // Legacy modal dismiss
        if (el.matches('[data-dismiss="modal"]')) {
            var modalEl = el.closest('.modal');
            if (modalEl && window.bootstrap) { bootstrap.Modal.getOrCreateInstance(modalEl).hide(); }
            return;
        }
        if (!window.bootstrap) { return; }
        var targetSel = el.getAttribute('data-target') || el.getAttribute('href');

        if (el.matches('[data-toggle="modal"]') && targetSel) {
            var m = document.querySelector(targetSel);
            if (m) { e.preventDefault(); bootstrap.Modal.getOrCreateInstance(m).show(); }
        } else if (el.matches('[data-toggle="dropdown"]')) {
            e.preventDefault();
            bootstrap.Dropdown.getOrCreateInstance(el).toggle();
        } else if ((el.matches('[data-toggle="tab"]') || el.matches('[data-toggle="pill"]'))) {
            e.preventDefault();
            bootstrap.Tab.getOrCreateInstance(el).show();
        } else if (el.matches('[data-toggle="collapse"]') && targetSel) {
            var c = document.querySelector(targetSel);
            if (c) { e.preventDefault(); bootstrap.Collapse.getOrCreateInstance(c).toggle(); }
        }
    });
}

// Minimal toastr-compatible fallback backed by BS5 toasts, used only if the real
// toastr (jQuery plugin) isn't present. Keeps window.toastr.{success,error,info,warning}.
function initToastrShim() {
    if (window.toastr) { return; }
    var container;
    function ensureContainer() {
        if (container) { return container; }
        container = document.createElement('div');
        container.className = 'toast-container position-fixed top-0 end-0 p-3';
        container.style.zIndex = '1090';
        document.body.appendChild(container);
        return container;
    }
    function show(message, title, variant) {
        if (!window.bootstrap) { return; }
        var wrap = document.createElement('div');
        wrap.className = 'toast align-items-center text-bg-' + variant + ' border-0';
        wrap.setAttribute('role', 'alert');
        var inner = document.createElement('div');
        inner.className = 'd-flex';
        var body = document.createElement('div');
        body.className = 'toast-body';
        body.textContent = (title ? title + ': ' : '') + (message || '');
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn-close btn-close-white me-2 m-auto';
        btn.setAttribute('data-bs-dismiss', 'toast');
        inner.appendChild(body);
        inner.appendChild(btn);
        wrap.appendChild(inner);
        ensureContainer().appendChild(wrap);
        var t = bootstrap.Toast.getOrCreateInstance(wrap, { delay: 4000 });
        wrap.addEventListener('hidden.bs.toast', function () { wrap.remove(); });
        t.show();
    }
    window.toastr = {
        success: function (m, t) { show(m, t, 'success'); },
        error:   function (m, t) { show(m, t, 'danger'); },
        info:    function (m, t) { show(m, t, 'info'); },
        warning: function (m, t) { show(m, t, 'warning'); }
    };
}

// Bootstrap 5 dropped the BS4 data-toggle="buttons" radio/checkbox-styled-as-
// button-group plugin entirely (no data-bs-toggle equivalent exists) - this
// shim restores the "clicking a label toggles which one looks active" behavior
// for every .js-btn-group-toggle group app-wide (reply-type toggles, theme
// picker, permission-level pickers, etc).
function initButtonGroupToggle() {
    document.addEventListener('change', function (e) {
        var input = e.target;
        if (input.type !== 'radio' && input.type !== 'checkbox') { return; }
        var group = input.closest('.js-btn-group-toggle');
        if (!group) { return; }
        group.querySelectorAll('label.btn').forEach(function (label) {
            label.classList.remove('active');
        });
        var label = input.closest('label.btn');
        if (label) { label.classList.add('active'); }
    });
}

// Delegated listener for .js-print-page (CSP forbids inline onclick="window.print();").
// Column-heading links (includes/filter_header.php) carry order=<opposite of the current
// order>. That is right for re-clicking the sorted column, but a different column should
// start ascending, so rewrite order=ASC when the link targets another sort column.
function initSortHeaderDirection() {
    var current = new URLSearchParams(window.location.search).get('sort');
    if (!current) { return; }
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[href*="sort="][href*="order="]') : null;
        if (!a) { return; }
        var url;
        try { url = new URL(a.getAttribute('href'), window.location.href); } catch (err) { return; }
        var target = url.searchParams.get('sort');
        if (target && target !== current && url.searchParams.get('order') === 'DESC') {
            url.searchParams.set('order', 'ASC');
            a.setAttribute('href', url.pathname + url.search + url.hash);
        }
    }, true);
}

function initPrintButtons() {
    document.addEventListener('click', function (e) {
        if (e.target.closest('.js-print-page')) { window.print(); }
    });
}

// Vanilla password show/hide toggle for [data-toggle="password"] (was the
// bootstrap-show-password jQuery plugin). Toggles the sibling input's type.
function initPasswordToggles() {
    document.addEventListener('click', function (e) {
        var toggle = e.target.closest && e.target.closest('[data-toggle="password"]');
        if (!toggle) { return; }
        e.preventDefault();
        var input = null;
        var group = toggle.closest('.input-group');
        if (group) { input = group.querySelector('input[type="password"], input[type="text"][data-pw]'); }
        if (!input && toggle.previousElementSibling && toggle.previousElementSibling.tagName === 'INPUT') {
            input = toggle.previousElementSibling;
        }
        if (!input) { return; }
        var icon = toggle.querySelector('i');
        if (input.type === 'password') {
            input.type = 'text';
            input.setAttribute('data-pw', '1');
            if (icon) { icon.classList.remove('fa-eye'); icon.classList.add('fa-eye-slash'); }
        } else {
            input.type = 'password';
            if (icon) { icon.classList.remove('fa-eye-slash'); icon.classList.add('fa-eye'); }
        }
    });
}

// Delegated replacements for inline event-handler attributes. The page CSP (script-src 'self' 'nonce-...') blocks
// onclick=/onsubmit=/onfocusout=/... attributes, so templates carry data-* hooks and these listeners (document-level, so
// they also work for markup loaded later into modals) do the work.
(function () {
    // data-js-focusout="<key>": run one of these named page functions (defined by the modal's own nonce'd script) when the field loses focus.
    var focusoutFns = {
        'client-duplicate-check': 'client_duplicate_check',
        'domain-check': 'domain_check',
        'contact-email-check': 'contact_email_check'
    };
    document.addEventListener('focusout', function (e) {
        var el = e.target.closest ? e.target.closest('[data-js-focusout]') : null;
        if (!el) { return; }
        var fn = focusoutFns[el.getAttribute('data-js-focusout')];
        if (fn && typeof window[fn] === 'function') { window[fn](el); }
    });

    // data-otp-credential-id="<id>": show the one-time code of that credential (a click now; it used to appear when the pointer merely passed over).
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[data-otp-credential-id]') : null;
        if (!el || (e.target.closest && e.target.closest('.totp'))) { return; }
        if (typeof window.showOTPViaCredentialID === 'function') { window.showOTPViaCredentialID(el.getAttribute('data-otp-credential-id')); }
    });

    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('.js-share-modal, .js-file-delete-modal, .js-select-on-click, .js-copy-text, .js-skip-csrf') : null;
        if (!el) { return; }
        // Share modal on the files/documents pages (data-client-id, data-share-type, data-share-id).
        if (el.classList.contains('js-share-modal') && typeof window.populateShareModal === 'function') {
            window.populateShareModal(el.getAttribute('data-client-id'), el.getAttribute('data-share-type'), el.getAttribute('data-share-id'));
        }
        if (el.classList.contains('js-file-delete-modal') && typeof window.populateFileDeleteModal === 'function') {
            window.populateFileDeleteModal(el.getAttribute('data-file-id'), el.getAttribute('data-file-name'));
        }
        // Read-only field that selects its whole value when clicked (one-time secret).
        if (el.classList.contains('js-select-on-click') && typeof el.select === 'function') { el.select(); }
        // Preview button: submit without the CSRF token (it is a GET dry run).
        if (el.classList.contains('js-skip-csrf') && el.form) {
            var tok = el.form.querySelector('[name=csrf_token]');
            if (tok) { tok.disabled = true; }
        }
        // data-copy-target="<element id>": copy that element's value (inputs) or text, falling back to selecting it.
        if (el.classList.contains('js-copy-text')) {
            var src = document.getElementById(el.getAttribute('data-copy-target'));
            if (!src) { return; }
            var text = ('value' in src && src.tagName !== 'PRE') ? src.value : src.textContent;
            var done = function (label) { el.textContent = label; };
            var select = function () {
                if (typeof src.select === 'function') { src.select(); done('Selected'); return; }
                var r = document.createRange(); r.selectNodeContents(src);
                var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); done('Selected');
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () { done('Copied'); }, select);
            } else { select(); }
        }
    });

    // <button type="submit" data-form-set="field=value" data-form-unrequire="other">: before submitting, set the named field of this
    // form to a value and drop `required` from another field (was an inline onclick, which the CSP blocks).
    document.addEventListener('click', function (e) {
        var b = e.target && e.target.closest ? e.target.closest('[data-form-set]') : null;
        if (!b || !b.form) { return; }
        var pair = b.getAttribute('data-form-set');
        var eq = pair.indexOf('=');
        if (eq > 0) {
            var target = b.form.querySelector('[name="' + pair.slice(0, eq).replace(/"/g, '') + '"]');
            if (target) { target.value = pair.slice(eq + 1); }
        }
        var un = b.getAttribute('data-form-unrequire');
        if (un) {
            var req = b.form.querySelector('[name="' + un.replace(/"/g, '') + '"]');
            if (req) { req.removeAttribute('required'); }
        }
    });

    // <form data-confirm-submit="message">: ask before submitting (was onsubmit="return confirm(...)").
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.getAttribute && form.hasAttribute('data-confirm-submit')) {
            RivetDialog.gate(e, form, form.getAttribute('data-confirm-submit'));
        }
    });

    // Every page gets exactly one level-1 heading for assistive tech. Legacy pages render their title as a
    // card-title <h3>/<div>; promote that existing visible title (role=heading aria-level=1) instead of adding a
    // second visible heading. A page with no title at all gets a visually-hidden h1 from the active nav item.
    function ensurePageHeading() {
        var main = document.getElementById('main-content');
        if (!main || document.querySelector('h1, [role="heading"][aria-level="1"]')) { return; }
        var cand = main.querySelector('.it-page-title, .page-title, .card-header .card-title, .card-title, h2, h3, h4');
        if (cand && cand.textContent.trim() !== '') {
            cand.setAttribute('role', 'heading');
            cand.setAttribute('aria-level', '1');
            return;
        }
        var nav = document.querySelector('.navbar-vertical .nav-link.active, .navbar-nav .nav-link.active');
        var h = document.createElement('h1');
        h.className = 'visually-hidden';
        h.textContent = (nav && nav.textContent.trim()) || document.title || 'Page';
        main.insertBefore(h, main.firstChild);
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', ensurePageHeading); } else { ensurePageHeading(); }

    // A required field inside an inactive Bootstrap tab-pane/pill-pane (e.g. the
    // Contact tab of the New Ticket modal) fails native validation with no
    // visible message: the pane is display:none, so the browser can't place its
    // validation bubble and the Create/Save click just appears to do nothing.
    // Switch to that field's tab before the browser tries to show the bubble,
    // so the same native validation UI lands somewhere the user can see it.
    // Only the first invalid field of a submit attempt switches the tab (otherwise a later invalid field on another tab
    // wins and the user lands on the wrong one), and a hidden Tom Select gets a visible invalid outline instead of a silent no-op.
    // This script is re-executed on every AJAX modal load, so bind just once.
    if (!window.__rivetInvalidTabBound) {
        window.__rivetInvalidTabBound = true;
        var invalidHandled = false;
        document.addEventListener('invalid', function (e) {
            var el = e.target;
            if (!el || !el.closest) { return; }
            if (el.tomselect && el.tomselect.wrapper) { el.tomselect.wrapper.classList.add('is-invalid'); }
            if (invalidHandled) { return; }
            invalidHandled = true;
            setTimeout(function () { invalidHandled = false; }, 0);
            var pane = el.closest('.tab-pane');
            if (!pane || !pane.id || pane.classList.contains('active')) { return; }
            var trigger = document.querySelector(
                '[data-bs-toggle="pill"][href="#' + pane.id + '"], [data-bs-toggle="tab"][href="#' + pane.id + '"]'
            );
            if (trigger && window.bootstrap && window.bootstrap.Tab) {
                window.bootstrap.Tab.getOrCreateInstance(trigger).show();
            }
        }, true);
        document.addEventListener('change', function (e) {
            var el = e.target;
            if (el && el.tomselect && el.tomselect.wrapper) { el.tomselect.wrapper.classList.remove('is-invalid'); }
        }, true);
    }

    // RMM execution contexts (RivetCore 1.0.0-rc.80): the Current User session field shows only while that context is picked (includes/rmm_exec_ui.php).
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (!el || !el.getAttribute || !el.getAttribute('data-rmm-exec-select')) { return; }
        var wrap = document.getElementById(el.getAttribute('data-rmm-exec-select') + '_sess_wrap');
        if (wrap) { wrap.hidden = el.value !== 'current_user'; }
    });
})();


// A single-choice picker hides its chosen value while something is typed in it, so the typed text never sits beside the value
// (covers every TomSelect: the widget initializer above and the pickers set up in the modal scripts).
document.addEventListener('input', function (e) {
    var t = e.target;
    if (!t || t.tagName !== 'INPUT') { return; }
    var w = t.closest('.ts-wrapper.single');
    if (w && t.closest('.ts-control')) { w.classList.toggle('ts-typing', t.value !== ''); }
}, true);
document.addEventListener('focusout', function (e) {
    var w = e.target && e.target.closest ? e.target.closest('.ts-wrapper.ts-typing') : null;
    if (w) { w.classList.remove('ts-typing'); }
}, true);

// Picking a value ends the typing state (the control's text box is emptied by the pick, which fires no input event), so the chosen value shows again.
document.addEventListener('change', function (e) {
    var t = e.target;
    if (t && t.tomselect && t.tomselect.wrapper) { t.tomselect.wrapper.classList.remove('ts-typing'); }
}, true);

// Same for a pick that keeps the same value (no change event): after any click or key, a picker whose text box is empty is not typing.
['click', 'keyup'].forEach(function (ev) {
    document.addEventListener(ev, function () {
        setTimeout(function () {
            document.querySelectorAll('.ts-wrapper.ts-typing').forEach(function (w) {
                var i = w.querySelector('.ts-control > input');
                if (!i || i.value === '') { w.classList.remove('ts-typing'); }
            });
        }, 0);
    }, true);
});

// Phone cards (.stack-cards): each cell carries its column's heading, which the stylesheet prints above the value on small screens.
(function () {
    function label(table) {
        var heads = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1].cells : null;
        if (!heads) { return; }
        Array.prototype.forEach.call(table.tBodies, function (body) {
            Array.prototype.forEach.call(body.rows, function (row) {
                if (row.cells.length !== heads.length) { return; }
                Array.prototype.forEach.call(row.cells, function (cell, i) { cell.setAttribute('data-col', heads[i].textContent.replace(/\s+/g, ' ').trim()); });
            });
        });
    }
    function run() {
        // A page can put a whole rendered view in .rv-stack, to get the cards without touching the view's markup.
        Array.prototype.forEach.call(document.querySelectorAll('.rv-stack table.table'), function (t) { t.classList.add('stack-cards'); });
        Array.prototype.forEach.call(document.querySelectorAll('table.stack-cards'), label);
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
}());

// An e-mail address that has to wrap does so after "@" or ".", never in the middle of a word (css/itflow_design.edition.css, .email-wrap).
(function () {
    function run() {
        Array.prototype.forEach.call(document.querySelectorAll('main a[href^="mailto:"]:not(.email-wrap)'), function (a) {
            if (a.children.length || a.textContent.indexOf('@') < 0) { return; }
            var parts = a.textContent.match(/[^@.]*[@.]|[^@.]+$/g) || [];
            if (parts.length < 2) { return; }
            a.textContent = '';
            parts.forEach(function (part, i) {
                if (i) { a.appendChild(document.createElement('wbr')); }
                a.appendChild(document.createTextNode(part));
            });
            a.classList.add('email-wrap');
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
}());

// A section's tabs scroll sideways on phones: start with the open one in view.
(function () {
    function run() {
        Array.prototype.forEach.call(document.querySelectorAll('ul.nav-manifest-tabs .nav-link.active'), function (tab) {
            var strip = tab.closest('ul');
            var over = tab.getBoundingClientRect().right - strip.getBoundingClientRect().right;
            if (over > 0) { strip.scrollLeft += over + 16; }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
}());

// A form marked data-keep-place reloads its page (adding a task on a ticket): come back to that form, not to the top.
(function () {
    document.addEventListener('submit', function (e) {
        var key = e.target.getAttribute && e.target.getAttribute('data-keep-place');
        if (!key || e.defaultPrevented) { return; }
        try { window.sessionStorage.setItem('keep_place', key); } catch (err) { /* blocked storage */ }
    });
    window.addEventListener('load', function () {
        var key = null;
        try { key = window.sessionStorage.getItem('keep_place'); window.sessionStorage.removeItem('keep_place'); } catch (err) { return; }
        var form = key && document.querySelector('form[data-keep-place="' + key + '"]');
        // a moment later: the editor and a restored draft have taken their height by then
        if (form) { window.setTimeout(function () { form.scrollIntoView({ block: 'center' }); }, 400); }
    });
}());

// A button that is only an icon gets its name from its tooltip; a row's "..." menu is "Actions".
(function () {
    function run() {
        Array.prototype.forEach.call(document.querySelectorAll('main button.btn, main a.btn'), function (b) {
            if (b.hasAttribute('aria-label') || b.textContent.trim() !== '' || !b.querySelector('i')) { return; }
            var name = b.getAttribute('title') || b.getAttribute('data-bs-title') || (b.querySelector('.fa-ellipsis-h, .fa-ellipsis-v') ? 'Actions' : '');
            if (name) { b.setAttribute('aria-label', name); }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
}());

// Whole words in table cells where there is room (css/itflow_design.edition.css, .words-whole): a table takes the class only if it still fits
// its box with it, with normal or else tighter cell padding, so no table gets a horizontal scroll bar it did not have before. All tables are
// changed first and measured together, so the page is laid out a fixed number of times however many tables it has.
(function () {
    function run() {
        var all = Array.prototype.slice.call(document.querySelectorAll('main table.table'));
        all.forEach(function (t) { t.classList.remove('words-whole', 'words-tight'); });
        // A very long table (a log) is left as it is: laying it out two or three more times costs hundreds of milliseconds.
        var tables = all.filter(function (t) { return t.rows.length <= 151 && t.offsetParent && t.parentElement; });
        var tooWide = function (t) { return t.scrollWidth > t.parentElement.clientWidth + 1; };
        tables.forEach(function (t) { t.classList.add('words-whole'); });
        var wide = tables.filter(tooWide);
        if (!wide.length) return;
        wide.forEach(function (t) { t.classList.add('words-tight'); });
        wide.filter(tooWide).forEach(function (t) { t.classList.remove('words-whole', 'words-tight'); });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
    // A phone fires resize whenever its address bar slides away: only a real change of width is worth measuring again.
    var timer = null, width = window.innerWidth;
    window.addEventListener('resize', function () {
        if (window.innerWidth === width) return;
        width = window.innerWidth;
        clearTimeout(timer);
        timer = setTimeout(run, 150);
    });
    document.addEventListener('shown.bs.tab', run);
}());

// Signing out removes this person's reply drafts from the browser, unless a sent reply is still waiting to be confirmed (js/ticket_draft.js).
document.addEventListener('click', function (e) {
    var link = e.target.closest && e.target.closest('a[data-draft-user]');
    if (!link) return;
    try {
        var user = link.getAttribute('data-draft-user');
        var keys = Object.keys(window.localStorage);
        if (keys.some(function (k) { return k.indexOf('ticket_sent_u' + user + '_') === 0; })) return;
        keys.filter(function (k) { return k.indexOf('ticket_draft_u' + user + '_') === 0; }).forEach(function (k) { window.localStorage.removeItem(k); });
    } catch (err) { /* blocked storage */ }
});
