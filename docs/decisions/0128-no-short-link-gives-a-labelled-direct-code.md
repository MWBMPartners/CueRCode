# 0128 — If no short link can be made, give a clearly labelled direct code

- **Date:** 2026-12-24
- **Issue:** #27 (`.claude/plans/web-link-short-links-plan.md` §9, Q1)
- **Question:** If Go2My.Link cannot make a short link just now (it is down, not set up, the harmful-link check is unavailable, or the day's allowance is used up), what should the person making a web-link QR code get?
- **Answer (owner):** A direct code, clearly labelled (the plan's recommended option (a)).
- **Rules out:** "try again later" with no code at all (option (b)) - the service must not stop making codes whenever Go2My.Link does.
- **Rules in:** the direct code works at once but has no scan count and cannot be taken down or redirected; the API's `short_link` field (`{used, url, reason}`) states why a code is direct, per the plan's §4.
- **Where implemented:** `webLinkDirect()` and `webLinkReasonNote()` in `_functions/fn_web_links.php`; the pause after failures in `go2mylinkIsFailing()`.
- **Supersedes:** nothing.
