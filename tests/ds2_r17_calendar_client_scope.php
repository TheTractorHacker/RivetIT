<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-twin-R17: the calendar event add/edit department pickers list only departments the user may access (a restricted tech must not
 * see other departments' names and primary-contact e-mail addresses); the calendar feed is scoped; the handlers enforce on save. Static. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
foreach (['agent/modals/calendar/calendar_event_add.php', 'agent/modals/calendar/calendar_event_edit.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    preg_match_all('/mysqli_query\(\$mysqli, "SELECT \* FROM clients[^"]*"\)/', $s, $m);
    $ok($m[0] !== [] && count(array_filter($m[0], fn ($q) => !str_contains($q, '$access_permission_query'))) === 0, "$f: every clients query carries \$access_permission_query");
}
$cal = (string) file_get_contents("$root/agent/calendar.php");
$ok(str_contains($cal, "clientAccessScopeSql('event_client_id')") && str_contains($cal, "SELECT * FROM clients WHERE 1 = 1 \$access_permission_query"), 'calendar feeds (events, "Departments added") are department-scoped');
$ev = (string) file_get_contents("$root/agent/post/event.php");
$ok(substr_count($ev, 'enforceClientAccess(') >= 3, 'add/edit/delete event handlers enforce department access server-side');
exit($fails === 0 ? 0 : 1);
