<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: the daily link-check cap, the waiting queue and trusted members (#185)
 * ==============================================================================
 *
 * Path: tests/integration/link_checks_real_mysql.php
 *
 * Proves, against a real MySQL or MariaDB server (decisions 0051, 0052, 0053):
 *
 *   A  set-up: install.sql, seed_data.sql and every upgrade (0013 included)
 *   B  the cap: counted before anything is sent; 30 requests at the same
 *      moment from separate processes get exactly the share and no more; the
 *      two shares are separate; a check that was not answered is given back
 *   C  an untrusted member's NEW code when the check cannot be made: saved
 *      "unlinked" and queued, 202, nothing sent to Go2My.Link or Google, no
 *      picture, counted towards the limit
 *   D  an untrusted member's CHANGE: the old, checked destination stays on
 *      Go2My.Link; a newer change replaces the waiting one; switching OFF
 *      never waits; a switch-on waits
 *   E  an outage (not the cap) does the same, and gives the check back
 *   F  trust: granted by a Global Admin (admin change log), a trusted
 *      member's link goes live at once and its check waits; past the
 *      "live and waiting" number theirs wait like everyone's
 *   G  the queue job: not without a declared site copy; nothing while the
 *      share is used up; after the reset each waiting link is checked and
 *      applied exactly as asked (members emailed); harmful ones refused, or
 *      the code suspended when it already went live; two runs at the same
 *      moment apply each link once
 *   H  three failed links pause trust (admin change log, emails); then the
 *      member's links wait; granting it again starts the count afresh
 *   I  a suspension and an account deletion close the waiting changes;
 *      the deletion removes the trust
 *   J  the daily re-check uses only its own share, stops when it is used up
 *      and leaves the codes due; neither share can use up the other
 *   K  a lift that cannot be checked at once goes ahead, its check waits
 *   L  decision 0051: reports about unknown codes lose their personal
 *      details 90 days after they arrive (other reports are not touched)
 *   M  the real pages in child processes: /admin/trust/ (fresh password
 *      needed) and the member page's "waiting" notice
 *   N  "Download my data" includes every dynamic code the member owns, with
 *      nothing internal and nothing about anyone else (#188)
 *   O  nothing waiting is applied for an owner who deleted their account (#190)
 *   P  a code that waits for its check keeps its chosen style (decision 0054)
 *   Q  #193 M1: a member's later direct change replaces an older change still
 *      waiting for its check (also a switch-off), so it is never applied over it
 *   R  #193 M2: one member cannot use up the shared daily checks: their own
 *      daily allowance, room kept for the queue, a daily limit per code
 *   S  #193 L1: an address the service never answers for does not hold up
 *      the queue: the run moves on, and it goes to the back next time
 *   T  #193 L2: a trusted member's "live and waiting" limit holds when their
 *      new codes arrive at the same moment (separate processes)
 *   V  #193 L3: a never-made code suspended then lifted waits for its check again
 *   W  #193 I1, I2: a lift's waiting check is nobody's failed link; a waiting
 *      change dropped for a suspended account is told to the member
 *   X  #193 L4: finished waiting-list entries lose their address after 7 days,
 *      and a deleted account's at once (live ones only once checked)
 *   Y  decision 0056: a trusted member's earlier, replaced address found
 *      harmful: the safe one stays, the member flagged and warned, admins
 *      told; suspended when it is still the code's own (also switched off)
 *   Z5 decision 0067 (#203): past their own checks a trusted member puts at
 *      most N more links live first a day; every go-live-first link is
 *      counted (own checks first), exact at the same moment, given back when
 *      nothing went live, on its own day, untouched by queue retries
 *   Z6 #203 L1, I1, I2: "//login" and a long IPv6 spelling are the same
 *      harmful page (record, replaced?, failed links); the undo limit keeps
 *      its strict form; older answers are never missed
 *   Z7 #203 I3: a code's "checked safe" is only ever about its current
 *      address, noted after its last change
 *   U  decision 0059: one undo a code a day; the third undo within 30 days
 *      starts a 7-day cooling-off (switch-off, suspension, lift and deletion
 *      still act; a Global Admin can end it early); a queued undo counts;
 *      undos at the same moment are counted one at a time
 *
 * Nothing is sent to Google, Go2My.Link or anywhere else: scripted stand-ins
 * answer in-process.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_". Connection details
 *    come only from CUERCODE_IT_DB_* environment variables.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_links CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/link_checks_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#185)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$lcSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $lcKey
 * @return string
 */
function lcEnv(string $lcKey): string
{
    $lcValue = getenv('CUERCODE_IT_DB_' . $lcKey);
    if ($lcValue === false) {
        return '';
    }
    return $lcValue;
}

/**
 * 🔌 Define the database constants the site's start-up reads (the
 *    encryption key is passed to children, so they read the same data).
 *
 * @param string $lcDbName
 * @param string $lcKey
 * @return void
 */
function lcDefineDatabase(string $lcDbName, string $lcKey): void
{
    $lcPort = lcEnv('PORT');
    if ($lcPort === '') {
        $lcPort = '3306';
    }
    define('DB_HOST', lcEnv('HOST'));
    define('DB_PORT', (int) $lcPort);
    define('DB_USER', lcEnv('USER'));
    define('DB_PASS', lcEnv('PASS'));
    define('DB_NAME', $lcDbName);
    define('ENCRYPTION_KEY', $lcKey);
}

// ==============================================================================
// 🎭 A scripted Go2My.Link and a scripted Google Web Risk, in-process
// ==============================================================================
$GLOBALS['lcGo2']  = ['links' => [], 'requests' => []];
$GLOBALS['lcRisk'] = ['listed' => [], 'bad' => [], 'silent' => [], 'down' => false, 'requests' => 0];

/**
 * 🎭 The transport fn_go2mylink.php calls instead of the network.
 *
 * @param array $lcRequest
 * @param int   $lcTimeout
 * @return array
 */
function lcGo2Transport(array $lcRequest, int $lcTimeout): array
{
    $lcFake   = &$GLOBALS['lcGo2'];
    $lcRoute  = substr((string) $lcRequest['url'], strlen('https://go2my.test/api/v1/'));
    $lcMethod = (string) $lcRequest['method'];
    $lcFake['requests'][] = $lcMethod . ' ' . $lcRoute;
    $lcJson = static function (int $lcStatus, array $lcBody): array {
        return ['ok' => true, 'status' => $lcStatus, 'body' => (string) json_encode($lcBody), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
    };
    $lcRow = static function (array $lcLink): array {
        return ['short_code' => $lcLink['code'], 'destination_url' => $lcLink['destination'], 'title' => null, 'is_active' => true, 'click_count' => 0,
                'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00', 'start_date' => null, 'end_date' => null];
    };
    $lcBody = json_decode((string) $lcRequest['body'], true);
    $lcCode = '';
    if (preg_match('#^urls/([A-Za-z0-9_-]+)$#', $lcRoute, $lcMatch) === 1) {
        $lcCode = strtolower($lcMatch[1]);
    }
    if ($lcMethod === 'POST' && $lcRoute === 'urls') {
        $lcNew = (string) $lcBody['custom_code'];
        $lcFake['links'][strtolower($lcNew)] = ['code' => $lcNew, 'destination' => (string) $lcBody['destination_url']];
        return $lcJson(201, ['status' => 'success', 'data' => ['short_code' => $lcNew, 'short_url' => 'https://QRmy.Link/' . $lcNew, 'qr_code_external_uuid' => strtolower((string) $lcBody['qr_external_uuid'])]]);
    }
    if ($lcMethod === 'GET' && $lcCode !== '') {
        if (!isset($lcFake['links'][$lcCode])) {
            return $lcJson(404, ['status' => 'error', 'error' => ['code' => 404, 'message' => 'No such short URL in this account.', 'field' => null]]);
        }
        return $lcJson(200, ['status' => 'success', 'data' => $lcRow($lcFake['links'][$lcCode])]);
    }
    if ($lcMethod === 'PUT' && $lcCode !== '') {
        if (!isset($lcFake['links'][$lcCode])) {
            return $lcJson(404, ['status' => 'error', 'error' => ['code' => 404, 'message' => 'No such short URL in this account.', 'field' => null]]);
        }
        $lcFake['links'][$lcCode]['destination'] = (string) $lcBody['destination_url'];
        return $lcJson(200, ['status' => 'success', 'data' => $lcRow($lcFake['links'][$lcCode])]);
    }
    return $lcJson(404, ['status' => 'error', 'error' => ['code' => 404, 'message' => 'The requested endpoint does not exist.', 'field' => null]]);
}

/**
 * 🎭 The transport fn_url_reputation.php calls instead of Google.
 *
 * @param array $lcRequest
 * @param int   $lcTimeout
 * @return array
 */
function lcRiskTransport(array $lcRequest, int $lcTimeout): array
{
    $GLOBALS['lcRisk']['requests']++;
    if ($GLOBALS['lcRisk']['down'] === true) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'errno' => 28, 'sent' => true];
    }
    $lcUri = '';
    if (preg_match('/[?&]uri=([^&]*)/', (string) $lcRequest['url'], $lcMatch) === 1) {
        $lcUri = rawurldecode($lcMatch[1]);
    }
    // 🤐 #193 L1: an address the service never answers for (a timeout).
    if (in_array($lcUri, $GLOBALS['lcRisk']['silent'], true)) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'errno' => 28, 'sent' => true];
    }
    if (in_array($lcUri, $GLOBALS['lcRisk']['bad'], true)) {
        return ['ok' => true, 'status' => 400, 'body' => '{"error": {"code": 400, "status": "INVALID_ARGUMENT"}}', 'errno' => 0, 'sent' => true];
    }
    if (in_array($lcUri, $GLOBALS['lcRisk']['listed'], true)) {
        return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['threat' => ['threatTypes' => ['MALWARE'], 'expireTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 600)]]), 'errno' => 0, 'sent' => true];
    }
    return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
}

/**
 * ⚙️ The options every flow is given: the two stand-ins (the budget is the
 *    site's own linkCheckBudget(), on the real database).
 *
 * @param array<string, mixed> $lcExtra
 * @return array<string, mixed>
 */
function lcOptions(array $lcExtra = []): array
{
    return array_replace_recursive([
        'go2mylink'  => [
            'settings'  => ['apiBaseUrl' => 'https://go2my.test/api/v1', 'apiKey' => 'g2ml_ItTestAb_' . str_repeat('k', 43), 'keyUnreadable' => false, 'timeout' => 2, 'shortLinkBase' => 'https://QRmy.Link', 'problem' => ''],
            'transport' => 'lcGo2Transport',
            'logger'    => static function (string $lcLine): void {
            },
        ],
        'linkSafety' => [
            'settings'  => ['providers' => ['webrisk' => ['key' => 'AIzaItTestKey' . str_repeat('r', 26), 'unreadable' => false]], 'timeout' => 2, 'listProblem' => ''],
            'transport' => 'lcRiskTransport',
            'logger'    => static function (string $lcLine): void {
            },
        ],
        'siteCopy'    => 'live',
        'commandLine' => true,
    ], $lcExtra);
}

$lcArguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD modes: count checks at the same moment (B), run the queue job (G),
//    render a page (M)
// ==============================================================================
if (isset($lcArguments[0]) && in_array($lcArguments[0], ['--reserve', '--queue', '--render', '--create', '--change'], true)) {
    if (!isset($lcArguments[1], $lcArguments[2], $lcArguments[3]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $lcArguments[1]) !== 1) {
        exit(9);
    }
    lcDefineDatabase($lcArguments[1], $lcArguments[2]);
    if ($lcArguments[0] === '--render') {
        $lcRequest = json_decode((string) base64_decode($lcArguments[3], true), true);
        if (!in_array($lcRequest['page'], ['admin/trust', 'account/dynamic-codes'], true)) {
            exit(9);
        }
        $_SERVER['HTTP_HOST']       = 'cuercode.test';
        $_SERVER['REQUEST_METHOD']  = $lcRequest['method'];
        $_SERVER['REQUEST_URI']     = '/' . $lcRequest['page'] . '/';
        $_SERVER['SCRIPT_NAME']     = '/' . $lcRequest['page'] . '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $lcSiteRoot . 'public_html/' . $lcRequest['page'] . '/index.php';
        $_SERVER['REMOTE_ADDR']     = '203.0.113.201';
        $_SERVER['HTTP_USER_AGENT'] = 'integration-test';
        require_once $lcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
        restore_error_handler();
        restore_exception_handler();
        ini_set('session.save_path', sys_get_temp_dir());
        session_id('cuercode' . bin2hex(random_bytes(8)));
        session_start();
        $_SESSION[CUERCODE_SESSION_TOKEN_KEY]  = $lcRequest['token'];
        $_SESSION[CUERCODE_CSRF_SESSION_KEY]   = $lcRequest['csrf'];
        $_SESSION[CUERCODE_CSRF_TIMESTAMP_KEY] = time();
        if ($lcRequest['reauth'] === true) {
            $_SESSION['cuercode_admin_reauth'] = ['userID' => (int) $lcRequest['userID'], 'sessionHash' => hash('sha256', (string) $lcRequest['token']), 'confirmedAt' => time(), 'lastUsedAt' => time()];
        }
        $_GET  = $lcRequest['get'];
        $_POST = $lcRequest['post'];
        require $lcSiteRoot . 'public_html' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $lcRequest['page']) . DIRECTORY_SEPARATOR . 'index.php';
        exit(0);
    }
    require_once $lcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
    restore_error_handler();
    if ($lcArguments[0] === '--create') {
        // 🏃 #193 L2: one trusted member's new code, all children at the
        //    same moment (the day's share is used up, so it cannot be checked).
        $lcGo = (float) $lcArguments[3];
        while (microtime(true) < $lcGo) {
            usleep(1000);
        }
        $lcMade = createDynamicRedirectForOwner((int) ($lcArguments[4] ?? 0), 'https://example.com/t-race-' . bin2hex(random_bytes(4)), lcOptions());
        echo json_encode(['http' => (int) $lcMade['httpCode'], 'ok' => $lcMade['ok']]);
        exit(0);
    }
    if ($lcArguments[0] === '--change') {
        // 🏃 Decision 0059: one member's change of one code, all children at
        //    the same moment.
        $lcGo = (float) $lcArguments[3];
        while (microtime(true) < $lcGo) {
            usleep(1000);
        }
        // 🎭 This child's stand-in Go2My.Link knows the code (made by the parent).
        $GLOBALS['lcGo2']['links'][strtolower((string) ($lcArguments[7] ?? ''))] = ['code' => (string) ($lcArguments[7] ?? ''), 'destination' => (string) ($lcArguments[8] ?? '')];
        $lcChanged = dynamicQrChangeForOwner((int) ($lcArguments[4] ?? 0), (string) ($lcArguments[5] ?? ''), ['destination_url' => (string) ($lcArguments[6] ?? '')], lcOptions());
        echo json_encode(['http' => (int) $lcChanged['httpCode'], 'code' => (string) $lcChanged['errorCode']]);
        exit(0);
    }
    if ($lcArguments[0] === '--reserve') {
        // ⏱️ Start together: wait for the shared moment, then try at once.
        $lcGo = (float) $lcArguments[3];
        while (microtime(true) < $lcGo) {
            usleep(1000);
        }
        $lcGot = linkCheckBudget('reserve', 'queued');
        echo json_encode(['got' => $lcGot]);
        exit(0);
    }
    $lcGo = (float) $lcArguments[3];
    while (microtime(true) < $lcGo) {
        usleep(1000);
    }
    $lcRun = linkCheckProcessQueue(lcOptions());
    echo json_encode(['run' => $lcRun, 'posts' => count(array_filter($GLOBALS['lcGo2']['requests'], static function (string $lcR): bool {
        return str_starts_with($lcR, 'POST ');
    }))]);
    exit(0);
}

// ==============================================================================
// 🛡️ Safety, then a fresh database
// ==============================================================================
$lcDbName = lcEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $lcDbName) !== 1) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (lcEnv('HOST') === '' || lcEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$lcPort = lcEnv('PORT');
if ($lcPort === '') {
    $lcPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$lcServer   = null;
$lcDeadline = microtime(true) + 120;
$lcLastErr  = '';
while ($lcServer === null && microtime(true) < $lcDeadline) {
    try {
        $lcServer = new \mysqli(lcEnv('HOST'), lcEnv('USER'), lcEnv('PASS'), '', (int) $lcPort);
    } catch (\Throwable $lcError) {
        $lcLastErr = $lcError->getMessage();
        usleep(500000);
    }
}
if ($lcServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $lcLastErr . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $lcServer->server_info . PHP_EOL;

$lcServer->query('DROP DATABASE IF EXISTS `' . $lcDbName . '`');
$lcServer->query('CREATE DATABASE `' . $lcDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$lcServer->select_db($lcDbName);
foreach (['install.sql', 'seed_data.sql'] as $lcSqlFile) {
    $lcServer->multi_query((string) file_get_contents($lcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $lcSqlFile));
    do {
        $lcStored = $lcServer->store_result();
        if ($lcStored instanceof \mysqli_result) {
            $lcStored->free();
        }
    } while ($lcServer->more_results() && $lcServer->next_result());
}
$lcServer->close();

$lcErrorLog = tempnam(sys_get_temp_dir(), 'cuercode_it_lc_');
ini_set('log_errors', '1');
ini_set('error_log', $lcErrorLog);

$lcKey = bin2hex(random_bytes(16));
lcDefineDatabase($lcDbName, $lcKey);
require_once $lcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_link_checks.php';
require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_changes.php';
restore_error_handler();
ini_set('display_errors', 'stderr');
set_exception_handler(static function (\Throwable $lcError): void {
    fwrite(STDERR, 'Integration check crashed: ' . get_class($lcError) . ': ' . $lcError->getMessage() . ' at ' . $lcError->getFile() . ':' . $lcError->getLine() . PHP_EOL);
    exit(1);
});
$_SERVER['REMOTE_ADDR']     = '203.0.113.62';
$_SERVER['HTTP_USER_AGENT'] = 'integration-check';

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$GLOBALS['lcFailures'] = 0;
$GLOBALS['lcChecks']   = 0;

/**
 * ✅ One check.
 *
 * @param bool   $lcPassed
 * @param string $lcWhat
 * @return void
 */
function lcCheck(bool $lcPassed, string $lcWhat): void
{
    $GLOBALS['lcChecks']++;
    if (!$lcPassed) {
        $GLOBALS['lcFailures']++;
        echo '    FAIL ' . $lcWhat . PHP_EOL;
        return;
    }
    echo '    ok   ' . $lcWhat . PHP_EOL;
}

/**
 * 🗄️ Rows from a query.
 *
 * @param string $lcSql
 * @param string $lcTypes
 * @param array  $lcParams
 * @return array<int, array<string, mixed>>
 */
function lcRows(string $lcSql, string $lcTypes = '', array $lcParams = []): array
{
    $lcStmt = dbQuery($lcSql, $lcTypes, $lcParams);
    $lcOut  = $lcStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $lcStmt->close();
    return $lcOut;
}

/**
 * 🗄️ Run a statement.
 *
 * @param string $lcSql
 * @param string $lcTypes
 * @param array  $lcParams
 * @return void
 */
function lcExec(string $lcSql, string $lcTypes = '', array $lcParams = []): void
{
    $lcStmt = dbQuery($lcSql, $lcTypes, $lcParams);
    $lcStmt->close();
}

/**
 * 👤 A new account; returns its number.
 *
 * @param string $lcName
 * @param int    $lcRole
 * @return int
 */
function lcUser(string $lcName, int $lcRole = 3): int
{
    $lcEmail = 'lc-' . $lcName . '@lc.cuercode.invalid';
    lcExec('INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, ?, ?, ?, ?)', 'ssssis', [$lcEmail, password_hash('Lc-pass-' . $lcName, PASSWORD_DEFAULT), 'active', '2026-11-01 09:00:00', $lcRole, 'LC ' . $lcName]);
    $lcId = (int) lcRows('SELECT `userID` FROM `tblUsers` WHERE `email` = ?', 's', [$lcEmail])[0]['userID'];
    lcExec("INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (?, 'dynamic_codes', 50, 'integration test')", 'i', [$lcId]);
    featuresCacheStore('clear', 'limit_override:' . $lcId . ':dynamic_codes');
    return $lcId;
}

/**
 * 🔢 A setting, saved (made if missing) and the request cache forgotten.
 *
 * @param string $lcKey
 * @param string $lcValue
 * @return void
 */
function lcSetting(string $lcKey, string $lcValue): void
{
    lcExec("INSERT INTO `tblSettings` (`settingGroup`, `settingKey`, `settingValue`, `settingType`, `isSensitive`, `isEditable`, `description`) VALUES ('link_safety', ?, ?, 'string', 0, 1, 'integration test') ON DUPLICATE KEY UPDATE `settingValue` = ?", 'sss', [$lcKey, $lcValue, $lcValue]);
    clearConfigCache();
}

/**
 * 🔎 One code's row.
 *
 * @param int $lcId
 * @return array<string, mixed>
 */
function lcCode(int $lcId): array
{
    return lcRows('SELECT `redirectID`, `redirectUUID`, `shortCode`, `syncState`, `lastSyncError`, `destinationURL`, `isActive`, `disabledReason`, `suspendedAt`, `safetyVerdict`, `safetyCheckedAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$lcId])[0];
}

/**
 * 🌐 Where the stand-in Go2My.Link points a code now ('' = it has no link).
 *
 * @param array $lcRow
 * @return string
 */
function lcRemote(array $lcRow): string
{
    $lcKey = strtolower((string) $lcRow['shortCode']);
    if (!isset($GLOBALS['lcGo2']['links'][$lcKey])) {
        return '';
    }
    return (string) $GLOBALS['lcGo2']['links'][$lcKey]['destination'];
}

/**
 * ⏳ The queue rows of one code, oldest first.
 *
 * @param int $lcId
 * @return array<int, array<string, mixed>>
 */
function lcQueue(int $lcId): array
{
    return lcRows('SELECT `queueID`, `destinationURL`, `occasion`, `wantActive`, `wentLive`, `requestedByUserID`, `status`, `lastReason` FROM `tblLinkCheckQueue` WHERE `redirectID` = ? ORDER BY `queueID`', 'i', [$lcId]);
}

/**
 * 🔢 Today's use of the cap.
 *
 * @return array{newChecks: int, recheckChecks: int}
 */
function lcUsage(): array
{
    $lcRow = lcRows('SELECT COALESCE(MAX(`newChecks`), 0) AS `n`, COALESCE(MAX(`recheckChecks`), 0) AS `r` FROM `tblLinkCheckUsage` WHERE `usageDate` = UTC_DATE()');
    return ['newChecks' => (int) $lcRow[0]['n'], 'recheckChecks' => (int) $lcRow[0]['r']];
}

/**
 * 🔢 Set today's use of the cap directly (to "use it up").
 *
 * @param int $lcNew
 * @param int $lcRecheck
 * @return void
 */
function lcSetUsage(int $lcNew, int $lcRecheck): void
{
    lcExec('INSERT INTO `tblLinkCheckUsage` (`usageDate`, `newChecks`, `recheckChecks`) VALUES (UTC_DATE(), ?, ?) ON DUPLICATE KEY UPDATE `newChecks` = ?, `recheckChecks` = ?', 'iiii', [$lcNew, $lcRecheck, $lcNew, $lcRecheck]);
}

/**
 * 📬 Emails queued to an address since a queue id.
 *
 * @param string $lcTo
 * @param int    $lcAfter
 * @return array<int, array<string, mixed>>
 */
function lcEmails(string $lcTo, int $lcAfter): array
{
    return lcRows('SELECT `emailID`, `subject`, `paramsJSON` FROM `tblEmailQueue` WHERE `toAddress` = ? AND `emailID` > ? ORDER BY `emailID`', 'si', [$lcTo, $lcAfter]);
}

/**
 * 📬 The newest email queue id (0 when none).
 *
 * @return int
 */
function lcLastEmailId(): int
{
    return (int) lcRows('SELECT COALESCE(MAX(`emailID`), 0) AS `last` FROM `tblEmailQueue`')[0]['last'];
}

/**
 * 👶 Start N copies of this script in a child mode, all released at the same
 *    moment, and collect what each printed.
 *
 * @param string $lcMode   --reserve or --queue
 * @param int    $lcCount
 * @param string $lcDbName
 * @param string $lcKey
 * @param array<int, string> $lcExtra More arguments for each child
 * @return array<int, array<string, mixed>>
 */
function lcChildren(string $lcMode, int $lcCount, string $lcDbName, string $lcKey, array $lcExtra = []): array
{
    $lcGo = (string) (microtime(true) + 1.5);
    $lcProcs = [];
    for ($lcI = 0; $lcI < $lcCount; $lcI++) {
        $lcPipes = [];
        $lcProc = proc_open(array_merge([PHP_BINARY, __FILE__, $lcMode, $lcDbName, $lcKey, $lcGo], $lcExtra), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lcPipes, null, getenv());
        fclose($lcPipes[0]);
        $lcProcs[] = [$lcProc, $lcPipes];
    }
    $lcOut = [];
    foreach ($lcProcs as $lcProcPair) {
        $lcText = (string) stream_get_contents($lcProcPair[1][1]);
        $lcErr  = (string) stream_get_contents($lcProcPair[1][2]);
        fclose($lcProcPair[1][1]);
        fclose($lcProcPair[1][2]);
        proc_close($lcProcPair[0]);
        $lcDecoded = json_decode(trim($lcText), true);
        if (!is_array($lcDecoded)) {
            $lcDecoded = ['error' => substr($lcText . $lcErr, 0, 300)];
        }
        $lcOut[] = $lcDecoded;
    }
    return $lcOut;
}

/**
 * 👶 Start one --change child per argument list, ALL released at the same
 *    moment (unlike two lcChildren() calls one after the other).
 *
 * @param array<int, array<int, string>> $lcArgumentLists
 * @param string                         $lcDbName
 * @param string                         $lcKey
 * @return array<int, array<string, mixed>>
 */
function lcChildrenMixed(array $lcArgumentLists, string $lcDbName, string $lcKey): array
{
    $lcGo = (string) (microtime(true) + 1.5);
    $lcProcs = [];
    foreach ($lcArgumentLists as $lcExtra) {
        $lcPipes = [];
        $lcProc = proc_open(array_merge([PHP_BINARY, __FILE__, '--change', $lcDbName, $lcKey, $lcGo], $lcExtra), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lcPipes, null, getenv());
        fclose($lcPipes[0]);
        $lcProcs[] = [$lcProc, $lcPipes];
    }
    $lcOut = [];
    foreach ($lcProcs as $lcProcPair) {
        $lcText = (string) stream_get_contents($lcProcPair[1][1]);
        $lcErr  = (string) stream_get_contents($lcProcPair[1][2]);
        fclose($lcProcPair[1][1]);
        fclose($lcProcPair[1][2]);
        proc_close($lcProcPair[0]);
        $lcDecoded = json_decode(trim($lcText), true);
        if (!is_array($lcDecoded)) {
            $lcDecoded = ['error' => substr($lcText . $lcErr, 0, 300)];
        }
        $lcOut[] = $lcDecoded;
    }
    return $lcOut;
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;

// ==============================================================================
// A. Set-up
// ==============================================================================
echo PHP_EOL . 'A. Set-up' . PHP_EOL;
$lcUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
lcCheck($lcUpgrade['status'] === 'ok', 'every database upgrade applied, 0013 included (' . (string) $lcUpgrade['status'] . ')');
lcCheck(linkCheckUpgrade0013Ready(true) === true, 'upgrade 0013: tblLinkCheckUsage, tblLinkCheckQueue and tblLinkTrust exist');
lcExec("UPDATE `tblSettings` SET `settingValue` = 'https://cuercode.net' WHERE `settingKey` = 'site_url'");
lcExec("UPDATE `tblSettings` SET `settingValue` = 'https://QRmy.Link' WHERE `settingKey` = 'dynamic_redirect_base_url'");
lcExec("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` IN ('dynamic_qr_enabled', 'email_enabled')");
clearConfigCache();
lcSetting('link_check_cap_per_day', '20');
lcSetting('link_check_recheck_share_percent', '50');
$lcSettings = linkCheckSettings();
lcCheck($lcSettings['newLimit'] === 10 && $lcSettings['recheckLimit'] === 10, 'a daily cap of 20, half for the re-check: 10 checks a day each (Global Admin settings)');
$lcAmy   = lcUser('amy');
$lcTia   = lcUser('tia');
$lcAdmin = lcUser('admin', 1);
$lcAdminRow = ['userID' => $lcAdmin, 'email' => 'lc-admin@lc.cuercode.invalid', 'displayName' => 'LC admin', 'sessionHash' => '', 'hasPassword' => true];
$lcAmyEmail = 'lc-amy@lc.cuercode.invalid';
$lcTiaEmail = 'lc-tia@lc.cuercode.invalid';

// ==============================================================================
// B. The cap
// ==============================================================================
echo PHP_EOL . 'B. The cap: counted before sending, exact under requests at the same moment' . PHP_EOL;
$GLOBALS['lcRisk']['requests'] = 0;
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/b-first', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcUsage()['newChecks'] === 1 && $GLOBALS['lcRisk']['requests'] === 1, 'one code made: one check sent, and one counted against today\'s share for new destinations');
lcExec('DELETE FROM `tblLinkCheckUsage`');
$lcRaced = lcChildren('--reserve', 30, $lcDbName, $lcKey);
$lcGot = 0;
$lcBroken = 0;
foreach ($lcRaced as $lcChild) {
    if (isset($lcChild['got']) && is_string($lcChild['got']) && $lcChild['got'] !== '') {
        $lcGot++;
    } elseif (!isset($lcChild['got'])) {
        $lcBroken++;
    }
}
lcCheck($lcBroken === 0 && $lcGot === 10 && lcUsage()['newChecks'] === 10, '30 separate processes asking at the same moment for waiting links: EXACTLY 10 got a check (the share), the count says 10 - the cap holds (' . $lcGot . ' got one, ' . $lcBroken . ' broken)');
lcCheck(linkCheckBudget('reserve', 'queued') === '' && linkCheckBudget('reserve', 'create') === '' && lcUsage()['newChecks'] === 10, '...and one more is refused');
lcExec('DELETE FROM `tblLinkCheckUsage`');
$lcDirectGot = 0;
for ($lcI = 0; $lcI < 10; $lcI++) {
    if (linkCheckBudget('reserve', 'create') !== '') {
        $lcDirectGot++;
    }
}
lcCheck($lcDirectGot === 8 && linkCheckBudget('reserve', 'queued') !== '' && lcUsage()['newChecks'] === 9, '#193 M2: checks made straight away stop at 8 of the 10 (20% kept for the queue by default); a waiting link still gets one');
lcExec('DELETE FROM `tblLinkCheckUsage`');
$lcRecheckGot = 0;
for ($lcI = 0; $lcI < 12; $lcI++) {
    if (linkCheckBudget('reserve', 'recheck') !== '') {
        $lcRecheckGot++;
    }
}
lcCheck($lcRecheckGot === 10 && lcUsage()['recheckChecks'] === 10, 'the daily re-check has its OWN share: 10 more for it, even with the other share used up');
$lcDay = (string) lcRows('SELECT UTC_DATE() AS `d`')[0]['d'];
linkCheckBudget('release', 'recheck', $lcDay);
lcCheck(lcUsage()['recheckChecks'] === 9, 'a check that was not answered is given back');

// ==============================================================================
// C. An untrusted member's NEW code when it cannot be checked
// ==============================================================================
echo PHP_EOL . 'C. An untrusted member\'s new code waits for its check' . PHP_EOL;
lcSetUsage(10, 0);
$GLOBALS['lcRisk']['requests'] = 0;
$GLOBALS['lcGo2']['requests']  = [];
$lcHeldBefore = dynamicQrCountHeldCodes($lcAmy);
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/c-new', lcOptions());
$lcC = (int) $lcOut['row']['redirectID'];
$lcRowC = lcCode($lcC);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && str_contains($lcOut['message'], 'waiting for its link-safety check'), 'the share used up: 202, "waiting for its link-safety check" in plain words');
lcCheck($lcRowC['syncState'] === 'unlinked' && $GLOBALS['lcGo2']['requests'] === [] && $GLOBALS['lcRisk']['requests'] === 0 && lcRemote($lcRowC) === '', '...saved "unlinked": NOTHING sent to Go2My.Link (nobody can reach it) and nothing to Google');
$lcQueueC = lcQueue($lcC);
lcCheck(count($lcQueueC) === 1 && $lcQueueC[0]['status'] === 'waiting' && (int) $lcQueueC[0]['wentLive'] === 0 && $lcQueueC[0]['occasion'] === 'create' && (int) $lcQueueC[0]['requestedByUserID'] === $lcAmy, '...queued: waiting, not live, a new code, asked for by Amy');
lcCheck(dynamicQrCountHeldCodes($lcAmy) === $lcHeldBefore + 1 && !dynamicQrRowIsPrintable(fetchRedirectRowById($lcC)), '...it counts towards her limit, and its picture can never be drawn');
lcCheck(dynamicQrPublicViewWithQueue(fetchRedirectRowById($lcC))['state'] === 'awaiting_check', '...the API shows it as "awaiting_check"');
$lcChangeWaiting = dynamicQrChangeForOwner($lcAmy, (string) $lcRowC['redirectUUID'], ['destination_url' => 'https://example.com/c-other'], lcOptions());
lcCheck(!$lcChangeWaiting['ok'] && $lcChangeWaiting['errorCode'] === 'REDIRECT_NOT_READY', '...and it cannot be changed while it waits (409 REDIRECT_NOT_READY)');

// ==============================================================================
// D. An untrusted member's CHANGE when it cannot be checked
// ==============================================================================
echo PHP_EOL . 'D. An untrusted member\'s change waits; the old, checked destination stays live' . PHP_EOL;
lcSetUsage(0, 0);
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/d-old', lcOptions());
$lcD = (int) $lcOut['row']['redirectID'];
$lcRowD = lcCode($lcD);
lcCheck($lcOut['ok'] && lcRemote($lcRowD) === 'https://example.com/d-old' && $lcRowD['safetyVerdict'] === 'safe', 'setup: a working code, checked, live at d-old');
lcSetUsage(10, 0);
$GLOBALS['lcGo2']['requests'] = [];
$lcOut = dynamicQrChangeForOwner($lcAmy, (string) $lcRowD['redirectUUID'], ['destination_url' => 'https://evil.example/d-new'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && str_contains($lcOut['message'], 'keeps sending people to its current destination'), 'a change with the share used up: 202, and the member is told the code keeps its current destination');
lcCheck(lcCode($lcD)['destinationURL'] === 'https://example.com/d-old' && lcRemote($lcRowD) === 'https://example.com/d-old' && $GLOBALS['lcGo2']['requests'] === [], '...the unchecked new destination is NOT live: the row and Go2My.Link still say d-old, nothing was sent');
$lcView = dynamicQrPublicViewWithQueue(fetchRedirectRowById($lcD));
lcCheck($lcView['state'] === 'active' && $lcView['destination_url'] === 'https://example.com/d-old' && $lcView['pending_check']['destination_url'] === 'https://evil.example/d-new', '...the API: still active on d-old, pending_check holds the waiting destination');
dynamicQrChangeForOwner($lcAmy, (string) $lcRowD['redirectUUID'], ['destination_url' => 'https://example.com/d-newer'], lcOptions());
$lcQueueD = lcQueue($lcD);
lcCheck(count($lcQueueD) === 2 && $lcQueueD[0]['status'] === 'superseded' && $lcQueueD[1]['status'] === 'waiting' && $lcQueueD[1]['destinationURL'] === 'https://example.com/d-newer', 'a newer change REPLACES the waiting one (only the newest is ever applied, so the older is never checked)');
$lcOut = createDynamicRedirectForOwner($lcTia, 'https://example.com/d-off-test', lcOptions(['linkSafety' => ['budget' => static function (string $a, string $o, string $d): string {
    return '2026-01-01';
}]]));
$lcDoff = (int) $lcOut['row']['redirectID'];
$lcRowDoff = lcCode($lcDoff);
$lcOut = dynamicQrChangeForOwner($lcTia, (string) $lcRowDoff['redirectUUID'], ['destination_url' => 'https://example.com/d-off-new', 'active' => false], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && (int) lcCode($lcDoff)['isActive'] === 0 && lcRemote($lcRowDoff) === 'https://cuercode.net/unavailable/?code=' . $lcRowDoff['shortCode'], 'switching OFF never waits: with a new destination in the same request the code is switched off at once (Go2My.Link on the neutral page)...');
$lcQueueDoff = lcQueue($lcDoff);
lcCheck(lcCode($lcDoff)['destinationURL'] === 'https://example.com/d-off-test' && count($lcQueueDoff) === 1 && (int) $lcQueueDoff[0]['wantActive'] === 0 && $lcQueueDoff[0]['destinationURL'] === 'https://example.com/d-off-new', '...and only the new destination waits (to stay off when applied)');
$lcOut = dynamicQrChangeForOwner($lcTia, (string) $lcRowDoff['redirectUUID'], ['active' => true], lcOptions());
$lcQueueDoff = lcQueue($lcDoff);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && (int) lcCode($lcDoff)['isActive'] === 0 && $lcQueueDoff[1]['occasion'] === 'switch_on' && $lcQueueDoff[0]['status'] === 'superseded', 'switching back ON waits for the check: the code stays off; it replaces the waiting change');

// ==============================================================================
// E. An outage
// ==============================================================================
echo PHP_EOL . 'E. The service not answering does the same, and gives the check back' . PHP_EOL;
lcSetUsage(0, 0);
$GLOBALS['lcRisk']['down'] = true;
$GLOBALS['lcGo2']['requests'] = [];
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/e-down', lcOptions());
$lcE = (int) $lcOut['row']['redirectID'];
$GLOBALS['lcRisk']['down'] = false;
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && lcCode($lcE)['syncState'] === 'unlinked' && $GLOBALS['lcGo2']['requests'] === [] && str_contains($lcOut['message'], 'not answering'), 'Google not answering: an untrusted member\'s new code WAITS too (it is no longer let through unchecked)');
lcCheck(lcUsage()['newChecks'] === 0, '...and the check that was not answered was given back (a long outage cannot use up the day)');

// ==============================================================================
// F. Trust
// ==============================================================================
echo PHP_EOL . 'F. A trusted member\'s link goes live first and is checked later' . PHP_EOL;
$lcNotAdmin = ['userID' => $lcAmy, 'email' => $lcAmyEmail, 'displayName' => 'LC amy', 'sessionHash' => '', 'hasPassword' => true];
lcCheck(adminLinkTrustChange($lcNotAdmin, $lcTia, 'grant', 'I say so')['ok'] === false && !linkTrustIsTrusted($lcTia), 'only a Global Admin can grant trust');
lcCheck(adminLinkTrustChange($lcAdminRow, $lcTia, 'grant', '  ')['ok'] === false, '...with a written reason');
$lcGrant = adminLinkTrustChange($lcAdminRow, $lcTia, 'grant', 'Known business customer');
$lcAuditF = lcRows("SELECT `actorUserID`, `reason`, `changesJSON` FROM `tblAdminAuditLog` WHERE `action` = 'link_trust.update' AND `entityKey` = ?", 's', [(string) $lcTia]);
lcCheck($lcGrant['ok'] && linkTrustIsTrusted($lcTia) && count($lcAuditF) === 1 && (int) $lcAuditF[0]['actorUserID'] === $lcAdmin && str_contains((string) $lcAuditF[0]['changesJSON'], 'trusted'), 'a Global Admin grants trust: saved, and in the admin change log with the reason');
lcSetUsage(10, 0);
$GLOBALS['lcGo2']['requests'] = [];
$GLOBALS['lcRisk']['requests'] = 0;
$lcOut = createDynamicRedirectForOwner($lcTia, 'https://example.com/f-live', lcOptions());
$lcF = (int) $lcOut['row']['redirectID'];
$lcRowF = lcCode($lcF);
$lcQueueF = lcQueue($lcF);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && $lcRowF['syncState'] === 'active' && lcRemote($lcRowF) === 'https://example.com/f-live' && $GLOBALS['lcRisk']['requests'] === 0, 'the share used up, a TRUSTED member: the code is made and live at once (200), no check sent');
lcCheck(count($lcQueueF) === 1 && (int) $lcQueueF[0]['wentLive'] === 1 && $lcQueueF[0]['status'] === 'waiting', '...and its check waits in the queue, marked as already live');
$lcOut = dynamicQrChangeForOwner($lcTia, (string) $lcRowF['redirectUUID'], ['destination_url' => 'https://evil.example/f-swapped'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote($lcRowF) === 'https://evil.example/f-swapped' && count(lcQueue($lcF)) === 2 && (int) lcQueue($lcF)[1]['wentLive'] === 1, 'a trusted member\'s change goes live at once too; BOTH live destinations are kept in the queue (each one people were sent to is checked)');
lcSetting('link_trust_waiting_max', '2');
$lcOut = dynamicQrChangeForOwner($lcTia, (string) $lcRowF['redirectUUID'], ['destination_url' => 'https://example.com/f-third'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && lcRemote($lcRowF) === 'https://evil.example/f-swapped', 'with 2 of theirs already live and waiting (the setting), the next one waits like everyone\'s (202, not live)');
lcSetting('link_trust_waiting_max', '20');

// ==============================================================================
// G. The queue job
// ==============================================================================
echo PHP_EOL . 'G. The every-minute job checks what waits' . PHP_EOL;
$GLOBALS['lcRisk']['requests'] = 0;
$lcNoCopy = linkCheckProcessQueue(lcOptions(['siteCopy' => 'unknown']));
lcCheck($lcNoCopy['ok'] && $lcNoCopy['skipped'] === 'copy_unknown' && $lcNoCopy['left'] > 0 && $GLOBALS['lcRisk']['requests'] === 0 && str_contains(implode(' ', linkCheckProcessQueueLines($lcNoCopy)), 'CUERCODE_SITE_COPY'), 'a cron run that does not declare its site copy: nothing sent to Google (#181), and it says how to fix the line');
$lcFull = linkCheckProcessQueue(lcOptions());
lcCheck($lcFull['ok'] && $lcFull['reason'] === 'cap_reached' && $GLOBALS['lcRisk']['requests'] === 0 && lcQueue($lcC)[0]['status'] === 'waiting', 'the share still used up: nothing is checked, everything still waits ("after midnight")');
lcExec('UPDATE `tblLinkCheckUsage` SET `usageDate` = DATE_SUB(`usageDate`, INTERVAL 1 DAY)');
$GLOBALS['lcRisk']['listed'] = ['https://evil.example/f-swapped'];
$GLOBALS['lcRisk']['bad']    = [];
lcSetting('link_check_cap_per_day', '200');
$lcBefore = lcLastEmailId();
$GLOBALS['lcGo2']['requests'] = [];
$lcRun = linkCheckProcessQueue(lcOptions());
lcSetting('link_check_cap_per_day', '20');
lcCheck($lcRun['ok'] && $lcRun['looked'] >= 6 && $lcRun['left'] === 0, 'after the reset (a new day): every waiting destination is checked in one run (' . json_encode($lcRun) . ')');
$lcRowC = lcCode($lcC);
lcCheck($lcRowC['syncState'] === 'active' && lcRemote($lcRowC) === 'https://example.com/c-new' && lcQueue($lcC)[0]['status'] === 'safe', 'C: the waiting new code passed: made on Go2My.Link and working now');
lcCheck(count(array_filter(lcEmails($lcAmyEmail, $lcBefore), static function (array $lcMail): bool {
    return str_contains((string) $lcMail['subject'], 'passed its safety check');
})) >= 1, '...and Amy is emailed that it passed');
lcCheck(lcCode($lcD)['destinationURL'] === 'https://example.com/d-newer' && lcRemote($lcRowD) === 'https://example.com/d-newer' && lcQueue($lcD)[1]['status'] === 'safe', 'D: the waiting change passed: applied exactly as asked (row and Go2My.Link now d-newer)');
lcCheck(lcQueue($lcD)[0]['status'] === 'superseded', '...the replaced one was never checked or applied');
lcCheck((int) lcCode($lcDoff)['isActive'] === 1 && lcRemote($lcRowDoff) === 'https://example.com/d-off-test', 'the waiting switch-on passed: the code is on again at its checked destination');
lcCheck(lcCode($lcE)['syncState'] === 'active', 'E: the code that waited through the outage is made now');
$lcRowF = lcCode($lcF);
lcCheck($lcRowF['suspendedAt'] !== null && lcQueue($lcF)[1]['status'] === 'unsafe', 'F: a trusted member\'s destination that went live and is now found harmful SUSPENDS the code');
lcCheck(lcRemote($lcRowF) === 'https://cuercode.net/unavailable/?code=' . $lcRowF['shortCode'], '...and Go2My.Link is pointed at the neutral page');
lcCheck(lcQueue($lcF)[2]['status'] === 'cancelled', '...and the change of theirs still waiting on that code is closed (never made on a suspended code)');

// ❌ Harmful and not-checkable waiting destinations are refused, and the member told.
lcSetUsage(10, 0);
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://evil.example/g-bad', lcOptions());
$lcGbad = (int) $lcOut['row']['redirectID'];
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/g-odd', lcOptions());
$lcGodd = (int) $lcOut['row']['redirectID'];
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/g-live', lcOptions(['linkSafety' => ['budget' => static function (string $a, string $o, string $d): string {
    return '2026-01-01';
}]]));
$lcGlive = (int) $lcOut['row']['redirectID'];
dynamicQrChangeForOwner($lcAmy, (string) lcCode($lcGlive)['redirectUUID'], ['destination_url' => 'https://evil.example/g-change'], lcOptions());
lcExec('DELETE FROM `tblLinkCheckUsage`');
$GLOBALS['lcRisk']['listed'] = ['https://evil.example/g-bad', 'https://evil.example/g-change'];
$GLOBALS['lcRisk']['bad']    = ['https://example.com/g-odd'];
$lcBefore = lcLastEmailId();
$GLOBALS['lcGo2']['requests'] = [];
linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcGbad)['syncState'] === 'failed' && lcQueue($lcGbad)[0]['status'] === 'unsafe' && $GLOBALS['lcGo2']['requests'] === [], 'a waiting new code found harmful is refused: marked "not made" (it stops counting), and NOTHING was ever sent to Go2My.Link');
lcCheck(lcCode($lcGodd)['syncState'] === 'failed' && lcQueue($lcGodd)[0]['status'] === 'not_checkable', 'one the service refuses as not valid is refused the same way');
lcCheck(lcCode($lcGlive)['destinationURL'] === 'https://example.com/g-live' && lcRemote(lcCode($lcGlive)) === 'https://example.com/g-live' && lcCode($lcGlive)['suspendedAt'] === null && lcQueue($lcGlive)[0]['status'] === 'unsafe', 'a waiting harmful CHANGE is refused: the code keeps its checked destination, and is not suspended (the harmful one never went live)');
$lcAmyMail = implode(' ', array_column(lcEmails($lcAmyEmail, $lcBefore), 'paramsJSON'));
lcCheck(str_contains($lcAmyMail, 'did not pass its link-safety check, so it was not made') && str_contains($lcAmyMail, 'could not check this address') && str_contains($lcAmyMail, 'still sends people to its earlier destination'), 'Amy is told in plain words each time: not made (harmful), not made (cannot be checked), change refused (the code is as it was)');

