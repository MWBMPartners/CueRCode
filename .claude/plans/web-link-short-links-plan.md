# Plan: every web-link QR code goes through a Go2My.Link short link

Written 2026-12-24 against CueRCode `d7ff82b` and Go2My.Link `work-in-progress` `3676684`. Planning only; nothing in either repository was changed.
**V** = I read it in the code or a decision record. **I** = my reasoning, not proven. Nothing was run. This session cannot reach go2my.link or QRmy.Link, so **I could not see what is live today**; the last recorded check (first-launch plan) found "Coming Soon" and no API.

## 1. The short version
- It can be done, mostly with code we have. Dynamic codes already make, change, take down and recover Go2My.Link links safely (V). They are switched off and need a live Go2My.Link (0027).
- A web-link code becomes a **dynamic code nobody can edit**: same link, same safety checks, but no use of the person's 3 editable places.
- Three things need care: a **printed code must outlive our 30-day deletion**; **today's limits allow about 1,200 new links a day**; and **Go2My.Link keeps scanners' internet addresses with no end date**.
- "Every" cannot be literal. Go2My.Link refuses some addresses, and shortening breaks product codes (section 3).
- 0028 stands: launch with direct codes if Go2My.Link is late, then switch this on. Codes already printed never change.

## 2. What Go2My.Link's API really offers
| Need | Found |
|---|---|
| Make a link with a code we choose | Yes, once two settings are on (`cuercode.integration_enabled`, `cuercode.allow_external_shortcode`); both ship off (V) |
| Find a link again after a lost reply | Yes. The look-up now returns the short address and QR id (its #358), which CueRCode was waiting for (V) |
| Change a link | Yes: address, title and tags. The API cannot switch a link back on (V) |
| Erase a link for good | Yes: `POST /erasures/{code}`, own permission `urls:erase`, 500 a day per organisation, refused while staff block the link (V). **CueRCode has no code for this yet** (V) |
| Many links in one call | 100 a call, but **without QR ids**, so our safe recovery would not work (V) |
| End date on a link | Not through the API (V) |
| Limits | 60 calls a minute per key; 75,000 a day and unlimited links on Enterprise (V) |
| Own harmful-link check | Not built (its #448, open) (V) |
| Refused addresses | Its own short domains, customers' short domains, private networks (V) |
| Scan records | Full internet address, browser and previous page; never blanked by age (its D-065). Its privacy wording says 90 days, so **the two disagree** (V) |

## 3. Which codes get a link
| Address or type | What happens |
|---|---|
| Link; PDF, video, audio, image, app store, social, rating, PayPal and app-opening links that start http(s) | Short link. `http://` is accepted, as ordinary codes accept it today |
| Text code holding only a web address | Short link (phones treat it as one) |
| Product code (GS1 Digital Link) | **Direct.** The address itself carries the product number; a short link hides it from shop scanners (I) |
| WhatsApp, Zoom | Direct: they carry a phone number and message, or a meeting passcode (decision 0131) |
| Contact, Wi-Fi, calendar, email, authenticator set-up, app-only addresses | Direct: not web links |
| QRmy.Link, Go2My.Link, g2my.link, Lnks.page | Direct: already short, and Go2My.Link refuses them. A customer's own short domain is recognised by its `own_domain` refusal |
| Other companies' short links (0049 list) | Direct with a note, as today. Our address never vouches for a hidden page |
| Private network, user name or password in the address, over 2,048 characters | Direct with a note. Never sent to Go2My.Link or Google |
| Address Google lists as harmful | **Refused.** No code at all, never a direct one |
| `/barcode` (Data Matrix, Aztec, PDF417, 1D) | Unchanged: not QR codes |

**Secrets in ordinary addresses** (reset links, signed file links) cannot be spotted reliably. Say so beside the form and in the API guide.
**Loop risk:** Go2My.Link is the first app to use our API (0105) and will ask for codes of its own links. Give its account a Global Admin tick, "addresses are already short", so we never call it back in the middle of its own request.

## 4. How it works
**Making a code** (one shared step for the form, the no-JavaScript form, `/generate` and bulk):
1. Decide by section 3. 2. Check the address with Google. 3. Save a link record with a short code we choose. 4. Draw the picture. 5. Make the link. 6. Save and answer.
Drawing before the link is made means a failed picture leaves no stray link. No database transaction stays open during the outside calls.

**Preview:** never makes a link. It draws one fixed sample short address of the same length, leading to a page saying "this was only a preview". Without this, typing would make dozens of links, or `/preview` would hand out direct codes.
**Web form:** shows the short address, where it leads, and one line: "Scans pass through Go2My.Link, which counts them."
**API:** the answer gains `short_link`: `{used, url, reason}`. `reason` says why a code is direct. No new key permission; editable codes keep theirs (0047).
**Safe retries:** the repeat label must remember the link as well as the code, or a retry after a crash makes a second link. Labels are ignored with `store: false` today (V); for web links they must count.
**Bulk:** plans allow 25 to 2,000 items (V), but 45 calls a minute cannot serve that in one request. Up to 20 web links go one by one. Larger batches need Go2My.Link to accept QR ids in its 100-at-a-time call; until then they are direct, and the ZIP's list says so.

**When a link cannot be made** (Go2My.Link down or not set up, Google check unavailable, allowance used up): make a direct code and say so (decision 0128). After 3 failures in a row, stop trying for 2 minutes, so visitors do not each wait 5 seconds; no such pause exists today (V). If the reply was lost, the minute job later finds the unused link and switches it off.

**Visitors without an account:** same rules, at most 10 links a day per internet address. That number is already saved as a setting and unused (0057, V). They cannot edit a link. This **changes the current rule that dynamic links are never anonymous**, so the Google check, report page and takedowns must work first. The takedown, report and daily-email code assumes every link has an account (V); with none it would say "account 0" and try to email nobody, so it needs changing.

**Existing codes:** untouched. Redrawing an old saved code keeps its direct address.

**Dynamic codes:** the same table (`tblQRRedirects`) with a new "kind": editable or automatic. *Why not a new table:* takedown, reports, re-checks and recovery are the riskiest code and already work on this one. *Cost:* every query on it must state which kind it means, or automatic links would use up the 3 places, fill "My dynamic codes" and flood the daily email. Also, 30-day deletion skips any code linked from this table (V), so automatic links must point the other way. A test must enforce both.
Later option, not in this plan: turn a printed automatic code into an editable one, using one of the 3 places.

## 5. Volume
| Brake (default) | Allows |
|---|---|
| Google checks: 3,000 a day, half for re-checks, a fifth of the rest for the queue | **1,200 new links a day** at once |
| CueRCode's pacing towards Go2My.Link | 45 a minute, 4,250 a day |
| Per person per day | visitor 10, member 25, trusted 100 |

- All are Global Admin settings (V), but 25 or 100 a day is too few for an app such as iHymns. **App accounts need their own number.**
- Re-checks stay at 1,500 a day however many links exist: 100,000 links would take about 67 days each round. Check new, busy and reported links first.
- Google charges above a free monthly amount (0052). Confirm the price before raising the cap.

## 6. Privacy, keeping times and erasure
- **Keeping time:** the picture and code record still go after 30 days (0108). The link and its address must stay, or the printed code dies (decision 0129).
- **Encryption:** ordinary code contents are encrypted (0106), but a dynamic destination is not (0110). Reusing that table as it is would quietly break 0106 for every web link. Encrypt our copy first, including the previous address, check queue, review flags and activity log (decision 0132). Go2My.Link's copy is readable (V).
- **Keep records (0120):** link records are never removed. They are flagged (working, ended, suspended, never used) with made, updated and ended dates. When a link ends, its address is emptied.
- **Deleting one saved code:** ask "Also stop the printed code working?", not ticked by default.
- **Erasing an account:** the 0050 choice covers both kinds: off by default, or 30 days, 90 days, 1 year or for ever. Ended links are also erased on Go2My.Link. At 500 a day, 2,000 links take 4 days; that cap is a setting there.
- **Visitors:** show a one-time "stop code" with the download, stored only as a fingerprint, so they can end their link without an account.
- **Download my data** must list automatic links.
- **Wording to change:** privacy sections 5.2, 5.4 and 7, terms 4.1 and 4.2, the report page, `store: false`, the generator page, API guide and specification. They speak only of dynamic codes today (V). Legal review (#38) and the data protection risk assessment must cover scans.
- **Lasting promise:** every printed code now depends on QRmy.Link. Lock the domain and renew it automatically. Our encrypted list of codes and addresses is the way to rebuild if Go2My.Link is ever lost.

## 7. Stages (one issue each; Opus check, then Codex)
| # | Stage | Size | Done when |
|---|---|---|---|
| 0 | Answers recorded; open dynamic-code faults #209 and #220 closed | S | Decision files exist; both issues closed with tests |
| 1 | Groundwork: upgrade adding kind, encrypted address, end date and reason; every query states its kind | M | With the switch off nothing changes and all tests pass; a test fails on any query that names no kind; automatic links use no editable place; 30-day deletion still works |
| 2 | Go2My.Link connection: stable error names, erase call, pause after failures | M | Stand-in server tests cover `own_domain`, `link_limit_reached`, a lost reply, 429 and 3 failures; erasing needs the matching QR id |
| 3 | The shared step, web form, no-JavaScript form, preview and `/generate`, behind a Global Admin switch (off) | L | Each row of section 3 has a test; 20 simultaneous calls with one label make one link and one code; preview makes none; Go2My.Link down gives a scannable direct code with a reason; harmful gives no code |
| 4 | Visitors, app allowances, stop code, report page and takedown for automatic links | M | An 11th visitor link in a day is direct; a reported visitor code can be suspended, and no message mentions an account it does not have; the stop code works once; a re-check that finds harm suspends the link |
| 5 | Erasure, deletion question, data download, privacy and legal wording, API documents | M | An erased account leaves no address here; Go2My.Link confirms `history_erased`; the site polish script reports 0 problems |
| 6 | Trial on alpha with alpha.QRmy.Link | M | Real iPhone and Android scans, including app-opening links (a short link may open the browser first, I); a real outage test; safety and call counts match the settings |
| 7 | Switch on for live | S | Section 8 all ticked; one live code of each type scanned; switching off returns to direct codes at once and printed links keep working |
| 8 | Bulk links | M | 100 items make 100 recoverable links in one Go2My.Link call |

Stages 1 to 5 need no live Go2My.Link. Launch does not wait for any of this (0028).

## 8. Needed outside this repository
**Go2My.Link:** live install; CueRCode organisation on Enterprise with QRmy.Link verified; the two settings on; a key with `urls:read`, `urls:write`, `qr:link`, `urls:erase` (its #361 has the steps); QR ids in the bulk call; the scan-record mismatch settled.
**Owner:** Google Web Risk key and price; QRmy.Link and alpha.QRmy.Link hosting, certificates and Cloudflare limit; legal review.

## 9. Questions only the owner can answer — ANSWERED (owner, question tool, 2026-12-24)
All six answered; decision files 0128-0133 (docs/decisions/) are the record. Building still waits on the stages in §7.
1. **If a short link cannot be made just now, what should the person get?** **ANSWERED (a):** a direct code, clearly labelled. It always works, though it has no scan count or takedown. — decision 0128.
2. **How long should a link work after the 30-day deletion?** **ANSWERED (a):** until someone ends it or it is taken down; printed codes do not die, the address is kept, and the privacy page says so. — decision 0129.
3. **An app sends `store: false` ("keep nothing") for a web link. What then?** **ANSWERED (a):** make the link anyway, keep no picture, and say plainly that the address is kept. — decision 0130.
4. **Should product (GS1), WhatsApp and Zoom codes stay direct?** **ANSWERED, and generalised, in the owner's own words:** "QR codes/barcodes as a whole are not just used for web links/web address. All three. Anything that's not a regular, standard web address, should not be shortened by Go2My.link." So yes to all three, and to every other non-web-address content, not only this named list. — decision 0131.
5. **Must our copy of the address be encrypted before this goes live?** **ANSWERED (a):** yes, for both kinds of link; Go2My.Link holds its own readable copy because it must forward people. This is 0110's "decided again before dynamic codes go live" - the answer is "encrypt". — decision 0132.
6. **Go2My.Link keeps scanners' full internet addresses with no end date (D-065). Keep that for QR scans?** **ANSWERED (b), not the recommended option:** keep everything, and correct the wording instead (a legal review point, #38). — decision 0133.

## 10. Choices I made that can be overruled
Same table with a "kind"; harmful addresses refused outright; the preview uses a sample link; text codes holding only an address get a link; other companies' short links stay direct; bulk over 20 waits for Go2My.Link; the pause is 3 failures and 2 minutes (settings).
