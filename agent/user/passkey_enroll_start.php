<?php
// Returns WebAuthn PublicKeyCredentialCreationOptions as JSON
// Must be called while authenticated

ob_start();
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_init.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/webauthn.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_policy.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/security_sessions.php';
ob_end_clean();

header('Content-Type: application/json');

// IT-DS-23: idle timeout, absolute lifetime and revocation apply here like on every other agent request
if (!empty($_SESSION['logged'])) {
    secSessionEnforce($mysqli);
}

// Auth check — return JSON instead of redirect for AJAX
if (empty($_SESSION['logged']) || empty($_SESSION['user_id'])) {
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

// Load minimal user context
$session_user_id = intval($_SESSION['user_id']);
$userRow = mysqli_fetch_assoc(mysqli_query($mysqli,
    "SELECT user_name, user_email FROM users WHERE user_id = $session_user_id AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1"
));
if (!$userRow) {
    echo json_encode(['error' => 'Account not found']);
    exit;
}
$session_name  = $userRow['user_name'];
$session_email = $userRow['user_email'];

// IT-DS-23: a new passkey is a permanent sign-in credential, so it needs a POST with the CSRF token and the account password
// (accounts that sign in through an identity provider have no local password to confirm).
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}
if (!hash_equals((string) ($_SESSION['csrf_token'] ?? ''), (string) ($_POST['csrf_token'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid CSRF token']);
    exit;
}
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/reauth_throttle.php';
$pkAuth = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password, user_auth_method FROM users WHERE user_id = $session_user_id LIMIT 1"));
if ((string) ($pkAuth['user_password'] ?? '') !== '' && strtolower((string) ($pkAuth['user_auth_method'] ?? 'local')) === 'local') {
    if (reauthCheckPassword($mysqli, $session_user_id, (string) $pkAuth['user_password'], (string) ($_POST['current_password'] ?? ''), 'passkey enrolment') !== 'ok') {
        http_response_code(401);
        echo json_encode(['error' => 'Current password is incorrect']);
        exit;
    }
} elseif (!passkeyEnrolFreshSignIn($_SESSION)) {
    // IR27: identity-provider accounts (and accounts without a local password) have no password to confirm: require a recent sign-in instead.
    http_response_code(401);
    echo json_encode(['error' => 'To add a passkey, sign out and sign in again with your company account, then add the passkey within 10 minutes.']);
    exit;
}

$challenge = random_bytes(32);
$_SESSION['passkey_register_challenge'] = wa_b64u_encode($challenge);

$rpId   = wa_rp_id();
$origin = wa_origin();

// Gather already-registered credential IDs to exclude (prevent duplicate registration)
$excludeCredentials = [];
$sql_exc = mysqli_query($mysqli, "SELECT passkey_credential_id FROM user_passkeys WHERE passkey_user_id = $session_user_id");
while ($exc = mysqli_fetch_assoc($sql_exc)) {
    $excludeCredentials[] = [
        'type' => 'public-key',
        'id'   => $exc['passkey_credential_id'],
    ];
}

echo json_encode([
    'rp'    => ['id' => $rpId, 'name' => APP_NAME],   // name is display-only; never change rp.id (existing passkeys are bound to it)
    'user'  => [
        'id'          => wa_b64u_encode(pack('N', $session_user_id)),
        'name'        => $session_email,
        'displayName' => $session_name,
    ],
    'challenge'              => wa_b64u_encode($challenge),
    'pubKeyCredParams'       => [
        ['type' => 'public-key', 'alg' => -7],   // ES256
        ['type' => 'public-key', 'alg' => -257],  // RS256
    ],
    'timeout'                => 60000,
    'excludeCredentials'     => $excludeCredentials,
    'authenticatorSelection' => [
        'residentKey'        => 'required',
        'userVerification'   => 'preferred',
    ],
    'attestation'            => 'none',
]);
