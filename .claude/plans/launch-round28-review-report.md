# Round twenty-eight: independent Opus check of 1a1a838..8c8ea19 (2026-12-01)

Reviewer worked on a clone and real live, alpha and beta folders sharing one throwaway database. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes and automatic upload off. No High or Medium findings. Live behaves the same before, after and with upgrade 0042 partly applied; jobs act only on their own copy's rows under real concurrency on MySQL 8.4 and MariaDB 10.6; nothing sent twice.

## Findings (Low)
- **L1** after upgrade 0042, program code older than `e0455dd` would treat every row as live's (column default `'live'`). Needs a release rule or a safer default.
- **L2** a test-site code that is suspended or held cannot be lifted or settled anywhere until test accounts exist.
- **L3** the daily link-check allowance is one pool for all copies, so a busy test site can use up live's share (owner question).
- **L4** a test copy before 0042 prints a misleading extra cron message.
- **Info** new live codes store their short-link address; gaps in live's watch of test copies; daily "ran" note without a link key; narrow insert test; ownership checked after copy; upgrade check repeats before 0042.

## Before switching on
Owner approval of decision 0087 (items 2 and 5), L1-L3, Codex.

## Run by the reviewer
Unit 14049/14049; lint 489; PHP 8.6 scan 0; polish 0 problems; upload harness 142/142; 19 database scripts on MySQL 8.4.13 and MariaDB 10.6.28 (one timing check passed on rerun); 90 emails by 9 processes each sent once. Not checked: real host, browser, GitHub, PHP 8.4/8.6, Codex.
