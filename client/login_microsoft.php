<?php
/*
 * Client Portal
 * OAuth Login via Microsoft IDP
 */

require_once '../config.php';
require_once '../functions.php';
require_once '../includes/portal_entra.php';

if (!isset($_SESSION)) {
    // HTTP Only cookies
    ini_set('session.use_strict_mode', '1');   // IT-RT-IT-AUTH-9: never adopt a session id the browser made up
    ini_set("session.cookie_httponly", true);
    if ($config_https_only) {
        // Tell client to only send cookie(s) over HTTPS
        ini_set("session.cookie_secure", true);
    }
    session_start();
}

// Set Timezone after session starts
require_once "../includes/inc_set_timezone.php";

$session_ip = sanitizeInput(getIP());
$session_user_agent = sanitizeInput($_SERVER['HTTP_USER_AGENT']);

$sql_settings = mysqli_query($mysqli, "SELECT config_azure_client_id, config_azure_client_secret, config_client_portal_enable FROM settings WHERE company_id = 1");
$settings = mysqli_fetch_assoc($sql_settings);

// Portal switched off: same as the other portal logins, no SSO either
if ((int) ($settings['config_client_portal_enable'] ?? 0) !== 1) {
    header('Location: index.php');
    exit();
}

$client_id = $settings['config_azure_client_id'];
$client_secret = decryptSetting($settings['config_azure_client_secret'] ?? '');

$redirect_uri = "https://$config_base_url/client/login_microsoft.php";

# https://docs.microsoft.com/en-us/azure/active-directory/develop/v2-oauth2-auth-code-flow
$auth_code_url = "https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize";
$token_grant_url = "https://login.microsoftonline.com/organizations/oauth2/v2.0/token";

