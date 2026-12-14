<?php

declare(strict_types=1);

namespace ITFlow\Mail;

/**
 * The DNS lookups sender authentication needs. A stub implements this in tests so nothing touches the network.
 * Every method returns null when the lookup could not be completed (timeout, SERVFAIL: a temporary error) and an empty
 * list when the name exists but has no such record (or does not exist).
 */
interface DnsResolver
{
    /** @return string[]|null TXT strings, each record's character-strings already joined */
    public function txt(string $name): ?array;

    /** @return string[]|null IPv4 and IPv6 addresses */
    public function addresses(string $name): ?array;

    /** @return string[]|null mail exchanger host names */
    public function mx(string $name): ?array;
}
