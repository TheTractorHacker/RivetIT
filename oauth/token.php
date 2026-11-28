<?php
/* Remote MCP built-in authorization server: token endpoint (RFC 6749 section 3.2). authorization_code and refresh_token grants. */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../functions.php';

use ITFlow\Mcp\OAuth\OAuthConfig;
use ITFlow\Mcp\OAuth\OAuthHttp;
use ITFlow\Mcp\OAuth\OAuthService;

OAuthHttp::commonHeaders();
$oauth = OAuthConfig::load($mysqli);
if (!$oauth['active']) {
    OAuthHttp::notFound();
}
OAuthHttp::method(['POST']);

try {
    if (!OAuthHttp::allow('oauth:token:ip:' . OAuthHttp::clientNet(), 120, 60)) {
        OAuthHttp::tooMany();
    }
    // IT-RT14: the database-counted ceiling behind the guess counters (they fail open with Redis down): an address bucket that keeps failing with MANY client ids is refused before any lookup (IT-RT16: one client_id's own failures only lock that client, below)
    if (OAuthHttp::guessCeilingSpent($mysqli)) {
        OAuthHttp::tooMany();
    }
    if (OAuthHttp::mediaType() !== 'application/x-www-form-urlencoded') {
        OAuthHttp::json(400, ['error' => 'invalid_request', 'error_description' => 'Send the request as application/x-www-form-urlencoded.']);
    }
    // Public clients authenticate by client_id only; a credential in the Authorization header is refused, not ignored.
    if (isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        OAuthHttp::json(401, ['error' => 'invalid_client', 'error_description' => 'This server only has public clients: send client_id in the body and no credentials.']);
    }
    $raw = OAuthHttp::body(16384);
    if ($raw === null) {
        OAuthHttp::json(413, ['error' => 'invalid_request', 'error_description' => 'The request is too large.']);
    }
    $params = OAuthService::parseParams($raw);
    if ($params['duplicates'] !== []) {
        OAuthHttp::json(400, ['error' => 'invalid_request', 'error_description' => 'A parameter was sent more than once.']);
    }
    $clientId = $params['values']['client_id'] ?? '';
    // IT-RT16: the DB ceiling PER CLIENT (this address bucket, this client_id): a disabled or misconfigured client behind a shared egress address locks only itself
    if ($clientId !== '' && OAuthHttp::guessCeilingSpent($mysqli, $clientId)) {
        OAuthHttp::tooMany();
    }
    // Per address AND client: a bucket per client alone would let anyone who knows a public client_id (Claude's is a published URL)
    // use it up from anywhere and lock that client's real token requests out.
    if ($clientId !== '' && !OAuthHttp::allow('oauth:token:client:' . OAuthHttp::clientNet() . ':' . hash('sha256', $clientId), 60, 60)) {
        OAuthHttp::tooMany();
    }
    // A client_id that is a URL may make this server fetch it (client metadata documents): the fetcher bounds that outbound work.
    $service = new OAuthService($mysqli, OAuthConfig::issuer($config_base_url), OAuthConfig::resource($config_base_url), null,
        OAuthHttp::limitedFetcher(OAuthConfig::cimd($mysqli)['mode'] === 'any'));
    [$status, $body] = $service->token($params['values']);
    if ($status >= 400 && OAuthHttp::countsAsGuess((string) ($body['error'] ?? ''))) {
        OAuthHttp::recordGuessFailure($mysqli, (string) $body['error'], (string) $clientId);   // IT-RT14; IT-RT15: only invalid_client (failed client authentication) counts, not invalid_grant
    }
    OAuthHttp::json($status, $body, $status === 401 ? ['WWW-Authenticate' => ('Basic realm="' . (defined('APP_NAME') ? APP_NAME : 'RivetIT') . ' MCP"')] : []);
} catch (\Throwable $e) {
    OAuthHttp::serverError($e);
}
