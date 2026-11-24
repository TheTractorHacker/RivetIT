<?php

declare(strict_types=1);

namespace ITFlow\Core\Adapter\Endpoint;

/**
 * Who may change what the script library holds (pentest IT-10). A saved script runs as SYSTEM on endpoints and a level-2 technician
 * may run saved scripts, so letting level 2 also write or overwrite script bodies bypassed the level-3 gate on free-form scripts.
 * Writing, editing and importing script bodies now needs the same level as running a free-form script. Running stays at level 2.
 */
final class ScriptLibraryPolicy
{
    /** module_rmm_scripts level needed to create, edit or import a script body (the level that may run free-form scripts). */
    public const WRITE_LEVEL = 3;

    public static function canWriteBodies(int $level): bool
    {
        return $level >= self::WRITE_LEVEL;
    }

    /** SHA-256 of a script body, logged on every create/edit/import so a changed body is attributable without storing the body in the log. */
    public static function bodyHash(string $body): string
    {
        return hash('sha256', $body);
    }

    /**
     * IT-RMM-4 (interim, until RivetCore 0215a7e ships in a release): library scripts are fleet-wide, so a technician restricted to some clients
     * (EndpointTenancy::visibleClientIds() returned a list, not null) may not create them. Core already refuses edit/retire (fleetWide());
     * this closes POST scripts (createScript).
     *
     * @param list<string|int> $segments path after endpoint_devices
     * @param list<int>|null   $visibleClientIds null = unrestricted
     */
    public static function blocksRestrictedWrite(string $method, array $segments, ?array $visibleClientIds): bool
    {
        return $visibleClientIds !== null && strtoupper($method) === 'POST' && count($segments) === 1 && (string) $segments[0] === 'scripts';
    }

    /**
     * IT-RT2 (IT-RMM-4, legacy scripts page): the hand-made scripts table is shared by every technician and its rows run as SYSTEM, so a
     * technician restricted to some clients may not create, overwrite, delete, import or sync any of it either.
     *
     * @param list<int>|null $visibleClientIds null = unrestricted
     */
    public static function blocksRestrictedLegacyWrite(?array $visibleClientIds): bool
    {
        return $visibleClientIds !== null;
    }
}
