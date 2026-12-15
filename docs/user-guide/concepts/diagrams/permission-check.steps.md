A department is called a client in the code. Steps 6 to 14 are the checks that apply: each page calls the level check and the department check separately, in the order that page chooses, and both must pass. The module switch is checked by menus and by some module pages, not inside the level lookup; do not rely on it as an access control.

1. **You:** Open a staff page or submit a form → go to step 2.
2. **RivetIT:** Is the session valid and the login an active, unarchived staff account? (security check) → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Sent to the sign-in page
4. **RivetIT:** Module-only login asking for a page outside its allowed list? (landing pages go to its home) (security check) → yes: go to step 5; no: go to step 6.
5. **RivetIT:** 403 page, or a landing page redirects to the login's home
6. **RivetIT:** Does the role have Admin access? → yes: go to step 7; no: go to step 8.
7. **RivetIT:** Level is Full (3) for every module → go to step 11.
8. **Database:** Look up the role's level for this module; no row means None (0) (stored data) → go to step 9.
9. **RivetIT:** Is the level at least what this page or action needs? (security check) → no: go to step 10; yes: go to step 11.
10. **RivetIT:** 403 page names the access needed
11. **RivetIT:** Optional module: is it switched on in Settings, Modules? (only some pages check; Training checks before the level) → no: go to step 12; yes: go to step 13.
12. **RivetIT:** Menu entry hidden; a page that checks says the module is off
13. **RivetIT:** Does the record belong to a department? Is the user an admin? → no department, or admin: go to step 16; department, not admin: go to step 14.
14. **RivetIT:** Does the user have department ticks, and is this department ticked? (security check) → no ticks, or ticked: go to step 16; ticks, not this one: go to step 15.
15. **RivetIT:** Access Denied, back to the department list, and the denial is logged
16. **RivetIT:** Allowed
