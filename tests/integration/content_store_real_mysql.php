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
 * Sections C to E encrypt records themselves. Section F (stage 3) turns the
 * "every copy is ready" switch on and lets the site encrypt: a unique phrase
 * in a code's contents and frame must then be in no table, file or log, and
 * with a missing or wrong key nothing may be kept at all. Section G checks the
 * review findings of #232: unwritten pictures, failed updates, stray files,
 * styles of dynamic codes (decision 0113) and keys in use.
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
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php';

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
// 🔑 #236: a key follows its account's plan, so give the Free plan room for the calls below.
$csDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 500, '$.api_rate_limit_per_day', 5000) WHERE `planKey` = 'free'");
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
$csGone = csRow($csDb, $csSecond);
csCheck(!is_file($csFolder . $csOtherR['qrFilePath']) && $csGone['contentSealed'] === null && $csGone['contentKeyID'] === null && $csGone['qrFilePath'] === null, 'its contents and picture go at once (#232)');
// 📌 One set aside by a copy still running an older program keeps both, and
//    the clean-up must not take it for an erased one.
$csAside = $csMake('csaside' . bin2hex(random_bytes(6)));
$csSeal($csAside);
$csDb->query("UPDATE `tblQRCodes` SET `deletedAt` = NOW() WHERE `qrUUID` = '" . $csAside . "'");
dynamicQrRetryErasedPictureFiles();
csCheck(is_file($csFolder . csRow($csDb, $csAside)['qrFilePath']), 'the clean-up does not take an encrypted record for an erased one');
getDB()->begin_transaction();
$csErased = accountEraseCodeContent($csUserId, false);
getDB()->commit();
$csLeft = (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `contentSealed` IS NOT NULL OR `contentKeyID` IS NOT NULL OR `qrPayload` <> \'\'')->fetch_row()[0];
csCheck(count($csErased) === 7 && $csLeft === 0, 'erasing the account clears every code, encrypted too (' . count($csErased) . ' codes, ' . $csLeft . ' left)');
dynamicQrRemovePictureFiles($csErased);
csCheck((array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*') === $csFilesAtStart, 'and removes every picture, encrypted ones included');

// ------------------------------------------------------------------------
echo 'F. Encryption switched on (stage 3)' . PHP_EOL;

/**
 * 🔎 Everywhere the text is found: database tables, stored files, server logs.
 *
 * @param array<int, string> $csLogs
 * @return array<int, string>
 */
function csFind(mysqli $csDb, string $csText, string $csFolder, array $csLogs): array
{
    $csFound = [];
    foreach ($csDb->query('SHOW TABLES')->fetch_all() as $csTable) {
        $csRows = $csDb->query('SELECT * FROM `' . $csTable[0] . '`')->fetch_all(MYSQLI_ASSOC);
        if (str_contains((string) json_encode($csRows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES), $csText)) {
            $csFound[] = $csTable[0];
        }
    }
    $csFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($csFolder, FilesystemIterator::SKIP_DOTS));
    foreach ($csFiles as $csFile) {
        if (str_contains((string) file_get_contents((string) $csFile), $csText)) {
            $csFound[] = (string) $csFile;
        }
    }
    foreach ($csLogs as $csLog) {
        if (str_contains((string) file_get_contents($csLog), $csText)) {
            $csFound[] = $csLog;
        }
    }

    return $csFound;
}

// 👤 A fresh account and key (the first one is erased).
$csStmt = $csDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('sealed@example.test', ?, 'active', NOW())");
$csStmt->bind_param('s', $csHash);
$csStmt->execute();
$csUserId = (int) $csStmt->insert_id;
$csRaw    = 'cuercode_' . bin2hex(random_bytes(20));
$csPrefix = substr($csRaw, 0, 12);
$csHashed = hashAPIKey($csRaw);
$csScopes = '["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write","dynamic"]';
$csStmt   = $csDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 500, 5000)');
$csStmt->bind_param('ssis', $csHashed, $csPrefix, $csUserId, $csScopes);
$csStmt->execute();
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
$csLogs  = [$csMain['log'], $csWrong['log'], $csNone['log']];
$csCount = static function () use ($csDb, $csFolder): array {
    return [
        (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes`')->fetch_row()[0],
        count((array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*')),
    ];
};
$csBody = static function (string $csPhrase): array {
    return ['type' => 'url', 'input' => ['url' => 'https://example.com/' . $csPhrase], 'customization' => ['frame_style' => 'banner-bottom', 'frame_label' => 'F ' . $csPhrase]];
};
$csAdmin = ['userID' => $csUserId, 'email' => 'sealed@example.test'];
$csSwitch = static function (string $csValue) use ($csAdmin): array {
    clearConfigCache();
    return adminSaveSetting(['key' => CUERCODE_SETTING_CONTENT_ENCRYPT], $csValue, $csAdmin);
};

$csMake = static function (string $csPhrase, bool $csSave = true) use ($csCall, $csBody): string {
    $csUuid = (string) ($csCall('POST', 'generate', $csBody($csPhrase))['json']['data']['uuid'] ?? '');
    if ($csSave) {
        $csCall('POST', 'save', ['uuid' => $csUuid, 'is_public' => true]);
    }
    return $csUuid;
};
$csDb->query('DELETE FROM `tblAPIRateLog`');
$csLaterUuid  = $csMake('cslater' . bin2hex(random_bytes(6)), false);
$csRedrawWord = 'csredraw' . bin2hex(random_bytes(6));
$csRedraw     = $csMake($csRedrawWord);
$csRaceWord   = 'csrace' . bin2hex(random_bytes(6));
$csRace       = $csMake($csRaceWord);
csCheck(contentStoreEncryptNew() === false && csRow($csDb, $csRedraw)['contentSealed'] === null, 'with the switch off (the default) new codes are stored as before');

$csKept = (string) $csDb->query("SELECT `checkPhrase` FROM `tblContentKeys` WHERE `keyName` = 'main'")->fetch_row()[0];
$csDb->query("UPDATE `tblContentKeys` SET `checkPhrase` = 'another key''s phrase' WHERE `keyName` = 'main'");
$csAnswer = $csSwitch('1');
csCheck($csAnswer['outcome'] === 'refused' && str_contains($csAnswer['message'], 'does not match'), 'the switch is refused on a copy whose key does not match (' . $csAnswer['outcome'] . ')');
$csStmt = $csDb->prepare("UPDATE `tblContentKeys` SET `checkPhrase` = ? WHERE `keyName` = 'main'");
$csStmt->bind_param('s', $csKept);
$csStmt->execute();
$csAnswer = $csSwitch('1');
csCheck($csAnswer['outcome'] === 'saved' && contentStoreEncryptNew() === true, 'and saved on a copy that is ready (' . $csAnswer['outcome'] . ' ' . $csAnswer['message'] . ')');

// 🔒 Made with the switch on.
$csSecretWord = 'cssecret' . bin2hex(random_bytes(6));
$csMade       = $csCall('POST', 'generate', $csBody($csSecretWord));
$csUuid       = (string) ($csMade['json']['data']['uuid'] ?? '');
$csRowNow     = csRow($csDb, $csUuid);
csCheck($csMade['status'] === 200 && $csRowNow !== [] && $csRowNow['qrPayload'] === '' && $csRowNow['qrOptions'] === '{}' && $csRowNow['contentKeyID'] === 'main' && str_ends_with((string) $csRowNow['qrFilePath'], '.png.sealed'), 'a new code is stored encrypted');
$csImage = base64_decode(substr((string) $csMade['json']['data']['image'], strlen('data:image/png;base64,')));
csCheck($csCall('GET', 'download/' . $csUuid)['body'] === $csImage, 'and downloads as the picture that was made');
csCheck(getimagesizefromstring((string) file_get_contents($csFolder . $csRowNow['qrFilePath'])) === false, 'while the stored file is not a readable picture');
$csBarWord = 'CSBAR' . strtoupper(bin2hex(random_bytes(5)));
$csBar     = $csCall('POST', 'barcode', ['symbology' => 'code128', 'data' => $csBarWord]);
$csBarRow  = csRow($csDb, (string) ($csBar['json']['data']['uuid'] ?? ''));
csCheck($csBar['status'] === 200 && ($csBarRow['contentKeyID'] ?? '') === 'main' && str_ends_with((string) $csBarRow['qrFilePath'], '.sealed'), 'a barcode is stored encrypted too');
foreach (['the code\'s contents and frame text' => $csSecretWord, 'the barcode\'s contents' => $csBarWord] as $csName => $csPhrase) {
    $csWhere = csFind($csDb, $csPhrase, $csFolder, $csLogs);
    csCheck($csWhere === [], $csName . ' are in no table, file or log ' . implode(', ', $csWhere));
}
csCheck(str_contains(csExportText($csUserId), 'https://example.com/' . $csSecretWord), '"Download my data" still shows them to their owner');

// 🚫 No key, or the wrong one: made, but nothing kept.
foreach (['no key' => $csNone, 'a wrong key' => $csWrong] as $csName => $csOther) {
    $csDb->query('DELETE FROM `tblAPIRateLog`');
    $csLost   = 'cslost' . bin2hex(random_bytes(6));
    $csBefore = $csCount();
    $csAnswer = $csCall('POST', 'generate', $csBody($csLost), $csOther);
    $csData   = $csAnswer['json']['data'] ?? [];
    csCheck($csAnswer['status'] === 200 && ($csData['image'] ?? '') !== '' && array_key_exists('uuid', $csData) && $csData['uuid'] === null && $csData['download_url'] === null && $csData['stored'] === false && $csData['notes'] === [CUERCODE_CONTENT_NOT_KEPT_NOTE], $csName . ': the code is made, and the answer says it was not kept');
    $csAnswer = $csCall('POST', 'barcode', ['symbology' => 'code128', 'data' => strtoupper($csLost)], $csOther);
    csCheck($csAnswer['status'] === 200 && ($csAnswer['json']['data']['stored'] ?? null) === false, $csName . ': the same for a barcode');
    csCheck($csCount() === $csBefore && csFind($csDb, $csLost, $csFolder, $csLogs) === [] && csFind($csDb, strtoupper($csLost), $csFolder, $csLogs) === [], $csName . ': no record, no file, nothing in any table or log');
    $csSnapshot = csRow($csDb, $csRedraw);
    $csAnswer   = $csCall('PATCH', 'qrcodes/' . $csRedraw, ['customization' => ['fg_color' => '#220000']], $csOther);
    csCheck($csAnswer['status'] === 503 && ($csAnswer['json']['error_code'] ?? '') === 'CONTENT_KEY_UNAVAILABLE' && csRow($csDb, $csRedraw) === $csSnapshot, $csName . ': a plain code is not redrawn');
}
$csDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('dynamic_qr_enabled', '1', 'boolean') ON DUPLICATE KEY UPDATE `settingValue` = '1'");
$csAnswer = $csCall('POST', 'generate', ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/d']], $csNone);
csCheck($csAnswer['status'] === 503 && str_contains((string) ($csAnswer['json']['message'] ?? ''), 'stored safely') && (int) $csDb->query('SELECT COUNT(*) FROM `tblQRRedirects`')->fetch_row()[0] === 0, 'no key: a dynamic code is refused and not made (' . $csAnswer['status'] . ')');

// 🔁 A plain record is encrypted when redrawn.
$csDb->query('DELETE FROM `tblAPIRateLog`');
$csOldFile = (string) csRow($csDb, $csRedraw)['qrFilePath'];
$csAnswer  = $csCall('PATCH', 'qrcodes/' . $csRedraw, ['customization' => ['fg_color' => '#003300']]);
$csRowNow  = csRow($csDb, $csRedraw);
csCheck($csAnswer['status'] === 200 && $csRowNow['contentSealed'] !== null && $csRowNow['qrPayload'] === '' && $csRowNow['qrOptions'] === '{}', 'redrawing a plain code stores it encrypted (' . $csAnswer['status'] . ')');
csCheck($csRowNow['qrFilePath'] !== $csOldFile && str_ends_with((string) $csRowNow['qrFilePath'], '.sealed') && !is_file($csFolder . $csOldFile), 'under a new file name, the readable picture gone');
csCheck(csFind($csDb, $csRedrawWord, $csFolder, $csLogs) === [], 'and its contents are nowhere readable');
csCheck(str_starts_with($csCall('GET', 'download/' . $csRedraw)['body'], "\x89PNG"), 'and it still downloads');

// 🏁 Two redraws at once, from two servers, several times over.
$csSecondServer = csServer($csContentKeys, $csDbName, $csKeyText);
$csStatuses     = [];
for ($csRound = 0; $csRound < 4; $csRound++) {
    $csDb->query('DELETE FROM `tblAPIRateLog`');
    $csMulti   = curl_multi_init();
    $csHandles = [];
    foreach ([$csMain, $csSecondServer] as $csIndex => $csUsed) {
        $csHandle = curl_init('http://' . $csUsed['address'] . '/api/v1/qrcodes/' . $csRace);
        curl_setopt_array($csHandle, [
            CURLOPT_CUSTOMREQUEST  => 'PATCH',
            CURLOPT_HTTPHEADER     => $csHeaders,
            CURLOPT_POSTFIELDS     => (string) json_encode(['customization' => ['fg_color' => '#0000' . $csRound . $csIndex]]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY          => '',
        ]);
        curl_multi_add_handle($csMulti, $csHandle);
        $csHandles[] = $csHandle;
    }
    do {
        curl_multi_exec($csMulti, $csRunning);
        curl_multi_select($csMulti, 0.05);
    } while ($csRunning > 0);
    foreach ($csHandles as $csHandle) {
        $csStatuses[] = (int) curl_getinfo($csHandle, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($csMulti, $csHandle);
    }
    curl_multi_close($csMulti);
    $csRowNow = csRow($csDb, $csRace);
    $csFiles  = (array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . $csRace . '.*');
    csCheck($csFiles === [$csFolder . $csRowNow['qrFilePath']] && str_starts_with($csCall('GET', 'download/' . $csRace)['body'], "\x89PNG"), 'two redraws at once leave one good picture (round ' . ($csRound + 1) . ')');
}
csCheck(array_diff($csStatuses, [200, 409]) === [] && in_array(200, $csStatuses, true), 'each answered done or changed meanwhile: ' . implode(' ', $csStatuses));
csCheck(csFind($csDb, $csRaceWord, $csFolder, $csLogs) === [], 'with nothing left readable');
itWebServerStop($csSecondServer['server']);
unlink($csSecondServer['log']);

// 🧹 Erasing the account clears encrypted and plain codes alike.
getDB()->begin_transaction();
$csErased = accountEraseCodeContent($csUserId, false);
getDB()->commit();
dynamicQrRemovePictureFiles($csErased);
$csLeft = (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `contentSealed` IS NOT NULL OR `contentKeyID` IS NOT NULL OR `qrPayload` <> \'\'')->fetch_row()[0];
csCheck(count($csErased) === 5 && $csLeft === 0 && csRow($csDb, $csLaterUuid)['deletedAt'] !== null, 'erasing the account clears all of them (' . count($csErased) . ' codes, ' . $csLeft . ' left)');
csCheck((array) glob($csFolder . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*') === $csFilesAtStart, 'and removes every picture');
csCheck($csSwitch('0')['outcome'] === 'saved' && contentStoreEncryptNew() === false, 'the switch can be turned off again');

// ------------------------------------------------------------------------
echo 'G. Review findings: nothing is reported as kept that was not, and nothing good is removed (#232)' . PHP_EOL;

loadQRGenerationFunctions();
require_once CUERCODE_FUNCTIONS_DIR . 'fn_barcode_generate.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_style.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_qrcodes.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_redirects.php';

$csDb->query('DELETE FROM `tblAPIRateLog`');
$csQr      = $csFolder . 'qrcodes';
$csBlock   = static function () use ($csQr): void {
    // 🚧 A file where the folder should be: nothing can be written there.
    rename($csQr, $csQr . '.aside');
    file_put_contents($csQr, 'x');
};
$csUnblock = static function () use ($csQr): void {
    unlink($csQr);
    rename($csQr . '.aside', $csQr);
};
$csCodes = static function () use ($csDb): int {
    return (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes`')->fetch_row()[0];
};

// 🔗 A dynamic code's picture, then a redraw that cannot be written.
$csStmt = $csDb->prepare("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`) VALUES (?, 'csShort1', 'active', ?, 'https://example.com/dyn', 1)");
$csDynUuid = generateUUIDv4();
$csStmt->bind_param('si', $csDynUuid, $csUserId);
$csStmt->execute();
$csDynId = (int) $csStmt->insert_id;
$csDrawn = dynamicQrDrawPictureLocked(fetchRedirectRowById($csDynId), buildCustomizationFromRequest(['format' => 'png']));
$csFirst = (int) fetchRedirectRowById($csDynId)['qrID'];
csCheck($csDrawn['success'] === true && $csFirst > 0, 'a dynamic code\'s picture is drawn and linked');
$csFirstFile = (string) csRow($csDb, (string) $csDrawn['uuid'])['qrFilePath'];
$csHeld      = $csCodes();
$csHeldLive  = (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `deletedAt` IS NULL')->fetch_row()[0];
$csBlock();
$csAgain = dynamicQrDrawPictureLocked(fetchRedirectRowById($csDynId), buildCustomizationFromRequest(['format' => 'png']));
$csPlainAnswer = generateQRCode('url', ['url' => 'https://example.com/unwritten'], buildCustomizationFromRequest(['format' => 'png']));
$csBarAnswer   = generateBarcode('code128', 'UNWRITTEN1', []);
$csUnblock();
csCheck($csAgain['success'] === false, 'a redraw whose picture cannot be written is a failure');
csCheck((int) fetchRedirectRowById($csDynId)['qrID'] === $csFirst && is_file($csFolder . $csFirstFile)
    && (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `qrID` = ' . $csFirst . ' AND `deletedAt` IS NULL')->fetch_row()[0] === 1, 'the earlier picture stays linked, on disk and not set aside');
csCheck(dynamicQrLinkImage($csDynId, generateUUIDv4()) === false && (int) fetchRedirectRowById($csDynId)['qrID'] === $csFirst, 'an unknown picture id is refused and the link left alone');
foreach (['a QR code' => $csPlainAnswer, 'a barcode' => $csBarAnswer] as $csName => $csAnswerNow) {
    csCheck($csAnswerNow['success'] === true && ($csAnswerNow['stored'] ?? null) === false && $csAnswerNow['uuid'] === '' && in_array(CUERCODE_CONTENT_NOT_KEPT_NOTE, $csAnswerNow['notes'], true), $csName . ' whose picture was not written is not reported as kept');
}
csCheck((int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `deletedAt` IS NULL')->fetch_row()[0] === $csHeldLive, 'and none of them counts as a code');
$csLeft = $csDb->query('SELECT `qrPayload`, `qrInputData`, `contentSealed`, `qrOptions`, `requestIP`, `userAgent`, `deletedAt` FROM `tblQRCodes` ORDER BY `qrID` DESC LIMIT 3')->fetch_all(MYSQLI_ASSOC);
csCheck($csCodes() === $csHeld + 3 && count(array_filter($csLeft, static function (array $csOne): bool {
    return $csOne['deletedAt'] !== null && $csOne['qrPayload'] === '' && $csOne['qrOptions'] === '{}' && $csOne['qrInputData'] === null
        && $csOne['contentSealed'] === null && $csOne['requestIP'] === null && $csOne['userAgent'] === null;
})) === 3, 'each leaves an empty record, set aside (decision 0120)');

// 🧯 A redraw whose update fails keeps the picture the record points at.
$csFailUuid = $csMake('csfail' . bin2hex(random_bytes(6)), false);
$csCall('POST', 'save', ['uuid' => $csFailUuid]);
$csFailBefore = csRow($csDb, $csFailUuid);
$csDb->query("CREATE TRIGGER `cs_refuse_update` BEFORE UPDATE ON `tblQRCodes` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
foreach (['plain' => '0', 'encrypted' => '1'] as $csName => $csState) {
    $csSwitch($csState);
    $csAnswer = $csCall('PATCH', 'qrcodes/' . $csFailUuid, ['customization' => ['format' => 'svg']]);
    csCheck($csAnswer['status'] === 500 && (array) glob($csQr . DIRECTORY_SEPARATOR . $csFailUuid . '.*') === [$csFolder . $csFailBefore['qrFilePath']], $csName . ': the update failed, the old picture is kept and the new one removed (' . $csAnswer['status'] . ')');
}
$csDb->query('DROP TRIGGER `cs_refuse_update`');
// ✅ When the update DID happen, the old picture is the spare one.
$csNewPath = (string) saveQRToFile('new', $csFailUuid, 'svg');
$csDb->query("UPDATE `tblQRCodes` SET `qrFilePath` = 'qrcodes/" . $csDb->real_escape_string($csFailUuid) . ".svg' WHERE `qrID` = " . (int) $csFailBefore['qrID']);
qrPatchTidyAfterError((int) $csFailBefore['qrID'], (string) realpath($csNewPath), (string) realpath($csFolder . $csFailBefore['qrFilePath']));
csCheck(is_file($csNewPath) && !is_file($csFolder . $csFailBefore['qrFilePath']), 'an update that happened keeps the new picture and removes the old one');
unlink($csNewPath);

// 📍 No stored path: the old picture is found where downloads look for it.
$csSwitch('0');
$csDb->query('DELETE FROM `tblAPIRateLog`');
$csNoPath = $csMake('csnopath' . bin2hex(random_bytes(6)), false);
$csCall('POST', 'save', ['uuid' => $csNoPath]);
$csSwitch('1');
$csDb->query("UPDATE `tblQRCodes` SET `qrFilePath` = NULL WHERE `qrUUID` = '" . $csDb->real_escape_string($csNoPath) . "'");
$csAnswer = $csCall('PATCH', 'qrcodes/' . $csNoPath, ['customization' => ['fg_color' => '#002200']]);
csCheck($csAnswer['status'] === 200 && !is_file($csQr . DIRECTORY_SEPARATOR . $csNoPath . '.png'), 'a record with no stored path: its readable picture is removed too (' . $csAnswer['status'] . ')');

// 🏁 A plain redraw finishing while another copy switches the same record.
$csSwitch('0');
$csDb->query('DELETE FROM `tblAPIRateLog`');
$csStyleRace = $csMake('cssrace' . bin2hex(random_bytes(6)), false);
$csCall('POST', 'save', ['uuid' => $csStyleRace]);
$csSwitch('1');
$csOther2 = new mysqli(csEnv('HOST'), csEnv('USER'), csEnv('PASS'), $csDbName, (int) $csPort);
$csOther2->begin_transaction();
$csOther2->query("UPDATE `tblQRCodes` SET `qrOptions` = JSON_SET(`qrOptions`, '$.fg_color', '#123456') WHERE `qrUUID` = '" . $csOther2->real_escape_string($csStyleRace) . "'");
$csHandle = curl_init('http://' . $csMain['address'] . '/api/v1/qrcodes/' . $csStyleRace);
curl_setopt_array($csHandle, [CURLOPT_CUSTOMREQUEST => 'PATCH', CURLOPT_HTTPHEADER => $csHeaders, CURLOPT_POSTFIELDS => (string) json_encode(['customization' => ['bg_color' => '#fefefe']]), CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '']);
$csMulti = curl_multi_init();
curl_multi_add_handle($csMulti, $csHandle);
$csWaitUntil = microtime(true) + 3;
do {
    curl_multi_exec($csMulti, $csRunning);
    curl_multi_select($csMulti, 0.05);
} while ($csRunning > 0 && microtime(true) < $csWaitUntil);
$csOther2->commit();
do {
    curl_multi_exec($csMulti, $csRunning);
    curl_multi_select($csMulti, 0.05);
} while ($csRunning > 0);
$csStatus = (int) curl_getinfo($csHandle, CURLINFO_RESPONSE_CODE);
curl_multi_remove_handle($csMulti, $csHandle);
curl_multi_close($csMulti);
$csRaced = csRow($csDb, $csStyleRace);
csCheck($csStatus === 409 && $csRaced['contentSealed'] === null && str_contains((string) $csRaced['qrOptions'], '#123456'), 'the style changed meanwhile: nothing is switched and the other change stays (' . $csStatus . ')');

// 🧹 Erasure removes every picture named for a code, recorded or not.
$csStray = csRow($csDb, $csStyleRace);
$csDb->query('UPDATE `tblQRCodes` SET `deletedAt` = NOW() WHERE `qrID` = ' . (int) $csStray['qrID']);
$csNamed = [$csQr . DIRECTORY_SEPARATOR . $csStyleRace . '.svg', $csQr . DIRECTORY_SEPARATOR . $csStyleRace . '.0a1b2c3d.png.sealed'];
$csNotNamed = $csQr . DIRECTORY_SEPARATOR . $csStyleRace . '.png.bak';
foreach (array_merge($csNamed, [$csNotNamed]) as $csFile) {
    file_put_contents($csFile, 'stray');
}
dynamicQrRemovePictureFiles([(int) $csStray['qrID']]);
csCheck(!is_file($csNamed[0]) && !is_file($csNamed[1]) && is_file($csNotNamed), 'exactly-named files are removed, others are left');
unlink($csNotNamed);

// 🏁 Two UNENCRYPTED redraws at once: one good picture, and it is the one the
//    saved style describes.
$csSwitch('0');
$csDb->query('DELETE FROM `tblAPIRateLog`');
$csPlainRace = $csMake('csplainrace' . bin2hex(random_bytes(6)), false);
$csCall('POST', 'save', ['uuid' => $csPlainRace]);
$csSecondServer = csServer($csContentKeys, $csDbName, $csKeyText);
$csStatuses     = [];
for ($csRound = 0; $csRound < 8; $csRound++) {
    $csDb->query('DELETE FROM `tblAPIRateLog`');
    $csMulti   = curl_multi_init();
    $csHandles = [];
    foreach ([$csMain, $csSecondServer] as $csIndex => $csUsed) {
        $csHandle = curl_init('http://' . $csUsed['address'] . '/api/v1/qrcodes/' . $csPlainRace);
        curl_setopt_array($csHandle, [
            CURLOPT_CUSTOMREQUEST  => 'PATCH',
            CURLOPT_HTTPHEADER     => $csHeaders,
            CURLOPT_POSTFIELDS     => (string) json_encode(['customization' => ['fg_color' => '#0000' . ($csRound + 1) . ($csIndex * 8)]]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY          => '',
        ]);
        curl_multi_add_handle($csMulti, $csHandle);
        $csHandles[] = $csHandle;
    }
    do {
        curl_multi_exec($csMulti, $csRunning);
        curl_multi_select($csMulti, 0.05);
    } while ($csRunning > 0);
    foreach ($csHandles as $csHandle) {
        $csStatuses[] = (int) curl_getinfo($csHandle, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($csMulti, $csHandle);
    }
    curl_multi_close($csMulti);
    $csRowNow  = csRow($csDb, $csPlainRace);
    $csFiles   = (array) glob($csQr . DIRECTORY_SEPARATOR . $csPlainRace . '.*');
    $csOptions = json_decode((string) $csRowNow['qrOptions'], true);
    $csPixels  = imagecreatefromstring((string) file_get_contents($csFolder . $csRowNow['qrFilePath']));
    $csColours = [];
    for ($csAt = 0; $csAt < imagesx($csPixels); $csAt += 4) {
        $csPixel = imagecolorsforindex($csPixels, imagecolorat($csPixels, $csAt, intdiv(imagesy($csPixels), 3)));
        $csColours[sprintf('#%02x%02x%02x', $csPixel['red'], $csPixel['green'], $csPixel['blue'])] = true;
    }
    csCheck($csFiles === [$csFolder . $csRowNow['qrFilePath']] && isset($csColours[$csOptions['fg_color']]), 'unencrypted: two redraws at once leave one picture, drawn in the saved style (round ' . ($csRound + 1) . ')');
}
csCheck(array_diff($csStatuses, [200, 409]) === [] && in_array(200, $csStatuses, true), 'each answered done or changed meanwhile: ' . implode(' ', $csStatuses));
itWebServerStop($csSecondServer['server']);
unlink($csSecondServer['log']);

// 🧯 A failed unencrypted redraw in the SAME format leaves the good picture as
//    it was.
$csRowNow = csRow($csDb, $csPlainRace);
$csBytes  = (string) file_get_contents($csFolder . $csRowNow['qrFilePath']);
$csDb->query("CREATE TRIGGER `cs_refuse_update` BEFORE UPDATE ON `tblQRCodes` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
$csAnswer = $csCall('PATCH', 'qrcodes/' . $csPlainRace, ['customization' => ['fg_color' => '#440000']]);
$csDb->query('DROP TRIGGER `cs_refuse_update`');
csCheck($csAnswer['status'] === 500 && file_get_contents($csFolder . $csRowNow['qrFilePath']) === $csBytes && count((array) glob($csQr . DIRECTORY_SEPARATOR . $csPlainRace . '.*')) === 1, 'a failed redraw in the same format leaves the good picture untouched (' . $csAnswer['status'] . ')');

// 💾 A picture that cannot be moved into place leaves nothing behind.
$csBlockedId = generateUUIDv4();
mkdir($csQr . DIRECTORY_SEPARATOR . $csBlockedId . '.png');
csCheck(saveQRToFile('bytes', $csBlockedId, 'png') === null && count((array) glob($csQr . DIRECTORY_SEPARATOR . $csBlockedId . '.*')) === 1, 'a picture that cannot be put in place is not kept, and its temporary file is removed');
rmdir($csQr . DIRECTORY_SEPARATOR . $csBlockedId . '.png');

// 🧹 Leftovers of an erased code are tried again until the folder has been
//    looked at and is clear of ALL of them.
$csErasedRow = csRow($csDb, $csPlainRace);
$csLeftovers = ['.svg', '.0a1b2c3d.png', '.0a1b2c3d.jpg.tmp', '.1a1b2c3d.png.sealed'];
foreach ($csLeftovers as $csEnd) {
    file_put_contents($csQr . DIRECTORY_SEPARATOR . $csPlainRace . $csEnd, 'left');
}
$csDb->query("UPDATE `tblQRCodes` SET `deletedAt` = NOW(), `qrPayload` = '', `qrOptions` = '{}' WHERE `qrID` = " . (int) $csErasedRow['qrID']);
$csLogged = static function () use ($csDb): int {
    return (int) $csDb->query("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` LIKE '%could not be listed%' OR `errorDetail` LIKE '%could not be listed%'")->fetch_row()[0];
};
$csLoggedBefore = $csLogged();
$csBlock();
dynamicQrRetryErasedPictureFiles();
$csUnblock();
csCheck(csRow($csDb, $csPlainRace)['qrFilePath'] === $csErasedRow['qrFilePath'] && $csLogged() > $csLoggedBefore, 'the folder cannot be listed: the record keeps its mark, and it is logged');
dynamicQrRetryErasedPictureFiles();
csCheck((array) glob($csQr . DIRECTORY_SEPARATOR . $csPlainRace . '.*') === [] && csRow($csDb, $csPlainRace)['qrFilePath'] === null, 'the retry removes every leftover, then forgets the mark');
$csUnsaved2 = $csMake('csmark' . bin2hex(random_bytes(6)), false);
$csDb->query("UPDATE `tblQRCodes` SET `qrFilePath` = NULL, `qrOutputFormat` = 'PNG' WHERE `qrUUID` = '" . $csDb->real_escape_string($csUnsaved2) . "'");
getDB()->begin_transaction();
accountEraseCodeContent($csUserId, false);
getDB()->commit();
csCheck(csRow($csDb, $csUnsaved2)['qrFilePath'] === 'qrcodes/' . $csUnsaved2 . '.png', 'an erasure marks a record that named no picture, so one cut off half-way is finished later');
dynamicQrRetryErasedPictureFiles();
csCheck((array) glob($csQr . DIRECTORY_SEPARATOR . $csUnsaved2 . '.*') === [] && csRow($csDb, $csUnsaved2)['qrFilePath'] === null, 'and it is');

// 🔗 A new dynamic picture that cannot be linked is not left lying about.
$csFreshCode = static function () use ($csDynId): array {
    return fetchRedirectRowById($csDynId);
};
$csDrawn = dynamicQrDrawPictureLocked($csFreshCode(), buildCustomizationFromRequest(['format' => 'png']));
csCheck($csDrawn['success'] === true, 'the dynamic code has a picture again');
$csLinkedId   = (int) $csFreshCode()['qrID'];
$csFilesNow   = (array) glob($csQr . DIRECTORY_SEPARATOR . '*.*');
$csHighest    = (int) $csDb->query('SELECT MAX(`qrID`) FROM `tblQRCodes`')->fetch_row()[0];
$csDb->query("CREATE TRIGGER `cs_refuse_link` BEFORE UPDATE ON `tblQRRedirects` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
$csAgain = dynamicQrDrawPictureLocked($csFreshCode(), buildCustomizationFromRequest(['format' => 'png']));
$csDb->query('DROP TRIGGER `cs_refuse_link`');
$csSpareRow = $csDb->query('SELECT * FROM `tblQRCodes` WHERE `qrID` > ' . $csHighest)->fetch_assoc();
csCheck($csAgain['success'] === false && (int) $csFreshCode()['qrID'] === $csLinkedId && (array) glob($csQr . DIRECTORY_SEPARATOR . '*.*') === $csFilesNow, 'linking failed: the earlier picture stays, the new file is removed');
csCheck(is_array($csSpareRow) && $csSpareRow['deletedAt'] !== null && $csSpareRow['qrPayload'] === '' && $csSpareRow['qrFilePath'] === null, 'and the new record is set aside');
csCheck(dynamicQrUnlinkedPictureIsLinkedAfterAll($csDynId, (string) $csDrawn['uuid']) === true && (int) $csFreshCode()['qrID'] === $csLinkedId
    && (int) $csDb->query('SELECT COUNT(*) FROM `tblQRCodes` WHERE `deletedAt` IS NULL AND `qrID` = ' . $csLinkedId)->fetch_row()[0] === 1, 'a link that did happen is found, and nothing is removed');

// 🔁 A new picture whose earlier one cannot be removed at that moment (a folder
//    stands in its place): the record is emptied and marked at once, and the
//    every-minute job finishes it. Readable and encrypted alike.
foreach (['0', '1'] as $csOn) {
    $csSwitch($csOn);
    dynamicQrDrawPictureLocked($csFreshCode(), buildCustomizationFromRequest(['format' => 'png']));
    $csOldId   = (int) $csFreshCode()['qrID'];
    $csOldRow  = $csDb->query('SELECT * FROM `tblQRCodes` WHERE `qrID` = ' . $csOldId)->fetch_assoc();
    $csOldFile = $csFolder . $csOldRow['qrFilePath'];
    unlink($csOldFile);
    mkdir($csOldFile);
    $csDrawn = dynamicQrDrawPictureLocked($csFreshCode(), buildCustomizationFromRequest(['format' => 'png']));
    rmdir($csOldFile);
    file_put_contents($csOldFile, 'left');
    $csGone = $csDb->query('SELECT * FROM `tblQRCodes` WHERE `qrID` = ' . $csOldId)->fetch_assoc();
    csCheck($csDrawn['success'] === true && $csGone['deletedAt'] !== null && $csGone['qrPayload'] === '' && $csGone['qrOptions'] === '{}' && $csGone['contentSealed'] === null
        && $csGone['contentKeyID'] === null && $csGone['qrFilePath'] === $csOldRow['qrFilePath'], 'a replaced picture is emptied as it is set aside and keeps its mark (encryption ' . $csOn . ')');
    dynamicQrRetryErasedPictureFiles();
    $csGone = $csDb->query('SELECT * FROM `tblQRCodes` WHERE `qrID` = ' . $csOldId)->fetch_assoc();
    $csNow  = $csDb->query('SELECT * FROM `tblQRCodes` WHERE `qrID` = ' . (int) $csFreshCode()['qrID'])->fetch_assoc();
    csCheck(!file_exists($csOldFile) && $csGone['qrFilePath'] === null && $csNow['deletedAt'] === null && is_file($csFolder . $csNow['qrFilePath']), 'the retry removes it, and the new picture stays');
}

// 🎨 Decision 0113: a dynamic code's saved style is encrypted.
$csDb->query("UPDATE `tblSubscriptionPlans` SET `featuresJSON` = JSON_SET(`featuresJSON`, '$.dynamic_qr', TRUE), `limitsJSON` = JSON_SET(`limitsJSON`, '$.dynamic_codes', 20)");
$csStyleWord = 'csstyle' . bin2hex(random_bytes(6));
$csStyle     = json_encode(['frame_style' => 'banner-bottom', 'frame_label' => $csStyleWord]);
$csSwitch('0');
$csPlainCode = dynamicQrReserveRow($csUserId, 'https://example.com/style-plain', null, (string) $csStyle);
$csSwitch('1');
$csMadeCode  = dynamicQrReserveRow($csUserId, 'https://example.com/style-sealed', null, (string) $csStyle);
$csStyleOf   = static function (int $csId) use ($csDb): string {
    return (string) $csDb->query('SELECT `styleJSON` FROM `tblQRRedirects` WHERE `redirectID` = ' . $csId)->fetch_row()[0];
};
csCheck($csPlainCode['ok'] === true && $csMadeCode['ok'] === true, 'two dynamic codes are recorded (' . ($csMadeCode['errorCode'] ?? '') . ($csPlainCode['errorCode'] ?? '') . ')');
$csPlainId = (int) $csPlainCode['row']['redirectID'];
$csSealId  = (int) $csMadeCode['row']['redirectID'];
csCheck($csStyleOf($csPlainId) === $csStyle && str_starts_with($csStyleOf($csSealId), 'cs1:main:') && !str_contains($csStyleOf($csSealId), $csStyleWord), 'with the switch on the style is stored encrypted');
csCheck(dynamicQrStyleTextOf($csPlainId) === $csStyle && dynamicQrStyleTextOf($csSealId) === $csStyle, 'and both forms read back');
$csExport = csExportText($csUserId);
csCheck(substr_count($csExport, $csStyleWord) === 2, '"Download my data" shows both');
$csSealedText = $csStyleOf($csSealId);
$csDb->query("UPDATE `tblQRRedirects` SET `styleJSON` = CONCAT(LEFT(`styleJSON`, 60), 'AAAA', SUBSTRING(`styleJSON`, 65)) WHERE `redirectID` = " . $csSealId);
$csThrew = false;
try {
    dynamicQrStyleTextOf($csSealId);
} catch (ContentStoreException $e) {
    $csThrew = true;
}
csCheck($csThrew && substr_count(csExportText($csUserId), '"style_could_not_be_read":true') === 1, 'a damaged style is refused, and marked in the download, not read as no style');
$csStmt = $csDb->prepare('UPDATE `tblQRRedirects` SET `styleJSON` = ? WHERE `redirectID` = ?');
$csMoved = str_replace('cs1:main:', 'cs1:gone:', $csSealedText);
$csStmt->bind_param('si', $csMoved, $csSealId);
$csStmt->execute();
csCheck(accountExportBuffered($csUserId) === null, 'a key this copy does not hold: the download is refused');

// 🚦 A key name in use that this copy does not hold keeps the switch off.
csCheck(str_contains(contentStoreSwitchOnProblem(), '"gone"'), 'a style\'s unknown key name refuses the switch');
$csStmt->bind_param('si', $csSealedText, $csSealId);
$csStmt->execute();
csCheck(contentStoreSwitchOnProblem() === '', 'put right, the switch may be turned on');
$csDb->query("UPDATE `tblQRCodes` SET `contentKeyID` = 'other' WHERE `qrUUID` = '" . $csDb->real_escape_string($csNoPath) . "'");
csCheck(str_contains(contentStoreSwitchOnProblem(), '"other"'), 'a record\'s unknown key name refuses it too');
$csDb->query("UPDATE `tblQRCodes` SET `contentKeyID` = 'main' WHERE `qrUUID` = '" . $csDb->real_escape_string($csNoPath) . "'");
$csSwitch('0');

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
