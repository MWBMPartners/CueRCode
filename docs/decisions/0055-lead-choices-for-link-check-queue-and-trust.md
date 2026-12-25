# 0055 — Lead choices made while building the link-check queue, trusted members and round-ten fixes

- **Date:** 2026-11-29
- **Issues:** #185, #186
- **Question:** How should the details that decisions 0048 and 0051–0053 did not settle work?
- **Answer (lead; the owner has not approved these and may overrule any of them):**
  1. When the link-checking service is down, an ordinary member's new or changed link waits (it no longer goes live unchecked). A trusted member's link still goes live first.
  2. The daily check limit is split into two fixed shares, new or changed links and the daily re-check of codes in use (50% each, adjustable). Neither lends unused checks to the other. Left-over re-checks go first the next day.
  3. A trusted member may have at most 20 links live but not yet checked (adjustable); after that their links wait like everyone else's.
  4. A "failed link" for trust is any destination of theirs that the service lists as harmful, at creation, change, while waiting or at a daily re-check. An admin lifting a suspension never counts against the member.
  5. When an admin lifts a suspension and the check cannot be made at once, the lift goes ahead and the check waits in the queue.
  6. Upgrade 0012 adds the new short-link entries to a saved list even if an admin has edited it; it removes nothing.
  7. Published test keys for the human check never let dynamic codes be switched on at the live site (allowed on alpha and beta), and a pass made with them never counts towards a suspension.
  8. Reports about real codes have no site-wide hourly limit; the per-address and per-network limits remain.
  9. Dark-mode link colours were lightened across the whole site to meet the contrast standard.
  10. Deleting an account deletes the member's trust record and cancels waiting checks. "Download my data" leaves out the admin's suspension wording and anything about reporters or scanners.
- **Rules out:** letting an unchecked link from an untrusted member go live for any reason.
- **Not covered here:** what happens when a trusted member's earlier link fails its check after they have changed the destination (put to the owner separately).
- **Where implemented:** `0585ca5`, `0a89314`, `0e7627f`.
- **Note (2026-12-25, #237, decision 0120):** item 10 is replaced: the trust record is kept, marked removed and without its reason, and cancelled checks are kept without the address.
- **Supersedes:** nothing.
