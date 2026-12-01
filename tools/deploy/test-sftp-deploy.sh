#!/usr/bin/env bash
# =============================================================================
# 🧪 CueRCode - prove tools/deploy/sftp-deploy.sh against a throwaway SFTP server
# =============================================================================
# Path: tools/deploy/test-sftp-deploy.sh
#
# Needs Docker. Starts four containers and one network and one volume, all
# named with a fresh tag (cuer210-<time>-<random>), and removes ONLY those when
# it ends, however it ends:
#   - an SFTP server (debian:bookworm + openssh-server) holding a pretend
#     service folder /home/deployer/svc;
#   - a client (ubuntu:24.04 + lftp) that runs the real script, with this
#     repository mounted read-only;
#   - a web server (php:8.4-apache: real Apache with PHP) reading the same
#     files, with one address per copy (live.test, alpha.test, beta.test,
#     rc.test), to show who gets into the test copies (#210 P8);
#   - a database (mysql:8.4, held in memory, binary logs off) that every
#     copy shares, as on the server (decision 0072).
# Nothing real is contacted and no real secret is used: the SSH key, the host
# keys and the password are made here and thrown away.
#
# It proves: wrong settings stop the run before anything is written; a dry
# run uploads nothing; server-owned files (credentials, installer lock,
# pictures, backups, logs, certificates, password files, the shared picture
# folder) survive; stale code is removed only from the code folders; an empty
# source folder is never mirrored; the installer reaches alpha only until it
# is installed; the test copies are locked and the live copy is not; password
# sign-in works too. Round 22 (#210): symlinks are never uploaded (M1); a
# .htaccess access line other than a plain refusal stops a test-copy upload
# (M2); a copy folder that is a symlink, holds one, or is marked for another
# copy is never written to (M3); a partial checkout, or a folder that is not a
# git checkout, is refused and untracked files are never sent (L7); unchanged
# files are not sent again and changed ones are replaced, never removed first
# (L1, L2); server-only check files in public_html survive (L8). Round 24
# (#214): a file changed only by a merge is sent (M1); a service folder that
# is a symlink is never written through (M4); split words, unusual whitespace
# and a byte-order mark cannot hide an access line, and real Apache reads
# those lines the same way (L1, Info); a file name with a line break is
# refused (L2); part-written files left in the code folders are removed (Info).
# #210 P8: a test copy is locked to everyone while the installer is there or
# when the program's testers-only gate cannot be relied on, and otherwise
# admits testers only: real Apache with PHP lets in a Global Admin and the
# tester ticked for that copy, refuses everyone else (only the sign-in pages
# answer), refuses other files, listings, the installer and stray server
# files, and closes a copy whose marker is broken, or which was renamed
# without one, to everyone; live is unchanged, even with a broken marker.
# Round 30 (#210), with Apache's MultiViews ON (as some hosts have it): a
# folder named live keeps its pages whatever its marker or credentials say
# (M1); a file is never served by its name without its ending (M2); the gate
# judges the owner of an X-API-Key header as well as the person signed in
# (L1); a test copy is closed before its program changes and gets its final
# lock last (L3, section K); a test site without human-check keys says only
# Global Admins can sign in (L4); its API documentation works for testers
# (L5).
#
# Run from anywhere:  bash tools/deploy/test-sftp-deploy.sh
# Exit code 0 = every check passed.
#
# @copyright 2025-2026 MWBM Partners Ltd. All rights reserved.
# @see       tools/deploy/sftp-deploy.sh
# =============================================================================

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TAG="cuer210-$(date +%s)-${RANDOM}"
NET="${TAG}-net"
VOL="${TAG}-home"
SFTPC="${TAG}-sftp"
CLIENT="${TAG}-client"
WEBC="${TAG}-web"
DBC="${TAG}-db"
SVC="/home/deployer/svc"

PASSED=0
FAILED=0

# 🧹 Remove only what this run made.
cleanup()
{
    docker rm -f "${SFTPC}" "${CLIENT}" "${WEBC}" "${DBC}" > /dev/null 2>&1 || true
    docker network rm "${NET}" > /dev/null 2>&1 || true
    docker volume rm "${VOL}" > /dev/null 2>&1 || true
}
trap cleanup EXIT

check()
{
    # check "what is proved" <command...>
    local label="$1"
    shift
    if "$@"; then
        echo "  PASS  ${label}"
        PASSED=$((PASSED + 1))
    else
        echo "  FAIL  ${label}"
        FAILED=$((FAILED + 1))
    fi
}

# 🖥️ Run a command on the SFTP server as root.
on_server()
{
    docker exec "${SFTPC}" bash -c "$1"
}

# 🚀 Run the real upload script in the client. Arguments: ref, event, dry box,
#    then extra "NAME=value" settings that replace the defaults.
LAST_EXIT=0
LAST_OUT=""
run_deploy()
{
    local ref="$1" event="$2" dry="$3"
    shift 3
    local -a envs=(
        -e "DEPLOY_REF=${ref}"
        -e "DEPLOY_EVENT=${event}"
        -e "DEPLOY_DRY_INPUT=${dry}"
        -e "SFTP_HOST=sftp"
        -e "SFTP_PORT=22"
        -e "SFTP_USER=deployer"
        -e "SFTP_SERVICE_PATH=${SVC}"
    )
    local repo="/repo"
    local item
    for item in "$@"; do
        if [[ "${item}" == REPO=* ]]; then
            repo="${item#REPO=}"
        else
            envs+=(-e "${item}")
        fi
    done
    set +e
    LAST_OUT="$(docker exec "${envs[@]}" "${CLIENT}" bash -c 'export SFTP_KEY="${SFTP_KEY-$(cat /root/deploykey)}"; export SFTP_KNOWN_HOSTS="${SFTP_KNOWN_HOSTS-$(cat /root/known_hosts)}"; bash '"${repo}"'/tools/deploy/sftp-deploy.sh' 2>&1)"
    LAST_EXIT=$?
    set -e
}

out_has()
{
    grep -qF -- "$1" <<< "${LAST_OUT}"
}

out_lacks()
{
    ! grep -qF -- "$1" <<< "${LAST_OUT}"
}

exists()
{
    on_server "test -e '$1'"
}

missing()
{
    on_server "test ! -e '$1'"
}

content_is()
{
    [[ "$(on_server "cat '$1'")" == "$2" ]]
}

# 🧪 A throwaway git repository in the client, /tmp/<name>: web/ and tools/
#    copied from this one, then the command in $2 run inside it before the
#    commit and the one in $3 after it (so $3 can leave the checkout
#    different from the commit).
make_repo()
{
    docker exec "${CLIENT}" bash -c "set -e; rm -rf '/tmp/$1'; mkdir -p '/tmp/$1'; cp -R /repo/web /repo/tools '/tmp/$1/'; cd '/tmp/$1'; ${2:-true}; git init -q; git add -A; git commit -q -m snapshot; ${3:-true}"
}

echo "== Setting up ${TAG} (Docker) =="
docker network create "${NET}" > /dev/null
docker volume create "${VOL}" > /dev/null

# 💻 The client: lftp, ssh, and a throwaway key pair.
#    Its /tmp is held in memory (the throwaway repositories and the script's
#    staging folder live there).
docker run -d --name "${CLIENT}" --network "${NET}" --memory 2g --tmpfs /tmp:size=1500m -v "${ROOT}:/repo:ro" ubuntu:24.04 sleep infinity > /dev/null
docker exec "${CLIENT}" bash -c 'export DEBIAN_FRONTEND=noninteractive; apt-get update -qq > /dev/null && apt-get install -y -qq lftp openssh-client curl git > /dev/null && ssh-keygen -q -t ed25519 -N "" -f /root/deploykey && ssh-keygen -q -t ed25519 -N "" -f /root/otherkey && git config --global user.email harness@example.invalid && git config --global user.name Harness && git config --global init.defaultBranch trunk'
PUBKEY="$(docker exec "${CLIENT}" cat /root/deploykey.pub)"

