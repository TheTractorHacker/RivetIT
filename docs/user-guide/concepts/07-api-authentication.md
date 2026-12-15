# API authentication: which credential to use

The RivetIT API (`/api/v1`) accepts two kinds of credential, and they are not interchangeable. This chapter explains which one to use, what is checked on every request, and the exact rate limits. Administrators who create API keys and developers who call the API should read it.

## In one minute

An **API key** is for programs. It is a Client ID plus a secret that an administrator creates under Administration → API Keys. The program swaps them for a short-lived access token (10 minutes) and sends that token with each call. The key can do only what its scopes allow and can see only the departments it was given. It never acts as a person.

A **user token** is for a signed-in person, mainly the mobile app. The person signs in with a password and a second factor or a passkey, and receives a token that acts as that person, with that person's role and department limits.

The old `X-Api-Key` header no longer works. Every credential has a request allowance per minute (300 by default); going over it gives `429` and a `Retry-After` header.

## How it works

![A flow chart of API authentication: three kinds of credential, how an API key or a person gets a token, then the checks on every request for validity, rate limit and scope, ending in an answer or a refusal](diagrams/api-authentication.png)

<details><summary>Where this comes from in the code</summary>

| Step | Code |
|---|---|
| 2, 9 | api/v1/index.php (Bearer parsing; the X-Api-Key branch answers 401 and writes an audit line) |
| 3, 4, 5 | api/v1/oauth.php; src/Integration/IntegrationAuth.php (authenticate, issueToken, TOKEN_TTL) |
| 6, 7, 8 | api/v1/auth.php (password, TOTP or recovery code, passkey); includes/redis_guards.php (rivetApiSigninGate); includes/security_policy.php (secMfaEnforcementState) |
| 10 | api/v1/oauth.php, api/v1/auth.php (refusals) |
| 12 | api/v1/index.php (integration validateBearer; api_tokens lookup, 90 day idle expiry, mfa_required); src/Integration/IntegrationAuth.php (validateBearer) |
| 13 | api/v1/index.php; api/v1/includes/api_ratelimit.php; includes/redis_guards.php (rivetApiRateLimitPerMinute) |
| 14 | api/v1/index.php; src/Integration/ApiScopes.php (DENIED_ROUTES, routeResource, has) |
| 15 | api/v1/includes/api_permissions.php; includes/api_key_security.php; src/Integration/IntegrationScope.php |

</details>

### The same flow as text

1. **You:** Call a /api/v1 route with a credential → go to step 2.
2. **RivetIT:** Which credential? → Client ID + secret: go to step 3; a signed-in person: go to step 6; X-Api-Key header: go to step 9.
3. **You:** API key: POST /oauth/token with Client ID and secret → go to step 4.
4. **RivetIT:** Token request throttled per address and key; secret, expiry and IP list checked (security check) → yes: go to step 5; no: go to step 10.
5. **RivetIT:** Issue a signed access token for 10 minutes, limited to the key's scopes → go to step 11.
6. **You:** Person: POST /auth with password and code, or a passkey → go to step 7.
7. **RivetIT:** Sign-in limits, password, second factor and MFA policy checked (security check) → yes: go to step 8; no: go to step 10.
8. **Database:** Session token created; only its hash is stored (stored data) → go to step 11.
9. **RivetIT:** 401: the X-Api-Key header is no longer accepted
10. **RivetIT:** A refusal (401, 403 mfa_required, 429, or 400 for a bad request): nothing is issued. Most refusals are logged, with row caps
11. **You:** Send Authorization: Bearer token on every request → go to step 12.
12. **RivetIT:** Token valid, account or key still active, IP list and MFA rules met? (security check) → yes: go to step 13; no: go to step 16.
13. **Redis:** Under the per-credential limit (300 a minute by default)? (security check) → yes: go to step 14; no: go to step 16.
14. **RivetIT:** API key only: route allowed for keys, and the key holds its scope? (security check) → yes: go to step 15; no: go to step 16.
15. **RivetIT:** Answer returned, limited to the person's role or the key's departments
16. **RivetIT:** 401, 403 or 429 (with Retry-After); no data returned

