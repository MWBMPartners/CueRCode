# 0054 — A dynamic code made on the generator page uses the chosen style

- **Date:** 2026-11-29
- **Issue:** #167
- **Question:** On the main QR code generator page a signed-in member can tick a box to make a dynamic code (one whose web address can be changed after printing). The built version draws it in the plain default style, ignoring the colours, logo and frame chosen on the page. What should happen in the first version?
- **Answer (owner):** **Use their chosen style** (the recommended option): the dynamic code looks like the preview they designed, with the same colours, logo and frame. The option was put with its cost: some more building and checking before launch, including making sure the styled code still scans.
- **Rules out:** launching with plain generator-made dynamic codes and styling later; removing the box from the generator page.
- **Where implemented:** not yet built.
- **Supersedes:** nothing.
