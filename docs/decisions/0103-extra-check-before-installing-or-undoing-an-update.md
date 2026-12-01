# 0103 — Extra check before installing or undoing an update

- **Date:** 2026-12-01
- **Issue:** #218
- **Question:** Before an update is installed or undone the administrator re-types their password. What extra check should there be?
- **Answer (owner, in their own words):** "Emailed could or authenticator app (if configured/enabled)" ("could" read as "code").
- **Read as (lead):** an emailed 6-digit code, or a code from an authenticator app where the administrator has set one up and it is enabled. **No authenticator-app feature exists in CueRCode today**, so one has to be built for that half; whether it must be ready before the first alpha upload is still to be asked.
- **Rules out:** password only.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