# 🗄️ The SFTP server, with the user's home on the shared volume.
docker run -d --name "${SFTPC}" --network "${NET}" --network-alias sftp -v "${VOL}:/home/deployer" debian:bookworm sleep infinity > /dev/null
docker exec -e "PUBKEY=${PUBKEY}" "${SFTPC}" bash -c '
    set -e
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq > /dev/null && apt-get install -y -qq openssh-server > /dev/null
    useradd -M -d /home/deployer -s /bin/bash -u 1000 deployer
    echo "deployer:Pw-throwaway-210" | chpasswd
    mkdir -p /home/deployer/.ssh /run/sshd
    printf "%s\n" "${PUBKEY}" > /home/deployer/.ssh/authorized_keys
    chown -R deployer:deployer /home/deployer
    chmod 755 /home/deployer
    chmod 700 /home/deployer/.ssh
    chmod 600 /home/deployer/.ssh/authorized_keys
    chown root:root /run/sshd && chmod 755 /run/sshd
    ssh-keygen -A > /dev/null
    printf "PasswordAuthentication yes\n" > /etc/ssh/sshd_config.d/test.conf
    /usr/sbin/sshd
'
docker exec "${CLIENT}" bash -c 'for i in $(seq 1 20); do ssh-keyscan -t ed25519 sftp > /root/known_hosts 2> /dev/null && [ -s /root/known_hosts ] && exit 0; sleep 1; done; exit 1'
# 🎭 An impostor's identity for the same name (a key the server does not have).
docker exec "${CLIENT}" bash -c 'printf "sftp %s\n" "$(cut -d" " -f1,2 /root/otherkey.pub)" > /root/wrong_known_hosts'

# 🗄️ The database every copy shares (in memory, no binary logs).
docker run -d --name "${DBC}" --network "${NET}" --network-alias db --tmpfs /var/lib/mysql:rw,size=1g -e MYSQL_ALLOW_EMPTY_PASSWORD=yes mysql:8.4 --skip-log-bin > /dev/null

# 🌐 The web server: real Apache with PHP, reading the uploaded files and
#    obeying their .htaccess files. /site/... shows the service folder as
#    plain files; each <copy>.test address is that copy's own web folder,
#    as each real address is on the server (docs/INSTALL.md, section 1).
docker run -d --name "${WEBC}" --network "${NET}" --network-alias web -v "${VOL}:/srv/home:ro" -v "${ROOT}:/repo:ro" php:8.4-apache > /dev/null
docker exec "${WEBC}" bash -c '
    set -e
    docker-php-ext-install mysqli > /dev/null 2>&1
    a2enmod rewrite headers negotiation > /dev/null
    # 🗂️ Round 30 M2: MultiViews ON, as some hosts have it. Apache then
    #    answers "/members-export" with members-export.csv, a file the
    #    testers-only lock must still refuse.
    {
        printf "%s\n" "<Directory /srv/home>" "    AllowOverride All" "    Options +MultiViews" "    Require all granted" "</Directory>" "Alias /site /srv/home/svc"
        for copy in live alpha beta rc; do
            printf "%s\n" "<VirtualHost *:80>" "    ServerName ${copy}.test" "    DocumentRoot /srv/home/svc/${copy}/CueRCode.net/public_html" "</VirtualHost>"
        done
        printf "%s\n" "<VirtualHost *:80>" "    ServerName renamed.test" "    DocumentRoot /srv/home/svc/alpha-renamed/CueRCode.net/public_html" "</VirtualHost>"
    } > /etc/apache2/sites-enabled/zz-cuercode.conf
    apachectl -k graceful
'
# ⏳ Round 29 Info: wait until the web server answers (it restarts above),
#    so the first request in section G never meets a server still starting.
docker exec "${CLIENT}" bash -c 'for i in $(seq 1 60); do curl -s -o /dev/null http://web/ && exit 0; sleep 1; done; exit 1' || true

echo ""
echo "== A. Wrong settings stop the run before anything is written =="
on_server "mkdir -p '${SVC}' && chown deployer:deployer '${SVC}'"
run_deploy refs/heads/main push ""
check "no service marker: stopped (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -ne 0 ]
check "...and says the marker could not be read" out_has "Could not read .cuercode-service-folder"
on_server "printf 'something-else\n' > '${SVC}/.cuercode-service-folder'"
run_deploy refs/heads/main push ""
check "wrong marker text: stopped" [ "${LAST_EXIT}" -ne 0 ]
check "...and says so" out_has "does not contain the line 'cuercode-service-folder'"
on_server "printf 'cuercode-service-folder\n' > '${SVC}/.cuercode-service-folder'"
run_deploy refs/heads/main push ""
check "no shared _uploads folder: stopped" [ "${LAST_EXIT}" -ne 0 ]
check "...and names decision 0080" out_has "shared picture folder _uploads"
on_server "mkdir -p '${SVC}/_uploads' && printf 'shared picture\n' > '${SVC}/_uploads/shared.png' && printf 'tester:hash\n' > '${SVC}/.htpasswd-test' && chown -R deployer:deployer '${SVC}'"
run_deploy refs/heads/main push "" "SFTP_KNOWN_HOSTS=$(docker exec "${CLIENT}" cat /root/wrong_known_hosts)"
check "an impostor's host key: refused" [ "${LAST_EXIT}" -ne 0 ]
run_deploy refs/heads/main push "" "SFTP_KNOWN_HOSTS="
check "no pinned host key: refused" [ "${LAST_EXIT}" -ne 0 ]
check "...and says SFTP_KNOWN_HOSTS is missing" out_has "SFTP_KNOWN_HOSTS is missing"
run_deploy refs/heads/main push "" "SFTP_SERVICE_PATH=/home/deployer"
check "a whole home folder as the service path: refused" out_has "whole home folder"
run_deploy refs/heads/main push "" "SFTP_SERVICE_PATH=home/deployer/svc"
check "a relative service path: refused" out_has "is not a full folder path"
run_deploy refs/heads/main push "" "SFTP_SERVICE_PATH=/home/deployer/svc/../.."
check "a service path with '..': refused" [ "${LAST_EXIT}" -ne 0 ]
run_deploy refs/heads/main push "" "SFTP_PORT=99999"
check "a port that is not a port: refused" out_has "SFTP_PORT is not a port number"
run_deploy refs/heads/feature push ""
check "another branch: refused, nothing falls back to live" out_has "No copy on the server belongs to"
run_deploy refs/heads/release-candidate push ""
check "release-candidate on a push: refused (manual only)" out_has "manual run only"
run_deploy refs/heads/main schedule ""
check "an unexpected event: refused" out_has "Unexpected event"
check "after all of that, no copy folder exists on the server" missing "${SVC}/live"

echo ""
echo "== B. A manual run is a dry run unless the box is unticked =="
run_deploy refs/heads/main workflow_dispatch ""
check "manual run, box not sent: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "...and said DRY RUN" out_has "DRY RUN"
check "...and uploaded nothing" missing "${SVC}/live"
run_deploy refs/heads/main workflow_dispatch "true"
check "manual run, box ticked: nothing uploaded" missing "${SVC}/live"

echo ""
echo "== C. The live copy: server-owned files survive, stale code goes =="
on_server "
    set -e
    L='${SVC}/live'
    mkdir -p \"\$L/CueRCode.net/_auth_keys\" \"\$L/CueRCode.net/_uploads/logos\" \"\$L/CueRCode.net/_backups\" \"\$L/CueRCode.net/_logs\" \"\$L/CueRCode.net/_functions\" \"\$L/CueRCode.net/public_html/.well-known/acme-challenge\" \"\$L/CueRCode.net/public_html/install\" \"\$L/_includes\"
    printf 'secret creds\n' > \"\$L/CueRCode.net/_auth_keys/auth_creds.php\"
    printf 'locked\n' > \"\$L/CueRCode.net/_auth_keys/.installed.lock\"
    printf 'logo\n' > \"\$L/CueRCode.net/_uploads/logos/a.png\"
    printf 'backup\n' > \"\$L/CueRCode.net/_backups/db.sql.gz\"
    printf 'log\n' > \"\$L/CueRCode.net/_logs/app.log\"
    printf 'php errors\n' > \"\$L/CueRCode.net/public_html/error_log\"
    printf 'token\n' > \"\$L/CueRCode.net/public_html/.well-known/acme-challenge/t1\"
    printf 'memory_limit=256M\n' > \"\$L/CueRCode.net/public_html/.user.ini\"
    printf 'user:hash\n' > \"\$L/CueRCode.net/public_html/.htpasswd\"
    printf '<?php // stale\n' > \"\$L/CueRCode.net/_functions/fn_stale.php\"
    printf '<?php // stale\n' > \"\$L/CueRCode.net/public_html/stale-page.php\"
    printf '<?php // old installer\n' > \"\$L/CueRCode.net/public_html/install/index.php\"
    printf 'server note\n' > \"\$L/_includes/server-note.txt\"
    printf 'google-site-verification: google1234abcd.html\n' > \"\$L/CueRCode.net/public_html/google1234abcd.html\"
    printf 'owner notes\n' > \"\$L/CueRCode.net/public_html/keep-on-server-notes.txt\"
    chown -R deployer:deployer '${SVC}'
