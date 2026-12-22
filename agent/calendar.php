<?php

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_event_query = "WHERE event_client_id = $client_id";
    $client_query = "WHERE 1 = 1 AND client_id = $client_id";
    $client_url = "&client_id=$client_id";
} else {
    require_once "includes/inc_all.php";
    // IT-DS-87: events of a department the agent cannot open are not drawn (company-wide events, client id 0, stay)
    $client_event_query = 'WHERE 1 = 1' . clientAccessScopeSql('event_client_id');
    $client_query = 'WHERE 1 = 1';
    $client_url = '';
}

// The ticket feeds: what the Tickets list shows this person, including tickets without a department.
require_once dirname(__DIR__) . '/includes/ticket_access.php';
$cal_ticket_where = (isset($_GET['client_id']) ? 'WHERE ticket_client_id = ' . intval($client_id) : 'WHERE 1 = 1') . ticketAccessSql();

// The calendar is a Tickets/assets/docs page (roles audit P1c): its events, tickets and schedules are IT
// work. Each built-in feed below also checks the module that owns it.
enforceUserPermission('module_support');
$cal_feed_support = lookupUserPermission('module_support') >= 1;
$cal_feed_clients = lookupUserPermission('module_client') >= 1;

if (isset($_GET['calendar_id'])) {
    $calendar_selected_id = intval($_GET['calendar_id']);
}

?>

<!-- So that when hovering over a created event it turns into a hand instead of cursor -->
<style>
    .fc-event {
        cursor: pointer;
    }
</style>

