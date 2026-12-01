# Codex review of 82855d0..53c0cfb (2026-12-01, five pieces, read-only)

Codex's account default model, reasoning effort high. Each piece ran for only one to two minutes, and two pieces say they did not finish their whole area: treat this as a partial review, not a clean pass. No tests run by Codex.

- **Copies** Medium: the test-site gate judged the signed-in session before the API key. Already fixed after the reviewed commit (`add7f6e`); not re-checked by Codex.
- **Redirects** Medium, OPEN: the daily check can suspend a code for an address its owner has already changed while the check was running (`fn_dynamic_qr_takedown.php` about 1917). Check under the row lock that the checked address is still current; otherwise discard and check the new one.
- **Safety** Medium, OPEN: a failed attempt to apply a queued link resets `safeAt`, so an old "safe" answer is treated as fresh and the link can go live days later without a new check (`fn_link_checks.php` about 1894). Set `safeAt` only when the provider answers safe; keep the original time on retry.
- **Drawing** nothing found (incomplete).
- **Accounts** nothing found (incomplete: administration, settings and upgrades not all traced).

Still owed: Codex over everything after `53c0cfb`, and a fuller pass over accounts and drawing.
