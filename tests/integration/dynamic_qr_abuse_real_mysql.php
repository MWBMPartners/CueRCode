<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: link safety, takedowns, abuse reports, monitoring (WP4e-WP4g)
 * ==============================================================================
 *
 * Path: tests/integration/dynamic_qr_abuse_real_mysql.php
 *
 * Proves, against a real MySQL or MariaDB server, the parts that need one:
 *
 *   A  set-up: install.sql, seed_data.sql and every upgrade (0008 included)
 *   B  the link-safety check at create (#168): an unsafe destination is
 *      refused, nothing is saved or sent to Go2My.Link, the hit is recorded
 *      with the person; a safe one is made with "safe" kept on the row; a
 *      provider that cannot answer lets it through ("unchecked") and is
 *      logged once; an address listed earlier is refused without asking again
 *   C  the check at a change and at switching back on: unsafe refused,
 *      nothing sent to Go2My.Link, nothing changed here
 *   D  the daily re-check: a code whose destination is now listed is
 *      suspended (here first, with a "system" row in the admin change log),
 *      Go2My.Link is pointed at the neutral page, the owner and the abuse
 *      mailbox are emailed; nothing is sent without a declared site copy or
 *      without a key; it stops early when the provider is down
 *   E  a takedown Go2My.Link could not take is sent again by the cron step,
 *      only with a declared site copy
 *   F  an owner's change in flight when the code is suspended: the change is
 *      refused and the takedown is sent again, so Go2My.Link ends on the
 *      neutral page (rule 12)
 *   G  abuse reports (#169): stored with the email encrypted and only two
 *      fingerprints of the address; the owner told once, the abuse mailbox
 *      each time; 3 different people from 3 different networks suspend it
 *      (addresses from one /24 count once; reports without the human check
 *      never count); an unknown code is stored too
 *   H  the per-address limit (an IPv6 /64 counts once)
 *   I  lifting a suspension: Global Admin only, a written reason, the
 *      destination checked again, Go2My.Link first, the reports dismissed
 *      (and never counted again), the admin change log
 *   J  the real pages in child processes: /report/ gives one answer for an
 *      unknown, a working and a suspended code, after at least 0.4 seconds;
 *      the neutral page; /admin/abuse/ (fresh password needed)
 *   K  the 12-month clean-up also removes the network fingerprint (0046)
 *   L  the daily monitoring email (#170): the comparison with Go2My.Link
 *      (differences found, a suspended code pointed elsewhere re-sent, the
 *      busiest codes; nothing sent without a declared site copy), the
 *      report's sections, defanged addresses, no owner email address, one
 *      email per 20 hours to every Global Admin and the abuse mailbox
 *
 * Nothing is sent to Google, Go2My.Link or anywhere else: scripted stand-ins
 * answer in-process. (tests/test_url_reputation.php proves the real HTTPS
 * conversation with a stand-in Web Risk server.)
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_". Connection details
 *    come only from CUERCODE_IT_DB_* environment variables.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_abuse CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/dynamic_qr_abuse_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4e, #168)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$daSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $daKey
 * @return string
 */
function daEnv(string $daKey): string
{
    $daValue = getenv('CUERCODE_IT_DB_' . $daKey);
    if ($daValue === false) {
        return '';
    }
    return $daValue;
}

/**
 * 🔌 Define the database constants the site's start-up reads.
 *
 * @param string $daDbName
 * @return void
 */
function daDefineDatabase(string $daDbName): void
{
    $daPort = daEnv('PORT');
    if ($daPort === '') {
        $daPort = '3306';
    }
    define('DB_HOST', daEnv('HOST'));
    define('DB_PORT', (int) $daPort);
    define('DB_USER', daEnv('USER'));
    define('DB_PASS', daEnv('PASS'));
    define('DB_NAME', $daDbName);
    // 🔑 One key for this run, also for the pages it opens (--render, a process of its own).
    if (!is_string(getenv('CUERCODE_IT_ABUSE_KEY')) || getenv('CUERCODE_IT_ABUSE_KEY') === '') {
        putenv('CUERCODE_IT_ABUSE_KEY=' . bin2hex(random_bytes(16)));
    }
    define('ENCRYPTION_KEY', (string) getenv('CUERCODE_IT_ABUSE_KEY'));
}

// ==============================================================================
// 🎭 A scripted Go2My.Link and a scripted Google Web Risk, in-process
// ==============================================================================
$GLOBALS['daGo2'] = ['links' => [], 'modes' => [], 'requests' => [], 'onPut' => null];
$GLOBALS['daRisk'] = ['listed' => [], 'bad' => [], 'keyRefused' => false, 'down' => false, 'requests' => 0];

/**
 * 🎭 The transport fn_go2mylink.php calls instead of the network.
 *
 * @param array $daRequest
 * @param int   $daTimeout
 * @return array
 */
function daGo2Transport(array $daRequest, int $daTimeout): array
{
    $daFake   = &$GLOBALS['daGo2'];
    $daRoute  = substr((string) $daRequest['url'], strlen('https://go2my.test/api/v1/'));
    $daMethod = (string) $daRequest['method'];
    $daFake['requests'][] = $daMethod . ' ' . $daRoute;

    $daJson = static function (int $daStatus, array $daBody): array {
        return ['ok' => true, 'status' => $daStatus, 'body' => (string) json_encode($daBody), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
    };
    $daRow = static function (array $daLink): array {
        return ['short_code' => $daLink['code'], 'destination_url' => $daLink['destination'], 'title' => null, 'is_active' => true, 'click_count' => $daLink['clicks'],
                'created_at' => '2026-11-28 10:00:00', 'updated_at' => '2026-11-28 10:00:00', 'start_date' => null, 'end_date' => null];
    };

    if (in_array('down', $daFake['modes'], true)) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 7, 'tooLarge' => false, 'sent' => false];
    }

    $daBody = json_decode((string) $daRequest['body'], true);
    $daCode = '';
    if (preg_match('#^urls/([A-Za-z0-9_-]+)$#', $daRoute, $daMatch) === 1) {
        $daCode = strtolower($daMatch[1]);
    }

    if ($daMethod === 'POST' && $daRoute === 'urls') {
        $daNew = (string) $daBody['custom_code'];
        $daFake['links'][strtolower($daNew)] = ['code' => $daNew, 'destination' => (string) $daBody['destination_url'], 'clicks' => 0];
        return $daJson(201, ['status' => 'success', 'data' => ['short_code' => $daNew, 'short_url' => 'https://QRmy.Link/' . $daNew, 'qr_code_external_uuid' => strtolower((string) $daBody['qr_external_uuid'])]]);
    }
    if ($daMethod === 'GET' && $daCode !== '') {
        if (!isset($daFake['links'][$daCode])) {
            return $daJson(404, ['status' => 'error', 'error' => ['code' => 404, 'message' => 'No such short URL in this account.', 'field' => null]]);
        }
        return $daJson(200, ['status' => 'success', 'data' => $daRow($daFake['links'][$daCode])]);
    }
    if ($daMethod === 'PUT' && $daCode !== '') {
        if (in_array('putDown', $daFake['modes'], true)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 7, 'tooLarge' => false, 'sent' => false];
        }
        if (!isset($daFake['links'][$daCode])) {
            return $daJson(404, ['status' => 'error', 'error' => ['code' => 404, 'message' => 'No such short URL in this account.', 'field' => null]]);
        }
        // 🏃 Something that happens while this PUT is "on its way" (scenario F).
        if (is_callable($daFake['onPut'])) {
            $daOnPut = $daFake['onPut'];
            $daFake['onPut'] = null;
            $daOnPut();
        }
        $daFake['links'][$daCode]['destination'] = (string) $daBody['destination_url'];
        return $daJson(200, ['status' => 'success', 'data' => $daRow($daFake['links'][$daCode])]);
    }

    return $daJson(404, ['status' => 'error', 'error' => ['code' => 404, 'message' => 'The requested endpoint does not exist.', 'field' => null]]);
}

/**
 * 🎭 The transport fn_url_reputation.php calls instead of Google.
 *
 * @param array $daRequest
 * @param int   $daTimeout
 * @return array
 */
function daRiskTransport(array $daRequest, int $daTimeout): array
{
    $GLOBALS['daRisk']['requests']++;
    if ($GLOBALS['daRisk']['down'] === true) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'errno' => 28, 'sent' => true];
    }
    $daUri = '';
    if (preg_match('/[?&]uri=([^&]*)/', (string) $daRequest['url'], $daMatch) === 1) {
        $daUri = rawurldecode($daMatch[1]);
    }
    if ($GLOBALS['daRisk']['keyRefused'] === true) {
        return ['ok' => true, 'status' => 403, 'body' => '{"error": {"code": 403, "status": "PERMISSION_DENIED"}}', 'errno' => 0, 'sent' => true];
    }
    if (in_array($daUri, $GLOBALS['daRisk']['bad'], true)) {
        return ['ok' => true, 'status' => 400, 'body' => '{"error": {"code": 400, "status": "INVALID_ARGUMENT"}}', 'errno' => 0, 'sent' => true];
    }
    if (in_array($daUri, $GLOBALS['daRisk']['listed'], true)) {
        return ['ok' => true, 'status' => 200, 'body' => (string) json_encode(['threat' => ['threatTypes' => ['SOCIAL_ENGINEERING'], 'expireTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 600)]]), 'errno' => 0, 'sent' => true];
    }
    return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
}

/**
 * ⚙️ The options every flow is given: the two stand-ins.
 *
 * @param array<string, mixed> $daExtra
 * @return array<string, mixed>
 */
function daOptions(array $daExtra = []): array
{
    return array_replace_recursive([
        'go2mylink'  => [
            'settings'  => [
                'apiBaseUrl'    => 'https://go2my.test/api/v1',
                'apiKey'        => 'g2ml_ItTestAb_' . str_repeat('k', 43),
                'keyUnreadable' => false,
                'timeout'       => 2,
                'shortLinkBase' => 'https://QRmy.Link',
                'problem'       => '',
            ],
            'transport' => 'daGo2Transport',
            'logger'    => static function (string $daLine): void {
                $GLOBALS['daLogged'][] = $daLine;
            },
        ],
        'linkSafety' => [
            'settings'  => ['providers' => ['webrisk' => ['key' => 'AIzaItTestKey' . str_repeat('r', 26), 'unreadable' => false]], 'timeout' => 2, 'listProblem' => ''],
            'transport' => 'daRiskTransport',
            'logger'    => static function (string $daLine): void {
                $GLOBALS['daLogged'][] = $daLine;
            },
        ],
        'siteCopy'    => 'live',
        'commandLine' => true,
    ], $daExtra);
}
$GLOBALS['daLogged'] = [];

$daArguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD mode: render one REAL page (scenario J)
// php <this file> --render <db> <base64 json {page, userID, token, method, get, post, reauth, csrf, ip}>
// ==============================================================================
if (isset($daArguments[0]) && $daArguments[0] === '--render') {
    if (!isset($daArguments[1], $daArguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $daArguments[1]) !== 1) {
        exit(9);
    }
    $daRequest = json_decode((string) base64_decode($daArguments[2], true), true);
    if (!in_array($daRequest['page'], ['report', 'unavailable', 'admin/abuse'], true)) {
        exit(9);
    }
    daDefineDatabase($daArguments[1]);
    $_SERVER['HTTP_HOST']       = 'cuercode.test';
    $_SERVER['REQUEST_METHOD']  = $daRequest['method'];
    $_SERVER['REQUEST_URI']     = '/' . $daRequest['page'] . '/';
    $_SERVER['SCRIPT_NAME']     = '/' . $daRequest['page'] . '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $daSiteRoot . 'public_html/' . $daRequest['page'] . '/index.php';
    $_SERVER['REMOTE_ADDR']     = $daRequest['ip'];
    $_SERVER['HTTP_USER_AGENT'] = 'integration-test';
    require_once $daSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('session.save_path', sys_get_temp_dir());
    session_id('cuercode' . bin2hex(random_bytes(8)));
    session_start();
    if ($daRequest['token'] !== '') {
        $_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $daRequest['token'];
    }
    $_SESSION[CUERCODE_CSRF_SESSION_KEY]   = $daRequest['csrf'];
    $_SESSION[CUERCODE_CSRF_TIMESTAMP_KEY] = time();
    if ($daRequest['reauth'] === true) {
        $_SESSION['cuercode_admin_reauth'] = ['userID' => (int) $daRequest['userID'], 'sessionHash' => hash('sha256', (string) $daRequest['token']), 'confirmedAt' => time(), 'lastUsedAt' => time()];
    }
    $_GET  = $daRequest['get'];
    $_POST = $daRequest['post'];
    register_shutdown_function(static function (): void {
        $daFlash = [];
        if (isset($_SESSION['cuercode_admin_flash'])) {
            $daFlash = $_SESSION['cuercode_admin_flash'];
        }
        echo PHP_EOL . '@@STATE@@' . json_encode(['flash' => $daFlash, 'status' => http_response_code()]) . PHP_EOL;
    });
    require $daSiteRoot . 'public_html' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $daRequest['page']) . DIRECTORY_SEPARATOR . 'index.php';
    exit(0);
}

// ==============================================================================
// 🛡️ Safety, then a fresh database
// ==============================================================================
$daDbName = daEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $daDbName) !== 1) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (daEnv('HOST') === '' || daEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$daPort = daEnv('PORT');
if ($daPort === '') {
    $daPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$daServer   = null;
$daDeadline = microtime(true) + 120;
$daLastErr  = '';
while ($daServer === null && microtime(true) < $daDeadline) {
    try {
        $daServer = new \mysqli(daEnv('HOST'), daEnv('USER'), daEnv('PASS'), '', (int) $daPort);
    } catch (\Throwable $daError) {
        $daLastErr = $daError->getMessage();
        usleep(500000);
    }
}
if ($daServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $daLastErr . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $daServer->server_info . PHP_EOL;

$daServer->query('DROP DATABASE IF EXISTS `' . $daDbName . '`');
$daServer->query('CREATE DATABASE `' . $daDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$daServer->select_db($daDbName);
foreach (['install.sql', 'seed_data.sql'] as $daSqlFile) {
    $daServer->multi_query((string) file_get_contents($daSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $daSqlFile));
    do {
        $daStored = $daServer->store_result();
        if ($daStored instanceof \mysqli_result) {
            $daStored->free();
        }
    } while ($daServer->more_results() && $daServer->next_result());
}
$daServer->close();

$daErrorLog = tempnam(sys_get_temp_dir(), 'cuercode_it_da_');
ini_set('log_errors', '1');
ini_set('error_log', $daErrorLog);

daDefineDatabase($daDbName);
require_once $daSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $daSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $daSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
require_once $daSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
require_once $daSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
restore_error_handler();
ini_set('display_errors', 'stderr');
set_exception_handler(static function (\Throwable $daError): void {
    fwrite(STDERR, 'Integration check crashed: ' . get_class($daError) . ': ' . $daError->getMessage() . ' at ' . $daError->getFile() . ':' . $daError->getLine() . PHP_EOL);
    exit(1);
});
$_SERVER['REMOTE_ADDR']     = '203.0.113.61';
$_SERVER['HTTP_USER_AGENT'] = 'integration-check';

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$GLOBALS['daFailures'] = 0;
$GLOBALS['daChecks']   = 0;

/**
 * ✅ One check.
 *
 * @param bool   $daPassed
 * @param string $daWhat
 * @return void
 */
function daCheck(bool $daPassed, string $daWhat): void
{
    $GLOBALS['daChecks']++;
    if (!$daPassed) {
        $GLOBALS['daFailures']++;
        echo '    FAIL ' . $daWhat . PHP_EOL;
        return;
    }
    echo '    ok   ' . $daWhat . PHP_EOL;
}

/**
 * 🗄️ Rows from a query.
 *
 * @param string $daSql
 * @param string $daTypes
 * @param array  $daParams
 * @return array<int, array<string, mixed>>
 */
function daRows(string $daSql, string $daTypes = '', array $daParams = []): array
{
    $daStmt = dbQuery($daSql, $daTypes, $daParams);
    $daOut  = $daStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $daStmt->close();
    return $daOut;
}

/**
 * 🗄️ Run a statement.
 *
 * @param string $daSql
 * @param string $daTypes
 * @param array  $daParams
 * @return void
 */
function daExec(string $daSql, string $daTypes = '', array $daParams = []): void
{
    $daStmt = dbQuery($daSql, $daTypes, $daParams);
    $daStmt->close();
}

/**
 * 👤 A new account; returns its number.
 *
 * @param string $daName
 * @param int    $daRole
 * @return int
 */
function daUser(string $daName, int $daRole = 3): int
{
    $daEmail = 'da-' . $daName . '@da.cuercode.invalid';
    daExec('INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, ?, ?, ?, ?)', 'ssssis', [$daEmail, password_hash('Da-pass-' . $daName, PASSWORD_DEFAULT), 'active', '2026-11-01 09:00:00', $daRole, 'DA ' . $daName]);
    return (int) daRows('SELECT `userID` FROM `tblUsers` WHERE `email` = ?', 's', [$daEmail])[0]['userID'];
}

/**
 * 🔢 A setting, straight into the table (and the request cache forgotten).
 *
 * @param string $daKey
 * @param string $daValue
 * @return void
 */
function daSetting(string $daKey, string $daValue): void
{
    daExec('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ?', 'ss', [$daValue, $daKey]);
    clearConfigCache();
}

/**
 * 🔎 One code's takedown columns.
 *
 * @param int $daId
 * @return array<string, mixed>
 */
function daCode(int $daId): array
{
    return daRows('SELECT `redirectID`, `redirectUUID`, `shortCode`, `syncState`, `destinationURL`, `isActive`, `suspendedAt`, `suspendedByUserID`, `suspensionNote`, `suspensionAppliedAt`, `safetyVerdict`, `safetyCheckedAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$daId])[0];
}

/**
 * 🌐 Where the stand-in Go2My.Link points a code now.
 *
 * @param array $daRow
 * @return string
 */
function daRemote(array $daRow): string
{
    $daKey = strtolower((string) $daRow['shortCode']);
    if (!isset($GLOBALS['daGo2']['links'][$daKey])) {
        return '';
    }
    return (string) $GLOBALS['daGo2']['links'][$daKey]['destination'];
}

/**
 * 📬 Emails queued to an address since a queue id.
 *
 * @param string $daTo
 * @param int    $daAfter
 * @return array<int, array<string, mixed>>
 */
function daEmails(string $daTo, int $daAfter): array
{
    return daRows('SELECT `emailID`, `subject`, `paramsJSON` FROM `tblEmailQueue` WHERE `toAddress` = ? AND `emailID` > ? ORDER BY `emailID`', 'si', [$daTo, $daAfter]);
}

/**
 * 📬 The newest email queue id (0 when none).
 *
 * @return int
 */
function daLastEmailId(): int
{
    $daRow = daRows('SELECT COALESCE(MAX(`emailID`), 0) AS `last` FROM `tblEmailQueue`');
    return (int) $daRow[0]['last'];
}

echo 'Connected. Nothing is sent to Google, Go2My.Link or anywhere else.' . PHP_EOL;

// ==============================================================================
// A. Set-up
// ==============================================================================
echo PHP_EOL . 'A. Set-up' . PHP_EOL;
$daUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
daCheck($daUpgrade['status'] === 'ok', 'every database upgrade applied, 0008 included (' . (string) $daUpgrade['status'] . ')');
dynamicQrUpgrade0008Ready(true);
daCheck(dynamicQrUpgrade0008Ready() === true && urlReputationHitsTableReady() === true, 'upgrade 0008: the takedown and safety columns and tblLinkSafetyHits exist');
daSetting('site_url', 'https://cuercode.net');
daSetting('dynamic_redirect_base_url', 'https://QRmy.Link');
// 🔗 #186 Low 3: upgrade 0012 added three entries to the list 0009 seeded.
daCheck((string) daRows("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'dynamic_refused_link_hosts'")[0]['settingValue'] === CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS, 'upgrade 0012: the saved refused list is the 0009 seed plus j.mp, facebook.com/l.php and google.*/url (the same as the code\'s starting list)');
// 👁️ #183: /report/ is hidden until dynamic codes have ever been switched on.
daCheck(abuseReportPageAvailable(true) === false, 'with dynamic codes never switched on and no code made, the report page is hidden');
daSetting('dynamic_qr_enabled', '1');
daCheck(abuseReportPageAvailable(true) === true, '...and shown once dynamic codes are switched on');
daSetting('email_enabled', '1');

$daAmy   = daUser('amy');
$daBob   = daUser('bob');
$daAdmin = daUser('admin', 1);
// 🎚️ Bob makes many codes in this script: his own raised number (0031, 0045).
daExec("INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (?, 'dynamic_codes', 50, 'integration test')", 'i', [$daBob]);
featuresCacheStore('clear', 'limit_override:' . $daBob . ':dynamic_codes');

// ==============================================================================
// B. The link-safety check at create (#168)
// ==============================================================================
echo PHP_EOL . 'B. The link-safety check when a code is made' . PHP_EOL;
$GLOBALS['daRisk']['listed'] = ['https://evil.example/login'];
$GLOBALS['daGo2']['requests'] = [];
$daOut = createDynamicRedirectForOwner($daAmy, 'https://evil.example/login', daOptions());
daCheck(!$daOut['ok'] && $daOut['httpCode'] === 422 && $daOut['errorCode'] === 'DESTINATION_UNSAFE' && str_contains($daOut['message'], 'Google Web Risk'), 'a destination Web Risk lists: 422 DESTINATION_UNSAFE, naming the service');
daCheck(daRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$daAmy])[0]['c'] === 0 && $GLOBALS['daGo2']['requests'] === [], '...nothing saved here, nothing sent to Go2My.Link, no place taken');
$daHits = daRows('SELECT `destinationURL`, `provider`, `threatTypes`, `occasion`, `redirectID`, `userID`, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), `expiresAt`) AS `left` FROM `tblLinkSafetyHits`');
daCheck(count($daHits) === 1 && $daHits[0]['destinationURL'] === 'https://evil.example/login' && $daHits[0]['provider'] === 'webrisk' && $daHits[0]['threatTypes'] === 'SOCIAL_ENGINEERING' && $daHits[0]['occasion'] === 'create' && (int) $daHits[0]['userID'] === $daAmy && $daHits[0]['redirectID'] === null && (int) $daHits[0]['left'] > 500, '...recorded in tblLinkSafetyHits: the address, Web Risk, the list, "create", Amy, kept until Google\'s expiry');

$GLOBALS['daRisk']['requests'] = 0;
$daOut = createDynamicRedirectForOwner($daAmy, 'https://evil.example/login', daOptions());
daCheck(!$daOut['ok'] && $daOut['errorCode'] === 'DESTINATION_UNSAFE' && $GLOBALS['daRisk']['requests'] === 0, 'the same address again: refused from the record, WITHOUT asking Google again (its caching rule)');

// ⏳ #183 Low 7 (M3): Google's "must not cache past this time" - an expired hit is never used.
daExec("INSERT INTO `tblLinkSafetyHits` (`urlHash`, `destinationURL`, `provider`, `threatTypes`, `occasion`, `expiresAt`) VALUES (?, ?, 'webrisk', 'MALWARE', 'create', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND))", 'ss', [hash('sha256', 'https://example.com/was-listed'), 'https://example.com/was-listed']);
$GLOBALS['daRisk']['requests'] = 0;
daCheck(urlReputationCachedHit('https://example.com/was-listed') === null, 'Low 7: a hit whose expiry has passed is not used as an answer (Google\'s caching rule)');
$daOut = createDynamicRedirectForOwner($daAmy, 'https://example.com/was-listed', daOptions());
daCheck($daOut['ok'] && $GLOBALS['daRisk']['requests'] === 1, '...so Google is asked again, and the address (no longer listed) is accepted');
daExec("UPDATE `tblLinkSafetyHits` SET `expiresAt` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE `destinationURL` = 'https://example.com/was-listed'");
daCheck(is_array(urlReputationCachedHit('https://example.com/was-listed')), '...while an unexpired one is (the same row, given a later expiry)');
daExec("DELETE FROM `tblLinkSafetyHits` WHERE `destinationURL` = 'https://example.com/was-listed'");

$daOut = createDynamicRedirectForOwner($daAmy, 'https://example.com/menu', daOptions());
$daMenu = (int) $daOut['row']['redirectID'];
$daRow  = daCode($daMenu);
daCheck($daOut['ok'] && $daRow['syncState'] === 'active' && $daRow['safetyVerdict'] === 'safe' && $daRow['safetyCheckedAt'] !== null, 'a safe destination: made, "safe" and the time kept on the row');

$GLOBALS['daRisk']['down'] = true;
$GLOBALS['daLogged']       = [];
$daOut = createDynamicRedirectForOwner($daAmy, 'https://example.com/while-down', daOptions(['linkSafety' => ['logDue' => 'humanCheckStateLogDue']]));
$daDown = (int) $daOut['row']['redirectID'];
daCheck($daOut['ok'] && (int) $daOut['httpCode'] === 202 && daCode($daDown)['syncState'] === 'unlinked', '#185 (decisions 0052, 0053): Web Risk does not answer: an untrusted member\'s code WAITS for its check (202, nothing made on Go2My.Link) - it is no longer let through unchecked');
$daLogLines = count($GLOBALS['daLogged']);
createDynamicRedirectForOwner($daBob, 'https://example.com/bob-while-down', daOptions(['linkSafety' => ['logDue' => 'humanCheckStateLogDue']]));
daCheck($daLogLines === 1 && count($GLOBALS['daLogged']) === 1 && str_contains($GLOBALS['daLogged'][0], 'did not answer in time'), '...logged once in plain words; the second time within 10 minutes is not logged again (bounded, through tblHumanCheckState)');
$GLOBALS['daRisk']['down'] = false;

// 🔗 Decision 0049 (#183 Low 2): other companies' short links, from the
//    admin's list (seeded by upgrade 0009).
$GLOBALS['daGo2']['requests'] = [];
$GLOBALS['daRisk']['requests'] = 0;
foreach (['https://bit.ly/3xYz', 'https://WWW.BIT.LY./3xYz', 'https://www.google.com/url?q=https://evil.example', 'https://www.google.co.uk/url?q=https://evil.example', 'https://j.mp/abc', 'https://facebook.com/l.php?u=x'] as $daShortLink) {
    $daOut = createDynamicRedirectForOwner($daAmy, $daShortLink, daOptions());
    daCheck(!$daOut['ok'] && $daOut['httpCode'] === 400 && $daOut['errorCode'] === 'INVALID_DESTINATION' && str_contains($daOut['message'], 'short link'), 'decision 0049: refused as another service\'s short link: ' . $daShortLink);
}
daCheck($GLOBALS['daGo2']['requests'] === [] && $GLOBALS['daRisk']['requests'] === 0, '...before anything is sent to Google or Go2My.Link');
daSetting('dynamic_refused_link_hosts', 'links.example.net, bit.ly');
$daOut = createDynamicRedirectForOwner($daAmy, 'https://go.links.example.net/x', daOptions());
daCheck(!$daOut['ok'] && $daOut['errorCode'] === 'INVALID_DESTINATION', 'a name a Global Admin adds to the list is refused too (with every name under it)');
daSetting('dynamic_refused_link_hosts', 'not a list!');
$daOut = createDynamicRedirectForOwner($daAmy, 'https://t.co/abc', daOptions());
daCheck(!$daOut['ok'] && $daOut['errorCode'] === 'INVALID_DESTINATION', 'a saved list that cannot be read means the starting list, so a typo never switches the refusal off');
daSetting('dynamic_refused_link_hosts', CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS);

// 🚫 #183 Mediums 3 and 4: no working check, or an address Google refuses, is never let through.
// 🧮 #209 L5: a member AT their limit is now refused before any check, so
//    these four cases use Nora, a member with room.
$daNora = daUser('nora');
$daAmyCodes = static function () use ($daNora): int {
    return (int) daRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$daNora])[0]['c'];
};
$daAmyBefore = $daAmyCodes();
$GLOBALS['daRisk']['requests'] = 0;
$GLOBALS['daGo2']['requests']  = [];
foreach (['no key saved' => ['key' => '', 'unreadable' => false], 'a key that cannot be read' => ['key' => '', 'unreadable' => true]] as $daNoCheckCase => $daNoCheckKey) {
    $daOut = createDynamicRedirectForOwner($daNora, 'https://example.com/no-check', daOptions(['linkSafety' => ['settings' => ['providers' => ['webrisk' => $daNoCheckKey]]]]));
    daCheck(!$daOut['ok'] && $daOut['httpCode'] === 503 && $daOut['errorCode'] === 'LINK_SAFETY_UNAVAILABLE', $daNoCheckCase . ': the code is REFUSED (503 LINK_SAFETY_UNAVAILABLE; decision 0029 rules out running with no check)');
}
$GLOBALS['daRisk']['keyRefused'] = true;
$daOut = createDynamicRedirectForOwner($daNora, 'https://example.com/no-check', daOptions());
$GLOBALS['daRisk']['keyRefused'] = false;
daCheck(!$daOut['ok'] && $daOut['httpCode'] === 503 && $daOut['errorCode'] === 'LINK_SAFETY_UNAVAILABLE', 'a key Google refuses (billing stopped, API off): refused too, never let through');
$GLOBALS['daRisk']['bad'] = ['https://example.com/odd-address'];
$daOut = createDynamicRedirectForOwner($daNora, 'https://example.com/odd-address', daOptions());
daCheck(!$daOut['ok'] && $daOut['httpCode'] === 422 && $daOut['errorCode'] === 'DESTINATION_NOT_CHECKABLE', 'an address Google answers 400 for: refused (422 DESTINATION_NOT_CHECKABLE), never "unchecked" for ever');
daCheck($daAmyCodes() === $daAmyBefore && $GLOBALS['daGo2']['requests'] === [] && $GLOBALS['daRisk']['requests'] === 2, '...none of these four saved a code or reached Go2My.Link; only the two with a key asked Google');

// ==============================================================================
// C. The check at a change
// ==============================================================================
echo PHP_EOL . 'C. The link-safety check when a destination changes' . PHP_EOL;
$daRow = daCode($daMenu);
$GLOBALS['daGo2']['requests'] = [];
$daOut = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['destination_url' => 'https://evil.example/login'], daOptions());
daCheck(!$daOut['ok'] && $daOut['httpCode'] === 422 && $daOut['errorCode'] === 'DESTINATION_UNSAFE' && $GLOBALS['daGo2']['requests'] === [] && daCode($daMenu)['destinationURL'] === 'https://example.com/menu', 'changing to a listed address: 422, nothing sent to Go2My.Link, nothing changed here');
$daOut = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['active' => false], daOptions());
daCheck($daOut['ok'] && daRemote($daRow) === 'https://cuercode.net/unavailable/?code=' . $daRow['shortCode'], 'switched off: Go2My.Link points at the neutral page');
$GLOBALS['daRisk']['listed'][] = 'https://example.com/menu';
$GLOBALS['daGo2']['requests'] = [];
$daOut = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['active' => true], daOptions());
daCheck(!$daOut['ok'] && $daOut['errorCode'] === 'DESTINATION_UNSAFE' && $GLOBALS['daGo2']['requests'] === [] && (int) daCode($daMenu)['isActive'] === 0, 'switching back on when the saved destination is now listed: refused, it stays off');
$GLOBALS['daRisk']['listed'] = ['https://evil.example/login'];
daExec('DELETE FROM `tblLinkSafetyHits` WHERE `destinationURL` = ?', 's', ['https://example.com/menu']);
$daOut = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['active' => true, 'destination_url' => 'https://example.com/menu-2'], daOptions());
daCheck($daOut['ok'] && daRemote($daRow) === 'https://example.com/menu-2' && daCode($daMenu)['safetyVerdict'] === 'safe', 'a safe new destination: changed, Go2My.Link points at it, "safe" kept');
$GLOBALS['daGo2']['requests'] = [];
$daOut = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['destination_url' => 'https://example.com/odd-address'], daOptions());
daCheck(!$daOut['ok'] && $daOut['errorCode'] === 'DESTINATION_NOT_CHECKABLE' && $GLOBALS['daGo2']['requests'] === [] && daCode($daMenu)['destinationURL'] === 'https://example.com/menu-2', '#183: changing to an address Google refuses: 422, nothing sent, nothing changed');
$daOut = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['destination_url' => 'https://example.com/menu-3'], daOptions(['linkSafety' => ['settings' => ['providers' => ['webrisk' => ['key' => '', 'unreadable' => false]]]]]));
daCheck(!$daOut['ok'] && $daOut['errorCode'] === 'LINK_SAFETY_UNAVAILABLE' && $GLOBALS['daGo2']['requests'] === [] && daCode($daMenu)['destinationURL'] === 'https://example.com/menu-2', '#183: changing with no key saved: 503, nothing sent, nothing changed');

