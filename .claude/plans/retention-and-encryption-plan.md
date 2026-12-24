# Plan 1.2: encrypt what codes contain, and keep it only as long as chosen

Written 2026-12-23 against `work-in-progress` at `9f0abb9`. Nothing in the repository was changed.
Labels: **Read** = seen in the code. **Run** = I ran it and saw the result. **Inferred** = reasoning, not proven.

## 1. Bottom line
- What a code contains is stored readable in **three places**: two columns of `tblQRCodes`, and the picture file itself (scanning the file gives the content back). All three must be encrypted, or the promise is hollow.
- Old rows must **not** be changed by a numbered database upgrade. Such an upgrade waits for live, blocks every later one and shuts the admin screens. The upgrade only adds columns; a timed job then encrypts old rows in small batches.
- Seven stages, each shippable alone. Three questions for the owner (section 7). None blocks stages 1 to 3.

## 2. Where contents are held today
| Place | Holds | State | Plan |
|---|---|---|---|
| `tblQRCodes.qrPayload` | The exact text in the code | Read: plain, for ever | Encrypt |
| `tblQRCodes.qrOptions` | Style, **including the text on the frame** | Read: plain | Encrypt the whole value |
| `_uploads/qrcodes/<uuid>.<ext>` | The picture | Read: plain; not reachable from the web; one folder shared by all copies | Encrypt |
| `qrInputData`, `qrFrameLabel`, `qrLogoPath` | Form fields, frame text, logo path | Read: no code writes them; the export reads `qrInputData` | Clear any old values |
| `qrLabel` | The member's own name for a code | Read: plain, shown in lists | Leave plain (lead choice: it is a name, and a later label search needs it) |
| Activity log | Type, format, length, id | Read: **no contents** for ordinary codes | No change |
| Error log | Messages from failed drawing; the options (with frame text) in `buildQROptions()` | Read: frame text can be stored | Remove the frame text; hide content arguments from error traces |
| "Download my data" | Payload and options, decrypted for the owner | Read: built on request, streamed, not stored | Decrypt while streaming |
| Previews | - | Read: no record, no file | No change |
| Bulk ZIP | Pictures, in PHP's temporary folder | Read: removed after sending, and no picture is stored. But each item (except on Avery label sheets) leaves a **database record with its contents**. Inferred: a crash can leave the ZIP | Stages 1, 3 and 4 |
| Dynamic codes: `tblQRRedirects` (destination, earlier destination, style with logo and frame text), `tblLinkCheckQueue`, `tblLinkSafetyHits`, `tblLinkReviewFlags`, the change entries in the activity log | Destination web addresses | Read: plain | **Question 2** |
| Database backups | Everything above | Inferred: old plain copies last until backups roll over | Say so on the privacy page |

**Who reads these columns (Read):** the redraw in `handlePatchQRCode()`, and the two export readers in `fn_api_account.php`. Files are read by `fn_api_download.php` and `account/qr-preview/`. **Lists, counts and the type filter never read contents, and no content search exists,** so encryption breaks no list. A future content search would not be possible; label search still is.

## 3. Findings that shape the design
1. **The upgrade tool cannot encrypt.** Its steps are fixed SQL. (Read)
2. **Upgrade rules.** A trial definition with only new columns, an index and a new table passes the add-only check, so a test copy may apply it. One that changes rows, or adds a settings row, is refused to test copies. (Run)
3. **`adminDatabaseReadyForChanges()`** is false while *any* upgrade waits. An add-only upgrade shuts the plans, prices and settings screens only until someone applies it, which alpha can do. (Read)
4. **New settings need no upgrade:** the settings screen already supports ones with no stored row (`rowOptional`). (Read)
5. **A new plan limit is a trap:** `limitFor()` gives 0 for a limit a plan does not have. Missing must mean "follow the site-wide setting", never 0 days. (Read)
6. **`siteCopyRowTables()` must not list `tblQRCodes`:** `siteCopyRowsReady()` needs every listed column, so test copies' jobs would stop until the upgrade is applied. (Read)
7. **Members cannot delete, or list, a code they made but did not save** (`qrCodeIsWritableBy()` needs the saved owner). "Until deleted" would be a dead end. Stage 6 fixes it. (Read)
8. **Deleting a saved code only hides it;** contents and picture stay. (Read)
9. **`getConfig()` returns the default when the database read fails.** A deletion job trusting it could use 30 days when the admin set 365. (Read)
10. **`qrRemoveFileIfCodeGone()`** ignores a row that is entirely gone, so real deletion could leave a picture behind. (Read)
11. **An empty `qrPayload` marks an erased account** in `dynamicQrRetryErasedPictureFiles()`. That still works, because it also needs `deletedAt`. (Read)
12. **Cost is small.** A 5 MB picture: 7 ms to encrypt, 5 ms to decrypt, a third larger on disk, 30 MB peak memory. A wrong key is refused. (Run, on this machine only)