// 🏃 Two runs at the same moment make each waiting code once.
lcSetUsage(10, 0);
$lcRaceIds = [];
for ($lcI = 0; $lcI < 4; $lcI++) {
    $lcRaceIds[] = (int) createDynamicRedirectForOwner($lcAmy, 'https://example.com/g-race-' . $lcI, lcOptions())['row']['redirectID'];
}
lcExec('DELETE FROM `tblLinkCheckUsage`');
$lcRuns = lcChildren('--queue', 2, $lcDbName, $lcKey);
$lcPosts = 0;
$lcBusy = 0;
foreach ($lcRuns as $lcChildRun) {
    if (isset($lcChildRun['posts'])) {
        $lcPosts += (int) $lcChildRun['posts'];
    }
    if (isset($lcChildRun['run']['skipped']) && $lcChildRun['run']['skipped'] === 'busy') {
        $lcBusy++;
    }
}
$lcRaceStates = [];
foreach ($lcRaceIds as $lcRaceId) {
    $lcRaceStates[] = lcCode($lcRaceId)['syncState'] . '/' . implode(',', array_column(lcQueue($lcRaceId), 'status'));
}
lcCheck($lcPosts === 4 && array_unique($lcRaceStates) === ['active/safe'], 'two queue runs at the SAME moment (separate processes): each of the 4 waiting codes was made exactly once on Go2My.Link (' . $lcPosts . ' creates; ' . $lcBusy . ' run found the other one working)');

