# 0113 — A dynamic code's saved style, including frame text, is encrypted before launch

- **Date:** 2026-12-23
- **Issue:** #232
- **Question:** Should the frame text of dynamic codes be encrypted too?
- **Answer (owner):** yes, before dynamic codes go live.
- **Rules out:** widening the 0110 exception to cover style or frame text.
- **Where implemented:** `tblQRRedirects.styleJSON` as `cs1:<key name>:<encrypted>` while the switch is on (`_functions/fn_content_store.php`); no database upgrade. Styles saved earlier are encrypted by the every-minute job (`_functions/fn_content_reseal.php`).
- **Supersedes:** nothing.
