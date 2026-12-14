<?php

declare(strict_types=1);

namespace ITFlow\Mail;

/**
 * DnsResolver over dns_get_record() with a short resolver timeout, an in-process cache and hard caps. A mailbox poll is one short
 * process, so an in-process cache is enough: it stops one message from asking the same name twice and bounds the total lookups.
 */
final class SystemDnsResolver implements DnsResolver
{
    public const MAX_LOOKUPS = 40;       // per resolver instance (one inbound message)
    public const MAX_TXT_BYTES = 8192;   // longer records are ignored

    /** @var array<string,array<int,string>|null> */
    private array $cache = [];
    private int $lookups = 0;

    public function __construct(private readonly int $timeoutSeconds = 3)
    {
    }

    public function txt(string $name): ?array
    {
        $recs = $this->query($name, DNS_TXT);
        if ($recs === null) {
            return null;
        }
        $out = [];
        foreach ($recs as $r) {
            $v = isset($r['entries']) && is_array($r['entries']) ? implode('', $r['entries']) : (string) ($r['txt'] ?? '');
            if ($v !== '' && strlen($v) <= self::MAX_TXT_BYTES) {
                $out[] = $v;
            }
        }
        return $out;
    }

    public function addresses(string $name): ?array
    {
        $a = $this->query($name, DNS_A);
        $aaaa = $this->query($name, DNS_AAAA);
        if ($a === null && $aaaa === null) {
            return null;
        }
        $out = [];
        foreach ((array) $a as $r) {
            $out[] = (string) ($r['ip'] ?? '');
        }
        foreach ((array) $aaaa as $r) {
            $out[] = (string) ($r['ipv6'] ?? '');
        }
        return array_values(array_filter($out, static fn (string $v): bool => $v !== ''));
    }

    public function mx(string $name): ?array
    {
        $recs = $this->query($name, DNS_MX);
        if ($recs === null) {
            return null;
        }
        usort($recs, static fn (array $x, array $y): int => (int) ($x['pri'] ?? 0) <=> (int) ($y['pri'] ?? 0));
        return array_values(array_filter(array_map(static fn (array $r): string => strtolower(rtrim((string) ($r['target'] ?? ''), '.')), $recs)));
    }

    /** @return array<int,array<string,mixed>>|null */
    private function query(string $name, int $type): ?array
    {
        $name = strtolower(rtrim(trim($name), '.'));
        if ($name === '' || strlen($name) > 253 || !preg_match('/^[a-z0-9_]([a-z0-9_.\-]*[a-z0-9_])?$/', $name)) {
            return [];
        }
        $key = $type . ':' . $name;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        if (++$this->lookups > self::MAX_LOOKUPS) {
            return $this->cache[$key] = null;
        }
        // glibc reads RES_OPTIONS when the resolver is (re)initialised: a short timeout and a single attempt per server.
        @putenv('RES_OPTIONS=timeout:' . max(1, $this->timeoutSeconds) . ' attempts:1');
        $recs = @dns_get_record($name, $type);
        // false is a resolver failure; NXDOMAIN / NODATA come back as an empty array on the platforms we run on.
        return $this->cache[$key] = $recs === false ? null : $recs;
    }
}
