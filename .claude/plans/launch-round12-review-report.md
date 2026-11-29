# Round twelve: independent Opus check of 885bd9e..bbc7866 (2026-11-29)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off. No way found for an untrusted member's link to go live unchecked. Switching dynamic codes on is blocked by M1 and M2 (round-eleven M1 was open at this commit; fixed later in `8b916e3`, not yet checked).

## Findings
- **M1** An older waiting change is applied over the member's later direct change, including switching a code back on (`fn_api_redirects.php` `dynamicQrApplyChange()`, `fn_link_checks.php` `linkCheckApplyWaiting()`). Fix: a direct change supersedes that code's not-yet-live waiting entries, including the switch-off-only path.
- **M2** One member can use up the shared daily checks every day (reproduced with address flipping). Fix: per-member daily allowance, room kept for the queue, per-code limit on address changes.
- **L1** An address the checker never answers for blocks the queue. Order by "last tried"; move on after failures.
- **L2** A trusted member's live-and-waiting limit can be passed by simultaneous requests (count read before the lock).
- **L3** A never-made code that is suspended then lifted stays stuck and counts against the limit.
- **L4** The waiting list keeps every address for ever, including after account deletion; contradicts the privacy page.
- **L5** "By the next day at the latest" is not guaranteed (`terms.php`, `privacy.php`, member messages, INSTALL.md).
- **I1** a failed check queued by an admin's lift is recorded against the admin. **I2** an account suspension drops a waiting change without telling the member. **I3** a queue run can be slow. **I4** report limits only per address and network. **I5** `/admin/abuse/` reads all of an owner's codes per row and lists waiting codes as working.

## Run by the reviewer
Unit 11617, 0 failed; lint 419 files; PHP 8.6 scan 0; polish 0 problems; 12 database scripts passed on MySQL 8.0.46 and MariaDB 10.6.28; on MySQL 8.4.13 one timing check failed under load and passed alone. Not checked: browser, real outside services, PHP 8.4/8.6, Codex.
