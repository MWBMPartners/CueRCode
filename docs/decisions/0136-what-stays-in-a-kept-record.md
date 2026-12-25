# 0136 — What stays in a record that is emptied instead of deleted

- **Date:** 2026-12-25
- **Issue:** #237
- **Status:** Lead's choices while building decision 0120 (the owner may overrule)
- **Question:** Old records are now emptied, not deleted. What exactly stays in each, and when does the rest go?
- **Rules in (stage 3). The times are the ones already in Settings; only what happens then has changed:**

| Record | When | Goes | Stays |
|---|---|---|---|
| Emails sent or skipped / given up | 30 / 90 days | Address, name, subject, details, error text | Which email it was, how it ended, tries, dates |
| Email entries in the activity log | The same two times | The whole text (recipient, subject, what happened), internet address, browser name | That an email was queued, sent, skipped or failed, when, the account number if there was one |
| Error log | 90 days | Full message, page address, headers, internet address, browser name, account, session, extra data | When, how serious, code, title, file and line, method, PHP version, server |
| Finished link checks | 7 days; at once when the owner erases the account | The web address | The code, why it was checked, how it ended, who asked, dates |
| Records of harmful addresses | 90 days, never sooner than failed links are counted over | The address, its fingerprints, the account | The code, what it was listed for and by whom, dates |
| Changes of a dynamic code | When no limit looks back that far | The fingerprint of the address it left | That it was changed, how, and when |
| Emailed sign-in requests | A day after they ran out | Internet address, browser name | The account, how it ended, dates |

- **Rules in (stage 5, upgrade `0070_removed_records`):**
  - A plan or price that an admin removes (only one nobody ever used) keeps its whole record, off sale, with the date. It is hidden everywhere except under "Show removed plans" and "Show removed prices". Its key stays taken and no screen puts it back.
  - A value a test site drops keeps its record under another key; a secret in it is emptied.
  - "Download my data" does not list the bare records (emptied emails, marks, ended links, ended sign-ins).
- **Notes:**
  - **The title of an uncaught fault is cut to its first words**, because the program's own message can quote something a person typed. The title of any other PHP error (code `E_...`) is that message, so the name of the code takes its place.
  - **Changed after a review (2026-12-25):** old email entries of the activity log used to keep the subject and the outcome; a subject or an error message can name somebody, so the whole text goes.
  - The number of the account stays in most of them. It is a link to a person only while the account exists; erasing the account leaves that number pointing to nobody.
- **For the legal review (#38):** whether the bare records may be kept without a time limit, and the new wording on the privacy page (sections 5.2 and 7), and whether "Download my data" should list them.
- **Where implemented:** `_functions/fn_email.php` (`emptyOldEmailQueueRows()`, `emptyOldEmailActivityRows()`, `emptyOldErrorLogRows()`), `linkCheckEmptyClosedEntries()`, `urlReputationEmptyOldHits()`, `dynamicQrEmptyOldChangeHistory()`, `recordKeepingTasks()`; upgrade `0069_kept_record_indexes` (only quicker searches); stage 5: `adminPlansRemoveSql()`, `siteCopyValueEnd()`; `tests/integration/record_keeping_real_mysql.php`.
- **Supersedes:** 0043 item 2 and 0060 item 3, only where they say "deleted".
