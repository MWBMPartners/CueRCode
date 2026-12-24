<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: an app's own reference, and GET /me
 * ==============================================================================
 *
 * Path: tests/integration/app_reference_real_mysql.php
 *
 * The app integration plan, stages 1 and 2. Against a real MySQL or MariaDB
 * server and over real HTTP:
 *   - before upgrade 0064 everything without a reference works as before, and a
 *     request with one is refused;
 *   - a code made with a reference is found by it, saved or not, and only by
 *     its own account and on its own copy of the site;
 *   - somebody else reading a public code never sees that there is one;
 *   - the same label and request give the same code and reference;
 *   - whatever cannot be kept is refused and makes no code;
 *   - changing it, deleting, expiry, erasing, "Download my data", the logs and
 *     the clean-up;
 *   - the searches use the new indexes;
 *   - GET /me: its numbers, an old secret, and who is refused.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_", and keeps its pictures in a
 *    temporary folder of its own, never in this checkout's _uploads.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_appref CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/app_reference_real_mysql.php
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
$arDbName = $arBase . '_ref';
$arPort   = arEnv('PORT');
if ($arPort === '') {
    $arPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

// 📁 A picture folder of our own.
$arUploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_ap_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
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
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_qrcodes.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_record_keeping.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';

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
 * 🧾 The codes a search gives: their ids in order, or the refusal.
 *
 * @return array<int, string>
 */
function arFind(string $arWho, string $arQuery): array
{
    $arAnswer = arApi($arWho, 'GET', 'qrcodes?' . $arQuery);
    if ($arAnswer['status'] !== 200) {
        return [$arAnswer['status'] . ' ' . $arAnswer['code']];
    }
    return array_column($arAnswer['data']['items'], 'uuid');
}

/**
 * 🔖 The reference stored for a code (false when there is no such record).
 */
function arStored(string $arUuid): string|null|false
{
    $arRow = $GLOBALS['arDb']->query("SELECT `externalRef` FROM `tblQRCodes` WHERE `qrUUID` = '" . $arUuid . "'")->fetch_row();
    if (!is_array($arRow)) {
        return false;
    }
    return $arRow[0];
}

// ------------------------------------------------------------------------
echo 'A. Set-up, without upgrade 0064' . PHP_EOL;
$arFolder = $arUploads . 'upgrades' . DIRECTORY_SEPARATOR;
mkdir($arFolder, 0700);
foreach ((array) glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $arFile) {
    if (basename((string) $arFile) !== '0064_app_reference.php') {
        copy((string) $arFile, $arFolder . basename((string) $arFile));
    }
}
$arUpgrade = migrationRun(getDB(), 'apply', 'test', $arFolder, migrationDefaultInstallSqlPath());
arCheck(($arUpgrade['status'] ?? '') === 'ok' && arNumber("SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = 'externalRef'") === 0, 'the other upgrades apply without it');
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
$arLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-ref-');
$arServerEnv = array_merge(getenv(), [
    'CUERCODE_IT_HC_DB'          => $arDbName,
    'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY,
    'CUERCODE_IT_CONTENT_KEYS'   => (string) json_encode($arContentKeys),
    'CUERCODE_IT_UPLOADS_DIR'    => $arUploads,
    'CUERCODE_DEV_SITE_COPY'     => 'live',
    'PHP_CLI_SERVER_WORKERS'     => '24',
]);
$arServer = itWebServerStart(['-S', $arAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $arLog, $arServerEnv);
if ($arServer === null) {
    fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
    exit(1);
}
$arDeadline = microtime(true) + 20;
while (!itWebServerAnswers($arAddress) && microtime(true) < $arDeadline) {
    usleep(50000);
}

$arBody = ['type' => 'url', 'input' => ['url' => 'https://example.com/menu'], 'customization' => ['format' => 'svg']];
$arBar  = ['symbology' => 'code128', 'data' => 'REF-1'];
$arHas  = static function (string $arReference) use ($arBody): array {
    return $arBody + ['external_ref' => $arReference];
};

$arOld = arApi('ada', 'POST', 'generate', $arBody, 'before');
$arTwo = arApi('ada', 'POST', 'generate', $arBody, 'before');
arCheck($arOld['status'] === 200 && ($arTwo['data']['repeated'] ?? null) === true && !array_key_exists('external_ref', $arOld['data']) && arApi('ada', 'POST', 'barcode', $arBar)['status'] === 200, 'without a reference, making and repeating work as before');
$arOldId = (string) $arOld['data']['uuid'];
arCheck(count(arFind('ada', 'saved=false')) === 2 && arFind('ada', '') === [] && count(arFind('ada', 'saved=all')) === 2 && arApi('ada', 'GET', 'qrcodes/' . $arOldId)['status'] === 200, '...and so do the lists and reading one');
$arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
foreach ([['POST', 'generate', $arHas('link:1')], ['POST', 'barcode', $arBar + ['external_ref' => 'link:1']], ['PATCH', 'qrcodes/' . $arOldId, ['external_ref' => 'link:1']], ['GET', 'qrcodes?external_ref=link:1&saved=all', null]] as [$arMethod, $arRoute, $arSent]) {
    $arAnswer = arApi('ada', $arMethod, $arRoute, $arSent);
    arCheck($arAnswer['status'] === 503 && $arAnswer['code'] === 'SERVICE_UNAVAILABLE', $arMethod . ' ' . $arRoute . ' with a reference is refused: ' . $arAnswer['status'] . ' ' . $arAnswer['code']);
}
arCheck(arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore, '...and no code was made');
$arGone = arApi('ada', 'POST', 'generate', $arBody);
arCheck(arApi('ada', 'DELETE', 'qrcodes/' . $arGone['data']['uuid'])['status'] === 200, '...deleting works too');

$arUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
$arUpgrade2 = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
arCheck(($arUpgrade['status'] ?? '') === 'ok' && ($arUpgrade2['status'] ?? '') === 'ok' && arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `externalRef` IS NOT NULL') === 0, 'upgrade 0064 applies, twice, and changes no code');
arCheck(arNumber("SELECT COUNT(DISTINCT `INDEX_NAME`) FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `INDEX_NAME` IN ('idx_qrcodes_maker_reference', 'idx_qrcodes_owner_reference')") === 2, '...with both indexes');
recordColumnReady('', '', true);

// ------------------------------------------------------------------------
foreach (['plain', 'encrypted'] as $arRound) {
    echo 'B. Making and finding, contents stored ' . $arRound . PHP_EOL;
    if ($arRound === 'encrypted') {
        $arDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('content_encryption_every_copy_ready', '1', 'boolean')");
    }
    $arRef = $arRound . '/Link:1.a_b-c';
    $arOne = arApi('ada', 'POST', 'generate', $arHas($arRef), $arRound . '-1');
    $arTwo = arApi('ada', 'POST', 'generate', $arHas($arRef), $arRound . '-1');
    $arId  = (string) $arOne['data']['uuid'];
    arCheck($arOne['status'] === 200 && $arOne['data']['external_ref'] === $arRef && arStored($arId) === $arRef, 'a code made with a reference keeps it');
    arCheck($arTwo['data']['uuid'] === $arId && $arTwo['data']['external_ref'] === $arRef && $arTwo['data']['repeated'] === true, 'the same label and request: the same code and reference');
    $arAnswer = arApi('ada', 'POST', 'generate', $arHas($arRef . '2'), $arRound . '-1');
    arCheck($arAnswer['status'] === 409 && $arAnswer['code'] === 'IDEMPOTENCY_KEY_REUSED', 'the same label with another reference: ' . $arAnswer['code']);
    arCheck(arApi('ada', 'POST', 'generate', $arBody, $arRound . '-1')['status'] === 409, '...or without one: 409');
    $arBarcode = arApi('ada', 'POST', 'barcode', $arBar + ['external_ref' => $arRef], $arRound . '-2');
    $arBarId   = (string) $arBarcode['data']['uuid'];
    $arTwo     = arApi('ada', 'POST', 'barcode', $arBar + ['external_ref' => $arRef], $arRound . '-2');
    arCheck($arBarcode['data']['external_ref'] === $arRef && $arTwo['data']['uuid'] === $arBarId && $arTwo['data']['external_ref'] === $arRef, 'a barcode, and the same again');
    arCheck(arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `contentSealed` IS NOT NULL AND `qrUUID` IN (\'' . $arId . '\', \'' . $arBarId . '\')') === ['plain' => 0, 'encrypted' => 2][$arRound], '...stored as this round says');

    // 📌 Both may be made within one second: then the later number comes first.
    $arQuery = 'external_ref=' . rawurlencode($arRef);
    arCheck(arFind('ada', $arQuery . '&saved=all') === [$arBarId, $arId] && arFind('ada', $arQuery . '&saved=false') === [$arBarId, $arId] && arFind('ada', $arQuery) === [], 'found while not saved, newest first; saved codes only is still the default');
    $arSaved = arApi('ada', 'POST', 'save', ['uuid' => $arId, 'label' => 'Menu']);
    arCheck($arSaved['status'] === 201 && $arSaved['data']['external_ref'] === $arRef, 'saving keeps it and shows it');
    arCheck(arFind('ada', $arQuery) === [$arId] && arFind('ada', $arQuery . '&saved=false') === [$arBarId] && arFind('ada', $arQuery . '&saved=all') === [$arBarId, $arId], 'found once saved, too');
    $arList = arApi('ada', 'GET', 'qrcodes?saved=all&' . $arQuery);
    arCheck(array_column($arList['data']['items'], 'saved') === [false, true] && array_column($arList['data']['items'], 'external_ref') === [$arRef, $arRef] && $arList['data']['pagination']['total'] === 2, 'the list says which is saved, and the reference');
    arCheck(arFind('ada', $arQuery . '&saved=all&type=url') === [$arId] && arFind('ada', $arQuery . '&saved=all&per_page=1&page=2') === [$arId], '...with a type and in pages');
    arCheck(arFind('ada', 'external_ref=' . rawurlencode(strtolower($arRef)) . '&saved=all') === [] && arFind('ada', 'external_ref=' . rawurlencode(substr($arRef, 0, -1)) . '&saved=all') === [], 'capitals matter, and part of a reference finds nothing');
    arCheck(arFind('bob', $arQuery . '&saved=all') === [] && arFind('bob', $arQuery) === [], 'another account finds nothing with it');

    // 👀 Somebody else reading a public code.
    arApi('ada', 'PATCH', 'qrcodes/' . $arId, ['is_public' => true]);
    $arTheirs = arApi('bob', 'GET', 'qrcodes/' . $arId);
    $arMine   = arApi('ada', 'GET', 'qrcodes/' . $arId);
    arCheck($arTheirs['status'] === 200 && !array_key_exists('external_ref', $arTheirs['data']) && !str_contains($arTheirs['body'], 'external_ref') && $arMine['data']['external_ref'] === $arRef, 'a public code read by another account does not show there is one');
    arCheck(arApi('ada', 'GET', 'qrcodes/' . $arBarId)['data']['external_ref'] === $arRef && arApi('bob', 'GET', 'qrcodes/' . $arBarId)['status'] === 404, 'its maker sees it on a code not saved');

    // ✏️ Changing it.
    $arAnswer = arApi('ada', 'PATCH', 'qrcodes/' . $arId, ['external_ref' => 'new:' . $arRound]);
    arCheck($arAnswer['status'] === 200 && $arAnswer['data']['external_ref'] === 'new:' . $arRound && $arAnswer['data']['label'] === 'Menu' && arFind('ada', 'external_ref=new:' . $arRound) === [$arId], 'changed on a saved code');
    $arTwo = arApi('ada', 'POST', 'generate', $arHas($arRef), $arRound . '-1');
    arCheck($arTwo['data']['uuid'] === $arId && $arTwo['data']['external_ref'] === 'new:' . $arRound, '...and a repeat says what it is now');
    $arAnswer = arApi('ada', 'PATCH', 'qrcodes/' . $arBarId, ['external_ref' => 'bar:' . $arRound]);
    arCheck($arAnswer['status'] === 200 && $arAnswer['data']['external_ref'] === 'bar:' . $arRound && arStored($arBarId) === 'bar:' . $arRound, 'changed on a code not saved');
    arCheck(arApi('ada', 'PATCH', 'qrcodes/' . $arBarId, ['external_ref' => 'x', 'label' => 'y'])['status'] === 404 && arApi('ada', 'PATCH', 'qrcodes/' . $arBarId, ['label' => 'y'])['status'] === 404 && arStored($arBarId) === 'bar:' . $arRound, '...but nothing else is, as before');
    arCheck(arApi('bob', 'PATCH', 'qrcodes/' . $arBarId, ['external_ref' => 'x'])['status'] === 404 && arApi('bob', 'PATCH', 'qrcodes/' . $arId, ['external_ref' => 'x'])['status'] === 404, 'nobody else can change either');
    $arRedrawn = arApi('ada', 'PATCH', 'qrcodes/' . $arId, ['external_ref' => 'drawn:' . $arRound, 'customization' => ['fg_color' => '#112233']]);
    arCheck($arRedrawn['status'] === 200 && arStored($arId) === 'drawn:' . $arRound, 'changed together with a redraw');
    $arAnswer = arApi('ada', 'PATCH', 'qrcodes/' . $arId, ['external_ref' => null]);
    arCheck($arAnswer['status'] === 200 && $arAnswer['data']['external_ref'] === null && arStored($arId) === null, 'null removes it');
    foreach (['', 'has space', 'me@example.com', 5] as $arBad) {
        $arAnswer = arApi('ada', 'PATCH', 'qrcodes/' . $arId, ['external_ref' => $arBad]);
        arCheck($arAnswer['status'] === 400 && $arAnswer['code'] === 'INVALID_EXTERNAL_REF', 'changing it to ' . json_encode($arBad) . ': ' . $arAnswer['code']);
    }
}

// ------------------------------------------------------------------------
echo 'C. Refused, never ignored' . PHP_EOL;
$arBefore = arNumber('SELECT COUNT(*) FROM `tblQRCodes`');
$arLabels = arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels`');
foreach (['', ' a', 'a b', 'me@example.com', 'smörgås', "a\n", str_repeat('a', 101), 5, true, ['a'], 'a+b', 'a?b'] as $arBad) {
    foreach ([['generate', $arBody], ['barcode', $arBar]] as [$arRoute, $arSent]) {
        $arAnswer = arApi('ada', 'POST', $arRoute, $arSent + ['external_ref' => $arBad], 'bad');
        arCheck($arAnswer['status'] === 400 && $arAnswer['code'] === 'INVALID_EXTERNAL_REF', $arRoute . ' ' . substr((string) json_encode($arBad), 0, 20) . ': ' . $arAnswer['code']);
    }
}
foreach ([
    ['generate', $arHas('a') + ['store' => false]],
    ['barcode', $arBar + ['external_ref' => 'a', 'store' => false]],
    ['generate', ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/'], 'external_ref' => 'a']],
    ['preview', $arHas('a')],
    ['barcode/preview', $arBar + ['external_ref' => 'a']],
    ['save', ['uuid' => $arOldId, 'external_ref' => 'a']],
    ['bulk-generate', ['items' => [$arHas('a')]]],
    ['bulk-generate', ['items' => [$arBody], 'external_ref' => 'a']],
] as [$arRoute, $arSent]) {
    $arAnswer = arApi('ada', 'POST', $arRoute, $arSent);
    arCheck($arAnswer['status'] === 400 && $arAnswer['code'] === 'EXTERNAL_REF_NOT_POSSIBLE', $arRoute . ' with ' . implode(', ', array_diff(array_keys($arSent), ['input', 'customization', 'symbology', 'data'])) . ': ' . $arAnswer['status'] . ' ' . $arAnswer['code']);
}
foreach (['generate' => $arHas('a'), 'barcode' => $arBar + ['external_ref' => 'a']] as $arRoute => $arSent) {
    $arAnswer = arApi('nobody', 'POST', $arRoute, $arSent);
    arCheck($arAnswer['status'] === 401 && $arAnswer['code'] === 'AUTH_REQUIRED', $arRoute . ' with a key that has no account: ' . $arAnswer['code']);
}
$arVisitor = [];
$arHome    = arRequest('GET', '/', [], null, $arVisitor);
preg_match('/name="csrf-token"\s+content="([^"]+)"/', $arHome['body'], $arMatch);
$arAnswer  = arRequest('POST', '/api/v1/generate', ['Content-Type: application/json', 'X-CSRF-Token: ' . ($arMatch[1] ?? '')], (string) json_encode($arHas('a')), $arVisitor);
arCheck($arAnswer['status'] === 401 && $arAnswer['code'] === 'AUTH_REQUIRED', 'a visitor with no account: ' . $arAnswer['status'] . ' ' . $arAnswer['code']);
foreach (['external_ref=&saved=all', 'external_ref=a%20b', 'external_ref[]=a', 'external_ref=me%40example.com'] as $arQuery) {
    arCheck(arFind('ada', $arQuery) === ['400 INVALID_EXTERNAL_REF'], 'searching with ' . $arQuery . ' is refused');
}
arCheck(arFind('ada', 'saved=maybe') === ['400 INVALID_REQUEST'], 'saved=maybe is refused');
arCheck(arNumber('SELECT COUNT(*) FROM `tblQRCodes`') === $arBefore && arNumber('SELECT COUNT(*) FROM `tblAPIRetryLabels`') === $arLabels, 'none of these made a code or took a label');
$arAnswer = arApi('ada', 'POST', 'generate', $arBody + ['external_ref' => null, 'store' => false]);
arCheck($arAnswer['status'] === 200 && ($arAnswer['data']['stored'] ?? null) === false, 'null counts as no reference');

// 💥 The code could not be kept: no picture folder, then no record.
rename($arUploads . 'qrcodes', $arUploads . 'away');
file_put_contents($arUploads . 'qrcodes', 'in the way');
foreach (['generate' => $arHas('lost:1'), 'barcode' => $arBar + ['external_ref' => 'lost:1']] as $arRoute => $arSent) {
    $arAnswer = arApi('ada', 'POST', $arRoute, $arSent, 'lost-' . $arRoute);
    arCheck($arAnswer['status'] === 503 && !isset($arAnswer['data']['image']) && arNumber("SELECT COUNT(*) FROM `tblQRCodes` WHERE `externalRef` = 'lost:1'") === 0, $arRoute . ' when the picture cannot be kept: ' . $arAnswer['status'] . ', and no reference is left');
}
unlink($arUploads . 'qrcodes');
rename($arUploads . 'away', $arUploads . 'qrcodes');
foreach (['generate' => $arHas('lost:1'), 'barcode' => $arBar + ['external_ref' => 'lost:1']] as $arRoute => $arSent) {
    $arAnswer = arApi('ada', 'POST', $arRoute, $arSent, 'lost-' . $arRoute);
    arCheck($arAnswer['status'] === 200 && !isset($arAnswer['data']['repeated']), '...and the same request works once it can');
}

// ------------------------------------------------------------------------
echo 'D. The copies of the site, the indexes and the logs' . PHP_EOL;
$arTest = arApi('ada', 'POST', 'generate', $arHas('copy:1'));
$arLive = arApi('ada', 'POST', 'generate', $arHas('copy:1'));
$arDb->query("UPDATE `tblQRCodes` SET `siteCopy` = 'alpha' WHERE `qrUUID` = '" . $arTest['data']['uuid'] . "'");
arCheck(arFind('ada', 'external_ref=copy:1&saved=all') === [$arLive['data']['uuid']], 'a search on the live site does not find a code made on a test site');
arApi('ada', 'PATCH', 'qrcodes/' . $arOldId, ['external_ref' => 'copy:2']);
arCheck(arFind('ada', 'external_ref=copy:2&saved=all') === [$arOldId], '...and finds one that was given its reference later');

// 🔎 With a few thousand codes, only a handful of records is read.
$arDb->query('INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `qrPayload`, `qrOptions`, `qrOutputFormat`, `madeByUserID`, `siteCopy`, `externalRef`) '
    . "SELECT UUID(), `qrTypeID`, '', '{}', 'svg', " . $arUsers['bob'] . ", 'live', NULL FROM `tblQRCodes` WHERE `deletedAt` IS NULL");
for ($arAt = 0; $arAt < 9; $arAt++) {
    $arDb->query('INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `qrPayload`, `qrOptions`, `qrOutputFormat`, `madeByUserID`, `userID`, `siteCopy`, `externalRef`) '
        . "SELECT UUID(), `qrTypeID`, '', '{}', 'svg', " . $arUsers['bob'] . ', IF(`qrID` % 2 = 0, ' . $arUsers['bob'] . ", NULL), 'live', CONCAT('many:', `qrID`) FROM `tblQRCodes` WHERE `madeByUserID` = " . $arUsers['bob']);
}
$arDb->query('ANALYZE TABLE `tblQRCodes`')->free();
$arMany = arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `madeByUserID` = ' . $arUsers['bob']);
$arRead = static function (): int {
    $arSum = 0;
    foreach (getDB()->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetch_all() as $arLine) {
        $arSum += (int) $arLine[1];
    }
    return $arSum;
};
$arWanted = (string) $arDb->query("SELECT `externalRef` FROM `tblQRCodes` WHERE `externalRef` LIKE 'many:%' ORDER BY `qrID` DESC LIMIT 1")->fetch_row()[0];
qrCodesOfAccount($arUsers['bob'], 'all', 20, 0, null, $arWanted);
$arStart = $arRead();
$arSeen  = qrCodesOfAccount($arUsers['bob'], 'all', 20, 0, null, $arWanted);
$arReads = $arRead() - $arStart;
arCheck($arMany > 3000 && $arSeen['total'] === 1 && count($arSeen['rows']) === 1 && $arReads < 200, 'among ' . $arMany . ' codes of one account a search reads ' . $arReads . ' records');

// 📒 The logs outlive the code, so the reference is never in them.
arApi('ada', 'POST', 'generate', $arHas('never-log:1') + ['keep_days' => 0]);
arApi('ada', 'POST', 'generate', $arHas('never-log:1'));
arApi('ada', 'POST', 'generate', $arHas('never log:1'));
arFind('ada', 'external_ref=never-log:1&saved=all');
arFind('ada', 'saved=all&external.ref=never-log:1');
arFind('ada', 'saved=all&external_ref=never%20log:1');
$arDump = '';
foreach (['tblActivityLog', 'tblErrorLog', 'tblAPIRateLog', 'tblAPIRetryLabels'] as $arTable) {
    $arDump .= (string) json_encode($arDb->query('SELECT * FROM `' . $arTable . '`')->fetch_all(MYSQLI_ASSOC), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
}
arCheck(!str_contains($arDump, 'never-log') && !str_contains($arDump, 'never log') && !str_contains($arDump, 'never%20log') && str_contains($arDump, 'external_ref=[removed]'), 'no log holds a reference, only that there was one');

// ------------------------------------------------------------------------
echo 'E. The end of a code, and "Download my data"' . PHP_EOL;
$arMake = static function (string $arReference, bool $arSave = false) use ($arHas): string {
    $arMade = arApi('ada', 'POST', 'generate', $arHas($arReference));
    if ($arSave) {
        arApi('ada', 'POST', 'save', ['uuid' => $arMade['data']['uuid']]);
    }
    return (string) $arMade['data']['uuid'];
};
foreach ([false, true] as $arSave) {
    $arId     = $arMake('end:deleted', $arSave);
    $arAnswer = arApi('ada', 'DELETE', 'qrcodes/' . $arId);
    arCheck($arAnswer['status'] === 200 && arStored($arId) === null && arFind('ada', 'external_ref=end:deleted&saved=all') === [], ['deleting a code not saved', 'deleting a saved code'][(int) $arSave] . ' empties it; the record stays');
    $arId = $arMake('end:expired', $arSave);
    $arDb->query("UPDATE `tblQRCodes` SET `keepUntil` = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE `qrUUID` = '" . $arId . "'");
    codeRetentionRun();
    arCheck(arStored($arId) === null && arNumber("SELECT COUNT(*) FROM `tblQRCodes` WHERE `deletedAt` IS NOT NULL AND `qrUUID` = '" . $arId . "'") === 1, '...and so does its keeping time passing');
}
// 🧹 Left by a copy of the site that runs an older program.
$arId = $arMake('end:older');
$arDb->query("UPDATE `tblQRCodes` SET `deletedAt` = NOW(), `qrPayload` = '' WHERE `qrUUID` = '" . $arId . "'");
$arRun = recordKeepingRun('live', 1);
arCheck($arRun['ok'] === true && ($arRun['done']['app_references'] ?? 0) === 1 && arStored($arId) === null && (recordKeepingRun('live')['done']['app_references'] ?? -1) === 0, 'one left on a deleted code is emptied by the daily clean-up, once');
$arId = $arMake('end:older2');
$arDb->query("UPDATE `tblQRCodes` SET `deletedAt` = NOW(), `qrLabel` = NULL, `contentSealed` = NULL, `contentKeyID` = NULL WHERE `qrUUID` = '" . $arId . "'");
arCheck(arNumber("SELECT COUNT(*) FROM `tblQRCodes` WHERE `qrUUID` = '" . $arId . "' AND " . contentResealToClearSql()) === 1, '...and the encryption job looks for one too');

$arUnsaved = $arMake('mine:unsaved');
$arSaved   = $arMake('mine:saved', true);
$arExport  = accountExportParts($arUsers['ada'], false);
$arText    = (string) json_encode($arExport, JSON_UNESCAPED_SLASHES);
arCheck(str_contains($arText, '"external_ref":"mine:unsaved"') && str_contains($arText, '"external_ref":"mine:saved"'), '"Download my data" has it for saved and unsaved codes');

$arErased = eraseUserAccount($arUsers['ada'], $arPassword, true, 'switch_off');
arCheck($arErased['success'] === true && arStored($arUnsaved) === null && arStored($arSaved) === null
    && arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `externalRef` IS NOT NULL AND (`userID` = ' . $arUsers['ada'] . ' OR `madeByUserID` = ' . $arUsers['ada'] . ')') === 0, 'erasing the account empties every one; the records stay');
arCheck(arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `externalRef` IS NOT NULL AND `madeByUserID` = ' . $arUsers['bob']) > 3000, '...and nobody else\'s');

// ------------------------------------------------------------------------
echo 'F. GET /me' . PHP_EOL;
$arBob = $arUsers['bob'];
$arDb->query("UPDATE `tblAPIKeys` SET `apiKeyName` = 'Website', `permissions` = '[\"preview\"]' WHERE `apiKeyID` = " . $arKeyIds['bob']);
$arDb->query('DELETE FROM `tblAPIRateLog`');
arApi('bob', 'GET', 'types');
$arMe = arApi('bob', 'GET', 'me');
arCheck($arMe['status'] === 200 && $arMe['data']['key']['name'] === 'Website' && str_starts_with($arKeys['bob'], $arMe['data']['key']['prefix']) && $arMe['data']['key']['scopes'] === ['preview'] && $arMe['data']['key']['is_old_secret'] === false, 'it says which key it is, whatever the permissions');
$arEnd = (string) $arMe['data']['key']['expires_at'];
arCheck(abs(strtotime($arEnd) - (int) strtotime('+12 months')) < 86400 * 2 && str_starts_with(str_replace('T', ' ', $arEnd), (string) $arDb->query('SELECT `unusedExpiresAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $arKeyIds['bob'])->fetch_row()[0]), '...and when it ends: 12 months from this call, as stored');
arCheck(($arMe['data']['calls']['per_minute']['allowed'] - $arMe['data']['calls']['per_minute']['left'] === 2 && $arMe['data']['calls']['per_day']['allowed'] - $arMe['data']['calls']['per_day']['left'] === 2), 'two calls were made and two are taken off (' . json_encode($arMe['data']['calls']) . ')');
$arHeader = 0;
foreach ($arHeadersSeen as $arLine) {
    if (preg_match('/^X-RateLimit-Limit: (\d+)/i', $arLine, $arMatch) === 1) {
        $arHeader = (int) $arMatch[1];
    }
}
arCheck($arHeader === $arMe['data']['calls']['per_minute']['allowed'], 'the calls allowed are those of the header');

