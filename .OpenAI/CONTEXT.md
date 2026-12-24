# 🧭 CueRCode — Context for Codex / OpenAI tools

Copyright (c) 2025-2026 MWBM Partners Ltd — last updated 2026-09-23 (#108)

## Read first
1. `.claude/HANDOFF.md` §0 — current position, task queue, cold-start steps.
2. `.claude/CLAUDE.md` — code standards, file layout, libraries, and the
   **Standing Rules** (they apply to Codex exactly as they apply to Claude).
3. Plans and prices (7n Phase 2, #31): `DEV_NOTES.md` "Plans and prices runbook"; plan `.claude/plans/7n-admin-commerce-plan.md`.
4. Emergency admin recovery (#234, decision 0116; review owed): `DEV_NOTES.md` "Admin area and the first Global Admin"; code `_functions/fn_admin_recovery.php`.

## Project in one paragraph
CueRCode is a QR-code (and barcode) generator website plus REST API, written in
PHP with MySQL (supported versions: see `docs/decisions/0002-php-support-matrix-8-4-to-8-6.md`) (MySQLi prepared statements only), hosted on Dreamhost
shared hosting (no Docker, no Composer — libraries are downloaded and hosted
manually). Domains: CueRCode.net (main), CueRCode.me, QRmy.Link (used for
dynamic-redirect links). The API spec is
`web/CueRCode.net/public_html/api/v1/openapi.json`, browsable at `/api/docs/`.

## Branches
`work-in-progress → alpha → beta → release-candidate → main`.
All work is committed and pushed to **`work-in-progress`** only. One pull
request `work-in-progress → alpha` is opened later. No extra/stacked PRs.

## Checks to run before committing
- `find web tests -name '*.php' -print0 | xargs -0 -n1 php -l` — no errors
- `php tests/run.php` — all pass (needs the gitignored libraries under
  `web/CueRCode.net/_libraries/`; CI downloads them automatically)

## Codex's role in the review loop
Claude Code plans and builds → **Codex reviews** → issues fixed → Codex reviews
again until nothing is found. When Codex builds (fallback), Claude does a FULL
review once it's available again. Record every review outcome in
`.claude/HANDOFF.md` §0.

## Owner preferences (short)
- Plain English, no jargon, in all feedback.
- Progress shown as a table of queued tasks with a status for each.
- Decisions asked as proper questions: options described, recommended first, and why.
- Work autonomously; ask questions up front; keep the handoff up to the minute.
- Watchdog every step that finishes later (CI, merges, deploys, background
  work): don't move to a dependent step until it has really finished and the
  result has been checked (#116, `.claude/CLAUDE.md` Standing Rules).
- GIRFT — Get It Right First Time.

## 2026-12-23: plan 1.2 stage 1 (`store: false`)

Built, not pushed. `store: false` on `/generate` and `/barcode` keeps nothing; `/bulk-generate` no longer records items. Stages 2-7: `.claude/plans/retention-and-encryption-plan.md`. Reviews owed.

## 2026-12-24: plan 1.2 stage 6 (choosing keeping times, #232)

Built, not pushed. `keep_days`, `keep_until`, `code_keep_days`, `GET /qrcodes?saved=false`, the account page's "Codes you have not saved", the setting `backup_keep_days`. Rules: `DEV_NOTES.md`, "Choosing keeping times". Next: stage 7. Reviews owed.
