<?php

/**
 * ==============================================================================
 * 🗄️ CueRCode - Real-database check: when an API key ends (#236)
 * ==============================================================================
 *
 * Path: tests/integration/api_key_expiry_real_mysql.php
 *
 * Over real HTTP (PHP's own web server) and a throwaway database, with the
 * clock moved by changing dates (decisions 0107, 0119 and 0120):
 *   A. Before upgrade 0060 everything is as it was: a key unused for years
 *      works, replacing one stops the old secret at once, and revoking works.
 *   B. After it, a key last used 3 years ago and one never used both work and
 *      end 12 months after the upgrade.
 *   C. A key used in month 11 works in month 22; one unused for 12 months is
 *      refused by the API and by the test sites' gate, is marked and kept, and
 *      never works again by itself. Calls are counted, once each.
 *   D. Replacing: both secrets work and share one allowance and one place;
 *      after 7 days only the new one works; replacing twice leaves the first
 *      old secret to its own end; it never passes a fixed end date.
 *   E. "Stop now", revoking, a password reset and erasure stop both, also when
 *      a reset runs at the same moment as a replacement.
 *   F. A key that has ended can be replaced; only the new secret works.
 *   G. The two settings: shorter ends keys at once (after a tick that says how
 *      many), longer never wakes one, 0 days stops the old secret at once.
 *   H. The every-minute step, and what a test site may not mark.
 *
 * Nothing is sent anywhere.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_keys CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *     CUERCODE_DEV_SITE_COPY=live \
 *       php tests/integration/api_key_expiry_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         web/CueRCode.net/_functions/fn_api_key_expiry.php
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$keSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function keEnv(string $keKey): string
{
    $keValue = getenv('CUERCODE_IT_DB_' . $keKey);
    if ($keValue === false) {
        return '';
    }
    return $keValue;
}

$keBase = keEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $keBase) !== 1 || keEnv('HOST') === '' || keEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$keDbName = $keBase . '_keyends';
$kePort   = keEnv('PORT');
if ($kePort === '') {
    $kePort = '3306';
}
$keKeyText = bin2hex(random_bytes(16));
define('DB_HOST', keEnv('HOST'));
define('DB_PORT', (int) $kePort);
define('DB_USER', keEnv('USER'));
define('DB_PASS', keEnv('PASS'));
define('DB_NAME', $keDbName);
define('ENCRYPTION_KEY', $keKeyText);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$keDb = new mysqli(keEnv('HOST'), keEnv('USER'), keEnv('PASS'), '', (int) $kePort);
$keDb->query('DROP DATABASE IF EXISTS `' . $keDbName . '`');
$keDb->query('CREATE DATABASE `' . $keDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$keDb->select_db($keDbName);
$keDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $keSqlFile) {
    $keDb->multi_query((string) file_get_contents($keSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $keSqlFile));
    do {
        $keStored = $keDb->store_result();
        if ($keStored instanceof mysqli_result) {
            $keStored->free();
        }
    } while ($keDb->more_results() && $keDb->next_result());
}

require_once $keSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_accounts.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_keys.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_auth.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php';

// 🧱 Every upgrade except 0060 first: the real files, copied to a folder of our own.
$keFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuer-keyends-' . bin2hex(random_bytes(6));
mkdir($keFolder);
foreach ((array) glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $keFile) {
    if (!str_contains((string) $keFile, '0060_api_key_expiry')) {
        copy((string) $keFile, $keFolder . DIRECTORY_SEPARATOR . basename((string) $keFile));
    }
}

/**
 * 🧱 Apply the upgrades in a folder, or stop.
 */
$keUpgradeFrom = static function (string $keFrom): void {
    $keUpgrade = migrationRun(getDB(), 'apply', 'test', $keFrom, migrationDefaultInstallSqlPath());
    if (!isset($keUpgrade['status']) || $keUpgrade['status'] !== 'ok') {
        fwrite(STDERR, 'The database upgrades did not apply: ' . json_encode($keUpgrade) . PHP_EOL);
        exit(1);
    }
    recordColumnReady('', '', true);
};
$keUpgradeFrom($keFolder);

$keFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function keCheck(bool $kePassed, string $keWhat): void
{
    if ($kePassed) {
        echo '    ok   ' . $keWhat . PHP_EOL;
    } else {
        $GLOBALS['keFailed']++;
        echo '    FAIL ' . $keWhat . PHP_EOL;
    }
}

/**
 * 🔢 One value from the test database ('' for none).
 */
function keValue(string $keSql): string
{
    $keRow = $GLOBALS['keDb']->query($keSql)->fetch_row();
    if (!is_array($keRow)) {
        return '';
    }
    return (string) $keRow[0];
}

/**
 * 🌐 One request; cookies are kept in the given jar; redirects are not followed.
 *
 * @param array<int, string>    $keHeaders
 * @param array<string, string> $keJar
 * @return array{status: int, body: string, code: string, headers: array<string, string>}
 */
function keRequest(string $keMethod, string $keUrl, array $keHeaders, ?string $keBody, array &$keJar): array
{
    if ($keJar !== []) {
        $kePairs = [];
        foreach ($keJar as $keName => $keValue) {
            $kePairs[] = $keName . '=' . $keValue;
        }
        $keHeaders[] = 'Cookie: ' . implode('; ', $kePairs);
    }
    $keHttp = ['method' => $keMethod, 'header' => implode("\r\n", $keHeaders), 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($keBody !== null) {
        $keHttp['content'] = $keBody;
    }
    $keAnswer = (string) file_get_contents($keUrl, false, stream_context_create(['http' => $keHttp]));
    $keStatus = 0;
    $keBack   = [];
    foreach ($http_response_header as $keLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $keLine, $keMatch) === 1) {
            $keStatus = (int) $keMatch[1];
        } elseif (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $keLine, $keMatch) === 1) {
            $keJar[$keMatch[1]] = $keMatch[2];
        } elseif (preg_match('/^([^:]+):\s*(.*)$/', $keLine, $keMatch) === 1) {
            $keBack[strtolower($keMatch[1])] = $keMatch[2];
        }
    }
    $keCode = '';
    $keJson = json_decode($keAnswer, true);
    if (is_array($keJson) && isset($keJson['error_code'])) {
        $keCode = (string) $keJson['error_code'];
    }
    return ['status' => $keStatus, 'body' => $keAnswer, 'code' => $keCode, 'headers' => $keBack];
}

