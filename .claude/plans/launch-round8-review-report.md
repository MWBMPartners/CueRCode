# Round 8 independent security review: link safety, takedowns, abuse reports and the daily email (WP4e-WP4g, #168-#170)

- **Commits reviewed:** `4365dc6..ccb1de1` (`ef7f16a`, `fd235fd`, `8f62a79`, `85e5201`, `ccb1de1`).
- **Reviewer:** Opus, independent. I wrote none of this code.
- **Date:** 2026-11-28.
- **Where I worked:** a copy exported with `git archive ccb1de1` into the session scratchpad, plus throwaway copies of it for changing code on purpose. Nothing in the main working copy was changed apart from this file, which is not committed.
- **Real services:** nothing was sent to Google, Go2My.Link or anyone else. I read five Google documentation pages with ordinary page requests (listed under "What is sound").
- **Clean-up:** my two Docker containers (`cuercode-r8rev-my84`, `cuercode-r8rev-ma106`) are stopped and removed. Every `cuercode_it_*` database I made was dropped. No server is left running.
- **Not repeated:** anything in `launch-round7-review-report.md` or `launch-codex3-report.md` (another builder is fixing those).
- **Rules and records checked:** `.claude/CLAUDE.md` code standards (prepared statements, back-quoted SQL names, full notation, file headers) and the polish rule; decisions 0023, 0024, 0027-0031, 0033-0038, 0040, 0043-0046; plan `.claude/plans/first-launch-plan.md` WP4e, WP4f, WP4g and the must-list table, items (a), (b), (e) and (f).

## Verdict

**`ccb1de1` is safe to push to the shared `work-in-progress` branch.** Pushing does not deploy, dynamic codes are off by default, Go2My.Link is not live, and none of the findings below can lose data or leak a secret.

Two conditions apply:

- **Mediums 1 to 4 must be fixed before anyone switches dynamic codes on.** Each one either lets a harmful destination stay live or lets a suspension be lost or misused.
- **Medium 6 must be fixed before `/report/` is live on any public copy.** The page appears as soon as the code is deployed, even with dynamic codes switched off.

Every Low needs a tracker issue, opened in the same action that defers it. Mediums 2, 3, 5 and 7 and Low 2 each contain a product choice. Put those to the owner as questions and record the answers in `docs/decisions/`. The Codex review is still owed under the project rules.

## What was run (fresh evidence)

- **Unit suite, PHP 8.5.12:** `php tests/run.php` gave **10835 / 10835 passed**.
- **Real-database tests:** `tools/ci/run-integration-tests.sh` on throwaway **MySQL 8.4.13** and **MariaDB 10.6.28**. **All 11 scripts passed on both** (1740 "ok" lines each, 0 failures). `dynamic_qr_abuse_real_mysql.php` ran 98 checks on each. `migrations_real_mysql.php` scenario R covers upgrade 0008 on a fresh database, an upgraded database, a run made twice and a run stopped half-way.
- **Other checks:** `php -l` on every changed PHP file found no errors. `php tools/php86-compat-scan.php` checked 230 files and found nothing. `php tools/check_site_polish.php` gave 0 problems and 9 warnings (all older legal placeholders). `openapi.json` parses.
- **My own probes:** `probes/probe_r8.php` in the scratchpad. It reuses the set-up of `dynamic_qr_abuse_real_mysql.php` and then runs the attack scenarios P1 to P7. It ran on **both** databases with the same results: **4 of my checks failed on each**. These are the findings below, not test-suite failures. `probes/urlshape.php` shows which odd destinations pass validation.
- **Mutation runs:** a protection was removed in a throwaway copy, then the whole unit suite and `dynamic_qr_abuse_real_mysql.php` were run on MySQL 8.4. The table is at the end.

## Findings

### Medium 1. An admin lifts a suspension, and one repeat report puts it straight back

- **Where:** `_functions/fn_abuse_reports.php` line 506 (the count leaves out only `dismissed` reports) and `_functions/fn_dynamic_qr_takedown.php` lines 814-821 (lifting a suspension dismisses only `new` and `reviewing` reports). An admin's own suspension also marks the open reports `actioned` (line 558).
- **Reproduction (probe P1, both databases):** three counted reports from three networks suspend a code. The admin marks the three reports "Dealt with (action taken)", which is the natural step, then lifts the suspension with a reason. **One** more report, from the first reporter's same address, suspends the code again at once: `suspended again: true`. The same happens after any admin suspension, because that marks the reports `actioned` itself.
- **Consequence:** for the rest of the 24-hour window, one person can undo an admin's decision on their own. The "3 different people" rule no longer holds. The owner is emailed again each time.
- **Fix:** when a suspension is lifted, stop **every** report in the window from counting, whatever its status. For example, set `countedForSuspension = 0` on them in the same transaction, or count only reports made after the code's last lift. Add a real-database check for this case.

