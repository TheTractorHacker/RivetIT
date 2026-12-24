<?php

/*
 * Redis-backed guards, through RivetCore: one-at-a-time locks (cron scripts, long operations) and abuse rate limits (sign-in, API).
 * Every guard FAILS OPEN: if Redis is down or the module is off, the work simply goes ahead as it did before these guards existed.
 */

require_once __DIR__ . '/event_bus.php';

function rivetRedisKeyPrefix(): string
{
    // IT-RT5: every key carries the per-install namespace (a hash of this install's directory and database name, includes/redis_channels.php). Installs on one
    // host share one Redis server; without it a recognised-address key written by one install (the first admin of each install is user 9) was honoured by
    // another, and a log-room counter of one suppressed the other's rows.
    require_once __DIR__ . '/redis_channels.php';

    return (class_exists('\RivetMSP\Core\CoreBridge') ? 'rivetmsp:' : 'rivetit:') . redisChannelNamespace() . ':';
}

function rivetRedisGuardsOn(): bool
{
    return class_exists(\RivetCore\Redis\LockManager::class) && rivetCoreModuleOn('core.redis.enabled');
}

function rivetRedisProvider(): \RivetCore\Redis\RedisClientProviderInterface
{
    $class = rivetCoreAdapterNs() . '\Redis\GlobalRedisClientProvider';

    return new $class();
}

function rivetLocks(): ?\RivetCore\Redis\LockManager
{
    static $m = false;
    if ($m === false) {
        $m = rivetRedisGuardsOn() ? new \RivetCore\Redis\LockManager(rivetRedisProvider(), rivetRedisKeyPrefix()) : null;
    }

    return $m;
}

/** Exit quietly if another copy of this cron job is already running; the lock is released when the script ends (or expires after $ttl). */
function rivetCronGuard(string $job, int $ttlSeconds = 900): void
{
    $locks = rivetLocks();
    if ($locks === null) {
        return;
    }
    $lock = $locks->acquire('cron:' . $job, $ttlSeconds);
    if (!$lock->held()) {
        echo "$job is already running. Exiting.\n";
        exit(0);
    }
    register_shutdown_function(static fn () => $lock->release());
}

/** Run $fn only if nobody else holds $name. @return array{0:bool,1:mixed} [ran, value] */
function rivetWithLock(string $name, int $ttlSeconds, callable $fn): array
{
    $locks = rivetLocks();
    if ($locks === null) {
        return [true, $fn()];
    }

    return $locks->run($name, $ttlSeconds, $fn);
}

const RIVET_RL_LOCAL_SLICES = 128;       // IT-RT13: private slices, one per source bucket (HMAC % 128); slice 0 of the file is the reserved one, slice 1 the shared audit-dedupe one
const RIVET_RL_LOCAL_SLOTS = 32;         // counters per slice, 32 bytes each: {key16, start, end, count, pad}
const RIVET_RL_LOCAL_HEADER = 32;        // 16 bytes of per-install secret, 16 spare
const RIVET_RL_LOCAL_SLICE_BYTES = RIVET_RL_LOCAL_SLOTS * 32;
const RIVET_RL_LOCAL_SIZE = RIVET_RL_LOCAL_HEADER + (RIVET_RL_LOCAL_SLICES + 2) * RIVET_RL_LOCAL_SLICE_BYTES;

/**
 * IT-RT12: the source token of the current request for the Redis-down counters: the caller's own (already resolved) token if given, else the resolved client address
 * ($session_ip, set by getIP()), else the peer address, bucketed (an IPv6 client owns its /64); 'none' when there is no address (cron, CLI). It is part of the HMAC of EVERY
 * local key, so a hashed or address-less key (portal_reset:acct, a per-e-mail relief key) still lands in its caller's own slice.
 */
function rivetRateLimitSource(?string $source = null): string
{
    $resolved = $GLOBALS['session_ip'] ?? null;
    if ($resolved === null && isset($GLOBALS['mysqli'], $_SERVER['REMOTE_ADDR']) && function_exists('getIP')) {
        try {
            $resolved = getIP();   // behind a trusted proxy REMOTE_ADDR is the proxy: use the address the application resolves, as every sign-in does
        } catch (\Throwable $e) {
            $resolved = null;
        }
    }
    foreach ([$source, $resolved, $_SERVER['REMOTE_ADDR'] ?? null] as $cand) {
        $cand = trim((string) $cand);
        if ($cand === '') {
            continue;
        }
        if (filter_var($cand, FILTER_VALIDATE_IP)) {
            return rivetAddressBucket($cand);
        }
        if ($cand === $source) {
            return substr($cand, 0, 64);   // an already bucketed token ('2001:db8:..:..::/64', hex/64, a name)
        }
    }

    return 'none';
}

/**
 * IT-RT13: the answer of the local counter when it cannot count (no trusted folder, a full or failing disk, a lock that stays taken, a full slice): ALLOWED. The local counter is
 * only a small burst brake in front of the database-counted ceilings (the failed-sign-in rows, the token endpoints' failure rows, the per-account reset stamp); it must never
 * be the reason a legitimate caller is refused, and it must not be possible to switch it into a lockout by filling it. A unusable store is reported (one error_log line per
 * process and ten minutes) so the operator can see it; the Redis-down alert in cron covers the whole degraded mode.
 * @return array{allowed:bool, remaining:int, retry_after:int}
 */
function rivetRateLimitOpen(int $limit, string $why): array
{
    static $last = 0;
    if ($why !== 'full' && time() - $last > 600) {   // a full slice is the expected, normal overflow and is not an alarm
        $last = time();
        error_log('rivetit: local rate-limit store unusable (' . $why . '); the database-counted ceilings apply');
    }

    return ['allowed' => true, 'remaining' => max(0, $limit), 'retry_after' => 0];
}

/** IT-RT12: the private folder of the slot file: per user and per install, a real directory we own with no group / other access; the first usable one of a few bases. */
function rivetRateLimitDir(int $uid): ?string
{
    $env = getenv('RIVETIT_RL_LOCAL_DIR');   // the env override is for the test harness (a fresh folder per test run)
    $bases = ($env !== false && $env !== '') ? [rtrim($env, '/')] : array_values(array_unique([rtrim(sys_get_temp_dir(), '/'), '/var/tmp', '/dev/shm']));
    foreach ($bases as $base) {
        $dir = $base . '/rivetit-rl-' . $uid . '-' . substr(sha1(__DIR__), 0, 12);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }
        $st = @lstat($dir);
        if ($st !== false && ($st['mode'] & 0170000) === 0040000 && ($st['mode'] & 0077) === 0 && (!function_exists('posix_geteuid') || $st['uid'] === $uid)) {
            return $dir;
        }
        // a symlink, somebody else's folder or one others can write to (a squatted name): not trusted; try the next base
    }

    return null;
}

/**
 * IT-RT8..IT-RT13: a SMALL fixed-window counter for the unauthenticated surfaces when Redis is down or switched off (the crash-report intake, the token endpoints, the agent
 * build host, the portal reset, the log-room dedupes). It only slows a burst from ONE source; the real limits with Redis down are the database-counted ceilings (failed sign-in rows,
 * token-endpoint failure rows, the portal reset stamp). Final design (IT-RT13), deliberately plain:
 *  - ONE file of fixed size (RIVET_RL_LOCAL_SIZE, about 130 KB, allocated with real blocks when it is created) in a private 0700 folder of the system temp directory, flock-ed;
 *  - 128 private slices of 32 counters, plus one reserved slice (install-wide / daily ceilings) and one shared slice (audit-row dedupes). A source's slice is chosen by an HMAC of
 *    its SOURCE token (the resolved client address bucket, or 'none'; rivetRateLimitSource()) under a random per-install secret kept in the header, and the source token is inside
 *    the HMAC of EVERY key, so a source can only ever touch its own slice (two sources share one only by a 1-in-128 hash collision, as in any hash table);
 *  - a slot records the END of its window, taken from the CALLER, and is reused only once that window has ended; a live counter is never evicted;
 *  - when a key cannot get a slot (the slice is full), when the lock times out, the disk fails or the folder is not trusted, the answer is ALLOWED (rivetRateLimitOpen): the store
 *    never refuses a new key because it is full, so filling it cannot lock anybody out, and no refusal can outlive the caller's own window. A peek of a never-charged key says
 *    'not spent'. The cost of a full slice is that this source's NEW counters are not counted locally; the database-counted ceilings still bound it;
 *  - the secret is regenerated when the header is short or all zero; the whole file is zero-filled with checked writes at creation, every slice write is checked and a failed write
 *    cuts the file back so it is rebuilt.
 * Per web server host (not shared between hosts).
 * @return array{allowed:bool, remaining:int, retry_after:int}
 */