// 👥 A Global Admin, and members on the Free plan.
$kePassword = 'Correct-Horse-' . bin2hex(random_bytes(6));
$keHash     = password_hash($kePassword, PASSWORD_ARGON2ID);
$keUsers    = [];
foreach (['admin', 'member', 'plain'] as $keWho) {
    $keEmail = $keWho . '@example.test';
    $keRole  = null;
    if ($keWho === 'admin') {
        $keRole = 1;
    }
    $keStmt = $keDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `roleID`, `status`, `emailVerifiedAt`) VALUES (?, ?, ?, 'active', NOW())");
    $keStmt->bind_param('ssi', $keEmail, $keHash, $keRole);
    $keStmt->execute();
    $keUsers[$keWho] = (int) $keStmt->insert_id;
}
$keMember = $keUsers['member'];

/**
 * 🔑 A key for an account, with the numbers it would have been made with.
 *
 * @return array{raw: string, id: int}
 */
$keMakeKey = static function (int $keUserID, int $keMin, int $keDay) use ($keDb): array {
    $keRaw    = 'cuercode_' . bin2hex(random_bytes(20));
    $keHashed = hashAPIKey($keRaw);
    $kePrefix = substr($keRaw, 0, 12);
    $keStmt   = $keDb->prepare("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, 'IT key', ?, '[\"generate\",\"preview\"]', ?, ?)");
    $keStmt->bind_param('ssiii', $keHashed, $kePrefix, $keUserID, $keMin, $keDay);
    $keStmt->execute();
    return ['raw' => $keRaw, 'id' => (int) $keStmt->insert_id];
};

// 🖥️ The web server.
$keLogs  = [];
$keServe = static function (array $keExtra) use ($keDbName, $keKeyText, &$keLogs): array {
    $keSocket  = stream_socket_server('tcp://127.0.0.1:0');
    $keAddress = (string) stream_socket_get_name($keSocket, false);
    fclose($keSocket);
    $keLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-keyends-');
    $keLogs[] = $keLog;
    $keEnvironment = getenv();
    $keEnvironment['CUERCODE_IT_HC_DB']          = $keDbName;
    $keEnvironment['CUERCODE_IT_ENCRYPTION_KEY'] = $keKeyText;
    $keEnvironment['CUERCODE_DEV_SITE_COPY']     = 'live';
    $keServer = itWebServerStart(['-S', $keAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $keLog, array_merge($keEnvironment, $keExtra));
    if ($keServer === null) {
        fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
        exit(1);
    }
    $keDeadline = microtime(true) + 20;
    while (!itWebServerAnswers($keAddress) && microtime(true) < $keDeadline) {
        usleep(50000);
    }
    return [$keServer, 'http://' . $keAddress];
};
[$keServer, $keUrl] = $keServe([]);
$keNone = [];

/**
 * 🔑 Call the API with a key: "200", or the status and code.
 */
$keTry = static function (string $keRaw) use ($keUrl, $keDb, &$keNone): string {
    $keDb->query('DELETE FROM `tblAPIRateLog`');
    $keAnswer = keRequest('GET', $keUrl . '/api/v1/types', ['X-API-Key: ' . $keRaw], null, $keNone);
    if ($keAnswer['status'] === 200) {
        return '200';
    }
    return $keAnswer['status'] . ' ' . $keAnswer['code'];
};

/**
 * 🚪 Does the test sites' gate know who this key belongs to?
 */
$keGate = static function (string $keRaw): bool {
    return siteCopyApiKeyOwner($keRaw) !== null;
};

/**
 * 🎫 Sign in on the real page and return the cookies.
 *
 * @return array<string, string>
 */
$keSignIn = static function (string $keWho) use ($keUrl, $keDb, $kePassword): array {
    $keDb->query('DELETE FROM `tblAPIRateLog`');
    $keJar  = [];
    $kePage = keRequest('GET', $keUrl . '/login/', [], null, $keJar);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $kePage['body'], $keMatch);
    $keAnswer = keRequest('POST', $keUrl . '/login/', ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . $keUrl], http_build_query([
        'login_submit' => '1', 'email' => $keWho . '@example.test', 'password' => $kePassword, 'csrf_token' => $keMatch[1],
    ]), $keJar);
    if (!in_array($keAnswer['status'], [302, 303], true)) {
        keCheck(false, $keWho . ' signs in (' . $keAnswer['status'] . ')');
    }
    return $keJar;
};

/**
 * 🌐 A signed-in call to the JSON API.
 *
 * @return array{status: int, code: string, json: array<string, mixed>}
 */
$keApi = static function (string $keMethod, string $kePath, ?array $keBody, array &$keJar) use ($keUrl, $keDb): array {
    $keDb->query('DELETE FROM `tblAPIRateLog`');
    $kePage = keRequest('GET', $keUrl . '/', [], null, $keJar);
    preg_match('/name="csrf-token"\s+content="([^"]+)"/', $kePage['body'], $keMatch);
    $keText = null;
    if ($keBody !== null) {
        $keText = (string) json_encode($keBody);
    }
    $keAnswer = keRequest($keMethod, $keUrl . '/api/v1' . $kePath, ['X-CSRF-Token: ' . $keMatch[1], 'Content-Type: application/json'], $keText, $keJar);
    $keJson   = json_decode($keAnswer['body'], true);
    if (!is_array($keJson)) {
        $keJson = [];
    }
    return ['status' => $keAnswer['status'], 'code' => $keAnswer['code'], 'json' => $keJson];
};

/**
 * 🕰️ Let time pass for some keys: every date they have moves back.
 */
$keAge = static function (string $keInterval, string $keWhich) use ($keDb): void {
    $keSet = [];
    foreach (['unusedCountFrom', 'unusedExpiresAt', 'lastUsedAt', 'expiresAt', 'createdAt', 'expiredAt', 'deactivatedAt'] as $keColumn) {
        $keSet[] = '`' . $keColumn . '` = DATE_SUB(`' . $keColumn . '`, INTERVAL ' . $keInterval . ')';
    }
    $keDb->query('UPDATE `tblAPIKeys` SET ' . implode(', ', $keSet) . ' WHERE ' . $keWhich);
};

/**
 * 🧹 Start a section with no keys in the way: switch the member's off.
 */
$keClear = static function () use ($keDb, $keMember): void {
    $keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `userID` = ' . $keMember);
};

$keJar = $keSignIn('member');

