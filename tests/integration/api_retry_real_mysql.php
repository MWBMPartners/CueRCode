<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: sending an API request again (#236)
 * ==============================================================================
 *
 * Path: tests/integration/api_retry_real_mysql.php
 *
 * The app accounts plan, stage 5. Against a real MySQL or MariaDB server and
 * over real HTTP:
 *   - before upgrade 0061 the Idempotency-Key header changes nothing;
 *   - the same label and request give back the same code, on generate and
 *     barcode, in every form (picture, SVG, encrypted);
 *   - 20 calls at the same moment with one label make one code, with contents
 *     stored plainly and encrypted;
 *   - a different request, a deleted code, a failed first try, a try that
 *     stopped half-way, a label whose time is up;
 *   - another account's same label, and a key that was replaced;
 *   - what is kept, the daily clean-up and erasing the account.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_", and keeps its pictures in a
 *    temporary folder of its own, never in this checkout's _uploads.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_retry CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/api_retry_real_mysql.php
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

$arSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function arEnv(string $arKey): string
{
    $arValue = getenv('CUERCODE_IT_DB_' . $arKey);
    if ($arValue === false) {
        return '';
    }
    return $arValue;
}

$arBase = arEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $arBase) !== 1 || arEnv('HOST') === '' || arEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$arDbName = $arBase . '_retry';
$arPort   = arEnv('PORT');
if ($arPort === '') {
    $arPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

// 📁 A picture folder of our own.
$arUploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_ar_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($arUploads, 0700);
mkdir($arUploads . 'qrcodes', 0700);
$arUploads = realpath($arUploads) . DIRECTORY_SEPARATOR;

define('DB_HOST', arEnv('HOST'));
define('DB_PORT', (int) $arPort);
define('DB_USER', arEnv('USER'));
define('DB_PASS', arEnv('PASS'));
define('DB_NAME', $arDbName);
define('ENCRYPTION_KEY', bin2hex(random_bytes(32)));
define('CUERCODE_UPLOADS_DIR', $arUploads);
$arContentKeys = ['main' => bin2hex(random_bytes(32))];
define('CUERCODE_CONTENT_KEYS', $arContentKeys);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$arDb = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
$arDb->query("SET time_zone = '+00:00'");
$arDb->query('DROP DATABASE IF EXISTS `' . $arDbName . '`');
$arDb->query('CREATE DATABASE `' . $arDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$arDb->select_db($arDbName);
foreach (['install.sql', 'seed_data.sql'] as $arSqlFile) {
    $arDb->multi_query((string) file_get_contents($arSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $arSqlFile));
    do {
        $arStored = $arDb->store_result();
        if ($arStored instanceof mysqli_result) {
            $arStored->free();
        }
    } while ($arDb->more_results() && $arDb->next_result());
}

require_once $arSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';

$arFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function arCheck(bool $arPassed, string $arWhat): void
{
    if ($arPassed) {
        echo '    ok   ' . $arWhat . PHP_EOL;
    } else {
        $GLOBALS['arFailed']++;
        echo '    FAIL ' . $arWhat . PHP_EOL;
    }
}

/**
 * 🌐 One request; cookies are kept in the given jar.
 *
 * @param array<int, string>    $arHeaders
 * @param array<string, string> $arJar
 * @return array{status: int, body: string, json: array<string, mixed>, data: array<string, mixed>, code: string}
 */
function arRequest(string $arMethod, string $arPath, array $arHeaders, ?string $arBody, array &$arJar): array
{
    if ($arJar !== []) {
        $arPairs = [];
        foreach ($arJar as $arName => $arValue) {
            $arPairs[] = $arName . '=' . $arValue;
        }
        $arHeaders[] = 'Cookie: ' . implode('; ', $arPairs);
    }
    $arHttp = ['method' => $arMethod, 'header' => implode("\r\n", $arHeaders), 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($arBody !== null) {
        $arHttp['content'] = $arBody;
    }
    $arAnswer = (string) file_get_contents('http://' . $GLOBALS['arAddress'] . $arPath, false, stream_context_create(['http' => $arHttp]));
    $arStatus = 0;
    foreach ($http_response_header as $arLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $arLine, $arMatch) === 1) {
            $arStatus = (int) $arMatch[1];
        }
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $arLine, $arMatch) === 1) {
            $arJar[$arMatch[1]] = $arMatch[2];
        }
    }
    $GLOBALS['arHeadersSeen'] = $http_response_header;
    $arJson = json_decode($arAnswer, true);
    if (!is_array($arJson)) {
        $arJson = [];
    }
    $arData = [];
    if (isset($arJson['data']) && is_array($arJson['data'])) {
        $arData = $arJson['data'];
    }
    return ['status' => $arStatus, 'body' => $arAnswer, 'json' => $arJson, 'data' => $arData, 'code' => (string) ($arJson['error_code'] ?? '')];
}

