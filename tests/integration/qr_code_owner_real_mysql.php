<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: who owns a code (#228)
 * ==============================================================================
 *
 * Path: tests/integration/qr_code_owner_real_mysql.php
 *
 * Over real HTTP (PHP's built-in server, human_check_http_router.php) against a
 * real MySQL or MariaDB server:
 *   - a code made with a key records the account and the key, takes no
 *     saved-codes place, and another account's key gets "not found" on
 *     download and on save; the maker (any of its keys) can do both;
 *   - a signed-in website visitor's code is recorded to them;
 *   - an anonymous visitor's code has no owner and behaves as before;
 *   - the activity log says who acted;
 *   - "Download my data" lists unsaved codes, and erasing removes them;
 *   - a key-made code with no recorded maker belongs to the key's account;
 *   - erasing blanks every code's content and removes its picture, keeping a
 *     shared file, another account's code and a kept dynamic code;
 *   - a code being made while the account is erased is not recorded;
 *   - on a database without upgrade 0046 codes are still made and recorded;
 *   - a key works only while its account is active, is not changed by being
 *     refused, and works again afterwards; a key with no account is unaffected
 *     (#229).
 * Also: a save during an erasure is refused; an erasure does not lock other
 * people's unsaved codes; a picture that cannot be removed keeps its path and
 * is retried; a record removes only its own file; no record means no picture
 * file; a dynamic code's link cannot blank another account's code; a name or
 * avatar is not changed on an account that is not active.
 * Nothing is sent anywhere. The picture files it makes are removed. When run
 * as root it uses `chattr +i` to make a file unremovable.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_owner CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/qr_code_owner_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#228)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$qoSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function qoEnv(string $qoKey): string
{
    $qoValue = getenv('CUERCODE_IT_DB_' . $qoKey);
    if ($qoValue === false) {
        return '';
    }
    return $qoValue;
}

$qoBase = qoEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $qoBase) !== 1 || qoEnv('HOST') === '' || qoEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$qoDbName = $qoBase . '_owner';
$qoPort   = qoEnv('PORT');
if ($qoPort === '') {
    $qoPort = '3306';
}
$qoKeyText = bin2hex(random_bytes(16));
define('DB_HOST', qoEnv('HOST'));
define('DB_PORT', (int) $qoPort);
define('DB_USER', qoEnv('USER'));
define('DB_PASS', qoEnv('PASS'));
define('DB_NAME', $qoDbName);
define('ENCRYPTION_KEY', $qoKeyText);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$qoDb = new mysqli(qoEnv('HOST'), qoEnv('USER'), qoEnv('PASS'), '', (int) $qoPort);
$qoDb->query('DROP DATABASE IF EXISTS `' . $qoDbName . '`');
$qoDb->query('CREATE DATABASE `' . $qoDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$qoDb->select_db($qoDbName);
$qoDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $qoSqlFile) {
    $qoDb->multi_query((string) file_get_contents($qoSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $qoSqlFile));
    do {
        $qoStored = $qoDb->store_result();
        if ($qoStored instanceof mysqli_result) {
            $qoStored->free();
        }
    } while ($qoDb->more_results() && $qoDb->next_result());
}

require_once $qoSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';

// 🧱 install.sql is the starting point; the upgrades add the newer columns.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
$qoUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
// 🔑 #236: a key follows its account's plan, so give the Free plan room for the calls below.
$qoDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 500, '$.api_rate_limit_per_day', 5000) WHERE `planKey` = 'free'");
require_once CUERCODE_FUNCTIONS_DIR . 'fn_request_actor.php';
if (qrMadeByColumnReady() !== true) {
    fwrite(STDERR, 'Upgrade 0046 did not apply: ' . json_encode($qoUpgrade) . PHP_EOL);
    exit(1);
}

$qoFailed = 0;
$qoMade   = [];

/**
 * 📝 Record one check and print it.
 */
function qoCheck(bool $qoPassed, string $qoWhat): void
{
    if ($qoPassed) {
        echo '    ok   ' . $qoWhat . PHP_EOL;
    } else {
        $GLOBALS['qoFailed']++;
        echo '    FAIL ' . $qoWhat . PHP_EOL;
    }
}

/**
 * 🔤 One row from the test database.
 *
 * @return array<string, mixed>
 */
function qoRow(mysqli $qoDb, string $qoSql): array
{
    $qoRow = $qoDb->query($qoSql)->fetch_assoc();
    if (!is_array($qoRow)) {
        return [];
    }
    return $qoRow;
}

/**
 * 🌐 One request; cookies are kept in the given jar.
 *
 * @param array<int, string>    $qoHeaders
 * @param array<string, string> $qoJar
 * @return array{status: int, body: string, json: array<string, mixed>}
 */
function qoRequest(string $qoMethod, string $qoUrl, array $qoHeaders, ?string $qoBody, array &$qoJar): array
{
    if ($qoJar !== []) {
        $qoPairs = [];
        foreach ($qoJar as $qoName => $qoValue) {
            $qoPairs[] = $qoName . '=' . $qoValue;
        }
        $qoHeaders[] = 'Cookie: ' . implode('; ', $qoPairs);
    }
    $qoHttp = ['method' => $qoMethod, 'header' => implode("\r\n", $qoHeaders), 'ignore_errors' => true, 'timeout' => 60];
    if ($qoBody !== null) {
        $qoHttp['content'] = $qoBody;
    }
    $qoAnswer = (string) file_get_contents($qoUrl, false, stream_context_create(['http' => $qoHttp]));
    $qoStatus = 0;
    foreach ($http_response_header as $qoLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $qoLine, $qoMatch) === 1) {
            $qoStatus = (int) $qoMatch[1];
        }
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $qoLine, $qoMatch) === 1) {
            $qoJar[$qoMatch[1]] = $qoMatch[2];
        }
    }
    $qoJson = json_decode($qoAnswer, true);
    if (!is_array($qoJson)) {
        $qoJson = [];
    }
    return ['status' => $qoStatus, 'body' => $qoAnswer, 'json' => $qoJson];
}

