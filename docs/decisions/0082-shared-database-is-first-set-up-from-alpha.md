# 0082 — The shared database is first set up from alpha, once

- **Date:** 2026-11-30
- **Issue:** #210
- **Question:** The live branch holds much older code than alpha. Where should the shared database be set up for the very first time?
- **Answer (owner):** **From alpha, once** (the recommended option): the first upload to alpha includes the setup page, which works only while the database is completely empty and is removed by the next upload.
- **Rules out:** releasing to live first; the setup page working against a database that already holds CueRCode tables.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
