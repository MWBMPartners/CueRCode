<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: old and encrypted code records (#225)
 * ==============================================================================
 *
 * Path: tests/integration/content_store_real_mysql.php
 *
 * Retention plan, stage 2. Against a real MySQL or MariaDB server, over real
 * HTTP (PHP's built-in server, human_check_http_router.php):
 *   - before upgrade 0047 codes are made, downloaded and redrawn as before, and
 *     a test copy's check of the columns its jobs need still passes;
 *   - 0047 applies, changes no existing record, and only adds things;
 *   - plain and encrypted records both download, preview, redraw and appear in
 *     "Download my data"; an encrypted one stays encrypted when redrawn;
 *   - a wrong key, damaged bundle or file, and a bundle or file moved between
 *     codes are refused, and nothing is changed;
 *   - an encrypted code can be deleted without the key, the clean-up does not
 *     take it for an erased one, and erasing the account clears it.
 * Nothing yet encrypts new codes, so this test encrypts records itself, with
 * the same functions the later stages will use.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_content CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/content_store_real_mysql.php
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

$csSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function csEnv(string $csKey): string
{
    $csValue = getenv('CUERCODE_IT_DB_' . $csKey);
    if ($csValue === false) {
        return '';
    }
    return $csValue;
}

$csBase = csEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $csBase) !== 1 || csEnv('HOST') === '' || csEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$csDbName = $csBase . '_content';
$csPort   = csEnv('PORT');
if ($csPort === '') {
    $csPort = '3306';
}
$csKeyText     = bin2hex(random_bytes(32));
$csContentKeys = ['main' => bin2hex(random_bytes(32))];
define('DB_HOST', csEnv('HOST'));
define('DB_PORT', (int) $csPort);
define('DB_USER', csEnv('USER'));
define('DB_PASS', csEnv('PASS'));
define('DB_NAME', $csDbName);
define('ENCRYPTION_KEY', $csKeyText);
define('CUERCODE_CONTENT_KEYS', $csContentKeys);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$csDb = new mysqli(csEnv('HOST'), csEnv('USER'), csEnv('PASS'), '', (int) $csPort);
$csDb->query('DROP DATABASE IF EXISTS `' . $csDbName . '`');
$csDb->query('CREATE DATABASE `' . $csDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$csDb->select_db($csDbName);
$csDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $csSqlFile) {
    $csDb->multi_query((string) file_get_contents($csSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $csSqlFile));
    do {
        $csStored = $csDb->store_result();
        if ($csStored instanceof mysqli_result) {
            $csStored->free();
        }
    } while ($csDb->more_results() && $csDb->next_result());
}

require_once $csSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_content_store.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_request_actor.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_rows.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';

$csFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function csCheck(bool $csPassed, string $csWhat): void
{
    if ($csPassed) {
        echo '    ok   ' . $csWhat . PHP_EOL;
    } else {
        $GLOBALS['csFailed']++;
        echo '    FAIL ' . $csWhat . PHP_EOL;
    }
}

/**
 * 🔤 The record of one code.
 *
 * @return array<string, mixed>
 */
function csRow(mysqli $csDb, string $csUuid): array
{
    $csStmt = $csDb->prepare('SELECT * FROM `tblQRCodes` WHERE `qrUUID` = ?');
    $csStmt->bind_param('s', $csUuid);
    $csStmt->execute();
    $csFound = $csStmt->get_result()->fetch_assoc();
    if (!is_array($csFound)) {
        return [];
    }
    return $csFound;
}

/**
 * 📤 The member's streamed data download as one text ('' when refused).
 */
function csExportText(int $csUserId): string
{
    $csBuffer = accountExportBuffered($csUserId);
    if (!is_resource($csBuffer)) {
        return '';
    }
    return (string) preg_replace('/":\s+/', '":', (string) stream_get_contents($csBuffer));
}

/**
 * 🌐 One request.
 *
 * @param array<int, string> $csHeaders
 * @return array{status: int, body: string, json: array<string, mixed>}
 */
function csRequest(string $csMethod, string $csUrl, array $csHeaders, ?string $csBody = null): array
{
    $csHttp = ['method' => $csMethod, 'header' => implode("\r\n", $csHeaders), 'ignore_errors' => true, 'timeout' => 60];
    if ($csBody !== null) {
        $csHttp['content'] = $csBody;
    }
    $csAnswer = (string) file_get_contents($csUrl, false, stream_context_create(['http' => $csHttp]));
    $csStatus = 0;
    foreach ($http_response_header as $csLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $csLine, $csMatch) === 1) {
            $csStatus = (int) $csMatch[1];
        }
    }
    $csJson = json_decode($csAnswer, true);
    if (!is_array($csJson)) {
        $csJson = [];
    }
    return ['status' => $csStatus, 'body' => $csAnswer, 'json' => $csJson];
}