## 4. Design
**One new file, `fn_content_store.php`,** is the only code that encrypts or decrypts contents. It calls `encryptValue()` and `decryptValue()` unchanged; they already use a fresh salt per value and detect tampering.
- **Row:** payload, options and the code's own id go in one encrypted bundle in a new column, `contentSealed`. The payload is base64 inside it, since JSON refuses some byte sequences. The id is checked on opening, so a bundle moved to another row is refused. `qrPayload` becomes empty and `qrOptions` becomes `{}`.
- **Picture:** the same, in a file named `<uuid>.<8 random characters>.<ext>.sealed`. Every write makes a **new** file, then the row is switched only if it still points at the old one, then the old file goes. This stops a redraw and the key-change job overwriting each other.
- **Encrypting new codes sits behind a deliberate switch.** A Global Admin setting, "every copy of the site is ready", is **off by default**. While it is off, new codes are stored as before. It may be turned on only when every copy that shares the database runs the stage 3 program (or later), has the content keys and has had upgrade `0047`. It is a "shared" setting, so a test copy cannot turn it on.
- **Never fall back to plain.** If the key is missing or wrong, the code is still made and returned, but not kept, and the answer says so. Dynamic codes are refused instead, because their picture must be kept.
- **Unreadable is not empty.** A bundle that will not open gives a clear 503 and an admin warning. It is never redrawn, blanked or left out of an export silently.
- **Old and new rows both read correctly** throughout.

**What this protects:** a leaked database, backup or picture folder. **What it does not:** someone who controls the whole server, because the key is there too.

**Upgrade `0047`, add-only:**
- `tblQRCodes`: `contentSealed`, `contentKeyID`, `keepUntil` (empty = until deleted), `keepRule` (anonymous, account, chosen, saved, dynamic; empty = not worked out yet), `siteCopy` (default live), and indexes on `keepUntil` and `contentKeyID`.
- `tblUsers.codeKeepDays`, and a new table `tblContentKeys`: each key's name and a small encrypted check phrase.
- Until it is applied, codes are stored as today (as `0046` did); the job encrypts them afterwards.

**Keys**
- `ENCRYPTION_KEY` also signs API keys and protects settings, so **changing it breaks every API key**. (Read) Contents therefore get their own named key list in `auth_creds.php`. With no list, `ENCRYPTION_KEY` is used under the name `main`.
- Every copy needs the same keys. (Read: `INSTALL.md` already says this for `ENCRYPTION_KEY`.) Before writing, a copy must open the check phrase for its key; if it cannot, it keeps nothing.
- **Changing a key:** add the new one to every copy; check the admin page shows each copy holds it; make it current everywhere; the job re-encrypts in batches; remove the old key when the page shows 0 left.
- **Losing a key:** stored contents and pictures are gone for good. Printed ordinary codes still scan, since they do not need us. Deletion still works, as it never needs the key. Back the key up **separately from the database**.

**Keeping times**
| Code | Rule |
|---|---|
| No account | 30 days, a Global Admin setting |
| Made by an account or its API key, not saved | The account's choice, else the site default (question 1); `keep_days` on a request overrides it |
| Saved | Until deleted, unless `keep_days` was given |
| Any picture linked to a dynamic code | Never removed by this job |

- `-1` means "until deleted", matching the "no limit" convention. Global Admin settings: anonymous days, account default, shortest, longest, and whether "until deleted" is allowed. A plan may override the longest. All are "shared" settings, so a test site cannot change them (decision 0083).
- The date is written when the code is made. If an admin **shortens** the anonymous time, waiting dates are brought forward. **Lengthening** affects new codes only, because people were told the shorter time. Account holders' dates never change behind their backs.

