<?php

use RivetCore\Security\ClamAv\FindingDetailStore;
use RivetCore\Security\ClamAv\FindingOutcome;

/**
 * What the Security pages can honestly say about their own data: whether the scheduled work can run at all (and which switch stops it), what state the
 * company-wide Wazuh connection is in, and how many computers cannot report ClamAV yet. Every read is guarded: a database without the tables says nothing.
 */

/** A first value of a query, or null when the query fails (a table that is not there yet). */
function rivetSecScalar(\mysqli $mysqli, string $sql): ?string
{
    try {
        $r = mysqli_query($mysqli, $sql);
        $row = $r ? mysqli_fetch_row($r) : null;

        return $row ? ($row[0] === null ? null : (string) $row[0]) : null;
    } catch (\Throwable) {
        return null;
    }
}

/**
 * Why the scheduled Security work is not running, in plain words; empty when nothing stops it. The work runs from cron/cron.php through the endpoint agent's housekeeping.
 *
 * @param list<string> $features the feature switches this page depends on, e.g. ['wazuh']
 * @return list<string>
 */
function rivetSecSchedulerStops(\mysqli $mysqli, array $features = []): array
{
    $stops = [];
    if ((int) rivetSecScalar($mysqli, 'SELECT config_enable_cron FROM settings WHERE company_id = 1') !== 1) {
        $stops[] = 'Cron is switched off (Administration > Settings > Cron).';
    } else {
        $age = rivetSecScalar($mysqli, "SELECT TIMESTAMPDIFF(MINUTE, MAX(app_log_created_at), NOW()) FROM app_logs WHERE app_log_category = 'Cron' AND app_log_details = 'Cron executed successfully'");
        if ($age === null || (int) $age > 30) {
            $stops[] = 'cron.php has ' . ($age === null ? 'never finished successfully' : 'not finished successfully for ' . ((int) $age < 120 ? (int) $age . ' minutes' : ((int) $age < 2880 ? intdiv((int) $age, 60) . ' hours' : intdiv((int) $age, 1440) . ' days'))) . ' (Administration > Settings > Cron).';
        }
    }
    try {
        $settings = rivetRmmModule($mysqli)->settings();
        if ((int) ($settings->get()['enabled'] ?? 0) !== 1) {
            $stops[] = 'The endpoint agent is switched off (Administration > Endpoint agent).';
        }
        $names = ['security_config' => 'Security', 'security_providers' => 'Security providers', 'wazuh' => 'Wazuh', 'clamav' => 'ClamAV'];
        foreach (array_merge(['security_config'], $features) as $f) {
            if (!$settings->featureOn($f)) {
                $stops[] = 'The ' . ($names[$f] ?? $f) . ' switch is off (Administration > Endpoint agent).';
            }
        }
    } catch (\Throwable $e) {
        error_log('Security scheduler state: ' . get_class($e));
    }

    return $stops;
}

/** The warning box for stopped scheduled work, or '' when it runs. */
function rivetSecSchedulerNotice(\mysqli $mysqli, array $features = []): string
{
    $stops = rivetSecSchedulerStops($mysqli, $features);
    if ($stops === []) {
        return '';
    }

    return '<div class="alert alert-warning" role="status"><strong>Scheduled checks are not running.</strong><ul class="mb-0 ps-3">'
        . implode('', array_map(static fn (string $s): string => '<li>' . rmmH($s) . '</li>', $stops)) . '</ul></div>';
}

/**
 * The company-wide Wazuh connection in one of: not configured, switched off, never checked, connected but never synced, connected, degraded, down.
 * `$health` is the health row Core stored (or null); `$synced` says whether a sync has ever run.
 *
 * @param array<string,mixed>|null $health
 * @return array{key:string,tone:string,label:string,text:string}
 */
