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
 * IT-RT-IT-AUTH-3: true when $ip has completed a successful sign-in for an account with this e-mail in the last 30 days (web, department portal or
 * mobile API; all of them write a Login / Department Login "Success" row with the address). A recognised address is never throttled by the
 * account-wide ceiling below, so someone guessing from elsewhere cannot lock the real user out of their usual network.
 */
function rivetLoginRecognisedIp(string $email, string $ip): bool
{
    $db = $GLOBALS['mysqli'] ?? null;
    if (!($db instanceof \mysqli) || $ip === '') {
        return false;
    }
    try {
        $stmt = $db->prepare("SELECT 1 FROM logs WHERE log_type IN ('Login','Department Login') AND log_action = 'Success' AND log_ip = ? AND log_created_at > (NOW() - INTERVAL 30 DAY)
            AND log_user_id IN (SELECT user_id FROM users WHERE user_email = ?) LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $e = strtolower($email);
        $stmt->bind_param('ss', $ip, $e);
        $stmt->execute();
        $found = $stmt->get_result();

        return $found && $found->num_rows > 0;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Sign-in throttle (Redis, through RivetCore; open if Redis is down). A guard against password guessing, on top of the per-account lockout.
 *  - 30 attempts per address every 5 minutes;
 *  - 10 attempts per (account, address) every 5 minutes: a guesser is stopped from ITS address and cannot lock the real user out;
 *  - 60 attempts per account (any address) every 5 minutes, the ceiling against guessing spread over many addresses; an address that has
 *    signed in to the account before is exempt from this one.
 * Requests already refused by an earlier bucket do not count against the later ones. @return int 0 when allowed, otherwise seconds to wait
 */
function rivetLoginThrottle(string $email, string $ip): int
{
    $byIp = rivetRateLimit('login:ip:' . $ip, 30, 300);
    if (!$byIp['allowed']) {
        return max(1, (int) $byIp['retry_after']);
    }
    $acct = hash('sha256', strtolower($email));
    $byPair = rivetRateLimit('login:pair:' . $acct . ':' . $ip, 10, 300);
    if (!$byPair['allowed']) {
        return max(1, (int) $byPair['retry_after']);
    }
    $byAccount = rivetRateLimit('login:acct:' . $acct, 60, 300);
    if (!$byAccount['allowed'] && !rivetLoginRecognisedIp($email, $ip)) {
        return max(1, (int) $byAccount['retry_after']);
    }

    return 0;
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
