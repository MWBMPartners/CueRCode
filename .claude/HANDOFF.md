# 🤝 CueRCode — Session Handoff

> **Read this first.** Current state only; overwrite it as work moves. History: `.claude/plans/history/` and git. What shipped: `CHANGELOG.md`. Decisions: `docs/decisions/` (one file each, README index; never edit a record). Done and not done: the GitHub issues. Cite issue numbers and commit hashes, not line numbers.
> Written to be picked up cold by any AI tool or person, from these files alone.

**Written:** 2026-12-01, about 09:45 UTC. **State: paused cleanly.** Nothing is running: no agents, no background jobs, no watchers. Nothing is half-merged and the working tree is clean once this file is committed.

## 0. ⚡ Latest (the whole of this file is current; start here)
Paused on 2026-12-01. Next action: section 3, item 1, after asking the questions in section 5.

## 1. Goal
Owner: work autonomously to the **first launch**: free service plus dynamic QR codes, nobody charged (decision 0023); the free service launches first if Go2My.Link is not live (0028). Ask the owner before anything outside the standing approvals. **The owner merges the pull request into `alpha`; no AI tool does.**

## 2. Where the code is
- Folder: this repository, branch `work-in-progress`.
- **On GitHub:** `411c2a3` (passed the round-thirty-one check). **All 15 GitHub checks pass.**
- **Draft pull request #202** (`work-in-progress` into `alpha`, decision 0064). Still a draft. **Not ready to merge** (see section 4).
- **Local only, not on GitHub, not independently checked:** everything in `git log --oneline origin/work-in-progress..HEAD`. The code in it:
  - `085c0f9` round-thirty-one fixes (#217)
  - `e11ae57`, `6062ad6` the eight-step set-up wizard (#216, decisions 0092-0094)
  - `d519dc1` merge of `9df7779..61ca52d`: browser-pass fixes (#219) and Gravatar off unless switched on (0100, upgrade `0060`)
- These commits exist only on this computer until they are checked and sent.

### What was tested on the local code
| Check | Result |
|---|---|
| At `d519dc1` (merged): `php tests/run.php` | 15011 of 15011 passed |
| At `d519dc1`: `php-lint.sh`, PHP 8.6 scan, `check_site_polish.php` | clean (521 files); 0 findings; 0 problems, 9 warnings (legal gaps) |
| Database scripts on the **merged** code | **not run** |
| Upload test (`tools/deploy/test-sftp-deploy.sh`) on the merged code | **not run** |
| Wizard branch alone (builder) | 21 database scripts on MySQL 8.4; wizard script also on MariaDB 10.6; upload test 245/245; headless browser walk |
| Page-fix branch alone (builder) | 19 of 20 database scripts on MySQL 8.4, the one failure an outdated test then fixed and rerun; headless browser at six widths |
| MariaDB and MySQL 8.0 on the whole merged set | not run |

## 3. Next, in order
1. **Opus check ("round thirty-two") of `411c2a3..HEAD`** on an exported copy: wizard security above all (it creates the owner account from a web page), the page fixes, Gravatar, the merge; run unit, database scripts (MySQL 8.4, MariaDB 10.6) and the upload test. Fix, then send (section 8).
2. **Upgrade wizard** (decision 0095): not started. The wizard builder suggests `/admin/upgrades/` becomes the wizard itself, one engine (`fn_migrations.php`), one upgrade at a time, verify afterwards, banner on admin pages and sign-in, audit start-up against a database several upgrades behind, "After an update" in `docs/INSTALL.md`.
3. **Fix #220** (two real Codex findings: stale safety verdict on a queued link; suspension for an address already changed).
4. **Update checker and installer** (#218, decisions 0096-0098, 0101-0104; plan `.claude/plans/updater-plan.md`). Ask the open questions (section 5) first. Build order U1-U9 in the plan; keep the "one method per site" refusal (U4) before the first alpha upload.
5. **Legal gaps** (#38, decision 0099): draft proposed wording for the 9 "TEMPLATE" gaps in `terms.php` and `privacy.php` from what the code really does, plus the list of facts only the owner knows. Do not publish it without the owner's check.
6. **Codex review** of everything after `53c0cfb`, and a fuller pass over accounts, administration, upgrades and drawing (the last run was short; `.claude/plans/launch-codex4-report.md`).
7. Re-run the real-browser pass on changed pages; update `DEV_NOTES.md`, `README.md`, `PROJECT_STATUS.md` for #219; move finished review reports in `.claude/plans/` to `history/`.
8. Tell the owner #202 is ready for **their** merge.

## 4. Why #202 is not ready
Wizard before the first alpha upload (0093); updater before the first alpha upload (0096); upgrade wizard (0095); the local commits unchecked; Codex owed.

## 5. Waiting on the owner — questions to ask (use the question tool, recommended option first, plain words)
1. **Decision 0101:** "both methods" — may each site use either the GitHub upload or in-site updates (one at a time, switchable), or may both write the same site? 0097 (one way per site) stands until answered.
2. **Decision 0103:** the authenticator-app check does not exist yet. Build it before the first alpha upload (about a week more), or emailed code first and the app later?
3. Updater: database copy before installing; who sets version numbers; sealing tool (`minisign`); where the update list lives (all four written out in `.claude/plans/updater-plan.md`).
4. The page fixes made the API stricter (web addresses with spaces refused; some code types refuse a missing main field; error messages reworded) although `openapi.json` promises version 1 never tightens checks. Keep, as a recorded exception like 0065, or relax?
5. Optional: the shared decisions checker expects headings `# D-NNN · title`; this register uses `# 0001 — title` and records are never edited. Leave, or change the checker?
6. Lead choices never approved by the owner (may overrule any): decisions 0009, 0017, 0018, 0036, 0043, 0055, 0060, 0066, 0087.

## 6. Waiting on the owner — things only they can do
- **NEVER create the GitHub variable `SFTP_ENABLED`.** The old upload jobs on `main`, `beta`, `alpha` and `release-candidate` would upload old code, untested, without checking the server's identity. The new switch `CUERCODE_DEPLOY_ENABLED` stays off until the set-up in `docs/INSTALL.md` section 1a is done.
- Server set-up (`docs/INSTALL.md`): service folder, domains (`cuercode.net`, `alpha.`, `beta.`, `rc.`), database, credentials files, GitHub environment `sftp-deploy`, deploy key, cron lines, human-check keys for each site, tester ticks.
- Later: Microsoft email details; `abuse@cuercode.net` mailbox and forwarding; Google Web Risk key; Go2My.Link going live with its issues **#358-#363** and settings; QRmy.Link / alpha.QRmy.Link / beta.QRmy.Link; solicitor review of the legal pages.
- Older items: DreamHost libbrotli question (#150); stale Dependabot branches and the old backup branch (deleting needs approval); #136 decisions.

## 7. Switch-on blockers beyond this pull request
- **Dynamic codes:** Go2My.Link side (#358-#363, #276), #220, open boxes in #209, #214 and later check issues; set-up steps in `docs/INSTALL.md`.
- **Automatic upload:** owner set-up; a real dry run; check from outside that test sites are closed to strangers.

## 8. How to work here (rules that caught us out)
- Standing rules: `.claude/CLAUDE.md` and the device-wide instructions. Plain English; report at each commit and keep going; record every owner decision (`docs/decisions/` + issue) at once; search decisions before asking.
- Model tiers (0001): gather = cheaper model, medium effort; plan = Opus, high; build = Sonnet (money and security = Opus); **every check or review = Opus**, then Codex.
- Review loop: build, independent Opus check on an exported copy, fix, send only checked commits, Codex.
- **Sending to GitHub** (decision 0008, only `work-in-progress`, only checked commits): `git fetch -q origin && git merge-base --is-ancestor origin/work-in-progress <sha> && gitleaks detect --source . --config .gitleaks.toml --redact --no-banner --exit-code 1 --log-opts="<previous>..<sha>" && git push origin <sha>:refs/heads/work-in-progress`, then watch all #202 checks to completion.
- Secret scanner: an exception must carry `targetRules`, or gitleaks 8.30.1 skips the whole file (#180). Prove another value in that file is still reported.
- A safety hook refuses shell commands whose text mentions a push together with the word for the default branch: write such notes with the file tools, not inside the command.
- Never use broad `pkill -f` patterns: one stopped other sessions' processes on 2026-12-01. Stop only exact process numbers you started.
- Codex: only the account default model works; usage limits recur (wait, do not buy more).
- Database upgrades: pushed ones are never edited; `0044` and `0060` are taken; `0045`-`0059` unused.
- Test commands: `php tests/run.php`, `bash tools/ci/php-lint.sh`, `php tools/php86-compat-scan.php`, `php tools/check_site_polish.php`, `bash tools/ci/run-integration-tests.sh` (throwaway databases), `bash tools/deploy/test-sftp-deploy.sh` (needs a git checkout).

## 9. Left in place on this computer (nothing deleted)
- Merged worktrees under `.claude/worktrees/`: `agent-a27572d61df985ce1` (`wip-210-copies`), `agent-aad402f54bb2d66c3` (`wip-219-polish`, marked locked); older `agent-a0be0cf52871adf3a`, `agent-acc2c673d210fae4c`. Removing them needs the owner's approval.
- Three stopped, empty checker containers `r18rv-*`. The owner's other containers (`g2ml-*`, `ffmpeg-*`, others) are not ours; `g2ml-local-web` and `g2ml-local-mysql` stopped when the disk filled on 2026-11-30 and were not restarted by us.
- The session's temporary folder (exports, logs, screenshots) may disappear; everything needed is in the repository.
- The disk filled completely once (2026-11-30); check free space before heavy runs (168 GB free at this writing).

## 10. Cold start
1. `git status`; `git log --oneline origin/work-in-progress..HEAD`; `gh pr checks 202`.
2. Read this file, then `docs/decisions/README.md` from 0023, and `.claude/plans/first-launch-plan.md` (older sections predate decisions 0071-0104).
3. `php tests/run.php`.
4. Ask the owner the questions in section 5, then take section 3 from the top.
