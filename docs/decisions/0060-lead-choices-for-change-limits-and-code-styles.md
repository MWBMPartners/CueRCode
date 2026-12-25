# 0060 — Lead choices made while building the change limits, the check queue fixes and the drawing fixes

- **Date:** 2026-11-29
- **Issues:** #193, #194
- **Question:** How should the details that decisions 0056–0059 did not settle work?
- **Answer (lead; the owner has not approved these and may overrule any of them):**
  1. The limit of 10 changes a day per code counts new addresses and switching on. Switching a code off is never limited.
  2. During a cooling-off a code can still be switched off, so its owner can always stop it. The third undo is made, then the cooling-off starts. Ending a cooling-off early also resets the undo count.
  3. 20% of the day's checks for new links is kept for links already waiting; finished waiting-list entries are deleted after 7 days (since 2026-12-25 only their address is removed, and the entry is kept: decisions 0120 and 0136). Both are admin settings.
  4. Corner-marker shapes that two software readers could not read (fully round, extra-rounded, diamond) are drawn as gently rounded shapes, and the page says so.
  5. A logo is drawn at most 35% wide, with less white space round it above 30%.
- **Differs from an earlier answer:** item 2 is looser than the wording put with 0059 ("cannot be changed at all"): switching off is allowed. It is put to the owner.
- **Where implemented:** `c1020d8`, `84690fd`, `b0c81ea`, `9844165`.
- **Supersedes:** nothing.
