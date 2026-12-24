<?php

/**
 * ==============================================================================
 * 🗄️ CueRCode - Real-database check: reminders before an API key ends, and the
 *    admin list of keys (#236, decision 0117)
 * ==============================================================================
 *
 * Path: tests/integration/api_key_reminders_real_mysql.php
 *
 * On a throwaway database, with the clock moved by changing dates, and the
 * screens over real HTTP (PHP's own web server):
 *   A. Before upgrade 0060 no reminder is sent and the admin screen says why.
 *   B. Each reminder goes once to the owner, however often the job runs; after
 *      missed days only the latest goes; using the key starts a new round;
 *      "it has ended" goes once.
 *   C. The Global Admins get one email about every key, at most once a day,
 *      and no key falls between two emails.
 *   D. The old secret of a replaced key: only while a program still uses it.
 *   E. Nothing for suspended or erased accounts, revoked keys, a test site,
 *      email switched off or settings that make no sense; an email that could
 *      not be queued is tried again; two runs at once send one.
 *   F. The settings: who, when, off.
 *   G. The admin screen: every view, finding an account, ending a key with a
 *      reason and a fresh password, the change log, and a test site.
 *   H. The real every-minute job file, and the account page.
 *
 * Nothing is sent anywhere: emails are only queued.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_remind CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *     CUERCODE_DEV_SITE_COPY=live \
 *       php tests/integration/api_key_reminders_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         web/CueRCode.net/_functions/fn_api_key_reminders.php
 * @see         web/CueRCode.net/_functions/fn_admin_api_keys.php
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
$keDbName = $keBase . '_keyremind';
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
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_api_keys.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_key_reminders.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';

// 🧱 Every upgrade, except that 0060 waits for the first section.
$keFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuer-keyremind-' . bin2hex(random_bytes(6));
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
    $keLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-keyremind-');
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
 * 🎫 Sign in on the real page and return the cookies.
 *
 * @return array<string, string>
 */
$keSignIn = static function (string $keWho, string $keUrl) use ($keDb, $kePassword): array {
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
    foreach (['unusedCountFrom', 'unusedExpiresAt', 'lastUsedAt', 'expiresAt', 'createdAt', 'expiredAt', 'deactivatedAt', 'expiryReminderAt', 'updatedAt'] as $keColumn) {
        $keSet[] = '`' . $keColumn . '` = DATE_SUB(`' . $keColumn . '`, INTERVAL ' . $keInterval . ')';
    }
    $keDb->query('UPDATE `tblAPIKeys` SET ' . implode(', ', $keSet) . ' WHERE ' . $keWhich);
};

/**
 * ⚙️ Store one setting the way the admin screen does (null = no row).
 */
$keSetting = static function (string $keName, ?string $keValue) use ($keDb): void {
    $keStmt = $keDb->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ?');
    $keStmt->bind_param('s', $keName);
    $keStmt->execute();
    if ($keValue !== null) {
        $keStmt = $keDb->prepare("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES (?, ?, 'string')");
        $keStmt->bind_param('ss', $keName, $keValue);
        $keStmt->execute();
    }
    clearConfigCache();
};

/**
 * 📬 The reminder emails queued since the last time this was asked:
 *    "who: subject" => the email's contents as text.
 *
 * @return array<int, array{to: string, subject: string, text: string}>
 */
$keMailSeen = 0;
$keMail = static function () use ($keDb, &$keMailSeen): array {
    $keRows = $keDb->query('SELECT `emailID`, `toAddress`, `subject`, `paramsJSON` FROM `tblEmailQueue` WHERE `emailID` > ' . $keMailSeen . ' ORDER BY `emailID`')->fetch_all(MYSQLI_ASSOC);
    $keOut  = [];
    foreach ($keRows as $keRow) {
        $keMailSeen = (int) $keRow['emailID'];
        $keOut[]    = ['to' => (string) $keRow['toAddress'], 'subject' => (string) $keRow['subject'], 'text' => (string) $keRow['paramsJSON']];
    }
    return $keOut;
};

/**
 * 🕰️ Put a key's end so many seconds from now, by moving its last use.
 */
$keEndIn = static function (int $keId, int $keSeconds) use ($keDb): void {
    $keDb->query('UPDATE `tblAPIKeys` SET `updatedAt` = `updatedAt`, `unusedExpiresAt` = DATE_ADD(NOW(), INTERVAL ' . $keSeconds . ' SECOND), '
        . '`lastUsedAt` = DATE_SUB(DATE_ADD(NOW(), INTERVAL ' . $keSeconds . ' SECOND), INTERVAL 12 MONTH), '
        . '`unusedCountFrom` = DATE_SUB(DATE_ADD(NOW(), INTERVAL ' . $keSeconds . ' SECOND), INTERVAL 12 MONTH) WHERE `apiKeyID` = ' . $keId);
};

