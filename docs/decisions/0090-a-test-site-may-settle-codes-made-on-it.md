# 0090 — A test site may act on codes made on it, even a real member's

- **Date:** 2026-12-01
- **Issue:** #210
- **Question:** On a test site, actions on members work only for test accounts. As built, if a real member makes a dynamic code on a test site, an administrator there can suspend, restore or sort out that one code; the live site cannot, so otherwise it would be stuck. Is that acceptable?
- **Answer (owner):** **Yes, for those codes** (the recommended option): only codes made on that test site can be acted on there, even when the owner is a real member.
- **Rules out:** leaving such a code with no site able to act on it; extending the exception to anything else about a real member.
- **Where implemented:** `5178fe0`.
- **Supersedes:** nothing. A stated exception to 0078.
