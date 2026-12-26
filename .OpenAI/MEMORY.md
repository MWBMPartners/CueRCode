# 🧠 CueRCode — Durable memory for Codex / OpenAI tools

Copyright (c) 2025-2026 MWBM Partners Ltd — mirrors `.claude/memory/` (2026-09-23)

- **Audit before closing issues.** Never close a GitHub issue on the strength of
  a commit message or earlier claim — check the actual code against the issue.
- **Keep AI config in the repo.** Claude → `.claude/`, Codex → `.OpenAI/`.
- **Plain English.** No jargon in feedback or explanations.
- **Push policy.** Commit AND push to `work-in-progress` after each task; never
  push other branches without permission; one PR to `alpha` later.
- **Model routing.** Deep analysis/planning: Opus agents, one after another.
  Building: Sonnet or Haiku (Opus if complex). Reviewing: the *other* AI tool.
- **AI-tool fallback.** If one tool runs out or is down, switch to another
  without losing context, switch back often, then do a FULL review.
- **After each task:** push → update the GitHub issue → update `.claude/` and
  `.OpenAI/` → update `.claude/HANDOFF.md`.
- **Watchdog (2026-09-24, #116).** Anything that finishes later (CI runs, PR
  merges, deploys, background agents/commands, long builds or tests) gets a
  watchdog: wait for it to finish and check the result, including side
  effects like issues or PRs it opened, before starting any step that depends
  on it. Failed, cancelled, timed out or never started all count as a problem;
  silence is not success. Re-check GitHub check runs until every one is
  complete, because notifications don't announce success. Never leave
  anything running unwatched; record in-flight work in `.claude/HANDOFF.md`
  §0. **Trap (2026-09-25):** `watchdog.sh quiet` reads a file's age without
  following symbolic links (shortcuts). Point it at a shortcut and it always
  reports "unchanged", even while the work is busy. Point it at the real file
  instead (`ls -la` shows where a shortcut leads). The fix is `-L` on both
  `stat` calls in the script — approved by the owner 2026-09-25 (Mac session to apply).