"
run_deploy refs/heads/main push ""
check "push to main: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
L="${SVC}/live"
check "live/.cuercode-copy says live" content_is "${L}/.cuercode-copy" "live"
check "the code arrived (public_html/index.php)" exists "${L}/CueRCode.net/public_html/index.php"
check "the libraries arrived" exists "${L}/CueRCode.net/_libraries/autoload.php"
check "credentials survive, unchanged" content_is "${L}/CueRCode.net/_auth_keys/auth_creds.php" "secret creds"
check "the installer lock survives" content_is "${L}/CueRCode.net/_auth_keys/.installed.lock" "locked"
check "uploaded pictures survive" content_is "${L}/CueRCode.net/_uploads/logos/a.png" "logo"
check "backups survive" content_is "${L}/CueRCode.net/_backups/db.sql.gz" "backup"
check "logs survive" content_is "${L}/CueRCode.net/_logs/app.log" "log"
check "the PHP error log survives" content_is "${L}/CueRCode.net/public_html/error_log" "php errors"
check "certificate checks (.well-known) survive" content_is "${L}/CueRCode.net/public_html/.well-known/acme-challenge/t1" "token"
check "the server's .user.ini survives" content_is "${L}/CueRCode.net/public_html/.user.ini" "memory_limit=256M"
check "a password file in the web folder survives" content_is "${L}/CueRCode.net/public_html/.htpasswd" "user:hash"
check "the service folder's password file survives" content_is "${SVC}/.htpasswd-test" "tester:hash"
check "the shared picture folder survives" content_is "${SVC}/_uploads/shared.png" "shared picture"
check "the service marker survives" content_is "${SVC}/.cuercode-service-folder" "cuercode-service-folder"
check "a file outside the code folders survives" content_is "${L}/_includes/server-note.txt" "server note"
check "a search engine's site check file in public_html survives (L8)" exists "${L}/CueRCode.net/public_html/google1234abcd.html"
check "a keep-on-server file in public_html survives (L8)" content_is "${L}/CueRCode.net/public_html/keep-on-server-notes.txt" "owner notes"
check "stale code in _functions is removed" missing "${L}/CueRCode.net/_functions/fn_stale.php"
check "a stale page in public_html is removed" missing "${L}/CueRCode.net/public_html/stale-page.php"
check "the installer is removed from live (decision 0082)" missing "${L}/CueRCode.net/public_html/install"
check "the old public_html_dev_* folders are not uploaded" missing "${L}/CueRCode.net/public_html_dev_alpha"
check "README.md is not uploaded" missing "${L}/CueRCode.net/README.md"
check "the credentials template is uploaded" exists "${L}/CueRCode.net/_auth_keys/auth_creds.example.php.dist"
check "_uploads keeps its deny-all .htaccess" exists "${L}/CueRCode.net/_uploads/.htaccess"
check "the live copy is NOT locked" on_server "! grep -q 'TEST COPY LOCK' '${L}/CueRCode.net/public_html/.htaccess'"
check "the live robots.txt is the real one" on_server "grep -q 'Sitemap:' '${L}/CueRCode.net/public_html/robots.txt'"
check "the removals are listed" out_has "===== REMOVALS"
check "uploaded files are readable by the web server (sitemap.xml 644: $(on_server "stat -c %a '${L}/CueRCode.net/public_html/sitemap.xml'"))" [ "$(on_server "stat -c %a '${L}/CueRCode.net/public_html/sitemap.xml'")" == "644" ]
check "a file the repository marks executable stays readable (robots.txt 755)" [ "$(on_server "stat -c %a '${L}/CueRCode.net/public_html/robots.txt'")" == "755" ]
check "uploaded folders are readable by the web server (755: $(on_server "stat -c %a '${L}/CueRCode.net/public_html/assets'"))" [ "$(on_server "stat -c %a '${L}/CueRCode.net/public_html/assets'")" == "755" ]
check "the copy marker is readable (644)" [ "$(on_server "stat -c %a '${L}/.cuercode-copy'")" == "644" ]
FILES_BEFORE="$(on_server "find '${L}/CueRCode.net/_functions' -type f | wc -l")"
INDEX_INODE="$(on_server "stat -c %i '${L}/CueRCode.net/public_html/index.php'")"
run_deploy refs/heads/main push ""
check "the same commit again: finished" [ "${LAST_EXIT}" -eq 0 ]
check "...and sent no file again (L1)" out_lacks "Transferring file"
check "...and removed nothing" out_has "(no removal lines found)"
check "...and left the files in place (index.php is the same file)" [ "$(on_server "stat -c %i '${L}/CueRCode.net/public_html/index.php'")" == "${INDEX_INODE}" ]
make_repo repo-changed "printf '\\n<?php // changed by the harness\\n' >> web/CueRCode.net/public_html/terms.php"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-changed"
check "a changed file: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "...the server has the new content" on_server "grep -q 'changed by the harness' '${L}/CueRCode.net/public_html/terms.php'"
check "...and it was replaced, never removed first (L1, L2)" out_lacks "Removing old file \`terms.php'"
check "...and the removals list holds no replaced file (L2)" out_has "(no removal lines found)"

echo ""
echo "== D. Alpha: locked; the installer only until alpha is installed =="
run_deploy refs/heads/alpha push ""
A="${SVC}/alpha"
check "push to alpha: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "alpha/.cuercode-copy says alpha" content_is "${A}/.cuercode-copy" "alpha"
check "alpha's .htaccess starts with the test copy lock" on_server "head -n 3 '${A}/CueRCode.net/public_html/.htaccess' | grep -q 'TEST COPY LOCK'"
check "alpha's lock denies everyone while the installer is there (#210 P8)" on_server "grep -qx '    Require all denied' '${A}/CueRCode.net/public_html/.htaccess' && ! grep -q 'Require expr' '${A}/CueRCode.net/public_html/.htaccess'"
check "...and the upload says so" out_has "locked to everyone while the installer is uploaded"
check "alpha's robots.txt disallows everything" on_server "grep -qx 'Disallow: /' '${A}/CueRCode.net/public_html/robots.txt'"
check "alpha gets the installer before it is installed" exists "${A}/CueRCode.net/public_html/install/index.php"
check "...still behind its own deny-all .htaccess" exists "${A}/CueRCode.net/public_html/install/.htaccess"
check "the live copy was not touched by alpha" content_is "${L}/.cuercode-copy" "live"

