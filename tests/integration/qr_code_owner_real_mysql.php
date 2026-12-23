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
 *   - on a database without upgrade 0046 codes are still made and recorded;
 *   - a key works only while its account is active, is not changed by being
 *     refused, and works again afterwards; a key with no account is unaffected
 *     (#229).
 * Nothing is sent anywhere. The picture files it makes are removed.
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
foreach (['maker', 'other'] as $qoWho) {
    $qoHash  = password_hash($qoPassword, PASSWORD_ARGON2ID);
    $qoEmail = $qoWho . '@example.test';
    $qoStmt  = $qoDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES (?, ?, 'active', NOW())");
    $qoStmt->bind_param('ss', $qoEmail, $qoHash);
    $qoStmt->execute();
    $qoUsers[$qoWho] = (int) $qoStmt->insert_id;
}
$qoKeys = [];
foreach (['makerA' => 'maker', 'makerB' => 'maker', 'other' => 'other'] as $qoName => $qoWho) {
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

echo 'D. Upgrade 0046 not applied yet' . PHP_EOL;
$qoDb->query('ALTER TABLE `tblQRCodes` DROP INDEX `idx_qr_made_by`, DROP COLUMN `madeByUserID`');
$qoOld = $qoGenerate($qoWithKey('makerA'), $qoNone);
$qoRecord = qoRow($qoDb, "SELECT `apiKeyID` FROM `tblQRCodes` WHERE `qrUUID` = '" . $qoDb->real_escape_string($qoOld) . "'");
qoCheck((int) ($qoRecord['apiKeyID'] ?? 0) === $qoKeys['makerA']['id'], 'the code is still made and records the key');
qoCheck($qoDownload('makerA', $qoOld) === 200, 'and downloads');
qoCheck($qoSave($qoWithKey('makerA'), $qoOld, $qoNone) === 201, 'and saves');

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
