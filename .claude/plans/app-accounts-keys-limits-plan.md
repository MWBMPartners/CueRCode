# Plan: app accounts and limits (1.4), key expiry and replacement (1.5), abuse limits (1.6), safe retries (1.9)

Written 2026-12-24 against `580fc15` on `work-in-progress`. Planning only; no tracked file was changed.

**Evidence labels.** **Run** = I ran it and saw the result (scratch MariaDB 10.11, PHP 8.3, real API over HTTP). **Read** = seen in the code. **Inferred** = my reasoning. Not run: MySQL 8.x, MariaDB 10.6, PHP 8.4+, the real server.

## 1. In short
- Build in five stages. Stages 1 and 2 need no database upgrade.
- Two database upgrades, both add-only: `0060` (key expiry) and `0061` (safe retries). `0048`-`0059` stay free for the owner's unpushed work.
- **No existing key can expire suddenly:** every key gets a full 12 months from the day the upgrade is applied, even one unused for years.
- Some of 1.6 is already done (#230), and 1.9 is much smaller than first thought.
- Two questions for the owner (section 6). Neither blocks stages 1 to 3.

## 2. What exists now
| # | Fact | How known |
|---|---|---|
| 1 | A Global Admin can set one person's own number for **any** plan limit, with a reason and a change-log entry. The screen only offers dynamic codes. | Read: `fn_admin_limits.php`, `admin/limits/index.php` |
| 2 | That number only raises the plan's number, and is ignored while a payment is overdue (0045). | Read: `resolveLimitWithOverride()` |
| 3 | A key keeps the limits copied when it was made. `syncApiKeyLimitsForUser()` would refresh them, but nothing calls it. | Read |
| 4 | Free plan: 1 key, 30 calls a minute, 2,000 a day, 25 saved codes. | Read: `seed_data.sql` |
| 5 | No screen edits a plan's own limits (#215, planned after first launch by 0023). | Read |
| 6 | A fixed end date (`expiresAt`) is already enforced in two places, but nothing ever sets it. | Read: `validateAPIKey()`, `siteCopyApiKeyOwner()` |
| 7 | `lastUsedAt` is updated on every use. `requestCount` is **never** updated: still 0 after 60 calls. | Run |
| 8 | Replacing a key overwrites it, so the old one stops at once. Unlike making a key, it does not re-check the sign-in under a lock. | Read: `rotateApiKeyForUser()` |
| 9 | Refused keys already have their own limit by address: 60 wrong keys gave 10 "wrong key" and 50 "too many". | Run |
| 10 | **Every refusal still writes to the error log, even "too many".** 60 unknown keys wrote 60 rows; 60 expired keys wrote 120. | Run |
| 11 | Calls with **no** key are never limited: 60 calls, 60 refusals, 60 error rows. | Run |
| 12 | Each successful `/generate` writes 3 activity-log rows (60 calls, 180 rows). Only email rows are ever deleted from that log. | Run; deletion Read |
| 13 | Keys sent over plain HTTP are accepted. | Run |
| 14 | A forgotten-password reset switches off all keys (0013), and the page says so before the button. An ordinary password change leaves keys alone (0016). | Read |
| 15 | The anonymous and website-call limits are stored settings with no admin screen. | Read |
| 16 | The same `/generate` request sent 60 times makes 60 codes. | Run |
| 17 | `/save` is already safe to repeat for the same account. `/bulk-generate` keeps no record, so repeating it leaves no duplicates. | Read |
| 18 | The upgrade runner allows gaps and late lower numbers, and refuses to run anything if two files share a number. | Read: `fn_migrations.php` |

## 3. Upgrades and existing keys
**Numbering.** `0060_api_key_expiry` and `0061_api_retry_labels`. This follows two earlier choices: `0028`-`0039` were left free for other work, and decisions jumped to 0105. If the unpushed work also uses `0046` or `0047`, the runner stops with a clear message and changes nothing; the file not yet applied anywhere is renumbered.

**`0060` adds to `tblAPIKeys`** (the upgrade checker accepted the first two columns and the index - Run):
| Column | Meaning |
|---|---|
| `unusedCountFrom`, date, never empty, default "now" | The 12 months never count from earlier than this. |
| `replacedByKeyID`, number, may be empty, indexed | Set only on an old key in its 7-day overlap: the key that replaced it. |
| `expiryReminderAt`, date, may be empty | When the last reminder was queued. |
| `lastRefusedAt`, date, may be empty | Last time this ended key was tried. Replaces an error row per attempt. |

**Why existing keys are safe.** Adding a date column with the default "now" gives every existing row the moment of the upgrade: **Run** on MariaDB 10.11, on one row with an empty date and one dated 2024. The upgrade rewrites no existing data, so a test site may apply it (0074). It **must** also be proven on MySQL 8.0, 8.4 and MariaDB 10.6 in `migrations_real_mysql.php` before release.

**Before `0060` is applied** everything works as today: keys do not expire, replacing cuts off at once, and the page says so.

## 4. The rules to build
**When a key ends:** at the earlier of
1. its fixed end date, if it has one (today's rule; used for the overlap), and
2. 12 months after the later of its last use and `unusedCountFrom`.

The second date is worked out, never stored, so changing the setting applies at once and nothing is rewritten on each use. **One shared function** gives the rule to every place that needs it, so the API, the test-site gate, the screens and the emails cannot disagree.

**Replacing a key.** The key keeps its number, name, permissions and history and gets a new secret. The **old** secret moves to a new row that ends 7 days later. I compared three ways:
| Option | For | Against |
|---|---|---|
| **A. Old secret moves to its own row (chosen)** | Uses the end-date check every copy already has, so older copies honour it. Shows whether the old key is still in use. Replacing twice cannot cut off a working app. | One extra row per replacement |
| B. Keep the old secret in a second column | No extra row | Replacing twice kills the key the app still uses. Older copies ignore it. |
| C. New row for the new key | Simple | The key's number changes, which breaks the published API |

- Old and new share **one** allowance (calls count against the surviving key), and the old one does not use up a key place.
- An ended key is never revived by replacing it; only the new secret works.
- The page offers two clear choices: "Keep the old key working for 7 days" (default, 0107) and "**Stop the old key now** - choose this if someone else may have it".
- Revoking a key also ends its old one. A password reset, suspension or erasure already covers every key of the account.

**Settings (Global Admin, live site only, the same for every copy because keys are shared):** unused months (12), overlap days (7, 0 = none), reminder days ("30, 7, 1"). Shortening the 12 months needs a confirm tick showing how many keys would end now.

**Test sites (0071-0090).** Limits, expiry and ending a key can be changed there only for test accounts (0078). A test site applies the stricter limit (already built). Using a key on a test site counts as use, as it does today. Only live sends reminders.

## 5. Stages
Opus builds each one (security); then an Opus check, then Codex. Each stage also updates `openapi.json`, `/developers/`, `docs/INSTALL.md`, CHANGELOG and handoff, and gets the polish check.

### Stage 1 - Limits that a Global Admin sets and keys obey at once (1.4). No upgrade. Size M
**Files:** `admin/limits/index.php`, `fn_admin_limits.php`, `fn_api_auth.php`, `fn_api_keys.php`, `fn_features.php`; tests.
- The limits screen gets a list of every limit the plans have, with plain names: calls a minute, calls a day, API keys, saved codes, codes per bulk request, dynamic codes. A new limit added to a plan appears by itself.
- On each call, a key's limits are read from its account's current plan and own number. The stored copy is used only if the plan cannot be read, and is refreshed on save for older copies of the program.

**Accept when:**
1. A Free account is raised to 120 a minute and its **existing** key gets 120 on the next call; removing the number returns it to 30.
2. An overdue payment ignores the raise. A number below the plan's changes nothing.
3. Every change has a reason and a change-log row; a non-admin, or a test site acting on a real member, is refused.
4. If the plan cannot be read, the key keeps its stored limits and is not cut to the anonymous ones.

### Stage 2 - Abuse limits (1.6). No upgrade. Size M
**Files:** `fn_response.php`, `fn_api_auth.php`, `fn_api_accounts.php`, `api/v1/index.php`, `fn_admin_settings.php`, `fn_site_copy_values.php`; tests.
- Routine refusals (wrong key, no key, too many, unknown address, wrong method) stop writing error rows. The request log already counts refused keys, up to the limit, and clears itself after 24 hours.
- **Refuse any key sent over plain HTTP**, before looking it up: `403 HTTPS_REQUIRED`, "treat this key as exposed and replace it". Every copy does this, because all copies share the same keys. PHP's built-in test server is exempt. It trusts only the web server's own flag, like admin recovery.
- New settings section "API": the anonymous, website-call and refused-key limits. On a test site the stricter value applies.
- If the owner agrees to question 2: a daily live job deletes routine API call records after the set days.

**Accept when:**
1. 1,000 calls with an unknown key, an ended key or no key write **0** error rows and at most the limit in request-log rows.
2. A working key from the same address still works during that flood (true today; keep it).
3. A real fault (500, 503) is still logged.
4. A key over HTTP is refused and its "last used" does not change; over HTTPS it works.

**Check before launch:** if Cloudflare is set to talk to our server over plain HTTP, every key would be refused. Add a check to `docs/INSTALL.md`.
**Left as is:** a burst of simultaneous calls can slip slightly past a limit, and limits allow calls through if the count cannot be read (S6, Low).

### Stage 3 - Expiry and overlap (1.5). Upgrade `0060`. Size L
**Built 2026-12-24.** The end date is stored (0119), so `0060` has more columns than section 3 lists; see `DEV_NOTES.md`, "When an API key ends".

**Files:** the upgrade; `fn_api_keys.php`, `fn_api_auth.php`, `fn_site_copy_accounts.php`, `fn_admin_settings.php`, `fn_site_copy_values.php`, `account/index.php`, `cuercode-account.js`, `fn_api_account.php` (data download); tests.
- The two rules in section 4. `requestCount` is counted in the update that already runs on each call.
- Replacing happens in one transaction with the same sign-in check as making a key (closes fact 8).
- An ended key answers `401 API_KEY_EXPIRED` with the reason. Only someone holding the full key can see this. Wrong, revoked and suspended keys keep today's answer.
- `expires_at` shows the real end date; new fields are only added. An ended key no longer uses up a key place.

**Accept when (real database, clock moved by changing dates):**
1. A key last used 3 years ago, and one never used, both work after the upgrade and end 12 months after it.
2. A key used in month 11 works in month 22; unused for 12 months it is refused by the API **and** the test-site gate.
3. After replacing, both secrets work and share one allowance; after 7 days only the new one works.
4. Replacing twice within 7 days leaves the first secret working to its own end.
5. "Stop now", revoke and password reset each end old and new at once, also when a reset runs at the same moment as a replacement.
6. Without `0060`, all today's key tests pass unchanged.

### Stage 4 - Seeing and being warned (1.5). No further upgrade. Size M
**Built 2026-12-24.** Recipients and days are settings (0117); see `DEV_NOTES.md`, "When an API key ends".
**Files:** new `admin/api-keys/index.php` and `fn_admin_api_keys.php`, `admin_nav.php`, `admin/index.php`, `account/index.php`, `process_email_queue.php` (new step, live only); tests.
- **Admin page:** every key with account, name, first characters, permissions, limits, calls in the last 24 hours and in total, last used, **end date and why**, and "still being tried after it ended". Filter: ending soon. A Global Admin can end a key, with a reason, a fresh password and a change-log row. The admin home shows how many end within 30 days.
- **Account page:** the same facts for your own keys, and the old key's last day and last use.
- **Emails:** before a key ends, once when it has ended, and one the day before an overlap ends if the old key was used in the last 2 days. They use the existing notice email. The secret is never included, only the name and first characters.

**Accept when:**
1. Each reminder goes once, even if the job runs every minute or misses days. Using the key cancels the rest and starts a new round next time.
2. Nothing goes to suspended or erased accounts, or from a test site. If the email could not be queued, it is tried again.
3. The admin page is view-only on a test site, except for test accounts.

### Stage 5 - Safe retries (1.9). Upgrade `0061`. Size M. After stage 3
**Built 2026-12-24.** A dynamic code refuses the header until labels cover it; see `DEV_NOTES.md`, "Sending an API request again".
Smaller than planned: only `/generate` and `/barcode` need it (fact 17). `"store": false` keeps nothing, so repeating it is harmless.
- An app may send an `Idempotency-Key` header: its own label for the request. The same label and request give back the **same code** without making another.
- A new table keeps the account, site copy, a scrambled label, a keyed fingerprint of the request, the code's id and a date. It **never keeps the answer or the contents** (0106); the picture is read from the stored code.
- The label belongs to the account, not the key, so a retry still works after a key is replaced. Labels are kept 24 hours (a setting).

**Accept when:** 20 simultaneous calls with one label make 1 code; the same label with a different request gives 409; a failed first try frees the label; another account's same label is separate; a label whose code was deleted gets a clear refusal; no header behaves as today.
**Before dynamic codes open to API keys:** labels must cover them too, because each one uses a place for good.

## 6. Questions for the owner
Decisions 0001-0116 were searched. The owner has answered neither. On question 2, decision 0043 (chosen by the lead, the owner may overrule) keeps these entries for ever; it is raised again because the growth has now been measured.

1. **Who gets the reminder emails?**
   - **(a) The account's own email address, 30, 7 and 1 days before; Global Admins see it on their screens (recommended).** The person who can fix it is told, and admins are not emailed about every customer's key.
   - (b) Also email every Global Admin about every key. Nothing missed, but noisy as customers grow.
2. **May routine API call records be deleted after a time?** Today they are kept for ever, 3 rows for each code made; 2,000 codes a day is about 2 million rows a year.
   - **(a) Delete after 90 days; a Global Admin can change it (recommended).** Matches how long visitor details are kept.
   - (b) Keep for ever. Full history, but a growing database and more personal data held.
   - (c) 12 months. A longer trail for disputes.

**Owner actions, not decisions:** say whether the unpushed work contains database upgrades and their numbers; make the Go2My.Link account with a shared mailbox someone reads; set its limits (suggested start, the Pro numbers: 120 a minute, 20,000 a day, 500 saved codes, and 2 keys).

## 7. My choices (the owner may overrule)
- **Password reset still switches off an app's keys.** 0013 decides this, the page already warns, and an ordinary password change does not do it. Not asked again.
- **Fixed server addresses per key: later.** They would limit a stolen key, but a shared host's address can change and take the app offline.
- **Editing a key's permissions: not included.** Make a second key instead.
- **Plan limits screen stays with #215.** Until then only per-account numbers can be changed on screen.

## 8. Main risks
| Risk | Guard |
|---|---|
| Keys refused by mistake, taking apps offline | The upgrade date is the earliest start; tests 1, 2 and 6 of stage 3; release to every copy first (0112) |
| Expiry rule differs between places | One shared function, and a test that the API and the test-site gate agree |
| A constantly used stolen key never expires (accepted in 0107) | "Stop now", the admin page and its off button |
| Timed job not running, so no reminders | End dates still show on both screens; note it in `docs/INSTALL.md` |

## Owner answers, 2026-12-24

- Reminders (0117): account owner and Global Admins; recipients and timing admin-configurable.
- API call records are kept for ever (0118).
- Expired keys are never deleted: keep the row, marked expired (or inactive), and show that state to the owner and admins (0119). Stage 3 must do this; an expired key must never work again by itself.
- The expiry date is stored with each key (moved forward on each use) and kept after expiry (0119).
- This changes section 4 above, which only worked the date out: stage 3 must STORE the date the key ends (set at creation and upgrade, moved on each use, frozen once expired or replaced). Decide in stage 3 whether that is `expiresAt` or a new column, without breaking the overlap's fixed end date or the add-only upgrade rule.
