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
#   * Leave a test copy open: alpha, beta and rc are locked to everyone (deny
#     all) and marked "noindex", until testers are let in by a tick on their
#     account (decision 0077, a later package).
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
)

# ✅ Exceptions to EXCLUDES (lftp: the last match wins, so they come after).
INCLUDES=(
    '(^|/)_uploads/\.htaccess$'
    '(^|/)_backups/\.htaccess$'
)

# 🔒 The block put at the top of a test copy's public_html/.htaccess: nobody
#    gets in (decisions 0073 and 0077: only named testers, by a tick on their
#    account, which is a later package; until then, nobody) and nothing is
#    indexed. Sub-folder .htaccess files may not grant access (checked below).
TEST_COPY_LOCK='# =============================================================================
# 🔒 TEST COPY LOCK (#210) - written by tools/deploy/sftp-deploy.sh, not in git
# =============================================================================
# This is a test copy of CueRCode. It shares the live database, so it is closed
# to everyone until testers are let in by a tick on their account (decisions
# 0073 and 0077). Every upload writes this block again.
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

# -----------------------------------------------------------------------------
# 📦 The source must be complete before anything is sent: an empty or missing
#    code folder must never be mirrored with removal switched on.
# -----------------------------------------------------------------------------
for folder in "${OWNED_FOLDERS[@]}"; do
    if [[ ! -d "web/${folder}" ]]; then
        fail "web/${folder} is not in the checkout. Nothing was uploaded or removed."
    fi
    if [[ -z "$(find "web/${folder}" -type f ! -name .gitkeep -print -quit)" ]]; then
        fail "web/${folder} holds no files. Nothing was uploaded or removed."
    fi
done

# 🚪 A test copy stays shut only if no folder below the web folder grants
#    access again (a sub-folder's own "Require" lines replace the parent's).
#    Only lines that are not comments count.
if [[ "${COPY}" != "live" ]]; then
    GRANTS="$(find "web/CueRCode.net/public_html" -name .htaccess -type f -exec grep -lEi '^[[:space:]]*(Require[[:space:]]+(all[[:space:]]+granted|valid-user|user|group|ip|host|env|expr)|Allow[[:space:]]+from|Satisfy[[:space:]]+any)' {} + || true)"
    if [[ -n "${GRANTS}" ]]; then
        fail "A .htaccess file under web/CueRCode.net/public_html lets visitors in, which would reopen the locked ${COPY} test copy: ${GRANTS//$'\n'/, }. Nothing was uploaded."
    fi
fi

for tool in lftp ssh ssh-keygen; do
    if ! command -v "${tool}" > /dev/null 2>&1; then
        fail "The program ${tool} is not installed here. Nothing was uploaded."
    fi
done

WORK="$(mktemp -d)"
trap 'rm -rf "${WORK}"' EXIT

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
# 🧰 Installer (decision 0082): only alpha, and only until alpha is installed.
#    Only the server saying "No such file" counts as "not installed"; any other
#    failure stops the run, because guessing could put the installer back.
# -----------------------------------------------------------------------------
INSTALLER="no"
if [[ "${COPY}" == "alpha" ]]; then
    write_header "${WORK}/installed.lftp"
    {
        echo "get \"${TARGET}/CueRCode.net/_auth_keys/.installed.lock\" -o \"${WORK}/installed\""
        echo "bye"
    } >> "${WORK}/installed.lftp"
    if LC_ALL=C lftp -f "${WORK}/installed.lftp" > "${WORK}/installed.log" 2>&1; then
        INSTALLER="no"
    elif grep -q 'No such file' "${WORK}/installed.log"; then
        INSTALLER="yes"
    else
        hide_login < "${WORK}/installed.log"
        fail "Could not tell whether the alpha copy is already installed (see the message above). Nothing was uploaded or removed."
    fi
fi

# -----------------------------------------------------------------------------
# 🏗️ Build what is uploaded, in a private staging folder (the checkout is left
#    as it is).
# -----------------------------------------------------------------------------
STAGE="${WORK}/stage"
mkdir -p "${STAGE}"
cp -R "web/." "${STAGE}/"

# 📁 The old per-branch public folders stay in the repository only.
find "${STAGE}/CueRCode.net" -mindepth 1 -maxdepth 1 -type d -name 'public_html_*' -exec rm -rf {} +

if [[ "${INSTALLER}" != "yes" ]]; then
    # 🧹 No installer: leaving it out of the source makes the removal step
    #    below delete any installer folder on the server.
    rm -rf "${STAGE}/CueRCode.net/public_html/install"
fi

if [[ "${COPY}" != "live" ]]; then
    # 🔒 Lock the test copy and keep it out of search engines.
    {
        printf '%s\n' "${TEST_COPY_LOCK}"
        cat "web/CueRCode.net/public_html/.htaccess"
    } > "${STAGE}/CueRCode.net/public_html/.htaccess"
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

EXCLUDE_FLAGS=""
for pattern in "${EXCLUDES[@]}"; do
    # Single quotes: lftp reads an unquoted "|" as a pipe.
    EXCLUDE_FLAGS="${EXCLUDE_FLAGS} --exclude '${pattern}'"
done
for pattern in "${INCLUDES[@]}"; do
    EXCLUDE_FLAGS="${EXCLUDE_FLAGS} --include '${pattern}'"
done

write_header "${WORK}/deploy.lftp"
{
    if [[ -z "${DRY}" ]]; then
        echo "mkdir -p -f \"${TARGET}\""
        echo "put \"${WORK}/copy_marker\" -o \"${TARGET}/${COPY_MARKER_NAME}\""
    fi

    # Step 1: add and update everything. Removes nothing.
    echo "mirror --reverse --verbose ${DRY} --no-empty-dirs ${EXCLUDE_FLAGS} \"${STAGE}/\" \"${TARGET}\""

    # Step 2: in the code folders only, remove what the repository no longer has.
    for folder in "${OWNED_FOLDERS[@]}"; do
        echo "mirror --reverse --delete --verbose ${DRY} --no-empty-dirs ${EXCLUDE_FLAGS} \"${STAGE}/${folder}/\" \"${TARGET}/${folder}\""
    done

    echo "bye"
} >> "${WORK}/deploy.lftp"

echo "Copy on the server: ${COPY}"
if [[ -n "${DRY}" ]]; then
    echo "DRY RUN: nothing will be uploaded or removed. A real run also writes ${COPY}/${COPY_MARKER_NAME} containing '${COPY}'."
fi
if [[ "${COPY}" != "live" ]]; then
    echo "Test copy: its web folder is locked to everyone and marked noindex."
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
echo "===== REMOVALS (lines of the log above that remove something) ====="
if ! grep -E '^(rm|rmdir) |^Removing old ' "${WORK}/deploy.log"; then
    echo "(no removal lines found)"
fi
echo "===== END OF REMOVALS ====="

if [[ "${STATUS}" -ne 0 ]]; then
    fail "The upload stopped with an error (lftp exit status ${STATUS}). The ${COPY} copy on the server may be only partly updated."
fi
