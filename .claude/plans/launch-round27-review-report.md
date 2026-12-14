# Round twenty-seven: independent Opus check of 3efc262..1a1a838 (2026-12-01)

Reviewer worked on exports and clones, throwaway databases, SFTP and Apache. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes and automatic upload off. Live behaves identically on MySQL 8.4 and MariaDB 10.6, with and without upgrades 0040/0041. M1 before testers are let in; L1 and L2 before automatic upload.

## Findings
- **M1** (test sites) price changes are stored by price name alone, which is only unique within a plan: changing Pro's monthly price also changes Business and Enterprise on that test site, and "use live values" removes another plan's change (`fn_site_copy_plans.php`).
- **M2** an unsure copy refuses sign-in and related forms: **settled by decision 0086** (keep closed), given after this check began. Note: a signed-out admin cannot reach the red banner; the cron output and logs are the clue.
- **L1** an empty, mis-capitalised or byte-order-marked marker file makes a copy "unknown" even in a correctly named folder. **L2** API key rate limits are stored on shared key rows, so the stricter-limit rule does not hold across copies. **L3** a test-site plan save takes shared locks on live subscriptions.
- **Info** price-list query on test sites reads live amounts (not displayed); decision index row 0085; upload harness start-up race.

## Run by the reviewer
Unit 13782/13782; lint 483; PHP 8.6 scan 0; polish 0 problems; upload harness 142/142; 18 database scripts passed on each engine (two only when run alone on a loaded machine). Not checked: real host, browser, GitHub run, Codex.
