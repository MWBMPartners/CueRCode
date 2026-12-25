# 0135 — Evidence, takedown and blocking for the short links of web-link codes

- **Date:** 2026-12-25
- **Issue:** #225
- **Status:** Lead's choices after a review (the owner may overrule)
- **Question:** A review found that ending a reported link removed the evidence, that a stopped link could go on working for many hours, and that a suspended address could get a new link. What are the rules?
- **Rules in:**
  - **A reported link keeps its web address after it ends** (encrypted) until every report about it has been dealt with; a suspended one until the suspension is lifted. The address is then emptied; the record stays (decision 0120).
  - **Erasing an account follows the same rule.** The link itself is ended as the person chose, but the address of a reported or suspended one is kept until our team has finished. Otherwise erasing an account would be a way to remove the evidence of abuse. The privacy page (sections 7 and 7.2) says so. **For the legal review (#38).**
  - **An ended link can still be suspended** while we have its address, or while Go2My.Link has not confirmed the end. In the second case it is sent at once, with the calls kept for takedowns.
  - **Go2My.Link is asked every 10 minutes to stop an ended link, until it does.** Only erasing it there waits longer and longer (at most a day). Links a person has stopped go first, then those of erased accounts, then those never used, for about 20 seconds a run and within the calls a minute the Global Admin allows.
  - **The exact address of a suspended code, of either kind and whoever made it, gets no new short link**, with or without an account. The part after "#", http or https, "www." and capitals in the host make no difference. The code is still made, and holds the address itself. An account's own suspended link still blocks its whole website, as before.
- **How:** upgrade `0067_suspended_address_hash` keeps a keyed fingerprint of the address while a code is suspended, so that all suspended codes are compared, not only the newest 500.
- **Rules out:** blocking the whole website of somebody else's suspended link (anybody can have a link to a well-known website reported).
- **Also:** a waiting report or suspension email holds only the number of the code; its address is read when the email is sent. Decision 0131's "product, Zoom and WhatsApp" now covers zoomgov.com, joining Zoom in the browser, web.whatsapp.com and the other GS1 main numbers. Outside id.gs1.org a GS1 number counts only with the right length and check digit, so a date in an address is not taken for one.
- **Where implemented:** `_functions/fn_web_links.php` (`webLinkAddressNeededSql()`, `webLinkForgetSettledAddress()`, `webLinkAddressSuspended()`, `webLinkTidy()`, `webLinkHasGs1Key()`), `_functions/fn_dynamic_qr_takedown.php`, `_functions/fn_abuse_reports.php`, `emailLinkLineText()` in `_functions/fn_email.php`; `tests/integration/web_link_visitors_real_mysql.php` and `web_link_erasure_real_mysql.php`.