# 🧭 #216: the set-up wizard on real Apache, behind alpha's closed lock. The
#    owner opens only install/ (docs/INSTALL.md section 3: a "Require ip"
#    line; "Require all granted" stands in for it here). The web server's
#    view of the files is read-only, so the key file is made on the server,
#    as an owner can make one by hand.
wz_get()
{
    WZ_BODY="$(docker exec "${CLIENT}" curl -s -D - -H "Host: alpha.test" "http://web$1" || true)"
    WZ_CODE="$(head -n 1 <<< "${WZ_BODY}" | awk '{print $2}')"
}
WZ_KEY="HARNESS$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n' | tr 'a-f' 'A-F')"
on_server "printf '%s\n' '# CueRCode set-up key' '${WZ_KEY}' > '${A}/CueRCode.net/_auth_keys/setup-key.txt' && chmod 644 '${A}/CueRCode.net/_auth_keys/setup-key.txt' && chown deployer:deployer '${A}/CueRCode.net/_auth_keys/setup-key.txt' && cp -p '${A}/CueRCode.net/public_html/install/.htaccess' /tmp/wz-htaccess && printf 'Require all granted\n' > '${A}/CueRCode.net/public_html/install/.htaccess'"
wz_get /install/
check "#216 the wizard over plain HTTP (no credentials file saying otherwise): refused, asks for https (got ${WZ_CODE})" eval '[ "${WZ_CODE}" == "403" ] && grep -q "Please use the secure address" <<< "${WZ_BODY}"'
# 🛡️ Apache's "Header set" in public_html/.htaccess replaces the policy the
#    page sends with the site's own; the wizard needs nothing outside either
#    (no inline script or style), and it is never framed.
WZ_CSP="$(grep -i '^Content-Security-Policy:' <<< "${WZ_BODY}" | head -n 1 | cut -c1-90)"
check "#216 ...under a content security policy that allows only this site's own scripts (${WZ_CSP}...)" eval 'grep -qi "^Content-Security-Policy: default-src .self.; script-src .self." <<< "${WZ_BODY}" && grep -qiE "^Content-Security-Policy: .*frame-ancestors .(none|self)." <<< "${WZ_BODY}" && ! grep -qiE "<script>|<script [^>]*>[^<]|<style" <<< "${WZ_BODY}"'
on_server "printf '%s\n' '<?php' \"define('CUERCODE_SETUP_ALLOW_HTTP', true);\" > '${A}/CueRCode.net/_auth_keys/auth_creds.php' && chmod 644 '${A}/CueRCode.net/_auth_keys/auth_creds.php'"
wz_get /install/
check "#216 with HTTP allowed for this test server: the key page (got ${WZ_CODE})" eval '[ "${WZ_CODE}" == "200" ] && grep -q "Prove you can reach the server" <<< "${WZ_BODY}"'
check "#216 ...which never shows the key" eval '! grep -q "${WZ_KEY}" <<< "${WZ_BODY}"'
wz_get /install/setup.css
check "#216 the wizard's own styles are served from install/ (got ${WZ_CODE})" eval '[ "${WZ_CODE}" == "200" ] && grep -q "Set-up wizard styles" <<< "${WZ_BODY}"'
wz_get '/install/?asset=human-check'
check "#216 ...and the human-check script, through the wizard (got ${WZ_CODE})" eval '[ "${WZ_CODE}" == "200" ] && grep -q "cuercodeHumanCheckLoaded" <<< "${WZ_BODY}"'
wz_get /
check "#216 the rest of alpha stays closed meanwhile (got ${WZ_CODE})" [ "${WZ_CODE}" == "403" ]
on_server "rm -f '${A}/CueRCode.net/_auth_keys/auth_creds.php' && cp -p /tmp/wz-htaccess '${A}/CueRCode.net/public_html/install/.htaccess' && rm -f /tmp/wz-htaccess"
wz_get /install/
check "#216 with install/ closed again: refused (got ${WZ_CODE})" [ "${WZ_CODE}" == "403" ]
run_deploy refs/heads/alpha push ""
check "#216 an upload during the set-up keeps the wizard's key file" exists "${A}/CueRCode.net/_auth_keys/setup-key.txt"

on_server "printf '' > '${A}/CueRCode.net/public_html/install/.installed.lock' && chown deployer:deployer '${A}/CueRCode.net/public_html/install/.installed.lock'"
run_deploy refs/heads/alpha workflow_dispatch ""
check "alpha with only the OLDER installer lock (dry run): the installer is left out" out_has "Installer: left out"
on_server "rm -f '${A}/CueRCode.net/public_html/install/.installed.lock' && printf '' > '${A}/CueRCode.net/_auth_keys/.installed.lock' && chown deployer:deployer '${A}/CueRCode.net/_auth_keys/.installed.lock'"
run_deploy refs/heads/alpha push ""
check "alpha again after the install: finished" [ "${LAST_EXIT}" -eq 0 ]
check "...the installer is removed" missing "${A}/CueRCode.net/public_html/install"
check "...and alpha now admits testers only (#210 P8)" on_server "head -n 3 '${A}/CueRCode.net/public_html/.htaccess' | grep -q 'TEST COPY LOCK' && grep -q 'Require expr' '${A}/CueRCode.net/public_html/.htaccess' && ! grep -qx '    Require all denied' '${A}/CueRCode.net/public_html/.htaccess'"
check "...and the upload says so" out_has "open to testers only"
check "...and alpha's installer lock survives" exists "${A}/CueRCode.net/_auth_keys/.installed.lock"

echo ""
echo "== E. Beta and release-candidate =="
run_deploy refs/heads/beta push ""
check "push to beta: finished" [ "${LAST_EXIT}" -eq 0 ]
check "beta admits testers only" on_server "grep -q 'TEST COPY LOCK' '${SVC}/beta/CueRCode.net/public_html/.htaccess' && grep -q 'Require expr' '${SVC}/beta/CueRCode.net/public_html/.htaccess'"
# 🚪 #210 P8: a program whose testers-only gate is missing keeps the old lock.
make_repo repo-nogate "sed -i 's/siteCopyTesterGate();/\/\/ gate removed by the harness/' web/CueRCode.net/_includes/bootstrap.php"
run_deploy refs/heads/beta push "" "REPO=/tmp/repo-nogate"
check "P8 a program without the gate: beta locked to everyone (exit ${LAST_EXIT})" on_server "grep -qx '    Require all denied' '${SVC}/beta/CueRCode.net/public_html/.htaccess' && ! grep -q 'Require expr' '${SVC}/beta/CueRCode.net/public_html/.htaccess'"
check "...and the upload says why" out_has "testers-only gate cannot be relied on"
make_repo repo-nounsure "sed -i 's/siteCopyUnknownTestHints() !== \[\]/false/' web/CueRCode.net/_functions/fn_site_copy_accounts.php"
run_deploy refs/heads/beta push "" "REPO=/tmp/repo-nounsure"
check "P8 a gate that would not close an unsure test copy: beta locked to everyone" on_server "grep -qx '    Require all denied' '${SVC}/beta/CueRCode.net/public_html/.htaccess' && ! grep -q 'Require expr' '${SVC}/beta/CueRCode.net/public_html/.htaccess'"
run_deploy refs/heads/beta push ""
check "P8 with the gate back, beta admits testers only again" on_server "grep -q 'Require expr' '${SVC}/beta/CueRCode.net/public_html/.htaccess'"
check "beta never gets the installer" missing "${SVC}/beta/CueRCode.net/public_html/install"
run_deploy refs/heads/release-candidate workflow_dispatch ""
check "release-candidate manual run, default: dry, nothing uploaded" missing "${SVC}/rc"
run_deploy refs/heads/release-candidate workflow_dispatch "false"
check "release-candidate manual run, box unticked: finished" [ "${LAST_EXIT}" -eq 0 ]
check "rc/.cuercode-copy says rc" content_is "${SVC}/rc/.cuercode-copy" "rc"
check "rc admits testers only" on_server "grep -q 'TEST COPY LOCK' '${SVC}/rc/CueRCode.net/public_html/.htaccess' && grep -q 'Require expr' '${SVC}/rc/CueRCode.net/public_html/.htaccess'"

echo ""
echo "== F. An empty source folder is never mirrored =="
make_repo repo-empty "find web/CueRCode.net/_functions -type f ! -name .gitkeep -delete"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-empty"
check "empty _functions in the source: stopped" [ "${LAST_EXIT}" -ne 0 ]
check "...and names the folder (empty, or gone from git)" out_has "web/CueRCode.net/_functions"
check "...and the server's _functions is untouched" [ "$(on_server "find '${L}/CueRCode.net/_functions' -type f | wc -l")" == "${FILES_BEFORE}" ]

echo ""
echo "== F2. Only a complete checkout, only tracked plain files (L7, M1) =="
# 🏷️ Round 28 L1: a program older than e0455dd (no row tags) is never uploaded.
make_repo repo-old "sed -i 's/function siteCopyRowTag(/function siteCopyRowTagOld(/' web/CueRCode.net/_functions/fn_site_copy_rows.php"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-old"
check "L1 a program older than e0455dd: stopped (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -ne 0 ]
check "...and says why" out_has "older than e0455dd"
make_repo repo-partial "" "rm web/CueRCode.net/_functions/fn_site_copy.php"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-partial"
check "a file git knows about is missing (partial checkout): stopped" out_has "missing from this checkout"
check "...and the server's copy of it is kept" exists "${L}/CueRCode.net/_functions/fn_site_copy.php"
docker exec "${CLIENT}" bash -c 'rm -rf /tmp/repo-nogit && mkdir -p /tmp/repo-nogit && cp -R /repo/web /repo/tools /tmp/repo-nogit/'
run_deploy refs/heads/main push "" "REPO=/tmp/repo-nogit"
check "a folder that is not a git checkout: stopped" out_has "is not a git checkout"
make_repo repo-untracked "" "printf 'untracked' > web/CueRCode.net/public_html/untracked-page.php"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-untracked" "TMPDIR=/tmp/a folder with spaces"
check "an untracked file, and a TMPDIR with spaces: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "...and the untracked file was not uploaded" missing "${L}/CueRCode.net/public_html/untracked-page.php"
make_repo repo-link "ln -s ../_auth_keys/auth_creds.php web/CueRCode.net/public_html/creds.php"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-link"
check "a committed symlink to the credentials: stopped" out_has "holds symlinks or other special files"
check "...and it was not uploaded" missing "${L}/CueRCode.net/public_html/creds.php"

