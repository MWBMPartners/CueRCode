<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: dynamic QR create, change, switch off (WP4c, #166)
 * ==============================================================================
 *
 * Path: tests/integration/dynamic_qr_real_mysql.php
 *
 * Proves, against a real MySQL or MariaDB server, the parts that need one:
 *
 *   A  set-up: install.sql, seed_data.sql and every upgrade (0007 included)
 *   B  who may make a code: a confirmed email, an active account, the master
 *      switch on, Go2My.Link set up - and nothing is saved or sent otherwise
 *   C  a working create: the row, the chosen short code, the destination in
 *      Go2My.Link's stored form, "active", what Go2My.Link was sent
 *   D  the limit: 3 on Free; failures never count, waiting and held codes
 *      and switched-off codes do; a person's own number only raises it
 *   E  requests at the same moment (6 processes) never pass the limit
 *   F  the per-person lock busy: refused, nothing saved
 *   G  lost answers: held ("unconfirmed") or waiting ("pending"), never
 *      printed; the cron tidy step settles waiting codes; it refuses on the
 *      command line without a declared site copy (#181)
 *   H  a taken short code is replaced and tried again
 *   I  changes: other people's codes 404 and nothing is sent; Go2My.Link is
 *      changed FIRST; a lost answer is confirmed by a look-up; switch off
 *      points at /unavailable/; switch on goes back; a suspended or waiting
 *      code refuses changes
 *   J  the picture: only an "active" code is ever drawn or downloaded, only
 *      by its owner, and never from typed-in details
 *   K  the admin switch: on only after a passing connection test in the
 *      last hour with no change since; off always
 *   L  the /admin/limits/ screen: find, see, set and remove one person's own
 *      number (the real page, in a child process)
 *   M  real HTTPS against tests/lib/go2mylink_standin_server.php
 *   N  the real HTTP routes, through PHP's built-in web server (stopped at
 *      the end): POST /generate type dynamic_url, GET /download, POST /save,
 *      POST /preview, GET and PATCH /qrcodes/{uuid}/destination - the web
 *      server's curl trusts only the stand-in's throwaway authority
 *
 * Nothing is sent to the real Go2My.Link or anywhere else: a scripted
 * stand-in answers in-process, and section M uses the stand-in server on
 * 127.0.0.1 with a throwaway certificate (stopped at the end).
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_". Connection details
 *    come only from CUERCODE_IT_DB_* environment variables.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_dynamic CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/dynamic_qr_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-28 (WP4c, #166)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$dqSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $dqKey
 * @return string
 */
function dqEnv(string $dqKey): string
{
    $dqValue = getenv('CUERCODE_IT_DB_' . $dqKey);
    if ($dqValue === false) {
        return '';
    }
    return $dqValue;
}

/**
 * 🔌 Define the database constants the site's start-up reads.
 *
 * @param string $dqDbName
 * @return void
 */
function dqDefineDatabase(string $dqDbName): void
{
    $dqPort = dqEnv('PORT');
    if ($dqPort === '') {
        $dqPort = '3306';
    }
    define('DB_HOST', dqEnv('HOST'));
    define('DB_PORT', (int) $dqPort);
    define('DB_USER', dqEnv('USER'));
    define('DB_PASS', dqEnv('PASS'));
    define('DB_NAME', $dqDbName);
    $dqKey = getenv('CUERCODE_IT_ENCRYPTION_KEY');
    if ($dqKey === false || $dqKey === '') {
        $dqKey = bin2hex(random_bytes(16));
    }
    define('ENCRYPTION_KEY', $dqKey);
    // 🔐 Used only while section K has encryption on (decision 0132).
    define('CUERCODE_CONTENT_KEYS', ['first' => bin2hex(random_bytes(32))]);
}

// ==============================================================================
// 🎭 A scripted Go2My.Link, in-process (answers in Go2My.Link's own shapes)
// ==============================================================================
$GLOBALS['dqFake'] = ['links' => [], 'uuids' => [], 'modes' => [], 'requests' => [], 'delayMs' => 0, 'forcedCode' => ''];

/**
 * 🎭 Set the stand-in's behaviour (and optionally forget its links).
 *
 * @param array<int, string> $dqModes
 * @param bool               $dqForget
 * @return void
 */
function dqFakeModes(array $dqModes, bool $dqForget = false): void
{
    $GLOBALS['dqFake']['modes']    = $dqModes;
    $GLOBALS['dqFake']['requests'] = [];
    if ($dqForget) {
        $GLOBALS['dqFake']['links'] = [];
        $GLOBALS['dqFake']['uuids'] = [];
    }
}

/**
 * 🧾 The requests the stand-in received, as "METHOD route".
 *
 * @return array<int, string>
 */
function dqFakeSeen(): array
{
    return $GLOBALS['dqFake']['requests'];
}

/**
 * 🎭 The transport fn_go2mylink.php calls instead of the network.
 *
 * @param array $dqRequest From go2mylinkBuildRequest()
 * @param int   $dqTimeout
 * @return array A transport reply
 */
function dqFakeTransport(array $dqRequest, int $dqTimeout): array
{
    $dqFake   = &$GLOBALS['dqFake'];
    $dqModes  = $dqFake['modes'];
    $dqRoute  = substr((string) $dqRequest['url'], strlen('https://go2my.test/api/v1/'));
    $dqMethod = (string) $dqRequest['method'];
    $dqFake['requests'][] = $dqMethod . ' ' . $dqRoute;

    $dqJson = static function (int $dqStatus, array $dqBody): array {
        return ['ok' => true, 'status' => $dqStatus, 'body' => (string) json_encode($dqBody), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
    };
    $dqOk = static function (array $dqData) use ($dqJson): array {
        return $dqJson(200, ['status' => 'success', 'data' => $dqData]);
    };
    $dqErr = static function (int $dqStatus, string $dqMessage, ?string $dqField = null) use ($dqJson): array {
        return $dqJson($dqStatus, ['status' => 'error', 'error' => ['code' => $dqStatus, 'message' => $dqMessage, 'field' => $dqField]]);
    };
    $dqLost = ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 28, 'tooLarge' => false, 'sent' => true];
    $dqDown = ['ok' => false, 'status' => 0, 'body' => '', 'retryAfter' => 0, 'errno' => 7, 'tooLarge' => false, 'sent' => false];
    $dqRow = static function (array $dqLink) use ($dqModes): array {
        $dqOut = ['short_code' => $dqLink['code'], 'destination_url' => $dqLink['destination'], 'title' => null, 'is_active' => true, 'click_count' => 5,
                  'created_at' => '2026-11-28 10:00:00', 'updated_at' => '2026-11-28 10:00:00', 'start_date' => null, 'end_date' => null];
        if (in_array('lookupGivesUrl', $dqModes, true)) {
            $dqOut['short_url'] = 'https://QRmy.Link/' . $dqLink['code'];
        }
        // 🆔 Go2My.Link issue #276 done in full: the look-up also gives the QR id.
        if (in_array('lookupGivesQrId', $dqModes, true)) {
            $dqOut['qr_code_external_uuid'] = $dqLink['uuid'];
        }
        return $dqOut;
    };

    if ($dqFake['delayMs'] > 0) {
        usleep($dqFake['delayMs'] * 1000);
    }
    if (in_array('down', $dqModes, true)) {
        return $dqDown;
    }

    $dqBody = json_decode((string) $dqRequest['body'], true);
    $dqCode = '';
    if (preg_match('#^urls/([A-Za-z0-9_-]+)$#', $dqRoute, $dqMatch) === 1) {
        $dqCode = $dqMatch[1];
    }

    if ($dqMethod === 'POST' && $dqRoute === 'urls') {
        if (in_array('rejectCreate', $dqModes, true)) {
            return $dqErr(422, 'That destination is not permitted.', 'destination_url');
        }
        // ⏳ Third Codex review: the first create's answer is lost and the
        //    link is not visible YET (still being made); the second try is
        //    then answered "code taken".
        if (in_array('loseCreateNotYet', $dqModes, true)) {
            $dqFake['modes'] = array_values(array_merge(array_diff($dqModes, ['loseCreateNotYet']), ['takenOnce']));
            return $dqLost;
        }
        if (in_array('takenOnce', $dqModes, true)) {
            $dqFake['modes'] = array_values(array_diff($dqModes, ['takenOnce']));
            return $dqErr(409, 'That alias is already taken. Please choose another.', 'custom_code');
        }
        $dqUuid = strtolower((string) $dqBody['qr_external_uuid']);
        if (isset($dqFake['uuids'][$dqUuid])) {
            return $dqErr(409, 'That QR code is already linked to a short URL.', 'qr_external_uuid');
        }
        $dqNew = (string) $dqBody['custom_code'];
        // 🧩 Round-seven review, Info 6: Go2My.Link ignores our code (its
        //    "CueRCode chooses the code" setting off) and picks its own.
        if (in_array('ignoreCode', $dqModes, true)) {
            $dqNew = (string) $dqFake['forcedCode'];
        }
        if (isset($dqFake['links'][strtolower($dqNew)])) {
            return $dqErr(409, 'That alias is already taken. Please choose another.', 'custom_code');
        }
        $dqFake['links'][strtolower($dqNew)] = ['code' => $dqNew, 'destination' => (string) $dqBody['destination_url'], 'uuid' => $dqUuid, 'qrId' => (int) $dqBody['qr_external_id']];
        $dqFake['uuids'][$dqUuid] = $dqNew;
        if (in_array('loseCreate', $dqModes, true)) {
            return $dqLost;
        }
        return $dqJson(201, ['status' => 'success', 'data' => ['short_code' => $dqNew, 'short_url' => 'https://QRmy.Link/' . $dqNew, 'qr_code_external_uuid' => $dqUuid]]);
    }

    if ($dqMethod === 'GET' && $dqCode !== '') {
        if (in_array('lookupDown', $dqModes, true)) {
            return $dqLost;
        }
        if (!isset($dqFake['links'][strtolower($dqCode)])) {
            return $dqErr(404, 'No such short URL in this account.');
        }
        return $dqOk($dqRow($dqFake['links'][strtolower($dqCode)]));
    }

    if ($dqMethod === 'PUT' && $dqCode !== '') {
        if (in_array('updateDown', $dqModes, true)) {
            return $dqDown;
        }
        if (!isset($dqFake['links'][strtolower($dqCode)])) {
            return $dqErr(404, 'No such short URL in this account.');
        }
        // 🔀 Round-seven review, Low 5 (P16, P23): Go2My.Link answers 200 but
        //    the link goes somewhere else (and a look-up says so too).
        if (in_array('putElsewhere', $dqModes, true)) {
            $dqFake['links'][strtolower($dqCode)]['destination'] = 'https://elsewhere.example/';
            return $dqOk($dqRow($dqFake['links'][strtolower($dqCode)]));
        }
        $dqFake['links'][strtolower($dqCode)]['destination'] = (string) $dqBody['destination_url'];
        // 🧭 Round-seven review, Low 4 (P8): someone else changes the row here
        //    while the change is on Go2My.Link (not a suspension).
        if (in_array('putThenUnconfirm', $dqModes, true)) {
            $dqStmt = getDB()->prepare("UPDATE `tblQRRedirects` SET `syncState` = 'unconfirmed' WHERE `shortCode` = ?");
            $dqStmt->bind_param('s', $dqCode);
            $dqStmt->execute();
            $dqStmt->close();
        }
        if (in_array('loseUpdate', $dqModes, true)) {
            return $dqLost;
        }
        // 🚦 Third Codex review: a gateway in front of Go2My.Link answers 503
        //    AFTER passing the change on (it was made).
        if (in_array('gateway503', $dqModes, true)) {
            return ['ok' => true, 'status' => 503, 'body' => '<html><body>503 Service Unavailable</body></html>', 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
        }
        return $dqOk($dqRow($dqFake['links'][strtolower($dqCode)]));
    }

    return $dqErr(404, 'The requested endpoint does not exist.');
}

/**
 * ⚙️ The options every flow is given in this script: the stand-in's settings.
 *
 * @param array<string, mixed> $dqExtra
 * @return array<string, mixed>
 */
function dqOptions(array $dqExtra = []): array
{
    return array_merge([
        'go2mylink' => [
            'settings'  => [
                'apiBaseUrl'    => 'https://go2my.test/api/v1',
                'apiKey'        => 'g2ml_ItTestAb_' . str_repeat('k', 43),
                'keyUnreadable' => false,
                'timeout'       => 2,
                'shortLinkBase' => 'https://QRmy.Link',
                'problem'       => '',
            ],
            'transport' => 'dqFakeTransport',
            'logger'    => static function (string $dqLine): void {
                $GLOBALS['dqLogged'][] = $dqLine;
            },
        ],
        // 🛡️ #183 Medium 3: with no working link-safety check every create is
        //    refused (decision 0029), so the flows get a stand-in Web Risk
        //    that always answers "not listed". Nothing is sent to Google.
        'linkSafety' => [
            'settings'  => ['providers' => ['webrisk' => ['key' => 'AIzaItTestKey' . str_repeat('s', 26), 'unreadable' => false]], 'timeout' => 2, 'listProblem' => ''],
            'transport' => static function (array $dqRequest, int $dqTimeout): array {
                return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
            },
            'cache'     => static function (string $dqUrl): ?array {
                return null;
            },
        ],
    ], $dqExtra);
}
$GLOBALS['dqLogged'] = [];

$dqArguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD mode 1: one create, at the same moment as others (scenario E)
// php <this file> --child-create <db> <userID>
// ==============================================================================
if (isset($dqArguments[0]) && $dqArguments[0] === '--child-create') {
    if (!isset($dqArguments[1], $dqArguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $dqArguments[1]) !== 1) {
        exit(9);
    }
    dqDefineDatabase($dqArguments[1]);
    require_once $dqSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
    restore_error_handler();
    restore_exception_handler();
    // 🐢 Each Go2My.Link answer takes 300 ms, so the requests overlap.
    $GLOBALS['dqFake']['delayMs'] = 300;
    $dqChild = createDynamicRedirectForOwner((int) $dqArguments[2], 'https://example.com/race', dqOptions());
    echo '@@RESULT@@' . json_encode(['ok' => $dqChild['ok'], 'errorCode' => $dqChild['errorCode']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD mode 1b: delete an account, at the same moment as a create (#190 R1)
// php <this file> --child-erase <db> <userID> <name>
//   The password is the one dqUser() gives <name>; the choice is "switch_off".
// ==============================================================================
if (isset($dqArguments[0]) && $dqArguments[0] === '--child-erase') {
    if (!isset($dqArguments[1], $dqArguments[2], $dqArguments[3]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $dqArguments[1]) !== 1 || preg_match('/^[a-z0-9]+$/', $dqArguments[3]) !== 1) {
        exit(9);
    }
    dqDefineDatabase($dqArguments[1]);
    require_once $dqSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    restore_error_handler();
    restore_exception_handler();
    $dqChild = eraseUserAccount((int) $dqArguments[2], 'Dq-pass-' . $dqArguments[3], true, 'switch_off', dqOptions(['commandLine' => false]));
    echo '@@RESULT@@' . json_encode(['ok' => $dqChild['success'], 'errorCode' => $dqChild['errorCode']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD mode 2: render the REAL /admin/limits/ page (scenario L)
// php <this file> --render-limits <db> <base64 json {userID, token, method, get, post, reauth, csrf}>
// ==============================================================================
if (isset($dqArguments[0]) && $dqArguments[0] === '--render-limits') {
    if (!isset($dqArguments[1], $dqArguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $dqArguments[1]) !== 1) {
        exit(9);
    }
    $dqRequest = json_decode((string) base64_decode($dqArguments[2], true), true);
    dqDefineDatabase($dqArguments[1]);
    $_SERVER['HTTP_HOST']       = 'cuercode.test';
    $_SERVER['REQUEST_METHOD']  = $dqRequest['method'];
    $_SERVER['REQUEST_URI']     = '/admin/limits/';
    $_SERVER['SCRIPT_NAME']     = '/admin/limits/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $dqSiteRoot . 'public_html/admin/limits/index.php';
    $_SERVER['REMOTE_ADDR']     = '203.0.113.9';
    $_SERVER['HTTP_USER_AGENT'] = 'integration-test';
    require_once $dqSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('session.save_path', sys_get_temp_dir());
    session_id('cuercode' . bin2hex(random_bytes(8)));
    session_start();
    $_SESSION[CUERCODE_SESSION_TOKEN_KEY]  = $dqRequest['token'];
    $_SESSION[CUERCODE_CSRF_SESSION_KEY]   = $dqRequest['csrf'];
    $_SESSION[CUERCODE_CSRF_TIMESTAMP_KEY] = time();
    if ($dqRequest['reauth'] === true) {
        $_SESSION['cuercode_admin_reauth'] = ['userID' => (int) $dqRequest['userID'], 'sessionHash' => hash('sha256', (string) $dqRequest['token']), 'confirmedAt' => time(), 'lastUsedAt' => time()];
    }
    $_GET  = $dqRequest['get'];
    $_POST = $dqRequest['post'];
    register_shutdown_function(static function (): void {
        $dqFlash = [];
        if (isset($_SESSION['cuercode_admin_flash'])) {
            $dqFlash = $_SESSION['cuercode_admin_flash'];
        }
        echo PHP_EOL . '@@STATE@@' . json_encode(['flash' => $dqFlash, 'status' => http_response_code()]) . PHP_EOL;
    });
    require $dqSiteRoot . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'limits' . DIRECTORY_SEPARATOR . 'index.php';
    exit(0);
}

// ==============================================================================
// 👶 CHILD mode 3: render a REAL member page (scenarios O and P)
// php <this file> --render-page <db> <base64 json {page, token, method, get, post, csrf}>
//   page: a path under public_html/ ending in index.php (for example
//   account/dynamic-codes/index.php); token '' = not signed in.
// ==============================================================================
if (isset($dqArguments[0]) && $dqArguments[0] === '--render-page') {
    if (!isset($dqArguments[1], $dqArguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $dqArguments[1]) !== 1) {
        exit(9);
    }
    $dqRequest = json_decode((string) base64_decode($dqArguments[2], true), true);
    if (!is_array($dqRequest) || preg_match('#^([a-z0-9-]+/)*[a-z0-9-]+\.php$#', (string) $dqRequest['page']) !== 1) {
        exit(9);
    }
    dqDefineDatabase($dqArguments[1]);
    $dqPagePath = '/' . substr((string) $dqRequest['page'], 0, -strlen('index.php'));
    if (basename((string) $dqRequest['page']) !== 'index.php') {
        $dqPagePath = '/' . substr((string) $dqRequest['page'], 0, -strlen('.php'));
    }
    $_SERVER['HTTP_HOST']       = 'cuercode.test';
    $_SERVER['REQUEST_METHOD']  = $dqRequest['method'];
    $_SERVER['REQUEST_URI']     = $dqPagePath;
    $_SERVER['SCRIPT_NAME']     = '/' . $dqRequest['page'];
    $_SERVER['SCRIPT_FILENAME'] = $dqSiteRoot . 'public_html/' . $dqRequest['page'];
    $_SERVER['REMOTE_ADDR']     = '203.0.113.9';
    $_SERVER['HTTP_USER_AGENT'] = 'integration-test';
    require_once $dqSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('session.save_path', sys_get_temp_dir());
    session_id('cuercode' . bin2hex(random_bytes(8)));
    session_start();
    if ((string) $dqRequest['token'] !== '') {
        $_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $dqRequest['token'];
    }
    $_SESSION[CUERCODE_CSRF_SESSION_KEY]   = $dqRequest['csrf'];
    $_SESSION[CUERCODE_CSRF_TIMESTAMP_KEY] = time();
    $_GET  = $dqRequest['get'];
    $_POST = $dqRequest['post'];
    register_shutdown_function(static function (): void {
        $dqType = '';
        foreach (headers_list() as $dqHeader) {
            if (stripos($dqHeader, 'Content-Type:') === 0) {
                $dqType = trim(substr($dqHeader, 13));
            }
        }
        echo PHP_EOL . '@@STATE@@' . json_encode(['status' => http_response_code(), 'type' => $dqType]) . PHP_EOL;
    });
    chdir(dirname((string) $_SERVER['SCRIPT_FILENAME']));
    require (string) $_SERVER['SCRIPT_FILENAME'];
    exit(0);
}

// ==============================================================================
// 🛡️ Safety, then a fresh database
// ==============================================================================
$dqDbName = dqEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $dqDbName) !== 1) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (dqEnv('HOST') === '' || dqEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$dqPort = dqEnv('PORT');
if ($dqPort === '') {
    $dqPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dqServer   = null;
$dqDeadline = microtime(true) + 120;
$dqLastErr  = '';
while ($dqServer === null && microtime(true) < $dqDeadline) {
    try {
        $dqServer = new \mysqli(dqEnv('HOST'), dqEnv('USER'), dqEnv('PASS'), '', (int) $dqPort);
    } catch (\Throwable $dqError) {
        $dqLastErr = $dqError->getMessage();
        usleep(500000);
    }
}
if ($dqServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $dqLastErr . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $dqServer->server_info . PHP_EOL;

$dqServer->query('DROP DATABASE IF EXISTS `' . $dqDbName . '`');
$dqServer->query('CREATE DATABASE `' . $dqDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$dqServer->select_db($dqDbName);
foreach (['install.sql', 'seed_data.sql'] as $dqSqlFile) {
    $dqServer->multi_query((string) file_get_contents($dqSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $dqSqlFile));
    do {
        $dqStored = $dqServer->store_result();
        if ($dqStored instanceof \mysqli_result) {
            $dqStored->free();
        }
    } while ($dqServer->more_results() && $dqServer->next_result());
}
$dqServer->close();

$dqErrorLog = tempnam(sys_get_temp_dir(), 'cuercode_it_dq_');
ini_set('log_errors', '1');
ini_set('error_log', $dqErrorLog);

dqDefineDatabase($dqDbName);
require_once $dqSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin_settings.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin_limits.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_generate.php';
restore_error_handler();
ini_set('display_errors', 'stderr');
set_exception_handler(static function (\Throwable $dqError): void {
    fwrite(STDERR, 'Integration check crashed: ' . get_class($dqError) . ': ' . $dqError->getMessage() . ' at ' . $dqError->getFile() . ':' . $dqError->getLine() . PHP_EOL);
    exit(1);
});
$_SERVER['REMOTE_ADDR']     = '203.0.113.60';
$_SERVER['HTTP_USER_AGENT'] = 'integration-check';

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$GLOBALS['dqFailures'] = 0;
$GLOBALS['dqChecks']   = 0;

/**
 * ✅ One check.
 *
 * @param bool   $dqPassed
 * @param string $dqWhat
 * @return void
 */
function dqCheck(bool $dqPassed, string $dqWhat): void
{
    $GLOBALS['dqChecks']++;
    if (!$dqPassed) {
        $GLOBALS['dqFailures']++;
        echo '    FAIL ' . $dqWhat . PHP_EOL;
        return;
    }
    echo '    ok   ' . $dqWhat . PHP_EOL;
}

/**
 * 🖼️ #210 (decision 0080): the full path of a stored picture. From #210 on a
 *    path is kept relative to the uploads folder ("qrcodes/<uuid>.png"); an
 *    empty value stays empty. The file need not exist (the checks below also
 *    prove a file has gone).
 *
 * @param string $dqStored The qrFilePath value
 * @return string
 */
function dqPicturePath(string $dqStored): string
{
    if ($dqStored === '' || str_starts_with($dqStored, '/')) {
        return $dqStored;
    }
    return CUERCODE_UPLOADS_DIR . str_replace('/', DIRECTORY_SEPARATOR, $dqStored);
}

/**
 * 🗄️ Rows from a query.
 *
 * @param string $dqSql
 * @param string $dqTypes
 * @param array  $dqParams
 * @return array<int, array<string, mixed>>
 */
function dqRows(string $dqSql, string $dqTypes = '', array $dqParams = []): array
{
    $dqStmt = dbQuery($dqSql, $dqTypes, $dqParams);
    $dqOut  = $dqStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $dqStmt->close();
    return $dqOut;
}

/**
 * 🗄️ Run a statement.
 *
 * @param string $dqSql
 * @param string $dqTypes
 * @param array  $dqParams
 * @return void
 */
function dqExec(string $dqSql, string $dqTypes = '', array $dqParams = []): void
{
    $dqStmt = dbQuery($dqSql, $dqTypes, $dqParams);
    $dqStmt->close();
}

/**
 * 👤 A new account; returns its number.
 *
 * @param string $dqName
 * @param string $dqStatus
 * @param bool   $dqVerified
 * @param int    $dqRole
 * @return int
 */
function dqUser(string $dqName, string $dqStatus = 'active', bool $dqVerified = true, int $dqRole = 3): int
{
    $dqEmail = 'dq-' . $dqName . '@dq.cuercode.invalid';
    $dqVerifiedAt = null;
    if ($dqVerified) {
        $dqVerifiedAt = '2026-11-01 09:00:00';
    }
    dqExec('INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, ?, ?, ?, ?)', 'ssssis', [$dqEmail, password_hash('Dq-pass-' . $dqName, PASSWORD_DEFAULT), $dqStatus, $dqVerifiedAt, $dqRole, 'DQ ' . $dqName]);
    return (int) dqRows('SELECT `userID` FROM `tblUsers` WHERE `email` = ?', 's', [$dqEmail])[0]['userID'];
}

/**
 * 🔢 This person's rows by state.
 *
 * @param int $dqUserID
 * @return array<string, int>
 */
function dqStates(int $dqUserID): array
{
    $dqOut = [];
    foreach (dqRows('SELECT `syncState`, COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ? GROUP BY `syncState`', 'i', [$dqUserID]) as $dqRow) {
        $dqOut[(string) $dqRow['syncState']] = (int) $dqRow['c'];
    }
    ksort($dqOut);
    return $dqOut;
}

/**
 * 🔢 A setting, straight into the table (and the request cache forgotten).
 *
 * @param string $dqKey
 * @param string $dqValue
 * @return void
 */
function dqSetting(string $dqKey, string $dqValue): void
{
    dqExec('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ?', 'ss', [$dqValue, $dqKey]);
    clearConfigCache();
}

/**
 * 🧹 Forget every cached limit and own number for this request.
 *
 * @param int $dqUserID
 * @return void
 */
function dqForgetLimits(int $dqUserID): void
{
    featuresCacheStore('clear', 'limit_override:' . $dqUserID . ':dynamic_codes');
}

echo 'Connected. Nothing is sent to the real Go2My.Link.' . PHP_EOL;

// ==============================================================================
// A. Set-up
// ==============================================================================
echo PHP_EOL . 'A. Set-up' . PHP_EOL;
$dqUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
dqCheck($dqUpgrade['status'] === 'ok', 'every database upgrade applied (' . (string) $dqUpgrade['status'] . ')');
dqCheck(dynamicQrMasterSwitchOn() === false, 'dynamic codes are switched OFF on a new install');
dqSetting('site_url', 'https://cuercode.net');
dqSetting('dynamic_redirect_base_url', 'https://QRmy.Link');
// ✏️ #193 M2: this script changes one code's address many times on purpose;
//    the per-code daily limit (10 by default) is proved in link_checks_real_mysql.php.
//    The same for decision 0059's undo limits (section U of link_checks_real_mysql.php)
//    and decision 0057's daily allowance of checks (section R there).
foreach (['dynamic_code_changes_per_day', 'dynamic_code_undos_per_day', 'dynamic_code_undos_before_cooling_off', 'link_check_allowance_member_per_day'] as $dqLimitKey) {
    dqExec("INSERT INTO `tblSettings` (`settingGroup`, `settingKey`, `settingValue`, `settingType`, `isSensitive`, `isEditable`, `description`) VALUES ('link_safety', ?, '100', 'integer', 0, 1, 'integration test') ON DUPLICATE KEY UPDATE `settingValue` = '100'", 's', [$dqLimitKey]);
}
clearConfigCache();

$dqAmy     = dqUser('amy');
$dqBob     = dqUser('bob');
$dqPending = dqUser('pend', 'pending', false);
$dqNoEmail = dqUser('noemail', 'active', false);
$dqGone    = dqUser('gone', 'suspended', true);

// ==============================================================================
// B. Who may make a code
// ==============================================================================
echo PHP_EOL . 'B. Who may make a code' . PHP_EOL;
dqFakeModes([], true);
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/menu', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 503 && $dqOut['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE' && dqFakeSeen() === [] && dqStates($dqAmy) === [], 'switched off (the default): 503 DYNAMIC_QR_UNAVAILABLE, nothing saved, nothing sent');
dqSetting('dynamic_qr_enabled', '1');
foreach (['pending account, unconfirmed' => $dqPending, 'confirmed? no' => $dqNoEmail, 'suspended account' => $dqGone] as $dqLabel => $dqWho) {
    dqFakeModes([]);
    $dqOut = createDynamicRedirectForOwner($dqWho, 'https://example.com/menu', dqOptions());
    dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 403 && $dqOut['errorCode'] === 'EMAIL_NOT_CONFIRMED' && dqFakeSeen() === [] && dqStates($dqWho) === [], $dqLabel . ': 403 EMAIL_NOT_CONFIRMED, nothing saved, nothing sent');
}
dqFakeModes([]);
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/menu', dqOptions(['go2mylink' => ['settings' => ['problem' => 'not_configured']]]));
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE' && dqStates($dqAmy) === [], 'Go2My.Link not set up: 503 DYNAMIC_QR_UNAVAILABLE before any place is taken');
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://qrmy.link/Zz9yY8x', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 400 && $dqOut['errorCode'] === 'INVALID_DESTINATION' && dqFakeSeen() === [] && dqStates($dqAmy) === [], 'another short link as the destination: 400 INVALID_DESTINATION, nothing saved or sent');
// 🔒 Round-seven review, Low 1, Low 2 and Info 8 (#182), end to end.
foreach (['https://qrmy.link./Zz9yY8x', 'https://alpha.qrmy.link./x', 'https://2130706433/', 'https://metadata.google.internal/', 'https://169.254.169.254./latest'] as $dqRefusedHost) {
    $dqOut = createDynamicRedirectForOwner($dqAmy, $dqRefusedHost, dqOptions());
    dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'INVALID_DESTINATION' && dqFakeSeen() === [] && dqStates($dqAmy) === [], 'Low 1/2: ' . $dqRefusedHost . ' is refused (400), nothing saved or sent');
}
dqSetting('dynamic_redirect_base_url', 'https://links.example.org');
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://links.example.org/Ab3dE9x', dqOptions());
dqSetting('dynamic_redirect_base_url', 'https://QRmy.Link');
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'INVALID_DESTINATION' && dqFakeSeen() === [] && dqStates($dqAmy) === [], 'Info 8: a destination on the configured short-link host (not on the built-in list) is refused');

// ==============================================================================
// C. A working create
// ==============================================================================
echo PHP_EOL . 'C. A working create' . PHP_EOL;
dqFakeModes([]);
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://Example.com/caf é?x=1', dqOptions());
$dqC = $dqOut['row'];
if (!$dqOut['ok']) {
    echo '    (outcome: ' . json_encode([$dqOut['errorCode'], $dqOut['message'], $dqOut['extra'], dqFakeSeen(), $GLOBALS['dqLogged']]) . ')' . PHP_EOL;
}
dqCheck($dqOut['ok'] === true && is_array($dqC) && $dqC['syncState'] === 'active' && dynamicQrRowIsPrintable($dqC), 'made: the row is "active" and may be printed');
dqCheck(preg_match('/^[A-Za-z0-9]{7}$/', (string) $dqC['shortCode']) === 1, 'CueRCode chose a 7-character short code (L1): ' . $dqC['shortCode']);
dqCheck($dqC['destinationURL'] === 'https://example.com/caf%20%C3%A9?x=1', 'the destination is stored in Go2My.Link\'s form (#181 Low 3): ' . $dqC['destinationURL']);
dqCheck(dqFakeSeen() === ['POST urls'], 'Go2My.Link was asked once');
$dqFakeLink = $GLOBALS['dqFake']['links'][strtolower((string) $dqC['shortCode'])];
dqCheck($dqFakeLink['uuid'] === $dqC['redirectUUID'] && $dqFakeLink['qrId'] === (int) $dqC['redirectID'] && $dqFakeLink['destination'] === $dqC['destinationURL'], 'Go2My.Link holds it with our QR id and the same destination');
dqCheck((int) $dqC['ownerUserID'] === $dqAmy && $dqC['lastSyncError'] === null, 'owned by Amy, no error noted');
$dqView = dynamicQrPublicView($dqC);
dqCheck($dqView['state'] === 'active' && $dqView['short_url'] === 'https://QRmy.Link/' . $dqC['shortCode'], 'what Amy sees: active, https://QRmy.Link/' . $dqC['shortCode']);
// 🔒 Round-seven review, Medium 1 (#182): a non-English website name keeps
//    its letters (as its xn-- form) all the way to Go2My.Link.
$dqIdn = dqUser('idn');
dqFakeModes([]);
$dqOut = createDynamicRedirectForOwner($dqIdn, 'https://bücher.de/menü', dqOptions());
$dqIdnLink = [];
if ($dqOut['ok'] === true) {
    $dqIdnLink = $GLOBALS['dqFake']['links'][strtolower((string) $dqOut['row']['shortCode'])];
}
dqCheck($dqOut['ok'] === true && $dqOut['row']['destinationURL'] === 'https://xn--bcher-kva.de/men%C3%BC' && $dqIdnLink['destination'] === 'https://xn--bcher-kva.de/men%C3%BC', 'Medium 1: https://bücher.de/menü is stored and sent as https://xn--bcher-kva.de/men%C3%BC, never bcher.de');
dqFakeModes([]);
$dqOut = createDynamicRedirectForOwner($dqIdn, 'https://ex ample.com/', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'INVALID_DESTINATION' && dqFakeSeen() === [], 'Medium 1: a space in the website name is refused (400), never joined up, nothing sent');

// ==============================================================================
// D. The limit
// ==============================================================================
echo PHP_EOL . 'D. The limit (Free: 3)' . PHP_EOL;
dqFakeModes(['rejectCreate']);
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/refused', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 422 && $dqOut['errorCode'] === 'LINK_SERVICE_REJECTED', 'Go2My.Link refuses: 422 LINK_SERVICE_REJECTED');
dqFakeModes(['down']);
for ($dqI = 0; $dqI < 5; $dqI++) {
    createDynamicRedirectForOwner($dqAmy, 'https://example.com/down' . $dqI, dqOptions());
}
dqCheck(dqStates($dqAmy) === ['active' => 1, 'failed' => 6], 'one refusal and five "cannot connect" tries are all "failed" (' . json_encode(dqStates($dqAmy)) . ')');
dqCheck(dynamicQrCountHeldCodes($dqAmy) === 1, '...and none of them count: Amy still holds 1');
dqFakeModes([]);
$dqOut2 = createDynamicRedirectForOwner($dqAmy, 'https://example.com/two', dqOptions());
$dqOut3 = createDynamicRedirectForOwner($dqAmy, 'https://example.com/three', dqOptions());
dqCheck($dqOut2['ok'] && $dqOut3['ok'] && dynamicQrCountHeldCodes($dqAmy) === 3, 'two more made: 3 held');
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/four', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 402 && $dqOut['errorCode'] === 'DYNAMIC_CODES_LIMIT_REACHED' && $dqOut['extra']['plan_limit'] === 3 && dqFakeSeen() === ['POST urls', 'POST urls'], 'the 4th: 402 DYNAMIC_CODES_LIMIT_REACHED (limit 3), and Go2My.Link was not asked');
// 🔘 Switching one off does not free a place.
$dqSwitched = dynamicQrChangeForOwner($dqAmy, (string) $dqOut3['row']['redirectUUID'], ['active' => false], dqOptions());
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/four', dqOptions());
dqCheck($dqSwitched['ok'] && !$dqOut['ok'] && $dqOut['errorCode'] === 'DYNAMIC_CODES_LIMIT_REACHED', 'a switched-off code still counts: still 402');
dynamicQrChangeForOwner($dqAmy, (string) $dqOut3['row']['redirectUUID'], ['active' => true], dqOptions());
// 🎚️ A person's own number only raises it (decisions 0031, 0045).
$dqAdminID = dqUser('admin', 'active', true, 1);
$dqAdmin   = ['userID' => $dqAdminID, 'email' => 'dq-admin@dq.cuercode.invalid', 'displayName' => 'DQ admin', 'sessionHash' => '', 'hasPassword' => true];
adminSetUserLimitOverride($dqAdmin, $dqAmy, 'dynamic_codes', 2, 'Lower than the plan');
dqForgetLimits($dqAmy);
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/four', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['extra']['plan_limit'] === 3, 'an own number of 2 never lowers the plan\'s 3');
adminSetUserLimitOverride($dqAdmin, $dqAmy, 'dynamic_codes', 4, 'Approved for the pilot');
dqForgetLimits($dqAmy);
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/four', dqOptions());
dqCheck($dqOut['ok'] && dynamicQrCountHeldCodes($dqAmy) === 4, 'an own number of 4: the 4th is made');
$dqOut = createDynamicRedirectForOwner($dqAmy, 'https://example.com/five', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'DYNAMIC_CODES_LIMIT_REACHED' && $dqOut['extra']['plan_limit'] === 4, '...and the 5th is refused (limit 4)');
// 🚫 A plan without dynamic codes.
dqExec("UPDATE `tblSubscriptionPlans` SET `featuresJSON` = JSON_SET(`featuresJSON`, '$.dynamic_qr', false) WHERE `planKey` = 'free'");
featuresCacheStore('clearAll');
$dqOut = createDynamicRedirectForOwner($dqBob, 'https://example.com/bob', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 402 && $dqOut['errorCode'] === 'FEATURE_NOT_AVAILABLE' && dqStates($dqBob) === [], 'a plan without dynamic_qr: 402 FEATURE_NOT_AVAILABLE, nothing saved');
dqExec("UPDATE `tblSubscriptionPlans` SET `featuresJSON` = JSON_SET(`featuresJSON`, '$.dynamic_qr', true) WHERE `planKey` = 'free'");
featuresCacheStore('clearAll');

// ==============================================================================
// E. Requests at the same moment
// ==============================================================================
echo PHP_EOL . 'E. Six requests at the same moment, limit 3' . PHP_EOL;
$dqRacer = dqUser('racer');
// 🐢 Test database only: every new code row takes 0.4 s to save, so without
//    the per-person lock several requests would count "0 held" at once and
//    all get through. (Removed straight after this scenario.)
getDB()->query('CREATE TRIGGER `trg_dq_slow_insert` BEFORE INSERT ON `tblQRRedirects` FOR EACH ROW SET @dqSlow = SLEEP(0.4)');
$dqProcs = [];
for ($dqI = 0; $dqI < 6; $dqI++) {
    $dqPipes = [];
    $dqProc = proc_open([PHP_BINARY, __FILE__, '--child-create', $dqDbName, (string) $dqRacer], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dqPipes, null, getenv());
    fclose($dqPipes[0]);
    $dqProcs[] = [$dqProc, $dqPipes];
}
$dqChildResults = [];
foreach ($dqProcs as $dqEntry) {
    $dqChildOut = (string) stream_get_contents($dqEntry[1][1]);
    $dqChildErr = (string) stream_get_contents($dqEntry[1][2]);
    fclose($dqEntry[1][1]);
    fclose($dqEntry[1][2]);
    proc_close($dqEntry[0]);
    $dqMarker = strrpos($dqChildOut, '@@RESULT@@');
    if ($dqMarker === false) {
        $dqChildResults[] = 'crash:' . substr($dqChildErr, 0, 200);
        continue;
    }
    $dqDecoded = json_decode(trim(substr($dqChildOut, $dqMarker + 10)), true);
    $dqChildResults[] = $dqDecoded['ok'] ? 'made' : (string) $dqDecoded['errorCode'];
}
sort($dqChildResults);
$dqMade = count(array_filter($dqChildResults, static function (string $dqR): bool {
    return $dqR === 'made';
}));
dqCheck($dqMade === 3 && dynamicQrCountHeldCodes($dqRacer) === 3, 'exactly 3 made, never more (' . implode(', ', $dqChildResults) . ')');
dqCheck(count(array_diff($dqChildResults, ['made', 'DYNAMIC_CODES_LIMIT_REACHED', 'DYNAMIC_LOCK_BUSY'])) === 0, 'the others were refused by the limit or the busy lock');
getDB()->query('DROP TRIGGER `trg_dq_slow_insert`');

// ==============================================================================
// F. The lock busy
// ==============================================================================
echo PHP_EOL . 'F. The per-person lock is busy' . PHP_EOL;
$dqCarl  = dqUser('carl');
$dqOther = new \mysqli(dqEnv('HOST'), dqEnv('USER'), dqEnv('PASS'), $dqDbName, (int) $dqPort);
$dqOther->query("SELECT GET_LOCK('" . CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $dqCarl . "', 0)");
dqFakeModes([]);
$dqStarted = microtime(true);
$dqOut = createDynamicRedirectForOwner($dqCarl, 'https://example.com/carl', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 429 && $dqOut['errorCode'] === 'DYNAMIC_LOCK_BUSY' && $dqOut['retryAfter'] === 2 && dqStates($dqCarl) === [] && dqFakeSeen() === [], 'another request holds the lock: 429 DYNAMIC_LOCK_BUSY (Retry-After 2) after waiting ' . round(microtime(true) - $dqStarted, 1) . ' s; nothing saved or sent');
$dqOther->query("SELECT RELEASE_LOCK('" . CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $dqCarl . "')");
$dqOther->close();
$dqOut = createDynamicRedirectForOwner($dqCarl, 'https://example.com/carl', dqOptions());
dqCheck($dqOut['ok'], 'once it is let go, the create works');

// ==============================================================================
// G. Lost answers, and the tidy step
// ==============================================================================
echo PHP_EOL . 'G. Lost answers and the cron tidy step' . PHP_EOL;
$dqDee = dqUser('dee');
dqFakeModes(['loseCreate']);
$dqOut = createDynamicRedirectForOwner($dqDee, 'https://example.com/held', dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 503 && $dqOut['errorCode'] === 'LINK_NOT_CONFIRMED' && dqStates($dqDee) === ['unconfirmed' => 1], 'answer lost, look-up finds it but cannot confirm the domain (#276): 503, held as "unconfirmed"');
dqCheck(dqFakeSeen() === ['POST urls', 'GET urls/' . dqRows('SELECT `shortCode` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$dqDee])[0]['shortCode']], 'it was looked up by its code before anything was tried again');
dqFakeModes(['loseCreate', 'lookupDown']);
$dqOut = createDynamicRedirectForOwner($dqDee, 'https://example.com/waiting', dqOptions());
$dqWaiting = fetchRedirectRowByUuid((string) $dqOut['extra']['redirect_uuid']);
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'LINK_NOT_CONFIRMED' && $dqWaiting['syncState'] === 'pending', 'answer lost and the look-up lost too: "pending" (not known)');
dqCheck(dynamicQrCountHeldCodes($dqDee) === 2, 'held and waiting codes both count (2)');
dqCheck(!dynamicQrRowIsPrintable($dqWaiting), '...and neither may be printed');
// 🧹 A pending row that Go2My.Link never made.
dqExec("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`) VALUES (?, 'NeverMd', 'pending', ?, 'https://example.com/never')", 'si', [dynamicQrNewUuid(), $dqDee]);
dqFakeModes([]);
$dqTidy = dynamicQrTidyPendingRows(dqOptions(['siteCopy' => 'live']));
dqCheck($dqTidy['ok'] && $dqTidy['looked'] === 0 && dqFakeSeen() === [], 'codes waiting for less than 10 minutes are left alone');
dqExec("UPDATE `tblQRRedirects` SET `updatedAt` = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE `syncState` = 'pending'");
$dqTidy = dynamicQrTidyPendingRows(dqOptions(['siteCopy' => 'unknown']));
dqCheck($dqTidy['ok'] && $dqTidy['skipped'] === 'copy_unknown' && $dqTidy['waiting'] === 2 && dqFakeSeen() === [], '#181 Low 4: on the command line with no declared site copy, nothing is sent (copy_unknown)');
dqCheck(str_contains(implode(' ', dynamicQrTidyLines($dqTidy)), 'CUERCODE_SITE_COPY=live'), '...and the cron output says how to declare it');
dqFakeModes(['lookupDown']);
$dqTidy = dynamicQrTidyPendingRows(dqOptions(['siteCopy' => 'live']));
dqCheck($dqTidy['looked'] === 2 && $dqTidy['waiting'] === 2 && dqStates($dqDee)['pending'] === 2, 'the look-up still cannot answer: both stay pending (still counted)');
dqExec("UPDATE `tblQRRedirects` SET `updatedAt` = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE `syncState` = 'pending'");
dqFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$dqTidy = dynamicQrTidyPendingRows(dqOptions(['siteCopy' => 'live']));
dqCheck($dqTidy['looked'] === 2 && $dqTidy['failed'] === 1 && $dqTidy['active'] === 1, 'settled: the one Go2My.Link never made is "failed", the one it made is "active" (' . json_encode($dqTidy) . ')');
dqCheck(fetchRedirectRowByUuid((string) $dqWaiting['redirectUUID'])['syncState'] === 'active' && count(array_keys($GLOBALS['dqFake']['uuids'], (string) $dqWaiting['shortCode'], true)) === 1, '...without making a second link (the same code and QR id)');
dqCheck(dynamicQrCountHeldCodes($dqDee) === 2, 'the code that was never made no longer counts');
// 🆔 Third Codex review (lead triage): a found link the look-up cannot prove
//    ours (no QR id, as today) is held for review - never claimed or changed,
//    even when it points somewhere else.
$dqJo = dqUser('jo');
dqFakeModes(['loseCreate', 'lookupDown']);
$dqOut = createDynamicRedirectForOwner($dqJo, 'https://example.com/jo', dqOptions());
$dqJoRow = fetchRedirectRowByUuid((string) $dqOut['extra']['redirect_uuid']);
$GLOBALS['dqFake']['links'][strtolower((string) $dqJoRow['shortCode'])]['destination'] = 'https://someone-else.example/';
dqExec("UPDATE `tblQRRedirects` SET `updatedAt` = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE `redirectID` = ?", 'i', [(int) $dqJoRow['redirectID']]);
dqFakeModes(['lookupGivesUrl']);
dynamicQrTidyPendingRows(dqOptions(['siteCopy' => 'live']));
$dqJoRow = fetchRedirectRowById((int) $dqJoRow['redirectID']);
dqCheck($dqJoRow['syncState'] === 'unconfirmed' && $dqJoRow['lastSyncError'] === 'link_not_proven' && !in_array('PUT urls/' . $dqJoRow['shortCode'], dqFakeSeen(), true) && $GLOBALS['dqFake']['links'][strtolower((string) $dqJoRow['shortCode'])]['destination'] === 'https://someone-else.example/', 'Codex 3: a found link with no QR id in the look-up: held (link_not_proven), not claimed, and NOT changed on Go2My.Link (' . json_encode(dqFakeSeen()) . ')');
dqCheck(str_contains(implode(' ', dynamicQrTidyLines($dqTidy)), '1 working') && !str_contains(implode(' ', dynamicQrTidyLines($dqTidy)), 'example.com'), 'the cron line gives counts only, never an address');

// ==============================================================================
// H. A taken code
// ==============================================================================
echo PHP_EOL . 'H. A short code already taken on Go2My.Link' . PHP_EOL;
$dqEve = dqUser('eve');
dqFakeModes(['takenOnce']);
$dqOut = createDynamicRedirectForOwner($dqEve, 'https://example.com/eve', dqOptions());
$dqSeenH = dqFakeSeen();
dqCheck($dqOut['ok'] && count($dqSeenH) === 2 && $dqSeenH === ['POST urls', 'POST urls'], 'refused once as taken, a NEW code was stored and sent: made');
dqCheck(dqStates($dqEve) === ['active' => 1], 'one row, active');
// ⏳ Third Codex review: a lost first create, "not found", then "code taken".
$dqIvy = dqUser('ivy');
dqFakeModes(['loseCreateNotYet']);
$dqOut = createDynamicRedirectForOwner($dqIvy, 'https://example.com/ivy', dqOptions());
$dqIvyRow = fetchRedirectRowByUuid((string) ($dqOut['extra']['redirect_uuid'] ?? ''));
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'LINK_NOT_CONFIRMED' && is_array($dqIvyRow) && $dqIvyRow['syncState'] === 'pending' && dqFakeSeen() === ['POST urls', 'GET urls/' . $dqIvyRow['shortCode'], 'POST urls'], 'Codex 3: lost create, not found yet, second try "code taken": kept "pending" under the SAME code (no new code drawn), for the tidy step');
// 🧩 Round-seven review, Info 6 (#182): Go2My.Link picks its own code, and it
//    is one CueRCode already uses for another row (here: Eve's own code).
$dqEveCode = (string) dqRows('SELECT `shortCode` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$dqEve])[0]['shortCode'];
$GLOBALS['dqFake']['forcedCode'] = $dqEveCode;
unset($GLOBALS['dqFake']['links'][strtolower($dqEveCode)]);
dqFakeModes(['ignoreCode']);
$dqOut = createDynamicRedirectForOwner($dqEve, 'https://example.com/eve-two', dqOptions());
$dqClash = fetchRedirectRowByUuid((string) ($dqOut['extra']['redirect_uuid'] ?? ''));
dqCheck(!$dqOut['ok'] && is_array($dqClash) && $dqClash['syncState'] === 'unconfirmed' && $dqClash['lastSyncError'] === 'code_not_kept' && !dynamicQrRowIsPrintable($dqClash), 'Info 6: Go2My.Link\'s own code clashes with another row: held as "unconfirmed" (code_not_kept), never left pending to be marked "failed"');
dqCheck(dynamicQrCountHeldCodes($dqEve) === 2, 'Info 6: ...and it still counts (a live link exists)');
$GLOBALS['dqFake']['links'][strtolower($dqEveCode)] = ['code' => $dqEveCode, 'destination' => 'https://example.com/eve', 'uuid' => '', 'qrId' => 0];

// ==============================================================================
// I. Changes
// ==============================================================================
echo PHP_EOL . 'I. Change, switch off, switch on' . PHP_EOL;
$dqCode = fetchRedirectRowById((int) $dqC['redirectID']);
$dqUuid = (string) $dqCode['redirectUUID'];
$dqKey  = strtolower((string) $dqCode['shortCode']);
dqFakeModes([]);
$dqOut = dynamicQrChangeForOwner($dqBob, $dqUuid, ['destination_url' => 'https://evil.example/'], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 404 && $dqOut['errorCode'] === 'NOT_FOUND' && dqFakeSeen() === [], 'Bob changing Amy\'s code: 404 NOT_FOUND, nothing sent');
$dqOut = dynamicQrChangeForOwner($dqBob, dynamicQrNewUuid(), ['destination_url' => 'https://evil.example/'], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 404, 'an unknown code: the same 404');
dqFakeModes(['updateDown']);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/new'], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 503 && $dqOut['errorCode'] === 'LINK_SERVICE_UNAVAILABLE' && fetchRedirectRowById((int) $dqC['redirectID'])['destinationURL'] === $dqCode['destinationURL'], 'Go2My.Link down: 503 "try again later" and NOTHING changed here');
dqFakeModes([]);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/new'], dqOptions());
dqCheck($dqOut['ok'] && dqFakeSeen() === ['PUT urls/' . $dqCode['shortCode']] && $GLOBALS['dqFake']['links'][$dqKey]['destination'] === 'https://example.com/new', 'a new destination: sent to Go2My.Link first');
dqCheck($dqOut['row']['destinationURL'] === 'https://example.com/new' && $dqOut['row']['previousDestinationURL'] === $dqCode['destinationURL'], '...then saved here, with the previous one kept');
dqFakeModes(['loseUpdate']);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/newer'], dqOptions());
dqCheck($dqOut['ok'] && dqFakeSeen() === ['PUT urls/' . $dqCode['shortCode'], 'GET urls/' . $dqCode['shortCode']] && $dqOut['row']['destinationURL'] === 'https://example.com/newer', 'the change\'s answer was lost: a look-up confirmed it, then it was saved');
dqFakeModes(['loseUpdate', 'lookupDown']);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/unsure'], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'LINK_NOT_CONFIRMED' && fetchRedirectRowById((int) $dqC['redirectID'])['destinationURL'] === 'https://example.com/newer', 'answer and look-up both lost: 503 LINK_NOT_CONFIRMED, nothing changed here');
$dqUnsureLog = dqRows("SELECT `additionalData` FROM `tblActivityLog` WHERE `activityType` = 'dynamic_code_change_unconfirmed' AND `entityID` = ? ORDER BY `activityID` DESC LIMIT 1", 'i', [(int) $dqC['redirectID']]);
dqCheck(fetchRedirectRowById((int) $dqC['redirectID'])['lastSyncError'] === CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED && $dqUnsureLog !== [] && (json_decode((string) $dqUnsureLog[0]['additionalData'], true)['reason'] ?? '') === 'timeout', '...the row is marked out of step (round-nine Low 1) and the reason is kept in the activity log');
$dqMaybeLive = dqRows("SELECT `additionalData` FROM `tblActivityLog` WHERE `activityType` = 'dynamic_code_change_unconfirmed' AND `entityID` = ? ORDER BY `activityID` DESC LIMIT 1", 'i', [(int) $dqC['redirectID']]);
dqCheck(count($dqMaybeLive) === 1 && str_contains((string) $dqMaybeLive[0]['additionalData'], 'example.com/unsure'), 'Low 4: the address that may now be live on Go2My.Link is kept in the activity log');

// 🔒 Round-seven review, Low 5 (#182): protections no test covered before.
dqSetting('dynamic_qr_enabled', '0');
dqFakeModes([]);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/while-switched-off'], dqOptions());
dqSetting('dynamic_qr_enabled', '1');
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 503 && $dqOut['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE' && dqFakeSeen() === [] && fetchRedirectRowById((int) $dqC['redirectID'])['destinationURL'] === 'https://example.com/newer', 'P10: with dynamic codes switched off, a change is refused (503), nothing sent or saved');
dqFakeModes(['putElsewhere']);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/elsewhere-test'], dqOptions());
$dqAfter = fetchRedirectRowById((int) $dqC['redirectID']);
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'LINK_NOT_CONFIRMED' && $dqAfter['destinationURL'] === 'https://example.com/newer', 'P16: a 200 answer pointing somewhere else is NOT saved as confirmed (503 LINK_NOT_CONFIRMED)');
$dqOddLog = dqRows("SELECT `additionalData` FROM `tblActivityLog` WHERE `activityType` = 'dynamic_code_change_unconfirmed' AND `entityID` = ? ORDER BY `activityID` DESC LIMIT 1", 'i', [(int) $dqC['redirectID']]);
dqCheck($dqAfter['lastSyncError'] === CUERCODE_DYNAMIC_CHANGE_UNCONFIRMED && $dqOddLog !== [] && (json_decode((string) $dqOddLog[0]['additionalData'], true)['reason'] ?? '') === 'bad_reply', 'P23: ...the odd answer is noted as bad_reply in the activity log, and the row marked out of step (got ' . var_export($dqAfter['lastSyncError'], true) . ')');

// 🧭 Round-seven review, Low 4 (#182): Go2My.Link took the change, this database did not.
dqFakeModes(['putThenUnconfirm']);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/raced'], dqOptions());
$dqAfter = fetchRedirectRowById((int) $dqC['redirectID']);
$dqOutLog = dqRows("SELECT `additionalData` FROM `tblActivityLog` WHERE `activityType` = 'dynamic_code_out_of_step' AND `entityID` = ? ORDER BY `activityID` DESC LIMIT 1", 'i', [(int) $dqC['redirectID']]);
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 503 && $dqOut['errorCode'] === 'CHANGE_NOT_SAVED' && $dqAfter['destinationURL'] === 'https://example.com/newer', 'Low 4 (P8): the row changed under the change: 503 CHANGE_NOT_SAVED, never "updated"');
dqCheck($dqAfter['lastSyncError'] === CUERCODE_DYNAMIC_OUT_OF_STEP && count($dqOutLog) === 1 && str_contains((string) $dqOutLog[0]['additionalData'], 'example.com/raced'), 'Low 4: ...the row is marked out of step and the address Go2My.Link now uses is in the activity log');
dqExec("UPDATE `tblQRRedirects` SET `syncState` = 'active' WHERE `redirectID` = ?", 'i', [(int) $dqC['redirectID']]);
getDB()->query("CREATE TRIGGER `trg_dq_boom` BEFORE UPDATE ON `tblQRRedirects` FOR EACH ROW BEGIN IF NEW.`destinationURL` = 'https://example.com/boom' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test refusal'; END IF; END");
dqFakeModes([]);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/boom'], dqOptions());
getDB()->query('DROP TRIGGER `trg_dq_boom`');
$dqAfter = fetchRedirectRowById((int) $dqC['redirectID']);
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'CHANGE_NOT_SAVED' && $dqAfter['lastSyncError'] === CUERCODE_DYNAMIC_OUT_OF_STEP && $GLOBALS['dqFake']['links'][$dqKey]['destination'] === 'https://example.com/boom', 'Low 4: the database refuses the save after Go2My.Link took it: 503 CHANGE_NOT_SAVED and marked (not a bare 500)');
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
$dqMonitor = dynamicQrMonitorReport(['recheck' => ['ok' => true, 'skipped' => 'upgrade_waiting'], 'compare' => ['ok' => true, 'skipped' => '', 'compared' => 0, 'notCompared' => 0, 'stoppedEarly' => false, 'reason' => '', 'differences' => [], 'totals' => [], 'resent' => 0]]);
dqCheck(str_contains((string) json_encode($dqMonitor['sections']), 'OUT OF STEP'), 'Low 4: the daily report lists the code marked out of step');
// 🔍 Round-nine Low 1: the address that may REALLY be live is re-checked daily.
dqExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) WHERE `redirectID` = ?', 'i', [(int) $dqC['redirectID']]);
$dqAsked = [];
$dqRecheckOpts = dqOptions(['siteCopy' => 'live', 'commandLine' => true]);
$dqRecheckOpts['linkSafety']['transport'] = static function (array $dqRequest, int $dqTimeout) use (&$dqAsked): array {
    if (preg_match('/[?&]uri=([^&]*)/', (string) $dqRequest['url'], $dqUriMatch) === 1) {
        $dqAsked[] = rawurldecode($dqUriMatch[1]);
    }
    return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
};
dynamicQrRecheckSafety($dqRecheckOpts + ['notify' => false]);
dqCheck(in_array('https://example.com/boom', $dqAsked, true), 'round-nine Low 1: the daily re-check also checks the address Go2My.Link may really be using for a code marked out of step (' . json_encode($dqAsked) . ')');
// 🔁 Round-nine Low 1: asking for the saved address again is SENT, never "nothing was different".
$dqSaved = (string) $dqAfter['destinationURL'];
dqFakeModes([]);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => $dqSaved], dqOptions());
$dqBack = fetchRedirectRowById((int) $dqC['redirectID']);
dqCheck($dqOut['ok'] && $dqOut['message'] !== 'Nothing was different, so nothing was changed.' && dqFakeSeen() === ['PUT urls/' . $dqCode['shortCode']] && $GLOBALS['dqFake']['links'][$dqKey]['destination'] === $dqSaved && $dqBack['lastSyncError'] === null, 'round-nine Low 1: while marked out of step, asking for the saved address again sends it to Go2My.Link, and the mark is cleared only on its confirmed answer');
// 🚦 Third Codex review: a gateway's 503 after the change was made is not
//    taken as "nothing was done": the link is looked up and the change saved.
dqFakeModes(['gateway503']);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/behind-gateway'], dqOptions());
dqCheck($dqOut['ok'] === true && $dqOut['row']['destinationURL'] === 'https://example.com/behind-gateway' && dqFakeSeen() === ['PUT urls/' . $dqCode['shortCode'], 'GET urls/' . $dqCode['shortCode']], 'Codex 3: a gateway 503 after Go2My.Link made the change: looked up, confirmed and saved (never left out of step)');
// ↩️ Back in step for the rest of this script (Go2My.Link and the row agree on /newer).
dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/newer2'], dqOptions());
dqFakeModes([]);
dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/newer'], dqOptions());
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['active' => false], dqOptions());
dqCheck($dqOut['ok'] && (int) $dqOut['row']['isActive'] === 0 && $dqOut['row']['disabledReason'] === 'owner' && $dqOut['row']['destinationURL'] === 'https://example.com/newer', 'switched off: stored off by its owner, the destination kept');
dqCheck($GLOBALS['dqFake']['links'][$dqKey]['destination'] === 'https://cuercode.net/unavailable/?code=' . $dqCode['shortCode'], 'L2: Go2My.Link now points at https://cuercode.net/unavailable/?code=' . $dqCode['shortCode']);
dqFakeModes([]);
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['destination_url' => 'https://example.com/while-off'], dqOptions());
dqCheck($dqOut['ok'] && dqFakeSeen() === [] && $dqOut['row']['destinationURL'] === 'https://example.com/while-off' && str_contains($GLOBALS['dqFake']['links'][$dqKey]['destination'], '/unavailable/'), 'a new destination while off: saved here only; scans still see the switched-off page');
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['active' => true], dqOptions());
dqCheck($dqOut['ok'] && (int) $dqOut['row']['isActive'] === 1 && $dqOut['row']['disabledReason'] === null && $GLOBALS['dqFake']['links'][$dqKey]['destination'] === 'https://example.com/while-off', 'switched on: Go2My.Link points at the saved destination again');
$dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, ['active' => 'false'], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['errorCode'] === 'INVALID_ACTIVE', '"active": "false" (text) is refused, not read as true');
dqExec("UPDATE `tblQRRedirects` SET `suspendedAt` = NOW(), `isActive` = 0, `disabledReason` = 'abuse' WHERE `redirectID` = ?", 'i', [(int) $dqC['redirectID']]);
dqFakeModes([]);
foreach ([['destination_url' => 'https://example.com/x'], ['active' => true]] as $dqBody) {
    $dqOut = dynamicQrChangeForOwner($dqAmy, $dqUuid, $dqBody, dqOptions());
    dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 409 && $dqOut['errorCode'] === 'REDIRECT_SUSPENDED' && dqFakeSeen() === [], 'suspended: ' . json_encode($dqBody) . ' refused with 409, nothing sent');
}
dqExec("UPDATE `tblQRRedirects` SET `suspendedAt` = NULL, `isActive` = 1, `disabledReason` = NULL WHERE `redirectID` = ?", 'i', [(int) $dqC['redirectID']]);
$dqHeld = dqRows("SELECT `redirectUUID` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` = 'unconfirmed'", 'i', [$dqDee])[0]['redirectUUID'];
$dqOut = dynamicQrChangeForOwner($dqDee, (string) $dqHeld, ['destination_url' => 'https://example.com/x'], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 409 && $dqOut['errorCode'] === 'REDIRECT_NOT_READY', 'a held code cannot be changed: 409 REDIRECT_NOT_READY');
dqExec("UPDATE `tblUsers` SET `emailVerifiedAt` = NULL WHERE `userID` = ?", 'i', [$dqEve]);
$dqEveUuid = dqRows('SELECT `redirectUUID` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$dqEve])[0]['redirectUUID'];
$dqOut = dynamicQrChangeForOwner($dqEve, (string) $dqEveUuid, ['active' => false], dqOptions());
dqCheck(!$dqOut['ok'] && $dqOut['httpCode'] === 403 && $dqOut['errorCode'] === 'EMAIL_NOT_CONFIRMED', 'changing needs a confirmed email too: 403');
$dqActivity = dqRows("SELECT `additionalData` FROM `tblActivityLog` WHERE `activityType` = 'redirect_destination_changed' AND `entityID` = ? ORDER BY `activityID`", 'i', [(int) $dqC['redirectID']]);
dqCheck(count($dqActivity) >= 5 && str_contains((string) $dqActivity[0]['additionalData'], 'example.com/new'), 'every change is in the activity log with the old and new destination (' . count($dqActivity) . ' rows)');

// ==============================================================================
// J. The picture
// ==============================================================================
echo PHP_EOL . 'J. The picture: only "active", only its owner' . PHP_EOL;
loadQRGenerationFunctions();
$dqActive = fetchRedirectRowById((int) $dqC['redirectID']);
$dqPic = generateQRCode('dynamic_url', ['redirect_uuid' => (string) $dqActive['redirectUUID']], ['format' => 'png', 'size' => 300]);
dqCheck($dqPic['success'] === false, 'typed-in details (no permission from the create flow) never draw a dynamic code: ' . substr((string) $dqPic['error'], 0, 80));
dynamicQrPayloadPermit('grant', (string) $dqActive['redirectUUID']);
$dqPic = generateQRCode('dynamic_url', ['redirect_uuid' => (string) $dqActive['redirectUUID']], ['format' => 'png', 'size' => 300]);
dynamicQrPayloadPermit('revoke', (string) $dqActive['redirectUUID']);
dqCheck($dqPic['success'] === true && $dqPic['payload'] === 'https://QRmy.Link/' . $dqActive['shortCode'], 'with permission, an active code is drawn as https://QRmy.Link/<code> (' . $dqPic['payload'] . ')');
dynamicQrLinkImage((int) $dqActive['redirectID'], (string) $dqPic['uuid']);
$dqQrId = (int) dqRows('SELECT `qrID` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [(string) $dqPic['uuid']])[0]['qrID'];
dqCheck((int) fetchRedirectRowById((int) $dqActive['redirectID'])['qrID'] === $dqQrId, 'the picture is linked to the code');
dqCheck(dynamicQrImageGate($dqQrId, $dqAmy)['allowed'] === true, 'download gate: Amy may have it');
$dqGate = dynamicQrImageGate($dqQrId, $dqBob);
dqCheck($dqGate['allowed'] === false && $dqGate['httpCode'] === 404 && $dqGate['ownerUserID'] === null, 'download gate: Bob gets 404 (and is not told whose it is)');
dqCheck(dynamicQrImageGate($dqQrId, null)['httpCode'] === 404, 'download gate: nobody signed in gets 404');
dqFakeModes([]);
dynamicQrChangeForOwner($dqAmy, (string) $dqActive['redirectUUID'], ['active' => false], dqOptions());
$dqGate = dynamicQrImageGate($dqQrId, $dqAmy);
dqCheck($dqGate['allowed'] === false && $dqGate['httpCode'] === 409 && $dqGate['errorCode'] === 'DYNAMIC_CODE_NOT_ACTIVE', 'switched off: even Amy gets 409 DYNAMIC_CODE_NOT_ACTIVE');
dynamicQrPayloadPermit('grant', (string) $dqActive['redirectUUID']);
$dqPic = generateQRCode('dynamic_url', ['redirect_uuid' => (string) $dqActive['redirectUUID']], ['format' => 'png']);
dynamicQrPayloadPermit('revoke', (string) $dqActive['redirectUUID']);
dqCheck($dqPic['success'] === false, 'switched off: not drawn even with permission');
dynamicQrChangeForOwner($dqAmy, (string) $dqActive['redirectUUID'], ['active' => true], dqOptions());
dqExec('UPDATE `tblQRRedirects` SET `suspendedAt` = NOW() WHERE `redirectID` = ?', 'i', [(int) $dqActive['redirectID']]);
dqCheck(dynamicQrImageGate($dqQrId, $dqAmy)['errorCode'] === 'REDIRECT_SUSPENDED', 'suspended: 409 REDIRECT_SUSPENDED');
dqExec('UPDATE `tblQRRedirects` SET `suspendedAt` = NULL WHERE `redirectID` = ?', 'i', [(int) $dqActive['redirectID']]);
foreach (['pending', 'unconfirmed', 'failed', 'unlinked'] as $dqState) {
    dqExec('UPDATE `tblQRRedirects` SET `syncState` = ? WHERE `redirectID` = ?', 'si', [$dqState, (int) $dqActive['redirectID']]);
    dynamicQrPayloadPermit('grant', (string) $dqActive['redirectUUID']);
    $dqPic = generateQRCode('dynamic_url', ['redirect_uuid' => (string) $dqActive['redirectUUID']], ['format' => 'png']);
    dynamicQrPayloadPermit('revoke', (string) $dqActive['redirectUUID']);
    dqCheck($dqPic['success'] === false && dynamicQrImageGate($dqQrId, $dqAmy)['allowed'] === false, '"' . $dqState . '": never drawn, never downloaded');
}
dqExec("UPDATE `tblQRRedirects` SET `syncState` = 'active' WHERE `redirectID` = ?", 'i', [(int) $dqActive['redirectID']]);
$dqPreview = generatePreview('dynamic_url', ['redirect_uuid' => (string) $dqActive['redirectUUID']], []);
dqCheck($dqPreview['success'] === false, 'the preview route cannot draw it either');

// ==============================================================================
// K. The admin switch
// ==============================================================================
echo PHP_EOL . 'K. The admin switch needs a passing connection test' . PHP_EOL;
dqSetting('dynamic_qr_enabled', '0');
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
dqCheck($dqSave['ok'] === false && $dqSave['outcome'] === 'refused' && str_contains($dqSave['message'], 'Test connection') && dynamicQrMasterSwitchOn() === false, 'never tested: switching on is refused');
$dqFailing = static function (): array {
    return ['ok' => false, 'reason' => 'auth_failed', 'lines' => ['Could not connect.']];
};
$dqPassing = static function (): array {
    return ['ok' => true, 'reason' => '', 'lines' => ['Connected.']];
};
adminSettingsTestGo2MyLink($dqAdmin, $dqFailing);
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], 'did not pass'), 'the last test failed: refused');
adminSettingsTestGo2MyLink($dqAdmin, $dqPassing);
// 🛡️ #168, decision 0029: no dynamic codes without the link-safety check.
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
clearConfigCache();
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], 'link-safety') && dynamicQrMasterSwitchOn() === false, 'a passing test but no Google Web Risk key saved: refused (decision 0029)');
$dqKeySave = adminSaveSetting(['key' => 'link_safety_webrisk_api_key'], 'AIzaItTestKey' . str_repeat('w', 26), $dqAdmin);
clearConfigCache();
dqCheck($dqKeySave['ok'] === true, 'the Web Risk key is saved (stored encrypted)');
// 🤖 Decision 0048 (#183 Medium 7): no dynamic codes without the human check.
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
clearConfigCache();
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], '0048') && dynamicQrMasterSwitchOn() === false, 'decision 0048: a passing test and the key, but the human check is off: refused');
adminSaveSetting(['key' => 'turnstile_site_key'], '0x4AAAAAAAItTestSite', $dqAdmin);
adminSaveSetting(['key' => 'turnstile_secret_key'], '0x4AAAAAAAItTestSecret', $dqAdmin);
clearConfigCache();
dqCheck(humanCheckActive() !== null, '...the human check is set up (Turnstile keys saved; nothing is sent to Cloudflare here)');
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
clearConfigCache();
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], '0132') && dynamicQrMasterSwitchOn() === false, 'decision 0132: destinations would be stored readable (encryption off): refused');
$dqSave = adminSaveSetting(['key' => CUERCODE_SETTING_CONTENT_ENCRYPT], '1', $dqAdmin);
dqCheck($dqSave['ok'] === true, 'encryption is switched on ' . $dqSave['message']);
clearConfigCache();
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
clearConfigCache();
dqCheck($dqSave['ok'] === true && dynamicQrMasterSwitchOn() === true, 'a passing test just now, the key saved, the human check and encryption on: switched on');
dqCheck(count(dqRows("SELECT `auditID` FROM `tblAdminAuditLog` WHERE `action` = 'setting.update' AND `entityKey` = 'dynamic_qr_enabled'")) === 1, '...and it is in the admin change log');
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '0', $dqAdmin);
clearConfigCache();
dqCheck($dqSave['ok'] === true && dynamicQrMasterSwitchOn() === false, 'switching off is always allowed');
adminSaveSetting(['key' => 'go2mylink_timeout_seconds'], '7', $dqAdmin);
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], 'changed after'), 'a Go2My.Link setting changed after the test: refused');
adminSettingsTestGo2MyLink($dqAdmin, $dqPassing);
dqExec("UPDATE `tblAdminAuditLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 61 MINUTE) WHERE `action` LIKE 'setting.test_go2mylink%'");
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], 'more than 60 minutes'), 'a passing test 61 minutes old: refused');
// 🏁 Round-seven review, Low 3 (#182): a setting saved WHILE the test runs
//    (another admin, or another tab) is written before the result row.
$dqRacing = static function () use ($dqAdmin): array {
    adminSaveSetting(['key' => 'go2mylink_timeout_seconds'], '9', $dqAdmin);
    return ['ok' => true, 'reason' => '', 'lines' => ['Connected.']];
};
adminSettingsTestGo2MyLink($dqAdmin, $dqRacing);
$dqOrder = dqRows("SELECT `action`, `entityKey`, `outcome` FROM `tblAdminAuditLog` WHERE `action` LIKE 'setting.test_go2mylink%' OR `entityKey` = 'go2mylink_timeout_seconds' ORDER BY `auditID` DESC LIMIT 3");
dqCheck(count($dqOrder) === 3 && $dqOrder[2]['action'] === 'setting.test_go2mylink.started' && $dqOrder[1]['entityKey'] === 'go2mylink_timeout_seconds' && $dqOrder[0]['outcome'] === 'success', 'Low 3: the rows are in the race\'s order: test started, setting saved, test passed');
$dqSave = adminSaveSetting(['key' => 'dynamic_qr_enabled'], '1', $dqAdmin);
clearConfigCache();
dqCheck($dqSave['ok'] === false && str_contains($dqSave['message'], 'changed after') && dynamicQrMasterSwitchOn() === false, 'Low 3: a setting saved while "Test connection" was running: switching on is refused');
adminSaveSetting(['key' => 'go2mylink_timeout_seconds'], '7', $dqAdmin);
adminSettingsTestGo2MyLink($dqAdmin, $dqPassing);
$dqCurrent = adminSettingsLoadRows(array_keys(adminSettingsFieldsForSection('dynamic')));
$dqProcessed = adminSettingsProcessSection('dynamic', ['f' => ['dynamic_qr_enabled' => '1', 'go2mylink_timeout_seconds' => '8'], 'confirm' => ['dynamic_qr_enabled' => '1']], $dqCurrent);
dqCheck(isset($dqProcessed['errors']['dynamic_qr_enabled']), 'switching on in the same save as a connection change: refused on the form');
$dqForged = adminSettingsSaveSection($dqAdmin, 'dynamic', adminSettingsSectionFingerprint('dynamic', $dqCurrent), [['key' => 'go2mylink_timeout_seconds', 'action' => 'update', 'value' => '8'], ['key' => 'dynamic_qr_enabled', 'action' => 'update', 'value' => '1']]);
clearConfigCache();
dqCheck($dqForged['ok'] === false && dynamicQrMasterSwitchOn() === false && (int) getConfig('go2mylink_timeout_seconds', 0) === 7, '...and a hand-made save that skips the form is refused as a whole (nothing saved)');
$dqProcessed = adminSettingsProcessSection('dynamic', ['f' => ['dynamic_qr_enabled' => '1'], 'confirm' => ['dynamic_qr_enabled' => '1']], $dqCurrent);
$dqSaved = adminSettingsSaveSection($dqAdmin, 'dynamic', adminSettingsSectionFingerprint('dynamic', $dqCurrent), $dqProcessed['changes']);
clearConfigCache();
dqCheck($dqProcessed['errors'] === [] && $dqSaved['ok'] === true && dynamicQrMasterSwitchOn() === true, 'switched on through the section save after a fresh passing test');
// 🧹 The test key is removed again, so nothing later in this script could
//    ever send a request to Google (#183 Medium 3: only with dynamic codes
//    switched off first; the later steps switch them back on directly).
$dqKeyClear = adminSaveSetting(['key' => 'link_safety_webrisk_api_key'], '', $dqAdmin);
clearConfigCache();
dqCheck($dqKeyClear['ok'] === false && $dqKeyClear['outcome'] === 'refused' && str_contains($dqKeyClear['message'], '0029') && urlReputationHasUsableProvider(urlReputationReadSettings()) === true, '#183: removing the Web Risk key while dynamic codes are on is refused, even through the save itself');
adminSaveSetting(['key' => 'dynamic_qr_enabled'], '0', $dqAdmin);
$dqKeyClear = adminSaveSetting(['key' => 'link_safety_webrisk_api_key'], '', $dqAdmin);
dqSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '0');
dqSetting('dynamic_qr_enabled', '1');
dqSetting('turnstile_site_key', '');
dqSetting('turnstile_secret_key', '');
dqCheck($dqKeyClear['ok'] === true && urlReputationHasUsableProvider(urlReputationReadSettings()) === false && dynamicQrMasterSwitchOn() === true, '...but allowed once they are off (the test key is gone; no later step can call Google)');

