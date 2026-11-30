#!/usr/bin/env bash
# =============================================================================
# 🧪 CueRCode - prove tools/deploy/sftp-deploy.sh against a throwaway SFTP server
# =============================================================================
# Path: tools/deploy/test-sftp-deploy.sh
#
# Needs Docker. Starts three containers and one network and one volume, all
# named with a fresh tag (cuer210-<time>-<random>), and removes ONLY those when
# it ends, however it ends:
#   - an SFTP server (debian:bookworm + openssh-server) holding a pretend
#     service folder /home/deployer/svc;
#   - a client (ubuntu:24.04 + lftp) that runs the real script, with this
#     repository mounted read-only;
#   - a web server (httpd:2.4) reading the same files, to show the test
#     copies are locked to visitors.
# Nothing real is contacted and no real secret is used: the SSH key, the host
# keys and the password are made here and thrown away.
#
# It proves: wrong settings stop the run before anything is written; a dry
# run uploads nothing; server-owned files (credentials, installer lock,
# pictures, backups, logs, certificates, password files, the shared picture
# folder) survive; stale code is removed only from the code folders; an empty
# source folder is never mirrored; the installer reaches alpha only until it
# is installed; the test copies are locked and the live copy is not; password
# sign-in works too.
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
SVC="/home/deployer/svc"

PASSED=0
FAILED=0

