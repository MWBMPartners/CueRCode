# Round twenty-nine: independent Opus check of 8c8ea19..18c0c37 (2026-12-01)

Reviewer ran real Apache with PHP-FPM serving a live and an alpha folder on one throwaway database. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes and automatic upload off. Live unchanged (nobody signed out), before and after upgrades 0042/0043. Test copies are still locked to everyone. H1, M1 and M2 must be fixed before testers are let in.

## Findings
- **H1** the test-site gate is bypassed: it lets `/api/v1/auth/login` and `logout` through by path, while the router takes `?route=` from the visitor. A non-ticked member generated codes; an anonymous visitor registered a live account (`fn_site_copy_accounts.php` about 239-293, `api/v1/.htaccess`, `api/v1/index.php`).
- **M1** Google or Microsoft sign-in on a test site creates real accounts (`fn_oauth.php` about 2516). By reading.
- **M2** a test folder that cannot tell which copy it is is not gated and becomes public.
- **M3** the add-only upgrade check misses UNIQUE or CHECK on new columns, foreign keys on new tables, and rows into sensitive tables.
- **L1** no human check on a test site without its own keys. **L2** a test site can settle a real member's code made there, beyond the wording of 0078 (owner). **L3** the gate's API refusal shape.
- **Info** an upgrade applied from a test site is frozen; deletion check outside the transaction; a flaky timing check; upload harness start-up race.

## Run by the reviewer
Unit 14361/14361; lint 496; PHP 8.6 scan 0; polish 0 problems; upload harness 144/144 on the second run; 19 database scripts on MySQL 8.4.13 and MariaDB 10.6.28 (one timing check passed on rerun). Not checked: real host, HTTPS, real sign-in providers, PHP 8.4/8.6, browser, Codex.
