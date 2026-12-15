<?php

/*
 * Rivet Console "Connect" (optional, OFF by default).
 *
 * The Rivet Console is a Windows desktop app (rivetconsole:// protocol) that opens a MeshCentral session for a technician without a second login. Everything that
 * matters is in rivet/rivet-core (1.0.0-rc.82): the single-use launch code, the public redeem and events routes, the per-session audit rows and the settings
 * validation. This file is the small edition-side glue and holds no secret and no decision of its own:
 *
 *  - the master switch is Core's `remote_console` feature (RMM > Settings > Rivet Console). With it OFF every function below answers "no" and nothing changes;
 *  - `console_public_url` is Core's own setting (a bare https origin, never taken from the Host header); `console_download_url` is this edition's (where the
 *    "Download Rivet Console" link points, https only, never a code);
 *  - the technician launch handlers ask for a console link only through rivetConsoleWanted() (POST console=1 AND the switch on), so a page that does not know
 *    about the console, or an install with the switch off, makes the exact same launchRemote() call as before;
 *  - the public redeem / events routes are dispatched by rivetConsoleDispatch() (api/v1/endpoint_console.php).
 *
 * The one-time code lives only in the descriptor Core returns to the browser (rivetconsole://connect?v=1&origin=...&code=...). It is never written to the
 * database in clear, to a log, to the audit text or to console_download_url.
 */

require_once __DIR__ . '/rmm_bootstrap.php';

use ITFlow\Platform\PlatformSettings;

/** Where "Download Rivet Console" points until an administrator sets console_download_url. */
const RIVET_CONSOLE_DEFAULT_DOWNLOAD_URL = 'https://github.com/TheTractorHacker/rivet-console/releases/latest';

/** platform_settings key of the download link. */
const RIVET_CONSOLE_DOWNLOAD_KEY = 'console_download_url';

/**
 * Validate the download link an administrator typed. Empty means "use the default". https only, a plain host name, no user info, no fragment, no query
 * (a code or token never belongs in this link: it is shown to every technician), at most 255 characters, no control or space characters.
 *
 * @return array{0:?string,1:?string} [normalised value ('' = default) or null, error text or null]
 */
function rivetConsoleValidateDownloadUrl(string $raw): array
{
    $v = trim($raw);
    if ($v === '') {
        return ['', null];
    }
    $bad = 'console_download_url must be an https address such as https://github.com/TheTractorHacker/rivet-console/releases/latest (no user name, query or fragment).';
    if (strlen($v) > 255 || preg_match('/[\x00-\x20"<>\\\\^`{|}]/', $v) === 1) {
        return [null, $bad];
    }
    $p = parse_url($v);
    if ($p === false || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || !isset($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
        || str_contains($v, '?') || str_contains($v, '#') || str_contains($v, '@')) {
        return [null, $bad];
    }
    $host = strtolower((string) $p['host']);
    if (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1 || str_contains($host, '..')) {
        return [null, $bad];
    }
    if (isset($p['port']) && ($p['port'] < 1 || $p['port'] > 65535)) {
        return [null, $bad];
    }
    // A launch code is 43 characters of base64url; nothing shaped like one (or like the deep link itself) may be stored as a download link.
    $codeShaped = false;
    foreach (explode('/', (string) ($p['path'] ?? '')) as $segment) {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $segment) === 1) {
            $codeShaped = true;   // a whole path segment that looks like a launch code; a long file name with dots or more characters is fine
        }
    }
    if ($codeShaped || stripos($v, 'rivetconsole') !== false || stripos($v, 'code=') !== false) {
        return [null, 'console_download_url must be a plain download page address; it must not contain a launch code.'];
    }
    $path = (string) ($p['path'] ?? '');

    return ['https://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : '') . $path, null];
}

/** The download link technicians are shown: the stored https link, or the default. Never throws. */
function rivetConsoleDownloadUrl($mysqli = null): string
{
    $mysqli ??= $GLOBALS['mysqli'] ?? null;
    if (!$mysqli instanceof \mysqli) {
        return RIVET_CONSOLE_DEFAULT_DOWNLOAD_URL;
    }
    $stored = PlatformSettings::get($mysqli, RIVET_CONSOLE_DOWNLOAD_KEY, '');
    [$ok, $err] = rivetConsoleValidateDownloadUrl($stored);

    return $err === null && $ok !== null && $ok !== '' ? $ok : RIVET_CONSOLE_DEFAULT_DOWNLOAD_URL;
}

/**
 * Save the download link (validated). The audit row names the link itself (a public download page, no secret).
 *
 * @return ?string an error text, or null when saved
 */
