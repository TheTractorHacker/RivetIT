<?php
require_once dirname(__DIR__) . '/support/test_bootstrap.php';
// IT-RT17 test stub for the ticket CLOSE handlers of agent/post/ticket.php (close_ticket, resolve_ticket, quick_status_ticket, edit_ticket_status, bulk_resolve_tickets): the department-move
// stub plus the real status helpers (includes/ticket_outtake_gate.php) and no-op SLA / mail side effects. The actor is level 3 (these handlers only need level 2).
require_once __DIR__ . '/rt9_stub_ticket.php';
require_once dirname(__DIR__, 2) . '/includes/ticket_outtake_gate.php';
foreach (['slaStampResponseIfMissing', 'slaSyncPause', 'ticketStatusIsClosedName_noop'] as $f) { if (!function_exists($f)) { eval("function $f(...\$a) { return null; }"); } }
if (!function_exists('ticketNotifyHooks')) { function ticketNotifyHooks(...$a) {} }
if (!function_exists('timeWorkedNormalize')) { function timeWorkedNormalize($t) { return '00:00:00'; } }
