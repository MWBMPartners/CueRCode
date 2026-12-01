# 0063 — Addresses that differ only after the "?" are different addresses

- **Date:** 2026-11-29
- **Issue:** #196
- **Question:** The back-and-forth limit can be dodged by spelling the same web address differently, which is being fixed. Two addresses that differ only in the part after a "?" (for example `?offer=spring` and `?offer=summer`): should switching between them count as going back and forth?
- **Answer (owner):** **Different addresses** (the recommended option). Only going back to exactly the same one counts as an undo. Someone inventing new endings is still limited by the 10 changes a day and the daily check allowance, but would not start a cooling-off.
- **Rules out:** ignoring the part after the "?" when deciding whether a change is an undo.
- **Where implemented:** not yet built.
- **Supersedes:** nothing. Refines 0059.
