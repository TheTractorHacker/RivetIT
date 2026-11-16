<?php

namespace ITFlow\Integrations\Odoo;

use ITFlow\Directory\FieldMapping;

/**
 * OdooDirectoryMapper — matches Odoo hr.department/hr.employee records
 * (pulled via OdooClient::listDepartments()/listEmployees()) to RivetIT
 * clients (departments) and contacts (employees). Mirrors
 * IntuneAssetMapper's structure/conventions closely: per-record try/catch,
 * a dedicated link table per entity, and a defensive "upsert the link row"
 * step to handle a matched/created local row that's already linked under a
 * different Odoo id (renamed/recreated department, rehired employee).
 *
 * Match priority for departments: (1) existing client_odoo_links row for
 * this odoo_department_id, (2) exact clients.client_name match among
 * non-archived clients, (3) create a new client.
 *
 * Match priority for employees: (1) existing contact_odoo_links row for
 * this odoo_employee_id, (2) exact contacts.contact_email match among
 * non-archived contacts, (3) create a new contact.
 *
 * REPORTING STRUCTURE: hr.employee.parent_id (Odoo's own "Manager" field on
 * an employee - distinct from hr.department.parent_id, that department's
 * parent department, despite the identical field name on a different model)
 * is synced into contacts.contact_manager_id, the same column
 * agent/org_chart.php's org chart reads to draw reporting lines. Resolved
 * in a second pass after every employee in the run has a contact_id -
 * same two-pass shape as syncDepartments()'s own client_parent_id
 * resolution just below, and for the identical reason: Odoo can return a
 * report before their manager within one page of results. ONLY WRITES
 * WHEN A MANAGER WAS ACTUALLY RESOLVED this run (see syncEmployees()'s own
 * comment) - an employee with no manager in Odoo, or whose manager could
 * not be resolved this run, keeps whatever contact_manager_id already had
 * rather than being forced to NULL; a manager who is their own report
 * (self-reference) is refused and reported as an error, never applied.
 *
 * One-way pull only - never writes to Odoo.
 */
class OdooDirectoryMapper {

    private $mysqli;
    private int $odooIntegrationId;
    private int $triggeredBy;
    private ?array $clientDefaults = null;

    public function __construct($mysqli, int $odooIntegrationId, int $triggeredBy = 0) {
        $this->mysqli            = $mysqli;
        $this->odooIntegrationId = $odooIntegrationId;
        $this->triggeredBy       = $triggeredBy;
    }

    /**
     * @param array $departments raw hr.department records from OdooClient::listDepartments()
     * @return array{created:int,updated:int,matched:int,skipped:int,errors:string[],idMap:array<int,int>}
     */
    public function syncDepartments(array $departments): array {
        $stats = ['created' => 0, 'updated' => 0, 'matched' => 0, 'skipped' => 0, 'errors' => [], 'idMap' => []];

        $clientMap = []; // odoo_department_id => client_id
        $parentMap = []; // odoo_department_id => parent odoo_department_id|null

        foreach ($departments as $dept) {
            $label = \ITFlow\Security\PlainText::clean($dept['name'] ?? '') ?: ('id ' . intval($dept['id'] ?? 0));
            try {
                [$outcome, $clientId] = $this->syncDepartment($dept);

                if ($outcome === 'skipped') {
                    $stats['skipped']++;
                    continue;
                }

                $stats[$outcome]++;

                $odoo_id = intval($dept['id']);
                $clientMap[$odoo_id] = $clientId;

                $parent_field = $dept['parent_id'] ?? false;
                $parentMap[$odoo_id] = is_array($parent_field) ? intval($parent_field[0]) : null;
            } catch (\Exception $e) {
                $stats['errors'][] = "$label: " . $e->getMessage();
                $stats['skipped']++;
            }
        }

        // Second pass: resolve client_parent_id now that every department in
        // this run has a client_id, since Odoo can return a child department
        // before its parent within one page of results.
        foreach ($clientMap as $odooId => $clientId) {
            $parentOdooId = $parentMap[$odooId] ?? null;
            $parentClientId = $parentOdooId !== null ? ($clientMap[$parentOdooId] ?? null) : null;

            if ($parentClientId !== null && $parentClientId === $clientId) {
                $stats['errors'][] = "Department (odoo id $odooId) lists itself as its own parent - skipped";
                continue;
            }

            $value = $parentClientId !== null ? $parentClientId : 'NULL';
            mysqli_query($this->mysqli, "UPDATE clients SET client_parent_id=$value WHERE client_id=$clientId");
        }

        $stats['idMap'] = $clientMap;

        return $stats;
    }

