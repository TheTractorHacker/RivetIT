<?php

namespace ITFlow\Reports;

/**
 * Per-user department (client) restriction for reports.
 *
 * Users can be limited to a set of departments through user_client_permissions; includes/load_user_session.php
 * turns that into the global $client_access_string (comma list of ints) and $session_is_admin. Admins and users
 * with no restriction rows are unrestricted. Everything here returns SQL fragments that begin with " AND " (or
 * an empty string), so a caller appends them to an existing WHERE.
 *
 * Outside a web session (cron, CLI) neither global exists and nothing is restricted, so scheduled summaries
 * keep their company-wide figures.
 */
final class ReportScope
{
    /**
     * The departments a person is limited to. null = no limit: an administrator, or an empty string. Otherwise the positive ids, which may
     * be none at all: load_user_session.php stores "-1" for someone whose permission rows name no real department, and that person is
     * restricted to nothing, not unrestricted.
     */
    public static function ids(?string $accessString, bool $isAdmin): ?array
    {
        if ($isAdmin || $accessString === null || trim($accessString) === '') {
            return null;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $accessString)), static fn ($v) => $v > 0)));
        return $ids;
    }

    /** Scope of the current web session, or null. */
    public static function sessionIds(): ?array
    {
        return self::ids(
            isset($GLOBALS['client_access_string']) ? (string) $GLOBALS['client_access_string'] : null,
            !empty($GLOBALS['session_is_admin'])
        );
    }

    public static function isRestricted(): bool
    {
        return self::sessionIds() !== null;
    }

    /** " AND col IN (1,2)" for the session, or ''. */
    public static function clause(string $column): string
    {
        $sql = substr($column, -16) === 'ticket_client_id' ? self::ticketClauseFor(self::sessionIds(), $column) : self::clauseFor(self::sessionIds(), $column);
        // The universal report filters (ReportFilters) ride on the same call: any ticket query that already applies the department
        // scope also applies the filters the current report declared, and nothing else ever has an active filter.
        if (substr($column, -16) === 'ticket_client_id') {
            $sql .= ReportFilters::ticketClause($column);
        } elseif (substr($column, -15) === 'asset_client_id') {
            $sql .= ReportFilters::assetClause($column);
        }
        return $sql;
    }

    public static function clauseFor(?array $ids, string $column): string
    {
        if ($ids === null) {
            return '';
        }
        // Column names are code constants; refuse anything that is not a plain (aliased) identifier.
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $column)) {
            return ' AND 1 = 0';
        }
        if ($ids === []) {
            return ' AND 1 = 0';
        }
        return " AND $column IN (" . implode(',', array_map('intval', $ids)) . ')';
    }

    /**
     * Tickets a restricted person may see: their departments plus tickets without a department (0), the same rule as the Tickets list
     * and the ticket page (IN (0, <their departments>)). Other records keep clauseFor().
     */
    public static function ticketClauseFor(?array $ids, string $column): string
    {
        return $ids === null ? '' : self::clauseFor(array_merge([0], $ids), $column);
    }

    /** Is this client visible to the session? */
    public static function allowsClient(int $clientId): bool
    {
        $ids = self::sessionIds();
        return $ids === null || in_array($clientId, $ids, true);
    }

    /**
     * Company-wide figures (expenses, revenues, budgets, tax) cannot be sliced by department, so a
     * department-restricted user is refused them rather than shown totals that include other departments.
     */
    public static function denyIfRestricted(): void
    {
        if (self::isRestricted()) {
            if (function_exists('itflow_render_denied')) {
                itflow_render_denied();
            }
            http_response_code(403);
            exit('This report covers every department and is not available to department-restricted users.');
        }
    }
}
