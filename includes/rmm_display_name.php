<?php

declare(strict_types=1);

/*
 * RMM device "custom name": a display name a technician sets for a device (asset_rmm_links.display_name, DB 2.6.252).
 *
 * It is a DISPLAY name only. It never renames the computer, the hostname stays beside it, and no sync writes it: every vendor / agent
 * sync UPDATE on asset_rmm_links lists its columns explicitly and display_name is not one of them (tests/rmm_display_name.php reads them all
 * to prove it). Clearing the name falls back to the hostname. Pure functions; the connection is passed in.
 */

const RIVET_RMM_DISPLAY_NAME_MAX = 100;

/** The name to show for a device row: its custom name when it has one, else the hostname, else $fallback. */
function rivetRmmDeviceLabel(array $row, string $fallback = ''): string
{
    $custom = trim((string) ($row['display_name'] ?? ''));
    if ($custom !== '') {
        return $custom;
    }
    $host = trim((string) ($row['hostname'] ?? ''));

    return $host !== '' ? $host : $fallback;
}

/** The hostname to print small under the label: only when a custom name is showing and the hostname is a different, non-empty text. */
function rivetRmmDeviceSubLabel(array $row): string
{
    $custom = trim((string) ($row['display_name'] ?? ''));
    $host = trim((string) ($row['hostname'] ?? ''));

    return ($custom !== '' && $host !== '' && strcasecmp($custom, $host) !== 0) ? $host : '';
}

/**
 * Clean a typed custom name. Control and invisible format characters are removed, runs of whitespace become one space, the ends are trimmed.
 * An empty result means "clear it".
 *
 * @return array{ok:bool,value:?string,error:string} value is null to clear; ok=false when the name is too long (it is refused, not cut)
 */
function rivetRmmDisplayNameNormalize(string $raw): array
{
    if (preg_match('//u', $raw) !== 1) {
        return ['ok' => false, 'value' => null, 'error' => 'The name is not valid text.'];
    }
    $v = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $raw);
    $v = trim((string) preg_replace('/\s+/u', ' ', $v));
    if ($v === '') {
        return ['ok' => true, 'value' => null, 'error' => ''];
    }
    $len = function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : strlen($v);
    if ($len > RIVET_RMM_DISPLAY_NAME_MAX) {
        return ['ok' => false, 'value' => null, 'error' => 'A custom name is at most ' . RIVET_RMM_DISPLAY_NAME_MAX . ' characters.'];
    }

    return ['ok' => true, 'value' => $v, 'error' => ''];
}

/** Store (or, with null, clear) a link's custom name. True when the statement ran; the caller has already checked permission and department. */
function rivetRmmDisplayNameSave(\mysqli $db, int $linkId, ?string $value): bool
{
    $st = mysqli_prepare($db, 'UPDATE asset_rmm_links SET display_name = ? WHERE id = ?');
    if (!$st) {
        return false;
    }
    mysqli_stmt_bind_param($st, 'si', $value, $linkId);
    $ok = mysqli_stmt_execute($st);
    mysqli_stmt_close($st);

    return $ok;
}