/**
 * ⏱️ What the every-minute job does with keys: mark, then remind.
 */
$keJob = static function (): array {
    apiKeyExpiryRun();
    return apiKeyReminderRun();
};
$keDayLong = 86400;
$keSetting('site_url', 'https://cuercode.example');
$keSetting('email_enabled', '1');
$keAdminJar = $keSignIn('admin', $keUrl);

echo 'A. Before upgrade 0060' . PHP_EOL;
$keKey = $keMakeKey($keMember, 30, 2000);
keCheck(apiKeyReminderRun() === ['ok' => true, 'skipped' => 'upgrade', 'keys' => 0, 'admins' => 0], 'no reminder, and no fault');
$kePage = keRequest('GET', $keUrl . '/admin/api-keys/', [], null, $keAdminJar);
keCheck($kePage['status'] === 200 && str_contains($kePage['body'], 'Database upgrade 0060 is needed'), 'the admin screen says what it needs');
$kePage = keRequest('GET', $keUrl . '/admin/', [], null, $keAdminJar);
keCheck($kePage['status'] === 200 && str_contains($kePage['body'], 'Keys do not end by themselves yet'), 'so does the admin home page');
$keJar  = $keSignIn('member', $keUrl);
$kePage = keRequest('GET', $keUrl . '/account/', [], null, $keJar);
keCheck($kePage['status'] === 200 && str_contains($kePage['body'], 'IT key') && !str_contains($kePage['body'], 'We email you before'), 'the account page works and promises nothing');
$keUpgradeFrom(migrationDefaultDirectory());

