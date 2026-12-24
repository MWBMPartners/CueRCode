# 0126 — One CueRCode account for each WebMS-Intra installation

- **Date:** 2026-12-24
- **Issue:** #225
- **Question:** `.claude/plans/app-integration-plan.md` §5, Q3 — WebMS-Intra is given out to organisations as an install. Who should hold the CueRCode account each install uses: one account per installation, or one account shared by every installation?
- **Answer (owner):** One account for each installation (the plan's recommended option).
- **Rules out:** one shared CueRCode account used by every organisation's WebMS-Intra install.
- **Why:** a leaked key then affects only its own organisation and can be switched off alone, rather than a single key sitting on many other people's servers.
- **Where implemented:** not yet (planning only; WebMS-Intra also still waits on dynamic codes - see decision 0125).
- **Supersedes:** nothing.