function rivetSecWazuhState(\mysqli $mysqli, ?array $health, bool $synced): array
{
    $enabled = rivetSecScalar($mysqli, "SELECT enabled FROM security_integration WHERE client_id = 0 AND provider = 'wazuh' LIMIT 1");
    $msg = rivetSecWording(trim((string) ($health['message'] ?? '')));
    if ($enabled === null) {
        return ['key' => 'none', 'tone' => 'off', 'label' => 'Not configured', 'text' => ''];
    }
    if ((int) $enabled !== 1) {
        return ['key' => 'off', 'tone' => 'warn', 'label' => 'Switched off', 'text' => 'The connection is saved but switched off.'];
    }
    $status = (string) ($health['status'] ?? '');
    if ($status === 'down') {
        return ['key' => 'down', 'tone' => 'crit', 'label' => 'Down', 'text' => $msg !== '' ? $msg : 'The manager did not answer.'];
    }
    if ($status === 'degraded') {
        return ['key' => 'degraded', 'tone' => 'warn', 'label' => 'Degraded', 'text' => $msg];
    }
    if ($status === 'ok') {
        return $synced ? ['key' => 'ok', 'tone' => 'ok', 'label' => 'Connected', 'text' => $msg]
            : ['key' => 'unsynced', 'tone' => 'warn', 'label' => 'Connected, not synced yet', 'text' => 'The manager answers; its agents have not been matched to computers yet.'];
    }

    return ['key' => 'configured', 'tone' => 'off', 'label' => 'Configured, not checked yet', 'text' => $msg !== '' ? $msg : 'No check has run since it was saved.'];
}

/** True once the agents have been synced at least once: by the scheduler (its run slot) or by Sync now. */
function rivetSecWazuhSynced(\mysqli $mysqli): bool
{
    return rivetSecScalar($mysqli, "SELECT 1 FROM security_job_run WHERE name = 'wazuh_sync' LIMIT 1") !== null
        || rivetSecScalar($mysqli, "SELECT 1 FROM security_wazuh_link LIMIT 1") !== null
        || (function_exists('rivetSecSyncLast') && rivetSecSyncLast() !== null);
}

/**
 * Computers that cannot report ClamAV because their agent did not announce `clamav:status` (an agent older than the ClamAV support).
 *
 * @param list<int> $clientIds the departments the person may see
 */
