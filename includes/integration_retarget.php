<?php

declare(strict_types=1);

/*
 * IT-DS-35: the re-target rule for every integration settings handler. A stored, write-only secret was entered for ONE destination. When an
 * administrator changes the address (URL, host or port) the secret is never sent to the new one: the handler drops it (or ignores it for the test
 * connection) and the administrator types it again. Same rule as admin/post/quality.php (includes/quality_retarget.php).
 */
if (!function_exists('integrationDestination')) {
    /** Normalised destination of a URL or host: scheme + lower-case host + port for a URL, lower-case host[:port] otherwise. The path is not part of it. */
    function integrationDestination(string $value, ?int $port = null): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $value)) {
            $p = parse_url($value);
            if (!is_array($p) || empty($p['host'])) {
                return strtolower($value);
            }
            $scheme = strtolower((string) ($p['scheme'] ?? ''));
            $def = ['http' => 80, 'https' => 443][$scheme] ?? 0;

            return $scheme . '://' . strtolower((string) $p['host']) . ':' . (int) ($p['port'] ?? $def);
        }

        return strtolower(rtrim($value, '/')) . ($port !== null ? ':' . $port : '');
    }

    /**
     * True when the destination was changed to a different, non-empty one (an empty new value sends nothing anywhere; an empty old one means the secret
     * was never tied to an address, so it counts as moved). The two arguments are the old and new URL/host values.
     */
    function integrationRetargeted(string $oldValue, string $newValue, ?int $oldPort = null, ?int $newPort = null): bool
    {
        $new = integrationDestination($newValue, $newPort);
        if ($new === '') {
            return false;
        }

        return integrationDestination($oldValue, $oldPort) !== $new;
    }
}
