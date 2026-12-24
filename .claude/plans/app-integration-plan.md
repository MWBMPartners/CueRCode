# Plan: the app's own reference, "who am I", a PHP client and a guide (item 1.10)

Written 2026-12-24 against CueRCode `951bb49`. Planning only; no tracked file was changed.
**Read** = seen in the code. **Run** = I ran it and saw the result. **Inferred** = my reasoning, not proven.
Not run: any database, any call over the web, PHP 8.4+ (this machine has 8.3).

Copies read, newest branch of each: Go2My.Link `66801c3` (ten later commits known by title only), WebMS-Intra `alpha` `df2ccf3`, iHymns `alpha` `f099fed`, NetPLAYERapp `alpha` `bc1fb49` and `work-in-progress` `8b2112d`.

## 1. In short
- **For ordinary codes the API lacks two small things:** an app's own reference on a code, and `GET /me`. The client and the guide are the rest of the item.
- **Go2My.Link has no code that calls CueRCode - and that is correct, not a gap.** The owner corrected this plan's question 1, in these words: "It is more the opposite in that CueRCode will use Go2My.Link if creating a QR Code for a web link." The follow-up question settled the scope (no longer "being confirmed"): **every** web-link QR code goes through a Go2My.Link short link, not only an editable/dynamic one and not left to the person making the code (decision 0127). The full plan for this is `.claude/plans/web-link-short-links-plan.md`; its §9 records six further answers (decisions 0128-0133). This plan's own suggested use below (§2, "Go2My.Link (first)") was my guess before any of that was known, and is superseded by it.
- **iHymns is the only app with a finished client, and it would fail on its first real use.** It asks for SVG pictures but cannot read our SVG answer. The fix is in iHymns.
- **WebMS-Intra calls an address CueRCode never had** (`/register`). What it wants is a dynamic code with scan counts, so it depends on phase 4.
- **NetPLAYERapp has no use for QR codes** in its code or documents. Nothing to build.
- Four stages, one add-only database upgrade (`0064`), four questions. No question blocks stages 1 to 3.

## 2. What each app needs
### Go2My.Link (first)
| Fact | How known |
|---|---|
| No call to CueRCode anywhere; its own data list says "I found no code calling it" | Read |
| Its status page says QR codes are "excluded from project - separate first-party service with future integration" | Read |
| Its own plan for "our apps" (#443) covers apps calling **it**, with CueRCode as the first caller | Read |
| A visit with `?src=qr` on the short address is already recorded as a scan, even with no CueRCode number | Read |
| CueRCode refuses go2my.link, g2my.link and lnks.page as the destination of a dynamic code | Read: `fn_redirects.php` |

**Suggested use (Inferred) - SUPERSEDED, see §1:** this guessed at a "QR code" button on each short link, drawing an ordinary code holding the short address plus `?src=qr`. The owner's actual answer is wider: CueRCode uses Go2My.Link for every web-link code it is asked to make (not only Go2My.Link's own short links), per decision 0127 and `.claude/plans/web-link-short-links-plan.md`. Kept here as a record of the earlier guess, not as the design.

| Need | State |
|---|---|
| Make, download, restyle, delete; repeat safely; keep until deleted without using a "saved codes" place (`keep_days: -1`) | Built |
| Find "the code for link 123" again, and delete it when the link's owner asks | **Missing: stage 1** |
| A "Test connection" button that makes no code | **Missing: stage 2** |
| Bigger limits for its account | Built (`/admin/limits/`); a Global Admin must set them |

Rules for its side: following a short link must never depend on CueRCode. The key for calling CueRCode is separate from the key CueRCode uses to call it. Do not store our code id in `qrCodeExternalUUID`: that column marks links CueRCode owns.

### WebMS-Intra
| Fact | How known |
|---|---|
| It draws its own codes, and since October they can be read by a scanner. It does not need CueRCode for ordinary codes | Read (its own notes say so; I did not test it) |
| If switched to CueRCode it sends `POST /register` with `Authorization: Bearer` and expects `tracking_url` | Read |
| We have no such address and accept only `X-API-Key`, so it would quietly fall back to an untracked code | Read, both sides |
| Its own settings page says to change this "once the project ships its public spec" | Read |
| Its example sends **invitation links**. Calendar-feed addresses hold a secret token | Read |