function rivetSecAgentsNeedingUpdate(\mysqli $mysqli, array $clientIds): int
{
    $ids = implode(',', array_map('intval', $clientIds));
    if ($ids === '') {
        return 0;
    }

    return (int) rivetSecScalar($mysqli, "SELECT COUNT(*) FROM endpoint_agent_devices d WHERE d.client_id IN ($ids) AND d.revoked_at IS NULL AND d.retired_at IS NULL AND d.link_state <> 'panel'
        AND NOT EXISTS (SELECT 1 FROM rmm_device_state r WHERE r.device_id = d.device_id AND r.capabilities_json LIKE '%\"clamav:status\"%')");
}

const RIVET_SEC_SIGNATURES_STALE = 259200;   // seconds: 3 days

/**
 * Which of five groups a computer is in for ClamAV: healthy, problem (installed, but not reporting ok or with signatures over 3 days old), missing (answered: not installed),
 * unchecked (can answer, never did) or update (its agent cannot report ClamAV). Each computer is in exactly one.
 *
 * @param bool $reported the computer has answered a ClamAV check
 */
function rivetSecClamavBucket(bool $reported, ?string $version, ?string $health, bool $agentCanReport, ?int $signatureAge = null): string
{
    if ($reported && $version !== null && $version !== '') {
        // a scanner with old signatures is not healthy (the same 3 days as the MSP edition)
        return $health === 'ok' && ($signatureAge === null || $signatureAge <= RIVET_SEC_SIGNATURES_STALE) ? 'healthy' : 'problem';
    }
    if ($reported) {
        return 'missing';
    }

    return $agentCanReport ? 'unchecked' : 'update';
}

/**
 * The same numbers for every place that shows them. `installed` is healthy plus problem, out of `total` computers.
 *
 * @param list<int> $clientIds the departments the person may see
 * @return array{total:int,installed:int,healthy:int,problem:int,missing:int,unchecked:int,update:int}
 */
function rivetSecClamavBreakdown(\mysqli $mysqli, array $clientIds): array
{
    $out = ['total' => 0, 'installed' => 0, 'healthy' => 0, 'problem' => 0, 'missing' => 0, 'unchecked' => 0, 'update' => 0];
    $ids = implode(',', array_map('intval', $clientIds));
    if ($ids === '') {
        return $out;
    }
    try {
        $r = mysqli_query($mysqli, "SELECT s.device_id IS NOT NULL AS reported, s.installed_version, s.service_health, TIMESTAMPDIFF(SECOND, s.signatures_updated_at, UTC_TIMESTAMP()) AS sig_age,
                EXISTS (SELECT 1 FROM rmm_device_state c WHERE c.device_id = d.device_id AND c.capabilities_json LIKE '%\"clamav:status\"%') AS can_report
            FROM endpoint_agent_devices d LEFT JOIN security_device_state s ON s.device_id = d.device_id AND s.client_id = d.client_id AND s.provider = 'clamav'
            WHERE d.client_id IN ($ids) AND d.revoked_at IS NULL AND d.retired_at IS NULL AND d.link_state <> 'panel'");
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            ++$out['total'];
            ++$out[rivetSecClamavBucket((bool) $row['reported'], $row['installed_version'], $row['service_health'], (bool) $row['can_report'], $row['sig_age'] === null ? null : (int) $row['sig_age'])];
        }
    } catch (\Throwable) {
        return $out;
    }
    $out['installed'] = $out['healthy'] + $out['problem'];

    return $out;
}

/** The headline and the groups, as one line of text. */
function rivetSecClamavLine(array $b, bool $admin): string
{
    if ($b['total'] === 0) {
        return '<p class="mb-3 text-muted">No computers are enrolled yet.</p>';
    }
    $parts = [];
    foreach (['healthy' => 'healthy', 'problem' => 'installed with a problem', 'missing' => 'not installed', 'unchecked' => 'never checked', 'update' => 'need an agent update'] as $k => $label) {
        if ($b[$k] > 0) {
            $parts[] = $b[$k] . ' ' . ($k === 'update' && $b[$k] === 1 ? 'needs an agent update' : $label);
        }
    }

    return '<p class="mb-3"><strong>ClamAV is installed on ' . $b['installed'] . ' of ' . $b['total'] . ' computers.</strong> <span class="text-muted">' . rmmH(implode(' · ', $parts)) . '</span>'
        . ($admin && $b['update'] > 0 ? ' <a href="/admin/settings_endpoint_agent.php#tab-updates">Agent builds</a>' : '') . '</p>';
}

/** The five groups and their words, for the State filter and each row. */
const RIVET_SEC_CLAMAV_STATES = ['healthy' => 'Healthy', 'problem' => 'Installed with a problem', 'missing' => 'Not installed', 'unchecked' => 'Never checked', 'update' => 'Needs agent update'];

/**
 * What each computer's agent says it can do for ClamAV.
 *
 * @param list<int> $deviceIds
 * @return array<int,array{status:bool,scan:bool,quarantine:bool}> devices that announced nothing are absent
 */
function rivetSecClamavCapabilities(\mysqli $mysqli, array $deviceIds): array
{
    $out = [];
    try {
        foreach (array_chunk(array_values(array_filter(array_map('intval', $deviceIds))), 500) as $chunk) {
            $r = mysqli_query($mysqli, 'SELECT device_id, capabilities_json FROM rmm_device_state WHERE device_id IN (' . implode(',', $chunk) . ')');
            while ($r && ($row = mysqli_fetch_assoc($r))) {
                $c = (string) $row['capabilities_json'];
                $out[(int) $row['device_id']] = ['status' => str_contains($c, '"clamav:status"'), 'scan' => str_contains($c, '"clamav:scan"'), 'quarantine' => str_contains($c, '"clamav:quarantine"')];
            }
        }
    } catch (\Throwable) {
        return $out;
    }

    return $out;
}

/**
 * One row of the ClamAV list: its group (the same rule as the counts) and which actions make sense.
 *
 * @param array<string,mixed> $d a row of rivetSecClamavView
 * @param array{status:bool,scan:bool} $can
 * @return array{state:string,check:bool,scan:bool}
 */
function rivetSecClamavRow(array $d, array $can): array
{
    $state = rivetSecClamavBucket((bool) $d['reported'], $d['version'] === null ? null : (string) $d['version'], (string) $d['health'], $can['status'], $d['sig_age'] === null ? null : (int) $d['sig_age']);

    return ['state' => $state, 'check' => $can['status'], 'scan' => $can['scan'] && ($state === 'healthy' || $state === 'problem')];
}

/**
 * Why an agent job ended badly, in one line: Core's reason code in words, else the last line it printed, else its exit code. '' for a job that did not fail.
 *
 * @param array{state?:?string,reason?:?string,output?:?string,exit_code?:int|string|null} $job
 */
function rivetSecJobReason(array $job): string
{
    if (!in_array((string) ($job['state'] ?? ''), ['failed', 'timed_out', 'refused', 'expired', 'cancelled'], true)) {
        return '';
    }
    $reason = trim((string) ($job['reason'] ?? ''));
    if ($reason !== '') {
        return ucfirst(str_replace('_', ' ', $reason));
    }
    $output = trim((string) ($job['output'] ?? ''));
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $output) ?: []), static fn (string $l): bool => $l !== ''));
    if ($lines !== []) {
        $last = (string) end($lines);
        // ClamAV and configuration jobs report JSON: say its error or detail, never a piece of the JSON itself
        $json = json_decode($output, true) ?? json_decode($last, true);
        if (is_array($json)) {
            foreach (['error', 'detail', 'message', 'reason'] as $k) {
                $v = is_array($json[$k] ?? null) ? ($json[$k]['message'] ?? $json[$k]['detail'] ?? null) : ($json[$k] ?? null);
                if (is_string($v) && trim($v) !== '') {
                    return mb_substr(rivetSecReasonWords(trim($v)), 0, 300);
                }
            }

            return 'No reason was reported.';
        }
        if (preg_match('/^[{}\[\]"]|[{},\[]$/', $last) === 1) {
            return 'No reason was reported.';   // cut-off or pretty-printed JSON
        }

        return mb_substr($last, 0, 160);
    }

    return !isset($job['exit_code']) ? 'No reason was reported.' : 'Ended with exit code ' . (int) $job['exit_code'] . '.';
}

