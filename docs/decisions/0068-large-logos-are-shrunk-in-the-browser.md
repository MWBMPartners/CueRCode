# 0068 — Large uploaded logos are made smaller in the visitor's browser

- **Date:** 2026-11-30
- **Issue:** #205
- **Question:** A very large uploaded logo (about 4,096 by 4,096 dots, allowed today) may need more memory than shared web hosting gives one request, and fail with a blank error. What should happen to very large logos?
- **Answer (owner, in their own words):** "shrink non-vector based images larger than 2000px width or height to 2000px in the users browser, keeping the same aspect ratio and alpha transparency detail. Vector based images are much smaller in file size so the pixel limit/resize doesnt apply to them"
- **Read with the option offered (lead):** where the browser cannot do it (no JavaScript, or a call to the programming interface), a picture over the limit gets a plain refusal; the 2,000 limit is a Global Admin setting.
- **Rules out:** refusing large logos from visitors whose browser can shrink them; resizing vector (SVG) logos; losing transparency or proportions.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
