1. **RivetIT:** A message that passed the checks in part 1 → go to step 2.
2. **RivetIT:** Does it match a ticket: answers our mail, has a [PREFIX-123] tag, or subject 95% like a recent ticket? → yes: go to step 3; no: go to step 8.
3. **RivetIT:** Is that ticket in the status named Closed? → yes: go to step 4; no: go to step 5.
4. **RivetIT:** Not added. Agents are told; a known sender is asked to raise a new ticket
5. **RivetIT:** Is the sender the ticket's contact, or another contact of its department? (security check) → no: go to step 6; yes: go to step 7.
6. **Database:** Held as a mail request, reason Not the ticket contact (stored data)
7. **RivetIT:** Reply added to the ticket; ticket moves to Open
8. **RivetIT:** Does the sender's address exactly equal a contact of a department? (security check) → yes: go to step 9; no: go to step 10.
9. **RivetIT:** New ticket for that contact
10. **RivetIT:** Is the domain on the Mail domain routing list for a department (and not a public mail provider)? (security check) → yes: go to step 11; no: go to step 12.
11. **RivetIT:** New contact created and new ticket filed in that department
12. **RivetIT:** Does this mailbox queue unknown senders as Requests? → yes: go to step 13; no: go to step 14.
13. **Database:** Held as a mail request, reason Unknown sender (or Sender not verified) (stored data)
14. **RivetIT:** Left flagged and unread in the inbox; after 3 failed polls it is marked read and listed under Quarantined mail
