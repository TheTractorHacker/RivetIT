<?php

declare(strict_types=1);

namespace ITFlow\Mail;

/**
 * IT-DS-47: is the From address of an inbound message authentic? Decides from, in this order:
 *   1. the Authentication-Results header, only when its authserv-id is one the administrator listed as ours (a header from any other
 *      source is attacker-writable, so it can never grant trust; a 'fail' in it is honoured as before because that only makes us stricter);
 *   2. our own DKIM verification of the raw message (DkimVerifier), aligned with the From domain;
 *   3. our own SPF check (SpfChecker) of the envelope sender, ONLY when the install says its MX is trusted, because the connecting IP is
 *      read from the topmost Received header and that is only true when the hop that wrote it is ours.
 * An aligned pass from 1-3 is 'pass'. Otherwise: evidence of failure (an aligned DKIM fail, an SPF hard fail, a trusted-header fail) holds
 * the mail as 'fail' whatever the From domain's DMARC policy is (RR2-5); with no such evidence the DMARC policy decides: p=none or no
 * record leaves behaviour unchanged ('none'); quarantine/reject holds it as 'unauthenticated'. A DMARC lookup that ERRORS is never read as
 * "no policy": the mail is held as 'unauthenticated' (RR2-2). The DMARC lookup is made FIRST, before any DKIM or SPF query can use up the
 * resolver's per-message budget. Held mail goes to Mail requests, never dropped.
 *
 * Pure given a DnsResolver: no network, no database.
 */
final class SenderAuth
{
    /** @var array{verdict:string,source:string,detail:string} */
    private array $last = ['verdict' => 'none', 'source' => '', 'detail' => ''];

    public function __construct(private readonly DnsResolver $dns)
    {
    }

    /** @return array{verdict:string,source:string,detail:string} the last evaluate() explained, for the mail log */
    public function lastDetail(): array
    {
        return $this->last;
    }

    /**
     * @param string $raw        the original message bytes ('' when unavailable)
     * @param list<string> $trustedAuthservIds
     * @return 'pass'|'fail'|'unauthenticated'|'none'
     */
    public function evaluate(string $raw, string $fromEmail, array $trustedAuthservIds = [], bool $mxTrusted = false): string
    {
        $v = $this->decide($raw, $fromEmail, $trustedAuthservIds, $mxTrusted);
        $this->last['verdict'] = $v;
        return $v;
    }

    private function decide(string $raw, string $fromEmail, array $trustedIds, bool $mxTrusted): string
    {
        $fromDomain = strtolower(trim((string) substr(strrchr('@' . $fromEmail, '@') ?: '', 1)));
        $this->last = ['verdict' => 'none', 'source' => '', 'detail' => ''];
        if ($fromDomain === '' || !preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $fromDomain)) {
            $this->last['detail'] = 'no usable From domain';
            return 'none';
        }
        [$rawHeaders] = $raw !== '' && strlen($raw) <= DkimVerifier::MAX_MESSAGE_BYTES ? DkimVerifier::splitMessage($raw) : [[]];
        $headers = $raw !== '' ? RawHeaders::parse(substr($raw, 0, 262144)) : [];
        $evidenceOfFailure = false;

        // 0. the From domain's DMARC policy, FIRST: an attacker-controlled SPF record or DKIM key chain must not be able to use up the
        //    resolver's per-message query budget before this lookup is made (RR2-2). 'error' = the lookup failed.
        $policy = $this->dmarcPolicy($fromDomain);

        // 1. Authentication-Results
        $ar = MailAuthentication::verdict($headers, $fromEmail);
        $trusted = self::authservTrusted($headers, $trustedIds);
        if ($ar === 'pass' && $trusted) {
            $this->last['source'] = 'authentication-results';
            return 'pass';
        }
        if ($ar === 'fail' && ($trusted || $trustedIds === [])) {
            $this->last['source'] = 'authentication-results';
            $this->last['detail'] = 'the receiving server reported the sender failed';
            return 'fail';
        }
        if ($ar === 'fail') {
            $evidenceOfFailure = true;
        }

        // 2. DKIM
        if ($raw !== '') {
            foreach ((new DkimVerifier($this->dns))->verify($raw) as $r) {
                if ($r['result'] === 'pass' && self::aligned($fromDomain, $r['domain'])) {
                    $this->last['source'] = 'dkim';
                    $this->last['detail'] = 'DKIM pass for ' . $r['domain'];
                    return 'pass';
                }
                if ($r['result'] === 'fail' && self::aligned($fromDomain, $r['domain'])) {
                    $evidenceOfFailure = true;
                    $this->last['detail'] = trim($this->last['detail'] . ' DKIM ' . $r['domain'] . ': ' . $r['reason'] . '.');
                }
            }
        }

        // 3. SPF, only from an IP we can rely on
        if ($mxTrusted && $rawHeaders !== []) {
            $ctx = self::spfContext($rawHeaders);
            if ($ctx !== null) {
                $spf = (new SpfChecker($this->dns))->check($ctx['ip'], $ctx['domain']);
                if ($spf === 'pass' && self::aligned($fromDomain, $ctx['domain'])) {
                    $this->last['source'] = 'spf';
                    $this->last['detail'] = 'SPF pass for ' . $ctx['domain'];
                    return 'pass';
                }
                if ($spf === 'fail') {
                    $evidenceOfFailure = true;
                    $this->last['detail'] = trim($this->last['detail'] . ' SPF fail for ' . $ctx['domain'] . '.');
                }
            }
        }

