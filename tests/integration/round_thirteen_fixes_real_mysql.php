<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: the round-thirteen check findings, fixed (#195)
 * ==============================================================================
 *
 * Path: tests/integration/round_thirteen_fixes_real_mysql.php
 *
 * Proves, against a real MySQL or MariaDB server, the parts of the #195 fixes
 * that need one (tests/test_round13_review_fixes.php has the rest):
 *
 *   A   set-up: install.sql, seed_data.sql and every upgrade (0019 included)
 *   M1  upgrade 0019 cleans records made before (on this database engine),
 *       and changes nothing the second time; a dynamic code drawn with an
 *       uploaded logo leaves no copy of the logo's picture in the picture
 *       records, before or after the account is deleted
 *   M2  a code that was never made keeps no style (at the moment it fails,
 *       and older rows by the tidy step), and "Download my data" for a member
 *       with 30 such rows of about 2.6 MB each fits in 64 MB of memory
 *   M3  a dynamic code's PDF picture, drawn from a kept style with an
 *       uploaded logo and a frame, is a real PDF, in the answer and on disk
 *   L1  a member deletes their account ("switch off") while one of their
 *       creates is with Go2My.Link: the code is switched off as soon as the
 *       create's answer arrives (it pointed at the neutral page at once),
 *       and a "keep" choice still keeps it working
 *   L3  six requests for a new picture at the same moment (six processes)
 *       never pass the hourly picture limit; the limit is a Global Admin
 *       setting
 *   L4  a database account that may not read tblQRRedirects counts the
 *       codes as "could not tell" (never "none"), so a member with codes is
 *       not deleted as if they had none; a really missing column still
 *       reads as none
 *   L6  the tidy step, run by a database account that cannot read the
 *       accounts table, leaves a waiting code waiting (never "switched off
 *       by its owner"); with the account readable it settles it as usual
 *   #197 M2  "Download my data" for a member with the largest plan's 1,000
 *       dynamic codes, 40 of them with the largest uploaded logos (20 the
 *       same, 20 different), is written a piece at a time within 128 MB of
 *       memory, as valid JSON, each logo written once (the API answer and
 *       the /account/export/ page)
 *
 * Nothing is sent to the real Go2My.Link or anywhere else: a scripted
 * stand-in answers in-process, and the link-safety check is a stand-in too.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_". Connection details
 *    come only from CUERCODE_IT_DB_* environment variables.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_round13 CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/round_thirteen_fixes_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#195)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$r13SiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $r13Key
 * @return string
 */
function r13Env(string $r13Key): string
{
    $r13Value = getenv('CUERCODE_IT_DB_' . $r13Key);
    if ($r13Value === false) {
        return '';
    }
    return $r13Value;
}

/**
 * 🔌 Define the database constants the site's start-up reads.
 *
 * @param string $r13DbName
 * @param string $r13User   '' = the CUERCODE_IT_DB_USER account
 * @param string $r13Pass
 * @return void
 */
function r13DefineDatabase(string $r13DbName, string $r13User = '', string $r13Pass = ''): void
{
    $r13Port = r13Env('PORT');
    if ($r13Port === '') {
        $r13Port = '3306';
    }
    if ($r13User === '') {
        $r13User = r13Env('USER');
        $r13Pass = r13Env('PASS');
    }
    define('DB_HOST', r13Env('HOST'));
    define('DB_PORT', (int) $r13Port);
    define('DB_USER', $r13User);
    define('DB_PASS', $r13Pass);
    define('DB_NAME', $r13DbName);
    $r13EncryptionKey = getenv('CUERCODE_IT_ENCRYPTION_KEY');
    if ($r13EncryptionKey === false || $r13EncryptionKey === '') {
        $r13EncryptionKey = str_repeat('ab', 16);
    }
    define('ENCRYPTION_KEY', $r13EncryptionKey);
    // 📂 Pictures are written to a private folder of this run, never the site's.
    $r13Uploads = r13UploadsDir($r13DbName);
    if (!is_dir($r13Uploads . 'qrcodes')) {
        mkdir($r13Uploads . 'qrcodes', 0700, true);
    }
    define('CUERCODE_UPLOADS_DIR', $r13Uploads);
}

/**
 * 🔐 The database login this process is really using ("user@host").
 */
function r13ConnectedAs(): string
{
    $r13Stmt  = dbQuery('SELECT CURRENT_USER()');
    $r13Login = (string) $r13Stmt->get_result()->fetch_row()[0];
    $r13Stmt->close();
    return $r13Login;
}

/**
 * 📂 This run's private picture folder (the same in every child process).
 *
 * @param string $r13DbName
 * @return string With a trailing separator
 */
function r13UploadsDir(string $r13DbName): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . $r13DbName . '_uploads' . DIRECTORY_SEPARATOR;
}

// ==============================================================================
// 🎭 A scripted Go2My.Link, in-process (answers in Go2My.Link's own shapes)
// ==============================================================================
$GLOBALS['r13Fake'] = ['links' => [], 'modes' => [], 'requests' => [], 'onCreate' => null];

/**
 * 🎭 The transport fn_go2mylink.php calls instead of the network.
 *
 * @param array $r13Request From go2mylinkBuildRequest()
 * @param int   $r13Timeout
 * @return array A transport reply
 */
function r13FakeTransport(array $r13Request, int $r13Timeout): array
{
    $r13Fake   = &$GLOBALS['r13Fake'];
    $r13Route  = substr((string) $r13Request['url'], strlen('https://go2my.test/api/v1/'));
    $r13Method = (string) $r13Request['method'];
    $r13Fake['requests'][] = $r13Method . ' ' . $r13Route;

    $r13Json = static function (int $r13Status, array $r13Body): array {
        return ['ok' => true, 'status' => $r13Status, 'body' => (string) json_encode($r13Body), 'retryAfter' => 0, 'errno' => 0, 'tooLarge' => false, 'sent' => true];
    };
    $r13Err = static function (int $r13Status, string $r13Message) use ($r13Json): array {
        return $r13Json($r13Status, ['status' => 'error', 'error' => ['code' => $r13Status, 'message' => $r13Message, 'field' => null]]);
    };
    $r13Row = static function (array $r13Link): array {
        return ['short_code' => $r13Link['code'], 'destination_url' => $r13Link['destination'], 'title' => null, 'is_active' => true, 'click_count' => 0,
                'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00', 'start_date' => null, 'end_date' => null, 'qr_code_external_uuid' => $r13Link['uuid']];
    };

    $r13Body = json_decode((string) $r13Request['body'], true);
    $r13Code = '';
    if (preg_match('#^urls/([A-Za-z0-9_-]+)$#', $r13Route, $r13Match) === 1) {
        $r13Code = strtolower($r13Match[1]);
    }

    if ($r13Method === 'POST' && $r13Route === 'urls') {
        if (in_array('rejectCreate', $r13Fake['modes'], true)) {
            return $r13Err(422, 'That destination is not permitted.');
        }
        $r13New = (string) $r13Body['custom_code'];
        $r13Fake['links'][strtolower($r13New)] = ['code' => $r13New, 'destination' => (string) $r13Body['destination_url'], 'uuid' => strtolower((string) $r13Body['qr_external_uuid'])];
        // ⏱️ Something that happens while the create is with Go2My.Link (L1).
        if (is_callable($r13Fake['onCreate'])) {
            ($r13Fake['onCreate'])();
            $r13Fake['onCreate'] = null;
        }
        return $r13Json(201, ['status' => 'success', 'data' => ['short_code' => $r13New, 'short_url' => 'https://QRmy.Link/' . $r13New, 'qr_code_external_uuid' => strtolower((string) $r13Body['qr_external_uuid'])]]);
    }
    if ($r13Method === 'GET' && $r13Code !== '') {
        if (!isset($r13Fake['links'][$r13Code])) {
            return $r13Err(404, 'No such short URL in this account.');
        }
        return $r13Json(200, ['status' => 'success', 'data' => $r13Row($r13Fake['links'][$r13Code])]);
    }
    if ($r13Method === 'PUT' && $r13Code !== '') {
        if (!isset($r13Fake['links'][$r13Code])) {
            return $r13Err(404, 'No such short URL in this account.');
        }
        $r13Fake['links'][$r13Code]['destination'] = (string) $r13Body['destination_url'];
        return $r13Json(200, ['status' => 'success', 'data' => $r13Row($r13Fake['links'][$r13Code])]);
    }

    return $r13Err(404, 'The requested endpoint does not exist.');
}

/**
 * ⚙️ The options every flow is given here: the stand-ins' settings.
 *
 * @param array<string, mixed> $r13Extra
 * @return array<string, mixed>
 */
function r13Options(array $r13Extra = []): array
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
            'transport' => 'r13FakeTransport',
            'logger'    => static function (string $r13Line): void {
            },
        ],
        'linkSafety' => [
            'settings'  => ['providers' => ['webrisk' => ['key' => 'AIzaItTestKey' . str_repeat('s', 26), 'unreadable' => false]], 'timeout' => 2, 'listProblem' => ''],
            'transport' => static function (array $r13Request, int $r13Timeout): array {
                return ['ok' => true, 'status' => 200, 'body' => '{}', 'errno' => 0, 'sent' => true];
            },
            'cache'     => static function (string $r13Url): ?array {
                return null;
            },
        ],
        'commandLine' => false,
    ], $r13Extra);
}

