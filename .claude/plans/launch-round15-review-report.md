# Round fifteen: independent Opus check of 7816053..3559d6a (2026-11-29)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off. Round-fourteen M1 (styled PDFs failing) is fixed on every path tried. M1 below should be fixed before beta or release.

## Findings
- **M1** Large PDFs (3500-4000 px) with a logo, frame or see-through background run out of memory at 128 MB (`qrPdfFromPicture()`, FPDF unpacking the see-through layer); empty HTTP 500, temporary PNG left behind. Fix: no see-through layer unless asked, and/or cap the picture resolution; test at 128 MB.
- **M2** (blocks switch-on) Data download still runs out of memory at about 30 live codes with large uploaded logos. Fix: stream the export, include each logo once.
- **L1** `GET /formats` and `openapi.json` still say PDF has no logo, frame or transparency. **L2** the no-JavaScript route skips `validateCustomization()`. **L3** refusing see-through colours tightens validation inside API v1; no decision recorded (owner).
- **Info** OpenCV misses depend on size; PATCH records a print layout it never drew; the no-JavaScript generator form submits only the content fields, so format and style are lost (older than this range); upgrade 0019 verified to change only logo data; small notes.

## Run by the reviewer
Unit 12050, 0 failed; lint 434 files; PHP 8.6 scan 0; polish 0 problems; 14 database scripts passed on MySQL 8.0.46, 8.4.13, MariaDB 10.6.28; 504-request generation sweep. Not checked: phone, six-width browser pass by eye, real outside services, PHP 8.4/8.6, Codex.
