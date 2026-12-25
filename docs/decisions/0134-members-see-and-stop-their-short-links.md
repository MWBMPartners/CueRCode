# 0134 — Members get a list of their short links and can stop any of them

- **Date:** 2026-12-25
- **Issue:** #27, #225
- **Question:** Once a code is deleted, or removed after 30 days, its owner cannot end the short link except by erasing the account or asking us. Add a list of links on the account page?
- **Answer (owner):** Add it (the recommended option).
- **Rules in:** the account page lists every short link of the member's web-link codes, also when the code has gone, and any of them can be stopped for good. A stopped link is flagged with when and why (`owner_stopped`), never removed (decision 0120).
- **Choices made while building it (can be overruled):** stopping needs a ticked box that says printed copies stop working; a suspended link can be stopped too, which never lifts the suspension or removes the evidence; a link made on another copy of the site is listed but can only be stopped there; the list stays while the switch is off, for as long as the member has any link; there is no API call for it (a code's link can be ended there with `?stop_link=true`).
- **Where implemented:** `webLinkMemberList()`, `webLinkMemberFacts()` and `webLinkStopForOwner()` in `_functions/fn_web_links.php`; "Short links" in `public_html/account/index.php`; `tests/integration/web_link_list_real_mysql.php`.
- **Supersedes:** the last sentence of "Where implemented" in decision 0129 (an account could not end the link of a deleted code).
