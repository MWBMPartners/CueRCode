# 0086 — Protected forms stay closed on a copy that cannot tell which copy it is

- **Date:** 2026-12-01
- **Issue:** #210
- **Question:** If the live site's marker file is ever missing or damaged, the build closes sign-in, sign-up, password reset and abuse reporting with "please try again later", because it can no longer run the human check. Should those forms be closed?
- **Answer (owner):** **Keep them closed** (the recommended option): nothing gets through unchecked; administrators see a red warning; members cannot sign in until it is fixed.
- **Rules out:** letting password sign-in through without the human check on such a copy.
- **Where implemented:** `5a50380`.
- **Supersedes:** nothing. Completes 0085; for this case it narrows the sign-in-only fallback of 0037.
