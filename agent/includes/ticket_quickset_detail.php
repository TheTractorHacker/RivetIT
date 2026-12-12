<?php
/*
 * Inline Status and Category menus for the ticket page: the same menus, colours and quick_* post.php actions as the ticket list, instead of a
 * modal with one select in it. Both actions re-check the permission and the client access on the server (agent/post/ticket.php).
 */

/** @return array{statuses: list<array<string,mixed>>, groups: list<array<string,mixed>>, subs: array<int, list<array<string,mixed>>>} */
function ticketDetailQuickData(mysqli $mysqli): array
{
    $statuses = [];
    $q = mysqli_query($mysqli, "SELECT ticket_status_id, ticket_status_name, ticket_status_color FROM ticket_statuses WHERE ticket_status_active = 1 ORDER BY ticket_status_order ASC");
    while ($q && ($r = mysqli_fetch_assoc($q))) { $statuses[] = $r; }
    $groups = [];
    $q = mysqli_query($mysqli, "SELECT category_id, category_name, category_color FROM categories WHERE category_type = 'Ticket' AND category_parent = 0 AND category_archived_at IS NULL ORDER BY category_name");
    while ($q && ($r = mysqli_fetch_assoc($q))) { $groups[] = $r; }
    $subs = [];
    $q = mysqli_query($mysqli, "SELECT category_id, category_name, category_parent, category_color FROM categories WHERE category_type = 'Ticket' AND category_parent > 0 AND category_archived_at IS NULL ORDER BY category_name");
    while ($q && ($r = mysqli_fetch_assoc($q))) { $subs[(int) $r['category_parent']][] = $r; }

    return ['statuses' => $statuses, 'groups' => $groups, 'subs' => $subs];
}

function ticketDetailStatusMenu(array $d, int $ticketId, int $statusId, string $statusName, string $statusColor, bool $canEdit): string
{
    $pill = ticketPillColor($statusColor);
    if (!$canEdit) {
        return '<span class="badge rounded-pill tkt-pill-badge tk-pill" style="--pill:' . htmlspecialchars($pill) . '">' . nullable_htmlentities($statusName) . '</span>';
    }
    $o = '<div class="dropdown d-inline-block"><button type="button" class="badge rounded-pill tkt-pill-badge tk-pill dropdown-toggle border-0" id="ticketStatusToggle" style="--pill:' . htmlspecialchars($pill)
        . ';cursor:pointer" data-bs-toggle="dropdown" data-bs-boundary="window" aria-haspopup="true" aria-expanded="false" title="Change status">' . nullable_htmlentities($statusName)
        . '</button><div class="dropdown-menu shadow-sm" style="min-width:12rem;max-height:20rem;overflow-y:auto;"><h6 class="dropdown-header">Set Status</h6>';
    foreach ($d['statuses'] as $st) {
        $active = (int) $st['ticket_status_id'] === $statusId ? ' active' : '';
        $o .= '<a class="dropdown-item dt-quick-status' . $active . '" href="#" data-ticket-id="' . $ticketId . '" data-status-id="' . (int) $st['ticket_status_id'] . '">'
            . '<span class="tk-swatch" style="--sw:' . htmlspecialchars(ticketPillColor($st['ticket_status_color'])) . '"></span>' . nullable_htmlentities($st['ticket_status_name']) . '</a>';
    }

    return $o . '</div></div>';
}

function ticketDetailCategoryMenu(array $d, int $ticketId, int $categoryId, string $categoryName, bool $canEdit): string
{
    $label = $categoryName !== '' ? $categoryName : 'No category';
    if (!$canEdit) {
        return '<i class="fas fa-fw fa-folder me-1"></i>' . nullable_htmlentities($label);
    }
    $item = static function (int $id, string $name, bool $active, string $color = '') use ($ticketId): string {
        return '<a class="dropdown-item dt-quick-category' . ($active ? ' active' : '') . '" href="#" data-ticket-id="' . $ticketId . '" data-cat-id="' . $id . '">'
            . '<span class="tk-swatch" style="--sw:' . htmlspecialchars(ticketPillColor($color)) . '"></span>' . nullable_htmlentities($name) . '</a>';
    };
    $o = '<div class="dropdown d-inline-block"><a href="#" class="text-muted dropdown-toggle text-decoration-none" id="ticketCategoryToggle" data-bs-toggle="dropdown" data-bs-boundary="window" aria-haspopup="true" aria-expanded="false" title="Move to another category">'
        . '<i class="fas fa-fw fa-folder me-1"></i>' . nullable_htmlentities($label) . '</a>'
        . '<div class="dropdown-menu shadow-sm" style="min-width:14rem;max-height:22rem;overflow-y:auto;"><h6 class="dropdown-header">Move to category</h6>'
        . $item(0, 'No category', $categoryId === 0) . '<div class="dropdown-divider"></div>';
    foreach ($d['groups'] as $g) {
        $gid = (int) $g['category_id'];
        if (!empty($d['subs'][$gid])) {
            $o .= '<h6 class="dropdown-header">' . nullable_htmlentities($g['category_name']) . '</h6>';
            foreach ($d['subs'][$gid] as $s) {
                $o .= $item((int) $s['category_id'], (string) $s['category_name'], (int) $s['category_id'] === $categoryId, (string) ($s['category_color'] ?? ''));
            }
        } else {
            $o .= $item($gid, (string) $g['category_name'], $gid === $categoryId, (string) ($g['category_color'] ?? ''));
        }
    }

    return $o . '</div></div>';
}

/** The click handlers (one script for both menus). Reloads on success: a status or category change can move the ticket's whole page state. */
function ticketDetailQuickSetScript(string $nonce): string
{
    return '<script nonce="' . htmlspecialchars($nonce) . '">
(function () {
    function send(data, done) {
        var csrf = (document.querySelector(".ticket-alga-theme") || {}).dataset ? document.querySelector(".ticket-alga-theme").dataset.csrf : "";
        data.csrf_token = csrf;
        $.post("post.php", data, function (res) {
            if (res && res.ok) { done(); return; }
            var msg = (res && res.error) ? res.error : "That change was not saved.";
            if (window.RivetDialog && RivetDialog.alert) { RivetDialog.alert(msg); } else { alert(msg); }
        }, "json").fail(function () {
            if (window.RivetDialog && RivetDialog.alert) { RivetDialog.alert("That change was not saved."); }
        });
    }
    $(document).on("click", ".dt-quick-status", function (e) {
        e.preventDefault();
        var $i = $(this);
        if ($i.hasClass("active")) { return; }
        $("#ticketStatusToggle").css("opacity", ".5");
        send({ quick_status_ticket: 1, ticket_id: $i.data("ticket-id"), ticket_status_id: $i.data("status-id") }, function () { location.reload(); });
    });
    $(document).on("click", ".dt-quick-category", function (e) {
        e.preventDefault();
        var $i = $(this);
        if ($i.hasClass("active")) { return; }
        send({ quick_categorize_ticket: 1, ticket_id: $i.data("ticket-id"), category_id: $i.data("cat-id") }, function () { location.reload(); });
    });
})();
</script>';
}
