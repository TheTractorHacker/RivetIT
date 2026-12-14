<?php
/* Department Portal OpenID Connect sign-in (authorization code + PKCE). */

header('Cache-Control: no-store');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../includes/oidc_portal.php';

if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) !== 'https') {
        http_response_code(400);
        exit('HTTPS is required for single sign-on.');
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');   // IT-RT-IT-AUTH-9: never adopt a session id the browser made up
    session_set_cookie_params([
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_client_portal_enable,
    config_oidc_enabled, config_oidc_issuer, config_oidc_client_id, config_oidc_client_secret, config_oidc_link_by_email, config_oidc_require_verified_email,
    config_oidc_agent_enabled, config_login_key_required
    FROM settings WHERE company_id = 1 LIMIT 1")) ?: [];
$issuer = trim((string) ($settings['config_oidc_issuer'] ?? ''));
$clientId = trim((string) ($settings['config_oidc_client_id'] ?? ''));
$oidcReady = (int) ($settings['config_oidc_enabled'] ?? 0) === 1
    && $clientId !== '' && !empty($settings['config_oidc_client_secret']);
$portalEnabled = $oidcReady && (int) ($settings['config_client_portal_enable'] ?? 0) === 1;
// Agent SSO is off unless an admin turned it on, and is not offered while a login key hides the sign-in page.
$agentEnabled = $oidcReady && (int) ($settings['config_oidc_agent_enabled'] ?? 0) === 1
    && empty($settings['config_login_key_required']);
$linkByEmail = (int) ($settings['config_oidc_link_by_email'] ?? 0) === 1;
$requireVerified = (int) ($settings['config_oidc_require_verified_email'] ?? 1) === 1;
$callback = 'https://' . $config_base_url . '/client/login_oidc.php';

try {
    if (!$oidcReady) {
        throw new RuntimeException('disabled');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        throw new RuntimeException('invalid_request');
    }

    if (!isset($_GET['code']) && !isset($_GET['error']) && !isset($_GET['state'])) {
        // Which kind of account this sign-in is for is decided here, by the button used, and stored with the
        // transaction. Nothing in the callback request can change it.
        $audience = (($_GET['as'] ?? '') === 'agent') ? 'agent' : 'portal';
        if (($audience === 'agent' && !$agentEnabled) || ($audience === 'portal' && !$portalEnabled)) {
            throw new RuntimeException('disabled');
        }
        // IT-DS-179: an anonymous GET starts a transaction; cap how often one address may (the discovery document is cached too)
        require_once __DIR__ . '/../includes/redis_guards.php';
        $oidcInitLimit = rivetRateLimit('oidc:init:' . (string) getIP(), 20, 60, false, true);
        if (!$oidcInitLimit['allowed']) {
            http_response_code(429);
            header('Retry-After: ' . max(1, (int) $oidcInitLimit['retry_after']));
            throw new RuntimeException('rate_limited');
        }
        $document = portalOidcDiscovery($issuer);
        $state = portalOidcBase64Url(random_bytes(32));
        $nonce = portalOidcBase64Url(random_bytes(32));
        $verifier = portalOidcBase64Url(random_bytes(32));
        $_SESSION['portal_oidc_pending'] = [
            'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier,
            'created' => time(), 'issuer' => $issuer, 'audience' => $audience,
        ];
        $query = http_build_query([
            'response_type' => 'code', 'client_id' => $clientId,
            'redirect_uri' => $callback, 'scope' => $linkByEmail ? 'openid profile email' : 'openid profile',
            'state' => $state, 'nonce' => $nonce,
            'code_challenge' => portalOidcBase64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        header('Location: ' . $document['authorization_endpoint'] . '?' . $query);
        exit;
    }

    // Consume the browser transaction before any external network request.
    $pending = $_SESSION['portal_oidc_pending'] ?? null;
    unset($_SESSION['portal_oidc_pending']);
    $state = $_GET['state'] ?? null;
    $code = $_GET['code'] ?? null;
    if (!is_array($pending) || !is_string($state) || strlen($state) !== 43
        || !hash_equals((string) ($pending['state'] ?? ''), $state)
        || time() - (int) ($pending['created'] ?? 0) > 300
        || ($pending['issuer'] ?? null) !== $issuer) {
        throw new RuntimeException('browser_binding');
    }
    if (isset($_GET['error']) || !is_string($code) || strlen($code) < 8 || strlen($code) > 4096) {
        throw new RuntimeException('provider_denied');
    }
    $audience = (($pending['audience'] ?? 'portal') === 'agent') ? 'agent' : 'portal';
    if (($audience === 'agent' && !$agentEnabled) || ($audience === 'portal' && !$portalEnabled)) {
        throw new RuntimeException('disabled');
    }
    $document = portalOidcDiscovery($issuer);
    $secret = decryptSetting((string) $settings['config_oidc_client_secret']);
    if ($secret === '') {
        throw new RuntimeException('invalid_config');
    }
    $method = portalOidcTokenAuthMethod($document);
    $fields = [
        'grant_type' => 'authorization_code', 'code' => $code,
        'redirect_uri' => $callback, 'client_id' => $clientId,
        'code_verifier' => $pending['verifier'],
    ];
    if ($method === 'client_secret_post') {
        $fields['client_secret'] = $secret;
    }
    $token = portalOidcHttp($document['token_endpoint'], $fields, null,
        $method === 'client_secret_basic' ? [$clientId, $secret] : null);
    if (!is_string($token['id_token'] ?? null) || !is_string($token['access_token'] ?? null)
        || !is_string($token['token_type'] ?? null)
        || strcasecmp($token['token_type'], 'Bearer') !== 0) {
        throw new RuntimeException('invalid_token_response');
    }
    // IT-DS-179: signing keys come from the 10 minute cache; one refetch when the cached set does not verify this token (key rotation)
    $keys = portalOidcJwks($document['jwks_uri']);
    try {
        $subject = portalOidcValidateToken($token['id_token'], $keys, $issuer, $clientId, $pending['nonce'], $token['access_token']);
    } catch (Throwable $e) {
        $subject = portalOidcValidateToken($token['id_token'], portalOidcJwks($document['jwks_uri'], true), $issuer, $clientId, $pending['nonce'], $token['access_token']);
    }
    $userinfo = portalOidcHttp($document['userinfo_endpoint'], null, $token['access_token']);
    if (($userinfo['sub'] ?? null) !== $subject) {
        throw new RuntimeException('userinfo_mismatch');
    }
    if ($audience === 'agent') {
        if (!function_exists('itflow_limited_home_url_for_user') && is_file(__DIR__ . '/../includes/module_access.php')) {
            require_once __DIR__ . '/../includes/module_access.php';
        }
        $agentAccount = agentOidcEligibleAccount($mysqli, $issuer, $subject);
        if ($agentAccount === null) {
            throw new RuntimeException('account_ineligible: no_agent_linked_to_this_subject');
        }
        agentOidcSignIn($agentAccount);   // sets the session or hands over to the 2FA step, then exits
    }

    $account = portalOidcEligibleAccount($mysqli, $issuer, $subject);
    $linkWhy = null;
    if ($account === null && $linkByEmail) {
        $account = portalOidcLinkByVerifiedEmail($mysqli, $issuer, $subject, $userinfo, $linkWhy, $requireVerified);
        if ($account !== null) {
            $session_user_id = (int) $account['user_id'];
            $session_ip = sanitizeInput(getIP());
            $session_user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT'] ?? '');
            logAction('Client Login', 'Edit', 'OpenID Connect subject linked on first sign-in by verified email',
                (int) $account['contact_client_id'], (int) $account['user_id']);
        }
    }
    if ($account === null) {
        throw new RuntimeException($linkWhy !== null ? 'account_ineligible: ' . $linkWhy
            : ($linkByEmail ? 'account_ineligible: no_login_linked_to_this_subject' : 'account_ineligible'));
    }

    // Remove an old agent, preview or portal identity before establishing the
    // exact Department Portal session contract.
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['client_logged_in'] = true;
    $_SESSION['client_id'] = (int) $account['contact_client_id'];
    $_SESSION['user_id'] = (int) $account['user_id'];
    $_SESSION['user_type'] = 2;
    $_SESSION['logged'] = true;
    $_SESSION['contact_id'] = (int) $account['contact_id'];
    $_SESSION['csrf_token'] = randomString(32);
    $_SESSION['login_method'] = 'oidc';
    $_SESSION['portal_auth_time'] = time();   // read by the SSO provider (oidc/authorize.php) to enforce its maximum sign-in age
    $_SESSION['portal_amr'] = 'fed';
    $session_user_id = (int) $account['user_id'];
    $session_ip = sanitizeInput(getIP());
    $session_user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT'] ?? '');
    logAction('Client Login', 'Success', 'Department contact signed in through OpenID Connect',
        (int) $account['contact_client_id'], $session_user_id);
    header('Location: /client/', true, 303);
    exit;
} catch (Throwable $error) {
    unset($_SESSION['portal_oidc_pending']);
    $session_user_id = 0;
    $session_ip = sanitizeInput(getIP());
    $session_user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT'] ?? '');
    $reason = $error instanceof RuntimeException ? $error->getMessage() : 'validation_failed';
    // Never log codes, tokens, credentials or raw provider responses.
    $safeReasons = ['disabled', 'invalid_request', 'browser_binding', 'provider_denied',
        'invalid_config', 'invalid_token_response', 'userinfo_mismatch', 'account_ineligible'];
    // Only our own fixed messages and the JWT library's key/signature/expiry messages are logged, never provider data.
    $detail = ($error instanceof RuntimeException || strpos(get_class($error), 'Firebase\\JWT\\') === 0
        || $error instanceof UnexpectedValueException || $error instanceof DomainException)
        ? substr(preg_replace('/[^A-Za-z0-9 .,:_()\/-]/', '', $error->getMessage()), 0, 200) : '';
    // IT-RT4: at most 10 failure rows per address per five minutes (every anonymous GET used to write one, ~367 rows/s from one address)
    require_once __DIR__ . '/../includes/redis_guards.php';
    if (rivetLogRoom($mysqli, 'Client Login', 'Failed', (string) $session_ip, 10, 300)) {
        logAction('Client Login', 'Failed', 'OpenID Connect sign-in failed: '
            . (in_array($reason, $safeReasons, true) || strpos($reason, 'account_ineligible: ') === 0 ? $reason
                : 'provider_or_validation_error' . ($detail !== '' ? " ($detail)" : '')));
    }
    $_SESSION['oidc_login_error'] = 'Single sign-on could not complete. Please try again or contact your administrator.';
    header('Location: /login.php', true, 303);
    exit;
}