// 👥 Two accounts; the first has two keys, the second one. All scopes.
$qoPassword = 'Correct-Horse-' . bin2hex(random_bytes(6));
$qoUsers    = [];
foreach (['maker', 'other', 'other2', 'spare'] as $qoWho) {
    $qoHash  = password_hash($qoPassword, PASSWORD_ARGON2ID);
    $qoEmail = $qoWho . '@example.test';
    $qoStmt  = $qoDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES (?, ?, 'active', NOW())");
    $qoStmt->bind_param('ss', $qoEmail, $qoHash);
    $qoStmt->execute();
    $qoUsers[$qoWho] = (int) $qoStmt->insert_id;
}
$qoKeys = [];
foreach (['makerA' => 'maker', 'makerB' => 'maker', 'other' => 'other', 'other2' => 'other2', 'spare' => 'spare'] as $qoName => $qoWho) {
    $qoRaw    = 'cuercode_' . bin2hex(random_bytes(20));
    $qoHash   = hashAPIKey($qoRaw);
    $qoPrefix = substr($qoRaw, 0, 12);
    $qoScopes = '["generate","download","save","qrcodes:read","qrcodes:write","bulk"]';
    $qoStmt   = $qoDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 500, 5000)');
    $qoStmt->bind_param('ssis', $qoHash, $qoPrefix, $qoUsers[$qoWho], $qoScopes);
    $qoStmt->execute();
    $qoKeys[$qoName] = ['raw' => $qoRaw, 'id' => (int) $qoStmt->insert_id];
}

