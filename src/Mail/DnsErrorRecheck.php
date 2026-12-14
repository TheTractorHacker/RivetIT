<?php

declare(strict_types=1);

namespace ITFlow\Mail;

use ITFlow\Platform\PlatformSettings;

/**
 * RR3-3: inbound mail held with reason 'dns_error' (the sender's DMARC policy, or the DKIM key of an otherwise valid signature, could not be
 * looked up) is re-checked by the mail cron. The sender authentication runs again on the stored raw message with a fresh resolver:
 *   - still a DNS error  -> kept, with its true reason; that one message is backed off (RR4-5) and the run goes on with the others;
 *   - pass / none / unverified -> RELEASED from the hold: the "possibly spoofed" reason is cleared ('unverified' keeps a "Sender not verified"
 *     flag), the request stays in Mail requests for the usual one-click convert, nothing is created automatically;
 *   - fail / unauthenticated -> kept, with its true reason (auth_failed / unauthenticated).
 * RR4-5: one permanently broken sender domain must not block the rest. Each row keeps its own state (attempts, next try, last reason) in
 * platform_settings under 'mail_dnsre_<id>' (no schema change): after a still-failing check the next try is delayed exponentially
 * (5 min, 10, 20 ... capped at 6 h), and a row still failing 7 days after it was held is given up on: reason 'dns_error_expired' (it stays in
 * Mail requests, no longer rechecked, the last DNS failure is kept in its state row). A run also stops after MAX_CONSECUTIVE_DOWN failures
 * in a row (a real resolver outage), so it never pays the lookup timeout for every held message; those rows are backed off, so the next run
 * reaches the others.
 * RR4-6: the signature expiry (x=) is judged against the time the message was RECEIVED, so an outage that outlasted x= cannot fail a signature.
 * The one-click release / convert in Mail requests keeps working at any time.
 */
final class DnsErrorRecheck
{
    public const BATCH = 50;
    public const MAX_CONSECUTIVE_DOWN = 5;
    public const MAX_AGE_SECONDS = 7 * 86400;
    public const BACKOFF_BASE = 300;
    public const BACKOFF_MAX = 21600;
    public const STATE_PREFIX = 'mail_dnsre_';

    /** Seconds to wait before the next try after $attempts failed checks. */
    public static function backoff(int $attempts): int
    {
        return (int) min(self::BACKOFF_MAX, self::BACKOFF_BASE * (2 ** max(0, min(20, $attempts - 1))));
    }