function rivetRateLimitLocal(string $bucket, int $limit, int $windowSeconds, bool $peek = false, ?string $source = null): array
{
    $win = max(1, $windowSeconds);
    try {
        $src = rivetRateLimitSource($source);
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
        $dir = rivetRateLimitDir($uid);
        if ($dir === null) {
            return rivetRateLimitOpen($limit, 'no trusted folder');
        }
        // the older slot files and the round-8 per-key folder are never read any more: remove what we own
        foreach (['/slots.rl', '/slots3.rl', '/slots4.rl'] as $old) {
            if (is_file($dir . $old)) {
                @unlink($dir . $old);
            }
        }
        $legacy = rtrim(dirname($dir), '/') . '/rivetit-rl-' . substr(sha1(__DIR__), 0, 12);
        if (is_dir($legacy) && !is_link($legacy) && (function_exists('posix_geteuid') ? (@fileowner($legacy) === $uid) : true)) {
            $n = 0;
            foreach ((array) @scandir($legacy) as $f) {
                if ($f !== '.' && $f !== '..' && is_file($legacy . '/' . $f) && !is_link($legacy . '/' . $f) && $n++ < 500) {
                    @unlink($legacy . '/' . $f);
                }
            }
            @rmdir($legacy);
        }
        $file = $dir . '/slots5.rl';
        if (is_link($file)) {
            return rivetRateLimitOpen($limit, 'slot file is a link');
        }
        $h = @fopen($file, 'c+');
        if (!$h) {
            return rivetRateLimitOpen($limit, 'cannot open the slot file');
        }
        try {
            $locked = false;
            for ($try = 0; $try < 100 && !$locked; $try++) {   // a bounded wait (about 0.5 s), not an unbounded blocking lock
                $locked = flock($h, LOCK_EX | LOCK_NB);
                if (!$locked) {
                    usleep(5000);
                }
            }
            if (!$locked) {
                return rivetRateLimitOpen($limit, 'lock timeout');
            }
            $fst = fstat($h);
            if ($fst === false || ($fst['uid'] !== $uid && function_exists('posix_geteuid'))) {
                return rivetRateLimitOpen($limit, 'slot file owned by somebody else');
            }
            fseek($h, 0);
            $secret = (string) fread($h, 16);
            if (($fst['size'] ?? 0) !== RIVET_RL_LOCAL_SIZE || strlen($secret) !== 16 || $secret === str_repeat("\0", 16)) {
                // (re)initialise: wrong size, or a header that is short / all zero (a failed or interrupted creation, corruption). Counters start empty. The body is written
                // out with real blocks and every write is checked, so a later slice write cannot hit a full disk and a failed creation leaves nothing that looks initialised.
                $secret = random_bytes(16);
                $okInit = ftruncate($h, 0);
                $okInit = $okInit && fseek($h, 0) === 0 && fwrite($h, $secret . str_repeat("\0", RIVET_RL_LOCAL_HEADER - 16)) === RIVET_RL_LOCAL_HEADER;
                $left = RIVET_RL_LOCAL_SIZE - RIVET_RL_LOCAL_HEADER;
                $chunk = str_repeat("\0", 65536);
                while ($okInit && $left > 0) {
                    $n = min($left, 65536);
                    $okInit = fwrite($h, $n === 65536 ? $chunk : substr($chunk, 0, $n)) === $n;
                    $left -= $n;
                }
                $okInit = $okInit && fflush($h);
                if (!$okInit) {
                    @ftruncate($h, 0);
                    return rivetRateLimitOpen($limit, 'cannot initialise the slot file');
                }
            }
            $now = time();
            $reserved = (bool) preg_match('/(^|[:_-])all(_day)?(:|$)|summary|^apisignin-alert$/', $bucket);
            // the audit-row dedupes ("one row per account per window" across ALL sources) cannot be per source: they share ONE slice of their own, so a spray of them can at
            // worst suppress (never lock out) later audit rows, and it can not touch the install-wide ceilings of the reserved slice
            $shared = !$reserved && (bool) preg_match('/^((logroomw?-first|logroom-supp|logroom-supp-upd|logroom-upd|apisignin-ceil):|crash-refused-note$)/', $bucket);
            if ($reserved || $shared) {
                $slice = $reserved ? 0 : 1;
                $hkey = substr(hash_hmac('sha256', ($reserved ? 'R|' : 'D|') . $bucket, $secret, true), 0, 16);
            } else {
                $slice = 2 + (int) (hexdec(bin2hex(substr(hash_hmac('sha256', 'S|' . $src, $secret, true), 0, 4))) % RIVET_RL_LOCAL_SLICES);
                $hkey = substr(hash_hmac('sha256', 'K|' . $src . '|' . $bucket, $secret, true), 0, 16);
            }
            $sliceOff = RIVET_RL_LOCAL_HEADER + $slice * RIVET_RL_LOCAL_SLICE_BYTES;
            fseek($h, $sliceOff);
            $buf = str_pad((string) fread($h, RIVET_RL_LOCAL_SLICE_BYTES), RIVET_RL_LOCAL_SLICE_BYTES, "\0");
            $slotHit = -1;
            $slotFree = -1;
            for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS; $i++) {
                $rec = substr($buf, $i * 32, 32);
                $rs = unpack('Nstart/Nend/Ncount', substr($rec, 16, 12));
                if ((int) $rs['start'] > 0 && substr($rec, 0, 16) === $hkey) {
                    $slotHit = $i;
                    break;
                }
                if ($slotFree < 0 && ((int) $rs['start'] === 0 || (int) $rs['end'] <= $now)) {
                    $slotFree = $i;   // never used, or its window has ended: only these are reused
                }
            }
            if ($slotHit >= 0) {
                $rec = substr($buf, $slotHit * 32, 32);
                $rs = unpack('Nstart/Nend/Ncount', substr($rec, 16, 12));
                $live = (int) $rs['end'] > $now;
                $start = $live ? (int) $rs['start'] : $now;
                $end = $live ? min((int) $rs['end'], $now + $win) : $now + $win;   // never longer than THIS caller's window
                $count = $live ? (int) $rs['count'] : 0;
                $off = $sliceOff + $slotHit * 32;
            } elseif ($peek) {
                return ['allowed' => true, 'remaining' => $limit, 'retry_after' => 0];   // never charged: not spent
            } elseif ($slotFree >= 0) {
                $start = $now;
                $end = $now + $win;
                $count = 0;
                $off = $sliceOff + $slotFree * 32;
            } else {
                return rivetRateLimitOpen($limit, 'full');   // this source's slice is full of live counters: this NEW key is not counted locally; nothing is refused
            }
            $retry = max(1, min($win, $end - $now));
            if ($peek) {   // read only; would the NEXT hit be refused?
                return $count < $limit ? ['allowed' => true, 'remaining' => $limit, 'retry_after' => 0] : ['allowed' => false, 'remaining' => 0, 'retry_after' => $retry];
            }
            $count++;
            $payload = $hkey . pack('NNN', $start, $end, min($count, 0xFFFFFFFF)) . "\0\0\0\0";
            fseek($h, $off);
            if (fwrite($h, $payload) !== strlen($payload) || !fflush($h)) {
                @ftruncate($h, 0);   // a failed write: cut the file back so the next request rebuilds it
                return rivetRateLimitOpen($limit, 'write failed');
            }
        } finally {
            fclose($h);   // releases the lock
        }

        return ['allowed' => $count <= $limit, 'remaining' => max(0, $limit - $count), 'retry_after' => $count <= $limit ? 0 : $retry];
    } catch (\Throwable $e) {
        return rivetRateLimitOpen($limit, 'exception ' . $e::class);
    }
}

/**
 * IT-RT13: Redis is switched ON in the settings but a guard call found it unreachable: tell the administrators ONCE an hour (a de-duplicated in-app notification, the existing
 * mechanism, no schema change; the dedupe is a counter of the local store's reserved slice, so it is per web host). With Redis down the sign-in and token endpoints run on their
 * database-counted ceilings plus a small local burst counter that fails open, which is a weaker posture than the one an administrator configured.
 */
function rivetRedisDownNote(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;   // at most one attempt per request
    try {
        if (!isset($GLOBALS['mysqli']) || !($GLOBALS['mysqli'] instanceof \mysqli) || !function_exists('appNotify') || !rivetRedisGuardsOn()) {
            return;
        }
        // IT-RT14: the dedupe is ALSO in the database (the local store fails open when it cannot count, which made this one notification per administrator on EVERY request): no new notice
        // while one was posted in the last hour, or while one that an administrator DISMISSED was dismissed less than SEVEN days ago.
        // IT-RT16: the seven days run from the DISMISSAL time (they ran from the post time, so a notice dismissed on day 6 silenced a new outage for one more day), and the search covers the newest 20000
        // notifications (it was 2000: on a busy install the dismissed row fell out of the range and the notice came back every hour). Accepted: a dismissal is the way to say "this install runs
        // without Redis"; it also silences a NEW outage for the rest of the seven days (documented in docs/REDIS.md and the CHANGELOG).
        $db = $GLOBALS['mysqli'];
        $res = @$db->query("SELECT 1 FROM notifications WHERE notification_id > (SELECT COALESCE(MAX(notification_id), 0) - 20000 FROM notifications) AND notification_type = 'Redis'"
            . " AND (UNIX_TIMESTAMP(notification_timestamp) > UNIX_TIMESTAMP() - 3600 OR UNIX_TIMESTAMP(notification_dismissed_at) > UNIX_TIMESTAMP() - 604800) LIMIT 1");
        if ($res && $res->num_rows > 0) {
            return;
        }
        if (rivetRateLimitLocal('redis-down-alert:all', 1, 3600, false, 'none')['allowed']) {
            appNotify('Redis', 'Redis (live updates and rate limits) is not reachable. Sign-in and token-endpoint throttling is running on its database-counted ceilings only (the local counter that stands in for Redis is a small burst brake that fails open), and employee-API (mobile department portal) sign-ins are refused until Redis is back. Check the Redis service and its settings in Admin.', '/admin/settings_redis.php', 0, 0, false, true);
        }
    } catch (\Throwable $e) { /* a notice must never break a request */ }
}

/**
 * @param bool $failClosed refuse (instead of allowing) when Redis is unavailable, switched off or errors; for credential-guessing surfaces
 * @param ?string $source IT-RT12: the already-resolved source token for the Redis-down counters (default: the request's client address bucket, see rivetRateLimitSource())
 * @param bool $localFallback IT-RT8: when Redis is unavailable, count in rivetRateLimitLocal() instead of allowing everything (the unauthenticated intake surfaces)
 * @return array{allowed:bool, remaining:int, retry_after:int} allowed when Redis is unavailable unless $failClosed or $localFallback
 */
function rivetRateLimit(string $bucket, int $limit, int $windowSeconds, bool $failClosed = false, bool $localFallback = false, ?string $source = null): array
{
    static $limiter = false;
    $unavailable = ['allowed' => !$failClosed, 'remaining' => $failClosed ? 0 : $limit, 'retry_after' => $failClosed ? $windowSeconds : 0];
    if ($localFallback && !$failClosed) {
        $local = static fn (): array => rivetRateLimitLocal($bucket, $limit, $windowSeconds, false, $source);
    } else {
        $local = static fn (): array => $unavailable;
    }
    if ($limiter === false) {
        $limiter = rivetRedisGuardsOn() && class_exists(\RivetCore\Redis\RateLimiter::class) ? new \RivetCore\Redis\RateLimiter(rivetRedisProvider(), rivetRedisKeyPrefix()) : null;
    }
    if ($limiter === null) {
        return $local();
    }
    if ($failClosed || $localFallback) {
        // IT-RT-IT-AUTH-5: RivetCore's RateLimiter::hit() swallows every Redis error (and a missing client) and answers "allowed", so the
        // $unavailable branch below was never reached and "fail closed" did nothing with Redis down. For a fail-closed caller the same
        // fixed-window counter (identical key layout and Lua) is run here directly, so a missing client or any Redis error refuses.
        // IT-RT8: the same for a caller with a local fallback (it must SEE the Redis error to switch to the file counter).
        try {
            $client = rivetRedisProvider()->client();
            if (!$client) {
                rivetRedisDownNote();
                return $local();
            }
            [$count, $ttl] = $client->eval(
                "local c = redis.call('incr', KEYS[1]) if c == 1 then redis.call('expire', KEYS[1], ARGV[1]) end return {c, redis.call('ttl', KEYS[1])}",
                1,
                rivetRedisKeyPrefix() . 'rl:' . $bucket,
                (string) max(1, $windowSeconds)
            );
            $count = (int) $count;

            return ['allowed' => $count <= $limit, 'remaining' => max(0, $limit - $count), 'retry_after' => $count <= $limit ? 0 : max(1, (int) $ttl)];
        } catch (\Throwable $e) {
            rivetRedisDownNote();
            return $local();
        }
    }
    try {
        return $limiter->hit($bucket, $limit, $windowSeconds);
    } catch (\Throwable $e) {
        return $unavailable;
    }
}

/**
 * IT-RT9: has $bucket already used up its $limit hits in the current window? Reads the same counter rivetRateLimit() writes (Redis, else the local slot file) and
 * does NOT count. For a guard that is charged where a failure is RECORDED and checked where a request ARRIVES (the SSO token guess counter).
 */
function rivetRateLimitSpent(string $bucket, int $limit, int $windowSeconds, ?string $source = null): bool
{
    try {
        if (rivetRedisGuardsOn() && ($client = rivetRedisProvider()->client())) {
            return (int) $client->get(rivetRedisKeyPrefix() . 'rl:' . $bucket) >= $limit;
        }
    } catch (\Throwable $e) { /* the local counter below */ }

    return !rivetRateLimitLocal($bucket, $limit, $windowSeconds, true, $source)['allowed'];
}

/**
 * IT-RT2-AUTH-DB: the lowest `logs`.log_id worth looking at for a "recent failures" question. `logs` has no index on type, user or address (only
 * client + time), so every sign-in-path count used to scan the whole table. log_id is the primary key and grows with time, so a window of the
 * newest $rows rows is a bounded range scan (IT-RT3: the sign-in failure counters now use rivetLogsFloorIdSince() instead; this one still bounds the
 * 30-day recognised-address lookup). A flood that writes more than $rows log rows inside the window can push the oldest failures out
 * of it, which only ever makes the guards a little more lenient than their nominal numbers, never stricter.
 */
function rivetLogsFloorId(\mysqli $db, int $rows = 50000): int
{
    try {
        $res = $db->query('SELECT MAX(log_id) AS m FROM logs');
        $row = $res ? $res->fetch_assoc() : null;

        return max(0, (int) ($row['m'] ?? 0) - $rows);
    } catch (\Throwable $e) {
        return 0;
    }
}

/** IT-RT5: rows the time floor never rises above (a safety margin against a writer on another clock). */
const RIVET_LOG_FLOOR_MARGIN = 3000;

/**
 * IT-RT3: a floor for "failures in the last $seconds seconds" that is bounded by TIME, not by a row count. rivetLogsFloorId() looks at the newest N
 * rows, so N newer rows of any type (a flood of GETs to a blocked login page wrote one 'Blocked' row each) pushed every counted failure out of the
 * window and the counters went quiet. log_id grows with time, so a binary search over the primary key finds the first row of the window in about 20
 * point lookups, and the counting query then scans exactly the rows written inside it (plus a minute of slack for clocks that differ a little).
 */
/**
 * IT-RT5: "now" on the clock every log row is stamped with (logAction() and the other writers use rivetLogClockSql()), whatever zone this connection runs in.
 * The guard queries used NOW(), the session clock: a page that never pinned the company zone (the SSO callbacks, the API's other resources) compared company-clock
 * rows with the database clock, so the throttles read zero (zone west of the database) or over-suppressed for hours (zone east of it).
 */
