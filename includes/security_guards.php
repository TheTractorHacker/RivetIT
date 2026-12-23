<?php
/*
 * Small rules of the Security pages, kept apart so they can be tested: which departments a posted id may name, the detections read, and which deployment buttons apply.
 */

/** Core's sentences say "client"; in this edition they are departments, so nobody here reads the other word. */
function rivetSecWording(string $text): string
{
    return (string) preg_replace_callback('/\b([Cc])lient(s?)\b/', static fn (array $m): string => ($m[1] === 'C' ? 'Department' : 'department') . $m[2], $text);
}

/** True when `$clientId` is "no department chosen" (0) or one of the departments the person may see. @param array<int,string> $visible id => name */
function rivetSecClientVisible(array $visible, int $clientId): bool
{
    return $clientId === 0 || array_key_exists($clientId, $visible);
}

/**
 * Every detection of the given departments with one of the statuses, read in pages so none is pushed out by newer findings of other kinds.
 * RivetCore's list has no kind filter yet; switch to it when it does.
 *
 * @param list<int> $clientIds departments already checked for view access
 * @param list<string> $kinds
 * @param list<string> $statuses
 * @return array{items:list<array<string,mixed>>,capped:bool}
 */
function rivetSecDetections(\mysqli $mysqli, array $clientIds, array $kinds, array $statuses, int $max = 5000, int $page = 500): array
{
    $out = ['items' => [], 'capped' => false];
    $ids = implode(',', array_map('intval', $clientIds));
    if ($ids === '' || $kinds === [] || $statuses === []) {
        return $out;
    }
    $quote = static fn (array $v): string => implode(',', array_map(static fn (string $s): string => "'" . mysqli_real_escape_string($mysqli, $s) . "'", $v));
    $utc = static fn (?string $t): ?string => $t === null || $t === '' ? null : str_replace(' ', 'T', substr($t, 0, 19)) . 'Z';
    $last = PHP_INT_MAX;
    while (true) {
        $r = mysqli_query($mysqli, "SELECT id, client_id, device_id, provider, severity, kind, title, ref_url, status, first_seen, last_seen FROM security_finding
            WHERE client_id IN ($ids) AND kind IN (" . $quote($kinds) . ') AND status IN (' . $quote($statuses) . ") AND suspended_at IS NULL AND id < $last ORDER BY id DESC LIMIT " . max(1, $page));   // hidden findings (Core 0075) are not listed
        if (!$r) {
            $out['capped'] = true;   // an incomplete read is never shown as a complete list

            return $out;
        }
        $n = 0;
        while ($x = mysqli_fetch_assoc($r)) {
            ++$n;
            $last = (int) $x['id'];
            if (count($out['items']) >= $max) {
                $out['capped'] = true;

                return $out;
            }
            $out['items'][] = ['id' => (int) $x['id'], 'client_id' => (int) $x['client_id'], 'device_id' => $x['device_id'] === null ? null : (int) $x['device_id'], 'provider' => (string) $x['provider'],
                'severity' => (string) $x['severity'], 'kind' => (string) $x['kind'], 'title' => (string) $x['title'], 'ref' => (string) $x['ref_url'], 'status' => (string) $x['status'],
                'first_seen' => $utc($x['first_seen']), 'last_seen' => $utc($x['last_seen'])];
        }
        if ($n < max(1, $page)) {
            return $out;
        }
    }
}

/** What to say after Start, from the state Core put the deployment in: only a queued one has started. */
function rivetSecStartMessage(string $state): string
{
    return match ($state) {
        'awaiting_approval' => 'Nothing was sent: the deployment is waiting for the revision to be approved. Start it again afterwards.',
        'scheduled' => 'Scheduled. It starts at its planned time.',
        default => 'Deployment started.',
    };
}

/**
 * The buttons a deployment offers, following RivetCore: Start for a draft or one awaiting approval, Promote while test computers are done and others wait, Cancel until it ends,
 * Retry for a failed or offline computer of a started deployment, Roll back for a successful one that ran a revision before.
 *
 * @param list<array<string,mixed>> $devices
 * @return array{deployment:list<string>,devices:array<int,list<string>>}
 */
function rivetSecDeploymentActions(string $state, array $devices): array
{
    $dep = [];
    if ($state === 'draft' || $state === 'awaiting_approval') {
        $dep[] = 'start';
    }
    if (in_array($state, ['successful', 'applying', 'verifying', 'queued', 'downloading', 'validating'], true)
        && array_filter($devices, static fn (array $x): bool => ($x['wave'] ?? '') === 'main' && ($x['state'] ?? '') === 'draft') !== []) {
        $dep[] = 'promote';
    }
    if (!in_array($state, ['successful', 'failed', 'rolled_back', 'canceled'], true)) {
        $dep[] = 'cancel';
    }
    $per = [];
    foreach ($devices as $x) {
        $a = [];
        $s = (string) ($x['state'] ?? '');
        if (($s === 'failed' || $s === 'offline') && !in_array($state, ['draft', 'awaiting_approval', 'scheduled', 'canceled'], true)) {
            $a[] = 'retry';
        }
        if ($s === 'successful' && ($x['previous_revision_id'] ?? null) !== null) {
            $a[] = 'rollback';
        }
        $per[(int) ($x['device_id'] ?? 0)] = $a;
    }

    return ['deployment' => $dep, 'devices' => $per];
}
