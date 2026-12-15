Passkeys and company single sign-on skip the password step and are described under Details.

1. **You:** Open the sign-in page and send your email and password → go to step 2.
2. **RivetIT:** Has this exact address failed 15 times in 10 minutes, or has its whole IPv6 /64 failed 60 times? (security check) → yes: go to step 3; no: go to step 4.
3. **RivetIT:** Refused with a 'blocked, try again later' answer (no wait time); the block is logged
4. **Redis and Database:** Too many tries for this address, this account or this pair in 5 minutes? (security check) → yes: go to step 3; no: go to step 5.
5. **RivetIT:** Check the password. An unknown email costs the same time as a known one. (security check) → wrong: go to step 6; right: go to step 7.
6. **RivetIT:** "Incorrect username or password." The failure is logged
7. **RivetIT:** Staff account, department login, or both? → both: go to step 8; staff: go to step 9; department: go to step 15.
8. **You:** Both: choose Log in as Agent or Log in as Department → agent: go to step 9; department: go to step 15.
9. **RivetIT:** Staff with two-factor: is a trusted-device cookie allowed to stand in? (security check) → no: go to step 10; yes, or no two-factor: go to step 11.
10. **You:** Type the 6-digit code or a recovery code (2 minutes without an attempt ends the step); 10 wrong codes in 5 minutes lock the account (security check) → code accepted: go to step 11.
11. **RivetIT:** Start the session: new session id, idle and maximum-length clocks, Active sessions row → go to step 12.
12. **RivetIT:** Required two-factor, not set up, grace over? (security check) → no: go to step 13; yes: go to step 14.
13. **RivetIT:** You land on your start page
14. **RivetIT:** Only your own account pages (where you set up two-factor) open until it is done; everything else redirects there
15. **You:** Department login with two-factor: 6-digit code, 5 tries within 5 minutes (security check) → code accepted, or none set: go to step 16.
16. **RivetIT:** Department portal opens
