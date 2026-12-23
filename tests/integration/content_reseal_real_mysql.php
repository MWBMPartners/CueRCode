<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: encrypting older codes, changing keys (#232)
 * ==============================================================================
 *
 * Path: tests/integration/content_reseal_real_mysql.php
 *
 * Retention plan, stage 5. Against a real MySQL or MariaDB server, over real
 * HTTP and with the job in its own PHP:
 *   - nothing at all changes before upgrade 0047, while the switch is off or
 *     cannot be read, with a key missing or wrong, while the copies use
 *     different keys, with clocks that disagree, or with the picture folder
 *     out of reach; a test copy touches only its own codes;
 *   - otherwise every older code opens to exactly what it was, with the same
 *     picture and the same dates, and nothing readable is left anywhere;
 *   - what cannot be opened or does not make sense is left as it is;
 *   - deleted codes, and those of erased accounts, are cleared, not encrypted;
 *   - old codes with no known maker get at least 7 days, which a shorter time
 *     set by an admin does not cut;
 *   - a code changed, deleted or redrawn at that very moment is left alone; a
 *     lost connection and a killed job leave every code whole;
 *   - a whole key change while codes are being made and redrawn, after which
 *     the old key is not needed.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_", and keeps its pictures in a
 *    temporary folder of its own, never in this checkout's _uploads.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_reseal CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/content_reseal_real_mysql.php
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

$rsSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function rsEnv(string $rsKey): string
{
    $rsValue = getenv('CUERCODE_IT_DB_' . $rsKey);
    if ($rsValue === false) {
        return '';
    }
    return $rsValue;
}

$rsBase = rsEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $rsBase) !== 1 || rsEnv('HOST') === '' || rsEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$rsDbName = $rsBase . '_reseal';
$rsPort   = rsEnv('PORT');
if ($rsPort === '') {
    $rsPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

// 📁 A picture folder of our own.
$rsUploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_rs_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($rsUploads, 0700);
mkdir($rsUploads . 'qrcodes', 0700);
$rsUploads = realpath($rsUploads) . DIRECTORY_SEPARATOR;
$rsQr      = $rsUploads . 'qrcodes' . DIRECTORY_SEPARATOR;

$rsKeyOne    = bin2hex(random_bytes(32));
$rsKeyTwo    = bin2hex(random_bytes(32));
$rsKeyWrong  = bin2hex(random_bytes(32));
$rsConstants = [
    'DB_HOST'              => rsEnv('HOST'),
    'DB_PORT'              => (int) $rsPort,
    'DB_USER'              => rsEnv('USER'),
    'DB_PASS'              => rsEnv('PASS'),
    'DB_NAME'              => $rsDbName,
    'ENCRYPTION_KEY'       => bin2hex(random_bytes(32)),
    'CUERCODE_UPLOADS_DIR' => $rsUploads,
];
foreach ($rsConstants as $rsConstant => $rsValue) {
    define($rsConstant, $rsValue);
}
define('CUERCODE_CONTENT_KEYS', ['main' => $rsKeyOne]);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * 🔌 A connection of the test's own, on the site's clock (UTC).
 */
function rsConnect(string $rsDatabase): mysqli
{
    $rsNew = new mysqli(DB_HOST, DB_USER, DB_PASS, $rsDatabase, DB_PORT);
    $rsNew->query("SET time_zone = '+00:00'");
    $rsNew->set_charset('utf8mb4');
    return $rsNew;
}

$rsDb = rsConnect('');
$rsDb->query('DROP DATABASE IF EXISTS `' . $rsDbName . '`');
$rsDb->query('CREATE DATABASE `' . $rsDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$rsDb->select_db($rsDbName);
foreach (['install.sql', 'seed_data.sql'] as $rsSqlFile) {
    $rsDb->multi_query((string) file_get_contents($rsSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $rsSqlFile));
    do {
        $rsStored = $rsDb->store_result();
        if ($rsStored instanceof mysqli_result) {
            $rsStored->free();
        }
    } while ($rsDb->more_results() && $rsDb->next_result());
}

require_once $rsSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_reseal.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_request_actor.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php';
loadQRGenerationFunctions();

$rsFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function rsCheck(bool $rsPassed, string $rsWhat): void
{
    if ($rsPassed) {
        echo '    ok   ' . $rsWhat . PHP_EOL;
    } else {
        $GLOBALS['rsFailed']++;
        echo '    FAIL ' . $rsWhat . PHP_EOL;
    }
}

/**
 * 🔤 The record of one code ([] when there is none).
 *
 * @return array<string, mixed>
 */
function rsRow(string $rsUuid): array
{
    $rsFound = $GLOBALS['rsDb']->query("SELECT * FROM `tblQRCodes` WHERE `qrUUID` = '" . $rsUuid . "'")->fetch_assoc();
    if (!is_array($rsFound)) {
        return [];
    }
    return $rsFound;
}

/**
 * 📁 The names of one code's files.
 *
 * @return array<int, string>
 */
function rsFiles(string $rsUuid): array
{
    clearstatcache();
    return array_map('basename', (array) glob($GLOBALS['rsQr'] . $rsUuid . '.*'));
}

/**
 * 📸 Every code, dynamic code and file, as one text.
 */
function rsPicture(): string
{
    clearstatcache();
    $rsText = '';
    foreach (['tblQRCodes' => 'qrID', 'tblQRRedirects' => 'redirectID'] as $rsTable => $rsColumn) {
        $rsText .= json_encode($GLOBALS['rsDb']->query('SELECT * FROM `' . $rsTable . '` ORDER BY `' . $rsColumn . '`')->fetch_all(MYSQLI_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE);
    }
    foreach ((array) glob($GLOBALS['rsQr'] . '*') as $rsFile) {
        $rsText .= basename((string) $rsFile) . hash_file('sha256', (string) $rsFile);
    }
    return $rsText;
}

/**
 * ✨ A code made with no account, long ago, as a program before this work left
 *    it: readable, with no rule and no date. Its phrase is in its content and
 *    in its frame.
 *
 * @return array{uuid: string, phrase: string, bytes: string, payload: string, options: string, updated: string}
 */
function rsOld(int $rsDaysAgo = 40): array
{
    $rsPhrase = 'rsphrase' . bin2hex(random_bytes(6));
    // 📌 Made as if encryption were off, whatever the switch says now.
    $rsOn = (contentStoreEncryptNew() === true);
    if ($rsOn) {
        rsSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '0');
    }
    $rsMade   = generateQRCode('url', ['url' => 'https://example.com/' . $rsPhrase], buildCustomizationFromRequest(['format' => 'png', 'frame_style' => 'banner-bottom', 'frame_label' => 'L ' . $rsPhrase]));
    $rsUuid   = (string) $rsMade['uuid'];
    if ($rsOn) {
        rsSetting(CUERCODE_SETTING_CONTENT_ENCRYPT, '1');
    }
    rsSet($rsUuid, '`createdAt` = DATE_SUB(NOW(), INTERVAL ' . $rsDaysAgo . ' DAY), `updatedAt` = DATE_SUB(NOW(), INTERVAL ' . ($rsDaysAgo - 1) . ' DAY), `keepRule` = NULL, `keepUntil` = NULL');
    $rsNow = rsRow($rsUuid);
    return [
        'uuid'    => $rsUuid,
        'phrase'  => $rsPhrase,
        'bytes'   => (string) file_get_contents($GLOBALS['rsUploads'] . $rsNow['qrFilePath']),
        'payload' => (string) $rsNow['qrPayload'],
        'options' => (string) $rsNow['qrOptions'],
        'updated' => (string) $rsNow['updatedAt'],
    ];
}

/**
 * ✏️ Change columns of one code directly.
 */
function rsSet(string $rsUuid, string $rsSql): void
{
    $GLOBALS['rsDb']->query('UPDATE `tblQRCodes` SET ' . $rsSql . " WHERE `qrUUID` = '" . $rsUuid . "'");
}

/**
 * 🎚️ Save (or with null, remove) a setting directly.
 */
function rsSetting(string $rsKey, ?string $rsValue): void
{
    $GLOBALS['rsDb']->query("DELETE FROM `tblSettings` WHERE `settingKey` = '" . $rsKey . "'");
    if ($rsValue !== null) {
        $GLOBALS['rsDb']->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('" . $rsKey . "', '" . $rsValue . "', 'string')");
    }
}

/**
 * ✅ Is this older code encrypted with the key, whole, and as it was?
 *
 * @param array<string, string> $rsOldCode From rsOld()
 */
function rsIsSealed(array $rsOldCode, string $rsName, string $rsKey): bool
{
    $rsNow = rsRow($rsOldCode['uuid']);
    if ($rsNow === [] || $rsNow['contentKeyID'] !== $rsName || $rsNow['qrPayload'] !== '' || $rsNow['qrOptions'] !== '{}'
        || $rsNow['qrInputData'] !== null || $rsNow['qrFrameLabel'] !== null || $rsNow['updatedAt'] !== $rsOldCode['updated']
    ) {
        return false;
    }
    $rsOpen  = contentStoreOpenRow($rsNow, [$rsName => $rsKey]);
    $rsNames = rsFiles($rsOldCode['uuid']);
    return $rsOpen['qrPayload'] === $rsOldCode['payload'] && $rsOpen['qrOptions'] === $rsOldCode['options']
        && count($rsNames) === 1 && 'qrcodes/' . $rsNames[0] === $rsNow['qrFilePath'] && str_ends_with($rsNames[0], '.sealed')
        && contentStorePictureFileKey($GLOBALS['rsQr'] . $rsNames[0]) === $rsName
        && contentStoreReadPicture($GLOBALS['rsQr'] . $rsNames[0], $rsOldCode['uuid'], [$rsName => $rsKey]) === $rsOldCode['bytes'];
}

/**
 * 🏃 Start the job in its own PHP with the given keys.
 *
 * @param array<string, string> $rsKeys
 * @return array{process: resource, pipes: array<int, resource>}
 */
function rsStart(array $rsKeys, string $rsCopy = 'live', int $rsLimit = 200, string $rsFirst = ''): array
{
    $rsCode = '';
    foreach ($GLOBALS['rsConstants'] as $rsName => $rsValue) {
        $rsCode .= 'define(' . var_export($rsName, true) . ', ' . var_export($rsValue, true) . ');';
    }
    $rsCode .= 'define("CUERCODE_CONTENT_KEYS", ' . var_export($rsKeys, true) . ');'
        . 'require ' . var_export(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';'
        . 'require_once CUERCODE_FUNCTIONS_DIR . "fn_content_reseal.php";' . $rsFirst
        . 'echo "RESULT", json_encode(contentResealRun(null, ' . $rsLimit . '));';
    $rsPipes   = [];
    $rsProcess = proc_open([PHP_BINARY, '-r', $rsCode], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rsPipes, null, array_merge(getenv(), ['CUERCODE_DEV_SITE_COPY' => $rsCopy]));
    return ['process' => $rsProcess, 'pipes' => $rsPipes];
}

/**
 * 🏁 Wait for it, and give its answer.
 *
 * @param array{process: resource, pipes: array<int, resource>} $rsStarted
 * @return array<string, mixed>
 */
function rsFinish(array $rsStarted): array
{
    $rsOutput = (string) stream_get_contents($rsStarted['pipes'][1]);
    fclose($rsStarted['pipes'][1]);
    proc_close($rsStarted['process']);
    $rsParts  = explode('RESULT', $rsOutput);
    $rsAnswer = json_decode((string) end($rsParts), true);
    if (!is_array($rsAnswer)) {
        return ['ok' => false, 'skipped' => 'crashed', 'output' => $rsOutput];
    }
    return $rsAnswer;
}

/**
 * ⏳ Wait until the job is held up by a locked record (or 10 seconds).
 */
function rsWaitForLock(): bool
{
    $rsUntil = microtime(true) + 10;
    do {
        $rsWaiting = $GLOBALS['rsOther']->query("SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `DB` = '" . DB_NAME . "' AND `INFO` LIKE '%FROM `tblQRCodes`%FOR UPDATE%' AND `INFO` NOT LIKE '%PROCESSLIST%'")->fetch_row();
        if ((int) $rsWaiting[0] > 0) {
            return true;
        }
        usleep(50000);
    } while (microtime(true) < $rsUntil);
    return false;
}

/**
 * 🖥️ A web server holding the given content keys.
 *
 * @param array<string, string> $rsKeys
 * @return array{server: mixed, address: string, log: string}
 */
function rsServer(array $rsKeys): array
{
    $rsSocket  = stream_socket_server('tcp://127.0.0.1:0');
    $rsAddress = (string) stream_socket_get_name($rsSocket, false);
    fclose($rsSocket);
    $rsLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-reseal-');
    $rsServer = itWebServerStart(['-S', $rsAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $rsLog, array_merge(getenv(), [
        'CUERCODE_IT_HC_DB'          => DB_NAME,
        'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY,
        'CUERCODE_IT_CONTENT_KEYS'   => (string) json_encode($rsKeys),
        'CUERCODE_IT_UPLOADS_DIR'    => CUERCODE_UPLOADS_DIR,
        'CUERCODE_DEV_SITE_COPY'     => 'live',
        'PHP_CLI_SERVER_WORKERS'     => '4',
    ]));
    if ($rsServer === null) {
        fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
        exit(1);
    }
    $rsDeadline = microtime(true) + 20;
    while (!itWebServerAnswers($rsAddress) && microtime(true) < $rsDeadline) {
        usleep(50000);
    }
    return ['server' => $rsServer, 'address' => $rsAddress, 'log' => $rsLog];
}

/**
 * 🌐 One request to the API, with the member's key.
 *
 * @param array<string, mixed>|null $rsBody
 * @return array{status: int, body: string, json: array<string, mixed>}
 */
function rsCall(string $rsAddress, string $rsMethod, string $rsRoute, ?array $rsBody = null): array
{
    $rsHandle = curl_init('http://' . $rsAddress . '/api/v1/' . $rsRoute);
    curl_setopt_array($rsHandle, [
        CURLOPT_CUSTOMREQUEST  => $rsMethod,
        CURLOPT_HTTPHEADER     => ['X-API-Key: ' . $GLOBALS['rsRaw'], 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY          => '',
        CURLOPT_TIMEOUT        => 60,
    ]);
    if ($rsBody !== null) {
        curl_setopt($rsHandle, CURLOPT_POSTFIELDS, (string) json_encode($rsBody));
    }
    $rsText = (string) curl_exec($rsHandle);
    $rsJson = json_decode($rsText, true);
    if (!is_array($rsJson)) {
        $rsJson = [];
    }
    return ['status' => (int) curl_getinfo($rsHandle, CURLINFO_RESPONSE_CODE), 'body' => $rsText, 'json' => $rsJson];
}

/**
 * 👤 An account ("deleted" gives one erased by an earlier program).
 */
function rsUser(string $rsEmail, string $rsStatus = 'active'): int
{
    $rsErased = 'NULL';
    if ($rsStatus === 'deleted') {
        $rsErased = 'NOW()';
    }
    $GLOBALS['rsDb']->query("INSERT INTO `tblUsers` (`email`, `status`, `emailVerifiedAt`, `erasedAt`) VALUES ('" . $rsEmail . "', '" . $rsStatus . "', NOW(), " . $rsErased . ')');
    return (int) $GLOBALS['rsDb']->insert_id;
}

/**
 * 🔗 A dynamic code with a readable style.
 */
function rsDynamic(int $rsOwner, string $rsPhrase, ?int $rsQrId = null, bool $rsErased = false): string
{
    $rsUuid  = generateUUIDv4();
    $rsShort = 'rs' . bin2hex(random_bytes(4));
    $rsStyle = (string) json_encode(['frame_label' => $rsPhrase, 'logo_data' => str_repeat('é✓', 5000)], JSON_UNESCAPED_UNICODE);
    $rsStmt  = $GLOBALS['rsDb']->prepare("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `styleJSON`, `qrID`, `updatedAt`) VALUES (?, ?, 'active', ?, 'https://example.com/dyn', 1, ?, ?, '2026-01-02 03:04:05')");
    $rsStmt->bind_param('ssisi', $rsUuid, $rsShort, $rsOwner, $rsStyle, $rsQrId);
    $rsStmt->execute();
    if ($rsErased) {
        $GLOBALS['rsDb']->query("UPDATE `tblQRRedirects` SET `ownerErasedAt` = NOW(), `updatedAt` = `updatedAt` WHERE `redirectUUID` = '" . $rsUuid . "'");
    }
    return $rsUuid;
}

/**
 * 🔎 Everything stored, as raw text: every table and every file.
 */
function rsEverything(): string
{
    $rsText = '';
    foreach ($GLOBALS['rsDb']->query('SHOW TABLES')->fetch_all() as $rsTable) {
        foreach ($GLOBALS['rsDb']->query('SELECT * FROM `' . $rsTable[0] . '`')->fetch_all() as $rsLine) {
            $rsText .= implode("\t", array_map('strval', $rsLine)) . "\n";
        }
    }
    foreach ((array) glob($GLOBALS['rsQr'] . '*') as $rsFile) {
        $rsText .= file_get_contents((string) $rsFile);
    }
    return $rsText;
}

$rsOne    = ['main' => $rsKeyOne];
$rsSwitch = CUERCODE_SETTING_CONTENT_ENCRYPT;

// ------------------------------------------------------------------------
echo 'A. When nothing may be changed' . PHP_EOL;
rsCheck(contentResealRun()['skipped'] === 'upgrade', 'before upgrade 0047 the job does nothing');
$rsUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
rsCheck(($rsUpgrade['status'] ?? '') === 'ok', 'the upgrades apply');
foreach (['contentStoreReady', 'qrSiteCopyColumnReady', 'qrMadeByColumnReady', 'siteCopyRowsReady'] as $rsAskAgain) {
    $rsAskAgain(true);
}

$rsMember = rsUser('member@example.test');
$rsGone   = rsUser('gone@example.test', 'deleted');
$rsDb->query("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`) VALUES ('" . str_repeat('a', 64) . "', 'cuercode_gon', " . $rsGone . ')');
$rsGoneKey = (int) $rsDb->insert_id;

// 📋 One of each kind of older code.
$rsAnon    = rsOld();
$rsRecent  = rsOld(10);
$rsSaved   = rsOld();
rsSet($rsSaved['uuid'], '`userID` = ' . $rsMember . ", `qrLabel` = 'My name for it', `qrInputData` = '{\"a\":\"" . $rsSaved['phrase'] . "\"}', `qrFrameLabel` = '" . $rsSaved['phrase'] . "', `updatedAt` = `updatedAt`");
$rsMade    = rsOld();
rsSet($rsMade['uuid'], '`madeByUserID` = ' . $rsMember . ', `updatedAt` = `updatedAt`');
$rsNoPath  = rsOld();
rsSet($rsNoPath['uuid'], '`qrFilePath` = NULL, `updatedAt` = `updatedAt`');
$rsLost    = rsOld();
unlink($rsUploads . rsRow($rsLost['uuid'])['qrFilePath']);
$rsPic     = rsOld();
rsSet($rsPic['uuid'], "`qrTypeID` = (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url'), `keepRule` = 'dynamic', `updatedAt` = `updatedAt`");
$rsDynPhrase  = 'rsphrase' . bin2hex(random_bytes(6));
$rsDyn        = rsDynamic($rsMember, $rsDynPhrase, (int) rsRow($rsPic['uuid'])['qrID']);
$rsStyleText  = (string) $rsDb->query("SELECT `styleJSON` FROM `tblQRRedirects` WHERE `redirectUUID` = '" . $rsDyn . "'")->fetch_row()[0];
$rsDynGone    = rsDynamic($rsGone, 'rsphrase-of-the-erased', null, true);
$rsDeleted    = rsOld();
rsSet($rsDeleted['uuid'], '`userID` = ' . $rsMember . ', `deletedAt` = NOW()');
$rsErasedOne  = rsOld();
rsSet($rsErasedOne['uuid'], '`madeByUserID` = ' . $rsGone);
$rsErasedTwo  = rsOld();
rsSet($rsErasedTwo['uuid'], '`apiKeyID` = ' . $rsGoneKey);
$rsErasedPic  = rsOld();
rsDynamic($rsGone, 'rsphrase-of-the-erased-too', (int) rsRow($rsErasedPic['uuid'])['qrID'], true);
$rsTakenOver  = rsOld();
rsSet($rsTakenOver['uuid'], '`userID` = ' . $rsMember . ', `madeByUserID` = ' . $rsGone . ', `updatedAt` = `updatedAt`');
$rsAlpha      = rsOld();
rsSet($rsAlpha['uuid'], "`siteCopy` = 'alpha', `updatedAt` = `updatedAt`");
$rsYoung      = generateQRCode('url', ['url' => 'https://example.com/young'], buildCustomizationFromRequest(['format' => 'png']));

$rsBefore = rsPicture();
$rsRun    = contentResealRun();
rsCheck($rsRun['skipped'] === 'off' && rsPicture() === $rsBefore, 'the switch is off: nothing changes');
rsCheck(contentResealCopies()[0]['current'] === 'main' && contentResealCopies()[0]['held'] === ['main' => 'unchecked'], 'but the copy has said which key it holds');
rsCheck((int) $rsDb->query('SELECT COUNT(*) FROM `tblContentKeys`')->fetch_row()[0] === 0, 'and recorded no check phrase');
$rsDb->query('RENAME TABLE `tblSettings` TO `tblSettingsAside`');
$rsRun = contentResealRun();
$rsDb->query('RENAME TABLE `tblSettingsAside` TO `tblSettings`');
rsCheck($rsRun['skipped'] === 'switch' && rsPicture() === $rsBefore, 'the switch cannot be read: nothing changes');

rsSetting($rsSwitch, '1');
$rsRun = rsFinish(rsStart([]));
rsCheck($rsRun['skipped'] === 'key' && rsPicture() === $rsBefore, 'no key: nothing changes');
$rsRun = rsFinish(rsStart(['new' => 'REPLACE_ME', 'main' => $rsKeyOne]));
rsCheck($rsRun['skipped'] === 'key' && rsPicture() === $rsBefore, 'a mistyped first key: nothing changes');
$rsRun = rsFinish(rsStart($rsOne, 'live', 200, 'getDB()->query("SET timestamp = ' . (time() + 7200) . '");'));
rsCheck($rsRun['skipped'] === 'clock' && rsPicture() === $rsBefore, 'the database\'s clock two hours ahead: nothing changes');
$rsRun = rsFinish(rsStart($rsOne, 'live', 200, 'getDB()->query("SET timestamp = ' . (time() - 86400) . '");'));
rsCheck($rsRun['skipped'] === 'clock' && rsPicture() === $rsBefore, 'nor a day behind');
rsCheck(contentResealRun('unknown')['skipped'] === 'copy_unknown' && rsPicture() === $rsBefore, 'a copy that cannot tell which it is does nothing');
rename(rtrim($rsQr, DIRECTORY_SEPARATOR), rtrim($rsQr, DIRECTORY_SEPARATOR) . '.aside');
$rsRun = rsFinish(rsStart($rsOne));
rename(rtrim($rsQr, DIRECTORY_SEPARATOR) . '.aside', rtrim($rsQr, DIRECTORY_SEPARATOR));
rsCheck($rsRun['skipped'] === 'folder' && rsPicture() === $rsBefore, 'the picture folder is out of reach: nothing changes');

// 🧪 Alpha first: a different current key stops everybody; then only its own.
$rsRun = rsFinish(rsStart(['other' => $rsKeyTwo, 'main' => $rsKeyOne], 'alpha'));
rsCheck($rsRun['skipped'] === 'copies' && rsPicture() === $rsBefore, 'a test copy that writes with another key than live: nothing changes there');
$rsRun = rsFinish(rsStart($rsOne));
rsCheck($rsRun['skipped'] === 'copies' && str_contains($rsRun['why'], 'alpha') && rsPicture() === $rsBefore, 'nor on live, which names that copy');
$rsRun = rsFinish(rsStart(['main' => $rsKeyWrong], 'alpha'));
rsCheck($rsRun['skipped'] === 'key' && rsPicture() === $rsBefore, 'a different key under the same name: nothing changes');
$rsRun = rsFinish(rsStart($rsOne));
rsCheck($rsRun['skipped'] === 'copies' && rsPicture() === $rsBefore, 'nor on live while the test copy says so');
$rsRun = rsFinish(rsStart($rsOne, 'alpha'));
rsCheck($rsRun['skipped'] === '' && $rsRun['codes'] === 1 && $rsRun['dated'] === 1 && $rsRun['cleared'] === 0 && $rsRun['styles'] === 0 && rsIsSealed($rsAlpha, 'main', $rsKeyOne), 'with the right key a test copy encrypts its own code only ' . json_encode($rsRun));
rsCheck(rsRow($rsAnon['uuid'])['qrPayload'] === $rsAnon['payload'] && rsRow($rsAnon['uuid'])['keepUntil'] === null, 'and leaves live\'s');

// ------------------------------------------------------------------------
echo 'B. Encrypting what is there' . PHP_EOL;
// 🩹 What must be left alone.
$rsOdd = ['empty' => rsOld(), 'half' => rsOld(), 'foreign' => rsOld(), 'shared' => rsOld(), 'sharer' => rsOld(), 'style' => rsOld()];
file_put_contents($rsUploads . rsRow($rsOdd['empty']['uuid'])['qrFilePath'], '');
rsSet($rsOdd['half']['uuid'], "`contentSealed` = 'x'");
rsSet($rsOdd['foreign']['uuid'], "`qrFilePath` = 'qrcodes/../qrcodes/x.png'");
rsSet($rsOdd['sharer']['uuid'], "`qrFilePath` = '" . rsRow($rsOdd['shared']['uuid'])['qrFilePath'] . "'");
rsSet($rsOdd['style']['uuid'], "`qrOptions` = '7'");
$rsOddBefore = [];
foreach ($rsOdd as $rsWhat => $rsOddOne) {
    // 📌 Dated, so that only the encrypting could change them.
    rsSet($rsOddOne['uuid'], "`keepRule` = 'account'");
    $rsOddBefore[$rsWhat] = [rsRow($rsOddOne['uuid']), rsFiles($rsOddOne['uuid'])];
}

$rsRun = rsFinish(rsStart($rsOne, 'live', 2));
rsCheck($rsRun['ok'] && $rsRun['skipped'] === '' && $rsRun['left'] > 2, 'stopped part-way: some are done, others wait ' . json_encode($rsRun));
$rsRounds = 0;
do {
    $rsRun = rsFinish(rsStart($rsOne, 'live', 5));
    $rsRounds++;
} while ($rsRun['ok'] && $rsRun['codes'] + $rsRun['cleared'] + $rsRun['styles'] + $rsRun['dated'] > 0 && $rsRounds < 40);
for ($rsAgain = 0; $rsAgain < 3; $rsAgain++) {
    $rsRun = rsFinish(rsStart($rsOne));
}
rsCheck($rsRun['ok'] && $rsRun['codes'] === 0, 'started again until nothing is left to do ' . json_encode($rsRun));
foreach (['anon' => $rsAnon, 'recent' => $rsRecent, 'saved' => $rsSaved, 'made by an account' => $rsMade, 'with no path' => $rsNoPath, 'a dynamic picture' => $rsPic, 'saved by a member, made by an erased one' => $rsTakenOver] as $rsWhat => $rsOldCode) {
    rsCheck(rsIsSealed($rsOldCode, 'main', $rsKeyOne), 'encrypted, and opens to exactly what it was: ' . $rsWhat);
}
rsCheck(rsRow($rsSaved['uuid'])['qrLabel'] === 'My name for it', 'the member\'s name for a code stays');
rsCheck(contentStoreOpenRow(rsRow($rsLost['uuid']))['qrPayload'] === $rsLost['payload'] && rsRow($rsLost['uuid'])['qrFilePath'] !== null, 'a code whose picture file is missing: its contents are encrypted, its path stays');
foreach ($rsOdd as $rsWhat => $rsOddOne) {
    rsCheck([rsRow($rsOddOne['uuid']), rsFiles($rsOddOne['uuid'])] === $rsOddBefore[$rsWhat], 'left exactly as it was: ' . $rsWhat);
}
rsCheck($rsRun['stuck'] === 5, 'and counted (the half-encrypted one is on the admin page)');
rsCheck(rsRow((string) $rsYoung['uuid'])['contentKeyID'] === null, 'a code made a moment ago waits');

foreach (['deleted earlier' => $rsDeleted, 'made by an erased account' => $rsErasedOne, 'made with its key' => $rsErasedTwo, 'its dynamic picture' => $rsErasedPic] as $rsWhat => $rsOldCode) {
    $rsNow = rsRow($rsOldCode['uuid']);
    rsCheck($rsNow['deletedAt'] !== null && $rsNow['qrPayload'] === '' && $rsNow['qrOptions'] === '{}' && $rsNow['contentSealed'] === null && $rsNow['qrFilePath'] === null && rsFiles($rsOldCode['uuid']) === [], 'cleared, not encrypted: ' . $rsWhat);
}
$rsStyleNow = $rsDb->query("SELECT `styleJSON`, `updatedAt` FROM `tblQRRedirects` WHERE `redirectUUID` = '" . $rsDyn . "'")->fetch_row();
rsCheck(str_starts_with((string) $rsStyleNow[0], 'cs1:main:') && contentStoreOpenStyle((string) $rsStyleNow[0], $rsDyn) === $rsStyleText && $rsStyleNow[1] === '2026-01-02 03:04:05', 'a dynamic code\'s style is encrypted, opens to what it was, and its date stays');
rsCheck($rsDb->query("SELECT `styleJSON` FROM `tblQRRedirects` WHERE `redirectUUID` = '" . $rsDynGone . "'")->fetch_row()[0] === null, 'an erased owner\'s style is removed');

$rsAll = rsEverything();
foreach ([$rsAnon, $rsSaved, $rsMade, $rsPic, $rsLost, $rsDeleted, $rsErasedOne, $rsErasedTwo] as $rsOldCode) {
    rsCheck(!str_contains($rsAll, $rsOldCode['phrase']) && !str_contains($rsAll, substr($rsOldCode['bytes'], 100, 60)), 'its phrase and picture are readable in no table and no file');
}
rsCheck(!str_contains($rsAll, $rsDynPhrase) && !str_contains($rsAll, 'of-the-erased'), 'nor are the styles\'');

$rsStatus = contentResealStatus();
rsCheck($rsStatus['damaged'] === 1 && $rsStatus['toClear'] === 0 && $rsStatus['styles'] === 0 && $rsStatus['undated'] === 0, 'the admin page counts what is left');
rsCheck(contentResealPrivacyFacts()['allEncrypted'] === false, 'the privacy page does not claim everything is encrypted while something is not');
foreach ($rsOdd as $rsOddOne) {
    $rsDb->query("DELETE FROM `tblQRCodes` WHERE `qrUUID` = '" . $rsOddOne['uuid'] . "'");
    array_map('unlink', (array) glob($rsQr . $rsOddOne['uuid'] . '.*'));
}
rsSet((string) $rsYoung['uuid'], '`createdAt` = DATE_SUB(NOW(), INTERVAL 1 HOUR)');
$rsDb->query("DELETE FROM `tblHumanCheckState` WHERE `stateKey` = 'job:content_files'");
rsFinish(rsStart($rsOne));
$rsBefore = rsPicture();
$rsRun    = rsFinish(rsStart($rsOne));
$rsStatus = contentResealStatus();
rsCheck($rsRun['left'] === 0 && $rsRun['stuck'] === 0 && $rsStatus['lastRun']['value'] === 'done' && $rsStatus['plain'] === 0 && $rsStatus['files']['plain'] === 0 && rsPicture() === $rsBefore, 'then: finished, 0 readable, and another run changes nothing');
rsCheck(contentResealPrivacyFacts()['allEncrypted'] === true, 'and the privacy page may say so');

// 🖼️ A readable picture put back from a backup, beside an encrypted record.
file_put_contents($rsQr . $rsAnon['uuid'] . '.png', $rsAnon['bytes']);
array_map('unlink', (array) glob($rsQr . $rsAnon['uuid'] . '.*.sealed'));
rsSet($rsAnon['uuid'], "`qrFilePath` = 'qrcodes/" . $rsAnon['uuid'] . ".png', `updatedAt` = `updatedAt`");
$rsDb->query("DELETE FROM `tblHumanCheckState` WHERE `stateKey` = 'job:content_files'");
$rsRun = rsFinish(rsStart($rsOne));
rsCheck($rsRun['codes'] === 1 && rsIsSealed($rsAnon, 'main', $rsKeyOne), 'a readable picture beside an encrypted record is found and encrypted');

// ------------------------------------------------------------------------
echo 'C. A last day for old codes with no known maker' . PHP_EOL;
$rsLeft = static function (string $rsUuid): ?int {
    $rsFound = $GLOBALS['rsDb']->query("SELECT TIMESTAMPDIFF(HOUR, NOW(), `keepUntil`) FROM `tblQRCodes` WHERE `qrUUID` = '" . $rsUuid . "'")->fetch_row()[0];
    if ($rsFound === null) {
        return null;
    }
    return (int) $rsFound;
};
rsCheck(in_array($rsLeft($rsAnon['uuid']), [166, 167, 168], true) && rsRow($rsAnon['uuid'])['keepRule'] === 'anonymous', 'made 40 days ago: 7 days from now, not at once');
rsCheck(in_array($rsLeft($rsRecent['uuid']), [478, 479, 480], true), 'made 10 days ago: 30 days after it was made');
rsCheck($rsLeft($rsSaved['uuid']) === null && $rsLeft($rsMade['uuid']) === null && $rsLeft($rsPic['uuid']) === null, 'saved, made by an account, or a dynamic picture: no date');
rsSetting('code_keep_anonymous_days', '15');
$rsRun = codeRetentionRun();
rsCheck($rsRun['ok'] && $rsRun['deleted'] === 0 && in_array($rsLeft($rsAnon['uuid']), [166, 167, 168], true), 'a shorter time does not cut the 7 days ' . json_encode($rsRun));
rsCheck($rsLeft($rsRecent['uuid']) >= 166 && $rsLeft($rsRecent['uuid']) <= 168, 'nor bring another old code nearer than that');
$rsFresh = generateQRCode('url', ['url' => 'https://example.com/fresh'], buildCustomizationFromRequest(['format' => 'png']));
rsSet((string) $rsFresh['uuid'], '`createdAt` = DATE_ADD(NOW(), INTERVAL 1 MINUTE), `keepUntil` = DATE_ADD(NOW(), INTERVAL 30 DAY)');
rsSetting('code_keep_anonymous_days', '2');
codeRetentionRun();
rsCheck($rsLeft((string) $rsFresh['uuid']) <= 48, 'a code made after that is brought forward as before');
$rsDb->query("DELETE FROM `tblQRCodes` WHERE `qrUUID` = '" . $rsFresh['uuid'] . "'");
$rsUndated = rsOld();
rsSetting('code_keep_anonymous_days', 'soon');
rsFinish(rsStart($rsOne));
rsCheck(rsRow($rsUndated['uuid'])['keepUntil'] === null && rsIsSealed($rsUndated, 'main', $rsKeyOne), 'a time that makes no sense gives no date');
rsSetting('code_keep_anonymous_days', null);

// ------------------------------------------------------------------------
echo 'D. At the same moment' . PHP_EOL;
$rsOther = rsConnect($rsDbName);
$rsRace  = static function (callable $rsMeanwhile) use ($rsDb, $rsOne): array {
    $rsOldCode = rsOld();
    // 📌 Dated already, so the job's first lock on it is the switch itself.
    rsSet($rsOldCode['uuid'], "`keepRule` = 'account', `updatedAt` = `updatedAt`");
    $rsDb->begin_transaction();
    $rsDb->query("SELECT 1 FROM `tblQRCodes` WHERE `qrUUID` = '" . $rsOldCode['uuid'] . "' FOR UPDATE")->free();
    $rsJob  = rsStart($rsOne);
    $rsHeld = rsWaitForLock() && count(rsFiles($rsOldCode['uuid'])) === 2;
    $rsMeanwhile($rsOldCode);
    $rsDb->commit();
    return ['code' => $rsOldCode, 'held' => $rsHeld, 'run' => rsFinish($rsJob)];
};
$rsDone = $rsRace(static function (array $rsOldCode): void {
    rsSet($rsOldCode['uuid'], "`qrOptions` = '{\"size\":999}'");
});
$rsNow = rsRow($rsDone['code']['uuid']);
rsCheck($rsDone['held'] && $rsDone['run']['ok'] && $rsDone['run']['codes'] === 0 && $rsNow['qrOptions'] === '{"size":999}' && $rsNow['contentSealed'] === null && rsFiles($rsDone['code']['uuid']) === [basename((string) $rsNow['qrFilePath'])], 'its style changed meanwhile: the change is kept, and the spare file is gone');
$rsDone = $rsRace(static function (array $rsOldCode): void {
    file_put_contents($GLOBALS['rsUploads'] . rsRow($rsOldCode['uuid'])['qrFilePath'], 'another picture');
});
$rsNow = rsRow($rsDone['code']['uuid']);
rsCheck($rsDone['held'] && $rsNow['contentSealed'] === null && file_get_contents($rsUploads . $rsNow['qrFilePath']) === 'another picture' && count(rsFiles($rsDone['code']['uuid'])) === 1, 'its picture was written over meanwhile: the new picture is kept');
$rsDone = $rsRace(static function (array $rsOldCode): void {
    rsSet($rsOldCode['uuid'], "`deletedAt` = NOW(), `qrPayload` = '', `qrOptions` = '{}'");
});
$rsNow = rsRow($rsDone['code']['uuid']);
rsCheck($rsDone['held'] && $rsNow['deletedAt'] !== null && $rsNow['contentSealed'] === null && count(rsFiles($rsDone['code']['uuid'])) === 1, 'it was deleted meanwhile: it stays deleted');
$rsDone = $rsRace(static function (array $rsOldCode): void {
    $GLOBALS['rsDb']->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'nothing-changes'");
});
rsCheck($rsDone['held'] && $rsDone['run']['codes'] === 1 && rsIsSealed($rsDone['code'], 'main', $rsKeyOne), 'nothing changed: it is encrypted once the lock is free');
$rsDone = $rsRace(static function (array $rsOldCode): void {
    $rsList = $GLOBALS['rsOther']->query("SELECT `ID` FROM `information_schema`.`PROCESSLIST` WHERE `DB` = '" . DB_NAME . "' AND `INFO` LIKE '%FOR UPDATE%' AND `INFO` NOT LIKE '%PROCESSLIST%'")->fetch_all();
    foreach ($rsList as $rsLine) {
        $GLOBALS['rsOther']->query('KILL ' . (int) $rsLine[0]);
    }
});
$rsNow = rsRow($rsDone['code']['uuid']);
rsCheck($rsDone['held'] && $rsDone['run']['ok'] === false && $rsNow['qrPayload'] === $rsDone['code']['payload'] && $rsNow['contentSealed'] === null && file_get_contents($rsUploads . $rsNow['qrFilePath']) === $rsDone['code']['bytes'] && count(rsFiles($rsDone['code']['uuid'])) === 1, 'the database connection was lost: the code is as it was, and the spare file is gone');
rsFinish(rsStart($rsOne));
rsCheck(rsIsSealed($rsDone['code'], 'main', $rsKeyOne), 'and the next run encrypts it');

// 💥 The job is killed again and again.
$rsMany = [];
for ($rsAt = 0; $rsAt < 40; $rsAt++) {
    $rsMany[] = rsOld();
}
$rsKilled = 0;
for ($rsAt = 0; $rsAt < 8; $rsAt++) {
    $rsSealedBefore = count((array) glob($rsQr . '*.sealed'));
    $rsJob          = rsStart($rsOne);
    // 📌 Killed as soon as it has begun to write.
    do {
        $rsRunning = proc_get_status($rsJob['process'])['running'];
        clearstatcache();
    } while ($rsRunning && count((array) glob($rsQr . '*.sealed')) === $rsSealedBefore);
    if ($rsRunning) {
        usleep($rsAt * 700);
        proc_terminate($rsJob['process'], 9);
        $rsKilled++;
    }
    fclose($rsJob['pipes'][1]);
    proc_close($rsJob['process']);
}
$rsWhole = 0;
$rsDoneAlready = 0;
foreach ($rsMany as $rsOldCode) {
    $rsNow  = rsRow($rsOldCode['uuid']);
    $rsOpen = contentStoreOpenRow($rsNow);
    if ($rsOpen['qrPayload'] === $rsOldCode['payload'] && $rsOpen['qrOptions'] === $rsOldCode['options']
        && contentStoreReadPicture($rsUploads . $rsNow['qrFilePath'], $rsOldCode['uuid']) === $rsOldCode['bytes']
    ) {
        $rsWhole++;
    }
    if ($rsNow['contentSealed'] !== null) {
        $rsDoneAlready++;
    }
}
rsCheck($rsKilled > 3 && $rsDoneAlready < 40 && $rsWhole === 40, 'killed ' . $rsKilled . ' times (' . $rsDoneAlready . ' of 40 done by then): every code opens, with its picture');
rsFinish(rsStart($rsOne));
$rsGood = 0;
foreach ($rsMany as $rsOldCode) {
    if (contentStorePictureIsSealed((string) rsRow($rsOldCode['uuid'])['qrFilePath']) && contentStoreReadPicture($rsUploads . rsRow($rsOldCode['uuid'])['qrFilePath'], $rsOldCode['uuid']) === $rsOldCode['bytes']) {
        $rsGood++;
    }
}
rsCheck($rsGood === 40, 'and the next run finishes them');
foreach ((array) glob($rsQr . '*') as $rsFile) {
    touch((string) $rsFile, time() - 3 * 86400);
}
codeRetentionSweepStrayFiles('live');
$rsSpare = 0;
foreach ($rsMany as $rsOldCode) {
    $rsSpare += count(rsFiles($rsOldCode['uuid'])) - 1;
}
rsCheck($rsSpare === 0 && contentResealCountFiles(5)['plain'] <= 2, 'the daily tidy-up removes what the killed runs left behind');

// ------------------------------------------------------------------------
echo 'E. Changing the key while the site is in use' . PHP_EOL;
$rsDb->query("DELETE FROM `tblQRCodes` WHERE `contentKeyID` IS NULL AND `deletedAt` IS NULL");
$rsRaw    = 'cuercode_' . bin2hex(random_bytes(20));
$rsPrefix = substr($rsRaw, 0, 12);
$rsHashed = hashAPIKey($rsRaw);
$rsScopes = '["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write"]';
$rsStmt   = $rsDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 5000, 50000)');
$rsStmt->bind_param('ssis', $rsHashed, $rsPrefix, $rsMember, $rsScopes);
$rsStmt->execute();
$rsDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.saved_codes', -1)");

$rsBoth  = ['main' => $rsKeyOne, 'second' => $rsKeyTwo];
$rsTurn  = ['second' => $rsKeyTwo, 'main' => $rsKeyOne];
$rsAdded = rsFinish(rsStart($rsBoth));
rsCheck($rsAdded['codes'] === 0, 'step 1, the new key is added second: nothing moves');
rsCheck(contentResealCopies()[0]['held'] === ['main' => 'same', 'second' => 'same'], 'and live has recorded its check phrase');
rsFinish(rsStart(['main' => $rsKeyOne, 'second' => $rsKeyWrong], 'alpha'));
$rsHeld = [];
foreach (contentResealCopies() as $rsSaid) {
    $rsHeld[$rsSaid['copy']] = $rsSaid['held'];
}
rsCheck($rsHeld['alpha']['second'] === 'other', 'a test copy with a mistyped new key shows as different, before anyone writes with it');
rsFinish(rsStart($rsBoth, 'alpha'));
$rsBefore = rsPicture();
$rsRun    = rsFinish(rsStart($rsTurn));
rsCheck($rsRun['skipped'] === 'copies' && rsPicture() === $rsBefore, 'step 2, first on live only: nothing moves until the test copy follows');
$rsTurned = rsFinish(rsStart($rsTurn, 'alpha', 1));

$rsWeb   = rsServer($rsTurn);
$rsMine  = [];
for ($rsAt = 0; $rsAt < 6; $rsAt++) {
    $rsMadeNow = rsCall($rsWeb['address'], 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/key' . $rsAt]]);
    $rsUuid    = (string) $rsMadeNow['json']['data']['uuid'];
    rsCall($rsWeb['address'], 'POST', 'save', ['uuid' => $rsUuid]);
    // 📌 Put back under the old key, and made long enough ago to be moved.
    $rsNow  = rsRow($rsUuid);
    $rsOpen = contentStoreOpenRow($rsNow, $rsTurn);
    $rsBack = contentStoreSealRow((int) $rsNow['qrID'], (string) $rsOpen['qrPayload'], (string) $rsOpen['qrOptions'], $rsKeyOne);
    $rsFile = contentStoreWritePicture(contentStoreReadPicture($rsUploads . $rsNow['qrFilePath'], $rsUuid, $rsTurn), $rsUuid, 'png', 'main', $rsKeyOne);
    unlink($rsUploads . $rsNow['qrFilePath']);
    rsSet($rsUuid, "`contentSealed` = '" . $rsBack . "', `contentKeyID` = 'main', `qrFilePath` = 'qrcodes/" . basename((string) $rsFile) . "', `createdAt` = DATE_SUB(NOW(), INTERVAL 1 DAY)");
    $rsMine[$rsUuid] = 'https://example.com/key' . $rsAt;
}
$rsOldKeyBefore = (int) $rsDb->query("SELECT COUNT(*) FROM `tblQRCodes` WHERE `contentKeyID` = 'main'")->fetch_row()[0];
$rsAnswers = [];
$rsRounds  = 0;
$rsStopped = '';
do {
    $rsJob = rsStart($rsTurn, 'live', 3);
    foreach (array_keys($rsMine) as $rsUuid) {
        $rsAsked = rsCall($rsWeb['address'], 'PATCH', 'qrcodes/' . $rsUuid, ['customization' => ['fg_color' => sprintf('#0000%02x', random_int(0, 99))]]);
        $rsAnswers[$rsAsked['status']] = ($rsAnswers[$rsAsked['status']] ?? 0) + 1;
        $rsGot = rsCall($rsWeb['address'], 'GET', 'download/' . $rsUuid);
        if ($rsGot['status'] !== 200 || !str_starts_with($rsGot['body'], "\x89PNG")) {
            $rsStopped .= ' download ' . $rsGot['status'];
        }
    }
    $rsMadeNow = rsCall($rsWeb['address'], 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/during']]);
    if ((string) ($rsMadeNow['json']['data']['uuid'] ?? '') === '') {
        $rsStopped .= ' generate ' . $rsMadeNow['status'];
    }
    $rsRun = rsFinish($rsJob);
    if ($rsRun['ok'] !== true || $rsRun['skipped'] !== '' || $rsRun['stuck'] > 0) {
        $rsStopped .= ' job ' . json_encode($rsRun);
    }
    $rsRounds++;
} while ($rsRun['left'] > 0 && $rsRounds < 60);
unset($rsAnswers[409]);
rsCheck($rsOldKeyBefore > 40 && $rsStopped === '' && array_keys($rsAnswers) === [200] && $rsRun['left'] === 0, 'step 3: ' . $rsOldKeyBefore . ' codes move to the new key while codes are made, redrawn and downloaded (' . $rsRounds . ' rounds)' . $rsStopped);
$rsWrong = 0;
foreach ($rsMine as $rsUuid => $rsAddress) {
    $rsNow = rsRow($rsUuid);
    if ($rsNow['contentKeyID'] !== 'second' || contentStoreOpenRow($rsNow, ['second' => $rsKeyTwo])['qrPayload'] !== $rsAddress || count(rsFiles($rsUuid)) !== 1
        || !str_starts_with(contentStoreReadPicture($rsUploads . $rsNow['qrFilePath'], $rsUuid, ['second' => $rsKeyTwo]), "\x89PNG")
    ) {
        $rsWrong++;
    }
}
rsCheck($rsWrong === 0, 'each still holds what it held, with one picture');
rsCheck(rsIsSealed($rsSaved, 'second', $rsKeyTwo) && rsIsSealed($rsPic, 'second', $rsKeyTwo), 'older codes too, with their dates');
rsFinish(rsStart($rsTurn));
rsFinish(rsStart($rsTurn));
$rsStatus = contentResealStatus();
rsCheck($rsStatus['keys']['main'] === ['codes' => 0, 'styles' => 0, 'files' => 0] && $rsStatus['keys']['second']['codes'] > 40 && $rsStatus['keys']['second']['styles'] === 1, 'the admin page shows 0 left under the old key ' . json_encode($rsStatus['keys']));
$rsStatus['current'] = 'second';
rsCheck(contentResealKeyWords($rsStatus, 'main')['state'] === 'unused', 'and that it is no longer needed');
$rsNewOnly = ['second' => $rsKeyTwo];
$rsRun     = rsFinish(rsStart($rsNewOnly));
rsCheck($rsRun['skipped'] === '' && $rsRun['stuck'] === 0, 'step 4: the old key is removed and the job still runs');
itWebServerStop($rsWeb['server']);
unlink($rsWeb['log']);
$rsWeb = rsServer($rsNewOnly);
$rsGot = rsCall($rsWeb['address'], 'GET', 'download/' . array_key_first($rsMine));
rsCheck($rsGot['status'] === 200 && str_starts_with($rsGot['body'], "\x89PNG"), 'and codes still download');
$rsBefore = rsPicture();
$rsRun    = rsFinish(rsStart(['third' => $rsKeyWrong]));
rsCheck($rsRun['skipped'] === 'key' && rsPicture() === $rsBefore, 'a list without a key that is still in use: nothing changes');
rsCheck(migrationRun(getDB(), 'status', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath())['pending'] === [], 'no database upgrade is waiting');

// ------------------------------------------------------------------------
echo 'F. The every-minute job itself' . PHP_EOL;
$rsLast = rsOld();
rsSet($rsLast['uuid'], '`userID` = NULL, `updatedAt` = `updatedAt`');
$rsDb->query("DELETE FROM `tblSettings` WHERE `settingKey` = '" . $rsSwitch . "'");
rsSetting($rsSwitch, '1');
$rsCode = '';
foreach ($rsConstants as $rsName => $rsValue) {
    $rsCode .= 'define(' . var_export($rsName, true) . ', ' . var_export($rsValue, true) . ');';
}
$rsCode .= 'define("CUERCODE_CONTENT_KEYS", ' . var_export($rsNewOnly, true) . ');$_SERVER["argv"] = ["program"]; require ' . var_export(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php', true) . ';';
$rsOutput = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($rsCode) . ' 2>&1');
rsCheck(str_contains($rsOutput, '1 stored code(s) encrypted with the current key') && rsIsSealed($rsLast, 'second', $rsKeyTwo), 'it encrypts an older code and says so ' . $rsOutput);

// 🧹 Put everything back.
itWebServerStop($rsWeb['server']);
unlink($rsWeb['log']);
array_map('unlink', (array) glob($rsQr . '*'));
rmdir($rsQr);
rmdir($rsUploads);
$rsOther->close();
$rsDb->query('DROP DATABASE `' . $rsDbName . '`');

if ($rsFailed > 0) {
    echo PHP_EOL . $rsFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
