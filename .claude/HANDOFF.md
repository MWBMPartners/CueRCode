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

### In flight (watched, this session) — 2026-11-30
**Draft pull request #202** (`work-in-progress` into `alpha`, decision 0064) is open at `3559d6a`. Do not mark it ready or merge it; the owner does. First GitHub run: tests, lint, polish, secret scan and Semgrep passed; **CodeQL failed with four high alerts** in three JavaScript files; database-test jobs still running when this was written (monitor armed).
1. **Opus check in flight** (round sixteen) of `3559d6a..504ca21` (#196) on an exported copy.
2. **Opus builder in flight** in this folder: CodeQL alerts, #197, #198, developer note for decision 0065. Do not edit its files while it runs.

### Next (order)
1. If round sixteen is clean on alpha safety: send up to `504ca21`. Then check the builder's commits, send them, and confirm #202 is all green.
2. WP4j whole-feature review (#172) → Codex over everything since `82855d0` → real-browser and polish pass (#137, #163) → tell the owner #202 is ready for their merge.
- Disk space fell very low on 2026-11-29 (another project's temporary files); check `df` before heavy runs. Containers `g2ml-local-web` and `g2ml-local-mysql` stopped then and were not restarted.
- Move finished review reports in `.claude/plans/` to `history/` with an outcome line.
- Each server copy's cron lines must declare `CUERCODE_SITE_COPY` (docs/INSTALL.md).
- Owner to add to Go2My.Link key scopes: `account:read`. Alpha database must never be a copy of live. Go2My.Link must return the short address and QR id from its look-up (its issue 276).
- Only GitHub can prove: the database-test jobs and the deploy gate (#155, #174).
- Model tiers (decision 0001): gather = Sonnet/Haiku medium; plan = Opus high; build = Sonnet/Haiku medium (money and security = Opus); every check or review = Opus.

### Waiting on the owner
Deploy secrets `SFTP_KNOWN_HOSTS` (org) and `SFTP_REMOTE_BASE` (repo) and variable `SFTP_ENABLED`; re-run the failed secret-scan check on Dependabot PR #152; ask DreamHost about libbrotli (#150); after deploy open `/admin/` and read "Visitor address check" and compare the Cloudflare ranges with cloudflare.com/ips; apply the database upgrades (including `0003` and `0004`) straight after the first deploy; enter the Microsoft details on `/admin/settings/` and add the DreamHost cron job; #136 decisions; the 9 legal placeholders (#38); GitHub App for #121; `abuse@` mailbox before dynamic QR; approval to delete the old backup branch and stale Dependabot branches; whether the privacy page should name Cloudflare. Full list: queue file section F and the first-launch plan.

### Standing rules to keep following
Plain English; report at each commit and keep going in the same turn; every owner decision is written to `docs/decisions/` and the issue before moving on; search `docs/decisions/` before asking; one session at a time in this folder; owner reserves pushes (except decision 0008), PRs, merges, tags, releases, deletes; set a watchdog on anything that finishes later; Codex review is owed on everything and the owner's no-PR-stacking rule applies (one `work-in-progress → alpha` PR later).

### Cold start
1. `git status`, `git log --oneline origin/work-in-progress..HEAD`. 2. Read the first-launch plan. 3. `php tests/run.php`. 4. `gh issue list --state open`.
