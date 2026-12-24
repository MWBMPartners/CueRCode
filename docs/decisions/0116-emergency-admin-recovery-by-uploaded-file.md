# 0116 — Emergency Global Admin recovery is by an uploaded one-time file

- **Date:** 2026-12-24
- **Issue:** #234
- **Question:** Do we need a secure emergency way in for a locked-out Global Admin, on hosts without command-line access?
- **Answer (owner):** "Add this to the plan and implement now", answering the proposal of a one-time recovery file uploaded to a private folder.
- **Rules out:** a standing secret web login or master password.
- **Where implemented:** `_functions/fn_admin_recovery.php`, `public_html/admin-recovery/`, `tools/admin-recovery-file-maker.html`; steps in `docs/INSTALL.md` section 5c; tests `tests/test_admin_recovery.php` and `tests/integration/admin_recovery_real_mysql.php`.
- **Supersedes:** nothing.
