# 0049 — Destinations on known short-link services are refused

- **Date:** 2026-11-29
- **Question (plain words):** The safety check sees only the address typed. Another company's short link hides the final page. What should happen?
- **Answer (owner):** **Refuse known shorteners:** addresses on a list of well-known short-link services are refused; the list is editable in the admin screens.
- **Rules out:** the server visiting destinations to follow them; accepting known shorteners at launch.
- **Implemented in:** not yet built.
- **Supersedes:** nothing.
- **Issue:** #183.