echo ""
echo "== F3. Any .htaccess access line but a plain refusal stops a test copy (M2) =="
# 🚪 htaccess_case "what" < the text: commits it as public_html/admin/.htaccess
#    in a throwaway repository and tries to upload alpha from it. The text
#    comes in by "< <(printf ...)", never by a pipe: a function on the right
#    of a pipe runs in a sub-shell, whose PASS/FAIL counts were lost, so a
#    failing case here never failed the run (found in round 24, #214).
htaccess_case()
{
    docker exec -i "${CLIENT}" bash -c 'cat > /tmp/htaccess-case'
    make_repo repo-open "cp /tmp/htaccess-case web/CueRCode.net/public_html/admin/.htaccess"
    run_deploy refs/heads/alpha push "" "REPO=/tmp/repo-open"
    check "a sub-folder .htaccess with $1: stopped" out_has "could let visitors into the locked alpha test copy"
}
htaccess_case "Require all granted" < <(printf 'Require all granted\n')
htaccess_case "Require method (any case, extra spaces)" < <(printf 'require   method GET POST\n')
htaccess_case "a line split with a backslash" < <(printf 'Require all \\\ngranted\n')
htaccess_case "a <RequireAny> block" < <(printf '<RequireAny>\n  Require all denied\n  Require ip 192.0.2.1\n</RequireAny>\n')
htaccess_case "Satisfy any" < <(printf 'Satisfy Any\n')
htaccess_case "an AuthType line" < <(printf 'AuthType Basic\nAuthName test\n')
htaccess_case "a <Limit> block" < <(printf '<Limit GET>\nRequire all denied\n</Limit>\n')
htaccess_case "Order deny,allow" < <(printf 'Order deny,allow\n')
make_repo repo-shut "mkdir -p web/CueRCode.net/public_html/closed && printf 'Require   all   denied\n# Require all granted, only a comment\n' > web/CueRCode.net/public_html/closed/.htaccess"
run_deploy refs/heads/alpha push "" "REPO=/tmp/repo-shut"
check "a sub-folder that only refuses (plus a comment): allowed (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]

echo ""
echo "== G. Visitors: who gets into the test copies (real Apache with PHP, #210 P8) =="
web_status()
{
    docker exec "${CLIENT}" curl -s -o /dev/null -w '%{http_code}' "http://web/site/$1"
}
# 🌐 site_get <copy> <path> [API key]: one request to a copy's own address.
#    Sets SITE_CODE (status) and SITE_BODY (headers and page).
SITE_CODE=""
SITE_BODY=""
SITE_COOKIE=""
site_get()
{
    local -a key=()
    if [[ -n "${3:-}" ]]; then
        key=(-H "X-API-Key: $3")
    fi
    # 🍪 Round 30 L1: SITE_COOKIE, when set, is sent as the Cookie header.
    if [[ -n "${SITE_COOKIE}" ]]; then
        key+=(-H "Cookie: ${SITE_COOKIE}")
    fi
    SITE_BODY="$(docker exec "${CLIENT}" curl -s -D - -H "Host: $1.test" ${key[@]+"${key[@]}"} "http://web$2" || true)"
    SITE_CODE="$(head -n 1 <<< "${SITE_BODY}" | awk '{print $2}')"
}
site_has()
{
    grep -qF -- "$1" <<< "${SITE_BODY}"
}
site_lacks()
{
    ! grep -qF -- "$1" <<< "${SITE_BODY}"
}

# 🗄️ The shared database, its tables and three accounts with keys; then
#    each copy's own credentials file (the upload never writes those).
GATE_KEY="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
KEYS="$(docker exec "${WEBC}" php /repo/tools/deploy/test-site-gate-setup.php /srv/home/svc/live/CueRCode.net db cuercode_gate_harness "${GATE_KEY}" || true)"
ADMIN_KEY="$(awk '$1 == "admin" { print $2 }' <<< "${KEYS}")"
TESTER_KEY="$(awk '$1 == "tester" { print $2 }' <<< "${KEYS}")"
MEMBER_KEY="$(awk '$1 == "member" { print $2 }' <<< "${KEYS}")"
ADMIN_SESSION="$(awk '$1 == "admin-session" { print $2 }' <<< "${KEYS}")"
check "the shared database is ready, with an admin, an alpha tester and a member" eval '[ -n "${ADMIN_KEY}" ] && [ -n "${TESTER_KEY}" ] && [ -n "${MEMBER_KEY}" ] && [ -n "${ADMIN_SESSION}" ]'
# 🍪 Round 30 L1: the admin's signed-in browser session, as PHP keeps it (a
#    session file holding the sign-in's id), written as the web server's user.
PHP_SID="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
docker exec -u www-data "${WEBC}" bash -c "D=\"\$(php -r 'echo session_save_path() !== \"\" ? session_save_path() : sys_get_temp_dir();')\"; printf '%s' 'cuercode_user_session_id|s:64:\"${ADMIN_SESSION}\";' > \"\${D}/sess_${PHP_SID}\" && chmod 600 \"\${D}/sess_${PHP_SID}\""
for copy in live alpha beta rc; do
    on_server "printf '%s\n' '<?php' \"if (!defined('DB_HOST')) { define('DB_HOST', 'db'); }\" \"if (!defined('DB_NAME')) { define('DB_NAME', 'cuercode_gate_harness'); }\" \"if (!defined('DB_USER')) { define('DB_USER', 'root'); }\" \"if (!defined('DB_PASS')) { define('DB_PASS', ''); }\" \"if (!defined('ENCRYPTION_KEY')) { define('ENCRYPTION_KEY', '${GATE_KEY}'); }\" > '${SVC}/${copy}/CueRCode.net/_auth_keys/auth_creds.php' && chmod 644 '${SVC}/${copy}/CueRCode.net/_auth_keys/auth_creds.php'"
done

# 🟢 Live: open to everyone, exactly as before.
site_get live /robots.txt
check "live robots.txt: 200 and the real one (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "Sitemap:"'
site_get live /register/
check "live /register/ for a visitor: 200, not gated (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
check "...and no test-site words" site_lacks "testers only"

# 🧪 Alpha: testers only.
site_get alpha /
check "alpha / for a visitor: 403 (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has "This test site is for testers only"'
check "...marked noindex" site_has "X-Robots-Tag: noindex"
site_get alpha /login/
check "alpha /login/ for a visitor: 200, the sign-in page (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
# 🔑 Round 30 L4: a test site without its own human-check keys says plainly,
#    to everyone and whatever address is typed, that only Global Admins can
#    sign in there for now (so a tester is not left with "wrong password").
site_get alpha /login/
check "L4 alpha /login/ without human-check keys: says only Global Admins can sign in for now (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "only Global Admins can sign in here"'
site_get live /login/
check "L4 live /login/ says nothing of the kind (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "only Global Admins can sign in here"'
site_get alpha /register/
check "alpha /register/ for a visitor: 403, registration closed (got ${SITE_CODE})" [ "${SITE_CODE}" == "403" ]
# 🧭 Round 31 L3 (#217): "//x/login/" is /x/login/ to Apache, so the gate
#    must not read it as the open sign-in page; "//login/" is the sign-in page.
site_get alpha '//x/login/'
check "L3 alpha //x/login/ for a visitor: refused by the gate, not read as /login/ (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has "This test site is for testers only"'
site_get alpha '//login/'
check "L3 alpha //login/ for a visitor: the sign-in page (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
site_get alpha /api/v1/qrcodes
check "alpha API for a visitor: 403 JSON (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has TEST_SITE_TESTERS_ONLY && site_has "\"success\":false"'
site_get alpha / "${MEMBER_KEY}"
check "alpha / for a member not ticked: 403 (got ${SITE_CODE})" [ "${SITE_CODE}" == "403" ]

# 🔀 Round 29 H1: the route comes from the path the gate judged, never from
#    the query. Before, "/api/v1/auth/login?route=generate" passed the gate
#    as the open sign-in route and ran "generate".
site_post()
{
    local -a key=()
    if [[ -n "${4:-}" ]]; then
        key=(-H "X-API-Key: $4")
    fi
    SITE_BODY="$(docker exec "${CLIENT}" curl -s -D - -H "Host: $1.test" -H 'Content-Type: application/json' ${key[@]+"${key[@]}"} --data "$3" "http://web$2" || true)"
    SITE_CODE="$(head -n 1 <<< "${SITE_BODY}" | awk '{print $2}')"
}
for path in '/api/v1/auth/login?route=generate' '/api/v1//auth/login?route=generate' '/api/v1/auth/logout?route=generate' '/api/v1/auth/login?route=generate&route=generate'; do
    site_post alpha "${path}" '{"type":"url","input":{"url":"https://example.com/"}}' "${MEMBER_KEY}"
    check "H1 alpha ${path} for a member not ticked: no code made (got ${SITE_CODE})" eval 'site_lacks "\"image\"" && site_lacks "data:image"'
