# Round 9 independent review: the round-seven and third Codex fixes, and the new `dynamic` API key permission (decision 0047)

- **Commits reviewed:** `096702a..931db8b`. The code commits are `ad3f143`, `def7cee`, `6e5f6e2`, `e1b3fac`, `139e2c5`, `3bd3e0f`, `ecb7a12`, `5d1e0cb`, `3695f55`, `5beeddf` and `2d6c5d0`. The documentation commits are `60dc630` and `931db8b`.
- **Reviewer:** Opus, independent. I wrote none of this code.
- **Date:** 2026-11-29.
- **Where I worked:** a copy exported with `git archive 931db8b` into a new, empty scratchpad folder, plus throwaway copies of it for the mutations and probes. Nothing in the main working copy was changed apart from this file, which is not committed.
- **Go2My.Link:** read only, with `git grep` and `git show` on its `alpha` branch. Nothing was changed there.
- **Real services:** nothing was sent to Go2My.Link, Google or anyone else. Every Go2My.Link answer came from the project's own scripted stand-in, or from my wrapper around it.
- **Clean-up:**
  - My two Docker containers (`r9-cuercode-it-my84` and `r9-cuercode-it-ma106`) are stopped and removed. Every `cuercode_it_*` database went with them, and each script had already dropped its own.
  - The other containers on this machine were not touched.
  - No PHP or stand-in server is left running (checked with `ps`).
