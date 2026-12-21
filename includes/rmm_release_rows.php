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

/**
 * What a submitted table changes. A field left empty ("leave as it is") keeps each build's own value, and a build that would not change is not written.
 *
 * @param list<array<string,mixed>> $releases
 * @param array<int|string,mixed> $posted rows of ['ids' => "1,2", 'pct' => "50"|"", 'active' => "1"|"0"|""]
 * @return array<int,array{pct:int,active:bool}> release id => new values
 */
function rivetReleaseChanges(array $releases, array $posted): array
{
    $byId = [];
    foreach ($releases as $r) {
        $byId[(int) $r['release_id']] = $r;
    }
    $out = [];
    foreach ($posted as $row) {
        if (!is_array($row) || !is_string($row['ids'] ?? null)) {
            continue;
        }
        $pct = is_string($row['pct'] ?? null) && ctype_digit($row['pct']) && (int) $row['pct'] <= 100 ? (int) $row['pct'] : null;
        $active = in_array($row['active'] ?? '', ['0', '1'], true) ? $row['active'] === '1' : null;
        foreach (explode(',', $row['ids']) as $id) {
            $r = $byId[(int) $id] ?? null;
            if ($r === null) {
                continue;
            }
            $newPct = $pct ?? (int) $r['rollout_pct'];
            $newActive = $active ?? (bool) $r['active'];
            if ($newPct !== (int) $r['rollout_pct'] || $newActive !== (bool) $r['active']) {
                $out[(int) $id] = ['pct' => $newPct, 'active' => $newActive];
            }
        }
    }

    return $out;
}
