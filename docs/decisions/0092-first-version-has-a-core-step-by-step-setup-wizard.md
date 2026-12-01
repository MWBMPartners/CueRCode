# 0092 — A step-by-step set-up wizard for the core steps

- **Date:** 2026-12-01
- **Issue:** #216
- **Question 1:** Are you happy with the server command that creates the first administrator?
- **Answer (owner):** "Include this as part of a step by step installation and setup wizard"
- **Question 2:** What should the set-up wizard cover in the first version?
- **Answer (owner):** **Core steps** (the recommended option): a step-by-step web wizard that checks the server meets the requirements, creates the database tables, creates the first administrator, sets the website address, sets up email and sends a test, adds the human-check keys, then shows the scheduled-job lines to copy and a final checklist. Other services (payments, dynamic codes) stay in the admin screens.
- **Rules out:** a wizard that only creates tables and the administrator; collecting every service's settings in the wizard for the first version.
- **Where implemented:** not yet built.
- **Supersedes:** the "no account through the web setup page" part of 0091.
