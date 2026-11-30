<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: the #209 fixes to dynamic QR codes
 * ==============================================================================
 *
 * Path: tests/integration/dynamic_qr_review_fixes_real_mysql.php
 *
 * Proves, against a real MySQL or MariaDB server, the fixes from the
 * whole-feature review of dynamic QR (#209, .claude/plans/launch-wp4j-whole-feature-review.md):
 *
 *   A  set-up: install.sql, seed_data.sql and every upgrade (0023 included)
 *   B  held codes (the High): a code held for an admin is listed, counted
 *      against its member and named in the daily email; "Check again now"
 *      only looks (a GET) and notes what it found; "Confirm it exists" is
 *      refused while the look-up cannot prove the link is CueRCode's (so the
 *      admin's word alone never takes over a link) and works once it can
 *      (Go2My.Link giving short_url and qr_code_external_uuid, its #276);
 *      "Mark as not made" frees the member's place, sends NOTHING to a link
 *      not proved CueRCode's, points a proved one at the neutral page first
 *      (and refuses when that cannot be confirmed); the member is emailed;
 *      settled codes leave the daily email; only a Global Admin may act
 *   C  the real /admin/held-codes/ page in a child process: it lists the
 *      code, offers "Confirm" only after a proving look-up, and refuses
 *      without a fresh password or with a wrong form token
 *
 * Nothing is sent to the real Go2My.Link or anywhere else: a scripted
 * stand-in answers in-process.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_". Connection details
 *    come only from CUERCODE_IT_DB_* environment variables.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_reviewfixes CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/dynamic_qr_review_fixes_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$fxSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $fxKey
 * @return string
 */
function fxEnv(string $fxKey): string
{
    $fxValue = getenv('CUERCODE_IT_DB_' . $fxKey);
    if ($fxValue === false) {
        return '';
    }
    return $fxValue;
}

/**
 * 🔌 Define the database constants the site's start-up reads.
 *
 * @param string $fxDbName
 * @return void
 */
function fxDefineDatabase(string $fxDbName): void
{
    $fxPort = fxEnv('PORT');
    if ($fxPort === '') {
        $fxPort = '3306';
    }
    define('DB_HOST', fxEnv('HOST'));
    define('DB_PORT', (int) $fxPort);
    define('DB_USER', fxEnv('USER'));
    define('DB_PASS', fxEnv('PASS'));
    define('DB_NAME', $fxDbName);
    $fxKey = getenv('CUERCODE_IT_ENCRYPTION_KEY');
    if ($fxKey === false || $fxKey === '') {
        $fxKey = bin2hex(random_bytes(16));
    }
    define('ENCRYPTION_KEY', $fxKey);
}

// ==============================================================================
// 🎭 A scripted Go2My.Link, in-process (answers in Go2My.Link's own shapes)
// ==============================================================================
$GLOBALS['fxFake'] = ['links' => [], 'uuids' => [], 'modes' => [], 'requests' => [], 'next' => []];

/**
 * 🎭 Set the stand-in's behaviour (and optionally forget its links).
 *
 * @param array<int, string> $fxModes
 * @param bool               $fxForget
 * @return void
 */
function fxFakeModes(array $fxModes, bool $fxForget = false): void
{
    $GLOBALS['fxFake']['modes']    = $fxModes;
    $GLOBALS['fxFake']['requests'] = [];
    if ($fxForget) {
        $GLOBALS['fxFake']['links'] = [];
        $GLOBALS['fxFake']['uuids'] = [];
    }
}

/**
 * 🧾 The requests the stand-in received, as "METHOD route".
 *
 * @return array<int, string>
 */
function fxFakeSeen(): array
{
    return $GLOBALS['fxFake']['requests'];
}

/**
 * 🎭 The transport fn_go2mylink.php calls instead of the network.
 *
 * @param array $fxRequest From go2mylinkBuildRequest()
 * @param int   $fxTimeout
 * @return array A transport reply
 */
function fxFakeTransport(array $fxRequest, int $fxTimeout): array
{
    $fxFake   = &$GLOBALS['fxFake'];
    $fxModes  = $fxFake['modes'];
    $fxRoute  = substr((string) $fxRequest['url'], strlen('https://go2my.test/api/v1/'));
    $fxMethod = (string) $fxRequest['method'];
    $fxFake['requests'][] = $fxMethod . ' ' . $fxRoute;

    // 📼 A scripted answer for the next request, when the test queued one.
    if ($fxFake['next'] !== []) {
        return array_shift($fxFake['next']);
    }

    $fxJson = static function (int $fxStatus, array $fxBody): array {
        return ['ok' => true, 'status' => $fxStatus, 'body' => (string) json_encode($fxBody), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
    };
    $fxOk = static function (array $fxData) use ($fxJson): array {
        return $fxJson(200, ['status' => 'success', 'data' => $fxData]);
    };
    $fxErr = static function (int $fxStatus, string $fxMessage, ?string $fxField = null) use ($fxJson): array {
        return $fxJson($fxStatus, ['status' => 'error', 'error' => ['code' => $fxStatus, 'message' => $fxMessage, 'field' => $fxField]]);
    };
    $fxLost = ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 28, 'tooLarge' => false, 'sent' => true];
    $fxDown = ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 7, 'tooLarge' => false, 'sent' => false];
    $fxRow = static function (array $fxLink) use ($fxModes): array {
        $fxOut = ['short_code' => $fxLink['code'], 'destination_url' => $fxLink['destination'], 'title' => null, 'is_active' => $fxLink['active'], 'click_count' => $fxLink['clicks'],
                  'click_count_since' => $fxLink['since'], 'created_at' => '2026-11-28 10:00:00', 'updated_at' => '2026-11-28 10:00:00', 'start_date' => null, 'end_date' => null];
        // 🆔 Go2My.Link issue #276 done: the look-up gives the short address and the QR id.
        if (in_array('lookupGivesUrl', $fxModes, true)) {
            $fxOut['short_url'] = 'https://QRmy.Link/' . $fxLink['code'];
        }
        if (in_array('lookupGivesQrId', $fxModes, true)) {
            $fxOut['qr_code_external_uuid'] = $fxLink['uuid'];
        }
        return $fxOut;
    };

    if (in_array('down', $fxModes, true)) {
        return $fxDown;
    }

    $fxBody = json_decode((string) $fxRequest['body'], true);
    $fxCode = '';
    if (preg_match('#^urls/([A-Za-z0-9_-]+)$#', $fxRoute, $fxMatch) === 1) {
        $fxCode = $fxMatch[1];
    }

    if ($fxMethod === 'POST' && $fxRoute === 'urls') {
        $fxUuid = strtolower((string) $fxBody['qr_external_uuid']);
        if (isset($fxFake['uuids'][$fxUuid])) {
            return $fxErr(409, 'That QR code is already linked to a short URL.', 'qr_external_uuid');
        }
        $fxNew = (string) $fxBody['custom_code'];
        if (isset($fxFake['links'][strtolower($fxNew)])) {
            return $fxErr(409, 'That alias is already taken. Please choose another.', 'custom_code');
        }
        $fxFake['links'][strtolower($fxNew)] = ['code' => $fxNew, 'destination' => (string) $fxBody['destination_url'], 'uuid' => $fxUuid, 'active' => true, 'clicks' => 5, 'since' => null];
        $fxFake['uuids'][$fxUuid] = $fxNew;
        if (in_array('loseCreate', $fxModes, true)) {
            return $fxLost;
        }
        return $fxJson(201, ['status' => 'success', 'data' => ['short_code' => $fxNew, 'short_url' => 'https://QRmy.Link/' . $fxNew, 'qr_code_external_uuid' => $fxUuid]]);
    }

    if ($fxMethod === 'GET' && $fxCode !== '') {
        if (in_array('lookupDown', $fxModes, true)) {
            return $fxDown;
        }
        if (!isset($fxFake['links'][strtolower($fxCode)])) {
            return $fxErr(404, 'No such short URL in this account.');
        }
        return $fxOk($fxRow($fxFake['links'][strtolower($fxCode)]));
    }

    if ($fxMethod === 'PUT' && $fxCode !== '') {
        if (in_array('updateDown', $fxModes, true)) {
            return $fxDown;
        }
        if (!isset($fxFake['links'][strtolower($fxCode)])) {
            return $fxErr(404, 'No such short URL in this account.');
        }
        $fxFake['links'][strtolower($fxCode)]['destination'] = (string) $fxBody['destination_url'];
        return $fxOk($fxRow($fxFake['links'][strtolower($fxCode)]));
    }

    return $fxErr(404, 'The requested endpoint does not exist.');
}

/**
 * ⚙️ The options every flow is given in this script: the stand-ins.
 *
 * @param array<string, mixed> $fxExtra
 * @return array<string, mixed>
 */
function fxOptions(array $fxExtra = []): array
{
    return array_replace_recursive([
        'go2mylink' => [
            'settings'  => [
                'apiBaseUrl'    => 'https://go2my.test/api/v1',
                'apiKey'        => 'g2ml_ItTestAb_' . str_repeat('k', 43),
                'keyUnreadable' => false,
                'timeout'       => 2,
                'shortLinkBase' => 'https://QRmy.Link',
                'problem'       => '',
            ],
            'transport' => 'fxFakeTransport',
            'logger'    => static function (string $fxLine): void {
                $GLOBALS['fxLogged'][] = $fxLine;
            },
        ],
        // 🛡️ A stand-in Web Risk that always answers "not listed" and counts its calls.
        'linkSafety' => [
            'settings'  => ['providers' => ['webrisk' => ['key' => 'AIzaItTestKey' . str_repeat('s', 26), 'unreadable' => false]], 'timeout' => 2, 'listProblem' => ''],
            'transport' => static function (array $fxRequest, int $fxTimeout): array {
                $GLOBALS['fxRiskCalls']++;
                return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
            },
            'cache'     => static function (string $fxUrl): ?array {
                return null;
            },
        ],
        'server'      => ['CUERCODE_SITE_COPY' => 'live'],
        'commandLine' => true,
    ], $fxExtra);
}
$GLOBALS['fxLogged']    = [];
$GLOBALS['fxRiskCalls'] = 0;

$fxArguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD mode: render one REAL page
// php <this file> --render <db> <base64 json {page, userID, token, method, get, post, reauth, csrf}>
// ==============================================================================
if (isset($fxArguments[0]) && $fxArguments[0] === '--render') {
    if (!isset($fxArguments[1], $fxArguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $fxArguments[1]) !== 1) {
        exit(9);
    }
    $fxRequest = json_decode((string) base64_decode($fxArguments[2], true), true);
    if (!is_array($fxRequest) || preg_match('#^([a-z0-9-]+/)*index\.php$#', (string) $fxRequest['page']) !== 1) {
        exit(9);
    }
    fxDefineDatabase($fxArguments[1]);
    $fxPagePath = '/' . substr((string) $fxRequest['page'], 0, -strlen('index.php'));
    $_SERVER['HTTP_HOST']       = 'cuercode.test';
    $_SERVER['REQUEST_METHOD']  = $fxRequest['method'];
    $_SERVER['REQUEST_URI']     = $fxPagePath;
    $_SERVER['SCRIPT_NAME']     = '/' . $fxRequest['page'];
    $_SERVER['SCRIPT_FILENAME'] = $fxSiteRoot . 'public_html/' . $fxRequest['page'];
    $_SERVER['REMOTE_ADDR']     = '203.0.113.9';
    $_SERVER['HTTP_USER_AGENT'] = 'integration-test';
    require_once $fxSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('session.save_path', sys_get_temp_dir());
    session_id('cuercode' . bin2hex(random_bytes(8)));
    session_start();
    if ((string) $fxRequest['token'] !== '') {
        $_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $fxRequest['token'];
    }
    $_SESSION[CUERCODE_CSRF_SESSION_KEY]   = $fxRequest['csrf'];
    $_SESSION[CUERCODE_CSRF_TIMESTAMP_KEY] = time();
    if ($fxRequest['reauth'] === true) {
        $_SESSION['cuercode_admin_reauth'] = ['userID' => (int) $fxRequest['userID'], 'sessionHash' => hash('sha256', (string) $fxRequest['token']), 'confirmedAt' => time(), 'lastUsedAt' => time()];
    }
    $_GET  = $fxRequest['get'];
    $_POST = $fxRequest['post'];
    register_shutdown_function(static function (): void {
        $fxFlash = [];
        if (isset($_SESSION['cuercode_admin_flash'])) {
            $fxFlash = $_SESSION['cuercode_admin_flash'];
        }
        echo PHP_EOL . '@@STATE@@' . json_encode(['flash' => $fxFlash, 'status' => http_response_code()]) . PHP_EOL;
    });
    chdir(dirname((string) $_SERVER['SCRIPT_FILENAME']));
    require (string) $_SERVER['SCRIPT_FILENAME'];
    exit(0);
}

// ==============================================================================
// 🛡️ Safety, then a fresh database
// ==============================================================================
$fxDbName = fxEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $fxDbName) !== 1) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (fxEnv('HOST') === '' || fxEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$fxPort = fxEnv('PORT');
if ($fxPort === '') {
    $fxPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$fxServer   = null;
$fxDeadline = microtime(true) + 120;
$fxLastErr  = '';
while ($fxServer === null && microtime(true) < $fxDeadline) {
    try {
        $fxServer = new \mysqli(fxEnv('HOST'), fxEnv('USER'), fxEnv('PASS'), '', (int) $fxPort);
    } catch (\Throwable $fxError) {
        $fxLastErr = $fxError->getMessage();
        usleep(500000);
    }
}
if ($fxServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $fxLastErr . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $fxServer->server_info . PHP_EOL;

$fxServer->query('DROP DATABASE IF EXISTS `' . $fxDbName . '`');
$fxServer->query('CREATE DATABASE `' . $fxDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$fxServer->select_db($fxDbName);
foreach (['install.sql', 'seed_data.sql'] as $fxSqlFile) {
    $fxServer->multi_query((string) file_get_contents($fxSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $fxSqlFile));
    do {
        $fxStored = $fxServer->store_result();
        if ($fxStored instanceof \mysqli_result) {
            $fxStored->free();
        }
    } while ($fxServer->more_results() && $fxServer->next_result());
}
$fxServer->close();

$fxErrorLog = tempnam(sys_get_temp_dir(), 'cuercode_it_fx_');
ini_set('log_errors', '1');
ini_set('error_log', $fxErrorLog);

fxDefineDatabase($fxDbName);
require_once $fxSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $fxSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $fxSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_held.php';
require_once $fxSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
restore_error_handler();
ini_set('display_errors', 'stderr');
set_exception_handler(static function (\Throwable $fxError): void {
    fwrite(STDERR, 'Integration check crashed: ' . get_class($fxError) . ': ' . $fxError->getMessage() . ' at ' . $fxError->getFile() . ':' . $fxError->getLine() . PHP_EOL);
    exit(1);
});
$_SERVER['REMOTE_ADDR']     = '203.0.113.61';
$_SERVER['HTTP_USER_AGENT'] = 'integration-check';

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$GLOBALS['fxFailures'] = 0;
$GLOBALS['fxChecks']   = 0;

/**
 * ✅ One check.
 *
 * @param bool   $fxPassed
 * @param string $fxWhat
 * @return void
 */
function fxCheck(bool $fxPassed, string $fxWhat): void
{
    $GLOBALS['fxChecks']++;
    if (!$fxPassed) {
        $GLOBALS['fxFailures']++;
        echo '    FAIL ' . $fxWhat . PHP_EOL;
        return;
    }
    echo '    ok   ' . $fxWhat . PHP_EOL;
}

/**
 * 🗄️ Rows from a query.
 *
 * @param string $fxSql
 * @param string $fxTypes
 * @param array  $fxParams
 * @return array<int, array<string, mixed>>
 */
function fxRows(string $fxSql, string $fxTypes = '', array $fxParams = []): array
{
    $fxStmt = dbQuery($fxSql, $fxTypes, $fxParams);
    $fxOut  = $fxStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $fxStmt->close();
    return $fxOut;
}

/**
 * 🗄️ Run a statement.
 *
 * @param string $fxSql
 * @param string $fxTypes
 * @param array  $fxParams
 * @return void
 */
function fxExec(string $fxSql, string $fxTypes = '', array $fxParams = []): void
{
    $fxStmt = dbQuery($fxSql, $fxTypes, $fxParams);
    $fxStmt->close();
}

/**
 * 👤 A new account; returns its number.
 *
 * @param string $fxName
 * @param int    $fxRole 3 = member, 1 = Global Admin
 * @return int
 */
function fxUser(string $fxName, int $fxRole = 3): int
{
    $fxEmail = 'fx-' . $fxName . '@fx.cuercode.invalid';
    fxExec('INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, ?, ?, ?, ?)', 'ssssis', [$fxEmail, password_hash('Fx-pass-' . $fxName, PASSWORD_DEFAULT), 'active', '2026-11-01 09:00:00', $fxRole, 'FX ' . $fxName]);
    return (int) fxRows('SELECT `userID` FROM `tblUsers` WHERE `email` = ?', 's', [$fxEmail])[0]['userID'];
}

/**
 * 🔢 A setting, straight into the table (and the request cache forgotten).
 *
 * @param string $fxKey
 * @param string $fxValue
 * @return void
 */
function fxSetting(string $fxKey, string $fxValue): void
{
    fxExec(
        "INSERT INTO `tblSettings` (`settingGroup`, `settingKey`, `settingValue`, `settingType`, `isSensitive`, `isEditable`, `description`) VALUES ('redirects', ?, ?, 'string', 0, 1, 'integration test') "
        . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)',
        'ss',
        [$fxKey, $fxValue]
    );
    clearConfigCache();
}

/**
 * 📮 The emails queued for one address after a given email number.
 *
 * @param string $fxTo
 * @param int    $fxAfter
 * @return array<int, array<string, mixed>>
 */
function fxMails(string $fxTo, int $fxAfter): array
{
    return fxRows('SELECT `emailID`, `subject`, `paramsJSON` FROM `tblEmailQueue` WHERE `toAddress` = ? AND `emailID` > ? ORDER BY `emailID`', 'si', [$fxTo, $fxAfter]);
}

/**
 * 📮 The newest email number (0 when none).
 *
 * @return int
 */
function fxLastMail(): int
{
    return (int) fxRows('SELECT COALESCE(MAX(`emailID`), 0) AS `last` FROM `tblEmailQueue`')[0]['last'];
}

/**
 * 🗄️ One code's row.
 *
 * @param int $fxId
 * @return array<string, mixed>
 */
function fxCode(int $fxId): array
{
    return fxRows('SELECT * FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$fxId])[0];
}

/**
 * 🧑‍🔧 A dynamic code held for an admin: made with the create answer lost and
 *    a look-up that cannot prove it (link_not_proven). Returns its number.
 *
 * @param int    $fxOwner
 * @param string $fxDestination
 * @return int
 */
function fxHeldCode(int $fxOwner, string $fxDestination): int
{
    fxFakeModes(['loseCreate']);
    $fxMade = createDynamicRedirectForOwner($fxOwner, $fxDestination, fxOptions());
    $fxRow  = fxRows('SELECT `redirectID` FROM `tblQRRedirects` WHERE `ownerUserID` = ? ORDER BY `redirectID` DESC LIMIT 1', 'i', [$fxOwner]);
    if ($fxMade['ok'] === true || $fxRow === []) {
        return 0;
    }
    return (int) $fxRow[0]['redirectID'];
}

/**
 * 👶 Render one real page in a child process.
 *
 * @param string               $fxDb
 * @param array<string, mixed> $fxRequest page, userID, token, method, get, post, reauth, csrf
 * @return array{exit: int, html: string, err: string, state: array}
 */
function fxRender(string $fxDb, array $fxRequest): array
{
    $fxRequest = array_merge(['token' => '', 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => false, 'csrf' => str_repeat('c', 64), 'userID' => 0], $fxRequest);
    $fxProc = proc_open([PHP_BINARY, __FILE__, '--render', $fxDb, base64_encode((string) json_encode($fxRequest))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $fxPipes, null, getenv());
    fclose($fxPipes[0]);
    $fxOut = (string) stream_get_contents($fxPipes[1]);
    $fxErr = (string) stream_get_contents($fxPipes[2]);
    fclose($fxPipes[1]);
    fclose($fxPipes[2]);
    $fxExit  = proc_close($fxProc);
    $fxState = [];
    $fxHtml  = $fxOut;
    $fxAt = strrpos($fxOut, '@@STATE@@');
    if ($fxAt !== false) {
        $fxHtml  = substr($fxOut, 0, $fxAt);
        $fxState = (array) json_decode(trim(substr($fxOut, $fxAt + 9)), true);
    }
    return ['exit' => $fxExit, 'html' => $fxHtml, 'err' => $fxErr, 'state' => $fxState];
}

/**
 * 🎫 A signed-in session; returns its token.
 *
 * @param int $fxUserID
 * @return string
 */
function fxSession(int $fxUserID): string
{
    $fxToken = bin2hex(random_bytes(32));
    fxExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$fxToken, $fxUserID]);
    return $fxToken;
}

echo 'Connected. Nothing is sent to the real Go2My.Link.' . PHP_EOL;

// ==============================================================================
// A. Set-up
// ==============================================================================
echo PHP_EOL . 'A. Set-up' . PHP_EOL;
$fxUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
fxCheck($fxUpgrade['status'] === 'ok', 'every database upgrade applied (' . (string) $fxUpgrade['status'] . ')');
fxCheck(dynamicQrUpgrade0023Ready(true) === true, 'upgrade 0023 added the held-code look-up columns');
fxSetting('site_url', 'https://cuercode.net');
fxSetting('dynamic_redirect_base_url', 'https://QRmy.Link');
fxSetting('dynamic_qr_enabled', '1');
fxSetting('email_enabled', '1');

$fxAmy     = fxUser('amy');
$fxBen     = fxUser('ben');
$fxAdminID = fxUser('admin', 1);
$fxAdmin   = ['userID' => $fxAdminID, 'email' => 'fx-admin@fx.cuercode.invalid', 'displayName' => 'FX admin', 'sessionHash' => '', 'hasPassword' => true];

// ==============================================================================
// B. Held codes (the High)
// ==============================================================================
echo PHP_EOL . 'B. Held codes: look again, confirm, mark as not made' . PHP_EOL;
fxFakeModes([], true);
$fxHeld1 = fxHeldCode($fxAmy, 'https://example.com/one');
$fxRow   = fxCode($fxHeld1);
fxCheck($fxHeld1 > 0 && $fxRow['syncState'] === 'unconfirmed' && $fxRow['lastSyncError'] === 'link_not_proven', 'B1: a lost create whose look-up cannot prove the link is held ("unconfirmed", link_not_proven)');
fxCheck(dynamicQrCountHeldCodes($fxAmy) === 1, 'B1: it counts against Amy');
$fxList = dynamicQrHeldList();
fxCheck(is_array($fxList) && count($fxList) === 1 && (int) $fxList[0]['redirectID'] === $fxHeld1 && $fxList[0]['ownerEmail'] === 'fx-amy@fx.cuercode.invalid', 'B1: the held list shows it with its owner');
$fxSection = dynamicQrMonitorHeldSection();
fxCheck(is_array($fxSection) && $fxSection['title'] === 'Codes held for an admin (1)' && str_contains(implode("\n", $fxSection['lines']), (string) $fxRow['shortCode']) && str_contains(implode("\n", $fxSection['lines']), '/admin/held-codes/'), 'B1: the daily email lists it and names /admin/held-codes/');

// 🔎 B2. Check again: a look-up only, noted, logged.
fxFakeModes([]);
$fxDone = dynamicQrHeldCheckAgain($fxHeld1, $fxAdmin, fxOptions());
$fxRow  = fxCode($fxHeld1);
fxCheck($fxDone['ok'] === true && $fxDone['result'] === 'link_not_proven' && fxFakeSeen() === ['GET urls/' . $fxRow['shortCode']], 'B2: "Check again now" sends ONE look-up (a GET) and finds it not proved');
fxCheck($fxRow['syncState'] === 'unconfirmed' && $fxRow['heldCheckResult'] === 'link_not_proven' && $fxRow['heldCheckedAt'] !== null, 'B2: the result is noted on the code; its state is unchanged');
$fxAudit = fxRows("SELECT `action`, `actorUserID` FROM `tblAdminAuditLog` WHERE `entityKey` = ? ORDER BY `auditID`", 's', [(string) $fxRow['redirectUUID']]);
fxCheck(count($fxAudit) === 1 && $fxAudit[0]['action'] === 'dynamic_code.held_check' && (int) $fxAudit[0]['actorUserID'] === $fxAdminID, 'B2: it is in the admin change log');

// 🚫 B3. Confirm on the admin's word alone: refused while not proved.
fxFakeModes([]);
$fxDone = dynamicQrHeldConfirm($fxHeld1, $fxAdmin, 'I checked the dashboard', fxOptions());
$fxRow  = fxCode($fxHeld1);
fxCheck($fxDone['ok'] === false && $fxDone['outcome'] === 'not_proved' && $fxRow['syncState'] === 'unconfirmed' && !in_array('PUT urls/' . $fxRow['shortCode'], fxFakeSeen(), true), 'B3: "Confirm" with a look-up that does not prove the link: refused, nothing sent but the look-up, still held');
fxCheck(dynamicQrRowIsPrintable($fxRow) === false, 'B3: it is still never printed');
$fxDone = dynamicQrHeldConfirm($fxHeld1, $fxAdmin, '', fxOptions());
fxCheck($fxDone['ok'] === false && $fxDone['outcome'] === 'refused', 'B3: no reason: refused');
$fxNotAdmin = ['userID' => $fxBen, 'email' => 'fx-ben@fx.cuercode.invalid', 'displayName' => 'FX ben', 'sessionHash' => '', 'hasPassword' => true];
$fxDone = dynamicQrHeldMarkNotMade($fxHeld1, $fxNotAdmin, 'Not an admin', fxOptions());
fxCheck($fxDone['ok'] === false && $fxDone['outcome'] === 'refused' && fxCode($fxHeld1)['syncState'] === 'unconfirmed', 'B3: a member who is not a Global Admin: refused, nothing changed');

// ✅ B4. Go2My.Link's look-up gives short_url and the QR id (its #276): proved, then confirmed.
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$fxDone = dynamicQrHeldCheckAgain($fxHeld1, $fxAdmin, fxOptions());
fxCheck($fxDone['ok'] === true && $fxDone['result'] === 'proved' && fxCode($fxHeld1)['heldCheckResult'] === 'proved', 'B4: with short_url and qr_code_external_uuid in the look-up, "Check again now" says proved');
$fxMailMark = fxLastMail();
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$fxDone = dynamicQrHeldConfirm($fxHeld1, $fxAdmin, 'Look-up proves it', fxOptions());
$fxRow  = fxCode($fxHeld1);
fxCheck($fxDone['ok'] === true && $fxRow['syncState'] === 'active' && $fxRow['lastSyncError'] === null && dynamicQrRowIsPrintable($fxRow), 'B4: confirmed after a fresh look-up: working and printable');
fxCheck(fxFakeSeen()[0] === 'GET urls/' . $fxRow['shortCode'], 'B4: the confirm looked it up again first');
$fxMails = fxMails('fx-amy@fx.cuercode.invalid', $fxMailMark);
fxCheck(count($fxMails) === 1 && str_contains((string) $fxMails[0]['subject'], 'working now'), 'B4: Amy is emailed that her code works now');
fxCheck(dynamicQrMonitorHeldSection() === null, 'B4: the daily email no longer lists it (nothing held)');
$fxAudit = fxRows("SELECT `action` FROM `tblAdminAuditLog` WHERE `entityKey` = ? ORDER BY `auditID`", 's', [(string) $fxRow['redirectUUID']]);
fxCheck(array_column($fxAudit, 'action') === ['dynamic_code.held_check', 'dynamic_code.held_check', 'dynamic_code.held_confirm'], 'B4: every step is in the admin change log');

// 🗑️ B5. Mark as not made, a link NOT proved ours: nothing sent, place freed.
fxFakeModes([], true);
$fxHeld2 = fxHeldCode($fxAmy, 'https://example.com/two');
fxCheck(fxCode($fxHeld2)['syncState'] === 'unconfirmed' && dynamicQrCountHeldCodes($fxAmy) === 2, 'B5: a second held code; Amy holds 2');
$fxMailMark = fxLastMail();
fxFakeModes([]);
$fxDone = dynamicQrHeldMarkNotMade($fxHeld2, $fxAdmin, 'Never printed; freeing the place', fxOptions());
$fxRow  = fxCode($fxHeld2);
fxCheck($fxDone['ok'] === true && $fxRow['syncState'] === 'failed' && $fxRow['lastSyncError'] === 'admin_not_made', 'B5: marked as not made ("failed")');
fxCheck(fxFakeSeen() === ['GET urls/' . $fxRow['shortCode']], 'B5: only a look-up was sent: NOTHING changed on a link not proved CueRCode\'s');
fxCheck(dynamicQrCountHeldCodes($fxAmy) === 1 && dynamicQrRowIsPrintable($fxRow) === false, 'B5: Amy\'s place is freed (she holds 1) and it is never printed');
fxCheck(str_contains($fxDone['message'], 'Go2My.Link was NOT changed') && str_contains($fxDone['message'], (string) $fxRow['redirectUUID']), 'B5: the admin is told to check the link on the Go2My.Link dashboard by its QR id');
$fxMails = fxMails('fx-amy@fx.cuercode.invalid', $fxMailMark);
fxCheck(count($fxMails) === 1 && str_contains((string) $fxMails[0]['subject'], 'could not be finished') && str_contains((string) $fxMails[0]['paramsJSON'], 'no longer counts towards your limit'), 'B5: Amy is told in plain words');
fxCheck(dynamicQrMonitorHeldSection() === null, 'B5: the daily email no longer lists it');
$fxDone = dynamicQrHeldMarkNotMade($fxHeld2, $fxAdmin, 'Again', fxOptions());
fxCheck($fxDone['ok'] === false && $fxDone['outcome'] === 'not_held', 'B5: a code no longer held: refused');

// 🔒 B6. A held code PROVED ours (its QR id) but on an unconfirmed domain.
fxFakeModes([], true);
$fxHeld3 = fxHeldCode($fxBen, 'https://example.com/three');
fxExec("UPDATE `tblQRRedirects` SET `lastSyncError` = 'domain_unconfirmed' WHERE `redirectID` = ?", 'i', [$fxHeld3]);
$fxRow = fxCode($fxHeld3);
fxFakeModes(['down']);
$fxDone = dynamicQrHeldMarkNotMade($fxHeld3, $fxAdmin, 'Free it', fxOptions());
fxCheck($fxDone['ok'] === false && fxCode($fxHeld3)['syncState'] === 'unconfirmed', 'B6: a link proved ours and Go2My.Link not answering: NOT marked (it may still send people on)');
fxFakeModes(['lookupGivesQrId']);
$fxDone = dynamicQrHeldConfirm($fxHeld3, $fxAdmin, 'Try it', fxOptions());
fxCheck($fxDone['ok'] === false && fxCode($fxHeld3)['syncState'] === 'unconfirmed', 'B6: its domain still cannot be confirmed: "Confirm" refused');
fxFakeModes(['lookupGivesQrId']);
$fxDone = dynamicQrHeldMarkNotMade($fxHeld3, $fxAdmin, 'Free it', fxOptions());
$fxRemote = $GLOBALS['fxFake']['links'][strtolower((string) $fxRow['shortCode'])]['destination'];
fxCheck($fxDone['ok'] === true && fxCode($fxHeld3)['syncState'] === 'failed' && in_array('PUT urls/' . $fxRow['shortCode'], fxFakeSeen(), true) && str_contains($fxRemote, '/unavailable/'), 'B6: proved ours: pointed at the neutral page FIRST, then marked as not made');

// ==============================================================================
// C. The real /admin/held-codes/ page
// ==============================================================================
echo PHP_EOL . 'C. The /admin/held-codes/ page' . PHP_EOL;
fxFakeModes([], true);
$fxHeld4 = fxHeldCode($fxBen, 'https://example.com/four');
$fxRow   = fxCode($fxHeld4);
$fxToken = fxSession($fxAdminID);
$fxBase  = ['page' => 'admin/held-codes/index.php', 'userID' => $fxAdminID, 'token' => $fxToken, 'reauth' => true];
$fxPage  = fxRender($fxDbName, $fxBase);
fxCheck($fxPage['exit'] === 0 && $fxPage['err'] === '' && substr_count($fxPage['html'], '<h1') === 1 && str_contains($fxPage['html'], 'Held dynamic codes') && str_contains($fxPage['html'], (string) $fxRow['shortCode']), 'C1: the page renders for a Global Admin and lists the code' . substr($fxPage['err'], 0, 300));
fxCheck(str_contains($fxPage['html'], 'Check again now') && str_contains($fxPage['html'], 'Mark as not made') && !str_contains($fxPage['html'], 'value="confirm"'), 'C1: "Confirm it exists" is not offered before a proving look-up');
fxCheck(!str_contains($fxPage['html'], '<a href="https://example.com/four'), 'C1: the destination is never a link');
fxExec("UPDATE `tblQRRedirects` SET `heldCheckedAt` = UTC_TIMESTAMP(), `heldCheckResult` = 'proved' WHERE `redirectID` = ?", 'i', [$fxHeld4]);
$fxPage = fxRender($fxDbName, $fxBase);
fxCheck(str_contains($fxPage['html'], 'value="confirm"') && str_contains($fxPage['html'], 'Confirm it exists'), 'C2: after a proving look-up, "Confirm it exists" is offered');
$fxPage = fxRender($fxDbName, array_merge($fxBase, ['method' => 'POST', 'reauth' => false, 'post' => ['csrf_token' => str_repeat('c', 64), 'held_action' => 'not_made', 'redirect' => (string) $fxHeld4, 'reason' => 'No password', 'understood' => '1']]));
fxCheck(fxCode($fxHeld4)['syncState'] === 'unconfirmed' && str_contains($fxPage['html'], 'confirm your password'), 'C3: without a fresh password nothing is done');
$fxPage = fxRender($fxDbName, array_merge($fxBase, ['method' => 'POST', 'post' => ['csrf_token' => 'wrong', 'held_action' => 'not_made', 'redirect' => (string) $fxHeld4, 'reason' => 'Bad token', 'understood' => '1']]));
fxCheck(fxCode($fxHeld4)['syncState'] === 'unconfirmed' && (int) ($fxPage['state']['status'] ?? 0) === 403, 'C3: a wrong form token: 403, nothing done');
$fxPage = fxRender($fxDbName, array_merge($fxBase, ['method' => 'POST', 'post' => ['csrf_token' => str_repeat('c', 64), 'held_action' => 'not_made', 'redirect' => (string) $fxHeld4, 'reason' => 'No tick']]));
fxCheck(fxCode($fxHeld4)['syncState'] === 'unconfirmed' && str_contains($fxPage['html'], 'Tick the box'), 'C3: "Mark as not made" without the tick: nothing done');
$fxMemberToken = fxSession($fxBen);
$fxPage = fxRender($fxDbName, ['page' => 'admin/held-codes/index.php', 'userID' => $fxBen, 'token' => $fxMemberToken]);
fxCheck(!str_contains($fxPage['html'], 'Held dynamic codes') && (int) ($fxPage['state']['status'] ?? 0) === 404, 'C4: an ordinary member gets the same 404 as a missing page');

// ==============================================================================
// 🔐 No secret anywhere, then clean up
// ==============================================================================
$fxLogText = (string) file_get_contents($fxErrorLog) . implode("\n", $GLOBALS['fxLogged']);
fxCheck(!str_contains($fxLogText, str_repeat('k', 43)), 'no Go2My.Link key in any log line');
@unlink($fxErrorLog);

$fxCleanup = new \mysqli(fxEnv('HOST'), fxEnv('USER'), fxEnv('PASS'), '', (int) $fxPort);
$fxCleanup->query('DROP DATABASE IF EXISTS `' . $fxDbName . '`');
$fxCleanup->close();

echo PHP_EOL . $GLOBALS['fxChecks'] . ' checks. ';
if ($GLOBALS['fxFailures'] === 0) {
    echo 'ALL CHECKS PASSED' . PHP_EOL;
    exit(0);
}
echo $GLOBALS['fxFailures'] . ' CHECK(S) FAILED' . PHP_EOL;
exit(1);
