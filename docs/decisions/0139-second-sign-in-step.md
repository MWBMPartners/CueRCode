# 0139 — Second sign-in step: authenticator app and passkeys

- **Date:** 2026-12-26
- **Issue:** #238 (first filed under #218, the updater, by mistake)
- **Questions and answers (owner, question tool):**
  - Method: **authenticator app and passkeys**, both in the first version, with one-time recovery codes (chosen over the recommended "app first, passkeys later").
  - When Global Admins must have it: **before public launch**; not forced during the alpha test.
  - Members: **may turn it on too**, optional.
  - When to build: **after the weekly limit resets** (15:00 on 2026-12-26, UK time).
- **Unchanged:** file-based admin recovery (0116) must reset the step; ended records are kept and flagged (0120).
- **Where implemented:** `_functions/fn_second_step.php` (rules), `fn_totp.php`, `fn_passkeys.php`, `fn_admin_second_step.php`; the gate is `issueUserSession()` in `fn_auth.php`; pages `/login/second-step/`, `/account/second-step/`, `/admin/second-step/`; command line `_includes/cli/second_step.php`; upgrade `0072_second_sign_in_step`; setting `admin_second_step_required` (off). Plan: `.claude/plans/second-sign-in-step-plan.md`. Tests: `tests/test_second_step.php`, `second_step_real_mysql.php`, `second_step_http_real_mysql.php`.
- **Choices made while building (Claude's, for the owner to see; each can be changed):**
  1. A **password reset keeps the step and the passkeys**. This changes decision 0013 for passkeys only: here a passkey is never a way in by itself, and removing it would let whoever reads the mailbox past the step.
  2. The **emergency recovery file and the command line turn the step off**, passkeys and recovery codes included. A Global Admin then sets it up again.
  3. The switch that requires it for Global Admins can be turned on **only by an admin who has the step and unused recovery codes**, on the live site only. A Global Admin without the step is then sent to set it up, never locked out.
  4. A Global Admin can turn the step off for a **member** who lost everything (with a reason, a fresh password and an email to the member), but **never for another Global Admin** on the website.
  5. Wrong app codes: a wait of 15 minutes from the 5th in a row, an hour from the 10th, a day from the 20th. Passkeys and recovery codes keep working meanwhile.
  6. The step is asked for **at every sign-in**; there is no "remember this device". API keys are not affected. Passkeys do not replace the password.
  7. Passkeys belong to one website name, so one made on the live site does not work on a test site. App codes and recovery codes work on every copy.
- **Supersedes:** nothing.
