<?php

/*
 * IT-DATA-3: CORS for api/v1. The mobile apps are native (no CORS) and the web UI calls the API same-origin, so no cross-origin page needs
 * to read these responses. Allow only the host's own origin plus an optional comma-separated allow-list in the environment variable
 * RIVETIT_API_CORS_ORIGINS (exact scheme://host[:port] matches). Anything else gets no Access-Control-Allow-* headers at all.
 */

/** @return string|null the origin to echo in Access-Control-Allow-Origin, or null when the request's Origin is not allowed */
function rivetApiCorsOrigin(?string $origin, string $host, ?string $allowList): ?string
{
    $origin = trim((string) $origin);
    if ($origin === '' || $origin === 'null') {
        return null;
    }
    $allowed = array_filter(array_map('trim', explode(',', (string) $allowList)));
    $parts = parse_url($origin);
    if ($host !== '' && is_array($parts) && isset($parts['host']) && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        && strcasecmp($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''), $host) === 0
        && !isset($parts['path']) && !isset($parts['query'])) {
        return $origin;
    }
    foreach ($allowed as $a) {
        if (strcasecmp($a, $origin) === 0) {
            return $origin;
        }
    }

    return null;
}

function rivetApiSendCorsHeaders(): void
{
    header('Vary: Origin');
    $o = rivetApiCorsOrigin($_SERVER['HTTP_ORIGIN'] ?? null, (string) ($_SERVER['HTTP_HOST'] ?? ''), getenv('RIVETIT_API_CORS_ORIGINS') ?: null);
    if ($o === null) {
        return;
    }
    header('Access-Control-Allow-Origin: ' . $o);
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Biometric, Idempotency-Key, X-Correlation-Id');
}
