# 0065 — Keep refusing see-through colours in the API

- **Date:** 2026-11-30
- **Issue:** #197
- **Question:** The API used to accept 8-character colours with a see-through setting (such as `#00000000`). These can make an invisible, unscannable code, so they are now refused, although the API's documentation promises not to make rules stricter in this version. Keep refusing them?
- **Answer (owner, in their own words):** "Keep refusing but not in dev notes in case we want to revert"
- **How it is read (lead):** keep refusing, and **note** it in the developer notes so it can be reverted ("not" taken as a typing slip for "note"). The owner was told this reading and may correct it.
- **Rules out:** accepting see-through colours for now.
- **Where implemented:** refusal in `bf09f8e` and related; the developer note is not yet written.
- **Supersedes:** nothing. An exception to the v1 "no tightened validation" promise.
