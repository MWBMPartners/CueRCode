# 🤝 CueRCode — Session Handoff

> **Read this first when resuming from a cold start.** Current state only, overwritten as the work moves (owner's rule, 2026-11-04/17). History is in `.claude/plans/history/HANDOFF_archive_2026-11-25.md`; what shipped is in `CHANGELOG.md`; decisions are in `docs/decisions/` (one file each, README index); what is and is not done is in the GitHub issues. Cite issue numbers and commit hashes, not line numbers.
> Companion docs: `PROJECT_ROADMAP.md` (master plan), `.claude/plans/first-launch-plan.md` (the live plan to first launch, once written), `.claude/plans/new-install-readiness-queue.md` (install queue), `.claude/plans/7n-admin-commerce-plan.md` (admin and commerce plan), `docs/INSTALL.md` (fresh-install runbook), `LAUNCH_DECISIONS.md`.

## 0. ⚡ LATEST — 2026-12-23

**Plan 1.2 stage 5 built** (#232, rewrites and removes user data: older codes, pictures and dynamic styles encrypted; changing the content key; `_functions/fn_content_reseal.php`, Step 17 of the every-minute job, read-only page `/admin/code-encryption/`, `docs/INSTALL.md` "Changing the content key"). No upgrade. **Does nothing while the encryption switch is off.** Unit suite 15,331/15,336 (5 known on PHP 8.3); all 26 database scripts pass on MariaDB 10.11 (`dynamic_qr` with its PHP 8.4 call swapped in a temporary copy); admin page and privacy page seen in a real browser at six widths, light and dark (no CDN access here, so icons were not seen). Not run: MySQL 8.x, MariaDB 10.6, PHP 8.4+. Committed, not pushed. Owed: GitHub issue update, Opus check, Codex. **Before the switch goes on: back up the database AND `_uploads/qrcodes/`.** Lead choices to confirm: nothing is moved while a copy heard from in the last day writes with another key; codes under 10 minutes old wait; codes that cannot be opened are left and reported; old codes with a known maker get no last day; the 7 days count from when each old code is dated, and only once the switch is on. `e322370` (picture sweep) read through again: no defect found. Next: stage 6.

**Verified review of `27f4731`/`a22bd3a` fixed** (#232, deletes user data): the daily picture sweep looks up every file first and removes nothing when too many are unknown (restored backup; limits are constants in `fn_code_retention.php`), never one newer than the newest code; it now also removes old files of set-aside records and unused files of live ones; a replaced dynamic picture record is emptied as it is set aside; clocks over an hour apart stop the job and the sweep. `docs/INSTALL.md` restore warning covers pictures. No upgrade. Unit suite 15,255/15,260 (5 known on PHP 8.3); all 25 database scripts pass on MariaDB 10.11 (`dynamic_qr` with its PHP 8.4 call swapped in a temporary copy). Admin card's clock warning seen in a browser at six widths, light only. Not run: MySQL 8.x, MariaDB 10.6, PHP 8.4+. Committed, not pushed. Owed: GitHub issue update, Opus re-check, Codex. Known limit: a restored backup missing only a few codes (up to 5, or up to 50 and 5%) is not noticed once newer codes exist, hence the INSTALL warning.

**Plan 1.2 stage 4 built** (#232: keeping times, the deletion job, real deletion; `_functions/fn_code_retention.php`, Step 16 of the every-minute job, `_includes/cli/code_retention.php --dry-run`, settings section "How long QR codes are kept", admin home card, privacy section 7). No new upgrade. **It deletes data as soon as it is deployed with `0047` applied** (unsaved codes past their date; never codes without a date). Unit suite 15,234/15,239 (5 known on PHP 8.3); all 25 database scripts pass on MariaDB 10.11 (`dynamic_qr` with its PHP 8.4 call swapped in a temporary copy); changed pages seen in a real browser at six widths, light and dark. Not run: MySQL 8.x, MariaDB 10.6, PHP 8.4+. Committed, not pushed. Owed: GitHub issue update, Opus check, Codex. Next: stage 5 (old rows and undated codes), then 6 (account's own choice, clearer Save button). Lead choices to confirm: limits 1 to 3650 days; a confirm tick when shortening; a code made with an API key that has no account counts as an account's; two redraws at once now give the second a 409.

**Verified review of `32eabd5` fixed** (#225/#232): every redraw has its own file name (one list of names: `uploadsPictureFileUuid()`), pictures written under a temporary name first, erasure retries every file of a code, unlinked dynamic pictures tidied. Unit suite 15,112/15,117 (5 known on PHP 8.3); `content_store`, `qr_code_owner`, `account_erasure_upgrades`, `dynamic_qr_review_fixes` pass on MariaDB 10.11. Committed, not pushed. Owed: GitHub issue update, Opus check, Codex.

**Verified review of `3772947` fixed** (#225/#232): unstored pictures no longer reported as kept; failed redraws keep the good file; erasure removes unrecorded files; export buffer encrypted; dynamic styles encrypted when the switch is on (decision 0113, no upgrade); switch refused for unheld key names. Unit suite 15,085/15,090 (5 known on PHP 8.3); all database scripts pass on MariaDB 10.11 (`dynamic_qr` with its PHP 8.4 call swapped in a temporary copy). Not run: MySQL 8.x, MariaDB 10.6, PHP 8.4+. Committed, not pushed. Owed: GitHub issue update, Opus check, Codex. Plain styles saved earlier are not converted (stage 5).

**Stage 2 review fixes (`a9b2692`) and plan 1.2 stage 3 built** (new codes and pictures encrypted, behind the Global Admin switch `content_encryption_every_copy_ready`, shared, off by default). Committed, not pushed. **Do not turn the switch on** until every copy, `main` included, runs this program with the same content key. It can only be set on live. Owed: GitHub issue update, Opus check, Codex. Stages 4+ not built.

**Plan 1.2 stage 2 built** (groundwork: upgrade `0047`, `_functions/fn_content_store.php`, plain and encrypted records both read; nothing new is encrypted yet). Contents use only `CUERCODE_CONTENT_KEYS` (decision 0111): the plan's "no list, use ENCRYPTION_KEY" fallback is not built. Committed, not pushed. Owed: GitHub issue update, Opus check, then Codex (stages 1 and 2). Next: stage 3. `0047` must be renumbered if the owner's unpushed local work also uses it.

**Plan 1.2 stage 1 built** (`store: false` on `/generate` and `/barcode`; bulk items are no longer recorded; `.claude/plans/retention-and-encryption-plan.md`). Committed on `work-in-progress`, not pushed. Owed: GitHub issue update, Opus check, then Codex.

### Owner's current requests (2026-12-23)
1. Use GitHub Security and fix what it flags (#221). 2. One dependency PR per target branch, then merge: the `release-candidate` one (#224), then #222, #223, and `main` (#199, brought to 4.39.7) LAST, watching every check before and after. 3. Bring over `docs/sign-in-duration-note` (done). 4. Make CueRCode usable by our own apps (#225), **interleaved** with first launch; **Go2My.Link first**.

### Dependency PRs (billing fixed, about 11:00 UTC)
- Merged, all checks green before and after: #224 (`release-candidate`, `ba88ae7`), #223 (`alpha`, `4b72542`), #222 (`beta`, `941c650`). #201 closed (contained in #224).
- **#199 (`main`) still 4.39.5.** `@dependabot recreate` from the session was neutralised by GitHub safety filtering (do not work around it). Asked the owner: run it themselves, or merge as is.
- Owner to delete stale branches `dependabot/github_actions/{alpha/github-actions-all-459db3049e, release-candidate/github-actions-all-62ac324e47}`.

### Still waiting
- **Work built locally is not on GitHub** (`e11ae57`, `d519dc1`, decisions 0092-0104): the owner will push it later; carry on meanwhile.

### Done today
- `508939c` (sign-in length note) is on `work-in-progress`. #201 closed (#224 contains it); deleting its branch was refused to the session.
- Standing rules of 2026-12-23 in CLAUDE.md; `HANDOFF.md`, `GEMINI.md`, `QWEN.md` pointers added.
- Integration plan: `.claude/plans/first-party-integration-plan.md`. Issues: #225 (umbrella), #226 (download headers), #227 (session ids).
- #226 fixed `6755713`; #227 fixed `dc0a66e`, then review findings fixed `559c7d3`, `d9a450a` (**upgrade 0045 removed**: no number clash; old log rows are cleaned by the live copy's email-queue job instead). Opus re-check in flight; Codex owed. Not verified on PHP 8.4-8.6 or the CI databases. `dynamic_qr` and `round_thirteen_fixes` database scripts fail here on PHP 8.3 and did so before this work.
- Log clean-up fault (one long address stopped it) fixed `f1fa7a9`. #228 (code ownership) built `e8afa83` (**upgrade 0046**, apply straight after upload). Opus check of both in flight; Codex owed. New #229: suspended accounts' API keys still work; fix in flight.
- To confirm with the owner (#228, cautious defaults): erasing an account also deletes codes it made but never saved; data download includes them; the new privacy 2.4 sentence.
- #229 (inactive accounts' keys) `aeda983`; #228 erasure follow-up `ca60b73`. Unit suite 14,789/14,794 (5 known PHP 8.3 failures). MySQL not run on these two; no CI runs on `work-in-progress`. Opus check in flight; Codex owed.
- Opus check of `aeda983`/`ca60b73`: 3 Medium, 4 Low on erasure; fix in flight.
- #230 (API description matches code, contract test) `d7b6d1a`; API dates are now RFC 3339; a wrong key on `/bulk-generate`, `/types`, `/formats` is 401. Opus check next.
- #230 review findings (4 Medium, 4 Low) fixed `fc3b91e` (cherry-picked); unit suite 14,926/14,931. Not yet re-checked; account page not seen in a browser.
- Combined code at `f2f4c52`: unit 14,926/14,931 (5 known on PHP 8.3); all database scripts pass on MariaDB 10.11 (`dynamic_qr` with its PHP 8.4 call swapped in a temporary edit, 307 checks). `round_thirteen_fixes` passes on a clean server. Not run: MySQL 8.4, MariaDB 10.6, PHP 8.4+. Opus re-check of the last two fix commits in flight.
- Re-check result fixed `0528790` (refused keys counted separately). Low leftovers: #231. Next: plan item 1.2 (encrypt code contents, keeping time, delete anonymous after 30 days; decisions 0106, 0108): Opus plan first.
- #232 stage 1 `8ecc4f0`; review fixes `81b461a` (contents no longer reach the error log; old error rows not cleaned) and `71b2bc7` (#233 test-setup fault fixed). Next: stage 2 of `.claude/plans/retention-and-encryption-plan.md` (upgrade 0047: renumber if the unpushed local work uses it).
- Accounts erased before `ca60b73` still hold code contents (one-off clean-up only if real ones exist).
- Decisions 0105-0108 (app sign-in, encryption and keeping time, key expiry, anonymous 30 days). Next build: keep less data (plan item 1.2).
- Owner to delete `dependabot/github_actions/release-candidate/github-actions-all-62ac324e47`. Self check-in set for billing (trigger `trig_01Y96zR3cWv3mMZKCc8adfiJ`).
- Not readable from the cloud session: code-scanning and secret-scanning alert lists (ask the owner to paste any).

### Older notes (2026-12-01 to 2026-12-14, partly out of date)
- **2026-12-14 (#221):** consolidated PR #202 merged into `alpha` (`af8f996`, 16 checks green; alpha post-merge CI, CodeQL, Semgrep, lint, version-bump all green; deploy skipped as intended). #152 closed (superseded). `work-in-progress` recreated from `alpha`. CodeQL workflow fixed (4.39.5, no more ignored failures, scans workflow files). **Still open:** the 16 code-scanning alerts + 1 vulnerability — this session cannot read them (API blocked; a workaround workflow was refused, correctly); owner to paste them. Dependabot #201 (RC, owner re-runs secret scan) then #199 (main, LAST). Owner switches for Dependabot security updates/alerts/code-scanning default setup still to flip.
- **2026-12-14 GitHub Security trial (#221):** new standing rule = ONE grouped Dependabot/security PR per target branch (CLAUDE.md, device-wide copy, AGENTS, `.OpenAI`, memory); `dependabot.yml` has a security-updates group per branch (live only once on `main`). Dependabot alerts 0, Semgrep 0 findings. Merged beta #200 (after-merge checks watched). **Owner:** switch on Dependabot security updates/alerts, code-scanning default setup, AI secret detection (this session is blocked from those APIs), and tell us what Security → Code/Secret scanning shows. Open Dependabot PRs: #152 alpha, #201 RC (secret-scan flake, owner re-run), #199 main (merge LAST).
**Draft pull request #202** (`work-in-progress` into `alpha`, decision 0064): `53c0cfb` sent (round thirty, end to end: safe with upload and dynamic codes off). Do not mark it ready or merge it; the owner does. Never create `SFTP_ENABLED`; `CUERCODE_DEPLOY_ENABLED` stays off until the round-thirty findings are fixed and the owner has done `docs/INSTALL.md` section 1a.
Local, not yet sent: `bdab506`, `df840b0` (first Global Admin, decision 0091).
1. **Opus builder in flight** in this folder: round-thirty findings (`.claude/plans/launch-round30-review-report.md`). Do not edit its files while it runs.
2. **Codex review in flight** of `82855d0..53c0cfb` in five pieces, background task, on its own clone in the session's temporary folder.

### Next (order)
1. Opus check of the builder's commits and the first-admin commits → send. Fix Codex findings → check → send.
2. Real-browser and polish pass (#137, #163) → tell the owner #202 is ready for their merge.
- Go2My.Link needs: its issues #358-#363.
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
