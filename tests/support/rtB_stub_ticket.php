<?php
// IT-RT batch B test stub: side-effect helpers the ticket handlers call.
function customAction($t, $e) { return null; }
require_once dirname(__DIR__, 2) . '/includes/access_guard.php';   // IT-RT8: ticketMoveOutOfProjectBlocked() (functions.php loads it in production)
