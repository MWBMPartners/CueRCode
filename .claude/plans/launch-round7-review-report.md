# Round 7 independent security review: dynamic QR create, change and switch-off (WP4c, #166) and the #181 fixes

- **Commits reviewed:** `82855d0..4365dc6` (`62d30d4`, `3534fe7`, `fb99e7d`, `4ada0a7`, `4365dc6`).
- **Reviewer:** Opus, independent. I wrote none of this code.
- **Date:** 2026-11-28.
- **Where I worked:** three copies exported with `git archive 4365dc6` into the session scratchpad (one clean, two for changing code on purpose to see whether tests notice). Nothing in the main working copy was changed apart from this file, which is not committed.
- **Go2My.Link:** read only, with `git show`, on `feat/2026-09-21-linkspage-and-sweep` (`f69b197`).
- **Real services:** nothing was sent to any.
- **Clean-up:** my two Docker containers (`r7-cuercode-it-mysql84`, `r7-cuercode-it-maria106`) are removed. No stand-in server or PHP web server is left running. Every `cuercode_it_r7_*` database was dropped.
- **Rules checked:** `.claude/CLAUDE.md` code standards (prepared statements, back-quoted SQL names, no shorthand, file headers); decisions 0023, 0027, 0028, 0030, 0031, 0045; plan `.claude/plans/first-launch-plan.md` WP4c "done when"; round 6 Low 1-5.

## Verdict

**`4365dc6` is safe to push to the shared `work-in-progress` branch.**

- Dynamic codes stay off by default (`dynamic_qr_enabled` = 0), Go2My.Link is not live, and switching on needs a passing connection test. So nothing below can reach visitors today.
- **Medium 1 must be fixed before anyone switches dynamic codes on.** It makes a code send people to a different website from the one the member typed.
- The Low findings should become tracker issues in the same action.
- The Codex review is still owed under the project rules.

## What was run (fresh evidence)

- **Unit suite, PHP 8.5.12:** `php tests/run.php` gave **10449 / 10449 passed** in 65 files. (tests/README says 10450; see Info 7.)
- **Real-database tests:** `tools/ci/run-integration-tests.sh` on throwaway **MySQL 8.4** and **MariaDB 10.6**. **All 10 scripts passed on each** (1625 "ok" lines each, 0 failures). `dynamic_qr_real_mysql.php`: 127 checks, all passed, on both.
- **Other checks:** `php -l` on every changed PHP file: no errors. `php tools/php86-compat-scan.php`: 216 files, 0 findings. `php tools/check_site_polish.php`: 0 problems (9 warnings, all older legal placeholders). `openapi.json` parses.
- **My own probes** (scratchpad `probes/`): `dest.php` (destination preparation and checks), an end-to-end create on MariaDB 10.6 through `createDynamicRedirectForOwner()` and the test's stand-in Go2My.Link, and `switch_race.php` (the admin switch's two SQL queries on MariaDB 10.6).
- **Mutation runs** (a protection removed in a copy, then the tests run): 26 against the unit tests and 19 against the real-database script on MySQL 8.4.

## Findings

### Medium 1. The new encoding step silently deletes letters from the website name, so the code goes to a different website

- **Where:**
  - `_functions/fn_go2mylink.php` `go2mylinkEncodeDestination()`, lines 351-378. Line 372 runs `FILTER_SANITIZE_URL` over the WHOLE address, host included. That filter deletes every non-English byte and every space.
  - `_functions/fn_redirects.php` `dynamicQrPrepareDestination()`, lines 809-816, calls it on the typed text BEFORE `validateRedirectDestination()`.
  - Callers: `fn_api_redirects.php` line 671 (create) and `fn_redirects.php` line 931 (change).
- **Reproduction:**
  - `probes/dest.php`: `https://exämple.com/` becomes `https://exmple.com/`. `https://pаypal.com/login` (Cyrillic "а") becomes `https://pypal.com/login`. `https://ex ample.com/` becomes `https://example.com/`. `https://qrmy。link/x` becomes `https://qrmylink/x`. All are accepted.
  - End to end on MariaDB 10.6: `createDynamicRedirectForOwner()` with `https://bücher.de/menü` gave `ok=true`, state `active`, and **stored and sent to Go2My.Link `https://bcher.de/men%C3%BC`**.
