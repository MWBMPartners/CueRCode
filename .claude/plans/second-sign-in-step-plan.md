# Second sign-in step: build plan

- **Date:** 2026-12-26. **Status:** all five stages built the same day; independent review owed. **Issue:** #238. **Decision:** 0139 (authenticator app AND passkeys, one-time recovery codes; Global Admins must have it before public launch, not forced in alpha; members may turn it on). Plan item 3.1 / S8 of `first-party-integration-plan.md`.
- **Upgrade:** `0072_second_sign_in_step` (only adds). Until it is applied everything works as today and nobody can turn the step on.

## How it works (the choices)

1. **One gate for every sign-in route.** Password, Google/Microsoft, the emailed link, the website's own JSON sign-in and the sign-in after emergency recovery all make a session through `issueUserSession()`. When the account has the step on, that function makes NO session: it only remembers, for 10 minutes, that the first half was right. The session is written after the second half.
2. **A second lock behind it.** The session records when the step was passed. `currentUser()` refuses any session of an account with the step on that has not passed it. So turning it on ends every other sign-in, and a route somebody adds later cannot slip past.
3. **A passkey is a second step here, not a way in without a password.** Keeping one after a password reset therefore gives nobody access.
4. **A password reset keeps the step** (and passkeys, once upgrade 0072 is applied). An account still waiting for its address to be confirmed has no step; anything found there is ended (decision 0013).
5. **Wrong codes count for the account, in the database**: 5 in a row lock app codes for 15 minutes, 10 for an hour, 20 for a day, each further wrong one locks again. Recovery codes (80 random bits) and passkeys cannot be guessed and are not locked, so a stranger who knows the password cannot lock the owner out. Also 10 wrong tries for one password entry, and 30 an hour from one visitor address. The owner is emailed.
6. **Codes work once.** The time-step of the last app code is stored and only a later one is accepted, decided while the account row is locked. A recovery code is used up by one statement.
7. **Secrets:** the app's secret is encrypted (AES-256-GCM, own salt). Recovery codes are stored only as fingerprints that do not depend on the site key, so they still work if that key is lost. A secret that cannot be read never switches the step off.
8. **Own code, no library** (decision 0011 not needed): authenticator codes (RFC 4226, RFC 6238) and passkey checks (WebAuthn, ES256 and RS256), tested with the published test values. The set-up picture is drawn by our own QR library.
9. **Passkeys belong to one web address.** One made on the live site is not offered on a test site with another address; the app and recovery codes work on both, because the accounts are shared.
10. **"Global Admins must have it"** is a setting (`admin_second_step_required`), off, the same on every copy, changed on live only. It can be switched on only by an admin whose own step is on with recovery codes left. An admin without the step is then sent to set it up; no admin page opens first.
11. **Ways back in:** recovery codes; the recovery file (0116), which switches the step off for that account; `php _includes/cli/second_step.php` where there is a command line; for members, a Global Admin after checking who they are (`/admin/second-step/`; never for a Global Admin's account).
12. **Kept, not deleted** (0120): ended apps, codes and passkeys stay as dated records without their secret.

## Stages and acceptance

| Stage | What | Done when |
|---|---|---|
| 1 | Upgrade 0072; the code engines; the gate and the second lock | Published test values pass; on a real database: no session without the step on any route, a code works once (also at the same moment), wrong ones lock, works as today before 0072 |
| 2 | `/login/second-step/` and every sign-in route sent there | Each route tested over HTTP; works without JavaScript (app and recovery codes) |
| 3 | `/account/second-step/`: turn on, add, remove, new recovery codes; download, erasure, privacy page, emails | Password (and a code) asked before a change; browser check with a virtual authenticator |
| 4 | Admin gate and setting; recovery file; command line; helping a locked-out member | With the setting on, no admin page and no admin form opens without the step; the setting refuses to lock its own admin out; the recovery file gets an admin back in |
| 5 | Documents, full test run, screen widths, light and dark | Unit suite with only the 5 known failures; polish check 0 problems |

## Not in this build

Signing in with a passkey alone; "remember this device"; a second step on API keys (they are not sign-ins); text-message codes.