// ==============================================================================
// D. The daily re-check
// ==============================================================================
echo PHP_EOL . 'D. The daily re-check suspends a code whose destination is now listed' . PHP_EOL;
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)');
$GLOBALS['daRisk']['listed'][] = 'https://example.com/menu-2';
$GLOBALS['daRisk']['requests'] = 0;
$GLOBALS['daGo2']['requests']  = [];

$daNoCopy = dynamicQrRecheckSafety(daOptions(['siteCopy' => 'unknown']));
daCheck($daNoCopy['ok'] && $daNoCopy['skipped'] === 'copy_unknown' && $daNoCopy['left'] >= 2 && $GLOBALS['daRisk']['requests'] === 0 && $GLOBALS['daGo2']['requests'] === [], 'a cron run that does not declare its site copy: nothing sent to Google or Go2My.Link (#181), and it says how many are due');
daCheck(str_contains(implode(' ', dynamicQrRecheckLines($daNoCopy)), 'CUERCODE_SITE_COPY'), '...and tells the owner how to fix the cron line');
$daNoKey = dynamicQrRecheckSafety(daOptions(['linkSafety' => ['settings' => ['providers' => ['webrisk' => ['key' => '', 'unreadable' => false]]]]]));
daCheck($daNoKey['ok'] && $daNoKey['skipped'] === 'not_configured' && $GLOBALS['daRisk']['requests'] === 0, 'no key: not run, nothing sent, and it says so');

