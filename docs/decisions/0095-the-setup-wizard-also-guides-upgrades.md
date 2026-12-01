# 0095 — The set-up wizard is also the upgrade wizard

- **Date:** 2026-12-01
- **Issue:** #216
- **Question:** Raised by the owner while the set-up wizard was being built.
- **Answer (owner):** "The installation wizard should also become an "upgrade wizard" when an update/upgrade has just been installed to ensure any migrations and database updates happen properly"
- **Read as (lead; the owner may correct):** when new program files bring database upgrades that are not yet applied, the wizard takes a Global Admin through them step by step: what is waiting, the backup confirmation, applying them, checking the result, and any follow-up steps, with a clear way to resume or see what failed. It follows the existing rules (0074 on test sites, 0085 on a copy that cannot tell which it is, frozen upgrades), and is not usable by anyone else.
- **Rules out:** leaving upgrades to be noticed and applied by hand with no guidance.
- **Where implemented:** not yet built.
- **Supersedes:** nothing. Extends 0092.