    /**
     * @param array $employees raw hr.employee records from OdooClient::listEmployees()
     * @param array<int,int> $departmentIdMap from syncDepartments()['idMap']
     * @return array{created:int,updated:int,matched:int,skipped:int,errors:string[]}
     */
    public function syncEmployees(array $employees, array $departmentIdMap): array {
        $stats = ['created' => 0, 'updated' => 0, 'matched' => 0, 'skipped' => 0, 'errors' => []];

        // Loaded once per run, not per employee - same reasoning as
        // MicrosoftDirectoryMapper::syncEmployees(): this table doesn't
        // change mid-sync. FieldMapping::forProvider() already filters to
        // enabled rows with an allow-listed target_field.
        $fieldMap = FieldMapping::forProvider($this->mysqli, 'odoo');

        $contactMap = []; // odoo_employee_id => contact_id, for the manager-resolution pass below
        $managerMap = []; // odoo_employee_id => odoo_manager_id|null (that employee's own hr.employee.parent_id)

        foreach ($employees as $emp) {
            $label = trim((string) ($emp['name'] ?? '')) ?: ('id ' . intval($emp['id'] ?? 0));
            try {
                [$outcome, $contactId] = $this->syncEmployee($emp, $departmentIdMap, $fieldMap);
                $stats[$outcome]++;

                if ($outcome !== 'skipped') {
                    $odoo_id = intval($emp['id']);
                    $contactMap[$odoo_id] = $contactId;

                    $manager_field = $emp['parent_id'] ?? false;
                    $managerMap[$odoo_id] = is_array($manager_field) ? intval($manager_field[0]) : null;
                }
            } catch (\Exception $e) {
                $stats['errors'][] = "$label: " . $e->getMessage();
                $stats['skipped']++;
            }
        }

        // Second pass: resolve contact_manager_id now that every employee in
        // this run has a contact_id, since Odoo can return a report before
        // their manager within one page of results - same reasoning, same
        // shape, as syncDepartments()'s own client_parent_id pass above.
        //
        // ONLY WRITES WHEN A MANAGER WAS ACTUALLY RESOLVED, same as
        // applyEmployeeFields()'s own contact_client_id handling just above
        // ("only move a contact's department when this run actually
        // resolved one... shouldn't regress an already-assigned contact")-
        // a transient miss (this employee's manager exists in Odoo but was
        // not itself found among the employees resolved this run - filtered
        // out on the Odoo side, or that specific record errored) must not
        // silently blank out a manager that was set by a PREVIOUS sync, or
        // set by hand locally on a contact this integration never touched
        // before. Odoo genuinely reporting "no manager" for this employee
        // is indistinguishable, at this point, from "could not resolve" -
        // both leave the field alone rather than guessing which one it was.
        foreach ($contactMap as $odooId => $contactId) {
            $managerOdooId = $managerMap[$odooId] ?? null;
            $managerContactId = $managerOdooId !== null ? ($contactMap[$managerOdooId] ?? null) : null;

            if ($managerContactId === null) {
                continue;
            }

            if ($managerContactId === $contactId) {
                $stats['errors'][] = "Employee (odoo id $odooId) lists itself as its own manager - skipped";
                continue;
            }

            mysqli_query($this->mysqli, "UPDATE contacts SET contact_manager_id=$managerContactId WHERE contact_id=$contactId");
        }

        return $stats;
    }