### Medium 2. Reports that arrive while a suspension is being lifted are dismissed unseen, and the code goes live

- **Where:** `_functions/fn_dynamic_qr_takedown.php`. `dynamicQrSuspend()` answers "already" while the code is still marked suspended (lines 528-531). `dynamicQrRestoreLocked()` then clears the suspension and dismisses every open report (lines 805-821). The report path takes no lock that the lift respects.
- **Reproduction (probe P6, both databases):** an admin lifts a suspended code. While the change to Go2My.Link is on its way, three counted reports from three networks arrive. The result is `restore=restored`, `suspended now=false`, Go2My.Link pointing at the destination, and `reports=[{"status":"dismissed","c":3}]`.
- **Consequence:** three fresh reports, enough to suspend the code, are marked dismissed under the admin's name without anyone reading them, and the code is live. The window lasts as long as a Go2My.Link call, so it is narrow. However, the lift also dismisses any report that came in after the admin loaded the page, even with no race at all.
- **Fix:** take a time (or the highest report number) when the lift starts and dismiss only reports up to it. After the commit, count the newer reports again and suspend if they reach the limit. Better still, the screen should send the newest report number the admin saw. Deciding which reports a lift dismisses is a small product choice for the owner.

### Medium 3. With no usable Web Risk key, every new destination is let through unchecked

- **Where:** `_functions/fn_url_reputation.php` lines 637-644. With no usable key the answer is `allowed: true, verdict: unchecked`. `fn_admin_settings.php` needs the key only to switch dynamic codes **on** (line 1957). The key can still be removed ("Remove" tick) while codes are on, and nothing switches them off. A key that cannot be read (after `ENCRYPTION_KEY` changes) and a key Google refuses (billing stopped, API switched off) behave the same way.
- **Reproduction (probe P2, both databases):** with the key empty, `createDynamicRedirectForOwner()` returns `ok=true verdict=unchecked`. With the key unreadable it also returns `ok=true`.
- **Consequence:** decision 0029 "rules out ... launching dynamic QR with no automatic check". Design 2.3's let-through was meant for a provider that is down for a while, not for a site with no check set up. One wrong save, a changed encryption key or an unpaid Google bill turns the check off with no end date. The only signs are a log line every 10 minutes and the daily email.
- **Fix:** treat `not_configured` and `key_unreadable` as "refuse" at create, change and switch-on (503, "the link-safety check is not set up"). Also refuse to save a key removal while dynamic codes are on, or switch them off in the same save. Whether `key_refused` (a billing or permission fault) should refuse too is an owner question.

### Medium 4. An address that the provider answers "not valid" for gets in, and three such codes stop the daily re-check

- **Where:** `_functions/fn_url_reputation.php` lines 424-425 (`400` becomes `unknown`, so it is let through) and line 436 (any other status becomes `bad_reply`, also let through). `_functions/fn_dynamic_qr_takedown.php` lines 1224-1230 count every `unknown` answer towards "3 in a row, stop the run".
- **Reproduction (probes P3 and P4, both databases):** with a stand-in that answers 400 for three addresses, all three are created (`ok=true verdict=unchecked`). They then sit first in the re-check queue, and the run stops after them (`{"checked":3,"unchecked":3,"stoppedEarly":true,"reason":"bad_request"}`). **A fourth code whose destination is now listed is never reached and stays live.**
- **Measured half of the chain:** Google's Lookup API page says "The URL must be valid (see RFC 2396)". CueRCode accepts destinations that are not, for example `https://a.example/x{y}|z^``, `https://a.example/%zz` and `https://a.example/x\y` (`probes/urlshape.php`). **Not verified:** whether Google really answers 400 for these. I made no calls to Google, as the brief requires.
- **Consequence:** if any address that CueRCode accepts draws a 400, an attacker can (a) get a harmful page past the check for ever, because it is "unchecked" every day, and (b) with blocks of three such codes, shrink each daily re-check to the codes before the first block.
- **Fix:** do not let a per-address refusal through. Refuse 400 at create and change ("this address cannot be checked"). In the re-check, count only outage reasons (unreachable, timeout, tls_failed, unavailable, quota_exceeded, key_refused) towards stopping early. Also percent-encode or refuse characters outside RFC 3986 in `validateRedirectDestination()`.

### Medium 5. "Every code is checked every day" stops being true after 200 codes

