<?php

declare(strict_types=1);

namespace ITFlow\Mail;

/**
 * IT-DS-47: what the receiving mail server (our MTA or mail provider) concluded about the sender, read from the Authentication-Results header
 * (RFC 8601). Only the TOPMOST header counts: it is the one our own receiving hop prepends; anything an attacker pre-writes sits below it.
 *
 * The verdict is only ever used to be MORE careful, never to grant trust:
 *   'fail'  the server says the claimed From address is not authentic (DMARC fail, or SPF/DKIM failed and nothing passed aligned with the From
 *           domain). Such mail is never matched to an existing contact; it is held for review.
 *   'pass'  authenticated and aligned with the From domain (informational).
 *   'none'  no Authentication-Results header, or an inconclusive one (softfail, neutral, none, temperror): behaviour is unchanged. A mailbox whose
 *           provider adds no such header keeps working exactly as before.
 * Pure: works on the parsed header map (RawHeaders::parse), no I/O.
 */
final class MailAuthentication
{
    /** @param array<string,string[]> $headers */
    public static function verdict(array $headers, string $fromEmail): string
    {
        $h = $headers['authentication-results'][0] ?? null;
        if (!is_string($h) || trim($h) === '') {
            return 'none';
        }
        $fromDomain = strtolower(trim((string) substr(strrchr('@' . $fromEmail, '@') ?: '', 1)));
        // drop comments in parentheses, then split into method results
        $h = preg_replace('/\([^)]*\)/', ' ', $h) ?? $h;
        $res = ['spf' => null, 'dkim' => null, 'dmarc' => null];
        $dkimAligned = false;
        $spfAligned = false;
        foreach (explode(';', $h) as $i => $chunk) {
            $chunk = trim($chunk);
            if ($i === 0 || $chunk === '') {
                continue;   // the authserv-id
            }
            if (!preg_match('/^(spf|dkim|dmarc)\s*=\s*([a-z]+)\b(.*)$/is', $chunk, $m)) {
                continue;
            }
            $method = strtolower($m[1]);
            $result = strtolower($m[2]);
            if ($res[$method] === null || $result === 'pass') {
                $res[$method] = $result;
            }
            if ($result === 'pass' && $fromDomain !== '') {
                if ($method === 'dkim' && preg_match('/header\.(?:d|i)\s*=\s*"?(?:[^\s";@]*@)?([a-z0-9.\-]+)/i', $m[3], $d) && self::aligned($fromDomain, strtolower($d[1]))) {
                    $dkimAligned = true;
                }
                if ($method === 'spf' && preg_match('/smtp\.mailfrom\s*=\s*"?(?:[^\s";@]*@)?([a-z0-9.\-]+)/i', $m[3], $d) && self::aligned($fromDomain, strtolower($d[1]))) {
                    $spfAligned = true;
                }
            }
        }
        if ($res['dmarc'] === 'pass' || $dkimAligned || $spfAligned) {
            return 'pass';
        }
        if ($res['dmarc'] === 'fail' || $res['spf'] === 'fail' || $res['dkim'] === 'fail') {
            return 'fail';
        }

        return 'none';
    }

    private static function aligned(string $fromDomain, string $authDomain): bool
    {
        return $authDomain !== '' && ($fromDomain === $authDomain || str_ends_with($fromDomain, '.' . $authDomain) || str_ends_with($authDomain, '.' . $fromDomain));
    }
}
