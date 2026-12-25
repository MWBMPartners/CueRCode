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
 *   D  pacing (the Medium): one count in the database for every process;
 *      the scheduled jobs leave the members' share; a 429's Retry-After
 *      stops everyone; a held-back member gets 429 LINK_SERVICE_BUSY and no
 *      place is taken; a held-back queued create waits again; the tidy
 *      step stops; the comparison runs a few at a time within the day's
 *      number and its time, and the daily email reports the last 24 hours
 *   E  L5 (a create past the limit asks Google nothing), L7 (a suspension
 *      lifted the same day is still in the daily email), M2 (a windowed
 *      total is kept and shown "since"), L6 (a link switched off on
 *      Go2My.Link is "Not working just now", and clears when back on)
 *   F  round twenty-one (#212, .claude/plans/launch-round21-review-report.md):
 *      H1 (takedowns have calls of each minute nobody else may use, and a
 *      member's scan totals are limited per hour), M1 (a day-long "wait"
 *      holds a takedown at most 5 minutes, the day's number, the admins'
 *      email), L5 (a held-back scan refresh says "busy") and L6 ("mark as
 *      not made" never records a takedown as done while a link not proved
 *      CueRCode's may still send people on); Info: "Confirm it exists"
 *      checks the destination again, and the every-minute job's dynamic-code
 *      steps take a per-database lock
 *   G  round twenty-three (#212 M2, L2, L3): refused takedowns back off, are
 *      capped at priority, alert the admins; the tidy step settles suspended
 *      pending codes at takedown priority; the busy-lock warning
 *   H  round twenty-four (#214): a takedown sent again backs off from when it
 *      started waiting again (M2); a takedown held back by CueRCode's own
 *      pacing, or still being settled, is not counted as tried and does not
 *      restart the code's settling clock (L3); the tidy step's takedown
 *      priority is capped per run and backs off (L4)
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
 * I. Round twenty-six (#214 L1): suspended codes still being settled go to
 *    the back of the takedown queue, so they cannot starve a due takedown.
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
        'siteCopy'    => 'live',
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
require_once $fxSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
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
// D. Pacing every call to Go2My.Link (the Medium)
// ==============================================================================
echo PHP_EOL . 'D. Pacing the calls to Go2My.Link' . PHP_EOL;

/**
 * ⚙️ Options for a direct call to fn_go2mylink.php, paced like the site's.
 *
 * @param string               $fxKind  'priority', 'member' or 'background'
 * @param array<string, mixed> $fxLimit perMinute, priorityReserve, memberReserve (#212)
 * @return array<string, mixed>
 */
function fxPaced(string $fxKind, array $fxLimit): array
{
    $fxGo2 = fxOptions()['go2mylink'];
    $fxGo2['pace']         = true;
    $fxGo2['paceKind']     = $fxKind;
    $fxGo2['paceSettings'] = $fxLimit;
    return $fxGo2;
}

/**
 * 🧹 Forget every counted call and pause (a new minute for the next check).
 *
 * @return void
 */
function fxPaceReset(): void
{
    fxExec('DELETE FROM `tblGo2MyLinkCalls`');
}

// 📌 #212: no takedown reserve here, so these checks see the #209 shares (section F checks the reserve).
$fxSmall = ['perMinute' => 5, 'priorityReserve' => 0, 'stopReserve' => 0, 'memberReserve' => 2];
fxCheck(dynamicQrUpgrade0024Ready(true) === true, 'D0: upgrade 0024 made the call count and the comparison columns');
fxPaceReset();
fxFakeModes([]);
$fxSeen = [];
for ($fxI = 0; $fxI < 4; $fxI++) {
    $fxSeen[] = go2mylinkLookupLink('NoSuch' . $fxI, fxPaced('background', $fxSmall))['reason'];
}
fxCheck($fxSeen === ['not_found', 'not_found', 'not_found', 'paced'] && count(fxFakeSeen()) === 3, 'D1: a scheduled job gets 3 of 5 calls a minute (2 kept for members); the 4th is held back and NOT sent');
$fxMember = [];
for ($fxI = 0; $fxI < 3; $fxI++) {
    $fxMember[] = go2mylinkLookupLink('NoSuch' . $fxI, fxPaced('member', $fxSmall))['reason'];
}
fxCheck($fxMember === ['not_found', 'not_found', 'paced'] && count(fxFakeSeen()) === 5, 'D2: members still get the 2 kept for them; the 6th call in the minute is held back');
$fxHeldBack = go2mylinkLookupLink('NoSuch9', fxPaced('member', $fxSmall));
fxCheck($fxHeldBack['retryAfter'] >= 1 && $fxHeldBack['retryAfter'] <= 61 && $fxHeldBack['outcomeUnknown'] === false, 'D2: a held-back call says how long to wait, and that nothing was done');
fxCheck((int) fxRows('SELECT COUNT(*) AS `c` FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` IS NULL')[0]['c'] === 5, 'D2: the count is shared in the database (5 calls noted)');
// 🗃️ #237, decision 0123: an old call counts for nothing, and stays.
fxExec('UPDATE `tblGo2MyLinkCalls` SET `calledAt` = DATE_SUB(`calledAt`, INTERVAL 1 DAY)');
go2mylinkLookupLink('NoSuch10', fxPaced('background', $fxSmall));
fxCheck((int) fxRows('SELECT COUNT(*) AS `c` FROM `tblGo2MyLinkCalls` WHERE `pausedUntil` IS NULL')[0]['c'] === 6, 'D2: calls of yesterday hold nobody back, and are kept');

// ⏸️ D3. Go2My.Link's Retry-After stops every process.
fxPaceReset();
$GLOBALS['fxFake']['next'] = [['ok' => true, 'status' => 429, 'body' => (string) json_encode(['status' => 'error', 'error' => ['code' => 429, 'message' => 'Rate limit exceeded.', 'field' => null]]), 'retryAfter' => 120, 'errno' => 0, 'tooLarge' => false, 'sent' => true]];
fxFakeModes([]);
$fxBusy  = go2mylinkLookupLink('NoSuchA', fxPaced('member', $fxSmall));
$fxAfter = go2mylinkLookupLink('NoSuchB', fxPaced('member', $fxSmall));
fxCheck($fxBusy['reason'] === 'rate_limited' && $fxAfter['reason'] === 'paced' && $fxAfter['retryAfter'] >= 110 && count(fxFakeSeen()) === 1, 'D3: after a 429 with Retry-After 120, the next call (any process) is held back for about 120 seconds and not sent');

// 🙋 D4. A member's new code while held back: "busy", nothing sent, no place taken.
$fxCarol = fxUser('carol');
fxFakeModes([]);
$fxOut = createDynamicRedirectForOwner($fxCarol, 'https://example.com/carol', fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'member', 'paceSettings' => $fxSmall]]));
fxCheck($fxOut['ok'] === false && $fxOut['httpCode'] === 429 && $fxOut['errorCode'] === 'LINK_SERVICE_BUSY' && $fxOut['retryAfter'] >= 1 && fxFakeSeen() === [], 'D4: a member\'s create while paused: 429 LINK_SERVICE_BUSY with Retry-After, nothing sent');
fxCheck(dynamicQrCountHeldCodes($fxCarol) === 0, 'D4: ...and it takes no place under the limit');

// ⏳ D5. A waiting code from the link-check queue, held back: it waits again (never "not made").
fxPaceReset();
fxFakeModes([]);
$fxMade = createDynamicRedirectForOwner($fxCarol, 'https://example.com/carol-two', fxOptions());
$fxRow  = fxCode((int) $fxMade['row']['redirectID']);
fxExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending' WHERE `redirectID` = ?", 'i', [(int) $fxRow['redirectID']]);
fxExec('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`) VALUES (UTC_TIMESTAMP(), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 SECOND))');
fxFakeModes([]);
$fxQueued = dynamicQrCreateOnGo2MyLink(fxCode((int) $fxRow['redirectID']), (string) $fxRow['destinationURL'], ['verdict' => 'safe', 'reason' => ''], fxPaced('background', $fxSmall), true);
fxCheck($fxQueued['state'] === 'unlinked' && fxCode((int) $fxRow['redirectID'])['syncState'] === 'unlinked' && fxFakeSeen() === [], 'D5: the queue\'s create held back: the code waits again ("unlinked"), nothing sent, never marked "not made"');

// 🧹 D6. The tidy step held back: the pending code stays pending.
fxExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending', `updatedAt` = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE `redirectID` = ?", 'i', [(int) $fxRow['redirectID']]);
$fxTidy = dynamicQrTidyPendingRows(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxSmall], 'staleMinutes' => 0]));
fxCheck($fxTidy['ok'] === true && $fxTidy['paced'] === true && fxCode((int) $fxRow['redirectID'])['syncState'] === 'pending' && fxFakeSeen() === [], 'D6: the tidy step held back: it stops, nothing sent, the code stays "pending"');
fxPaceReset();
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$fxTidy = dynamicQrTidyPendingRows(fxOptions(['staleMinutes' => 0]));
fxCheck(fxCode((int) $fxRow['redirectID'])['syncState'] === 'active', 'D6: the next run settles it');

