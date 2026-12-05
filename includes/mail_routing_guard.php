<?php
declare(strict_types=1);

/**
 * Who inbound mail may be filed for (cron/ticket_email_parser.php). Pure functions plus one settings read, so they are testable.
 */

/** Public mailbox providers: no department owns them, so a domain match on one of these is never identity (IT-DS-27). */
const MAIL_FREE_PROVIDER_DOMAINS = [
    'gmail.com', 'googlemail.com', 'yahoo.com', 'ymail.com', 'rocketmail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
    'aol.com', 'icloud.com', 'me.com', 'mac.com', 'proton.me', 'protonmail.com', 'pm.me', 'gmx.com', 'gmx.net', 'mail.com', 'zoho.com',
    'yandex.com', 'yandex.ru', 'fastmail.com', 'hey.com', 'qq.com', '163.com', '126.com', 'comcast.net', 'verizon.net', 'att.net',
    'sbcglobal.net', 'bellsouth.net', 'cox.net', 'charter.net', 'earthlink.net',
];

function mailDomainIsFreeProvider(string $domain): bool
{
    $d = strtolower(trim($domain, " \t\n\r\0\x0B."));

    return in_array($d, MAIL_FREE_PROVIDER_DOMAINS, true);
}

/**
 * Exact, case-folded comparison of two mail addresses. The database comparison (utf8mb4_general_ci) also equates accented and unaccented
 * letters, so "john@exämple.com" would match "john@example.com"; this re-check is byte-wise apart from ASCII case (IT-DS-47).
 */
function mailAddressesMatchExactly(string $a, string $b): bool
{
    return strcasecmp(trim($a), trim($b)) === 0 && trim($a) !== '';
}

/**
 * May mail from an UNKNOWN sender at $domain be filed straight into department $clientId (a new contact and ticket)? Only when an
 * administrator listed that department and domain in Admin > Ticketing > Mail domain routing (table mail_domain_routing; the older JSON platform
 * setting 'mail_domain_routing_allow' is read only while that table is missing), and never for a public mailbox provider. A domain merely recorded on a department (agent/domain.php
 * lets any department technician add one) is not consent. Everything else goes to the unknown-sender review queue.
 *
 * @param array<int,array<string,mixed>>|null $allowList decoded setting (tests); null reads it from platform_settings
 */
function mailDomainRoutingAllowed(?\mysqli $db, int $clientId, string $domain, ?array $allowList = null): bool
{
    $domain = strtolower(trim($domain));
    if ($clientId <= 0 || $domain === '' || mailDomainIsFreeProvider($domain)) {
        return false;
    }
    if ($allowList === null) {
        // IT-DS-27: the allow list is the table mail_domain_routing (Admin > Ticketing > Mail domain routing). Only when that table does not
        // exist yet (code deployed before the database update) is the older JSON platform setting read.
        $allowList = [];
        $fromTable = false;
        if ($db !== null) {
            try {
                $r = mysqli_query($db, "SELECT routing_client_id, routing_domain FROM mail_domain_routing WHERE routing_client_id = $clientId");
                if ($r) {
                    $fromTable = true;
                    while ($row = mysqli_fetch_assoc($r)) {
                        $allowList[] = ['client_id' => (int) $row['routing_client_id'], 'domain' => (string) $row['routing_domain']];
                    }
                }
            } catch (\Throwable $e) {
                $fromTable = false;
            }
        }
        if (!$fromTable) {
            $raw = '';
            if ($db !== null && class_exists(\ITFlow\Platform\PlatformSettings::class)) {
                $raw = \ITFlow\Platform\PlatformSettings::get($db, 'mail_domain_routing_allow', '');
            }
            $decoded = $raw === '' ? [] : json_decode($raw, true);
            $allowList = is_array($decoded) ? $decoded : [];
        }
    }
    foreach ($allowList as $entry) {
        if (is_array($entry) && (int) ($entry['client_id'] ?? 0) === $clientId && strtolower(trim((string) ($entry['domain'] ?? ''))) === $domain) {
            return true;
        }
    }

    return false;
}

/**
 * The contact row whose address equals $fromEmail exactly (see mailAddressesMatchExactly), lowest contact_id first, or null.
 *
 * @param \mysqli_result|false $result rows of contacts selected with the case/accent-insensitive SQL match
 * @return array<string,mixed>|null
 */
function mailPickExactContact($result, string $fromEmail): ?array
{
    if (!$result instanceof \mysqli_result) {
        return null;
    }
    while ($row = mysqli_fetch_assoc($result)) {
        if (mailAddressesMatchExactly($fromEmail, (string) ($row['contact_email'] ?? ''))) {
            return $row;
        }
    }

    return null;
}

/**
 * A header value as plain text: encoding repaired, HTML/PHP tags removed, trimmed, and NOT SQL-escaped. The intake used sanitizeInput() here,
 * which SQL-escapes; every sink (addTicket, addReply, logMailEvent, createMailRequestFromInbound, the contact INSERT) escapes again, so a name
 * like O'Brien was stored as O\'Brien (IT-DS-10). Escape once, at the sink.
 */
function mailPlainText(string $value): string
{
    if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
        $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    return trim(strip_tags($value));
}
