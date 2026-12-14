# Round sixteen: independent Opus check of 3559d6a..504ca21 (2026-11-30)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off. Do not switch dynamic codes on until M1 is answered, L1 fixed or accepted, the round-fifteen items done and Codex has reviewed.

## Findings
- **M1** (from `e97fbcc`, decision 0061) A trusted member past their own daily checks uses the shared checks without limit: later checks of links that went live first are taken only from the shared share, and go to the front of the queue. Measured: one member with an allowance of 1 used all 10 shared new-link checks and an ordinary member's code had to wait. Owner decision needed.
- **L1** Doubled slashes (`//login`) and long-form IPv6 spellings escape the address comparison, so a harmful page can go live for a trusted member while checks are used up. Fix: a looser "same harmful page" form for the harmful record and the replacement decision; keep the strict form for the undo limit. SECURITY.md F-057 and the changelog overstate.
- **I1** older-answer scan stops at 500 rows. **I2** one address recorded before and after upgrade 0020 counts twice. **I3** the "already checked" short-cut can rest on a stale verdict; require the safe check to be later than the destination change. **I4** decision 0066 item 4 omits that a queued change later refused keeps its count. **I5** http and https not merged.

## Run by the reviewer
Unit 12116, 0 failed; lint 436 files; PHP 8.6 scan 0; polish 0 problems; 14 database scripts passed on MySQL 8.0.36, 8.4.13, MariaDB 10.6.28. Not checked: real outside services, PHP 8.4/8.6 at run time, browser, Codex.