// ==============================================================================
// H. Failed links pause trust
// ==============================================================================
echo PHP_EOL . 'H. Three failed links pause trust until a Global Admin reviews it' . PHP_EOL;
lcExec('DELETE FROM `tblLinkSafetyHits`');
lcExec('DELETE FROM `tblLinkCheckUsage`');
$lcBefore = lcLastEmailId();
$GLOBALS['lcRisk']['listed'] = ['https://bad-1.example/h', 'https://bad-2.example/h', 'https://bad-3.example/h'];
$lcOut1 = createDynamicRedirectForOwner($lcTia, 'https://bad-1.example/h', lcOptions());
$lcOut2 = createDynamicRedirectForOwner($lcTia, 'https://bad-2.example/h', lcOptions());
lcCheck(!$lcOut1['ok'] && !$lcOut2['ok'] && linkTrustIsTrusted($lcTia), 'two of a trusted member\'s destinations listed as harmful (refused): still trusted');
$lcOut3 = createDynamicRedirectForOwner($lcTia, 'https://bad-3.example/h', lcOptions());
$lcTrustH = linkTrustRow('user', $lcTia);
lcCheck(!$lcOut3['ok'] && $lcTrustH['status'] === 'paused' && $lcTrustH['pausedAt'] !== null, 'the THIRD within 30 days: their trust is PAUSED');
$lcAuditH = lcRows("SELECT `actorType`, `reason` FROM `tblAdminAuditLog` WHERE `action` = 'link_trust.pause' AND `entityKey` = ?", 's', [(string) $lcTia]);
lcCheck(count($lcAuditH) === 1 && $lcAuditH[0]['actorType'] === 'system' && str_contains((string) $lcAuditH[0]['reason'], '3 of their links'), '...in the admin change log, done by the system, saying why');
lcCheck(count(lcEmails('abuse@cuercode.net', $lcBefore)) >= 1 && count(array_filter(lcEmails($lcTiaEmail, $lcBefore), static function (array $lcMail): bool {
    return str_contains((string) $lcMail['subject'], 'now wait for a safety check');
})) === 1, '...the abuse mailbox and the member are told');
createDynamicRedirectForOwner($lcTia, 'https://bad-1.example/h', lcOptions());
lcCheck(count(lcRows("SELECT `auditID` FROM `tblAdminAuditLog` WHERE `action` = 'link_trust.pause'")) === 1, 'a repeat of a listed address does not pause it twice');
lcSetUsage(10, 0);
$lcOut = createDynamicRedirectForOwner($lcTia, 'https://example.com/h-after', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202, 'paused: the member\'s next link WAITS like everyone\'s');
adminLinkTrustChange($lcAdminRow, $lcTia, 'grant', 'Reviewed: the links were a compromised partner site, now fixed');
lcCheck(linkTrustIsTrusted($lcTia) && linkTrustFailureCount($lcTia, 30, linkTrustRow('user', $lcTia)['failuresCountAfter']) === 0, 'an admin reviews it and trusts them again: the earlier failed links no longer count');

// ==============================================================================
// I. Suspension and account deletion
// ==============================================================================
echo PHP_EOL . 'I. A suspension and an account deletion close what waits' . PHP_EOL;
lcSetUsage(0, 0);
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/i-code', lcOptions());
$lcI = (int) $lcOut['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcAmy, (string) lcCode($lcI)['redirectUUID'], ['destination_url' => 'https://example.com/i-waiting'], lcOptions());
dynamicQrSuspend($lcI, ['type' => 'admin', 'admin' => $lcAdminRow], 'Admin test: suspended while a change waits', lcOptions(['notify' => false]));
lcCheck(lcQueue($lcI)[0]['status'] === 'cancelled' && lcQueue($lcI)[0]['lastReason'] === 'suspended', 'a suspension closes the code\'s waiting change (it is never made afterwards)');
$lcBob = lcUser('bob');
adminLinkTrustChange($lcAdminRow, $lcBob, 'grant', 'Test: to be deleted');
lcSetUsage(0, 0);
$lcOut = createDynamicRedirectForOwner($lcBob, 'https://example.com/i-bob', lcOptions());
$lcIb = (int) $lcOut['row']['redirectID'];
lcSetUsage(10, 0);
lcSetting('link_trust_waiting_max', '1');
dynamicQrChangeForOwner($lcBob, (string) lcCode($lcIb)['redirectUUID'], ['destination_url' => 'https://example.com/i-bob-live'], lcOptions());
dynamicQrChangeForOwner($lcBob, (string) lcCode($lcIb)['redirectUUID'], ['destination_url' => 'https://example.com/i-bob-waits'], lcOptions());
lcSetting('link_trust_waiting_max', '20');
$lcQueueIb = lcQueue($lcIb);
lcCheck(count($lcQueueIb) === 2 && (int) $lcQueueIb[0]['wentLive'] === 1 && (int) $lcQueueIb[1]['wentLive'] === 0, 'setup: Bob (trusted) has one live destination waiting for its check and one change waiting');
getDB()->begin_transaction();
dynamicQrMarkOwnerErased($lcBob, 'keep_forever', time());
getDB()->commit();
$lcQueueIb = lcQueue($lcIb);
lcCheck(count($lcQueueIb) === 2 && $lcQueueIb[0]['status'] === 'waiting' && (int) $lcQueueIb[0]['wentLive'] === 1 && $lcQueueIb[0]['destinationURL'] !== '' && $lcQueueIb[1]['status'] === 'cancelled' && $lcQueueIb[1]['destinationURL'] === '', 'deleting the account closes the waiting change - and #193 L4 empties its address at once - but the destination that already went live is STILL checked');
$lcTrustNow = linkTrustRow('user', $lcBob);
lcCheck(is_array($lcTrustNow) && $lcTrustNow['status'] === 'removed', '...and the trust is flagged as removed (the record stays, decision 0120)');

// ==============================================================================
// J. The daily re-check and the shares
// ==============================================================================
echo PHP_EOL . 'J. The daily re-check uses its own share and leaves the rest due' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec("UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE `syncState` = 'active' AND `suspendedAt` IS NULL");
$lcDue = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `syncState` = 'active' AND `isActive` = 1 AND `disabledReason` IS NULL AND `suspendedAt` IS NULL")[0]['c'];
lcSetUsage(10, 7);
$GLOBALS['lcRisk']['listed'] = [];
$GLOBALS['lcRisk']['requests'] = 0;
$lcRe = dynamicQrRecheckAllDue(lcOptions());
lcCheck($lcDue > 3 && $lcRe['ok'] && $lcRe['checked'] === 3 && $lcRe['stoppedEarly'] === true && $lcRe['reason'] === 'cap_reached' && $GLOBALS['lcRisk']['requests'] === 3, 'with 3 checks left in the re-check\'s share (and the OTHER share used up), the re-check checks exactly 3 of the ' . $lcDue . ' due codes, then stops');
lcCheck($lcRe['left'] === $lcDue - 3 && lcUsage()['recheckChecks'] === 10 && lcUsage()['newChecks'] === 10, '...the rest stay due (not marked checked), first the next day; the new-destination share was not touched');
lcCheck(str_contains(implode(' ', dynamicQrRecheckLines($lcRe)), 'today\'s share of link-safety checks for the re-check is used up'), '...and the cron line says so in plain words');
lcSetUsage(0, 10);
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://j-site.example/new', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200, 'the other way round: the re-check\'s share used up does not stop a new destination being checked at once');

// ==============================================================================
// K. A lift that cannot be checked at once
// ==============================================================================
echo PHP_EOL . 'K. A lift that cannot be checked at once goes ahead; its check waits' . PHP_EOL;
lcExec('DELETE FROM `tblLinkSafetyHits`');
lcSetUsage(10, 0);
$lcK = $lcI;
$lcLift = dynamicQrRestore($lcK, $lcAdminRow, 'Checked by hand: the page is fine', lcOptions(['seenReportID' => 0]));
$lcQueueK = lcQueue($lcK);
$lcLast = $lcQueueK[count($lcQueueK) - 1];
lcCheck($lcLift['ok'] && lcCode($lcK)['suspendedAt'] === null && str_contains($lcLift['message'], 'waits in the queue'), 'the share used up: the admin\'s lift goes ahead (a person looked), and says the check waits');
lcCheck($lcLast['occasion'] === 'restore' && (int) $lcLast['wentLive'] === 1 && (int) $lcLast['requestedByUserID'] === $lcAdmin && $lcLast['status'] === 'waiting', '...queued as live, asked for by the admin (so a harmful answer never counts as the owner\'s failed link)');

// ==============================================================================
// L. Decision 0051: reports about unknown codes
// ==============================================================================
echo PHP_EOL . 'L. Reports about unknown codes lose their personal details after 90 days' . PHP_EOL;
$lcInsertReport = static function (?int $lcRedirect, string $lcCode, int $lcDaysAgo, string $lcStatus): int {
    lcExec(
        'INSERT INTO `tblAbuseReports` (`redirectID`, `shortCode`, `category`, `details`, `reporterEmailEncrypted`, `reporterAddressHash`, `reporterNetworkHash`, `countedForSuspension`, `status`, `createdAt`) VALUES (?, ?, \'scam\', \'Details\', ?, ?, ?, 0, ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY))',
        'isssssi',
        [$lcRedirect, $lcCode, encryptValue('someone@example.org'), str_repeat('a', 64), str_repeat('b', 64), $lcStatus, $lcDaysAgo]
    );
    return (int) getDB()->insert_id;
};
$lcOld     = $lcInsertReport(null, 'Uk1Nown', 91, 'new');
$lcRecent  = $lcInsertReport(null, 'Uk2Nown', 89, 'new');
$lcRealOld = $lcInsertReport($lcD, (string) lcCode($lcD)['shortCode'], 91, 'new');
$lcCleared = clearOldAbuseReportDetails(365, 100, 90);
$lcStateOf = static function (int $lcReport): array {
    return lcRows('SELECT `status`, `details`, `reporterEmailEncrypted`, `reporterAddressHash`, `reporterNetworkHash`, `personalDetailsRemovedAt` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$lcReport])[0];
};
$lcOldRow = $lcStateOf($lcOld);
lcCheck($lcCleared >= 1 && $lcOldRow['details'] === null && $lcOldRow['reporterEmailEncrypted'] === null && $lcOldRow['reporterAddressHash'] === null && $lcOldRow['reporterNetworkHash'] === null && $lcOldRow['personalDetailsRemovedAt'] !== null, 'a report about an unknown code that arrived 91 days ago loses the email, what was written and both fingerprints...');
lcCheck($lcOldRow['status'] === 'new', '...even though nobody dealt with it (a bare record stays, still open)');
lcCheck($lcStateOf($lcRecent)['details'] === 'Details' && $lcStateOf($lcRealOld)['details'] === 'Details', 'one that arrived 89 days ago keeps them, and an open report about a REAL code is not touched (decision 0046 covers those)');
lcCheck(clearOldAbuseReportDetails(365, 100, 90) === 0, 'run again: nothing more to do');

// ==============================================================================
// M. The real pages
// ==============================================================================
echo PHP_EOL . 'M. The real pages: /admin/trust/ and the member page' . PHP_EOL;
$lcRender = static function (array $lcRequest) use ($lcDbName, $lcKey): string {
    $lcPipes = [];
    $lcProc = proc_open([PHP_BINARY, __FILE__, '--render', $lcDbName, $lcKey, base64_encode((string) json_encode($lcRequest))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lcPipes, null, getenv());
    fclose($lcPipes[0]);
    $lcHtml = (string) stream_get_contents($lcPipes[1]);
    $lcErr  = (string) stream_get_contents($lcPipes[2]);
    fclose($lcPipes[1]);
    fclose($lcPipes[2]);
    proc_close($lcProc);
    return $lcHtml . $lcErr;
};
$lcCsrf = str_repeat('c', 64);
$lcAdminToken = bin2hex(random_bytes(32));
lcExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$lcAdminToken, $lcAdmin]);
$lcAdminReq = ['page' => 'admin/trust', 'userID' => $lcAdmin, 'token' => $lcAdminToken, 'method' => 'GET', 'get' => ['person' => (string) $lcTia], 'post' => [], 'reauth' => true, 'csrf' => $lcCsrf];
$lcPage = $lcRender($lcAdminReq);
lcCheck(substr_count($lcPage, '<h1') === 1 && str_contains($lcPage, 'Link checks today') && str_contains($lcPage, 'lc-tia@lc.cuercode.invalid') && str_contains($lcPage, 'Trusted') && !str_contains($lcPage, 'Fatal') && !str_contains($lcPage, 'Warning:'), '/admin/trust/ renders for a Global Admin: today\'s checks, the member and their trust');
lcCheck(!str_contains(str_replace('<script>' . CUERCODE_SCRIPT_MARK_JS . '</script>', '', $lcPage), '<script>') && preg_match('/\son[a-z]+="/', $lcPage) === 0, '...no inline script (but the "scripts run" mark, #206 M1) or handler');
$lcPage = $lcRender(array_merge($lcAdminReq, ['method' => 'POST', 'reauth' => false, 'post' => ['csrf_token' => $lcCsrf, 'trust_action' => 'remove', 'person' => (string) $lcTia, 'reason' => 'Test without a fresh password']]));
lcCheck(linkTrustIsTrusted($lcTia) && str_contains($lcPage, 'confirm your password'), 'removing trust without a fresh password confirmation: nothing happens');
$lcRender(array_merge($lcAdminReq, ['method' => 'POST', 'post' => ['csrf_token' => $lcCsrf, 'trust_action' => 'remove', 'person' => (string) $lcTia, 'reason' => 'Test: removed from the screen']]));
lcCheck(!linkTrustIsTrusted($lcTia) && linkTrustRow('user', $lcTia)['status'] === 'removed', 'with it: trust removed from the screen (kept as "removed", for the record)');
$lcAmyToken = bin2hex(random_bytes(32));
lcExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$lcAmyToken, $lcAmy]);
lcSetUsage(10, 0);
$lcOut = createDynamicRedirectForOwner($lcAmy, 'https://example.com/m-waiting', lcOptions());
dynamicQrChangeForOwner($lcAmy, (string) lcCode($lcGlive)['redirectUUID'], ['destination_url' => 'https://example.com/m-new-destination'], lcOptions());
$lcPage = $lcRender(['page' => 'account/dynamic-codes', 'userID' => $lcAmy, 'token' => $lcAmyToken, 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => false, 'csrf' => $lcCsrf]);
lcCheck(str_contains($lcPage, 'Waiting for its safety check') && str_contains($lcPage, 'A new destination is waiting for its safety check') && str_contains($lcPage, 'm-new-destination') && str_contains($lcPage, 'keeps sending people to its current destination'), 'the member page shows a new code "Waiting for its safety check" and a waiting change with the plain-words notice');
lcCheck(!str_contains($lcPage, 'Fatal') && !str_contains($lcPage, 'Warning:'), '...with no errors');

