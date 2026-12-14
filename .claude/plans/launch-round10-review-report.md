# Round 10 independent review: the round-eight and round-nine fixes, upgrade 0009, decisions 0048 and 0049

- **Commits reviewed:** `931db8b..8a69566` (16 commits, `d74cc79` to `8a69566`).
- **Reviewer:** Opus, independent. I wrote none of this code.
- **Date:** 2026-11-29.
- **Where I worked:** a copy exported with `git archive 8a69566`, plus throwaway copies of it for the probes and mutations. Nothing in the main working copy was changed apart from this file, which is not committed.
- **Real services:** nothing was sent to Google, Go2My.Link or anyone else. Every outside answer came from the project's own stand-ins.
- **Clean-up:** my two Docker containers (`r10-cuercode-it-my84`, `r10-cuercode-it-ma106`) are stopped and removed, which removed every `cuercode_it_*` database on them. No other container was touched. No PHP or stand-in server of mine is left running (checked with `ps`).
- **A note on the scratchpad.** The session scratchpad turned out to be shared with other agents. It was not the new, empty folder the brief asked for. I moved my work into a new empty folder (`r10rev-7f3k`) part-way through. Before that:
  - My mutation copies sat inside a `mut/` folder that another agent was using. One of my runs (m09) lost its copy, so I ran it again.
  - I created a folder called `probecopy` after a `rm -rf probecopy`. If another agent had a folder with that name, it was replaced.
  - Nothing else was deleted.
