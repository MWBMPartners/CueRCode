# Whole-feature review of dynamic QR codes (WP4j, #172), 2026-11-30

Opus reviewer on an export of `17244db`: fresh install from `docs/INSTALL.md`, dynamic codes switched on with stand-ins, whole life of a code by web and API. Compared with Go2My.Link branch `work/2026-11-27` at `95bcb7c` (read only). No real outside service, DreamHost, MariaDB or Codex.

## Blockers for switching dynamic codes on
**CueRCode**
1. **High** A code "held for an admin" (create answer lost) can never be resolved: no admin screen action, counts against the member for ever, the daily email nags. Needs an admin "mark not made / confirm" action, or Go2My.Link returning the short address and QR id (`fn_go2mylink.php`, `fn_redirects.php` held-link note).
2. **Medium** Calls to Go2My.Link are not paced; it allows 60 a minute per key, so the daily comparison manages about 57 codes and starves members while it runs (`fn_dynamic_qr_monitor.php`).
3. Decision 0030 (alpha uses alpha.QRmy.Link) cannot be followed: one set of private folders, database and settings for every copy. Confirmed by the lead in `.github/workflows/deploy.yml`: pushing `alpha` uploads the private folders plus `public_html_dev_alpha/`, which holds only two placeholder files.

**Go2My.Link side:** not live; its two CueRCode settings; CueRCode organisation with QRmy.Link as default domain and a key; certificate and Cloudflare for QRmy.Link; look-up must return `short_url` and `qr_code_external_uuid` (its #276); per-key per-minute limit; search by QR id; stable error codes; no-store headers on redirects.

**Owner setup:** a plan with API access (its #328), no link limit (its #327 counts switched-off links), all-time click counts (its #259), a dedicated never-deleted service account, both Go2My.Link settings on, Web Risk key, human-check keys, abuse mailbox, both cron jobs with `CUERCODE_SITE_COPY`.

## Other faults
- **M1** new Go2My.Link refusals not recognised. **M2** scan totals assume all-time counts. **M3** Web Risk help and PROJECT_STATUS say an unanswered check is let through; it waits.
- **L1** email job says held codes are in the daily email before they are. **L2** "switch it back on whenever you like" can be refused. **L3** suspended go-live-first link shows verdict unchecked. **L4** abuse email says the owner was told when they were not. **L5** a create refused for the limit still spends a check. **L6** a link switched off by Go2My.Link shows Working. **L7** same-day lifted suspension missing from the report. **L8** plan text "coming soon" stays. **L9** settings intro says screens still being built. **L10** old design file not retired. **L11** technical refusal wording. **L12** "Unlock editing" returns to /admin/.
- **INSTALL.md:** owner-only list lacks Go2My.Link, Web Risk, abuse mailbox, daily cron; 7c cites upgrade 0018; no Go2My.Link-side steps or held-code steps; alpha guidance wrong; installer does not check `intl`.

## Plan check
Must-list: report page and automatic suspension met; link-safety provider met; live rate-limit test, owner sign-off and Cloudflare not met; terms and daily report partly. Work packages WP4a, b, d, e, f met; c, g, h, i partly. Decisions tested as met except 0030 (not met) and 0027 (depends on Go2My.Link); several later ones covered only by existing tests.

## Check of ef37be1 and 9ff8755
Correct. New tests fail on the old code. One harmless-direction gap remains, already noted.

## Run
Unit 12520/12520 (PHP 8.5.12); link checks 236/236 (MySQL 8.0.36, PHP 8.4.27); headless Chrome on three pages.