**The deletion job** (a new step in the every-minute job, or a run by hand)
- Deletion obeys one rule only: `keepUntil` has passed. It never works from a setting directly. Bringing dates forward needs a setting that was really read (`configStoredValueState()`); otherwise that step is skipped.
- At most 200 codes or 20 seconds a run. Each code: lock its row, check again, remove the file, delete the row. If the file cannot be removed, the row stays and is retried.
- The delete statement itself excludes anything linked to a dynamic code. Without that, the database would silently unlink the picture.
- Pressing Save clears the date in the same statement. If deletion wins the race, Save answers "not found".
- **Per copy:** live handles every copy's rows. A test copy handles **only rows made on it**, so the alpha pilot keeps its promise before live exists. An unsure copy does nothing (decision 0085). This differs from today's "clean-up runs only on live" rule; it follows the spirit of 0087 and 0090 (lead choice).
- **Stray files:** a daily live-only sweep removes pictures over 2 days old with no row. If too many files have no row, it removes nothing and warns: that suggests the wrong database or a restored backup (review fix; see `codeRetentionSweepLooksWrong()`).
- A `--dry-run` prints counts only. Admins see the last run, the number deleted and the number overdue.

## 5. Stages
Each stage: its own issue, full unit and database tests, an Opus check, then Codex. Encryption and deletion go to Opus; the rest to Sonnet.

**Stage 1: `store: false` (S).** No upgrade needed.
- Files: `fn_api_generate.php`, `fn_api_bulk.php`, `fn_qr_generate.php`, `fn_barcode_generate.php`, `openapi.json`, `developers/`.
- Done when: `/generate`, `/barcode` and `/bulk-generate` with `store: false` leave no row and no file; `uuid` and `download_url` are null and `stored` is false; the log entry has no id; anything but true or false gives 400; a dynamic code with `store: false` gives 400; leaving it out behaves as today.
- Lead choice: bulk ZIP items stop being recorded at all, whatever `store` says. The caller is never told their ids, so the records only hold contents nobody asked us to keep.

**Stage 2: groundwork (M).** Nothing is encrypted yet.
- Files: `0047_*.php`, `fn_content_store.php`, the four files that read contents (section 2), `fn_uploads.php`, the file-name rule in `dynamicQrRemoveOwnPictureFile()`, `auth_creds.example.php.dist`, `INSTALL.md`.
- Done when: alpha can apply `0047`; the site works before and after it; plain and encrypted test rows both download, preview, redraw and export correctly; a wrong key, damaged bundle or swapped bundle is refused; test copies' jobs keep running before `0047`.

**Stage 3: new codes are encrypted (M).**
- Behind the "every copy is ready" switch (section 4). With it on, a redraw of an old plain record is saved encrypted **under a new file name**, and the readable picture is removed; a redraw is refused when there is no usable key.
- Files: `fn_qr_generate.php`, `fn_barcode_generate.php`, `handlePatchQRCode()`, `accountEraseCodeContent()`, `fn_qr_options.php` (log).
- Done when: a code made with a unique phrase in its content and frame leaves that phrase in **no table, file or log**, and the stored file is not a readable picture; a missing key means "not kept", never plain; two redraws at once leave one good picture; erasing an account still clears everything.

**Stage 4: keeping times and real deletion (L).** The riskiest stage.
- Files: new `fn_code_retention.php`, `process_email_queue.php`, `fn_admin_settings.php`, `fn_site_copy_values.php`, `handleSaveQRCode()`, both delete paths (API and `account/index.php`), `qrRemoveFileIfCodeGone()`, `privacy.php`.
- Members' own deletes clear contents and picture at once; a bare record stays, as erasure does today. There is no undo now, so nothing is lost.
- Done when: a 31-day-old anonymous code and its file are gone, a 29-day-old one is not; saved and dynamic codes are untouched; an unreadable setting changes no dates; a file that cannot be removed is retried; a save racing a deletion never leaves half a code; alpha never deletes live's rows; a second run changes nothing.

**Stage 5: old rows, and changing keys (M).**
- Files: `fn_content_store.php`, the job, a small admin status page, `DEV_NOTES.md`.
- The job encrypts old rows and files in batches, on the same per-copy rule, leaving `updatedAt` as it was. It does nothing while the switch is off.
- It must **lock the row** (`SELECT ... FOR UPDATE`) and compare the stored contents and style with what it encrypted before switching. The file name is not enough to tell: a plain redraw writes over the same file name, so a change made meanwhile would otherwise be lost. Rows already deleted, or belonging to erased accounts, are **cleared**, not encrypted (this closes the leftover noted in the handoff). Old rows with no known maker go 30 days after they were made, but never sooner than 7 days after the first run.
- Done when: the page shows 0 plain rows and files; stopping half-way and restarting is safe; a full key change works while codes are being made and redrawn; no upgrade waits at any point.

