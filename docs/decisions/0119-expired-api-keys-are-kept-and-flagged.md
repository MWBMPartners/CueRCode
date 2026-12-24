# 0119 — Expired API keys stay in the database, marked as expired

- **Date:** 2026-12-24
- **Issue:** #236
- **Question:** (owner's instruction, unprompted)
- **Answer (owner):** "any expired API keys should remain in database but flagged as 'expired'/'inactive' or similar".
- **Added (owner):** "in case of expiry, expiration date should also be stored in db": the expiry date is stored with the key, not only worked out from its last use, and stays after it has expired.
- **Rules out:** deleting a key because it expired.
- **Where implemented:** upgrade `0060` (`unusedExpiresAt`, `expiredAt`, `deactivatedAt`, `endedReason`), `_functions/fn_api_key_expiry.php` (#236).
- **Supersedes:** nothing.
