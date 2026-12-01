#!/usr/bin/env bash
# =============================================================================
# 🚀 CueRCode - upload web/ to one copy's own folder on the server (#210 P2)
# =============================================================================
# Path: tools/deploy/sftp-deploy.sh
#
# Run by .github/workflows/deploy.yml after every check has passed. It can also
# be run by hand and is tested against a throwaway local SFTP server
# (tools/deploy/test-sftp-deploy.sh). The owner's set-up steps are in
# docs/INSTALL.md, section 1.
#
# 🗺️ THE LAYOUT ON THE SERVER (decisions 0071, 0072, 0079-0082)
#
#   SFTP_SERVICE_PATH is a folder used only by CueRCode. The owner makes it:
#
#     <service folder>/
#       .cuercode-service-folder   marker, holding the line cuercode-service-folder
#       _uploads/                  ONE picture folder shared by every copy (0080)
#       live/  alpha/  beta/  rc/  one whole copy of web/ each (written here)
#         .cuercode-copy           which copy this is (written here, first)
#         CueRCode.net/public_html the web folder each address points at
#
#   Branch to copy (nothing ever falls back to live):
#       main              -> live
#       alpha             -> alpha
#       beta              -> beta
#       release-candidate -> rc      (a manual run only, decision 0081)
#
# 🛡️ WHAT IT WILL NOT DO
#   * Connect to a server whose identity is not pinned in SFTP_KNOWN_HOSTS.
#   * Upload into a folder without the service marker, or without the shared
#     _uploads folder (so a wrong SFTP_SERVICE_PATH stops the run).
#   * Upload or remove credentials, the installer lock, password files,
#     uploaded pictures, backups, logs, error logs, marker files, the
#     certificate folder .well-known, or a server's own .user.ini.
#   * Remove anything outside the code folders in OWNED_FOLDERS, or mirror a
#     code folder whose source is missing or empty.
#   * Upload from a checkout that is missing any file git knows about, or
#     upload a file git does not know about (only tracked files are staged).
#   * Upload a symlink or any other special file (a symlink in the
#     repository could publish credentials or reopen a test copy, round 22 M1).
#   * Write into a copy folder that is a symlink, holds a symlink, or whose
#     .cuercode-copy names another copy (round 22 M3); write through a
#     service folder that is a symlink; or treat a copy folder missing from
#     the server's listing as new unless the server says it does not exist
#     (round 24 M4).
#   * Upload a file whose name holds a line break or another control
#     character (round 24 L2: it would break the line-by-line listings).
#   * Remove a site-ownership check file a search engine asked for, or
#     anything whose name starts with keep-on-server (round 22 L8).
#   * Leave a test copy open: alpha, beta and rc are marked "noindex" and
#     admit testers only (decision 0077): Apache serves only their PHP pages,
#     each of which runs the testers-only gate, plus design files; anything
#     else is refused. While the installer is uploaded, or when the program's
#     gate cannot be relied on, they are locked to everyone (#210 P8). A
#     .htaccess file below the web folder may hold no access line except a
#     plain refusal (round 22 M2).
#   * Upload the installer anywhere but alpha before alpha is installed
#     (decision 0082). Everywhere else, and on alpha after the install, the
#     installer folder is removed by the upload.
#   * Upload on a manual run unless the dry_run box is unticked.
#
# INPUTS (environment variables; values are never printed)
#   DEPLOY_REF          full git ref, for example refs/heads/main
#   DEPLOY_EVENT        "push" or "workflow_dispatch"
#   DEPLOY_DRY_INPUT    the manual run's dry_run box; only the exact text
#                       "false" turns a manual run into a real upload
#   SFTP_HOST, SFTP_USER, SFTP_SERVICE_PATH, SFTP_KNOWN_HOSTS   required
#   SFTP_PORT                                                   optional (22)
#   SFTP_KEY or SFTP_PASSWORD                                   one is required
#
# Changed files replace the old ones in one step (written under a temporary
# name, then renamed), so a visitor never meets a missing or half-written file,
# and a file whose size and last-commit time match the server's is not sent
# again (round 22 L1). That time is the last commit ON THIS BRANCH that changed
# the file, merges included (round 24 M1). The temporary name ends in .tmp, so
# a part-written file left by an interrupted upload is never run as PHP, and
# the next upload removes it from the code folders (round 24 Info).
#
# Exit code 0: done (or the dry run listed what it would do). Anything else:
# stopped, with one "::error::" line saying why.
#
# @copyright 2025-2026 MWBM Partners Ltd. All rights reserved.
# @see       docs/INSTALL.md section 1, DEV_NOTES.md "Separate copies of the site"
# @see       Go2My.Link scripts/sftp-deploy.sh (the pattern this follows)
# =============================================================================

set -euo pipefail

# 🔒 Files holding secrets (key, password, command files) are private. Changed
#    back to 022 before the upload, because lftp gives new server files the
#    permissions this setting allows.
umask 077

SERVICE_MARKER_NAME=".cuercode-service-folder"
SERVICE_MARKER_TEXT="cuercode-service-folder"
COPY_MARKER_NAME=".cuercode-copy"
SHARED_UPLOADS_NAME="_uploads"

# 📂 Code folders (relative to web/) that only this upload writes to. Server
#    files that are not in the repository ARE REMOVED from these, apart from the
#    names in EXCLUDES. Never add a folder that holds nothing but .gitkeep: it
#    looks empty to the upload, which would then empty the server's copy.
OWNED_FOLDERS=(
    "CueRCode.net/_functions"
    "CueRCode.net/_includes"
    "CueRCode.net/_libraries"
    "CueRCode.net/public_html"
)