$arDb->query("INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (" . $arBob . ", 'saved_codes', 4321, 'integration test')");
$arMe     = arApi('bob', 'GET', 'me');
$arScreen = adminLimitsPersonOverview($arBob, ['saved_codes']);
arCheck($arMe['data']['saved_codes'] === ['used' => arNumber('SELECT COUNT(*) FROM `tblQRCodes` WHERE `deletedAt` IS NULL AND `userID` = ' . $arBob), 'allowed' => 4321] && $arMe['data']['saved_codes']['used'] > 1000, 'the saved codes are the real count');
arCheck($arScreen !== null && $arScreen['limits']['saved_codes']['applies'] === 4321, '...and those allowed are what the limits screen says');
$arKeep = codeKeepLimitsFor($arBob);
arCheck($arMe['data']['keeping_time'] === ['shortest_days' => $arKeep['shortest'], 'longest_days' => $arKeep['longest'], 'until_deleted' => $arKeep['untilDeleted']], 'the keeping times are the ones that apply');
arCheck($arMe['data']['dynamic_codes_on'] === false && $arMe['data']['site_copy'] === 'live', 'dynamic codes are off; the live copy answered');
$arDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('dynamic_qr_enabled', '1', 'boolean') ON DUPLICATE KEY UPDATE `settingValue` = '1'");
arCheck(arApi('bob', 'GET', 'me')['data']['dynamic_codes_on'] === true, '...and on once they are switched on');

