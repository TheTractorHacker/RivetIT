1. **RivetIT:** Something happens: a ticket is created, a sign-in fails, a backup ends → go to step 2.
2. **RivetIT:** The event bus names the event and sends it to webhooks and to event rules → webhooks: go to step 3; event rules: go to step 11.
3. **RivetIT:** Is a switched-on webhook subscribed, and does its filter pass? → yes: go to step 4.
4. **Database:** One delivery job is queued for each webhook (5 tries at most) (stored data) → go to step 5.
5. **RivetIT:** Address checked again: public or an allowed internal network, https unless allowed (security check) → no: go to step 6; yes: go to step 7.
6. **RivetIT:** Not sent; the attempt is logged as address not allowed, and the job is retried like any failed delivery → go to step 10.
7. **RivetIT:** Send the signed request: 10 second limit, no redirects → go to step 8.
8. **Receiver:** Did it answer 200 to 299? → yes: go to step 9; no: go to step 10.
9. **RivetIT:** Delivered; the attempt shows under Deliveries
10. **RivetIT:** Tried again after 1, 5, 30 and 120 minutes (5 tries in all), then set aside
11. **RivetIT:** Is automation on, and does a switched-on rule match the event and its conditions? → yes: go to step 12.
12. **Database:** A job is queued for each matching rule (3 tries at most) (stored data) → go to step 13.
13. **RivetIT:** When the job runs: loop guard. Rule not already run in this chain, and chain under 3 rules (security check) → allowed: go to step 14; blocked: go to step 16.
14. **RivetIT:** Under the rule's runs-per-minute limit (30 by default)? (security check) → yes: go to step 15; throttled: go to step 16.
15. **RivetIT:** The action runs; a failing action is tried up to 3 times (1 then 5 minutes) → go to step 16.
16. **Database:** Runs are written to the run log; a rule gone or off by then is skipped without a row, and throttled runs are logged once a minute (stored data)
