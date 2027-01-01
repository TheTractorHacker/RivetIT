<?php

/*
 * Instant "Run now" (RivetCore instant job delivery, docs/INSTANT_RUN.md): what RivetIT adds around it.
 *
 * Core keeps an online agent's request open in a small service and tells it "check for jobs now". The service and its web route are set up on the server by an
 * administrator as root (deploy/install-instant-delivery.sh and deploy/apply-web-routes.sh); the switch `instant_jobs` (off by default) is in the app. Nothing
 * here starts, stops or configures anything on the server: the app only reads a root-written record and shows commands as text.
 */

/** The directory of the service. Fixed, because the managed web routes file names the socket in it. */
const RIVET_INSTANT_DIR = '/run/rivetit-instant';
/** Written by deploy/install-instant-delivery.sh (root): which application folder of this server the service belongs to. */
const RIVET_INSTANT_RECORD = '/usr/local/lib/rivetit/instant.conf';

/**
 * The module option `instant_dir`, or null when the service is not set up for THIS application folder (a second installation on the same server must not use the
 * first one's service: it would read its ticket key). EA_INSTANT_DIR in config.php overrides it ('' switches it off).
 */
function rivetRmmInstantDir(string $appRoot, string $record = RIVET_INSTANT_RECORD): ?string
{
    if (defined('EA_INSTANT_DIR')) {
        return (string) EA_INSTANT_DIR === '' ? null : (string) EA_INSTANT_DIR;
    }
    if (!@is_file($record)) {
        return null;
    }
    $app = preg_match('/^app_dir=(\/.+)$/m', (string) @file_get_contents($record, false, null, 0, 4096), $m) === 1 ? realpath($m[1]) : false;

    return $app !== false && $app === realpath($appRoot) ? RIVET_INSTANT_DIR : null;
}

/** false when the installed managed routes file is there and lacks the service's location; true otherwise (also when nginx is managed by hand: nothing to read). */
function rivetRmmInstantRouteApplied(string $routesFile = \ITFlow\Ops\WebRoutes::INSTALLED_PATH): bool
{
    if (!@is_readable($routesFile)) {
        return true;
    }

    return preg_match('#^\s*location\s*=\s*/api/v1/agent_instant\s*\{#m', (string) @file_get_contents($routesFile)) === 1;
}

/**
 * The line of the settings page: On, Off or Not reachable.
 *
 * @param array{state:string,summary:string,detail:string,connected:int,limit:int,capable:int} $health RivetCore InstantDelivery::health()
 * @return array{label:string,badge:string,summary:string,detail:string}
 */
function rivetRmmInstantState(array $health, bool $routeApplied): array
{
    $state = static fn (string $label, string $badge, string $summary, string $detail): array => ['label' => $label, 'badge' => $badge, 'summary' => $summary, 'detail' => $detail];
    if ($health['state'] === 'off') {
        return $state('Off', 'secondary', 'Jobs are delivered at the next check-in.', '');
    }
    if ($health['state'] === 'not_set_up') {
        return $state('Not reachable', 'warning', 'Jobs are delivered at the next check-in.', 'The service has not been set up on this server for this installation. See the steps below.');
    }
    // A connected agent proves the route; the installed file is only a hint for a server where none has arrived (nginx may be managed another way).
    // (With the service stopped, that is the thing to say: Core's own detail below.)
    if (!$routeApplied && $health['connected'] === 0 && $health['state'] !== 'not_running') {
        return $state('Not reachable', 'warning', 'Jobs are delivered at the next check-in.', 'The web server does not forward /api/v1/agent_instant to the service yet. Apply the web server routes (step 2 below).');
    }
    if (in_array($health['state'], ['working', 'waiting', 'full'], true)) {
        $agents = $health['connected'] === 1 ? '1 agent connected' : $health['connected'] . ' agents connected';

        return $state('On', 'success', $health['state'] === 'full' ? 'Working, but the connection limit is reached.' : $agents . '.', $health['detail']);
    }

    return $state('Not reachable', 'warning', 'Jobs are delivered at the next check-in.', $health['detail']);
}

/**
 * After a change of the switches: while instant delivery is off, end the held connections and refuse the tickets handed out so far (the service does not read
 * the settings, so it has to be told). Never throws; without the service this does nothing.
 */
function rivetRmmInstantSync(\RivetCore\Rmm\RmmModule $rmm, \mysqli $mysqli): void
{
    try {
        $rmm->settings()->refresh();
        $instant = $rmm->instantDelivery();
        if ($rmm->enabled() && $instant->enabled()) {
            return;
        }
        $res = mysqli_query($mysqli, 'SELECT device_id FROM endpoint_agent_devices WHERE revoked_at IS NULL AND retired_at IS NULL');
        while ($res && ($row = mysqli_fetch_row($res))) {
            $instant->drop((int) $row[0]);
        }
    } catch (\Throwable $e) {
        error_log('instant delivery: ' . get_class($e));
    }
}

/** True when this computer's agent announced `instant:jobs` and checked in within the offline limit. */
function rivetRmmInstantDeviceReady(\mysqli $mysqli, int $deviceId, int $offlineAfterS): bool
{
    $st = $mysqli->prepare('SELECT 1 FROM endpoint_agent_devices d JOIN rmm_device_state s ON s.device_id = d.device_id WHERE d.device_id = ? AND d.revoked_at IS NULL AND d.retired_at IS NULL AND d.last_checkin_at > UTC_TIMESTAMP() - INTERVAL ? SECOND AND s.capabilities_json LIKE ?');
    $like = '%"' . \RivetCore\Rmm\Instant\InstantProtocol::CAP . '"%';
    $st->bind_param('iis', $deviceId, $offlineAfterS, $like);
    $st->execute();

    return $st->get_result()->num_rows > 0;
}

/** What to say after a job was queued for one computer. Never throws; in doubt it names the check-in. */
function rivetRmmInstantQueuedWords(\mysqli $mysqli, int $deviceId): string
{
    try {
        $rmm = rivetRmmModule($mysqli);
        if ($rmm->instantDelivery()->health()['state'] === 'working' && rivetRmmInstantDeviceReady($mysqli, $deviceId, (int) $rmm->settings()->get()['offline_after_s'])) {
            return 'Job queued. It should start within a few seconds.';
        }
    } catch (\Throwable $e) {
        error_log('instant delivery: ' . get_class($e));
    }

    return 'Job queued. The device runs it the next time it checks in.';
}
