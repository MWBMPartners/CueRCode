# CueRCode: getting ready for our own apps to use it

Written 2026-12-23 against `work-in-progress` at `a48c9f2`. Analysis only; nothing in the repository was changed.

**How to read the evidence labels**
- **Read**: I read it in the code. **Run**: I ran something and saw the result. **Inferred**: my reasoning, not proven.
- I had no database, web server or live site, so **no API request was made end to end**. That is the pilot's job (phase 2).
- Sizes: **S** = one or two files; **M** = several files plus tests; **L** = new tables or a new area.

## Owner answers already given (2026-12-23)

- Both strands (our-apps API and first public launch) are interleaved.
- **Go2My.Link is the first app** to connect. This replaces decision 5 in section 6.

## Bottom line
The API is broad, documented and well tested, but it is not ready for our apps yet. Five things matter most:

1. **Some finished work seems to exist only on another computer.** Issues #216 and #219 cite commits `e11ae57` (set-up wizard) and `d519dc1` (browser fixes). GitHub has neither. Building on top risks doing work twice.
2. **Codes made with an API key belong to nobody.** CueRCode does not record which app or account made them.
3. **Everything generated is kept for ever, readable, on the server**, including Wi-Fi passwords and contact cards. The privacy page says otherwise.
4. **There is no screen to give an app's account a bigger allowance.** Apps would be stuck on the Free plan.
5. **Nothing has ever been deployed by the current upload workflow** (per `docs/INSTALL.md`; the last 8 upload runs were all skipped).

Recommended route: each app's **server** holds its own key, ordinary (static) codes first, one pilot app on the alpha site, editable (dynamic) codes later.

---

