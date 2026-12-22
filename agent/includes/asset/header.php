<?php
/*
 * The asset page's one header: what a technician needs first (name, custom name, state, who has it, who signed in, department, location,
 * last seen) and the actions. A device with the RivetIT agent uses the agent strip as its header (includes/rmm_ui_render.php) so its live
 * readings and buttons stay with the name; everything else gets the same card built here. Required by agent/asset_details.php, which has
 * already checked access; nothing here queries the database.
 */

// Model, warranty and the copy button: used by the line under Location on a narrow screen and by the Details card (details_column.php).
$fact_when = static function ($date): array {
    $t = strtotime((string) $date);
    if (!$t) { return [null, '']; }
    $d = (int) floor(($t - strtotime('today')) / 86400);
    $span = static function (int $days): string {
        $days = abs($days);
        if ($days >= 730) { return floor($days / 365) . ' years'; }
        if ($days >= 60) { return floor($days / 30) . ' months'; }
        return $days . ($days === 1 ? ' day' : ' days');
    };
    return [$d, $span($d)];
};
$fact_model = $asset_make ? (stripos($asset_model, $asset_make) === 0 ? $asset_model : trim("$asset_make $asset_model")) : $asset_model;
if (!$fact_model && $rmm_link) { $fact_model = nullable_htmlentities(trim($rmm_link['manufacturer'] . ' ' . $rmm_link['model'])); }
$fact_warranty = null;   // [date, [state text, colour]]
if ($asset_warranty_expire) {
    [$wd, $wspan] = $fact_when($asset_warranty_expire);
    $fact_warranty = [date('Y-m-d', strtotime($asset_warranty_expire)), $wd === null ? null
        : ($wd < 0 ? ['expired ' . $wspan . ' ago', 'danger'] : ($wd <= 90 ? ['ends in ' . $wspan, 'warning'] : ['covered, ' . $wspan . ' left', 'success']))];
}
$copy_btn = static function (string $value, string $what): string {   // $value is already escaped
    return ' <button type="button" class="btn btn-sm btn-link p-0 ms-1 clipboardjs" data-clipboard-text="' . $value . '" title="Copy ' . $what . '" aria-label="Copy ' . $what . '"><i class="far fa-copy text-secondary" aria-hidden="true"></i></button>';
};

$hdr_signed_in = (string) ($rmm_agent_ui['logged_in_user'] ?? $rmm_link['logged_in_user'] ?? '');

$hdr_fact = static function (string $label, string $icon, string $html): string {
    return '<span class="asset-fact"><i class="fas fa-fw ' . $icon . '" aria-hidden="true"></i><span class="asset-fact-label">' . $label . '</span> ' . $html . '</span>';
};
$hdr_facts = '';
$hdr_facts .= $hdr_fact('Assigned to', 'fa-user', $contact_name ? $contact_name_display : '<span class="text-muted">nobody</span>');
if ($hdr_signed_in !== '') {
    $hdr_facts .= $hdr_fact('Signed in', 'fa-sign-in-alt', nullable_htmlentities($hdr_signed_in));
}
if (lookupUserPermission('module_client') >= 1 && $client_id > 0) {
    $hdr_facts .= $hdr_fact('Department', 'fa-sitemap', '<a href="client_overview.php?client_id=' . $client_id . '">' . $client_name . '</a>');
}
if ($location_name !== '-') {
    $hdr_facts .= $hdr_fact('Location', 'fa-map-marker-alt', $location_name_display);
}
if ($rmm_agent_ui === null && $rmm_link) {   // the agent strip has its own OS and last seen line
    if ($rmm_link['os_name']) {
        $hdr_facts .= $hdr_fact('OS', 'fa-compact-disc', nullable_htmlentities(trim($rmm_link['os_name'] . ' ' . $rmm_link['os_version'])));
    }
    if ($rmm_link['last_seen']) {
        $hdr_facts .= $hdr_fact('Last seen', 'fa-clock', nullable_htmlentities(substr((string) $rmm_link['last_seen'], 0, 16)));
    }
}
// A managed device's Details card sits below its tabs on a narrow screen, so what is looked up at the computer is repeated here (hidden where the card is beside the page).
$hdr_quick = '';
if ($rmm_agent_ui !== null || $rmm_link) {
    $quick = [];
    if ($fact_model) { $quick[] = $fact_model; }
    if ($asset_serial) { $quick[] = '<span class="text-nowrap"><code class="user-select-all">' . $asset_serial . '</code>' . $copy_btn($asset_serial, 'serial number') . '</span>'; }
    if ($fact_warranty && $fact_warranty[1]) { $quick[] = '<span class="text-' . $fact_warranty[1][1] . '">Warranty ' . nullable_htmlentities($fact_warranty[1][0]) . '</span>'; }
    $quick[] = '<a href="#asset-details-card">Details</a>';
    $hdr_quick = '<div class="asset-quickline d-lg-none">' . implode(' <span class="text-muted" aria-hidden="true">&middot;</span> ', $quick) . '</div>';
}
$hdr_status = $asset_status ? '<span class="badge text-bg-light border ms-2" title="Asset status">' . $asset_status . '</span>' : '';
$hdr_star = $asset_favorite ? '<i class="fas fa-fw text-warning fa-star" title="Favorite" aria-label="Favorite"></i>' : '';
$hdr_icon = '<i class="fa fa-fw text-secondary fa-' . $device_icon . ' me-2" aria-hidden="true"></i>';
$hdr_desc = $asset_description ? '<div class="text-secondary small asset-desc">' . $asset_description . '</div>' : '';

