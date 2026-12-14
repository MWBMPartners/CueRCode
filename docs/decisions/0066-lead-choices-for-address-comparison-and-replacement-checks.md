# 0066 — Lead choices made while fixing the address comparison and replacement checks

- **Date:** 2026-11-30
- **Issue:** #196
- **Question:** How should the details that decisions 0056–0063 did not settle work?
- **Answer (lead; the owner has not approved these and may overrule any of them):**
  1. `/menu/` and `/menu` are one address. A new spelling of the address in use now is never an undo; going back to an earlier address under any spelling is.
  2. If a harmful earlier address was replaced and the newer one cannot be checked at once, the newer one stays live (as 0053, 0058 and 0061), goes first in the queue, and administrators are told it is not yet checked.
  3. That replacement check uses the shared checks, not the member's own allowance.
  4. A change refused as harmful, refused by the link service or hit by a database fault gives its daily count back; one that reached the link service, or may have, stays counted.
  5. The limit on live-but-unchecked links is per trusted member (20 each), not site-wide.
- **Where implemented:** `611a02b`, `7ef5d83`, `0069d98`, `e97fbcc`.
- **Supersedes:** nothing.