/**
 * 🔑 One API request with an account's key, and a label unless it is null.
 *
 * @param array<string, mixed>|null $arBody
 * @return array{status: int, body: string, json: array<string, mixed>, data: array<string, mixed>, code: string}
 */
function arApi(string $arWho, string $arMethod, string $arRoute, ?array $arBody = null, ?string $arLabel = null): array
{
    $arHeaders = ['Content-Type: application/json', 'X-API-Key: ' . $GLOBALS['arKeys'][$arWho]];
    if ($arLabel !== null) {
        $arHeaders[] = 'Idempotency-Key: ' . $arLabel;
    }
    $arText = null;
    if ($arBody !== null) {
        $arText = (string) json_encode($arBody);
    }
    $arJar = [];
    return arRequest($arMethod, '/api/v1/' . $arRoute, $arHeaders, $arText, $arJar);
}

/**
 * 🔢 One number from the database.
 */
function arNumber(string $arSql): int
{
    return (int) $GLOBALS['arDb']->query($arSql)->fetch_row()[0];
}

/**
 * 🏷️ The newest label's row.
 *
 * @return array<string, mixed>
 */
function arLabelRow(): array
{
    return (array) $GLOBALS['arDb']->query('SELECT * FROM `tblAPIRetryLabels` ORDER BY `retryLabelID` DESC LIMIT 1')->fetch_assoc();
}

/**
 * 🚀 The same request many times at the same moment.
 *
 * @param array<string, mixed> $arBody
 * @return array{codes: array<int, string>, statuses: array<int, int>, fresh: int}
 */
function arTogether(int $arTimes, string $arRoute, array $arBody, string $arLabel): array
{
    $arMulti   = curl_multi_init();
    $arHandles = [];
    for ($arAt = 0; $arAt < $arTimes; $arAt++) {
        $arHandle = curl_init('http://' . $GLOBALS['arAddress'] . '/api/v1/' . $arRoute);
        curl_setopt_array($arHandle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS     => (string) json_encode($arBody),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-API-Key: ' . $GLOBALS['arKeys']['ada'], 'Idempotency-Key: ' . $arLabel],
            CURLOPT_PROXY          => '',
            CURLOPT_TIMEOUT        => 60,
        ]);
        curl_multi_add_handle($arMulti, $arHandle);
        $arHandles[] = $arHandle;
    }
    do {
        curl_multi_exec($arMulti, $arRunning);
        curl_multi_select($arMulti, 0.2);
    } while ($arRunning > 0);

    $arSeen = ['codes' => [], 'statuses' => [], 'fresh' => 0];
    foreach ($arHandles as $arHandle) {
        $arJson               = (array) json_decode((string) curl_multi_getcontent($arHandle), true);
        $arSeen['statuses'][] = (int) curl_getinfo($arHandle, CURLINFO_RESPONSE_CODE);
        $arSeen['codes'][]    = (string) ($arJson['data']['uuid'] ?? '');
        if (isset($arJson['data']['uuid']) && !isset($arJson['data']['repeated'])) {
            $arSeen['fresh']++;
        }
        curl_multi_remove_handle($arMulti, $arHandle);
    }
    curl_multi_close($arMulti);
    $arSeen['codes']    = array_values(array_unique($arSeen['codes']));
    $arSeen['statuses'] = array_values(array_unique($arSeen['statuses']));
    return $arSeen;
}