// Initial Login Request, via Microsoft
// Returns an authorization code if login was successful
// Microsoft returns to this URL with the code in the QUERY STRING (response_mode=query): a cross-site form_post would not carry the
// SameSite=Lax session cookie that holds the state and nonce, so the callback ran in a brand-new session and could never finish (IT-DS-120).
$ms_callback = ($_SERVER['REQUEST_METHOD'] == "GET" && (isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state'])));
$ms_input = $ms_callback ? $_GET : $_POST;

if ($_SERVER['REQUEST_METHOD'] == "GET" && !$ms_callback) {

    // Dedicated one-time anti-CSRF state and OIDC nonce (the session id is not a secret to hand to a third party)
    $_SESSION['portal_ms_state'] = bin2hex(random_bytes(24));
    $_SESSION['portal_ms_nonce'] = bin2hex(random_bytes(24));

    $params = array (
        'client_id' => $client_id,
        'redirect_uri' => $redirect_uri,
        'response_type' => 'code',
        'response_mode' => 'query',
        'scope' => 'openid profile https://graph.microsoft.com/User.Read',
        'state' => $_SESSION['portal_ms_state'],
        'nonce' => $_SESSION['portal_ms_nonce']);

    header('Location: '.$auth_code_url.'?'.http_build_query($params));
    exit();

}

// Login was successful, Microsoft has returned us an authorization code via POST
// Request an access token using authorization code (& client secret) (server side)
$ms_state = (string) ($_SESSION['portal_ms_state'] ?? '');
$ms_nonce = (string) ($_SESSION['portal_ms_nonce'] ?? '');
unset($_SESSION['portal_ms_state'], $_SESSION['portal_ms_nonce']);   // single use
if (isset($ms_input['code']) && is_string($ms_input['code']) && $ms_state !== '' && hash_equals($ms_state, (string) ($ms_input['state'] ?? ''))) {

    $params = array (
        'client_id' =>$client_id,
        'code' => $ms_input['code'],
        'redirect_uri' => $redirect_uri,
        'grant_type' => 'authorization_code',
        'client_secret' => $client_secret
    );

    // Send request via CURL (server side) so user cannot see the client secret
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $token_grant_url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt(
        $ch,
        CURLOPT_POSTFIELDS,
        http_build_query($params)
    );
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    #curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0); // DEBUG ONLY - WAMP

    $access_token_response = json_decode(curl_exec($ch), 1);

    // Check if we have an access token
    // If we do, send a request to Microsoft Graph API to get user info
    if (isset($access_token_response['access_token'])) {

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_HTTPHEADER, array ('Authorization: Bearer '.$access_token_response['access_token'],
            'Content-type: application/json'));
        curl_setopt($ch, CURLOPT_URL, "https://graph.microsoft.com/v1.0/me/");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        #curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0); // DEBUG ONLY - WAMP

        $msgraph_response = json_decode(curl_exec($ch), 1);

        if (isset($msgraph_response['error'])) {
            // Something went wrong verifying the token/using the Graph API - quit. The error details (which can
            // include internal Graph API trace/correlation ids) go to the server log, never to this unauthenticated
            // response - echoing them here would hand that detail to anyone who can reach this login flow.
            error_log('MS Graph API login error: ' . json_encode($msgraph_response['error']));
            header('Location: index.php?error=microsoft');
            exit();

        } elseif (isset($msgraph_response['id'])) {

            // Identity = (tenant id, object id) from the validated id_token, never the UPN string: the UPN is only
            // unique inside its own tenant, and this endpoint accepts any tenant (see includes/portal_entra.php).
            $entra = portalEntraClaims((string) ($access_token_response['id_token'] ?? ''), (string) $client_id, $ms_nonce);
            $row = null;
            if ($entra && strtolower((string) $msgraph_response['id']) === $entra['oid']) {
                $row = portalEntraResolveLogin($mysqli, $entra['tid'], $entra['oid'], (string) ($msgraph_response["userPrincipalName"] ?? ''));
            }
            $upn = mysqli_real_escape_string($mysqli, (string) ($msgraph_response["userPrincipalName"] ?? ''));
            $client_id = intval($row['contact_client_id'] ?? 0);
            $user_id = intval($row['user_id'] ?? 0);
            $session_user_id = $user_id; // to pass the user_id to logAction function
            $contact_id = intval($row['contact_id'] ?? 0);
            $user_email = sanitizeInput($row['user_email'] ?? '');
            $user_auth_method = $row ? sanitizeInput($row['user_auth_method']) : '';

            if ($user_auth_method == 'azure') {

                session_regenerate_id(true);

                $_SESSION['client_logged_in'] = true;
                $_SESSION['client_id'] = $client_id;
                $_SESSION['user_id'] = $user_id;
                $_SESSION['user_type'] = 2;
                $_SESSION['logged'] = true;   // same as the local portal login: lets a department login with an LMS role open the agent training module
                $_SESSION['contact_id'] = $contact_id;
                $_SESSION['csrf_token'] = randomString(32);
                $_SESSION['login_method'] = "azure";
                $_SESSION['portal_auth_time'] = time();   // read by the SSO provider (oidc/authorize.php) to enforce its maximum sign-in age
                $_SESSION['portal_amr'] = 'fed';
                // IT-DS-twin-R31: fresh idle/absolute clocks for this sign-in (the session keeps the previous person's otherwise)
                unset($_SESSION['sec_row'], $_SESSION['sec_seen_db']);
                $_SESSION['sec_created'] = time();
                $_SESSION['sec_last']    = time();

                // Logging
                logAction("Client Login", "Success", "Client contact $upn successfully logged in via Entra", $client_id, $user_id);

                header("Location: index.php");

            } else {

                $_SESSION['login_message'] = 'Something went wrong with logging you in: Your account is not configured for Entra SSO. Please ensure you are setup in ' . APP_NAME . ' as a contact and your administrator has linked your Microsoft Entra tenant.';

                header("Location: index.php");
            }

        }

        header('Location: index.php');
        exit();

    } else {

        echo "Error getting access_token";
        exit();

    }

}

// Anything that did not complete a sign-in (bad or missing state, Microsoft returned an error, a bare visit): back to the portal sign-in
// page by absolute path ("login.php" resolved to /client/login.php, which does not exist).
if (!headers_sent()) {
    header('Location: /login.php');
}
exit();