    /** @return array{0:string,1:?int} [outcome, client_id|null] */
    private function syncDepartment(array $dept): array {
        $m       = $this->mysqli;
        $intg_id = $this->odooIntegrationId;

        $odoo_department_id = intval($dept['id'] ?? 0);
        $name = \ITFlow\Security\PlainText::clean($dept['name'] ?? '');

        if ($odoo_department_id <= 0 || $name === '') {
            return ['skipped', null];
        }

        $name_esc = mysqli_real_escape_string($m, $name);

        // ----- Step 1: check existing link -----
        $existing = mysqli_fetch_assoc(mysqli_query($m,
            "SELECT client_id FROM client_odoo_links WHERE odoo_integration_id=$intg_id AND odoo_department_id=$odoo_department_id LIMIT 1"
        ));

        if ($existing) {
            $client_id = intval($existing['client_id']);
            mysqli_query($m, "UPDATE clients SET client_name='$name_esc' WHERE client_id=$client_id");
            return ['updated', $client_id];
        }

        // ----- Step 2: exact-name match among non-archived clients -----
        $matched = mysqli_fetch_assoc(mysqli_query($m,
            "SELECT client_id FROM clients WHERE client_name='$name_esc' AND client_archived_at IS NULL LIMIT 1"
        ));

        if ($matched) {
            $client_id = intval($matched['client_id']);
            $this->upsertDepartmentLink($client_id, $odoo_department_id);
            return ['matched', $client_id];
        }

        // ----- Step 3: create a new client -----
        [$currency, $net_terms] = $this->getClientDefaults();
        $currency_esc = mysqli_real_escape_string($m, $currency);

        mysqli_query($m,
            "INSERT INTO clients SET
             client_name='$name_esc', client_status='Active',
             client_currency_code='$currency_esc', client_net_terms=$net_terms,
             client_created_at=NOW()"
        );
        $client_id = intval(mysqli_insert_id($m));
        $this->upsertDepartmentLink($client_id, $odoo_department_id);

        return ['created', $client_id];
    }

    private function upsertDepartmentLink(int $clientId, int $odooDepartmentId): void {
        $m       = $this->mysqli;
        $intg_id = $this->odooIntegrationId;

        // client_odoo_links has a UNIQUE KEY on (client_id, odoo_integration_id) -
        // the client we just matched/created may already carry a link row for
        // this integration under a *different* odoo_department_id (e.g. the
        // department was renamed/recreated on the Odoo side). Update that row
        // in place instead of blind-inserting, which would otherwise throw a
        // duplicate-key error and abort the sync for this department.
        $existing_link = mysqli_fetch_assoc(mysqli_query($m,
            "SELECT id FROM client_odoo_links WHERE client_id=$clientId AND odoo_integration_id=$intg_id LIMIT 1"
        ));

        if ($existing_link) {
            mysqli_query($m, "UPDATE client_odoo_links SET odoo_department_id=$odooDepartmentId WHERE id=" . intval($existing_link['id']));
        } else {
            mysqli_query($m, "INSERT INTO client_odoo_links SET client_id=$clientId, odoo_integration_id=$intg_id, odoo_department_id=$odooDepartmentId");
        }
    }