- **Where:** `CUERCODE_TAKEDOWN_RECHECK_BATCH` is 200 (`fn_dynamic_qr_takedown.php` line 96). `docs/INSTALL.md` lines 206-212 say to run the job **once a day**.
- **Untrue text:** terms section 4.1 (`terms.php` line 227) and privacy section 5.2 (`privacy.php` around line 427) say every address is checked "once a day while it is in use". The owner's suspension email says "This check runs every day on every dynamic code" (`fn_dynamic_qr_takedown.php` line 193). The plan (WP4e) says "a daily re-check of every active destination".
- **Consequence:** at 3 codes each, about 67 members fill the daily allowance. With 2,000 codes, each is re-checked only every 10 days, so a destination that turns bad can stay live that long, and the public pages say otherwise.
- **Fix:** run batches until nothing is due, within a time limit. Or tell `INSTALL.md` to run the job every hour, which is safe because codes checked in the last 20 hours are skipped and the email is limited to one every 20 hours. Then make the wording match. Quota is not the limit: 6000 look-ups a minute per Google Cloud project.

### Medium 6. A flood of reports from one person hides real reports

- **Where:**
  - The per-address limit counts an IPv6 address as its /64 (`fn_abuse_reports.php` lines 400-410). One ordinary /48 holds 65,536 /64s, so one person on one connection is effectively unlimited.
  - The no-JavaScript button stores a report with **no** human check at all (`report/index.php` line 89). It is not counted, but it is stored, emailed and listed. Reports about codes that do not exist are stored too.
  - The abuse-mailbox limit is site-wide: past 30 reports an hour, **no** report is emailed (lines 576-585).
  - `/admin/abuse/` shows only the newest 100 open reports (`admin/abuse/index.php` line 139), with no paging, filter or bulk action.
  - Open reports are never cleared. Decision 0046 covers only reports that have been dealt with.
- **Consequence:** at a few dozen requests an hour, one person stops every report email and pushes real reports off the admin screen. That breaks the "we act within one working day" promise (decision 0034) without anyone noticing. The junk reports, and any email address typed into them, are kept with no end date. The daily email's "most reported codes" list can be filled with junk too. Decision 0044 accepted this kind of using-up only for the no-JavaScript sign-in route.
- **Fix:** also limit per IPv6 /48 and IPv4 /24, and add a site-wide hourly cap on reports that are not counted or are about unknown codes. On the admin screen, list reports about real codes first, group them by code, add paging and allow bulk dismissal of unknown-code reports. Give never-handled unknown-code reports an end date (an owner question under 0046).

### Medium 7. While the human check is switched off, a script with three addresses can suspend any code

- **Where:** `humanCheckVerifyRequest()` returns `ok` when the check is off, so the report counts (`report/index.php` line 27 says so on purpose). `adminSettingsDynamicSwitchOnProblem()` (`fn_admin_settings.php` line 1909) does not require the human check before dynamic codes can be switched on. The check is "off until keys exist" (WP3).
- **Consequence:** three addresses in three different /24 networks (a phone, a home connection and a cheap proxy) are enough for a script to suspend any code, as often as it likes. The owner's rule (decision 0034) is about **people**. The plan (WP4f) puts the report form "with the human check (WP3)".
- **Fix (owner question):** either dynamic codes cannot be switched on while the human check is off, or reports never count while the check is off (a person still reads them). Recommended: the first, because it also keeps sign-up protected.

### Low 1. An owner whose code was suspended after reports can make a new code to the same destination

- **Reproduction (probe P5):** three reports suspend a code, and the same owner then makes a new code to the same address: `ok=true`. Only Web Risk listings carry over (through the record of harmful answers). Report-based and admin suspensions do not.
- **Fix:** remember the destination (or its website) of every report or admin suspension. Then refuse new codes and changes to it for that owner, or hold them for an admin. The daily email could flag new codes to such destinations.

### Low 2. Other services' short links and open redirects are accepted, so Web Risk sees only the first hop

- **Where:** `validateRedirectDestination()` refuses only CueRCode's and Go2My.Link's own short-link addresses. `https://bit.ly/...`, `https://t.co/...` and `https://www.google.com/url?q=https://evil.example` all pass (`probes/urlshape.php`).
- **Consequence:** a harmful page behind another service's short link usually passes the check at create and every day afterwards. This is the "redirect chain" gap.
- **Fix (owner question):** an admin-editable list of public short-link services that are refused, seeded with the common ones. Following redirects from the server is not recommended, because it is a request-forgery risk.

### Low 3. The daily job's lock is shared by every database on the server

