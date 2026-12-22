<?php

/**
 * "Sync now" for the company-wide Wazuh connection and what the card says about the last one. Both are RivetCore's: the same sync the
 * scheduler runs (health, agent matching, findings), with its own lock and cooldown, and the sync state it stores.
 */

use RivetCore\Security\SecurityHealthMonitor;
use RivetCore\Security\SecurityProviderHealthStore;
use RivetCore\Security\Wazuh\WazuhException;

/** @return array{at:string,agents:int,matched:int,findings:int}|null the last successful sync, or null when there was none or this person may not see it */
function rivetSecSyncLast(): ?array
{
    $uid = (int) ($GLOBALS['session_user_id'] ?? 0);
    if ($uid <= 0) {
        return null;
    }
    try {
        $s = rivetRmmModule()->wazuhSyncState($uid, 0);
    } catch (\Throwable) {
        return null;
    }
    if ($s === null || $s['last_success_at'] === null) {
        return null;
    }

    return ['at' => (string) $s['last_success_at'], 'agents' => (int) $s['agents_total'], 'matched' => (int) $s['agents_matched'], 'findings' => (int) $s['findings_read']];
}

/**
 * Sync the company-wide connection now, as this person.
 *
 * @return array{ok:bool,status:int,error:string,reason:string,waiting:int,agents:int,matched:int,findings:int}
 */
function rivetSecWazuhSyncNow(\mysqli $mysqli, int $userId): array
{
    $out = ['ok' => false, 'status' => 502, 'error' => '', 'reason' => '', 'waiting' => 0, 'agents' => 0, 'matched' => 0, 'findings' => 0];
    try {
        $sync = rivetRmmModule($mysqli)->wazuhSync();
        if ($sync === null) {
            $out['error'] = 'Wazuh cannot be used yet: this install has no encryption key file.';

            return $out;
        }
        $r = $sync->syncConnection($userId, 0);
        rivetSecRecordHealth($mysqli);
        $out = ['ok' => true, 'status' => 200, 'error' => '', 'reason' => (string) ($r['reason'] ?? ''), 'waiting' => (int) ($r['waiting'] ?? 0), 'agents' => (int) $r['agents'], 'matched' => (int) $r['matched'], 'findings' => (int) $r['findings']];
    } catch (\RivetCore\Contracts\AccessDenied) {
        $out['status'] = 403;
        $out['error'] = 'Only an administrator can run the Wazuh sync.';
    } catch (\Throwable $e) {
        error_log('Wazuh sync now failed: ' . get_class($e));
        // Core's exceptions carry a sentence meant for people (never a credential); anything else is a plain failure.
        $out['status'] = $e instanceof WazuhException && $e->getCode() === WazuhException::BUSY ? 429 : 502;
        $out['error'] = $e instanceof WazuhException ? $e->getMessage() : 'The sync did not finish. See the server log.';
    }

    return $out;
}

/** Stores the health answer for the company-wide connection (what the scheduler's health pass does), so "Last check" is never "never" after a test. Best effort. */
function rivetSecRecordHealth(\mysqli $mysqli): void
{
    try {
        $m = rivetRmmModule($mysqli);
        if ($m->settings()->featureOn('security_config') && $m->settings()->featureOn('security_providers')) {
            (new SecurityHealthMonitor($m->sql(), $m->settings(), $m->securityProviders(), new SecurityProviderHealthStore($m->sql())))->run();
        }
    } catch (\Throwable $e) {
        error_log('Wazuh health record failed: ' . get_class($e));
    }
}
