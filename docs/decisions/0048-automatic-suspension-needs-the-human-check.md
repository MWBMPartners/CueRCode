# 0048 — Automatic suspension needs the human check to be on

- **Date:** 2026-11-29
- **Question (plain words):** Reports from 3 different people suspend a dynamic code automatically. With the human check off, a script could pretend to be 3 people. What should happen?
- **Answer (owner):** **Require the human check.** Dynamic codes can only be switched on when the human check is on. If it is later switched off, reports are still received and emailed but suspend nothing automatically.
- **Rules out:** switching dynamic codes on without the human check; automatic suspension from reports that passed no check.
- **Implemented in:** not yet built.
- **Supersedes:** nothing.
- **Issue:** #183.