- **Why this is new:** the validator's own step (f) would have turned `bücher.de` into `xn--bcher-kva.de`. It never sees the letters now, because they have already gone.
- **Go2My.Link does not do this.** Its `g2ml_sanitiseURL()` (`web/_functions/security.php`) and `g2ml_urlToAscii()` (`web/_functions/url_ascii.php`) convert a non-English host to its `xn--` form or refuse it. They refuse a space in the host. Their comment says "Letters are never silently deleted". CueRCode's copy kept only the part after the host.
- **Consequence:** a member who types a web address with non-English letters gets a working code that sends every scan to another domain, which may belong to someone else. A space in the host is also joined up without warning. The member is not told. The function's own comment ("nothing is ever silently removed") is untrue.
- **Fix:**
  - In `go2mylinkEncodeDestination()`, never let `FILTER_SANITIZE_URL` touch the scheme and host. Encode and filter only the part after the host.
  - Leave a non-English host for the validator's `idn_to_ascii()` step, or refuse it. Refuse a space or a non-English letter in the user-info or port part, as Go2My.Link does.
  - Refuse (do not "repair") any address whose host the encoding step would change.
  - Add tests: `https://bücher.de/` becomes `https://xn--bcher-kva.de/`; `https://ex ample.com/` is refused; `https://exämple.com/` is never stored as `exmple.com`.

### Low 1. A trailing dot gets a short link past the new short-link refusal

- **Where:** `fn_redirects.php` lines 508-534. The new step e2 and the older `/r/` self-link step compare the host exactly, so `qrmy.link.` matches neither `qrmy.link` nor `*.qrmy.link`.
- **Reproduction:**
  - `probes/dest.php`: `https://qrmy.link./Ab3dE9x`, `https://alpha.qrmy.link./x`, `https://g2my.link./abc` and `https://cuercode.net./r/abc` are all VALID.
  - End to end on MariaDB 10.6: `https://qrmy.link./Zz9yY8x` was made `active` and sent to the stand-in Go2My.Link.
- **Consequence:** a dynamic code can send people on to another short link, which is the chain step e2 was added to stop. Go2My.Link's #205 check strips a trailing dot, but #205 is only on Go2My.Link's feature branch, not its `alpha` (plan section 0.2). So CueRCode's own check is the one that counts today.
- **Fix:** `rtrim($host, '.')` before steps e and e2 (and before the IP check), plus a test for each of the hosts above.

### Low 2. Number-style and internal addresses pass the destination check (older check, now reachable)

- **Where:** `validateRedirectDestination()`, step d (lines 448-494). The check is older than this range, but WP4c is what makes it reachable.
- **Reproduction:** `probes/dest.php` accepts all of these:
  - `https://2130706433/`, `https://0x7f000001/` and `https://127.1/` (browsers read all three as 127.0.0.1);
  - `https://localhost/`;
  - `https://metadata.google.internal/`;
  - `https://169.254.169.254./latest` (the trailing dot stops the address being seen as a number address).
- **Consequence:** a scan sends the visitor's browser to their own machine or an internal network address. That is an open redirect into private networks. Nothing on CueRCode's server fetches a destination today, and Web Risk (WP4e) does not fetch either, so this is Low. Go2My.Link's #308 refuses number-like hosts, but only on its feature branch.
- **Fix:**
  - Refuse a host whose last label is all digits or starts with `0x` (unless it is a normal dotted IPv4 address, which then goes through the range check).
  - Refuse single-label hosts and `localhost`, `.local`, `.localhost` and `.internal`. The `site_url` rule already has this list.
  - Strip a trailing dot before the IP test.

### Low 3. The switch-on check misses a setting saved while "Test connection" is running

- **Where:** `fn_admin_settings.php` `adminSettingsDynamicSwitchOnProblem()`, lines 1806-1849. It counts watched changes with `auditID >` the test's RESULT row. That row is written after the test finishes (line 2849). The test read the settings when it started.
- **Reproduction:** `probes/switch_race.php` on MariaDB 10.6 wrote the rows in this order: test started, then `go2mylink_api_base_url` saved, then test result `success`. Then it ran the two exact queries. Result: `latest test: {"auditID":"3","outcome":"success"} | watched changes counted after it: 0`. `adminSettingsDynamicSwitchDecision()` with those values returns `''`, which means allowed.
- **Consequence:** with two admins, or one admin with two tabs, dynamic codes can be switched on for settings no test has passed. The key-retyped rule and the short-domain check still apply, so this is Low.
- **Fix:** compare against the matching `setting.test_go2mylink.started` row's `auditID` (the moment the settings were read), or store a fingerprint of the tested settings in the result row and compare it with the current one. Add a test with this order.

### Low 4. After a change, a disagreement between CueRCode and Go2My.Link is not marked anywhere

- **Where:** `fn_api_redirects.php` `dynamicQrApplyChange()`.
  - Lines 1071-1078: the UPDATE runs after Go2My.Link confirmed the change, but `affected_rows` is not checked, and the answer is 200 whatever happened.
  - An exception there gives 500 with nothing written on the row.
  - Lines 1028-1031: when both the answer and the look-up are lost, only `lastSyncError` is kept. The address that may now be live on Go2My.Link is not kept.
