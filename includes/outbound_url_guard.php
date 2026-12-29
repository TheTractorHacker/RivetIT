<?php

declare(strict_types=1);

/*
 * Destination rule for the integration addresses an administrator types (AI provider, UniFi controller, Tactical RMM).
 * The server sends a stored API key there, so loopback, link-local, multicast, "this host" and cloud metadata destinations are
 * refused. Private LAN ranges (10/8, 172.16/12, 192.168/16, fc00::/7, 100.64/10) stay allowed: that is where controllers live.
 * The settings handlers call integrationUrlError() on save; every request calls integrationCurlGuard(), which checks the
 * resolved addresses again and pins the connection to them (DNS rebinding), with redirects off.
 */
if (!function_exists('integrationUrlError')) {
    /** True for an address no integration may point at. Anything unparseable is refused. */
    function integrationIpBlocked(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return true;
        }
        if (strlen($bin) === 16) {
            $head = substr($bin, 0, 12);
            // IPv4 carried inside IPv6: mapped, compatible (also :: and ::1), NAT64 well-known prefix, 6to4
            if ($head === str_repeat("\0", 10) . "\xff\xff" || $head === str_repeat("\0", 12) || $head === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
                return integrationIpBlocked((string) inet_ntop(substr($bin, 12)));
            }
            if (substr($bin, 0, 2) === "\x20\x02") {
                return integrationIpBlocked((string) inet_ntop(substr($bin, 2, 4)));
            }
            return ($bin[0] === "\xfe" && (ord($bin[1]) & 0xC0) === 0x80)            // fe80::/10 link-local
                || $bin[0] === "\xff"                                                // multicast
                || substr($bin, 0, 4) === "\x20\x01\x00\x00"                         // Teredo
                || substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01"                 // local NAT64
                || in_array($bin, [inet_pton('fd00:ec2::254'), inet_pton('fd00:ec2::23'), inet_pton('fd20:ce::254')], true);   // AWS (metadata, pod identity), GCP metadata
        }
        $a = ord($bin[0]);

        return $a === 0 || $a === 127 || $a >= 224                                   // this host, loopback, multicast, reserved
            || ($a === 169 && ord($bin[1]) === 254)                                  // link-local incl. 169.254.169.254
            || in_array(inet_ntop($bin), ['100.100.100.200', '168.63.129.16', '192.0.0.192'], true);   // Alibaba, Azure, Oracle metadata
    }

    /** @return list<string> every address of a host name (empty when it does not resolve) */
    function integrationResolve(string $host): array
    {
        $ips = [];
        if (function_exists('socket_addrinfo_lookup')) {
            foreach (@socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]) ?: [] as $info) {
                $addr = socket_addrinfo_explain($info)['ai_addr'] ?? [];
                $ips[] = (string) ($addr['sin_addr'] ?? $addr['sin6_addr'] ?? '');
            }
        } else {
            $ips = @gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) {
                $ips[] = (string) ($rec['ipv6'] ?? '');
            }
        }

        return array_values(array_unique(array_filter($ips)));
    }

    /**
     * Checks a URL. 'error' is null when it may be used. A name that does not resolve has no error and an empty 'ips': saving it is
     * allowed, sending to it is not.
     *
     * @return array{error: ?string, host: string, port: int, ips: list<string>, literal: bool}
     */
    function integrationUrlInspect(string $url, ?callable $resolver = null): array
    {
        $out = ['error' => null, 'host' => '', 'port' => 0, 'ips' => [], 'literal' => false];
        $refuse = static function (string $why) use (&$out): array {
            $out['error'] = $why;
            return $out;
        };
        $p = preg_match('/[\s\\\\\x00-\x1f]/', $url) ? false : parse_url($url);
        $scheme = is_array($p) ? strtolower((string) ($p['scheme'] ?? '')) : '';
        if (!is_array($p) || !in_array($scheme, ['http', 'https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return $refuse('The address must be a plain http or https URL with a host name, without a user name or password.');
        }
        $host = (string) $p['host'];
        $out['port'] = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        $blocked = 'Loopback, link-local and cloud metadata addresses are not allowed. Use the LAN or public address of the service.';

        if ($host[0] === '[') {
            $host = trim($host, '[]');
            $out['literal'] = true;
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return $refuse('The host in the address is not valid.');
            }
        } else {
            // only plain names and IPv4: curl decodes %xx and other forms that a check on the text would miss
            if (!preg_match('/^[A-Za-z0-9._-]+$/D', $host)) {
                return $refuse('The host in the address is not valid.');
            }
            $host = rtrim(strtolower($host), '.');
            $out['literal'] = (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
            // 127.1, 2130706433, 0x7f.0.0.1: numeric forms curl reads as an IPv4 address
            if (!$out['literal'] && preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/D', $host)) {
                return $refuse('Write an IP address in the usual four-number form.');
            }
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || in_array($host, ['metadata.google.internal', 'metadata.goog'], true)) {
                return $refuse($blocked);
            }
        }
        $out['host'] = $host;
        $out['ips'] = $out['literal'] ? [$host] : array_values(($resolver ?? 'integrationResolve')($host));
        foreach ($out['ips'] as $ip) {
            if (integrationIpBlocked((string) $ip)) {
                return $refuse($blocked);
            }
        }

        return $out;
    }

    /** The reason an address is refused, or null. */
    function integrationUrlError(string $url, ?callable $resolver = null): ?string
    {
        return integrationUrlInspect($url, $resolver)['error'];
    }

    /**
     * curl options for one request to an administrator-set address: redirects off, http(s) only, connection pinned to the addresses
     * that were just checked. Throws when the address is refused or does not resolve.
     *
     * @return array<int, mixed>
     */
    function integrationCurlGuard(string $url, ?callable $resolver = null): array
    {
        $u = integrationUrlInspect($url, $resolver);
        if ($u['error'] !== null) {
            throw new RuntimeException($u['error']);
        }
        if (!$u['ips']) {
            throw new RuntimeException("Could not resolve host " . $u['host']);
        }
        $opts = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if (!$u['literal']) {
            // the entry must name the host exactly as curl will read it from the URL (a trailing dot is kept)
            $opts[CURLOPT_RESOLVE] = [parse_url($url, PHP_URL_HOST) . ':' . $u['port'] . ':' . implode(',', $u['ips'])];
        }

        return $opts;
    }
}