echo 'A. Before upgrade 0060' . PHP_EOL;
$keOld   = $keMakeKey($keMember, 30, 2000);
$keNever = $keMakeKey($keMember, 30, 2000);
$keDb->query('UPDATE `tblAPIKeys` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 4 YEAR), `lastUsedAt` = DATE_SUB(NOW(), INTERVAL 3 YEAR) WHERE `apiKeyID` = ' . $keOld['id']);
$keDb->query('UPDATE `tblAPIKeys` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 4 YEAR) WHERE `apiKeyID` = ' . $keNever['id']);
keCheck($keTry($keOld['raw']) === '200' && $keTry($keNever['raw']) === '200', 'old keys work');
$keDb->query('UPDATE `tblAPIKeys` SET `lastUsedAt` = DATE_SUB(NOW(), INTERVAL 3 YEAR) WHERE `apiKeyID` = ' . $keOld['id']);
$keDb->query('UPDATE `tblAPIKeys` SET `lastUsedAt` = NULL WHERE `apiKeyID` = ' . $keNever['id']);
$keFixed = $keMakeKey($keMember, 30, 2000);
$keDb->query('UPDATE `tblAPIKeys` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE `apiKeyID` = ' . $keFixed['id']);
keCheck(str_starts_with($keTry($keFixed['raw']), '401') && !$keGate($keFixed['raw']) && $keGate($keOld['raw']), 'a fixed end date still counts, for the API and the gate');
$keTurn   = $keMakeKey($keMember, 30, 2000);
$keAnswer = $keApi('POST', '/keys/' . $keTurn['id'] . '/rotate', null, $keJar);
keCheck($keAnswer['status'] === 200 && $keTry($keAnswer['json']['data']['api_key']) === '200' && $keTry($keTurn['raw']) === '401 INVALID_API_KEY', 'replacing stops the old secret at once');
keCheck($keAnswer['json']['data']['previous_key'] === ['id' => null, 'works_until' => null] && str_contains($keAnswer['json']['message'], 'has stopped working'), 'and says so');
$keList = $keApi('GET', '/keys', null, $keJar);
keCheck($keList['status'] === 200 && count($keList['json']['data']['keys']) === 4 && $keList['json']['data']['keys'][3]['request_count'] === null, 'the list works');
$kePage = keRequest('GET', $keUrl . '/account/', [], null, $keJar);
keCheck(!str_contains($kePage['body'], 'name="old_key"') && str_contains($kePage['body'], 'The old key stops working at once.'), 'the page offers no last days and says the old key stops at once');
$kePage = keRequest('GET', $keUrl . '/developers/authentication/', [], null, $keJar);
keCheck(str_contains($kePage['body'], 'stops working until you give it the new secret') && !str_contains($kePage['body'], 'When a key ends'), 'so does the guide for developers');
$keAnswer = $keApi('DELETE', '/keys/' . $keTurn['id'], null, $keJar);
keCheck($keAnswer['status'] === 200 && keValue('SELECT `isActive` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keTurn['id']) === '0', 'revoking works');
keCheck(apiKeyExpiryRun()['skipped'] === 'upgrade', 'the every-minute step waits');

$keMe = json_decode(keRequest('GET', $keUrl . '/api/v1/me', ['X-API-Key: ' . $keOld['raw']], null, $keNone)['body'], true);
keCheck(($keMe['success'] ?? false) === true && $keMe['data']['key']['is_old_secret'] === false && $keMe['data']['key']['expires_at'] === null, 'GET /me works too: no end date, not an old secret');

echo 'B. The upgrade gives every key a full 12 months' . PHP_EOL;
$keUpgradeFrom(migrationDefaultDirectory());
foreach (['last used 3 years ago' => $keOld, 'never used' => $keNever] as $keLabel => $keOne) {
    $keShown = '';
    foreach (listApiKeysForUser($keMember) as $keItem) {
        if ($keItem['id'] === $keOne['id']) {
            $keShown = $keItem['status'] . ' ' . $keItem['expires_at'];
        }
    }
    $keExpected = keValue('SELECT DATE_ADD(`unusedCountFrom`, INTERVAL 12 MONTH) FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOne['id']);
    keCheck($keShown === 'active ' . $keExpected && keValue("SELECT ABS(TIMESTAMPDIFF(MINUTE, DATE_ADD(NOW(), INTERVAL 12 MONTH), '" . $keExpected . "')) < 5") === '1', 'a key ' . $keLabel . ' ends 12 months after the upgrade');
}
$keStep = apiKeyExpiryRun();
keCheck($keStep['ok'] && $keStep['stored'] === 3 && $keStep['marked'] === 1, 'the every-minute step stores the missing dates and marks only the one past its fixed end (' . json_encode($keStep) . ')');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `unusedExpiresAt` = DATE_ADD(`unusedCountFrom`, INTERVAL 12 MONTH) AND `isActive` = 1') === '2', 'the date is stored');
keCheck(keValue('SELECT CONCAT(`endedReason`, `isActive`, `expiredAt` = `expiresAt`, `deactivatedAt` = `expiresAt`) FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keFixed['id']) === 'end_date011', 'the ended one is dated the day it ended, with the reason');
keCheck($keTry($keOld['raw']) === '200' && $keTry($keNever['raw']) === '200', 'both still work');

echo 'C. Unused for 12 months' . PHP_EOL;
$keChangedAt = keValue('SELECT `updatedAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOld['id']);
$keBefore    = (int) keValue('SELECT `requestCount` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOld['id']);
$keTry($keOld['raw']);
$keTry($keOld['raw']);
keCheck((int) keValue('SELECT `requestCount` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOld['id']) === $keBefore + 2, 'each call is counted');
keRequest('POST', $keUrl . '/api/v1/auth/logout', ['X-API-Key: ' . $keOld['raw'], 'Content-Type: application/json'], '{}', $keNone);
keCheck((int) keValue('SELECT `requestCount` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOld['id']) === $keBefore + 3, 'a sign-in route checks the key twice but counts it once');
keCheck(keValue('SELECT `updatedAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOld['id']) === $keChangedAt, 'using a key does not move the date it was last changed');
$keAge('11 MONTH', '`apiKeyID` = ' . $keOld['id']);
keCheck($keTry($keOld['raw']) === '200', 'used in month 11...');
$keAge('11 MONTH', '`apiKeyID` = ' . $keOld['id']);
keCheck($keTry($keOld['raw']) === '200' && $keGate($keOld['raw']), '...it works in month 22');
$keAge('12 MONTH', '`apiKeyID` = ' . $keOld['id']);
keCheck(!$keGate($keOld['raw']), 'unused for 12 months: the gate refuses it');
$keAnswer = keRequest('GET', $keUrl . '/api/v1/types', ['X-API-Key: ' . $keOld['raw']], null, $keNone);
keCheck($keAnswer['status'] === 401 && $keAnswer['code'] === 'API_KEY_EXPIRED' && str_contains($keAnswer['body'], 'not used for a long time'), 'and so does the API, with the reason (' . $keAnswer['status'] . ' ' . $keAnswer['code'] . ')');
keCheck(keValue('SELECT CONCAT(`endedReason`, `isActive`, `expiredAt` = `unusedExpiresAt`, `deactivatedAt` = `expiredAt`, `lastRefusedAt` IS NOT NULL) FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOld['id']) === 'unused0111', 'its row is kept and marked');
$keDb->query('UPDATE `tblAPIKeys` SET `unusedExpiresAt` = DATE_ADD(NOW(), INTERVAL 1 YEAR), `lastUsedAt` = NOW(), `isActive` = 1 WHERE `apiKeyID` = ' . $keOld['id']);
keCheck($keTry($keOld['raw']) === '401 API_KEY_EXPIRED' && !$keGate($keOld['raw']), 'once marked it does not work again, whatever its dates say');
$keAnswer = keRequest('POST', $keUrl . '/api/v1/auth/logout', ['X-API-Key: ' . $keOld['raw'], 'Content-Type: application/json'], '{}', $keNone);
keCheck($keAnswer['status'] === 401 && $keAnswer['code'] === 'API_KEY_EXPIRED', 'a sign-in route says the same (' . $keAnswer['status'] . ' ' . $keAnswer['code'] . ')');
$keDb->query("UPDATE `tblUsers` SET `status` = 'suspended' WHERE `userID` = " . $keMember);
keCheck($keTry($keOld['raw']) === '401 INVALID_API_KEY', 'a suspended account\'s ended key gets the ordinary answer');
$keDb->query("UPDATE `tblUsers` SET `status` = 'active' WHERE `userID` = " . $keMember);
keCheck($keTry('cuercode_' . str_repeat('a', 40)) === '401 INVALID_API_KEY', 'and so does an unknown key');
keCheck(keValue("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` LIKE '%expired%' OR `errorTitle` LIKE '%API key%'") === '0', 'nothing about it is in the error log');

echo 'D. Replacing a key' . PHP_EOL;
$keClear();
$keJar    = $keSignIn('member');
$keAnswer = $keApi('POST', '/keys', ['name' => 'My app', 'scopes' => ['generate']], $keJar);
$keFirst  = $keAnswer['json']['data'];
keCheck($keAnswer['status'] === 201 && abs(strtotime((string) $keFirst['expires_at']) - strtotime('+12 months')) < 90000, 'a new key says when it ends (' . (string) ($keFirst['expires_at'] ?? $keAnswer['code']) . ')');
$keTry($keFirst['api_key']);
$keAnswer = $keApi('POST', '/keys/' . $keFirst['id'] . '/rotate', [], $keJar);
$keSecond = $keAnswer['json']['data'];
keCheck($keAnswer['status'] === 200 && $keSecond['id'] === $keFirst['id'] && abs(strtotime((string) $keSecond['previous_key']['works_until']) - time() - 7 * 86400) < 120, 'the key keeps its number and the old secret gets 7 days');
keCheck($keTry($keFirst['api_key']) === '200' && $keTry($keSecond['api_key']) === '200' && $keGate($keFirst['api_key']), 'both secrets work, at the gate too');
$keDb->query('DELETE FROM `tblAPIRateLog`');
keRequest('GET', $keUrl . '/api/v1/types', ['X-API-Key: ' . $keFirst['api_key']], null, $keNone);
$keAnswer = keRequest('GET', $keUrl . '/api/v1/types', ['X-API-Key: ' . $keSecond['api_key']], null, $keNone);
keCheck((string) $keAnswer['headers']['x-ratelimit-remaining'] === (string) ((int) $keAnswer['headers']['x-ratelimit-limit'] - 1) && keValue('SELECT CONCAT(COUNT(*), COUNT(DISTINCT `apiKeyID`)) FROM `tblAPIRateLog`') === '21', 'and share one allowance (' . $keAnswer['headers']['x-ratelimit-remaining'] . ' of ' . $keAnswer['headers']['x-ratelimit-limit'] . ' left)');
keCheck(countActiveApiKeysForUser($keMember) === 1, 'the old secret takes no place in the plan');
$keOldId  = (int) $keSecond['previous_key']['id'];
$keAnswer = $keApi('POST', '/keys/' . $keOldId . '/rotate', [], $keJar);
keCheck($keAnswer['status'] === 409 && $keAnswer['code'] === 'API_KEY_REPLACED', 'the old secret cannot itself be replaced');
$keAnswer = $keApi('POST', '/keys/' . $keFirst['id'] . '/rotate', ['stop_old_key' => 'yes'], $keJar);
keCheck($keAnswer['status'] === 400, 'a choice that is not true or false is refused');
$keAge('3 DAY', '`userID` = ' . $keMember);
$keThird = $keApi('POST', '/keys/' . $keFirst['id'] . '/rotate', [], $keJar)['json']['data'];
keCheck($keTry($keFirst['api_key']) === '200' && $keTry($keSecond['api_key']) === '200' && $keTry($keThird['api_key']) === '200', 'replaced again after 3 days: all three work');
$keList = $keApi('GET', '/keys', null, $keJar)['json']['data']['keys'];
$keSeen = [];
foreach ($keList as $keItem) {
    if ($keItem['id'] === $keFirst['id'] || $keItem['replaced_by'] === $keFirst['id']) {
        $keSeen[] = $keItem['status'] . ((int) $keItem['is_active']);
    }
}
sort($keSeen);
keCheck($keSeen === ['active1', 'replaced1', 'replaced1'], 'the list shows one key and two old secrets');
$kePage = keRequest('GET', $keUrl . '/account/', [], null, $keJar);
keCheck(substr_count($kePage['body'], 'Old key, still working') === 2 && str_contains($kePage['body'], 'Keep the old key working for 7 days') && str_contains($kePage['body'], 'Works until '), 'so does the account page, with the choice');
$keAge('5 DAY', '`userID` = ' . $keMember);
keCheck($keTry($keFirst['api_key']) === '401 API_KEY_EXPIRED' && $keTry($keSecond['api_key']) === '200' && $keTry($keThird['api_key']) === '200', 'after 8 days only the first is over');
$keAge('5 DAY', '`userID` = ' . $keMember);
keCheck(!$keGate($keSecond['api_key']) && $keTry($keSecond['api_key']) === '401 API_KEY_EXPIRED' && $keTry($keThird['api_key']) === '200', 'then only the new one works');
keCheck(keValue('SELECT GROUP_CONCAT(DISTINCT `endedReason`) FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keFirst['id']) === 'overlap_ended', 'both old secrets are kept and marked');
$keDb->query('UPDATE `tblAPIKeys` SET `expiresAt` = DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE `apiKeyID` = ' . $keFirst['id']);
$keAnswer = $keApi('POST', '/keys/' . $keFirst['id'] . '/rotate', [], $keJar);
keCheck(abs(strtotime((string) $keAnswer['json']['data']['previous_key']['works_until']) - time() - 2 * 86400) < 120 && abs(strtotime((string) $keAnswer['json']['data']['expires_at']) - time() - 2 * 86400) < 120, 'neither secret passes a fixed end date');

echo 'E. Stopping at once' . PHP_EOL;

/**
 * 🔑 A fresh key for the member and one replacement of it.
 *
 * @return array{id: int, old: string, new: string}
 */
$kePair = static function () use ($keApi, $keClear, &$keJar): array {
    $keClear();
    $keMade = $keApi('POST', '/keys', ['name' => 'Pair', 'scopes' => ['generate']], $keJar)['json']['data'];
    $keNext = $keApi('POST', '/keys/' . $keMade['id'] . '/rotate', [], $keJar)['json']['data'];
    return ['id' => (int) $keMade['id'], 'old' => $keMade['api_key'], 'new' => $keNext['api_key']];
};
$keTwo    = $kePair();
$keAnswer = $keApi('POST', '/keys/' . $keTwo['id'] . '/rotate', ['stop_old_key' => true], $keJar);
keCheck($keAnswer['json']['data']['previous_key']['works_until'] === null && $keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keTwo['new']) === '401 INVALID_API_KEY' && $keTry($keAnswer['json']['data']['api_key']) === '200', '"stop now" stops every old secret; the new one works');
keCheck(keValue('SELECT CONCAT(COUNT(*), GROUP_CONCAT(DISTINCT `endedReason`), SUM(`deactivatedAt` IS NOT NULL)) FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keTwo['id']) === '2replaced2', '...and dates them');

// 🖱️ The page's own form, without JavaScript.
$keTwo  = $kePair();
$kePage = keRequest('GET', $keUrl . '/account/', [], null, $keJar);
preg_match('/name="csrf_token"\s+value="([^"]+)"/', $kePage['body'], $keMatch);
$kePage = keRequest('POST', $keUrl . '/account/', ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . $keUrl], http_build_query(['api_key_rotate_submit' => '1', 'api_key_id' => $keTwo['id'], 'old_key' => 'now', 'csrf_token' => $keMatch[1]]), $keJar);
keCheck(str_contains($kePage['body'], 'The old key has stopped working.') && $keTry($keTwo['new']) === '401 INVALID_API_KEY', 'the page\'s form stops it too');

$keTwo    = $kePair();
$keAnswer = $keApi('DELETE', '/keys/' . $keTwo['id'], null, $keJar);
keCheck($keAnswer['status'] === 200 && $keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keTwo['new']) === '401 INVALID_API_KEY' && !$keGate($keTwo['old']), 'revoking stops both');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE ' . $keTwo['id'] . " IN (`apiKeyID`, `replacedByKeyID`) AND `endedReason` = 'revoked' AND `deactivatedAt` IS NOT NULL AND `isActive` = 0") === '2', '...and dates both');
keCheck($keApi('POST', '/keys/' . $keTwo['id'] . '/rotate', [], $keJar)['status'] === 404, 'a revoked key cannot be brought back by replacing it');
$keTwo = $kePair();
$keOwn = (int) keValue('SELECT `apiKeyID` FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keTwo['id']);
keCheck($keApi('DELETE', '/keys/' . $keOwn, null, $keJar)['status'] === 200 && $keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keTwo['new']) === '200', 'an old secret can be revoked on its own');

/**
 * 🔐 What a password reset does to the account, in its own transaction.
 */
$keReset = static function () use ($keMember): void {
    getDB()->begin_transaction();
    dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE', 'i', [$keMember])->close();
    accountRemoveOtherWaysIn($keMember, false);
    getDB()->commit();
};
$keTwo = $kePair();
$keReset();
keCheck($keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keTwo['new']) === '401 INVALID_API_KEY', 'a password reset stops both');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE ' . $keTwo['id'] . " IN (`apiKeyID`, `replacedByKeyID`) AND `endedReason` = 'access_reset' AND `deactivatedAt` IS NOT NULL") === '2', '...and dates both');

/**
 * 📮 Send a replacement and do not wait for the answer.
 *
 * @return resource
 */
$keSendRotate = static function (int $keId, array &$keJarNow) use ($keUrl, $keDb) {
    $keDb->query('DELETE FROM `tblAPIRateLog`');
    $kePage = keRequest('GET', $keUrl . '/', [], null, $keJarNow);
    preg_match('/name="csrf-token"\s+content="([^"]+)"/', $kePage['body'], $keMatch);
    $kePairs = [];
    foreach ($keJarNow as $keName => $keValue) {
        $kePairs[] = $keName . '=' . $keValue;
    }
    $keSocket = stream_socket_client('tcp://' . substr($keUrl, 7));
    fwrite($keSocket, 'POST /api/v1/keys/' . $keId . "/rotate HTTP/1.1\r\nHost: " . substr($keUrl, 7) . "\r\nConnection: close\r\nX-CSRF-Token: " . $keMatch[1]
        . "\r\nContent-Type: application/json\r\nContent-Length: 2\r\nCookie: " . implode('; ', $kePairs) . "\r\n\r\n{}");
    return $keSocket;
};

// ⏱️ The reset has the account first: the replacement waits, then is refused.
$keJar  = $keSignIn('member');
$keTwo  = $kePair();
getDB()->begin_transaction();
dbQuery('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE', 'i', [$keMember])->close();
$keSocket = $keSendRotate($keTwo['id'], $keJar);
usleep(700000);
accountRemoveOtherWaysIn($keMember, false);
getDB()->commit();
$keText = (string) stream_get_contents($keSocket);
keCheck(str_contains($keText, ' 401 ') && str_contains($keText, 'AUTH_REQUIRED'), 'a replacement that meets a reset waits and is refused');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `isActive` = 1 AND `userID` = ' . $keMember) === '0', '...and no key is left working');

// 🎲 And with nobody waiting for anybody, whichever comes first.
$keLeft  = 0;
$keBoth  = ['200' => 0, '401' => 0];
for ($keRound = 0; $keRound < 12; $keRound++) {
    $keJar    = $keSignIn('member');
    $keTwo    = $kePair();
    $keSocket = $keSendRotate($keTwo['id'], $keJar);
    usleep($keRound * 4000);
    $keReset();
    $keText = (string) stream_get_contents($keSocket);
    preg_match('/^HTTP\/1\.\d (\d+)/', $keText, $keMatch);
    $keBoth[$keMatch[1]] = ($keBoth[$keMatch[1]] ?? 0) + 1;
    $keLeft += (int) keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `isActive` = 1 AND `userID` = ' . $keMember);
}
keCheck($keLeft === 0 && $keBoth['200'] + $keBoth['401'] === 12, '12 resets at the same moment as a replacement: no key survives any (' . json_encode($keBoth) . ')');

echo 'F. Replacing a key that has ended' . PHP_EOL;
$keJar = $keSignIn('member');
$keTwo = $kePair();
$keAge('13 MONTH', $keTwo['id'] . ' IN (`apiKeyID`, `replacedByKeyID`)');
keCheck(countActiveApiKeysForUser($keMember) === 0, 'an ended key takes no place');
$keOther  = $keMakeKey($keMember, 30, 2000);
$keAnswer = $keApi('POST', '/keys/' . $keTwo['id'] . '/rotate', [], $keJar);
keCheck($keAnswer['status'] === 402 && $keAnswer['code'] === 'API_KEY_LIMIT_REACHED', 'it needs a free place in the plan');
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `apiKeyID` = ' . $keOther['id']);
$keAnswer = $keApi('POST', '/keys/' . $keTwo['id'] . '/rotate', [], $keJar);
keCheck($keAnswer['status'] === 200 && $keTry($keAnswer['json']['data']['api_key']) === '200', 'then the new secret works');
keCheck($keTry($keTwo['new']) === '401 API_KEY_EXPIRED' && $keTry($keTwo['old']) !== '200' && !$keGate($keTwo['new']), 'and the old ones stay ended');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keTwo['id'] . " AND `endedReason` = 'unused' AND `expiredAt` IS NOT NULL") === '1', 'the day and reason it ended are kept with the old secret');

echo 'G. The two settings' . PHP_EOL;
$keAdminJar = $keSignIn('admin');
$keForm = static function (string $kePath, array $keFields) use ($keUrl, $keDb, &$keAdminJar): array {
    $keDb->query('DELETE FROM `tblAPIRateLog`');
    $kePage = keRequest('GET', $keUrl . $kePath, [], null, $keAdminJar);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $kePage['body'], $keMatch);
    $keFields['csrf_token'] = $keMatch[1];
    // 🧾 The fingerprint of the "API keys" section's form.
    if (preg_match('/name="section" value="api-keys">\s*<input type="hidden" name="fp"\s+value="([^"]+)"/', $kePage['body'], $keMatch) === 1) {
        $keFields['fp'] = $keMatch[1];
    }
    return keRequest('POST', $keUrl . $kePath, ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . $keUrl], http_build_query($keFields), $keAdminJar);
};
$keForm('/admin/reauth/', ['reauth_submit' => '1', 'current_password' => $kePassword, 'next' => '/admin/settings/']);
$keSave = static function (string $keMonths, string $keDays, bool $keTick) use ($keForm): array {
    $keFields = ['settings_action' => 'save_section', 'section' => 'api-keys', 'f' => ['api_key_unused_months' => $keMonths, 'api_key_overlap_days' => $keDays]];
    if ($keTick) {
        $keFields['confirm'] = ['api_key_unused_months' => '1'];
    }
    return $keForm('/admin/settings/', $keFields);
};
$keIdle  = $keMakeKey($keMember, 30, 2000);
$keFresh = $keMakeKey($keMember, 30, 2000);
$keEnded = $keMakeKey($keMember, 30, 2000);
apiKeyExpiryRun();
$keAge('7 MONTH', '`apiKeyID` = ' . $keIdle['id']);
$keAge('12 MONTH', '`apiKeyID` = ' . $keEnded['id']);
$keAnswer = $keSave('6', '7', false);
keCheck($keAnswer['status'] === 200 && str_contains($keAnswer['body'], '1 working key would end now.'), 'fewer months: a tick is needed, and the page says 1 key would end (' . $keAnswer['status'] . ')');
keCheck($keTry($keIdle['raw']) === '200', '...and nothing has changed');
$keAge('7 MONTH', '`apiKeyID` = ' . $keIdle['id']);
$keAnswer = $keSave('24', '7', false);
keCheck(in_array($keAnswer['status'], [302, 303], true) && keValue("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'api_key_unused_months'") === '24', 'more months: saved without a tick');
keCheck($keTry($keEnded['raw']) === '401 API_KEY_EXPIRED' && keValue('SELECT `endedReason` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keEnded['id']) === 'unused', 'a key that had ended by then, though not yet marked, stays ended');
keCheck(keValue('SELECT ABS(TIMESTAMPDIFF(DAY, `unusedExpiresAt`, DATE_ADD(NOW(), INTERVAL 17 MONTH))) < 5 FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keIdle['id']) === '1', 'a working one has its new date at once');
$keAnswer = $keSave('6', '7', true);
keCheck(in_array($keAnswer['status'], [302, 303], true) && $keTry($keIdle['raw']) === '401 API_KEY_EXPIRED' && $keTry($keFresh['raw']) === '200', 'with the tick, 6 months ends the idle key and not the fresh one');
keCheck(keValue('SELECT ABS(TIMESTAMPDIFF(MINUTE, `expiredAt`, NOW())) < 2 FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keIdle['id']) === '1', '...dated the moment it stopped');
$keSave('24', '7', false);
keCheck($keTry($keIdle['raw']) === '401 API_KEY_EXPIRED', 'and a longer time does not wake it');
$keSave('24', '0', false);
$keTwo = $kePair();
keCheck($keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keTwo['new']) === '200', '0 days: the old secret stops at once');
$keSave('12', '7', true);
$keDb->query("UPDATE `tblSettings` SET `settingValue` = 'soon' WHERE `settingKey` = 'api_key_unused_months'");
clearConfigCache();
$keFresh = $keMakeKey($keMember, 30, 2000);
$keAge('13 MONTH', '`apiKeyID` = ' . $keFresh['id']);
$keStep = apiKeyExpiryRun();
keCheck($keStep['skipped'] === 'setting' && $keStep['marked'] === 0, 'a setting that makes no sense marks nothing');
keCheck(!$keGate($keFresh['raw']), '...but the key is refused all the same');
// 🛑 A new number is saved over it: the key's date had passed, so it stays ended.
$keAnswer = $keSave('24', '7', false);
keCheck(in_array($keAnswer['status'], [302, 303], true) && $keTry($keFresh['raw']) === '401 API_KEY_EXPIRED' && keValue('SELECT `endedReason` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keFresh['id']) === 'unused', 'a longer time does not wake a key whose date passed while the setting made no sense');
$keDb->query("UPDATE `tblSettings` SET `settingValue` = '12' WHERE `settingKey` = 'api_key_unused_months'");
clearConfigCache();

echo 'G2. A database clock that is wrong ends no key for good' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php';
$keGood = $keMakeKey($keMember, 30, 2000);
$keTry($keGood['raw']);
$keDates = 'SELECT CONCAT_WS(\'|\', `isActive`, `expiredAt`, `deactivatedAt`, `endedReason`, `unusedExpiresAt`) FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keGood['id'];
$keWas   = keValue($keDates);
$keAdmin = ['userID' => $keUsers['admin'], 'email' => 'admin@example.test'];
getDB()->query('SET timestamp = ' . (time() + 63072000));
$keRow   = apiKeyLookup(hashAPIKey($keGood['raw']));
$keState = apiKeyRowState($keRow);
apiKeyNoteRefusedUse($keRow, $keState);
$keDirect = apiKeyMarkEnded();
$keBefore = apiKeyMarkEndedBeforeChange();
$keAgain  = apiKeyRestateEnds();
$keForms  = adminSettingsProcessSection('api-keys', ['f' => ['api_key_unused_months' => '24']], []);
$keSaved  = adminSaveSetting(adminSettingsRegistry()['api_key_unused_months'], '24', $keAdmin);
getDB()->query('SET timestamp = DEFAULT');
clearConfigCache();
keCheck($keState === 'expired', 'two years ahead: the key is refused by its date');
keCheck(keValue($keDates) === $keWas && $keDirect === null, '...but it is not marked, and its date does not move, whichever way it was tried');
keCheck($keBefore === false && $keAgain === false && $keSaved['ok'] === false && keValue("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'api_key_unused_months'") === '12', '...and the number of months cannot be saved');
keCheck($keForms['changes'] === [] && str_contains($keForms['errors']['api_key_unused_months'], 'clock'), '...and the settings screen says why');
keCheck($keTry($keGood['raw']) === '200', 'once the clock is right the key works again');

// ⏪ And a clock that is BEHIND: a use must not bring the end forward, or the key
//    would end the moment the clock is right again.
$keUses  = 'SELECT CONCAT_WS(\'|\', `lastUsedAt`, `unusedExpiresAt`) FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keGood['id'];
$keCalls = 'SELECT `requestCount` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keGood['id'];
foreach ([-63072000 => 'two years behind', -4000 => 'over an hour behind', 63072000 => 'two years ahead'] as $keGap => $keWords) {
    $keWas   = keValue($keUses);
    $keCount = (int) keValue($keCalls);
    $keRow   = apiKeyLookup(hashAPIKey($keGood['raw']));
    getDB()->query('SET timestamp = ' . (time() + $keGap));
    apiKeyNoteUse($keRow);
    $keMade     = createApiKeyForUser($keUsers['admin'], 'Wrong clock', ['generate']);
    $keReplaced = rotateApiKeyForUser($keMember, $keGood['id']);
    getDB()->query('SET timestamp = DEFAULT');
    keCheck(keValue($keUses) === $keWas && (int) keValue($keCalls) === $keCount + 1, $keWords . ': a use is counted, and neither date moves');
    keCheck([$keMade['httpCode'], $keReplaced['httpCode']] === [503, 503] && str_contains($keMade['message'], 'clocks') && str_contains($keReplaced['message'], 'clocks')
        && keValue("SELECT COUNT(*) FROM `tblAPIKeys` WHERE `apiKeyName` = 'Wrong clock'") === '0' && keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keGood['id']) === '0', '...and no key is made or replaced (' . $keMade['httpCode'] . ', ' . $keReplaced['httpCode'] . ')');
}
$keDb->query('UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `lastUsedAt` = DATE_SUB(NOW(), INTERVAL 5 DAY) WHERE `apiKeyID` = ' . $keGood['id']);
getDB()->query('SET timestamp = ' . (time() - 1800));
apiKeyNoteUse(apiKeyLookup(hashAPIKey($keGood['raw'])));
getDB()->query('SET timestamp = DEFAULT');
keCheck(keValue('SELECT TIMESTAMPDIFF(HOUR, `lastUsedAt`, NOW()) FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keGood['id']) === '0' && $keTry($keGood['raw']) === '200', 'half an hour is within the limit: noted as always');

echo 'G3. An old secret keeps its promised days, or stops when it should' . PHP_EOL;
$keSetTwo = static function (string $keMonths, string $keDays) use ($keDb): void {
    $keDb->query("DELETE FROM `tblSettings` WHERE `settingKey` IN ('api_key_unused_months', 'api_key_overlap_days')");
    $keDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('api_key_unused_months', '" . $keMonths . "', 'integer'), ('api_key_overlap_days', '" . $keDays . "', 'integer')");
    clearConfigCache();
};
// 📅 One month can be 28 days: put that shortest month in place of today's.
$keSetTwo('1', '30');
$keTwo   = $kePair();
$keOldId = keValue('SELECT MAX(`apiKeyID`) FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keTwo['id']);
$keHolds = 'SELECT (SELECT `unusedExpiresAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keTwo['id'] . ') >= (SELECT `expiresAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOldId . ')';
keCheck(keValue($keHolds) === '1', 'keys end after 1 month and old secrets after 30 days: the key does not end first');
$keDb->query('UPDATE `tblAPIKeys` SET `unusedExpiresAt` = DATE_ADD(NOW(), INTERVAL 28 DAY) WHERE `apiKeyID` = ' . $keTwo['id']);
apiKeyReplacedKeepEnd($keTwo['id']);
keCheck(keValue($keHolds) === '1', '...also in February (28 days)');
$keDb->query('UPDATE `tblAPIKeys` SET `unusedExpiresAt` = DATE_ADD(NOW(), INTERVAL 40 DAY) WHERE `apiKeyID` = ' . $keTwo['id']);
apiKeyReplacedKeepEnd($keTwo['id']);
keCheck(keValue('SELECT ABS(TIMESTAMPDIFF(HOUR, `unusedExpiresAt`, DATE_ADD(NOW(), INTERVAL 40 DAY))) < 2 FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keTwo['id']) === '1', '...and a later date is left alone');
// 🗓️ In February the first use must not bring it back to 28 days either.
$keFeb = (int) keValue("SELECT UNIX_TIMESTAMP('2027-02-10 12:00:00')");
$keDb->query("UPDATE `tblAPIKeys` SET `unusedExpiresAt` = '2027-03-12 12:00:00' WHERE `apiKeyID` = " . $keTwo['id']);
getDB()->query('SET timestamp = ' . $keFeb);
apiKeyNoteUse(apiKeyLookup(hashAPIKey($keTwo['new'])));
getDB()->query('SET timestamp = DEFAULT');
keCheck(keValue('SELECT `unusedExpiresAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keTwo['id']) === '2027-03-12 12:00:00', '...and using it on 10 February does not bring 12 March forward to 10 March');
// 🗓️ A shorter time saved while an old secret has promised days left.
$keSetTwo('12', '30');
$keTwo   = $kePair();
$keOldId = keValue('SELECT MAX(`apiKeyID`) FROM `tblAPIKeys` WHERE `replacedByKeyID` = ' . $keTwo['id']);
$keAlone = $keMakeKey($keMember, 30, 2000);
$keAge('3 MONTH', '`apiKeyID` IN (' . $keTwo['id'] . ', ' . $keAlone['id'] . ')');
$keEnding = apiKeyCountEndingAt(2);
$keSetTwo('2', '30');
$keHolds  = 'SELECT (SELECT `unusedExpiresAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keTwo['id'] . ') = (SELECT `expiresAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keOldId . ')';
keCheck(apiKeyRestateEnds() && keValue($keHolds) === '1' && $keTry($keTwo['old']) === '200', '12 months become 2 and the key was unused for 3: it goes on to the last day promised to its old secret');
keCheck($keTry($keAlone['raw']) === '401 API_KEY_EXPIRED' && $keEnding !== null && $keEnding >= 1, '...while a key without one ends now');
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `userID` = ' . $keMember);
$keSetTwo('12', '7');
$keTwo   = $kePair();
$keDb->query("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'api_key_overlap_days'");
$keNext  = $keApi('POST', '/keys/' . $keTwo['id'] . '/rotate', [], $keJar);
keCheck($keNext['status'] === 200 && $keTry($keTwo['new']) === '401 INVALID_API_KEY' && $keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keNext['json']['data']['api_key']) === '200', '0 days: an old secret from an earlier replacement stops too');
$keSetTwo('12', '7');
$keAnswer = $keApi('POST', '/keys/' . $keTwo['id'] . '/rotate', ['stop_old_key' => null], $keJar);
keCheck($keAnswer['status'] === 400 && $keTry($keNext['json']['data']['api_key']) === '200', '"stop_old_key": null is refused and nothing is replaced (' . $keAnswer['status'] . ')');

echo 'G4. Two new keys at the same moment, one place free' . PHP_EOL;
$keClear();
$keDb->query('DELETE FROM `tblAPIRateLog`');
$kePlaces = limitFor('api_keys', $keMember);
for ($keFill = 1; $keFill < $kePlaces; $keFill++) {
    $keMakeKey($keMember, 30, 2000);
}
// 🔒 Hold the account, so that all three get past the first count and wait.
$keDb->begin_transaction();
$keDb->query('SELECT `userID` FROM `tblUsers` WHERE `userID` = ' . $keMember . ' FOR UPDATE')->free();
$keCode = 'date_default_timezone_set("UTC");';
foreach (['DB_HOST' => DB_HOST, 'DB_PORT' => DB_PORT, 'DB_USER' => DB_USER, 'DB_PASS' => DB_PASS, 'DB_NAME' => DB_NAME, 'ENCRYPTION_KEY' => ENCRYPTION_KEY] as $keName => $keConstant) {
    $keCode .= 'define(' . var_export($keName, true) . ', ' . var_export($keConstant, true) . ');';
}
$keCode .= 'require ' . var_export(CUERCODE_INCLUDES_DIR . 'bootstrap.php', true) . '; require_once CUERCODE_FUNCTIONS_DIR . "fn_api_keys.php";'
    . 'session_start(); $_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $argv[1]; $made = createApiKeyForUser(' . $keMember . ', "Race", ["generate"]); fwrite(STDOUT, "RESULT:" . $made["httpCode"]);';
$keSessionId = (string) keValue('SELECT `sessionID` FROM `tblUserSessions` WHERE `userID` = ' . $keMember . ' AND `revokedAt` IS NULL ORDER BY `createdAt` DESC LIMIT 1');
$keRacers    = [];
for ($keRacer = 0; $keRacer < 3; $keRacer++) {
    $kePipes    = [];
    $keProcess  = proc_open([PHP_BINARY, '-r', $keCode, '--', $keSessionId], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $kePipes);
    $keRacers[] = ['process' => $keProcess, 'out' => $kePipes[1]];
}
sleep(3);
$keDb->commit();
$keResults = [];
$keOutput  = '';
foreach ($keRacers as $keRacer) {
    $keText    = (string) stream_get_contents($keRacer['out']);
    $keOutput .= $keText;
    preg_match('/RESULT:(\d+)/', $keText, $keMatch);
    $keResults[] = ($keMatch[1] ?? 'none');
    fclose($keRacer['out']);
    proc_close($keRacer['process']);
}
sort($keResults);
keCheck($keResults === ['201', '402', '402'] && countActiveApiKeysForUser($keMember) === $kePlaces, 'three requests, one place: one key is made (' . implode(', ', $keResults) . ')' . substr($keOutput, 0, 300));

echo 'H. The every-minute step, erasure and test sites' . PHP_EOL;
$keFresh = $keMakeKey($keMember, 30, 2000);
$keAge('13 MONTH', '`apiKeyID` = ' . $keFresh['id']);
siteCopyValuesPretend('alpha');
keCheck(apiKeyExpiryRun()['skipped'] === 'not_live' && keValue('SELECT `expiredAt` IS NULL FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keFresh['id']) === '1', 'a test site marks nothing');
siteCopyValuesPretend(null);
$kePast = $keMakeKey($keMember, 30, 2000);
$keAge('14 MONTH', '`apiKeyID` = ' . $kePast['id']);
siteCopyValuesPretend('alpha');
keCheck(validateAPIKey($kePast['raw'])['valid'] === false && keValue('SELECT `expiredAt` IS NULL FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $kePast['id']) === '1', '...but refuses by date');
siteCopyValuesPretend(null);
$keStep = apiKeyExpiryRun();
keCheck($keStep['ok'] && $keStep['marked'] === 2, 'live marks both (' . json_encode($keStep) . ')');
$keJar = $keSignIn('member');
$keTwo = $kePair();
$keRows   = keValue('SELECT COUNT(*) FROM `tblAPIKeys`');
$keAnswer = $keApi('POST', '/account/erase', ['current_password' => $kePassword, 'confirm' => true], $keJar);
keCheck($keAnswer['status'] === 200 && $keTry($keTwo['old']) === '401 INVALID_API_KEY' && $keTry($keTwo['new']) === '401 INVALID_API_KEY', 'erasing the account stops both (' . $keAnswer['status'] . ' ' . $keAnswer['code'] . ')');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys`') === $keRows && keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `apiKeyName` IS NOT NULL AND `userID` = ' . $keMember) === '0'
    && keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE ' . $keTwo['id'] . " IN (`apiKeyID`, `replacedByKeyID`) AND `endedReason` = 'account_erased'") === '2', 'every row is kept, without its name, and says why');

// 🧹 Stop the server and remove the database, the folder and the logs.
itWebServerStop($keServer);
$keDb->query('DROP DATABASE `' . $keDbName . '`');
foreach ((array) glob($keFolder . DIRECTORY_SEPARATOR . '*.php') as $keFile) {
    unlink((string) $keFile);
}
rmdir($keFolder);
if ($keFailed > 0) {
    echo $keFailed . ' check(s) failed. Server logs: ' . implode(' ', $keLogs) . PHP_EOL;
    exit(1);
}
foreach ($keLogs as $keLog) {
    unlink($keLog);
}
echo 'All checks passed.' . PHP_EOL;
exit(0);
