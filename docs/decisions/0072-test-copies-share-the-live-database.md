# 0072 — Test copies share the live database

- **Date:** 2026-11-30
- **Issue:** #210
- **Question:** Go2My.Link's test copies share the live database, with separate values only where they must behave differently; the CueRCode option just picked said the test copy would have its own database. Which should CueRCode's test copies do?
- **Answer (owner):** **Share, like Go2My.Link** (not the recommended option, which was a separate database). The option was put with its cost: one database to manage, but test activity changes real data, and the separation has to be designed and built before launch.
- **Rules out:** a separate test database as the arrangement.
- **Where implemented:** not yet built; which values differ per copy is to be designed and confirmed with the owner.
- **Supersedes:** the "own database" part of the option chosen in 0071. 0030 (alpha uses alpha.QRmy.Link) stands and needs a per-copy value.