## Details

### Which credential for which job

| | API key (Client ID + secret) | User token (a signed-in person) |
|---|---|---|
| For | Scripts, tools and other systems talking to RivetIT | The mobile app and anything acting as one technician |
| How you get a token | `POST /api/v1/oauth/token`, form-encoded, `grant_type=client_credentials`; the Client ID and secret go in the form body or an HTTP Basic header, never in the address | `POST /api/v1/auth` with JSON `username`, `password`, and `totp_code` (or a recovery code) if the account has two-factor; or a passkey (`GET /auth` for a challenge, then `POST /auth` with `passkey_response` and `challenge_token`) |
| Token life | 600 seconds, then ask again | No fixed expiry; stops working after 90 days without use (the next call deletes it), when the person signs out (`DELETE /auth`), or when the account is disabled or archived |
| What it may do | Only the scopes ticked on the key, only the departments chosen | Whatever the person's role allows |
| Acts as | A fixed, disabled, role-less service identity that cannot sign in; never an administrator | The person |
| Refused routes | `/credentials`, `/me`, `/notifications`, `/approvals`, `/endpoint_devices`, `/service_catalog`, `/workflow_tasks`, `/hr_requests`, `/automation_rules` answer 403 | None specific |

A token for a key is a signed token (HS256). Every request re-checks it against the database: signature, issuer, audience, expiry, that the key is active and not expired, that the secret that issued it is still active, the key's IP list and its scope. Removing a scope, revoking the key or revoking the secret therefore takes effect on the next request. A key holds at most two active secrets, so a secret can be replaced with an overlap.

Scopes have the shape `api:<resource>:read`, `api:<resource>:write` and `api:<resource>:delete`. `GET` and `HEAD` need read; `POST`, `PUT` and `PATCH` need write; `DELETE` needs delete. Write does not include read, and there is no wildcard. A route with no scope is refused with 403. Training, directory and quality routes use their own scopes (`lms:*`, `directory:read`, `quality:events`).

Records outside a key's departments look as if they do not exist: a read by id gives 404 and lists leave them out.

### Rate limits

All limits are per minute unless the window is stated. "Redis" says what happens if Redis is not running.

| Where | Limit | Counted per | Without Redis |
|---|---|---|---|
| Most `/api/v1` routes, after sign-in | 300 a minute by default; set 10 to 100,000 under Administration → Maintenance → Redis, "Requests per minute, per token" | API key, user token, or user (live streams are not counted) | Not enforced; the API keeps working |
| `/lms`, `/employees`, `/departments`, `/integrations` with a key | 600 a minute, fixed | API key | Not enforced |
| `POST /oauth/token` | 30 a minute | Address (an IPv6 address counts as its /64) | A local counter takes over |
| `POST /oauth/token` | 10 a minute | Client ID and address together | A local counter takes over |
| `POST /oauth/token` after the secret is right | 120 a minute | Key | A local counter takes over |
| `POST /oauth/token` failures | 20 failures in 10 minutes per address; 8 in 10 minutes per Client ID and address | Address; Client ID and address | Failures are also counted in the log table, so this holds |
| Rejected access tokens | 60 a minute | Address | A local counter takes over |
| `/auth` (sign in; sign-out is not counted) | 30 a minute | Address | A local counter takes over; the failed-attempt counters below do not need Redis |
| `/auth` failed attempts | 5 per account and address, 25 per address (100 if some account has signed in from it), 25 per account, all counted over 5 minutes | See left | Counted from the log table, so this holds. The per-account limit answers a plain `401` for addresses the account has not signed in from; the others answer `429` "Too many failed attempts. Try again in 5 minutes." |
| `/portal_auth` (employee app sign in) | 30 a minute | Address | **Every sign-in is refused with 429** |
| Other employee app routes | 120 a minute | Employee token | Not enforced |
| `/branding` | 60 a minute | Address | A local counter takes over |
| `/openapi`, `/docs` | 60 a minute | Address | A local counter takes over |
| `/csat` | 60 in 5 minutes | Address | A local counter takes over |
| `/crash-reports` (anonymous) | 20 in 5 minutes and 100 a day per address; 200 in 10 minutes and 2,000 a day for the whole install; a repeat of the same crash is stored at most 5 times an hour | Address and install | A local counter takes over |
| `/crash-reports` (signed in) | 30 in 5 minutes | User | A local counter takes over |
| Legacy `X-Api-Key` refusals (audit rows only) | 60 a minute | Address | A local counter takes over |
| Build host routes | 600 a minute per address; 300 a minute per host; 20 failed tokens a minute per address | Address; host | The failed-token limit refuses; the 600 uses a local counter and the 300 per host is not enforced |
| Remote MCP tool calls | 60 a minute | Person | Not enforced |
| Event rule runs | 30 a minute by default (1 to 1000), set per rule | Rule | Counted in the database, so this holds |
| Webhook deliveries | No rate limit; failures are retried | | |