**Do not add `/register` to CueRCode**; change WebMS-Intra to `/generate` with `dynamic_url`. The answer's `dynamic.short_url` is its "tracking address". It still needs, all in phase 4.1:
1. Dynamic codes switched on, with Go2My.Link live.
2. Safe repeats for dynamic codes (refused today). Without them each lost answer uses a place for good.
3. The app reference on dynamic codes, so showing a page twice does not make two codes.
4. Scan totals and a list of dynamic codes in the API (neither exists).

**Safety rule for the guide:** only public addresses may become dynamic codes. The destination is stored unencrypted (0110) and is sent to Google's link check. Never send invitations, calendar feeds, sign-in links or two-factor keys.

### iHymns
| Fact | How known |
|---|---|
| Server-side client, a cache of its own (90 days), settings page and connection test all exist; no key yet (#2112) | Read |
| **It accepts only `data:...;base64,...`. For SVG we return the drawing itself, as our API description says.** Every screen that shows a code asks for SVG | Read; **Run**: our real SVG answer fails its pattern, our PNG passes |
| Its connection test also asks for SVG, so it would report "bad response" with a good key | Read |
| It never sends `store: false`, so each new picture is also kept 30 days here, including links to join a live service | Read |
| Anyone can ask its public `/qr` address to encode any text, which spends its daily allowance | Read |

**Nothing is missing from the API.** Changes in iHymns: accept SVG text; send `"store": false`; test with `GET /me`; allow only its own addresses. **Do not change our SVG answer:** it is documented, and others may rely on it.

### NetPLAYERapp
No mention of QR codes or CueRCode in either branch or its issues (searched). It needs PHP 8.5+ and no Composer, which the client file will suit. Wait for a named use (question 4).

## 3. Design
### The app's own reference: `external_ref`
- Optional on `/generate` and `/barcode`; can be changed or cleared with `PATCH /qrcodes/{uuid}`. Shown in the make, repeat, save, list and single-code answers, and in "Download my data".
- 1 to 100 characters: letters, digits and `. _ : / -`. No spaces and no `@`, which keeps out names and email addresses. Capitals matter.
- **Not unique.** One link may have a PNG and an SVG. Lists give the newest first. Preventing duplicates is the job of `Idempotency-Key`, which already covers every field of the request (Read).
- Find with `GET /qrcodes?external_ref=link:123&saved=all`. `saved=all` is new. Today's default lists saved codes only, so an app would not find a code it had just made.

| Choice | Why | Rejected |
|---|---|---|
| Stored readable, like a code's label | It must be searchable and is a record number, not contents (0106) | A scrambled copy: safer, but support staff could not trace a problem |
| Emptied when the code is deleted or the account erased | It can point to a person in the app; the bare record stays (0120, 0124) | Keeping it for tracing |
| Shown only to the account that made or saved the code | Anyone may read a **public** code's details, and they must not see it | Treating it like the label, which they do see |
| Refused, never ignored, when it cannot be kept: `store: false`, `dynamic_url`, no account, or before the upgrade | An app must not believe a code can be found when it cannot | Silently dropping it |

**Upgrade `0064_app_reference`:** one empty column on `tblQRCodes` and two ordinary indexes (account plus reference, for made and for saved codes). It only adds (0074).

### `GET /me`
For API keys only, any permission. It answers: the key's name and first characters, permissions, end date, whether this is the **old** secret of a replaced key and its last day; calls left this minute and today; saved codes used and allowed; keeping-time range; whether dynamic codes are on; and which copy of the site answered.
- Never the email address, account number, other keys or the key itself.
- It counts as a call and as a use, so it moves the 12-month end date (0107). The guide must say: call it from a "Test connection" button, **not on a timer**, or an abandoned key would never end.

### The PHP client: one file, no Composer
- PHP 8.4 to 8.6, full notation. All four apps support 8.4 or need 8.5 (Read).
- Does: make, make without keeping, find by reference, download, change, delete, who am I. It always gives back picture **bytes and type**, so no app meets the SVG difference again.
- Adds an `Idempotency-Key` to each kept code and uses the same one on every retry. Waits as `Retry-After` says, within one total time limit the app sets.
- Safety: https only, certificates checked, no redirects followed, answer size limited, key never in an error or log.
- One master copy in CueRCode, handed out from `/developers/php-client/` with a version number and fingerprint. iHymns may keep its own client.

## 4. Stages
Each stage updates `openapi.json`, developer pages, CHANGELOG, handoff and its issue. Then an Opus check, then Codex.

**Stage 1 - `external_ref`. Size M. Upgrade `0064`. Opus builds it: it touches privacy and erasure.** **BUILT 2026-12-24** (review owed; proven on MariaDB 10.11 only, so criterion 6 is a written gap: MySQL 8.0 and 8.4 and MariaDB 10.6 not run). `install.sql` left as it is, like every upgrade since 0046.
Files: the upgrade, `install.sql`, `fn_qr_generate.php`, `fn_barcode_generate.php`, `fn_api_generate.php`, `fn_api_qrcodes.php`, `fn_code_retention.php`, `fn_api_retry.php`, `fn_api_account.php`, `privacy.php`, tests.
Accept when (real database):
1. A code made with a reference is found by it, saved or not. Another account gets an empty list for the same reference.
2. Another account reading a public code never sees the reference.
3. Deleting, expiry and erasure each empty it. The data download includes it.
4. The same label and request give back the same code and reference; the same label with another reference gives 409.
5. Each case that cannot be kept is refused and makes no code. Before `0064`, calls without a reference work as today.
6. The upgrade and these tests pass on MySQL 8.0, 8.4 and MariaDB 10.6, or the gap is written down.

**Stage 2 - `GET /me`. Size S. No upgrade. Sonnet.** **BUILT 2026-12-24** (review owed).
Accept when: numbers match the limits screen and the real count; an old secret says so; a website session, a wrong key and plain HTTP are refused; no email address appears; the contract test calls it.

**Stage 3 - PHP client and sample app. Size M. Sonnet; Opus checks retries and key safety.** **BUILT 2026-12-24** (review owed; run on PHP 8.3.6 only, so PHP 8.4, 8.5 and 8.6 are a written gap).
Accept when, against the real API: PNG, SVG and PDF all come back as correct bytes; an answer lost on the way, then retried, leaves **one** code; 429 and 503 are waited for, 400, 401 and 403 are not retried; an http address or bad certificate is refused; no error text holds the key. Run on PHP 8.4, 8.5 and 8.6.

**Stage 4 - Integration guide. Size S. Sonnet.** **BUILT 2026-12-24** (review owed; the guide's own program and curl lines were run as written, but nobody new to the code has tried it yet). New `/developers/integration/`: account and key set-up, test site, references, keeping times, what never to send, replacing a key, what to do when CueRCode is down. "Planned integrations" is corrected to match.
Accept when: someone who has not seen the code makes, finds and downloads a code using **only** the guide; the polish check reports 0; pages seen at six widths, light and dark.

**Then, in the apps' own repositories (item 2.3):** Go2My.Link's button once question 1 is answered, and the iHymns fixes, which can start now. On a test site, the app's CueRCode account must be ticked as a tester (0077).
**Before real personal data:** encryption on every copy, live included (0112).

## 5. Questions for the owner
Decisions 0105 to 0124 do not answer these. Questions 1-3 are now ANSWERED (question tool, 2026-12-24); only question 4 is still open.
1. **What should Go2My.Link use CueRCode for?** **ANSWERED, and corrected:** it is the other way about - CueRCode uses Go2My.Link, not Go2My.Link CueRCode, when creating a QR code for a web link, and this covers EVERY web-link code, not only "a QR picture for each short link" as this plan's recommended option (a) had guessed. See decision 0127 and `.claude/plans/web-link-short-links-plan.md` (its own §9 has six further answers, decisions 0128-0133).
2. **May iHymns go before WebMS-Intra?** **ANSWERED (a), as recommended:** yes - it needs only small fixes, while WebMS-Intra waits for dynamic codes. See decision 0125.
3. **WebMS-Intra is given to organisations as an install file. Who holds the CueRCode account?** **ANSWERED (a), as recommended:** one account for each installation - a leaked key affects one organisation and can be switched off alone. See decision 0126.
4. **What should NetPLAYERapp use QR codes for?** Still open. (a) **Nothing until you name a use (recommended).** (b) Name one now, such as sharing a station, and it joins the list.

**Owner actions, not decisions:** create each app's CueRCode account with a mailbox someone reads, and raise its limits.

## 6. Main risks
| Risk | Guard |
|---|---|
| Apps put personal details in the reference | Limited characters, the guide's rule, emptied on deletion |
| Go2My.Link and CueRCode each wait on the other | Short time limits; no link visit ever calls CueRCode |
| `0064` clashes with your unpushed work | The upgrade tool stops and changes nothing if two files share a number |
| Copies of the client drift apart | Version and fingerprint on the download page |