        // 4. nothing aligned passed. Proof the sender is wrong holds the mail whatever the policy says (RR2-5: p=none or no DMARC record
        //    does not make a failed DKIM / SPF check acceptable); a failed DMARC lookup also holds (RR2-2).
        if ($evidenceOfFailure) {
            $this->last['source'] = $policy === 'quarantine' || $policy === 'reject' ? 'dmarc' : 'dkim/spf';
            $this->last['detail'] = trim($this->last['detail'] . ($policy === 'none' ? ' (the From domain publishes no enforcing DMARC policy, but the check failed)' : " DMARC p=$policy."));
            return 'fail';
        }
        if ($policy === 'quarantine' || $policy === 'reject') {
            $this->last['source'] = 'dmarc';
            $this->last['detail'] = trim($this->last['detail'] . " DMARC p=$policy and no aligned DKIM or SPF pass.");
            return 'unauthenticated';
        }
        if ($policy === 'error') {
            $this->last['source'] = 'dmarc';
            $this->last['detail'] = trim($this->last['detail'] . ' The DMARC policy of the From domain could not be looked up, so the sender cannot be authenticated.');
            return 'unauthenticated';
        }
        return 'none';
    }

    /** The DMARC policy for the From domain: 'none' (no record, or p=none) | 'quarantine' | 'reject' | 'error' (a DNS lookup failed: callers must NOT treat it as 'none'). */
    public function dmarcPolicy(string $fromDomain): string
    {
        $labels = explode('.', $fromDomain);
        $candidates = [];
        for ($i = 0; $i < count($labels) - 1 && count($candidates) < 4; $i++) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }
        foreach ($candidates as $i => $dom) {
            $txt = $this->dns->txt('_dmarc.' . $dom);
            if ($txt === null) {
                return 'error';
            }
            $recs = array_values(array_filter($txt, static fn (string $t): bool => preg_match('/^\s*v=DMARC1\s*(;|$)/i', $t) === 1));
            if (count($recs) !== 1) {
                continue;   // none, or ambiguous (RFC 7489: ignore): try the parent
            }
            $tags = array_change_key_case(DkimVerifier::parseTags($recs[0]), CASE_LOWER);
            $p = strtolower($i > 0 ? ($tags['sp'] ?? $tags['p'] ?? '') : ($tags['p'] ?? ''));
            return in_array($p, ['quarantine', 'reject'], true) ? $p : 'none';
        }
        return 'none';
    }

    /** The authserv-id of the topmost Authentication-Results header, matched (case-insensitively) against the administrator's list. */
    public static function authservTrusted(array $headers, array $trustedIds): bool
    {
        $h = $headers['authentication-results'][0] ?? null;
        if (!is_string($h) || $trustedIds === []) {
            return false;
        }
        $id = strtolower(trim((string) preg_replace('/\([^)]*\)/', ' ', explode(';', $h, 2)[0])));
        $id = trim((string) preg_replace('/\s+\d+$/', '', $id));   // optional version
        foreach ($trustedIds as $t) {
            if ($id !== '' && $id === strtolower(trim($t))) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    public static function parseIdList(string $setting): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', strtolower($setting)) ?: [] as $t) {
            if ($t !== '' && preg_match('/^[a-z0-9.\-]+$/', $t) && count($out) < 20) {
                $out[] = $t;
            }
        }
        return $out;
    }

    /**
     * Connecting IP from the topmost Received header and the envelope sender domain (Return-Path), or null when either is not usable.
     * Private, loopback and link-local addresses are an internal hop, not the sender, so they give null.
     *
     * @param list<array{name:string,raw:string}> $rawHeaders
     * @return array{ip:string,domain:string}|null
     */
    public static function spfContext(array $rawHeaders): ?array
    {
        $received = null;
        $returnPath = null;
        foreach ($rawHeaders as $h) {
            if ($h['name'] === 'received' && $received === null) {
                $received = $h['raw'];
            }
            if ($h['name'] === 'return-path' && $returnPath === null) {
                $returnPath = $h['raw'];
            }
        }
        if ($received === null || $returnPath === null) {
            return null;
        }
        if (!preg_match('/\[(?:IPv6:)?([0-9a-f:.]{3,45})\]/i', $received, $m)) {
            return null;
        }
        $ip = $m[1];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        if (!preg_match('/<[^<>@\s]*@([a-z0-9.\-]+)>/i', $returnPath, $d)) {
            return null;   // "<>" (a bounce) or no usable address
        }
        return ['ip' => $ip, 'domain' => strtolower($d[1])];
    }

    private static function aligned(string $fromDomain, string $authDomain): bool
    {
        $authDomain = strtolower($authDomain);
        return $authDomain !== '' && ($fromDomain === $authDomain || str_ends_with($fromDomain, '.' . $authDomain) || str_ends_with($authDomain, '.' . $fromDomain));
    }
}
