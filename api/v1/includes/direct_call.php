<?php
// An endpoint file opened by its own path (/api/v1/<name>.php) has not been routed or authenticated: say so instead of answering an empty 200.
http_response_code(404);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['error' => 'Call endpoints without the .php ending, for example /api/v1/tickets.']);
exit;
