# 0070 — PNG-type pictures are capped at 3,000 dots

- **Date:** 2026-11-30
- **Issue:** #207
- **Question:** The generator offers pictures up to 4,000 dots wide. With the memory limit usual on shared web hosting, a 4,000-dot PNG runs out of memory and fails; 3,000 just fits; PDF and SVG are fine at any size. What should the first version do?
- **Answer (owner):** **Cap PNG-type at 3,000** (the recommended option): PNG, JPEG, GIF and WebP are limited to 3,000 dots, with a note suggesting SVG or PDF for bigger prints (both stay at 4,000). A Global Admin can raise the cap if the web host copes.
- **Rules out:** offering picture formats above the cap by default; relying on a larger memory limit being available.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
