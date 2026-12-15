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
