<?php

declare(strict_types=1);

/*
 * Asset lifecycle controls on the asset page (agent/asset_details.php): Archive / Unarchive, Delete, and, for an asset with an enrolled endpoint device,
 * Retire device and Revoke device.
 *
 * Nothing here decides anything about device security. The device actions are RivetCore's TechnicianActions::retire() / revoke() (rmm.device.manage in the
 * device's department, audit, queued jobs cancelled); this file asks the same question first so the answer is a plain refusal, keeps the asset and its device in
 * step, and shapes the message. The asset side is exactly what agent/post/asset.php does for archive_asset / restore_asset / delete_asset (the same UPDATE /
 * DELETE, the same asset_history row, the same logAction), with the same permission levels (passed in as $caps so a test can call it without a session).
 *
 * The rules, in order of importance:
 *  - ARCHIVE hides the asset at once but does not touch its device: the agent keeps working. ASSET_TRASH_DAYS days after asset_archived_at the daily job
 *    (cron/asset_trash.php, includes/asset_trash.php) retires the device if the asset is still archived and not in the Trash. Unarchive cancels that.
 *  - DELETE is a soft delete into the Trash: asset_trashed_at is set (and asset_archived_at, so every list that hides archived assets hides it). Nothing is
 *    revoked at once. ASSET_TRASH_DAYS days later the daily job revokes the device through Core and only then deletes the asset for good; if Core refuses
 *    the asset stays in the Trash and the reason is shown (fail closed). "Delete permanently" in the Trash revokes the device first, as the old delete did.
 *  - "Retire device now" / "Revoke device now" stay available for an immediate cut;
 *  - restoring or unarchiving never brings a retired or revoked device back (that stays Core's decision, a re-enrolment);
 *  - an asset with no endpoint device (vendor RMM only, or none) gets only the ordinary asset actions.
 */

require_once __DIR__ . '/rmm_bootstrap.php';

use RivetCore\Rmm\Authz\RmmAbility;
use RivetCore\Rmm\Authz\RmmPrincipal;
use RivetCore\Rmm\RmmModule;

/** Days an asset stays archived before its agent device is retired, and in the Trash before the device is revoked and the asset deleted for good. Defined once, on purpose not a setting. */
const ASSET_TRASH_DAYS = 30;

/** archive / restore (unarchive) / delete (move to the Trash) / retire / revoke act on a live asset; trash_restore / purge act on an asset in the Trash. */
const RIVET_ASSET_LC_DO = ['archive', 'restore', 'delete', 'retire', 'revoke', 'trash_restore', 'purge'];
const RIVET_ASSET_LC_HANDLER = '/agent/post/rmm_asset_lifecycle.php';

/**
 * The asset and the endpoint device behind it (null when there is none).
 *
 * @return array{asset:array{asset_id:int,asset_name:string,asset_client_id:int,archived:bool,trashed:bool},device:array{device_id:int,client_id:int,hostname:string,retired:bool,revoked:bool}|null}|null
 */
function rivetAssetLcLoad(\mysqli $db, int $assetId): ?array
{
    if ($assetId <= 0) {
        return null;
    }
    $stmt = mysqli_prepare($db, 'SELECT asset_id, asset_name, asset_client_id, asset_archived_at, asset_trashed_at FROM assets WHERE asset_id = ?');
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assetId);
    mysqli_stmt_execute($stmt);
    $a = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
    mysqli_stmt_close($stmt);
    if ($a === null) {
        return null;
    }
    $device = null;
    $stmt = mysqli_prepare($db, 'SELECT device_id, client_id, hostname, retired_at, revoked_at FROM endpoint_agent_devices WHERE asset_id = ? ORDER BY device_id LIMIT 1');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $assetId);
        mysqli_stmt_execute($stmt);
        $d = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: null;
        mysqli_stmt_close($stmt);
        if ($d !== null) {
            $device = ['device_id' => (int) $d['device_id'], 'client_id' => (int) $d['client_id'], 'hostname' => (string) $d['hostname'],
                'retired' => $d['retired_at'] !== null, 'revoked' => $d['revoked_at'] !== null];
        }
    }

    return ['asset' => ['asset_id' => (int) $a['asset_id'], 'asset_name' => (string) $a['asset_name'], 'asset_client_id' => (int) $a['asset_client_id'], 'archived' => $a['asset_archived_at'] !== null, 'trashed' => $a['asset_trashed_at'] !== null],
        'device' => $device];
}