// 🔐 Bob signs in to the website and replaces his key there.
$arBobJar = [];
$arToken  = static function () use (&$arBobJar): array {
    $arPage = arRequest('GET', '/', [], null, $arBobJar);
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $arPage['body'], $arFound) !== 1) {
        return ['Content-Type: application/json', 'X-CSRF-Token: missing'];
    }
    return ['Content-Type: application/json', 'X-CSRF-Token: ' . $arFound[1]];
};
$arSigned = arRequest('POST', '/api/v1/auth/login', $arToken(), (string) json_encode(['email' => 'bob@example.test', 'password' => $arPassword]), $arBobJar);
arCheck($arSigned['status'] === 200, 'bob signs in');
$arSession = arRequest('GET', '/api/v1/me', $arToken(), null, $arBobJar);
arCheck($arSession['status'] === 403 && $arSession['code'] === 'API_KEY_REQUIRED', 'a website session is refused (' . $arSession['status'] . ' ' . $arSession['code'] . ')');
$arKeys['bob_old'] = $arKeys['bob'];
$arTurned          = arRequest('POST', '/api/v1/keys/' . $arKeyIds['bob'] . '/rotate', $arToken(), '{}', $arBobJar);
arCheck($arTurned['status'] === 200, 'the key is replaced (' . $arTurned['status'] . ' ' . $arTurned['code'] . ')');
$arKeys['bob'] = (string) $arTurned['data']['api_key'];
$arOldMe       = arApi('bob_old', 'GET', 'me');
$arNewMe       = arApi('bob', 'GET', 'me');
arCheck($arOldMe['status'] === 200 && $arOldMe['data']['key']['is_old_secret'] === true && str_starts_with($arKeys['bob_old'], $arOldMe['data']['key']['prefix']) && abs(strtotime((string) $arOldMe['data']['key']['expires_at']) - time() - 7 * 86400) < 86400, 'the old secret is told that it is one, and its last day (' . $arOldMe['data']['key']['expires_at'] . ')');
arCheck($arNewMe['data']['key']['is_old_secret'] === false && str_starts_with($arKeys['bob'], $arNewMe['data']['key']['prefix']) && $arNewMe['data']['calls']['per_day']['left'] === $arOldMe['data']['calls']['per_day']['left'] - 1, 'the new one is not, and both use one allowance');

