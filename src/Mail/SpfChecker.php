<?php

declare(strict_types=1);

namespace ITFlow\Mail;

/**
 * SPF evaluation (RFC 7208, the common subset): ip4, ip6, a, mx, include, redirect, all, with the qualifiers + - ~ ?.
 * At most 10 DNS-querying terms (a, mx, include, redirect, exists) are evaluated per check; more is a permerror, as the RFC says.
 * Not supported, and answered conservatively: macros (permerror), ptr and exists (never match, still counted).
 * Result: pass | fail | softfail | neutral | none | temperror | permerror.
 */
final class SpfChecker
{
    public const MAX_LOOKUPS = 10;
    public const MAX_MX_NAMES = 10;
    public const MAX_DEPTH = 6;

    private int $lookups = 0;

    public function __construct(private readonly DnsResolver $dns)
    {
    }

    public function check(string $ip, string $domain): string
    {
        $this->lookups = 0;
        $bin = @inet_pton($ip);
        $domain = strtolower(trim($domain, ". \t"));
        if ($bin === false || $domain === '' || !preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?$/', $domain)) {
            return 'none';
        }
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            $bin = substr($bin, 12);   // IPv4-mapped IPv6 is an IPv4 address
        }
        return $this->evaluate($bin, $domain, 0);
    }

    private function evaluate(string $ip, string $domain, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            return 'permerror';
        }
        $txt = $this->dns->txt($domain);
        if ($txt === null) {
            return 'temperror';
        }
        $records = array_values(array_filter($txt, static fn (string $t): bool => preg_match('/^v=spf1(\s|$)/i', $t) === 1));
        if ($records === []) {
            return 'none';
        }
        if (count($records) > 1) {
            return 'permerror';
        }
        $terms = preg_split('/\s+/', trim($records[0])) ?: [];
        array_shift($terms);   // v=spf1
        $redirect = null;
        foreach ($terms as $term) {
            if ($term === '') {
                continue;
            }
            if (str_contains($term, '%')) {
                return 'permerror';   // macros are not supported
            }
            if (preg_match('/^redirect=(.+)$/i', $term, $m)) {
                $redirect = $m[1];
                continue;
            }
            if (preg_match('/^[a-z0-9_.\-]+=/i', $term)) {
                continue;   // another modifier (exp= and unknown ones are ignored)
            }
            $q = '+';
            if ($term !== '' && strpos('+-~?', $term[0]) !== false) {
                $q = $term[0];
                $term = substr($term, 1);
            }
            $hit = $this->matches($term, $ip, $domain, $depth);
            if ($hit === 'permerror' || $hit === 'temperror') {
                return $hit;
            }
            if ($hit === true) {
                return ['+' => 'pass', '-' => 'fail', '~' => 'softfail', '?' => 'neutral'][$q];
            }
        }
        if ($redirect !== null) {
            if (++$this->lookups > self::MAX_LOOKUPS) {
                return 'permerror';
            }
            $r = $this->evaluate($ip, strtolower(rtrim($redirect, '.')), $depth + 1);
            return $r === 'none' ? 'permerror' : $r;
        }
        return 'neutral';
    }

    /** @return bool|string true/false, or 'permerror' / 'temperror' */
    private function matches(string $term, string $ip, string $domain, int $depth): bool|string
    {
        if (!preg_match('/^([a-z0-9]+)(?::([^\/]*))?(?:\/(\d+))?(?:\/\/(\d+))?$/i', $term, $m)) {
            return 'permerror';
        }
        $mech = strtolower($m[1]);
        $arg = $m[2] ?? '';
        $isV4 = strlen($ip) === 4;
        switch ($mech) {
            case 'all':
                return true;
            case 'ip4':
            case 'ip6':
                if (!preg_match('/^ip[46]:([0-9a-f.:]+)(?:\/(\d+))?$/i', $term, $mm)) {
                    return 'permerror';
                }
                $net = @inet_pton($mm[1]);
                if ($net === false || (strlen($net) === 4) !== ($mech === 'ip4')) {
                    return 'permerror';
                }
                $len = isset($mm[2]) && $mm[2] !== '' ? (int) $mm[2] : strlen($net) * 8;
                if ($len > strlen($net) * 8) {
                    return 'permerror';
                }
                return strlen($ip) === strlen($net) && self::cidr($ip, $net, $len);
            case 'a':
            case 'mx':
                if (++$this->lookups > self::MAX_LOOKUPS) {
                    return 'permerror';
                }
                $target = $arg !== '' ? strtolower(rtrim($arg, '.')) : $domain;
                $len4 = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 32;
                $len6 = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 128;
                if ($len4 > 32 || $len6 > 128) {
                    return 'permerror';
                }
                $hosts = [$target];
                if ($mech === 'mx') {
                    $mx = $this->dns->mx($target);
                    if ($mx === null) {
                        return 'temperror';
                    }
                    if (count($mx) > self::MAX_MX_NAMES) {
                        return 'permerror';
                    }
                    $hosts = $mx;
                }
                foreach ($hosts as $h) {
                    $addrs = $this->dns->addresses($h);
                    if ($addrs === null) {
                        return 'temperror';
                    }
                    foreach ($addrs as $addr) {
                        $net = @inet_pton($addr);
                        if ($net !== false && strlen($net) === strlen($ip) && self::cidr($ip, $net, $isV4 ? $len4 : $len6)) {
                            return true;
                        }
                    }
                }
                return false;
            case 'include':
                if ($arg === '') {
                    return 'permerror';
                }
                if (++$this->lookups > self::MAX_LOOKUPS) {
                    return 'permerror';
                }
                $r = $this->evaluate($ip, strtolower(rtrim($arg, '.')), $depth + 1);
                if ($r === 'pass') {
                    return true;
                }
                if ($r === 'temperror' || $r === 'permerror' || $r === 'none') {
                    return $r === 'none' ? 'permerror' : $r;
                }
                return false;
            case 'exists':
            case 'ptr':
                if (++$this->lookups > self::MAX_LOOKUPS) {
                    return 'permerror';
                }
                return false;
        }
        return 'permerror';
    }

    private static function cidr(string $ip, string $net, int $len): bool
    {
        $bytes = intdiv($len, 8);
        if ($bytes > 0 && substr($ip, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $bits = $len % 8;
        if ($bits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $bits)) & 0xFF;
        return (ord($ip[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