/**
 * 🖥️ A web server holding the given content keys.
 *
 * @param array<string, string> $csKeys
 * @return array{server: mixed, address: string, log: string}
 */
function csServer(array $csKeys, string $csDbName, string $csKeyText, string $csCopy = 'live'): array
{
    $csSocket  = stream_socket_server('tcp://127.0.0.1:0');
    $csAddress = (string) stream_socket_get_name($csSocket, false);
    fclose($csSocket);
    $csLog = (string) tempnam(sys_get_temp_dir(), 'cuer-content-');
    $csEnv = getenv();
    $csEnv['CUERCODE_IT_HC_DB']          = $csDbName;
    $csEnv['CUERCODE_IT_ENCRYPTION_KEY'] = $csKeyText;
    $csEnv['CUERCODE_IT_CONTENT_KEYS']   = (string) json_encode($csKeys);
    $csEnv['CUERCODE_DEV_SITE_COPY']     = $csCopy;
    $csServer = itWebServerStart(['-S', $csAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $csLog, $csEnv);
    if ($csServer === null) {
        fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
        exit(1);
    }
    $csDeadline = microtime(true) + 20;
    while (!itWebServerAnswers($csAddress) && microtime(true) < $csDeadline) {
        usleep(50000);
    }
    return ['server' => $csServer, 'address' => $csAddress, 'log' => $csLog];
}

/**
 * ⬆️ Apply the upgrades in a folder.
 *
 * @return array<string, mixed>
 */
function csUpgrade(string $csDirectory): array
{
    return migrationRun(getDB(), 'apply', 'test', $csDirectory, migrationDefaultInstallSqlPath());
}

// 👤 One account with a key.
$csHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID);
$csStmt = $csDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('content@example.test', ?, 'active', NOW())");
$csStmt->bind_param('s', $csHash);
$csStmt->execute();
$csUserId = (int) $csStmt->insert_id;
$csRaw    = 'cuercode_' . bin2hex(random_bytes(20));
$csPrefix = substr($csRaw, 0, 12);
$csScopes = '["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write"]';

// ------------------------------------------------------------------------
// A. Before upgrade 0047
// ------------------------------------------------------------------------
$csEarlier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_cs_' . bin2hex(random_bytes(6));
mkdir($csEarlier, 0700);
foreach ((array) glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $csMigrationFile) {
    if (!str_starts_with(basename($csMigrationFile), '0047_')) {
        copy($csMigrationFile, $csEarlier . DIRECTORY_SEPARATOR . basename($csMigrationFile));
    }
}
$csRun = csUpgrade($csEarlier);
if (($csRun['status'] ?? '') !== 'ok') {
    fwrite(STDERR, 'The earlier upgrades did not apply: ' . json_encode($csRun) . PHP_EOL);
    exit(1);
}
array_map('unlink', (array) glob($csEarlier . DIRECTORY_SEPARATOR . '*'));
rmdir($csEarlier);