$daMailbox  = 'abuse@cuercode.net';
$daAmyEmail = 'da-amy@da.cuercode.invalid';
$daBefore   = daLastEmailId();
$daRecheck  = dynamicQrRecheckSafety(daOptions());
$daRow      = daCode($daMenu);
daCheck($daRecheck['ok'] && $daRecheck['checked'] >= 2 && $daRecheck['unsafe'] === 1 && $daRecheck['suspended'] === 1 && $daRecheck['left'] === 0, 'the re-check asked about every due code: one is listed now, and was suspended (' . json_encode($daRecheck) . ')');
daCheck($daRow['suspendedAt'] !== null && $daRow['suspendedByUserID'] === null && str_contains((string) $daRow['suspensionNote'], 'Google Web Risk') && $daRow['safetyVerdict'] === 'unsafe', '...suspended here: when, "automatically" (no admin), why');
daCheck($daRow['suspensionAppliedAt'] !== null && daRemote($daRow) === 'https://cuercode.net/unavailable/?code=' . $daRow['shortCode'], '...and Go2My.Link now points it at the neutral page (confirmed, so suspensionAppliedAt is filled)');
$daAudit = daRows("SELECT `actorType`, `actorUserID`, `actorLabel`, `entityType`, `entityKey`, `outcome`, `reason` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.suspend'");
daCheck(count($daAudit) === 1 && $daAudit[0]['actorType'] === 'system' && $daAudit[0]['actorUserID'] === null && str_contains((string) $daAudit[0]['actorLabel'], 'link-safety') && $daAudit[0]['entityKey'] === $daRow['redirectUUID'] && $daAudit[0]['outcome'] === 'success', '...recorded in the admin change log as done by the system (link-safety check)');
$daOwnerMail = daEmails($daAmyEmail, $daBefore);
$daAbuseMail = daEmails($daMailbox, $daBefore);
daCheck(count($daOwnerMail) === 1 && str_contains((string) $daOwnerMail[0]['subject'], 'suspended') && str_contains((string) $daOwnerMail[0]['paramsJSON'], 'Google Web Risk'), '...the owner is emailed, with the reason');
daCheck(count($daAbuseMail) === 1 && !str_contains((string) $daAbuseMail[0]['paramsJSON'], 'menu-2') && str_contains($daShown = renderEmailTemplate('dynamic_qr_notice', json_decode((string) $daAbuseMail[0]['paramsJSON'], true))[1], 'https[:]//example[.]com/menu-2') && !str_contains($daShown, 'https://example.com/menu-2'), '...the abuse mailbox is emailed, with the destination written so it is not a link; the waiting email itself does not hold it (#225)');
$daBlocked = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['destination_url' => 'https://example.com/fine'], daOptions());
daCheck(!$daBlocked['ok'] && $daBlocked['errorCode'] === 'REDIRECT_SUSPENDED', 'the owner cannot change it now (409 REDIRECT_SUSPENDED)');
$daBlocked = dynamicQrChangeForOwner($daAmy, (string) $daRow['redirectUUID'], ['active' => false], daOptions());
daCheck(!$daBlocked['ok'] && $daBlocked['errorCode'] === 'REDIRECT_SUSPENDED', '...nor switch it off and on around the takedown');
$daAgain = dynamicQrRecheckSafety(daOptions());
daCheck($daAgain['ok'] && $daAgain['checked'] === 0, 'run again the same day: nothing is due (every code was checked in the last 20 hours)');

// ⛔ The provider down: the run stops early instead of waiting on every code.
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)');
for ($daI = 0; $daI < 4; $daI++) {
    createDynamicRedirectForOwner($daBob, 'https://example.com/bob-' . $daI, daOptions());
}
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)');
$GLOBALS['daRisk']['down']     = true;
$GLOBALS['daRisk']['requests'] = 0;
$daStopped = dynamicQrRecheckSafety(daOptions());
daCheck($daStopped['ok'] && $daStopped['stoppedEarly'] === true && $daStopped['unchecked'] === 3 && $GLOBALS['daRisk']['requests'] === 3 && $daStopped['left'] > 0, 'Web Risk does not answer: the run stops after 3 in a row, and says how many are still due');
$GLOBALS['daRisk']['down'] = false;
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = UTC_TIMESTAMP()');

// 🔁 #183 Medium 5: "every code in use is checked every day" is true past one batch.
daExec("UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE `suspendedAt` IS NULL AND `syncState` = 'active' AND `isActive` = 1");
$daDueNow = (int) daRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `suspendedAt` IS NULL AND `syncState` = 'active' AND `isActive` = 1 AND `disabledReason` IS NULL")[0]['c'];
$daAll = dynamicQrRecheckAllDue(daOptions(['batch' => 2]));
daCheck($daDueNow >= 5 && $daAll['ok'] && $daAll['checked'] === $daDueNow && $daAll['left'] === 0 && $daAll['timeUp'] === false && $daAll['batches'] >= 3, 'with batches of 2, ONE daily run still checks every one of the ' . $daDueNow . ' codes in use (' . json_encode($daAll) . ')');
daExec("UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE `suspendedAt` IS NULL AND `syncState` = 'active' AND `isActive` = 1");
$daTimeUp = dynamicQrRecheckAllDue(daOptions(['batch' => 2, 'timeLimitSeconds' => 0]));
daCheck($daTimeUp['ok'] && $daTimeUp['checked'] === 2 && $daTimeUp['left'] === $daDueNow - 2 && $daTimeUp['timeUp'] === true && str_contains(implode(' ', dynamicQrRecheckLines($daTimeUp)), 'time limit'), '...and when its time limit is reached it stops and SAYS how many are still due');
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = UTC_TIMESTAMP()');

// 🧾 #183 Medium 4: three codes whose address Google refuses come first in the
//    queue; they no longer stop the run, so the listed code behind them is reached.
$daBadIds = [];
for ($daI = 0; $daI < 3; $daI++) {
    $daBadIds[] = (int) createDynamicRedirectForOwner($daBob, 'https://example.com/bob-odd-' . $daI, daOptions())['row']['redirectID'];
    $GLOBALS['daRisk']['bad'][] = 'https://example.com/bob-odd-' . $daI;
}
$daBehind = (int) createDynamicRedirectForOwner($daBob, 'https://bob-behind.example/', daOptions())['row']['redirectID'];
$GLOBALS['daRisk']['listed'][] = 'https://bob-behind.example/';
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY) WHERE `redirectID` IN (?, ?, ?)', 'iii', $daBadIds);
daExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE `redirectID` = ?', 'i', [$daBehind]);
$daOdd = dynamicQrRecheckSafety(daOptions(['notify' => false]));
daCheck($daOdd['ok'] && $daOdd['stoppedEarly'] === false && $daOdd['notCheckable'] === 3 && $daOdd['suspended'] === 1 && daCode($daBehind)['suspendedAt'] !== null, 'three refused addresses first: the run does NOT stop, and the listed code behind them is suspended (' . json_encode($daOdd) . ')');
daCheck(str_contains(implode(' ', dynamicQrRecheckLines($daOdd)), 'refused as not a valid address'), '...and the run says how many could not be checked, and why');
$GLOBALS['daRisk']['bad'] = [];

// ==============================================================================
// E. A takedown Go2My.Link could not take is sent again
// ==============================================================================
echo PHP_EOL . 'E. A takedown Go2My.Link could not take is sent again by the cron step' . PHP_EOL;
$daOut  = createDynamicRedirectForOwner($daBob, 'https://bob-e.example/', daOptions());
$daCodeE = (int) $daOut['row']['redirectID'];
$GLOBALS['daGo2']['modes'] = ['putDown'];
$daSuspendE = dynamicQrSuspend($daCodeE, ['type' => 'system', 'label' => 'link-safety check'], 'Test: Go2My.Link down at the time', daOptions(['source' => 'link_safety', 'notify' => false]));
$daRowE = daCode($daCodeE);
daCheck($daSuspendE['ok'] && $daSuspendE['applied'] === 'failed' && $daRowE['suspendedAt'] !== null && $daRowE['suspensionAppliedAt'] === null && daRemote($daRowE) === 'https://bob-e.example/', 'Go2My.Link unreachable: suspended HERE at once (the owner can change nothing), Go2My.Link not told yet, so it waits');
$GLOBALS['daGo2']['modes'] = [];
$GLOBALS['daGo2']['requests'] = [];
$daPending = dynamicQrApplyPendingSuspensions(daOptions(['siteCopy' => 'unknown']));
daCheck($daPending['ok'] && $daPending['skipped'] === 'copy_unknown' && $daPending['waiting'] === 1 && $GLOBALS['daGo2']['requests'] === [], 'the cron step without a declared site copy: nothing sent (#181), 1 waiting, and it says so');
$daPending = dynamicQrApplyPendingSuspensions(daOptions());
$daRowE = daCode($daCodeE);
daCheck($daPending['ok'] && $daPending['applied'] === 1 && $daRowE['suspensionAppliedAt'] !== null && daRemote($daRowE) === 'https://cuercode.net/unavailable/?code=' . $daRowE['shortCode'], 'the cron step with the copy declared: sent again, confirmed, Go2My.Link now on the neutral page');
$daPending = dynamicQrApplyPendingSuspensions(daOptions());
daCheck($daPending['ok'] && $daPending['looked'] === 0, '...and nothing is left waiting');

