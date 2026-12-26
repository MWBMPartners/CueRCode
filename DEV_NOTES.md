# 🛠️ CueRCode - Developer Notes

**📅 Last Updated:** 2026-09-24 (watchdog standing rule, #116); previously 2026-09-23 (documentation refresh, #103); previously 2026-09-23 (CI fixes #109/#110 — empty cherry-picks skipped in `security-propagate.yml`; `release-candidate` now fully scanned; AI-assisted working rules, #108); previously 2026-08-04 (Four-tier branch cadence + multi-branch security/Dependabot propagation, #64)

---

## 🔑 Planned: sign-ins last 30 days (owner, 2026-11-30, #213)

- A sign-in is to last 30 days, renewed by use, as in iHymns, with the length set by a global
  administrator. The same applies to Go2My.Link, CueRCode and SIGNula.id.
- Not built yet. Issue #213 holds the details and what must still end a sign-in at once.
- Add a record in `docs/decisions/` when this is next worked on.

---

## 🤖 AI-Assisted Working Rules (2026-09-23, #108)

Work on this repo is done with AI coding tools (Claude Code, Codex). The full
rules live in `.claude/CLAUDE.md` ("Standing Rules"); the live position and task
queue live in `.claude/HANDOFF.md` §0. In short:

- Commit **and push** to `work-in-progress` only; one PR `work-in-progress → alpha` later (no stacked PRs).
- Deep planning with Opus agents one after another; building with Sonnet/Haiku (Opus if complex).
- Every change is reviewed by the *other* AI tool (Codex reviews Claude's work and vice versa) until no issues remain.
- After each task: push, update its GitHub issue, update `.claude/` and `.OpenAI/` memory, update the handoff.
- If one AI tool is unavailable, another can take over from the handoff; switch back and do a full review.
- **Watchdog (2026-09-24, #116):** anything that finishes later (CI runs, merges, deploys, background agents) is watched until it has really finished and its result (including side effects) has been checked. Only then do dependent steps start. Failed, cancelled, timed-out or never-started all count as a problem.
- Codex context: `.OpenAI/` (root `AGENTS.md` points there).

---

## 🌿 Branch Model & CI/CD Cadence (2026-08-04, #64)

CueRCode uses a **four-tier promotion cadence** (ascending maturity):

```
work-in-progress  ──►  alpha  ──►  beta  ──►  release-candidate  ──►  main
 (integration)       (leading dev)          (staging)            (production)
```

- **`work-in-progress`** is the **single long-lived integration branch** (renamed
  from the earlier `working`). Cut short-lived topic branches as needed,
  consolidate them into `work-in-progress`, and promote with **one** PR
  `work-in-progress → alpha`. Keep it synced with `alpha` (merge `alpha` in
  before starting new work) so its promotion PRs show only the new diff.
- **`alpha → beta → release-candidate → main`** are the four permanent tiers.
  Each up-chain promotion is **owner-gated**.
- **Scanning:** `codeql.yml` (JS) and `semgrep.yml` (PHP+JS) trigger on
  push/PR to **all four** permanent tiers. `ci.yml` (PHP lint + test suite +
  gitleaks secret scan) is a separate, narrower-reaching workflow file - see
  the correction directly below for exactly which branches actually have it.
  - **Correction (2026-09-25 audit, stand-in review):** an earlier version of
    this note had the `ci.yml` branch list backwards. Checked directly
    against the repository (`git cat-file -e <branch>:.github/workflows/ci.yml`):
    the file exists on `work-in-progress`, `alpha` and `release-candidate`
    ONLY - it has NOT been copied onto `beta` or `main`. (Having the file on
    `work-in-progress` does not make it run on pushes there: its trigger list
    only names the four permanent tiers, so it runs on the
    `work-in-progress` → `alpha` pull request, not on the branch itself.) So a push to `beta`
    or `main` gets no automated tests, no PHP syntax check, and no secret
    scan today; those three checks start running on a branch only once it is
    promoted up the chain (`alpha` → `beta` → `release-candidate` → `main`)
    and carries the file with it. (`codeql.yml`/`semgrep.yml` above are
    unaffected by this mistake - they are unchanged and genuinely do trigger
    on all four tiers.) Separately: since 2026-09-23 GitHub has refused to
    start ANY Actions job on this repository (a billing/spending-limit
    problem, not a fault in the workflows), so even where `ci.yml` already
    exists - `release-candidate`, for example - it has never actually
    completed a run yet.
  - **`emoji-ingest.yml`'s schedule only fires once the workflow is on `main`.**
    GitHub only runs a `schedule:`-triggered workflow from whatever the
    repository's default branch is (currently `main`) - a copy of the workflow
    sitting on `work-in-progress`/`alpha`/`beta`/`release-candidate` will not
    fire on its cron until it has been promoted all the way to `main`. This is
    a GitHub platform behaviour, not a bug in this repo's config.
- **Dependabot** (`.github/dependabot.yml`) declares one `target-branch` block
  per tier, so github-actions version-update PRs open against **all four**
  branches (config is read only from the default branch `main`).
- **Security-fix propagation** (`.github/workflows/security-propagate.yml`):
  Dependabot *security* updates only ever target `main`. When a
  security/dependency PR merges into `main`, this workflow cherry-picks it onto
  `alpha`/`beta`/`release-candidate` and opens a PR against each (conflict →
  tracking issue). It only cherry-picks an already-merged `main` commit — no
  untrusted PR code runs — and no-ops cleanly when a tier is already patched.

- **Runners — always `ubuntu-latest`:** every workflow job (including the SFTP
  deploy in `deploy.yml`) runs on **`ubuntu-latest`** — the project standard. Any
  new or edited workflow MUST set `runs-on: ubuntu-latest`; do **not** use macOS,
  Windows, or self-hosted runners without an explicit, documented reason. As of
  2026-08-04 all 8 workflows / 10 jobs comply.

See `.claude/HANDOFF.md` §0 for the current branch tips, the stale-branch
cleanup list, and the outstanding owner actions (protect `release-candidate`,
delete stale branches).

---

## 🧪 Separate copies of the site: live, alpha, beta and rc (#210, 2026-11-30)

Decisions 0071, 0072, 0079-0083; plan `.claude/plans/test-copies-plan.md`.
Each copy (live, alpha, beta, release-candidate "rc") is a whole separate
copy of `web/` on the server, and all of them share the live database.

### The upload's switch (P0)

- The upload is armed only by the **repository variable
  `CUERCODE_DEPLOY_ENABLED`**. **Never create `SFTP_ENABLED`**: the older
  `deploy.yml` still on `main`, `beta`, `alpha` and `release-candidate` reads
  it and would upload alpha's code into the folders the live site runs from.
- The SFTP secrets live in the **GitHub Environment `sftp-deploy`** only.
  Older copies of the workflow have no `environment:` line, so they can never
  read them. Only the upload job reads secrets (`tests/test_deploy_copies.php`).

### Which copy is this? (P1, `_functions/fn_site_copy.php`)

- `siteCopyCurrent()` answers `live`, `alpha`, `beta`, `rc` or `unknown`:
  from the copy folder's name (two levels above `_functions/`), else from the
  `.cuercode-copy` marker file in that folder (first line). A marker that is
  not a copy name, a marker naming another copy, a cron line's
  `CUERCODE_SITE_COPY` (command line only) naming another copy, or a
  credentials-file constant `CUERCODE_SITE_COPY` naming another copy, all
  give `unknown`; so does finding nothing. **Nothing from the request is ever
  read** (no headers, no host name, no address).
- **Unknown** saves nothing (settings, plans, prices, people's limits), runs
  no timed jobs, and sends nothing to Go2My.Link (`copy_unknown`). Admin pages
  show a red notice saying why.
- **Test copies** (alpha, beta, rc) run no timed jobs and save no plans,
  prices or people's limits **for now** (copy-aware jobs come in P5, per-copy
  plans and limits in the rest of P3; the rules live in `siteCopyMayRunJobs()`
  and `siteCopySaveRefusal()`). Since P3 part 1 they DO save settings, into
  their own rows (next section).
- The cron jobs (`process_email_queue.php`, `dynamic_qr_daily.php`) stop
  before the start-up code on any copy but live, with exit code 1 and one
  plain sentence. `--help` and bad options still answer first.
- The old guesses are gone: `go2mylinkSiteCopyMarker()` (cron variable alone),
  `go2mylinkTestCopyName()` (`public_html_dev_alpha` in the web folder, an
  `alpha.` site address) and the folder test in `public_html/infoAppVer.php`
  (whose "Alpha"/"Beta"/"Release Candidate" label now follows the copy).
- Functions that call out take a `'siteCopy'` option in tests (it replaced
  the old `'server'` option); `go2mylinkReadSettings()` takes the copy as its
  third argument.

### Each test copy's own settings (P3 part 1, `_functions/fn_site_copy_values.php`)

- **Table:** `tblSiteCopyValues` (upgrade `0040`): one row per setting a test
  copy has given its own value (`siteCopy` alpha/beta/rc, `dataKind`
  `setting`, `rowKey` = the setting key, `valueText`, `valueType`,
  `isEncrypted`). Secrets are encrypted with `encryptValue()` exactly as in
  `tblSettings`. `dataKind` leaves room for plans, prices and limits.
- **Decision 0083's groups** (`siteCopySettingGroup()`): `own` (addresses,
  keys for outside services, `paypal_mode`, `email_enabled`,
  `dynamic_qr_enabled`, `trusted_proxy_ips`, `api_cors_allowed_origins`,
  `debug_mode`, every `*_cache` and `sso_*_client_id/secret`) is never
  borrowed: not set on a test copy = not set (getConfig() returns the
  caller's default, so the feature is off) and the settings page lists it;
  `paypal_mode` always reads `sandbox` on a test copy and `live` is refused.
  `shared` (the daily link-check cap, shares and allowances, every keeping
  period, the jobs' bookkeeping rows) always reads live's and is refused on a
  test copy (shown read-only). Everything else is `follow`: live's value until
  changed on the test copy; **Use live value** (`adminSettingsUseLiveValue()`,
  audit action `setting.use_live`) drops the copy's row again.
- **One reader:** `getConfig()`, `getConfigGroup()`, `getAllConfig()`,
  `configStoredValueState()` and `setConfig()` go through
  `siteCopySettingEffective()`; the places that need fresh or locked rows use
  `configReadRows($keys, $lock)` (the admin loader with `FOR UPDATE`, the
  dynamic switch, the watched-settings fingerprint, the plans screen's
  currency and plan-key reads with `LOCK IN SHARE MODE`, the human-check
  command-line switch). On a test copy only the copy's own rows are locked;
  live's are read, never locked or written. The only direct `tblSettings`
  readers left are the installer and upgrade tool, the debug fallback (live
  only) and the visitor-details mark (shared bookkeeping, live jobs only).
- **Live never reads `tblSiteCopyValues`:** every function answers at once for
  live and unknown copies. `site_copy_values_real_mysql.php` scenario C proves
  it with the server's own query log.
- **Table missing or unreadable** (`siteCopyValuesProblem()`): a test copy
  shows live's `follow`/`shared` values, keeps `own` unset, refuses every save
  and shows a red banner on its admin pages (`siteCopyValuesBanner()`,
  Go2My.Link D-071). Live is unaffected.
- **Audit:** a test copy's setting rows name it in `entityKey`
  (`siteCopyAuditKey()`: `alpha:site_url`), so live's dynamic-code switch only
  counts live's own "Test connection" and changes, and a test copy only its own.
- **Pacing (round-twenty-one L7):** `tblGo2MyLinkCalls.paceKey` (upgrade
  0040) is `''` for live and `go2mylinkPaceTag()` (16 hex characters of a
  SHA-256 of the copy's Go2My.Link address and key) for a test copy, so a test
  key's minute and "wait" (429) never hold live back. Only live counts the day.
  Before upgrade 0040 live counts exactly as before and a test copy's call is
  held back ('busy').
- **Tests (in-process):** `siteCopyValuesPretend('alpha')` (command line only)
  makes the layer act as another copy; the real page is run as alpha with
  `CUERCODE_DEV_SITE_COPY=alpha`.
- **Plans and prices (#210 package B, `fn_site_copy_plans.php`):** a test
  copy's changes to a plan (dataKind `plan`, rowKey = planKey) or a price
  (`price`, rowKey = priceKey) are kept in `tblSiteCopyValues` as a JSON
  object of only the columns that differ from live (`siteCopyOverlayMerge()`;
  the allowed columns are `siteCopyPlanColumns()` and
  `siteCopyPriceColumns()`), laid over live's rows when read
  (`siteCopyOverlayList()`): the admin loaders, the pricing list and
  `planByKey()`. A test copy never writes or locks live's plan or price rows;
  in a save it locks its own row. `planByKey()` on a test copy gives the
  stricter plan (`siteCopyStricterPlan()`: features on only in both, limits
  by `siteCopyPlanLimitDirections()`, -1 = no limit), so `limitFor()` and
  `featureEnabled()` apply D-086 with no change. Creating, copying or
  deleting plans, new-currency prices, retiring or deleting prices
  (`siteCopyPlansLiveOnlyRefusal()`) and one person's own limit
  (`siteCopyMemberLimitRefusal()`, decision 0078) are live only. Features and
  limits have no edit screen (on live either), so a test copy's own limits
  can only differ once one exists; the reading side is built and tested.
  Round 27 M1: a price's change is kept under `siteCopyPriceRowKey()`
  ("<planID>:<priceKey>"), because a price key is unique only within its
  plan. L3: inside a save, counts of live's subscriptions, payments and
  purchases lock only on live (`adminPlansUsageLockClause()`). L2: API key
  rows store live's limits (`liveLimitFor()`, from the plan's
  `liveLimits`); a test copy applies `apiKeyCopyRateLimits()` (the stricter
  of the stored and its own) in `validateAPIKey()`.
- **Which copy wrote each row (#210 P4, upgrade 0042, `fn_site_copy_rows.php`):**
  `siteCopy` (`live`, `alpha`, `beta`, `rc`, `unknown`; default `live`) on
  `tblEmailQueue`, `tblQRRedirects`, `tblAbuseReports` (rows that are acted
  on) and `tblActivityLog`, `tblErrorLog`, `tblAdminAuditLog` (log lines).
  Every INSERT into them takes its column, placeholder, type letter and value
  from `siteCopyRowTag('<table>')` (`$copyTag['column']` straight after the
  column list's bracket, `$copyTag['mark']` after VALUES'); a source check in
  `tests/test_site_copy_rows.php` fails on an INSERT that does not. Before the
  upgrade live's INSERTs are byte-for-byte as before (the tag is empty) and a
  test or unknown copy writes no acting row (log lines are still written: they
  are never acted on, and a test site must be able to apply 0042 itself). A
  code also keeps `shortLinkBase`, the short-link address it was made with;
  its picture and short address are printed from it
  (`dynamicQrShortLinkBaseOf()`), else from the setting (codes made before).
  Every read of a code uses `dynamicQrRowColumns()` (stand-ins `'live'` and
  NULL before the upgrade); `siteCopyRowForeignRefusal()` stops a copy
  changing, drawing, or settling (held codes) another copy's code (409
  `MADE_ON_OTHER_SITE`), and `siteCopyRowOwnSql()` keeps a query to this
  copy's rows (scan totals; the jobs in P5).
- **Jobs by copy (#210 P5):** every known copy runs both cron jobs
  (`siteCopyMayRunJobs()`); a test copy only once upgrade 0042 is applied
  (`siteCopyJobDatabaseRefusal()`, asked after start-up). Each step reads its
  own copy's rows (`siteCopyRowOwnSql()`, `siteCopyRowOwnRedirectSql()` for
  the link-check queue) and each per-code Go2My.Link step refuses another
  copy's code (`siteCopyRowForeignRefusal()`: takedown and erasure leave it
  'waiting', restore refuses). Locks and "ran" notes are per copy
  (`siteCopyScopedName()`: live's names unchanged, `alpha:<name>` otherwise).
  Live only (`siteCopyRunsSharedJobs()`): email-queue clean-up (a test copy's
  gateway maps those steps to `emailQueueHousekeepingLiveOnly()`), the daily
  purges and monitoring email, the stuck-takedown and hold-up alerts, and
  `dynamicQrCopyJobsWatch()`. **Why a stopped test copy cannot leave a
  dangerous or deleted-account code working unnoticed:** its codes are on its
  own Go2My.Link account and only its jobs can reach them, so (1) it lets no
  code go live while its every-minute job is older than 10 minutes or its
  daily job older than 26 hours (`siteCopyJobsRunningRefusal()`; switching
  off still works); (2) live's re-check takes over any test code 48 hours
  overdue (`dynamicQrRecheckCopySql()`) and suspends a harmful one in the
  database; (3) live's watch emails the Global Admins about overdue
  takedowns, switch-offs, live waiting checks or stopped jobs with working
  codes. What it cannot do is take the link down itself: that needs the
  copy's own Go2My.Link key (or the Go2My.Link dashboard). CueRCode's own
  automatic suspension (`actorType` 'system') is no longer refused on a test
  copy; an admin's still is (decision 0078).

**An unmarked developer checkout** (folder `web`, no marker) is **unknown**:
it shows live's values except the 'own' group (decision 0085: no addresses,
keys, payment mode or switches, not even live's), saves nothing, runs no
jobs, sends no email, calls no outside service (`siteCopyOutsideCallRefusal()`
in every function that opens a connection; `tests/test_site_copy_unknown.php`
fails if one does not ask) and refuses the forms that need the human check
(`humanCheckCopyUnknownRefuses()`), unless the check is switched off for
every copy. A signed-in Global Admin sees a red banner on every page
(`_includes/header.php`). To work locally,
either set `CUERCODE_DEV_SITE_COPY=live` (or `alpha`, ...) in the shell that
runs PHP's command line or `php -S` (it is ignored anywhere else, and ignored
whenever a folder name or marker exists, so it can never change a copy on the
server), or create `web/.cuercode-copy` holding the copy name (it is never
committed: `.gitignore`). `tests/bootstrap.php` and
`tools/ci/run-integration-tests.sh` set `CUERCODE_DEV_SITE_COPY=live` unless it
is already set, so the tests behave as before.

### Unset own settings are off on a test copy (#210 part 2)

- `siteCopySettingDefaultIsOff($key)`: on a test copy, an 'own' setting is
  never the caller's default. `getConfig()` returns `configOffValue(type)`
  (`castSettingValue('', type)`: '', 0, false, []) when it is unset, when the
  read fails and when its value cannot be decrypted; `getConfigGroup()` and
  `getAllConfig()` list it with that value. A code default is live's, so this
  is what stops a test copy reaching production through a default.
- `siteCopyLiveFallback($liveAddress)`: for code that falls back to a live
  address when a setting is empty (account links, sign-in callbacks, the
  printed short address): the address on live and unknown copies, '' on a
  test copy. Use it for any new fallback to a live address.

### Round twenty-five fixes to the per-copy layer (#210)

- **Email (M1):** `emailCopyRefusal()` (fn_email.php) refuses on every copy but
  live, first thing in `queueEmail()` and `sendEmailNow()`. The queue is shared
  and only live's job sends it, with live's account. When decision 0075's
  tester list is built, this is the one place to let a test copy queue email
  to the listed testers (with [ALPHA]/[BETA] subjects).
- **Limits (M2):** a fourth group, `stricter` (`siteCopySettingStricterKeys()`,
  key => 'lower' or 'higher' is stricter). `siteCopySettingResolve()` picks
  with `siteCopyStricterPick()`; live wins when either value is not a number
  or live has no saved row (its code default cannot be compared there). The
  test copy's own row comes back as `ownRow` (and `own` from
  `configReadRows()`), so the settings screen shows what was saved and says
  which value applies. `tests/test_round25_review_fixes.php` fails when a
  number setting on the settings screen is not 'own', 'shared', 'stricter'
  or on its short not-a-limit list: classify every new limit.
- **Members (M2, decision 0078):** `siteCopyMemberActionRefusal()` is checked
  first in `dynamicQrSuspend()`, `dynamicQrRestore()`, `abuseReportSubmit()`,
  `abuseReportSetStatus()`, `abuseReportDismissUnknown()`,
  `adminLinkTrustChange()`, `adminLinkReviewFlagClose()`,
  `adminDynamicCodeEndCoolingOff()` and `dynamicQrHeldRun()`. When test
  accounts exist, that function is where they are let through.
- **Pacing (L3):** `go2mylinkPaceTag()` returns '' (live's count) for a test
  copy whose address and key equal live's (`go2mylinkLivePaceSettings()`
  reads and decrypts live's two rows, test copies only, once per request).
- **Settings page (L1):** a visually hidden plain save button is the first
  submit button of each section form on a test copy, so Enter saves.
- **Keys (Info):** `siteCopySettingKeyIsValid()` (lower case, digits, `_`)
  guards `siteCopySettingWrite()` and `siteCopySettingRemove()`.

### Stored pictures, the testers-only lock and the link-check share (P8 part 2, round 29)

- **One uploads folder (decision 0080, `_functions/fn_uploads.php`).** `CUERCODE_UPLOADS_DIR` comes from `uploadsRootFor()`: `<service folder>/_uploads/` when the copy sits in a folder with a correct `.cuercode-service-folder`, otherwise the site's own `_uploads/` (a checkout, the old layout). No symlinks. Stored paths are relative (`qrcodes/<uuid>.png`, `avatars/42.png`); `uploadsResolve($stored, $area)` is the only way a stored file is found: the value is checked as TEXT first (no `..`, no odd characters, the right area; an older full path counts only by its place after the last `/_uploads/`), then only a plain file inside the area folder is returned, never through a symlink. Never `realpath()` or `is_file()` a stored value directly. Bulk ZIPs and logo working files stay in PHP's temporary folder (one request only).
- **Who reaches a test site.** The upload writes one of two locks at the top of the test copy's `public_html/.htaccess` (both contain `TEST COPY LOCK`): CLOSED (`Require all denied`) while the installer is uploaded or when the program lacks the gate pieces (`GATE_READY`: bootstrap runs `siteCopyTesterGate();`, `siteCopyUnknownTestHints()` exists and closes unsure test copies, and the router uses `apiRouteFromRequestUri()`); otherwise TESTERS: a `Require expr` that lets Apache serve only `.php`, folders, missing files (they end at a PHP page or the PHP error page), design files under `/assets/` by type, and `robots.txt`, `sw.js`, `manifest.json`, `offline.html`, with folder listings and **MultiViews switched off** (round 30 M2: with MultiViews on, a host answers `/members-export`, which has no file, with `members-export.csv`, so "no file" would not mean no file). **Never put a single quote in either lock**: the script holds them in single-quoted strings, and bash silently drops one (found by the Docker run: the `in {'...'}` list came out unquoted and Apache answered 500).
- **Unsure test copies are closed to everyone.** `siteCopyTestHints()` looks for any sign of a test copy (folder name, marker, cron or credentials line, the lock words in `.htaccess`); with one, the gate refuses every request, sign-in and Global Admins included (`TEST_SITE_CLOSED`). Live with a broken marker has no sign and keeps its pages (0085, 0086). **A folder named `live` never has a sign** (round 30 M1), even when its marker, a cron line, a copied credentials file or its `.htaccess` names a test copy: closing it would take the real site dark and call it a test site, so it stays an ordinary unsure copy (pages show, protected forms closed, red warning for Global Admins).
- **The gate judges everyone a request speaks for** (round 30 L1): the person signed in AND the owner of an `X-API-Key` header, because the API acts for the key (`authenticateAPIRequest()` takes the key first). Each must be let in (`siteCopyTesterGateDecisionForAll()`); a key that is not a working key counts as somebody who is not let in, so a Global Admin's browser cannot carry a member's key past the gate.
- **API documentation on a test site** (round 30 L5): the testers-only lock refuses `/api/v1/openapi.json` (not a PHP page or a design file), which left `/api/docs/` blank. `siteCopyApiSpecUrl()` gives the docs page and the reference page's raw-description links `/api/docs/openapi.php` on a test copy: a PHP page that loads the start-up file (so the gate runs) and sends the same file with `Cache-Control: no-store`. Live still reads the file itself.
- **One reading of the API route (round 29 H1).** The router takes the route from the PATH (`apiRouteFromRequestUri()`), the same reading the gate judges. Never read `$_GET['route']`: Apache's `[QSA]` puts the visitor's `?route=` after the rewrite's own and PHP keeps the last, which let `/api/v1/auth/login?route=generate` pass the gate as the sign-in route.
- **No new accounts off live (round 29 M1)**: Google and Microsoft sign-in on a test site sign in existing accounts only (`TEST_SITE_NO_NEW_ACCOUNTS`). **A test site without its own human-check keys (round 29 L1)** lets only Global Admins sign in (asked before any password is tried, answered with the ordinary wrong-password words) and pauses the other protected forms.
- **Link-check share (decision 0088).** On any copy but live, `linkCheckBudget()` counts a check with one statement that adds to the day's share AND `tblLinkCheckUsage.testChecks` (upgrade 0044) only while both have room; live's statement is unchanged. Before 0044 a test site makes no check. The setting `link_check_test_sites_share_percent` (0-50, default 10) is shared, so it is changed on live only.
- **Add-only upgrades (round 29 M3).** `migrationAddOnlyProblems()` blanks quoted text and drops back-quoted names, then also refuses an added column with UNIQUE, PRIMARY, CHECK, REFERENCES, FOREIGN, CONSTRAINT or AUTO_INCREMENT, a new table that links to another, and rows added to any table not on `migrationAddOnlyInsertTables()` (empty today). A new table's own keys are allowed (they bind only its own new rows). A column named `default` no longer counts as having a DEFAULT.
- **Proof:** `bash tools/deploy/test-sftp-deploy.sh` (needs Docker; real Apache with PHP and a throwaway MySQL, one address per copy).

### The upload: one full copy per branch (P2, `tools/deploy/sftp-deploy.sh`)

- `deploy.yml` keeps the three gate jobs (PHP checks, unit tests, real-database
  tests; decisions 0025 and 0040), then injects the build information and runs the script. Nothing is minified
  or otherwise rewritten (decision 0084): the server gets exactly the tested files. Every check and the upload
  are in the script so it can be run and tested outside GitHub.
- **Layout:** `SFTP_SERVICE_PATH` is a folder used only by CueRCode, holding
  `.cuercode-service-folder` (line `cuercode-service-folder`), the shared
  `_uploads/` (decision 0080) and `live/`, `alpha/`, `beta/`, `rc/`, each a
  whole copy of `web/` plus `.cuercode-copy`. Branch map: main to live, alpha,
  beta, release-candidate to rc (manual runs only). Anything else is refused.
- **Checks before anything is written:** host, user, port, a full service path
  (not `/`, not a whole home folder, no `.`/`..`/`//`), a pinned host key with
  an entry for that host and port, the service marker, the shared `_uploads`,
  and every code folder non-empty in the source.
- **Two mirror steps,** as in Go2My.Link's script: everything is added or
  updated without removal; then only `CueRCode.net/_functions`, `_includes`,
  `_libraries` and `public_html` are mirrored with removal. `EXCLUDES` keeps
  credentials, the installer lock, password files, `_uploads`/`_backups`/`_logs`
  contents, logs, markers, `.well-known` and `.user.ini` out of both steps
  (their deny-all `.htaccess` files are let through so the folders exist).
- The script uploads from a **private staging copy** (the checkout is never
  changed): `public_html_*` folders are dropped; a test copy's
  `public_html/.htaccess` gets the deny-all lock block on top, its
  `robots.txt` disallows everything and `sitemap.xml` is left out; the
  `install/` folder is kept only for alpha before alpha's
  `_auth_keys/.installed.lock` exists, so every other upload removes it from
  the server. The script refuses a test-copy upload if any `.htaccess` under
  `public_html` grants access again (a sub-folder's `Require` replaces the
  lock).
- **Permissions:** lftp copies each file's local permissions to the server, and
  the staging copy is made while new files are private (umask 077), so the
  script resets it to folders 755 and files 644 (755 where git marks them
  executable). Without that, Apache answered 403 on the live copy in the Docker
  test.
- **Proof:** `bash tools/deploy/test-sftp-deploy.sh` (needs Docker) starts a
  throwaway SFTP server, a client with lftp and Apache 2.4, all named
  `cuer210-<time>-<random>` and removed afterwards, and checks wrong settings,
  dry runs, surviving server files, stale-file removal, the empty-source
  refusal, the installer rule, the test-copy lock as Apache serves it, and
  password sign-in. `tests/test_deploy_copies.php` runs the real script with
  each wrong setting (no network) and checks the workflow.
- The installer reaches alpha behind both the copy lock and its own deny-all
  `.htaccess`; the owner opens `install/` to one internet address for the one
  run (docs/INSTALL.md, section 3).

### The upload after round twenty-two (#210)

- **Staging is from git, not from the folder:** `git ls-files web` is copied
  with tar (content read from the checkout, so the build steps' edits stay).
  A tracked file missing from disk, a sparse checkout or a folder that is not
  a git checkout stops the run (L7); untracked files never go. Anything in the
  stage that is not a plain file or folder (a symlink) stops the run (M1).
- **The `.htaccess` rule is a whitelist** (`HTACCESS_CHECK`, an awk program):
  split lines are joined, comments skipped, and any line whose first word is
  an access directive (Require*, Allow, Deny, Order, Satisfy, Auth*, Limit*)
  must be `require all denied`, `deny from all` or `order allow,deny`, case
  and spacing aside (M2). `tests/test_deploy_copies.php` runs the same
  program with awk on 21 texts.
- **Before writing, the server is checked:** `find -l --maxdepth=2` of the
  service folder (lftp counts the folder itself as depth 1) must show the copy
  as a real folder or nothing; its `.cuercode-copy`, if present, must name
  this copy; `find -l` of the copy must list no symlink (lftp's find does not
  follow them) (M3). So the shared `_uploads` must be found by the
  application, never through a symlink in a copy.
- **Replacing files:** `set xfer:use-temp-file yes` makes lftp write a changed
  file under a temporary name and rename it over the old one (proved in
  Docker: the inode changes, no "Removing old file" line). lftp keeps file
  times, and skips a file whose size and time match, so the stage dates each
  file git sees unchanged by its last commit (`git log --name-only`, once, then
  perl `utime`); changed files keep their own time and are always sent. The
  deploy checkout uses `fetch-depth: 0` for this (L1, L2).
- **No minifying (decision 0084, superseding the shrinking step kept in
  `71a138c`):** no outside tool (npm or any other) runs in the upload job, and
  no file is rewritten except the build-information lines.
  `tests/test_deploy_copies.php` fails if a file-rewriting step comes back.
- `make_repo` in the Docker harness builds throwaway git repositories for the
  bad-checkout cases; section I proves a symlinked or wrongly marked copy
  folder is never written to.

### The upload after round twenty-four (#214)

- **File dates follow the branch (M1):** `git log --first-parent
  --diff-merges=first-parent --name-only`. Plain `git log` lists no files for
  a merge, so a file changed only in a merge kept an older date and, at the
  same size, was skipped by lftp. If the git on the runner is too old for
  `--diff-merges`, the command fails and every file keeps its own time (sent
  every time: slow, never wrong).
- **The service folder must list itself as a real folder (M4):** a symlinked
  `SFTP_SERVICE_PATH` lists only the link, so the copy folder went unseen and
  its checks were skipped. A copy folder missing from the listing is new only
  when `cls -ld` of it answers "No such file"; any other answer stops the run.
- **`HTACCESS_CHECK` reads lines as Apache does (L1, Info):** a split line is
  joined with nothing in between, `[[:space:]]` (tab, vertical tab, form feed,
  carriage return) separates words, a leading byte-order mark is dropped, and
  awk runs with `LC_ALL=C`. Measured in the harness: Apache 2.4 lets everyone
  in for `Requ\` + `ire all granted` and for vertical tabs; for a byte-order
  mark it answers 500 (it does not skip the mark), which the check refuses
  anyway.
- **Control characters in file names are refused (L2):** the server listings
  are read line by line, so a name with a line break could fake a listing line.
- **Temporary names (Info):** `xfer:temp-file-name .cuercode-partial.*.tmp`.
  lftp's own `.in.*` kept the file's ending and is skipped by lftp's mirror
  (its default `mirror:exclude-regex`), so a part-written file was never
  removed; the new name is removed from the code folders by the next upload.

---

## 📏 Coding Standards & Conventions

### 🐘 PHP

- **Supported versions:** PHP 8.4, 8.5 and 8.6; the target stays 8.5 until the host offers 8.6 (decision 0002, `docs/decisions/`). Minimum is 8.4. See "PHP 8.6 readiness and version guards" below.
- **Predefined constants:** Use `DIRECTORY_SEPARATOR`, `PHP_EOL`, `PHP_INT_MAX`, etc. for platform neutrality
- **Code blocks:** Always use full notation (no shorthand `if`/`else`/`for`)
- **Indentation:** 4 spaces (no tabs)
- **Comments:** Detailed inline comments with links to official documentation. Emojis encouraged for section call-outs
- **Modularity:** Shared code in `_functions/` and `_includes/`, loaded via `require_once` with existence checks
- **Database:** MySQLi only, prepared statements for ALL queries
- **Sensitive data:** AES-256-GCM encrypted with salt before database storage
- **URLs:** No `.php` extensions visible to users (use directory-based `index.php` or `.htaccess` rewriting)

### 📜 JavaScript

- **Libraries:** jQuery + Bootstrap 5.3 JS Bundle
- **CDN with fallback:** All CDN resources have local vendor fallback copies
- **AJAX:** Used for dynamic content loading; graceful degradation when JS disabled
- **Comments:** Detailed inline comments matching PHP standards

### 🎨 CSS

- **Framework:** Bootstrap 5.3
- **Custom properties:** CSS variables for theming (`--cuercode-primary`, etc.)
- **Dark mode:** Automatic via `prefers-color-scheme` + manual toggle via `data-bs-theme`
- **Responsiveness:** Mobile-first, Bootstrap grid + custom breakpoints

### 🗄️ SQL

- **Table naming:** `tblTableName` (camelCase with `tbl` prefix)
- **Column naming:** `camelCase` (e.g., `settingKey`, `createdAt`)
- **Engine:** InnoDB with `utf8mb4_unicode_ci` collation
- **Email addresses are matched exactly:** that collation ignores more than capitals. It treats an accented letter, a zero-width space, a control character or a full-width letter as the same as the plain letter. So every look-up or change by a typed email address uses `emailExactMatchSql()` (`_functions/fn_email_match.php`), never `` `email` = ? `` alone. `tests/test_email_exact_match.php` fails on a bare comparison anywhere in the site code (fourth-round review, Medium 1).
- **Timestamps:** All tables include `createdAt` and `updatedAt` datetime columns

---

## 📚 Third-Party Libraries

### 🔲 QR Code Generation

| Library | Version | Source | Purpose |
| ------- | ------- | ------ | ------- |
| 📦 chillerlan/php-qrcode | v5.x | [GitHub](https://github.com/chillerlan/php-qrcode) | Core QR code generation |
| 📦 chillerlan/php-settings-container | v3.x | [GitHub](https://github.com/chillerlan/php-settings-container) | Dependency of php-qrcode |
| 📦 FPDF | v1.86 | [fpdf.org](https://www.fpdf.org/) | PDF output support |

### 📊 Non-QR Barcode Generation (#69)

| Library | Version | Source | Purpose |
| ------- | ------- | ------ | ------- |
| 📦 tecnickcom/tc-lib-barcode | v2.12.0 | [GitHub](https://github.com/tecnickcom/tc-lib-barcode) | 1D + 2D non-QR barcode generation (Code128, Code39, EAN-13/8, UPC-A/E, ITF, Codabar, DataMatrix, PDF417, Aztec) |
| 📦 tecnickcom/tc-lib-color | v2.13.1 | [GitHub](https://github.com/tecnickcom/tc-lib-color) | Colour-model dependency of tc-lib-barcode |

License: LGPL-3.0-or-later (server-side SaaS use only, source never distributed to end users - compatible with the house MIT/proprietary posture; distinct from chillerlan's MIT license, noted here for clarity).

⚠️ **`bcmath` PHP extension**: tc-lib-barcode's PDF417 encoder uses its "numeric compaction" text mode for long consecutive-digit runs, which calls `bcmod()`/`bcdiv()`/`bcmul()`/`bcadd()`. Code128, Code39, EAN/UPC/ITF/Codabar, DataMatrix, and Aztec do NOT use `bcmath` anywhere in their encode path (verified by reading the vendored source - the only call sites are `Type/Linear/Imb.php`, not exposed by this integration, and `Type/Square/PdfFourOneSeven/Compaction.php`'s numeric-compaction branch). `bcmath` is a near-universal PHP extension and CI now installs it explicitly (`shivammathur/setup-php` `extensions: ..., bcmath`) - **verify it is enabled on the Dreamhost production PHP build before relying on PDF417 with long numeric payloads**; if it is ever missing, such a request fails CLOSED with a caught, logged, generic `422 GENERATION_FAILED` (fn_barcode_generate.php's `renderBarcodeToOutput()` try/catch) rather than a raw fatal - every OTHER symbology is completely unaffected.

### 🙂 Emoji Centre-Icon Assets (#67)

| Asset set | Version | Source | Purpose |
| ------- | ------- | ------ | ------- |
| 🖼️ Twemoji (jdecked/twemoji) | v17.0.3 (`b6b55fe`) | [GitHub](https://github.com/jdecked/twemoji) | Curated ~400-emoji starter set for the emoji centre-icon picker (SVG + 72×72 PNG) |

License: **CC-BY-4.0** (Creative Commons Attribution 4.0 International) - unlike every other vendored dependency above, this licence LEGALLY REQUIRES attribution wherever the graphics are used. Satisfied via `/attributions` (footer-linked) + an inline credit under the picker itself. Assets are committed as-is (unmodified, a curated subset only) under `web/CueRCode.net/public_html/assets/img/emoji/` - NOT gitignored, unlike the QR/barcode libraries above, since they are small, static, web-servable image files rather than a PHP source tree. `tools/emoji_vendor_version.json` tracks the exact pinned tag/commit for the scheduled drift-check workflow (#68) to compare against.

### 🌐 Frontend (CDN with local fallback)

| Library | Version | CDN | Purpose |
| ------- | ------- | --- | ------- |
| 🎨 Bootstrap | 5.3.3 | jsDelivr | CSS framework, responsive grid, components |
| 🎨 FontAwesome | 6.x | cdnjs | Icons |
| 📜 jQuery | 3.7.x | jsDelivr | DOM manipulation, AJAX |
| 📖 Swagger UI | 5.33.0 | jsDelivr (SRI-pinned) | Interactive API docs at `/api/docs/` - local fallback also **committed** (not gitignored) under `public_html/assets/vendor/swagger-ui/`, so the page works with no CDN reachable (#111) |

### 📥 Installation (No Composer)

Since Dreamhost shared hosting has no CLI/Composer access:

1. 📥 Download library ZIP from GitHub releases
2. 📁 Extract `src/` directory into `web/CueRCode.net/_libraries/` path
3. ⚙️ Custom PSR-4 autoloader in `_libraries/autoload.php` handles class loading

---

## 📂 Directory Convention

- `_` prefix = 🔒 private directory (not web-accessible, secured via `.htaccess`)
- `public_html` = 🟢 production web root
- `public_html_dev_alpha` / `public_html_dev_beta` = 🧪 restricted development environments
- `public_html_landing` = 🚀 pre-launch coming soon page
- `public_html_redir` = ↩️ redirection-only web root

---

## ⚠️ Known Caveats & Intentional Patterns

### Versioned asset addresses and the inline "scripts run" mark (#206 M1, 2026-11-30)

- Name every local script, stylesheet and icon through `cuercodeAssetUrl()` (`_functions/fn_assets.php`); `$pageJS` and `$pageCSS` are versioned by the header and footer. A literal `src="/assets/..."` in a PHP page fails `tests/test_asset_versions.php`. The picture grids on the generator (site logos, emoji) are deliberately left unversioned: they are data, one file per choice, and an old copy cannot break a page.
- The local fallback copies of jQuery, Bootstrap and Font Awesome are named with the library version in the JavaScript (`?v=3.7.1` ...); bump it with the CDN address (the test checks they agree).
- The "scripts run" mark is the one inline script in the shared header (`CUERCODE_SCRIPT_MARK_JS`). The admin policy names its SHA-256 fingerprint in TWO places, `public_html/admin/.htaccess` (written out) and `adminSendSecurityHeaders()` (computed); change the text and update the .htaccess line. Never add a fingerprint to the SITE policy: browsers then ignore its 'unsafe-inline'.
- The offline worker precaches only `offline.html`; versioned files are kept on first use and a new version replaces the old copy.

### Calls to Go2My.Link: who may use the minute (#209, #212, 2026-11-30)

- Every call goes through `go2mylinkSend()`, which takes a place first (`go2mylinkPaceTake()`). There are three kinds (`CUERCODE_GO2MYLINK_PACE_KINDS`): `priority` may use the whole minute, `member` (a web request) all but the takedowns' reserve, `background` (the command line) all but both reserves. `go2mylinkPaceLimits()` works the numbers out and clamps each reserve so the kind below keeps one call.
- Only a takedown is `priority`: `dynamicQrApplySuspensionLocked()` sets `paceKind` itself, so every suspension (admin, reports, link-safety check, daily re-check, a failed lift) is covered from one place. Never pass `priority` for anything else, or members lose the guarantee.
- The every-minute job runs the takedown step FIRST. A suspended code that is still "pending" is pointed at the neutral page by the tidy step and confirmed by the takedown step on the next run.
- #212 Info: the every-minute job takes `dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, true)` (never waits) AFTER the takedown step and runs Steps 10-14 only while it holds it. A new dynamic-code step goes inside that lock unless it is a takedown.
- #212 M1: a 429 is noted as a pause row (`pausedUntil`). Members and jobs wait for all of it; `priority` waits at most `takedownMaxWait` after the LATEST pause row's `calledAt`, then gets at most `priorityReserve` (at least 1) calls a minute. A 429 to a takedown writes a new pause row, which starts that wait again: that is the back-off.
- #212 M1: the day is counted by the hour in `tblGo2MyLinkCallHours` (upgrade 0027). Every hour that overlaps the last 24 is counted whole (up to 25 hours), so the count is never lower than Go2My.Link's rolling 24-hour count. Members and jobs stop at `perDay - priorityPerDay`; `priority` is never stopped by the day. The admins' email (`dynamicQrGo2MyLinkPauseAlert()`, Step 14 of the every-minute job) uses the `log:go2mylink_long_pause` row of `tblHumanCheckState` for its 6-hour gap.
- #214 (round 24): a takedown's back-off (`dynamicQrTakedownDueSql()`) counts from `dynamicQrTakedownClockSql()`: the later of `suspendedAt` and `suspensionWaitingSince` (upgrade 0041, set by `dynamicQrMarkSuspensionUnapplied()` when a confirmed takedown must be sent again). The stuck-takedown email uses the same clock. A try that called nobody (paced, owner's lock busy, still pending) has its `suspensionTriedAt` put back (M2, L3). Noting a try sets `updatedAt` = `updatedAt`, so it never restarts the tidy step's 10-minute wait. The tidy step uses `priority` for a suspended pending code only while that code's back-off allows and for at most `priorityReserve` codes a run (option `priorityCap` in tests), due ones first; a settle that went through puts the try time back so the takedown step confirms it next run (L4).
- A member's "Update scan totals" takes a place in `tblScanTotalRefreshes` (upgrade 0026) BEFORE each call, with one conditional statement (`dynamicQrTakeScanTotalPlace()`), so presses at the same moment cannot pass the hourly number together.

### Large logo pictures (#205, decision 0068, 2026-11-30)

- The browser shrinker (`assets/js/cuercode-logo-shrink.js`) must not use `blob:` addresses: the site policy's `img-src` allows only 'self', `data:` and https, and Chrome refused the pictures (found in headless Chrome). It uses `createImageBitmap()`, else a data address.
- `logo_max_side_px` has no seeded row (like the link limits): `qrLogoMaxSide()` uses 2000 until a Global Admin saves a value. Profile pictures pass the older 4096 limit to `saveBase64LogoToTemp()` on purpose.
- #207: GD built into PHP holds a full extra copy of a picture while WRITING a PNG and while READING one (36 MB each at 3,000 x 3,000). Release a source picture (`unset()`) as soon as it has been copied, not at the end of the function, or the copies add up. `calculateScale()` alone underestimates the module count; `buildQROptions()` now uses `qrRealModulesPerSide()` so a picture is never larger than asked.
- #207 / decision 0070: the picture cap is applied where pictures are DRAWN (`generateQRCode()`, the PATCH redraw), never in `buildCustomizationFromRequest()`, so kept styles with a larger size still draw (at the cap, with a note).
- #208 M2: every check on an uploaded logo lives in `qrUploadedLogoRefusal()`; a new path that takes a logo calls it, never its own subset of the checks.
- #208 M3: a reader that answers "nothing" when the database fails must also call `readFailureNote($e)` (fn_read_failures.php) if "Download my data" uses it, or the download can look complete while missing that part. A view over a vanished table (error 1356) is how the real-database test makes a table unreadable; a missing table (1146) means "not upgraded yet" and is deliberately not a failure.
- #212 L1: a unit test that draws a picture of 2,000 pixels or more must draw it in a fresh PHP with the site's 128M (`testRunPhpChild()`, `tests/lib/child_php.php`), never in the suite's own process: the suite runs every file in one process, and where GD's memory counts against `memory_limit` (PHP 8.4 Docker images) the memory left depends on every file before it. Check the PHP 8.4 run with `docker run --user 1000:1000` (as root, the folder-permission checks of `test_install_checks.php` cannot fail a write).
- #212 L3: the QR library draws a round module with `imagefilledellipse()` at `(int)(circleDiameter * scale)` pixels. Without the ten-times canvas (`gdImageUseUpscale` false, decided by `qrCircleUpscaleFits()`) that is 3 pixels at a scale of 4, which GD draws as a "+". `qrSmallDotRadius()` changes the radius only there and at a scale of 2; change it only with a before/after read of real pictures by two readers (the CHANGELOG entry for #212 has the method).
- #208 L2: GD built into PHP holds TWO full copies of a PNG while reading it (4 bytes a pixel each), so a 4096 x 4096 PNG needs 128 MB just to open. Check `qrMemoryRoomFor()` before opening a large picture on the server.
- #208 M1: a route that takes a picture is marked `'carriesPicture' => true` in the API route table; its request limit is `apiRequestBodyLimit()` (fn_qr_logo.php), worked out from `CUERCODE_LOGO_MAX_DECODED_BYTES`. A new route that takes a logo or picture must be marked too, or its pictures are refused at 256 KB. Two numbers that must agree should be one number and a formula, never two settings.

### Zero-Deprecation DoD Bar (cycle 10)

PHP 8.4/8.5 zero-deprecation is a hard Definition-of-Done gate. As of cycle 10, zero `E_DEPRECATED` or `E_STRICT` notices are emitted by any file under `web/CueRCode.net/`. Any future change must preserve this bar — run `php -l` and verify no deprecation output before committing. (PHP 8.6 is reported but not yet a hard gate; see "PHP 8.6 readiness and version guards" below and decision 0002.)

### PHP 8.6 readiness and version guards (#151, decisions 0002, 0004 and 0006, 2026-11-18)

**Position:** CueRCode's own code needs no changes for PHP 8.6 (checked against php-src `PHP-8.6/UPGRADING`). The work is guard rails.

- **Scanner:** `php tools/php86-compat-scan.php` reads all PHP in `web/`, `tests/` and `tools/` with the PHP tokenizer and reports code that 8.6 deprecates or changes (full rule list in the file header). Exit 0 clean, 1 findings, 2 usage error. `--path=<dir>` limits scope; `--include-vendored` lists library hits as warnings. Opt out one line with `// php86-scan-ok: <reason>`. Its test (`tests/test_php86_compat_scan.php`) uses bad examples held as strings, never as separate `.php` files, and also checks the whole repo is clean.
- **Deprecations fail the checks:** `tests/bootstrap.php` records any PHP deprecation during the test run as a failure, including one raised inside a child PHP process that a test spawns (the child writes a `CUERCODE-DEPRECATION:` line to STDERR and exits 255; the five spawning helpers turn that into a failed assertion, proved in `tests/test_php_runtime_guards.php`); `tools/ci/php-lint.sh` (shared by `ci.yml` and `deploy.yml`) fails on compile-time "Deprecated:" output, which `php -l` alone hides because it still exits 0.
- **Session settings must stay explicit.** PHP 8.6 turns on strict session mode, HttpOnly and SameSite=Lax by default; 8.4 and 8.5 do not. `_includes/bootstrap.php` sets strict mode and cookies-only with `ini_set()` before `session_start()` (the `.htaccess` `php_value` lines are skipped under FastCGI, so they cannot be the only copy) and sets HttpOnly and SameSite=Lax in `session_set_cookie_params()`. `tests/test_php_runtime_guards.php` reads the source as text and fails if a line is removed; it proves the settings are written in the code, not what a live server sends.
- **CI:** lint and tests run on 8.4, 8.5 and 8.6; `deploy.yml` has a `php-checks` gate (lint plus scan on all three) that the `deploy` job needs. Since #155 (decision 0025) `deploy.yml` also has a `tests` job that runs the unit test suite (`tools/ci/run-tests.sh`, shared with `ci.yml`: every `tests/test_*.php`, but not the real-database tests in `tests/integration/`); the upload waits for both. The 8.6 jobs are `continue-on-error` until the two-green-runs rule in decision 0002 is met (8.6 general availability is due 2026-11-19; until setup-php's `latest` is 8.6, it may serve a release candidate or nightly build). All CI jobs have a 20-minute timeout. **To make 8.6 blocking:** once setup-php's `latest` is 8.6 or higher and 8.6 has passed two runs in a row, remove the `continue-on-error` lines in `ci.yml` and `deploy.yml` in one commit and record a new decision. A red 8.6 result is reported and followed up, not ignored.
- **Scanner known gaps (not detected):** objects passed to `http_build_query()` or `mb_convert_variables()`, session handler methods, and functions passed as strings to callables (e.g. `array_map('is_double', ...)`). `array_walk`, `is_a` and `is_subclass_of` are flagged only when the first argument plausibly is an object or a string literal.
- **JSON error text:** on 8.6 `json_last_error_msg()` adds where the error is, so API error text for bad JSON gains detail. Cosmetic; no test or spec quotes the text.
- **Adopted 8.6 feature (decisions 0004 and 0006):** `clamp()`, through `cuercodeClampInt()` in `_functions/fn_compat.php`, at 35 whole-number sites (files that use it also `require_once` it, and `_includes/bootstrap.php` loads it early). Convention: version helpers live in `fn_compat.php`, carry the `cuercode` prefix, test that the feature exists (`function_exists`), and never declare a global function PHP owns (the scanner flags a global `function clamp(`). `tests/test_php86_adoption.php` proves identical results on every version.
- **Skipped on purpose (reasons in decision 0006):** the decimal clamp in `fn_email.php` (NaN differs); `ZipArchive::openString`/`closeString` (measured 78 MB against 50 MB peak for a 25 MB archive, risky under the 128 MB limit); the new `Uri` classes (URL checks are security); `Time\Duration`, `grapheme_strrev`, `quote_string` (no use); sodium ipcrypt/XOF/KEM (stored data / security); new syntax (8.4/8.5 cannot parse it).
- **Trim change (open, owner question):** on 8.6, `trim`/`ltrim`/`rtrim` also strip form feeds; 8.4/8.5 keep them. 243 calls use the default character list. No code changed yet.
- **Version-guard convention for future code (decisions 0004 and 0006):**
  1. For a new function or class, test it exists, for example `if (function_exists('clamp'))`.
  2. For a behaviour change with no new name to test, use `if (PHP_VERSION_ID >= 80600)` (integer comparison). Leave the existing `version_compare` lines alone.
  3. Never branch on version for anything that writes stored data or makes a security decision.
  4. Every branch needs a test that runs on each version in the matrix.
  5. House style: multi-line, emoji comment block, `@see` link to php.net.

### deploy.yml Build-Info Injection — Marker-Comment Scheme (resolved #47, 2026-07-10)

**Historical note (superseded):** earlier cycles coupled `deploy.yml`'s build-info injection to a literal, case-sensitive `' = NULL'` (uppercase) string match on the four `Repo.Commit.*` assignment lines in `infoAppVer.php`. This was fragile — any reflow/reindent of those lines would silently break the sed substitution and ship `NULL` commit info to production with no error — and it forced those four lines to stay uppercase `NULL` while every other null in the file was house-standard lowercase.

**Current scheme (deep-sweep #47):** each of the four Repo→Commit assignments now carries a stable trailing anchor comment instead of relying on the literal value:

```php
$app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Full"]  = null; // @build-info: commit-sha-full
$app["Application"]["Version"]["Repo"]["Commit"]["SHA"]["Short"] = null; // @build-info: commit-sha-short
$app["Application"]["Version"]["Repo"]["Commit"]["Date"]         = null; // @build-info: commit-date
$app["Application"]["Version"]["Repo"]["Commit"]["URL"]          = null; // @build-info: commit-url
```

`.github/workflows/deploy.yml`'s "Inject commit info into infoAppVer.php" step now matches the `// @build-info: <key>` anchor text (e.g. `s|= null; // @build-info: commit-sha-full|= "${COMMIT_SHA}"; // @build-info: commit-sha-full|`), not the assignment's casing or spacing. This means:

- All four values are now house-standard lowercase `null` in the committed source — no more retained-uppercase exception.
- The file can be reflowed/reindented freely as long as the anchor comment text (`commit-sha-full`, `commit-sha-short`, `commit-date`, `commit-url`) is preserved verbatim.
- The scheme applies identically to **all three** `infoAppVer.php` copies (`public_html/`, `public_html_dev_alpha/`, `public_html_dev_beta/`) — `deploy.yml`'s injection step already runs `find "$STAGING_DIR" -name "infoAppVer.php"` against whichever copy is staged for the branch being deployed (alpha/beta branches get their own commit metadata injected the same way main does).

**Do not remove the anchor comments** without updating `deploy.yml` to match — that is now the only load-bearing part of these four lines.

**Since #210 P2 (2026-11-30):** the upload no longer stages per-branch public folders, so `deploy.yml` injects into `web/CueRCode.net/public_html/infoAppVer.php` only (every copy uploads that folder), and the "Alpha"/"Beta"/"Release Candidate" label is worked out on the server from the copy itself (`fn_site_copy.php`). The `public_html_dev_*` copies stay in the repository for `version-bump.yml` only.

### dev_alpha / dev_beta infoAppVer.php Copies (resolved #47, 2026-07-10)

`web/CueRCode.net/public_html_dev_alpha/infoAppVer.php` and `web/CueRCode.net/public_html_dev_beta/infoAppVer.php` have now received the full standards pass (tabs→spaces, doc header with `Path:`/`@copyright`, `||`/`&&`, lowercase `null` incl. the build-info lines above, section spacing, no trailing `?>`) bringing them in sync with the production copy. All `$app` values (including each channel's own Version Number, `0.1.0`) were preserved unchanged.

### Dev-Environment Access Control — Fail-Closed by Default (resolved #47, 2026-07-10)

`public_html_dev_alpha/.htaccess` and `public_html_dev_beta/.htaccess` previously shipped with `Require valid-user` commented out and no active deny rule, leaving both dev environments unprotected as committed. Both now default to `Require all denied` (Apache 2.4+, with an Apache 2.2 `Order deny,allow`/`Deny from all` fallback) as the active rule. The Basic-Auth block is retained, fully commented, with numbered steps for the owner to create a `.htpasswd` file on the server and switch over. **Before either dev channel goes live, the owner must deliberately opt in** — it is denied-by-default, not open-by-default.

**Superseded by #210 P2 (2026-11-30):** those folders are no longer uploaded. Each test copy (alpha, beta, rc) is its own full copy, and the upload puts a deny-all lock at the top of its `public_html/.htaccess` every time; testers will be let in by a tick on their account (decision 0077), not by a password file.

### Email Subsystem (Microsoft Graph) - Epic E8, #29

`_functions/fn_email.php` implements transactional email via a Microsoft 365 shared mailbox over the Microsoft Graph API, using the OAuth2 **client-credentials** grant (application permission, no signed-in user). Per ProjectBrief §13 this deliberately does **NOT** use PHP's `mail()` function.

**Inert by default.** `email_enabled` (tblSettings, group `email`) seeds to `0`. Every public function in `fn_email.php` fails OPEN the moment the kill-switch is off, the config subsystem isn't loaded, or any Graph credential is unset (the exact state of a fresh install) - `getGraphAccessToken()` returns `null` and `sendEmailNow()` returns `[false, "skipped: ..."]` with **zero network calls attempted**. Nothing sends until an owner completes the setup below.

**Owner setup to activate:**

1. **Register an M365 app** (Microsoft Entra ID / Azure AD → App registrations → New registration).
2. **Grant the `Mail.Send` APPLICATION permission** (not delegated) and have a Global Admin **grant admin consent**.
3. **Create/designate a shared mailbox** the app will send *as* (Send-As), e.g. `notifications@yourdomain.com`. The signed-in app has no user of its own - Graph's `sendMail` targets `/v1.0/users/{mailbox}/sendMail` where `{mailbox}` is this shared mailbox's address.
4. **Configure DKIM and DMARC** on the sending domain (M365 admin center → Exchange → mail flow, or your DNS provider) so mail sent via Graph passes authentication checks at the recipient (Gmail/Outlook increasingly reject/spam-fold unauthenticated bulk mail).
5. **Enter the settings in the admin screen** (never commit real values - all seed EMPTY). Sign in as a Global Admin, open **`/admin/settings/`**, unlock editing with your password, and in the **Email (Microsoft 365)** section fill in (see "Entering secrets" below for how the boxes behave):
   - **Microsoft 365 tenant ID** (`graph_tenant_id`) - the Entra ID tenant ID (Directory (tenant) ID on the app registration's Overview page), or your domain name.
   - **App (client) ID** (`graph_client_id`) - the app registration's Application (client) ID.
   - **App secret** (`graph_client_secret`) - a client secret VALUE (not the secret ID) created under the app registration's "Certificates & secrets".
   - **Sending mailbox** (`graph_sender_mailbox`) - the shared mailbox address from step 3.
   - **Sender name** (`email_from_name`) - the display name recipients see (e.g. "CueRCode Notifications").
   Press "Save email settings", then press **"Check Microsoft connection"** - it must say Connected before you go on.
6. **Turn on "Send emails"** (`email_enabled`) in the same section - tick the confirming box (emails already waiting start sending), save, then press **"Send me a test email"** to send one to your own address (needs email on; at most 5 in 10 minutes).
7. **Set up the queue runner (required)** - the site only ever *queues* emails; nothing is sent until this job exists (#112). *The DreamHost menu names, the PHP path and the shortest cron interval below are **not checked against the live panel/server - confirm when setting up**.*
   - In the DreamHost panel: **Advanced → Cron Jobs → Add New Cron Job**. Choose the site's shell user, give it a title such as "CueRCode email queue", and pick **Custom → every minute** (if the shortest interval the panel offers is longer, emails simply wait up to that long).
   - Command (use the command-line `php`, never `./file` - the deploy does not keep execute permissions; adjust `php84` to the site's PHP version):
     `/usr/local/php84/bin/php /home/<user>/<path>/CueRCode.net/_includes/cron/process_email_queue.php --quiet`
   - Set **"Email output"** to your own address. With `--quiet`, the job prints nothing on a normal run, so you only get an email when something needs attention. While sending is blocked (exit code 4) that means **an email every minute** - an intended outage alarm; pause the job while you fix the cause if it gets too noisy.
   - If the panel offers **"Use locking"** (or "prevent overlapping"), **leave it unticked**. The runner has its own lock, and the panel's lock would stop a new run from even starting - so the runner could never report that an earlier run is stuck.
   - **Run it once by hand with `--check` first** (from SSH, or as a one-off cron job): it tests the database and the settings and shows the queue counts, without sending anything.
   - Fallback for a host without cron: set `email_queue_autoprocess=1`. Since #112 this really works - `bootstrap.php` calls `maybeProcessEmailQueueOnShutdown()` on web requests only - and it sends up to 2 emails at the end of an ordinary page visit, using the same duplicate-proof code as the cron job. It is OFF by default because it adds work to page visits, only runs when people visit (retries stall on a quiet site), and on a server without `fastcgi_finish_request()` the visitor's page keeps loading while the emails send. It is safe (just pointless) to leave it on alongside cron. The fallback also runs the clean-up (#122/#123, under the same lock), but only when sending is switched on - so a host with **no cron job and email switched off gets no clean-up** at all.

**Queue + retry (#112):** `queueEmail()` inserts a `tblEmailQueue` row (status `queued`, `nextAttemptAt = NOW()`). The runner (`runEmailQueueBatch()`, reached from the cron script or from `processEmailQueue()`) then:

- **Claims each due row with one guarded `UPDATE`** that re-checks *everything* at the same moment - still `queued`/`failed`, due now (`nextAttemptAt <= NOW()`), attempts left (`attempts < maxAttempts`). Before #112 the claim checked only the status, so a runner working from an out-of-date list could re-send an email another runner had just rescheduled (ignoring the back-off and losing its attempt count).
- **Re-reads the row after claiming** and uses only those values, re-renders the template fresh (never trusts a stored body), and calls `sendEmailNow()`.
- **Records the result only while the row is still `sending`**: `sent`, or back to `queued` with **exponential backoff** (`nextAttemptAt = NOW() + 2^attempts MINUTES`, via the unit-tested `computeEmailBackoffMinutes()`), or `failed` once `maxAttempts` (default 5) is used up. With the defaults the waits are 2, 4, 8 and 16 minutes, so an email that keeps failing is **given up about 30 minutes after its first failure** (the old "~62 minutes" figure was wrong).
- **Puts back stuck rows**: a row left `sending` for more than **10 minutes** (the runner died part-way) is put back and **counted as one attempt**, because we cannot know whether Microsoft accepted it.
- **"Sending is blocked" problems no longer use up attempts.** The switch being off, missing settings, no Graph token, Graph answering 401/403/404 (bad credentials, missing permission, wrong sender mailbox) or curl not starting: the email is put back unchanged, the run stops, and the runner exits with code 4. (Before #112, every queued email burned through its retries while email was "not configured yet" and ended up permanently `failed`.)
- **Temporary Graph trouble** (HTTP 429, 408, 5xx, a network error or timeout) uses an attempt with back-off and **stops the run early**, so a struggling service is not hammered. Problems with one message (e.g. HTTP 400, a template that will not render) use an attempt and the run carries on.
- **Takes a named database lock** (`GET_LOCK`, one per database) so only one runner works at a time, and raises a **stall alarm** (exit 4) if the lock is held while emails have been waiting more than 10 minutes.
- **Stays inside its minute**: at most 20 emails per run (`--limit`, 1-50) and no new email is claimed after 45 seconds.
- **Skips expired links (#123)**: a waiting email whose one-time link has expired, or has under 2 minutes left, is marked `skipped`, not sent - it would only deliver a dead link. The age is measured on the **database's** clock from `createdAt`, against `fn_auth.php`'s own lifetimes (24 hours for verification, 60 minutes for password reset). It is done in bulk before sending, with a per-email check as a backstop.
- **Keeps only what it needs (#122)**: the stored details (`paramsJSON`, which can include the one-time link) are cleared when an email is sent or skipped, and 24 hours after it is given up. Old records are emptied (30 days for sent/skipped, 90 for given up): the personal details go, the bare record stays (#237). All of this happens under the lock, before sending - see "Email queue clean-up and privacy" below.

#### Email queue runner (`_includes/cron/process_email_queue.php`, #112)

**What it is:** a thin command-line wrapper around `emailQueueRunnerMain()` in `fn_email.php`, where all of the logic and its tests live. It refuses to run under anything but the command-line PHP (a web request, or `php-cgi`, gets `403 Access denied.`) before it loads anything; it also lives in `_includes/`, which has no web address and is deny-all.

**How it stops duplicates, in plain English (three layers):**

1. **The row claim** - the real guarantee. Marking a row "I am sending this" re-checks every condition in one statement, and MySQL makes two simultaneous claims of the same row queue up, so only one can win. Every later update only applies while the row is still "sending", so only the runner that claimed a row can finish it. This works even with no lock.
2. **One lock per database** - a MySQL named lock (`cuercode_emailq:` + a hash of the database name, because lock names are shared by every database on a shared MySQL server). A second run that finds it taken reports "another run is working" and stops. MySQL lets go of the lock by itself if the process dies.
3. **Stuck-row recovery** - uses the existing `updatedAt` column as "claimed at" (no schema change), after 10 minutes.

**Options:** `--quiet` / `-q` (print nothing unless something needs attention - use this in cron), `--limit=N` (1-50, default 20), `--check` (test the database and settings and show queue counts; sends and claims nothing), `--help` / `-h`.

**Exit codes** (when several apply, the most serious wins: 3 > 4 > 5 > 0):

| Code | Meaning |
| --- | --- |
| 0 | Finished normally - including nothing to send, email switched off, and another run already working (the clean-up still runs while email is switched off). **It also covers an email that failed this time but has attempts left and will be retried**: exit 0 does not mean everything was delivered. The summary line says "will retry N"; with `--quiet` nothing is printed for it. |
| 1 | Could not start (for example a missing `_auth_keys/auth_creds.php`) or stopped by an unexpected error. |
| 2 | Bad command-line option. |
| 3 | Database problem (cannot connect, queue table unreadable, lock error), or the clean-up of old email records failed (sending is not affected). |
| 4 | Sending is blocked by the settings or by Microsoft Graph, or an earlier run seems stuck ("stalled"). |
| 5 | Finished, but gave up on at least one email after all its attempts. |
| 255 | PHP itself stopped the run part-way (a fatal error such as running out of memory). The runner prints a one-line note; any email it was sending is put back automatically after 10 minutes. Check the PHP error log. |

**What it prints:** one summary line of counts only, for example `CueRCode email queue: sent 3, will retry 1, gave up on 0, 5 still waiting (2.4 seconds).`, plus a plain-English line for anything unusual. With `--quiet` it prints nothing unless the exit code is not 0, stuck emails were put back (they may arrive twice), a result could not be recorded, or (since #122/#123) emails were **skipped because their link expired** or **because their details were already removed** - people did not get an email they asked for. Those go to the error stream so cron emails them. **Its own printed output never includes** an email address, subject, body, one-time link, secret, setting value or anybody's ID; every line also passes through an address-masking helper as a backstop. **Two things outside the runner's control can still reach the cron email**, because on the command line PHP's error log is the terminal: (1) if the database misbehaves, the site's shared error logger falls back to PHP's error log, and a database driver message there can include the database user and host (never the password); (2) if writing the activity log fails mid-run, the shared activity logger's fallback line includes the subject; **email addresses are hidden** (`[address]`) since #126. This is only about what the runner prints: the activity log in the database (`tblActivityLog`, `email_queued` rows) keeps the full recipient address (see "What it cannot do").

**What it cannot do:**

- It is **"at least once", not "exactly once"**: if Microsoft accepts an email but the runner dies (or the database fails) before recording "sent", the row is recovered after 10 minutes and sent again. Recovery counts that as an attempt, so repeats are capped - in practice at most one extra copy.
- Graph's `202 Accepted` means accepted, not delivered; bounces are not tracked.
- The named lock relies on MySQL named locks working on DreamHost's MySQL servers - not verified live, but four existing features already rely on the same feature, and the row claim is the independent backstop.
- A given-up email keeps its one-time link for 24 hours after it was queued - deliberately, so it can still be re-sent after an outage (#122, owner decision).
- The clean-up needs the queue lock, so only one run does it at a time: once per cron run (every minute), plus on page visits if the off-by-default page-shutdown fallback is switched on. Each clean-up step handles at most 500 rows per run (the rest follow on the next run). One edge case: if a run is cut off mid-send and email is then switched off, that email keeps its details until sending is switched back on, because stuck-row recovery only runs when sending is on.
- Since #129 it also takes the recipient, internet address and browser name out of old email entries in the activity log (`tblActivityLog`, rows with entityType `email`): queued, sent and skipped ones after the sent/skipped period, failed ones after the given-up period, at most 500 of each type looked at per run (`emptyOldEmailActivityRows()`). The entries stay (#237). Without the cron job (and with email off) nothing is emptied.
- Since #179 (2026-11-28) it also empties error-log rows (`tblErrorLog`) older than `error_log_retention_days` (`emptyOldErrorLogRows()`; date, severity, code, title, method, file, line, PHP version and server stay, #237), and clears the visitor's internet address and browser name (`requestIP`, `userAgent`) of activity-log entries older than `activity_visitor_details_retention_days` (`clearOldActivityVisitorDetails()`; the entries are KEPT, so the security history - human-check outage rows, "refused by the limit" rows and so on - stays). Both default to **90 days**, a starting value chosen by the developer because no decision is recorded (the owner may choose others), 1 to 3650, admin-editable in the "Email records and logs" section; neither has a seeded row (the code uses 90 until one is saved). At most 500 rows each per run. The admin change log (`tblAdminAuditLog`) is never touched: it keeps the administrator's address with no time limit. Gateway operations `purgeErrorLog` and `clearVisitorDetails`; result counts `errorLogPurged` and `visitorDetailsCleared`; `--check` states both periods.
- On existing installs the live table's column comments keep their old wording (including the wrong "never stores secrets" note on `paramsJSON`) until the upgrade mechanism exists (#113). The code never reads those comments.

**Re-sending emails that were given up** (phpMyAdmin → the site's database → SQL):

```sql
UPDATE tblEmailQueue
SET status = 'queued', attempts = 0, nextAttemptAt = NULL, lastError = NULL
WHERE status = 'failed' AND createdAt > UTC_TIMESTAMP() - INTERVAL 1 DAY;
```

`nextAttemptAt = NULL` means "due now", and `UTC_TIMESTAMP()` is used because the site stores times in UTC while phpMyAdmin's `NOW()` uses the server's own time zone. Verification links last 24 hours and reset links 60 minutes, so re-sending older emails is pointless - the person needs to ask for a new one.

Since #122/#123: a re-queued email whose link has expired is skipped automatically (not sent), and a given-up email's details are removed 24 hours after it was queued, so re-queuing anything older does nothing useful - the person must ask for a new link.

#### Email queue clean-up and privacy (#122, #123)

A queued sign-up or password-reset email carries a **one-time link** (with its secret token) in its stored details, `tblEmailQueue.paramsJSON`. The token tables only ever store a hash of the token, so before #122 the queue table quietly undid that protection by keeping the usable link - forever, because nothing ever deleted a row. The queue runner now keeps only what it needs:

| When | `paramsJSON` (may hold the link) | The row itself |
| --- | --- | --- |
| queued, waiting for a retry, put back because sending is blocked, or recovered after a crash | **kept** (still needed to send) | kept |
| **sent** | **cleared** in the same database update that marks it sent | emptied **30 days** after it was queued (setting), and kept (#237) |
| **skipped** (link expired, or its details were already gone) | cleared in the same update | emptied after 30 days, and kept |
| **given up** (failed, no attempts left) | kept **24 hours** after it was queued, so it can be re-sent after an outage, then cleared | emptied after **90 days** (setting), and kept |

What stays on a finished row until then, for support: the recipient's address and name, the template, the subject, the status, the attempts, the last error and the times. That answers "did my email go out, when, and if not, why?". The address is deliberately **not** masked on the row (that would make the question unanswerable); the emptying limits how long it is kept instead. Afterwards the template, the status, the attempts and the times are left.

- **Why `createdAt`** is the clock for emptying: it never changes, and every email reaches its final state within about a day of being queued. `updatedAt` changes whenever anything touches a row, and `sentAt` only exists for sent rows.
- **Nothing waiting or in flight is ever emptied by age.** The two statements only match `sent`/`skipped` rows, and `failed` rows with no attempts left. Rows that are `queued`, `sending`, or `failed` with attempts left (code from before #112 wrote that for rows still being retried) are never touched. The tests check the statements never mention those statuses, and a real-database check proves it on MySQL and MariaDB.
- **When it runs:** inside every queue run, only while that run holds the queue lock, and **before** anything is claimed (so an expired link is skipped, never sent). It also runs while email sending is **switched off**, or switched on with settings missing - keeping data only as long as needed must not depend on whether sending is on. At most 500 rows per step per run. A failed clean-up step is reported with exit code 3 but never stops sending.
- **What "skipped" means:** the email was deliberately not sent. The `lastError` column says why, in one of three texts:
  - `Not sent: its one-time link had expired, or had less than 2 minutes left, before it could be sent. The person needs to ask for a new link.`
  - `Not sent: its stored details (including any one-time link) had already been removed, so it can no longer be sent. The person needs to ask for a new email.`
  - `Not sent: the one-time link this email needs is missing, so it would only have delivered a broken email.`

  The last two protect against a cleared email being put back to `queued` by hand (for example by the re-send runbook above): the templates quietly show an empty link when it is missing, so without this guard such an email would go out broken and be reported as sent.
- **Expired links:** measured on the database's clock (`createdAt` against `NOW()`), never PHP's - PHP's clock follows the `site_timezone` setting while the database stores UTC. The lifetimes come from `fn_auth.php`'s own constants, so there is one place to change them. An email is skipped once its link has **under 2 minutes left**, because a run can take over a minute to reach it.
- **The two settings** (`tblSettings`, group `email`, type `integer`): `email_queue_retention_days` (default **30**) for sent and skipped records, and `email_queue_failed_retention_days` (default **90**) for given-up ones. Only whole numbers from 1 to 3650 are accepted; anything else (including 0, which is what a typo becomes) means the default is used. There is deliberately no "keep forever" value. `php process_email_queue.php --check` shows the periods in force, whether the expired-link check is on, how many emails were skipped, and the **name** (never the value) of any setting that is not valid.
- **Existing installs** (there is no upgrade script yet, #113): nothing needs doing - the defaults apply when the two setting rows are missing. To change a period, first add the rows (phpMyAdmin → the site's database → SQL; a "Duplicate entry" error just means the row is already there):

  ```sql
  INSERT INTO tblSettings (settingGroup, settingKey, settingValue, settingType, isSensitive, isEditable, description) VALUES
  ('email', 'email_queue_retention_days', '30', 'integer', 0, 1, 'Days after which the personal details in a SENT or SKIPPED email record (tblEmailQueue) are removed by the queue runner (#122, #237), counted from when it was queued; the bare record stays. Whole number 1-3650; anything else means the default of 30 is used.'),
  ('email', 'email_queue_failed_retention_days', '90', 'integer', 0, 1, 'Days after which the personal details in a GIVEN-UP (failed) email record are removed by the queue runner (#122, #237); the bare record stays - longer than sent ones, because support is asked about these. Whole number 1-3650; anything else means the default of 90 is used.');
  ```

  Then change a value with, for example, `UPDATE tblSettings SET settingValue = '60' WHERE settingKey = 'email_queue_retention_days';`.

- **Rows sent before this change** that still hold their details: normally there are none, because #112 (the first code that ever sent the queue) and this change ship together. If there are any, this one-off SQL clears them (`updatedAt = updatedAt` keeps the times as they were):

  ```sql
  UPDATE tblEmailQueue SET paramsJSON = NULL, updatedAt = updatedAt WHERE status IN ('sent', 'skipped') AND paramsJSON IS NOT NULL;
  ```

- **The live column comment** on `paramsJSON` (which wrongly says it never stores secrets) is unchanged on existing installs. It is documentation only - no code reads it - and is tracked for the upgrade mechanism (#113). Fresh installs get the corrected comment.
- **Limits:** email addresses in PHP's error log are masked (`_functions/fn_log_mask.php`, #126), including ones with non-English letters. Other personal data is not recognised, so nothing else personal may be logged. Since #129 (2026-11-28) the activity log's email entries are deleted after the same two periods, and deleting an account replaces its address in those entries and in the queue records. Since #179 the error log itself (`tblErrorLog`, the database copy) masks email addresses too: `logError()` passes the title, detail, backtrace, page address, request headers, browser name and extra data through `maskEmailAddresses()` before writing (a database error quoting a refused value such as "Duplicate entry 'name@example.com'", a `?email=` in a page address or a Referer header used to store the address in clear); its rows are deleted after `error_log_retention_days`, and other activity-log entries lose the visitor address and browser name after `activity_visitor_details_retention_days` (both 90 days by default). Not covered: the admin change log keeps administrators' addresses with no time limit, and other personal data (names, phone numbers) is not recognised in log text.

**Testing:** `tests/test_email_queue_runner.php` (part of `php tests/run.php`) drives the whole flow with an in-memory stand-in for the table, including two runners interleaved mid-send with and without the lock, and (since #122/#123) the clean-up, the expired-link checks and the "never send a cleared email" guard. `tests/test_log_mask.php` proves the four error-log fallbacks hide addresses (#126), running each for real in a separate PHP process. The optional `tests/integration/email_queue_real_mysql.php` proves the real SQL, the real lock and two real runner processes against a throwaway MySQL or MariaDB container - including, since #122/#123, the real clean-up updates and deletes (scenarios 9-14 and 10b) - see `tests/README.md`.

**Templates:** `_includes/email_templates/{key}.php` (currently `verification`, `password_reset`, `invitation`, `receipt` - the allowlist enforced by `isValidEmailTemplateKey()`) each `return [$subject, $htmlBody];` and use the shared `emailRenderShell()` wrapper for consistent branding. Every interpolated parameter is escaped via `emailEscape()` (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`) - proven by an XSS-injection test per template. **These templates use nested `<table>` layout - a deliberate, EMAIL-ONLY exception** to the project's no-`<table>`-for-layout house rule: email clients (Outlook desktop's Word rendering engine especially) have extremely limited CSS support and effectively require table layout for reliable cross-client rendering. This does not relax the rule anywhere else in the codebase.

**Driver-shaped for #30:** the `email_provider` setting (currently only `'graph'`) is the seam a future Google Workspace driver will plug into without any caller (`queueEmail()`/`sendEmailNow()`) needing to change.

### Authentication Model (Epic E3 stage 1, #52/#11/#12/#14/#15, 2026-07-10)

`_functions/fn_password.php` (Argon2id hashing/policy) + `_functions/fn_auth.php` (the framework-agnostic engine: register/verify/login/logout/session/reset) + `_functions/fn_api_accounts.php` (the HTTP handler layer) implement CueRCode's first real trust boundary. Read all three docblocks first - each is heavily annotated with the design rationale.

**Layering, and why:** `fn_auth.php` takes plain scalars and returns plain result arrays (`['success', 'httpCode', 'errorCode', 'message', 'data']`) - it never reads `$_POST`/`$_SERVER` or calls `jsonResponse()`/`errorResponse()`. This keeps it reusable from BOTH the REST API (`fn_api_accounts.php`, built now) and a future first-party UI (`login.php`/`register.php`/`account/` - deferred to a later E3 stage). `fn_api_accounts.php` is the thin adapter that reads the parsed JSON body, validates field shape/length, enforces CSRF-or-API-key, and calls the engine.

**Argon2id only (F-013).** `fn_password.php`'s `CUERCODE_PASSWORD_ARGON2ID_OPTIONS` constant (`memory_cost=65536` KiB, `time_cost=4`, `threads=2`) is the ONLY place cost parameters are set - never call `password_hash()`/`password_verify()` directly elsewhere. `passwordNeedsRehash()` lets an account transparently upgrade to updated parameters on its next successful login (call it immediately after `verifyPassword()` returns true, hash the SAME plaintext again, persist the new hash - `loginUser()` already does this).

**No user enumeration - a hard requirement, not a style choice.** `registerUser()`, `loginUser()`, and `requestPasswordReset()` ALWAYS return the identical response shape (same HTTP code, same `error_code`, same message) regardless of whether the target account exists, is verified, is locked, or is suspended. `loginUser()` additionally pays the SAME Argon2id verification cost for a non-existent account as for a wrong password (`verifyPassword()` against `cuercodeDummyPasswordHash()`, a precomputed hash of a fixed dummy string) so response TIMING cannot be used to distinguish the two either. The one place a distinction IS surfaced is `verifyEmailToken()`/`resetPasswordWithToken()`'s 409 "already used" vs. 400 "invalid/expired" - this does not leak account existence, since a token is only ever known to whoever received the email in the first place.

**Tokens.** Verification/reset/invitation tokens are `random_bytes(32)` → 64-hex-char raw tokens (`generateRandomToken()`), emailed ONCE, and stored ONLY as their SHA-256 hash (`hashToken()`) in `tblEmailVerifications`/`tblPasswordResets`/`tblInvitations`. Consumption is atomic (`UPDATE ... SET usedAt = NOW() WHERE ... AND usedAt IS NULL`, checked via `affected_rows`) so two concurrent requests for the same token cannot both succeed.

**Sessions - two independent mechanisms.** On login, `issueUserSession()` (1) inserts a `tblUserSessions` row (a random 64-hex `sessionID`, independently revocable - e.g. a future "sign out this device" UI) referenced from `$_SESSION['cuercode_user_session_id']`, AND (2) calls `session_regenerate_id(true)` to rotate the PHP session id itself (session-fixation defence - any pre-login session id an attacker fixed onto the victim's browser stops being valid the moment login succeeds). `currentUser()` looks up the `tblUserSessions` row, checking `revokedAt IS NULL` and `expiresAt > NOW()` and the owning account's `status = 'active'`. `logoutCurrentUser()` is idempotent (200 even with no active session - never leaks session state via a status-code difference) and revokes the row. `resetPasswordWithToken()` additionally revokes ALL of an account's sessions on a successful reset (a possibly-compromised session must not survive a reset meant to lock an attacker out).

**Lockout.** `security.max_login_attempts` (seeded 5) / `security.lockout_duration` (seeded 900s) drive `computeLockoutExpiry()` - a pure function (`fn_auth.php`), fully unit-tested without a database. Only a genuinely wrong password against an ACTIVE, unlocked account increments the counter; probing an already-locked/pending account does not extend its own lockout further.

**CSRF / API-key model for these six routes specifically.** The router's generic `authenticateAPIRequest()`/`'auth'` route flag (used by `/generate`, `/preview`, etc.) always replies 401 on any auth failure and would block a not-yet-authenticated visitor from reaching `/auth/register`/`/auth/login`. The six new routes are therefore registered with `'auth' => false`, and each handler in `fn_api_accounts.php` calls its own `requireCsrfOrApiKey()` - reusing the EXACT SAME `validateCSRFToken()`/`validateAPIKey()` primitives, but replying **403** (not 401) on failure, matching `fn_csrf.php`'s own documented convention for a rejected CSRF token. `'rateLimit' => true` is still set on all six routes, so the existing `tblAPIRateLog`/`checkRateLimit()` per-IP/per-key mechanism applies unchanged.

**Not built this stage (deferred, tracked for the next E3 stage):** account UI pages (`login.php`/`register.php`/`account/`, navbar user indicator), `/save` + `GET/PATCH/DELETE /qrcodes` (list/manage own codes - `requireAuth()` is already the guard those routes will call) - **built in Epic E3 stage 2a, see below** - organisations (creation/roles/invitations UI - schema stubbed now in `tblOrganisationMembers`/`tblInvitations`), WebAuthn/passkeys (G-006 - schema stubbed now in `tblWebAuthnCredentials`), admin dashboard (G-009/#31). `fn_password.php`/`fn_email.php`/`fn_auth.php`/`fn_api_accounts.php` are loaded via the API router's own `$apiFunctionFiles` list (`public_html/api/v1/index.php`), NOT added to `bootstrap.php` - this keeps this stage's blast radius additive (mirrors the Epic E8 precedent of not touching the core request path); once UI pages land, whichever stage builds them should either add these to `bootstrap.php`'s core function list or `require_once` them directly.

> **Update (Epic E3 stage 2b, 2026-07-10):** the UI pages predicted above are now built (see "Account UI & Own-Account Dashboard" below), and the deferred `bootstrap.php` decision was made the way this note anticipated - `fn_password.php`, `fn_email.php`, `fn_auth.php`, and `fn_features.php` are now in `bootstrap.php`'s own core function-file list (loaded on EVERY page, not just the API router), because the navbar user indicator needs `currentUser()`/`resolveAvatarUrl()` on every single page, not only account-specific ones. `fn_api_accounts.php`/`fn_api_qrcodes.php`/`fn_api_account.php` remain API-router-only (or page-specific `require_once`, mirroring `public_html/index.php`'s own QR-function-file convention) since they are JSON-API HTTP handlers, not needed sitewide.

### Saved-Codes API & Ownership Model (Epic E3 stage 2a, #52/#24, 2026-07-10)

`_functions/fn_api_qrcodes.php` is CueRCode's first **ownership-scoped resource surface** - `POST /save`, `GET /qrcodes`, `GET/PATCH/DELETE /qrcodes/{uuid}` - plus a retroactive hardening of the pre-existing `GET /download/{uuid}`. Read the file's own docblock first (it documents the IDOR posture, public-code policy, and soft-delete decision in full); this section records the OWNER-FACING rationale and a few things a future stage needs to know.

**Why ownership didn't exist before this stage.** `tblQRCodes.userID` has existed since Phase 1 ("future-proofed for Phase 2+"), but nothing ever POPULATED it - `saveQRCodeRecord()` (`fn_qr_generate.php`) reads `$_SESSION['userID']`, a key NOTHING in this codebase ever sets (the real auth session key, established by `fn_auth.php`'s `issueUserSession()`, is `$_SESSION['cuercode_user_session_id']` - a deliberately different, namespaced key; see that file's own docblock). So every code generated via `/generate` before this stage has `userID = NULL` regardless of who was logged in. This stage does NOT touch that (out of scope - fixing `saveQRCodeRecord()` to stamp the real `currentUser()` id is a separate, smaller follow-up); instead, `POST /save` is the explicit, intentional mechanism by which a caller CLAIMS an already-generated (anonymous-owned) code into their account. This also explains why `qrCodeIsDownloadableBy()` treats `userID IS NULL` as "downloadable by anyone" - EVERY code generated to date is in that state, and changing that rule would have broken the existing generate→download flow for the entire pre-stage QR history.

**Ownership predicates are the whole security surface.** `qrCodeIsReadableBy()` / `qrCodeIsWritableBy()` / `qrCodeIsDownloadableBy()` (`fn_api_qrcodes.php`) are pure, 2-3-argument functions with no DB/session access - every route (including the hardened download) calls exactly one of them, immediately after a FRESH row fetch, immediately before acting. There is deliberately no shared "is this request authorized" middleware object or cached decision - the three functions ARE the contract, and `tests/test_qrcodes.php` table-tests their full truth tables (including a `ReflectionFunction` check that `qrCodeIsWritableBy()`'s signature has no `isPublic` parameter at all, so a future refactor cannot accidentally wire public-read into write access).

**Why 404, never 403, for "not yours."** A 403 on a private object confirms three things to an attacker: the UUID is syntactically valid, a row exists for it, and it belongs to someone else. All three are the enumeration surface deep-sweep gate G-0xx / SECURITY.md's IDOR audit exists to close. 404 (the same code returned for a genuinely unknown UUID) discloses none of that. The ONE deliberate exception anywhere in this stage is `POST /save`'s conflict path when two requests race to claim the SAME unowned code - that returns `409 SAVE_CONFLICT`, which discloses nothing about ownership (both requests were racing for an UNCLAIMED code).

**Soft delete, not hard delete - the decision, spelled out.** Hard-deleting a `tblQRCodes` row would also need to decide, atomically, what happens to: the file on disk (`qrFilePath`), any `tblActivityLog` rows referencing `qrID`, and a (not-yet-built) analytics/scan-history table (Epic E11) that will eventually FK to `qrID`. Soft delete (`deletedAt`) sidesteps all of that by never actually removing the row - every query in this stage's code filters `deletedAt IS NULL`, so a deleted code is functionally gone from the caller's experience (can't list it, get it, download it, or have it count against their plan limit) while nothing downstream breaks. The accepted cost: disk usage and row count grow monotonically until a future retention-cleanup job (not built this stage - a natural E9/analytics-adjacent follow-up) reaps genuinely old soft-deleted rows. If a future owner decision prefers hard delete (e.g. for storage-cost or GDPR-erasure reasons - see the deferred #37 GDPR export/erasure item), the change is confined to `handleDeleteQRCode()`'s single UPDATE-vs-DELETE-plus-unlink statement; every OTHER read path already treats a soft-deleted row as invisible, so no other file would need to change.

> **Update (#232, 2026-12-23):** the clean-up job this note expected now exists, and there is no undo. Deleting a saved code empties its record and removes its picture files at once (`codeRetentionDeleteSaved()`); only a bare record stays. Unsaved codes whose date (`tblQRCodes.keepUntil`) has passed are really deleted, record and files, by the every-minute job (`codeRetentionRun()`, `_functions/fn_code_retention.php`; read its header for the safety rules). The names a picture file may have are in one place, `uploadsPictureFileUuid()`; anything that writes or removes pictures uses it.

> **The daily picture sweep (`codeRetentionSweepStrayFiles()`, #232):** a picture with no record is only a leftover if the database is right, and after restoring an older backup it is not. So all files are looked up first and nothing is removed when `codeRetentionSweepLooksWrong()` says too many are unknown. The limits are constants (`CUERCODE_CODE_SWEEP_UNKNOWN_*`), not settings: they are a safety catch, not a keeping time. Both the sweep and `codeRetentionRun()` stop when `codeRetentionClockGap()` is over an hour. In tests, move the database's clock for one connection with `SET timestamp = ...`.

> **Older codes and changing the content key (`_functions/fn_content_reseal.php`, #232):** Step 17 of the every-minute job. Read the file's header for its safety rules.
> - **One record at a time.** The slow work (open, encrypt, write, read back) is done unlocked; then the row is locked and every column that matters, and the old picture's hash, must still be as read. `updatedAt` is kept. Anything unreadable or odd is "stuck": left alone, counted, numbered in the error log once an hour. A picture that cannot be used is left with its path, but its code's contents are encrypted all the same.
> - **Copies must agree.** Each copy notes its key names in `tblHumanCheckState` (`job:content_key_now`, `job:content_key:<name>`, never a key). While a copy heard from in the last day writes with another key, nothing is moved: otherwise live and a test copy would move the same code back and forth. Only live records a key's check phrase (`contentStoreKeyReady()`), as soon as its job runs, even with the switch off. Until then a key is "unchecked" on the other copies: they write nothing, and it does not count as agreement.
> - **Codes younger than 10 minutes wait,** because a record is written before its picture.
> - **`codeRetentionBringForward()` respects the 7 days** given to old codes dated late (`codeRetentionOldCodesGrace()`); without that, a shorter time set by an admin would delete them at once. An older program does not know this rule, so nothing is dated while a copy runs one (`contentResealOlderCopies()`), and since 2026-12-24 they carry the rule `chosen`, which no version brings forward. **Never bring a `chosen` date forward.**
> - **Finished codes are opened again** in rounds at least an hour apart, 25 a run (`contentResealOpenSome()`, noted in `job:content_opened`).
> - A key change needs nothing in code: see `docs/INSTALL.md`, "Changing the content key".
>
> **Choosing keeping times (#232, plan 1.2 stage 6):**
> - **The order:** `keep_days` on the request (rule `chosen`), else the account's `tblUsers.codeKeepDays` (rule `account`), else the site's setting. All are held to `codeKeepLimits()`: the site's shortest and longest, or the plan's own `code_keep_longest_days`. Read that limit with `codeKeepPlanLongest()`, **never `limitFor()`**, which turns a missing limit into 0.
> - On a test copy that limit is always live's (`'live'` in `siteCopyPlanLimitDirections()`), and stays missing when live has none.
> - **When limits cannot be read:** a time asked for is refused (503); a code made without one gets no date and is kept.
> - **Whose unsaved code is it?** Only `codeUnsavedMadeBySql()` answers, inside the list, the check and the delete statement itself. It leaves out dynamic codes' pictures.
> - **A saved code with a date** (rule `saved`, from `keep_days` on `/save`) is deleted by the job; saving again without `keep_days` leaves the date alone. `codeRetentionDueSql()` matches the rule to whether there is an owner, so a date left over from before the save can never delete a saved code.

**Public-code policy - opt-in, not opt-out.** A newly-saved code defaults to `isPublic = 0`. The caller must explicitly pass `is_public: true` to widen READ access to any authenticated caller. This mirrors the "private by default" posture the rest of the account system uses (e.g. registration requires explicit email verification before the account can do anything) and avoids a silent-widening footgun where an API client that doesn't know about `is_public` accidentally ships every saved code world-readable.

**PATCH regenerates in place; it does not re-create.** `regenerateQrOutputForPatch()` deliberately duplicates (rather than refactors) `generateQRCode()`'s render/logo/frame steps from `fn_qr_generate.php`, because `generateQRCode()`'s entire contract is "create a NEW row with a NEW uuid" - reusing it for an in-place visual update would either break the saved code's stable `download_url` or require a much larger refactor of an already-audited, heavily-exercised pipeline, neither of which fit this stage's scope. The trade-off (documented in the function's own docblock) is that E5/#49's accessible/tactile/Avery PDF composition step is NOT re-applied on a PATCH regeneration - a PATCH that changes `pdf_layout` to one of those values still renders the STANDARD chillerlan PDF. A future stage that wants full parity should extract `fn_qr_accessible_pdf.php`'s composition call into a shared helper both `generateQRCode()` and `regenerateQrOutputForPatch()` can call.

**Not built this stage:** the "destination" field for a future dynamic-QR type (Epic E1a) is explicitly excluded from `PATCH`'s scope (roadmap: "destination-later"); a retention/cleanup job for old soft-deleted rows; refactoring `saveQRCodeRecord()` to stamp real ownership at `/generate` time (still `$_SESSION['userID']`, still always `NULL` - unaffected by this stage, noted above).

### Account UI & Own-Account Dashboard (Epic E3 stage 2b, #52/#12/#14/#23/#24, 2026-07-10)

The browser UI over stage 1 (accounts) and stage 2a (saved codes) - `public_html/register|login|verify-email|forgot-password|reset-password|account/`, plus three new own-account-scoped API endpoints (`_functions/fn_api_account.php`). Read that file's header docblock first (own-scope IDOR posture); this section records the UI-specific design decisions.

**Why the no-JS fallback calls `fn_auth.php` directly, never the JSON API.** The JSON API router (`public_html/api/v1/index.php`) rejects any non-empty POST body whose `Content-Type` is not `application/json` (F-009) - a genuine, JS-disabled `<form method="POST">` submits `application/x-www-form-urlencoded`, which the router would `415` immediately. `fn_auth.php`'s engine functions (`registerUser()`/`loginUser()`/`verifyEmailToken()`/`requestPasswordReset()`/`resetPasswordWithToken()`) are HTTP-context-agnostic by design (see that file's own docblock) SPECIFICALLY so a UI page can call them directly from its own `$_POST`-reading, `validateCSRFToken($_POST['csrf_token'])`-gating code - this is not a workaround, it is the reason that engine/handler split exists. The JS-enhanced layer (`cuercode-account.js`) instead calls the JSON API with the `X-CSRF-Token` header, for a no-reload experience - both paths call the identical underlying engine function, so there is exactly one code path that actually mutates an account, not two that could drift.

**Why `verify-email` needs an explicit confirm click but `reset-password` does not.** Both pages read a single-use token from `?token=`. A corporate mail gateway / antivirus link scanner routinely GET-prefetches every URL inside an email BEFORE the human recipient opens it. `verify-email`'s token is consumed by TOKEN ALONE (no other user input required) - if the page auto-verified on GET, a scanner's passive prefetch would silently burn the token and the real user would see a confusing "already used" error. `reset-password`'s token is only ever consumed TOGETHER WITH a new password the visitor must actively type into a form and submit - a scanner's bodyless GET can never trigger `resetPasswordWithToken()` at all, so no extra confirm-click precaution is needed there. (Since decision 0013, 2026-11-25, the verify-email form also asks for the account's password - see "Verification link needs the password" below.)

**Avatar storage mirrors the `_uploads/qrcodes/` pattern, not a public_html upload.** `_uploads/` is a non-web directory (`Require all denied` in its own `.htaccess`) - exactly like generated QR code images, an uploaded avatar is stored under `_uploads/avatars/{userID}.{ext}` and served through a small, session-cookie-gated streaming endpoint (`public_html/account/avatar/index.php`) rather than a direct link. This was a deliberate consistency choice with this codebase's ALREADY-established user-content security posture (`fn_api_download.php`'s pattern for QR files), not a new pattern invented for avatars. The one deviation: avatars explicitly reject `image/svg+xml` (the QR-logo pipeline's base64 decoder, reused here for validation, does accept SVG) - see `fn_api_account.php`'s header docblock for the specific self-stored-XSS reasoning (a direct, non-`<img>` navigation to an SVG avatar's URL renders it as a full document, executing any embedded script).

**Why `account/avatar/` and `account/qr-preview/` sit OUTSIDE the JSON API router.** Every `'auth' => true` JSON API route requires an `X-CSRF-Token` header (or API key) - a plain `<img src="...">` cannot attach a custom header, so these two read-only image endpoints authenticate purely via the PHP session cookie (`currentUser()`), with no CSRF token at all. This is safe specifically BECAUSE they are side-effect-free GETs of already-own-or-public content: the worst a forged cross-site request could achieve is causing the victim's own browser to re-fetch something it could already display - there is no state change for CSRF to protect against. Both still apply the SAME ownership check the JSON API uses (`qrCodeIsReadableBy()` for saved codes; `currentUser()`'s own resolved `avatarPath` for avatars - never a client-supplied target) and both 404 identically for "does not exist" vs. "not yours."

**Session IDs are shown (masked) to their own owner - the "is this a credential" question, resolved.** `GET /api/v1/account/sessions` returns each session's FULL `sessionID` (needed as the `{id}` for the DELETE route) alongside a masked `masked_id` for on-screen display (`maskTokenForDisplay()`, mirroring `footer.php`'s existing debug-panel masking). This was a deliberate call: nowhere in this codebase does any code path accept a client-supplied `sessionID` as a bearer credential - `currentUser()` ONLY ever reads it from `$_SESSION` (server-side, tied to the PHP session cookie). A leaked `sessionID` value therefore cannot be used to impersonate the account on its own; exposing it to the account's OWN authenticated owner (for the express purpose of letting them identify which "device" to revoke) carries no additional privilege-escalation surface beyond what an already-logged-in owner can already do.

**"Sign out everywhere" is a full-page redirect either way - no AJAX was built for it.** Both the no-JS `<form>` submit and the JS-enhanced path end at the identical outcome (every session revoked, including the current one, redirect to `/login/`; since the final review (I-1) this is `accountSignOutEverywhere()`, which also moves the "sessions valid from" mark so a sign-in still being checked elsewhere cannot survive it) - there is no partial/AJAX version of "log this browser out" that makes sense, so `cuercode-account-dashboard.js` deliberately leaves this one form un-intercepted.

**Bug found by this stage's OWN scratch-DB verification, not by review:** `bootstrap.php` did not load `fn_email.php` globally before this stage - only the API router's `$apiFunctionFiles` list did. `register/index.php`'s and `forgot-password/index.php`'s no-JS handlers call `registerUser()`/`requestPasswordReset()` directly, and both fail OPEN (by design) when `queueEmail()` is undefined - so the no-JS registration path silently created the account but never queued the verification email. Fixed by adding `fn_email.php` to `bootstrap.php`'s global list (see the "Authentication Model" update note above). A live curl-driven no-JS registration, BEFORE and AFTER the fix, is the evidence trail in CHANGELOG.md.

**Not built this stage:** organisations UI (stage 6), WebAuthn/passkeys UI (stage 7), admin dashboard (stage 8, #31), GDPR export/erasure (#37 - see the next section, now built), self-service API-key management (needs E6). The generator's "Save to my account" button always calls a FRESH `POST /generate` before `POST /save` (preview generation never persists a row - `save_file: false` in `handlePreview()`) rather than reusing a cached uuid from the live preview; this mirrors `#btn-download`'s own existing behaviour (every download click already creates a new `tblQRCodes` row today) rather than introducing a new "reuse the last generated uuid" state-tracking concept this stage did not need.

### Account Erasure: The Details Go, The Record Stays (#37, epic #52, 2026-07-10; revised #237, 2026-12-24)

`POST /api/v1/account/erase` (`eraseUserAccount()`, `_functions/fn_api_account.php`) implements GDPR "right to erasure" / CCPA "right to delete" by **anonymizing the `tblUsers` row in place, never by a hard `DELETE`**. This is deliberate - read this note before "simplifying" it to a real delete.

**Why anonymize instead of delete outright.** `tblSubscriptions`/`tblPayments` (Epic E4) carry financial/audit obligations that outlive the account relationship - tax records, dispute evidence, fraud-prevention history. `tblPayments.fk_payment_subscription` is deliberately `ON DELETE RESTRICT` (see install.sql's own comment on that table) specifically so a payment record can never silently vanish as a side effect of deleting its parent. If `eraseUserAccount()` hard-deleted the `tblUsers` row, `tblSubscriptions.userID`'s `ON DELETE CASCADE` FK would cascade-delete the subscription too - and that CASCADE would then be BLOCKED by `tblPayments`'s `RESTRICT`, so the whole erasure would fail with a foreign-key constraint violation the moment the account had ever paid for anything. Anonymizing the `tblUsers` row instead of deleting it sidesteps this entirely: the FK stays satisfied (the row still exists), the subscription/payment history stays queryable for legal/audit purposes, and the person's PII is genuinely gone (email/name/avatar/password all cleared or replaced with a non-reversible placeholder) - the row that remains no longer identifies anyone.

**What is anonymized vs. retained, and why each choice:**

| Table | Action | Rationale |
| --- | --- | --- |
| `tblUsers` | ANONYMIZE in place: `email`→`deleted-<userID>@deleted.invalid` (RFC 2606 `.invalid` TLD - never resolvable, never re-registrable, deterministic per userID), `displayName`→`'Deleted user'`, `firstName`/`lastName`/`avatarPath`→`NULL` (avatar FILE also deleted from disk), `passwordHash`→`NULL` (login becomes permanently impossible), `status`→`'deleted'`, `erasedAt`→`NOW()` | The row must survive (see FK rationale above) but must no longer identify or authenticate anyone |
| `tblUserSessions` | Revoke ALL (`revokedAt = NOW()`) and empty `ipAddress` and `userAgent` on every one, ended ones included (#237) | Same reversible mechanism `logoutCurrentUser()`/`revokeUserSession()` already use elsewhere - no new state model introduced |
| `tblAPIKeys` | Deactivate ALL (`isActive = 0`) and empty `apiKeyName` (#237) | Matches `revokeApiKeyForUser()`'s own soft-revoke convention exactly - a future admin audit can still see how many keys the account had |
| `tblUserOAuth`, `tblWebAuthnCredentials` | `recordForgetSignIns()`: end ALL of them and empty the identity, its fingerprint, the tokens, the passkey's key and name (#237) | The bare record stays (decision 0121): which provider, dates, why it ended |
| `tblPasswordResets`, `tblEmailVerifications`, `tblEmailSignInRequests` | `recordEndAccountLinks()` (`_functions/fn_record_keeping.php`): open links marked used, open sign-in requests cancelled, addresses and browser names emptied (#237) | They were deleted before. A used link is refused by the checks that already existed; one that had ended keeps its own end date |
| `tblLinkTrust` | `status = 'removed'`, neutral reason, no administrator named (#237) | Only `trusted` counts anywhere |
| `tblQRCodes` | For every code of the account, saved or not: set aside (`deletedAt`) AND blank the content, typed details, name, design choices and logo path, then remove the picture file (#228). Only the bare record stays | The content can hold Wi-Fi passwords and contact cards, so hiding it is not erasing it. A picture that cannot be removed keeps its path, is logged by record number, and is retried by the every-minute job on the live copy (`dynamicQrRetryErasedPictureFiles()`, Step 11b) |
| `tblQRRedirects` (dynamic codes, decision 0050) | Mark ALL: `ownerErasedAt`, `erasureChoice`, `erasureSwitchOffDueAt` (upgrade 0011); `previousDestinationURL` → NULL; the codes' pictures soft-deleted. Switched off at once or when the chosen time is up (by the cron job), and the destination then removed | The member chooses (switched off, or kept 30 days / 90 days / 1 year / for ever); a kept code must keep forwarding, so the row stays. Go2My.Link is never called inside the transaction |
| `tblSubscriptions` / `tblPayments` | **UNTOUCHED** | Financial/audit retention requirement (see above) - these rows carry no PII of their own beyond the (now-anonymized) `userID` FK, so nothing further needs to change on them |
| `tblActivityLog` | New `account_erased`/`account_data_exported` rows, PII-FREE | `logActivity()` is called with `entityID = userID` only - never the email/display name that was just cleared, so the audit trail itself never leaks the erased PII |

Every mutating statement above runs inside ONE MySQL transaction (`getDB()->begin_transaction()`/`commit()`/`rollback()`) - a partial failure rolls back everything, never leaving a half-anonymized account. The anonymizing `UPDATE`'s `WHERE` clause re-checks `status != 'deleted'` in the SAME statement (a concurrent double-erase attempt affects 0 rows and is reported `409 ALREADY_ERASED`, not silently re-run or thrown).

**There is no later purge (decisions 0120 and 0124; the manual purge instructions that stood here are withdrawn).** The anonymized record stays for good. It names nobody, so nothing in it is left for the law to reach; only a specific legal requirement would change that (legal review: #38). **Never delete a `tblUsers` row by hand:** 15 links between tables remove child rows with it, so the account's subscriptions, API keys, codes and the record of dynamic codes that may still forward people would all go too, without a trace. The links cannot be altered (upgrades only add).

**Why the UI requires a TYPED confirmation phrase on top of the password.** `eraseUserAccount()`'s own contract only requires `confirm: true` (a single boolean) - the account dashboard's no-JS `<form>` additionally requires ticking an "I understand this is irreversible" checkbox AND typing the literal word `DELETE` (case-sensitive, enforced BOTH client-side via the `pattern="DELETE"` HTML5 attribute on a `required` input, which blocks submission even with JavaScript disabled, AND server-side in `public_html/account/index.php`'s own POST handler before `eraseUserAccount()` is ever called) - the SAME "UI adds its own extra friction on top of the engine's minimal contract" pattern the account page already uses for "new passwords match" before calling `changeUserPassword()`. The JSON API's documented contract deliberately stays password + `confirm: true` only - the typed-phrase friction is a UI/UX safety net for a human clicking through a web page, not a security control the API needs to additionally enforce for a programmatic caller who already had to supply the correct password.

**Why `GET /account/export/` exists as a second, cookie-only route alongside the CSRF-gated `GET /api/v1/account/export`.** Exactly the same rationale as `account/avatar/`/`account/qr-preview/` (see the note above): a plain `<a href>` "Download my data" link cannot attach the `X-CSRF-Token` header the JSON API's session-only auth model requires, and a data EXPORT (a pure read, no state change) does not need CSRF protection for the same reason those two endpoints don't - the worst a forged cross-site request could achieve is causing the victim's own already-authenticated browser to download something it could already see. Both routes call the identical `collectAccountExportData()` engine function - there is exactly one place that decides what an export contains.

### Records are kept and flagged (decision 0120, #237, 2026-12-24)

- **The rule:** no row is removed as routine clean-up. Empty the personal parts, keep the row and its dates. `tests/test_record_keeping.php` fails on any statement in the program that removes rows (none is left since stage 5). Files (pictures, avatars) are still really deleted.
- **Old emails, log entries, link checks, harmful addresses, change history and emailed sign-in requests (stage 3, decision 0136)** are emptied, not deleted. Each clean-up finds what still HOLDS something (an address that is not empty), never `detailsRemovedAt IS NULL`: an erased account's rows already have that date but are not empty yet. The two logs are worked through by row number from marks in `tblSettings` (`activity_email_details_cleared_to`, `error_log_details_cleared_to`), so kept entries are never read again; deleting a mark only starts again. Upgrade `0069_kept_record_indexes` keeps the other searches quick.
- **Never read a kept record's empty address as an address:** `''` means "not kept any more". Every reader of `tblLinkCheckQueue` asks for `waiting` ones, and every reader of `tblLinkSafetyHits` for unexpired or recent ones; a new one must do the same.
- **Codes:** `deletedAt` set, contents empty and `qrFilePath` empty = finished. "Due" (`codeRetentionDueSql()`) must keep asking `deletedAt IS NULL`: without it, kept rows crowd out new ones and codes stop being emptied on time. A picture that could not be removed keeps its path; the every-minute job looks again at ones up to 2 days old, and once an hour at all of them (that search is slow on a large table).
- **Once a day, live only** (Step 18 of `process_email_queue.php`, `recordKeepingRun()`): empties what an earlier version left in the sessions and key names of erased accounts, and the address and browser name of sessions and reset links that ended more than `activity_visitor_details_retention_days` ago. 500 rows at a time, 20 seconds a run; it carries on the next minute if there is more.
- **Kept rows must never let anybody in.** `tests/integration/record_keeping_real_mysql.php` tries a flagged session, API key, reset link, email-check link and emailed sign-in request.
- The hourly and daily counts (link checks, scan totals, Go2My.Link calls) are no longer tidied.
- **Marks that only count (decision 0123):** API calls (`tblAPIRateLog`), no-JavaScript forms (`tblNoScriptRequests`), accepted human-check tokens and Go2My.Link calls are all kept. The first two lose the address (and email fingerprint) after 24 hours and 2 days: about once in 100 requests (`recordMarksTidyNowAndThen()`) and in the daily clean-up. A new query on these tables must name a short time, or it reads everything ever kept. Tried with a million kept marks in each (MariaDB 10.11): every search under 0.01 seconds. A kept mark takes about 90 to 280 bytes.
- **Removed plans, prices and test-site values (upgrade 0070):** `removedAt` set = it exists for nobody (`recordIsRemoved()`), except in "Show removed plans" and "Show removed prices"; the key stays taken. Read `removedAt` wherever plans or prices are read. A test site's dropped value is renamed to `ended:<number>:<key>` (`siteCopyValueEnd()`), which `siteCopyValuesReadRows()` leaves out; a secret in it is emptied.
- **Dates (upgrade 0062):** use the pieces in `fn_record_keeping.php` (`recordSwitchDateSql()`, `recordLinkEndSql()`, `recordDetailsRemovedSql()`, `recordCreatedAtSql()`). Put them in FRONT of `isActive` or `usedAt`, because SET runs left to right. They are empty until the upgrade is applied, or when that cannot be told: a lost date is better than a failed password reset. An empty date means "not known"; never fill one in. API keys get theirs from upgrade `0060` (`recordKeyOffSql()`). No code writes yet to discounts, code types, ready-made logos, organisations, subscriptions, payments, purchases, invitations or account suspension: whoever builds those must write the dates.
- **Linked sign-ins (upgrade 0063, decision 0121):** read whole rows (`SELECT *`) and ask `oauthLinkHasEnded()`, so the flag is seen whether or not the upgrade check is up to date. `tests/test_record_keeping.php` fails if another statement reads them. Passkeys have no reader yet; the one that is built must refuse an `endedAt` too.
- **Ending a linked sign-in or passkey (stage 4):** only with `recordEndSignInsSql()`. It replaces the provider's identity (or the passkey's number) with `ended:<number>:<fingerprint>`, so no lookup finds the record, whatever the version of the site and also before upgrade 0063; the dates and the reason are extra. The identity is free to be linked elsewhere, as after a deletion. An account has one record per provider (a unique key that cannot be dropped), so linking again uses the ended record again (`oauthReuseEndedLink()`); the earlier link is then only in the activity log.
- **Unconfirmed accounts (decision 0122):** `recordUnconfirmedRun()`, part of the daily clean-up. Only `pending`, never confirmed, never signed in and not a Global Admin; each account in its own transaction, checked again under a lock. A setting that cannot be read, or makes no sense, empties nothing.

### When an API key ends (decisions 0107 and 0119, #236, 2026-12-24)

- **One rule, one file:** `_functions/fn_api_key_expiry.php`. `apiKeyLookup()` and `apiKeyRowState()` answer "does this key work?" for the API and for the test sites' gate; lists and counts use `apiKeyEndSql()`. Never write a second check.
- **Two dates:** `unusedExpiresAt` is the rolling end, moved forward on each use; `expiresAt` is a fixed end. The earlier one counts. For the old secret of a replaced key (`replacedByKeyID` set) only `expiresAt` counts.
- **Existing keys:** `unusedCountFrom` fills itself with the moment of the upgrade, and the time without use never counts from earlier. A key with no stored date yet is worked out from it.
- **Refused by date, then marked.** The date alone refuses a key. Marking (`isActive` 0, `expiredAt`, `deactivatedAt`, `endedReason`) happens when a refused key is tried and every minute (Step 19 of `process_email_queue.php`), live copy only. `expiredAt` never clears, except when the owner replaces the key, and then the old secret moves to a row that carries the marks.
- **Replacing** gives the key's row the new hash and moves the old hash to a new row. So the key's number, the codes it made and its allowance stay together. A request with the old secret is recorded under the key's number.
- **Before upgrade 0060** (`apiKeyExpiryReady()`, which asks for the last column): as before. `apiKeyLookup()` tries the new columns first and falls back only on MySQL error 1054 (unknown column); any other fault means "cannot check", never "let in".
- **Changing the months** marks what had ended under the old number first (`apiKeyMarkEndedBeforeChange()`), then stores every new date in the same transaction (`apiKeyRestateEnds()`).
- **The clock** is checked inside `apiKeyMarkEnded()`, so every way in has it; it answers null when the clocks disagree. A stored end date that has passed is never moved.
- **While the clocks disagree** a use is only counted (`apiKeyNoteUse()` compares them in its own statement), and making or replacing a key is refused (`apiKeyClockRefusal()`).
- **An old secret stops with its key**, so a replacement never leaves the key ending before the old secret's last day (`apiKeyReplacedKeepEnd()`), a use never brings the end forward to within the longest overlap, and a new number of months keeps that day too (`apiKeyRestateEnds()`).
- **Release to every copy together, before `0060` is applied:** a copy running an older program uses a key without moving its stored date forward, and does not know the old secrets' last day differs from the key's.
- **Reminders** (`_functions/fn_api_key_reminders.php`, Step 20 of `process_email_queue.php`, live copy only): `expiryReminderAt` is the only thing remembered for each key, and every reminder still owed is worked out from it (`apiKeyReminderStage()`), so a new list of days needs no upgrade. The email is queued and the date stored in one transaction: both or neither. The admins' email covers every key whose date was stored since the last one (`job:api_key_admin_email` in `tblHumanCheckState` holds up to when), so it goes one run after the owner's.
- **Reminders go out a few accounts at a time** (`CUERCODE_API_KEY_REMINDER_ACCOUNTS`), and `findDueEmailQueueIDs()` weaves password-reset, sign-in and confirmation emails with the oldest-due emails of any kind, three of the first to one of the second (`CUERCODE_EMAIL_QUEUE_FIRST_PER_OLDEST`, `emailQueueInterleaveDueIDs()`) - review fix, #236: the list used to put every urgent email before every other one, which only ever reserved PLACES, not a TURN to be sent; a long enough run of urgent mail used up the whole time budget before it ever reached a notice placed near the end.
- **A Global Admin ending a key** (`adminApiKeyEnd()` in `fn_admin_api_keys.php`) also stops its old secret, writes the reason `ended_by_admin`, and does nothing when the change log cannot be written.

### App integration: ten review findings (#225, 2026-12-24)

- **A failed `make()`/`makeBarcode()` carries its label:** `makePicture()` (`CueRCodeClient.php`) now catches a `CueRCodeClientError` thrown by `call()`, and - whenever a label was actually sent (i.e. this was not `makeWithoutKeeping()`, whose `$options` is `null`) - rethrows a new error carrying the same label as `$idempotencyKey` (the constructor's new, optional 5th argument). `makeWithoutKeeping()` never sets `$idempotencyKey` (no code is kept, so there is nothing to find again).
- **A padded label is refused:** the `idempotency_key` check in `makePicture()` also refuses one with a leading or trailing space (`/^ | $/D`), alongside the existing printable-ASCII-1-to-255 check.
- **The key is wrapped in `\SensitiveParameterValue`:** `$apiKey` is now that type, not a plain `string`; every use reads `->getValue()`. `var_export()` and `(array)` read an object's own properties straight, without `__debugInfo()`'s say in it, so wrapping the VALUE itself is what hides it from those too.
- **A DELETE's `404` after a retry** is read as "it already worked" only when the PROBLEM THAT CAUSED THE RETRY was itself ambiguous (`NO_ANSWER`, or `502`/`504`) - `send()` now tracks `$previousProblem` across the loop and checks IT, not merely "this is try 2 or later". A `404` straight after a try that gave a clear answer (`429`, `503`, or anything else) is a genuine refusal.
- **`sample-app.php`:** the retry without `keep_days` uses a second, different, fixed label (`'sample-nokeepdays-' . $fingerprint`, not the first try's `'sample-' . $fingerprint`), because the request's SHAPE changed; reusing the first try's label for a different-shaped request risks `409 IDEMPOTENCY_KEY_REUSED` on a later, ordinary retry of the original shape. `IDEMPOTENCY_CODE_DELETED` is now handled on that second try too (a third, nested attempt with no label at all). The function's own comment no longer claims it searches by reference first - it never did.
- **`fn_log_mask.php` - `maskSecretQueryValues()` rewritten:** no longer one `preg_replace()` against a pattern that hard-codes every written-out form of a name's own separator. Now: `preg_match_all()` finds every QUERY-STRING BOUNDARY (`CUERCODE_LOG_MASK_QUERY_BOUNDARY_PATTERN`: `?`, `&`, `;` or `%3F`/`%26`/`%3B`) wherever one falls, including inside the value of an unrelated name (an address inside an address); at each, `CUERCODE_LOG_MASK_QUERY_PAIR_PATTERN` tries a "name=value" pair right there, and the NAME is decoded the way PHP itself decodes a query-string key (`queryKeyNameAsPhpWouldRead()`: `urldecode()`, a leading space dropped outright, then any space/dot/unmatched `[` left over becomes `_`) before it is compared against `CUERCODE_LOG_MASK_QUERY_NAMES`. An unrecognised name (`next=...`) is left whole and simply skipped - never swallowed as a "value" - so a boundary written out further inside IT is still found and judged on its own.
- `openapi.json`'s `IdempotencyCodeDeleted` response no longer says `410` can also mean a missing picture (that is `503 CONTENT_UNREADABLE`, stage 5 of app accounts). The integration guide's `.invalid` test address, "wait a minute" and "same, or lower" wording are documentation only.
- **Changing the client needs a new fingerprint, as before:** `tests/test_php_client.php`'s `$phcKnown` array.
- **Tests:** `tests/test_php_client.php` (offline: reflection on `CueRCodeClientError`, source-text checks for L1/L4/L5, `queryKeyNameAsPhpWouldRead()` moved to `test_log_mask.php`), `tests/test_log_mask.php` (the three L6 encodings, plus the "unrelated name never swallows a later boundary" case), `tests/integration/php_client_real_mysql.php` (M1 end to end with a real server that gives up; L5's four combinations, ambiguous and clear, against a real `DELETE`; L4's `var_export()`/`(array)` cast on a real client holding a real key).

### Kinds of link, and encrypted link addresses (web-link plan stage 1, 2026-12-24)

- **Two kinds share `tblQRRedirects`:** `editable` (dynamic codes) and `automatic` (short links of web-link codes). Every query says which: `linkKindSql('editable')` / `linkKindSql('automatic')`, or `/* any kind of link */` after the table name. A picture points at its automatic link (`tblQRCodes.webLinkID`); `tblQRRedirects.qrID` stays empty for those, so the 30-day deletion does not skip their pictures.
- **Addresses (decision 0132):** never write one to a column directly. `linkAddressStore()` gives the value to store (a reference `la1:...` while encryption is on, else the address); pass rows through `linkAddressOpenRows()` right after reading. To compare in SQL, use `dynamicQrStoredAddressIs()` and put the STORED value in the `WHERE`. After blanking a column call `linkAddressForgetUnused()`.
- **Why a separate table:** an encrypted address does not fit the old `VARCHAR(2048)` columns, and an upgrade may only add things.
- **Keys:** the same content keys as codes; `contentStoreKeyNamesInUse()` counts addresses, and `contentResealRun()` moves them to a new key. A test site moves only its own links; the live site does the check queue, flags, harmful addresses and log lines.
- **Not encrypted, on purpose:** the unkeyed fingerprints of harmful and earlier addresses (needed to recognise them), and the addresses written "defanged" in emails already queued.

### Short links for web-link codes (web-link plan stage 3, 2026-12-25)

- **One shared step:** `webLinkDrawn()` in `_functions/fn_web_links.php`. Its header lists the order: decide, check, save our record, draw, make the link, save the code, hand over. Only handing over makes a link `active`; anything that stops earlier leaves it `pending`, and `webLinkTidy()` (every minute) ends it. So a crash at any point never leaves a printed code without its link, only sometimes a link without a code.
- **A new code type is direct** unless it is added to `CUERCODE_WEB_LINK_TYPES` (decision 0131).
- **Our copy of the address** is only ever stored encrypted: `webLinkReserve()` refuses otherwise. The code's stored contents are the short address, so redrawing it stays right.
- **Labels:** the label's row notes the link in the same transaction as the link's record (`apiRetryAttachLink()`), and the code later (`apiRetryAttachCode()`). A repeat first looks for the link on Go2My.Link before asking for it.
- **Never proved ours:** the job leaves a link alone when Go2My.Link's look-up does not show our QR id (its #276). It then tries again after ever longer waits.
- **Testing:** `webLinkTestOptions()` puts pretend services in place, on the command line only.

### Ending and erasing web-link links (web-link plan stage 5, 2026-12-25)

- **Two ways to end a link:** `webLinkEnd()` (one link, with a reason) and `webLinkEndErased()` (an account's, or one whose kept time is over). Both only write here; `webLinkTidy()` then tells Go2My.Link: first "lead to our page", then, for a link never used or of an erased account, "erase it". Only `history_erased: true` counts as erased.
- **Erasing an account:** `dynamicQrMarkOwnerErased()` notes the choice on every kind of link; `webLinkEndErased()` ends the automatic ones that are due, inside the same transaction. Kept ones are ended later by `dynamicQrApplyErasureSwitchOffs()`.
- **Deleting a code:** `webLinkStopForDeletedCode()` runs before the deletion and only ends a link that belongs to the person deleting.
- **The list on the account page (decision 0134):** `webLinkMemberList()` reads addresses tolerantly, because a link whose address cannot be opened must still be stoppable. `webLinkMemberFacts()` has all its words, `webLinkStopForOwner()` ends one with the reason `owner_stopped`.
- **Reported and suspended links (decision 0135):** never empty `destinationURL` of an ended link without `webLinkAddressNeededSql()`; `webLinkForgetSettledAddress()` empties it once nothing needs it. An email line that shows where a code leads is a `dynamicQrDestinationLine()`, never the address, because waiting emails are stored.
- **Suspended addresses (upgrade 0067):** `webLinkAddressSuspended()` for web-link codes (then the code is direct), `dynamicQrSuspendedAddressRefusal()` for dynamic ones (then it is refused). If you change how addresses are compared, change `CUERCODE_WEB_LINK_ADDRESS_FORM`, so that the stored fingerprints are made again.
- **Several addresses for one suspension (upgrade 0071):** `webLinkNoteBlockedAddresses()` decides, in the transaction that suspends, what is blocked: the address kept with every open report (for an automatic suspension only those with `countedForSuspension` = 1; an admin can leave some out with `notBlocked`), always the one the link-safety check has just listed (`listedAddress`, decision 0137), and the one the code leads to now only when it is one of those, an admin ticked it, or nothing tells us an address. `reportID` in a record means "ends when the last report naming this address is dismissed" (`webLinkUnblockDismissed()`); NULL means "until the suspension is lifted". A suspension that blocks nothing still gets one record without a fingerprint, because no record at all means "suspended before upgrade 0071, block the current address". `tblSuspendedAddresses` holds the fingerprints; `suspendedAddressHash` is still only the current address (the bare key name when it is not blocked). `webLinkUnblockAddresses()` empties them when the suspension is lifted. A reported address is not fingerprinted again, so a new `ENCRYPTION_KEY` or address form loses it; an admin can block it again (`dynamicQrBlockAddress()`).
- **The reported address (upgrade 0068):** `tblAbuseReports.reportedAddress` is a reference with the purpose `report`. Anything that sets a report to "actioned" or "dismissed" must call `abuseReportForgetSettledAddresses()` in the same transaction, unless it suspends the code. While a code is suspended that function leaves its addresses alone (decision 0137), so a lift calls it after `suspendedAt` is cleared. Lock the code's row before the report's.
- **Calls kept for stopped links:** a call with `'paceKind' => 'stop'` may use the jobs' part of the minute, then at most `go2mylink_stop_reserve_per_minute` more (`tblGo2MyLinkCalls.forMember` = 2).
- **Page wording:** use `webLinksSwitchOn()` for what happens to new codes, and `webLinkStopPageAvailable()` for what is still true of printed ones after it is switched off.

### Web-link codes without an account (web-link plan stage 4, 2026-12-25)

- **`ownerUserID` is NULL for a visitor's link.** Never cast it to a number in a message: use `linkRowOwnerWords()` ("account 12" or "no account") and `linkRowWord()` / `linkRowOwnerWord()` ("dynamic code" or "web-link code").
- **Counting visitors:** `webLinkVisitorBudget()` wraps `linkCheckBudget()`. The fingerprint includes the day, so two days cannot be linked to each other.
- **The stop code** is made after the link is in use (`webLinkGiveStopCode()`), never stored readable, and never given for a link that belongs to an account. Saving a visitor's code to an account keeps its stop code working.
- **An account's own number** is the limit `link_checks_per_day`. It counts link checks, so for a member it covers new and changed dynamic codes as well.
- **Re-check order** (`dynamicQrRecheckOrderSql()`): the time since the last check, times 30 for a code with an open report, times 7 for one that is a week old at most or has 100 scans. Weights rather than fixed groups, so a flood of new links cannot keep the older ones waiting for ever.
- **A link ended while it is suspended** keeps its address until an admin lifts the suspension (evidence); lifting it does not bring it back.

### Go2My.Link: error names, erasing, and the pause (web-link plan stage 2, 2026-12-24)

- `go2mylinkEraseLink()` looks the link up first; without a matching QR id nothing is erased. Its `429` is about its own daily number, so it never makes the other calls wait (`ownAllowance`).
- `go2mylinkSend()` notes for each paced call whether a proper answer came (`tblGo2MyLinkCalls.failed`; a refusal is a proper answer). `go2mylinkIsFailing()` is asked only before making an automatic link: never add it to takedowns.

### The integration guide (app integration plan stage 4, 2026-12-24)

- `public_html/developers/integration/index.php`. `php_client_real_mysql.php` takes the program in section 3 from the page and runs it against the real API, so keep the ids `guide-first-code` and `guide-first-run`.
- When short links are built, change what section 5 and "Planned integrations" say about what a code holds.

### The PHP client (app integration plan stage 3, 2026-12-24)

- **Master copies:** `_includes/downloads/php-client/` (`CueRCodeClient.php`, `sample-app.php`), outside the web folder so the server cannot run them. `/developers/php-client/?file=client|sample` hands them out and works out the version and fingerprint from the files.
- **Changing the client:** raise `VERSION`, add a line to "Versions" on the page, and put the new fingerprint in `tests/test_php_client.php`, which fails otherwise. It must stay one file that uses none of our own functions.
- **What is tried again:** no answer, a cut-off answer, 429, 502, 503, 504 and `IDEMPOTENCY_IN_PROGRESS`. One try gets at most half the total time.
- **Tests over real https:** `tests/lib/tls_front_server.php` is a small https front for PHP's own web server that can lose, cut or delay an answer on purpose.

### `GET /me` (app integration plan stage 2, 2026-12-24)

- `_functions/fn_api_me.php`. It reads the row of the secret that was SENT; the router's `$auth['apiKeyId']` is the key that took over, whose allowance both share.
- Its numbers follow the rule of the place that enforces them: `checkRateLimit()`'s two windows (this call already recorded), `limitFor('saved_codes')`, `codeKeepLimitsFor()`, `apiKeyEndSql()`. Change one of those and check this too.
- `countSavedQrCodesForUser()` and `limitFor()` hide a read failure behind a number, so it counts for itself and asks `featuresReadFailed()`; then 503.

### An app's own reference on a code (app integration plan stage 1, 2026-12-24)

- **One file:** `_functions/fn_app_reference.php`. Column `tblQRCodes.externalRef` (upgrade `0064`), compared byte for byte.
- **Read or refused in one place:** `appReferenceOrRefuse()`, called before a repeat label is taken, so a refused request leaves nothing behind. `saveQRCodeRecord()` names the column only when there is a reference.
- **Whoever empties a code must empty it too:** `codeRetentionBlankSql()`, `accountEraseCodeContent()` and `contentResealToClearSql()` do; `appReferenceClearDeleted()` in the daily clean-up catches one left by a copy of the site running older code.
- **Whoever shows a code must ask whose it is:** `fetchQrCodeRowByUuid()` always reads the column; `handleGetQRCode()` shows it only to the account that made or saved the code, and leaves the field out altogether for anybody else.
- **Logs:** the search address is masked by `maskSecretQueryValues()` (`fn_log_mask.php`), because an activity-log line outlives the code. The web server's own access log is outside the program.
- **Copies share one database,** so a search is limited to codes made on the copy that answers (`siteCopy`). The other lists still show every copy's codes, as before.
- **Lists:** `qrCodesOfAccount()` is the one query for `saved=true`, `false` and `all`.
- Not for dynamic codes yet (phase 4).
- `install.sql` is the unchanged starting point, as for upgrades 0046 onwards; a new install gets the column from the upgrade.

### Sending an API request again (#236, 2026-12-24)

- **One file:** `_functions/fn_api_retry.php`, used by `handleGenerate()` and `handleBarcodeGenerate()`. Table `tblAPIRetryLabels` (upgrade `0061`); until it is there the header is ignored.
- **One at a time:** a database lock (`GET_LOCK`) named after the label is held while the label is being decided and, if a new code is being made, until it is attached - so calls at the same moment wait (10 seconds at most) and then get the finished code. The server lets the lock go by itself if the program stops.
- **The lock is freed as soon as the label is settled** (review fix, #236): `apiRetryClaim()` calls `apiRetryLetGo()` itself the moment a request turns out to be a repeat, a different request or gone - it is not making anything, so there is nothing left to hold the lock for. `apiRetryFinish()` (called once the code has been made, kept or not) does the same once the label's own row is updated. The `register_shutdown_function('apiRetryLetGo')` set up in `apiRetryClaim()` stays registered throughout as a safety net for any other way the request ends; by the time it runs the lock is usually gone already, so it does nothing a second time. The unique column `activeLabel` is a second guard; it is emptied when a label ends, so ended rows can stay.
- **No code without its label:** `saveQRCodeRecord()` writes the code's number into the label's row in the transaction that makes the code. A label that is not finished and has no code, or a code without its picture, is freed by the next request (`apiRetryJudge()`).
- **A label is recorded for an account only while that account is active** (review fix, #236): the INSERT is an `INSERT ... SELECT ... FROM tblUsers WHERE userID = ? AND status = 'active' LOCK IN SHARE MODE`, exactly `saveQRCodeRecord()`'s own pattern, closing the same race with an account being erased at the same moment. If it finds no active row, no label is kept and the request carries on untracked - `saveQRCodeRecord()` makes the same check again when it tries to record the code, so nothing is recorded for a gone account either way.
- **Every refusal in between frees the label:** the shutdown-function release covers anything the explicit releases above do not reach.
- **The label is looked up before the rest of the request is checked,** so a setting changed since cannot refuse a repeat.
- **When the check cannot be made, the answer is 503** and no code is made: an app that sends a label relies on it. **A missing picture FILE gives the same 503** (review fix, #236: it used to give 410 `IDEMPOTENCY_CODE_DELETED`, which is now reserved for a record that genuinely says the code is deleted - a missing file on an otherwise-live record may be a passing storage problem, not a permanent "stop retrying").
- **Before dynamic codes open to API keys, labels must cover them too:** each one takes a place for good. Today the header is refused for them.
- **The `Idempotency-Key` header is itself redacted before any request is logged** (review fix, #236): it joins `CUERCODE_LOG_MASK_SENSITIVE_HEADERS` (`fn_log_mask.php`), the one shared list `sanitiseRequestHeaders()` (`fn_error_handler.php`) and `redactSensitiveHeadersJson()` both read - the second cleans up rows logged before this fix, or by an older copy of the site, as part of the daily clean-up (`scrubbedLogValue()`, `fn_email.php`).
- Changing `ENCRYPTION_KEY` makes labels sent before it unknown, so a repeat across the change makes a second code.

### Per-Record Encryption Salt (F-006/G-010/DS-7, Epic E3 stage 1, 2026-07-10)

`fn_encryption.php`'s `encryptValue()`/`decryptValue()` no longer rely on a single global `ENCRYPTION_SALT` constant shared by every encrypted value in the database. Every call to `encryptValue()` that does not supply an explicit `$salt` now generates a fresh, cryptographically random 16-byte salt for THAT VALUE ONLY (`random_bytes(16)`), derives an independent AES-256 key via HKDF from it, and embeds the salt directly in the returned ciphertext blob (packed format: `[salt length (1 byte)][salt][IV (12 bytes)][GCM tag (16 bytes)][ciphertext]`, base64-encoded) - this makes `decryptValue()` fully self-describing from the master key alone, with no separate salt to track or pass around. An explicit `$salt` argument is still honoured verbatim (any length) for deterministic/reproducible testing.

An optional 4th by-reference parameter, `encryptValue($plaintext, $key, $salt, &$usedSaltOut)`, lets a caller capture the salt that was generated. `fn_config.php`'s `setConfig()` uses this to ALSO mirror the salt into a new `tblSettings.encryptionSalt BINARY(16) NULL` column, purely for DBA-visible auditability that per-record salting is genuinely happening (it is not read back by `getConfig()` - the embedded, self-describing blob is authoritative for decryption). Since all `isSensitive` seed values ship EMPTY, no re-encryption of real data was needed for this change.

`ENCRYPTION_SALT` remains definable in `_auth_keys/auth_creds.php` (note: no `auth_creds.example.php` template is actually committed — the `**/_auth_keys/*.php` ignore rule blocks it; tracked in #113) for backward-compatibility of the constant's existence, but is no longer consulted by the default (no-explicit-salt) code path - it is effectively legacy/vestigial. Verified via a scratch-DB round trip: two different `isSensitive` settings produced two different 16-byte salts and two different ciphertexts for otherwise-similar plaintext.

### Braille Dot-Geometry Approach & Grade-1 Scope (#49, 2026-07-10)

`fn_qr_accessible_pdf.php` draws Braille as **geometric dot patterns**, not a Unicode Braille font. Two reasons this is not optional:

1. **Core FPDF fonts have no Braille glyphs.** The library only ships Courier/Helvetica/Times/Symbol/ZapfDingbats (single-byte WinAnsi/CP1252 core fonts) — embedding a Unicode Braille TTF is out of scope for this feature.
2. **Embossing needs real dot geometry, not character rendering.** A swell-paper/embosser pass reproduces raised dots from actual coordinates, not from however a font renderer happens to draw a Unicode Braille codepoint glyph.

**How the dots are drawn:** core FPDF has no native circle/ellipse operator (only straight-edged `Rect()`/`Line()`), and reaching into FPDF's protected `_out()` method to draw true Bézier circles would require subclassing `\FPDF` — which introduces a load-order precondition (the FPDF library must be `require`d before the subclass is *declared*, not merely before it's *called*, since `class X extends Y` resolves `Y` immediately). Instead, `drawFilledCircleOnPdf()` approximates a filled circle as a small stack of full-width `Rect()` "strips" whose half-width follows the circle equation (`circleStripHalfWidthMm()`, a pure/unit-tested helper: `sqrt(r² - dy²)`). At the ~1.5mm dot size Braille actually needs, this reads as a clean round dot on any real printer/embosser, and it needs nothing beyond `\FPDF`'s public API — no subclass, no load-order precondition beyond the type-hint being resolvable *at call time* (which production's `bootstrap.php` always guarantees).

**Dot geometry constants** (approximate "Marburg Medium" print/embossing figures, commented at the top of `fn_qr_accessible_pdf.php`): dot ⌀ ~1.5mm, intra-cell dot pitch ~2.5mm, inter-cell (character) pitch ~6.0mm, line pitch ~10mm. These are widely-cited approximate figures, **not an embosser-certified spec** — real hardware (BANA "standard"/"jumbo" cells, etc.) varies slightly. Always print/emboss at 100% scale.

**Grade-1 (uncontracted) scope only.** Implemented: a-z, 0-9 (behind the Braille number sign, dots 3-4-5-6, one per digit *run* not per digit), a single-letter capital indicator (dot 6), space, and a small common-punctuation set (period/comma/semicolon/colon/question/exclamation/hyphen/apostrophe). **Grade-2 (contracted) Braille is explicitly out of scope** — whole-word/part-word contractions (e.g. a single cell standing in for "the") need a large, locale-specific contraction dictionary and disambiguation logic that a short QR caption does not warrant. Any character outside the implemented subset renders as a documented blank cell (`brailleTransliterateGrade1()`) rather than being silently dropped or mis-transliterated, keeping caption↔cell alignment predictable.

**Tactile locator frame is an original design**, not a reproduction of Chulalongkorn University's Thai petty patent No. 17871 (Thailand-only, and the roadmap directive was to design a distinct variant regardless of jurisdiction). See `drawTactileLocatorFrame()`'s docblock for the exact geometry (continuous frame + 4 corner "L" marks + 1 bottom orientation dot).

### Bulk-Pipeline Accessibility Parity (#57, 2026-07-18)

`fn_api_bulk.php` now applies `applyAccessiblePreset()` (fn_qr_options.php) **per item** in both `handleBulkGenerate()`'s ZIP loop and `handleBulkAverySheet()`'s Avery-fork loop, closing the gap flagged (and deliberately left open) when #48 shipped. Two things worth knowing if you touch this code:

- **Manifest `accessible:` detail-line format.** A successful accessible item's `[NNN] OK type=... file=...` manifest line is immediately followed by a 6-space-indented detail line reading `accessible: contrast=X:1 (level)`, with `recommended_print_size_mm=N` appended (2-space-separated) only when that item also supplied `scan_distance_cm`. This line NEVER appears for `preset=none`/absent items (`applyAccessiblePreset()`'s no-op guarantee) and never follows a FAILED line (a sub-3:1 item never reaches the OK line at all — it `continue`s to a `[NNN] FAILED ... reason=Accessible preset rejected: contrast ratio X:1 is below the WCAG minimum of 3:1.` line instead, contributing no ZIP entry). Real captured values: default black-on-white → `contrast=21:1 (pass)`; `#777777` on `#888888` → `1.26:1` (below the 3:1 floor). Note the ratio is `(string)`-cast from a `round(..., 2)` float, so a whole number like `21.0` prints as `21`, not `21.0` — don't hardcode a trailing `.0` in any future assertion here.
- **Per-item failure, not a batch 422 — deliberate, not an oversight.** `/generate` rejects a sub-3:1 pair with a single `422 ACCESSIBLE_CONTRAST_TOO_LOW`. Bulk does NOT replicate that HTTP-level rejection: a failing item is a manifest FAILED line (ZIP pipeline) or a blank label slot (Avery fork) — the pre-existing "individual failures never abort the batch" invariant wins, and the pre-existing `422 BULK_AVERY_ALL_FAILED` (Avery, all-items-failed) is the only new-request-level status this touches, unchanged.
- **CSV boolean cell semantics** (`bulkCsvCoerceBoolean()`, `fn_api_bulk.php`) - the two boolean reserved CSV columns, `transparent` and `quiet_zone`, are coerced case-insensitively: `false`/`0`/`no`/`off` → `false`; anything else non-empty (including `true`/`1`/`yes`/`on`) → `true`. This exists because a bare `(bool)` cast of the raw CSV string `"false"` evaluates to PHP `true` (only `''` and `'0'` are falsy strings) — `buildCustomizationFromRequest()` downstream still does that bare cast, so the coercion has to happen in `parseBulkCsv()` before the value ever reaches it. The CSV reserved-column list (`CUERCODE_API_BULK_CSV_RESERVED`) is now the full 20-key set matching every key `buildCustomizationFromRequest()` recognises (previously missing `marker_border`/`marker_center`/`quiet_zone`/`version`/`preset`/`scan_distance_cm`/`pdf_layout` — a CSV-only caller had no route to the accessible preset or any PDF layout at all).
- **Testable body injection**: `handleBulkGenerate(array $auth, ?array $requestData = null)` — the second parameter exists purely so tests can drive the function end-to-end without a live HTTP server (`php://input` is a read-once stream, unusable from CLI test code). `null` (the router's unchanged call site) preserves the original php://input-reading behaviour exactly.

### Non-QR Barcode API (#69, 2026-07-22)

`POST /api/v1/barcode` + `POST /api/v1/barcode/preview` generate NON-QR barcode symbologies via the vendored `tecnickcom/tc-lib-barcode` library, alongside (not inside) the existing chillerlan/php-qrcode QR pipeline. A few design decisions worth knowing if you touch this feature:

- **Library choice: tc-lib-barcode, not a fallback.** The STEP 1 validation probe (Code128 + DataMatrix, SVG+PNG, `php -d error_reporting=E_ALL -d display_errors=1`) produced ZERO deprecations/errors on PHP 8.4.19, so the picqer/php-barcode-generator (1D-only) fallback path was never needed — this integration covers the FULL 11-symbology set (8×1D + 3×2D) with one library. See `fn_barcode_generate.php`'s file header for the exhaustive symbology list and the exact `Barcode::BARCODETYPES` type strings used.
- **Separate endpoints, not an overload of `/generate`.** Most QR customisation (colours, module/marker shapes, logos, frames) does not apply to a barcode symbol, and `/generate`/`/preview` are heavily audited surfaces — a distinct pair of routes (`handleBarcodeGenerate()`/`handleBarcodePreview()`, `fn_api_generate.php`) keeps that pipeline byte-for-byte untouched. Both new handlers ARE added to `fn_api_generate.php` itself (not a new `fn_api_barcode.php` file) specifically so the `tests/test_error_catalogue.php` 13-file scanned allowlist needs zero changes — the file was already in it.
- **Reuses the `generate`/`preview` API-key scopes**, not new ones — barcode generation is the same CAPABILITY as QR generation from a scope-taxonomy point of view. This keeps `fn_api_keys.php`'s `CUERCODE_API_KEY_SCOPE_ALLOWLIST` at exactly 7 entries (a `test_openapi_render.php` drift guard asserts this count) — do NOT add `barcode`/`barcode:preview` scopes without also reviewing/updating that guard.
- **Zero new `error_code`s.** `handleBarcodeGenerate()`/`handleBarcodePreview()` emit only `MISSING_FIELD`, `FIELD_TOO_LONG`, `SERVICE_UNAVAILABLE`, and `GENERATION_FAILED` — all pre-existing, already-documented codes, mirroring exactly how `buildPayload_gs1_product()`'s GTIN validation failures surface as a generic `422 GENERATION_FAILED` rather than a bespoke `INVALID_GTIN` code. This means `openapi.json`'s `x-error-codes` catalogue and `tests/test_error_catalogue.php`'s entry-count assertion needed ZERO changes for this feature — only the two new `paths` entries + 4 new `components.schemas` entries + the additive `PaymentRequired.feature` property were added.
- **Tier gating: `barcode_generation` featuresJSON key, seeded `true` on ALL FOUR plans** (anonymous/free/pro/business, `seed_data.sql`) — this is a framework-readiness gate (proves `requiredFeature` on the router actually works end-to-end, its first live use since the E4 framework stage) rather than a live restriction. **Owner decision needed**: whether/how to split barcode access by tier in the future (e.g. limit anonymous callers to 1D-only, or cap symbologies-per-day) is intentionally left open — flip individual plans' `barcode_generation` to `false` and/or add a new `limitsJSON` key (e.g. `barcode_formats_allowed`) whenever that decision is made; zero code change either way, per the existing tier-gating engine's design.
- **STRICT validation lives in `fn_barcode_generate.php`, not the library.** tc-lib-barcode itself is LENIENT — it silently zero-pads and recomputes malformed EAN/UPC input rather than rejecting it (verified empirically while vendoring: `getBarcodeObj('EAN13', '40063813339', ...)` — an 11-digit input — pads and encodes rather than erroring). `normalizeBarcodeData()`/`normalizeGtinLikeData()`/`gtinCheckDigit()`/`upcEExpandToUpcA11()` are the ONLY thing standing between a malformed request and a barcode that LOOKS valid but decodes to the wrong product/value. The universal GTIN check-digit algorithm (reverse the digits, alternate weight 3/1 from the rightmost) is verified against the same weighting for EAN-8/UPC-A/EAN-13 alike; UPC-E expansion is verified against a real, publicly documented UPC-A/UPC-E pair (Cheerios cereal: `042100005264` ⇄ `04252614`) in `tests/test_barcode.php`, not merely self-consistency.
- **`bcmath` / PDF417** — see the Third-Party Libraries table above for the full caveat. Every symbology OTHER than PDF417's numeric-compaction path is completely unaffected by `bcmath`'s presence or absence.
- **`show_text` (HRI caption) is hand-rolled, not a library feature.** tc-lib-barcode's SVG/PNG renderers draw bars/modules only — no human-readable-interpretation text. `wrapBarcodeSvgWithText()` nests the library's own `<svg>` output inside a taller wrapper `<svg>` with an appended `<text>` element (SVG natively supports nested `<svg>` elements, so the inner markup's own geometry never needs parsing/rewriting); `appendBarcodeTextToPng()` uses GD's built-in bitmap font (`imagestring()`, font index 3) — no TrueType dependency, unlike `fn_qr_frames.php`'s more elaborate TTF-first frame-label renderer (a barcode caption is a small, secondary annotation; the built-in font is adequate). Both fail OPEN (return the unmodified barcode) on any rendering error, mirroring the QR pipeline's logo-overlay failure posture — a caption is a nice-to-have, never worth failing the whole request over.
- **2D follow-up: none needed.** Unlike a picqer fallback scenario (which would have been 1D-only, deferring DataMatrix/PDF417/Aztec), tc-lib-barcode covers the full 2D set from day one — there is no "2D follow-up" backlog item for this feature.

### Library watch (#139, 2026-11-25)

The libraries are downloaded by hand and committed (decision 0011), so Dependabot cannot see them. Instead, `.github/workflows/library-watch.yml` runs `php tools/check_library_updates.php` on the 1st of each month (07:17 UTC) and on demand.

- **The list:** `web/CueRCode.net/_libraries/PINNED_VERSIONS.json`. `libraries` (PHP libraries, fingerprinted by `check_vendored_libraries.php`) and `frontend` (Bootstrap, jQuery, Font Awesome, Swagger UI, Twemoji) hold the versions; `watch` says where each one's releases (GitHub tags or npm) and advisories (OSV ecosystem and name) live. The fingerprint check reads only `libraries`. A `frontend` entry's `marker` is checked against the committed file by `tests/test_library_updates.php`, so the list cannot drift. FPDF is called 1.86 but its GitHub tag is 1.8.6 (`upstreamVersion`).
- **Exit codes:** 0 up to date (or lookups failed, see the report), 10 a newer release exists, 20 a known advisory affects a pinned version. The workflow goes red on 20 (and if the tool itself crashes), never on a plain outage.
- **The issue:** exactly one open issue titled "Library watch: updates / advisories" (labels `security`, `infrastructure`). It is edited each month, never duplicated, never closed by the job. If a person closes it, the next month that has something to say opens a new one.
- **Never auto-upgrades.** The report lists the manual steps: replace the folder, `php tools/check_vendored_libraries.php --update`, read the diff. Front-end libraries also have CDN addresses with integrity hashes and a Content Security Policy to update.
- **Try it:** `php tools/check_library_updates.php` (real network, read-only), `--offline` (shows the outage wording), `--report=FILE --json=FILE`. Set `GITHUB_TOKEN` for a higher GitHub rate limit; it is only ever sent to `api.github.com`.
- **Limits:** the OSV answer's second page is not followed (no pinned library has near the hundreds of advisories needed); a library whose advisories only list git commit ranges is treated as affected (fail closed). The job only runs from `main`, so it starts after the first promotion.

### Emoji Centre-Icon Picker + Ingest Watch (#67/#68, 2026-07-22)

Native, vector-first emoji centre-icon picker (`emoji:<codepoint-seq>` logo source) + the repo's first scheduled GitHub Action to watch for upstream drift. Design decisions worth knowing if you touch this feature:

- **Same-directory, same-basename SVG+PNG twins — reuses `loadLogoImage()`'s Issue #65 PNG-twin lookup UNCHANGED.** Every vendored emoji ships as `<seq>.svg` + `<seq>.png` living in the SAME flat directory (`public_html/assets/img/emoji/`), e.g. `1f600.svg` + `1f600.png`. `resolveEmojiLogoPath()` only ever RETURNS the `.svg` path; `loadLogoImage()` already looks for a same-basename `.png` twin next to any `.svg` it is handed (the #65 fix for predefined logos) and transparently substitutes it for raster (PNG/JPG/GIF/WEBP) QR output. Net effect: `overlayLogoOnRaster()`/`overlayLogoOnSVG()`/`loadLogoImage()` needed **zero code changes** for this feature — only the new path-resolution layer (`getEmojiLogoPath()`/`resolveEmojiLogoPath()`, `fn_qr_logo.php`) is new. This is a deliberate DEVIATION from the original issue #67 scope note (which sketched separate `{svg,72}/` subdirectories) once the #65 mechanism was re-read closely during implementation — the flat/twin layout gets the exact same raster+vector coverage for less code.
- **Twemoji, not Noto — the PNG side solves GD's "cannot rasterise SVG" limitation with zero server work.** `jdecked/twemoji` (the community-maintained continuation of Twitter's original open-source emoji set) ships BOTH per-codepoint SVGs and pre-rendered 72×72 PNGs upstream — unlike Noto Emoji (SVG-only, would need a build-time rasteriser this sandboxed dev/CI environment does not have, mirroring the exact `tools/render_logo_pngs.php`/Imagick gap documented for predefined logos). Vendored at tag `v17.0.3` (commit `b6b55fe`), tracked in `tools/emoji_vendor_version.json`.
- **Curated STARTER set (~400 of ~4,000 upstream emoji), not the full catalogue.** `tools/emoji_curated_map.php` hand-curates a name/group/keywords entry for each vendored emoji, spanning 9 categories (Smileys & Emotion, People & Body, Animals & Nature, Food & Drink, Travel & Places, Activities, Objects, Symbols, Flags) and deliberately including every QR-type use-case the owner named (📍 location, ✉️ email, ☎️/📞 phone, 💬 message, 🔗 link, 📅 calendar, 🎵 music, 📷 camera, ⭐ rating). Expanding the set later is a pure asset-vendoring + curation exercise (copy the SVG+PNG twin, add a `tools/emoji_curated_map.php` entry, re-run `tools/emoji_index.php`) — no code change.
- **`emoji-test.txt` was UNREACHABLE from this session's sandbox (proxy blocks `unicode.org`, verified `403`/`connect_rejected`) — the documented fallback path is what actually shipped.** `tools/emoji_index.php` tries Unicode's `emoji-test.txt` FIRST (the authoritative name/group source) and falls back to `tools/emoji_curated_map.php` on any fetch failure, never blocking or failing the build either way. **On a real CI runner (no such proxy restriction) the fetch is expected to succeed**, giving the index fully Unicode-authoritative names/groups the next time it regenerates there — this is a genuine environment difference, not a design compromise; verify by running `php tools/emoji_index.php` (no `--no-fetch`) in CI and checking the output's `"source"` field says `unicode-emoji-test.txt + ...` rather than the fallback string.
- **Filesystem-indexed, NOT `tblPredefinedLogos` rows.** `emoji-index.json` (generated, committed) is the sole source of truth for the picker UI and `getLogoPath()`'s resolution — no database involvement anywhere in the emoji path, keeping `tblPredefinedLogos` a curated BRAND list (26 rows) rather than growing to thousands of filesystem-indexed rows.
- **No upload, no SVG active-content screening for emoji.** Unlike user-supplied logos (`screenSvgLogoContent()`/F-024), emoji assets are exclusively repo-vendored — `getEmojiLogoPath()`'s STRICT `^[0-9a-f]{2,6}(-[0-9a-f]{2,6}){0,6}$` regex + `resolveEmojiLogoPath()`'s realpath-under-base containment guard (the SAME `isPathWithinAllowedBase()` primitive every other logo-path resolver in `fn_qr_logo.php` uses) are the only gates — a malformed/unknown sequence resolves to `null` (silent no-overlay, QR still generates) rather than a 422, matching the existing "unresolvable logo" fail-open convention.
- **Emoji-ingest workflow opens a diff-report ISSUE, never a bot PR** (`.github/workflows/emoji-ingest.yml`) — the 2026-07-18 working agreement (see `.claude/HANDOFF.md`) has agents/automation not opening PRs; issue #68 explicitly left the PR-vs-issue choice open for a scheduled Action and this session defaulted to the issue mode. It compares `tools/emoji_vendor_version.json`'s pinned tag against the latest upstream release tag, diffs the two tags' `assets/svg/` trees via the GitHub Git Trees API (no full clone) to list genuinely NEW codepoint sequences, and de-duplicates against any already-open report. **The owner can opt into PR mode later** by replacing the final `gh issue create` step with a commit+`gh pr create` sequence — the drift-detection/delta-computation logic upstream of that step needs no change.
- **CC-BY-4.0 attribution satisfied two ways**: a dedicated `/attributions` page (footer-linked from every page) plus an inline credit directly under the picker grid in the Logo tab — belt-and-braces, since the licence requires attribution wherever the graphics are actually used, not merely somewhere on the site.

### API Error-Code Catalogue Drift Guard — Token Scanner, Not Regex (#58, 2026-07-18)

`tests/test_error_catalogue.php` statically re-derives the REAL set of error codes the API emits by scanning the 13 production files a request can actually reach, and diffs that set (both directions) against `openapi.json`'s new `ErrorResponse.x-error-codes` array. If you ever touch this test - or write a similar static-scan drift guard elsewhere - the one rule worth internalising:

- **Use `token_get_all()`, never a delimiter-bounded regex, to find a literal argument inside a function call whose OTHER arguments are free-form human text.** The obvious-looking regex `/errorResponse\(\s*'[^;]+',\s*\d+,\s*'([A-Z_]+)'/` (bounding the first argument on "no semicolon before the next comma") looks reasonable right up until a real error MESSAGE contains a semicolon of its own - which it does, for real, today: `fn_api_account.php:895` reads `'Account management requires an interactive session; API keys cannot manage the account.'` as `errorResponse()`'s first argument. A `[^;]`-bounded regex stops dead at that semicolon and never reaches the real `403 ACCOUNT_MANAGEMENT_FORBIDDEN` third argument a few lines later - a silent under-count, not a crash, which is the worst kind of scanner bug (it looks like it worked). `errcatExtractLiteralThirdArgCodes()` instead tokenizes the file with `token_get_all()` and walks the argument list at real parenthesis depth, splitting on TOP-LEVEL commas only (depth === 1) - a semicolon (or a comma, or a nested function call) inside a `T_CONSTANT_ENCAPSED_STRING` token is just string content to a tokenizer, never mistaken for a boundary. The other four emission idioms this file scans (`'errorCode' => 'X'`, `'code' => 'X'`, `$errorCode = 'X'`/`$authErrorCode = 'X'`, `'error_code' => 'X'`) are all simple `key => literal` / `var = literal` shapes with no free-form text anywhere near the literal, so a plain regex over `php_strip_whitespace()` output (comments stripped, string literals intact) is simpler and perfectly safe there - the lesson is specific to "a regex boundary character that can also appear inside adjacent free-form text", not a blanket "always tokenize" rule.
- **Static scan, never `include()`/`require()`.** Every scanned file is read as TEXT (`file_get_contents()` / `token_get_all()` / `php_strip_whitespace()`), never executed - several (the router especially) have real side effects (CORS headers, session touches, `dbQuery()` calls) the instant they run, which would either fatal under the CLI test harness (no DB) or corrupt later tests' state.
- **The negative-proof convention applies here too.** Before shipping, one documented code (`WEAK_PASSWORD`) was deliberately deleted from `x-error-codes`, the suite re-run to confirm the guard failed with the expected `DRIFT GUARD: ... (emitted-but-undocumented: WEAK_PASSWORD)` message, then restored and re-verified green - the standard "prove the guard can actually fail" check this repo applies to every new drift guard (see also `test_openapi_render.php`'s router/scope guards).

### Premium Tier & Feature Gating Engine (Epic E4 framework stage, #25/#26/#53, 2026-07-10)

**OWNER REQUIREMENT this whole subsystem exists to satisfy:** the tier system is FULLY EXTENSIBLE and DATA-DRIVEN. Plans, feature assignments, limits, and price points live entirely in `tblSubscriptionPlans` JSON columns, admin-editable (via SQL/phpMyAdmin today; the E3-admin-stage plan editor later) - **adding a new tier, moving a feature between tiers, or changing a price never requires a code change or a deploy.**

#### How to add or modify a premium tier

To **add a brand-new tier** (e.g. a 5th "enterprise" plan), run one INSERT:

```sql
INSERT INTO `tblSubscriptionPlans`
    (`planKey`, `planName`, `priceMonthly`, `priceYearly`, `currency`, `featuresJSON`, `limitsJSON`, `sortOrder`)
VALUES (
    'enterprise', 'Enterprise', 199.99, 1999.99, 'GBP',
    '{"expiry_scheduling":true,"password_protected_qr":true,"sso":true,"organisations":true,"webhooks":true,"csv_export":true}',
    '{"saved_codes":-1,"bulk_batch_size":9999,"dynamic_codes":-1,"api_keys":100,"analytics_days":-1,"api_rate_limit_per_min":5000,"api_rate_limit_per_day":1000000}',
    4
);
```

The moment a `tblSubscriptions` row points a user/org at `planKey = 'enterprise'`, `fn_features.php` resolves it - **zero PHP file changes**. This was proven live this session: a synthetic 5th plan was inserted into a scratch database, a user subscribed to it, and a real HTTP `POST /api/v1/bulk-generate` request with 2,001 items (over every SEEDED tier's cap) succeeded because the new plan's `bulk_batch_size` was 9999 - see CHANGELOG.md/`.claude/HANDOFF.md` for the pasted evidence.

To **move a feature between tiers** or **change a limit**, `UPDATE` the relevant plan row(s):

```sql
UPDATE `tblSubscriptionPlans`
   SET `featuresJSON` = JSON_SET(`featuresJSON`, '$.webhooks', true)
 WHERE `planKey` = 'free';
```

To **change a price point**, `UPDATE priceMonthly`/`priceYearly`/`currency` - nothing else reads those columns except a future pricing page and the (deferred) PayPal integration, neither of which hardcodes a value.

To **gate a brand-new feature or limit** in application code, just call `featureEnabled('your_new_key', $userID)` / `limitFor('your_new_key', $userID)` at the point that needs it - **no plan row needs the key yet**; every plan simply reads as denied/0 (fail-closed) until an admin adds it to whichever plan rows should have it, making rollout opt-in per tier with zero migration.

#### `featuresJSON` / `limitsJSON` schema

Both columns are flat JSON objects - no nesting, no per-tier PHP branches read them:

- **`featuresJSON`** - `{ "key": true|false, ... }`. Seeded keys: `expiry_scheduling` (FG-005), `password_protected_qr` (FG-004), `sso` (Epic E2), `organisations` (Epic E3 org stage), `webhooks` (FG-013), `csv_export` (Epic E11). `featureEnabled($key, $userID)` returns `false` for any key absent from the resolved plan - fail-closed, not fail-open.
- **`limitsJSON`** - `{ "key": <int>, ... }` where **`-1` means unlimited**. Seeded keys: `saved_codes`, `bulk_batch_size` (the ONE limit this framework stage wires to a live enforcement point - `fn_api_bulk.php`), `dynamic_codes`, `api_keys`, `analytics_days`, `api_rate_limit_per_min`, `api_rate_limit_per_day` (the latter two are pushed onto `tblAPIKeys.rateLimitPerMin`/`PerDay` by `syncApiKeyLimitsForUser()` whenever a subscription's plan changes - see "Enforcement design" point 4 in PROJECT_ROADMAP.md). `limitFor($key, $userID)` returns `0` for any key absent from the resolved plan - fail-closed, not unlimited.

#### Plan resolution rules (`_functions/fn_features.php`)

- **No user/org (anonymous visitor)** → the `anonymous` plan.
- **A logged-in user/org with no active/trialing/past_due subscription row** → the `free` plan. **This is an owner decision made without an explicit sign-off** (the task left it open) - the alternative would be defaulting an unsubscribed account to the `anonymous` plan instead. `free` was chosen because an account already earns persistence/saved-codes value over a true anonymous visitor, matching the tier matrix's intent; flag for an owner opinion if this should differ.
- **`past_due` subscription** → `planForUser()`/`planForOrg()` still report the subscriber's REAL paid plan (for display: "your Pro plan payment is past due") but `featureEnabled()`/`limitFor()` (the actual gating calls) transparently downgrade to the plan named by the `billing_past_due_downgrade_plan_key` setting (seeded `free`) for every check - existing gated objects are never hidden/deleted (there is no code path that does that), only NEW creation checks see the downgraded, more restrictive plan. Verified live: a scratch-DB user with an active `pro` subscription but `status = 'past_due'` was rejected at 51 bulk items (the `free` cap) and accepted at 49, over real HTTP.
- **`cancelled`/`expired`** subscriptions simply stop being resolved by `resolveActiveSubscription()` (it only selects `active`/`trialing`/`past_due`), so the subject falls back to `free` (or the org's legacy `tblOrganisations.subscriptionTier` hint, or `free`) on the very next request - no cleanup job needed.
- **Fail-safe defaults:** if the database is unreachable, or even the fallback plan row is missing (an unseeded install), `fn_features.php` degrades to a hard-coded, conservative shape (`cuercodeFailSafePlan()` - `bulk_batch_size: 25`, no features) rather than granting unlimited access or fataling.

#### Wired gate this stage: `bulk_batch_size`

`fn_api_bulk.php`'s `handleBulkGenerate()` replaced its old fixed `getBulkMaxItems()`/`api_bulk_max_items`-setting cap (removed entirely, along with the now-pointless setting) with `limitFor('bulk_batch_size', $currentUserId)`, where `$currentUserId` comes from the new `resolveUserIdFromAuth($auth)` helper (maps the router's session/CSRF user or an API key's owning user to a userID; anonymous stays `null`). Exceeding the limit still returns `413` (unchanged HTTP semantics - this is a request-size-style limit, not a boolean feature) but now also includes an `upgrade_url` + `plan_limit` field in the JSON body, via a new additive 4th parameter on `errorResponse()` (`fn_response.php`) that merges extra top-level fields into the standard error payload without touching any existing call site's behaviour.

#### Router `requiredFeature` route flag (scaffolded, unused this stage)

`public_html/api/v1/index.php`'s route table gained a `'requiredFeature' => null` field on every route (alongside the existing `'auth'`/`'rateLimit'` flags), plus a fully-wired "Feature Gate" block in the dispatch pipeline that calls `requireFeatureOr402()` whenever a route sets this to a non-null `featuresJSON` key. No route uses it yet (this stage's one live gate, `bulk_batch_size`, is a numeric LIMIT, not a boolean feature, so it is enforced inside the handler instead). Adding a future gated route (e.g. a webhooks CRUD endpoint requiring `'requiredFeature' => 'webhooks'`) is then a one-line change to that route's definition - the router logic needs no further edits.

#### Deferred: PayPal Subscriptions webhook (owner-gated, next E4 stage)

**Not built this stage - `tblPayments` is schema-only.** The next E4 stage implements:

- **Endpoint:** `public_html/api/v1/webhooks/paypal/index.php` - a new PUBLIC route (no `X-API-Key`/CSRF - PayPal calls it directly), so it needs its OWN authentication: PayPal transmission-signature verification (the `PAYPAL-TRANSMISSION-SIG`/`PAYPAL-TRANSMISSION-ID`/`PAYPAL-CERT-URL`/`PAYPAL-AUTH-ALGO` headers, verified server-side against PayPal's public certificate - never trust an unverified webhook body).
- **Idempotency:** every processed webhook event INSERTs one `tblPayments` row keyed by `providerTxnRef` (UNIQUE) - a re-delivered event (PayPal retries until it gets a 2xx) hits the unique constraint and is treated as a no-op, never double-processed.
- **State transitions:** successful payment events flip the matching `tblSubscriptions.status` (`active` on a successful renewal, `past_due` on a failed one, `cancelled` on a cancellation event, with `currentPeriodEnd` advanced on each successful cycle) and call `onSubscriptionPlanChanged()` (already implemented THIS stage in `fn_features.php`, just not called by anything yet) to re-sync the user's `tblAPIKeys` rate limits.
- **Owner gate:** needs a PayPal BUSINESS account + API credentials (client ID/secret, webhook ID) before any of this can go live - `#25`/`#26`, gates G-002/G-003 in `.claude/HANDOFF.md`. All credentials would be stored via `tblSettings` with `isSensitive = 1` (AES-256-GCM, `fn_encryption.php`), never committed.
- **Also deferred (needs E3's admin stage):** the admin plan editor (a UI over `tblSubscriptionPlans` - SQL/phpMyAdmin is the interim editing path). The public plan-COMPARISON page shipped separately - see "Pricing page" below - but the in-account UPGRADE/checkout flow still needs this webhook.

#### Pricing page (#56, 2026-07-17)

`public_html/pricing/index.php` + `_functions/fn_pricing.php` - the public plan-comparison page `resolveUpgradeUrl()`'s default `billing_upgrade_url` setting already pointed at (`/pricing`) before this page existed. Deliberately a separate, page-scoped helper file (`fn_pricing.php` is `require_once`'d by the page only, NOT added to `bootstrap.php`'s always-loaded set) mirroring how `fn_openapi_render.php` is scoped to the developer reference page.

**Data-driven contract (same discipline as `fn_features.php`):** `fn_pricing.php` contains NO hardcoded plan-key literals anywhere - not even the two fallback keys `fn_features.php` itself is documented to reference by name - enforced by a static regression guard in `tests/test_pricing.php` that scans the file's own source for every seeded plan-key string and asserts none appear quoted, including inside comments. Every card, every feature/limit row, and every label is discovered generically from the decoded `featuresJSON`/`limitsJSON` of whatever rows `listPublicPlansForDisplay()` returns.

**Which plans appear on the grid:** a plan qualifies when `isActive = 1` AND `sortOrder > 0`. The seeded no-account gating tier (`sortOrder = 0`) is intentionally excluded - it exists purely as `fn_features.php`'s anonymous-visitor bookkeeping, not a tier a visitor "chooses" from a comparison grid. This is a **design decision made without an explicit owner sign-off** (flag for an owner opinion if that tier should ever be surfaced as its own "no account needed" card): the convention is `sortOrder` 0 = resolvable for gating but hidden from the pricing page, `sortOrder >= 1` = shown on the grid in that order - an owner who wants it surfaced later need only give it a positive `sortOrder`, no code change.

**Owner price-edit runbook:** changing a price, renaming a plan, or moving a feature between tiers is the SAME one-row `UPDATE`/`INSERT` documented in "How to add or modify a premium tier" above - the pricing page re-reads `tblSubscriptionPlans` on every request, so there is no cache to bust and no deploy needed. Example - change the Pro plan's monthly price:

```sql
UPDATE `tblSubscriptionPlans`
   SET `priceMonthly` = 6.99
 WHERE `planKey` = 'pro';
```

**Fail-safe branch:** `listPublicPlansForDisplay()` returns `[]` (not a warning/exception) when `dbQuery()` is unavailable or the query throws, mirroring `fn_features.php::planByKey()`'s own availability check. The page detects an empty plan list and renders an accessible "Pricing is temporarily unavailable" panel instead of the card grid - still a valid `200` response, zero PHP warnings. Verified live via `php -S` against a deliberately-unreachable database host (a temporary, gitignored `_auth_keys/auth_creds.php` pointing at `127.0.0.1:1` so `getDB()` throws its documented `RuntimeException` rather than bootstrap.php's separate "credentials file entirely missing" 503 hard-fail): `HTTP 200`, the fail-safe panel rendered, zero PHP warnings/notices/fatals in the output, no `<table>` tag.

**No checkout flow.** Since task 7n Phase 2: a "Contact us" plan links to its contact address; a free plan (nothing to pay and no price of its own) links to `/register/`; any other plan shows a disabled "Coming soon" control - checkout is owner-gated behind the deferred PayPal webhook above, so this page never invents one.

### Plans and prices runbook (task 7n Phase 2, 2026-11-26, #31)

This replaces editing plan rows by hand in SQL (above), which is now a last resort.

**After deploying this code, apply database upgrade `0004_plans_prices_currencies`** (`/admin/upgrades/`, or `php _includes/cli/migrate.php --apply`). Until then the pricing page shows the old single-price columns (no Enterprise card) and the plan screens and preview say an upgrade is needed.

| Task | Where |
| --- | --- |
| Change a price | `/admin/plans/` → Prices. If somebody has bought it, press Retire and add the new one. |
| Add a plan | `/admin/plans/new/` (it starts off sale: add prices, then put it on sale). A plan on sale with no price on sale shows "Price coming soon" and no sign-up button (decision 0021); only the visitors' plan and the free plan new accounts get can read "Free". |
| Take a plan off sale | Its Details page. People already on it keep it. |
| Change a plan people pay for | "Make a new version". |
| Offered and main currency, price promise, show or hide prices | `/admin/settings/`, "Prices, VAT & refunds". Any current ISO 4217 currency can be offered (`moneyCurrencyInfo()` in `fn_money.php` holds all 155, from ISO 4217 List One of 2026-09-17), including the seven with three decimal places (KWD, BHD, OMR, JOD, IQD, LYD, TND): since upgrade 0006 (decision 0042, #176) every money column is `DECIMAL(15,3)`, so their prices are saved exactly (`moneyStoredDecimalPlaces()` is 3; before, the columns were `DECIMAL(10,2)` and those seven were refused). The largest price that can be typed is 999,999,999,999 of the currency's smallest unit (`moneyMaxTypedMinor()`: 9,999,999,999.99 in pounds, 999,999,999.999 in dinars, 999,999,999,999 yen), chosen to suit currencies with very small units such as IDR or VND while staying inside the columns' 12 whole-number digits and far inside PHP's 64-bit integers (the largest sum worked out, a percentage discount, is about 10^16). The database gives amounts back with three decimals ("6.990"); every reader goes through `moneyStoredDecimalToMinor()`, the pricing page through `pricingFormatPrice()`, and the account export writes each amount in its currency's own decimal places (`moneyStoredDecimalForOutput()`). Prices cannot be saved until 0006 is applied (the editors wait for every upgrade). Not changed: `pricingApplyDiscount()` in `fn_pricing.php`, an older display-only helper that works in floats and rounds to two decimals; no page uses it, only its tests. Currencies other than pounds, dollars, euros and yen are shown with their code ("CAD 12.50"). |
| See $ and € before they are public | `/admin/pricing-preview/`. |

**Plans the site relies on** (the visitors' plan, the free plan, and any plan a setting names, such as the free-trial plan; `adminPlansProtectedReason()`) must stay on the pricing page with their own button. They cannot be taken off sale, deleted or replaced by a new version, and (review finding F3 and recheck finding 2) their details form refuses sale dates, "Contact us", a sales cap and display order 0 (the visitors' plan keeps its 0, because it never has a card). The rules are one function, `adminPlansProtectedPlanProblems()`, also used by the settings screen: the free-trial setting lists and accepts only paid ordinary plans on sale that pass it (`adminPlansTrialPlanChoices()`).

**The Free plan never has a price (decision 0041, #175, 2026-11-28).** The Free plan is the plan every new account is given (`CUERCODE_PLAN_KEY_FREE` in `fn_features.php`: a fact about the code, not a setting; no setting chooses it). Its card's "Create free account" button is how people sign up, and a price would replace that button, so no route can give it one: the price editor refuses every group for it on the locked row, whatever the request says (`adminPricesSaveGroup()`, with the plain reason from `adminPlansFreePlanPriceReason()`); its prices screen shows that reason instead of the price forms; a new version, which copies prices, cannot be made under its key; the copy into the older price columns only ever writes zero to it (`adminMirrorFreePlanDecision()`, which also puts back to zero any figure older data left there, for example after a change of main currency); the free-trial setting never offers it; and the starting data (`seed_data.sql` and every upgrade) gives it none, checked by `tests/test_admin_plans.php`. If older data still holds a price row or figure on it, the public pricing page ignores it (`listPublicPlansForDisplay()`), so the button always stays; the rows can be retired or deleted on its prices screen. Proved on MySQL 8.0.36, 8.4 and MariaDB 10.6 by scenario N of `tests/integration/admin_plans_real_mysql.php`. One case is unchanged: if the price list cannot be read at all, every card, the Free one too, says "Price unavailable" (Codex finding 3.5).

**What the public page shows while charging is off:** plans that are on sale, ordinary, inside their sale dates and with a display order above 0. Since finding F6 of the Phase 2 review (2026-11-27) the figures are worked out **from the price list every time the page loads** (`pricingApplyPriceList()` in `fn_pricing.php`): for each group (monthly, yearly) that has price rows, the price on sale at that moment in the main currency (or, if the plan has no monthly price in the main currency, in its own older currency), so "on sale from" and "on sale until" dates are followed without anyone saving again. A group with no price rows at all falls back to the older `priceMonthly` / `priceYearly` columns (a plan priced the old way); the admin preview does the same for the currency the plan is priced in (Codex finding 3.4). The card and the preview use this one rule whatever `billing_price_points_enabled` says: the price points that switch attaches never change the figures (Codex finding 3.3). If the price list cannot be read, the failure is logged and every card says "Price unavailable" - never an old copied figure and never "Free" (Codex finding 3.5). Every price save still copies the current prices into those columns (`adminMirrorLegacyPlanPrices()`, used by older code such as the free-trial plan list), and deleting a group's last price clears its column. After upgrade 0004, change prices in the editor, not by editing those columns in SQL. Each paid card states its plan's own price promise (`pricingPromiseText()`, decision 0020): the plan's `pricePromiseMode` / `pricePromiseMonths`, or the site-wide `billing_price_promise_default_*` settings when the plan sets none; an unknown value promises nothing. The note above the cards says "Each plan says how long you keep the price" only when every priced card states a promise, "Where a plan promises ..." when only some do, and nothing about promises when none does (for example before upgrade 0004; `pricingPromiseNote()`, recheck finding 4). A "Contact us" plan shows "From <monthly>/month" and links to its contact address, or to the `site_email` setting. Cards are drawn by `_includes/pricing_grid.php`, shared with the preview.

**No commercial values in code:** `tests/test_commercial_literals.php` fails on a starting paid-plan key or starting price in any PHP file outside `_libraries/` and the migrations (one named exception: the installer's list of starting rows). Since finding F4 of the Phase 2 review it also reads page text outside PHP tags and prices inside longer strings ("Pro is £6.99 a month", "From £99/month"), and whole numbers equal to a starting price in pence (`moneyFormat(699, 'GBP')`). It is a text check of the ways found so far, not a proof.

### Flexible pricing (#70, 2026-07-22) - BUILT BUT DISABLED

Implements the additive schema/helper delta specified in `Pricing_Strategy.md` §5 on top of the tier-gating engine above, proving five pricing STRUCTURES are representable **by data alone** - zero code change to add a real instance of any of them. Everything is **inert by default**, mirroring this codebase's existing `email_enabled`/`sso_enabled` kill-switch pattern exactly.

**Kill-switches (`tblSettings`, `billing` group - all seeded `0`):**

| Setting | Gates |
| --- | --- |
| `billing_price_points_enabled` | `pricePointsForPlan()`, and whether `fn_pricing.php` attaches each plan's price points to its card data. Since task 7n Phase 2 it no longer changes the figures shown: the pricing page reads the price list by price group either way (Codex finding 3.3) |
| `billing_discounts_enabled` | `resolveDiscountForCheckout()` - `0` = never resolves a discount, regardless of what rows exist in `tblDiscounts` |
| `billing_payg_enabled` | `creditBalanceFor()`/`consumeCreditsOr402()` - `0` = balance always reads `0`, consumption always denies |

Flip a switch to `1` (plus populate the matching new table) to bring a structure live - **no deploy needed**, the same "config, not code" discipline the tier engine already established.

**New tables (`install.sql`, Tables 22-26):**

- **`tblPlanPricePoints`** - kills the "exactly two fixed price columns, one currency" limitation. `priceKey` unique PER PLAN (not globally); `billingInterval` ENUM `monthly`/`yearly`/`lifetime`/`one_off`/`metered`; `grantsJSON` names what a one-off purchase grants (PAYG packs); `validFrom`/`validUntil` for launch-offer windows. Since task 7n Phase 2 the pricing page shows the row on sale now in each price group (`priceGroupKey` monthly / yearly), and the legacy columns only for a group with no rows (see "Plans and prices runbook").
- **`tblDiscounts` + `tblDiscountRedemptions`** - `code` NULL = automatic/sitewide (no voucher entry needed); `discountType` `percent`/`fixed`; `durationType` `once`/`repeating`/`forever` covers one-off through lifetime discounts with the SAME shape; redemptions are one-per-user-per-discount via a UNIQUE key.
- **`tblOneOffPurchases`** - a sibling to `tblPayments` for lifetime-deal/PAYG-pack purchases NOT tied to a recurring subscription - kept as its own table specifically so `tblPayments`' `NOT NULL subscriptionID` + `ON DELETE RESTRICT` audit posture never had to weaken.
- **`tblCreditLedger`** - append-only PAYG credit ledger; balance = `SUM(delta)` per (subject, meterKey), never stored directly.
- **Additive columns** - `tblSubscriptions.pricePointID`/`discountID` (snapshot which offer was bought) and `tblPayments.pricePointID`, both added via `ALTER TABLE` blocks placed AFTER all five new tables so the original two `CREATE TABLE` blocks stay byte-for-byte the schema already shipped/tested.

**Helpers (`fn_features.php`) - all fail-closed, all no-op when the table is empty or the kill-switch is off:**

- `pricePointsForPlan($planID)` - request-cached like `planByKey()`.
- `resolveDiscountForCheckout($code, $planID, $priceKey, $userID)` - two static queries (code-supplied vs. automatic lookup, never one dynamic SQL fragment), scope/redemption-cap/one-per-user checks, all fail closed on any error.
- `creditBalanceFor($subjectType, $subjectId, $meterKey)` / `creditSpentThisMonth(...)` - `$subjectType` is `'user'`/`'org'`, mirroring the XOR convention `tblSubscriptions` already established.
- `consumeCreditsOr402($meterKey, $qty, $subjectType, $subjectId, ...)` - advisory-lock-wrapped EXACTLY like SECURITY.md F-023's `acquireSaveLimitLock()`/`releaseSaveLimitLock()` TOCTOU fix (new `acquireCreditLock()`/`releaseCreditLock()`, `CUERCODE_CREDIT_LOCK_NAME_PREFIX` + an `md5()`-hashed lock name so the lock name stays short regardless of `meterKey` length). Enforces `credit_spend_cap_monthly` via the EXISTING, unmodified `limitFor()` (a plan that has never seeded that key resolves to `0` - "PAYG not permitted on this plan at all", distinct from "cap reached this month"). The pure decision core, `evaluateCreditSpend($qty, $currentBalance, $spendCapMonthly, $spentThisMonth)`, has NO I/O at all - unit-tested in complete isolation.
- **Error codes**: `consumeCreditsOr402()`'s 8 denial codes are all fully-literal `'errorCode' => 'X'` shapes inside a `match()` block, deliberately NEVER built via string concatenation - the #58 error-catalogue drift guard (`tests/test_error_catalogue.php`) statically scans for exactly that literal shape, and a concatenated value would either confuse the scanner or hide a real code from the documented catalogue. `openapi.json`'s `x-error-codes` grew 83 → 91 entries accordingly.
- `resolveCreditLimitForSubject()` deliberately does NOT add an org parameter to the public `limitFor()` - it is a pure pass-through to `limitFor()` for a `'user'` subject, and only duplicates `limitFor()`'s own two-line fail-closed lookup (against `effectivePlanForGating(null, $orgID)`) for the `'org'` case that function does not support. `limitFor()`/`featureEnabled()`/`effectivePlanForGating()`/`planByKey()` themselves are UNCHANGED - proven by every pre-existing `test_features.php` assertion (Sections 1-8) still passing byte-for-byte.

**Pricing display (`fn_pricing.php`):** `listPublicPlansForDisplay()` gained ONE additive, fully-static query (no dynamic `IN (...)` list - the pricing page only ever shows a handful of plans, so fetching every active price point across every plan in one round trip and bucketing by `planID` in PHP stays cheap) gated behind the SAME `billing_price_points_enabled` switch. `pricingDisplayRowsFromPlans()` gained a pure-transform branch (`pricingFindPricePointByInterval()`) that prefers a plan's `monthly`/`yearly` price point over the legacy columns when present, and exposes every price point (grants decoded) on a new `pricePoints` output key. `pricingApplyDiscount($amount, $discountType, $value)` (new, pure) does the percent/fixed discount arithmetic. **No behaviour change whatsoever when the switch is off or the table is empty** - every existing `test_pricing.php` assertion passes byte-for-byte unmodified.

**What deliberately does NOT change:** `featuresJSON`/`limitsJSON` semantics, `effectivePlanForGating()`'s past_due model, the 4 seeded plans, `/pricing`'s fail-safe rendering. `credit_balance_cap` (also mentioned in Pricing_Strategy.md §4) is resolvable via `resolveCreditLimitForSubject()` but not yet actively enforced anywhere - that is a GRANT-time concern (capping how large a purchased-credits balance may reach) belonging to the future credit-grant/purchase-webhook code, which this delta does not build; only the SPEND side (`consumeCreditsOr402()`) ships this stage.

**Verification caveat:** no local MySQL server was available in the implementing session (`apt-get install mariadb-server` failed - the sandboxed proxy could not fetch `libmysqlclient21`/`rsync`/`iproute2`), so `install.sql` was NOT loaded into a live scratch database this session. Verification relied on `php -l`, a JSON-validity check on `openapi.json`, and structural sanity checks (balanced parentheses/backticks, exact `CREATE TABLE`/`ALTER TABLE` counts). Load `install.sql`/`seed_data.sql` into a real MySQL/MariaDB instance before relying on this schema in production.

**⚠️ Re-run caveat (2026-09-23, #103) - FIXED (2026-11-23, task 7n Phase 1A, #113 item 5):** this note originally said the two `ALTER TABLE ... ADD COLUMN` blocks were not safe to run a second time, and that there was no upgrade/migration script for an older database. Both of those are now fixed: the two `ALTER TABLE` blocks were moved out of `install.sql` entirely into numbered migration `0001_subscription_price_snapshot_columns.php`, `install.sql` itself is now safe to run as many times as you like (every table is `CREATE TABLE IF NOT EXISTS`, there are no more `ALTER TABLE` statements in it at all), and there IS now an upgrade tool for a database that was installed before this (or any later) delta shipped. See "🧱 Changing the database from now on" below for the full runbook - do **not** apply the two columns "by hand" any more; run the upgrade tool instead.

### Dynamic Redirect + Dual-Function QR: Stage S0/S1 (#27/#71/#33, 2026-07-22) - BUILT BUT DARK/INERT

Implements Stages **S0** (schema + pure core) and **S1** (owner-facing destination API) ONLY of the dynamic-redirect / dual-function QR design (`.dev-team/dynamic_dualfn_design.md`, copied into the repo this session, read fully before implementing). **Nothing is live** - no public `public_html/r/` redirect route exists anywhere in this codebase, the `dynamic_url` QR type seeds `isActive=0`, and the `dynamic_qr_enabled` kill-switch seeds `'0'`. Stage S2 (the live `/r/{uuid}` route) and Stage S4 (dual-function QR, `GET /api/v1/resolve/{uuid}`) are fully designed and BUILT-READY but explicitly NOT started - gated on the G-007 owner sign-off (`LAUNCH_DECISIONS.md` §H).

**New tables (`install.sql`, Tables 27-29 - pure additive, zero `ALTER TABLE`):**

- **`tblQRRedirects`** - one row per dynamic redirect RESOURCE. `redirectUUID` is a DELIBERATELY DIFFERENT identifier namespace from `tblQRCodes.qrUUID` (Table 5) - the latter names a rendered IMAGE (download URLs), the former names a redirect resource that survives image re-generation/reprints; several rendered images could in principle share one redirect resource across a reprint. `ownerUserID`/`ownerOrgID` XOR-owner, mirroring `tblSubscriptions`' own convention. `isDualFunction`/`appID`/`resolvePayloadJSON` are Stage-S4 (#71) fields shipped now so no later `ALTER` is ever needed for them - completely unread/unwritten by anything in S0/S1. `appID` intentionally has NO FK yet (`tblSanctionedApps` does not exist until Stage S4 - the FK is added additively via `ALTER TABLE` then, the same "ALTER after" pattern #70 established).
- **`tblQRScans`** - scan-analytics event log (E11, #33), written by the future `/r/` route's fire-and-forget accounting step. FK `NOT NULL` to `tblQRRedirects` - a miss (404/invalid-shape request) is deliberately NOT a row here (counted separately by a future per-IP miss-throttle), keeping this table exclusively "a real redirect resource was resolved" events.
- **`tblResolveNonces`** - single-use dual-function-QR resolve nonces (#71, Stage S4). `nonceHash` hash-only at rest (mirrors `tblPasswordResets.tokenHash`'s established convention), a `usedAt` burn marker for single-use semantics. `appID` has no FK yet, same reason as `tblQRRedirects.appID` above.

**`validateRedirectDestination()` (`_functions/fn_redirects.php`, new)** - the single security-critical function this whole redirect layer rests on: a PURE, DB-independent, fully unit-tested allowlist validator (never a denylist). Ordered checks: length/control-char guard → scheme allowlist (`https` only by default; `http` gated behind an explicit `$opts['allow_http']`, never read from `tblSettings` directly - stays pure) → userinfo rejection → IP-literal loopback/private/link-local/reserved rejection (exact CIDR arithmetic via `cuercodeIpInCidr()`, `inet_pton()`-based - deliberately NOT relying solely on PHP's `FILTER_FLAG_NO_PRIV_RANGE`/`FILTER_FLAG_NO_RES_RANGE`, which miss some IPv6 cases) → IDN→Punycode normalisation (fail-closed without `ext-intl`) → self-referential-`/r/`-loop rejection (`cuercode.net`/`cuercode.me`/`qrmy.link` + `www.` variants).

- **⚠️ Real bug caught + fixed during this session's own testing**: PHP's `parse_url()` preserves the square brackets around a bracketed IPv6 host VERBATIM - `parse_url("https://[::1]/")['host']` is the literal string `"[::1]"`, NOT `"::1"`. A naive `filter_var($host, FILTER_VALIDATE_IP)` on that bracketed string returns `false` (brackets are not valid IP-address characters), so without stripping the brackets FIRST, every single bracketed-IPv6 private/loopback/link-local literal would silently fall through to the "hostname" branch and NEVER be checked against the disallowed-IP-ranges list at all - a real SSRF-defence bypass, caught only because the accept/reject test matrix explicitly exercised `https://[::1]/`, `https://[fe80::1]/`, etc. and one failed. Fixed by detecting a `[...]`-wrapped host, stripping the brackets for the IP-literal test + disallow-range check, and re-attaching them for the final reconstructed/normalized URL (bare IPv6 without brackets is not valid URL syntax). Left documented inline in `fn_redirects.php` as a permanent warning for any future URL-parsing code in this codebase.
- **Why validate at all, given nothing fetches a destination server-side yet**: (a) a `/r/` link is itself a laundering primitive for intranet-pivot phishing even with zero server-side fetch (the destination is what the VICTIM's browser follows); (b) the future §2.3 reputation-check/link-preview seam WILL fetch destinations server-side, and validating now means SSRF is structurally impossible then rather than "remember to add it" - see the design doc §1.4-d for the full rationale.

**`buildPayload_dynamic_url()` (`fn_qr_payloads.php`)** - encodes `{base}/r/{redirect_uuid}`. `base` is read from a NEW `tblSettings` key `dynamic_redirect_base_url` via `getConfig()` (seeded `https://QRmy.Link` - the TERTIARY domain, not the primary `cuercode.net` - per owner-decision O-11: a shorter printed URL AND, decisively, it partitions redirect-abuse reputation away from the primary product domain, so a future Safe-Browsing blocklist event on the redirect domain never takes the main site down with it). Zero hard-coded domain - fully admin-editable, no deploy needed to change it (until real codes are printed, at which point it becomes hard to change - flagged explicitly in `LAUNCH_DECISIONS.md`). The `redirect_uuid` is minted by the (future) creation handler, never user-typed - this builder strict-rejects a malformed one, mirroring `buildPayload_gs1_product()`'s GTIN-check posture (an allowlist regex, never a best-effort guess).

**Owner destination API (`_functions/fn_api_redirects.php`, new)** - `GET`/`PATCH /api/v1/qrcodes/{uuid}/destination`, riding the EXISTING `qrcodes:read`/`qrcodes:write` scopes (no new scope minted - the 7-entry `CUERCODE_API_KEY_SCOPE_ALLOWLIST` is unchanged). Own-scoped with the IDENTICAL 404-not-403 IDOR convention `fn_api_qrcodes.php` established for saved codes - `redirectIsWritableBy()` (`fn_redirects.php`) is the single ownership predicate both handlers call, mirroring `qrCodeIsWritableBy()`'s contract exactly. PATCH re-runs `validateRedirectDestination()` on every write (a destination accepted at create time is never assumed valid forever) and writes a `tblActivityLog` audit row (`activityType='redirect_destination_changed'`, old+new values) on every change. A row suspended for abuse (`disabledReason='abuse'`) rejects the WHOLE PATCH with `409 REDIRECT_SUSPENDED`, even from the true owner - only a (not-yet-built) admin re-enable path can lift it, so an owner can never edit around a takedown.

- **`createDynamicRedirectForOwner()`** - the create-dynamic-with-quota helper: `featureEnabled('dynamic_qr')` gate → `validateRedirectDestination()` → an F-023-style per-user MySQL `GET_LOCK()` advisory lock (`CUERCODE_DYNAMIC_LOCK_NAME_PREFIX`, a DIFFERENT lock-name prefix from the saved-codes lock so the two critical sections never contend) serialising the `dynamic_codes` plan-limit count-check + `INSERT` - the EXACT TOCTOU pattern SECURITY.md F-023 closed for saved codes applies identically here (N concurrent creates from the same user must not all pass the count check before any create lands). **Deliberately left UNROUTED this stage** - no route in `public_html/api/v1/index.php` calls it, and it is NOT wired into `handleGenerate()` either, even though the `dynamic_url` type row already exists (`isActive=0` keeps it invisible to `GET /api/v1/types`, but a direct `POST /generate {"type":"dynamic_url",...}` call would not have been rejected by `isActive` alone - wiring the helper in would have made real `tblQRRedirects` rows creatable via a today-reachable endpoint, which conflicts with "nothing may go live" this stage). Fully built, fully tested, ready for Stage S2 to call.

**Tier gating (`seed_data.sql`)** - `dynamic_qr`/`dual_function_qr` featuresJSON keys added to all 4 plans (fail-closed - an absent key already resolves `false` via `featureEnabled()`'s existing default): `dynamic_qr` true for free/pro/business (anonymous stays false, doubly excluded alongside its PRE-EXISTING `dynamic_codes: 0` limit - that limit key already existed from the original Epic E4 tier design and needed no change); `dual_function_qr` true for `business` ONLY (Pricing_Strategy.md §3.4/§3.5 - no `enterprise` plan is seeded yet, so this is currently a single-tier flag). New `redirects` `tblSettings` group (3 settings, all inert): `dynamic_qr_enabled` (master kill-switch, `'0'`), `dynamic_redirect_base_url` (`'https://QRmy.Link'`), `redirect_allow_http` (`'0'`, https-only default - `validateRedirectDestination()` itself never reads this; a future caller must wire it through via `$opts['allow_http']`, keeping the validator pure).

**OpenAPI/error-catalogue** - 2 new paths (`/qrcodes/{uuid}/destination` GET+PATCH, 29→30), 2 new schemas, a new "Dynamic Redirects" tag, 2 new error codes registered in `x-error-codes` (`INVALID_DESTINATION`, `REDIRECT_SUSPENDED`, 91→93) - `fn_api_redirects.php` was added to `tests/test_error_catalogue.php`'s 13-file scanned allowlist (now 14; the pure `fn_redirects.php` is deliberately NOT scanned - it never calls `errorResponse()` itself).

**Verification caveat:** identical to the #70 note above - no local MySQL server was available in the implementing session, so `install.sql`/`seed_data.sql` were NOT loaded into a live scratch database. Verification relied on `php -l`, a JSON-validity check on `openapi.json`, structural sanity checks (balanced parens/backticks, exact `CREATE TABLE`/`ALTER TABLE` counts, verified via a dedicated new test file rather than ad hoc), and a hand-run accept/reject matrix against `validateRedirectDestination()` directly via `php -r` (which is what surfaced the bracketed-IPv6 bug above). Load `install.sql`/`seed_data.sql` into a real MySQL/MariaDB instance and re-verify the DB-touching halves (`fetchRedirectRowByUuid()`, the advisory lock, `createDynamicRedirectForOwner()`, the two HTTP handlers) before Stage S2 work begins.

### Self-Service API Keys & Scope Enforcement (Epic E7 stage 1, #54, 2026-07-10)

`_functions/fn_api_keys.php` is the FIRST code in this codebase that can actually CREATE a `tblAPIKeys` row - `validateAPIKey()` (`fn_api_auth.php`) has read-validated keys since Phase 1, but nothing ever minted one outside a direct `INSERT`. Read that new file's own docblock first (it documents the engine/handler split, the IDOR posture, and the "owner/design decision" below in full); this section records the OWNER-FACING rationale.

**Owner/design decision - API keys cannot manage API keys.** Every one of the four `/keys*` routes (create/list/rotate/revoke) requires the caller to be authenticated via CSRF/session (`apiKeyManagementAllowedFor($auth)`) - an X-API-Key-authenticated request gets `403 API_KEY_MANAGEMENT_FORBIDDEN` even if that key holds every scope in the allowlist. **Why:** the scope-validation logic (`validateApiKeyScopesInput()`) has no way to cap a NEWLY-requested key's scopes to the CALLING key's own scopes - without this restriction, a compromised low-scope key (e.g. only `generate`) could call `POST /keys` and mint itself a brand-new key with the FULL allowlist, silently escalating its own blast radius. Requiring an interactive session for all key-management actions (including read-only listing - a compromised key should not get reconnaissance over the account's other keys either) closes that path entirely at the cost of not supporting automated/machine-to-machine key provisioning for now. This is a deliberate, reversible launch-time choice, not a technical limitation - a future stage could relax it (e.g. gate self-key-creation behind a dedicated `keys:manage` scope with an explicit "only a key with this scope may create keys with a SUBSET of its own scopes" rule) if a real use case needs it.

**Scope taxonomy - `CUERCODE_API_KEY_SCOPE_ALLOWLIST` (fn_api_keys.php).** Seven scopes, one per meaningfully-distinct capability the API already exposes: `generate`, `preview`, `download`, `bulk`, `qrcodes:read`, `qrcodes:write`, `save`. Deliberately flat (no hierarchy/wildcards) and deliberately mirrors the EXISTING route surface 1:1 rather than inventing a coarser "read"/"write" split - a key scoped only to `download` genuinely cannot call `/generate`, which is the point. `qrcodes:read`/`qrcodes:write` is the one route (`/qrcodes/{uuid}`, shared across GET/PATCH/DELETE via one router table entry) that needed a PER-METHOD scope, not a single value - the router's `'requiredScope'` field now accepts either a plain string (applies to every method the route allows) or an array keyed by HTTP method; every pre-existing route defines it as `null` (unaffected, opt-in exactly like `'requiredFeature'` before it).

**Scope enforcement lives in the auth layer, not a separate middleware.** `validateAPIKey()` (`fn_api_auth.php`) now also `SELECT`s `permissions`/`expiresAt` and decodes the JSON scopes array into `$result['scopes']`; `authenticateAPIRequest()` carries that through to its own return array. The router's new "Scope Enforcement" block (between Authentication and the existing Feature Gate block) checks `$auth['method'] === 'api_key'` (session/CSRF requests are NEVER scope-limited - full user rights, matching the router's existing `'requiredFeature'` convention of gating only what a route opts into) and, if the matched route's `'requiredScope'` resolves non-null for the current HTTP method, calls the new `apiKeyRequestHasScope($auth, $scope)` helper (also in `fn_api_auth.php`, since it operates purely on the `$auth` array with no DB access). A missing scope returns `403 INSUFFICIENT_SCOPE` with a `required_scope` field naming exactly what to grant.

**`expiresAt` enforcement - a latent gap closed as a drive-by fix, not the headline change.** `tblAPIKeys.expiresAt` has existed since the original schema but was never checked by `validateAPIKey()` - any key with an expiry date set (by direct DB manipulation, since nothing could set one via the API before this stage either) would authenticate forever regardless. Since this stage is already touching `validateAPIKey()`'s `SELECT`/decode logic to add scopes, the one-line `expiresAt > NOW()` check was added alongside it (fail-closed: an expired key returns the same generic "invalid" result as a wrong/inactive key). Self-service `POST /keys` does NOT currently expose an expiry INPUT (creation always leaves `expiresAt` NULL, i.e. never expires) - that remains a future enhancement; this fix only ensures the COLUMN is honoured the moment anything (a future feature, an admin, a manual `UPDATE`) ever sets one.

**Soft revoke (`isActive = 0`), not hard delete - same rationale as the saved-codes stage.** Mirrors `tblQRCodes.deletedAt`/`tblUserSessions.revokedAt`: the row (and its `createdAt`/`requestCount`/name history) survives for the owner's own audit trail and any future admin review, and `validateAPIKey()` already refuses `isActive = 0` rows, so a revoked key stops authenticating immediately with zero additional code.

**Rotate and revoke both re-check `isActive = 1` in the SAME mutating statement as ownership**, mirroring `fn_api_account.php`'s `revokeUserSession()` convention exactly: `UPDATE ... WHERE apiKeyID = ? AND userID = ? AND isActive = 1`. This means rotating or re-revoking an ALREADY-revoked key (even the genuine owner's own) reports the same `404 NOT_FOUND` as a nonexistent/not-owned key - simpler and more consistent than inventing a distinct "already revoked" response, at the minor cost of a slightly less specific message to the owner in that one edge case.

**Per-plan `api_keys` cap uses a plain COUNT-then-INSERT, NOT an advisory lock (unlike `POST /save`'s F-023 fix).** `fn_api_qrcodes.php`'s `saved_codes` TOCTOU race (F-023) was closed with a per-user `GET_LOCK()` because that endpoint's realistic threat model includes automated/bulk callers hammering `/save` concurrently. Key creation has no equivalent realistic concurrency profile (a human clicking "Create key" in the dashboard, or a script provisioning ONE key at setup time) and - critically - even a successful race would only let the SAME user create a FEW extra keys past their own cap, a low-severity, same-account inconvenience rather than a cross-user boundary violation like F-023 was. Accepted as a documented, low-severity risk rather than adding lock complexity to a low-value target; revisit if a future integration pattern makes bulk key-creation-by-the-same-user a realistic scenario.

**Not built this stage:** an expiry-date INPUT on `POST /keys` (the column IS enforced - see above - just not settable via this stage's own UI/API); per-key IP allowlisting; a `keys:manage` scope for machine-to-machine key provisioning (see the "owner/design decision" above); org-owned keys (`tblAPIKeys.orgID` exists but nothing in this codebase populates it yet, unchanged from `resolveUserIdFromAuth()`'s pre-existing note). This stage ALSO closes the `FG-019`/README.md "self-service API-key management (needs E6)" note from Epic E3 stage 2b - it shipped as Epic E7 stage 1 instead, since the actual key-lifecycle work (not developer-portal docs) was the real dependency, not E6.

### SSO / OIDC Client (Epic E2, #55/#19/#20/#28, 2026-07-10)

`_functions/fn_oauth.php` is a generic, provider-agnostic OAuth2/OIDC authorization-code + PKCE client (Microsoft 365 + Google now; SIGNula present but structurally inert - see below). Read its own docblock first (it documents the full security posture); this section records the OWNER-FACING setup runbook and the design decisions.

**Inert by default, same convention as `fn_email.php`'s `email_enabled`.** A MASTER `sso_enabled` switch (tblSettings, group `sso`) AND a per-provider `sso_<provider>_enabled` switch both default to `0`, and every provider's `client_id`/`client_secret` seed EMPTY. `ssoProviderIsUsable($provider)` is the single gate every entry point (login/register button rendering, `beginAuth()`, `completeAuth()`) checks - it fails closed the instant ANY of these is unset, so this whole subsystem attempts ZERO outbound network calls on a fresh install.

**Owner setup to activate Microsoft 365:**

1. **Register an app** (Microsoft Entra ID / Azure AD → App registrations → New registration). Choose "Accounts in any organizational directory and personal Microsoft accounts" (multi-tenant) to match the seeded `common` discovery endpoint, or a single-tenant option if you intend to override `sso_microsoft_discovery_url` with your own tenant ID.
2. **Add a Web platform redirect URI**: exactly `https://cuercode.net/auth/callback/microsoft` (must match byte-for-byte - Entra ID rejects a mismatched `redirect_uri` outright).
3. **Add the `openid`, `email`, `profile` delegated Microsoft Graph permissions** (these are the OIDC standard scopes - no admin consent should be required for them).
4. **Create a client secret** (App registration → Certificates & secrets → New client secret) - copy the VALUE (not the secret ID) immediately, it is shown once.
5. **Set the settings** (never commit real values - all seed EMPTY): `sso_microsoft_client_id` (the app registration's Application (client) ID), `sso_microsoft_client_secret` (the secret VALUE from step 4). Enter them on `/admin/settings/` in the **Sign in with Microsoft or Google** section (the page also shows the exact callback address to register). No script is needed.
6. **Switch it on** on `/admin/settings/` (the **Sign in with Microsoft or Google** section): tick "Show Sign in with Microsoft" and the main switch "Main switch for signing in with Microsoft or Google" (if not already on for another provider), then save. No database edit is needed.

**Owner setup to activate Google:**

1. **Create OAuth credentials** (Google Cloud Console → APIs & Services → Credentials → Create Credentials → OAuth client ID → Web application).
2. **Add an Authorized redirect URI**: exactly `https://cuercode.net/auth/callback/google`.
3. **Configure the OAuth consent screen** with `openid`, `email`, `profile` scopes (Google's non-sensitive standard scopes - no verification review needed for these alone).
4. **Set the settings**: `sso_google_client_id`, `sso_google_client_secret`. Enter them on `/admin/settings/` (**Sign in with Microsoft or Google** section), the same way as Microsoft.
5. **Switch it on** on `/admin/settings/` (the same section): tick "Show Sign in with Google" (plus the main switch), then save.

**SIGNula - pending upstream (SIGNula issue #88).** `sso_signula_discovery_url` seeds EMPTY on purpose: SIGNula.id (as verified against its own repo - see PROJECT_ROADMAP.md Epic E2) is currently a credential-proxy REST API (opaque bearer tokens via `POST /api/v1/auth/login`) with **no `/authorize`, `/token`, `/userinfo`, discovery document, or JWKS** - it is not yet an OIDC identity provider. `ssoProviderIsUsable('signula')` fails closed on the empty discovery URL regardless of its own `sso_signula_enabled` flag, so no special-case code is needed to keep it inert - flipping the flag alone does nothing until an owner also fills in a real discovery URL, which cannot happen until SIGNula ships that surface upstream.

**Why the redirect_uri is per-provider, not query-param-based.** Each IdP's app registration allowlists an EXACT redirect URI string; `https://cuercode.net/auth/callback/{provider}` gives each provider its own distinct, registerable URL (via a `.htaccess` clean-URL rewrite to a single `auth/callback/index.php?provider={provider}` dispatcher) rather than one shared callback URL disambiguated by a query parameter that an IdP's allowlist could not distinguish from another provider's callback anyway.

**Account-linking is the core security decision - see `decideOAuthAccountLinkAction()`'s docblock in `fn_oauth.php` for the full table.** Summary: an identity ALREADY linked always logs in as that user; a BRAND NEW identity only auto-creates a local account when the IdP asserts `email_verified=true` AND no local account already claims that email; a verified email that COLLIDES with an existing (not-yet-linked) local account is REFUSED (never auto-linked - the account-takeover defence) and the visitor is told to sign in normally first and link the provider from account settings instead; an unverified email is refused outright, full stop. Linking an ADDITIONAL provider onto an already-authenticated session is a separate code path that does not re-check email verification at all, because the session itself already proves account ownership.

**Why the account-settings "Link" buttons are POST forms, not plain links (the "CSRF on the initiation" requirement).** The anonymous "Sign in with ..." buttons on login/register are ordinary `<a href>` links (a plain GET) - standard OAuth-client UX, and safe because there is no existing account session for a forged request to attack; the `state` parameter is the real defence for that flow. The account-settings "Link" buttons, in contrast, affect an ALREADY-authenticated account, so `public_html/auth/index.php` requires a CSRF-token-validated POST for any authenticated caller and renders a one-click confirmation page (containing that same POST form) if it instead receives a bare GET while authenticated.

**Not built this stage (deferred):** avatar sourcing from the IdP's own profile picture (`fn_auth.php`'s `resolveAvatarUrl()` still documents this as an unreachable Tier 2, by design - out of THIS stage's explicit scope, which is account-linking + session issuance, not profile enrichment); an admin "force logout of all SSO sessions" action; SIGNula (pending upstream, see above); organisation-level SSO enforcement (the `sso` feature flag already exists per-tier in `tblSubscriptionPlans.featuresJSON` from Epic E4, seeded `true` only for the `business` tier - that flag is reserved for a FUTURE "require SSO for this organisation's members" enforcement feature and is deliberately NOT used to gate whether an individual can use the Microsoft/Google sign-in buttons built here, which is a suite-wide convenience available regardless of plan).

---

## 🧱 Changing the database from now on (task 7n Phase 1A, 2026-11-23, #113 item 5, #70)

**In plain English:** `install.sql` and `seed_data.sql` are now a **frozen
starting point** - the exact set of tables and starting rows a brand-new
database gets. From now on, **every later change to the database - a new
table, a new column, a new index, a new starting setting - is a small
numbered file**, not an edit to `install.sql`. This is what finally makes
"upgrade an existing database" a real, repeatable, safe thing to do, instead
of a one-off manual job (closing #113 item 5 and the #70 "re-run caveat" above
for good).

### Why this changed

Before this task, `install.sql` was a single, linear script. Two `ALTER
TABLE` statements had been added to the end of it (for #70) to add columns to
tables that already existed earlier in the same file. That meant:

- `install.sql` could only ever be run **once**, against a **brand-new**
  database - running it a second time failed at the first `ALTER TABLE` with
  a "duplicate column" error, and everything after that point in the file
  (more tables!) was never created either.
- There was no tool at all for bringing an **older, already-installed**
  database up to date with a newer one - the only options were "apply the
  change by hand" or "throw the database away and start again", neither of
  which is acceptable once real customer data exists.

### How it works now

1. **`install.sql` is frozen.** It only ever contains `CREATE TABLE IF NOT
   EXISTS` blocks and `SET` lines - **never** another `ALTER TABLE` or a
   second `CREATE TABLE IF NOT EXISTS \`sometable\`` added later. It is safe
   to run against the same database as many times as you like; every table
   it defines is checked, never re-created or changed, once it exists.
2. **`seed_data.sql` is also frozen, but is NOT safe to re-run.** It is a flat
   list of plain `INSERT` statements for a brand-new database's starting
   rows. Running it twice fails (duplicate key) or, with `multi_query()`,
   could stop part-way through. **Run it once, on a new database only** - the
   web installer (`public_html/install/index.php`) now checks this for you:
   before it ever touches `seed_data.sql`, it asks
   `migrationDbSeedDataAlreadyPresent()` (`_functions/fn_migrations.php`)
   whether `tblQRCodeTypes`, `tblPredefinedLogos` or `tblSubscriptionPlans`
   already has rows, and skips the seed step with a plain-English message if
   so. **Fixed 2026-11-23 (review finding F1):** this check used to also look
   at `tblSettings` - but migration `0002` (and any later settings migration)
   also inserts rows into `tblSettings`, so running `migrate.php --apply` on
   a brand-new, empty database (before the web installer ever ran) made
   `tblSettings` non-empty, which then made the web installer wrongly believe
   `seed_data.sql` had already run - it would skip it **forever**, and the QR
   code types, predefined logos and subscription plans would never be
   loaded. The check now only ever looks at tables `seed_data.sql` fills
   (`migrationSeedProtectionTables()`). **Made precise 2026-11-26 (task 7n
   Phase 2, migration `0004`):** a migration MAY now write to those tables,
   but only in a way that cannot put a row into an EMPTY one - by copying
   a row already in the same table (`INSERT INTO t (...) SELECT ... FROM
   (SELECT ... FROM t WHERE ...) AS x ON DUPLICATE KEY UPDATE ...`; the inner
   query is needed because MySQL 8.0 and MariaDB 10.6 both reject the plain
   form as ambiguous) or by an `update_if_unchanged` step. **No aggregate
   function, `GROUP BY` or `HAVING` in such a step** (review finding F2,
   2026-11-27): `MAX()` or `COUNT()` with no `GROUP BY` returns one row even
   from an empty table, so it would fill it. The runner's validator refuses
   anything else (`migrationStepCouldFillEmptySeedTable()` - a careful text
   check of the shapes found so far, not a full SQL parser),
   and `tests/test_migrations.php` checks every real migration file against
   it. So `migrate.php --apply` on a brand-new database still leaves those
   tables empty. **The other half:** in that order the upgrades' starting-data
   steps found no plans to work on (for example `0004` copies Business into
   Enterprise), and they are already recorded as applied. So when the web
   installer loads `seed_data.sql` it also runs the `insert_if_missing` and
   `update_if_unchanged` steps of every migration already recorded, once more,
   which gives exactly the result of a normal install. Since finding F1 of the
   Phase 2 review (2026-11-27) both happen in ONE transaction, under the
   upgrade lock (`migrationDbRunSeedSql($db, $seedSql, $migrationsDir)`): if
   another upgrade is running nothing is loaded, and if a repeated step fails
   the starting data is rolled back too, so the reload the installer asks for
   loads both again (before, a failed repeat left the starting data committed,
   the reload skipped the repeat and the installer locked itself without the
   Enterprise plan). Data steps must therefore stay plain `INSERT`/`UPDATE`
   on InnoDB tables (checked before anything is written). Write every data
   step so that running it again is harmless - the rules below already
   require that.
3. **Every later change is a migration file**, one file per change, at
   `_includes/sql/migrations/NNNN_short_name.php` (four digits, then an
   underscore, then lower-case words - e.g.
   `0003_plan_price_points.php`). Each file `return`s an array:

   ```php
   <?php
   // _includes/sql/migrations/0003_short_name.php (+ full house file header)
   return [
       'key'         => '0003_short_name',                 // must match the file name
       'description' => 'One sentence saying what this does and why',
       'steps'       => [
           [
               'type'  => 'add_column',                     // see the step types below
               'table' => 'tblSomething',
               'name'  => 'newColumnName',
               'sql'   => 'ALTER TABLE `tblSomething` ADD COLUMN `newColumnName` INT NULL AFTER `existingColumn`',
           ],
           // ... one step per column / index / foreign key / starting row
       ],
   ];
   ```

4. **Step types** (anything else is refused - nothing runs):

   | Type | What it does | The SQL must... |
   | --- | --- | --- |
   | `create_table` | A brand-new table | start with `CREATE TABLE IF NOT EXISTS` |
   | `add_column` | One new column on an existing table | be a single `ALTER TABLE ... ADD COLUMN ...` (exactly one column) |
   | `add_index` | One new index/unique key | be a single `ALTER TABLE ... ADD INDEX`/`ADD UNIQUE KEY ...` |
   | `add_foreign_key` | One new foreign key | be a single `ALTER TABLE ... ADD CONSTRAINT ... FOREIGN KEY ...` |
   | `insert_if_missing` | One new starting row | start with `INSERT INTO ...` and end with `ON DUPLICATE KEY UPDATE` `` `x` = `x` `` (a no-op, so a row the owner already edited is never touched) |
   | `update_if_unchanged` | Changing a seeded value, but only if nobody has touched it since | start with `UPDATE ... SET ...` and have a `WHERE` that only matches rows still at their OLD seeded value |
   | `widen_decimal_column` | Making a money column hold MORE digits (decision 0042, upgrade 0006) | be a single `ALTER TABLE ... MODIFY COLUMN ... DECIMAL(p,s) NOT NULL [DEFAULT n] [COMMENT '...']` (or `NULL`, `DEFAULT NULL`), restating the column's default and description, and nothing else after them (third-round review, Info 2: no `INVISIBLE`, no computed-column words, no text default, no `AFTER`/`FIRST`). Skipped when the live column already has at least `s` decimal places and `p - s` whole digits; **refused (not run, the upgrade not recorded)** unless the live column is a DECIMAL with no more of either and the same NOT NULL - so it can only ever widen. Second Codex review: the step must also carry `expectComment` (the description the column has now), and it is refused too when the live column is UNSIGNED, has a default other than the one the step sets (the same number, or none), or has another description (compared byte for byte, as written or with each emoji as "?", which is how MySQL 8.0, 8.4 and MariaDB 10.6 report it) - because the MODIFY would quietly replace each of them |

   Every step is checked against the live database first ("does this column
   already exist?") and skipped if the work is already done - that is what
   makes every migration safe to run more than once. Words that undo
   something (`DROP`, `TRUNCATE`, `RENAME`, `MODIFY`, `CHANGE`, `DELETE FROM`)
   are refused outright: **migrations only ever add** (the one exception is
   `MODIFY` in a `widen_decimal_column` step, above, which only ever widens). If an existing column,
   row or table genuinely needs to change shape, write a NEW migration that
   adds the new shape alongside the old one, rather than editing history.

5. **Never edit a migration file once it has been applied anywhere** (even
   just on your own dev database) - the runner fingerprints every file
   (SHA-256) the moment it applies it, and reports an edited file as a
   warning ("changed after it was applied") without ever running it again.
   If you need to fix a mistake, write a new, higher-numbered migration.
   The one exception so far is upgrade 0004, corrected in place on
   27 November 2026 before any deploy (decision 0036 in `docs/decisions/`).
   **The web installer refuses a database like that** (recheck finding 1 of
   the 7n Phase 2 review): before it changes anything it asks
   `migrationDbChangedAppliedUpgrades()` whether any applied upgrade's file
   has changed since, and if so it stops, changes nothing, does not lock
   itself and says to start again with an empty database.
   **Rebuild any database that applied the 26 November 2026 version of
   0004** (a developer's own or a throwaway one; no live database exists).
   It keeps the draft price points and the old starting plan descriptions
   for ever, because the corrected 0004 never runs on it again, and the
   upgrade tool only warns. To rebuild: drop the database, create it again
   empty, then run the web installer (or `migrate.php --apply` followed by
   the installer).

6. **Running the upgrade tool** - the command line (`_includes/cli/migrate.php`,
   run with the command-line `php`, never from a URL - it lives outside
   `public_html/` and is also blocked by `_includes/.htaccess`):

   ```bash
   php _includes/cli/migrate.php --status     # list what is applied and what is waiting; does not change anything
   php _includes/cli/migrate.php --dry-run    # show exactly what --apply would do; changes nothing
   php _includes/cli/migrate.php --apply      # apply every waiting migration, in number order
   php _includes/cli/migrate.php --help       # usage
   ```

   The web installer (`public_html/install/index.php`) also calls this
   automatically, straight after loading `install.sql`/`seed_data.sql`, using
   `appliedBy = 'installer'` - so a fresh install always ends up fully
   up to date, and re-visiting the installer later (if its lock file is ever
   removed, e.g. to re-run after a later code update) safely tops up an
   existing database too.

   **Exit codes:** `0` up to date / applied / dry run finished | `1` a step
   (or the database) failed - fix the problem and run `--apply` again, every
   step is safe to repeat | `2` refused, **no upgrades were applied** (not run
   from the command line, another upgrade already running, the database is
   older than the supported starting point, a broken migration file, or a bad
   option) | `3` (`--status` only) there are migrations waiting.

   **Wording note (review finding F5):** a refusal says "no upgrades were
   applied", never "nothing was changed" - the starting tables (from
   `install.sql`) or the `tblSchemaMigrations` ledger table itself may
   already have been created in the same run, just before the refusal
   happened, so "nothing changed" was not always strictly true.

7. **If a step fails part-way through a migration:** the whole migration is
   NOT recorded as applied (even the steps that did succeed stay changed in
   the database - that is fine, because every step re-checks "is this already
   done?" on the next run). Fix the underlying problem, then run `--apply`
   again; it picks up exactly where it left off.

8. **If `--apply`/`--status` refuses with "this database does not match the
   supported starting point"** (exit code 2), it means the database predates
   `install.sql`'s current shape by more than migrations can bridge - one of
   `install.sql`'s own starting **columns** is missing (not just a later
   migration's column). The missing columns are listed by name; that database
   needs a genuine one-off catch-up before the normal migration tool can run
   against it again. (A missing **table**, by contrast, is recreated
   automatically from `install.sql`.)

   **⚠️ A re-created table is still EMPTY (review finding F1, fixed
   2026-11-23):** re-creating a missing table only gives it back its
   *structure* - never its *starting data*, which only ever comes from
   `seed_data.sql`, run once by the web installer. If `migrate.php --apply`
   ever creates a table this way, it prints "Starting data not loaded: ...
   run the web installer" straight away - this is exactly what happens the
   first time `--apply` is run against a brand-new, completely empty database
   (every one of `install.sql`'s tables counts as "missing" and gets
   created), which is why running `migrate.php --apply` on its own is never a
   substitute for running the web installer at least once.

9. **Two upgrade runs at the same time:** the tool takes a MySQL named lock
   before doing anything; a second run while one is already in progress is
   refused ("busy") rather than risking two runs changing the same table at
   once. **The lock name includes the database (fixed 2026-11-23, review
   finding F6):** named locks are server-wide, not per-database, so without
   this an upgrade running against one database on a shared MySQL server
   could needlessly block - or be confused with - an upgrade running against
   a completely unrelated database on that same server. See
   `migrationLockNameSqlExpression()` in `_functions/fn_migrations.php` for
   exactly how the per-database name is built (and kept under MySQL's
   64-character limit).

**Where to look:** `_functions/fn_migrations.php` (the engine - read its own
file header first, it explains the two-halves design: pure file/SQL-text
checks vs. the small set of database functions), `_includes/sql/migrations/`
(the migration files themselves, in order - `0001` moved the #70 snapshot
columns out of `install.sql`; `0002` added `tblAdminAuditLog` and the task 7n
Phase 1A admin settings), `tests/test_migrations.php` (the DB-independent
unit tests - every refused SQL word, every step type, the "what is waiting"
plan, exit codes, report text), `tests/integration/migrations_real_mysql.php`
(the real-database check - every acceptance bullet above, against a real
MySQL server; see `tests/README.md` for how to run it).

---

## 🛡️ Admin area and the first Global Admin (task 7n Phase 1B, 2026-11-24, #31)

**In plain English:** there is now a private admin area at `/admin/`. Only a
**Global Admin** can open it. Today it has three pages: an **overview** (what
is set up and what is not), **Confirm password** (unlocks editing) and
**Database upgrades** (applies waiting upgrades without needing the server
command line). The settings screen for the email, sign-in, bot-protection and
PayPal keys is the next phase (1C). Plan: `.claude/plans/7n-admin-commerce-plan.md` §6.

### First Global Admin

No web page can create the first admin: a "first visitor becomes admin" page
would let a stranger claim a fresh site before you do. So the first one is
made on the server.

**On a brand-new shared database: `first-admin` (#210, 2026-12-01).** The
shared database is set up once from alpha (decision 0082). Nobody can sign up
on a test site and the live copy is not uploaded yet, so `grant` (below) has
no account to work on. `php _includes/cli/admin_access.php first-admin
you@example.com`, run in any copy's folder that knows which copy it is,
makes a NEW account and makes it the first Global Admin:

- only while **no account holds the role** (any status: a waiting, suspended
  or deleted holder counts too), and never for an address that already has an
  account (`adminFirstAdminDecision()`); after that it always refuses;
- only in a real terminal: name (shown), the email address again, then the
  password hidden, twice, with the site's own rules
  (`adminCliAskNewPasswordHash()`, shared with `grant`); the address is
  marked as checked, so no email is needed;
- one run at a time: a database named lock (`cuercode_first_admin`, named for
  the database by `migrationLockNameSqlExpression()`), then in ONE transaction
  the count and the address are read again with `FOR UPDATE`, the account is
  inserted with the role, and an `admin.grant` audit row (by `cli:<user>`,
  tagged with the copy, "account_created", never the password, its hash or
  the address) is written (`adminCliCreateFirstAdmin()`). The lock matters
  where the database uses "read committed": there the locked read alone let
  four simultaneous runs make four admins (proved by removing the lock in a
  scratch copy).

Tests: `tests/test_first_admin.php` (no database) and
`tests/integration/first_admin_real_mysql.php` (the real command in a pretend
terminal on alpha, refusals, a forced failure, the lock, four runs at once
under both isolation levels, no secret in any log). The pretend-terminal
helper is shared with `admin_access_real_mysql.php` in
`tests/lib/pretend_terminal.php`.

**Locked out with no command line: the recovery file (#234, decision 0116,
2026-12-24).** All rules are in `_functions/fn_admin_recovery.php`; the page is
`public_html/admin-recovery/`; the owner's steps are `docs/INSTALL.md` 5c.
Points that are easy to undo by accident:

- the file is text, never run, and is looked for only in the live copy's own
  `_auth_keys/`; `.gitignore` and the upload's skip list both name it;
- its expiry must be within an hour of now AND of when it reached the server
  (the file's change time, which an upload cannot set), so a file made for a
  later date cannot lie there and wake up;
- wrong, cancelled and used files are remembered by their hash in
  `tblAdminAuditLog` (`entityType` `recovery_file`); if that cannot be read
  or written, the page does not work;
- each try holds a database named lock, so tries at the same moment are
  counted one by one and a file works once;
- the file is removed last, just before the commit; if it cannot be removed,
  everything is undone;
- the code is checked BEFORE the limit for one address, which is for wrong
  codes only: a right code must never wait because of what a stranger typed;
- a success signs the person in, because a broken human check would otherwise
  keep them out of the ordinary sign-in form.

**On a site that already has accounts: register, then `grant` (live copy only).**

1. Install as usual (`/install/`, which also applies the database upgrades),
   or on an existing site run `php _includes/cli/migrate.php --apply`.
2. Sign up normally at `/register/`. The account stays **pending**, because
   email sending is not set up yet, so no verification email can arrive.
3. Over SSH, from the site folder:

   ```sh
   php _includes/cli/admin_access.php grant you@example.com --activate
   ```

   It shows the account's email address, display name and **when it was
   registered**, then asks you to type the email address again (add `--yes`
   to skip that). `--activate` also marks the account active with a checked
   email address - allowed here because whoever can run commands on the
   server already controls the site.

   **A waiting (`pending`) account gets a NEW password (decision 0010).** A
   stranger could sign up with your email address before you do (the sign-up
   page gives the same reply either way), and their password would then open
   your admin account. So when `--activate` vouches for an email address
   nobody has proved, the tool shows the warning *"if you did not register
   this account at that time, stop"*, then asks you to type a new password
   twice. Your typing is hidden. The same password rules as sign-up apply,
   and you get three tries. In the **same transaction** as the role change, it then:
   - stores the new password; the old one stops working;
   - ends every signed-in session of that account;
   - switches off its API keys;
   - cancels any unused password-reset links;
   - ends any linked Microsoft/Google sign-ins, passkeys and the second
     sign-in step (#218).

   The change-log row says `password_reset: true` and how many of each
   were removed. It never holds the password. This needs a **real terminal**
   (an SSH session you are typing in). From a script, a pipe or a scheduled
   job it refuses before asking anything. There is deliberately no option to
   give the password any other way. An account that is already active, with a
   checked email address, is not reset.

   **`grant` without `--activate` is refused** for an account that is not yet
   active with a checked email address (exit 2, nothing changed). Otherwise it
   would hand the Global Admin role to an account whose password may be a
   stranger's, and the ordinary emailed verification link could then activate
   it without the new-password step. As a second lock, `verifyEmailToken()`
   also refuses to activate any account that already holds the Global Admin
   role, so that link can never be the way in.

   It refuses (exit 2, nothing changed) when no account or more than one has
   that email, when the account is suspended or deleted, when it has no
   password (a Global Admin must re-type a password before every change), and
   when the database has not been upgraded yet (it needs the admin change log
   table). The role change and its change-log row are written together in one
   transaction.
4. Sign in with the **new** password, open `/admin/` (or "Admin" in your
   account menu), and confirm your password to unlock editing.

Other commands: `list` (the Global Admins, email addresses partly hidden),
`revoke <email>` (refuses to remove the **last** working Global Admin) and
`--help`. Exit codes: **0** done or nothing to do, **1** a database problem
(nothing half-done; run it again), **2** refused (see the message). On
DreamHost the command-line PHP is probably `/usr/local/php84/bin/php` (not yet
checked on the live server).

**LAST RESORT ONLY - no SSH at all: phpMyAdmin** (DreamHost panel). Use the
command line above whenever you possibly can. This route **cannot set a safe
password**. It keeps the password the account was registered with, so it
has the weakness decision 0010 fixes: if a stranger registered your email
address first, their password becomes an admin password. It also does not
end earlier sign-ins. If you must use it:

1. Check the account is really yours **before** changing anything. Look at
   `createdAt` (UTC) and `displayName`. If you did not register it at that
   time, or the name is not yours, **stop**.

   ```sql
   SELECT `userID`, `email`, `displayName`, `createdAt`, `status` FROM `tblUsers` WHERE `email` = 'you@example.com';
   ```

2. Type the email address carefully; this changes whichever account has it:

   ```sql
   UPDATE `tblUsers` SET `roleID` = 1, `status` = 'active', `emailVerifiedAt` = COALESCE(`emailVerifiedAt`, UTC_TIMESTAMP()) WHERE `email` = 'you@example.com' AND `status` IN ('pending','active') AND `passwordHash` IS NOT NULL;
   ```

   It should say "1 row affected".
   Then **look for anything a stranger could have added** while the account
   was open to them, and remove it. Use the `userID` from step 1:

   ```sql
   -- API keys (anything you did not create yourself is the stranger's)
   SELECT `apiKeyID`, `apiKeyPrefix`, `isActive`, `createdAt` FROM `tblAPIKeys` WHERE `userID` = 123;
   UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `userID` = 123;

   -- Linked Google / Microsoft sign-ins
   SELECT `provider`, `linkedAt` FROM `tblUserOAuth` WHERE `userID` = 123;
   UPDATE `tblUserOAuth` SET `providerSubjectID` = CONCAT('ended:', `oauthID`, ':'), `tokensEncrypted` = NULL WHERE `userID` = 123;

   -- Passkeys, other sign-ins and unused password-reset links
   UPDATE `tblWebAuthnCredentials` SET `credentialID` = CONCAT('ended:', `webauthnID`, ':'), `publicKey` = '' WHERE `userID` = 123;
   UPDATE `tblUserSessions` SET `revokedAt` = UTC_TIMESTAMP() WHERE `userID` = 123 AND `revokedAt` IS NULL;
   UPDATE `tblPasswordResets` SET `usedAt` = UTC_TIMESTAMP() WHERE `userID` = 123 AND `usedAt` IS NULL;
   ```

   (Replace `123` with the real `userID`. These names were checked against
   `install.sql`; if one is rejected, `SHOW COLUMNS FROM` that table.)
3. **Straight after, sign in and set a fresh password.** Use "Change
   password" at `/account/`, which also ends every other sign-in. Or use the
   "Forgot password" email, once email sending works. If your own password
   does **not** sign you in, somebody else registered the account first.
   Remove the role at once, then use the command line as soon as you have
   SSH access:

   ```sql
   UPDATE `tblUsers` SET `roleID` = NULL WHERE `email` = 'you@example.com';
   ```

A Global Admin made this way has no "grant" row in the change log, so the
first time they open the admin area the site writes one `admin.first_seen`
row (actor "system"). The log is never silent about how someone became an
admin.

### How the admin area protects itself

- **Who gets in** - checked fresh from the database on every request, never
  remembered in the PHP session: `roleID = 1`, account `active`, email
  checked, and a valid signed-in session. `roleID = 2` ("Admin") gets no
  admin access yet. Removing someone's role takes effect on their next click.
- **Not signed in** → sent to the sign-in page, then back. That includes
  `pending` and `suspended` accounts, because `currentUser()` returns nothing
  for an account that is not `active`. **Signed in (active) but not a Global
  Admin** → the ordinary "page not found" page, with the same headers as any
  missing page, and at most one `admin_denied` activity-log row per browser
  session. The sign-in redirect means `/admin/` is not secret; the gate is the
  protection (decision 0009).
- **Every change needs your password again** if you have not typed it in the
  last 15 minutes of activity, and at most every 60 minutes (settings
  `admin_reauth_idle_minutes` 5-60 and `admin_reauth_max_minutes` 15-480).
  The unlock lives in the PHP session the cookie points at (and is tied to
  that sign-in's database session): a cookie stolen while editing is unlocked
  can make changes for up to the idle limit (15 min) and at most the absolute
  limit (60 min). Tying it to the database session only defeats signing in
  again, which starts locked. Five wrong passwords in one session
  sign you out, and wrong passwords also count toward the normal account
  lock-out. "Lock editing now" on the Confirm password page locks it at once.
- **Every change form** carries the CSRF token, is refused if the browser
  says it came from another website (the `Origin` header), and never changes
  anything from a plain link (GET).
- **Change log** (`tblAdminAuditLog`): who, when, what it was and what it
  became, written in the same transaction as the change. Secret values are
  never written - only "secret set / replaced / cleared". Nothing in the code
  edits or deletes these rows (the database cannot enforce that on shared
  hosting, where there is only one database user). Action names are a fixed
  list in `adminAuditActionNames()`.
- **Headers**: `public_html/admin/.htaccess` and the PHP code both send
  `Cache-Control: no-store`, `X-Frame-Options: DENY`, `X-Robots-Tag: noindex,
  nofollow` and a content policy with `frame-ancestors 'none'`. Each is sent
  ONCE: the site file uses plain `Header set` (kept separately by Apache and
  applied to successful answers only), so on a normal page "Header always
  set" alone sent the site value AND the admin value. The admin file now
  removes each one (`Header unset` and `Header always unset`) before
  `Header always set`, and switches `mod_expires` off so static files get no
  second `Cache-Control`. Checked on a real Apache 2.4.71 in Docker (200 and
  404 inside `/admin/`: one of each header; a page outside `/admin/` is
  unchanged). The earlier claim that "always set replaces the site value" was
  wrong. The admin
  content policy is the site policy with that one change; a test keeps the
  two in step. `/admin/` is deliberately not in `robots.txt`.
- **No API**: there is no `/api/v1/admin` route and none in `openapi.json`
  (a test checks); admin pages ignore API keys and use only the browser
  session.
- **A Global Admin cannot erase their own account** at `/account/` (or with
  `POST /api/v1/account/erase`): it is refused with `409
  GLOBAL_ADMIN_CANNOT_ERASE` and nothing changes. Remove the admin role first
  (another admin, or `revoke` on the command line); the last admin can never
  be removed.

### Database upgrades from the admin area

`/admin/upgrades/` lists waiting upgrades in plain English and applies them
with one button (after confirming your password and ticking "I have a recent
backup"). It is the same engine as `migrate.php` and works even before the
change log table exists (the gate only needs the user tables). It records
`admin:<userID>` in `tblSchemaMigrations` and a `schema.migrate` row in the
change log. Raw database errors are never shown on the page; the full detail
goes to the error log. **While any upgrade is waiting, every other admin page
must refuse to save** (`adminDatabaseReadyForChanges()`, used from Phase 1C),
so no change can ever happen without its change-log row.

### If you lose access

- Forgot the password: use "Forgot password" once email works; before that,
  ask another Global Admin, or reset it over SSH/phpMyAdmin the usual way.
- No working Global Admin at all: run `grant` again on the command line (or
  the phpMyAdmin line above).

**Where to look:** `_functions/fn_admin.php` (everything: the gate, the
password re-confirmation, the change log, the UK-time date helpers, the
command-line decisions - read its file header first),
`_includes/cli/admin_access.php`, `public_html/admin/`,
`_includes/admin_nav.php`, `public_html/assets/js/cuercode-admin.js` (comfort
only; every page works with JavaScript off). Tests: `tests/test_admin_access.php`
(no database) and `tests/integration/admin_access_real_mysql.php` (real
database; see `tests/README.md`).

---

## 🔐 Second sign-in step (2026-12-26, #218, decision 0139)

Plan: `.claude/plans/second-sign-in-step-plan.md`. Upgrade `0072`.

- **One gate:** every way of signing in calls `issueUserSession()`. When the
  account has the step on it signs nobody in, keeps a short-lived "waiting
  sign-in" and answers `CUERCODE_SECOND_STEP_WAITING`; the caller sends the
  browser to `secondStepNextPage()`. Only `authWriteUserSession()` writes a
  session, and only the gate and `secondStepConfirm...()` may call it.
- **Second lock:** `currentUser()` does not know a session that was made
  without the step while the account has it on.
- **Could not tell = refused.** `recordColumnReady('tblUsers', 'secondStepOnAt')`
  says true, false (upgrade not applied: works as before) or null (refuse).
- **Admins:** `requireGlobalAdminPage()` sends an admin without the step to
  `/account/second-step/` while `admin_second_step_required` is on. Every
  admin page must call it first (`tests/test_admin_access.php` checks).
- **Own code, no library:** `fn_totp.php` (tested with the RFC 6238 and 4648
  published values) and `fn_passkeys.php` (ES256 and RS256, no attestation;
  tested with answers recorded from Chrome's virtual device).
- **Secrets:** the app key is encrypted with the account's number bound in;
  recovery codes are stored as hashes that do not need `ENCRYPTION_KEY`.
- **Nothing is deleted:** removed methods and used codes stay, flagged and
  dated, with the secret emptied (decision 0120).
- **Older program copies do not know the step.** They share the database, so
  update every copy before applying `0072`.

---

## 🌐 Website address, waiting emails and other fresh-install dry-run fixes (2026-11-25, queue B9, #113)

A dry run of a fresh install on MySQL 8.0 and MariaDB 10.6 found these; each is fixed with tests.

- **`site_url` is now on `/admin/settings/`** (first section, "Website address"; registry kind `site_url`, validator `adminSettingsValidateSiteAddress()`). Emailed links (`buildAccountActionUrl()` in `fn_auth.php`) and the sign-in callback addresses (`ssoRedirectUri()` in `fn_oauth.php`, shown on the settings page) are built from it, and it was seeded as `https://cuercode.net` with no screen to change it. NOTE: alpha, beta and live all load the same `_includes/bootstrap.php` and one `_auth_keys/auth_creds.php`, so they share ONE database and ONE `site_url`; it must stay the live address unless a copy has its own database. It reuses the discovery-address checks (https only, a proper public name with at least two parts, no IP number, no `localhost`/`.local`/`.internal`/`nip.io` style names, no user name, port 443 only) and adds "nothing after the name": a path, `?` or `#` part is refused, one trailing `/` and `:443` are removed, and the name is lower-cased, so the stored value is always `https://name.example`. Saved and audited like every other setting (`setting.update`, old and new value). The section count is now nine. The readers still fall back to `https://cuercode.net` when the row is missing, and `INSTALL.md` step 6.4 tells the owner to set it before turning email on.
- **`admin_access.php grant --activate` cancels the account's waiting emails** (`adminCliCancelUnsentAccountEmails()` in `fn_admin.php`). Registering queues a verification email; activating at the command line made it pointless. In the grant's own transaction, rows for that address with template `verification` or `password_reset` that are `queued`, or `failed` with attempts left (the same rule as `skipExpiredEmailQueueRows()`), become `skipped` with their stored details cleared. A row being sent (`sending`), already sent, given up, of another template or for another address is untouched. The audit row gets a new `emails_cancelled` entry with the two counts only (`verification_emails_cancelled`, `password_reset_emails_cancelled`); the five-count `access_removed` entry (decision 0010) is unchanged. A forced failure rolls the cancel back with everything else (tested).
- **Verify page wording.** A used-up link now says "This link has already been used or has been replaced by a newer one. Please use the newest email we sent you, or ask for a new link." The token table keeps only `usedAt` for "used", "retired by a newer link (resend)" and "stopped after too many wrong passwords", so the three cannot be told apart without a schema change; the wording covers all of them. The error code `VERIFICATION_ALREADY_USED` is unchanged.
- **Cron runner help** now says exit 0 also covers "failed this time, will retry" (the summary line says "will retry"; `--quiet` prints nothing for it), and that it is the runner's printed output that has no addresses, while the activity log in the database keeps full recipient addresses (logging not changed).
- **API keys.** A key created with no scopes still works as before (no scope means no access is deliberate, fail-closed; the default was NOT widened), but the create message now carries a warning, and the account page and the developer guide say plainly that a key needs at least one scope, scopes cannot be edited, and the one-key free plan means revoke-then-create.

## 🔑 Entering secrets: the settings editor (task 7n Phase 1C, 2026-11-25, #31, #29)

`/admin/settings/` is how the owner enters the email, sign-in, bot-protection and PayPal details, the email clean-up periods, the VAT wording, the free-trial settings and the admin limits. Code: `_functions/fn_admin_settings.php` (the registry, validators, saving, the two test actions, the HTML builders) and `public_html/admin/settings/index.php`. Plan: `.claude/plans/7n-admin-commerce-plan.md` §6.6, §6.7, §7.2.

**How a secret box behaves.** It is always drawn EMPTY and never receives the saved value (the page code only ever learns "has a value" and the last-changed time; `adminSettingsStateFromRow()` drops the stored text for a secret row on load). An empty box means "keep what is saved". Typing replaces it. Ticking "Remove this secret" clears it (typing and ticking together is refused). The text is trimmed; control characters and line breaks inside it are refused; at most 2,048 characters. An error message never repeats what was typed, and the page is never drawn again with a typed secret in it. The tenant ID must be a GUID or a domain name; the app ID must be a GUID. JavaScript only adds a "Show what I typed" button (hidden without JavaScript).

**One save = one transaction.** Each section is one form. The changes of one section are saved together: every setting plus its audit row, or none. The audit action is `setting.update` for ordinary settings and `setting.secret_set` / `setting.secret_replace` / `setting.secret_clear` for secrets; a secret's audit row only says `{"secret":"set"}`, `replaced` or `cleared`. Unchanged boxes write nothing. After the commit the section's `afterSave` actions run: a change to any `graph_*` setting clears `graph_token_cache`; a change to a discovery address clears that provider's `sso_<provider>_discovery_cache` and `_jwks_cache` (and only that provider's).

**Every POST**: CSRF token, then the Origin header, then a fresh password confirmation, then validation, then the transaction, then a redirect with a one-time message. While upgrades are pending or `tblAdminAuditLog` is missing the page shows "Database upgrade needed" and refuses to save.

**What can never be changed here (even by a hand-made request):** `billing_price_points_enabled`, `billing_discounts_enabled`, `billing_payg_enabled` (shown "Off (locked)"; `dynamic_qr_enabled` moved to its own section in WP4c, #166, and can only be switched on after a passing connection test), every key ending `_cache`, `graph_token_cache`, `app_version`, `app_phase`, `api_version`, `encryption_algorithm`, any row with `isEditable = 0`, and any key that is not in the registry (`adminSettingsRegistry()`). A secret whose row is not flagged sensitive is refused (it must never be stored as plain text).

**Adding a setting to the screen:** add a seed row (a migration, `insert_if_missing`) AND an entry in `adminSettingsRegistry()` with the SAME group, type and sensitivity - `tests/test_admin_settings.php` compares the registry with `seed_data.sql` and migration 0002.

**The two test buttons.** "Check Microsoft connection" clears `graph_token_cache`, calls `getGraphAccessToken()` and says Connected or Could not connect (never the token, never Microsoft's error text; it works while email is off; audit `setting.test_graph`). "Send me a test email" sends a fixed message to the signed-in admin's own address only and needs `email_enabled = 1` (audit `setting.test_email`). Both take a stand-in function in the tests, so they are tested without Microsoft. Limits and audit order are in "Second independent review of the settings editor" below.

**Deviation from the plan (decision for the reviewer).** `trusted_proxy_ips` (decision 0014) has no seeded row and no "Security" section in plan §7.2, so it is in the **Admin security** section as "Trusted forwarding servers"; the screen creates the row on first save (group `security`, string). Each entry is checked with `clientIpParseRangeList()` and the saved list is tidied to `a, b, c`.

**VAT wording.** `pricingVatNote()` (`fn_pricing.php`) turns `billing_vat_mode` into "Prices include VAT" / "Prices exclude VAT" / nothing; `/pricing` shows it straight away.

**Tests.** `tests/test_admin_settings.php` (1,074 checks, no database) and `tests/integration/admin_settings_real_mysql.php` (213 checks; see `tests/README.md`). Not covered: a real browser, and any real Microsoft call.

### Second independent review of the settings editor (2026-11-25, #31)

- **Lost updates (plan §7.5).** Every section form carries a hidden `fp` (a SHA-256 of the section name plus, for each setting, its saved value or - for a secret - only "set / not set", plus a per-setting **change marker**: a hash of the stored value (for a secret, the ciphertext, which is new on every save) and `updatedAt`). `updatedAt` alone is second-precision, so it is not trusted by itself. `adminSettingsSaveSection($admin, $sectionId, $fingerprint, $changes)` opens the transaction, locks the section's rows with `SELECT ... FOR UPDATE` (ordered by key, so two saves lock in the same order), recomputes the fingerprint and, if it differs (or is missing), refuses with `stale = true` and writes nothing. The page then re-draws the form with what was typed (never a secret) and keeps the OLD fingerprint, so pressing Save again is refused again until the page is reloaded. A plain hash (not an HMAC) is deliberate: the admin is already signed in and re-confirmed; this guards against honest overlap. Rows that do not exist yet count as "missing", so the first save of a row the screen creates also changes the fingerprint. `adminSaveSetting()` now opens its own transaction BEFORE it reads the row and reads it `FOR UPDATE`, so "set" versus "replaced" is decided from the row as it really is.
- **Test limits and audit order.** Both test actions write an audit row FIRST (outcome `failed`, reason "Test started (the result is in the next entry)"; since the final review (N-2) its action is `setting.test_graph.started` / `setting.test_email.started`, and (N-1) the limit is counted AFTER it is written, including it - a press refused by the limit adds a `refused` row and counts); if that row cannot be written the action is not run (no email sent) and the answer says so. A second row records how it ended (reason "Test finished"); if only that one fails the answer says the result is not in the change log. The limits count the FIRST kind of row from the admin's own `tblAdminAuditLog` rows (so signing in again does not reset them): 10 connection checks and 5 test emails per 10 minutes (the test email also still keeps its session list; the stricter of the two applies). The age of a row is worked out by the database (`TIMESTAMPDIFF(SECOND, createdAt, NOW())`), so there is no time-zone sum in PHP. The detail of a failed email is in the activity log (type `email_failed`, written by `logEmailAttempt()`), and the messages now say so.
- **Discovery addresses** (`adminSettingsValidateHttpsAddress()`): https only; a website NAME with at least two labels whose last label starts with a letter (so `127.1`, `0x7f.1`, bare IPv4/IPv6 and `[::1]` are refused); no port except `:443`; no user name or password; no backslash; ASCII only (an international name must be written `xn--...`).
- **Other tidy-ups.** Every section has its own save-button words (`saveLabel`). A drop-down whose saved value is not in the list shows `Current value (not in list): ...` selected (so saving never silently changes it); an empty required choice leads with "Choose...". Required boxes say "(required)" and carry `aria-required`. Every settings form has `data-admin-dirty-check`; the "Remove this secret" tick has `data-admin-confirm-check` (asks "Remove this stored secret?"; with JavaScript off the tick simply works). Text boxes and secrets refuse control characters, invisible formatting characters and the Unicode line/paragraph separators (`[\p{Cc}\p{Cf}\x{2028}\x{2029}]`, `u` flag) and invalid UTF-8 (the multi-line forwarding box still allows ordinary line breaks and tabs). Whole numbers and decimals are canonical only: `01`, `000030` and `030` are refused with the same message (a stored older spelling is drawn the one allowed way). A sender address written with an IP number in brackets (`a@[127.0.0.1]`) is refused. `#[\SensitiveParameter]` is now also on `adminSettingsIsGuid`, `adminSettingsIsDomainName`, `adminSettingsProcessSection($post)`, `adminSettingsSaveSection($changes)`, `convertValueForStorage()` and `oauthExchangeCodeForTokens($clientSecret)`.
- **Emailed-link limits are editable** (Admin security section): `verification_resend_*` and `password_reset_request_*` (`_min_gap_seconds`, `_daily_cap`, `_ip_per_hour`). Their allowed range and default come from ONE place, `authLinkRequestLimitBounds()` in `fn_auth.php` (10-86400 / 1-50 / 1-1000; defaults 60 / 5 / 10), read by both the code that enforces them and the editor, so they cannot disagree. Rows are not seeded (`rowOptional`): with no row the code uses its default; the first save creates the row (group `security`, integer).
- **Registry completeness test** now reads EVERY migration (not only 0002), and checks that a `rowOptional` key's name appears nowhere in `seed_data.sql` or any migration.
- **Migration numbers:** a one-line note at the top of plan §5 says later migrations are numbered from 0004 (0003 is `0003_sessions_valid_from`).

---

## 📦 Fresh install: committed libraries, installer checks, credentials template (2026-11-25, #113, decisions 0011 and 0012)

- **Libraries are committed** in `web/CueRCode.net/_libraries/` (chillerlan/php-qrcode 5.0.5, php-settings-container 3.2.1, FPDF 1.86, tc-lib-barcode 2.12.0, tc-lib-color 2.13.1): runtime code and licence files only. `_libraries/PINNED_VERSIONS.json` holds each version and a fingerprint of every file; `php tools/check_vendored_libraries.php` checks them (CI runs it instead of cloning) and `--update` rewrites the fingerprints after a deliberate upgrade (the monthly watch #139 proposes upgrades: replace the folder, run `--update`, review the diff). Test: `tests/test_vendored_libraries.php`.
- **Installer checks** (`_functions/fn_install_checks.php`, tested by `tests/test_install_checks.php`): PHP extensions `mysqli, mbstring, gd, json, openssl, zip, bcmath, curl` each with a plain-words purpose; after connecting but BEFORE any SQL it refuses MySQL below 8.0.13 and MariaDB below 10.6 (handles the `5.5.5-` MariaDB prefix, refuses an unreadable version); `_uploads` and `_backups` must exist and be writable. MariaDB 10.6 itself has not been run against yet (B9).
- **Credentials template:** `_auth_keys/auth_creds.example.php.dist` (placeholders only, not ignored; `auth_creds.php` still is). Test: `tests/test_credentials_template.php`.
- **Fresh install order:** deploy; create `auth_creds.php` from the `.dist` template; open `install/` by renaming `install/.htaccess` to `.htaccess.off`; run the installer (all rows green); rename it back (do NOT delete `install/`, see below). Each later deploy re-uploads `install/` with its deny-all `.htaccess`, so confirm it is in place.
- **Installer lock (review fix M8):** the lock file is now `_auth_keys/.installed.lock` (outside `install/`, not in git - `.gitignore` lists it since review finding 9 - and never overwritten by a deploy, because the SFTP mirror only adds and updates files). The old `install/.installed.lock` still counts, so earlier installs stay locked. If `_auth_keys/` is not writable the installer falls back to the old place and says so; **if neither `_auth_keys/` nor `install/` can be written, it refuses to start** (review finding 9, `installLockFolderCheck()`), rather than installing and then being unable to switch itself off. **All copies of the site share ONE lock:** `public_html`, `public_html_dev_alpha` and `public_html_dev_beta` all sit in `web/CueRCode.net/` and use the same `_auth_keys/`, so installing any one of them locks the installer in all of them (to re-run it for another copy against another database, rename the lock aside first and put it back afterwards). Chosen over a database marker because a partly finished install (seed loaded, upgrades failed) has database rows too, and a database check would then wrongly refuse the legitimate retry. Deleting `install/` is advised against: a deploy brings it back, and on an old install it took the lock with it.
- **Installer server-side re-check (review fix M7):** the POST handler runs `installPreflightProblems()` (PHP version, the eight extensions, `_uploads` and `_backups` writable) and refuses with the same messages the page shows, before any credentials load or database call. Hiding the button was not a safeguard.
- **Not checked:** the installer page in a browser or on a live database (B9 dry run); DreamHost's alpha/beta hostnames are not recorded in the repo (open on #150); deploy re-uploads `install/` every time (a follow-up could exclude it).

## ✉️ Asking for a new verification link (2026-11-25, #128)

- One token path: `issueEmailVerificationLink()` in `fn_auth.php` is used by `registerUser()` and `requestNewVerificationLink()`; the page is `/resend-verification/` (linked from verify-email and sign-in). Same answer for every address; earlier unused links stop working.
- Settings (group `security`, NOT seeded: defaults live in code and are clamped; editable on `/admin/settings/`, Admin security section, since the second settings review): `verification_resend_min_gap_seconds` (60), `verification_resend_daily_cap` (5), `verification_resend_ip_per_hour` (10).
- The per-IP count reads `tblAPIRateLog` rows with `endpoint = 'page/resend-verification'` (written by `recordAPIRequest()`), not `checkRateLimit()`, which would count all anonymous API traffic from that address. `fn_api_auth.php` is loaded lazily by `requestNewVerificationLinkWork()` for `recordAPIRequest()` (a test pins that it is not loaded globally); the visitor address itself now comes from the always-loaded `fn_client_ip.php` (decision 0014, below).
- Quirks left as found: `queueEmail()` writes an `email_queued` activity row that names the recipient. No bot-protection widget (the other forms have none). No API route (OpenAPI unchanged). (Fixed 2026-11-25 by decision 0014: login and forgot-password used to fall back to `REMOTE_ADDR` because `getClientIP()` was never loaded there.)

## 🔑 Verification link needs the password; a reset removes every other way in (2026-11-25, decision 0013, #31 / #128)

**The problem (Phase 1B review finding I2):** a stranger can sign up first with someone else's email address (the sign-up page answers the same either way). The real owner then asks for a new verification link, clicks it, and the account became active with the STRANGER's password; the stranger could then sign in, link a Google/Microsoft sign-in and make an API key that survived a later "Forgot password".

**What happens now:**
- **Verification link:** `verifyEmailToken($rawToken, $password)` - an account that has a password is activated only when the person also types that password. A missing or wrong password, a bad link and a locked account all get ONE message that points to "Forgot password". Nothing typed does not count as a try; each wrong password counts toward the normal sign-in lock-out (`recordFailedLogin()`), and the wrong password that reaches `max_login_attempts` also stops the link (a `verification_link_stopped` activity row, account number only). The link is used up only when the account is activated; claiming it and activating are one transaction. An account with no password (Microsoft/Google only - SSO accounts are in fact created active, so this is belt and braces) still activates with the link alone. The decision itself is the pure `emailVerificationPasswordOutcome()`.
- **The page** (`/verify-email/`) shows a password box unless `emailVerificationTokenNeedsPassword()` - a READ-ONLY lookup, so a mail scanner opening the page still uses nothing up - says the account has no password. `POST /auth/verify-email` takes `password` too (OpenAPI updated; no new error code - all failures stay `400 VERIFICATION_TOKEN_INVALID`, a used link `409`).
- **Forgot password** now also sends a link to a WAITING (`pending`) account - the way out for the real owner.
- **`resetPasswordWithToken()`**, for active and waiting accounts alike, in ONE transaction: locks the account row FIRST (review finding 5, below); uses the link; refuses (link NOT used up) a suspended/deleted account or a waiting Global Admin (review fix I1: an emailed link never activates an admin); stores the new password and clears the lock-out; activates a waiting account and sets `emailVerifiedAt`; calls `accountRemoveOtherWaysIn($userID, true)` (moves the account's "sessions valid from" mark, ends sessions, switches off API keys, removes linked sign-ins and passkeys, cancels other unused reset AND verification links). AFTER the commit it writes a `password_reset_completed` activity row with counts only (review finding 6). The slow password hashing happens before the transaction. The success message and the reset page say in plain words what was removed and that keys and Google/Microsoft links must be set up again.
- **One list of "doors":** `accountRemoveOtherWaysIn()` in `fn_auth.php` is now the ONLY copy of that SQL; the admin CLI grant (decision 0010) calls it with `false` (it leaves verification links, exactly as before - its audit row still records five counts). `roleID` is still written only in `fn_admin.php`; the reset asks `adminUserHoldsGlobalAdminRole()` rather than reading the role itself.

**Deliberate choices:**
- **A failed activity-log write does not block a reset.** Since review finding 6 (2026-11-25) `logActivity()` runs AFTER the commit, so the log can neither undo nor block the reset, and a row is only ever written for a reset that really happened. `logActivity()` swallows its own errors; if the insert fails, the person still gets back into their account and the failure goes to the PHP error log. Rejected: making the row mandatory like the admin audit row - a broken log table would then lock every user out of password resets.
- **No new error code** for "password needed" / "wrong password", so the API error catalogue is unchanged and a wrong password reads exactly like a bad link.
- **The per-link try limit uses the account's existing lock-out counter** rather than a new column (no database upgrade needed). Limit: tries are counted per account, so wrong passwords on two links for the same account add up - which is the safe direction.

**Not checked:** a real browser (the page and its script were checked by tests and by reading only); DreamHost.

**Where to look:** `_functions/fn_auth.php` (`emailVerificationPasswordOutcome()`, `emailVerificationTokenNeedsPassword()`, `verifyEmailToken()`, `accountRemoveOtherWaysIn()`, `requestPasswordReset()`, `resetPasswordWithToken()`), `public_html/verify-email/`, `public_html/reset-password/`, `public_html/forgot-password/`, `public_html/assets/js/cuercode-account.js`, `_functions/fn_api_accounts.php`. Tests: `tests/test_account_recovery.php`, `tests/integration/account_recovery_real_mysql.php`.

## 🌍 Working out the visitor's address (2026-11-25, decision 0014, #31)

**The problem (Phase 1B review finding I3):** per-visitor limits (sign-in lock-outs, "send me a new link", API limits) count visitors by internet address. `getClientIP()` read the FIRST X-Forwarded-For entry from a trusted proxy - exactly the part a visitor writes themselves - and lived only in the API file, so ordinary pages used `REMOTE_ADDR` (behind Cloudflare that would be Cloudflare's address, putting every visitor in one bucket).

**The rule now** (`_functions/fn_client_ip.php`, loaded on EVERY page by `bootstrap.php` and by `fn_api_auth.php`):
1. Start from `REMOTE_ADDR`.
2. Inside one of Cloudflare's published ranges? Use `CF-Connecting-IP` - only if it is exactly one valid address; otherwise keep `REMOTE_ADDR`.
3. Inside a `trusted_proxy_ips` range? Read X-Forwarded-For from the RIGHT, skip the forwarders the OWNER listed, use the first that is not (at most 20 entries; ports and `[IPv6]` accepted; junk stops the walk and the nearest trusted address is used). **A Cloudflare address in the chain is not skipped (review finding 4, 2026-11-25):** the walk STOPS there. Since the final review (M-2) the entry to its left is not used on its own: Cloudflare's own CF-Connecting-IP is used when it holds one valid address, otherwise the Cloudflare address itself. A Cloudflare Worker on anybody's account can call our forwarder directly and write any X-Forwarded-For it likes.
4. Otherwise ignore every forwarded header. `X-Real-IP` is no longer read at all.

`resolveClientAddress($server, $trustedRanges, $cloudflareRanges)` is pure; `getClientIP()` feeds it the real request, remembers the parsed setting for the request, and has a re-entry guard (reading the setting can log an error, which asks for the address again).

**Counting, not recording (#177, 2026-11-28):** every per-address LIMIT counts an IPv6 address as its /64 network, because one home or phone connection is normally given a whole /64 and could otherwise use billions of fresh allowances. One pure rule does it, `clientAddressCountingKey()` (an IPv4 address, or `::ffff:` IPv4 written as IPv6, is itself; anything else as it is, at most 45 characters). It is used by the shared request log `tblAPIRateLog` (`recordAPIRequest()` writes the key; `checkRateLimit()`, the API's anonymous limit, and `countLinkRequestsFromIp()` - forgot password, new verification link and the human-check form limit - count by it; `authRecordThenCountLinkRequest()` takes one lock per key) and by the no-JavaScript route. Records that say where something came from - reset links (`tblPasswordResets`.`requestIP`), sessions, the activity log, the admin change log, email sign-in requests - keep the REAL address from `getClientIP()`. `tblAPIRateLog`'s column description still says "Client IP address (IPv4/IPv6)" (changing it would make an upgraded database differ from a fresh one for no gain). After the upload, rows written before it hold full IPv6 addresses and do not count toward the new keys, so for up to 24 hours one IPv6 visitor can get one extra allowance; IPv4 visitors are not affected. `tests/test_client_ip.php` proves the rule and that each of those functions uses it; `account_recovery_real_mysql.php` scenario V6 proves it on a real database.

**Settings and data:**
- `trusted_proxy_ips` (not seeded; set it on `/admin/settings/` (Admin security) only if the host puts its own forwarding server in front): exact addresses or ranges, IPv4 or IPv6, separated by commas, spaces or new lines (for example `10.0.0.0/8, 2001:db8::/32`). **Decision 0015:** ranges wider than /8 (IPv4) or /32 (IPv6) and "/024"-style numbers are refused, each with a plain reason - by the settings editor (it will not save), and, for a value already stored, ignored and explained on the admin check and the command-line check. Bad entries are never trusted.
- **Cloudflare's ranges** are committed in `_includes/data/cloudflare_ip_ranges.php` (fetched 2026-11-25 from `https://www.cloudflare.com/ips-v4`, `ips-v6` and the API, which agreed). Refresh: `php tools/refresh_cloudflare_ranges.php` (compares, changes nothing) then `--write` (only if both of Cloudflare's forms agree and every entry is valid), and commit. A stale list is safe: a new Cloudflare range is simply not trusted. The tool and the loader refuse any Cloudflare entry wider than /8 (IPv4) or /24 (IPv6) - Cloudflare's widest real ranges are /12 and /29 - so a broken answer or a tampered file can never mean "trust everybody" (review nit, `clientIpCheckCloudflareList()`).

**Checking it on the live host:** the admin overview (`/admin/`) has a read-only **"Visitor address check"**: connecting address, which header was used, the address the site will use, whether the connection is inside a Cloudflare range, headers that arrived but were ignored, the trusted forwarders, the list date, and plain warnings (for example "a CF-Connecting-IP header arrived from outside Cloudflare's ranges"). Compare "address the site will use" with what a "what is my IP" site shows. A command line has no visitor, so `php _includes/cli/visitor_address.php` shows the settings in force and, with `--remote=... [--cf=...] [--xff=...] [--trusted=...]`, what the site would decide for a pretend request.

**Residual risk:** anyone can put their own Cloudflare account in front of this server's address; those requests do come from Cloudflare, but Cloudflare writes `CF-Connecting-IP` itself, so it is still the real sender. Closing that side door fully needs Cloudflare "Authenticated Origin Pulls" or a firewall that only accepts Cloudflare - hosting settings, not code.

**Tests:** `tests/test_client_ip.php` (spoofed headers from an ordinary connection, Cloudflare with and without a good header, CIDR matching for IPv4/IPv6 including ranges that do not end on a whole byte, malformed values, multiple hops, the data file, the admin/CLI check, page wiring); `tests/integration/account_recovery_real_mysql.php` section H (a real saved setting).
- Known limits: two simultaneous requests could both pass the per-account gap (the IP cap still applies); an older queued-but-unsent verification email arrives with a dead link; a waiting account answers a few milliseconds slower than an unknown address.
- Tests: `tests/test_resend_verification.php` (45 checks); `tests/integration/resend_verification_real_mysql.php` (7 scenarios on mysql:8.4 in Docker).

## 🔒 Final review of 68ad1fb..bffdff3: "checked, then written" password gaps, simultaneous link requests, and other fixes (2026-11-25, #31)

An independent Opus review found one important and several minor problems. All are fixed and proved by tests (unit, and real MySQL 8.0.36, MySQL 8.4.13 and MariaDB 10.6.28 in Docker - see `tests/README.md`).

**I-1 - a password change already under way could overwrite a finished password reset (decision 0016).** `changeUserPassword()` read the password, checked it (slow on purpose), then wrote the new one with no condition. The reviewer reproduced it: someone with an old session and the old password started a change, the owner's reset finished in between, and the change then put the other person's password over the owner's new one. **The pattern, for every "check the password, then act" place:** do the slow checking OUTSIDE any lock, then in ONE short transaction lock the account row (always first, then the session row - the order everything else uses), read the stored password again `FOR UPDATE`, require it to be byte-for-byte the one checked, and make the write itself conditional on it (`... WHERE passwordHash = <checked>`). If it changed, refuse and change nothing. Applied to:
- `changeUserPassword()` (`_functions/fn_api_account.php`): also moves the "sessions valid from" mark with the new shared `authMoveSessionsValidFrom()` (fn_auth.php), ends every other session, and gives the kept session the new mark so the person stays signed in. `authLockLiveSessionForUser()` can now check a named session (the one being kept). Refusals: `401 AUTH_REQUIRED` (the session was ended meanwhile - normally by the reset) or `409 PASSWORD_CHANGED_MEANWHILE` (for example two tabs of one session). Per decision 0016 it does not touch API keys or linked sign-ins.
- `eraseUserAccount()`: locks the account, requires the checked password, and the erase `UPDATE` is conditional on it (`409 PASSWORD_CHANGED_MEANWHILE`).
- `verifyEmailToken()`: the locked `SELECT` now also reads the password; if it is not the one checked, nothing is activated and the link still works.
- `adminVerifyReauthPassword()` (fn_admin.php): the counter reset is conditional on the checked password and a changed password confirms nothing (it also no longer passes a count to `recordFailedLogin()`).
- `loginUser()` already had it (mark read with the password, conditional session write and re-hash) - unchanged.
- "Sign out everywhere" on `/account/` is now `accountSignOutEverywhere()`: one locked transaction that moves the mark, so a sign-in still being checked elsewhere cannot survive it (before, it ended the listed sessions one by one).

**Why "optimistic" (check outside, re-check inside):** checking a password takes tens of milliseconds on purpose. Doing that while holding the account row would make every other request for that account wait. Re-reading the stored value under the lock and refusing if it moved gives the same safety with the lock held only for a few quick statements. The test proves it with the reviewer's own race, using the real functions in two processes: the integration script holds the account row, starts the reset (it waits), starts the change (it checks the OLD password, hashes the new one, then waits), then lets go. The reset goes first; the change is refused; the owner's password stands. The same scenarios FAIL on the previous code.

**M-1 - twenty simultaneous "Forgot password" requests gave twenty links** (limits: one a minute, five a day). Two separate fixes, in `requestPasswordResetWork()` and `requestNewVerificationLinkWork()`:
- **Per account:** the history read, the decision and the new link (and its queued email) happen in ONE transaction holding the account row (`SELECT ... FOR UPDATE` on its primary key). Requests queue; the first sends, the rest see it. At most one "refused by the limit" row per hour is also decided under that lock.
- **Per visitor address:** `authRecordThenCountLinkRequest()` records the request, then counts including it, one request at a time per address inside a short `GET_LOCK` (named after a hash of database + form + address). **Lesson, measured:** "record first, then count" WITHOUT the lock is safe but wrong under a burst - on MariaDB 10.6 and MySQL 8.4 all twenty recorded before any counted, so all twenty saw 20 and were refused (not even the one legitimate link went out). With the lock the count is exact: 20 at once from one address for 20 accounts gives exactly 10 links. If the lock cannot be had, it still records first (errs on the safe side) and logs a warning.
- **Unknown addresses take no row lock.** A locking read of an email address with no account would lock a GAP in the address index (InnoDB), holding up sign-ups. Known and unknown addresses both take the per-address named lock, and the 250 ms minimum answer time still applies (measured: shortest answer 250-251 ms under a burst).

**M-2 - the visitor address next to a Cloudflare hop** (`resolveClientAddress()`, fn_client_ip.php). When the walk from a trusted forwarder meets a Cloudflare address it stops and uses Cloudflare's own `CF-Connecting-IP` when that holds one valid address; otherwise the Cloudflare address that connected to the forwarder. The entry to the left of the hop is never used alone: a Cloudflare Worker on anybody's account can call the forwarder directly and write it. The earlier claim that a Worker "cannot choose the address" holds only for traffic through the site's OWN Cloudflare zone; for a Worker's own requests, Cloudflare's documentation says CF-Connecting-IP holds a Cloudflare address (not measured here).

**M-3 / M-4 - settings editor numbers.** A limit with no saved row (`rowOptional`) is no longer "(required)": the box shows the default as a placeholder and says it is in use; an empty box saves nothing. A stored number not written the allowed way (`-5`, `30.0`, `1e3`) is shown as stored and skipped while untouched, so the rest of the section still saves; editing it gives "Type a whole number from X to Y." for that box only.

**N-1 / N-2 - the two test buttons.** The attempt row is written first and the limit counted including it (`adminSettingsAttemptWithinLimit()`); a press refused by the limit is recorded (a "refused" row) and counts. The attempt row is now named `setting.test_graph.started` / `setting.test_email.started`. **Why not a migration 0004 to add `started` to the `outcome` list:** the database upgrade tool only ever adds (`migrationRefusedWordPatterns()` refuses `MODIFY`, and no step type can widen an ENUM); widening it means rewriting the whole column definition, which would loosen that guard for a label in an admin-only log. The outcome on the started row stays `failed`; the action name says "started".

**N-3 - discovery addresses** also refuse single-label names and `*.localhost`, `*.local`, `*.internal`, `*.localdomain`, `*.home.arpa`, `*.nip.io`, `*.sslip.io`, `*.xip.io`. **This is hygiene, not protection** against the site being steered to a private address (any public name can point anywhere). The real controls are now explicit in `oauthApplyCurlSafety()` (fn_oauth.php), used by all three sign-in provider calls: certificates checked, redirects never followed, https only (also for the token, key and user-details addresses a discovery document names); a call is not made if those cannot be set.

**Known limits / not checked:** a real browser for the changed account and settings pages; DreamHost; the Cloudflare Worker behaviour itself (relies on Cloudflare's documentation). The PHP 8.4 and 8.6 container images used for a cross-version run lack some extensions: they show the same 14 / 31 environmental failures before and after these changes.

## 🕐 A reset also stops sign-ins already under way, and other review fixes (2026-11-25, independent review of decisions 0013/0014, #31)

An independent Opus review of commits `a3e28fb..68ad1fb` found ten problems. All are fixed; each is proved by tests (unit, and real MySQL 8.0.36 / MariaDB 10.6.28 in Docker - see `tests/README.md`).

**Finding 1 - a sign-in already under way survived a password reset.** `loginUser()` read the password, checked it (slow on purpose), then made the session. A reset that ended every session in between could not end one that did not exist yet. **Fix: a "sessions valid from" mark.**
- Migration `0003_sessions_valid_from` adds `tblUsers.sessionsValidFrom` and `tblUserSessions.sessionsValidFromSeen`, both `DATETIME(6) NULL` (UTC, to the millionth of a second). `install.sql` is NOT changed (frozen baseline).
- `accountRemoveOtherWaysIn()` - so the password reset AND `admin_access.php grant --activate` - first moves the mark to `UTC_TIMESTAMP(6)`, or one microsecond past the old mark if the clock has not moved on, so the mark only ever goes forward and two resets in one instant still differ.
- Every place that makes a session reads the mark **in the same statement as the credential it checks** (the password row in `loginUser()`; the linked-sign-in row in `applyOAuthAccountLink()` for Google/Microsoft) and passes it to `issueUserSession()` (a REQUIRED parameter). The session row is written only while the account mark is still that value (`INSERT ... SELECT ... WHERE sessionsValidFrom <=> ?`), and the value is stored on the session. `currentUser()` refuses any session whose stored copy is not the account's current mark. Passkeys are not built yet; `tests/test_sessions_valid_from.php` fails if a new session maker appears without passing a mark.
- **Why copies and not times:** the brief suggested refusing sessions "created before" the mark. The late session in this fault is created AFTER the reset, so a time comparison cannot catch it; comparing the mark the sign-in SAW with the current mark catches it whatever the timing, and has no same-second edge: the reset's own follow-up sign-in reads the new mark, so it is never locked out (tested straight after a reset).
- The automatic Argon2 re-hash after sign-in now only replaces the hash it checked (`WHERE passwordHash = ?`), so a slow old-password sign-in can never write the old password back over a new one.
- **Before migration 0003 is applied** (`authSessionsValidFromReady()` asks INFORMATION_SCHEMA once per request), sign-in works exactly as before, so a Global Admin can still sign in to apply the upgrade at `/admin/upgrades/`. **Deploying this change: apply the waiting database upgrade (0003) straight after the code** - until then the new protection is off. If the readiness question itself fails, the answer is "ready" (fail closed).

**Finding 2 - a Google/Microsoft "link" request started before a reset could finish after it.** `beginAuth()` now saves the account mark with the request; the callback requires that someone is signed in NOW, that it is the SAME account (`oauthLinkRequestCheck()`), and that the mark has not moved; and `applyOAuthAccountLink()` re-checks the mark with the account row LOCKED and writes the link in the same transaction. A request saved before this change carries no mark and is refused (start the link again). **The same "checked, then acted" gap for API keys:** `createApiKeyForUser()` locks the account, then this browser's session (`authLockLiveSessionForUser()`), checks the session is still good, and writes the key in that transaction.

**Finding 3 - "Forgot password" had no limits and its timing showed whether an address exists** (0.20 ms unknown vs 3.91 ms waiting). It now has the same protections as "send me a new link": at least 250 ms for every answer, a minimum gap (60 s) and a daily cap (5) per account, an hourly cap (10) per visitor address (`getClientIP()`), the same 200 answer, and at most one `password_reset_request_limited` row per account per hour. Settings (group `security`, NOT seeded, clamped like the resend ones): `password_reset_request_min_gap_seconds`, `password_reset_request_daily_cap`, `password_reset_request_ip_per_hour`. The page and `POST /api/v1/auth/request-password-reset` share the function, so both are covered. The shared pieces are `authLinkRequestLimitSettings()`, `countLinkRequestsFromIp()` and `limitedRowWrittenRecently()`.

**Finding 4 / decision 0015 (finding 8):** the X-Forwarded-For walk stops at the first Cloudflare hop (see "Working out the visitor's address" above); `trusted_proxy_ips` refuses ranges wider than /8 or /32 and "/024"-style numbers with a plain reason, in the settings editor, the admin check and the command-line check.

**Finding 5 - two resets of one account at the same moment deadlocked** (each used up its own link, then waited for the other's). The reset and the verification link now lock the account row FIRST, then use up the link - the same order as every other change to an account (the admin grant, the Google/Microsoft link, the API-key check). Measured: with the old order 5 rounds out of 5 ended in a deadlock; now 5 out of 5 have one winner and the other is told its link was already used.

**Finding 6:** the reset's activity row is written after the commit (the docblock no longer calls it a step of the transaction).

**Finding 7:** `recordFailedLogin($userID)` lets the database add one (`failedLoginCount = LEAST(failedLoginCount + 1, 65535)`) and reads the count back; the verification link decides "stop the link" from that real count. Eight wrong passwords sent at the same moment now count as 8.

**Finding 9 - installer lock:** see "Installer lock" under "Fresh install" above (refuses without a writable lock folder; `.gitignore`; one shared lock for all copies).

**Finding 10:** the `/admin/.htaccess` comment claimed the admin headers are sent "also on error pages". Measured on Apache 2.4.71: they ARE sent when an admin page itself answers with an error (a PHP 403), but NOT on Apache's own 404/403 page for a file under `/admin/`, which `/error/404.php` and `/error/403.php` serve with the site's ordinary headers. Those pages show no admin content, so the comment was corrected rather than the behaviour changed.

**Nit:** a verification link for an account that is already active now says "already confirmed, nothing was changed" (409, the link is used up); for a suspended or deleted account it gives the usual invalid answer and changes nothing. Only a real activation (one changed row) says "verified, you can now log in".

**Known limits / not checked:** a real browser for the changed pages (callback error page, forgot-password, verify-email); DreamHost; MySQL 8.4 for the new scenarios (8.0.36 and MariaDB 10.6.28 only). The plan's future migration numbers (`0003`-`0006` in `.claude/plans/7n-admin-commerce-plan.md`) now take the next free numbers, because `0003` is used here.

## 🔁 Independent Codex review: what changed and why (2026-11-25, queue F2, #113)

Codex (OpenAI) reviewed the new-install work read-only (29 findings). Each was reproduced or disproved against the real code before anything changed; the full table is in the F2 row of `.claude/plans/new-install-readiness-queue.md`. What a developer needs to know:

- **Installer.** `seed_data.sql` is loaded in ONE transaction by `migrationDbRunSeedSql()`, so a failure leaves nothing behind. This works only because every starting-data table is InnoDB and the file holds only `SET` and `INSERT` statements (MySQL commits silently before any `CREATE`/`ALTER`/`DROP`/`TRUNCATE`); `tests/test_migrations.php` checks that. `migrationDbSeedDataState()` answers none / partial / complete, and the installer refuses "partial" instead of skipping, and checks "complete" again before writing its lock file. A named lock per database (`CUERCODE_INSTALLER_LOCK_NAME`) means one installer at a time. **The settings insert in `seed_data.sql` now ends `` ON DUPLICATE KEY UPDATE `settingKey` = `settingKey` ``** because migration 0002 adds some of the same settings: without it, the seed could never load after `migrate.php --apply` had run (reproduced). Only that statement skips existing rows.
- **mysqli throws.** Since PHP 8.1 a failed `new \mysqli(...)` THROWS; `@` does not stop it (measured on 8.4.27 and 8.5.12). Use `installOpenDatabase()` in the installer, and catch `mysqli_sql_exception` anywhere a database error must become a plain message.
- **Logos.** A request-supplied logo path may only point into `uploads/logos/` (never the temp folder). Internally created temp files are passed straight through and deleted afterwards with `cleanUpLogoPath()` in a `finally` block - call it after every `getLogoPath()` (a test counts the pairs). The SVG overlay embeds only content that is a real image (`detectEmbeddableLogoMime()`). SVG logos are refused above 4096 x 4096 px (`measureSvgLogoCanvas()`, at intake and before Imagick). On ImageMagick 7, `setFormat('svg')` before reading also fixes the OUTPUT format, so `loadLogoImage()` sets `setFormat('png32')` after reading.
- **Emailed links.** The final "use the link" step checks expiry in SQL (`expiresAt > NOW()`), with the clock that set it. The two request forms lock the account row with `FOR UPDATE NOWAIT` (`authLockAccountRowNoWait()`; MySQL reports a busy row as 3572, MariaDB as 1205): a busy row gets the usual answer, so a known account is never slower than an unknown one.
- **Before upgrade 0003,** password resets and changes are refused (`authUpgradeNeededResult()`, `503 DATABASE_UPGRADE_NEEDED`, link not used up). Sign-in still works the old way, so the admin can apply the upgrade.
- **Erase** also ends passkeys and emailed links (kept, but emptied, since #237) and stops waiting emails to the erased address (`skipped`, details removed). Since #129 sent and skipped queue records keep their status and times but lose the address, name and details, and the activity log's email entries have the address replaced by `[address removed]` (`activityLogEraseEmailAddress()`), all in the same transaction. An email being sent at that very moment keeps its record until the clean-up deletes it. Accounts erased before this change keep their old entries until the periods run out.
- **Admin audit order.** Unlock editing only through `adminReauthRecordSuccess()` (row first, fail closed). `adminRunUpgrades()` writes `schema.migrate.started` before changing anything. Settings `afterSave` cache clearing runs inside the save's transaction and a failure refuses the save.
- **Full notation.** `tests/test_full_notation.php` (with `tests/lib/shorthand_scan.php`) fails if shorthand appears in a file that has none, or grows in one of the 21 older files still listed (#157).
- **Not a fault:** PHP's own web client drops the Authorization header when a redirect goes to another host or port (measured), so the library watch's token cannot leak that way.

**Round 2 (Codex re-check of the fixes, 2026-11-25):**

- **"Complete" starting data.** `seed_data.sql` ends with a completion marker (`tblSettings.seed_data_loaded`, group `system`, not editable). It MUST stay the last statement. Without the marker, `migrationDbSeedDataState()` calls the data complete only when every row in `migrationSeedExpectedRows()` (38 code types, 26 logos, 4 plans) is there; a test reads `seed_data.sql` and fails if that list drifts. "One row per table" is never enough.
- **Transactions need InnoDB.** `migrationDbRunSeedSql()` asks `INFORMATION_SCHEMA.TABLES` for the ENGINE of every table in `migrationSeedTables()` before loading, and refuses unless all are InnoDB base tables. Any future all-or-nothing load should do the same: a MyISAM table silently ignores the rollback (measured).
- **Ordering between seed and migrations.** When a migration changes a row the seed also writes, make the seed write the NEW value, and leave the already-applied migration file alone (the runner warns when an applied file changes; `test_migrations.php` pins 0002's checksum). Then the result is the same whichever runs first.
- **Checked writes where a record is the permission.** `logActivity()` never reports failure, which is right for ordinary events. Where a log row stands in for an admin change-log row, use `logActivityChecked()` (true only when one row was written), and ask `adminTableExistsState()` (yes / no / unknown) rather than `adminTableExists()`: "could not tell" must refuse, never fall back.
- **Tests that accept "either outcome" prove nothing.** Where the machine can do the real thing (here: Imagick with a working SVG delegate, checked independently first), assert the real result; test the fallback separately with an input that forces it. Prove a new test fails on the pre-fix code (a scratch copy) before trusting it.

## 🤖 Human check: Turnstile, reCAPTCHA or hCaptcha (2026-11-27, #163, decision 0024)

**What it is:** a short "are you a person" check on the forms a script could abuse: create an account (`/register/`), sign in (`/login/`), forgot password (`/forgot-password/`), send a new verification link (`/resend-verification/`), and the JSON routes that do the same jobs (`POST /api/v1/auth/register`, `/auth/login`, `/auth/request-password-reset`). The later abuse-report form (#169) uses the same two calls.

**How to use it on a form (one call each way):** `echo humanCheckWidgetHtml(null, 'login');` inside the `<form>` (the second argument names the form - `login`, `register`, `forgot` or `resend` - and gives the `<noscript>` part its email-route button) and `'/assets/js/cuercode-human-check.js'` in `$pageJS`; on submit `$check = humanCheckVerifyRequest($_POST, ['purpose' => 'login', 'formRateLimit' => true]);` and show `$check['message']` when `$check['ok']` is false. A JSON route calls `requireHumanCheckForApi($requestBody, 'login')` (`fn_api_accounts.php`). Put the call after the cheap field checks (a token works only once) and before anything is looked up, saved or emailed. Only `'purpose' => 'login'` can ever use the outage rule below. After a successful sign-in, call `humanCheckNoteOutageSignIn($check, $loginResult)` (it writes the activity row when the outage rule let it through). Everything lives in `_functions/fn_human_check.php` and `_functions/fn_no_script_route.php`; `bootstrap.php` loads both on every page.

**Which providers:** setting `bot_protection_provider`. "auto" (the starting value since upgrade 0005) uses EVERY provider with both its site key and secret key entered, in the order Turnstile, reCAPTCHA, hCaptcha: the first is drawn, the others are its fallbacks. A named provider is tried FIRST and the others with both keys follow in the usual order (second Codex review, decision 0037: before, a named provider was the only one, so its outage never tried the others and sign-in could pass with no check). If the named one has no keys, or unreadable ones, the next usable provider is used, exactly as on "auto". "none" is off. An unknown stored value behaves as "auto", so a damaged value never switches protection off. Keys are entered on `/admin/settings/` ("Human check"), stored encrypted, never shown; that section says which providers are in use, the last test result of each, and warns when a provider's published test key is saved. reCAPTCHA means version 2 (the tick box); version 3 (scores) is not supported.

**Choices made (the owner may overrule):**
- **A token is used once only (review M1).** Cloudflare's own documentation says reuse detection is "eventually consistent", so several requests sent at the same moment with one token could all be accepted. When a provider accepts a token, its SHA-256 hash is written to `tblHumanCheckTokens` (primary key; kept for good since #237; every provider's tokens last at most 5 minutes). The same token again is refused (403, "expired or was already used"). If the row cannot be written (no database, or upgrade 0005 not applied) the form is refused (503): never let through unrecorded. Measured: eight processes with one token at the same moment, exactly one accepted (MySQL 8.0.36 and MariaDB 10.6).
- **Keys that cannot be read (review M2).** `getConfig()` gives back the caller's default when a row is missing, the database read fails, OR an encrypted value cannot be decrypted. The check therefore reads each key with a stand-in default and, when it comes back, asks `configStoredValueState()` (`fn_config.php`, reads only the stored length, never decrypts) whether the row holds anything. A row that holds something, or a question that fails, means "saved but unreadable": that provider is skipped (another readable one is used), and if none is readable the protected forms sent the normal way are refused, the admin status says "the saved keys cannot be read", and the forms show a plain note with the email-confirmed route's button for EVERYONE (not only inside `<noscript>`, merged review L4), so people keep a way in, with that route's limits, while the keys are entered again (`humanCheckBrokenWidgetHtml()`; `cuercode-account.js` sends a press of that button as a normal form post, never as JSON). Before the fix a changed `ENCRYPTION_KEY` switched the check off without warning.
- **Our own set-up wrong** (`invalid-input-secret`, `missing-input-secret`, `sitekey-secret-mismatch`; and `not-using-dummy-passcode` only when OUR saved hCaptcha site key is a published test key - review L5, otherwise a visitor using hCaptcha's public test key simply fails), and **faults on our own server** (curl missing, the safe request settings not applied, certificate or TLS-library errors: `humanCheckCurlFaultIsOurs()` - review L1): **always refused** (503), logged as an error at most once every 10 minutes per provider. They never count as "the provider is down".
- **The documented reply shape is followed whatever the HTTP status (review L1).** A "400" with `{"success": false}` is a failed check, not an unreachable provider. Only a reply of another shape (an error page, nothing) is "could not check" - and even then see the next point.
- **A provider cannot be reached (decision 0037).** "Down" is decided ONLY by the server's own test call (`humanCheckProviderHealth()`): it posts our secret and a fixed dummy token (`cuercode-health-check`), so nothing from any visitor is in it. A normal answer ("that token is invalid") means up; our-fault codes mean "our set-up" (never down); no answer, a server error page (5xx) or `internal-error` means down. A 4xx page that is not the documented shape (429 "too many requests", a firewall's 403) counts as UP: a flood of junk tokens sent through this server could make a provider slow it down, and that must only ever cause refusals, never open the outage rule. The result is kept in `tblHumanCheckState` for 60 seconds (15 seconds after an odd reply to a visitor's token), and only one request at a time runs the test (a database lock that is never waited for; a request that cannot have it counts the provider as up). A site with nowhere to keep the result (upgrade 0005 not applied) never counts a provider as down. So: a strange reply to a visitor's token while the test says up is a failed check (403). While one provider is down, the page draws the next configured one first (`data-fallbacks`; the widget script also moves on if a provider's script will not load, or the server answers `HUMAN_CHECK_UNAVAILABLE`), and the server accepts a token from any CONFIGURED provider, never one that is not set up (`human_check_provider` naming another is refused). Only when EVERY configured provider is down does decision 0037 apply, and it is the only rule (second Codex review removed the "refuse" choice, which 0037 rules out; the `bot_protection_when_unreachable` row upgrade 0005 adds is no longer read or shown, so a saved "refuse" or "allow" changes nothing): SIGN-IN is let through without a token - the password, the wrong-password lock-out and the rate limits still apply (measured: five wrong passwords during an outage still lock the account) - and writes `human_check_outage_signin` to the activity log at most once a minute for the whole site, plus `human_check_outage_signin_success` naming the account at most once per account an hour; sign-up, forgot password and new links are still refused. **No record, no let-through:** `humanCheckRecordOutage()` returns whether a record of the outage is really there (the row was written now by `logActivityChecked()`, or a row from the last minute is found); if not, the sign-in is refused with "try again" (measured: with the activity table renamed away, the right password got "could not be completed just now").
- **Rate limit before the provider is called.** The four web forms count each send that carries a token, per visitor address, BEFORE any call to the provider (`human_check_form_ip_per_hour`, default 30, 1-1000; recorded then counted under a lock, `authRecordThenCountLinkRequest()`, endpoint `page/human-check`). A send without a token makes no call and is not counted. The JSON routes already have the API's own per-visitor limits.
- **Lock-out of the only Global Admin** (keys wrong or unreadable, or an outage the activity log cannot record): on the server, `php _includes/cli/human_check.php off` stores "none" (one row in the admin change log, actor `cli:<user>`); `... on` stores "auto"; with no word it shows the status. Never prints a key.
- **JavaScript off (decision 0038):** all three widgets need JavaScript, so the box cannot be drawn. The `<noscript>` part explains this and offers a button (`human_check_email_route=1`) for the slower email-confirmed route below. A form sent without a token any other way is refused (400 `HUMAN_CHECK_REQUIRED`). (reCAPTCHA's old no-JavaScript fallback is no longer offered by Google.)
- **API keys do not skip it.** The three JSON routes create accounts, sign in or send emails, so a key holder could otherwise script them. An app that uses these routes must show a provider's widget and send its token as `human_check_token` (and `human_check_provider` when it is not the first configured one). The email route is only for the web pages.
- **Host name (review L2):** a passed token must have been solved on one of the site's own names - the host of the `site_url` setting (each copy of the site - live, alpha, beta - has its own) and the product domains cuercode.net, cuercode.me and qrmy.link, each with and without `www.` (`humanCheckAllowedHosts()`). It is NOT compared with the request's `Host` header, which the visitor sends: on a server with a default or wildcard virtual host that header can be anything. A missing host name, or hCaptcha's documented `not-provided`, is accepted. With a provider's **published test secret** the host check is skipped (Turnstile's always answers `example.com`); never use test keys on the live site. If a copy of the site is reached on a name not in that list, set its `site_url` to that name.
- **Replayed or expired token** (`timeout-or-duplicate`, `already-seen-response`, `invalid-or-already-seen-response`, `expired-input-response`, or our own record of it): 403 `HUMAN_CHECK_FAILED` with "expired or was already used".
- **What is sent to the provider:** only the secret key and the token (and, for hCaptcha, our site key so it can confirm the token is ours). Not the visitor's address (`remoteip` is optional for all three and the browser already talks to the provider directly), email or anything typed. Requests use `oauthApplyCurlSafety()` (no redirects, https only, certificate checked) and never unpack compressed replies (#150).
- **A provider that is known to be down is not asked (merged review I4).** While the server's own test result for a provider says "down" and is less than a minute old (`humanCheckFreshlyDown()`), a visitor's token is not sent to that provider at all, so nobody waits the full time limit for a call that will not be answered; the outage rule then decides exactly as if the call had failed. Only the server writes that record, so a visitor cannot cause the skip.
- **Log floods are bounded:** "our set-up is wrong" and "accepted token could not be recorded" at most once every 10 minutes per kind (`humanCheckStateLogDue()`, decided by the database in one statement); a provider's test result is logged only when it changes; the outage rows as above; a refusal for a missing, failed, reused or rate-limited token writes nothing. (The JSON routes' general `errorResponse()` logging of every 4xx/5xx is older and unchanged.)

**The email-confirmed route for visitors without JavaScript (decision 0038, `fn_no_script_route.php`).** The server cannot tell a person without JavaScript from a script that skips the widget, so the route is built to be safe for both: nothing happens that the mailbox's owner has not confirmed, and it can never send more than a few emails.
- **Limits, admin-editable** (section "Human check", group "Without JavaScript"; reworked after the merged review, findings L1, L2, L3, I5):
  - **per visitor address** `no_script_route_ip_per_hour` (default 5, 1-100): every use of the route, all four forms together, checked first and before any password is looked at. An IPv6 address counts as its whole /64 network (`clientAddressCountingKey()` in `fn_client_ip.php`, shared with every other per-address limit since #177), because one connection is normally given a whole /64.
  - **per mailbox** `no_script_route_email_per_day` (default 3, 1-20): EMAILS the route sent to one mailbox in 24 hours, whoever asked. `target+1@...` to `target+30@...`, and for Gmail dots and `googlemail.com`, count as one mailbox (`noScriptEmailCountingForm()`; only for counting - the address typed is the one stored and emailed).
  - **per form, whole site** `no_script_route_site_per_hour` (default 30, 1-1000): EMAILS each of the four forms sent through the route in an hour, counted separately, so a flood of sign-ups for made-up addresses cannot block a real person's sign-in. At most four times this number of route emails an hour in all.
  - **per account** `no_script_route_password_per_day` (default 10, 1-100; third-round review, Medium 1, 2026-11-28): WRONG passwords the route checks for one mailbox (its counting form) in 24 hours. The route's wrong passwords are **not** counted toward the account's lock-out: the route has no human check and its answer never says whether a password was right, so when they counted, five posts from one address locked any account for 15 minutes and one more post every quarter of an hour kept it locked. This number bounds guessing per account instead (the per-address limit still bounds it per address). Under the lock, `noScriptRouteGate(..., reservePasswordCheck: true)` records the use with purpose `login_wrong` (`CUERCODE_NO_SCRIPT_WRONG_PASSWORD_PURPOSE`) while the mailbox has checks left; a right password changes it back to `login` (`noScriptRouteClaimEmail()`), so only wrong ones count. Past the number the password is not checked at all (the same time is spent on a stand-in check) and the answer is the one answer as always, so a stranger who used up the day's checks stops the person's route sign-in for that mailbox until the day is over. The ACCOUNT is never locked and the normal form keeps working for anyone who has JavaScript, but a person without JavaScript has only this route (the normal form needs the human check, which needs JavaScript), so for them that is being kept out for the day, and one post every 2.4 hours keeps it up. Decision 0044 accepts this risk (the limits stay adjustable); it does not accept a way round a limit. Since the fourth-round review (Medium 1) a look-alike spelling of the address (an accent, a zero-width space, a full-width letter) is not one: `emailExactMatchSql()` means it finds no account. The setting has no seeded row (it came after upgrade 0005); the code uses 10 until a Global Admin saves one. Measured: twelve processes at once with the number set to 3 - exactly 3 password checks.
  - Only an email that was really queued counts against the email limits (`tblNoScriptRequests`.`emailSent`): a forgot-password request for an address with no account, a sign-up for an address that already has one, or a wrong password uses up nothing. `noScriptRouteGate()` reserves an email place under one database lock (measured: twelve processes at once for one mailbox, exactly 3 places), `noScriptRouteReleaseEmail()` gives it back when the form queued nothing (`emailQueuedCount()` in `fn_email.php` counts what this request queued), the email is kept only as an HMAC keyed from `ENCRYPTION_KEY`, and any problem refuses. A use over the per-address limit is not recorded, so one address cannot make the table grow. Each form's own limits (one reset link a minute per account, and so on) still apply.
  - What is left: someone with many visitor addresses can still fill ONE form's hourly email allowance with sign-ups for made-up addresses (each a real queued email); that blocks only route sign-ups for up to an hour. Sign-in's own allowance can be used up only with accounts whose passwords are known.
- **Sign-up, forgot password, new verification link** (`noScriptRouteRunForm()`, the one helper all three pages use, merged review L5): the form's normal work runs only when an email place was reserved, whose own email is the confirmation (a waiting account becomes usable only from its verification link, which asks for the password - decision 0013; a password changes only from its reset link, which also removes other ways in). The page gives the same generic answer whether or not an account exists and whether or not a limit stopped the email, plus one fixed note about the limits, and takes at least 0.4 seconds (`padResponseToMinimumDuration()`). A visitor address over its limit is answered at once instead (merged review I3): nothing about any account is looked at, and the answer depends only on the visitor's own address.
- **Sign-in, step by step:** (1) the per-address limit and the route's lock, before the password is looked at - the only answers that differ ("too many from your connection", answered at once; "busy just now" when the lock could not be had, merged review I2), and neither says anything about the account; (2) the password, by the SAME check as normal sign-in (`loginUserCheckPassword()`, split out of `loginUser()`: dummy hash for an unknown address, a locked or waiting account refused) except that a wrong one is NOT counted toward the lock-out (`$countWrongPassword` false), and only within the per-account number of checks above; past it, a stand-in check on the dummy hash instead (third-round review, Medium 1); (3) the per-mailbox and sign-in's site-wide email limits, read under the lock the same way whatever the password (`noScriptRouteClaimEmail()`), so a stranger's wrong guesses use up none of the person's emails (merged review L2) - though more than the per-account number of them stops the route checking that account's passwords for the day; (4) only for a right password within those limits a single-use link (64 random hex characters; only its SHA-256 is stored in `tblEmailSignInRequests`, 15 minutes) bound to this browser by a second random secret kept in its PHP session (only its hash stored), the account's "sessions valid from" mark read with the password, and the `email_sign_in` email; (5) ALWAYS a secret in the browser's session (a stand-in when no link was made) and the ONE answer "If the email address and password are right, we have emailed you a link" in at least 0.4 seconds. **The answer, its headers, the cookies, the time taken, the sign-in page drawn afterwards, Continue ("You are not signed in yet ...") and Start again are the same for a right password, a wrong one, and an unknown, locked or waiting account** (merged review M1, proved over real HTTP: `human_check_real_mysql.php` scenario M), so the route tells a script nothing about a password. Before the fix a wrong password got "Invalid email or password" and a right one "we have emailed you a link". Opening the link (`/login/confirm/`) changes nothing - mail scanners open links - and only a POSTed button press with the page's security token counts. Pressed in the SAME browser: that browser is signed in. Pressed in ANOTHER browser: the page says in bold that this browser will NOT be signed in and shows when ("about 2 minutes ago"), from what browser ("Firefox on Windows", `noScriptDescribeBrowser()`) and from what internet address the sign-in was asked for; the press only approves, and the first browser then has **3 minutes** (`CUERCODE_NO_SCRIPT_APPROVAL_SECONDS`) to press Continue on `/login/` - after that the approval has run out, so someone who sits down later at a shared computer cannot finish it (merged review L6). "Start again" marks the waiting request cancelled (merged review I1), so that browser's own link then says it is no longer valid. Either way the session is made only while the account is still active and unlocked and its mark is still the one read with the password, so a password reset, a password change or "sign out everywhere" in between makes the link stop working (the same rule as every sign-in; decision 0013's reset rules are kept - no new "ways in" list). Someone who reads the link (for example in a web server's access log, which lists every address requested, as it does for verification and reset links) can only approve the browser that typed the password, never sign themselves in.
- **No new cookie:** the browser secret lives in the existing session cookie `CUERCODE_SID`.

**Deliberately exempt routes, and why there is no way round:** `/auth/logout` (needs a signed-in session); `/auth/verify-email` and `/auth/reset-password` and their pages, and `/login/confirm/` (need the 64-character secret link from an email - nothing to guess, nothing sent); Microsoft and Google sign-in (`/auth/<provider>/`: those companies run their own checks, and CueRCode sends no email); `/admin/reauth/` (only for a signed-in Global Admin). Every route that can create an account, try a password or send an email is covered, on the page AND in the API; `tests/test_human_check.php` fails if a new `/auth/*` route appears without being listed, and its checks ignore comments (review L3: a commented-out call used to pass).

**Content security policy:** `public_html/.htaccess` allows exactly what each provider documents: Turnstile `challenges.cloudflare.com` (script, frame); reCAPTCHA `www.google.com/recaptcha/` and `www.gstatic.com/recaptcha/` (script), `www.google.com/recaptcha/` and `recaptcha.google.com/recaptcha/` (frame), `www.google.com/recaptcha/` (connect); hCaptcha `hcaptcha.com` and `*.hcaptcha.com` (script, frame, style, connect). All three are listed so a fallback provider needs no file change; only the one being drawn is loaded. The admin area's policy (`public_html/admin/.htaccess`) leaves them out.

**Privacy page:** section 5.1 (`/privacy/#human-check`) names the providers in use and links to their privacy policies, or says none is in use; section 4 says the provider may set its own cookie and section 6 that the providers are US companies. The legal wording still needs the owner's review (#38).

**Database upgrade 0005** (`0005_human_check_settings`, changed in place before it was applied anywhere or pushed): moves an untouched "none" to "auto" (only when the admin change log has no row for that setting, so an admin's or the command line's own choice is kept), updates the description, adds `bot_protection_when_unreachable` ("signin_only"), `bot_protection_timeout_seconds` (5), `human_check_form_ip_per_hour` (30) and the three `no_script_route_*` limits (5, 3, 30), and creates `tblHumanCheckTokens`, `tblHumanCheckState`, `tblNoScriptRequests` (with `emailSent`) and `tblEmailSignInRequests`. "Still the starting value" is compared byte for byte (`CAST(... AS BINARY)`, as in 0004): a stored "NONE", "none " or a description that differs only in capitals or a trailing space is someone's own and is kept. A developer database that applied the earlier version of 0005 must be rebuilt (the installer and the upgrade tool refuse a changed applied file, decision 0036's rule).

**Tests:** `tests/test_human_check.php` (each provider with stand-in replies: success, failure, unreachable, error page, not JSON, missing or bad token, keys absent, wrong host, replayed token, wrong keys, test keys; the widget; the command-line options; comment-proof static checks that every page and route makes the call; the exact CSP; the migration rules), `tests/test_human_check_review_fixes.php` (M1, M2, L1, L2, L3, L5 and the form limit, each shown failing on the code before the fix), `tests/test_no_script_route_review_fixes.php` (the merged review's M1, L1, L3-L6, I2-I5 and 0005: the one sign-in answer, the helper never doing a form's work when the limits say no and giving back an unused email place, the mailbox counting form, the /64 key, the approval time limit and browser names, the broken-keys button, no call to a provider freshly tested "down", 0005's byte-for-byte compare) and `tests/test_human_check_fallbacks.php` (decision 0037: who decides "down", bounded test calls and log rows, only sign-in and only with every provider down, fallback providers, no unconfigured provider; decision 0038: the limits, the keyed email hash, the `<noscript>` button, the sign-in link decisions, the pages' order of checks). No real provider is ever called. `tests/integration/human_check_real_mysql.php` (real database and real HTTP through PHP's built-in server with `curl_init` switched off in it, so it cannot reach a provider): scenarios A-Q as listed in its header, on MySQL 8.0.36 and MariaDB 10.6. `tests/integration/migrations_real_mysql.php` scenario O (0005 on a database at 0004; owner choices kept). Not covered: a real browser with a real provider widget (it would send data to the provider), a real provider's outage, and the providers' real reply to a malformed request.

**Lesson (found by the real-HTTP run, 2026-11-27):** the form rate limit first called `authRecordThenCountLinkRequest()` without loading `fn_api_auth.php`, which the ordinary pages do not load on their own; the request was never recorded, so the limit never bit. Only the real-HTTP scenario L caught it - the unit test used a stand-in counter. When a page relies on a helper that lives in an API-only file, load it where it is used (as `fn_auth.php` does).

## 🔍 Site Polish Check & Template Comments (2026-10-05, #137)

- **`php tools/check_site_polish.php`** - source-only (no database, no web
  server). CI job `site-polish` runs it on every push; exit 1 = a problem.
  Warnings (exit 0) are things only the owner can fix, today the nine
  `[TEMPLATE: ...]` legal placeholders in `terms.php`/`privacy.php`.
- **CDN integrity hashes are verified against the committed copies** in
  `public_html/assets/vendor/` (Bootstrap 5.3.3, jQuery 3.7.1, FontAwesome
  6.5.1, Swagger UI 5.33.0). When you bump a library, update the copy and the
  `integrity="..."` value together; the check fails if they disagree. Never type
  or "remember" a hash: compute it (`openssl dgst -sha384 -binary FILE | openssl
  base64 -A`) or copy it from the project's own published value. A wrong hash
  silently blocks the file in every browser (this is what left the site
  unstyled before #137). FontAwesome has no `integrity` yet - add it once the
  value is confirmed from two sources.
- **Comments in page templates are PHP comments** (`<?php /* ... */ ?>`), not
  HTML `<!-- -->` or JS comments inside inline `<script>` blocks, which ship to
  every visitor's "View source". The check fails on any HTML comment in a
  template. Note that a PHP `//` comment ends at `?>`, so never put `?>` inside one.
- **Bootstrap 5.3 class names:** there is no `text-bg-*-subtle`; use
  `bg-*-subtle text-*-emphasis` (the made-up class rendered white-on-white).
- **CSS grids:** use `repeat(N, minmax(0, 1fr))`, never `repeat(N, 1fr)` - the
  latter lets long labels push columns out of their card (it clipped the QR-type
  grid on every screen size).
- **Page variables:** every page sets `$pageTitle` and `$pageDescription`;
  private, one-time and error pages also set `$pageNoIndex = true` (noindex, no
  canonical). Public pages belong in `public_html/sitemap.xml`.
- **Seeing the real pages in a cloud session:** install MariaDB, load
  `_includes/sql/install.sql` + `seed_data.sql` into a test database, write a
  local-only `_auth_keys/auth_creds.php` (git-ignored), and serve
  `public_html` with `php -S` plus a small router that mimics `.htaccess`
  (clean URLs, API/auth routes, custom 404). jsDelivr/cdnjs may be blocked by
  the container's proxy; route them to the committed vendor copies in
  Playwright. Check widths 320/375/540/768/1024/1366/1920, light and dark.

## ⏱️ Database times are UTC: compare them in SQL (2026-11-28, #158, #130)

The connection sets `time_zone = '+00:00'`, so every `DATETIME` the database writes is UTC. PHP's clock follows the `site_timezone` setting. **Never** read a stored time with `strtotime()` and compare it with `time()`: ask the database (`(`expiresAt` > NOW()) AS `isLive``, `(`lockedUntil` IS NOT NULL AND `lockedUntil` > NOW()) AS `isLocked``) and write future times with `DATE_ADD(NOW(), ...)`. If PHP really must compare (the pricing page does), use a UTC string from `gmdate()`. `tests/test_expiry_clock.php` guards `_functions/`; `tests/integration/site_timezone_real_mysql.php` proves the behaviour in five zones. Session values that PHP both writes and reads (`time()` numbers) are not affected.

**Showing a stored time (#178, 2026-11-28):** use `siteFormatDatabaseTime($stored, 'j M Y')` (`fn_auth.php`, beside the rule above): it reads the value as UTC and writes it in the site's zone (PHP's, set from `site_timezone`; an unknown zone falls back to UTC; anything that is not a real stored date-time shows nothing). The "Saved", "Linked", "Created" and "Last used" dates on `/account/` use it; before, `date(..., strtotime(...))` showed the UTC wall time (with a Tokyo site, 23:30 UTC on 28 November read "28 Nov" instead of "29 Nov"). The admin screens have their own zone setting (`admin_display_timezone`, `adminFormatUtcForDisplay()`). `tests/test_account_ui.php` fails if the account page uses `strtotime()` again.

## 🔢 Dynamic QR: the daily link-check cap, the waiting queue and trusted members (2026-11-29, decisions 0051-0053, #185)

**Where things are.** `_functions/fn_link_checks.php` (settings, the cap, trust, the queue and its cron step); upgrade `0013` (`tblLinkCheckUsage`, `tblLinkCheckQueue`, `tblLinkTrust`); `/admin/trust/` (grant or remove trust, today's use of the cap); Step 12 of `process_email_queue.php` (`linkCheckProcessQueue()`); `tests/test_link_checks.php` and `tests/integration/link_checks_real_mysql.php`.

**The cap (decision 0052).** `urlReputationCheck()` counts every check BEFORE it asks a provider, through a "budget" (`urlReputationBudget()`: the site's `linkCheckBudget()` whenever a database is there; a test's stand-in through `'budget'`; none only with no database at all). One `UPDATE ... SET col = col + 1 WHERE usageDate = ? AND col < ?` and `affected_rows === 1` is the whole guard: the row lock makes requests at the same moment exact (30 processes, a share of 10: exactly 10, proved on a real database). A check no provider answered (an outage) is given back, so a long outage cannot use up the day. Two shares per UTC day: the daily re-check (`occasion` `recheck`) has `link_check_recheck_share_percent` (50%), everything else the rest. **Why a hard split, not one pool:** with one pool, a burst of new destinations before 06:00 would leave the daily re-check nothing (re-checks starve), and a large re-check would make every new destination wait (new links starve); a split guarantees both, at the cost of an unused share not being lent to the other. A re-check that reaches its share stops WITHOUT marking the code checked, so the codes left are the oldest, and first, the next day.

**Waiting (decisions 0052 and 0053).** The hook `dynamicQrCheckDestinationSafety()` now answers `deferred` (202 `LINK_CHECK_QUEUED`, `allowed` false) for "cannot be checked now": the share is used up (`cap_reached`) or an outage. The old fail-open let-through is gone for untrusted members: a caller that does not handle `deferred` refuses (the safe direction). The flows: a new code is saved `unlinked` and queued in ONE transaction (`dynamicQrReserveRow(..., true)`) and nothing is sent to Go2My.Link; a change leaves the checked destination live and queues the new one (`dynamicQrQueueChangeForCheck()`; a newer waiting change supersedes the older, which is never checked); switching OFF never waits; a switch-on waits. A trusted member's destination that the change makes live goes live first and its check is queued as `wentLive = 1`; every live-but-unchecked destination gets its own row, so rotating destinations cannot dodge the check. A trusted member past `link_trust_waiting_max` (20) live-and-waiting rows waits like everyone. An admin lift that cannot be checked goes ahead (a person looked) and queues a live check.

**The queue job.** One run at a time per database (a named lock like the daily job's), the `CUERCODE_SITE_COPY` rule first, live rows first then oldest, 25 a run. Each row: today's destination rules, then the check (occasion `queued`; a deferral stops the run); safe and live -> closed; safe and waiting -> applied under the owner's lock exactly as asked (`dynamicQrApplyChange(..., ['checkedSafety' => ...])`, or a waiting create claimed `unlinked`->`pending` by one statement and made through `dynamicQrCreateOnGo2MyLink()`, the create flow's own Go2My.Link step); harmful and live -> the code is SUSPENDED; harmful or not checkable and waiting -> refused (a waiting create is marked `failed`, `lastSyncError` `link_check_refused`, so it stops counting); the member is emailed each time. A passed check whose change could not be made (Go2My.Link down) keeps `safeAt` and is applied without a new check within 20 hours.

**Trust (decision 0053).** `tblLinkTrust` is keyed by (`subjectType`, `subjectID`) with `source` (`admin` now; `automatic` later, #187) so organisations and earned trust need no new table. Failed links = distinct destinations of the member listed as harmful in `tblLinkSafetyHits` (create, change, queued, recheck; never an admin's restore, never an answer from the record) within the window and after `failuresCountAfter` (set when an admin grants it). The daily job keeps hits for at least the window. The pause is one guarded UPDATE (`status = 'trusted'`) and a `link_trust.pause` audit row in one transaction, then emails. A suspension and an account deletion close the code's (or owner's) waiting rows that did not go live; the deletion also removes the trust row.

**Decision 0051.** `clearOldAbuseReportDetails()` has a second statement: reports with `redirectID IS NULL` lose their personal details `abuse_report_unknown_code_retention_days` (90) after `createdAt`, whatever their status (the report stays open).

**Round twelve, decisions 0056-0059 (#193, #185, 2026-11-29).** *One account cannot use up the day:* `linkCheckBudget()` takes the member (`budgetMember` in the hook's options, set by `dynamicQrSafetyOptions()` and by the queue job for entries not yet live) and counts their own allowance first in `tblLinkCheckMemberUsage` (upgrade 0016; decision 0057: trusted 100, other members 25, visitors 10 stored but unused), answering `member_allowance` when it is used up - then an untrusted member's link waits; a trusted member's goes live first, like the shared cap, within `link_trust_waiting_max` (decision 0061, #196; it waited until then). Checks made straight away stop at `directLimit` (the new-link share less `link_check_queue_reserve_percent`); only occasion `queued` may use the rest. *Changes of a code:* `dynamicQrApplyChange()` is the one place a member's change is limited - `dynamicQrChangeLimitCheck()` (cooling-off, one undo a day; `fn_dynamic_qr_changes.php`, upgrade 0017, decision 0059), then `linkCheckCountCodeChange()` (10 a day), all BEFORE the check, all under the per-person lock; `dynamicQrRecordMemberChange()` writes the history (left address as SHA-256 only) once the change is made or queued. The queue job's apply passes `queuedApply`, which skips the limits, the recording and the M1 supersede (`linkCheckSupersedeWaitingQuietly()`: a direct change replaces older waiting ones). Suspensions, lifts and account deletion never pass through these. *Live links found harmful:* `linkCheckLiveEntryFoundHarmful()` decides under the owner's lock - suspend while the harmful address is still the code's (also saved while switched off) or the newer one is on record as harmful; otherwise flag (`tblLinkReviewFlags`, upgrade 0018), warn and tell the admins (decision 0056). *Queue order:* never-tried first, then longest since tried; an unanswered check does not stop the run until 3 in a row. *Keeping:* finished queue entries go after `link_check_queue_keep_days` (7) and at once for deleted accounts. Tests: sections Q-Y of `tests/integration/link_checks_real_mysql.php`.

**Round fourteen (#196, 2026-11-29).** *One address, one form:* `dynamicQrCanonicalAddress()` (`fn_redirects.php`) is the only way two destinations are compared or fingerprinted - `dynamicQrSameAddress()` and `dynamicQrAddressFingerprint()` wrap it. It is never stored as the destination or sent to Go2My.Link (that stays the validated, encoded spelling). Query strings are kept as they are (decision 0063); do not sort parameters or read "+" as a space. The undo history looks up both the canonical and the exact-text fingerprint (rows written before #196 hold the exact one; they age out in 31 days). `tblLinkSafetyHits.canonicalHash` (upgrade 0020) cannot be filled by an upgrade (SQL cannot work out the canonical form), so `urlReputationOlderHitFor()` compares the few unexpired older rows in PHP; answers expire within a day, so this finds nothing soon after deploy. The decision 0049 short-link refusal keeps its own, stricter `dynamicQrPathForMatching()` (case-insensitive, decodes every %XX) on purpose. *Replacements:* `linkCheckReplacementNow()` checks the newer address (occasion `queued`, no `budgetMember`) unless the code's last verdict was "safe" with nothing waiting for it. *Failed changes:* `dynamicQrApplyChange()` gives the daily change count back in a `finally` unless the change was made, accepted to wait, or reached (or may have reached) Go2My.Link. *Decision 0061:* `member_allowance` no longer stops a trusted member's live-first; `linkTrustMayGoLiveFirst()` read under the per-person lock is the bound.

**Round sixteen (#203, 2026-11-30).** *Decision 0067, one member's draw on the shared checks:* a link that goes live before its check costs a check from the SHARED share later (live links go first in the queue and are checked without `budgetMember`), so `linkTrustMayGoLiveFirst()` alone (at most 20 live and waiting AT ONCE) never bounded a day: the queue clears them and the member makes more. `linkTrustTakeLiveFirstPlace()` (`fn_link_checks.php`), called under the per-person lock by `dynamicQrReserveRow()` (after the plan-limit check) and `dynamicQrApplyChange()`, now COUNTS every go-live-first link: against the member's own daily `checks` while they last (this covers the shared cap and outage cases, where `linkCheckBudget()` had given the member's check back and nothing was counted), then against `tblLinkCheckMemberUsage.extraLiveFirst` (upgrade 0021) up to `link_trust_extra_live_per_day` (20, 0 = none); past both it waits (`live_first_used`). Each count is one conditional `UPDATE` on the database's day; `linkTrustGiveBackLiveFirstPlace()` gives it back on THAT day when nothing went live (a create the link service refused, a change refused or not saved; one that reached or may have reached Go2My.Link stays counted - the same rule as the change count, #196 L2). The queue job never calls it, so its retries count nothing. **The bound, per trusted member per UTC day, on the new-link share:** at most A (own allowance: every check made for them, each waiting link checked for them, each link that went live first within it) + E (extra go-live-first links) + W (live links still waiting from earlier days, the at-once limit) + R (replacement checks, `linkCheckReplacementNow()`: at most one per live link of theirs found harmful, and normally it takes the place of the newer link's own waiting check). Defaults: 100 + 20 + 20 + R. The daily re-check uses its own share (once per code a day). Before upgrade 0021 a trusted member past their allowance waits (nothing uncounted goes live). Tests: section Z5 of `tests/integration/link_checks_real_mysql.php` (12 checks fail on c41df6a: there all 10 of a 1-check member's links went live and drew 10 shared checks). *Two forms of "the same address" (L1):* `dynamicQrCanonicalAddress()` stays the STRICT form, used only by the undo limit (decision 0059), where a looser form would call a real change an undo. `dynamicQrHarmfulPageAddress()` (`fn_redirects.php`) is the LOOSER "same harmful page" form, built on it: repeated slashes merged, an IPv6 address in RFC 5952 spelling (worked out from the 16 bytes by `dynamicQrStandardIpv6()`, not `inet_ntop()`, so it is the same on every system), and %XX in the path decoded completely (also %2F and %252F, as Google decodes before it matches) then written back one way; query, scheme and port unchanged. It is used for the record of harmful answers (`tblLinkSafetyHits.pageHash`, upgrade 0022), "was the harmful address replaced?" (`linkCheckLiveEntryFoundHarmful()`), `linkCheckWaitingEntriesTo()` and the failed-link count. Neither form is ever sent: Go2My.Link gets the validated, encoded spelling. Upgrades cannot compute it, so `urlReputationFillPageHashes()` fills older rows when needed - all unexpired rows before a look-up, a member's rows in the window before their failures are counted (I2: one address recorded under two fingerprints used to count twice) - batch after batch until none is left (I1: the older-row scan stopped at the newest 500; the pre-0022 scan now pages by `hitID` too). Not merged on purpose: http/https (I5; http destinations are off by default) and the query. Tests: section Z6 (6 checks fail on d3a3dc4) and `tests/test_round16_review_fixes.php`. *A code's verdict is about its current address (I3):* `dynamicQrNoteSafety()` takes the destination the code had when it was checked and writes only `WHERE destinationURL = ?` (the queue job's check of an earlier live address, the daily re-check and a lift can finish after the member changed the code). `linkCheckReplacementNow()`'s "already passed" short-cut uses `linkCheckCodeCheckedSafeSinceChange()`: verdict "safe", for that address, with `safetyCheckedAt >= destinationUpdatedAt` (both UTC; the change path notes its verdict after its `UPDATE`, so the same second counts). Tests: section Z7 (2 checks fail on ec88732). *What decision 0066 item 4 leaves out (I4; the decision record is not edited):* a change ACCEPTED TO WAIT for its check stays counted against the code's daily changes (and in the undo history) even when the queue job later refuses it - harmful, no longer allowed, the account suspended or deleted, or replaced by a newer change. It was counted when the member asked for it and nothing gives it back; only a change refused or failed in the request itself is given back (`linkCheckUncountCodeChange()`). Likewise a go-live-first place (decision 0067) stays counted when that live link is later found harmful: it did go live.

**Round eighteen (#203, 2026-11-30).** *A go-live-first count after a database fault (Low 2):* the rule is "a place stays counted exactly when a shared check will be, or was, spent for it". (a) `linkTrustTakeLiveFirstPlace()` reads "extra links used" through `linkTrustExtraLiveUsed()`, which never throws: after the conditional `UPDATE` has counted, a failed read must not turn the answer into "wait" (unreadable = all used, for the message only). (b) `dynamicQrReserveRow()` calls `linkTrustTakeLiveFirstPlace()` AFTER `begin_transaction()`, so the count, the row and its queue entry commit or roll back together; it has no give-back of its own (the old `finally` give-back was a second write that the same fault usually stopped, and it also gave back a place whose live check was already committed when only the read-back failed). A clash on the short code rolls back and counts again on the next try. (c) `dynamicQrCancelLiveFirstCheck()` returns whether it closed a waiting check, and the create gives the place back only then. Still possible, and logged: the give-back statement itself failing after a refused create or change (one place stays counted that day, the safe direction). Tests: Z5 forced-failure checks (triggers on `tblLinkCheckQueue` and `tblLinkCheckMemberUsage`) and `tests/test_round18_review_fixes.php` (a stand-in database refusing the read-back).

*Accepted trade-off: the "same harmful page" form can merge two different pages (Low 3).* `dynamicQrHarmfulPageAddress()` decodes %XX in the path completely, so `https://gitlab.example/group%2Fproj`, `.../group%252Fproj` and `.../group/proj` all become `https://gitlab.example/group/proj` (measured on 2026-11-30). That matches Google's own matching, which decodes before it compares, and it is what catches a harmful page re-sent with `%2F` instead of `/`. But some sites serve DIFFERENT pages at those addresses (GitLab, for example, takes `group%2Fproj` as one project name in some of its addresses). Kept on purpose, not changed, because every effect is in the safe direction or small: (1) while a harmful answer for one of them is on record (until Google's own expiry time for it), the other is refused at once without a check, and that refusal is NOT counted as another failed link (answers from the record never are); (2) two such harmful pages of one member count as ONE failed link; (3) replacing a harmful address with its other spelling is not a "replacement", so the code is suspended rather than the member flagged (decision 0056). Undoing it would mean keeping `%2F` encoded, which lets the harmful page back in under that spelling. The undo limit (decision 0059) is not affected: it uses the strict `dynamicQrCanonicalAddress()`, which keeps `%2F` and `%252F` as they are (measured).

## 🔳 QR drawing: solid corner markers, SVG background, framed SVG size, logo size (#194, 2026-11-29)

**The rule.** Only round or dotted modules use CueRCode's writers (`qrFinderShapesNeeded()`); everything else keeps the library's own writer, byte for byte. `buildQROptions()` then returns a `CueRCodeQROptions` naming one of the subclasses in `fn_qr_finder_shapes_classes.php`, and every renderer must be made with `qrCodeRendererFor($options)` (the library picks its writer from `outputType` only, so a plain `new QRCode()` would ignore ours). Never edit `_libraries/`.

**Measured, not guessed.** Two readers (zxing-cpp and OpenCV, in a scratch virtual environment, never in the repository), PNG directly, SVG through resvg, PDF through MuPDF, each picture at 8 sizes (a code passes when each reader reads it at 7 or more; OpenCV misses one size now and then even on plain codes). OpenCV does not read finder corners rounder than 0.75 of a module, full circles or diamond centres at every size - hence `qrFinderShapeChoice()`. A logo with its white space must cover at most 39% of the width (`qrLogoDrawnSize()`). Re-measure before changing any of these numbers; `tests/test_qr_drawing.php` guards them without the readers.

## 🧹 Round-thirteen fixes: stored logos, never-made codes, real PDFs (#195, 2026-11-29)

- **Never keep an uploaded logo in a record.** The generator's customisation carries an upload twice (`logo` as a data address and `logo_data`). Anything that stores or logs a customisation goes through `qrOptionsForStorage()` (`fn_qr_generate.php`), which keeps only `"logo": "upload"`. A dynamic code's kept style (`styleJSON`) is the one deliberate exception (decision 0054) and is removed at deletion and when the code is never made.
- **The library picks its writer from `outputType`, never from `outputInterface`** (it reads `outputInterface` only for `custom`). A `null` outputType silently means SVG: that is how every "PDF" was SVG text. `mapOutputFormat()` must give every format its outputType; CueRCode's own writers go through `qrCodeRendererFor()`.
- **A PDF is drawn in one of two ways** (`generateQRCode()` and the PATCH re-render): shapes (vector) unless `qrPdfNeedsPicture()` - a logo, a frame or a see-through background - when the same PNG as the preview is drawn first and put on a page of its size by `qrPdfFromPicture()` (since #197 FPDF reads it from memory through `CueRCodeFpdf::cuercodeImagePng()`, so no temporary file exists, and the picture is drawn at most 2,000 pixels wide). PDFs travel as `data:application/pdf;base64,` (JSON cannot carry binary); bulk ZIPs and stored files hold the raw bytes. The print layouts (`pdf_layout` other than standard) are drawn from `qrPrintLayoutCustomization()` and say what they left out in `notes`.
- **Locks: count and record inside.** A per-person limit is counted AND the thing counted is recorded before the lock is let go (L3, as F-023). "Missing table or column" is decided only from errors 1054/1146 (L4, as F-051); a failed account read is "could not tell", never "may not act" (L6, `dynamicQrReadAccount()`).
- **Readability numbers were measured** with zxing-cpp and OpenCV in a scratch environment (never in the repository): dynamic-code colours at least 4.5 to 1, round or dotted modules with a logo at least 150 pixels. OpenCV misses some codes in pictures of 1000 pixels and more, black ones included: treat that as the reader, not the style.

## 🧠 Round-fifteen fixes: memory, the data download, PATCH layouts (#197, #162, 2026-11-30)

- **Measure memory where GD's memory counts.** PHP's `memory_limit` counts GD's pictures only when GD is built into PHP ("bundled", `gd_info()['GD Version']`, as in the official Docker images). Homebrew's PHP uses a separate GD, so a local run under 128 MB can pass while the same request fails on a bundled build. A GD truecolour picture costs 4 bytes a pixel (a 4,000-pixel square is 64 MB), and loading a PNG briefly costs about twice that. Check memory work in a bundled-GD container as well as locally.
- **Large PDFs (M1).** A PDF that needs a picture draws it at most `CUERCODE_QR_PDF_PICTURE_MAX_PX` (2,000) pixels wide (`qrPdfPicturePlan()`); the page keeps the size asked for and enlarges the picture. Round or dotted modules no longer use the library's ten-times canvas when it would be wider than `CUERCODE_QR_UPSCALE_MAX_SIDE` (4,000) pixels (`qrCircleUpscaleFits()`): at 1,500 pixels with a long address it needed about 1 GB. A 4,000-pixel PDF with a 3,000-pixel logo, a frame, a see-through background and round modules now fits in 128 MB with bundled GD. **Known limit:** a logo of 4,096 x 4,096 pixels (the upload limit) cannot even be loaded within 128 MB on a bundled-GD PHP (loading alone is about 128 MB), and plain PNGs near 4,000 pixels use 110-160 MB there; both are older than this round and are recorded for the owner.
- **Temporary files and fatal errors.** A `finally` block does not run after a fatal error (out of memory, for example); shutdown functions do. Any temporary file a request makes is registered with `qrDeleteTempFileAtShutdown()` (`fn_qr_logo.php`; used for uploaded logos and the bulk ZIP).
- **The data download is written a piece at a time (M2).** `accountExportWrite()` (`fn_api_account.php`) gathers the small parts with `accountExportParts()`, then writes each dynamic code as it is read (`dynamicQrMemberExportCodesEach()`) and each uploaded logo once at the end (`uploaded_logos`, named in the style by `logo_data_ref`, the picture's SHA-256). Both the API's JSON answer and `/account/export/` use it; an XML answer is still built in one piece. Memory stays about one style's size: 19 MB for 1,000 codes and 40 logos of 2.7 MB in the integration test.
- **PATCH draws a PDF in the Standard layout only**, so it records Standard and says so in `data.notes` (`qrPatchDrawnLayout()`); a non-PDF format keeps no `pdf_layout`.
- **The generator without JavaScript (#198).** Every option control carries `form="qr-form"` (the form itself holds only the content fields). A control that only works through a script gets class `cuercode-needs-js`; its no-JavaScript stand-in goes in `<noscript>` with the SAME name and AFTER the script's own field, because PHP keeps the last value of a repeated name. `cuercode-head.js` adds `cuercode-js` to `<html>`, and `cuercode.css` shows the stand-ins only without it. A new option needs: the control with `form="qr-form"`, a no-JavaScript stand-in if it is a script-only picker, the mapping in `noScriptGeneratorRawCustomization()` and the API field; `tests/test_generator_no_script.php` checks the first three.
- **The no-JavaScript form uses the API's checks (L2).** `noScriptGeneratorRawCustomization()` maps the form's older field names to the API's and `qrPrepareCustomization()` runs the same steps as POST /generate (preset, SVG logo screen, `validateCustomization()`). Add a new generator option to both the form mapping and the API, never to one.
- **Code-scanner alerts (#162).** Never let a browser script take an address to load (a script or a picture) from the page: the page names the thing ("turnstile", "avatar") and the script keeps the address. `tests/test_scanner_alerts.php` checks the human-check script's three addresses match `humanCheckProviders()`. Check a file's ending with a pattern anchored to the end (`/\.json$/i`), never `lastIndexOf() === length - N`.

## 🫥 See-through colours are refused: a safety exception to the v1 promise (decision 0065, #197, 2026-11-30)

**What.** A colour with a see-through part - an 8-digit colour such as `#00000000` or `#1a237e80` - is refused for the code (`fg_color`), its background (`bg_color`), its corner markers (`marker_color`) and its frame (`frame_color`), with `400 INVALID_CUSTOMIZATION` and a plain message. A fully solid 8-digit colour (ending `ff`, such as `#000000ff`) and the 3- and 6-digit forms are still accepted, and a see-through background is still its own choice (`transparent`). Introduced in `bf09f8e` (#195 L2).

**Why it is an exception.** The API's versioning policy (openapi.json, "Versioning & Deprecation Policy") promises not to tighten validation within v1, and v1 used to accept these colours. The owner chose to keep refusing them (decision 0065: "Keep refusing", noted here so it can be reverted) because they are unsafe: the contrast rules read only the red, green and blue parts, so `#00000000` passed every check, and the SVG writer used it as given, drawing a code nobody can see (neither zxing-cpp nor OpenCV read it). The raster writers drop the see-through part, so PNG, JPEG, GIF and WebP were not affected.

**Which code does it.** The loop at the top of `validateCustomization()` and the helper `qrColourIsSeeThrough()`, both in `web/CueRCode.net/_functions/fn_api_generate.php`. Every route that checks a customisation goes through `validateCustomization()`: `POST /generate` and the generator's no-JavaScript form (both through `qrPrepareCustomization()`), `POST /preview`, `PATCH /qrcodes/{uuid}`, bulk generation and a dynamic code's kept style. The rule is described in openapi.json (the `fg_color`, `bg_color`, `marker_color` and `frame_color` descriptions: "Colours must be solid") and tested by section L2 of `tests/test_round13_review_fixes.php` and one check in `tests/test_round15_review_fixes.php` ("a see-through colour from the form is refused").

**How to revert (only after a new owner decision that names 0065 as superseded).**
1. Remove the see-through loop at the top of `validateCustomization()`, and `qrColourIsSeeThrough()` if nothing else uses it.
2. Restore the openapi.json colour descriptions to say 8-digit colours are accepted.
3. Change section L2 of `tests/test_round13_review_fixes.php` and the round-fifteen check to expect acceptance.
4. Stop the invisible SVG another way, or the original fault returns: for example drop the see-through part in the SVG writer as the raster writers do, and add a test that decodes the SVG.
5. Note it in the changelog as the end of the exception.

## 📄 Dynamic QR: wording that follows the switch (2026-11-29, WP4i #171)

Decisions 0022 and 0028: dynamic codes are described as available only while `dynamic_qr_enabled` is on. Every place reads the same switch, `dynamicQrMasterSwitchOn()`, on every request (never cached): the pricing allow-list (`pricingDynamicQrSwitchedOn()` in `fn_pricing.php` flips `dynamic_qr` and `dynamic_codes` to `available`), `terms.php` (`$termsDynamicOn`, section 4.2), `privacy.php` (`$privacyDynamicOn`, section 5.4), and the developer recipes, home and integrations pages (`$developersDynamicOn`). A new page or document that describes dynamic codes must do the same. The plan descriptions are admin data (decision 0022's "coming soon" marks were written by upgrade 0004 and are never overwritten): when dynamic codes are switched on, a Global Admin edits the Pro and Business descriptions on `/admin/plans/`. `tests/test_dynamic_qr_documents.php` also fails when `docs/INSTALL.md` does not name every upgrade file.

## 🎨 Dynamic QR: the kept picture style (2026-11-29, decision 0054, #167)

**Where things are.** `_functions/fn_dynamic_qr_style.php`: `dynamicQrStyleCheck($raw, $format)` (the one check, used on write AND read), `dynamicQrStyleUnreadableChoice()` (the measured scannability rules), `dynamicQrStyleCustomization()` (a later picture's settings from the kept text; falls back to plain with a reason), `dynamicQrStyleTextOf()`, `dynamicQrStyleForExport()`, `dynamicQrStyleFromPostedText()` (the generator page's `style_json`). The style is saved by `dynamicQrReserveRow()` (`styleJSON`, upgrade 0015), passed in as `createDynamicRedirectForOwner()`'s `options['style']` AFTER the caller checked it (member page create, `handleGenerateDynamic()`), so a refused style never takes a place. `dynamicQrDrawPictureForOwner()` always draws from the kept style. Deletion nulls it (`dynamicQrMarkOwnerErased()`); the export adds `style`.

**Why these rules.** Decoding the engine's own output with zxing-cpp and OpenCV (scratch venv, not in the repository): round/dot modules with any non-square `marker_border` or `marker_center` draw the finder patterns as separate dots (unreadable, PNG and SVG); logos at 35%+ failed both readers in PNG, 30% with dots failed one, 25% passed everywhere; light-on-dark and no quiet zone failed OpenCV. Grey at 3:1 decoded with both. Render SVG in a real browser for such checks: MuPDF mis-draws the banner-top frame's nested SVG, which looked like a failure but is not one in Edge. The ordinary generator still allows all of these (not changed here; the dotted corner markers and large logos affect ordinary codes too).

## 🗑️ Dynamic QR: deleting an account (2026-11-29, decision 0050, #184)

**What the member chooses.** One choice for all their codes: `switch_off` (default), `keep_30_days`, `keep_90_days`, `keep_1_year` (a calendar year), `keep_forever` (`CUERCODE_ERASURE_DYNAMIC_CHOICES`, `fn_dynamic_qr_member.php`). The account page shows it as radio buttons only when the member has codes; `POST /api/v1/account/erase` takes it as the optional `dynamic_codes` field (400 `INVALID_DYNAMIC_CODES_CHOICE` for anything else, checked before the password).

**Order in `eraseUserAccount()`** (a source test checks it): choice → password → the member's per-person lock is ALWAYS taken (429 `DYNAMIC_LOCK_BUSY`; held until the transaction ends, in a `finally`) → count the codes (`dynamicQrCountHeldCodes()`; unreadable = refuse; before upgrade 0007 it is 0, so deletion works on a database with any upgrade missing, #190 Low 1) → with codes, upgrade 0011 must be applied (503 `UPGRADE_WAITING`) → in the ONE transaction, `dynamicQrMarkOwnerErased()` (times, choice, earlier destination removed, pictures set aside) → after commit, for `switch_off`, `dynamicQrApplyErasureSwitchOffs()` for at most 3 codes, stopping at the first failure, inside its own try (it can never fail the erasure).

**Switching off** (`dynamicQrApplyErasureSwitchOffs()`, also Step 11 of `_includes/cron/process_email_queue.php`): due codes, 25 a run, each under its owner's lock (`dynamicQrErasureActionFor()`): working or held-and-proved → Go2My.Link points at `/unavailable/` FIRST (confirmed by the answer or a look-up; "no such link" counts as done), then `isActive = 0`, `disabledReason = 'owner'` (an `abuse`/`admin` reason is kept), `erasureSwitchedOffAt`, and the destination removed; suspended → nothing sent (the takedown already points it at the neutral page), marked off so a later lift keeps it off, destination kept with the abuse record; never made → marked off; being set up → not picked (the tidy step settles it first, then the next run switches it off); held and not proved ours → never sent, counted for an admin. A command-line run calls Go2My.Link only with `CUERCODE_SITE_COPY` declared; codes that need no call are still done.

**Nothing lands after the deletion (round-eleven review, Medium 1, #190).** A request reads the account BEFORE it takes the lock, so it may have waited for the lock while the account was being deleted. So every step that makes or changes a code reads the account again INSIDE the lock (`dynamicQrOwnerMayActNow()`: active, email confirmed) and refuses with 403 when it no longer may: `dynamicQrReserveRow()` (a create), `dynamicQrApplyChange()` (an owner's change, and a waiting change the queue job applies; it also refuses a code with `ownerErasedAt`, via `dynamicQrErasureStateOf()`), `linkCheckApplyWaitingCreate()` (a waiting new code; its claim also needs `ownerErasedAt IS NULL`) and `dynamicQrDrawPicture()` (now under the lock too). Steps that are not the owner's own act on the deletion record instead: the tidy step settles a due code of a departed owner, or a code whose owner may no longer make codes (account suspended, email not confirmed), at the neutral page and switched off; a lift of a due code leaves it off and removes its destination. The race itself is section R of `tests/integration/dynamic_qr_real_mysql.php` (real processes: a first create waiting for the lock while the account is deleted; failed before the fix) and section O of `link_checks_real_mysql.php`.

**Round-eleven Lows (#190).** The switch-off step takes codes never tried first, then those tried longest ago (`erasureSwitchOffTriedAt`, upgrade 0014, noted by `dynamicQrNoteErasureTried()`), so refused codes cannot block the rest. Overdue codes (more than an hour) are listed in the daily email by `dynamicQrMonitorErasureSection()`. `dynamicQrMarkOwnerErased()` makes a code due NOW (by `UTC_TIMESTAMP()`, the database clock) for "switch off", and whatever the choice for a code its owner had switched off or that was never made or still waiting (nothing to keep working, so its destination goes, privacy 7.2); the at-once switch-off therefore runs for every choice. "Make a new picture" is limited by `CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT` (30, counted from the activity log's `dynamic_code_picture` rows of the member's codes); `dynamicQrRemovePictureFiles()` removes the file of a set-aside picture (only inside `_uploads/qrcodes/`) when a new picture replaces it and, via `dynamicQrRemoveOwnerPictureFiles()`, after a deletion. Calls made while the member waits stop after `CUERCODE_DYNAMIC_MEMBER_TIME_BUDGET` (8) seconds.

**Kept codes.** Nothing changes for scans: the daily link-safety re-check and the comparison still cover them, they can be reported (`/report/` finds them by short code) and suspended. `dynamicQrAccountEmail()` returns '' for a deleted account, so no notice goes to the `@deleted.invalid` placeholder. Nobody can change them (the account has no sessions or keys).

**What is kept.** On a kept code: the short address and the destination (needed to forward). On a switched-off code: nothing beyond the row's dates and the owner's anonymous number. On a suspended code: its destination, with the suspension. Activity-log entries about earlier changes (which can hold old destinations) follow the log's own rules (decision 0043). The hand-run purge must skip accounts that still have dynamic codes (runbook above).

**Tests.** `tests/test_account_erasure_dynamic.php`; sections P and R of `tests/integration/dynamic_qr_real_mysql.php`; `tests/integration/account_erasure_upgrades_real_mysql.php` (deletion with every prefix of the upgrades, and every "all but one" set the site can be in, #190 Low 1).

## 🔗 Dynamic QR: the member screens (2026-11-29, WP4d #167)

**Where things are.** The page is `public_html/account/dynamic-codes/index.php`; its engine is `_functions/fn_dynamic_qr_member.php` (`dynamicQrMemberAction()` for the form posts, `dynamicQrMemberListCodes()`, `dynamicQrMemberAvailability()`, `dynamicQrMemberStateFacts()` for the plain words, `dynamicQrDrawPictureForOwner()`, `dynamicQrRefreshScanTotals()`, `dynamicQrNoteScanTotal()`). The generator's option is a card in `public_html/index.php` (`$generatorDynamic`); the account page's link is `$showDynamicCodesLink`.

**Rules.** The page never writes a code itself: create and change go through `createDynamicRedirectForOwner()` and `dynamicQrChangeForOwner()` (a source test checks it), so every API rule applies unchanged (owner first with the same 404, confirmed email, master switch, plan and limit under the per-person lock, destination and link-safety checks, suspended codes refused). Pictures are drawn only by `dynamicQrDrawPicture()` (`fn_api_redirects.php`), shared with POST `/generate`: a working code only, the payload permission granted and taken back in a `finally`, and an earlier picture set aside. `/account/qr-preview/` now uses `dynamicQrImageGate()` for any picture `dynamicQrPictureNeedsGate()` says is a dynamic code's. The CSRF token is checked before any action and the check fails closed.

**Scan totals** (decision 0033) live in `scanTotal`/`scanTotalAt` (upgrade 0010). They are filled by the member's "Update scan totals" (25 at most, skipping those counted in the last `CUERCODE_DYNAMIC_SCAN_FRESH_MINUTES`, stopping at the first unanswered) and by the daily comparison (`dynamicQrCompareWithGo2MyLink()`). A page view never calls Go2My.Link, so the page is never slow when Go2My.Link is down. `hitCount` stays unused (lead choice L4).

**Upgrade checks.** `dynamicQrUpgradeColumnsReady()` (in `fn_api_redirects.php` since #190, with `dynamicQrUpgradeColumnsMissing()` for "confirmed not added yet") is the one helper for "have these columns been added yet"; new upgrades should use it rather than another copy of the 0008/0009 functions.

**Tests.** `tests/test_dynamic_qr_member.php`; section O of `tests/integration/dynamic_qr_real_mysql.php` (child mode `--render-page` renders any real page as a signed-in member).

## 🧭 Destinations, Go2My.Link answers and the dynamic scope: lessons from round seven and the third Codex review (2026-11-28, #182, #166)

- **Never run `FILTER_SANITIZE_URL` over a website name.** It deletes every non-English byte and every space, so `bücher.de` became `bcher.de` (someone else's site). `go2mylinkEncodeDestination()` now encodes and filters only the part after the name; `validateRedirectDestination()` step c2 refuses a name or port that `parse_url()` would read differently from what was typed (`parse_url('https://ex.com:8ä0/')` gives port 8).
- **Host comparisons drop one trailing dot first** (`qrmy.link.` is `qrmy.link` to a browser): step c3 of the validator and `go2mylinkHostOf()`. Number-style names (`2130706433`, `0x7f000001`, `127.1`, `0177.0.0.1`) and internal names are refused (step d2); the name-ending list is ONE constant, `CUERCODE_REDIRECT_PRIVATE_HOST_SUFFIXES`, shared with the admin address rule.
- **What proves "nothing was done" on Go2My.Link:** only its own pre-work answers. A 503 counts as definitive only when it is exactly its "API switched off" envelope (`go2mylinkIsApiOffReply()`); a look-up's "not found" after a lost create does not prove the first request did nothing, so a refused retry leaves the code pending; and a found link is ours only when the look-up returns our QR id (`link_not_proven` until Go2My.Link issue #276 adds it). A code being unique in `tblQRRedirects` proves nothing about Go2My.Link.
- **After Go2My.Link confirmed a change, a failed save here is marked**, never reported as done: `lastSyncError = local_save_failed` (`CUERCODE_DYNAMIC_OUT_OF_STEP`), the target in the activity log (`dynamic_code_out_of_step`), 503 `CHANGE_NOT_SAVED`, and a line in the daily report.
- **The switch-on check compares a fingerprint** of the watched settings taken when "Test connection" started (`adminSettingsDynamicWatchedFingerprint()`, kept in the result row's `changesJSON`), because a setting saved during the test is written before the result row.
- **Decision 0047:** `CUERCODE_API_KEY_DYNAMIC_SCOPE` (`dynamic`) is needed by API keys for `dynamic_url` creates (with `generate`) and for PATCH `.../destination`; `apiKeyAllowsDynamicCodes()` lets website sessions through. MySQL `GET_LOCK()` is re-entrant for the same connection, so a test that suspends a code from inside the owner's own request (same connection) gets the lock at once; real requests use separate connections.

## 🛡️ Link safety, reports and takedowns: lessons from the eighth and ninth reviews (2026-11-29, #183)

- **No check is never a let-through.** `urlReputationReasonRefuses()` decides: no usable key, an unreadable key, a key Google refuses and an address Google refuses (any 4xx other than 401/403/429 is `bad_request`) REFUSE (503 `LINK_SAFETY_UNAVAILABLE`, 422 `DESTINATION_NOT_CHECKABLE`); only an outage lets a destination through. `urlReputationReasonIsOutage()` is the separate list the daily re-check stops early on, so a few refused addresses cannot stop the run. Destinations hold only RFC 3986 characters after the name (validator step b3).
- **Counting reports:** only a real pass of the human check counts (`abuseReportCheckOutcome()`; decision 0048: "off" stores and emails but never counts, and dynamic codes cannot be switched on without the check). All counting goes through `abuseReportEvaluate()`, which ignores reports up to `tblQRRedirects.reportsCountAfterID` (set by a lift, upgrade 0009). A lift takes its report number BEFORE calling Go2My.Link (the newest the admin's screen showed, `seen_report`), dismisses only up to it, and counts again afterwards.
- **A held link is changed only when proved ours** (round nine): `dynamicQrRemoteLinkIsOurs()` - `active`, or `unconfirmed` with a reason in `CUERCODE_DYNAMIC_QR_PROVED_HELD_REASONS`. Every other held row is suspended here, left out of the every-minute retries and flagged with `dynamicQrHeldLinkNote()`. A failed takedown on a held row does not overwrite its `lastSyncError`, because that reason decides whether it is ours.
- **Out of step** now has two markers, `local_save_failed` and `change_unconfirmed` (`dynamicQrRowIsOutOfStep()`): the planner's `forceRemote` sends even an "unchanged" request, a definite refusal never clears the marker, and the daily re-check also checks the target kept in the activity log (`dynamicQrOutOfStepTarget()`).
- **Refused short links (decision 0049)** are one Global Admin list, `dynamic_refused_link_hosts` (seeded by 0009, fallback `CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS`, the two must stay identical - a test compares them). Entries are tidied by `dynamicQrParseRefusedHostList()`; a name/path entry is compared with `dynamicQrPathForMatching()` (decoded once, lower case, slashes and dot segments resolved). The server never follows a destination.
- **Batches must not starve:** the daily re-check loops (`dynamicQrRecheckAllDue()`, 15-minute limit), the comparison orders by `monitorComparedAt`, takedown retries by `suspensionTriedAt`, and every job lock that one database server shares folds the database name in (`CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL`, like the email queue's). The per-person dynamic-code lock (`cuercode_dynamic:<userID>`) still does not: across alpha, beta and live it can only make a request wait, never mix up data.
- **Tests that suspend codes give them their own websites** (`bob-e.example`): since Low 1 an owner with a suspended code cannot use the same website again, and everything else in the scripts uses `example.com`.

## 📊 The daily monitoring email (2026-11-28, WP4g #170)

**Where things are.** `_functions/fn_dynamic_qr_monitor.php`: `dynamicQrCompareWithGo2MyLink()` (looks up every `syncState = 'active'` code, suspended ones included, at most 500 a run, after the cron copy check; stops after 3 unanswered look-ups in a row; the expected target is `dynamicQrExpectedRemote()`: the neutral page while suspended or switched off, otherwise the destination), `dynamicQrMonitorReport()` (seven sections from the last 24 hours, each at most 50 lines), `dynamicQrMonitorRecipients()` (active Global Admins plus the abuse mailbox, each once) and `dynamicQrMonitorSend()`. Steps 6 and 7 of `_includes/cron/dynamic_qr_daily.php`.

**Rules.** At most one email per 20 hours through `humanCheckStateLogDue('log:dynamic_qr_daily_email', 72000)` (one statement, so two runs at once cannot both send; `--force` skips it). Every destination in the email goes through `dynamicQrDefangUrl()`; owners appear as account numbers. A suspended code whose Go2My.Link link points elsewhere gets `suspensionAppliedAt = NULL`, so step 10 of the email job sends the takedown again. The scan totals are Go2My.Link's `click_count` (all time; decision 0033, totals only).

**Tests.** `tests/test_dynamic_qr_monitor.php`; section L of `tests/integration/dynamic_qr_abuse_real_mysql.php`.

## 📣 Abuse reports and the takedown runbook (2026-11-28, WP4f #169)

**Where things are.** `_functions/fn_abuse_reports.php` (the form's checks `abuseReportCheckInput()`, the fingerprints `abuseReporterAddressHash()` and `abuseReporterNetworkHash()`, the rule `abuseReportShouldSuspend()`, `abuseReportSubmit()`, `abuseReportNotify()`, the admin lists and `abuseReportSetStatus()`); `dynamicQrRestore()` in `fn_dynamic_qr_takedown.php`; pages `public_html/report/`, `public_html/admin/abuse/`, `public_html/unavailable/`.

**One answer.** `/report/` checks the token and the shapes, then the per-address limit (`abuseReportRateAllowed()`, the shared record-then-count helper, endpoint `abuse_report`), then the human check, and only then stores. The page never reads what `abuseReportSubmit()` returns, shows one thank-you, and pads every POST to 0.4 seconds. A suspension caused by a report uses `applyNow => false` (the minute cron step tells Go2My.Link), so its timing is the same. No activity-log row is written for a report (it would keep the reporter's address); the rate log keeps the counting address as for every other form.

**Counting.** `countedForSuspension = 1` only when `humanCheckVerifyRequest()` passed or answered "off". The count is over the window, `status <> 'dismissed'`: distinct `reporterAddressHash` (IPv6 /64) AND distinct `reporterNetworkHash` (IPv4 /24, IPv6 /48) must both reach the setting. A suspended code is not re-suspended.

**Lifting (`dynamicQrRestore()`).** Global Admin re-checked from the database, a one-line reason, the owner's lock; the target is the destination if the owner had the code on (otherwise the neutral page); the destination goes through the hook (`restore`); Go2My.Link first (confirmed); then in one transaction the suspension cleared, open reports dismissed with `handledAt`, `dynamic_code.restore` in the admin change log. A failure after Go2My.Link changed sends the takedown again.

**Takedown runbook (what an admin does; the promise is "We act on reports within one working day", decision 0034).**
1. A report arrives by email at the abuse mailbox and on `/admin/abuse/`. Treat every destination as dangerous: do not open it on an unprotected computer; use a separate, disposable browser or an online URL scanner.
2. Within one working day, decide. Harmful: **Suspend this code** with a reason (its open reports become "dealt with"). Its owner may have changed the address since it was reported: press **Show its reported addresses first**, and untick one that is harmless. Not harmful: mark the report **Dismissed**. Unsure: mark it **Being looked at**, and decide later the same day.
3. A code suspended automatically (3 people, or a Web Risk listing) needs a person too: read the reports; if it was a mistake, **Lift this suspension** with a reason (the destination is checked again; a destination Web Risk still lists cannot be lifted). If only one of the reported addresses is harmless, dismiss the reports about it: it is then not blocked any more. A harmful one marked "not blocked": **Block this address too**. When the owner appeals, look at "Reported addresses" under "Suspended codes": they are kept until the suspension is lifted, and lifting it removes them (decision 0137).
4. Check "On Go2My.Link: Confirmed". "Not confirmed yet" means the minute cron job is still sending it; if it stays, check that the email cron line starts with `CUERCODE_SITE_COPY=live` and that Go2My.Link is reachable.
5. A request from the police or a court, or a repeat offender, goes to the owner (the account can be suspended on its own; legal steps are for the owner and counsel, #38).

**Tests.** `tests/test_abuse_reports.php`; sections G-K of `tests/integration/dynamic_qr_abuse_real_mysql.php`.

## 🛡️ Link safety and takedowns (2026-11-28, WP4e #168)

**Where things are.** `_functions/fn_url_reputation.php` asks the providers (`urlReputationCheck()`; the list `urlReputationProviders()`, Web Risk only for now); `dynamicQrCheckDestinationSafety()` in `fn_redirects.php` is the ONE hook every check goes through (occasions `create`, `change`, `restore`, `recheck`). `_functions/fn_dynamic_qr_takedown.php` has `dynamicQrSuspend()`, the Go2My.Link step `dynamicQrApplySuspension()` (takes the owner's lock) and `dynamicQrApplySuspensionLocked()`, the cron step `dynamicQrApplyPendingSuspensions()` (step 10 of `process_email_queue.php`) and the daily `dynamicQrRecheckSafety()` (`_includes/cron/dynamic_qr_daily.php`). Upgrade 0008 adds `safetyVerdict`, `safetyCheckedAt`, `suspensionAppliedAt`, `tblLinkSafetyHits` and the abuse-report columns for #169.

**Web Risk, from Google's pages (read 2026-11-28, nothing sent to the API):** `GET https://webrisk.googleapis.com/v1/uris:search?threatTypes=MALWARE&threatTypes=SOCIAL_ENGINEERING&threatTypes=UNWANTED_SOFTWARE&uri=<encoded>`, key in `x-goog-api-key` (the `key=` parameter "exposes your key to theft through URL scans"). `{}` = not listed; `{"threat":{"threatTypes":[...],"expireTime":"..."}}` = listed; an empty `threat` = not listed. Errors use Google's `{"error":{"code","status"}}` with the HTTP status (400, 403 key or API not enabled, 429 quota, 5xx). Lookup clients must keep each listed answer until `expireTime` and treat the address as unsafe until then: `tblLinkSafetyHits` does that (capped at a day, 5 minutes when none is given). Quota: 6000 a minute per project.

**What each answer does.** Unsafe: create and change refused (422 `DESTINATION_UNSAFE`), the daily re-check suspends. Safe: all providers asked said so. No working check (no key, unreadable key, a refused key): refused (503 `LINK_SAFETY_UNAVAILABLE`, #183). An address the provider refuses: 422 `DESTINATION_NOT_CHECKABLE` (#183). No answer now (an outage, or the day's share used up): the destination WAITS for its check (#185, see "the daily link-check cap" above); `safetyVerdict = 'unchecked'`, logged once per 10 minutes per provider and reason through `humanCheckStateLogDue()` (bounded). The verdict is saved on the row by a separate best-effort UPDATE, so a database without 0008 still works.

**A takedown, in order.** (1) `dynamicQrSuspend()`: in ONE transaction, the row is marked (`suspendedAt`, `suspendedByUserID` NULL for the system, `suspensionNote`, `suspensionAppliedAt` NULL) and the `dynamic_code.suspend` row is written to the admin change log (actor `system` for automatic ones); an admin's suspension also marks the code's open reports "actioned" with their handled date (decision 0046). (2) Owner and abuse mailbox emailed (template `dynamic_qr_notice`). (3) Go2My.Link pointed at `{site_url}/unavailable/?code=<code>` under the owner's `GET_LOCK`; only a confirmed answer (or a look-up showing it) fills `suspensionAppliedAt`. A pending code waits for the tidy step; a failed or unlinked one has nothing on Go2My.Link. (4) Anything unconfirmed is sent again every minute (25 a run). **Owner race (rule 12 in `fn_api_redirects.php`):** if the owner's change finds the row suspended when it saves (its `UPDATE ... AND suspendedAt IS NULL` changed nothing), the change is refused with 409 and the takedown is marked unapplied and sent again at once, while the owner's lock is still held, because the owner's PUT may have landed after the takedown.

**Cron rule.** Both cron steps and the daily job only call Google or Go2My.Link when the run declares its copy (`dynamicQrCronCopyProblem()`, the same marker as the tidy step).

**Tests.** `tests/test_url_reputation.php` (real HTTPS against `tests/lib/webrisk_standin_server.php`: the key arrives in the header and never in the address, a redirect is not followed, a bad certificate sends nothing, a slow server times out at 2 seconds); `tests/test_dynamic_qr_takedown.php`; `tests/integration/dynamic_qr_abuse_real_mysql.php` (sections A-F); scenario R of `migrations_real_mysql.php`. No test ever calls Google: the site settings in the tests hold no key (`dynamic_qr_real_mysql.php` saves one only to prove the switch, then removes it).

## 🔗 Dynamic QR: create, change and switch off (2026-11-28, WP4c #166; #181)

**Where things are.** The pure rules are in `_functions/fn_redirects.php` (`dynamicQrRowIsPrintable()`, `dynamicQrRowIsSuspended()`, `dynamicQrAccountMayChangeCodes()`, `dynamicQrPlanChange()`, `dynamicQrServiceErrorFacts()`, `dynamicQrTidyActionFor()`, `dynamicQrPayloadPermit()`, the link-safety hook `dynamicQrCheckDestinationSafety()`). The database work and the flows are in `_functions/fn_api_redirects.php`: `createDynamicRedirectForOwner()` (called by `handleGenerateDynamic()` in `fn_api_generate.php` for `POST /generate` type `dynamic_url`), `dynamicQrChangeForOwner()` (PATCH `qrcodes/{uuid}/destination`), `dynamicQrImageGate()` (used by `/download` and `/save`) and `dynamicQrTidyPendingRows()` (step 9 of `_includes/cron/process_email_queue.php`). The Global Admin screen for one person's own limit is `/admin/limits/` (`fn_admin_limits.php`).

**The create, in order** (a source test checks the order): active account with a confirmed email (403 `EMAIL_NOT_CONFIRMED`) → master switch on and Go2My.Link set up (503 `DYNAMIC_QR_UNAVAILABLE`) → `validateRedirectDestination()` (400; no destination on QRmy.Link or Go2My.Link's own short addresses, whatever the path) → the link-safety hook (422 `DESTINATION_UNSAFE`, #168) → **under the per-person `GET_LOCK`**: feature `dynamic_qr` (402), limit `dynamic_codes` with the person's raised number (402 `DYNAMIC_CODES_LIMIT_REACHED`), the count, and the row saved as `pending` with CueRCode's chosen short code → lock let go → `go2mylinkCreateLinkSafely()` (a taken code is replaced and tried again, 3 codes at most) → `go2mylinkSyncStateFor()` saved as the state. Then only an `active` code is drawn.

**What counts towards the limit:** every row of the person except `failed` (Go2My.Link made nothing). `pending`, `unconfirmed`, `active`, switched off and suspended all count, so failures, retries, lost answers and concurrent requests can never give more codes than the limit, and switching off does not free a place (the owner may overrule this; `/admin/limits/` can raise one person). A count that cannot be read refuses the create (the older count said 0).

**Only "active" is ever drawn or downloaded, by any route.** `buildPayload_dynamic_url()` draws `{dynamic_redirect_base_url}/{shortCode}` only when the create flow has granted permission for that one code in this request (`dynamicQrPayloadPermit()`, a PHP static nothing a visitor sends can set) AND the row, read fresh, is printable. So generate with typed-in details, preview, bulk, the no-JavaScript form and any future route cannot draw one. `buildQRPayload()` never uses a stored template for `dynamic_url`. The picture's `tblQRCodes` row stays unclaimed; `tblQRRedirects.qrID` links it; `/download` lets only the code's owner have it and only while active (404 for anyone else, 409 otherwise); `/save` refuses to claim it (409 `DYNAMIC_CODE_NOT_SAVEABLE`), because a claimed picture could otherwise be shown or re-drawn by the saved-codes routes whatever the code's state.

**A change** (PATCH): ownership first (404 for anyone else, before the body is read) → confirmed email (403) → master switch (503) → **under the same per-person lock**, read again → `dynamicQrPlanChange()` (suspended 409 `REDIRECT_SUSPENDED`; not `active` 409 `REDIRECT_NOT_READY`; `active` must be a real true/false, 400 `INVALID_ACTIVE`) → the safety hook on the destination about to go live → **Go2My.Link first** (`go2mylinkUpdateDestination()`); a lost or odd answer is confirmed by a look-up; only then the row here. Not confirmed: nothing changes here, `lastSyncError` notes why, 503 `LINK_NOT_CONFIRMED` (sending the same request again is safe). **Switch off (L2)** points the Go2My.Link link at `{site_url}/unavailable/?code=<code>` (a minimal placeholder page that says nothing about the code; WP4f, #169, completes it for suspended codes) and keeps the destination; a new destination while off is saved here only; **switch on** sends it. `previousDestinationURL` is set before `destinationURL` in the UPDATE (MySQL and MariaDB apply SET left to right).

**Destinations are stored and sent in Go2My.Link's form (#181 Low 3):** `dynamicQrPrepareDestination()` turns spaces and non-English letters after the website name into `%XX` (`go2mylinkEncodeDestination()`, a copy of Go2My.Link's `g2ml_urlToAscii()` and `FILTER_SANITIZE_URL`) BEFORE the unchanged validator; text with a control character is passed on unchanged so the validator still refuses it.

**The tidy step** (cron, `dynamicQrTidyPendingRows()`): rows `pending` for 10 minutes, 25 a run. Look the code up: not there → `failed` (stops counting); there → settled by the safe create (same code and QR id, so Go2My.Link refuses a second link), which marks it `active` only on a confirmed short domain, otherwise `unconfirmed`; no answer → stays `pending`. It calls Go2My.Link only when the run declares its copy (`CUERCODE_SITE_COPY` in the cron line, `$_SERVER` or a constant: `go2mylinkSiteCopyMarker()`, #181 Low 4), because alpha, beta and live share files and settings. It prints counts only.

**The admin switch:** `dynamic_qr_enabled` is a normal registry setting now (no longer locked), placed after the connection settings. `adminSaveSetting()` refuses to switch it ON unless the latest finished `setting.test_go2mylink` audit row (any admin) is a success no more than 60 minutes old and no watched setting (`go2mylink_api_base_url`, `go2mylink_api_key`, `go2mylink_timeout_seconds`, `dynamic_redirect_base_url`, `site_url`) was saved after it; the section form also refuses switching on in the same save as a connection change. Off is always allowed.

**#181 (round-six review) also changed `fn_go2mylink.php`:** a found link counts only with an exact (capital-sensitive) code match, and nothing is ever changed on a link whose code differs (`code_mismatch`); a create reply's short address must be exactly `https://<our host>/<code>` (no port, user name, query or fragment). Still owed on Go2My.Link's side: its look-up should return the short address and the QR id (its issue #276).

**Tests:** `tests/test_dynamic_qr_flows.php` (rules and source order checks) and `tests/integration/dynamic_qr_real_mysql.php` (127 checks: the flows on a real database with a scripted Go2My.Link, 6 processes at once against a limit of 3 with a slowed insert, real HTTPS against the stand-in server, and the real HTTP routes through PHP's built-in server). Mutation runs (removing the lock, the counting rule, the email check, both ownership checks, the suspension check, "Go2My.Link first", the printable check, the drawing permission, the cron copy check, the admin switch check, the master switch, the download gate, the save refusal, and the router passing the sign-in) each made a test fail.

## 🔗 Dynamic QR on Go2My.Link: upgrade 0007 and the connection code (2026-11-28, WP4a #164, WP4b #165)

**Where things are.** The plan is `.claude/plans/first-launch-plan.md` (section 0 and WP4). Upgrade `0007_dynamic_qr_go2mylink` adds the short code, sync state and suspension columns to `tblQRRedirects`, `tblAbuseReports`, `tblUserLimitOverrides` and the settings. `_functions/fn_go2mylink.php` is the only code that talks to Go2My.Link; since WP4c (#166, section above) the create and change flows and the cron tidy step call it, and `dynamic_qr_enabled` is off by default.

**Go2My.Link's contract, as read in its code** (2026-11-28, branch `feat/2026-09-21-linkspage-and-sweep`, which has #145 and #205; `alpha` has #145 only): `Authorization: Bearer g2ml_<8>_<43>`; ask for `Accept: application/json` (some other Accept values get XML); replies `{"status":"success","data":...}` or `{"status":"error","error":{"code","message","field"}}`. `POST /urls` with `qr_external_id` (a positive number: we send `redirectID`) and `qr_external_uuid` (`redirectUUID`) needs the scope `qr:link` and its setting `cuercode.integration_enabled`, answers 201 `{short_code, short_url, qr_code_external_uuid}`, 409 with `field` `qr_external_uuid` (that QR is linked already) or `custom_code` (code taken), and 403 also when its link limit is reached. `custom_code` is **silently ignored** unless its setting `cuercode.allow_external_shortcode` is on, so the code in the reply is the one that counts (`codeKept` says whether ours was kept). Codes are unique per organisation **without regard to capitals** (its column collation), which is why `tblQRRedirects.shortCode` is unique the same way. `GET /urls/{code}` gives `click_count`, which every redirect adds one to (with or without `?src=qr`). `PUT /urls/{code}` changes `destination_url`, `title` or `tags`; it cannot switch a link back on. 429 carries `Retry-After`.

**Safe retry (lead choice L1).** Choose the code with `go2mylinkGenerateShortCode()` (7 letters and digits, never one of Go2My.Link's reserved words: `go2mylinkReservedCodes()` is a copy of its list, keep it in step), store it on the row, then call `go2mylinkCreateLinkSafely()`. A lost answer (time limit after the request left, dropped connection, a 500, an odd success reply) is looked up by the code before one more try with the same code and QR id; if the look-up is lost too the result is `outcomeUnknown` (leave the row `pending` for a tidy step), never "failed". `code_taken` comes straight back: store a new code, then call again. `already_linked` with no link under our code needs an admin. A "may have been carried out" answer also covers a request that was sent and then got a broken answer (garbled or missing status line, broken length, over 16 KB of headers: review M1).

**A link counts only on a confirmed short domain (review H1, 2026-11-28).** Only a reply carrying the short address can show the domain. The create reply does. Go2My.Link's look-up (`GET /urls/{code}`) does **not** today; it has been asked to add it (Go2My.Link issue #276). So a link found by a look-up (every recovery) is never a success while the look-up has no `short_url`: the result is `domain_unconfirmed` with `remoteExists` true. A found link is also refused when it is switched off (`link_switched_off`) or on another domain (`wrong_short_domain`); one pointing elsewhere gets our destination sent again and counts only once the change is confirmed (review L1). When Go2My.Link's look-up gains `short_url`, recovery works with no change here. Store `go2mylinkSyncStateFor($result)` in `tblQRRedirects.syncState` (a VARCHAR, so later states need no upgrade): `unlinked` (not asked yet; every code from before 0007), `pending` (not known), `active` (the **only** state that may be printed), `unconfirmed` (Go2My.Link holds a link that must not be printed: other or unconfirmed domain, switched off, or this QR linked under another code; never retried automatically, an admin must look) or `failed` (nothing made). **Interim until Go2My.Link #276:** a code whose first create answer was lost stays `unconfirmed` and is never printed; an admin checks it on the Go2My.Link dashboard.

**Reasons.** Every call returns the same shape: `ok`, `reason`, `message` (for a member, never Go2My.Link's words), `adminMessage`, `httpCode` (what CueRCode should answer), `httpStatus` (Go2My.Link's), `retryAfter`, `field`, `outcomeUnknown`, `remoteExists` (Go2My.Link is known to hold a link), `data`. The reasons are listed in `go2mylinkReasonFacts()`; store the reason word in `tblQRRedirects.lastSyncError`. A link made on a short domain other than `dynamic_redirect_base_url` is `wrong_short_domain` and must never be printed (decision 0030: alpha prints on `alpha.QRmy.Link`). An alpha or beta copy that can be recognised (folder `public_html_dev_alpha`/`_beta`, or a site or Go2My.Link address starting `alpha.` or `beta.`, `go2mylinkTestCopyName()`) whose short-link address is the live `https://QRmy.Link` gets `test_copy_live_domain` from `go2mylinkReadSettings()`, so nothing is sent (review L11). A 422 from Go2My.Link covers several causes it does not tell apart, so the member is not told their address is bad (review L10).

**Transport rules** (do not loosen): `oauthApplyCurlSafety()` (certificates, no redirects, https only), no `CURLOPT_ENCODING` (#150), `CURLOPT_TIMEOUT` from the setting (2-15 s), the reply cut off past 64 KB, only `Retry-After` read from the headers, the key only in the header and never logged (log lines carry the reason and status only). `tests/test_go2mylink.php` proves these with a real HTTPS stand-in server (`tests/lib/go2mylink_standin_server.php`, certificates from `tests/lib/test_tls.php`); weakening the certificate check or following redirects makes it fail.

**"Test connection" creates and changes no link** (review L7: Go2My.Link still records each call in its request log, counts it towards the key's request limit and notes when the key was last used): `GET /ping` (must say `pong`), `GET /urls?limit=1`, `PUT /urls/bulk` with no body (Go2My.Link checks the permission first, and `bulk` is a reserved code that can never exist, so the answer is 404; only its change handler's own "No such short URL in this account." counts, because its "endpoint does not exist" 404 comes before the permission check: review L8), then `GET /account` for the scopes (only with the optional `account:read`). It cannot see Go2My.Link's two CueRCode settings or the organisation's default short domain without making a real code, and says so. **The key is bound to its website (review M2):** saving a new API address on another website while a key is saved is refused unless the same save types a new key or ticks "Remove", so the key is never sent anywhere it was not entered for.

**A person's own limit (decisions 0031 and 0045).** `limitFor()` gives the **higher** of the plan's number and the person's own from `tblUserLimitOverrides` (-1, no limit, is highest), and the plan's number alone while the subscription is `past_due` (decision 0045: a raise only, ignored while a payment is overdue), also before upgrade 0007 (it checks once per request that the table exists, so no error-log noise). Set or remove one with `adminSetUserLimitOverride()` (`fn_admin_limits.php`): it checks itself that the caller is a working Global Admin, refuses a limit name no plan has (read from the plans, so a new plan limit needs no code), refuses 0 (it can raise nothing), needs a reason, and writes the row and its `entitlement.update` audit row in one transaction (a failed audit row rolls the change back; scenario Q of `admin_settings_real_mysql.php` proves it). The screen for it is WP4c/WP4d.

**Every limit, and keys that follow the plan (#236, app accounts plan stage 1).** `/admin/limits/` lists every limit any plan has (`adminLimitsKnownKeys()`; plain names in `adminLimitsNames()`, a new one gets a name from its key). `adminLimitsPlanOnly()` names those that belong to the plan alone. A removed own number is not deleted (decision 0120): the row stays with `limitValue` 0, which `resolveLimitWithOverride()` ignores in older programs too; the number it held is in the change log. `validateAPIKey()` takes a key's limits from `apiKeyRateLimitsNow()`: the account's plan and own number now. If any read behind that failed (`featuresReadFailed()`), it uses the limits stored on the key, never the anonymous ones. A readable plan with no API limits gives 0 (missing = 0, the house rule). `syncApiKeyLimitsForUser()` still refreshes the stored copy, for older programs and for that fallback, and writes nothing when the plan could not be read. Database check: `tests/integration/api_limits_real_mysql.php`.

**Refused API calls (#236, stage 2).** `apiRefusalIsRoutine()` (`fn_response.php`) lists the error codes anyone can cause at will; `errorResponse()` does not log them below 500. `apiKeyMustBeRefusedForPlainHttp()` (`fn_client_ip.php`) runs before any key lookup, in the router and in the testers' gate (`siteCopyTesterGate()`, which runs first on a test copy). It trusts `$_SERVER['HTTPS']` only; the emergency admin page uses the same `requestIsHttps()`. PHP's own test web server is exempt unless `CUERCODE_DEV_REQUIRE_HTTPS=1`, which no other server reads. Not seen by our server: a visitor who reaches Cloudflare over plain HTTP (Cloudflare's "Always Use HTTPS" is the cure). The limits without a working key are in `apiLimitSettings()`, one list for the API, the settings screen and the developer pages. The four with no seeded row follow the usual test-site rule: until live has saved a value, a test site uses the default, not its own.

**Abuse reports.** Store `abuseReporterAddressHash(getClientIP())` (`fn_abuse_reports.php`: a keyed hash of `clientAddressCountingKey()`, so an IPv6 /64 is one person; it throws when `ENCRYPTION_KEY` is missing rather than use a published key, review L4) and the email, if given, with `encryptValue()`. Count different people with `COUNT(DISTINCT reporterAddressHash)` over the window in SQL (`UTC_TIMESTAMP()`, see the UTC rule above). **Keeping period (decision 0046):** the cron clean-up (`clearOldAbuseReportDetails()` in `runEmailQueueHousekeeping()`) removes the reporter email, the description and the address hash from reports dealt with (`actioned` or `dismissed`) more than `abuse_report_retention_days` ago (365 days, the owner's 12 months; Global Admin setting on "Email records"); the bare record stays and `personalDetailsRemovedAt` says when. Set `handledAt` with `UTC_TIMESTAMP()` when a report is dealt with, or it is never cleared. The privacy page should state this period when the report form is built (WP4f, #169).

## 🛡️ No inline scripts in the admin area (2026-11-28, #154)

`public_html/admin/.htaccess` allows scripts only from this site's files and cdn.jsdelivr.net (`adminSendSecurityHeaders()` says the same). So anything an admin address can show - admin pages, `header.php`, `footer.php`, the admin menu, `error/404.php` - must have **no** inline `<script>`, no `on...="..."` attribute and no `javascript:` address: put the code in a file under `assets/js/`, pass values in `data-` attributes, and add the file to `sw.js`. `tests/test_admin_csp.php` checks this. `cuercode-head.js` and the two `cuercode-fallback-*.js` files must stay plain blocking scripts. The public policy still allows inline scripts (home, account and API docs pages use them).

## 🧪 Testing

A dependency-free PHP characterization test harness lives under `tests/` at the repo root. It requires no Composer or external packages and can be run on any machine with PHP 8.4+.

**Run all tests:**

```bash
php tests/run.php
```

**Run a single file by name filter:**

```bash
php tests/run.php --filter=core
php tests/run.php --filter=payloads
```

Exits 0 if all assertions pass (or if there are no tests), 1 if any fail. Coloured per-file and grand-total output is printed to stdout.

**Structure:**

| Path | Purpose |
| ---- | ------- |
| `tests/run.php` | Test runner — discovers `tests/test_*.php`, supports `--filter` |
| `tests/bootstrap.php` | Test-only constants (ENCRYPTION_KEY/SALT, CUERCODE_* paths), `requireFn()` loader (includes `fn_*.php` without opening a DB), `requireLibraryAutoloader()` opt-in |
| `tests/lib/assert.php` | Assertion helpers: `assertEquals`, `assertTrue`, `assertFalse`, `assertContains`, `assertMatches`, `assertThrows` |
| `tests/test_payloads.php` | Characterization tests for all 26 QR payload builders and escaping helpers (`dynamic_url`'s destination checks are covered by `test_dynamic_redirect_s0.php` instead) |
| `tests/test_core.php` | Characterization tests for encryption, CSRF, validation, QR options, and response formatting |
| `tests/test_email.php` | Microsoft Graph email subsystem (#29) - template rendering/escaping, backoff schedule maths, and the fail-open contract when unconfigured/no DB |
| `tests/test_auth.php` | Authentication (Epic E3 stage 1, #52) - Argon2id hash/verify/rehash/policy, token generation/hashing, pure lockout-window maths, and session-dependent functions' fail-safe behaviour with no PHP session/database |
| `tests/test_features.php` | Premium tier / feature gating engine (Epic E4 framework stage, #25/#26/#53) - fail-safe plan resolution, the per-request cache, generic fail-closed `featureEnabled()`/`limitFor()` lookups, `requireFeatureOr402()`'s denial shape, `resolveUserIdFromAuth()`, and a static source-text regression guard proving zero per-tier ('pro'/'business') hardcoding |
| `tests/test_qrcodes.php` | Saved-codes API (Epic E3 stage 2a, #52/#24) - exhaustive truth-table coverage of the three ownership predicates (`qrCodeIsReadableBy()`/`qrCodeIsWritableBy()`/`qrCodeIsDownloadableBy()` - the entire IDOR-enforcement surface), UUID/label/type-filter/pagination validation helpers. The live scratch-DB + real-HTTP-router IDOR pack (cross-user 404s, plan-limit 402, pagination, PATCH regeneration) is documented in CHANGELOG.md/SECURITY.md, not re-run inside this dependency-free harness (same convention as `test_auth.php`'s DB-dependent exclusions) |
| `tests/test_account_ui.php` | Account UI (Epic E3 stage 2b, #52/#12/#14/#23/#24) - `resolveAvatarUrl()`'s full §11.4 priority-chain truth table, `maskTokenForDisplay()` (incl. the `substr(-0)` footgun regression this stage's own testing caught), `decodeAndValidateAvatarBase64()` (malformed input, explicit SVG rejection, and a genuine 1×1 PNG decode round-trip via the reused `saveBase64LogoToTemp()`), and static own-scope/no-SVG-allowlist regression guards. The live scratch-DB + real-HTTP end-to-end drive (both the AJAX-JSON and no-JS `<form>` paths, cross-account IDOR proof, plan-limit 402/upgrade-prompt proof, open-redirect proof) is documented in CHANGELOG.md, not re-run inside this dependency-free harness |
| `tests/test_api_keys.php` | Self-service API keys (Epic E7 stage 1, #54) - `apiKeyIsOwnedBy()`'s full IDOR truth table (mirrors `qrCodeIsWritableBy()`), `apiKeyManagementAllowedFor()`'s CSRF-only guard, name/scope validators (incl. the fail-closed-by-omission vs. required-field distinction), the scope allowlist + label helper, and static source-text regression guards (the CSRF-only guard runs first in every handler, the hash column is never SELECTed, the router's scope-enforcement wiring exists). The live scratch-DB + real-HTTP two-account pack (cross-user rotate/revoke 404s, scope-missing 403s, the `api_keys` plan-cap 402, create/rotate-only one-time-secret exposure, list never leaking the hash, expired-key rejection) is documented in CHANGELOG.md/SECURITY.md, not re-run inside this dependency-free harness |
| `tests/test_accessibility.php` | Accessible-QR presets (E5, #48) - WCAG contrast-ratio maths, the 10:1 recommended-print-size calculator, and the preset-enforcement (ecc=H, quiet zone, contrast pass/fail/warning classification) |
| `tests/test_account_data.php` | GDPR/CCPA data-subject rights (#37, epic #52) - the DB-independent slice of `collectAccountExportData()`/`eraseUserAccount()`: confirmation-required short-circuit, fail-safe behaviour with no DB, and the PII-free erasure email/audit-log shape |
| `tests/test_api_parity.php` | API⇄UI parity audit - proves customisation parameters the web UI can send (`quiet_zone`, marker-shape selectors, etc.) are all accepted, validated, and mapped by the REST API, closing the "api-has-ui-missing" gaps found by the audit |
| `tests/test_barcode.php` | Non-QR barcode generation (#69) - GTIN/UPC check-digit maths, UPC-E→UPC-A expansion, the strict per-symbology validator/dispatcher for all 11 symbologies, and real tc-lib-barcode SVG/PNG rendering |
| `tests/test_braille.php` | Braille/tactile/Avery-label PDF output (E5, #49) - the Grade-1 Braille transliteration table and per-dot cell positioning maths |
| `tests/test_bulk.php` | Bulk QR generation helpers (#32) - bulk-input parsing (items-array and CSV shapes), CSV boolean coercion, cap/shape validation, and safe ZIP filename building |
| `tests/test_dynamic_redirect_s0.php` | Dynamic redirect Stage S0 (Epic E1a, #27/#71/#33) - the pure `validateRedirectDestination()` SSRF/open-redirect accept-reject matrix (scheme allowlist, IP-literal loopback/private/link-local checks for IPv4 and bracketed IPv6, self-referential-loop rejection) |
| `tests/test_dynamic_redirect_s1.php` | Dynamic redirect Stage S1 (Epic E1a, #27) - the owner-facing destination-API ownership predicate (`redirectIsWritableBy()`), still entirely dark (no public `/r/` route exists yet) |
| `tests/test_emoji_logo.php` | Emoji centre-icon picker (#67) - resolving an `emoji:<codepoint>` logo purely from the committed Twemoji asset tree, no database or upload involved |
| `tests/test_error_catalogue.php` | API error-code catalogue drift guard (#58) - statically scans production source for every emitted `errorResponse(..., 'CODE')` and diffs it against `openapi.json`'s documented catalogue, so a new/removed error code can never go undocumented |
| `tests/test_oauth.php` | SSO/OIDC client (Epic E2, #55/#19/#20/#28) - PKCE code_verifier/challenge (incl. the official RFC 7636 worked example), state/nonce generation and single-use consumption, and the open-redirect-proof allowlist |
| `tests/test_openapi_render.php` | Developer-portal OpenAPI render helpers (#50) - proves the helpers behind the live "Endpoint Reference" page are correct AND that the real `openapi.json` still has the shape the page depends on (30 documented paths) |
| `tests/test_pricing.php` | Public pricing page display helpers (#56) - price/limit formatting, key humanising, and the pure JSON-decode transform that turns plan rows into display rows |
| `tests/test_pricing_flex.php` | Flexible-pricing schema delta (#70, built but disabled) - proves multiple price points, discounts, lifetime tiers, and PAYG credits are representable by data alone, with every kill-switch off by default |
| `tests/test_pricing_page.php` | Pricing page and admin preview (#31) - kind filter and sale dates, "Contact us" card, hidden prices, rendered cards, preview access |
| `tests/test_commercial_literals.php` | Whole-site guard: none of the STARTING plan keys or prices written into the code (#31). It checks a fixed list, so a different hard-coded amount is not caught (Codex finding 3.6) |
| `tests/test_qr_logo.php` | SVG logo screener (F-024, #52) - the shared `screenSvgLogoContent()` active-content screener used by both the base64 and multipart logo-upload paths, plus the Issue #65 predefined-logo path resolver against the real asset tree |

**Deployment boundary:** `tests/` is repo-root only and is excluded from all SFTP deploy workflows. It never reaches the Dreamhost server.

**Current total (2026-09-23, #103):** 2185 assertions across 23 test files - see `tests/README.md` for the full per-file breakdown.

**DB-independent vs DB-dependent boundary:** `requireFn()` in `bootstrap.php` includes `fn_*.php` files directly without running `db_connect.php`, so any function that does not open a DB connection is testable. Functions that require a live MySQLi connection (`fn_config.php` `getConfig`/`setConfig`, `fn_activity_log.php`, etc.) are deliberately out of scope and documented as such in the test file headers.

---

## 🐛 Debug Mode

Add `?debug=true` to any URL to enable debug output (development use only).
This shows:

- ⚠️ PHP errors/warnings inline
- 🗄️ Query execution details
- ⏱️ Request timing information
- ⚙️ Configuration state

---

## 🚨 Error Handling

All errors are logged to `tblErrorLog` in the database, including:

- 📊 Severity level (emergency through debug)
- 🐘 PHP error code and backtrace
- 🌐 Request URL, method, headers, IP
- 🖥️ User agent and session information

---

## 🔐 Encryption

Sensitive values (API keys, SSO credentials, etc.) in `tblSettings` with `isSensitive = 1`:

- **Algorithm:** 🔒 AES-256-GCM
- **Key:** Defined in `_auth_keys/auth_creds.php` as `ENCRYPTION_KEY`
- **Salt:** 🧂 Per-record (F-006/G-010, Epic E3 stage 1) - a fresh random 16-byte salt is generated PER CALL to `encryptValue()` and embedded in the returned ciphertext blob itself (self-describing); no longer a single global `ENCRYPTION_SALT` shared by every row. See "Per-Record Encryption Salt" above for the full design.
- **IV:** 🎲 Random per encryption (stored with ciphertext)
- **Authentication:** ✅ GCM auth tag validates integrity

---

## 🏗️ Key Architecture Decisions

1. **🗄️ Database-driven QR types:** `tblQRCodeTypes.formFieldsJSON` stores input field schemas, allowing new QR types without code changes
2. **🔌 API-first:** Web UI AJAX calls the same API endpoints as external consumers
3. **📦 Custom PSR-4 autoloader:** Replaces Composer for shared hosting environments
4. **🏭 Post-processing pipeline:** Logo overlay and frame rendering after QR generation
5. **🎨 Progressive enhancement:** Full shape variety for SVG; square + round for raster (Phase 1)
6. **📐 API is the parity contract:** The REST API (`POST /api/v1/generate`, `POST /api/v1/preview`) is a strict superset of the web UI — every customisation parameter the UI can send is accepted by the API. The web frontend is itself built on the API. If a UI feature is added, a corresponding API parameter must be exposed in `buildCustomizationFromRequest()` (cycle 9, GitHub #45).
7. **📖 `openapi.json` is the source of truth for the API surface:** `public_html/api/v1/openapi.json` (OpenAPI 3.0.3) is the canonical definition of every endpoint, parameter, schema, and response. Swagger UI at `public_html/api/docs/` derives from it (client-side, fetched from `/api/v1/openapi.json`); the developer portal's `public_html/developers/reference/index.php` derives from it too, but server-side (via `_functions/fn_openapi_render.php`, loaded + parsed at request time — nothing on that page is a hand-copied duplicate of the spec). Any API change (new route, new parameter, new error code, new status code) must update `openapi.json` in the SAME change, not as a follow-up. **Drift guard (2026-07-10 OpenAPI refresh, `tests/test_openapi_render.php`):** a suite of assertions parses the REAL router route table out of `public_html/api/v1/index.php` (text-level, not `include()`) and diffs it against `openapi.json`'s `paths` — every router route must have a matching spec path+method, and every spec path must have a matching router route EXCEPT the two documented-as-out-of-router-scope SSO browser-redirect paths (`/auth/{provider}`, `/auth/callback/{provider}`, which live at `public_html/auth/*` outside `api/v1`, each carrying its own `servers` override). The same file also diffs `fn_api_keys.php`'s `CUERCODE_API_KEY_SCOPE_ALLOWLIST` constant against `openapi.json`'s `ApiKeyCreateRequest.scopes.items.enum` (must match exactly, same order) and spot-checks that every route the router marks `rateLimit => true` declares a `429` response, and that every handler with a real pre-flight `dbQuery()`-unavailable guard (`errorResponse(..., 503, 'SERVICE_UNAVAILABLE')`) has a matching `503` response in the spec. **If this test suite fails, the spec has drifted from the real API — fix `openapi.json`, never loosen the test.**

---

## 🔢 Version Numbering

Uses [Semantic Versioning](https://semver.org/): `MAJOR.MINOR.PATCH`

Version is stored in `infoAppVer.php` as `$app["Application"]["Version"]["Number"]` and also embedded in:

- 📄 Code file headers (comment blocks)
- 📱 `manifest.json`
- 🗄️ Database (`tblSettings.app_version`)

> **Documentation correction (2026-09-23, #103):** an earlier version of this
> note also claimed the version is sent in an `X-API-Version` response header.
> No code anywhere in this repo sets that header - it does not exist. Also,
> `infoAppVer.php` is not `require`/`include`d by anything else in the
> codebase; it is a standalone file. `GET /api/v1/health` reports a version
> too, but it reads it from the SEPARATE `tblSettings.app_version` setting, not
> from `infoAppVer.php` - so bumping `infoAppVer.php`'s version number does
> NOT change what `/api/v1/health` reports until `app_version` is updated to
> match (#35).

### Automated Version Bumping

GitHub Actions (`version-bump.yml`) auto-increments the version on push using [Conventional Commits](https://www.conventionalcommits.org/):

| Commit Prefix | Bump Type | Example |
| --- | --- | --- |
| `feat:` or `feat(scope):` | MINOR | `feat: add bulk QR generation` |
| `fix:`, `chore:`, `docs:`, etc. | PATCH | `fix: correct vCard encoding` |
| `...!:` or `BREAKING CHANGE` in body | MAJOR | `feat!: redesign API response format` |

Each branch bumps its own `infoAppVer.php`:

- `alpha` → `web/CueRCode.net/public_html_dev_alpha/infoAppVer.php`
- `beta` → `web/CueRCode.net/public_html_dev_beta/infoAppVer.php`
- `main` → `web/CueRCode.net/public_html/infoAppVer.php`

### Build Info Injection

The deploy workflow injects commit metadata into `infoAppVer.php` before SFTP upload:

```php
$app["Application"]["Version"]["Repo"]["Commit"]["SHA"]   = "abc1234...";
$app["Application"]["Version"]["Repo"]["Commit"]["Short"] = "abc1234";
$app["Application"]["Version"]["Repo"]["Commit"]["Date"]  = "2026-03-23 14:30";
$app["Application"]["Version"]["Repo"]["Commit"]["URL"]   = "https://github.com/.../commit/abc1234...";
```

For production (main) builds, `Development Status` is automatically set to `NULL`.

### GitHub Releases

Pushing a version tag creates a GitHub Release (`release.yml`):

- `v1.2.3` → Stable release
- `v1.2.3-beta` → Beta pre-release
- `v1.2.3-alpha` → Alpha pre-release
- `v1.2.3-rc.1` → Release candidate

---

## 🚀 CI/CD - SFTP Auto-Deployment

### Branch Deployment Strategy, secrets and the switch (replaced by #210 P2, 2026-11-30)

The old per-branch public folders (`public_html_dev_alpha/`, `public_html_dev_beta/`) and the one shared set of
private folders are gone. Each branch now goes into its own full copy inside one service folder; see
"Separate copies of the site: live, alpha, beta and rc" near the top of this file, and the owner checklist in
`docs/INSTALL.md`, section 1a. The secrets (`SFTP_HOST`, `SFTP_PORT`, `SFTP_USER`, `SFTP_SERVICE_PATH`,
`SFTP_KNOWN_HOSTS`, `SFTP_KEY` or `SFTP_PASSWORD`) live only in the GitHub Environment `sftp-deploy`;
`SFTP_REMOTE_BASE` is no longer used. The switch is the repository variable `CUERCODE_DEPLOY_ENABLED`.
**Never create `SFTP_ENABLED`**: older copies of the workflow on other branches read it.

### `SFTP_KNOWN_HOSTS`: what it is and how to make it (B5, #127)

**In plain English:** when GitHub connects to DreamHost it must be sure it is talking to the real server and not an impostor, because it sends the whole site and a key or password. The server's identity is its **host key**. `SFTP_KNOWN_HOSTS` is a saved copy of that key, so GitHub can compare. Both upload steps in `deploy.yml` stop with a plain message if it is empty, and connect with `StrictHostKeyChecking=yes` against only that copy. ("Trust on first use" was removed on purpose.)

**How to produce the value:**

1. On a computer you trust (not on a GitHub runner), run `ssh-keyscan -p 22 your-sftp-host` with your real host and port (the same as `SFTP_HOST` and `SFTP_PORT`). It prints one or more lines such as `your-sftp-host ssh-ed25519 AAAA...`.
2. Check the fingerprint against DreamHost's own records for that server (for example `ssh-keyscan -p 22 your-sftp-host | ssh-keygen -lf -` prints it) and compare it with what DreamHost's panel or support gives you. Do not skip this: the whole point is that the first look was not done by an attacker.
3. Paste **all the printed lines** as the secret value.

**Where to store it:** GitHub, Settings, Secrets and variables, Actions. Put it at **organisation** level next to `SFTP_HOST` when several repositories deploy to the same server (one value to keep right), or at **repository** level when only this one does. `SFTP_REMOTE_BASE` is different: it is a path specific to this site, so it belongs at repository level. Update the value only when DreamHost changes the server (a wrong or stale value makes the deploy refuse to connect, which is the safe failure).

### The unit test suite gates the deploy (#155, decision 0025)

`deploy.yml` has three checks the upload waits for: `php-checks` (syntax and the PHP 8.6 scan), `tests` (the unit test suite: every `tests/test_*.php`) and `integration` (the real-database tests, below). The first two run on PHP 8.4, 8.5 and 8.6; an 8.6 failure is reported but does not block (decision 0005). Both `ci.yml` and `deploy.yml` run the suite with `tools/ci/run-tests.sh`, which also checks the committed library versions and fails on deprecation text. It fails if the test runner is missing, so a deploy never skips the tests silently, and (recheck finding 3, 2026-11-27) if the suite did not really run: fewer than `MIN_TEST_FILES` (45; raise it as the suite grows) test files, the runner running fewer files than `tests/` holds, or no assertion at all. `tests/test_deploy_test_gate.php` guards this, and also fails if either gate job in `deploy.yml` could let a failure through (a job-level `continue-on-error` other than the PHP 8.6 one, a step-level `continue-on-error`, `|| true` or `set +e` in a run line, or PHP 8.4 / 8.5 dropped); each of those weakenings is applied to a copy of the real file and shown to be caught. Deploys of one branch queue (recheck finding 8): `deploy.yml` is in the concurrency group `deploy-<branch>` with `cancel-in-progress: false`, so a running upload is never cancelled or overlapped; a newer push replaces a deploy that is still waiting to start. Not yet seen running on GitHub: the first push to `alpha` will be the first proof.

### The real-database tests also gate the deploy (#174, decision 0040)

Every `tests/integration/*_real_mysql.php` script runs automatically in a job called `integration`, in `ci.yml` (pull requests and pushes) and in `deploy.yml` (the upload waits for it: `needs: [php-checks, tests, integration]`). Each run is three jobs, one per database: **MySQL 8.0.36, MySQL 8.4 and MariaDB 10.6**, each a throwaway server GitHub starts for the job (a "service container", empty, root with no password, reached on `127.0.0.1:3306`) and deletes afterwards. PHP 8.4 only (the lowest supported version); PHP 8.6 stays report-only in the other jobs (decision 0005). Every database blocks: there is no `continue-on-error` on this job.

Both workflows run the same script, `tools/ci/run-integration-tests.sh`. It runs the scripts one after the other (some check timings), each with its own database `cuercode_it_ci_<script>` (removed again after the script by the guard's `--drop`, third-round review Info 4), and fails when a required script is missing (the list `REQUIRED_SCRIPTS` in the script; add a new script there in the same commit), when no script ran, when any fails, when PHP deprecation text appears, or when part of a script could not run (it sets `CUERCODE_IT_REQUIRE_ALL=1`, so `admin_access_real_mysql.php` fails instead of printing "NOT RUN" when the `script` tool for its pretend-terminal step is missing). Before anything runs, `tools/ci/integration_db_guard.php` refuses a server that is not on this machine (127.0.0.1, localhost or ::1), an account that `INFORMATION_SCHEMA.USER_PRIVILEGES` does not list with the server-wide `SHOW DATABASES` right (without it, `SHOW DATABASES` hides every database the account has no rights to, so a live one could be missed - third-round review, Low 4; a right given only through a role is not listed there, so such an account is refused too), or a server that holds any database other than the server's own four and `cuercode_it_` ones, so it can never be pointed at a real site. What the scripts need from the machine, all present on `ubuntu-latest`: the `mysqli`, `intl`, `gd`, `mbstring`, `bcmath` and `curl` extensions, PHP's built-in web server (`php -S`, for the human-check and no-JavaScript route scenarios; always started through `tests/lib/web_server.php`, whose small supervisor process, `tests/lib/web_server_supervisor.php`, stops the server as soon as the pipe from the test script closes - at the end, on a failed check or crash, on Ctrl+C or kill, and even on kill -9, because the operating system closes the pipe then; three servers left running by earlier runs were found before this, 2026-11-28), the `script` tool (util-linux), `git` with the full history (the migrations script reads a committed, byte-for-byte copy of the old `install.sql`, `tests/integration/fixtures/install_76b1af7.sql`, refuses it unless its SHA-256 is the pinned one, and compares it with commit `76b1af7` wherever history holds that commit - so the checkout keeps `fetch-depth: 0`, but a squash or rebase merge that drops the commit no longer blocks the deploy; third-round review, Low 2), and a non-root user (the runner's own). Docker itself is not needed on the runner beyond the service container.

Measured on 2026-11-28 by running the shared script inside a Linux PHP 8.4.27 container as a non-root user, sharing the network of a throwaway database container (the same shape as the GitHub job): all eight scripts passed on MySQL 8.0.36, MySQL 8.4.13 and MariaDB 10.6, about 2.5 minutes each. `tests/test_deploy_test_gate.php` fails if the job is weakened (any `continue-on-error`, `|| true`, a skipped step, a dropped database, the shared script replaced, a shallow checkout, or the upload no longer waiting for it) and proves the script's own failure cases with stand-in scripts. Not yet seen running on GitHub.

### HTTPS redirect and HSTS: switch-on and rollback (B6)

`public_html/.htaccess` has a "Force HTTPS" block with two lines commented out:

```apache
# RewriteCond %{HTTPS} off
# RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
```

If a visit is not over HTTPS they send the visitor to the same address on `https://` with a **permanent (301)** redirect. They are off so local plain-HTTP testing works, and because a redirect to a broken HTTPS endpoint would lock visitors out. **Switch on at go-live only**, once the domain has a valid certificate and `https://` loads without a warning: remove the leading `# ` on the two lines, deploy, then check `curl -I http://host/` (301 and a `Location: https://` line) and `curl -I https://host/` (200 and a `Strict-Transport-Security` header). **Rollback:** put the `# ` back and deploy; browsers that already followed a 301 may keep going to `https://` for a while. **HSTS caution:** the active line `Header always set Strict-Transport-Security "max-age=15768000; includeSubDomains" env=HTTPS` already tells browsers that have seen it over HTTPS to refuse plain HTTP for 6 months, for every subdomain, and removing the redirect does not undo that in those browsers; an expired certificate then becomes a hard error for them. The commented-out `preload` variant is much harder to reverse (shipped inside browsers) and needs an owner decision. Step-by-step wording for the owner is in `docs/INSTALL.md` step 8.

### Authentication Priority

1. **SSH Key** (`SFTP_KEY` secret) — used when set and non-empty
2. **Password** (`SFTP_PASSWORD` secret) — fallback when SSH key is not available

### Pre-Upload Processing

- 🚫 Nothing is minified or rewritten (decision 0084); only the build information is filled in
- 📄 `.DS_Store`, `.gitkeep`, `.gitignore`, `README.md`, `CHANGELOG.md`, `DEV_NOTES.md` excluded from upload

### Workflow Location

`.github/workflows/deploy.yml` — modelled after [phpWhoIs deploy.yml](https://github.com/MWBMPartners/phpWhoIs/blob/main/.github/workflows/deploy.yml)

### Deploy status caveats (2026-09-23, #103)

- **Trigger branches:** `deploy.yml` uploads on a push to `main`, `beta` and
  `alpha`; `release-candidate` goes to its own `rc/` copy only by a run started
  by hand (decision 0081, #210 P2).
- **Never actually run:** as of this refresh, `deploy.yml` has never executed a
  real deployment - its switch was never set to `true`, so every run so far
  (30 of them) has finished as "skipped". (Since #210 P0 the switch is
  `CUERCODE_DEPLOY_ENABLED`; never create the old `SFTP_ENABLED`.) Whether
  the SFTP secrets (`SFTP_HOST`/`SFTP_USER`/etc.) have been filled in can't be
  seen from the repo - check them in the repository settings before enabling.
- **Libraries and CDN fallbacks ARE uploaded (corrected 2026-11-25).** The
  QR/PDF/barcode libraries are committed in `_libraries/` (decision 0011) and
  the Bootstrap, jQuery, FontAwesome and Swagger UI fallback copies are
  committed under `public_html/assets/vendor/`, so the normal deploy carries
  them. (Older notes here said they had to be placed by hand; that was true
  before decision 0011.)
- **Host-key checking is on (#127, #44).** Both upload steps use
  `StrictHostKeyChecking=yes` against `SFTP_KNOWN_HOSTS` and refuse to run
  without it; `set ssl:verify-certificate no` was removed. See the
  `SFTP_KNOWN_HOSTS` section above. Still unproven live.

### Known documentation-level gaps

See `PROJECT_STATUS.md` for the up-to-date list of what is built vs. still
outstanding (admin UI, deploy activation, etc.) - this file
covers HOW things work technically, not the current project status.

### Predefined-logo PNG generation (#65)

`tools/render_logo_pngs.php` renders the 26 predefined-logo PNG copies used as
centre-logo choices (a one-off/occasional maintenance script, not run on every
request or every deploy - re-run it by hand whenever the source logo set
changes).