# 🚫 Never uploaded and never removed (lftp regular expressions, matched
#    against the path inside the folder being mirrored; a folder ends in "/").
EXCLUDES=(
    # Repository clutter
    '\.DS_Store$'
    'Thumbs\.db$'
    '(^|/)\.git/'
    '\.gitignore$'
    '\.gitkeep$'
    '\.gitattributes$'
    '(^|/)README\.md$'
    '(^|/)CHANGELOG\.md$'
    '(^|/)DEV_NOTES\.md$'
    # Credentials (each copy's own, made on the server)
    '(^|/)auth_creds\.php$'
    '(^|/)_auth_keys/[^/]*\.php$'
    # The installer's lock (new place and the older one inside install/)
    '(^|/)\.installed\.lock$'
    # The set-up wizard's key, progress and failed-try files (#216): made on
    # the server by the wizard, deleted by it when the set-up is finished
    '(^|/)_auth_keys/setup-[^/]*$'
    # Password files
    '(^|/)\.htpasswd[^/]*$'
    # Uploaded pictures, backups and logs (only their deny-all .htaccess is
    # let through by INCLUDES, so the folders exist and stay closed)
    '(^|/)_uploads/.'
    '(^|/)_backups/.'
    '(^|/)_logs/'
    # Error logs
    '(^|/)error_log$'
    '\.log$'
    # Marker files (the copy marker is written separately, before the code)
    '(^|/)\.cuercode-copy$'
    '(^|/)\.cuercode-service-folder$'
    # Certificate checks (DreamHost writes these)
    '(^|/)\.well-known/'
    # PHP settings a host or the owner put on the server
    '(^|/)\.user\.ini$'
    # The old per-branch public folders, kept in the repository only
    '^CueRCode\.net/public_html_'
    # 🔎 Site-ownership check files that search engines and other services ask
    #    an owner to put in the web folder, and anything the owner names
    #    keep-on-server* (round 22 L8). Matched both from web/ (step 1) and
    #    from inside public_html (step 2, which is where removal happens).
    '^(CueRCode\.net/public_html/)?(google[0-9a-f]+\.html|BingSiteAuth\.xml|yandex_[0-9a-f]+\.html|pinterest-[0-9a-f]+\.html|\.dh-diag)$'
    '(^|/)keep-on-server[^/]*(/|$)'
)

# ✅ Exceptions to EXCLUDES (lftp: the last match wins, so they come after).
INCLUDES=(
    '(^|/)_uploads/\.htaccess$'
    '(^|/)_backups/\.htaccess$'
)

# 🔒 The block put at the top of a test copy's public_html/.htaccess. Both
#    kinds hold the words TEST COPY LOCK, which the site itself also reads:
#    a test copy that cannot tell which copy it is stays closed to everyone
#    (siteCopyTestHints(), _functions/fn_site_copy.php). Sub-folder .htaccess
#    files may not grant access (checked below).
#
#    CLOSED: nobody gets in. Used while the installer is uploaded (the
#    database may still be empty, decision 0082) and for any program whose
#    testers-only gate cannot be relied on (see GATE_READY below).
TEST_COPY_LOCK_CLOSED='# =============================================================================
# 🔒 TEST COPY LOCK (#210) - written by tools/deploy/sftp-deploy.sh, not in git
# =============================================================================
# This is a test copy of CueRCode. It shares the live database, so it is closed
# to everyone (the installer is here, or the program cannot let testers in
# safely yet). Every upload writes this block again.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
<IfModule mod_headers.c>
    Header always set X-Robots-Tag "noindex, nofollow"
</IfModule>
# ============================ end of test copy lock ===========================
'

#    TESTERS: decision 0077. Apache serves only the PHP pages (every one of
#    them runs the testers-only gate before anything else, siteCopyTesterGate()
#    in _functions/fn_site_copy_accounts.php: Global Admins and the people
#    ticked for this test site; anyone else reaches only the sign-in pages),
#    folders (which only ever show their index.php: listings are off), and
#    addresses with no file (sent on to a PHP page or the PHP "not found"
#    page). Every other file is refused, except the design files under
#    /assets/ (by type: styles, scripts, pictures, fonts) and four plain
#    files the pages ask for, none of which holds anyone's data. The
#    installer's own folder keeps its own "Require all denied". Round 30
#    M2: MultiViews is switched off, or "no file" would not mean no file.
TEST_COPY_LOCK_TESTERS='# =============================================================================
# 🔒 TEST COPY LOCK (#210) - written by tools/deploy/sftp-deploy.sh, not in git
# =============================================================================
# This is a test copy of CueRCode. It shares the live database, so only testers
# may use it (decisions 0073 and 0077). Visitors reach only its PHP pages, and
# every one of them lets in only Global Admins and the people ticked for this
# test site (anyone else sees the sign-in pages only); a copy that cannot tell
# which copy it is lets in nobody. Every other file is refused, apart from the
# design files under /assets/ and four plain files. Every upload writes this
# block again.
<IfModule mod_authz_core.c>
    Require expr "%{REQUEST_FILENAME} =~ /\.php$/ || -d %{REQUEST_FILENAME} || ! -e %{REQUEST_FILENAME} || %{REQUEST_URI} =~ m#^/assets/[A-Za-z0-9_/-][A-Za-z0-9._/-]*\.(css|js|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|otf)$# || %{REQUEST_URI} =~ m#^/(robots\.txt|sw\.js|manifest\.json|offline\.html)$#"
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
<IfModule mod_headers.c>
    Header always set X-Robots-Tag "noindex, nofollow"
</IfModule>
# No folder listings, and no MultiViews: with MultiViews on (some hosts have
# it) an address with no file, such as /members-export, is answered with a
# file of that name and any ending, such as members-export.csv.
Options -Indexes -MultiViews
# ============================ end of test copy lock ===========================
'

fail()
{
    echo "::error::$1"
    exit 1
}

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${SCRIPT_DIR}/../.."

# -----------------------------------------------------------------------------
# 🎯 Which copy, and is this a rehearsal?
# -----------------------------------------------------------------------------
case "${DEPLOY_REF:-}" in
    refs/heads/main)              COPY="live" ;;
    refs/heads/alpha)             COPY="alpha" ;;
    refs/heads/beta)              COPY="beta" ;;
    refs/heads/release-candidate) COPY="rc" ;;
    *) fail "No copy on the server belongs to '${DEPLOY_REF:-}'. Only main, alpha, beta and release-candidate are uploaded. Nothing was uploaded." ;;
esac

DRY=""
if [[ "${DEPLOY_EVENT:-}" == "workflow_dispatch" ]]; then
    if [[ "${DEPLOY_DRY_INPUT:-}" != "false" ]]; then
        DRY="--dry-run"
    fi