// ==============================================================================
// L. The /admin/limits/ screen
// ==============================================================================
echo PHP_EOL . 'L. The /admin/limits/ screen' . PHP_EOL;
dqCheck(adminLimitsFindUserIdByEmail('dq-bob@dq.cuercode.invalid') === $dqBob && adminLimitsFindUserIdByEmail('DQ-BOB@dq.cuercode.invalid ') === $dqBob, 'find by email (trimmed, any capitals as registration stores them)');
dqCheck(adminLimitsFindUserIdByEmail('dq-bo@dq.cuercode.invalid') === null, 'a near-miss address finds nobody');
$dqPerson = adminLimitsFindPerson($dqAmy);
dqCheck($dqPerson['planNumber'] === 3 && (int) $dqPerson['own']['limitValue'] === 4 && $dqPerson['applies'] === 4 && $dqPerson['held'] === 4 && $dqPerson['own']['reason'] === 'Approved for the pilot', 'Amy: plan 3, own 4, applies 4, holds 4, with the reason');
$dqList = adminLimitsListOverrides();
dqCheck(count($dqList) === 1 && (int) $dqList[0]['userID'] === $dqAmy, 'the list shows the one person with their own number');
$dqToken = bin2hex(random_bytes(32));
dqExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$dqToken, $dqAdminID]);
$dqRender = static function (array $dqRequest) use ($dqDbName): array {
    $dqProc = proc_open([PHP_BINARY, __FILE__, '--render-limits', $dqDbName, base64_encode((string) json_encode($dqRequest))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dqPipes, null, getenv());
    fclose($dqPipes[0]);
    $dqOut = (string) stream_get_contents($dqPipes[1]);
    $dqErr = (string) stream_get_contents($dqPipes[2]);
    fclose($dqPipes[1]);
    fclose($dqPipes[2]);
    $dqExit = proc_close($dqProc);
    $dqState = [];
    $dqHtml  = $dqOut;
    $dqAt = strrpos($dqOut, '@@STATE@@');
    if ($dqAt !== false) {
        $dqHtml  = substr($dqOut, 0, $dqAt);
        $dqState = (array) json_decode(trim(substr($dqOut, $dqAt + 9)), true);
    }
    return ['exit' => $dqExit, 'html' => $dqHtml, 'err' => $dqErr, 'state' => $dqState];
};
$dqBase = ['userID' => $dqAdminID, 'token' => $dqToken, 'method' => 'GET', 'get' => [], 'post' => [], 'reauth' => true, 'csrf' => str_repeat('b', 64)];
$dqPage = $dqRender($dqBase);
dqCheck($dqPage['exit'] === 0 && str_contains($dqPage['html'], 'People\'s own limits') && substr_count($dqPage['html'], '<h1') === 1 && $dqPage['err'] === '', 'the page renders for a Global Admin (one h1, no errors)' . substr($dqPage['err'], 0, 300));
dqCheck(str_contains($dqPage['html'], adminEscape(adminMaskEmail('dq-amy@dq.cuercode.invalid'))) && !str_contains($dqPage['html'], 'dq-amy@dq.cuercode.invalid'), 'the list shows Amy with her address masked');
dqCheck(!str_contains(str_replace('<script>' . CUERCODE_SCRIPT_MARK_JS . '</script>', '', $dqPage['html']), '<script>') && preg_match('/\son[a-z]+="/', $dqPage['html']) === 0, 'no inline script (but the "scripts run" mark, #206 M1) or inline event handler');
$dqPage = $dqRender(array_merge($dqBase, ['get' => ['person' => (string) $dqAmy, 'limit' => 'dynamic_codes']]));
dqCheck(str_contains($dqPage['html'], 'dq-amy@dq.cuercode.invalid') && str_contains($dqPage['html'], 'Number that applies now') && str_contains($dqPage['html'], 'Approved for the pilot') && str_contains($dqPage['html'], 'name="own_number"'), 'a person\'s card: their numbers, the reason and the form');
$dqPage = $dqRender(array_merge($dqBase, ['method' => 'POST', 'post' => ['csrf_token' => str_repeat('b', 64), 'limits_action' => 'save', 'limit_key' => 'dynamic_codes', 'person' => (string) $dqBob, 'own_number' => '10', 'reason' => 'Shop pilot']]));
dqForgetLimits($dqBob);
dqCheck(limitFor('dynamic_codes', $dqBob) === 10 && str_contains(json_encode($dqPage['state']), 'own limit is now 10'), 'saving through the real page: Bob now has 10');
$dqPage = $dqRender(array_merge($dqBase, ['method' => 'POST', 'post' => ['csrf_token' => str_repeat('b', 64), 'limits_action' => 'save', 'limit_key' => 'dynamic_codes', 'person' => (string) $dqBob, 'own_number' => '', 'remove' => '1', 'reason' => 'Pilot over']]));
dqForgetLimits($dqBob);
dqCheck(limitFor('dynamic_codes', $dqBob) === 3, 'removing through the real page: Bob is back to the plan\'s 3');
$dqPage = $dqRender(array_merge($dqBase, ['method' => 'POST', 'reauth' => false, 'post' => ['csrf_token' => str_repeat('b', 64), 'limits_action' => 'save', 'limit_key' => 'dynamic_codes', 'person' => (string) $dqBob, 'own_number' => '50', 'reason' => 'No password']]));
dqForgetLimits($dqBob);
dqCheck(limitFor('dynamic_codes', $dqBob) === 3 && str_contains($dqPage['html'], 'confirm your password'), 'without a fresh password confirmation nothing is saved');
$dqPage = $dqRender(array_merge($dqBase, ['method' => 'POST', 'post' => ['csrf_token' => 'wrong', 'limits_action' => 'save', 'limit_key' => 'dynamic_codes', 'person' => (string) $dqBob, 'own_number' => '50', 'reason' => 'Bad token']]));
dqForgetLimits($dqBob);
dqCheck(limitFor('dynamic_codes', $dqBob) === 3 && (int) ($dqPage['state']['status'] ?? 0) === 403, 'a wrong form token: 403, nothing saved');
$dqPage = $dqRender(array_merge($dqBase, ['method' => 'POST', 'post' => ['csrf_token' => str_repeat('b', 64), 'limits_action' => 'save', 'limit_key' => 'dynamic_codes', 'person' => (string) $dqBob, 'own_number' => '0', 'reason' => 'Zero']]));
dqForgetLimits($dqBob);
dqCheck(limitFor('dynamic_codes', $dqBob) === 3 && str_contains($dqPage['html'], 'raises'), '0 is refused (a raise only, decision 0045)');
$dqNotAdminToken = bin2hex(random_bytes(32));
dqExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$dqNotAdminToken, $dqBob]);
$dqPage = $dqRender(array_merge($dqBase, ['userID' => $dqBob, 'token' => $dqNotAdminToken]));
dqCheck(!str_contains($dqPage['html'], 'People\'s own limits') && (int) ($dqPage['state']['status'] ?? 0) === 404, 'an ordinary member gets the same 404 as a missing page');

