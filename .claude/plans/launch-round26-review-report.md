# Round twenty-six: independent Opus check of 8316379..3efc262 (2026-11-30)

Reviewer worked on an export and a clone, throwaway databases, SFTP and Apache. Codex review still owed.

**Verdict:** safe to send to the `alpha` pull request with dynamic codes and automatic upload off; live behaves as before on MySQL 8.4 and MariaDB 10.6, before and after upgrade 0041.

## Findings
- **L1** (before dynamic codes are switched on) 25 or more suspended codes still waiting to be settled sort first every run and starve due takedowns (`fn_dynamic_qr_takedown.php` about 1387-1469). Leave pending codes out of that query or sort them last; add the case to the database test.
- **L2** (before automatic upload) a half-uploaded file under `/api/v1/` is served as source on live: that folder's own rewrite rules switch the parent's dot-file block off. Deny `.cuercode-partial.*` by file match.
- **Info** decision index says "not yet built" for 0073, 0078, 0083 and part of 0075; test sites without human-check keys have the check off; upgrade screen and account deletion are not yet limited on test sites (0074, 0076 to build).
- Secret-scanner exceptions verified: each hides only its one made-up value in its one file.

## Run by the reviewer
Unit 13619/13619 (Mac), 13570/13571 (Linux, image without WebP); lint 480; PHP 8.6 scan 0; polish 0 problems; upload harness 139/139; 17 database scripts on MySQL 8.4.13 and MariaDB 10.6.28; gitleaks over 575 commits clean. Not checked: GitHub run, real host, browser, Codex.
