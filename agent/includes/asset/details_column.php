<?php
/*
 * The asset page's Details column: every recorded fact the header does not already say, the contact's details, addresses, links, tags,
 * assignment history, technical details (closed) and the quick notes. Required by agent/asset_details.php, which has already checked
 * access and loaded the asset; the permission gates below are the ones the old cards used.
 */

// Email, phone, extension and mobile are People data: Departments only. An Assets role without Departments sees who has the asset,
// nothing more (security review 2026-09-26).
if (lookupUserPermission('module_client') < 1) {
    $contact_email = $contact_phone = $contact_extension = $contact_mobile = '';
}

// Labelled facts (an icon-only list did not say whether a date was the purchase, install or warranty date).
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
$asset_facts = [];   // [label, value (escaped HTML), chip]
if ($asset_type) { $asset_facts[] = ['Type', $asset_type, null]; }
$fact_model = $asset_make ? (stripos($asset_model, $asset_make) === 0 ? $asset_model : trim("$asset_make $asset_model")) : $asset_model;
if (!$fact_model && $rmm_link) { $fact_model = nullable_htmlentities(trim($rmm_link['manufacturer'] . ' ' . $rmm_link['model'])); }
if ($fact_model) { $asset_facts[] = ['Model', $fact_model, null]; }
// The header shows the operating system a managed device reports; the recorded one is shown for everything else.
if ($asset_os && $rmm_agent_ui === null && !($rmm_link && $rmm_link['os_name'])) { $asset_facts[] = ['OS', $asset_os, null]; }
if ($asset_serial) { $asset_facts[] = ['Serial', $asset_serial, null]; }
if ($asset_tag) { $asset_facts[] = ['Asset tag', $asset_tag, null]; }
if ($asset_pin) { $asset_facts[] = ['PIN', $asset_pin, null]; }
if ($asset_purchase_date) {
    [$pd, $pspan] = $fact_when($asset_purchase_date);
    $asset_facts[] = ['Purchased', date('Y-m-d', strtotime($asset_purchase_date)), $pd !== null && $pd <= 0 ? [$pspan . ' old', 'secondary'] : null];
}
if ($asset_install_date) { $asset_facts[] = ['Installed', date('Y-m-d', strtotime($asset_install_date)), null]; }
if ($asset_warranty_expire) {
    [$wd, $wspan] = $fact_when($asset_warranty_expire);
    $wchip = null;
    if ($wd !== null) {
        $wchip = $wd < 0 ? ['expired ' . $wspan . ' ago', 'danger'] : ($wd <= 90 ? ['ends in ' . $wspan, 'warning'] : ['covered, ' . $wspan . ' left', 'success']);
    }
    $asset_facts[] = ['Warranty ends', date('Y-m-d', strtotime($asset_warranty_expire)), $wchip];
}
$copy_btn = static function (string $value, string $what): string {   // $value is already escaped
    return ' <button type="button" class="btn btn-sm btn-link p-0 ms-1 clipboardjs" data-clipboard-text="' . $value . '" title="Copy ' . $what . '" aria-label="Copy ' . $what . '"><i class="far fa-copy text-secondary" aria-hidden="true"></i></button>';
};
if ($contact_email) { $asset_facts[] = ['Email', '<a href="mailto:' . $contact_email . '">' . $contact_email . '</a>' . $copy_btn($contact_email, 'email'), null]; }
if ($contact_phone) { $asset_facts[] = ['Phone', $contact_phone . ($contact_extension ? " ext. $contact_extension" : ''), null]; }
elseif ($contact_extension) { $asset_facts[] = ['Phone', "ext. $contact_extension", null]; }
if ($contact_mobile) { $asset_facts[] = ['Mobile', $contact_mobile, null]; }

// Network: the address this device reaches the internet from (RMM / agent), compared with the location's WAN IP, plus its LAN IP.
$asset_public = \ITFlow\Assets\PublicIp::forAsset($mysqli, $asset_id);
if ($asset_public) {
    $net_pub = nullable_htmlentities($asset_public['ip']);
    $net_loc_wan = [];
    $net_loc = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT l.location_wan_ip FROM assets a JOIN locations l ON l.location_id = a.asset_location_id WHERE a.asset_id = $asset_id"));
    if ($net_loc) { $net_loc_wan = \ITFlow\Assets\PublicIp::parseList((string) ($net_loc['location_wan_ip'] ?? '')); }
    $net_note = 'Reported by ' . ($asset_public['source'] === 'agent' ? 'the RivetIT agent' : 'the RMM') . '.';
    if ($net_loc_wan) {
        $net_note .= in_array($asset_public['ip'], $net_loc_wan, true)
            ? ' <span class="text-success">Matches the location\'s WAN IP.</span>'
            : ' <span class="text-warning">Not the location\'s WAN IP (' . nullable_htmlentities(implode(', ', $net_loc_wan)) . ').</span>';
    }
    $asset_facts[] = ['Public IP', '<code class="user-select-all">' . $net_pub . '</code>' . $copy_btn($net_pub, 'public IP') . '<div class="small text-muted fw-normal">' . $net_note . '</div>', null];
}
if (!empty($asset_ip) && filter_var(html_entity_decode((string) $asset_ip), FILTER_VALIDATE_IP)) { $asset_facts[] = ['LAN IP', '<code class="user-select-all">' . $asset_ip . '</code>', null]; }
foreach ([[$asset_uri, 'Link'], [$asset_uri_2, 'Link 2'], [$asset_uri_client, 'Department URI']] as [$uri, $uri_label]) {
    if ($uri) { $asset_facts[] = [$uri_label, '<a href="' . $uri . '" target="_blank" rel="noopener" title="' . $uri . '">' . truncate($uri, 40) . '</a>', null]; }
}