// ==============================================================================
// O. The member screens: "My dynamic codes" and the generator option (WP4d, #167)
// ==============================================================================
echo PHP_EOL . 'O. The member screens (WP4d)' . PHP_EOL;
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
dynamicQrUpgrade0010Ready(true);

/**
 * 👶 Render one real page in a child process (CHILD mode 3).
 *
 * @param string               $dqDb
 * @param array<string, mixed> $dqRequest page, token, method, get, post, csrf
 * @return array{exit: int, html: string, err: string, status: int}
 */
function dqRenderPage(string $dqDb, array $dqRequest): array
{
    $dqRequest = array_merge(['token' => '', 'method' => 'GET', 'get' => [], 'post' => [], 'csrf' => str_repeat('c', 64)], $dqRequest);
    $dqProc = proc_open([PHP_BINARY, __FILE__, '--render-page', $dqDb, base64_encode((string) json_encode($dqRequest))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dqPipes, null, getenv());
    fclose($dqPipes[0]);
    $dqOut = (string) stream_get_contents($dqPipes[1]);
    $dqErr = (string) stream_get_contents($dqPipes[2]);
    fclose($dqPipes[1]);
    fclose($dqPipes[2]);
    $dqExit = proc_close($dqProc);
    $dqHtml   = $dqOut;
    $dqStatus = 0;
    $dqAt = strrpos($dqOut, '@@STATE@@');
    if ($dqAt !== false) {
        $dqHtml  = substr($dqOut, 0, $dqAt);
        $dqState = json_decode(trim(substr($dqOut, $dqAt + 9)), true);
        if (is_array($dqState) && is_int($dqState['status'])) {
            $dqStatus = $dqState['status'];
        }
    }
    return ['exit' => $dqExit, 'html' => $dqHtml, 'err' => $dqErr, 'status' => $dqStatus];
}

/**
 * 🎫 A signed-in session for a member; returns its token.
 *
 * @param int $dqUserID
 * @return string
 */
function dqSession(int $dqUserID): string
{
    $dqToken = bin2hex(random_bytes(32));
    dqExec('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))', 'si', [$dqToken, $dqUserID]);
    return $dqToken;
}

$dqOla      = dqUser('ola');
$dqPia      = dqUser('pia');
$dqOlaToken = dqSession($dqOla);
$dqPiaToken = dqSession($dqPia);
$dqCsrf     = str_repeat('c', 64);
$dqMembers  = 'account/dynamic-codes/index.php';

// 🚧 O1. Switched off, and Ola has no codes: clearly not available, nothing offered.
dqSetting('dynamic_qr_enabled', '0');
$dqAvail = dynamicQrMemberAvailability($dqOla);
dqCheck($dqAvail['switchOn'] === false && $dqAvail['mayCreate'] === false && $dqAvail['why'] === 'off', 'O1: switched off: nothing may be made (why: off)');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck($dqPage['exit'] === 0 && $dqPage['err'] === '' && str_contains($dqPage['html'], 'Not available yet') && !str_contains($dqPage['html'], 'id="dynamic-create-form"') && substr_count($dqPage['html'], '<h1') === 1, 'O1: the page says "Not available yet", offers no form, one h1, no errors' . substr($dqPage['err'], 0, 300));
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqOlaToken]);
dqCheck($dqPage['exit'] === 0 && str_contains($dqPage['html'], 'My account') && !str_contains($dqPage['html'], 'id="dynamic-codes-link"'), 'O1: the account page shows no "Dynamic codes" link');
$dqPage = dqRenderPage($dqDbName, ['page' => 'index.php', 'token' => $dqOlaToken]);
dqCheck($dqPage['exit'] === 0 && str_contains($dqPage['html'], 'QR Code Generator') && !str_contains($dqPage['html'], 'id="qr-dynamic-card"'), 'O1: the generator shows no dynamic option');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers]);
dqCheck(($dqPage['status'] === 302 || $dqPage['html'] === '' || !str_contains($dqPage['html'], 'My dynamic codes')) && !str_contains($dqPage['html'], 'dynamic-create'), 'O1: signed out, the page shows nothing of it (sent to sign in)');

