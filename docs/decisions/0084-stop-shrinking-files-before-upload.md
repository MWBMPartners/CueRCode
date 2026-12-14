# 0084 — Stop shrinking script and style files before upload

- **Date:** 2026-11-30
- **Issue:** #210
- **Question:** Before upload the site's script and style files are shrunk with outside tools, now run sealed off. Keep shrinking?
- **Answer (owner):** **Stop shrinking** (the recommended option): the files on the server are exactly the ones that were tested, and no outside tool runs during upload.
- **Rules out:** minifying or otherwise rewriting files during upload.
- **Where implemented:** not yet built.
- **Supersedes:** the shrinking step kept in `71a138c`.