# 🧹 Remove only what this run made.
cleanup()
{
    docker rm -f "${SFTPC}" "${CLIENT}" "${WEBC}" > /dev/null 2>&1 || true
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

echo "== Setting up ${TAG} (Docker) =="
docker network create "${NET}" > /dev/null
docker volume create "${VOL}" > /dev/null

# 💻 The client: lftp, ssh, and a throwaway key pair.
docker run -d --name "${CLIENT}" --network "${NET}" -v "${ROOT}:/repo:ro" ubuntu:24.04 sleep infinity > /dev/null
docker exec "${CLIENT}" bash -c 'export DEBIAN_FRONTEND=noninteractive; apt-get update -qq > /dev/null && apt-get install -y -qq lftp openssh-client curl > /dev/null && ssh-keygen -q -t ed25519 -N "" -f /root/deploykey && ssh-keygen -q -t ed25519 -N "" -f /root/otherkey'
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

# 🌐 The web server: reads the uploaded files, obeys their .htaccess files.
docker run -d --name "${WEBC}" --network "${NET}" --network-alias web -v "${VOL}:/srv/home:ro" httpd:2.4 > /dev/null
docker exec "${WEBC}" bash -c '
    conf=/usr/local/apache2/conf/httpd.conf
    sed -i -e "s/^#\(LoadModule rewrite_module\)/\1/" -e "s/^#\(LoadModule headers_module\)/\1/" "${conf}"
    printf "%s\n" "<Directory /srv/home>" "    AllowOverride All" "    Require all granted" "</Directory>" "Alias /site /srv/home/svc" >> "${conf}"
    apachectl -k graceful
'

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

echo ""
echo "== D. Alpha: locked; the installer only until alpha is installed =="
run_deploy refs/heads/alpha push ""
A="${SVC}/alpha"
check "push to alpha: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "alpha/.cuercode-copy says alpha" content_is "${A}/.cuercode-copy" "alpha"
check "alpha's .htaccess starts with the test copy lock" on_server "head -n 3 '${A}/CueRCode.net/public_html/.htaccess' | grep -q 'TEST COPY LOCK'"
check "alpha's lock denies everyone" on_server "grep -q 'Require all denied' '${A}/CueRCode.net/public_html/.htaccess'"
check "alpha's robots.txt disallows everything" on_server "grep -qx 'Disallow: /' '${A}/CueRCode.net/public_html/robots.txt'"
check "alpha gets the installer before it is installed" exists "${A}/CueRCode.net/public_html/install/index.php"
check "...still behind its own deny-all .htaccess" exists "${A}/CueRCode.net/public_html/install/.htaccess"
check "the live copy was not touched by alpha" content_is "${L}/.cuercode-copy" "live"
on_server "printf '' > '${A}/CueRCode.net/_auth_keys/.installed.lock' && chown deployer:deployer '${A}/CueRCode.net/_auth_keys/.installed.lock'"
run_deploy refs/heads/alpha push ""
check "alpha again after the install: finished" [ "${LAST_EXIT}" -eq 0 ]
check "...the installer is removed" missing "${A}/CueRCode.net/public_html/install"
check "...and alpha's installer lock survives" exists "${A}/CueRCode.net/_auth_keys/.installed.lock"

echo ""
echo "== E. Beta and release-candidate =="
run_deploy refs/heads/beta push ""
check "push to beta: finished" [ "${LAST_EXIT}" -eq 0 ]
check "beta is locked" on_server "grep -q 'Require all denied' '${SVC}/beta/CueRCode.net/public_html/.htaccess'"
check "beta never gets the installer" missing "${SVC}/beta/CueRCode.net/public_html/install"
run_deploy refs/heads/release-candidate workflow_dispatch ""
check "release-candidate manual run, default: dry, nothing uploaded" missing "${SVC}/rc"
run_deploy refs/heads/release-candidate workflow_dispatch "false"
check "release-candidate manual run, box unticked: finished" [ "${LAST_EXIT}" -eq 0 ]
check "rc/.cuercode-copy says rc" content_is "${SVC}/rc/.cuercode-copy" "rc"
check "rc is locked" on_server "grep -q 'Require all denied' '${SVC}/rc/CueRCode.net/public_html/.htaccess'"

echo ""
echo "== F. An empty source folder is never mirrored =="
docker exec "${CLIENT}" bash -c 'rm -rf /tmp/repo-empty && mkdir -p /tmp/repo-empty && cp -R /repo/web /repo/tools /tmp/repo-empty/ && find /tmp/repo-empty/web/CueRCode.net/_functions -type f ! -name .gitkeep -delete'
run_deploy refs/heads/main push "" "REPO=/tmp/repo-empty"
check "empty _functions in the source: stopped" [ "${LAST_EXIT}" -ne 0 ]
check "...and says it holds no files" out_has "holds no files"
check "...and the server's _functions is untouched" [ "$(on_server "find '${L}/CueRCode.net/_functions' -type f | wc -l")" == "${FILES_BEFORE}" ]
docker exec "${CLIENT}" bash -c 'rm -rf /tmp/repo-open && mkdir -p /tmp/repo-open && cp -R /repo/web /repo/tools /tmp/repo-open/ && printf "Require all granted\n" > /tmp/repo-open/web/CueRCode.net/public_html/admin/.htaccess'
run_deploy refs/heads/alpha push "" "REPO=/tmp/repo-open"
check "a sub-folder .htaccess that would reopen a test copy: stopped" out_has "lets visitors in"

echo ""
echo "== G. Visitors: test copies locked, live open (real Apache) =="
web_status()
{
    docker exec "${CLIENT}" curl -s -o /dev/null -w '%{http_code}' "http://web/site/$1"
}
check "live robots.txt: 200 (got $(web_status live/CueRCode.net/public_html/robots.txt))" [ "$(web_status live/CueRCode.net/public_html/robots.txt)" == "200" ]
for copy in alpha beta rc; do
    status="$(web_status "${copy}/CueRCode.net/public_html/robots.txt")"
    check "${copy} robots.txt: 403 (got ${status})" [ "${status}" == "403" ]
    status="$(web_status "${copy}/CueRCode.net/public_html/assets/css/")"
    check "${copy} a sub-folder: 403 (got ${status})" [ "${status}" == "403" ]
done
check "alpha sends noindex with its refusal" docker exec "${CLIENT}" bash -c "curl -s -D - -o /dev/null http://web/site/alpha/CueRCode.net/public_html/robots.txt | grep -qi 'X-Robots-Tag: noindex'"

echo ""
echo "== H. Password sign-in =="
on_server "rm -f '${L}/CueRCode.net/public_html/index.php'"
run_deploy refs/heads/main push "" "SFTP_KEY=" "SFTP_PASSWORD=Pw-throwaway-210"
check "password sign-in upload: finished (exit ${LAST_EXIT})" [ "${LAST_EXIT}" -eq 0 ]
check "...and put back a missing file" exists "${L}/CueRCode.net/public_html/index.php"
check "the password never appears in the output" out_lacks "Pw-throwaway-210"

echo ""
echo "== Result: ${PASSED} passed, ${FAILED} failed =="
if [[ "${FAILED}" -ne 0 ]]; then
    exit 1
fi
