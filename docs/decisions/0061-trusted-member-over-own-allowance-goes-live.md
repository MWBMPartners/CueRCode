# 0061 — A trusted member who has used their own daily allowance

- **Date:** 2026-11-29
- **Issues:** #193, #185
- **Question:** A trusted member may use 100 danger checks a day. When the whole site's daily checks run out, a trusted member's links go live first and are checked later. What should happen when one trusted member has used up only their own 100 for the day?
- **Answer (owner):** **Go live, check later** (not the recommended option, which was to make them wait). The option was put as: treated like the site-wide run-out; the separate cap of 20 live-but-unchecked links per trusted member still applies, so at most 20 extra links could be live unchecked.
- **Rules out:** making a trusted member's link wait only because their own allowance is used up.
- **Where implemented:** not yet built.
- **Supersedes:** the lead choice built in `723d983`, which made such links wait.
