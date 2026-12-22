<?php
/*
 * PHP's built-in server gives each request a whole worker, so a live stream held for a minute makes other requests wait for it (measured: a submit took 68 seconds
 * with every worker on a stream, 0.3 seconds otherwise). There the stream ends quickly and the client reconnects; PHP-FPM keeps the long stream.
 */
function rivetSseSeconds(int $long, string $sapi = PHP_SAPI): int
{
    return $sapi === 'cli-server' ? 2 : $long;
}