/** A ClamAV reason code Core has words for (for example `restore_incomplete`) as Core's sentence; any other text as it is. */
function rivetSecReasonWords(string $text): string
{
    if (preg_match('/^[a-z0-9]+(_[a-z0-9]+)+$/D', $text) !== 1 || !class_exists(\RivetCore\Security\ClamAv\FindingOutcome::class)) {
        return $text;
    }
    $words = \RivetCore\Security\ClamAv\FindingOutcome::reasonText($text);

    return str_contains($words, '"' . $text . '"') && str_starts_with($words, 'the device reported') ? $text : ucfirst($words);
}

/** The reasons for the listed jobs (their ids come from Core's history, which has already checked access). @param list<string> $jobIds @return array<string,string> */
function rivetSecJobReasons(\mysqli $mysqli, array $jobIds): array
{
    $ids = array_values(array_filter($jobIds, static fn (string $i): bool => preg_match('/^[A-Za-z0-9-]{1,36}$/D', $i) === 1));
    $out = [];
    try {
        foreach (array_chunk($ids, 200) as $chunk) {
            $r = mysqli_query($mysqli, "SELECT job_id, state, reason, RIGHT(output, 20000) AS output, exit_code FROM endpoint_agent_jobs WHERE job_id IN ('" . implode("','", $chunk) . "')");
            while ($r && ($row = mysqli_fetch_assoc($r))) {
                $out[(string) $row['job_id']] = rivetSecJobReason($row);
            }
        }
    } catch (\Throwable) {
        return $out;
    }

    return $out;
}

/** Names of the given users, for "Published by". @param list<int> $ids @return array<int,string> */
function rivetSecUserNames(\mysqli $mysqli, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $r = mysqli_query($mysqli, 'SELECT user_id, user_name FROM users WHERE user_id IN (' . implode(',', $chunk) . ')');
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            $out[(int) $row['user_id']] = (string) $row['user_name'];
        }
    }

    return $out;
}

