# 0057 — Daily link-check limits per person

- **Date:** 2026-11-29
- **Issues:** #185, #193
- **Question:** One free member could use up the whole shared daily allowance of link-safety checks. How many checks a day should any one member be allowed?
- **Answer (owner):** "per user per day usage limits shouold be configurable by global admin, but lets have it configured as follows by default: 100/day for verified members. 25/day unverified signed-in members. 10/day un-signed-in users."
- **Follow-up:** only signed-in members with a confirmed email address can make or change dynamic codes, so only they use a check. Asked what "verified" meant, the owner chose **"Verified = trusted"**: a member a Global Admin has marked as trusted gets 100 a day; every other member with a confirmed email gets 25; the 10 for signed-out visitors is saved as a setting that nothing uses today.
- **Rules out:** limits fixed in code; reading "verified" as "email confirmed"; a new limit on making ordinary QR codes.
- **Where implemented:** not yet built.
- **Supersedes:** nothing. Adds to 0052.
