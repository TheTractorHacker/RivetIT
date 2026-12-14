<?php
declare(strict_types=1);

/**
 * Helpers that keep cron/cron.php running when one section or one row misbehaves (IT-DS-7, 11, 13, 31).
 * Pure functions where possible so they can be tested without a database.
 */

/** Frequency strings the recurring-ticket form offers, mapped to a DateTime relative offset. */
const CRON_RECURRING_INTERVALS = [
    'three days' => '3 days',
    'weekly'     => '1 week',
    'biweekly'   => '2 weeks',
    'monthly'    => '1 month',
    'quarterly'  => '3 months',
    'biannually' => '6 months',
    'annually'   => '12 months',
];

/**
 * Next run date (Y-m-d) for a recurring-ticket frequency, or null when the value is not one of the known frequencies.
 * The value is free text in the database, so it is trimmed and lower-cased here and nothing else is ever trusted.
 */
function cronRecurringNextRun(string $frequency, ?\DateTimeInterface $from = null): ?string
{
    $key = strtolower(trim($frequency));
    if (!isset(CRON_RECURRING_INTERVALS[$key])) {
        return null;
    }
    $base = $from instanceof \DateTimeImmutable ? $from : ($from !== null ? \DateTimeImmutable::createFromInterface($from) : new \DateTimeImmutable());

    return $base->modify('+' . CRON_RECURRING_INTERVALS[$key])->format('Y-m-d');
}

/** Record that one cron section (or one row inside it) failed; never throws, so the caller carries on with the next section. */
function cronSectionFailed(string $section, \Throwable $e): void
{
    $msg = "Cron section '$section' failed: " . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    try {
        if (function_exists('logApp')) {
            logApp('Cron', 'error', $msg);
        }
    } catch (\Throwable) {
        // logging must never be what stops the cron
    }
    error_log($msg);
}

/**
 * Keep only the newest job per (Username, DeviceID) from a Comet get-jobs-recent list. Processing every job of the last 24 h
 * one after another opens and closes a ticket for a device whose failed job is followed by a successful one (IT-DS-31).
 *
 * @param array<int,mixed> $jobs
 * @return array<int,array<string,mixed>>
 */
function cronNewestJobPerDevice(array $jobs): array
{
    $best = [];
    foreach ($jobs as $job) {
        if (!is_array($job)) {
            continue;
        }
        $key = (string) ($job['Username'] ?? '') . "\0" . (string) ($job['DeviceID'] ?? '');
        $t = (int) ($job['StartTime'] ?? 0);
        if (!isset($best[$key]) || $t >= (int) ($best[$key]['StartTime'] ?? 0)) {
            $best[$key] = $job;
        }
    }

    return array_values($best);
}

/** automationExecuteAction() that cannot take the cron down: a failing action is logged and skipped (IT-DS-11). */
function cronSafeAutomationAction($mysqli, array $action, array &$context, array $rule): ?string
{
    try {
        return automationExecuteAction($mysqli, $action, $context, $rule);
    } catch (\Throwable $e) {
        cronSectionFailed('automation rule ' . (int) ($rule['rule_id'] ?? 0), $e);

        return null;
    }
}

/**
 * Is this schedule owner limited to some departments (a non-admin with user_client_permissions rows)? The headline-summary email is rendered
 * with no owner context in cron, so every report helper would see all departments; such an owner must not receive it (IT-DS-129).
 */
function cronScheduleOwnerIsDepartmentRestricted($mysqli, int $ownerUserId): bool
{
    if ($ownerUserId <= 0) {
        return false;
    }
    $res = mysqli_query($mysqli, "SELECT IFNULL(r.role_is_admin, 0) AS is_admin, (SELECT COUNT(*) FROM user_client_permissions p WHERE p.user_id = u.user_id) AS n FROM users u LEFT JOIN user_roles r ON r.role_id = u.user_role_id WHERE u.user_id = $ownerUserId LIMIT 1");
    $row = $res ? mysqli_fetch_assoc($res) : null;

    return $row !== null && (int) $row['is_admin'] !== 1 && (int) $row['n'] > 0;
}
