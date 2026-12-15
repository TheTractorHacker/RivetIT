1. **You:** Choose password, Microsoft Entra, company SSO or Odoo on the sign-in page → SSO: go to step 2; password: go to step 3.
2. **Identity provider:** SSO only: the provider confirms who you are and returns to RivetIT (outside service) → go to step 3.
3. **RivetIT:** Is the Department Portal switched on? (security check) → no: go to step 5; yes: go to step 4.
4. **RivetIT:** Find an active login set to this sign-in method in a live department (the contact check is made on the first page; for Odoo the employee must also be active and the department status Active) (security check) → none found: go to step 5; password login: go to step 6; SSO login: go to step 7.
5. **RivetIT:** Refused with a general message; the failure is logged
6. **You:** Password logins with two-factor: 6-digit code, 5 tries within 5 minutes (security check) → code ok, or none set: go to step 7.
7. **RivetIT:** Start a portal session with its own idle and maximum-length clocks → go to step 8.
8. **RivetIT:** Two-factor required but not set up? (security check) → yes: go to step 9; no: go to step 10.
9. **RivetIT:** Only the profile page opens until you set it up → go to step 10.
10. **RivetIT:** Every page: login, contact and department still active, portal still on (security check) → no: go to step 14; yes: go to step 11.
11. **RivetIT:** Primary or technical contact of the department? → yes: go to step 12; no: go to step 13.
12. **RivetIT:** Your own requests and devices, plus the department's tickets, assets, contacts and documents
13. **RivetIT:** Your own requests and devices only
14. **RivetIT:** Session ended; you sign in again
