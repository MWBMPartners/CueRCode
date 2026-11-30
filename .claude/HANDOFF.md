# 🤝 CueRCode — Session Handoff

> **Read this first when resuming from a cold start.** Current state only, overwritten as the work moves (owner's rule, 2026-11-04/17). History is in `.claude/plans/history/HANDOFF_archive_2026-11-25.md`; what shipped is in `CHANGELOG.md`; decisions are in `docs/decisions/` (one file each, README index); what is and is not done is in the GitHub issues. Cite issue numbers and commit hashes, not line numbers.
> Companion docs: `PROJECT_ROADMAP.md` (master plan), `.claude/plans/first-launch-plan.md` (the live plan to first launch, once written), `.claude/plans/new-install-readiness-queue.md` (install queue), `.claude/plans/7n-admin-commerce-plan.md` (admin and commerce plan), `docs/INSTALL.md` (fresh-install runbook), `LAUNCH_DECISIONS.md`.

## 0. ⚡ LATEST — 2026-11-27

### Goal
Owner (2026-11-27): work autonomously until the **first version** can be launched. First version = free service **plus dynamic QR codes**, nobody charged (decision 0023). 7n Phases 3-7 and payments come after launch.

### Where the work is
- Branch `work-in-progress`. GitHub is at `e594ec8` (already includes the unreviewed Phase 2 code, pushed 2026-11-26). Later commits are local only: `git log --oneline origin/work-in-progress..HEAD`.
- Phase 2: Opus review (6 findings) fixed `777148e..621835a`; Opus re-check (8 minor) fixed `7eceacf..fe317f6` (suite 7667/7667; MySQL 8.0.36 and MariaDB 10.6.28). Those last fixes are not yet independently re-checked; Codex is owed.
- Deploy test gate (#155) built `b7ce022`; Opus checked; not yet seen on GitHub.
- Owner decisions 0023-0039 recorded 2026-11-27. First-launch plan: `.claude/plans/first-launch-plan.md`; dynamic QR issues #164-#172; later second link checker #173.
- **Not verified anywhere:** real browser pass; DreamHost; real Microsoft mail; real human-check providers; HTTPS/HSTS; MySQL 8.4 for the newest scenarios.

### In flight (watched, this session) — 2026-11-30 near midnight
**Draft pull request #202** (`work-in-progress` into `alpha`, decision 0064): GitHub at `0d3e173`; 14 checks pass, 2 test jobs fail on one over-tight memory test, fixed locally. Do not mark it ready or merge it; the owner does. Never create `SFTP_ENABLED`; `CUERCODE_DEPLOY_ENABLED` stays off until #210 is finished and checked.
Local, not yet sent: `6e5ea15`..`3efc262` (round twenty-five passed up to `8316379`; the secret scan needs `3ef268b`, so send the range in one go after round twenty-six).
1. **Opus check in flight** (round twenty-six) of `8316379..3efc262`.
2. **Opus builder in flight** in this folder: decision 0085, rest of #210 package B (plans, prices, limits), then C and D. Do not edit its files while it runs.

### Next (order)
1. Send `3efc262` if round twenty-six passes → check the builder's commits → send.
2. Remaining #210 packages (upgrade rules, installer, tester access, documents) → check → send.
3. Codex over everything since `82855d0` → real-browser and polish pass (#137, #163) → tell the owner #202 is ready for their merge.
- Go2My.Link needs: its issues #358-#363.
- Secret scanner: a global exception without `targetRules` skips whole files (gitleaks 8.30.1); fixed in `3ef268b` (#180).
- Stopped containers not restarted by us: `g2ml-local-web`, `g2ml-local-mysql`, `g2ml-m337-db`; three empty reviewer containers `r18rv-*` remain.
- Move finished review reports in `.claude/plans/` to `history/` with an outcome line.
- Each server copy's cron lines must declare `CUERCODE_SITE_COPY` (docs/INSTALL.md).
- Owner to add to Go2My.Link key scopes: `account:read`. Alpha database must never be a copy of live. Go2My.Link must return the short address and QR id from its look-up (its issue 276).
- Only GitHub can prove: the database-test jobs and the deploy gate (#155, #174).
- Model tiers (decision 0001): gather = Sonnet/Haiku medium; plan = Opus high; build = Sonnet/Haiku medium (money and security = Opus); every check or review = Opus.

### Waiting on the owner
Deploy secrets `SFTP_KNOWN_HOSTS` (org) and `SFTP_REMOTE_BASE` (repo) ; **NEVER create the variable `SFTP_ENABLED`** (the old upload workflows on `main`, `beta`, `alpha`, `release-candidate` would upload old code, untested, without checking the server's identity; verified 2026-11-30; the new switch name comes with #210); re-run the failed secret-scan check on Dependabot PR #152; ask DreamHost about libbrotli (#150); after deploy open `/admin/` and read "Visitor address check" and compare the Cloudflare ranges with cloudflare.com/ips; apply the database upgrades (including `0003` and `0004`) straight after the first deploy; enter the Microsoft details on `/admin/settings/` and add the DreamHost cron job; #136 decisions; the 9 legal placeholders (#38); GitHub App for #121; `abuse@` mailbox before dynamic QR; approval to delete the old backup branch and stale Dependabot branches; whether the privacy page should name Cloudflare. Full list: queue file section F and the first-launch plan.

### Standing rules to keep following
Plain English; report at each commit and keep going in the same turn; every owner decision is written to `docs/decisions/` and the issue before moving on; search `docs/decisions/` before asking; one session at a time in this folder; owner reserves pushes (except decision 0008), PRs, merges, tags, releases, deletes; set a watchdog on anything that finishes later; Codex review is owed on everything and the owner's no-PR-stacking rule applies (one `work-in-progress → alpha` PR later).

### Cold start
1. `git status`, `git log --oneline origin/work-in-progress..HEAD`. 2. Read the first-launch plan. 3. `php tests/run.php`. 4. `gh issue list --state open`.
