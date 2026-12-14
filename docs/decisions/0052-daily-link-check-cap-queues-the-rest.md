# 0052 — A daily cap on link-safety checks; the rest are queued and checked later

- **Date:** 2026-11-29
- **Question (plain words):** Google's link check is free up to a monthly limit, then charged. Should CueRCode limit checks per day, and what happens at the limit?
- **Answer (owner):** **"Global admin configurable, but default to the recommended 3000/day. Once a limit is reached, queue unchecked urls and run them once the daily cap resets, so all are checked, even if delayed".**
- **Rules out:** no cap; refusing new or changed destinations merely because the cap is reached; leaving a queued address unchecked for ever.
- **Implemented in:** not yet built. The lead reads this as: a destination queued at the cap must not go live unchecked unless the owner says otherwise (question to follow).
- **Supersedes:** nothing. It must be reconciled with 0029 (no running without a safety check).
- **Issue:** #185.