    /** @return array{0:string,1:?int} [outcome, contact_id|null] - contact_id is null only when outcome is 'skipped' */
    private function syncEmployee(array $emp, array $departmentIdMap, array $fieldMap): array {
        $m       = $this->mysqli;
        $intg_id = $this->odooIntegrationId;

        $odoo_employee_id = intval($emp['id'] ?? 0);
        $name = \ITFlow\Security\PlainText::clean($emp['name'] ?? '');

        if ($odoo_employee_id <= 0 || $name === '') {
            return ['skipped', null];
        }

        $name_esc  = mysqli_real_escape_string($m, $name);
        // work_email is the unconditional match/create identity field, same
        // as Microsoft's mail/userPrincipalName - it is never itself
        // reconfigurable via Field Mapping, only the other 3 source fields
        // (job_title/work_phone/mobile_phone) are.
        $email     = trim((string) ($emp['work_email'] ?? ''));
        $email_esc = mysqli_real_escape_string($m, $email);
        $mapped_set_sql = $this->buildMappedFieldsSql($emp, $fieldMap);
        $active    = !empty($emp['active']);
        $employment_status = $active ? 'active' : 'terminated';

        $dept_field   = $emp['department_id'] ?? false;
        $dept_odoo_id = is_array($dept_field) ? intval($dept_field[0]) : null;
        $contact_client_id = ($dept_odoo_id !== null && isset($departmentIdMap[$dept_odoo_id]))
            ? intval($departmentIdMap[$dept_odoo_id])
            : 0;

        // ----- Step 1: check existing link -----
        $existing = mysqli_fetch_assoc(mysqli_query($m,
            "SELECT contact_id FROM contact_odoo_links WHERE odoo_integration_id=$intg_id AND odoo_employee_id=$odoo_employee_id LIMIT 1"
        ));

        if ($existing) {
            $contact_id = intval($existing['contact_id']);
            $this->applyEmployeeFields($contact_id, $name_esc, $email, $email_esc, $employment_status, $active, $contact_client_id, $mapped_set_sql);
            return ['updated', $contact_id];
        }

        // ----- Step 2: match by email among non-archived contacts -----
        $contact_id = null;
        if ($email !== '') {
            // IT-DS-33: contact_email is free text that department contacts and restricted agents can edit, so an email match must never
            // mint an identity link on its own. Link only when exactly ONE live contact has that email, and never to a contact that owns a
            // portal login unless it is already linked in this integration (a rehire under a new employee id). Anything else is skipped
            // (the admin links it by hand in Odoo link checks) instead of guessing.
            $cands = [];
            $res = mysqli_query($m,
                "SELECT c.contact_id, c.contact_user_id,
                        EXISTS (SELECT 1 FROM contact_odoo_links l WHERE l.contact_id = c.contact_id AND l.odoo_integration_id = $intg_id) AS has_link
                 FROM contacts c WHERE c.contact_email='$email_esc' AND c.contact_archived_at IS NULL LIMIT 2"
            );
            while ($res && ($row = mysqli_fetch_assoc($res))) {
                $cands[] = $row;
            }
            if (count($cands) > 1) {
                return ['skipped', null];
            }
            if (count($cands) === 1) {
                if (intval($cands[0]['contact_user_id']) > 0 && !intval($cands[0]['has_link'])) {
                    return ['skipped', null];
                }
                // IR8: Step 1 has shown nobody holds this employee id, so a candidate that already carries a link in this integration is
                // linked to a DIFFERENT employee. An e-mail match is never proof of identity, so an existing identity link is never moved
                // from here (a login-owning peer with a known e-mail could otherwise take over a new hire's employee id). Skip it; an
                // administrator relinks a genuine rehire in Odoo link checks.
                if (intval($cands[0]['has_link'])) {
                    if (function_exists('logApp')) {
                        logApp('Odoo', 'warning', "Odoo employee #$odoo_employee_id matches contact #" . (int) $cands[0]['contact_id'] . " by e-mail, but that contact is already linked to another employee; not relinked (use Odoo link checks).");
                    }
                    return ['skipped', null];
                }
                $contact_id = intval($cands[0]['contact_id']);
            }
        }

        if ($contact_id !== null) {
            // IR8: write the identity link first; only a contact that really holds it takes the employee's name, status and department.
            if (!$this->upsertEmployeeLink($contact_id, $odoo_employee_id)) {
                return ['skipped', null];
            }
            $this->applyEmployeeFields($contact_id, $name_esc, $email, $email_esc, $employment_status, $active, $contact_client_id, $mapped_set_sql);
            return ['matched', $contact_id];
        }

        // ----- Step 3: create a new contact -----
        $archived_sql = $active ? 'NULL' : 'NOW()';
        mysqli_query($m,
            "INSERT INTO contacts SET
             contact_name='$name_esc', contact_email='$email_esc',
             contact_client_id=$contact_client_id, contact_employee_type='employee',
             contact_employment_status='$employment_status', contact_archived_at=$archived_sql,
             contact_created_at=NOW()" . ($mapped_set_sql !== '' ? ", $mapped_set_sql" : '')
        );
        $contact_id = intval(mysqli_insert_id($m));
        $this->upsertEmployeeLink($contact_id, $odoo_employee_id);
        \ITFlow\Workflow\LifecycleEvents::afterChange($m, $contact_id, null);

        return ['created', $contact_id];
    }