function rivetConsoleSaveDownloadUrl(\mysqli $mysqli, string $raw): ?string
{
    [$v, $err] = rivetConsoleValidateDownloadUrl($raw);
    if ($err !== null || $v === null) {
        return $err ?? 'console_download_url is not valid.';
    }
    $before = PlatformSettings::get($mysqli, RIVET_CONSOLE_DOWNLOAD_KEY, '');
    if ($before === $v) {
        return null;
    }
    PlatformSettings::set($mysqli, RIVET_CONSOLE_DOWNLOAD_KEY, $v);
    global $session_name;
    logAction('RMM', 'Settings Changed', ((string) ($session_name ?? 'An administrator')) . ' changed the Rivet Console download link to ' . ($v === '' ? '(default)' : $v));

    return null;
}

/** Is the optional Rivet Console switched on (module on AND the remote_console sub-switch on)? Answered from the module's state file when it can be. */
function rivetConsoleEnabled($mysqli = null): bool
{
    return rivetRmmFeatureOn('remote_console', $mysqli);
}

/**
 * Should THIS technician request carry `console: true` to Core? Only when the browser asked (console=1) and the switch is on. With the switch off this is
 * false for every request, so the launch call is exactly the one that was made before the console existed.
 */
function rivetConsoleWanted($mysqli = null): bool
{
    return !empty($_POST['console']) && (string) $_POST['console'] === '1' && rivetConsoleEnabled($mysqli);
}

/** Attributes for the rmm_launch.js script tag: present only while the switch is on (a page with the switch off carries nothing about the console). */
function rivetConsoleScriptAttrs($mysqli = null): string
{
    if (!rivetConsoleEnabled($mysqli)) {
        return '';
    }

    return ' data-console="1" data-console-download="' . htmlspecialchars(rivetConsoleDownloadUrl($mysqli), ENT_QUOTES) . '"';
}

/**
 * The part of Core's console descriptor the browser gets: the deep link and the stock fallback link, nothing else. Both are credentials for one session
 * (the code is single use and valid 60 seconds); they go to the person who just asked for the launch and nowhere else.
 *
 * @param array<string,mixed> $data ActionResult::$data
 * @return array{url:string,fallback_url:string}|null
 */
function rivetConsolePick(array $data): ?array
{
    $c = $data['console'] ?? null;
    if (!is_array($c) || !is_string($c['url'] ?? null) || strncmp($c['url'], 'rivetconsole://', 15) !== 0) {
        return null;
    }

    return ['url' => $c['url'], 'fallback_url' => is_string($c['fallback_url'] ?? null) ? $c['fallback_url'] : ''];
}

/**
 * The public routes `POST /api/v1/endpoint_console/redeem` and `/events`: no session, no CSRF token, no CORS, JSON only, rate limited per client address,
 * TLS decided by rivetRmmRequest() (https, or a proxy on this host / private network saying X-Forwarded-Proto: https). The request body is a credential and
 * is read only by Core (bounded); nothing here reads, logs or stores it.
 *
 * @param list<string> $pathSegments segments after `endpoint_console` (`redeem` or `events`)
 */
function rivetConsoleDispatch(array $pathSegments): void
{
    global $session_user_id, $session_ip, $session_user_agent;
    $session_user_id = 0;
    $session_ip = getIP();
    $session_user_agent = '';   // the user agent is not needed by any audit row of this route
    mysqli_report(MYSQLI_REPORT_OFF);
    // The caller is a desktop app, never a page: no CORS header of any kind (the api entry point sets one for a same-origin page).
    foreach (['Access-Control-Allow-Origin', 'Access-Control-Allow-Credentials', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers', 'Access-Control-Max-Age', 'Vary'] as $h) {
        header_remove($h);
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    // Switch off (the default): the route does not exist. State-file read first (no module build while it is off); in-flight sessions' end-of-session reports are an accepted loss.
    if (!rivetRmmFeatureOn('remote_console')) {
        (new \RivetCore\Rmm\Http\SapiEmitter())->emit(\RivetCore\Rmm\Http\RmmResponse::json(404, ['ok' => false, 'error' => 'not_found']));
        exit;
    }
    // An edition-side per-address ceiling for BOTH routes (Core limits redeem per address itself; events are limited per session only): an IPv6 /64 is one bucket.
    if (!api_rate_limit('console_ip:' . rivetAddressBucket((string) $session_ip), 60, 60, false, true)) {
        (new \RivetCore\Rmm\Http\SapiEmitter())->emit(\RivetCore\Rmm\Http\RmmResponse::json(429, ['ok' => false, 'error' => 'rate_limited'], ['Retry-After' => (string) api_rate_limit_retry_after()]));
        exit;
    }
    try {
        $api = rivetRmmModule()->consoleApi(static fn (string $bucket, int $limit, int $window): bool => api_rate_limit($bucket, $limit, $window, false, true));
        $response = $api->handle(rivetRmmRequest('endpoint_console', $pathSegments));
    } catch (\Throwable $e) {
        // The class name only: a message could echo part of the request, and the request carries a code or a token.
        error_log('rivet console: ' . get_class($e));
        $response = \RivetCore\Rmm\Http\RmmResponse::json(500, ['ok' => false, 'error' => 'internal']);
    }
    (new \RivetCore\Rmm\Http\SapiEmitter())->emit($response);
    exit;
}
