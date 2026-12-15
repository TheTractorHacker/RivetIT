<?php

/*
 * Personal to-do list (RivetCore\Todo, Core 1.0.0-rc.83, migration 0063): one private list per technician.
 * The owner is ALWAYS the signed-in session user (never a request value). RivetIT has no switch for it (like the other Core modules it is on); it shows only for
 * a full technician or administrator account with Tickets access, never for a module-only login, and only once the package and its table are installed.
 */

function rivetTodoAvailable(\mysqli $mysqli): bool
{
    require_once __DIR__ . '/event_bus.php';   // rivetTableExists()

    return class_exists(\RivetCore\Todo\TodoService::class) && rivetTableExists($mysqli, 'todo_items');
}

/** True for a technician or administrator (module Tickets >= 1) who is not a limited (module-only) login. */
function rivetTodoCanUse(): bool
{
    return !(function_exists('itflow_is_limited_user') && itflow_is_limited_user()) && lookupUserPermission('module_support') >= 1;
}

/** The service for the signed-in user, or null when the package or table is missing or the user may not use it. */
function rivetTodoService(\mysqli $mysqli): ?\RivetCore\Todo\TodoService
{
    if (!rivetTodoCanUse() || !rivetTodoAvailable($mysqli)) {
        return null;
    }
    $tz = 'UTC';
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_timezone FROM settings WHERE company_id = 1"));
    if (!empty($row['config_timezone']) && in_array((string) $row['config_timezone'], timezone_identifiers_list(), true)) {
        $tz = (string) $row['config_timezone'];
    }

    return new \RivetCore\Todo\TodoService(
        new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($mysqli),
        new \RivetCore\Support\SystemClock(),
        new \DateTimeZone($tz)
    );
}

/** Overdue count for the menu badge (0 when unavailable). One small query; never throws. */
function rivetTodoOverdueCount(\mysqli $mysqli, int $userId): int
{
    static $n = null;
    if ($n !== null) {
        return $n;
    }
    $n = 0;
    try {
        if ($svc = rivetTodoService($mysqli)) {
            $n = $svc->overdueCount($userId);
        }
    } catch (\Throwable) {
        $n = 0;
    }

    return $n;
}
