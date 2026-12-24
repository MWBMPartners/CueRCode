# 0120 — Keep database records and flag them; do not delete them

- **Date:** 2026-12-24
- **Issue:** #237
- **Question:** (owner's instruction)
- **Answer (owner):** "unless legally required, database records shouldnt be removed, but should be flagged as inactive/expired etc as appropriate with logging date of deactivation, expiry, the last update (as well as when a record was first created)." Reason given: troubleshooting, debugging and tracing.
- **Rules out:** removing rows as routine clean-up.
- **Where implemented:** rule in `.claude/CLAUDE.md` and `.claude/DEVICE_WIDE_RULES.md`; built in stages (`.claude/plans/keep-records-plan.md`, #237), with the answers in 0121 to 0124.
- **Supersedes:** any earlier choice that removes rows without a legal need; each is named once the audit is done.
