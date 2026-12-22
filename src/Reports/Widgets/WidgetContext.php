<?php

namespace ITFlow\Reports\Widgets;

use ITFlow\Reports\ReportScope;

/**
 * Who a widget is being computed for: the user, their department restriction (null = all departments) and a
 * permission probe. Built from the session in the page, built by hand in tests.
 */
final class WidgetContext
{
    /** @var callable(string, int=): bool */
    private $can;

    public function __construct(
        public int $userId,
        ?array $scope,
        callable $can,
        public bool $csatEnabled = true,
        public bool $excludeProjects = false,
        public int $csatLowThreshold = 2,
        ?int $year = null,
        public bool $avgResolutionEnabled = true
    ) {
        $this->can = $can;
        $this->scope = $scope;
        $this->year = $year ?? (int) date('Y');
    }

    public ?array $scope;
    public int $year;

    public function can(string $module, int $level = 1): bool
    {
        return (bool) ($this->can)($module, $level);
    }

    /** " AND col IN (...)" for this context's departments, or ''. */
    public function scope(string $column): string
    {
        // Ticket widgets follow the Tickets list, which includes tickets without a department.
        return substr($column, -16) === 'ticket_client_id' ? ReportScope::ticketClauseFor($this->scope, $column) : ReportScope::clauseFor($this->scope, $column);
    }
}