done
site_post alpha '/api/v1/auth/login?route=auth/register' '{"email":"h1-visitor@example.invalid","password":"Correct-Horse-210-battery","display_name":"H1"}'
check "H1 alpha login?route=auth/register for a visitor: nothing registered (got ${SITE_CODE})" eval 'site_lacks "\"success\":true"'
site_get alpha '/api/v1/index.php?route=types'
check "H1 alpha index.php?route=types for a visitor: refused (got ${SITE_CODE})" [ "${SITE_CODE}" == "403" ]
site_get live /api/v1/types
check "H1 live /api/v1/types still answers (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "\"success\"" && site_lacks "error_code"'
site_get live '/api/v1/types?route=generate'
check "H1 live types?route=generate: still the types route (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "data:image"'

site_get alpha / "${TESTER_KEY}"
check "alpha / for the alpha tester: 200 (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "testers only"'
site_get alpha / "${ADMIN_KEY}"
check "alpha / for a Global Admin: 200 (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
site_get beta / "${TESTER_KEY}"
check "beta / for the ALPHA tester: 403, ticks are per test site (got ${SITE_CODE})" [ "${SITE_CODE}" == "403" ]
site_get rc / "${ADMIN_KEY}"
check "rc / for a Global Admin: 200 (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]

# 🔑 Round 30 L1: the API acts for the owner of an X-API-Key header, so the
#    gate must judge that owner too, not only the person signed in.
SITE_COOKIE="CUERCODE_SID_ALPHA=${PHP_SID}"
site_get alpha /
check "L1 alpha / for the Global Admin signed in (no key): 200, so the sign-in works (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "testers only"'
site_get alpha /api/v1/qrcodes "${MEMBER_KEY}"
check "L1 alpha API with the admin signed in but a member's key: 403 for the key's owner (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has TEST_SITE_TESTERS_ONLY'
site_get alpha /api/v1/qrcodes "cuercode_0000000000000000000000000000000000000000"
check "L1 ...and with a key that is not a working key: 403 too (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has TEST_SITE_TESTERS_ONLY'
site_get alpha /api/v1/qrcodes "${ADMIN_KEY}"
check "L1 ...but with the admin's own key: let through (got ${SITE_CODE})" site_lacks TEST_SITE_TESTERS_ONLY
SITE_COOKIE=""

# 📄 Non-PHP files, listings, the installer, stray server files, error pages.
on_server "printf 'PHP error naming member@example.invalid\n' > '${A}/CueRCode.net/public_html/error_log' && printf 'memory_limit=256M\n' > '${A}/CueRCode.net/public_html/.user.ini' && mkdir -p '${A}/CueRCode.net/public_html/install' && printf 'Require all denied\n' > '${A}/CueRCode.net/public_html/install/.htaccess' && printf '<?php echo \"installer\";\n' > '${A}/CueRCode.net/public_html/install/index.php' && chmod -R a+rX '${A}/CueRCode.net/public_html'"
ASSET="$(on_server "cd '${A}/CueRCode.net/public_html' && ls assets/css/*.css | head -n 1")"
site_get alpha "/${ASSET}"
check "alpha a design file (${ASSET}): 200 (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
site_get alpha /robots.txt
check "alpha robots.txt: 200, disallowing everything (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "Disallow: /"'
for path in /api/v1/openapi.json /error_log /.user.ini /assets/vendor/swagger-ui/LICENSE /CHANGELOG.md /sitemap.xml /assets/css/ /assets/ /install/ /install/index.php /error/ /nope-404; do
    site_get alpha "${path}"
    check "alpha ${path} for a visitor: refused (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_lacks "member@example.invalid" && site_lacks "installer" && site_lacks "Index of" && site_lacks "openapi"'
done
for path in /api/v1/openapi.json /error_log /assets/css/ /install/; do
    site_get alpha "${path}" "${TESTER_KEY}"
    check "alpha ${path} even for the tester: refused (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_lacks "member@example.invalid" && site_lacks "Index of"'
done
# 📖 Round 30 L5: the API documentation works on a test site for testers,
#    reading the description through a PHP page (so the gate still runs);
#    the description file itself stays refused there.
site_get alpha /api/docs/ "${TESTER_KEY}"
check "L5 alpha /api/docs/ for the tester points at the description it can read (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "/api/docs/openapi.php"'
site_get alpha /api/docs/openapi.php "${TESTER_KEY}"
check "L5 ...and that description answers the tester (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "\"openapi\"" && site_has "application/json"'
site_get alpha /api/docs/openapi.php
check "L5 ...but not a visitor (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_lacks "\"openapi\""'
site_get live /api/docs/
check "L5 live /api/docs/ is unchanged: it reads /api/v1/openapi.json (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_has "/api/v1/openapi.json" && site_lacks "/api/docs/openapi.php"'
site_get alpha /nope-404 "${TESTER_KEY}"
check "alpha a missing page for the tester: 404 (got ${SITE_CODE})" [ "${SITE_CODE}" == "404" ]
# 🗂️ Round 30 M2: with MultiViews on, "/members-export" (no such file) would
#    be answered with members-export.csv. The lock switches MultiViews off.
on_server "printf 'email\nmember@example.invalid\n' > '${A}/CueRCode.net/public_html/members-export.csv' && chmod 644 '${A}/CueRCode.net/public_html/members-export.csv'"
site_get alpha /members-export
check "M2 alpha /members-export for a visitor, MultiViews on: refused, the file not served (got ${SITE_CODE})" eval '[ "${SITE_CODE}" != "200" ] && site_lacks "member@example.invalid"'
site_get alpha /members-export "${TESTER_KEY}"
check "M2 ...nor for the tester (got ${SITE_CODE})" eval '[ "${SITE_CODE}" != "200" ] && site_lacks "member@example.invalid"'
site_get alpha /api/v1/openapi "${TESTER_KEY}"
check "M2 ...nor the spec file by its name without .json (got ${SITE_CODE})" site_lacks '"openapi"'
check "M2 the lock switches MultiViews off" on_server "grep -q '^Options -Indexes -MultiViews' '${A}/CueRCode.net/public_html/.htaccess'"
on_server "rm -f '${A}/CueRCode.net/public_html/members-export.csv'"

site_get alpha /error/404.php
check "alpha the error page itself for a visitor: no member data, nothing from the server (got ${SITE_CODE})" eval 'site_lacks "member@example.invalid" && site_lacks "/srv/home" && site_lacks "Fatal"'
on_server "rm -rf '${A}/CueRCode.net/public_html/error_log' '${A}/CueRCode.net/public_html/.user.ini' '${A}/CueRCode.net/public_html/install'"

# 🧱 A broken marker: the copy cannot tell which copy it is, so it is closed
#    to everyone (sign-in pages and Global Admins included).
for marker in beta garbage-copy-name live; do
    on_server "printf '%s\n' '${marker}' > '${A}/.cuercode-copy'"
    site_get alpha / "${ADMIN_KEY}"
    check "alpha with its marker saying '${marker}': 403 even for a Global Admin (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has "cannot tell which test site it is"'
    site_get alpha /login/
    check "...and its sign-in page is closed too (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_lacks "Sign in</a>"'
    site_get alpha /api/v1/qrcodes "${TESTER_KEY}"
    check "...and its API, for the tester (got ${SITE_CODE})" [ "${SITE_CODE}" == "403" ]
done
on_server "printf 'alpha\n' > '${A}/.cuercode-copy'"
# 📁 A test folder renamed AND without its marker: only the lock says it is
#    a test copy, and that is enough.
on_server "cp -a '${A}' '${SVC}/alpha-renamed' && rm -f '${SVC}/alpha-renamed/.cuercode-copy'"
site_get renamed / "${ADMIN_KEY}"
check "a renamed alpha folder with no marker: 403 even for a Global Admin (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has "cannot tell which test site it is"'
on_server "rm -rf '${SVC}/alpha-renamed'"
site_get alpha / "${TESTER_KEY}"
check "alpha with its marker put right: the tester is let in again (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
# 🟢 Live with a broken marker shows its pages, as before (decisions 0085, 0086).
on_server "printf 'garbage-copy-name\n' > '${L}/.cuercode-copy'"
site_get live /
check "live with a broken marker: its pages still show (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "testers only"'
# ⏳ The web server's PHP keeps compiled files for 2 seconds before it looks
#    for changes (OPcache, as on most hosts), so after a credentials file is
#    changed the next request waits that long.
opcache_wait()
{
    sleep 3
}
# 🟢 Round 30 M1: a folder named live keeps that behaviour (decisions 0085,
#    0086) even when its marker or its credentials name a TEST copy: pages
#    show, and nothing ever calls the live site a test site.
for marker in alpha beta rc; do
    on_server "printf '%s\n' '${marker}' > '${L}/.cuercode-copy'"
    site_get live /
    check "M1 live with its marker saying '${marker}': its pages still show (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "testers only" && site_lacks "test site"'
done
site_get live /login/
check "M1 ...and its sign-in page shows, never calling it a test site (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "test site"'
on_server "printf 'live\n' > '${L}/.cuercode-copy' && cp '${L}/CueRCode.net/_auth_keys/auth_creds.php' /tmp/live-creds && printf '%s\n' \"if (!defined('CUERCODE_SITE_COPY')) { define('CUERCODE_SITE_COPY', 'beta'); }\" >> '${L}/CueRCode.net/_auth_keys/auth_creds.php'"
opcache_wait
site_get live /
check "M1 live whose credentials say beta (a copied file): its pages still show (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks "testers only" && site_lacks "test site"'
site_get live /api/v1/types
check "M1 ...and its API answers (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "200" ] && site_lacks TEST_SITE_CLOSED'
on_server "cp /tmp/live-creds '${L}/CueRCode.net/_auth_keys/auth_creds.php' && rm -f /tmp/live-creds"
opcache_wait
on_server "cp '${A}/CueRCode.net/_auth_keys/auth_creds.php' /tmp/alpha-creds && printf '%s\n' \"if (!defined('CUERCODE_SITE_COPY')) { define('CUERCODE_SITE_COPY', 'live'); }\" >> '${A}/CueRCode.net/_auth_keys/auth_creds.php'"
opcache_wait
site_get alpha / "${ADMIN_KEY}"
check "M1 alpha whose credentials say live (a copied file): still closed to everyone (got ${SITE_CODE})" eval '[ "${SITE_CODE}" == "403" ] && site_has "cannot tell which test site it is"'
on_server "cp /tmp/alpha-creds '${A}/CueRCode.net/_auth_keys/auth_creds.php' && rm -f /tmp/alpha-creds"
opcache_wait

# 🔒 The closed lock (installer there, or no reliable gate) refuses everything.
check "alpha marks even its plain files noindex" docker exec "${CLIENT}" bash -c "curl -s -D - -o /dev/null -H 'Host: alpha.test' http://web/robots.txt | grep -qi 'X-Robots-Tag: noindex'"
on_server "cp '${SVC}/beta/CueRCode.net/public_html/.htaccess' /tmp/beta-htaccess && sed -i 's/^    Require expr .*/    Require all denied/' '${SVC}/beta/CueRCode.net/public_html/.htaccess'"
for path in / /login/ /robots.txt "/${ASSET}"; do
    site_get beta "${path}" "${ADMIN_KEY}"
    check "beta under the closed lock: ${path} refused even for a Global Admin (got ${SITE_CODE})" [ "${SITE_CODE}" == "403" ]
