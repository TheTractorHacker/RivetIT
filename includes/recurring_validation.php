<?php
declare(strict_types=1);

/*
 * IT-DS-7 (write side): recurring_tickets.recurring_ticket_frequency and the run dates came straight from the form. cron.php only
 * understands the frequencies below; any other value (or a malformed date) stopped the recurring-ticket step on every run.
 */

if (!function_exists('recurringTicketFrequencyCanonical')) {
    /** The canonical stored spelling of a frequency (matched case-insensitively), or null when it is not one cron understands. */
    function recurringTicketFrequencyCanonical(mixed $value): ?string
    {
        $v = strtolower(trim((string) $value));
        foreach (['Three Days', 'Weekly', 'Biweekly', 'Monthly', 'Quarterly', 'Biannually', 'Annually'] as $f) {
            if (strtolower($f) === $v) {
                return $f;
            }
        }

        return null;
    }

    /** A real calendar date in Y-m-d, or null. */
    function recurringTicketDateValid(mixed $value): ?string
    {
        $v = trim((string) $value);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            return null;
        }

        return $v;
    }
}