    // Builds the SET fragment for whatever contacts.* columns the admin has
    // enabled via Field Mapping for provider='odoo' (job_title/work_phone/
    // mobile_phone - work_email is handled separately in syncEmployee(),
    // it is this mapper's identity field and not itself reconfigurable).
    // $fieldMap is already filtered to enabled rows with an allow-listed
    // target_field by FieldMapping::forProvider(), but isValidTargetField()
    // is checked again here anyway - same reasoning as
    // MicrosoftDirectoryMapper::buildMappedFieldsSql(): target_field becomes
    // a bare SQL column identifier below, and the fixed contract requires
    // that check at every point a target_field reaches SQL.
    private function buildMappedFieldsSql(array $emp, array $fieldMap): string {
        $m = $this->mysqli;

        $sourceValues = [
            'job_title'     => trim((string) ($emp['job_title'] ?? '')),
            'work_phone'    => trim((string) ($emp['work_phone'] ?? '')),
            'mobile_phone'  => trim((string) ($emp['mobile_phone'] ?? '')),
        ];

        $assignments = [];
        foreach ($fieldMap as $sourceField => $targetField) {
            if (!array_key_exists($sourceField, $sourceValues)) {
                continue; // a mapping row for a source field this provider doesn't offer (e.g. a stray 'work_email' row, or garbage)
            }
            if (!FieldMapping::isValidTargetField($targetField)) {
                continue;
            }

            $value_esc = mysqli_real_escape_string($m, \ITFlow\Security\PlainText::clean($sourceValues[$sourceField]));
            $assignments[] = "`$targetField`='$value_esc'";
        }

        return implode(', ', $assignments);
    }

    // $email/$emailEsc kept separate since an empty Odoo work_email should never
    // blank out a human-entered contact_email - the field is only included in
    // the SET clause when Odoo actually supplied a value.
    private function applyEmployeeFields(int $contactId, string $nameEsc, string $email, string $emailEsc, string $employmentStatus, bool $active, int $contactClientId, string $mappedSetSql): void {
        // A person archived by hand in Training > People (odoo_archive_hold) stays archived while Odoo still lists them as active.
        $held = $this->archiveHoldAvailable()
            ? "EXISTS (SELECT 1 FROM contact_odoo_links h WHERE h.contact_id = $contactId AND h.odoo_archive_hold = 1)"
            : '0';
        $sql = "UPDATE contacts SET
            contact_name='$nameEsc',
            contact_employment_status='$employmentStatus',
            contact_archived_at=" . ($active ? "IF($held, COALESCE(contact_archived_at, NOW()), NULL)" : 'COALESCE(contact_archived_at, NOW())');

        if ($email !== '') {
            $sql .= ", contact_email='$emailEsc'";
        }
        if ($mappedSetSql !== '') {
            $sql .= ", $mappedSetSql";
        }
        // Only move a contact's department when this run actually resolved one -
        // a transient lookup miss (e.g. that department errored this run)
        // shouldn't regress an already-assigned contact back to unassigned.
        if ($contactClientId > 0) {
            $sql .= ", contact_client_id=$contactClientId";
        }

        $sql .= " WHERE contact_id=$contactId";

        $lifecycleBefore = \ITFlow\Workflow\LifecycleEvents::snapshot($this->mysqli, $contactId);
        mysqli_query($this->mysqli, $sql);
        // employee.terminated when Odoo marks someone inactive, employee.hired when they become active again (off unless auto-start is on)
        \ITFlow\Workflow\LifecycleEvents::afterChange($this->mysqli, $contactId, $lifecycleBefore);
    }

    private function archiveHoldAvailable(): bool {
        static $has = null;
        if ($has === null) {
            $r = mysqli_query($this->mysqli, "SHOW COLUMNS FROM contact_odoo_links LIKE 'odoo_archive_hold'");
            $has = $r && mysqli_num_rows($r) > 0;
        }
        return $has;
    }

