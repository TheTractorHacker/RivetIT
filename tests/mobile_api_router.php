<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: refuse the live Redis; unreachable port when none was given
// Router for `php -S` in tests/mobile_api.php: sends /api/v1/* through the same front controller nginx uses.
$mobile_api_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($mobile_api_uri, '/api/v1/') === 0) {
    require __DIR__ . '/../api/v1/index.php';
    return true;
}
return false;
