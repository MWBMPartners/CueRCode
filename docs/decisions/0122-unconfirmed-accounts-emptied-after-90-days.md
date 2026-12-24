# 0122 — Unconfirmed accounts lose their email address after 90 days

- **Date:** 2026-12-24
- **Issue:** #237
- **Question:** "People who register but never confirm their email address currently stay for ever. When should their email address be emptied (the record itself stays)?"
- **Answer (owner):** "After 90 days (Recommended)"
- **What follows (Claude's reading):** Counted from sign-up; the number can be changed by a Global Admin.
- **Rules out:** keeping an unconfirmed address with no limit.
- **Where implemented:** `_functions/fn_record_keeping.php`, upgrade `0062`, setting `unconfirmed_account_keep_days`.
- **Supersedes:** nothing.