<div class="row">

    <div class="col-lg-3 cal-side">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Calendars</h3>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool ajax-modal" data-modal-url="modals/calendar/calendar_add.php" aria-label="New calendar" title="New calendar"><i class="fas fa-plus" aria-hidden="true"></i></button>
                </div>
            </div>
            <div class="card-body cal-legend" role="group" aria-label="Show or hide calendars">
                <?php
                $sql = mysqli_query($mysqli, "SELECT * FROM calendars");
                while ($row = mysqli_fetch_assoc($sql)) {
                    $calendar_id = intval($row['calendar_id']);
                    $calendar_name = nullable_htmlentities($row['calendar_name']);
                    $calendar_color = nullable_htmlentities($row['calendar_color']);
                ?>
                <div class="cal-legend__row">
                    <label class="cal-legend__item"><input type="checkbox" class="cal-legend__check" data-src="cal-<?= $calendar_id ?>" checked><span class="cal-legend__dot" style="--c:<?= $calendar_color ?>;" aria-hidden="true"></span><span class="cal-legend__label"><?= $calendar_name ?></span></label>

                    <div class="dropdown dropright ml-auto">
                        <button class="btn btn-tool" type="button" data-bs-toggle="dropdown" data-boundary="window" aria-label="Options for calendar <?= $calendar_name ?>">
                            <i class="fas fa-ellipsis-v" aria-hidden="true"></i>
                        </button>
                        <div class="dropdown-menu">
                            <a class="dropdown-item ajax-modal" href="#"
                                data-modal-url="modals/calendar/calendar_edit.php?id=<?= $calendar_id ?>">
                                <i class="fas fa-fw fa-pencil-alt me-2"></i>Rename
                            </a>
                            <?php if ($session_user_role == 3) { ?>
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item text-danger text-bold confirm-link" href="post.php?delete_calendar=<?= $calendar_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                    <i class="fas fa-fw fa-trash me-2"></i>Delete
                                </a>
                            <?php } ?>
                        </div>
                    </div>
                </div>
                <?php
                }
                ?>

            </div>
        </div>
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Built-in</h3>
            </div>
            <div class="card-body cal-legend" role="group" aria-label="Show or hide built-in calendars">
                <?php
                $cal_builtin = [['tickets', 'red', 'Tickets (Created)'], ['recurring', 'grey', 'Recurring Tickets'], ['scheduled', 'grey', 'Tickets (Scheduled)'], ['vendors', 'brown', 'Vendors']];
                if (!isset($_GET['client_id'])) { $cal_builtin[] = ['departments', 'brown', 'Departments']; }
                foreach ($cal_builtin as [$cal_src, $cal_col, $cal_lbl]) { ?>
                <label class="cal-legend__item"><input type="checkbox" class="cal-legend__check" data-src="<?= $cal_src ?>" checked><span class="cal-legend__dot" style="--c:<?= $cal_col ?>;" aria-hidden="true"></span><span class="cal-legend__label"><?= $cal_lbl ?></span></label>
                <?php } ?>
            </div>
        </div>

        <!-- Outlook / Calendar Sync -->
        <?php
        // IT-DS-88: random per-user secret (created on first view), not a hash of the guessable user id
        require_once dirname(__DIR__) . '/includes/calendar_token.php';
        $cal_token  = calendarFeedToken($mysqli, (int) $session_user_id);
        $feed_url   = "https://$config_base_url/agent/calendar_feed.php?token=$cal_token";
        $webcal_url = "webcal://$config_base_url/agent/calendar_feed.php?token=$cal_token";
        if ($cal_token === '') { $feed_url = $webcal_url = 'Calendar link unavailable: run the database update (Admin > Updates)'; }
        ?>
        <div class="card">
            <div class="card-header" role="button" tabindex="0" data-bs-toggle="collapse" data-bs-target="#calSyncBody" aria-expanded="false" aria-controls="calSyncBody" style="cursor:pointer;">
                <h3 class="card-title"><i class="fas fa-sync-alt me-1"></i>Calendar Sync</h3>
                <div class="card-tools"><i class="fas fa-chevron-down text-muted" aria-hidden="true"></i></div>
            </div>
            <div class="card-body p-3 collapse" id="calSyncBody">
                <p class="text-muted mb-3" style="font-size:.85rem;">Subscribe to your scheduled tickets in any calendar app. Refreshes automatically.</p>

                <!-- Outlook Classic -->
                <p class="mb-1"><strong><i class="fas fa-envelope me-1"></i>Outlook (Classic)</strong></p>
                <div class="input-group input-group-sm mb-1">
                    <input type="text" class="form-control cal-sync-url" id="cal_webcal_url" value="<?= htmlspecialchars($webcal_url, ENT_QUOTES) ?>" title="<?= htmlspecialchars($webcal_url, ENT_QUOTES) ?>" aria-label="Outlook calendar subscription address" readonly>
                    <div class="input-group-append">
                        <button class="btn btn-outline-secondary copy-btn" type="button" data-target="cal_webcal_url">Copy</button>
                    </div>
                </div>
                <p class="text-muted mb-3" style="font-size:.8rem;">Calendar &rarr; Open Calendar &rarr; From Internet &rarr; paste above</p>

                <!-- Apple / Outlook New -->
                <p class="mb-1"><strong><i class="fab fa-apple me-1"></i>Apple / Outlook (New)</strong></p>
                <a href="<?= htmlspecialchars($webcal_url, ENT_QUOTES) ?>" class="btn btn-sm btn-outline-primary btn-block mb-3">
                    <i class="fas fa-calendar-plus me-1"></i>Subscribe Now
                </a>

                <!-- Google Calendar -->
                <p class="mb-1"><strong><i class="fab fa-google me-1"></i>Google Calendar</strong></p>
                <div class="input-group input-group-sm mb-1">
                    <input type="text" class="form-control cal-sync-url" id="cal_https_url" value="<?= htmlspecialchars($feed_url, ENT_QUOTES) ?>" title="<?= htmlspecialchars($feed_url, ENT_QUOTES) ?>" aria-label="Google calendar subscription address" readonly>
                    <div class="input-group-append">
                        <button class="btn btn-outline-secondary copy-btn" type="button" data-target="cal_https_url">Copy</button>
                    </div>
                </div>
                <p class="text-muted mb-3" style="font-size:.8rem;">Settings &rarr; Add calendar &rarr; From URL &rarr; paste above</p>

                <!-- IT-DS-88: the link is a password for your schedule; regenerating it stops every calendar app that still uses the old one -->
                <form action="post.php" method="post" data-confirm-submit="Regenerate your calendar link? Every calendar app subscribed with the current link stops updating until you paste the new one.">
                    <input type="hidden" name="csrf_token" value="<?= nullable_htmlentities($_SESSION['csrf_token']) ?>">
                    <button type="submit" name="regenerate_calendar_link" class="btn btn-sm btn-outline-danger btn-block"><i class="fas fa-redo me-1"></i>Regenerate calendar link</button>
                </form>
                <p class="text-muted mt-1 mb-0" style="font-size:.75rem;">Anyone with this link can read your scheduled tickets. Regenerate it if it was shared or leaked.</p>
            </div>
        </div>
    </div>

    <div class="col-lg-9 cal-main">
        <div class="card">
            <div id='calendar' class="cal-surface"></div>
        </div>
    </div>