elif [[ "${DEPLOY_EVENT:-}" != "push" ]]; then
    fail "Unexpected event '${DEPLOY_EVENT:-}'. Only a push or a manual run uploads. Nothing was uploaded."
fi

if [[ "${COPY}" == "rc" && "${DEPLOY_EVENT}" != "workflow_dispatch" ]]; then
    fail "The release-candidate copy is uploaded by a manual run only (decision 0081). Nothing was uploaded."
fi

# -----------------------------------------------------------------------------
# 🔍 Settings. Anything missing or odd stops the run before any connection.
# -----------------------------------------------------------------------------
HOST="${SFTP_HOST:-}"
LOGIN="${SFTP_USER:-}"
PORT="$(printf '%s' "${SFTP_PORT:-}" | tr -d '[:space:]')"
BASE="${SFTP_SERVICE_PATH:-}"
KEY="${SFTP_KEY:-}"
PASSWORD="${SFTP_PASSWORD:-}"
KNOWN_HOSTS="${SFTP_KNOWN_HOSTS:-}"

if [[ ! "${HOST}" =~ ^[A-Za-z0-9][A-Za-z0-9.-]*$ ]]; then
    fail "The secret SFTP_HOST is missing or is not a plain server name. Nothing was uploaded."
fi

if [[ ! "${LOGIN}" =~ ^[A-Za-z0-9_][A-Za-z0-9._-]*$ ]]; then
    fail "The secret SFTP_USER is missing or has unexpected characters. Nothing was uploaded."
fi

if [[ -z "${PORT}" ]]; then
    PORT="22"
fi
if [[ ! "${PORT}" =~ ^[1-9][0-9]{0,4}$ ]] || [[ "${PORT}" -gt 65535 ]]; then
    fail "The secret SFTP_PORT is not a port number. Nothing was uploaded."
fi

while [[ "${BASE}" == */ ]]; do
    BASE="${BASE%/}"
done

if [[ ! "${BASE}" =~ ^/[A-Za-z0-9_][A-Za-z0-9._/-]*$ ]]; then
    fail "The secret SFTP_SERVICE_PATH is missing or is not a full folder path (it must start with / and use only letters, numbers, . _ - and /). Nothing was uploaded."
fi

