<?php

/*
 * IT-DATA-3: CORS for api/v1. The mobile apps are native (no CORS) and the web UI calls the API same-origin, so no cross-origin page needs
 * to read these responses. Allow only the host's own origin plus an optional comma-separated allow-list in the environment variable
 * RIVETIT_API_CORS_ORIGINS (exact scheme://host[:port] matches). Anything else gets no Access-Control-Allow-* headers at all.
 */

/**
 * @param bool|null $httpsRequest true = the request itself came in over HTTPS, so only an https own origin matches (a plain-http page on the same
 *                                host name is not the same origin); null = do not compare schemes
 * @return string|null the origin to echo in Access-Control-Allow-Origin (rebuilt from its parts, never the raw header), or null when not allowed
 */
function rivetApiCorsOrigin(?string $origin, string $host, ?string $allowList, ?bool $httpsRequest = null): ?string
{
    $origin = trim((string) $origin);
    if ($origin === '' || $origin === 'null') {
        return null;
    }
    $allowed = array_filter(array_map('trim', explode(',', (string) $allowList)));
    $parts = parse_url($origin);
    if ($host !== '' && is_array($parts) && isset($parts['host']) && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        && strcasecmp($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''), $host) === 0
        && !isset($parts['path']) && !isset($parts['query']) && !isset($parts['fragment']) && !isset($parts['user']) && !isset($parts['pass'])
        && !str_contains($origin, '#') && !str_contains($origin, '?') && !str_contains($origin, '@')
        && ($httpsRequest !== true || $parts['scheme'] === 'https')) {
        return $parts['scheme'] . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
    foreach ($allowed as $a) {
        if (strcasecmp($a, $origin) === 0) {
            return $origin;
        }
    }

    return null;
}

/** True when this request reached us over HTTPS (directly, on port 443, or through a local reverse proxy that says so). */
function rivetApiRequestIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $local = filter_var($peer, FILTER_VALIDATE_IP) !== false
        && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;

    return $local && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** @param string $methods value of Access-Control-Allow-Methods (api/v2 is read only: "GET, OPTIONS") */
function rivetApiSendCorsHeaders(string $methods = 'GET, POST, PUT, DELETE, OPTIONS'): void
{
    header('Vary: Origin');
    $o = rivetApiCorsOrigin($_SERVER['HTTP_ORIGIN'] ?? null, (string) ($_SERVER['HTTP_HOST'] ?? ''), getenv('RIVETIT_API_CORS_ORIGINS') ?: null, rivetApiRequestIsHttps());
    if ($o === null) {
        return;
    }
    header('Access-Control-Allow-Origin: ' . $o);
    header('Access-Control-Allow-Methods: ' . $methods);
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Biometric, Idempotency-Key, X-Correlation-Id');
}