// ==============================================================================
// N. "Download my data" includes the dynamic codes (#188)
// ==============================================================================
echo PHP_EOL . 'N. "Download my data" includes every dynamic code (#188)' . PHP_EOL;
require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
lcExec("UPDATE `tblQRRedirects` SET `scanTotal` = 41, `scanTotalAt` = UTC_TIMESTAMP() WHERE `redirectID` = ?", 'i', [$lcD]);
lcExec("INSERT INTO `tblAbuseReports` (`redirectID`, `shortCode`, `category`, `details`, `reporterEmailEncrypted`, `reporterAddressHash`, `countedForSuspension`, `status`) VALUES (?, ?, 'scam', 'A reporter wrote this', ?, ?, 0, 'new')", 'isss', [$lcD, (string) lcCode($lcD)['shortCode'], encryptValue('reporter-n@example.org'), str_repeat('c', 64)]);
lcExec("UPDATE `tblQRRedirects` SET `suspensionNote` = 'Admin note: internal wording' WHERE `redirectID` = ?", 'i', [$lcF]);
$lcExport = collectAccountExportData($lcAmy);
$lcAmyCodes = (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$lcAmy])[0]['c'];
$lcByUuid = [];
foreach ($lcExport['dynamic_qr_codes'] as $lcExported) {
    $lcByUuid[(string) $lcExported['uuid']] = $lcExported;
}
lcCheck(count($lcExport['dynamic_qr_codes']) === $lcAmyCodes && $lcAmyCodes > 10, 'the export lists EVERY dynamic code Amy owns (' . $lcAmyCodes . '), including those never made');
$lcExD = $lcByUuid[(string) lcCode($lcD)['redirectUUID']];
lcCheck($lcExD['state'] === 'active' && $lcExD['short_url'] === 'https://QRmy.Link/' . lcCode($lcD)['shortCode'] && $lcExD['destination_url'] === 'https://example.com/d-newer' && $lcExD['previous_destination_url'] === 'https://example.com/d-old' && $lcExD['scan_total'] === 41, 'a working code: its state, short address, destination, earlier destination and total scans');
lcCheck($lcByUuid[(string) lcCode($lcGlive)['redirectUUID']]['pending_check']['destination_url'] === 'https://example.com/m-new-destination', 'a change waiting for its safety check is in it');
lcCheck($lcByUuid[(string) lcCode($lcGbad)['redirectUUID']]['state'] === 'failed', 'a code that was never made is in it, as "failed"');
$lcExportText = (string) json_encode($lcExport);
lcCheck(!str_contains($lcExportText, 'reporter-n@example.org') && !str_contains($lcExportText, 'A reporter wrote this') && !str_contains($lcExportText, str_repeat('c', 64)), 'nothing about the people who reported a code (their email, words or fingerprint)');
lcCheck(!str_contains($lcExportText, 'lastSyncError') && !str_contains($lcExportText, 'link_check_refused') && !str_contains($lcExportText, 'reportsCountAfterID') && !str_contains($lcExportText, 'qrID'), 'no internal notes or counters');
lcCheck(!str_contains($lcExportText, 'f-live') && !str_contains($lcExportText, 'bad-1.example'), 'none of another member\'s codes');
$lcTiaExport = (string) json_encode(collectAccountExportData($lcTia));
lcCheck(str_contains($lcTiaExport, 'f-live') && str_contains($lcTiaExport, '"suspended_at":"') && !str_contains($lcTiaExport, 'Admin note: internal wording'), 'a suspended code: when it was suspended, but never the administrator\'s wording');

// ==============================================================================
// O. Round eleven, Medium 1 (#190): the queue job never makes or changes a
//    code for an owner who has deleted their account
// ==============================================================================
echo PHP_EOL . 'O. Nothing waiting is applied for a departed owner (#190)' . PHP_EOL;
$lcOwen = lcUser('owen');
lcSetUsage(0, 0);
$lcOut  = createDynamicRedirectForOwner($lcOwen, 'https://example.com/o-live', lcOptions());
$lcO2   = (int) $lcOut['row']['redirectID'];
lcSetUsage(10, 0);
$lcOut  = createDynamicRedirectForOwner($lcOwen, 'https://example.com/o-waiting', lcOptions());
$lcO1   = (int) $lcOut['row']['redirectID'];
dynamicQrChangeForOwner($lcOwen, (string) lcCode($lcO2)['redirectUUID'], ['destination_url' => 'https://example.com/o-changed'], lcOptions());
lcCheck(lcCode($lcO1)['syncState'] === 'unlinked' && lcQueue($lcO1)[0]['status'] === 'waiting' && lcQueue($lcO2)[0]['status'] === 'waiting' && lcRemote(lcCode($lcO2)) === 'https://example.com/o-live', 'setup: a new code and a change of Owen\'s are waiting for their check');
$lcErase = eraseUserAccount($lcOwen, 'Lc-pass-owen', true, 'keep_forever', lcOptions());
lcCheck($lcErase['success'] === true && array_unique(array_merge(array_column(lcQueue($lcO1), 'destinationURL'), array_column(lcQueue($lcO2), 'destinationURL'))) === [''] && !in_array('waiting', array_merge(array_column(lcQueue($lcO1), 'status'), array_column(lcQueue($lcO2), 'status')), true), 'Owen deletes his account ("keep for ever"): what was waiting is cancelled and, #193 L4, its addresses are removed from the waiting list at once');
// 🧮 The queue job had read both entries (and Owen's account) BEFORE the
//    deletion and reaches its locked steps after it:
$lcSafe = ['allowed' => true, 'deferred' => false, 'verdict' => 'safe', 'reason' => '', 'provider' => 'webrisk', 'threatTypes' => [], 'httpCode' => 200, 'errorCode' => '', 'message' => ''];
$GLOBALS['lcGo2']['requests'] = [];
$lcLate = linkCheckApplyWaitingCreate(fetchRedirectRowById($lcO1), 'https://example.com/o-waiting', $lcSafe, dynamicQrGo2Options(lcOptions()));
lcCheck($lcLate['ok'] === false && $lcLate['reason'] === 'not_changeable' && lcCode($lcO1)['syncState'] === 'unlinked' && $GLOBALS['lcGo2']['requests'] === [] && lcRemote(lcCode($lcO1)) === '', 'the waiting new code\'s locked step after the deletion: never made (nothing sent to Go2My.Link)');
$lcLate = dynamicQrApplyChange($lcOwen, $lcO2, ['destination_url' => 'https://example.com/o-changed'], dynamicQrGo2Options(lcOptions()), lcOptions(['checkedSafety' => $lcSafe, 'queuedApply' => true]));
lcCheck(!$lcLate['ok'] && $lcLate['httpCode'] === 403 && $GLOBALS['lcGo2']['requests'] === [] && lcRemote(lcCode($lcO2)) === 'https://example.com/o-live' && lcCode($lcO2)['destinationURL'] === 'https://example.com/o-live', 'the waiting change\'s locked step after the deletion: refused, the kept code still goes where it went (nobody can change it now)');
lcSetUsage(0, 0);
$lcRun = linkCheckProcessQueue(lcOptions());
lcCheck($lcRun['ok'] && lcCode($lcO1)['syncState'] === 'unlinked' && lcRemote(lcCode($lcO2)) === 'https://example.com/o-live', 'the queue job itself applies nothing of his');

// ==============================================================================
// P. Decision 0054 (#167): a code that waits for its check keeps its style,
//    and its picture, made once it has passed, uses it
// ==============================================================================
echo PHP_EOL . 'P. A waiting code keeps its chosen style (decision 0054)' . PHP_EOL;
require_once $lcSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
$lcPia = lcUser('pia');
lcSetUsage(10, 0);
$lcStyle = dynamicQrStyleCheck(['fg_color' => '#1b5e20', 'bg_color' => '#ffffff', 'logo' => 'emoji:1f600', 'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN'], 'png');
$lcOut = createDynamicRedirectForOwner($lcPia, 'https://example.com/p-styled', lcOptions(['style' => $lcStyle['style']]));
$lcP1  = (int) $lcOut['row']['redirectID'];
$lcKept = json_decode((string) lcRows('SELECT `styleJSON` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$lcP1])[0]['styleJSON'], true);
lcCheck($lcStyle['ok'] && $lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && lcCode($lcP1)['syncState'] === 'unlinked' && is_array($lcKept) && $lcKept['fg_color'] === '#1b5e20' && $lcKept['logo'] === 'emoji:1f600', 'a styled new code waits for its check (202), with its style kept');
// 🔁 Earlier sections leave other destinations waiting ahead of it, and the
//    day's share is small here, so the job runs (with a fresh share) until
//    this one has been dealt with - at most 10 runs.
$lcRun = ['ok' => false];
for ($lcRuns = 0; $lcRuns < 10 && lcQueue($lcP1)[0]['status'] === 'waiting'; $lcRuns++) {
    lcSetUsage(0, 0);
    $lcRun = linkCheckProcessQueue(lcOptions());
}
lcCheck($lcRun['ok'] && lcCode($lcP1)['syncState'] === 'active' && lcRemote(lcCode($lcP1)) === 'https://example.com/p-styled', '...the queue job checks it and makes it (' . $lcRuns . ' run(s))');
$lcPicture = dynamicQrMemberAction($lcPia, ['action' => 'picture', 'uuid' => (string) lcCode($lcP1)['redirectUUID'], 'picture_format' => 'png'], lcOptions());
$lcPicOptions = json_decode((string) lcRows('SELECT `q`.`qrOptions` FROM `tblQRRedirects` AS `r` INNER JOIN `tblQRCodes` AS `q` ON `q`.`qrID` = `r`.`qrID` WHERE `r`.`redirectID` = ?', 'i', [$lcP1])[0]['qrOptions'], true);
lcCheck($lcPicture['success'] === true && $lcPicOptions['fg_color'] === '#1b5e20' && $lcPicOptions['logo'] === 'emoji:1f600' && $lcPicOptions['frame_label'] === 'SCAN' && $lcPicOptions['ecc'] === 'H', '...and its picture, made afterwards on My dynamic codes, has the chosen colours, logo and frame');

// ==============================================================================
// Q. Round twelve, Medium 1 (#193): a member's later direct change replaces
//    an older change still waiting for its check, so the older one is never
//    applied over it (also when the later change only switches the code off)
// ==============================================================================
echo PHP_EOL . 'Q. A later direct change replaces an older waiting one (#193 M1)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcQuinn = lcUser('quinn');
lcSetUsage(0, 0);
$lcQ1 = (int) createDynamicRedirectForOwner($lcQuinn, 'https://example.com/q-a', lcOptions())['row']['redirectID'];
$lcQ1Uuid = (string) lcCode($lcQ1)['redirectUUID'];
lcSetUsage(10, 0);
$lcOut = dynamicQrChangeForOwner($lcQuinn, $lcQ1Uuid, ['destination_url' => 'https://example.com/q-b'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202, 'setup: with the share used up, a change to q-b waits for its check');
lcSetUsage(0, 0);
$lcOut = dynamicQrChangeForOwner($lcQuinn, $lcQ1Uuid, ['destination_url' => 'https://example.com/q-c'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote(lcCode($lcQ1)) === 'https://example.com/q-c', 'later, with checks free again, a change to q-c is checked and made at once');
lcCheck(lcQueue($lcQ1)[0]['status'] === 'superseded' && str_contains($lcOut['message'], 'replaces your earlier change'), '...and it REPLACES the older waiting change (closed, never applied), and the member is told');
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcQ1)['destinationURL'] === 'https://example.com/q-c' && lcRemote(lcCode($lcQ1)) === 'https://example.com/q-c', 'the queue job afterwards leaves the code at q-c (the older q-b is never put back)');
lcSetUsage(0, 0);
$lcQ2 = (int) createDynamicRedirectForOwner($lcQuinn, 'https://example.com/q2-a', lcOptions())['row']['redirectID'];
$lcQ2Row = lcCode($lcQ2);
lcSetUsage(10, 0);
$lcOut = dynamicQrChangeForOwner($lcQuinn, (string) $lcQ2Row['redirectUUID'], ['destination_url' => 'https://example.com/q2-b', 'active' => true], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && (int) lcQueue($lcQ2)[0]['wantActive'] === 1, 'setup: a change to q2-b that also asks for the code to be on waits for its check');
$lcOut = dynamicQrChangeForOwner($lcQuinn, (string) $lcQ2Row['redirectUUID'], ['active' => false], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && (int) lcCode($lcQ2)['isActive'] === 0, 'the member then switches the code OFF (never waits)');
lcCheck(lcQueue($lcQ2)[0]['status'] === 'superseded', '...which replaces the waiting change too (it would otherwise switch the code back on)');
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
lcCheck((int) lcCode($lcQ2)['isActive'] === 0 && lcRemote($lcQ2Row) === 'https://cuercode.net/unavailable/?code=' . $lcQ2Row['shortCode'] && lcCode($lcQ2)['destinationURL'] === 'https://example.com/q2-a', 'the queue job afterwards leaves it switched off, at its checked destination');

// ==============================================================================
// R. Round twelve, Medium 2 (#193): one member cannot use up the day's
//    shared checks: a daily allowance per member, room kept for the queue,
//    and a daily limit on each code's address changes (Global Admin settings)
// ==============================================================================
echo PHP_EOL . 'R. One member cannot use up the shared daily checks (#193 M2)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcSetting('link_check_allowance_member_per_day', '5');
lcSetting('link_check_queue_reserve_percent', '20');
lcSetting('dynamic_code_changes_per_day', '4');
$lcRex = lcUser('rex');
$lcUma = lcUser('uma');
lcSetUsage(0, 0);
$GLOBALS['lcRisk']['listed'] = [];
$lcR1 = (int) createDynamicRedirectForOwner($lcRex, 'https://example.com/r-0', lcOptions())['row']['redirectID'];
$lcR1Uuid = (string) lcCode($lcR1)['redirectUUID'];
$lcFlips = [];
for ($lcI = 1; $lcI <= 6; $lcI++) {
    // 🔀 A new address each time (going back to an earlier one is an
    //    "undo", limited separately by decision 0059: section U).
    $lcFlip = dynamicQrChangeForOwner($lcRex, $lcR1Uuid, ['destination_url' => 'https://example.com/r-' . $lcI], lcOptions());
    $lcFlips[] = (int) $lcFlip['httpCode'] . ':' . (string) $lcFlip['errorCode'];
}
lcCheck(array_slice($lcFlips, 0, 4) === ['200:', '200:', '200:', '200:'] && $lcFlips[4] === '429:DAILY_CHANGES_LIMIT_REACHED' && $lcFlips[5] === '429:DAILY_CHANGES_LIMIT_REACHED', 'changing one code\'s address over and over: 4 changes a day are made, then each is refused (429, the per-code daily limit) (' . implode(' ', $lcFlips) . ')');
lcCheck(str_contains((string) $lcFlip['message'], 'This code has been changed 4 time(s) today') && lcUsage()['newChecks'] === 5, '...in plain words, and the refused ones use no check (5 used: the code and its 4 changes)');
$lcOut = createDynamicRedirectForOwner($lcRex, 'https://example.com/r-second', lcOptions());
$lcR2 = (int) $lcOut['row']['redirectID'];
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202 && lcCode($lcR2)['syncState'] === 'unlinked' && str_contains($lcOut['message'], 'your account'), 'his 6th check of the day is past his own daily allowance (5): his new code waits, and he is told it is his account\'s checks that are used up');
lcCheck(lcUsage()['newChecks'] === 5, '...and it did not use one of the shared checks');
$lcUmaCodes = [];
for ($lcI = 0; $lcI < 4; $lcI++) {
    $lcOut = createDynamicRedirectForOwner($lcUma, 'https://example.com/u-' . $lcI, lcOptions());
    $lcUmaCodes[] = ['id' => (int) $lcOut['row']['redirectID'], 'http' => (int) $lcOut['httpCode']];
}
lcCheck(array_column($lcUmaCodes, 'http') === [200, 200, 200, 202] && lcUsage()['newChecks'] === 8, 'another member still gets checks at once; the last 2 of the 10 are kept for the waiting queue, so her 4th code waits (' . implode(',', array_column($lcUmaCodes, 'http')) . ')');
$lcRun = linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcUmaCodes[3]['id'])['syncState'] === 'active' && lcUsage()['newChecks'] === 9, 'the queue job, the same day, uses the room kept for it: her waiting code is checked and made (' . json_encode($lcRun) . ')');
lcCheck(lcCode($lcR2)['syncState'] === 'unlinked' && lcQueue($lcR2)[0]['status'] === 'waiting' && lcQueue($lcR2)[0]['lastReason'] === 'member_allowance', '...while his waits for tomorrow (his own allowance is used up), without stopping the run for anyone else');
lcExec('UPDATE `tblLinkCheckUsage` SET `usageDate` = DATE_SUB(`usageDate`, INTERVAL 1 DAY)');
lcExec('UPDATE `tblLinkCheckMemberUsage` SET `usageDate` = DATE_SUB(`usageDate`, INTERVAL 1 DAY)');
lcExec('UPDATE `tblLinkCheckCodeChanges` SET `changeDate` = DATE_SUB(`changeDate`, INTERVAL 1 DAY)');
linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcR2)['syncState'] === 'active', 'the next day his waiting code is checked and made');
$lcOut = dynamicQrChangeForOwner($lcRex, $lcR1Uuid, ['destination_url' => 'https://example.com/r-next-day'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200, '...and his code\'s address can be changed again');
lcSetting('dynamic_code_changes_per_day', '10');

// 👤 Decision 0057: a TRUSTED member has their own, larger allowance; past it
//    their links go live first and are checked later (decision 0061, the
//    owner; it was the lead's reading that they wait).
//    Decision 0058: when the checking service is down, a trusted member's
//    link goes live first and is checked later.
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcVera = lcUser('vera');
adminLinkTrustChange($lcAdminRow, $lcVera, 'grant', 'Test: decision 0057 allowance');
lcSetting('link_check_allowance_trusted_per_day', '7');
lcSetUsage(0, 0);
$lcVeraHttp = [];
for ($lcI = 0; $lcI < 6; $lcI++) {
    $lcVeraHttp[] = (int) createDynamicRedirectForOwner($lcVera, 'https://example.com/v-' . $lcI, lcOptions())['httpCode'];
}
lcCheck($lcVeraHttp === [200, 200, 200, 200, 200, 200] && (int) lcRows('SELECT `checks` FROM `tblLinkCheckMemberUsage` WHERE `userID` = ? AND `usageDate` = UTC_DATE()', 'i', [$lcVera])[0]['checks'] === 6, 'decision 0057: a trusted member has the trusted allowance (7 here), not the other members\' (5 here): 6 codes checked at once');
lcSetUsage(10, 0);
$lcOut = createDynamicRedirectForOwner($lcVera, 'https://example.com/v-shared-cap', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && (int) lcQueue((int) $lcOut['row']['redirectID'])[0]['wentLive'] === 1, 'decision 0056 item 1: the SHARED daily checks used up, within her own allowance: her link goes live first and is checked later');
lcSetUsage(0, 0);
createDynamicRedirectForOwner($lcVera, 'https://example.com/v-7th', lcOptions());
$lcOut = createDynamicRedirectForOwner($lcVera, 'https://example.com/v-over-own', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcCode((int) $lcOut['row']['redirectID'])['syncState'] === 'active' && (int) lcQueue((int) $lcOut['row']['redirectID'])[0]['wentLive'] === 1, 'decision 0061: past her OWN daily allowance, a trusted member\'s link goes live first and is checked later');
$GLOBALS['lcRisk']['down'] = true;
lcExec('DELETE FROM `tblLinkCheckMemberUsage` WHERE `userID` = ?', 'i', [$lcVera]);
$lcOut = createDynamicRedirectForOwner($lcVera, 'https://example.com/v-outage', lcOptions());
$GLOBALS['lcRisk']['down'] = false;
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcCode((int) $lcOut['row']['redirectID'])['syncState'] === 'active' && (int) lcQueue((int) $lcOut['row']['redirectID'])[0]['wentLive'] === 1, 'decision 0058: the checking service down: a trusted member\'s link goes live and is checked later');
lcSetting('link_check_allowance_trusted_per_day', '100');
lcSetting('link_check_allowance_member_per_day', '25');

