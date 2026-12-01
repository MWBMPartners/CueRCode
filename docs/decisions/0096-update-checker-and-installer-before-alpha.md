# 0096 — An update checker and an in-site installer, both before the first alpha upload

- **Date:** 2026-12-01
- **Issue:** #218
- **Question 1:** Raised by the owner: "We should also have an integrated update/upgrade checker and be sbke to download and install it from there internally"
- **Question 2:** When do you want the update checker (tells a Global Admin a newer version exists) and the installer (downloads it and replaces the program files from inside the admin pages)?
- **Answer (owner):** **Both before alpha** (not the recommended option, which was the checker first and the installer after launch). The option was put with its cost: the launch waits noticeably longer.
- **Rules out:** shipping the first alpha upload without both; leaving the installer until after launch.
- **Where implemented:** not yet built.
- **Supersedes:** nothing. Adds to 0092-0095.
