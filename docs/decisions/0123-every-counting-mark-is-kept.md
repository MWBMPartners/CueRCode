# 0123 — Every short-lived counting mark is kept

- **Date:** 2026-12-24
- **Issue:** #237
- **Question:** "Some short-lived marks exist only to count attempts or stop repeats, and outsiders can create most of them. Must every one be kept?"
- **Answer (owner):** "Keep every mark"
- **What follows (Claude's reading):** Personal parts (addresses and their fingerprints) are still emptied when their time is up. The risk that outsiders fill the database was put to the owner: about 200 bytes a mark.
- **Rules out:** daily totals in place of the marks.
- **Lead's choices when building it (2026-12-25; the owner may overrule):** API-call marks lose the internet address after 24 hours and marks of the no-JavaScript forms lose the address and the email fingerprint after 2 days (the times they used to be deleted), by a chance clean-up and once a day. The human-check and Go2My.Link marks hold nothing about a person and stay as they are.
- **Where implemented:** stage 5 of `.claude/plans/keep-records-plan.md`: `recordKeepingTasks()` and `recordMarksTidyNowAndThen()` in `_functions/fn_record_keeping.php`.
- **Supersedes:** the plan's recommendation in its question 2.