- **Where:** `_includes/cron/dynamic_qr_daily.php` lines 127 and 210 use the fixed name `cuercode_dynamic_daily`. Probe P7: a connection on another database cannot take it while this one holds it (`gets: 0`). The project's other locks fold the database name in (`fn_migrations.php` review F6, and `CUERCODE_EMAIL_QUEUE_LOCK_NAME_SQL` in `fn_email.php` line 1073).
- **Consequence:** if alpha, beta and live run their daily jobs at the same time on one database server, all but one exit with "another run is still working", every day.
- **Fix:** use `CONCAT(?, LEFT(SHA2(COALESCE(DATABASE(), ''), 256), 32))`, as the email queue does.

### Low 4. The tidy step can make a suspended code live on Go2My.Link

- **Where:** `fn_api_redirects.php` lines 1390-1391 choose every `pending` row, suspended or not, and create the link with its destination.
- **Consequence:** an admin suspends a code while it is still pending. The tidy step (cron Step 9) then creates it pointing at the destination, and the takedown only follows in Step 10. If Step 10 cannot send it straight away (the owner's lock is busy, or Go2My.Link refuses), the destination stays live until a later run.
- **Fix:** the tidy step should create a suspended row pointing at the neutral page.

### Low 5. The comparison with Go2My.Link always looks at the same first 500 codes

- **Where:** `fn_dynamic_qr_monitor.php` line 179 (`ORDER BY redirectID LIMIT 500`).
- **Consequence:** codes after the 500th (the newest, which is where abuse tends to be) are never compared. A suspended code that Go2My.Link points elsewhere is then never sent again. The email does say how many were not compared.
- **Fix:** keep a "last compared" time and compare the oldest first.

### Low 6. Twenty-five stuck takedowns can block every newer one

- **Where:** `fn_dynamic_qr_takedown.php` line 1032 retries the oldest 25 waiting takedowns, by suspension time, every minute.
- **Consequence:** if 25 rows keep failing (for example, Go2My.Link keeps refusing those links), newer takedowns are never tried.
- **Fix:** order by the last attempt time, or move a failed row to the back.

### Low 7. Some protections can be removed without any test failing, and the CHANGELOG says otherwise

- See the mutation table: M1 (counting reports sent while the check is unreachable), M2 (the abuse-mailbox hourly cap) and M3 (Google's "must not cache past this timestamp" rule) survive both test suites, along with the others marked "not caught".
- **Untrue text:** `CHANGELOG.md` line 26 says "Removing each protection (... counting no-JavaScript reports ...) made a test fail", and line 39 says the same of "Google's cache rule". The provider-unreachable path and the expiry half of the cache rule are not covered.
- **Fix:** add the missing checks (an unreachable stand-in on `/report/`, an expired hit, more than 30 reports in an hour), or reword those lines.

### Low 8. The privacy page says the fingerprints "cannot be turned back into the address"

- **Where:** `privacy.php` lines 446-447.
- **Consequence:** that is true only for someone without the server's `ENCRYPTION_KEY`. Anyone with the key can reverse the network fingerprint of an IPv4 address by trying the 16.7 million /24 networks, and the address fingerprint by trying the 4.3 billion addresses.
- **Fix:** say "cannot be turned back into the address without a secret key held only on our server". The code comment already says it this way.

### Low 9. Every report scans the whole reports table

- **Where:** `fn_abuse_reports.php` line 576 counts `WHERE createdAt >= ...` across all reports, but no index on `tblAbuseReports` starts with `createdAt` (upgrade 0007 lines 188-192). The daily email's report queries do the same. Bare records are kept for ever.
- **Fix:** add an index on `createdAt` in a new upgrade (0009). Upgrade 0008 must not be edited (DEV_NOTES rule; decision 0036 was a one-off).

### Info

1. **Bidi and invisible characters:** report descriptions may contain them (for example U+202E, which reverses text). Suspension notes refuse them. They are shown to admins, so the same rule could apply to both.
2. **Links in the abuse email:** what a reporter writes reaches the abuse mailbox as plain text. Mail programs often turn addresses in it into links, and only the destination is written so it is not a link. Consider applying `dynamicQrDefangUrl()` to anything that looks like an address in the description.
3. **Test copies and the real mailbox:** a test copy's daily email goes to the abuse mailbox setting, which defaults to the real `abuse@cuercode.net`, and its subject does not name the copy. Add `CUERCODE_SITE_COPY` to the subject.
4. **No cap on Web Risk spending:** each distinct destination change is one look-up, and nothing caps the total per day. I did not read Google's price page. Consider a daily cap per account.
5. **Reporter email in the email queue:** the reporter's email address and description sit unencrypted in `tblEmailQueue.paramsJSON` until the email is sent, which is cleared on send (`fn_email.php` line 3496). The privacy page's "stored encrypted" refers to the report row, which is accurate. This is a note, not a fault.

## What is sound (re-proved now)

- **The Web Risk request and reply follow Google's own pages**, read today:
  - Pages: `cloud.google.com/web-risk/docs/lookup-api`, `.../reference/rest/v1/uris/search`, `.../web-risk/docs/caching`, `.../web-risk/quotas` and `cloud.google.com/docs/authentication/api-keys-use`.
  - The request: GET `uris:search` with an empty body, the address URL-encoded (`rawurlencode`) as "uri", and `threatTypes` repeated (the page's own example). The key goes only in `x-goog-api-key`, which is the page's advice, never `key=`.
  - The reply: `{}` means safe. `threat.threatTypes` means unsafe. A missing or empty `threatTypes` means safe ("might be empty if the URI is on no list").
  - Caching: `expireTime` (RFC 3339, up to nine decimals) is respected and never cached past, as the reference requires ("must not cache this response past this timestamp"). It is capped at one day.
  - The quota of 6000 look-ups a minute is quoted correctly.
- **No way to make the cache allow something:** only "unsafe" answers are kept, keyed by the exact address. A safe answer is never cached, so the cache cannot be used to let something through.
- **The order of a takedown:** the code is marked here first, together with its admin-log row in one transaction. Then Go2My.Link is told under the owner's lock, and anything unconfirmed is sent again every minute. The owner's race (rule 12) sends it again (scenario F). The cron copy marker gates every outside call.
- **The owner cannot undo a suspension** by changing the destination or by switching the code off and on: the planner refuses, and the database update has a `suspendedAt IS NULL` guard (scenario D). Account erasure anonymises the account and leaves the codes in place, so they are still checked and can still be reported.
- **Counting reports:**
  - Only reports that passed the human check count. Address and network are both required. The limit per /64 is applied before the check. Dismissed reports do not count.
  - The reporter always gets the same answer, after at least 0.4 seconds, padded on every POST path.
  - No email ever goes to the reporter. The owner never sees who reported or what they wrote.
- **Admin and output safety:**
  - Every value on `/admin/abuse/`, `/report/` and `/unavailable/` is escaped, and every email line goes through `emailEscape()`.
  - Admin changes need CSRF, Origin and a fresh password (mutation M5 caught). Each is checked again against the database and written to the admin change log. Destinations are never shown as links.
- **Decision 0046 clean-up:** the email address, description and both fingerprints are removed (mutation M4 caught).
- **Upgrade 0008** works on fresh, upgraded and re-run databases on both servers, and stopped half-way it finishes on the next run.
- **No key in any log line** (the script's own check passed). Cron output contains counts and reasons only.
- **House rules:** every SQL name is back-quoted, every query is prepared, there is no shorthand, and file headers are present.

## Mutation table (whole unit suite + `dynamic_qr_abuse_real_mysql.php`, MySQL 8.4)

| Mutation (removed in a copy) | Unit | Real DB |
|---|---|---|
| M1 a report sent while the human check is unreachable counts (`report/index.php` line 99) | survived | **survived** |
| M2 abuse-mailbox hourly cap removed (`fn_abuse_reports.php` line 585) | survived | **survived** |
| M3 cache ignores Google's expiry (`fn_url_reputation.php` line 857) | survived | **survived** |
| M4 the network fingerprint is not cleared at 12 months | survived | **caught** |
| M5 `/admin/abuse/` without a fresh password | **caught** | **caught** |
| M6 lifting does not dismiss open reports | survived | **caught** |
| M7 the one-day cap on the cache time removed | **caught** | survived |
| M8 owner emailed for every report | survived | **caught** |
| M9 re-check also picks suspended codes | survived | survived (harmless: the suspension answers "already") |
| M10 the 0.4-second minimum answer time removed | **caught** | **caught** |

## Not checked

- **Real Google:** whether Google answers 400 for the odd addresses in Medium 4. No call was made, by design.
- **Real Go2My.Link:** I used only the scripted stand-in in the real-database script.
- **Real browser:** no real-browser pass of `/report/`, `/unavailable/` or `/admin/abuse/` at the six screen sizes (the #137 human-eye part). The page code was only read and rendered through the test's child processes.
- **Turnstile, reCAPTCHA and hCaptcha** with real keys.
- **MySQL 8.0:** the CI also runs it; I ran only 8.4 and MariaDB 10.6.
- **Load:** cron run times on thousands of codes were worked out from the code, not measured.
