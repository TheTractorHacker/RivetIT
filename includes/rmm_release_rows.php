<?php
/*
 * Administration > Endpoint agent > releases: one row per version and ring (every build of it together), saved with one button.
 */

/**
 * @param list<array<string,mixed>> $releases RivetCore's release rows
 * @return list<array{version:string,ring:string,ids:list<int>,builds:list<array<string,mixed>>,pct:?int,active:?int,on:int}> pct and active are null when the builds differ
 */
function rivetReleaseGroups(array $releases): array
{
    $g = [];
    foreach ($releases as $r) {
        $g[$r['version'] . '|' . $r['ring']][] = $r;
    }
    $out = [];
    foreach ($g as $rows) {
        $pcts = array_unique(array_map(static fn (array $r): int => (int) $r['rollout_pct'], $rows));
        $on = count(array_filter($rows, static fn (array $r): bool => (bool) $r['active']));
        $out[] = ['version' => (string) $rows[0]['version'], 'ring' => (string) $rows[0]['ring'], 'ids' => array_map(static fn (array $r): int => (int) $r['release_id'], $rows),
            'builds' => $rows, 'pct' => count($pcts) === 1 ? (int) reset($pcts) : null, 'active' => $on === count($rows) ? 1 : ($on === 0 ? 0 : null), 'on' => $on];
    }
    usort($out, static fn (array $a, array $b): int => version_compare($b['version'], $a['version']) ?: strcmp($b['ring'], $a['ring']));

    return $out;
}

/** What a row showed when the page was drawn: "id:percent:on" for each of its builds. @param list<array<string,mixed>> $builds */
function rivetReleaseSnapshot(array $builds): string
{
    return implode(',', array_map(static fn (array $r): string => (int) $r['release_id'] . ':' . (int) $r['rollout_pct'] . ':' . ($r['active'] ? '1' : '0'), $builds));
}

/**
 * What a submitted table changes. Only what the person changed on the page is written, judged against what the page showed (`was`), never against the database alone:
 * an untouched row is left as the database has it, even if it changed meanwhile. A changed row whose releases are no longer what the page showed is not saved.
 * Turning a row on switches on one release per system and architecture, the newest.
 *
 * @param list<array<string,mixed>> $releases
 * @param array<int|string,mixed> $posted rows of ['was' => "id:pct:on,...", 'pct' => "50"|"", 'active' => "1"|"0"|""]
 * @return array{changes:array<int,array{pct:int,active:bool}>,stale:list<string>}
 */
function rivetReleaseChanges(array $releases, array $posted): array
{
    $byId = [];
    foreach ($releases as $r) {
        $byId[(int) $r['release_id']] = $r;
    }
    $out = ['changes' => [], 'stale' => []];
    foreach ($posted as $row) {
        if (!is_array($row) || !is_string($row['was'] ?? null) || preg_match('/^\d+:\d+:[01](,\d+:\d+:[01])*$/D', $row['was']) !== 1) {
            continue;
        }
        $was = [];
        foreach (explode(',', $row['was']) as $part) {
            [$id, $p, $a] = array_map('intval', explode(':', $part));
            $was[$id] = [$p, $a === 1];
        }
        $shownPct = count(array_unique(array_column($was, 0))) === 1 ? (string) reset($was)[0] : '';
        $ons = array_unique(array_map('intval', array_column($was, 1)));
        $shownActive = count($ons) === 1 ? (string) reset($ons) : '';
        $sentPct = is_string($row['pct'] ?? null) ? $row['pct'] : $shownPct;
        $sentActive = is_string($row['active'] ?? null) ? $row['active'] : $shownActive;
        $pct = $sentPct !== $shownPct && ctype_digit($sentPct) && (int) $sentPct <= 100 ? (int) $sentPct : null;
        $active = $sentActive !== $shownActive && ($sentActive === '0' || $sentActive === '1') ? $sentActive === '1' : null;
        if ($pct === null && $active === null) {
            continue;
        }
        $same = true;
        $label = '';
        foreach ($was as $id => [$p, $a]) {
            $r = $byId[$id] ?? null;
            if ($r === null || (int) $r['rollout_pct'] !== $p || (bool) $r['active'] !== $a) {
                $same = false;
            }
            $label = $r === null ? $label : $r['version'] . ' ' . $r['ring'];
        }
        if (!$same) {
            $out['stale'][] = $label !== '' ? $label : 'a removed release';
            continue;
        }
        $newest = [];
        foreach (array_keys($was) as $id) {
            $k = ($byId[$id]['os'] ?? '') . '|' . ($byId[$id]['arch'] ?? '');
            $newest[$k] = max($newest[$k] ?? 0, $id);
        }
        foreach ($was as $id => [$p, $a]) {
            $newPct = $pct ?? $p;
            $newActive = $active ?? $a;
            if ($active === true) {
                $newActive = in_array($id, $newest, true);
            }
            if ($newPct !== $p || $newActive !== $a) {
                $out['changes'][$id] = ['pct' => $newPct, 'active' => $newActive];
            }
        }
    }

    return $out;
}
