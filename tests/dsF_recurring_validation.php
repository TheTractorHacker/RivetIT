<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-7 write side: a crafted recurring-ticket frequency or date is refused on add and edit. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/recurring_validation.php';
foreach (['Weekly', 'weekly', ' MONTHLY ', 'Three Days', 'three days', 'Biweekly', 'Quarterly', 'Biannually', 'Annually'] as $ok) { dsF_ok(recurringTicketFrequencyCanonical($ok) !== null, "accepts '$ok'"); }
dsF_ok(recurringTicketFrequencyCanonical('Weekly') === 'Weekly' && recurringTicketFrequencyCanonical('three days') === 'Three Days', 'stored in the canonical spelling the edit form selects');
foreach (['', 'daily', 'every second', "Weekly'; DROP", 'Hourly', '0', 'Monthlyy'] as $bad) { dsF_ok(recurringTicketFrequencyCanonical($bad) === null, 'refuses ' . json_encode($bad)); }
dsF_ok(recurringTicketDateValid('2026-11-30') === '2026-11-30' && recurringTicketDateValid('2026-02-30') === null && recurringTicketDateValid('garbage') === null && recurringTicketDateValid('') === null && recurringTicketDateValid('2026-1-1') === null, 'date validation');
$m = (string) file_get_contents($root . '/agent/post/recurring_ticket_model.php');
$h = (string) file_get_contents($root . '/agent/post/recurring_ticket.php');
dsF_ok(str_contains($m, 'recurringTicketFrequencyCanonical(') && !str_contains($m, "sanitizeInput(\$_POST['frequency'])"), 'model (shared by add and edit) validates the frequency');
dsF_ok(substr_count($h, 'recurringTicketDateValid(') === 4, 'add and edit validate their dates (and both force-create paths, bulk and single, refuse unreadable legacy rows)');
dsF_done();
