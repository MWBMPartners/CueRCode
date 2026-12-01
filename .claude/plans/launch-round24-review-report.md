# Round twenty-four: independent Opus check of a8f97dc..0d3e173 (2026-11-30)

Reviewer worked on an export and a clone, throwaway SFTP server, Apache and databases. Codex review still owed.

**Verdict:** safe to send to the `alpha` pull request with dynamic codes and automatic upload off. M1, M2 and M4 block turning either on.

## Findings
- **M1** (upload) a file changed only by a merge keeps its old date and, if the same size, is never re-sent: the server silently keeps old code (`sftp-deploy.sh` about 395-414). Use first-parent dates, or checksums.
- **M2** (takedown) a takedown that must be sent again waits an hour after one failed try: back-off is measured from the original suspension (`fn_dynamic_qr_takedown.php` about 1303, 491).
- **M3** the minify container could change uploaded code. Removed by decision 0084.
- **M4** (upload) a symlinked service folder skips the target-copy checks and can overwrite live from alpha (about 510-529). Treat "not seen" as failure unless the server says no such file.
- **L1** `.htaccess` check beaten by split words and unusual whitespace. **L2** a file name with a newline blocks later uploads. **L3** paced takedowns counted as tried. **L4** tidy step uses top priority without cap or back-off.
- **Info** leftover temporary files after an interrupted upload; byte-order mark in `.htaccess`; INSTALL.md wording on takedowns per run.

## Run by the reviewer
Unit 13288/13288; lint 472 files; PHP 8.6 scan 0; polish 0 problems; actionlint and shellcheck clean; upload harness 110/110; 16 database scripts on MySQL 8.0.36 and MariaDB 10.6.28. Not checked: real host, real GitHub run, Imagick, phones, Codex.