case "${BASE}/" in
    */../*) fail "The secret SFTP_SERVICE_PATH must not contain a '..' part. Nothing was uploaded." ;;
    */./*)  fail "The secret SFTP_SERVICE_PATH must not contain a '.' part. Nothing was uploaded." ;;
    *//*)   fail "The secret SFTP_SERVICE_PATH must not contain '//'. Nothing was uploaded." ;;
esac

# 🏠 A whole home folder (or anything one level from the top) holds far more
#    than CueRCode; the service folder must be one made for it alone.
if [[ "${BASE}" =~ ^/home/[^/]+$ || "${BASE}" =~ ^/[^/]+$ ]]; then
    fail "The secret SFTP_SERVICE_PATH is a whole home folder or a top-level folder. Give the folder made only for CueRCode (for example /home/your-user/cuercode). Nothing was uploaded."
fi

if [[ -z "${KNOWN_HOSTS//[[:space:]]/}" ]]; then
    fail "The secret SFTP_KNOWN_HOSTS is missing. It pins the server's identity; see docs/INSTALL.md, section 1. Nothing was uploaded."
fi

AUTH="key"
if [[ -z "${KEY//[[:space:]]/}" ]]; then
    AUTH="password"
    if [[ -z "${PASSWORD}" ]]; then
        fail "Neither SFTP_KEY nor SFTP_PASSWORD is set. Nothing was uploaded."
    fi
    case "${PASSWORD}" in
        *'"'* | *\\* | *$'\n'* | *$'\r'*)
            fail "SFTP_PASSWORD contains a double quote, a backslash or a line break, which cannot be passed safely. Use SFTP_KEY, or change the password. Nothing was uploaded."
            ;;
    esac
fi

for tool in lftp ssh ssh-keygen git tar perl awk; do
    if ! command -v "${tool}" > /dev/null 2>&1; then
        fail "The program ${tool} is not installed here. Nothing was uploaded."
    fi
done

# 📁 A private working folder. Its path is written into lftp's and ssh's
#    command text, so it must hold only plain characters: it is always made
#    under /tmp, whatever TMPDIR says (round 22 L7).
WORK="$(mktemp -d /tmp/cuercode-deploy.XXXXXXXX)"
trap 'rm -rf "${WORK}"' EXIT
if [[ ! "${WORK}" =~ ^/[A-Za-z0-9._/-]+$ ]]; then
    fail "The private working folder (${WORK}) has unexpected characters. Nothing was uploaded."
fi

# -----------------------------------------------------------------------------
# 📦 Stage EXACTLY the files git knows about, as they are in this checkout
#    (round 22 L7). A file git knows about that is missing here means a
#    partial checkout, which must never be mirrored with removal switched on;
#    a file git does not know about (a developer's own test page, say) is
#    never uploaded. The build step's own edit (the build information) is
#    kept, because the content is read from the checkout. Nothing else is
#    rewritten before upload (decision 0084: no minifying).
# -----------------------------------------------------------------------------
REPO="$(pwd)"

# 🧰 git, told this folder is safe (the checkout may belong to another user)
#    and never to take a lock (the checkout may be read-only).
git_here()
{
    git -c safe.directory="${REPO}" -c core.quotePath=false --no-optional-locks "$@"
}

if [[ "$(git_here rev-parse --is-inside-work-tree 2> /dev/null || true)" != "true" ]]; then
    fail "This folder is not a git checkout, so it cannot be shown to be complete. Nothing was uploaded or removed."
fi

if git_here ls-files -t -- web | grep -q '^S '; then
    fail "This is a partial (sparse) checkout: some of web/ is not here. Nothing was uploaded or removed."
fi

MISSING_COUNT=0
MISSING_SOME=""
while IFS= read -r -d '' path; do
    if [[ ! -e "${path}" && ! -L "${path}" ]]; then
        MISSING_COUNT=$((MISSING_COUNT + 1))
        if [[ "${MISSING_COUNT}" -le 5 ]]; then
            MISSING_SOME="${MISSING_SOME} ${path}"
        fi
    fi
done < <(git_here ls-files -z -- web)
if [[ "${MISSING_COUNT}" -ne 0 ]]; then
    fail "${MISSING_COUNT} file(s) git knows about are missing from this checkout, for example:${MISSING_SOME}. A partial checkout is never uploaded. Nothing was uploaded or removed."
fi

# 🔤 Round 24 L2: a file name holding a line break (or any other control
#    character) splits into two lines in the server's listings, which the
#    checks below read line by line, so once uploaded it could stop every
#    later upload. Such a name is refused before anything is sent.
ODD_NAMES="$(git_here ls-files -z -- web | perl -0 -ne 'chomp; if (/[\x00-\x1f\x7f]/) { s/([\x00-\x1f\x7f])/sprintf("\\x%02x", ord($1))/ge; print "$_\n"; }' | head -n 5)"
if [[ -n "${ODD_NAMES}" ]]; then
    fail "The checkout holds file names with a line break or another control character, which are never uploaded: ${ODD_NAMES//$'\n'/, }. Rename them. Nothing was uploaded or removed."
fi

mkdir -p "${WORK}/tree"
if ! git_here ls-files -z -- web | tar --null -T - -cf - | tar -xf - -C "${WORK}/tree"; then
    fail "Could not copy the checkout's files into the staging folder. Nothing was uploaded or removed."
fi
STAGE="${WORK}/tree/web"

# 🔗 Only plain files and folders are uploaded (round 22 M1). A symlink would
#    be uploaded AS a symlink: one pointing at _auth_keys/auth_creds.php would
#    publish live credentials, and one pointing at an open folder would reopen
#    a locked test copy.
SPECIAL="$(cd "${STAGE}" && find . ! -type f ! -type d -print | sed 's#^\./#web/#' | head -n 10)"
if [[ -n "${SPECIAL}" ]]; then
    fail "The checkout holds symlinks or other special files, which are never uploaded: ${SPECIAL//$'\n'/, }. Nothing was uploaded or removed."
fi

# 📁 The old per-branch public folders stay in the repository only.
find "${STAGE}/CueRCode.net" -mindepth 1 -maxdepth 1 -type d -name 'public_html_*' -exec rm -rf {} +

# 📦 An empty or missing code folder must never be mirrored with removal on.
for folder in "${OWNED_FOLDERS[@]}"; do
    if [[ ! -d "${STAGE}/${folder}" ]]; then
        fail "web/${folder} is not in the checkout. Nothing was uploaded or removed."
    fi
    if [[ -z "$(find "${STAGE}/${folder}" -type f ! -name .gitkeep -print -quit)" ]]; then
        fail "web/${folder} holds no files. Nothing was uploaded or removed."
    fi
done

# 🏷️ Round 28 L1 (#210): never upload a program older than e0455dd (#210 P4).
#    Once database upgrade 0042 is applied, every row says which copy of the
#    site wrote it, with 'live' as the column's default; older code does not
#    know the column, so it would treat every test site's emails, codes and
#    reports as live's. Every program from e0455dd on has siteCopyRowTag().
ROW_TAG_FILE="${STAGE}/CueRCode.net/_functions/fn_site_copy_rows.php"
if [[ ! -f "${ROW_TAG_FILE}" ]] || ! grep -q 'function siteCopyRowTag(' "${ROW_TAG_FILE}"; then
    fail "This program is older than e0455dd (#210 P4): it cannot tell which copy of the site wrote each row, so on a database with upgrade 0042 it would treat the test sites' emails, codes and reports as live's. No copy may run code older than that (docs/INSTALL.md, section 1). Nothing was uploaded or removed."
fi

# 🚪 #210 P8: may a test copy's web folder let testers in? Only when the
#    program's testers-only gate can be relied on: the start-up file runs the
#    gate for every page, and the gate closes a copy that cannot tell which
#    copy it is but shows any sign of being a test copy (a broken marker, a
#    test folder name, the lock above), and the API router takes its route
#    from the path the gate judged, never from the visitor's query text
#    (round 29 H1). Otherwise the copy is locked to
#    everyone, as before. (Every web page loading the start-up file is
#    proved by tests/test_site_copy_accounts.php, which must pass before
#    any upload.)
GATE_READY="yes"
if ! grep -q 'siteCopyTesterGate();' "${STAGE}/CueRCode.net/_includes/bootstrap.php" \
    || ! grep -q 'function siteCopyUnknownTestHints(' "${STAGE}/CueRCode.net/_functions/fn_site_copy.php" \
    || ! grep -q 'siteCopyUnknownTestHints() !== \[\]' "${STAGE}/CueRCode.net/_functions/fn_site_copy_accounts.php" \
    || ! grep -q '$route = apiRouteFromRequestUri(' "${STAGE}/CueRCode.net/public_html/api/v1/index.php"; then
    GATE_READY="no"
fi

# 🚪 A test copy stays shut only if no .htaccess below its web folder has an
#    access line of its own (a sub-folder's access lines replace the
#    parent's lock). Round 22 M2: looking for "granting" lines missed
#    "Require method", lines split with a backslash, <RequireAny> blocks and
#    more, so the rule is the other way round: after joining split lines,
#    the ONLY access lines allowed are plain refusals - "Require all denied",
#    and the old Apache 2.2 pair "Order allow,deny" and "Deny from all".
#    Anything else that controls access (Require, Allow, Deny, Order,
#    Satisfy, Auth..., <Require...>, <Limit...>) stops the upload.
#    Round 24 L1 and Info: the lines are read the way Apache reads them -
#    a split line is joined with NOTHING between the parts (so "Requ\" then
#    "ire all granted" is "Require all granted"), any whitespace Apache
#    accepts (tab, vertical tab, form feed, carriage return) separates
#    words, and a byte-order mark at the start of the file is skipped.
# shellcheck disable=SC2016  # an awk program: its $ signs are awk's, not the shell's
HTACCESS_CHECK='
FNR == 1 { held = ""; sub(/^\357\273\277/, "") }
{
    line = $0
    sub(/\r$/, "", line)
    if (held != "") { line = held line; held = "" }
    if (line ~ /\\$/) { held = substr(line, 1, length(line) - 1); next }
    sub(/^[[:space:]]+/, "", line)
    if (line == "" || line ~ /^#/) { next }
    low = tolower(line)
    gsub(/[[:space:]]+/, " ", low)
    sub(/ $/, "", low)
    if (low ~ /^<?\/?(require|requireall|requireany|requirenone|allow|deny|order|satisfy|auth[a-z]*|limit|limitexcept)( |>|$)/) {
        if (low == "require all denied" || low == "deny from all" || low == "order allow,deny") { next }
        print FILENAME ": " line
    }
}
END { if (held != "") { print FILENAME ": a split line runs off the end of the file" } }'
if [[ "${COPY}" != "live" ]]; then
    OPENERS="$(find "${STAGE}/CueRCode.net/public_html" -name .htaccess -type f -exec env LC_ALL=C awk "${HTACCESS_CHECK}" {} + | sed "s#^${STAGE}/#web/#" | head -n 10)"
    if [[ -n "${OPENERS}" ]]; then
        fail "A .htaccess file under web/CueRCode.net/public_html has an access line that is not a plain refusal, so it could let visitors into the locked ${COPY} test copy: ${OPENERS//$'\n'/ | }. Only 'Require all denied' (or 'Order allow,deny' and 'Deny from all') may appear. Nothing was uploaded."
    fi
fi

# 🕰️ Round 22 L1: lftp re-sends a file only when its size or time differs
#    from the server's copy (and keeps the time it sends). A fresh checkout
#    dates every file "now", so every file would be sent every time. Each
#    file git has not seen changed in this checkout is therefore dated by the
#    last commit that changed it. A file changed here (the build information)
#    keeps its own time, so it is always sent. If the
#    history cannot be read, every file keeps its own time and is sent, which
#    is slower but never wrong.
#    Round 24 M1: "the last commit that changed it" is counted along this
#    branch only (--first-parent), with each merge compared with the branch
#    as it was before the merge (--diff-merges=first-parent). Plain
#    "git log" lists no files for a merge, so a file changed only by a merge
#    (a conflict settled in the merge, say) kept its older date and, at the
#    same size, was never sent: the server silently kept the old code. Now
#    the merge dates it, so its time differs from the server's and it is sent.
if git_here diff --name-only HEAD -- web > "${WORK}/changed" 2> /dev/null \
    && git_here log --no-renames --first-parent --diff-merges=first-parent --format='@@when@@%ct' --name-only -- web 2> /dev/null \
        | awk '/^@@when@@/ { when = substr($0, 9); next } NF > 0 && !($0 in seen) { seen[$0] = 1; print when "\t" $0 }' > "${WORK}/times"; then
    perl -e '
        my %changed;
        open(my $c, "<", $ARGV[0]) or exit 0;
        while (my $line = <$c>) { chomp $line; $changed{$line} = 1; }
        close($c);
        open(my $t, "<", $ARGV[1]) or exit 0;
        while (my $line = <$t>) {
            chomp $line;
            my ($when, $path) = split(/\t/, $line, 2);
            next if (!defined $path || $changed{$path});
            my $relative = $path;
            $relative =~ s{^web/}{};
            my $file = $ARGV[2] . "/" . $relative;
            utime($when, $when, $file) if (-f $file && !-l $file);
        }
        close($t);
    ' "${WORK}/changed" "${WORK}/times" "${STAGE}"
else
    echo "Note: the git history could not be read, so every file will be sent."
fi

printf '%s\n' "${KNOWN_HOSTS}" | tr -d '\r' > "${WORK}/known_hosts"

HOST_LOOKUP="${HOST}"
if [[ "${PORT}" != "22" ]]; then
    HOST_LOOKUP="[${HOST}]:${PORT}"
fi
if ! ssh-keygen -F "${HOST_LOOKUP}" -f "${WORK}/known_hosts" > /dev/null 2>&1; then
    fail "SFTP_KNOWN_HOSTS has no entry for the server in SFTP_HOST (and SFTP_PORT). The entry must use exactly the same name (with [name]:port for a port other than 22); see docs/INSTALL.md, section 1. Nothing was uploaded."
fi

# -----------------------------------------------------------------------------
# 🔌 The SSH command lftp uses. StrictHostKeyChecking=yes with our own list and
#    no other means an unknown or changed server is refused; -F /dev/null
#    ignores any SSH settings file on this machine.
# -----------------------------------------------------------------------------
SSH_COMMAND="ssh -a -x -F /dev/null -o StrictHostKeyChecking=yes"
SSH_COMMAND="${SSH_COMMAND} -o UserKnownHostsFile=${WORK}/known_hosts -o GlobalKnownHostsFile=/dev/null"
if [[ "${AUTH}" == "key" ]]; then
    printf '%s\n' "${KEY}" | tr -d '\r' > "${WORK}/deploy_key"
    SSH_COMMAND="${SSH_COMMAND} -i ${WORK}/deploy_key -o IdentitiesOnly=yes -o BatchMode=yes"
    LOGIN_PASSWORD=""
else
    SSH_COMMAND="${SSH_COMMAND} -o PubkeyAuthentication=no -o NumberOfPasswordPrompts=1"
    LOGIN_PASSWORD="${PASSWORD}"
fi
SSH_COMMAND="${SSH_COMMAND} -p ${PORT}"

# 📝 Start an lftp command file: settings, then the connection. cmd:fail-exit
#    stops at the first command that fails, so a failed step fails the run.
write_header()
{
    {
        echo "set cmd:fail-exit yes"
        echo "set net:timeout 20"
        echo "set net:max-retries 3"
        echo "set net:reconnect-interval-base 5"
        echo "set net:reconnect-interval-multiplier 1"
        echo "set sftp:auto-confirm no"
        # 🔁 Round 22 L1: a changed file is written under a temporary name and
        #    then renamed over the old one, so it is never missing or half
        #    written while visitors use the site.
        echo "set xfer:use-temp-file yes"
        # 🧹 Round 24 Info: the temporary name ends in .tmp (lftp's own,
        #    ".in.<name>", kept the file's ending, so a part-written
        #    ".in.page.php" left by an interrupted upload was a PHP file, and
        #    lftp's mirror skips ".in." names, so it was never removed).
        #    The next upload removes any left in the code folders.
        echo "set xfer:temp-file-name .cuercode-partial.*.tmp"
        echo "set sftp:connect-program \"${SSH_COMMAND}\""
        printf 'open -u "%s,%s" sftp://%s:%s\n' "${LOGIN}" "${LOGIN_PASSWORD}" "${HOST}" "${PORT}"
    } > "$1"
}

# 🙈 Remove "user:password@" from any address lftp prints.
hide_login()
{
    sed -E 's#sftp://[^/ ]*@#sftp://#g'
}

# -----------------------------------------------------------------------------
# 🪪 Is this really CueRCode's service folder? Read the owner's marker file.
# -----------------------------------------------------------------------------
write_header "${WORK}/marker.lftp"
{
    echo "get \"${BASE}/${SERVICE_MARKER_NAME}\" -o \"${WORK}/service_marker\""
    echo "bye"
} >> "${WORK}/marker.lftp"
if ! lftp -f "${WORK}/marker.lftp" > "${WORK}/marker.log" 2>&1; then
    hide_login < "${WORK}/marker.log"
    fail "Could not read ${SERVICE_MARKER_NAME} in the folder named by SFTP_SERVICE_PATH. Either the server's identity or the login was refused, or the marker file or folder is not there. Nothing was uploaded or removed."
fi
if ! grep -qx "${SERVICE_MARKER_TEXT}[[:space:]]*" "${WORK}/service_marker" 2> /dev/null; then
    fail "${SERVICE_MARKER_NAME} does not contain the line '${SERVICE_MARKER_TEXT}'. Nothing was uploaded or removed."
fi

# 🖼️ The shared picture folder (decision 0080) must exist: every copy will use it.
write_header "${WORK}/uploads.lftp"
{
    echo "cd \"${BASE}/${SHARED_UPLOADS_NAME}\""
    echo "bye"
} >> "${WORK}/uploads.lftp"
if ! lftp -f "${WORK}/uploads.lftp" > "${WORK}/uploads.log" 2>&1; then
    hide_login < "${WORK}/uploads.log"
    fail "The shared picture folder ${SHARED_UPLOADS_NAME} is not in the service folder (decision 0080). Create it (docs/INSTALL.md, section 1). Nothing was uploaded or removed."
fi

TARGET="${BASE}/${COPY}"

# -----------------------------------------------------------------------------
# 🔗 Round 22 M3: the copy folder must really be this copy's own. If it is a
#    symlink, holds a symlink, or its .cuercode-copy names another copy, an
#    upload could write into ANOTHER copy (an alpha push overwriting live).
# -----------------------------------------------------------------------------
# 📃 One line per entry in lftp's long listing; the path is the last field
#    for a folder ("<path>/") or a file, and "<path> -> <target>" for a link.
#    Depth 2 is the service folder and what is directly inside it (lftp
#    counts the folder itself as depth 1; found by the Docker test).
write_header "${WORK}/top.lftp"
{
    echo "find -l --maxdepth=2 \"${BASE}\""
    echo "bye"
} >> "${WORK}/top.lftp"
if ! lftp -f "${WORK}/top.lftp" > "${WORK}/top.log" 2>&1; then
    hide_login < "${WORK}/top.log"
    fail "Could not list the service folder. Nothing was uploaded or removed."
fi
# 🔗 Round 24 M4: the service folder itself must be listed as a real folder.
#    If it is a symlink, lftp lists only the link and nothing inside it, so
#    the copy folder would go unseen and its checks below would be skipped,
#    while the upload itself goes through the link (and through any symlink
#    inside it, such as an alpha folder pointing at live).
BASE_STATE="$(awk -v p="${BASE}" '
    $1 ~ /^l/ && index($0, " " p " -> ") > 0 { print "link"; exit }
    $1 ~ /^d/ && $NF == p "/" { print "folder"; exit }
' "${WORK}/top.log")"
case "${BASE_STATE}" in
    folder) ;;
    link) fail "The folder named by SFTP_SERVICE_PATH is a symlink on the server. An upload through it could write into another copy. Give the real folder's path. Nothing was uploaded or removed." ;;
    *) fail "The folder named by SFTP_SERVICE_PATH did not appear as a folder in the server's own listing, so the copy folders cannot be checked. Nothing was uploaded or removed." ;;
esac

TARGET_STATE="$(awk -v p="${TARGET}" '
    $1 ~ /^l/ && index($0, " " p " -> ") > 0 { print "link"; exit }
    $1 ~ /^d/ && $NF == p "/" { print "folder"; exit }
    $NF == p { print "other"; exit }
' "${WORK}/top.log")"
case "${TARGET_STATE}" in
    link)  fail "The ${COPY} copy folder on the server is a symlink. An upload through it could write into another copy. Replace it with a real folder. Nothing was uploaded or removed." ;;
    other) fail "The ${COPY} copy's name on the server is taken by something that is not a folder. Nothing was uploaded or removed." ;;
esac

# 🔍 Round 24 M4: "not in the listing" counts as "not there" only when the
#    server itself says there is no such file. Anything else (it is there
#    after all, or the answer was some other error) stops the run, because
#    an unseen copy folder would skip every check above and below.
if [[ -z "${TARGET_STATE}" ]]; then
    write_header "${WORK}/absent.lftp"
    {
        echo "cls -ld \"${TARGET}\""
        echo "bye"
    } >> "${WORK}/absent.lftp"
    if LC_ALL=C lftp -f "${WORK}/absent.lftp" > "${WORK}/absent.log" 2>&1; then
        fail "The ${COPY} copy folder is on the server but did not appear in the listing of the service folder, so it cannot be checked. Nothing was uploaded or removed."
    elif ! grep -q 'No such file' "${WORK}/absent.log"; then
        hide_login < "${WORK}/absent.log"
        fail "Could not tell whether the ${COPY} copy folder is on the server (see the message above). Nothing was uploaded or removed."
    fi
fi

if [[ "${TARGET_STATE}" == "folder" ]]; then
    # 🏷️ The folder's marker must name this copy (no marker: a folder the
    #    owner made and nothing has been uploaded to yet).
    write_header "${WORK}/copymark.lftp"
    {
        echo "get \"${TARGET}/${COPY_MARKER_NAME}\" -o \"${WORK}/server_copy_marker\""
        echo "bye"
    } >> "${WORK}/copymark.lftp"
    if LC_ALL=C lftp -f "${WORK}/copymark.lftp" > "${WORK}/copymark.log" 2>&1; then
        SERVER_COPY="$(head -n 1 "${WORK}/server_copy_marker" | tr -d '[:space:]')"
        if [[ "${SERVER_COPY}" != "${COPY}" ]]; then
            fail "The ${COPY} copy folder on the server holds a ${COPY_MARKER_NAME} that does not say '${COPY}', so it may belong to another copy. Nothing was uploaded or removed."
        fi
    elif ! grep -q 'No such file' "${WORK}/copymark.log"; then
        hide_login < "${WORK}/copymark.log"
        fail "Could not read the ${COPY} copy's ${COPY_MARKER_NAME} (see the message above). Nothing was uploaded or removed."
    fi

    # 🔍 No symlink anywhere inside the copy (lftp's find does not follow them).
    write_header "${WORK}/tree.lftp"
    {
        echo "find -l \"${TARGET}\""
        echo "bye"
    } >> "${WORK}/tree.lftp"
    if ! lftp -f "${WORK}/tree.lftp" > "${WORK}/tree.log" 2>&1; then
        hide_login < "${WORK}/tree.log"
        fail "Could not list the ${COPY} copy folder on the server. Nothing was uploaded or removed."
    fi
    LINKS="$(awk '$1 ~ /^l/ { sub(/ -> .*$/, ""); print $NF }' "${WORK}/tree.log" | head -n 10)"
    if [[ -n "${LINKS}" ]]; then
        fail "The ${COPY} copy folder on the server holds symlinks, which an upload could follow into another copy: ${LINKS//$'\n'/, }. Remove them (the shared _uploads folder is found by the site itself, decision 0080). Nothing was uploaded or removed."
    fi
fi

# -----------------------------------------------------------------------------
# 🧰 Installer (decision 0082): only alpha, and only until alpha is installed.
#    Only the server saying "No such file" for BOTH lock places (the current
#    one, and the older one inside install/) counts as "not installed"; any
#    other failure stops the run, because guessing could put the installer
#    back.
# -----------------------------------------------------------------------------
INSTALLER="no"
if [[ "${COPY}" == "alpha" ]]; then
    INSTALLER="yes"
    for lock in "_auth_keys/.installed.lock" "public_html/install/.installed.lock"; do
        write_header "${WORK}/installed.lftp"
        {
            echo "get \"${TARGET}/CueRCode.net/${lock}\" -o \"${WORK}/installed\""
            echo "bye"
        } >> "${WORK}/installed.lftp"
        if LC_ALL=C lftp -f "${WORK}/installed.lftp" > "${WORK}/installed.log" 2>&1; then
            INSTALLER="no"
        elif ! grep -q 'No such file' "${WORK}/installed.log"; then
            hide_login < "${WORK}/installed.log"
            fail "Could not tell whether the alpha copy is already installed (see the message above). Nothing was uploaded or removed."
        fi
    done
fi

# -----------------------------------------------------------------------------
# 🏗️ Finish the staging folder (the checkout is left as it is).
# -----------------------------------------------------------------------------
if [[ "${INSTALLER}" != "yes" ]]; then
    # 🧹 No installer: leaving it out of the source makes the removal step
    #    below delete any installer folder on the server.
    rm -rf "${STAGE}/CueRCode.net/public_html/install"
fi

LOCK="none"
# 🔒 Round 30 L3: the web folder's .htaccess, which holds a test copy's lock.
#    On a test copy the copying steps below leave it alone (WEB_LOCK_PATTERN,
#    matched from web/ in step 1 and from inside public_html in step 2):
#    the CLOSED lock is written first, before any program file changes, and
#    the final lock last, after every program file is in place. Before, the
#    lock arrived somewhere in the middle, so a program without the
#    testers-only gate could be served for a while under the testers lock
#    left by the previous upload. If an upload stops half-way, the copy
#    stays closed to everyone.
WEB_LOCK_FILE="CueRCode.net/public_html/.htaccess"
WEB_LOCK_PATTERN='^CueRCode\.net/public_html/\.htaccess$'
WEB_LOCK_PATTERN_INSIDE='^\.htaccess$'
if [[ "${COPY}" != "live" ]]; then
    # 🔒 Lock the test copy and keep it out of search engines: testers only
    #    when the gate can be relied on and no installer is uploaded,
    #    otherwise closed to everyone.
    LOCK="closed"
    LOCK_TEXT="${TEST_COPY_LOCK_CLOSED}"
    if [[ "${GATE_READY}" == "yes" && "${INSTALLER}" != "yes" ]]; then
        LOCK="testers"
        LOCK_TEXT="${TEST_COPY_LOCK_TESTERS}"
    fi
    {
        printf '%s\n' "${LOCK_TEXT}"
        cat "web/CueRCode.net/public_html/.htaccess"
    } > "${STAGE}/${WEB_LOCK_FILE}"
    # 🔒 Round 30 L3: the closed lock written before anything else.
    {
        printf '%s\n' "${TEST_COPY_LOCK_CLOSED}"
        cat "web/CueRCode.net/public_html/.htaccess"
    } > "${WORK}/closed_htaccess"
    printf '%s\n' "# CueRCode ${COPY} test copy - not for search engines" "User-agent: *" "Disallow: /" > "${STAGE}/CueRCode.net/public_html/robots.txt"
    rm -f "${STAGE}/CueRCode.net/public_html/sitemap.xml"
fi

# 🔓 lftp gives each uploaded file the permissions it has here, and the staging
#    copy was made while new files were private (umask 077). The web server
#    must be able to read every uploaded file and folder, so: folders 755,
#    files 644 (or 755 where the repository marks them executable). Found by
#    the Docker test: without this, Apache answered 403 on the live copy.
chmod -R u=rwX,go=rX "${STAGE}"

# 📄 The copy marker: written before any code, so new code never runs without it.
printf '%s\n' "${COPY}" > "${WORK}/copy_marker"
chmod 644 "${WORK}/copy_marker"
if [[ -f "${WORK}/closed_htaccess" ]]; then
    chmod 644 "${WORK}/closed_htaccess"
fi

EXCLUDE_FLAGS=""
for pattern in "${EXCLUDES[@]}"; do
    # Single quotes: lftp reads an unquoted "|" as a pipe.
    EXCLUDE_FLAGS="${EXCLUDE_FLAGS} --exclude '${pattern}'"
done
for pattern in "${INCLUDES[@]}"; do
    EXCLUDE_FLAGS="${EXCLUDE_FLAGS} --include '${pattern}'"
done

# 🔒 Round 30 L3: on a test copy the copying steps leave the web folder's
#    .htaccess alone (it is written first and last, below). The patterns go
#    after EXCLUDE_FLAGS, whose last entries are INCLUDES: lftp keeps the
#    last rule that matches.
STEP1_LOCK_FLAG=""
WEB_LOCK_FLAG=""
if [[ "${COPY}" != "live" ]]; then
    STEP1_LOCK_FLAG=" --exclude '${WEB_LOCK_PATTERN}'"
    WEB_LOCK_FLAG=" --exclude '${WEB_LOCK_PATTERN_INSIDE}'"
fi

write_header "${WORK}/deploy.lftp"
{
    if [[ -z "${DRY}" ]]; then
        echo "mkdir -p -f \"${TARGET}\""
        echo "put \"${WORK}/copy_marker\" -o \"${TARGET}/${COPY_MARKER_NAME}\""
    fi

    # 🔒 Round 30 L3: a test copy is closed to everyone before any program
    #    file changes (a real upload only; live and dry runs are unchanged).
    if [[ "${COPY}" != "live" && -z "${DRY}" ]]; then
        echo "mkdir -p -f \"${TARGET}/CueRCode.net/public_html\""
        echo "put \"${WORK}/closed_htaccess\" -o \"${TARGET}/${WEB_LOCK_FILE}\""
    fi

    # Step 1: add and update everything. Removes nothing.
    echo "mirror --reverse --verbose ${DRY} --no-empty-dirs ${EXCLUDE_FLAGS}${STEP1_LOCK_FLAG} \"${STAGE}/\" \"${TARGET}\""

    # Step 2: in the code folders only, remove what the repository no longer has.
    for folder in "${OWNED_FOLDERS[@]}"; do
        FOLDER_LOCK_FLAG=""
        if [[ "${folder}" == "CueRCode.net/public_html" ]]; then
            FOLDER_LOCK_FLAG="${WEB_LOCK_FLAG}"
        fi
        echo "mirror --reverse --delete --verbose ${DRY} --no-empty-dirs ${EXCLUDE_FLAGS}${FOLDER_LOCK_FLAG} \"${STAGE}/${folder}/\" \"${TARGET}/${folder}\""
    done

    # 🔒 Round 30 L3: the final lock (testers only, or closed), last of all.
    if [[ "${COPY}" != "live" && -z "${DRY}" ]]; then
        echo "put \"${STAGE}/${WEB_LOCK_FILE}\" -o \"${TARGET}/${WEB_LOCK_FILE}\""
    fi

    echo "bye"
} >> "${WORK}/deploy.lftp"

echo "Copy on the server: ${COPY}"
if [[ -n "${DRY}" ]]; then
    echo "DRY RUN: nothing will be uploaded or removed. A real run also writes ${COPY}/${COPY_MARKER_NAME} containing '${COPY}'."
fi
if [[ "${LOCK}" == "testers" ]]; then
    echo "Test copy: open to testers only (Global Admins and people ticked for ${COPY}); other files refused; marked noindex."
elif [[ "${LOCK}" == "closed" ]]; then
    if [[ "${INSTALLER}" == "yes" ]]; then
        echo "Test copy: locked to everyone while the installer is uploaded; marked noindex."
    else
        echo "Test copy: locked to everyone, because this program's testers-only gate cannot be relied on; marked noindex."
    fi
fi
if [[ "${LOCK}" != "none" ]]; then
    if [[ -n "${DRY}" ]]; then
        echo "Test copy lock: a real run closes the copy to everyone before any program file changes, and writes the final lock last (it is not in the list below)."
    else
        echo "Test copy lock: closed to everyone before any program file changes; the final lock is written last."
    fi
fi
if [[ "${INSTALLER}" == "yes" ]]; then
    echo "Installer: included (alpha is not installed yet; decision 0082)."
else
    echo "Installer: left out, and removed from the server if it is there."
fi

if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
    {
        echo "copy=${COPY}"
        echo "auth=${AUTH}"
        if [[ -n "${DRY}" ]]; then
            echo "dry=yes"
        else
            echo "dry=no"
        fi
        echo "installer=${INSTALLER}"
        echo "lock=${LOCK}"
    } >> "${GITHUB_OUTPUT}"
fi

# 📤 From here on, new files on the server must be readable by the web server
#    (folders 755, files 644). The command files above stay private.
umask 022

if lftp -f "${WORK}/deploy.lftp" 2>&1 | hide_login | tee "${WORK}/deploy.log"; then
    STATUS=0
else
    STATUS=$?
fi

echo ""
# 🧾 Round 22 L2: changed files are now replaced by renaming, so this list
#    holds only real removals (and, in a dry run, what would be removed).
echo "===== REMOVALS (lines of the log above that remove something) ====="
REMOVALS="$(grep -cE '^(rm|rmdir) |^Removing old ' "${WORK}/deploy.log" || true)"
if [[ "${REMOVALS}" -eq 0 ]]; then
    echo "(no removal lines found)"
else
    grep -E '^(rm|rmdir) |^Removing old ' "${WORK}/deploy.log"
    echo "(${REMOVALS} removal line(s))"
fi
echo "===== END OF REMOVALS ====="

if [[ "${STATUS}" -ne 0 ]]; then
    fail "The upload stopped with an error (lftp exit status ${STATUS}). The ${COPY} copy on the server may be only partly updated."
fi
