<?php

function _firebase_b64u(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function firebase_load_sa(): ?array {
    $sa_file = dirname(__DIR__) . '/config/firebase_service_account.json';
    if (!file_exists($sa_file)) return null;
    $sa = json_decode(file_get_contents($sa_file), true);
    return (is_array($sa) && !empty($sa['project_id']) && !empty($sa['private_key'])) ? $sa : null;
}

function firebase_get_access_token(): ?string {
    static $cached = null;   // one token per process: a push to several devices must not sign in once for each
    if ($cached !== null && $cached[1] > time()) {
        return $cached[0];
    }
    $sa = firebase_load_sa();
    if (!$sa) return null;

    $now = time();
    $header  = _firebase_b64u(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $payload = _firebase_b64u(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now,
    ]));

    $to_sign = "$header.$payload";
    openssl_sign($to_sign, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256);

    $jwt = "$to_sign." . _firebase_b64u($sig);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $raw = curl_exec($ch);
    $resp = json_decode($raw, true);
    curl_close($ch);

    if (empty($resp['access_token'])) {
        error_log(APP_NAME . " - Firebase OAuth token fetch failed: " . $raw);
    }

    if (!empty($resp['access_token'])) {
        $cached = [(string) $resp['access_token'], $now + 3000];
    }

    return $resp['access_token'] ?? null;
}

function firebase_send_push(string $fcm_token, string $title, string $body, array $data = []): bool {
    $sa    = firebase_load_sa();
    $token = firebase_get_access_token();
    if (!$sa || !$token) return false;

    $project_id = $sa['project_id'];
    $payload = json_encode([
        'message' => [
            'token'        => $fcm_token,
            'notification' => ['title' => $title, 'body' => $body],
            'data'         => array_map('strval', $data),
        ],
    ]);

    $ch = curl_init("https://fcm.googleapis.com/v1/projects/{$project_id}/messages:send");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer $token", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_err = curl_error($ch);
    curl_close($ch);

    if ($code !== 200) {
        error_log(APP_NAME . " - FCM push failed (HTTP $code) for token " . substr($fcm_token, 0, 12) . "...: " . ($curl_err ?: $resp));
    }

    return $code === 200;
}

/**
 * In a web or API request the push goes out after the answer: nobody waits for Google (a slow or blocked connection held requests for up to 20 seconds
 * per device). From cron and the command line it is sent at once.
 */
function firebase_send_push_to_user(int $user_id, string $title, string $body, array $data = []): void {
    static $waiting = [];
    static $registered = false;
    if (PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) {
        firebase_deliver_push_to_user($user_id, $title, $body, $data);

        return;
    }
    $waiting[] = [$user_id, $title, $body, $data];
    if (!$registered) {
        $registered = true;
        register_shutdown_function(static function () use (&$waiting): void {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            fastcgi_finish_request();
            foreach ($waiting as $push) {
                try {
                    firebase_deliver_push_to_user(...$push);
                } catch (\Throwable $e) {
                    error_log('push after response failed: ' . get_class($e));
                }
            }
        });
    }
}

function firebase_deliver_push_to_user(int $user_id, string $title, string $body, array $data = []): void {
    global $mysqli;
    $uid = intval($user_id);
    // IT-RT3: no pushes (ticket titles, message previews) to the devices of a user the API now refuses with 403 mfa_required
    require_once __DIR__ . '/security_policy.php';
    if (secMfaEnforcementState($mysqli, $uid)['blocked']) {
        return;
    }
    $sql = mysqli_query($mysqli, "SELECT token_fcm_token FROM api_tokens WHERE token_user_id = $uid AND token_fcm_token IS NOT NULL");
    while ($row = mysqli_fetch_assoc($sql)) {
        firebase_send_push($row['token_fcm_token'], $title, $body, $data);
    }
}