// ------------------------------------------------------------------------
echo 'A. Set-up, without upgrade 0061' . PHP_EOL;
$arFolder = $arUploads . 'upgrades' . DIRECTORY_SEPARATOR;
mkdir($arFolder, 0700);
foreach ((array) glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $arFile) {
    // 🔗 0065 adds a column to that same table, so it cannot go first either,
    //    and 0066 an index on a column 0065 adds. 0067 to 0072 come after them.
    if (!in_array(basename((string) $arFile), ['0061_api_retry_labels.php', '0065_web_links.php', '0066_web_link_visitors.php', '0067_suspended_address_hash.php', '0068_reported_address_and_refused_ends.php', '0069_kept_record_indexes.php', '0070_removed_records.php', '0071_blocked_addresses.php', '0072_second_sign_in_step.php'], true)) {
        copy((string) $arFile, $arFolder . basename((string) $arFile));
    }
}
$arUpgrade = migrationRun(getDB(), 'apply', 'test', $arFolder, migrationDefaultInstallSqlPath());
arCheck(($arUpgrade['status'] ?? '') === 'ok' && arNumber("SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRetryLabels'") === 0, 'the other upgrades apply without it');
$arDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 5000, '$.api_rate_limit_per_day', 50000) WHERE `planKey` = 'free'");

// 👥 Two accounts with a key each, and a key that belongs to nobody.
$arPassword = 'Correct-Horse-' . bin2hex(random_bytes(6));
$arHash     = password_hash($arPassword, PASSWORD_ARGON2ID);
$arUsers    = [];
$arKeys     = [];
$arKeyIds   = [];
foreach (['ada', 'bob', 'nobody'] as $arWho) {
    $arUserId = null;
    if ($arWho !== 'nobody') {
        $arEmail = $arWho . '@example.test';
        $arStmt  = $arDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES (?, ?, 'active', NOW())");
        $arStmt->bind_param('ss', $arEmail, $arHash);
        $arStmt->execute();
        $arUserId = (int) $arStmt->insert_id;
        $arUsers[$arWho] = $arUserId;
    }
    $arKeys[$arWho] = 'cuercode_' . bin2hex(random_bytes(20));
    $arHashed = hashAPIKey($arKeys[$arWho]);
    $arPrefix = substr($arKeys[$arWho], 0, 12);
    $arScopes = '["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write","dynamic"]';
    $arStmt   = $arDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 5000, 50000)');
    $arStmt->bind_param('ssis', $arHashed, $arPrefix, $arUserId, $arScopes);
    $arStmt->execute();
    $arKeyIds[$arWho] = (int) $arStmt->insert_id;
}

