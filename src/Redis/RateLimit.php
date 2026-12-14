<?php

namespace ITFlow\Redis;

use ITFlow\Core\Adapter\Redis\GlobalRedisClientProvider;
use RivetCore\Redis\RateLimiter;

/**
 * Compatibility shim over RivetCore's RateLimiter; same static API; keys are `<per-install prefix>rl:<bucket>` (IT-RT6: rivetRedisKeyPrefix()).
 * Fails open (allowed) if Redis - or the rivet-core package - is unavailable.
 *
 * @deprecated since 26.10.26 use \RivetCore\Redis\RateLimiter (new RateLimiter(new GlobalRedisClientProvider(), rivetRedisKeyPrefix())). Kept for all of 1.x, removed in 2.0 (docs/DEPRECATIONS.md).
 */
final class RateLimit
{
    /** @return array{allowed:bool, remaining:int, retry_after:int} */
    public static function hit(string $bucket, int $limit, int $windowSeconds): array
    {
        if (!class_exists(RateLimiter::class)) {
            return ['allowed' => true, 'remaining' => $limit, 'retry_after' => 0];
        }
        static $limiter = null;
        require_once __DIR__ . '/../../includes/redis_guards.php';   // IT-RT6: the per-install namespace
        $limiter ??= new RateLimiter(new GlobalRedisClientProvider(), rivetRedisKeyPrefix());

        return $limiter->hit($bucket, $limit, $windowSeconds);
    }
}