$asset_technical = [];
if ($rmm_link) {
    if ($rmm_link['tactical_agent_id']) { $asset_technical[] = ['Agent ID', '<code>' . nullable_htmlentities($rmm_link['tactical_agent_id']) . '</code>']; }
    if ($rmm_link['last_sync']) { $asset_technical[] = ['Last RMM sync', nullable_htmlentities($rmm_link['last_sync'])]; }
    if ($rmm_link['rmm_health_updated_at']) { $asset_technical[] = ['Health as of', nullable_htmlentities(substr($rmm_link['rmm_health_updated_at'], 0, 16))]; }
}
if ($intune_link && $intune_link['intune_last_sync_at']) { $asset_technical[] = ['Intune sync', nullable_htmlentities($intune_link['intune_last_sync_at'])]; }

$asset_assignment_history = (new \ITFlow\Assets\AssetAssignmentService($mysqli))->history($asset_id);
?>
<div class="asset-side">
    <div class="card card-dark">
        <div class="card-header py-2"><h2 class="card-title h5 mb-0">Details</h2></div>
        <div class="card-body">
            <?php if ($asset_photo) { ?>
                <img class="asset-photo mb-3" alt="Photo of <?= $asset_name ?>" src="<?= "../uploads/clients/$client_id/$asset_photo" ?>">
            <?php } ?>
            <?php if ($asset_facts) { ?>
            <dl class="asset-facts mb-3">
                <?php foreach ($asset_facts as [$fl, $fv, $fc]) { ?>
                    <dt><?= $fl ?></dt>
                    <dd><?= $fv /* escaped above, or a formatted date */ ?><?php if ($fc) { ?> <span class="badge text-bg-<?= $fc[1] ?><?= $fc[1] === 'warning' ? ' text-dark' : '' ?> ms-1"><?= nullable_htmlentities($fc[0]) ?></span><?php } ?></dd>
                <?php } ?>
            </dl>
            <?php } ?>
            <?php if ($rmm_agent_ui !== null) { ?><div class="mb-2"><?= rivetRmmUiTagsRow($rmm_agent_ui) ?></div><?php } ?>
            <div class="d-flex flex-wrap align-items-center" style="gap:.35rem">
                <?= $asset_tags_display ?>
                <a href="#" class="btn btn-xs btn-outline-secondary ajax-modal" data-modal-url="modals/asset/asset_edit.php?id=<?= $asset_id ?>" data-modal-tab="pills-notes" title="Manage tags"><i class="fa fa-fw fa-tag me-1"></i>+ Tag</a>
            </div>
            <?php if ($asset_assignment_history) { ?>
            <details class="asset-more mt-3">
                <summary>Assignment history (<?= count($asset_assignment_history) ?>)</summary>
                <?php foreach ($asset_assignment_history as $assignment) { ?>
                    <div class="mt-1"><?= nullable_htmlentities($assignment['contact_name'] ?? 'Unknown contact') ?>
                        <span class="text-secondary">&mdash; <?= date('Y-m-d', strtotime($assignment['assigned_at'])) ?><?= $assignment['returned_at'] ? ' to ' . date('Y-m-d', strtotime($assignment['returned_at'])) : ' (current)' ?></span></div>
                <?php } ?>
            </details>
            <?php } ?>
            <?php if ($asset_technical) { ?>
            <details class="asset-more mt-3">
                <summary>Technical details</summary>
                <dl class="asset-facts mt-2 mb-0">
                    <?php foreach ($asset_technical as [$fl, $fv]) { ?><dt><?= $fl ?></dt><dd><?= $fv ?></dd><?php } ?>
                </dl>
            </details>
            <?php } ?>
        </div>
    </div>

    <div class="card card-dark mb-3">
        <div class="card-header py-2"><h2 class="card-title h5 mb-0"><label for="assetNotes" class="mb-0">Additional notes</label></h2></div>
        <textarea class="form-control" rows="6" id="assetNotes" placeholder="Enter quick notes here" data-asset-id="<?= $asset_id ?>"><?= $asset_notes ?></textarea>
    </div>
</div>