// Record actions, beside the name: Edit and one "More" menu. Remote and power actions are a separate group (the agent strip or the RMM line).
$hdr_record = '<div class="d-flex align-items-center flex-wrap asset-record-actions" role="group" aria-label="Asset actions">' . $hdr_record_pills
    . '<button type="button" class="btn btn-outline-secondary btn-sm ajax-modal" data-modal-url="modals/asset/asset_edit.php?id=' . $asset_id . '"><i class="fas fa-fw fa-edit me-1" aria-hidden="true"></i>Edit</button>'
    . ($hdr_record_menu !== '' ? '<div class="dropdown"><button type="button" class="btn btn-outline-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown" data-boundary="window" data-bs-boundary="window">More</button>'
        . '<div class="dropdown-menu dropdown-menu-end asset-record-menu">' . $hdr_record_menu . '</div></div>' : '')
    . '</div>';
$hdr_anydesk = $asset_anydesk_uri ? '<a href="' . $asset_anydesk_uri . '" class="btn btn-outline-primary btn-sm"><i class="fa fa-fw fa-desktop me-1" aria-hidden="true"></i>AnyDesk ' . $asset_anydesk_id . '</a>' : '';

if ($rmm_agent_ui !== null) {
    $hdr_plain_name = trim(html_entity_decode((string) $asset_name, ENT_QUOTES));
    $hdr_other_name = strcasecmp($hdr_plain_name, (string) ($rmm_agent_ui['display_name'] ?? '')) !== 0 && strcasecmp($hdr_plain_name, (string) $rmm_agent_ui['hostname']) !== 0;
    echo '<div class="asset-header asset-devstrip">' . rivetRmmUiStrip($rmm_agent_ui, [
        'before_title' => $hdr_icon,
        'after_title'  => ($hdr_other_name ? '<span class="text-muted small ms-1" title="Asset name">' . $asset_name . '</span> ' : '') . $hdr_star . $hdr_status,
        'facts'        => $hdr_desc . '<div class="asset-factline">' . $hdr_facts . '</div>' . $hdr_quick,
        'record'       => $hdr_record,
        'device'       => $hdr_anydesk,
        'foot'         => $hdr_management,
    ]) . '</div>';

    return;
}

$hdr_custom = trim((string) ($rmm_link['display_name'] ?? ''));
$hdr_edit_name = '';
if ($rmm_link && lookupUserPermission('module_rmm') >= 2) {
    require_once dirname(__DIR__, 3) . '/includes/rmm_display_name.php';
    $rmm_name_scripts = true;   // includes/footer.php links js/rmm_display_name.js
    $hdr_edit_name = ' <button type="button" class="btn btn-link btn-sm p-0 text-muted js-rmm-edit-name" data-link-id="' . intval($rmm_link['id']) . '" data-display-name="' . nullable_htmlentities($hdr_custom)
        . '" data-hostname="' . nullable_htmlentities((string) $rmm_link['hostname']) . '" data-csrf="' . nullable_htmlentities((string) $_SESSION['csrf_token']) . '" title="Set a custom name" aria-label="Edit the custom name"><i class="fas fa-pencil-alt fa-xs" aria-hidden="true"></i></button>';
}
$hdr_edge = !$rmm_link ? 'off' : ($rmm_link['rmm_status'] === 'online' ? 'ok' : ($rmm_link['rmm_status'] === 'offline' ? 'crit' : 'off'));
?>
<section class="card card-dark mb-2 asset-header rmm-strip rmm-strip-<?= $hdr_edge ?>" aria-label="Asset summary">
    <div class="card-body py-2 px-3">
        <div class="d-flex align-items-start flex-wrap rmm-strip-row" style="gap:.5rem">
            <div class="me-auto min-w-0 asset-titleblock">
                <h1 class="h5 mb-0 d-inline"><?= $hdr_icon ?><?= $hdr_custom !== '' ? nullable_htmlentities($hdr_custom) : $asset_name ?></h1><?= $hdr_edit_name ?>
                <?php if ($hdr_custom !== '') { ?><span class="text-muted small ms-1" title="Asset name"><?= $asset_name ?></span><?php } ?>
                <?= $hdr_star ?><?= $hdr_status ?>
                <?= $hdr_desc ?>
                <div class="asset-factline"><?= $hdr_facts ?></div>
                <?= $hdr_quick ?>
            </div>
            <?= $hdr_record ?>
        </div>
        <?php if (!$rmm_link && $hdr_anydesk !== '') { ?><div class="rmm-actions mt-2"><?= $hdr_anydesk ?></div><?php } ?>
        <?php if ($hdr_management !== '') { ?><div class="asset-devstrip"><?= $hdr_management ?></div><?php } ?>
    </div>
</section>