// ✅ O2. Switched on: the link, the generator option for a signed-in member only.
dqSetting('dynamic_qr_enabled', '1');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], 'id="dynamic-codes-link"'), 'O2: switched on: the account page links to "Dynamic codes"');
$dqPage = dqRenderPage($dqDbName, ['page' => 'index.php', 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], 'id="qr-dynamic-card"') && str_contains($dqPage['html'], 'id="qr-dynamic-form"') && str_contains($dqPage['html'], 'action="/account/dynamic-codes/"'), 'O2: the generator offers "Dynamic (editable) link" to a signed-in member, posting to My dynamic codes');
$dqPage = dqRenderPage($dqDbName, ['page' => 'index.php']);
dqCheck(str_contains($dqPage['html'], 'QR Code Generator') && !str_contains($dqPage['html'], 'id="qr-dynamic-card"'), 'O2: ...and not to a visitor who is not signed in');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], 'id="dynamic-create-form"') && str_contains($dqPage['html'], '0 of 3 used') && str_contains($dqPage['html'], 'You have no dynamic codes yet.'), 'O2: the page offers the form, "0 of 3 used", and an empty list');

// ➕ O3. Making a code from the page's form post: the same create flow, with its picture.
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'create', 'destination_url' => 'https://example.com/ola', 'picture_format' => 'png'], dqOptions());
$dqOlaCode = fetchRedirectRowByUuid((string) $dqDid['uuid']);
dqCheck($dqDid['success'] === true && is_array($dqOlaCode) && $dqOlaCode['syncState'] === 'active' && (int) $dqOlaCode['ownerUserID'] === $dqOla && dqFakeSeen() === ['POST urls'], 'O3: made through the page: active, Ola\'s, Go2My.Link asked once');
$dqOlaPic = dqRows('SELECT `qrUUID`, `qrFilePath`, `qrOutputFormat`, `deletedAt` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [(int) $dqOlaCode['qrID']]);
dqCheck(count($dqOlaPic) === 1 && $dqOlaPic[0]['qrOutputFormat'] === 'png' && is_file(dqPicturePath((string) $dqOlaPic[0]['qrFilePath'])) && !str_starts_with((string) $dqOlaPic[0]['qrFilePath'], '/') && $dqOlaPic[0]['deletedAt'] === null, 'O3: its PNG picture was drawn and linked to the code (its path kept relative to the uploads folder, #210)');
$dqOlaPicUuid = (string) $dqOlaPic[0]['qrUUID'];
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'create', 'destination_url' => '', 'picture_format' => 'png'], dqOptions());
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'MISSING_FIELD' && dynamicQrCountHeldCodes($dqOla) === 1, 'O3: no address typed: refused, nothing made');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'create', 'destination_url' => 'https://bit.ly/x', 'picture_format' => 'png'], dqOptions());
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'INVALID_DESTINATION' && dynamicQrCountHeldCodes($dqOla) === 1, 'O3: another short-link service: refused by the same check as the API (decision 0049)');

// 🗂️ O4. The list and the page.
$dqList = dynamicQrMemberListCodes($dqOla, 20, 0);
dqCheck(is_array($dqList) && count($dqList) === 1 && $dqList[0]['pictureUUID'] === $dqOlaPicUuid && $dqList[0]['scanTotal'] === null, 'O4: the list has the code with its picture, not counted yet');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck($dqPage['err'] === '' && str_contains($dqPage['html'], 'https://QRmy.Link/' . $dqOlaCode['shortCode']) && str_contains($dqPage['html'], '>Working<') && str_contains($dqPage['html'], 'https://example.com/ola') && str_contains($dqPage['html'], 'Download PNG') && str_contains($dqPage['html'], 'Change destination') && str_contains($dqPage['html'], 'Switch off') && str_contains($dqPage['html'], 'Not counted yet'), 'O4: the page shows the short address, "Working", the destination, the download, the forms and "Not counted yet"');
dqCheck(!str_contains($dqPage['html'], '<table') && preg_match('/\son[a-z]+="/', $dqPage['html']) === 0 && substr_count($dqPage['html'], 'name="csrf_token"') >= 4, 'O4: no tables, no inline event handlers, every form carries the token');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqPiaToken]);
dqCheck(!str_contains($dqPage['html'], (string) $dqOlaCode['shortCode']) && str_contains($dqPage['html'], 'You have no dynamic codes yet.'), 'O4: Pia\'s page never shows Ola\'s code');

// 🖼️ O5. The picture through /account/qr-preview/: the owner only, only while working.
$dqPic = dqRenderPage($dqDbName, ['page' => 'account/qr-preview/index.php', 'token' => $dqOlaToken, 'get' => ['uuid' => $dqOlaPicUuid]]);
dqCheck(str_starts_with($dqPic['html'], "\x89PNG"), 'O5: Ola gets her code\'s picture');
$dqPic = dqRenderPage($dqDbName, ['page' => 'account/qr-preview/index.php', 'token' => $dqPiaToken, 'get' => ['uuid' => $dqOlaPicUuid]]);
dqCheck($dqPic['status'] === 404 && !str_starts_with($dqPic['html'], "\x89PNG"), 'O5: Pia gets the plain 404');
$dqPic = dqRenderPage($dqDbName, ['page' => 'account/qr-preview/index.php', 'get' => ['uuid' => $dqOlaPicUuid]]);
dqCheck($dqPic['status'] === 404, 'O5: nobody signed in: 404');

// ✏️ O6-O7. Change, switch off, switch on.
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'destination', 'uuid' => (string) $dqOlaCode['redirectUUID'], 'destination_url' => 'https://example.com/ola-new'], dqOptions());
$dqLink = $GLOBALS['dqFake']['links'][strtolower((string) $dqOlaCode['shortCode'])];
dqCheck($dqDid['success'] === true && $dqLink['destination'] === 'https://example.com/ola-new' && fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID'])['destinationURL'] === 'https://example.com/ola-new' && dqFakeSeen() === ['PUT urls/' . $dqOlaCode['shortCode']], 'O6: a new destination: Go2My.Link changed, then the row');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'switch_off', 'uuid' => (string) $dqOlaCode['redirectUUID']], dqOptions());
$dqLink = $GLOBALS['dqFake']['links'][strtolower((string) $dqOlaCode['shortCode'])];
dqCheck($dqDid['success'] === true && str_contains($dqLink['destination'], '/unavailable/?code=') && dynamicQrPublicView(fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID']))['state'] === 'switched_off', 'O7: switched off: Go2My.Link points at /unavailable/');
$dqPic = dqRenderPage($dqDbName, ['page' => 'account/qr-preview/index.php', 'token' => $dqOlaToken, 'get' => ['uuid' => $dqOlaPicUuid]]);
dqCheck($dqPic['status'] === 404, 'O7: switched off: not even Ola gets the picture (only a working code\'s picture is given out)');
$dqPicturesBefore = (int) dqRows('SELECT COUNT(*) AS `c` FROM `tblQRCodes`')[0]['c'];
loadQRGenerationFunctions();
$dqDrawn = dynamicQrDrawPicture(fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID']), buildCustomizationFromRequest(['format' => 'png']));
dqCheck($dqDrawn['success'] === false && (int) dqRows('SELECT COUNT(*) AS `c` FROM `tblQRCodes`')[0]['c'] === $dqPicturesBefore, 'O7: the one picture step itself draws nothing for a switched-off code');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], '>Switched off<') && str_contains($dqPage['html'], 'Switch on') && !str_contains($dqPage['html'], 'Download PNG'), 'O7: the page says "Switched off", offers "Switch on", no download');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'switch_on', 'uuid' => (string) $dqOlaCode['redirectUUID']], dqOptions());
dqCheck($dqDid['success'] === true && $GLOBALS['dqFake']['links'][strtolower((string) $dqOlaCode['shortCode'])]['destination'] === 'https://example.com/ola-new', 'O7: switched on: back to its destination');