// ==============================================================================
// F. An owner's change in flight when the code is suspended (rule 12)
// ==============================================================================
echo PHP_EOL . 'F. An owner\'s change that lands after the takedown' . PHP_EOL;
$daOut  = createDynamicRedirectForOwner($daBob, 'https://bob-f.example/', daOptions());
$daCodeF = (int) $daOut['row']['redirectID'];
$daRowF  = daCode($daCodeF);
// 🏃 While Bob's change is on its way to Go2My.Link, the code is suspended
//    here (its own Go2My.Link step left for later: the owner's lock is
//    busy). Bob's change then lands on Go2My.Link AFTER the takedown.
$GLOBALS['daGo2']['onPut'] = static function () use ($daCodeF): void {
    dynamicQrSuspend($daCodeF, ['type' => 'system', 'label' => 'abuse reports'], 'Test: suspended while the owner\'s change was in flight', daOptions(['source' => 'reports', 'applyNow' => false, 'notify' => false]));
};
$daOut = dynamicQrChangeForOwner($daBob, (string) $daRowF['redirectUUID'], ['destination_url' => 'https://example.com/bob-f-new'], daOptions());
$daRowF = daCode($daCodeF);
daCheck(!$daOut['ok'] && $daOut['httpCode'] === 409 && $daOut['errorCode'] === 'REDIRECT_SUSPENDED', 'the owner\'s change is refused (409 REDIRECT_SUSPENDED), not reported as done');
daCheck($daRowF['destinationURL'] === 'https://bob-f.example/' && $daRowF['suspendedAt'] !== null, '...nothing of it was saved here; the code stays suspended');
daCheck(daRemote($daRowF) === 'https://cuercode.net/unavailable/?code=' . $daRowF['shortCode'] && $daRowF['suspensionAppliedAt'] !== null, '...and the takedown was SENT AGAIN, so Go2My.Link ends on the neutral page, not the owner\'s new destination');