- **GitHub Actions shell (2026-09-25, #124).** A step with no `shell:` runs as
  `bash -e {0}`, WITHOUT `pipefail`; only `shell: bash` adds `-o pipefail`.
  Test `run:` scripts locally with the matching flags, and confirm any claim
  about shell behaviour in a real run log. A wrong claim about this went into
  commit 5e2005c's message; the CHANGELOG carries the correction.
- **Codex allowance (2026-09-25).** A whole-branch review ran out of allowance in about 3 minutes, before writing any finding. Review in chunks (`.claude/plans/codex-review-chunk-*.md`), read only the named functions, and write each finding as soon as it is found. **Owner decision (2026-09-25 pm):** keep reviewing in small pieces and retry after each reset; if a piece is still stuck, an Opus reviewer fills in as a recorded *stand-in*, and Codex re-checks that piece later. No extra spend without asking.
- **Ask decisions as proper questions (2026-09-25).** Every owner decision goes to the owner as a real question: options described in plain English, the recommended one first, and why. Record answers at once in `.claude/HANDOFF.md` §0.
- **Dynamic + dual-function QR approved for alpha (2026-09-25).** Next big task (HANDOFF task 7j). Must reuse Go2My.Link's short-code system on the QRmy.Link address; link checks: Google Web Risk, then Safe Browsing, then pluggable providers (e.g. Microsoft).
- **Pricing page allow-list (#125, 2026-09-25):** `/pricing` only shows plan features/limits listed in `pricingAllowedDisplayKeys()` (`_functions/fn_pricing.php`), each with a label and a status (available / coming soon). A new plan key stays hidden until it's added there on purpose. When dynamic QR ships (HANDOFF 7j), switch `dynamic_qr`, `dual_function_qr`, `dynamic_codes` (and any other newly built ones) to available.
- **Flexibility in everything commercial (owner directive, 2026-10-05):** every tier and pricing mechanism must be highly flexible and configurable by a **Global Admin** — plans, features and limits per plan, prices in any currency and billing period, VAT display, discounts and codes, lifetime deals, trials, pay-as-you-go, price promises. Today's plans may not be the plans in 12 months or 5 years: **never hard-code a commercial rule in code**; store it as admin-editable data, with sensible defaults.
- **Can't trigger GitHub re-runs or bot commands from a cloud session (2026-10-05):** re-run requests get 403 "resource not accessible by integration", and comments like `@dependabot recreate` are deliberately defanged (dots inserted + a footer), so Dependabot ignores them. It's a safety feature — don't try to work round it; ask the owner to comment the command or press "Re-run all jobs".
- **House style:** full multi-line PHP, detailed comments (emojis fine), PHP
  predefined constants, MySQLi prepared statements, no layout `<table>`,
  WCAG 2.1 AA, file headers with path + copyright (2025–current year, MWBM
  Partners Ltd), all GitHub Actions jobs on `ubuntu-latest`.
- **Known trap:** the repo auto-deletes a PR's source branch when merged, so
  `work-in-progress` disappears after each promotion to `alpha` — recreate it
  from `alpha`.
- **Direct pushes to tier branches** need explicit owner permission each time.
  On 2026-09-23 the owner OK'd one-off direct fixes on `main` (#109) and
  `release-candidate` (#110) only.
- **If GitHub Actions jobs fail in ~2 seconds with no log**, GitHub isn't starting
  them (billing/minutes), and the code isn't at fault. Run the same checks
  locally (actionlint, shellcheck, gitleaks, `php -l`) and flag it to the owner.
  This happened from ~20:20 UTC 2026-09-23.
- **Site CSP** (`public_html/.htaccess`) only allows scripts from self +
  jsDelivr (styles also cdnjs). Never load a library from another CDN (e.g.
  unpkg) without updating the CSP. That exact mistake left `/api/docs/` blank
  on the live server until #111.
- **Issue audit 2026-09-23:** `.claude/ISSUE_AUDIT_2026-09-23.md` is the latest
  code-verified status of every issue. Top open bug: **#112** — the email queue is
  never sent, so sign-ups can't be verified. Follow-ups: #113 deploy/setup,
  #114 accounts, #115 polish.
- **Writer agents and the handoff:** when delegating doc edits, give writers an
  explicit file allow-list and tell them the handoff's task numbers aren't theirs.
  On 2026-09-23 two writers misread "tasks 5-6" in HANDOFF, skipped most of their
  work and edited HANDOFF against instructions.
- **Polish check: no "AI-made" tells (2026-10-05, #137).** After any change to pages, templates, CSS or JS, and before every `work-in-progress → alpha` PR: `php tools/check_site_polish.php` must report 0 problems (CI runs it too), then check each changed page in a real browser at 320/375/768/1024/1366/1920 px, light and dark, with long text, empty data and error states, and click every new or changed button/link. The script also compares every CDN integrity (SRI) hash with the committed fallback copy, because a half-invented Bootstrap hash had silently left the live site unstyled. The Bootstrap/FontAwesome/jQuery fallbacks under `public_html/assets/vendor/` are now committed.
- **No plan keys or prices in code (2026-11-26, #31):** see `tests/test_commercial_literals.php`; plans and prices are admin data (`DEV_NOTES.md` "Plans and prices runbook").
- **One grouped Dependabot / security-update PR per target branch (owner directive, 2026-12-14):** when GitHub Security or Dependabot monitors, updates or secures dependencies, ALL the updates aimed at one branch go into a SINGLE pull request for that branch (never one PR per dependency or per alert), so there are fewer pull requests to merge and less risk of merge race conditions. Configure it in `.github/dependabot.yml` with a group per ecosystem per branch that covers both version updates and security updates (`applies-to`). A hand-made security fix follows the same rule: one PR per branch holding all its fixes. Merge order stays: tier branches first, `main` last. Security alerts that GitHub flags are checked and fixed, not left open.
- **API keys end when unused (2026-12-24, #236, decisions 0107 and 0119):** one rule in `_functions/fn_api_key_expiry.php`, used by the API and the test-site gate; never write a second check. Ended keys are marked and kept. Reminders (decision 0117): `fn_api_key_reminders.php`, live only; admin list `/admin/api-keys/`. See `DEV_NOTES.md`, "When an API key ends".
- **An app's own reference on a code (2026-12-24, app integration plan stage 1):** `external_ref`; `_functions/fn_app_reference.php`, upgrade `0064`. Whatever empties a code must empty it; only the maker or saver may see it. See `DEV_NOTES.md`.
- **Integration guide (2026-12-24, app integration plan stage 4, the last):** `/developers/integration/`; a test runs its first program as written on the page.
- **Web-link short links, stage 1 (2026-12-24):** every query on `tblQRRedirects` names its kind of link (`linkKindSql()` or `/* any kind of link */`); link addresses go only through `linkAddressStore()` / `linkAddressOpenRows()` (`_functions/fn_link_address.php`, upgrade `0065`). See `DEV_NOTES.md`.
- **Web-link short links, stage 3 (2026-12-25), OFF by default:** `_functions/fn_web_links.php`; its header gives the order of the steps. New code types stay direct unless listed there. See `DEV_NOTES.md`.
- **Web-link short links, stage 4 (2026-12-25):** visitors get links too (10 a day, stop code, `/stop-link/`), so `tblQRRedirects.ownerUserID` can be NULL: use `linkRowOwnerWords()` in messages. Upgrade `0066`.
- **Records are emptied, not deleted (#237, decisions 0120 and 0136):** never add a DELETE (`tests/test_record_keeping.php` counts them). Find what still holds something, not `detailsRemovedAt IS NULL`; `''` in an address column means "not kept any more". Upgrade 0069 only adds indexes. End a linked sign-in or passkey only with `recordEndSignInsSql()`: it replaces the identity by `ended:...`. A plan or price with `removedAt` (upgrade 0070) exists for nobody: ask `recordIsRemoved()` wherever plans or prices are read. Counting marks are kept: a query on them must name a short time.
- **Web-link short links, stage 5 (2026-12-25):** end a link only with `webLinkEnd()` / `webLinkEndErased()`; `webLinkTidy()` tells Go2My.Link. Members list and stop theirs on the account page (decision 0134). A reported or suspended link keeps its address after it ends (`webLinkAddressNeededSql()`, decision 0135); a suspended address is found by `suspendedAddressHash` (upgrade 0067: only where the code leads now) and `tblSuspendedAddresses` (upgrade 0071: what was reported; written by `webLinkNoteBlockedAddresses()` while the reports are still open; its `reportID` = the block ends with that address's last report, NULL = only with the suspension), also for dynamic codes (`dynamicQrSuspendedAddressRefusal()`); a report keeps the address as reported until it is dealt with (upgrade 0068) or, while the code is suspended, until the suspension is lifted (decision 0137, for appeals; shown on `/admin/abuse/`). Stage 6 (trial on alpha) needs a real Go2My.Link.
- **PHP client (2026-12-24, app integration plan stage 3):** master copies in `_includes/downloads/php-client/`, handed out by `/developers/php-client/`. A change needs a new `VERSION`, a line on the page and the new fingerprint in `tests/test_php_client.php`.
- **`GET /me` (2026-12-24, app integration plan stage 2):** `_functions/fn_api_me.php`; API keys only; counts as a use of the key, so never on a timer.
- **Sending an API request again (2026-12-24, #236):** the `Idempotency-Key` header on `/generate` and `/barcode`; `_functions/fn_api_retry.php`, upgrade `0061`. The label's row and the code are saved in one transaction. Dynamic codes refuse the header until labels cover them. See `DEV_NOTES.md`, "Sending an API request again".
- **App integration: ten review findings (2026-12-24, #225), PHP client now 1.1.0:** `CueRCodeClientError::$idempotencyKey` carries a failed `make()`'s label; a padded `idempotency_key` is refused; the API key is wrapped in `\SensitiveParameterValue` (hides it from `var_export()`/`(array)` too); a DELETE's 404 is masked as success only straight after an AMBIGUOUS prior problem (no answer, 502, 504 - never after a clear one like 429/503); `fn_log_mask.php`'s `maskSecretQueryValues()` now decodes a query-string name the way PHP itself would (`queryKeyNameAsPhpWouldRead()`) before comparing it, instead of a hard-coded list of written-out separators. See `DEV_NOTES.md`, "App integration: ten review findings". **Also flagged for the owner, not fixed:** `eraseUserAccount()` never scrubs `tblErrorLog` (only `tblActivityLog`), so an error logged while a test's `$_SERVER['REMOTE_ADDR']`/`HTTP_USER_AGENT` happen to hold an erased account's real values leaves them there permanently - likely cause of the one-off `record_keeping_real_mysql.php` failure the reviewer saw. See `.claude/HANDOFF.md` §0.
- **Second sign-in step (2026-12-26, #238, decision 0139):** `_functions/fn_second_step.php`; every way of signing in must go through `issueUserSession()` (it may answer `CUERCODE_SECOND_STEP_WAITING`: nobody is signed in; send the browser to `secondStepNextPage()`). Never call `authWriteUserSession()` elsewhere. A password reset keeps the step; `accountRemoveOtherWaysIn()` without `$keepSecondStep` ends it. Passkey records: read whole rows and ask `secondStepPasskeyWorks()`. Upgrade `0072`. See `DEV_NOTES.md`, "Second sign-in step".
