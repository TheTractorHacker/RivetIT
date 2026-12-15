1. **Slack / Microsoft:** Sends a request to a public RivetIT address (outside service) → go to step 2.
2. **RivetIT:** Is it a POST within the size limit? → no: go to step 3; yes: go to step 4.
3. **RivetIT:** Refuse: 405 (not POST) or 413 (too large)
4. **RivetIT:** Slack: signature and 5-minute timestamp. Teams bot: Bot Framework token. Relay: shared token (security check) → fails: go to step 5; passes: go to step 6.
5. **RivetIT:** Answer 401 with no detail; nothing changes
6. **RivetIT:** Has this exact request or event been handled before? (security check) → new: go to step 7; repeat: go to step 8.
7. **Database:** Remember each handled request for 10 minutes (stored data) → go to step 9.
8. **RivetIT:** Answer already handled (commands, buttons, relay) or ignore (Slack events)
9. **RivetIT:** Is this feature switched on in Chat, and is the workspace or tenant allowed? → no: go to step 10; yes: go to step 11.
10. **RivetIT:** Commands and buttons: private reply that it is off or not allowed. Slack events and Teams bot: ignored, no reply
11. **RivetIT:** Does the chat user map to one active person with rights on the ticket? (security check) → not linked: go to step 12; no rights: go to step 13; yes: go to step 14.
12. **RivetIT:** Reply that the account is not linked; nothing changes
13. **RivetIT:** Reply that the role does not allow it; nothing changes
14. **RivetIT:** Do the action as that person and write the audit entry