// ==============================================================================
// G. Abuse reports and the automatic suspension (#169)
// ==============================================================================
echo PHP_EOL . 'G. Abuse reports: counting different people, and the automatic suspension' . PHP_EOL;
$daCarol = daUser('carol');
daExec("INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (?, 'dynamic_codes', 50, 'integration test')", 'i', [$daCarol]);
featuresCacheStore('clear', 'limit_override:' . $daCarol . ':dynamic_codes');
$daOut   = createDynamicRedirectForOwner($daCarol, 'https://example.com/carol', daOptions());
$daCodeG = (int) $daOut['row']['redirectID'];
$daRowG  = daCode($daCodeG);
$daCarolEmail = 'da-carol@da.cuercode.invalid';
$daReport = static function (string $daIp, bool $daCounted, string $daCode = '', string $daEmail = '') use ($daRowG): array {
    if ($daCode === '') {
        $daCode = (string) $daRowG['shortCode'];
    }
    return abuseReportSubmit(['code' => $daCode, 'category' => 'phishing', 'details' => 'It asks for my bank login.', 'email' => $daEmail], ['ip' => $daIp, 'counted' => $daCounted]);
};
$daBefore = daLastEmailId();
$daG1 = $daReport('198.51.100.7', true, '', 'reporter@example.org');
$daStored = daRows('SELECT `redirectID`, `reporterEmailEncrypted`, `reporterAddressHash`, `reporterNetworkHash`, `countedForSuspension`, `status` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$daG1['reportID']])[0];
daCheck($daG1['stored'] && $daG1['known'] && !$daG1['suspended'] && (int) $daStored['redirectID'] === $daCodeG && $daStored['status'] === 'new' && (int) $daStored['countedForSuspension'] === 1, 'a report is stored against the code, "new", counted (it passed the human check)');
daCheck(!str_contains((string) $daStored['reporterEmailEncrypted'], 'reporter@') && decryptValue((string) $daStored['reporterEmailEncrypted']) === 'reporter@example.org', '...the reporter\'s email is stored encrypted and reads back exactly');
daCheck(strlen((string) $daStored['reporterAddressHash']) === 64 && strlen((string) $daStored['reporterNetworkHash']) === 64 && !str_contains((string) $daStored['reporterAddressHash'] . $daStored['reporterNetworkHash'], '198.51'), '...the address is kept only as two 64-character fingerprints');
daCheck(count(daEmails($daCarolEmail, $daBefore)) === 1 && str_contains((string) daEmails($daCarolEmail, $daBefore)[0]['subject'], 'reported') && !str_contains((string) daEmails($daCarolEmail, $daBefore)[0]['paramsJSON'], 'reporter@example.org') && !str_contains((string) daEmails($daCarolEmail, $daBefore)[0]['paramsJSON'], 'bank login'), 'the owner is told, without who reported it or what they wrote');
$daAbuseG = daEmails('abuse@cuercode.net', $daBefore);
daCheck(count($daAbuseG) === 1 && str_contains((string) $daAbuseG[0]['paramsJSON'], 'reporter@example.org') && str_contains((string) $daAbuseG[0]['paramsJSON'], 'bank login') && !str_contains((string) $daAbuseG[0]['paramsJSON'], 'carol') && str_contains(renderEmailTemplate('dynamic_qr_notice', json_decode((string) $daAbuseG[0]['paramsJSON'], true))[1], 'example[.]com/carol'), 'the abuse mailbox gets the report, the reporter\'s email and the destination (defanged), which the waiting email does not hold');

$daG2 = $daReport('198.51.100.8', true);
$daG3 = $daReport('203.0.113.5', true);
daCheck(!$daG2['suspended'] && !$daG3['suspended'] && daCode($daCodeG)['suspendedAt'] === null, '3 counted reports, but two from the same /24: only 2 networks, so NOT suspended (one person with many addresses counts once)');
$daG4 = $daReport('192.0.2.9', false);
daCheck(!$daG4['suspended'] && daCode($daCodeG)['suspendedAt'] === null, 'a 4th from a new network but WITHOUT the human check: kept, never counted, still not suspended');
daCheck(count(daEmails($daCarolEmail, $daBefore)) === 1 && count(daEmails('abuse@cuercode.net', $daBefore)) === 4, 'the owner was told once only (the first report in the window); the abuse mailbox got every report');
$daG5 = $daReport('2001:db8:5:1::1', true);
$daRowG = daCode($daCodeG);
daCheck($daG5['suspended'] && $daRowG['suspendedAt'] !== null && $daRowG['suspendedByUserID'] === null && str_contains((string) $daRowG['suspensionNote'], '3 reports from different people within 24 hours'), 'a counted report from a 3rd network: suspended automatically (3 people, 3 networks, decision 0034)');
daCheck($daRowG['suspensionAppliedAt'] === null && daRemote($daRowG) === 'https://example.com/carol', '...Go2My.Link is told by the cron job, not by the report (so the answer takes no longer)');
$daAuditG = daRows("SELECT `actorType`, `actorLabel` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.suspend' AND `entityKey` = ?", 's', [(string) $daRowG['redirectUUID']]);
daCheck(count($daAuditG) === 1 && $daAuditG[0]['actorType'] === 'system' && str_contains((string) $daAuditG[0]['actorLabel'], 'abuse reports'), '...in the admin change log as done by the system (abuse reports)');
daCheck(count(daEmails($daCarolEmail, $daBefore)) === 2 && str_contains((string) daEmails($daCarolEmail, $daBefore)[1]['paramsJSON'], 'different people reported it'), '...and the owner is told it was suspended, and why');
dynamicQrApplyPendingSuspensions(daOptions());
daCheck(daRemote(daCode($daCodeG)) === 'https://cuercode.net/unavailable/?code=' . $daRowG['shortCode'] && daCode($daCodeG)['suspensionAppliedAt'] !== null, 'the cron step then points Go2My.Link at the neutral page');
$daG6 = $daReport('2001:db8:6:1::1', true);
daCheck($daG6['stored'] && !$daG6['suspended'], 'a report about a code already suspended is still stored');
$daG7 = $daReport('2001:db8:7:1::1', true, 'Zz9Yy8x');
$daUnknown = daRows('SELECT `redirectID`, `shortCode` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$daG7['reportID']])[0];
daCheck($daG7['stored'] && !$daG7['known'] && $daUnknown['redirectID'] === null && $daUnknown['shortCode'] === 'Zz9Yy8x', 'a report about a code that does not exist is stored too (with the code as given)');

// 🚫 #183 Low 1: while a code is suspended its owner cannot point another code at the same website.
foreach (['https://example.com/carol-again', 'https://www.example.com/carol', 'https://shop.example.com/x'] as $daAgainUrl) {
    $daOut = createDynamicRedirectForOwner($daCarol, $daAgainUrl, daOptions());
    daCheck(!$daOut['ok'] && $daOut['httpCode'] === 422 && $daOut['errorCode'] === 'DESTINATION_ON_SUSPENDED_CODE', 'Low 1: the owner of a suspended code cannot make a new code to the same website: ' . $daAgainUrl);
}
$daOut = createDynamicRedirectForOwner($daCarol, 'https://carol-other.example/menu', daOptions());
daCheck($daOut['ok'], 'Low 1: ...another website is fine');
$daOther = dynamicQrChangeForOwner($daCarol, (string) $daOut['row']['redirectUUID'], ['destination_url' => 'https://example.com/carol'], daOptions());
daCheck(!$daOther['ok'] && $daOther['errorCode'] === 'DESTINATION_ON_SUSPENDED_CODE' && daCode((int) $daOut['row']['redirectID'])['destinationURL'] === 'https://carol-other.example/menu', 'Low 1: ...and another code cannot be pointed at it either (nothing changed)');
$daOut = createDynamicRedirectForOwner($daBob, 'https://example.com/carol-again', daOptions());
daCheck($daOut['ok'], 'Low 1: other people are not affected');

// ==============================================================================
// H. The per-address limit
// ==============================================================================
echo PHP_EOL . 'H. Each address may send only a few reports an hour' . PHP_EOL;
$daH = [];
foreach (['2001:db8:9:1::1', '2001:db8:9:1::2', '2001:db8:9:1::3', '2001:db8:9:1::ffff', '2001:db8:9:2::1'] as $daHIp) {
    $daH[] = abuseReportRateAllowed($daHIp, 3);
}
daCheck($daH === [true, true, true, false, true], 'a limit of 3: three from one /64 pass, a 4th address in the SAME /64 is refused, another /64 passes (' . json_encode($daH) . ')');

// 🌊 #183 Medium 6: one person cannot flood the reports.
daCheck(abuseReportNetworkRateAllowed('198.51.100.99', 5) === true && abuseReportNetworkRateAllowed('198.51.100.99', 2) === false, 'the per-network limit counts the reports stored from the same /24 in the last hour (two from 198.51.100.0/24 so far: a limit of 2 refuses the next)');
daCheck(abuseReportNetworkRateAllowed('2001:db8:5:ffff::1', 1) === false && abuseReportNetworkRateAllowed('2001:db8:99:1::1', 1) === true, '...and an IPv6 address counts as its /48: another /64 in a /48 that already sent one is refused at a limit of 1, a new /48 is not');
// 🧮 #186 Medium 1: the storage cap counts only reports about codes that do
//    not exist here; the email cap counts every report that does not count.
$daJunkBefore = (int) daRows('SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `redirectID` IS NULL AND `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)')[0]['c'];
$daUncountedBefore = (int) daRows('SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE (`countedForSuspension` = 0 OR `redirectID` IS NULL) AND `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)')[0]['c'];
$daCapSettings = ['uncountedPerHour' => $daJunkBefore + 2, 'emailsPerHour' => $daUncountedBefore + 1];
$daBefore = daLastEmailId();
$daFlood = [];
for ($daI = 0; $daI < 4; $daI++) {
    $daFlood[] = abuseReportSubmit(['code' => 'Fl' . $daI . 'Od9x', 'category' => 'scam', 'details' => 'Flood ' . $daI, 'email' => ''], ['ip' => '2001:db8:f' . $daI . ':1::1', 'counted' => false, 'settings' => $daCapSettings]);
}
daCheck($daFlood[0]['stored'] && $daFlood[1]['stored'] && !$daFlood[2]['stored'] && !$daFlood[3]['stored'], 'a site-wide hourly cap on reports about codes that do not exist here (#186: only those): past it they are not stored (' . ($daJunkBefore + 2) . ' an hour in this test)');
$daFloodMail = daEmails('abuse@cuercode.net', $daBefore);
daCheck(count($daFloodMail) === 1 && str_contains((string) $daFloodMail[0]['paramsJSON'], 'Flood 0'), '...and past the email limit (' . ($daUncountedBefore + 1) . ') such reports are not emailed one by one (Low 7: the mailbox limit is tested)');
$daReal = abuseReportSubmit(['code' => (string) daCode($daMenu)['shortCode'], 'category' => 'phishing', 'details' => 'A real one during the flood.', 'email' => ''], ['ip' => '2001:db8:fa:1::1', 'counted' => true, 'settings' => $daCapSettings]);
daCheck($daReal['stored'] && count(daEmails('abuse@cuercode.net', $daBefore)) === 2, '...but a report that passed the human check about a real code is always stored AND emailed, so a flood cannot silence the mailbox');
// 🌊 #186 Medium 1: with the cap full of junk, a report about a REAL code that
//    did NOT pass the human check - no JavaScript, the check switched off
//    (decision 0048), or the provider down - is still stored.
$daMenuCode = (string) daCode($daMenu)['shortCode'];
$daUncountedReal = [];
foreach (['no JavaScript' => ['accepted' => true, 'counted' => false, 'message' => ''], 'the human check switched off' => abuseReportCheckOutcome(humanCheckResult('off', '')), 'the provider down' => abuseReportCheckOutcome(humanCheckResult('unavailable', 'turnstile')), 'published test keys' => abuseReportCheckOutcome(humanCheckResult('passed', 'turnstile'), true)] as $daCase => $daOutcome) {
    $daSent = abuseReportSubmit(['code' => $daMenuCode, 'category' => 'scam', 'details' => 'Uncounted real report: ' . $daCase, 'email' => ''], ['ip' => '2001:db8:fb:' . count($daUncountedReal) . '::1', 'counted' => $daOutcome['counted'], 'settings' => $daCapSettings]);
    $daUncountedReal[] = $daSent['reportID'];
    $daStoredRow = daRows('SELECT `redirectID`, `countedForSuspension`, `status` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [(int) $daSent['reportID']]);
    daCheck($daSent['stored'] && $daSent['known'] && count($daStoredRow) === 1 && (int) $daStoredRow[0]['redirectID'] === $daMenu && (int) $daStoredRow[0]['countedForSuspension'] === 0 && $daStoredRow[0]['status'] === 'new', '#186 Medium 1: with the hourly cap full of junk, a report about a REAL code is still stored (' . $daCase . '), not counted, open for an admin');
}
$daStillJunk = abuseReportSubmit(['code' => 'Fl9Od9xx', 'category' => 'scam', 'details' => 'More junk', 'email' => ''], ['ip' => '2001:db8:fc:1::1', 'counted' => false, 'settings' => $daCapSettings]);
daCheck(!$daStillJunk['stored'], '...while one more report about a code that does not exist is still not stored (the cap holds for junk)');
$daOpenMenu = array_filter((array) abuseReportList(true, 500), static function (array $daOpenRow) use ($daUncountedReal): bool {
    return in_array((int) $daOpenRow['reportID'], array_map('intval', $daUncountedReal), true);
});
daCheck(count($daOpenMenu) === 4, '...and all four are on the admin screen\'s list of open reports');

// ==============================================================================
// I. Lifting a suspension
// ==============================================================================
echo PHP_EOL . 'I. Lifting a suspension (Global Admin, reason, checked again, Go2My.Link first)' . PHP_EOL;
$daAdminRow = ['userID' => $daAdmin, 'email' => 'da-admin@da.cuercode.invalid', 'displayName' => 'DA admin', 'sessionHash' => '', 'hasPassword' => true];
$daNotAdmin = ['userID' => $daCarol, 'email' => $daCarolEmail, 'displayName' => 'DA carol', 'sessionHash' => '', 'hasPassword' => true];
$daI = dynamicQrRestore($daCodeG, $daNotAdmin, 'I own it', daOptions());
daCheck(!$daI['ok'] && $daI['outcome'] === 'refused' && daCode($daCodeG)['suspendedAt'] !== null, 'the owner (not a Global Admin) cannot lift it');
$daI = dynamicQrRestore($daCodeG, $daAdminRow, '  ', daOptions());
daCheck(!$daI['ok'] && $daI['outcome'] === 'refused' && daCode($daCodeG)['suspendedAt'] !== null, 'an admin with no written reason cannot lift it');
$GLOBALS['daRisk']['listed'] = ['https://example.com/carol'];
$GLOBALS['daGo2']['requests'] = [];
$daI = dynamicQrRestore($daCodeG, $daAdminRow, 'Checked: looks fine', daOptions());
daCheck(!$daI['ok'] && $daI['outcome'] === 'unsafe' && $GLOBALS['daGo2']['requests'] === [] && daCode($daCodeG)['suspendedAt'] !== null, 'a destination Web Risk lists now: refused, nothing sent to Go2My.Link, still suspended');
$GLOBALS['daRisk']['listed'] = [];
daExec('DELETE FROM `tblLinkSafetyHits` WHERE `destinationURL` = ?', 's', ['https://example.com/carol']);
$GLOBALS['daGo2']['modes'] = ['putDown'];
$daI = dynamicQrRestore($daCodeG, $daAdminRow, 'Checked: looks fine', daOptions());
$daRowI = daCode($daCodeG);
daCheck(!$daI['ok'] && $daI['outcome'] === 'failed' && $daRowI['suspendedAt'] !== null && $daRowI['suspensionAppliedAt'] === null, 'Go2My.Link unreachable: refused, still suspended, and the takedown is marked to be sent again (in case the change reached it)');
$GLOBALS['daGo2']['modes'] = [];
dynamicQrApplyPendingSuspensions(daOptions());
$daBefore = daLastEmailId();
$daI = dynamicQrRestore($daCodeG, $daAdminRow, 'Checked: the page is the shop\'s real menu', daOptions());
$daRowI = daCode($daCodeG);
daCheck($daI['ok'] && $daI['outcome'] === 'restored' && $daRowI['suspendedAt'] === null && $daRowI['suspensionNote'] === null && daRemote($daRowI) === 'https://example.com/carol', 'lifted: Go2My.Link points at the destination again, and the suspension is cleared here');
$daOpenLeft = daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `redirectID` = ? AND `status` IN ('new', 'reviewing')", 'i', [$daCodeG])[0]['c'];
$daDismissed = daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `redirectID` = ? AND `status` = 'dismissed' AND `handledAt` IS NOT NULL AND `handledByUserID` = ?", 'ii', [$daCodeG, $daAdmin])[0]['c'];
daCheck((int) $daOpenLeft === 0 && (int) $daDismissed === 6, 'its 6 open reports are dismissed, with the admin and the handled date (decision 0046: the 12 months start)');
$daAuditI = daRows("SELECT `actorType`, `actorUserID`, `reason` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.restore' AND `entityKey` = ?", 's', [(string) $daRowI['redirectUUID']]);
daCheck(count($daAuditI) === 1 && $daAuditI[0]['actorType'] === 'admin' && (int) $daAuditI[0]['actorUserID'] === $daAdmin && str_contains((string) $daAuditI[0]['reason'], 'real menu'), '...recorded in the admin change log with the admin and the reason');
daCheck(count(daEmails($daCarolEmail, $daBefore)) === 1 && str_contains((string) daEmails($daCarolEmail, $daBefore)[0]['subject'], 'working again') && count(daEmails('abuse@cuercode.net', $daBefore)) === 1, 'the owner and the abuse mailbox are told');
$daOut = dynamicQrChangeForOwner($daCarol, (string) $daRowI['redirectUUID'], ['destination_url' => 'https://example.com/carol-2'], daOptions());
daCheck($daOut['ok'], 'the owner can change it again');
$daI2 = $daReport('2001:db8:8:1::1', true);
daCheck(!$daI2['suspended'] && daCode($daCodeG)['suspendedAt'] === null, 'a new report after the lift does not re-suspend it: the dismissed reports never count again');

// 🧮 #183 Medium 1: reports an admin marked "dealt with" before lifting never
//    count again either, so ONE repeat report cannot undo the lift.
$daReportOn = static function (string $daCode, string $daIp): array {
    return abuseReportSubmit(['code' => $daCode, 'category' => 'phishing', 'details' => 'Repeat test.', 'email' => ''], ['ip' => $daIp, 'counted' => true]);
};
$daOutM1  = createDynamicRedirectForOwner($daCarol, 'https://example.com/carol-m1', daOptions());
$daCodeM1 = (int) $daOutM1['row']['redirectID'];
$daShortM1 = (string) daCode($daCodeM1)['shortCode'];
$daM1Reports = [];
foreach (['198.51.100.21', '203.0.113.21', '2001:db8:21:1::1'] as $daM1Ip) {
    $daM1Reports[] = $daReportOn($daShortM1, $daM1Ip);
}
daCheck($daM1Reports[2]['suspended'] === true, 'setup: three counted reports from three networks suspend the code');
foreach ($daM1Reports as $daM1Report) {
    abuseReportSetStatus($daAdminRow, (int) $daM1Report['reportID'], 'actioned');
}
dynamicQrApplyPendingSuspensions(daOptions());
$daI = dynamicQrRestore($daCodeM1, $daAdminRow, 'Checked: the reports were wrong', daOptions());
daCheck($daI['ok'] && daCode($daCodeM1)['suspendedAt'] === null, 'the admin marks the three reports "dealt with" and lifts the suspension');
$daRepeat = $daReportOn($daShortM1, '198.51.100.21');
daCheck(!$daRepeat['suspended'] && daCode($daCodeM1)['suspendedAt'] === null, '#183 Medium 1: ONE repeat report from the first reporter does NOT suspend it again (the reports before the lift never count again)');
$daM1Statuses = daRows('SELECT `status` FROM `tblAbuseReports` WHERE `reportID` IN (?, ?, ?) ORDER BY `reportID`', 'iii', array_map(static function (array $daR): int {
    return (int) $daR['reportID'];
}, $daM1Reports));
daCheck(array_column($daM1Statuses, 'status') === ['actioned', 'actioned', 'actioned'], '...and the admin\'s "dealt with" stays as the admin set it');
// 🔁 The same after an admin's own suspension (which marks the reports "dealt with" itself).
dynamicQrSuspend($daCodeM1, ['type' => 'admin', 'admin' => $daAdminRow], 'Admin test: suspended by hand', daOptions(['notify' => false]));
dynamicQrApplyPendingSuspensions(daOptions());
dynamicQrRestore($daCodeM1, $daAdminRow, 'Checked again: fine', daOptions());
$daRepeat = $daReportOn($daShortM1, '203.0.113.21');
daCheck(!$daRepeat['suspended'] && daCode($daCodeM1)['suspendedAt'] === null, '#183 Medium 1: after an admin suspension and lift, one repeat report does not suspend it again');
foreach (['198.51.100.22', '2001:db8:22:1::1'] as $daM1Ip) {
    $daRepeat = $daReportOn($daShortM1, $daM1Ip);
}
daCheck($daRepeat['suspended'] && daCode($daCodeM1)['suspendedAt'] !== null, '...but three NEW counted reports after the lift (people, networks) still suspend it (decision 0034 still works)');

// 🏃 #183 Medium 2: reports that arrive while the lift is on its way to
//    Go2My.Link stay open and unread, and still count once the lift is done.
dynamicQrApplyPendingSuspensions(daOptions());
$daDuring = [];
$GLOBALS['daGo2']['onPut'] = static function () use ($daShortM1, $daReportOn, &$daDuring): void {
    foreach (['198.51.100.23', '203.0.113.23', '2001:db8:23:1::1'] as $daDuringIp) {
        $daDuring[] = (int) $daReportOn($daShortM1, $daDuringIp)['reportID'];
    }
};
$daI = dynamicQrRestore($daCodeM1, $daAdminRow, 'Checked: lifting while reports arrive', daOptions());
$daDuringRows = daRows('SELECT `status`, `handledByUserID` FROM `tblAbuseReports` WHERE `reportID` IN (?, ?, ?)', 'iii', $daDuring);
daCheck($daI['ok'] && count($daDuringRows) === 3 && array_unique(array_column($daDuringRows, 'status')) === ['new'] && array_unique(array_column($daDuringRows, 'handledByUserID')) === [null], '#183 Medium 2: the three reports sent DURING the lift stay "new", never dismissed under the admin\'s name');
daCheck(daCode($daCodeM1)['suspendedAt'] !== null, '...and, being enough to suspend it, the code is suspended again as soon as the lift is done');
daCheck(str_contains((string) $daI['message'], 'Reports sent after this page was shown have suspended it again'), '#186 Low 1: ...and the message says the reports came "after this page was shown" (true for reports during the lift and before it)');
// 👀 The lift dismisses only what the admin saw: a report sent after the
//    page was shown (a higher number than the screen sent) stays open.
dynamicQrApplyPendingSuspensions(daOptions());
$daSeen = (int) daRows('SELECT MAX(`reportID`) AS `m` FROM `tblAbuseReports` WHERE `redirectID` = ?', 'i', [$daCodeM1])[0]['m'];
$daLate = abuseReportSubmit(['code' => $daShortM1, 'category' => 'scam', 'details' => 'Sent after the page was shown.', 'email' => ''], ['ip' => '192.0.2.24', 'counted' => false]);
$daI = dynamicQrRestore($daCodeM1, $daAdminRow, 'Checked: the earlier ones were wrong', daOptions(['seenReportID' => $daSeen]));
$daLateRow = daRows('SELECT `status` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [(int) $daLate['reportID']])[0];
daCheck($daI['ok'] && $daLateRow['status'] === 'new' && (int) daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `redirectID` = ? AND `reportID` <= ? AND `status` IN ('new', 'reviewing')", 'ii', [$daCodeM1, $daSeen])[0]['c'] === 0, '#183 Medium 2: the lift dismisses the reports up to the one the admin saw; one sent after the page was shown stays open');

// 🎯 #186 Info 5: a lift checks the destination against TODAY's rules first.
$daOutI5  = createDynamicRedirectForOwner($daCarol, 'https://carol-i5.example/menu', daOptions());
$daCodeI5 = (int) $daOutI5['row']['redirectID'];
// 👯 #186 Info 1: a second working code of the same owner to the same website.
$daOutTwin = createDynamicRedirectForOwner($daCarol, 'https://shop.carol-i5.example/other', daOptions());
$daTwinCode = (string) daCode((int) $daOutTwin['row']['redirectID'])['shortCode'];
$daBefore = daLastEmailId();
dynamicQrSuspend($daCodeI5, ['type' => 'admin', 'admin' => $daAdminRow], 'Admin test: twins and today\'s rules', daOptions());
$daTwinMail = daEmails('abuse@cuercode.net', $daBefore);
daCheck(count($daTwinMail) === 1 && str_contains((string) $daTwinMail[0]['paramsJSON'], '1 other working code(s) to the same website') && str_contains((string) $daTwinMail[0]['paramsJSON'], $daTwinCode), '#186 Info 1: the abuse mailbox is told about the owner\'s other working code to the same website (' . $daTwinCode . ')');
daCheck(dynamicQrOwnerSameWebsiteCodes($daCarol, 'https://carol-i5.example/menu', $daCodeI5) === [$daTwinCode], '#186 Info 1: ...the same list the admin screen shows');
// 🔢 Round twelve, Info 5 (#193): only codes that really WORK are listed - not
//    one still waiting for its check ("unlinked") nor one switched off - and
//    the admin screen reads every listed owner's codes in ONE query.
daExec("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`) VALUES ('0c1d2e3f-0000-4000-8000-0000000000a1', 'DaWait1', 'unlinked', ?, 'https://carol-i5.example/waiting', 1)", 'i', [$daCarol]);
daExec("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `disabledReason`) VALUES ('0c1d2e3f-0000-4000-8000-0000000000a2', 'DaOff01', 'active', ?, 'https://carol-i5.example/off', 0, 'owner')", 'i', [$daCarol]);
daCheck(dynamicQrOwnerSameWebsiteCodes($daCarol, 'https://carol-i5.example/menu', $daCodeI5) === [$daTwinCode], '#193 I5: a code still waiting for its check and a switched-off one are NOT listed as working');
$daPreloaded = dynamicQrOwnersWorkingCodes([$daCarol, 999999]);
daCheck(is_array($daPreloaded) && dynamicQrOwnerSameWebsiteCodes($daCarol, 'https://carol-i5.example/menu', $daCodeI5, $daPreloaded) === [$daTwinCode] && dynamicQrOwnerSameWebsiteCodes(999999, 'https://carol-i5.example/menu', 0, $daPreloaded) === [], '#193 I5: the admin screen\'s one query for every listed owner gives the same lists');
daExec("DELETE FROM `tblQRRedirects` WHERE `shortCode` IN ('DaWait1', 'DaOff01')");
daSetting('dynamic_refused_link_hosts', CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS . ', carol-i5.example');
$GLOBALS['daGo2']['requests'] = [];
$daI5 = dynamicQrRestore($daCodeI5, $daAdminRow, 'Checked: lifting with a now-refused destination', daOptions(['seenReportID' => 0]));
daCheck(!$daI5['ok'] && $daI5['outcome'] === 'refused' && str_contains($daI5['message'], 'no longer allowed') && daCode($daCodeI5)['suspendedAt'] !== null && $GLOBALS['daGo2']['requests'] === [], '#186 Info 5: a destination that today\'s rules refuse (here: now on the refused list) is not put live again by a lift; nothing sent to Go2My.Link');
daSetting('dynamic_refused_link_hosts', CUERCODE_REDIRECT_DEFAULT_REFUSED_LINK_HOSTS);
$daI5 = dynamicQrRestore($daCodeI5, $daAdminRow, 'Checked: fine again', daOptions(['seenReportID' => 0]));
daCheck($daI5['ok'] && daCode($daCodeI5)['suspendedAt'] === null, '...and lifted normally once the rules allow it again');

// ==============================================================================
// J. The real pages
// ==============================================================================
echo PHP_EOL . 'J. The real pages: /report/, the neutral page, /admin/abuse/' . PHP_EOL;
$daRender = static function (array $daRequest) use ($daDbName): array {
    $daStart = microtime(true);
    $daProc = proc_open([PHP_BINARY, __FILE__, '--render', $daDbName, base64_encode((string) json_encode($daRequest))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $daPipes, null, getenv());
    fclose($daPipes[0]);
    $daOutText = (string) stream_get_contents($daPipes[1]);
    $daErrText = (string) stream_get_contents($daPipes[2]);
    fclose($daPipes[1]);
    fclose($daPipes[2]);
    $daExit = proc_close($daProc);
    $daState = [];
    $daHtml  = $daOutText;
    $daAt = strrpos($daOutText, '@@STATE@@');
    if ($daAt !== false) {
        $daHtml  = substr($daOutText, 0, $daAt);
        $daState = (array) json_decode(trim(substr($daOutText, $daAt + 9)), true);
    }
    return ['exit' => $daExit, 'html' => $daHtml, 'err' => $daErrText, 'state' => $daState, 'seconds' => microtime(true) - $daStart];
};
$daCsrf = str_repeat('c', 64);
$daPublic = ['page' => 'report', 'userID' => 0, 'token' => '', 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => false, 'csrf' => $daCsrf, 'ip' => '198.18.0.1'];
$daPage = $daRender(array_merge($daPublic, ['get' => ['code' => 'QRmy.Link/Ab3dE9x']]));
daCheck($daPage['exit'] === 0 && $daPage['err'] === '' && substr_count($daPage['html'], '<h1') === 1 && str_contains($daPage['html'], 'value="Ab3dE9x"') && str_contains($daPage['html'], 'We act on reports within one working day.'), '/report/ renders (one h1, no errors), the code filled in from the address, the promise shown' . substr($daPage['err'], 0, 300));
daCheck(!str_contains(str_replace('<script>' . CUERCODE_SCRIPT_MARK_JS . '</script>', '', $daPage['html']), '<script>') && preg_match('/\son[a-z]+="/', $daPage['html']) === 0 && str_contains($daPage['html'], '<legend'), '...no inline script (but the "scripts run" mark, #206 M1) or handler; the choices are a fieldset with a legend');

// 🤝 One answer: an unknown code, a working code and a suspended code.
$daCodeJ  = (string) daCode($daCodeG)['shortCode'];
$daOutJ   = createDynamicRedirectForOwner($daCarol, 'https://example.com/carol-j', daOptions());
$daRowJ   = daCode((int) $daOutJ['row']['redirectID']);
dynamicQrSuspend((int) $daRowJ['redirectID'], ['type' => 'system', 'label' => 'test'], 'Test: suspended for the page check', daOptions(['notify' => false, 'applyNow' => false]));
$daAnswers = [];
foreach (['unknown' => 'Qq7Ww6e', 'working' => $daCodeJ, 'suspended' => (string) $daRowJ['shortCode']] as $daCase => $daTyped) {
    $daPost = ['csrf_token' => $daCsrf, 'report_submit' => '1', 'code' => $daTyped, 'category' => 'scam', 'details' => 'Fake shop.', 'email' => ''];
    $daPage = $daRender(array_merge($daPublic, ['method' => 'POST', 'post' => $daPost, 'ip' => '198.18.' . count($daAnswers) . '.9']));
    $daMain = '';
    if (preg_match('#<main[^>]*>(.*)</main>#s', $daPage['html'], $daMatch) === 1) {
        $daMain = preg_replace('/name="csrf_token" value="[^"]*"/', '', $daMatch[1]);
    }
    $daAnswers[$daCase] = ['main' => $daMain, 'seconds' => $daPage['seconds'], 'status' => (int) ($daPage['state']['status'] ?? 0)];
}
daCheck(str_contains($daAnswers['unknown']['main'], 'Thank you. Your report has been received'), '/report/: the thank-you is shown');
daCheck($daAnswers['unknown']['main'] !== '' && $daAnswers['unknown']['main'] === $daAnswers['working']['main'] && $daAnswers['working']['main'] === $daAnswers['suspended']['main'], '/report/: the page is byte for byte the same for an unknown, a working and a suspended code (it never reveals whether a code exists)');
daCheck($daAnswers['unknown']['status'] === $daAnswers['working']['status'] && $daAnswers['working']['status'] === $daAnswers['suspended']['status'] && $daAnswers['unknown']['status'] < 400, '...with the same status, not an error (' . $daAnswers['unknown']['status'] . '; 0 = none set, which is 200)');
daCheck($daAnswers['unknown']['seconds'] >= 0.4 && $daAnswers['working']['seconds'] >= 0.4 && $daAnswers['suspended']['seconds'] >= 0.4, '...and each took at least 0.4 seconds (' . round($daAnswers['unknown']['seconds'], 2) . ', ' . round($daAnswers['working']['seconds'], 2) . ', ' . round($daAnswers['suspended']['seconds'], 2) . ')');
daCheck(!str_contains(implode('', array_column($daAnswers, 'main')), 'example.com'), '...and never shows a destination');
$daPageReports = daRows("SELECT `countedForSuspension` FROM `tblAbuseReports` WHERE `details` = 'Fake shop.'");
daCheck(count($daPageReports) === 3 && array_sum(array_map('intval', array_column($daPageReports, 'countedForSuspension'))) === 0, 'decision 0048: with the human check switched off, the three reports sent through the page are stored and emailed but NONE counts towards automatic suspension');
$daPage = $daRender(array_merge($daPublic, ['method' => 'POST', 'post' => ['csrf_token' => 'wrong', 'report_submit' => '1', 'code' => $daCodeJ, 'category' => 'scam']]));
daCheck(str_contains($daPage['html'], 'session has expired') && !str_contains($daPage['html'], 'Thank you.'), '/report/: a wrong form token is refused');
$daPage = $daRender(array_merge($daPublic, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'report_submit' => '1', 'code' => 'https://evil.example/x', 'category' => 'nope']]));
daCheck(str_contains($daPage['html'], 'aria-invalid="true"') && str_contains($daPage['html'], 'report-code-error') && !str_contains($daPage['html'], 'Thank you.'), '/report/: a wrong code shape and category are shown next to the boxes (aria-invalid, described)');
for ($daI = 0; $daI < 5; $daI++) {
    $daRender(array_merge($daPublic, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'report_submit' => '1', 'code' => 'Pp' . $daI . 'Oo9i', 'category' => 'scam'], 'ip' => '198.18.77.1']));
}
$daPage = $daRender(array_merge($daPublic, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'report_submit' => '1', 'code' => 'Pp9Oo9i', 'category' => 'scam'], 'ip' => '198.18.77.1']));
daCheck(str_contains($daPage['html'], 'Too many reports from your connection') && !str_contains($daPage['html'], 'Thank you.'), '/report/: the 6th report from one address in an hour is refused (5 by default)');