function rivetGuardNow(?\mysqli $db = null): string
{
    $db ??= $GLOBALS['mysqli'] ?? null;
    if ($db !== null && function_exists('rivetLogClockSql')) {
        $c = rivetLogClockSql($db);
        $prefix = ', log_created_at = ';
        if (str_starts_with($c, $prefix)) {
            return substr($c, strlen($prefix));
        }
    }

    return 'NOW()';
}

function rivetLogsFloorIdSince(\mysqli $db, int $seconds): int
{
    // IT-RT18: the floor search is ~40 queries and the same for every caller, so an unauthenticated flood (portal reset, sign-in counters) paid it on every request. The floor of a
    // window only ever moves up, so a floor remembered for 20 s is merely lower (a slightly longer scan; every count also filters by time) and never hides a row. Redis, fail open.
    $cacheKey = null;
    $client = null;
    if (rivetRedisGuardsOn()) {
        try {
            $client = rivetRedisProvider()->client();
            if ($client) {
                $cacheKey = rivetRedisKeyPrefix() . 'logfloor:' . max(1, $seconds);
                $hit = $client->get($cacheKey);
                if ($hit !== false && $hit !== null && ctype_digit((string) $hit)) {
                    return (int) $hit;
                }
            }
        } catch (\Throwable $e) {
            $cacheKey = null;
        }
    }
    $floor = rivetLogsFloorIdSinceUncached($db, $seconds);
    if ($cacheKey !== null && $client) {
        try {
            $client->setex($cacheKey, 20, (string) $floor);
        } catch (\Throwable $e) {
        }
    }

    return $floor;
}

function rivetLogsFloorIdSinceUncached(\mysqli $db, int $seconds): int
{
    try {
        $res = $db->query('SELECT MAX(log_id) AS m FROM logs');
        $row = $res ? $res->fetch_assoc() : null;
        $hi = (int) ($row['m'] ?? 0);
        if ($hi <= 0) {
            return 0;
        }
        $hiMax = $hi;
        $slack = max(1, $seconds) + 60;
        $now = rivetGuardNow($db);
        $stmt = $db->prepare("SELECT log_id, log_created_at >= ($now - INTERVAL $slack SECOND) FROM logs WHERE log_id >= ? ORDER BY log_id LIMIT 1");
        if (!$stmt) {
            return rivetLogsFloorId($db);
        }
        $lo = 0;
        for ($i = 0; $i < 40 && $lo < $hi; $i++) {
            $mid = ($lo + $hi) >> 1;
            $stmt->bind_param('i', $mid);
            $stmt->execute();
            $id = 0;
            $recent = 0;
            $stmt->bind_result($id, $recent);
            if (!$stmt->fetch()) {
                $hi = $mid;   // nothing at or after mid
            } elseif ((int) $recent === 1) {
                $hi = $mid;
            } else {
                $lo = max($mid, (int) $id) + 1;
            }
        }
        $stmt->close();

        // IT-RT5: the search assumes log_created_at rises with log_id. Every known writer now stamps the company clock (logAction(), IntegrationAuth::audit, the
        // direct INSERTs: rivetLogClockSql), and the guard queries compare against that same clock (rivetGuardNow), so the floor is the real start of the window.
        // A writer on another clock would still break the assumption, so the floor never sits above the newest RIVET_LOG_FLOOR_MARGIN rows: a small margin
        // (it was 25000, which made every sign-in counter read 25000 rows, about 100x slower, on every anonymous request). The count queries filter by time too.
        return max(0, min($lo - 1, $hiMax - RIVET_LOG_FLOOR_MARGIN));
    } catch (\Throwable $e) {
        return rivetLogsFloorId($db);
    }
}

/**
 * IT-RT2-AUTH-DB: make this connection stamp times in the company zone, as the web app does (includes/inc_set_timezone.php). The API otherwise
 * runs in the database server's own zone, so a row written by the API and read by the web (or the reverse) compared two different clocks.
 */
function rivetDbUseCompanyTimezone(?\mysqli $db): void
{
    if ($db === null) { return; }
    try {
        $res = $db->query('SELECT config_timezone FROM settings WHERE company_id = 1');
        $row = $res ? $res->fetch_assoc() : null;
        $tz = (string) ($row['config_timezone'] ?? '');
        $offset = (new \DateTime('now', new \DateTimeZone($tz !== '' ? $tz : 'UTC')))->format('P');
        $db->query("SET time_zone = '" . $offset . "'");
        date_default_timezone_set($tz !== '' ? $tz : 'UTC');   // PHP side too: the MFA grace end compares strtotime() of company-zone values
    } catch (\Throwable $e) {
        // an unknown zone name: leave the connection as it is (the web falls back to UTC; the window checks still work on one clock)
    }
}

/**
 * IT-RT2-AUTH-DB: failed sign-in rows for the account(s) that use $email, inside the last $windowSeconds, from the web ('Login') and the mobile /
 * employee API ('API Login'). $kind 'password' counts 'Failed' rows, 'mfa' counts 'MFA Failed' rows. This is the per-account counter that does
 * not depend on Redis. Bounded by rivetLogsFloorId(). Web 'Login' rows are written with the account id only for attempts that passed the hidden login key
 * (login.php), so a keyless flood cannot be pinned on an account.
 */
function rivetAccountFailures(string $email, string $kind, int $windowSeconds = 300, ?string $fromIp = null, bool $apiOnly = false): int
{
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli)) {
        return 0;
    }
    $action = $kind === 'mfa' ? 'MFA Failed' : 'Failed';
    $win = max(1, $windowSeconds);
    $floor = rivetLogsFloorIdSince($db, $win);   // IT-RT3: by time, not the newest 50000 rows
    $e = strtolower($email);
    $now = rivetGuardNow($db);
    try {
        // IT-RT3: $apiOnly counts the mobile / employee API's own rows ('API Login'); the web counts both
        // IT-RT8: the web PASSWORD budget counts web rows only. Counting the API's rows by account id (an invented name has no id, so its API rows never counted) made the web
        // answer 429 sooner for a real account once mobile guesses existed: an account-existence oracle across the two channels. The second-factor budget stays shared.
        $types = $apiOnly ? "log_type = 'API Login'" : ($kind === 'mfa' ? "log_type IN ('Login','API Login')" : "log_type = 'Login'");
        // IT-RT3: $fromIp narrows the count to one client address (an IPv6 address counts as its whole /64)
        $ipSql = $fromIp === null ? '' : ' AND ' . rivetBucketSql(rivetAddressBucket($fromIp));   // IT-RT7: the bucket is matched in SQL (one COUNT, no per-address rows)
        $stmt = $db->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND $types AND log_action = ? AND log_created_at > ($now - INTERVAL $win SECOND)
            AND log_user_id IN (SELECT user_id FROM users WHERE user_email = ?)$ipSql");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('iss', $floor, $action, $e);
        $stmt->execute();
        $n = 0;
        $stmt->bind_result($n);
        $stmt->fetch();
        $stmt->close();

        return (int) $n;
    } catch (\Throwable $ex) {
        return 0;
    }
}

/**
 * IT-RT7: failed web sign-ins counted by the TYPED e-mail instead of by the account: the rows 'Failed login attempt using <e-mail>' with no account id (a name that is
 * no account, or an agent e-mail typed without the login key). The account ceiling is counted by account id, so a real account reached it and an invented name
 * never did: a 429 at attempt 60 told a stranger the name exists (Redis down), and a keyless attempt for an agent e-mail was never charged at all (Redis up).
 * $unknownOnly: count only when no account has this e-mail (the key-holding path; a real account is counted by id), otherwise count the typed name's rows whatever
 * it is (the keyless path). The same single query runs for every name.
 */
function rivetLoginTypedFailures(string $email, int $windowSeconds = 300, bool $unknownOnly = true): int
{
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli) || $email === '') {
        return 0;
    }
    try {
        $win = max(1, $windowSeconds);
        $floor = rivetLogsFloorIdSince($db, $win);
        $now = rivetGuardNow($db);
        // IT-RT8: only an ACTIVE account counts as "an account has this e-mail" (an archived or disabled one is refused by the sign-in query like an invented name,
        // its failures carry no account id, so they must be counted here), and the keyless path counts the typed e-mail's rows whatever account id they carry (a
        // dual-role e-mail: the department contact's failure rows carry the contact's id)
        // IT-RT9: "an account has this e-mail" is EXACTLY the sign-in query's test (login.php): active, not archived, and an agent, or a department user whose department is
        // not archived. A department user of an archived department is refused by the sign-in like an invented name, so its failures are counted here like one.
        $none = $unknownOnly ? ' AND NOT EXISTS (SELECT 1 FROM users su LEFT JOIN contacts sc ON sc.contact_user_id = su.user_id LEFT JOIN clients scl ON scl.client_id = sc.contact_client_id
            WHERE su.user_email = ? AND su.user_status = 1 AND su.user_archived_at IS NULL AND (su.user_type = 1 OR (su.user_type = 2 AND scl.client_archived_at IS NULL)))' : ' AND ? = ?';
        $idSql = $unknownOnly ? ' AND log_user_id = 0' : '';
        $stmt = $db->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = 'Login' AND log_action = 'Failed'$idSql AND log_description = ?
            AND log_created_at > ($now - INTERVAL $win SECOND)$none");
        if (!$stmt) {
            return 0;
        }
        $desc = 'Failed login attempt using ' . $email;
        $e = strtolower($email);
        if ($unknownOnly) {
            $stmt->bind_param('iss', $floor, $desc, $e);
        } else {
            $stmt->bind_param('isss', $floor, $desc, $e, $e);
        }
        $stmt->execute();
        $n = 0;
        $stmt->bind_result($n);
        $stmt->fetch();
        $stmt->close();

        return (int) $n;
    } catch (\Throwable $ex) {
        return 0;
    }
}

/**
 * IT-RT3: a named lock for a sign-in guard sequence ("count the failures, reserve or verify, record"), scoped to this database (GET_LOCK names are
 * server-wide, and beta, prod and the demos share one MariaDB). $key is anything that names the account or identifier. Returns false when the lock was
 * not got within $waitSeconds. Release it with rivetSigninLockRelease() as soon as the cheap part is done; a lock still held at the end of the request
 * is dropped by the shutdown hook (and by the connection closing).
 */
function rivetSigninLock(\mysqli $db, string $key, int $waitSeconds = 1): bool
{
    static $held = [];
    try {
        $dbr = @$db->query('SELECT DATABASE()');
        $dbrow = $dbr instanceof \mysqli_result ? $dbr->fetch_row() : null;
        $name = 'sg:' . substr(sha1((string) ($dbrow[0] ?? '')), 0, 12) . ':' . substr(sha1($key), 0, 32);   // 48 characters; the limit is 64
        $r = $db->query("SELECT GET_LOCK('" . $db->real_escape_string($name) . "', " . max(0, $waitSeconds) . ')');
        $row = $r instanceof \mysqli_result ? $r->fetch_row() : null;
        if ((int) ($row[0] ?? 0) !== 1) {
            return false;
        }
    } catch (\Throwable $e) {
        return false;
    }
    $GLOBALS['rivet_signin_locks'][$key] = $name;
    if ($held === []) {
        register_shutdown_function(static function () use ($db): void {
            foreach (($GLOBALS['rivet_signin_locks'] ?? []) as $n) {
                try {
                    @$db->query("SELECT RELEASE_LOCK('" . $db->real_escape_string($n) . "')");
                } catch (\Throwable $e) { /* the connection closing releases it */ }
            }
        });
        $held[] = 1;
    }

    return true;
}

function rivetSigninLockRelease(\mysqli $db, string $key): void
{
    $n = $GLOBALS['rivet_signin_locks'][$key] ?? null;
    if ($n === null) {
        return;
    }
    unset($GLOBALS['rivet_signin_locks'][$key]);
    try {
        @$db->query("SELECT RELEASE_LOCK('" . $db->real_escape_string($n) . "')");
    } catch (\Throwable $e) { /* released with the connection */ }
}

