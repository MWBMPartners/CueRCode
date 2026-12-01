# Plan: update checker and signed in-site installer (#218)

Opus planner, 2026-12-01, from an export (decisions 0096-0098; also 0011, 0025, 0040, 0071-0095). Nothing built.

## Main risks
The site replaces its own program: a mistake in the signature check could let someone else's code in; a mistake in the switch could take live down. Signatures protect only sites updated from inside. Version numbers are broken today (`version-bump.yml` writes folders that are no longer uploaded; every site runs `public_html/infoAppVer.php`). `release.yml` mislabels release candidates, does not pin actions, publishes at once. Going back is safe only after add-only database upgrades. Unknown on DreamHost, measure first: file-owner permissions, time and memory limits, code cache, `sodium`/`zip`/`curl`, reaching GitHub. Size about 13-14 thousand lines, 3-5 days of building plus checks; owner about 1 hour once and 15 minutes a release.

## Release
GitHub release assets: `cuercode-<version>.zip` (exactly the upload's staged tree; shared `tools/deploy/stage-tree.sh`), `manifest.json` (version, channel, commit, requirements, minimum upgrade-from, upgrades and whether add-only, per-file SHA-256), `manifest.json.minisig`; plus a permanent `update-feed` release holding `feed.json` and its signature (rising sequence number, expiry, withdrawn versions, revoked keys). Channels: live finished only; rc adds rc; beta adds beta; alpha all.

## Signing
PHP `sodium` Ed25519; owner uses `minisign` on their Mac; public keys only in code (`_includes/data/update_signing_keys.php`); `fn_update_verify.php` accepts only the modern format and a signed comment naming the file. `tools/release/seal-release.php` rebuilds the file list from the owner's own checkout and stops on any difference before signing; owner publishes. Rotation, loss and theft: new key in an old-key release; lost key means one update by upload; stolen key revoked by a feed it signs.

## Release build
`release.yml`: full checks (0025, 0040), tag must match the version, pinned actions, draft only, never signs.

## Checker
Daily in the every-minute job, per copy, no GitHub API, HTTPS to fixed GitHub hosts only, size and time limits, refuses on an unsure copy, sends only a generic client name; rejects unsigned or older feeds; admin banner, `/admin/versions/`, one email per new version, off for test copies by default.

## One method per site
File `<copy>/.cuercode-update-method` (`upload` default, or `in-site`); upload refuses `in-site` or a running install lock; installer refuses otherwise.

## Installer
Work area `<copy>/CueRCode.net/_updates/` with journal and lock. Short resumable steps: verify list and manifest; resumable download checked before opening; extraction driven by the manifest (no `extractTo()`, no odd paths, size caps); the upload's own checks shared via `fn_update_guard.php`, shared lock texts and never-touch list; carry over server-owned files; keep two previous programs; database backup tick; switch by renaming four program folders under a maintenance flag; test copies closed first, final lock last; code-cache reset; verify and hand to the upgrade wizard. Undo from the admin page (never a download); broken-new-version recovery by a 24-hour one-time undo link, a rescue command, or written SFTP steps.

## Access and safety
Global Admin, password within 5 minutes, CSRF, extra check, change log, emails on every install; never automatic; never older or withdrawn versions.

## Tests
Unit (signatures, manifests, bad zips, guard parity, forced stops, refusals) and a Docker scenario with Apache, a throwaway release server and test key; DreamHost probe; a real rehearsal after the first alpha upload.

## Build order
U1 version number and release build; U2 verification and sealing; U3 checker; U4 method file and upload refusal; U5 shared guard; U6 download and unpack; U7 switch, undo, rescue; U8 wizard hand-over; U9 documents. Each with an Opus check and Codex.

## Owner questions (section 13)
Q1 method per site; Q2 how the method is changed; Q3 extra check before installing; Q4 recovery from a broken version; Q5 database copy; Q6 who sets version numbers; Q7 sealing tool; Q8 where the update list lives.