echo 'B. The owner: each reminder once' . PHP_EOL;
$keSetting('api_key_reminder_to_admins', '0');
$keRan = $keJob();
keCheck($keRan['ok'] && $keRan['skipped'] === '' && $keRan['keys'] === 0 && $keMail() === [], 'a year to go: nothing (' . json_encode($keRan) . ')');
$keEndIn($keKey['id'], 30 * $keDayLong + 600);
$keJob();
keCheck($keMail() === [], 'ten minutes before the 30 days: nothing');
$keChanged = keValue('SELECT `updatedAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keKey['id']);
$keEndIn($keKey['id'], 30 * $keDayLong - 60);
for ($keRound = 0; $keRound < 5; $keRound++) {
    $keJob();
}
$keGot = $keMail();
keCheck(count($keGot) === 1 && $keGot[0]['to'] === 'member@example.test' && $keGot[0]['subject'] === 'A CueRCode API key of yours ends soon', '30 days: one email to the owner from 5 runs');
keCheck(str_contains($keGot[0]['text'], 'IT key') && str_contains($keGot[0]['text'], substr($keKey['raw'], 0, 12)) && !str_contains($keGot[0]['text'], substr($keKey['raw'], 0, 14))
    && str_contains($keGot[0]['text'], 'https://cuercode.example/account/#api-keys-section'), 'it names the key by its name and first characters, never the secret, and links to the account page');
keCheck(keValue('SELECT `updatedAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keKey['id']) === $keChanged, 'the key does not count as changed');
$keAge('23 DAY', '`apiKeyID` = ' . $keKey['id']);
$keJob();
$keJob();
keCheck(count($keMail()) === 1, '7 days: one more');
$keAge('6 DAY', '`apiKeyID` = ' . $keKey['id']);
$keJob();
keCheck(count($keMail()) === 1, '1 day: one more');
keCheck($keTry($keKey['raw']) === '200' && $keJob()['keys'] === 0 && $keMail() === [], 'the key is used: nothing more');
$keAge('338 DAY', '`apiKeyID` = ' . $keKey['id']);
$keJob();
$keJob();
keCheck(count($keMail()) === 1, 'a year on, unused again: a new round begins');
$keAge('26 DAY', '`apiKeyID` = ' . $keKey['id']);
$keJob();
$keGot = $keMail();
keCheck(count($keGot) === 1 && keValue('SELECT `isActive` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keKey['id']) === '1', 'the job missed the 7 days: only the latest reminder goes');
$keAge('3 DAY', '`apiKeyID` = ' . $keKey['id']);
$keJob();
$keJob();
$keGot = $keMail();
keCheck(count($keGot) === 1 && $keGot[0]['subject'] === 'A CueRCode API key of yours has ended' && str_contains($keGot[0]['text'], 'It no longer works'), 'it ended: said once');
$keLate = $keMakeKey($keMember, 30, 2000);
$keEndIn($keLate['id'], -20 * $keDayLong);
$keJob();
keCheck($keMail() === [] && keValue('SELECT `endedReason` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keLate['id']) === 'unused', 'one that ended 20 days ago is marked, but it is too late to write');
$keTwoA = $keMakeKey($keMember, 30, 2000);
$keTwoB = $keMakeKey($keMember, 30, 2000);
$keEndIn($keTwoA['id'], 5 * $keDayLong);
$keEndIn($keTwoB['id'], 3600);
$keRan = $keJob();
$keGot = $keMail();
keCheck($keRan['keys'] === 2 && count($keGot) === 1 && $keGot[0]['subject'] === 'CueRCode API keys that end soon', 'two keys at once: one email about both');

echo 'C. The Global Admins: one email about every key' . PHP_EOL;
$keSetting('api_key_reminder_to_admins', '1');
$keSetting('api_key_reminder_to_owner', '0');
// 🧹 Without the dates too: an ended key told about a moment ago would be in the
//    admins' email when both fall in different seconds.
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0, `expiryReminderAt` = NULL');
$keFirst  = $keMakeKey($keMember, 30, 2000);
$keSecond = $keMakeKey($keUsers['plain'], 30, 2000);
$keEndIn($keFirst['id'], 5 * $keDayLong);
$keEndIn($keSecond['id'], 6 * $keDayLong);
$keDb->query("UPDATE `tblAPIKeys` SET `apiKeyName` = 'Secret project' WHERE `apiKeyID` = " . $keFirst['id']);
$keJob();
keCheck($keMail() === [] && keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `expiryReminderAt` IS NOT NULL AND `apiKeyID` IN (' . $keFirst['id'] . ', ' . $keSecond['id'] . ')') === '2', 'noted, and the owner is not emailed when that is off');
sleep(1);
$keRan = $keJob();
$keGot = $keMail();
keCheck($keRan['admins'] === 1 && count($keGot) === 1 && $keGot[0]['to'] === 'admin@example.test', 'the next run sends one email about both keys to the Global Admin');
keCheck(str_contains($keGot[0]['text'], 'account ' . $keMember) && str_contains($keGot[0]['text'], 'account ' . $keUsers['plain']) && !str_contains($keGot[0]['text'], 'Secret project') && !str_contains($keGot[0]['text'], 'member@'), 'by account number only: no names or addresses');
$keThird = $keMakeKey($keMember, 30, 2000);
$keEndIn($keThird['id'], 4 * $keDayLong);
$keJob();
sleep(1);
$keJob();
keCheck($keMail() === [], 'another key an hour later waits');
$keDb->query("UPDATE `tblHumanCheckState` SET `checkedAt` = DATE_SUB(`checkedAt`, INTERVAL 25 HOUR) WHERE `stateKey` = 'job:api_key_admin_email'");
$keJob();
$keGot = $keMail();
keCheck(count($keGot) === 1 && str_contains($keGot[0]['text'], 'Key number ' . $keThird['id'] . ' ') && !str_contains($keGot[0]['text'], 'Key number ' . $keFirst['id'] . ' '), 'a day later: that key, and not the ones already told about');
$keFourth = $keMakeKey($keMember, 30, 2000);
$keEndIn($keFourth['id'], 4 * $keDayLong);
$keJob();
$keTry($keFourth['raw']);
$keDb->query("UPDATE `tblHumanCheckState` SET `checkedAt` = DATE_SUB(`checkedAt`, INTERVAL 25 HOUR) WHERE `stateKey` = 'job:api_key_admin_email'");
sleep(1);
$keJob();
keCheck($keMail() === [], 'a key used in the meantime is left out, and nothing to say means no email');
$keDb->query("INSERT INTO `tblUsers` (`email`, `passwordHash`, `roleID`, `status`, `emailVerifiedAt`) VALUES ('second@example.test', 'x', 1, 'active', NOW()), ('gone@example.test', 'x', 1, 'suspended', NOW())");
$keEndIn($keFourth['id'], $keDayLong - 60);
$keRan = $keJob();
keCheck($keRan['admins'] === 2 && array_column($keMail(), 'to') === ['admin@example.test', 'second@example.test'], 'every active Global Admin, and no suspended one');
$keDb->query("UPDATE `tblUsers` SET `roleID` = NULL WHERE `email` IN ('second@example.test', 'gone@example.test')");

echo 'D. The old secret of a replaced key' . PHP_EOL;
$keSetting('api_key_reminder_to_admins', '0');
$keSetting('api_key_reminder_to_owner', '1');
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0');
$keJar = $keSignIn('member', $keUrl);
$kePair = static function () use ($keDb, $keMember, $keApi, &$keJar): array {
    $keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `userID` = ' . $keMember);
    $keMade = $keApi('POST', '/keys', ['name' => 'My app', 'scopes' => ['generate']], $keJar)['json']['data'];
    $keNext = $keApi('POST', '/keys/' . $keMade['id'] . '/rotate', [], $keJar)['json']['data'];
    return ['id' => (int) $keMade['id'], 'old' => (string) $keMade['api_key'], 'new' => (string) $keNext['api_key'], 'oldId' => (int) $keNext['previous_key']['id']];
};
$keTwo = $kePair();
$keAge('149 HOUR', $keTwo['oldId'] . ' = `apiKeyID`');
$keJob();
keCheck($keMail() === [], 'the old secret stops in 19 hours, but nobody uses it: nothing');
$keTry($keTwo['old']);
$keJob();
$keJob();
$keGot = $keMail();
keCheck(count($keGot) === 1 && str_contains($keGot[0]['text'], 'Its old secret stops working on'), 'a program still uses it: one email');
$keAge('20 HOUR', $keTwo['oldId'] . ' = `apiKeyID`');
$keJob();
keCheck($keMail() === [] && keValue('SELECT `endedReason` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keTwo['oldId']) === 'overlap_ended', 'it stops: nothing more, that was the plan');

echo 'E. When nothing is sent' . PHP_EOL;
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0');
$keKey = $keMakeKey($keMember, 30, 2000);
$keEndIn($keKey['id'], 5 * $keDayLong);
$keNoted = static function () use ($keKey): bool {
    return keValue('SELECT `expiryReminderAt` IS NOT NULL FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keKey['id']) === '1';
};
$keDb->query("UPDATE `tblUsers` SET `status` = 'suspended' WHERE `userID` = " . $keMember);
$keJob();
keCheck($keMail() === [] && !$keNoted(), 'a suspended account: nothing, and nothing noted');
$keDb->query("UPDATE `tblUsers` SET `status` = 'active' WHERE `userID` = " . $keMember);
siteCopyValuesPretend('alpha');
keCheck(apiKeyReminderRun()['skipped'] === 'not_live' && $keMail() === [] && !$keNoted(), 'a test site: nothing');
siteCopyValuesPretend(null);
$keSetting('email_enabled', '0');
keCheck(apiKeyReminderRun()['skipped'] === 'email_off' && $keMail() === [] && !$keNoted(), 'email switched off: nothing is queued or noted');
$keSetting('email_enabled', '1');
$keSetting('api_key_reminder_days', 'soon');
keCheck(apiKeyReminderRun()['skipped'] === 'setting' && !$keNoted(), 'days that make no sense: nothing');
$keSetting('api_key_reminder_days', null);
$keDb->query('RENAME TABLE `tblEmailQueue` TO `tblEmailQueueAway`');
$keRan = apiKeyReminderRun();
apiKeyReminderRun();
keCheck($keRan['ok'] === false && $keRan['keys'] === 0 && !$keNoted(), 'the email could not be queued: it is not noted as sent');
keCheck(keValue("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` LIKE 'API key reminders could not be queued%'") === '1', '...and two failures leave one line in the error log');
$keDb->query('RENAME TABLE `tblEmailQueueAway` TO `tblEmailQueue`');
$keDb->query("SELECT GET_LOCK(LEFT(CONCAT('cuercode_key_reminders:', DATABASE()), 64), 0)")->free();
keCheck(apiKeyReminderRun()['skipped'] === 'busy' && $keMail() === [], 'another run is busy with it: this one leaves it alone');
$keDb->query("SELECT RELEASE_LOCK(LEFT(CONCAT('cuercode_key_reminders:', DATABASE()), 64))")->free();
$keRan = apiKeyReminderRun();
keCheck($keRan['ok'] && $keRan['keys'] === 1 && count($keMail()) === 1 && $keNoted(), 'then it goes, once');
$keDb->query('UPDATE `tblAPIKeys` SET `expiryReminderAt` = NULL, `isActive` = 0 WHERE `apiKeyID` = ' . $keKey['id']);
$keJob();
keCheck($keMail() === [], 'a revoked key: nothing');

echo 'E2. Many keys at once do not hold up password resets' . PHP_EOL;
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0');
$keWave = [];
for ($keAt = 1; $keAt <= 12; $keAt++) {
    $keDb->query("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('wave" . $keAt . "@example.test', 'x', 'active', NOW())");
    $keWave[$keAt] = $keMakeKey((int) $keDb->insert_id, 30, 2000);
    // 🔢 The last one made ends first.
    $keEndIn($keWave[$keAt]['id'], 6 * $keDayLong - $keAt * 60);
}
$keRan = apiKeyReminderRun();
keCheck($keRan['keys'] === 5 && array_column($keMail(), 'to') === ['wave12@example.test', 'wave11@example.test', 'wave10@example.test', 'wave9@example.test', 'wave8@example.test'], 'one run emails 5 accounts, the soonest end first');
$keRan = [apiKeyReminderRun()['keys'], apiKeyReminderRun()['keys'], apiKeyReminderRun()['keys']];
keCheck($keRan === [5, 2, 0] && count($keMail()) === 7, '...and the others in the next runs, each once');
$keDb->query("UPDATE `tblEmailQueue` SET `status` = 'sent'");
$keAdd = static function (string $keTemplate, int $keMinutesAgo) use ($keDb): int {
    $keDb->query("INSERT INTO `tblEmailQueue` (`toAddress`, `templateKey`, `subject`, `nextAttemptAt`) VALUES ('wave1@example.test', '" . $keTemplate . "', 'IT', DATE_SUB(NOW(), INTERVAL " . $keMinutesAgo . ' MINUTE))');
    return (int) $keDb->insert_id;
};
$keNotices = [];
for ($keAt = 0; $keAt < 30; $keAt++) {
    $keNotices[] = $keAdd('dynamic_qr_notice', 60 - $keAt);
}
$keResets = [$keAdd('password_reset', 3), $keAdd('email_sign_in', 2), $keAdd('verification', 1)];
keCheck(findDueEmailQueueIDs(20) === array_merge($keResets, array_slice($keNotices, 0, 17)), '30 notices waiting: a reset, a sign-in and a confirmation go before them');
$keNewResets = [];
for ($keAt = 0; $keAt < 30; $keAt++) {
    $keNewResets[] = $keAdd('password_reset', 0);
}
// 🔀 #236 review fix: urgent ("is waiting") rows and oldest-due rows of any
// other kind are now INTERLEAVED (3 urgent to 1 oldest), not grouped with
// every urgent row before every oldest one - a long run of urgent mail must
// not push every notice to the back of a time-limited list. With 33 urgent
// rows waiting, each kind's own fetch is itself capped at the 20-row limit,
// so only the oldest 20 are even considered (the 3 original resets plus the
// 17 oldest of the new ones); weaving 3 of those to 1 notice uses only the
// first 15 before the 20 places run out.
$keDue      = findDueEmailQueueIDs(20);
$keExpected = array_merge(
    $keResets,
    [$keNotices[0]],
    array_slice($keNewResets, 0, 3),
    [$keNotices[1]],
    array_slice($keNewResets, 3, 3),
    [$keNotices[2]],
    array_slice($keNewResets, 6, 3),
    [$keNotices[3]],
    array_slice($keNewResets, 9, 3),
    [$keNotices[4]]
);
keCheck(count($keDue) === 20 && $keDue === $keExpected, 'many resets: interleaved 3 urgent to 1 oldest notice, so the notices are not all pushed to the back');
keCheck(findDueEmailQueueIDs(1) === [$keResets[0]], 'one place: only room for the most-overdue urgent row (the comment says so - the "3 to 1" shape only holds for a full-length list)');
$keDb->query("UPDATE `tblEmailQueue` SET `status` = 'sent'");
$keMail();
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0');

echo 'F. The settings' . PHP_EOL;
$keKey = $keMakeKey($keMember, 30, 2000);
$keEndIn($keKey['id'], 13 * $keDayLong);
$keSetting('api_key_reminder_days', '14, 2');
$keJob();
keCheck(count($keMail()) === 1, 'other days: 14 days before');
$keSetting('api_key_reminder_days', '14, 2');
$keAge('14 DAY', '`apiKeyID` = ' . $keKey['id']);
$keJob();
keCheck($keMail() === [], '...and without 0 nothing when it has ended');
$keKey = $keMakeKey($keMember, 30, 2000);
$keEndIn($keKey['id'], 3600);
$keSetting('api_key_reminder_days', 'none');
$keSetting('api_key_overlap_reminder_days', '0');
keCheck($keJob()['skipped'] === 'off' && $keMail() === [], '"none": nothing');
$keSetting('api_key_reminder_days', null);
$keSetting('api_key_overlap_reminder_days', null);
$keSetting('api_key_reminder_to_owner', '0');
keCheck($keJob()['skipped'] === 'off', 'nobody to email: nothing is noted either');
$keSetting('api_key_reminder_to_owner', null);
$keSetting('api_key_reminder_to_admins', null);

echo 'G. The admin screen' . PHP_EOL;
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0');
$keJar    = $keSignIn('member', $keUrl);
$keTwo    = $kePair();
$keTry($keTwo['new']);
$keFine   = $keMakeKey($keUsers['plain'], 30, 2000);
$keSoon   = $keMakeKey($keUsers['plain'], 30, 2000);
$keEndIn($keSoon['id'], 20 * $keDayLong);
$keGone   = $keMakeKey($keUsers['plain'], 30, 2000);
$keEndIn($keGone['id'], -3600);
apiKeyExpiryRun();
$keTry($keGone['raw']);
$keDb->query("UPDATE `tblAPIKeys` SET `apiKeyName` = '<script>alert(1)</script>' WHERE `apiKeyID` = " . $keSoon['id']);
keCheck(adminApiKeysCounts() === ['working' => 4, 'ending' => 1], 'the counts: 4 work (an old secret too), 1 ends soon (' . json_encode(adminApiKeysCounts()) . ')');
$keViewed = [];
foreach (['working', 'ending', 'ended', 'off', 'tried'] as $keView) {
    $keViewed[$keView] = array_column(adminApiKeysPage($keView)['keys'], 'id');
    sort($keViewed[$keView]);
}
$keWorking = [$keTwo['id'], $keTwo['oldId'], $keFine['id'], $keSoon['id']];
sort($keWorking);
keCheck($keViewed['working'] === $keWorking && $keViewed['ending'] === [$keSoon['id']], 'working, and ending soon');
keCheck(in_array($keGone['id'], $keViewed['ended'], true) && in_array($keGone['id'], $keViewed['tried'], true) && !in_array($keGone['id'], $keViewed['off'], true), 'ended by itself, and tried after that');
$keAllTotal = 0;
foreach (['working', 'ended', 'off'] as $keView) {
    $keAllTotal += adminApiKeysPage($keView)['total'];
}
keCheck($keAllTotal === adminApiKeysPage('all')['total'] && $keAllTotal === (int) keValue('SELECT COUNT(*) FROM `tblAPIKeys`'), 'every key is in exactly one of working, ended and switched off (' . $keAllTotal . ')');
$keAgree = true;
foreach (adminApiKeysPage('all')['keys'] as $keRow) {
    $keAgree = $keAgree && (($keRow['state'] === 'ok') === in_array($keRow['id'], $keWorking, true));
}
keCheck($keAgree, 'the state shown agrees with the views');
$keTry($keTwo['old']);
$keRow = adminApiKeysPage('all', null, 1, $keTwo['id'])['keys'][0];
keCheck($keRow['calls'] === 1 && $keRow['callsLastDay'] === 1 && adminApiKeysPage('all', null, 1, $keTwo['oldId'])['keys'][0]['callsLastDay'] === null, 'calls in total and in the last 24 hours; those of an old secret count today with the key that replaced it');
$kePage = keRequest('GET', $keUrl . '/admin/api-keys/?show=ending', [], null, $keAdminJar);
keCheck($kePage['status'] === 200 && str_contains($kePage['body'], '&lt;script&gt;alert(1)') && !str_contains($kePage['body'], '<script>alert(1)'), 'a key named like a script is shown as text');
keCheck(str_contains($kePage['body'], 'unless it is used before then') && !str_contains($kePage['body'], 'plain@example.test') && !str_contains($kePage['body'], 'number ' . $keFine['id'] . ')'), 'when and why it ends; the address is masked; the others are not in this view');
$kePage = keRequest('GET', $keUrl . '/admin/', [], null, $keAdminJar);
keCheck(str_contains($kePage['body'], '/admin/api-keys/?show=ending'), 'the admin home page leads to the ones that end soon');
$keJar  = $keSignIn('member', $keUrl);
$kePage = keRequest('GET', $keUrl . '/admin/api-keys/', [], null, $keJar);
keCheck($kePage['status'] === 404 && !str_contains($kePage['body'], 'Every API key'), 'somebody who is not a Global Admin gets "not found"');

/**
 * 📤 Send a form on an admin page.
 */
$keForm = static function (string $kePath, array $keFields, string $keAt, array &$keWith) use ($keDb): array {
    $keDb->query('DELETE FROM `tblAPIRateLog`');
    $kePage = keRequest('GET', $keAt . $kePath, [], null, $keWith);
    preg_match('/name="csrf_token"\s+value="([^"]+)"/', $kePage['body'], $keMatch);
    $keFields += ['csrf_token' => $keMatch[1]];
    return keRequest('POST', $keAt . $kePath, ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . $keAt], http_build_query($keFields), $keWith);
};
$keWorks = static function (int $keId): bool {
    return keValue('SELECT `isActive` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $keId) === '1';
};
$keAnswer = $keForm('/admin/api-keys/', ['keys_action' => 'find', 'email' => 'plain@example.test'], $keUrl, $keAdminJar);
keCheck(in_array($keAnswer['status'], [302, 303], true) && str_contains($keAnswer['headers']['location'], '/admin/api-keys/?person=' . $keUsers['plain']), 'finding an account goes to its number, never its address');
$keEndPath = '/admin/api-keys/?key=' . $keTwo['id'];
$keForce   = ['keys_action' => 'end', 'key' => (string) $keTwo['id'], 'reason' => 'Leaked on a public page'];
$keAnswer  = $keForm($keEndPath, $keForce, $keUrl, $keAdminJar);
keCheck($keWorks($keTwo['id']) && str_contains($keAnswer['body'], 'confirm your password'), 'ending a key needs a fresh password');
$keForm('/admin/reauth/', ['reauth_submit' => '1', 'current_password' => $kePassword, 'next' => '/admin/api-keys/'], $keUrl, $keAdminJar);
$keForm($keEndPath, ['reason' => ' '] + $keForce, $keUrl, $keAdminJar);
keCheck($keWorks($keTwo['id']), '...and a reason');
$keAnswer = $keForm($keEndPath, ['csrf_token' => 'wrong'] + $keForce, $keUrl, $keAdminJar);
keCheck($keAnswer['status'] === 403 && $keWorks($keTwo['id']), '...and a form from this page');
$keAnswer = $keForm($keEndPath, $keForce, $keUrl, $keAdminJar);
keCheck(in_array($keAnswer['status'], [302, 303], true) && $keTry($keTwo['new']) === '401 INVALID_API_KEY' && $keTry($keTwo['old']) === '401 INVALID_API_KEY', 'then the key and its old secret stop at once');
keCheck(keValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE ' . $keTwo['id'] . " IN (`apiKeyID`, `replacedByKeyID`) AND `endedReason` = 'ended_by_admin' AND `deactivatedAt` IS NOT NULL AND `isActive` = 0") === '2', 'both rows are kept, with the date and why');
keCheck(keValue("SELECT CONCAT(`actorUserID`, '|', `entityKey`, '|', `reason`, '|', `outcome`) FROM `tblAdminAuditLog` WHERE `action` = 'apikeys.end'") === $keUsers['admin'] . '|' . $keTwo['id'] . '|Leaked on a public page|success', 'the change log says who, which key and why');
$keAnswer = $keForm($keEndPath, $keForce, $keUrl, $keAdminJar);
keCheck(str_contains($keAnswer['body'], 'had already stopped working') && keValue("SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'apikeys.end'") === '1', 'a second time changes nothing');
$keJar  = $keSignIn('member', $keUrl);
$kePage = keRequest('GET', $keUrl . '/account/', [], null, $keJar);
keCheck(str_contains($kePage['body'], 'by CueRCode. Contact us') && !str_contains($kePage['body'], 'Leaked on a public page'), 'the account page says CueRCode ended it, without the reason');
keCheck(adminApiKeyEnd(['userID' => $keMember, 'email' => 'member@example.test'], $keFine['id'], 'Trying')['ok'] === false && $keWorks($keFine['id']), 'the function itself refuses somebody who is not a Global Admin');
$keDb->query('RENAME TABLE `tblAdminAuditLog` TO `tblAdminAuditLogAway`');
adminTableExists('', true);
keCheck(adminApiKeyEnd(['userID' => $keUsers['admin'], 'email' => 'admin@example.test'], $keFine['id'], 'No log')['ok'] === false && $keWorks($keFine['id']), 'without a change log nothing is ended');
$keDb->query('RENAME TABLE `tblAdminAuditLogAway` TO `tblAdminAuditLog`');
adminTableExists('', true);

// 🧪 The same screen on a test site.
[$keAlphaServer, $keAlphaUrl] = $keServe(['CUERCODE_DEV_SITE_COPY' => 'alpha']);
$keAlphaJar = $keSignIn('admin', $keAlphaUrl);
$keForm('/admin/reauth/', ['reauth_submit' => '1', 'current_password' => $kePassword, 'next' => '/admin/api-keys/'], $keAlphaUrl, $keAlphaJar);
$keEndPath = '/admin/api-keys/?key=' . $keFine['id'];
$keForce   = ['keys_action' => 'end', 'key' => (string) $keFine['id'], 'reason' => 'From a test site'];
$kePage    = keRequest('GET', $keAlphaUrl . $keEndPath, [], null, $keAlphaJar);
keCheck($kePage['status'] === 200 && str_contains($kePage['body'], 'decision 0078') && !str_contains($kePage['body'], 'name="reason"'), 'a test site shows the keys but offers no way to end a real member\'s (' . $kePage['status'] . ')');
$keForm($keEndPath, $keForce, $keAlphaUrl, $keAlphaJar);
keCheck($keWorks($keFine['id']), '...and refuses a hand-made request');
$keDb->query('UPDATE `tblUsers` SET `isTestAccount` = 1 WHERE `userID` = ' . $keUsers['plain']);
$keForm($keEndPath, $keForce, $keAlphaUrl, $keAlphaJar);
keCheck(!$keWorks($keFine['id']), 'a test account\'s key can be ended there');
itWebServerStop($keAlphaServer);

// ⚙️ The settings screen saves them (the last check of the tick for unconfirmed accounts is here too).
$keSave = static function (string $keSection, array $keFields, array $keTicks) use ($keForm, $keUrl, &$keAdminJar): array {
    $kePage = keRequest('GET', $keUrl . '/admin/settings/', [], null, $keAdminJar);
    preg_match('/name="section" value="' . $keSection . '">\s*<input type="hidden" name="fp"\s+value="([^"]+)"/', $kePage['body'], $keMatch);
    return $keForm('/admin/settings/', ['settings_action' => 'save_section', 'section' => $keSection, 'fp' => $keMatch[1], 'f' => $keFields, 'confirm' => $keTicks], $keUrl, $keAdminJar);
};
$keAnswer = $keSave('api-keys', ['api_key_reminder_days' => '3 21', 'api_key_reminder_to_admins' => '0'], []);
keCheck(in_array($keAnswer['status'], [302, 303], true) && keValue("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'api_key_reminder_days'") === '21, 3' && keValue("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'api_key_reminder_to_admins'") === '0', 'the settings screen saves the days and the switches');
$keRead = apiKeyReminderSettings();
keCheck($keRead['days'] === [21, 3] && $keRead['admins'] === false && $keRead['owner'] === true, 'and the job reads them');
$keAnswer = $keSave('email-records', ['unconfirmed_account_keep_days' => '30'], []);
keCheck($keAnswer['status'] === 200 && str_contains($keAnswer['body'], 'Tick the box to confirm') && keValue("SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` = 'unconfirmed_account_keep_days'") === '0', 'fewer days for unconfirmed accounts: refused without the tick');
$keAnswer = $keSave('email-records', ['unconfirmed_account_keep_days' => '30'], ['unconfirmed_account_keep_days' => '1']);
keCheck(in_array($keAnswer['status'], [302, 303], true) && keValue("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'unconfirmed_account_keep_days'") === '30', '...and saved with it');
$keSetting('api_key_reminder_days', null);
$keSetting('api_key_reminder_to_admins', null);

echo 'H. The every-minute job file, and the account page' . PHP_EOL;
$keDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0');
$keKey = $keMakeKey($keMember, 30, 2000);
$keEndIn($keKey['id'], 5 * $keDayLong);
$keMail();
$keCode = 'date_default_timezone_set("UTC");';
foreach (['DB_HOST' => DB_HOST, 'DB_PORT' => DB_PORT, 'DB_USER' => DB_USER, 'DB_PASS' => DB_PASS, 'DB_NAME' => DB_NAME, 'ENCRYPTION_KEY' => ENCRYPTION_KEY] as $keName => $keConstant) {
    $keCode .= 'define(' . var_export($keName, true) . ', ' . var_export($keConstant, true) . ');';
}
$keCode .= '$_SERVER["argv"] = ["job"]; require ' . var_export(CUERCODE_INCLUDES_DIR . 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php', true) . ';';
$keRunFile = static function (string $keCopy) use ($keCode): string {
    $keProcess = proc_open([PHP_BINARY, '-r', $keCode], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $kePipes, null, array_merge(getenv(), ['CUERCODE_DEV_SITE_COPY' => $keCopy]));
    $keText    = (string) stream_get_contents($kePipes[1]);
    fclose($kePipes[1]);
    proc_close($keProcess);
    return $keText;
};
$keText = $keRunFile('alpha');
keCheck(!str_contains($keText, 'reminders for') && $keMail() === [], 'on a test site the real job sends none');
$keText = $keRunFile('live');
$keGot  = $keMail();
keCheck(preg_match('/reminders for [1-9][0-9]* key\(s\)/', $keText) === 1 && count(array_keys(array_column($keGot, 'to'), 'member@example.test', true)) === 1, 'on the live site it queues one (' . trim(substr($keText, -200)) . ')');
$keRunFile('live');
keCheck(!in_array('member@example.test', array_column($keMail(), 'to'), true), '...and the next run none');
$keDb->query('UPDATE `tblAPIKeys` SET `lastRefusedAt` = NOW() WHERE `apiKeyID` = ' . $keTwo['id']);
$kePage = keRequest('GET', $keUrl . '/account/', [], null, $keJar);
keCheck(str_contains($kePage['body'], 'We email you before a key ends.') && str_contains($kePage['body'], 'A program still tried it on') && str_contains($kePage['body'], 'Calls: '), 'the account page shows the calls, a late try, and that reminders are sent');
$keTry($keKey['raw']);
$keList = $keApi('GET', '/keys', null, $keJar)['json']['data']['keys'][0];
keCheck($keList['id'] === $keKey['id'] && $keList['request_count'] === 1 && $keList['calls_last_24h'] === 0 && $keList['last_refused_at'] === null, 'and the API gives the same facts');
$keKeysBefore = keValue('SELECT COUNT(*) FROM `tblAPIKeys`');
$keEndIn($keKey['id'], 3600);
$keAnswer = $keApi('POST', '/account/erase', ['current_password' => $kePassword, 'confirm' => true], $keJar);
$keMail();
$keJob();
keCheck($keAnswer['status'] === 200 && $keMail() === [] && keValue('SELECT COUNT(*) FROM `tblAPIKeys`') === $keKeysBefore, 'an erased account is sent nothing, and its rows stay');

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