- **Not repeated:** anything in `launch-round8-review-report.md`, because another builder is fixing it.
- **Rules and records checked:**
  - `.claude/CLAUDE.md` code standards: prepared statements, back-quoted SQL names, full notation and file headers.
  - The polish rule (#137).
  - Decisions 0027, 0029, 0030, 0037 and 0047.
  - The round-seven report (Medium 1, Low 1-6, Info 2 and 5-8).
  - The third Codex report (High 1-3, Medium and Low) and the lead's triage.

## Verdict

**`931db8b` is safe to push to the shared `work-in-progress` branch.**

- Pushing does not deploy.
- Dynamic codes are off by default (`dynamic_qr_enabled` = 0), and Go2My.Link is not live.
- Nothing below can reach a visitor, lose data or leak a secret today.

Conditions:

- **Medium 1 must be fixed before anyone switches dynamic codes on.** It is a second route to the harm behind the third Codex review's High 3: CueRCode changing a Go2My.Link link that it never proved it made.
- Low 1 needs a tracker issue in the same action that defers it.
- The Codex review of this range is still owed under the project rules.

**Decision 0047 holds.** I found no route by which an API key without the `dynamic` permission can make, change or switch off a dynamic code. Details are under "What is sound".

## What was run (fresh evidence, today)

- **Unit suite, PHP 8.5.12 (macOS):** `php tests/run.php` gave **10977 / 10977 passed**, in 69 files.
- **Real-database tests:** `tools/ci/run-integration-tests.sh` on throwaway **MySQL 8.4** and **MariaDB 10.6** containers. **All 11 scripts passed on both**, with 1770 "ok" lines each. `dynamic_qr_real_mysql.php` ran 160 checks and all passed.
- **Unit suite, PHP 8.4.27 on Linux** (the project's `cuercode-it-php84i` image, no network): 10967 / 10971 passed.
  - The 3 failures in `test_install_checks.php` (F9, "neither folder writable") happen because the container runs as root, and root can write to read-only folders. This is the test machine, not the code.
  - The fourth failure is the knock-on guard in `test_pricing_flex.php`.
  - The other 6 checks are skipped where Node.js is missing.
- **Other checks:**
  - `php -l` found no errors in any changed PHP file.
  - `php tools/php86-compat-scan.php` checked 230 files and found nothing.
  - `php tools/check_site_polish.php` found 0 problems and 9 warnings (all older legal placeholders).
  - `openapi.json` parses.
- **My probes** (in the scratchpad):
  - `probes/dest.php`: 80 destination addresses through `dynamicQrPrepareDestination()` and `validateRedirectDestination()`. Run on macOS PHP 8.5 and on Linux PHP 8.4 and 8.5 (the two Linux runs gave identical results).
  - `tests/integration/probe_r9_real_mysql.php`, in a probe copy: the real-database test's own set-up, then scenarios P1-P6, run on MariaDB 10.6.
  - `probes/sw_probe.js`: the real `sw.js` install step under Node.js, with stand-ins for `fetch` and the cache.
- **Mutations:** 34 protections were removed one at a time in throwaway copies. After each, the whole unit suite ran, plus the matching real-database script on MySQL 8.4. The table is at the end.

## Findings

### Medium 1. A held code whose link was never proved ours is still changed on Go2My.Link when it is suspended, and again when the suspension is lifted

- **Where:**
  - `_functions/fn_dynamic_qr_takedown.php`, `dynamicQrApplySuspensionLocked()`. It sends the neutral page for every row in `active` **or `unconfirmed`** (`if (!in_array($state, ['active', 'unconfirmed'], true))`).
  - The same file, `dynamicQrRestoreLocked()` step 3. It sends the owner's destination again for the same two states (`if (in_array((string) $row['syncState'], ['active', 'unconfirmed'], true))`).
- **Why this matters now:**
  - `5beeddf` (third Codex review, High 3) made every found link that is not proved ours a held `unconfirmed` row, with `lastSyncError = link_not_proven`. Its own comment says such a link is "never claimed, never changed (no PUT)".
  - Today every look-up lacks the QR id (Go2My.Link issue #276), so every recovered link ends in that state.
  - The takedown and the restore still treat `unconfirmed` as "ours" and send a change (PUT) to whatever link holds that short code.
- **Reproduction** (probe P6, MariaDB 10.6):
  1. Go2My.Link holds `Shared1` for another link (another QR id), which points at `https://other-team.example/menu`.
  2. CueRCode's row with code `Shared1` is held as `unconfirmed` / `link_not_proven`. I set this state directly, because the stand-in cannot force a clash of random codes. It is exactly the state the create and tidy flows give a found link today: probe P2a reached it through a real flow.
  3. `dynamicQrSuspend(..., 'abuse reports')` gives `applied=applied` and sends `["PUT urls/Shared1"]`. **The other link now goes to `https://cuercode.net/unavailable/?code=Shared1`.**
  4. `dynamicQrRestore(...)` gives `{"ok":true,"outcome":"restored"}` and sends `["PUT urls/Shared1"]`. **The other link now goes to the CueRCode member's destination, `https://example.com/mine`.** The row stays `unconfirmed`.
- **Who can trigger it:** an admin's suspension, or the automatic suspension after reports (round-eight scope), followed by an admin lifting it. The daily link-safety re-check picks only `active` rows, so it does not.
- **Other held reasons with the same problem:**
  - `code_mismatch`: Go2My.Link matches codes regardless of capitals, so the PUT reaches the other link.
  - `already_linked`: our QR id is linked under a code we do not know, so the PUT goes to whatever holds our code.
  - `code_not_kept` (round-seven Info 6) has the opposite problem. The row keeps the code we sent, but Go2My.Link made our link under its own code. A takedown PUTs to the code we sent (probably "not found", then marked applied), while our real live link is never taken down.
- **Fix:**
  - Send a takedown or a restore to Go2My.Link only for a link proved ours: an `active` row, or an `unconfirmed` row whose reason comes after the QR-id check (`domain_unconfirmed`, `wrong_short_domain`, `link_switched_off`).
  - For `link_not_proven`, `code_mismatch`, `already_linked` and `code_not_kept`, record the suspension here. Mark it as needing an admin on the Go2My.Link dashboard (not "applied"), and never send a PUT. A lift likewise changes only CueRCode's row.
  - Add a real-database check for each reason. The probe in the scratchpad is a starting point.

### Low 1. After a change is marked "out of step", asking for the saved address again is answered "Nothing was different" while scans go elsewhere

- **Where:** `_functions/fn_redirects.php`, `dynamicQrPlanChange()`, the "nothing changed" shortcut (`if (!$plan['destinationChanged'] && !$plan['activeChanged'])`). It compares the request only with CueRCode's own row, even when that row carries the new `local_save_failed` marker.
- **Reproduction** (probe P5, MariaDB 10.6):
  1. A database trigger refuses the save after Go2My.Link has taken the change to `/b`. The answer is `503 CHANGE_NOT_SAVED`. The row keeps `/a` with the marker, and Go2My.Link holds `/b`. All of this is correct.
  2. The owner then asks for `/a`, which is what CueRCode shows them.
  3. The answer is `200 "Nothing was different, so nothing was changed."`. Nothing was sent (`seen=[]`), Go2My.Link still sends scans to `/b`, and the marker stays.
- **The same happens:**
  - when a switch-off was confirmed but not saved, and the owner then sends `active: true`;
  - after `dynamic_code_change_unconfirmed` (the answer and the look-up were both lost).
- **Knock-on:** the daily link-safety re-check reads the row's `destinationURL` (`dynamicQrRecheckSafety()`), so the address actually in use is not re-checked while the codes are out of step. The daily email does list the marked code, so an admin can see it.
- **Fix:**
  - When the row carries the marker (or a reason from an unconfirmed change), skip the "nothing" shortcut. Always send the requested target to Go2My.Link, and clear the marker only on a confirmed answer.
  - Have the daily re-check also check the target kept in the activity log for marked rows.
  - Add a real-database check after the existing `trg_dq_boom` scenario.

### Info

1. **A Mac reads some non-English website names differently from the live server.**
   - On macOS, PHP's `parse_url()` replaces host bytes 0x80-0x9F with `_` (locale C.UTF-8).
   - As a result, `https://BÜCHER.de/`, `https://例え.テスト/`, `https://qrmy。link/x` and `https://ｑｒｍｙ.link/x` are refused on a Mac with "could not be read exactly". On Linux PHP 8.4 and 8.5 the first two become `xn--` names, and the look-alikes of `qrmy.link` are refused as short links.
   - This always fails safe. But a developer on a Mac sees refusals that the live server would not give.
2. **Invisible characters in a website name are dropped.** On Linux, `https://exa<zero-width space>mple.com/` is stored as `https://example.com/`. The name conversion (UTS46) ignores that character, as browsers do, so the code goes where a browser would. To keep the "nothing is silently removed" promise, consider refusing invisible characters in the name.
3. **Address gaps left in the older range list** (validator step d, not changed in this range). These pass: `[::127.0.0.1]`, `[64:ff9b:1::a9fe:a9fe]` (local NAT64, RFC 8215), `[fec0::1]` (old site-local) and `[2002:7f00:1::1]` (6to4).
   - Public names that resolve to 127.0.0.1 also pass, for example `localtest.me`, `lvh.me` and `7f000001.1u.ms`. Names cannot be judged without looking them up, so the suffix list will never be complete.
   - Consider adding `::/96`, `64:ff9b:1::/48`, `fec0::/10` and `2002::/16`.
4. **The switch-on fingerprint has a blind spot.** `adminSettingsDynamicWatchedFingerprint()` hashes `(string) json_encode(...)`. If a watched value is not valid UTF-8, `json_encode` returns false, so every such value gives the same hash (that of an empty string). This cannot be reached through the settings form: the addresses are checked, and the key is stored encrypted. The fix is to return `''` (which means "cannot be read") when `json_encode` fails.
5. **`qrcodes:write` can still delete or relabel a dynamic code's picture.** `handleQrCodeItem()` DELETE and PATCH do not treat dynamic pictures differently. This does not change where a code sends people, so decision 0047's wording does not cover it. However, there is no route to draw the picture again (round-seven Info 3, #167), so a key can leave the member with a counted code and no picture. This may be worth an owner question.
6. **Records that are out of date:**
   - Decision 0047 still says "Implemented in: not yet built". The register is append-only, so the README index row could say "implemented in `2d6c5d0`", as row 0004 does.
   - `tests/README.md` says 10978 checks in 69 files; 10977 were measured.
   - The paragraph about `dynamic_qr_real_mysql.php` still says 127 checks; 160 were measured (a later paragraph does say 160).
7. **Every lost create answer now ends held for an admin.** This follows from the lead's triage and will last until Go2My.Link #276 lands. Each one counts against the member's limit (probe P2a: a gateway 503 after the link was made gave `unconfirmed` / `link_not_proven`). The admin workload this creates should be noted on #276 and in the handoff.
8. **SQL style:** the new subquery in `fetchQrCodeRowByUuid()` (`fn_api_qrcodes.php`) uses bare aliases `r` and `q`. This matches that query's existing style, and neither is a reserved word. The workstation rule says to back-quote every identifier.

## What is sound (re-proved now)

- **Round-seven Medium 1 (the website name is never changed):**
  - On Linux and on MariaDB 10.6, end to end, `https://bücher.de/menü` is stored **and sent** as `https://xn--bcher-kva.de/men%C3%BC`.
  - `exämple.com` and the Cyrillic `pаypal.com` become their `xn--` forms, so the look-alike is visible.
  - `https://ex ample.com/` is refused. Nothing after the website name is lost: `https://example.com/café menu?q=ü#frag` becomes `/caf%C3%A9%20menu?q=%C3%BC#frag`.
  - Mutation M07 (filtering the whole address again) is caught: 2 real-database checks and 9 unit checks.
- **Round-seven Low 1, Low 2 and Info 8 (trailing dots, number-style and internal names, the printed host):** all of these are refused, end to end:
  - `qrmy.link.`, `QRMY.LINK.`, `alpha.qrmy.link.`, `g2my.link.` and `qrmy.link:443`;
  - `qrmy%2elink` and `%71rmy.link`;
  - `2130706433`, `0x7f000001`, `127.1`, `0177.0.0.1`, `0x7f.0.0.1` and `1.2.3.04`;
  - `127.0.0.1.`, `169.254.169.254.`, `localhost.`, `intranet`, `foo.localhost`, `printer.local`, `router.home.arpa`, `metadata.google.internal.` and `127.0.0.1.nip.io`;
  - on Linux, the full-width and circled-letter forms of `qrmy.link` (refused as short links);
  - `https://links.example.org./abc` when that host is the printed short-link address.
  - `example.com.` is accepted and stored without the dot.
- **Mutations M10-M15 are caught.** M08 and M09 (the exact-name and space checks) survive the unit suite, but my probe shows that later steps refuse the same addresses, so they are a second line of defence.
- **Third Codex High 1 (only Go2My.Link's own 503):**
  - The check matches Go2My.Link `alpha` exactly. `api/v1/index.php` step 6 (`api.public_enabled`) runs before authentication and before any handler. It answers with `g2ml_apiErrorBody(503, 'The public API is temporarily unavailable.')`, whose `field` is null, and `isset()` treats null as absent, so it passes.
  - Probe P2a: a gateway 503 after the link was made led to a look-up, and the code was held. Nothing was marked "failed".
  - Probe P2b: Go2My.Link's own "API off" answer gave `failed`, with one request.
  - M01 and M02 are caught.
- **Third Codex High 2 (a refused retry):**
  - Probe P3a: lost, not found, then a second try answered 429. The code stays `pending` under the first reason (`timeout`) and the same code.
  - Probe P3b: the same with "API off" on the second try.
  - On Go2My.Link `alpha`, `createShortURL()` checks a QR-id clash before a code clash, so our own late retry is answered "already linked", never "code taken".
  - M03 and M34 are caught.
- **Third Codex High 3 (found links), within the create and tidy flows:**
  - Probes P2a, P4 and P4b: a found link with no QR id, or with another QR id, is held as `link_not_proven`, and no PUT is sent.
  - M05 is caught by both suites. M06 (accepting a different, non-empty QR id) is caught by the unit suite only.
  - The takedown and the restore are the gap described in Medium 1.
- **Round-seven Low 3 (the switch-on fingerprint):**
  - The fingerprint is taken before the tester reads any setting.
  - On that request path, nothing reads a watched setting earlier through the per-request cache. I checked `bootstrap.php`, `fn_admin.php` and `admin/settings/index.php`.
  - M17 (ignoring the fingerprint) and M18 (taking it after the test) are each caught by 3 real-database checks.
- **Round-seven Low 4 (a change made but not saved here):**
  - Probe P5a: 503 `CHANGE_NOT_SAVED`, with the marker, the activity-log row and the daily report line.
  - The marker write never throws.
  - M19-M22 are caught. Low 1 above is about what happens next.
- **Round-seven Low 5:** the CHANGELOG says the tests for P10, P16, P23 and P8 were proved by removing each protection. This is confirmed: M23, M24, M25 and M21 are each caught by the real-database script.
- **Round-seven Info 5 and Info 6:** M31 and M32 are caught.
- **Third Codex Medium (the human check when a provider's keys cannot be read):**
  - `humanCheckPlanFor()` lists every provider whose stored key cannot be read, including when reading the stored row fails.
  - Sign-in is then never let through without a human check.
  - M26 is caught by the unit suite (2 checks), not by the real-database script.
- **Third Codex Low (the offline worker):**
  - The real `sw.js` install step under Node.js skipped a `no-store` file, a `Private, max-age=60` file and a 404, and kept the other 11 files.
  - One fetch that failed did not stop the rest.
  - `addAll()` is no longer used. The cache version is v6, and the activate step deletes older `cuercode-` caches.
  - M27 is caught.
- **Decision 0047: no API key without `dynamic` can make, change or switch off a dynamic code.**
  - **Making:** `handleGenerateDynamic()` is the only caller of `createDynamicRedirectForOwner()`, and the only place that grants the drawing permission. Bulk, preview, barcode, save and the typed-in-details paths all fail at `buildPayload_dynamic_url()` without that permission. The scope is checked before anything is read or reserved.
  - **Changing and switching off:** `dynamicQrChangeForOwner()` is reached only from PATCH `qrcodes/{uuid}/destination`, which the router now gates with `'PATCH' => 'dynamic'`. The router and the handler both read the method from `REQUEST_METHOD`, and no override header exists.
  - **Keys:**
    - Creating, rotating and revoking keys is for a signed-in session only (`apiKeyManagementAllowedFor()`), so a key cannot make a broader key.
    - There is no route that edits a key's scopes. Rotation keeps the old scopes, and `fn_features.php` changes only rate limits.
    - Keys made before 0047 keep exactly their stored scopes.
    - Unreadable permissions mean no scopes. Only the exact lower-case word counts.
  - **Session and key together:** `X-API-Key` always wins over a session. A wrong key gives 401 and never falls back to the session. An empty header counts as no key.
  - **The form:** the account form shows the permission on its own, unticked, with plain-English help. The developer page and `openapi.json` say the same.
  - **Real HTTP** (through the project's own section N): M28, M29, M30 and M33 are each caught.
- **House rules:** every new SQL statement is prepared, and its table and column names are back-quoted (the only exception is the aliases in Info 8). There is no shorthand, and the file headers are present.

## Mutation table (MySQL 8.4 for the real-database column)

"Unit" counts only failures in the file that tests the protection. The suite's three guard files (`test_pricing_flex.php`, `test_dynamic_redirect_s0.php` and `test_dynamic_redirect_s1.php`) also fail whenever any earlier file fails. They are not counted here.

| Mutation (removed or changed in a copy) | Unit | Real DB |
|---|---|---|
| M01 every 503 treated as "nothing done" | **caught (4)** | **caught (1)** |
| M02 "API off" wording not checked | **caught (1)** | survived |
| M03 a refused retry returned as final | **caught (8)** | **caught (1)** |
| M04 an unknown "code taken" draws a new code | **caught (1)** | survived (not reachable today) |
| M05 a found link claimed without its QR id | **caught (15)** | **caught (2)** |
| M06 a different, non-empty QR id accepted | **caught (4)** | survived |
| M07 the filter runs over the whole address again (Medium 1) | **caught (9)** | **caught (2)** |
| M08 the exact website-name check removed | survived | not run (later steps refuse the same) |
| M09 the space-in-name check removed | survived | not run (the name pattern refuses it) |
| M10 trailing dot not removed | **caught (1)** | not run |
| M11 number-style names allowed | **caught (3)** | not run |
| M12 internal name endings allowed | **caught (5)** | not run |
| M13 single-part names allowed | **caught (1)** | not run |
| M14 extra short-link hosts ignored | **caught (2)** | not run |
| M15 the printed short-link host not added (create) | survived | **caught (6)** |
| M16 the change flow ignores the printed host | **caught (1, source text only)** | survived |
| M17 switch-on fingerprint ignored | survived | **caught (3)** |
| M18 fingerprint taken after the test | survived | **caught (3)** |
| M19 out of step reported as success | survived | **caught (2)** |
| M20 out-of-step marker not written | survived | **caught (3)** |
| M21 "row changed under us" not marked (P8) | survived | **caught (2)** |
| M22 database refusal after a confirmed change rethrown | survived | **caught (1)** |
| M23 the change ignores the master switch (P10) | survived | **caught (3)** |
| M24 the change reply's destination not compared (P16) | survived | **caught (3)** |
| M25 an odd success not noted as `bad_reply` (P23) | survived | **caught (1)** |
| M26 unreadable keys ignored by the outage rule | **caught (2)** | survived |
| M27 the precache stores without `mayKeepCopy()` | **caught (2)** | not run |
| M28 `/generate` skips the `dynamic` scope | **caught (1)** | **caught (1)** |
| M29 PATCH destination back to `qrcodes:write` | **caught (3)** | **caught (1)** |
| M30 `apiKeyAllowsDynamicCodes()` true for every key | **caught (2)** | **caught (1)** |
| M31 the linked-picture gate ignored (Info 5) | **caught (1)** | **caught (2)** |
| M32 `code_not_kept` hold removed (Info 6) | survived | **caught (1)** |
| M33 a key request treated like a session | **caught (3)** | **caught (1)** |
| M34 "still not known" made definite | **caught (8)** | **caught (1)** |

Small test gaps: M16 is caught only by a source-text check, with no behaviour test of a change to the printed host. M02, M06 and M26 are caught only by the unit suite.

## Not checked

- **The real Go2My.Link**, and its behaviour behind a real gateway.
- **The real-browser part of the polish rule (#137):** I did not do the six screen sizes in light and dark mode for the account form's new permission box or the settings help text.
- **MySQL 8.0**, which CI also runs.
- **The full suite on PHP 8.6.** On Linux PHP 8.4, the only failures came from the container running as root.
- **My own web server:** I did not start one. The real HTTP route checks are the project's own section N, rerun under the mutations.
- **Medium 1's held state:** I set it directly in the database, because the stand-in cannot force a random-code clash.
- **The Codex review**, which is still owed.