function rivetAssetLcH(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** May this user manage the device (rmm.device.manage in its department)? False when the module is off or absent. */
function rivetAssetLcCanManage(?RmmModule $rmm, int $userId, int $clientId): bool
{
    return $rmm !== null && $rmm->enabled() && $userId > 0 && $rmm->authorizer()->allowed($userId, RmmAbility::DEVICE_MANAGE, $clientId);
}

/**
 * The menu entries for this asset: [do, label, icon, enabled, reason when disabled, danger]. Empty when the user may do nothing here.
 *
 * @param array{asset:array<string,mixed>,device:array<string,mixed>|null} $st
 * @param array{edit:bool,delete:bool} $caps
 * @return list<array{do:string,label:string,icon:string,enabled:bool,reason:string,danger:bool}>
 */
function rivetAssetLcItems(array $st, array $caps, ?RmmModule $rmm, int $userId): array
{
    $items = [];
    $add = static function (string $do, string $label, string $icon, bool $enabled, string $reason, bool $danger) use (&$items): void {
        $items[] = ['do' => $do, 'label' => $label, 'icon' => $icon, 'enabled' => $enabled, 'reason' => $reason, 'danger' => $danger];
    };
    $archived = (bool) $st['asset']['archived'];
    $trashed = !empty($st['asset']['trashed']);
    $dev = $st['device'];
    if (!empty($caps['edit']) && !$trashed) {
        $archived ? $add('restore', 'Unarchive asset', 'fa-box-open', true, '', false) : $add('archive', 'Archive asset', 'fa-archive', true, '', false);
    }
    if ($trashed && !empty($caps['delete'])) {
        $add('trash_restore', 'Restore from Trash', 'fa-trash-restore', true, '', false);
    }
    if ($dev !== null && rivetAssetLcCanManage($rmm, $userId, (int) $dev['client_id'])) {
        $add('retire', 'Retire device', 'fa-power-off', !$dev['retired'], 'Already retired', false);
        $add('revoke', 'Revoke device', 'fa-ban', !$dev['revoked'], $dev['retired'] ? 'Already retired' : 'Already revoked', true);
    }
    if (!empty($caps['delete'])) {
        $trashed ? $add('purge', 'Delete permanently', 'fa-trash', true, '', true) : $add('delete', 'Move to Trash', 'fa-trash', true, '', true);
    }

    return $items;
}

/**
 * The Archived / Retired / Revoked pills (the device pills only when $withDevice, i.e. when the device strip above does not already show them) and the
 * "Manage" dropdown ($buttonSize and $wrapClass match the page's other header buttons). Empty string when there is nothing to show.
 *
 * @param array{edit:bool,delete:bool} $caps
 */
function rivetAssetLcControl(\mysqli $db, int $assetId, array $caps, ?RmmModule $rmm, int $userId, bool $withDevicePills = false, string $buttonSize = 'btn-sm', string $wrapClass = '', ?array &$parts = null): string
{
    $st = rivetAssetLcLoad($db, $assetId);
    if ($st === null) {
        return '';
    }
    $pills = '';
    if (!empty($st['asset']['trashed'])) {
        $pills .= '<span class="badge text-bg-danger" data-lc-pill="trashed"><i class="fas fa-trash me-1" aria-hidden="true"></i>In the Trash</span> ';
    } elseif ($st['asset']['archived']) {
        $pills .= '<span class="badge text-bg-secondary" data-lc-pill="archived"><i class="fas fa-archive me-1" aria-hidden="true"></i>Archived</span> ';
    }
    if ($withDevicePills && $st['device'] !== null) {
        if ($st['device']['retired']) {
            $pills .= '<span class="badge text-bg-secondary" data-lc-pill="retired">Retired</span> ';
        } elseif ($st['device']['revoked']) {
            $pills .= '<span class="badge text-bg-danger" data-lc-pill="revoked">Revoked</span> ';
        }
    }
    $items = rivetAssetLcItems($st, $caps, $rmm, $userId);
    $menu = '';
    $dangerSeen = false;
    foreach ($items as $it) {
        if ($it['danger'] && !$dangerSeen) {
            $menu .= '<div class="dropdown-divider"></div>';
            $dangerSeen = true;
        }
        $cls = $it['danger'] ? ' text-danger' : ' text-dark';
        if ($it['enabled']) {
            $menu .= '<a class="dropdown-item' . $cls . ' ajax-modal" href="#" data-lc-do="' . $it['do'] . '" data-modal-url="modals/asset/asset_lifecycle.php?id=' . $assetId . '&amp;do=' . $it['do'] . '">'
                . '<i class="fa fa-fw ' . $it['icon'] . ' me-2" aria-hidden="true"></i>' . rivetAssetLcH($it['label']) . '</a>';
        } else {
            $menu .= '<span class="dropdown-item disabled text-muted" data-lc-do="' . $it['do'] . '" aria-disabled="true" title="' . rivetAssetLcH($it['reason']) . '">'
                . '<i class="fa fa-fw ' . $it['icon'] . ' me-2" aria-hidden="true"></i>' . rivetAssetLcH($it['label']) . ' <small>(' . rivetAssetLcH(strtolower($it['reason'])) . ')</small></span>';
        }
    }
    $parts = ['pills' => $pills, 'menu' => $menu];   // for a page that puts these items in its own menu
    $drop = $menu === '' ? '' : '<div class="dropdown asset-lifecycle-menu"><button type="button" class="btn btn-outline-secondary ' . rivetAssetLcH($buttonSize) . '" data-bs-toggle="dropdown" data-boundary="window" data-bs-boundary="window"'
        . ' aria-label="Archive, trash and device actions" title="Archive, trash and device actions"><i class="fas fa-ellipsis-v me-1" aria-hidden="true"></i>Manage</button>'
        . '<div class="dropdown-menu dropdown-menu-end dropdown-menu-right" style="max-width:calc(100vw - 2rem);white-space:normal">' . $menu . '</div></div>';

    return $pills === '' && $drop === '' ? '' : '<div class="d-inline-flex align-items-center asset-lifecycle ' . rivetAssetLcH($wrapClass) . '" style="gap:6px">' . $pills . $drop . '</div>';
}

/**
 * Run Core's retire / revoke for the device. Already in that state counts as done. Returns [ok, http, message].
 *
 * @param array{device_id:int,client_id:int,retired:bool,revoked:bool} $dev
 * @return array{ok:bool,http:int,message:string,did:bool}
 */
function rivetAssetLcDevice(?RmmModule $rmm, RmmPrincipal $who, array $dev, string $what, string $reason = ''): array
{
    if ($what === 'retire' ? $dev['retired'] : ($dev['revoked'] || $dev['retired'])) {
        return ['ok' => true, 'http' => 200, 'message' => '', 'did' => false];
    }
    if ($rmm === null || !$rmm->enabled()) {
        return ['ok' => false, 'http' => 409, 'message' => 'Remote management is turned off, so this computer\'s agent cannot be ' . ($what === 'retire' ? 'retired' : 'revoked') . '. Turn it on first.', 'did' => false];
    }
    if (!rivetAssetLcCanManage($rmm, $who->userId, $dev['client_id'])) {
        return ['ok' => false, 'http' => 403, 'message' => 'You do not have permission to manage this computer.', 'did' => false];
    }
    $r = $what === 'retire' ? $rmm->technician()->retire($who, $dev['device_id']) : $rmm->technician()->revoke($who, $dev['device_id'], $reason);

    return ['ok' => $r->ok, 'http' => $r->ok ? 200 : $r->http, 'message' => $r->message, 'did' => $r->ok];
}

function rivetAssetLcHistory(\mysqli $db, int $assetId, string $status, string $text): void
{
    $stmt = mysqli_prepare($db, 'INSERT INTO asset_history SET asset_history_status = ?, asset_history_description = ?, asset_history_asset_id = ?');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'ssi', $status, $text, $assetId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

/** "Re-enrol needed" sentence for a restored asset whose device was retired or revoked meanwhile (restoring never brings a device back). */
function rivetAssetLcReenrolNote(?array $dev): string
{
    return $dev !== null && ($dev['retired'] || $dev['revoked'])
        ? ' Its computer agent stays ' . ($dev['retired'] ? 'retired' : 'revoked') . ' (re-enrol needed): the computer must be enrolled again before it is managed.' : '';
}

/**
 * Soft delete: into the Trash. asset_archived_at is set too (kept if already set) so everything that hides archived assets hides this one. Only an asset
 * that is not in the Trash yet is touched, so a second call changes nothing. Shared by the page, the lists, the API and the bulk actions.
 */
function rivetAssetLcMoveToTrash(\mysqli $db, int $assetId): bool
{
    $stmt = mysqli_prepare($db, 'UPDATE assets SET asset_trashed_at = NOW(), asset_archived_at = COALESCE(asset_archived_at, NOW()), asset_lc_wait = NULL, asset_lc_wait_at = NULL WHERE asset_id = ? AND asset_trashed_at IS NULL');
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assetId);
    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);

    return $ok;
}

