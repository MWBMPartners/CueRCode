# 0073 — What may be changed on a test site: the same rule as Go2My.Link

- **Date:** 2026-11-30
- **Issue:** #210
- **Question:** Test sites share the live database. On a test site, what may a Global Admin change in that shared data (plans, prices, limits, trusted members, suspended codes, other people's accounts)?
- **Answer (owner):** "same rule/behaviour in this case as Go2My.Link"
- **Go2My.Link's recorded rules (its branch `work/2026-11-27` at `0b2955a`):**
  - D-049 and D-056: test sites keep their own copy of settings and switches, plans and limits, page wording and page designs, built before launch.
  - D-070: a test site follows live for anything it has not deliberately changed.
  - D-086: when something is created on a test site, the stricter of the test and live limits applies.
  - D-075 and D-058: actions that act on real people or live jobs are refused on test sites (view only).
  - D-087 (the owner's words, said to apply to the owner's other projects too): "general users will not be able to access the Test Sites. Only very specific users will have access to test (non production) sites - like iHymns"; D-088: access is chosen for each test site; Global Admins always get in.
- **For CueRCode:** settings and switches, plans, prices and limits get per-test-site values that follow live until changed; the stricter limit applies; only named people may use a test site. How actions on real members (trust, suspensions, abuse handling) behave, and how named people are let in, are put to the owner separately.
- **Rules out:** a test site changing live settings, plans or limits; test sites open to the public.
- **Where implemented:** not yet built.
- **Supersedes:** nothing. Builds on 0072.
