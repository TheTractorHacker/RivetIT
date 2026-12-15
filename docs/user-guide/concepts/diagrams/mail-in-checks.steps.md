1. **Cron:** The mail reader runs (every 5 minutes as installed) and visits each active mailbox → go to step 2.
2. **Mail server:** Microsoft 365 is read through Graph; Google and standard IMAP through IMAP; unread mail only (outside service) → go to step 3.
3. **RivetIT:** Was this Message-ID imported before? (security check) → yes: go to step 4; no: go to step 5.
4. **RivetIT:** Logged as duplicate; marked read and moved to the ITFlow folder
5. **RivetIT:** Auto-reply, out of office, bounce or RivetIT's own mail looping back? (security check) → yes: go to step 6; no: go to step 7.
6. **RivetIT:** Auto-reply or looped mail: logged as suppressed. Bounce: logged as Bounce (NDR), admins get an in-app notice, a system note goes on the ticket whose mail bounced. Never a ticket
7. **RivetIT:** Has this sender passed the hourly message cap (20 by default)? (security check) → yes: go to step 8; no: go to step 9.
8. **Database:** Held as a mail request, reason Rate limited (stored up to 50 per sender per hour); one alert per sender per alert window (stored data)
9. **RivetIT:** Does the sender's domain enforce DMARC, with no aligned DKIM or SPF pass, or is a DMARC or DKIM key lookup failing? (security check) → yes: go to step 10; no: go to step 11.
10. **Database:** Held as a mail request: Failed authentication, Unauthenticated or DNS error (stored data)
11. **RivetIT:** Passed the checks; goes on to routing (part 2)