// 🔍 D7. The comparison, a few at a time, within the day's number.
fxPaceReset();
fxExec("UPDATE `tblQRRedirects` SET `monitorComparedAt` = NULL, `monitorDifference` = NULL");
$fxDan = fxUser('dan');
fxFakeModes([]);
// 👥 Free allows 3 codes each: five members make 15.
foreach ([$fxDan, fxUser('eve'), fxUser('fay'), fxUser('gus'), fxUser('hal')] as $fxMaker) {
    for ($fxI = 0; $fxI < 3; $fxI++) {
        createDynamicRedirectForOwner($fxMaker, 'https://example.com/m' . $fxMaker . '-' . $fxI, fxOptions());
    }
}
fxExec("UPDATE `tblQRRedirects` SET `monitorComparedAt` = NULL, `monitorDifference` = NULL");
$fxActive = (int) fxRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `syncState` = 'active'")[0]['c'];
$fxDanCode = (string) fxRows("SELECT `shortCode` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` = 'active' ORDER BY `redirectID` LIMIT 1", 'i', [$fxDan])[0]['shortCode'];
$GLOBALS['fxFake']['links'][strtolower($fxDanCode)]['destination'] = 'https://elsewhere.example/x';
fxFakeModes([]);
$fxRun1 = dynamicQrCompareWithGo2MyLink(fxOptions());
fxCheck($fxActive > 10 && $fxRun1['compared'] === 10 && count(fxFakeSeen()) === 10, 'D7: one run compares at most 10 codes (the default a run), not all ' . $fxActive);
fxSetting('dynamic_compare_per_day', '12');
fxFakeModes([]);
$fxRun2 = dynamicQrCompareWithGo2MyLink(fxOptions());
$fxRun3 = dynamicQrCompareWithGo2MyLink(fxOptions());
fxCheck($fxRun2['compared'] === 2 && $fxRun3['compared'] === 0 && $fxRun3['dayDone'] === true && count(fxFakeSeen()) === 2, 'D7: with 12 a day, the next run compares the 2 left of the day, then none (no call)');
fxSetting('dynamic_compare_per_day', '500');
fxPaceReset();
fxFakeModes([]);
$fxRun4 = dynamicQrCompareWithGo2MyLink(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxSmall]]));
$fxStill = go2mylinkLookupLink('NoSuchC', fxPaced('member', $fxSmall));
fxCheck($fxRun4['compared'] === 3 && $fxRun4['paced'] === true && $fxStill['reason'] === 'not_found', 'D7: paced, the comparison stops after the jobs\' 3 calls of the minute, and a member still gets through');
// 📊 D8. The daily email reports the last 24 hours, from what each code kept.
$fxReport = dynamicQrMonitorReport(['recheck' => dynamicQrRecheckSafety(fxOptions(['commandLine' => true, 'siteCopy' => 'unknown'])), 'compare' => $fxRun3, 'copy' => '']);
$fxText = json_encode($fxReport);
fxCheck(str_contains($fxText, 'in the last 24 hours (a few each minute') && str_contains($fxText, $fxDanCode) && !str_contains($fxText, 'elsewhere[.]example') && str_contains(renderEmailTemplate('dynamic_qr_notice', $fxReport)[1], 'elsewhere[.]example'), 'D8: the email lists the difference found by an earlier run and how many were compared in 24 hours');
fxExec('UPDATE `tblQRRedirects` SET `monitorComparedAt` = NULL');
$fxTimed = dynamicQrCompareWithGo2MyLink(fxOptions(['timeBudget' => 1, 'go2mylink' => ['transport' => static function (array $fxRequest, int $fxTimeout): array {
    usleep(600000);
    return fxFakeTransport($fxRequest, $fxTimeout);
}]]));
fxCheck($fxTimed['timeUp'] === true && $fxTimed['compared'] <= 3, 'D7: a run stops when its time is up (' . $fxTimed['compared'] . ' compared in a 1-second budget at 0.6 s each)');

fxPaceReset();

// ==============================================================================
// E. The other findings on a real database (L5, L7, M2, L6)
// ==============================================================================
echo PHP_EOL . 'E. Spending no check at the limit, same-day lifts, windowed totals, links switched off on Go2My.Link' . PHP_EOL;
fxPaceReset();
fxFakeModes([]);
// 🧮 L5: Ivy holds her 3 codes; a 4th is refused before Google is asked.
$fxIvy = fxUser('ivy');
for ($fxI = 0; $fxI < 3; $fxI++) {
    createDynamicRedirectForOwner($fxIvy, 'https://example.com/ivy-' . $fxI, fxOptions());
}
$fxRiskBefore = $GLOBALS['fxRiskCalls'];
$fxOut = createDynamicRedirectForOwner($fxIvy, 'https://example.com/ivy-4', fxOptions());
fxCheck($fxOut['ok'] === false && $fxOut['errorCode'] === 'DYNAMIC_CODES_LIMIT_REACHED' && $GLOBALS['fxRiskCalls'] === $fxRiskBefore, 'L5: a create past the limit is refused (402) WITHOUT asking the link-safety service');