</div>

<?php

require_once "modals/calendar/calendar_event_add.php";

//loop through IDs and create a modal for each
$sql = mysqli_query($mysqli, "SELECT * FROM calendar_events LEFT JOIN calendars ON event_calendar_id = calendar_id $client_event_query");
while ($row = mysqli_fetch_assoc($sql)) {
    $event_id = intval($row['event_id']);
    $event_title = nullable_htmlentities($row['event_title']);
    $event_description = nullable_htmlentities($row['event_description']);
    $event_location = nullable_htmlentities($row['event_location']);
    $event_start = nullable_htmlentities($row['event_start']);
    $event_end = nullable_htmlentities($row['event_end']);
    $event_repeat = nullable_htmlentities($row['event_repeat']);
    $calendar_id = intval($row['calendar_id']);
    $calendar_name = nullable_htmlentities($row['calendar_name']);
    $calendar_color = nullable_htmlentities($row['calendar_color']);
    $client_id = intval($row['event_client_id']);
}

?>

<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
    // Confirm before deleting an event from the edit modal (bound once here: js/app.js is re-run on every modal load,
    // so its delegated js-confirm-native handler fires twice for links inside an AJAX modal and never completes).
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a.cal-event-delete') : null;
        if (!a) { return; }
        e.preventDefault();
        RivetDialog.confirm('Delete this event? This cannot be undone.', { variant: 'danger', title: 'Delete event', okText: 'Delete' }).then(function (ok) {
            if (ok) { window.location.href = a.href; }
        });
    });
</script>

<?php require_once "../includes/footer.php";
?>

<script src='/plugins/fullcalendar/dist/index.global.js'></script>

