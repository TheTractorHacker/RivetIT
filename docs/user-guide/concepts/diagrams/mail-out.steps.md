1. **RivetIT:** Something needs to send mail: a ticket update, an approval, a report → go to step 2.
2. **Database:** The message waits in the mail queue with its own Message-ID and ticket id (stored data) → go to step 3.
3. **Cron:** The mail queue job runs (every 5 minutes as installed); rows stuck in sending over 10 minutes return to the queue → go to step 4.
4. **RivetIT:** Is the send limit (120 a minute by default) still open? → yes: go to step 5.
5. **RivetIT:** Are the sender and recipient addresses valid, and does the recipient domain have a mail server (MX)? (security check) → no: go to step 6; yes: go to step 7.
6. **RivetIT:** Failed for good: never retried
7. **Email server:** Send through your SMTP server or Google or Microsoft account, marked as automatic mail (outside service) → go to step 8.
8. **RivetIT:** Did the server accept it? → yes: go to step 9; no: go to step 10.
9. **RivetIT:** Marked sent
10. **RivetIT:** Has it failed 5 times? → yes: go to step 12; no: go to step 11.
11. **RivetIT:** Try again after 5, 15, 60 then 240 minutes → go to step 3.
12. **RivetIT:** Gave up: one alert; an admin fixes the cause and uses Resend this email

*Note: No: the rest wait for the next run*