$arSocket  = stream_socket_server('tcp://127.0.0.1:0');
$arAddress = (string) stream_socket_get_name($arSocket, false);
fclose($arSocket);
$arLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-retry-');
$arServer = itWebServerStart(['-S', $arAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $arLog, array_merge(getenv(), [
    'CUERCODE_IT_HC_DB'          => $arDbName,
    'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY,
    'CUERCODE_IT_CONTENT_KEYS'   => (string) json_encode($arContentKeys),
    'CUERCODE_IT_UPLOADS_DIR'    => $arUploads,
    'CUERCODE_DEV_SITE_COPY'     => 'live',
    'PHP_CLI_SERVER_WORKERS'     => '24',
]));
if ($arServer === null) {
    fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
    exit(1);
}
$arDeadline = microtime(true) + 20;
while (!itWebServerAnswers($arAddress) && microtime(true) < $arDeadline) {
    usleep(50000);
}

$arBody  = ['type' => 'url', 'input' => ['url' => 'https://example.com/secret-menu'], 'customization' => ['format' => 'png', 'size' => 300]];
$arOne   = arApi('ada', 'POST', 'generate', $arBody, 'before');
$arTwo   = arApi('ada', 'POST', 'generate', $arBody, 'before');
arCheck($arOne['status'] === 200 && $arTwo['status'] === 200 && $arOne['data']['uuid'] !== $arTwo['data']['uuid'] && !isset($arTwo['data']['repeated']), 'before the upgrade the header changes nothing: two codes');
$arUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
arCheck(($arUpgrade['status'] ?? '') === 'ok' && arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels`') === 0, 'upgrade 0061 applies, after later ones');

// ------------------------------------------------------------------------
foreach (['plain', 'encrypted'] as $arRound) {
    echo 'B. The same request again, contents stored ' . $arRound . PHP_EOL;
    if ($arRound === 'encrypted') {
        $arDb->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'content_encryption_every_copy_ready'");
        $arDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('content_encryption_every_copy_ready', '1', 'boolean')");
    }
    foreach ([
        ['generate', $arBody],
        ['generate', ['type' => 'text', 'input' => ['text' => 'Zoë'], 'customization' => ['format' => 'svg', 'preset' => 'accessible']]],
        ['generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'customization' => ['format' => 'jpg', 'size' => 300]]],
        ['generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'customization' => ['format' => 'pdf']]],
        ['barcode', ['symbology' => 'Code128', 'data' => 'REPEAT-1']],
        ['barcode', ['symbology' => 'ean13', 'data' => '400638133393', 'options' => ['format' => 'png'], 'keep_days' => 3]],
    ] as $arAt => [$arRoute, $arSent]) {
        $arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
        $arOne    = arApi('ada', 'POST', $arRoute, $arSent, $arRound . '-' . $arAt);
        $arTwo    = arApi('ada', 'POST', $arRoute, $arSent, $arRound . '-' . $arAt);
        $arSame   = $arTwo['data'];
        unset($arSame['repeated']);
        arCheck($arOne['status'] === 200 && $arTwo['status'] === 200 && ($arTwo['data']['repeated'] ?? null) === true && !isset($arOne['data']['repeated']), $arRoute . ' ' . $arAt . ': the second answer says it is a repeat');
        ksort($arSame);
        ksort($arOne['data']);
        arCheck($arSame === $arOne['data'] && arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore + 1, '...every other field is the same, picture included, and there is one code');
    }
    arCheck(arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `contentSealed` IS NOT NULL') === ['plain' => 0, 'encrypted' => 6][$arRound], '...stored as this round says');

    $arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
    $arSeen   = arTogether(20, 'generate', $arBody, 'together-' . $arRound);
    arCheck($arSeen['statuses'] === [200] && count($arSeen['codes']) === 1 && $arSeen['fresh'] === 1 && arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore + 1, '20 calls at the same moment make 1 code: ' . json_encode([$arSeen['statuses'], count($arSeen['codes']), $arSeen['fresh']]));
    $arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
    $arSeen   = arTogether(20, 'barcode', ['symbology' => 'code128', 'data' => 'TOGETHER'], 'together-barcode-' . $arRound);
    arCheck($arSeen['statuses'] === [200] && count($arSeen['codes']) === 1 && arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore + 1, '...and 1 barcode');
}
arCheck(arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `completedAt` IS NULL OR `endedAt` IS NOT NULL OR `qrID` IS NULL') === 0, 'every label is finished and names its code');

// ------------------------------------------------------------------------
echo 'C. What a label may not do' . PHP_EOL;
$arFirst  = arApi('ada', 'POST', 'generate', $arBody, 'mine');
$arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
$arOther  = $arBody;
$arOther['input']['url'] = 'https://example.com/other';
$arAnswer = arApi('ada', 'POST', 'generate', $arOther, 'mine');
arCheck($arAnswer['status'] === 409 && $arAnswer['code'] === 'IDEMPOTENCY_KEY_REUSED', 'a different request: ' . $arAnswer['status'] . ' ' . $arAnswer['code']);
$arAnswer = arApi('ada', 'POST', 'barcode', ['symbology' => 'code128', 'data' => 'X'], 'mine');
arCheck($arAnswer['status'] === 409 && $arAnswer['code'] === 'IDEMPOTENCY_KEY_REUSED', 'the other endpoint: ' . $arAnswer['code']);
$arAnswer = arApi('ada', 'POST', 'generate', array_reverse($arBody, true), 'mine');
arCheck(($arAnswer['data']['uuid'] ?? '') === $arFirst['data']['uuid'], 'the same fields in another order: the same request');
foreach ([str_repeat('a', 256), 'smörgås'] as $arBad) {
    $arAnswer = arApi('ada', 'POST', 'generate', $arBody, $arBad);
    arCheck($arAnswer['status'] === 400 && $arAnswer['code'] === 'IDEMPOTENCY_KEY_INVALID', 'a label that cannot be used (' . strlen($arBad) . ' bytes): ' . $arAnswer['code']);
}
$arAnswer = arApi('ada', 'POST', 'generate', ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/']], 'dyn');
arCheck($arAnswer['status'] === 400 && $arAnswer['code'] === 'IDEMPOTENCY_NOT_POSSIBLE', 'a dynamic code: ' . $arAnswer['code']);
$arVisitor = [];
$arHome    = arRequest('GET', '/', [], null, $arVisitor);
preg_match('/name="csrf-token"\s+content="([^"]+)"/', $arHome['body'], $arMatch);
$arAnswer  = arRequest('POST', '/api/v1/generate', ['Content-Type: application/json', 'X-CSRF-Token: ' . ($arMatch[1] ?? ''), 'Idempotency-Key: v'], (string) json_encode($arBody), $arVisitor);
arCheck($arAnswer['status'] === 401 && $arAnswer['code'] === 'AUTH_REQUIRED', 'a visitor with no account: ' . $arAnswer['status'] . ' ' . $arAnswer['code']);
arCheck(arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore, 'none of these made a code');
$arOne = arApi('ada', 'POST', 'generate', $arBody + ['store' => false], 'mine');
arCheck($arOne['status'] === 200 && ($arOne['data']['stored'] ?? null) === false && !isset($arOne['data']['repeated']), 'store false: the label has no effect');
$arOne = arApi('ada', 'POST', 'generate', $arBody);
$arTwo = arApi('ada', 'POST', 'generate', $arBody);
arCheck($arOne['data']['uuid'] !== $arTwo['data']['uuid'], 'no header: as before, two codes');
$arAnswer = arApi('bob', 'POST', 'generate', $arBody, 'mine');
arCheck($arAnswer['status'] === 200 && !isset($arAnswer['data']['repeated']) && $arAnswer['data']['uuid'] !== $arFirst['data']['uuid'], 'another account\'s same label is separate');
$arAnswer = arApi('bob', 'POST', 'generate', $arOther, 'mine');
arCheck($arAnswer['code'] === 'IDEMPOTENCY_KEY_REUSED', '...and is that account\'s own');
$arOne = arApi('nobody', 'POST', 'generate', $arBody, 'mine');
$arTwo = arApi('nobody', 'POST', 'generate', $arBody, 'mine');
arCheck($arOne['status'] === 200 && $arOne['data']['uuid'] === ($arTwo['data']['uuid'] ?? '') && $arOne['data']['uuid'] !== $arFirst['data']['uuid'], 'a key with no account has its own labels');

// ------------------------------------------------------------------------
echo 'D. When the first try failed or stopped' . PHP_EOL;
$arWrong = $arBody;
$arWrong['customization']['fg_color'] = 'not-a-colour';
$arAnswer = arApi('ada', 'POST', 'generate', $arWrong, 'failed');
$arRow    = arLabelRow();
arCheck($arAnswer['status'] >= 400 && $arRow['activeLabel'] === null && $arRow['endedReason'] === 'failed' && $arRow['endedAt'] !== null && $arRow['requestHash'] === null && $arRow['qrID'] === null, 'a refused request (' . $arAnswer['status'] . ') frees its label; the row stays, flagged');
$arAnswer = arApi('ada', 'POST', 'generate', $arBody, 'failed');
arCheck($arAnswer['status'] === 200 && !isset($arAnswer['data']['repeated']), '...and the corrected request may use the same label');
$arAnswer = arApi('ada', 'POST', 'barcode', ['symbology' => 'ean13', 'data' => 'letters'], 'failed-barcode');
arCheck($arAnswer['status'] === 422 && arLabelRow()['endedReason'] === 'failed', 'a barcode that could not be made frees it too');

// ⚡ Stopped before the last step: the code is complete, so it is given back.
$arOne = arApi('ada', 'POST', 'generate', $arBody, 'stopped-late');
$arDb->query('UPDATE `tblAPIRetryLabels` SET `completedAt` = NULL WHERE `retryLabelID` = ' . (int) arLabelRow()['retryLabelID']);
$arTwo = arApi('ada', 'POST', 'generate', $arBody, 'stopped-late');
arCheck(($arTwo['data']['uuid'] ?? '') === $arOne['data']['uuid'] && arLabelRow()['completedAt'] !== null, 'stopped after the picture was kept: the same code');

// ⚡ Stopped before the picture was recorded: that code is set aside.
$arOne = arApi('ada', 'POST', 'generate', $arBody, 'stopped-early');
$arOld = (int) arLabelRow()['qrID'];
$arDb->query('UPDATE `tblAPIRetryLabels` SET `completedAt` = NULL WHERE `qrID` = ' . $arOld);
$arDb->query('UPDATE `tblQRCodes` SET `qrFilePath` = NULL WHERE `qrID` = ' . $arOld);
$arTwo = arApi('ada', 'POST', 'generate', $arBody, 'stopped-early');
arCheck($arTwo['status'] === 200 && !isset($arTwo['data']['repeated']) && $arTwo['data']['uuid'] !== $arOne['data']['uuid']
    && arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `deletedAt` IS NOT NULL AND `qrID` = ' . $arOld) === 1
    && arNumber("SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `endedReason` = 'interrupted' AND `qrID` = " . $arOld) === 1, 'stopped before that: the half-made code is set aside and one good code is made');

// 🔒 The first request is still working: a second one waits, then is told.
$arApiRow = arApi('ada', 'POST', 'generate', $arBody, 'busy');
$arLock   = 'cuercode_retry_' . substr(hash('sha256', DB_NAME . '|' . (string) arLabelRow()['labelHash']), 0, 40);
$arDb->query("SELECT GET_LOCK('" . $arLock . "', 0)")->free();
$arStart  = microtime(true);
$arAnswer = arApi('ada', 'POST', 'generate', $arBody, 'busy');
$arWaited = microtime(true) - $arStart;
$arRetry  = count(preg_grep('/^Retry-After: 5$/i', $GLOBALS['arHeadersSeen']));
$arDb->query("SELECT RELEASE_LOCK('" . $arLock . "')")->free();
arCheck($arAnswer['status'] === 409 && $arAnswer['code'] === 'IDEMPOTENCY_IN_PROGRESS' && $arRetry === 1 && $arWaited >= 9, 'still being dealt with: told to try again after ' . round($arWaited) . ' seconds');
arCheck((arApi('ada', 'POST', 'generate', $arBody, 'busy')['data']['uuid'] ?? '') === $arApiRow['data']['uuid'], '...and the next try gets the code');

// ------------------------------------------------------------------------
echo 'E. When the code or the time has gone' . PHP_EOL;
$arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
arApi('ada', 'DELETE', 'qrcodes/' . $arFirst['data']['uuid']);
$arAnswer = arApi('ada', 'POST', 'generate', $arBody, 'mine');
arCheck($arAnswer['status'] === 410 && $arAnswer['code'] === 'IDEMPOTENCY_CODE_DELETED' && arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore, 'a deleted code: ' . $arAnswer['status'] . ' ' . $arAnswer['code'] . ', and none is made');
// 🔁 #236 review: a missing picture FILE is not the same thing as a deleted
//    RECORD - the record here is untouched, so this must be "try again"
//    (503), never "gone" (410, which would tell the app to stop retrying
//    for good).
$arNoFileBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
$arOne          = arApi('ada', 'POST', 'generate', $arBody, 'no-file');
$arFile         = (string) $arDb->query("SELECT `qrFilePath` FROM `tblQRCodes` WHERE `qrUUID` = '" . $arOne['data']['uuid'] . "'")->fetch_row()[0];
unlink($arUploads . $arFile);
$arAnswer = arApi('ada', 'POST', 'generate', $arBody, 'no-file');
arCheck(
    $arAnswer['status'] === 503 && $arAnswer['code'] === 'CONTENT_UNREADABLE' && arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arNoFileBefore + 1,
    'a code whose picture is merely missing (the record says nothing is deleted): 503 try again, not 410 gone, and no new code is made'
);

$arOne = arApi('ada', 'POST', 'generate', $arBody, 'old');
$arRow = arLabelRow();
arCheck(arNumber('SELECT TIMESTAMPDIFF(HOUR, `createdAt`, `expiresAt`) FROM `tblAPIRetryLabels` WHERE `retryLabelID` = ' . (int) $arRow['retryLabelID']) === 24, 'a label counts for 24 hours');
$arDb->query('UPDATE `tblAPIRetryLabels` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `retryLabelID` = ' . (int) $arRow['retryLabelID']);
$arTwo = arApi('ada', 'POST', 'generate', $arOther, 'old');
arCheck($arTwo['status'] === 200 && !isset($arTwo['data']['repeated']) && arNumber("SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `endedReason` = 'expired' AND `requestHash` IS NULL AND `qrID` IS NOT NULL AND `retryLabelID` = " . (int) $arRow['retryLabelID']) === 1, 'after that it may be used again; the earlier row stays, flagged');
$arDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('api_retry_label_hours', '2', 'integer')");
arApi('ada', 'POST', 'generate', $arBody, 'two-hours');
arCheck(arNumber('SELECT TIMESTAMPDIFF(HOUR, `createdAt`, `expiresAt`) FROM `tblAPIRetryLabels` ORDER BY `retryLabelID` DESC LIMIT 1') === 2, 'the Global Admin\'s number is used');

// 🔑 A replaced key: the label is the account's.
$arOne = arApi('ada', 'POST', 'generate', $arBody, 'replaced-key');
$arNew = 'cuercode_' . bin2hex(random_bytes(20));
$arDb->query("UPDATE `tblAPIKeys` SET `apiKeyHash` = '" . hashAPIKey($arNew) . "' WHERE `apiKeyID` = " . $arKeyIds['ada']);
$arKeys['ada'] = $arNew;
arCheck((arApi('ada', 'POST', 'generate', $arBody, 'replaced-key')['data']['uuid'] ?? '') === $arOne['data']['uuid'], 'after the key got a new secret, the same label still gives the code');
$arKeys['ada2'] = 'cuercode_' . bin2hex(random_bytes(20));
$arDb->query("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES ('" . hashAPIKey($arKeys['ada2']) . "', 'cuercode_ada', " . $arUsers['ada'] . ", '[\"generate\"]', 5000, 50000)");
arCheck((arApi('ada2', 'POST', 'generate', $arBody, 'replaced-key')['data']['uuid'] ?? '') === $arOne['data']['uuid'], '...and so does another key of the same account');

// ------------------------------------------------------------------------
echo 'F. What is kept, the clean-up and erasing' . PHP_EOL;
$arDump = '';
foreach (['tblAPIRetryLabels', 'tblActivityLog', 'tblErrorLog'] as $arTable) {
    $arDump .= (string) json_encode($arDb->query('SELECT * FROM `' . $arTable . '`')->fetch_all(MYSQLI_ASSOC), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}
arCheck(!str_contains($arDump, 'replaced-key') && !str_contains($arDump, 'secret-menu') && !str_contains($arDump, 'stopped-late'), 'neither the label nor the contents is kept or logged');
arCheck(arNumber("SELECT COUNT(*) FROM `tblErrorLog` WHERE CONCAT_WS(' ', `errorTitle`, `errorDetail`) LIKE '%still being dealt with%' OR CONCAT_WS(' ', `errorTitle`, `errorDetail`) LIKE '%has been deleted%'") === 0, 'asking again does not fill the error log');

// 🔒 #236 review: the Idempotency-Key header must never reach the error log
//    in clear, even when a call carrying one is genuinely refused (409
//    IDEMPOTENCY_KEY_REUSED is not a routine refusal, so it IS logged).
$arLeakLabel  = 'leak-check-' . bin2hex(random_bytes(6));
$arLeakFirst  = $arBody;
$arLeakSecond = $arBody;
$arLeakFirst['input']['url']  = 'https://example.com/leak-check-first';
$arLeakSecond['input']['url'] = 'https://example.com/leak-check-second';
arApi('ada', 'POST', 'generate', $arLeakFirst, $arLeakLabel);
$arLeakAnswer = arApi('ada', 'POST', 'generate', $arLeakSecond, $arLeakLabel);
arCheck($arLeakAnswer['status'] === 409 && $arLeakAnswer['code'] === 'IDEMPOTENCY_KEY_REUSED', 'set-up: the second call with this label is refused, and (unlike "still being dealt with") this refusal IS logged');
$arLeakRows = (string) json_encode($arDb->query("SELECT `requestHeaders` FROM `tblErrorLog` WHERE `requestHeaders` LIKE '%dempotency%'")->fetch_all(MYSQLI_ASSOC));
arCheck(str_contains($arLeakRows, '[REDACTED]') && !str_contains($arLeakRows, $arLeakLabel), 'a refused call\'s Idempotency-Key header is redacted in the error log, never the raw label itself');

require_once CUERCODE_FUNCTIONS_DIR . 'fn_record_keeping.php';
$arRows = arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels`');
$arDb->query("UPDATE `tblAPIRetryLabels` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `activeLabel` IS NOT NULL ORDER BY `retryLabelID` LIMIT 5");
$arRun = recordKeepingRun('live', 2);
arCheck($arRun['ok'] === true && ($arRun['done']['retry_labels'] ?? 0) === 5 && arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels`') === $arRows
    && arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `activeLabel` IS NOT NULL AND `expiresAt` <= NOW()') === 0, 'the daily clean-up flags the 5 that are over, in batches, and removes no row');
arCheck((recordKeepingRun('live')['done']['retry_labels'] ?? -1) === 0, '...once');

$arErased = eraseUserAccount($arUsers['ada'], $arPassword, true, 'switch_off');
arCheck($arErased['success'] === true && arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `userID` = ' . $arUsers['ada'] . ' AND (`activeLabel` IS NOT NULL OR `labelHash` IS NOT NULL OR `requestHash` IS NOT NULL OR `endedAt` IS NULL OR `endedReason` IS NULL)') === 0
    && arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels`') === $arRows, 'erasing ends the account\'s labels and empties both fingerprints; the rows stay');
arCheck(arNumber("SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `userID` = " . $arUsers['ada'] . " AND `endedReason` = 'expired'") >= 5, '...and a label that had ended keeps its own reason');
arCheck(arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels` WHERE `userID` = ' . $arUsers['bob'] . ' AND `labelHash` IS NOT NULL') >= 1, '...and nobody else\'s change');

// 🧹 Put everything back.
itWebServerStop($arServer);
unlink($arLog);
array_map('unlink', (array) glob($arUploads . 'qrcodes' . DIRECTORY_SEPARATOR . '*'));
array_map('unlink', (array) glob($arFolder . '*'));
rmdir($arFolder);
rmdir($arUploads . 'qrcodes');
rmdir($arUploads);
$arDb->query('DROP DATABASE `' . $arDbName . '`');

if ($arFailed > 0) {
    echo PHP_EOL . $arFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