    /** @return bool true when the contact now holds the link for this employee id */
    private function upsertEmployeeLink(int $contactId, int $odooEmployeeId): bool {
        $m       = $this->mysqli;
        $intg_id = $this->odooIntegrationId;

        // Same defensive upsert as upsertDepartmentLink() - a matched contact
        // may already carry a link row for this integration under a different
        // odoo_employee_id (e.g. a rehired employee gets a new Odoo employee id
        // but keeps the same work email).
        $existing_link = mysqli_fetch_assoc(mysqli_query($m,
            "SELECT id FROM contact_odoo_links WHERE contact_id=$contactId AND odoo_integration_id=$intg_id LIMIT 1"
        ));

        // UNIQUE(odoo_integration_id, odoo_employee_id) (DB 2.6.237, IT-DS-33): an Odoo employee belongs to one contact. If another contact already
        // holds this employee id, leave that link alone and report it instead of letting the duplicate-key error abort the whole sync.
        $holder = mysqli_fetch_assoc(mysqli_query($m,
            "SELECT contact_id FROM contact_odoo_links WHERE odoo_integration_id=$intg_id AND odoo_employee_id=$odooEmployeeId AND contact_id<>$contactId LIMIT 1"
        ));
        if ($holder) {
            if (function_exists('logApp')) {
                logApp('Odoo', 'warning', "Odoo employee #$odooEmployeeId is already linked to contact #" . (int) $holder['contact_id'] . "; contact #$contactId was not linked to it.");
            }
            return false;
        }

        try {
            if ($existing_link) {
                mysqli_query($m, "UPDATE contact_odoo_links SET odoo_employee_id=$odooEmployeeId WHERE id=" . intval($existing_link['id']));
            } else {
                mysqli_query($m, "INSERT INTO contact_odoo_links SET contact_id=$contactId, odoo_integration_id=$intg_id, odoo_employee_id=$odooEmployeeId");
            }
        } catch (\mysqli_sql_exception $e) {
            if ((int) $e->getCode() !== 1062) {
                throw $e;
            }
            if (function_exists('logApp')) {
                logApp('Odoo', 'warning', "Odoo employee #$odooEmployeeId link for contact #$contactId was refused by the unique key (another contact holds it).");
            }
            return false;
        }

        return true;
    }

    // client_currency_code/client_net_terms are NOT NULL with no DB default,
    // so a newly-created client needs something - source the same values
    // agent/post/client.php's own creators use (companies.company_currency,
    // settings.config_default_net_terms), cached for the life of this mapper.
    private function getClientDefaults(): array {
        if ($this->clientDefaults === null) {
            $m = $this->mysqli;

            $currency = 'USD';
            $row = mysqli_fetch_assoc(mysqli_query($m, "SELECT company_currency FROM companies LIMIT 1"));
            if ($row && !empty($row['company_currency'])) {
                $currency = $row['company_currency'];
            }

            $net_terms = 30;
            $row2 = mysqli_fetch_assoc(mysqli_query($m, "SELECT config_default_net_terms FROM settings LIMIT 1"));
            if ($row2 && $row2['config_default_net_terms'] !== null) {
                $net_terms = intval($row2['config_default_net_terms']);
            }

            $this->clientDefaults = [$currency, $net_terms];
        }

        return $this->clientDefaults;
    }

    public function startSyncLog(): int {
        $m = $this->mysqli;
        mysqli_query($m,
            "INSERT INTO odoo_sync_log SET odoo_integration_id={$this->odooIntegrationId}, triggered_by={$this->triggeredBy}"
        );
        return intval(mysqli_insert_id($m));
    }

    public function finishSyncLog(int $logId, array $deptStats, array $empStats): void {
        $m = $this->mysqli;

        $allErrors = array_merge($deptStats['errors'] ?? [], $empStats['errors'] ?? []);
        $status = empty($allErrors) ? 'success' : 'failed';
        $errors_esc = mysqli_real_escape_string($m, implode('; ', $allErrors));

        mysqli_query($m,
            "UPDATE odoo_sync_log SET
             finished_at=NOW(), status='$status',
             departments_created={$deptStats['created']}, departments_updated={$deptStats['updated']},
             departments_matched={$deptStats['matched']}, departments_skipped={$deptStats['skipped']},
             employees_created={$empStats['created']}, employees_updated={$empStats['updated']},
             employees_matched={$empStats['matched']}, employees_skipped={$empStats['skipped']},
             errors='$errors_esc'
             WHERE id=$logId"
        );

        mysqli_query($m,
            "UPDATE odoo_integrations SET last_sync_at = NOW() WHERE odoo_integration_id = {$this->odooIntegrationId}"
        );
    }
}
