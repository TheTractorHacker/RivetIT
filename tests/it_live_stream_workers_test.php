<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Live streams and PHP processes. php tests/it_live_stream_workers_test.php
$root = dirname(__DIR__);
spl_autoload_register(function ($c) use ($root) { if (str_starts_with($c, 'ITFlow\\')) { $f = $root . '/src/' . str_replace('\\', '/', substr($c, 7)) . '.php'; if (is_file($f)) require $f; } });
$fail = 0;
$ok = function (bool $c, string $l) use (&$fail) { echo ($c ? '  ok   ' : '  FAIL ') . "$l\n"; $fail += $c ? 0 : 1; };
$src = static fn (string $p): string => (string) file_get_contents("$root/$p");
$ok(\ITFlow\Ops\ServerStatus::phpPoolCheck(null) === null && \ITFlow\Ops\ServerStatus::phpPoolCheck(['max-children-reached' => 0])['status'] === 'ok'
    && \ITFlow\Ops\ServerStatus::phpPoolCheck(['max-children-reached' => 3])['status'] === 'warn', 'the Server page warns once the pool has run out');
$js = $src('js/live_ticket.js');
$ok(str_contains($js, 'document.hidden') && str_contains($js, "'&poll=1'") && str_contains($js, 'EventSource.CLOSED'), 'hidden tabs stop, a refused stream falls back to polling');
$ok(str_contains($src('includes/redis_channels.php'), 'int $limit = 4,'), 'four streams per person');
foreach (['agent/sse_ticket_stream.php' => 'false', 'client/sse_ticket_stream.php' => 'true'] as $f => $portal) {
    $s = $src($f);
    $ok(strpos($s, "isset(\$_GET['poll'])") > strpos($s, 'http_response_code(404)') && str_contains($s, "rivetTicketLiveState(\$mysqli, \$ticket_id, $portal)"), "$f polls only after the access check");
}
$ok(str_contains($src('includes/ticket_live_state.php'), "ticket_reply_type <> 'Internal'"), 'a customer never learns about internal notes');
$t = $src('agent/post/ticket.php');
$ok(str_contains($t, '$vendor_id !== $current_vendor_id && ticketReferenceOutsideClient($client_id, 0, 0, 0, $vendor_id)'), 'the ticket keeps its vendor on save, any other choice is still checked');
exit($fail ? 1 : 0);
