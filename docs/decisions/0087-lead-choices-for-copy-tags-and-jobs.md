# 0087 — Lead choices made while building per-site record tags and scheduled jobs

- **Date:** 2026-12-01
- **Issue:** #210
- **Question:** How should the details that decisions 0071–0086 did not settle work?
- **Answer (lead; the owner has not approved these and may overrule any of them):**
  1. A test site refuses to make a dynamic code, point one somewhere new or switch one on unless its own every-minute job ran in the last 10 minutes and its daily job in the last 26 hours. Switching off always works.
  2. The live daily job also re-checks a test site's code whose own re-check is 48 hours overdue and suspends a harmful one in the database; it emails the Global Admins about a test site's overdue takedowns, switch-offs, checks or stopped jobs. The link itself can only be taken down by that site's own job or by hand on Go2My.Link.
  3. CueRCode's own automatic suspension works on a test site (0078 still refuses an administrator's suspension there for real members).
  4. Before upgrade 0042 a test site writes log lines without a site tag.
  5. A code made on one site can be changed only there; live may suspend it but only its own site can lift that.
  6. The time limits in 1 and 2 are to become Global Admin settings.
- **Where implemented:** `e0455dd`, `63d4b91`; item 6 not yet built.
- **Supersedes:** nothing.