**Stage 6: account holders and apps choose (M).** Built 2026-12-24 (#232); the plan limit has no edit screen until the plan features screen (Phase 3).
- Files: `account/index.php`, `fn_api_account.php`, `fn_api_generate.php`, `fn_api_qrcodes.php`, `fn_site_copy_plans.php`, `fn_pricing.php`, `openapi.json`.
- Adds the account-page choice, `keep_days` on generate and save, `keep_until` in answers and exports, and a way to list and delete unsaved codes. Account settings are closed to API keys today, so an app uses `keep_days` or its owner sets the account's choice once.
- Done when: a choice outside the limits is refused with the allowed range; a plan without its own limit follows the site setting; one account can never list or delete another's unsaved codes.

**Stage 7: end-to-end check (S).** Repeat the unique-phrase search over every route, format and job; view changed pages in a real browser; update `SECURITY.md`, `CHANGELOG.md`, decisions and the handoff.

**Order:** 1, 2, 3, 4, 5, 6, 7. Stage 1 can ship today. Stages 2 to 5 should all be in place **before real personal data flows**.

## 6. Dynamic codes, privacy wording, tests
**Dynamic codes.** The printed content is only a short address, and the picture is encrypted like any other. It is kept while the code exists: nothing can draw it again. Dynamic codes stay switched off meanwhile.

**Privacy page** (for the legal review, #38). Numbers come from the settings, as elsewhere on the page.
- Section 7, with stage 4: "If you make a code without an account, we delete it and its picture [30] days after you make it. If you have an account, codes you save are kept until you delete them, and codes you do not save are kept for the time shown in your account."
- Section 8, with stage 5: "What your codes contain, and their pictures, are encrypted while we store them. Our server can decrypt them, for example when you download a code. Backup copies may hold deleted codes until the backups are replaced." The backup period must come from DreamHost.
- Section 2.4 gains the new choice with stage 6. Until stage 4 ships, section 7's current sentence about anonymous codes is **untrue**.

**Tests.** New unit files: `test_content_store.php`, `test_code_retention.php`, `test_store_false.php`. New database scripts: `content_store_real_mysql.php`, `code_retention_real_mysql.php`, both added to the required list in `run-integration-tests.sh`. About 12 existing test files mention these columns or this table and need checking, chiefly `qr_code_owner_real_mysql.php`, `dynamic_qr_real_mysql.php` and `migrations_real_mysql.php`.

## 7. Questions only the owner can answer
1. **How long do account holders' unsaved codes last if they choose nothing?** (a) **30 days, with a clear Save button (recommended).** (b) Until deleted. (c) 1 year. *Why (a): people rarely choose, and Save already means "keep this". An admin can change it later.*
2. **Must the destination of a dynamic code also be encrypted in our database?** (a) **Not now; say so on the privacy page and decide again before dynamic codes go live (recommended).** (b) Yes, before they go live. *Why (a): anyone who scans the code sees the address, and Go2My.Link and Google's check receive it anyway. (b) is a large job, because safety checks compare addresses inside the database. But 0106 says "always", so (a) needs your agreement as a stated exception.*
3. **May code contents have their own key, separate from the main one?** (a) **Yes: one extra line in each copy's credentials file, backed up separately (recommended).** (b) Use the main key. *Why (a): it can be changed without breaking every API key. Easiest now, before the first upload.*

Lead choices to confirm in passing: labels stay readable; bulk items are no longer recorded; members' deletes clear contents at once; test copies clean up their own codes; the 7-day grace for old unowned codes.

## 8. Not verified
- No database or web request was run; database behaviour is from reading. Speeds are from this machine (PHP 8.3), not DreamHost.
- Whether any real codes exist. `INSTALL.md` describes the first upload as still to come and `main` holds much older code, so stage 5 may find nothing.
- An older program on another copy is **not** harmless with encrypted records: it sends out the encrypted file as if it were the picture, redraws from the empty `qrPayload` (an empty code, over the good one's record) and does **not** clear `contentSealed` when an account is erased or a code is blanked. This is why encrypting new codes is behind the switch above, and why **every copy, `main` included, must run the new program before the switch is turned on**. The switch must be turned off before any copy is taken back to an older program; records already encrypted stay encrypted, so going back after that is not safe.
- The work not yet pushed from the owner's computer may also use upgrade number `0047`. Check before merging.
- Adjacent gap, not in this plan: old emails and log details are cleaned only by live's job, so during an alpha-only pilot nobody cleans them.
