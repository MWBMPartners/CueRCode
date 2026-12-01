# Round thirty: end-to-end check of the test-copy arrangement and 18c0c37..53c0cfb (2026-12-01)

Opus reviewer: throwaway SFTP server, real upload script, Apache with PHP-FPM, MySQL 8.4; INSTALL.md followed from nothing. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes and upload off. M1, M2, the first-admin step (built after this range) and the INSTALL problems must be fixed before upload is on and testers are let in.

## Findings
- **M1** live goes fully dark, calling itself a test site, if its credentials file or marker names a test copy (`fn_site_copy.php` about 306-330, `fn_site_copy_accounts.php` about 657). Contradicts 0085/0086. A folder named `live` should keep the pages-show behaviour, with right wording; warn in INSTALL when copying a credentials file.
- **M2** if the host has Apache MultiViews on, the testers-only lock serves files by name without extension (`sftp-deploy.sh` lock blocks). Add `-MultiViews` and a test.
- **L1** the gate judges the signed-in person while the API acts for the `X-API-Key` owner. **L2** add-only check misses bare `KEY` and generated columns. **L3** an upload sends the lock last, so an old program pushed to a test copy can serve without a gate: write a closed lock first, the final lock last. **L4** testers see "wrong password" on a test site without human-check keys; INSTALL does not say. **L5** `/api/docs/` blank on test sites.
- **Info** empty 200 from `infoAppVer.php`; picture folder falls back if the service marker is unreadable; gate trusts text search of program files; gate does not check a Global Admin's account status; decision index rows 0080-0083; credentials template comment out of date.

## INSTALL problems
Step 3.2 out of date; installer success page contradicts INSTALL; first-admin gap (now built); copying credentials between copies needs a warning; troubleshooting line out of date; step 22 needs the human-check keys.

## Run by the reviewer
Unit 14552/14552; lint 503; PHP 8.6 scan 0; polish 0 problems; upload harness 202/202; 19 database scripts on MySQL 8.4.13 and MariaDB 10.6.28 (2875 checks each, 0 failures). Not checked: real host, PHP 8.4/8.6 locally, real providers, browser, Codex.