/**
 * A company-wide connection is one connection: Core keeps a health row per department it serves, shown here as one row with the worst state.
 *
 * @param list<array<string,mixed>> $providers Core's health rows
 * @param list<string> $global providers connected company-wide
 * @param array<string,list<int>> $own provider => departments with a connection of their own: those keep their row
 * @return list<array<string,mixed>> the collapsed rows have client_id 0
 */
function rivetSecOneRowPerConnection(array $providers, array $global, array $own = []): array
{
    $rank = ['down' => 3, 'degraded' => 2, 'unknown' => 1, 'ok' => 0];
    $out = [];
    $merged = [];
    foreach ($providers as $p) {
        $name = (string) ($p['provider'] ?? '');
        if (!in_array($name, $global, true) || in_array((int) ($p['client_id'] ?? 0), $own[$name] ?? [], true)) {
            $out[] = $p;
            continue;
        }
        if (!isset($merged[$name]) || ($rank[(string) ($p['status'] ?? 'unknown')] ?? 1) > ($rank[(string) ($merged[$name]['status'] ?? 'unknown')] ?? 1)) {
            $merged[$name] = ['client_id' => 0] + $p;
            $merged[$name]['client_id'] = 0;
        }
    }

    return array_merge(array_values($merged), $out);
}

/** Severity in words a person can act on. */
function rivetSecSeverityWords(string $severity): string
{
    return match ($severity) { 'critical' => 'Critical: deal with it today', 'high' => 'High: deal with it soon', 'medium' => 'Medium: plan a fix', 'low' => 'Low: fix when convenient', default => 'For information' };
}

/** The kinds that are a detection (a file or activity found), not a weakness. */
const RIVET_SEC_DETECTION_KINDS = ['threat', 'malware', 'virus', 'detection', 'intrusion'];

/**
 * What RivetCore says about one ClamAV finding, asked here once per request: whether its file can be quarantined (`block` null = yes, else Core's
 * reason code), how far the detection is proven (`mark`) and what became of the last attempt (`outcome`, a sentence or ''). Nothing of this is
 * judged by the edition. A finding that cannot be read is blocked and unverified, never better.
 *
 * @param array<string,mixed> $x a finding row (id, client_id, device_id, provider)
 * @return array{block:?string,mark:string,outcome:string}
 */
function rivetSecClamavFacts(array $x): array
{
    static $known = [];
    if (($x['provider'] ?? '') !== 'clamav') {
        return ['block' => FindingOutcome::BLOCK_NOT_CLAMAV, 'mark' => '', 'outcome' => ''];
    }
    $id = (int) ($x['id'] ?? 0);
    if (isset($known[$id])) {
        return $known[$id];
    }
    $out = ['block' => 'unknown', 'mark' => FindingOutcome::MARK_UNVERIFIED, 'outcome' => ''];
    try {
        $m = rivetRmmModule();
        $client = (int) ($x['client_id'] ?? 0);
        $f = $m->securityFindings()->get((int) ($GLOBALS['session_user_id'] ?? 0), $client, $id);
        if ($f !== null) {
            $clamav = $m->clamAv();
            $device = (int) ($x['device_id'] ?? 0) > 0 ? $m->devices()->find((int) $x['device_id']) : null;
            $detail = (new FindingDetailStore($m->sql()))->read($client, $id);
            $out = [
                'block' => $device === null ? FindingOutcome::BLOCK_NOT_CLAMAV : $clamav->canQuarantine($device, $f),
                'mark' => $clamav->findingMark($f),
                'outcome' => $detail === null || $detail->outcome === '' ? '' : FindingOutcome::describe($detail->outcome, $detail->reason, $detail->linksRemaining),
            ];
        }
    } catch (\Throwable $e) {
        error_log('ClamAV finding facts failed: ' . get_class($e));
    }

    return $known[$id] = $out;
}