// 🚫 L7: a code suspended and lifted the same day is still in the daily email.
$fxIvyCode = (int) fxRows('SELECT `redirectID` FROM `tblQRRedirects` WHERE `ownerUserID` = ? ORDER BY `redirectID` LIMIT 1', 'i', [$fxIvy])[0]['redirectID'];
dynamicQrSuspend($fxIvyCode, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: suspended this morning', fxOptions(['notify' => false]));
$fxLift = dynamicQrRestore($fxIvyCode, $fxAdmin, 'Test: a mistake, lifted', fxOptions());
$fxText = json_encode(dynamicQrMonitorReport(['recheck' => dynamicQrRecheckSafety(fxOptions(['siteCopy' => 'unknown'])), 'compare' => dynamicQrCompareWithGo2MyLink(fxOptions(['siteCopy' => 'unknown'])), 'copy' => '']));
$fxIvyShort = (string) fxCode($fxIvyCode)['shortCode'];
fxCheck($fxLift['ok'] === true && fxCode($fxIvyCode)['suspendedAt'] === null && str_contains($fxText, 'Suspensions in the last 24 hours (1)') && str_contains($fxText, 'since lifted') && str_contains($fxText, 'suspension LIFTED by fx-admin@'), 'L7: suspended and lifted the same day: the email still lists the suspension, "since lifted", and the lift');

// 📊 M2: Go2My.Link counts only a window: the total says so.
$GLOBALS['fxFake']['links'][strtolower($fxIvyShort)]['clicks'] = 7;
$GLOBALS['fxFake']['links'][strtolower($fxIvyShort)]['since'] = '2026-11-01 00:00:00';
fxExec('UPDATE `tblQRRedirects` SET `scanTotalAt` = NULL WHERE `ownerUserID` = ?', 'i', [$fxIvy]);
fxFakeModes([]);
$fxCount = dynamicQrRefreshScanTotals($fxIvy, fxOptions());
$fxRow = fxCode($fxIvyCode);
$fxListed = dynamicQrMemberListCodes($fxIvy, 20, 0);
$fxShown = '';
foreach ($fxListed as $fxItem) {
    if ((int) $fxItem['redirectID'] === $fxIvyCode) {
        $fxShown = dynamicQrMemberScanText($fxItem);
    }
}
fxCheck($fxCount['counted'] === 3 && (int) $fxRow['scanTotal'] === 7 && $fxRow['scanTotalSince'] === '2026-11-01 00:00:00' && str_contains($fxShown, '7 scans since 1 Nov 2026') && !str_contains($fxShown, 'in total'), 'M2: a windowed total is kept with its first day and shown "since 1 Nov 2026", never "in total" (' . $fxShown . ')');
$fxExport = dynamicQrMemberExportCodes($fxIvy);
$fxSinceOut = '';
foreach ($fxExport as $fxItem) {
    if ($fxItem['short_code'] === $fxIvyShort) {
        $fxSinceOut = (string) $fxItem['scan_total_since'];
    }
}
fxCheck($fxSinceOut === '2026-11-01T00:00:00+00:00', 'M2: "Download my data" says which days the total counts');

// 🔌 L6: the comparison finds the link switched off ON Go2My.Link: not "Working".
$GLOBALS['fxFake']['links'][strtolower($fxIvyShort)]['active'] = false;
fxExec('UPDATE `tblQRRedirects` SET `monitorComparedAt` = NULL WHERE `redirectID` = ?', 'i', [$fxIvyCode]);
fxFakeModes([]);
dynamicQrCompareWithGo2MyLink(fxOptions(['cap' => 500]));
$fxState = '';
foreach (dynamicQrMemberListCodes($fxIvy, 20, 0) as $fxItem) {
    if ((int) $fxItem['redirectID'] === $fxIvyCode) {
        $fxState = dynamicQrMemberStateFacts($fxItem, 'P.', 'abuse@cuercode.net')['label'];
    }
}
fxCheck(fxCode($fxIvyCode)['monitorDifference'] === 'switched_off' && $fxState === 'Not working just now', 'L6: switched off on Go2My.Link: the member sees "Not working just now", not "Working"');
$GLOBALS['fxFake']['links'][strtolower($fxIvyShort)]['active'] = true;
fxExec('UPDATE `tblQRRedirects` SET `monitorComparedAt` = NULL WHERE `redirectID` = ?', 'i', [$fxIvyCode]);
dynamicQrCompareWithGo2MyLink(fxOptions(['cap' => 500]));
fxCheck(fxCode($fxIvyCode)['monitorDifference'] === null, 'L6: switched back on there: the next comparison clears it');
fxPaceReset();

// ==============================================================================
// F. Round twenty-one (#212): takedowns get through, members are limited
// ==============================================================================
echo PHP_EOL . 'F. Round twenty-one: takedowns first, a member\'s scan totals limited' . PHP_EOL;

// 🚨 F1 (H1). 5 a minute, 2 kept for takedowns: members get 3, takedowns all 5.
$fxRes = ['perMinute' => 5, 'priorityReserve' => 2, 'stopReserve' => 0, 'memberReserve' => 1];
fxPaceReset();
fxFakeModes([]);
$fxSeen = [];
for ($fxI = 0; $fxI < 4; $fxI++) {
    $fxSeen[] = go2mylinkLookupLink('NoSuchF' . $fxI, fxPaced('member', $fxRes))['reason'];
}
fxCheck($fxSeen === ['not_found', 'not_found', 'not_found', 'paced'], 'F1 (H1): members get 3 of 5 calls a minute; the 4th is held back (2 are kept for takedowns)');
$fxPriority = [];
for ($fxI = 0; $fxI < 3; $fxI++) {
    $fxPriority[] = go2mylinkLookupLink('NoSuchP' . $fxI, fxPaced('priority', $fxRes))['reason'];
}
fxCheck($fxPriority === ['not_found', 'not_found', 'paced'] && count(fxFakeSeen()) === 5, 'F1 (H1): a takedown\'s calls still get the 2 kept for them; past the whole minute even a takedown waits (' . implode(', ', $fxPriority) . ')');

// 🚫 F2 (H1). Members try to use the whole minute (5 calls; before #212 they
//    could); an admin's suspension still reaches Go2My.Link at once.
fxPaceReset();
fxFakeModes([]);
$fxJo     = fxUser('jo');
$fxJoMade = createDynamicRedirectForOwner($fxJo, 'https://example.com/jo-harmful', fxOptions());
$fxJoCode = (int) $fxJoMade['row']['redirectID'];
fxPaceReset();
for ($fxI = 0; $fxI < 5; $fxI++) {
    go2mylinkLookupLink('NoSuchM' . $fxI, fxPaced('member', $fxRes));
}
fxFakeModes([]);
$fxDown = dynamicQrSuspend($fxJoCode, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful while the minute is busy', fxOptions(['notify' => false, 'go2mylink' => ['pace' => true, 'paceKind' => 'member', 'paceSettings' => $fxRes]]));
$fxJoRow = fxCode($fxJoCode);
fxCheck($fxDown['ok'] === true && $fxDown['applied'] === 'applied' && $fxJoRow['suspensionAppliedAt'] !== null && str_contains((string) $GLOBALS['fxFake']['links'][strtolower((string) $fxJoRow['shortCode'])]['destination'], '/unavailable/'), 'F2 (H1): after members tried to use the whole minute, the takedown is still sent and confirmed straight away (' . $fxDown['applied'] . ')');

// 📊 F3 (H1). A member's scan totals are limited per hour (a Global Admin setting).
fxPaceReset();
fxCheck(adminTableExists('tblScanTotalRefreshes', true) === true, 'F3 (H1): upgrade 0026 made the hourly count of each member\'s scan totals');
$fxKim = fxUser('kim');
fxFakeModes([]);
for ($fxI = 0; $fxI < 3; $fxI++) {
    createDynamicRedirectForOwner($fxKim, 'https://example.com/kim-' . $fxI, fxOptions());
}
fxSetting('dynamic_scan_totals_per_hour', '2');
fxExec('UPDATE `tblQRRedirects` SET `scanTotalAt` = NULL WHERE `ownerUserID` = ?', 'i', [$fxKim]);
fxFakeModes([]);
$fxCount = dynamicQrRefreshScanTotals($fxKim, fxOptions());
fxCheck($fxCount['counted'] === 2 && $fxCount['notCounted'] === 1 && $fxCount['problem'] === 'hour_used' && count(fxFakeSeen()) === 2, 'F3 (H1): with 2 an hour, a press counts 2 of 3 codes and asks Go2My.Link only twice');
fxExec('UPDATE `tblQRRedirects` SET `scanTotalAt` = NULL WHERE `ownerUserID` = ?', 'i', [$fxKim]);
fxFakeModes([]);
$fxPress = dynamicQrMemberAction($fxKim, ['action' => 'scans'], fxOptions());
fxCheck($fxPress['success'] === false && $fxPress['errorCode'] === 'SCAN_TOTALS_HOUR_USED' && str_contains($fxPress['text'], 'up to 2 scan totals an hour') && fxFakeSeen() === [], 'F3 (H1): pressed again in the same hour: nothing is asked, and the member is told in plain words (' . $fxPress['text'] . ')');
fxCheck((int) fxRows('SELECT `totalsAsked` FROM `tblScanTotalRefreshes` WHERE `userID` = ?', 'i', [$fxKim])[0]['totalsAsked'] === 2, 'F3 (H1): the hour\'s count is kept per member');
fxSetting('dynamic_scan_totals_per_hour', '50');
fxPaceReset();

// ⏸️ F4 (M1). Go2My.Link's day-long "wait": members and the jobs wait all of
//    it; a takedown at most 5 minutes after the latest "wait" answer.
$fxM1 = ['perMinute' => 50, 'priorityReserve' => 2, 'stopReserve' => 0, 'memberReserve' => 1, 'takedownMaxWait' => 300];
$fxTooMany = ['ok' => true, 'status' => 429, 'body' => (string) json_encode(['status' => 'error', 'error' => ['code' => 429, 'message' => 'Rate limit exceeded.', 'field' => null]]), 'retryAfter' => 86400, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
fxPaceReset();
fxFakeModes([]);
$GLOBALS['fxFake']['next'] = [$fxTooMany];
$fxAsked   = go2mylinkLookupLink('NoSuchW', fxPaced('member', $fxM1));
$fxMember  = go2mylinkLookupLink('NoSuchX', fxPaced('member', $fxM1));
$fxEarly   = go2mylinkLookupLink('NoSuchY', fxPaced('priority', $fxM1));
fxCheck($fxAsked['reason'] === 'rate_limited' && $fxMember['reason'] === 'paced' && $fxMember['retryAfter'] > 86000 && count(fxFakeSeen()) === 1, 'F4 (M1): after a 429 asking for a whole day, a member waits the whole day (' . $fxMember['retryAfter'] . ' s)');
fxCheck($fxEarly['reason'] === 'paced' && $fxEarly['retryAfter'] >= 290 && $fxEarly['retryAfter'] <= 300, 'F4 (M1): ...but a takedown waits at most 5 minutes (' . $fxEarly['retryAfter'] . ' s)');
// ⏩ Six minutes pass (every counted call and the "wait" answer move back).
fxExec('UPDATE `tblGo2MyLinkCalls` SET `calledAt` = DATE_SUB(`calledAt`, INTERVAL 6 MINUTE)');
$fxLee     = fxUser('lee');
fxFakeModes([]);
$fxLeeMade = createDynamicRedirectForOwner($fxLee, 'https://example.com/lee-harmful', fxOptions());
$fxLeeCode = (int) $fxLeeMade['row']['redirectID'];
dynamicQrSuspend($fxLeeCode, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful during a day-long wait', fxOptions(['notify' => false, 'applyNow' => false]));
fxFakeModes([]);
$fxStep = dynamicQrApplyPendingSuspensions(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxM1]]));
$fxLeeRow = fxCode($fxLeeCode);
fxCheck($fxStep['applied'] === 1 && $fxLeeRow['suspensionAppliedAt'] !== null && str_contains((string) $GLOBALS['fxFake']['links'][strtolower((string) $fxLeeRow['shortCode'])]['destination'], '/unavailable/'), 'F4 (M1): 6 minutes into the day-long wait, the every-minute job\'s takedown is sent and confirmed (applied ' . $fxStep['applied'] . ', waiting ' . $fxStep['waiting'] . ')');
$fxGentle = [go2mylinkLookupLink('NoSuchZ1', fxPaced('priority', $fxM1))['reason'], go2mylinkLookupLink('NoSuchZ2', fxPaced('priority', $fxM1))['reason']];
fxCheck($fxGentle === ['not_found', 'paced'] && go2mylinkLookupLink('NoSuchZ3', fxPaced('member', $fxM1))['reason'] === 'paced', 'F4 (M1): while the wait lasts, takedowns get only their 2 calls a minute (not the whole minute), and members still wait (' . implode(', ', $fxGentle) . ')');

// 🔁 F5 (M1). A new "wait" answer starts the takedowns' 5 minutes again (no hammering).
fxPaceReset();
fxExec('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`) VALUES (DATE_SUB(UTC_TIMESTAMP(), INTERVAL 6 MINUTE), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 23 HOUR))');
fxFakeModes([]);
$GLOBALS['fxFake']['next'] = [$fxTooMany];
$fxTry   = go2mylinkLookupLink('NoSuchR1', fxPaced('priority', $fxM1));
$fxAgain = go2mylinkLookupLink('NoSuchR2', fxPaced('priority', $fxM1));
fxCheck($fxTry['reason'] === 'rate_limited' && $fxAgain['reason'] === 'paced' && $fxAgain['retryAfter'] >= 290 && count(fxFakeSeen()) === 1, 'F5 (M1): a takedown refused again waits another 5 minutes before the next try (' . $fxAgain['retryAfter'] . ' s)');

// 📅 F6 (M1). The day's number: members and the jobs stop while only the takedowns' share is left.
fxPaceReset();
fxCheck(adminTableExists('tblGo2MyLinkCallHours', true) === true, 'F6 (M1): upgrade 0027 made the count of calls by the hour');
fxExec('DELETE FROM `tblGo2MyLinkCallHours`');
$fxDay = ['perMinute' => 50, 'priorityReserve' => 2, 'stopReserve' => 0, 'memberReserve' => 1, 'perDay' => 10, 'priorityPerDay' => 3, 'stopPerDay' => 0];
fxFakeModes([]);
$fxDaySeen = [];
for ($fxI = 0; $fxI < 8; $fxI++) {
    $fxDaySeen[] = go2mylinkLookupLink('NoSuchD' . $fxI, fxPaced('member', $fxDay))['reason'];
}
$fxDayJob = go2mylinkLookupLink('NoSuchDJ', fxPaced('background', $fxDay));
fxCheck(array_count_values($fxDaySeen) === ['not_found' => 7, 'paced' => 1] && $fxDayJob['reason'] === 'paced' && $fxDayJob['retryAfter'] >= 60, 'F6 (M1): with 10 a day and 3 kept for takedowns, members and jobs stop after 7 (' . implode(',', $fxDaySeen) . ')');
$fxDayTakedowns = [];
for ($fxI = 0; $fxI < 4; $fxI++) {
    $fxDayTakedowns[] = go2mylinkLookupLink('NoSuchDT' . $fxI, fxPaced('priority', $fxDay))['reason'];
}
$fxHours = fxRows('SELECT COALESCE(SUM(`calls`), 0) AS `calls`, COALESCE(SUM(`priorityCalls`), 0) AS `priorityCalls` FROM `tblGo2MyLinkCallHours`')[0];
fxCheck($fxDayTakedowns === ['not_found', 'not_found', 'not_found', 'not_found'] && (int) $fxHours['calls'] === 11 && (int) $fxHours['priorityCalls'] === 4, 'F6 (M1): takedowns are never stopped by the day\'s number, and every call is counted by the hour (' . $fxHours['calls'] . ' calls, ' . $fxHours['priorityCalls'] . ' takedowns\')');

// 📧 F7 (M1). A long hold-up emails every Global Admin, at most once every 6 hours.
fxPaceReset();
fxExec('DELETE FROM `tblGo2MyLinkCallHours`');
fxExec('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`) VALUES (UTC_TIMESTAMP(), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 86400 SECOND))');
$fxMailMark = fxLastMail();
$fxAlert    = dynamicQrGo2MyLinkPauseAlert();
$fxAlertTo  = fxMails('fx-admin@fx.cuercode.invalid', $fxMailMark);
fxCheck($fxAlert['why'] === 'pause' && $fxAlert['sent'] >= 1 && count($fxAlertTo) === 1 && str_contains((string) $fxAlertTo[0]['subject'], 'held up') && str_contains((string) $fxAlertTo[0]['paramsJSON'], '1440 minutes') && str_contains((string) $fxAlertTo[0]['paramsJSON'], 'Takedowns are NOT held up'), 'F7 (M1): a day-long wait emails the Global Admin in plain words');
fxCheck(fxMails('abuse@cuercode.net', $fxMailMark) === [], 'F7 (M1): ...only the Global Admins (not the abuse mailbox)');
$fxAgainAlert = dynamicQrGo2MyLinkPauseAlert();
fxCheck($fxAgainAlert['sent'] === 0 && count(fxMails('fx-admin@fx.cuercode.invalid', $fxMailMark)) === 1, 'F7 (M1): the next minute\'s run does not email again');
fxPaceReset();
fxExec('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`) VALUES (UTC_TIMESTAMP(), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 SECOND))');
fxCheck(dynamicQrGo2MyLinkPauseAlert(['due' => static function (string $fxKey, int $fxGap): bool {
    return true;
}])['why'] === '', 'F7 (M1): an ordinary one-minute wait says nothing');
fxPaceReset();

// ⏳ F8 (L5). "Update scan totals" held back by the pacing says "busy", not "could not be reached".
fxPaceReset();
fxExec('DELETE FROM `tblScanTotalRefreshes` WHERE `userID` = ?', 'i', [$fxKim]);
fxExec('UPDATE `tblQRRedirects` SET `scanTotalAt` = NULL WHERE `ownerUserID` = ?', 'i', [$fxKim]);
fxExec('INSERT INTO `tblGo2MyLinkCalls` (`calledAt`, `forMember`, `pausedUntil`) VALUES (UTC_TIMESTAMP(), 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 280 SECOND))');
fxFakeModes([]);
$fxHeld = dynamicQrMemberAction($fxKim, ['action' => 'scans'], fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'member', 'paceSettings' => $fxM1]]));
fxCheck($fxHeld['success'] === false && $fxHeld['errorCode'] === 'LINK_SERVICE_BUSY' && str_contains($fxHeld['text'], 'busy just now') && str_contains($fxHeld['text'], 'about 5 minutes') && !str_contains($fxHeld['text'], 'could not be reached') && fxFakeSeen() === [], 'F8 (L5): held back, the member is told the link service is busy and how long to wait (' . $fxHeld['text'] . ')');
fxCheck((int) fxRows('SELECT COALESCE(SUM(`totalsAsked`), 0) AS `asked` FROM `tblScanTotalRefreshes` WHERE `userID` = ?', 'i', [$fxKim])[0]['asked'] === 0, 'F8 (L5): the call that was never sent does not use up a place in the member\'s hour');
fxPaceReset();