// ==============================================================================
// S. Round twelve, Low 1 (#193): an address the link-safety service never
//    answers for does not block everything waiting behind it
// ==============================================================================
echo PHP_EOL . 'S. One unanswered address does not hold up the queue (#193 L1)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcSid = lcUser('sid');
lcSetUsage(10, 0);
$lcSilent = (int) createDynamicRedirectForOwner($lcSid, 'https://example.com/s-silent', lcOptions())['row']['redirectID'];
$lcAfter1 = (int) createDynamicRedirectForOwner($lcSid, 'https://example.com/s-after-1', lcOptions())['row']['redirectID'];
$lcAfter2 = (int) createDynamicRedirectForOwner($lcSid, 'https://example.com/s-after-2', lcOptions())['row']['redirectID'];
lcCheck(lcQueue($lcSilent)[0]['status'] === 'waiting' && lcQueue($lcAfter2)[0]['status'] === 'waiting', 'setup: three new codes wait, the first one at an address the service never answers for');
$GLOBALS['lcRisk']['silent'] = ['https://example.com/s-silent'];
lcSetUsage(0, 0);
$lcRun = linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcAfter1)['syncState'] === 'active' && lcCode($lcAfter2)['syncState'] === 'active', 'the queue job moves on past it: the two behind it are checked and made in the same run (' . json_encode($lcRun) . ')');
lcCheck(lcCode($lcSilent)['syncState'] === 'unlinked' && lcQueue($lcSilent)[0]['status'] === 'waiting' && lcQueue($lcSilent)[0]['lastReason'] === 'timeout', '...and the unanswered one still waits (never let through), its try noted');
$lcLater = (int) createDynamicRedirectForOwner($lcSid, 'https://example.com/s-later', lcOptions(['linkSafety' => ['budget' => static function (string $a, string $o, string $d): string {
    return '';
}]]))['row']['redirectID'];
$lcRun = linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcLater)['syncState'] === 'active' && lcQueue($lcSilent)[0]['status'] === 'waiting', 'next time it goes to the BACK: with room for one look per run, the newer waiting code is checked first (' . json_encode($lcRun) . ')');
lcExec('UPDATE `tblLinkCheckQueue` SET `triedAt` = NULL WHERE `status` = \'waiting\'');
$GLOBALS['lcRisk']['down'] = true;
for ($lcI = 0; $lcI < 4; $lcI++) {
    createDynamicRedirectForOwner($lcSid, 'https://example.com/s-down-' . $lcI, lcOptions(['linkSafety' => ['budget' => static function (string $a, string $o, string $d): string {
        return '';
    }]]));
}
$GLOBALS['lcRisk']['requests'] = 0;
$lcRun = linkCheckProcessQueue(lcOptions());
$GLOBALS['lcRisk']['down'] = false;
$GLOBALS['lcRisk']['silent'] = [];
lcCheck($lcRun['looked'] === 3 && $GLOBALS['lcRisk']['requests'] === 3 && $lcRun['reason'] === 'timeout', 'a real outage (nothing answers) still stops the run, after 3 tries in a row, not one per waiting link (' . json_encode($lcRun) . ')');

// ==============================================================================
// T. Round twelve, Low 2 (#193): a trusted member's "live and still waiting"
//    limit holds for new codes made at the same moment
// ==============================================================================
echo PHP_EOL . 'T. The live-and-waiting limit holds under requests at the same moment (#193 L2)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcTed = lcUser('ted');
adminLinkTrustChange($lcAdminRow, $lcTed, 'grant', 'Test: concurrent creates');
lcSetting('link_trust_waiting_max', '2');
lcSetUsage(10, 0);
$lcRaced = lcChildren('--create', 6, $lcDbName, $lcKey, [(string) $lcTed]);
$lcHttp = array_column($lcRaced, 'http');
sort($lcHttp);
$lcLive = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` AS `q` INNER JOIN `tblQRRedirects` AS `r` ON `r`.`redirectID` = `q`.`redirectID` WHERE `r`.`ownerUserID` = ? AND `q`.`status` = 'waiting' AND `q`.`wentLive` = 1", 'i', [$lcTed])[0]['c'];
$lcMadeLive = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` <> 'unlinked'", 'i', [$lcTed])[0]['c'];
lcCheck($lcLive === 2 && $lcMadeLive === 2 && $lcHttp === [200, 200, 202, 202, 202, 202], '6 new codes of a trusted member at the SAME moment (separate processes), limit 2: exactly 2 go live before their check, 4 wait (' . json_encode($lcRaced) . '; live and waiting: ' . $lcLive . ')');
lcSetting('link_trust_waiting_max', '20');

// ==============================================================================
// U. Decision 0059: changing a code back and forth, and the cooling-off
// ==============================================================================
echo PHP_EOL . 'U. Undos and the cooling-off (decision 0059)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcUrsula = lcUser('ursula');
$lcUrsulaEmail = 'lc-ursula@lc.cuercode.invalid';
lcSetUsage(0, 0);
$lcU1 = (int) createDynamicRedirectForOwner($lcUrsula, 'https://example.com/u-a', lcOptions())['row']['redirectID'];
$lcU1Row = lcCode($lcU1);
$lcU1Uuid = (string) $lcU1Row['redirectUUID'];
$lcChange = static function (array $lcBody) use ($lcUrsula, $lcU1Uuid): array {
    return dynamicQrChangeForOwner($lcUrsula, $lcU1Uuid, $lcBody, lcOptions());
};
$lcYesterday = static function (int $lcCode): void {
    // 🕰️ "The next day": every change of this code moves to the last second of
    //    yesterday (UTC) - still within the last 24 hours, but not today.
    lcExec('UPDATE `tblDynamicCodeChangeHistory` SET `changedAt` = DATE_SUB(UTC_DATE(), INTERVAL 1 SECOND) WHERE `redirectID` = ?', 'i', [$lcCode]);
};
$lcOut = $lcChange(['destination_url' => 'https://example.com/u-b']);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200, 'a change to a NEW address is not an undo: made');
$lcOut = $lcChange(['destination_url' => 'https://example.com/u-a']);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote($lcU1Row) === 'https://example.com/u-a', 'going back to the address it used a moment ago is an undo: the first today is made');
$lcOut = $lcChange(['destination_url' => 'https://example.com/u-b']);
lcCheck(!$lcOut['ok'] && (int) $lcOut['httpCode'] === 429 && $lcOut['errorCode'] === 'UNDO_LIMIT_REACHED' && lcRemote($lcU1Row) === 'https://example.com/u-a' && str_contains($lcOut['message'], 'after midnight (UTC)') && (int) $lcOut['retryAfter'] > 0, 'a SECOND undo the same day is refused (429 UNDO_LIMIT_REACHED, "after midnight (UTC)", Retry-After), nothing changed');
$lcOut = $lcChange(['active' => false]);
lcCheck($lcOut['ok'] && (int) lcCode($lcU1)['isActive'] === 0, 'switching off is never limited');
$lcOut = $lcChange(['active' => true]);
lcCheck(!$lcOut['ok'] && $lcOut['errorCode'] === 'UNDO_LIMIT_REACHED' && (int) lcCode($lcU1)['isActive'] === 0, 'switching it on again soon after is an undo too: refused today');
$lcYesterday($lcU1);
$lcOut = $lcChange(['active' => true]);
lcCheck($lcOut['ok'] && (int) lcCode($lcU1)['isActive'] === 1 && !str_contains($lcOut['message'], 'cooling-off'), 'the next day: switched on again (undo 2 of 3 within 30 days)');
$lcYesterday($lcU1);
$lcMailBefore = lcLastEmailId();
$lcOut = $lcChange(['destination_url' => 'https://example.com/u-b']);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote($lcU1Row) === 'https://example.com/u-b' && str_contains($lcOut['message'], '7-day cooling-off') && str_contains($lcOut['message'], 'You can still switch it off'), 'the next day, the THIRD undo within 30 days is made, and the member is told in plain words that a 7-day cooling-off has started');
lcCheck(count(array_filter(lcEmails($lcUrsulaEmail, $lcMailBefore), static function (array $lcMail): bool {
    return str_contains((string) $lcMail['subject'], 'cooling-off');
})) === 1, '...and emailed');
$lcUntil = (string) lcRows('SELECT `lockedUntil` FROM `tblDynamicCodeCoolingOff` WHERE `redirectID` = ?', 'i', [$lcU1])[0]['lockedUntil'];
lcCheck((int) lcRows('SELECT TIMESTAMPDIFF(HOUR, UTC_TIMESTAMP(), ?) AS `h`', 's', [$lcUntil])[0]['h'] >= 167, 'the cooling-off lasts 7 days (until ' . $lcUntil . ' UTC)');
$lcOut = $lcChange(['destination_url' => 'https://example.com/u-new']);
lcCheck(!$lcOut['ok'] && (int) $lcOut['httpCode'] === 409 && $lcOut['errorCode'] === 'CODE_COOLING_OFF' && str_contains($lcOut['message'], dynamicQrCoolingOffText($lcUntil)) && lcRemote($lcU1Row) === 'https://example.com/u-b', 'in the cooling-off a new destination is refused (409 CODE_COOLING_OFF, saying until when); the code keeps working as it is');
lcCheck(dynamicQrPublicViewWithQueue(fetchRedirectRowById($lcU1))['changes_locked_until'] === apiDateTime($lcUntil), '...the API shows changes_locked_until, as RFC 3339');
$lcOut = $lcChange(['active' => false]);
lcCheck($lcOut['ok'] && (int) lcCode($lcU1)['isActive'] === 0, '...switching it OFF still works (the safe direction)');
$lcOut = $lcChange(['active' => true]);
lcCheck(!$lcOut['ok'] && $lcOut['errorCode'] === 'CODE_COOLING_OFF', '...but switching it on is refused until it ends');
$lcUrsulaToken = bin2hex(random_bytes(32));
lcExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$lcUrsulaToken, $lcUrsula]);
$lcPage = $lcRender(['page' => 'account/dynamic-codes', 'userID' => $lcUrsula, 'token' => $lcUrsulaToken, 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => false, 'csrf' => $lcCsrf]);
$lcCard = substr($lcPage, (int) strpos($lcPage, 'id="code-' . $lcU1Uuid . '"'), 9000);
lcCheck(str_contains($lcCard, 'Cooling-off until ' . dynamicQrCoolingOffText($lcUntil)) && str_contains($lcCard, 'You can still switch it off') && !str_contains($lcCard, 'name="destination_url"') && !str_contains($lcCard, 'value="switch_on"') && !str_contains($lcPage, 'Fatal'), 'My dynamic codes: the code shows "Cooling-off until ..." in plain words, with no destination form and no switch-on button');
$lcPage = $lcRender(array_merge($lcAdminReq, ['get' => []]));
lcCheck(str_contains($lcPage, 'Codes in a cooling-off') && str_contains($lcPage, (string) $lcU1Row['shortCode']) && str_contains($lcPage, 'End the cooling-off') && !str_contains($lcPage, 'Fatal') && !str_contains($lcPage, 'Warning:'), '/admin/trust/ lists the code in its cooling-off, with "End the cooling-off"');
$lcSusp = dynamicQrSuspend($lcU1, ['type' => 'admin', 'admin' => $lcAdminRow], 'Admin test: suspended during a cooling-off', lcOptions(['notify' => false]));
lcCheck($lcSusp['ok'] && lcCode($lcU1)['suspendedAt'] !== null, 'an admin suspension still acts during a cooling-off');
$lcLift = dynamicQrRestore($lcU1, $lcAdminRow, 'Test: lifted during a cooling-off', lcOptions(['seenReportID' => 0]));
lcCheck($lcLift['ok'] && lcCode($lcU1)['suspendedAt'] === null, '...and so does a lift');
lcCheck(adminDynamicCodeEndCoolingOff($lcNotAdmin, $lcU1, 'I say so')['ok'] === false && adminDynamicCodeEndCoolingOff($lcAdminRow, $lcU1, ' ')['ok'] === false, 'only a Global Admin, with a reason, can end a cooling-off early');
$lcEnded = adminDynamicCodeEndCoolingOff($lcAdminRow, $lcU1, 'Test: the member explained a printing mistake');
$lcAuditU = lcRows("SELECT `actorUserID`, `reason` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.cooling_off_end' AND `entityKey` = ?", 's', [$lcU1Uuid]);
lcCheck($lcEnded['ok'] && count($lcAuditU) === 1 && (int) $lcAuditU[0]['actorUserID'] === $lcAdmin && dynamicQrCoolingOffUntil([$lcU1]) === [], 'a Global Admin ends it early: saved and in the admin change log with the reason');
$lcOut = $lcChange(['destination_url' => 'https://example.com/u-after']);
lcCheck($lcOut['ok'] && lcCode($lcU1)['destinationURL'] === 'https://example.com/u-after', '...and the member can change the code again (today\'s one undo is still used, so switching it straight back on would wait until tomorrow)');

