# 0133 — Go2My.Link keeps scanners' full data for QR scans too; its wording is to be corrected

- **Date:** 2026-12-24
- **Issue:** #27 (`.claude/plans/web-link-short-links-plan.md` §9, Q6)
- **Question:** Go2My.Link keeps every scanner's full internet address, browser name and previous page for ever (its own decision D-065), but its published wording says 90 days - the two disagree. What should happen for QR scans made through a CueRCode-created short link?
- **Answer (owner):** Keep (everything, for ever, as Go2My.Link already does), and fix the wording - the plan's option (b), not its recommended option (a) (which would have blanked the internet address and browser name after 90 days for QR scans specifically).
- **Rules out:** building a QR-scan-only 90-day blanking step in Go2My.Link to match today's wording (the plan's recommended option (a)).
- **Rules in:** Go2My.Link's privacy wording is corrected to say what it actually does (keeps this data without an end date); this is a legal review point (issue #38) and the data protection risk assessment must cover it before web-link short links, which multiply how many scans carry this data, go live.
- **Where implemented:** CueRCode's own privacy page, section 5.4, says what is recorded and that it has no end date. Go2My.Link's own wording is changed in its repository, not here.
- **Supersedes:** nothing.
