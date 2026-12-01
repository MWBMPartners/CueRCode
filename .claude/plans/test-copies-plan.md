# Plan: separate alpha and beta program copies sharing the live database (#210)

Opus planner, 2026-11-30, from an export of `5ea7711`. Decisions 0071, 0072, 0030. Nothing built yet. Upgrade numbers start after whatever the #209 build uses.

## Warnings that come first
1. The `deploy.yml` on `main`, `beta`, `alpha` and `release-candidate` is the old one. **Never set `SFTP_ENABLED`.** The new workflow uses a new switch (`CUERCODE_DEPLOY_ENABLED`) and a GitHub Environment `sftp-deploy`.
2. Today's code assumes one file set with separate databases: with a shared database, an alpha cron line would re-check, suspend, delete and email about live data.
3. `main` is far behind, so the database would first be created from alpha's code (owner question).

## Server layout
A service folder with a marker file `.cuercode-service-folder` (line `cuercode-service-folder`), `.htpasswd-test`, and `live/ alpha/ beta/ (rc/)`, each a whole copy of `web/` with `.cuercode-copy`. Each domain points at `<service>/<copy>/CueRCode.net/public_html`. `public_html_dev_*` stop being uploaded (kept as version files). Copy identity: new `_functions/fn_site_copy.php`, from the folder name, else the marker file; a disagreeing cron or credentials value, or nothing, means "unknown" (shows live values, no saves, no jobs, red banner). Never from request headers.

## Upload
Script `tools/deploy/sftp-deploy.sh` (testable), modelled on Go2My.Link's. Branch to copy: main→live, alpha, beta, release-candidate→rc (manual only if wanted); nothing falls back to live. Check host, user, port, full service path, pinned `SFTP_KNOWN_HOSTS`, service marker. Test copies get a password lock plus noindex and a disallow-all `robots.txt`, and no installer. Never upload or delete credentials, install lock, password files, `_uploads`, `_backups`, `_logs`, error logs, marker files, `.well-known`. Remove stale files only inside `_functions`, `_includes`, `_libraries`, `public_html`, never if the source is empty. Manual run is a dry run unless unticked. Test jobs still gate.

## Shared-database hazards and designs
- **A. Per-copy settings** table; reads prefer this copy, saves on a test copy only write there. Must be per copy (never borrowed): website address, short-link address, Go2My.Link address and key, human-check, sign-in and PayPal keys, PayPal mode (always sandbox), proxy/CORS/debug, email and dynamic switches, mail token cache. Shared only: link-check caps and shares, keeping periods.
- **B. Copy tag** on email queue, redirects, activity/error/admin logs, abuse reports (default `live`), and the short-link host stored on each code; a copy will not change another copy's code; test-copy reports never auto-suspend.
- **C. Jobs by copy:** deletions and the monitoring email live only; every other job acts on its own copy's rows with its own lock; "unknown" runs nothing.
- **D.** Per-copy human-check health keys and session cookie names (`__Host-` on live); test-copy email allow-list and subject prefix.
- **E. Upgrades:** added columns must allow empty or have a default; row-changing or constraint-adding upgrades wait for live; `appliedBy` names the copy; installer refuses on test copies unless the database is empty.
- **F.** Action rules on test copies and a "test site, real data" banner. **G.** Uploaded files (shared or per copy), paths stored relative.

## Risks that cannot be designed away
All copies share one hosting login, database password and encryption key, so a hole in alpha exposes live data. An upgrade applied from alpha changes live permanently. Test bugs can damage real rows.

## Owner questions
Q1 test addresses; Q2 a release-candidate copy; Q3 who can open test sites; Q4 what test admin screens may change; Q5 test email; Q6 account deletion from a test site; Q7 who applies upgrades; Q8 shared or separate pictures; Q9 first database setup; Q10 Go2My.Link organisation for test sites; Q11 the settings groups. Lead choices: test link checks use the same daily limit and member allowance; test emails may use the live mail sender.

## Build order (each reviewed)
P0 guard (new switch name; refuse alpha and beta) · P1 copy identity · P2 upload script and workflow · P3 settings layer · P4 tagged rows · P5 jobs · P6 shared request state · P7 upgrades and installer · P8 action rules and pictures · P9 documents · P10 owner set-up and switch-on.
Before #202 is merged: P0, the answers recorded, and the #202 description corrected. Before automatic upload is on: P0-P9 on alpha with all checks, Opus and Codex review, owner set-up, a dry run.

**Terminal line (2026-12-01):** built - P0-P8 in the commits up to and including 209f5f8 (shared pictures), cf78135 (testers-only lock), 0cb8fed (link-check share, decision 0088) and 6d5aeb4 (round-twenty-nine fixes), P9 documents in the commit that adds this line; P10 (owner set-up and switch-on) is the checklist in `docs/INSTALL.md` section 1a and is tracked in #210. Superseded as a working document by #210 and that checklist.