/** The one permanent delete (same statement the old delete used; dependent rows go with it through the foreign keys). Only an asset that is in the Trash. */
function rivetAssetLcDeleteRow(\mysqli $db, int $assetId): bool
{
    $stmt = mysqli_prepare($db, 'DELETE FROM assets WHERE asset_id = ? AND asset_trashed_at IS NOT NULL');
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, 'i', $assetId);
    $ok = mysqli_stmt_execute($stmt) && mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);

    return $ok;
}

/** The signed-in user's asset permission level check: RivetIT's Assets module (or Tickets/assets/docs), RivetMSP's Tickets/assets/docs module. */
function rivetAssetLcLevel(int $level): bool
{
    return function_exists('itflow_can_assets') ? itflow_can_assets($level) : lookupUserPermission('module_support') >= $level;
}

/**
 * rivetAssetLcApply() as the signed-in user: caps from the session, RivetCore module when remote management is on. For agent/post/*.php and the lists.
 *
 * @param array{reason?:string,confirm_name?:string,confirmed?:bool} $in
 * @return array{ok:bool,http:int,message:string,to:string,asset_id:int,client_id:int}
 */
function rivetAssetLcApplyAsSession(\mysqli $db, string $do, int $assetId, array $in = []): array
{
    global $session_user_id, $session_name, $session_is_admin;
    $uid = (int) $session_user_id;
    $caps = [
        'edit' => rivetAssetLcLevel(2),
        'delete' => rivetAssetLcLevel(3),
        'client_ok' => static fn (int $cid): bool => rivetAssetLcClientOk($db, $uid, (bool) $session_is_admin, $cid),
    ];
    $rmm = null;
    try {
        $rmm = rivetRmmEnabled($db) ? rivetRmmModule($db) : null;
    } catch (\Throwable $e) {
        $rmm = null;
    }

    return rivetAssetLcApply($db, $rmm, rivetRmmPrincipal($uid, (string) $session_name), $caps, $do, $assetId, $in);
}