// 🔐 O8. Someone else's code: the same answer as an unknown one, nothing sent.
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqPia, ['action' => 'switch_off', 'uuid' => (string) $dqOlaCode['redirectUUID']], dqOptions());
$dqDid2 = dynamicQrMemberAction($dqPia, ['action' => 'switch_off', 'uuid' => '6f1c2a54-3b9e-4c1d-8e2f-0a1b2c3d4e5f'], dqOptions());
$dqDid3 = dynamicQrMemberAction($dqPia, ['action' => 'picture', 'uuid' => (string) $dqOlaCode['redirectUUID'], 'picture_format' => 'png'], dqOptions());
dqCheck($dqDid['errorCode'] === 'NOT_FOUND' && $dqDid['text'] === $dqDid2['text'] && $dqDid3['errorCode'] === 'NOT_FOUND' && dqFakeSeen() === [] && dynamicQrPublicView(fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID']))['state'] === 'active', 'O8: Pia cannot switch off or redraw Ola\'s code: the same "could not be found" as an unknown code, nothing sent');

// ⏳ O9. A code settled later gets its picture here.
dqFakeModes(['loseCreate', 'lookupDown']);
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'create', 'destination_url' => 'https://example.com/ola-later', 'picture_format' => 'png'], dqOptions());
$dqLater = fetchRedirectRowByUuid((string) $dqDid['uuid']);
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'LINK_NOT_CONFIRMED' && is_array($dqLater) && $dqLater['syncState'] === 'pending' && $dqLater['qrID'] === null, 'O9: the answer was lost: "pending", no picture, the member is told it is checked again');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], '>Being set up<') && str_contains($dqPage['html'], 'Short address not ready yet') && str_contains($dqPage['html'], 'only while the code is working'), 'O9: the page says "Being set up", in plain words, with no picture');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'picture', 'uuid' => (string) $dqLater['redirectUUID'], 'picture_format' => 'png'], dqOptions());
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'DYNAMIC_CODE_NOT_ACTIVE', 'O9: no picture while it is not working');
dqFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
$dqTidy = dynamicQrTidyPendingRows(array_merge(dqOptions(), ['staleMinutes' => 0, 'commandLine' => false]));
$dqLater = fetchRedirectRowByUuid((string) $dqLater['redirectUUID']);
dqCheck($dqLater['syncState'] === 'active' && $dqLater['qrID'] === null, 'O9: the tidy step settled it: working, still no picture');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'picture', 'uuid' => (string) $dqLater['redirectUUID'], 'picture_format' => 'svg'], dqOptions());
$dqLater = fetchRedirectRowByUuid((string) $dqLater['redirectUUID']);
$dqLaterPic = dqRows('SELECT `qrID`, `qrOutputFormat` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [(int) $dqLater['qrID']]);
dqCheck($dqDid['success'] === true && $dqLater['qrID'] !== null && $dqLaterPic[0]['qrOutputFormat'] === 'svg', 'O9: "Make the picture": an SVG picture, linked to the code');
$dqFirstPicId = (int) $dqLater['qrID'];
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'picture', 'uuid' => (string) $dqLater['redirectUUID'], 'picture_format' => 'pdf'], dqOptions());
$dqLater = fetchRedirectRowByUuid((string) $dqLater['redirectUUID']);
$dqOldPic = dqRows('SELECT `deletedAt` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [$dqFirstPicId]);
dqCheck($dqDid['success'] === true && (int) $dqLater['qrID'] !== $dqFirstPicId && $dqOldPic[0]['deletedAt'] !== null, 'O9: a new picture (PDF) replaces it, and the earlier one is set aside');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'picture', 'uuid' => (string) $dqLater['redirectUUID'], 'picture_format' => 'exe'], dqOptions());
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'INVALID_FORMAT', 'O9: a format not offered is refused');

// 🚫 O10. A suspended code: explained plainly, nothing can be changed or drawn.
dqExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP(), `suspensionAppliedAt` = UTC_TIMESTAMP() WHERE `redirectID` = ?', 'i', [(int) $dqLater['redirectID']]);
dqFakeModes([]);
$dqDid  = dynamicQrMemberAction($dqOla, ['action' => 'destination', 'uuid' => (string) $dqLater['redirectUUID'], 'destination_url' => 'https://example.com/ola-around'], dqOptions());
$dqDid2 = dynamicQrMemberAction($dqOla, ['action' => 'picture', 'uuid' => (string) $dqLater['redirectUUID'], 'picture_format' => 'png'], dqOptions());
$dqDid3 = dynamicQrMemberAction($dqOla, ['action' => 'switch_on', 'uuid' => (string) $dqLater['redirectUUID']], dqOptions());
dqCheck($dqDid['errorCode'] === 'REDIRECT_SUSPENDED' && $dqDid2['errorCode'] === 'REDIRECT_SUSPENDED' && $dqDid3['errorCode'] === 'REDIRECT_SUSPENDED' && dqFakeSeen() === [], 'O10: suspended: no change, no switch, no picture; nothing sent');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
$dqArticle = substr($dqPage['html'], (int) strpos($dqPage['html'], 'id="code-' . $dqLater['redirectUUID'] . '"'), 4000);
dqCheck(str_contains($dqArticle, '>Suspended<') && str_contains($dqArticle, 'We act on reports within one working day.') && !str_contains($dqArticle, 'ola-later') && !str_contains($dqArticle, 'name="action" value="destination"'), 'O10: the page says "Suspended" with the promise, hides the destination and offers no form');

// 📊 O11. Scan totals (decision 0033): counted on request, never asked again within minutes.
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'scans'], dqOptions());
$dqCounted = dqRows('SELECT `scanTotal`, `scanTotalAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $dqOlaCode['redirectID']])[0];
dqCheck($dqDid['success'] === true && (int) $dqCounted['scanTotal'] === 5 && $dqCounted['scanTotalAt'] !== null && dqFakeSeen() === ['GET urls/' . $dqOlaCode['shortCode']], 'O11: "Update scan totals": Go2My.Link\'s total (5) is kept; the suspended code is not asked about');
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'scans'], dqOptions());
dqCheck($dqDid['success'] === true && $dqDid['text'] === 'The scan totals are up to date.' && dqFakeSeen() === [], 'O11: pressed again at once: up to date, nothing sent');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], '5 scans in total, counted'), 'O11: the page shows "5 scans in total, counted ..."');
dqExec('UPDATE `tblQRRedirects` SET `scanTotalAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE `redirectID` = ?', 'i', [(int) $dqOlaCode['redirectID']]);
dqFakeModes(['down']);
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'scans'], dqOptions());
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'LINK_SERVICE_UNREACHABLE' && (int) dqRows('SELECT `scanTotal` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $dqOlaCode['redirectID']])[0]['scanTotal'] === 5, 'O11: Go2My.Link unreachable: told plainly, the last total kept');
dynamicQrNoteScanTotal((int) $dqOlaCode['redirectID'], 12);
dqCheck((int) dqRows('SELECT `scanTotal` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [(int) $dqOlaCode['redirectID']])[0]['scanTotal'] === 12, 'O11: the daily comparison\'s total is kept the same way (dynamicQrNoteScanTotal)');

// 🛡️ O12. The real page refuses a post without the right form token.
$dqBefore = fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID'])['destinationURL'];
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken, 'method' => 'POST', 'post' => ['csrf_token' => 'wrong', 'action' => 'switch_off', 'uuid' => (string) $dqOlaCode['redirectUUID']]]);
dqCheck(str_contains($dqPage['html'], 'Your session has expired') && dynamicQrPublicView(fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID']))['state'] === 'active' && fetchRedirectRowByUuid((string) $dqOlaCode['redirectUUID'])['destinationURL'] === $dqBefore, 'O12: a wrong form token: refused, nothing changed');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken, 'method' => 'POST', 'post' => ['csrf_token' => $dqCsrf, 'action' => 'switch_off', 'uuid' => '6f1c2a54-3b9e-4c1d-8e2f-0a1b2c3d4e5f']]);
dqCheck(str_contains($dqPage['html'], 'That dynamic code could not be found.') && $dqPage['err'] === '', 'O12: the real page answers an unknown code plainly');

// ⏸️ O13. Switched off while Ola has codes: shown read-only, nothing can be changed.
dqSetting('dynamic_qr_enabled', '0');
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], 'paused') && str_contains($dqPage['html'], (string) $dqOlaCode['shortCode']) && !str_contains($dqPage['html'], 'name="action" value="destination"') && !str_contains($dqPage['html'], 'id="dynamic-create-form"'), 'O13: switched off: her codes shown, "paused", no form');
$dqDid = dynamicQrMemberAction($dqOla, ['action' => 'destination', 'uuid' => (string) $dqOlaCode['redirectUUID'], 'destination_url' => 'https://example.com/paused'], dqOptions());
dqCheck($dqDid['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE', 'O13: ...and a post is refused by the flow itself');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], 'id="dynamic-codes-link"'), 'O13: the account page still links to her codes');
dqSetting('dynamic_qr_enabled', '1');

// 🔢 O14. At the limit: the form gives way to a plain reason.
dqFakeModes([]);
dynamicQrMemberAction($dqOla, ['action' => 'create', 'destination_url' => 'https://ola-three.example.org/', 'picture_format' => 'png'], dqOptions());
$dqAvail = dynamicQrMemberAvailability($dqOla);
$dqPage = dqRenderPage($dqDbName, ['page' => $dqMembers, 'token' => $dqOlaToken]);
dqCheck($dqAvail['why'] === 'limit' && str_contains($dqPage['html'], '3 of 3 used') && str_contains($dqPage['html'], 'You have used all 3') && !str_contains($dqPage['html'], 'id="dynamic-create-form"'), 'O14: at 3 of 3 the page says so, with no form');
$dqPage = dqRenderPage($dqDbName, ['page' => 'index.php', 'token' => $dqOlaToken]);
dqCheck(str_contains($dqPage['html'], 'id="qr-dynamic-card"') && !str_contains($dqPage['html'], 'id="qr-dynamic-form"') && str_contains($dqPage['html'], 'See why on My dynamic codes'), 'O14: the generator points to the reason instead of a form');

// ==============================================================================
// P. Deleting an account: the member chooses what happens to their dynamic codes (decision 0050, #184)
// ==============================================================================
echo PHP_EOL . 'P. Account deletion and dynamic codes (decision 0050)' . PHP_EOL;
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
dynamicQrUpgrade0011Ready(true);
dqCheck(dynamicQrUpgrade0011Ready(), 'P0: upgrade 0011 is applied');

/**
 * 🔎 One code with the deletion columns.
 *
 * @param int $dqId
 * @return array<string, mixed>
 */
function dqErasureRow(int $dqId): array
{
    return dqRows('SELECT `redirectID`, `shortCode`, `syncState`, `isActive`, `disabledReason`, `destinationURL`, `previousDestinationURL`, `suspendedAt`, `qrID`, `ownerErasedAt`, `erasureChoice`, `erasureSwitchOffDueAt`, `erasureSwitchedOffAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$dqId])[0];
}

/**
 * 🔗 Where the stand-in Go2My.Link points one short code.
 *
 * @param string $dqCode
 * @return string
 */
function dqRemoteOf(string $dqCode): string
{
    if (!isset($GLOBALS['dqFake']['links'][strtolower($dqCode)])) {
        return '';
    }
    return (string) $GLOBALS['dqFake']['links'][strtolower($dqCode)]['destination'];
}

/**
 * ➕ Make one code for a member through the page's flow; returns its row number.
 *
 * @param int    $dqUserID
 * @param string $dqDestination
 * @param array  $dqModes
 * @return int
 */
function dqMakeCode(int $dqUserID, string $dqDestination, array $dqModes = []): int
{
    dqFakeModes($dqModes);
    $dqDid = dynamicQrMemberAction($dqUserID, ['action' => 'create', 'destination_url' => $dqDestination, 'picture_format' => 'png'], dqOptions());
    return (int) fetchRedirectRowByUuid((string) $dqDid['uuid'])['redirectID'];
}

$dqCron = static function (array $dqExtra = []): array {
    return dynamicQrApplyErasureSwitchOffs(dqOptions(array_merge(['siteCopy' => 'live', 'commandLine' => true], $dqExtra)));
};

// 🧱 Quinn: two working codes, one suspended, one being set up, one held and not proved ours.
$dqQuinn = dqUser('quinn');
adminSetUserLimitOverride($dqAdmin, $dqQuinn, 'dynamic_codes', 6, 'Deletion test');
dqForgetLimits($dqQuinn);
$dqQa = dqMakeCode($dqQuinn, 'https://quinn-a.example.org/');
dqFakeModes([]);
dynamicQrMemberAction($dqQuinn, ['action' => 'destination', 'uuid' => (string) fetchRedirectRowById($dqQa)['redirectUUID'], 'destination_url' => 'https://quinn-a.example.org/now'], dqOptions());
$dqQb = dqMakeCode($dqQuinn, 'https://quinn-b.example.org/');
$dqQc = dqMakeCode($dqQuinn, 'https://quinn-c.example.org/');
dqExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP(), `suspensionAppliedAt` = UTC_TIMESTAMP(), `suspensionNote` = ? WHERE `redirectID` = ?', 'si', ['Reported three times', $dqQc]);
$GLOBALS['dqFake']['links'][strtolower((string) fetchRedirectRowById($dqQc)['shortCode'])]['destination'] = dynamicQrUnavailablePageUrl('https://cuercode.net', (string) fetchRedirectRowById($dqQc)['shortCode']);
$dqQd = dqMakeCode($dqQuinn, 'https://quinn-d.example.org/', ['loseCreate', 'lookupDown']);
$dqQe = dqMakeCode($dqQuinn, 'https://quinn-e.example.org/');
dqExec("UPDATE `tblQRRedirects` SET `syncState` = 'unconfirmed', `lastSyncError` = 'link_not_proven' WHERE `redirectID` = ?", 'i', [$dqQe]);
$dqQuinnCodes = [$dqQa, $dqQb, $dqQc, $dqQd, $dqQe];
dqCheck(dqErasureRow($dqQa)['previousDestinationURL'] === 'https://quinn-a.example.org/' && dqErasureRow($dqQa)['qrID'] !== null && dqErasureRow($dqQd)['syncState'] === 'pending' && dynamicQrCountHeldCodes($dqQuinn) === 5, 'P0: Quinn holds 5 codes (working with a picture and an earlier destination, suspended, being set up, held)');
$dqQuinnPicture = (int) dqErasureRow($dqQa)['qrID'];

// 🗳️ P1. A choice that is not one of the five: refused, nothing changed.
$dqOut = eraseUserAccount($dqQuinn, 'Dq-pass-quinn', true, 'keep_2_years', dqOptions());
dqCheck(!$dqOut['success'] && $dqOut['httpCode'] === 400 && $dqOut['errorCode'] === 'INVALID_DYNAMIC_CODES_CHOICE' && dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqQuinn])[0]['status'] === 'active' && dqErasureRow($dqQa)['ownerErasedAt'] === null, 'P1: "keep_2_years": 400 INVALID_DYNAMIC_CODES_CHOICE, the account and its codes untouched');

// 🔒 P2. A change of Quinn's is being sent (her lock is held elsewhere): refused, nothing changed.
$dqOther = new \mysqli(dqEnv('HOST'), dqEnv('USER'), dqEnv('PASS'), $dqDbName, (int) $dqPort);
$dqOther->query("SELECT GET_LOCK('" . CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $dqQuinn . "', 0)");
$dqOut = eraseUserAccount($dqQuinn, 'Dq-pass-quinn', true, 'switch_off', dqOptions());
$dqOther->close();
dqCheck(!$dqOut['success'] && $dqOut['httpCode'] === 429 && $dqOut['errorCode'] === 'DYNAMIC_LOCK_BUSY' && dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqQuinn])[0]['status'] === 'active' && dqErasureRow($dqQa)['ownerErasedAt'] === null, 'P2: her lock busy: 429 DYNAMIC_LOCK_BUSY, nothing erased');

// 🗑️ P3. "Switch off" while Go2My.Link cannot be reached: the account is erased anyway.
dqFakeModes(['down']);
$dqOut = eraseUserAccount($dqQuinn, 'Dq-pass-quinn', true, 'switch_off', dqOptions(['commandLine' => false]));
dqCheck($dqOut['success'] === true && dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqQuinn])[0]['status'] === 'deleted', 'P3: erased even though Go2My.Link is down');
dqCheck($dqOut['data']['dynamic_codes']['count'] === 5 && $dqOut['data']['dynamic_codes']['choice'] === 'switch_off' && $dqOut['data']['dynamic_codes']['switch_off_at'] === $dqOut['data']['erased_at'], 'P3: the answer says 5 codes, "switch_off", due now');
$dqMarked = 0;
foreach ($dqQuinnCodes as $dqId) {
    $dqRowP = dqErasureRow($dqId);
    if ($dqRowP['ownerErasedAt'] !== null && $dqRowP['erasureChoice'] === 'switch_off' && $dqRowP['erasureSwitchOffDueAt'] !== null && $dqRowP['previousDestinationURL'] === null) {
        $dqMarked++;
    }
}
dqCheck($dqMarked === 5, 'P3: all 5 codes record the deletion, the choice and the time; no earlier destination is kept');
dqCheck(dqRows('SELECT `deletedAt` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [$dqQuinnPicture])[0]['deletedAt'] !== null, 'P3: the codes\' pictures are set aside');
dqCheck(dqFakeSeen() === ['PUT urls/' . dqErasureRow($dqQa)['shortCode']] && (int) dqErasureRow($dqQa)['isActive'] === 1 && dqErasureRow($dqQa)['erasureSwitchedOffAt'] === null, 'P3: one switch-off was tried at once, Go2My.Link could not take it, so it stopped; the code waits for the cron job');

// ⏱️ P4. The cron job without a declared site copy: nothing sent; the suspended code needs nothing sent.
dqFakeModes([]);
$dqStep = $dqCron(['siteCopy' => 'unknown']);
$dqLines = implode(' ', dynamicQrApplyErasureSwitchOffLines($dqStep));
dqCheck($dqStep['ok'] && $dqStep['skipped'] === 'copy_unknown' && dqFakeSeen() === [] && $dqStep['waiting'] === 2 && $dqStep['stuck'] === 2 && str_contains($dqLines, 'CUERCODE_SITE_COPY=live'), 'P4: no declared copy: nothing sent, 2 waiting, 2 left for the tidy step or an admin, and the output says how to fix it');
$dqRowC = dqErasureRow($dqQc);
dqCheck($dqRowC['suspendedAt'] !== null && (int) $dqRowC['isActive'] === 0 && $dqRowC['disabledReason'] === 'owner' && $dqRowC['destinationURL'] === 'https://quinn-c.example.org/' && $dqRowC['erasureSwitchedOffAt'] !== null, 'P4: the suspended code stays suspended, is marked off, and keeps its destination (the abuse record)');

// 🔌 P5. With the copy declared: the two working codes are switched off on Go2My.Link first.
dqFakeModes([]);
$dqStep = $dqCron();
$dqRowA = dqErasureRow($dqQa);
$dqRowB = dqErasureRow($dqQb);
dqCheck($dqStep['off'] === 2 && $dqStep['stuck'] === 2 && str_contains(dqRemoteOf((string) $dqRowA['shortCode']), '/unavailable/?code=') && str_contains(dqRemoteOf((string) $dqRowB['shortCode']), '/unavailable/?code='), 'P5: both working codes now point at the neutral page on Go2My.Link');
dqCheck((int) $dqRowA['isActive'] === 0 && $dqRowA['disabledReason'] === 'owner' && $dqRowA['destinationURL'] === '' && $dqRowA['erasureSwitchedOffAt'] !== null && $dqRowB['destinationURL'] === '', 'P5: ...then are marked off here, with their destinations removed');
dqFakeModes([]);
$dqStep = $dqCron();
dqCheck($dqStep['looked'] === 0 && dqFakeSeen() === [], 'P5: the next run has nothing more to send');
$dqGone = dqRows("SELECT `additionalData` FROM `tblActivityLog` WHERE `activityType` = 'dynamic_code_owner_gone_off'");
dqCheck(count($dqGone) === 3 && !str_contains(json_encode($dqGone), '@') && !str_contains(json_encode($dqGone), 'example.org'), 'P5: each switch-off is in the activity log, with no address or destination');

// ⏳ P6. The code being set up: settled by the tidy step, then switched off; the held one waits for an admin.
dqFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
dynamicQrTidyPendingRows(array_merge(dqOptions(), ['staleMinutes' => 0, 'commandLine' => false]));
dqCheck(dqErasureRow($dqQd)['syncState'] === 'active', 'P6: the tidy step settled the code that was being set up');
dqFakeModes([]);
$dqStep = $dqCron();
$dqRowD = dqErasureRow($dqQd);
$dqRowE = dqErasureRow($dqQe);
dqCheck($dqStep['off'] === 1 && str_contains(dqRemoteOf((string) $dqRowD['shortCode']), '/unavailable/?code=') && $dqRowD['erasureSwitchedOffAt'] !== null, 'P6: ...and the next run switched it off');
dqCheck($dqStep['stuck'] === 1 && $dqRowE['erasureSwitchedOffAt'] === null && dqRemoteOf((string) $dqRowE['shortCode']) === 'https://quinn-e.example.org/' && !in_array('PUT urls/' . $dqRowE['shortCode'], dqFakeSeen(), true) && str_contains(implode(' ', dynamicQrApplyErasureSwitchOffLines($dqStep)), 'waiting for the tidy step or an admin'), 'P6: the held code not proved ours is never sent anything; it is counted for an admin');

dqFakeModes([]);
$dqInner = dynamicQrApplyErasureSwitchOffLocked($dqQe, dynamicQrGo2Options(dqOptions()), '');
dqCheck($dqInner['outcome'] === 'admin' && dqFakeSeen() === [] && dqErasureRow($dqQe)['erasureSwitchedOffAt'] === null, 'P6: even called directly, the inner step sends nothing to a held link not proved ours (the second layer)');

// ↩️ P7. Lifting the suspension later keeps the code off (it points at the neutral page, not its destination).
dqFakeModes([]);
$dqLift = dynamicQrRestore($dqQc, $dqAdmin, 'Checked after the owner left', dqOptions());
dqCheck($dqLift['ok'] === true && dqErasureRow($dqQc)['suspendedAt'] === null && str_contains(dqRemoteOf((string) $dqRowC['shortCode']), '/unavailable/?code=') && (int) dqErasureRow($dqQc)['isActive'] === 0, 'P7: lifted: Go2My.Link still points at the neutral page, never back at the destination');

// 🗓️ P8. "Keep for 90 days": the codes keep working, stay reportable, keep being checked.
$dqRae = dqUser('rae');
$dqR1  = dqMakeCode($dqRae, 'https://rae.example.net/');
dqFakeModes([]);
$dqOut = eraseUserAccount($dqRae, 'Dq-pass-rae', true, 'keep_90_days', dqOptions(['commandLine' => false]));
$dqRowR = dqErasureRow($dqR1);
$dqDays = (int) dqRows('SELECT DATEDIFF(`erasureSwitchOffDueAt`, `ownerErasedAt`) AS `d` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$dqR1])[0]['d'];
dqCheck($dqOut['success'] === true && $dqRowR['erasureChoice'] === 'keep_90_days' && $dqDays === 90 && (int) $dqRowR['isActive'] === 1 && dqRemoteOf((string) $dqRowR['shortCode']) === 'https://rae.example.net/' && dqFakeSeen() === [], 'P8: erased; the code keeps working, due in 90 days, nothing sent to Go2My.Link');
$dqStep = $dqCron();
dqCheck((int) dqErasureRow($dqR1)['isActive'] === 1 && dqErasureRow($dqR1)['erasureSwitchedOffAt'] === null, 'P8: the cron job leaves it alone until then');
dqCheck(abuseFindRedirectIdByCode((string) $dqRowR['shortCode']) === $dqR1 && abuseFindRedirectIdByCode('https://QRmy.Link/' . $dqRowR['shortCode']) === $dqR1, 'P8: it can still be reported (the report page finds it)');
dqCheck(dynamicQrAccountEmail($dqRae) === '', 'P8: nobody is emailed about it (the deleted account\'s placeholder address is never used)');
dqExec('UPDATE `tblQRRedirects` SET `safetyCheckedAt` = NULL WHERE `redirectID` = ?', 'i', [$dqR1]);
$dqRecheck = dynamicQrRecheckSafety(dqOptions(['afterHours' => 0, 'commandLine' => false]));
dqCheck($dqRecheck['checked'] >= 1 && dqRows('SELECT `safetyCheckedAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$dqR1])[0]['safetyCheckedAt'] !== null, 'P8: the daily link-safety re-check still checks it');
dqExec('UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `redirectID` = ?', 'i', [$dqR1]);
dqFakeModes([]);
$dqStep = $dqCron();
dqCheck($dqStep['off'] === 1 && str_contains(dqRemoteOf((string) $dqRowR['shortCode']), '/unavailable/?code=') && dqErasureRow($dqR1)['destinationURL'] === '', 'P8: when the 90 days are up, the cron job switches it off');

// ♾️ P9. "Keep for ever": never switched off; a suspension stays; nobody is emailed.
$dqSam = dqUser('sam');
$dqS1  = dqMakeCode($dqSam, 'https://sam.example.net/');
$dqOut = eraseUserAccount($dqSam, 'Dq-pass-sam', true, 'keep_forever', dqOptions(['commandLine' => false]));
dqCheck($dqOut['success'] === true && $dqOut['data']['dynamic_codes']['switch_off_at'] === null && dqErasureRow($dqS1)['erasureSwitchOffDueAt'] === null && dqErasureRow($dqS1)['erasureChoice'] === 'keep_forever', 'P9: "keep_forever": never due');
$dqStep = $dqCron();
dqCheck((int) dqErasureRow($dqS1)['isActive'] === 1 && dqRemoteOf((string) dqErasureRow($dqS1)['shortCode']) === 'https://sam.example.net/', 'P9: the cron job never switches it off');
$dqQueueBefore = (int) dqRows('SELECT COUNT(*) AS `c` FROM `tblEmailQueue`')[0]['c'];
dqFakeModes([]);
$dqSuspended = dynamicQrSuspend($dqS1, ['type' => 'admin', 'admin' => $dqAdmin], 'Harmful page found by hand', dqOptions(['source' => 'admin']));
$dqToDeleted = (int) dqRows("SELECT COUNT(*) AS `c` FROM `tblEmailQueue` WHERE `toAddress` LIKE '%@deleted.invalid'")[0]['c'];
dqCheck($dqSuspended['outcome'] === 'suspended' && dqErasureRow($dqS1)['suspendedAt'] !== null && $dqToDeleted === 0, 'P9: an admin can still suspend it; no email goes to the deleted account (' . ((int) dqRows('SELECT COUNT(*) AS `c` FROM `tblEmailQueue`')[0]['c'] - $dqQueueBefore) . ' notice(s) to others)');
$dqStep = $dqCron();
dqCheck(dqErasureRow($dqS1)['suspendedAt'] !== null && dqErasureRow($dqS1)['erasureSwitchedOffAt'] === null, 'P9: ...and it stays suspended');

// 🖥️ P10. The real account page: the choice is offered only to a member with codes, "switch off" ticked.
$dqTia      = dqUser('tia');
$dqTiaToken = dqSession($dqTia);
$dqT1       = dqMakeCode($dqTia, 'https://tia.example.net/');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqTiaToken]);
dqCheck(str_contains($dqPage['html'], 'id="erase-dynamic-codes"') && str_contains($dqPage['html'], 'What should happen to your 1 dynamic code?') && preg_match('/value="switch_off"[^>]*checked/s', $dqPage['html']) === 1 && substr_count($dqPage['html'], 'name="erase_dynamic_codes"') === 5 && str_contains($dqPage['html'], 'Codes we have suspended stay suspended'), 'P10: Tia sees the five choices, "switch off" ticked, and what happens to suspended and kept codes');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqPiaToken]);
dqCheck(str_contains($dqPage['html'], 'Delete my account') && !str_contains($dqPage['html'], 'id="erase-dynamic-codes"'), 'P10: Pia, who has no dynamic codes, is not asked');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqTiaToken, 'method' => 'POST', 'post' => ['csrf_token' => $dqCsrf, 'erase_account_submit' => '1', 'erase_current_password' => 'Dq-pass-tia', 'erase_acknowledge' => '1', 'erase_confirm_phrase' => 'DELETE', 'erase_dynamic_codes' => 'keep_30_days']]);
dqCheck(dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqTia])[0]['status'] === 'deleted' && dqErasureRow($dqT1)['erasureChoice'] === 'keep_30_days' && (int) dqErasureRow($dqT1)['isActive'] === 1 && $dqPage['err'] === '', 'P10: deleting through the real page with "keep for 30 days": erased, the code kept working with that choice');
$dqUna      = dqUser('una');
$dqUnaToken = dqSession($dqUna);
$dqU1       = dqMakeCode($dqUna, 'https://una.example.net/');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqUnaToken, 'method' => 'POST', 'post' => ['csrf_token' => $dqCsrf, 'erase_account_submit' => '1', 'erase_current_password' => 'Dq-pass-una', 'erase_acknowledge' => '1', 'erase_confirm_phrase' => 'DELETE', 'erase_dynamic_codes' => 'keep_for_a_while']]);
dqCheck(dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqUna])[0]['status'] === 'active' && dqErasureRow($dqU1)['ownerErasedAt'] === null && str_contains($dqPage['html'], 'Choose what happens to your dynamic codes'), 'P10: a made-up choice posted to the page: refused, nothing erased');

