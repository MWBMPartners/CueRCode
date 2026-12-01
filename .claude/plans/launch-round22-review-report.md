# Round twenty-two: independent Opus check of e2715c4..13ca128 (#210 P0-P2, 2026-11-30)

Reviewer worked on a copy with a throwaway SFTP server and real Apache. Codex review still owed. No real server.

**Verdict:** safe to merge into `work-in-progress` and the `alpha` pull request while upload stays switched off. NOT safe to turn the switch on: P3-P9 are missing and the points below are needed first.

## Findings (all in `tools/deploy/sftp-deploy.sh` unless stated)
- **M1** a symlink committed to the repository is uploaded as a symlink: can publish live credentials or reopen a locked test copy. Refuse any symlink in the staged files.
- **M2** the check for sub-folder `.htaccess` files that reopen a test copy is beaten by `Require method`, split lines and others. Allow only `Require all denied` or no access lines.
- **M3** a server copy folder that is a symlink, or marked for another copy, lets an alpha push overwrite live. Read the target's marker and refuse symlinks before writing.
- **M4** unpinned npm tools run in the job that holds the SSH key (`deploy.yml`); checkout keeps the token. Pin or separate; `persist-credentials: false`.
- **L1** files deleted before replacement and all sent every time. **L2** removals list flooded. **L3** cron copy value case-sensitive (`fn_site_copy.php`). **L4** "unknown" message omits the credentials file. **L5** command-line tools still write from test or unknown copies. **L6** test copies queue email live would send. **L7** partial checkouts not detected; temp paths with spaces. **L8** server-only files in `public_html` deleted on live upload. **L9** INSTALL.md gaps (dry run on old branches, first-time order, deploy key, fingerprint, 403 check, stale sections, installer message, empty-database rule not enforced).
- **Info** lock depends on the host honouring `.htaccess`; version numbers on test copies; one action pinned by tag; older installer lock location.

## Run by the reviewer
Unit 13086/13086; lint 467 files; PHP 8.6 scan 0; polish 0 problems; upload harness 85/85; shellcheck and actionlint on the new files clean; 16 database scripts on MySQL 8.4 and 8.0.36.
