<?php

declare(strict_types=1);

namespace ITFlow\Audit;

/**
 * The client address the audit trail records (IT-DS-154). Behind a reverse proxy REMOTE_ADDR is the proxy, so when the app shell's
 * resolveClientIP() (the one getIP(), the logs table and user_sessions use, honouring proxy_hops / Cloudflare) is loaded, use it.
 * Never exits or throws, unlike getIP(): an audit write must not abort a request. Falls back to REMOTE_ADDR.
 */
final class ClientIp
{
    /** @param array<string,mixed>|null $server defaults to $_SERVER */
    public static function resolve(?array $server = null): ?string
    {
        $server ??= $_SERVER;
        $remote = isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : null;
        if ($remote === null || !function_exists('resolveClientIP') || !function_exists('getNetworkPathSettings')) {
            return $remote;
        }
        try {
            $net = \getNetworkPathSettings();
            if ($net['proxy_hops'] !== null || $net['cloudflare']) {
                [$ip] = \resolveClientIP($server, $net['proxy_hops'], $net['cloudflare']);
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    return $ip;
                }
            }
        } catch (\Throwable) {
            // fall through to the direct peer
        }

        return $remote;
    }
}