// ==============================================================================
// R. Round eleven, Medium 1 (#190): nothing is made or changed for an owner
//    after their account is deleted (or suspended)
// ==============================================================================
echo PHP_EOL . 'R. Nothing lands after an account deletion (#190 Medium 1)' . PHP_EOL;

/**
 * 👶 Start one child process of this script; returns [process, pipes].
 *
 * @param array<int, string> $dqChildArgs
 * @return array{0: resource, 1: array}
 */
function dqStartChild(array $dqChildArgs): array
{
    $dqPipes = [];
    $dqProc  = proc_open(array_merge([PHP_BINARY, __FILE__], $dqChildArgs), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dqPipes, null, getenv());
    fclose($dqPipes[0]);
    return [$dqProc, $dqPipes];
}

/**
 * 👶 Wait for a child and read its @@RESULT@@ line ('crash:...' when none).
 *
 * @param array{0: resource, 1: array} $dqChild
 * @return string made | an error code | crash:...
 */
function dqFinishChild(array $dqChild): string
{
    $dqOut = (string) stream_get_contents($dqChild[1][1]);
    $dqErr = (string) stream_get_contents($dqChild[1][2]);
    fclose($dqChild[1][1]);
    fclose($dqChild[1][2]);
    proc_close($dqChild[0]);
    $dqMarker = strrpos($dqOut, '@@RESULT@@');
    if ($dqMarker === false) {
        return 'crash:' . substr($dqErr . $dqOut, 0, 300);
    }
    $dqDecoded = json_decode(trim(substr($dqOut, $dqMarker + 10)), true);
    if ($dqDecoded['ok'] === true) {
        return 'made';
    }
    return (string) $dqDecoded['errorCode'];
}

/**
 * ⏳ Wait (up to 5 s) until this many connections are waiting in GET_LOCK().
 *
 * @param int $dqWaiting
 * @return bool
 */
function dqWaitForLockWaiters(int $dqWaiting): bool
{
    $dqUntil = microtime(true) + 5;
    while (microtime(true) < $dqUntil) {
        $dqNow = (int) dqRows("SELECT COUNT(*) AS `c` FROM `INFORMATION_SCHEMA`.`PROCESSLIST` WHERE `INFO` LIKE 'SELECT GET_LOCK(%'")[0]['c'];
        if ($dqNow >= $dqWaiting) {
            return true;
        }
        usleep(50000);
    }
    return false;
}

/**
 * 🔎 The codes of one owner that still send people to their destination
 *    (made, switched on, not suspended, not switched off for a deletion).
 *
 * @param int $dqUserID
 * @return int
 */
function dqLiveCodes(int $dqUserID): int
{
    return (int) dqRows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` = 'active' AND `isActive` = 1 AND `suspendedAt` IS NULL AND `erasureSwitchedOffAt` IS NULL", 'i', [$dqUserID])[0]['c'];
}

// 🏁 R1. The race the review reproduced: Vic has NO codes; her first create
//    passes the account check and waits for her lock; meanwhile she deletes
//    her account. Before the fix the deletion did not take the lock (no codes
//    yet), finished at once, and the create then made a code that nobody
//    owned and nothing would ever switch off.
$dqVic   = dqUser('vic');
$dqOther = new \mysqli(dqEnv('HOST'), dqEnv('USER'), dqEnv('PASS'), $dqDbName, (int) $dqPort);
$dqOther->query("SELECT GET_LOCK('" . CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $dqVic . "', 0)");
$dqCreateChild = dqStartChild(['--child-create', $dqDbName, (string) $dqVic]);
$dqCreateWaits = dqWaitForLockWaiters(1);
$dqEraseChild  = dqStartChild(['--child-erase', $dqDbName, (string) $dqVic, 'vic']);
usleep(800000);
$dqOther->query("SELECT RELEASE_LOCK('" . CUERCODE_DYNAMIC_LOCK_NAME_PREFIX . $dqVic . "')");
$dqOther->close();
$dqCreateSaid = dqFinishChild($dqCreateChild);
$dqEraseSaid  = dqFinishChild($dqEraseChild);
dqCheck($dqCreateWaits && $dqEraseSaid === 'made' && dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqVic])[0]['status'] === 'deleted', 'R1: the create waited for Vic\'s lock while her account was deleted (create: ' . $dqCreateSaid . ', deletion: ' . $dqEraseSaid . ')');
$dqVicRows = dqRows('SELECT `redirectID`, `ownerErasedAt` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$dqVic]);
$dqVicUnmarked = 0;
foreach ($dqVicRows as $dqVicRow) {
    if ($dqVicRow['ownerErasedAt'] === null) {
        $dqVicUnmarked++;
    }
}
dqCheck($dqVicUnmarked === 0, 'R1: no code of hers escapes the deletion: either none was made, or it records the deletion (' . count($dqVicRows) . ' code(s), ' . $dqVicUnmarked . ' unmarked)');
dqFakeModes([]);
$dqCron();
dqCheck(dqLiveCodes($dqVic) === 0, 'R1: after the deletion and one cron run, nothing of hers still sends people anywhere');

// 🧮 R2. The same, step by step: a create that passed the first check before
//    the deletion reaches the locked step after it - refused, nothing saved.
$dqWyn = dqUser('wyn');
$dqOut = eraseUserAccount($dqWyn, 'Dq-pass-wyn', true, 'switch_off', dqOptions(['commandLine' => false]));
dqFakeModes([]);
$dqLate = dynamicQrReserveRow($dqWyn, 'https://wyn.example.net/', false);
dqCheck($dqOut['success'] === true && !$dqLate['ok'] && $dqLate['httpCode'] === 403 && dqStates($dqWyn) === [] && dqFakeSeen() === [], 'R2: a create\'s locked step after the deletion: 403, no row saved, nothing sent');

// ✏️ R3. A change of Xan's that passed its first check before she deleted her
//    account, and reaches the locked step after it (her code already switched
//    off for the deletion): before the fix it switched the code back on at a
//    new destination, live for ever with nobody able to change it.
$dqXan  = dqUser('xan');
$dqX1   = dqMakeCode($dqXan, 'https://xan.example.net/');
dqFakeModes([]);
$dqOut  = eraseUserAccount($dqXan, 'Dq-pass-xan', true, 'switch_off', dqOptions(['commandLine' => false]));
$dqRowX = dqErasureRow($dqX1);
dqCheck($dqOut['success'] === true && $dqRowX['erasureSwitchedOffAt'] !== null && str_contains(dqRemoteOf((string) $dqRowX['shortCode']), '/unavailable/?code='), 'R3 setup: Xan deleted her account; her code was switched off at once');
dqFakeModes([]);
$dqLate = dynamicQrApplyChange($dqXan, $dqX1, ['destination_url' => 'https://xan.example.net/after', 'active' => true], dynamicQrGo2Options(dqOptions()), dqOptions());
dqCheck(!$dqLate['ok'] && $dqLate['httpCode'] === 403 && dqFakeSeen() === [] && str_contains(dqRemoteOf((string) $dqRowX['shortCode']), '/unavailable/?code=') && dqErasureRow($dqX1)['destinationURL'] === '', 'R3: the change\'s locked step after the deletion: 403, nothing sent, the code stays off with no destination');

// 🧹 R4. The tidy step: a code still being set up when its owner left, and
//    one whose owner's account was suspended meanwhile, are settled pointing
//    at the neutral page and switched off - never live after the fact.
$dqYul  = dqUser('yul');
$dqY1   = dqMakeCode($dqYul, 'https://yul.example.net/', ['loseCreate', 'lookupDown']);
$dqZed  = dqUser('zed');
$dqZ1   = dqMakeCode($dqZed, 'https://zed.example.net/', ['loseCreate', 'lookupDown']);
dqFakeModes(['down']);
eraseUserAccount($dqYul, 'Dq-pass-yul', true, 'switch_off', dqOptions(['commandLine' => false]));
dqExec("UPDATE `tblUsers` SET `status` = 'suspended' WHERE `userID` = ?", 'i', [$dqZed]);
dqCheck(dqErasureRow($dqY1)['syncState'] === 'pending' && dqErasureRow($dqZ1)['syncState'] === 'pending', 'R4 setup: both codes are still being set up');
dqFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
dynamicQrTidyPendingRows(array_merge(dqOptions(), ['staleMinutes' => 0, 'commandLine' => false]));
$dqRowY = dqErasureRow($dqY1);
$dqRowZ = dqErasureRow($dqZ1);
dqCheck($dqRowY['syncState'] === 'active' && (int) $dqRowY['isActive'] === 0 && str_contains(dqRemoteOf((string) $dqRowY['shortCode']), '/unavailable/?code='), 'R4: the departed owner\'s code is settled at the neutral page and switched off, never at its destination');
dqCheck($dqRowZ['syncState'] === 'active' && (int) $dqRowZ['isActive'] === 0 && $dqRowZ['disabledReason'] === 'owner' && str_contains(dqRemoteOf((string) $dqRowZ['shortCode']), '/unavailable/?code='), 'R4: the suspended account\'s code is settled the same way (its owner can switch it on once the account is back)');
dqFakeModes([]);
$dqCron();
dqCheck(dqErasureRow($dqY1)['erasureSwitchedOffAt'] !== null && dqErasureRow($dqY1)['destinationURL'] === '', 'R4: the next deletion step finishes the departed owner\'s code (destination removed)');
dqExec("UPDATE `tblUsers` SET `status` = 'active' WHERE `userID` = ?", 'i', [$dqZed]);

// ↩️ R5. A lift after the owner left and their code's time came (the cron
//    step had not run yet): it stays off and its destination is removed.
$dqAbe  = dqUser('abe');
$dqA1   = dqMakeCode($dqAbe, 'https://abe.example.net/');
dqExec('UPDATE `tblQRRedirects` SET `suspendedAt` = UTC_TIMESTAMP(), `suspensionAppliedAt` = UTC_TIMESTAMP(), `suspensionNote` = ? WHERE `redirectID` = ?', 'si', ['Reported', $dqA1]);
$GLOBALS['dqFake']['links'][strtolower((string) fetchRedirectRowById($dqA1)['shortCode'])]['destination'] = dynamicQrUnavailablePageUrl('https://cuercode.net', (string) fetchRedirectRowById($dqA1)['shortCode']);
dqFakeModes([]);
eraseUserAccount($dqAbe, 'Dq-pass-abe', true, 'keep_30_days', dqOptions(['commandLine' => false]));
dqExec('UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `redirectID` = ?', 'i', [$dqA1]);
dqFakeModes([]);
$dqLift = dynamicQrRestore($dqA1, $dqAdmin, 'Checked after the owner left', dqOptions());
$dqRowA = dqErasureRow($dqA1);
dqCheck($dqLift['ok'] === true && $dqRowA['suspendedAt'] === null && str_contains(dqRemoteOf((string) $dqRowA['shortCode']), '/unavailable/?code=') && (int) $dqRowA['isActive'] === 0, 'R5: lifted: it still points at the neutral page, never back at its destination');
dqCheck($dqRowA['destinationURL'] === '' && $dqRowA['erasureSwitchedOffAt'] !== null && $dqRowA['disabledReason'] === 'owner', 'R5: ...its destination is removed and it is marked off for the deletion (#190 Low 4)');

// 🖼️ R6. No new picture for a departed owner's code (one they chose to keep).
$dqBea   = dqUser('bea');
$dqB1    = dqMakeCode($dqBea, 'https://bea.example.net/');
eraseUserAccount($dqBea, 'Dq-pass-bea', true, 'keep_forever', dqOptions(['commandLine' => false]));
$dqPicturesBefore = (int) dqRows('SELECT COUNT(*) AS `c` FROM `tblQRCodes`')[0]['c'];
$dqDrawn = dynamicQrDrawPicture(fetchRedirectRowById($dqB1), buildCustomizationFromRequest(['format' => 'png']));
dqCheck($dqDrawn['success'] === false && (int) dqRows('SELECT COUNT(*) AS `c` FROM `tblQRCodes`')[0]['c'] === $dqPicturesBefore && dqLiveCodes($dqBea) === 1, 'R6: the kept code keeps working, but no picture of it can be made any more');

// 🔁 R7 (#190 Low 2). A code Go2My.Link refuses goes to the back of the line.
$dqCyd = dqUser('cyd');
$dqC1  = dqMakeCode($dqCyd, 'https://cyd-1.example.net/');
$dqC2  = dqMakeCode($dqCyd, 'https://cyd-2.example.net/');
eraseUserAccount($dqCyd, 'Dq-pass-cyd', true, 'keep_forever', dqOptions(['commandLine' => false]));
dqExec('UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR) WHERE `ownerUserID` = ? AND `erasureSwitchedOffAt` IS NULL', 'i', [$dqCyd]);
dqExec('UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 HOUR) WHERE `redirectID` = ?', 'i', [$dqC1]);
dqFakeModes(['updateDown']);
$dqStep = $dqCron(['userId' => $dqCyd, 'batch' => 1]);
dqCheck($dqStep['failed'] === 1 && dqFakeSeen() === ['PUT urls/' . dqErasureRow($dqC1)['shortCode']] && dqRows('SELECT `erasureSwitchOffTriedAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$dqC1])[0]['erasureSwitchOffTriedAt'] !== null, 'R7: the longest-due code is tried first; Go2My.Link refuses it and the try is noted');
dqFakeModes([]);
$dqStep = $dqCron(['userId' => $dqCyd, 'batch' => 1]);
dqCheck($dqStep['off'] === 1 && dqErasureRow($dqC2)['erasureSwitchedOffAt'] !== null && dqErasureRow($dqC1)['erasureSwitchedOffAt'] === null, 'R7: the next run (room for one) switches off the code never tried, instead of trying the refused one again');
$dqStep = $dqCron(['userId' => $dqCyd, 'batch' => 1]);
dqCheck($dqStep['off'] === 1 && dqErasureRow($dqC1)['erasureSwitchedOffAt'] !== null, 'R7: ...and the refused one is tried again after it');

// 🗓️ R8 (#190 Low 4). "Keep for 90 days" with one code already switched off:
//    nothing keeps that one working, so it is due at once and its destination
//    goes now; the working code is kept.
$dqDot = dqUser('dot');
$dqD1  = dqMakeCode($dqDot, 'https://dot-on.example.net/');
$dqD2  = dqMakeCode($dqDot, 'https://dot-off.example.net/');
dqFakeModes([]);
dynamicQrChangeForOwner($dqDot, (string) fetchRedirectRowById($dqD2)['redirectUUID'], ['active' => false], dqOptions());
dqFakeModes([]);
$dqOut  = eraseUserAccount($dqDot, 'Dq-pass-dot', true, 'keep_90_days', dqOptions(['commandLine' => false]));
$dqRowD1 = dqErasureRow($dqD1);
$dqRowD2 = dqErasureRow($dqD2);
dqCheck($dqOut['success'] === true && (int) $dqRowD1['isActive'] === 1 && $dqRowD1['erasureSwitchedOffAt'] === null && $dqRowD1['destinationURL'] === 'https://dot-on.example.net/', 'R8: the working code keeps working for the 90 days, with its destination');
dqCheck($dqRowD2['erasureSwitchedOffAt'] !== null && $dqRowD2['destinationURL'] === '', 'R8: the code she had switched off is finished at once: no destination kept for 90 days (privacy notice 7.2)');

// 📧 R9 (#190 Low 3). The daily email lists a deleted account's held code
//    that only a person can deal with (Quinn's, from P6), with what to do.
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_monitor.php';
dqExec('UPDATE `tblQRRedirects` SET `erasureSwitchOffDueAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR) WHERE `redirectID` = ?', 'i', [$dqQe]);
$dqSection = dynamicQrMonitorErasureSection();
$dqSectionText = implode(' ', $dqSection['lines']);
dqCheck($dqSection['ok'] === true && str_contains($dqSection['title'], 'Codes of deleted accounts still to switch off') && str_contains($dqSectionText, (string) dqErasureRow($dqQe)['shortCode']) && str_contains($dqSectionText, 'ACTION NEEDED') && str_contains($dqSectionText, 'Go2My.Link dashboard'), 'R9: the held code of a deleted account is in the daily email, with what a person must do');
dqCheck(str_contains(implode(' ', dynamicQrApplyErasureSwitchOffLines(['ok' => true, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 1])), 'listed in the next daily dynamic-codes email') && str_contains(implode(' ', dynamicQrApplyErasureSwitchOffLines(['ok' => true, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 1])), '/admin/held-codes/') && !str_contains(implode(' ', dynamicQrApplyErasureSwitchOffLines(['ok' => true, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 1])), '/admin/abuse/'), 'R9: the cron line points to where they really are listed (#209 L1: the held-codes screen, and the NEXT daily email once due an hour)');

// 🧾 R10 (#190 Info 1). A list posted as the choice is refused quietly.
$dqEla      = dqUser('ela');
$dqElaToken = dqSession($dqEla);
dqMakeCode($dqEla, 'https://ela.example.net/');
$dqPage = dqRenderPage($dqDbName, ['page' => 'account/index.php', 'token' => $dqElaToken, 'method' => 'POST', 'post' => ['csrf_token' => $dqCsrf, 'erase_account_submit' => '1', 'erase_current_password' => 'Dq-pass-ela', 'erase_acknowledge' => '1', 'erase_confirm_phrase' => 'DELETE', 'erase_dynamic_codes' => ['keep_forever']]]);
dqCheck(dqRows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$dqEla])[0]['status'] === 'active' && str_contains($dqPage['html'], 'Choose what happens to your dynamic codes') && !str_contains($dqPage['err'] . $dqPage['html'], 'Array to string'), 'R10: a list posted as the choice: refused like any made-up choice, with no PHP warning');

