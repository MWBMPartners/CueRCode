# Round fourteen: independent Opus check of abe6244..7816053 (2026-11-29)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict at 7816053:** safe for the `alpha` pull request with dynamic codes off apart from M1, which every visitor could hit. Do not switch dynamic codes on until M2, M3 and L1 are fixed, with the earlier tracked items.

## Findings
- **M1** A PDF with round or dotted modules and non-square markers failed with `JSON_ENCODE_ERROR` (raw bytes in JSON). Later work (`82853a6`) sends PDFs as base64; not yet independently checked.
- **M2** Decision 0059's limit is defeated by spelling the same address differently (trailing slash, `:443`, `#fragment`, `%61`, `/./`, query) (`fn_dynamic_qr_changes.php`). Fix: compare one canonical form everywhere; whether a different query string is the same address is for the owner.
- **M3** Decision 0056: a harmful page stays live under another spelling, and an unchecked "replacement" is treated as safe (`fn_link_checks.php`, `urlReputationCachedHit()`). Fix: canonical comparison; check the newer address first.
- **L1** A never-made code that is lifted can be queued as "checked safe" with no check, then made. **L2** failed changes still use up the 10-a-day count. **L3** documents said a trusted member's links go live after their own allowance, code made them wait (owner has now chosen go live, decision 0061). **L4** "every style reads" overstated for busy logos; changelog sentence about unchanged styles is wrong.
- **I1** OpenCV misses some SVG round/dot sizes. **I2** limits are off until upgrades 0016-0018 are applied. **I3** transparent GIF rings. **I4** flags and admin actions sound. **I5** round-thirteen M3 made worse (see M1).

## Run by the reviewer
Unit 11935, 0 failed; lint 431 files; PHP 8.6 scan 0; polish 0 problems; 13 database scripts passed on MySQL 8.0.36, 8.4.13, MariaDB 10.6.28. Not checked: phone, browser by eye, real outside services, PHP 8.4/8.6, Codex.
