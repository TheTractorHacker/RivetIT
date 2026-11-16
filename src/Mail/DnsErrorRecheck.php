<?php

declare(strict_types=1);

namespace ITFlow\Mail;

use ITFlow\Platform\PlatformSettings;

/**
 * RR3-3: inbound mail held with reason 'dns_error' (the sender's DMARC policy could not be looked up) is re-checked by the mail cron. The sender
 * authentication runs again on the stored raw message with a fresh resolver:
 *   - still a DNS error  -> kept as it is, and the run stops (DNS is still down: no point hammering it for every held message);
 *   - pass / none / unverified -> RELEASED from the hold: the "possibly spoofed" reason is cleared ('unverified' keeps a "Sender not verified"
 *     flag), the request stays in Mail requests for the usual one-click convert, nothing is created automatically;
 *   - fail / unauthenticated -> kept, with its true reason (auth_failed / unauthenticated).
 * The one-click release / convert in Mail requests keeps working at any time.
 */
final class DnsErrorRecheck
{
    public const BATCH = 50;

    /**
     * @param callable():DnsResolver $resolverFactory a fresh resolver per message (the real one has a per-message lookup budget)
     * @param string $holdingRoot directory that holds uploads/mail_requests/<id>/<eml> (default: this install)
     * @return array{checked:int,released:int,kept:int,reclassified:int,still_down:bool}
     */
    public static function run(\mysqli $db, callable|DnsResolver $resolverFactory, ?string $holdingRoot = null): array
    {
        $factory = $resolverFactory instanceof DnsResolver ? static fn (): DnsResolver => $resolverFactory : $resolverFactory;
        $holdingRoot ??= dirname(__DIR__, 2) . '/uploads/mail_requests';
        $out = ['checked' => 0, 'released' => 0, 'kept' => 0, 'reclassified' => 0, 'still_down' => false];
        $limit = self::BATCH;
        $res = $db->query("SELECT mail_request_id, mail_request_from_email, mail_request_eml_reference_name FROM mail_requests WHERE mail_request_reason = 'dns_error' AND mail_request_archived_at IS NULL ORDER BY mail_request_id LIMIT $limit");
        if (!$res) {
            return $out;
        }
        $ids = SenderAuth::parseIdList(PlatformSettings::get($db, 'mail_auth_authserv_ids'));
        $mx = PlatformSettings::bool($db, 'mail_auth_mx_trusted');
        $hold = PlatformSettings::bool($db, 'mail_auth_hold_unenforced_failures');
        $rows = $res->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $row) {
            $id = (int) $row['mail_request_id'];
            $raw = '';
            $eml = basename((string) $row['mail_request_eml_reference_name']);
            $path = $holdingRoot . '/' . $id . '/' . $eml;
            if ($eml !== '' && is_file($path) && filesize($path) <= DkimVerifier::MAX_MESSAGE_BYTES) {
                $raw = (string) file_get_contents($path);
            }
            $out['checked']++;
            $verdict = (new SenderAuth($factory()))->evaluate($raw, (string) $row['mail_request_from_email'], $ids, $mx, $hold);
            if ($verdict === 'dns_error') {
                $out['kept']++;
                $out['still_down'] = true;
                break;
            }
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
            if ($new === null || $new === 'unverified') {
                $out['released']++;
            } else {
                $out['reclassified']++;
            }
        }
        if ($out['released'] > 0 && function_exists('appNotify')) {
            appNotify('Mail', $out['released'] . ' mail request(s) held for a DNS error were re-checked after DNS recovered and released from the hold. Review them on the Requests page.', '/admin/mail_requests.php', 0);
        }

        return $out;
    }
}
