# 0091 — The first Global Admin is made by a server command

- **Date:** 2026-12-01
- **Issue:** #210
- **Question:** On a brand-new shared database, how is the first Global Admin account made?
- **Answer (lead; the owner has not approved this and may overrule it):** a command run on the server by the owner (`admin_access.php first-admin <email>`), which creates the account and the role in one step. It works only while no account holds the Global Admin role (in any state), refuses an address that already has an account, works on any copy that knows which copy it is (a test copy included), needs a real terminal with the password typed hidden, and writes one change-log row without the password or address.
- **Rules out:** creating an account through the web setup page; taking over an existing account; using the command once a Global Admin exists.
- **Where implemented:** `bdab506`, `df840b0`.
- **Supersedes:** nothing. Complements 0010; a stated exception to the rule that test sites do not create accounts.
