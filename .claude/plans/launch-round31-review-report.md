# Round thirty-one: independent Opus check of 53c0cfb..411c2a3 (2026-12-01)

Reviewer: export and clone, real Apache with PHP 8.4 and MultiViews on, MySQL 8.4 and MariaDB 10.6. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes and upload off. No High or Medium findings. The first-admin command held up, including three two-at-once races.

## Findings
- **L1** the add-only upgrade check misses a functional index whose expression is not first, and a `SERIAL` column (`fn_migrations.php` about 863-875). Fix before test sites apply upgrades.
- **L2** the `live` folder test ignores capitals but copy identity does not, so a folder named `Live` with disagreeing declarations is not closed (`fn_site_copy.php` about 318-323).
- **L3** (older) the gate reads `//x/login/` as `/login/` (`siteCopyTesterRequestPath()`); nothing reachable today.
- **L4** the README first-admin command is wrong.
- **Info** one harness check reads oddly; decision 0091 unapproved; the shared decisions checker expects another heading style; install-lock wording.

## Run by the reviewer
Unit 14703/14703; lint 508; PHP 8.6 scan 0; polish 0 problems; upload harness 234/234; database scripts 19/20 on MySQL 8.4.13 (one passed alone, 228/228) and 20/20 on MariaDB 10.6.28. Not checked: real host, browser, real providers, Codex.