## 1. What works today
| Area | State | Evidence |
|---|---|---|
| Make a code: 26 QR types, 11 barcode types, 6 file formats, logos, frames, bulk ZIP | Built | Read: route table, `api/v1/index.php` |
| Save, list, change, delete, download codes | Built, own codes only | Read: `fn_api_qrcodes.php` |
| API keys: make, list, replace, revoke; 8 permissions; stored only as a keyed hash; shown once | Built | Read: `fn_api_keys.php`, `fn_encryption.php` |
| Limits per key, with "try again after" headers | Built | Read: `fn_api_auth.php` |
| Errors: one shape, a code for each, 134 codes listed | Built, tested | Read: `openapi.json`; Run: `test_error_catalogue.php` |
| Versioning and retirement policy | Written | Read: `openapi.json` description |
| Swagger UI at `/api/docs/` with a local copy if the CDN fails | **Done.** CLAUDE.md still says it is outstanding (#103 item 2d); that note is stale | Read: `api/docs/index.php`, `assets/vendor/swagger-ui/` |
| Developer pages: quickstart, authentication, samples (curl, PHP, Node), errors, recipes | Built | Read |
| Editable (dynamic) codes | Built, switched off; need a live Go2My.Link | Read |

**Tests (Run).** `php tests/run.php` on this machine's PHP 8.3.6, which is **not a supported version**:
- As root: 14,697 of 14,702 passed, 5 failed.
- As an ordinary user: 14,701 of 14,703 passed, 2 failed. The three extra failures came from running as root.
- The two left are one old-PHP check (`test_php86_adoption.php`) and a guard that fails whenever anything before it fails.
- On GitHub, the merge into alpha (`af8f996`) passed on PHP 8.4, 8.5 and 8.6, and on MySQL 8.0.36, MySQL 8.4 and MariaDB 10.6.

---

## 2. Gaps that block integration

### 2.1 Signing in and ownership
| # | Gap | Evidence |
|---|---|---|
| A1 | **Codes have no owner.** The save step takes the owner from `$_SESSION['userID']`, which no code ever sets, so the owner is always empty until `/save` is called. The `apiKeyID` column exists but is never filled. Until saved, any signed-in caller or key that knows the code's id can download or claim it. Ids are random, so guessing is not realistic. | Read: `fn_qr_generate.php` `saveQRCodeRecord()`; `qrCodeIsDownloadableBy()` |
| A2 | **The activity log never records who did something**, for the same reason. | Read: `fn_activity_log.php` |
| A3 | **No sign-in for mobile or other websites.** `/auth/login` only sets a browser cookie, and wants a human-check token when that check is on. No token is returned. | Read: `fn_api_accounts.php`, `loginUser()` |
| A4 | **An app cannot say which of its users or records a code is for.** There is no reference field. | Read: `tblQRCodes`, `openapi.json` |

A3 does not block us if apps call CueRCode from their own servers (question 2).

### 2.2 Keys and limits
| # | Gap | Evidence |
|---|---|---|
| B1 | **No admin screen raises an app's limits.** `/admin/limits/` only changes `dynamic_codes`, and no code puts an account on a plan. A Free account gets 1 key, 30 calls a minute, 2,000 a day, 25 saved codes. | Read: `admin/limits/index.php`, `seed_data.sql` |
| B2 | **Raising a limit would not reach existing keys.** Limits are copied when the key is made; `syncApiKeyLimitsForUser()` is never called. | Read |
| B3 | **Replacing a key cuts the old one off at once**, so an app breaks until it is updated. | Read: `rotateApiKeyForUser()` |
| B4 | **No expiry date can be set**, though the check for one exists. Permissions cannot be edited. Usage per key is never counted. | Read |
| B5 | **A password reset switches off all of that account's keys** (decision 0013). Right for people, but it would take an app offline. | Read |
| B6 | Uptime checks without a key hit the 100-a-day limit on `/health`; one check a minute is 1,440 a day. | Read |

### 2.3 Behaviour
| # | Gap | Evidence |
|---|---|---|
| C1 | **Retrying can create duplicates.** No idempotency key (a label that makes a retry safe) on `/generate`, `/bulk-generate` or `/save`. | Read; #54 |
| C2 | **Downloads break the rules for other websites (CORS).** `handleDownload()` replaces the correct header with the raw setting: blank by default, or a whole list, which browsers reject. | Read: `fn_api_download.php` |
| C3 | Limit headers are not exposed to other websites' scripts, and show only the per-minute figure. | Read |
| C4 | Paging exists only on `/qrcodes`, by page number; fine for now. **Dynamic codes have no list route and no scan totals in the API.** | Read |
| C5 | No webhooks. Not needed for static codes. | Read; #54 |
| C6 | No ready-made client library; samples only. | Read |

### 2.4 OpenAPI against the real code
I compared every route and method, all 23 customisation fields, and the error statuses written directly in the handlers. **All 32 API route-and-method pairs match.** The three `/auth/{provider}` entries are deliberate: they are browser pages outside the API. Mismatches found:

| # | Mismatch |
|---|---|
| 1 | Dynamic code `state` can be `stopped_by_link_service`; the spec's list lacks it. |
| 2 | About 30 date fields are declared as standard date-times, but saved codes, dynamic codes and keys return `2026-12-23 10:00:00` (no "T", no time zone). Strict generated clients will fail. I did not check every export field. |
| 3 | 413 (too large) and 415 (wrong type) are missing on 7 routes: `PATCH /qrcodes/{uuid}`, `PATCH .../destination`, `PATCH /account/profile`, `POST /account/change-password`, `/account/erase`, `/keys`, `/keys/{id}/rotate`. |
| 4 | A wrong key on `/bulk-generate` gets 403 "missing permission", not 401 "invalid key". On `/types`, `/formats` and `/health` it is silently treated as no key. |
| 5 | The server address is only `/api/v1`, so tools outside the site have no full address to use. |
| 6 | Public text contains internal notes such as "decision 0047" and "#206 L2" (#219 item M7). |

Statuses raised by helper functions were not compared, so a contract test is in the plan (item 1.8).

### 2.5 What stops deployment
- Missing commits (point 1 above). Decisions 0092 to 0104 are cited in issues but are not in this repository; the last one here is 0091.
- `main` is 603 commits behind `alpha`.
- Owner set-up on DreamHost and GitHub: `docs/INSTALL.md` section 1a, a checklist of at least 16 steps. Email needs Microsoft 365 details and a timed job.
- #216 says the wizard must land before the first alpha upload. #218 (built-in updater) says the same, but still needs design; see question 7.
- The HTTPS redirect is written but switched off (`public_html/.htaccess`).
- 9 legal placeholders remain on the privacy and terms pages (#38). They block public use, not a private pilot.
- For dynamic codes only: live Go2My.Link, plus the two #220 faults, which that issue says block switch-on.

---

## 3. Security and data protection

### 3.1 Faults to fix
| # | Finding | Severity | Evidence |
|---|---|---|---|
| S1 | **Code contents are stored unencrypted, with no clean-up.** Nothing deletes old `tblQRCodes` rows, and picture files stay too. This contradicts privacy page section 7 ("only as long as needed to generate and deliver") and our own encryption rule. | High | Read |
| S2 | **Erasing an account leaves its static code contents behind.** Codes are only marked deleted; content and picture remain. A manual clean-up is described in `DEV_NOTES.md`. | High | Read: `fn_api_account.php` |
| S3 | **Private downloads are marked "public, keep for a day"**, so a shared cache may keep them. The picture can also change after an edit. | Medium | Read: `fn_api_download.php` |
| S4 | **The activity log stores the real browser session id**, and the 90-day clean-up does not clear it. Someone who could read the database could take over a live session. The error log already hides it. | Medium | Read: `fn_activity_log.php`, `fn_email.php` |
| S5 | **Wrong-key attempts are never slowed down.** The refusal comes before the limit check, and each one writes an error-log row. Guessing a key is not realistic; flooding the database is. | Medium | Read: `api/v1/index.php` |
| S6 | Limits allow everything through if the database check fails, and simultaneous calls can slip past. | Low | Read |
| S7 | The API does not refuse keys sent over plain HTTP. | Medium until HTTPS is forced | Read |
| S8 | Administrators have no second sign-in step (no authenticator code or passkey). | High before public launch | Read; #218 says the same |
| S9 | The public site allows inline scripts; the admin area does not. | Low | Read: `.htaccess` |
| S10 | `/health` tells anyone the PHP version. | Low | Read |

Already good (Read): Argon2id passwords, prepared statements, hashed keys, "not found" rather than "forbidden" for other people's codes, uploaded SVG logos screened for scripts, and a harmful-link check for dynamic codes (once its Google key is entered).

**Not verified:** the 16 code-scanning alerts and 1 vulnerability named in the handoff; earlier sessions could not open them.

### 3.2 UK and EU law
These are for the legal review (#38). Items marked * are my understanding of the law, not advice.
- **Roles.** When an app sends its users' details, decide which company is responsible and which only processes. If all apps belong to MWBM Partners Ltd, a written record may be enough; otherwise a contract is needed.*
- **Risk assessment (DPIA) and processing record.** None found in the repository. Do both before real personal data flows.
- **Data leaving the UK/EU.** The transfers section names Google and the human-check companies, not the web host. Confirm where DreamHost stores data and the legal basis.
- **Gravatar** receives a hash of members' email addresses but is not named (#219 item M9).
- **Retention periods** and UK/EU representative details are still placeholders.
- **Breaches.** The policy promises 72 hours; there is no written internal procedure (#37).
- **Complaints.*** UK law (Data (Use and Access) Act 2025) adds a duty to handle data complaints. Counsel to confirm dates and wording.
- **Harmful links.*** The EU Digital Services Act may apply to hosted redirects. The report page and one-working-day promise help; counsel to confirm.

---

## 4. Suggested improvements
**For our apps**
- `store: false` on `/generate`: draw it, return it, keep nothing. The best privacy gain for the least work.
- Return the picture file directly when asked, instead of base64 text inside JSON.
- An `external_ref` field and filter, so an app can find "the code for event 123".
- `GET /me`: which key this is, its permissions and what is left of its limits.
- Saved styles, so each app's codes always match its branding.
- A small PHP client file, no Composer, that handles retries.

**For people using the site**
- Land the #219 phone, dark-mode and barcode-tile fixes. They seem to be in the missing commits.
- Key page: last used, calls today, expiry warning, "replace with overlap" button.
- A scan check before printing: warn when colours, logo or size may not scan.
- Folders or tags and search in saved codes.

**For running the service**
- An admin page listing connected apps, their use and errors, with an off switch for each.
- A simple status page and an alert when timed jobs stop on the live site.

---

## 5. Build order
Security, money and personal data go to Opus (first-launch plan, section 2). Every item gets an Opus check, then Codex. "New" means a new issue is needed.

### Phase 0: clear the ground
| # | Item | Size / risk | Done when | Issue | Who |
|---|---|---|---|---|---|
| 0.1 | Find and push the missing local commits | S / High if skipped | `d519dc1`, `e11ae57` and decisions 0092+ are on GitHub, or confirmed lost | #216, #219 | Owner, then lead |
| 0.2 | Check and merge that work | L / Medium | Full tests, database tests and Opus check pass | #216-#220 | Opus |
| 0.3 | Read what the apps already expect. Search shows `cuercode_client.php` in iHymns and `web/_core/Qr.php` in WebMS-Intra; I did not open them because this session has no access to those repositories | S / Low | One page per app: calls made, data sent, volume | New | Sonnet |

### Phase 1: the least needed for a safe pilot
| # | Item | Size / risk | Main files | Done when | Issue | Who |
|---|---|---|---|---|---|---|
| 1.1 | **Ownership.** Record key and account on every code; fix the activity log's missing user (A1, A2). Must not use up "saved codes" places | M / High | `fn_qr_generate.php`, `fn_api_generate.php`, `fn_api_download.php`, `fn_api_qrcodes.php`, `fn_activity_log.php` | Another account's key gets 404 on download and save; website flow unchanged; saved count unchanged | New | Opus |
| 1.2 | **Keep less.** `store: false`, timed deletion of unsaved codes and files, real deletion on erase, encrypted contents (S1, S2) | L / High (deletes data) | `fn_qr_generate.php`, `fn_api_account.php`, cron, migration, `privacy.php` | Database tests show rows and files gone on time; dynamic and saved codes untouched; policy matches | #37 + new | Opus |
| 1.3 | **Download headers** (C2, S3) | S / Low | `fn_api_download.php`, `fn_response.php` | Allowed site works, others refused, private files never cached | New | Sonnet |
| 1.4 | **App accounts.** Admin screen for all limits; existing keys updated; resets do not silently kill an app's keys (B1, B2, B5) | M / Medium | `admin/limits/`, `fn_admin_limits.php`, `fn_features.php` | Admin raises an app to a chosen rate and its existing key obeys at once; change is logged | New (near #215) | Opus |
| 1.5 | **Key care.** Expiry, overlap when replacing, optional allowed server addresses, usage count (B3, B4) | M / Medium | `fn_api_keys.php`, `fn_api_auth.php`, account page, migration | Old and new keys both work during the overlap, then only the new one | #54 | Opus |
| 1.6 | **Abuse limits.** Slow down wrong keys, cap log rows, refuse keys over HTTP on live (S5, S7) | M / Medium | `api/v1/index.php`, `fn_api_auth.php` | 1,000 wrong keys write few rows and get 429 | New | Opus |
| 1.7 | **Hide session ids** in the activity log and clean old rows (S4) | S / Low | `fn_activity_log.php`, migration | No raw id is stored | New | Sonnet |
| 1.8 | **Correct the spec** (2.4) and add a contract test | M / Low | `openapi.json`, response builders, `tests/` | The test fails when code and spec differ | New | Sonnet |
| 1.9 | **Safe retries** (C1) | M / Medium | `api/v1/index.php`, new table | Same label twice gives one code and the same answer; different body gives 409 | #54 | Opus |
| 1.10 | **App reference**, `GET /me`, PHP client, integration guide | M / Low | `fn_api_generate.php`, `developers/` | A sample app makes, finds and downloads a code using only the guide | New | Sonnet |

1.3 and 1.7 are quick wins. Start 1.1 before 1.2, 1.4 and 1.10, which touch the same areas.
For item 2 in the spec, standard dates are strictly a format change; do it now, before any outside user depends on v1.

### Phase 2: alpha and one pilot app
| # | Item | Size / risk | Done when | Issue | Who |
|---|---|---|---|---|---|
| 2.1 | Owner set-up, dry run, first alpha upload | M / High | `/health` healthy; sign-up email arrives | #13, #210 | Owner + lead |
| 2.2 | Live API checks: every route, limits, bad keys, large files | M / Medium | Results recorded; faults fixed | #17, #18 | Sonnet, Opus check |
| 2.3 | Connect the pilot app. Its account must be ticked as a tester (decision 0077) | M / Medium | An agreed trial period with no lost or duplicate codes | New, in both repositories | Sonnet |
| 2.4 | Risk assessment, processing record, breach procedure | M / Medium | Signed off by owner | #37, #38 | Opus drafts, counsel checks |

### Phase 3: live, and the other apps
| # | Item | Size / risk | Done when | Issue | Who |
|---|---|---|---|---|---|
| 3.1 | **Built 2026-12-26 (decision 0139; review owed).** Second sign-in step for administrators (S8) | L / High | No admin page opens without it; recovery codes work | New | Opus |
| 3.2 | HTTPS redirect, legal text, promotion to `main` | M / High | Placeholders gone; owner approves | #38 | Owner + lead |
| 3.3 | Connect the remaining apps, one at a time | M each / Low | As 2.3 | New for each | Sonnet |

### Phase 4: later
| # | Item | Size / risk | Issue | Who |
|---|---|---|---|---|
| 4.1 | Dynamic codes on; list route and scan totals in the API (totals only, decision 0033) | L / High | #27, #33, #209, #220 | Opus |
| 4.2 | Webhooks | L / Medium | #54 | Opus |
| 4.3 | Acting for a signed-in user, through SIGNula | L / High | #28, #55 | Opus |
| 4.4 | Remaining section 4 improvements | S-M / Low | New | Sonnet |

---

## 6. Decisions needed from the owner
Existing decisions were searched; none of these is already answered. The recommended option is first.

1. **Is there unpushed CueRCode work on your computer?** (a) **Push it to a separate branch now, before anything else is built.** (b) It is lost: we rebuild from the issues. *Why (a): it includes the wizard and the browser fixes.*
2. **How should our apps connect?** (a) **Each app's own server holds its key.** (b) People sign in to CueRCode through each app. (c) Keys inside web pages or mobile apps. *Why (a): secure and nearly ready. (b) needs SIGNula work. (c) is unsafe, because anyone can copy the key.*
3. **Who owns the codes?** (a) **One CueRCode account per app.** (b) One company account with a key per app. *Why (a): one app can be limited, switched off or audited alone. The organisation tables exist, but keys do not use them yet.*
4. **How long are unsaved codes kept?** (a) **30 days, and apps may choose "do not store".** (b) 24 hours. (c) 90 days. *Why (a): time to download again, without keeping personal details for ever.*
5. **Which app goes first?** (a) **WebMS-Intra.** (b) iHymns. *Why (a): its name suggests internal use, so mistakes would affect fewer people. Please confirm. Both already contain QR code files.*
6. **Static codes first?** (a) **Yes; dynamic codes follow when Go2My.Link is live.** (b) Wait for both. *Why (a): it fits decision 0028 and removes the biggest outside dependency.*
7. **Must the built-in updater (#218) come before the first alpha upload?** (a) **No, move it later; keep the wizard.** (b) Yes, as the issue says now. *Why (a): it lets the site rewrite its own files, still needs design, and the GitHub upload already does the job.*
8. **How long should app keys last?** (a) **12 months, with a 7-day overlap when replaced.** (b) No expiry. *Why (a): a forgotten key stops working by itself.*
9. **When is the administrators' second sign-in step required?** (a) **Before public launch, not before the alpha pilot.** (b) Before any upload. *Why (a): alpha is limited to named testers. It shares the live database, though, so choose (b) if real member data will be there first.*

## Added 2026-12-24: emergency Global Admin recovery (#234, decision 0116)

Build now, ahead of the second sign-in step (3.1). When 3.1 is built, recovery must also reset that step. Later: the same file method for the first Global Admin on a new site; recovery for client organisation admins once organisations exist (two admins, proof, waiting period, notice, no staff sign-in as them).