/** The bucket key of a client address: IPv4 as it is, IPv6 reduced to its /64 prefix. */
function rivetAddressBucket(string $ip): string
{
    $bin = @inet_pton($ip);
    if ($bin === false || strlen($bin) !== 16) {
        return $ip;
    }
    if (str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
        return (string) inet_ntop(substr($bin, 12));   // an IPv4-mapped address is that IPv4 address
    }

    return bin2hex(substr($bin, 0, 8)) . '/64';
}

/**
 * IT-RT7: the SQL condition "this row's log_ip is in address bucket $bucket" (see rivetAddressBucket), so the database counts one bucket and returns ONE row
 * instead of one row per failing address (an attacker rotating /64s made every anonymous GET of login.php and every API sign-in read and loop over tens of
 * thousands of rows). INET6_ATON() reads every spelling of an address the way inet_pton() does: an IPv4 address is 4 bytes, an IPv4-mapped IPv6 address is
 * 00..00ffff + those 4 bytes, an IPv6 address is in the /64 when its first 8 bytes equal the prefix. NULL (not an address) is false. Only characters that are hex
 * digits or a validated IPv4 address reach the SQL text.
 */
function rivetBucketSql(string $bucket, string $col = 'log_ip'): string
{
    if (preg_match('/^([0-9a-f]{16})\/64$/', $bucket, $mm)) {
        return "COALESCE(LEFT(INET6_ATON($col), 8) = UNHEX('{$mm[1]}') AND LENGTH(INET6_ATON($col)) = 16, 0)";
    }
    $bin = filter_var($bucket, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? @inet_pton($bucket) : false;
    if ($bin !== false && strlen($bin) === 4) {
        $h = bin2hex($bin);

        return "COALESCE(INET6_ATON($col) IN (UNHEX('$h'), UNHEX('00000000000000000000ffff$h')), 0)";
    }

    return '0';   // not an address: matches nothing
}

/** IT-RT14: is there a log row of this type + action with exactly this description in the last $seconds? (a bounded, database-side second opinion for the one-per-window dedupes). */
function rivetLogRowRecent(\mysqli $db, string $type, string $action, string $description, int $seconds): bool
{
    if (function_exists('logDescriptionStored')) {
        $description = logDescriptionStored($description, true);   // IT-RT15: compare the text logAction really stores (IT-RT16: including its 1000-byte cut)
    }
    try {
        $floor = rivetLogsFloorIdSince($db, $seconds);
        $now = rivetGuardNow($db);
        $stmt = $db->prepare("SELECT 1 FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_description = ? AND log_created_at > ($now - INTERVAL " . max(1, $seconds) . ' SECOND) LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('isss', $floor, $type, $action, $description);
        $stmt->execute();
        $stmt->store_result();
        $found = $stmt->num_rows > 0;
        $stmt->close();

        return $found;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * IT-RT16: how many log rows of this type + action with exactly this description were written in the last $seconds (all addresses). A database count: the per-ACCOUNT ceilings
 * (portal reset mails) that must hold with Redis down and a full local slice, where the local counter is per source and fails open. The log_id floor keeps it a bounded range.
 */
function rivetLogRowCount(\mysqli $db, string $type, string $action, string $description, int $seconds): int
{
    try {
        $floor = rivetLogsFloorIdSince($db, $seconds);
        $now = rivetGuardNow($db);
        $stmt = $db->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_description = ? AND log_created_at > ($now - INTERVAL " . max(1, $seconds) . ' SECOND)');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('isss', $floor, $type, $action, $description);
        $stmt->execute();
        $n = 0;
        $stmt->bind_result($n);
        $stmt->fetch();
        $stmt->close();

        return (int) $n;
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * IT-RT16: has an audit event of this type been recorded for this entity (or, with no entity, with this summary) in the last $seconds? A database second opinion for the one-per-window
 * audit dedupes whose local counter fails open when its slice is full. event_type + created_at is an index prefix. Fails toward "not recorded yet" (a missing row never hides an event).
 */
function rivetAuditRecent(\mysqli $db, string $eventType, ?string $entityId, string $summary, int $seconds): bool
{
    try {
        $cond = $entityId !== null ? 'entity_id = ?' : 'summary = ?';
        $val = $entityId !== null ? $entityId : mb_strcut($summary, 0, 500, 'UTF-8');
        $stmt = $db->prepare('SELECT 1 FROM audit_events WHERE event_type = ? AND created_at > CURRENT_TIMESTAMP - INTERVAL ' . max(1, $seconds) . " SECOND AND $cond LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ss', $eventType, $val);
        $stmt->execute();
        $stmt->store_result();
        $found = $stmt->num_rows > 0;
        $stmt->close();

        return $found;
    } catch (\Throwable $e) {
        return false;
    }
}

/** IT-RT16: how many log rows of this type + action exist (all addresses) in the last $seconds: the "is this family under flood" question of the endpoints whose per-bucket brake lives in log rows. */
function rivetLogTypeCount(\mysqli $db, string $type, string $action, int $seconds): int
{
    try {
        $floor = rivetLogsFloorIdSince($db, $seconds);
        $now = rivetGuardNow($db);
        $stmt = $db->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_created_at > ($now - INTERVAL " . max(1, $seconds) . ' SECOND)');
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('iss', $floor, $type, $action);
        $stmt->execute();
        $n = 0;
        $stmt->bind_result($n);
        $stmt->fetch();
        $stmt->close();

        return (int) $n;
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * IT-RT14: how many log rows of one type + action the address BUCKET of $ip wrote in the last $seconds (a database count, so it holds with Redis down and a full local slice).
 * Used as the "this address has failed enough" brake of the endpoints that guess a shared secret (Comet webhook). The log_id floor keeps it a bounded primary-key range.
 */
function rivetRecentLogRows(\mysqli $db, string $type, string $action, string $ip, int $seconds = 600): int
{
    try {
        $floor = rivetLogsFloorIdSince($db, $seconds);
        $now = rivetGuardNow($db);
        $cond = rivetBucketSql(rivetAddressBucket($ip));
        $stmt = $db->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_created_at > ($now - INTERVAL " . max(1, $seconds) . " SECOND) AND $cond");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('iss', $floor, $type, $action);
        $stmt->execute();
        $n = 0;
        $stmt->bind_result($n);
        $stmt->fetch();
        $stmt->close();

        return (int) $n;
    } catch (\Throwable $e) {
        return 0;
    }
}

/** Per-account failure budget inside one 5-minute window. The password ceiling stays high (it guards against spread-out password guessing); the second factor gets a tight one, a 6-digit code must not be guessable at that rate. */
const RIVET_LOGIN_ACCOUNT_BUDGET_PASSWORD = 60;
const RIVET_LOGIN_ACCOUNT_BUDGET_MFA = 10;
/** IT-RT3: the mobile / employee API's own password ceiling, counted from 'API Login' rows only: a flood of web attempts (even keyless ones) must not lock key-holding mobile sign-ins. */

/**
 * IT-RT7: the log_id floor of the "signed in from here in the last 30 days" lookups. It was the newest 400000 rows, so rows of any other kind (an attacker
 * sending traffic that writes log rows, even though every anonymous family now has a ceiling) could push a recognised user's success row out of reach and lose
 * the exemption before 30 days were over. It is now the start of the 30 days (found by time on the primary key), with a cost cap of the newest 3000000 rows.
 */
function rivetRecognisedFloor(\mysqli $db): int
{
    return max(rivetLogsFloorIdSince($db, 30 * 86400), rivetLogsFloorId($db, 3000000));
}

/**
 * IT-RT11: the recognition table (DB 2.6.238, `login_recognition`: user, address bucket, last seen). Written at every successful sign-in (rivetRecognisedRemember),
 * read with ONE indexed lookup, the same one for a real and an invented name. @return ?bool true / false, or null when the table does not exist yet (the database has
 * not been updated to 2.6.238: the callers fall back to the old 30-day log scan).
 */
function rivetRecognisedTable(\mysqli $db, ?string $email, string $bucket): ?bool
{
    try {
        $now = rivetGuardNow($db);   // the same clock the sign-in rows and every other guard window use
        if ($email === null) {   // any account
            $stmt = $db->prepare("SELECT 1 FROM login_recognition WHERE bucket = ? AND last_seen > ($now - INTERVAL 30 DAY) LIMIT 1");
        } else {
            $stmt = $db->prepare("SELECT 1 FROM login_recognition r JOIN users u ON u.user_id = r.user_id WHERE u.user_email = ? AND r.bucket = ? AND r.last_seen > ($now - INTERVAL 30 DAY) LIMIT 1");
        }
        if (!$stmt) {
            return null;
        }
        if ($email === null) {
            $stmt->bind_param('s', $bucket);
        } else {
            $e = strtolower($email);
            $stmt->bind_param('ss', $e, $bucket);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $yes = $res && $res->num_rows > 0;
        $stmt->close();

        return $yes;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * IT-RT-IT-AUTH-3: true when $ip has completed a successful sign-in for an account with this e-mail in the last 30 days (web, department portal or
 * mobile API; all of them write a Login / Department Login "Success" row with the address). A recognised address is never throttled by the
 * account-wide ceiling below, so someone guessing from elsewhere cannot lock the real user out of their usual network.
 * IT-RT2: a range scan of the primary key, not a scan of the whole table; IT-RT7: the range is the last 30 days (rivetRecognisedFloor), not the newest 400000 rows.
 */
function rivetLoginRecognisedIp(string $email, string $ip): bool
{
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli) || $ip === '') {
        return false;
    }
    // the 'mfa:' / 'pmfa:' key prefixes of rivetLoginThrottle() are not part of the address
    $email = (string) preg_replace('/^p?mfa:/', '', $email);
    // IT-RT4: a sign-in remembers its address in Redis for 30 days (rivetRecognisedRemember), so the exemption no longer depends on the success
    // row still being inside the newest-400000-rows window of the log. The database lookup below stays as the fallback (Redis down, older sign-ins).
    // IT-RT11: the recognition table answers first (one indexed read, no log scan, the same work for any typed name). Only a database that has not been updated to
    // 2.6.238 (no table) continues below with the Redis cache and the old 30-day log scan.
    $bucketT = rivetAddressBucket($ip);
    $memoT = &$GLOBALS['rivet_recog_memo'];
    $memoT ??= [];
    $mkT = hash('sha256', strtolower($email) . '|' . $bucketT);
    if (isset($memoT[$mkT])) {
        return $memoT[$mkT];
    }
    $viaTable = rivetRecognisedTable($db, $email, $bucketT);
    if ($viaTable !== null) {
        return $memoT[$mkT] = $viaTable;
    }
    if (rivetRecognisedCached($db, $email, $ip)) {
        return true;
    }
    // IT-RT3: $ip must be the RAW client address (rivetLoginThrottle() used to pass the '<hex>/64' bucket key here, which never matched a log_ip, so a
    // recognised IPv6 client was throttled). An IPv4 address is matched exactly; an IPv6 address is recognised when any address the account signed in
    // from in the last 30 days sits in the same /64 (a privacy-extension address rotates inside its /64 every day or so).
    $bucket = rivetAddressBucket($ip);
    // IT-RT8: the scan below reads up to 3,000,000 log rows. A negative answer is remembered for 2 minutes (Redis) and for the request (memo), for a real and an
    // invented e-mail alike, so a flood of attempts at one name or from one address runs the scan once, not once per request.
    $memo = &$GLOBALS['rivet_recog_memo'];
    $memo ??= [];
    $negKey = null;
    $mk = hash('sha256', strtolower($email) . '|' . $bucket);
    if (isset($memo[$mk])) {
        return $memo[$mk];
    }
    try {
        if (rivetRedisGuardsOn() && ($rc = rivetRedisProvider()->client())) {
            $negKey = rivetRedisKeyPrefix() . 'recogneg:' . $mk;
            if ($rc->get($negKey) !== null) {
                return $memo[$mk] = false;
            }
        }
    } catch (\Throwable $e) { /* the lookup below */ }
    // IT-RT9: the log scan below can read up to 3,000,000 rows and runs for ANY typed name from ANY address (a fresh name or a fresh /64 misses both caches). Misses are
    // budgeted: 6 a minute per address bucket and 60 per 10 seconds across the install, counted in Redis or the local slot file. A spent budget means "not recognised"
    // (recognition only ever RELAXES a limit), never a refusal, so the budget cannot be turned into a lockout; Redis-remembered recognition above is unaffected.
    // IT-RT10: the install-wide 'recog-scan-all' budget is gone: anyone could hold it empty from a few dozen /64s, which turned the recognised-address exemption off for every
    // real owner (and, with Redis down, there is no positive cache to fall back on). The per-bucket budget stays: it bounds the cost one address can cause and is spent only by the bucket's own users.
    if (!rivetRateLimit('recog-scan:' . $bucket, 6, 60, false, true)['allowed']) {
        return $memo[$mk] = false;
    }
    try {
        $floor = rivetRecognisedFloor($db);
        $e = strtolower($email);
        $now = rivetGuardNow($db);
        // IT-RT7: the bucket (the exact IPv4 address, or any address of the /64) is matched in SQL, on every row of the 30 days: no 1000-address cap to push the
        // user's address out of, and no per-address rows to loop over
        $stmt = $db->prepare("SELECT 1 FROM logs WHERE log_id > ? AND log_type IN ('Login','Department Login') AND log_action IN ('Success','Success (API)') AND " . rivetBucketSql($bucket) . " AND log_created_at > ($now - INTERVAL 30 DAY)
            AND log_user_id IN (SELECT user_id FROM users WHERE user_email = ?) LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('is', $floor, $e);
        $stmt->execute();
        $found = $stmt->get_result();
        $yes = $found && $found->num_rows > 0;
        if (!$yes && $negKey !== null) {
            try {
                $rc->setex($negKey, 120, '1');
            } catch (\Throwable $e2) { /* not cached */ }
        }

        return $memo[$mk] = $yes;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * IT-RT9: may a POST from an address that has hit the web address lockout (15 failures in 10 minutes from its bucket) go on, because $email (RAW, as typed) is one this
 * address has signed in to before? The relief is a convenience for the real user behind a shared address; it must never become the way round the lockout:
 *  - only for a well-formed address; the lookups of the recognition are budgeted per address bucket (20 per 10 minutes, Redis or the local file), so the cost an
 *    anonymous caller can cause is bounded and the same for a real and an invented name (the budget is spent before the name is looked at);
 *  - Redis down or not: a database-counted ceiling per (account, address bucket): once the account has 10 failed passwords or 10 failed codes from this bucket in 10
 *    minutes the lockout applies again (the per-pair bucket that used to be the only brake is Redis-only).
 */
function rivetLoginAddressRelief(\mysqli $db, string $email, string $rawIp): bool
{
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    // IT-RT10: the budget is per (address bucket, typed e-mail): it used to be one budget per bucket, which any POST from a co-located host (any well-formed e-mail) could
    // spend, locking every recognised user of that address out. Stranger traffic can now only spend the budget of the e-mail it types; the cost of the scans behind it is
    // still bounded per bucket by 'recog-scan:'.
    if (!rivetRateLimit('loginrelief:' . rivetAddressBucket($rawIp) . ':' . substr(hash('sha256', strtolower($email)), 0, 24), 20, 600, false, true)['allowed']) {
        return false;
    }
    if (!rivetLoginRecognisedIp($email, $rawIp)) {
        return false;
    }

    return rivetAccountFailures($email, 'password', 600, $rawIp) < 10 && rivetAccountFailures($email, 'mfa', 600, $rawIp) < RIVET_LOGIN_ACCOUNT_BUDGET_MFA;
}

/**
 * IT-RT5: failed web sign-ins ('Login' Failed / MFA Failed) from $ip's bucket in the last $seconds seconds, from the database (so it holds without Redis). An
 * IPv6 client owns its whole /64: the lockout used to count the exact address, so one address per guess never reached it. $floor from rivetLogsFloorIdSince().
 */
function rivetLoginAddressFailures(\mysqli $db, string $ip, int $floor, int $seconds = 600, bool $exact = false): int
{
    try {
        $now = rivetGuardNow($db);
        // IT-RT9: $exact counts the one address (a /128, or the IPv4 address); the default counts its whole bucket (an IPv6 /64)
        $cond = $exact ? 'COALESCE(INET6_ATON(log_ip) = INET6_ATON(\'' . $db->real_escape_string($ip) . '\'), 0)' : rivetBucketSql(rivetAddressBucket($ip));
        $stmt = $db->prepare("SELECT COUNT(*) FROM logs WHERE log_id > ? AND log_type = 'Login' AND log_action IN ('Failed', 'MFA Failed')
            AND log_created_at > ($now - INTERVAL " . max(1, $seconds) . " SECOND) AND $cond");   // IT-RT7: the bucket is matched in SQL, one row comes back
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $floor);
        $stmt->execute();
        $n = 0;
        $stmt->bind_result($n);
        $stmt->fetch();
        $stmt->close();

        return (int) $n;
    } catch (\Throwable $e) {
        return 0;
    }
}

/** IT-RT4: the Redis key of "this account signed in from this address" ($bucket is the IPv4 address or the IPv6 /64). */
function rivetRecognisedKey(int $userId, string $ip): string
{
    return rivetRedisKeyPrefix() . 'recog:' . $userId . ':' . hash('sha256', rivetAddressBucket($ip));
}

/** IT-RT5: the Redis key of "somebody signed in from this address bucket" (the address-wide API caps use it; no account in the key, so no name can probe it). */
function rivetRecognisedAddrKey(string $ip): string
{
    return rivetRedisKeyPrefix() . 'recogaddr:' . hash('sha256', rivetAddressBucket($ip));
}

/** IT-RT4: remember for 30 days that user $userId signed in from $ip. Called from logAction() for every successful sign-in row. Fails quietly without Redis. */
function rivetRecognisedRemember(int $userId, string $ip): void
{
    unset($GLOBALS['rivet_recog_memo'], $GLOBALS['rivet_addr_recognised']);   // IT-RT8: a sign-in just now ends any "not recognised" answer remembered for this request
    if ($userId < 1 || $ip === '') {
        return;
    }
    // IT-RT11: the recognition table (DB 2.6.238) is the record; Redis below stays as a positive cache for a database that has not been updated yet
    $db = $GLOBALS['mysqli'] ?? null;
    if ($db instanceof \mysqli) {
        try {
            $b = rivetAddressBucket($ip);
            if (strlen($b) <= 64) {
                $now = rivetGuardNow($db);
                $stmt = $db->prepare("INSERT INTO login_recognition (user_id, bucket, last_seen) VALUES (?, ?, $now) ON DUPLICATE KEY UPDATE last_seen = $now");
                if ($stmt) {
                    $stmt->bind_param('is', $userId, $b);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        } catch (\Throwable $e) { /* no table yet: the Redis key and the log still apply */ }
    }
    if (!rivetRedisGuardsOn()) {
        return;
    }
    try {
        $client = rivetRedisProvider()->client();
        if ($client) {
            $client->setex(rivetRecognisedKey($userId, $ip), 30 * 86400, '1');
            $client->setex(rivetRecognisedAddrKey($ip), 30 * 86400, '1');
        }
    } catch (\Throwable $e) { /* the database lookup still applies */ }
}

/** IT-RT4: true when Redis remembers a sign-in to an account with this e-mail from this address. */
function rivetRecognisedCached(\mysqli $db, string $email, string $ip): bool
{
    if ($email === '' || !rivetRedisGuardsOn()) {
        return false;
    }
    try {
        $client = rivetRedisProvider()->client();
        if (!$client) {
            return false;
        }
        $stmt = $db->prepare('SELECT user_id FROM users WHERE user_email = ? LIMIT 5');
        if (!$stmt) {
            return false;
        }
        $e = strtolower($email);
        $stmt->bind_param('s', $e);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_row())) {
            if ($client->get(rivetRecognisedKey((int) $r[0], $ip)) !== null) {
                return true;
            }
        }
    } catch (\Throwable $e) { /* fall through to the database */ }

    return false;
}

/**
 * IT-RT11: room to write a 'Throttled' row for a flood that comes from MANY addresses at ONE target (the web second-factor lock: 40 addresses guessing one account's code wrote
 * one row per address, rivetLogRoom() being per address bucket). One full row per distinct description (the target) per window, then ONE summary row per type + action per
 * window; the rest are not written. The counters run with Redis or, without it, in the local slot store, so a database-only install is bounded too.
 * @return bool true when the caller should write its own full row (the first one for this description in the window)
 */
function rivetLogRoomWide(string $type, string $action, string $description, string $summaryText, int $window = 300): bool
{
    // IT-RT14: the counters answer "allowed" when the local store cannot count (Redis down and its slice full, a failed write): then EVERY refused attempt was a first row. The log itself is the
    // second opinion: a row with this description (or this summary) already written inside the window means this is not the first.
    $db = $GLOBALS['mysqli'] ?? null;
    if (rivetRateLimit('logroomw-first:' . sha1($type . '|' . $action . '|' . $description), 1, $window, false, true)['allowed']
        && !($db instanceof \mysqli && rivetLogRowRecent($db, $type, $action, $description, $window))) {
        return true;
    }
    if (rivetRateLimit('logroomw-summary:' . sha1($type . '|' . $action), 1, $window, false, true)['allowed'] && function_exists('logAction')
        && !($db instanceof \mysqli && rivetLogRowRecent($db, $type, $action, $summaryText, $window))) {
        logAction($type, $action, $summaryText);
    }

    return false;
}

/**
 * IT-RT4: room to write one more refusal / failure log row. A refused request used to write a row every time (373 rows/s from one address), which fills
 * the disk and pushes real rows (a user's recognised sign-in) out of every row-bounded lookup. At most $max rows of this type+action per client address BUCKET
 * per $window seconds, and when $description is given an identical one is written once. A Redis counter filters the repeats cheaply; the database check
 * decides when Redis is down. @return bool true when the caller may write the row
 * IT-RT5: (1) the bucket is the sign-in bucket (rivetAddressBucket: an IPv6 /64), in the Redis key and in the database count; it was the exact address, so an
 * IPv6 client rotating interface ids inside its /64 wrote one row per request. (2) $globalMax rows per type+action per window across ALL addresses, so
 * a botnet cannot flood either. (3) $capLike gives a family of rows (for example the MFA ones) its own per-bucket cap: a description pattern. (4) The database
 * path takes a short lock per (type, action, bucket) until the request ends, so parallel refusals with Redis down cannot each see "no row yet". (5) A
 * suppressed repeat of a deduplicated row bumps a running "(N refused in this window)" in that row (at most every 30 s), so an attack's size is still visible.
 */
function rivetLogRoom(\mysqli $db, string $type, string $action, string $ip, int $max = 10, int $window = 300, ?string $description = null, int $globalMax = 400, string $capLike = ''): bool
{
    if ($description !== null && function_exists('logDescriptionStored')) {
        // IT-RT15: compare the text logAction really stores. IT-RT16: normalised EXACTLY ONCE, with the 1000-byte cut: logDescriptionStored() is not idempotent
        // (a backslash-backslash-quote turns into backslash-quote and then into a bare quote) and a description over 1000 bytes was compared uncut, so the dedupe missed and wrote
        // a row per refusal; the note below is told the text is final.
        $description = logDescriptionStored($description, true);
    }
    $bucket = rivetAddressBucket($ip);
    $key = 'logroom:' . sha1($type . '|' . $action . '|' . $bucket . '|' . ($description ?? '') . '|' . $capLike);
    if (!rivetRateLimit($key, $description !== null ? 1 : $max, $window)['allowed']) {
        if ($description !== null) {
            rivetLogRoomNote($db, $type, $action, $bucket, $description, $window, true);
        }

        return false;
    }
    $lock = 'logroom:' . $type . '|' . $action . '|' . $bucket;
    // IT-RT7: with Redis the per-bucket cap above already serialises most repeats, so the lock waits up to a second instead of dropping a legitimate concurrent row
    // (60 parallel failures from one /64 wrote 3 rows where the cap allows 10); without Redis it stays a zero-wait lock (the refusal is then the cap).
    // IT-RT16: the wait is ONE second with Redis down as well. The zero wait dropped the row of every request that met a parallel one from the same bucket (no row, so no count), and the
    // endpoints whose brake IS these rows (Comet webhook, integration token) were passed by about as many guesses as the attacker had parallel connections. The lock is per address
    // bucket, so only the attacker's own parallel requests (and its NAT neighbours) queue behind one another; a request that waits the full second still answers.
    $gotLock = rivetSigninLock($db, $lock, 1);   // held to the end of the request: the caller writes its row next
    if (!$gotLock) {
        return false;   // a parallel refusal from this bucket is writing its row right now
    }
    try {
        $floor = rivetLogsFloorIdSince($db, $window);
        $same = $description ?? '';
        $now = rivetGuardNow($db);
        $likeSql = $capLike !== '' ? ' AND log_description LIKE ?' : '';
        $cond = rivetBucketSql($bucket);   // IT-RT7: the bucket is matched in SQL, one row comes back
        $stmt = $db->prepare("SELECT COUNT(*), COALESCE(SUM($cond), 0), COALESCE(SUM($cond AND (log_description = ? OR log_description LIKE ?)), 0) FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ?$likeSql
            AND log_created_at > ($now - INTERVAL " . max(1, $window) . " SECOND)");
        if (!$stmt) {
            return true;
        }
        // IT-RT16: the note rewrites a row to (text cut to RIVET_LOGROOM_BASE bytes) + ' (at least N refused in this window)'; a long text is therefore recognised by its prefix
        $dupLike = strlen($same) > RIVET_LOGROOM_BASE
            ? addcslashes(mb_strcut($same, 0, RIVET_LOGROOM_BASE, 'UTF-8'), '%_\\') . '%'
            : addcslashes($same, '%_\\') . ' (%refused in this window)';
        if ($capLike !== '') {
            $stmt->bind_param('ssisss', $same, $dupLike, $floor, $type, $action, $capLike);
        } else {
            $stmt->bind_param('ssiss', $same, $dupLike, $floor, $type, $action);
        }
        $stmt->execute();
        $all = 0;
        $n = 0;
        $dup = 0;
        $stmt->bind_result($all, $n, $dup);
        $stmt->fetch();
        $stmt->close();
        if ($description !== null && $dup > 0) {
            rivetSigninLockRelease($db, $lock);
            rivetLogRoomNote($db, $type, $action, $bucket, $description, $window, true);   // IT-RT8: counted from the database path too (Redis down)

            return false;
        }
        // IT-RT8: the FIRST row per distinct description (an account or an address pair under attack) in a window is reserved: it is written even when the family's
        // ceiling is full (up to a small reserve pool above the ceiling), so a flood of other rows cannot make the one that names the target disappear.
        // IT-RT9: the reserve is a SMALL separate pool (an eighth of the ceiling, at least 5 rows), not a second ceiling: it was up to twice the ceiling, which doubled the
        // flood a family could write (800 rows per 5 minutes) and still let invented names use the whole second half
        $reservePool = max(5, intdiv($globalMax + 7, 8));
        $reserved = $description !== null && $all < $globalMax + $reservePool && $n < $max
            && rivetRateLimit('logroom-first:' . sha1($type . '|' . $action . '|' . $description), 1, $window, false, true)['allowed'];
        if ($all >= $globalMax && !$reserved) {
            rivetLogRoomCeiling($db, $type, $action, $ip, $window, $globalMax, $capLike);
            rivetSigninLockRelease($db, $lock);

            return false;
        }
        if ($n >= $max) {
            rivetSigninLockRelease($db, $lock);   // IT-RT8: it was left held to the end of the request

            return false;
        }
        if ($reserved && $all >= $globalMax) {
            return true;
        }
        // IT-RT7: the all-addresses ceiling is spent only now that a row will be written. It used to be spent by every ATTEMPT, so one address sending 400 refused
        // requests with new e-mails used the whole site's allowance for the window although the per-bucket check refused them all (no row written).
        if (!rivetRateLimit('logroom-all:' . sha1($type . '|' . $action . '|' . $capLike), max(1, $globalMax), $window, false, true)['allowed']) {
            rivetLogRoomCeiling($db, $type, $action, $ip, $window, $globalMax, $capLike);
            rivetSigninLockRelease($db, $lock);

            return false;
        }

        return true;
    } catch (\Throwable $e) {
        return true;
    }
}

/** IT-RT16: bytes of a deduplicated description kept in front of the ' (at least N refused in this window)' suffix (the column holds 1000). */
const RIVET_LOGROOM_BASE = 930;

/**
 * IT-RT7: the all-addresses ceiling of one row family was reached: write ONE summary row per family and window ("further rows suppressed") and an audit event, so
 * the attack's size and the fact that this family went quiet are on record. The dedupe is in the database (it holds without Redis). The row is written directly,
 * never through rivetLogRoom().
 */
function rivetLogRoomCeiling(\mysqli $db, string $type, string $action, string $ip, int $window, int $globalMax, string $capLike): void
{
    try {
        $text = "Further '$action' rows are suppressed: the ceiling of $globalMax rows per " . max(1, intdiv($window, 60)) . ' minutes across all addresses was reached' . ($capLike !== '' ? ' (' . rtrim($capLike, '%') . '...)' : '');
        // IT-RT8: count the suppressed refusals (Redis, or the local file counter without it) and keep that number in the summary row: 1st, 2nd, 4th, 8th... and every 30 s
        $ck = 'logroom-supp:' . sha1($type . '|' . $action . '|' . $capLike);
        $n = max(1, 1000000 - (int) rivetRateLimit($ck, 1000000, max(1, $window), false, true)['remaining']);   // IT-RT13: a store that cannot count answers remaining = limit (n 0): this refusal is at least 1
        $pow2 = $n > 0 && ($n & ($n - 1)) === 0;
        $floor = rivetLogsFloorIdSince($db, $window);
        $now = rivetGuardNow($db);
        $like = addcslashes($text, '%_\\') . '%';
        $stmt = $db->prepare("SELECT log_id FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_description LIKE ? AND log_created_at > ($now - INTERVAL " . max(1, $window) . ' SECOND) ORDER BY log_id DESC LIMIT 1');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('isss', $floor, $type, $action, $like);
        $stmt->execute();
        $have = $stmt->get_result();
        $row = $have ? $have->fetch_row() : null;
        $stmt->close();
        if ($row) {
            if ($n > 1 && ($pow2 || rivetRateLimit('logroom-supp-upd:' . sha1($ck), 1, 30, false, true)['allowed'])) {
                $d = $text . ' (' . $n . ' refused rows counted so far; more attempts than this were turned away earlier)';
                $up = $db->prepare('UPDATE logs SET log_description = ? WHERE log_id = ?');
                if ($up) {
                    $id = (int) $row[0];
                    $up->bind_param('si', $d, $id);
                    $up->execute();
                    $up->close();
                }
            }

            return;
        }
        $keepId = $GLOBALS['session_user_id'] ?? null;
        $keepIp = $GLOBALS['session_ip'] ?? null;
        $GLOBALS['session_user_id'] = 0;
        $GLOBALS['session_ip'] = $ip;
        try {
            logAction($type, $action, $text);
            \ITFlow\Audit\AuditService::record('auth.log_ceiling', null, 'log', null, 'blocked', $text);
        } finally {
            $GLOBALS['session_user_id'] = $keepId;
            $GLOBALS['session_ip'] = $keepIp;
        }
    } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) { /* the refusal itself is unaffected */ }
}

/**
 * IT-RT5: a repeat of a deduplicated refusal row was suppressed: count it (Redis) and, at most every 30 s, rewrite that row's description to carry
 * "(N refused in this window)". Quiet without Redis (there is no counter to read).
 */
function rivetLogRoomNote(\mysqli $db, string $type, string $action, string $bucket, string $description, int $window, bool $stored = false): void
{
    if (!$stored && function_exists('logDescriptionStored')) {
        $description = logDescriptionStored($description, true);   // IT-RT15/16: compare the text logAction really stores; a caller that already did it passes $stored = true (never normalised twice)
    }
    try {
        // IT-RT8: the counter also runs without Redis (a local file counter), so a database-only install records how many attempts were refused too
        $nk = 'logroom-n:' . sha1($type . '|' . $action . '|' . $bucket . '|' . $description);
        $n = max(1, 1000000 - (int) rivetRateLimit($nk, 1000000, max(1, $window), false, true)['remaining']);   // IT-RT13: as above
        // IT-RT7: the row is rewritten at the 1st, 2nd, 4th, 8th... refusal (so the number it shows is never more than half of the true one, however short the burst)
        // and otherwise at most every 30 s. It used to be only every 30 s: after a burst of 500 the row said 27.
        // IT-RT17: n stays 1 when the counter cannot count (its slice is full or the store is down): every suppressed repeat then ran the LIKE select below. A "first" refusal is not repeated within
        // 30 s whatever the store says: once per request (static) and once per 30 s per host when APCu is available (a counting store would have said n >= 2 for a repeat anyway)
        if ($n === 1) {
            static $seen = [];
            if (isset($seen[$nk])) {
                return;
            }
            $seen[$nk] = true;
            if (function_exists('apcu_add') && PHP_SAPI !== 'cli' && @ini_get('apc.enabled') && !@apcu_add('rivetit:lrn:' . $nk, 1, 30)) {
                return;
            }
        }
        $pow2 = $n > 0 && ($n & ($n - 1)) === 0;
        if (!$pow2 && $n > 50 && !rivetRateLimit('logroom-upd:' . sha1($nk), 1, 30, false, true)['allowed']) {   // IT-RT9: every refusal up to 50 rewrites the row, then powers of two and every 30 s
            return;
        }
        $floor = rivetLogsFloorIdSince($db, $window);
        $base = mb_strcut($description, 0, RIVET_LOGROOM_BASE, 'UTF-8');
        $like = addcslashes($base, '%_\\') . '%';
        $stmt = $db->prepare('SELECT log_id, log_ip, log_description FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_description LIKE ? ORDER BY log_id DESC LIMIT 50');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('isss', $floor, $type, $action, $like);
        $stmt->execute();
        $res = $stmt->get_result();
        $id = 0;
        $cur = '';
        while ($res && ($r = $res->fetch_row())) {
            if (rivetAddressBucket((string) $r[1]) === $bucket) {
                $id = (int) $r[0];
                $cur = (string) $r[2];
                break;
            }
        }
        $stmt->close();
        $d = $base . ' (at least ' . $n . ' refused in this window)';   // IT-RT9: a lower bound: the last burst before the window ends is not flushed
        // IT-RT16: with a store that cannot count (n stays 1) every repeat used to rewrite the row to the very same text: no write when nothing would change
        if ($id > 0 && $cur !== $d) {
            $up = $db->prepare('UPDATE logs SET log_description = ? WHERE log_id = ?');
            if ($up) {
                $up->bind_param('si', $d, $id);
                $up->execute();
                $up->close();
            }
        }
    } catch (\Throwable $e) { /* the count is a convenience */ }
}

/**
 * Sign-in throttle (Redis, through RivetCore, for the address buckets; the per-account ceiling is also kept in the database, so it holds with
 * Redis down). A guard against password guessing, on top of the per-account lockout.
 *  - 30 attempts per address every 5 minutes;
 *  - 10 attempts per (account, address) every 5 minutes: a guesser is stopped from ITS address and cannot lock the real user out;
 *  - the account-wide ceiling against guessing spread over many addresses, an address that has signed in to the account before is exempt: 60
 *    failed passwords per 5 minutes, but only 10 failed second-factor codes ($email prefixed 'mfa:' or 'pmfa:'). Counted from the failed-sign-in
 *    rows in the database (web password failures only; second-factor codes are counted across web and mobile), so it does not fail open without Redis.
 * Requests already refused by an earlier bucket do not count against the later ones. @return int 0 when allowed, otherwise seconds to wait
 */
function rivetLoginThrottle(string $email, string $ip, bool $keyless = false): int
{
    $isMfa = (bool) preg_match('/^p?mfa:/', $email);
    $budget = $isMfa ? RIVET_LOGIN_ACCOUNT_BUDGET_MFA : RIVET_LOGIN_ACCOUNT_BUDGET_PASSWORD;
    // IT-RT2: an IPv6 client owns a whole /64, so the address buckets are keyed on the /64 (one address per guess would otherwise dodge them).
    $rawIp = $ip;   // IT-RT3: the recognised-address check needs the real address; only the counting keys use the bucket
    $ip = rivetAddressBucket($ip);
    // The shared per-address bucket is spent by the password step only: a second-factor step of the same sign-in no longer counts twice against it
    // (it halved how many people behind one office address could sign in); the pair and account buckets below still cap code guessing.
    if (!$isMfa) {
        $byIp = rivetRateLimit('login:ip:' . $ip, 30, 300, false, true);   // IT-RT9: a local counter takes over when Redis is down
        // IT-RT10: an address that has signed in to THIS account before is not locked out of it by the shared per-address bucket (one host of an office or a /64 spending the 30
        // used to lock the recognised users out as well); the pair bucket (10 a 5 minutes) and the database-counted account ceiling below still bound what it can guess
        if (!$byIp['allowed'] && !($email !== '' && rivetLoginRecognisedIp($email, $rawIp))) {
            return max(1, (int) $byIp['retry_after']);
        }
    }
    $acct = hash('sha256', strtolower($email));
    $byPair = rivetRateLimit('login:pair:' . $acct . ':' . $ip, 10, 300, false, true);
    if (!$byPair['allowed']) {
        return max(1, (int) $byPair['retry_after']);
    }
    // IT-RT4: $keyless = the hidden login key is required and this request did not present it for an agent e-mail. Such an attempt is not a guess at the account's
    // password (the key is checked before any password), so it must not spend the account-wide bucket key holders use: strangers without the key could otherwise lock
    // key-holding agents out of the web from new networks.
    // IT-RT7: but it is charged to a bucket of its own (and to the typed-name rows in the database), with the same budget as every other name. It used to be charged
    // to nothing, so after 60 keyless attempts an agent e-mail still answered 401 while a department or invented e-mail answered 429: a stranger without the
    // key could tell which e-mails are agents. The keyless bucket refuses keyless attempts only.
    $byAccount = rivetRateLimit($keyless ? 'login:acctk:' . $acct : 'login:acct:' . $acct, $budget, 300);
    if ($keyless) {
        $overDb = rivetLoginTypedFailures($email, 300, false) >= $budget;
    } else {
        // by account id (a real account), and by the typed name when no account has it (an invented name): the same two queries run for every name
        $plain = $email === '' ? '' : (string) preg_replace('/^p?mfa:/', '', $email);
        $overDb = rivetAccountFailures($plain, $isMfa ? 'mfa' : 'password') >= $budget
            || (!$isMfa && rivetLoginTypedFailures($plain, 300, true) >= $budget);
    }
    if (!$byAccount['allowed'] || $overDb) {
        $recognised = rivetLoginRecognisedIp($email, $rawIp);
        // IT-RT3: the exemption keeps the real user in while someone guesses from elsewhere, but it must not hand a free second-factor guessing
        // budget to anyone who shares a recognised address (office NAT, CGNAT) and has the password, least of all with Redis down (the pair bucket
        // is Redis-only). A recognised address gets its own database-counted ceiling for second-factor failures: the same 10 per 5 minutes.
        if ($recognised && $isMfa && rivetAccountFailures((string) preg_replace('/^p?mfa:/', '', $email), 'mfa', 300, $rawIp) >= RIVET_LOGIN_ACCOUNT_BUDGET_MFA) {
            $recognised = false;
        }
        if (!$recognised) {
            return max(1, (int) ($byAccount['retry_after'] ?: 300));
        }
    }

    return 0;
}

/**
 * IT-RT3: true when the account-wide second-factor budget is spent for $email and $rawIp has no recognised-address exemption left (the exemption ends
 * when that address has itself failed the budget's worth of codes). Used by the mobile / employee API; the web goes through rivetLoginThrottle().
 */
function rivetMfaAccountRefused(string $email, string $rawIp): bool
{
    if (rivetAccountFailures($email, 'mfa') < RIVET_LOGIN_ACCOUNT_BUDGET_MFA) {
        return false;
    }
    if (!rivetLoginRecognisedIp($email, $rawIp)) {
        return true;
    }

    return rivetAccountFailures($email, 'mfa', 300, $rawIp) >= RIVET_LOGIN_ACCOUNT_BUDGET_MFA;
}

/** IT-RT4: the one lock key of an account's second-factor step, shared by the web (agent and department) and the mobile / employee API. */
function rivetMfaLockKey(int $userId): string
{
    return 'apisignin:u' . $userId . ':mfa';
}

/**
 * IT-RT4: the gate of the WEB second-factor step (agent 'mfa:' and department 'pmfa:'). The cheap refusal (the database-counted account ceiling) runs
 * WITHOUT the lock, so a password holder flooding the step after the 10-code budget is spent no longer queues the real user behind 3-second lock waits (the
 * lock was taken first and held to the end of the request). Only a request that is going to verify a code takes the lock, shared with the API step
 * (rivetMfaLockKey), so a mixed web + API burst cannot exceed the 10-code budget; it is released again at once when the counters refuse.
 * On success the lock stays held to the end of the request (the caller writes its failure row first). $busy = the lock could not be had (answer "retry
 * in a moment", do not log it as Throttled). @return int seconds to wait (0 = go ahead and verify)
 */
function rivetWebMfaGate(\mysqli $db, string $throttleKey, int $userId, string $ip, bool &$busy): int
{
    $busy = false;
    $plain = (string) preg_replace('/^p?mfa:/', '', $throttleKey);
    if (rivetMfaAccountRefused($plain, $ip)) {
        return 300;
    }
    $lock = rivetMfaLockKey($userId);
    if (!rivetSigninLock($db, $lock, 2)) {
        $busy = true;

        return 1;
    }
    $wait = rivetLoginThrottle($throttleKey, $ip);
    if ($wait > 0) {
        rivetSigninLockRelease($db, $lock);
    }

    return $wait;
}

/**
 * Failures one address may have for one submitted name / for one account, and across every name, inside 5 minutes (mobile and employee API sign-in).
 * IT-RT5: the per-address counts are per address BUCKET (an IPv6 /64), the unit the recognised-address check and the web buckets use. The per-account
 * count ('pair') only counts failure rows that carry NO typed-identifier tag (a failed passkey assertion): an account has two identifiers (e-mail, display
 * name), and counting their tagged rows together reached the limit (and a 429) for a real account sooner than for an invented name, which confirmed it exists.
 */
const RIVET_API_SIGNIN_PAIR_LIMIT = 5;
const RIVET_API_SIGNIN_ADDRESS_LIMIT = 25;
/** IT-RT7: failures one address bucket may collect across all names when some account has signed in from it (shared office / CGNAT relief), instead of no limit at all. */
const RIVET_API_SIGNIN_ADDRESS_LIMIT_KNOWN = 100;
/** IT-RT6: failed password attempts one ACCOUNT may collect inside 5 minutes (every address, every spelling of its name) before an address that is not recognised for it is refused silently. */
const RIVET_API_SIGNIN_ACCOUNT_LIMIT = 25;
/** IT-RT6: a password attempt from an address not recognised for the account waits (RIVET_API_SIGNIN_DELAY_STEP_MS per failure beyond the 4th for that typed name, at most RIVET_API_SIGNIN_DELAY_MAX_MS). */
const RIVET_API_SIGNIN_DELAY_STEP_MS = 75;
const RIVET_API_SIGNIN_DELAY_MAX_MS = 1500;

/**
 * IT-RT3: the marker a sign-in failure row carries for the identifier that was typed (a short keyed hash; the name itself is not written).
 * IT-RT4: (1) canonical under the SAME collation the account lookup uses (users.user_name / user_email are utf8mb4_general_ci, which ignores accents and
 * case): 'tëch@x', 'téch@x' and 'tech@x' find the same account, but used to get different tags, so the per-identifier counter filled only for names that
 * resolve to nothing in common and an attacker could tell real accounts from invented ones by the 429 on the 6th request. The database's own sort key
 * (WEIGHT_STRING) is the canonical form, so whatever the collation treats as equal collides here too. (2) HMAC under a server secret instead of a bare
 * SHA-256, so a log export cannot be used to test candidate passwords (people type their password into the name field) offline.
 */
function rivetApiSigninIdentTag(string $identifier, ?\mysqli $db = null): string
{
    $id = trim($identifier);
    $canon = null;
    $db ??= $GLOBALS['mysqli'] ?? null;
    if ($db instanceof \mysqli) {
        try {
            $stmt = $db->prepare('SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE utf8mb4_general_ci))');
            if ($stmt) {
                $stmt->bind_param('s', $id);
                $stmt->execute();
                $w = null;
                $stmt->bind_result($w);
                if ($stmt->fetch() && is_string($w) && $w !== '') {
                    $canon = 'w:' . $w;
                }
                $stmt->close();
            }
        } catch (\Throwable $e) { /* the PHP fallback below */ }
    }
    if ($canon === null) {   // no database handle: strip accents and fold case in PHP (close to general_ci)
        $n = class_exists('\\Normalizer') ? \Normalizer::normalize($id, \Normalizer::FORM_KD) : $id;
        $canon = 'p:' . mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', (string) $n), 'UTF-8');
    }
    $secret = hash('sha256', 'rivet-api-signin-ident|' . (string) ($GLOBALS['config_settings_enc_key'] ?? ''));

    return '[k:' . substr(hash_hmac('sha256', $canon, $secret), 0, 16) . ']';
}

/**
 * IT-RT3: one query, the same for a name that exists and a name that does not: how many failed mobile/employee sign-ins this address has in 5 minutes
 * in all ('addr'), for this account ('pair', $uid < 1 matches nothing) and for this typed identifier ('ident'). IT-RT4: 'identAll' counts the typed
 * identifier across EVERY address, for known and unknown names alike (the ceiling that used to exist only for real accounts).
 * @return array{addr:int,pair:int,ident:int,identAll:int,acct:int}
 * IT-RT6: 'acct' = every failure row of the account (any address, any spelling of its name, passkey rows too): the account-keyed counter. For a name that is not an
 * account ($uid < 1) it counts nothing here and the gate uses 'identAll' (the typed name acts as a fake account), so the same query and the same code path run.
 */
function rivetApiSigninCounts(\mysqli $db, string $ip, int $uid, string $tag): array
{
    $out = ['addr' => 0, 'pair' => 0, 'ident' => 0, 'identAll' => 0, 'acct' => 0];
    try {
        $floor = rivetLogsFloorIdSince($db, 300);
        $like = '%' . $tag . '%';
        $match = $uid > 0 ? $uid : -1;
        $now = rivetGuardNow($db);
        // IT-RT7: the address bucket (IPv4, or an IPv6 /64) is matched in SQL, so ONE row comes back whatever the number of failing addresses
        $cond = rivetBucketSql(rivetAddressBucket($ip));
        $stmt = $db->prepare("SELECT COUNT(*) AS n,
                COALESCE(SUM(log_description LIKE ?), 0) AS ident_all,
                COALESCE(SUM(log_user_id = ?), 0) AS acct,
                COALESCE(SUM($cond), 0) AS addr,
                COALESCE(SUM($cond AND log_user_id = ? AND log_description NOT LIKE '%[k:%'), 0) AS pair,
                COALESCE(SUM($cond AND log_description LIKE ?), 0) AS ident
            FROM logs WHERE log_id > ? AND log_type = 'API Login' AND log_action IN ('Failed','MFA Failed') AND log_created_at > ($now - INTERVAL 5 MINUTE)");
        if (!$stmt) {
            return $out;
        }
        $stmt->bind_param('siisi', $like, $match, $match, $like, $floor);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && ($r = $res->fetch_assoc())) {
            $out = ['addr' => (int) $r['addr'], 'pair' => (int) $r['pair'], 'ident' => (int) $r['ident'], 'identAll' => (int) $r['ident_all'], 'acct' => (int) $r['acct']];
        }
        $stmt->close();
    } catch (\Throwable $e) {
        // counted as zero; the account-wide DB ceiling still applies
    }

    return $out;
}

/**
 * IT-RT5: true when $ip's bucket has completed ANY successful sign-in (web, department portal or mobile API, any account) in the last 30 days. The
 * address-wide API caps are skipped for such an address (one person behind a shared office / CGNAT address could otherwise lock every mobile sign-in
 * from it with 25 invented names). The decision looks at the ADDRESS only, never at the typed name, so it cannot tell a real account from an invented one.
 * Redis remembers it (rivetRecognisedRemember); the log is the fallback, read only when a cap is actually reached.
 */
function rivetAddressRecognised(\mysqli $db, string $ip): bool
{
    $cache = &$GLOBALS['rivet_addr_recognised'];   // once per request and address (a global, so a long-running caller or a test can reset it)
    $cache ??= [];
    $bucket = rivetAddressBucket($ip);
    if (isset($cache[$bucket])) {
        return $cache[$bucket];
    }
    $found = false;
    $viaTable = rivetRecognisedTable($db, null, $bucket);   // IT-RT11: one indexed read of the recognition table (null: not updated to 2.6.238 yet, the old path below)
    if ($viaTable !== null) {
        return $cache[$bucket] = $viaTable;
    }
    try {
        if (rivetRedisGuardsOn() && ($client = rivetRedisProvider()->client()) && $client->get(rivetRecognisedAddrKey($ip)) !== null) {
            return $cache[$bucket] = true;
        }
    } catch (\Throwable $e) { /* the log below */ }
    try {
        $floor = rivetRecognisedFloor($db);
        $now = rivetGuardNow($db);
        $stmt = $db->prepare("SELECT 1 FROM logs WHERE log_id > ? AND log_type IN ('Login','Department Login') AND log_action IN ('Success','Success (API)') AND " . rivetBucketSql($bucket) . "
            AND log_created_at > ($now - INTERVAL 30 DAY) LIMIT 1");   // IT-RT7: the bucket is matched in SQL (no 1000-address cap, no per-address rows)
        if ($stmt) {
            $stmt->bind_param('i', $floor);
            $stmt->execute();
            $r = $stmt->get_result();
            $found = $r && $r->num_rows > 0;
            $stmt->close();
        }
    } catch (\Throwable $e) {
        $found = false;
    }

    return $cache[$bucket] = $found;
}

/**
 * IT-RT3: the gate in front of every password / second-factor check on the mobile and employee API. It answers a refusal the same way whether or not the
 * submitted name is a real account (the counters are keyed on the typed identifier and on the address, never on an "unknown names" bucket), and it
 * holds the per-account lock only for the few milliseconds of "count, then write a reservation row", NOT across Argon2 or the TOTP check: a flood of
 * wrong passwords for one account used to queue the real user behind 5-second lock waits. The reservation is the failure row itself (written before the
 * check, so parallel guesses see each other); the caller turns it into a non-counting row with rivetApiSigninSettle() when the check passes.
 * IT-RT5: the PASSWORD step has no account-keyed refusal any more: every refusal there is decided by the typed identifier and the address alone (a real
 * account was refused by its own account-wide counter, an invented name was not, which made the 429 an existence test). The account-wide ceiling still
 * guards the second-factor step, which is only reached with the right password.
 * IT-RT6: the password step is also throttled by ACCOUNT (see $accountLayer): a delay that grows with the failures of the typed name, and from RIVET_API_SIGNIN_ACCOUNT_LIMIT
 * failures (all spellings, all addresses) a SILENT refusal for an address the account has never signed in from.
 * $kind 'password' | 'mfa'. @return int the reservation row's log_id (> 0) when the attempt may proceed, 0 when refused (429), -1 when the lock was busy (429 "busy"), -2 when the
 * attempt must be answered as a plain wrong password WITHOUT checking it (the caller verifies a dummy hash and answers 401; nothing is written).
 */
function rivetApiSigninGate(\mysqli $db, string $ip, string $identifier, int $uid, string $email, string $kind, string $description): int
{
    $tag = rivetApiSigninIdentTag($identifier, $db);
    $isMfa = $kind === 'mfa';
    // IT-RT6: the account-keyed layer of the PASSWORD step. The typed name was resolved to an account by the caller (e-mail and display name, any case or accent,
    // find the same account); a name that is not an account gets a fake record of the same shape (its own typed name stands in for the account, a fake e-mail
    // stands in for the recognised-address lookup), so the same queries and the same code path run for both.
    // IT-RT8: the order is now (1) the cheap refusals (429) with NO delay, (2) the account decision (silent / delay) and the lock, (3) the account decision AGAIN
    // under the lock (a parallel burst cannot pass the ceiling), (4) the reservation row (written for a silent refusal too, so the per-bucket caps, the typed-name
    // counts and the delay trip for a real and an invented name alike), (5) the lock is released and only then the progressive delay runs, for a real and an
    // invented name alike (a refused request never sleeps, so 429s cannot hold PHP workers).
    $lookupEmail = $email !== '' ? $email : 'unknown-account-' . $tag . '@invalid';
    $accountDecision = static function () use ($db, $ip, $uid, $tag, $lookupEmail, $isMfa): array {   // [silent, delay ms]
        if ($isMfa) {
            return [false, 0];
        }
        $c = rivetApiSigninCounts($db, $ip, $uid, $tag);
        $acct = $uid > 0 ? $c['acct'] : $c['identAll'];
        if ($c['identAll'] < 5 && $acct < RIVET_API_SIGNIN_ACCOUNT_LIMIT) {
            return [false, 0];
        }
        // a failure count that matters: only now ask whether this address is one the ACCOUNT has signed in from (so a stranger cannot lock the real user out of their usual network)
        if (rivetLoginRecognisedIp($lookupEmail, $ip)) {
            return [false, 0];
        }

        return [$acct >= RIVET_API_SIGNIN_ACCOUNT_LIMIT, min(RIVET_API_SIGNIN_DELAY_MAX_MS, max(0, $c['identAll'] - 4) * RIVET_API_SIGNIN_DELAY_STEP_MS)];
    };
    $refused = static function () use ($db, $ip, $uid, $email, $lookupEmail, $tag, $isMfa): bool {
        $c = rivetApiSigninCounts($db, $ip, $uid, $tag);
        if ($c['ident'] >= RIVET_API_SIGNIN_PAIR_LIMIT || $c['pair'] >= RIVET_API_SIGNIN_PAIR_LIMIT) {
            return true;
        }
        // IT-RT7: the two ceilings that span addresses. Recognition counts only when it is recognition of THIS account at THIS address (the same lookup runs
        // for an invented name, with a fake e-mail that nobody has signed in with). A sign-in by ANY other account used to lift both caps, so anyone holding
        // one valid account could sign in from a set of addresses first and then guess every other account's password from them. An address that some
        // account signed in from (an office or CGNAT address) still gets relief from the address-wide flood brake, but only up to a finite
        // RIVET_API_SIGNIN_ADDRESS_LIMIT_KNOWN, never from the per-identifier cap. Read lazily: only when a cap is reached.
        if ($c['addr'] >= RIVET_API_SIGNIN_ADDRESS_LIMIT || $c['identAll'] >= RIVET_API_SIGNIN_ADDRESS_LIMIT) {
            if (!rivetLoginRecognisedIp($lookupEmail, $ip)) {
                if ($c['identAll'] >= RIVET_API_SIGNIN_ADDRESS_LIMIT) {
                    return true;
                }
                if ($c['addr'] >= RIVET_API_SIGNIN_ADDRESS_LIMIT_KNOWN || !rivetAddressRecognised($db, $ip)) {
                    return true;
                }
            }
        }
        if (!$isMfa) {
            return false;
        }
        // the account-wide second-factor ceiling (the same query runs for a name that does not exist, with an empty e-mail)
        return rivetMfaAccountRefused($email, $ip);
    };
    if ($refused()) {
        return 0;   // cheap refusal first: no delay, no lock
    }
    $lockKey = 'apisignin:' . ($uid > 0 ? 'u' . $uid : 'n' . $tag) . ':' . $kind;
    if (!rivetSigninLock($db, $lockKey, 1)) {
        return -1;
    }
    $silent = false;
    $delayMs = 0;
    $result = 0;
    try {
        if ($refused()) {   // a parallel request may have written its reservation in between
            return 0;
        }
        [$silent, $delayMs] = $accountDecision();   // IT-RT8: re-checked under the lock (the ceiling was read outside it and a parallel burst passed it)
        $GLOBALS['session_user_id'] = max(0, $uid);
        $GLOBALS['session_ip'] = $ip;
        logAction('API Login', $isMfa ? 'MFA Failed' : 'Failed', $description . ' ' . $tag);   // the reservation; a silent refusal leaves it as an ordinary failure row
        $result = max(1, (int) $db->insert_id);
    } finally {
        rivetSigninLockRelease($db, $lockKey);
    }
    if ($silent) {
        // one audit row per address bucket and window, for a real and an invented name alike (the owner can see the guessing in the log)
        // IT-RT9: the description names the account (its id) or the typed name's hash tag, so the log room's one-row-per-description dedupe is per target, not one row per address bucket for ALL accounts
        $note = $uid > 0 ? 'Sign-in throttled: the account #' . $uid . ' has had ' . RIVET_API_SIGNIN_ACCOUNT_LIMIT . ' or more failed password attempts in 5 minutes (mobile / employee API)' : 'Sign-in throttled for an unknown account ' . $tag . ' (mobile / employee API)';
        if (rivetLogRoom($db, 'API Login', 'Throttled', $ip, 10, 300, $note)) {
            $GLOBALS['session_user_id'] = max(0, $uid);
            $GLOBALS['session_ip'] = $ip;
            logAction('API Login', 'Throttled', $note);
        }
        // IT-RT8: ONE audit event and ONE alert per account and window (it was one per attacking bucket, up to 400, and named the victim as the actor)
        // IT-RT16: the local dedupe counter fails open when its shared slice is full (about 34 blocked addresses fill it), which made this an audit event per refused request; the audit table's
        // own recent row for the same account is the second opinion
        if (rivetRateLimit('apisignin-ceil:' . sha1(($uid > 0 ? 'u' . $uid : 'n' . $tag)), 1, 300, false, true)['allowed'] && !rivetAuditRecent($db, 'auth.api_signin_ceiling', $uid > 0 ? (string) $uid : null, $note, 300)) {   // IT-RT9: local counter when Redis is down (the dedupe failed open: an audit event per refused request)
            try {
                \ITFlow\Audit\AuditService::record('auth.api_signin_ceiling', null, 'user', $uid > 0 ? $uid : null, 'failed', $note);
            } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) { /* the log row above is the record */ }
            // IT-RT9: ONE bell notice per 10 minutes for the whole install (it was one per targeted account and window, to every agent, naming the e-mail: N accounts x A
            // agents rows every 5 minutes), to administrators only; the accounts are in the audit events above
            if (function_exists('appNotify') && rivetRateLimit('apisignin-alert', 1, 600, false, true)['allowed']) {
                try {
                    appNotify('Security', 'Repeated failed mobile / employee API sign-ins: one or more accounts are being guessed. Further guesses from addresses an account does not use are answered as a wrong password without being checked. See the audit log (auth.api_signin_ceiling) for the accounts.', null, 0, 0, false, true);
                } catch (\Throwable $e) { /* the audit event is the record */ }
            }
        }
    }
    if ($delayMs > 0) {
        usleep($delayMs * 1000);   // after every cheap refusal and after the lock: only an answered request waits
    }

    return $silent ? -2 : $result;
}

/**
 * IT-RT3: the attempt passed its check: its reservation row stops counting as a failure.
 * IT-RT4: and stops reading like one: the row said '<name> failed password on mobile API login' for every SUCCESSFUL sign-in, in the admin log viewer and in
 * exports. The new text names the step that passed; the account is in log_user_id.
 */
function rivetApiSigninSettle(\mysqli $db, int $reservationId, string $newAction): void
{
    if ($reservationId > 0) {
        $a = $db->real_escape_string($newAction);
        $d = $db->real_escape_string('Mobile / employee API sign-in step passed (' . $newAction . ')');
        @$db->query("UPDATE logs SET log_action = '$a', log_description = '$d' WHERE log_id = " . $reservationId . " AND log_type = 'API Login'");
    }
}

/** Requests per minute allowed for each authenticated REST API token / key / user (Administration > Redis). Default 300. */
function rivetApiRateLimitPerMinute(?\mysqli $db = null): int
{
    $db ??= $GLOBALS['mysqli'] ?? null;
    if ($db) {
        try {
            $res = $db->query('SELECT config_api_rate_limit FROM settings WHERE company_id = 1');
            $row = $res ? $res->fetch_assoc() : null;
            $n = (int) ($row['config_api_rate_limit'] ?? 0);
            if ($n >= 10) {
                return min($n, 100000);
            }
        } catch (\Throwable $e) { /* before the migration: the default applies */ }
    }

    return 300;
}
