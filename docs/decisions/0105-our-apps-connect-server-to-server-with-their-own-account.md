# 0105 — Our own apps connect from their own server, each with its own CueRCode account

- **Date:** 2026-12-23
- **Issue:** #225
- **Question:** How should our own apps connect to the API?
- **Answer (owner):** each app's server keeps its own secret key, and each app has its own CueRCode account. Go2My.Link is the first app. Both strands (this and the first launch) are interleaved.
- **Rules out:** keys inside web pages or phone apps; one shared company account; people signing in through each app (for now).
- **Where implemented:** not yet.
- **Supersedes:** nothing.
