# 0109 — Unsaved codes of account holders and apps are kept 30 days unless they choose otherwise

- **Date:** 2026-12-23
- **Issue:** #232
- **Question:** How long is an unsaved code of an account holder or app kept if they choose nothing?
- **Answer (owner):** 30 days, with a clear Save button.
- **Rules out:** keeping them until deleted by default.
- **Where implemented:** `_functions/fn_code_retention.php` (#232): the 30 days (a Global Admin setting) and the deletion. The clear Save button: "Codes you have not saved" on the account page, and beside Save on the generator page, which says until when an unsaved code is kept.
- **Note (2026-12-25, #237, decision 0120):** what is in the code and its picture go; a bare record with its dates stays.
- **Supersedes:** nothing.
