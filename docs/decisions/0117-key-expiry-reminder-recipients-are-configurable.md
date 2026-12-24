# 0117 — API key expiry reminders go to the account owner and Global Admins, configurably

- **Date:** 2026-12-24
- **Issue:** #236
- **Question:** Who gets the reminder emails before an API key expires?
- **Answer (owner):** both the account owner and Global Admins, with configurability.
- **Rules out:** fixed recipients or fixed timings in code.
- **Where implemented:** `_functions/fn_api_key_reminders.php`, Step 20 of `_includes/cron/process_email_queue.php`, and Settings > API keys (#236, stage 4 of `.claude/plans/app-accounts-keys-limits-plan.md`).
- **Supersedes:** nothing.
