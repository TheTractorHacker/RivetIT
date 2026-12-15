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
