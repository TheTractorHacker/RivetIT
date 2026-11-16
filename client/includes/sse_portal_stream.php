<?php

/*
 * RivetIT - SSE core for live ticket updates, CLIENT PORTAL copy.
 *
 * Same loop as includes/sse_ticket_stream.php, with one difference: events about internal notes are never forwarded to a customer
 * (IT-DS-127). Included by client/sse_ticket_stream.php after it has validated $ticket_id and the caller's access to it.
 */
declare(strict_types=1);

require_once __DIR__ . '/portal_sse_filter.php';
require_once __DIR__ . '/../../includes/redis_channels.php';

header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

while (ob_get_level() > 0) {
    ob_end_flush();
}

$redis = getRedisClient();

if (!$redis) {
    echo "event: error\ndata: {\"message\":\"Live updates unavailable\"}\n\n";
    flush();
    exit;
}

// IT-DS-144 (IR12): the same per-principal slot cap the agent stream has (ssePrincipal() resolves to the portal contact).
sseGuardOrExit($redis);

// IT-DS-139 (IR5/IR11): subscribe to the namespaced channel the publishers write to.
$channel = redisChannel("ticket.$ticket_id");

$pubsub = $redis->pubSubLoop();
$pubsub->subscribe($channel);

try {
    // Consume the subscribe confirmation before entering the wait loop
    $pubsub->current();
} catch (\Throwable $e) {
    exit;
}

$socket = getRedisStreamSocket($redis);

if (!$socket) {
    exit;
}

$max_runtime = 45;
$heartbeat_interval = 15;
$start_time = time();

while (time() - $start_time < $max_runtime) {
    if (connection_aborted()) {
        break;
    }

    $read = [$socket];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, $heartbeat_interval, 0);

    if ($ready === false) {
        break;
    }

    if ($ready > 0) {
        try {
            $message = $pubsub->current();
        } catch (\Throwable $e) {
            break;
        }

        if ($message->kind === 'message' && portalSseEventIsVisible((string) $message->payload)) {
            echo "data: {$message->payload}\n\n";
        }
    } else {
        // Heartbeat comment to keep the connection alive through proxies
        echo ": heartbeat\n\n";
    }

    flush();
}

try {
    $pubsub->unsubscribe();
} catch (\Throwable $e) {
    // Connection may already be gone
}