$arNobody = arApi('nobody', 'GET', 'me');
arCheck($arNobody['status'] === 200 && $arNobody['data']['saved_codes'] === ['used' => 0, 'allowed' => 0], 'a key without an account works and can save nothing');
foreach ([$arMe, $arOldMe, $arNewMe, $arNobody] as $arOne) {
    $arText = $arOne['body'];
    if (str_contains($arText, '@') || str_contains($arText, substr($arKeys['bob'], 14)) || str_contains($arText, substr($arKeys['bob_old'], 14)) || str_contains($arText, substr($arKeys['nobody'], 14)) || array_keys($arOne['data']) !== ['key', 'calls', 'saved_codes', 'keeping_time', 'dynamic_codes_on', 'site_copy'] || array_keys($arOne['data']['key']) !== ['name', 'prefix', 'scopes', 'is_old_secret', 'expires_at']) {
        arCheck(false, 'an answer holds something it must not');
    }
}
arCheck(true, 'no answer holds an email address, a key or a number of ours');

$arNone  = [];
$arWrong = arRequest('GET', '/api/v1/me', ['X-API-Key: cuercode_' . str_repeat('0', 40)], null, $arNone);
arCheck($arWrong['status'] === 401 && $arWrong['code'] === 'INVALID_API_KEY' && arRequest('GET', '/api/v1/me', [], null, $arNone)['status'] === 401, 'a wrong key and no key are refused');

// 🔓 The same server, no longer pretending that this machine is safe.
itWebServerStop($arServer);
$arServer = itWebServerStart(['-S', $arAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $arLog, $arServerEnv + ['CUERCODE_DEV_REQUIRE_HTTPS' => '1']);
$arDeadline = microtime(true) + 20;
while (!itWebServerAnswers($arAddress) && microtime(true) < $arDeadline) {
    usleep(50000);
}
$arPlain = arApi('bob', 'GET', 'me');
arCheck($arPlain['status'] === 403 && $arPlain['code'] === 'HTTPS_REQUIRED', 'plain HTTP is refused (' . $arPlain['status'] . ' ' . $arPlain['code'] . ')');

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
