# 0098 — In-site updates install only if signed with the owner's key

- **Date:** 2026-12-01
- **Issue:** #218
- **Question:** How should the site be sure a downloaded update is really the owner's and unaltered? (A signature is a seal made with a private key only the owner holds; the site checks it before installing.)
- **Answer (owner):** **Signed by your key** (the recommended option): only updates sealed with the owner's private key install, even if the GitHub account were broken into. The owner keeps one key safe and uses it when publishing a version.
- **Rules out:** trusting a download from the GitHub releases page without a signature; a private key held on GitHub or on any server.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
