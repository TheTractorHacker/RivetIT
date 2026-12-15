1. **You:** A ticket is created: email, portal, agent, API, schedule or alert. It gets a starting status → go to step 2.
2. **RivetIT:** Is it a catalog request that needs approval? → yes: go to step 3; no: go to step 4.
3. **RivetIT:** Held in Pending Approval or On Hold until every step approves; a rejection closes it → approved: go to step 4.
4. **RivetIT:** An SLA policy sets due times in business hours (none for SLA-exempt categories) → go to step 5.
5. **RivetIT:** Automation rules for new tickets run (email, agent, API and RMM alert tickets; not portal or recurring) → go to step 6.
6. **You:** Work: an agent or rule changes the status; a customer reply moves an unclosed ticket to Open → go to step 7.
7. **RivetIT:** Does the new status pause the SLA clock? → yes: go to step 8; no: go to step 9.
8. **RivetIT:** Clock stops; on resume the due times move later by the time paused → go to step 9.
9. **RivetIT:** Is the status parked? → yes: go to step 10; no: go to step 11.
10. **RivetIT:** Still unresolved but hidden from dashboards, default lists, open counts and alerts. Clock runs unless paused → go to step 11.
11. **RivetIT:** Is it Resolved, Closed, or a status marked Counts as closed? → no: work goes on: go to step 6; yes: go to step 12.
12. **RivetIT:** Is an outtake form unsigned or an outtake worksheet not finalized? (security check) → yes: go to step 13; no: go to step 14.
13. **RivetIT:** Closing is refused until the outtake is complete
14. **RivetIT:** Closed and time-stamped; pending task approvals withdrawn. The Resolve and Close actions email the client with rating links (if client notifications, SMTP and CSAT are on); the status dropdown does not → go to step 15.
15. **Cron:** If unrated, one rating reminder after the set number of days → go to step 16.
16. **You:** Closed. Reopen, or a move to an open status, starts it again