$csHashed = hashAPIKey($csRaw);
$csStmt   = $csDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 500, 5000)');
$csStmt->bind_param('ssis', $csHashed, $csPrefix, $csUserId, $csScopes);
$csStmt->execute();

$csMain    = csServer($csContentKeys, $csDbName, $csKeyText);
$csHeaders = ['X-API-Key: ' . $csRaw, 'Content-Type: application/json'];
$csCall    = static function (string $csMethod, string $csRoute, ?array $csBody = null, ?array $csServerUsed = null) use (&$csMain, $csHeaders): array {
    if ($csServerUsed === null) {
        $csServerUsed = $csMain;
    }
    $csText = null;
    if ($csBody !== null) {
        $csText = (string) json_encode($csBody);
    }
    return csRequest($csMethod, 'http://' . $csServerUsed['address'] . '/api/v1/' . $csRoute, $csHeaders, $csText);
};
$csPreview = static function (string $csUuid, ?array $csServerUsed = null) use (&$csMain): array {
    if ($csServerUsed === null) {
        $csServerUsed = $csMain;
    }
    return csRequest('GET', 'http://' . $csServerUsed['address'] . '/account/qr-preview/?uuid=' . $csUuid, []);
};
$csFolder = $csSiteRoot . '_uploads' . DIRECTORY_SEPARATOR;
$csFilesAtStart = (array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*');

/**
 * ✨ Make a code and (unless told not to) save it, public so it can be previewed.
 */
$csMake = static function (string $csPhrase, bool $csSave = true) use ($csCall): string {
    $csMade = $csCall('POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/' . $csPhrase], 'customization' => ['frame_style' => 'banner-bottom', 'frame_label' => 'Label ' . $csPhrase]]);
    $csUuid = $csMade['json']['data']['uuid'] ?? '';
    if ($csSave) {
        $csSaved = $csCall('POST', 'save', ['uuid' => $csUuid, 'is_public' => true]);
        if ($csSaved['status'] >= 300) {
            echo '    save answered ' . $csSaved['status'] . ' ' . $csSaved['body'] . PHP_EOL;
        }
    }
    return (string) $csUuid;
};

/**
 * 🔐 Turn a plain record into the encrypted form, as a later stage will.
 */
$csSeal = static function (string $csUuid) use ($csDb, $csFolder, $csContentKeys): void {
    $csRowNow = csRow($csDb, $csUuid);
    $csPlain  = $csFolder . $csRowNow['qrFilePath'];
    $csPath   = contentStoreWritePicture((string) file_get_contents($csPlain), $csUuid, (string) $csRowNow['qrOutputFormat'], 'main', $csContentKeys['main']);
    $csStored = uploadsRelativeFromAbsolute((string) $csPath);
    $csSealed = contentStoreSealRow((int) $csRowNow['qrID'], (string) $csRowNow['qrPayload'], (string) $csRowNow['qrOptions'], $csContentKeys['main']);
    $csStmt   = $csDb->prepare("UPDATE `tblQRCodes` SET `contentSealed` = ?, `contentKeyID` = 'main', `qrPayload` = '', `qrOptions` = '{}', `qrFilePath` = ? WHERE `qrID` = ?");
    $csId     = (int) $csRowNow['qrID'];
    $csStmt->bind_param('ssi', $csSealed, $csStored, $csId);
    $csStmt->execute();
    unlink($csPlain);
};

echo 'A. Before upgrade 0047' . PHP_EOL;
csCheck(contentStoreReady(true) === false && contentStoreReady() === false, 'the new columns are not there yet');
csCheck(siteCopyRowsReady(true) === false && siteCopyRowsReady() === true, 'a test copy\'s jobs still find every column they need');
$csPhraseOld = 'csold' . bin2hex(random_bytes(6));
$csOld       = $csMake($csPhraseOld);
$csDownload  = $csCall('GET', 'download/' . $csOld);
csCheck($csDownload['status'] === 200 && str_starts_with($csDownload['body'], "\x89PNG"), 'a code is made and downloaded');
csCheck($csPreview($csOld)['body'] === $csDownload['body'], 'and previewed');
csCheck($csCall('PATCH', 'qrcodes/' . $csOld, ['customization' => ['fg_color' => '#112233']])['status'] === 200, 'and redrawn');
csCheck(str_contains((string) json_encode(collectAccountExportData($csUserId)), $csPhraseOld), 'and in "Download my data"');
csCheck(dynamicQrRetryErasedPictureFiles()['ok'] === true, 'the clean-up job step runs');

