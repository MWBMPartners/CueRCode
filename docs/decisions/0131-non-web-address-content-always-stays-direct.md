# 0131 — Product (GS1), WhatsApp, Zoom and every other non-web-address content stays direct

- **Date:** 2026-12-24
- **Issue:** #27 (`.claude/plans/web-link-short-links-plan.md` §9, Q4)
- **Question:** Should product (GS1 Digital Link), WhatsApp and Zoom codes stay direct rather than being shortened through Go2My.Link?
- **Answer (owner, in full):** "QR codes/barcodes as a whole are not just used for web links/web address. All three. Anything that's not a regular, standard web address, should not be shortened by Go2My.link." - i.e. yes to all three named types, generalised: shortening is for a plain web address only.
- **Rules out:** shortening only product codes and leaving WhatsApp/Zoom direct, or shortening any kind of content besides an ordinary http(s) web address.
- **Rules in:** the plan's §3 table already lists product codes (the address itself carries the product number), WhatsApp and Zoom (they carry a phone number/message or a meeting passcode) and contact, Wi-Fi, calendar, email, authenticator set-up and app-only content as direct; this decision confirms that list is the general RULE ("not a web address" → direct), not a fixed list of exceptions, so any future QR/barcode content type that is not a plain web address stays direct too, without needing to ask again.
- **Where implemented:** `webLinkPlan()` in `_functions/fn_web_links.php`; case by case in `tests/test_web_links.php`.
- **Supersedes:** nothing; sharpens `web-link-short-links-plan.md` §3 from a list of examples into a general rule.
