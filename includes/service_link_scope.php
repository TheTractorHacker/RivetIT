<?php

declare(strict_types=1);

/*
 * IT-DS-21: add_service / edit_service linked any posted contact, vendor, document, asset, credential, domain or certificate id
 * to a service, including records of another department. serviceLinkIdsInDepartment() keeps only the ids that exist and belong
 * to the service's department (or are company-wide, client id 0).
 */

const SERVICE_LINK_TABLES = [
    'contacts'     => ['contacts', 'contact_id', 'contact_client_id'],
    'vendors'      => ['vendors', 'vendor_id', 'vendor_client_id'],
    'documents'    => ['documents', 'document_id', 'document_client_id'],
    'assets'       => ['assets', 'asset_id', 'asset_client_id'],
    'credentials'  => ['credentials', 'credential_id', 'credential_client_id'],
    'domains'      => ['domains', 'domain_id', 'domain_client_id'],
    'certificates' => ['certificates', 'certificate_id', 'certificate_client_id'],
];

/**
 * @param mixed $postedIds the raw $_POST value (array of ids expected)
 * @return int[] distinct, positive ids that are in $clientId's department or company-wide
 */
function serviceLinkIdsInDepartment(mysqli $mysqli, string $type, mixed $postedIds, int $clientId): array
{
    if (!isset(SERVICE_LINK_TABLES[$type]) || !is_array($postedIds)) {
        return [];
    }
    [$table, $idCol, $clientCol] = SERVICE_LINK_TABLES[$type];
    $ids = array_values(array_unique(array_filter(array_map('intval', $postedIds), static fn (int $i): bool => $i > 0)));
    if ($ids === []) {
        return [];
    }
    $out = [];
    $res = mysqli_query($mysqli, "SELECT $idCol FROM $table WHERE $idCol IN (" . implode(',', $ids) . ") AND $clientCol IN (0, " . (int) $clientId . ')');
    while ($res && ($row = mysqli_fetch_row($res))) {
        $out[] = (int) $row[0];
    }
    return $out;
}
