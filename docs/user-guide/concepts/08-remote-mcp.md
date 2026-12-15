# Remote MCP: how an AI tool reads RivetIT

Remote MCP lets an AI tool such as Claude read RivetIT data for a person who has approved it. This chapter explains how a tool is connected, what is checked on every call, and what limits apply. Administrators who switch it on should read it.

## In one minute

MCP (Model Context Protocol) is a standard way for an AI tool to call tools on another system. RivetIT offers a small set of **read-only** tools at the address `https://your-host/mcp`. It cannot create, change or delete anything.

A connection is the person who approved it, and nothing more. The person signs in to RivetIT as usual, sees what the tool will be allowed to do, and presses Allow. From then on each call is checked against that person's current role and department limits, so taking access away from the person takes it away from the tool on the next call.

It is off until an administrator switches it on. Treat ticket text as untrusted: an AI tool that reads it can be misled by instructions hidden in it.

## How it works

![A flow chart of Remote MCP: the module switch, discovery and registration, the person signing in and approving, token issue, and the checks on every call before a read-only answer](diagrams/remote-mcp.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2, 3 | mcp_server/index.php (404 when disabled); src/Mcp/McpConfig.php |
| 4 | mcp_server/index.php (well-known routes, ProtectedResourceMetadata); src/Mcp/OAuth/OAuthService.php (metadata, registration, client metadata documents) |
| 5, 6 | oauth/authorize.php, oauth/token.php; src/Mcp/OAuth/OAuthService.php; src/Mcp/OAuth/OAuthConfig.php (CODE_TTL, ACCESS_TTL, REFRESH_TTL, GRANT_DAYS) |
| 7 | src/Mcp/OAuth/OAuthStore.php (hash of each token) |
| 8 | mcp_server/index.php |
| 9 | src/Mcp/OAuth/BuiltinTokenValidator.php; mcp_server/McpIdentityMiddleware.php |
| 10 | mcp_server/McpIdentityMiddleware.php (mfaBlocked) |
| 11 | mcp_server/ReadTools.php (RATE_LIMIT, RATE_WINDOW) |
| 12, 13 | mcp_server/ReadTools.php (run, scope, MAX_ROWS) |
| 14 | mcp_server/ReadTools.php (pipeline audit; event mcp.tool_call) |

</details>

### The same flow as text

1. **You:** Add the address https://your-host/mcp to your AI tool → go to step 2.
2. **RivetIT:** Is Remote MCP switched on (and not switched off at the server)? (security check) → no: go to step 3; yes: go to step 4.
3. **RivetIT:** The address answers 404; nothing is revealed
4. **AI tool:** Reads the discovery addresses, then registers or presents its published identity → go to step 5.
5. **RivetIT:** You sign in as an agent (password, two-factor, passkey) and see a consent screen (security check) → allow: go to step 6.
6. **RivetIT:** Allow: a one-time code (60 seconds) is swapped, with PKCE, for tokens → go to step 7.
7. **Database:** Only hashes of the 15-minute access token and the refresh token are kept (stored data) → go to step 8.
8. **AI tool:** Calls a read-only tool at /mcp with the access token → go to step 9.
9. **RivetIT:** Token live, consent and app still allowed, person an active agent? (security check) → yes: go to step 10; no: go to step 15.
10. **RivetIT:** Is two-factor set up where the policy requires it? (security check) → yes: go to step 11; no: go to step 15.
11. **Redis:** Under 60 calls a minute for this person? (security check) → yes: go to step 12; no, logged: go to step 14.
12. **RivetIT:** Does the person's role allow this tool, within their department limits? (security check) → yes: go to step 13; no, logged: go to step 14.
13. **RivetIT:** Read-only result, at most 25 rows, never secrets → go to step 14.
14. **Database:** Each call that reaches the tool, including rate-limited and refused ones, is written to the audit trail with its outcome (stored data)
15. **RivetIT:** Refused: 401 or 403, or rate limited or permission denied in the tool answer; nothing is read

## Details

### Two ways to sign in

Only one is active at a time.

| | Built-in sign-in (recommended) | External identity provider |
|---|---|---|
| Who authorises | RivetIT: the normal agent sign-in, then a consent screen | Your identity provider |
| Tokens | Opaque random tokens issued by RivetIT; only hashes are stored | Signed RS256 tokens checked against the provider's published keys |
| Linking to a person | Not needed; the person who signs in is the agent | An administrator links each provider subject to an agent; an unlinked valid token gets 403 and is listed for linking |
| Revoking | One click, effective on the next call | Unlink the agent, or revoke at the provider |

In both modes the token must be meant for the MCP address only, must carry the `mcp:read` scope, and the person must be an active agent with two-factor set up where the policy requires it. The metadata address `/.well-known/oauth-authorization-server` answers 404 unless built-in sign-in is on.

### The tools

Ten tools, all marked read-only: `rivetit_my_profile`, `rivetit_recent_tickets`, `rivetit_search_tickets`, `rivetit_get_ticket` (with its 10 most recent replies), `rivetit_search_assets`, `rivetit_get_asset`, `rivetit_list_clients`, `rivetit_search_contacts`, `rivetit_search_kb`, `rivetit_get_kb_article`. Searches return at most 25 rows. Asset PINs, contact PINs, credentials and vault data are never selected. Ticket and article text is cut to a fixed length.

Each tool also needs the matching role permission (tickets need Tickets, assets and docs; people and departments need Departments; articles need Knowledge base). Department limits apply as in the web app: a person with no department list sees all departments, otherwise only the listed ones.

### Limits and lifetimes

| Item | Value | Without Redis |
|---|---|---|
| Tool calls | 60 a minute per person (all of that person's connections share it) | Not enforced |
| Authorization code | single use, 60 seconds | n/a |
| Access token | 15 minutes | n/a |
| Refresh token | 30 days, single use, replaced at every refresh; using one twice revokes the connection | n/a |
| Connection | 180 days, then the person approves again | n/a |
| Request body | 65,536 bytes at most | n/a |
| Authorization endpoint | 120 a minute per address | A local counter takes over |
| Token endpoint | 120 a minute per address and 60 a minute per address and client | A local counter takes over |
| Revocation endpoint | 120 a minute per address | A local counter takes over |
| Self-registration | 30 requests an hour and 10 successes an hour per address; 60 requests an hour for the install; 500 self-registered apps in all | A local counter takes over; the 10-an-hour success count is read from the database |
| Metadata document fetches | 20 a minute per address, 120 a minute for the install | A local counter takes over in "Only the hosts listed" mode; in "Any https website" mode fetches are refused until Redis is back |
| Repeated bad token requests | 20 failures per client and address, 60 per address, in 10 minutes | Counted in the log table, so this holds |

An IPv6 address counts as its /64. The address RivetIT sees depends on the reverse-proxy setting; see [Reverse proxies on your side](../reference/04-users-roles-and-security-a.md#reverse-proxies-on-your-side).

### What is checked on every call

Token valid and not expired; the consent not revoked or past 180 days; the app not disabled and still allowed by the current client metadata document policy; the person still an active agent; two-factor not blocking them; the audience equal to the MCP address; scope `mcp:read`. Roles are never stored in a token. Every call that reaches the tool, including rate-limited and refused ones, is written to the audit trail as `mcp.tool_call` with the tool, outcome and shortened arguments (a call with no resolved person is not); sign-in events are written as `mcp.oauth_*`.

### What can go wrong

| You see | Cause | Fix |
|---|---|---|
| 404 at `/mcp` | Module off, or switched off at the server with `RIVETIT_MCP_ENABLED=0` | Switch it on, and remove the server switch |
| 503 at `/mcp` | External mode without an issuer and audience; or the protocol session folder is missing, not owned by the web user, or open to others | Finish the setup; fix the folder |
| 401 `invalid_token` | Token expired, revoked, app disabled, or the person is disabled | Connect again |
| 403, no body | External mode: the person is not linked | Link the identity |
| 403 `mfa_required` | Two-factor must be set up in the web app first | Set it up |
| `RATE_LIMITED`, `PERMISSION_DENIED`, `NOT_FOUND` in the tool answer | 60 a minute used; role lacks the module; record missing or out of the person's departments | Wait; change the role; check scope |
| 413 | Request body over 65,536 bytes | Send less |

### Who can change it

Only administrators, under Administration → Settings → Remote MCP: the module switch, built-in sign-in, self-registration, client metadata documents (Off, Only the hosts listed, Any https website), registered apps, and active connections. People see and remove their own under Account → Security → Connected AI tools. For each setting see the reference chapter: [Remote MCP](../reference/09-integrations-automation-ai-a.md#remote-mcp), [Turn on Remote MCP](../reference/09-integrations-automation-ai-a.md#turn-on-remote-mcp), [Use built-in sign-in](../reference/09-integrations-automation-ai-a.md#use-built-in-sign-in), [Let MCP apps register themselves](../reference/09-integrations-automation-ai-a.md#let-mcp-apps-register-themselves) and [Client ID Metadata Documents](../reference/09-integrations-automation-ai-a.md#client-id-metadata-documents). Step-by-step setup is in [AI and Remote MCP](../103-ai-and-remote-mcp.md).

Safe practice: untick self-registration, trust Claude by its published identity only, never choose "Any https website", and try it first with a low-privilege agent.

## Related guides

- [AI and Remote MCP](../103-ai-and-remote-mcp.md)
- [Sign-in and sessions](03-sign-in-and-sessions.md)
- [Who can do what](02-permissions-who-can-do-what.md)
- [API authentication](07-api-authentication.md)