// 🚫 F9 (L6). "Mark as not made" on a SUSPENDED code whose link is not proved CueRCode's.
fxPaceReset();
fxFakeModes([], true);
$fxMo     = fxUser('mo');
$fxMoHeld = fxHeldCode($fxMo, 'https://example.com/mo-harmful');
dynamicQrSuspend($fxMoHeld, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful, held, not proved', fxOptions(['notify' => false]));
fxCheck(fxCode($fxMoHeld)['suspendedAt'] !== null && fxCode($fxMoHeld)['suspensionAppliedAt'] === null, 'F9 (L6) set-up: a held code not proved CueRCode\'s is suspended; its takedown cannot be sent');
fxFakeModes([]);
$fxNotMade = dynamicQrHeldMarkNotMade($fxMoHeld, $fxAdmin, 'Never printed', fxOptions());
fxCheck($fxNotMade['ok'] === false && $fxNotMade['outcome'] === 'takedown_not_done' && fxCode($fxMoHeld)['syncState'] === 'unconfirmed' && str_contains($fxNotMade['message'], 'Switch that link off'), 'F9 (L6): while its link there is still switched on, it is NOT marked, and the admin is told what to do first');
dynamicQrApplyPendingSuspensions(fxOptions());
fxCheck(fxCode($fxMoHeld)['suspensionAppliedAt'] === null, 'F9 (L6): ...so its takedown is never recorded as done while the link may still send people on');
$fxMoShort = strtolower((string) fxCode($fxMoHeld)['shortCode']);
$GLOBALS['fxFake']['links'][$fxMoShort]['active'] = false;
fxFakeModes([]);
$fxNotMade = dynamicQrHeldMarkNotMade($fxMoHeld, $fxAdmin, 'Switched off there by hand', fxOptions());
$fxMoAudit = fxRows("SELECT `changesJSON` FROM `tblAdminAuditLog` WHERE `entityKey` = ? AND `action` = 'dynamic_code.held_not_made'", 's', [(string) fxCode($fxMoHeld)['redirectUUID']]);
fxCheck($fxNotMade['ok'] === true && fxCode($fxMoHeld)['syncState'] === 'failed' && count($fxMoAudit) === 1 && str_contains((string) $fxMoAudit[0]['changesJSON'], 'switched_off'), 'F9 (L6): once the link is switched off on Go2My.Link, it is marked, and the change log says how the takedown was done');
$fxNo     = fxUser('noor');
fxFakeModes([], true);
$fxNoHeld = fxHeldCode($fxNo, 'https://example.com/noor-harmful');
dynamicQrSuspend($fxNoHeld, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful, held', fxOptions(['notify' => false]));
fxFakeModes([]);
$fxNotMade = dynamicQrHeldMarkNotMade($fxNoHeld, $fxAdmin, 'Deleted on Go2My.Link by hand', fxOptions(['takenDownByHand' => true]));
$fxNoAudit = fxRows("SELECT `changesJSON` FROM `tblAdminAuditLog` WHERE `entityKey` = ? AND `action` = 'dynamic_code.held_not_made'", 's', [(string) fxCode($fxNoHeld)['redirectUUID']]);
fxCheck($fxNotMade['ok'] === true && str_contains($fxNotMade['message'], 'done by you') && count($fxNoAudit) === 1 && str_contains((string) $fxNoAudit[0]['changesJSON'], 'by_hand'), 'F9 (L6): with the admin\'s tick that they took it down by hand, it is marked, and recorded as done by hand');
$fxToken = fxSession($fxAdminID);
$fxLo    = fxUser('lou');
fxFakeModes([], true);
$fxLoHeld = fxHeldCode($fxLo, 'https://example.com/lou-harmful');
dynamicQrSuspend($fxLoHeld, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful, held', fxOptions(['notify' => false]));
$fxPage = fxRender($fxDbName, ['page' => 'admin/held-codes/index.php', 'userID' => $fxAdminID, 'token' => $fxToken, 'reauth' => true]);
fxCheck($fxPage['exit'] === 0 && str_contains($fxPage['html'], 'name="taken_down_by_hand"') && str_contains($fxPage['html'], 'CueRCode cannot take it down'), 'F9 (L6): /admin/held-codes/ offers the "taken down by hand" tick for a suspended held code');
fxPaceReset();

// 🛡️ F10 (Info). "Confirm it exists" checks the destination again before the code starts working.
fxFakeModes([], true);
$fxPia     = fxUser('pia');
$fxPiaHeld = fxHeldCode($fxPia, 'https://example.com/pia-now-harmful');
$fxHarmful = fxOptions(['linkSafety' => ['transport' => static function (array $fxRequest, int $fxTimeout): array {
    $GLOBALS['fxRiskCalls']++;
    return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['threat' => ['threatTypes' => ['SOCIAL_ENGINEERING'], 'expireTime' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 600)]]), 'errno' => 0, 'sent' => true];
}]]);
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$fxRiskBefore = $GLOBALS['fxRiskCalls'];
$fxConfirm = dynamicQrHeldConfirm($fxPiaHeld, $fxAdmin, 'Look-up proves it', $fxHarmful);
fxCheck($fxConfirm['ok'] === false && $fxConfirm['outcome'] === 'unsafe' && fxCode($fxPiaHeld)['syncState'] === 'unconfirmed' && $GLOBALS['fxRiskCalls'] === $fxRiskBefore + 1 && !in_array('PUT urls/' . fxCode($fxPiaHeld)['shortCode'], fxFakeSeen(), true), 'F10 (Info): a proved held code whose destination is now listed as harmful is NOT confirmed (still held, nothing changed on Go2My.Link)');
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$fxConfirm = dynamicQrHeldConfirm($fxPiaHeld, $fxAdmin, 'Look-up proves it', fxOptions());
fxCheck($fxConfirm['ok'] === true && fxCode($fxPiaHeld)['syncState'] === 'active' && fxCode($fxPiaHeld)['safetyVerdict'] === 'safe', 'F10 (Info): with the destination not listed, it is confirmed and its check is noted');

