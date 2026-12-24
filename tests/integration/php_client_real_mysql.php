<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real check of the PHP client and its sample app
 * ==============================================================================
 *
 * Path: tests/integration/php_client_real_mysql.php
 *
 * The app integration plan, stage 3. The client that apps download talks real
 * https (tests/lib/tls_front_server.php) to the real API and a real database:
 *   - PNG, SVG and PDF come back as the right bytes, the same as a download;
 *   - finding, changing and deleting;
 *   - an answer that is lost, cut in half or late is asked for again, and
 *     there is ONE code; a make() that still gives up carries the label it
 *     tried, so a later try can use that same one (#225 review, M1);
 *   - a delete's 404 counts as "it already worked" only straight after a try
 *     that gave no clear answer (no answer at all, 502 or 504), never after
 *     one that did (503, 429) - #225 review, L5;
 *   - 429 and 503 are waited for, within the time limit; 400, 401 and 403 are
 *     not tried again;
 *   - a certificate that is not trusted, a redirect, a huge answer and a web
 *     page are refused;
 *   - no message, trace or dump holds the key;
 *   - the sample app does what its header says;
 *   - the program in the integration guide works as it stands there.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_", and keeps everything it makes
 *    in a temporary folder of its own.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_phpclient CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/php_client_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$pcSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$pcLib      = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function pcEnv(string $pcKey): string
{
    $pcValue = getenv('CUERCODE_IT_DB_' . $pcKey);
    if ($pcValue === false) {
        return '';
    }
    return $pcValue;
}

$pcBase = pcEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $pcBase) !== 1 || pcEnv('HOST') === '' || pcEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$pcDbName = $pcBase . '_pc';
$pcPort   = pcEnv('PORT');
if ($pcPort === '') {
    $pcPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

$pcDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_pc_' . bin2hex(random_bytes(6));
foreach (['', '/uploads', '/uploads/qrcodes', '/tls', '/app'] as $pcSub) {
    mkdir($pcDir . $pcSub, 0700);
}
$pcDir = (string) realpath($pcDir);

define('DB_HOST', pcEnv('HOST'));
define('DB_PORT', (int) $pcPort);
define('DB_USER', pcEnv('USER'));
define('DB_PASS', pcEnv('PASS'));
define('DB_NAME', $pcDbName);
define('ENCRYPTION_KEY', bin2hex(random_bytes(32)));
define('CUERCODE_UPLOADS_DIR', $pcDir . '/uploads/');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$pcDb = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
$pcDb->query('DROP DATABASE IF EXISTS `' . $pcDbName . '`');
$pcDb->query('CREATE DATABASE `' . $pcDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pcDb->select_db($pcDbName);
foreach (['install.sql', 'seed_data.sql'] as $pcSqlFile) {
    $pcDb->multi_query((string) file_get_contents($pcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $pcSqlFile));
    do {
        $pcStored = $pcDb->store_result();
        if ($pcStored instanceof mysqli_result) {
            $pcStored->free();
        }
    } while ($pcDb->more_results() && $pcDb->next_result());
}

require_once $pcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once $pcLib . 'web_server.php';
require_once $pcLib . 'test_tls.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
$pcClientDir = CUERCODE_INCLUDES_DIR . 'downloads' . DIRECTORY_SEPARATOR . 'php-client' . DIRECTORY_SEPARATOR;
require_once $pcClientDir . 'CueRCodeClient.php';

$pcFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function pcCheck(bool $pcPassed, string $pcWhat): void
{
    if ($pcPassed) {
        echo '    ok   ' . $pcWhat . PHP_EOL;
    } else {
        $GLOBALS['pcFailed']++;
        echo '    FAIL ' . $pcWhat . PHP_EOL;
    }
}

/**
 * 🔢 One number from the database.
 */
function pcNumber(string $pcSql): int
{
    return (int) $GLOBALS['pcDb']->query($pcSql)->fetch_row()[0];
}

/**
 * 💥 Spoil the coming answers in this order; the record of requests starts anew.
 */
function pcFaults(string ...$pcFaults): void
{
    file_put_contents($GLOBALS['pcFaultFile'], implode(PHP_EOL, $pcFaults));
    file_put_contents($GLOBALS['pcLog'], '');
    $GLOBALS['pcDb']->query('DELETE FROM `tblAPIRateLog`');
}

/**
 * 🧾 The requests since the last pcFaults().
 *
 * @return array<int, string>
 */
function pcSeen(): array
{
    return (array) file($GLOBALS['pcLog'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
}

/**
 * 🚨 The error of a call, or null when there was none. Also checks that
 *    neither the message nor the trace holds the key, whichever key it was.
 */
function pcError(callable $pcCall): ?CueRCodeClientError
{
    try {
        $pcCall();
    } catch (CueRCodeClientError $pcError) {
        $pcText = $pcError->getMessage() . $pcError->errorCode . $pcError . print_r($pcError->getTrace(), true);
        if (preg_match('/[0-9a-f]{20}/', str_replace(str_repeat('0', 8) . '-', '', $pcText)) === 1) {
            pcCheck(false, 'this error holds (part of) a key: ' . $pcError->getMessage());
        }
        return $pcError;
    }
    return null;
}

// ------------------------------------------------------------------------
echo 'A. Set-up' . PHP_EOL;
migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
$pcDb->query("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('app@example.test', 'x', 'active', NOW())");
$pcUser = (int) $pcDb->insert_id;
$pcMakeKey = static function (string $pcScopes) use ($pcDb, $pcUser): string {
    $pcKey    = 'cuercode_' . bin2hex(random_bytes(20));
    $pcHashed = hashAPIKey($pcKey);
    $pcPrefix = substr($pcKey, 0, 12);
    $pcStmt   = $pcDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 5000, 50000)');
    $pcStmt->bind_param('ssis', $pcHashed, $pcPrefix, $pcUser, $pcScopes);
    $pcStmt->execute();
    return $pcKey;
};
$pcKey  = $pcMakeKey('["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write"]');
$pcWeak = $pcMakeKey('["preview"]');

$pcSocket  = stream_socket_server('tcp://127.0.0.1:0');
$pcAddress = (string) stream_socket_get_name($pcSocket, false);
fclose($pcSocket);
$pcServer = itWebServerStart(['-S', $pcAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $pcDir . '/server.log', array_merge(getenv(), [
    'CUERCODE_IT_HC_DB'          => $pcDbName,
    'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY,
    'CUERCODE_IT_UPLOADS_DIR'    => $pcDir . '/uploads',
    'CUERCODE_IT_HTTPS'          => '1',
    'CUERCODE_DEV_SITE_COPY'     => 'live',
    'PHP_CLI_SERVER_WORKERS'     => '8',
]));
$pcDeadline = microtime(true) + 20;
while (!itWebServerAnswers($pcAddress) && microtime(true) < $pcDeadline) {
    usleep(50000);
}

$pcTls       = testTlsMakeCertificates($pcDir . '/tls');
$pcLog       = $pcDir . '/front.log';
$pcFaultFile = $pcDir . '/faults';
touch($pcLog);
touch($pcFaultFile);
$pcPipes = [];
$pcFront = proc_open([PHP_BINARY, $pcLib . 'tls_front_server.php', $pcTls['certFile'], $pcTls['keyFile'], $pcLog, $pcFaultFile, $pcAddress], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $pcDir . '/front.err', 'a']], $pcPipes);
preg_match('/^PORT (\d+)/', (string) fgets($pcPipes[1]), $pcMatch);
$pcHttps = 'https://127.0.0.1:' . ($pcMatch[1] ?? '0');
// 🌐 Straight to this machine, whatever proxy the machine is set up with.
putenv('NO_PROXY=127.0.0.1');
putenv('no_proxy=127.0.0.1');
pcCheck($pcServer !== null && ($pcMatch[1] ?? '0') !== '0', 'the API answers over https on ' . $pcHttps);

$pcClient = new CueRCodeClient($pcKey, $pcHttps, 20, $pcTls['caFile']);

// ------------------------------------------------------------------------
echo 'B. Pictures' . PHP_EOL;
$pcStarts = ['png' => "\x89PNG\r\n\x1A\n", 'svg' => '<', 'pdf' => '%PDF-'];
$pcTypes  = ['png' => 'image/png', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf'];
$pcMade   = [];
foreach ($pcStarts as $pcFormat => $pcStart) {
    $pcPicture = $pcClient->make('url', ['url' => 'https://example.com/' . $pcFormat], ['format' => $pcFormat], ['external_ref' => 'page:' . $pcFormat]);
    $pcAgain   = $pcClient->download((string) $pcPicture['uuid']);
    $pcFile    = (string) file_get_contents((string) current((array) glob($pcDir . '/uploads/qrcodes/' . $pcPicture['uuid'] . '*')));
    pcCheck(str_starts_with($pcPicture['bytes'], $pcStart) && $pcPicture['type'] === $pcTypes[$pcFormat] && $pcPicture['format'] === $pcFormat && $pcPicture['bytes'] === $pcFile && $pcPicture['external_ref'] === 'page:' . $pcFormat && $pcPicture['repeated'] === false,
        $pcFormat . ': the bytes of the stored picture (' . strlen($pcPicture['bytes']) . ', ' . json_encode(substr($pcPicture['bytes'], 0, 5), JSON_INVALID_UTF8_SUBSTITUTE) . ') and ' . $pcPicture['type']);
    pcCheck($pcAgain === ['bytes' => $pcFile, 'type' => $pcTypes[$pcFormat]], '...and the same from a download');
    $pcMade[$pcFormat] = (string) $pcPicture['uuid'];
}
$pcImage = getimagesizefromstring($pcClient->download($pcMade['png'])['bytes']);
pcCheck(is_array($pcImage) && $pcImage[0] > 50 && simplexml_load_string($pcClient->download($pcMade['svg'])['bytes']) !== false, 'the PNG and the SVG can be opened');
$pcBefore  = pcNumber('SELECT COUNT(*) FROM `tblQRCodes`');
$pcPicture = $pcClient->makeWithoutKeeping('text', ['text' => 'Nothing kept: ä'], ['format' => 'svg']);
pcCheck($pcPicture['uuid'] === null && str_contains($pcPicture['bytes'], '<svg') && pcNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $pcBefore, 'without keeping: a picture, and nothing is kept');
$pcPicture = $pcClient->makeBarcode('code128', 'SHELF-7', ['format' => 'png'], ['external_ref' => 'shelf:7', 'keep_days' => 3]);
pcCheck(str_starts_with($pcPicture['bytes'], $pcStarts['png']) && $pcPicture['external_ref'] === 'shelf:7' && abs(strtotime((string) $pcPicture['keep_until']) - time() - 3 * 86400) < 100000, 'a barcode, kept 3 days');

// ------------------------------------------------------------------------
echo 'C. Finding, changing, deleting, who am I' . PHP_EOL;
$pcFound = $pcClient->findByReference('page:svg');
pcCheck(count($pcFound) === 1 && $pcFound[0]['uuid'] === $pcMade['svg'] && $pcFound[0]['external_ref'] === 'page:svg' && $pcClient->findByReference('page:none') === [], 'found by its reference');
pcCheck($pcClient->change($pcMade['svg'], ['external_ref' => 'page/new'])['external_ref'] === 'page/new' && $pcClient->findByReference('page:svg') === [] && count($pcClient->findByReference('page/new')) === 1, 'the reference is changed');
$pcClient->delete($pcMade['svg']);
pcCheck($pcClient->findByReference('page/new') === [] && pcError(static function () use ($pcClient, $pcMade): void {
    $pcClient->download($pcMade['svg']);
})?->httpStatus === 404, 'deleted: not found any more, by reference or to download');
$pcMe = $pcClient->whoAmI();
pcCheck(str_starts_with($pcKey, $pcMe['key']['prefix']) && $pcMe['site_copy'] === 'live' && $pcMe['calls']['per_minute']['left'] > 0, 'who am I');

// ------------------------------------------------------------------------
echo 'D. Answers that get lost' . PHP_EOL;
$pcMakeOne = static function (string $pcReference, array $pcMore = []) use ($pcClient): array {
    return $pcClient->make('url', ['url' => 'https://example.com/lost'], ['format' => 'png'], ['external_ref' => $pcReference] + $pcMore);
};
foreach ([['drop'], ['half'], ['refuse'], ['drop', 'half', 'status 503 1'], ['status 502 -']] as $pcIndex => $pcList) {
    pcFaults(...$pcList);
    $pcPicture = $pcMakeOne('lost:' . $pcIndex);
    $pcLines   = pcSeen();
    $pcLabels  = array_unique(array_map(static function (string $pcLine): string {
        return explode(' ', $pcLine)[2];
    }, $pcLines));
    pcCheck(str_starts_with($pcPicture['bytes'], $pcStarts['png']) && count($pcLines) === count($pcList) + 1 && count($pcLabels) === 1 && strlen($pcLabels[0]) === 32
        && pcNumber("SELECT COUNT(*) FROM `tblQRCodes` WHERE `externalRef` = 'lost:" . $pcIndex . "'") === 1, implode(', then ', $pcList) . ': asked ' . count($pcLines) . ' times with one label; ONE code');
}
pcFaults('drop');
$pcClient->delete($pcMade['pdf']);
pcCheck(count(pcSeen()) === 2 && $pcClient->findByReference('page:pdf') === [], 'a delete whose answer is lost still ends well');
pcCheck(pcError(static function () use ($pcClient, $pcMade): void {
    $pcClient->delete($pcMade['pdf']);
})?->httpStatus === 404, '...while deleting what is not there is an error');

// 🔎 L5 (#225 review): a real 404 straight after a try that gave no clear
//    answer (a gateway fault, 502 or 504 - 'drop', just above, already proved
//    it for NO_ANSWER) is still read as "it already worked"; one straight
//    after a try that gave a CLEAR answer (503 busy, 429 too many calls) is
//    a genuine refusal, never masked, because the server already told us
//    plainly that nothing had been deleted yet.
foreach (['status 502 -', 'status 504 -'] as $pcAmbiguous) {
    pcFaults($pcAmbiguous);
    pcCheck(pcError(static function () use ($pcClient, $pcMade): void {
        $pcClient->delete($pcMade['pdf']);
    }) === null, 'L5: ' . $pcAmbiguous . ' then a real 404 (already deleted): read as "it already worked"');
}
foreach (['status 503 1', 'status 429 1'] as $pcClear) {
    pcFaults($pcClear);
    pcCheck(pcError(static function () use ($pcClient, $pcMade): void {
        $pcClient->delete($pcMade['pdf']);
    })?->httpStatus === 404, 'L5: ' . $pcClear . ' then a real 404 (already deleted): a genuine refusal, not masked');
}

// 🏷️ M1 (#225 review): a make() that gives up still says what label it tried,
//    so a caller can try again later with that SAME label and still never
//    get a second code, even though this call itself did not succeed.
$pcQuick = new CueRCodeClient($pcKey, $pcHttps, 4, $pcTls['caFile']);
pcFaults('status 503 -', 'status 503 -', 'status 503 -', 'status 503 -', 'status 503 -');
$pcError = pcError(static function () use ($pcQuick): void {
    $pcQuick->make('url', ['url' => 'https://example.com/giveup'], [], ['external_ref' => 'giveup:1']);
});
pcCheck($pcError?->errorCode === 'TEST_ANSWER' && $pcError->idempotencyKey !== null && preg_match('/^[0-9a-f]{32}$/D', $pcError->idempotencyKey) === 1,
    'M1: a failed make() carries the label it tried, even one made up for it (' . $pcError?->idempotencyKey . ')');
pcFaults('status 503 -', 'status 503 -', 'status 503 -', 'status 503 -', 'status 503 -');
$pcError = pcError(static function () use ($pcQuick): void {
    $pcQuick->make('url', ['url' => 'https://example.com/giveup'], [], ['external_ref' => 'giveup:2', 'idempotency_key' => 'giveup-own-label']);
});
pcCheck($pcError?->idempotencyKey === 'giveup-own-label', 'M1: ...or the caller\'s own label, unchanged');
pcFaults('status 503 -', 'status 503 -', 'status 503 -', 'status 503 -', 'status 503 -');
$pcError = pcError(static function () use ($pcQuick): void {
    $pcQuick->makeWithoutKeeping('url', ['url' => 'https://example.com/giveup']);
});
pcCheck($pcError?->idempotencyKey === null, 'M1: ...and never one for makeWithoutKeeping(), which keeps no code to find again');

pcFaults('drop');
$pcPicture = $pcClient->makeWithoutKeeping('text', ['text' => 'x']);
pcCheck(count(pcSeen()) === 2 && explode(' ', pcSeen()[0])[2] === '-', 'without keeping there is no label, and it is asked for again too');

// ✂️ A program that was cut off: a new object, the same label of the app's own.
$pcOne = $pcMakeOne('job:1', ['idempotency_key' => 'job 1']);
$pcTwo = (new CueRCodeClient($pcKey, $pcHttps . '/', 20, $pcTls['caFile']))->make('url', ['url' => 'https://example.com/lost'], ['format' => 'png'], ['external_ref' => 'job:1', 'idempotency_key' => 'job 1']);
pcCheck($pcTwo['uuid'] === $pcOne['uuid'] && $pcTwo['repeated'] === true && $pcTwo['bytes'] === $pcOne['bytes'], 'the app\'s own label gives the same code back later');

// ------------------------------------------------------------------------
echo 'E. Waiting, and not waiting' . PHP_EOL;
foreach (['429', '503'] as $pcStatus) {
    pcFaults('status ' . $pcStatus . ' 2');
    $pcStart = hrtime(true);
    $pcClient->whoAmI();
    $pcTook = (hrtime(true) - $pcStart) / 1e9;
    pcCheck(count(pcSeen()) === 2 && $pcTook >= 2 && $pcTook < 5, $pcStatus . ' with Retry-After 2: waited ' . round($pcTook, 1) . ' seconds, then answered');
}
$pcShort = new CueRCodeClient($pcKey, $pcHttps, 4, $pcTls['caFile']);
pcFaults('status 429 3600');
$pcStart = hrtime(true);
$pcError = pcError(static function () use ($pcShort): void {
    $pcShort->whoAmI();
});
pcCheck($pcError?->httpStatus === 429 && $pcError->retryAfter === 3600 && $pcError->mayWorkLater() && hrtime(true) - $pcStart < 1e9 && count(pcSeen()) === 1, 'told to wait an hour: it says so at once');
pcFaults('status 503 ' . gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT');
$pcError = pcError(static function () use ($pcShort): void {
    $pcShort->whoAmI();
});
pcCheck($pcError?->retryAfter > 3500 && $pcError->retryAfter <= 3600, 'a Retry-After that is a date is understood');
pcFaults('hang', 'hang', 'hang');
$pcStart = hrtime(true);
$pcError = pcError(static function () use ($pcShort): void {
    $pcShort->whoAmI();
});
$pcTook  = (hrtime(true) - $pcStart) / 1e9;
pcCheck($pcError?->errorCode === 'NO_ANSWER' && $pcTook < 4.6, 'a server that hangs: given up within the 4 seconds allowed (' . round($pcTook, 1) . ')');
sleep(4);
pcFaults('status 503 -', 'status 503 -', 'status 503 -', 'status 503 -', 'status 503 -');
$pcStart = hrtime(true);
$pcError = pcError(static function () use ($pcShort): void {
    $pcShort->whoAmI();
});
pcCheck($pcError?->errorCode === 'TEST_ANSWER' && count(pcSeen()) === 3 && (hrtime(true) - $pcStart) / 1e9 < 4, 'a 503 without a time: 3 tries, 1 and 2 seconds apart, then the reason');

$pcBad  = new CueRCodeClient('cuercode_' . str_repeat('0', 40), $pcHttps, 20, $pcTls['caFile']);
$pcPoor = new CueRCodeClient($pcWeak, $pcHttps, 20, $pcTls['caFile']);
foreach ([[400, 'EXTERNAL_REF_NOT_POSSIBLE|INVALID_EXTERNAL_REF', $pcClient, 'not allowed'], [401, 'INVALID_API_KEY', $pcBad, 'a'], [403, 'INSUFFICIENT_SCOPE', $pcPoor, 'a']] as [$pcStatus, $pcCode, $pcWho, $pcReference]) {
    pcFaults();
    $pcError = pcError(static function () use ($pcWho, $pcReference): void {
        $pcWho->make('url', ['url' => 'https://example.com/'], [], ['external_ref' => $pcReference]);
    });
    pcCheck($pcError?->httpStatus === $pcStatus && preg_match('/^(' . $pcCode . ')$/D', $pcError->errorCode) === 1 && !$pcError->mayWorkLater() && count(pcSeen()) === 1, $pcStatus . ' ' . $pcError?->errorCode . ': not tried again');
}
pcFaults();
$pcError = pcError(static function () use ($pcMakeOne): void {
    $pcMakeOne('job:2', ['idempotency_key' => 'job 1']);
});
pcCheck($pcError?->errorCode === 'IDEMPOTENCY_KEY_REUSED' && count(pcSeen()) === 1, 'nor is a label used for something else');

// ------------------------------------------------------------------------
echo 'F. What is not safe' . PHP_EOL;
pcFaults();
$pcStart = hrtime(true);
$pcError = pcError(static function () use ($pcKey, $pcHttps): void {
    (new CueRCodeClient($pcKey, $pcHttps))->whoAmI();
});
pcCheck($pcError?->errorCode === 'NOT_SECURE' && $pcError->httpStatus === 0 && pcSeen() === ['no secure connection'] && hrtime(true) - $pcStart < 3e9, 'a certificate that is not trusted: refused, and the key was never sent');
// 🏷️ The same trusted certificate on an address it is not for.
$pcOther = proc_open([PHP_BINARY, $pcLib . 'tls_front_server.php', $pcTls['certFile'], $pcTls['keyFile'], $pcLog, $pcFaultFile, $pcAddress, '127.0.0.2'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $pcDir . '/front.err', 'a']], $pcOtherPipes);
if (preg_match('/^PORT (\d+)/', (string) fgets($pcOtherPipes[1]), $pcMatch) === 1) {
    putenv('NO_PROXY=127.0.0.1,127.0.0.2');
    putenv('no_proxy=127.0.0.1,127.0.0.2');
    $pcFar   = new CueRCodeClient($pcKey, 'https://127.0.0.2:' . $pcMatch[1], 5, $pcTls['caFile']);
    $pcError = pcError(static function () use ($pcFar): void {
        $pcFar->whoAmI();
    });
    pcCheck($pcError?->errorCode === 'NOT_SECURE', 'a certificate for another name: refused (' . $pcError?->errorCode . ')');
} else {
    echo '    skip a certificate for another name: this machine has no 127.0.0.2' . PHP_EOL;
}
fclose($pcOtherPipes[0]);
fclose($pcOtherPipes[1]);
proc_close($pcOther);
foreach (['http://cuercode.net', 'https://cuercode.net/api', 'https://a:b@cuercode.net', "https://cuercode.net\n", 'cuercode.net', '', 'https://cuercode.net?x', 'ftp://cuercode.net'] as $pcWrong) {
    $pcError = pcError(static function () use ($pcKey, $pcWrong): void {
        new CueRCodeClient($pcKey, $pcWrong);
    });
    if ($pcError?->errorCode !== 'NOT_SENT') {
        pcCheck(false, 'the address ' . json_encode($pcWrong) . ' is refused');
    }
}
pcCheck(true, 'an http address, or one with more in it than a host, is refused');
pcFaults('redirect');
$pcError = pcError(static function () use ($pcClient): void {
    $pcClient->whoAmI();
});
pcCheck($pcError?->httpStatus === 302 && count(pcSeen()) === 1, 'a redirect is not followed');
pcFaults('big');
$pcSmall = new CueRCodeClient($pcKey, $pcHttps, 20, $pcTls['caFile'], 1000000);
$pcError = pcError(static function () use ($pcSmall): void {
    $pcSmall->whoAmI();
});
pcCheck($pcError?->errorCode === 'TOO_LARGE' && count(pcSeen()) === 1, 'an answer that is too large is not read');
foreach (['whoAmI' => [], 'findByReference' => ['a'], 'make' => ['url', ['url' => 'https://example.com/']], 'change' => [$pcMade['png'], ['external_ref' => 'a']]] as $pcMethod => $pcArguments) {
    pcFaults('html');
    $pcError = pcError(static function () use ($pcClient, $pcMethod, $pcArguments): void {
        $pcClient->$pcMethod(...$pcArguments);
    });
    if ($pcError?->errorCode !== 'NOT_UNDERSTOOD') {
        pcCheck(false, $pcMethod . '(): a web page instead of an answer is refused');
    }
}
pcCheck(true, 'a web page instead of an answer is refused');
pcFaults('echo');
$pcError = pcError(static function () use ($pcClient): void {
    $pcClient->whoAmI();
});
pcCheck($pcError?->httpStatus === 400 && str_contains($pcError->errorCode, '(key)'), 'an answer that repeats the key: the error does not');
pcCheck(pcError(static function () use ($pcClient): void {
    serialize($pcClient);
})?->errorCode === 'NOT_SENT' && !str_contains(print_r($pcClient, true), substr($pcKey, 12)), 'the object cannot be stored, and a dump hides the key');
ob_start();
var_dump($pcClient);
pcCheck(!str_contains((string) ob_get_clean(), substr($pcKey, 12)), '...var_dump() too');
// 🔒 L4 (#225 review): var_export() and (array) read an object's properties
//    straight, without __debugInfo()'s say in it - so the key itself must be
//    wrapped (\SensitiveParameterValue), not just hidden by that method.
pcCheck(!str_contains(var_export($pcClient, true), substr($pcKey, 12)), '...var_export() too');
pcCheck(!str_contains(print_r((array) $pcClient, true), substr($pcKey, 12)), '...and (array) casting it');
pcCheck(!str_contains((string) file_get_contents($pcLog) . file_get_contents($pcDir . '/server.log'), substr($pcKey, 12)), 'the servers\' own records hold no key');

// ------------------------------------------------------------------------
echo 'G. The sample app' . PHP_EOL;
copy($pcClientDir . 'CueRCodeClient.php', $pcDir . '/app/CueRCodeClient.php');
copy($pcClientDir . 'sample-app.php', $pcDir . '/app/sample-app.php');
/**
 * ▶️ Run the sample app the way its header says.
 *
 * @return array{exit: int, out: string, err: string}
 */
$pcSample = static function (string ...$pcArguments) use ($pcDir, $pcKey, $pcHttps, $pcTls): array {
    $pcRun  = proc_open(array_merge([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', $pcDir . '/app/sample-app.php'], $pcArguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pcRunPipes, null, array_merge(getenv(), ['CUERCODE_API_KEY' => $pcKey, 'CUERCODE_ADDRESS' => $pcHttps, 'CUERCODE_CA_FILE' => $pcTls['caFile']]));
    $pcOut  = (string) stream_get_contents($pcRunPipes[1]);
    $pcErr  = (string) stream_get_contents($pcRunPipes[2]);
    return ['exit' => proc_close($pcRun), 'out' => $pcOut, 'err' => $pcErr];
};
pcFaults();
$pcRan = $pcSample('test');
pcCheck($pcRan['exit'] === 0 && str_contains($pcRan['out'], 'works on the "live" site') && preg_match('/Calls left today: (\d+) of (\d+)\./', $pcRan['out'], $pcMatch) === 1 && (int) $pcMatch[1] === (int) $pcMatch[2] - 1, 'test: ' . trim(str_replace(PHP_EOL, ' ', $pcRan['out'] . $pcRan['err'])));
$pcRan  = $pcSample('picture', 'page:7', 'https://example.com/page-7');
$pcFile = trim($pcRan['out']);
pcCheck($pcRan['exit'] === 0 && $pcRan['err'] === '' && is_file($pcFile) && str_contains((string) file_get_contents($pcFile), '<svg'), 'picture: a file with the drawing');
pcFaults('refuse', 'refuse', 'refuse', 'refuse', 'refuse', 'refuse');
$pcRan = $pcSample('picture', 'page:7', 'https://example.com/page-7');
pcCheck($pcRan['exit'] === 0 && trim($pcRan['out']) === $pcFile && pcSeen() === [], 'the second time it asks nobody: it works while CueRCode is down');
pcFaults();
unlink($pcFile);
$pcRan = $pcSample('picture', 'page:7', 'https://example.com/page-7');
pcCheck($pcRan['exit'] === 0 && is_file($pcFile) && pcNumber("SELECT COUNT(*) FROM `tblQRCodes` WHERE `externalRef` = 'page:7'") === 1, 'its own file lost: the same code again, not a second one');
$pcRan = $pcSample('find', 'page:7');
pcCheck($pcRan['exit'] === 0 && preg_match('/^[0-9a-f-]{36}  svg  \S+$/D', trim($pcRan['out'])) === 1, 'find: ' . trim($pcRan['out']));
$pcRan = $pcSample('delete', 'page:7');
pcCheck($pcRan['exit'] === 0 && trim($pcRan['out']) === 'Codes deleted: 1' && $pcSample('find', 'page:7')['out'] === '', 'delete: ' . trim($pcRan['out']));
unlink($pcFile);
$pcRan = $pcSample('picture', 'page:7', 'https://example.com/page-7');
pcCheck($pcRan['exit'] === 0 && is_file($pcFile) && $pcRan['err'] === '', 'made again after it was deleted');
$pcRan = $pcSample('picture', 'not allowed', 'https://example.com/');
pcCheck($pcRan['exit'] === 1 && str_contains($pcRan['err'], 'INVALID_EXTERNAL_REF') && !str_contains($pcRan['err'] . $pcRan['out'], substr($pcKey, 12)), 'a refusal is told: ' . trim($pcRan['err']));
pcCheck($pcSample('nothing')['exit'] === 2 && $pcSample()['exit'] === 2, 'a command it does not know');

// ------------------------------------------------------------------------
echo 'H. The download page' . PHP_EOL;
$pcFetch = static function (string $pcPath) use ($pcAddress): array {
    $pcText = (string) file_get_contents('http://' . $pcAddress . $pcPath);
    return ['body' => $pcText, 'head' => implode("\n", $http_response_header)];
};
$pcPage = $pcFetch('/developers/php-client/');
$pcFile = $pcFetch('/developers/php-client/?file=client');
$pcDemo = $pcFetch('/developers/php-client/?file=sample');
pcCheck($pcFile['body'] === file_get_contents($pcClientDir . 'CueRCodeClient.php') && $pcDemo['body'] === file_get_contents($pcClientDir . 'sample-app.php') && str_contains($pcFile['head'], 'attachment; filename="CueRCodeClient.php"'), 'both files come as downloads, byte for byte');
pcCheck(str_contains($pcPage['body'], '>' . CueRCodeClient::VERSION . '</dd>') && str_contains($pcPage['body'], '>' . hash('sha256', $pcFile['body']) . '</code>') && str_contains($pcPage['body'], '>' . hash('sha256', $pcDemo['body']) . '</code>'), 'the page shows the version and both fingerprints');
pcCheck(str_contains($pcFetch('/developers/php-client/?file=' . rawurlencode('../../bootstrap'))['body'], '<h1'), 'any other name gives the page, not a file');

// ------------------------------------------------------------------------
echo 'I. The integration guide, followed to the letter' . PHP_EOL;
$pcGuide  = $pcFetch('/developers/integration/')['body'];
$pcBlocks = [];
foreach (['guide-first-code', 'guide-first-run'] as $pcBlock) {
    preg_match('#<code id="' . $pcBlock . '">(.*?)</code>#s', $pcGuide, $pcMatch);
    $pcBlocks[$pcBlock] = html_entity_decode($pcMatch[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
mkdir($pcDir . '/guide', 0700);
file_put_contents($pcDir . '/guide/CueRCodeClient.php', $pcFile['body']);
// 🔁 Only what a test must change: the address (with the test's own certificate
//    authority) and the key.
$pcCode = preg_replace("/getenv\('CUERCODE_API_KEY'\), 'https:[^']*'/", "getenv('CUERCODE_API_KEY'), '" . $pcHttps . "', 20, '" . $pcTls['caFile'] . "'", $pcBlocks['guide-first-code'], -1, $pcChanged);
file_put_contents($pcDir . '/guide/first-code.php', (string) $pcCode);
$pcRun  = str_replace(['cuercode_your_api_key_here', 'php first-code.php'], [$pcKey, escapeshellarg(PHP_BINARY) . ' first-code.php 2>&1'], $pcBlocks['guide-first-run'], $pcReplaced);
$pcSaid = (string) shell_exec('cd ' . escapeshellarg($pcDir . '/guide') . ' && ' . $pcRun);
pcCheck($pcChanged === 1 && $pcReplaced === 2 && str_contains($pcSaid, 'Connected to the live site.') && str_contains($pcSaid, 'Stored event-42.svg, image/svg+xml.'), 'its program makes, finds and downloads a code: ' . trim(str_replace(PHP_EOL, ' ', $pcSaid)));
pcCheck(str_contains((string) @file_get_contents($pcDir . '/guide/event-42.svg'), '<svg') && count($pcClient->findByReference('event:42')) === 1, '...and the picture is there');

// 🧹 Put everything back.
fclose($pcPipes[0]);
fclose($pcPipes[1]);
proc_close($pcFront);
if ($pcServer !== null) {
    itWebServerStop($pcServer);
}
$pcAll = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pcDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($pcAll as $pcItem) {
    if ($pcItem->isDir()) {
        rmdir((string) $pcItem);
    } else {
        unlink((string) $pcItem);
    }
}
rmdir($pcDir);
$pcDb->query('DROP DATABASE `' . $pcDbName . '`');

if ($pcFailed > 0) {
    echo PHP_EOL . $pcFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
