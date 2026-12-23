# 0109 — Unsaved codes of account holders and apps are kept 30 days unless they choose otherwise

- **Date:** 2026-12-23
- **Issue:** #232
- **Question:** How long is an unsaved code of an account holder or app kept if they choose nothing?
- **Answer (owner):** 30 days, with a clear Save button.
- **Rules out:** keeping them until deleted by default.
- **Where implemented:** `_functions/fn_code_retention.php` (#232): the 30 days (a Global Admin setting) and the deletion. The clearer Save button: not yet (stage 6 of the plan).
- **Supersedes:** nothing.