// 🔒 F11 (Info). The every-minute job's dynamic-code steps are one run at a time, per database.
$fxMinuteLock = dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, true);
$fxOther      = new \mysqli(fxEnv('HOST'), fxEnv('USER'), fxEnv('PASS'), $fxDbName, (int) $fxPort);
$fxOtherGot   = $fxOther->query("SELECT GET_LOCK(CONCAT('cuercode_dynamic_minute:', LEFT(SHA2(COALESCE(DATABASE(), ''), 256), 32)), 0) AS `got`")->fetch_assoc();
dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, false);
$fxOtherAfter = $fxOther->query("SELECT GET_LOCK(CONCAT('cuercode_dynamic_minute:', LEFT(SHA2(COALESCE(DATABASE(), ''), 256), 32)), 0) AS `got`")->fetch_assoc();
$fxOther->close();
fxCheck($fxMinuteLock === true && (int) $fxOtherGot['got'] === 0 && (int) $fxOtherAfter['got'] === 1, 'F11 (Info): while one run holds the dynamic-code steps\' lock another cannot take it, and can once it is let go');

// ==============================================================================
// G. Round twenty-three (#212 M2): a takedown Go2My.Link keeps refusing
// ==============================================================================
echo PHP_EOL . 'G. Round twenty-three: takedowns Go2My.Link keeps refusing back off' . PHP_EOL;

