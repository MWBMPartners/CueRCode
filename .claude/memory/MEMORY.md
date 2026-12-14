# Memory Index

> Resuming? Read `.claude/HANDOFF.md` §0 first. Standing rules: `.claude/CLAUDE.md` "Standing Rules".

- [feedback_local_claude.md](feedback_local_claude.md) - Keep all Claude config/memory within `.claude/` in the repo
- [feedback_audit_first.md](feedback_audit_first.md) - Always audit issues against codebase before closing; never assume prior completion claims
- [feedback_plain_english.md](feedback_plain_english.md) - Explain everything in plain English, no jargon (2026-09-23)
- [feedback_push_and_workflow.md](feedback_push_and_workflow.md) - Commit AND push to work-in-progress; one PR to alpha later; after-each-task steps (2026-09-23)
- [feedback_model_routing.md](feedback_model_routing.md) - Opus sequential for planning, Sonnet/Haiku to build, Codex review loop, AI-tool fallback (2026-09-23)
- [feedback_flexible_commercial.md](feedback_flexible_commercial.md) - Everything commercial (tiers, prices, discounts, trials, lifetime, PAYG, VAT) is Global-Admin-editable data, never hard-coded (2026-10-05)
- [feedback_questions.md](feedback_questions.md) - Ask decisions as proper questions (question tool): options described, recommended first, and why (2026-09-25)
- [feedback_watchdog.md](feedback_watchdog.md) - Set a watchdog on anything that finishes later (CI, merges, deploys, background agents); silence isn't success; don't move on until it's done (2026-09-24, #116)
- [feedback_gha_shell_testing.md](feedback_gha_shell_testing.md) - Test Actions steps with the shell GitHub really uses: no `shell:` = `bash -e` WITHOUT pipefail (2026-09-25, #124)
- [feedback_writer_agents.md](feedback_writer_agents.md) - Give writer agents explicit file allow-lists; the handoff's task numbers aren't theirs (2026-09-23)
- [feedback_polish_check.md](feedback_polish_check.md) - Polish check: `php tools/check_site_polish.php` + real-browser pass at 6 widths before alpha PRs; no "AI-made" tells (2026-10-05, #137)
- [project_overview.md](project_overview.md) - CueRCode QR code service, branch cadence, current state pointer
- [user_role.md](user_role.md) - Developer at MWBM Partners Ltd, prefers detailed comments, full PHP notation, thorough GitHub project management
- [feedback_grouped_dependency_prs.md](feedback_grouped_dependency_prs.md) - One grouped PR per target branch for Dependabot/security updates; merge tiers first, main last (2026-12-14)