done
on_server "cp /tmp/beta-htaccess '${SVC}/beta/CueRCode.net/public_html/.htaccess' && rm -f /tmp/beta-htaccess"
# 🩺 Anything above failed: show the web server's last error lines (the PHP
#    image sends Apache's error log to the container's own output).
if [[ "${FAILED}" -ne 0 ]]; then
    echo "  (web server, last error lines:)"
    docker logs --tail 15 "${WEBC}" 2>&1 | sed 's/^/    /'
fi

echo ""
echo "== H. Password sign-in =="
on_server "rm -f '${L}/CueRCode.net/public_html/index.php'"
run_deploy refs/heads/main push "" "SFTP_KEY=" "SFTP_PASSWORD=Pw-throwaway-210"
check "password sign-in upload: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "...and put back a missing file" exists "${L}/CueRCode.net/public_html/index.php"
check "the password never appears in the output" out_lacks "Pw-throwaway-210"

echo ""
echo "== I. A copy folder that is not its own is never written to (M3) =="
on_server "rm -rf '${SVC}/beta' && ln -s '${SVC}/live' '${SVC}/beta' && chown -h deployer:deployer '${SVC}/beta'"
run_deploy refs/heads/beta push ""
check "beta's folder is a symlink to live: stopped" out_has "copy folder on the server is a symlink"
check "...live is still marked live" content_is "${L}/.cuercode-copy" "live"
check "...and live did not get the test copy lock" on_server "! grep -q 'TEST COPY LOCK' '${L}/CueRCode.net/public_html/.htaccess'"
on_server "rm -f '${SVC}/beta'"
on_server "printf 'live\n' > '${A}/.cuercode-copy'"
run_deploy refs/heads/alpha push ""
check "alpha's folder marked as live: stopped" out_has "does not say 'alpha'"
on_server "printf 'alpha\n' > '${A}/.cuercode-copy' && rm -rf '${A}/CueRCode.net/_includes' && ln -s '${L}/CueRCode.net/_includes' '${A}/CueRCode.net/_includes' && chown -h deployer:deployer '${A}/CueRCode.net/_includes'"
# 🔢 Every file's inode: a rewrite (written under a temporary name, then
#    renamed) gives a file a new one.
LIVE_INC="$(on_server "find '${L}/CueRCode.net/_includes' -type f -printf '%i %p\\n' | sort | md5sum")"
run_deploy refs/heads/alpha push ""
check "a symlink inside alpha pointing into live: stopped" out_has "holds symlinks"
check "...and nothing in live's _includes was rewritten" [ "$(on_server "find '${L}/CueRCode.net/_includes' -type f -printf '%i %p\\n' | sort | md5sum")" == "${LIVE_INC}" ]
on_server "rm -f '${A}/CueRCode.net/_includes'"
run_deploy refs/heads/alpha push ""
check "with the symlink gone, alpha uploads again (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]

echo ""
echo "== J. Round 24 (#214) =="
# 🔀 M1: a file changed ONLY by a merge (same size) must reach the server.
make_repo repo-merge "printf 'version-AAAA\n' > web/CueRCode.net/public_html/merge-check.txt"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-merge"
check "M1 the starting point is uploaded (exit ${LAST_EXIT})" content_is "${L}/CueRCode.net/public_html/merge-check.txt" "version-AAAA"
docker exec "${CLIENT}" bash -c '
    set -e
    cd /tmp/repo-merge
    T="$(git log -1 --format=%ct)"
    git checkout -q -b side
    printf "side\n" > web/CueRCode.net/public_html/side-only.txt
    git add -A && GIT_COMMITTER_DATE="@$((T + 50))" GIT_AUTHOR_DATE="@$((T + 50))" git commit -q -m side
    git checkout -q trunk
    git merge -q --no-ff --no-commit side
    printf "version-BBBB\n" > web/CueRCode.net/public_html/merge-check.txt
    git add -A && GIT_COMMITTER_DATE="@$((T + 100))" GIT_AUTHOR_DATE="@$((T + 100))" git commit -q -m "merge side, settling merge-check.txt"
'
run_deploy refs/heads/main push "" "REPO=/tmp/repo-merge"
check "M1 a merge-only change of the same size: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "M1 ...and the server has the merged content" content_is "${L}/CueRCode.net/public_html/merge-check.txt" "version-BBBB"

# 🔗 M4: a service folder that is a symlink, with beta inside pointing at live.
on_server "ln -s svc /home/deployer/svc-link && ln -s live '${SVC}/beta' && chown -h deployer:deployer /home/deployer/svc-link '${SVC}/beta'"
run_deploy refs/heads/beta push "" "SFTP_SERVICE_PATH=/home/deployer/svc-link"
check "M4 a service folder that is a symlink: stopped (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -ne 0 ]
check "M4 ...and says the service folder is a symlink" out_has "SFTP_SERVICE_PATH is a symlink"
check "M4 ...live is still marked live" content_is "${L}/.cuercode-copy" "live"
check "M4 ...and live did not get the test copy lock" on_server "! grep -q 'TEST COPY LOCK' '${L}/CueRCode.net/public_html/.htaccess'"
on_server "rm -f /home/deployer/svc-link '${SVC}/beta'"

