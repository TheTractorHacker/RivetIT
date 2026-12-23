<?php

declare(strict_types=1);

namespace ITFlow\Core\Adapter\Endpoint;

use RivetCore\Database\DatabaseInterface;
use RivetCore\Rmm\Contracts\RmmTenancyInterface;

// As in MysqliDatabaseAdapter: between an update's new code and its new packages an older RivetCore has no such interface.
if (interface_exists(\RivetCore\Rmm\Contracts\RmmArchivedClientsInterface::class)) {
    interface CoreArchivedClients extends \RivetCore\Rmm\Contracts\RmmArchivedClientsInterface
    {
    }
} else {
    interface CoreArchivedClients
    {
    }
}

/**
 * RivetIT's clients ("departments"), locations and per-user client scope for the RMM module. The scope rule is the one of the old
 * ITFlow\EndpointAgent\Authz::clientScopeSql(): administrators and users without any user_client_permissions row see every client;
 * anyone else sees the clients listed for them.
 */
final class EndpointTenancy implements RmmTenancyInterface, CoreArchivedClients
{
    public function __construct(private DatabaseInterface $database)
    {
    }

    public function visibleClientIds(int $userId): ?array
    {
        if ($userId <= 0) {
            return [];
        }
        $profile = itflow_user_access_profile($userId);
        if (!empty($profile['admin'])) {
            return null;
        }
        $rows = $this->database->fetchAll('SELECT client_id FROM user_client_permissions WHERE user_id = ?', [$userId]);
        if ($rows === []) {
            return null;
        }

        // Rows exist, so the user is restricted. Client 0 ("no client") is visible to everyone and is not listed: a user whose only row is client 0
        // is restricted to nothing, and gets [] (the old Authz::clientScopeSql() gave that user client 0 only).
        return array_values(array_filter(array_map(static fn (array $r): int => (int) $r['client_id'], $rows), static fn (int $id): bool => $id > 0));
    }

    public function clientName(int $clientId): ?string
    {
        if ($clientId <= 0) {
            return null;   // "no department" is not an existing one: Core uses null as its existence check (e.g. a device transfer target)
        }
        // RmmTenancyInterface contract: null for a deleted OR archived client, so an archived department is never a transfer, panel or token target.
        $row = $this->database->fetchOne('SELECT client_name FROM clients WHERE client_id = ? AND client_archived_at IS NULL', [$clientId]);

        return $row === null ? null : (string) $row['client_name'];
    }

    /** Archived departments: Core then leaves their computers out of schedules, runs on a target, patch lists and automatic updates. */
    public function archivedClientIds(): array
    {
        return array_map(static fn (array $r): int => (int) $r['client_id'], $this->database->fetchAll('SELECT client_id FROM clients WHERE client_archived_at IS NOT NULL'));
    }

    public function locationInClient(int $locationId, int $clientId): bool
    {
        return $this->database->fetchOne('SELECT location_id FROM locations WHERE location_id = ? AND location_client_id = ?', [$locationId, $clientId]) !== null;
    }
}
