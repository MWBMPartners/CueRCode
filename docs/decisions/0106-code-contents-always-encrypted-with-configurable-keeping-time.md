# 0106 — Code contents are always encrypted, and how long they are kept is configurable

- **Date:** 2026-12-23
- **Issue:** #225
- **Question:** How long should unsaved codes be kept?
- **Answer (owner):** owner, in their words: "always encrypted, but configurable duration to keep (including no deletion unless manually requested). rationale as that users may want to revisit and change the codes later (dyanmic QRCodes?)". Who sets the duration, and the default for people without an account, are still to be asked.
- **Rules out:** storing code contents unencrypted; one fixed keeping time.
- **Where implemented:** encryption of new codes behind a switch, off until every copy runs it (`_functions/fn_content_store.php`), and of older codes by the every-minute job once it is on (`_functions/fn_content_reseal.php`); keeping times and deletion (`_functions/fn_code_retention.php`, #232). The account holder's own choice of keeping time: the choice on the account page and `keep_days` in the API, within the site's and the plan's limits (`account/index.php`, `fn_api_account.php`, `fn_api_generate.php`, `fn_api_qrcodes.php`).
- **Supersedes:** nothing.
