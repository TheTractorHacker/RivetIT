$(document).ready(function() {

    // The contact list is a nicety: whatever happens to the request (slow server, queued behind another request that
    // holds this login's session lock, a 403, bad JSON) the select must leave "Loading..." and say what happened.
    var LOAD_TIMEOUT_MS = 15000;
    var loadSeq = 0;

    function refreshSelect($sel) {
        var el = $sel[0];
        if (!el) return;
        // The .select2 class is wrapped in Tom Select by js/app.js (not Select2): it keeps its own copy of the options and
        // ignores a change.select2 event, so the list has to be handed to the Tom Select instance.
        if (el.tomselect) {
            var ts = el.tomselect;
            var items = [];
            for (var i = 0; i < el.options.length; i++) {
                items.push({ value: el.options[i].value, text: el.options[i].text });
            }
            var chosen = el.value;
            ts.clear(true);
            ts.clearOptions();
            ts.addOptions(items);
            ts.refreshOptions(false);
            ts.setValue(chosen, true);
            ts.enable();
        } else if ($.fn.select2 && $sel.hasClass('select2-hidden-accessible')) {
            $sel.trigger('change.select2'); // a real Select2 (a no-op for a plain select)
        }
    }

    // Function to load contacts for a given client
    function loadContacts(clientId) {
        if (!clientId) return;

        var $contactSelect = $('#contact_select');
        var seq = ++loadSeq; // only the newest request may touch the select (a quick department change must not be overwritten)
        $contactSelect.html('<option value="">Loading...</option>');
        refreshSelect($contactSelect);

        $.ajax({
            url: 'ajax.php',
            type: 'GET',
            dataType: 'json',
            timeout: LOAD_TIMEOUT_MS,
            data: {
                get_client_contacts: 1,
                client_id: clientId
            },
            success: function(response) {
                if (seq !== loadSeq) return;
                $contactSelect.empty();
                if (response.contacts && response.contacts.length > 0) {
                    $contactSelect.append('<option value="">Select a contact</option>');
                    $.each(response.contacts, function(i, contact) {
                        $contactSelect.append(
                            $('<option>', {
                                value: contact.contact_id,
                                text: contact.contact_name
                            })
                        );
                    });
                } else {
                    $contactSelect.append('<option value="">No contacts found</option>');
                }
                refreshSelect($contactSelect);
            },
            error: function(xhr, status, error) {
                if (seq !== loadSeq || status === 'abort') return;
                console.error('AJAX Error:', status, error);
                $contactSelect.html(
                    '<option value="__retry">' +
                    (status === 'timeout' ? 'Timed out loading contacts' : 'Could not load contacts') +
                    ' - select this to retry</option>'
                );
                refreshSelect($contactSelect);
            }
        });
    }

    // Load contacts for the currently selected client when modal opens
    var initialClientId = $('#client_select').val();
    loadContacts(initialClientId);

    // Load contacts when client changes
    $('#client_select').on('change', function() {
        var clientId = $(this).val();
        loadContacts(clientId);
    });

    // Picking the "retry" row reloads; it is never a real contact, so it is cleared before the form is sent.
    $('#contact_select').on('change', function() {
        if ($(this).val() === '__retry') {
            loadContacts($('#client_select').val());
        }
    });
    $('#contact_select').closest('form').on('submit', function() {
        var $c = $('#contact_select');
        if ($c.val() === '__retry') { $c.html('<option value="" selected></option>'); }
    });
});
