1. **Staff:** Send a ticket e-mail, share an item, ask for an approval, an equipment form or a CSV report → go to step 2.
2. **Database:** A random secret is stored with the record (shared items and reports can expire) (stored data) → go to step 3.
3. **Email server:** The link is e-mailed to the recipient (outside service) → go to step 4.
4. **Recipient:** Opens the link in a browser; no sign-in → go to step 5.
5. **RivetIT:** Does the secret match exactly one record? (security check) → no: go to step 6; yes: go to step 7.
6. **RivetIT:** A plain error page; nothing is shown
7. **RivetIT:** Shared items: active, not expired, under the view limit? Reports: not expired. (security check) → no: go to step 6; yes: go to step 8.
8. **RivetIT:** Which kind of link? → ticket: go to step 9; approval: go to step 10; form: go to step 11; shared item, report: go to step 12.
9. **Recipient:** Ticket link: read public replies; reopen, close or rate depending on ticket state
10. **RivetIT:** Approval link: must be that recipient's key and still pending; one answer only (security check) → accepted: go to step 13; refused: go to step 14.
11. **Recipient:** Equipment form or worksheet: sign once → go to step 13.
12. **Recipient:** Shared document, file or login, or a report file: view or download
13. **Database:** Answer recorded; an approval notes the guest link and address
14. **RivetIT:** The page says the approval cannot be answered from this link and offers no Approve button