// 🧱 Four suspended codes whose takedowns are not sent yet.
fxPaceReset();
fxExec('DELETE FROM `tblGo2MyLinkCallHours`');
$fxGusCodes = [];
for ($fxI = 0; $fxI < 4; $fxI++) {
    // 👤 One owner each (a member may have three dynamic codes, decision 0031).
    fxFakeModes([]);
    $fxGusMade = createDynamicRedirectForOwner(fxUser('r23takedown' . $fxI), 'https://example.com/gus-harmful-' . $fxI, fxOptions());
    $fxGusCodes[] = (int) $fxGusMade['row']['redirectID'];
    dynamicQrSuspend((int) $fxGusMade['row']['redirectID'], ['type' => 'admin', 'admin' => $fxAdmin], 'Test: refused takedown ' . $fxI, fxOptions(['notify' => false, 'applyNow' => false]));
}
$fxGusIn = implode(', ', $fxGusCodes);
// 🎭 Go2My.Link answers every call with a 503 (not its own "API switched off").
$fx503 = ['ok' => true, 'status' => 503, 'body' => '{"status":"error"}', 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
$fxG2  = ['perMinute' => 50, 'priorityReserve' => 2, 'stopReserve' => 0, 'memberReserve' => 1];
$fxGusStep = static function () use ($fx503, $fxG2): array {
    fxFakeModes([]);
    $GLOBALS['fxFake']['next'] = array_fill(0, 20, $fx503);
    $fxResult = dynamicQrApplyPendingSuspensions(fxOptions(['priorityCap' => 2, 'go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxG2]]));
    $GLOBALS['fxFake']['next'] = [];
    return $fxResult;
};
$fxPriorityCalls = static function (): int {
    return (int) fxRows('SELECT COALESCE(SUM(`priorityCalls`), 0) AS `p` FROM `tblGo2MyLinkCallHours`')[0]['p'];
};

$fxFirst = $fxGusStep();
$fxSeenG = fxFakeSeen();
fxCheck($fxFirst['failed'] === 4 && count($fxSeenG) === 4 && preg_grep('/^GET /', $fxSeenG) === [], 'G1 (M2): four refused takedowns cost four calls - no look-up straight after an error answer (' . implode(', ', $fxSeenG) . ')');
fxCheck($fxPriorityCalls() === 2, 'G1 (M2): only 2 of them used the calls kept for takedowns (the per-run cap), the rest the jobs\' share (' . $fxPriorityCalls() . ' priority calls)');

$fxAgain = $fxGusStep();
fxCheck($fxAgain['looked'] === 0 && fxFakeSeen() === [], 'G2 (M2): the next minute nothing is sent again: each code waits before its next try (looked ' . $fxAgain['looked'] . ')');

// ⏩ The gap doubles: suspended 10 minutes ago, last tried 2 minutes ago
//    (8 minutes after the suspension) waits 8 minutes; tried 9 minutes ago
//    (1 minute after) is due again.
fxExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP() - INTERVAL 10 MINUTE, `suspensionTriedAt` = UTC_TIMESTAMP() - INTERVAL 2 MINUTE WHERE `redirectID` IN (' . $fxGusIn . ')');
fxExec('UPDATE `tblQRRedirects` SET `suspensionTriedAt` = UTC_TIMESTAMP() - INTERVAL 9 MINUTE WHERE `redirectID` = ?', 'i', [$fxGusCodes[1]]);
$fxThird = $fxGusStep();
fxCheck($fxThird['looked'] === 1 && count(fxFakeSeen()) === 1, 'G3 (M2): only the code whose gap has passed is tried (1, 2, 4 ... minutes apart; looked ' . $fxThird['looked'] . ')');

// ⏩ Never more than an hour apart, however long ago the suspension was.
fxExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP() - INTERVAL 5 DAY, `suspensionTriedAt` = UTC_TIMESTAMP() - INTERVAL 59 MINUTE WHERE `redirectID` IN (' . $fxGusIn . ')');
fxExec('UPDATE `tblQRRedirects` SET `suspensionTriedAt` = UTC_TIMESTAMP() - INTERVAL 61 MINUTE WHERE `redirectID` = ?', 'i', [$fxGusCodes[2]]);
$fxFourth = $fxGusStep();
fxCheck($fxFourth['looked'] === 1, 'G4 (M2): a takedown refused for days is still tried once an hour (looked ' . $fxFourth['looked'] . ')');

// 🚨 The Global Admins are told, at most once every 6 hours.
if (function_exists('dynamicQrStuckTakedownAlert')) {
    $fxMailFrom = fxLastMail();
    $fxAlert    = dynamicQrStuckTakedownAlert(['due' => static function (): bool {
        return true;
    }]);
    $fxAlertMail = fxMails('fx-admin@fx.cuercode.invalid', $fxMailFrom);
    fxCheck($fxAlert['stuck'] >= 4 && $fxAlert['sent'] >= 1 && count($fxAlertMail) === 1, 'G5 (M2): takedowns unconfirmed for more than 60 minutes email the Global Admins (' . $fxAlert['stuck'] . ' stuck, ' . $fxAlert['sent'] . ' emailed)');
    $fxQuiet = dynamicQrStuckTakedownAlert(['due' => static function (): bool {
        return false;
    }]);
    fxCheck($fxQuiet['sent'] === 0, 'G5 (M2): ...but not again inside the 6-hour gap');
    fxExec('UPDATE `tblQRRedirects` SET `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL');
    fxCheck(dynamicQrStuckTakedownAlert(['due' => static function (): bool {
        return true;
    }])['stuck'] === 0, 'G5 (M2): with every takedown confirmed there is nothing to say');
} else {
    fxCheck(false, 'G5 (M2): dynamicQrStuckTakedownAlert() exists');
}
fxPaceReset();

// 🚨 G6 (L2). A suspended code still "pending" (its create answer was lost) is
//    settled by the tidy step at takedown priority: with no calls left this
//    minute for the scheduled jobs, it still reaches the neutral page.
//    (Made on Go2My.Link, then put back to "pending" as a lost answer leaves it.)
fxFakeModes([]);
$fxLostMade = createDynamicRedirectForOwner(fxUser('r23pending'), 'https://example.com/r23-lost-then-harmful', fxOptions());
$fxLostCode = (int) $fxLostMade['row']['redirectID'];
dynamicQrSuspend($fxLostCode, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful while still pending', fxOptions(['notify' => false, 'applyNow' => false]));
fxExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending', `updatedAt` = NOW() - INTERVAL 20 MINUTE WHERE `redirectID` = ?", 'i', [$fxLostCode]);
fxPaceReset();
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
// 6 calls a minute, 5 kept for takedowns, 1 for members: none for the jobs.
$fxNoJobs = ['perMinute' => 6, 'priorityReserve' => 5, 'stopReserve' => 0, 'memberReserve' => 1];
dynamicQrTidyPendingRows(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxNoJobs]]));
fxCheck(fxCode($fxLostCode)['syncState'] !== 'pending', 'G6 (L2): with no calls left for the jobs this minute, the tidy step still settles a suspended pending code (state ' . fxCode($fxLostCode)['syncState'] . ', ' . (string) fxCode($fxLostCode)['lastSyncError'] . '; seen ' . implode(', ', fxFakeSeen()) . ')');
fxPaceReset();
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
dynamicQrApplyPendingSuspensions(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxNoJobs]]));
$fxLostRow  = fxCode($fxLostCode);
$fxLostLink = ['destination' => ''];
if (isset($GLOBALS['fxFake']['links'][strtolower((string) $fxLostRow['shortCode'])])) {
    $fxLostLink = $GLOBALS['fxFake']['links'][strtolower((string) $fxLostRow['shortCode'])];
}
fxCheck($fxLostRow['suspensionAppliedAt'] !== null && str_contains((string) $fxLostLink['destination'], '/unavailable/'), 'G6 (L2): ...and the next takedown step points it at the neutral page and confirms it');
fxPaceReset();

