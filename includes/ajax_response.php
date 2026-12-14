<?php

declare(strict_types=1);

/*
 * IT-DS-19: agent/ajax.php is a list of independent `if (isset($_GET[...]))` blocks and several JSON blocks do not exit,
 * so one request can run more than one handler. A later HTML-fragment handler used to call header('Content-Type: text/html')
 * and so re-typed JSON that an earlier handler had already printed (which can carry stored markup) as an HTML page.
 *
 * ajaxHtmlResponseHeader() is what an HTML-fragment handler must call instead of header(). It only switches the type to
 * text/html while nothing has been written yet; if an earlier handler already produced output, the request is refused
 * with a JSON error and the process ends, so the Content-Type cannot change once output has started.
 */

/**
 * Bytes of response body produced so far in the current output buffers (0 when none).
 */
function ajaxBodyBytesSoFar(): int
{
    $bytes = 0;
    foreach (ob_get_status(true) as $level) {
        $bytes += (int) ($level['buffer_used'] ?? 0);
    }
    return $bytes;
}

/**
 * Switch an ajax.php response to text/html, only while no body has been produced yet.
 * Exits with a JSON 400 (and discards the earlier output) otherwise.
 */
function ajaxHtmlResponseHeader(): void
{
    if (ajaxBodyBytesSoFar() > 0 || headers_sent()) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode(['status' => 'error', 'message' => 'Handlers cannot be combined in one request']);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
}
