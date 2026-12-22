<?php

declare(strict_types=1);

/**
 * Pub/Sub channel naming and SSE connection caps.
 *
 * IT-DS-139: Redis Pub/Sub is server-global (it ignores SELECT/database numbers), so two installs on one Redis server
 * shared the bare channel names "ticket.<id>" and "user.<id>.notifications". Every channel now carries a per-install
 * namespace that holds no secret (a hash of this install's directory and database name).
 * IT-DS-144: every SSE stream pins a PHP-FPM worker for up to a minute, so one principal may only hold a few at once: four (a phone app holds up to two,
 * and the web holds one per ticket window in view; hidden tabs hold none).
 */

/** Per-install channel namespace, stable across web, API and cron for the same install. */
function redisChannelNamespace(): string
{
    static $ns = null;
    if ($ns === null) {
        $dir = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
        $ns  = substr(hash('sha256', $dir . '|' . (string) ($GLOBALS['database'] ?? '')), 0, 16);
    }

    return $ns;
}

/** The namespaced channel for a logical channel name such as "ticket.12". Publishers and subscribers must both use it. */
function redisChannel(string $logical): string
{
    return 'rivet:' . redisChannelNamespace() . ':' . $logical;
}

/**
 * Take one SSE slot for $principal (e.g. "u5", "c12"). Returns the Redis key to hand to sseReleaseSlot(), or null when the
 * principal already holds $limit live streams. The counter carries a TTL a little longer than the longest stream, so a
 * worker that dies without releasing cannot lock the principal out for long. Redis trouble fails open (null is "refused",
 * '' is "no limit applied").
 */
function sseAcquireSlot(\Predis\Client $redis, string $principal, int $limit = 4, int $ttl = 75): ?string
{
    $key = 'rivet:' . redisChannelNamespace() . ':sse-slots:' . $principal;
    try {
        $n = (int) $redis->incr($key);
        $redis->expire($key, $ttl);
        if ($n > $limit) {
            $redis->decr($key);

            return null;
        }
    } catch (\Throwable $e) {
        return '';
    }

    return $key;
}

function sseReleaseSlot(\Predis\Client $redis, ?string $key): void
{
    if ($key === null || $key === '') {
        return;
    }
    try {
        if ((int) $redis->decr($key) < 0) {
            $redis->del([$key]);
        }
    } catch (\Throwable $e) {
        // the TTL cleans up
    }
}

/** Who is holding this SSE connection: API user, agent session, portal contact, else the client address. */
function ssePrincipal(): string
{
    if (!empty($GLOBALS['api_user_id'])) {
        return 'u' . (int) $GLOBALS['api_user_id'];
    }
    if (!empty($_SESSION['user_id'])) {
        return 'u' . (int) $_SESSION['user_id'];
    }
    if (!empty($GLOBALS['session_contact_id'])) {
        return 'c' . (int) $GLOBALS['session_contact_id'];
    }

    return 'ip' . preg_replace('/[^0-9a-fA-F:.]/', '', (string) ($_SERVER['REMOTE_ADDR'] ?? 'x'));
}

/**
 * Called by the three SSE cores right after the Redis client is obtained: refuses with 429 when the cap is hit, otherwise
 * registers the release for when the script ends.
 */
function sseGuardOrExit(\Predis\Client $redis): void
{
    $slot = sseAcquireSlot($redis, ssePrincipal());
    if ($slot === null) {
        if (!headers_sent()) {
            http_response_code(429);
            header('Retry-After: 15');
        }
        exit;
    }
    register_shutdown_function(static function () use ($redis, $slot): void {
        sseReleaseSlot($redis, $slot);
    });
}
