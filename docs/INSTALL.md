# CueRCode: fresh install runbook

Written 2026-11-25 (queue task B8, #113). One ordered list, from an empty DreamHost account to "I can sign up, get the verification email and make a QR code".

**How much of this has been tested?** Every step was checked against the code, the README, `DEV_NOTES.md` and the admin screens as they exist in this repository. **None of it has been run on a live DreamHost server yet** (the dry run is queue task B9, #13). Anything that depends on DreamHost's own panel, server paths or Microsoft's website is marked **verify on your panel / verify live**. Where this guide and the real panel differ, trust the panel and then fix this guide.

**Plain-English key** (terms used below):

- **SFTP**: a secure way to copy files to a server. GitHub does this for you on every push.
- **Cron job**: a job the server runs by itself on a timer (here, every minute).
- **Migration / database upgrade**: a small numbered change to the database (a new table or column). They are applied in number order and are safe to run again.
- **Global Admin**: the one kind of account that can open `/admin/`.
- **Command line / SSH**: typing commands on the server itself, through DreamHost's shell login.
- **Cloudflare**: a company that sits in front of some websites. If you use it, visitors reach Cloudflare first and it passes them on to your server.
- **HSTS**: a header that tells browsers "only ever use HTTPS for this site, for a long time". Browsers remember it, so it is hard to undo.

> **Owner-only steps.** An assistant cannot do these for you. Each is also written in the step where it belongs.
>
> 1. Choose and pay for the DreamHost plan; create the domain, database and SSH user (steps 0 to 2).
> 2. Make the service folder with its marker file and shared `_uploads` folder, create the GitHub Environment `sftp-deploy` holding the secrets `SFTP_HOST`, `SFTP_PORT`, `SFTP_USER`, `SFTP_KEY` (or `SFTP_PASSWORD`), `SFTP_SERVICE_PATH` and `SFTP_KNOWN_HOSTS`, and later the repository variable `CUERCODE_DEPLOY_ENABLED` (the checklist in step 1). **Never create the old variable `SFTP_ENABLED`** (#210).
> 3. Put `auth_creds.php` in each copy on the server, with your own database password and encryption key (step 2), and run the installer once from alpha (step 3).
> 4. Set the website address, then create the Microsoft 365 app registration and shared mailbox, and type the details into `/admin/settings/` (step 6).
> 5. Add the DreamHost cron job (step 7).
> 6. Decide when to switch on the HTTPS redirect (step 8).
> 7. Anything in step 10 (bot-protection keys, key rotation).
> 8. **Only when dynamic QR codes are to be used** (section 7c has the order):
>    - the **Go2My.Link side**: the checklist in section 7d (a plan with API access, the CueRCode organisation and QRmy.Link, the key, its two CueRCode settings);
>    - the **Google Web Risk key** (a Google Cloud project with billing; section 7c);
>    - the **abuse mailbox** `abuse@cuercode.net` and the `abuse@qrmy.link` forward (decision 0034; section 7b);
>    - the **daily dynamic-code cron job**, besides the every-minute one, both on the live copy only (they may start `CUERCODE_SITE_COPY=live`; section 7b);
>    - deciding each **held code** on `/admin/held-codes/` (section 7e);
>    - editing the Pro plan's "coming soon" wording on `/admin/plans/` once codes are on (section 7c, step 7).

---

## 0. What you need before you start

| You need | Detail |
| --- | --- |
| A DreamHost plan with SSH and cron | Shared hosting is what this is built for. You need SSH (shell) access for steps 4 and 5. **Verify on your panel** that your user has "Shell" access (Websites, then Manage Websites, then the user). |
| PHP **8.4, 8.5 or 8.6** with 8 extensions | `mysqli` (database), `mbstring` (text in any language), `gd` (images), `json`, `openssl` (encryption), `zip` (bulk downloads), `bcmath` (PDF417 barcodes), `curl` (email and sign-in providers). The installer checks all eight and says which is missing. Recommended: `intl` (reads website names in other alphabets, such as bücher.de, in dynamic-code destinations; without it such a destination is refused and everything else works) - the installer shows it as a warning, never a failure (#209). `imagick` is optional. Decision 0002. |
| MySQL **8.0.13 or newer**, or MariaDB **10.6 or newer** | Decision 0012. The installer refuses anything older before it creates anything. MariaDB 10.6 has had the test suite run against it, but a full fresh install on it has not (B9). |
| Apache with `mod_rewrite` | DreamHost has it. |
| A domain pointed at DreamHost | Primary is CueRCode.net. The test sites are alpha.cuercode.net, beta.cuercode.net and rc.cuercode.net (decisions 0079 and 0081). |
| A Microsoft 365 shared mailbox and an app registration | Sign-up emails go through Microsoft 365 (not PHP's `mail()`). See step 6 for exactly what to create. You can install and look around without it, but nobody can verify an email address until it works. |
| A GitHub repository with Actions switched on | The deploy runs there. |
| A computer with `ssh-keyscan` (Mac and Linux have it) | To produce the `SFTP_KNOWN_HOSTS` value (step 1). |

---

## 1. Put the files on the server

### 1a. Automatic upload (the normal way)

**Nothing is cloned on the server.** GitHub Actions (`.github/workflows/deploy.yml`) runs the PHP checks (8.4, 8.5 and 8.6), the test suite and the real-database tests, and only when they pass does it upload the branch into **its own full copy of the site** (`tools/deploy/sftp-deploy.sh`, #210). Nothing at all happens unless the repository variable `CUERCODE_DEPLOY_ENABLED` is `true`. (As of today it has never run a real upload: the switch has always been off.)

**The layout on the server** (decisions 0071, 0072 and 0079 to 0082). One folder is used only by CueRCode: the **service folder**, for example `/home/YOUR-USER/cuercode`. Inside it:

| In the service folder | What it is | Who makes it |
| --- | --- | --- |
| `.cuercode-service-folder` | A one-line text file holding exactly `cuercode-service-folder`. The upload refuses any folder without it, so a wrong path never receives files. | You, once |
| `_uploads/` | The **one picture folder every copy shares** (decision 0080). Writable by your user. The upload checks that it is there and never changes it. | You, once |
| `live/`, `alpha/`, `beta/`, `rc/` | One complete copy of the program each, holding a `.cuercode-copy` file that names it. All four use the **same database** (decision 0072). | The upload |

| Branch | Copy it goes to | When | Point this address's web directory at |
| --- | --- | --- | --- |
| `main` | `live/` | every push | `<service folder>/live/CueRCode.net/public_html` (cuercode.net) |
| `alpha` | `alpha/` | every push | `<service folder>/alpha/CueRCode.net/public_html` (alpha.cuercode.net, decision 0079) |
| `beta` | `beta/` | every push | `<service folder>/beta/CueRCode.net/public_html` (beta.cuercode.net) |
| `release-candidate` | `rc/` | **only when you start it by hand** (decision 0081) | `<service folder>/rc/CueRCode.net/public_html` (rc.cuercode.net) |

Any other branch is refused; nothing ever falls back to the live copy. The old folders `public_html_dev_alpha/` and `public_html_dev_beta/` are no longer uploaded.

**What the upload does, and never does:**

- It **never uploads or removes** a copy's `auth_creds.php`, the installer lock (`_auth_keys/.installed.lock`), password files, the `_uploads`, `_backups` and `_logs` folders' contents, error logs, the marker files, `.well-known` (certificate checks) or a `.user.ini` you put on the server.
- It **removes old files only** inside `_functions`, `_includes`, `_libraries` and `public_html` of the copy it is uploading, and stops without touching anything if one of those folders is empty in the repository, if any file git knows about is missing from the checkout, if the checkout holds a symlink, or if the copy folder on the server is a symlink, holds one, or is marked for another copy. Search engines' site check files and anything named `keep-on-server…` in `public_html` are never removed.
- **The test copies (alpha, beta, rc) are uploaded locked to everyone**: every visitor gets "403 Forbidden", and search engines are told not to list them. They share the live database, so only named testers may ever use them (decisions 0073 and 0077); testers will be let in by a tick on their account in a later part of #210, and until then the test sites stay shut. Do not edit the lock: every upload writes it again.
- **The installer goes only to alpha**, and only until alpha's `_auth_keys/.installed.lock` exists (decision 0082). Every other upload removes the `install/` folder (section 3).
- **A run you start by hand is a dry run** unless you untick "Dry run": it lists what it would upload and remove, and changes nothing.
- Each copy knows which copy it is from its folder name (`_functions/fn_site_copy.php`). Only the live copy runs the cron jobs. A test copy keeps its own settings (decision 0083, upgrade `0040`): its web address, short-link address, keys for outside services, PayPal mode (always practice money) and the email and dynamic-code switches must be set on the test copy itself and are never taken from live (until set, what they control is off there); the daily link-check limits and the keeping periods are shared and can only be changed on live; everything else follows live until it is changed on the test copy, which can go back with **Use live value**. Plans, prices and people's limits cannot be changed on a test copy yet (#210). Until upgrade `0040` is applied, a test copy shows live's settings (never live's addresses, keys or switches), saves nothing and shows a red banner on its admin pages.

**Owner checklist, in this order** (none of this can be done by an assistant):

- [ ] 1. Over SSH, make the service folder and its two parts (use your own folder name if you like, and then use it everywhere below):

   ```bash
   mkdir -p ~/cuercode/_uploads
   printf 'cuercode-service-folder\n' > ~/cuercode/.cuercode-service-folder
   chmod 755 ~/cuercode ~/cuercode/_uploads
   ```

- [ ] 2. **The deploy key** (a key pair made only for the upload). On a computer you trust run `ssh-keygen -t ed25519 -N "" -C cuercode-deploy -f cuercode-deploy`. It makes two files. Add the one line in `cuercode-deploy.pub` to `~/.ssh/authorized_keys` of your DreamHost user (make the folder with `mkdir -p ~/.ssh && chmod 700 ~/.ssh` and the file with `chmod 600` if they are new). The other file, `cuercode-deploy`, is the private key for `SFTP_KEY` in step 4; delete it from your computer once it is saved in GitHub.
- [ ] 3. **The server's identity** (so the upload never talks to an impostor). Run `ssh-keyscan -p 22 your-sftp-host > hostkeys.txt` (your real host and port) and then `ssh-keygen -lf hostkeys.txt`. It prints fingerprints starting `SHA256:`. Compare at least one with a fingerprint you got another way: the one your own computer showed and you accepted the first time you logged in over SSH (`ssh-keygen -lF your-sftp-host` shows it from your computer's list), or one DreamHost support gives you. If none matches, stop and ask DreamHost. The lines in `hostkeys.txt` are the value for `SFTP_KNOWN_HOSTS`. (For a port other than 22 the lines start `[host]:port`; keep them exactly as printed.)
- [ ] 4. In GitHub: **Settings, Environments, New environment**, name it **`sftp-deploy`**. Under "Deployment branches and tags" choose the selected-branches option and add `main`, `alpha`, `beta` and `release-candidate`. Add these as **environment secrets**:

   | Name | What to put |
   | --- | --- |
   | `SFTP_HOST` | The SFTP server name DreamHost gives you. |
   | `SFTP_PORT` | Optional. Leave it out for `22`. |
   | `SFTP_USER` | The SFTP (shell) user name. |
   | `SFTP_SERVICE_PATH` | The **full path of the service folder**, for example `/home/your-user/cuercode`. Refused if it does not start with `/`, is a whole home folder (`/home/your-user`), or contains `..`. |
   | `SFTP_KNOWN_HOSTS` | The lines from step 3. Without a matching line the upload refuses to connect. |
   | `SFTP_KEY` | The private key from step 2 (preferred). |
   | `SFTP_PASSWORD` | Only used when `SFTP_KEY` is empty. |

- [ ] 5. Make sure **none of those names exists as a repository or organisation secret** (Settings, Secrets and variables, Actions): delete any you find, and delete the old `SFTP_REMOTE_BASE`, which nothing uses now. Older copies of the upload on other branches can read repository and organisation secrets, but never environment secrets.
- [ ] 6. **Never create the variable `SFTP_ENABLED`, and delete it if it exists.** The older copies of the upload still on `main`, `beta`, `alpha` and `release-candidate` read it, and they would put alpha's code into the folders the live site runs from.
- [ ] 7. In the DreamHost panel, point each address's **web directory** at its copy's `public_html` (the table above; verify on your panel: Websites, then Manage Websites). Do **not** make symlinks inside the service folder or a copy folder: the upload refuses to write into a copy folder that is a symlink or holds one, because it could then write into another copy. If a search engine or other service asks you to put a check file in the web folder, keep its usual name (`google….html`, `BingSiteAuth.xml`, `yandex_….html`, `pinterest-….html`) or start the name with `keep-on-server`: the upload never removes those.
- [ ] 8. **Only when #210 says the test copies are ready** (its remaining parts are built and reviewed), create the **repository variable** `CUERCODE_DEPLOY_ENABLED` with the value `true` (Settings, Secrets and variables, Actions, Variables; it must be a repository variable, because a job's "if" is read before the environment is). Nothing in the workflow runs while it is missing, not even a dry run. Delete the variable to switch uploads off again.
- [ ] 9. **A dry run first.** Start the workflow by hand (Actions, "Deploy via SFTP", Run workflow) on `alpha` with **"Dry run" ticked**, and read the list it prints: it proves the host key, login, service folder and `_uploads` are right and shows what would be uploaded, changing nothing. **A run started by hand uses the copy of the workflow on the branch you pick.** Only a branch that already holds this new upload (its run shows a job called "Upload this branch's copy") does a real dry run; on a branch still holding the old file nothing useful happens. So dry-run `main` and `beta` only once the new upload has reached them.
- [ ] 10. **The first time, in this order:** (a) a real upload of alpha (push to `alpha`, or a run by hand with "Dry run" unticked); (b) alpha's `auth_creds.php` (section 2); (c) the installer, once, on an **empty** database (section 3); (d) **the lock check:** open `https://alpha.cuercode.net/` in a private browser window. It must show **"403 Forbidden"**. If it shows the site, your host is not obeying the lock: delete `CUERCODE_DEPLOY_ENABLED` at once and say so in #210 (the test copy shares the live database). Then (e) the live copy: push to `main` when it holds this upload, add its `auth_creds.php`, then beta and rc the same way, checking each test address shows "403 Forbidden".
- [ ] 11. From then on every push to `main`, `alpha` or `beta` uploads for real (rc only when you start it by hand). Changed files replace the old ones in one step, and files the server already has are not sent again.

### 1b. First-time manual upload (if you are not using GitHub yet)

Prefer section 1a. If you must upload by hand: make the service folder as in step 1 above, then copy the **contents** of the repository's `web/` folder into `~/cuercode/live/` with any SFTP program (so that `~/cuercode/live/CueRCode.net/public_html/` exists), and create `~/cuercode/live/.cuercode-copy` holding the one word `live`. Leave out `README.md`, `CHANGELOG.md`, `DEV_NOTES.md` and the `public_html_dev_*`, `public_html_landing` and `public_html_redir` folders. Make sure `_uploads` and `_backups` exist inside `CueRCode.net/` and are writable by the web user. The QR, PDF and barcode libraries are already in `_libraries/` (decision 0011), so there is nothing else to download.

---

## 2. Create the database and the credentials file

1. In the DreamHost panel create **one** MySQL database, a user and a password (verify on your panel: Websites, then MySQL Databases). Every copy (live, alpha, beta, rc) uses this same database (decision 0072). Note the **database host name** you choose. It is not always `localhost`.
2. On the server, in **each** copy's `CueRCode.net/_auth_keys/` folder (for example `~/cuercode/live/CueRCode.net/_auth_keys/`, then the same in `alpha`, `beta` and `rc` once they exist):

   ```bash
   cp auth_creds.example.php.dist auth_creds.php
   chmod 640 auth_creds.php
   ```

   (`auth_creds.example.php.dist` is the template that comes with the deploy. `auth_creds.php` is never in git and a deploy never uploads, overwrites or removes it.)
3. Edit `auth_creds.php` and replace every `REPLACE_ME`: `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, and `ENCRYPTION_KEY`. Make the key with `openssl rand -hex 32` (64 hex characters) **once**, and use the **same key in every copy** (they read the same encrypted settings). **Keep a safe copy of the key** somewhere other than this server: if it is lost, saved secrets (such as the email app secret) cannot be read back and must be typed in again. Optionally add `define('CUERCODE_SITE_COPY', 'live');` (with that copy's name) as a check: a credentials file naming the wrong copy then stops saving and timed jobs on that copy.

---

## 3. Run the installer once, from alpha

The shared database is set up **once, from the alpha copy** (decision 0082): the installer is uploaded only to alpha, and only until alpha's lock file exists. The live, beta and rc copies never get it. The whole alpha site is locked to visitors, and `public_html/install/` has its own `.htaccess` that **denies all web access** as well. To run the installer from your own computer only:

1. Find your computer's internet address (search the web for "what is my IP"). On the server, replace the contents of `~/cuercode/alpha/CueRCode.net/public_html/install/.htaccess` with this one line (your address in place of the example): `Require ip 203.0.113.7`. A folder's own `Require` line replaces the lock above it, for that folder only.
2. Open `https://alpha.cuercode.net/install/`. The database must be **completely empty** (decision 0082). Check this yourself in the DreamHost panel (phpMyAdmin): the installer does not yet refuse a database that already holds tables; that check is part of #210 P7. Every prerequisite line must be green: PHP version, the eight extensions, the credentials file, `_uploads` and `_backups` writable, and the lock file location. A "!" line (the recommended `intl` extension) is a warning only: ask DreamHost to switch it on if you will use dynamic codes, but it does not stop the install. Press **Install Database**. It checks the database version, creates the tables, loads the starting data, **applies the numbered database upgrades** (so step 4 is already done on a brand-new install), and writes a lock file at alpha's `_auth_keys/.installed.lock`.
3. **Close it again straight away:** put `Require all denied` back as the only line of `install/.htaccess`.
4. The next upload to alpha (a push, or a run you start by hand with "Dry run" unticked) sees the lock and **removes the whole `install/` folder**. Keep `_auth_keys/.installed.lock`: it is what keeps the installer away.

---

## 4. Apply database upgrades (and why straight after every deploy)

On a **brand-new install the installer has just done this**. Confirm with:

```bash
php ~/cuercode/live/CueRCode.net/_includes/cli/migrate.php --status
```

(Use your command-line PHP: see step 7 for finding it. Exit code 0 means up to date; 3 means upgrades are waiting.)

On an **existing site that has just received new code**, apply upgrades **immediately after the deploy**, either with `php .../migrate.php --apply` or as a Global Admin at `/admin/upgrades/` (it asks for your password and a tick for "I have a recent backup").

The upgrades so far are `0001` (price snapshot columns), `0002` (admin change log and settings), `0003` (sessions), `0004_plans_prices_currencies` (plans and prices: until it is applied the pricing page shows the old prices without the Enterprise card, and the plan screens and preview ask for the upgrade) and `0005_human_check_settings` (the human check: the provider setting becomes "Automatic" unless an admin already chose one, plus the "how long to wait" setting, an "if every provider cannot be reached" row that is no longer read (decision 0037 is the only rule), and the form-limit and no-JavaScript limit settings, and four small tables: used tokens, provider test results, the no-JavaScript route's counts and its email sign-in links) and `0006_three_decimal_money_columns` (every money column holds three decimal places and up to 12 whole-number digits, so prices in currencies such as the Kuwaiti dinar can be set; no stored amount changes, and until it is applied the price screens and settings ask for the upgrade) and `0007_dynamic_qr_go2mylink` (dynamic QR codes on Go2My.Link, #164: a short code, sync state and suspension details on each dynamic code, a table of abuse reports - the reporter's email stored encrypted and their internet address only as a hash - a table for one person's own raised limit set by a Global Admin (decisions 0031 and 0045), a corrected description for the short-link address, and the starting settings for Go2My.Link, the link-safety check and abuse handling; dynamic QR stays switched off), `0008_link_safety_and_takedown` (what the link-safety check said about each code, whether a takedown has reached Go2My.Link, the record of harmful destinations, and the abuse-report counting columns), `0009_abuse_counting_and_monitoring` (report counting after a lifted suspension, takedown and comparison order, and the list of refused short-link services, decision 0049), `0010_dynamic_code_scan_totals` (each code keeps its total scans for the member page, decision 0033) `0011_account_deletion_dynamic_codes` (each code keeps its owner's account deletion and choice, decision 0050: **until it is applied, a member who has dynamic codes cannot delete their account**) `0012_more_refused_short_link_services` (three more refused short-link services added to the saved list - Bitly's j.mp, Facebook's link redirect and Google's redirect page in every country - only where the list does not already hold them; nothing else in the list changes, #186) `0013_link_check_cap_queue_and_trust` (decisions 0052 and 0053, #185: three new tables - the link-safety checks used each day, the queue of destinations waiting for their check, and trusted members; nobody is trusted until a Global Admin says so) `0014_erasure_switch_off_retry_order` (#190: each code of a deleted account remembers when switching it off was last tried, so a code the link service keeps refusing no longer holds up the others) `0015_dynamic_code_style` (decision 0054, #167: each dynamic code keeps the colours, logo and frame chosen when it was made, so every picture of it looks the same; until it is applied, later pictures are plain), `0016_link_check_member_allowance` (#193: two small tables for each member's daily allowance of link-safety checks and each code's daily address changes, so one account cannot use up everybody's checks; until it is applied neither limit is counted, but the room kept for the waiting queue already works), `0017_dynamic_code_undo_and_cooling_off` (decision 0059: each code's change history - the address it left kept only as a one-way fingerprint - and its cooling-off, so changing a code back and forth is limited; until it is applied no undo is recognised and no cooling-off starts) `0018_link_review_flags` (decision 0056: members flagged for a manual review when an earlier, already replaced link of theirs is found harmful; until it is applied the member and the administrators are still emailed, but no flag shows on the screens) `0019_forget_uploaded_logo_pictures` (#195: the records of pictures made before it lose any copy of an uploaded logo's picture, which becomes the word "upload"; new records never keep one, and until it is applied older records still hold them) and `0020_link_safety_hits_canonical_fingerprint` (#196: the record of harmful answers from the link-safety check also keeps a fingerprint of each address in one canonical form, so the same page spelt differently - "/page/", ":443", "#part" - is recognised as harmful too; until it is applied a harmful answer is found again only under the exact spelling checked), `0021_trusted_extra_live_first_links` (decision 0067, #203: counts each day the extra links a trusted member puts live before their check once their own daily checks are used up - at most 20 a day by default; until it is applied such a member's links wait like anyone's), `0022_link_safety_hits_page_fingerprint` (#203: the record of harmful answers also keeps a fingerprint in a looser "same harmful page" form, so "//login" for "/login", the long spelling of an IPv6 address and %XX codes in the path are recognised as the same harmful page; answers recorded before it are given that fingerprint by the site the first time they are needed; until it is applied they are found by the canonical form of upgrade 0020), `0023_held_dynamic_codes_checks` (#209: each dynamic code held for an admin remembers when it was last looked up from the new `/admin/held-codes/` screen and what that found; until it is applied that screen asks for the upgrade), `0024_go2mylink_pacing_and_comparison` (#209: a short-lived count of the calls made to Go2My.Link, so every process together stays under "Most calls to Go2My.Link a minute", and each dynamic code keeps what its last comparison with Go2My.Link found, so the comparison can run a few codes each minute; until it is applied calls are not paced and nothing is compared), `0025_scan_total_window` (#209 M2: a code's kept scan total also keeps the first day it counts from, when Go2My.Link counts only a window of days; the member page and the daily email then say "since" that day; until it is applied such a total is not kept), `0026_scan_total_refreshes_per_member` (#212 H1: how many scan totals each member asked Go2My.Link for in each hour, so one member cannot use up the calls every member shares; until it is applied that hourly number is not counted, and the 25 codes a press still apply), `0027_go2mylink_calls_by_hour` (#212 M1: the calls to Go2My.Link counted by the hour, so CueRCode stays under "Most calls to Go2My.Link a day" and keeps part of the day for takedowns; until it is applied only the minute is counted), and `0040_site_copy_values` (#210: each test copy keeps its own settings, and a test copy's Go2My.Link key is paced on its own; it only adds a table and a column, so a test copy may apply it, decision 0074; until it is applied the live site is unchanged and a test copy saves no settings).

**Why straight away, with `0003_sessions_valid_from` as the example:** that upgrade adds two empty columns that let a password reset cancel sign-ins that were part-way through. Until it is applied the new code still lets people sign in normally (so the admin can still reach `/admin/upgrades/`), but that protection is **switched off**. So there is a window where the site is less safe than it looks. The same principle applies to every later upgrade: deploy, then upgrade, without leaving it for later. Admin pages that save changes also refuse to save while any upgrade is waiting.

---

## 5. Register, then make the first Global Admin

No web page can make the first admin (a "first visitor becomes admin" page would let a stranger claim a fresh site before you). It is done on the server.

**Why the command line is the way in (read this once).** On a fresh install email is off, so no verification email reaches you. The verification link exists only inside the waiting email's row in the email queue table (`tblEmailQueue`), and the queue wipes a link as soon as the email is sent or skipped (#122), so it cannot be fetched from there later. **If you cannot read `tblEmailQueue` (no phpMyAdmin), the owner reaches the first admin only through the command line** (SSH, step 5.2). With phpMyAdmin but no SSH, see the last-resort route at the end of this step.

1. Open `https://your-domain/register/` and sign up with **your own** email address and a password. The account stays **pending**. Signing up also **queues** a "please verify your email" email for that address. Nothing sends it yet because email is off.
2. Over SSH, run (replace the address with yours):

   ```bash
   php ~/cuercode/live/CueRCode.net/_includes/cli/admin_access.php grant you@example.com --activate
   ```

   Use the command-line `php`, not `./admin_access.php` (the deploy does not keep execute permissions).
3. It shows the account's email, display name and **when it was registered**. Check that is you and that time. **If you did not register this account at that time, stop.** A stranger may have signed up with your address first (decision 0010).
4. Type your email address again to confirm.
5. It asks for a **new password**, twice. Your typing is hidden. This needs a real terminal (an SSH session you are typing in); from a script it refuses. The new password replaces the one the account was registered with, and every earlier way into the account is removed: signed-in sessions, API keys, unused password-reset links, linked Microsoft or Google sign-ins, and passkeys.
6. **The waiting emails for that account are cancelled for you.** In the same step, `grant --activate` marks any verification or password-reset email still waiting in the queue for that address as skipped (it would only arrive later, when you turn email on, pointing at an account that is already verified). The command prints how many it cancelled (for example "Waiting emails cancelled: 1 verification, 0 password-reset."). An email that was already being sent at that moment, or already sent, is not affected: if one such email does arrive, ignore it.
7. Check with `php .../admin_access.php list` (addresses are partly hidden).

**Last resort only, if you have no SSH at all (phpMyAdmin):** `DEV_NOTES.md`, "Admin area and the first Global Admin", has the exact SQL. Read its warnings first. This route **cannot set a safe password**: it keeps whatever password the account was registered with, so if a stranger registered your address first, their password becomes an admin password, and earlier sign-ins are not ended. If you use it, check `createdAt` and the display name first, remove anything a stranger could have added (API keys, linked sign-ins, sessions, reset links), and set a fresh password at `/account/` straight after. If your own password does not sign you in, someone else registered first: remove the role at once and use the command line. This route does **not** cancel the waiting verification email (only the command line does): when you turn email on it will be sent, pointing at an already-verified account. Ignore it.

---

## 6. Sign in, look around, and turn email on

1. Sign in at `/login/` with the **new** password, then open `/admin/` (or "Admin" in your account menu). Anyone who is not a Global Admin sees an ordinary "page not found".
2. **Confirm password.** Every change needs your password again if you have not typed it within 15 minutes, and at most every 60. The settings page has an **Unlock editing** button for this.
3. **Visitor address check** (admin overview). It shows the address your own request arrived from, which header was used, and whether the connection is inside a Cloudflare range. Compare "address the site will use" with what a "what is my IP" website shows for you. **If the site is behind Cloudflare**, also compare the built-in Cloudflare list with the current one at <https://www.cloudflare.com/ips/> and read any warning shown (decision 0014). The command-line version, `php .../visitor_address.php`, only shows the settings and can test a pretend request. It cannot see a real visitor.
4. **Set the website address (before you turn email on).** In `/admin/settings/`, the first box, **Website address**, ("Website address used in emailed links"), holds the address of the site. Every link in an email (verify your email, reset your password) and the Microsoft and Google callback addresses shown on the settings page are built from it. It starts as `https://cuercode.net`. **On the live site it is the live address. Each test site keeps its own** (decision 0083, upgrade `0040`): set alpha's on alpha's own settings page, and live's value is not changed. A test site never uses live's address; until its own is set, the settings page lists it as not set. On a fresh install on another domain, type that domain, for example `https://www.example.com`, press **Save website address**, and check that the callback addresses shown in the sign-in section now start with your address. Rules: it must start with `https://`; only the website name (no page path, no `?` or `#` part, no port, no user name); no IP number, `localhost` or internal-only names (`.local`, `.internal` and similar); a trailing `/` is removed for you. **If Microsoft or Google sign-in is switched on, register the new callback addresses with them first, or sign-in will stop working; sign-ins in progress during the change also fail.** The address is also used for the page's main-address and share-preview tags and the example addresses on the developer pages. The change is recorded in the admin audit log like any other setting.
5. **Create the Microsoft 365 side** (owner-only, in Microsoft's admin pages; menu names may change, so verify live):
   1. A **shared mailbox** the site will send as, for example `notifications@yourdomain`.
   2. An **app registration** (Microsoft Entra ID, then App registrations, then New registration).
   3. On it, add the **`Mail.Send` application permission** (application, not delegated) and have a Global Admin of the Microsoft tenant **grant admin consent**.
   4. Under Certificates and secrets, create a **client secret** and copy its **Value** (not the Secret ID) at once; Microsoft shows it only once.
   5. Copy the **Directory (tenant) ID** and **Application (client) ID** from the app's Overview page.
   6. Set up DKIM and DMARC for the sending domain so that receivers do not mark the mail as spam.
6. Open `/admin/settings/`, press **Unlock editing** and type your password. In the **Email (Microsoft 365)** section fill in the tenant ID, the app (client) ID, the app secret, the sending mailbox and the sender name, then press **Save email settings**. A secret box is always shown empty; leaving it empty keeps what is saved; the saved value is never shown again.
7. Press **Check Microsoft connection**. It must say **Connected**. If not, re-check the three Microsoft details (the page never shows Microsoft's own error text).
8. Turn on **Send emails**, tick the confirming box and save. Emails already waiting are now allowed to go, but **nothing is actually sent until the email queue job in step 7 is running** (or, without a job, the "send queued emails when someone visits a page" option in step 7.5 is on).
9. Press **Send me a test email**. It goes to your own address only, needs email switched on, and is limited to 5 in 10 minutes. **It will not arrive until the cron job in step 7 exists**, because the site only queues emails and a separate job sends them.
10. **Human check (bot protection, #163).** A short "are you a person" box on the sign-up, sign-in, forgot-password and new-verification-link forms (and the same JSON routes). It stays **off** until a provider's keys are entered.
    1. Choose a provider and create a site in its own dashboard (owner-only; menu names may change, so verify live): Cloudflare Turnstile, Google reCAPTCHA **version 2** ("I'm not a robot" tick box) or hCaptcha. Add every address people use for the site (for example `cuercode.net`, `www.cuercode.net`, and the alpha and beta addresses if testers use them). Copy the **site key** and the **secret key**. Entering keys for a **second provider** as well is recommended (decision 0037): it is used automatically while the first cannot be reached.
    2. In `/admin/settings/`, section **Human check (bot protection)**, paste both keys for that provider and press **Save human check settings**. Keep **Which provider to use** on **Automatic**: every provider with both keys is used, in the order Turnstile, reCAPTCHA, hCaptcha (the next takes over while one is down). Choosing one provider instead tries it first; the others with keys still follow. The "Right now" lines say which are in use and the last test result of each, and what happens if every provider cannot be reached (decision 0037, the only rule: only sign-in is let through, and it is recorded in the activity log). The same section holds the limits: form sends per visitor address before the provider is asked (30 an hour), and the no-JavaScript email route (5 an hour per visitor address, 3 a day per email address, 30 an hour for the whole site).
    3. Open `/register/` in a private window: the box must appear above the button. Sign out and sign in again to prove it works for you **before** relying on it. The privacy page (sections 4.4, 5.1 and 6) now names the providers. With JavaScript switched off in the browser, the forms show a "without JavaScript" button that works by email (decision 0038); try "Sign in by email confirmation instead" once: the page says "If the email address and password are right, we have emailed you a link" (it says that for a wrong password too, so a script cannot test passwords), you get an email, its page shows when, from what browser and from what address the sign-in was asked for and has a button, and opening the link on another device only approves the sign-in on the first browser, where you then press **Continue** within 3 minutes.
    4. **If it ever locks everyone out** (including you): on the server run `php ~/cuercode/live/CueRCode.net/_includes/cli/human_check.php off` (use your command-line PHP, see step 7). It switches the check off and records it in the admin change log. Fix the keys, then run `... human_check.php on` (or choose the provider on the settings page). `... human_check.php` alone shows what it is doing. Changing `ENCRYPTION_KEY` in `auth_creds.php` makes saved keys unreadable: the forms are then refused (not left unprotected) until the keys are entered again.
    5. The providers' published **test keys** pass or fail by design and are not real checks (Turnstile has test secrets that always pass, always fail, or always say "already used", and its test secrets accept only its dummy token `XXXX.DUMMY.TOKEN.XXXX`); the settings page warns if one is saved. Never use them on the live site.
    6. **Alpha and beta copies:** a token is accepted only if it was made on one of the site's own names - the host of that copy's website address setting, or cuercode.net, cuercode.me or qrmy.link (with or without `www.`). If testers use another name, set that copy's website address to it.

---

## 7. The email queue cron job (DreamHost)

Sign-up and password-reset emails are only **queued** by the site. Without this job nobody gets them.

The same job also does the privacy clean-up that the privacy page promises: it deletes old email records and error-log entries, removes visitors' internet addresses and browser names from activity entries after 90 days, and (once dynamic QR is in use) removes the reporter's email, description and address fingerprint from abuse reports 12 months after they are dealt with (decision 0046). **Without the job none of that happens**, and the periods on the privacy page are not kept (fourth-round review, Info 4). The page-visit fallback in point 5 only does the clean-up while sending is switched on.

1. **Find your command-line PHP path.** Over SSH try `which php` and `ls /usr/local/php*/bin/php` (DreamHost keeps one folder per PHP version). The code comments suggest `/usr/local/php84/bin/php`. **Verify live.** Check it is 8.4 or newer with `<path> -v`. The command-line PHP can differ from the PHP the website uses.
2. **Test by hand first** (nothing is sent):

   ```bash
   /usr/local/php84/bin/php ~/cuercode/live/CueRCode.net/_includes/cron/process_email_queue.php --check
   ```

3. **Know what the exit code tells you.** Exit code 0 means "the run finished normally". It does **not** mean every email was delivered: if sending an email fails this time but it has attempts left, the runner tries again on a later run and still ends with 0 (without `--quiet` its summary line says "will retry N"; with `--quiet`, as in the cron command below, it prints nothing for that). Exit code 4 means sending is blocked (settings or Microsoft) and 5 means it gave up on at least one email after all its attempts. The runner's printed output never has email addresses in it, but the site's activity log in the database does keep the full recipient address of each queued and sent email, for the same periods as the email records (30 days, 90 for failed ones; #129).
4. **Add the job** in the DreamHost panel (menu names: **verify on your panel**; DEV_NOTES says Advanced, then Cron Jobs, then Add New Cron Job). Pick your shell user, a title such as "CueRCode email queue", and **every minute** (if the panel's shortest interval is longer, emails simply wait that long). Command, with the full path to your home folder:

   ```
   CUERCODE_SITE_COPY=live /usr/local/php84/bin/php /home/YOUR-USER/cuercode/live/CueRCode.net/_includes/cron/process_email_queue.php --quiet
   ```

   - **The job runs on the live copy only** (#210). Each copy of the site knows which copy it is from its own folder name (`live`, `alpha`, `beta` or `rc`) or its `.cuercode-copy` file, which the upload writes. A test copy, or a copy that cannot tell which copy it is, runs nothing and exits with code 1 and a message, so do not add this job for the test copies. **`CUERCODE_SITE_COPY=live` at the start is optional**: when present it must name the copy the path points at, or the job refuses to run (it catches a cron line pointed at the wrong copy's folder). The same job also settles dynamic codes whose answer from Go2My.Link was lost (WP4c, #166): after 10 minutes it looks each one up, at most 25 a run. It also switches off the dynamic codes of deleted accounts when their time comes (decision 0050: at once, or after the 30 days, 90 days or 1 year the member chose), at most 25 a run, retrying until Go2My.Link confirms each one. And it checks the destinations **waiting for their link-safety check** (decisions 0052 and 0053, #185: see "The daily link-check cap" in section 7c), at most 25 a run, within the day's share of checks, one run at a time. And it compares at most 10 dynamic codes a run with Go2My.Link (#209, section 7b). It sends takedowns (suspended codes) **first**, before any of that (#212). All its calls to Go2My.Link are paced with members' (#209): when the minute's calls for the jobs are used up it stops and carries on next minute. Takedowns use the calls of each minute kept for them (at most that many takedowns a run; a suspended code still being settled counts as a takedown too), and a takedown Go2My.Link keeps refusing is tried again 1, 2, 4 and more minutes apart, then once an hour. Every Global Admin is emailed when a takedown is still not confirmed after **Email the Global Admins when a takedown is still not confirmed after (minutes)** (60 by default, `/admin/settings/`, Dynamic QR codes), and the job writes a warning to its error output if its dynamic-code steps have not run for 10 minutes because an earlier run still holds them (#212 round 23). (On a test copy the job runs nothing at all, as said above; the rule that a test copy with the live `https://QRmy.Link` short-link address never calls Go2My.Link, decision 0030, is about its web pages.) `define('CUERCODE_SITE_COPY', 'live');` in a copy's `auth_creds.php` is an optional check of the same kind: a credentials file naming another copy stops everything there.

   - Set **Email output** to your own address. With `--quiet` it prints nothing on a normal run, so you are only emailed when something needs attention. If sending is blocked you will get an email every minute; pause the job while you fix it.
   - If the panel offers **"Use locking"**, leave it **unticked**. The runner has its own lock.
5. No cron at all? On `/admin/settings/` (Email section), the box "Also send queued emails when someone visits a page" (`email_queue_autoprocess`) makes the site send up to 2 emails at the end of ordinary page visits. It is off by default because it slows pages and stalls on a quiet site. See DEV_NOTES, "Email queue runner".

---

### 7b. The daily dynamic-code job (only once dynamic QR is used)

Once dynamic QR codes are switched on, add a **second** cron job that runs **once a day** (for example at 06:00):

```
CUERCODE_SITE_COPY=live /usr/local/php84/bin/php /home/YOUR-USER/cuercode/live/CueRCode.net/_includes/cron/dynamic_qr_daily.php --quiet
```

- It checks **every** dynamic code in use again with **Google Web Risk** (the link-safety check, #168), 200 at a time, the oldest check first, until none is due (#183: so the terms' "once a day while it is in use" stays true however many codes there are). If 15 minutes are not enough it stops and says how many are still due; the next run carries on with them, and running the job every hour instead is safe (a code checked in the last 20 hours is skipped, and the daily email goes at most once in 20 hours). A code whose destination is now listed as harmful is **suspended automatically**: its short address is pointed at the neutral `/unavailable/` page, and its owner and the abuse mailbox (`abuse@cuercode.net`) are emailed. If Google does not answer three times in a row the run stops early and says so (an address Google refuses as not valid does not count as "not answering"). Its one-run-at-a-time lock belongs to this database only, so the alpha, beta and live jobs on one database server never block each other.
- Before switching dynamic codes on, save the **Google Web Risk key** and set up the **human check** (decisions 0029 and 0048): the switch refuses otherwise. While they are on, the Web Risk key cannot be removed; if it stops working (removed while off, unreadable after `ENCRYPTION_KEY` changed, or refused by Google), new and changed destinations are refused with "try again later" until it works again. A provider's published **test keys** do not count as a human check: on the live copy the switch refuses them, and on alpha and beta (where they are allowed for testing) a pass made with them never counts towards an automatic suspension (#186). If the human check is switched off later, every report about a real code is still kept, shown on `/admin/abuse/` and in the daily email, and emailed to the abuse mailbox (one by one up to the hourly email limit), but none suspends a code automatically. Only reports about codes that do not exist here have a site-wide hourly number (30 by default), past which they are not kept (#186).
- It deletes the record of harmful destinations after the keeping period (90 days by default, "Email records and logs" on `/admin/settings/`).
- It **emails every Global Admin and the abuse mailbox a daily report** (#170). The comparison with Go2My.Link behind it is done a few codes at a time (#209): the every-minute email job compares at most 10 codes a run, for at most 20 seconds, within 500 a day (the ones compared longest ago first; both numbers are settings in "Dynamic QR codes"), and this job compares one more run before writing. Every call to Go2My.Link is paced: at most "Most calls to Go2My.Link a minute" (50) for everyone together. The last 5 of them are kept for **takedowns only** (#212: members, admins and the jobs can never use them, so a suspension always gets through), and 20 more for members, so the jobs never leave members with "busy" answers. One member may update at most 50 scan totals an hour (a setting). Over any 24 hours CueRCode makes at most "Most calls to Go2My.Link a day" (4,500, under Go2My.Link's 5,000 by default), and members and the jobs stop while only the 250 kept for takedowns are left. If Go2My.Link still answers "too many" and asks for a long wait (a whole day once its daily number is reached), members and the jobs wait all of it, but a **takedown is tried again after 5 minutes**, gently (at most its 5 calls a minute; each new "wait" starts the 5 minutes again), and **every Global Admin is emailed** when a wait of 15 minutes or more is asked for, or the day's calls are used up (at most once every 6 hours). All these numbers are settings in "Dynamic QR codes". The report covers the last 24 hours: new and changed destinations, the busiest codes, harmful destinations found, reports, suspensions and any difference between CueRCode and Go2My.Link. It is sent every day, even when nothing happened: **if it stops arriving, the job is not running.** At most one a day; `--force` sends another. It is queued, so the email job (section 7) must be running too.
- Like the email job it runs on the live copy only (#210); `CUERCODE_SITE_COPY=live` at the start is optional and, when present, must match the copy. With `--quiet` it prints only problems, so the cron email arrives only when something needs attention. Exit codes: 0 done, 1 crashed or not the live copy, 2 bad option, 3 database problem, 4 another run still working.
- **Takedowns are also sent again every minute by the email job (section 7), before anything else it does:** a suspension is saved on CueRCode first and then sent to Go2My.Link, using the calls of each minute kept for takedowns (#212); if Go2My.Link could not be reached at that moment, the email job sends it again until Go2My.Link confirms it.

**Abuse reports (#169):** the public report page is `/report/` (in the site footer). Create the **`abuse@cuercode.net` mailbox** (and the `abuse@qrmy.link` forward) before anyone outside the owner uses dynamic codes (decision 0034); it is the "Abuse mailbox" in the new **"Abuse reports and takedowns"** section of `/admin/settings/`, with the takedown promise, the number of reports from different people that suspends a code (3) and the window (24 hours). Reports, suspensions and lifting a suspension are on **`/admin/abuse/`**. What to do with a report is the "Takedown runbook" in `DEV_NOTES.md` (act within one working day). Only reports that passed the human check count towards the automatic suspension, so enter the human-check keys (section 6) before dynamic codes are used publicly.

### 7c. Switching dynamic codes on, in order

1. Apply every database upgrade (section 4). Do not rely on a number written here: run `php ~/cuercode/live/CueRCode.net/_includes/cli/migrate.php --status` and carry on only when it says everything is applied (exit code 0), or check that `/admin/upgrades/` shows nothing waiting. The newest upgrade is always the highest-numbered file in `_includes/sql/migrations/`.
2. Make sure the email job (section 7) and the daily job (section 7b) run on the live copy (their path is the live copy's folder; `CUERCODE_SITE_COPY=live` in front is optional).
3. Finish the Go2My.Link side (section 7d), then enter the Go2My.Link API address and key on `/admin/settings/` ("Dynamic QR codes (Go2My.Link)") and press **Test connection**. Leave "Most calls to Go2My.Link a minute" below whatever Go2My.Link allows the CueRCode key (60 by default there), and "Most calls to Go2My.Link a day" below the daily number Go2My.Link allows the CueRCode organisation (5,000 by default there).
4. Save the **Google Web Risk key** (below) and set up the **human check** (section 6). The switch refuses without both (decisions 0029 and 0048).
5. Create the **abuse mailbox** (below).
6. Tick "Dynamic codes switched on" within 60 minutes of the passing test, in a save of its own.
7. **Plan wording (owner step, #209 L8):** the starting Pro description says "dynamic QR codes, analytics and automation (all coming soon)" (decision 0022). It is your own editable text, so the site never changes it: once codes are on, edit it on `/admin/plans/` so it no longer calls dynamic codes "coming soon".

What members then see: **My dynamic codes** (`/account/dynamic-codes/`, linked from the account page) to make, change, switch off and on their codes, download pictures and see total scans; a **"Dynamic (editable) link"** box on the generator for signed-in members; the pricing page shows dynamic codes as available instead of "coming soon"; the terms, privacy page and developer pages drop their "coming soon" notes. On the delete-account screen, a member with codes chooses what happens to them (section 12). Switching off again hides the generator box and the account link (a member who already has codes still sees them, read-only) and puts the "coming soon" wording back.

**The daily link-check cap and trusted members (decisions 0052 and 0053, #185).** Google's check is free only up to a monthly number, so CueRCode sends at most **3,000 checks a day** (UTC; "Most link-safety checks a day" in the "Dynamic QR codes" section of `/admin/settings/`), in two shares so neither kind can use up the other's: the daily re-check of codes in use may use **50%** (a setting), and new and changed destinations the rest. When a destination cannot be checked at once - its share is used up, or the service is not answering - it **waits**:
   - a new code is saved but not made on Go2My.Link (the member sees "Waiting for its safety check", the API answers **202**), and cannot be scanned;
   - a changed destination is not sent: the code keeps its current, checked destination until the new one passes (switching a code **off** never waits);
   - the email job (section 7) checks the waiting ones every minute, within the day's share (part of it is kept for them), usually within a day - longer when many are waiting or the checking service is down, and a member past their own daily allowance waits for the next day (decision 0057) - a trusted member's link goes live first instead, within their "live and still waiting" limit (decision 0061) and at most **20 extra a day** (decision 0067, "Extra links a trusted member may put live before their check a day"), after which theirs wait for the next day too; the waiting list keeps an address only until it has been checked, then 7 days (a setting), and nothing of a deleted account (#193); each that passes is made as asked and the member is emailed; one that fails is refused (a waiting new code is marked "not made" and stops counting) and the member is told why;
   - the daily re-check stops when its share is used up, and the codes left are checked first the next day.
   **Trusted members** (`/admin/trust/`, "Trusted members": find a member by exact email, see their trust, failed links and waiting checks; grant or remove trust with a reason) get their link live at once and checked as soon as it can be; one found harmful then **suspends** the code. **3 failed links within 30 days** (both settings) **pause** a member's trust until you review it there (you are emailed). A trusted member may have at most **20** links live and waiting at once (a setting); past that theirs wait like everyone's. Each link of theirs that goes live before its check uses one of their own daily checks (it is checked later from everybody's share); once those are used up, at most **20 more a day** may go live first (decision 0067, a setting; 0 = none), then theirs wait like everyone's until the next day. A lift of a suspension that cannot be checked at once goes ahead (a person has looked) and the check waits. Earning trust automatically is a later stage (#187). The day's use and the queue are shown on `/admin/trust/` and in the daily email.

**Google Web Risk (owner step, needs billing):** in a Google Cloud project with billing, switch on the **Web Risk API**, make an **API key restricted to the Web Risk API**, and enter it as "Google Web Risk API key" in the "Dynamic QR codes (Go2My.Link)" section of `/admin/settings/`. **Dynamic codes cannot be switched on until this key is saved** (decision 0029). The key is stored encrypted and is sent to Google only in a request header (never in an address or a log). Only the destination's web address is sent.

**Alpha and beta copies:** do not switch dynamic codes on for them yet. Each test copy now keeps its own short-link address (decision 0030, `alpha.QRmy.Link`), Go2My.Link address and key and dynamic-code switch (decision 0083, #210 P3; its calls to Go2My.Link are counted apart from live's), but the rest of the test-copy work (#210: the copy tag on codes and logs, and each copy's own jobs) is still to be built.

### 7d. The Go2My.Link side: owner checklist

All of this is done on Go2My.Link, by its owner (you). CueRCode cannot check most of it until a real code is made. Tick each before step 3 of section 7c.

- [ ] **Go2My.Link is live** with its API switched on (decision 0027: QRmy.Link lives in the main Go2My.Link).
- [ ] An **organisation for CueRCode**, owned by a **dedicated account that is never deleted** (if its owner account goes, its key stops), on a **plan with API access** (Go2My.Link #328; without it every call is refused: CueRCode's test says "the plan does not include API access").
- [ ] That plan has **no limit on switched-on links**, or one far above the codes you expect (its #327 counts switched-off links too; at the limit new codes are refused: "link limit").
- [ ] Its plan counts clicks **all-time** if members are to see all-time totals (its #259). If it counts a window of days instead, CueRCode shows each total "since" its first day (decision 0033 is kept honestly), never as all-time.
- [ ] **QRmy.Link** added as the organisation's custom domain, its DNS check passed, and set as the organisation's **default short domain** - otherwise links are made on another domain and every new code is held (section 7e).
- [ ] A valid **certificate** for QRmy.Link, and Cloudflare in front of it if you use Cloudflare (decision O-5 in `LAUNCH_DECISIONS.md`).
- [ ] An **API key** for the organisation with the permissions `qr:link`, `urls:read` and `urls:write` (`account:read` lets "Test connection" list them). Paste it into CueRCode's settings; it is stored encrypted.
- [ ] Go2My.Link's settings **`cuercode.integration_enabled`** on (otherwise "CueRCode connection switched off") and **`cuercode.allow_external_shortcode`** on (otherwise Go2My.Link picks its own code and a lost answer can never be found).
- [ ] Its **calls a minute** for the key (`api.default_per_minute`, 60 by default) above CueRCode's "Most calls to Go2My.Link a minute" (50 by default), and its **daily number** for the organisation (the plan's API requests a day, or `api.default_daily_limit`, 5,000 by default, counted over the last 24 hours) above CueRCode's "Most calls to Go2My.Link a day" (4,500 by default). What uses the day (#212): each code compared uses one call a day (at most "Codes compared with Go2My.Link a day", 500), each new code or change one or two, each scan total one (at most 50 an hour for each member), each takedown one or two. If Go2My.Link's number is lower, lower CueRCode's to match, or Go2My.Link asks CueRCode to wait a whole day when it is reached (takedowns are still tried every few minutes; members cannot make or change codes until it ends).
- [ ] Still asked of Go2My.Link (its #276): its look-up should give each link's `short_url` and `qr_code_external_uuid`. Until it does, a code whose first answer was lost is held for you (section 7e); when it does, such codes settle by themselves and nothing changes in CueRCode.

### 7e. Codes held for an admin

A dynamic code is **held** when Go2My.Link has a link under its short code that CueRCode cannot prove is its own (for example its create answer was lost and the look-up does not say which QR code the link was made for), or cannot confirm will work (another short domain, switched off there). A held code is never printed and counts against its member until you settle it. The daily email lists every held code until it is settled.

1. Open **`/admin/held-codes/`** ("Held dynamic codes" in the admin menu) and confirm your password.
2. Press **Check again now** on a code: one look-up on Go2My.Link, which changes nothing there. It says what it found in plain words.
3. If it says **Proved**, press **Confirm it exists** with a reason: it looks again and, only if the link is still proved CueRCode's, the code starts working and its member is emailed. CueRCode never confirms a code on your word alone, so nobody else's link can be taken over. Its destination is checked for safety again first (#212): if it is now listed as harmful, or cannot be checked just now, it is not confirmed.
4. Otherwise press **Mark as not made** with a reason and the tick: the code stops counting against its member (who is emailed) and is never printed. If the link was proved CueRCode's it is first pointed at the neutral page; if it was not, **nothing is sent to Go2My.Link** and the screen tells you what to check on the Go2My.Link dashboard (search for the code's QR id) - deal with that link there by hand. **A suspended held code** (#212) is marked only once its takedown is really done: pointed at the neutral page just now, no link under its short code, or its link switched off on Go2My.Link. Otherwise switch that link off (or delete it) on the Go2My.Link dashboard yourself first, then mark it again and tick "taken down by hand"; the admin change log records how the takedown was done.

## 8. HTTPS redirect (switch on only when HTTPS is proven)

**What is there now.** In `public_html/.htaccess` (inside the "Force HTTPS" block) these two lines are commented out with `#`:

```apache
# RewriteCond %{HTTPS} off
# RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
```

Together they say: if the visit is not over HTTPS, send the visitor to the same address on `https://`, with a **permanent (301)** redirect (browsers and search engines remember a 301). They are off so local plain-HTTP testing keeps working. The HSTS header further down the file is already active, but is only sent on HTTPS replies, so it does nothing until the site is on HTTPS.

**Switch on when:** the domain has a **valid TLS certificate** (DreamHost issues a free Let's Encrypt one: verify on your panel) and `https://your-domain/` loads with no browser warning, **and** you have signed in and used the site over HTTPS. Do it at go-live, not before. The alpha and beta sites have their own `.htaccess`; this change is for the live `public_html/` only.

**Switch-on steps:**

1. In `web/CueRCode.net/public_html/.htaccess` delete the leading `# ` on those two lines only.
2. Commit it to `work-in-progress`, and let it reach `main` through the normal pull-request route (or, for an emergency on the server only, edit the file there; the next deploy overwrites it with whatever git holds, so also make the git change).
3. Test: `curl -I http://your-domain/` should show `301` and `Location: https://your-domain/...`; then `curl -I https://your-domain/` should show `200` and a `Strict-Transport-Security` header.

**Rollback:** put the `# ` back on both lines and deploy again. Because browsers cache 301s, someone who already followed one may keep being sent to `https://` for a while (clearing site data fixes that for them).

**HSTS caution.** The active HSTS line asks browsers to refuse plain HTTP for **6 months** (15768000 seconds) and includes all subdomains. Once a browser has seen it over HTTPS, switching the redirect off will **not** make that browser use HTTP again. If your certificate then expires, visitors get a hard, unskippable error. Do not enable the commented-out **preload** variant (it is shipped inside browsers and can take months to remove) unless the owner has confirmed every current and future subdomain will always serve valid HTTPS (see `.htaccess` and `SECURITY.md` F-002).

---

## 9. Prove sign-up works from end to end

1. In a private browser window (or another browser) open `/register/` and register a **second test account** with an email address you can read.
2. Within a minute or two (the cron job runs every minute) you should receive the verification email. If not, go to the troubleshooting table.
3. Open the link. The **verify page asks for the password you chose when signing up** (decision 0013). Type it and press **Verify my email**. You should see a success message and a **Sign in** button.
4. Try the recovery paths: open `/resend-verification/` ("Send me a new verification link") with that or another test address and check the new email arrives (the page gives the same reply for any address, on purpose, and is rate limited). If you did not choose the password, or have forgotten it, use **Forgot password**: it emails a link that sets a new password and activates the account.
5. Sign in as the test user and **generate a QR code** from the home page; download it.
6. As the admin, open `/admin/` and confirm the Email panel looks healthy. Optionally delete the test account at `/account/`.

---

## 10. After the install: lock-down checklist

- [ ] `install/` is still there with its deny-all `.htaccess` (not renamed `.off`, not deleted) and `_auth_keys/.installed.lock` exists.
- [ ] `_auth_keys/auth_creds.php` permissions are `640` (readable by you and the web user's group only), and `_auth_keys/` has its deny-all `.htaccess`. The private folders (`_includes`, `_functions`, `_libraries`, `_uploads`, `_backups`) each ship with a deny-all `.htaccess` and sit outside `public_html`, so they have no web address; check the `.htaccess` files arrived after the first deploy.
- [ ] **Test sites (alpha, beta, rc):** the upload locks each of them to everyone and writes the lock again every time (#210). Leave it: testers will be let in by a tick on their account in a later part of #210 (decision 0077), never by a password file or by editing the lock. The old `public_html_dev_alpha/` and `public_html_dev_beta/` folders, with their password instructions, are no longer uploaded.
- [ ] **Human check keys** (Cloudflare Turnstile, then reCAPTCHA, then hCaptcha): step 6.10. Until a provider's two keys are entered, the forms have no human check beyond the built-in limits.
- [ ] Legal pages: replace the template wording in Terms and Privacy (#38) before public use.
- [ ] Back up `ENCRYPTION_KEY` and make a database backup routine.
- [ ] **Rotate the SFTP key** from time to time: make a new key pair, add the public half to the DreamHost user, change the `SFTP_KEY` secret, then remove the old public key. Re-run `ssh-keyscan` and update `SFTP_KNOWN_HOSTS` only if the server itself changed.
- [ ] HTTPS redirect: step 8, at go-live.

---

## 11. Troubleshooting (real messages)

| What you see | Where | What it means and what to do |
| --- | --- | --- |
| `The secret SFTP_KNOWN_HOSTS is missing ...` or `SFTP_KNOWN_HOSTS has no entry for the server ...` | GitHub Actions log | Make it (section 1a, checklist step 2) and save it in the `sftp-deploy` environment, with exactly the same host name (and `[host]:port` for a port other than 22). |
| `The secret SFTP_SERVICE_PATH is missing or is not a full folder path ...` or `... is a whole home folder ...` | GitHub Actions log | Set `SFTP_SERVICE_PATH` (in the `sftp-deploy` environment) to the service folder's full path, for example `/home/your-user/cuercode`. |
| `Could not read .cuercode-service-folder ...` | GitHub Actions log | The host key, the login or the service folder is wrong, or the marker file is missing. Check `SFTP_KNOWN_HOSTS`, the login and step 1 of the checklist in section 1a. |
| `The shared picture folder _uploads is not in the service folder ...` | GitHub Actions log | Make `<service folder>/_uploads` (checklist step 1). |
| `No copy on the server belongs to ...` or `... manual run only` | GitHub Actions log | Only `main`, `alpha` and `beta` upload on a push; `release-candidate` only by a run you start by hand. |
| `CueRCode email queue: Nothing was run, because ...` (exit 1) | Cron email | The job ran on a test copy, or on a copy that cannot tell which copy it is. Point the cron line at the live copy's folder; check its `.cuercode-copy` file and that any `CUERCODE_SITE_COPY=` names the same copy. |
| Deploy runs show as skipped | GitHub Actions | `CUERCODE_DEPLOY_ENABLED` is not `true`. |
| Actions jobs "fail" in about 2 seconds with no log | GitHub Actions | GitHub did not start them (billing or minutes). It is not a code fault: run the checks locally. |
| Blank 403 Forbidden at `/install/` | Browser | Expected: the deny-all `.htaccess` is in place. Do step 3.1 (alpha only). |
| 403 Forbidden on alpha, beta or rc for everyone | Browser | Expected: the test sites are locked until testers can be let in (#210). |
| `Installation was refused before anything was changed. Fix the problems above, then try again.` | Installer | A prerequisite line is red. Fix what it names. |
| `The PHP "xyz" extension is missing. ...` | Installer | Ask DreamHost or enable it in the panel's PHP settings (verify on your panel). |
| `The folder "_uploads" does not exist ...` or `... the website is not allowed to write to it` | Installer | Create the folder next to `public_html` and make it writable. |
| `Missing required database constants: ... Please check your auth_creds.php file.` | Installer | A `REPLACE_ME` is still there or a line was deleted. Re-edit the file. |
| `Database connection failed. Please verify your credentials ...` | Installer | Wrong host, name, user or password in `auth_creds.php`. The DreamHost host is the one you picked in the panel, not always `localhost`. |
| `This database (...) is too old. CueRCode needs MySQL ...` | Installer | Use MySQL 8.0.13+ or MariaDB 10.6+ (decision 0012). |
| `Seed data skipped: this database already holds all of the starting data` | Installer | Informational: you re-ran it on a database that was already filled. Nothing was duplicated. |
| `Seed data skipped: this database says the starting data was already loaded (the seed_data_loaded setting is there)...` | Installer | Informational: the database remembers the starting data was loaded, so the installer leaves it alone, even if you have since emptied or changed the QR types, logos or plans. To force a clean re-seed on purpose: delete the row with `settingKey` = `seed_data_loaded` from `tblSettings`, empty `tblQRCodeTypes`, `tblPredefinedLogos` and `tblSubscriptionPlans`, then reload the install page. |
| `The human check could not be completed just now. Please try again in a few minutes.` | Sign-up, sign-in, forgot-password or new-link form | Every provider could not be reached (sign-in still works then, unless "refuse" is chosen), the saved keys are wrong or cannot be read, this server cannot make a safe request (curl or certificates), or upgrade 0005 is not applied - the error log says which, at most once every 10 minutes. If you are locked out, run `php .../_includes/cli/human_check.php off` (step 6.10.4), then check the keys. |
| `Please complete the human check ... It needs JavaScript` | The same forms | The box was not ticked, or JavaScript is off in that browser (the "without JavaScript" button works instead). |
| `Too many tries from your connection in the last hour.` | The same forms | More than the per-visitor limit of form sends with a human check (setting in step 6.10.2, default 30 an hour). |
| `Too many sign-in emails have been asked for from your connection in the last hour...` | Sign-in without JavaScript | The no-JavaScript route's per-visitor-address limit (step 6.10.2). The normal form with JavaScript is not affected. |
| `Signing in by email is busy just now...` | Sign-in without JavaScript | Many no-JavaScript requests arrived at the same moment (the route's counting lock). Try again in a minute. |
| `If the email address and password are right, we have emailed you a link`, but no email comes | Sign-in without JavaScript | The address or password is wrong (the page cannot say which, on purpose), the account is locked or not yet verified, or that mailbox has had its emails for the day from this route (`no_script_route_email_per_day`), or this route has already checked that account's daily number of wrong passwords (`no_script_route_password_per_day`, default 10; after that it stops checking that account's passwords until the day is over). Wrong passwords typed on this route never lock the account. The normal form with JavaScript is not affected, but a person without JavaScript has only this route, so someone else using up that number keeps them out of it until the day is over (an accepted risk, decision 0044; raise the number on `/admin/settings/` if it happens). |
| `This database holds only PART of the starting data (...)` | Installer | Some starting rows are there but not all, so it stops. On a NEW database, empty `tblQRCodeTypes`, `tblPredefinedLogos` and `tblSubscriptionPlans` (or start with an empty database) and press install again. On a site ALREADY IN USE, empty nothing: put `_auth_keys/.installed.lock` back instead. |
| `The starting data was not loaded, and nothing was written, because it can only be loaded all-or-nothing into ordinary InnoDB tables: ...` | Installer | A starting-data table uses another storage type (for example MyISAM). Run the `ALTER TABLE ... ENGINE=InnoDB;` line the message gives (phpMyAdmin, SQL tab), then press install again. |
| `This database had some database upgrades applied from an earlier version of their files, and those files have changed since: ...` | Installer | The database was upgraded with an older copy of an upgrade file (so far only possible with the 26 November 2026 version of upgrade 0004, on a developer's or throwaway database; decision 0036). Nothing was changed and the installer is not locked. Delete the database, create it again empty (or point the site at a new empty one), then reload the installer page. |
| `The installer could not check which database upgrades this database already has, so it has not started and nothing was changed.` | Installer | See the PHP error log for the detail (for example a broken file in `_includes/sql/migrations/`), fix it, then reload the page. |
| `Database upgrades did not finish, so installation has stopped here.` | Installer | See the PHP error log for the detail; fix and press install again (steps are safe to repeat). |
| `A database upgrade is running against this database at this moment, so the starting data was not loaded and nothing was changed.` | Installer | Someone is running `migrate.php` (or `/admin/upgrades/`) on the same database. Wait for it to finish, then reload the installer page. |
| `Error loading the starting data (seed_data.sql, with the starting-data parts of any database upgrades already applied). Nothing from it was kept...` | Installer | The starting data and the matching parts of upgrades already applied (for example the Enterprise plan, when `migrate.php` was run before the installer) load together or not at all. See the PHP error log, fix the problem, then reload the page. |
| `The database is installed, but the installer could not write its lock file, so it is NOT switched off.` | Installer | Make `_auth_keys/` writable and create `_auth_keys/.installed.lock`, or put the `.htaccess` deny-all back on `install/`. **The message also suggests deleting the `install/` folder. Do not**: a later deploy puts it back without the lock. Keep the folder with its deny-all rule. |
| `Invalid or missing CSRF token. Please reload the page and try again.` | Installer | Reload `/install/` and try again. |
| `CueRCode admin access: could not start - the site start-up code stopped first ...` | Command line | Missing or unreadable `_auth_keys/auth_creds.php`. |
| `No account has that email address. Sign up at /register/ first ...` | `admin_access.php` | Register first (step 5.1), with exactly this address. |
| `Nothing was changed: this account is not active with a checked email address yet. Add --activate ...` | `admin_access.php` | Add `--activate` (you then set a new password). |
| `That account has no password (it signs in with Microsoft or Google only) ...` | `admin_access.php` | Use "Forgot password" to give it a password first. |
| It refuses before asking for a password | `admin_access.php` | It needs a real terminal that can hide typing (an SSH session, not a script or pipe). |
| `Nothing was changed: no acceptable new password was typed after 3 tries.` | `admin_access.php` | Run again and pick a password that meets the site rules. |
| `Access denied.` | Any `_includes/cli` or `cron` file | You ran it through the web or `php-cgi`. Use the command-line PHP. |
| Exit code 3 from `migrate.php --status` | Command line | Upgrades are waiting. Run `--apply`. |
| Check says "Could not connect" | `/admin/settings/` | Tenant ID, client ID or secret wrong; the `Mail.Send` permission lacks admin consent; or the secret expired. Re-enter the secret **Value**. |
| Test email says sending is off | `/admin/settings/` | Turn on **Send emails** first. |
| No verification email | Inbox | Is "Send emails" on? Is the cron job running (`process_email_queue.php --check`)? Look in spam. Cron exit code 4 means sending is blocked by settings or Microsoft; 5 means it gave up on an email. **Exit code 0 can still hide a failed delivery that will be retried** (the summary line says "will retry"; `--quiet` hides it): wait a few minutes, or run the runner once without `--quiet`. Re-sending given-up emails: `DEV_NOTES.md`, "Email queue runner". |
| Verification link says the password is wrong or the link is too old | Verify page | Use **Send me a new verification link**, or **Forgot password**. |
| `This link has already been used or has been replaced by a newer one. Please use the newest email we sent you, or ask for a new link.` | Verify page | Either the link was already used, or you asked for a newer link (that retires the older ones). Open the newest email, or use **Send me a new verification link**. |
| Verification or reset emails link to the wrong website | Inbox | The **Website address** setting holds a different address from the one you expect. Check it in `/admin/settings/` (step 6.4); remember all copies sharing one database share one value. Emails already queued keep the address they were made with; ask for a new link. |
| An API key gives `403 INSUFFICIENT_SCOPE` on every call | API client | The key was created with no scopes ticked, so it can do nothing. A key's scopes cannot be changed later. **Revoke** it and create a new one with at least one scope ticked (for example **Generate**). The free plan allows one active key, so revoke first. Rotating a key keeps its (empty) scopes and does not help. |
| `/admin/` shows "page not found" | Browser | The account is not a Global Admin, not active, or has no checked email. |
| Settings page: "Database upgrade needed" | `/admin/settings/` | Apply upgrades (step 4). |

---

## 12. What is NOT ready yet

Do not promise any of these to anyone. This install is "ready to try", not "ready for the public".

- **Taking payments.** PayPal fields exist on the settings page but charging is locked off.
- **Dynamic QR codes** (codes you can change after printing). **Off by default** ("Dynamic codes switched on" in the "Dynamic QR codes (Go2My.Link)" section, #166). They will run on Go2My.Link (decision 0027), which is not live yet. **Switching them on is only possible within 60 minutes of a passing "Test connection", with no change to the Go2My.Link settings or the website address since**, and in a save of its own; switching off is always possible and at once stops members making new codes and changing, switching off or switching on their codes. It does not stop what already exists: printed codes keep working (Go2My.Link answers the scans), owners can still download the pictures of working codes, and the cron jobs carry on settling codes whose first answer was lost, sending takedowns and running the daily checks. While on, a signed-in member with a confirmed email can make one on **My dynamic codes** (`/account/dynamic-codes/`, #167), from the generator's "Dynamic (editable) link" box, or through the API (`POST /api/v1/generate` with type `dynamic_url`) up to their plan's limit (3 on Free) or their own raised number, set on **`/admin/limits/`** ("People's own limits": find the person by their exact email, see their numbers, set or remove their own number with a reason; it only ever raises the plan's number and is ignored while a payment is overdue, decisions 0031 and 0045). Every code counts except one that was never made, including switched-off ones. Switching a code off points its short address at the site's neutral `/unavailable/` page. Make sure the email queue cron job (section 7) declares its copy, so codes whose answer was lost are settled. The connection is built (#165): once Go2My.Link is live, enter its API address and key in the "Dynamic QR codes (Go2My.Link)" section of `/admin/settings/` and press **Test connection** (it creates and changes no link on Go2My.Link; Go2My.Link still records the calls in its request log and counts them towards the key's request limit). If you later move the API address to another website, type the key again in the same save (the saved key is never sent to a new website). The key needs the permissions `qr:link`, `urls:read` and `urls:write`; with `account:read` too, the test can also confirm `qr:link`. An alpha or beta copy that can be recognised refuses to make codes on the live `https://QRmy.Link` (decision 0030); how the test copies get their own short-link address while sharing the live database is being designed (#210), so do not switch codes on for them yet. Until Go2My.Link's look-up gives a link's short address AND the QR id it was made for (Go2My.Link issue #276), a code whose first answer was lost is held as "unconfirmed" and never printed, and the link found is never claimed or changed (it cannot be proved to be CueRCode's); you settle each on `/admin/held-codes/` (section 7e). **The link-safety check is built (#168):** every destination is checked with Google Web Risk when a code is made, changed or switched back on (a listed one is refused); every code in use is checked again daily (section 7b) and suspended if its destination becomes listed; dynamic codes cannot be switched on without the Web Risk key. If Google cannot be reached, or the day's number of checks is used up (decision 0052), a new or changed destination **waits** in a queue instead (a trusted member's goes live first, decision 0053); the problem is written to the error log (at most once every 10 minutes) and the email job checks the waiting ones as soon as it can (section 7c). **Abuse reports are built (#169):** `/report/`, `/admin/abuse/` and automatic suspension (section 7b). **The member screens are built (#167)**: section 7c. **Deleting an account (decision 0050):** a member with dynamic codes chooses whether they are switched off at once (the default) or kept working for 30 days, 90 days, 1 year or for ever; the email job switches them off when due, also when Go2My.Link could not be reached at the moment of deletion. A suspended code stays suspended. Never hand-purge an account that still has dynamic codes (`DEV_NOTES.md`, account erasure runbook).
- **Discounts, lifetime deals, pay-as-you-go and feature screens** are later phases (7n Phases 3 to 7). Plans and prices can already be edited at `/admin/plans/` (database upgrade 0004).
- **Legal pages.** Terms and Privacy are still templates (#38, owner plus legal advice).
- **Not yet tested on a live DreamHost server:** this whole guide (B9, #13, #17, #18, #22), the cron job, Microsoft 365 sending against a real mailbox, MariaDB 10.6 for a full fresh install, and the deploy workflow.
- **Human check:** built, but no provider's keys are entered yet (step 6.10). It has not been tried with a real provider or a real provider outage; the first real use is the owner's check in step 6.10.3 (including the no-JavaScript email sign-in).