- **Rules and records checked:**
  - `.claude/CLAUDE.md` code standards: prepared statements, back-quoted SQL names, full notation and file headers.
  - The polish rule (#137).
  - Decisions 0029, 0034, 0046, 0047, 0048 and 0049.
  - Round-eight report: Mediums 1-7, Lows 1-9 and Info 1-5.
  - Round-nine report: Medium 1, Low 1, and Info 5, 6 and 8.

## Verdict

**`8a69566` is safe to push to the shared `work-in-progress` branch.**

- Pushing does not deploy.
- Dynamic codes are off by default.
- `/report/` now stays hidden until dynamic codes have been switched on.
- Go2My.Link is not live.
- None of the findings below can reach a visitor, lose stored data or leak a secret today.

**Nothing here blocks the later `work-in-progress → alpha` pull request either.** Dynamic codes stay off on alpha.

Conditions:

- **Medium 1 must be fixed before anyone switches dynamic codes on.** It is a gap opened by the fix for round-eight Medium 6. It also makes decision 0048's own words ("reports are still received and emailed") untrue.
- Each Low needs a tracker issue in the same action that defers it.
- The Codex review of this range is still owed under the project rules.

## What was run (fresh evidence, today)

- **Unit suite, PHP 8.5.12 (macOS):** `php tests/run.php` gave **11159 / 11159 passed**.
- **Real-database tests:** `tools/ci/run-integration-tests.sh` on throwaway **MySQL 8.4.13** and **MariaDB 10.6.28**.
  - **All 11 scripts passed on both**, with 1869 "ok" lines each.
  - `dynamic_qr_abuse_real_mysql.php` ran 175 checks and `dynamic_qr_real_mysql.php` ran 169, all passing.
  - These suites contain the original round-eight reproductions (Mediums 1-4, Medium 6 and Lows 1-6) and the round-nine ones (Medium 1 for all four held reasons, and Low 1). Each now passes.
- **Other checks:**
  - `php -l` found no errors in any changed PHP file.
  - `php tools/php86-compat-scan.php` checked 231 files and found nothing.
  - `php tools/check_site_polish.php` found 0 problems and 9 warnings (all older legal placeholders).
  - `openapi.json` parses.
- **My probes** (in `r10rev-7f3k`):
  - `probes/pure.php`: 36 destination addresses through `dynamicQrPrepareDestination()` and `validateRedirectDestination()` with the default refused list. It also checks the human-check switch-on test with the published test keys, and the defanging.
  - `probecopy/tests/integration/probe_r10_real_mysql.php`: the abuse script's own set-up, then scenarios P1-P4. It was run on **both** databases, with the same results.
- **Mutations:** 14 protections were removed one at a time in throwaway copies. After each, the whole unit suite ran, plus the matching real-database script on MySQL 8.4. **All 14 were caught** (table at the end).

## Findings

### Medium 1. One person can stop every report that has not passed the human check from being kept: no-JavaScript reports, reports during an outage, and every report while the check is off

- **Where:** `_functions/fn_abuse_reports.php`, `abuseReportSubmit()`, line 660:
  `if ((!$counted || $row === null) && abuseReportUncountedLastHour() >= (int) $settings['uncountedPerHour']) { ... return $result; }`
  - The site-wide hourly number (30 by default) covers every report that is "not counted". That includes reports about **real** codes, not only junk about codes that do not exist.
  - Past the number, the report is **not stored, not emailed and not listed**. The reporter still sees the usual thank-you.
- **Reproduction (probe P1, MySQL 8.4 and MariaDB 10.6, same result):**
  1. 30 no-JavaScript reports about made-up codes are sent from 3 IPv6 /48 networks, with 2 /64s in each and 5 per /64. **Every one passes the page's own limits** (`abuseReportRateAllowed` and `abuseReportNetworkRateAllowed`: 30 of 30), and all 30 are stored.
  2. Then a real no-JavaScript report about a real code arrives (`known=true`). Result: **`stored=false`, 0 emails, 0 rows kept for that code.**
  3. The same happens with the human check **switched off** (decision 0048's own case: `abuseReportCheckOutcome('off')` gives `counted=false`, then `stored=false`).
  4. The same happens with the provider **down** (`stored=false`).
  5. Only a report that passed the check is still stored.
- **Consequence:**
  - For an hour at a time, one person can silently drop every report from visitors without JavaScript and every report sent during a human-check outage. Three cheap servers, or one IPv6 customer with three /48s, are enough.
  - While the human check is switched off, which decision 0048 allows after switch-on, nothing at all reaches the mailbox, the admin screen or the daily email. That breaks the "we act within one working day" promise (decision 0034) without anyone noticing.
- **Untrue text it causes:**
  - Decision 0048: "If it is later switched off, reports are still received and emailed".
  - The `CHANGELOG.md` entry ("if it is later off, not set up or not working, reports are still kept and emailed but never count").
  - `docs/INSTALL.md` ("If the human check is switched off later, reports are still kept and emailed").
  - The settings help for `abuse_report_uncounted_per_hour` does say that reports past the number are not kept, so an admin who reads it can know.
- **Why it was not caught:** scenario H checks that the cap drops junk and keeps a **counted** real report. It never sends an uncounted report about a real code after the cap is reached.
- **Fix:**
  - Apply the storage cap only to reports that name no code here (`redirectID IS NULL`).
  - Always store a report about a real code, counted or not. The admin screen already groups those by code with the code's own heading, so they cannot bury other codes. The email cap already keeps the mailbox readable.
  - If a cap on uncounted reports about real codes is still wanted, make it per code, not site-wide.
  - Add a real-database check: fill the cap with junk, then send an uncounted report about a real code, and expect it to be stored.

### Low 1. A lift sent without `seen_report` is undone at once by the reports that caused the suspension, and the message blames reports "sent while it was being lifted"

- **Where:**
  - `public_html/admin/abuse/index.php` line 108: a missing or odd `seen_report` becomes 0.
  - `_functions/fn_dynamic_qr_takedown.php` line 741: `$reportsUpTo = min($reportsUpTo, 0)`, so `reportsCountAfterID = 0`.
  - The same file, line 784: the message.
- **Reproduction (probe P2, both databases):**
  1. Three counted reports suspend a code, and the admin marks them "actioned".
  2. `dynamicQrRestore(..., ['seenReportID' => 0])` gives `ok=true`, but straight afterwards `suspendedAt` is set again.
  3. The message says: "Reports sent while it was being lifted have suspended it again". No report was sent during the lift: the three old ones were counted again.
- **Who can reach it:** only a Global Admin, with a form that lacks the field. For example, an `/admin/abuse/` page loaded before this code was deployed, or an edited form. The real form always sends `seen_report`, as scenario J checks.
- **Fix:**
  - Refuse a lift without a valid `seen_report` ("reload the page and try again").
  - Or take the counting cut-off from the newest report at the start of the lift, and use `seen_report` only to decide which reports are dismissed.
  - Word the message "reports sent after this page was shown", which is also true for reports sent between loading the page and pressing the button.

### Low 2. Decision 0048 is met by the providers' published "always passes" test keys

- **Where:** `_functions/fn_admin_settings.php` line 1918, `adminSettingsHumanCheckSwitchProblem()`. It accepts any `humanCheckPlan()` state `on`.
- **Reproduction (`probes/pure.php`):** with Turnstile's published test keys (site key `1x00000000000000000000AA`, secret `1x0000000000000000000000000000000AA`), the plan is `on` and the switch-on problem is `""`. Cloudflare documents that secret as passing every token. A script with three networks can then suspend any code automatically, which is the case decision 0048 rules out. The settings page shows a warning about test keys, but the switch does not stop.
- **Fix:** refuse dynamic codes while a provider in use has `isTestKey` or `siteKeyIsTest` (`humanCheckProviderFacts()`), at least when `CUERCODE_SITE_COPY` is `live`. Alternatively, `abuseReportCheckOutcome()` could treat a pass made with a test key as not counted.

### Low 3. The starting list of refused short-link services misses common open redirects, and a name/path entry cannot cover a family of names

- **Measured (`probes/pure.php`, default list):** these are **accepted**:
  - `https://google.co.uk/url?q=https://evil.example` and `https://www.google.de/url?q=x`. Google runs about 190 country names, and an entry cannot say "google.*".
  - `https://facebook.com/l.php?u=x` (Facebook's link shim on the main name).
  - `https://j.mp/abc` (Bitly's second short name).
  - `https://google.com/url;x?q=x`. **Not verified:** whether Google treats `/url;x` as `/url`. No request was made.
- **Measured as refused:** `bit.ly` in every case form, with a trailing dot and with `:443`; `google.com/url` with `/URL`, `/%75rl`, `/./url`, `/a/../url`, `//url` and `/url/`; `youtube.com/redirect`; `l.facebook.com`. A user part (`x@bit.ly`) is refused earlier, for having credentials in the address.
- **Consequence:** decision 0049 asks for "a list of well-known short-link services", so this is list content, editable by a Global Admin. However, the Google country names are the best-known open redirect there is, and the list format cannot express them.
- **Fix:**
  - Add `j.mp` and `facebook.com/l.php` to the seed (in a new upgrade, never by editing 0009) and to `CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS`.
  - Either support a "any country name" form (for example `google.*/url`), or seed the main Google country names.
  - Consider matching a last path segment up to a `;`.

### Low 4. `sitemap.xml` still lists `/report/` while that page answers "not found"

- **Where:** `public_html/sitemap.xml` line 24.
- **Consequence:** search engines report a listed address that is not found. The polish script does not catch this, because it checks that sitemap entries are pages that exist as files, not what they answer.
- **Fix:** leave `/report/` out of the sitemap until the page is shown (or generate the sitemap). Re-add it when dynamic codes launch.

### Info

1. **A suspended code's twin stays live (probe P3).** Round-eight Low 1's fix stops the owner making a new code, or changing a code, to the same website (`DESTINATION_ON_SUSPENDED_CODE`, re-proved). An existing second code of the same owner to `sib-evil.example` stays live, and the owner can still switch it off and on. Consider listing the owner's other codes on the same website in the suspension email and on `/admin/abuse/`.
2. **Defanging** turns `https://evil.example/login` into `https[:]//evil[.]example/login` and `www.bad-site.co.uk` into `www[.]bad-site[.]co[.]uk`. It leaves bare IPv4 addresses such as `1.2.3.4/x` alone, and some mail programs turn those into links.
3. **If Google answered 400 to every request** (for example after a change to its API), the daily re-check would not stop early. It would report every code as "refused as not a valid address" instead of an outage. That fails safe, because new destinations are refused, but the email wording would point the wrong way.
4. **The decision index rows for 0047, 0048 and 0049 still say only "Current".** Each file still says "Implemented in: not yet built". Round-nine Info 6 suggested noting the implementing commit in the index, as row 0004 does.
5. **A lift does not run `validateRedirectDestination()` again.** A code made before decision 0049 that points at `bit.ly` could be lifted. This is moot today, because no dynamic code has existed in production.
6. **Cosmetic:** in the docblock of `public_html/report/index.php`, the new "It is not found until..." bullet sits between the `@see` lines.

## What is sound (re-proved now)

- **Round-eight Mediums 1 and 2 (counting after a lift):**
  - `abuseReportEvaluate()` ignores reports up to `reportsCountAfterID`. One repeat report after a lift no longer re-suspends, after a report-based or an admin suspension.
  - Reports sent during the lift stay `new`, are not dismissed, and re-suspend the code straight after.
  - The lift form sends the newest report number shown.
  - Mutations m01 and m02 are each caught by 3 real-database checks.
- **Round-eight Medium 3 (no working check):**
  - No key, an unreadable key and a key Google refuses all give 503 `LINK_SAFETY_UNAVAILABLE` at create, change and lift. Nothing reaches Go2My.Link.
  - The key cannot be removed while dynamic codes are on, on the form or in `adminSaveSetting()` itself.
  - Mutations m03 and m11 are caught.
- **Round-eight Medium 4 (addresses Google refuses):**
  - A 400 or any other 4xx (not 401, 403 or 429) gives 422 `DESTINATION_NOT_CHECKABLE`.
  - The RFC 3986 check refuses `{ } | \ ^ " \``, a bad `%`, and a space after preparation.
  - In the re-check, a refused address does not count towards stopping early, so the listed code behind three refused ones is suspended.
  - Mutations m13 and m14 are caught.
- **Round-eight Medium 5 (every code every day):**
  - `dynamicQrRecheckAllDue()` loops until nothing is due, within 15 minutes, and says how many are left.
  - `safetyCheckedAt` is written for every answer, so the loop always moves on and cannot ask about the same rows again.
  - Mutation m08 is caught.
- **Round-eight Medium 6, the parts that work:**
  - The per-/48 and per-/24 limit (mutation m09 caught).
  - The admin list puts real codes first, grouped by code, 50 a page.
  - One-press dismissal of unknown-code reports needs CSRF, Origin and a fresh password (`adminCheckPost(..., true)`), and writes one audit row.
  - Every counted report about a real code is always stored and emailed.
  - Text-reversing and invisible characters are refused in descriptions.
- **Round-eight Medium 7 / decision 0048:**
  - Only `reason === 'passed'` with `ok === true` counts. `off`, `unavailable`, `misconfigured` and `store_unavailable` are kept but not counted, and everything else is refused.
  - The report purpose cannot reach `outage_signin`.
  - The switch-on refuses while the check is off (mutations m04 and m05 caught; see Low 2 for test keys).
- **Decision 0049 matching:** capitals, a trailing dot, a port, sub-names, and paths that are encoded, use dot segments or repeat slashes are all matched (mutation m12 caught by 4 unit checks). The upgrade 0009 seed equals the constant (a test compares them). A saved list that cannot be read falls back to the starting list.
- **Round-nine Medium 1 (held links):**
  - For `link_not_proven`, `code_mismatch`, `already_linked` and `code_not_kept`, the code is suspended here and not marked applied. No PUT is sent by the takedown, the every-minute retry or the lift, and the abuse mailbox is told what to do on the dashboard.
  - `domain_unconfirmed` is still taken down.
  - Probe P4: the held code also appears in the daily email.
  - Mutation m06 is caught by 20 real-database and 16 unit checks.
- **Round-nine Low 1 (out of step):** an unchanged request is sent while the row is marked out of step. A refusal never clears the mark. The lost-answer case is now marked `change_unconfirmed`, and the daily re-check also checks the address that may be live. Mutation m07 is caught.
- **Lows 3-6:**
  - The daily lock is per database. Another database on the same server takes its own lock at the same time.
  - The tidy step settles a suspended pending code on the neutral page.
  - The comparison orders by `monitorComparedAt`.
  - Takedown retries order by `suspensionTriedAt`, never tried first.
- **Upgrade 0009** is covered by `migrations_real_mysql.php` on both servers (fresh, upgraded, run twice and stopped half-way), which passed.
- **The hidden report page:** it answers with the site's 404 page, and the footer, terms and privacy pages do not link to it. It stays shown once any code exists. A database error shows it, which is the safe direction.
- **Round-nine Info 5 and 8:** deleting or relabelling a dynamic code's picture needs the `dynamic` scope. The aliases in `fetchQrCodeRowByUuid()` are back-quoted.
- **House rules in the changed code:** every query is prepared, every SQL name and alias is back-quoted, there is no shorthand, and file headers are present.

## Mutation table (whole unit suite + the named real-database script, MySQL 8.4)

| Mutation (removed in a copy) | Unit | Real DB |
|---|---|---|
| m01 counting ignores `reportsCountAfterID` | survived | **caught** (abuse, 3+) |
| m02 a lift dismisses every open report, not only those seen | survived | **caught** (abuse, 3) |
| m03 a key Google refuses lets destinations through | **caught** (4) | **caught** (abuse, 1) |
| m04 a report with the check "off" counts | **caught** (4) | **caught** (abuse, 1) |
| m05 switch-on ignores the human check | **caught** (6) | **caught** (dynamic, 1) |
| m06 every held link treated as ours | **caught** (16) | **caught** (abuse, 20) |
| m07 `forceRemote` ignored | **caught** (4) | **caught** (dynamic, 1) |
| m08 the daily re-check runs one batch only | survived | **caught** (abuse, 2) |
| m09 the per-network limit always allows | survived | **caught** (abuse, 2) |
| m10 the site-wide uncounted cap removed | survived | **caught** (abuse, 1) |
| m11 the in-save key-removal guard removed | survived | **caught** (dynamic, 1) |
| m12 path matching without decoding | **caught** (4) | survived |
| m13 a refused address counts towards stopping early | survived | **caught** (abuse, 2) |
| m14 the RFC 3986 character check removed | **caught** (14) | survived |

## Not checked

- **Real Google:** whether Google answers 400 for the addresses now refused, and whether it reads `/url;x` as `/url`. No call was made, by design.
- **Real Go2My.Link:** only the scripted stand-in was used.
- **Real browser:** no pass of `/admin/abuse/` (new grouping, paging and the dismiss button) or the hidden `/report/` at the six screen sizes. This is the #137 human-eye part.
- **Turnstile, reCAPTCHA and hCaptcha** with real keys.
- **MySQL 8.0:** CI runs it; I ran 8.4 and MariaDB 10.6 only.
- **The tracker:** I did not check on GitHub whether the round-eight deferrals have issues (for example the owner question on an end date for unknown-code reports; the builder has an uncommitted decision 0051 on it, outside this range).
- **Load:** how many codes 15 minutes covers was not measured.
