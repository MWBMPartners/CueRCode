# Decisions — one file each

**Issues:** #151 (first decision recorded). The rule that every project keeps this folder is in the owner's device-wide instructions.

Each record names the issue it governs; the issue carries a comment naming the record. Records are **append-only**: never edit one. A decision taken again is a NEW file naming the one it supersedes.

**Before asking the owner a question, search this folder.** If a record covers it, follow it and say so. Re-ask only when a measured fact makes the recorded answer unworkable, and then quote the record.

Older decisions live in `LAUNCH_DECISIONS.md` and `.claude/HANDOFF.md` §0 and have not been backfilled here (backfill only with dates that can be supported).

| No. | Date | Decision | Status |
|---|---|---|---|
| [0001](0001-model-tiers-for-gather-plan-build.md) | 2026-11-18 | Gather = Sonnet/Haiku medium; plan = Opus high; build = Sonnet/Haiku medium; any AI tool | Current |
| [0002](0002-php-support-matrix-8-4-to-8-6.md) | 2026-11-18 | Supported PHP versions are 8.4, 8.5 and 8.6; all checked on merge and before deploy (8.6 may fail for now) | Current |
| [0003](0003-no-php-8-6-only-features-without-measured-benefit.md) | 2026-11-18 | Do not adopt PHP 8.6-only features without a measured benefit; keep 8.4/8.5 compatible | Superseded by 0004 |
| [0004](0004-adopt-php-8-6-features-where-safe.md) | 2026-11-18 | Owner: use PHP 8.6 features on 8.6 where safe, old code on 8.4/8.5 | Current (supersedes 0003); implemented by 0006 |
| [0005](0005-php-8-6-checks-report-only-for-now.md) | 2026-11-18 | Owner: 8.6 check failures report but do not block yet | Current |
| [0006](0006-php-8-6-adoption-what-and-where.md) | 2026-11-18 | What was adopted from PHP 8.6 (`clamp()` via `cuercodeClampInt()`) and what was skipped, with reasons | Current (implements 0004) |
| [0007](0007-payg-monthly-cap-means-money-spent-on-packs.md) | 2026-11-24 | Owner: the pay-as-you-go monthly cap is money spent on credit packs, per currency | Current |
| [0008](0008-push-work-in-progress-after-each-reviewed-phase.md) | 2026-11-24 | Owner: push `work-in-progress` (only) after each reviewed phase | Current |
| [0009](0009-admin-sign-in-redirect-means-area-not-secret.md) | 2026-11-24 | Lead (owner has not approved; may overrule): signed-out visitors to `/admin/` are sent to sign-in, so the area's existence is not secret; the gate is the protection | Current (unapproved) |
| [0010](0010-first-admin-activation-sets-a-new-password.md) | 2026-11-24 | Owner: activating a waiting account as first Global Admin sets a new password and signs out old sessions | Current |
| [0011](0011-commit-third-party-php-libraries-into-repository.md) | 2026-11-25 | Owner: commit the QR/PDF/barcode libraries into the repository so the deploy ships them | Current |
| [0012](0012-database-minimum-mysql-8-0-13-mariadb-10-6.md) | 2026-11-25 | Owner: minimum database is MySQL 8.0.13+ or MariaDB 10.6+, enforced by the installer | Current |
| [0013](0013-signup-first-trick-verification-needs-password-reset-removes-all.md) | 2026-11-25 | Owner: verification link needs the password; a password reset removes sessions, API keys, linked sign-ins, passkeys | Current; a reset keeps passkeys since 0139 |
| [0014](0014-client-address-trust-cloudflare-only-from-its-ranges.md) | 2026-11-25 | Owner: trust Cloudflare's address header only from Cloudflare ranges; add a live check | Current |
| [0015](0015-trusted-forwarding-list-refuses-very-wide-ranges.md) | 2026-11-25 | Owner: the trusted forwarding servers setting refuses ranges wider than /8 (IPv4) or /32 (IPv6) | Current |
| [0016](0016-voluntary-password-change-signs-out-everywhere-only.md) | 2026-11-25 | Owner: a voluntary password change signs out everywhere and does nothing more (no key or link removal) | Current |
| [0017](0017-codex-round-1-fix-choices-by-the-lead.md) | 2026-11-25 | Lead (owner may overrule): seven small design choices made while fixing the Codex round-1 findings | Current |
| [0018](0018-seed-marker-present-means-skip-seeding.md) | 2026-11-25 | Lead (owner may overrule): a present seed marker means the installer skips seeding, even if the tables were emptied | Current |
| [0019](0019-start-later-build-order-before-live-proof.md) | 2026-11-26 | Owner: start the later build order (admin and commerce Phase 2 onwards) now, before the install is proven live | Current |
| [0020](0020-pricing-page-price-promise-follows-each-plan.md) | 2026-11-26 | Owner: the pricing page states each plan's own price promise | Current; built in 6133451 |
| [0021](0021-paid-plan-with-no-price-shows-price-coming-soon.md) | 2026-11-26 | Owner: a paid plan with no price shows "Price coming soon" and no sign-up button | Current; built in 5397b27 |
| [0022](0022-unbuilt-features-in-plan-descriptions-marked-coming-soon.md) | 2026-11-26 | Owner: starting plan descriptions mark unbuilt features as coming soon | Current; built in ea02cc6 |
| [0023](0023-first-version-is-free-service-plus-dynamic-qr.md) | 2026-11-27 | Owner: the first version is the free service plus dynamic QR codes; nobody is charged | Current (changes the order in 0019) |
| [0024](0024-bot-check-supports-three-providers-at-first-launch.md) | 2026-11-27 | Owner: the first launch has a human check supporting Turnstile, reCAPTCHA and hCaptcha | Current; built in 84e07f7, 37a0c85 |
| [0025](0025-full-test-suite-must-pass-before-deploy.md) | 2026-11-27 | Owner: the full test suite must pass before anything is uploaded | Current; built in b7ce022 |
| [0026](0026-ask-before-opening-the-alpha-pull-request.md) | 2026-11-27 | Owner: ask before opening the pull request into `alpha` | Current |
| [0027](0027-qrmy-link-lives-in-the-main-go2my-link.md) | 2026-11-27 | Owner: QRmy.Link links live in the main Go2My.Link install | Current |
| [0028](0028-launch-free-service-first-if-go2my-link-is-late.md) | 2026-11-27 | Owner: if Go2My.Link is late, the free service launches first | Current (limits 0023) |
| [0029](0029-link-safety-uses-web-risk-plus-a-second-provider.md) | 2026-11-27 | Owner: link safety uses Web Risk plus a second paid provider | Current (replaces O-3) |
| [0030](0030-alpha-test-codes-use-alpha-qrmy-link.md) | 2026-11-27 | Owner: alpha test codes use alpha.QRmy.Link | Current |
| [0031](0031-three-dynamic-codes-with-per-person-increases-by-global-admin.md) | 2026-11-27 | Owner: 3 dynamic codes each; a Global Admin can raise it per person or for everyone | Current |
| [0032](0032-dual-function-qr-not-in-first-version.md) | 2026-11-27 | Owner: dual-function QR is not in the first version | Current |
| [0033](0033-first-version-shows-total-scans-only.md) | 2026-11-27 | Owner: first version shows total scans only | Current |
| [0034](0034-abuse-mailbox-and-one-working-day-promise.md) | 2026-11-27 | Owner: abuse@cuercode.net, one-working-day takedown promise | Current |
| [0035](0035-web-risk-at-launch-second-provider-later.md) | 2026-11-27 | Owner: launch with Web Risk only; second provider later | Current (defers part of 0029) |
| [0036](0036-upgrade-0004-corrected-in-place.md) | 2026-11-27 | Lead (owner may overrule): upgrade 0004 corrected in place, once, because it never ran on a live database | Current (unapproved); built in 320505c, 7eceacf |
| [0037](0037-human-check-outage-falls-back-to-other-providers-then-sign-in-only.md) | 2026-11-27 | Owner: human check outage tries other providers, then lets only sign-in through, and logs it | Current; built in 37a0c85 |
| [0038](0038-no-javascript-visitors-get-an-email-confirmed-fallback.md) | 2026-11-27 | Owner: visitors without JavaScript get an email-confirmed fallback with strict limits | Current; built in 1141c59, 37a0c85 |
| [0039](0039-correct-the-csp-sentence-in-project-instructions.md) | 2026-11-27 | Owner: correct the outside-scripts sentence in .claude/CLAUDE.md | Current |
| [0040](0040-real-database-tests-also-block-a-deploy.md) | 2026-11-28 | Owner: the real-database tests also run automatically and block a deploy | Current; built in 4cdb38d |
| [0041](0041-free-plan-cannot-be-given-a-price.md) | 2026-11-28 | Owner: the Free plan cannot be given a price | Current; built in ef21eb2 |
| [0042](0042-support-three-decimal-currencies-before-launch.md) | 2026-11-28 | Owner: support three-decimal currencies before launch | Current; built in cbf96eb |
| [0043](0043-lead-limits-and-retention-defaults.md) | 2026-11-28 | Lead (owner may overrule): starting limits and log keeping periods | Current (unapproved) |
| [0044](0044-no-javascript-route-limit-exhaustion-accepted.md) | 2026-11-28 | Owner: accept that a hostile script can use up the no-JavaScript route limits | Current |
| [0045](0045-personal-limit-is-a-raise-only.md) | 2026-11-28 | Owner: a personal limit only raises, and is ignored while payment is overdue | Current |
| [0046](0046-abuse-reports-kept-twelve-months.md) | 2026-11-28 | Owner: abuse report details kept 12 months after being dealt with | Current |
| [0047](0047-dynamic-codes-need-their-own-api-key-permission.md) | 2026-11-28 | Owner: dynamic codes need their own API key permission | Current; built in 2d6c5d0, b16f6db |
| [0048](0048-automatic-suspension-needs-the-human-check.md) | 2026-11-29 | Owner: dynamic codes and automatic suspension need the human check on | Current; built in 27291a1, 0585ca5 (published test keys refused and never counted, #186) |
| [0049](0049-refuse-known-short-link-services.md) | 2026-11-29 | Owner: refuse destinations on known short-link services (editable list) | Current; built in a5f06a1, 0327858, 0585ca5 (more entries and the "any country" form: upgrade 0012, #186) |
| [0050](0050-account-deletion-member-chooses-what-happens-to-dynamic-codes.md) | 2026-11-29 | Owner: deleting an account, the member chooses what happens to dynamic codes (off by default; keep 30/90 days, 1 year, for ever) | Current; round-eleven fixes in 8b916e3 (#190) |
| [0051](0051-reports-about-unknown-codes-cleared-after-90-days.md) | 2026-11-29 | Owner: reports about unknown codes lose personal details after 90 days | Current; built in 0a89314 |
| [0052](0052-daily-link-check-cap-queues-the-rest.md) | 2026-11-29 | Owner: daily link-check cap (3,000, admin-adjustable); over the cap, queue and check later | Current; built in 0a89314 |
| [0053](0053-trusted-members-links-go-live-before-the-queued-check.md) | 2026-11-29 | Owner: trusted members' links go live before a queued check; 3 failures pause trust | Current; built in 0a89314 (automatic trust: #187) |
| [0054](0054-generator-dynamic-codes-use-the-chosen-style.md) | 2026-11-29 | Owner: a dynamic code made on the generator page uses the chosen style | Current; built in d694880 |
| [0055](0055-lead-choices-for-link-check-queue-and-trust.md) | 2026-11-29 | Lead (owner may overrule): details of the link-check queue, trusted members and round-ten fixes | Current (unapproved), item 10 replaced by 0120; built in 0585ca5, 0a89314, 0e7627f |
| [0056](0056-trusted-member-earlier-link-fails-after-replacement.md) | 2026-11-29 | Owner: if a replaced earlier link fails, the safe one stays; the member is flagged and warned and admins told | Current; built in 913f678, 7816053 |
| [0057](0057-daily-link-check-limits-per-person.md) | 2026-11-29 | Owner: daily link checks per person: trusted 100, other members 25, signed-out 10, all admin settings | Current; built in 723d983 |
| [0058](0058-trusted-links-go-live-when-the-checker-is-down.md) | 2026-11-29 | Owner: trusted links go live and are checked later when the checking service is down | Current; built in 0a89314; kept and tested in 913f678 |
| [0059](0059-limit-changing-a-code-back-and-forth.md) | 2026-11-29 | Owner: one undo a day per code; the third in 30 days locks the code for 7 days | Current; built in c1020d8 |
| [0060](0060-lead-choices-for-change-limits-and-code-styles.md) | 2026-11-29 | Lead (owner may overrule): details of change limits, queue and code drawing | Current (unapproved); built in c1020d8, 84690fd, b0c81ea, 9844165 |
| [0061](0061-trusted-member-over-own-allowance-goes-live.md) | 2026-11-29 | Owner: a trusted member over their own daily checks still goes live first | Current; built in e97fbcc |
| [0062](0062-switching-off-is-allowed-during-a-cooling-off.md) | 2026-11-29 | Owner: switching a code off stays allowed during its cooling-off | Current; built in c1020d8 |
| [0063](0063-different-query-string-is-a-different-address.md) | 2026-11-29 | Owner: addresses differing only after the "?" are different addresses for the undo limit | Current; built in 611a02b |
| [0064](0064-open-a-draft-alpha-pull-request-now.md) | 2026-11-30 | Owner: open a draft pull request into `alpha` now; the owner decides when it is merged | Current; #202 |
| [0065](0065-keep-refusing-see-through-colours.md) | 2026-11-30 | Owner: keep refusing see-through colours, and note it in the developer notes | Current; refusal built, note not yet written |
| [0066](0066-lead-choices-for-address-comparison-and-replacement-checks.md) | 2026-11-30 | Lead (owner may overrule): address comparison and replacement checks | Current (unapproved); built in 611a02b, 7ef5d83, 0069d98, e97fbcc |
| [0067](0067-twenty-extra-go-live-links-a-day-for-trusted-members.md) | 2026-11-30 | Owner: past their own daily checks, a trusted member may put at most 20 more links live per day | Current; built in d3a3dc4 |
| [0068](0068-large-logos-are-shrunk-in-the-browser.md) | 2026-11-30 | Owner: logos over 2,000 dots are made smaller in the browser; vector logos are left alone | Current; built in 9186d07 |
| [0069](0069-links-that-go-live-during-an-outage-count.md) | 2026-11-30 | Owner: links that go live during an outage count against the member's daily checks | Current; built in d3a3dc4 |
| [0070](0070-picture-formats-are-capped-at-3000-dots.md) | 2026-11-30 | Owner: PNG-type pictures are capped at 3,000 dots (admin can raise it); SVG and PDF stay at 4,000 | Current; built in 90f365b |
| [0071](0071-alpha-and-beta-get-full-separate-program-copies.md) | 2026-11-30 | Owner: alpha and beta each get a full separate copy of the program | Current; not yet built |
| [0072](0072-test-copies-share-the-live-database.md) | 2026-11-30 | Owner: test copies share the live database, with per-copy values where they differ | Current; to be designed |
| [0073](0073-test-sites-keep-own-values-as-go2my-link-does.md) | 2026-11-30 | Owner: test sites follow Go2My.Link: own settings, plans and limits (following live), stricter limit applies, named people only | Current; not yet built |
| [0074](0074-test-sites-may-apply-additive-database-upgrades.md) | 2026-11-30 | Owner: a test site may apply database upgrades that only add things | Current; not yet built |
| [0075](0075-test-sites-email-only-testers.md) | 2026-11-30 | Owner: test sites email only listed testers | Current; not yet built |
| [0076](0076-only-test-accounts-can-be-deleted-from-a-test-site.md) | 2026-11-30 | Owner: only marked test accounts can be deleted from a test site | Current; not yet built |
| [0077](0077-testers-are-ticked-on-their-account.md) | 2026-11-30 | Owner: testers are let into test sites by a tick on their account | Current; not yet built |
| [0078](0078-real-member-actions-on-test-sites-only-for-test-accounts.md) | 2026-11-30 | Owner: on a test site, actions on members work only for test accounts | Current; not yet built |
| [0079](0079-test-site-addresses.md) | 2026-11-30 | Owner: alpha.cuercode.net and beta.cuercode.net, beta short links on beta.QRmy.Link | Current; not yet built |
| [0080](0080-one-shared-folder-for-uploaded-pictures.md) | 2026-11-30 | Owner: one shared folder for uploaded pictures | Current; built in 13ca128 (the upload needs it), 209f5f8 (every copy uses it) |
| [0081](0081-release-candidate-gets-its-own-test-site.md) | 2026-11-30 | Owner: release-candidate gets its own test site, uploaded by hand | Current; built in 13ca128 |
| [0082](0082-shared-database-is-first-set-up-from-alpha.md) | 2026-11-30 | Owner: the shared database is first set up from alpha, once, while empty | Current; built in 13ca128 (installer to alpha only), 4371b31 (empty database only) |
| [0083](0083-settings-groups-for-test-sites.md) | 2026-11-30 | Owner: which settings are per test site, always shared, or follow live | Current; built in 8316379, 3efc262 |
| [0084](0084-stop-shrinking-files-before-upload.md) | 2026-11-30 | Owner: stop shrinking script and style files before upload | Current; built in 6e5ea15 |
| [0085](0085-a-copy-that-cannot-tell-which-it-is-sends-and-takes-nothing.md) | 2026-11-30 | Owner: a copy that cannot tell which it is sends no email, takes no payments and calls no outside service | Current; built in 7309496, 5a50380 |
| [0086](0086-protected-forms-stay-closed-on-a-copy-that-cannot-tell.md) | 2026-12-01 | Owner: protected forms stay closed on a copy that cannot tell which copy it is | Current; built in 5a50380 |
| [0087](0087-lead-choices-for-copy-tags-and-jobs.md) | 2026-12-01 | Lead (owner may overrule): per-site record tags and scheduled jobs | Current (unapproved); built in e0455dd, 63d4b91 |
| [0088](0088-test-sites-get-a-small-share-of-the-daily-link-checks.md) | 2026-12-01 | Owner: test sites together get a small share (10%, adjustable) of the daily link checks | Current; built in 0cb8fed |
| [0089](0089-test-site-takedowns-by-their-own-jobs-are-enough.md) | 2026-12-01 | Owner: takedowns on test sites by their own jobs are enough | Current; built in 63d4b91 |
| [0090](0090-a-test-site-may-settle-codes-made-on-it.md) | 2026-12-01 | Owner: a test site may act on codes made on it, even a real member's | Current; built in 5178fe0 |
| [0091](0091-first-global-admin-made-by-a-server-command.md) | 2026-12-01 | Lead (owner may overrule): the first Global Admin is made by a server command | Current (unapproved); built in bdab506, df840b0 |
| [0105](0105-our-apps-connect-server-to-server-with-their-own-account.md) | 2026-12-23 | Owner: our own apps connect from their own server, each with its own CueRCode account | Current; not built |
| [0106](0106-code-contents-always-encrypted-with-configurable-keeping-time.md) | 2026-12-23 | Owner: code contents are always encrypted, and how long they are kept is configurable | Current; built (#232) |
| [0107](0107-api-keys-expire-after-twelve-months-unused-with-reminders.md) | 2026-12-23 | Owner: aPI keys expire 12 months after last use, with a 7-day overlap on replacement and email reminders | Current; built (#236) |
| [0108](0108-anonymous-codes-are-deleted-after-thirty-days.md) | 2026-12-23 | Owner: anonymous codes are deleted after 30 days; others choose within admin limits | Current; built (#232) |
| [0109](0109-unsaved-codes-of-account-holders-default-to-thirty-days.md) | 2026-12-23 | Owner: unsaved codes of account holders and apps are kept 30 days unless they choose otherwise | Current; built (#232) |
| [0110](0110-dynamic-destination-not-encrypted-yet.md) | 2026-12-23 | Owner: a dynamic code's destination address is not encrypted yet (stated exception to 0106) | Current; not built |
| [0111](0111-code-contents-have-their-own-encryption-key.md) | 2026-12-23 | Owner: code contents have their own encryption key | Current; built (#232) |
| [0112](0112-encryption-goes-live-on-every-copy-first.md) | 2026-12-23 | Owner: code encryption is released to every copy, live included, before real personal data | Current; the release itself is still to do |
| [0113](0113-dynamic-frame-text-is-encrypted-before-launch.md) | 2026-12-23 | Owner: a dynamic code's saved style, including frame text, is encrypted before launch | Current; built (#232) |
| [0114](0114-privacy-page-states-backups-with-a-time-limit.md) | 2026-12-24 | Owner: the privacy page says backups may hold deleted codes, up to a stated limit | Current; built (#232); the owner has still to confirm the period and set it |
| [0115](0115-erasure-and-download-cover-unsaved-codes.md) | 2026-12-24 | Owner: erasing an account and "Download my data" both cover codes made but never saved | Current; built |
| [0116](0116-emergency-admin-recovery-by-uploaded-file.md) | 2026-12-24 | Owner: emergency Global Admin recovery is by an uploaded one-time file | Current; built (#234) |
| [0117](0117-key-expiry-reminder-recipients-are-configurable.md) | 2026-12-24 | Owner: aPI key expiry reminders go to the account owner and Global Admins, configurably | Current; built (#236) |
| [0118](0118-routine-api-call-records-are-kept.md) | 2026-12-24 | Owner: routine API call records are kept for ever | Current; built |
| [0119](0119-expired-api-keys-are-kept-and-flagged.md) | 2026-12-24 | Owner: expired API keys stay in the database, marked as expired | Current; built (#236) |
| [0120](0120-keep-records-and-flag-them.md) | 2026-12-24 | Owner: keep database records and flag them; do not delete them | Current; built |
| [0121](0121-ended-sign-ins-are-flagged-in-place.md) | 2026-12-24 | Owner: ended sign-ins and passkeys are flagged where they are | Current; built |
| [0122](0122-unconfirmed-accounts-emptied-after-90-days.md) | 2026-12-24 | Owner: an account never confirmed loses its email address after 90 days (adjustable) | Current; built |
| [0123](0123-every-counting-mark-is-kept.md) | 2026-12-24 | Owner: every short-lived counting mark is kept | Current; built |
| [0124](0124-erased-account-records-are-kept.md) | 2026-12-24 | Owner: the empty record of an erased account is kept | Current; built |
| [0125](0125-ihymns-is-integrated-before-webms-intra.md) | 2026-12-24 | Owner: iHymns is integrated before WebMS-Intra | Current; not built |
| [0126](0126-one-cuercode-account-per-webms-intra-installation.md) | 2026-12-24 | Owner: one CueRCode account for each WebMS-Intra installation | Current; not built |
| [0127](0127-every-web-link-qr-code-gets-a-go2mylink-short-link.md) | 2026-12-24 | Owner: every web-link QR code goes through a Go2My.Link short link | Current; not built |
| [0128](0128-no-short-link-gives-a-labelled-direct-code.md) | 2026-12-24 | Owner: if no short link can be made, give a clearly labelled direct code | Current; not built |
| [0129](0129-web-link-short-links-work-until-ended-or-taken-down.md) | 2026-12-24 | Owner: a web-link short link keeps working until ended or taken down | Current; not built |
| [0130](0130-store-false-still-makes-the-short-link.md) | 2026-12-24 | Owner: "store: false" still makes the short link for a web-link code | Current; not built |
| [0131](0131-non-web-address-content-always-stays-direct.md) | 2026-12-24 | Owner: product (GS1), WhatsApp, Zoom and every other non-web-address content stays direct | Current; not built |
| [0132](0132-destination-address-encrypted-before-short-links-go-live.md) | 2026-12-24 | Owner: the destination address is encrypted before short links go live (answers 0110 again) | Current; not built; supersedes 0110's "not yet" |
| [0133](0133-go2mylink-keeps-full-scan-data-wording-to-be-fixed.md) | 2026-12-24 | Owner: Go2My.Link keeps full scan data for QR scans too; its wording is to be fixed | Current; wording fix owed |
| [0134](0134-members-see-and-stop-their-short-links.md) | 2026-12-25 | Owner: members get a list of their short links and can stop any of them | Current; built (switched off with short links) |
| [0135](0135-reported-and-suspended-addresses-of-short-links.md) | 2026-12-25 | Lead (owner may overrule): evidence, takedown and blocking for web-link short links | Current (unapproved), partly superseded by 0137; built (switched off with short links) |
| [0136](0136-what-stays-in-a-kept-record.md) | 2026-12-25 | Lead (owner may overrule): what stays, and what goes, when an old record is emptied instead of deleted | Current (unapproved); built |
| [0137](0137-reported-addresses-kept-while-a-suspension-stands.md) | 2026-12-25 | Owner: while a code is suspended, the address that was reported is kept (encrypted) for an appeal; emptied when the suspension is lifted | Current; built (supersedes parts of 0135) |
| [0138](0138-encryption-of-code-contents-stays.md) | 2026-12-25 | Owner: keep the encryption of stored code contents | Current |
| [0139](0139-second-sign-in-step.md) | 2026-12-26 | Owner: second sign-in step with authenticator app and passkeys; admins must have it before public launch; optional for members | Current; built (#218), requiring it is switched off |

Numbers 0092 to 0104 are used by records made on the owner's computer on 2026-12-01 that are not on GitHub yet.