    /**
     * @param callable():DnsResolver $resolverFactory a fresh resolver per message (the real one has a per-message lookup budget)
     * @param string $holdingRoot directory that holds uploads/mail_requests/<id>/<eml> (default: this install)
     * @param int|null $now unix time (tests)
     * @return array{checked:int,released:int,kept:int,reclassified:int,still_down:bool,expired:int,skipped:int}
     */
    public static function run(\mysqli $db, callable|DnsResolver $resolverFactory, ?string $holdingRoot = null, ?int $now = null): array
    {
        $factory = $resolverFactory instanceof DnsResolver ? static fn (): DnsResolver => $resolverFactory : $resolverFactory;
        $holdingRoot ??= dirname(__DIR__, 2) . '/uploads/mail_requests';
        $now ??= time();
        $out = ['checked' => 0, 'released' => 0, 'kept' => 0, 'reclassified' => 0, 'still_down' => false, 'expired' => 0, 'skipped' => 0];
        $res = $db->query("SELECT mail_request_id, mail_request_from_email, mail_request_eml_reference_name, mail_request_received_at, mail_request_created_at FROM mail_requests WHERE mail_request_reason = 'dns_error' AND mail_request_archived_at IS NULL ORDER BY mail_request_id LIMIT 1000");
        if (!$res) {
            return $out;
        }
        $ids = SenderAuth::parseIdList(PlatformSettings::get($db, 'mail_auth_authserv_ids'));
        $mx = PlatformSettings::bool($db, 'mail_auth_mx_trusted');
        $hold = PlatformSettings::bool($db, 'mail_auth_hold_unenforced_failures');
        $rows = $res->fetch_all(MYSQLI_ASSOC);
        $state = self::loadState($db);
        $consecutiveDown = 0;
        $done = 0;
        foreach ($rows as $row) {
            $id = (int) $row['mail_request_id'];
            $st = $state[$id] ?? ['a' => 0, 'next' => 0, 'd' => ''];
            if ((int) $st['next'] > $now) {
                $out['skipped']++;   // backed off
                continue;
            }
            if ($done >= self::BATCH || $consecutiveDown >= self::MAX_CONSECUTIVE_DOWN) {
                break;
            }
            $done++;
            $raw = '';
            $eml = basename((string) $row['mail_request_eml_reference_name']);
            $path = $holdingRoot . '/' . $id . '/' . $eml;
            if ($eml !== '' && is_file($path) && filesize($path) <= DkimVerifier::MAX_MESSAGE_BYTES) {
                $raw = (string) file_get_contents($path);
            }
            $out['checked']++;
            // SERVER-side arrival time, never the sender's own Date header (mail_request_received_at): a replayed genuine message whose DKIM x=
            // had already passed on arrival must not be judged against an old sender-supplied date (RR5-1).
            $received = strtotime((string) ($row['mail_request_created_at'] ?? '')) ?: null;
            $sa = new SenderAuth($factory());
            $verdict = $sa->evaluate($raw, (string) $row['mail_request_from_email'], $ids, $mx, $hold, $received);
            if ($verdict === 'dns_error') {
                $out['kept']++;
                $out['still_down'] = true;
                $consecutiveDown++;
                $attempts = (int) $st['a'] + 1;
                $detail = substr((string) ($sa->lastDetail()['detail'] ?? ''), 0, 500);
                $held = strtotime((string) ($row['mail_request_created_at'] ?? '')) ?: ($received ?? $now);
                if ($now - $held >= self::MAX_AGE_SECONDS) {
                    $stmt = $db->prepare("UPDATE mail_requests SET mail_request_reason = 'dns_error_expired' WHERE mail_request_id = ? AND mail_request_reason = 'dns_error' AND mail_request_archived_at IS NULL");
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    $stmt->close();
                    self::saveState($db, $id, ['a' => $attempts, 'next' => 0, 'd' => $detail, 'expired' => $now]);
                    $out['expired']++;
                } else {
                    self::saveState($db, $id, ['a' => $attempts, 'next' => $now + self::backoff($attempts), 'd' => $detail]);
                }
                continue;
            }
            $consecutiveDown = 0;
            $new = match ($verdict) {
                'fail' => 'auth_failed',
                'unauthenticated' => 'unauthenticated',
                'unverified' => 'unverified',
                default => null,   // pass / none: released
            };
            $stmt = $db->prepare("UPDATE mail_requests SET mail_request_reason = ? WHERE mail_request_id = ? AND mail_request_reason = 'dns_error' AND mail_request_archived_at IS NULL");
            $stmt->bind_param('si', $new, $id);
            $stmt->execute();
            $stmt->close();
            self::dropState($db, $id);
            if ($new === null || $new === 'unverified') {
                $out['released']++;
            } else {
                $out['reclassified']++;
            }
        }
        self::sweepState($db, array_keys($state));
        if ($out['released'] > 0 && function_exists('appNotify')) {
            appNotify('Mail', $out['released'] . ' mail request(s) held for a DNS error were re-checked after DNS recovered and released from the hold. Review them on the Requests page.', '/admin/mail_requests.php', 0);
        }

        return $out;
    }

    /** @return array<int,array{a:int,next:int,d:string}> */
    private static function loadState(\mysqli $db): array
    {
        $out = [];
        try {
            $r = $db->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE '" . self::STATE_PREFIX . "%'");
        } catch (\Throwable $e) {
            return $out;
        }
        while ($r && ($row = $r->fetch_row())) {
            $j = json_decode((string) $row[1], true);
            $id = (int) substr((string) $row[0], strlen(self::STATE_PREFIX));
            if ($id > 0 && is_array($j)) {
                $out[$id] = ['a' => (int) ($j['a'] ?? 0), 'next' => (int) ($j['next'] ?? 0), 'd' => (string) ($j['d'] ?? '')];
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $st */
    private static function saveState(\mysqli $db, int $id, array $st): void
    {
        PlatformSettings::set($db, self::STATE_PREFIX . $id, (string) json_encode($st));
    }

    /**
     * Delete the backoff/attempt rows of requests that are no longer held for a DNS error (archived, converted manually, deleted): without this the
     * mail_dnsre_<id> platform_settings rows would stay forever.
     *
     * @param list<int> $stateIds
     */
    private static function sweepState(\mysqli $db, array $stateIds): void
    {
        if ($stateIds === []) {
            return;
        }
        $ids = implode(',', array_map('intval', $stateIds));
        try {
            $r = $db->query("SELECT mail_request_id FROM mail_requests WHERE mail_request_id IN ($ids) AND mail_request_archived_at IS NULL AND mail_request_reason IN ('dns_error', 'dns_error_expired')");
        } catch (\Throwable $e) {
            return;
        }
        if (!$r) {
            return;
        }
        $live = [];
        while ($row = $r->fetch_row()) {
            $live[(int) $row[0]] = true;
        }
        foreach ($stateIds as $id) {
            if (!isset($live[(int) $id])) {
                self::dropState($db, (int) $id);
            }
        }
    }

    private static function dropState(\mysqli $db, int $id): void
    {
        $k = self::STATE_PREFIX . $id;
        try {
            $db->query("DELETE FROM platform_settings WHERE setting_key = '" . $db->real_escape_string($k) . "'");
        } catch (\Throwable $e) {
        }
    }
}
