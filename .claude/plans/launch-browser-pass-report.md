# Real-browser and polish pass (#137, #163) of 411c2a3 (2026-12-01)

Opus, headless Chrome, real Apache with PHP-FPM and MySQL 8.4, a live and an alpha copy, stand-ins for every outside service. 880 page loads at 320-1920 px, light and dark. Polish script: 0 problems, 9 warnings. Screenshots were kept in the session's temporary folder (may not survive).

## High (block first launch)
- **H1** all 11 barcode tiles on the generator fail with a developer message; `/api/v1/barcode` works (website tab is "phase 2" in #69). `/api/v1/generate` and `/preview` fail the same way for barcode types.
- **H2** 9 unfilled legal placeholders on `/terms` and `/privacy` (owner wording, #38).

## Medium
- **M1** on phones the preview card covers the "Bulk generate" heading (sticky offset applies below 992 px).
- **M2** `/account/` scrolls sideways on phones (session id dots and raw browser text).
- **M3** a long display name breaks the top bar at 1024-1366 px.
- **M4** clicking through design options hits the 30-a-minute preview limit; technical message, no waiting time.
- **M5** technical error text reaches visitors (long text).
- **M6** pages unstyled when the CDN is unreachable (about 3 s with JavaScript; for good without; installer has no fallback).
- **M7** decision and issue numbers on public developer pages and `openapi.json` again; add a polish check.
- **M8** API docs unreadable in dark mode; servers drop-down unlabelled.
- **M9** Gravatar used but not named in the privacy policy.
- **M10** endpoint reference page badly laid out and extremely long.
- **M11** human-check box pushes forms sideways at 320 px (measured with a same-size stand-in).

## Low
1 white bars in the top bar; 2 bright blue instead of brand colour (dark "Sign in to save" hard to read); 3 saved codes show internal type names; 4 wording ("SSO identity", "your 1 dynamic code? ... them", "1 time(s)", setting names, doubled price error); 5 web addresses accept spaces, empty parts in Bitcoin/email codes, spaces in phone codes; 6 without JavaScript the typed address is cleared, dark mode ignored, dead theme buttons; 7 footer link wraps; 8 icon-only tabs and mismatched spoken labels; 9 code boxes not keyboard-scrollable, low-contrast code text; 10 grey browser pop-ups; 11 37 tiles to tab through; 12 bad reset/verify links fail only after typing; 13 empty `/infoAppVer.php`; 14 test-site `/api/docs/` shows raw JSON to signed-out visitors; 15 no confirmation after saving a personal limit (unconfirmed); 16 side menus fill the first phone screen; 17 an `http://` link on attributions.

## Not checked
Safari/WebKit, real phones, screen readers, real providers, offline worker, HTTPS, MariaDB, the real host.
