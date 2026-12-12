<?php

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Nyholm\Psr7\Response;

/** Bind every validated MCP access token to one active RivetIT agent. */
final class McpIdentityMiddleware implements MiddlewareInterface
{
    /** @param bool $builtin true when RivetIT is its own authorization server: the validator already tied the token to a consenting agent */
    public function __construct(private mysqli $db, private string $issuer, private string $audience, private bool $builtin = false) {}

    /** The MCP audience must be the token's only intended recipient. */
    public static function hasDedicatedAudience(array $claims, string $audience): bool
    {
        return \RivetCore\Mcp\TokenClaimsGuard::hasDedicatedAudience($claims, $audience);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $subject = $request->getAttribute('oauth.subject');
        $scopes = $request->getAttribute('oauth.scopes');
        $claims = $request->getAttribute('oauth.claims');
        if (!\RivetCore\Mcp\TokenClaimsGuard::acceptable($subject, $scopes, $claims, $this->audience)) {
            return new Response(403, ['Cache-Control' => 'no-store']);
        }
        if ($this->builtin) {
            // Built-in token: the identity is the agent who consented, not a linked external subject. Re-checked here as an
            // active agent so a disabled or removed account stops at once (the validator checked it too; both read the database).
            $userId = $request->getAttribute('oauth.builtin_user_id');
            if (!is_int($userId) || $userId < 1) {
                return new Response(403, ['Cache-Control' => 'no-store']);
            }
            $stmt = $this->db->prepare('SELECT user_id FROM users WHERE user_id = ? AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row() === null) {
                return new Response(401, ['Cache-Control' => 'no-store', 'WWW-Authenticate' => 'Bearer error="invalid_token"']);
            }
            if ($this->mfaBlocked($userId)) {
                return $this->mfaRequired();
            }
            return $handler->handle($request->withAttribute('oauth.user_id', $userId));
        }
        $stmt = $this->db->prepare('SELECT user_id FROM users
            WHERE user_oidc_issuer = ? AND user_oidc_subject = ? AND user_type = 1
              AND user_status = 1 AND user_archived_at IS NULL LIMIT 2');
        $stmt->bind_param('ss', $this->issuer, $subject);
        $stmt->execute();
        $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        if (count($users) !== 1) {
            // A valid token from someone not linked yet: remember them so an administrator can link them in the UI.
            if (count($users) === 0) {
                \ITFlow\Mcp\McpIdentityLinks::recordUnlinked($this->db, $this->issuer, $subject, $claims);
            }
            return new Response(403, ['Cache-Control' => 'no-store']);
        }
        if ($this->mfaBlocked((int) $users[0]['user_id'])) {
            return $this->mfaRequired();
        }
        return $handler->handle($request->withAttribute('oauth.user_id', (int) $users[0]['user_id']));
    }

    /** IT-RT4: an agent blocked by MFA enforcement has no MCP access either (the web confines them to the enrolment pages; api/v1 and v2 refuse them). */
    private function mfaBlocked(int $userId): bool
    {
        if (!function_exists('secMfaEnforcementState')) {
            require_once __DIR__ . '/../includes/security_policy.php';
        }
        return secMfaEnforcementState($this->db, $userId)['blocked'];
    }

    private function mfaRequired(): ResponseInterface
    {
        return new Response(403, ['Cache-Control' => 'no-store', 'Content-Type' => 'application/json'],
            json_encode(['error' => 'Two-factor authentication must be set up in the web app before you can use this app.', 'code' => 'mfa_required']));
    }
}
