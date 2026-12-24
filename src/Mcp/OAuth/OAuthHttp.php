<?php

namespace ITFlow\Mcp\OAuth;

/**
 * Small HTTP helpers shared by the endpoint scripts in /oauth/. Every response is uncacheable. No CORS headers are sent:
 * MCP clients (Claude connectors, ToolHive) call these endpoints from a server or a native app, never from a page.
 */
final class OAuthHttp
{
    /** Emit a JSON response and stop. */
    public static function json(int $status, array $body, array $headers = []): never
    {
        self::commonHeaders();
        http_response_code($status);
        header('Content-Type: application/json');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        // An empty result is {} (RFC 7009 success), never [].
        echo $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function commonHeaders(): void
    {
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
    }

    /** Refuse any method outside $allowed (there is no CORS preflight to answer). */
    public static function method(array $allowed): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, $allowed, true)) {
            self::json(405, ['error' => 'invalid_request', 'error_description' => 'Method not allowed.'], ['Allow' => implode(', ', $allowed)]);
        }
    }

    /** 404 with no body: the server is not acting as an authorization server (feature off or killed). */
    public static function notFound(): never
    {
        self::commonHeaders();
        http_response_code(404);
        exit;
    }

    public static function mediaType(): string
    {
        return strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    }

    /** The request body, or null when it exceeds $max bytes. */
    public static function body(int $max): ?string
    {
        $in = fopen('php://input', 'rb');
        $body = is_resource($in) ? stream_get_contents($in, $max + 1) : '';
        if (is_resource($in)) {
            fclose($in);
        }

        return is_string($body) && strlen($body) <= $max ? $body : null;
    }

    public static function clientIp(): string
    {
        $ip = function_exists('getIP') ? getIP() : ($_SERVER['REMOTE_ADDR'] ?? '');

        return is_string($ip) && $ip !== '' ? substr($ip, 0, 64) : 'unknown';
    }

    /**
     * The key rate limits count an address under: the address itself for IPv4, the /64 for IPv6 (one subscriber usually owns a
     * whole /64, so counting single IPv6 addresses would let one machine take a fresh bucket per request).
     * It rests on getIP(): REMOTE_ADDR, or the forwarded address only when Administration > Network path says how many proxies to trust.
     */
    public static function clientNet(): string
    {
        return self::netKey(self::clientIp());
    }

    public static function netKey(string $ip): string
    {
        // IT-RT8: the same bucket as rivetAddressBucket(): an IPv4-mapped IPv6 address is its IPv4 address (it used to land in ONE '::/64' bucket for every IPv4 client)
        if (!str_contains($ip, ':')) {
            return $ip;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return $ip;
        }
        if (strlen($bin) === 16 && str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12));
        }

        return (string) inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** Fixed-window limit on the shared Redis; allowed when Redis is down (an abuse guard, not an access control). */
    public static function allow(string $bucket, int $limit, int $windowSeconds): bool
    {
        try {
            // IT-RT6: the per-install namespace (rivetRedisKeyPrefix), like every other guard: installs sharing one Redis server must not share these counters
            require_once __DIR__ . '/../../../includes/redis_guards.php';
            // IT-RT10: through rivetRateLimit() with its local fallback: with Redis down (or the guards off) the counter is kept in the local slot store instead of allowing everything,
            // and it is the SAME counter rivetRateLimitSpent() peeks at (the registration budget was read from the local store but spent only in Redis)
            $hit = rivetRateLimit($bucket, $limit, $windowSeconds, false, true);
            if (!$hit['allowed']) {
                header('Retry-After: ' . $hit['retry_after']);
            }

            return $hit['allowed'];
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * IT-RT14: a DB-counted ceiling behind the per-minute guess counters of the token endpoint. Those counters live in Redis or the local slot file, which fails open when
     * Redis is down and the slice is full, so an address that keeps sending wrong authorization codes / refresh tokens would not be slowed at all. A failed grant (invalid_grant /
     * invalid_client) therefore also writes a row to the logs table (type "MCP OAuth", action "Failed"), and an address bucket (IPv4 address or IPv6 /64) that already has
     * GUESS_BUCKET_MAX of them inside GUESS_WINDOW seconds is refused before any lookup. The rows are written by this class directly, with a per-bucket cap and its OWN install-wide
     * row cap (no shared room helper: when other buckets had used up a shared room, this bucket's failures stopped being counted).
     */
    public const GUESS_BUCKET_MAX = 20;       // IT-RT16: failures of ONE client_id from one address bucket (a disabled / misconfigured client behind a shared egress locks only itself)
    public const GUESS_BUCKET_ANY_MAX = 60;   // IT-RT16: failures of ANY client_id from one address bucket (a flood of made-up client ids)
    public const GUESS_BUCKET_ROWS = 70;
    public const GUESS_ALL_ROWS = 4000;       // IT-RT17: install-wide cap of counted rows inside the window; when full nothing is deleted and a bucket without rows is not counted (see recordGuessFailure)
    public const GUESS_WINDOW = 600;

    /**
     * IT-RT15: which token-endpoint errors count toward the DB guess ceiling. ONLY a failed client authentication (invalid_client: an unknown client_id / a credential where none
     * is accepted) does. invalid_grant (a used, expired or revoked code or refresh token) is what a legitimate client behind a shared egress address produces all day (a stale
     * refresh token retried in a loop), and counting it refused every token request of that address bucket, valid refreshes of other users included, also with Redis up. Guessing
     * a code / refresh token stays bounded by the per-minute counters (the secrets are high-entropy, single-use and PKCE-bound).
     */
    public static function countsAsGuess(string $error): bool
    {
        return $error === 'invalid_client';
    }

    /** IT-RT16: a short, non-reversible tag of a client_id for the counted rows (so a ceiling can be kept per client). */
    private static function clientTag(string $clientId): string
    {
        return $clientId === '' ? '' : substr(hash('sha256', $clientId), 0, 12);
    }

    /**
     * true when this address bucket already failed too often in the window (counted in the database, so it holds without Redis). Fails open on a database error.
     * IT-RT16: with a $clientId the ceiling is that client's own (GUESS_BUCKET_MAX failures of that client_id from this bucket), so one disabled or misconfigured client behind a
     * shared egress address locks only ITSELF, not every other user's valid token request; without one (checked before the body is read) it is the higher bucket-wide
     * GUESS_BUCKET_ANY_MAX for a flood of made-up client ids.
     */
    public static function guessCeilingSpent(\mysqli $db, string $clientId = ''): bool
    {
        try {
            $c = self::guessCounts($db, $clientId);

            return $c[0] >= self::GUESS_BUCKET_ANY_MAX || ($clientId !== '' && $c[2] >= self::GUESS_BUCKET_MAX);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{0:int,1:int,2:int} rows of this bucket, rows of all addresses, rows of this bucket for $clientId, inside the window */
    private static function guessCounts(\mysqli $db, string $clientId = ''): array
    {
        require_once __DIR__ . '/../../../includes/redis_guards.php';
        $bucket = rivetAddressBucket(self::clientIp());
        $floor = rivetLogsFloorIdSince($db, self::GUESS_WINDOW);
        $cond = rivetBucketSql($bucket);
        $now = rivetGuardNow($db);
        $tag = self::clientTag($clientId);
        $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM($cond), 0), COALESCE(SUM(($cond) AND log_description LIKE ?), 0) FROM logs WHERE log_id > ? AND log_type = 'MCP OAuth' AND log_action = 'Failed' AND log_created_at > ($now - INTERVAL " . self::GUESS_WINDOW . ' SECOND)');
        if (!$st) {
            return [0, 0, 0];
        }
        $like = $tag === '' ? '%[c:no-client]' : '%[c:' . $tag . ']';
        $st->bind_param('si', $like, $floor);
        $st->execute();
        $all = 0;
        $n = 0;
        $nc = 0;
        $st->bind_result($all, $n, $nc);
        $st->fetch();
        $st->close();

        return [(int) $n, (int) $all, (int) $nc];
    }

    /** Record one failed grant from this address (a counted log row; capped per bucket and install-wide so a flood cannot write a row per request). */
    public static function recordGuessFailure(\mysqli $db, string $error, string $clientId = ''): void
    {
        try {
            [$n, $all] = self::guessCounts($db);
            if ($n >= self::GUESS_BUCKET_ROWS) {
                return;
            }
            if ($all >= self::GUESS_ALL_ROWS) {
                // IT-RT17: NOTHING is deleted to make room. The R16 eviction (DELETE ... ORDER BY log_id LIMIT 200) removed audit history of any age and the oldest LIVE rows, which
                // unlocked buckets that had already hit the ceiling (about 70 rotating /64s never reached it). When the install-wide cap of rows inside the window is full, a
                // failure of a bucket that has no row yet is simply not counted here (it is also not mirrored to audit_events: the cap bounds both writes); the per-minute counters
                // (Redis or the local slot file) still apply to it, and every bucket that is already counted keeps its rows and its lock until the window passes.
                return;
            }
            $tag = self::clientTag($clientId);
            \ITFlow\Integration\IntegrationAuth::audit($db, 'MCP OAuth', 'Failed', 'Token request refused (' . preg_replace('/[^a-z_]/', '', $error) . ')' . ($tag !== '' ? ' [c:' . $tag . ']' : ''), 0, self::clientIp());
        } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable) {
            // the per-minute counters still apply
        }
    }

    /**
     * The fetcher the endpoints hand to OAuthService: it counts only fetches that really go out (a cached document costs
     * nothing), per address and in all, so unauthenticated requests cannot turn this server into a request cannon.
     * With Redis down the counters cannot be kept: in "any host" mode (the target is arbitrary) a fetch is then refused,
     * in "hosts" mode (the target is a host the administrator trusts) it goes ahead.
     *
     * @return callable(string):array CimdFetcher::fetch() result shape
     */
    public static function limitedFetcher(bool $failClosedWithoutRedis): callable
    {
        return static function (string $url) use ($failClosedWithoutRedis): array {
            $refuse = ['ok' => false, 'kind' => 'unavailable', 'error' => 'too many metadata fetches right now'];
            if ($failClosedWithoutRedis) {
                try {
                    if ((new \ITFlow\Core\Adapter\Redis\GlobalRedisClientProvider())->client() === null) {
                        return ['ok' => false, 'kind' => 'unavailable', 'error' => 'fetch limits unavailable'];
                    }
                } catch (\Throwable) {
                    return ['ok' => false, 'kind' => 'unavailable', 'error' => 'fetch limits unavailable'];
                }
            }
            if (!self::allow('oauth:cimd:fetch:net:' . self::clientNet(), 20, 60) || !self::allow('oauth:cimd:fetch:all', 120, 60)) {
                return $refuse;
            }

            return CimdFetcher::fetch($url);
        };
    }

    public static function tooMany(): never
    {
        self::json(429, ['error' => 'temporarily_unavailable', 'error_description' => 'Too many requests. Slow down and retry.']);
    }

    public static function serverError(\Throwable $e): never
    {
        // The class only: a driver message can carry SQL, and nothing here may echo a request value into the log.
        error_log('MCP OAuth server error: ' . $e::class);
        self::json(500, ['error' => 'server_error', 'error_description' => 'The server could not complete the request.']);
    }
}
