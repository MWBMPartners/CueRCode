# 0127 — Every web-link QR code goes through a Go2My.Link short link

- **Date:** 2026-12-24
- **Issue:** #225, #27
- **Question:** `.claude/plans/app-integration-plan.md` §5, Q1 asked what Go2My.Link should use CueRCode for. The owner's first reply turned the question round: it is the other way about - CueRCode uses Go2My.Link, when creating a QR code for a web link. The follow-up question asked exactly which codes that covers, since a short link means Go2My.Link sees each scan (a privacy point).
- **Answer (owner):** Every web-link QR code (not only editable/dynamic ones, and not left to the person making the code). This is the premise written up in full in `.claude/plans/web-link-short-links-plan.md` ("Plan: every web-link QR code goes through a Go2My.Link short link"); its §9 records the owner's further answers on how it works (decisions 0128-0133).
- **Rules out:** Go2My.Link calling CueRCode to draw its own short links' QR codes (the relationship stays one-way, CueRCode → Go2My.Link, for this); restricting short links to only editable/dynamic codes; letting the person making the code opt out per code.
- **Rules in:** a web-link code becomes a dynamic code nobody can edit (same safety checks as an editable dynamic code), per `web-link-short-links-plan.md` §1; some content still stays direct regardless (product/GS1, WhatsApp, Zoom and anything else that is not a plain web address - decision 0131) and some addresses cannot be shortened at all (Go2My.Link's own refusals, harmful addresses, other companies' short links, over-length addresses - see the plan's §3).
- **Where implemented:** `_functions/fn_web_links.php`, switch `web_links_enabled` (off by default); `tests/integration/web_links_real_mysql.php`.
- **Supersedes:** nothing; narrows the open question in `app-integration-plan.md` §5 Q1 (no longer "no written use" - the use is written up in `web-link-short-links-plan.md`).