// ⏳ An undo that has to wait for its check is counted when it is asked for.
lcSetUsage(0, 0);
$lcU2 = (int) createDynamicRedirectForOwner($lcUrsula, 'https://example.com/u2-a', lcOptions())['row']['redirectID'];
$lcU2Uuid = (string) lcCode($lcU2)['redirectUUID'];
dynamicQrChangeForOwner($lcUrsula, $lcU2Uuid, ['destination_url' => 'https://example.com/u2-b'], lcOptions());
lcSetUsage(10, 0);
$lcOut = dynamicQrChangeForOwner($lcUrsula, $lcU2Uuid, ['destination_url' => 'https://example.com/u2-a'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202, 'an undo that must wait for its check is accepted (202)...');
dynamicQrChangeForOwner($lcUrsula, $lcU2Uuid, ['active' => false], lcOptions());
$lcOut = dynamicQrChangeForOwner($lcUrsula, $lcU2Uuid, ['active' => true], lcOptions());
lcCheck(!$lcOut['ok'] && $lcOut['errorCode'] === 'UNDO_LIMIT_REACHED', '...and counts as today\'s undo at once');
lcCheck(lcQueue($lcU2)[count(lcQueue($lcU2)) - 1]['status'] === 'superseded', '...(and the member\'s later switch-off replaced that waiting change, #193 M1)');
lcSetting('link_check_allowance_member_per_day', '1000');

// 🏃 Undos at the same moment: counted one at a time.
lcSetUsage(0, 0);
$lcU3 = (int) createDynamicRedirectForOwner($lcUrsula, 'https://example.com/u3-a', lcOptions())['row']['redirectID'];
$lcU3Uuid = (string) lcCode($lcU3)['redirectUUID'];
dynamicQrChangeForOwner($lcUrsula, $lcU3Uuid, ['destination_url' => 'https://example.com/u3-b'], lcOptions());
dynamicQrChangeForOwner($lcUrsula, $lcU3Uuid, ['destination_url' => 'https://example.com/u3-c'], lcOptions());
$lcU3Code = (string) lcCode($lcU3)['shortCode'];
$lcRaced = lcChildrenMixed([
    [(string) $lcUrsula, $lcU3Uuid, 'https://example.com/u3-a', $lcU3Code, 'https://example.com/u3-c'],
    [(string) $lcUrsula, $lcU3Uuid, 'https://example.com/u3-b', $lcU3Code, 'https://example.com/u3-c'],
    [(string) $lcUrsula, $lcU3Uuid, 'https://example.com/u3-a', $lcU3Code, 'https://example.com/u3-c'],
    [(string) $lcUrsula, $lcU3Uuid, 'https://example.com/u3-b', $lcU3Code, 'https://example.com/u3-c'],
], $lcDbName, $lcKey);
$lcUndos = (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? AND `isUndo` = 1', 'i', [$lcU3])[0]['c'];
lcCheck($lcUndos === 1 && !in_array(500, array_column($lcRaced, 'http'), true) && !in_array(503, array_column($lcRaced, 'http'), true), 'four undos of one code from separate processes: exactly ONE is made (' . json_encode($lcRaced) . ')');
lcSetting('link_check_allowance_member_per_day', '25');

// 🗑️ Account deletion still acts during a cooling-off.
lcExec('INSERT INTO `tblDynamicCodeCoolingOff` (`redirectID`, `lockedUntil`, `startedAt`) VALUES (?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE `lockedUntil` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY)', 'i', [$lcU3]);
$lcErase = eraseUserAccount($lcUrsula, 'Lc-pass-ursula', true, 'switch_off', lcOptions());
lcCheck($lcErase['success'] === true, 'the member deletes their account during a cooling-off: it goes ahead as usual');

// ==============================================================================
// V. Round twelve, Low 3 (#193): a code never made (waiting for its check)
//    that is suspended and then lifted waits for its check again
// ==============================================================================
echo PHP_EOL . 'V. A never-made code suspended and lifted is not left stuck (#193 L3)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcVic = lcUser('vic');
foreach (['deferred' => 10, 'checked' => 0] as $lcCase => $lcUsedAtLift) {
    lcSetUsage(10, 0);
    $lcV = (int) createDynamicRedirectForOwner($lcVic, 'https://example.com/v-never-' . $lcCase, lcOptions())['row']['redirectID'];
    dynamicQrSuspend($lcV, ['type' => 'admin', 'admin' => $lcAdminRow], 'Admin test: a code still waiting for its check', lcOptions(['notify' => false]));
    lcCheck(lcCode($lcV)['syncState'] === 'unlinked' && lcQueue($lcV)[0]['status'] === 'cancelled', $lcCase . ': setup: a new code waiting for its check is suspended (its waiting check closed)');
    lcSetUsage($lcUsedAtLift, 0);
    $GLOBALS['lcGo2']['requests'] = [];
    $lcLift = dynamicQrRestore($lcV, $lcAdminRow, 'Test: lifted before it was ever made', lcOptions(['seenReportID' => 0]));
    $lcLast = lcQueue($lcV)[count(lcQueue($lcV)) - 1];
    lcCheck($lcLift['ok'] && lcCode($lcV)['suspendedAt'] === null && $lcLast['status'] === 'waiting' && $lcLast['occasion'] === 'create' && (int) $lcLast['wentLive'] === 0 && (int) $lcLast['requestedByUserID'] === $lcVic && $GLOBALS['lcGo2']['requests'] === [], $lcCase . ': the lift puts it back in the queue as a new code waiting for its check, asked for by its owner (nothing is made or live yet)');
    lcCheck(str_contains($lcLift['message'], 'never made'), $lcCase . ': ...and the admin is told why in plain words');
    lcSetUsage(0, 0);
    linkCheckProcessQueue(lcOptions());
    lcCheck(lcCode($lcV)['syncState'] === 'active' && lcRemote(lcCode($lcV)) === 'https://example.com/v-never-' . $lcCase, $lcCase . ': the queue job then makes it (it no longer sits "unlinked" for ever, counted against the limit)');
}

// ==============================================================================
// W. Round twelve, Info 1 and Info 2 (#193): a harmful answer to a lift's
//    waiting check is never recorded against the admin; a waiting change
//    dropped because the member's account is suspended is told to them
// ==============================================================================
echo PHP_EOL . 'W. A lift\'s check is not the admin\'s failed link; a dropped change is told (#193 I1, I2)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$lcWes = lcUser('wes');
lcSetUsage(0, 0);
$lcW1 = (int) createDynamicRedirectForOwner($lcWes, 'https://lift-bad.example/w', lcOptions())['row']['redirectID'];
dynamicQrSuspend($lcW1, ['type' => 'admin', 'admin' => $lcAdminRow], 'Admin test: suspended, to be lifted', lcOptions(['notify' => false]));
lcSetUsage(10, 0);
dynamicQrRestore($lcW1, $lcAdminRow, 'Test: lifted while the check cannot be made', lcOptions(['seenReportID' => 0]));
$GLOBALS['lcRisk']['listed'] = ['https://lift-bad.example/w'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
$GLOBALS['lcRisk']['listed'] = [];
$lcHitsW = lcRows('SELECT `userID`, `redirectID` FROM `tblLinkSafetyHits` WHERE `destinationURL` = ?', 's', ['https://lift-bad.example/w']);
lcCheck(lcCode($lcW1)['suspendedAt'] !== null && count($lcHitsW) === 1 && $lcHitsW[0]['userID'] === null && (int) $lcHitsW[0]['redirectID'] === $lcW1, 'the lift\'s waiting check finds it harmful: suspended again, and the record names the code but NOT the admin who lifted it');
lcCheck(linkTrustFailureCount($lcAdmin, 30, null) === 0 && linkTrustFailureCount($lcWes, 30, null) === 0, '...so it counts as nobody\'s failed link (not the admin\'s, and not the owner\'s: decision 0055 item 4)');
lcSetUsage(0, 0);
$lcW2 = (int) createDynamicRedirectForOwner($lcWes, 'https://example.com/w-live', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcWes, (string) lcCode($lcW2)['redirectUUID'], ['destination_url' => 'https://example.com/w-waiting'], lcOptions());
$lcW3 = (int) createDynamicRedirectForOwner($lcWes, 'https://example.com/w-new', lcOptions())['row']['redirectID'];
lcExec("UPDATE `tblUsers` SET `status` = 'suspended' WHERE `userID` = ?", 'i', [$lcWes]);
$lcBefore = lcLastEmailId();
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
$lcWesMail = '';
foreach (lcEmails('lc-wes@lc.cuercode.invalid', $lcBefore) as $lcMail) {
    $lcWesMail .= renderEmailTemplate('dynamic_qr_notice', json_decode((string) $lcMail['paramsJSON'], true))[1];
}
lcCheck(lcQueue($lcW2)[0]['status'] === 'cancelled' && lcRemote(lcCode($lcW2)) === 'https://example.com/w-live' && lcCode($lcW3)['syncState'] === 'failed', 'the member\'s account is suspended: the waiting change is dropped (the code is as it was) and the waiting new code is not made (it stops counting)');
lcCheck(str_contains($lcWesMail, 'w-waiting') && str_contains($lcWesMail, 'w-new') && str_contains($lcWesMail, 'your account cannot change dynamic codes'), '...and the member is told about each, in plain words');
lcExec("UPDATE `tblUsers` SET `status` = 'active' WHERE `userID` = ?", 'i', [$lcWes]);

// ==============================================================================
// X. Round twelve, Low 4 (#193): the waiting list keeps an address only while
//    it waits (and a few days after, by a Global Admin setting), and nothing
//    of a deleted account once it has been checked
// ==============================================================================
echo PHP_EOL . 'X. The waiting list does not keep addresses for ever (#193 L4)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcClosedBefore = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `status` <> 'waiting'")[0]['c'];
lcExec("UPDATE `tblLinkCheckQueue` SET `decidedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY) WHERE `status` <> 'waiting' AND `queueID` % 2 = 0");
$lcEmptiedBefore = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `destinationURL` = ''")[0]['c'];
$lcOldClosed = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `status` <> 'waiting' AND `destinationURL` <> '' AND `decidedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)")[0]['c'];
$lcXena = lcUser('xena');
adminLinkTrustChange($lcAdminRow, $lcXena, 'grant', 'Test: L4');
lcSetUsage(10, 0);
$lcX1 = (int) createDynamicRedirectForOwner($lcXena, 'https://example.com/x-live', lcOptions())['row']['redirectID'];
lcCheck(lcQueue($lcX1)[0]['status'] === 'waiting' && (int) lcQueue($lcX1)[0]['wentLive'] === 1, 'setup: a trusted member\'s live link waits for its check');
$lcPurged = linkCheckEmptyClosedEntries();
$lcClosedAfter = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `status` <> 'waiting'")[0]['c'];
lcCheck($lcOldClosed > 0 && $lcPurged >= $lcOldClosed && $lcClosedAfter === $lcClosedBefore && (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `destinationURL` = '' AND `status` <> 'waiting'")[0]['c'] === $lcEmptiedBefore + $lcPurged && linkCheckEmptyClosedEntries() === 0 && lcQueue($lcX1)[0]['status'] === 'waiting', 'the daily job empties finished entries older than 7 days (' . $lcPurged . ') once, keeps every record and never touches one still waiting');
getDB()->begin_transaction();
dynamicQrMarkOwnerErased($lcXena, 'keep_forever', time());
getDB()->commit();
lcCheck(count(lcQueue($lcX1)) === 1 && lcQueue($lcX1)[0]['status'] === 'waiting', 'the member deletes their account: their live link is still checked');
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
lcCheck(lcQueue($lcX1)[0]['status'] === 'safe', '...it is checked');
linkCheckEmptyClosedEntries();
lcCheck(count(lcQueue($lcX1)) === 1 && lcQueue($lcX1)[0]['status'] === 'safe' && lcQueue($lcX1)[0]['destinationURL'] === '' && (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `destinationURL` = ?', 's', ['https://example.com/x-live'])[0]['c'] === 0, '...and once it has been checked, the next daily run removes the address at once (the outcome stays)');

// ==============================================================================
// Y. Decision 0056: a trusted member's earlier, already replaced address is
//    found harmful: the code keeps working, the member is flagged and
//    warned, the administrators are told; the harmful address is never left
//    live (still the code's own, switched off, or a waiting change)
// ==============================================================================
echo PHP_EOL . 'Y. A replaced link found harmful: keep the safe one, flag and tell (decision 0056)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$lcYan = lcUser('yan');
$lcYanEmail = 'lc-yan@lc.cuercode.invalid';
adminLinkTrustChange($lcAdminRow, $lcYan, 'grant', 'Test: decision 0056');
// 🕰️ Failed links are counted from AFTER the grant; the grant and the first
//    check can fall in the same second here, so the count starts a little earlier.
lcExec("UPDATE `tblLinkTrust` SET `failuresCountAfter` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE `subjectType` = 'user' AND `subjectID` = ?", 'i', [$lcYan]);
$lcLiveFirst = static function (string $lcUrl) use ($lcYan): int {
    lcSetUsage(10, 0);
    $lcMade = createDynamicRedirectForOwner($lcYan, $lcUrl, lcOptions());
    if (!isset($lcMade['row']['redirectID'])) {
        echo '    (create refused: ' . (string) $lcMade['errorCode'] . ' ' . (string) $lcMade['message'] . ')' . PHP_EOL;
        return 0;
    }
    return (int) $lcMade['row']['redirectID'];
};
$lcChangeLiveFirst = static function (int $lcCode, array $lcBody) use ($lcYan): array {
    lcSetUsage(10, 0);
    return dynamicQrChangeForOwner($lcYan, (string) lcCode($lcCode)['redirectUUID'], $lcBody, lcOptions());
};

// 1️⃣ Replaced by a safe address.
$lcY1 = $lcLiveFirst('https://y-bad.example/one');
$lcChangeLiveFirst($lcY1, ['destination_url' => 'https://example.com/y-safe']);
lcCheck(lcRemote(lcCode($lcY1)) === 'https://example.com/y-safe' && count(lcQueue($lcY1)) === 2, 'setup: a trusted member\'s code went live at y-bad before its check, then was changed to y-safe (also live first)');
$GLOBALS['lcRisk']['listed'] = ['https://y-bad.example/one'];
$lcBefore = lcLastEmailId();
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
$lcRowY1 = lcCode($lcY1);
lcCheck($lcRowY1['suspendedAt'] === null && lcRemote($lcRowY1) === 'https://example.com/y-safe' && lcQueue($lcY1)[0]['status'] === 'unsafe' && lcQueue($lcY1)[0]['lastReason'] === 'listed_replaced' && lcQueue($lcY1)[1]['status'] === 'safe', 'the earlier address is found harmful AFTER it was replaced: the code is NOT suspended and keeps sending people to the safe address');
$lcFlags = lcRows('SELECT `userID`, `redirectID`, `destinationURL`, `reviewedAt` FROM `tblLinkReviewFlags` WHERE `userID` = ?', 'i', [$lcYan]);
$lcFlagAudit = lcRows("SELECT `actorType` FROM `tblAdminAuditLog` WHERE `action` = 'link_trust.flag' AND `entityKey` = ?", 's', [(string) $lcYan]);
lcCheck(count($lcFlags) === 1 && (int) $lcFlags[0]['redirectID'] === $lcY1 && $lcFlags[0]['destinationURL'] === 'https://y-bad.example/one' && $lcFlags[0]['reviewedAt'] === null && count($lcFlagAudit) === 1 && $lcFlagAudit[0]['actorType'] === 'system', '...the member\'s account is FLAGGED for a manual review (in the admin change log, by the system)');
$lcYanMail = lcEmails($lcYanEmail, $lcBefore);
lcCheck(count($lcYanMail) === 1 && str_contains((string) $lcYanMail[0]['paramsJSON'], 'keeps working') && str_contains((string) $lcYanMail[0]['paramsJSON'], 'our team will look at your account') && !str_contains((string) $lcYanMail[0]['paramsJSON'], 'y-bad') && str_contains(renderEmailTemplate('dynamic_qr_notice', json_decode((string) $lcYanMail[0]['paramsJSON'], true))[1], 'https[:]//y-bad[.]example/one'), '...the member is warned by email in plain words (the harmful address shown made safe to read, not as a link)');
$lcAdminMail = implode(' ', array_column(array_merge(lcEmails('abuse@cuercode.net', $lcBefore), lcEmails('lc-admin@lc.cuercode.invalid', $lcBefore)), 'paramsJSON'));
lcCheck(str_contains($lcAdminMail, 'NOT suspended') && str_contains($lcAdminMail, 'manual review') && count(lcEmails('abuse@cuercode.net', $lcBefore)) >= 1 && count(lcEmails('lc-admin@lc.cuercode.invalid', $lcBefore)) >= 1, '...the abuse mailbox AND the Global Admin are emailed, suggesting a manual review');
lcCheck(linkTrustIsTrusted($lcYan) && linkTrustFailureCount($lcYan, 30, linkTrustRow('user', $lcYan)['failuresCountAfter']) === 1, '...one failed link (below the three): trust is NOT paused - the count still only decides the automatic pause');

// 2️⃣ Replaced by an address still waiting for its own check: #196 M3 -
//    the newer address is checked FIRST (never assumed safe).
$lcY2 = $lcLiveFirst('https://y-bad.example/two');
$lcChangeLiveFirst($lcY2, ['destination_url' => 'https://y-later.example/two']);
$GLOBALS['lcRisk']['listed'] = ['https://y-bad.example/two'];
$lcBefore = lcLastEmailId();
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcY2)['suspendedAt'] === null && lcRemote(lcCode($lcY2)) === 'https://y-later.example/two' && lcQueue($lcY2)[1]['status'] === 'safe' && lcUsage()['newChecks'] === 2, 'replaced by an address still WAITING for its own check: that address is checked at once (#196 M3), passes, and the code keeps working with it');
lcCheck(str_contains(implode(' ', array_column(lcEmails('abuse@cuercode.net', $lcBefore), 'paramsJSON')), 'checked just now'), '...and the administrators are told it passed its own check just now');
$lcY2b = $lcLiveFirst('https://y-bad.example/two-b');
$lcChangeLiveFirst($lcY2b, ['destination_url' => 'https://y-later.example/two-b']);
$GLOBALS['lcRisk']['listed'] = ['https://y-bad.example/two-b', 'https://y-later.example/two-b'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcY2b)['suspendedAt'] !== null && lcQueue($lcY2b)[1]['status'] === 'unsafe', '...when that newer address is found harmful too (it is the code\'s own), the code IS suspended at once');
lcCheck(linkTrustRow('user', $lcYan)['status'] === 'paused', '...and that third failed link within 30 days PAUSES the member\'s trust automatically, as before (decision 0053)');
adminLinkTrustChange($lcAdminRow, $lcYan, 'grant', 'Test: reviewed, trusted again for the next cases');

// 3️⃣ Still the code's own address, but switched off.
$lcY3 = $lcLiveFirst('https://y3-bad.example/three');
$lcChangeLiveFirst($lcY3, ['active' => false]);
$GLOBALS['lcRisk']['listed'] = ['https://y3-bad.example/three'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcY3)['suspendedAt'] !== null, 'the harmful address is still the code\'s saved destination, though the code is switched off (switching it on would put it live): SUSPENDED');

// 4️⃣ A waiting change back to the harmful address is refused at once.
lcSetting('link_trust_waiting_max', '2');
$lcY4 = $lcLiveFirst('https://y4-bad.example/four');
$lcChangeLiveFirst($lcY4, ['destination_url' => 'https://example.com/y4-safe']);
$lcOut = $lcChangeLiveFirst($lcY4, ['destination_url' => 'https://y4-bad.example/four']);
$lcY4Queue = lcQueue($lcY4);
lcCheck((int) $lcOut['httpCode'] === 202 && (int) $lcY4Queue[2]['wentLive'] === 0 && $lcY4Queue[2]['status'] === 'waiting', 'setup: past the live-and-waiting limit, a change BACK to the first address waits (not live)');
$GLOBALS['lcRisk']['listed'] = ['https://y4-bad.example/four'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
$lcY4Queue = lcQueue($lcY4);
lcCheck(lcCode($lcY4)['suspendedAt'] === null && lcRemote(lcCode($lcY4)) === 'https://example.com/y4-safe' && $lcY4Queue[2]['status'] === 'unsafe', 'the first address is found harmful: the code keeps its safe address, and the waiting change back to the harmful one is refused at once (never applied later)');
lcSetting('link_trust_waiting_max', '20');

// 5️⃣ An admin's lift replaced by the owner: nobody is flagged; admins told.
$lcY5 = (int) createDynamicRedirectForOwner($lcYan, 'https://y-lift.example/five', lcOptions(['linkSafety' => ['budget' => static function (string $a, string $o, string $d): string {
    return '2026-01-01';
}]]))['row']['redirectID'];
dynamicQrSuspend($lcY5, ['type' => 'admin', 'admin' => $lcAdminRow], 'Admin test: lift then change', lcOptions(['notify' => false]));
lcSetUsage(10, 0);
dynamicQrRestore($lcY5, $lcAdminRow, 'Test: lifted, check waits', lcOptions(['seenReportID' => 0]));
lcSetUsage(0, 0);
dynamicQrChangeForOwner($lcYan, (string) lcCode($lcY5)['redirectUUID'], ['destination_url' => 'https://example.com/y5-new'], lcOptions());
$GLOBALS['lcRisk']['listed'] = ['https://y-lift.example/five'];
$lcFlagsBefore = (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkReviewFlags`')[0]['c'];
$lcBefore = lcLastEmailId();
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcY5)['suspendedAt'] === null && (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkReviewFlags`')[0]['c'] === $lcFlagsBefore && str_contains(implode(' ', array_column(lcEmails('abuse@cuercode.net', $lcBefore), 'paramsJSON')), 'administrator\'s lift'), 'an address put live by an admin\'s LIFT, already replaced by the owner, is found harmful: not suspended, the member not flagged (not their link), the administrators told');
$GLOBALS['lcRisk']['listed'] = [];

// 6️⃣ A waiting change that said "safe" a moment ago (but could not be made
//    yet) is not applied once its address is on record as harmful.
$lcY6 = (int) createDynamicRedirectForOwner($lcYan, 'https://example.com/y6-old', lcOptions(['linkSafety' => ['budget' => static function (string $a, string $o, string $d): string {
    return '2026-01-01';
}]]))['row']['redirectID'];
lcSetting('link_trust_waiting_max', '1');
lcExec("INSERT INTO `tblLinkCheckQueue` (`redirectID`, `destinationURL`, `occasion`, `wentLive`, `requestedByUserID`, `status`, `safeAt`) VALUES (?, 'https://y6-bad.example/now-listed', 'change', 0, ?, 'waiting', UTC_TIMESTAMP())", 'ii', [$lcY6, $lcYan]);
lcSetting('link_trust_waiting_max', '20');
urlReputationRecordHit('https://y6-bad.example/now-listed', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'recheck', null, null);
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
$lcY6Queue = lcQueue($lcY6);
lcCheck(lcRemote(lcCode($lcY6)) === 'https://example.com/y6-old' && $lcY6Queue[count($lcY6Queue) - 1]['status'] === 'unsafe', 'a waiting change that said "safe" a moment ago is NOT applied once its address is on record as harmful: refused');

// 🖥️ The screens, and the review.
$lcYanToken = bin2hex(random_bytes(32));
lcExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$lcYanToken, $lcYan]);
$lcPage = $lcRender(['page' => 'account/dynamic-codes', 'userID' => $lcYan, 'token' => $lcYanToken, 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => false, 'csrf' => $lcCsrf]);
lcCheck(str_contains($lcPage, 'Our team will review your account') && str_contains($lcPage, 'y-bad[.]example') && !str_contains($lcPage, 'href="https://y-bad') && !str_contains($lcPage, 'Fatal'), 'My dynamic codes warns the member on the page too, in plain words (the address made safe to read)');
$lcPage = $lcRender(array_merge($lcAdminReq, ['get' => []]));
lcCheck(str_contains($lcPage, 'Members flagged for a review') && str_contains($lcPage, 'y-bad[.]example') && str_contains($lcPage, 'Mark as reviewed') && !str_contains($lcPage, 'Fatal') && !str_contains($lcPage, 'Warning:'), '/admin/trust/ lists the flagged member for the administrators, with "Mark as reviewed"');
$lcFlagIds = array_column(lcRows('SELECT `flagID` FROM `tblLinkReviewFlags` WHERE `userID` = ? AND `reviewedAt` IS NULL', 'i', [$lcYan]), 'flagID');
lcCheck(adminLinkReviewFlagClose($lcNotAdmin, (int) $lcFlagIds[0], 'I say so')['ok'] === false && adminLinkReviewFlagClose($lcAdminRow, (int) $lcFlagIds[0], ' ')['ok'] === false, 'only a Global Admin, with a note, can mark a flag reviewed');
foreach ($lcFlagIds as $lcFlagId) {
    adminLinkReviewFlagClose($lcAdminRow, (int) $lcFlagId, 'Reviewed: a hacked partner page, now removed');
}
lcCheck(linkReviewFlagsOpenFor($lcYan) === [] && count(lcRows("SELECT `auditID` FROM `tblAdminAuditLog` WHERE `action` = 'link_trust.flag_review' AND `entityKey` = ?", 's', [(string) $lcYan])) === count($lcFlagIds), '...reviewed: no open flag, each review in the admin change log');
$lcPage = $lcRender(['page' => 'account/dynamic-codes', 'userID' => $lcYan, 'token' => $lcYanToken, 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => false, 'csrf' => $lcCsrf]);
lcCheck(!str_contains($lcPage, 'Our team will review your account'), '...and the warning leaves the member\'s page');

// ==============================================================================
// Z1. Round fourteen, M2 (#196): the same address spelt differently is ONE
//     address everywhere it is compared - the undo limit, "was the harmful
//     address replaced?", the record of harmful answers, the waiting list
//     and the failed-link count - while Go2My.Link still gets the member's
//     own spelling
// ==============================================================================
echo PHP_EOL . 'Z1. One address, however it is spelt (#196 M2)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$GLOBALS['lcRisk']['listed'] = [];
lcCheck(function_exists('urlReputationHitsCanonicalReady') && urlReputationHitsCanonicalReady(true) === true, 'upgrade 0020: the record of harmful answers has its canonical fingerprint column');

// ↩️ The undo limit (decision 0059) cannot be got round by spelling.
$lcZoe = lcUser('zoe');
lcSetUsage(0, 0);
$lcZ1 = (int) createDynamicRedirectForOwner($lcZoe, 'https://example.com/z1-page', lcOptions())['row']['redirectID'];
$lcZ1Uuid = (string) lcCode($lcZ1)['redirectUUID'];
$lcOut = dynamicQrChangeForOwner($lcZoe, $lcZ1Uuid, ['destination_url' => 'https://example.com/z1-page#menu'], lcOptions());
$lcZ1History = lcRows('SELECT `isUndo` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? ORDER BY `historyID`', 'i', [$lcZ1]);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote(lcCode($lcZ1)) === 'https://example.com/z1-page#menu' && array_column($lcZ1History, 'isUndo') === [0], 'an honest member adding "#menu" to the address the code uses now: made, NOT an undo, and Go2My.Link gets "#menu" as typed');
dynamicQrChangeForOwner($lcZoe, $lcZ1Uuid, ['destination_url' => 'https://example.com/z1-other'], lcOptions());
$lcOut = dynamicQrChangeForOwner($lcZoe, $lcZ1Uuid, ['destination_url' => 'https://example.com:443/z1-p%61ge/#again'], lcOptions());
$lcZ1History = lcRows('SELECT `isUndo` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? ORDER BY `historyID`', 'i', [$lcZ1]);
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && (int) $lcZ1History[count($lcZ1History) - 1]['isUndo'] === 1, 'going back to the first address spelt ":443/z1-p%61ge/#again" IS an undo (today\'s one is made)');
lcCheck(lcRemote(lcCode($lcZ1)) === 'https://example.com:443/z1-p%61ge/#again' && lcCode($lcZ1)['destinationURL'] === 'https://example.com:443/z1-p%61ge/#again', '...and the address kept and sent to Go2My.Link is exactly the member\'s spelling');
$lcOut = dynamicQrChangeForOwner($lcZoe, $lcZ1Uuid, ['destination_url' => 'https://EXAMPLE.com/./z1-other/'], lcOptions());
lcCheck(!$lcOut['ok'] && (int) $lcOut['httpCode'] === 429 && $lcOut['errorCode'] === 'UNDO_LIMIT_REACHED' && lcRemote(lcCode($lcZ1)) === 'https://example.com:443/z1-p%61ge/#again', 'a SECOND undo the same day, to the other address spelt "EXAMPLE.com/./z1-other/", is refused (429 UNDO_LIMIT_REACHED)');
$lcOut = dynamicQrChangeForOwner($lcZoe, $lcZ1Uuid, ['destination_url' => 'https://example.com/z1-other?page=2'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200, 'the same page with a different query is a different address (decision 0063): not an undo, made');

// 🗄️ The record of harmful answers finds any spelling (and older answers).
lcSetUsage(0, 0);
urlReputationRecordHit('https://z1-cache.example/x', ['provider' => 'webrisk', 'threatTypes' => ['SOCIAL_ENGINEERING'], 'expiresAt' => time() + 600], 'create', null, null);
$GLOBALS['lcRisk']['requests'] = 0;
$lcOut = createDynamicRedirectForOwner($lcZoe, 'https://Z1-CACHE.example.:443/x/#y', lcOptions());
lcCheck(!$lcOut['ok'] && (int) $lcOut['httpCode'] === 422 && $lcOut['errorCode'] === 'DESTINATION_UNSAFE' && $GLOBALS['lcRisk']['requests'] === 0, 'an address on record as harmful, spelt another way, is refused from the record (422, no check spent)');
lcExec('INSERT INTO `tblLinkSafetyHits` (`urlHash`, `destinationURL`, `provider`, `threatTypes`, `occasion`, `expiresAt`, `createdAt`) VALUES (?, ?, \'webrisk\', \'MALWARE\', \'create\', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP())', 'ss', [hash('sha256', 'https://z1-old.example/p'), 'https://z1-old.example/p']);
$lcOut = createDynamicRedirectForOwner($lcZoe, 'https://z1-old.example/p/', lcOptions());
lcCheck(!$lcOut['ok'] && $lcOut['errorCode'] === 'DESTINATION_UNSAFE' && $GLOBALS['lcRisk']['requests'] === 0, '...and so is one recorded BEFORE upgrade 0020 (no canonical fingerprint), spelt another way');
$lcOut = createDynamicRedirectForOwner($lcZoe, 'https://z1-cache.example/x?y=1', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && $GLOBALS['lcRisk']['requests'] === 1, 'the same page with a different query is checked as its own address (decision 0063)');

// 🧮 One harmful address spelt two ways is ONE failed link.
$lcZara = lcUser('zara');
urlReputationRecordHit('https://z1-fail.example/a', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'create', null, $lcZara);
urlReputationRecordHit('https://z1-fail.example:443/a/', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'change', null, $lcZara);
lcCheck(linkTrustFailureCount($lcZara, 30, null) === 1, 'one harmful address spelt two ways counts as ONE failed link (a member is not paused for spellings)');

// 🚩 Decision 0056: the harmful page spelt another way is NOT "replaced".
$lcZed = lcUser('zed');
adminLinkTrustChange($lcAdminRow, $lcZed, 'grant', 'Test: #196 M2');
lcSetUsage(10, 0);
$lcZ2 = (int) createDynamicRedirectForOwner($lcZed, 'https://z1-bad.example/page', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcZed, (string) lcCode($lcZ2)['redirectUUID'], ['destination_url' => 'https://z1-bad.example/page/#x'], lcOptions());
lcCheck(lcRemote(lcCode($lcZ2)) === 'https://z1-bad.example/page/#x' && count(lcQueue($lcZ2)) === 2, 'setup: a trusted member\'s code went live at z1-bad/page, then "changed" to z1-bad/page/#x (both live first)');
$GLOBALS['lcRisk']['listed'] = ['https://z1-bad.example/page'];
$lcFlagsBefore = (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkReviewFlags`')[0]['c'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcZ2)['suspendedAt'] !== null && (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkReviewFlags`')[0]['c'] === $lcFlagsBefore, 'the first is found harmful: the code is SUSPENDED (the harmful page is still live under another spelling, so it was not replaced)');

// ⏳ A waiting change back to the harmful address, spelt another way, is refused.
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcSetting('link_trust_waiting_max', '2');
lcSetUsage(10, 0);
$lcZ3 = (int) createDynamicRedirectForOwner($lcZed, 'https://z1w-bad.example/four', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcZed, (string) lcCode($lcZ3)['redirectUUID'], ['destination_url' => 'https://example.com/z1w-safe'], lcOptions());
lcSetUsage(10, 0);
$lcOut = dynamicQrChangeForOwner($lcZed, (string) lcCode($lcZ3)['redirectUUID'], ['destination_url' => 'https://z1w-bad.example/four/#back'], lcOptions());
$lcZ3Queue = lcQueue($lcZ3);
lcCheck((int) $lcOut['httpCode'] === 202 && (int) $lcZ3Queue[count($lcZ3Queue) - 1]['wentLive'] === 0, 'setup: past the live-and-waiting limit, a change back to the first address spelt "/four/#back" waits (not live)');
$GLOBALS['lcRisk']['listed'] = ['https://z1w-bad.example/four'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
$lcZ3Queue = lcQueue($lcZ3);
lcCheck(lcCode($lcZ3)['suspendedAt'] === null && lcRemote(lcCode($lcZ3)) === 'https://example.com/z1w-safe' && $lcZ3Queue[count($lcZ3Queue) - 1]['status'] === 'unsafe', 'the first address is found harmful: the waiting change back to it under another spelling is refused at once');
lcSetting('link_trust_waiting_max', '20');
$GLOBALS['lcRisk']['listed'] = [];

// ==============================================================================
// Z2. Round fourteen, M3 (#196): when a harmful earlier address has been
//     replaced, the newer address is never assumed safe: one that has not
//     passed its own check is checked first; when it cannot be checked now
//     it stays live, first in line, and the administrators are told
// ==============================================================================
echo PHP_EOL . 'Z2. A replacement address is checked before the code is left working (#196 M3)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$GLOBALS['lcRisk']['listed'] = [];
$lcZack = lcUser('zack');
adminLinkTrustChange($lcAdminRow, $lcZack, 'grant', 'Test: #196 M3');
$lcHarmfulOnRecord = static function (string $lcUrl): void {
    urlReputationRecordHit($lcUrl, ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'queued', null, null);
};

// ⏳ The newer address cannot be checked now (the day's checks used up).
lcSetUsage(10, 0);
$lcZ4 = (int) createDynamicRedirectForOwner($lcZack, 'https://z2-bad.example/a', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcZack, (string) lcCode($lcZ4)['redirectUUID'], ['destination_url' => 'https://z2-later.example/a'], lcOptions());
$lcHarmfulOnRecord('https://z2-bad.example/a');
$lcBefore = lcLastEmailId();
lcSetUsage(10, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
$lcZ4Queue = lcQueue($lcZ4);
lcCheck(lcCode($lcZ4)['suspendedAt'] === null && lcRemote(lcCode($lcZ4)) === 'https://z2-later.example/a' && $lcZ4Queue[0]['lastReason'] === 'listed_replaced' && $lcZ4Queue[1]['status'] === 'waiting' && (int) $lcZ4Queue[1]['wentLive'] === 1, 'the earlier address is harmful, the newer one cannot be checked just now: the code keeps working (decisions 0053, 0058, 0061 allow a trusted member\'s link live before its check) and the newer one keeps its place, live first in the queue');
lcCheck(str_contains(implode(' ', array_column(lcEmails('abuse@cuercode.net', $lcBefore), 'paramsJSON')), 'could NOT be checked just now'), '...and the administrators are told plainly that the newer address is not checked yet');
$GLOBALS['lcRisk']['listed'] = ['https://z2-later.example/a'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcZ4)['suspendedAt'] !== null, '...it is checked first when checks are available again; harmful, so the code is suspended');
$GLOBALS['lcRisk']['listed'] = [];

// 🧾 The newer address's waiting check was lost: it is queued again.
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
adminLinkTrustChange($lcAdminRow, $lcZack, 'grant', 'Test: #196 M3, again');
lcSetUsage(10, 0);
$lcZ5 = (int) createDynamicRedirectForOwner($lcZack, 'https://z2b-bad.example/b', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcZack, (string) lcCode($lcZ5)['redirectUUID'], ['destination_url' => 'https://z2b-later.example/b'], lcOptions());
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `redirectID` = ? AND `destinationURL` = ?', 'is', [$lcZ5, 'https://z2b-later.example/b']);
$lcHarmfulOnRecord('https://z2b-bad.example/b');
lcSetUsage(10, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
$lcZ5Waiting = lcRows("SELECT `destinationURL`, `wentLive` FROM `tblLinkCheckQueue` WHERE `redirectID` = ? AND `status` = 'waiting'", 'i', [$lcZ5]);
lcCheck(lcCode($lcZ5)['suspendedAt'] === null && count($lcZ5Waiting) === 1 && $lcZ5Waiting[0]['destinationURL'] === 'https://z2b-later.example/b' && (int) $lcZ5Waiting[0]['wentLive'] === 1, 'the newer address had no waiting check (and the code\'s last answer was not "safe"): it cannot be checked now, so it is put back in the queue as live, never forgotten');

// ✅ The newer address already passed its own check: nothing is spent.
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcSetUsage(10, 0);
$lcZ6 = (int) createDynamicRedirectForOwner($lcZack, 'https://z2c-bad.example/c', lcOptions())['row']['redirectID'];
lcSetUsage(0, 0);
dynamicQrChangeForOwner($lcZack, (string) lcCode($lcZ6)['redirectUUID'], ['destination_url' => 'https://z2c-checked.example/c'], lcOptions());
lcCheck(lcCode($lcZ6)['safetyVerdict'] === 'safe' && count(lcQueue($lcZ6)) === 1, 'setup: the newer address was checked (safe) before it went live');
$lcHarmfulOnRecord('https://z2c-bad.example/c');
$GLOBALS['lcRisk']['requests'] = 0;
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcZ6)['suspendedAt'] === null && $GLOBALS['lcRisk']['requests'] === 0 && lcQueue($lcZ6)[0]['lastReason'] === 'listed_replaced', '...the earlier one is found harmful: the code keeps the checked address, and no second check is spent on it');

// ==============================================================================
// Z3. Round fourteen, L1 and L2 (#196): a lifted never-made code is never
//     taken as "checked safe" without a check; a change that was not made
//     does not use up the code's changes for the day
// ==============================================================================
echo PHP_EOL . 'Z3. No "checked" without a check; failed changes are not counted (#196 L1, L2)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$GLOBALS['lcRisk']['listed'] = [];
$lcLiz = lcUser('liz');
lcSetUsage(10, 0);
$lcZ7 = (int) createDynamicRedirectForOwner($lcLiz, 'https://z3-never.example/a', lcOptions())['row']['redirectID'];
dynamicQrSuspend($lcZ7, ['type' => 'admin', 'admin' => $lcAdminRow], 'Admin test: #196 L1', lcOptions(['notify' => false]));
// 🔌 Not "on" at the lift, so the lift itself makes no check.
lcExec("UPDATE `tblQRRedirects` SET `isActive` = 0, `disabledReason` = 'owner' WHERE `redirectID` = ?", 'i', [$lcZ7]);
lcSetUsage(0, 0);
$GLOBALS['lcRisk']['requests'] = 0;
$lcLift = dynamicQrRestore($lcZ7, $lcAdminRow, 'Test: lifted, no check made', lcOptions(['seenReportID' => 0]));
$lcZ7Last = lcRows("SELECT `status`, `safeAt` FROM `tblLinkCheckQueue` WHERE `redirectID` = ? ORDER BY `queueID` DESC LIMIT 1", 'i', [$lcZ7])[0];
lcCheck($lcLift['ok'] && $GLOBALS['lcRisk']['requests'] === 0 && $lcZ7Last['status'] === 'waiting' && $lcZ7Last['safeAt'] === null, 'a never-made code lifted while not "on" (no check made by the lift) waits for its check, NOT marked "checked safe"');
$GLOBALS['lcRisk']['listed'] = ['https://z3-never.example/a'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions());
lcCheck(lcCode($lcZ7)['syncState'] === 'failed' && lcRemote(lcCode($lcZ7)) === '', '...so the queue job really checks it: harmful, never made');
$GLOBALS['lcRisk']['listed'] = [];

lcSetting('dynamic_code_changes_per_day', '2');
lcSetUsage(0, 0);
$lcZ8 = (int) createDynamicRedirectForOwner($lcLiz, 'https://example.com/z3-start', lcOptions())['row']['redirectID'];
$lcZ8Uuid = (string) lcCode($lcZ8)['redirectUUID'];
$GLOBALS['lcRisk']['listed'] = ['https://z3-bad.example/one', 'https://z3-bad.example/two'];
$lcRefused = [];
foreach (['https://z3-bad.example/one', 'https://z3-bad.example/two'] as $lcBadUrl) {
    $lcRefused[] = (string) dynamicQrChangeForOwner($lcLiz, $lcZ8Uuid, ['destination_url' => $lcBadUrl], lcOptions())['errorCode'];
}
$GLOBALS['lcRisk']['listed'] = [];
$lcZ8Count = lcRows('SELECT COALESCE(MAX(`changes`), 0) AS `c` FROM `tblLinkCheckCodeChanges` WHERE `redirectID` = ? AND `changeDate` = UTC_DATE()', 'i', [$lcZ8]);
lcCheck($lcRefused === ['DESTINATION_UNSAFE', 'DESTINATION_UNSAFE'] && (int) $lcZ8Count[0]['c'] === 0, 'two changes refused by the safety check (limit 2 a day) use none of the code\'s changes for the day');
$lcOut = dynamicQrChangeForOwner($lcLiz, $lcZ8Uuid, ['destination_url' => 'https://example.com/z3-good'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote(lcCode($lcZ8)) === 'https://example.com/z3-good', '...so the member\'s next, good change is made (it was refused with 429 before)');
lcSetting('dynamic_code_changes_per_day', '10');

// ==============================================================================
// Z4. Decision 0061 (#196): a trusted member past their OWN daily allowance
//     goes live first and is checked later - and the number of their links
//     live but not yet checked never passes the "live and waiting" limit,
//     also for requests at the same moment and for changes
// ==============================================================================
echo PHP_EOL . 'Z4. Trusted, past their own allowance: live first, bounded by the limit (decision 0061)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
$lcOla = lcUser('ola');
adminLinkTrustChange($lcAdminRow, $lcOla, 'grant', 'Test: decision 0061');
lcSetting('link_check_allowance_trusted_per_day', '1');
lcSetting('link_trust_waiting_max', '3');
lcSetUsage(0, 0);
$lcZ9 = (int) createDynamicRedirectForOwner($lcOla, 'https://example.com/z4-checked', lcOptions())['row']['redirectID'];
lcCheck(lcCode($lcZ9)['safetyVerdict'] === 'safe' && lcQueue($lcZ9) === [], 'setup: her one check of the day is used (the code was checked at once)');
$GLOBALS['lcRisk']['requests'] = 0;
$lcOut = dynamicQrChangeForOwner($lcOla, (string) lcCode($lcZ9)['redirectUUID'], ['destination_url' => 'https://example.com/z4-changed'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote(lcCode($lcZ9)) === 'https://example.com/z4-changed' && (int) lcQueue($lcZ9)[0]['wentLive'] === 1 && $GLOBALS['lcRisk']['requests'] === 0 && lcUsage()['newChecks'] === 1, 'a CHANGE past her own allowance goes live first (no check spent, the shared checks untouched) and waits for its check');
$lcRaced = lcChildren('--create', 6, $lcDbName, $lcKey, [(string) $lcOla]);
$lcHttp = array_column($lcRaced, 'http');
sort($lcHttp);
$lcLive = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `requestedByUserID` = ? AND `status` = 'waiting' AND `wentLive` = 1", 'i', [$lcOla])[0]['c'];
$lcUnchecked = (int) lcRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` = 'active' AND (`safetyVerdict` IS NULL OR `safetyVerdict` <> 'safe')", 'i', [$lcOla])[0]['c'];
lcCheck($lcLive === 3 && $lcUnchecked === 3 && $lcHttp === [200, 200, 202, 202, 202, 202], '6 new codes at the SAME moment (separate processes), limit 3 with 1 already live and waiting: exactly 2 more go live, 4 wait - never more than 3 unchecked and live (' . json_encode($lcRaced) . ')');
lcSetUsage(0, 0);
lcExec('DELETE FROM `tblLinkCheckMemberUsage` WHERE `userID` = ?', 'i', [$lcOla]);
linkCheckProcessQueue(lcOptions());
lcCheck((int) lcRows("SELECT COUNT(*) AS `c` FROM `tblLinkCheckQueue` WHERE `requestedByUserID` = ? AND `status` = 'waiting' AND `wentLive` = 1", 'i', [$lcOla])[0]['c'] === 0, '...and every one that went live is checked by the queue job as soon as checks are available');
lcSetting('link_check_allowance_trusted_per_day', '100');
lcSetting('link_trust_waiting_max', '20');

// ==============================================================================
// Z5. Decision 0067 (#203, round sixteen M1): past their own daily checks a
//     trusted member may put at most N more links live first a day (20 by
//     default, here 2); after that theirs wait like anyone's. Every link
//     that goes live first is counted (own checks first), so one member's
//     draw on the shared daily checks is bounded; counts are exact for
//     requests at the same moment, given back when nothing went live, kept
//     on their own day, and untouched by the queue job's retries
// ==============================================================================
echo PHP_EOL . 'Z5. At most N extra go-live-first links a day for a trusted member (decision 0067)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcCheck(function_exists('linkCheckUpgrade0021Ready') && linkCheckUpgrade0021Ready(true) === true, 'upgrade 0021: each member\'s daily count has its extra go-live-first column');
$lcPia = lcUser('pippa');
adminLinkTrustChange($lcAdminRow, $lcPia, 'grant', 'Test: decision 0067');
$lcUlf = lcUser('ulf');
lcSetting('link_check_allowance_trusted_per_day', '1');
lcSetting('link_trust_extra_live_per_day', '2');
$lcPiaUsage = static function () use ($lcPia): array {
    $lcRow = lcRows('SELECT `checks`, `extraLiveFirst` FROM `tblLinkCheckMemberUsage` WHERE `userID` = ? AND `usageDate` = UTC_DATE()', 'i', [$lcPia]);
    if ($lcRow === []) {
        return ['checks' => 0, 'extra' => 0];
    }
    return ['checks' => (int) $lcRow[0]['checks'], 'extra' => (int) $lcRow[0]['extraLiveFirst']];
};

// 📏 The round-sixteen measurement: an allowance of 1, ten new codes.
lcSetUsage(0, 0);
$lcPiaOut = [];
for ($lcI = 0; $lcI < 10; $lcI++) {
    $lcPiaOut[] = createDynamicRedirectForOwner($lcPia, 'https://example.com/z5-' . $lcI, lcOptions());
}
$lcPiaHttp = array_map(static function (array $lcOut): int {
    return (int) $lcOut['httpCode'];
}, $lcPiaOut);
lcCheck($lcPiaHttp === [200, 200, 200, 202, 202, 202, 202, 202, 202, 202] && $lcPiaUsage() === ['checks' => 1, 'extra' => 2], 'a trusted member with 1 check a day makes 10 codes: 1 is checked at once, 2 go live first as her extra links (2 a day here), the other 7 WAIT like anyone\'s (' . implode(',', $lcPiaHttp) . ')');
lcCheck(str_contains((string) $lcPiaOut[1]['message'], '(1 left today)') && str_contains((string) $lcPiaOut[2]['message'], '(0 left today)') && str_contains((string) $lcPiaOut[3]['message'], 'today\'s extra destinations that a trusted account may put live before their check'), '...and she is told plainly: how many extra links are left today, and why the rest wait');
$GLOBALS['lcRisk']['down'] = true;
linkCheckProcessQueue(lcOptions());
$GLOBALS['lcRisk']['down'] = false;
lcCheck($lcPiaUsage() === ['checks' => 1, 'extra' => 2], 'the queue job trying her links while the service is down counts nothing (retries never count)');
linkCheckProcessQueue(lcOptions());
$lcPiaWaiting = lcRows("SELECT `wentLive`, `lastReason` FROM `tblLinkCheckQueue` WHERE `requestedByUserID` = ? AND `status` = 'waiting'", 'i', [$lcPia]);
lcCheck(lcUsage()['newChecks'] === 3 && count($lcPiaWaiting) === 7 && array_sum(array_column($lcPiaWaiting, 'wentLive')) === 0, 'the queue job checks her 2 live links from the shared checks; her 7 waiting ones wait for her next day\'s checks: her whole day drew 3 shared checks (1 own + 2 extra), not 10 (' . lcUsage()['newChecks'] . ' used)');
$lcOut = createDynamicRedirectForOwner($lcUlf, 'https://example.com/z5-ulf', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200, '...so an ordinary member\'s code is still checked at once the same day (round sixteen measured it waiting)');

// ✏️ Changes count too; a change that did not go live gives its place back.
lcExec('DELETE FROM `tblLinkCheckMemberUsage` WHERE `userID` = ?', 'i', [$lcPia]);
lcExec('INSERT INTO `tblLinkCheckMemberUsage` (`userID`, `usageDate`, `checks`) VALUES (?, UTC_DATE(), 1)', 'i', [$lcPia]);
$lcZ5Code = lcCode((int) $lcPiaOut[0]['row']['redirectID']);
$lcZ5Remote = $GLOBALS['lcGo2']['links'][strtolower((string) $lcZ5Code['shortCode'])];
unset($GLOBALS['lcGo2']['links'][strtolower((string) $lcZ5Code['shortCode'])]);
lcSetUsage(0, 0);
$lcOut = dynamicQrChangeForOwner($lcPia, (string) $lcZ5Code['redirectUUID'], ['destination_url' => 'https://example.com/z5-change-refused'], lcOptions());
lcCheck(!$lcOut['ok'] && $lcPiaUsage() === ['checks' => 1, 'extra' => 0], 'a change past her own checks that the link service refuses gives its extra place back (' . (string) $lcOut['errorCode'] . ')');
$GLOBALS['lcGo2']['links'][strtolower((string) $lcZ5Code['shortCode'])] = $lcZ5Remote;
$lcOut = dynamicQrChangeForOwner($lcPia, (string) $lcZ5Code['redirectUUID'], ['destination_url' => 'https://example.com/z5-change-live'], lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 200 && lcRemote(lcCode((int) $lcZ5Code['redirectID'])) === 'https://example.com/z5-change-live' && $lcPiaUsage() === ['checks' => 1, 'extra' => 1], 'a change that goes live first uses one extra place');
$lcRefuseCreate = lcOptions(['go2mylink' => ['transport' => static function (array $lcRequest, int $lcTimeout): array {
    return ['ok' => true, 'status' => 400, 'body' => (string) json_encode(['status' => 'error', 'error' => ['code' => 400, 'message' => 'Refused for the test.', 'field' => 'destination_url']]), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
}]]);
$lcOut = createDynamicRedirectForOwner($lcPia, 'https://example.com/z5-create-refused', $lcRefuseCreate);
lcCheck(!$lcOut['ok'] && $lcPiaUsage() === ['checks' => 1, 'extra' => 1], 'a new code the link service refuses (never made) gives its extra place back');

// 🧯 #203 round-eighteen check, Low 2 (c): the same refused code, but the
//    database refuses to close its waiting check (a forced failure). The
//    check is still made from the shared checks, so the place stays counted
//    (it used to be given back while the check still waited).
getDB()->query("CREATE TRIGGER `lcForcedFailure` BEFORE UPDATE ON `tblLinkCheckQueue` FOR EACH ROW BEGIN IF NEW.`lastReason` = 'not_made' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure for the integration test'; END IF; END");
$lcOut = createDynamicRedirectForOwner($lcPia, 'https://example.com/z5-check-not-closed', $lcRefuseCreate);
getDB()->query('DROP TRIGGER IF EXISTS `lcForcedFailure`');
$lcStillWaiting = lcRows("SELECT `queueID` FROM `tblLinkCheckQueue` WHERE `destinationURL` = ? AND `status` = 'waiting' AND `wentLive` = 1", 's', ['https://example.com/z5-check-not-closed']);
lcCheck(!$lcOut['ok'] && count($lcStillWaiting) === 1 && $lcPiaUsage() === ['checks' => 1, 'extra' => 2], 'Low 2 (c): a refused new code whose waiting check could not be closed keeps its extra place counted - the check still waits and will be made (' . json_encode($lcPiaUsage()) . ')');
foreach ($lcStillWaiting as $lcLeft) {
    lcExec("UPDATE `tblLinkCheckQueue` SET `status` = 'cancelled', `lastReason` = 'test' WHERE `queueID` = ?", 'i', [(int) $lcLeft['queueID']]);
}
lcExec('UPDATE `tblLinkCheckMemberUsage` SET `extraLiveFirst` = 1 WHERE `userID` = ? AND `usageDate` = UTC_DATE()', 'i', [$lcPia]);

// 🧯 Low 2 (b): the new code cannot be saved (its place in the queue is
//    refused: a forced failure), and the same faulty database would refuse
//    a separate "give back" too. The count was made in the same transaction
//    as the code, so it is undone with it (it used to stay counted: lost).
getDB()->query("CREATE TRIGGER `lcForcedFailure` BEFORE INSERT ON `tblLinkCheckQueue` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure for the integration test'");
getDB()->query("CREATE TRIGGER `lcForcedGiveBack` BEFORE UPDATE ON `tblLinkCheckMemberUsage` FOR EACH ROW BEGIN IF NEW.`extraLiveFirst` < OLD.`extraLiveFirst` OR NEW.`checks` < OLD.`checks` THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure for the integration test'; END IF; END");
$lcOut = createDynamicRedirectForOwner($lcPia, 'https://example.com/z5-not-saved', lcOptions());
getDB()->query('DROP TRIGGER IF EXISTS `lcForcedFailure`');
getDB()->query('DROP TRIGGER IF EXISTS `lcForcedGiveBack`');
$lcNotSaved = (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `destinationURL` = ?', 's', ['https://example.com/z5-not-saved'])[0]['c'];
lcCheck(!$lcOut['ok'] && (string) $lcOut['errorCode'] === 'CREATE_FAILED' && $lcNotSaved === 0 && $lcPiaUsage() === ['checks' => 1, 'extra' => 1], 'Low 2 (b): a new code that could not be saved is not counted, even when the database could not have given a place back (' . (string) $lcOut['errorCode'] . ', ' . json_encode($lcPiaUsage()) . ')');

// 📅 Day rollover: a place is given back on the day it was counted.
if (function_exists('linkTrustTakeLiveFirstPlace')) {
    $lcPlace = linkTrustTakeLiveFirstPlace($lcPia);
    lcCheck($lcPlace['ok'] === true && $lcPlace['kind'] === 'extra' && $lcPiaUsage()['extra'] === 2, 'setup: her second extra place of the day is counted');
    lcExec('UPDATE `tblLinkCheckMemberUsage` SET `usageDate` = DATE_SUB(`usageDate`, INTERVAL 1 DAY) WHERE `userID` = ?', 'i', [$lcPia]);
    $lcPlace['day'] = (string) lcRows('SELECT DATE_SUB(UTC_DATE(), INTERVAL 1 DAY) AS `d`')[0]['d'];
    lcExec('INSERT INTO `tblLinkCheckMemberUsage` (`userID`, `usageDate`, `checks`, `extraLiveFirst`) VALUES (?, UTC_DATE(), 1, 2)', 'i', [$lcPia]);
    linkTrustGiveBackLiveFirstPlace($lcPia, $lcPlace);
    $lcYesterday = lcRows('SELECT `extraLiveFirst` FROM `tblLinkCheckMemberUsage` WHERE `userID` = ? AND `usageDate` = DATE_SUB(UTC_DATE(), INTERVAL 1 DAY)', 'i', [$lcPia]);
    lcCheck((int) $lcYesterday[0]['extraLiveFirst'] === 1 && $lcPiaUsage() === ['checks' => 1, 'extra' => 2], 'a place counted before midnight and given back after it comes off THAT day\'s count, never the new day\'s');
} else {
    lcCheck(false, 'decision 0067: linkTrustTakeLiveFirstPlace() counts each go-live-first link (missing)');
}
lcExec('DELETE FROM `tblLinkCheckMemberUsage` WHERE `userID` = ?', 'i', [$lcPia]);
lcExec('INSERT INTO `tblLinkCheckMemberUsage` (`userID`, `usageDate`, `checks`, `extraLiveFirst`) VALUES (?, DATE_SUB(UTC_DATE(), INTERVAL 1 DAY), 1, 2), (?, UTC_DATE(), 1, 0)', 'ii', [$lcPia, $lcPia]);

// 🏃 Requests at the same moment: exactly the extra places left.
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcSetUsage(0, 0);
$lcRaced = lcChildren('--create', 6, $lcDbName, $lcKey, [(string) $lcPia]);
$lcHttp = array_column($lcRaced, 'http');
sort($lcHttp);
lcCheck($lcHttp === [200, 200, 202, 202, 202, 202] && $lcPiaUsage() === ['checks' => 1, 'extra' => 2], '6 new codes at the SAME moment (separate processes), her own checks used, 2 extra places a day: exactly 2 go live first, 4 wait (' . json_encode($lcRaced) . ')');

// 👤 Within her own checks (the shared checks used up): each link that goes live first uses one of HER checks.
$lcQin = lcUser('qin');
adminLinkTrustChange($lcAdminRow, $lcQin, 'grant', 'Test: decision 0067, shared checks used up');
lcSetting('link_check_allowance_trusted_per_day', '3');
lcSetting('link_trust_extra_live_per_day', '1');
lcSetUsage(8, 0);
$lcQinHttp = [];
for ($lcI = 0; $lcI < 6; $lcI++) {
    $lcQinHttp[] = (int) createDynamicRedirectForOwner($lcQin, 'https://example.com/z5-qin-' . $lcI, lcOptions())['httpCode'];
}
$lcQinUsage = lcRows('SELECT `checks`, `extraLiveFirst` FROM `tblLinkCheckMemberUsage` WHERE `userID` = ? AND `usageDate` = UTC_DATE()', 'i', [$lcQin]);
lcCheck($lcQinHttp === [200, 200, 200, 200, 202, 202] && (int) $lcQinUsage[0]['checks'] === 3 && (int) $lcQinUsage[0]['extraLiveFirst'] === 1, 'the shared checks used up, 3 own checks and 1 extra: 4 of her 6 links go live first (each counted), 2 wait - before, all 6 went live and none was counted (' . implode(',', $lcQinHttp) . ')');

// 0️⃣ A Global Admin may allow no extra links at all.
lcSetting('link_trust_extra_live_per_day', '0');
lcExec('DELETE FROM `tblLinkCheckMemberUsage` WHERE `userID` = ?', 'i', [$lcQin]);
lcExec('INSERT INTO `tblLinkCheckMemberUsage` (`userID`, `usageDate`, `checks`) VALUES (?, UTC_DATE(), 3)', 'i', [$lcQin]);
lcSetUsage(0, 0);
$lcOut = createDynamicRedirectForOwner($lcQin, 'https://example.com/z5-qin-none', lcOptions());
lcCheck($lcOut['ok'] && (int) $lcOut['httpCode'] === 202, 'set to 0: past her own checks, her new code waits');
lcSetting('link_check_allowance_trusted_per_day', '100');
lcSetting('link_trust_extra_live_per_day', '20');

// ==============================================================================
// Z6. Round sixteen, L1, I1, I2 (#203): the looser "same harmful page" form -
//     a doubled slash and the long spelling of an IPv6 address are the same
//     harmful page for the record of harmful answers, "was it replaced?" and
//     the failed-link count; the undo limit keeps its strict form; Go2My.Link
//     still gets the member's spelling; older answers are never missed
// ==============================================================================
echo PHP_EOL . 'Z6. The same harmful page under looser spellings (#203 L1, I1, I2)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$GLOBALS['lcRisk']['listed'] = [];
lcCheck(function_exists('urlReputationHitsPageReady') && urlReputationHitsPageReady(true) === true, 'upgrade 0022: the record of harmful answers has its "same harmful page" fingerprint column');
$lcZeb = lcUser('zeb');
lcSetUsage(0, 0);

// 🗄️ The record of harmful answers.
urlReputationRecordHit('https://z6-cache.example/login', ['provider' => 'webrisk', 'threatTypes' => ['SOCIAL_ENGINEERING'], 'expiresAt' => time() + 600], 'create', null, null);
urlReputationRecordHit('https://[2606:4700::1111]/z6', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'create', null, null);
$GLOBALS['lcRisk']['requests'] = 0;
$lcZ6Slash = createDynamicRedirectForOwner($lcZeb, 'https://z6-cache.example//login', lcOptions());
$lcZ6Ipv6  = createDynamicRedirectForOwner($lcZeb, 'https://[2606:4700:0:0:0:0:0:1111]/z6', lcOptions());
lcCheck(!$lcZ6Slash['ok'] && $lcZ6Slash['errorCode'] === 'DESTINATION_UNSAFE' && !$lcZ6Ipv6['ok'] && $lcZ6Ipv6['errorCode'] === 'DESTINATION_UNSAFE' && $GLOBALS['lcRisk']['requests'] === 0, 'a page on record as harmful is refused from the record when spelt "//login" or with the long spelling of its IPv6 address (422, no check spent)');

// 🚩 "Was the harmful address replaced?" - not by another spelling of it.
$lcZelda = lcUser('zelda');
adminLinkTrustChange($lcAdminRow, $lcZelda, 'grant', 'Test: #203 L1');
lcSetUsage(10, 0);
$lcZ6 = (int) createDynamicRedirectForOwner($lcZelda, 'https://z6-bad.example/login', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcZelda, (string) lcCode($lcZ6)['redirectUUID'], ['destination_url' => 'https://z6-bad.example//login'], lcOptions());
lcCheck(lcRemote(lcCode($lcZ6)) === 'https://z6-bad.example//login' && count(lcQueue($lcZ6)) === 2, 'setup: a trusted member\'s code went live at z6-bad/login, then "changed" to z6-bad//login (both live first; Go2My.Link has her own spelling)');
$GLOBALS['lcRisk']['listed'] = ['https://z6-bad.example/login'];
$lcFlagsBefore = (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkReviewFlags`')[0]['c'];
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcZ6)['suspendedAt'] !== null && (int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkReviewFlags`')[0]['c'] === $lcFlagsBefore, 'the first is found harmful: the code is SUSPENDED - "//login" is the same harmful page, not a replacement');
$GLOBALS['lcRisk']['listed'] = [];

// ↩️ The undo limit keeps its strict form.
lcSetUsage(0, 0);
$lcZ6u = (int) createDynamicRedirectForOwner($lcZeb, 'https://example.com/z6u-a', lcOptions())['row']['redirectID'];
$lcZ6uUuid = (string) lcCode($lcZ6u)['redirectUUID'];
dynamicQrChangeForOwner($lcZeb, $lcZ6uUuid, ['destination_url' => 'https://example.com/z6u-b'], lcOptions());
$lcOut = dynamicQrChangeForOwner($lcZeb, $lcZ6uUuid, ['destination_url' => 'https://example.com//z6u-a'], lcOptions());
$lcZ6uHistory = lcRows('SELECT `isUndo` FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ? ORDER BY `historyID`', 'i', [$lcZ6u]);
lcCheck($lcOut['ok'] && (int) $lcZ6uHistory[count($lcZ6uHistory) - 1]['isUndo'] === 0 && lcRemote(lcCode($lcZ6u)) === 'https://example.com//z6u-a', 'the undo limit keeps the stricter form: changing to "//z6u-a" is not counted as going back to "/z6u-a", and Go2My.Link gets "//z6u-a" as typed');

// 📚 I1: an older answer behind 600 others is still found.
$lcOldUrl = 'https://z6-old.example/p';
lcExec('INSERT INTO `tblLinkSafetyHits` (`urlHash`, `destinationURL`, `provider`, `threatTypes`, `occasion`, `expiresAt`, `createdAt`) VALUES (?, ?, \'webrisk\', \'MALWARE\', \'create\', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP())', 'ss', [hash('sha256', $lcOldUrl), $lcOldUrl]);
for ($lcI = 0; $lcI < 600; $lcI++) {
    $lcDecoy = 'https://z6-decoy-' . $lcI . '.example/p';
    lcExec('INSERT INTO `tblLinkSafetyHits` (`urlHash`, `destinationURL`, `provider`, `threatTypes`, `occasion`, `expiresAt`, `createdAt`) VALUES (?, ?, \'webrisk\', \'MALWARE\', \'create\', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR), UTC_TIMESTAMP())', 'ss', [hash('sha256', $lcDecoy), $lcDecoy]);
}
lcCheck(urlReputationCachedHit('https://z6-old.example/p/') !== null, 'I1: an answer recorded before the newer fingerprints, behind 600 others that run out later, is still found under another spelling (the scan stopped at 500)');
lcCheck((int) lcRows('SELECT COUNT(*) AS `c` FROM `tblLinkSafetyHits` WHERE `pageHash` IS NULL')[0]['c'] === 0, '...and every older unexpired answer now has its page fingerprint, so the next look-up is one indexed query');

// 🧮 I2: one address recorded before and after an upgrade counts once.
lcExec('INSERT INTO `tblLinkSafetyHits` (`urlHash`, `destinationURL`, `provider`, `threatTypes`, `occasion`, `userID`, `expiresAt`, `createdAt`) VALUES (?, ?, \'webrisk\', \'MALWARE\', \'create\', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY))', 'ssi', [hash('sha256', 'https://z6-fail.example/a'), 'https://z6-fail.example/a', $lcZeb]);
urlReputationRecordHit('https://z6-fail.example/a/', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'change', null, $lcZeb);
urlReputationRecordHit('https://z6-fail.example//a', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'change', null, $lcZeb);
lcCheck(linkTrustFailureCount($lcZeb, 30, null) === 1, 'I2: one harmful address recorded before an upgrade (exact fingerprint only, already run out) and twice after it, spelt "/a/" and "//a", is ONE failed link');

// ==============================================================================
// Z7. Round sixteen, I3 (#203): the "already checked" short-cut for a
//     replacement address rests only on a safe answer about THAT address,
//     noted after its last change - never on an earlier address's answer
// ==============================================================================
echo PHP_EOL . 'Z7. A code\'s "checked safe" is always about its current address (#203 I3)' . PHP_EOL;
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\'');
lcExec('DELETE FROM `tblLinkSafetyHits`');
$GLOBALS['lcRisk']['listed'] = [];
$lcIvy = lcUser('ivy');
adminLinkTrustChange($lcAdminRow, $lcIvy, 'grant', 'Test: #203 I3');

// 🕰️ A "safe" noted BEFORE the address changed is not the newer address's.
lcSetUsage(10, 0);
$lcZ7a = (int) createDynamicRedirectForOwner($lcIvy, 'https://z7-bad.example/a', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcIvy, (string) lcCode($lcZ7a)['redirectUUID'], ['destination_url' => 'https://z7-later.example/a'], lcOptions());
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `redirectID` = ? AND `destinationURL` = ?', 'is', [$lcZ7a, 'https://z7-later.example/a']);
lcExec("UPDATE `tblQRRedirects` SET `safetyVerdict` = 'safe', `safetyCheckedAt` = DATE_SUB(`destinationUpdatedAt`, INTERVAL 1 MINUTE) WHERE `redirectID` = ?", 'i', [$lcZ7a]);
urlReputationRecordHit('https://z7-bad.example/a', ['provider' => 'webrisk', 'threatTypes' => ['MALWARE'], 'expiresAt' => time() + 600], 'queued', null, null);
$GLOBALS['lcRisk']['listed'] = ['https://z7-later.example/a'];
$GLOBALS['lcRisk']['requests'] = 0;
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
lcCheck(lcCode($lcZ7a)['suspendedAt'] !== null && $GLOBALS['lcRisk']['requests'] === 1, 'the earlier address is found harmful; the code\'s "safe" was noted BEFORE its newer address was set, so the newer one is checked now (harmful too: suspended) instead of being taken as checked');
$GLOBALS['lcRisk']['listed'] = [];

// 🎯 A check of an earlier address never becomes the code's verdict.
lcSetUsage(10, 0);
$lcZ7b = (int) createDynamicRedirectForOwner($lcIvy, 'https://example.com/z7-v', lcOptions())['row']['redirectID'];
lcSetUsage(10, 0);
dynamicQrChangeForOwner($lcIvy, (string) lcCode($lcZ7b)['redirectUUID'], ['destination_url' => 'https://example.com/z7-w'], lcOptions());
lcExec('DELETE FROM `tblLinkCheckQueue` WHERE `status` = \'waiting\' AND `redirectID` <> ?', 'i', [$lcZ7b]);
lcSetUsage(0, 0);
linkCheckProcessQueue(lcOptions(['batch' => 1]));
$lcZ7bQueue = lcQueue($lcZ7b);
lcCheck($lcZ7bQueue[0]['status'] === 'safe' && $lcZ7bQueue[1]['status'] === 'waiting' && lcCode($lcZ7b)['safetyVerdict'] === 'unchecked', 'the queue job finds the EARLIER address safe after the member changed the code: the code\'s verdict stays "unchecked" (its address now was not checked)');

// ==============================================================================
// #225: waiting emails hold no address; the email made from them does
// ==============================================================================
echo PHP_EOL . 'Emails: an address is read when the email is made' . PHP_EOL;
$lcReadable = [];
$lcShown    = 0;
foreach (lcRows("SELECT `subject`, `paramsJSON` FROM `tblEmailQueue` WHERE `templateKey` = 'dynamic_qr_notice' AND `paramsJSON` IS NOT NULL") as $lcMail) {
    if (str_contains((string) $lcMail['paramsJSON'], 'https[:]')) {
        $lcReadable[] = (string) $lcMail['subject'];
    }
    if (str_contains(renderEmailTemplate('dynamic_qr_notice', json_decode((string) $lcMail['paramsJSON'], true))[1], 'https[:]//')) {
        $lcShown++;
    }
}
lcCheck($lcReadable === [], '#225: no waiting email holds a web address: ' . implode(' | ', array_unique($lcReadable)));
lcCheck($lcShown > 5, '#225: ...and ' . $lcShown . ' of them show one once they are made');
$lcExact = (int) createDynamicRedirectForOwner($lcIvy, 'https://example.com/z7-mail-one', lcOptions())['row']['redirectID'];
lcExec("INSERT INTO `tblLinkCheckQueue` (`redirectID`, `destinationURL`, `occasion`, `queuedAt`) VALUES (?, 'https://example.com/z7-mail-two', 'change', UTC_TIMESTAMP())", 'i', [$lcExact]);
$lcExactId = (int) getDB()->insert_id;
lcCheck(emailLinkLineText(dynamicQrAddressLine('To ', ['check', $lcExactId], ', not ', ['code', $lcExact], '; ', ['code_before', $lcExact], '; ', ['nowhere', 1])) === 'To https[:]//example[.]com/z7-mail-two, not https[:]//example[.]com/z7-mail-one; not kept any more; not kept any more', '#225: each address comes from the record it was about, and one that is gone is said to be gone');

// ==============================================================================
// 🔐 No secret anywhere, then clean up
// ==============================================================================
$lcLogText = (string) file_get_contents($lcErrorLog);
lcCheck(!str_contains($lcLogText, str_repeat('k', 43)) && !str_contains($lcLogText, str_repeat('r', 26)), 'no Go2My.Link or Web Risk key in any log line');
@unlink($lcErrorLog);

$lcCleanup = new \mysqli(lcEnv('HOST'), lcEnv('USER'), lcEnv('PASS'), '', (int) $lcPort);
$lcCleanup->query('DROP DATABASE IF EXISTS `' . $lcDbName . '`');
$lcCleanup->close();

echo PHP_EOL . $GLOBALS['lcChecks'] . ' checks. ';
if ($GLOBALS['lcFailures'] === 0) {
    echo 'ALL CHECKS PASSED' . PHP_EOL;
    exit(0);
}
echo $GLOBALS['lcFailures'] . ' CHECK(S) FAILED' . PHP_EOL;
exit(1);
