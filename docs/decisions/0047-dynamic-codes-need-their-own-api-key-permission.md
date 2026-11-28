# 0047 — Dynamic codes need their own API key permission

- **Date:** 2026-11-28
- **Question (plain words):** Members' API keys let their own programs use CueRCode. As built, a key that may generate codes could also make dynamic codes, and a key that may change saved codes could re-point or switch off every printed dynamic code, including keys made before the feature. What should happen?
- **Answer (owner):** **A separate permission.** Making, changing or switching off dynamic codes through an API key needs a new permission that a member chooses deliberately.
- **Rules out:** existing permissions covering dynamic codes; removing API access to dynamic codes altogether.
- **Implemented in:** not yet built.
- **Supersedes:** nothing.
- **Issue:** #166.