The limiter is a fixed window: the counter starts at the first request and resets when the window ends. Most limits send `Retry-After` with the seconds left in the window. The token endpoint always sends 60, and the sign-in failure lockout (`429`) sends no `Retry-After` header but says to wait 5 minutes. A list of addresses can be exempted in `config.php` (the setting `CONST_API_RATE_LIMIT_ALLOWLIST`); it compares the real connecting address, never a forwarded header.

The device endpoints (the endpoint agent and RivetPanel) limit themselves inside the RMM module. Their numbers are not verified here.

### The version 2 stub

`/api/v2` exists, but it is a stub and not a product API. It has one endpoint, `GET /api/v2/workflow-runs`, which proves a routing pattern. It accepts only a person's user token (an API key gets `401`), needs the Departments module at Read or higher, has no rate limit, and is not in the OpenAPI specification. Build integrations on `/api/v1`.

### What can go wrong

| You see | Cause | Fix |
|---|---|---|
| `401` mentioning `/oauth/token` | You sent `X-Api-Key` (or `?api_key=`) | Use the token endpoint with the Client ID and secret |
| `401 invalid_client` | Wrong Client ID or secret, the key or secret is revoked or expired, or your address is not on the key's IP list. All causes look the same on purpose | Check the key on Administration → API Keys |
| `401 invalid_token` | Access token expired (10 minutes), revoked, or for a removed key | Ask for a new token |
| `403 No scope grants access` or `does not hold the scope api:…` | The key lacks that scope | Edit the key and tick the scope |
| `403` "only available to a signed-in user" | The route is person-bound | Use a user token |
| `403` with `code: mfa_required` | The person must set up two-factor in the web app first | Set it up, then sign in again |
| `429` | Over a limit | Wait `Retry-After` seconds; reuse the token for its 10 minutes |
| `404` on invoices, quotes, expenses, products | Billing is not in this edition | None |

### Who can change it

Administrators create, edit and revoke keys and set the per-minute limit. Each change is written to the audit trail. For each setting see the reference chapter: [API Keys](../reference/04-users-roles-and-security-a.md#api-keys), [Allowed IP addresses / CIDR](../reference/04-users-roles-and-security-a.md#allowed-ip-addresses--cidr), [REST API rate limit](../reference/10-operations-and-maintenance.md#rest-api-rate-limit). If a site uses a login key, it also guards `/auth` (header `X-Login-Key` or the `login_key` field): [Login key](../reference/04-users-roles-and-security-a.md#login-key).

Cross-origin browser calls are refused unless the page is on the same origin or its origin is listed in the server setting `RIVETIT_API_CORS_ORIGINS`. Native apps are not affected.

## Related guides

- [API getting started](../110-api-getting-started.md) (create a key and make a first call, with commands)
- [API reference guide](../111-api-reference-guide.md)
- [Sign-in and sessions](03-sign-in-and-sessions.md)
- [Who can do what](02-permissions-who-can-do-what.md)
- [Remote MCP](08-remote-mcp.md)
