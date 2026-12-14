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
        // IT-RT14: the local counter fails open when the caller's slice is full (Redis down), so a signed-in token holder could store unlimited 4 KB rows: the database count of that
        // user's own stored reports (30 per 5 minutes, the same number) is the backstop
        return api_rate_limit('crash_user:' . $userId, 30, 300, false, true) && api_crash_report_user_db_ok($userId);
    }

    // IT-RT9: only the PER-ADDRESS budgets here; the install-wide ones are spent by api_crash_report_global_ok() once the report is known to be new and will be stored
    // (duplicates used to spend the 2000-a-day budget while storing five rows)
    return api_rate_limit('crash_ip:' . rivetAddressBucket($ip), 20, 300, false, true)
        && api_rate_limit('crash_ip_day:' . rivetAddressBucket($ip), 100, 86400, false, true);
}

/**
 * IT-RT9: the install-wide anonymous ceilings (200 per 10 minutes, 2000 a day), charged only for a report that is stored. A signed-in caller is never refused by them.
 * When they refuse, ONE warning row per 10 minutes in the application log says so (the refusals used to leave no trace).
 */
function api_crash_report_global_ok(int $userId = 0): bool {
    if ($userId > 0) {
        return true;
    }
    if (api_rate_limit('crash_all', 200, 600, false, true) && api_rate_limit('crash_all_day', 2000, 86400, false, true) && api_crash_report_db_ok()) {
        return true;
    }
    // IT-RT14: ONE warning per 10 minutes for the install, decided in the database as well (the local counter is per source and fails open when its slice is full: one row per refused
    // request); the note itself is a 'mobile_crash' warning, found again by its fixed text in the newest rows
    if (function_exists('logApp') && rivetRateLimit('crash-refused-note', 1, 600, false, true)['allowed'] && !api_crash_note_recent()) {
        logApp('mobile_crash', 'warning', 'Anonymous crash reports are being refused: the install-wide ceiling (200 per 10 minutes, 2000 a day) was reached');
    }

    return false;
}

/**
 * IT-RT16: the app_logs id at which the last $seconds begin (binary search on the primary key by creation time, about 20 point lookups), so the crash backstops count a TIME window and
 * not "the newest 20000 rows": other app_logs writers (the refusal rows of this very endpoint, the Comet warning) pushed stored crashes out of a row-count window, so the database
 * count never reached its ceiling. Bounded below to the newest 400000 rows (cost cap), and never above the newest 3000 rows (a margin for clocks that differ a little; the count
 * query filters by time too). Falls back to the old 20000-row window when it cannot search.
 */
function api_app_logs_floor_since(\mysqli $db, int $seconds): int {
    try {
        $row = $db->query('SELECT COALESCE(MAX(app_log_id), 0) FROM app_logs')->fetch_row();
        $max = (int) ($row[0] ?? 0);
        if ($max <= 3000) {
            return 0;
        }
        $lo = max(0, $max - 400000);
        $hi = $max;
        $st = $db->prepare('SELECT app_log_id, (app_log_created_at > NOW() - INTERVAL ? SECOND) FROM app_logs WHERE app_log_id >= ? ORDER BY app_log_id LIMIT 1');
        if (!$st) {
            return max(0, $max - 20000);
        }
        $sec = max(1, $seconds);
        for ($i = 0; $i < 30 && $lo < $hi; $i++) {
            $mid = intdiv($lo + $hi, 2);
            $st->bind_param('ii', $sec, $mid);
            $st->execute();
            $id = 0;
            $recent = null;
            $st->bind_result($id, $recent);
            if (!$st->fetch()) {
                $hi = $mid;
            } elseif ((int) $recent === 1) {
                $hi = $mid;
            } else {
                $lo = max($mid, (int) $id) + 1;
            }
            $st->free_result();
        }
        $st->close();

        // IT-RT17: the search assumes created_at rises with the id; rows stamped in different session zones, or across the fall-back hour, break that and it can converge too high (a floor that
        // hides recent crashes). The floor is therefore never above the old 20000-row window (a wider range only costs a few more rows of a primary-key range; the count filters by time too).
        return max(0, min($lo - 1, $max - 3000, $max - 20000));
    } catch (\Throwable $e) {
        return -1;
    }
}

/**
 * IT-RT13: the database-counted backstop of the anonymous crash intake (the real limit with Redis down: the local counter fails open when it cannot count). Anonymous reports are
 * stored as 'mobile_crash' app_logs rows naming 'unauthenticated'; 200 of them in the last 10 minutes (read from the newest 3000 rows, a bounded primary-key range) refuses more.
 * Fails open when the table cannot be read.
 */
