# 📝 Changelog

All notable changes to the CueRCode project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed - Dynamic codes need their own API key permission (decision 0047, #166, 2026-11-28)

- **A new API key scope, `dynamic`**, is needed to make a dynamic code with an API key (`POST /api/v1/generate` with type `dynamic_url` needs `dynamic` as well as `generate`) and to change, switch off or switch on one (`PATCH /api/v1/qrcodes/{uuid}/destination` now needs `dynamic` instead of `qrcodes:write`). Without it the answer is 403 `INSUFFICIENT_SCOPE` with `required_scope` `dynamic`, before anything is saved or sent. Reading a code (`GET .../destination`) still needs only `qrcodes:read`.
- **Existing keys do not gain it**: a key keeps exactly the scopes it was made with, and `dynamic` is never granted unless asked for. A signed-in website session is not limited (as before, scopes apply to API-key requests only).
- **The account screen** shows the permission on its own, under the other scopes, with plain words about what it allows (using up dynamic-code places, sending printed codes elsewhere, switching them off); it is never ticked in advance. **`openapi.json`** (the scope list, the key-create request, `/generate` and `PATCH .../destination`) and the developer portal's authentication page say the same.
- Tests: `tests/test_api_keys.php` (the scope, the rule for sessions and keys, the order in the create flow, the account screen) and `dynamic_qr_real_mysql.php` over real HTTP: a key with every other scope cannot make, re-point or switch off a dynamic code (it made one at 5beeddf), but still makes ordinary codes and can read its code. Tests that recorded the old "no new scope" choice now follow decision 0047.

### Fixed - Dynamic QR codes: round-seven review and third Codex review (#182, #166, 2026-11-28)

Dynamic codes are still switched off by default, so none of these could reach a visitor yet.

- **A destination's website name is never changed** (round-seven Medium 1). The step that puts a destination in Go2My.Link's stored form used to delete every non-English letter and space from the whole address, so `https://bücher.de/` was saved and sent as `https://bcher.de/`, somebody else's website. Now only the part after the website name is encoded; a non-English website name becomes its `xn--` form (`https://xn--bcher-kva.de/`), and a space in the name, a port that is not a number, or any name the address reader would quietly change is refused with 400 `INVALID_DESTINATION` instead of being "repaired". Tests: 12 new checks in `tests/test_dynamic_qr_flows.php` and 2 in `dynamic_qr_real_mysql.php` failed on the old code and pass now.
- **A trailing dot no longer gets a destination past the checks** (round-seven Low 1): `https://qrmy.link./Ab3dE9x` and `https://cuercode.net./r/abc` are the same websites to a browser and are now refused like the plain forms; the stored form has no trailing dot, and a name with an empty part (`a..b`) is refused. The live-domain check of decision 0030 ignores a trailing dot too.
- **Number-style and internal website names are refused** (round-seven Low 2): `https://2130706433/`, `https://0x7f000001/`, `https://127.1/` and `https://0177.0.0.1/` (all read by browsers as 127.0.0.1), single-part names such as `https://localhost/` or `https://intranet/`, and names ending in `.local`, `.internal`, `.localhost`, `.localdomain`, `.home.arpa`, `nip.io`, `sslip.io` or `xip.io` (the same list the admin address rule uses, now kept in one place).
- **The short-link address this site prints is always refused as a destination** (round-seven Info 8), even when an admin sets a host that is not on the built-in list.
- **A change Go2My.Link made but CueRCode could not save is never reported as done** (round-seven Low 4). If the final save matches nothing (the code changed in between, not by a suspension) or the database refuses it, the code is marked out of step (`lastSyncError` = `local_save_failed`), the address Go2My.Link now uses is written to the activity log, the member gets 503 `CHANGE_NOT_SAVED` (new, in `openapi.json`) instead of "updated" or a bare 500, and the daily report lists the code. When both Go2My.Link's answer and the look-up are lost, the address that may now be live is kept in the activity log too. (A suspension during a change already took the owner's lock and re-sent the takedown, WP4f rule 12.)
- **Four change-flow protections now have tests** (round-seven Low 5): the master switch (P10), comparing Go2My.Link's answer with the address sent (P16, a new stand-in mode that answers 200 with another address), noting an odd successful answer as `bad_reply` (P23) and the guard on the final save (P8). Each was removed in a copy and the new checks failed.
- **A dynamic code's picture meets the download and save gates even when its stored type does not say so** (round-seven Info 5): the gates now also apply to any picture a dynamic code is linked to.
- **A code Go2My.Link made under its own code is held, not lost** (round-seven Info 6): when Go2My.Link ignores the code CueRCode chose and its own code already belongs to another row here, the new code is held for an admin (`code_not_kept`, still counted, never printed) instead of being left waiting and later marked "not made" while a live link exists.
- **The admin help and `docs/INSTALL.md` now say what switching dynamic codes off does and does not stop** (round-seven Info 2): members can no longer make or change codes, but printed codes keep working, owners can still download working codes' pictures, and the scheduled jobs still settle waiting codes, send takedowns and run the daily checks. `tests/README.md`'s WP4c count is corrected to the measured 10449 (round-seven Info 7; the `docs/INSTALL.md` sentence it named had already been brought up to date).
- **A setting saved while "Test connection" is running no longer rides on that test's pass** (round-seven Low 3). The test's result row now keeps a fingerprint of the Go2My.Link settings taken just before the test read them (a hash only, never a setting or the key), and dynamic codes can only be switched on while the saved settings still match it. Shown with the exact order the review used (test started, setting saved, test passed) in `dynamic_qr_real_mysql.php`, which switched on before the fix.

### Fixed - Third Codex review (2026-11-28)

- **Sign-in is never let through without a human check while one provider's saved keys cannot be read** (Medium). If one configured provider's keys could not be decrypted and every readable one was down, the outage rule (decision 0037) concluded that "every configured provider is down" and let sign-in through, although the unreadable provider's health had never been tested. An unreadable configured provider now always refuses the let-through. Test: 2 new checks in `tests/test_human_check_fallbacks.php` failed on the old code (it answered `outage_signin`), plus a control that the normal 0037 let-through still works.
- **The offline worker's install step no longer keeps a copy the server marked "no-store" or "private"** (Low). It used `cache.addAll()`, which stores whatever comes back; each precached file is now fetched and kept only if the same `mayKeepCopy()` check every other stored copy uses allows it, and one file that cannot be fetched no longer stops the others. The cache version moves to v6, so anything the old install step kept is deleted. The earlier test claim that every stored copy was checked was untrue (it counted `cache.put()` calls only); `tests/test_offline_worker_privacy.php` now also refuses `cache.addAll()`/`cache.add()` and checks the install step (3 new checks failed on the old worker). Not yet checked in a real browser.
- **A 503 answer no longer counts as "nothing was done" unless it is Go2My.Link's own "API switched off" answer** (High). A gateway or proxy in front of Go2My.Link can answer 503 after passing a create or change on, so such an answer now means "not known": a create is looked up by its code before anything is tried again, and a change is confirmed by a look-up before it is saved. Only Go2My.Link's exact envelope and wording (sent before it handles anything) is still taken as "nothing was done". Tests: 4 new reply cases in `tests/test_go2mylink.php` and a gateway-503 change in `dynamic_qr_real_mysql.php` failed on the old code.
- **A retried create can no longer end a create whose first answer was lost** (High). When the first try's answer was lost and the look-up found nothing, the code was tried once more and that second answer was taken as final, although the first request could still have been making the link. A refused second try (code taken, busy, refused, switched off) now leaves the code "not known yet" (pending, still counted) under the first request's reason, for the tidy step to look up later; in particular a "code taken" here no longer makes CueRCode draw a new code while the old one may become live. Tests: 8 new checks in `tests/test_go2mylink.php` and 1 in `dynamic_qr_real_mysql.php` failed on the old code.
- **A link found by its short code is never claimed or changed until Go2My.Link can prove it is ours** (High; lead triage). A short code that is unique in CueRCode's own table can still exist on Go2My.Link for a link CueRCode never made, so after a lost answer or an "already linked" answer the look-up could have made CueRCode report someone else's link as recovered and even point it at our destination. A found link now counts only when the look-up returns the QR id it was made for and that id is ours; Go2My.Link's look-up does not return it yet (its issue #276), so until then every found link is held for an admin (`link_not_proven`, "unconfirmed", still counted, never printed) and nothing is sent to change it. Tests: 18 new checks in `tests/test_go2mylink.php` (with a new stand-in scenario, `slowproof`, for the look-up #276 asks for) and 2 in `dynamic_qr_real_mysql.php`; on the old code the found link was changed with a PUT.

### Added - The daily dynamic-code monitoring email (WP4g #170, 2026-11-28)

- **Every day the daily job (`dynamic_qr_daily.php`) emails every Global Admin and the abuse mailbox** about the last 24 hours: new codes and changed destinations (with account numbers), the busiest codes by their total scans on Go2My.Link, destinations the link-safety check found harmful and codes it could not check, new reports (counted and not), the most reported codes and how many are still open, suspensions and takedowns not yet confirmed, and **the differences between CueRCode and Go2My.Link** (lead choice L5: a link pointing elsewhere, switched off or missing there).
- A suspended code that Go2My.Link points elsewhere is marked, so the every-minute job sends its takedown again.
- Sent even when nothing happened, so a missing email means the job is not running; at most once per 20 hours (`--force` sends another). Harmful addresses are written so a mail program does not make them links; owners are named by account number only. Go2My.Link is only called with a declared `CUERCODE_SITE_COPY`, and at most 500 codes are compared a day.
- Tests: `tests/test_dynamic_qr_monitor.php` (20 checks) failed before the code existed; section L of `dynamic_qr_abuse_real_mysql.php`. Removing each protection (the site-copy check before calling Go2My.Link, the once-a-day rule, re-sending a drifted takedown, writing addresses safely) made a test fail. Two more checks in `tests/test_abuse_reports.php` prove the report form's "Send my report without JavaScript" button is drawn when a human-check provider is set up.

### Added - Abuse report page, automatic suspension and the admin abuse screen (WP4f #169, 2026-11-28)

- **`/report/`** (public, linked from the footer, the terms and the neutral page): the code (or its printed QRmy.Link address), what is wrong, an optional description and an optional email (stored encrypted). **Always the same thank-you, after at least 0.4 seconds**, whether the code exists, works or is suspended: the page never reveals a code or its destination. Each address may send 5 reports an hour (an IPv6 address counts as its /64), counted before the human check.
- **The human check (#163) decides whether a report counts.** Without JavaScript the form offers "Send my report without JavaScript": the report is kept and read by a person but never counted towards the automatic suspension (a script could otherwise skip the check and suspend anyone's code). The same when the provider cannot be reached. While the check is switched off site-wide, reports count.
- **Automatic suspension (decision 0034):** 3 counted reports from different people within 24 hours (both admin settings). "Different people" means different addresses AND different wider networks (an IPv4 /24, an IPv6 /48), so one person with many addresses from one block counts once; dismissed reports never count again. The takedown reaches Go2My.Link through the every-minute cron step, so a report never takes longer when it suspends.
- **Emails:** every report to the abuse mailbox (at most 30 an hour, an admin setting; every report is still on the screen), the owner once per window (never who reported or what they wrote), nothing to the reporter.
- **`/admin/abuse/`** (Global Admins): open reports with what was written, the reporter's email and whether they passed the human check; mark a report being looked at, dealt with or dismissed (the handled date starts the 12 months of decision 0046); suspend a code with a reason; lift a suspension with a reason (the destination is checked with Web Risk again, Go2My.Link is changed first, the code's open reports are dismissed). Every change needs a fresh password and is in the admin change log; the owner can never lift one.
- **The neutral `/unavailable/` page** now serves both switched-off and suspended codes with the same words, the takedown promise and a "Report this code" link; it never looks a code up.
- **Settings:** a new "Abuse reports and takedowns" section (mailbox, promise, number and window, the two new limits). **Terms** section 4.1 and **privacy** section 5.3 describe what happens and what is kept, in factual words (legal review still owed, #38). The 12-month clean-up also removes the new network fingerprint.
- Tests: `tests/test_abuse_reports.php` (67 checks) failed before the code existed; `dynamic_qr_abuse_real_mysql.php` gained sections G-K (the real `/report/`, `/unavailable/` and `/admin/abuse/` pages in child processes). Removing each protection (counting unchecked reports, one network suspending, the minimum answer time, the admin check on lifting, the re-check on lifting, counting dismissed reports, owner emails per report, the clean-up of the network fingerprint, counting no-JavaScript reports) made a test fail.

### Added - Link-safety check with Google Web Risk, takedowns and the daily re-check (WP4e #168, 2026-11-28)

Dynamic codes are still switched off by default, so no visitor sees any of this yet.

- **Every destination is checked with Google Web Risk** (decisions 0029 and 0035) when a dynamic code is made, when its destination changes and when it is switched back on, through the one hook `dynamicQrCheckDestinationSafety()`. A destination Google lists as phishing, malware or unwanted software is refused with 422 `DESTINATION_UNSAFE` (nothing saved, nothing sent to Go2My.Link). If Google cannot answer (unreachable, too slow, quota used up, key refused, odd reply) or no key is saved, the destination is let through, kept as "unchecked", and the problem is written to the error log at most once every 10 minutes per reason.
- **The request follows Google's own documentation** (`uris.search`, the three lists, the address URL-encoded) and the key goes **only in the `x-goog-api-key` header**, never in an address or a log. The same safe transport as Go2My.Link: certificates checked, no redirects, 64 KB at most, a 2-15 second time limit (new setting, 5 by default).
- **The providers are a list** (`link_safety_providers`, now on `/admin/settings/`, known names only, never empty) so a second paid provider can be added later. **Dynamic codes can no longer be switched on without a Web Risk key** (decision 0029).
- **Takedowns (lead choice L2):** a suspension is saved on CueRCode first, with its row in the admin change log, then Go2My.Link is pointed at the neutral `/unavailable/` page under the owner's lock; only a confirmed answer counts. A takedown Go2My.Link could not take is sent again by the every-minute email job (new step 10). A change by the owner that was already on its way when the code was suspended is refused and the takedown is sent again at once. The owner and the abuse mailbox are emailed (the destination written so a mail program does not make it a link).
- **The daily job** `_includes/cron/dynamic_qr_daily.php` (new; one cron line a day) checks every code in use again, at most 200 a run, suspends one whose destination is now listed, stops early if Google does not answer three times in a row, and deletes old link-safety records (90 days by default, a new setting). Both cron steps only call Google or Go2My.Link when the cron line declares `CUERCODE_SITE_COPY`.
- **Database upgrade 0008:** the safety answer and the takedown confirmation on each code, `tblLinkSafetyHits` (every "unsafe" answer, also the short cache Google asks clients to keep), and two abuse-report columns used by #169.
- **Privacy page:** a factual section 5.2 on what is sent to Google and how long the record is kept (legal review still owed, #38).
- Tests: `tests/test_url_reputation.php` (134 checks, with a stand-in Web Risk HTTPS server, `tests/lib/webrisk_standin_server.php`) and `tests/test_dynamic_qr_takedown.php` (52) failed before the code existed and pass now; the new real-database script `tests/integration/dynamic_qr_abuse_real_mysql.php` and scenario R of `migrations_real_mysql.php`. Removing each key protection (key in the address, an unsafe answer allowed, an unreachable provider refusing, unbounded logging, Google's cache rule, the cron copy check, the owner-race re-send, the re-check suspension, a failed takedown marked as done) made a test fail.

### Added - Dynamic QR codes: create, change, switch off and on (WP4c #166, 2026-11-28)

Dynamic codes stay **switched off** by default, and the member screens are the next package (#167), so no visitor sees any of this yet.

- **Make a dynamic code** through the API: `POST /api/v1/generate` with `{"type":"dynamic_url","input":{"destination_url":"https://..."}}`. Only for a signed-in account (session, or an API key that belongs to it) that is active with a **confirmed email**. The plan feature and limit (3 on Free, or the person's own raised number) are checked under the per-person lock together with the count and the new row, which is saved as "pending" before Go2My.Link is asked. The answer adds `dynamic` (the code's id, its short address on QRmy.Link and its state).
- **What counts towards the limit:** every code except one Go2My.Link made nothing for. Waiting, held and switched-off codes count, so failures, retries, lost answers and requests sent at the same moment can never give anyone more codes than their limit.
- **Only an "active" code's picture is ever drawn or downloaded, by any route.** The picture is drawn only by the create flow, for that one code, after it came back active; preview, bulk, typed-in details and the no-JavaScript form cannot draw one. `/download` gives it only to its owner and only while it is active; `/save` refuses to add it to saved codes.
- **Change, switch off, switch on:** `PATCH /api/v1/qrcodes/{uuid}/destination` changes Go2My.Link first and saves here only once it has confirmed (a lost answer is confirmed by a look-up). Switching off points the short address at a new neutral `/unavailable/` page (lead choice L2; a minimal placeholder that WP4f, #169, completes) and keeps the destination; switching on points it back. Other people's codes answer 404; a suspended code refuses every change (409); a code not confirmed by Go2My.Link cannot be changed (409); `active` must be a real true or false.
- **Go2My.Link unreachable:** "try again later" (503), nothing half-made counts for ever. **The cron job's new tidy step** settles codes whose answer was lost: after 10 minutes it looks each up and marks it working, held for an admin, or not made (no longer counted). It only calls Go2My.Link when the cron line declares the site copy (`CUERCODE_SITE_COPY=live`).
- **One link-safety hook**, `dynamicQrCheckDestinationSafety()`, called on create and every change of where a code sends people; the check itself is WP4e (#168). Destinations on QRmy.Link or Go2My.Link's own short addresses are refused.
- **Admin:** "Dynamic codes switched on" in the "Dynamic QR codes (Go2My.Link)" section of `/admin/settings/` (no longer locked), which can only be switched on within 60 minutes of a passing **Test connection** with no change to the connection settings since; and **`/admin/limits/`** ("People's own limits") to find a person by their exact email, see their plan's number, their own number, the number that applies and how many codes count, and set or remove their own number with a reason (decisions 0031, 0045).
- **API description:** `openapi.json` documents the `dynamic_url` type, the new `DynamicCode` shape, and 13 new error codes.
- Shown failing first (30 of 35 checks in the new `tests/test_dynamic_qr_flows.php` before the code existed), then passing. New real-database script `tests/integration/dynamic_qr_real_mysql.php` (127 checks, including six processes at once, real HTTPS against the stand-in Go2My.Link and the real HTTP routes). *Corrected by the round-seven review (#182):* this said removing each key protection made a test fail, which was not true - five protections in the change flow had no test (the master-switch check, the comparison of Go2My.Link's answer with the address sent, turning an odd successful answer into `bad_reply`, the guard on the final save, and the owner check repeated under the lock). The first four now have tests (see the entry above); the fifth is a repeat of the first ownership check, which is tested.

### Fixed - Go2My.Link connection: round-six review Low 1-5 (#181, 2026-11-28)

- A link found by a look-up counts only when its code matches ours exactly (Go2My.Link ignores capitals, so it can answer another link), and nothing is ever changed on a link whose code differs.
- A create reply's short address must be exactly `https://<our short-link host>/<code>`: a port, user name, password, "?" or "#" part is refused.
- Destinations are stored and sent in the form Go2My.Link stores them (spaces and non-English letters after the website name as `%XX`), so a recovered or changed link can be matched exactly; a pasted address with a space or an accent is now accepted for that reason.
- A cron run declares which copy of the site it is (`CUERCODE_SITE_COPY`), so an alpha or beta run is recognised; without it the tidy step never calls Go2My.Link.
- The two untested protections (a resent destination must be confirmed; "a link exists" after "QR already linked" plus a lost look-up) now have tests, each shown to fail when the protection is removed.

### Fixed - Dynamic QR groundwork, after the Opus review (H1, M1-M3, L1-L11; decisions 0045 and 0046; 2026-11-28)

Dynamic QR is still switched off, so no visitor sees any of this yet. Upgrade 0007 was changed in place: it has never been pushed or applied outside the tests.

- **H1 - a link counts only on a confirmed short domain.** A link Go2My.Link made on another short domain was refused the first time but accepted as a QRmy.Link link when the same code was tried again, because the recovery built the address itself. Go2My.Link's look-up does not return the short address, so a recovery cannot confirm the domain today (requested on Go2My.Link issue #276). Now a found link is never a success until the look-up confirms its address: it is held as **"unconfirmed"**, never printed and never retried, and the admin message names issue #276. Every result also says whether Go2My.Link is known to hold a link (`remoteExists`), and `go2mylinkSyncStateFor()` gives the one state to store.
- **L1:** a found link that is switched off is refused; one pointing elsewhere gets our destination sent again and counts only when the change is confirmed.
- **M1:** a request that was sent and then got a broken answer (garbled or missing status line, broken length, too many headers) counted as "nothing happened" and "a fault in CueRCode". It now counts as "may have been carried out", so the link is looked up before any new try.
- **M2:** the saved Go2My.Link key can no longer be sent to a new website. Moving the API address to another website while a key is saved needs the key typed again (or removed) in the same save.
- **M3 (decision 0045):** a person's own limit is a raise only: they get the higher of it and their plan's number, and only the plan's number while a payment is overdue. 0 is refused, a limit name no plan has is refused, and the save function itself checks that the caller is a Global Admin.
- **L5 (decision 0046):** 12 months (365 days, a Global Admin setting on "Email records") after an abuse report is dealt with, the cron clean-up removes the reporter's email, the description and the address fingerprint; a bare record of the report stays.
- **L4:** the abuse-report address hash refuses to work without the site's encryption key, instead of using a key written in the code.
- **L6:** the sync state is a short word, not a fixed list, and existing codes start as "unlinked" (they were wrongly "pending").
- **L7:** "Test connection" now says it creates and changes no link, and that Go2My.Link still logs the calls and counts them towards the key's request limit.
- **L8:** only the change handler's own "no such link" answer proves the key may change links. **L9:** a comment about certificates corrected. **L10:** a 422 from Go2My.Link no longer tells the member their web address is bad (it can mean several things).
- **L11:** an alpha or beta copy that can be recognised (its folder, or an address starting `alpha.` or `beta.`) refuses to make codes on the live `https://QRmy.Link` (decision 0030), and the short-link address's old `/r/{uuid}` description is corrected.
- **L2, L3:** tests now prove that a limit change is rolled back when its audit row cannot be written (real database), that the 64 KB limit holds while reading, that a reply must name our QR id, and that ping must say pong.
- Each fix was shown failing first, and removing each protection again makes a test fail (mutation runs). New stand-in server scenarios: `slowurl`, `garbled`, `nostatus`, `bigheaders`, `badlength`. New real-database checks: scenario 12e (`email_queue_real_mysql.php`) and more of section Q (`admin_settings_real_mysql.php`).

### Added - Dynamic QR groundwork: database upgrade 0007 and the Go2My.Link connection (WP4a #164, WP4b #165, 2026-11-28)

- **Dynamic QR stays switched off.** Nothing a visitor sees changes; the create and edit flows, screens, link-safety check and abuse reports are the next packages (#166-#172).
- **Database upgrade `0007_dynamic_qr_go2mylink`:** each dynamic code gets a short code (unique, compared without regard to capitals, as Go2My.Link does), a sync state (a short word: unlinked, pending, active, unconfirmed or failed; see the review fixes below), the reason the last Go2My.Link call failed, and suspension details (when, by which admin, why). New table of abuse reports: the reporter's email is stored encrypted and their internet address only as a keyed hash, counted as its /64 for IPv6, so "3 reports from different people in 24 hours" can be counted. New table for one person's own limit, set by a Global Admin (decision 0031); `limitFor()` now gives the higher of it and the plan's number, and ignores it while a payment is overdue (decision 0045, see the review fixes below). New settings, all editable and none overwriting an owner's value: the Go2My.Link API address (production by default; an alpha database sets its own, decision 0030), its key (encrypted), the waiting time (5 seconds); the link-safety providers as a list with Web Risk first and its key (decisions 0029, 0035); 3 reports in 24 hours, "We act on reports within one working day." and `abuse@cuercode.net` (decision 0034). `install.sql` is unchanged (the frozen starting point).
- **The Go2My.Link connection (`_functions/fn_go2mylink.php`):** make a link, change its destination, look it up and read its total scans (decision 0033), built against Go2My.Link's handlers as read on 2026-11-28. The key travels only in the `Authorization: Bearer` header and is never logged or shown; certificates are checked, redirects are never followed, compressed replies are never asked for, the wait is 2 to 15 seconds and a reply is never read past 64 KB. Every Go2My.Link answer becomes a plain CueRCode reason and message. CueRCode chooses each short code and stores it first (lead choice L1), so a create whose answer was lost is looked up before it is tried again, never made twice. A link Go2My.Link makes on a different short domain is refused, never printed.
- **Admin:** a new "Dynamic QR codes (Go2My.Link)" section on `/admin/settings/` (API address, key, waiting time, short-link address, Web Risk key) with a **Test connection** button that only reads (and tries to change a code that cannot exist), audited before and after, at most 10 in 10 minutes. A Global Admin function to set or remove a person's own limit with a reason, recorded in the admin change log (the screen for it comes with #166/#167).
- Shown failing first (the new test files could not find the code), then passing: `tests/test_go2mylink.php` (389 checks, including real HTTPS against a stand-in Go2My.Link server on 127.0.0.1 with a throwaway certificate: success, 403, 409, 422, 429, a time limit, a bad certificate, an unexpected reply, a reply too large, a redirect not followed, and the safe retry), `tests/test_dynamic_qr_schema.php`, and real-database scenario Q (upgrade 0007) and section Q (settings, Test connection, a person's limit). Nothing was sent to the real Go2My.Link or any other outside service.

### Fixed - Upgrade 0006 refuses a money column whose default, unsigned flag or description was changed by hand (second Codex review, 2026-11-28)

- Each step of upgrade 0006 rewrites a money column with `MODIFY COLUMN`, which also sets the column's default, drops an "unsigned" flag and replaces its description. The safety check compared only the width and "may it be empty". So a column given a default of 5.00 by hand came out with 0.000, an UNSIGNED one quietly allowed negative amounts again, and a hand-written description was lost.
- Now the check also refuses (does not run, does not record the upgrade) a column that is UNSIGNED, has a different default, or has a description other than the one the step names in its new `expectComment` field. That is install.sql's own description, the only one these columns have ever had. The refusal message names these reasons. Upgrade 0006 was changed in place: it has never been pushed or applied outside the tests.
- Shown failing first on MySQL 8.4 (new P7-P9 in `migrations_real_mysql.php`): with the old code the three columns were changed. With the new code they are refused and left exactly as they were. Every other migration scenario still passes. 20 new or changed checks in `tests/test_migrations.php`.

### Fixed - The Free plan keeps its sign-up button when prices cannot be read (second Codex review, decision 0041, 2026-11-28)

- If the price list could not be read, every plan was marked "Price unavailable", including the Free plan. Its "Create free account" link was then replaced by a disabled "Coming soon" button, although decision 0041 says the Free plan can never have a price. The Free plan is now handled apart from the price list, both where the list is read (`listPublicPlansForDisplay()`) and where the cards are built (`pricingDisplayRowsFromPlans()`), so it stays "Free" with its working sign-up link. Every other plan still says "Price unavailable", as before.
- Shown failing first: 6 new checks in `tests/test_pricing_page.php`, including a stand-in database whose price list cannot be read. Now they pass.

### Fixed - A late provider script can no longer stop the human check moving on (second Codex review, 2026-11-28)

- The widget script waits 8 seconds for a provider's script, then tries the next configured provider. All three providers answer through the same function, so a provider that answered late, after the page had moved on, stopped the next provider's 8-second timer. If that provider never answered, the third was never tried. A late "could not load" from an earlier script also made it skip a provider.
- Now each script load is numbered and an older load's failure is ignored. The shared answer stops the timer only when the current provider has really loaded.
- Shown failing first: the new `tests/test_human_check_widget_script.php` runs the real script under Node.js with a stand-in page and timers. With the old script hCaptcha was never tried and reCAPTCHA was skipped (6 of 9 checks failed). Now all 9 pass. Where Node.js is missing, the behaviour part is skipped with a note; GitHub's ubuntu-latest runners have it.

### Security - The human check follows decision 0037 exactly during an outage (second Codex review, 2026-11-28)

- **No "refuse" choice any more.** The setting "If every provider cannot be reached" offered "refuse sign-in too", which decision 0037 rules out. It is removed from `/admin/settings/`. A value saved earlier (or typed into the database) is no longer read, so the 0037 rule always applies: during an outage only sign-in is let through, and it is recorded. (Upgrade 0005 still adds the old row; it is left unused.)
- **A chosen provider is tried first, and the others follow.** Choosing, say, Turnstile used to mean Turnstile only. If Turnstile was down, reCAPTCHA (even with keys saved) was never tried, and sign-in could pass with no check at all. A chosen provider now goes first and every other provider with keys follows in the usual order, as on "Automatic". A chosen provider with no keys no longer switches the check off quietly either.
- **No record, no let-through.** The outage sign-in is let through only when its activity-log row is really there: written now, or found from the last minute. If it cannot be recorded, sign-in is refused with "try again" instead.
- Shown failing first: 20 new or changed unit checks (`test_human_check_fallbacks.php`, `test_human_check.php`, `test_human_check_review_fixes.php`), and three new real-HTTP checks in scenario F of `human_check_real_mysql.php` on MySQL 8.4 with the old code: a saved "refuse" refused sign-in (HTTP 200); a chosen, down Turnstile did not hand over to reCAPTCHA; with the activity table renamed away, sign-in was still let through. All pass with the change.

### Tests - Test web servers are stopped even if their supervisor dies; the admin change-log check always runs (fourth-round review, Info 1 and Info 3, 2026-11-28)

- **Info 1:** if the small supervisor that stops a test web server was itself killed (kill -9), or had to be killed after its 10-second wait, the PHP web server kept running. The supervisor now tells the test script the server's own process number, and `itWebServerStop()` stops the server by that number while it still answers on its address. A new case in `tests/test_integration_web_server.php` kills the supervisor first. It failed before the change (the server was left running; the test then stopped it) and passes now.
- **Info 3:** in `email_queue_real_mysql.php` the check that the clean-up never touches the admin change log never ran, because that script's database had no such table. The script now applies the database upgrades when the table is missing, and its absence counts as a failure.

### Documentation - No more "nobody is locked out" for the no-JavaScript route; the clean-ups need the cron job (fourth-round review, Low 1 and Info 4, 2026-11-28)

- **Low 1 (accepted risk, decision 0044):** the admin help for "Most wrong passwords checked for one account in 24 hours", DEV_NOTES, `docs/INSTALL.md`, the code comments and the third-round changelog entry said nobody could be locked out by the no-JavaScript route. The account is never locked and the normal form keeps working for anyone with JavaScript. But a person without JavaScript has only that route, so a stranger who uses up the daily number keeps them out of it for the day. The documents now say so. The limits themselves are unchanged, as decided.
- **Info 4:** `docs/INSTALL.md` step 7 now says the cron job also does the privacy clean-ups the privacy page promises. Without it, old email records, error-log entries and visitor details are not removed.

### Tests - A right password's check place is given back: now tested (fourth-round review, Low 5, 2026-11-28)

- Nothing tested that a right password on the no-JavaScript sign-in gives its "password check" place back. Without it, a person's own sign-ins would count as wrong passwords, and after 10 in a day they could not sign in that way. Scenario R of `human_check_real_mysql.php` now signs in correctly 11 times through the route, with the email limit raised, and expects all 11 emails. With the give-back removed (the reviewer's change) the check fails, with 10 emails; with it, 11.

### Fixed - The visitor-details clean-up no longer re-reads the whole activity log on every run (fourth-round review, Low 4, 2026-11-28)

- **The fault:** the clean-up that removes the visitor's address and browser name from activity entries after 90 days searched the whole log for "old and still has details" on every queue run. That included the run at the end of a page that queued an email. It therefore read again every old entry it had already cleared: about 600,000 rows and 1.6 to 2.6 seconds a run with a million cleared entries.
- **The fix:** it now works through the log in row-number order from a remembered mark (an internal, non-editable `tblSettings` row, `activity_visitor_details_cleared_to`). It looks at no more than 500 entries a run and never moves past an entry that is not 90 days old yet, so an entry written out of time order is only delayed, never missed. No database upgrade; on a site with a long existing log the first runs work through it 500 entries at a time.
- Shown failing first on MySQL 8.0 (new scenario 12d in `email_queue_real_mysql.php`): with 16,384 cleared old entries, one run read 16,387 rows to clear one entry. Now it reads 7. Removing the "never past an entry that is not old yet" rule fails the same scenario.

### Security - The error log no longer keeps written-out email addresses or one-time links (fourth-round review, Low 3, 2026-11-28)

- **The fault:** the error log hid an email address only when it had a real `@`. A browser sends a form field in a page address as `alice%40example.test`, so such an address (in the page address or the Referer header) was stored in clear for 90 days. A fault on the reset-password, verify-email or email sign-in page also stored the whole page address, including a one-time link that might still work.
- **The fix:** the shared masking rule (`fn_log_mask.php`) now also sees `%40` and `%2540`, and the new `maskSecretQueryValues()` replaces the value of `token`, `code`, `state` and `email` in any address with `[removed]` (also inside an address carried in another one, such as `?next=`). `logError()` and its plain-text fallback use both, through `maskLogSecrets()`, on every text field. Entries written before this change keep what they hold until the 90 days pass. The privacy page now says one-time link codes are never kept either.
- Shown failing first: 10 new checks in `tests/test_log_mask.php`, and on MySQL 8.4 a real error-log row (`email_queue_real_mysql.php`) held the full token and `it-low3-url%40…`. Both pass now.

### Security - Admin pages run scripts only from the two pinned CDN folders; jQuery has its integrity hash (fourth-round review, Low 2 and Info 2, 2026-11-28)

- **The fault:** the admin area's security policy allowed scripts from anywhere on `cdn.jsdelivr.net`. jsDelivr serves any public npm package or GitHub file, so a single injected `<script src>` tag could still run anyone's code on an admin page. jQuery was also loaded with no integrity hash.
- **The fix:** the admin policy (in `admin/.htaccess` and in the PHP copy, `adminSendSecurityHeaders()`) now allows only `cdn.jsdelivr.net/npm/jquery@3.7.1/` and `cdn.jsdelivr.net/npm/bootstrap@5.3.3/`. jQuery now carries its integrity hash on every page. The hash was taken from the committed local copy, which is byte for byte the jsDelivr file, and its SHA-256 is the one jQuery publishes. A changed CDN file is refused and the local copy is used.
- **The check for inline event handlers (Info 2)** now finds any `on...=` attribute (it knew only some, so `ondblclick` or `onpointerdown` passed).
- Shown in a real browser (headless Edge, outside hosts blocked): on an admin page, scripts from `jsdelivr.net/gh/...` and from another npm package were refused by the policy, and the two pinned folders were allowed. With the old policy nothing was refused. The new checks in `tests/test_admin_csp.php` failed first (3).

### Security - The offline worker no longer keeps admin pages or signed-in pages (fourth-round review, Medium 2, 2026-11-28)

- **The fault:** the offline worker (`public_html/sw.js`) kept a full copy of every page visited, including the admin settings, plans and prices pages, whatever the server said. After signing out, with the network off, those copies could still be read on that computer. Pages drawn for a signed-in visitor (with the email address in the menu) were kept the same way.
- **The fix:** the worker now never keeps a response the server marks "no-store" or "private" (one check, `mayKeepCopy()`, before every stored copy), and `/admin` and `/install` are on its private list. The start-up code now sets PHP's own "no-store" header rule itself, so a host's settings cannot change it. The cache version moves to v5, so copies kept by older versions are deleted when a visitor's browser picks up the new worker.
- **What visitors notice:** every page of the site is sent "no-store", so with the network off a visitor now gets the "You are offline" page instead of an old copy of a page. Pictures, styles and scripts are still kept for speed.
- Shown in a real browser (headless Microsoft Edge, every host except 127.0.0.1 blocked): with the old worker, `/admin/settings/` and `/admin/plans/` were kept and "Settings | CueRCode" was shown offline after signing out. With the new one, a planted v4 copy was deleted, no page was kept, and offline every address showed the offline page. The new `tests/test_offline_worker_privacy.php` (16 checks) failed 12 on the old code.

### Security - A look-alike spelling of an email address no longer finds someone's account (fourth-round review, Medium 1 and Info 5, 2026-11-28)

- **The fault:** the database compares email addresses in a way that ignores accents, zero-width spaces, control characters and full-width letters, so `alicé@…` or `al<zero-width space>ice@…` found Alice's account. The no-JavaScript sign-in counts its daily password checks under the spelling typed, so each new spelling got a fresh 10 guesses at Alice's password, and a right guess sent Alice a real "approve this sign-in" email. The same comparison was used by the normal sign-in, sign-up, forgot password, "send me a new link", Google/Microsoft sign-in, the admin command line's look-up and its "cancel unsent emails" step, and the two erasure steps on the email queue.
- **The fix:** all of these now use one rule, `emailExactMatchSql()` in the new `_functions/fn_email_match.php`. The ordinary comparison is kept, so the look-up stays instant, and a byte-for-byte comparison must also hold. Addresses are stored in lower case and typed addresses are lower-cased first, so only look-alikes are affected. Sign-up of a look-alike is still refused by the unique key, as "that address is taken". No database upgrade.
- Shown failing first: new scenario EX in `account_recovery_real_mysql.php` failed 17 checks on MySQL 8.0, and the four look-alike spellings each got a sign-in email in scenario R of `human_check_real_mysql.php` on MySQL 8.4. Both pass with the fix. The new `tests/test_email_exact_match.php` (18 checks) fails if any bare comparison comes back.

### Fixed - Test web servers are always stopped (2026-11-28)

- The real-HTTP test script (`human_check_real_mysql.php`) stopped its PHP web server only when it reached its last scenarios, so a failed check, a crash, Ctrl+C or a killed run left the server running (three were found). Servers are now started through `tests/lib/web_server.php`, which runs them under a small supervisor that stops the server as soon as the script ends in any way, including kill -9.
- Shown first: killing the old script with kill -9 left its server running; with the change, kill -9, SIGINT and SIGTERM left none. The new `tests/test_integration_web_server.php` proves seven ways of ending with a real server, plus a control case that shows the old way leaving one behind.

### Fixed - The error log and visitor details in the activity log are no longer kept for ever (#179, 2026-11-28)

- **Time limits:** the email queue job's clean-up now deletes error-log entries after 90 days, and removes the visitor's internet address and browser name from other activity-log entries after 90 days (the entries themselves, saying what happened and when, are kept). Both periods are new settings a Global Admin can change (1 to 3650 days) in the "Email records and logs" section of `/admin/settings/`. 90 days is a starting value, not an owner decision. The admin change log is not touched. No database upgrade. Needs the cron job, like the email-record clean-up.
- **No email addresses in the error log:** a database error that quotes a refused value, a page address with `?email=` or a Referer header used to put an email address into the error log in clear. Every text field of a new error-log entry now shows `[address]` instead. Entries written before this change keep what they hold until the 90 days pass.
- **Privacy page:** section 7 now states both periods actually in force. The legal wording still needs review (#38).
- Shown failing first: 12 unit checks in `tests/test_email_queue_runner.php` and 4 in `tests/test_email_log_privacy.php`; on MySQL 8.4 a real error-log row held the addresses from its title, detail, backtrace, page address and Referer header; then all passing.

### Fixed - The account page shows dates in the site's time zone (#178, 2026-11-28)

- The "Saved", "Linked", "Created" and "Last used" dates on `/account/` showed the time as the database stores it (UTC), not in the site's time zone, so near midnight they could show the wrong day. They now use one helper, `siteFormatDatabaseTime()`. Nothing changes on a site whose time zone is UTC (the default). Display only.
- Shown failing first (3 of the new checks in `tests/test_account_ui.php`), then passing.

### Security - Per-address limits count an IPv6 connection once (#177, 2026-11-28)

- **The fault:** the limits on "forgot password", "send a new verification link", the human-check form limit and the API's limit for callers without a key counted each full IPv6 address separately. One home or phone connection is normally given a whole block of IPv6 addresses (a "/64"), so one visitor could pick a fresh address for every request and never reach a limit. The no-JavaScript route already counted the /64.
- **The fix:** every per-address limit now counts an IPv6 address as its /64 block, by one shared rule (`clientAddressCountingKey()` in `fn_client_ip.php`). IPv4 is unchanged. Records of where something came from (reset links, sessions, the activity log, the admin change log) still keep the real address. No database upgrade; for up to a day after the upload, older counted requests from IPv6 visitors are not added to the new count.
- Shown failing first on MySQL 8.4 (new scenario V6 in `account_recovery_real_mysql.php`: ten forgot-password requests from ten addresses in one /64 and an eleventh were all let through; the API limit was not reached) and in `tests/test_client_ip.php` (7 failed); then passing.

### Fixed - Third-round review: test gate and guard findings (Low 2-4, Info 1, 2, 4; 2026-11-28)

- **The deploy gate no longer breaks after a squash or rebase merge (Low 2).** The migrations test read an old `install.sql` from git history (commit 76b1af7), which such a merge removes from the branch. It is now a committed, byte-for-byte copy (`tests/integration/fixtures/install_76b1af7.sql`), refused unless its fingerprint matches and, where history still has the commit, unless it is identical to it.
- **Two untested protections now have tests (Low 3):** a money column already at three decimal places but with too few whole digits is widened, not skipped; and the Free plan's card never carries price points.
- **The test-server guard checks it can see every database (Low 4).** It refuses an account without the server-wide right to list all databases, because such an account would not see a live database it has no rights to.
- **Smaller hardening (Info 1, 2, 4):** the "the price columns would round this" rule is tested on its own; a widening step in a database upgrade may contain nothing after the column type except a number default and a description; the shared test runner removes each test database after its script.

### Security - Signing in without JavaScript can no longer lock someone's account (third-round review, Medium 1, 2026-11-28)

- **The fault:** the email-confirmed sign-in for visitors without JavaScript has no human check, and wrong passwords typed through it counted toward the account's lock-out. Five posts with wrong passwords from one internet address (inside its limit of 5 an hour) locked any account for 15 minutes, and one more post every quarter of an hour kept it locked.
- **The fix:** wrong passwords typed through that route no longer count toward the lock-out. Guessing stays bounded per address (5 an hour, as before) and now also per account: the route checks at most 10 wrong passwords for one account in 24 hours (new setting "Most wrong passwords checked for one account in 24 hours", 1-100, on `/admin/settings/`, Human check section). After that it stops checking that account's passwords until the day is over, with the same answer as always. The normal sign-in form, its lock-out and the route's one answer are unchanged. No database upgrade. (Corrected after the fourth-round review: a person without JavaScript has only this route, so a stranger who uses up the 10 checks still keeps them out of it for the day. Decision 0044 accepts that risk.)
- Shown failing first over real HTTP (new scenario R in `human_check_real_mysql.php`, MySQL 8.0.36): after five wrong route posts the right password through the normal form was refused; now it signs in.

### Security - The admin area refuses inline scripts (#154, 2026-11-28)

- The admin security policy (`public_html/admin/.htaccess`) no longer allows inline scripts: scripts may only come from files on this site and from cdn.jsdelivr.net. The admin pages also send the same script rule themselves, in case a host ignores `.htaccess`.
- The inline scripts of the shared header and footer and of the "page not found" page moved, unchanged in behaviour, into `assets/js/cuercode-head.js`, `cuercode-fallback-jquery.js`, `cuercode-fallback-bootstrap.js`, `cuercode-page.js` and `cuercode-error.js`; the avatar's `onerror="..."` became a `data-` attribute. The offline cache lists the new files (version v4). The public site's policy is unchanged (some public pages still have inline scripts).
- Shown failing first: `tests/test_admin_csp.php` (20 checks), and in headless Microsoft Edge the tight policy on the old pages blocked 9 scripts on each admin page. After the change no admin page, the non-admin "not found" answer or the checked public pages reported a blocked script; light/dark and colourblind buttons, "Go back", the offline worker and the fallbacks with the CDNs blocked all worked. Apache itself was not used.

### Fixed - Email addresses in the activity log are no longer kept for ever (#129, 2026-11-28)

- **Deleted after a set period:** the activity log's email entries (they name the recipient) are now removed by the email queue runner's clean-up: queued, sent and skipped ones after the "sent and skipped email records" period (default 30 days), failed ones after the "given-up" period (default 90). These are the two settings a Global Admin already edits on `/admin/settings/`; their wording says they now cover the log too. Other activity-log entries are not touched. No database upgrade.
- **Removed when an account is erased:** in the same step as the erase, the address in those entries becomes `[address removed]`, and sent or skipped email records keep their status and times but lose the address, name and details.
- **Privacy page:** section 7 now states the periods actually in force, and the erasure part says the address is removed from email records and the log. The wording still needs the legal review (#38).
- **Needs the cron job:** nothing is deleted on a server where the queue runner never runs.
- Shown failing first (9 unit checks; 6 real-database checks in `email_queue_real_mysql.php` and 5 in `account_recovery_real_mysql.php` on MySQL 8.0.36), then passing on MySQL 8.0.36 and MariaDB 10.6.

### Fixed - Links, sign-ins, lock-outs and API keys expire at the right moment in any site time zone (#158, #130, 2026-11-28)

- **The fault:** the database stores times in UTC, but PHP read them in the site's own time zone (`site_timezone`). With any zone other than UTC, emailed links, signed-in sessions, account lock-outs and API keys ended hours early or late (an ended session could stay signed in for the length of the offset; a new link could be refused at once). The seeded value is UTC, so a normal install was not affected.
- **The fix:** every "has this ended?" question is now asked in the database, on the same clock that wrote the time (verification and reset links, the two session checks, both lock-out checks, API key expiry), and a new lock-out is written with the database clock too. No database upgrade and no setting change is needed.
- Shown failing first (new `tests/integration/site_timezone_real_mysql.php`: 23 of 100 checks failed on the old code on both MySQL 8.0.36 and MariaDB 10.6, across five time zones; and 5 of 6 in the new `tests/test_expiry_clock.php`), then all passing.

### Added - Prices with three decimal places, and larger prices (#176, decision 0042, 2026-11-28)

**Apply database upgrade 0006 after deploying** (`/admin/upgrades/` or `migrate.php --apply`). Until it is applied the price screens and settings wait for it, as with every upgrade.

- **Kuwaiti, Bahraini, Omani, Jordanian, Iraqi, Libyan and Tunisian dinars and rials can now be offered** (KWD, BHD, OMR, JOD, IQD, LYD, TND). They use three decimal places, and the price columns held two. Upgrade 0006 widens every money column (plan prices, the price list, discounts, payments and one-off purchases) from `DECIMAL(10,2)` to `DECIMAL(15,3)`: three decimal places and up to 12 whole-number digits. It only ever makes a column wider, so no stored amount changes (6.99 is read back as 6.990, the same amount); it is safe to run again, a run that stopped half-way finishes the rest, and it refuses, rather than narrows, a column someone already widened by hand. The upgrade tool has a new step type for this, `widen_decimal_column`, the only one allowed to use `MODIFY`.
- **The largest price that can be typed is now 999,999,999,999 of the currency's smallest unit** (9,999,999,999.99 in pounds, 999,999,999.999 in dinars, 999,999,999,999 yen), up from 9,999,999 (99,999.99), which was too small for currencies with very small units such as the Indonesian rupiah. It fits the columns and cannot overflow PHP's whole numbers (the largest sum worked out is about 10^16; PHP's limit is about 9.2 x 10^18).
- **Every money path was checked for a two-decimal assumption:** reading typed and stored amounts, formatting (the pricing page now reads "6.990" correctly; "From KWD 99" drops ".000" like "From £99" drops ".00"), percentage and fixed discounts and the "a month" figure (whole numbers of the smallest unit, unaffected), comparisons (by amount, not text, so "6.990" and "6.99" are the same price), the copy into the older price columns, and the account export, which now writes each payment amount in its currency's own decimal places (`"12.50"`, `"1.234"`, `"1200"`) - described in `openapi.json`. The free-trial plan list read prices with at most 8 whole digits; now 12.
- Shown failing first (36 unit failures across five test files on the old code, two of the files stopping early at a function that did not exist yet; and the new real-database scenarios on the old code), then passing: unit suite on PHP 8.5.12; on MySQL 8.0.36, MySQL 8.4 and MariaDB 10.6, `migrations_real_mysql.php` (new scenario P: amounts kept, run again, half-applied, narrowing and a changed "may be empty" refused) and `admin_plans_real_mysql.php` (new scenario O: KWD 2.125, BHD 2.075, IDR 49,999,000.00 and the largest typed amount saved and read back exactly, KWD as the main currency).

### Fixed - Admin status wording during a human-check outage (decisions 0037 and 0038, 2026-11-28)

- The human-check status on `/admin/settings/` said "every form is refused" when every provider is down (and "the other forms are refused" in the sign-in-only mode). The email-confirmed route for visitors without JavaScript asks no provider, so it stays open in both modes; the status, the "refuse" choice and the setting's help now say so. Shown failing first (5 checks in `test_human_check_fallbacks.php`), then passing.

### Changed - The Free plan can never have a price (#175, decision 0041, 2026-11-28)

- **The Free plan keeps its "Create free account" button for good.** It is the plan every new account gets, and a price would replace the sign-up button, so nothing can give it one: the price editor and hand-made requests (every kind of price), a "new version" under its key, the copy into the older price columns, the free-trial setting, and the starting data. Its prices screen now says plainly why, instead of showing the price forms.
- **Older data cannot hide the button either.** A price row or figure already on the Free plan is ignored by the pricing page, put back to zero in the older columns the next time prices are copied (for example when the main currency changes), and listed on its prices screen so it can be retired or deleted.
- Shown failing first (10 unit checks and 6 real-database checks on the old code), then passing: unit suite on PHP 8.5.12, and `admin_plans_real_mysql.php` (157 checks, new scenario N) on MySQL 8.0.36, MySQL 8.4 and MariaDB 10.6.

### Added - The real-database tests run automatically and block a deploy (#174, decision 0040, 2026-11-28)

- **Every script in `tests/integration/` now runs on GitHub** on every pull request and push to a tier branch (`ci.yml`) and before every upload (`deploy.yml`, which now waits for it as well as for the PHP checks and the unit tests). Each run uses three throwaway database servers that GitHub starts and deletes: MySQL 8.0.36, MySQL 8.4 and MariaDB 10.6. A failure on any of them stops the upload.
- **One shared script, `tools/ci/run-integration-tests.sh`,** used by both. It fails when a required script is missing, when none ran, when any fails or prints deprecation text, or when part of one could not run. Before anything runs, `tools/ci/integration_db_guard.php` refuses any server that is not on the same machine or that holds a database other than the server's own and test ones, so it can never touch a real site.
- **Proved locally the way GitHub runs it:** the shared script inside a Linux PHP 8.4.27 container as a normal (non-root) user, on the network of a throwaway database container: all eight scripts passed on MySQL 8.0.36, MySQL 8.4.13 and MariaDB 10.6. MySQL 8.4 showed no new faults. Not yet seen running on GitHub itself.
- `tests/test_deploy_test_gate.php` fails if the new job is weakened (any `continue-on-error`, `|| true`, a skipped step, a dropped database, the shared script replaced, a shallow checkout, or the upload no longer waiting for it) and proves the script's own failure cases.

### Fixes - Merged security review of the human check's no-JavaScript route (#163, 2026-11-28)

From `.claude/plans/163-merged-review-report.md` (one Medium, six Low, five Info). Each fix was first shown failing on the old code (unit tests on PHP 8.5.12; real-database and real-HTTP checks on MySQL 8.0.36 and MariaDB 10.6), and each protection the review found untested was then removed in a scratch copy to show a test now fails. Upgrade 0005 was changed in place again (still never applied anywhere or pushed): rebuild any developer database that applied an earlier version.

- **The email sign-in no longer tells a script whether a password is right (M1).** It used to answer "Invalid email or password" to a wrong password and "we have emailed you a link" to a right one, with no human check in between. Now a right password, a wrong one, an unknown address, a locked account and a not-yet-verified account all get the same answer ("If the email address and password are right, we have emailed you a link"), the same headers and cookies, the same time (0.42 s each, measured), and the same pages afterwards (the waiting box, Continue, Start again). Wrong passwords still count toward the lock-out.
- **Strangers can no longer shut the route or block one person (L1, L2).** The limits on emails now count only emails really sent, and the site-wide one is per form: forgot-password requests for made-up addresses, a flood of sign-ups, or a stranger's wrong guesses at someone's password no longer use up the real person's sign-in. The per-address limit still comes first.
- **"+tag" spellings count as one mailbox (L3)** (and dots and googlemail.com for Gmail) - only for counting; the address typed is stored and emailed unchanged.
- **Keys that cannot be read (L4):** the forms now show the email-confirmed route's button to everyone (it already worked, but only a hand-made request could use it), and the documents and admin status no longer say every form is refused.
- **Tests for the protections that had none (L5):** a stranger with their own waiting sign-in opening someone else's link, the route over its limit on all three other forms, the confirm button without or with a wrong security token, the minimum time, and the last step's own status check. The three pages now hand the route to one helper (`noScriptRouteRunForm()`), so none can ignore the limits.
- **Approving from another device (L6):** the approve page shows when, from what browser and from what internet address the sign-in was asked for, and an approval runs out after 3 minutes unless Continue is pressed. Approving from another device is kept.
- **Smaller fixes (I1-I5):** "Start again" now cancels the request (I1); the "limited" answer is about "your connection" and a separate "busy just now" answer covers the lock (I2); an address over its limit is answered at once, without the lock wait or the minimum time (I3); a provider the server's own test found down less than a minute ago is not asked at all, so nobody waits the full time limit (I4); on the route an IPv6 address counts as its whole /64 network (I5; the older emailed-link limits still count single addresses).
- **Upgrade 0005 compares "none" and the starting description byte for byte**, so a stored "NONE" or a description that differs only in capitals or a trailing space is kept.

### Fixes - Codex review of plans, prices and currencies (task 7n Phase 2, 2026-11-28, #31)

Each finding was first shown failing on the old code, then fixed. Real-database checks ran on MySQL 8.0.36 and MariaDB 10.6.

- **Every current currency can be offered (finding 1.1).** The site knew only GBP, USD, EUR and JPY, so a Global Admin could not offer, say, Canadian dollars without a code change. It now knows all 155 current ISO 4217 currencies with their official decimal places (ISO 4217 List One of 17 September 2026; fund codes, metals and the test code are left out). Which are offered is still the admin's choice in the settings. The seven currencies with three decimal places (KWD, BHD, OMR, JOD, IQD, LYD, TND) cannot be offered yet: the price columns hold two decimal places, so 1.234 would be saved as 1.23. Currencies other than pounds, dollars, euros and yen are shown with their code, for example "CAD 12.50".
- **A price form sent without its date boxes is refused (finding 1.2).** A hand-made request with the same amounts but no "on sale from / until" boxes used to clear the sale dates of every current price in the group (a future price went on sale at once; an ending offer became endless). The same applied to the "recommended" box. The form always sends them, so a request without them is now refused; boxes sent empty still clear the dates.
- **Installer: stops when an applied upgrade's file is missing (finding 2.P1).** If an upgrade was recorded as applied (for example by `migrate.php --apply` before the installer ran) and its file is then missing or cannot be read, the installer used to load the starting data without that upgrade's part, warn, and lock itself as finished - no Enterprise plan, while the record said 0004 was applied. It now refuses before changing anything, and says to put the files back or start from an empty database.
- **Upgrade 0004 no longer overwrites a description that differs only in capitals, accents or a trailing space (finding 2.P2).** The comparison is now byte for byte (`CAST(... AS BINARY)`). 0004 was corrected in place again under decision 0036: rebuild any developer database that applied the earlier version.
- **The pricing card and the admin preview use one rule (finding 3.3).** With `billing_price_points_enabled` on, the card could pick another monthly offer by its "recommended" flag. Both now show the price on sale now in each price group.
- **The preview keeps prices set the older way (finding 3.4).** A plan priced only in its older monthly or yearly column showed a figure publicly but "No price yet" in the preview.
- **"Price unavailable" when the price list cannot be read (finding 3.5).** The page used to keep the older copied figures (which may be out of date) and could call a plan "Free". The failure is logged and every card now says "Price unavailable".
- **Wording (findings 3.2 and 3.6).** The deploy gate runs the unit tests (`tests/test_*.php`), not the real-database tests in `tests/integration/`; `tools/ci/run-tests.sh`, `deploy.yml`, DEV_NOTES and AGENTS.md now say so (whether the deploy should run them is an owner question). The guard in `tests/test_commercial_literals.php` checks the starting plan keys and prices only, and now says so. The entry "A deploy now waits for the full test suite" below should be read with this correction.
- **Not changed (finding 3.1):** PHP 8.6 test failures still do not block a deploy. That is the owner's decision (0005 and 0025).

### Added - Human check on the account forms (#163, decisions 0024, 0037 and 0038, 2026-11-27) - built; Opus review fixed; Codex review owed

**Apply database upgrade 0005 after deploying** (`/admin/upgrades/` or `migrate.php --apply`). Nothing changes for visitors until a Global Admin enters a provider's keys. Upgrade 0005 was changed in place before it was applied anywhere or pushed: a developer database that applied the earlier version must be rebuilt.

- **A short "are you a person" check** from Cloudflare Turnstile, Google reCAPTCHA (version 2, the tick box) or hCaptcha on the forms to create an account, sign in, reset a password and ask for a new verification link, and on the JSON routes that do the same jobs (`/api/v1/auth/register`, `/auth/login`, `/auth/request-password-reset`). An API key does not skip it. One call (`humanCheckVerifyRequest()` in `_functions/fn_human_check.php`) does the checking everywhere, so the abuse-report form (#169) can reuse it.
- **Off until keys are entered.** On "Automatic" (the new starting value) every provider with both its keys entered is used, in the order Turnstile, reCAPTCHA, hCaptcha. Keys are entered on `/admin/settings/` (stored encrypted, never shown); the section shows which providers are in use, their last test result, and warns about the providers' published test keys.
- **When a provider cannot be reached (decision 0037):** the next configured provider is used. "Cannot be reached" is decided only by a test call the server makes itself with a dummy token, remembered for a minute, so nothing a visitor sends can cause it (a provider's "too many requests" answer counts as reachable, so a flood cannot cause it either). Only when EVERY configured provider is down is **sign-in** let through without the check (password, lock-out and limits still apply) and recorded in the activity log (at most one row a minute, plus one per account an hour); the other forms are refused. A Global Admin can choose "refuse" instead; "let every form through" is no longer offered.
- **Without JavaScript (decision 0038):** each form's `<noscript>` part offers a slower route confirmed by email, with strict, admin-editable limits (5 uses an hour per visitor address, 3 emails a day per mailbox, 30 emails an hour per form for the whole site; see the merged-review fixes above). Sign-up, forgot password and new links send their usual email (same answer either way, at least 0.4 seconds). Sign-in checks the limits, then the password, then emails a single-use 15-minute link; opening it changes nothing, its button signs in that browser only if it is the one that asked, and otherwise only approves the first browser (which then presses Continue) and says so. New page `/login/confirm/`, new email `email_sign_in`.
- **Fixes from the independent review** (`.claude/plans/163-review-report.md`): a token accepted once is recorded (as a hash) and refused if sent again (M1); saved keys that cannot be read no longer switch the check off - the forms are refused and the status says so (M2); a provider reply in the documented shape is followed whatever its HTTP status, and faults on our own server count as "set-up wrong", never "down" (L1); the host name is compared with the site's own names, not the visitor's Host header (L2); the "every page makes the call" tests ignore comments (L3); a test that passed for the wrong reason now checks the real text (L4); hCaptcha's `not-using-dummy-passcode` is a failed check unless our own site key is a test key (L5); the four web forms are rate limited per visitor address before the provider is called (30 an hour, admin-editable).
- **If it locks everyone out**, `php _includes/cli/human_check.php off` on the server switches it off (with a row in the admin change log); `... on` puts it back.
- **Content security policy** (`public_html/.htaccess`) allows exactly the three providers' script, frame, style and connect addresses; the admin area's policy does not.
- **Privacy page:** section 5.1 names the providers in use and links to their privacy policies (or says none is in use); 4.4 says the provider may set its own cookie; 6 says the providers are US companies. Still for the legal review (#38).
- **Database upgrade 0005:** the provider setting gains "auto" ("none" now means off; an untouched "none" moves to "auto", a choice an admin or the command line made is kept), plus the outage rule ("signin_only"), the waiting time (5 seconds), the form limit and the three no-JavaScript limits, and the tables `tblHumanCheckTokens`, `tblHumanCheckState`, `tblNoScriptRequests` and `tblEmailSignInRequests`.
- **API:** optional body fields `human_check_token` and `human_check_provider`; error codes `HUMAN_CHECK_REQUIRED` (400), `HUMAN_CHECK_FAILED` (403) and `HUMAN_CHECK_UNAVAILABLE` (503), all in `openapi.json`; `/auth/login` describes the outage rule.
- **Tests:** `tests/test_human_check.php`, `tests/test_human_check_review_fixes.php` and `tests/test_human_check_fallbacks.php` (stand-in replies only, no real provider called), and `tests/integration/human_check_real_mysql.php` (real database and real HTTP with outbound requests switched off in the web server; scenarios A to L, including two "at the same moment" races). The real-HTTP run found that the new form rate limit was never recorded on the web pages (a helper file was not loaded); fixed before commit.

### Fixes - Recheck of the plans and prices review fixes (task 7n Phase 2 recheck, 2026-11-27, #31)

Each finding was first shown failing on the old code, then fixed.

- **Rebuild any database that applied the 26 November version of upgrade 0004.** Upgrade 0004 was corrected in place before any deploy (decision 0036). A database that already had the earlier version keeps its draft prices and the old plan descriptions for ever, because an applied upgrade never runs again. Drop it, create it again empty and run the installer. (No live database exists, so only developers' own or throwaway databases are affected.)
- **Installer: stops when an applied upgrade's file has changed (recheck finding 1).** Before changing anything, the installer now checks whether this database applied any upgrade from an earlier version of its file. If so it stops, changes nothing, does not lock itself, and says to start again with an empty database. Before, it warned and then locked itself as "successful" with data that did not match a normal install. The upgrade tool's warning about a changed file now also says what it means for that database (recheck finding 5).
- **Plans the site relies on can no longer leave the pricing page by other routes (recheck finding 2).** The plan for visitors, the free plan and any plan a setting names now also refuse "Contact us" (it replaced "Create free account"), a sales cap, and display order 0 (it hid the card; the visitors' plan keeps its 0, as it never has a card). The free-trial setting now lists and accepts only paid ordinary plans on sale with no sale dates, no cap, a display order above 0 and their own buy button; before, a plan whose sale dates had ended could be chosen.
- **The deploy gate can no longer be quietly switched off (recheck finding 3).** `tools/ci/run-tests.sh` now fails when no tests ran, when fewer than 45 test files exist, or when the runner ran fewer files than `tests/` holds; before, an empty test folder passed. `tests/test_deploy_test_gate.php` now fails if either gate job in `deploy.yml` lets a failure through (`continue-on-error` beyond PHP 8.6, on a step, `|| true`, `set +e`, or PHP 8.4 / 8.5 dropped), and proves it by applying each of those changes to a copy of the real file.
- **Pricing page: the note above the cards only mentions price promises the cards really make (recheck finding 4).** It said "Each plan says how long you keep the price you sign up at" even when no card said so (before upgrade 0004 none does). It now says that only when every priced card states a promise, says "Where a plan promises to keep your price, its card says for how long" when only some do, and leaves it out when none does.
- **Database upgrade check: `ST_Collect()` refused too (recheck finding 6).** MySQL 8.0's spatial aggregate gives one row from an empty table like `MAX()` (measured on MySQL 8.0.36; MariaDB 10.6 has no such function), so a step using it in a write to a starting-data table is now refused before anything runs. Comments that said `seed_data.sql` sets its own SQL mode were corrected: it sets only the character set (recheck finding 7).
- **Deploys to the same branch now queue (recheck finding 8).** `deploy.yml` has a concurrency group per branch that never cancels a running deploy, so two pushes in quick succession can no longer upload over each other, and an upload is never stopped part-way. A newer push replaces one that is still waiting to start. Not yet seen running on GitHub.

### Fixes - Independent review of plans, prices and currencies (task 7n Phase 2 review, 2026-11-27, #31)

Each finding was first reproduced (a test failing on the old code), then fixed. Real-database checks ran on MySQL 8.0.36 and MariaDB 10.6.

- **Installer: the starting data and the repeat of earlier upgrades now land together (F1).** If `migrate.php --apply` had been run before the web installer, the installer loads the starting data and repeats the upgrades' starting-data parts (the Enterprise plan, the draft prices) in one transaction, under the upgrade lock. Before, when the repeat failed (for example because an upgrade was running at that moment), the reload the page asked for skipped it and the installer locked itself as "successful" without Enterprise and with the old prices. Now a busy upgrade means nothing is loaded, and a failed repeat undoes the starting data too, so the reload loads everything.
- **Upgrade 0004 no longer puts a draft price in the price list over the owner's own price (F5).** The GBP price points are now copied from each plan's own price columns after the placeholder prices are moved, so a price the owner had already changed (for example Pro at £5.49) is the price in both places. Before, the list held the draft (£6.99) and the next save of any other price of that plan, such as the yearly one, copied the draft onto the pricing page without a warning.
- **Pricing page: a paid plan with no price says "Price coming soon" (#160, decision 0021).** Only the two plans people get without paying (the plan for visitors and the free plan new accounts get) can read "Free" with the "Create free account" button. Any other plan with nothing on sale shows "Price coming soon" and no sign-up button (with prices hidden it says "Price to be announced", as before).
- **Pricing page: prices follow their sale dates (F6).** The page now works each plan's monthly and yearly figures out from the price list when it loads, so a price whose "on sale until" date has passed disappears and one scheduled to start appears, without anyone saving. When nothing is on sale for a paid plan it says "Price coming soon" (decision 0021). Deleting a plan's last price no longer leaves the deleted figure on the page. The admin price screen shows the same live figures.
- **Plans the site relies on can no longer be hidden with sale dates (F3).** The plan for visitors, the free plan and any plan a setting names (such as the free-trial plan) already could not be taken off sale; giving them an ended or future sale date through the details form did the same thing (the Free card, the only sign-up button, left the pricing page). Such dates are now refused with the reason.
- **Database upgrade check: aggregate functions refused in steps that write to the starting-data tables (F2).** The check that an upgrade step can never fill an empty starting-data table missed `MAX()`, `COUNT()` and similar, which return one row even from an empty table. Those, and `GROUP BY` / `HAVING`, are now refused before anything runs. The real upgrades were already safe.
- **Guard against prices written into the code now also reads page text and whole pence (F4).** `tests/test_commercial_literals.php` missed a starting price typed into a template's HTML ("Pro is £6.99 a month"), inside a longer string, or as pence (`moneyFormat(699, 'GBP')`). It now catches all three; nothing in the code today trips it.
- **A price save at the same moment as a change of main currency no longer undoes the change for that plan.** The review spotted this by reading; it was reproduced on both databases (the plan's older price columns ended up back in the old currency). The price save now reads the main currency inside its own transaction, waiting for a currency change in progress. The other race the review named (the free-trial plan setting saved while that plan is deleted) was tried in both orders on both databases and could not happen: one of the two always waits for the other and is then refused.
- **Pricing page: each plan states its own price promise (#159, decision 0020).** The fixed sentence "we will always honour your price for any subscription already in progress" is gone. Each paid card now says what its plan promises: for as long as you stay subscribed, for the first N months, or that the price can change from your next payment - from the plan's own setting, or the site-wide one when the plan sets none. Anything unknown promises nothing. No promise is shown on free cards or while prices are hidden.
- **Starting plan descriptions mark unbuilt features as coming soon (#161, decision 0022).** Upgrade 0004 now changes the starting Pro wording to "For individuals who need dynamic QR codes, analytics and automation (all coming soon)." and the Business wording to "For teams and organisations that need enterprise-scale volume, with organisation-wide single sign-on (SSO) and team roles coming soon." A description an admin has already changed is left exactly as it is.

### Changed - A deploy now waits for the full test suite (#155, decision 0025)

Nothing is uploaded unless the test suite passes on PHP 8.4 and 8.5 (8.6 is report-only). The suite is run by one shared script, `tools/ci/run-tests.sh`. Not yet seen running on GitHub.

### Added - Plans, prices and currencies (task 7n Phase 2, 2026-11-26, #31) - built, independent review owed

**Apply database upgrade 0004 straight after deploying** (`/admin/upgrades/` or `migrate.php --apply`). Charging stays switched off.

- **Money in whole pence** (`_functions/fn_money.php`): prices are never handled as floating-point numbers. Commit 87cbaf1.
- **Database upgrade 0004:** plan kind, "Contact us" button, sale dates, sales cap and price promise; price-point groups; currency, price-promise and "show prices" settings; the Enterprise plan; draft GBP prices (Pro £6.99 / £49.99, Business £24.99 / £199.99, Enterprise from £99). Only untouched placeholder prices are moved. Commit 97cbaf0.
- **Admin screens** at `/admin/plans/`: make, change, retire, restore, delete and version plans, and set £, $ and € prices; a bought price cannot be changed. Commits 30f08cd, c853f76.
- **Pricing page:** shows only ordinary plans inside their sale dates; a "Contact us" card ("From £99/month"); prices can be hidden with one setting; a plan with a price is never wrongly shown as "Free". Works before upgrade 0004 too (old prices, no Enterprise). Commit 7bf5603.
- **Preview** at `/admin/pricing-preview/` (Global Admins only): the pricing page using the prices set per currency, with missing prices said to be missing. Commit 7bf5603.
- **Guard test:** no starting plan key or price may be written into the code. Commit 61df78b.

### Security and fixes - Codex re-check of the review fixes, round 3 (2026-11-25, queue F2, #113)

Codex re-read the round-2 fixes (read-only, no PHP or MySQL) and raised four leads. All four were reproduced or shown on the real code first (MySQL 8.0.36 and MariaDB 10.6.28 in Docker) and are fixed with tests.

- **Installer: a present "starting data loaded" marker now always means skip (decision 0018).** If the installer's lock file was lost and the owner had deliberately emptied the QR types, logos and plans tables, the installer used to put the default rows back. It now leaves them alone. To force a clean re-seed, remove the `seed_data_loaded` row from `tblSettings` (and empty the three tables) first; the installer's message says so. No marker and empty tables is still a fresh install and still seeds. Commit 28f8e4d.
- **Installer: "complete" without the marker now needs the starting settings too.** A database holding all 68 starting rows but missing a starting setting used to be called complete, so the installer skipped the seed and locked itself. It now also needs nine named key settings and at least 80 settings rows (a test reads `seed_data.sql` so the list cannot drift); otherwise it is "part-loaded" and the installer stops and says what is missing. Commit 28f8e4d.
- **Admin change log: "table missing" is now read from the database's own error.** The check used a count from `INFORMATION_SCHEMA`, which only lists tables the account may see, so an existing table the account could not read counted as "missing" (shown on MySQL 8.0.36) and an admin action went to the activity-log stand-in. A cheap `SELECT 1` on the table now decides: error 1146 means confirmed missing; success means it exists; any other error (no permission, lost connection, timeout) means "could not tell" and the action is refused. Proved with a restricted database user on MySQL 8.0.36 and MariaDB 10.6.28. Commit 6b205e5.
- **Library watch: `withdrawn` must be a real timestamp.** `{"id":"GHSA-example","withdrawn":true}` (or `"yes"`) used to hide an advisory. `withdrawn` must now be absent or an RFC 3339 timestamp; anything else is "could not check". Commit ab1fa31.
- Suite: 6409 assertions in 45 files (PHP 8.5.12). Real-database scripts pass on MySQL 8.0.36 and MariaDB 10.6.28 (migrations 121, admin access 167, admin settings 232 checks).

### Fixes - Codex re-check round 4 (2026-11-25, queue F2, #113)

- **Installer: a missing starting setting can no longer be hidden by an unrelated extra one.** For a database with no completion marker, the check counted all settings rows against a minimum of 80, so one extra row (added by an upgrade or the owner) covered a missing setting such as `copyright_year` and the database was called complete. Every one of the 80 starting settings is now checked by name; the message names up to five missing ones and says how many more. A database with the marker, or an empty one, behaves as before. Suite: 6405 assertions; real-database script 124 checks on MySQL 8.0 and MariaDB 10.6.

### Security and fixes - Codex re-check of the review fixes, round 2 (2026-11-25, queue F2, #113)

Codex re-read the round-1 fixes read-only and raised six leads. All six were reproduced on the real code first (MySQL 8.0.36 and MariaDB 10.6.28 in Docker; PHP 8.5.12, and PHP 8.4.27 with ImageMagick 7.1.2) and are fixed with tests.

- **Admin change log, before database upgrade 0002 (the most serious).** If the stand-in record in the activity log could not be written, or the "does the change-log table exist?" check failed, the admin password re-confirmation still unlocked editing and an admin upgrade still changed the database, with no record of either (reproduced on MySQL 8.0.36). Both now refuse. First installs, where the record can be written, work as before. Commit 837c932.
- **Installer: "all the starting data is here" now means all of it.** One QR code type, one logo and one plan used to count as complete, so the installer skipped the starting data and locked itself. The starting data now ends with a completion marker; without it, all 38 code types, 26 logos and 4 plans must be there. The message for a part-loaded database says what is there and warns not to empty anything on a site already in use. Commit aeaff51.
- **Installer: only into tables that can undo a failed load.** A starting-data table using the MyISAM storage type kept its rows after a failed load was rolled back, while the page said nothing was kept. The load now checks every table first and refuses, writing nothing, with a plain reason and the one-line fix. Commit aeaff51.
- **Bot-protection setting description** now names hCaptcha whether the installer or the upgrade tool runs first (it kept the old wording if the upgrade tool ran first). Commit b9922c9.
- **Library watch** no longer reports "no advisories" for an OSV answer of `"vulns": null` or an advisory with no id; both are "could not check". Commit bcfbbc2.
- **Logo test** now proves an SVG logo really reaches a PNG QR code where Imagick can draw SVG, and was shown to fail on the code from before the ImageMagick 7 fix. Commit a446a3c.
- Suite: 6360 assertions in 45 files (PHP 8.5.12); 6355 on PHP 8.4.27 with Imagick.

### Security and fixes - Independent cross-system review by Codex (2026-11-25, queue F2, #113)

Codex (OpenAI) reviewed the new-install work read-only and reported 29 findings. Each was checked against the real code first (on throwaway MySQL 8.0 and MariaDB 10.6, PHP 8.4 and 8.5, and real Imagick 7 where it mattered); 27 were real and are fixed with tests, 1 is fixed in the files Codex named with the rest tracked in #157, and 1 was not a fault (measured).

- **Logos (two high).** A request could name any readable file in the server's temp folder as its "logo" and get its contents back inside an SVG QR code (reproduced). Request-supplied paths may now only point into uploads/logos, and the SVG overlay embeds only a real PNG, JPEG, GIF, WebP or SVG image. A 116-byte SVG asking to be drawn 12000 x 12000 pixels made Imagick use about 1.95 GB (measured); SVG logos are now refused above 4096 x 4096. Base64 logos no longer leave temp files behind. On ImageMagick 7, raster QR codes now really get their SVG logo (they silently lost it before). Commit d2f87cb.
- **Installer.** The starting data now loads all-or-nothing, a part-loaded database is recognised and refused instead of being locked in as "done" with no logos or plans (reproduced), only one installer can run at a time, a missing seed file stops the install, a failed check is an error, and a wrong database password shows the plain message instead of crashing with the database's own text (reproduced on PHP 8.4.27 and 8.5.12). The seed's settings insert now skips settings an upgrade already added, so the install also works after `migrate.php --apply`. Commit d9d95e2.
- **Account recovery.** The reset form keeps its link after "passwords do not match"; erasing an account also removes its passkeys, its emailed links and any email still waiting for it; a link that expires while the request waits is refused; resets and password changes wait (with a plain message, `503 DATABASE_UPGRADE_NEEDED`) until database upgrade 0003 is applied; "Forgot password" no longer answers more slowly for a known, busy account (1.47 s before, 0.25 s now). Commit c773370.
- **Admin.** Editing unlocks only if the confirmation was written to the change log; upgrades record that they are starting before they change anything; an `http://` Origin is refused on a request the server knows came over HTTPS. Commits 3123240, 2578216.
- **Settings and encryption.** Clearing the Microsoft token cache is now part of the save, and a save whose cache cannot be cleared is refused; an encrypted empty value can be decrypted. Commit 5882361.
- **Developer pages.** No sample puts an API key in browser code any more (with a plain warning); key rotation advice now says there is a gap and how to avoid it; the iframe advice is gone (the site refuses other websites' frames); the Swagger page shows its fallback link if either library fails. Commit 18a87c9.
- **Library watch and guide.** The watch reads the final status after a redirect, reports a stale version mapping instead of checking the wrong version, and only counts a real OSV answer as checked; the install guide no longer says emails start sending before the cron job exists. Commit a6e6394.
- **Code standards.** Shorthand (`??`, ternaries) rewritten in the files the review named; a new test stops it growing anywhere (183 older uses tracked in #157). Commit 11776e8. Suite: 6302 assertions in 45 files.

### Fixed - Website address setting: wrong advice about test sites, and new warnings (2026-11-25, review follow-up)

- **Wrong advice removed.** Live, alpha and beta all use one database, so they share ONE Website address. The help text, `docs/INSTALL.md`, DEV_NOTES and the changelog no longer say a test site needs its own address; they now say it must stay the live address unless that copy has its own database.
- **Warnings added.** The settings help says to register the new Microsoft/Google callback addresses first, and that the address also feeds every page's main-address and share-preview tags and the developer pages' example addresses. A warning in plain English now shows on the admin overview and in `process_email_queue.php --check` when the stored address is empty, not https, not valid or not tidy. It warns only; links are built exactly as before.
- **Smaller fixes.** "A trailing slash is removed for you" replaces "no trailing slash". The no-scope API key message now says open endpoints (`/types`, `/formats`, `/health`, `/auth/*`) still work, and shows in its own warning box instead of the green success box. `tests/README.md` now lists all 44 test files.

### Added - Monthly library watch (2026-11-25, queue F8, #139)

- **New monthly check of the hand-downloaded libraries** (`.github/workflows/library-watch.yml`, also has a "Run workflow" button). It looks up the newest release of each of the 10 libraries we keep (chillerlan/php-qrcode, php-settings-container, FPDF, tc-lib-barcode, tc-lib-color, Bootstrap, jQuery, Font Awesome, Swagger UI, Twemoji) and asks the OSV security-advisory database whether any known advisory affects the version we use.
- **One tracking issue, "Library watch: updates / advisories"**, is created or refreshed with a plain-English report and how to upgrade by hand. Nothing is upgraded or closed automatically. A red run means a security advisory; a failed lookup is reported as "could not check" and never as "up to date".
- **One list of pinned versions:** `web/CueRCode.net/_libraries/PINNED_VERSIONS.json` now also lists the front-end libraries and where to look upstream. Twemoji's version still comes from `tools/emoji_vendor_version.json`, so nothing is typed twice.
- **First real dry run (read-only):** 9 of 10 libraries have a newer release (several are new major versions); no known security advisories affect any pinned version. These are not upgraded here.
- Tests: new `tests/test_library_updates.php` (116 checks, no network). `actionlint` and `shellcheck` clean. Not verified: a real scheduled run on GitHub (it only runs from `main`).

### Fixed - Predefined centre-logos now work without Imagick (2026-11-25, queue B10, #65)

- **The 26 predefined brand logos now come with committed PNG copies** (512 x 512, transparent) beside the SVGs in `public_html/assets/img/logos/`. Picking one as the QR centre icon now works for PNG, JPG, GIF and WebP codes on DreamHost with no Imagick; SVG codes still embed the SVG. The path fix and the "use the PNG copy" code had already landed (commit 495e765); only the PNG files were missing, so the logo was still silently left off.
- The PNGs were made with `php tools/render_logo_pngs.php` (rsvg-convert 2.63.4 on the build machine; the tool now uses rsvg-convert when the Imagick extension is not loaded). Re-run it with `--force` after editing an SVG.
- `/attributions` now says the logos are trademarks of their owners, used only to identify the service a QR code links to.
- Tests: new `tests/test_predefined_logo_png.php` (all 26 ids through the real `generateQRCode()` with a stubbed database lookup: PNG differs from the plain code, same size, corner unchanged, centre changed; SVG still embeds the logo). Suite 6004/6004. Not done: decoding the codes with a real scanner (none installed here).

### Fixed and added - Fresh-install dry run findings (2026-11-25, queue B9, #113)

- **New "Website address" setting on `/admin/settings/`** (`site_url`). Emailed links and the Microsoft/Google callback addresses are built from it; it was fixed at `https://cuercode.net` with no way to change it. The value lives in the database, so every copy of the site using the same database shares it; with the standard layout it must stay the live address, and a test site may have its own only with its own database. https only, website name only (no path, port, IP number, `localhost` or internal names), trailing slash removed, audited. Install guide step added before email is turned on.
- **`admin_access.php grant --activate` cancels the account's waiting verification and password-reset emails** in the same transaction (they would only arrive later, pointing at an already-verified account). The change-log row records counts only. Install guide updated; a no-SSH route still leaves the email to be ignored.
- **Verify page** says "This link has already been used or has been replaced by a newer one. Please use the newest email we sent you, or ask for a new link." (was "has already been used"). OpenAPI example updated.
- **Email runner help, install guide and DEV_NOTES:** exit 0 can still mean "delivery failed this time and will retry"; the runner's printed output has no addresses but the activity log in the database does keep recipient addresses.
- **API keys:** the create message warns when no scopes were chosen; the account page, developer guide, OpenAPI text and install troubleshooting say a key needs at least one scope (default not widened). Install guide explains that the first admin is reached through the command line.
- Tests: suite 6141/6141 across 44 files (PHP 8.5.12; the earlier "41 files" was a miscount, the real number was 44). Real databases (Docker, MySQL 8.0 and MariaDB 10.6): `admin_settings_real_mysql.php` 227 checks, `admin_access_real_mysql.php` 150 checks, `account_recovery_real_mysql.php` 171 checks, all passing on both.

### Security - A password change, erase or confirmation can no longer act on a password that changed meanwhile, and other final-review fixes (2026-11-25, #31, decision 0016)

- **A password change already under way can no longer overwrite a password reset that finished in between** (I-1). The old password is checked and the new one prepared first; then, in one quick locked step, the site makes sure the password is still the one that was checked and that this sign-in is still valid, and only then saves. Otherwise nothing changes: "Your sign-in has ended" (401) or "Your password was changed somewhere else while this was being saved" (new `409 PASSWORD_CHANGED_MEANWHILE`, in `openapi.json`). The change still signs you out everywhere else - now including a sign-in that is still being checked - keeps you signed in, and leaves API keys and linked Google/Microsoft sign-ins alone (decision 0016).
- The same protection for **deleting your account**, **confirming your email with a link** and **re-confirming your password in the admin area**. **"Sign out everywhere"** now also stops a sign-in that is still being checked elsewhere.
- **"Forgot password" and "Send me a new link" keep their limits when many requests arrive at once** (M-1): measured before, 20 at once gave 20 links; now one link per account, and exactly 10 per visitor address per hour. Every answer still takes at least 250 ms.
- **Visitor address through a forwarder and Cloudflare** (M-2): Cloudflare's own CF-Connecting-IP is used; the forwarded entry next to a Cloudflare address is never trusted on its own (a Cloudflare Worker on another account could write it).
- **Settings editor:** limits that have never been saved show their default and are not marked "(required)" (M-3); an odd number stored by hand no longer stops the whole section saving, and the message names the allowed range (M-4); the test buttons record each press before counting it, and the "about to run" row is now `setting.test_graph.started` / `setting.test_email.started` (N-1, N-2); discovery addresses also refuse internal-only names such as `*.local`, `*.internal` and `*.nip.io` - tidiness only: the real protection is that sign-in provider calls check certificates, never follow redirects and speak https only, which is now stated in the code (N-3).
- Tests: suite 5669/5669 across 41 files (PHP 8.5.12). Real databases (Docker): `account_recovery_real_mysql.php` 170/170 on MySQL 8.0.36, MySQL 8.4.13 and MariaDB 10.6.28 - including the reviewer's race with the real functions in two processes and bursts of 20 processes; every other integration script passes on all three. The new race scenarios fail on the previous code. Not tested: a real browser, DreamHost.

### Added - Fresh install runbook, SFTP_KNOWN_HOSTS notes, HTTPS switch-on steps (2026-11-25, queue B5, B6, B8, #113, #155)

- **New `docs/INSTALL.md`:** one ordered, plain-English runbook from an empty DreamHost account to a working sign-up (what you need, GitHub deploy secrets and branch-to-domain table, database and `auth_creds.php`, running and locking the installer, database upgrades and why straight after deploy, first Global Admin with the new-password prompt and the phpMyAdmin last resort, admin sign-in, Visitor address check, Microsoft 365 email settings, the DreamHost cron job, HTTPS switch-on and rollback, a sign-up test, a lock-down checklist, a troubleshooting table of real messages, and what is not ready). Checked against the code; **not yet run on a live DreamHost server**.
- **README:** the install section is now short and points to `docs/INSTALL.md`.
- **DEV_NOTES (CI/CD):** how to make and store `SFTP_KNOWN_HOSTS`; the question whether the full test suite should gate the deploy (recommendation: yes) written down and opened as #155 (the workflow is unchanged); the HTTPS redirect and HSTS switch-on, rollback and caution; two stale deploy notes corrected (libraries are uploaded; host-key checking is on).

### Fixed and added - Second independent review of the settings editor (2026-11-25, #31)

- **A settings form opened earlier can no longer undo a newer change** (plan §7.5). Each section form carries a fingerprint of what it showed; the save locks the section's rows, recomputes it and, if anything changed since (another tab, another admin, a replaced secret), refuses with "Someone changed these settings while you were editing. Nothing was saved. Reload the page and try again." Typed values are kept; secret boxes stay empty; pressing Save again is refused until the page is reloaded.
- **Test actions:** each writes its change-log row BEFORE acting (no record, no email sent), then a second row with the result; "Check Microsoft connection" is limited to 10 per 10 minutes and the test email's 5 per 10 minutes is now also counted from the admin's own change-log rows (signing in again no longer resets it). Messages point at the activity log, where the detail really is.
- **Discovery addresses** refuse IP numbers (plain or in brackets), ports other than 443, user names/passwords and non-ASCII host names.
- Each section has its own Save button words ("Save PayPal settings", "Save prices, VAT and refunds", ...). Drop-downs keep a saved value that is not in the list (shown as "Current value (not in list): ..."); empty required choices lead with "Choose...". Required boxes say "(required)"; the unsaved-changes warning is on for every settings form; "Remove this secret" asks "Remove this stored secret?" (works without JavaScript).
- Whole numbers are written one way only (`01`, `030`, `000030` are refused); sender addresses with an IP number in brackets are refused; hidden/invisible characters and invalid text are refused in every box.
- **New:** the "send me a new verification link" and "Forgot password" limits (gap, per-account daily cap, per-address hourly cap) can be changed on `/admin/settings/` (Admin security). Their allowed range comes from the same place the code enforces it (`authLinkRequestLimitBounds()`).
- `trusted_proxy_ips` already refused ranges wider than /8 or /32 through the shared range reader (decision 0015); tests now pin `0.0.0.0/0`, `::/0`, `0.0.0.0/1`, `10.0.0.0/7`, `2000::/16` (refused) and `10.0.0.0/8`, `2606:4700::/32` (accepted).
- More secret-carrying parameters are hidden from stack traces (`#[\SensitiveParameter]`). A secret is saved from a locked row, so "set" versus "replaced" cannot be decided from stale data.
- Plan §5 note: later migrations are numbered from 0004 (0003 is `0003_sessions_valid_from`). README and DEV_NOTES wording fixed (install step 7 is above; sign-in switches are now flipped on `/admin/settings/`).
- Tests: `tests/test_admin_settings.php` 1,074 checks; `tests/integration/admin_settings_real_mysql.php` 213/213 on MySQL 8.0.36, MySQL 8.4.11 and MariaDB 10.6.28 (includes two overlapping saves, one a real second process waiting on the row lock); suite 5545/5545.

### Security - A password reset now also stops sign-ins already under way, and other review fixes (2026-11-25, independent review of decisions 0013/0014, #31, decision 0015)

- **A sign-in already under way when a password is reset no longer survives it** (finding 1). Accounts get a "sessions valid from" mark (database upgrade `0003_sessions_valid_from`); a reset or an admin grant moves it, and a session counts only if it was made with the account's current mark. This also covers Google/Microsoft sign-in. **After deploying, apply the waiting database upgrade** (`/admin/upgrades/` or `migrate.php --apply`); until then sign-in works as before.
- **A Google/Microsoft "link" started before a reset can no longer be finished after it** (finding 2): the same account must still be signed in and its mark must not have moved. Making an API key re-checks the session at the moment the key is written.
- **"Forgot password" now has limits and an even answer time** (finding 3): one link per account per minute, five a day, ten requests per visitor address per hour, the same answer for every address, at least 250 ms every time (page and API).
- **Visitor address behind Cloudflare** (finding 4): the walk stops at the Cloudflare hop and nothing further left is read. *(Corrected by the final review, M-2: the entry next to the hop is only Cloudflare's own word for traffic through the site's own Cloudflare zone; a Worker on another account could write it. Since then Cloudflare's CF-Connecting-IP is used instead - see the entry above.)*
- **Two resets of the same account at the same moment no longer fail with a database deadlock** (finding 5): one wins, the other is told its link was already used.
- The reset's log row is written after the reset is saved (finding 6); wrong passwords sent at the same moment now all count toward the lock-out (finding 7).
- **"Trusted forwarding servers" refuses very wide ranges** (decision 0015, finding 8): wider than /8 (IPv4) or /32 (IPv6), or written like "/024", with a plain reason; the Cloudflare list refuses a "/0" too.
- **Installer** (finding 9): refuses to start unless it can write its "already installed" lock; the lock file is now in `.gitignore`; one lock covers every copy of the site.
- The `/admin/` header comment now says correctly which error pages get the admin headers (finding 10, measured on Apache 2.4.71). A verification link for an account that is already active now says nothing changed instead of "verified".
- Tests: new `tests/test_sessions_valid_from.php` (61); suite 5124/5124 across 41 files. `tests/integration/account_recovery_real_mysql.php` 122/122 on MySQL 8.0.36 and MariaDB 10.6.28, including two real processes racing a reset, five rounds of two simultaneous resets and eight simultaneous wrong passwords. Not tested: a real browser, DreamHost, MySQL 8.4 for the new scenarios.

### Added - Admin settings editor: enter the email secrets safely (2026-11-25, task 7n Phase 1C, #31, #29)

- **`/admin/settings/`** (Global Admins only): eight sections, one form each - Email (Microsoft 365), Email records, Sign in with Microsoft or Google, Bot protection, PayPal, Prices/VAT/refunds, Free trials, Admin security. Built from one list of allowed settings, so a hand-made request cannot reach anything else.
- **Secrets are never shown.** A secret box is always empty (empty = keep what is saved; a "Remove" tick clears it). The page only says "Set - last changed ..." or "Not set". Typed secrets are stored encrypted with a fresh salt on every save; error messages and logs never repeat them.
- **Every save is one transaction with its change-log row** (`setting.update`, `setting.secret_set`, `setting.secret_replace`, `setting.secret_clear`); a failure keeps nothing. While database upgrades are waiting, nothing can be saved.
- **Locked:** the three charging switches and `dynamic_qr_enabled` show "Off (locked)"; they, every cache row and every not-editable row cannot be changed even by a hand-made request.
- **"Check Microsoft connection"** and **"Send me a test email"** (own address only, 5 per 10 minutes); both audited and neither ever shows a token or Microsoft's error text.
- Changing a Graph detail clears the saved Microsoft token; changing a discovery address clears that provider's saved discovery and key data.
- **VAT wording on `/pricing`** now follows the VAT setting ("Prices include VAT" / "Prices exclude VAT" / nothing).
- "Trusted forwarding servers" (`trusted_proxy_ips`, decision 0014) can be set on the screen (Admin security section).
- Secret values are now hidden from PHP stack traces (`#[\SensitiveParameter]` on `setConfig()`, `encryptValue()`, the sign-up, sign-in, change-password and erase-account password parameters and the new save function).
- Tests: `tests/test_admin_settings.php` (642) and `tests/integration/admin_settings_real_mysql.php` (150 checks on MySQL 8.0.36, 8.4.13 and MariaDB 10.6.28, including the real page in a child process). Not tested: a real browser, and any real Microsoft call (stand-ins only).

### Security - Closing the "someone signed up first with my email" trick, and trusting visitor addresses correctly (2026-11-25, decisions 0013 and 0014, #31, #128)

- **Verification links now need the account's password (decision 0013, review finding I2).** Someone could sign up first with another person's email address; when the real owner clicked a verification link, the account became active with the stranger's password. Now the `/verify-email/` page asks for the password chosen at sign-up. A missing or wrong password, a bad link and a locked account get one message that points to "Forgot password". Wrong passwords count toward the normal sign-in lock-out, and the one that reaches the limit stops the link. Accounts that sign in with Google or Microsoft only (no password) still verify with one click. `POST /api/v1/auth/verify-email` takes a `password` field (OpenAPI updated).
- **"Forgot password" now also works for an account still waiting for its email address to be confirmed**, and using the link activates it.
- **A password reset now shuts every other door, in one go:** it signs the account out everywhere, switches off its API keys, removes linked Google/Microsoft sign-ins and passkeys, cancels other unused reset and verification links, and writes a log row with counts only. If anything fails part-way, nothing changes and the link still works. The reset page and the success message say this in plain words, including that API keys and Google/Microsoft links must be set up again.
- **One shared list of "doors":** the admin command `admin_access.php grant --activate` (decision 0010) and the password reset now use the same function, `accountRemoveOtherWaysIn()`.
- **Visitor addresses (decision 0014, review finding I3).** The site now uses the connecting address unless the connection comes from one of Cloudflare's published ranges (then Cloudflare's `CF-Connecting-IP` header, if it holds exactly one valid address) or from a forwarding server listed in the `trusted_proxy_ips` setting (which now accepts ranges such as `10.0.0.0/8` and IPv6, and reads `X-Forwarded-For` from the right). A visitor can no longer pick their own address by sending these headers. Sign-in, forgot password, sign-up and "send me a new link" now all use this (they used to fall back to the raw connecting address). Cloudflare's ranges are committed with their date and source (`_includes/data/cloudflare_ip_ranges.php`, refresh with `php tools/refresh_cloudflare_ranges.php`).
- **New "Visitor address check"** on the admin overview, and `php _includes/cli/visitor_address.php`, show which address the site uses and why, so the owner can check the live host.
- Tests: `tests/test_client_ip.php` (160), `tests/test_account_recovery.php` (67), and the real-database script `tests/integration/account_recovery_real_mysql.php` (58 checks, MySQL 8.0.36 / 8.4.11, MariaDB 10.6.28).

### Fixed - Independent review findings I1 and M1-M8, plus small nits (2026-11-25)

- **I1 (important):** `admin_access.php grant` on an account that is not yet active with a checked email address is now REFUSED unless `--activate` is given, so the new password of decision 0010 always happens. As a second lock, the emailed verification link (`verifyEmailToken()`) refuses to activate any account that already holds the Global Admin role.
- **M1:** the admin pages sent four security headers twice on real Apache (the site's plain `Header set` and the admin `Header always set`). `admin/.htaccess` now removes the site value first and switches `mod_expires` off there. Checked on a real Apache 2.4.71 in Docker: one of each header on a 200 and a 404 inside `/admin/`, and pages outside `/admin/` unchanged.
- **M2:** the "first seen" admin check now locks the admin's own `tblUsers` row (short transaction) instead of a server-wide named lock that other customers on a shared MySQL server could block.
- **M3:** asking for a new verification link when over the limit writes at most one `verification_link_resend_limited` row per account per hour, and every answer takes at least 250 ms, so timing does not reveal whether an address is waiting.
- **M4:** a new verification link cancels only EARLIER links (`<`, not `<>`), so two requests at the same moment cannot cancel each other's new link.
- **M5:** corrected a code comment that said nothing in a log holds the address (the shared `email_queued` row does).
- **M6:** the phpMyAdmin last-resort steps now include finding and removing API keys, linked sign-ins, passkeys and sessions a stranger could have added.
- **M7:** the installer's POST handler re-checks PHP version, extensions and writable folders and refuses with the same plain messages as the page.
- **M8:** the installer lock now lives in `_auth_keys/.installed.lock` (outside `install/`); the old `install/.installed.lock` still counts. README no longer advises deleting `install/`.
- **Nits:** the role number is no longer written bare in `fn_api_account.php`; the password prompt discards pasted-ahead input and prints the `stty sane` hint when the terminal cannot be restored; the installer reads `5.5.5-10.6.12` as MariaDB and refuses Aurora with a clear message; the library pin check reports symbolic links and ignores `.DS_Store`.

### Added - Fresh-install readiness and a way to ask for a new verification link (2026-11-25, #113, #128)

- The QR, PDF and barcode libraries are now committed in `_libraries/` with a pin check (decision 0011), so the normal deploy ships them. CI checks the pins instead of cloning.
- The installer now checks the `zip`, `bcmath` and `curl` PHP extensions, refuses a database older than MySQL 8.0.13 or MariaDB 10.6 (decision 0012), and checks that `_uploads` and `_backups` are writable.
- A credentials template (`auth_creds.example.php.dist`) and a rewritten README install section (SFTP deploy, branch to folder table, how to open and close `install/`).
- New page `/resend-verification/` (#128): same answer for every address, limits per account and per IP, earlier unused links stop working.

### Security - Making the first Global Admin from a waiting account sets a new password (2026-11-25, decision 0010, #31)

- **The problem (Phase 1B review finding 1):** a stranger could sign up with the owner's email
  address first. The sign-up page gives the same reply either way, so nobody would notice. Then
  `admin_access.php grant <email> --activate` would have made the stranger's account the admin,
  and the stranger's password would have opened it.
- **Now**, when `--activate` vouches for an email address nobody has proved (a `pending` account),
  the command:
  - shows the account's email, display name and registration time, with *"if you did not
    register this account at that time, stop"*;
  - asks for a NEW password, typed twice and hidden;
  - in the **same transaction** as the role change and its `admin.grant` change-log row, stores
    that password, ends every signed-in session, switches off API keys, cancels unused
    password-reset links, and removes linked Microsoft/Google sign-ins and passkeys.
- The change-log row says `password_reset: true` and how many of each were removed. It never
  holds the password or its hash.
- The password is only ever read from a real terminal with its echo switched off. From a pipe,
  a file or a scheduled job the command refuses before asking anything. There is no password
  option. An unknown option is now repeated back without anything after `=`.
- An account that is already active with a checked email address is unchanged (no reset).
- `hashPassword()` and `validatePasswordPolicy()` now hide the password from stack traces.
- DEV_NOTES.md: the phpMyAdmin route is now marked as a **last resort**, because it cannot set a
  safe password. It now says to check the account first and to change the password straight
  after.
- Tests: `tests/test_admin_access.php` grows to 535 checks (whole suite 3941).
  `tests/integration/admin_access_real_mysql.php` has 134 checks and passes on MySQL 8.0.36,
  MySQL 8.4.11 and MariaDB 11.4.13. It drives the real command in a pretend terminal, proves
  the typed passwords never appear on screen, and forces database failures part-way through
  to prove nothing changes.

### Fixed - Phase 1B independent review findings (2026-11-24, #31, #153)

- **Sign-in page open redirect (#153, older than 1B):** `/login/?next=` now refuses tabs, line
  breaks, NUL and other control characters and any backslash, so `/%09/evil.example` can no longer
  send a signed-in person to another website. New `tests/test_login_next_url.php` (21 checks).
- **Admin area:** the security headers are now sent only to Global Admins (a signed-in non-admin
  gets exactly the same response as any missing page); `admin_denied` is logged at most once per
  browser session; `admin.first_seen` compares with the most recent grant/revoke row and uses a
  database lock so two pages cannot write it twice; `/admin/upgrades/` shows a clear warning if
  the change-log entry for an upgrade could not be saved; the admin `.htaccess` uses
  `Header always set`; the command line shows its warnings before asking for the email to be
  retyped.
- **Account erase:** the erase statement itself now refuses a Global Admin (check and erase are one
  step), with the same `GLOBAL_ADMIN_CANNOT_ERASE` answer.
- `verifyPassword()` hides the password from stack traces (`#[\SensitiveParameter]`).
- **Docs:** SECURITY.md and DEV_NOTES.md no longer overstate the re-confirmation unlock (a cookie
  stolen while editing is unlocked works for up to 15 minutes idle, 60 at most); pending and
  suspended accounts are sent to sign-in, not a 404. New decision record 0009 (lead's decision,
  owner may overrule). Follow-up #154: admin pages still allow inline scripts.

### Added - Admin area: Global Admin access, password re-confirmation, change log (2026-11-24, task 7n Phase 1B, #31)

- **New private admin area at `/admin/`**, for Global Admins only (`tblUsers.roleID = 1`, account
  active, email checked - read fresh from the database on every request). Three pages: an
  **overview** (who you are, whether editing is unlocked, waiting database upgrades, email set-up
  and queue, sign-in providers, the three charging switches shown "Off (locked)", number of
  admins - secrets only ever shown as "Set" / "Not set"), **Confirm password** and **Database
  upgrades** (applies waiting upgrades without the command line).
- Not signed in → sent to sign in. Signed in but not a Global Admin → the ordinary "page not
  found" page, plus an `admin_denied` activity-log row.
- **Every change needs the password again** within 15 minutes of activity and at most every 60
  (two settings). The unlock belongs to that sign-in only; 5 wrong passwords sign you out; wrong
  passwords count toward the normal account lock-out.
- **Change log** `tblAdminAuditLog` (from migration 0002) is now written: `reauth.*`,
  `admin.grant` / `admin.revoke` / `admin.first_seen`, `schema.migrate`. Secret values are never
  written.
- **First Global Admin** is made on the server: new command-line tool
  `_includes/cli/admin_access.php` (`grant <email> [--activate]`, `list`, `revoke <email>`;
  refuses the last admin). phpMyAdmin fallback in DEV_NOTES.md.
- `/admin/` pages send `Cache-Control: no-store`, `X-Frame-Options: DENY`, `X-Robots-Tag:
  noindex, nofollow` and a content policy with `frame-ancestors 'none'` (new
  `public_html/admin/.htaccess`, and from PHP too). No admin API; no inline scripts (new
  `assets/js/cuercode-admin.js`, comfort only - everything works with JavaScript off).
- An **"Admin"** item in the account menu, for Global Admins only (`currentUser()` now also
  returns `roleID`).
- **API change:** `POST /api/v1/account/erase` (and "Delete my account") now refuses a Global
  Admin with **409 `GLOBAL_ADMIN_CANNOT_ERASE`**, nothing changed. `openapi.json` updated (94
  catalogued error codes).
- Tests: new `tests/test_admin_access.php` (423 assertions, including four static guards: the
  admin gate comes first on every admin page, `roleID` is only written by the admin code, no
  `/admin` API route, no inline scripts) and `tests/integration/admin_access_real_mysql.php`
  (79 checks; passed on MySQL 8.0.36, 8.4.13 and MariaDB 11.4.13). Whole suite 3739/3739 on
  PHP 8.5.12.

### Added - Database upgrades: numbered migrations, `install.sql` safe to run twice (2026-11-23, task 7n Phase 1A, #113 item 5, #70)

- `install.sql` and `seed_data.sql` are now a frozen starting point. Every later database change
  is a numbered file in `_includes/sql/migrations/`, applied in order and recorded in the new
  `tblSchemaMigrations` table; each step checks whether it is already done, so it is safe to
  run twice and never overwrites values you have changed.
- Ways to run them: the web installer (fresh installs), `php _includes/cli/migrate.php
  --status | --dry-run | --apply`, and (since Phase 1B) `/admin/upgrades/`.
- Migration 0001 moves the #70 price snapshot columns out of `install.sql` (so `install.sql`
  can run twice); 0002 adds `tblAdminAuditLog` and the admin, PayPal, hCaptcha, VAT, refund and
  trial settings. The installer no longer re-runs `seed_data.sql` on a database that already has
  its starting rows. Runbook: DEV_NOTES.md "Changing the database from now on".

### Changed - PHP 8.6 `clamp()` adopted through a safe helper (2026-11-18, #151)

- New `_functions/fn_compat.php` with `cuercodeClampInt($value, $min, $max)`: uses
  PHP 8.6's built-in `clamp()` where it exists, and the old `max(min())` on 8.4/8.5.
  Whole numbers only; if the limits are the wrong way round it returns the lower
  limit on every version (the built-in would throw). Results are identical on all versions.
- The 35 whole-number `max(min())` sites now call it (activity log, API generate,
  auth, barcode, email queue, QR frames, QR logo, QR options). The one decimal site
  in `fn_email.php` stays as it was: on 8.6, `clamp()` returns NaN where the old code
  returned 600.0.
- Not adopted (reasons in decision 0006): in-memory ZIP open/close, new `Uri` classes,
  sodium additions, `Time\Duration`, new syntax.
- Scanner: new rules for calls to 8.6-only functions and methods, and for declaring a
  global `clamp()`; both need a guard and a `php86-scan-ok` mark.
- Tests: new `tests/test_php86_adoption.php` plus scanner cases (2871 to 2924 assertions
  on 8.5.12; 2925 on 8.6.0RC4 in Docker, one extra 8.6-only check).
- Open owner questions, no code changed: wording of the bad-JSON error text on 8.6, and
  8.6 trimming form-feed characters (243 `trim` calls).

### Added - PHP 8.6 readiness guard rails (2026-11-18, #151)

CueRCode's own code needs no changes for PHP 8.6. What was missing was a way to
find out if that stops being true. Now:

- **Supported PHP versions are 8.4, 8.5 and 8.6** (decision 0002). Lint and the
  test suite run on all three on pull requests into `main`, `release-candidate`,
  `beta` and `alpha`. 8.6 is allowed to fail for now (a provisional planner choice
  in decision 0002, not an owner instruction); 8.6 general availability is due
  2026-11-19.
- **A gate before deploy:** `deploy.yml` now runs the PHP checks on all three
  versions first, and does not upload anything if 8.4, 8.5 or the scan fail.
  Before this it had no checks at all.
- **Deprecations now fail the build.** Before, a deprecation was printed and the
  run still ended green; `php -l` also hid compile-time ones. New shared script
  `tools/ci/php-lint.sh` (it also fails if it finds no PHP files), and the test
  runner records any deprecation as a failure, including one raised inside a child
  PHP process that a test starts (previously thrown away).
- **Session settings set in PHP:** strict session mode and cookies-only sessions are
  now set with `ini_set()` in `_includes/bootstrap.php`, because the `.htaccess`
  `php_value` lines are skipped under FastCGI.
- CI jobs got a 20-minute timeout.
- **New scanner** `tools/php86-compat-scan.php` (with `tests/test_php86_compat_scan.php`)
  checks every PHP file for things 8.6 deprecates or changes. Result today: zero.
- **Guard test** `tests/test_php_runtime_guards.php` fails if the explicit session
  settings (strict mode, HttpOnly, SameSite Lax) are removed from the source, since
  8.4 and 8.5 do not default to them. It checks the code text, not a live server.
  Also proves the deprecation catcher works, including in child processes.
- **8.6-only features:** adopted only where safe (decision 0004, which superseded 0003;
  what was adopted and skipped is in decision 0006). Version-guard rules are in `DEV_NOTES.md`.
- Tests: 2765 to 2871 assertions (106 new).

### Fixed - Secret scan no longer fails at random (2026-10-19, #145)

- **CI's secret scan (gitleaks)** used to ask GitHub for "the latest gitleaks
  release" without logging in. GitHub limits those anonymous requests, so the
  step sometimes crashed with a `403` before scanning anything (seen on
  `alpha` after Dependabot PR #140 merged). It now uses a fixed version
  (8.30.1, the same one CI was already getting) and checks the download
  against gitleaks' published SHA-256 fingerprint. `ci.yml` explains how to
  upgrade it.

### Fixed - "Does it look AI-made?" polish sweep of the public site (2026-10-05, #137)

A code sweep (109 findings) plus a real-browser pass at seven screen widths.
The biggest problems, now fixed:

- **The site's styling was blocked.** The security fingerprint (SRI hash) for
  Bootstrap's stylesheet in the shared header and on the landing page was
  wrong - the first half right, the rest invented - so browsers refused the
  file and pages showed unstyled. Replaced with Bootstrap's official v5.3.3
  value (checked against two sources). Bootstrap, FontAwesome and jQuery
  fallback copies are now committed under `assets/vendor/`, with a fallback
  check added for FontAwesome too (#119).
- **The QR-type grid was cut off on every screen size** (the last column hid
  behind the card edge). Every CSS grid now uses `minmax(0, 1fr)`; long labels
  wrap instead of ending in "...".
- **No real logo.** The navbar and landing page showed a "▣" text character;
  both now show the CueRCode logo mark.
- **Share previews and search:** `og:url` was always the homepage; canonical
  links copied the query string (including one-time reset/verify tokens).
  Both now use the clean page address. Added `og:site_name`, image size/alt,
  `og:locale`, `twitter:image`; private and error pages are `noindex`; a real
  `sitemap.xml`; `robots.txt` no longer hides `/api/docs/`.
- **Invisible badges:** "Coming soon" on /pricing and the API-key scope badges
  used a class Bootstrap doesn't have, so the text was white on white.
- **Contrast (WCAG 2.1 AA):** dark-mode buttons (2.9:1) and navbar links
  (about 2.7:1) failed; both now pass. Brand teal buttons on every page, not
  just the generator; the navbar follows the colourblind palettes.
- **Internal notes on public pages:** the developer portal, API reference and
  `openapi.json` descriptions no longer mention epics, tickets, approval gates
  or internal file names; "Partner Guide" is now "Planned integrations".
- **Error and empty states:** new 403 page; friendlier 404 (logo, useful
  links, "Go back" only when there's somewhere to go); the 500 page no longer
  claims "our team has been notified"; crash and database-down pages are a
  small styled page instead of "contact the administrator"; empty states have
  a next step; generator errors now show the server's actual reason.
- **Privacy:** the offline helper (service worker) no longer stores account,
  sign-in or one-time-link pages.
- **Small tells:** a duplicate "Dismiss" button on the cookie notice; stock
  copy ("for any purpose", "unlock premium features"); US spelling; a fixed
  "© 2026" (now 2025-current year); "Last updated" that was always today's
  date; icons on every page heading; ALL-CAPS emphasis; 294 developer comments
  that were sent to every visitor (now PHP comments, so they stay in the
  source but never reach the browser - proven by comparing every page before
  and after).

New: `tools/check_site_polish.php`, a source-only check (no database or
server) that runs in CI on every push (job `site-polish`). It also compares
every CDN integrity hash with the committed copy, so a wrong hash can't slip
through again. It reports the nine unfilled `[TEMPLATE: ...]` legal
placeholders in `terms.php`/`privacy.php` as warnings - those need the owner's
wording. Standing rule added to `.claude/CLAUDE.md` and the device-wide rules.

Tests: 2765/2765 (PHP 8.3 locally); `php -l` clean; actionlint clean.

### Added - AI instruction audit report (2026-10-05, #136)

`.claude/INSTRUCTION_AUDIT_2026-10-05.md` reviews every AI instruction file
against Anthropic's current published guidance (report only - nothing in the
rules changed until the owner decides).

### Fixed - Deploy refuses to run without a safe upload folder (2026-10-05, #138) - CI/DEPLOY

`deploy.yml` uploaded the site to `SFTP_REMOTE_BASE` without checking that
secret exists, and it doesn't exist yet. With deploys switched on, the whole
site would have gone into whatever folder the login starts in. Both upload
steps (key and password) now stop with a plain-English message unless
`SFTP_REMOTE_BASE` is set, is a full path (starts with `/`), and isn't just
`/`. This is the same fail-closed approach as the host-key check from #127.
The #127 message now also says that `SFTP_KNOWN_HOSTS` can be an organisation
or repository secret. Checked locally:
- actionlint + shellcheck: 25 info/style notes before and after the change
  (none new, none in the changed steps; tracked in #118).
- The guard tested under `bash -e` (as GitHub runs it) in 5 cases, all passing:
  empty, relative path and `/` stop; real folders go.

Deploys are still switched off; no deploy has run. Codex review is owed.

### Fixed - Pricing page no longer advertises features that aren't built yet (2026-09-25, #125)

`/pricing` used to list every key in every plan's settings. So features that
don't exist yet (for example "Dynamic qr" and "Dual function qr") showed as
**Included**, with half-finished labels. As the owner decided, the page now:

- shows only features and allowances on one hand-written list
  (`pricingAllowedDisplayKeys()` in `_functions/fn_pricing.php`). Each has a
  proper name and a status: available, or **coming soon**. A new setting added
  to a plan stays hidden until someone deliberately adds it to that list;
- shows a **"Coming soon"** badge (visible text, plus words for screen
  readers) instead of "Included" for features that aren't built yet, and
  instead of the number for allowances that can't be used yet;
- classifies all 16 plan settings against the actual code, with evidence.
  Available: barcodes, single sign-on (once the owner sets it up), saved
  codes, bulk size, API keys, and the two API rate limits. Coming soon:
  dynamic QR, dual-function QR, expiry and scheduling, password-protected QR,
  organisations, webhooks, analytics export, dynamic-code allowance, and
  analytics history.

Tests: 53 new checks in `tests/test_pricing.php`, covering unknown settings
never shown, every row labelled, the right status, and the list's order.
Full suite 2765/2765, and `php -l` is clean. Built by the Sonnet implementer;
the lead re-checked the scope and re-ran the suite. Not checked in a real
browser. Codex review is owed. Follow-up: #131 (the SSO plan setting isn't
enforced anywhere).

### Changed - Owner decisions recorded; #121 fix applied to `main`; dynamic QR approved for alpha (2026-09-25, #121, #125, #122, #27/#71/#33) - PROCESS/CI

The owner answered 12 open decisions (asked as proper questions, with a
recommendation and the reason for each). Every answer is recorded in
`.claude/HANDOFF.md` §0, and the launch ones are ticked in `LAUNCH_DECISIONS.md`.

- **#121 on `main` (`e45b490`)** - the prepared fix to the automatic job that
  copies security fixes to the other branches is now on `main`, with the owner's
  permission. The job no longer reports "success" when a copy actually failed.
  Checked again before pushing: the file parses, and actionlint and shellcheck
  report no problems. The saved patch file was removed from `.claude/plans/`.
  GitHub Actions still isn't starting jobs (billing), so the runs this push
  triggered haven't really run yet.
- **Dynamic QR + dual-function QR** (gate G-007, decisions O-1 to O-11) -
  approved for the **alpha test group**; the public switch-on waits for the
  anti-abuse must-haves. They must reuse **Go2My.Link's short-link system** on the
  **QRmy.Link** address. Destination links are checked with **Google Web Risk**,
  with **Safe Browsing** as the fallback and room for other providers (for
  example Microsoft's). Queued as the next big task.
- **Email records (#122)** - 30 days for sent/skipped and 90 for given-up
  confirmed as the defaults, and a Global Admin must be able to change them
  (requirement added to the admin dashboard, #31). Given-up emails keep their
  one-time link for 24 hours, so they can be re-sent by hand.
- **Rules** (`.claude/CLAUDE.md`, both memories, `AGENTS.md`): decisions are
  now asked as proper questions; when Codex runs out of allowance, reviews go
  in small pieces, with an Opus stand-in if a piece stays stuck, and Codex
  re-checks it later.
- `beta` keeps waiting for normal promotion to bring its `ci.yml`. The watchdog
  script fix (`-L`) is approved for both copies (Mac and WebMS-Intra).

### Reviewed - Codex cross-system review of the 2026-09-23 to 25 work: 3 of 4 parts clean (2026-09-25, #103)

The project's rule is that another AI system reviews Claude's work. Codex
has a small allowance shared by every project on the owner's machine, and
three attempts ran out before writing anything. So the review was split
into four smaller parts, each naming exactly what to read.

| Part | Covers | Result |
| --- | --- | --- |
| 1a | Email queue sending, locking and duplicate protection (#112) | **No findings** |
| 1b | Email clean-up, expired links and address masking (#122, #123, #126) | **No confirmed defects** (it didn't confirm running the "every error-log fallback masked" check) |
| 2 | Deploy staging and SFTP upload (#124, #127), the CI test check, the prepared propagation patch (#121) | **No actionable defects** |
| 3 | Docs, developer portal, API spec, #117, #111 | **Not yet**: ran out of allowance. It will be retried at the next reset. |

All four parts had already been through fresh-Opus stand-in reviews (a
four-round loop ending clean) and independent verifications of #112 and
#122/#123/#126. Codex's reviews were static readings of the code; it ran
nothing.

### Fixed - Email privacy: one-time links are removed after sending, old email records are deleted, expired links are not sent, and addresses stay out of the error log (2026-09-25, #122, #123, #126)

A queued sign-up or password-reset email carries a one-time link. The queue
table kept that usable link, and every email address, for ever - even though
the token tables themselves only ever store a scrambled (hashed) copy.

- **Links are removed once an email is sent.** The same database update that
  marks an email "sent" now also removes its stored details, so a sent email
  never keeps its link. Emails deliberately not sent ("skipped") lose them the
  same way. An email that was **given up** keeps its link for 24 hours after it
  was queued, so the owner can still re-send it after an outage (there is no
  "send me a new link" button yet, so without this a person caught by an
  outage would be locked out); after that it is removed.
- **Old email records are deleted.** Sent and skipped records go after
  **30 days**, given-up ones after **90 days** - two new settings,
  `email_queue_retention_days` and `email_queue_failed_retention_days`. Only
  whole numbers from 1 to 3650 count; anything else (including a typo, which
  the settings reader turns into 0) uses the default, never "delete
  everything". Emails still waiting or being sent are never deleted.
- **A cleared email can never go out with an empty link.** If a cleared email
  is put back in the queue by hand, or its link is missing, it is marked
  "skipped" with a plain-English reason instead of being sent broken.
- **Expired links are not sent (#123).** An email whose link has expired, or
  has under 2 minutes left, is marked "skipped" instead. The age is measured
  on the database's own clock, against the real link lifetimes in
  `fn_auth.php` (24 hours for verification, 60 minutes for password reset).
- **When the clean-up runs:** inside every queue run, only while that run
  holds the queue lock, and before anything is sent. It also runs while email
  sending is switched off. A failure is reported (exit code 3) but never
  stops sending. `--check` now shows the clean-up policy, the expired-link
  check and how many emails were skipped.
- **No email addresses in PHP's error log (#126).** All four error-log
  fallbacks (the activity logger's two, `logEmailAttempt()`'s and
  `logError()`'s) now go through one new helper,
  `_functions/fn_log_mask.php`, which replaces every address with
  `[address]`. On the command line that log is the cron email.
- **Tests:** 2712/2712 assertions across 25 test files (195 new in
  `tests/test_email_queue_runner.php`, 51 in the new `tests/test_log_mask.php`;
  every earlier assertion passes unedited). The real-database check passed
  every scenario, including the new ones (9-14 and 10b), on MySQL 8.4 and
  8.0 and MariaDB 10.11 and 10.6.
- **Independent verification** (a fresh Opus agent standing in for Codex):
  no way found to lose an email that still needs sending, or to send one
  with a missing or expired link. It re-ran every check and made 13
  deliberate breaks of its own, all caught. Its three low findings are fixed:
  - Addresses with non-English letters (`jösé@…`, `…@münchen.de`) were
    missed by the first, plain-ASCII masking pattern. The pattern now also
    accepts bytes 0x80-0xFF, still without the `/u` flag, so a broken
    character can't blank a log line. 5 new tests.
  - A "could not record the result" line wrongly suggested a *skipped* email
    might be re-sent. It now explains both cases.
  - A leftover "(number to be added)" in SECURITY.md.
  - Wording nits in DEV_NOTES and a docblock were also fixed.
- **Existing installs:** no database change is needed - the defaults apply
  without the two new setting rows. `DEV_NOTES.md` ("Email queue clean-up and
  privacy") has the SQL to add them so the periods can be changed. The live
  table's `paramsJSON` column comment keeps its old (wrong) wording until the
  upgrade mechanism exists (#113); no code reads it.
- **Owner decisions** were built with the recommended answers (30/90 days;
  given-up emails keep their link for 24 hours) and can be changed later.
- Review: independent Opus verification and Codex review pending.

### Fixed - A deploy using an SSH key uploaded nothing; the server's identity is now checked (2026-09-25, #127)

Deploy is switched off today (`SFTP_ENABLED` isn't `true`), so this hasn't
caused harm. It would have stopped the first real deploy.

- **Key login uploaded nothing.** The upload tool (lftp) was given
  `sftp://user@host`, with a user name but no password, so it tried to *ask*
  for one even though the SSH key would have worked. In CI there's nobody to
  ask, so it failed with "Password required". The address now ends the user
  name with a colon (`user:@host`), which tells lftp to use the key.
- **The server's identity is now checked** (security). Both upload steps used
  to accept any server (`StrictHostKeyChecking=no`, and `sftp:auto-confirm
  yes` on the password route), so an impostor server could have received the
  whole site and the password. They now check the server's key against a new
  repository secret, **`SFTP_KNOWN_HOSTS`**. **If that secret is missing, the
  deploy stops with a message saying exactly how to add it.** (Owner action
  before switching deploy on: run `ssh-keyscan -p <port> <host>` from a
  trusted machine, check the fingerprint with DreamHost, and save the output
  as that secret.)
- **A failed login now gives up in about a minute**, instead of lftp's
  default of up to 1,000 retries.
- **The SSH key file is removed whenever the step ends**, including on
  failure. Before, a failed upload left it behind.
- **Tested** against a real SFTP server in throwaway containers (lftp 4.9.2,
  as on GitHub's runner), running the steps the way GitHub does (`bash -e`):
  - key login uploads everything (including `.htaccess`);
  - a missing secret stops the step before any connection is made;
  - an impostor server is refused within about 12 seconds;
  - the key file is gone after both success and failure;
  - the password route works and also refuses an impostor;
  - the old step failed with "Password required" and 0 files.
  - actionlint: no new notes.
- Built by a Sonnet builder; the lead read the change. The Codex review is
  owed (it's in the queued review).

### Fixed - Emails now actually get sent: new scheduled email queue runner (2026-09-25, #112)

Until now the site only ever *queued* emails. Nothing sent them, so no
sign-up could be verified and no password-reset email ever arrived.

- **New runner:** `web/CueRCode.net/_includes/cron/process_email_queue.php`.
  A DreamHost cron job runs it every minute. It sends up to 20 waiting emails
  per run and stops claiming new ones after 45 seconds. It is command-line
  only: a web request (or `php-cgi`) is refused before anything loads.
- **No duplicates:** marking an email "being sent" now re-checks, in the same
  database statement, that it is still waiting, due now and has attempts left.
  Every later update only applies while the email is still "being sent". A
  database lock (one per database) lets only one run work at a time. Two runs
  at once can no longer send the same email twice, or re-send one early and
  lose its retry count.
- **Stuck emails are recovered:** an email left "being sent" for more than 10
  minutes (the run died part-way) is put back and counted as one attempt.
- **Set-up problems no longer use up retries:** when sending is blocked for
  every email (switched off, settings missing, Microsoft refusing our
  credentials), the email is put back unchanged and the run stops with exit
  code 4. Before, every queued email ended up permanently failed after about
  30 minutes of "not set up yet". Temporary Microsoft trouble (busy, timeouts)
  uses an attempt and stops the run early instead of hammering the service.
- **The "send at the end of a page visit" fallback now works:** setting
  `email_queue_autoprocess` to 1 used to do nothing, because nothing called
  it. It is now wired into `bootstrap.php` for web requests only, and is still
  off by default.
- **Stall alarm:** if another run holds the lock while emails have been
  waiting over 10 minutes, the runner exits with code 4 so cron emails the owner.
- **Clear output and exit codes:** one line of counts; the runner's own output
  never includes an email address, subject, link or setting value. (One
  exception it doesn't control: if the activity-log write fails mid-run, the
  shared logger's fallback puts the recipient and subject into PHP's error
  log, which cron emails. Tracked in #126.) `--quiet` prints nothing unless
  something needs attention; `--check` tests the set-up without sending
  anything. If PHP itself stops a run part-way (for example out of memory),
  the runner says so and exits with PHP's code 255.
- **Tests:** 281 new assertions in `tests/test_email_queue_runner.php`, which
  drives the whole flow with an in-memory stand-in for the queue table,
  including two runners interleaved mid-send (suite now 2466/2466 across 24
  files). A new optional real-database check,
  `tests/integration/email_queue_real_mysql.php`, passed on MySQL 8.0 and
  MariaDB 10.11 with two real runner processes (16 emails, none sent twice).
- **Owner action needed:** add the DreamHost cron job - see DEV_NOTES.md,
  "Email queue runner". Nothing is sent until it exists.
- Review: independent Opus verification and Codex review pending (Codex out of credit at build time)

### Fixed - The deploy would have shipped the site without its `.htaccess` files (2026-09-25, #124)

Nothing is deployed today (SFTP deploy is switched off), so this hasn't done
harm yet. It would have hit on the first real deploy.

- **`.htaccess` files were never uploaded.** The deploy copied each folder with
  `cp -r "$item"*`, and in bash `*` skips names that start with a dot. So 16
  of the repo's 18 `.htaccess` files were left out. They include the main
  site's rewrite rules and security headers, the rules that keep the alpha and
  beta sites private, and the deny-all protection on the private folders.
  - The copy now uses `cp -R "$item".`, which includes hidden files.
  - The `2>/dev/null || true` that hid copy errors is gone from all seven copy
    lines (the five folder copies and the two copies of top-level files), so a
    failed copy stops the deploy instead of shipping a half-empty site.
  - A new check after staging stops the deploy, with a plain explanation, if
    any `.htaccess` from a copied folder is missing.
  - Removing the error-hiding exposed two cases it used to hide, now handled.
    A site folder with no subfolders (for example the first QRmy.Link commit)
    used to make the copy fail on a pattern that doesn't exist. And there was
    no destination folder for its top-level files.
- **A correction to the first version of this entry.** It claimed "every
  production deploy would have failed" because of a `find … | head -50` line.
  **That was wrong.** GitHub runs steps that don't name a shell as
  `bash -e {0}`, *without* `pipefail`, so `head` closing early never failed
  the step. The #124 stand-in review showed this from this repo's own run
  logs. The mistake came from the lead testing locally with the stricter
  `bash -e -o pipefail`. The change to `sed -n '1,50p'` is kept as a
  harmless safeguard, in case `pipefail` is ever switched on. The same wrong
  claim is in commit 5e2005c's message, which is pushed and can't be edited;
  this entry is the correction.
- **Tested locally**, running the staging step exactly as GitHub does
  (`bash -e`) against a clean export of the repo:
  - main site: 15 `.htaccess` files staged and verified (the old step: 2),
    968 files;
  - alpha and beta: 13 each (the old step: 0);
  - a QRmy.Link folder holding only a README: passes, and the README is staged;
  - an unreadable file: the deploy stops;
  - a `.htaccess` deleted before the check: the deploy stops with a clear error;
  - actionlint: no new notes.
- **Also found by the review (older, now tracked):** **#127** (high). A deploy
  using an SSH key uploads nothing, because lftp waits for a password that
  never comes. The server's identity isn't checked, and a failed login retries
  for hours.
- Built by a Sonnet builder; the lead fixed the review's findings. Stand-in
  review: done (5 findings, all handled). Codex review still owed.

### Fixed - Review round 1 of the owed catch-up review: wrong docs, a test check that could pass with no tests, vendored files re-minified (2026-09-25, #103)

Codex, the usual reviewer, was out of credit, so a fresh Opus agent with no
part in building the work reviewed everything since 2026-09-23 as a stand-in.
It found 13 problems (4 medium, 9 low). The lead re-checked every one against
the code. Ten are fixed here (two of the groups below overlap, so the counts
add up to more than 13). Two need a direct commit to `main` and are
waiting for the owner's OK. Three older ones became issues: #119, #120, #121.
The Codex review is still owed.

- **Round 2 (same day):** a second fresh Opus agent reviewed these fixes and
  #117. It found 2 small problems and 4 wording slips, all now fixed:
  - Deleting the *whole* `tests/` folder could still skip the check. On a pull
    request, the check now asks the target branch: if it has the test suite,
    removing it fails. Tested locally in 6 cases.
  - The `dual_function_qr` wording, the counts above, and one over-broad
    sentence in `.github/SECURITY.md`.

- **Round 3 (same day):** a third fresh agent checked round 2's fixes. It
  found two more statements that weren't true:
  - `ci.yml` claimed branch protection stops direct pushes to the four
    branches. It doesn't: `alpha`, `beta` and `release-candidate` only block
    deleting the branch.
  - `PROJECT_STATUS.md` still had the old `dual_function_qr` wording.

  Both are corrected. The check now also fetches the target branch by its
  full name, because git would otherwise prefer a tag with the same name.
  And the `actions/checkout` pin comments said `v6` for what is really v7.0.1
  (7 places).

- **Older bugs found by round 2**, now tracked: **#124** (high: the deploy
  never uploads the `.htaccess` file at the top of each folder, including the
  security headers and the rules that keep the alpha and beta sites private)
  and **#125** (the `/pricing` page lists features that don't exist yet as
  "Included").
- **Round 4:** a fourth fresh agent checked round 3's fixes and found
  **nothing**. The stand-in review loop is finished. The Codex review of the
  whole set is still owed.
- **CI test check could pass with the tests deleted** (`.github/workflows/ci.yml`).
  If a pull request deleted or renamed `tests/run.php`, the "Test suite" check
  still showed green. It now skips only when the whole `tests/` folder is
  absent (an older branch that predates the suite). If `tests/` exists without
  its runner, the check fails with a plain explanation.
- **Deploy no longer re-minifies third-party files** (`.github/workflows/deploy.yml`).
  The minify step skips `assets/vendor/`, so the Swagger UI fallback copy
  goes live exactly as released (#111). (Bootstrap and jQuery aren't in the
  deploy at all: they're gitignored and uploaded by hand.)
- **API docs page works without JavaScript** (`/api/docs`): a short message
  and a link to the raw specification, instead of an empty box.
- **Developer portal, authentication page:** corrected four statements.
  - Public saved codes *can* be read by callers who don't own them.
  - `/qrcodes/{uuid}/destination` takes the redirect's own ID, not the saved
    code's.
  - Keys may have zero scopes; the page now says what such a key can still do.
    That includes the `/bulk-generate` exception: it works with no key, but a
    key sent with it needs the `bulk` scope.
  - Rotating a key does not free a slot under the key limit; only revoking does.
- **API spec intro** (`openapi.json`): `/account/*` refuses API keys with
  `ACCOUNT_MANAGEMENT_FORBIDDEN`, not `API_KEY_MANAGEMENT_FORBIDDEN`.
- **Docs:**
  - `.github/SECURITY.md` and DEV_NOTES wrongly said the full CI runs on `beta`
    and `main`. The file isn't on either branch yet, and it doesn't run on
    pushes to `work-in-progress`.
  - README, DEV_NOTES and LAUNCH_DECISIONS said the FontAwesome local copy is
    a working fallback. Nothing loads it yet (#119).
  - FEATURES said `dual_function_qr` is "seeded off"; it is on for Business
    (nothing is gated on it yet, but the public pricing grid shows it as
    included on Business, a separate bug: #125).
  - PROJECT_STATUS said `release-candidate` "now runs" its checks. They have
    never run, because GitHub Actions is blocked by billing.
- Verified: `php -l` clean, `openapi.json` valid, 2185/2185 tests, actionlint
  clean on `ci.yml` (`deploy.yml` 29 → 25 notes, rest tracked in #118).
  Built by two Sonnet builders. The lead re-checked their work and corrected
  one wrong statement one of them had added about `/bulk-generate`.

### Fixed - PHP 8.5 "deprecated" warnings that could corrupt image downloads (2026-09-25, #117)

Running the tests on PHP 8.5 (the version the project targets) showed PHP
printing a "deprecated" warning every time the code called `imagedestroy()`
or `curl_close()`. Both functions have done nothing at all since PHP 8.0,
because PHP now frees images and web connections by itself. The warnings
mattered because eight of the calls were in the image-making code (three files): on a server
set to show warnings, the warning text would be written into the middle of a
downloaded QR code or barcode and corrupt the file.

- **Removed** every call from `_functions/fn_qr_logo.php`, `fn_qr_frames.php`,
  `fn_barcode_generate.php`, `fn_email.php` and `fn_oauth.php`, and from the
  tests. Each spot has a short comment saying why, so nobody adds it back.
  The one place where the code carries on after the call (the barcode caption)
  now uses `unset()`, which still lets PHP free the image's memory early.
- **Developer portal samples** (`/developers/samples`, `/developers/recipes`):
  the copy-and-paste PHP examples no longer call `curl_close()`, and say why.
- Verified on PHP 8.5.10: 2185/2185 tests pass with **zero** deprecation
  warnings (there were 18 before). Built by the Sonnet builder and checked by
  the Opus lead. The Codex review is still owed because Codex was out of
  credit at the time.

### Changed - New standing rule: "watchdog" for anything that finishes later (2026-09-24, #116) - PROCESS/DOCS

No application code changed. At the owner's request, any step that finishes
later (CI runs, pull-request merges, deploys, Dependabot and
security-propagation runs, background agents or commands, long builds or
tests) now gets a "watchdog". It waits for the step to finish and checks the
result, including side effects, and no dependent step starts until it has.
Failed, cancelled, timed-out or never-started all count as a problem, because
silence is not success.

- **`.claude/CLAUDE.md`** - new "⏱️ Watchdog" standing rule (a standing task),
  with how to watch in Claude Code and the known trap where GitHub Actions
  jobs "fail" in about 2 seconds because GitHub never started them.
- **`.claude/DEVICE_WIDE_RULES.md`** - tool-agnostic copy for each AI tool's
  device-wide instructions.
- **`.claude/memory/feedback_watchdog.md`** (NEW) + index; **`.OpenAI/`**
  memory and context and root **`AGENTS.md`** updated so Codex follows the same
  rule; `.claude/HANDOFF.md` §0 and `DEV_NOTES.md` updated.

### Changed - Full issue audit + thorough documentation refresh (2026-09-23, #103) - DOCS/PROCESS

No application logic changed; documentation and the API spec's wording only.

- **Issue audit** - all 67 real GitHub issues checked against the actual
  code by four Opus agents working one after another (results in
  `.claude/ISSUE_AUDIT_2026-09-23.md`). One plain-English audit comment was
  posted on each of 50 issues. #67 (emoji picker) and #61 (workflow linting)
  were closed as finished. Gaps found on closed issues went into new issues
  rather than reopening old ones:
  - **#112** - **HIGH bug:** the email queue is never sent, so new sign-ups
    can never be verified.
  - **#113** - server setup/deploy gaps.
  - **#114** - account follow-ups, including sign-in activity logging and bot
    protection.
  - **#115** - smaller polish items.
- **Documentation refresh** (Opus plan, Sonnet writers, Opus fact-check;
  the fact-checks fixed several wrong statements):
  - README, DEV_NOTES, tests/README, the site README/CHANGELOG,
    `.github/SECURITY.md`, PROJECT.md and the two verification reports:
    current counts (2185 tests in 23 files, 30 API paths, 93 error codes,
    26 QR + 11 barcode types, 6 formats), honest setup steps (there's no
    credentials template in the repo), and deploy and testing notes.
  - PROJECT_STATUS, FEATURES, PROJECT_ROADMAP, LAUNCH_DECISIONS and SECURITY.md
    now match the audit.
  - `openapi.json` wording: API keys are self-service; the full list of
    protected routes; barcode types; notes on the missing XML stylesheet and
    the predefined-logo PNG files. No structural change, and the drift checks
    pass.
  - Developer portal: removed "API keys coming with accounts"; added a
    `POST /barcode` recipe and samples; brought the dynamic-QR and single
    sign-on status up to date.

### Fixed - API docs page blank on the live server + Swagger UI offline fallback (2026-09-23, #111)

- **The bug:** the interactive API documentation page (`/api/docs/`) loaded its
  Swagger UI library from the `unpkg.com` CDN. But the site's security header
  (Content-Security-Policy) only ever allowed scripts and styles to load from
  `cdn.jsdelivr.net` - `unpkg.com` was never on that allow-list. So on the real,
  live website, every visitor's browser silently blocked Swagger UI from
  loading, and the page always showed a "Documentation Unavailable" message,
  telling people to check their internet connection - even though their
  internet connection was fine; it was the site itself blocking the resource.
- **The fix:** Swagger UI (version 5.33.0) now loads from `cdn.jsdelivr.net`
  instead, which the security header does allow, with an integrity check
  (a security feature that makes the browser refuse the file if it's ever
  been tampered with) on every file. On top of that, a full local backup copy
  of the same version of Swagger UI is now shipped with the website itself
  (`public_html/assets/vendor/swagger-ui/`), so if the CDN can't be reached
  at all, the page still works using the local copy - no more dead end.
- The "Documentation Unavailable" message was also improved: instead of just
  telling people to check their connection, it now links straight to the raw
  machine-readable API specification file (`/api/v1/openapi.json`) as a
  backup way to see the API's shape.
- Added a Swagger UI credit to the `/attributions` page (Apache-2.0, SmartBear
  Software), matching the style of the site's other open-source credits.
- Added a README inside the new local Swagger UI folder explaining what it
  is, how to check it's still genuine, and how to upgrade it later.

### Fixed - CI: false backport alarms + release-candidate scanning gap (2026-09-23, #109/#110) - CI/INFRA

- **`security-propagate.yml`** (committed directly to `main`, `0c2a761`,
  owner-approved, #109) - if a branch already has the fix, the copy has
  nothing to add, and git reports that as a failure. That "empty" case is now
  skipped with a notice. Before, it wrongly opened a "Manual backport needed"
  issue (false alarms #93-#95). A real clash still opens the issue. Also quoted
  the optional `-m 1` flag safely (shellcheck SC2086).
- **`release-candidate` scanning** (committed directly to `release-candidate`,
  `f12b6f9`, owner-approved, #110) - `codeql.yml` and `semgrep.yml` now trigger
  on `release-candidate`; `ci.yml` and `.gitleaks.toml` were added so it gets the
  PHP syntax check, the test suite and the secret scan.
- **`ci.yml`** (here and on `release-candidate`, identical) - now tolerant of an
  older branch: it checks only folders that exist, and skips the test suite with
  a notice when `tests/run.php` isn't there yet. No change on branches that
  have the suite.

### Changed - Standing working rules refreshed + fresh-session handoff (2026-09-23, #108) - PROCESS/DOCS

No application code changed. Records the owner's revised working rules so any
new session (or another AI tool) can pick up exactly where the last one stopped.

- **`.claude/CLAUDE.md`** - new "Standing Rules" section: plain-English
  feedback, keep the handoff updated as you go, Opus (one-after-another) for
  deep planning and Sonnet/Haiku for building, dev-team plugins + cross-AI
  review (Claude builds → Codex reviews, and vice versa, until clean), steps
  after each task, standing documentation-update task, autonomy with questions
  up front, task-table progress updates, no stacked PRs, AI-tool fallback.
  Checklist step 7 changed from "commit, do not push" to **commit and push to
  `work-in-progress`**.
- **`.claude/HANDOFF.md`** - new §0 with the 2026-09-23 position, branch tips,
  task queue and cold-start steps; corrects the 2026-08-04 note that
  `security-propagate.yml` had cleanly done nothing (it opened false-alarm
  issues #93-#95).
- **`.OpenAI/`** (NEW) + root **`AGENTS.md`** (NEW) - Codex memory and context.
- **`.claude/DEVICE_WIDE_RULES.md`** (NEW) - copy of the AI-tool fallback rule
  for each tool's device-wide instructions.
- **`.claude/agents/`** - `deep-architect` now uses Opus; new Sonnet
  `implementer` agent. **`.claude/memory/`** - three new rule notes.

### Changed - Four-Tier Branch Cadence + Multi-Branch Security/Dependabot Propagation (2026-08-04, #64) - CI/INFRA

Moves the project from a three-tier (`alpha → beta → main`) to a **four-tier
branch cadence** — **`alpha → beta → release-candidate → main`** — fed by a
single long-lived integration branch, **`work-in-progress`** (the `working`
branch was renamed by the owner). Extends automated dependency updates, code
scanning, and security-fix propagation to cover **all four** branches.

- **`.github/dependabot.yml`** - added a **4th `target-branch: release-candidate`**
  github-actions update block (weekly, grouped, same schedule as the other
  tiers). Dependabot reads its config only from the default branch (`main`), so
  the authoritative copy lives there. **Validated live:** Dependabot opened one
  version-update PR per tier (#89 main / #90 beta / #91 release-candidate / #92
  alpha, `codeql-action 4 → 4.37.4`), confirming the release-candidate tier works.
- **`.github/workflows/security-propagate.yml`** (NEW) - Dependabot **security**
  updates (and any security-labelled fix) only ever target the default branch
  (`main`). This workflow closes that gap: on such a PR merging into `main` it
  **cherry-picks the merged commit onto `alpha`, `beta`, and `release-candidate`**
  and opens a PR against each; a cherry-pick conflict opens a tracking issue
  (never silently dropped). Trigger `pull_request_target` (closed → merged),
  gated to Dependabot author **or** `security`/`dependencies` label; it only ever
  cherry-picks an already-merged `main` commit, so no untrusted PR code is
  executed. Skips branches that don't exist and skips when the fix is already
  present. **Validated live:** fired on #89's merge, ran to `success`, and
  correctly no-op'd (0 duplicate PRs / 0 issues) because the other tiers were
  already patched. actionlint-clean.
- **`.github/workflows/{ci,codeql,semgrep}.yml`** - `release-candidate` added to
  the push/PR branch triggers so all four tiers are scanned; four-tier header text.
- **`.github/SECURITY.md`** - four-tier supported-branch table + documents the
  propagation Action.
- **Docs** - `.claude/HANDOFF.md` §0 (authoritative four-tier + integration-branch
  model, final branch tips, 14 stale-branch deletion list), `.claude/memory/`,
  DEV_NOTES.md, PROJECT_STATUS.md, README.md.
- **Residual (owner):** `git push --delete` is policy-blocked at the CI git proxy,
  so 14 stale (fully-merged) branches must be deleted via the GitHub UI; add
  branch protection to `release-candidate`; the full `ci.yml` test suite
  propagates down to `beta`/`rc`/`main` as tiers are promoted. See
  `LAUNCH_DECISIONS.md` §A and `.claude/HANDOFF.md` §0.

### Added - Dynamic Redirect + Dual-Function QR: Stage S0/S1 Dark Foundation (2026-07-22, #27/#71/#33, #82) - BUILT BUT DARK/INERT

Implements Stages **S0** (schema + pure core) and **S1** (owner-facing destination API) of the dynamic-redirect / dual-function QR design (`.dev-team/dynamic_dualfn_design.md`, copied into the repo this session). **Nothing goes live**: no public `/r/{uuid}` redirect endpoint exists anywhere in the codebase, the `dynamic_url` QR type seeds `isActive=0`, and the `dynamic_qr_enabled` kill-switch seeds `'0'`. Stage S2 (the live redirect route) and Stage S4 (dual-function QR) are BUILT-READY but NOT started - both explicitly gated on owner sign-off G-007 (see `LAUNCH_DECISIONS.md` §H, O-1…O-11).

- **Schema (`_includes/sql/install.sql`, Tables 27-29)** - `tblQRRedirects` (one row per dynamic redirect resource; `redirectUUID` is deliberately a DIFFERENT identifier namespace from `tblQRCodes.qrUUID` - a redirect resource survives image re-generation/reprints; `ownerUserID`/`ownerOrgID` XOR-owner mirroring `tblSubscriptions`; `isDualFunction`/`appID`/`resolvePayloadJSON` are Stage-S4 fields present now so no later `ALTER` is needed, unread/unwritten by anything in S0/S1; `appID` has no FK yet - `tblSanctionedApps` ships in Stage S4), `tblQRScans` (scan-analytics event log, FK `NOT NULL` to `tblQRRedirects` - a 404/miss is deliberately not a row here), `tblResolveNonces` (single-use dual-function resolve nonces, hash-only at rest, mirrors the `tblPasswordResets`/`tblEmailVerifications` single-use-token convention). Pure additive - zero `ALTER TABLE` statements (count stays at 2, both pre-existing from #70). Table-count summary refreshed (26 → 29 tables).
- **`validateRedirectDestination()` (`_functions/fn_redirects.php`, new)** - the whole open-redirect/SSRF defence for the future `/r/` route: strict scheme allowlist (`https`-only by default, `http` gated behind an explicit `$opts['allow_http']`), userinfo rejection, an exact CIDR-arithmetic (`cuercodeIpInCidr()`, `inet_pton()`-based, correct for non-byte-aligned IPv6 prefixes) private/loopback/link-local/reserved IP-literal rejection for BOTH IPv4 and IPv6 - including a real bug caught and fixed during this session's own testing: PHP's `parse_url()` preserves the square brackets around a bracketed IPv6 host verbatim (`"https://[::1]/"` → host `"[::1]"`, not `"::1"`), which would otherwise silently defeat `filter_var($host, FILTER_VALIDATE_IP)` entirely for every IPv6 literal - control-character/CRLF/length guards, IDN→Punycode normalisation (fail-closed without `ext-intl`), and self-referential-`/r/`-loop rejection (`cuercode.net`/`cuercode.me`/`qrmy.link` + `www.` variants). Pure, DB-independent, fully unit-tested (positive controls included - a genuine public IP literal is correctly ACCEPTED, proving this is a denylist-of-ranges, not a blanket IP ban).
- **`buildPayload_dynamic_url()` (`_functions/fn_qr_payloads.php`)** - encodes `{base}/r/{redirect_uuid}`; `base` is read from a NEW `tblSettings` key `dynamic_redirect_base_url` (seeded `https://QRmy.Link` - the tertiary domain, per owner-decision O-11: partitions redirect-abuse reputation away from the primary product domain) via `getConfig()` - zero hard-coded domain. The UUID is minted by the (future) creation handler, never user-typed; this builder strict-rejects a malformed one, mirroring `buildPayload_gs1_product()`'s GTIN-check posture.
- **Owner destination API (`_functions/fn_api_redirects.php`, new)** - `GET`/`PATCH /api/v1/qrcodes/{uuid}/destination` on the EXISTING `qrcodes:read`/`qrcodes:write` scopes (no new scope minted), own-scoped with the identical 404-not-403 IDOR convention `fn_api_qrcodes.php` established (`redirectIsWritableBy()`, `fn_redirects.php`); PATCH re-runs `validateRedirectDestination()` on every write and writes an audit-trail `tblActivityLog` row (`redirect_destination_changed`, old+new) on every change; a row suspended for abuse (`disabledReason='abuse'`) rejects the WHOLE PATCH with `409 REDIRECT_SUSPENDED`, even from the true owner. `createDynamicRedirectForOwner()` - the create-dynamic-with-quota helper (F-023-style per-user `GET_LOCK()` advisory lock, exactly mirroring `fn_api_qrcodes.php`'s saved-codes TOCTOU fix, `SECURITY.md` F-023) is fully built and tested but **deliberately left unrouted** this stage - nothing calls it, keeping the whole create path dark until Stage S2.
- **Tier gating (`_includes/sql/seed_data.sql`)** - new `dynamic_qr`/`dual_function_qr` featuresJSON keys on all 4 seeded plans (fail-closed): `dynamic_qr` true for free/pro/business (anonymous stays false, doubly excluded alongside its pre-existing `dynamic_codes: 0` limit); `dual_function_qr` true for business ONLY (no enterprise plan is seeded yet). The pre-existing `dynamic_codes` LIMIT key (anonymous 0 / free 3 / pro 100 / business 1000) already covered quota and needed no change. New `redirects` settings group (3 settings: `dynamic_qr_enabled` seeded `'0'`, `dynamic_redirect_base_url` seeded `'https://QRmy.Link'`, `redirect_allow_http` seeded `'0'`). Settings count refreshed (75 → 78, groups 8 → 9).
- **OpenAPI** - two new paths (`/qrcodes/{uuid}/destination` GET+PATCH), two new schemas (`RedirectDestinationResponse`, `PatchRedirectDestinationRequest`), a new "Dynamic Redirects" tag, and 2 new error codes (`INVALID_DESTINATION`, `REDIRECT_SUSPENDED`) registered in `x-error-codes` (91 → 93) and the `error_code` description prose. Path count 29 → 30.
- **Tests** - `tests/test_dynamic_redirect_s0.php` (new, +97 assertions) - the full `validateRedirectDestination()` accept/reject matrix (incl. the SSRF/open-redirect IP-literal cases and the bracketed-IPv6 `parse_url()` fix above), `buildPayload_dynamic_url()` UUID accept/reject + base-host composition, `cuercodeIpInCidr()`/`isValidRedirectUuid()` unit coverage, and a structural-SQL-only guard (exact new `CREATE TABLE` count = 29, `ALTER TABLE` count unchanged at 2, balanced parens/backticks per new table, the `dynamic_url` type's `isActive=0` seed, the `dynamic_qr_enabled` kill-switch). `tests/test_dynamic_redirect_s1.php` (new, +41 assertions) - `redirectIsWritableBy()`'s full IDOR truth table, `evaluateDynamicCodeQuota()` against BOTH an abstract matrix and the real seeded `dynamic_codes` limits, and static regression guards over `fn_api_redirects.php` (404-not-403 convention, PATCH re-validation, the abuse-suspension block, the F-023 lock pattern) and the router (own-scoped, no new scope minted). `tests/test_openapi_render.php`/`tests/test_error_catalogue.php`/`tests/test_pricing_flex.php` updated for the new path/error-code/featuresJSON counts.
- **Verified**: `php -l` clean on every touched/new file. `php tests/run.php`: **2185/2185 assertions green** (was 2041/2041 on alpha - **+144 new**, zero regressions). Zero PHP 8.4 deprecations. Confirmed by grep: no `public_html/r/` directory/route/`.htaccess` rewrite exists anywhere in the tree.
- **Docs updated**: `.dev-team/dynamic_dualfn_design.md` (new - the full design spec, preserved), `LAUNCH_DECISIONS.md` (new §H "Dynamic + dual-function QR (gated)" - the O-1…O-11 owner-decision list), DEV_NOTES.md, FEATURES.md, README.md, PROJECT_STATUS.md, `.claude/HANDOFF.md` §0. Tracking issue #82.

### Added - Native UTF Emoji Centre-Icon Picker + Scheduled Ingest Watch (2026-07-22, #67/#68)

Ships a built-in, searchable emoji picker so any of the ~400 curated Twemoji graphics (CC-BY-4.0) can be dropped into a QR code's centre - reusing the Issue #65 predefined-logo raster fix's PNG-twin mechanism with zero changes to the compositing engine - plus the repo's first scheduled (`schedule:`) GitHub Action to watch for upstream Twemoji drift.

- **Vendored assets** - `public_html/assets/img/emoji/` gained 400 curated emoji (800 files: SVG + 72×72 PNG per emoji, same basename, same flat directory - e.g. `1f600.svg` + `1f600.png`), cut from Twemoji tag `v17.0.3` (commit `b6b55fe`, [jdecked/twemoji](https://github.com/jdecked/twemoji), CC-BY-4.0). Spans 9 categories (Smileys & Emotion, People & Body, Animals & Nature, Food & Drink, Travel & Places, Activities, Objects, Symbols, Flags) covering the owner-named QR-type use-cases (📍 location, ✉️ email, ☎️/📞 phone, 💬 message, 🔗 link, 📅 calendar, 🎵 music, 📷 camera, ⭐ rating) plus common faces/hearts/hands/flags. Committed (not gitignored) - small, static, web-servable image files.
- **`tools/emoji_index.php`** (new) - generates the committed `public_html/assets/img/emoji/emoji-index.json` (codepoint sequence, name, group, keywords for all 400 emoji) from the assets ACTUALLY on disk. Tries Unicode's authoritative `emoji-test.txt` first (short-timeout, non-fatal on failure); falls back to the hand-curated, committed `tools/emoji_curated_map.php` otherwise. **This session's sandbox proxy blocks `unicode.org` (verified `403`) - the fallback path is what actually generated the shipped index**; a real CI runner is expected to reach `emoji-test.txt` successfully. Reused by the #68 ingest workflow as a smoke test.
- **Pipeline wiring (`fn_qr_logo.php`)** - new `emoji:<codepoint-seq>` logo discriminator in `getLogoPath()` (Case 2, checked before the base64/file-path cases), STRICT-validated against `^[0-9a-f]{2,6}(-[0-9a-f]{2,6}){0,6}$` with NO filesystem access on a malformed value (`getEmojiLogoPath()`); resolved to the vendored SVG under a NEW F-017 allowed base (`public_html/assets/img/emoji/`) via `resolveEmojiLogoPath()`, reusing the SAME `isPathWithinAllowedBase()` containment primitive every other logo-path resolver in the file already uses. Raster (PNG/JPG/GIF/WEBP) output "just works" via `loadLogoImage()`'s pre-existing Issue #65 PNG-twin lookup - **zero changes** to `loadLogoImage()`, `overlayLogoOnRaster()`, or `overlayLogoOnSVG()`. No upload, no SVG active-content screening (repo-controlled assets, not user-supplied) - an unresolvable/unknown sequence silently no-ops (QR still generates without the logo), matching the existing fail-open convention for unresolvable logos.
- **UI (`index.php` + `cuercode-generator.js` + `cuercode.css`)** - a searchable (`#emoji-search`), categorised (`#emoji-category` dropdown), keyboard-accessible emoji grid in the Logo tab, server-rendered from `emoji-index.json` (every button is a real, working `<button>` even without JS - a `<noscript>` note explains that only search/category filtering is JS-enhanced). Reuses the existing `.logo-grid`/`.logo-btn` component (buttons carry both `logo-btn` and `emoji-btn` classes) and shares ONE hidden `#opt-logo` input with the predefined-logo grid via the SAME `setupSelectionGrid()` helper; new cross-grid deselection wiring (`handleEmojiLogoSelect()`/`handlePredefinedLogoSelect()`/`handleLogoUpload()`/`removeUploadedLogo()`) ensures only one logo source is ever visually "selected". `.emoji-grid` CSS override gives a denser 5/7/8-column responsive layout with a scrollable, bordered viewport (`max-height: 18rem`) rather than growing the tab indefinitely.
- **Attribution (CC-BY-4.0 requirement)** - new `/attributions` page (`public_html/attributions/index.php`, footer-linked from every page) crediting Twemoji plus every other vendored open-source library/asset for completeness; an inline credit + links also appear directly under the emoji grid itself.
- **OpenAPI** - `logo` parameter's `oneOf` string branch + top-level description updated (additive only) to document the `emoji:<codepoint-seq>` form with worked examples; zero new error codes (`test_error_catalogue.php` unaffected).
- **Scheduled ingest watch (`.github/workflows/emoji-ingest.yml`, new)** - the repo's FIRST `schedule:`-triggered workflow (monthly, 1st of the month 06:00 UTC, + `workflow_dispatch`). Compares `tools/emoji_vendor_version.json`'s pinned Twemoji tag against the latest upstream release tag (GitHub API); on drift, diffs the two tags' `assets/svg/` trees (GitHub Git Trees API, no full clone) to list genuinely NEW emoji codepoint sequences added upstream, smoke-tests `tools/emoji_index.php` against the currently-committed assets, and opens a **diff-report ISSUE** (never a bot pull request - the 2026-07-18 working agreement has agents/automation not opening PRs; issue #68 explicitly left the PR-vs-issue choice open, defaulted to issue mode this session, PR mode remains a documented future owner opt-in) with a curation runbook; de-duplicates against any already-open report. Least-privilege permissions (`contents: read` + `issues: write`), SHA-pinned actions (`actions/checkout`, `shivammathur/setup-php`), matching the repo's established pinning convention.
- **Tests** - `tests/test_emoji_logo.php` (new, +123 assertions): real-asset resolution for a diverse sample of committed sequences (including the named QR-type use-cases + a multi-codepoint flag), strict-reject coverage (malformed shapes, path traversal, non-vendored-but-well-formed sequences), SVG-output embedding (byte-for-byte round trip), raster PNG-twin loading via the UNCHANGED `loadLogoImage()` (72×72 dimension proof), end-to-end `overlayLogoOnRaster()`/`overlayLogoOnSVG()` runs, F-017 containment-guard reuse (static source-text guard), and `emoji-index.json`/`tools/emoji_curated_map.php` data-integrity checks (every indexed entry has a real, committed SVG+PNG pair; starter-set size sits inside the documented 250-400 range).
- **Verified**: `php -l` clean on every touched/new file (`node --check` clean on `cuercode-generator.js`). `php tests/run.php`: **2041/2041 assertions green** (was 1918/1918 - **+123 new**, zero regressions). Zero PHP 8.4 deprecations.
- **Docs updated**: FEATURES.md (new FG-034/FG-035 rows), DEV_NOTES.md (new Third-Party Libraries subsection + a "Known Caveats" design-decisions writeup), README.md, PROJECT_STATUS.md, `.claude/HANDOFF.md` §0.

### Added - Non-QR Barcode Generation API: 1D + 2D Symbologies (2026-07-22, #69)

Implements API-first generation of NON-QR barcode symbologies alongside the existing chillerlan/php-qrcode-powered QR engine, via the newly-vendored `tecnickcom/tc-lib-barcode` v2.12.0 (+ its `tc-lib-color` v2.13.1 dependency). 11 symbologies supported: 8 linear/1D (Code 128, Code 39, EAN-13, EAN-8, UPC-A, UPC-E, ITF/Interleaved 2 of 5, Codabar) + 3 matrix/2D (Data Matrix, PDF417, Aztec).

- **Library vendoring** - `web/CueRCode.net/_libraries/tecnickcom/{tc-lib-barcode,tc-lib-color}/src/` (gitignored, downloaded separately like chillerlan/FPDF); PSR-4 mappings (`Com\Tecnick\Barcode\`, `Com\Tecnick\Color\`) added to `_libraries/autoload.php`. STEP-1 validation probe (Code128 + DataMatrix, SVG+PNG, `php -d error_reporting=E_ALL -d display_errors=1`) produced ZERO deprecations on PHP 8.4.19, so the library covers the FULL 1D+2D set with no fallback needed (the picqer/php-barcode-generator 1D-only contingency was never required).
- **`_functions/fn_barcode_generate.php`** (new) - `generateBarcode()`/`generateBarcodePreview()` mirror `fn_qr_generate.php`'s `generateQRCode()`/`generatePreview()` shape exactly, reusing its `saveQRCodeRecord()`/`saveQRToFile()`/`updateQRCodeFilePath()`/`generateUUIDv4()` helpers so a generated barcode persists to the SAME `tblQRCodes` table a QR code does. STRICT server-side validation (`normalizeBarcodeData()`) runs before any rendering - mirrors `fn_qr_payloads.php`'s `buildPayload_gs1_product()` reject-early style: EAN-13/EAN-8/UPC-A check digits are computed (short input) or independently VERIFIED and REJECTED if wrong (full input, via the universal GTIN weighting algorithm, `gtinCheckDigit()`); UPC-E is expanded to UPC-A for check-digit verification (`upcEExpandToUpcA11()`, mirroring tc-lib-barcode's own internal expansion logic); Code39's charset and ITF's even-length-digits-only rule are enforced. The underlying library itself is LENIENT (silently zero-pads/recomputes malformed numeric input rather than rejecting it - verified empirically) so this validation layer is the only thing preventing a malformed request from producing a barcode that looks valid but decodes to the wrong value. `renderBarcodeToOutput()` renders via tc-lib-barcode (SVG/PNG, white background) with an optional hand-rolled human-readable-text caption (`show_text` option) - `wrapBarcodeSvgWithText()` (nested-`<svg>` wrapping) / `appendBarcodeTextToPng()` (GD built-in bitmap font) - since the underlying library draws bars/modules only, no HRI text.
- **API** - `POST /api/v1/barcode` + `POST /api/v1/barcode/preview` (`fn_api_generate.php` - `handleBarcodeGenerate()`/`handleBarcodePreview()`, added to the SAME file as the QR handlers so the #58 error-catalogue drift guard's 13-file scanned allowlist needed zero changes). Same auth (API key + CSRF), rate-limit, Content-Type/size guards, and JSON/XML envelope as `/generate`/`/preview`; reuses the pre-existing `generate`/`preview` API-key scopes (not new ones, keeping the 7-entry scope allowlist unchanged); emits ZERO new `error_code`s (`MISSING_FIELD`/`FIELD_TOO_LONG`/`SERVICE_UNAVAILABLE`/`GENERATION_FAILED` - all pre-existing, all already documented). Request shape: `{"symbology": "code128", "data": "...", "options": {"format": "svg"|"png", "scale": 1-10, "height": ..., "show_text": bool, "ecc": ...}}`.
- **Tier gating** - gated on a new `barcode_generation` featuresJSON key (`requireFeatureOr402()`, the router's `requiredFeature` framework's FIRST live use), seeded `true` on ALL FOUR current plans (anonymous/free/pro/business) - barcodes are a core, always-on offering this cycle; the gate exists as a framework-readiness placeholder for a FUTURE tier split, which is an explicit **owner decision** left open (see DEV_NOTES.md).
- **Seed data** - 11 new `tblQRCodeTypes` rows (`typeCategory: 'barcode'`, `barcode_code128` etc., `payloadTemplate` NULL - dispatched by `fn_barcode_generate.php`, never `buildQRPayload()`) so `GET /types`, the saved-codes library, `/download/{uuid}`, and the ownership/IDOR machinery all work unchanged for a barcode exactly as they do for a QR code. `GET /formats` gained a separate `barcode_formats`/`barcode_count`/`barcode_default` set (svg/png only) alongside its existing QR `formats` list.
- **OpenAPI** - `openapi.json` gained the `/barcode` + `/barcode/preview` paths and 4 new component schemas (`BarcodeGenerateRequest`, `BarcodeOptions`, `BarcodeGenerateResponse`, `BarcodePreviewResponse`), plus an additive `feature` property + a `FEATURE_NOT_AVAILABLE` example on the shared `PaymentRequired` (402) response component (the first real `requiredFeature` gate to use it). Path count 27 → 29 (`tests/test_openapi_render.php`'s router-drift-guard assertions updated to match; the router-vs-spec DIFF itself needed no manual sync - only the two explicit path-count/list assertions).
- **CI** (`.github/workflows/ci.yml`) - "Install vendored libraries" step now also clones `tc-lib-barcode`/`tc-lib-color` (version-pinned, mirroring chillerlan's `--branch` pin); `bcmath` added to the test job's PHP extensions (PDF417's numeric-compaction encode mode needs it; every other symbology is unaffected by its absence - see DEV_NOTES.md).
- **Tests** - `tests/test_barcode.php` (new, +120 assertions): `gtinCheckDigit()`/`upcEExpandToUpcA11()` unit coverage (the UPC-E expansion is verified against a REAL, publicly documented UPC-A/UPC-E pair - Cheerios cereal, `042100005264` ⇄ `04252614` - not merely self-consistency), STRICT accept/reject coverage for all 11 symbologies, real tc-lib-barcode rendering for every symbology in both formats (PNG magic-byte assertions, `<svg` containment for SVG), `show_text` SVG/PNG behaviour, and full-pipeline `generateBarcode()`/`generateBarcodePreview()` runs (DB-independent - `save_file: false` / preview never persists, mirroring the suite's existing DB-independence conventions).
- **Verified**: `php -l` clean on every touched/new file. `php tests/run.php`: **1918/1918 assertions green** (was ~1798 pre-#69 on this branch; +120 new, zero regressions) - includes `test_error_catalogue.php` (127/127, proving zero error-code drift) and `test_openapi_render.php` (114/114, proving zero path/schema drift). Zero PHP 8.4 deprecations on the new code (`php -d error_reporting=E_ALL`, verified both via the probe script and the full suite run). `actionlint` clean on `ci.yml`.
- **No 2D follow-up needed** - unlike a picqer-fallback scenario (1D-only), tc-lib-barcode covers Data Matrix/PDF417/Aztec from day one.
- **Docs updated**: `.claude/CLAUDE.md` (Libraries list), DEV_NOTES.md ("Non-QR Barcode API (#69)" subsection + the Third-Party Libraries table), `.claude/HANDOFF.md` §0.

### Added - Flexible-Pricing Schema Delta: Multi-Price-Point / Discounts / Lifetime Tiers / PAYG Credits (2026-07-22, #70) - BUILT BUT DISABLED

Implements the extensible/flexible-pricing schema delta specified in `Pricing_Strategy.md` §5 on top of the existing Epic E4 tier-gating framework - additive-only, **inert by default**, mirroring the `email_enabled`/`sso_enabled` kill-switch pattern. Covers every pricing structure the owner asked about: multiple price points per tier, one-off/limited-time/lifetime discounts, lifetime tiers, pay-as-you-go (PAYG) credit packs, and PAYG-with-a-cap - all representable **by data alone**, zero code change to add a real instance of any of them.

- **Schema (`_includes/sql/install.sql`, Tables 22-26)** - `tblPlanPricePoints` (multi-price-point/multi-currency/lifetime/PAYG-pack pricing per plan; `priceKey` unique per plan; `billingInterval` ENUM `monthly`/`yearly`/`lifetime`/`one_off`/`metered`; `grantsJSON` for PAYG credit grants; `validFrom`/`validUntil` for limited-time pricing), `tblDiscounts` + `tblDiscountRedemptions` (coupon-code or automatic/sitewide; `percent`/`fixed`; `durationType` `once`/`repeating`/`forever` covers one-off through lifetime discounts; one-per-user-per-discount via a UNIQUE key), `tblOneOffPurchases` (a sibling to `tblPayments` for lifetime-deal/PAYG-pack purchases that are not tied to a recurring subscription, keeping `tblPayments`' NOT NULL/RESTRICT audit posture untouched), `tblCreditLedger` (append-only PAYG credit ledger, balance = `SUM(delta)` per subject+meterKey). Plus additive NULLable `pricePointID`/`discountID` columns on `tblSubscriptions` and `pricePointID` on `tblPayments`, added via `ALTER TABLE` blocks AFTER all five new tables (keeping the original `CREATE TABLE` blocks for those two tables byte-for-byte untouched). All InnoDB/utf8mb4, FK-constrained, heavily commented with the pricing structure each table enables. Table-count summary refreshed (21 → 26 tables).
- **Kill-switches (`_includes/sql/seed_data.sql`, `billing` group)** - `billing_price_points_enabled`, `billing_discounts_enabled`, `billing_payg_enabled`, all seeded `'0'`/boolean/inert. The 4 existing seeded plans' `featuresJSON`/`limitsJSON` are untouched (verified byte-for-byte by a static regression guard). Settings count refreshed (72 → 75).
- **Helpers (`_functions/fn_features.php`)** - `pricePointsForPlan($planID)`, `resolveDiscountForCheckout($code, $planID, $priceKey, $userID)`, `creditBalanceFor($subjectType, $subjectId, $meterKey)` (`SUM(delta)`, request-cached like `planByKey()`), `consumeCreditsOr402($meterKey, $qty, $subjectType, $subjectId, ...)` (advisory-lock-wrapped exactly like SECURITY.md F-023's `acquireSaveLimitLock()`/`releaseSaveLimitLock()` TOCTOU fix - a new `CUERCODE_CREDIT_LOCK_NAME_PREFIX`/`CUERCODE_CREDIT_LOCK_TIMEOUT_SECONDS` pair + `acquireCreditLock()`/`releaseCreditLock()`; enforces `credit_spend_cap_monthly` via the existing, unmodified `limitFor()`). Plus the pure decision core `evaluateCreditSpend()` (no I/O, unit-testable in isolation) and small supporting helpers (`creditSpentThisMonth()`, `resolveCreditLimitForSubject()` - reuses `limitFor()`'s own user-subject path verbatim and only duplicates its two-line fail-closed lookup for the org-subject case `limitFor()` itself does not support, `creditDenialMessage()`). Every helper is FAIL-CLOSED and a complete NO-OP when its kill-switch is off, the matching table is empty, or `getConfig()`/`dbQuery()` are unavailable. **Zero changes** to `featureEnabled()`/`limitFor()`/`effectivePlanForGating()`/`planByKey()`/`resolveActiveSubscription()` or any other pre-existing function - all proven by the pre-existing `test_features.php` Sections 1-8 passing unmodified.
- **Pricing display (`_functions/fn_pricing.php`)** - `listPublicPlansForDisplay()` gained ONE additive, fully-static query (no dynamic `IN (...)` list) fetching every currently-valid, active `tblPlanPricePoints` row across all plans, gated behind `billing_price_points_enabled` and skipped entirely when there are no plans to attach to; `pricingDisplayRowsFromPlans()` gained a pure-transform branch (`pricingFindPricePointByInterval()`, new) that PREFERS a plan's `monthly`/`yearly` price point over the legacy `priceMonthly`/`priceYearly` columns when present, and exposes every decoded price point (grants included) on a new `pricePoints` output key - `[]`/legacy-only for every plan with no price points, i.e. byte-identical output to before this branch existed. Also added `pricingApplyDiscount()` (pure percent/fixed discount arithmetic against a `tblDiscounts`-shaped `discountType`/`value` pair, floored at £0.00) to complete the "representable by data alone" proof for the discount structures.
- **`openapi.json` / `tests/test_error_catalogue.php`** - `consumeCreditsOr402()`'s 8 structured-denial error codes (`CREDIT_INVALID_REQUEST`, `CREDIT_PAYG_DISABLED`, `CREDIT_UNAVAILABLE`, `CREDIT_LOCK_BUSY`, `CREDIT_NOT_PERMITTED`, `CREDIT_INSUFFICIENT_BALANCE`, `CREDIT_SPEND_CAP_EXCEEDED`, `CREDIT_SERVICE_ERROR`) are all fully-literal `'errorCode' => 'X'` shapes (a `match()` block, never string concatenation) so the #58 error-catalogue drift guard documents them correctly; `ErrorResponse.x-error-codes` grew 83 → 91 entries (alphabetically re-sorted) and the prose gained a sentence noting these codes are emitted by a helper not yet wired to a live endpoint. `test_error_catalogue.php`'s hardcoded entry-count assertion updated accordingly - routine catalogue maintenance, not a behaviour change.
- **Tests** - `tests/test_features.php` gained Section 9 (+44 assertions): every new helper's fail-closed/no-op behaviour with the harness's `getConfig()`/`dbQuery()` unavailable (the same posture as kill-switches off + empty tables), `evaluateCreditSpend()`'s full pure decision matrix, and static regression guards (no dynamic error-code concatenation, all 3 kill-switch keys referenced). `tests/test_pricing_flex.php` (new, +50 assertions) - pure-transform proofs that a **lifetime plan** (a `pro_lifetime`-style fixture whose only price point is `billingInterval='lifetime'`), a **limited-time percentage discount** (a `tblDiscounts`-shaped launch-offer fixture, percent arithmetic + a pure validFrom/validUntil window check), and a **PAYG credit-pack + spend cap** (a `one_off` price point with `grantsJSON`, chained into `evaluateCreditSpend()` proving the cap - not the balance - is the binding constraint) are each representable purely from data, plus a static guard that `install.sql`/`seed_data.sql`'s pre-existing schema/seed text is byte-for-byte unchanged and a dynamic guard that every test file executed earlier in the same `tests/run.php` run recorded zero failures.
- **Verified**: `php -l` clean on every touched PHP file. `php tests/run.php`: **1666/1666 assertions green** (was 1564/1564 - **+102 new**, zero regressions). No local MySQL server was available to load `install.sql` into a scratch database this session (`apt-get install mariadb-server` failed - proxy could not fetch `libmysqlclient21`/`rsync`/`iproute2`) - verification relied on `php -l`, JSON-validity checks, and structural sanity checks (balanced parens/backticks, `CREATE TABLE`/`ALTER TABLE` counts) instead; this is a documented caveat, not a passed gate.
- **Docs updated**: DEV_NOTES.md ("Flexible pricing (#70)" subsection - kill-switch table + the 3 new pricing structures' worked examples), `.claude/HANDOFF.md` §0 pick-up list.

### Fixed - Vendor Metadata: Real MWservices URL + Beta `infoAppVer.php` Stash-Pop Conflict Resolution (2026-07-18, #59)

Resolves a `git stash pop` conflict on `public_html_dev_beta/infoAppVer.php` and lands the in-flight vendor-metadata edit consistently across all three channel copies.

- **Conflict origin:** a `WIP on main` stash held one deliberate edit — populating the real vendor website URL (`https://www.MWservices.it`, previously `null`) on the beta copy. Popped onto `launch-prep/2026-07-10`, where that file had since been fully rewritten by the DS-2 standards pass (#47), it produced an `Updated upstream` vs `Stashed changes` conflict whose only *semantic* difference was that URL — the remainder was pure style drift (documented/lowercase `null` vs. the old undocumented `NULL` copy).
- **Resolution:** kept the documented HEAD structure — the four `// @build-info:` deploy-injection anchors and the version-bump `]["Number"] = "` anchor are preserved intact (verified) — then populated `$app["Application"]["Vendor"]["Website"]["URL"] = "https://www.MWservices.it";` in **all three** copies (`public_html`, `public_html_dev_alpha`, `public_html_dev_beta`) so they stay in sync per the file header's own "MUST stay structurally in sync" contract. Owner decision (2026-07-18): real URL, all three copies. The resolved stash was dropped.
- **Verified:** `php -l` clean on all three files; zero conflict markers remain; the beta copy retains all 4 `@build-info` anchors + its docblock header. `php tests/run.php` output is byte-identical with the staged edit present vs. reverted (proven by stashing the staged change, re-running, and restoring) — a string-literal metadata value cannot affect logic. Note: this machine's checkout has an empty `_libraries/` (the chillerlan php-qrcode source is not vendored here), so 12 QR-dependent assertions fail environmentally independent of this change; the rest of the suite is green (1463/1475 here).

### Docs / Added - API Error-Code Catalogue Completeness + CI Drift Guard (2026-07-18, #58)

Closes the "error-catalogue" item flagged as REMAINING under Epic E7 stage-2 in FEATURES.md's FG-019 row. Enumerates every error code the API's `errorResponse()` envelope actually emits, reconciles `openapi.json`'s human-readable "Known codes include: ..." catalogue against the real code, adds a new machine-readable `x-error-codes` array so client-code generators no longer have to parse prose, and closes a stale/missing pair of dev-portal narrative rows (402/403 that predated Epic E3/E4 shipping, and a missing 409). No production `_functions/*.php` logic was touched anywhere in this change.

- **`openapi.json` - `components.schemas.ErrorResponse`** gained a schema-level `"x-error-codes"` array: exactly 83 codes, alphabetically sorted (`SORT_STRING`), unique. An `x-` extension was chosen over a strict `enum` on `error_code` deliberately - it is valid OpenAPI 3.0.3, ignored by validators/tooling that don't understand it, and (unlike an `enum`) does not turn a future ADDITIVE code into a spec-breaking change for a strict client; it is also invisible to `fn_openapi_render.php`'s `oapiRenderSchemaProperties()` (confirmed - that function only iterates `properties`, never schema-level `x-*` keys), so the developer portal's rendered page is unaffected by its presence. The `error_code` property's "Known codes include: ..." prose gained the 7 codes below, inserted at logically-grouped spots (not merely appended), plus a closing sentence pointing at `x-error-codes` as the authoritative machine-readable set.
- **7 real, previously-undocumented codes** added to both the prose and `x-error-codes` (the pre-existing catalogue had exactly 76; 76 + 7 = 83, confirmed by the drift guard below): `HANDLER_NOT_FOUND` / `UNKNOWN_HANDLER` (the router's own `function_exists($handlerFunction)` guard and unreachable `default:` dispatch-switch arm, `public_html/api/v1/index.php`), `FEATURE_NOT_AVAILABLE` (`fn_features.php`'s `requireFeatureOr402()` - the router's feature-gate branch forwards this via `$featureDenied['errorCode']`, a non-literal 3rd `errorResponse()` argument, which is exactly why a scanner needs more than the literal-argument idiom alone), `BULK_AVERY_ALL_FAILED` / `BULK_PARSE_ERROR` / `BULK_VALIDATION_ERROR` (`fn_api_bulk.php`), and `JSON_ENCODE_ERROR` (`fn_response.php`'s `jsonResponse()` own hard-coded encode-failure fallback).
- **`public_html/developers/errors/index.php`** - the 402 row ("Payment Required") and 403 row ("Forbidden") narrative notes were still marked "RESERVED for future use - no endpoint returns this today", stale since before Epic E4 (#53, plan/limit gating) and Epic E3/E7 (scope enforcement) shipped; rewritten to describe the LIVE codes each status now actually carries (`FEATURE_NOT_AVAILABLE`/`SAVED_CODES_LIMIT_REACHED`/`API_KEY_LIMIT_REACHED` for 402; `INSUFFICIENT_SCOPE`/`ACCOUNT_MANAGEMENT_FORBIDDEN`/`API_KEY_MANAGEMENT_FORBIDDEN`/`CSRF_INVALID` for 403), `'kind'` flipped from `'warning'` to `'success'` accordingly. A missing 409 (Conflict) row was added (`SAVE_CONFLICT` - a duplicate concurrent save; the already-shared `Conflict` response component's `VERIFICATION_ALREADY_USED`/`RESET_TOKEN_ALREADY_USED` examples, previously undocumented in this narrative table despite already being correctly declared per-path in the spec). `$namedResponseRefs` extended with `'402' => PaymentRequired`, `'403' => Forbidden`, `'409' => Conflict` (all three components pre-existed in the spec and are already `$ref`'d elsewhere; confirmed rendering safely - no raw markup, correct example codes - via a direct `oapiRenderResponses()` call before shipping).
- **`tests/test_error_catalogue.php`** (new, +119 assertions) - the anti-drift mechanism, mirroring `test_openapi_render.php`'s existing router/scope/securitySchemes drift-guard conventions. Statically scans the 13 production files an API request can actually reach (the router + 12 `fn_*.php` handlers) for the 5 distinct idioms the codebase uses to attach an error code to a response, WITHOUT ever `include()`/`require()`-ing them (several have real side effects - CORS headers, session touches, `dbQuery()` calls - the moment they execute). Asserts, in both directions, that the scanned emitted-code union exactly equals `x-error-codes`; asserts specific per-file anchors (e.g. `ACCOUNT_MANAGEMENT_FORBIDDEN` really is in `fn_api_account.php`, not merely "somewhere"); asserts the prose stays in sync (every `x-error-codes` entry is named in the `error_code` description text); and asserts an exclusion guard proving 2 deliberately-unscanned sources (`fn_oauth.php`'s browser-only SSO codes; `fn_error_handler.php`'s docblock-only `SQL_ERROR` example) never leak into the emitted union.
  - **⚠️ Token scanner, not regex, for the literal-3rd-argument idiom - the semicolon pitfall**: a naive `[^;]`-bounded regex over `errorResponse('message', $code, 'CODE')` calls looks reasonable until a real error MESSAGE contains a semicolon of its own - not hypothetical: `fn_api_account.php:895` reads `'Account management requires an interactive session; API keys cannot manage the account.'` as the FIRST argument. A `[^;]`-bounded regex stops dead at that semicolon and never reaches the real `403 ACCOUNT_MANAGEMENT_FORBIDDEN` third argument a few lines later, silently under-counting. `token_get_all()` + parenthesis-depth-aware, top-level-comma-only argument splitting sidesteps this entirely - a semicolon inside a `T_CONSTANT_ENCAPSED_STRING` token is just string content, never treated as a boundary. The other 4 idioms (`'errorCode' => 'X'`, `'code' => 'X'` scoped to `fn_api_bulk.php` only, `$errorCode`/`$authErrorCode = 'X'`, `'error_code' => 'X'`) carry no such embedded-delimiter risk, so a regex over `php_strip_whitespace()` output (comments stripped, string literals intact) is simpler and sufficient there.
  - **Negative-proof exercised before shipping** (per this repo's testing convention): temporarily deleted one code (`WEAK_PASSWORD`) from `x-error-codes`, re-ran the suite - the guard correctly FAILED with `DRIFT GUARD: ... (emitted-but-undocumented: WEAK_PASSWORD)` plus the now-82-not-83-count assertion; restored the code, re-ran - green again, byte-identical file confirmed via `diff`.
- **Verified**: `php -r` JSON-decode check on the refreshed `openapi.json` (valid, before running the suite). `php -l` clean on `developers/errors/index.php` and the new test file (+ the full tree, tree-wide). `php tests/run.php`: **1561/1561 assertions green** (was 1442/1442 - **+119 new**, zero regressions). `test_openapi_render.php` unaffected, still 112/112 green. `git diff --stat` for this change touches only `openapi.json`, `developers/errors/index.php`, the new test file, and docs - confirmed zero production `_functions/*.php` logic changed.
- **Docs updated**: FEATURES.md (FG-019 - the Epic E7 stage-2 "error-catalogue" REMAINING item now BUILT), PROJECT_STATUS.md (Phase 1 stage 6/REST API row), DEV_NOTES.md (token-scanner-vs-regex rationale), `.claude/HANDOFF.md` (new §28).

### Fixed - Bulk-Pipeline Accessibility Parity Close-Out (2026-07-18, #57, FG-033)

Closes the bulk-generation parity gap flagged (but deliberately left open) in `.claude/HANDOFF.md` §8 decision 3: the "Accessible QR" preset (E5 / #48) was fully enforced on `/generate`/`/preview` but silently ignored on `/api/v1/bulk-generate` - a bulk caller could send `preset: accessible` with a sub-3:1-contrast colour pair and receive a QR code `/generate` would have rejected with a `422`. A related CSV/JSON parity gap (7 missing reserved columns) is fixed alongside it, since both surfaced from the same root cause: `fn_api_bulk.php` never called `applyAccessiblePreset()`.

- **Accessible-preset enforcement, both bulk pipelines** (`_functions/fn_api_bulk.php`) - `handleBulkGenerate()`'s ZIP loop and `handleBulkAverySheet()`'s per-item loop now both call `applyAccessiblePreset()` (guarded by `function_exists()`) immediately after `buildCustomizationFromRequest()`, extract + `unset()` the `_accessible_meta` bookkeeping key before it can reach `buildQROptions()`, exactly mirroring `handleGenerate()` Step 3a in `fn_api_generate.php`.
- **Design decision - per-item failure, NOT a batch 422**: unlike `/generate`'s single-item `422 ACCESSIBLE_CONTRAST_TOO_LOW` rejection, a bulk item with a sub-3:1 contrast ratio does NOT abort the request. In the ZIP pipeline it becomes a per-item manifest `[NNN] FAILED type=... reason=Accessible preset rejected: contrast ratio X:1 is below the WCAG minimum of 3:1.` line (that item contributes no ZIP entry); in the Avery label-sheet PDF fork that item is OMITTED from the sheet entirely - it does not leave its own slot blank, since the surviving items tile sequentially and every later label shifts forward to fill the gap; only the `X-Bulk-Failed` header count reflects the failure there, as this path has no per-item manifest (the pre-existing `422 BULK_AVERY_ALL_FAILED` still covers the all-items-failed case, unchanged). This was a deliberate choice, not an oversight: bulk generation's documented invariant ("individual failures never abort the batch") took precedence over exact parity with `/generate`'s single-item semantics, and no new HTTP error code was introduced. A successfully generated accessible item's ZIP manifest `OK` line is now followed by an additional indented detail line, `accessible: contrast=X:1 (level)`, plus `recommended_print_size_mm=N` when that item also supplied `scan_distance_cm` - real captured values (default black-on-white = `21:1 (pass)`; a genuinely low-contrast pair, `#777777` on `#888888`, = `1.26:1`, below the 3:1 floor).
- **Testable body injection** (`handleBulkGenerate()` signature) - changed to `handleBulkGenerate(array $auth, ?array $requestData = null): void`. **Finding**: `php://input` is a read-once stream tied to the real SAPI request - it cannot be seeded or re-read from CLI PHP 8.5 test code, so there was previously no way to unit-test this function's full ZIP-assembly pipeline (accessible-preset enforcement, manifest formatting, actual `ZipArchive` contents) without a live HTTP server. The router's call site (`public_html/api/v1/index.php`, unchanged - confirmed via `git diff --stat`) still invokes `handleBulkGenerate($auth)` with no second argument, so the pre-decoding body-read block only runs when `$requestData` is `null` - fully backward-compatible, byte-for-byte. Mirrors `fn_api_generate.php`'s `handleGenerate(array $requestData)`, which already receives its body pre-decoded from the router.
- **CSV reserved-column completion** (`CUERCODE_API_BULK_CSV_RESERVED`) - the 20-name list previously omitted 7 of `buildCustomizationFromRequest()`'s recognised keys: `marker_border`, `marker_center`, `quiet_zone`, `version`, `preset`, `scan_distance_cm`, `pdf_layout`. A CSV-only bulk caller had NO way to reach the accessible preset (or any PDF layout, or the marker-shape overrides) at all - only the JSON `items` shape could. All 7 now fold into that row's customization exactly like every pre-existing reserved column.
- **CSV boolean-column coercion fix** (new `bulkCsvCoerceBoolean()`, `fn_api_bulk.php`) - `transparent` and `quiet_zone` are boolean-typed downstream (`buildCustomizationFromRequest()` applies a bare `(bool)` cast), but a raw CSV cell containing the literal text `"false"` previously cast to PHP `true` (PHP only treats `''` and `'0'` as falsy strings) - a pre-existing, silent trap for any CSV caller trying to disable either flag. `bulkCsvCoerceBoolean()` now recognises `false`/`0`/`no`/`off` (case-insensitive) as falsy and everything else as truthy, applied only to those two reserved columns.
- **`openapi.json`** (3 description-only edits, no path/method/schema-shape changes - `test_openapi_render.php`'s router↔spec drift guard only diffs routes, confirmed unaffected): `/bulk-generate`'s operation description gained a paragraph on per-item accessible-preset enforcement and the manifest/omitted-Avery-item-not-422 behaviour; `BulkGenerateRequest.properties.csv.description` now lists the full 20 reserved columns and documents the boolean-column coercion; `Customization.properties.preset.description` gained a sentence noting bulk enforcement is per-item and reported via manifest or an omitted Avery item (compaction shifts later labels forward), not a 422.
- **Tests (`tests/test_bulk.php`, +33 assertions)**: pure `parseBulkCsv()` coverage for all 7 newly-reserved columns (plus a reserved-only-header still yields `BULK_CSV_NO_INPUT` regression check) and `bulkCsvCoerceBoolean()` (direct + via the CSV fold, mixed casing); an end-to-end ZIP **subprocess** test (`handleBulkGenerate()` driven with 3 items - plain/`preset=none`, accessible+high-contrast+`scan_distance_cm`, accessible+real-low-contrast - captured stdout starting with the ZIP magic bytes, written to a temp file, and inspected in-process with `ZipArchive`: exactly 3 entries, the `Succeeded: 2  Failed: 1` summary, the real `accessible: contrast=21:1 (pass)  recommended_print_size_mm=100` detail line, the real `[003] FAILED ... contrast ratio 1.26:1 ...` line, and a regression guard that item 1's `OK` line carries NO `accessible:` detail); two `handleBulkAverySheet()` fork subprocess tests (one low-contrast item among others still yields a `%PDF`-prefixed sheet; an all-low-contrast request still yields `422 BULK_AVERY_ALL_FAILED`, unchanged). Every asserted substring was captured from a real run before being hardcoded, per this repo's testing convention.
- **Verified**: `php -l` clean on both changed PHP files + the full 175-file tree. `openapi.json` re-validated as well-formed JSON. `php tests/run.php`: **1442/1442 assertions green** (was 1409/1409 - **+33 new**, zero regressions). Router (`public_html/api/v1/index.php`) confirmed untouched (`git diff --stat` empty). Default `preset=none` path confirmed byte-for-byte unchanged (existing bulk assertions + the new item-1 regression guard both green).
- **Docs updated**: FEATURES.md (FG-033), DEV_NOTES.md, PROJECT_STATUS.md, `.claude/HANDOFF.md` (§8 decision 3 marked resolved).

### Added - Public Pricing / Plan-Comparison Page (2026-07-17, #56)

Implements the public `/pricing` plan-comparison page - the destination `fn_features.php`'s `resolveUpgradeUrl()` already pointed denied callers at by default (`billing_upgrade_url` seeds `/pricing`), previously a 404. Fully data-driven, mirroring `fn_features.php`'s own zero-hardcoded-tier-literal discipline.

- **`_functions/fn_pricing.php`** (new, page-scoped only - NOT loaded by `bootstrap.php`) - `listPublicPlansForDisplay()` (the one DB-touching function; `SELECT ... WHERE isActive = 1 AND sortOrder > 0`, fail-safe `[]` when `dbQuery()` is unavailable or the query throws, mirroring `fn_features.php::planByKey()`'s availability check), `pricingDisplayRowsFromPlans()` (a PURE transform - decodes `featuresJSON`/`limitsJSON`, malformed JSON fails safe to an empty array with no warning/throw, builds the UNION of feature/limit keys across every given plan so every card lists identical rows, unknown keys get a humanised fallback label so a brand-new plan key renders with zero code change), `pricingFormatPrice()` (GBP → "£" prefix, zero → "Free", unknown currency → uppercased ISO code prefix), `pricingFormatLimit()` (`-1` → "Unlimited", `null`/missing → fail-closed "—", otherwise `number_format()`). Contains NO hardcoded plan-key literals anywhere, including comments - enforced by a static regression guard.
- **`public_html/pricing/index.php`** (new) - a plain, server-rendered card grid (Bootstrap `row`/`col`/`card`, never a `<table>`), one card per qualifying plan: name, price, an "introductory pricing - subject to change" disclaimer, an accessible feature list (included/excluded is NEVER colour-only - a differently-shaped icon PLUS a screen-reader-only "Included:"/"Not included:" text prefix both carry the meaning), humanised limit rows, and a CTA (`/register/` for the zero-price plan, with a "no account needed to generate" note; a disabled "Coming soon" control for paid plans - checkout is owner-gated behind the deferred PayPal webhook, so no flow is invented). Fail-safe: an empty plan list (DB unavailable) renders an accessible "Pricing is temporarily unavailable" panel instead of the grid - still a valid `200`, zero PHP warnings.
- **Design decision (flagged for an owner opinion, no explicit sign-off given):** the seeded no-account gating tier (`sortOrder = 0`) is excluded from the comparison grid - it is `fn_features.php`'s anonymous-visitor bookkeeping, not a tier a visitor "chooses". The exclusion is generic (`sortOrder > 0`, no plan-key check), so surfacing it as its own card later is a one-column `UPDATE`, not a code change.
- **Nav:** `header.php`/`footer.php` both gained a "Pricing" link alongside the existing Developers/API Docs links.
- **`tests/test_pricing.php`** (new, +54 assertions) - covers every pure helper's real (captured-then-asserted, never guessed) output, the no-DB fail-safe path, and 4 static source-text regression guards: zero hardcoded plan-key literals in `fn_pricing.php` (all four seeded keys checked), `pricing/index.php` contains no `<table` tag, `pricing/index.php`'s bootstrap `require_once` line is byte-for-byte identical to `accessibility/index.php`'s (both sit one directory below `public_html/`), and `fn_pricing.php`'s query goes through the prepared-statement `dbQuery()` wrapper with no string-concatenated SQL.
- **Verified:** `php -l` clean on all 3 new/changed PHP files and the full `web/` tree (154 files). `php tests/run.php`: **1409/1409 assertions green** (was 1355/1355 - **+54 new**, zero regressions). Live `php -S` render exercised BOTH fail-safe branches: (1) the pre-existing "credentials file entirely missing" 503 every page in this repo returns without any `_auth_keys/auth_creds.php` at all (a repo-wide `bootstrap.php` behaviour, not specific to this page - confirmed identical on `accessibility/index.php`), and (2) the real target path - a temporary, gitignored `auth_creds.php` pointing at an unreachable host so `getDB()` throws its documented `RuntimeException` at request time - which returned `HTTP 200` with the accessible fail-safe panel rendered, zero PHP warnings/notices/fatals in the output, no `<table>` tag. A live-DB render showing real plan cards was NOT possible on this machine (no MySQL server available) - the no-DB unit harness (`pricingDisplayRowsFromPlans()` exercised directly against hand-built plan-row fixtures shaped exactly like real `tblSubscriptionPlans` rows) is the durable evidence for that path.
- **Docs updated:** DEV_NOTES.md (new "Pricing page" subsection - data-driven contract, fail-safe branch, owner price-edit runbook), README.md, PROJECT_STATUS.md (#25 row), FEATURES.md (FG-020 - public plan-selection page marked BUILT; in-account upgrade/checkout still pending payments, #26).

### Docs / Fixed - Thorough OpenAPI 3.0 Refresh: Full Coverage, Security Schemes+Scopes, Error Catalogue, JSON/XML Examples + Drift Guard (2026-07-10, launch-prep close-out)

Owner's explicit pre-launch close-out request: verify and fix `openapi.json` (`web/CueRCode.net/public_html/api/v1/openapi.json`) until it is a **complete, accurate, drift-free** description of the CURRENT API — cross-checked against the router's route table (`public_html/api/v1/index.php`) and every handler file (`fn_api_generate.php`, `fn_api_bulk.php`, `fn_api_download.php`, `fn_api_types.php`, `fn_api_qrcodes.php`, `fn_api_account.php`, `fn_api_accounts.php`, `fn_api_keys.php`, `fn_auth.php`, `fn_response.php`, `fn_api_auth.php`) via seven independent, parallel adversarial audit passes (one per route group), each citing exact handler `file:line` against the spec's JSON paths.

- **Path/method coverage confirmed complete** - all 25 real `api/v1` router routes already matched a spec path+method 1:1; the 2 additional spec paths (`/auth/{provider}`, `/auth/callback/{provider}`) are the SSO browser-redirect routes, correctly documented as intentionally out of the router's scope (each carries its own `servers` override, tagged `SSO`). **27 paths, unchanged** - a router↔spec diff (both directions) is now empty and permanently enforced by a new test (see below).
- **Missing status codes added**: a new shared `components/responses/ServiceUnavailable` (503) is now declared on every route with a real pre-flight `dbQuery()`-unavailable guard (18 operations across `/generate`, `/preview`, `/bulk-generate`, `/download/{uuid}`, `/types`, 4 `/auth/*` routes, `/save`, `/qrcodes`(+`/{uuid}` x3 methods), 3 `/account/*` routes, all 4 `/keys*` operations); missing `500` responses (`SAVE_FAILED`, `DELETE_FAILED`, `FILE_SAVE_FAILED`/`UPDATE_FAILED`, `AVATAR_SAVE_FAILED`/`AVATAR_REMOVE_FAILED`, `LOOKUP_FAILED`/`HASH_FAILED`, `ERASE_FAILED`, `CREATE_FAILED`, `ROTATE_FAILED`) added to the routes that can genuinely emit them.
- **`/health` false rate-limit-exemption claim corrected**: the spec (both its own description and the top-level `info.description`) previously claimed `/health` is "exempt from rate limiting in practice" - the router applies the identical per-key/per-IP `rateLimit => true` check to `/health` as every other route (no special-case bypass exists). Fixed the prose and added the missing `429`/`X-RateLimit-*` declarations.
- **Master `ErrorResponse.error_code` enum** gained 13 real, previously-undocumented codes: `LOGO_SVG_REJECTED`, `BULK_INVALID_BODY`, `BULK_TEMP_FAILED`, `BULK_ZIP_FAILED`, `BULK_READ_FAILED`, `LOOKUP_ERROR`, `FILE_NOT_FOUND`, `ACCOUNT_MANAGEMENT_FORBIDDEN`, `INVALID_REQUEST`, `CONFIRMATION_REQUIRED`, `INVALID_PASSWORD`, `ALREADY_ERASED`, `ERASE_FAILED`.
- **Customization schema fixes**: `logo_mime` enum was missing `image/jpg` (the handler accepts it); `logo_size_pct`'s description had a stale "clamps to 10-40" claim (the real clamp is 5-40); `pattern`'s description falsely implied `diamond`/`star`/`heart` module shapes exist (the real allowlist is `square`/`round`/`dot` only); `frame_style` gained a caveat that (unlike its sibling enum fields) it has no server-side allowlist enforcement at the request-parsing layer.
- **`BulkGenerateRequest`** gained an explicit `oneOf` requiring `items` or `csv` (the handler 400s `BULK_NO_INPUT` when neither is present - the schema alone didn't express this). **`/bulk-generate`'s `413` response** now models the real `upgrade_url`/`plan_limit` fields (`allOf`, matching the existing `PaymentRequired` pattern) with two distinct examples (`BULK_TOO_MANY_ITEMS` vs. the router-level `PAYLOAD_TOO_LARGE`, which does NOT carry those fields).
- **`/download/{uuid}`** now documents the owner-or-public 404 rule explicitly (a private claimed code owned by someone else returns an IDENTICAL 404 - anti-enumeration by design) with a matching example, plus a `FILE_NOT_FOUND` example.
- **`Conflict` shared component** (409) previously showed only the `VERIFICATION_ALREADY_USED` example for BOTH `/auth/verify-email` and `/auth/reset-password` - a client reading the reset-password docs would see the wrong `error_code`. Added the correct `RESET_TOKEN_ALREADY_USED` example and fixed the first example's message text to match the handler exactly. **`UnprocessableEntity`** gained `logo_svg_rejected` and `weak_password` examples (both real, multi-endpoint 422 codes with previously zero example coverage).
- **Password-policy schemas** (register/reset-password/change-password) now note that `minLength: 8` is a configurable default (`password_min_length` setting), not a hard floor, and that a common-password denylist plus single-repeated-character rejection also apply; two `current_password` fields gained a missing `maxLength: 256`.
- **`AccountDataExportResponse.data.profile`** is now correctly marked `nullable` (a failed lookup leaves it `null` in the real code). **`AccountEraseResponse.data.erased_at`**'s misleading `format: date-time` (implying RFC3339) was removed - the real value (`gmdate('Y-m-d H:i:s')`) is not ISO-8601, unlike the export endpoint's `exported_at`, which genuinely is. **`AccountEraseRequest`** now documents that an SSO-only account (no local password ever set) can never self-erase via this endpoint (a real, previously-undocumented permanent-lockout edge case).
- **GET /keys** field-list prose (in both `info.description` and the path description) was missing `id` from the documented response fields (the schema itself was already correct) - both fixed to list all 9 fields. 3 of 4 `/keys*` routes' `API_KEY_MANAGEMENT_FORBIDDEN` 403 examples were missing (only `POST /keys` had one) - added for consistency.
- **Genuine code bug found and fixed** (discovered by actually driving the consumer pages, not merely reading them): **`public_html/api/docs/index.php`** (the Swagger UI page) had a broken relative path to `bootstrap.php` - `'/../../_includes/bootstrap.php'` (2 levels) resolved to a non-existent `public_html/_includes/bootstrap.php`; the correct path needs 3 levels (matching the sibling two-deep entry points `api/v1/index.php` and `developers/reference/index.php`, both already correct). This fataled the Swagger UI page 100% of the time. Fixed.
- **Structural validity**: `openapi.json` parses as valid JSON with zero duplicate keys (Python `object_pairs_hook` scan) and all 308 `$ref` occurrences resolve (custom JSON-Pointer walker) - `openapi: "3.0.3"`, 27 paths, 44 component schemas, 12 shared component responses, 2 security schemes.
- **Rendering verified live, not just linted**: drove the developer portal's `public_html/developers/reference/index.php` render pipeline (`fn_openapi_render.php`'s actual production helper functions) against the refreshed spec as a standalone script - all 27 paths / 31 operations render with zero PHP errors - and again via a genuinely live `php -S` server against a throwaway local MySQL DB (dropped after use, no credentials file left on disk): `HTTP 200`, 27 paths shown, 31 operation cards rendered, zero PHP warnings/fatals in the output. The Swagger UI page (`api/docs/index.php`, fixed above) was likewise driven live: `HTTP 200`, zero PHP errors, correctly configured to fetch `/api/v1/openapi.json` (a byte-valid, fully `$ref`-resolved OpenAPI 3.0.3 document, the precondition for `swagger-ui-dist@5` to render it without error).
- **Drift guard (new, `tests/test_openapi_render.php`, +33 assertions, was 79 now 112)**: parses the REAL router `$routes` table out of `public_html/api/v1/index.php` (text-level regex, not `include()`) and diffs it against `openapi.json`'s `paths` in BOTH directions, with the 2 SSO paths as the only permitted exemption; diffs `fn_api_keys.php`'s `CUERCODE_API_KEY_SCOPE_ALLOWLIST` constant against the spec's `ApiKeyCreateRequest.scopes.items.enum` and `info.description` prose (must match exactly, 7 entries); confirms both `securitySchemes` are correctly typed/named; spot-checks `429`/`503` declarations on known rate-limited/DB-dependent routes. Also corrected a now-stale assertion (`/health`'s 200 response previously asserted to NOT carry `X-RateLimit-*` headers - now asserts it DOES, matching the corrected spec).
- **Verified**: `php -l` clean on both changed PHP files. `openapi.json` re-validated as well-formed JSON - 27 paths, 308/308 `$ref`s resolved, 0 duplicate keys, router↔spec diff empty in both directions. `php tests/run.php`: **1355/1355 assertions green** (was 1322/1322 - **+33 new**, zero regressions).
- **Docs updated**: DEV_NOTES.md (§Architecture rule 7 expanded with the drift-guard description), README.md, `.claude/HANDOFF.md` (new §25).

### Added - GDPR/CCPA Data-Subject Rights: Account Data Export + Erasure by Anonymization (2026-07-10, #37, epic #52)

Implements the data-subject-rights portion of issue #37 (folded under epic #52): a complete, own-scoped JSON data export and a session-only, password-confirmed, own-account-only account-erasure flow that ANONYMIZES rather than hard-deletes, so financial/audit records (`tblSubscriptions`/`tblPayments`) survive with full referential integrity while personal identifiers are permanently cleared. See DEV_NOTES.md ("Account Erasure: Anonymize Now, Hard-Purge Later") for the full anonymize-vs-hard-purge model and the owner-run purge runbook, and SECURITY.md (new attack-surface §8 + coverage-ledger row) for the complete audit write-up.

- **`GET /api/v1/account/export`** (`_functions/fn_api_account.php` - `handleAccountDataExport()`/`collectAccountExportData()`) - session-only (the SAME F-026 pattern every other `account/*` route enforces: `accountManagementAllowedFor($auth)` refuses an `X-API-Key`-authenticated caller with `403 ACCOUNT_MANAGEMENT_FORBIDDEN` regardless of scope), unconditionally scoped to the caller's OWN `resolveUserIdFromAuth($auth)` userID - there is no field anywhere in this request that could target another account. Returns: profile; saved QR codes (payload + customisation snapshot, NEVER the rendered image blob); sessions (masked identifier + ip/user-agent/times via the existing `listUserSessions()`, NEVER the raw replayable session token); subscriptions + their payment ledger; linked SSO providers (via the existing `listLinkedOAuthProvidersForUser()` - masked subject, NEVER `tokensEncrypted`); and API keys (via the existing `listApiKeysForUser()` - prefix/name/scopes only, NEVER the hash). Sent with `Content-Disposition: attachment; filename="cuercode-data-export.json"`. Rate-limited via the router's existing per-route mechanism.
- **`public_html/account/export/index.php`** (new) - a plain, cookie-only GET companion to the JSON API route (no `X-CSRF-Token` header required - the same justified exception as `account/avatar/`/`account/qr-preview/`: a read has no state-changing side effect for CSRF to protect against, and a plain `<a href>` cannot attach a custom header anyway). Calls the IDENTICAL `collectAccountExportData()` function, so there is exactly one place that decides what an export contains.
- **`POST /api/v1/account/erase`** (`handleAccountErase()`/`eraseUserAccount()`) - session-only (same guard), requires the caller's CURRENT password (`verifyPassword()` - wrong password -> `401 INVALID_PASSWORD`, zero mutation) and an explicit `"confirm": true` in the body (checked BEFORE the password; missing/false -> `400 CONFIRMATION_REQUIRED`, also zero mutation). On success, ONE MySQL transaction: `tblUsers` is ANONYMIZED in place - `email` -> a non-reversible `deleted-<userID>@deleted.invalid` placeholder (`buildErasedAccountEmail()`, RFC 2606 `.invalid` TLD), `displayName` -> `'Deleted user'`, `firstName`/`lastName`/`avatarPath` -> `NULL` (the avatar FILE is also deleted from disk), `passwordHash` -> `NULL` (login becomes permanently impossible), `status` -> `'deleted'`, `erasedAt` -> `NOW()`; ALL sessions revoked; ALL API keys deactivated (soft-revoke, matching `revokeApiKeyForUser()`'s own convention); ALL linked SSO providers unlinked; ALL saved QR codes soft-deleted (the SAME mechanism `DELETE /api/v1/qrcodes/{uuid}` already uses). `tblSubscriptions`/`tblPayments` rows are DELIBERATELY left untouched - they carry no PII beyond the now-anonymized userID FK, and this preserves the pre-existing `ON DELETE RESTRICT` financial-audit-retention posture without a schema change. A double-erase race is guarded (the anonymizing `UPDATE`'s `WHERE` re-checks `status != 'deleted'` in the SAME statement, reporting `409 ALREADY_ERASED` on zero affected rows). Ends the session via `logoutCurrentUser()` on success. The audit-log entry (`account_erased`) is PII-free - only the userID, never the email/name that was just cleared.
- **Schema (`_includes/sql/install.sql`)**: `tblUsers.status` ENUM gained `'deleted'`; new `tblUsers.erasedAt DATETIME NULL` column, documented inline.
- **UI (`public_html/account/index.php`)**: new "Your data" card - a plain "Download my data" link to `/account/export/`, and a "Delete my account" `<form>` requiring (1) the current password, (2) an "I understand this is irreversible" acknowledgement checkbox, and (3) typing the literal word `DELETE` (enforced via HTML5 `pattern="DELETE"` on a `required` input - blocks submission even with JavaScript disabled - AND independently re-checked server-side before `eraseUserAccount()` is ever called). A successful no-JS erasure redirects to `/login/?erased=1`; `public_html/login/index.php` shows a small "Your account has been deleted" confirmation banner on that flag.
- **`privacy.php`**: new Section 11.1 ("Self-Service Access, Export & Erasure") documents the concrete in-account mechanism (and the API endpoints, for developer callers); new Section 7.1 ("Retention After Account Erasure - Anonymization, Not Deletion") documents the anonymize-then-later-purge retention model, with a `[TEMPLATE]`-marked placeholder for the confirmed retention-window length pending counsel review.
- **OpenAPI**: 2 new paths (**27 total**, was 25) - `/account/export` (GET, `CsrfAuth`-only security) and `/account/erase` (POST, `CsrfAuth`-only, documents `CONFIRMATION_REQUIRED`/`INVALID_PASSWORD`/`ACCOUNT_MANAGEMENT_FORBIDDEN`/`ALREADY_ERASED`), plus 9 new component schemas.
- **Tests (`tests/test_account_data.php`, new, 116 assertions, no-DB harness)**: `buildErasedAccountEmail()` pure-function coverage (deterministic, non-reversible, RFC 2606 `.invalid` domain); the two branches of `eraseUserAccount()`/`collectAccountExportData()` reachable with genuinely ZERO database (the `confirm=false` short-circuit runs BEFORE any `dbQuery()`/`getDB()` call; the "DB unavailable" fail-safe paths); source-text regression guards pinning the transaction wrapping, every anonymize/revoke/deactivate/unlink/soft-delete statement, the NEVER-touches-`tblSubscriptions`/`tblPayments` invariant, the NEVER-selects-a-secret-column invariant in the export query, the router wiring (both routes + dispatcher cases), and the OpenAPI `CsrfAuth`-only security declarations. `tests/test_openapi_render.php` updated for the 27-path spec.
- **Live scratch-DB + real-HTTP evidence this session** (`cuercode_scratch_dsr`, dropped after use - NO credentials file ever written, DB/encryption constants defined inline via a `php -S` `auto_prepend_file`; real router + `public_html/account/export/` + the no-JS "Delete my account" form both independently exercised): two genuinely independent accounts, Alice (with a saved QR code and a fully-scoped self-service API key) and Bob (with a saved QR code). **Own-only export proven**: Alice's export never contained Bob's email, his saved-code label, or his QR UUID (grep-confirmed zero matches), and never contained a passwordHash/apiKeyHash/tokensEncrypted/raw session token anywhere. **Session-only proven**: the SAME request via Alice's own fully-scoped `X-API-Key` got `403 ACCOUNT_MANAGEMENT_FORBIDDEN` on BOTH endpoints. **Password-confirmed + confirmation-gated proven, zero mutation on every failure path** (DB-verified): wrong `current_password` -> `401 INVALID_PASSWORD`; missing `confirm` -> `400 CONFIRMATION_REQUIRED`; a request body smuggling `user_id`/`userID`/`target_user` fields pointing at Bob was completely IGNORED - the wrong-password check still ran, and failed, against ALICE's own account (own-account-only proven: no field anywhere can select a different target). **Successful erasure** anonymized EXACTLY Alice's row (`deleted-1@deleted.invalid`, `'Deleted user'`, `passwordHash` NULL, `status='deleted'`, `erasedAt` populated), revoked her ONE session, deactivated her ONE API key, and soft-deleted her ONE saved QR code - Bob's row/session/saved code were verified UNCHANGED throughout, before and after. Re-logging in with Alice's ORIGINAL email+password afterwards failed (`401 INVALID_CREDENTIALS`); the SAME cookie+CSRF token that had JUST succeeded got `401 AUTH_REQUIRED` immediately after (the session was genuinely ended). `tblActivityLog`'s `account_erased`/`account_data_exported` rows carried no email/display name anywhere. The identical own-only-anonymization proof was independently reproduced via the plain-navigable `GET /account/export/` download link (Bob, cookie-only) and the no-JS "Delete my account" form (Bob: a wrong-case typed confirmation phrase was rejected server-side with zero mutation; the correct phrase + acknowledgement + password produced a `302` to `/login/?erased=1` with identical anonymization).
- **Verified**: `php -l` clean on all changed/new PHP files. `openapi.json` re-validated as well-formed JSON (27 paths). `php tests/run.php`: **1322/1322 assertions green** (was 1206/1206 - **+116 new**, zero regressions).
- **Docs updated**: DEV_NOTES.md (new "Account Erasure: Anonymize Now, Hard-Purge Later" section), SECURITY.md (new attack-surface §8 + coverage-ledger row), FEATURES.md (FG-019/FG-026 updated), PROJECT_STATUS.md, `.claude/HANDOFF.md`, `openapi.json`.

### Security / Fixed - Independent OIDC/SSO Security Review Remediation: Unlink TOCTOU Lock + Fail-Closed CSRF + JWK kty/azp/CRLF Hardening (F-027..F-031, 2026-07-10, #55, Epic E2)

An independent security review of the Epic E2 SSO/OIDC client (a DIFFERENT lens than that stage's own self-review - concurrency + spec-conformance, not token/claim/linking correctness) found one Medium finding and four Low defence-in-depth hardenings. All five are fixed in this pass. See SECURITY.md (F-027 through F-031) for the full write-up; summarised here.

- **F-027 (Medium) - `unlinkOAuthProviderForUser()` TOCTOU race, self-lockout:** the "don't remove the last sign-in method" guard (`userHasPasswordSet()` + `countLinkedOAuthProvidersForUser() <= 1`) and the `DELETE` that followed it were two independent statements with no serialisation between them. Two GENUINELY CONCURRENT unlinks of two DIFFERENT providers on a password-less account could both read the guard as "2 linked, passes" before either `DELETE` landed, both succeed, and leave the account with **zero sign-in credentials** - a permanent self-lockout with no recovery path.
  - **`_functions/fn_oauth.php`** - added `acquireOAuthUnlinkLock(int $userID): bool` / `releaseOAuthUnlinkLock(int $userID): void`, a per-user MySQL SESSION advisory lock (`GET_LOCK('cuercode_oauth_unlink:<userID>', 5)` / `RELEASE_LOCK(...)`) - the SAME mechanism as `fn_api_qrcodes.php`'s F-023 save-limit-lock fix, under its OWN lock namespace (`cuercode_oauth_unlink:`, distinct from F-023's `cuercode_save:`) so an in-flight `/save` and an in-flight unlink for the same user never contend with each other. `unlinkOAuthProviderForUser()` now acquires the lock FIRST, runs the guard-check + `DELETE` inside a `try` block, and releases the lock inside a `finally` covering every `return` path (a plain `return` triggers PHP's `finally`, unlike `exit()` - and nothing in this function ever calls `exit()`/`header()`, so no "outcome variable + release-after-the-fact" indirection was needed, unlike the F-023 fix which had to work around `errorResponse()`/`successResponse()`'s internal `exit()`). A `GET_LOCK()` timeout/error fails SAFE - the unlink is refused with a "busy, try again shortly" message rather than proceeding unserialised.
  - **Before/after concurrency proof (throwaway scratch MySQL, dropped after use; no credentials file ever written - constants defined inline in a scratch CLI driver script; genuinely concurrent OS `php` CLI processes, busy-wait-synchronised to a shared start instant - true parallelism, each its own MySQLi connection):** a password-less account with exactly 2 linked providers (`microsoft` + `google`). **BEFORE the fix** (the pre-fix code, `git show HEAD:.../fn_oauth.php`): 5/5 trials of a genuinely-concurrent double-unlink (two DIFFERENT `oauthID`s at once) both returned `success: true`; a direct DB check confirmed **0 linked providers + `passwordHash` still NULL** every single trial - the exact self-lockout the finding describes, reproduced MORE reliably than the review's own 2/15 (the busy-wait synchronisation tightens the race window considerably). **AFTER the fix**: the identical 5/5 trials each produced exactly ONE `success: true` + ONE `success: false` ("You cannot remove your only sign-in method...") - a direct DB check confirmed **exactly 1 linked provider** every single trial; the cap now HOLDS under genuine concurrency. A dedicated fail-safe probe (a separate MySQL session manually holding `cuercode_oauth_unlink:<userID>` for 8s) confirmed a genuine `GET_LOCK()` timeout correctly waits the full 5s `CUERCODE_OAUTH_UNLINK_LOCK_TIMEOUT_SECONDS` and then fails safe with the busy message (measured elapsed ~5.3s), touching zero rows.
- **F-028 (Low) - fail-OPEN CSRF helper:** `public_html/account/index.php`'s `accountPagePostCsrfValid()` returned `true` (CSRF check "passed") when `validateCSRFToken()` was undefined - a fail-OPEN default that, had `fn_csrf.php` somehow failed to load, would have waved through EVERY state-changing no-JS action on the account dashboard with no CSRF check at all. Fixed to fail CLOSED (`if (!function_exists('validateCSRFToken')) { return false; }`), matching `public_html/auth/index.php`'s own equivalent gate, which already failed closed.
- **F-029 (Low) - JWK `kty` not validated as RSA:** `oauthVerifyJwtSignatureRS256()` treated any JWK's `n`/`e` members as an RSA modulus/exponent pair without first checking `kty === 'RSA'`. Fixed - a JWK with `kty` missing, or set to anything other than the string `"RSA"` (e.g. `"EC"`, `"oct"` - a raw HMAC secret, never valid RSA key material), is now rejected with the same generic `ID_TOKEN_KEY_NOT_FOUND` used for "no matching key," BEFORE `n`/`e` are read at all. Defense-in-depth against a mixed/compromised (admin-configured) JWKS.
- **F-030 (Low) - multi-value `aud` without an `azp` check:** per OIDC Core §3.1.3.7 points 4-5, `oauthValidateIdTokenClaims()` now REQUIRES an `azp` (Authorized Party) claim, equal to this app's client_id, whenever `aud` is an array with MORE THAN ONE value - rejected with `ID_TOKEN_INVALID_AUDIENCE` otherwise. A single-string `aud` is unaffected (no `azp` requirement for the common case).
- **F-031 (Low) - CR/LF not explicitly stripped:** `resolveSafeSameSiteRedirect()` now runs `preg_match('/[\x00-\x1F\x7F]/', $rawNext)` FIRST, rejecting (falling back to the safe default) any value containing a CR, LF, or other ASCII control character - independent of whether a `:` co-occurs. Currently non-exploitable via this codebase's two callers (both feed the return value straight into `header('Location: ' . ...)`, and PHP's own `header()` has dropped newline-bearing values since 5.1.2), but that protection lives in a DIFFERENT layer - this closes the gap in the function itself as defence in depth for any future caller.
- **Tests**: `tests/test_oauth.php` gained 39 new assertions (was 96, now 135) - static regression guards pinning the F-027 lock's shape/own-namespace/critical-section wiring (mirroring `test_qrcodes.php`'s F-023 convention: acquire/guard-check/DELETE/finally-release all verified present and correctly ordered via source-text inspection), plus pure-function unit coverage for F-029 (kty="EC"/kty="oct"/missing-kty all rejected; genuine kty="RSA" still verifies), F-030 (multi-aud+correct-azp accepted; multi-aud+no-azp rejected; multi-aud+wrong-azp rejected; single-aud+no-azp still accepted), and F-031 (embedded CRLF/bare LF/bare CR/NUL/other control chars all rejected; an ordinary path still accepted). `tests/test_account_ui.php` gained a new Section 7 (8 new assertions, was 62, now 70) - a static regression guard pinning F-028's fail-closed function body (contains the `!function_exists(...)` branch and `return false;`, never an unconditional `return true;`) plus a parity check confirming `auth/index.php`'s sibling gate.
- **Verified**: `php -l` clean on all 4 changed files (`fn_oauth.php`, `public_html/account/index.php`, `tests/test_oauth.php`, `tests/test_account_ui.php`). `php tests/run.php`: **1204/1204 assertions green** (was 1157/1157 - **+47 new**, zero regressions).
- **Docs updated**: SECURITY.md (F-027 Medium FIXED + F-028/F-029/F-030/F-031 Low FIXED, new findings-table rows + coverage-ledger row + remediation-log row + attack-surface #7 addendum), `.claude/HANDOFF.md`.

### Added - SSO / OIDC Client: Microsoft 365 + Google Sign-In, Conservative Account Linking, SIGNula Behind a Flag (2026-07-10, #55/#19/#20/#28, Epic E2)

Implements PROJECT_ROADMAP.md **Epic E2** ("SIGNula.id SSO sign-in" - re-scoped per the upstream findings documented there: Microsoft 365 + Google ship now as standard OIDC; SIGNula stays behind a flag until it exposes an OIDC IdP surface, SIGNula issue #88). A generic, provider-agnostic authorization-code + PKCE OIDC client - **every provider is INERT by default** and the whole subsystem is fully buildable/testable without touching any real Microsoft/Google tenant.

- **`_functions/fn_oauth.php`** (new, ~1,500 lines) - the OAuth2/OIDC client engine, mirroring `fn_auth.php`'s framework-agnostic, plain-array-return convention:
  - **Provider registry** (`ssoSupportedProviders()`/`ssoProviderConfig()`/`ssoProviderIsUsable()`) driven entirely by `tblSettings` (group `sso`) - a MASTER `sso_enabled` kill-switch (mirrors `email_enabled`) PLUS a per-provider `sso_<provider>_enabled` flag, both required, plus non-empty `client_id`/`client_secret`/`discovery_url`, before any button renders or any flow can start.
  - **`beginAuth($provider, $nextUrl)`** - validates the provider is usable, fetches (+ caches, 24h TTL) the provider's `/.well-known/openid-configuration` discovery document, generates a fresh `state` + `nonce` (both `random_bytes(32)`) and a PKCE `code_verifier`/`code_challenge` (S256, RFC 7636), binds all of it plus the safe post-login destination AND (if the caller is already authenticated) the target user-to-link-onto to the PHP session, and returns the provider's authorize URL.
  - **`completeAuth($provider, $code, $state)`** - verifies `state` (single-use, timing-safe, session-bound - burned on read regardless of outcome), exchanges the code + PKCE verifier for tokens (curl, ≤10s, TLS-verified), then cryptographically verifies the `id_token`: RS256 signature via the provider's JWKS (fetched + cached, hand-rolled ASN.1/DER JWK→PEM conversion, `openssl_verify()` - no Composer, no third-party JWT library) with an explicit alg-confusion defence (rejects `alg: none` and `alg: HS256` outright), then `iss` (exact match), `aud` (== this app's client_id), `exp`/`iat` (60s clock-skew leeway), and `nonce` (== the session-bound value). Optionally corroborates via the userinfo endpoint (best-effort; a `sub` mismatch there IS a hard failure). Returns the verified subject/email/email_verified plus an AES-256-GCM-encrypted (`encryptValue()`) token bundle - never plaintext, never logged.
  - **`decideOAuthAccountLinkAction()`** - THE account-linking decision, as a PURE function (no I/O) mirroring `fn_auth.php`'s `computeLockoutExpiry()` pure/DB-wrapper split - see the SECURITY BAR notes below for the full table and anti-takeover rationale. **`applyOAuthAccountLink()`** is the DB-touching wrapper that looks up current state, runs the decision, and applies the INSERT/UPDATE side effects.
  - **`resolveSafeSameSiteRedirect()`** - the open-redirect-proof allowlist (root-relative paths only; rejects `//host`, `https://host`, `javascript:`, any embedded `:` scheme separator).
  - **Linked-provider management**: `listLinkedOAuthProvidersForUser()`, `unlinkOAuthProviderForUser()` (IDOR-safe - `userID = ?` in the same `DELETE` statement; refuses to remove the account's LAST sign-in credential when no password is set), `userHasPasswordSet()`, `countLinkedOAuthProvidersForUser()`.
- **Schema**: `tblUserOAuth` already existed as an Epic E3 stage 1 schema stub (`install.sql`) with exactly the shape this needed (`userID`, `provider` ENUM incl. `signula`, `providerSubjectID`, `tokensEncrypted`, `linkedAt`, unique `(provider, providerSubjectID)` + `(userID, provider)`) - **no schema changes were required**, only doc-comment updates marking the client code as now BUILT.
- **`seed_data.sql`** - new `sso` settings group (16 rows, all inert): `sso_enabled` (master switch, 0); per provider (`microsoft`, `google`, `signula`) - `_enabled` (0), `_client_id`/`_client_secret` (isSensitive=1, seeded EMPTY), `_discovery_url` (Microsoft/Google seed a stable, public, tenant-agnostic discovery URL; **SIGNula seeds EMPTY on purpose** - it is not yet an OIDC IdP, see PROJECT_ROADMAP.md's Epic E2 upstream findings and SIGNula issue #88 - `ssoProviderIsUsable()` fails closed on the empty URL regardless of its enabled flag), `_scopes` (`openid email profile`).
- **Routes** (browser-redirect, NOT JSON - new `public_html/auth/` directory + `.htaccess` clean-URL rewrites mirroring the existing `api/v1` routing convention):
  - **`public_html/auth/index.php`** (`GET/POST /auth/{provider}`) - anonymous visitors get a plain GET → `beginAuth()` → 302 (standard "Sign in with ..." UX, matching how this pattern works everywhere else on the web - OAuth's own `state` parameter is the CSRF/replay defence for this flow). An ALREADY-authenticated visitor's request is treated as "link an additional provider" and REQUIRES a CSRF-validated POST (the account page's "Link" buttons are themselves POST forms with `csrfField()`) - a bare GET while authenticated instead renders a one-click confirmation page containing that same POST form, so a link is never initiated by a CSRF-token-less request.
  - **`public_html/auth/callback/index.php`** (`GET /auth/callback/{provider}`) - the exact `redirect_uri` every provider is registered with. Handles an IdP-reported error (cancelled consent) with an accessible error page (no `completeAuth()` call); on success, calls `completeAuth()` then `applyOAuthAccountLink()`; on a genuine authentication outcome (`create_new`/`login_existing`) calls `issueUserSession()` (`fn_auth.php`) - the SAME hardened session path every other login uses, including PHP session ID regeneration; a pure "link" outcome leaves the caller's existing session untouched. Redirects to the (re-validated) safe post-login destination.
- **UI**: "Sign in with Microsoft 365" / "Sign in with Google" buttons on `public_html/login/index.php` and `public_html/register/index.php`, rendered ONLY when `ssoProviderIsUsable()` is true for that provider (a fresh install shows none at all). A new "Linked accounts" section on `public_html/account/index.php` - lists linked providers (masked subject, linked-at date), an unlink form per provider (hidden entirely - shown as a "Only sign-in method" badge instead - when it is the account's last credential and no password is set), and a "Link another provider" form per not-yet-linked, usable provider.
- **OpenAPI 3.0.3** (`openapi.json`): 2 new paths (`/auth/{provider}`, `/auth/callback/{provider}` - **25 total**, was 23), a new `SSO` tag, each operation explicitly documented as a BROWSER-REDIRECT route (302s/HTML, never JSON) via a per-path `servers` override (empty `url`) so it renders with its REAL site-root path rather than a misleading `/api/v1/...` prefix - `public_html/developers/reference/index.php` (the live-rendered endpoint-reference page) was updated to honour that same per-path `servers` override instead of hard-coding the `/api/v1/` prefix for every operation.
- **Tests (`tests/test_oauth.php`, new, 96 no-DB/no-network assertions)**: PKCE `code_verifier`/`code_challenge` - including the OFFICIAL RFC 7636 Appendix B worked example as an independent golden vector; state/nonce shape + uniqueness; the redirect allowlist (accepts a relative path, rejects `//evil`, `https://evil`, `javascript:`, an embedded scheme separator, and an over-length path); the FULL account-linking decision table (all 7 branches - new+verified→create, subject-exists→login (even if the CURRENT token reports unverified), unverified→refuse, verified-email-collision→require-manual-link, authenticated-link-brand-new→link, authenticated-link-already-linked-to-self→no-op, authenticated-link-already-linked-elsewhere→refuse); a REAL RS256 signature+claims round trip using an in-process `openssl_pkey_new()` keypair (valid token accepted; bad iss/aud/exp/nonce/signature/alg-confusion(`none`+`HS256`)/malformed/unknown-kid/missing-sub/missing-exp all independently rejected with the correct error code); `oauthConsumePendingState()`'s single-use/replay/provider-mismatch/state-mismatch/expiry behaviour (run in a subprocess, matching `test_core.php`'s own documented technique for exercising a genuine `session_start()` from the CLI test runner); and fail-closed/fail-safe behaviour of every function when `getConfig()`/`dbQuery()` are unavailable (the exact state of this bare harness). `tests/test_openapi_render.php` updated for the 25-path spec.
- **Verified**: `php -l` clean on all 10 new/changed PHP files. `php tests/run.php`: **1157/1157 assertions green** (was 1059/1059 - **+96 new** in `test_oauth.php`, **+2** in `test_openapi_render.php`, zero regressions). `openapi.json` re-validated as well-formed JSON, 25 paths.
- **NOT live-HTTP-verified this session** (no real Microsoft/Google/SIGNula app registration exists - see DEV_NOTES.md for the exact owner runbook to enable one): the full authorize→callback→session round trip against a REAL IdP is deferred to the owner's first live configuration + a scratch-DB/mock-IdP follow-up pass, consistent with this stage's explicit "no real IdP credentials, ever" constraint.
- **Docs updated**: DEV_NOTES.md (new "SSO / OIDC Client (Epic E2)" section - the owner IdP-registration runbook), SECURITY.md (new "SSO / OIDC client" attack-surface entry + the account-linking/redirect/id_token defences), FEATURES.md, README.md, `.claude/HANDOFF.md`, `openapi.json`.

### Security / Fixed - Account Management is Session-Only, Closing an API-Key Scope Bypass (F-026, 2026-07-10, #52/#54)

A privilege/scope-bypass gap: all four own-account-management endpoints (`PATCH /account/profile`, `GET /account/sessions`, `DELETE /account/sessions/{id}`, `POST /account/change-password`) were wired `auth => true, requiredScope => null` in the router with **no additional guard inside the handler** - meaning ANY authenticated API key, even one scoped ONLY for `generate`/`preview` QR operations, could edit the profile/avatar, enumerate every active session, revoke a session out from under the legitimate owner, or drive the change-password flow. This violated least privilege and was inconsistent with this exact file's sibling, `fn_api_keys.php`, whose `apiKeyManagementAllowedFor()` has required an interactive (CSRF/session) caller since Epic E7 stage 1 (#54). API keys exist for programmatic QR operations only - account control belongs to the user's own interactive session/token (a native app manages the account via the user's session, never via a scoped key).

- **`_functions/fn_api_auth.php`** - added the ONE shared primitive both guards now call: **`isInteractiveSessionAuth(array $auth): bool`** (`return isset($auth['method']) && $auth['method'] === 'csrf';`), placed immediately after `apiKeyRequestHasScope()`. Loaded before both `fn_api_account.php` and `fn_api_keys.php` in the router's `$apiFunctionFiles` order, so it is guaranteed to exist by the time either guard runs in production.
- **`_functions/fn_api_account.php`** - added **`accountManagementAllowedFor(array $auth): bool`**, mirroring `fn_api_keys.php`'s `apiKeyManagementAllowedFor()` exactly (delegates to `isInteractiveSessionAuth()` when available, with a `function_exists()`-guarded inline fallback so the file remains independently includable by `tests/test_account_ui.php`, which does not load `fn_api_auth.php`). It is now the FIRST statement in all four handlers - `handleAccountProfilePatch()`, `handleAccountSessionsList()`, `handleAccountSessionDelete()`, `handleAccountChangePassword()` - refusing an `X-API-Key`-authenticated request, regardless of its scopes, with **`403 ACCOUNT_MANAGEMENT_FORBIDDEN`** ("Account management requires an interactive session; API keys cannot manage the account.") before any identity resolution, DB lookup, or mutation is attempted.
- **`_functions/fn_api_keys.php`** - `apiKeyManagementAllowedFor()` now delegates to the same `isInteractiveSessionAuth()` shared primitive (with the identical inline fallback) instead of its own independent copy of the `$auth['method'] === 'csrf'` comparison - the two guards can no longer silently drift apart from one another.
- **`public_html/api/v1/index.php`** - the four account routes keep `'auth' => true, 'requiredScope' => null` (unchanged route-table shape - no `requiredScope` value could correctly express "session only"), but the route-table comment block and the top-of-file docblock now document that every handler additionally enforces session-only auth via `accountManagementAllowedFor()`, mirroring the existing `/keys*` documentation convention.
- **`openapi.json`** - all four `/account/*` operations now declare `"security": [{"CsrfAuth": []}]` only (was `[{"ApiKeyAuth": []}, {"CsrfAuth": []}]`), each gained a documented `403` response (`ACCOUNT_MANAGEMENT_FORBIDDEN`, with a worked example matching the `/keys` `API_KEY_MANAGEMENT_FORBIDDEN` convention), and each operation description now calls out the F-026 session-only requirement. Read-only, cookie-gated image-streaming endpoints (`account/avatar/`, `account/qr-preview/`) are unaffected - they were never JSON-API/scope-gated resources and are out of this fix's scope by design.
- **Tests (`tests/test_account_ui.php`, +38 new assertions, no-DB harness)**: a new Section 5 pins `accountManagementAllowedFor()`'s full truth table (CSRF→allowed, api_key/anonymous/missing-method→denied, case-sensitive comparison, exactly 1 parameter) mirroring `test_api_keys.php`'s existing `apiKeyManagementAllowedFor()` coverage; a new Section 6 is a set of static, source-text-only regression guards proving (a) all four handlers call `accountManagementAllowedFor($auth)` near the top of the function body and reply `ACCOUNT_MANAGEMENT_FORBIDDEN` on failure, (b) both `fn_api_account.php` and `fn_api_keys.php` delegate to the shared `isInteractiveSessionAuth()` primitive (not two independently-maintained copies), and (c) `openapi.json` declares `CsrfAuth`-only security plus a `403` response for all four endpoints. Full suite: **1059/1059 assertions green** (was 1021/1021 - **+38 new**, zero regressions).
- **Scratch-DB + live-HTTP verification this session** (throwaway local MySQL (`cuercode_scratch_f026`) + `php -S` against the real router, both dropped/killed after use - no credentials file left on disk; scratch DB/encryption credentials defined as PHP constants via a `php -S` `auto_prepend_file`): registered + verified (token extracted from `tblEmailQueue`) + logged in one real account, then created ONE fully-scoped self-service API key (all 7 scopes: `generate`, `preview`, `download`, `bulk`, `qrcodes:read`, `qrcodes:write`, `save`) via the session/CSRF-authenticated dashboard flow. **API-key → 403 proof (the core fix)**: with `X-API-Key` set to that fully-scoped key, all four endpoints returned `403 ACCOUNT_MANAGEMENT_FORBIDDEN` - `PATCH /account/profile` (attempted rename to "HACKED BY API KEY"), `GET /account/sessions`, `DELETE /account/sessions/{id}` (against the account's own real, live session id), and `POST /account/change-password` (with the account's genuine current password supplied). A direct database check after all four attempts confirmed **zero side effects**: `displayName` unchanged, the targeted session's `revokedAt` still `NULL`, and `passwordHash` unchanged. **Session/CSRF → 200 proof (still works)**: the IDENTICAL four requests, authenticated instead with the account's own session cookie + `X-CSRF-Token`, all succeeded (`200`) - the profile rename took effect, the sessions list returned correctly, a genuine second session (from a fresh login) was revoked (`revokedAt` populated in the DB), and the password change succeeded (confirmed via a subsequent login: the OLD password was rejected `401 INVALID_CREDENTIALS`, the NEW password logged in successfully). A sanity check confirmed the fix is narrowly scoped: the SAME API key still worked normally against an unrelated scoped endpoint (`POST /generate`, reached validation rather than being blocked by auth) and `GET /keys` still correctly returned its own, pre-existing `403 API_KEY_MANAGEMENT_FORBIDDEN` (unaffected by this change). `php -l` clean on all 5 changed files; `openapi.json` re-validated as well-formed JSON (23 paths, unchanged). `php tests/run.php`: **1059/1059**.
- **Docs updated**: SECURITY.md (new finding **F-026**, FIXED), `.claude/HANDOFF.md`.

### Added - Self-Service API Keys + Per-Key Scope Enforcement (2026-07-10, #54, Epic E7 stage 1)

Implements PROJECT_ROADMAP.md **Epic E7 stage 1** ("API-key lifecycle endpoints + scopes honouring `tblAPIKeys.permissions` JSON") - the FIRST code in this codebase that can actually CREATE a `tblAPIKeys` row (previously only read-validated by `validateAPIKey()`). Also closes the `FG-019`/README.md "self-service API-key management (needs E6)" note carried over from Epic E3 stage 2b - the real dependency was the key-lifecycle work itself, which now ships as its own E7 stage.

- **New self-service key endpoints** (`_functions/fn_api_keys.php`, new; router `public_html/api/v1/index.php`), all own-scoped, mirroring `fn_api_qrcodes.php`'s exact IDOR pattern:
  - **`POST /api/v1/keys`** - create a key: caller-chosen `name` (required, ≤100 chars) + an optional `scopes` array validated against a 7-item allowlist. Enforces the caller's plan `api_keys` cap (`limitFor('api_keys', $userID)` - already seeded per tier: anonymous=0, free=1, pro=5, business=20) with `402 API_KEY_LIMIT_REACHED` at/over the cap. The FULL raw key is generated via the existing `generateAPIKey()`/`hashAPIKey()`/`getAPIKeyPrefix()` (`fn_encryption.php`, unchanged) and returned in `data.api_key` **exactly once** - it is never retrievable again, only its HMAC-SHA256 hash is persisted.
  - **`GET /api/v1/keys`** - list ONLY the caller's own keys (prefix, name, scopes, rate limits, `is_active`, `last_used_at`, `created_at`, `expires_at`) - includes revoked keys (`is_active: false`) for audit visibility, but NEVER the full key or its hash.
  - **`POST /api/v1/keys/{id}/rotate`** - rotate a key the caller OWNS: issues a new secret (returned once, same shape as create) and invalidates the old one in place (same `apiKeyID`, new hash/prefix). The mutating `UPDATE` re-checks `userID = ?` AND `isActive = 1` in the same statement.
  - **`DELETE /api/v1/keys/{id}`** - soft-revoke (`isActive = 0`, mirrors `tblUserSessions.revokedAt`/`tblQRCodes.deletedAt`) a key the caller OWNS.
  - **IDOR posture**: every `{id}` route re-derives the caller's identity server-side (`resolveUserIdFromAuth($auth)`) and checks ownership via the new `apiKeyIsOwnedBy(?int $ownerUserId, ?int $callerUserId): bool` - a pure, 2-parameter predicate deliberately shaped identically to `fn_api_qrcodes.php`'s `qrCodeIsWritableBy()`. Not owned (or does not exist, or already revoked) → `404 NOT_FOUND` everywhere, never `403` (no existence disclosure).
- **Owner/design decision - API keys cannot manage API keys.** Every one of the four routes additionally requires the caller to be CSRF/session-authenticated (`apiKeyManagementAllowedFor($auth)`) - an `X-API-Key`-authenticated request gets `403 API_KEY_MANAGEMENT_FORBIDDEN` regardless of that key's own scopes. **Why:** without this, a compromised low-scope key (e.g. only `generate`) could call `POST /keys` and mint itself a brand-new key with the FULL scope allowlist, self-escalating its own blast radius - the scope-validation logic has no way to cap a newly-requested key's scopes to the calling key's own scopes. See DEV_NOTES.md for the full rationale and the reversibility note.
- **Scope enforcement** (`_functions/fn_api_auth.php`): a 7-scope allowlist - `generate`, `preview`, `download`, `bulk`, `qrcodes:read`, `qrcodes:write`, `save` (`CUERCODE_API_KEY_SCOPE_ALLOWLIST`, `fn_api_keys.php`). `validateAPIKey()` now also `SELECT`s `permissions`/`expiresAt`, decodes the scopes JSON into `$result['scopes']`, and `authenticateAPIRequest()` carries it through. A new `apiKeyRequestHasScope(array $auth, string $requiredScope): bool` helper backs a new router "Scope Enforcement" block (between Authentication and the pre-existing Feature Gate block) that checks a route's new `'requiredScope'` field (a plain string, or an array keyed by HTTP method for a route shared across methods, e.g. `qrcodes/{uuid}`'s GET=`qrcodes:read`/PATCH+DELETE=`qrcodes:write`) - **ONLY** when `$auth['method'] === 'api_key'`; session/CSRF requests are NEVER scope-limited (full user rights), matching the existing `'requiredFeature'` convention of gating only what a route opts into. `requiredScope` is now wired on `/generate` (`generate`), `/preview` (`preview`), `/bulk-generate` (`bulk` - only bites if the caller voluntarily supplies a key on this anonymous-capable route), `/download/{uuid}` (`download`), `/save` (`save`), `/qrcodes` (`qrcodes:read`), and `/qrcodes/{uuid}` (per-method, above). Every other pre-existing route defines it as `null` - zero behaviour change for anonymous/CSRF paths or for keys that already have the scope. A missing scope returns `403 INSUFFICIENT_SCOPE` naming the missing scope in both `message` and a `required_scope` field.
- **Security fix, drive-by (F-025, Low):** `tblAPIKeys.expiresAt` has existed since the original schema but was NEVER checked by `validateAPIKey()` - since the function's `SELECT`/decode logic was already being touched to add scopes, a one-line `expiresAt > NOW()` check was added alongside it (fail-closed - an expired key now returns the same generic invalid-key result as a wrong/inactive one). No key has ever had a non-NULL `expiresAt` in production (nothing could set one before this stage, and self-service creation still does not expose an expiry input), so this closes a latent, not-yet-exploited gap.
- **Account dashboard "API keys" section** (`public_html/account/index.php` + `public_html/assets/js/cuercode-account-dashboard.js`): create-key form (name + scope checkboxes) → the full key is shown **once**, in a `role="alert"` warning box with a copy-to-clipboard button (Clipboard API with an `execCommand` fallback) and an explicit "you won't see this again" message; existing-keys list (prefix, name, scope badges, rate limits, last-used, active/revoked badge, rotate/revoke buttons); a persistent (never silently hidden) upgrade banner at the plan cap. Both the no-JS `<form>` POST fallback (calling the SAME `createApiKeyForUser()`/`rotateApiKeyForUser()`/`revokeApiKeyForUser()`/`listApiKeysForUser()` engine functions the JSON API handlers call) and the JS-enhanced AJAX layer render the one-time secret in the SAME request/response cycle - never via a redirect or query string, which would leak the secret into browser history/referrer/server logs.
- **`fn_api_keys.php`'s engine/handler split** mirrors `fn_api_account.php` exactly: framework-agnostic engine functions (`createApiKeyForUser()`, `rotateApiKeyForUser()`, `revokeApiKeyForUser()`, `listApiKeysForUser()`) returning plain result arrays, reused by BOTH the JSON API handlers and the account page's no-JS form handling - one code path per concern, not two that could drift.
- **OpenAPI 3.0.3** (`openapi.json`): 3 new paths (`/keys`, `/keys/{id}/rotate`, `/keys/{id}` - **23 total**, was 20), a new `API Keys` tag, a new top-level "Self-Service API Keys & Scopes" description section (the scope model, the owner/design decision, the one-time-secret semantics), a new `INSUFFICIENT_SCOPE`-documenting `InsufficientScope` shared response wired onto every scope-gated operation, an `api_key_limit` example added to the shared `PaymentRequired` response, `requiredScope` noted in each gated endpoint's own description, and 4 new schemas (`ApiKeyCreateRequest`, `ApiKeySecretResponse`, `ApiKeyInfo`, `ApiKeysListResponse`) plus an extended `ErrorResponse.error_code` catalogue (`INSUFFICIENT_SCOPE`, `API_KEY_MANAGEMENT_FORBIDDEN`, `API_KEY_LIMIT_REACHED`, `INVALID_SCOPE`, `CREATE_FAILED`, `ROTATE_FAILED`).
- **Tests (`tests/test_api_keys.php`, new, 108 no-DB assertions)**: `apiKeyIsOwnedBy()`'s full IDOR truth table, `apiKeyManagementAllowedFor()`'s CSRF-only guard, `validateApiKeyNameInput()`/`validateApiKeyScopesInput()` (incl. the required-vs-fail-closed-by-omission distinction, case/whitespace normalisation, de-duplication, and "any unknown scope rejects the whole request"), the scope allowlist + label helper, `resolveClampedApiKeyRateLimits()`'s no-`limitFor()` fallback, and static source-text regression guards (the CSRF-only guard runs first in every HTTP handler; `fetchApiKeyRowById()`/`listApiKeysForUser()` never `SELECT` the hash column; `rotateApiKeyForUser()`/`revokeApiKeyForUser()` re-check ownership + `isActive` in the mutating statement itself; the router's scope-enforcement wiring exists for every gated route). `tests/test_openapi_render.php` updated for the 23-path spec. Full suite: **1021/1021 assertions green** (910 pre-existing + 108 new + 3 openapi path assertions).
- **Scratch-DB + live-HTTP verification this session** (throwaway local MySQL + `php -S`, both torn down afterward - no credentials file left on disk; two independently-registered accounts A (free tier) and B (free tier)): register → verify (token extracted from `tblEmailQueue`) → login → `POST /keys` (A creates a `generate`-scoped key, 201, full key returned) → a SECOND `POST /keys` for A returns `402 API_KEY_LIMIT_REACHED` (free tier cap = 1) → `GET /keys` never leaks `api_key`/hash fields → B creates a `qrcodes:read`-scoped key (201). **Cross-account IDOR proof**: B's `POST /keys/{A's id}/rotate` and `DELETE /keys/{A's id}` both return `404` (never `403`/`200`), with A's key confirmed `isActive = 1` (unaffected) in the database afterward. **Scope-enforcement proof**: A's `generate`-only key gets `403 INSUFFICIENT_SCOPE` on `GET /qrcodes` (needs `qrcodes:read`) but `200` on `POST /generate`; B's `qrcodes:read`-only key is the exact mirror image (`200` on `GET /qrcodes`, `403 INSUFFICIENT_SCOPE` on `POST /generate`). **Key-management-is-CSRF-only proof**: A's OWN key, used as `X-API-Key` on `GET /keys`, gets `403 API_KEY_MANAGEMENT_FORBIDDEN`. **Rotate proof**: A rotates their key (200, new secret returned); the OLD raw key is rejected `401` on its very next use; the NEW key works immediately. **Revoke proof**: B revokes their key (200); the revoked key is rejected `401`; revoking it again returns `404` (idempotent). **F-025 proof**: a key's `expiresAt` set to yesterday via direct SQL is rejected `401`, restored to `NULL` re-enables it. Account dashboard page (`GET /account/`) rendered zero PHP warnings/errors/deprecations with the new "API keys" section showing the live "1 / 1 active" badge and the created key. `php -l`/`node --check`: all changed/new files clean. `php tests/run.php`: 1021/1021. `openapi.json`: valid, 23 paths.
- **Docs updated**: DEV_NOTES.md (new "Self-Service API Keys & Scope Enforcement" section - the scope taxonomy, the CSRF-only design decision and its rationale, the F-025 fix, the accepted-risk note on the plan-cap's plain COUNT-then-INSERT vs. `POST /save`'s advisory-lock fix), SECURITY.md (F-025 finding + a new Remediation log row for this stage's IDOR + scope-enforcement audit), FEATURES.md (FG-019 updated - self-service API-key management is now BUILT, no longer "needs E6"), README.md (new "Self-Service API Keys & Scopes" section; the E3 stage 2b "not yet built" note corrected).

### Security / Fixed - SVG Logo Screening Parity on the Base64 API Path (2026-07-10, #52, F-024)

Closes the companion gap F-024 flagged (and left "queue"d, out of scope at the time) in its own CSP-hardening pass: the multipart `$_FILES` logo-upload path screened SVG content for active/script vectors before accepting it, but the JSON API's base64 `data:image/svg+xml;base64,...` logo path enforced ONLY the F-005 size/pixel caps - an unscreened malicious SVG logo could reach the generated QR's own SVG output verbatim via `overlayLogoOnSVG()` (which embeds the logo's raw bytes as a nested `<image href="data:image/svg+xml;base64,...">`). Chose **screening-with-parity** over a blanket SVG ban, so SVG logos remain usable via the API.

- **`_functions/fn_validation.php`** - extracted the dangerous-pattern SVG check previously hard-coded inline inside `validateImageUpload()` into a new SHARED, pure, unit-testable helper: **`screenSvgLogoContent(string $svgContent): array`**. `validateImageUpload()`'s SVG branch now calls it instead of its own inline pattern loop (behaviour for legitimate SVGs unchanged). The rule set is a SUPERSET of the original 5 patterns (`<script`, `on*=`, `javascript:`, `data:`, `<foreignObject`) - it additionally screens `vbscript:` URIs, `<!DOCTYPE`/`<!ENTITY` declarations (XXE / "billion laughs"), CSS `@import`/`expression()`, SMIL `<animate>`/`<set>` elements retargeting an event-handler attribute via `attributeName="on..."` (bypasses a naive static `on*=` scan), and any `href`/`xlink:href` value that is not a same-document `#fragment` reference (blocks `<use>`/`<image>` pulling in externally-hosted content).
- **`_functions/fn_qr_logo.php`** - `saveBase64LogoToTemp()` now calls the SAME `screenSvgLogoContent()` immediately after the existing F-005 decoded-byte cap and BEFORE any disk I/O, so a rejected malicious SVG never touches the filesystem. Runs whenever the declared MIME sub-type is `svg+xml` OR the decoded bytes sniff as `<svg` regardless of declared MIME (a mislabelled sub-type cannot bypass the screen). Raster logos (PNG/JPG/GIF/WEBP) are completely unaffected. If `fn_validation.php` is somehow not loaded, the base64 path now FAILS CLOSED for SVG rather than silently accepting unscreened content. Two new pure helpers were added for the API layer: `screenBase64LogoDataUri(string $dataUri): ?string` (no-disk-I/O pre-check) and `rejectUnsafeBase64SvgLogo(array $customization): ?string` (checks both `customization['logo_data']` and `customization['logo']`, since a client may supply the data URI directly as either field).
- **`_functions/fn_api_generate.php`** (`handleGenerate()`, `handlePreview()`) and **`_functions/fn_api_qrcodes.php`** (the `PATCH /qrcodes/{uuid}` handler) - all three now call `rejectUnsafeBase64SvgLogo()` BEFORE `validateCustomization()` and return a distinct, actionable **`HTTP 422 LOGO_SVG_REJECTED`** when an unsafe SVG logo is supplied, instead of the request silently succeeding with the logo quietly dropped (the pre-existing behaviour when `saveBase64LogoToTemp()` alone returns `null`).
- **New test file `tests/test_qr_logo.php`** (48 new assertions) - proves: `screenSvgLogoContent()` accepts a clean SVG and independently rejects each of the 13 vectors above (one isolated fixture per vector); `saveBase64LogoToTemp()` now rejects a malicious base64 SVG logo (confirmed no temp file is written) while still accepting a clean base64 SVG (byte-for-byte round-trip verified) and an unrelated genuine raster (PNG) logo unchanged; `screenBase64LogoDataUri()`/`rejectUnsafeBase64SvgLogo()` correctly flag a malicious logo via either `logo_data` or `logo`; and static regression guards pin that both intake paths call the SAME shared helper and that all three API call sites are wired to `LOGO_SVG_REJECTED`/422 BEFORE `validateCustomization()`.
- **Verified**: `php -l` clean on all 4 changed production files. `php tests/run.php`: **910/910 assertions green** (was 862/862 - **+48 new**, zero regressions).
- SECURITY.md F-024 updated to mark this companion gap **FIXED** (was "flagged for owner triage - queue").

### Security / Fixed - Sandbox Inline SVG Serving with CSP on qr-preview + Download (2026-07-10, #52, F-024)

Small, focused defence-in-depth hardening. Public saved QR codes are viewable cross-user, and `public_html/account/qr-preview/index.php` streams a saved code's SVG file `Content-Disposition: inline` as `image/svg+xml` for the account library's `<img>` thumbnail — meaning any SVG that ever slipped past the logo-upload screening could execute script in an inline view (stored-XSS on a public code). SECURITY.md F-024 has the full write-up; summary below.

- **`public_html/account/qr-preview/index.php`** - the inline (non-`?download=1`) branch now emits `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox` whenever the response is `image/svg+xml`. The `sandbox` directive (no allow-tokens) blocks script execution, forms, popups, and top-navigation while the image itself still renders. PNG/JPG/GIF/WEBP/PDF are untouched - they are inert and get no CSP.
- **`_functions/fn_api_download.php`** - audited `handleDownload()` (`GET /api/v1/download/{uuid}`): it ALWAYS sets `Content-Disposition: attachment` for every format including SVG - there is no inline-serving code path in this handler, so no CSP change was needed. A confirming comment now documents this so a future inline-preview addition doesn't silently reopen the gap.
- **`public_html/account/avatar/index.php`** - reviewed, left as-is (its extension map excludes `svg`, falling through to `application/octet-stream`, which browsers download rather than render); a one-line comment now pins this deliberate difference.
- **Verified live**: scratch local MySQL DB + `php -S`, both created and torn down for this check (no credentials file left on disk) - `GET qr-preview/?uuid=...` (inline) returns the CSP header above; the same UUID with `&download=1` does not, and returns `Content-Disposition: attachment` instead. `php -l` clean on all 3 touched files. `php tests/run.php`: **862/862 assertions green** (unaffected by this change - no test coverage gap introduced or claimed).
- **Companion audit finding, NOT fixed in this pass (flagged for owner triage, see F-024 for the full analysis)**: `fn_qr_logo.php`'s `overlayLogoOnSVG()` embeds a logo's RAW file bytes (base64'd into a nested `<image href="data:image/svg+xml;base64,...">`) into SVG-format QR output - it is not rasterised. The multipart file-upload logo intake path is screened for dangerous SVG content (`fn_validation.php` `validateImageUpload()`), but the JSON API's base64 `customization.logo_data` intake path (`fn_qr_logo.php` `saveBase64LogoToTemp()`) is NOT - it only enforces the F-005 size/pixel caps. This means a raw, unscreened SVG logo can reach the SVG QR output via that one specific path - a genuine, not purely theoretical, gap in the "primary control" this CSP hardening treats as authoritative. Recommended follow-up (out of scope here): apply the same dangerous-pattern screen (or a proper sanitiser) inside `saveBase64LogoToTemp()` for the `svg` case.

### Added - Account UI: Register/Login/Verify/Reset, Account Dashboard, Saved Library, Sessions, Navbar Indicator (2026-07-10, #52/#12/#14/#23/#24, Epic E3 stage 2b)

Implements PROJECT_ROADMAP.md **Epic E3 stage 5** ("UI: register/login/account/library + navbar indicator (§11.4)") - the browser UI over the already-built, already-security-reviewed accounts (stage 1) and saved-codes (stage 2a) APIs. Every page follows the established progressive-enhancement convention (`public_html/index.php`'s own no-JS-fallback pattern): a real `<form method="POST">` handled server-side by calling the SAME framework-agnostic engine functions (`fn_auth.php`) the JSON API calls into, plus a JS-enhanced AJAX layer that calls the JSON API directly with the `X-CSRF-Token` header for a no-reload experience. **Deliberately deferred** (per the parent epic's staging, unchanged from stage 2a's own scope note): organisations UI (stage 6), WebAuthn (stage 7), admin dashboard (stage 8), GDPR export/erasure (#37), self-service API-key management (needs E6).

- **New pages** (all reuse `_includes/header.php`/`footer.php`, dark/light + colourblind aware, WCAG 2.1 AA, zero `<table>` layout elements):
  - **`public_html/register/index.php`** - email/password/confirm + display name, live client-side password-strength hint (UX only - `validatePasswordPolicy()` remains the sole authority server-side), the IDENTICAL anti-enumeration generic success message `registerUser()` already returns.
  - **`public_html/login/index.php`** - generic error messaging (no enumeration - `loginUser()`'s own contract), "forgot password?" link, an allowlisted `?next=` redirect (`resolveSafeNextUrl()` - rejects `//host`, a leading `/\`, and anything containing a `:` scheme separator; falls back to `/account/`).
  - **`public_html/verify-email/index.php`** - reads `?token=` but does NOT auto-consume it on GET: requires an explicit confirm-button POST, specifically to survive corporate mail-gateway/antivirus link PREFETCHING (a passive GET-scan would otherwise silently burn the single-use token before the real recipient ever clicks it).
  - **`public_html/forgot-password/index.php`** + **`public_html/reset-password/index.php`** - the former ALWAYS renders the identical "if that account exists..." message (matches `requestPasswordReset()`'s contract exactly); the latter needs no prefetch guard (a passive GET carries no new-password body, so `resetPasswordWithToken()` can never fire from a scan alone).
  - **`public_html/account/index.php`** - the dashboard (redirects anonymous visitors to `/login/?next=/account/`, the UI-appropriate analogue of `requireAuth()`): **Profile** (display name + avatar upload/remove, §11.4 priority chain), **Saved codes** (paginated grid, preview thumbnail, download, delete, plan-usage badge, a persistent - never silently hidden - upgrade banner at cap), **Security** (change password, active-sessions list with per-session revoke + "sign out everywhere").
  - **`public_html/account/avatar/index.php`** and **`public_html/account/qr-preview/index.php`** (new, both read-only, session-cookie-gated, deliberately OUTSIDE the JSON API router) - stream the CALLER'S OWN avatar / an owned-or-public saved code's image as a plain `<img src>`/download link. Neither can attach an `X-CSRF-Token` header, and neither needs one: a GET-only read of already-own-or-public content has no state-changing side effect for CSRF to protect against. Both containment-check the resolved file path (`realpath()` + `str_starts_with()`) against their upload base directory before streaming, and both 404 identically for "does not exist" vs. "not yours" (no disclosure).
- **Avatar priority chain (ProjectBrief §11.4) - `resolveAvatarUrl()` (new, `fn_auth.php`)**: local custom upload → MS365/Google SSO (Epic E2, not built - unreachable tier, documented) → Gravatar (`md5(trim(strtolower(email)))`, `d=404` so a caller can `onerror`-fallback rather than showing Gravatar's own generic default) → local default placeholder (`assets/img/branding/avatar-default.svg`, new). Gravatar is fetched by the BROWSER directly (`<img src>`) - the server never makes an outbound network call, consistent with this codebase's existing "no outbound call on a hot request path" posture.
  - **Avatar upload/storage - `_functions/fn_api_account.php` (new)**: `storeUserAvatarFile()`/`deleteUserAvatarFiles()` write to `_uploads/avatars/{userID}.{ext}` (deterministic, never caller-named). Upload intake REUSES the already-validated image path per this stage's scope instruction - `decodeAndValidateAvatarBase64()` wraps `saveBase64LogoToTemp()` (the existing QR-logo base64 decoder) for the AJAX path, `validateAvatarFileUpload()` wraps `validateImageUpload()` (the existing `$_FILES` validator) for the no-JS path - but avatars EXPLICITLY REJECT `image/svg+xml` on top of both, unlike the general logo pipeline: an uploaded SVG avatar is later served back through `account/avatar/index.php` with `Content-Type: image/svg+xml`, and a direct navigation to that URL (not inside an `<img>`) renders it as a full document, executing any embedded `<script>`/event-handler - a self-stored-XSS foothold this stage closes by simply not allowing the file type for this one surface.
- **Three new own-account-scoped API endpoints** (`_functions/fn_api_account.php`, router `public_html/api/v1/index.php`) - every one resolves identity from `resolveUserIdFromAuth($auth)` only, operates exclusively on the caller's own rows, and reports a not-owned/not-found target as `404` (never `403`), matching the stage 2a IDOR convention exactly:
  - **`PATCH /api/v1/account/profile`** - display name and/or avatar (upload or `remove_avatar`).
  - **`GET /api/v1/account/sessions`** + **`DELETE /api/v1/account/sessions/{id}`** - lists/revokes ONLY `WHERE userID = ?` rows; the revoke's `UPDATE ... WHERE sessionID = ? AND userID = ? AND revokedAt IS NULL` re-checks ownership in the SAME statement as the mutation (no separate SELECT-then-trust check). Session IDs returned to the client are masked for on-screen display (`maskTokenForDisplay()`, mirrors the existing `footer.php` debug-panel convention) while the raw ID (needed for the DELETE route) remains available - the raw ID itself is not usable as a standalone bearer credential anywhere in this codebase (only `$_SESSION`-referenced), so its exposure to the account's own owner carries no privilege-escalation value.
  - **`POST /api/v1/account/change-password`** - re-verifies `current_password` server-side (never trusts an existing session alone for this high-value action) before hashing+storing `new_password`, then revokes every OTHER active session (the CURRENT one is preserved so the caller is not immediately logged out of the device they used).
- **Navbar user indicator (`_includes/header.php`)**: replaces the Phase-1 placeholder with an avatar+name Bootstrap dropdown (Account / Saved codes / Sign out) when `currentUser()` resolves, or Sign in/Sign up links when anonymous - keyboard-accessible via the same `data-bs-toggle="dropdown"` pattern the existing colourblind-palette picker already uses.
- **Generator "Save to my account" wiring (`public_html/index.php` + `assets/js/cuercode-generator.js`)**: a new button beside "Download", disabled (not hidden) until a preview exists, mirroring `#btn-download`'s own gating. Anonymous visitors are redirected to `/login/?next=...` (never a silent no-op); a logged-in click calls `POST /generate` (fresh `uuid` - preview generation never persists a row) then `POST /save`. A `402` plan-limit response renders a persistent, `role="alert"` upgrade panel (never silently hidden) rather than only a transient toast.
  - **🐛 Incidental fix, found while wiring this feature**: `handleDownload()`'s and the live-preview success handler's calls to `downloadFile()`/`showPreviewImage()` were passing the WHOLE `/generate`/`/preview` response `data` object (`{uuid, image, ...}`) where a bare base64 string was expected (`data.image`) - both paths silently rendered/downloaded a broken `[object Object]` payload. Corrected to `response.data.image` in both call sites (pre-existing bug, unrelated to this stage's scope, caught because this stage touches the same button row).
  - **🐛 Bug found + fixed during this stage's OWN scratch-DB verification**: `_includes/bootstrap.php` did not load `fn_email.php` globally (only the API router's own file list did) - `register/index.php`'s and `forgot-password/index.php`'s no-JS `<form>` POST handlers call `registerUser()`/`requestPasswordReset()` directly, and both silently skip `queueEmail()` when it is undefined (fail-open, by design) - so the no-JS registration path created the account but NEVER queued a verification email. Fixed by adding `fn_email.php` to bootstrap.php's global function-file list (harmless no-op re-include from the router's own list; confirmed no top-level DB/network calls at file-load time).
- **`resolveAvatarUrl()`'s `maskTokenForDisplay()` sibling bug, caught by this stage's OWN new unit tests**: a `visibleSuffix` clamped to `0` (e.g. from a negative caller input) previously appended the ENTIRE original token back via PHP's `substr($token, -0)` footgun (`-0 == 0`, and `substr($str, 0)` returns the whole string) - fully defeating the masking for that edge case. Fixed with an explicit `=== 0` branch; regression-pinned in `tests/test_account_ui.php`.
- **`_includes/bootstrap.php`**: `fn_password.php`, `fn_email.php`, `fn_auth.php`, and `fn_features.php` are now loaded GLOBALLY (every page, not just the API router) so the navbar indicator, the account dashboard, and every new page's no-JS fallback can call `currentUser()`/`resolveAvatarUrl()`/`queueEmail()`/`limitFor()` without each page repeating its own require-file boilerplate. `currentUser()` itself now also SELECTs and returns `avatarPath` (additive - no existing caller's destructuring breaks).
- **OpenAPI 3.0.3** (`openapi.json`): 4 new paths (`/account/profile`, `/account/sessions`, `/account/sessions/{id}`, `/account/change-password` - 20 total, was 16), a new `Account` tag, 4 new schemas (`AccountProfileUpdateRequest`/`AccountChangePasswordRequest`/`SessionInfo`/`AccountSessionsListResponse`), and an extended `ErrorResponse.error_code` catalogue (`INVALID_AVATAR`, `AVATAR_SAVE_FAILED`, `AVATAR_REMOVE_FAILED`, `INVALID_CURRENT_PASSWORD`, `LOOKUP_FAILED`).
- **Tests (`tests/test_account_ui.php`, new, 24 assertions, no-DB harness)**: `resolveAvatarUrl()`'s full priority-chain truth table (custom path set/whitespace-only/absent; Gravatar hash+size-clamping; default-placeholder fallback), `maskTokenForDisplay()` (incl. the `-0` footgun regression above), `decodeAndValidateAvatarBase64()` (malformed data URI, explicit SVG rejection, and a genuine 1×1 PNG decode round-trip via the reused `saveBase64LogoToTemp()`), plus static source-text regression guards (own-scope `WHERE sessionID = ? AND userID = ?` pinned, no SVG in the avatar extension allowlist, no raw-variable SQL interpolation). `tests/test_openapi_render.php` updated for the 20-path spec. Full suite: **862/862 assertions green** (834 pre-existing + 4 new path-list assertions + 24 new).
- **Scratch-DB + live-HTTP verification this session** (throwaway local MySQL + `php -S` against the real router/pages, both torn down afterward - no credentials file left on disk): installed `install.sql`+`seed_data.sql` cleanly; drove the FULL lifecycle over real HTTP for both the AJAX-JSON path and the no-JS `<form>` path independently - register → (queued verification token extracted from `tblEmailQueue`, confirming the bootstrap.php fix above) → verify (+ replay → `409 VERIFICATION_ALREADY_USED`) → login → account dashboard render → generate+save → list (+ SSR library render with the "N / 25 saved" badge) → avatar upload (base64, confirmed on disk + re-served correctly via `account/avatar/`) → SVG avatar upload rejected (`422 INVALID_AVATAR`) → change-password (wrong current password → `401 INVALID_CURRENT_PASSWORD`; correct → success, old password now rejected, new password works) → own-session revoke (API + no-JS form, both correctly log the caller out) → delete saved code (API + no-JS form) → forgot/reset-password (full no-JS round trip, new password confirmed live) → sign-out-everywhere (no-JS form). **Cross-account IDOR proof**: a second real account's authenticated attempts to `DELETE` the first account's saved code AND to `DELETE` the first account's own session both returned `404` (never `403`), with the database confirming ZERO effect on either target row. **Plan-limit proof**: temporarily set the free plan's `saved_codes` limit to 0 via one SQL statement - the account page's upgrade banner rendered, and `POST /save` returned `402 SAVED_CODES_LIMIT_REACHED` with `plan_limit: 0` + `upgrade_url: /pricing` (limit restored afterward). **Open-redirect proof**: `/login/?next=` values of `//evil.com`, `https://evil.com`, and `javascript:alert(1)` all fell back to the safe default rather than being honoured.
- **Owner/design decisions made this stage (see DEV_NOTES.md for the full rationale)**: avatar storage mirrors the existing `_uploads/qrcodes/` non-web-directory-plus-streaming-endpoint pattern (not a direct public_html link) for consistency with this codebase's established user-content security posture; "sign out everywhere" is a full-page redirect in BOTH the no-JS and JS-enhanced paths (no AJAX benefit, so none was built); self-serve API-key management remains explicitly deferred to E6 (unchanged from stage 2a's own note).

### Security / Fixed - Close saved_codes TOCTOU Race — Per-User Advisory Lock on Save-Limit Check+Claim (2026-07-10, #52/#53, F-023)

An independent IDOR/concurrency review of the saved-codes API (Epic E3 stage 2a, see the "Added" entry immediately below) found one HIGH finding: `POST /save`'s `saved_codes` plan-limit enforcement was a non-atomic check-then-act (TOCTOU) race. `web/CueRCode.net/_functions/fn_api_qrcodes.php` and `tests/test_qrcodes.php` changed; `openapi.json` gained a `SAVE_LOCK_BUSY` error code + a `429` example on `/save`.

- **F-023 (High, FIXED) - `saved_codes` plan-limit TOCTOU race**: `handleSaveQRCode()`'s live `COUNT(*)` check against the caller's plan limit and the claim `UPDATE` that followed it were two independent statements with no serialisation between them. N truly-concurrent `POST /save` requests for N DIFFERENT unclaimed UUIDs from the SAME user could each pass the count check before any claim landed, blowing straight past the account's plan cap - well within the existing per-key rate limit, so rate limiting alone did not mitigate it. The pre-existing `UPDATE ... WHERE (userID IS NULL OR userID = ?)` guard only ever stopped two requests racing for the SAME `qrID` - it did nothing when the `qrID`s differed, which is exactly what the exploit used.
- **Fix - per-user MySQL advisory lock, not a transaction + `SELECT ... FOR UPDATE`**: the count-check and the claim `UPDATE` are now serialised, per caller, by a MySQL SESSION advisory lock - `acquireSaveLimitLock()`/`releaseSaveLimitLock()` (new), wrapping `SELECT GET_LOCK('cuercode_save:<userID>', 5)` / `SELECT RELEASE_LOCK(...)`. A transaction + `SELECT ... FOR UPDATE` would NOT have closed this gap: the code being claimed is, at SELECT time, owned by NOBODY (`userID IS NULL`), so there is no row yet "belonging" to this user's future claim for row-level locking to lock against - a phantom-row problem. `GET_LOCK()`/`RELEASE_LOCK()` are connection-scoped in MySQL, and `getDB()` (`_includes/db_connect.php`) is a per-request cached-connection singleton, so the lock, the count-check, and the claim `UPDATE` all run on the SAME `mysqli` connection by construction - confirmed by code inspection, not merely assumed. A `GET_LOCK()` timeout or error (0/NULL) FAILS SAFE: the request is rejected with `429 SAVE_LOCK_BUSY` + a `Retry-After` header rather than proceeding unserialised, which would silently reopen the exact race the fix exists to close. The lock is released inside a `finally` block covering EVERY exit path - normal completion, any caught exception, and a belt-and-braces outer catch - never skipped. This required restructuring `handleSaveQRCode()`'s critical section to populate an `$outcome` descriptor rather than calling `errorResponse()`/`successResponse()` directly: both of those functions call `exit()` internally, and a standalone PHP repro run this session confirmed PHP's `finally` block does NOT execute past an `exit()` call (only a normal `return` or a thrown exception triggers it) - so neither function may run from inside the locked section, or the lock could be left held on that path. Only a genuinely NEW claim acquires the lock; an already-owned code being re-saved has no plan-limit check to race, so that path is unaffected.
- **RE-PROOF - live scratch-DB + MULTIPLE independent `php -S` OS processes (true parallelism)**: reproduced the reviewer's exact setup - a throwaway scratch MySQL database (dropped after use; DB/encryption credentials defined as PHP constants via a `php -S` `auto_prepend_file`, never written to a credentials file), the REAL router (`public_html/api/v1/index.php`) served by 5-8 INDEPENDENT `php -S` processes (a single dev-server instance serialises requests and would have falsely looked safe - PHP's built-in server does not handle concurrent requests within one process), and a plan-capped (`saved_codes: 2`) test account. **BEFORE the fix** (the pre-fix code checked out from `git show HEAD` into a separate scratch tree): 5 truly-concurrent `POST /save` calls for 5 DIFFERENT unclaimed UUIDs all returned `201` - a direct DB count confirmed **5 saved codes for a cap-2 account** (2.5x over cap). **AFTER the fix**: the identical 5-way burst against the SAME cap-2 user produced exactly **2×`201` + 3×`402 SAVED_CODES_LIMIT_REACHED`** - a direct DB count confirmed **exactly 2** saved codes; an 8-way burst (8 independent OS processes) reproduced the identical result (2/8 succeeded, DB count 2). A dedicated fail-safe probe manually held the per-user lock from a SEPARATE MySQL session for 8 seconds and confirmed a genuine `GET_LOCK()` timeout correctly returned `429 SAVE_LOCK_BUSY` with `Retry-After: 2` after waiting the full 5-second timeout, touching zero database rows. Serial save→delete→save (a soft-deleted code frees a slot, and the freed slot is genuinely reusable) and the `-1` (unlimited, `business` plan) case were both re-verified working correctly and unaffected by the fix (3/3 concurrent saves succeeded for the unlimited-plan account, no cap applied). Scratch database and all `php -S` processes were torn down after use.
- **Tests**: `tests/test_qrcodes.php` gained 20 new static, source-text regression-guard assertions (Section 8) - a genuine concurrent race cannot be asserted in this dependency-free, single-process, no-DB harness (same limitation this file's docblock already documents for every other DB-touching handler), so this instead pins: `acquireSaveLimitLock()`/`releaseSaveLimitLock()`'s exact signatures, that the lock is a real `GET_LOCK()`/`RELEASE_LOCK()` call (not a stub), that it is scoped PER-USER (not per-qrID or global - the property that actually closes the race), and - the critical invariant - that no `errorResponse()`/`successResponse()` call exists between acquiring and releasing the lock in `handleSaveQRCode()`. Full suite: **834/834 assertions green** (was 814/814 - +20 new).
- **Verification**: `php -l` clean on all changed/new files; `openapi.json` re-validated as well-formed JSON (16 paths, unchanged) with a new `SAVE_LOCK_BUSY` error code documented and a `save_lock_busy` example added to `/save`'s `429` response (alongside the pre-existing router-level `RATE_LIMIT_EXCEEDED` example, since both now share that status code on this endpoint).
- **Not touched**: no schema change (the lower-blast-radius advisory-lock approach was chosen over the alternative atomic-counter-column design the task offered, specifically to avoid a schema migration and a drift-prone counter that would need decrement-on-soft-delete bookkeeping). GitHub issues were not touched, per this task's explicit "do not touch GitHub issues" instruction.
- **Commits**: made directly on `launch-prep/2026-07-10` (same branch as the prior #47/#48/#49/#50/#29/#52/#53 sessions). Work is commit-only per the task directive; the conductor pushes.

### Added - Saved-Codes API: /save + /qrcodes CRUD with Ownership/IDOR Enforcement + Plan Limits (2026-07-10, #52/#24, Epic E3 stage 2a)

Implements PROJECT_ROADMAP.md **Epic E3 stage 4** ("API: /save, GET/PATCH/DELETE /qrcodes — with ownership checks + IDOR test pack") - the app's **first ownership-scoped resource surface**. Everything a user can save/list/edit/delete now goes through re-derived, per-request ownership checks against the caller's server-side session/API-key identity; no client-supplied identifier is ever trusted. **Deliberately deferred this stage** (per the parent epic's staging): account UI pages (stage 5), self-service API-key management UI (needs E6, gated on E3), organisations (stage 6), admin dashboard (stage 8), GDPR export/erasure (#37).

- **Schema (`install.sql`, `tblQRCodes`):** two new columns - `qrLabel VARCHAR(150) NULL` (caller-supplied nickname) and `deletedAt DATETIME NULL` (soft-delete marker) - plus a new composite index `idx_qr_user_active (userID, deletedAt)`. Every saved-codes query in the new code filters `deletedAt IS NULL`, so a deleted row disappears from list/get/patch/delete/download AND stops counting against the caller's `saved_codes` plan limit, while remaining on disk/in the DB for audit purposes (see the soft-delete design decision below). `isPublic` (already existed, previously unused) is now load-bearing.
- **`_functions/fn_api_qrcodes.php` (new)** - the saved-codes engine + HTTP handlers:
  - **`POST /api/v1/save`** (`handleSaveQRCode()`) - claims a previously-generated code (by `uuid`) into the caller's account, or updates label/visibility if already owned. Enforces `limitFor('saved_codes', $userID)` (-1 = unlimited; seeded `anonymous=0/free=25/pro=500/business=-1`) via a live `COUNT(*) WHERE userID=? AND deletedAt IS NULL` check, ONLY for a genuinely new claim (re-saving an already-owned code never consumes a slot) - over-cap returns `402 SAVED_CODES_LIMIT_REACHED` with `upgrade_url`+`plan_limit`. A code already claimed by a DIFFERENT user is reported as `404` (never `409`/`403`) - blocks claim-hijacking without disclosing the UUID belongs to somebody else. The atomic `UPDATE ... WHERE qrID = ? AND (userID IS NULL OR userID = ?)` plus a post-update re-SELECT close the two-concurrent-claims race.
  - **`GET /api/v1/qrcodes`** (`handleListQRCodes()`) - lists ONLY `WHERE userID = ?` (never widened to public/other-user rows), paginated (`page`/`per_page`, capped at 100 via `clampPaginationParams()`), optional `type` filter.
  - **`GET/PATCH/DELETE /api/v1/qrcodes/{uuid}`** - one router entry (the router matches by pattern, not pattern+method; see below), dispatched by `handleQrCodeItem()` reading `$_SERVER['REQUEST_METHOD']`. GET allowed if owner OR `isPublic`; PATCH/DELETE require TRUE ownership (`isPublic` never grants write) - all three re-fetch the row (`fetchQrCodeRowByUuid()`) and check ownership FRESH, every request, before any read/mutate/delete. Not-owned-and-not-public → `404` (never `403`), everywhere.
  - **PATCH regeneration**: when `customization` is supplied, the merged (stored ∪ patch) customisation is validated (`buildCustomizationFromRequest()`/`validateCustomization()`/`applyAccessiblePreset()` - same functions `/generate` uses) and the image is re-rendered in place from the code's EXISTING payload (`regenerateQrOutputForPatch()`, mirroring `generateQRCode()`'s render/logo/frame steps) - the `uuid`/`download_url` never change. `qrOptions`/`qrOutputFormat`/`qrFilePath`/`qrFileSize` are updated; a stale file at the old path (format change) is cleaned up best-effort. Scope trim: the E5/#49 accessible/tactile/Avery PDF composition step is NOT re-applied on PATCH (documented in the function's own docblock) - use `/generate`+`/save` for those layouts.
  - **The three ownership predicates - `qrCodeIsReadableBy()`/`qrCodeIsWritableBy()`/`qrCodeIsDownloadableBy()`** - are the ENTIRE access-control decision surface for this stage: every route (including the hardened `/download/{uuid}` below) calls exactly one of them, so there is a single, auditable, unit-tested source of truth rather than five inline ownership checks that could drift. `qrCodeIsDownloadableBy()` deliberately treats an UNCLAIMED code (`userID IS NULL` - never passed through `/save`) as downloadable by any authenticated caller, preserving the pre-existing anonymous generate→download flow (nobody's saved-library privacy is at stake for a code nobody has claimed).
- **`_functions/fn_api_download.php` - ownership hardening (ADDRESSES THE PRE-EXISTING GAP flagged in SECURITY.md's E3 stage 1 coverage row: "IDOR audit still owed once the next stage ships ownership-scoped routes"):** `handleDownload()` now takes the router's `$auth` context and, for a code that HAS been claimed (`userID IS NOT NULL`), only serves it to the owner or when `isPublic=1` - otherwise `404` (identical to an unknown UUID, never `403`). An unclaimed code is unaffected (still downloadable by any authenticated caller, as before this stage - see `qrCodeIsDownloadableBy()` above). The route's own `auth => true` router-level requirement is UNCHANGED.
- **Router (`public_html/api/v1/index.php`):** three new route-table entries (`save` POST, `qrcodes` GET, `qrcodes/{uuid}` GET+PATCH+DELETE - all `auth => true`, `rateLimit => true`), `fn_api_qrcodes.php` added to the loader list, `Access-Control-Allow-Methods` extended to include `PATCH, DELETE` (was `GET, POST, OPTIONS` only - the same static header in `public_html/api/v1/.htaccess` updated too, so Apache's `mod_headers` directive can't silently override the PHP-emitted value with a stale list).
- **OpenAPI 3.0.3** (`openapi.json`): 3 new paths (`/save`, `/qrcodes`, `/qrcodes/{uuid}` - 16 total, was 13), a new `Saved Codes` tag, 9 new schemas (`SaveRequest`/`SaveResponse`/`QrCodeSummary`/`QrCodeListResponse`/`QrCodeDetailResponse`/`PatchQrCodeRequest`/`PatchQrCodeResponse`), a new reusable `PaymentRequired` (402) response component, and an extended `ErrorResponse.error_code` catalogue (`INVALID_UUID`, `INVALID_LABEL`, `NO_FIELDS`, `SAVED_CODES_LIMIT_REACHED`, `SAVE_CONFLICT`, `SAVE_FAILED`, `LIST_FAILED`, `UPDATE_FAILED`, `DELETE_FAILED`, `REGENERATION_FAILED`, `FILE_SAVE_FAILED`, `ACCESSIBLE_CONTRAST_TOO_LOW`).
- **Owner/design decisions made this stage (see DEV_NOTES.md for the full rationale):**
  - **Soft delete** (`deletedAt`), not hard delete - matches this codebase's existing reversible-state convention (`tblUserSessions.revokedAt`, `tblEmailVerifications`/`tblPasswordResets.usedAt`); preserves an audit trail and a future undo path at the accepted cost of the row/file persisting until a later retention job (not built this stage) reaps it.
  - **Public-code policy**: `is_public` defaults to `false` on a new claim (opt-in, not opt-out); it grants READ (GET + download) to any authenticated caller but NEVER write - `qrCodeIsWritableBy()` has no `isPublic` parameter at all, a signature-level guarantee pinned by a `ReflectionFunction` regression test.
- **Tests (`tests/test_qrcodes.php`, new, 63 assertions, no-DB harness):** exhaustive truth-table coverage of all three ownership predicates (the entire IDOR-enforcement surface, independent of the live pack below), `isValidQrUuid()` (incl. a SQL-injection-shaped rejection case), `validateQrLabelInput()` (absent-vs-explicit-null distinction, trim/blank-clears, exact-length-boundary, multi-byte/emoji character counting, non-string rejection), `sanitizeQrTypeFilter()`, and `clampPaginationParams()` (zero/negative/non-numeric/over-cap inputs). `tests/test_openapi_render.php` updated for the 16-path spec. Full suite: **814/814 assertions green** (751 pre-existing + 63 new; the pre-existing count also includes 3 new `test_openapi_render.php` path-list assertions from this stage).
- **Scratch-DB + live-HTTP IDOR pack this session (throwaway local MySQL, dropped after use; scratch credentials as PHP constants only - no credentials file ever written to disk):** installed `install.sql`+`seed_data.sql` (0 errors, confirming the new `qrLabel`/`deletedAt` columns + index), provisioned 3 real accounts (A, B, and a rate/limit-test account C with a synthetic `saved_codes: 2` plan via one SQL statement - zero code needed), started PHP's built-in server against the REAL router, and drove 32/32 checks with `curl` and `X-API-Key` auth:
  - **Cross-user IDOR (the core assertion):** B's `GET`/`PATCH`/`DELETE`/`download` of A's PRIVATE saved code → **404 all four**; A's own label/content verified UNCHANGED after B's attempts. A performing the identical four operations on its OWN code → 200s throughout, and the PATCH-renamed label was independently re-read to confirm it genuinely took effect (not a false-positive 200).
  - **Public-code cross-user read, owner-only write:** B `GET`+`download` A's PUBLIC code → 200/200; B `PATCH`/`DELETE` the SAME public code → 404/404 (write stayed owner-only despite public read access).
  - **Unclaimed-code regression check:** B downloads A's never-saved (unclaimed) code → 200 (no owner to violate - proves no regression to the pre-stage generate→download flow); B `GET /qrcodes/{that uuid}` → 404 (correctly absent from anyone's saved library).
  - **Claim-hijack guard:** B's `POST /save` targeting A's already-owned public uuid → 404 (not 409/200 - B cannot "adopt" A's code).
  - **List scoping:** A's `GET /qrcodes` never contained B's uuid.
  - **Pagination:** `?page=1&per_page=2` returned exactly 2 items; `pagination.total` matched A's true saved (non-deleted) count.
  - **Plan limit:** C saved 2 codes (201, 201) at a synthetic 2-code cap, then a 3rd → 402 `SAVED_CODES_LIMIT_REACHED` with `upgrade_url: /pricing` and `plan_limit: 2`.
  - **Input validation over real HTTP:** a 151-char label → 400; a malformed `uuid` on `/save` and `/qrcodes/{uuid}` → 400; a PATCH with zero updatable fields → 400.
  - **Functional spot-checks (not IDOR, but proving the feature actually works):** a `PATCH .../customization` with `format: svg` genuinely regenerated the image (verified the new `.svg` file's actual bytes, the old `.png` file was cleaned up, `qrOptions` reflected the new `fg_color`); DELETing one of C's 2 codes then generating+saving a new one succeeded (201) - proving DELETE genuinely frees a `saved_codes` slot. Scratch database, PHP server, and all generated `_uploads/qrcodes/` test files torn down/removed afterward.
- **IDOR self-assessment**: every single-object route (GET/PATCH/DELETE `/qrcodes/{uuid}`, the claim-or-update branch of `/save`, and the hardened `/download/{uuid}`) re-derives the caller's identity from `resolveUserIdFromAuth($auth)` (never a client-supplied field) and re-fetches the target row in the SAME request before any read/mutate/delete/stream - there is no cached/trusted prior-request state anywhere in this file. Every not-owned-and-not-public outcome is `404`, never `403`, closing the existence-disclosure/enumeration gap explicitly called out as a mandatory gate in SECURITY.md's E3 stage 1 coverage row.

### Added - Extensible Data-Driven Premium Tier Framework & Feature Gating (2026-07-10, #53, #25, Epic E4 framework stage)

Implements PROJECT_ROADMAP.md **Epic E4**'s FRAMEWORK stage - schema + the gating engine + one real feature wired to it. **OWNER REQUIREMENT satisfied by design:** plans, feature assignments, limits, and price points live entirely in `tblSubscriptionPlans` JSON columns (admin-editable), so adding a tier, moving a feature between tiers, or changing a price needs ZERO code changes. **Deliberately deferred this stage (scaffolded/documented, not built):** PayPal Subscriptions API integration (owner-gated on PayPal business credentials), the plan-management UI, and the admin plan editor (needs the E3 admin stage) - see DEV_NOTES.md "Deferred: PayPal Subscriptions webhook".

- **Schema (`install.sql`, tables 19-21):** `tblSubscriptionPlans(planID, planKey UNIQUE, planName, description, priceMonthly, priceYearly, currency, featuresJSON, limitsJSON, isActive, sortOrder, ...)` - the single source of truth for every tier; `tblSubscriptions(subscriptionID, userID|orgID, planID, status ENUM(active,trialing,past_due,cancelled,expired), currentPeriodStart/End, provider, providerSubscriptionRef, ...)` - links a user OR an org to a plan; `tblPayments(paymentID, subscriptionID, provider, providerTxnRef UNIQUE, amount, currency, status, rawWebhookJSON, ...)` - schema only this stage, for the deferred PayPal webhook, `providerTxnRef` UNIQUE for idempotent webhook processing. All InnoDB/utf8mb4, FK-constrained, indexed on the lookup paths `fn_features.php` actually uses.
- **Seed (`seed_data.sql`):** four plan rows - `anonymous`/`free`/`pro`/`business` - with `featuresJSON` (`expiry_scheduling`, `password_protected_qr`, `sso`, `organisations`, `webhooks`, `csv_export`) and `limitsJSON` (`saved_codes`, `bulk_batch_size`, `dynamic_codes`, `api_keys`, `analytics_days`, `api_rate_limit_per_min`, `api_rate_limit_per_day`, `-1` = unlimited) per PROJECT_ROADMAP.md's tier matrix. Plus two new `billing` settings (`billing_upgrade_url` default `/pricing`, `billing_past_due_downgrade_plan_key` default `free`) - gating BEHAVIOUR knobs, admin-editable, separate from the plan catalogue itself. **⚠️ Prices (`4.99`/`49.99` Pro, `19.99`/`199.99` Business, currency `GBP`) are PLACEHOLDER example values** - pure config, an owner decision, changeable via a single `UPDATE` with zero code impact.
- **`_functions/fn_features.php` (new, the gating engine):** `planForUser(?int $userID)`/`planForOrg(?int $orgID)` resolve the caller's subscription → plan (decoded `featuresJSON`/`limitsJSON`), request-cached like `fn_config.php`'s `getConfig()`; no user/no subscription → `anonymous`; logged-in with no qualifying subscription → `free` (an explicit, flagged owner decision - see DEV_NOTES.md). `featureEnabled(string $featureKey, ?int $userID)`/`limitFor(string $limitKey, ?int $userID)` are PURELY GENERIC array-key lookups against the resolved plan - **zero per-feature/per-tier branches anywhere in this file** (proven by a static source-text regression guard in `tests/test_features.php`) - an unrecognised key fails CLOSED (denied/`0`), never fails open. `past_due` semantics: `planForUser()`/`planForOrg()` still report the subscriber's REAL plan for display, but `featureEnabled()`/`limitFor()` transparently downgrade to the `billing_past_due_downgrade_plan_key` plan (default `free`) for gating - existing gated objects are never touched (nothing in this codebase deletes/hides them), only new-creation checks see the more restrictive plan. `requireFeatureOr402(string $featureKey, ?int $userID)` returns a structured denial (`httpCode`, `errorCode`, `message`, `feature`, `upgradeUrl`) rather than exiting, so callers decide how to surface it. `resolveUserIdFromAuth(array $auth)` maps the API router's auth context (session/CSRF user via `currentUser()`, or an API key's owning user via `tblAPIKeys.userID`) to a gating subject. `syncApiKeyLimitsForUser(int $userID)` pushes a plan's `api_rate_limit_per_min`/`per_day` onto `tblAPIKeys.rateLimitPerMin`/`PerDay` (the columns `checkRateLimit()` actually enforces - no new rate-limit code path needed); `onSubscriptionPlanChanged(int $subscriptionID)` is the (fully implemented) stub caller the deferred PayPal webhook / future admin plan editor will invoke on a plan change.
- **Wired gate: `bulk_batch_size` (`fn_api_bulk.php`).** Removed the old fixed `getBulkMaxItems()`/`api_bulk_max_items` global setting entirely (replaced, not layered) - `handleBulkGenerate()` now computes its cap via `limitFor('bulk_batch_size', resolveUserIdFromAuth($auth))`. Anonymous callers get the `anonymous` plan's seeded 25; a logged-in user or API key resolves their own plan. The `413 BULK_TOO_MANY_ITEMS` response gained an `upgrade_url` + `plan_limit` field via a new additive 4th parameter on `errorResponse()` (`fn_response.php`, `array $extraData = []`, merged into the JSON payload - fully backward compatible, every existing 3-arg call site unaffected). `openapi.json` updated (2 description strings) to describe the plan-based cap instead of the removed global setting.
- **Router scaffold (`public_html/api/v1/index.php`):** every route gained a `'requiredFeature' => null` field, plus a fully-wired (but currently inert, since every value is `null`) "Feature Gate" dispatch block that calls `requireFeatureOr402()` the moment a future route sets this to a real `featuresJSON` key - adding a gated route later is then a one-line route-table change, no router-logic edits. `fn_features.php` added to the router's `$apiFunctionFiles` load list.
- **Tests:** `tests/test_features.php`, 47 new assertions (no-DB harness, mirroring `test_auth.php`'s convention) - the fail-safe plan shape, the five-op per-request cache, `planForUser()`/`planForOrg()`'s fail-safe fallback-key distinction (anonymous vs free) when the database is unreachable, `featureEnabled()`/`limitFor()`'s fail-closed generic lookups, `requireFeatureOr402()`'s structured denial shape, `resolveUserIdFromAuth()` across every auth-method shape, and a STATIC regression guard proving `fn_features.php`'s source never quotes `'pro'`/`'business'` as literals anywhere (the extensibility property, pinned structurally). `tests/test_bulk.php`'s two `getBulkMaxItems()`-specific assertions were removed (the function no longer exists) - net **748/748 assertions green** (703 pre-existing − 2 removed + 47 new).
- **Scratch-DB + live-HTTP verification this session (throwaway local MySQL, dropped after use, no credentials file ever written to disk):** installed `install.sql`+`seed_data.sql` end-to-end (0 errors, 21 tables, 4 seeded plans); drove the real `fn_features.php` chain directly - 41/41 checks (anonymous/free/pro/business resolution, `past_due` downgrading `webhooks`→false and `bulk_batch_size` 500→50 while the RAW plan still reports `pro`, `requireFeatureOr402()`'s 402 payload, `resolveUserIdFromAuth()` against a real `tblAPIKeys` row, `syncApiKeyLimitsForUser()`/`onSubscriptionPlanChanged()` actually updating `tblAPIKeys.rateLimitPerMin`/`PerDay` from 120/20000 (pro) to 600/100000 (business) after a live plan change, a **synthetic 5th "enterprise" plan** inserted via one SQL statement proving zero-code-change extensibility, fail-closed defaults for unrecognised keys, and the `tblOrganisations.subscriptionTier` legacy bridge). Then started PHP's built-in server against the REAL router (`public_html/api/v1/index.php`) and drove real `POST /api/v1/bulk-generate` calls with `curl`: anonymous 26 items → `413` (`plan_limit: 25`, `upgrade_url: /pricing`); anonymous 24 → `200 application/zip`; a `free`-plan API key 51 items → `413` (`plan_limit: 50`); 49 → `200`; a `past_due` (`pro`-plan) API key 51 items → `413` (`plan_limit: 50` - the LIVE past_due downgrade, not the subscriber's real 500 pro limit); 49 → `200`; a `business`-plan key 2001 items → `413` (`plan_limit: 2000`); the synthetic `enterprise`-plan key (created via SQL only, no code) 2001 items → `200 application/zip`, **a real 2,002-file ZIP (2,001 QR images + manifest.txt) generated end-to-end** - proving the "add a tier with zero code" property over real HTTP, not just in isolation. Scratch database and PHP server both torn down afterward.
- **Owner decisions flagged (config, not code):** logged-in-but-unsubscribed defaults to `free` (not `anonymous`) - alternative behaviour is a one-line change to the fallback key, not a redesign; currency (`GBP`) and the exact Pro/Business price points are placeholder seed values pending an owner decision; the `past_due` downgrade target (`free`) is itself a `billing_past_due_downgrade_plan_key` setting, changeable without code.
- **Not built this stage (explicitly deferred, scaffolded/documented only):** PayPal Subscriptions REST integration + webhook listener (`public_html/api/v1/webhooks/paypal/` - path decided, signature verification + idempotency via `tblPayments.providerTxnRef` UNIQUE documented in DEV_NOTES.md, owner-gated on PayPal business credentials), the plan-selection/upgrade UI, and the admin plan editor (needs Epic E3's admin stage).

### Security / Fixed - Independent Auth Security Review: Register Timing Side-Channel, Error-Log PII, Session-ID Masking (2026-07-10, #52, E3 stage 1)

An independent security review of the just-shipped Epic E3 stage 1 auth engine (see the entry immediately below) found one High and two Low findings, plus one dead-code item, all fixed in this pass. `web/CueRCode.net/_functions/fn_auth.php`, `web/CueRCode.net/_functions/fn_error_handler.php`, `web/CueRCode.net/_functions/fn_api_accounts.php`, `web/CueRCode.net/_functions/fn_api_auth.php`, and `tests/test_auth.php` changed.

- **F-021 (High) - `registerUser()` response-timing side-channel (email enumeration)**: the "email already exists" branch returned immediately after a sub-millisecond indexed SELECT, while ONLY the "new email" branch ran `hashPassword()` (Argon2id, ~80-90ms at the F-013 cost parameters, 64 MiB / 4 iterations / 2 threads) - an easily-automatable, real-HTTP-measurable timing gap let an attacker enumerate registered emails even though the response BODY was already identical between the two branches (the F-013/E3-stage-1 anti-enumeration design's intent was defeated by TIMING alone). Fixed in `fn_auth.php` `registerUser()`: `hashPassword()` now runs UNCONDITIONALLY, before the existence-check SELECT, and the pre-computed hash is reused for the INSERT on the "new email" path - both branches now pay the identical Argon2id cost before either can return. **Live scratch-DB measurement** (throwaway local MySQL 9.6, dropped after use, credentials pre-defined as PHP constants - no credentials file ever written to disk): loaded the REAL `fn_password.php`/`fn_auth.php`/`db_connect.php` against the scratch DB and timed 40-60 trials per branch, twice independently. BEFORE: existing-email mean 0.42-0.59ms vs. new-email mean 81.6-89.7ms (gap **81-89ms**, effect size **9.75x-39.4x** pooled stdev). AFTER: existing-email mean 79.7-88.7ms vs. new-email mean 82.4-89.1ms (gap **0.46-2.68ms**, effect size **0.02x-0.79x** pooled stdev) - the gap collapsed from a trivially-observable 10-40-stdev signal to sub-1-stdev noise. Closes SECURITY.md F-021 (new finding, marked FIXED).
- **Finding 2 (Low) - PII in error log on duplicate-registration race**: the same function's INSERT-catch block previously logged the caught exception's `getMessage()` verbatim via `logError()`; for a MySQL unique-constraint violation on `tblUsers.email` that message is literally `"Duplicate entry '<email>' for key ..."`, putting the plaintext registrant email into `tblErrorLog`. Fixed by classifying the duplicate-key case (`\mysqli_sql_exception` with MySQL errno 1062, or a wrapped `RuntimeException` embedding the same "Duplicate entry" wording) and logging a GENERIC title/detail ("Registration insert conflict (duplicate email)") instead - never the raw driver text for this specific failure mode; any other, non-duplicate-key insert failure still logs its real message. **Verified with a genuine concurrent race**: two real child PHP processes, busy-wait-synchronised to a shared target timestamp via `proc_open`, both called the production `registerUser()` for the identical brand-new email - 5/5 attempts produced exactly one `tblUsers` row and zero PII in `tblErrorLog` (only the new generic wording). A direct probe of the identical INSERT statement (pre-existing the row, then re-running the exact same query) independently confirmed the raw driver message DOES contain the plaintext email (`mysqli_sql_exception`, code 1062, `"Duplicate entry '<email>' for key 'tblusers.idx_user_email'"`), proving both the pre-fix exposure and the fix's effectiveness. Amends SECURITY.md F-008.
- **Finding 3 (Low, defense-in-depth) - session id in `tblErrorLog`**: `fn_error_handler.php`'s `logError()` previously stored the raw `session_id()` return value verbatim in the `sessionID` column - `tblErrorLog` is a lower-privilege, longer-retention audit table than the session store itself, so this was a broader exposure than the footer's own session-id display (SECURITY.md F-019, already masked to last-8-chars for DISPLAY). Fixed by storing `substr(hash('sha256', $rawSessionID), 0, 16)` instead - never any raw characters, since this is AT-REST storage rather than a same-session view. **Verified live**: started a real PHP session with a known raw id, forced an error through the production `logError()`, and confirmed the resulting `tblErrorLog` row's `sessionID` column equals the expected masked hash exactly (not the raw id, not any substring of it). Amends SECURITY.md F-019.
- **Cleanup (Low) - dead code**: removed the unreachable `$_POST['csrf_token']` fallback from both `requireCsrfOrApiKey()` (`fn_api_accounts.php`) and `authenticateAPIRequest()` (`fn_api_auth.php`). The router (`public_html/api/v1/index.php`) mandates `Content-Type: application/json` on every non-empty POST body and rejects anything else with 415 BEFORE either function runs (F-009); PHP only auto-populates `$_POST` for `application/x-www-form-urlencoded`/`multipart/form-data` bodies, so a genuine form POST can never reach either function with a populated `$_POST`. Replaced with an explanatory comment in both files rather than silently deleting the historical context. The existing 403-vs-401 status-code convention was intentionally left unchanged (deferred to a later, deliberate pass per this review's scope).
- **Regression coverage**: added a new Section 7 to `tests/test_auth.php` (13 new assertions, static source-text checks, no DB/execution) that pins: `hashPassword()` is called before the existence-check SELECT in `registerUser()` (F-021 guard); the pre-fix unconditional-raw-message `logError()` call is gone and the new `mysqli_sql_exception`/generic-title classification is present (Finding 2 guard); the pre-fix raw `$sessionID = session_id();` assignment is gone and the masked-hash form is present (Finding 3 guard); and the `isset($_POST['csrf_token'])` read is gone from both `fn_api_accounts.php` and `fn_api_auth.php` (cleanup guard). Full suite: **703/703 assertions green** (690 pre-existing + 13 new). `php -l` clean on all four changed production files plus `tests/test_auth.php`.
- **Scope note**: this is a follow-up independent review pass over the Epic E3 stage 1 auth engine shipped in the entry below (#52) - no schema changes, no new routes, no behaviour change to any response body/status/header (verified identical across before/after for the timing fix specifically). `.claude/HANDOFF.md` §13 records this pass.

### Added - User Accounts Foundation: Argon2id Auth, Sessions, Email Verify/Reset, Auth API (2026-07-10, #52/#11/#12/#14/#15, Epic E3 stage 1)

- **Schema (`install.sql`)**: `tblUsers` redesigned from the Phase-1 stub into the real E3 account table - `email` (UNIQUE, normalised lowercase), `emailVerifiedAt`, `passwordHash` (Argon2id, nullable for a future SSO-only account), `displayName`/`firstName`/`lastName`/`avatarPath`, `orgID`/`roleID` (unchanged quick-lookup columns), a new `status` ENUM(`active`/`suspended`/`pending`) replacing the old `isActive`/`isVerified` boolean pair, and `failedLoginCount`/`lockedUntil` for lockout. Seven new tables (12-18): `tblUserSessions` (database-backed, independently-revocable session tokens), `tblPasswordResets`/`tblEmailVerifications` (single-use, expiring, SHA-256-hashed tokens), `tblUserOAuth` (Epic E2 schema stub), `tblWebAuthnCredentials` (G-006 schema stub), `tblOrganisationMembers`/`tblInvitations` (Epic E3 organisations-stage schema stub). All InnoDB `utf8mb4_unicode_ci` with proper FKs/indexes; 18 tables total (was 11). App is not yet deployed (no live DB), so the schema was extended directly in `install.sql` rather than a separate migration file.
- **Per-record encryption salt (F-006/G-010/DS-7)**: `tblSettings` gained an `encryptionSalt BINARY(16) NULL` column. `fn_encryption.php`'s `encryptValue()`/`decryptValue()` were redesigned - every call that does not supply an explicit salt now generates a FRESH, cryptographically random 16-byte salt **per call**, embeds it (length-prefixed, so any explicit salt length still round-trips) directly in the returned ciphertext blob, and derives an independent AES key via HKDF from that salt - replacing the previous design where every encrypted value across the whole database shared one global `ENCRYPTION_SALT` constant. `decryptValue()` is now fully self-describing (reads the embedded salt; a `$salt` argument is accepted only for signature back-compat and is not used for derivation). An optional 4th by-reference `$usedSaltOut` parameter lets a caller capture the generated salt; `fn_config.php`'s `setConfig()` uses this to additionally mirror it into the new `tblSettings.encryptionSalt` column for DBA-visible auditability that per-record salting is genuinely unique per row (proven in the scratch-DB e2e pass below - two sensitive settings produced two different 16-byte salts and two different ciphertexts). Closes F-006/G-010/DS-7.
- **`_functions/fn_password.php`** (new): the sole sanctioned password-hashing surface - `hashPassword()`/`verifyPassword()`/`passwordNeedsRehash()` using `PASSWORD_ARGON2ID` (memory_cost 65536 KiB, time_cost 4, threads 2, per F-013), `validatePasswordPolicy()` (configurable min-length via `security.password_min_length`, a 256-char max, single-repeated-character rejection, and a small offline common/breached-password denylist - no external HaveIBeenPwned network call on the auth hot path), and `cuercodeDummyPasswordHash()` (a precomputed, never-matching Argon2id hash used for login timing-safety, below). Closes F-013.
- **`_functions/fn_auth.php`** (new, the auth engine - framework-agnostic, no HTTP/session-shaping): `registerUser()` (email+password validation upstream, Argon2id hash, pending account, single-use 24h verification token, queued verification email - anti-enumeration: an already-registered email returns the IDENTICAL response as a new one, no duplicate row, no re-sent email), `verifyEmailToken()` (atomic claim + activation, 400 invalid/expired vs. 409 already-used), `loginUser()` (timing-safe via `password_verify()` against a fixed dummy hash when no account row exists, lockout via `failedLoginCount`/`lockedUntil` driven by `security.max_login_attempts`/`security.lockout_duration`, transparent Argon2id rehash on stale cost params, session issuance - EVERY failure path, wrong password/no-such-account/locked/pending/suspended, returns the IDENTICAL generic 401), `logoutCurrentUser()`/`currentUser()`/`requireAuth()` (session guard helpers, reusable by the deferred `/save`+`/qrcodes` stage), `requestPasswordReset()` (always-identical 200 response regardless of account existence), `resetPasswordWithToken()` (atomic claim, revokes ALL existing sessions for the account on success). Session hardening: `issueUserSession()` both inserts a `tblUserSessions` row AND calls `session_regenerate_id(true)` on login (session-fixation defence) - two independent mechanisms, one database-revocable, one PHP-session-level.
- **`_functions/fn_api_accounts.php`** (new, HTTP handler layer): `handleAuthRegister()`/`handleAuthLogin()`/`handleAuthLogout()`/`handleAuthVerifyEmail()`/`handleAuthRequestPasswordReset()`/`handleAuthResetPassword()` - field presence/length/type validation, then delegate to the fn_auth.php engine. `requireCsrfOrApiKey()` enforces the same `X-CSRF-Token`/`X-API-Key` primitives the router already uses elsewhere, but replies **403** (not the router's blanket 401) for a missing/invalid credential - the semantically correct code, per `fn_csrf.php`'s own documented convention.
- **API routes** (`public_html/api/v1/index.php`): `POST /api/v1/auth/register|login|logout|verify-email|request-password-reset|reset-password`, all registered with `auth => false` (each handler does its own CSRF-or-API-key check for the 403 above) and `rateLimit => true` (reuses the existing `tblAPIRateLog`/`checkRateLimit()` per-IP/per-key mechanism - "Rate-limit login + register + reset-request using the existing pattern"). Status codes: 201 register (always identical shape), 200 login/logout/verify/reset success, 400 bad input or invalid/expired token, 401 login failure (one generic message for every cause), 403 CSRF/API-key rejected, 409 token-already-used (distinct from invalid/expired - does not leak account existence, since a token is only ever known to whoever received the email), 422 weak password/invalid email, 429 rate-limited. `fn_response.php`'s `successResponse()` gained an additive optional 3rd `$httpCode = 200` parameter (backward compatible) so 201 could be emitted through the existing helper.
- **OpenAPI 3.0.3** (`public_html/api/v1/openapi.json`): 6 new `/auth/*` paths (13 total, was 7), a new `Accounts` tag, new schemas (`RegisterRequest`/`LoginRequest`/`LoginResponse`/`VerifyEmailRequest`/`RequestPasswordResetRequest`/`ResetPasswordRequest`/`AuthGenericResponse`), two new reusable response components (`Forbidden` 403, `Conflict` 409), and an extended `ErrorResponse.error_code` catalogue.
- **`_includes/db_connect.php` - `mysqli::ping()` PHP 8.4 deprecation fix**: `getDB()`'s connection-reuse guard previously called the deprecated `mysqli::ping()` (its only prior purpose - triggering a reconnect - was removed in PHP 8.2) on EVERY call, not once per request. Replaced with a direct return of the cached connection; a dead mid-request connection now surfaces naturally as a mysqli exception on the next real query (already handled by `dbQuery()`'s try/catch) rather than needing a dedicated, now-deprecated pre-flight probe. Verified zero deprecations loading the full production bootstrap chain against a live database (evidence below). This was the one item flagged, but explicitly not fixed, by the prior Epic E8 session (`.claude/HANDOFF.md`).
- **Tests**: `tests/test_auth.php` (new, 48 assertions) - `fn_password.php` hash/verify/rehash/policy (incl. the Argon2id cost-parameter assertion and the denylist/repeated-character/length-boundary cases), `fn_auth.php`'s pure helpers (`generateRandomToken()`/`hashToken()`/`computeLockoutExpiry()`/`buildAccountActionUrl()`), and the session-dependent functions' fail-safe behaviour with no active PHP session/database (`currentUser()` → null, `logoutCurrentUser()` → idempotent 200, `requireAuth()` → throws `RuntimeException` in a dedicated subprocess where `errorResponse()` is genuinely undefined). `tests/test_core.php`'s crypto section extended for the per-record-salt redesign (salt-uniqueness-per-call assertion, updated tamper-test byte offsets for the new packed format). `tests/test_openapi_render.php` updated for the 13-path spec. Full suite: **690/690 assertions green** (642 pre-existing + 48 new).
- **Scratch-DB end-to-end verification** (throwaway local MySQL database, dropped after use, no credentials file ever written to disk): loaded the REAL production `bootstrap.php`/`db_connect.php`/`fn_*.php` chain against a live connection with **zero PHP warnings/notices/deprecations** (25x `getDB()` calls, confirming the ping fix); then drove the full engine path - register → duplicate-register anti-enumeration dedupe → verify-email (success/already-used/invalid) → login (success, wrong-password vs. no-such-account identical shape, lockout after the configured threshold, correct-password-while-locked still generic) → logout (session revoked) → request-password-reset (identical for real vs. non-existent email) → reset-password (success/already-used, old password rejected, new password accepted) → per-record salt round trip via `setConfig()`/`getConfig()` (two sensitive settings, two different 16-byte salts, two different ciphertexts). Separately drove the SAME flow through the REAL HTTP router (PHP's built-in server, a scratch `X-API-Key`) with `curl`: 403 with no credential → 201 register → 422 weak password → 401 pre-verification login → 400 bad verify token → 200 request-reset → 200 logout(no-op) → 200 verify-email (real token) → 200 login (`Set-Cookie: CUERCODE_SID; HttpOnly; SameSite=Lax`) → 200 logout (session confirmed revoked in the database). 43/43 engine-level checks + 10/10 HTTP-level checks passed; zero warnings/deprecations in either pass.
- **DEFERRED to a later E3 stage (explicitly out of scope this stage)**: account UI pages (`login.php`/`register.php`/`account/`), `/save` + `GET/PATCH/DELETE /qrcodes` (list/manage own codes), organisations (creation/roles/invitations UI - schema stubbed now), WebAuthn/passkeys (G-006, schema stubbed now), admin dashboard (G-009/#31). `requireAuth()`/`currentUser()` are already in place as the reusable guard those stages will call.
- **Scope note**: this closes PROJECT_ROADMAP.md Epic E3 stage 1 (schema + crypto + password + auth engine + auth API + email-verify/reset wiring) - children #11 (schema)/#12 (registration+verification)/#14 (login/session)/#15 (password reset), plus F-013 (Argon2id) and F-006/G-010 (per-record salt). Epic E3's later stages (UI, organisations, WebAuthn, admin dashboard) remain queued.

### Added - Microsoft Graph Email Subsystem: sendMail, Templates, Queue + Retry (2026-07-10, #29, Epic E8)

- **`_functions/fn_email.php`** - transactional email via a Microsoft 365 shared mailbox over the Graph API's OAuth2 **client-credentials** grant (application permission, no signed-in user), per ProjectBrief §13 (explicitly NOT PHP's `mail()`). `getGraphAccessToken()` requests/caches a bearer token (the cache lives in the encrypted `graph_token_cache` setting, JSON `{access_token, expires_at}`, refreshed within 60s of expiry); `sendEmailNow($to, $subject, $htmlBody, $toName=null)` posts to `/v1.0/users/{mailbox}/sendMail` (HTML content, `saveToSentItems`, ≤10s curl timeout, TLS verification never relaxed); `queueEmail()`/`processEmailQueue()` provide a `tblEmailQueue`-backed queue with **exponential backoff** (`computeEmailBackoffMinutes()`, a pure `2^attempts` minutes function) up to a configurable `maxAttempts` (default 5), after which a row is marked permanently `failed`; `renderEmailTemplate()` loads `_includes/email_templates/{key}.php` against a hard allowlist (defence against directory traversal via a caller-supplied key). Written **driver-shaped**: the `email_provider` setting is the seam a future Google Workspace driver (#30) will use without changing any caller.
- **INERT BY DEFAULT (kill-switch):** every function fails OPEN - `email_enabled` seeds to `0`, and `getGraphAccessToken()`/`sendEmailNow()` return `null`/`[false, "skipped: ..."]` **immediately, with zero network calls attempted**, whenever the config subsystem isn't loaded, the kill-switch is off, or any of the three Graph credentials (`graph_tenant_id`/`graph_client_id`/`graph_client_secret`) is unset - which is the default seeded state. Nothing in this subsystem can send a single email, or even attempt a request to Microsoft's login/Graph endpoints, until an owner explicitly configures and enables it.
- **`maybeProcessEmailQueueOnShutdown()`** - a gated, OPT-IN `register_shutdown_function()` hook that processes ≤2 queued emails opportunistically after a response has been sent, but ONLY when BOTH `email_enabled=1` AND a new `email_queue_autoprocess` setting are `1` (seeded `0`/OFF). Deliberately **NOT** wired into `bootstrap.php` - the core request path is untouched by default; a Dreamhost panel cron job hitting a small processor script is the documented, recommended production path (no SSH required).
- **Schema (`install.sql`):** new `tblEmailQueue` table (Table 11) - `emailID`, `toAddress`, `toName`, `templateKey`, `paramsJSON`, `subject`, `status` (`queued`/`sending`/`sent`/`failed`/`skipped`), `attempts`/`maxAttempts`, `lastError`, `nextAttemptAt`, `createdAt`/`updatedAt`/`sentAt` - InnoDB, `utf8mb4_unicode_ci`, indexed on `(status, nextAttemptAt)` for the queue-processor's due-row scan.
- **Settings (`seed_data.sql`, group `email`):** replaced the old, never-implemented SMTP-based stub settings (`smtp_host`/`smtp_port`/`smtp_username`/`smtp_password`/`smtp_encryption`/`email_from_address` - dead weight that contradicted the Graph-only requirement) with `email_enabled` (0), `email_provider` ('graph'), `email_from_name` (''), `graph_sender_mailbox` (''), `graph_tenant_id`/`graph_client_id`/`graph_client_secret` (all `isSensitive=1`, AES-256-GCM encrypted at rest, seeded EMPTY), `graph_token_cache` (`isSensitive=1`, `isEditable=0`, auto-managed runtime cache, seeded EMPTY), and `email_queue_autoprocess` (0). **Net effect: 54 total seeded settings (was 52).**
- **`_includes/email_templates/`** - four responsive, branded HTML templates (`verification.php`, `password_reset.php`, `invitation.php`, `receipt.php`), each returning `[$subject, $htmlBody]` and escaping every interpolated parameter via a shared `emailEscape()` helper (proven via an XSS-injection test - a `<script>` payload in a name field is asserted to appear ONLY in its escaped form, never raw, never double-escaped). All four share a common branded shell (`emailRenderShell()`) with a dark-mode-aware `@media (prefers-color-scheme: dark)` block and a hidden inbox preheader. **Uses nested `<table>` layout - a deliberate, documented, EMAIL-ONLY exception** to the project's no-`<table>`-for-layout house rule, since email clients (Outlook desktop's Word engine especially) have no reliable flexbox/grid support.
- **Tests:** `tests/test_email.php`, **69 new assertions** - template-key allowlist + path-traversal rejection, all four templates' subject/body/escaping (including the XSS-inject-and-assert-escaped-not-raw-not-double-escaped pattern for every template), the exponential backoff schedule (`computeEmailBackoffMinutes()`, including its defensive exponent clamp), and the fail-open contract for `getGraphAccessToken()`/`sendEmailNow()`/`queueEmail()`/`processEmailQueue()`/`maybeProcessEmailQueueOnShutdown()` when the config subsystem or database is unavailable (a wall-clock ceiling proves no network call is attempted when unconfigured). DB-touching queue internals (the actual `INSERT`/claim-row/settle-success/settle-failure `UPDATE` cycle) are documented as out of this dependency-free harness's scope, matching `test_core.php`'s existing `fn_config.php` DB-path exclusion convention - independently verified this cycle via a real, throwaway local MySQL scratch database (schema install + seed + a full `queueEmail()` → `processEmailQueue()` round trip through the real `fn_config.php`/`fn_encryption.php`/`db_connect.php` chain), then dropped. Full suite: **634/634 assertions green** (565 pre-existing + 69 new).
- **Owner setup required to activate (fully documented in DEV_NOTES.md):** register an M365 app (Entra ID) with the `Mail.Send` **application** permission (admin-consented) against a dedicated shared mailbox, configure DKIM/DMARC on the sending domain, fill the three `graph_*` credential settings plus `graph_sender_mailbox`/`email_from_name` via the admin settings UI (never committed - all seed EMPTY), then flip `email_enabled` to `1` and choose cron (recommended, Dreamhost panel - no SSH) vs. `email_queue_autoprocess` for queue processing.
- **Scope note:** this closes PROJECT_ROADMAP.md Epic E8 (root Phase-2 dependency for #29 - registration verification, password reset, and org invitations all need this before Epic E3 stages 3/6 can build on it). Google Workspace (#30) remains a future driver slot, not yet implemented.

### Added - Developer Portal, Integration Guides & Live OpenAPI-Rendered Reference (2026-07-10, #50)

- **New `/developers/` section** (`public_html/developers/`, same header/footer/nav chrome, dark/light + colourblind-aware, WCAG 2.1 AA, no `<table>` layout): a portal landing page (`index.php`) explaining the API-first / UI-parity principle with a shared left-nav sidebar (`_includes/developers_nav.php`) into seven sub-pages - **Quickstart** (`quickstart/`), **Authentication** (`authentication/`), **Endpoint Reference** (`reference/`), **Errors & Rate Limits** (`errors/`), **Code Samples** (`samples/`), **Integration Recipes** (`recipes/`), and **Partner Guide** (`partners/`) - each its own clean-URL directory + `index.php`, matching the existing `/accessibility/` convention.
- **Quickstart**: a genuinely anonymous, zero-setup curl (then Python) walkthrough that generates a real QR code PNG in under a minute via `POST /bulk-generate` (the one generation endpoint that allows anonymous access even for a single item), plus the same request once an API key is available via `POST /generate` - and an explicit anonymous-vs-API-key explanation so the quickstart doesn't misrepresent `/generate` as anonymous (it never is).
- **Authentication guide**: both auth modes (`X-API-Key` header for server-to-server; `X-CSRF-Token` header/session for web UI AJAX), the anonymous fallback and its limits, how to request a key today, and an explicit "coming with accounts" placeholder for self-service key create/rotate/revoke - correctly scoped OUT of this pass (issue #50 item 3) pending Epic E3 (accounts have zero auth code today).
- **Endpoint Reference - the anti-drift centrepiece** (`developers/reference/index.php` + new `_functions/fn_openapi_render.php`): loads and parses `api/v1/openapi.json` AT REQUEST TIME and renders every path/method/summary/description/auth requirement/parameters/request-body schema (including the full `Customization` schema and its accessibility params `preset`/`scan_distance_cm`/`pdf_layout`)/responses/examples/error codes - nothing is hand-copied, so the page cannot silently drift from the spec (DEV_NOTES.md §Architecture rule 7). All render helpers are pure and DB-independent (`oapiResolveRef`, `oapiResolveSchema` with `$ref`/`allOf` flattening, `oapiRenderSchemaProperties`, `oapiRenderResponses`, `oapiRenderAuthSummary`, `oapiFormatDescription`, …), escaping every dynamic string with `htmlspecialchars(ENT_QUOTES, 'UTF-8')` before output (`oapiFormatDescription()` applies only fixed-tag, already-escaped-text formatting - `**bold**`/`` `code` ``/paragraph breaks - so no new markup can be smuggled through spec text).
- **Errors & Rate Limits reference**: the machine-readable error envelope (`success`/`message`/`data`/`error_code`/`timestamp`, its full property list rendered live from the `ErrorResponse` schema so the `error_code` catalogue can't drift either), an HTTP status code table (200/400/401/402‑reserved/403‑reserved/404/405/413/415/422/429/500/501/503, honestly marking 402/403 as not yet returned by any endpoint - reserved for future Epic E4/E3 work), the shared response descriptions/examples resolved live from openapi.json's named + inline responses, and the `X-RateLimit-*`/`Retry-After` headers with their default limits by auth mode (anonymous/CSRF/per-key).
- **Code Samples**: working curl, PHP (`curl_init`/`curl_setopt_array`, `declare(strict_types=1)`), JavaScript (`fetch`), and Python (`requests`) samples for all four core endpoints (`/generate`, `/preview`, `/download/{uuid}`, `/bulk-generate`) - matching the CURRENT contract (correct auth per endpoint, correct response shapes, `Content-Type` sniffing between the ZIP/Avery-PDF bulk-generate response shapes). Samples are sequential (not JS-only tabs) so every language stays readable/searchable with JavaScript disabled.
- **Integration Recipes**: "QR for your website/CMS" (generate once at publish time, embed the `download_url` as a static `<img>`), "bulk generate from a spreadsheet" (CSV → ZIP via `/bulk-generate`'s `csv` field, plus the manifest.txt per-row result), and "accessible QR via the API" (`preset=accessible` + `scan_distance_cm` + the `accessible_caption`/`tactile` PDF layouts, cross-linked to the `/accessibility/` print guide). A stubbed "Dynamic QR via API" recipe is explicitly marked **coming soon**, pending Epic E1a (in-house redirect layer, owner-gated) and the upstream Go2My.Link integration contract (tracked as their own [Go2My.Link #137](https://github.com/MWBMPartners/Go2My.Link/issues/137)).
- **Partner Guide**: honest status page for the two named partner integrations being finalised upstream - Go2My.Link (dynamic short-link backend; blocked on [Go2My.Link #137](https://github.com/MWBMPartners/Go2My.Link/issues/137)) and SIGNula.id (suite SSO; blocked on [SIGNula.id #88](https://github.com/MWBMPartners/SIGNula.id/issues/88), since SIGNula's current API is a credential-proxy, not an OIDC IdP) - to be replaced with the real integration contract docs once each freezes.
- **Nav/footer wiring**: a new "Developers" link in the site navbar (`_includes/header.php`) and footer (`_includes/footer.php`), alongside the existing "API Docs" (Swagger UI) link.
- **Tests**: `tests/test_openapi_render.php` (59 new assertions) - proves the render helpers are correct AND that the real, shipped `openapi.json` still has the exact shape the reference page depends on (7 paths by name, the `Customization` schema's accessibility fields, `$ref`/`allOf` resolution against the real `BulkItem`/`Customization` schemas, the real `/generate` vs `/health` rate-limit-header presence/absence, and an adversarial description-formatting test proving a `<script>`/`<b>` payload embedded in spec text can never survive `oapiFormatDescription()` unescaped). Full suite: **565/565 assertions green** (506 pre-existing + 59 new).
- **Scope note**: this closes PROJECT_ROADMAP.md Epic E6 draft issue items 1, 2, and 4 (portal + integration guides + live openapi-rendered reference). Item 3 (self-service API-key management UI) is explicitly DEFERRED - it needs Epic E3 (accounts & organisations), which has zero authentication code today; a clear "coming with accounts" placeholder is in place on both the portal landing page and the Authentication guide until then.

### Added - Braille-Caption, Tactile-Frame & Avery Label-Sheet PDF Print Layouts (2026-07-10, #49)

- **New `pdf_layout` customisation param** (`format=pdf` only; enum `standard`|`accessible_caption`|`tactile`|`avery_5160`|`avery_l7160`, default `standard`): `standard` is a COMPLETE NO-OP — the existing `chillerlan\QRCode\Output\QRFpdf` byte output is untouched and proven byte-for-byte identical (absent vs. explicit `standard`) via a new subprocess test. All other values are composed by a new file, `_functions/fn_qr_accessible_pdf.php`, which draws the raw QR module matrix itself (via `QRCode::getQRMatrix()` + the library's own public segment-detection loop, bypassing the `QRFpdf` output class entirely) so it can lay out captions/frames/label grids alongside the code on a single FPDF canvas.
- **`accessible_caption` layout**: QR code + a large-print (≥18pt) human-readable caption (auto-derived from the type-specific input — preferring `url`/`text`/`label`/`phone`/`email`, falling back to the first scalar input value, then the raw payload; truncated to 140 chars) + a **Grade-1 (uncontracted) Braille caption line rendered as geometric dot patterns** drawn directly with FPDF `Rect()` primitives (a small strip-rasterised "filled circle" helper — core FPDF has no native circle/ellipse operator, and core fonts have no Braille glyphs, ruling out a Unicode Braille font). Covers a-z, 0-9 (digit run behind a single number-sign per run, dots 3-4-5-6), a single-letter capital indicator (dot 6), space, and a small common-punctuation set; any character outside that subset renders as a documented blank cell. Dot geometry uses commonly-cited approximate "Marburg Medium" print/embossing figures (⌀ 1.5mm dots, 2.5mm intra-cell pitch, 6.0mm inter-cell pitch, 10mm line pitch) — cited and caveated in the code as approximate, not an embosser-certified spec. **Grade-2 (contracted) Braille is explicitly out of scope.**
- **`tactile` layout**: everything in `accessible_caption` PLUS a second, clearly-delineated page containing CueRCode's own tactile locator-frame design — a thick registration-marked square frame (offset outside the QR's bounding box, positioned to register against page 1), four corner "L" registration marks, and a single bottom orientation dot. **Deliberately original — not a reproduction of Chulalongkorn University's Thai petty patent No. 17871** (Thailand-only, and not cloned regardless per PROJECT_ROADMAP.md's own directive). Meant to be reproduced via swell paper, a Braille embosser, or a UV-varnish/raised-ink pass aligned with page 1.
- **`avery_5160` (US Letter, 3×10) / `avery_l7160` (A4, 3×7) label-sheet layouts**: tile the QR module matrix into Avery address-label geometry (manufacturer-published template dimensions), with a light guide outline drawn for every label cell. A single `/generate` call fills exactly ONE label, leaving the rest of a full sheet blank as a printable template. Wired into `POST /api/v1/bulk-generate` (`fn_api_bulk.php`) too: when the REQUEST-LEVEL shared `customization` sets `format: pdf` + `pdf_layout: avery_5160`/`avery_l7160`, the whole response forks from the usual ZIP into a single combined `application/pdf` Avery sheet with every item tiled into successive labels across as many sheet pages as needed (per-item `pdf_layout` overrides are ignored — a mixed-layout sheet is not coherent; per-item failures leave that slot blank rather than aborting the batch).
- **API/UI wiring**: `pdf_layout` accepted/allowlisted in `buildCustomizationFromRequest()` (`fn_api_generate.php`) and the no-JS `index.php` POST fallback; a new "PDF Print Layout" `<select>` in the web UI's Options tab (shown only when Output Format = PDF, toggled by `handleFormatChange()`); `cuercode-generator.js` `collectCustomization()` sends it on every request. OpenAPI 3.0.3 `Customization` schema documents the full enum plus the `/bulk-generate` response-shape fork (new `application/pdf` alternative content + a `422 BULK_AVERY_ALL_FAILED` response), and a new `accessible_pdf_layout` request example.
- **New guidance page**: `public_html/accessibility/index.php` (`/accessibility`, linked from the site footer) — swell-paper/embosser workflow, minimum print size + the 10:1 scan-distance rule, quiet-zone/contrast requirements, placement/height/lighting best practice, and how the Braille-caption/tactile-frame/Avery layouts are meant to be used together end-to-end. WCAG AA, no `<table>` for layout, dynamic copyright year.
- **Tests**: `tests/test_braille.php` (65 new assertions) — the Grade-1 transliteration table (deterministic dot sets for letters/digits/a digit run's single number-sign/an ended-then-restarted digit run/punctuation/space/an unsupported-character blank cell), the dot-geometry helpers (`brailleCellDotPositionsMm()`, `brailleLineWidthMm()`), the pure circle-strip maths behind the FPDF "filled dot" helper (`circleStripHalfWidthMm()` — a 3-4-5 right-triangle spot check), the `pdf_layout` enum/param parsing (`normalisePdfLayout()`, `buildCustomizationFromRequest()`), Avery sheet geometry (`averySheetSpec()`), caption derivation/truncation, and the bulk Avery-sheet request detector (`bulkRequestWantsAveryLayout()`). Full PDF byte-output is impractical to assert (FPDF embeds a `CreationDate` timestamp), so real PDFs are generated in subprocesses and asserted `%PDF`-prefixed + non-trivial size, per this task's documented scope; the `standard`-parity guarantee (absent vs. explicit `pdf_layout=standard` → byte-identical) is asserted directly. Full suite: 506/506 assertions green (441 pre-existing + 65 new).
- **Scope note**: this closes PROJECT_ROADMAP.md E5 draft issue (b). Draft issue (c) (NaviLens/Zapvision partnership assessment — owner decision, no code) remains open; see FEATURES.md FG-033 (now fully BUILT).

### Added - Accessible-QR Preset, WCAG Contrast Validation & Physical-Size Calculator (2026-07-10, #48)

- **WCAG 2.1 contrast function** (`qrContrastRatio()`, `fn_qr_options.php`): pure, unit-tested implementation of the W3C relative-luminance contrast formula (sRGB linearisation → `L = 0.2126R + 0.7152G + 0.0722B` → `(L1+0.05)/(L2+0.05)`); range 1.0-21.0, order-independent. Backed by two new helpers, `qrLineariseSrgbChannel()` and `qrRelativeLuminance()`.
- **"Accessible" customisation preset** (`preset` param, values `none`|`accessible`): a new `applyAccessiblePreset()` in `fn_qr_options.php` forces `ecc=H`, forces the quiet zone on (≥4 modules per ISO/IEC 18004), and drops any pinned `version` so the smallest auto-fit version is used. Evaluates the request's `fg_color`/`bg_color` contrast and classifies it `fail` (< 3:1 — request REJECTED with HTTP 422, `error_code: ACCESSIBLE_CONTRAST_TOO_LOW`), `warning` (3:1 up to 4.5:1 — allowed through, surfaced as a non-blocking warning), or `pass` (≥ 4.5:1). `preset=none` (the default/absent case) is a byte-for-byte no-op — all existing, non-accessible generations are unaffected (400/400 pre-existing tests unchanged).
- **Physical print-size calculator** (`qrRecommendedPrintSizeMm()`, `fn_qr_options.php`): pure implementation of the 10:1 scan-distance rule (recommended print size ≈ scan distance / 10) with a 20mm practical floor. Accepted via a new `scan_distance_cm` customisation param; the recommendation is returned in `data.metadata.recommended_print_size_mm` on `/generate` and `/preview` responses whenever `preset=accessible`.
- **API**: `buildCustomizationFromRequest()` (`fn_api_generate.php`) now accepts/allowlists `preset` and `scan_distance_cm`; `handleGenerate()`/`handlePreview()` apply the preset immediately after loading the QR generation functions (moved ahead of `validateCustomization()` so the enforcement/contrast-rejection can run first) and add a `metadata` object (`accessible`, `contrast_ratio`, `contrast_warning`, `recommended_print_size_mm`) to successful accessible-preset responses. OpenAPI 3.0.3 `Customization` schema documents both new params; a new `AccessibleMetadata` schema documents the response shape; the shared `422 UnprocessableEntity` response gained a worked contrast-rejection example.
- **UI**: a new "Accessible QR" section in the customisation panel (`index.php`) — a keyboard-operable toggle switch (`aria-describedby` explaining exactly what it enforces), a live WCAG contrast read-out (`role="status"`, `aria-live="polite"`, plus a `role="alert"` warning banner below 4.5:1/3:1), and a scan-distance number input with a live recommended-print-size read-out (`role="status"`, `aria-live="polite"`). `cuercode-generator.js` mirrors `qrContrastRatio()`/`qrRecommendedPrintSizeMm()` client-side for instant feedback (no AJAX round-trip) and `collectCustomization()` now sends `preset` + `scan_distance_cm` (when set) alongside every preview/generate request. No `<table>` used for layout.
- **Tests**: `tests/test_accessibility.php` (41 new assertions) — `qrContrastRatio()` known pairs (black/white → 21.0, identical colours → 1.0, `#777`/white → ~4.48 borderline-AA), `qrRecommendedPrintSizeMm()` (10:1 rule + 20mm floor + negative/zero clamping), `applyAccessiblePreset()` (non-accessible parity/regression guarantee, forced ecc/quiet_zone/version, fail/warning/pass contrast classification), `buildCustomizationFromRequest()` parsing of both new params, and an end-to-end subprocess test proving `handleGenerate()` actually returns the 422/`ACCESSIBLE_CONTRAST_TOO_LOW` response for a real sub-3:1 request. Full suite: 441/441 assertions green.
- **Scope note**: this closes PROJECT_ROADMAP.md E5 draft issue (a) only. Draft issue (b) (Braille-caption + tactile-frame FPDF print templates, Avery label sheets) and draft issue (c) (NaviLens/Zapvision partnership assessment — owner decision) remain open; see FEATURES.md FG-033 (BUILT-partial).

### Security / Fixed - Deep Syntax/Lint/Security Sweep, Dev-Env Fail-Closed, SRI (2026-07-10, #47)

- **Dev-environment fail-closed access control** (DS-1): `public_html_dev_alpha/.htaccess` and `public_html_dev_beta/.htaccess` previously shipped with `Require valid-user` commented out and NO active deny rule — both environments were unprotected as committed. Both now default to `Require all denied` (Apache 2.4 `mod_authz_core`, with an `Order deny,allow`/`Deny from all` Apache 2.2 fallback) as the ACTIVE rule; the Basic-Auth block (`AuthUserFile`/`Require valid-user`) is retained, fully commented, with numbered instructions for the owner to create `.htpasswd` on the server and opt in. Net effect: both dev channels are denied to the public by default until the owner deliberately enables access.
- **dev_alpha/dev_beta `infoAppVer.php` standards pass** (DS-2): both files converted to full house style (4-space indent replacing tabs, doc header block with `Path:`/`@copyright`, `OR`/`AND` → `\|\|`/`&&`, uppercase `NULL` → lowercase `null`, section spacing, no trailing `?>`) — matching the treatment `public_html/infoAppVer.php` already received. All `$app` values preserved unchanged.
- **`deploy.yml` build-info injection hardened** (DS-3): replaced the fragile literal `' = NULL'` (uppercase) sed-match injection with a marker-comment scheme — each of the four Repo→Commit assignments in `infoAppVer.php` now carries a trailing `// @build-info: <key>` anchor comment that `deploy.yml` matches on, independent of the value's casing/formatting. This let all four lines, in all three `infoAppVer.php` copies (production + both dev channels), normalise to house-standard lowercase `null` — closing out the last uppercase-`NULL` exception. Verified with a simulated injection round-trip (`php -l` clean before/after, correct substitution).
- **Partial SRI hardening** (F-004 / DS-4): added `integrity=` + `crossorigin="anonymous"` to the Bootstrap CSS and Bootstrap JS bundle CDN tags in `_includes/header.php`/`footer.php` — hashes copied verbatim from `public_html_landing/index.php` after confirming the pinned version matches byte-for-byte. FontAwesome and jQuery tags are left without a hash (their versions aren't referenced on the landing page, so no verified hash exists to copy) and instead carry an explicit `<!-- TODO F-004: capture SRI hash ... at live deploy -->` comment — a guessed hash would block the resource entirely. CSP `unsafe-inline` → nonce migration remains open pending live-UI verification.
- **`fn_validation.php` `validateImageUpload()` annotated** (DS-5): docblock now documents this dormant (no call-sites) function as the reserved validator for the future account-era (E3) file-upload logo path, and cross-references `saveBase64LogoToTemp()` as the active anonymous-era base64 logo path today. Annotation only — not wired into any route.
- **`install.sql` password-hash comment corrected** (DS-6): `tblUsers.passwordHash` column comment changed from "bcrypt" to "Argon2id (PASSWORD_ARGON2ID)" to match the mandated algorithm (ProjectBrief §7.1). Comment-only, no schema change.
- **Repo hygiene**: removed the empty, untracked stray `.openai/` directory at repo root (DS-9). `.claude/ProjectcBrief_Chat.claude` (typo'd) vs `.claude/ProjectBrief_Chat.claude` investigated (DS-10) — confirmed genuinely different content (two distinct historical chat transcripts), left in place for an explicit owner decision rather than deleted.
- **Trailing `?>` closing tag removed** from `public_html/api/docs/index.php` — the one remaining `public_html/` entry page that still had one; brings it in line with every other page/error/install page in the tree.
- **Missing file-header fields added** across 32 non-vendor PHP files (`_functions/`, `_includes/`, `public_html*/`, both `_auth_keys/auth_creds.example.php` templates): each was missing the `Path:` and/or `@copyright` docblock fields required by `.claude/CLAUDE.md`. Every non-vendor `.php` file in the tree now carries both.
- **Full re-scan confirms zero new OWASP-relevant findings**: 123/123 `php -l` clean (up from 122), 400/400 tests green, zero deprecations across all 18 `_functions/fn_*.php` files, zero dangerous-function hits outside vendored libraries, zero hardcoded secrets (thorough manual grep — `gitleaks` CLI unavailable in this environment), no new SQLi/XSS/CSRF issues found. See SECURITY.md "Deep-sweep pass (#47)" for full evidence.
- **Deferred (as directed, tracked, not fixed this pass)**: F-006/DS-7 per-record encryption salt (schema change, folds into the E3/E4 accounts migration, owner gate G-010); DS-8 bot-protection hooks (F-012, owner must supply Turnstile/reCAPTCHA/hCaptcha keys); CSP `unsafe-inline` → nonce (needs live UI verification).

### Added - QR Version/Precision Selection and iCal Timezone Support (2026-06-29)

- **QR version/precision selection** (B-007 / API+UI): the `/generate` and `/preview` API endpoints now accept an optional `version` integer parameter (1–40) to pin the QR code module version, and a string literal `"auto"` (normalised to no-pin for automatic selection); OpenAPI 3.0.3 schema updated to document both forms.
- **iCalendar timezone (TZID/VTIMEZONE)** (B-007): `buildPayload_calendar` now accepts an optional `timezone` parameter; when provided, `DTSTART` and `DTEND` are emitted as `DTSTART;TZID=<tz>:…` with a `VTIMEZONE` component generated per RFC 5545; falls back to UTC `Z` suffix when timezone is omitted or empty.

### Changed - Secure-by-Default CORS on Fresh Install (2026-06-29)

- **Secure-by-default CORS allowlist** (B-053): `seed_data.sql` `api_cors_allowed_origins` seed value changed from `*` to `''` (empty string); `emitCorsHeaders()` already fails closed when the allowlist is empty (denies all cross-origin requests), so fresh installs are now secure-by-default and an admin must explicitly add origins to permit cross-origin access. Existing databases are unaffected (seed only runs on fresh install). Note: intentional behavioural change — confirm acceptable before deploying.

### Fixed - PHP 8.4 Deprecations, infoAppVer Standards, Config Cache, Logo Path, and OpenAPI (2026-06-29)

- **PHP 8.4 E_STRICT / E_DEPRECATED elimination** (B-051): all deprecation-triggering patterns across the codebase removed; `php -l` and runtime zero-deprecation bar now met — zero `E_DEPRECATED` or `E_STRICT` output on PHP 8.4/8.5.
- **infoAppVer.php standards pass** (B-022, B-023, B-024, B-025, B-026): `public_html/infoAppVer.php` converted to full house-style — tabs replaced with 4-space indentation; full file-header doc block added (path, copyright, `@package`/`@subpackage`/`@version`/`@since`/`@see`); `OR`/`AND` operators replaced with `||`/`&&`; uppercase `NULL` replaced with lowercase `null` (4 CI-coupled `' = NULL'` string literals on lines 68–71 intentionally retained for `deploy.yml` sed injection — verify before future reflow); section headers and consistent spacing added throughout.
- **Config-cache invalidation** (B-004): `clearConfigCache()` in `fn_config.php` now actually evicts entries from `getConfig()`'s static `$cache`; `setConfig()` invalidates the affected key on write; request-lifetime config cache is now coherent across set/get/clear within a single request.
- **Logo path containment annotation** (B-056): OpenAPI `logo` parameter description updated to document the server-side path-containment constraint (paths are validated via `realpath` under `CUERCODE_UPLOADS_DIR/logos`; any path resolving outside is rejected).
- **OpenAPI XML error examples** (B-052): correct XML error response examples added to all error response codes (`400`, `401`, `404`, `413`, `415`, `429`, `500`, `501`) in `openapi.json`; every response now has both JSON and XML examples.
- **OpenAPI `version` parameter doc/impl sync** (B-054): `version` schema in `openapi.json` updated to document both the integer form (1–40, pin module version) and the string literal `"auto"` (normalised to no-pin); the documented contract now fully reflects the implementation's accepted inputs.

### Changed - API Feature Parity, Complete OpenAPI Spec, and Uniform Endpoint Security (2026-06-29)

- **API is now a strict superset of the web UI** (GitHub #45, #6): every customisation parameter available in the web UI (colours, dot/marker patterns, logo overlay and position, frame styles and labels, output format, ECC level, size, quiet zone, and all type-specific input fields) is now fully exposed and accepted by the REST API (`POST /api/v1/generate` and `POST /api/v1/preview`). `buildCustomizationFromRequest()` in `fn_api_generate.php` audited and confirmed to accept all 21 customisation parameters; the API is the parity contract.
- **Complete OpenAPI 3.0.3 specification** (GitHub #45): `public_html/api/v1/openapi.json` now documents every endpoint (`/generate`, `/preview`, `/download/{uuid}`, `/types`, `/formats`, `/health`, `/bulk-generate`) with full request/response schemas, all parameter descriptions, all 2xx and error response codes, and JSON + XML response examples. `openapi.json` is the authoritative source of truth for the API surface; Swagger UI at `api/docs/` reflects the full spec.
- **Uniform endpoint security** (GitHub #45): auth and rate-limit coverage confirmed on all API routes; no endpoint is reachable without passing through the auth/rate-limit gate in the router.

### Added - Bulk QR Generation, App Deep-link, and GS1 Product QR Types (2026-06-29)

- **Bulk QR generation endpoint** (FG-003, Issue #32): synchronous, anonymous-capable `POST /api/v1/bulk-generate` endpoint accepts either a JSON `items` array or a `csv` string (with optional shared `customization`); loops the existing generate pipeline in-memory per item (`save_file=false`, no per-item DB save); assembles a ZIP via `ZipArchive` and streams it as `application/zip` (`cuercode-bulk.zip`). Per-item generation failures are collected into a `manifest.txt` inside the ZIP rather than aborting the batch; malformed item shape (missing `type`/`input`) and over-cap are hard 400/413 errors before generation begins; 501 returned if the `zip` extension is absent. Pure, DB-independent helpers (`parseBulkInput`, `parseBulkCsv`, `parseBulkItemsArray`, `validateBulkRequest`, `bulkBuildFilename`, `getBulkMaxItems`) were factored out and unit-tested in `tests/test_bulk.php` (48 new assertions). Route registered with `auth:false, rateLimit:true`; dispatcher passes `$auth`. OpenAPI 3.0.3 documents the endpoint plus `BulkGenerateRequest` and `BulkItem` component schemas (200 application/zip, 400/413/415/429/501). An accessible Bulk-generate UI panel (labels, ARIA live count, `noscript` fallback, no layout tables) plus a `fetch`-based blob-download handler were added to the web UI.
- **App deep-link QR type** (FG-007): new `deeplink` QR type encodes an https Universal/App Link URL with `app_scheme`, `fallback_url`, `ios_universal_link`, and `android_app_link` fields; builder function + matching `tblQRCodeTypes` seed row (field names matched to builder read keys) + happy-path and invalid-input tests including dispatcher routing.
- **GS1 product QR type** (FG-009): new `gs1_product` QR type generates a GS1 Digital Link URI from `gtin`, `batch`, `serial`, `expiry`, `lot`, and `quantity` fields; builder function + matching `tblQRCodeTypes` seed row + happy-path and invalid-input tests including dispatcher routing. QR type catalogue grows to 26 types.

### Added - Colourblind Toggle, Cookie Consent Banner, and Social OG Image (2026-06-29)

- **Colourblind-friendly UI toggle** (FG-023): CSS custom-property palettes for protanopia, deuteranopia, and tritanopia using Okabe-Ito-derived colours (each primary colour ≥4.5:1 contrast on white for WCAG AA compliance), applied via a `data-cuercode-cvd` attribute on `<html>`; keyboard-operable Bootstrap dropdown picker added to the navbar beside the existing theme toggle (options: None / Protanopia / Deuteranopia / Tritanopia); selection persisted to localStorage and re-applied before paint via a head script mirroring the existing theme-toggle pattern; shared `storageKeys` map and `storageGet`/`storageSet` helpers with try/catch factored into `cuercode-common.js`.
- **Cookie/storage-consent banner** (FG-026): dismissible, non-modal consent banner added in `footer.php` (`role="region"`, `aria-label`, links to `/privacy`); revealed by JS only when the consent localStorage key is absent (unacknowledged); honours `prefers-reduced-motion`; uses shared `storageGet`/`storageSet` helpers.
- **Social sharing OG image** (FG-024): 1200×630 `og-image.png` created at `/assets/img/branding/og-image.png` — the exact path already referenced in `header.php` — fixing broken social previews; built with PHP GD/FreeType compositing existing brand assets (brand-teal diagonal gradient background, white rounded panel with drop shadow, `logo-mark.png`, CueRCode wordmark with auto-fit font sizing, cyan accent rule, and tagline); generator script preserved at `tools/generate-og-image.php`.

### Added - QR Types, vCard 4.0, and Legal Pages (2026-06-29)

- **Facebook Messenger QR type** (FG-025): new `buildPayload_facebook_messenger` builder generates `m.me/{username}` URLs; strips leading `@`, validates handle format; matching `tblQRCodeTypes` seed row with `NULL` payloadTemplate so the builder runs (no template short-circuit).
- **Instagram QR type** (FG-025): new `buildPayload_instagram` builder generates `instagram.com/{username}` URLs; strips leading `@`, validates handle format; matching seed row.
- **Rating/Review QR type** (FG-025): new `buildPayload_rating` builder accepts a validated `http(s)` review URL; extensible for future per-platform fields; matching seed row.
- **vCard 4.0 support** (FG-031): `buildPayload_vcard` now accepts an optional `version` field (default `3.0`, accepts `4.0`); v4.0 emits `VERSION:4.0` with lowercase `TYPE` tokens (`TEL;TYPE=work`, `TEL;TYPE=cell`, `ADR;TYPE=work`) per RFC 6350; v3.0 path is byte-for-byte unchanged; `version` optional select added to vCard seed `formFieldsJSON`.
- **Multi-jurisdiction Privacy Policy** (FG-027): `privacy.php` rewritten as a comprehensive data-protection and cookies policy covering EU GDPR, UK GDPR + DPA 2018, USA (CCPA/CPRA, VCDPA, CPA, CTDPA, UCPA, HIPAA, COPPA), Canada PIPEDA, Brazil LGPD, Australia Privacy Act + NDB, New Zealand Privacy Act 2020, India DPDP, China PIPL/CSL/DSL, Japan APPI, South Korea PIPA, South Africa POPIA; dynamic `date('Y')` copyright year; editorial TEMPLATE note — review by qualified legal counsel before production launch.
- **Multi-jurisdiction Terms of Use** (FG-027): `terms.php` rewritten with comprehensive terms covering acceptance, description, eligibility/accounts, acceptable use, user content, IP/copyright, API usage, availability/termination, disclaimer of warranties, limitation of liability, indemnification, governing law and disputes, general provisions, and changes; same TEMPLATE caveat.

### Fixed - App Store app_id Validation (2026-06-29)

- **App Store app_id validated per platform** (B-050): `buildPayload_appstore` now validates `app_id` per platform — Apple IDs must be numeric (optional leading `id` prefix is normalised away, preventing doubled `idid`); Google IDs must be valid reverse-DNS package names; malformed IDs throw `InvalidArgumentException` with a clear message.

### Fixed - Security: Headers/CORS/Upload/Encoding Hardening (2026-06-29)

- **CORS allowlist enforced** (F-001): `Access-Control-Allow-Origin` now resolves against an explicit allowlist from `tblSettings`; wildcard `*` default removed; `.htaccess` hardcode replaced with allowlist-driven value.
- **HSTS and HTTPS redirect enabled** (F-002): `Strict-Transport-Security: max-age=31536000; includeSubDomains; preload` wired in prod block; 301 HTTP→HTTPS redirect activated; local-dev comment preserved.
- **Secure-cookie `.htaccess` conflict resolved** (F-003): `php_value session.cookie_secure 0` removed from `.htaccess`; bootstrap HTTPS detection is now the sole authority for the secure-cookie flag.
- **Upload size/dimension guards added** (F-005): 8 MB decoded-byte cap added in `saveBase64LogoToTemp`; pixel-dimension guard (≤ 8000×8000) added via `getimagesize()` before GD load; same guards applied to `validateImageUpload()`.
- **API body-size cap and per-field length limits** (F-007): router-level `Content-Length` check added before `json_decode`; per-field length limits enforced in `handleGenerate()` (e.g. url ≤ 2048, vCard fields ≤ 500).
- **Error-log SQL/path masking** (F-008): masking helper added; `error_log()` fallback redacts SQL text and file paths before writing; technical detail split to DB-only log channel.
- **Content-Type 415 gate** (F-009): POST requests with non-empty body now require `Content-Type: application/json` (charset suffix allowed); 415 returned otherwise, before `json_decode`.
- **Installer standalone CSRF documented** (F-010): clear comment added to `install/index.php` explaining acceptability of the one-shot standalone CSRF in a pre-bootstrap context.
- **X-RateLimit-* headers surfaced** (F-011): `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset` now emitted on all API responses using data from `checkRateLimit()`.
- **Logo path containment enforced** (F-017): `getLogoPath()` Case 3 now passes the request-supplied path through `isPathWithinAllowedBase()` constrained to `realpath`-under-`CUERCODE_UPLOADS_DIR/logos`; any path resolving outside is rejected.
- **notify() DOM XSS sink closed** (F-018): `message` now wrapped in `CueRCode.escapeHtml()` inside `notify()` in `cuercode-common.js`; sink closed unconditionally.
- **Session ID output escaping** (F-019): `htmlspecialchars($sessionId, ENT_QUOTES, 'UTF-8')` applied in debug-panel footer; last-8-chars masking added for baseline consistency.
- **Installer HTTP deny and robots.txt lockdown** (F-020): `Require all denied` `.htaccess` added to `public_html/install/`; `robots.txt` `Disallow:/install/` entry replaced with a non-advertising alternative.

### Fixed - Security: Schema↔Code Reconciliation (2026-06-29)

- **Rate-limiting restored** (F-014): `recordAPIRequest()` INSERT and SELECT statements in `fn_api_auth.php` aligned to canonical `tblAPIRateLog` schema columns (`requestIP`, `endpoint`, `requestMethod`); per-key and per-IP rate-limiting now functional end-to-end.
- **Download and generate persistence restored** (F-015): All `tblQRCodes` column references reconciled to canonical schema (`qrID`, `qrOutputFormat`, `qrFilePath`) across `fn_api_download.php`, `fn_qr_generate.php`, and `fn_qr_logo.php`; download endpoint and generate-save pipeline now operational; predefined-logo lookup corrected in `fn_qr_logo.php`.
- **API-key length constant corrected** (F-016): `CUERCODE_API_KEY_LENGTH` corrected from 45 to 49 to match the generated key length (`'cuercode_'` prefix 9 chars + `bin2hex(random_bytes(20))` 40 chars); API-key authentication now accepts correctly-generated keys; prefix doc comment updated.

### Fixed - QR Payload & Core Correctness (2026-06-28)

- **vCard contact fields now emitted correctly** (B-044): `buildPayload_vcard` now accepts the seed/form field names (`phone`, `mobile`, `website`, `postcode`, `notes`) as aliases for the legacy internal names, so TEL, URL, NOTE, and ADR lines are no longer silently dropped when generating a vCard QR from the web form.
- **App Store invalid-platform handling** (B-045): `buildPayload_appstore` now validates that `platform` is one of `apple`/`ios` or `google`/`android` (case-insensitive) and throws `InvalidArgumentException` for any other value, including the former `auto` option which produced a malformed Apple URL. The `auto` option has been removed from the seed `formFieldsJSON`.
- **validateJSON rejects bare scalar values** (B-046): `validateJSON()` now enforces its documented contract — only JSON objects and arrays pass; bare scalars (`null`, `true`, `false`, numbers, strings) are correctly rejected.
- **sanitizeFileName extension trimming** (B-047): `sanitizeFileName` now trims whitespace from the file extension and collapses an all-whitespace extension to none, so `'hello-world.png  '` yields `'hello-world.png'` and `'data.   '` yields `'data'`.
- **QR size-estimation ECC level mapping** (B-049): `estimateModuleCount` now maps the chillerlan `EccLevel` constant values (`L=1`, `M=0`, `Q=3`, `H=2`) to the correct capacity rows instead of using the raw integer as a row index, fixing a non-monotonic size estimate that affected all four ECC levels. Generated QR codes are unaffected; only the UI scale hint changes.
- **Activity-log session ID bind type** (B-020): `logActivity()` bind-param type string corrected from `'sssiiissss'` to `'sssiisssss'`; parameter 6 (`$sessionID`) is a VARCHAR(128) string, not an integer — the previous `'i'` binding silently coerced every session ID to `0` on insert.

### 🧪 Added - PHP Test Harness & Characterization Safety Net (2026-06-28)

- Self-hosted PHP test harness (`tests/run.php`) with characterization tests for QR payload builders and core functions — no-Composer, runnable via `php tests/run.php`. 218 assertions across `tests/test_payloads.php` (all 21 QR builders + escaping helpers + dispatcher) and `tests/test_core.php` (encryption, CSRF, validation, QR options, response formatting). All 218 pass; harness lives entirely under repo-root `tests/` and is never deployed.

### 📋 Added - Project Plan & GitHub Project Management (2026-03-23)

- 📄 Clean ProjectBrief (`.claude/ProjectBrief.claude`) - structured 20-section specification document
- 🏷️ GitHub Milestones created for Phases 1.5 through 6
- 🏷️ 13 new GitHub labels (phase-1.5 through phase-6, security, testing, infrastructure, legal, auth, payment, integration)
- 📝 28 new GitHub Issues across 6 phases with detailed descriptions, scope, and acceptance criteria
- 📊 Updated PROJECT_STATUS.md with comprehensive phase-by-phase project plan with issue links
- 🤖 Updated `.claude/` memory and CLAUDE.md for current project state

### 🔍 Added - Codebase Audit Against Revised ProjectBrief (2026-03-23)

- 🔎 Thorough audit of all Phase 1 code against the clean ProjectBrief
- 📝 Detailed review comments posted on all 9 Phase 1 GitHub Issues (#1-#9)
- ✅ Closed #8 (Project Rebrand) as genuinely complete after verification
- 🔄 Reopened #1-#7, #9 — audit identified gaps that need tracking
- 🆕 Created 5 new gap issues from audit findings:
  - #39: Missing QR types (Facebook Messenger, Instagram, Rating/Review)
  - #40: JPEG XL output format support
  - #41: Remove closing PHP tags from include files
  - #42: Implement colourblind-friendly UI toggle
  - #43: Export branding PNGs from SVGs
- 📊 Updated PROJECT_STATUS.md Phase 1 section to reflect actual audit status (not blindly marked complete)

### 🚀 Added - SFTP Auto-Deploy GitHub Actions (2026-03-23)

- 🔄 GitHub Actions workflow (`.github/workflows/deploy.yml`) for automated SFTP deployment
- 🌿 `alpha` branch created for alpha development (deploys `public_html_dev_alpha/`)
- 🌿 `beta` branch created for beta development (deploys `public_html_dev_beta/`)
- 🌿 `main` branch deploys `public_html/` (production)
- 📦 All branches deploy server-wide shared folders and site-specific private folders
- 🗜️ JS/CSS/HTML/XML minification before upload
- 🔐 SSH key authentication (primary) with password fallback
- 🔧 Controlled via `SFTP_ENABLED` GitHub variable and GitHub Secrets
- 📝 GitHub Issue [#44](https://github.com/MWBMPartners/CueRCode/issues/44) created for tracking

### 🔢 Added - Automated Version Numbering & Build Info (2026-03-23)

- 🔢 `version-bump.yml` — auto-increments semver in `infoAppVer.php` on push (conventional commits: feat→minor, fix→patch, breaking→major)
- 🏷️ `release.yml` — creates GitHub Release on `v*` tag push (stable, beta, alpha, RC detection)
- 📝 `deploy.yml` updated to inject commit SHA, short SHA, date, and URL into `$app["Application"]["Version"]["Repo"]["Commit"]` before SFTP upload
- 🏷️ Production builds (main) automatically clear Development Status to NULL
- 🔧 Fixed `infoAppVer.php` key from `["Version"]["Version"]` to `["Version"]["Number"]` across all public_html variants

### ♿ Added - WCAG 2.1 AA Accessibility Compliance (2026-02-27)

- 🔗 Skip-to-main-content link on every page
- 🏷️ `aria-hidden="true"` on 29+ decorative FontAwesome icons and 14 inline SVGs
- 🏷️ `aria-label` on hex colour inputs and tab buttons for small screens
- 🏷️ `aria-pressed` toggle on all selection/toggle buttons (QR types, patterns, markers, frames)
- 📢 `aria-live="polite"` on preview container for dynamic state announcements
- ✏️ `autocomplete` attributes on dynamically rendered form fields (email, tel, url)
- 🔔 Toast notification ARIA roles: `role="alert"` for errors, `role="status"` for success
- 🎭 `prefers-reduced-motion` media queries for all animations (smooth scroll, fade, pulse)
- 🎯 Focus-visible indicators on theme toggle and outline buttons
- 📑 Proper heading hierarchy on error pages (descriptive `<h1>`, visual-only error code)
- 🏠 `<main>` landmark on offline page and installer
- 🌐 `lang="en"` on all fallback HTML blocks
- 🔘 Replaced `javascript:history.back()` with proper `<button>` on 404 page
- ♿ Accessible installer: status column header, icon text labels, `<main>` landmark

### 📦 Added - Third-Party Libraries & CDN Fallbacks (2026-02-27)

- 🐘 chillerlan/php-qrcode v5.0.5 (62 PHP files)
- 🐘 chillerlan/php-settings-container v3.2.1 (2 PHP files)
- 🐘 FPDF v1.86 with font definitions
- 🎨 Bootstrap 5.3.3 CSS and JS (CDN fallback)
- 🎨 FontAwesome 6.5.1 CSS and webfonts (CDN fallback)
- 📜 jQuery 3.7.1 (CDN fallback)

### 🔄 Changed - Project Rebrand: QRmy.Link → CueRCode (2026-02-27)

- 🏷️ Renamed project from "QRmy.Link" to "CueRCode"
- 🌐 Primary domain: CueRCode.net
- 🌐 Secondary domain: CueRCode.me (redirects to CueRCode.net)
- 🌐 Tertiary domain: QRmy.Link (redirects to CueRCode.net with web link QR function)
- 📁 Renamed GitHub repository from "QRcreator" to "CueRCode"
- 📁 Renamed site directory from `web/QRmy.Link/` to `web/CueRCode.net/`
- 📁 Renamed CSS/JS files: `qrmy.css` → `cuercode.css`, `qrmy-common.js` → `cuercode-common.js`, `qrmy-generator.js` → `cuercode-generator.js`
- ⚙️ Updated all PHP constants prefix: `QRMY_` → `CUERCODE_`
- 🎨 Updated all CSS custom properties: `--qrmy-*` → `--cuercode-*`
- 📜 Updated JavaScript namespace: `QRmy` → `CueRCode`
- 🔐 Updated session name: `QRMY_SID` → `CUERCODE_SID`
- 🔑 Updated API key prefix: `qrmy_` → `cuercode_`
- 💾 Updated service worker cache prefix: `qrmy-v1` → `cuercode-v1`
- 📄 Updated all URLs, email addresses, and documentation references

### 🧪 Added - Phase 1, Stage 7: Testing, Documentation & Polish (2026-02-27)

- 📱 PWA service worker (`sw.js`, 461 lines) with intelligent caching strategies
  - 🌐 Network-first for HTML pages, cache-first for static assets and CDN resources
  - 🚫 API requests excluded from caching, offline fallback page
  - 💾 Precaches critical app shell assets on install, cleans old caches on activate
  - 🔄 Stale-while-revalidate background updates for static assets
- 📴 Offline fallback page (`offline.html`, 288 lines) with self-contained styling
  - 🌙 Dark mode support via `prefers-color-scheme`, brand theming, retry button
  - 📦 Zero external dependencies (inline SVG icons, inline CSS)
- ⚙️ Service worker registration in shared footer template (`footer.php`)
- 🔒 Security review: XSS, SQL injection, dangerous function usage, CSRF protection verified
- ✅ PHP syntax validation passed for all 29 PHP files
- ✅ JavaScript syntax validation passed for all 3 JS files
- ✅ JSON validation passed for `openapi.json` and `manifest.json`
- 📄 Updated CHANGELOG.md, PROJECT_STATUS.md documentation

### 🔌 Added - Phase 1, Stage 6: REST API (2026-02-27)

- 🛣️ API v1 router (`api/v1/index.php`) with CORS, route matching, method validation
- 🔐 API authentication: X-API-Key header (external) + X-CSRF-Token (web UI AJAX) + anonymous fallback
- ⏱️ Rate limiting via `tblAPIRateLog` with per-minute/per-day windows, periodic cleanup
- 📤 `POST /api/v1/generate` - Full QR code generation with UUID, base64 data, download URL
- 👁️ `POST /api/v1/preview` - Quick PNG preview (300px, no DB save)
- 📥 `GET /api/v1/download/{uuid}` - File streaming with Content-Disposition and cache headers
- 📋 `GET /api/v1/types` - List active QR types with parsed formFieldsJSON schemas
- 📋 `GET /api/v1/formats` - List supported output formats with feature flags
- 💓 `GET /api/v1/health` - Health check with DB status, app version, PHP version
- 🔑 API key validation with HMAC-SHA256 hashing and timing-safe comparison
- 📊 Rate limit response headers (`X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Retry-After`)
- 📖 OpenAPI 3.0.3 specification (`openapi.json`) with full schemas and examples
- 📖 Swagger UI documentation page (`api/docs/index.php`) with CDN loading and dark mode support
- 📝 Request/response logging via `logActivity()`

### 🎨 Added - Phase 1, Stage 5: Responsive Web UI (2026-02-27)

- 🖥️ Main QR code generator page (`index.php`) with two-column responsive layout
- 📝 Dynamic form rendering from database-driven `formFieldsJSON` schemas
- 🎛️ Customisation tabs: Colors, Design (patterns/markers), Logo, Frame, Options
- 🔲 QR type selector grid with 21 types loaded from database
- 👁️ Live AJAX preview with debounced updates (`cuercode-generator.js`, 1,302 lines)
- 🛠️ Common JavaScript utilities: CSRF, AJAX wrapper, toast notifications, debounce, clipboard (`cuercode-common.js`)
- 🎨 Full responsive CSS with dark/light mode, print styles (`cuercode.css`, 1,266 lines)
- 🎨 CSS custom properties for brand theming (`--cuercode-primary`, `--cuercode-accent`, etc.)
- 🔲 QR preview container with checkerboard background for transparent QR codes
- 🖼️ Logo upload with FileReader preview and predefined logo grid
- 🖼️ Frame style selector with 7 visual mini-previews
- 🔳 Pattern/marker border/marker centre selection grids with inline SVGs
- 📄 Output format selector (PNG, SVG, JPG, WebP, GIF, PDF)
- 📏 Size slider, error correction level selector, quiet zone toggle
- 📥 Download functionality with format-specific file handling
- 🔄 Server-side form POST fallback for graceful degradation without JavaScript
- ❌ Error pages: 404 Not Found, 500 Internal Server Error
- ⚖️ Legal pages: Terms of Use, Privacy Policy
- 🏷️ 26 predefined logo SVG icons (social, messaging, payment, platform, utility categories)
- 🎯 Branding SVG assets: `favicon.svg` (QR pattern), `logo.svg` (brand teal)
- ⚙️ Updated `.htaccess` ErrorDocument paths for error pages

### 🔲 Added - Phase 1, Stage 4: QR Code Generation Engine (2026-02-27)

- 📦 QR payload builders for all 21 types (`fn_qr_payloads.php`, 1,523 lines)
- ⚙️ QR options builder mapping UI customisation to chillerlan QROptions (`fn_qr_options.php`, 845 lines)
- 🏭 Main generation orchestrator with 11-step pipeline (`fn_qr_generate.php`, 833 lines)
- 🖼️ Logo overlay for GD raster and SVG outputs (`fn_qr_logo.php`, 811 lines)
- 🖼️ Frame rendering with 8 styles for GD and SVG (`fn_qr_frames.php`, 813 lines)
- 🆔 RFC 4122 UUID v4 generation for QR code identification
- 💾 Database record saving with full customisation snapshot
- 📁 File system saving to `_uploads/qrcodes/` directory
- 👁️ Preview generation (smaller, PNG-only, no database record)

### ⚙️ Added - Phase 1, Stage 3: Core PHP Framework (2026-02-27)

- 🗄️ Database connection manager with MySQLi singleton (`db_connect.php`)
- 🔐 AES-256-GCM encryption with HKDF key derivation (`fn_encryption.php`)
- ⚙️ Configuration manager with request-lifetime cache and type casting (`fn_config.php`)
- 🚨 Custom error/exception/shutdown handlers logging to `tblErrorLog` (`fn_error_handler.php`)
- 📝 Activity logging to `tblActivityLog` (`fn_activity_log.php`)
- 🐛 Debug mode via URL parameter with config validation (`fn_debug.php`)
- ✅ Input validation: URL, email, phone (E.164), colour, JSON, file upload (`fn_validation.php`)
- 📤 JSON and XML response formatting with XSLT support (`fn_response.php`)
- 🛡️ CSRF token generation/validation with timing-safe comparison (`fn_csrf.php`)
- 🚀 Master bootstrap file loading all components in dependency order (`bootstrap.php`)
- 🖥️ Shared HTML header template with Bootstrap/FontAwesome CDN fallback (`header.php`)
- 🖥️ Shared HTML footer template with jQuery/Bootstrap JS CDN fallback (`footer.php`)
- 🔐 Secure session configuration with custom session name `CUERCODE_SID`

### 🗄️ Added - Phase 1, Stage 2: Database Schema & SQL Installation (2026-02-27)

- 📊 MySQL schema with 10 tables: tblSettings, tblErrorLog, tblActivityLog, tblQRCodeTypes, tblQRCodes, tblPredefinedLogos, tblAPIKeys, tblAPIRateLog, tblUsers (stub), tblOrganisations (stub)
- 🌱 Seed data: 52 default settings across 6 groups, 21 QR code type definitions with formFieldsJSON schemas, 25 predefined logo entries
- 🛠️ Web-based installer with Bootstrap UI, prerequisite checking, SQL execution, and lock file protection (`install/index.php`)

### 📐 Added - Phase 1, Stage 1: Project Foundation (2026-02-27)

- 📁 Initial project directory structure following the CueRCode architecture specification
- 📁 Server-wide and site-specific `_auth_keys/`, `_includes/`, `_functions/`, `_libraries/`, `_uploads/`, `_backups/` directories
- 🔒 `.htaccess` deny-all security files for all private directories (13 files)
- 🔐 Authentication credential templates (`auth_creds.example.php`) for server-wide and site-specific use
- 🌐 Master `.htaccess` for `public_html/` with URL rewriting, security headers, PHP settings, compression, and caching
- 🛣️ API `.htaccess` for RESTful URL routing (`/api/v1/*` requests)
- 📦 Custom PSR-4 autoloader (`_libraries/autoload.php`) replacing Composer for shared hosting compatibility
- 🧪 Development environment `.htaccess` files for alpha and beta access control
- ↩️ Redirection `.htaccess` for `public_html_redir/`
- 🚀 "Coming Soon" landing page (`public_html_landing/index.php`) with responsive design
- 📱 PWA manifest (`manifest.json`) with CueRCode branding
- 🤖 `robots.txt` with appropriate allow/disallow rules
- 🙈 Comprehensive `.gitignore` for PHP/MySQL development on macOS/Windows/Linux
- 📄 Project documentation: `README.md`, `CHANGELOG.md`, `PROJECT_STATUS.md`, `DEV_NOTES.md`
- 📌 `.gitkeep` placeholder files for empty directories tracked by Git
