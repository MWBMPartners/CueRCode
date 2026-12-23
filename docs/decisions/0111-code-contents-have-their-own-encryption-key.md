# 0111 — Code contents have their own encryption key

- **Date:** 2026-12-23
- **Issue:** #232
- **Question:** May code contents have their own key, separate from the main one?
- **Answer (owner):** yes: its own line in each copy's credentials file, backed up separately.
- **Rules out:** using ENCRYPTION_KEY for code contents.
- **Where implemented:** `CUERCODE_CONTENT_KEYS` (`_functions/fn_content_store.php`); changing the key: `_functions/fn_content_reseal.php`, `/admin/code-encryption/` and `docs/INSTALL.md`, "Changing the content key".
- **Supersedes:** nothing.
