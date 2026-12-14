# 0089 — Takedowns on a test site by its own jobs are enough

- **Date:** 2026-12-01
- **Issue:** #210
- **Question:** A harmful link made on a test site can only be switched off by that site's own job or by hand on Go2My.Link; the live site cannot. As built, a test site refuses to make or change dynamic codes unless its jobs are running, and live emails Global Admins if one falls behind. Is that enough?
- **Answer (owner):** **Yes, that's enough** (the recommended option).
- **Rules out:** the live site holding test sites' Go2My.Link keys to take their links down itself.
- **Where implemented:** `63d4b91`.
- **Supersedes:** nothing. Approves item 2 of 0087.