/** The kind of the finding that says a scan's result was lost: it names no file, so only another scan helps. */
const RIVET_SEC_RESULT_LOST = 'scan_result_lost';

/** The next step for a finding. $block: Core's reason against quarantine (null: it can be quarantined). */
function rivetSecNextStep(string $provider, string $kind, ?string $block = 'unknown'): string
{
    if ($kind === RIVET_SEC_RESULT_LOST) {
        return 'A ClamAV scan result could not be saved. Scan this computer again.';
    }
    if (in_array($kind, RIVET_SEC_DETECTION_KINDS, true)) {
        if ($provider !== 'clamav') {
            return 'Check the computer for the activity named here, then acknowledge or resolve it.';
        }
        $byHand = 'Look at the file on the computer and remove it by hand if it is not wanted.';

        return match ($block) {
            null => 'Quarantine the file from Actions if it is still there, then scan the computer again.',
            FindingOutcome::BLOCK_AGENT_UPDATE => FindingOutcome::blockText($block) . ' Until then: ' . lcfirst($byHand),
            FindingOutcome::BLOCK_UNLISTED => FindingOutcome::blockText($block) . ' Scan this computer again.',
            FindingOutcome::BLOCK_UNREADABLE_ENTRY => FindingOutcome::blockText($block),
            default => 'Scan the computer again. ' . $byHand,
        };
    }
    if (str_contains($kind, 'vulnerab')) {
        return 'Update or remove the affected program; the finding clears at a later check.';
    }
    if (str_contains($kind, 'config') || str_contains($kind, 'sca') || str_contains($kind, 'compliance')) {
        return 'Change the setting on the computer; the finding clears at a later check.';
    }
    if (str_contains($kind, 'file') || str_contains($kind, 'integrity')) {
        return 'Confirm the change was expected. If it was, acknowledge it; if not, treat the computer as suspect.';
    }

    return 'Open it in the tool for the details, then acknowledge, resolve or ignore it.';
}

/**
 * What the finding details need from the app's own tables, for all rows at once (one query each, never one per row). Owners need the right to see contacts and
 * a contact of a department the person may see; tickets need the right to see tickets.
 *
 * @param list<array<string,mixed>> $rows finding rows
 * @param array<int,array{asset_id:int}> $devices device id => device
 * @param list<int> $visible department ids
 * @return array{owners:array<int,string>,tickets:array<string,list<array<string,mixed>>>} tickets are keyed "asset:department"
 */
function rivetSecFindingContext(\mysqli $mysqli, array $rows, array $devices, array $visible, bool $maySeeTickets, bool $maySeeContacts): array
{
    $out = ['owners' => [], 'tickets' => []];
    $assets = [];
    foreach ($rows as $x) {
        $a = (int) ($devices[(int) ($x['device_id'] ?? 0)]['asset_id'] ?? 0);
        if ($a > 0) {
            $assets[$a] = $a;
        }
    }
    $in = implode(',', $assets);
    $depts = implode(',', array_map('intval', $visible));
    if ($in !== '' && $maySeeContacts && $depts !== '') {
        $r = mysqli_query($mysqli, "SELECT asset_id, contact_name FROM assets JOIN contacts ON contact_id = asset_contact_id WHERE asset_id IN ($in) AND contact_client_id IN ($depts)");
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            $out['owners'][(int) $row['asset_id']] = (string) $row['contact_name'];
        }
    }
    if ($in !== '' && $maySeeTickets) {
        $r = mysqli_query($mysqli, "SELECT * FROM (SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_asset_id, ticket_client_id,
                ROW_NUMBER() OVER (PARTITION BY ticket_asset_id, ticket_client_id ORDER BY ticket_id DESC) AS n
            FROM tickets WHERE ticket_asset_id IN ($in) AND ticket_closed_at IS NULL AND ticket_resolved_at IS NULL) t WHERE n <= 3 ORDER BY ticket_id DESC");
        while ($r && ($row = mysqli_fetch_assoc($r))) {
            $out['tickets'][(int) $row['ticket_asset_id'] . ':' . (int) $row['ticket_client_id']][] = $row;
        }
    }

    return $out;
}
