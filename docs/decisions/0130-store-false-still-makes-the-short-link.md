# 0130 — "store: false" still makes the short link for a web-link code

- **Date:** 2026-12-24
- **Issue:** #27 (`.claude/plans/web-link-short-links-plan.md` §9, Q3)
- **Question:** An app sends `store: false` ("keep nothing") while making a web-link QR code. What then?
- **Answer (owner):** Still link it (the plan's recommended option (a)) - make the short link anyway, keep no picture, and say plainly that the address is kept.
- **Rules out:** quietly falling back to a direct code for `store: false` (option (b)), which would be an easy way round the "every web-link code is shortened" rule (decision 0127).
- **Rules in:** `store: false` keeps its usual meaning for the picture/code record, but never for the link itself, which decision 0127 requires regardless; the app and the end user must be told the destination address is kept even though nothing else was.
- **Where implemented:** `generateQRCode()` in `_functions/fn_qr_generate.php`, and the note `CUERCODE_WEB_LINK_ADDRESS_KEPT_NOTE`.
- **Supersedes:** nothing.