<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
    document.addEventListener('DOMContentLoaded', function() {
        var calendarEl = document.getElementById('calendar');

        var calendar = new FullCalendar.Calendar(calendarEl, {
            themeSystem: 'bootstrap',
            initialView: 'dayGridMonth',
            customButtons: {
                newEvent: {
                    text: 'New Event',
                    bootstrapFontAwesome: 'fas fa-plus',
                    click: function() {
                        // jQuery's bare $(...).modal() only initializes the instance under
                        // Bootstrap 5's jQuery interface (it no longer defaults show:true like
                        // Bootstrap 4 did), so it silently never opened. Use the native BS5 API,
                        // matching js/ajax_modal.js elsewhere in the app.
                        var addEventModalEl = document.getElementById('addCalendarEventModal');
                        if (addEventModalEl) {
                            bootstrap.Modal.getOrCreateInstance(addEventModalEl).show();
                        }
                    }
                }
            },
            headerToolbar: {
                left: 'prev,next today title',
                center: '',
                right: 'dayGridMonth,timeGridWeek,timeGridDay,listMonth newEvent'
            },
            buttonText: { today: 'Today', month: 'Month', week: 'Week', day: 'Day', list: 'List' },
            <?php if (!$session_mobile) {
            ?>aspectRatio: 2.5,
        <?php } else { ?>
            aspectRatio: 0.7,
        <?php } ?>
        navLinks: true, // can click day/week names to navigate views
        selectable: true,
        height: '90vh',

        selectMirror: true,
        eventDidMount: function(info) {
            // Always show full title when hovering; the chip takes its colour from the calendar it belongs to
            info.el.setAttribute('title', info.event.title);
            var c = info.event.backgroundColor || info.event.borderColor || '';
            if (c) { info.el.style.setProperty('--ev-color', c); }
            if (info.event.extendedProps && info.event.extendedProps.src) { info.el.dataset.src = info.event.extendedProps.src; }
        },
        eventClick: function(editEvent) {
            var eventId = editEvent.event.id;
            openAjaxModal('modals/calendar/calendar_event_edit.php?<?php echo $client_url; ?>&id=' + encodeURIComponent(eventId));
        },
        dayMaxEvents: true, // allow "more" link when too many events
        views: {
            timeGrid: {
                dayMaxEventRows: 3, // adjust to 6 only for timeGridWeek/timeGridDay
                expandRows: true,
                nowIndicator: true,
                eventMaxStack: 1,
            },
            dayGrid: {
                dayMaxEvents: 3, // adjust to 6 only for timeGridWeek/timeGridDay
                expandRows: true,
            },

        },
        events: [
            <?php
            $sql = mysqli_query($mysqli, "SELECT * FROM calendar_events LEFT JOIN calendars ON event_calendar_id = calendar_id $client_event_query");
            while ($row = mysqli_fetch_assoc($sql)) {
                $event_id = intval($row['event_id']);
                $event_title = jsonForScript($row['event_title']);
                $event_start = jsonForScript($row['event_start']);
                $event_end = jsonForScript($row['event_end']);
                $calendar_id = intval($row['calendar_id']);
                $calendar_name = jsonForScript($row['calendar_name']);
                $calendar_color = jsonForScript($row['calendar_color']);

                echo "{ id: $event_id, title: $event_title, start: $event_start, end: $event_end, color: $calendar_color, extendedProps: { src: 'cal-$calendar_id' } },";
            }

            // Tickets Created
            $sql = !$cal_feed_support ? false : mysqli_query($mysqli, "SELECT * FROM tickets
                LEFT JOIN clients ON client_id = ticket_client_id
                LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
                LEFT JOIN users ON ticket_assigned_to = user_id
                $cal_ticket_where"
            );
            while ($sql && $row = mysqli_fetch_assoc($sql)) {
                $event_id = intval($row['ticket_id']);
                $ticket_status = intval($row['ticket_status']);
                $ticket_status_name = strval($row['ticket_status_name']);
                $username = $row['user_name'];
                if (empty($username)) {
                    $username = "";
                } else {
                    //Limit to  characters and add ...
                    $username = "[". substr($row['user_name'], 0, 9) . "...]";
                }

                $event_title = jsonForScript($row['ticket_prefix'] . $row['ticket_number'] . " created - " . $row['ticket_subject'] . " " . $username . "{" . $ticket_status_name . "}");
                $event_start = jsonForScript($row['ticket_created_at']);

                if ($ticket_status == 1) {
                    $event_color = "red";
                } elseif ($ticket_status == 2) {
                    $event_color = "blue";
                }  elseif ($ticket_status == 3) {
                    $event_color = "grey";
                } else {
                    $event_color = "black";
                }

                echo "{ id: $event_id, title: $event_title, start: $event_start, color: '$event_color', extendedProps: { src: 'tickets' }, url: 'ticket.php?ticket_id=$event_id$client_url' },";
            }

            // Recurring Tickets
            $sql = !$cal_feed_support ? false : mysqli_query($mysqli, "SELECT * FROM clients
                LEFT JOIN recurring_tickets ON client_id = recurring_ticket_client_id
                LEFT JOIN users ON recurring_ticket_assigned_to = user_id
                $client_query $access_permission_query"
            );
            while ($sql && $row = mysqli_fetch_assoc($sql)) {
                $event_id = intval($row['recurring_ticket_id']);
                $client_id = intval($row['client_id']);
                $username = $row['user_name'];
                $frequency = $row['recurring_ticket_frequency'];
                if (empty($username)) {
                    $username = "";
                } else {
                    //Limit to  characters and add ...
                    $username = "[". substr($row['user_name'], 0, 9) . "...]";
                }

                $event_title = jsonForScript("R Ticket ($frequency) - " . $row['recurring_ticket_subject'] . " " . $username);
                $event_start = jsonForScript($row['recurring_ticket_next_run']);

                echo "{ id: $event_id, title: $event_title, start: $event_start, color: '$event_color', extendedProps: { src: 'recurring' }, url: 'recurring_tickets.php?client_id=$client_id$client_url' },";
            }

            // Tickets Scheduled
            $sql = !$cal_feed_support ? false : mysqli_query($mysqli, "SELECT * FROM tickets
                LEFT JOIN clients ON client_id = ticket_client_id
                LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
                LEFT JOIN users ON ticket_assigned_to = user_id
                $cal_ticket_where AND ticket_schedule IS NOT NULL"
            );
            while ($sql && $row = mysqli_fetch_assoc($sql)) {
                $event_id = intval($row['ticket_id']);
                $username = $row['user_name'];
                if (empty($username)) {
                    $username = "";
                } else {
                    $username = substr($row['user_name'], 0, 9) . "...";
                }

                // Use the assigned tech's personal color; fall back to red (past) / grey (future)
                if (!empty($row['user_color'])) {
                    $event_color = nullable_htmlentities($row['user_color']);
                } elseif (strtotime($row['ticket_schedule']) < time()) {
                    $event_color = "red";
                } else {
                    $event_color = "grey";
                }

                $ticket_status = strval($row['ticket_status_name']);
                $event_title = jsonForScript($row['ticket_prefix'] . $row['ticket_number'] . " scheduled - " . $row['ticket_subject'] . " [" . $username . "]{" . $ticket_status . "}");
                $event_start = jsonForScript($row['ticket_schedule']);
                $event_end   = $row['ticket_schedule_end'] ? jsonForScript($row['ticket_schedule_end']) : 'null';

                echo "{ id: $event_id, title: $event_title, start: $event_start, end: $event_end, color: '$event_color', extendedProps: { src: 'scheduled' }, url: 'ticket.php?ticket_id=$event_id$client_url' },";
            }

            // ticket_schedules table entries (new-style multi-schedule per ticket)
            $sql_ts = !$cal_feed_support ? false : mysqli_query($mysqli, "SELECT ts.schedule_id, ts.schedule_start, ts.schedule_end,
                t.ticket_id, t.ticket_prefix, t.ticket_number, t.ticket_subject,
                st.ticket_status_name, u.user_name, u.user_color
            FROM tickets t
            LEFT JOIN clients c ON t.ticket_client_id = c.client_id
            LEFT JOIN ticket_schedules ts ON ts.schedule_ticket_id = t.ticket_id
            LEFT JOIN ticket_statuses st ON t.ticket_status = st.ticket_status_id
            LEFT JOIN users u ON u.user_id = ts.schedule_tech_id
            " . str_replace('ticket_client_id', 't.ticket_client_id', $cal_ticket_where) . " AND ts.schedule_archived_at IS NULL");
            while ($sql_ts && $row = mysqli_fetch_assoc($sql_ts)) {
                $event_id  = intval($row['ticket_id']) * 100000 + intval($row['schedule_id']);
                $tech_name = $row['user_name'] ? substr($row['user_name'], 0, 9) . '...' : '';
                if (!empty($row['user_color'])) {
                    $event_color = nullable_htmlentities($row['user_color']);
                } elseif (!empty($row['schedule_start']) && strtotime($row['schedule_start']) < time()) {
                    $event_color = 'red';
                } else {
                    $event_color = 'grey';
                }
                $tkt_status  = strval($row['ticket_status_name']);
                $event_title = jsonForScript($row['ticket_prefix'] . $row['ticket_number'] . ' scheduled - ' . $row['ticket_subject'] . ($tech_name ? ' [' . $tech_name . ']' : '') . '{' . $tkt_status . '}');
                $event_start = jsonForScript($row['schedule_start']);
                $event_end   = $row['schedule_end'] ? jsonForScript($row['schedule_end']) : 'null';
                $ticket_id_link = intval($row['ticket_id']);
                echo "{ id: $event_id, title: $event_title, start: $event_start, end: $event_end, color: '$event_color', extendedProps: { src: 'scheduled' }, url: 'ticket.php?ticket_id=$ticket_id_link$client_url' },";
            }

            // Vendors Added Created
            $sql = $cal_feed_support ? mysqli_query($mysqli, "SELECT * FROM clients LEFT JOIN vendors ON client_id = vendor_client_id $client_query $access_permission_query") : false;
            while ($sql && $row = mysqli_fetch_assoc($sql)) {
                $event_id = intval($row['vendor_id']);
                $client_id = intval($row['client_id']);
                $event_title = jsonForScript("Vendor : '" . $row['vendor_name'] . "' created");
                $event_start = jsonForScript($row['vendor_created_at']);

                echo "{ id: $event_id, title: $event_title, start: $event_start, color: 'brown', extendedProps: { src: 'vendors' }, url: 'vendors.php?$client_url' },";
            }

            if (!isset($_GET['client_id']) && $cal_feed_clients) {
                //Clients Added
                $sql = mysqli_query($mysqli, "SELECT * FROM clients WHERE 1 = 1 $access_permission_query");
                while ($row = mysqli_fetch_assoc($sql)) {
                    $event_id = intval($row['client_id']);
                    $event_title = jsonForScript("Department: '" . $row['client_name'] . "' created");
                    $event_start = jsonForScript($row['client_created_at']);

                    echo "{ id: $event_id, title: $event_title, start: $event_start, color: 'brown', extendedProps: { src: 'departments' }, url: 'client_overview.php?client_id=$event_id' },";
                }
            }
            ?>
        ],
        eventOrder: 'allDay,start,-duration,title',

        <?php
        // User preference for Calendar start day (Sunday/Monday)
        // Fetch User Dashboard Settings
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_config_calendar_first_day FROM user_settings WHERE user_id = $session_user_id"));
        $user_config_calendar_first_day = intval($row['user_config_calendar_first_day']);
        ?>
        firstDay: <?php echo $user_config_calendar_first_day ?>,
        });

        calendar.render();

        // Legend check boxes show/hide a calendar's events; the choice is remembered in this browser only.
        var hiddenKey = 'rivetit_calendar_hidden_' + <?= jsonForScript((string) $session_user_id) ?>;
        var hidden = [];
        try { hidden = JSON.parse(localStorage.getItem(hiddenKey) || '[]') || []; } catch (e) { hidden = []; }
        function applyHidden() {
            calendar.getEvents().forEach(function (ev) {
                var src = ev.extendedProps && ev.extendedProps.src;
                if (!src) { return; }
                var off = hidden.indexOf(src) !== -1;
                var base = (ev.extendedProps && ev.extendedProps.baseDisplay) || 'auto';
                if ((ev.display === 'none') !== off) { ev.setProp('display', off ? 'none' : base); }
            });
        }
        document.querySelectorAll('.cal-legend__check').forEach(function (box) {
            box.checked = hidden.indexOf(box.dataset.src) === -1;
            box.addEventListener('change', function () {
                var i = hidden.indexOf(box.dataset.src);
                if (box.checked && i !== -1) { hidden.splice(i, 1); }
                if (!box.checked && i === -1) { hidden.push(box.dataset.src); }
                try { localStorage.setItem(hiddenKey, JSON.stringify(hidden)); } catch (e) { /* remembering is a convenience */ }
                applyHidden();
            });
        });
        applyHidden();
    });
</script>

<!-- Automatically set new event end date to 1 hr after start date -->
<script nonce="<?= htmlspecialchars($csp_nonce ?? '') ?>">
    // Function - called when user leaves field (onblur)
    function updateIncrementEndTime() {

        // Get the start date
        let start = document.getElementById("event_add_start").value;

        // Create a date object
        let new_end = new Date(start);

        // Get the time zone offset in minutes, convert it to milliseconds
        let offsetInMilliseconds = new_end.getTimezoneOffset() * 60 * 1000;

        // Adjust the date by the time zone offset before adding an hour
        new_end = new Date(new_end.getTime() - offsetInMilliseconds);

        // Set the end date to 1 hr in the future
        new_end.setHours(new_end.getHours() + 1);

        // Get the date back as a string, with the milliseconds trimmed off
        new_end = new_end.toISOString().replace(/.\d+Z$/g, "");

        // Update the end date field
        document.getElementById("event_add_end").value = new_end;
    }

    // Copy button for calendar sync URLs
    document.querySelectorAll('.copy-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var el = document.getElementById(this.getAttribute('data-target'));
            var b = this;
            var orig = b.textContent;
            var done = function (ok) { b.textContent = ok ? 'Copied' : 'Press Ctrl+C'; setTimeout(function() { b.textContent = orig; }, 2000); };
            el.select();
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(el.value).then(function () { done(true); }, function () { try { done(document.execCommand('copy')); } catch (e) { done(false); } });
            } else {
                try { done(document.execCommand('copy')); } catch (e) { done(false); }
            }
        });
    });
</script>
