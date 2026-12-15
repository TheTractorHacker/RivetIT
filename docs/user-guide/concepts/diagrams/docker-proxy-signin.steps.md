Shown for an nginx proxy that uses the login rate zone recipe. Other proxies need the equivalent rules.

1. **You:** Submit the sign-in form → go to step 2.
2. **Reverse proxy:** Is it a POST to the sign-in page? (security check) → no, not counted: go to step 5; yes: go to step 3.
3. **Reverse proxy:** Has this address used its 5 a minute plus burst of 3? (security check) → yes: go to step 4; no: go to step 5.
4. **Reverse proxy:** Refuses with nginx's default 503 answer
5. **Reverse proxy:** Forwards the request with X-Forwarded-For and X-Forwarded-Proto → go to step 6.
6. **RivetIT:** Is a proxy count of 1 or more set, and is the direct sender a private or loopback address? (security check) → no: go to step 7; yes: go to step 8.
7. **RivetIT:** Uses the sender's own address (or, with the count Not set, the older config.php method) → go to step 9.
8. **RivetIT:** Takes the Nth entry from the right of X-Forwarded-For (N = the count; the last entry for 1), falling back to the sender if it is not a valid address → go to step 9.
9. **RivetIT:** Applies its own sign-in limits to that address
