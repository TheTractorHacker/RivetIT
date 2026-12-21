<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * POST /api/v1/service_catalog with a request_id creates one ticket however often it is sent. Needs a scratch database and a server of this checkout on it:
 *   RIVETIT_TEST_URL=http://127.0.0.1:PORT RIVETIT_TEST_DB_NAME=scr_... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/it_api_catalog_request_id_test.php
 */
$url = rtrim((string) getenv('RIVETIT_TEST_URL'), '/');
$name = (string) getenv('RIVETIT_TEST_DB_NAME');
if ($url === '') { echo "skip: set RIVETIT_TEST_URL and a scratch database\n"; exit(0); }
if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
$db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
$pass = 0; $fail = 0;
$ok = function (bool $c, string $l) use (&$pass, &$fail) { if ($c) { $pass++; echo "  ok   $l\n"; } else { $fail++; echo "  FAIL $l\n"; } };
$one = static fn (string $sql): string => (string) (mysqli_fetch_row(mysqli_query($db, $sql))[0] ?? '');
$uid = (int) $one('SELECT u.user_id FROM users u JOIN user_roles r ON r.role_id = u.user_role_id WHERE r.role_is_admin = 1 AND u.user_status = 1 AND u.user_type = 1 AND u.user_archived_at IS NULL ORDER BY u.user_id LIMIT 1');
$token = bin2hex(random_bytes(24));
mysqli_query($db, "INSERT INTO api_tokens SET token_user_id = $uid, token_hash = '" . hash('sha256', $token) . "', token_created_at = NOW(), token_last_used_at = NOW()");
mysqli_query($db, "INSERT INTO service_catalog_items SET name = 'Retry test item', is_active = 1");
$item = (int) mysqli_insert_id($db);
$post = static function (array $body) use ($url, $token): array {
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'timeout' => 60, 'content' => json_encode($body),
        'header' => "Authorization: Bearer $token\r\nContent-Type: application/json\r\nX-Forwarded-Proto: https\r\n"]]);
    $raw = (string) file_get_contents($url . '/api/v1/service_catalog', false, $ctx);
    preg_match('/ (\d{3}) /', (string) ($http_response_header[0] ?? ''), $m);
    return [(int) ($m[1] ?? 0), (array) json_decode($raw, true)];
};
$count = static fn (): int => (int) $one("SELECT COUNT(*) FROM tickets WHERE ticket_catalog_item_id = $item");
$key = 'retry-' . bin2hex(random_bytes(8));
[$c1, $a] = $post(['catalog_item_id' => $item, 'answers' => (object) [], 'request_id' => $key]);
[$c2, $b] = $post(['catalog_item_id' => $item, 'answers' => (object) [], 'request_id' => $key]);
$ok($c1 === 201 && $c2 === 201 && ($a['ticket_id'] ?? 0) === ($b['ticket_id'] ?? -1) && $count() === 1, "the same request_id returns the first ticket (HTTP $c1, $c2)");
[$c3] = $post(['catalog_item_id' => $item, 'answers' => (object) [], 'client_id' => 999999, 'request_id' => $key]);
$ok($c3 === 422 && $count() === 1, "the same request_id for a different request is refused (HTTP $c3)");
[$c4] = $post(['catalog_item_id' => $item, 'answers' => (object) [], 'request_id' => 'x']);
$ok($c4 === 422, "a malformed request_id is refused (HTTP $c4)");
[$c5] = $post(['catalog_item_id' => $item, 'answers' => (object) []]);
$ok($c5 === 201 && $count() === 2, "without a request_id each submit creates a ticket, as before (HTTP $c5)");
mysqli_query($db, "DELETE FROM api_tokens WHERE token_hash = '" . hash('sha256', $token) . "'");
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
