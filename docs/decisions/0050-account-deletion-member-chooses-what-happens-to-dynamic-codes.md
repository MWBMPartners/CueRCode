# 0050 — A member deleting their account chooses what happens to their dynamic codes, as in Go2My.Link

- **Date:** 2026-11-29
- **Question (plain words):** If a member deletes their account, their dynamic codes currently keep forwarding people with nobody able to change them. What should happen?
- **Answer (owner):** **"As with go2my.link, let the user choose".** Go2My.Link's recorded behaviour (its decisions D-017 and D-021 of 2026-11-28, read in its `feat/2026-09-21-linkspage-and-sweep` branch and its issue 246): **switched off by default**; the person may instead keep them working **for 30 days, 90 days, 1 year, or for ever**. One choice covers all their codes. D-022 there (organisation links stay with the organisation) does not apply: CueRCode organisations are not built.
- **Rules out:** codes silently staying on after deletion; offering only one outcome.
- **Implemented in:** not yet built. A code suspended for abuse stays suspended whatever the choice (lead).
- **Supersedes:** nothing.
- **Issue:** #184.
