# 0114 — The privacy page says backups may hold deleted codes, up to a stated limit

- **Date:** 2026-12-24
- **Issue:** #232
- **Question:** How should the privacy page deal with deleted codes still held in backups?
- **Answer (owner):** say so, with a limit: copies are kept up to a set period and then dropped. The owner confirms the period with the host.
- **Rules out:** saying nothing; mentioning backups with no period.
- **Where implemented:** `public_html/privacy.php` sections 7 and 8 and the setting `backup_keep_days` (Settings > How long QR codes are kept, #232). It starts blank, and the page says nothing about backups until it is filled in: confirming the period with the host is a step before launch (`docs/INSTALL.md` section 10).
- **Supersedes:** nothing.
