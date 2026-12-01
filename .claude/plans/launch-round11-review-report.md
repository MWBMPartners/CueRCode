# Round eleven: independent Opus check of 8a69566..885bd9e (2026-11-29)

Reviewer worked on an exported copy; Go2My.Link and Web Risk were stand-ins only. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off, apart from Low 1 (recommended first). Switching dynamic codes on is blocked by Medium 1; Lows 2-4 should also be fixed first.

## Findings
- **M1** A create (reproduced) or change (by reading) still running when the member deletes their account lands afterwards: the code stays live for ever. Cause: account checked only before the per-person lock (`fn_api_redirects.php`), and deletion takes the lock only when the member already has codes (`fn_api_account.php`). Fix: re-check the account inside the lock in `dynamicQrReserveRow()` and `dynamicQrApplyChange()`, refuse rows with `ownerErasedAt`; deletion always takes the lock when the tables exist and counts after taking it; tests for both.
- **L1** Regression: account deletion refused for every member until upgrade 0007 is applied (`dynamicQrCountHeldCodes()` reads `syncState`). Fix: count 0 when the column is absent.
- **L2** Codes Go2My.Link keeps refusing block those behind them in the switch-off step (`fn_dynamic_qr_member.php`). Fix: a "tried at" column, ordered by it.
- **L3** Held codes of deleted accounts not proved CueRCode's appear on no admin screen or email; cron wording wrong.
- **L4** Destinations kept longer than privacy 7.2 says: codes already off with a "keep" choice, and suspended codes after a later lift.
- **L5** "Make a new picture" has no rate limit; old picture files are never removed.
- **I1** array posted as `erase_dynamic_codes` logs a warning. **I2** PHP clock vs database clock in "switch off now". **I3** deletion and "update scan totals" can be slow. **I4** records outliving deletion, for legal review (#38). **I5** 9 older polish warnings.

## Run by the reviewer
Unit 11383 assertions, 0 failed; lint 413 files clean; PHP 8.6 scan 0; polish 0 problems; 11 database scripts passed on MySQL 8.0.46, 8.4.13, MariaDB 10.6.28. Not checked: real browser, real outside services, Codex.
