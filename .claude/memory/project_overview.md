---
name: CueRCode project overview
description: CueRCode QR code generation service - Phase 1 audited with gaps, 43 GitHub Issues across 7 milestones
type: project
---

# CueRCode Project Overview

CueRCode is a comprehensive QR code generation service with web UI and RESTful API. Primary domain: CueRCode.net. Rebranded from QRmy.Link on 2026-02-27.

**Phase 1 (Core QR Engine) - AUDITED, gaps identified:**

- Bulk dev done in commit `73fc61e` (2026-02-27)
- Thorough audit conducted 2026-03-23 against revised ProjectBrief
- Only #8 (rebrand) confirmed fully complete and closed
- #1-#7, #9 reopened with audit review comments documenting specific gaps
- 5 new gap issues created: #39 (missing QR types), #40 (JPEG XL), #41 (closing PHP tags), #42 (colourblind mode), #43 (branding PNGs)

**GitHub Project (as of 2026-03-23):**

- 7 Milestones (all open except none closed yet)
- 43 Issues total (1 closed: #8 rebrand, 42 open)
- Clean ProjectBrief at `.claude/ProjectBrief.claude`

**Phase roadmap:** Fix Phase 1 gaps -> 1.5 (Server Testing) -> 2 (User Accounts, 10 issues) -> 3 (Payments) -> 4 (Integrations) -> 5 (Advanced Features) -> 6 (CI/CD & Legal)

**Key constraint:** Email integration (#29) should be prioritised alongside Phase 2 as it's needed for registration/password reset.

**Branch cadence (as of 2026-08-04, #64):** Four-tier promotion model
`work-in-progress → alpha → beta → release-candidate → main`. `work-in-progress`
is the SINGLE long-lived integration branch that feeds `alpha` (renamed from the
earlier `working`; a stray `working`@a4042c6 duplicate is stale). The four tier
branches are permanent; up-chain promotions are owner-gated. Scanning
(ci/codeql/semgrep), Dependabot version updates, and the
`security-propagate.yml` security-fix cherry-pick all cover ALL FOUR branches.
Note (2026-09-23): stale-branch cleanup is complete; repo auto-deletes PR head branches on merge, so recreate `work-in-progress` from `alpha` after each promotion. `git push --delete` is policy-blocked at the CI git proxy — stale branches
must be deleted via the GitHub UI. Full detail + current branch tips live in
`.claude/HANDOFF.md` §0.

**Current state (2026-09-23 night):** see `.claude/HANDOFF.md` §0 and `.claude/ISSUE_AUDIT_2026-09-23.md` (code-verified status of all 67 issues). Done today: #108 rules, #109 (main), #110 (RC), #111 Swagger/CSP, issue audit and docs refresh. Top open bug #112 (email queue never sent → sign-ups can't verify). Follow-ups #113/#114/#115. BLOCKER: GitHub Actions not starting jobs since ~20:20 UTC 2026-09-23 (owner to check billing/minutes).

**2026-09-25 afternoon:** owner answered 12 decisions (HANDOFF §0). #121 fix is on `main` (`e45b490`). **Dynamic QR + dual-function QR APPROVED for the alpha test group** — next big task (HANDOFF task 7j): must reuse Go2My.Link's short-code system on the QRmy.Link address; Web Risk → Safe Browsing → pluggable link checkers. Remaining launch decisions to be asked as questions at the start of the next session.

**Pricing page allow-list (#125, 2026-09-25):** `/pricing` only shows plan features/limits listed in `pricingAllowedDisplayKeys()` (`_functions/fn_pricing.php`), each with a label and a status (available / coming soon). A new plan key stays hidden until it's added there on purpose. When dynamic QR ships (HANDOFF 7j), switch `dynamic_qr`, `dual_function_qr`, `dynamic_codes` (and any other newly built ones) to available.

**How to apply:** Always audit issues against codebase before closing. Check PROJECT_STATUS.md for current status. Never assume prior completion claims are accurate. Cut new work from `work-in-progress`; promote via `work-in-progress → alpha`.
- **Second sign-in step (2026-12-26, #238, decision 0139):** built; every way of signing in goes through `issueUserSession()`; requiring it for Global Admins (`admin_second_step_required`) is off and must be on before the public launch. See `DEV_NOTES.md`.
