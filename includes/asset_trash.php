<?php

declare(strict_types=1);

/*
 * The asset Trash: the daily job and the Trash page's read model.
 *
 *  - archived assets (not in the Trash) whose archive is ASSET_TRASH_DAYS old: the agent device is RETIRED through RivetCore;
 *  - assets in the Trash for ASSET_TRASH_DAYS: the agent device is REVOKED through RivetCore, then the asset is deleted for good (the same single DELETE the
 *    "Delete permanently" button uses, dependent rows go with it through the foreign keys).
 *
 * Fail closed: when Core refuses, or remote management is off, nothing is deleted. The reason is stored on the asset (asset_lc_wait, asset_lc_wait_at), the
 * Trash page shows it as "waiting: <reason>" and the job tries that asset again once the calendar day changes. Nothing here depends on a user session, the
 * device calls are injected (rivetAssetTrashDeviceCalls() is the real pair), so rivetAssetTrashRun() can be tested with fakes. Batch-capped, idempotent.
 */

require_once __DIR__ . '/rmm_asset_lifecycle.php';

/** The database's idea of "now" (company local time, like every asset_*_at the app writes). */
function rivetAssetTrashNow(\mysqli $db): string
{
    $r = mysqli_query($db, 'SELECT NOW()');
    $row = $r ? mysqli_fetch_row($r) : null;

    return (string) ($row[0] ?? date('Y-m-d H:i:s'));
}

/** Whole days left before a trashed asset is purged (0 = due now / overdue). */
function rivetAssetTrashDaysLeft(string $trashedAt, string $now): int
{
    $due = (new \DateTimeImmutable($trashedAt))->modify('+' . ASSET_TRASH_DAYS . ' days');
    $secs = $due->getTimestamp() - (new \DateTimeImmutable($now))->getTimestamp();

    return $secs <= 0 ? 0 : (int) ceil($secs / 86400);
}

/**
 * Live devices (not retired, not revoked) of an asset.
 *
 * @return list<array{device_id:int,client_id:int,hostname:string}>
 */
function rivetAssetTrashLiveDevices(\mysqli $db, int $assetId): array
{
    $out = [];
    $res = mysqli_query($db, 'SELECT device_id, client_id, hostname FROM endpoint_agent_devices WHERE asset_id = ' . $assetId . ' AND retired_at IS NULL AND revoked_at IS NULL ORDER BY device_id');
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $out[] = ['device_id' => (int) $r['device_id'], 'client_id' => (int) $r['client_id'], 'hostname' => (string) $r['hostname']];
    }

    return $out;
}

/**
 * Archived assets (not in the Trash) whose archive is old enough and that still have a live device, not tried yet today.
 *
 * @return list<array{asset_id:int,asset_name:string,asset_client_id:int}>
 */
function rivetAssetTrashDueRetire(\mysqli $db, string $now, int $limit = 100): array
{
    $stmt = mysqli_prepare($db, 'SELECT a.asset_id, a.asset_name, a.asset_client_id FROM assets a
        WHERE a.asset_archived_at IS NOT NULL AND a.asset_trashed_at IS NULL AND a.asset_archived_at <= DATE_SUB(?, INTERVAL ' . ASSET_TRASH_DAYS . ' DAY)
          AND (a.asset_lc_wait_at IS NULL OR a.asset_lc_wait_at < DATE(?))
          AND EXISTS (SELECT 1 FROM endpoint_agent_devices d WHERE d.asset_id = a.asset_id AND d.retired_at IS NULL AND d.revoked_at IS NULL)
        ORDER BY a.asset_archived_at, a.asset_id LIMIT ?');
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'ssi', $now, $now, $limit);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $rows[] = ['asset_id' => (int) $r['asset_id'], 'asset_name' => (string) $r['asset_name'], 'asset_client_id' => (int) $r['asset_client_id']];
    }
    mysqli_stmt_close($stmt);

    return $rows;
}

/**
 * Assets in the Trash for long enough, not tried yet today (an asset without a device is due too: it is just deleted).
 *
 * @return list<array{asset_id:int,asset_name:string,asset_client_id:int}>
 */
