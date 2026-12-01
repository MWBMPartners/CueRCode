# Round seventeen: independent Opus check of 504ca21..c41df6a (2026-11-30)

Reviewer worked on an exported copy; outside services were stand-ins. Codex review still owed.

**Verdict:** safe for the `alpha` pull request with dynamic codes off. The code-scanner fixes hold and the database jobs pass when run as GitHub runs them. M1 is worth fixing before `alpha`, and certainly before `beta`.

## Findings
- **M1** Old cached scripts break the new pages after a deploy (no version on asset addresses; `.js` caching rule never applies; the service worker installs from the browser cache). Shown: sign-up cannot pass the human check, or the generator is unusable, for up to a week. Fix: version asset addresses, set the script mark inline, `cache: 'reload'` in the worker.
- **M2** (mostly older) SVG logos are refused or silently dropped on PHP 8.5/8.6 (`fn_qr_logo.php` `detectEmbeddableLogoMime()`).
- **M3** (older, widened) The no-JavaScript generator has no rate limit (60 large PDFs in 24 seconds; the API allows 30 an hour).
- **L1** a part of the data download can silently become `null`; a mid-way failure leaves a cut-off file with status 200. **L2** some no-JavaScript failures show nothing, messages are escaped twice, a library message is shown raw. **L3** a code comment split from its value.
- **Info** older faults noted: XML download named `.json`; version change does not refresh the preview; test suite leaves thousands of temporary files; one unit test runs out of memory on PHP 8.4 at 128 MB.

## Run by the reviewer
Unit 12258, 0 failed (PHP 8.5.12); lint 440 files; PHP 8.6 scan 0; polish 0 problems; 14 database scripts passed on MySQL 8.0.36, 8.4.13, MariaDB 10.6.28 under PHP 8.4 with production settings; headless Chrome with scripts on and off. Not checked: real provider widgets, real host, GitHub's own runners, Codex.
