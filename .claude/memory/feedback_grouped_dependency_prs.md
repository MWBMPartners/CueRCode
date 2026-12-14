---
name: Grouped dependency-update PRs
description: One PR per target branch for all Dependabot/security updates, to avoid merge races (2026-12-14)
type: feedback
---
When GitHub Security or Dependabot updates dependencies, create ONE pull request per target branch containing ALL updates for that branch, not one per dependency/alert.

**Why:** fewer open PRs and no merge race conditions between PRs touching the same files.

**How to apply:** `.github/dependabot.yml` has a group per branch covering version and security updates (`applies-to`); hand-made security fixes follow the same rule; merge tier branches first, `main` last; flagged alerts get checked and fixed. Repo rule is in `.claude/CLAUDE.md` (CI/CD section); device-wide copy in `.claude/DEVICE_WIDE_RULES.md`.
