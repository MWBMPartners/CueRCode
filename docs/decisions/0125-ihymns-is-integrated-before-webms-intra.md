# 0125 — iHymns is integrated before WebMS-Intra

- **Date:** 2026-12-24
- **Issue:** #225
- **Question:** `.claude/plans/app-integration-plan.md` §5, Q2 — iHymns has a ready client; WebMS-Intra needs editable (dynamic) codes, a later phase. May iHymns go before WebMS-Intra?
- **Answer (owner):** Yes (the plan's recommended option). iHymns needs only small client-side fixes (accept our SVG text, send `store: false`, test with `GET /me`); WebMS-Intra depends on dynamic codes, which wait for their own phase.
- **Rules out:** holding iHymns back until WebMS-Intra's dynamic-code dependency is ready.
- **Where implemented:** not yet (planning only).
- **Supersedes:** nothing.
