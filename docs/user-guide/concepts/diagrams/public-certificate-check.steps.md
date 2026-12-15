The check is public: it needs no account. Only name, course, dates, certificate number and status can ever be shown.

1. **You:** Scan the QR code; the browser opens /verify/ with the code, no sign-in → go to step 2.
2. **RivetIT:** Is it a plain page request (GET or HEAD)? (security check) → yes: go to step 3; no: go to step 11.
3. **RivetIT:** Under the limit: 240 a minute overall, 20 a minute per visitor? Checked before any database query (security check) → yes: go to step 4; no: go to step 12.
4. **Database:** Is the Training module on? → yes: go to step 5; no: go to step 13.
5. **RivetIT:** Is the code exactly 24 allowed characters? No record is looked up if not (security check) → yes: go to step 6; no: go to step 14.
6. **Database:** Is Answer certificate checks switched on? → yes: go to step 7; no: go to step 13.
7. **Database:** Look up the record by the hash of the code (the code itself is not stored) (stored data) → found: go to step 8; no record: go to step 14.
8. **RivetIT:** Do this certificate's own rows (token, completion and void, if any) still match their stored fingerprints, and are none missing? (security check) → yes: go to step 9; no: go to step 15.
9. **RivetIT:** Work out the status from dates, whether it was voided and whether a newer course version requires retraining → go to step 10.
10. **RivetIT:** Shows Valid, Expiring soon, Expired or Revoked with name, course, dates and number only
11. **RivetIT:** Refused with 405 (method not allowed)
12. **RivetIT:** Try again shortly (429, with a wait time)
13. **RivetIT:** Not available (503): checks or Training off, a database or lookup error, or the Training code missing
14. **RivetIT:** Not found (404): no details shown (also when the record is not for a training course)
15. **RivetIT:** Not available (503); administrators are alerted once a day

*Note: The page starts no session, sets no cookie and runs no JavaScript*
