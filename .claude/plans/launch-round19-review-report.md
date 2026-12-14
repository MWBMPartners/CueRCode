# Round nineteen: independent Opus check of 1b85870..c557d0d (2026-11-30)

Reviewer worked on an exported copy; outside services were blocked. Codex review still owed.

**Verdict:** safe for the `alpha` pull request. No broken page, weakened protection or script injection found, including the upgrade from the previous deploy with an installed offline worker, on real Apache. Three new-behaviour faults should be fixed before `beta` or launch.

## Findings
- **M1** Shrunk photo logos above about 190 KB are refused by the API's 256 KB request limit with a technical message (`api/v1/index.php`, `cuercode-logo-shrink.js`).
- **M2** Bulk generation silently drops logos over 2,000 px and reports success (`fn_api_bulk.php`).
- **M3** "Download my data" is still silently partial when a database read fails part-way (`fn_api_account.php` part readers swallow errors).
- **L1** a late shrink result overrides a later logo choice. **L2** kept dynamic-code styles with 2,001-4,096 px logos fall back to plain. **L3** asset versions always read from `public_html/`.
- **Info** hard-coded "2 MB" wording; API messages now plain text and undocumented as such; corrupt-picture wording; shared server folders across alpha and live deploys; brief mid-upload window for admin pages; missing favicon; stale comment in `deploy.yml`.

## Run by the reviewer
Unit 12507/12507 (PHP 8.5.12), 12481/12482 (PHP 8.4, the one failure an image without WebP); lint 447 files; PHP 8.6 scan 0; polish 0 problems; 14 database scripts passed on MySQL 8.0.46 and MariaDB 10.6.28; Apache 2.4.69 with headless Chrome. Not checked: real host, other browsers, phones, eye check at all widths, real deploy, Codex.