function api_crash_report_db_ok(): bool {
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli)) {
        return true;
    }
    try {
        // IT-RT14: the newest 20000 rows (a bounded primary-key range), not 3000: other app_logs writers (refusal notes, the Comet warning) push stored crashes out of a short range
        $fl = api_app_logs_floor_since($db, 600);
        $floorSql = $fl >= 0 ? (string) $fl : '(SELECT COALESCE(MAX(app_log_id), 0) - 20000 FROM app_logs)';
        $res = $db->query("SELECT COUNT(*) FROM app_logs WHERE app_log_id > $floorSql AND app_log_category = 'mobile_crash'"
            . " AND app_log_created_at > NOW() - INTERVAL 10 MINUTE AND SUBSTRING_INDEX(app_log_details, CHAR(10, 10), 1) LIKE '%\nCaller: unauthenticated\nFatal:%'");   // IT-RT15: only the server-written header (before the first blank line), never the client's stack trace
        $n = $res ? (int) ($res->fetch_row()[0] ?? 0) : 0;
    } catch (\Throwable $e) {
        return true;
    }

    return $n < 200;
}

/** IT-RT14: a signed-in caller's own stored crash reports in the last 5 minutes (database-counted): 30 at most. Fails open when the table cannot be read. */
function api_crash_report_user_db_ok(int $userId): bool {
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli) || $userId <= 0) {
        return true;
    }
    try {
        $like = "%\nCaller: user #" . $userId . "\nFatal:%";   // IT-RT15: matched in the server-written header only (SUBSTRING_INDEX below), never in the client's stack trace
        $fl = api_app_logs_floor_since($db, 300);
        $floorSql = $fl >= 0 ? (string) $fl : '(SELECT COALESCE(MAX(app_log_id), 0) - 20000 FROM app_logs)';
        $st = $db->prepare("SELECT COUNT(*) FROM app_logs WHERE app_log_id > $floorSql AND app_log_category = 'mobile_crash'"
            . " AND app_log_created_at > NOW() - INTERVAL 5 MINUTE AND SUBSTRING_INDEX(app_log_details, CHAR(10, 10), 1) LIKE ?");
        if (!$st) {
            return true;
        }
        $st->bind_param('s', $like);
        $st->execute();
        $n = 0;
        $st->bind_result($n);
        $st->fetch();
        $st->close();
    } catch (\Throwable $e) {
        return true;
    }

    return (int) $n < 30;
}

/** IT-RT14: has the "crash reports are being refused" note been written in the last 10 minutes? (database check behind the local dedupe). Fails toward "not yet written". */
function api_crash_note_recent(): bool {
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli)) {
        return false;
    }
    try {
        $res = $db->query("SELECT 1 FROM app_logs WHERE app_log_id > (SELECT COALESCE(MAX(app_log_id), 0) - 20000 FROM app_logs) AND app_log_category = 'mobile_crash' AND app_log_type = 'warning'"
            . " AND app_log_created_at > NOW() - INTERVAL 10 MINUTE AND app_log_details LIKE 'Anonymous crash reports are being refused%' LIMIT 1");

        return $res && $res->num_rows > 0;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * IT-RT8: the same crash (same stack) is stored at most 5 times an hour; the repeats are answered as accepted and dropped.
 * IT-RT9: per CALLER (the signed-in user, else the address bucket), so one anonymous caller cannot silence a crash signature for everybody; line numbers stay in the
 * key (only addresses, hex ids and numbers of 6 or more digits are masked), so two bugs in the same frames are not merged.
 * @return bool true when this report should be stored
 */
function api_crash_report_is_new(string $stackTrace, string $ip = '', int $userId = 0, bool $peek = false): bool {
    $norm = (string) preg_replace('/[0-9a-f]{8,}|\d{6,}/i', '#', substr($stackTrace, 0, 2048));
    $who = $userId > 0 ? 'u' . $userId : 'b' . rivetAddressBucket($ip);
    $bucket = 'crash_dup:' . sha1($who . '|' . $norm);
    if ($peek) {   // IT-RT10: would the NEXT report of this stack be stored? Spends nothing
        return !rivetRateLimitSpent('api:' . $bucket, 5, 3600);
    }

    return api_rate_limit($bucket, 5, 3600, false, true);
}
