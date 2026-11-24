<?php

/*
 * Redis-backed guards, through RivetCore: one-at-a-time locks (cron scripts, long operations) and abuse rate limits (sign-in, API).
 * Every guard FAILS OPEN: if Redis is down or the module is off, the work simply goes ahead as it did before these guards existed.
 */

require_once __DIR__ . '/event_bus.php';

function rivetRedisKeyPrefix(): string
{
    return class_exists('\RivetMSP\Core\CoreBridge') ? 'rivetmsp:' : 'rivetit:';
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

/**
 * @param bool $failClosed refuse (instead of allowing) when Redis is unavailable, switched off or errors; for credential-guessing surfaces
 * @return array{allowed:bool, remaining:int, retry_after:int} allowed when Redis is unavailable unless $failClosed
 */
function rivetRateLimit(string $bucket, int $limit, int $windowSeconds, bool $failClosed = false): array
{
    static $limiter = false;
    $unavailable = ['allowed' => !$failClosed, 'remaining' => $failClosed ? 0 : $limit, 'retry_after' => $failClosed ? $windowSeconds : 0];
    if ($limiter === false) {
        $limiter = rivetRedisGuardsOn() && class_exists(\RivetCore\Redis\RateLimiter::class) ? new \RivetCore\Redis\RateLimiter(rivetRedisProvider(), rivetRedisKeyPrefix()) : null;
    }
    if ($limiter === null) {
        return $unavailable;
    }
    if ($failClosed) {
        // IT-RT-IT-AUTH-5: RivetCore's RateLimiter::hit() swallows every Redis error (and a missing client) and answers "allowed", so the
        // $unavailable branch below was never reached and "fail closed" did nothing with Redis down. For a fail-closed caller the same
        // fixed-window counter (identical key layout and Lua) is run here directly, so a missing client or any Redis error refuses.
        try {
            $client = rivetRedisProvider()->client();
            if (!$client) {
                return $unavailable;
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
            return $unavailable;
        }
    }
    try {
        return $limiter->hit($bucket, $limit, $windowSeconds);
    } catch (\Throwable $e) {
        return $unavailable;
    }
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

/**
 * IT-RT3: a floor for "failures in the last $seconds seconds" that is bounded by TIME, not by a row count. rivetLogsFloorId() looks at the newest N
 * rows, so N newer rows of any type (a flood of GETs to a blocked login page wrote one 'Blocked' row each) pushed every counted failure out of the
 * window and the counters went quiet. log_id grows with time, so a binary search over the primary key finds the first row of the window in about 20
 * point lookups, and the counting query then scans exactly the rows written inside it (plus a minute of slack for clocks that differ a little).
 */
function rivetLogsFloorIdSince(\mysqli $db, int $seconds): int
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
        $stmt = $db->prepare("SELECT log_id, log_created_at >= (NOW() - INTERVAL $slack SECOND) FROM logs WHERE log_id >= ? ORDER BY log_id LIMIT 1");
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

        // IT-RT4: the search assumes log_created_at rises with log_id. Rows written by a connection on another clock (a different session zone) break
        // that and can push the result past real failures. logAction() now stamps every row on the company clock, but a row written some other way
        // must not be able to blind the counters either: never let the floor sit above the newest 25000 rows (the count queries filter by time too).
        return max(0, min($lo - 1, $hiMax - 25000));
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
    try {
        // IT-RT3: $apiOnly counts the mobile / employee API's own rows ('API Login'); the web counts both
        $types = $apiOnly ? "log_type = 'API Login'" : "log_type IN ('Login','API Login')";
        // IT-RT3: $fromIp narrows the count to one client address (an IPv6 address counts as its whole /64)
        $bucket = $fromIp === null ? null : rivetAddressBucket($fromIp);
        $v6 = $bucket !== null && str_ends_with($bucket, '/64');
        $ipSql = $bucket === null ? '' : ($v6 ? " AND log_ip LIKE '%:%'" : ' AND log_ip IN (?, ?)');
        $sel = $v6 ? 'log_ip, COUNT(*)' : 'COUNT(*)';
        $stmt = $db->prepare("SELECT $sel FROM logs WHERE log_id > ? AND $types AND log_action = ? AND log_created_at > (NOW() - INTERVAL $win SECOND)
            AND log_user_id IN (SELECT user_id FROM users WHERE user_email = ?)$ipSql" . ($v6 ? ' GROUP BY log_ip' : ''));
        if (!$stmt) {
            return 0;
        }
        if ($bucket !== null && !$v6) {
            $mapped = '::ffff:' . $bucket;
            $stmt->bind_param('issss', $floor, $action, $e, $bucket, $mapped);
        } else {
            $stmt->bind_param('iss', $floor, $action, $e);
        }
        $stmt->execute();
        if ($v6) {
            $res = $stmt->get_result();
            $n = 0;
            while ($res && ($r = $res->fetch_row())) {
                if (rivetAddressBucket((string) $r[0]) === $bucket) {
                    $n += (int) $r[1];
                }
            }
            $stmt->close();

            return $n;
        }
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

/** Per-account failure budget inside one 5-minute window. The password ceiling stays high (it guards against spread-out password guessing); the second factor gets a tight one, a 6-digit code must not be guessable at that rate. */
const RIVET_LOGIN_ACCOUNT_BUDGET_PASSWORD = 60;
const RIVET_LOGIN_ACCOUNT_BUDGET_MFA = 10;
/** IT-RT3: the mobile / employee API's own password ceiling, counted from 'API Login' rows only: a flood of web attempts (even keyless ones) must not lock key-holding mobile sign-ins. */
const RIVET_API_LOGIN_ACCOUNT_BUDGET_PASSWORD = 25;

/**
 * IT-RT-IT-AUTH-3: true when $ip has completed a successful sign-in for an account with this e-mail in the last 30 days (web, department portal or
 * mobile API; all of them write a Login / Department Login "Success" row with the address). A recognised address is never throttled by the
 * account-wide ceiling below, so someone guessing from elsewhere cannot lock the real user out of their usual network.
 * IT-RT2: bounded to the newest 400000 log rows, so it is a range scan of the primary key and not a scan of the whole table.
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
    if (rivetRecognisedCached($db, $email, $ip)) {
        return true;
    }
    // IT-RT3: $ip must be the RAW client address (rivetLoginThrottle() used to pass the '<hex>/64' bucket key here, which never matched a log_ip, so a
    // recognised IPv6 client was throttled). An IPv4 address is matched exactly; an IPv6 address is recognised when any address the account signed in
    // from in the last 30 days sits in the same /64 (a privacy-extension address rotates inside its /64 every day or so).
    $bucket = rivetAddressBucket($ip);
    $isV6 = str_ends_with($bucket, '/64');
    try {
        $floor = rivetLogsFloorId($db, 400000);
        $e = strtolower($email);
        if (!$isV6) {
            $mapped = '::ffff:' . $bucket;
            $stmt = $db->prepare("SELECT 1 FROM logs WHERE log_id > ? AND log_type IN ('Login','Department Login') AND log_action IN ('Success','Success (API)') AND log_ip IN (?, ?, ?) AND log_created_at > (NOW() - INTERVAL 30 DAY)
                AND log_user_id IN (SELECT user_id FROM users WHERE user_email = ?) LIMIT 1");
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('issss', $floor, $ip, $bucket, $mapped, $e);
            $stmt->execute();
            $found = $stmt->get_result();

            return $found && $found->num_rows > 0;
        }
        // IT-RT4: newest addresses first (it used to take the OLDEST 200 distinct ones), and a larger cap: a heavy IPv6 user lost the exemption on
        // the network they used most recently.
        $stmt = $db->prepare("SELECT log_ip FROM logs WHERE log_id > ? AND log_type IN ('Login','Department Login') AND log_action IN ('Success','Success (API)') AND log_ip LIKE '%:%' AND log_created_at > (NOW() - INTERVAL 30 DAY)
            AND log_user_id IN (SELECT user_id FROM users WHERE user_email = ?) GROUP BY log_ip ORDER BY MAX(log_id) DESC LIMIT 1000");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('is', $floor, $e);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_row())) {
            if (rivetAddressBucket((string) $r[0]) === $bucket) {
                return true;
            }
        }

        return false;
    } catch (\Throwable $e) {
        return false;
    }
}

/** IT-RT4: the Redis key of "this account signed in from this address" ($bucket is the IPv4 address or the IPv6 /64). */
function rivetRecognisedKey(int $userId, string $ip): string
{
    return rivetRedisKeyPrefix() . 'recog:' . $userId . ':' . hash('sha256', rivetAddressBucket($ip));
}

/** IT-RT4: remember for 30 days that user $userId signed in from $ip. Called from logAction() for every successful sign-in row. Fails quietly without Redis. */
function rivetRecognisedRemember(int $userId, string $ip): void
{
    if ($userId < 1 || $ip === '' || !rivetRedisGuardsOn()) {
        return;
    }
    try {
        $client = rivetRedisProvider()->client();
        if ($client) {
            $client->setex(rivetRecognisedKey($userId, $ip), 30 * 86400, '1');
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
 * IT-RT4: room to write one more refusal / failure log row. A refused request used to write a row every time (373 rows/s from one address), which fills
 * the disk and pushes real rows (a user's recognised sign-in) out of every row-bounded lookup. At most $max rows of this type+action per client address per
 * $window seconds, and when $description is given an identical one is written once. A Redis counter filters the repeats cheaply; the database check
 * decides when Redis is down. @return bool true when the caller may write the row
 */
function rivetLogRoom(\mysqli $db, string $type, string $action, string $ip, int $max = 10, int $window = 300, ?string $description = null): bool
{
    $key = 'logroom:' . sha1($type . '|' . $action . '|' . $ip . '|' . ($description ?? ''));
    if (!rivetRateLimit($key, $description !== null ? 1 : $max, $window)['allowed']) {
        return false;
    }
    try {
        $floor = rivetLogsFloorIdSince($db, $window);
        $same = $description ?? '';
        $stmt = $db->prepare("SELECT COUNT(*), COALESCE(SUM(log_description = ?), 0) FROM logs WHERE log_id > ? AND log_type = ? AND log_action = ? AND log_ip = ? AND log_created_at > (NOW() - INTERVAL " . max(1, $window) . " SECOND)");
        if (!$stmt) {
            return true;
        }
        $stmt->bind_param('sisss', $same, $floor, $type, $action, $ip);
        $stmt->execute();
        $n = 0;
        $dup = 0;
        $stmt->bind_result($n, $dup);
        $stmt->fetch();
        $stmt->close();
        if ($description !== null && (int) $dup > 0) {
            return false;
        }

        return (int) $n < $max;
    } catch (\Throwable $e) {
        return true;
    }
}

/**
 * Sign-in throttle (Redis, through RivetCore, for the address buckets; the per-account ceiling is also kept in the database, so it holds with
 * Redis down). A guard against password guessing, on top of the per-account lockout.
 *  - 30 attempts per address every 5 minutes;
 *  - 10 attempts per (account, address) every 5 minutes: a guesser is stopped from ITS address and cannot lock the real user out;
 *  - the account-wide ceiling against guessing spread over many addresses, an address that has signed in to the account before is exempt: 60
 *    failed passwords per 5 minutes, but only 10 failed second-factor codes ($email prefixed 'mfa:' or 'pmfa:'). Counted from the failed-sign-in
 *    rows in the database (web + mobile API together), so it does not fail open without Redis.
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
        $byIp = rivetRateLimit('login:ip:' . $ip, 30, 300);
        if (!$byIp['allowed']) {
            return max(1, (int) $byIp['retry_after']);
        }
    }
    $acct = hash('sha256', strtolower($email));
    $byPair = rivetRateLimit('login:pair:' . $acct . ':' . $ip, 10, 300);
    if (!$byPair['allowed']) {
        return max(1, (int) $byPair['retry_after']);
    }
    // IT-RT4: $keyless = the hidden login key is required and this request did not present it. Such an attempt is not a guess at the account's password
    // (the key is checked before any password), so it must not spend the account-wide Redis bucket: strangers without the key could otherwise lock
    // key-holding agents out of the web from new networks. It still spends the per-address and per-(account, address) buckets above.
    $byAccount = $keyless ? ['allowed' => true, 'remaining' => $budget, 'retry_after' => 0] : rivetRateLimit('login:acct:' . $acct, $budget, 300);
    $overDb = rivetAccountFailures($email === '' ? '' : (string) preg_replace('/^p?mfa:/', '', $email), $isMfa ? 'mfa' : 'password') >= $budget;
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

/** Failures one address may have for one submitted name / for one account, and across every name, inside 5 minutes (mobile and employee API sign-in). */
const RIVET_API_SIGNIN_PAIR_LIMIT = 5;
const RIVET_API_SIGNIN_ADDRESS_LIMIT = 25;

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
 * @return array{addr:int,pair:int,ident:int,identAll:int}
 */
function rivetApiSigninCounts(\mysqli $db, string $ip, int $uid, string $tag): array
{
    $out = ['addr' => 0, 'pair' => 0, 'ident' => 0, 'identAll' => 0];
    try {
        $floor = rivetLogsFloorIdSince($db, 300);
        $like = '%' . $tag . '%';
        $match = $uid > 0 ? $uid : -1;
        $stmt = $db->prepare("SELECT COALESCE(SUM(log_ip = ?), 0), COALESCE(SUM(log_ip = ? AND log_user_id = ?), 0), COALESCE(SUM(log_ip = ? AND log_description LIKE ?), 0), COALESCE(SUM(log_description LIKE ?), 0) FROM logs
            WHERE log_id > ? AND log_type = 'API Login' AND log_action IN ('Failed','MFA Failed') AND log_created_at > (NOW() - INTERVAL 5 MINUTE)");
        if (!$stmt) {
            return $out;
        }
        $stmt->bind_param('ssisssi', $ip, $ip, $match, $ip, $like, $like, $floor);
        $stmt->execute();
        $a = 0;
        $p = 0;
        $i = 0;
        $ia = 0;
        $stmt->bind_result($a, $p, $i, $ia);
        $stmt->fetch();
        $stmt->close();
        $out = ['addr' => (int) $a, 'pair' => (int) $p, 'ident' => (int) $i, 'identAll' => (int) $ia];
    } catch (\Throwable $e) {
        // counted as zero; the account-wide DB ceiling still applies
    }

    return $out;
}

/**
 * IT-RT3: the gate in front of every password / second-factor check on the mobile and employee API. It answers a refusal the same way whether or not the
 * submitted name is a real account (the counters are keyed on the typed identifier and on the address, never on an "unknown names" bucket), and it
 * holds the per-account lock only for the few milliseconds of "count, then write a reservation row", NOT across Argon2 or the TOTP check: a flood of
 * wrong passwords for one account used to queue the real user behind 5-second lock waits. The reservation is the failure row itself (written before the
 * check, so parallel guesses see each other); the caller turns it into a non-counting row with rivetApiSigninSettle() when the check passes.
 * $kind 'password' | 'mfa'. @return int the reservation row's log_id (> 0) when the attempt may proceed, 0 when refused (429), -1 when the lock was busy (429 "busy").
 */
function rivetApiSigninGate(\mysqli $db, string $ip, string $identifier, int $uid, string $email, string $kind, string $description): int
{
    $tag = rivetApiSigninIdentTag($identifier, $db);
    $isMfa = $kind === 'mfa';
    $refused = static function () use ($db, $ip, $uid, $email, $tag, $isMfa): bool {
        $c = rivetApiSigninCounts($db, $ip, $uid, $tag);
        if ($c['pair'] >= RIVET_API_SIGNIN_PAIR_LIMIT || $c['ident'] >= RIVET_API_SIGNIN_PAIR_LIMIT) {
            return true;
        }
        // IT-RT4: the two ceilings that span addresses are skipped for an address that has signed in to THIS account before (one person behind a
        // shared office / CGNAT address could otherwise lock every mobile and employee sign-in from it with 25 invented names). A name that does not
        // resolve to an account is never recognised anywhere, so it never gets the exemption; the pair, per-identifier and account counters still
        // apply to everyone.
        $recognised = $uid > 0 && $email !== '' && rivetLoginRecognisedIp($email, $ip);
        if (!$recognised && ($c['addr'] >= RIVET_API_SIGNIN_ADDRESS_LIMIT || $c['identAll'] >= RIVET_API_SIGNIN_ADDRESS_LIMIT)) {
            return true;
        }
        // the account-wide ceilings (the same two queries run for a name that does not exist, with an empty e-mail)
        $over = $isMfa ? rivetAccountFailures($email, 'mfa') >= RIVET_LOGIN_ACCOUNT_BUDGET_MFA
            : rivetAccountFailures($email, 'password', 300, null, true) >= RIVET_API_LOGIN_ACCOUNT_BUDGET_PASSWORD;
        if (!$over) {
            return false;
        }

        return $isMfa ? rivetMfaAccountRefused($email, $ip) : !rivetLoginRecognisedIp($email, $ip);
    };
    if ($refused()) {
        return 0;
    }
    $lockKey = 'apisignin:' . ($uid > 0 ? 'u' . $uid : 'n' . $tag) . ':' . $kind;
    if (!rivetSigninLock($db, $lockKey, 1)) {
        return -1;
    }
    try {
        if ($refused()) {   // a parallel request may have written its reservation in between
            return 0;
        }
        $GLOBALS['session_user_id'] = max(0, $uid);
        $GLOBALS['session_ip'] = $ip;
        logAction('API Login', $isMfa ? 'MFA Failed' : 'Failed', $description . ' ' . $tag);

        return max(1, (int) $db->insert_id);
    } finally {
        rivetSigninLockRelease($db, $lockKey);
    }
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