// 👁️ #183: switched off again, the codes already printed stay reportable.
daSetting('dynamic_qr_enabled', '0');
$daOffPage = $daRender(array_merge($daPublic, ['get' => []]));
daSetting('dynamic_qr_enabled', '1');
daCheck(abuseReportPageAvailable(true) === true && str_contains($daOffPage['html'], 'id="report-form"') && str_contains($daOffPage['html'], 'href="/report/"') && (int) ($daOffPage['state']['status'] ?? 0) !== 404, 'with dynamic codes switched off again but codes made, /report/ still works and the footer still links to it');
$daPage = $daRender(array_merge($daPublic, ['page' => 'unavailable', 'get' => ['code' => (string) $daRowJ['shortCode']]]));
daCheck($daPage['exit'] === 0 && str_contains($daPage['html'], 'href="/report/?code=' . rawurlencode((string) $daRowJ['shortCode']) . '"') && str_contains($daPage['html'], 'We act on reports within one working day.') && !str_contains($daPage['html'], 'example.com'), 'the neutral page: the report link with the code, the promise, never the destination');
$daPageX = $daRender(array_merge($daPublic, ['page' => 'unavailable', 'get' => ['code' => 'Nn5Mm4b']]));
$daNeutral = static function (string $daHtml): string {
    return (string) preg_replace('/code=[A-Za-z0-9_-]+/', 'code=X', $daHtml);
};
daCheck($daNeutral($daPage['html']) === $daNeutral($daPageX['html']), '...the same words for a suspended code and a code that does not exist');