// 🖥️ The web server.
$qoSocket = stream_socket_server('tcp://127.0.0.1:0');
$qoAddress = (string) stream_socket_get_name($qoSocket, false);
fclose($qoSocket);
$qoLog = (string) tempnam(sys_get_temp_dir(), 'cuer-owner-');
$qoServerEnv = getenv();
$qoServerEnv['CUERCODE_IT_HC_DB'] = $qoDbName;
$qoServerEnv['CUERCODE_IT_ENCRYPTION_KEY'] = $qoKeyText;
$qoServerEnv['CUERCODE_DEV_SITE_COPY'] = 'live';
$qoServer = itWebServerStart(['-S', $qoAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $qoLog, $qoServerEnv);
if ($qoServer === null) {
    fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
    exit(1);
}
$qoBaseUrl = 'http://' . $qoAddress;
// ⏳ Wait until it is listening.
$qoDeadline = microtime(true) + 20;
while (!itWebServerAnswers($qoAddress) && microtime(true) < $qoDeadline) {
    usleep(50000);
}

$qoGenerate = static function (array $qoHeaders, array &$qoJar) use ($qoBaseUrl, &$qoMade): string {
    $qoHeaders[] = 'Content-Type: application/json';
    $qoAnswer = qoRequest('POST', $qoBaseUrl . '/api/v1/generate', $qoHeaders, '{"type":"url","input":{"url":"https://example.com/"}}', $qoJar);
    $qoUuid = '';
    if (isset($qoAnswer['json']['data']['uuid'])) {
        $qoUuid = (string) $qoAnswer['json']['data']['uuid'];
        $qoMade[] = $qoUuid;
    } else {
        echo '    generate answered ' . $qoAnswer['status'] . ' ' . substr($qoAnswer['body'], 0, 300) . PHP_EOL;
    }
    return $qoUuid;
};
$qoWithKey = static function (string $qoName) use ($qoKeys): array {
    return ['X-API-Key: ' . $qoKeys[$qoName]['raw']];
};
$qoNone = [];

echo 'A. A code made with a key' . PHP_EOL;
$qoUuid = $qoGenerate($qoWithKey('makerA'), $qoNone);
$qoRecord = qoRow($qoDb, "SELECT `userID`, `madeByUserID`, `apiKeyID` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoUuid) . "'");
qoCheck($qoRecord !== [] && $qoRecord['userID'] === null, 'it is not in saved codes');
qoCheck((int) ($qoRecord['madeByUserID'] ?? 0) === $qoUsers['maker'], 'the account is recorded');
qoCheck((int) ($qoRecord['apiKeyID'] ?? 0) === $qoKeys['makerA']['id'], 'the key is recorded');
$qoList = qoRequest('GET', $qoBaseUrl . '/api/v1/qrcodes', $qoWithKey('makerA'), null, $qoNone);
qoCheck(($qoList['json']['data']['pagination']['total'] ?? ($qoList['json']['data']['total'] ?? null)) === 0, 'no saved-codes place is used');
$qoDownload = static function (string $qoWho, string $qoCode) use ($qoBaseUrl, $qoWithKey, &$qoNone): int {
    return qoRequest('GET', $qoBaseUrl . '/api/v1/download/' . $qoCode, $qoWithKey($qoWho), null, $qoNone)['status'];
};
$qoSave = static function (array $qoHeaders, string $qoCode, array &$qoJar) use ($qoBaseUrl): int {
    $qoHeaders[] = 'Content-Type: application/json';
    $qoAnswer = qoRequest('POST', $qoBaseUrl . '/api/v1/save', $qoHeaders, json_encode(['uuid' => $qoCode]), $qoJar);
    if ($qoAnswer['status'] !== 404) {
        echo '    (save answered ' . $qoAnswer['status'] . ' ' . (string) ($qoAnswer['json']['error_code'] ?? '') . ')' . PHP_EOL;
    }
    return $qoAnswer['status'];
};
qoCheck($qoDownload('other', $qoUuid) === 404, "another account's key: download is not found");
qoCheck($qoSave($qoWithKey('other'), $qoUuid, $qoNone) === 404, "another account's key: save is not found");
qoCheck($qoDownload('makerA', $qoUuid) === 200, 'the key that made it downloads it');
qoCheck($qoDownload('makerB', $qoUuid) === 200, "the same account's other key downloads it");
qoCheck($qoSave($qoWithKey('makerB'), $qoUuid, $qoNone) === 201, 'the maker saves it');
qoCheck($qoDownload('other', $qoUuid) === 404, 'after saving, another account still cannot');
$qoLogRow = qoRow($qoDb, "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `activityType` = 'api_call' AND `userID` = " . $qoUsers['maker']);
qoCheck((int) ($qoLogRow['n'] ?? 0) > 0, 'the activity log names the account');

echo 'B. A signed-in website visitor, and an anonymous one' . PHP_EOL;
$qoVisit = static function (array &$qoJar) use ($qoBaseUrl): array {
    $qoPage = qoRequest('GET', $qoBaseUrl . '/', [], null, $qoJar);
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $qoPage['body'], $qoMatch) !== 1) {
        return ['X-CSRF-Token: missing'];
    }
    return ['X-CSRF-Token: ' . $qoMatch[1]];
};
$qoAnonJar = [];
$qoAnonHeaders = $qoVisit($qoAnonJar);
$qoAnonUuid = $qoGenerate($qoAnonHeaders, $qoAnonJar);
$qoRecord = qoRow($qoDb, "SELECT `userID`, `madeByUserID`, `apiKeyID` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoAnonUuid) . "'");
qoCheck($qoRecord !== [] && $qoRecord['userID'] === null && $qoRecord['madeByUserID'] === null && $qoRecord['apiKeyID'] === null, 'anonymous: nothing is recorded');
qoCheck(qoRequest('GET', $qoBaseUrl . '/api/v1/download/' . $qoAnonUuid, $qoAnonHeaders, null, $qoAnonJar)['status'] === 200, 'anonymous: they download it as before');

$qoJar = [];
$qoHeaders = $qoVisit($qoJar);
$qoLogin = qoRequest('POST', $qoBaseUrl . '/api/v1/auth/login', array_merge($qoHeaders, ['Content-Type: application/json']), json_encode(['email' => 'other@example.test', 'password' => $qoPassword]), $qoJar);
qoCheck($qoLogin['status'] === 200, 'sign in (answered ' . $qoLogin['status'] . ')');
$qoHeaders = $qoVisit($qoJar);
$qoMine = $qoGenerate($qoHeaders, $qoJar);
$qoRecord = qoRow($qoDb, "SELECT `userID`, `madeByUserID` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoMine) . "'");
qoCheck((int) ($qoRecord['madeByUserID'] ?? 0) === $qoUsers['other'] && $qoRecord['userID'] === null, 'signed in: recorded to them, not saved');
qoCheck(qoRequest('GET', $qoBaseUrl . '/api/v1/download/' . $qoMine, $qoHeaders, null, $qoJar)['status'] === 200, 'signed in: they download it');
qoCheck($qoDownload('makerA', $qoMine) === 404, 'signed in: another account cannot');
qoCheck($qoSave($qoWithKey('makerA'), $qoAnonUuid, $qoNone) === 201, 'an anonymous code can still be saved by whoever has its id (as before)');

echo 'B2. A key follows its account (#229)' . PHP_EOL;
$qoKeyRow = 'SELECT `isActive`, `lastUsedAt`, `apiKeyHash` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $qoKeys['makerA']['id'];
$qoDb->query('UPDATE `tblAPIKeys` SET `lastUsedAt` = NULL WHERE `apiKeyID` = ' . $qoKeys['makerA']['id']);
$qoBefore = qoRow($qoDb, $qoKeyRow);
$qoAuthRoute = static function (string $qoWho) use ($qoBaseUrl, $qoWithKey, &$qoNone): int {
    $qoHeaders = array_merge($qoWithKey($qoWho), ['Content-Type: application/json']);
    return qoRequest('POST', $qoBaseUrl . '/api/v1/auth/logout', $qoHeaders, '{}', $qoNone)['status'];
};
foreach (['suspended', 'pending', 'deleted'] as $qoStatus) {
    $qoDb->query("UPDATE `tblUsers` SET `status` = '" . $qoStatus . "' WHERE `userID` = " . $qoUsers['maker']);
    // ⏱️ #230: refused keys count against this address; start each round clean.
    $qoDb->query('DELETE FROM `tblAPIRateLog`');
    $qoAnswer = qoRequest('GET', $qoBaseUrl . '/api/v1/download/' . $qoUuid, $qoWithKey('makerA'), null, $qoNone);
    qoCheck($qoAnswer['status'] === 401 && ($qoAnswer['json']['error_code'] ?? '') === 'INVALID_API_KEY', $qoStatus . ': the key is refused');
    qoCheck($qoDownload('makerB', $qoUuid) === 401, $qoStatus . ": so is the account's other key");
    qoCheck($qoAuthRoute('makerA') === 403, $qoStatus . ': refused on the sign-in routes too');
}
qoCheck(qoRow($qoDb, $qoKeyRow) === $qoBefore, 'the refused key is not changed');
qoCheck($qoDownload('other', $qoMine) === 200, "another account's key still works");
$qoDb->query("UPDATE `tblUsers` SET `status` = 'active' WHERE `userID` = " . $qoUsers['maker']);
qoCheck($qoDownload('makerA', $qoUuid) === 200, 'active again: the same key works');
$qoDb->query('UPDATE `tblAPIKeys` SET `userID` = NULL WHERE `apiKeyID` = ' . $qoKeys['makerB']['id']);
qoCheck($qoAuthRoute('makerB') === 200, 'a key with no account still works');
$qoDb->query('UPDATE `tblAPIKeys` SET `userID` = ' . $qoUsers['maker'] . ' WHERE `apiKeyID` = ' . $qoKeys['makerB']['id']);

echo 'C. Download my data, and erasing' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';
$qoExportText = '';
accountExportWrite($qoUsers['other'], static function (string $qoPiece) use (&$qoExportText): void {
    $qoExportText .= $qoPiece;
});
$qoExport = (array) json_decode($qoExportText, true);
qoCheck(in_array($qoMine, array_column($qoExport['unsaved_qr_codes'] ?? [], 'uuid'), true), 'the unsaved code is in the data download');
$qoErase = qoRequest('POST', $qoBaseUrl . '/api/v1/account/erase', array_merge($qoHeaders, ['Content-Type: application/json']), json_encode(['current_password' => $qoPassword, 'confirm' => true]), $qoJar);
qoCheck($qoErase['status'] === 200, 'erase (answered ' . $qoErase['status'] . ' ' . substr($qoErase['body'], 0, 200) . ')');
$qoRecord = qoRow($qoDb, "SELECT `deletedAt` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoMine) . "'");
qoCheck(($qoRecord['deletedAt'] ?? null) !== null, 'the unsaved code is deleted with the account');

echo 'E. A code made with a key before upgrade 0046 (no recorded maker)' . PHP_EOL;
$qoSql = static function (string $qoQuery) use ($qoDb): void {
    $qoDb->query($qoQuery);
};
$qoLegacy = $qoGenerate($qoWithKey('makerA'), $qoNone);
$qoSql("UPDATE `tblQRCodes` SET `madeByUserID` = NULL WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoLegacy) . "'");
qoCheck($qoDownload('other2', $qoLegacy) === 404, "another account: download is not found");
qoCheck($qoSave($qoWithKey('other2'), $qoLegacy, $qoNone) === 404, 'another account: save is not found');
qoCheck(qoRequest('GET', $qoBaseUrl . '/api/v1/download/' . $qoLegacy, $qoAnonHeaders, null, $qoAnonJar)['status'] === 404, 'an anonymous visitor: not found');
qoCheck($qoDownload('makerB', $qoLegacy) === 200, "the key's account downloads it");
$qoSql('UPDATE `tblAPIKeys` SET `userID` = NULL WHERE `apiKeyID` = ' . $qoKeys['makerA']['id']);
qoCheck($qoDownload('makerB', $qoLegacy) === 404, 'a key with no account: refused');
qoCheck($qoSave($qoWithKey('makerB'), $qoLegacy, $qoNone) === 404, 'and cannot be saved');
$qoSql('UPDATE `tblAPIKeys` SET `userID` = ' . $qoUsers['maker'] . ' WHERE `apiKeyID` = ' . $qoKeys['makerA']['id']);
qoCheck($qoSave($qoWithKey('makerB'), $qoLegacy, $qoNone) === 201, "the key's account saves it");

echo 'F. Erasing blanks content and removes pictures' . PHP_EOL;
$qoRowOf = static function (string $qoCode) use ($qoDb): array {
    return qoRow($qoDb, "SELECT * FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoCode) . "'");
};
$qoFileOf = static function (string $qoCode) use ($qoSiteRoot): array {
    return (array) glob($qoSiteRoot . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . $qoCode . '.*');
};
$qoMadeByMaker = [];
foreach (['saved', 'unsaved', 'legacy', 'deleted', 'shared', 'dynamic'] as $qoKind) {
    $qoMadeByMaker[$qoKind] = $qoGenerate($qoWithKey('makerA'), $qoNone);
}
$qoSql("UPDATE `tblQRCodes` SET `qrInputData` = '{\"password\":\"hunter2\"}', `qrPayload` = 'WIFI:P:hunter2;;' WHERE `apiKeyID` = " . $qoKeys['makerA']['id']);
qoCheck($qoSave($qoWithKey('makerA'), $qoMadeByMaker['saved'], $qoNone) === 201, 'set-up: one is saved');
$qoSql("UPDATE `tblQRCodes` SET `madeByUserID` = NULL WHERE `qrUUID` = '" . $qoMadeByMaker['legacy'] . "'");
$qoSql("UPDATE `tblQRCodes` SET `deletedAt` = NOW() WHERE `qrUUID` = '" . $qoMadeByMaker['deleted'] . "'");
// 🔗 Another account's live record using the same stored picture.
$qoTheirs = $qoGenerate($qoWithKey('other2'), $qoNone);
$qoSql("UPDATE `tblQRCodes` SET `qrFilePath` = '" . $qoDb->real_escape_string((string) $qoRowOf($qoMadeByMaker['shared'])['qrFilePath']) . "' WHERE `qrUUID` = '" . $qoTheirs . "'");
// 🔗 A dynamic code the member keeps working.
$qoPicture = $qoRowOf($qoMadeByMaker['dynamic']);
$qoSql("UPDATE `tblQRCodes` SET `qrTypeID` = (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url' LIMIT 1) WHERE `qrID` = " . (int) $qoPicture['qrID']);
$qoSql("INSERT INTO `tblQRRedirects` (`redirectUUID`, `ownerUserID`, `qrID`, `destinationURL`, `shortCode`, `syncState`, `isActive`) VALUES (UUID(), " . $qoUsers['maker'] . ', ' . (int) $qoPicture['qrID'] . ", 'https://example.com/kept', 'kept1', 'active', 1)");
$qoExportText = '';
accountExportWrite($qoUsers['maker'], static function (string $qoPiece) use (&$qoExportText): void {
    $qoExportText .= $qoPiece;
});
$qoUnsaved = array_column(((array) json_decode($qoExportText, true))['unsaved_qr_codes'] ?? [], 'uuid');
qoCheck(in_array($qoMadeByMaker['unsaved'], $qoUnsaved, true) && in_array($qoMadeByMaker['legacy'], $qoUnsaved, true), 'the data download lists unsaved codes, older key-made ones too');
qoCheck(!in_array($qoMadeByMaker['dynamic'], $qoUnsaved, true), "a dynamic code's picture is not listed there");
foreach (['saved', 'unsaved', 'legacy'] as $qoKind) {
    qoCheck($qoFileOf($qoMadeByMaker[$qoKind]) !== [], 'set-up: the ' . $qoKind . ' picture file is there');
}
$qoErased = eraseUserAccount($qoUsers['maker'], $qoPassword, true, 'keep_forever');
qoCheck($qoErased['success'] === true, 'erase (' . $qoErased['message'] . ')');
foreach ($qoMadeByMaker as $qoKind => $qoCode) {
    $qoRecord = $qoRowOf($qoCode);
    qoCheck(
        $qoRecord['deletedAt'] !== null && $qoRecord['qrPayload'] === '' && $qoRecord['qrInputData'] === null
            && $qoRecord['qrOptions'] === '{}' && $qoRecord['qrLabel'] === null && $qoRecord['qrFilePath'] === null,
        $qoKind . ': set aside and blank'
    );
    if ($qoKind === 'shared') {
        qoCheck($qoFileOf($qoCode) !== [], 'shared: the file another live record uses is kept');
    } else {
        qoCheck($qoFileOf($qoCode) === [], $qoKind . ': the picture file is gone');
    }
}
$qoRecord = qoRow($qoDb, "SELECT `destinationURL`, `isActive` FROM `tblQRRedirects` WHERE `shortCode` = 'kept1'");
qoCheck(($qoRecord['destinationURL'] ?? '') === 'https://example.com/kept' && (int) $qoRecord['isActive'] === 1, 'the kept dynamic code still has its destination');
$qoRecord = $qoRowOf($qoTheirs);
qoCheck($qoRecord['deletedAt'] === null && $qoRecord['qrPayload'] !== '', "another account's code is untouched");

echo 'G. A code being made while the account is erased' . PHP_EOL;
$qoCount = static function () use ($qoDb): int {
    return (int) qoRow($qoDb, 'SELECT COUNT(*) AS `n` FROM `tblQRCodes`')['n'];
};
$qoFilesNow = static function () use ($qoSiteRoot): int {
    return count((array) glob($qoSiteRoot . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*'));
};
$qoBefore = $qoCount();
$qoBeforeFiles = $qoFilesNow();
// 🔒 Hold the account row as an erasure does, send a request, then finish.
$qoDb->begin_transaction();
$qoSql("UPDATE `tblUsers` SET `status` = 'deleted' WHERE `userID` = " . $qoUsers['other2']);
$qoBody = '{"type":"url","input":{"url":"https://example.com/"}}';
$qoClient = stream_socket_client('tcp://' . $qoAddress);
fwrite($qoClient, "POST /api/v1/generate HTTP/1.1\r\nHost: " . $qoAddress . "\r\nX-API-Key: " . $qoKeys['other2']['raw']
    . "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($qoBody) . "\r\nConnection: close\r\n\r\n" . $qoBody);
sleep(3);
qoCheck($qoCount() === $qoBefore, 'the request is waiting for the erasure');
$qoDb->commit();
stream_set_timeout($qoClient, 60);
$qoAnswer = (string) stream_get_contents($qoClient);
fclose($qoClient);
qoCheck(str_contains(substr($qoAnswer, 0, 20), ' 20'), 'the request is answered (' . substr($qoAnswer, 0, 20) . ')');
qoCheck($qoCount() === $qoBefore, 'no code is recorded for the erased account');
qoCheck($qoFilesNow() === $qoBeforeFiles, 'and no picture is kept');

// 👤 A fresh active account with one key, for the sections below.
$qoNewAccount = static function (string $qoWho) use ($qoDb, $qoPassword, &$qoUsers, &$qoKeys): int {
    $qoHash  = password_hash($qoPassword, PASSWORD_ARGON2ID);
    $qoEmail = $qoWho . '@example.test';
    $qoStmt  = $qoDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES (?, ?, 'active', NOW())");
    $qoStmt->bind_param('ss', $qoEmail, $qoHash);
    $qoStmt->execute();
    $qoUsers[$qoWho] = (int) $qoStmt->insert_id;
    $qoRaw    = 'cuercode_' . bin2hex(random_bytes(20));
    $qoHash   = hashAPIKey($qoRaw);
    $qoPrefix = substr($qoRaw, 0, 12);
    $qoScopes = '["generate","download","save","qrcodes:read","qrcodes:write","bulk"]';
    $qoStmt   = $qoDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 500, 5000)');
    $qoStmt->bind_param('ssis', $qoHash, $qoPrefix, $qoUsers[$qoWho], $qoScopes);
    $qoStmt->execute();
    $qoKeys[$qoWho] = ['raw' => $qoRaw, 'id' => (int) $qoStmt->insert_id];
    return $qoUsers[$qoWho];
};
$qoKeyHeader = static function (string $qoName) use (&$qoKeys): array {
    return ['X-API-Key: ' . $qoKeys[$qoName]['raw']];
};

echo 'H. A code saved while the account is erased' . PHP_EOL;
$qoSaver = $qoNewAccount('saver');
$qoFree  = $qoGenerate($qoAnonHeaders, $qoAnonJar);
$qoDb->begin_transaction();
$qoSql("UPDATE `tblUsers` SET `status` = 'deleted' WHERE `userID` = " . $qoSaver);
$qoBody = json_encode(['uuid' => $qoFree]);
$qoClient = stream_socket_client('tcp://' . $qoAddress);
fwrite($qoClient, "POST /api/v1/save HTTP/1.1\r\nHost: " . $qoAddress . "\r\nX-API-Key: " . $qoKeys['saver']['raw']
    . "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($qoBody) . "\r\nConnection: close\r\n\r\n" . $qoBody);
sleep(3);
$qoDb->commit();
stream_set_timeout($qoClient, 60);
$qoAnswer = (string) stream_get_contents($qoClient);
fclose($qoClient);
qoCheck(str_contains(substr($qoAnswer, 0, 20), ' 409'), 'the save is refused as a conflict (' . trim(substr($qoAnswer, 0, 20)) . ')');
qoCheck($qoRowOf($qoFree)['userID'] === null, 'no live code is left under the deleted account');

echo "I. Erasing one account does not lock other people's unsaved codes" . PHP_EOL;
$qoHeavy = $qoNewAccount('heavy');
$qoFill  = $qoDb->prepare("INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `qrPayload`, `qrOptions`, `qrOutputFormat`, `userID`, `madeByUserID`) SELECT UUID(), MIN(`typeID`), 'x', '{}', 'png', ?, ? FROM `tblQRCodeTypes`");
$qoNobody = null;
$qoDb->begin_transaction();
for ($qoI = 0; $qoI < 3000; $qoI++) {
    // Mostly this member's unsaved codes and other people's saved ones.
    $qoOwner = null;
    $qoMaker = null;
    if ($qoI % 3 === 0) {
        $qoMaker = $qoHeavy;
    } elseif ($qoI % 3 === 1) {
        $qoOwner = $qoUsers['spare'];
    }
    $qoFill->bind_param('ii', $qoOwner, $qoMaker);
    $qoFill->execute();
}
$qoDb->commit();
$qoDb->query('ANALYZE TABLE `tblQRCodes`')->free();
$qoBystander = (int) qoRow($qoDb, 'SELECT `qrID` AS `n` FROM `tblQRCodes` WHERE `qrPayload` = \'x\' AND `userID` IS NULL AND `madeByUserID` IS NULL ORDER BY `qrID` LIMIT 1 OFFSET 500')['n'];
getDB()->begin_transaction();
dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE', 'i', [$qoHeavy])->close();
$qoBlanked = accountEraseCodeContent($qoHeavy, true);
qoCheck(count($qoBlanked) === 1000, 'their 1000 codes are blanked (' . count($qoBlanked) . ')');
$qoDb->query('SET SESSION innodb_lock_wait_timeout = 2');
$qoFree = true;
try {
    $qoDb->query("UPDATE `tblQRCodes` SET `qrLabel` = 'mine' WHERE `qrID` = " . $qoBystander);
} catch (mysqli_sql_exception $qoE) {
    $qoFree = false;
}
getDB()->rollback();
qoCheck($qoFree, "someone else's unsaved code can still be changed during the erasure");
$qoSql('DELETE FROM `tblQRCodes` WHERE `madeByUserID` = ' . $qoHeavy . " OR `qrPayload` = 'x'");

echo 'J. A picture that cannot be removed is remembered and retried' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
$qoFolder = $qoSiteRoot . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes';
$qoFiles  = $qoNewAccount('files');
$qoStuck  = $qoGenerate($qoKeyHeader('files'), $qoNone);
$qoPath   = $qoFileOf($qoStuck)[0] ?? '';
$qoLock = static function (bool $qoOn) use ($qoPath, $qoFolder): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        // Root ignores folder permissions, so the file itself is made unremovable.
        exec('chattr ' . ($qoOn ? '+i ' : '-i ') . escapeshellarg($qoPath));
    } else {
        chmod($qoFolder, $qoOn ? 0555 : 0755);
    }
};
$qoStuckId = (int) $qoRowOf($qoStuck)['qrID'];
$qoLogged  = static function () use ($qoDb, $qoStuckId): int {
    return (int) qoRow($qoDb, "SELECT COUNT(*) AS `n` FROM `tblErrorLog` WHERE CONCAT_WS(' ', `errorTitle`, `errorDetail`) LIKE '%qrID: " . $qoStuckId . "%'")['n'];
};
$qoLock(true);
$qoErased = eraseUserAccount($qoFiles, $qoPassword, true);
qoCheck($qoErased['success'] === true, 'erase (' . $qoErased['message'] . ')');
clearstatcache();
qoCheck(is_file($qoPath), 'set-up: the file could not be removed');
qoCheck($qoRowOf($qoStuck)['qrFilePath'] !== null, 'its path is kept');
qoCheck($qoLogged() > 0, 'the failure is logged by record number');
$qoLock(false);
// 📁 The whole folder unreachable: nothing is forgotten.
rename($qoFolder, $qoFolder . '.away');
dynamicQrRemovePictureFiles([$qoStuckId]);
qoCheck($qoRowOf($qoStuck)['qrFilePath'] !== null, 'folder unreachable: the path is kept');
rename($qoFolder . '.away', $qoFolder);
if (function_exists('dynamicQrRetryErasedPictureFiles')) {
    dynamicQrRetryErasedPictureFiles();
}
clearstatcache();
qoCheck(!is_file($qoPath) && $qoRowOf($qoStuck)['qrFilePath'] === null, 'the retry removes the file and forgets the path');

// ⏱️ The real every-minute job does the retry too: put the picture and its
//    path back, then run the job in its own PHP.
file_put_contents($qoPath, 'x');
$qoSql("UPDATE `tblQRCodes` SET `qrFilePath` = 'qrcodes/" . basename($qoPath) . "' WHERE `qrID` = " . $qoStuckId);
$qoJob = '';
foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'ENCRYPTION_KEY'] as $qoConstant) {
    $qoJob .= 'define(' . var_export($qoConstant, true) . ', ' . var_export(constant($qoConstant), true) . ');';
}
$qoJob .= '$_SERVER["argv"] = ["job", "--quiet"]; require ' . var_export(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php', true) . ';';
putenv('CUERCODE_DEV_SITE_COPY=live');
$qoJobOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($qoJob) . ' 2>&1', $qoJobOutput, $qoJobExit);
clearstatcache();
qoCheck(!is_file($qoPath) && $qoRowOf($qoStuck)['qrFilePath'] === null, 'the every-minute job retries it (exit ' . $qoJobExit . ' ' . substr(implode(' ', $qoJobOutput), 0, 200) . ')');

echo "J2. A record only removes its own file" . PHP_EOL;
$qoLive = $qoGenerate($qoKeyHeader('spare'), $qoNone);
$qoGone = $qoGenerate($qoKeyHeader('spare'), $qoNone);
$qoLiveFile = $qoFileOf($qoLive)[0] ?? '';
// The set-aside record names the live record's file, spelled differently.
$qoSql("UPDATE `tblQRCodes` SET `deletedAt` = NOW(), `qrFilePath` = '" . $qoDb->real_escape_string($qoLiveFile) . "' WHERE `qrUUID` = '" . $qoGone . "'");
dynamicQrRemovePictureFiles([(int) $qoRowOf($qoGone)['qrID']]);
clearstatcache();
qoCheck(is_file($qoLiveFile), "another record's file is not removed");

echo 'K. No record, no picture' . PHP_EOL;
foreach (['INSERT' => 'the record cannot be written', 'UPDATE' => 'its path cannot be recorded'] as $qoWhen => $qoWhat) {
    $qoDb->query('CREATE TRIGGER `qo_refuse` BEFORE ' . $qoWhen . " ON `tblQRCodes` FOR EACH ROW SIGNAL SQLSTATE '45000'");
    foreach (['generate' => '{"type":"url","input":{"url":"https://example.com/"}}', 'barcode' => '{"symbology":"code128","data":"HELLO123"}'] as $qoRoute => $qoBody) {
        $qoBefore = count((array) glob($qoFolder . DIRECTORY_SEPARATOR . '*.*'));
        $qoAnswer = qoRequest('POST', $qoBaseUrl . '/api/v1/' . $qoRoute, array_merge($qoKeyHeader('spare'), ['Content-Type: application/json']), $qoBody, $qoNone);
        qoCheck($qoAnswer['status'] < 300, $qoRoute . ', ' . $qoWhat . ': still answered (' . $qoAnswer['status'] . ')');
        qoCheck(count((array) glob($qoFolder . DIRECTORY_SEPARATOR . '*.*')) === $qoBefore, $qoRoute . ', ' . $qoWhat . ': no picture is kept');
    }
    $qoDb->query('DROP TRIGGER `qo_refuse`');
}

echo "L. A dynamic code linked to another account's picture" . PHP_EOL;
$qoLinker = $qoNewAccount('linker');
$qoNotMine = [];
foreach (['saved', 'unsaved'] as $qoKind) {
    $qoNotMine[$qoKind] = $qoGenerate($qoKeyHeader('spare'), $qoNone);
}
qoCheck($qoSave($qoKeyHeader('spare'), $qoNotMine['saved'], $qoNone) === 201, "set-up: one is saved by its own account");
foreach ($qoNotMine as $qoKind => $qoCode) {
    $qoSql("INSERT INTO `tblQRRedirects` (`redirectUUID`, `ownerUserID`, `qrID`, `destinationURL`, `shortCode`, `syncState`, `isActive`) VALUES (UUID(), " . $qoLinker . ', ' . (int) $qoRowOf($qoCode)['qrID'] . ", 'https://example.com/l', 'link" . $qoKind . "', 'active', 1)");
}
$qoErased = eraseUserAccount($qoLinker, $qoPassword, true, 'keep_forever');
qoCheck($qoErased['success'] === true, 'erase (' . $qoErased['message'] . ')');
foreach ($qoNotMine as $qoKind => $qoCode) {
    $qoRecord = $qoRowOf($qoCode);
    qoCheck($qoRecord['deletedAt'] === null && $qoRecord['qrPayload'] !== '' && $qoFileOf($qoCode) !== [], $qoKind . ": another account's code is untouched");
}

echo 'M. An account that is not active keeps its name and picture' . PHP_EOL;
$qoStill = $qoNewAccount('still');
qoCheck(updateUserDisplayName($qoStill, 'Sam') && updateUserDisplayName($qoStill, 'Sam') && setUserAvatarPath($qoStill, null), 'active: saved, and saving the same again succeeds');
foreach (['suspended', 'deleted'] as $qoStatus) {
    $qoSql("UPDATE `tblUsers` SET `status` = '" . $qoStatus . "' WHERE `userID` = " . $qoStill);
    qoCheck(!updateUserDisplayName($qoStill, 'Other') && !setUserAvatarPath($qoStill, 'avatars/' . $qoStill . '.png'), $qoStatus . ': refused');
    $qoRecord = qoRow($qoDb, 'SELECT `displayName`, `avatarPath` FROM `tblUsers` WHERE `userID` = ' . $qoStill);
    qoCheck($qoRecord['displayName'] === 'Sam' && $qoRecord['avatarPath'] === null, $qoStatus . ': nothing changed');
}

echo 'D. Upgrade 0046 not applied yet' . PHP_EOL;
$qoDb->query('ALTER TABLE `tblQRCodes` DROP INDEX `idx_qr_made_by`, DROP COLUMN `madeByUserID`');
$qoOld = $qoGenerate($qoWithKey('spare'), $qoNone);
$qoRecord = qoRow($qoDb, "SELECT `apiKeyID` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoOld) . "'");
qoCheck((int) ($qoRecord['apiKeyID'] ?? 0) === $qoKeys['spare']['id'], 'the code is still made and records the key');
qoCheck($qoDownload('spare', $qoOld) === 200, 'and downloads');
qoCheck($qoSave($qoWithKey('spare'), $qoOld, $qoNone) === 201, 'and saves');

echo 'H. A wrong key, and dates as the API sends them (#230)' . PHP_EOL;
$qoBadKey = ['X-API-Key: cuercode_' . str_repeat('0', 40)];
// ⏱️ Earlier sections used up the anonymous allowance for this address.
$qoDb->query('DELETE FROM `tblAPIRateLog`');
foreach (['/api/v1/types', '/api/v1/formats'] as $qoPath) {
    $qoAnswer = qoRequest('GET', $qoBaseUrl . $qoPath, $qoBadKey, null, $qoNone);
    qoCheck($qoAnswer['status'] === 401 && ($qoAnswer['json']['error_code'] ?? '') === 'INVALID_API_KEY', 'a wrong key on ' . $qoPath . ' is 401 (answered ' . $qoAnswer['status'] . ')');
    qoCheck(qoRequest('GET', $qoBaseUrl . $qoPath, [], null, $qoNone)['status'] === 200, 'no key on ' . $qoPath . ' is still answered');
}
$qoAnswer = qoRequest('POST', $qoBaseUrl . '/api/v1/bulk-generate', array_merge($qoBadKey, ['Content-Type: application/json']), '{"items":[{"type":"url","input":{"url":"https://example.com/"}}]}', $qoNone);
qoCheck($qoAnswer['status'] === 401 && ($qoAnswer['json']['error_code'] ?? '') === 'INVALID_API_KEY', 'a wrong key on /bulk-generate is 401 (answered ' . $qoAnswer['status'] . ')');
qoCheck(qoRequest('GET', $qoBaseUrl . '/api/v1/health', $qoBadKey, null, $qoNone)['status'] === 200, '/health ignores a wrong key');
// 📌 A code is made and saved for the date check.
$qoDatedCode = $qoGenerate($qoWithKey('spare'), $qoNone);
qoCheck($qoSave($qoWithKey('spare'), $qoDatedCode, $qoNone) === 201, 'a code to read the date of is saved');
$qoAnswer = qoRequest('GET', $qoBaseUrl . '/api/v1/qrcodes', $qoWithKey('spare'), null, $qoNone);
$qoCreated = (string) ($qoAnswer['json']['data']['items'][0]['created_at'] ?? '');
$qoStored = (string) (qoRow($qoDb, "SELECT `createdAt` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoDatedCode) . "'")['createdAt'] ?? '');
qoCheck($qoStored !== '' && $qoCreated === str_replace(' ', 'T', $qoStored) . '+00:00', 'a saved code\'s date is the stored UTC time as RFC 3339 (' . $qoCreated . ')');
// 🕰️ The test's own connection may not be in UTC, so the website's is asked.
$qoUtcNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));
qoCheck(abs($qoUtcNow->getTimestamp() - (int) strtotime($qoCreated)) < 600, '...and it is the time now, in UTC');

// 🧹 Stop the server, remove the pictures made and the database.
itWebServerStop($qoServer);
foreach ($qoMade as $qoCode) {
    foreach (glob($qoSiteRoot . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . $qoCode . '.*') as $qoFile) {
        unlink($qoFile);
    }
}
$qoDb->query('DROP DATABASE `' . $qoDbName . '`');
if ($qoFailed > 0) {
    echo $qoFailed . ' check(s) failed. Server log: ' . $qoLog . PHP_EOL;
    exit(1);
}
unlink($qoLog);
echo 'All checks passed.' . PHP_EOL;
exit(0);
