# 0094 — The first-administrator command stays as a fallback

- **Date:** 2026-12-01
- **Issue:** #216
- **Question:** Should the server command for creating the first administrator also remain, for when the web wizard cannot be used?
- **Answer (owner):** **Keep both** (the recommended option): the wizard is the normal way; the command is a fallback that still only works while no administrator exists.
- **Rules out:** removing the command.
- **Where implemented:** `bdab506`.
- **Supersedes:** nothing. Approves the command described in 0091.
