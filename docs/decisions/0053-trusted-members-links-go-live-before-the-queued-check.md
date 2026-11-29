# 0053 — Trusted members' links go live while others wait for a queued check

- **Date:** 2026-11-29
- **Question (plain words):** While an address waits in the check queue, should the member's code already work? Then: how does a member become trusted, and how many failed links before trust is reviewed?
- **Answer (owner):** **"\"Verified\" / Trusted userd/members/organisations have their links live immediately whilst others have to wait for approval. A verified user/organisation is stayed in check unless links fail (x amount), then the org/user's verification status needs to be reviewed"**. Follow-up answers: becoming trusted is **both, built in stages** (a Global Admin grants it for the first launch; automatic earning is recorded as a later item); **3 failures pause** trusted status until reviewed.
- **Rules out:** unchecked links of untrusted members going live; trust that is never reviewed after repeated failures.
- **Implemented in:** not yet built. Lead reading, adjustable by a Global Admin: failures counted within 30 days (as the option described); organisations are not built, so trust applies to individuals for now.
- **Supersedes:** nothing. For trusted members only, it allows a link to be live before its queued check, which narrows 0029 ("never without a check": it is still checked, later).
- **Issue:** #185.
