<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-12 (IT-DS-7): an unknown recurring-ticket frequency (add/edit input or a legacy row) never reaches the ticket INSERT / fatals cron.php. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/cron_guard.php';
foreach (['daily', 'fortnightly', '', 'Weekly; DROP', "monthly\0"] as $bad) {
    $exp = in_array(strtolower(trim($bad)), ['weekly', 'monthly'], true);
    dsF_ok(($exp ? cronRecurringNextRun($bad) !== null : cronRecurringNextRun($bad) === null), "cronRecurringNextRun(" . json_encode($bad) . ") " . ($exp ? 'is a known literal' : 'is refused with null'));
}
foreach (['three days', 'Weekly', ' BIWEEKLY ', 'monthly', 'quarterly', 'biannually', 'annually'] as $ok) { dsF_ok(cronRecurringNextRun($ok, new DateTimeImmutable('2026-01-31')) !== null, "known frequency '$ok' still resolves"); }
$cron = (string) file_get_contents($root . '/cron/cron.php');
$a = strpos($cron, 'cronRecurringNextRun($frequency)'); $b = strpos($cron, "INSERT INTO tickets SET ticket_prefix = '\$config_ticket_prefix', ticket_number = \$ticket_number, ticket_source = 'Recurring'");
dsF_ok($a !== false && $b !== false && $a < $b && preg_match('/cronRecurringNextRun\(\$frequency\);\s*if \(\$next_run === null\) \{.*?continue;/s', $cron) === 1, 'cron resolves the next run BEFORE creating the ticket and skips (logs) an unknown value');
dsF_ok(preg_match('/\$frequency = recurringTicketFrequencyCanonical\(/', (string) file_get_contents($root . '/agent/post/recurring_ticket_model.php')) === 1, 'add and edit canonicalise the frequency against the whitelist');
dsF_done();
