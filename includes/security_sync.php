<?php

/**
 * "Sync now" for the company-wide Wazuh connection: the same work RivetCore's SecurityScheduler does on its 15 minute schedule (health check, agent matching, findings),
 * run right now and answered in numbers. The scheduler itself runs from cron/cron.php through the endpoint agent housekeeping (rivetRmmHousekeeping).
 */

use RivetCore\Security\SecurityHealthMonitor;
use RivetCore\Security\SecurityProviderHealthStore;
use RivetCore\Security\SecuritySystemActor;
use RivetCore\Security\Wazuh\WazuhScheduledSync;

/** The file that remembers the last "Sync now" (agents seen, agents matched), or null when this install has no state directory. */
function rivetSecSyncFile(): ?string
{
    $dir = rivetRmmStateDir();

    return $dir === null || !is_dir($dir) ? null : rtrim($dir, '/') . '/security_wazuh_sync.json';
}

/** @return array{at:string,agents:int,matched:int,findings:int}|null the last Sync now, or null when there was none */
function rivetSecSyncLast(): ?array
{
    $f = rivetSecSyncFile();
    $j = $f !== null && is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (!is_array($j) || !isset($j['at'], $j['agents'], $j['matched'])) {
        return null;
    }

    return ['at' => (string) $j['at'], 'agents' => (int) $j['agents'], 'matched' => (int) $j['matched'], 'findings' => (int) ($j['findings'] ?? 0)];
}

/**
 * Health check, agent matching and findings import for the company-wide connection, now. Records the health result (so the card's "Last check" updates).
 *
 * @return array{ok:bool,error:string,agents:int,matched:int,findings:int,health:string}
 */
function rivetSecWazuhSyncNow(\mysqli $mysqli): array
{
    $out = ['ok' => false, 'error' => '', 'agents' => 0, 'matched' => 0, 'findings' => 0, 'health' => 'unknown'];
    try {
        $m = rivetRmmModule($mysqli);
        $settings = $m->settings();
        if (!$settings->featureOn('security_config') || !$settings->featureOn('wazuh')) {
            $out['error'] = 'The Wazuh part of Security is switched off.';

            return $out;
        }
        $mgmt = $m->wazuhManagement(true);
        $provider = $m->wazuhProvider();
        if ($mgmt === null || $provider === null) {
            $out['error'] = 'Wazuh cannot be used yet: this install has no encryption key file.';

            return $out;
        }
        if ($settings->featureOn('security_providers')) {
            (new SecurityHealthMonitor($m->sql(), $settings, $m->securityProviders(), new SecurityProviderHealthStore($m->sql())))->run();
        }
        $seen = [];
        $matched = [];
        foreach ($mgmt->syncGlobalAgents(SecuritySystemActor::instance()) as $r) {
            foreach (array_keys($r->linked) as $id) {
                $seen[(string) $id] = $matched[(string) $id] = true;
            }
            foreach ($r->alreadyLinked as $id) {
                $seen[(string) $id] = $matched[(string) $id] = true;
            }
            foreach (array_keys($r->ambiguous) as $id) {
                $seen[(string) $id] = true;
            }
            foreach (array_keys($r->unmatched) as $id) {
                $seen[(string) $id] = true;
            }
        }
        $sync = (new WazuhScheduledSync($m->sql(), $mgmt, $provider, $m->securityFindings()))->run();
        $out = ['ok' => true, 'error' => '', 'agents' => count($seen), 'matched' => count($matched), 'findings' => (int) $sync['findings'], 'health' => 'ok'];
        $f = rivetSecSyncFile();
        if ($f !== null) {
            @file_put_contents($f, json_encode(['at' => gmdate('Y-m-d\TH:i:s\Z'), 'agents' => $out['agents'], 'matched' => $out['matched'], 'findings' => $out['findings']]), LOCK_EX);
        }
    } catch (\Throwable $e) {
        error_log('Wazuh sync now failed: ' . get_class($e));
        // Core's exceptions carry a sentence meant for people (never a credential); anything else is a plain failure.
        $out['error'] = $e instanceof \RivetCore\Security\Wazuh\WazuhException ? $e->getMessage() : 'The sync did not finish. See the server log.';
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