// ------------------------------------------------------------------------
echo 'B. The upgrade' . PHP_EOL;
$csBefore = csRow($csDb, $csOld);
$csRun    = csUpgrade(migrationDefaultDirectory());
$csLast   = end($csRun['migrations']);
csCheck(($csRun['status'] ?? '') === 'ok' && $csLast['key'] === '0047_code_contents_and_keeping_time' && $csLast['outcome'] === 'applied' && $csLast['stepsRun'] === 9, '0047 applies');
$csDefinition = migrationLoadFile(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '0047_code_contents_and_keeping_time.php');
csCheck(migrationAddOnlyProblems($csDefinition['definition']) === [], 'it only adds things, so a test copy may apply it');
$csAfter = csRow($csDb, $csOld);
csCheck(array_intersect_key($csAfter, $csBefore) === $csBefore, 'the existing record is unchanged');
csCheck($csAfter['contentSealed'] === null && $csAfter['keepUntil'] === null && $csAfter['siteCopy'] === 'live', 'its new columns are empty, and it is marked live');
csCheck(contentStoreReady(true) === false && contentStoreReady() === true, 'the new columns are found');

// ------------------------------------------------------------------------
echo 'C. Plain and encrypted records' . PHP_EOL;
$csPhrasePlain  = 'csplain' . bin2hex(random_bytes(6));
$csPhraseSealed = 'cssealed' . bin2hex(random_bytes(6));
$csPhraseUnsav  = 'csunsaved' . bin2hex(random_bytes(6));
$csPlainUuid    = $csMake($csPhrasePlain);
$csSealedUuid   = $csMake($csPhraseSealed);
$csUnsaved      = $csMake($csPhraseUnsav, false);
$csPictures     = [];
foreach ([$csPlainUuid, $csSealedUuid] as $csUuid) {
    $csPictures[$csUuid] = $csCall('GET', 'download/' . $csUuid)['body'];
}
$csSeal($csSealedUuid);
$csSeal($csUnsaved);
csCheck(!str_contains((string) json_encode(csRow($csDb, $csSealedUuid)), $csPhraseSealed), 'the encrypted record does not show its contents');
foreach (['plain' => $csPlainUuid, 'encrypted' => $csSealedUuid] as $csName => $csUuid) {
    $csDownload = $csCall('GET', 'download/' . $csUuid);
    csCheck($csDownload['status'] === 200 && $csDownload['body'] === $csPictures[$csUuid], $csName . ': downloads as the same picture');
    $csShown = $csPreview($csUuid);
    csCheck($csShown['status'] === 200 && $csShown['body'] === $csPictures[$csUuid], $csName . ': previews as the same picture');
    csCheck($csCall('GET', 'qrcodes/' . $csUuid)['status'] === 200, $csName . ': its details are shown');
}
$csExport = (string) json_encode(collectAccountExportData($csUserId), JSON_UNESCAPED_SLASHES);
foreach (['the plain code' => $csPhrasePlain, 'the encrypted code' => $csPhraseSealed, 'the encrypted unsaved code' => $csPhraseUnsav] as $csName => $csPhrase) {
    csCheck(substr_count($csExport, 'https://example.com/' . $csPhrase) >= 1 && str_contains($csExport, 'Label ' . $csPhrase), '"Download my data" has ' . $csName . ' and its style');
}
$csBuffer = accountExportBuffered($csUserId);
csCheck(is_resource($csBuffer) && str_contains((string) stream_get_contents($csBuffer), $csPhraseSealed), 'and so does the streamed download');

