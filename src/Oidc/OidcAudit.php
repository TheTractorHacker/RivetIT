<?php

namespace ITFlow\Oidc;

use ITFlow\Integration\IntegrationAuth;

/**
 * Audit trail and throttling for the SSO provider.
 *
 * Every issue and every refusal is one row in oidc_events (the list on Administration > Single sign-on provider) and one line in the
 * general audit log. Rows carry reason CODES and ids - never a code, token, secret, client-supplied URL, state or nonce. The user agent and
 * the free-text detail are length-capped and always bound as parameters; the admin page escapes them on output.
 *
 * Rate limiting is two-layered like the integration token endpoint: the shared Redis limiter (fails open when Redis is down, it is an abuse
 * guard) AND counters read from oidc_events, which keep working without Redis, so taking Redis away does not lift the throttle on the
 * credential-guessing endpoint (token).
 */
final class OidcAudit
{
    /** IT-RT9: set by the token endpoint when the request comes from an address on the client's own allow-list: its counters then use the exact address, not the shared bucket. */
    public static bool $exactAddress = false;

    public static function record(\mysqli $db, string $type, string $result, string $reason, int $clientId = 0, int $contactId = 0, string $detail = '', string $ip = ''): void
    {
        $type = substr($type, 0, 30);
        $result = substr($result, 0, 10);
        $reason = substr(preg_replace('/[^a-z0-9_.:-]/', '_', strtolower($reason)) ?? '', 0, 60);
        $detail = substr(preg_replace('/[\x00-\x1f\x7f]/', ' ', $detail) ?? '', 0, 200);
        $ip = substr($ip !== '' ? $ip : self::ip(), 0, 45);
        // IT-RT9: a failed client authentication at the token endpoint is counted HERE, before the row budget below, in a counter of its own (Redis, else the local slot
        // file): when the budget suppressed the row the database count never saw the guess, which switched the guess throttle off for that address and client.
        if ($type === 'token' && $result === 'refused' && in_array($reason, ['client_auth_failed', 'client_not_sso'], true) && function_exists('rivetRateLimit') && function_exists('rivetAddressBucket')) {
            $gb = self::$exactAddress ? $ip : rivetAddressBucket($ip);
            rivetRateLimit('oidc-guess:' . $gb, 1000, 600, false, true, $gb);   // IT-RT12: the address this row is about is the source of the Redis-down counters
            if ($clientId > 0) {
                rivetRateLimit('oidc-guess-cl:' . substr(hash('sha256', $clientId . '|' . $gb), 0, 24), 1000, 600, false, true, $gb);
            }
        }
        // IT-RT8: a REFUSED event (the endpoints are reachable with the provider off, by anyone) writes its two rows only within a per-address-bucket budget (60 per 5
        // minutes: more than the throttles below need to count) and an all-addresses budget (600 per 5 minutes), counted in Redis or, without it, in a local file. A
        // flood used to write two rows per request with no limit at all.
        // IT-RT9: the same budgets cover the 'info' rows (a well-formed authorize request with no session wrote an info row, a log row and a pending row each, from any
        // number of addresses). 'ok' rows (a person who really signed in) are never dropped.
        // IT-RT9: the rows allow() COUNTS (a failed client authentication on the token endpoint) are exempt from both budgets: cheap refusals (authorize with an unknown
        // client, which needs no secret) used to spend the budgets and so switch the database lockout off for the endpoint that checks a bcrypt secret. Those rows
        // are bounded by the lockout itself (allow() answers 429 before another guess is checked). When the budget does suppress a row, ONE summary row per
        // window says so, so the admin page is never blind.
        $counted = $type === 'token' && ($reason === 'client_auth_failed' || $reason === 'client_not_sso');
        // IT-RT10: the counted rows are NOT exempt any more (the exemption let any number of /64s write two rows per request without limit): they have a budget of their own
        // (family 'oidc-rows-cnt': 60 per address bucket, 200 for the install, per 5 minutes) that the cheap refusals above cannot spend. The throttle does not depend on
        // the row: the guess counters above are charged first, and allow() reads them.
        // IT-RT12: the 'rows are being dropped' summary ('budget') is never itself budgeted: it is written at most once per 5 minutes (oidc-rows-summary below), and an attacker who
        // spent the info budget first used to blind the admin page to the very fact that rows were dropped
        if ($result !== 'ok' && $type !== 'budget' && function_exists('rivetRateLimit') && function_exists('rivetAddressBucket')) {
            $b = rivetAddressBucket($ip);
            $fam = $counted ? 'oidc-rows-cnt' : ($result === 'refused' ? 'oidc-rows' : 'oidc-rows-info');
            $famAll = $counted ? 4000 : 600;   // IT-RT14: the counted rows ARE the database lockout (allow() below); 200 per 5 minutes was spent by ~4 buckets, then one source guessed unchecked with Redis down and its slice full
            if (!rivetRateLimit($fam . ':' . $b, 60, 300, false, true, $b)['allowed'] || !rivetRateLimit($fam . '-all', $famAll, 300, false, true)['allowed']) {
                if ($result === 'refused' && rivetRateLimit('oidc-rows-summary', 1, 300, false, true)['allowed']) {
                    self::record($db, 'budget', 'info', 'refused_rows_suppressed', 0, 0, 'refused-event rows are being dropped (flood); the lockout still counts failed client authentication');
                } elseif ($result !== 'refused' && rivetRateLimit('oidc-rows-summary-info', 1, 300, false, true)['allowed']) {
                    // IT-RT16: the 'info' rows (a well-formed authorize request with no session) are budgeted too and their suppression left no trace at all
                    self::record($db, 'budget', 'info', 'info_rows_suppressed', 0, 0, 'info-event rows are being dropped (a flood of sign-in starts); sign-ins themselves are not refused');
                }
                return;
            }
        }
        try {
            $st = $db->prepare('INSERT INTO oidc_events (oev_type, oev_result, oev_reason, oev_client_id, oev_contact_id, oev_ip, oev_detail) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $st->bind_param('sssiiss', $type, $result, $reason, $clientId, $contactId, $ip, $detail);
            $st->execute();
            $st->close();
            if (random_int(1, 200) === 1) {
                $db->query('DELETE FROM oidc_events WHERE oev_at < NOW() - INTERVAL 180 DAY');
            }
        } catch (\Throwable $e) {
            error_log('OIDC audit failed: ' . $e::class);
        }
        IntegrationAuth::audit($db, 'SSO Provider', ucfirst($result) . ': ' . $type, "$type $result ($reason)" . ($contactId > 0 ? " contact #$contactId" : ($contactId < 0 ? " administrator #" . abs($contactId) : '')) . ($detail !== '' ? " - $detail" : ''), $clientId, $ip);
    }

    public static function ip(): string
    {
        $ip = function_exists('getIP') ? getIP() : ($_SERVER['REMOTE_ADDR'] ?? '');
        return is_string($ip) && $ip !== '' ? substr($ip, 0, 45) : 'unknown';
    }

    /**
     * True when the request may proceed. $endpoint: 'authorize' | 'token' | 'userinfo' | 'public'. Redis counts every request per address
     * network (and per address+client on the token endpoint). The database layer counts, for THIS endpoint only, the outcomes already recorded
     * for the address in the last minute (all outcomes) and the refusals in the last 10 minutes - per address, and per client on the token
     * endpoint - so the guess-limiting does not depend on Redis, and a person's mistakes at authorize never lock the QMS server out of token.
     * The caps are generous for successful traffic (one office address, or the QMS server's single address, carries many people) and tight for
     * refusals, which is what a credential-guessing attacker produces.
     */
    public static function allow(\mysqli $db, string $endpoint, int $redisLimit, ?int $clientId = null): bool
    {
        $ip = self::ip();
        $net = self::$exactAddress ? $ip : \ITFlow\Mcp\OAuth\OAuthHttp::netKey($ip);   // IT-RT9: exact for a listed address. IT-RT8: the same bucket as rivetAddressBucket (an IPv4-mapped address is its IPv4 address)
        if (function_exists('rivetRateLimit')) {
            if (!rivetRateLimit('oidc:' . $endpoint . ':ip:' . $net, $redisLimit, 60, false, true)['allowed']) {
                header('Retry-After: 60');
                return false;
            }
            if ($clientId !== null && !rivetRateLimit('oidc:' . $endpoint . ':cl:' . substr(hash('sha256', $clientId . '|' . $net), 0, 24), max(5, intdiv($redisLimit, 2)), 60, false, true)['allowed']) {
                header('Retry-After: 60');
                return false;
            }
        }
        // IT-RT9: the guess counters kept by record() (independent of the row budget): 20 failed client authentications per address bucket, 8 per client and bucket, in 10 minutes
        if ($endpoint === 'token' && function_exists('rivetRateLimitSpent')) {
            if (rivetRateLimitSpent('oidc-guess:' . (self::$exactAddress ? $ip : rivetAddressBucket($ip)), 20, 600)
                || ($clientId !== null && $clientId > 0 && rivetRateLimitSpent('oidc-guess-cl:' . substr(hash('sha256', $clientId . '|' . (self::$exactAddress ? $ip : rivetAddressBucket($ip))), 0, 24), 8, 600))) {
                header('Retry-After: 60');
                return false;
            }
        }
        $types = match ($endpoint) {
            'token' => ['token', 'code_replay'],
            'authorize' => ['authorize'],
            'userinfo' => ['userinfo'],
            default => [],
        };
        if ($types === []) {
            return true;
        }
        $in = implode(',', array_fill(0, count($types), '?'));
        $cid = $clientId ?? 0;
        $ipCond = self::$exactAddress ? "oev_ip = '" . $db->real_escape_string($ip) . "'" : (function_exists('rivetBucketSql') ? rivetBucketSql(rivetAddressBucket($ip), 'oev_ip') : 'oev_ip = ' . "'" . $db->real_escape_string($ip) . "'");
        // On the token endpoint only failed CLIENT AUTHENTICATION counts towards the lockout (that is what a credential guesser produces);
        // an invalid_grant (expired code, back-button replay) from the real QMS must never lock the QMS out.
        $guess = $endpoint === 'token' ? "AND oev_reason IN ('client_auth_failed','client_not_sso')" : '';
        $st = $db->prepare("SELECT
                COALESCE(SUM(oev_at > NOW() - INTERVAL 1 MINUTE), 0) AS last_minute,
                COALESCE(SUM(oev_result = 'refused' $guess), 0) AS refusals_ip,
                COALESCE(SUM(oev_result = 'refused' $guess AND oev_client_id = ? AND ? > 0), 0) AS refusals_client
            FROM oidc_events WHERE $ipCond AND oev_at > NOW() - INTERVAL 10 MINUTE AND oev_type IN ($in)");   // IT-RT8: the address BUCKET (an IPv6 /64), not the exact address
        $st->bind_param('ii' . str_repeat('s', count($types)), $cid, $cid, ...$types);
        $st->execute();
        $r = $st->get_result()->fetch_assoc() ?: [];
        $st->close();
        $caps = $endpoint === 'token' ? ['ip' => 20, 'client' => 8] : ['ip' => 60, 'client' => 60];
        if ((int) $r['last_minute'] >= $redisLimit * 2 || (int) $r['refusals_ip'] >= $caps['ip'] || (int) $r['refusals_client'] >= $caps['client']) {
            header('Retry-After: 60');
            return false;
        }
        return true;
    }

    /** Recent audit rows for the admin page. @return list<array<string,mixed>> */
    public static function recent(\mysqli $db, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $res = $db->query("SELECT e.oev_at, e.oev_type, e.oev_result, e.oev_reason, e.oev_client_id, e.oev_contact_id, e.oev_ip, e.oev_detail,
                c.contact_name, ic.client_name
            FROM oidc_events e LEFT JOIN contacts c ON c.contact_id = e.oev_contact_id AND e.oev_contact_id > 0
            LEFT JOIN integration_clients ic ON ic.client_id = e.oev_client_id AND e.oev_client_id > 0
            ORDER BY e.oev_id DESC LIMIT $limit");
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }
}
