# Round twenty-three: independent Opus check of a8f97dc..0d1cca1 (2026-11-30)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict:** safe to send to the `alpha` pull request with dynamic codes off and upload switched off. M1 is new in the ordinary generator and is being fixed before the work is sent.

## Findings
- **M1** `qrLogoWebpFirstFrame()` (`fn_qr_logo.php`) decodes an animated WebP frame without checking its real size: a 142-byte file uses about 2 GB. Reachable from the public preview. Check the still picture's header size first.
- **M2** (blocks switch-on) a takedown Go2My.Link keeps refusing retries every minute at top priority with a second look-up, and can use the whole minute and most of the day (`fn_dynamic_qr_takedown.php`). Back off per code, cap priority calls, alert admins.
- **L1** the dynamic switch does not check for waiting upgrades. **L2** a still-pending suspended code is settled by ordinary-priority calls. **L3** later cron steps are skipped silently while the lock is held.
- **Info** one INSTALL.md line about test-copy jobs; the minute limit can be exceeded slightly; the alert gap is used up when no email could be queued; OpenCV reads fewer 2 px codes with long addresses.

## Run by the reviewer
Unit 13213/13213; lint 471 files; PHP 8.6 scan 0; polish 0 problems; 16 database scripts passed on MySQL 8.0.36 and MariaDB 10.6.28; takedown priority raced with 43 processes; upgrades 0026/0027 fresh, partial, re-run; merged cron script order correct. Not checked: real host, Go2My.Link, PHP's built-in GD, phones, Codex.
