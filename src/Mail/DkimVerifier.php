<?php

declare(strict_types=1);

namespace ITFlow\Mail;

/**
 * DKIM signature verification (RFC 6376): rsa-sha256, simple and relaxed canonicalization for header and body, body hash and
 * header hash, public key from the selector's TXT record. Works on the original message bytes; verifying from parsed or decoded
 * headers would never match, because the signature covers the exact bytes the sender signed.
 *
 * Deliberately narrow: rsa-sha1 and ed25519 signatures are reported as 'neutral' (not usable, never a pass), signatures with an
 * l= body-length limit are neutral (the limit lets an attacker append content under a valid signature), keys under 1024 bits are
 * refused, and the message, header and record sizes are capped.
 */
final class DkimVerifier
{
    public const MAX_MESSAGE_BYTES = 8388608;   // raw messages above 8 MiB are not verified
    public const MAX_SIGNATURES = 3;            // topmost DKIM-Signature headers checked
    public const MAX_SIGNATURE_HEADER = 8192;
    public const MIN_KEY_BITS = 1024;
    public const MAX_KEY_BITS = 8192;

    public function __construct(private readonly DnsResolver $dns)
    {
    }

    /**
     * @return list<array{domain:string,selector:string,result:string,reason:string}>  result: pass | fail | neutral | temperror
     */
    public function verify(string $rawMessage, ?int $now = null): array
    {
        if ($rawMessage === '' || strlen($rawMessage) > self::MAX_MESSAGE_BYTES) {
            return [];
        }
        [$headers, $body] = self::splitMessage($rawMessage);
        $out = [];
        $seen = 0;
        foreach ($headers as $idx => $h) {
            if ($h['name'] !== 'dkim-signature') {
                continue;
            }
            if (++$seen > self::MAX_SIGNATURES) {
                break;
            }
            $out[] = $this->verifyOne($headers, $idx, $body, $now ?? time());
        }
        return $out;
    }

    /**
     * @param list<array{name:string,raw:string}> $headers
     * @return array{domain:string,selector:string,result:string,reason:string}
     */
    private function verifyOne(array $headers, int $sigIdx, string $body, int $now): array
    {
        $raw = $headers[$sigIdx]['raw'];
        $res = static fn (string $d, string $s, string $r, string $why): array => ['domain' => $d, 'selector' => $s, 'result' => $r, 'reason' => $why];
        if (strlen($raw) > self::MAX_SIGNATURE_HEADER) {
            return $res('', '', 'fail', 'signature header too large');
        }
        $value = substr($raw, (int) strpos($raw, ':') + 1);
        $tags = self::parseTags($value);
        $d = strtolower($tags['d'] ?? '');
        $s = $tags['s'] ?? '';
        if (($tags['v'] ?? '') !== '1' || $d === '' || $s === '' || !isset($tags['b'], $tags['bh'], $tags['h'])) {
            return $res($d, $s, 'fail', 'malformed signature');
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $d) || !preg_match('/^[a-z0-9_]([a-z0-9._\-]*[a-z0-9_])?$/i', $s)) {
            return $res($d, $s, 'fail', 'bad d= or s=');
        }
        if (strtolower($tags['a'] ?? '') !== 'rsa-sha256') {
            return $res($d, $s, 'neutral', 'algorithm not supported');
        }
        if (isset($tags['l'])) {
            return $res($d, $s, 'neutral', 'l= body length limit not accepted');
        }
        if (isset($tags['x']) && ctype_digit($tags['x']) && (int) $tags['x'] < $now) {
            return $res($d, $s, 'fail', 'signature expired');
        }
        if (isset($tags['t']) && ctype_digit($tags['t']) && (int) $tags['t'] > $now + 86400) {
            return $res($d, $s, 'fail', 'signature timestamp in the future');
        }
        $canon = strtolower($tags['c'] ?? 'simple/simple');
        $parts = explode('/', $canon, 2);
        $hc = $parts[0];
        $bc = $parts[1] ?? 'simple';
        if (!in_array($hc, ['simple', 'relaxed'], true) || !in_array($bc, ['simple', 'relaxed'], true)) {
            return $res($d, $s, 'fail', 'bad canonicalization');
        }
        $signed = array_values(array_filter(array_map(static fn (string $n): string => strtolower(trim($n)), explode(':', $tags['h'])), static fn (string $n): bool => $n !== ''));
        if (!in_array('from', $signed, true)) {
            return $res($d, $s, 'fail', 'From is not signed');
        }
        // RR2-4 (RFC 6376 8.15): verification picks the BOTTOM instance of a header, but the application reads the TOP one, so an unsigned
        // second From (or Subject, Date, To, Message-ID) added above a genuinely signed message would verify as the original sender. A message
        // with more than one From is never accepted; the other single-instance headers the signature covers must also appear exactly once.
        $count = [];
        foreach ($headers as $hh) {
            $count[$hh['name']] = ($count[$hh['name']] ?? 0) + 1;
        }
        if (($count['from'] ?? 0) > 1) {
            return $res($d, $s, 'fail', 'more than one From header');
        }
        foreach (['subject', 'date', 'to', 'message-id'] as $single) {
            if (in_array($single, $signed, true) && ($count[$single] ?? 0) > 1) {
                return $res($d, $s, 'fail', "more than one $single header");
            }
        }

        // body hash
        $bh = base64_decode(preg_replace('/\s+/', '', $tags['bh']) ?? '', true);
        if ($bh === false || $bh === '') {
            return $res($d, $s, 'fail', 'bad bh=');
        }
        if (!hash_equals(hash('sha256', self::canonBody($body, $bc), true), $bh)) {
            return $res($d, $s, 'fail', 'body hash mismatch');
        }