// 📣 G7 (L3). The dynamic-code steps' lock staying busy is said on the error output.
if (function_exists('dynamicQrMinuteLockBusyMessage') && function_exists('dynamicQrMinuteStepsRan')) {
    $fxAlways = static function (): bool {
        return true;
    };
    dynamicQrMinuteStepsRan();
    fxCheck(dynamicQrMinuteLockBusyMessage($fxAlways) === '', 'G7 (L3): the steps ran a moment ago: an earlier run is simply still working, nothing is said');
    fxExec("UPDATE `tblHumanCheckState` SET `checkedAt` = NOW() - INTERVAL 15 MINUTE WHERE `stateKey` = 'job:dynamic_minute_ran'");
    $fxBusy = dynamicQrMinuteLockBusyMessage($fxAlways);
    fxCheck(str_contains($fxBusy, 'have not run for 15 minutes') && str_contains($fxBusy, 'still holds their lock'), 'G7 (L3): not run for 15 minutes: a plain warning for the error output (' . $fxBusy . ')');
    fxCheck(dynamicQrMinuteLockBusyMessage(static function (): bool {
        return false;
    }) === '', 'G7 (L3): ...said at most once an hour');
} else {
    fxCheck(false, 'G7 (L3): the every-minute job can tell when its dynamic-code lock stays busy');
}
$fxCronText = (string) file_get_contents(CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php');
fxCheck(str_contains($fxCronText, 'fwrite(STDERR, $dynamicBusyMessage . PHP_EOL);') && str_contains($fxCronText, 'dynamicQrMinuteStepsRan();'), 'G7 (L3): the every-minute job notes each run of the steps and writes the warning to its error output');

// ==============================================================================
// H. Round twenty-four (#214): takedowns sent again, paced, and settled
// ==============================================================================
echo PHP_EOL . 'H. Round twenty-four: the takedown back-off counts from the right moment' . PHP_EOL;
fxPaceReset();
fxExec('DELETE FROM `tblGo2MyLinkCallHours`');

// ⏱️ H1 (M2). A takedown confirmed five days ago that must be sent again
//    (the daily comparison found the link pointing elsewhere) is tried at
//    once, and after one failed try again a minute or two later - not an
//    hour later, as a gap measured from the old suspension made it.
fxFakeModes([]);
$fxHMade = createDynamicRedirectForOwner(fxUser('r24resend'), 'https://example.com/r24-resend', fxOptions());
$fxH     = (int) $fxHMade['row']['redirectID'];
dynamicQrSuspend($fxH, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: sent again days later', fxOptions(['notify' => false, 'applyNow' => false]));
fxExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP() - INTERVAL 5 DAY, `suspensionTriedAt` = UTC_TIMESTAMP() - INTERVAL 5 DAY + INTERVAL 1 MINUTE, '
    . '`suspensionAppliedAt` = UTC_TIMESTAMP() - INTERVAL 5 DAY + INTERVAL 1 MINUTE WHERE `redirectID` = ?', 'i', [$fxH]);
dynamicQrMarkSuspensionUnapplied($fxH);
$fxHFirst = $fxGusStep();
fxCheck($fxHFirst['looked'] === 1 && $fxHFirst['failed'] === 1, 'H1 (M2): the takedown that must be sent again is tried at once (Go2My.Link refuses it; looked ' . $fxHFirst['looked'] . ')');
fxExec('UPDATE `tblQRRedirects` SET `suspensionTriedAt` = `suspensionTriedAt` - INTERVAL 2 MINUTE WHERE `redirectID` = ?', 'i', [$fxH]);
$fxHSecond = $fxGusStep();
fxCheck($fxHSecond['looked'] === 1, 'H1 (M2): two minutes after that failed try it is tried again, not an hour later (looked ' . $fxHSecond['looked'] . ')');
$fxHStuck = dynamicQrStuckTakedownAlert(['due' => static function (): bool {
    return false;
}]);
fxCheck($fxHStuck['stuck'] === 0, 'H1 (M2): it is not "stuck" for the admins\' email the moment it starts waiting again (' . $fxHStuck['stuck'] . ' stuck)');
fxExec('UPDATE `tblQRRedirects` SET `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ?', 'i', [$fxH]);
fxPaceReset();

// 🕒 H2 (L3). A takedown held back by CueRCode's own pacing called nobody,
//    so it is not counted as tried (it would otherwise wait out a back-off).
fxFakeModes([]);
$fxPMade = createDynamicRedirectForOwner(fxUser('r24paced'), 'https://example.com/r24-paced', fxOptions());
$fxP     = (int) $fxPMade['row']['redirectID'];
dynamicQrSuspend($fxP, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: paced takedown', fxOptions(['notify' => false, 'applyNow' => false]));
$fxFull = ['perMinute' => 2, 'priorityReserve' => 1, 'stopReserve' => 0, 'memberReserve' => 1];
fxPaceReset();
for ($fxI = 0; $fxI < 2; $fxI++) {
    go2mylinkLookupLink('UseUp' . $fxI, fxPaced('priority', $fxFull));
}
fxFakeModes([]);
$fxPStep = dynamicQrApplyPendingSuspensions(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxFull]]));
fxCheck($fxPStep['waiting'] >= 1 && fxFakeSeen() === [], 'H2 (L3): with this minute\'s calls used up the takedown waits and nothing is sent (seen ' . implode(', ', fxFakeSeen()) . ')');
fxCheck(fxCode($fxP)['suspensionTriedAt'] === null, 'H2 (L3): ...and it is not counted as tried (last try: ' . var_export(fxCode($fxP)['suspensionTriedAt'], true) . ')');
fxPaceReset();
fxFakeModes([]);
$fxPLater = dynamicQrApplyPendingSuspensions(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxFull]]));
fxCheck($fxPLater['applied'] >= 1 && fxCode($fxP)['suspensionAppliedAt'] !== null, 'H2 (L3): the next minute it is sent at once and confirmed');
fxPaceReset();