// 🖼️ R11 (#190 Low 5). "Make a new picture": the earlier picture's file is
//    removed; an hourly limit per member; and the files go with the account.
/**
 * 🖼️ The stored picture of a code: [qrID, file path or ''].
 *
 * @param int $dqId
 * @return array{0: int, 1: string}
 */
function dqPictureOf(int $dqId): array
{
    $dqRow = dqRows('SELECT `q`.`qrID`, `q`.`qrFilePath` FROM `tblQRRedirects` AS `r` INNER JOIN `tblQRCodes` AS `q` ON `q`.`qrID` = `r`.`qrID` WHERE `r`.`redirectID` = ?', 'i', [$dqId])[0];
    return [(int) $dqRow['qrID'], dqPicturePath((string) $dqRow['qrFilePath'])];
}
$dqFlo  = dqUser('flo');
$dqF1   = dqMakeCode($dqFlo, 'https://fay.example.net/');
$dqFirst = dqPictureOf($dqF1);
$dqDid  = dynamicQrMemberAction($dqFlo, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqF1)['redirectUUID'], 'picture_format' => 'svg'], dqOptions());
$dqSecond = dqPictureOf($dqF1);
$dqFirstAfter = dqRows('SELECT `deletedAt`, `qrFilePath` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [$dqFirst[0]])[0];
dqCheck($dqFirst[1] !== '' && $dqDid['success'] === true && $dqSecond[0] !== $dqFirst[0] && is_file($dqSecond[1]) && !is_file($dqFirst[1]) && $dqFirstAfter['deletedAt'] !== null && $dqFirstAfter['qrFilePath'] === null, 'R11: a new picture: the earlier one is set aside AND its file is removed (the new file is there)');
for ($dqI = 0; $dqI < CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT; $dqI++) {
    dqExec("INSERT INTO `tblActivityLog` (`activityType`, `activityDetail`, `entityType`, `entityID`) VALUES ('dynamic_code_picture', 'test: an earlier picture', 'redirect', ?)", 'i', [$dqF1]);
}
$dqDid = dynamicQrMemberAction($dqFlo, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqF1)['redirectUUID'], 'picture_format' => 'png'], dqOptions());
dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === 'PICTURE_LIMIT_REACHED' && dqPictureOf($dqF1)[0] === $dqSecond[0] && str_contains($dqDid['text'], 'pictures you already made can still be downloaded'), 'R11: past ' . CUERCODE_DYNAMIC_PICTURE_HOURLY_LIMIT . ' new pictures in an hour: refused in plain words, the picture she has is kept');
dqExec("UPDATE `tblActivityLog` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE `activityType` = 'dynamic_code_picture' AND `entityID` = ?", 'i', [$dqF1]);
$dqDid = dynamicQrMemberAction($dqFlo, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqF1)['redirectUUID'], 'picture_format' => 'png'], dqOptions());
$dqThird = dqPictureOf($dqF1);
dqCheck($dqDid['success'] === true && !is_file($dqSecond[1]) && is_file($dqThird[1]), 'R11: an hour later she can again (and the previous file is removed)');
eraseUserAccount($dqFlo, 'Dq-pass-flo', true, 'keep_forever', dqOptions(['commandLine' => false]));
dqCheck(!is_file($dqThird[1]) && dqRows('SELECT `qrFilePath` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [$dqThird[0]])[0]['qrFilePath'] === null && dqLiveCodes($dqFlo) === 1, 'R11: deleting the account removes the picture file too (the kept code still works)');

// ==============================================================================
// S. Decision 0054 (#167): a dynamic code keeps the style chosen for it
// ==============================================================================
echo PHP_EOL . 'S. A dynamic code keeps its chosen style (decision 0054)' . PHP_EOL;
require_once $dqSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_style.php';
dynamicQrUpgradeColumnsReady('0015', ['styleJSON'], true);
dqCheck(dynamicQrUpgrade0015Ready(), 'S0: upgrade 0015 is applied');

/**
 * 🎨 The kept style of a code (decoded), or null.
 *
 * @param int $dqId
 * @return array<string, mixed>|null
 */
function dqStyleOf(int $dqId): ?array
{
    $dqText = dqRows('SELECT `styleJSON` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$dqId])[0]['styleJSON'];
    if ($dqText === null) {
        return null;
    }
    return json_decode((string) $dqText, true);
}

/**
 * 🖼️ The drawing settings and file of a code's current picture.
 *
 * @param int $dqId
 * @return array{options: array<string, mixed>, file: string, format: string, payload: string}
 */
function dqPictureFacts(int $dqId): array
{
    $dqRow = dqRows('SELECT `q`.`qrOptions`, `q`.`qrFilePath`, `q`.`qrOutputFormat`, `q`.`qrPayload` FROM `tblQRRedirects` AS `r` INNER JOIN `tblQRCodes` AS `q` ON `q`.`qrID` = `r`.`qrID` WHERE `r`.`redirectID` = ?', 'i', [$dqId])[0];
    return ['options' => (array) json_decode((string) $dqRow['qrOptions'], true), 'file' => dqPicturePath((string) $dqRow['qrFilePath']), 'format' => (string) $dqRow['qrOutputFormat'], 'payload' => (string) $dqRow['qrPayload']];
}

/**
 * 📦 Keep a copy of a code's picture for the QR reader check (only when
 *    CUERCODE_IT_DUMP_DIR names a folder; nothing is written otherwise).
 *
 * @param int    $dqId
 * @param string $dqLabel
 * @return void
 */
function dqDumpPicture(int $dqId, string $dqLabel): void
{
    $dqDir = getenv('CUERCODE_IT_DUMP_DIR');
    if (!is_string($dqDir) || $dqDir === '' || !is_dir($dqDir)) {
        return;
    }
    $dqFacts = dqPictureFacts($dqId);
    $dqName  = preg_replace('/[^a-z0-9-]+/', '-', strtolower($dqLabel)) . '.' . strtolower($dqFacts['format']);
    copy($dqFacts['file'], $dqDir . DIRECTORY_SEPARATOR . $dqName);
    $dqManifest = $dqDir . DIRECTORY_SEPARATOR . 'manifest.json';
    $dqList = [];
    if (is_file($dqManifest)) {
        $dqList = (array) json_decode((string) file_get_contents($dqManifest), true);
    }
    $dqList[] = ['file' => $dqDir . DIRECTORY_SEPARATOR . $dqName, 'expected' => $dqFacts['payload'], 'label' => $dqLabel];
    file_put_contents($dqManifest, (string) json_encode($dqList, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

$dqStyleNavy = ['fg_color' => '#1a237e', 'bg_color' => '#fffde7', 'marker_color' => '#b71c1c', 'pattern' => 'round', 'marker_border' => 'square', 'marker_center' => 'square',
    'logo' => 'emoji:1f600', 'logo_size_pct' => 22, 'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME', 'frame_color' => '#1a237e', 'ecc' => 'M', 'format' => 'svg', 'size' => 600];
$dqGil = dqUser('gil');
adminSetUserLimitOverride($dqAdmin, $dqGil, 'dynamic_codes', 10, 'Style tests');
dqForgetLimits($dqGil);

// 🎨 S1. Made on the generator page with a style: kept, and the first picture drawn from it.
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'create', 'destination_url' => 'https://gil.example.net/menu', 'picture_format' => 'svg', 'style_json' => (string) json_encode($dqStyleNavy)], dqOptions());
$dqG1  = (int) fetchRedirectRowByUuid((string) $dqDid['uuid'])['redirectID'];
$dqKept = dqStyleOf($dqG1);
dqCheck($dqDid['success'] === true && is_array($dqKept) && $dqKept['fg_color'] === '#1a237e' && $dqKept['logo'] === 'emoji:1f600' && $dqKept['frame_style'] === 'banner-bottom' && !isset($dqKept['format']), 'S1: the code keeps the chosen colours, emoji logo and frame (not the format)');
$dqPic = dqPictureFacts($dqG1);
dqCheck($dqPic['format'] === 'svg' && $dqPic['options']['fg_color'] === '#1a237e' && $dqPic['options']['marker_color'] === '#b71c1c' && $dqPic['options']['pattern'] === 'round' && $dqPic['options']['logo'] === 'emoji:1f600' && $dqPic['options']['frame_label'] === 'SCAN ME', 'S1: its first picture is drawn from that style');
dqCheck($dqPic['options']['ecc'] === 'H' && stripos((string) file_get_contents($dqPic['file']), '#1a237e') !== false, 'S1: ...with error correction H because of the logo, and the colour is really in the picture');
dqCheck(str_starts_with($dqPic['payload'], 'https://QRmy.Link/'), 'S1: the picture still prints the short address (' . $dqPic['payload'] . ')');
dqDumpPicture($dqG1, 'S1 navy round emoji banner svg');

// 🖼️ S2. "Make a new picture" (another format) keeps the style.
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqG1)['redirectUUID'], 'picture_format' => 'png'], dqOptions());
$dqPic = dqPictureFacts($dqG1);
dqCheck($dqDid['success'] === true && $dqPic['format'] === 'png' && $dqPic['options']['fg_color'] === '#1a237e' && $dqPic['options']['frame_style'] === 'banner-bottom' && $dqPic['options']['ecc'] === 'H', 'S2: a new picture in PNG keeps the same style');
dqDumpPicture($dqG1, 'S2 navy round emoji banner png');
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqG1)['redirectUUID'], 'picture_format' => 'pdf'], dqOptions());
dqCheck($dqDid['success'] === true && dqPictureFacts($dqG1)['format'] === 'pdf' && dqPictureFacts($dqG1)['options']['fg_color'] === '#1a237e', 'S2: ...and in PDF');
dqDumpPicture($dqG1, 'S2 navy round emoji banner pdf');

// 📤 S3. An uploaded logo: kept with the code (the member's own picture).
$dqImg = imagecreatetruecolor(120, 120);
imagefill($dqImg, 0, 0, imagecolorallocate($dqImg, 0, 121, 107));
imagefilledellipse($dqImg, 60, 60, 80, 80, imagecolorallocate($dqImg, 255, 255, 255));
ob_start();
imagepng($dqImg);
$dqLogoUri = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'create', 'destination_url' => 'https://gil.example.net/upload', 'picture_format' => 'png', 'style_json' => (string) json_encode(['fg_color' => '#004d40', 'bg_color' => '#ffffff', 'logo' => 'upload', 'logo_data' => $dqLogoUri, 'logo_mime' => 'image/png', 'logo_size_pct' => 25, 'frame_style' => 'none'])], dqOptions());
$dqG2 = (int) fetchRedirectRowByUuid((string) $dqDid['uuid'])['redirectID'];
$dqKept = dqStyleOf($dqG2);
dqCheck($dqDid['success'] === true && $dqKept['logo'] === 'upload' && $dqKept['logo_data'] === $dqLogoUri && dqPictureFacts($dqG2)['options']['ecc'] === 'H', 'S3: an uploaded logo is kept with the code and its picture uses it');
dqDumpPicture($dqG2, 'S3 uploaded logo png');
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqG2)['redirectUUID'], 'picture_format' => 'svg'], dqOptions());
dqCheck($dqDid['success'] === true && str_contains((string) file_get_contents(dqPictureFacts($dqG2)['file']), 'data:image/png;base64,'), 'S3: ...also in a new SVG picture');
dqDumpPicture($dqG2, 'S3 uploaded logo svg');

// 🚫 S4. Refused before any place is taken.
$dqHeldBefore = dynamicQrCountHeldCodes($dqGil);
foreach ([
    'STYLE_CONTRAST_TOO_LOW'  => ['fg_color' => '#cccccc', 'bg_color' => '#ffffff'],
    // 🔳 #194: rounded markers with dots are drawn readably now, so the
    //    unreadable choice tried here is a code with no quiet zone.
    'STYLE_NOT_SCANNABLE'     => ['quiet_zone' => false],
    'LOGO_NOT_ALLOWED'        => ['logo' => '/etc/passwd'],
    'INVALID_CUSTOMIZATION'   => 'not json at all',
] as $dqWant => $dqBadStyle) {
    $dqStyleText = $dqBadStyle;
    if (is_array($dqBadStyle)) {
        $dqStyleText = (string) json_encode($dqBadStyle);
    }
    dqFakeModes([]);
    $dqDid = dynamicQrMemberAction($dqGil, ['action' => 'create', 'destination_url' => 'https://gil.example.net/refused', 'picture_format' => 'png', 'style_json' => $dqStyleText], dqOptions());
    dqCheck($dqDid['success'] === false && $dqDid['errorCode'] === $dqWant && str_contains($dqDid['text'], 'No dynamic code was made') && dynamicQrCountHeldCodes($dqGil) === $dqHeldBefore && dqFakeSeen() === [], 'S4: ' . $dqWant . ': refused in plain words, no place taken, nothing sent');
}

// ⏳ S5. A code whose answer was lost: settled later, and its picture made
//    then (on the member page) still uses its style.
dqFakeModes(['loseCreate', 'lookupDown']);
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'create', 'destination_url' => 'https://gil.example.net/later', 'picture_format' => 'png', 'style_json' => (string) json_encode(['fg_color' => '#4a148c', 'bg_color' => '#ffffff', 'logo' => 'emoji:2764', 'frame_style' => 'simple', 'pattern' => 'dot'])], dqOptions());
$dqG3 = (int) fetchRedirectRowByUuid((string) $dqDid['uuid'])['redirectID'];
dqCheck(fetchRedirectRowById($dqG3)['syncState'] === 'pending' && dqStyleOf($dqG3)['fg_color'] === '#4a148c', 'S5: the code is waiting (its answer was lost), with its style kept');
dqFakeModes(['lookupGivesUrl', 'lookupGivesQrId']);
dynamicQrTidyPendingRows(array_merge(dqOptions(), ['staleMinutes' => 0, 'commandLine' => false]));
dqFakeModes([]);
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqG3)['redirectUUID'], 'picture_format' => 'png'], dqOptions());
$dqPic = dqPictureFacts($dqG3);
dqCheck($dqDid['success'] === true && $dqPic['options']['fg_color'] === '#4a148c' && $dqPic['options']['pattern'] === 'dot' && $dqPic['options']['logo'] === 'emoji:2764' && $dqPic['options']['ecc'] === 'H', 'S5: settled by the tidy step later, its first picture still has the chosen style');
dqDumpPicture($dqG3, 'S5 purple dots heart simple frame png');

// 🧾 S6. A kept style that no longer passes the checks is never used.
dqExec('UPDATE `tblQRRedirects` SET `styleJSON` = ? WHERE `redirectID` = ?', 'si', [(string) json_encode(['fg_color' => '#eeeeee', 'bg_color' => '#ffffff', 'logo' => '/etc/passwd']), $dqG3]);
$dqDid = dynamicQrMemberAction($dqGil, ['action' => 'picture', 'uuid' => (string) fetchRedirectRowById($dqG3)['redirectUUID'], 'picture_format' => 'png'], dqOptions());
$dqPic = dqPictureFacts($dqG3);
dqCheck($dqDid['success'] === true && str_contains($dqDid['text'], 'in the plain style') && $dqPic['options']['fg_color'] === '#000000' && !isset($dqPic['options']['logo']), 'S6: a kept style that fails the checks again (checked on read): the picture is plain, and the member is told');

// 📤 S7. "Download my data" includes the style; the deletion removes it.
$dqExportG = collectAccountExportData($dqGil);
$dqByUuidG = [];
foreach ($dqExportG['dynamic_qr_codes'] as $dqExported) {
    $dqByUuidG[(string) $dqExported['uuid']] = $dqExported;
}
// 🖼️ #197 M2: an uploaded logo is written once, in uploaded_logos, and the style names it.
$dqStyleG2 = $dqByUuidG[(string) fetchRedirectRowById($dqG2)['redirectUUID']]['style'];
$dqRefG2   = (string) ($dqStyleG2['logo_data_ref'] ?? '');
dqCheck($dqByUuidG[(string) fetchRedirectRowById($dqG1)['redirectUUID']]['style']['logo'] === 'emoji:1f600' && !isset($dqStyleG2['logo_data']) && $dqRefG2 !== '' && ($dqExportG['uploaded_logos'][$dqRefG2] ?? null) === $dqLogoUri, 'S7: "Download my data" includes each code\'s style, an uploaded logo included (once, in uploaded_logos)');
eraseUserAccount($dqGil, 'Dq-pass-gil', true, 'keep_forever', dqOptions(['commandLine' => false]));
dqCheck((int) dqRows('SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `styleJSON` IS NOT NULL', 'i', [$dqGil])[0]['c'] === 0 && dqLiveCodes($dqGil) >= 2, 'S7: deleting the account removes every kept style (the kept codes still work)');

// ==============================================================================
// Q. The wording follows the switch: "coming soon" while off, available while on (WP4i, #171)
// ==============================================================================
echo PHP_EOL . 'Q. Documents and pricing follow the switch (WP4i)' . PHP_EOL;
$dqLimitSoon = '/Dynamic \\(editable\\) QR codes:\\s*<span class="badge[^"]*">\\s*<i[^>]*><\\/i>\\s*Coming soon/';
$dqLimitNow  = '/Dynamic \\(editable\\) QR codes:\\s*<strong>3<\\/strong>/';
foreach (['0' => 'off', '1' => 'on'] as $dqSwitch => $dqWord) {
    dqSetting('dynamic_qr_enabled', (string) $dqSwitch);
    $dqOn = ($dqSwitch === 1 || $dqSwitch === '1');
    $dqPricing = dqRenderPage($dqDbName, ['page' => 'pricing/index.php']);
    $dqTerms   = dqRenderPage($dqDbName, ['page' => 'terms.php']);
    $dqPrivacy = dqRenderPage($dqDbName, ['page' => 'privacy.php']);
    dqCheck($dqTerms['err'] === '' && str_contains($dqTerms['html'], 'id="dynamic-codes"') && str_contains($dqTerms['html'], 'id="dynamic-codes-coming-soon"') === !$dqOn, 'Q: ' . $dqWord . ': the terms describe how dynamic codes work' . ($dqOn ? '' : ', marked "coming soon"'));
    dqCheck($dqPrivacy['err'] === '' && str_contains($dqPrivacy['html'], 'id="dynamic-scans"') && str_contains($dqPrivacy['html'], 'id="dynamic-codes-deleted"') && str_contains($dqPrivacy['html'], 'id="dynamic-scans-coming-soon"') === !$dqOn, 'Q: ' . $dqWord . ': the privacy page covers scans and deletion' . ($dqOn ? '' : ', marked "coming soon"'));
    dqCheck($dqPricing['err'] === '' && preg_match($dqLimitSoon, $dqPricing['html']) === ($dqOn ? 0 : 1) && preg_match($dqLimitNow, $dqPricing['html']) === ($dqOn ? 1 : 0), 'Q: ' . $dqWord . ': the pricing page shows the Free plan\'s dynamic codes as ' . ($dqOn ? '3' : '"Coming soon"'));
    $dqRecipes = dqRenderPage($dqDbName, ['page' => 'developers/recipes/index.php']);
    dqCheck($dqRecipes['err'] === '' && str_contains($dqRecipes['html'], 'id="dynamic-coming-soon"') === !$dqOn && str_contains($dqRecipes['html'], '"type": "dynamic_url"') === $dqOn, 'Q: ' . $dqWord . ': the developer recipe is ' . ($dqOn ? 'shown' : '"coming soon"'));
    $dqPartners = dqRenderPage($dqDbName, ['page' => 'developers/partners/index.php']);
    dqCheck(str_contains($dqPartners['html'], 'Dynamic QR codes (coming soon)') === !$dqOn, 'Q: ' . $dqWord . ': the integrations page ' . ($dqOn ? 'says they are available' : 'says coming soon'));
}
dqSetting('dynamic_qr_enabled', '1');