        // public key
        $txt = $this->dns->txt($s . '._domainkey.' . $d);
        if ($txt === null) {
            return $res($d, $s, 'temperror', 'key lookup failed');
        }
        $key = null;
        foreach ($txt as $rec) {
            $kt = self::parseTags($rec);
            if (isset($kt['p']) && (($kt['v'] ?? 'DKIM1') === 'DKIM1') && strtolower($kt['k'] ?? 'rsa') === 'rsa') {
                $key = preg_replace('/\s+/', '', $kt['p']) ?? '';
                break;
            }
        }
        if ($key === null) {
            return $res($d, $s, 'fail', 'no usable key record');
        }
        if ($key === '') {
            return $res($d, $s, 'fail', 'key revoked');
        }
        $der = base64_decode($key, true);
        if ($der === false || strlen($der) > 2048) {
            return $res($d, $s, 'fail', 'bad key encoding');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $pk = @openssl_pkey_get_public($pem);
        if ($pk === false) {
            return $res($d, $s, 'fail', 'key not parseable');
        }
        $det = openssl_pkey_get_details($pk);
        $bits = (int) ($det['bits'] ?? 0);
        if (($det['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA || $bits < self::MIN_KEY_BITS || $bits > self::MAX_KEY_BITS) {
            return $res($d, $s, 'fail', 'key size not accepted');
        }

        // header hash: the headers named in h= (each name consumes instances from the bottom up), then the signature header with b= emptied
        $data = '';
        $used = [];
        foreach ($signed as $name) {
            for ($i = count($headers) - 1; $i >= 0; $i--) {
                if ($headers[$i]['name'] === $name && !isset($used[$i])) {
                    $used[$i] = true;
                    $data .= self::canonHeader($headers[$i]['raw'], $hc) . "\r\n";
                    break;
                }
            }
        }
        // the signature header with the VALUE of its b= tag emptied (every other byte kept, folding included)
        $colon = (int) strpos($raw, ':');
        $parts = explode(';', substr($raw, $colon + 1));
        foreach ($parts as $pi => $part) {
            $eq = strpos($part, '=');
            if ($eq !== false && trim(substr($part, 0, $eq)) === 'b') {
                $parts[$pi] = substr($part, 0, $eq + 1);
                break;
            }
        }
        $sigHeader = substr($raw, 0, $colon + 1) . implode(';', $parts);
        $data .= self::canonHeader($sigHeader, $hc);
        $sig = base64_decode(preg_replace('/\s+/', '', $tags['b']) ?? '', true);
        if ($sig === false || $sig === '') {
            return $res($d, $s, 'fail', 'bad b=');
        }
        $ok = openssl_verify($data, $sig, $pk, OPENSSL_ALGO_SHA256);
        return $ok === 1 ? $res($d, $s, 'pass', 'signature verified') : $res($d, $s, 'fail', 'signature does not match');
    }

    /**
     * Header block and body of a raw message. Headers keep their original text (folding included) in 'raw'.
     *
     * @return array{0:list<array{name:string,raw:string}>,1:string}
     */
    public static function splitMessage(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);          // normalise, the canonical forms below use CRLF
        $pos = strpos($raw, "\n\n");
        $block = $pos === false ? $raw : substr($raw, 0, $pos);
        $body = $pos === false ? '' : substr($raw, $pos + 2);
        $headers = [];
        foreach (explode("\n", $block) as $line) {
            if ($line === '') {
                continue;
            }
            if (($line[0] === ' ' || $line[0] === "\t") && $headers !== []) {
                $headers[count($headers) - 1]['raw'] .= "\r\n" . $line;
                continue;
            }
            $c = strpos($line, ':');
            if ($c === false || $c === 0) {
                continue;   // an mbox "From " line or junk
            }
            $headers[] = ['name' => strtolower(trim(substr($line, 0, $c))), 'raw' => $line];
        }
        return [$headers, str_replace("\n", "\r\n", $body)];
    }

    public static function canonBody(string $body, string $mode): string
    {
        $lines = explode("\r\n", $body);
        if ($mode === 'relaxed') {
            $lines = array_map(static fn (string $l): string => rtrim((string) preg_replace('/[ \t]+/', ' ', $l), ' '), $lines);
        }
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }
        if ($lines === []) {
            return $mode === 'relaxed' ? '' : "\r\n";
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    public static function canonHeader(string $raw, string $mode): string
    {
        if ($mode === 'simple') {
            return $raw;
        }
        $c = strpos($raw, ':');
        $name = strtolower(trim(substr($raw, 0, (int) $c)));
        $val = substr($raw, (int) $c + 1);
        $val = (string) preg_replace('/\r\n(?=[ \t])/', '', $val);
        $val = trim((string) preg_replace('/[ \t]+/', ' ', $val), ' ');
        return $name . ':' . $val;
    }

    /** @return array<string,string> tag => value, whitespace around the tag name and trimmed value (RFC 6376 3.2); first occurrence wins */
    public static function parseTags(string $v): array
    {
        $out = [];
        foreach (explode(';', $v) as $part) {
            $e = strpos($part, '=');
            if ($e === false) {
                continue;
            }
            $k = trim(substr($part, 0, $e));
            if ($k === '' || isset($out[$k])) {
                continue;
            }
            $out[$k] = trim((string) preg_replace('/\r?\n[ \t]*/', '', substr($part, $e + 1)));
        }
        return $out;
    }
}
