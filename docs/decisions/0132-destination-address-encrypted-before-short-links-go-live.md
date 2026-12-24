# 0132 — CueRCode's own copy of the destination address is encrypted before short links go live

- **Date:** 2026-12-24
- **Issue:** #27 (`.claude/plans/web-link-short-links-plan.md` §9, Q5; revisits decision 0110)
- **Question:** Decision 0110 left a dynamic code's destination address unencrypted "for now", to be decided again before dynamic codes go live. Must CueRCode's own stored copy of the destination be encrypted before web-link short links (which reuse the same dynamic-code mechanism) go live?
- **Answer (owner):** Yes, encrypt (the plan's recommended option (a)) - for both kinds of link (editable/dynamic and the new automatic web-link kind).
- **Rules out:** launching web-link short links, or editable dynamic codes, while the destination address is still stored unencrypted (option (b), "not yet", is refused).
- **Rules in:** per `web-link-short-links-plan.md` §6, the encryption must cover the current address, the previous address, the check queue and review flags, and the activity log - not only the live `tblQRRedirects` row; Go2My.Link's own copy of the address stays readable there, because it must forward visitors to it.
- **Where implemented:** `_functions/fn_link_address.php`, upgrade `0065_web_links`, `tests/integration/link_address_real_mysql.php` (web-link plan stage 1; supersedes the "not yet" in decision 0110 for the web-link case, and for editable dynamic codes generally).
- **Supersedes:** narrows decision 0110 ("not yet, decided again before dynamic codes go live") - this is that second decision, and it is "encrypt".