// ==============================================================================
// M. Real HTTPS against the stand-in Go2My.Link server
// ==============================================================================
echo PHP_EOL . 'M. Real HTTPS against the stand-in server' . PHP_EOL;
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'test_tls.php';
$dqTlsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_dq_' . bin2hex(random_bytes(6));
mkdir($dqTlsDir, 0700);
$dqTls = testTlsMakeCertificates($dqTlsDir);
$dqKeyReal = 'g2ml_ItTestAb_' . str_repeat('r', 43);
$dqLog = $dqTlsDir . DIRECTORY_SEPARATOR . 'requests.log';
touch($dqLog);
$dqStandPipes = [];
$dqStand = proc_open([PHP_BINARY, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'go2mylink_standin_server.php', $dqTls['certFile'], $dqTls['keyFile'], $dqLog, $dqKeyReal], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dqStandPipes);
$dqStandPort = 0;
if ($dqTls['ok'] && is_resource($dqStand)) {
    stream_set_timeout($dqStandPipes[1], 10);
    if (preg_match('/^PORT (\d+)/', (string) fgets($dqStandPipes[1]), $dqPortMatch) === 1) {
        $dqStandPort = (int) $dqPortMatch[1];
    }
}
dqCheck($dqStandPort > 0, 'the stand-in server listens on 127.0.0.1 (port ' . $dqStandPort . ')');
$dqReal = static function (string $dqScenario) use ($dqStandPort, $dqKeyReal, $dqTls): array {
    return ['go2mylink' => ['settings' => ['apiBaseUrl' => 'https://127.0.0.1:' . $dqStandPort . '/' . $dqScenario . '/api/v1', 'apiKey' => $dqKeyReal, 'keyUnreadable' => false, 'timeout' => 2, 'shortLinkBase' => 'https://QRmy.Link', 'problem' => ''], 'caFile' => $dqTls['caFile']], 'linkSafety' => dqOptions()['linkSafety']];
};
if ($dqStandPort > 0) {
    $dqFay = dqUser('fay');
    adminSetUserLimitOverride($dqAdmin, $dqFay, 'dynamic_codes', 10, 'HTTPS checks');
    dqForgetLimits($dqFay);
    $dqOut = createDynamicRedirectForOwner($dqFay, 'https://example.com/https', $dqReal('ok'));
    dqCheck($dqOut['ok'] && $dqOut['row']['syncState'] === 'active', 'HTTPS create: active');
    $dqFayUuid = (string) $dqOut['row']['redirectUUID'];
    $dqOut = dynamicQrChangeForOwner($dqFay, $dqFayUuid, ['active' => false], $dqReal('ok'));
    $dqLook = go2mylinkLookupLink((string) $dqOut['row']['shortCode'], $dqReal('ok')['go2mylink']);
    dqCheck($dqOut['ok'] && $dqLook['ok'] && str_contains($dqLook['data']['destinationUrl'], '/unavailable/?code='), 'HTTPS switch off: the stand-in now points at the switched-off page');
    $dqOut = dynamicQrChangeForOwner($dqFay, $dqFayUuid, ['active' => true, 'destination_url' => 'https://example.com/back'], $dqReal('ok'));
    $dqLook = go2mylinkLookupLink((string) $dqOut['row']['shortCode'], $dqReal('ok')['go2mylink']);
    dqCheck($dqOut['ok'] && $dqLook['data']['destinationUrl'] === 'https://example.com/back', 'HTTPS switch on with a new destination: confirmed on the stand-in');
    $dqOut = createDynamicRedirectForOwner($dqFay, 'https://example.com/slow', $dqReal('slowcreate'));
    dqCheck(!$dqOut['ok'] && fetchRedirectRowByUuid((string) $dqOut['extra']['redirect_uuid'])['syncState'] === 'unconfirmed', 'HTTPS create answered too late: looked up, held as "unconfirmed" (domain not confirmable today)');
    $dqOut = createDynamicRedirectForOwner($dqFay, 'https://example.com/slowurl', $dqReal('slowurl'));
    dqCheck(!$dqOut['ok'] && fetchRedirectRowByUuid((string) $dqOut['extra']['redirect_uuid'])['syncState'] === 'unconfirmed', 'HTTPS create answered too late, look-up with the short address but no QR id: held (Codex 3: not proved ours)');
    $dqOut = createDynamicRedirectForOwner($dqFay, 'https://example.com/slowproof', $dqReal('slowproof'));
    dqCheck($dqOut['ok'] && $dqOut['row']['syncState'] === 'active', 'HTTPS create answered too late, look-up WITH the short address and the QR id (all of Go2My.Link #276): recovered, active');
    $dqOut = createDynamicRedirectForOwner($dqFay, 'https://example.com/wrong', $dqReal('wrongdomain'));
    dqCheck(!$dqOut['ok'] && fetchRedirectRowByUuid((string) $dqOut['extra']['redirect_uuid'])['syncState'] === 'unconfirmed', 'HTTPS link made on another short domain: held, never printed');
    dqCheck(!str_contains((string) file_get_contents($dqLog), $dqKeyReal), 'the key never appears in what the stand-in recorded');
}
// ==============================================================================
// N. The real HTTP routes
// ==============================================================================
echo PHP_EOL . 'N. The real HTTP routes (built-in web server, stand-in Go2My.Link)' . PHP_EOL;
if ($dqStandPort > 0) {
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
    $dqGus = dqUser('gus');
    $dqHal = dqUser('hal');
    $dqScopes = ['generate', 'preview', 'download', 'save', 'qrcodes:read', 'qrcodes:write', 'dynamic'];
    // 🔑 Keys are stored the way createApiKeyForUser() stores them (that
    //    function needs a signed-in browser session, which this script has not).
    $dqMakeKey = static function (int $dqUserID, ?array $dqKeyScopes = null) use ($dqScopes): string {
        if ($dqKeyScopes !== null) {
            $dqScopes = $dqKeyScopes;
        }
        $dqRawKey = generateAPIKey();
        dqExec(
            'INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, `isActive`) VALUES (?, ?, ?, ?, ?, 1000, 100000, 1)',
            'sssis',
            [hashAPIKey($dqRawKey), getAPIKeyPrefix($dqRawKey), 'IT', $dqUserID, (string) json_encode($dqScopes)]
        );
        return $dqRawKey;
    };
    $dqGusKey = $dqMakeKey($dqGus);
    $dqHalKey = $dqMakeKey($dqHal);
    // 🔌 The site's own settings point at the stand-in (the address by hand:
    //    the admin screen rightly refuses 127.0.0.1); the key through the
    //    admin save, so it is stored encrypted as on a real site.
    dqSetting('go2mylink_api_base_url', 'https://127.0.0.1:' . $dqStandPort . '/ok/api/v1');
    adminSaveSetting(['key' => 'go2mylink_api_key'], $dqKeyReal, $dqAdmin);
    dqSetting('dynamic_qr_enabled', '1');
    // 🛡️ #183 Medium 3: the routes need a working link-safety check, so the
    //    site gets a Web Risk key and the web server a stand-in Web Risk on
    //    this machine (tests/lib/webrisk_standin_server.php, "safe"): nothing
    //    is sent to Google.
    $dqRiskKey  = 'AIzaItTestKey' . str_repeat('n', 26);
    $dqRiskLog  = tempnam(sys_get_temp_dir(), 'cuercode_it_dqrisk_');
    $dqRiskPipes = [];
    $dqRisk = proc_open([PHP_BINARY, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'webrisk_standin_server.php', $dqTls['certFile'], $dqTls['keyFile'], $dqRiskLog, $dqRiskKey], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dqRiskPipes);
    $dqRiskPort = 0;
    if (is_resource($dqRisk)) {
        stream_set_timeout($dqRiskPipes[1], 10);
        if (preg_match('/^PORT (\d+)/', (string) fgets($dqRiskPipes[1]), $dqRiskMatch) === 1) {
            $dqRiskPort = (int) $dqRiskMatch[1];
        }
    }
    adminSaveSetting(['key' => 'link_safety_webrisk_api_key'], $dqRiskKey, $dqAdmin);
    clearConfigCache();
    dqCheck($dqRiskPort > 0 && urlReputationHasUsableProvider(urlReputationReadSettings()), 'the stand-in Web Risk listens on 127.0.0.1 (port ' . $dqRiskPort . ') and the site has a Web Risk key');
    dqExec("UPDATE `tblSettings` SET `settingValue` = '1000' WHERE `settingKey` IN ('api_rate_limit_anonymous_per_min', 'api_rate_limit_anonymous_per_day')");

    $dqProbe = stream_socket_server('tcp://127.0.0.1:0');
    $dqHttpPort = (int) substr((string) stream_socket_get_name($dqProbe, false), strrpos((string) stream_socket_get_name($dqProbe, false), ':') + 1);
    fclose($dqProbe);
    $dqWebLog = tempnam(sys_get_temp_dir(), 'cuercode_it_dqweb_');
    $dqWeb = itWebServerStart(
        ['-d', 'curl.cainfo=' . $dqTls['caFile'], '-d', 'openssl.cafile=' . $dqTls['caFile'], '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $dqWebLog, '-S', '127.0.0.1:' . $dqHttpPort, '-t', $dqSiteRoot . 'public_html', __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'],
        $dqWebLog . '.out',
        ['CUERCODE_IT_HC_DB' => $dqDbName, 'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY, 'CUERCODE_IT_WEBRISK_ENDPOINT' => 'https://127.0.0.1:' . $dqRiskPort . '/safe/v1/uris:search'] + getenv()
    );
    $dqUp = false;
    $dqWait = microtime(true) + 15;
    while (!$dqUp && microtime(true) < $dqWait) {
        $dqSock = @fsockopen('127.0.0.1', $dqHttpPort, $dqEn, $dqEs, 0.2);
        if ($dqSock !== false) {
            fclose($dqSock);
            $dqUp = true;
        } else {
            usleep(100000);
        }
    }
    dqCheck($dqWeb !== null && $dqUp, 'the test web server is up on 127.0.0.1:' . $dqHttpPort);

    $dqHttp = static function (string $dqMethod, string $dqPath, string $dqKey, ?array $dqBody = null) use ($dqHttpPort): array {
        $dqHeaders = "X-API-Key: " . $dqKey . "\r\nAccept: application/json\r\n";
        $dqContent = '';
        if ($dqBody !== null) {
            $dqContent = (string) json_encode($dqBody);
            $dqHeaders .= "Content-Type: application/json\r\n";
        }
        $dqContext = stream_context_create(['http' => ['method' => $dqMethod, 'header' => $dqHeaders, 'content' => $dqContent, 'ignore_errors' => true, 'timeout' => 30]]);
        $dqRaw = @file_get_contents('http://127.0.0.1:' . $dqHttpPort . $dqPath, false, $dqContext);
        $dqStatus = 0;
        $dqHead = http_get_last_response_headers();
        if (is_array($dqHead) && isset($dqHead[0]) && preg_match('/^HTTP\/\S+ (\d{3})/', $dqHead[0], $dqM) === 1) {
            $dqStatus = (int) $dqM[1];
        }
        $dqJson = json_decode((string) $dqRaw, true);
        if (!is_array($dqJson)) {
            $dqJson = [];
        }
        return ['status' => $dqStatus, 'json' => $dqJson, 'raw' => (string) $dqRaw];
    };

    // 🔗 Decision 0047: a key with every OTHER scope (as every key made before
    //    the "dynamic" scope existed) cannot make, change or switch off a
    //    dynamic code; it can still make ordinary codes.
    $dqGusOldKey = $dqMakeKey($dqGus, ['generate', 'preview', 'download', 'bulk', 'save', 'qrcodes:read', 'qrcodes:write']);
    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqGusOldKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/old-key'], 'customization' => ['format' => 'png']]);
    dqCheck($dqResp['status'] === 403 && ($dqResp['json']['error_code'] ?? '') === 'INSUFFICIENT_SCOPE' && ($dqResp['json']['required_scope'] ?? '') === 'dynamic' && dqStates($dqGus) === [], 'decision 0047: a key without "dynamic" cannot make a dynamic code (403 INSUFFICIENT_SCOPE, required_scope dynamic), nothing saved (' . $dqResp['status'] . ' ' . substr($dqResp['raw'], 0, 200) . ')');
    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqGusOldKey, ['type' => 'url', 'input' => ['url' => 'https://example.com/still'], 'customization' => ['format' => 'png']]);
    dqCheck($dqResp['status'] === 200, 'decision 0047: ...the same key still makes ordinary codes (' . $dqResp['status'] . ')');

    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqGusKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/http'], 'customization' => ['format' => 'png']]);
    $dqDyn = [];
    if (isset($dqResp['json']['data']['dynamic'])) {
        $dqDyn = $dqResp['json']['data']['dynamic'];
    }
    $dqGusRows = dqRows('SELECT `syncState`, `lastSyncError` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$dqGus]);
    dqCheck($dqResp['status'] === 200 && isset($dqDyn['state']) && $dqDyn['state'] === 'active' && str_starts_with((string) $dqResp['json']['data']['image'], 'data:image/png;base64,'), 'POST /generate dynamic_url: 200, an active code and its picture (' . $dqResp['status'] . ' ' . json_encode($dqGusRows) . ')');
    dqCheck(isset($dqDyn['short_url']) && preg_match('#^https://QRmy\.Link/[A-Za-z0-9]{7}$#', (string) $dqDyn['short_url']) === 1, '...its short address is https://QRmy.Link/<code>: ' . ($dqDyn['short_url'] ?? ''));
    $dqPicUuid = (string) ($dqResp['json']['data']['uuid'] ?? '');
    $dqCodeUuid = (string) ($dqDyn['uuid'] ?? '');

    $dqResp = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqCheck($dqResp['status'] === 200 && str_starts_with($dqResp['raw'], "\x89PNG"), 'GET /download: the owner gets the PNG');
    $dqResp = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqHalKey);
    dqCheck($dqResp['status'] === 404 && ($dqResp['json']['error_code'] ?? '') === 'NOT_FOUND', 'GET /download: someone else gets 404');
    $dqResp = $dqHttp('POST', '/api/v1/save', $dqHalKey, ['uuid' => $dqPicUuid]);
    dqCheck($dqResp['status'] === 404, 'POST /save: someone else gets 404');
    $dqResp = $dqHttp('POST', '/api/v1/save', $dqGusKey, ['uuid' => $dqPicUuid]);
    dqCheck($dqResp['status'] === 409 && ($dqResp['json']['error_code'] ?? '') === 'DYNAMIC_CODE_NOT_SAVEABLE', 'POST /save: the owner cannot add it to saved codes (409 DYNAMIC_CODE_NOT_SAVEABLE)');
    $dqResp = $dqHttp('GET', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqHalKey);
    dqCheck($dqResp['status'] === 404, 'GET destination: someone else gets 404');
    $dqResp = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqHalKey, ['active' => false]);
    dqCheck($dqResp['status'] === 404 && ($dqResp['json']['error_code'] ?? '') === 'NOT_FOUND', 'PATCH destination: someone else gets 404');
    $dqResp = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusOldKey, ['destination_url' => 'https://evil.example/']);
    $dqResp2 = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusOldKey, ['active' => false]);
    dqCheck($dqResp['status'] === 403 && ($dqResp['json']['required_scope'] ?? '') === 'dynamic' && $dqResp2['status'] === 403 && fetchRedirectRowByUuid($dqCodeUuid)['destinationURL'] === 'https://example.com/http' && (int) fetchRedirectRowByUuid($dqCodeUuid)['isActive'] === 1, 'decision 0047: the owner\'s own key with qrcodes:write but not "dynamic" cannot re-point or switch off the code (403), nothing changed');
    $dqResp = $dqHttp('GET', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusOldKey);
    dqCheck($dqResp['status'] === 200, 'decision 0047: ...reading it still only needs qrcodes:read');
    // 🖼️ Round-nine review, Info 5: nor delete or relabel the code's picture
    //    (nothing can draw it again), without "dynamic".
    $dqResp  = $dqHttp('DELETE', '/api/v1/qrcodes/' . $dqPicUuid, $dqGusOldKey);
    $dqResp2 = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqPicUuid, $dqGusOldKey, ['label' => 'Relabelled by a key']);
    $dqPicNow = dqRows('SELECT `deletedAt`, `qrLabel` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$dqPicUuid])[0];
    dqCheck(in_array($dqResp['status'], [403, 404], true) && in_array($dqResp2['status'], [403, 404], true) && $dqPicNow['deletedAt'] === null && $dqPicNow['qrLabel'] !== 'Relabelled by a key', 'round-nine Info 5: a key without "dynamic" cannot delete or relabel a dynamic code\'s picture, nothing changed (' . $dqResp['status'] . '/' . $dqResp2['status'] . ': the picture is never a saved code, so 404; a picture claimed some other way would get 403)');
    // 🧪 The scope check itself, on a picture made to look claimed by its owner.
    dqExec('UPDATE `tblQRCodes` SET `userID` = ? WHERE `qrUUID` = ?', 'is', [$dqGus, $dqPicUuid]);
    $dqResp  = $dqHttp('DELETE', '/api/v1/qrcodes/' . $dqPicUuid, $dqGusOldKey);
    $dqResp2 = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqPicUuid, $dqGusOldKey, ['label' => 'Relabelled by a key']);
    $dqPicNow = dqRows('SELECT `deletedAt`, `qrLabel` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$dqPicUuid])[0];
    dqCheck($dqResp['status'] === 403 && ($dqResp['json']['required_scope'] ?? '') === 'dynamic' && $dqResp2['status'] === 403 && $dqPicNow['deletedAt'] === null && $dqPicNow['qrLabel'] !== 'Relabelled by a key', 'round-nine Info 5: ...even when claimed, a key without "dynamic" gets 403 INSUFFICIENT_SCOPE (required_scope dynamic), nothing changed');
    dqExec('UPDATE `tblQRCodes` SET `userID` = NULL WHERE `qrUUID` = ?', 's', [$dqPicUuid]);
    $dqResp = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusKey, ['destination_url' => 'https://example.com/http-new']);
    dqCheck($dqResp['status'] === 200 && ($dqResp['json']['data']['destination_url'] ?? '') === 'https://example.com/http-new', 'PATCH destination: the owner changes it (Go2My.Link first, over HTTPS)');
    $dqResp = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusKey, ['active' => false]);
    dqCheck($dqResp['status'] === 200 && ($dqResp['json']['data']['state'] ?? '') === 'switched_off', 'PATCH active=false: switched off');
    $dqResp = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqCheck($dqResp['status'] === 409 && ($dqResp['json']['error_code'] ?? '') === 'DYNAMIC_CODE_NOT_ACTIVE', 'GET /download while switched off: 409 DYNAMIC_CODE_NOT_ACTIVE, even for the owner');
    $dqResp = $dqHttp('POST', '/api/v1/preview', $dqGusKey, ['type' => 'dynamic_url', 'input' => ['redirect_uuid' => $dqCodeUuid]]);
    dqCheck($dqResp['status'] === 422, 'POST /preview with dynamic_url and the code\'s id: refused (422)');
    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqGusKey, ['type' => 'dynamic_url', 'input' => ['redirect_uuid' => $dqCodeUuid]]);
    dqCheck($dqResp['status'] === 400 && ($dqResp['json']['error_code'] ?? '') === 'MISSING_FIELD', 'POST /generate dynamic_url with a typed-in id instead of a destination: 400, nothing drawn');
    $dqResp = $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusKey, ['active' => true]);
    $dqResp2 = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqCheck($dqResp['status'] === 200 && $dqResp2['status'] === 200, 'switched back on: the owner can download it again');
    // 🖼️ #210 (decision 0080): a row written before paths were kept relative
    //    (a full path) still downloads the same file; a stored path pointing
    //    outside the uploads folder is never opened (404), and putting the
    //    relative path back works again.
    $dqStoredPic = (string) dqRows('SELECT `qrFilePath` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$dqPicUuid])[0]['qrFilePath'];
    dqExec('UPDATE `tblQRCodes` SET `qrFilePath` = ? WHERE `qrUUID` = ?', 'ss', [dqPicturePath($dqStoredPic), $dqPicUuid]);
    $dqResp = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqExec('UPDATE `tblQRCodes` SET `qrFilePath` = ? WHERE `qrUUID` = ?', 'ss', [$dqSiteRoot . '_auth_keys' . DIRECTORY_SEPARATOR . 'auth_creds.example.php.dist', $dqPicUuid]);
    $dqResp2 = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqExec('UPDATE `tblQRCodes` SET `qrFilePath` = ? WHERE `qrUUID` = ?', 'ss', [$dqStoredPic, $dqPicUuid]);
    $dqResp3 = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqCheck(str_starts_with($dqStoredPic, 'qrcodes/') && $dqResp['status'] === 200 && str_starts_with($dqResp['raw'], "\x89PNG") && $dqResp2['status'] === 404 && !str_contains($dqResp2['raw'], 'REPLACE_ME') && $dqResp3['status'] === 200, '#210: stored relative; an older full path still downloads; a path outside the uploads folder is never opened (404)');
    // 🖼️ Round-seven review, Info 5 (#182): a picture whose stored type does
    //    not say dynamic_url (here: pointed at the plain "url" type) is still
    //    a dynamic code's picture while a code is linked to it.
    $dqPicType = dqRows('SELECT `qrTypeID` FROM `tblQRCodes` WHERE `qrUUID` = ?', 's', [$dqPicUuid])[0]['qrTypeID'];
    dqExec("UPDATE `tblQRCodes` SET `qrTypeID` = (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'url') WHERE `qrUUID` = ?", 's', [$dqPicUuid]);
    $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusKey, ['active' => false]);
    $dqResp  = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqHalKey);
    $dqResp2 = $dqHttp('GET', '/api/v1/download/' . $dqPicUuid, $dqGusKey);
    dqCheck($dqResp['status'] === 404 && $dqResp2['status'] === 409 && ($dqResp2['json']['error_code'] ?? '') === 'DYNAMIC_CODE_NOT_ACTIVE', 'Info 5: with another type stored, the linked picture still meets the gate (someone else 404, the owner 409 while switched off)');
    $dqResp = $dqHttp('POST', '/api/v1/save', $dqHalKey, ['uuid' => $dqPicUuid]);
    dqCheck($dqResp['status'] === 404, 'Info 5: ...and nobody else can claim it into saved codes');
    dqExec('UPDATE `tblQRCodes` SET `qrTypeID` = ? WHERE `qrUUID` = ?', 'is', [(int) $dqPicType, $dqPicUuid]);
    $dqHttp('PATCH', '/api/v1/qrcodes/' . $dqCodeUuid . '/destination', $dqGusKey, ['active' => true]);
    dqExec("UPDATE `tblUsers` SET `emailVerifiedAt` = NULL WHERE `userID` = ?", 'i', [$dqHal]);
    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqHalKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/hal']]);
    dqCheck($dqResp['status'] === 403 && ($dqResp['json']['error_code'] ?? '') === 'EMAIL_NOT_CONFIRMED' && dqStates($dqHal) === [], 'POST /generate by an account with no confirmed email: 403, nothing saved');
    $dqResp = $dqHttp('POST', '/api/v1/generate', '', ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/anon']]);
    dqCheck($dqResp['status'] === 401, 'POST /generate with no sign-in: 401');

    // 🎨 Decision 0054: the API keeps a dynamic code's customization as its
    //    style, checked the same way as on the generator page.
    $dqGusBefore = dynamicQrCountHeldCodes($dqGus);
    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqGusKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/styled'], 'customization' => ['format' => 'png', 'fg_color' => '#0d47a1', 'bg_color' => '#ffffff', 'logo' => 'emoji:1f600', 'frame_style' => 'banner-top', 'frame_label' => 'MENU', 'version' => 9]]);
    $dqApiStyled = 0;
    if (isset($dqResp['json']['data']['dynamic']['uuid'])) {
        $dqApiStyled = (int) fetchRedirectRowByUuid((string) $dqResp['json']['data']['dynamic']['uuid'])['redirectID'];
    }
    $dqApiStyle = null;
    if ($dqApiStyled > 0) {
        $dqApiStyle = dqStyleOf($dqApiStyled);
    }
    dqCheck($dqResp['status'] === 200 && is_array($dqApiStyle) && $dqApiStyle['fg_color'] === '#0d47a1' && $dqApiStyle['logo'] === 'emoji:1f600' && $dqApiStyle['frame_label'] === 'MENU' && !isset($dqApiStyle['version']) && dqPictureFacts($dqApiStyled)['options']['frame_style'] === 'banner-top', 'decision 0054: POST /generate dynamic_url keeps the customization as the code\'s style (not the pinned version) and draws its picture from it');
    $dqResp = $dqHttp('POST', '/api/v1/generate', $dqGusKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/bad-logo'], 'customization' => ['format' => 'png', 'logo' => '/etc/passwd']]);
    $dqResp2 = $dqHttp('POST', '/api/v1/generate', $dqGusKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/low'], 'customization' => ['fg_color' => '#dddddd', 'bg_color' => '#ffffff']]);
    dqCheck($dqResp['status'] === 422 && ($dqResp['json']['error_code'] ?? '') === 'LOGO_NOT_ALLOWED' && $dqResp2['status'] === 422 && ($dqResp2['json']['error_code'] ?? '') === 'STYLE_CONTRAST_TOO_LOW' && dynamicQrCountHeldCodes($dqGus) === $dqGusBefore + 1, 'decision 0054: a file path as the logo (422 LOGO_NOT_ALLOWED) and too little contrast (422 STYLE_CONTRAST_TOO_LOW) are refused before any place is taken');

    if ($dqWeb !== null) {
        itWebServerStop($dqWeb);
    }
    $dqRiskSaw = (string) @file_get_contents($dqRiskLog);
    dqCheck(str_contains($dqRiskSaw, '"keyHeader":"ok"'), '...the routes asked the stand-in Web Risk (with the key in its header), never Google');
    if (is_resource($dqRisk)) {
        fclose($dqRiskPipes[0]);
        fclose($dqRiskPipes[1]);
        fclose($dqRiskPipes[2]);
        proc_close($dqRisk);
    }
    @unlink($dqRiskLog);
    $dqWebLogText = (string) @file_get_contents($dqWebLog) . (string) @file_get_contents($dqWebLog . '.out');
    dqCheck(!str_contains($dqWebLogText, $dqKeyReal) && !str_contains($dqWebLogText, 'Fatal'), 'the web server log has no key and no fatal error');
    @unlink($dqWebLog);
    @unlink($dqWebLog . '.out');
}

if (is_resource($dqStand)) {
    fclose($dqStandPipes[0]);
    fclose($dqStandPipes[1]);
    fclose($dqStandPipes[2]);
    proc_close($dqStand);
}
foreach ((array) glob($dqTlsDir . DIRECTORY_SEPARATOR . '*') as $dqFile) {
    @unlink((string) $dqFile);
}
@rmdir($dqTlsDir);

// ==============================================================================
// 🔐 No secret anywhere, then clean up
// ==============================================================================
$dqLogText = (string) file_get_contents($dqErrorLog) . implode("\n", $GLOBALS['dqLogged']);
dqCheck(!str_contains($dqLogText, str_repeat('k', 43)) && !str_contains($dqLogText, str_repeat('r', 43)), 'no Go2My.Link key in any log line');
@unlink($dqErrorLog);

$dqCleanup = new \mysqli(dqEnv('HOST'), dqEnv('USER'), dqEnv('PASS'), '', (int) $dqPort);
$dqCleanup->query('DROP DATABASE IF EXISTS `' . $dqDbName . '`');
$dqCleanup->close();

echo PHP_EOL . $GLOBALS['dqChecks'] . ' checks. ';
if ($GLOBALS['dqFailures'] === 0) {
    echo 'ALL CHECKS PASSED' . PHP_EOL;
    exit(0);
}
echo $GLOBALS['dqFailures'] . ' CHECK(S) FAILED' . PHP_EOL;
exit(1);
