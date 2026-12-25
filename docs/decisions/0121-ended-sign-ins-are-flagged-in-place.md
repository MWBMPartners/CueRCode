# 0121 — Ended sign-ins and passkeys are flagged where they are

- **Date:** 2026-12-24
- **Issue:** #237
- **Question:** "For the new keep-records rule: a removed Google/Microsoft sign-in link or passkey can't safely stay flagged where it is, because an older copy of the site would still let it sign in. Where should ended ones go?"
- **Answer (owner):** "there is no older copy of the site in use at this point"
- **What follows (Claude's reading):** So they are flagged where they are, not moved to a separate list. Every check that reads them must refuse an ended one, and refuse when it cannot tell.
- **Rules out:** a separate "ended sign-ins" table; an older version of the program running beside one that flags sign-ins.
- **Lead's choices when building it (2026-12-25; the owner may overrule):** the identity in an ended record is replaced by `ended:<number>:<fingerprint>`, so that no version of the site can find it, with or without upgrade 0063; the tokens and the passkey's key go at once; the identity can then be linked to another account, as before; linking the same provider again uses the same record again (one per account and provider), so the dates of the earlier link are then only in the activity log. Erasing the account also takes the fingerprint and the passkey's name.
- **Where implemented:** stage 2 (columns and refusing) and stage 4 (`recordEndSignInsSql()` and `recordForgetSignIns()` in `_functions/fn_record_keeping.php`, `oauthReuseEndedLink()` in `_functions/fn_oauth.php`) of `.claude/plans/keep-records-plan.md`.
- **Supersedes:** the plan's recommendation in its question 1 and stage 4.
