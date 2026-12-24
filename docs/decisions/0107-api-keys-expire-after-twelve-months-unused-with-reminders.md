# 0107 — API keys expire 12 months after last use, with a 7-day overlap on replacement and email reminders

- **Date:** 2026-12-23
- **Issue:** #225
- **Question:** How long should an API key last?
- **Answer (owner):** 12 months plus a 7-day overlap. The 12 months is rolling and restarts each time the key is used. The expiry is clearly visible to an admin, and reminder emails warn before it. May be revised later. Known consequence: a key in constant use, including a stolen one, never expires by itself.
- **Rules out:** keys with no expiry; a fixed 12-month life regardless of use.
- **Where implemented:** expiry and overlap: upgrade `0060`, `_functions/fn_api_key_expiry.php` (#236, stage 3 of `.claude/plans/app-accounts-keys-limits-plan.md`). The admin key list is `/admin/api-keys/` and the reminder emails are `_functions/fn_api_key_reminders.php` (stage 4).
- **Supersedes:** nothing.
