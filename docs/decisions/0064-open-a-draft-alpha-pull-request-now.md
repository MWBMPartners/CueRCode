# 0064 — Open a draft pull request into alpha now

- **Date:** 2026-11-30
- **Issue:** #162
- **Question:** The latest independent check says the work now on GitHub is safe to move to the `alpha` test branch while dynamic codes stay switched off, and GitHub only runs the full automatic tests once a pull request exists. Open it now as a draft (cannot be merged by accident; nothing is uploaded to the web host until merged)? The Codex review and the real-browser check are still to do.
- **Answer (owner):** **Open a draft now** (the recommended option). Later fixes join the same pull request once each has been checked. The owner decides when it is ready and merged.
- **Rules out:** merging it, or marking it ready, without the owner.
- **Where implemented:** pull request #202, opened at `3559d6a`.
- **Supersedes:** nothing. Answers the question reserved by 0026.
