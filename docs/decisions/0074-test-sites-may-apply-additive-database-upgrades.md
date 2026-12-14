# 0074 — A test site may apply database upgrades that only add things

- **Date:** 2026-11-30
- **Issue:** #210
- **Question:** Newer code on a test site often needs the shared database extended, which changes the live database permanently. Who may apply such upgrades?
- **Answer (owner):** **Test site, additions only** (the recommended option): a Global Admin on a test site may apply upgrades that only add things, after confirming a backup exists. Upgrades that alter existing data wait for the live site.
- **Rules out:** a test site altering existing data by upgrade; live-only application of every upgrade.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
