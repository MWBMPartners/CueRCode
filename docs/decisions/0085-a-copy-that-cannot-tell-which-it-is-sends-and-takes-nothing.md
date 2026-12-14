# 0085 — A copy that cannot tell which copy it is sends no email and takes no payments

- **Date:** 2026-11-30
- **Issue:** #210
- **Question:** A copy of the site knows which one it is from a marker file. If that is missing or wrong, it today still sends email and would take payments using the live site's keys. What should such a copy be allowed to do?
- **Answer (owner):** **No email, no payments** (the recommended option): pages still show, with a red warning to administrators, but it sends no email, takes no payments and calls no outside service until the marker is fixed. If it happens to the live site, email stops until fixed.
- **Rules out:** an unsure copy behaving like the live site for email, payments or outside services.
- **Where implemented:** email refusal in `7309496`; the rest not yet built.
- **Supersedes:** nothing. Tightens the plan's "unknown shows live values".
