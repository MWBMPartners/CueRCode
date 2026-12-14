# 0056 — Trusted members: checking, and an earlier link that fails after it was replaced

- **Date:** 2026-11-29
- **Issue:** #185
- **Question:** A trusted member's web links go live straight away and are checked for danger later. Suppose the member changes their code to a new address before the first one has been checked, the first one then turns out to be dangerous, and the new one passes its check. What should happen to the code?
- **Answer (owner, in their own words):** "A trusted member's web links should still be checked for security/validity, but if the quota for checking has been reached for the day, then they go live immediately, even though check is still to to be checked once quota resets. Having said that, with this scenario if the first URL is dangerous but has subsequently been replaced by a safe second, then the safe second stays active, but the users account should be "flagged"/"warned" and admins/global admins notified to suggest manual review of member (even if the 3-strikes policy hasnt been reached. 3-strikes is only for automatic initiation/trigger for re-verification/re-review of user)"
- **What this means:**
  1. A trusted member's link is checked straight away when the day's allowance permits. It goes live before its check only when the allowance is used up, and is still checked afterwards.
  2. If a dangerous earlier address has already been replaced by a safe one, the code stays working with the safe address.
  3. The member's account is flagged and the member warned, and administrators and Global Admins are told, suggesting a manual review, even when the three-failure count has not been reached.
  4. The three-failure count only decides when a re-review starts automatically.
- **Rules out:** suspending the code in that scenario; waiting for three failures before any person is told.
- **Not stated by the owner:** what happens to a trusted member's link when the checking service is down rather than the allowance used up (decision 0055 item 1).
- **Where implemented:** not yet built.
- **Supersedes:** the part of the behaviour built in `0a89314` that suspended the code in this scenario. Decisions 0053 and 0055 otherwise stand.