$csFileBefore = (string) csRow($csDb, $csSealedUuid)['qrFilePath'];
foreach (['plain' => $csPlainUuid, 'encrypted' => $csSealedUuid] as $csName => $csUuid) {
    $csAnswer   = $csCall('PATCH', 'qrcodes/' . $csUuid, ['customization' => ['fg_color' => '#003366']]);
    $csDownload = $csCall('GET', 'download/' . $csUuid);
    csCheck($csAnswer['status'] === 200 && $csDownload['status'] === 200 && str_starts_with($csDownload['body'], "\x89PNG") && $csDownload['body'] !== $csPictures[$csUuid], $csName . ': redraws (' . $csAnswer['status'] . ')');
}
$csNow  = csRow($csDb, $csSealedUuid);
$csOpen = contentStoreOpenRow($csNow);
csCheck($csNow['qrPayload'] === '' && $csNow['qrOptions'] === '{}', 'the redrawn encrypted record still shows nothing');
csCheck($csOpen['qrPayload'] === 'https://example.com/' . $csPhraseSealed && str_contains($csOpen['qrOptions'], '#003366') && str_contains($csOpen['qrOptions'], $csPhraseSealed), 'and holds the same contents with the new style');
csCheck($csNow['qrFilePath'] !== $csFileBefore && str_ends_with($csNow['qrFilePath'], '.png.sealed') && !is_file($csFolder . $csFileBefore) && is_file($csFolder . $csNow['qrFilePath']), 'in a new encrypted file, the old one gone');
csCheck(!str_contains((string) file_get_contents($csFolder . $csNow['qrFilePath']), "\x89PNG")
    && getimagesizefromstring((string) file_get_contents($csFolder . $csNow['qrFilePath'])) === false, 'which is not a readable picture');
csCheck(csRow($csDb, $csPlainUuid)['contentSealed'] === null && !str_ends_with((string) csRow($csDb, $csPlainUuid)['qrFilePath'], '.sealed'), 'the plain one stays plain');
csCheck((int) $csDb->query('SELECT COUNT(*) FROM `tblContentKeys`')->fetch_row()[0] === 1, 'the key\'s check phrase was stored once');

// ------------------------------------------------------------------------
echo 'D. Refusals' . PHP_EOL;
$csWrong = csServer(['main' => bin2hex(random_bytes(32))], $csDbName, $csKeyText);
$csNone  = csServer([], $csDbName, $csKeyText);
foreach (['a wrong key' => $csWrong, 'no key' => $csNone] as $csName => $csOther) {
    $csSnapshot = csRow($csDb, $csSealedUuid);
    $csAnswer   = $csCall('GET', 'download/' . $csSealedUuid, null, $csOther);
    csCheck($csAnswer['status'] === 503 && ($csAnswer['json']['error_code'] ?? '') === 'CONTENT_UNREADABLE', $csName . ': download refused');
    csCheck($csPreview($csSealedUuid, $csOther)['status'] === 503, $csName . ': preview refused');
    $csAnswer = $csCall('PATCH', 'qrcodes/' . $csSealedUuid, ['customization' => ['fg_color' => '#440000']], $csOther);
    csCheck($csAnswer['status'] === 503 && csRow($csDb, $csSealedUuid) === $csSnapshot, $csName . ': redraw refused, record unchanged');
    csCheck($csCall('GET', 'download/' . $csPlainUuid, null, $csOther)['status'] === 200, $csName . ': the plain code still downloads');
}
csCheck(contentStoreKeyReady('main', bin2hex(random_bytes(32))) === false, 'a different key under the same name fails the check phrase');
csCheck(contentStoreKeyReady('main', $csContentKeys['main']) === true, 'the right one passes');