$r13Arguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD: delete an account (the choice is "switch_off" unless given)
// php <this file> --child-erase <db> <userID> <name> [choice]
//   Go2My.Link is "not set up" in the child, so the deletion itself sends
//   nothing; the choice is "switch_off" unless given.
// ==============================================================================
if (isset($r13Arguments[0]) && $r13Arguments[0] === '--child-erase') {
    if (!isset($r13Arguments[1], $r13Arguments[2], $r13Arguments[3]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13Arguments[1]) !== 1 || preg_match('/^[a-z0-9]+$/', $r13Arguments[3]) !== 1) {
        exit(9);
    }
    $r13EraseChoice = 'switch_off';
    if (isset($r13Arguments[4]) && preg_match('/^[a-z0-9_]+$/', $r13Arguments[4]) === 1) {
        $r13EraseChoice = $r13Arguments[4];
    }
    r13DefineDatabase($r13Arguments[1]);
    require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    restore_error_handler();
    restore_exception_handler();
    $r13Child = eraseUserAccount((int) $r13Arguments[2], 'R13-pass-' . $r13Arguments[3], true, $r13EraseChoice, r13Options(['go2mylink' => ['settings' => ['problem' => 'not_configured']]]));
    echo '@@RESULT@@' . json_encode(['ok' => $r13Child['success'], 'errorCode' => $r13Child['errorCode']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD: "Download my data" for one member, in 64 MB of memory (M2)
// php <this file> --child-export <db> <userID>
// ==============================================================================
if (isset($r13Arguments[0]) && $r13Arguments[0] === '--child-export') {
    if (!isset($r13Arguments[1], $r13Arguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13Arguments[1]) !== 1) {
        exit(9);
    }
    r13DefineDatabase($r13Arguments[1]);
    require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('memory_limit', '64M');
    $r13Export = collectAccountExportData((int) $r13Arguments[2]);
    $r13Styled = 0;
    foreach ($r13Export['dynamic_qr_codes'] as $r13Code) {
        if ($r13Code['style'] !== null) {
            $r13Styled++;
        }
    }
    echo '@@RESULT@@' . json_encode(['codes' => count($r13Export['dynamic_qr_codes']), 'styled' => $r13Styled, 'bytes' => strlen((string) json_encode($r13Export)), 'peakMb' => (int) round(memory_get_peak_usage(true) / 1048576)]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD: "Download my data" written a piece at a time, in 128 MB (#197 M2)
// php <this file> --child-export-stream <db> <userID> <out file> <api|page>
// ==============================================================================
if (isset($r13Arguments[0]) && $r13Arguments[0] === '--child-export-stream') {
    if (!isset($r13Arguments[1], $r13Arguments[2], $r13Arguments[3], $r13Arguments[4]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13Arguments[1]) !== 1) {
        exit(9);
    }
    r13DefineDatabase($r13Arguments[1]);
    require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('memory_limit', '128M');
    $r13Out = fopen($r13Arguments[3], 'wb');
    $r13Message = null;
    if ($r13Arguments[4] === 'api') {
        $r13Message = 'Your account data export is ready.';
    }
    accountExportWrite((int) $r13Arguments[2], static function (string $r13Piece) use ($r13Out): void {
        fwrite($r13Out, $r13Piece);
    }, $r13Message);
    fclose($r13Out);
    echo '@@RESULT@@' . json_encode(['peakMb' => (int) round(memory_get_peak_usage(true) / 1048576)]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD: "Make a new picture" at an agreed moment (L3)
// php <this file> --child-picture <db> <userID> <code uuid> <unix start time, with fractions>
// ==============================================================================
if (isset($r13Arguments[0]) && $r13Arguments[0] === '--child-picture') {
    if (!isset($r13Arguments[1], $r13Arguments[2], $r13Arguments[3], $r13Arguments[4]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13Arguments[1]) !== 1 || preg_match('/^[0-9a-f-]{36}$/', $r13Arguments[3]) !== 1) {
        exit(9);
    }
    r13DefineDatabase($r13Arguments[1]);
    require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
    restore_error_handler();
    restore_exception_handler();
    getDB();
    // ⏱️ Every child starts its request at the same moment.
    while (microtime(true) < (float) $r13Arguments[4]) {
        usleep(2000);
    }
    $r13Child = dynamicQrDrawPictureForOwner((int) $r13Arguments[2], $r13Arguments[3], 'png');
    echo '@@RESULT@@' . json_encode(['ok' => $r13Child['ok'], 'errorCode' => $r13Child['errorCode']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD: count a member's codes and try to delete their account, as a
//    database account that may not read tblQRRedirects (L4)
// php <this file> --child-limited <db> <userID> <name>
// ==============================================================================
if (isset($r13Arguments[0]) && $r13Arguments[0] === '--child-limited') {
    if (!isset($r13Arguments[1], $r13Arguments[2], $r13Arguments[3]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13Arguments[1]) !== 1 || preg_match('/^[a-z0-9]+$/', $r13Arguments[3]) !== 1) {
        exit(9);
    }
    r13DefineDatabase($r13Arguments[1], 'r13limited', 'R13-limited-pass');
    require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
    restore_error_handler();
    restore_exception_handler();
    $r13Login = r13ConnectedAs();
    $r13Count = dynamicQrCountHeldCodes((int) $r13Arguments[2]);
    $r13Erase = eraseUserAccount((int) $r13Arguments[2], 'R13-pass-' . $r13Arguments[3], true, 'switch_off', r13Options(['go2mylink' => ['settings' => ['problem' => 'not_configured']]]));
    echo '@@RESULT@@' . json_encode(['login' => $r13Login, 'count' => $r13Count, 'ok' => $r13Erase['success'], 'errorCode' => $r13Erase['errorCode']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 👶 CHILD: the every-minute tidy step, as a database account that cannot
//    read the accounts table (L6)
// php <this file> --child-tidy <db> <short code> <code uuid> <destination>
//   The stand-in Go2My.Link holds that link (made, its answer lost).
// ==============================================================================
if (isset($r13Arguments[0]) && $r13Arguments[0] === '--child-tidy') {
    if (!isset($r13Arguments[1], $r13Arguments[2], $r13Arguments[3], $r13Arguments[4]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13Arguments[1]) !== 1 || preg_match('/^[A-Za-z0-9]{7}$/', $r13Arguments[2]) !== 1) {
        exit(9);
    }
    r13DefineDatabase($r13Arguments[1], 'r13nousers', 'R13-nousers-pass');
    require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
    restore_error_handler();
    restore_exception_handler();
    $GLOBALS['r13Fake']['links'][strtolower($r13Arguments[2])] = ['code' => $r13Arguments[2], 'destination' => $r13Arguments[4], 'uuid' => strtolower($r13Arguments[3])];
    $r13Login = r13ConnectedAs();
    $r13Tidy  = dynamicQrTidyPendingRows(r13Options(['staleMinutes' => 0]));
    echo '@@RESULT@@' . json_encode(['login' => $r13Login, 'ok' => $r13Tidy['ok'], 'waiting' => $r13Tidy['waiting'], 'active' => $r13Tidy['active'], 'sent' => $GLOBALS['r13Fake']['requests']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 🛡️ Safety, then a fresh database
// ==============================================================================
$r13DbName = r13Env('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $r13DbName) !== 1 || strlen($r13DbName) > 56) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" and be at most 56 characters (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (r13Env('HOST') === '' || r13Env('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$r13Port = r13Env('PORT');
if ($r13Port === '') {
    $r13Port = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$r13Server   = null;
$r13Deadline = microtime(true) + 120;
$r13LastErr  = '';
while ($r13Server === null && microtime(true) < $r13Deadline) {
    try {
        $r13Server = new \mysqli(r13Env('HOST'), r13Env('USER'), r13Env('PASS'), '', (int) $r13Port);
    } catch (\Throwable $r13Error) {
        $r13LastErr = $r13Error->getMessage();
        usleep(500000);
    }
}
if ($r13Server === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $r13LastErr . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $r13Server->server_info . PHP_EOL;

$r13Server->query('DROP DATABASE IF EXISTS `' . $r13DbName . '`');
$r13Server->query('CREATE DATABASE `' . $r13DbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$r13Server->select_db($r13DbName);
foreach (['install.sql', 'seed_data.sql'] as $r13SqlFile) {
    $r13Server->multi_query((string) file_get_contents($r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $r13SqlFile));
    do {
        $r13Stored = $r13Server->store_result();
        if ($r13Stored instanceof \mysqli_result) {
            $r13Stored->free();
        }
    } while ($r13Server->more_results() && $r13Server->next_result());
}

$r13ErrorLog = tempnam(sys_get_temp_dir(), 'cuercode_it_r13_');
ini_set('log_errors', '1');
ini_set('error_log', (string) $r13ErrorLog);

r13DefineDatabase($r13DbName);
require_once $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
require_once $r13SiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
restore_error_handler();
ini_set('display_errors', 'stderr');
set_exception_handler(static function (\Throwable $r13Error): void {
    fwrite(STDERR, 'Integration check crashed: ' . get_class($r13Error) . ': ' . $r13Error->getMessage() . ' at ' . $r13Error->getFile() . ':' . $r13Error->getLine() . PHP_EOL);
    exit(1);
});
$_SERVER['REMOTE_ADDR']     = '203.0.113.61';
$_SERVER['HTTP_USER_AGENT'] = 'integration-check';

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$GLOBALS['r13Failures'] = 0;
$GLOBALS['r13Checks']   = 0;

/**
 * ✅ One check.
 *
 * @param bool   $r13Passed
 * @param string $r13What
 * @return void
 */
function r13Check(bool $r13Passed, string $r13What): void
{
    $GLOBALS['r13Checks']++;
    if (!$r13Passed) {
        $GLOBALS['r13Failures']++;
        echo '    FAIL ' . $r13What . PHP_EOL;
        return;
    }
    echo '    ok   ' . $r13What . PHP_EOL;
}

/**
 * 🗄️ Rows from a query.
 *
 * @param string $r13Sql
 * @param string $r13Types
 * @param array  $r13Params
 * @return array<int, array<string, mixed>>
 */
function r13Rows(string $r13Sql, string $r13Types = '', array $r13Params = []): array
{
    $r13Stmt = dbQuery($r13Sql, $r13Types, $r13Params);
    $r13Out  = $r13Stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $r13Stmt->close();
    return $r13Out;
}

/**
 * 🗄️ Run a statement; the rows it changed.
 *
 * @param string $r13Sql
 * @param string $r13Types
 * @param array  $r13Params
 * @return int
 */
function r13Exec(string $r13Sql, string $r13Types = '', array $r13Params = []): int
{
    $r13Stmt    = dbQuery($r13Sql, $r13Types, $r13Params);
    $r13Changed = (int) $r13Stmt->affected_rows;
    $r13Stmt->close();
    return $r13Changed;
}

/**
 * 👤 A new account with a confirmed email; returns its number.
 *
 * @param string $r13Name
 * @return int
 */
function r13User(string $r13Name): int
{
    $r13Email = 'r13-' . $r13Name . '@r13.cuercode.invalid';
    r13Exec(
        "INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, 'active', '2026-11-01 09:00:00', 3, ?)",
        'sss',
        [$r13Email, password_hash('R13-pass-' . $r13Name, PASSWORD_DEFAULT), 'R13 ' . $r13Name]
    );
    return (int) r13Rows('SELECT `userID` FROM `tblUsers` WHERE `email` = ?', 's', [$r13Email])[0]['userID'];
}

/**
 * 🔢 A setting, straight into the table (made when missing), and the cache forgotten.
 *
 * @param string $r13Key
 * @param string $r13Value
 * @return void
 */
function r13Setting(string $r13Key, string $r13Value): void
{
    r13Exec(
        "INSERT INTO `tblSettings` (`settingGroup`, `settingKey`, `settingValue`, `settingType`, `isSensitive`, `isEditable`, `description`) VALUES ('general', ?, ?, 'string', 0, 1, 'integration test') "
        . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)',
        'ss',
        [$r13Key, $r13Value]
    );
    clearConfigCache();
}

/**
 * 🧾 Run a child of this script; what it answered after @@RESULT@@ (null when it crashed).
 *
 * @param array<int, string> $r13Args
 * @return array<string, mixed>|null
 */
function r13Child(array $r13Args): ?array
{
    $r13Pipes = [];
    $r13Proc  = proc_open(array_merge([PHP_BINARY, __FILE__], $r13Args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r13Pipes, null, getenv());
    fclose($r13Pipes[0]);
    $r13Out = (string) stream_get_contents($r13Pipes[1]);
    $r13Err = (string) stream_get_contents($r13Pipes[2]);
    fclose($r13Pipes[1]);
    fclose($r13Pipes[2]);
    proc_close($r13Proc);
    $r13At = strrpos($r13Out, '@@RESULT@@');
    if ($r13At === false) {
        echo '    (child output: ' . substr(trim($r13Err . ' ' . $r13Out), 0, 400) . ')' . PHP_EOL;
        return null;
    }
    $r13Answer = json_decode(trim(substr($r13Out, $r13At + 10)), true);
    if (!is_array($r13Answer)) {
        return null;
    }
    return $r13Answer;
}

/** @var string A small real PNG (16 x 16, red) as an uploaded logo's data address. */
$r13LogoImage = imagecreatetruecolor(16, 16);
imagefill($r13LogoImage, 0, 0, imagecolorallocate($r13LogoImage, 200, 20, 20));
ob_start();
imagepng($r13LogoImage);
$r13LogoUri = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());

echo 'Connected. Nothing is sent to the real Go2My.Link or to Google.' . PHP_EOL;

// ==============================================================================
// A. Set-up
// ==============================================================================
echo PHP_EOL . 'A. Set-up' . PHP_EOL;
$r13Upgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
r13Check($r13Upgrade['status'] === 'ok', 'every database upgrade applied, 0019 included (' . (string) $r13Upgrade['status'] . ')');
r13Check(dynamicQrMasterSwitchOn() === false, 'dynamic codes are switched OFF on a new install');
r13Setting('site_url', 'https://cuercode.net');
r13Setting('dynamic_redirect_base_url', 'https://QRmy.Link');
r13Setting('dynamic_qr_enabled', '1');
loadQRGenerationFunctions();

// ==============================================================================
// M1. Uploaded logos are not kept in the picture records
// ==============================================================================
echo PHP_EOL . 'M1. Uploaded logos are not kept in the picture records' . PHP_EOL;

// 🧱 Records made before the fix, then upgrade 0019's own steps on this engine.
$r13UrlType = (int) r13Rows("SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'url' LIMIT 1")[0]['typeID'];
$r13Before  = [
    'upload'      => ['logo' => $r13LogoUri, 'logo_data' => $r13LogoUri, 'logo_mime' => 'image/png', 'fg_color' => '#112233'],
    'markerCopy'  => ['logo' => 'upload', 'logo_data' => $r13LogoUri],
    'siteLogo'    => ['logo' => 5, 'fg_color' => '#000000'],
    'emoji'       => ['logo' => 'emoji:1f600'],
    'none'        => ['fg_color' => '#000000'],
];
$r13BeforeIds = [];
foreach ($r13Before as $r13Label => $r13Options) {
    r13Exec(
        "INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `qrPayload`, `qrOptions`, `qrOutputFormat`) VALUES (?, ?, 'https://example.com/old', ?, 'png')",
        'sis',
        [generateUUIDv4(), $r13UrlType, (string) json_encode($r13Options, JSON_UNESCAPED_SLASHES)]
    );
    $r13BeforeIds[$r13Label] = (int) getDB()->insert_id;
}
$r13UpgradeFile = $r13SiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0019_forget_uploaded_logo_pictures.php';
$r13Steps       = [];
if (is_file($r13UpgradeFile)) {
    $r13Steps = (require $r13UpgradeFile)['steps'];
}
$r13Changed = [];
foreach ($r13Steps as $r13Step) {
    $r13Changed[] = r13Exec((string) $r13Step['sql']);
}
r13Check($r13Changed === [1, 1], 'upgrade 0019: step 1 changed the record whose logo was a picture, step 2 the one with only a second copy (' . json_encode($r13Changed) . ')');
$r13After = [];
foreach ($r13BeforeIds as $r13Label => $r13Id) {
    // 🔤 MySQL keeps JSON keys in its own order; compare them sorted.
    $r13After[$r13Label] = json_decode((string) r13Rows('SELECT `qrOptions` FROM `tblQRCodes` WHERE `qrID` = ?', 'i', [$r13Id])[0]['qrOptions'], true);
    ksort($r13After[$r13Label]);
    ksort($r13Before[$r13Label]);
}
r13Check($r13After['upload'] === ['fg_color' => '#112233', 'logo' => 'upload', 'logo_mime' => 'image/png'], 'upgrade 0019: the picture became the word "upload", the second copy went, the rest is unchanged');
r13Check($r13After['markerCopy'] === ['logo' => 'upload'], 'upgrade 0019: a second copy beside the word "upload" went');
r13Check($r13After['siteLogo'] === $r13Before['siteLogo'] && $r13After['emoji'] === $r13Before['emoji'] && $r13After['none'] === $r13Before['none'], 'upgrade 0019: the site\'s own logo, an emoji and no logo are untouched');
$r13Again = [];
foreach ($r13Steps as $r13Step) {
    $r13Again[] = r13Exec((string) $r13Step['sql']);
}
r13Check($r13Again === [0, 0], 'upgrade 0019 run again changes nothing (' . json_encode($r13Again) . ')');

// 🔗 A dynamic code drawn with an uploaded logo, then the account deleted.
$r13Mia   = r13User('mia');
$r13Style = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => $r13LogoUri, 'logo_mime' => 'image/png', 'logo_size_pct' => 20, 'fg_color' => '#1a1a6e'], 'png');
r13Check($r13Style['ok'] === true, 'a style with an uploaded logo passes the dynamic-code checks');
$r13Made = createDynamicRedirectForOwner($r13Mia, 'https://example.com/m1', r13Options(['style' => $r13Style['style']]));
r13Check($r13Made['ok'] === true, 'the dynamic code is made (' . (string) $r13Made['errorCode'] . ')');
$r13Picture = ['success' => false];
if ($r13Made['ok'] === true) {
    $r13Picture = dynamicQrDrawPicture($r13Made['row'], $r13Style['customization']);
}
r13Check($r13Picture['success'] === true, 'its picture is drawn, with the logo');
$r13Held = r13Rows("SELECT COUNT(*) AS `c` FROM `tblQRCodes` WHERE `qrOptions` LIKE '%data:image%' AND `qrID` NOT IN (" . implode(', ', $r13BeforeIds) . ')');
r13Check((int) $r13Held[0]['c'] === 0, 'no picture record holds a copy of the uploaded logo\'s picture');
$r13PictureRow = r13Rows('SELECT `q`.`qrOptions` FROM `tblQRCodes` AS `q` INNER JOIN `tblQRRedirects` AS `r` ON `r`.`qrID` = `q`.`qrID` WHERE `r`.`ownerUserID` = ?', 'i', [$r13Mia]);
$r13PictureOptions = [];
if (count($r13PictureRow) === 1) {
    $r13PictureOptions = json_decode((string) $r13PictureRow[0]['qrOptions'], true);
}
r13Check(is_array($r13PictureOptions) && isset($r13PictureOptions['logo']) && $r13PictureOptions['logo'] === 'upload' && !isset($r13PictureOptions['logo_data']), 'the picture record says an uploaded logo was used, and holds no copy of it');
$r13Erased = r13Child(['--child-erase', $r13DbName, (string) $r13Mia, 'mia']);
r13Check(is_array($r13Erased) && $r13Erased['ok'] === true, 'Mia deletes her account');
$r13Left = r13Rows(
    "SELECT (SELECT COUNT(*) FROM `tblQRCodes` WHERE `qrOptions` LIKE '%data:image%' AND `qrID` NOT IN (" . implode(', ', $r13BeforeIds) . ")) AS `pictures`, "
    . "(SELECT COUNT(*) FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `styleJSON` IS NOT NULL) AS `styles`",
    'i',
    [$r13Mia]
);
r13Check((int) $r13Left[0]['pictures'] === 0 && (int) $r13Left[0]['styles'] === 0, 'after the deletion no copy of her logo is left anywhere (pictures ' . $r13Left[0]['pictures'] . ', styles ' . $r13Left[0]['styles'] . ')');

// ==============================================================================
// M2. A code that was never made keeps no style
// ==============================================================================
echo PHP_EOL . 'M2. A code that was never made keeps no style' . PHP_EOL;
$r13Ned = r13User('ned');
$GLOBALS['r13Fake']['modes'] = ['rejectCreate'];
$r13Failed = createDynamicRedirectForOwner($r13Ned, 'https://example.com/m2', r13Options(['style' => $r13Style['style']]));
$GLOBALS['r13Fake']['modes'] = [];
$r13FailedRow = r13Rows('SELECT `syncState`, `styleJSON` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$r13Ned]);
r13Check($r13Failed['ok'] === false && count($r13FailedRow) === 1 && $r13FailedRow[0]['syncState'] === 'failed', 'the link service refuses: the code is "failed" (never made)');
r13Check(count($r13FailedRow) === 1 && $r13FailedRow[0]['styleJSON'] === null, 'its style (with the uploaded logo) is forgotten at once');

// 🧱 Rows from before the fix: 30 never-made codes of about 2.6 MB each, and
//    one working code with the same big style (kept: it is the member's).
$r13BigStyle = (string) json_encode(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . str_repeat('A', 2600000), 'fg_color' => '#000000'], JSON_UNESCAPED_SLASHES);
for ($r13I = 0; $r13I < 30; $r13I++) {
    r13Exec(
        "INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `styleJSON`) VALUES (?, ?, 'failed', ?, 'https://example.com/old', 1, ?)",
        'ssis',
        [generateUUIDv4(), 'F' . sprintf('%06d', $r13I), $r13Ned, $r13BigStyle]
    );
}
r13Exec(
    "INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `styleJSON`) VALUES (?, 'Kept001', 'active', ?, 'https://example.com/kept', 1, ?)",
    'sis',
    [generateUUIDv4(), $r13Ned, $r13BigStyle]
);
$r13Download = r13Child(['--child-export', $r13DbName, (string) $r13Ned]);
r13Check(is_array($r13Download) && $r13Download['codes'] === 32, '"Download my data" for a member with 30 never-made codes of 2.6 MB each fits in 64 MB of memory (' . json_encode($r13Download) . ')');
r13Check(is_array($r13Download) && $r13Download['styled'] === 1 && $r13Download['bytes'] > 2600000, '...and it still holds the working code\'s style, uploaded logo included');
$r13Left = r13Rows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `ownerUserID` = ? AND `syncState` = 'failed' AND `styleJSON` IS NOT NULL", 'i', [$r13Ned]);
r13Check((int) $r13Left[0]['c'] === 0, 'the never-made codes\' styles were forgotten before the download was gathered');

// 🧹 The every-minute tidy step forgets them for everybody.
$r13Old = r13User('old');
for ($r13I = 0; $r13I < 3; $r13I++) {
    r13Exec(
        "INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `styleJSON`) VALUES (?, ?, 'failed', ?, 'https://example.com/old', 1, ?)",
        'ssis',
        [generateUUIDv4(), 'G' . sprintf('%06d', $r13I), $r13Old, (string) json_encode($r13Style['style'], JSON_UNESCAPED_SLASHES)]
    );
}
$r13Tidy = dynamicQrTidyPendingRows(r13Options());
$r13Left = r13Rows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `syncState` = 'failed' AND `styleJSON` IS NOT NULL");
r13Check($r13Tidy['ok'] === true && (int) $r13Left[0]['c'] === 0, 'the tidy step forgets the style of every never-made code (none left)');
$r13Kept = r13Rows("SELECT COUNT(*) AS `c` FROM `tblQRRedirects` WHERE `syncState` = 'active' AND `styleJSON` IS NOT NULL AND `ownerUserID` = ?", 'i', [$r13Ned]);
r13Check((int) $r13Kept[0]['c'] === 1, '...and never a working code\'s');

// ==============================================================================
// M3. A dynamic code's PDF is a real PDF
// ==============================================================================
echo PHP_EOL . 'M3. A dynamic code\'s PDF is a real PDF' . PHP_EOL;
$r13Pia      = r13User('pia');
$r13PdfStyle = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => $r13LogoUri, 'logo_mime' => 'image/png', 'logo_size_pct' => 20, 'frame_style' => 'banner-bottom', 'frame_label' => 'MENU', 'pattern' => 'round'], 'pdf');
r13Check($r13PdfStyle['ok'] === true, 'a PDF style with an uploaded logo, a frame and round modules passes the dynamic-code checks');
$r13PdfCode = createDynamicRedirectForOwner($r13Pia, 'https://example.com/m3', r13Options(['style' => $r13PdfStyle['style']]));
$r13PdfDrawn = ['success' => false, 'data' => '', 'filePath' => null];
if ($r13PdfCode['ok'] === true) {
    $r13PdfDrawn = dynamicQrDrawPicture($r13PdfCode['row'], $r13PdfStyle['customization']);
}
$r13PdfAnswer = '';
if (is_string($r13PdfDrawn['data']) && str_starts_with($r13PdfDrawn['data'], 'data:application/pdf;base64,')) {
    $r13PdfAnswer = (string) base64_decode(substr($r13PdfDrawn['data'], strlen('data:application/pdf;base64,')), true);
}
r13Check($r13PdfDrawn['success'] === true && str_starts_with($r13PdfAnswer, '%PDF-') && str_contains($r13PdfAnswer, '/Subtype /Image'), 'the answer holds a real PDF with the preview\'s picture (logo and frame) on its page');
$r13PdfFile = '';
if (is_string($r13PdfDrawn['filePath']) && is_file($r13PdfDrawn['filePath'])) {
    $r13PdfFile = (string) file_get_contents($r13PdfDrawn['filePath']);
}
r13Check(str_starts_with($r13PdfFile, '%PDF-') && $r13PdfFile === $r13PdfAnswer && str_ends_with((string) $r13PdfDrawn['filePath'], '.pdf'), 'the stored .pdf file (what "Download PDF" gives) is that same PDF');

// ==============================================================================
// L1. A create in flight when the account is deleted
// ==============================================================================
echo PHP_EOL . 'L1. A create in flight when the account is deleted' . PHP_EOL;
foreach (['switch_off' => true, 'keep_90_days' => false] as $r13Choice => $r13WantOff) {
    $r13Name = 'late' . substr(md5($r13Choice), 0, 6);
    $r13Late = r13User($r13Name);
    // ⏱️ While Go2My.Link makes the link, the member deletes their account
    //    in another process (the create's lock is not held at that moment).
    $GLOBALS['r13Fake']['onCreate'] = static function () use ($r13DbName, $r13Late, $r13Name, $r13Choice): void {
        $GLOBALS['r13LateErase'] = r13Child(['--child-erase', $r13DbName, (string) $r13Late, $r13Name, $r13Choice]);
    };
    $r13LateOut = createDynamicRedirectForOwner($r13Late, 'https://example.com/late', r13Options());
    $r13LateRow = r13Rows('SELECT `shortCode`, `isActive`, `syncState`, `erasureSwitchedOffAt`, `destinationURL` FROM `tblQRRedirects` WHERE `ownerUserID` = ?', 'i', [$r13Late]);
    r13Check(is_array($GLOBALS['r13LateErase']) && $GLOBALS['r13LateErase']['ok'] === true, $r13Choice . ': the deletion finished while the create was with Go2My.Link');
    $r13LateLink = '';
    if (count($r13LateRow) === 1 && isset($GLOBALS['r13Fake']['links'][strtolower((string) $r13LateRow[0]['shortCode'])])) {
        $r13LateLink = (string) $GLOBALS['r13Fake']['links'][strtolower((string) $r13LateRow[0]['shortCode'])]['destination'];
    }
    if ($r13WantOff) {
        r13Check($r13LateOut['ok'] === false && $r13LateOut['httpCode'] === 403, 'switch_off: the late create is answered as refused (the account is gone)');
        r13Check(count($r13LateRow) === 1 && (int) $r13LateRow[0]['isActive'] === 0 && $r13LateRow[0]['erasureSwitchedOffAt'] !== null && $r13LateRow[0]['destinationURL'] === '', 'switch_off: the code is switched off at once and its destination removed');
        r13Check(str_contains($r13LateLink, '/unavailable/') && !str_contains($r13LateLink, 'example.com/late'), 'switch_off: Go2My.Link already sends people to the neutral page, not the destination (' . $r13LateLink . ')');
    } else {
        r13Check($r13LateOut['ok'] === true && count($r13LateRow) === 1 && (int) $r13LateRow[0]['isActive'] === 1 && $r13LateLink === 'https://example.com/late', 'keep_90_days: the code keeps working, as the member chose');
    }
}

// ==============================================================================
// L3. The hourly picture limit holds for requests at the same moment
// ==============================================================================
echo PHP_EOL . 'L3. The hourly picture limit holds for requests at the same moment' . PHP_EOL;
$r13Quinn = r13User('quinn');
$r13QuinnCode = createDynamicRedirectForOwner($r13Quinn, 'https://example.com/l3', r13Options());
r13Check($r13QuinnCode['ok'] === true, 'a working code to draw pictures of');
// 📝 28 pictures already made in the last hour: 2 more are allowed (30 by default).
for ($r13I = 0; $r13I < 28; $r13I++) {
    r13Exec("INSERT INTO `tblActivityLog` (`activityType`, `entityType`, `entityID`) VALUES ('dynamic_code_picture', 'redirect', ?)", 'i', [(int) $r13QuinnCode['row']['redirectID']]);
}
$r13Start = sprintf('%.3F', microtime(true) + 2.0);
$r13Procs = [];
for ($r13I = 0; $r13I < 6; $r13I++) {
    $r13Pipes = [];
    $r13Proc  = proc_open([PHP_BINARY, __FILE__, '--child-picture', $r13DbName, (string) $r13Quinn, (string) $r13QuinnCode['row']['redirectUUID'], $r13Start], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r13Pipes, null, getenv());
    fclose($r13Pipes[0]);
    $r13Procs[] = [$r13Proc, $r13Pipes];
}
$r13Answers = [];
foreach ($r13Procs as $r13Running) {
    $r13Out = (string) stream_get_contents($r13Running[1][1]);
    fclose($r13Running[1][1]);
    fclose($r13Running[1][2]);
    proc_close($r13Running[0]);
    $r13At = strrpos($r13Out, '@@RESULT@@');
    $r13Answers[] = ($r13At === false) ? 'crashed' : (string) json_decode(trim(substr($r13Out, $r13At + 10)), true)['errorCode'];
}
sort($r13Answers);
$r13Made   = count(array_filter($r13Answers, static function (string $r13A): bool {
    return $r13A === '';
}));
$r13Logged = (int) r13Rows("SELECT COUNT(*) AS `c` FROM `tblActivityLog` WHERE `activityType` = 'dynamic_code_picture' AND `entityID` = ?", 'i', [(int) $r13QuinnCode['row']['redirectID']])[0]['c'];
r13Check($r13Made <= 2 && $r13Made >= 1 && !in_array('crashed', $r13Answers, true), 'with 2 of the 30 left, at most 2 of 6 pictures asked for at the same moment were made (' . json_encode($r13Answers) . ')');
r13Check(count(array_filter($r13Answers, static function (string $r13A): bool {
    return $r13A === 'PICTURE_LIMIT_REACHED' || $r13A === 'DYNAMIC_LOCK_BUSY';
})) === 6 - $r13Made, '...the others were refused (the limit, or the lock busy)');
r13Check($r13Logged === 28 + $r13Made, 'each picture made was recorded once (' . ($r13Logged - 28) . ')');
// 🎚️ The limit is a Global Admin setting.
$r13More = dynamicQrDrawPictureForOwner($r13Quinn, (string) $r13QuinnCode['row']['redirectUUID'], 'png');
r13Check($r13More['ok'] === false && $r13More['errorCode'] === 'PICTURE_LIMIT_REACHED', 'at 30 in the hour the next one is refused (the default)');
r13Setting('dynamic_code_pictures_per_hour', '40');
$r13More = dynamicQrDrawPictureForOwner($r13Quinn, (string) $r13QuinnCode['row']['redirectUUID'], 'png');
r13Check($r13More['ok'] === true, 'a Global Admin raises it to 40: the next one is made');
r13Setting('dynamic_code_pictures_per_hour', '5');
$r13More = dynamicQrDrawPictureForOwner($r13Quinn, (string) $r13QuinnCode['row']['redirectUUID'], 'png');
r13Check($r13More['ok'] === false && str_contains($r13More['message'], 'made 5 new pictures'), 'lowered to 5: refused, and the message gives the number set');

// ==============================================================================
// L4. A database account that may not read the codes table
// ==============================================================================
echo PHP_EOL . 'L4. A database account that may not read the codes table' . PHP_EOL;
$r13Rae = r13User('rae');
$r13RaeCode = createDynamicRedirectForOwner($r13Rae, 'https://example.com/l4', r13Options());
r13Check($r13RaeCode['ok'] === true && dynamicQrCountHeldCodes($r13Rae) === 1, 'Rae holds one working code');
// 🔐 An account with every right on every table except tblQRRedirects.
//    Made for the host the server actually sees us come from: a default
//    MariaDB has a nameless ''@'localhost' login, which is chosen before any
//    'name'@'%' login, so a '%' login would never be the one connected (#233).
$r13SeenUser  = (string) $r13Server->query('SELECT USER()')->fetch_row()[0];
$r13LoginHost = substr($r13SeenUser, (int) strrpos($r13SeenUser, '@') + 1);
$r13Host      = $r13Server->real_escape_string($r13LoginHost);
$r13Server->query("DROP USER IF EXISTS 'r13limited'@'{$r13Host}'");
$r13Server->query("CREATE USER 'r13limited'@'{$r13Host}' IDENTIFIED BY 'R13-limited-pass'");
foreach (r13Rows('SHOW TABLES') as $r13TableRow) {
    $r13Table = (string) array_values($r13TableRow)[0];
    if ($r13Table !== 'tblQRRedirects' && preg_match('/^[A-Za-z0-9_]+$/', $r13Table) === 1) {
        $r13Server->query('GRANT SELECT, INSERT, UPDATE, DELETE ON `' . $r13DbName . '`.`' . $r13Table . "` TO 'r13limited'@'" . $r13Host . "'");
    }
}
$r13Limited = r13Child(['--child-limited', $r13DbName, (string) $r13Rae, 'rae']);
r13Check(is_array($r13Limited) && $r13Limited['login'] === 'r13limited@' . $r13LoginHost, 'the child is connected as the restricted login r13limited@' . $r13LoginHost);
r13Check(is_array($r13Limited) && $r13Limited['count'] === null, 'the count is "could not tell" (null), never "no codes" (' . json_encode($r13Limited) . ')');
r13Check(is_array($r13Limited) && $r13Limited['ok'] === false && $r13Limited['errorCode'] === 'SERVICE_UNAVAILABLE', 'so the deletion is refused (503), not done as if she had no codes');
$r13RaeNow = r13Rows('SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$r13Rae]);
r13Check($r13RaeNow[0]['status'] === 'active', 'and nothing was changed: her account is still active');
$r13Server->query("DROP USER IF EXISTS 'r13limited'@'{$r13Host}'");
// 🧱 A column really missing (upgrade 0007 not applied) still reads as none.
$r13MissingError = null;
try {
    r13Rows('SELECT `noSuchColumn` FROM `tblQRRedirects` LIMIT 1');
} catch (\Throwable $r13Caught) {
    $r13MissingError = $r13Caught;
}
r13Check($r13MissingError !== null && dynamicQrErrorMeansMissing($r13MissingError), 'an unknown column (error ' . ($r13MissingError === null ? '-' : (string) $r13MissingError->getCode()) . ') means "upgrade not applied": none held');

// ==============================================================================
// L6. The tidy step after a failed read of the account
// ==============================================================================
echo PHP_EOL . 'L6. The tidy step after a failed read of the account' . PHP_EOL;
$r13Sid     = r13User('sid');
$r13SidUuid = generateUUIDv4();
r13Exec(
    "INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `updatedAt`) VALUES (?, 'Tidy6Ab', 'pending', ?, 'https://example.com/l6', 1, DATE_SUB(NOW(), INTERVAL 1 HOUR))",
    'si',
    [$r13SidUuid, $r13Sid]
);
// 🔐 An account with every right on every table except tblUsers.
$r13Server->query("DROP USER IF EXISTS 'r13nousers'@'{$r13Host}'");
$r13Server->query("CREATE USER 'r13nousers'@'{$r13Host}' IDENTIFIED BY 'R13-nousers-pass'");
foreach (r13Rows('SHOW TABLES') as $r13TableRow) {
    $r13Table = (string) array_values($r13TableRow)[0];
    if ($r13Table !== 'tblUsers' && preg_match('/^[A-Za-z0-9_]+$/', $r13Table) === 1) {
        $r13Server->query('GRANT SELECT, INSERT, UPDATE, DELETE ON `' . $r13DbName . '`.`' . $r13Table . "` TO 'r13nousers'@'" . $r13Host . "'");
    }
}
$r13TidyChild = r13Child(['--child-tidy', $r13DbName, 'Tidy6Ab', $r13SidUuid, 'https://example.com/l6']);
$r13SidRow    = r13Rows('SELECT `syncState`, `isActive`, `disabledReason`, `lastSyncError` FROM `tblQRRedirects` WHERE `redirectUUID` = ?', 's', [$r13SidUuid])[0];
r13Check(is_array($r13TidyChild) && $r13TidyChild['login'] === 'r13nousers@' . $r13LoginHost, 'the child is connected as the restricted login r13nousers@' . $r13LoginHost);
r13Check(is_array($r13TidyChild) && $r13TidyChild['ok'] === true && $r13TidyChild['waiting'] === 1, 'the tidy step ran and left the code waiting (' . json_encode($r13TidyChild) . ')');
r13Check($r13SidRow['syncState'] === 'pending' && (int) $r13SidRow['isActive'] === 1 && $r13SidRow['disabledReason'] === null && $r13SidRow['lastSyncError'] === 'account_unreadable', 'the code was NOT switched off "by its owner"; it waits, noted "account_unreadable" (' . json_encode($r13SidRow) . ')');
r13Check(is_array($r13TidyChild) && !in_array('POST urls', $r13TidyChild['sent'], true), 'and nothing was settled on Go2My.Link');
$r13Server->query("DROP USER IF EXISTS 'r13nousers'@'{$r13Host}'");
// ✅ With the account readable, the next run settles it as usual.
$GLOBALS['r13Fake']['links']['tidy6ab'] = ['code' => 'Tidy6Ab', 'destination' => 'https://example.com/l6', 'uuid' => strtolower($r13SidUuid)];
r13Exec("UPDATE `tblQRRedirects` SET `updatedAt` = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE `redirectUUID` = ?", 's', [$r13SidUuid]);
dynamicQrTidyPendingRows(r13Options(['staleMinutes' => 0]));
$r13SidRow = r13Rows('SELECT `syncState`, `isActive`, `disabledReason` FROM `tblQRRedirects` WHERE `redirectUUID` = ?', 's', [$r13SidUuid])[0];
r13Check($r13SidRow['syncState'] !== 'pending' && (int) $r13SidRow['isActive'] === 1 && $r13SidRow['disabledReason'] === null, 'with the account readable, the next run settles it, still switched on (' . json_encode($r13SidRow) . ')');

// ==============================================================================
// #197 M2. "Download my data" with the largest plan and the largest logos
// ==============================================================================
echo PHP_EOL . '#197 M2. "Download my data" with the largest plan and the largest logos' . PHP_EOL;
$r13Pat = r13User('pat');
// 📏 The largest plan's dynamic-code limit (seed data: 1,000).
$r13LargestLimit = 0;
foreach (r13Rows('SELECT `limitsJSON` FROM `tblSubscriptionPlans`') as $r13PlanRow) {
    $r13PlanLimits = json_decode((string) $r13PlanRow['limitsJSON'], true);
    if (is_array($r13PlanLimits) && isset($r13PlanLimits['dynamic_codes']) && (int) $r13PlanLimits['dynamic_codes'] > $r13LargestLimit) {
        $r13LargestLimit = (int) $r13PlanLimits['dynamic_codes'];
    }
}
r13Check($r13LargestLimit >= 1000, 'set-up: the largest plan allows ' . $r13LargestLimit . ' dynamic codes');
// 🖼️ The largest uploaded logo: 2 MB of picture is about 2.7 MB as a data address.
$r13SharedLogo = 'data:image/png;base64,' . str_repeat('S', 2796000);
for ($r13I = 0; $r13I < $r13LargestLimit; $r13I++) {
    $r13StyleText = null;
    if ($r13I < 20) {
        $r13StyleText = (string) json_encode(['logo' => 'upload', 'logo_data' => $r13SharedLogo, 'fg_color' => '#000000'], JSON_UNESCAPED_SLASHES);
    } elseif ($r13I < 40) {
        $r13StyleText = (string) json_encode(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . str_repeat(chr(97 + ($r13I - 20)), 2796000), 'fg_color' => '#000000'], JSON_UNESCAPED_SLASHES);
    }
    r13Exec(
        "INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `styleJSON`) VALUES (?, ?, 'active', ?, ?, 1, ?)",
        'ssiss',
        [generateUUIDv4(), 'P' . sprintf('%06d', $r13I), $r13Pat, 'https://example.com/pat/' . $r13I, $r13StyleText]
    );
}
ini_set('memory_limit', '-1');
foreach (['api', 'page'] as $r13Kind) {
    $r13ExportFile = tempnam(sys_get_temp_dir(), 'cuercode_r13_export_');
    $r13Stream = r13Child(['--child-export-stream', $r13DbName, (string) $r13Pat, (string) $r13ExportFile, $r13Kind]);
    $r13Bytes  = (int) @filesize((string) $r13ExportFile);
    $r13Doc    = json_decode((string) file_get_contents((string) $r13ExportFile), true);
    @unlink((string) $r13ExportFile);
    $r13Data = $r13Doc;
    if ($r13Kind === 'api' && is_array($r13Doc)) {
        $r13Data = $r13Doc['data'] ?? null;
    }
    r13Check(is_array($r13Stream) && $r13Stream['peakMb'] <= 128 && is_array($r13Data), $r13Kind . ': the download is written within 128 MB of memory and is valid JSON (' . json_encode($r13Stream) . ', ' . round($r13Bytes / 1048576, 1) . ' MB)');
    if (!is_array($r13Data)) {
        continue;
    }
    $r13Styled  = 0;
    $r13Refs    = [];
    $r13Inline  = 0;
    foreach ($r13Data['dynamic_qr_codes'] ?? [] as $r13Code) {
        if (is_array($r13Code['style'] ?? null)) {
            $r13Styled++;
            if (isset($r13Code['style']['logo_data'])) {
                $r13Inline++;
            }
            if (isset($r13Code['style']['logo_data_ref'])) {
                $r13Refs[(string) $r13Code['style']['logo_data_ref']] = true;
            }
        }
    }
    $r13Logos = $r13Data['uploaded_logos'] ?? [];
    r13Check(count($r13Data['dynamic_qr_codes'] ?? []) === $r13LargestLimit && $r13Styled === 40, $r13Kind . ': all ' . $r13LargestLimit . ' codes are in it, 40 with their style');
    r13Check($r13Inline === 0 && count($r13Refs) === 21 && count($r13Logos) === 21, $r13Kind . ': each of the 21 different logos is written once, in uploaded_logos, and the styles name them (' . count($r13Refs) . ' names, ' . count($r13Logos) . ' logos)');
    $r13AllFound = true;
    foreach (array_keys($r13Refs) as $r13Ref) {
        if (!isset($r13Logos[$r13Ref]) || 'sha256-' . hash('sha256', (string) $r13Logos[$r13Ref]) !== $r13Ref) {
            $r13AllFound = false;
        }
    }
    r13Check($r13AllFound && in_array($r13SharedLogo, $r13Logos, true), $r13Kind . ': every name leads to its logo (the name is the picture\'s own SHA-256), the shared one included');
    r13Check($r13Bytes < 21 * 2796000 + 2 * 1048576, $r13Kind . ': the file holds each logo once, not 40 times (' . round($r13Bytes / 1048576, 1) . ' MB)');
    if ($r13Kind === 'api') {
        r13Check(($r13Doc['success'] ?? null) === true && ($r13Doc['message'] ?? '') === 'Your account data export is ready.' && isset($r13Doc['timestamp']), 'api: the API\'s usual envelope (success, message, data, timestamp)');
    }
}

// ==============================================================================
// 🏁 The end
// ==============================================================================
$r13Server->query('DROP DATABASE IF EXISTS `' . $r13DbName . '`');
$r13Server->close();
// 🧹 This run's private picture folder.
foreach ((array) glob(r13UploadsDir($r13DbName) . 'qrcodes' . DIRECTORY_SEPARATOR . '*') as $r13File) {
    @unlink((string) $r13File);
}
@rmdir(r13UploadsDir($r13DbName) . 'qrcodes');
@rmdir(r13UploadsDir($r13DbName));
$r13Logged = '';
if (is_string($r13ErrorLog) && is_file($r13ErrorLog)) {
    $r13Logged = (string) file_get_contents($r13ErrorLog);
    @unlink($r13ErrorLog);
}
r13Check(!str_contains($r13Logged, 'Deprecated') && !str_contains($r13Logged, 'Fatal'), 'nothing deprecated or fatal reached the PHP error log');

echo PHP_EOL . $GLOBALS['r13Checks'] . ' checks. ';
if ($GLOBALS['r13Failures'] === 0) {
    echo 'ALL CHECKS PASSED' . PHP_EOL;
    exit(0);
}
echo $GLOBALS['r13Failures'] . ' CHECK(S) FAILED' . PHP_EOL;
exit(1);