- **When it happens today:** only through a database error, or a writer outside the per-person lock. Nothing outside the lock writes these rows yet.
- **When it gets worse:** WP4f's admin suspension (#169) adds a writer outside the lock. Then an owner's change that is already past the planner can point Go2My.Link back at the owner's destination just after an admin pointed it at the suspended page. The UPDATE's guard (line 1073) then matches nothing, and the owner is still told "updated".
- **Mutation evidence:** removing that guard (P8) changes no test result, so it is unproven.
- **Fix:**
  - Require `affected_rows === 1`. Otherwise, and on an exception after a confirmed remote change, record an out-of-step marker on the row (for example `lastSyncError = 'local_save_failed'` plus the target address) and answer 503.
  - WP4f must take the owner's per-person lock when it suspends.
  - WP4g (#170) should report rows carrying the marker.

### Low 5. Some protections still have no test, and the CHANGELOG says otherwise

Each item below was removed in a copy, and both the unit tests and the real-database script still passed:

- **P10:** the master-switch check in `dynamicQrChangeForOwner()` (line 923). Changes would work while dynamic codes are switched off.
- **P16:** the change reply's destination is not compared (line 1016 becomes `$result['ok'] === true`). A 200 reply pointing somewhere else would be saved as confirmed.
- **P23:** an odd successful change reply is no longer turned into `bad_reply` (line 1023). Only the error code changes.
- **P8:** the UPDATE guard described in Low 4.
- **P7:** the owner re-check under the lock (line 975). This one is harmless, because the first check catches the same case.

**Untrue text:** `CHANGELOG.md` line 22 says "removing each key protection made a test fail".

**Fix:** add a real-database or unit test for P10 and P16 (a stand-in mode where PUT answers 200 with another destination), and for P23 if it matters. Otherwise reword the line.

### Low 6. API keys made for still codes gain new powers when dynamic codes are switched on

- **Where:** `public_html/api/v1/index.php`.
  - `/generate` needs only `generate`, so any key that can make still codes can also make dynamic codes. Those use up places that never come back, and print on QRmy.Link.
  - PATCH `qrcodes/{uuid}/destination` needs `qrcodes:write`. That was the saved-codes label, visibility and delete scope. It now also lets a key re-point or switch off every printed dynamic code.
- **Consequence:** existing keys silently gain the most abuse-sensitive power on the day the switch is turned on. A key handed to a third party for still codes is enough to make redirect links on QRmy.Link.
- **Fix:** a separate scope, for example `dynamic`, needed for type `dynamic_url` and for the destination routes. This is a product choice: put it to the owner as a question, record the answer in `docs/decisions/`, and open an issue.

### Info

1. **Account erasure leaves dynamic codes live.** `eraseUserAccount()` (`fn_api_account.php`) does not touch `tblQRRedirects`. The codes keep sending scans to the destinations, which may hold personal data. Nobody but an admin can then switch them off. What erasure should do to codes is an owner question; open an issue.
2. **The master switch does not stop everything.** Switching it off does not stop the cron tidy step, which still calls Go2My.Link and may send a destination again while settling. It also does not stop the owner downloading an active code's picture. The help text says it "stops new codes and changes at once". Decide, then make the code or the wording match.
3. **A code settled later has no picture.** A code that was pending and is then made active by the tidy step has no picture (`qrID` is NULL), and there is no route to draw one. The owner holds a counted code that they can only use by copying `short_url`. #167 should add "draw again" through the permit flow.
4. **Still (non-dynamic) types can print a QRmy.Link address.** `url` and other types accept `https://QRmy.Link/<code>`. This is harmless, because Go2My.Link decides what a scan does, not the picture.
5. **The download gate depends on the type name.** `fn_api_download.php` uses the gate only when the picture's type name is `dynamic_url`. If the type look-up fails while the picture is saved (`qrTypeID` NULL), the picture is treated as an ordinary unclaimed one. Picture ids are random and given only to the owner. It would be safer to look up `tblQRRedirects.qrID` whatever the type.
6. **Two edge cases can leave a live link untracked:**
   - With Go2My.Link's "CueRCode chooses the code" setting off (G2), a code Go2My.Link picks may clash with a CueRCode row. The save then fails, and the tidy step later marks the row `failed` while a live link exists.
   - If the key is moved to another Go2My.Link organisation, every pending code looks "not found" and is marked `failed`.
7. **Two documents are out of date:**
   - `docs/INSTALL.md` (end of the dynamic QR paragraph, around line 310) still says "the create and edit flows ... are not built yet (#166-#172)".
   - `tests/README.md` says 10450 checks; 10449 were measured here (PHP 8.5.12, 65 files).
8. **The short-link refusal list is fixed in code.** It is `qrmy.link`, `go2my.link`, `g2my.link` and `lnks.page`. A different `dynamic_redirect_base_url` host is not added to it automatically. Consider adding `go2mylinkHostOf(dynamic_redirect_base_url)`.

## What is sound (re-proved now)

- **The limit.**
  - Six processes at once against a limit of 3 make exactly 3. Removing the create lock (L1) is caught: "made" ×6.
  - A busy lock answers 429 with Retry-After 2.
  - Only `failed` rows stop counting (P5 caught). Switched-off, pending and held codes count.
  - There is no delete route for dynamic codes. Soft-deleting a picture does not change the count. A person's own number only raises the limit (decision 0045).
- **Who may make or change codes, and the switch.**
  - The email must be confirmed (P14 caught).
  - The master switch is checked on create (P20 caught).
  - A suspended code refuses every change (P15 caught).
  - Switching a code on goes through the link-safety hook (P24 caught by the unit tests).
- **Only "active" is ever drawn or downloaded.**
  - The draw permit is needed (P1 caught on the real database: typed-in details and the preview route).
  - The fresh state check holds (P2 and P6 caught).
  - The download gate (P3) and its owner check (P22) are both caught.
  - Save refuses dynamic pictures (P4 caught).
  - Bulk, preview and the no-JavaScript form all go through `buildQRPayload()`, so they meet the permit.
  - Picture files are outside the web folder (`_uploads/qrcodes`).
- **Ownership:** someone else's code gets the same 404 as an unknown one on GET and PATCH destination, download and save, with the same wording.
- **Short links:** subdomains of short-link hosts are refused (P9 caught), apart from the trailing dot in Low 1.
- **The admin switch:** it is refused when never tested, when the last test failed, when the test is too old, after a later change, and when changed in the same save (P11, P13, P18 and P19 caught), apart from the race in Low 3.
- **The cron marker:** a command-line run without `CUERCODE_SITE_COPY` sends nothing (P12 caught). Request headers cannot set the marker (they arrive as `HTTP_*`).
- **Round 6:**
  - Low 1: the exact code match is at line 1480.
  - Low 2: the exact short address is checked at lines 1186-1205.
  - Low 3: the stored form is used (P25 caught), but see Medium 1 about the host.
  - Low 4: see the cron marker above.
- **The screens:** `/admin/limits/` checks for a Global Admin first, checks CSRF and same-site on every POST, and needs a fresh password for a save. Emails never appear in the address bar, and the list masks them. `/unavailable/` shows nothing about the code and sends `Cache-Control: no-store`.
- **No leaks in errors or logs:** member messages never carry Go2My.Link's words. Log lines carry class names and reason words, never the key. The cron lines give counts only (checked by the real-database script).
- **House rules:** every new SQL statement is prepared and back-quoted, with no shorthand (checked across the diff). `openapi.json` describes the new statuses and codes for generate, PATCH destination, download and save.

## Mutation table

| Mutation | Unit | Real DB (MySQL 8.4) |
|---|---|---|
| P1 draw permit not checked | survived | **caught (2)** |
| P2 payload builder ignores state | survived | **caught (5)** |
| P3 download gate ignored | survived | **caught (2)** |
| P4 save refusal removed | survived | **caught (4)** |
| P5 count only active | **caught** | not run |
| P6 image gate ignores state | survived | **caught (6)** |
| P7 owner re-check under lock | survived | survived (redundant) |
| P8 change UPDATE guard | survived | **survived** |
| P9 short-link subdomains | **caught** | not run |
| P10 change ignores master switch | survived | **survived** |
| P11 admin switch gate | survived | **caught (6)** |
| P12 cron copy marker | survived | **caught (6)** |
| P13 same-save switch-on | **caught** | not run |
| P14 create skips confirmed email | **caught** | not run |
| P15 planner allows suspended | **caught** | not run |
| P16 change reply not compared | survived | **survived** |
| P18 later setting change ignored | **caught** | not run |
| P19 test age ignored | **caught** | not run |
| P20 create ignores master switch | **caught** | not run |
| P21 first ownership check | **caught** | survived (P7 covers it) |
| P22 image gate skips owner | survived | **caught (3)** |
| P23 odd change reply kept as success | survived | **survived** |
| P24 switch-on skips safety hook | **caught** | survived |
| P25 encoding deletes bytes after host | **caught (5)** | **caught (1)** |
| L1 create without lock | not run | **caught (2)** |
| L2 change without lock | **caught** | survived |

## Not checked

- The real Go2My.Link, or its `alpha` branch.
- MySQL 8.0 (CI also runs it).
- The full suite on PHP 8.4 and 8.6.
- A real-browser pass of `/admin/limits/`, the settings switch and `/unavailable/`.
- The real HTTP routes beyond what `dynamic_qr_real_mysql.php` section N already does. I did not start my own web server.
- Round 6's G4 and G7 were not mutated again.
- The Codex review, which is still owed.
