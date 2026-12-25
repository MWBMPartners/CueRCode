# Plan: keep records and flag them (decision 0120, #237)

Written 2026-12-24 against commit `468687c`. No tracked file was changed.
**Read** = seen in the code. **Run** = I ran it on a throwaway MariaDB 10.11 with all 34 upgrades applied. **Inferred** = reasoning, not proven.

## 0. Answers and progress (added when building; these win over the text below)
- **0121** ended sign-ins and passkeys are flagged where they are (no `tblEndedSignIns`): `0063` adds columns to the two tables. The unique keys (provider + identity, account + provider) cannot be dropped, so linking again reuses the flagged row (stage 4).
- **0122** unconfirmed accounts: emptied after an adjustable 90 days (stage 2). **0123** every counting mark is kept. **0124** the erased account's record is kept.
- **Built:** all five stages. Stage 5 (rows 26-33): upgrade `0070_removed_records` ("off sale" alone could not tell removed from switched off); no statement in the program removes rows any more. "Download my data" was looked at: the bare records are left out, for the legal review (#38). Stage 4 (rows 3, 4, 7-9): ending a sign-in replaces the identity in the record, so section 3's rule holds for every version of the site; no upgrade needed (`recordEndSignInsSql()`). Stage 3 (rows 11-20 and 25): what stays in each record is in decision 0136; it finds rows by what they still hold, not by `detailsRemovedAt`, because erased accounts' rows have that date before they are empty; upgrade `0069` adds indexes.

## 1. Bottom line
- The program removes rows in **34 statements**, in 18 files. (Read) There is no TRUNCATE, REPLACE INTO or DROP in the program, and the upgrade tool already refuses DROP, TRUNCATE and DELETE.
- One of the 34 (a person's own limit) is already being changed by the agent working now. **33 remain.**
- **I found no case where the law needs a whole row to go.** Emptying the personal parts is enough (section 2). A lawyer should confirm this with #38.
- Kept rows are dangerous in one place: anything that lets somebody in. Section 3 gives the rule that keeps this safe.
- Five stages. Stage 1 needs no database upgrade. Four questions for the owner (section 8); none blocks stages 1 to 3.

## 2. What the law asks for (Inferred: my reading of UK/EU GDPR, not legal advice)
- **Erasure (Article 17)** and **storage limitation (Article 5(1)(e))** cover *personal data*, not rows. A row with nothing left that points to a person is outside the law (Recital 26).
- So these must be emptied when their time is up: email and internet addresses, browser names, names, web addresses a member chose, what a code contains, sign-in identities, and fingerprints (hashes) of any of these.
- A row that only carries the number of a **live** account is still personal data. It may be kept for tracing, but the privacy page must say so and for how long. "For ever, just in case" is weak; "for the life of the account, then anonymous" is sound.
- After erasure the account row itself is anonymous, so rows pointing to it are too, once their own details are emptied.

## 3. Safety rule for anything that lets somebody in
All copies of the site share one database but may run different versions (0071, 0072). An older version does not know a new "ended" column and would treat the row as live. Therefore:
> **A kept session, link, key or sign-in must already be refused by a check the oldest running version makes.** A new date column only adds information.

| Kept row | Refused today by | Safe to keep? |
|---|---|---|
| Sessions | `revokedAt`, `expiresAt` | Yes, already kept (Read) |
| API keys | `isActive`, `expiresAt`, account status | Yes, already kept (Read) |
| Password-reset and email-check links | `usedAt`, `expiresAt` | Yes (Read) |
| Emailed sign-in requests | time left and `status` | Yes: today they stay a day after ending (Read) |
| Human-check tokens | the token is the row's key, so a kept one can never be reused | Yes, and slightly stricter than now (Read) |
| **Linked Google/Microsoft sign-ins** | **nothing: a row that exists signs the person in** | **No, not in place** |
| Passkeys | nothing uses them yet | Treat the same way |

## 4. Every place rows are removed
"Empty" = the law needs the personal parts gone; emptying them satisfies it. "None" = nothing personal in the row.

| # | What is removed (file) | Law | Change | Main risk |
|---|---|---|---|---|
| 1 | Codes past their keeping time (`fn_code_retention.php`) | Empty (already emptied first) | Keep the emptied row, with its expiry and deletion dates | **The job would pick the same rows for ever** (section 5) |
| 2 | Code whose picture could not be written (`fn_qr_generate.php`) | Empty | Empty it and set `deletedAt` | None found: lists and counts already skip these |
| 3-4 | Erasure: linked sign-ins, passkeys (`fn_api_account.php`) | Empty | As 7-9, with the identity emptied | Sign-in (section 3) |
| 5-6 | Erasure: reset and email-check links (`fn_api_account.php`) | Empty (reset rows hold an internet address) | Mark used, empty the address | None: refused by `usedAt` |
| 7-8 | Password reset, first-admin command: linked sign-ins, passkeys (`fn_auth.php`) | None while the account lives | Stage 4 | Sign-in |
| 9 | Member unlinks a provider (`fn_oauth.php`) | None | Stage 4 | Sign-in; clash when linked again |
| 10 | Erasure: trusted-member record (`fn_dynamic_qr_member.php`) | Empty (the reason text) | `status = 'removed'` (already exists), neutral reason | None: only "trusted" counts |
| 11-12 | Sent/skipped emails after 30 days, failed after 90 (`fn_email.php`) | Empty | Keep template, status, tries, dates; empty address, name, subject, details, error text | Growth |
| 13-14 | Email entries in the activity log, same periods (`fn_email.php`) | Empty | Keep the entry; take out the address (`activityLogEraseEmailAddress()` shows how) | Must not rescan the whole log each minute |
| 15 | Error log after 90 days (`fn_email.php`) | Empty | Keep date, severity, code, title, file, line; empty the rest | Growth during a fault storm |
| 16 | Finished link checks after 7 days (`fn_link_checks.php`) | Empty (web address) | Empty the address, keep the outcome | None: every reader asks for "waiting" |
| 17-18 | The same, for erased owners (`fn_link_checks.php`) | Empty, at once | As 16 | As 16 |
| 19 | Harmful-address records after 90 days (`fn_url_reputation.php`) | Empty | Empty address, fingerprints and account number | None: readers look only at recent or unexpired ones |
| 20 | Change history of dynamic codes (`fn_dynamic_qr_changes.php`) | Empty (address fingerprint) | Empty the fingerprint | None: every reader has a time window |
| 21-24 | Hourly/daily counts: link checks per member and per code, scan totals, Go2My.Link hours | None beyond the account number | Stop deleting | Tiny |
| 25 | Emailed sign-in requests after a day (`fn_no_script_route.php`) | Empty (address, browser) | Empty those two, keep dates and status | Safe (section 3) |
| 26-29 | Working marks: API rate marks (24 hours), no-JavaScript form marks (2 days), human-check tokens (10 minutes), Go2My.Link calls (10 minutes) | Empty for the first two | **Question 2** | **Growth: anybody can create these** |
| 30-31 | A plan or a price nobody ever used (`fn_admin_plans.php`) | None | Off sale, plus `deactivatedAt`; hidden unless "show removed" | Its key stays taken; a test site must not put it back on sale |
| 32-33 | A test site's own setting, plan or price (`fn_site_copy_values.php`, `fn_site_copy_plans.php`) | None | Rename its key to `ended:<id>:<key>`, add `removedAt`; empty secrets | A row kept under its own name would still apply |
| 34 | A person's own limit (`fn_admin_limits.php`) | None | **Being done now:** kept with the value 0 | Its removal date is `updatedAt`, so a later change overwrites it; the admin log keeps the history |

**Linked deletions.** 31 links between tables remove child rows when a parent row goes: 15 under accounts, 7 under organisations, 6 under dynamic codes, 2 under plans and 1 under discounts. (Run) The program only ever deletes three kinds of parent: plans (30), prices (31) and codes (1-2). Once those stop, none fires. The links cannot be changed: that needs DROP, which upgrades refuse. (Run) The remaining danger is a person deleting by hand, so:
- **The manual "hard-purge" instructions in `DEV_NOTES.md` must go.** They delete accounts and, through these links, almost everything under them.

## 5. What I proved by running it
1. **Simply dropping the delete breaks the code job.** An emptied, kept code still counts as due. The job takes 200 random due codes a run, so kept rows would crowd out new ones and codes would stop being emptied on time: a privacy failure. The due test must also ask "not yet deleted".
2. **Speed with 700,000 kept codes** (about a year at 2,000 a day): the corrected test takes 0.35 s; with an index on (`deletedAt`, `keepUntil`), 0.002 s. The leftover-picture step takes 0.4 s and needs its own look.
3. **Size:** about 410 bytes a kept code (roughly 300 MB a year at 2,000 a day) and 200 bytes a rate mark, indexes included.
4. **A kept sign-in blocks linking again:** "Duplicate entry '1-google'". It is also still counted as a way to sign in, so somebody could remove their real last one and be locked out.
5. **The upgrade checker accepts** new empty date columns, one that fills itself on each change, a new table and a plain index, as "only adds", so a test site may apply them (0074).
6. A self-filling `updatedAt` leaves existing rows empty and records the next change, whichever version makes it.

## 6. Tables that lack dates
**Rule for old rows: leave the new date empty, meaning "not known".** Filling in the upgrade's own moment would be a false date.

| Missing | Tables |
|---|---|
| **When it was switched off or ended** (a flag exists, no date) | API keys, plans, prices, discounts, code types, ready-made logos, organisations, subscriptions, dynamic codes switched off by their owner, accounts suspended, trusted members removed |
| **Why a link ended** (used, replaced and cancelled all look alike) | Password-reset and email-check links |
| **Last updated** | Payments, one-off purchases, organisation members, invitations, ready-made logos, linked sign-ins, passkeys, reset links, email-check links, emailed sign-in requests, link-check queue, review flags, harmful-address records |
| **Created** | Cooling-off records, the small job-state table |
| **When its details were emptied** | Emails, activity log, error log, link-check queue, harmful-address records, change history, sessions, reset links, emailed sign-in requests |
| Nothing needed | Written once and never changed: admin change log, credit ledger, discount uses, scans, upgrades, content keys. Hourly/daily counts carry their own date. Sessions have `lastSeenAt` and `revokedAt`; settings, accounts and codes already have what they need |

Payments, purchases, invitations, organisations, passkeys, scans and discounts have **no code writing them yet** (Read), so adding their dates now costs nothing.

## 7. Stages
**Before any stage: a guard.** An automatic test lists the allowed DELETE statements and fails on a new one. The list shrinks with each stage. At least six existing test files insist that a DELETE is there and must change with it; some database tests will too.

### Stage 1 - No upgrade. Size M
- Rows 1, 2, 5, 6, 10 and 21-24.
- Close gaps the law already leaves open today. (Read) Erasing an account leaves the **internet address and browser name on its sessions**, the **names of its API keys**, and, for a time, its emailed sign-in requests. Ended sessions and used reset links also keep addresses with no time limit.
- **Done when:** a due code is emptied once, never picked again, and shows its expiry date; a stuck picture is still retried; an erased account has no address, browser or key name left in any table, apart from log entries still inside their 90 days.

### Stage 2 - Two add-only upgrades. Size M
- `0062_record_dates`: the columns in section 6 and the code index. `0063_ended_sign_ins`: one new table, with no link to other tables. (`0048`-`0059` stay free for the owner's work; `0060`-`0061` are taken by the keys plan. If this ships first, the runner allows the gap.)
- API keys: the switch-off date belongs in the keys plan's `0060`, so one upgrade owns that table.
- The code must work before the upgrades are applied, as `0046` and `0047` did. **While any upgrade waits, the plans, prices and settings screens are closed**, so apply it promptly.
- **Done when:** proven on MySQL 8.0 and 8.4 and MariaDB 10.6; every switch-off writes its date; empty old dates show as "not known".

### Stage 3 - Empty instead of delete. Size L
- Rows 11-20 and 25. Each clean-up empties the details and sets `detailsRemovedAt`, which is also how it skips finished rows. Without that it rereads everything each run, a fault already met once (#179).
- The admin periods stay; their labels change from "delete after" to "remove personal details after".
- **The privacy page changes in the same release:** sections 5.2, 7 and 7.1 now promise these records are *deleted*.
- **Done when:** after each period no personal part is left, the row is, and a second run changes nothing.

### Stage 4 - Sign-ins. Size M, highest security risk. Needs question 1
- Rows 3, 4 and 7-9. In one all-or-nothing save, copy to `tblEndedSignIns` (account, provider, fingerprint of the identity, linked, last used, ended, why, by whom), then take the row out of the live table. Never copy the stored access tokens. Erasure empties the fingerprint there too.
- If the copy fails, a **password reset must still remove the sign-in**: security comes before record-keeping. Log the failure.
- **Done when:** a removed sign-in is refused by this version and the previous one; linking again works; the last way in still cannot be removed; two resets at once leave no live row.

### Stage 5 - Admin records, working marks, documents. Size M. Needs questions 2 and 3
- Rows 30-33, and 26-29 as answered.
- Remove the purge instructions; check whether "Download my data" should include newly kept rows about the person.
- Record as replaced: 0043 (items 2 and 4), 0055 (item 10, the trust record), 0060 (item 3, the 7-day deletion); reword 0013, 0108 and 0109: contents go, the bare record stays.

**Test sites (0071-0090).** Shared clean-ups stay with the live copy; a test site still touches only codes made on it (0090) and erases only test accounts (0076). An older live version goes on deleting as it does today. That loses rows but is not unsafe, so **keeping really starts when live runs the new version**. Copies unsure which they are still change nothing (0085).

**Choices I made; the owner may overrule:** session and reset-link addresses are emptied 90 days after they end, like other visitor details (0043); a removed plan's key stays taken and the screen says why; old dates are never guessed.

## 8. Questions for the owner
1. **Google/Microsoft sign-ins and passkeys: may an ended one be moved to a separate "ended sign-ins" list, instead of being flagged where it is?** *Recommended: yes.* Nothing is lost, and no version of the site can mistake it for a working sign-in. Flagging in place would block linking the same provider again, or overwrite the earlier record.
2. **Four tables hold short-lived marks used only to count or block repeats (rows 26-29). Must each mark be kept?** *Recommended: no; keep one daily total for each kind.* Anybody can create most of them just by calling the site, so an attacker could fill the database. API calls themselves are already kept for ever (0118). Keeping every mark with its address emptied is possible: about 200 bytes each. Until answered they stay as now.
3. **Is the empty shell of an erased account kept for good?** The privacy page promises it is finally removed by a manual purge. *Recommended: keep it, withdraw the purge and change the page,* after the legal review (#38). It names nobody, and removing it would remove subscriptions and other linked records.
4. **People who sign up but never confirm their email: their address is kept for ever today (I found no clean-up). When should it be emptied?** *Recommended: 90 days after sign-up, account marked expired, changeable by a Global Admin.* The law expects a limit; the row stays.

## 9. Not checked
- MySQL 8 and MariaDB 10.6; speed on the real host; its database size limit.
- Whether the owner's unpushed work adds more deletions or uses these upgrade numbers.
- Rows 32-33: that a renamed key is ignored by the plan and price screens as it is by settings (Inferred).
- Files (pictures, avatars) are still really deleted. They are not database records, and erasure needs it.