// 🚦 H3 (L4). The tidy step settles suspended "pending" codes at takedown
//    priority only for a few a run (the cap), and a code whose settling was
//    just refused waits out its back-off instead of using the kept calls
//    again every minute.
$fxTidyCodes = [];
for ($fxI = 0; $fxI < 3; $fxI++) {
    fxFakeModes([]);
    $fxTMade = createDynamicRedirectForOwner(fxUser('r24tidy' . $fxI), 'https://example.com/r24-tidy-' . $fxI, fxOptions());
    $fxTidyCodes[] = (int) $fxTMade['row']['redirectID'];
    dynamicQrSuspend((int) $fxTMade['row']['redirectID'], ['type' => 'admin', 'admin' => $fxAdmin], 'Test: harmful while pending ' . $fxI, fxOptions(['notify' => false, 'applyNow' => false]));
}
$fxTidyIn = implode(', ', $fxTidyCodes);
fxExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending', `updatedAt` = NOW() - INTERVAL 20 MINUTE WHERE `redirectID` IN (" . $fxTidyIn . ')');
$fxPendingLeft = static function () use ($fxTidyIn): int {
    return (int) fxRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `syncState` = 'pending' AND `redirectID` IN (" . $fxTidyIn . ')')[0]['c'];
};
$fxTidyRun = static function (array $fxModes, array $fxNext = []) use ($fxNoJobs): array {
    fxPaceReset();
    fxFakeModes($fxModes);
    $GLOBALS['fxFake']['next'] = $fxNext;
    $fxResult = dynamicQrTidyPendingRows(fxOptions(['priorityCap' => 1, 'go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxNoJobs]]));
    $GLOBALS['fxFake']['next'] = [];
    return $fxResult;
};
$fxTidyRun(['lookupGivesUrl', 'lookupGivesQrId']);
fxCheck($fxPendingLeft() === 2, 'H3 (L4): with a cap of 1 and no calls left for the jobs, one suspended pending code is settled at takedown priority in a run, not all of them (' . $fxPendingLeft() . ' still pending)');
// 🎭 The next run: Go2My.Link refuses the first one's look-up (503).
$fxTidyRun(['lookupGivesUrl', 'lookupGivesQrId'], [$fx503]);
$fxRefused = 0;
foreach ($fxTidyCodes as $fxId) {
    if (fxCode($fxId)['syncState'] === 'pending' && fxCode($fxId)['suspensionTriedAt'] !== null) {
        $fxRefused = $fxId;
    }
}
fxCheck($fxRefused > 0, 'H3 (L4): a refused settling is noted as the takedown\'s try');
// 📅 Its answer this time was the same as last time, so nothing about the
//    code changed (its change time stays old, as when Go2My.Link keeps
//    giving the same refusal).
fxExec("UPDATE `tblQRRedirects` SET `updatedAt` = NOW() - INTERVAL 20 MINUTE WHERE `redirectID` IN (" . $fxTidyIn . ')');
$fxTidyRun(['lookupGivesUrl', 'lookupGivesQrId']);
$fxRefusedCode = (string) fxCode($fxRefused > 0 ? $fxRefused : $fxTidyCodes[0])['shortCode'];
fxCheck(preg_grep('/' . preg_quote($fxRefusedCode, '/') . '/', fxFakeSeen()) === [] && $fxPendingLeft() === 1, 'H3 (L4): the next minute it waits out its back-off (no call for it) while the other suspended code is settled (seen ' . implode(', ', fxFakeSeen()) . '; ' . $fxPendingLeft() . ' pending)');
fxExec('UPDATE `tblQRRedirects` SET `suspensionTriedAt` = UTC_TIMESTAMP() - INTERVAL 5 MINUTE, `updatedAt` = NOW() - INTERVAL 20 MINUTE WHERE `redirectID` = ?', 'i', [$fxRefused > 0 ? $fxRefused : $fxTidyCodes[0]]);
$fxTidyRun(['lookupGivesUrl', 'lookupGivesQrId']);
fxCheck($fxPendingLeft() === 0, 'H3 (L4): once its back-off has passed it is settled at takedown priority too (' . $fxPendingLeft() . ' pending)');
fxExec('UPDATE `tblQRRedirects` SET `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL');
fxPaceReset();

// 📅 H4. The takedown step meeting a suspended code still "pending" (it calls
//    nobody) must not restart that code's 10 minutes before the tidy step
//    settles it, or a code looked at every minute is never settled.
fxFakeModes([]);
$fxWMade = createDynamicRedirectForOwner(fxUser('r24waits'), 'https://example.com/r24-waits', fxOptions());
$fxW     = (int) $fxWMade['row']['redirectID'];
dynamicQrSuspend($fxW, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: pending and suspended', fxOptions(['notify' => false, 'applyNow' => false]));
fxExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending', `updatedAt` = NOW() - INTERVAL 20 MINUTE WHERE `redirectID` = ?", 'i', [$fxW]);
$fxWStep = $fxGusStep();
$fxWStale = (int) fxRows('SELECT (`updatedAt` <= NOW() - INTERVAL 10 MINUTE) AS `s` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$fxW])[0]['s'];
fxCheck($fxWStep['waiting'] === 1 && $fxWStale === 1 && fxCode($fxW)['suspensionTriedAt'] === null, 'H4 (L3): the takedown step waits for the settling, calls nobody, and leaves the code\'s change time and last try as they were');
fxPaceReset();
fxFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
dynamicQrTidyPendingRows(fxOptions(['go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxNoJobs]]));
fxCheck(fxCode($fxW)['syncState'] !== 'pending', 'H4 (L3): ...so the tidy step settles it in the same minute (state ' . fxCode($fxW)['syncState'] . ')');
fxExec('UPDATE `tblQRRedirects` SET `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL');
fxPaceReset();

// ==============================================================================
// I. Round twenty-six (#214 L1): codes still being settled never starve takedowns
// ==============================================================================
echo PHP_EOL . 'I. Round twenty-six: suspended codes still being settled go last' . PHP_EOL;
fxPaceReset();

// 🧱 Three suspended codes still "pending" (being settled), suspended
//    EARLIER than one ordinary takedown that is due. With a batch of 2, the
//    pending ones used to fill the run every minute (their step only waits
//    and puts its last try back), so the due takedown was never sent.
$fxIPending = [];
for ($fxI = 0; $fxI < 3; $fxI++) {
    fxFakeModes([]);
    $fxIMade = createDynamicRedirectForOwner(fxUser('r26pending' . $fxI), 'https://example.com/r26-pending-' . $fxI, fxOptions());
    $fxIPending[] = (int) $fxIMade['row']['redirectID'];
    dynamicQrSuspend((int) $fxIMade['row']['redirectID'], ['type' => 'admin', 'admin' => $fxAdmin], 'Test: pending and suspended ' . $fxI, fxOptions(['notify' => false, 'applyNow' => false]));
}
$fxIPendingIn = implode(', ', $fxIPending);
fxExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending', `suspendedAt` = UTC_TIMESTAMP() - INTERVAL 2 HOUR, `updatedAt` = NOW() - INTERVAL 1 MINUTE WHERE `redirectID` IN (" . $fxIPendingIn . ')');
fxFakeModes([]);
$fxIDueMade = createDynamicRedirectForOwner(fxUser('r26due'), 'https://example.com/r26-due', fxOptions());
$fxIDue     = (int) $fxIDueMade['row']['redirectID'];
dynamicQrSuspend($fxIDue, ['type' => 'admin', 'admin' => $fxAdmin], 'Test: due takedown behind pending codes', fxOptions(['notify' => false, 'applyNow' => false]));
fxExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE `redirectID` = ?', 'i', [$fxIDue]);
for ($fxRun = 1; $fxRun <= 2; $fxRun++) {
    fxPaceReset();
    fxFakeModes([]);
    $fxIStep = dynamicQrApplyPendingSuspensions(fxOptions(['batch' => 2, 'go2mylink' => ['pace' => true, 'paceKind' => 'background', 'paceSettings' => $fxNoJobs]]));
}
fxCheck(fxCode($fxIDue)['suspensionAppliedAt'] !== null, 'I (L1): with a batch of 2 and three older codes still being settled, the due takedown is sent and confirmed (last run looked ' . $fxIStep['looked'] . ', applied ' . $fxIStep['applied'] . ', waiting ' . $fxIStep['waiting'] . ')');
$fxIStillPending = (int) fxRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `syncState` = 'pending' AND `suspensionAppliedAt` IS NULL AND `redirectID` IN (" . $fxIPendingIn . ')')[0]['c'];
fxCheck($fxIStillPending === 3, 'I (L1): ...and the codes still being settled keep waiting for the tidy step (' . $fxIStillPending . ' pending)');
fxExec('UPDATE `tblQRRedirects` SET `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `suspendedAt` IS NOT NULL AND `suspensionAppliedAt` IS NULL');
fxPaceReset();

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
