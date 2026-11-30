# 0069 — Links that go live during an outage count against the member

- **Date:** 2026-11-30
- **Issue:** #203
- **Question:** A trusted member has 100 danger checks a day, plus 20 extra links that may go live first afterwards. As built, a link that goes live before its check also uses one of the 100, even when the delay is not their doing (the checking service is down, or the whole site's checks ran out), so a long outage could use up their day. Is that right?
- **Answer (owner):** **Yes, count them** (the recommended option). Each such link still needs a check later, so counting it stops one member using up the shared checks afterwards. After 100 plus 20 their links wait until the next day.
- **Rules out:** leaving outage or site-wide run-out links uncounted.
- **Where implemented:** `d3a3dc4`.
- **Supersedes:** nothing. Completes 0067.
