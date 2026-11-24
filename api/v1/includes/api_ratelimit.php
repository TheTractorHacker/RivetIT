<?php
defined('FROM_API') || die();

require_once __DIR__ . '/../../../includes/redis_guards.php';

/**
 * REST API request throttle. One implementation for the whole product: rivetRateLimit() (includes/redis_guards.php), the
 * Redis-backed fixed-window limiter in RivetCore, with the same key layout as the sign-in throttle.
 *
 * FAILS OPEN by default: if Redis is unavailable, switched off, or any Redis call throws, the request is allowed so the
 * API keeps serving. Rate limiting here is an abuse guard, never a hard dependency. Credential-guessing surfaces (the
 * login endpoint) pass $fail_closed = true so an attacker cannot lift the throttle by knocking Redis over: with Redis
 * down the call returns false (the caller answers 429).
 *
 * Callers answer an over-limit request with HTTP 429 and `Retry-After: api_rate_limit_retry_after()` (the seconds left in
 * the current window, not a fixed guess).
 *
 * @param string $bucket unique key suffix (per token, per IP, ...)
 * @param int    $limit  max requests allowed within the window
 * @param int    $window window length in seconds
 * @param bool   $fail_closed deny (return false) when Redis is unavailable
 * @return bool true = allowed, false = over limit
 */
function api_rate_limit(string $bucket, int $limit, int $window, bool $fail_closed = false, bool $local_fallback = false): bool {
    $GLOBALS['api_rate_limit_retry_after'] = $window;

    // Trusted callers (config.php: CONST_API_RATE_LIMIT_ALLOWLIST) skip every
    // bucket entirely - not just IP-keyed ones - since the intent is "this
    // caller's traffic is never rate-limited," regardless of which endpoint
    // or bucket shape it happens to hit.
    //
    // Deliberately checks $_SERVER['REMOTE_ADDR'] directly, NOT getIP(): if
    // this deployment ever sets CONST_GET_IP_METHOD to trust
    // X-Forwarded-For/CF-Connecting-IP (plausible - this box sits behind a
    // reverse-proxy chain with no nginx real_ip config yet), getIP() starts
    // trusting a client-supplied header. A bypass gate must never do that -
    // anyone could then send `X-Forwarded-For: 10.1.0.13` and skip rate
    // limiting on auth/crash-report/csat/device-metrics entirely. REMOTE_ADDR
    // is always the literal TCP peer, regardless of that setting.
    $remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
    if (defined('CONST_API_RATE_LIMIT_ALLOWLIST') && $remote_addr !== '' && in_array($remote_addr, CONST_API_RATE_LIMIT_ALLOWLIST, true)) {
        return true;
    }

    $r = rivetRateLimit('api:' . $bucket, $limit, $window, $fail_closed, $local_fallback); // fails open unless $fail_closed (IT-RT8: or counts in a local file when $local_fallback)
    if (!$r['allowed']) {
        $GLOBALS['api_rate_limit_retry_after'] = max(1, (int) $r['retry_after']);
    }
    return (bool) $r['allowed'];
}

/** Seconds a caller refused by the last api_rate_limit() call should wait (for the Retry-After header). */
function api_rate_limit_retry_after(): int {
    return max(1, (int) ($GLOBALS['api_rate_limit_retry_after'] ?? 60));
}

/**
 * IT-RT6: the unauthenticated crash-report intake. Per address BUCKET (an IPv6 client owns its whole /64; one address per request dodged a per-address
 * limit) and a global ceiling across every address: each accepted report stores up to 4 KB, so the total an unauthenticated caller can write must be capped.
 * IT-RT8: (1) it is called only for a POST that carries a stack trace (a GET or an empty body used to spend the global ceiling), (2) a signed-in caller
 * (valid token) has its own per-user budget and is never refused by the anonymous global ceiling, (3) every counter has a local-file fallback, so the limits hold
 * with Redis down (it used to be unlimited), (4) a daily per-bucket and global budget bound the bytes on disk (about 8 MB a day in all).
 */
function api_crash_report_allowed(string $ip, int $userId = 0): bool {
    if ($userId > 0) {
        return api_rate_limit('crash_user:' . $userId, 30, 300, false, true);
    }

    return api_rate_limit('crash_ip:' . rivetAddressBucket($ip), 20, 300, false, true)
        && api_rate_limit('crash_ip_day:' . rivetAddressBucket($ip), 100, 86400, false, true)
        && api_rate_limit('crash_all', 200, 600, false, true)
        && api_rate_limit('crash_all_day', 2000, 86400, false, true);
}

/**
 * IT-RT8: the same crash (same stack) is stored at most 5 times an hour across all callers; the repeats are answered as accepted and dropped.
 * @return bool true when this report should be stored
 */
function api_crash_report_is_new(string $stackTrace): bool {
    $norm = (string) preg_replace('/[0-9a-f]{8,}|\d+/i', '#', substr($stackTrace, 0, 2048));   // addresses, line numbers and ids do not make a new crash

    return api_rate_limit('crash_dup:' . sha1($norm), 5, 3600, false, true);
}
