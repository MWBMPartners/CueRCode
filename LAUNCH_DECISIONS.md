<!--
  =============================================================================
  🚀 CueRCode - Pre-Launch Decisions & Owner Actions
  File: LAUNCH_DECISIONS.md
  @copyright 2025-2026 MWBM Partners Ltd. All rights reserved.
  =============================================================================
-->

# 🚀 CueRCode — Pre-Launch Decisions & Owner Actions

> **Run through this checklist before launching.** It collects the decisions and
> external setup that **only the owner** can make — things the autonomous build
> cannot decide (money, credentials, legal, cost, live-server, and abuse-surface
> go/no-go calls). Each item links the tracking issue. Last updated **2026-09-23**.

---

## A. GitHub repo / security settings (Settings → Code security)  — issue #64

- [ ] Enable **Dependabot alerts** + **Dependabot security updates**.
- [ ] Enable **Secret scanning** + **push protection**.
- [ ] **GitHub Advanced Security / Code Security** for CodeQL (per-committer cost on private repos). Decision received: **"Both"** (Semgrep now + GHAS for CodeQL). Done 2026-12-14: the two transitional `continue-on-error` lines are removed (#221).
- [x] **Vendored-library dependency coverage** (PHP libs + CDN JS have no manifest, so Dependabot can't see them). Choose: **(A)** metadata-only `composer.json`/`package.json` for advisory PRs, or **(B)** a scheduled "vendored-deps watch" Action.
      → **Answered 2026-10-05: a monthly scheduled watch job (option B)** — HANDOFF task 7p.
- [x] **Merge PR #72** (deps/security → `main`) — done (2026-09-23 audit: `main` now has `.github/dependabot.yml`).
- [ ] Add **branch protection** + required status checks on `main`, `alpha`, `beta` **and** `release-candidate`. Checked 2026-09-25: `alpha`, `beta` and `release-candidate` only block deleting the branch, so anyone with write access can push straight to them; `main` requires a pull request, but repository admins can bypass that. "Test suite" is not a required check anywhere yet. (`main`, `alpha` and `beta` also deploy on push via `deploy.yml`.)
- [ ] Replicate the scanning workflows (codeql/semgrep/ci) onto **`beta`** — **2026-09-23 audit update**: `codeql.yml` and `semgrep.yml` are already on `beta`. What's still missing is `ci.yml` (tests, PHP syntax check, secret scan) — it's on `work-in-progress`, `alpha` and `release-candidate` but **not** on `beta` **or `main`**.
- [ ] **emoji-ingest.yml** (#68) only fires on its monthly schedule once it reaches `main` — GitHub only runs scheduled workflows from the default branch. Currently only on `alpha`/`work-in-progress`.

## B. Pricing & billing  — see `Pricing_Strategy.md`, issues #25 / #53 / #70

> **Owner design rule (2026-10-05): flexibility in EVERYTHING commercial.** Every tier, price, discount, trial, lifetime deal, PAYG pack and feature placement must be editable by a Global Admin — today's plans may look completely different in 1–5 years. Today's answers are the starting defaults, not fixed rules.

> **Answered 2026-11-22 (admin & commerce plan, `.claude/plans/7n-admin-commerce-plan.md` §11):**
> - Public pricing page until charging starts: **new £ draft prices**, "Prices include VAT", Enterprise "Contact us — from £99/month", buy buttons "Coming soon".
> - Accessibility extras (Braille caption, tactile frame, Avery labels): **switches built now, everything stays free until charging starts**; on launch day the owner moves the extras to paid plans in the feature grid.
> - Combining discounts: **allowed, chosen per discount when it is created** (default: does not combine). A discount that does not allow combining takes priority: no combining in that purchase and the **biggest saving wins**.
> - Changing a plan people already pay for: changes that **give more** apply to everyone; changes that **take away** are blocked unless confirmed with a reason, or released as a **new version** for new customers.
> - Built 2026-11-26 (task 7n Phase 2, #31): the prices, currencies, VAT wording, price promise and "show prices" are now edited in the admin screens (`/admin/plans/`, `/admin/settings/`); apply database upgrade 0004 after deploying. The $ and € amounts are still to be entered.
> - Live database to keep: **none — start fresh**.
> - ✅ Answered 2026-11-24 (decision 0007): the £20 pay-as-you-go cap = most spent on credit packs per calendar month, per currency.

- [x] **Final GBP price points** (DRAFT): Pro £6.99/mo · £49.99/yr; Business £24.99/mo · £199.99/yr; Enterprise floor ~£99/mo.
      → **Answered 2026-10-05: start with the draft prices — but every plan and price must be editable by a Global Admin** (task 7n).
- [x] **Currency** at launch: GBP-only vs +USD/EUR price points (schema supports multi-currency per price-point).
      → **Answered 2026-10-05: £, $ and € from launch** ($/€ amounts set in the admin screens).
- [x] **VAT** display + registration treatment on `/pricing/`.
      → **Answered 2026-10-05: prices include VAT, with an admin switch to change the display if rules/circumstances change.** Accountant check on registration + EU digital-sales VAT still advised.
- [x] **Launch discount**: automatic 25% off ×12 months, end 2026-12-31 — go/no-go.
      → **Answered 2026-10-05: yes, until 31 Dec 2026 — plus a flexible discount system (general, limited-use and single-customer codes; editable periods).**
- [x] **Founder Lifetime** deal: £119.99 one-off, 500-redemption cap, 60-day window — go/no-go.
      → **Answered 2026-10-05: yes — Founders Lifetime first (£119.99 / 500 / 60 days as starting values), and more lifetime deals later (e.g. Black Friday); price, plan, own limits and time/quantity availability all admin-adjustable.**
- [x] **Education / non-profit** discount: 50% forever + verification method.
      → **Answered 2026-10-05: 50% off, checked by hand.**
- [x] **PAYG**: at launch or post-launch; pack prices (£4.99/£19.99/£59.99); monthly spend cap (£20).
      → **Answered 2026-10-05: at launch** (packs, prices and monthly cap admin-adjustable).
- [x] **Trial stance**: freemium-only vs card-free 14-day Pro trial.
      → **Answered 2026-10-05: an admin switch/settings to offer Pro trials.**
- [x] **Minimum sellable Pro**: gate charging on the E1a dynamic-QR + analytics MVP shipping (don't sell "dynamic codes" that don't exist yet).
      → **Answered 2026-10-05: yes — no charging until dynamic QR is live.**
- [x] **Refund / cancellation** terms (30-day money-back? cooling-off?) → `terms.php`.
      → **Answered 2026-10-05: 30-day money-back, cancel anytime** (wording via legal review #38).
- [x] **Grandfathering** commitment wording for early adopters.
      → **Answered 2026-10-05: yes, with an adjustable option — "while subscribed" or a set period.**
- [x] Confirm **accessibility outputs stay free** at all tiers (recommended differentiator).
      → **Answered 2026-10-05: SOME PAID — basics free, some extras on paid plans; exact split set in the admin plan editor** (proposal: free = accessible preset, contrast check, print-size calculator; paid = Braille caption, tactile frame, Avery PDFs).
- [x] **Barcode generation** tier placement (#69): Anonymous vs Free-and-up.
      → **Answered 2026-10-05: everyone, including visitors not signed in (as now).**

## C. Payments & external providers

- [ ] **PayPal** business credentials + webhook endpoint (#26, gate G-002).
- [ ] **SSO IdP app registrations**: Microsoft 365 + Google (client BUILT-inert) (#19/#20/#55, gate G-004).
- [ ] **Microsoft Graph email** creds + DKIM/DMARC (#29, gate G-005) — unblocks email verification/reset.
- [ ] **Bot-protection keys**: Cloudflare Turnstile > reCAPTCHA > hCaptcha (F-012).

## D. Legal

- [ ] **Legal-counsel review** of `privacy.php` / `terms.php` (multi-jurisdiction templates) (#38).
- [ ] Data-processing / GDPR sign-off (export + erasure already BUILT).
- [x] **Confirm how long email records are kept** (#122) — **answered 2026-09-25: 30 days for sent/skipped and 90 for given up, as DEFAULTS that a Global Admin can change** (the admin settings editor, #31, must expose them); one-time links on given-up emails **kept 24 h** for re-sending — confirmed.
- [ ] Legal review (#38), decision 0137: may the address of a reported code be kept for as long as the code is suspended, without a time limit, also after its owner's account is erased; and should "Download my data" list it?
- [ ] Put the confirmed email-record periods into `privacy.php` §7 with the legal review (#38).

## E. Live-server verification (E10 soft-launch gate) — owner-run

- [ ] **#13** — installer on live Dreamhost (tables/seed/lock).
- [ ] **#17** — all 26 QR types × 6 formats generate scannable output.
- [ ] **#18** — all API v1 endpoints (CORS, rate-limit, auth, Swagger).
- [ ] **#22** — responsive + WCAG on real devices/screen-readers.
- [x] **RESOLVED 2026-11-25 (B10, #65): the 26 PNGs are now committed, so Imagick is NOT needed.** (Original note follows.) **`php-imagick` availability on Dreamhost** (2026-09-23 audit correction) — emoji logos already ship with committed PNG copies, so they work regardless of Imagick. Only the **26 predefined brand logos** (#65) still need either Imagick on the live server at request time, **or** a one-off run of `tools/render_logo_pngs.php` on any machine with an SVG rasteriser, with the resulting 26 PNGs committed to the repo. (SVG-output logos work regardless, for both.)
- [ ] Confirm the PHP extensions **`zip`** (bulk ZIP downloads), **`bcmath`** (PDF417 number-mode barcodes) and **`curl`** (email/SSO outbound calls) are enabled on Dreamhost (2026-09-23 audit, #13; the installer doesn't check `zip`/`bcmath` yet — #113).
- [ ] **Upload `_libraries` by hand** (chillerlan/php-qrcode + php-settings-container, FPDF, tecnickcom/tc-lib-barcode + tc-lib-color) and the local Bootstrap/jQuery/FontAwesome copies (2026-09-23 audit, #7/#36/#44; follow-up #113) — the SFTP deploy workflow does not ship any of these. For Bootstrap and jQuery this matters today: if the live jsDelivr copy is ever unreachable, the site's own fallback code switches to these local files, so the site loses styling/scripts without this step. FontAwesome is different — its local copy isn't wired to a fallback check yet (#119), so uploading it now is harmless prep, not something the site currently relies on.
- [ ] **Create `_auth_keys/auth_creds.php` by hand** on the live server (2026-09-23 audit, #13/LAUNCH_PREP_VERIFICATION.md; template gap tracked in #113) — `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, optionally `DB_PORT`/`DB_CHARSET`, and `ENCRYPTION_KEY`. No template file is tracked in the repo (`.gitignore`'s `**/_auth_keys/*.php` rule blocks it).
- [ ] Confirm the `SFTP_*` secrets in the `sftp-deploy` environment + `CUERCODE_DEPLOY_ENABLED=true` for auto-deploy (never `SFTP_ENABLED`; #210, docs/INSTALL.md section 1a).

## E1. New items from the 2026-09-23 issue audit

- [x] **A way to enter encrypted credentials** — either the admin screen (#31) or, as a stop-gap before that exists, a one-off `setConfig()` script run by hand on the live server. Needed to switch on email (#29), SSO (#55), bot protection and PayPal (#26). Follow-up #115.
      → **Answered 2026-10-05: the admin settings screen (part of #31), built FIRST (task 7n).**
- [ ] **Add the DreamHost cron job for the email queue runner** (#112, built 2026-09-25) — without it no sign-up or reset email is sent. Steps: DEV_NOTES.md → 'Email queue runner'. Then do a live test send.
- [x] **`install.sql` re-run safety and an upgrade script** (#70/#11; follow-up #113) — fixed 2026-11-23 (numbered upgrades). As first reported: running `install.sql` a second time currently fails with a "duplicate column" error partway through (the flexible-pricing `ALTER TABLE ADD COLUMN` statements have no existence guard), and there is no upgrade script for a database installed before recent schema changes. Needed before the first real database test.
- [x] **#48 — contrast warning vs block**: should the Accessible-QR contrast check only warn (as now) between 3:1 and 4.5:1, or refuse to generate?
      → **Answered 2026-10-05: keep warning only between 3:1 and 4.5:1 (below 3:1 is refused).**
- [x] **#40 — JPEG XL**: needs another host/VPS capable of writing it, or a decision to drop the format for good.
      → **Answered 2026-10-05: keep it — on the build list; planning must find a way to produce JPEG XL that DreamHost can't.**
- [x] **Image-based foreground/background fill** (ProjectBrief §3): now tracked in #115 — scope it there, or decide to drop it — it's currently missing from both the UI and the API.
      → **Answered 2026-10-05: build it (#115) — on the build list.**
- [x] **#16 — WebAuthn/passkeys**: go-ahead for gate **G-006**.
      → **Answered 2026-10-05: go-ahead (gate G-006) — on the build list.**
- [x] **#34 — internationalisation (i18n)**: go-ahead to start building the translation framework.
      → **Answered 2026-10-05: go-ahead — on the build list.**

## F. Architecture gates (owner go/no-go)

- [x] **G-007 — dynamic redirect layer** (`/r/{uuid}`). Foundational for dynamic QR (#27), dual-function QR (#71), scan analytics (#33), and geo/platform rules. **The app becomes a redirect host** (phishing/abuse/uptime surface) — this is the key decision that unlocks a whole cluster of features. **See Section H below for the full owner-decision list (O-1…O-11) this gate is waiting on.** — **Approved 2026-09-25 for the alpha test group** (public only after the §2.6 must-list; see §H O-1).
- [x] **Dual-function QR / ProjectEPass** (#71 + ProjectEPass#18) — approve the sanctioned-app credential + payload-signing scheme; agree the scan-to-check-in contract with the ProjectEPass team. See H, O-6/O-7/O-8/O-10. — **Approved 2026-09-25** (defaults for O-6/O-7/O-10 accepted; confirm the contract on ProjectEPass#18).
- [ ] **F-004 CSP/SRI** completion (needs live-UI verification).

## G. Feature scope confirmations

- [x] **Emoji asset set** (#67): decided in practice — Twemoji v17.0.3 curated ~400 starter set shipped (SVG+PNG); #67 closed 2026-09-23. Growing to the full ~3,700 set remains optional.
- [x] **Emoji-ingest** automation (#68): built as a **diff-report issue** (bot-PR mode is a documented future opt-in). It only runs once it's on `main`.
- [x] **Barcode library** (#69): confirm vendoring `tecnickcom/tc-lib-barcode` (LGPL-3) for 1D+2D.
      → **Answered 2026-10-05: keep tc-lib-barcode.**

## H. Dynamic + dual-function QR (gated) — issues #27 / #71 / #33, gate G-007

> **Build status:** Stages **S0** (schema + pure core) and **S1** (owner-facing
> destination API) are **BUILT and DARK/INERT** — see
> `.dev-team/dynamic_dualfn_design.md` for the full phased plan and
> `.claude/HANDOFF.md` §0 for the implementation summary. **Nothing is live**:
> `tblQRRedirects`/`tblQRScans`/`tblResolveNonces` exist but are unreachable by
> any public route; the `dynamic_url` QR type seeds `isActive=0` (invisible to
> `GET /api/v1/types`); the `dynamic_qr_enabled` kill-switch seeds `'0'`; and
> there is **no `public_html/r/` redirect endpoint anywhere in the codebase**.
> **⚡ 2026-09-25: the owner APPROVED building S2 + S4 for the alpha test group (answers below; must reuse Go2My.Link's short-code system on QRmy.Link) — queued as the next big task in `.claude/HANDOFF.md` §0 (task 7j).** **Stage S2 (the live `/r/{uuid}` route) and Stage S4 (dual-function QR /
> `GET /api/v1/resolve/{uuid}`) are BUILT-READY (fully designed, schema in
> place) but NOT STARTED — both are explicitly gated on the G-007 owner
> sign-off below**, per this cycle's build instructions.

The following owner decisions (design doc §9, `O-1` through `O-11`) must be
made — or explicitly deferred with a documented default — before Stage S2
work begins:

- [x] **O-1 — G-007 go/no-go** (the master gate): approve CueRCode as a
      public redirect host. **Split sign-off requested**: (a) alpha test
      group at Stage S2, (b) production/main promotion only once every §2.6
      MUST-list item in the design doc is evidenced (abuse-report page +
      takedown runbook + SLA, auto-suspend tripwire live, rate limits
      burst-tested, ToS covering redirect abuse, reputation-provider decision
      made, daily anomaly monitoring, Cloudflare proxy recommended).
      → **Answered 2026-09-25: YES — build it; switch on for the alpha test group only; public/production only once the §2.6 anti-abuse must-list is in place. Must reuse Go2My.Link's short-code linking mechanism on our own QRmy.Link address.**
- [x] **O-2 — Destination schemes**: `https`-only at launch (**recommended
      default — already the seeded behaviour**: `redirect_allow_http=0`) vs
      allowing `http` behind the `redirect_allow_http` setting.
      → **Answered 2026-09-25: https only (default accepted).**
- [x] **O-3 — URL-reputation provider**: none / Google Safe Browsing / Web
      Risk. Needs an owner-supplied API key + a `privacy.php` disclosure
      (destination URLs would be shared with the provider); confirm the
      sync-check **fail-open** stance (a third party being unreachable must
      never block an owner's own edit).
      → **Answered 2026-09-25: Google Web Risk first, Google Safe Browsing as fallback, and a pluggable provider list so others (e.g. Microsoft's equivalents) can be added. Planning must confirm Safe Browsing's terms allow a paid service. Privacy-policy disclosure still needed.**
      → **Changed 2026-11-27 (decision 0029): Safe Browsing is non-commercial only; use Web Risk plus a second paid provider.**
- [x] **O-4 — Abuse ops**: auto-suspend threshold (default proposed: 3
      distinct-IP reports within 24h), takedown SLA wording, an `abuse@`
      mailbox.
      → **Answered 2026-09-25: defaults accepted (3 distinct-person reports in 24 h → auto-suspend; takedown promise; abuse@ mailbox — owner to create).**
- [x] **O-5 — Cloudflare proxy** in front of the redirect host before
      production (recommended; org Cloudflare accounts already exist).
      → **Answered 2026-09-25: yes — Cloudflare in front of QRmy.Link before public launch.**
- [x] **O-6 — ProjectEPass signature contract**: HMAC-SHA256 with
      server-side verification + a "secret never ships in the app binary"
      clause (**recommended**); Ed25519 deferred to the offline `/e/{segments}`
      variant. Confirm on ProjectEPass#18, including per-organiser-org vs
      per-platform sanctioned-app registration granularity.
      → **Answered 2026-09-25: HMAC-SHA256 checked on the server, secret never in the app (default accepted; confirm on ProjectEPass#18).**
- [x] **O-7 — Nonce TTL / clock skew**: 120s TTL / ±30s skew defaults —
      confirm with the ProjectEPass team.
      → **Answered 2026-09-25: 120 s / ±30 s (default accepted; confirm with ProjectEPass).**
- [x] **O-8 — `dual_function_qr` tier placement**: **seeded now** as
      business+enterprise only (Pricing_Strategy.md §3.4/§3.5 — no enterprise
      plan is seeded yet, so only `business` currently has it `true`) vs an
      enterprise-only restriction; confirm the `sanctioned_apps` limit values
      (1 / −1 proposed) when Stage S4 seeds them.
      → **Answered 2026-09-25: Business + Enterprise (default accepted).**
- [x] **O-9 — FG-006 (geo/platform variant rules) deferral**: confirmed —
      seam-only for now (`resolveRedirectDestination()` is the single future
      plug-in point), no owner action needed unless this changes.
      → **Answered 2026-09-25: deferral confirmed.**
- [x] **O-10 — Check-in authority**: ProjectEPass is authoritative for
      check-in; CueRCode only logs resolve events (**recommended** — confirm
      as ProjectEPass#18's final contract point).
      → **Answered 2026-09-25: ProjectEPass is in charge of check-ins; CueRCode only records scans (default accepted).**
- [x] **O-11 — Printed redirect domain**: `cuercode.net/r/` vs the tertiary
      **`QRmy.Link`** (shorter URL → lower QR version/larger modules, and —
      decisive for the abuse-reputation posture — partitions redirect-abuse
      reputation away from the primary product domain, so a Safe-Browsing
      blocklist event on the redirect domain never takes the main site down
      with it). **Seeded now** as `https://QRmy.Link`
      (`dynamic_redirect_base_url` tblSettings key,
      `buildPayload_dynamic_url()`) — **owner-confirmable before any code is
      printed for real; hard to change after printed material is in
      circulation.**
      → **Answered 2026-09-25: QRmy.Link.**

---

### Cross-references
- Strategy: `Pricing_Strategy.md` · Roadmap: `PROJECT_ROADMAP.md` · State: `.claude/HANDOFF.md` (§0) · Findings: `SECURITY.md` · Machine state: `.dev-team/autopilot.json` · Dynamic-redirect design: `.dev-team/dynamic_dualfn_design.md`.
- Open issues for the above: #64 (deps/security), #65/#66/#67/#68 (logo/emoji), #69 (barcodes), #70 (flexible pricing), #71 (dual-function QR), #27 (dynamic QR), #33 (scan analytics), #25/#53 (tiers/PayPal), #26 (PayPal), #29 (email), #37/#38 (privacy/legal), #55/#19/#20 (SSO), #13/#17/#18/#22 (live tests), #82 (this cycle's S0/S1 tracking issue).
