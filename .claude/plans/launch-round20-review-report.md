# Round twenty: independent Opus check of 17244db..4a08814 (2026-11-30)

Reviewer worked on an exported copy; outside services were blocked. Codex review still owed.

**Verdict:** NOT yet safe for the `alpha` pull request, because of M2 (affects every visitor's output). Not sent to GitHub until fixed.

## Findings
- **M1** `PATCH /api/v1/qrcodes/{uuid}` never got the larger request limit: `'carriesPicture' => true` sits inside `requiredScope` in `public_html/api/v1/index.php` (about lines 505-512). 1.5 MB logo answers 413. The test greps source text; it should load the route table or make a real call. CHANGELOG, openapi.json, DEV_NOTES and SECURITY F-065 say it works.
- **M2** Codes are drawn up to 49% smaller than asked at small sizes (`$scale = intdiv(...)` in `fn_qr_options.php`); a 362-character vCard at 200 px comes out 105 px; 12 sampled 300 px codes that read before no longer read. Fix: round to the nearest whole scale, rounding down only to respect the cap.
- **M3** a damaged picture with a good header still gives a code with an empty square and no note (`rejectUnreadableBase64Logo()`); the documents say it is refused. Fix: refuse when the logo fails to load.
- **L1** other data-address forms dropped silently. **L2** `logo_uploads` database test builds a photo whose size depends on the GD build, so its setup fails on the PHP 8.4 image; pad to a fixed size. **L3** late-shrink race still open when the file dialog is cancelled or the type is wrong. **L4** bulk with a shared logo is slow (25 items 18.5 s). **L5** body read in full before the length check when no size is declared.
- **Info** size estimate refuses wrapped data a little early; cap note wording with frames; bulk description in openapi.json.

## Run by the reviewer
Unit 12651/12651 (PHP 8.5.12), 12619/12620 (PHP 8.4 without WebP); lint 453 files; PHP 8.6 scan 0; polish 0 problems; database scripts 15 of 16 on MySQL 8.0.36 and MariaDB 10.6.28 (the one failure is L2). Memory at 128 MB held in 144 worst cases. Not checked: real browser, real host, paper scans, Codex.