function rivetAssetTrashDuePurge(\mysqli $db, string $now, int $limit = 100): array
{
    $stmt = mysqli_prepare($db, 'SELECT a.asset_id, a.asset_name, a.asset_client_id FROM assets a
        WHERE a.asset_trashed_at IS NOT NULL AND a.asset_trashed_at <= DATE_SUB(?, INTERVAL ' . ASSET_TRASH_DAYS . ' DAY)
          AND (a.asset_lc_wait_at IS NULL OR a.asset_lc_wait_at < DATE(?))
        ORDER BY a.asset_trashed_at, a.asset_id LIMIT ?');
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, 'ssi', $now, $now, $limit);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $rows[] = ['asset_id' => (int) $r['asset_id'], 'asset_name' => (string) $r['asset_name'], 'asset_client_id' => (int) $r['asset_client_id']];
    }
    mysqli_stmt_close($stmt);

    return $rows;
}

/** Remember why the job could not finish this asset (the Trash page shows it; the job tries again on the next calendar day). */
function rivetAssetTrashWait(\mysqli $db, int $assetId, string $reason, string $now): void
{
    $reason = mb_substr(trim($reason) !== '' ? trim($reason) : 'Core refused', 0, 255);
    $stmt = mysqli_prepare($db, 'UPDATE assets SET asset_lc_wait = ?, asset_lc_wait_at = ?, asset_updated_at = asset_updated_at WHERE asset_id = ?');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'ssi', $reason, $now, $assetId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

/**
 * The real device calls, through RivetCore's DeviceService as the system (user 0). Each returns [ok, message]; "already retired / revoked" counts as done.
 * With remote management off both refuse (fail closed) and say so.
 *
 * @return array{0:callable(int):array{ok:bool,message:string},1:callable(int,string):array{ok:bool,message:string}}
 */
function rivetAssetTrashDeviceCalls(?\RivetCore\Rmm\RmmModule $rmm): array
{
    $off = static fn (): array => ['ok' => false, 'message' => 'Remote management is turned off, so the computer agent cannot be changed. Turn it on and it is handled on the next daily run.'];
    if ($rmm === null || !$rmm->enabled()) {
        return [$off, static fn (int $id, string $reason): array => $off()];
    }
    $svc = $rmm->deviceService();
    $state = static function (int $id) use ($rmm): ?array {
        return $rmm->devices()->find($id);
    };

    return [
        static function (int $id) use ($svc, $state): array {
            try {
                $ok = $svc->retire($id, 0);
                $d = $state($id);

                return $ok || ($d !== null && $d['retired_at'] !== null) ? ['ok' => true, 'message' => ''] : ['ok' => false, 'message' => 'Core did not retire the device (not found).'];
            } catch (\Throwable $e) {
                return ['ok' => false, 'message' => 'Core error: ' . $e->getMessage()];
            }
        },
        static function (int $id, string $reason) use ($svc, $state): array {
            try {
                $ok = $svc->revoke($id, $reason, 0);
                $d = $state($id);

                return $ok || ($d !== null && ($d['revoked_at'] !== null || $d['retired_at'] !== null)) ? ['ok' => true, 'message' => ''] : ['ok' => false, 'message' => 'Core did not revoke the device (not found).'];
            } catch (\Throwable $e) {
                return ['ok' => false, 'message' => 'Core error: ' . $e->getMessage()];
            }
        },
    ];
}

/**
 * One run of the daily job. $retire(device_id) and $revoke(device_id, reason) return ['ok'=>bool,'message'=>string]; $now defaults to the database's NOW().
 * The batch cap applies to each of the two passes. Returns what it did.
 *
 * @param callable(int):array{ok:bool,message:string} $retire
 * @param callable(int,string):array{ok:bool,message:string} $revoke
 * @return array{retired:int,purged:int,waiting:int,checked:int}
 */
function rivetAssetTrashRun(\mysqli $db, callable $retire, callable $revoke, ?string $now = null, int $limit = 100): array
{
    $now ??= rivetAssetTrashNow($db);
    $limit = max(1, min(1000, $limit));
    $out = ['retired' => 0, 'purged' => 0, 'waiting' => 0, 'checked' => 0];

    foreach (rivetAssetTrashDueRetire($db, $now, $limit) as $a) {
        $out['checked']++;
        $failed = null;
        $did = 0;
        foreach (rivetAssetTrashLiveDevices($db, $a['asset_id']) as $dev) {
            $r = $retire($dev['device_id']);
            if (!$r['ok']) {
                $failed = $r['message'];
                break;
            }
            $did++;
        }
        if ($failed !== null) {
            $out['waiting']++;
            rivetAssetTrashWait($db, $a['asset_id'], $failed, $now);
            logApp('Asset Trash', 'warning', "Asset #{$a['asset_id']} ({$a['asset_name']}): archived " . ASSET_TRASH_DAYS . " days, device not retired: $failed");
            continue;
        }
        mysqli_query($db, 'UPDATE assets SET asset_lc_wait = NULL, asset_lc_wait_at = NULL, asset_updated_at = asset_updated_at WHERE asset_id = ' . $a['asset_id']);
        if ($did > 0) {
            $out['retired']++;
            $text = 'Computer agent retired automatically: the asset has been archived for ' . ASSET_TRASH_DAYS . ' days';
            rivetAssetLcHistory($db, $a['asset_id'], 'Retired', $text);
            logAction('Asset', 'Device Retire (auto)', "$text: asset {$a['asset_name']}", $a['asset_client_id'], $a['asset_id']);
        }
    }

    foreach (rivetAssetTrashDuePurge($db, $now, $limit) as $a) {
        $out['checked']++;
        $failed = null;
        foreach (rivetAssetTrashLiveDevices($db, $a['asset_id']) as $dev) {
            $r = $revoke($dev['device_id'], 'asset in trash for ' . ASSET_TRASH_DAYS . ' days');
            if (!$r['ok']) {
                $failed = $r['message'];
                break;
            }
        }
        if ($failed !== null) {
            $out['waiting']++;
            rivetAssetTrashWait($db, $a['asset_id'], $failed, $now);
            logApp('Asset Trash', 'warning', "Asset #{$a['asset_id']} ({$a['asset_name']}): in the Trash " . ASSET_TRASH_DAYS . " days, not deleted because the device could not be revoked: $failed");
            continue;
        }
        if (rivetAssetLcDeleteRow($db, $a['asset_id'])) {
            $out['purged']++;
            logAction('Asset', 'Delete (auto)', "Asset {$a['asset_name']} deleted permanently: in the Trash for " . ASSET_TRASH_DAYS . ' days', $a['asset_client_id'], $a['asset_id']);
        }
    }

    return $out;
}

/**
 * The Trash page's rows, scoped to the user's departments.
 *
 * @return list<array<string,mixed>>
 */
function rivetAssetTrashList(\mysqli $db, int $userId, bool $isAdmin, string $now): array
{
    $rows = [];
    $res = mysqli_query($db, "SELECT a.asset_id, a.asset_name, a.asset_type, a.asset_client_id, a.asset_trashed_at, a.asset_lc_wait, a.asset_lc_wait_at,
            c.client_name,
            (SELECT h.asset_history_description FROM asset_history h WHERE h.asset_history_asset_id = a.asset_id AND h.asset_history_status = 'Trashed' ORDER BY h.asset_history_id DESC LIMIT 1) AS trash_history,
            (SELECT d.hostname FROM endpoint_agent_devices d WHERE d.asset_id = a.asset_id ORDER BY d.device_id LIMIT 1) AS hostname,
            (SELECT IF(d.retired_at IS NOT NULL, 'retired', IF(d.revoked_at IS NOT NULL, 'revoked', 'live')) FROM endpoint_agent_devices d WHERE d.asset_id = a.asset_id ORDER BY d.device_id LIMIT 1) AS device_state
        FROM assets a LEFT JOIN clients c ON c.client_id = a.asset_client_id
        WHERE a.asset_trashed_at IS NOT NULL ORDER BY a.asset_trashed_at DESC, a.asset_id DESC");
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        if (!rivetAssetLcClientOk($db, $userId, $isAdmin, (int) $r['asset_client_id'])) {
            continue;
        }
        $r['days_left'] = rivetAssetTrashDaysLeft((string) $r['asset_trashed_at'], $now);
        // asset_history text is "<who> moved <name> to the Trash"; the part before " moved <name> to the Trash" is who.
        $tail = ' moved ' . $r['asset_name'] . ' to the Trash';
        $h = (string) ($r['trash_history'] ?? '');
        $r['trashed_by'] = $h !== '' && str_ends_with($h, $tail) ? substr($h, 0, -strlen($tail)) : '';
        $rows[] = $r;
    }

    return $rows;
}
