<?php
// IT-DS-102: a JSON endpoint - the page shell of inc_all_user.php used to be printed ahead of the JSON, so r.json() threw
// although the token had been deleted. Same buffered bootstrap as agent/credential_reveal.php.
ob_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
ob_end_clean();

header('Content-Type: application/json');
header('Cache-Control: no-store, private');
$body     = json_decode(file_get_contents('php://input'), true) ?? [];
$token_id = intval($body['token_id'] ?? 0);
$csrf     = $body['csrf_token'] ?? '';

if (!is_string($csrf) || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $csrf)) {
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF']);
    exit;
}

$result = mysqli_query($mysqli,
    "DELETE FROM api_tokens WHERE token_id = $token_id AND token_user_id = $session_user_id"
);

$revoked = mysqli_affected_rows($mysqli) > 0;
if ($revoked) {
    try {
        \ITFlow\Audit\AuditService::record('api_token.revoke', intval($session_user_id) ?: null, 'api_token', $token_id, 'revoke', 'Revoked one of their own API tokens', ['token_id' => $token_id]);
    } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) {
        // auditing never breaks the action
    }
}

echo json_encode(['ok' => $revoked]);