$csSecondPhrase = 'cssecond' . bin2hex(random_bytes(6));
$csSecond       = $csMake($csSecondPhrase);
$csSeal($csSecond);
$csGood   = csRow($csDb, $csSealedUuid);
$csOtherR = csRow($csDb, $csSecond);
$csSet    = static function (string $csColumn, string $csValue, int $csId) use ($csDb): void {
    $csStmt = $csDb->prepare('UPDATE `tblQRCodes` SET `' . $csColumn . '` = ? WHERE `qrID` = ?');
    $csStmt->bind_param('si', $csValue, $csId);
    $csStmt->execute();
};
$csDamaged = $csGood['contentSealed'];
if ($csDamaged[100] === 'A') {
    $csDamaged[100] = 'B';
} else {
    $csDamaged[100] = 'A';
}
foreach (['a damaged bundle' => $csDamaged, 'another code\'s bundle' => $csOtherR['contentSealed']] as $csName => $csBad) {
    $csSet('contentSealed', $csBad, (int) $csGood['qrID']);
    $csAnswer = $csCall('PATCH', 'qrcodes/' . $csSealedUuid, ['customization' => ['fg_color' => '#440000']]);
    csCheck($csAnswer['status'] === 503 && csRow($csDb, $csSealedUuid)['contentSealed'] === $csBad, $csName . ': redraw refused, record unchanged');
    $csExport = csExportText($csUserId);
    csCheck(str_contains($csExport, $csSecondPhrase) && str_contains($csExport, $csPhraseUnsav), $csName . ': "Download my data" still has every other code');
    csCheck(substr_count($csExport, '"could_not_be_read":true') === 1 && !str_contains($csExport, $csPhraseSealed), 'and lists that one as not readable');
    csCheck((int) $csDb->query("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorDetail` LIKE 'qrID: " . (int) $csGood['qrID'] . " |%'")->fetch_row()[0] > 0, 'and logs its record number');
    $csSet('contentSealed', $csGood['contentSealed'], (int) $csGood['qrID']);
}
// 🔑 A key this copy does not hold is a set-up fault, not one damaged record.
$csSet('contentKeyID', 'gone', (int) $csGood['qrID']);
csCheck(accountExportBuffered($csUserId) === null, 'a key this copy does not hold: the download is refused for now');
$csSet('contentKeyID', 'main', (int) $csGood['qrID']);
// ⚖️ Half a sealed record.
foreach (['contentKeyID' => 'no key name', 'contentSealed' => 'no bundle'] as $csColumn => $csName) {
    $csDb->query('UPDATE `tblQRCodes` SET `' . $csColumn . '` = NULL WHERE `qrID` = ' . (int) $csGood['qrID']);
    $csSnapshot = csRow($csDb, $csSealedUuid);
    $csAnswer   = $csCall('PATCH', 'qrcodes/' . $csSealedUuid, ['customization' => ['fg_color' => '#440000']]);
    csCheck($csAnswer['status'] === 503 && csRow($csDb, $csSealedUuid) === $csSnapshot, $csName . ': redraw refused, not treated as a plain empty code');
    csCheck(substr_count(csExportText($csUserId), '"could_not_be_read":true') === 1, $csName . ': listed as not readable');
    $csSet($csColumn, (string) $csGood[$csColumn], (int) $csGood['qrID']);
}
$csSet('qrFilePath', $csOtherR['qrFilePath'], (int) $csGood['qrID']);
csCheck($csCall('GET', 'download/' . $csSealedUuid)['status'] === 503 && $csPreview($csSealedUuid)['status'] === 503, 'another code\'s picture file: refused');
$csSet('qrFilePath', $csGood['qrFilePath'], (int) $csGood['qrID']);
$csFileText = (string) file_get_contents($csFolder . $csGood['qrFilePath']);
file_put_contents($csFolder . $csGood['qrFilePath'], substr($csFileText, 0, -12));
csCheck($csCall('GET', 'download/' . $csSealedUuid)['status'] === 503, 'a damaged picture file: refused');
file_put_contents($csFolder . $csGood['qrFilePath'], $csFileText);
csCheck($csCall('GET', 'download/' . $csSealedUuid)['status'] === 200, 'put right, it downloads again');