$daToken = bin2hex(random_bytes(32));
daExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$daToken, $daAdmin]);
$daAdminReq = ['page' => 'admin/abuse', 'userID' => $daAdmin, 'token' => $daToken, 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => true, 'csrf' => $daCsrf, 'ip' => '203.0.113.200'];
$daPage = $daRender($daAdminReq);
daCheck($daPage['exit'] === 0 && $daPage['err'] === '' && substr_count($daPage['html'], '<h1') === 1 && str_contains($daPage['html'], 'Reports still open') && str_contains($daPage['html'], 'Suspended codes'), '/admin/abuse/ renders for a Global Admin' . substr($daPage['err'], 0, 300));
daCheck(str_contains($daPage['html'], 'Fake shop.') && str_contains($daPage['html'], '<code>https://example.com/carol-j</code>') && !str_contains($daPage['html'], 'href="https://example.com'), '...the reports with what was written, and destinations as text, never links');
daCheck(!str_contains(str_replace('<script>' . CUERCODE_SCRIPT_MARK_JS . '</script>', '', $daPage['html']), '<script>') && preg_match('/\son[a-z]+="/', $daPage['html']) === 0, '...no inline script (but the "scripts run" mark, #206 M1) or handler');
$daLastJ = (int) daRows('SELECT COALESCE(MAX(`reportID`), 0) AS `m` FROM `tblAbuseReports` WHERE `redirectID` = ?', 'i', [(int) $daRowJ['redirectID']])[0]['m'];
daCheck($daLastJ > 0 && str_contains($daPage['html'], 'name="seen_report" value="' . $daLastJ . '"'), '#183 Medium 2: each lift form sends the newest report the screen showed for that code (' . $daLastJ . ')');
daCheck(preg_match('/<input class="form-check-input" type="checkbox" id="abuse-block-current" name="block_current" value="1" aria-describedby="abuse-block-current-help">/', $daPage['html']) === 1, '#225: the box that also blocks the address a code leads to now is not ticked by itself');
// 🌊 #183 Medium 6: the open reports, real codes first and grouped by code, then those about no code here.
$daOpenList = abuseReportList(true, 500);
$daKnownSeen = false;
$daUnknownSeen = false;
$daOrderOk = true;
$daGroupsSeen = [];
$daLastGroup = null;
foreach ($daOpenList as $daOpenRow) {
    $daGroup = $daOpenRow['redirectID'];
    if ($daGroup === null) {
        $daUnknownSeen = true;
    } else {
        $daKnownSeen = true;
        if ($daUnknownSeen) {
            $daOrderOk = false;
        }
    }
    if ($daGroup !== $daLastGroup) {
        if ($daGroup !== null && isset($daGroupsSeen[$daGroup])) {
            $daOrderOk = false;
        }
        $daGroupsSeen[(string) $daGroup] = true;
        $daLastGroup = $daGroup;
    }
}
daCheck($daKnownSeen && $daUnknownSeen && $daOrderOk, 'the open reports list real codes first, each code\'s reports together, then reports about no code here');
$daCounts = abuseReportOpenCounts();
$daUnknownOpen = (int) daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `status` IN ('new', 'reviewing') AND `redirectID` IS NULL")[0]['c'];
daCheck(is_array($daCounts) && $daCounts['total'] === count($daOpenList) && $daCounts['unknown'] === $daUnknownOpen && $daUnknownOpen > 0, '...with the counts the screen pages by (' . json_encode($daCounts) . ')');
daCheck(str_contains($daPage['html'], 'name="abuse_action" value="dismiss_unknown"') && str_contains($daPage['html'], 'Reports about codes that do not exist here'), '/admin/abuse/ shows the reports about unknown codes under their own heading, with a button to dismiss them all');
$daPageTwo = $daRender(array_merge($daAdminReq, ['get' => ['page' => '2']]));
daCheck($daPageTwo['exit'] === 0 && str_contains($daPageTwo['html'], 'Reports still open'), '...and takes a page number (paging)');
$daBulkPage = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'abuse_action' => 'dismiss_unknown']]));
$daUnknownLeft = (int) daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `status` IN ('new', 'reviewing') AND `redirectID` IS NULL")[0]['c'];
$daBulkAudit = daRows("SELECT `actorUserID`, `changesJSON` FROM `tblAdminAuditLog` WHERE `action` = 'abuse.report_bulk_dismiss'");
daCheck($daUnknownLeft === 0 && count($daBulkAudit) === 1 && (int) $daBulkAudit[0]['actorUserID'] === $daAdmin && str_contains((string) $daBulkAudit[0]['changesJSON'], (string) $daUnknownOpen), 'one press (with a fresh password) dismisses every open report about an unknown code, recorded once in the admin change log with the number');
daCheck((int) daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `redirectID` IS NULL AND `status` = 'dismissed' AND (`handledAt` IS NULL OR `handledByUserID` IS NULL)")[0]['c'] === 0, '...each with its handled date and who (decision 0046: the 12 months start)');
// 📣 #225: reported at another address, and the admin ticks the box.
daExec("INSERT INTO `tblAbuseReports` (`redirectID`, `shortCode`, `category`, `status`, `reportedAddress`, `createdAt`) VALUES (?, ?, 'phishing', 'new', 'https://swapped.example/', UTC_TIMESTAMP())", 'is', [$daCodeG, $daCodeJ]);
$daSuspendPost = ['csrf_token' => $daCsrf, 'abuse_action' => 'suspend', 'code' => 'QRmy.Link/' . $daCodeJ, 'reason' => 'Admin test: suspended from the screen', 'block_current' => '1'];
$daPage = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'reauth' => false, 'post' => $daSuspendPost]));
daCheck(daCode($daCodeG)['suspendedAt'] === null && str_contains($daPage['html'], 'confirm your password'), 'suspending without a fresh password confirmation: nothing happens');
// ☑️ #225 fourth review: look at the reported addresses first, and leave one out.
daExec("INSERT INTO `tblAbuseReports` (`redirectID`, `shortCode`, `category`, `status`, `reportedAddress`, `createdAt`) VALUES (?, ?, 'phishing', 'new', 'https://harmless.example/<b>', UTC_TIMESTAMP())", 'is', [$daCodeG, $daCodeJ]);
$daHarmless = (int) daRows("SELECT `reportID` FROM `tblAbuseReports` WHERE `reportedAddress` = 'https://harmless.example/<b>'")[0]['reportID'];
$daPage     = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => array_merge($daSuspendPost, ['abuse_look' => '1'])]));
preg_match('/name="shown_reports" value="([0-9,]+)"/', $daPage['html'], $daShown);
preg_match_all('/name="block_report\[\]" value="([0-9]+)"[^>]* checked>/', $daPage['html'], $daTicks);
daCheck($daPage['exit'] === 0 && $daPage['err'] === '' && daCode($daCodeG)['suspendedAt'] === null && str_contains($daPage['html'], 'Nothing was changed yet') && str_contains($daPage['html'], '<code>https://harmless.example/&lt;b&gt;</code>'), '#225: "Show its reported addresses first" only shows them, as text ' . substr($daPage['err'], 0, 300));
daCheck(isset($daShown[1]) && explode(',', $daShown[1]) === $daTicks[1] && in_array((string) $daHarmless, $daTicks[1], true) && str_contains($daPage['html'], 'value="Admin test: suspended from the screen"') && preg_match('/name="block_current" value="1" aria-describedby="abuse-block-current-help" checked>/', $daPage['html']) === 1, '...all of them ticked, and what was typed is kept: ' . json_encode($daTicks[1]));
$daSuspendPost = array_merge($daSuspendPost, ['shown_code' => (string) $daCodeG, 'shown_reports' => $daShown[1], 'block_report' => array_values(array_diff($daTicks[1], [(string) $daHarmless]))]);
$daPage = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => array_merge($daSuspendPost, ['shown_code' => '999999'])]));
daCheck(daCode($daCodeG)['suspendedAt'] === null && str_contains($daPage['html'], 'was for another code'), '...a list that belongs to another code suspends nothing');
$daPage = $daRender(array_merge($daAdminReq, ['get' => ['suspend' => $daCodeJ]]));
daCheck($daPage['exit'] === 0 && str_contains($daPage['html'], 'value="' . $daCodeJ . '" required>') && str_contains($daPage['html'], 'id="abuse-addresses"') && str_contains($daPage['html'], '?suspend=' . $daCodeJ . '#suspend'), '...the link next to a code\'s reports opens the same list');
$daPage = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => $daSuspendPost]));
$daAuditJ = daRows("SELECT `actorType`, `actorUserID`, `reason` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.suspend' AND `entityKey` = ? ORDER BY `auditID` DESC LIMIT 1", 's', [(string) daCode($daCodeG)['redirectUUID']]);
daCheck(daCode($daCodeG)['suspendedAt'] !== null && (int) daCode($daCodeG)['suspendedByUserID'] === $daAdmin && $daAuditJ[0]['actorType'] === 'admin' && str_contains((string) $daAuditJ[0]['reason'], 'from the screen'), 'with it: suspended by the admin, with the reason, in the admin change log');
$daKinds = array_column(daRows('SELECT DISTINCT `addressKind` FROM `tblSuspendedAddresses` WHERE `redirectID` = ? AND `liftedAt` IS NULL ORDER BY `addressKind`', 'i', [$daCodeG]), 'addressKind');
sort($daKinds);
daCheck($daKinds === ['current', 'reported'], '#225: with the box ticked, the reported address and the one it leads to now are both blocked: ' . json_encode($daKinds));
// ⚖️ Decision 0137: its report is dealt with, and the address is still shown for an appeal.
$daPage = $daRender($daAdminReq);
// 🖥️ What the page says about one reported address: blocked, not blocked, or nothing (null).
$daBlockedOn = static function (string $daHtml, string $daAddress): ?bool {
    if (preg_match('~<code>' . preg_quote($daAddress, '~') . '</code>:\s+[0-9]+ report\(s\), the first on [^<(]*\(((?:<strong>not</strong> )?)blocked for new codes\)~', $daHtml, $daFound) !== 1) {
        return null;
    }
    return ($daFound[1] === '');
};
daCheck(daRows('SELECT `status` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$daHarmless])[0]['status'] === 'dismissed' && $daBlockedOn($daPage['html'], 'https://harmless.example/&lt;b&gt;') === false && $daBlockedOn($daPage['html'], 'https://swapped.example/') === true, '#225: the unticked address is not blocked and its report is dismissed; the ticked one is blocked');
daCheck(str_contains($daPage['html'], 'name="address" value="report:' . $daHarmless . '"') && str_contains($daPage['html'], '(blocked for new codes)') && str_contains($daPage['html'], '<strong>not</strong> blocked for new codes'), '#225: the screen says which addresses are blocked, and offers to block the other one');
$daBlockPost = ['csrf_token' => $daCsrf, 'abuse_action' => 'block_address', 'redirect' => (string) $daCodeG, 'address' => 'report:' . $daHarmless, 'reason' => ''];
$daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => $daBlockPost]));
$daRender(array_merge($daAdminReq, ['method' => 'POST', 'reauth' => false, 'post' => array_merge($daBlockPost, ['reason' => 'Harmful after all'])]));
daCheck($daBlockedOn($daRender($daAdminReq)['html'], 'https://harmless.example/&lt;b&gt;') === false, '...not without a reason, nor without a fresh password');
$daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => array_merge($daBlockPost, ['reason' => 'Harmful after all'])]));
$daPage = $daRender($daAdminReq);
daCheck($daBlockedOn($daPage['html'], 'https://harmless.example/&lt;b&gt;') === true && count(daRows("SELECT `auditID` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.block_address' AND `actorUserID` = ?", 'i', [$daAdmin])) === 1, '...with both: blocked, and in the admin change log');
daCheck(preg_match('~Reported addresses \(not links\)</dt>.{0,900}<code>https://swapped\.example/</code>:\s+1 report\(s\), the first on~s', $daPage['html']) === 1 && str_contains($daPage['html'], 'until this suspension is lifted') && !str_contains($daPage['html'], 'href="https://swapped.example'), '#225: the suspended code shows the reported address, as text and not as a link');
$daPage = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'abuse_action' => 'restore', 'redirect' => (string) $daCodeG, 'seen_report' => '0', 'reason' => '']]));
daCheck(daCode($daCodeG)['suspendedAt'] !== null && str_contains($daPage['html'], 'Write why the suspension is lifted'), 'lifting with no reason through the screen: refused, still suspended');
$daPage = $daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'abuse_action' => 'restore', 'redirect' => (string) $daCodeG, 'reason' => 'Checked: a page from before the field existed']]));
daCheck(daCode($daCodeG)['suspendedAt'] !== null && str_contains($daPage['html'], 'This page is out of date') && count(daRows("SELECT `auditID` FROM `tblAdminAuditLog` WHERE `action` = 'dynamic_code.restore' AND `entityKey` = ? AND `reason` LIKE '%before the field%'", 's', [(string) daCode($daCodeG)['redirectUUID']])) === 0, '#186 Low 1: a lift without the "newest report seen" field is refused (reload and try again), still suspended, nothing recorded');
$daOpenReport = (int) daRows("SELECT `reportID` FROM `tblAbuseReports` WHERE `status` = 'new' ORDER BY `reportID` LIMIT 1")[0]['reportID'];
$daRender(array_merge($daAdminReq, ['method' => 'POST', 'post' => ['csrf_token' => $daCsrf, 'abuse_action' => 'report_status', 'report' => (string) $daOpenReport, 'status' => 'actioned']]));
$daHandled = daRows('SELECT `status`, `handledAt`, `handledByUserID` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$daOpenReport])[0];
daCheck($daHandled['status'] === 'actioned' && $daHandled['handledAt'] !== null && (int) $daHandled['handledByUserID'] === $daAdmin && count(daRows("SELECT `auditID` FROM `tblAdminAuditLog` WHERE `action` = 'abuse.report_update' AND `entityKey` = ?", 's', [(string) $daOpenReport])) === 1, 'marking a report dealt with sets its handled date and who, in the admin change log');
$daBobToken = bin2hex(random_bytes(32));
daExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$daBobToken, $daBob]);
$daPage = $daRender(array_merge($daAdminReq, ['userID' => $daBob, 'token' => $daBobToken]));
daCheck(!str_contains($daPage['html'], 'Reports still open') && (int) ($daPage['state']['status'] ?? 0) === 404, 'an ordinary member gets the same 404 as a missing page');

// ==============================================================================
// K. The 12-month clean-up (decision 0046)
// ==============================================================================
echo PHP_EOL . 'K. Twelve months after a report is dealt with, its personal details go' . PHP_EOL;
daExec("UPDATE `tblAbuseReports` SET `handledAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 400 DAY) WHERE `status` IN ('actioned', 'dismissed')");
$daCleared = clearOldAbuseReportDetails(365, 100);
$daLeft = daRows("SELECT COUNT(*) AS `c` FROM `tblAbuseReports` WHERE `status` IN ('actioned', 'dismissed') AND (`reporterNetworkHash` IS NOT NULL OR `reporterAddressHash` IS NOT NULL OR `reporterEmailEncrypted` IS NOT NULL OR `details` IS NOT NULL)")[0]['c'];
daCheck($daCleared >= 7 && (int) $daLeft === 0, 'every dealt-with report lost its email, description and BOTH fingerprints (' . $daCleared . ' cleared); the bare records stay');

// ==============================================================================
// L. The daily monitoring email (#170)
// ==============================================================================
echo PHP_EOL . 'L. The daily monitoring email' . PHP_EOL;
// 🎭 Go2My.Link's side drifts: one code points elsewhere, one suspended code
//    was pointed back at its destination, and the scan totals differ.
$daOutL1 = createDynamicRedirectForOwner($daBob, 'https://example.com/carol-l1', daOptions());
$daOutL2 = createDynamicRedirectForOwner($daBob, 'https://example.com/carol-l2', daOptions());
$daRowL1 = daCode((int) $daOutL1['row']['redirectID']);
$daRowL2 = daCode((int) $daOutL2['row']['redirectID']);
dynamicQrSuspend((int) $daRowL2['redirectID'], ['type' => 'system', 'label' => 'test'], 'Test: suspended for the comparison', daOptions(['notify' => false]));
$GLOBALS['daGo2']['links'][strtolower((string) $daRowL1['shortCode'])]['destination'] = 'https://evil.example/swapped';
$GLOBALS['daGo2']['links'][strtolower((string) $daRowL2['shortCode'])]['destination'] = 'https://example.com/carol-l2';
$GLOBALS['daGo2']['links'][strtolower((string) $daRowL1['shortCode'])]['clicks'] = 900;
$GLOBALS['daGo2']['links'][strtolower((string) $daRowL2['shortCode'])]['clicks'] = 40;
daCheck(daCode((int) $daRowL2['redirectID'])['suspensionAppliedAt'] !== null, 'setup: the L2 takedown was confirmed before Go2My.Link drifted');

$GLOBALS['daGo2']['requests'] = [];
$daNoCopyL = dynamicQrCompareWithGo2MyLink(daOptions(['siteCopy' => 'unknown']));
daCheck($daNoCopyL['ok'] && $daNoCopyL['skipped'] === 'copy_unknown' && $GLOBALS['daGo2']['requests'] === [], 'without a declared site copy nothing is sent to Go2My.Link');
// ⏳ #209: a run compares 10 codes by default (the email job runs it every
//    minute); this script has made more, so one run here may take them all.
$daCompare = dynamicQrCompareWithGo2MyLink(daOptions(['cap' => 500]));
$daDiffCodes = [];
foreach ($daCompare['differences'] as $daDiff) {
    $daDiffCodes[(string) $daDiff['row']['shortCode']] = $daDiff['difference'];
}
daCheck($daCompare['ok'] && $daCompare['compared'] >= 2 && isset($daDiffCodes[(string) $daRowL1['shortCode']], $daDiffCodes[(string) $daRowL2['shortCode']]), 'the comparison finds both differences: a code pointed elsewhere, and a suspended code pointed back at its destination');
daCheck($daCompare['resent'] >= 1 && daCode((int) $daRowL2['redirectID'])['suspensionAppliedAt'] === null, '...the suspended one is marked so its takedown is sent again');
dynamicQrApplyPendingSuspensions(daOptions());
daCheck(daRemote(daCode((int) $daRowL2['redirectID'])) === 'https://cuercode.net/unavailable/?code=' . $daRowL2['shortCode'], '...and the every-minute step puts the neutral page back');
daCheck($daCompare['totals'] !== [] && (string) $daCompare['totals'][0]['row']['shortCode'] === (string) $daRowL1['shortCode'] && (int) $daCompare['totals'][0]['total'] === 900, 'the busiest code (900 scans) comes first');

