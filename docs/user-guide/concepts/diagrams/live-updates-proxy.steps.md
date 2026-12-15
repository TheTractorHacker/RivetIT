The same shape applies to the chat and notification streams, which word the error message their own way ("Live chat unavailable", "Live notifications unavailable"). The stream is short on purpose: it ends after 45 or 60 seconds and the browser reconnects.

1. **Browser:** A ticket page opens an event stream to RivetIT → go to step 2.
2. **RivetIT:** Can it reach Redis? → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Sends an error event ("Live updates unavailable") with HTTP 200 and ends the stream; the browser keeps retrying every few seconds
4. **RivetIT:** Does this person already hold 6 open streams? (security check) → yes: go to step 5; no: go to step 6.
5. **RivetIT:** Refuses with 429 and Retry-After 15; the browser does not retry on its own
6. **RivetIT:** Subscribes to the ticket channel in Redis and asks proxies not to buffer → go to step 7.
7. **RivetIT:** Sends each update at once, and a heartbeat every 15 seconds when quiet → go to step 8.
8. **Reverse proxy:** Is response buffering off for this address? → no: go to step 9; yes: go to step 10.
9. **Reverse proxy:** Holds the data back: the page shows nothing new
10. **Browser:** Updates arrive as they happen → go to step 11.
11. **RivetIT:** Ends the stream after 45 seconds (60 for chat and notifications) → go to step 12.
12. **Browser:** The browser reconnects automatically (built-in EventSource retry)
