# 0059 — Limits on changing a dynamic code back and forth

- **Date:** 2026-11-29
- **Issue:** #193
- **Question 1:** Where should the line be for changing a code back and forth between web addresses?
- **Answer (owner):** "Once a daay as recommended, butthat could still allow a member tochange it every day, for many consecutive days. We need a hard limit of some kind also, with a "cooling off" period in which they cnanot change that code again!" The recommended option was: a member may go back to an address the code used in the last 24 hours once a day (to undo a mistake), a second time that day is refused, and at most 10 changes per code per day.
- **Question 2:** What should the starting numbers for the hard limit be? An "undo" means going back to an address the code used in the last 24 hours, or switching it off and on again. A Global Admin can change the numbers or end a cooling-off early.
- **Answer (owner):** **3 in 30 days, 7 days** (the recommended option): the third undo within 30 days locks that code against changes for 7 days. It keeps working as it is during that time.
- **All numbers are Global Admin settings.**
- **Rules out:** unlimited back-and-forth changes; a daily limit alone.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