// 🧪 A lost check phrase is only replaced by a key that opens what is stored.
$csDb->query('DELETE FROM `tblContentKeys`');
csCheck(contentStoreKeyReady('main', bin2hex(random_bytes(32))) === false, 'with the check phrase gone, a different key is still refused');
csCheck((int) $csDb->query('SELECT COUNT(*) FROM `tblContentKeys`')->fetch_row()[0] === 0, 'and stores nothing');
csCheck(contentStoreKeyReady('main', $csContentKeys['main']) === true && (int) $csDb->query('SELECT COUNT(*) FROM `tblContentKeys`')->fetch_row()[0] === 1, 'the right key stores it again');
csCheck(contentStoreKeys(['x' => strtoupper($csKeyText)]) === [], 'ENCRYPTION_KEY in capitals is not a content key either');

// 🏷️ A test copy's codes are recorded as its own.
// 👤 A test copy takes a member's actions only for a test account (0078).
$csDb->query('UPDATE `tblUsers` SET `isTestAccount` = 1, `testerSites` = \'alpha\' WHERE `userID` = ' . $csUserId);
$csDb->query('DELETE FROM `tblAPIRateLog`');
$csAlpha  = csServer($csContentKeys, $csDbName, $csKeyText, 'alpha');
$csAnswer = $csCall('POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/from-alpha']], $csAlpha);
$csMadeOn = csRow($csDb, (string) ($csAnswer['json']['data']['uuid'] ?? ''));
csCheck(($csMadeOn['siteCopy'] ?? '') === 'alpha', 'a code made on the alpha copy is recorded as alpha\'s (' . $csAnswer['status'] . ' ' . ($csAnswer['json']['error_code'] ?? '') . ')');
csCheck(csRow($csDb, $csSealedUuid)['siteCopy'] === 'live', 'and one made on live as live\'s');
itWebServerStop($csAlpha['server']);
unlink($csAlpha['log']);
$csAlphaId = 0;
if ($csMadeOn !== []) {
    $csAlphaId = (int) $csMadeOn['qrID'];
}

// ------------------------------------------------------------------------
echo 'E. Deleting, cleaning up and erasing' . PHP_EOL;
$csAnswer = $csCall('DELETE', 'qrcodes/' . $csSecond, null, $csNone);
csCheck($csAnswer['status'] === 200 && csRow($csDb, $csSecond)['deletedAt'] !== null, 'an encrypted code is deleted without any key');
dynamicQrRetryErasedPictureFiles();
csCheck(is_file($csFolder . $csOtherR['qrFilePath']), 'the clean-up does not take it for an erased record');
getDB()->begin_transaction();
$csErased = accountEraseCodeContent($csUserId, false);
getDB()->commit();
$csLeft = (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `contentSealed` IS NOT NULL OR `contentKeyID` IS NOT NULL OR `qrPayload` <> \'\'')->fetch_row()[0];
csCheck(count($csErased) === 6 && $csLeft === 0, 'erasing the account clears every code, encrypted too (' . count($csErased) . ' codes, ' . $csLeft . ' left)');
dynamicQrRemovePictureFiles($csErased);
csCheck((array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*') === $csFilesAtStart, 'and removes every picture, encrypted ones included');

foreach ([$csMain, $csWrong, $csNone] as $csUsed) {
    itWebServerStop($csUsed['server']);
    unlink($csUsed['log']);
}
foreach (array_diff((array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*'), $csFilesAtStart) as $csFile) {
    unlink($csFile);
}
$csDb->query('DROP DATABASE `' . $csDbName . '`');

if ($csFailed > 0) {
    echo PHP_EOL . $csFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
