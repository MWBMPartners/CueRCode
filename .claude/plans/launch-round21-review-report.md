# Round twenty-one: independent Opus check of 17244db..a8f97dc (2026-11-30)

Reviewer worked on exports; outside services were stand-ins. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off. Round-twenty M1-M3 are fixed. H1 and M1 below block switching dynamic codes on.

## Findings
- **H1** Takedowns and safety switch-offs have no priority: members can use the whole minute of Go2My.Link calls (`go2mylinkPaceTake()`; takedown step runs after the tidy step; "Update scan totals" makes 25 calls with no per-member limit). Fix: a reserved priority class members can never use; takedowns before tidy; a per-member cap on refreshes.
- **M1** One `429` with `Retry-After: 86400` (Go2My.Link's daily limit) pauses everything, takedowns included, for 24 hours. Fix: never pause takedowns more than a few minutes; pace against a daily budget; email Global Admins about a long pause.
- **L1** the unit suite runs out of memory on PHP 8.4 builds that count picture memory (`test_round20_review_fixes.php`). **L2** animated WebP logo refused as damaged though documents say first frame. **L3** (older) round/dot styles at 4 px per module do not read. **L4** (older) SVG logo on picture output without Imagick draws an empty square with no note. **L5** a held-back scan refresh says the service is unreachable. **L6** "mark not made" on a suspended unproved code records the takedown as done. **L7** (#210) pacing and pause are not tied to a Go2My.Link address or key, so test copies would share live's.
- **Info** organisation codes take no lock; note wording; cron steps outside the lock; mixed totals; 50 px per module ceiling; confirm does not re-check safety; INSTALL 7d call rate.

## Run by the reviewer
Unit 12877/12877; lint 464 files; PHP 8.6 scan 0; polish 0 problems; 16 database scripts passed on MySQL 8.0.36 and MariaDB 10.6.28; 420 codes decoded; held-codes screen checked over HTTP and by screenshot; pacing raced with 30 processes. Not checked: real host, Go2My.Link, phones, Codex.