# 🚪 L1 and Info: what Apache joins or skips must not hide an access line.
htaccess_case "a word split across lines (L1)" < <(printf 'Requ\\\nire all granted\n')
htaccess_case "vertical tabs between the words (L1)" < <(printf 'Require\vall\vgranted\n')
htaccess_case "a form feed between the words (L1)" < <(printf 'Require\fall granted\n')
htaccess_case "a byte-order mark before the line (Info)" < <(printf '\357\273\277Require all granted\n')
# 🌐 ...and real Apache does read those lines as "let everyone in", so the
#    check guards against something real. Placed straight on the server,
#    under a parent folder that refuses everyone.
on_server "mkdir -p '${SVC}/probe/split' '${SVC}/probe/vtab' '${SVC}/probe/bom'"
on_server "printf 'Require all denied\n' > '${SVC}/probe/.htaccess'"
on_server "printf 'Requ\\\\\nire all granted\n' > '${SVC}/probe/split/.htaccess'"
on_server "printf 'Require\\vall\\vgranted\n' > '${SVC}/probe/vtab/.htaccess'"
on_server "printf '\\357\\273\\277Require all granted\n' > '${SVC}/probe/bom/.htaccess'"
on_server "for n in split vtab bom; do printf 'ok\n' > '${SVC}/probe/'\"\${n}\"/x.txt; done; printf 'ok\n' > '${SVC}/probe/x.txt'; chmod -R a+rX '${SVC}/probe'"
check "Apache: the refusing parent refuses (403, got $(web_status probe/x.txt))" [ "$(web_status probe/x.txt)" == "403" ]
for n in split vtab; do
    status="$(web_status "probe/${n}/x.txt")"
    check "Apache reads the ${n} line as letting everyone in (200, got ${status})" [ "${status}" == "200" ]
done
# 📝 Apache 2.4 does not skip a byte-order mark: it cannot read the line and
#    answers with an error, so that folder never opens. The upload refuses
#    it anyway (it reads the line as Apache would if it skipped the mark).
status="$(web_status "probe/bom/x.txt")"
check "Apache never opens a folder whose .htaccess starts with a byte-order mark (got ${status})" [ "${status}" != "200" ]
on_server "rm -rf '${SVC}/probe'"

# 🔤 L2: a file name with a line break is refused before anything is sent.
make_repo repo-newline "printf 'odd\n' > 'web/CueRCode.net/public_html/odd'\$'\\n''name.txt'"
run_deploy refs/heads/main push "" "REPO=/tmp/repo-newline"
check "L2 a file name with a line break: stopped (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -ne 0 ]
check "L2 ...and says why" out_has "line break or another control character"
check "L2 ...and it was not uploaded" [ "$(on_server "find '${L}/CueRCode.net/public_html' -maxdepth 1 -name 'odd*' | wc -l")" == "0" ]

# 🧹 Info: a part-written file left by an interrupted upload is removed from
#    the code folders by the next one. (lftp's own temporary name ".in.<name>"
#    is skipped by lftp's mirror on purpose, so such a file was never removed;
#    the upload now names them .cuercode-partial.<name>.tmp.)
on_server "printf 'half\n' > '${L}/CueRCode.net/_functions/.cuercode-partial.fn_core.php.tmp' && printf 'half\n' > '${L}/CueRCode.net/public_html/.cuercode-partial.terms.php.tmp' && chown deployer:deployer '${L}/CueRCode.net/_functions/.cuercode-partial.fn_core.php.tmp' '${L}/CueRCode.net/public_html/.cuercode-partial.terms.php.tmp'"
# 🚫 #214 round 26 L2: until then, such a file is never served - not in the
#    web root, and not under /api/v1/, whose own "RewriteEngine On" switches
#    the root's dot-file rewrite rule off - in any folder (real Apache).
on_server "printf '<?php echo \"source\";\n' > '${L}/CueRCode.net/public_html/api/v1/.cuercode-partial.index.php.tmp' && mkdir -p '${L}/CueRCode.net/public_html/assets/css' && printf 'half\n' > '${L}/CueRCode.net/public_html/assets/css/.cuercode-partial.site.css.tmp' && chown -R deployer:deployer '${L}/CueRCode.net/public_html'"
for partial in public_html/.cuercode-partial.terms.php.tmp public_html/api/v1/.cuercode-partial.index.php.tmp public_html/assets/css/.cuercode-partial.site.css.tmp; do
    status="$(web_status "live/CueRCode.net/${partial}")"
    check "L2 a half-uploaded ${partial}: 403, never served (got ${status})" [ "${status}" == "403" ]
done
run_deploy refs/heads/main push ""
check "Info the next upload: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "Info ...and no part-written file is left anywhere in the live copy" [ "$(on_server "find '${L}' -name '.cuercode-partial.*' | wc -l")" == "0" ]
check "Info ...and the upload names its temporary files that way" grep -q 'set xfer:temp-file-name .cuercode-partial.\*.tmp' "${ROOT}/tools/deploy/sftp-deploy.sh"

echo ""
echo "== K. Round 30 L3: a test copy is closed while its program changes =="
# 👀 A watcher on the server waits for a program file to change during the
#    upload, then notes which lock the web folder had AT THAT MOMENT. Before
#    the fix the old lock (testers only) stayed until the new .htaccess
#    arrived, so a program without the gate could be served under it.
docker exec -i "${SFTPC}" bash -c 'cat > /tmp/l3-watch.sh' << 'WATCH'
#!/usr/bin/env bash
# Arguments: the file to watch, the text that shows it changed, the .htaccess, the output file.
for i in $(seq 1 12000); do
    if grep -qF -- "$2" "$1" 2> /dev/null; then
        if grep -q 'Require expr' "$3"; then
            echo testers > "$4"
        elif grep -q 'Require all denied' "$3"; then
            echo closed > "$4"
        else
            echo other > "$4"
        fi
        exit 0
    fi
    sleep 0.02
done
echo timeout > "$4"
WATCH
l3_watch()
{
    on_server "rm -f /tmp/l3-state"
    docker exec -d "${SFTPC}" bash /tmp/l3-watch.sh "${A}/CueRCode.net/_includes/bootstrap.php" "$1" "${A}/CueRCode.net/public_html/.htaccess" /tmp/l3-state
    sleep 1
}
l3_state()
{
    local _
    for _ in $(seq 1 30); do
        if on_server "test -s /tmp/l3-state"; then
            break
        fi
        sleep 1
    done
    on_server "cat /tmp/l3-state 2> /dev/null || echo none"
}
check "L3 to start with, alpha admits testers only" on_server "grep -q 'Require expr' '${A}/CueRCode.net/public_html/.htaccess'"
run_deploy refs/heads/alpha workflow_dispatch ""
check "L3 a dry run of alpha: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "L3 ...and changed no lock on the server" on_server "grep -q 'Require expr' '${A}/CueRCode.net/public_html/.htaccess'"
l3_watch "gate removed by the harness"
run_deploy refs/heads/alpha push "" "REPO=/tmp/repo-nogate"
L3_STATE="$(l3_state)"
check "L3 a program without the gate pushed to alpha: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "L3 ...and alpha was already closed when that program arrived (lock then: ${L3_STATE})" [ "${L3_STATE}" == "closed" ]
check "L3 ...and stays closed to everyone at the end" on_server "grep -qx '    Require all denied' '${A}/CueRCode.net/public_html/.htaccess' && ! grep -q 'Require expr' '${A}/CueRCode.net/public_html/.htaccess'"
l3_watch "siteCopyTesterGate();"
run_deploy refs/heads/alpha push ""
L3_STATE="$(l3_state)"
check "L3 the real program again: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "L3 ...closed while it arrived (lock then: ${L3_STATE})" [ "${L3_STATE}" == "closed" ]
check "L3 ...and the testers-only lock is written last" on_server "head -n 3 '${A}/CueRCode.net/public_html/.htaccess' | grep -q 'TEST COPY LOCK' && grep -q 'Require expr' '${A}/CueRCode.net/public_html/.htaccess'"
check "L3 ...and the upload says so" out_has "written last"
site_get alpha / "${TESTER_KEY}"
check "L3 ...and the tester is let in again (got ${SITE_CODE})" [ "${SITE_CODE}" == "200" ]
on_server "rm -f /tmp/l3-watch.sh /tmp/l3-state"

echo ""
echo "== Result: ${PASSED} passed, ${FAILED} failed =="
if [[ "${FAILED}" -ne 0 ]]; then
    exit 1
fi
