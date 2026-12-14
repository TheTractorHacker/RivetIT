<?php
// IR5/IR11/IR12/IR34: runs the REAL portal SSE core (client/includes/sse_portal_stream.php) against a scratch redis-server,
// publishes with the REAL publishTicketEvent(), and checks channel, slot cap and the customer allowlist.
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children

$root = dirname(__DIR__);
$port = (int) (getenv('T_PORT') ?: rivetitTestFreePort(6400, 6900));
if (rivetitTestIsLiveRedis('127.0.0.1', (string) $port)) { fwrite(STDERR, "Refusing: T_PORT=$port is the live Redis (127.0.0.1:6380)\n"); exit(2); }   // RR4-10
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail) { echo ($c ? "ok   " : "FAIL ") . $m . "\n"; if (!$c) { $fail++; } };

if (($argv[1] ?? '') === 'child') {
    putenv("RIVETIT_REDIS_HOST=127.0.0.1"); putenv("RIVETIT_REDIS_PORT=$port");
    $GLOBALS['database'] = 'scratch'; $GLOBALS['session_contact_id'] = 7; $ticket_id = 5;
    require $root . '/includes/redis_functions.php';
    require $root . '/client/includes/sse_portal_stream.php';
    exit;
}
if (($argv[1] ?? '') === 'childport') { $port = (int) $argv[2]; $argv[1] = 'child'; }

$srv = proc_open(['redis-server', '--port', (string) $port, '--save', '', '--appendonly', 'no', '--bind', '127.0.0.1'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $p0);
register_shutdown_function(function () use ($srv) { proc_terminate($srv); });
require $root . '/vendor/autoload.php';
$r = null;
for ($i = 0; $i < 50; $i++) { try { $r = new Predis\Client(['host' => '127.0.0.1', 'port' => $port]); $r->ping(); break; } catch (Throwable $e) { $r = null; usleep(100000); } }
if (!$r) { echo "BLOCKED: no redis\n"; exit(2); }

putenv("RIVETIT_REDIS_HOST=127.0.0.1"); putenv("RIVETIT_REDIS_PORT=$port");
$GLOBALS['database'] = 'scratch';
require $root . '/includes/redis_functions.php';
$chan = redisChannel('ticket.5');
$slotKey = 'rivet:' . redisChannelNamespace() . ':sse-slots:c7';

function spawn(string $root, int $port) {
    $env = $_ENV + ['PATH' => getenv('PATH')];
    $pr = proc_open([PHP_BINARY, __FILE__, 'child'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $env + ['T_PORT' => (string) $port]);
    stream_set_blocking($pipes[1], false);
    return [$pr, $pipes];
}
// the child needs the same port: pass through argv-less env
putenv("T_PORT=$port");

// ---- scenario 1: normal subscriber
[$pr, $pipes] = spawn($root, $port);
$sub = 0; for ($i = 0; $i < 50 && !$sub; $i++) { usleep(100000); $sub = (int) ($r->pubsub('numsub', $chan)[$chan] ?? 0); }
$ok($sub === 1, 'IR5: the portal stream subscribes to redisChannel("ticket.N")');
$ok((int) ($r->pubsub('numsub', 'ticket.5')['ticket.5'] ?? 0) === 0, 'IR5: nothing subscribes to the bare ticket.N channel');
$ok((int) $r->get($slotKey) === 1, 'IR12: the portal stream took an SSE slot for the portal contact');

publishTicketEvent(5, 'reply', ['reply_id' => 1, 'reply_type' => 'Labor', 'by' => 'Alice Agent', 'by_type' => 'agent']);
publishTicketEvent(5, 'reply', ['reply_type' => 'System', 'by' => 'Outlook Sync', 'by_type' => 'system']);
publishTicketEvent(5, 'reply', ['reply_id' => 2, 'reply_type' => 'Internal', 'by' => 'Alice Agent', 'by_type' => 'agent']);
publishTicketEvent(5, 'reply', ['reply_id' => 3, 'reply_type' => 'Public', 'by' => 'Bob Agent', 'by_type' => 'agent']);
publishTicketEvent(5, 'status', ['status_id' => 3, 'status_name' => 'Open', 'by' => 'Bob Agent']);
usleep(600000);
$out = stream_get_contents($pipes[1]);
proc_terminate($pr);
$ok(strpos($out, '"reply_id":3') !== false, 'IR5: a Public reply published by the real publisher reaches the portal stream');
$ok(strpos($out, '"status_name":"Open"') !== false, 'a status event reaches the portal stream');
$ok(strpos($out, 'Labor') === false && strpos($out, 'Alice Agent') === false, 'IR34: a Labor event (agent name, reply id) does not reach the customer');
$ok(strpos($out, 'Outlook Sync') === false, 'IR34: a System event does not reach the customer');
$ok(strpos($out, '"reply_id":2') === false, 'IR34: an Internal event does not reach the customer');

// ---- scenario 2: cap
$r->set($slotKey, 6);
[$pr, $pipes] = spawn($root, $port);
usleep(1500000);
$st = proc_get_status($pr);
$ok(!$st['running'], 'IR12: with the slot cap exhausted the portal stream exits (429) instead of pinning a worker');
$ok((int) ($r->pubsub('numsub', $chan)[$chan] ?? 0) === 0, 'IR12: and never subscribes');
if ($st['running']) { proc_terminate($pr); }

// ---- allowlist unit checks
require_once $root . '/client/includes/portal_sse_filter.php';
$v = fn($a) => portalSseEventIsVisible(json_encode($a));
$ok($v(['type' => 'reply', 'reply_type' => 'Client']) && $v(['type' => 'reply', 'reply_type' => 'reply']) && $v(['type' => 'chat']), 'IR34: Public/Client/API-reply replies and chat are allowed');
$ok(!$v(['type' => 'reply']) && !$v(['type' => 'reply', 'reply_type' => 'Labor']) && !$v(['type' => 'weird']) && !$v([]), 'IR34: missing/unknown reply types and unknown event types are denied');

echo $fail ? "FAILED $fail\n" : "ALL OK\n";
exit($fail ? 1 : 0);