/**
 * Do one lifecycle action. $caps: edit (asset edit level), delete (asset delete level), client_ok (callable int client id -> bool: the user's departments).
 * $in: reason (revoke), confirm_name (delete). The result's `message` is plain text (the caller escapes it); `to` says where to go next:
 * `asset` (stay on the asset page), `list` (the assets list of its department) or `trash` (the Trash page).
 *
 * @param array{edit:bool,delete:bool,client_ok:callable(int):bool} $caps
 * @param array{reason?:string,confirm_name?:string,confirmed?:bool} $in `confirmed` is only ever set by server code that already asked the user (never from a form field)
 * @return array{ok:bool,http:int,message:string,to:string,asset_id:int,client_id:int}
 */
function rivetAssetLcApply(\mysqli $db, ?RmmModule $rmm, RmmPrincipal $who, array $caps, string $do, int $assetId, array $in = []): array
{
    $fail = static fn (int $http, string $msg, int $cid = 0): array => ['ok' => false, 'http' => $http, 'message' => $msg, 'to' => 'asset', 'asset_id' => $assetId, 'client_id' => $cid];
    if (!in_array($do, RIVET_ASSET_LC_DO, true)) {
        return $fail(422, 'Unknown action.');
    }
    $st = rivetAssetLcLoad($db, $assetId);
    if ($st === null || !($caps['client_ok'])($st['asset']['asset_client_id'])) {
        return $fail(404, 'Asset not found.');   // an asset outside the user's departments looks exactly like one that does not exist
    }
    $a = $st['asset'];
    $dev = $st['device'];
    $cid = $a['asset_client_id'];
    $name = $a['asset_name'];
    $who_name = $who->userName;
    $ok = static fn (string $msg, string $to = 'asset'): array => ['ok' => true, 'http' => 200, 'message' => $msg, 'to' => $to, 'asset_id' => $assetId, 'client_id' => $cid];

    switch ($do) {
        case 'archive':
            if (empty($caps['edit'])) {
                return $fail(403, 'You do not have permission to archive assets.', $cid);
            }
            if ($a['archived']) {
                return $fail(409, $a['trashed'] ? "Asset $name is in the Trash." : "Asset $name is already archived.", $cid);
            }
            mysqli_query($db, 'UPDATE assets SET asset_archived_at = NOW(), asset_lc_wait = NULL, asset_lc_wait_at = NULL WHERE asset_id = ' . $assetId);
            rivetAssetLcHistory($db, $assetId, 'Archived', "$who_name archived $name");
            logAction('Asset', 'Archive', "$who_name archived asset $name", $cid, $assetId);
            $note = $dev !== null && !$dev['retired'] && !$dev['revoked']
                ? ' Its computer agent keeps working and is retired automatically after ' . ASSET_TRASH_DAYS . ' days unless the asset is unarchived (or use Retire device now).' : '';

            return $ok("Asset $name archived." . $note, 'list');

        case 'restore':
            if (empty($caps['edit'])) {
                return $fail(403, 'You do not have permission to unarchive assets.', $cid);
            }
            if ($a['trashed']) {
                return $fail(409, "Asset $name is in the Trash. Restore it from the Trash.", $cid);
            }
            if (!$a['archived']) {
                return $fail(409, "Asset $name is not archived.", $cid);
            }
            mysqli_query($db, 'UPDATE assets SET asset_archived_at = NULL, asset_lc_wait = NULL, asset_lc_wait_at = NULL WHERE asset_id = ' . $assetId);
            rivetAssetLcHistory($db, $assetId, 'Restored', "$who_name restored $name");
            logAction('Asset', 'Restore', "$who_name restored asset $name", $cid, $assetId);

            return $ok("Asset $name unarchived." . rivetAssetLcReenrolNote($dev), 'asset');

        case 'delete':   // soft delete: into the Trash. The typed name is still required (unless a server-side caller says the user already confirmed in the list).
            if (empty($caps['delete'])) {
                return $fail(403, 'You do not have permission to delete assets.', $cid);
            }
            if ($a['trashed']) {
                return $fail(409, "Asset $name is already in the Trash.", $cid);
            }
            if (empty($in['confirmed']) && !hash_equals($name, trim((string) ($in['confirm_name'] ?? '')))) {
                return $fail(422, 'Type the asset name exactly to confirm. Nothing was moved to the Trash.', $cid);
            }
            if (!rivetAssetLcMoveToTrash($db, $assetId)) {
                return $fail(500, 'The asset could not be moved to the Trash.', $cid);
            }
            rivetAssetLcHistory($db, $assetId, 'Trashed', "$who_name moved $name to the Trash");
            logAction('Asset', 'Trash', "$who_name moved asset $name to the Trash", $cid, $assetId);
            $note = $dev !== null && !$dev['retired'] && !$dev['revoked']
                ? ' Its computer agent keeps working until then, and is revoked when the asset is deleted (or use Revoke device now).' : '';

            return $ok("Asset $name moved to the Trash. It is deleted for good after " . ASSET_TRASH_DAYS . ' days; restore it from the Trash until then.' . $note, 'list');

        case 'trash_restore':
            if (empty($caps['delete'])) {
                return $fail(403, 'You do not have permission to restore assets from the Trash.', $cid);
            }
            if (!$a['trashed']) {
                return $fail(409, "Asset $name is not in the Trash.", $cid);
            }
            mysqli_query($db, 'UPDATE assets SET asset_trashed_at = NULL, asset_archived_at = NULL, asset_lc_wait = NULL, asset_lc_wait_at = NULL WHERE asset_id = ' . $assetId);
            rivetAssetLcHistory($db, $assetId, 'Restored', "$who_name restored $name from the Trash");
            logAction('Asset', 'Restore', "$who_name restored asset $name from the Trash", $cid, $assetId);

            return $ok("Asset $name restored from the Trash." . rivetAssetLcReenrolNote($dev), 'asset');

        case 'purge':   // permanent delete, from the Trash only: the device is revoked first, as the old delete did
            if (empty($caps['delete'])) {
                return $fail(403, 'You do not have permission to delete assets.', $cid);
            }
            if (!$a['trashed']) {
                return $fail(409, "Asset $name is not in the Trash.", $cid);
            }
            if (empty($in['confirmed']) && !hash_equals($name, trim((string) ($in['confirm_name'] ?? '')))) {
                return $fail(422, 'Type the asset name exactly to confirm the delete. Nothing was deleted.', $cid);
            }
            $note = '';
            if ($dev !== null) {
                $r = rivetAssetLcDevice($rmm, $who, $dev, 'revoke', "asset deleted by $who_name");
                if (!$r['ok']) {
                    return $fail($r['http'], "The asset was not deleted (it stays in the Trash) because its computer agent could not be revoked: " . $r['message'], $cid);
                }
                $note = $r['did'] ? ' Its computer agent was revoked.' : '';
            }
            if (!rivetAssetLcDeleteRow($db, $assetId)) {
                return $fail(500, 'The asset could not be deleted.' . ($note !== '' ? ' Its computer agent was already revoked.' : ''), $cid);
            }
            logAction('Asset', 'Delete', "$who_name permanently deleted asset $name from the Trash", $cid, $assetId);

            return $ok("Asset $name deleted permanently." . $note, 'trash');

        case 'retire':
        case 'revoke':
            if ($dev === null) {
                return $fail(422, 'This asset has no computer agent.', $cid);
            }
            $reason = '';
            if ($do === 'revoke') {
                $reason = trim((string) ($in['reason'] ?? ''));
                if ($reason === '') {
                    return $fail(422, 'Enter a reason for revoking this device.', $cid);
                }
                $reason = mb_substr($reason, 0, 100);
            }
            if ($do === 'retire' ? $dev['retired'] : ($dev['revoked'] || $dev['retired'])) {
                return $fail(409, $do === 'retire' ? 'This device is already retired.' : 'This device is already ' . ($dev['retired'] ? 'retired' : 'revoked') . '.', $cid);
            }
            $r = rivetAssetLcDevice($rmm, $who, $dev, $do, $reason);
            if (!$r['ok']) {
                return $fail($r['http'], $r['message'], $cid);
            }
            $past = $do === 'retire' ? 'retired' : 'revoked';
            rivetAssetLcHistory($db, $assetId, ucfirst($past), "$who_name $past the computer agent of $name" . ($reason !== '' ? ": $reason" : ''));
            logAction('Asset', 'Device ' . ucfirst($do), "$who_name $past the computer agent of asset $name" . ($reason !== '' ? " ($reason)" : ''), $cid, $assetId);

            return $ok($r['message'] !== '' ? $r['message'] : "Device $past.");
    }

    return $fail(422, 'Unknown action.');
}

/** The user's departments, as enforceClientAccess() decides it, but as a boolean: admins and department 0 always; no user_client_permissions rows = all; otherwise the listed ones. */
function rivetAssetLcClientOk(\mysqli $db, int $userId, bool $isAdmin, int $clientId): bool
{
    if ($isAdmin || $clientId === 0) {
        return true;
    }
    if ($clientId < 0 || $userId <= 0) {
        return false;
    }
    $rows = [];
    $res = mysqli_query($db, 'SELECT client_id FROM user_client_permissions WHERE user_id = ' . $userId);
    while ($res && ($r = mysqli_fetch_row($res))) {
        $rows[] = (int) $r[0];
    }

    return $rows === [] || in_array($clientId, $rows, true);
}