$daRecheckL = dynamicQrRecheckSafety(daOptions());
$daReport = dynamicQrMonitorReport(['recheck' => $daRecheckL, 'compare' => $daCompare, 'copy' => '']);
$daReportText = json_encode($daReport);
$daReportMail = renderEmailTemplate('dynamic_qr_notice', $daReport)[1];
$daTitles = array_column($daReport['sections'], 'title');
daCheck($daReport['ok'] === true && count($daReport['sections']) === 8, 'the report has its eight sections (the eighth, codes of deleted accounts still to switch off, #190 Low 3): ' . implode(' | ', $daTitles));
daCheck(str_contains($daReportText, 'Codes of deleted accounts still to switch off (0)') && str_contains($daReportText, 'None: every code of a deleted account that is due has been switched off.'), '...with none overdue here, it says so in plain words');
daCheck(!str_contains($daReportText, 'carol-l1') && str_contains($daReportMail, 'carol-l1') && str_contains($daReportText, 'Destinations changed') && str_contains($daReportText, '900 scans in all'), '...new codes, changed destinations, the busiest codes');
daCheck(!str_contains($daReportText, 'evil') && !str_contains($daReportText, 'example[.]com') && str_contains($daReportMail, 'evil[.]example') && preg_match('/: from https\[:\]\S+ to https\[:\]/', $daReportMail) === 1 && str_contains($daReportText, 'Go2My.Link sends scans somewhere else') && str_contains($daReportText, 'takedown is being sent again'), '...the differences with Go2My.Link and the re-sent takedown; the stored lines hold no address, the email made from them does (defanged, #225)');
daCheck(str_contains($daReportText, 'report(s) about') && str_contains($daReportText, 'passed the human check') && str_contains($daReportText, 'Suspensions in the last 24 hours'), '...the reports (counted and not) and the suspensions');
daCheck(!str_contains($daReportMail, 'https:\/\/evil') && !str_contains($daReportMail, 'https://evil'), 'no harmful address is written as a link');
daCheck(!str_contains($daReportText, $daCarolEmail) && !str_contains($daReportText, 'da-amy@'), 'owners are named by account number only, never by email address');
daCheck(str_contains($daReportText, 'WARNING: no link-safety provider has a key saved'), 'the site settings hold no Web Risk key, so the report warns that destinations are not being checked');

$daBefore = daLastEmailId();
$daSent = dynamicQrMonitorSend($daReport);
$daAdminMail = daEmails('da-admin@da.cuercode.invalid', $daBefore);
$daAbuseMail = daEmails('abuse@cuercode.net', $daBefore);
daCheck($daSent['sent'] === 2 && count($daAdminMail) === 1 && count($daAbuseMail) === 1 && str_contains((string) $daAdminMail[0]['subject'], 'daily dynamic-code report'), 'sent to the Global Admin and the abuse mailbox, once each');
$daAgainL = dynamicQrMonitorSend($daReport);
daCheck($daAgainL['sent'] === 0 && $daAgainL['skipped'] === 'sent_recently' && count(daEmails('abuse@cuercode.net', $daBefore)) === 1, 'run again the same day: not sent again (at most once per 20 hours)');
$daForced = dynamicQrMonitorSend($daReport, true);
daCheck($daForced['sent'] === 2, '--force sends it again');
[$daMailSubject, $daMailBody] = renderEmailTemplate('dynamic_qr_notice', json_decode((string) $daAbuseMail[0]['paramsJSON'], true));
daCheck(str_contains($daMailBody, '<ul') && str_contains($daMailBody, 'Busiest codes') && !str_contains($daMailBody, 'href="https://evil'), 'the email renders: sections as lists, no link to a harmful address');

// ==============================================================================
// M. Eighth-round review Lows 3 to 6 (#183)
// ==============================================================================
echo PHP_EOL . 'M. The daily job\'s lock, the tidy step, the comparison order, the takedown retry order' . PHP_EOL;
// 🔒 Low 3: the daily job's lock belongs to this database only.
daCheck(dynamicQrDailyLock(true) === true, 'Low 3: the daily job takes its lock');
$daOtherDbName = $daDbName . '_other';
$daOther = new \mysqli(daEnv('HOST'), daEnv('USER'), daEnv('PASS'), '', (int) $daPort);
$daOther->query('CREATE DATABASE IF NOT EXISTS `' . $daOtherDbName . '`');
$daOther->select_db($daOtherDbName);
$daOtherStmt = $daOther->prepare('SELECT GET_LOCK(' . CUERCODE_DYNAMIC_DAILY_LOCK_NAME_SQL . ', 0) AS `got`');
$daPrefix = CUERCODE_DYNAMIC_DAILY_LOCK_PREFIX;
$daOtherStmt->bind_param('s', $daPrefix);
$daOtherStmt->execute();
$daOtherGot = (int) $daOtherStmt->get_result()->fetch_assoc()['got'];
$daOtherStmt->close();
daCheck($daOtherGot === 1, 'Low 3: ...and the daily job of ANOTHER database on the same server (alpha, beta, live) can take its own at the same time');
$daOther->query('DROP DATABASE IF EXISTS `' . $daOtherDbName . '`');
$daOther->close();
dynamicQrDailyLock(false);

// 🧹 Low 4: a code suspended while still "pending" is never made live by the tidy step.
$daOutP  = createDynamicRedirectForOwner($daCarol, 'https://carol-pending.example/', daOptions());
$daCodeP = (int) $daOutP['row']['redirectID'];
$daRowP  = daCode($daCodeP);
daExec("UPDATE `tblQRRedirects` SET `syncState` = 'pending', `updatedAt` = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE `redirectID` = ?", 'i', [$daCodeP]);
dynamicQrSuspend($daCodeP, ['type' => 'admin', 'admin' => $daAdminRow], 'Admin test: suspended while pending', daOptions(['notify' => false, 'applyNow' => false]));
$daTidy = dynamicQrTidyPendingRows(daOptions(['staleMinutes' => 0]));
daCheck($daTidy['ok'] && daRemote($daRowP) === 'https://cuercode.net/unavailable/?code=' . $daRowP['shortCode'], 'Low 4: the tidy step settles a suspended pending code pointing at the neutral page, never at its destination (' . daRemote($daRowP) . ')');
dynamicQrApplyPendingSuspensions(daOptions());

// 🔍 Low 5: the comparison with Go2My.Link looks at the codes compared longest ago first.
daExec('UPDATE `tblQRRedirects` SET `monitorComparedAt` = NULL');
$daFirst  = dynamicQrCompareWithGo2MyLink(daOptions(['cap' => 2]));
$daStamped = (int) daRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `monitorComparedAt` IS NOT NULL')[0]['c'];
$daSecond = dynamicQrCompareWithGo2MyLink(daOptions(['cap' => 2]));
$daStampedAgain = (int) daRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `monitorComparedAt` IS NOT NULL')[0]['c'];
daCheck($daFirst['compared'] === 2 && $daStamped === 2 && $daSecond['compared'] === 2 && $daStampedAgain === 4, 'Low 5: with room for 2 a run, the next run compares 2 OTHER codes (the oldest compared first), so every code is reached over a few days');

// 🔁 Low 6: takedowns that keep failing cannot block newer ones.
$daStuck = [];
foreach (['stuck-a', 'stuck-b', 'fresh-c'] as $daStuckName) {
    $daStuckOut = createDynamicRedirectForOwner($daBob, 'https://' . $daStuckName . '.example/', daOptions());
    $daStuck[$daStuckName] = (int) $daStuckOut['row']['redirectID'];
}
$GLOBALS['daGo2']['modes'] = ['putDown'];
foreach ($daStuck as $daStuckId) {
    dynamicQrSuspend($daStuckId, ['type' => 'system', 'label' => 'test'], 'Test: Go2My.Link refuses', daOptions(['notify' => false, 'applyNow' => false]));
}
daExec('UPDATE `tblQRRedirects` SET `suspendedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR) WHERE `redirectID` IN (?, ?)', 'ii', [$daStuck['stuck-a'], $daStuck['stuck-b']]);
dynamicQrApplyPendingSuspensions(daOptions(['batch' => 2]));
$GLOBALS['daGo2']['modes'] = [];
$daRetry = dynamicQrApplyPendingSuspensions(daOptions(['batch' => 1]));
daCheck($daRetry['applied'] === 1 && daCode($daStuck['fresh-c'])['suspensionAppliedAt'] !== null && daCode($daStuck['stuck-a'])['suspensionAppliedAt'] === null, 'Low 6: after the two oldest failed, the next run (room for 1) tries the newer takedown that was never tried, not the same two again');
dynamicQrApplyPendingSuspensions(daOptions());

// ==============================================================================
// N. Round-nine review, Medium 1: a held link never proved ours is never changed
// ==============================================================================
echo PHP_EOL . 'N. A held code whose link is not proved ours: suspended here, flagged, never sent' . PHP_EOL;
foreach (['link_not_proven', 'code_mismatch', 'already_linked', 'code_not_kept'] as $daHeldReason) {
    $daHeldOut = createDynamicRedirectForOwner($daBob, 'https://held-' . str_replace('_', '-', $daHeldReason) . '.example/', daOptions());
    $daHeldId  = (int) $daHeldOut['row']['redirectID'];
    $daHeldRow = daCode($daHeldId);
    // 🎭 Go2My.Link's link under this code is SOMEONE ELSE's (the state the create and tidy flows give a found link today).
    $GLOBALS['daGo2']['links'][strtolower((string) $daHeldRow['shortCode'])]['destination'] = 'https://other-team.example/menu';
    daExec("UPDATE `tblQRRedirects` SET `syncState` = 'unconfirmed', `lastSyncError` = ? WHERE `redirectID` = ?", 'si', [$daHeldReason, $daHeldId]);
    $GLOBALS['daGo2']['requests'] = [];
    $daBefore = daLastEmailId();
    $daHeldSuspend = dynamicQrSuspend($daHeldId, ['type' => 'admin', 'admin' => $daAdminRow], 'Admin test: held link', daOptions());
    $daHeldNow = daRows('SELECT `suspendedAt`, `suspensionAppliedAt`, `syncState`, `lastSyncError` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$daHeldId])[0];
    daCheck($daHeldSuspend['outcome'] === 'suspended' && $daHeldSuspend['applied'] === 'needs_admin' && $daHeldNow['suspendedAt'] !== null && $daHeldNow['suspensionAppliedAt'] === null && $daHeldNow['lastSyncError'] === $daHeldReason, $daHeldReason . ': suspended HERE, not marked "applied", the held reason kept');
    daCheck(!in_array('PUT urls/' . $daHeldRow['shortCode'], $GLOBALS['daGo2']['requests'], true) && daRemote($daHeldRow) === 'https://other-team.example/menu', $daHeldReason . ': NOTHING sent to Go2My.Link: the other link still goes where it went');
    $daHeldMail = daEmails('abuse@cuercode.net', $daBefore);
    $daHeldWords = dynamicQrHeldLinkNote(daCode($daHeldId) + ['lastSyncError' => $daHeldReason, 'syncState' => 'unconfirmed']);
    daCheck($daHeldWords !== '' && count($daHeldMail) === 1 && str_contains((string) $daHeldMail[0]['paramsJSON'], 'Go2My.Link dashboard') && ($daHeldReason !== 'code_not_kept' || str_contains($daHeldWords, 'under another short code')), $daHeldReason . ': flagged for an admin on the Go2My.Link dashboard, in the abuse-mailbox email' . ($daHeldReason === 'code_not_kept' ? ' (saying the live link may be under another code)' : ''));
    $daHeldCron = dynamicQrApplyPendingSuspensions(daOptions());
    daCheck($daHeldCron['ok'] && !in_array('PUT urls/' . $daHeldRow['shortCode'], $GLOBALS['daGo2']['requests'], true) && daCode($daHeldId)['suspensionAppliedAt'] === null, $daHeldReason . ': the every-minute step does not send it either');
    $daHeldLift = dynamicQrRestore($daHeldId, $daAdminRow, 'Checked on the dashboard', daOptions());
    daCheck($daHeldLift['ok'] && daCode($daHeldId)['suspendedAt'] === null && !in_array('PUT urls/' . $daHeldRow['shortCode'], $GLOBALS['daGo2']['requests'], true) && daRemote($daHeldRow) === 'https://other-team.example/menu' && str_contains($daHeldLift['message'], 'NOT changed'), $daHeldReason . ': a lift changes only CueRCode\'s row, never the other link, and says so');
}
// ✅ A held link proved ours (the QR id matched; only the domain could not be confirmed) is still taken down.
$daProvedOut = createDynamicRedirectForOwner($daBob, 'https://held-proved.example/', daOptions());
$daProvedId  = (int) $daProvedOut['row']['redirectID'];
daExec("UPDATE `tblQRRedirects` SET `syncState` = 'unconfirmed', `lastSyncError` = 'domain_unconfirmed' WHERE `redirectID` = ?", 'i', [$daProvedId]);
$daProved = dynamicQrSuspend($daProvedId, ['type' => 'admin', 'admin' => $daAdminRow], 'Admin test: held but ours', daOptions(['notify' => false]));
daCheck($daProved['applied'] === 'applied' && daRemote(daCode($daProvedId)) === 'https://cuercode.net/unavailable/?code=' . daCode($daProvedId)['shortCode'], 'a held link that IS proved ours (domain_unconfirmed) is still taken down on Go2My.Link');

// ==============================================================================
// 🔐 No secret anywhere, then clean up
// ==============================================================================
$daLogText = (string) file_get_contents($daErrorLog) . implode("\n", $GLOBALS['daLogged']);
daCheck(!str_contains($daLogText, str_repeat('k', 43)) && !str_contains($daLogText, str_repeat('r', 26)), 'no Go2My.Link or Web Risk key in any log line');
@unlink($daErrorLog);

$daCleanup = new \mysqli(daEnv('HOST'), daEnv('USER'), daEnv('PASS'), '', (int) $daPort);
$daCleanup->query('DROP DATABASE IF EXISTS `' . $daDbName . '`');
$daCleanup->close();

echo PHP_EOL . $GLOBALS['daChecks'] . ' checks. ';
if ($GLOBALS['daFailures'] === 0) {
    echo 'ALL CHECKS PASSED' . PHP_EOL;
    exit(0);
}
echo $GLOBALS['daFailures'] . ' CHECK(S) FAILED' . PHP_EOL;
exit(1);
