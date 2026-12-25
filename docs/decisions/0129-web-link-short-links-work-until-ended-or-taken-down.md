# 0129 — A web-link short link keeps working until ended or taken down

- **Date:** 2026-12-24
- **Issue:** #27 (`.claude/plans/web-link-short-links-plan.md` §9, Q2)
- **Question:** CueRCode deletes an unsaved code's picture and record after 30 days (decision 0108), but a printed code outlives that. How long should a web-link code's short link keep working?
- **Answer (owner):** Until ended (the plan's recommended option (a)) - until someone ends it, or it is taken down, not a fixed time.
- **Rules out:** a fixed keeping time for the link itself that would stop a printed poster working after 30 days (option (b)).
- **Rules in:** the link and its address are kept even after the 30-day code-record deletion (decision 0108) so a printed code does not die; the privacy page must say so (`web-link-short-links-plan.md` §6).
- **Where implemented:** links are ended only by `webLinkEnd()` and `webLinkEndErased()` in `_functions/fn_web_links.php` (deleting the code and asking for it, the stop code, erasing the account); privacy page section 7 says so; `tests/integration/web_link_erasure_real_mysql.php`. An account cannot yet end the link of a code that is already deleted, except by erasing the account or asking us.
- **Supersedes:** nothing; this is the web-link case alongside the existing 30-day code/picture rule (0108), which is unaffected.
