# 0108 — Codes made without an account are deleted after 30 days

- **Date:** 2026-12-23
- **Issue:** #225
- **Question:** What keeping time applies to people with no account, who cannot come back to delete their codes? (0106 left this open.)
- **Answer (owner):** codes made without an account are deleted after 30 days; a Global Admin can change the number. Account holders and apps choose their own keeping time, including "keep until deleted", within limits the Global Admin sets.
- **Rules out:** keeping anonymous codes for ever; a keeping time fixed in code.
- **Where implemented:** `_functions/fn_code_retention.php` (#232): the 30 days, the limits and the deletion job, all Global Admin settings. The account holder's own choice: the choice on the account page and `keep_days` in the API, within the site's and the plan's limits (`account/index.php`, `fn_api_account.php`, `fn_api_generate.php`, `fn_api_qrcodes.php`).
- **Note (2026-12-25, #237, decision 0120):** what is in the code and its picture go; a bare record with its dates stays.
- **Supersedes:** nothing. Completes 0106.
