# Round thirteen: independent Opus check of bbc7866..abe6244 (2026-11-29)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off. Do not switch dynamic codes on until M1-M3 and round-twelve M1/M2 are fixed.

## Findings
- **M1** Every picture record keeps the uploaded logo twice (about 5.3 MB each), even after account deletion; contradicts privacy 7.2 (`fn_qr_generate.php` `saveQRCodeRecord()`, `fn_api_redirects.php` set-aside, `eraseUserAccount()`). Fix: store pictures without logo data; remove at set-aside and deletion.
- **M2** Never-made codes keep their style (up to 2.6 MB) for ever and do not count to the limit; data download runs out of memory at about 30 such rows. Fix: clear `styleJSON` on failure, tidy failed rows, export row by row.
- **M3** (older than this range) A PDF picture is really SVG text, with no logo or frame (`fn_qr_options.php` output mapping; `fn_qr_generate.php` skips logo/frame). Fix: use the FPDF output, test for `%PDF`.
- **L1** A create in flight at deletion still goes live until the next cron minute; re-check after save or correct the wording (also SECURITY.md F-053).
- **L2** 8-digit (see-through) colours pass the contrast rules and give invisible codes.
- **L3** Hourly picture limit passable by simultaneous requests (count before the lock).
- **L4** A database account that cannot see the table reads as "no codes"; decide "missing" only from errors 1054/1146.
- **L5** Some allowed styles fail one reader (grey with black banner; 100 px with round modules and 25% logo).
- **L6** The tidy step can mark a code "switched off by owner" after a failed account read.
- **I1** deletion under heavy picture load may hit the lock limit. **I2** in-flight trusted create adds a queue entry after deletion. **I3** API reports a style error before "dynamic codes are off". **I4** spacing at `fn_dynamic_qr_monitor.php`. **I5** #194 not made worse.

## Run by the reviewer
Unit 11746, 0 failed; lint 424 files; PHP 8.6 scan 0; polish 0 problems; 13 database scripts passed on MySQL 8.0.46, 8.4.13, MariaDB 10.6.28; own attack script 223 checks, 4 failed (the findings above). Not checked: browser, phone scan, real outside services, PHP 8.4/8.6, Codex.
