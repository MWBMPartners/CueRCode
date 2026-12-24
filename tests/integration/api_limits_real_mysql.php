<?php

/**
 * ==============================================================================
 * 🗄️ CueRCode - Real-database check: a key's limits, set by a Global Admin (#236)
 * ==============================================================================
 *
 * Path: tests/integration/api_limits_real_mysql.php
 *
 * Over real HTTP (PHP's own web server) and a throwaway database:
 *   A. The /admin/limits/ screen lists every limit the plans have; a person
 *      raised there gets the new number on the next call of a key they
 *      already had, and their plan's number again once it is removed. The
 *      removed number's row is kept, marked as removed.
 *   B. An overdue payment ignores the raise; a lower number changes nothing.
 *   C. Who may change it: a reason is needed, a non-admin and a test site
 *      acting on a real member are refused, every change is in the change log.
 *   D. When the plan cannot be read, a key keeps the limits stored on it.
 *   E. 1,000 calls each with an unknown key, an ended key and no key write no
 *      error rows and no more request-log rows than the limit, while a
 *      working key from the same address keeps working. Real faults (500,
 *      503) are still logged.
 *   F. A key sent over plain HTTP is refused before it is looked up, on live
 *      and on a test site; over HTTPS it works.
 *   G. The limits for calls without a working key are changed on the settings
 *      screen; a test site uses the stricter value.
 *
 *   H. A plan with no API limit leaves keys their stored numbers and logs the
 *      set-up fault once; /health with a wrong key has the anonymous limit; a
 *      missing scope and a "../" address do not fill the error log; a dead key
 *      is recorded once a day; a number for a limit no plan has can be
 *      removed; "no limit" on bulk is not 25.
 *
 * Nothing is sent anywhere.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_limits CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *     CUERCODE_DEV_SITE_COPY=live \
 *       php tests/integration/api_limits_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 * @see         .claude/plans/app-accounts-keys-limits-plan.md (stages 1 and 2)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$alSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function alEnv(string $alKey): string
{
    $alValue = getenv('CUERCODE_IT_DB_' . $alKey);
    if ($alValue === false) {
        return '';
    }
    return $alValue;
}

$alBase = alEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $alBase) !== 1 || alEnv('HOST') === '' || alEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$alDbName = $alBase . '_limits';
$alPort   = alEnv('PORT');
if ($alPort === '') {
    $alPort = '3306';
}
$alKeyText = bin2hex(random_bytes(16));
define('DB_HOST', alEnv('HOST'));
define('DB_PORT', (int) $alPort);
define('DB_USER', alEnv('USER'));
define('DB_PASS', alEnv('PASS'));
define('DB_NAME', $alDbName);
define('ENCRYPTION_KEY', $alKeyText);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$alDb = new mysqli(alEnv('HOST'), alEnv('USER'), alEnv('PASS'), '', (int) $alPort);
$alDb->query('DROP DATABASE IF EXISTS `' . $alDbName . '`');
$alDb->query('CREATE DATABASE `' . $alDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$alDb->select_db($alDbName);
$alDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $alSqlFile) {
    $alDb->multi_query((string) file_get_contents($alSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $alSqlFile));
    do {
        $alStored = $alDb->store_result();
        if ($alStored instanceof mysqli_result) {
            $alStored->free();
        }
    } while ($alDb->more_results() && $alDb->next_result());
}

require_once $alSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_limits.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_keys.php';
$alUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
if (($alUpgrade['status'] ?? '') !== 'ok') {
    fwrite(STDERR, 'The database upgrades did not apply: ' . json_encode($alUpgrade) . PHP_EOL);
    exit(1);
}

$alFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function alCheck(bool $alPassed, string $alWhat): void
{
    if ($alPassed) {
        echo '    ok   ' . $alWhat . PHP_EOL;
    } else {
        $GLOBALS['alFailed']++;
        echo '    FAIL ' . $alWhat . PHP_EOL;
    }
}

/**
 * 🔢 One value from the test database ('' for none).
 */
function alValue(string $alSql): string
{
    $alRow = $GLOBALS['alDb']->query($alSql)->fetch_row();
    if (!is_array($alRow)) {
        return '';
    }
    return (string) $alRow[0];
}

/**
 * 🌐 One request; cookies are kept in the given jar; redirects are not followed.
 *
 * @param array<int, string>    $alHeaders
 * @param array<string, string> $alJar
 * @return array{status: int, body: string, code: string, headers: array<string, string>}
 */
function alRequest(string $alMethod, string $alUrl, array $alHeaders, ?string $alBody, array &$alJar): array
{
    if ($alJar !== []) {
        $alPairs = [];
        foreach ($alJar as $alName => $alValue) {
            $alPairs[] = $alName . '=' . $alValue;
        }
        $alHeaders[] = 'Cookie: ' . implode('; ', $alPairs);
    }
    $alHttp = ['method' => $alMethod, 'header' => implode("\r\n", $alHeaders), 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($alBody !== null) {
        $alHttp['content'] = $alBody;
    }
    $alAnswer = (string) file_get_contents($alUrl, false, stream_context_create(['http' => $alHttp]));
    $alStatus = 0;
    $alBack   = [];
    foreach ($http_response_header as $alLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $alLine, $alMatch) === 1) {
            $alStatus = (int) $alMatch[1];
        } elseif (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $alLine, $alMatch) === 1) {
            $alJar[$alMatch[1]] = $alMatch[2];
        } elseif (preg_match('/^([^:]+):\s*(.*)$/', $alLine, $alMatch) === 1) {
            $alBack[strtolower($alMatch[1])] = $alMatch[2];
        }
    }
    $alCode = '';
    $alJson = json_decode($alAnswer, true);
    if (is_array($alJson) && isset($alJson['error_code'])) {
        $alCode = (string) $alJson['error_code'];
    }
    return ['status' => $alStatus, 'body' => $alAnswer, 'code' => $alCode, 'headers' => $alBack];
}

// 👥 A Global Admin, and members on the Free plan.
$alPassword = 'Correct-Horse-' . bin2hex(random_bytes(6));
$alHash     = password_hash($alPassword, PASSWORD_ARGON2ID);
$alUsers    = [];
foreach (['admin', 'member', 'plain'] as $alWho) {
    $alEmail = $alWho . '@example.test';
    $alRole  = null;
    if ($alWho === 'admin') {
        $alRole = 1;
    }
    $alStmt = $alDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `roleID`, `status`, `emailVerifiedAt`) VALUES (?, ?, ?, 'active', NOW())");
    $alStmt->bind_param('ssi', $alEmail, $alHash, $alRole);
    $alStmt->execute();
    $alUsers[$alWho] = (int) $alStmt->insert_id;
}
$alMember = $alUsers['member'];

/**
 * 🔑 A key for an account, with the numbers it would have been made with.
 *
 * @return array{raw: string, id: int}
 */
$alMakeKey = static function (int $alUserID, int $alMin, int $alDay) use ($alDb): array {
    $alRaw    = 'cuercode_' . bin2hex(random_bytes(20));
    $alHashed = hashAPIKey($alRaw);
    $alPrefix = substr($alRaw, 0, 12);
    $alStmt   = $alDb->prepare("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, 'IT key', ?, '[\"generate\",\"preview\"]', ?, ?)");
    $alStmt->bind_param('ssiii', $alHashed, $alPrefix, $alUserID, $alMin, $alDay);
    $alStmt->execute();
    return ['raw' => $alRaw, 'id' => (int) $alStmt->insert_id];
};
$alKey = $alMakeKey($alMember, 30, 2000);

// 🖥️ The web server.
$alLogs  = [];
$alServe = static function (array $alExtra) use ($alDbName, $alKeyText, &$alLogs): array {
    $alSocket  = stream_socket_server('tcp://127.0.0.1:0');
    $alAddress = (string) stream_socket_get_name($alSocket, false);
    fclose($alSocket);
    $alLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-limits-');
    $alLogs[] = $alLog;
    $alEnvironment = getenv();
    $alEnvironment['CUERCODE_IT_HC_DB']          = $alDbName;
    $alEnvironment['CUERCODE_IT_ENCRYPTION_KEY'] = $alKeyText;
    $alEnvironment['CUERCODE_DEV_SITE_COPY']     = 'live';
    $alServer = itWebServerStart(['-S', $alAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $alLog, array_merge($alEnvironment, $alExtra));
    if ($alServer === null) {
        fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
        exit(1);
    }
    $alDeadline = microtime(true) + 20;
    while (!itWebServerAnswers($alAddress) && microtime(true) < $alDeadline) {
        usleep(50000);
    }
    return [$alServer, 'http://' . $alAddress];
};
[$alServer, $alUrl] = $alServe([]);
$alNone = [];

/**
 * 🔢 The limit a minute the API says this key has ("status" when not 200).
 *    The calls counted so far are forgotten first, unless told to keep them.
 */
$alLimitNow = static function (array $alOneKey, bool $alKeepCount = false) use ($alUrl, $alDb, &$alNone): string {
    if (!$alKeepCount) {
        $alDb->query('DELETE FROM `tblAPIRateLog`');
    }
    $alAnswer = alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: ' . $alOneKey['raw']], null, $alNone);
    if ($alAnswer['status'] !== 200) {
        return 'status ' . $alAnswer['status'];
    }
    return (string) ($alAnswer['headers']['x-ratelimit-limit'] ?? '');
};

/**
 * 🔐 The hidden form token of a page.
 */
$alFormToken = static function (string $alHtml): string {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $alHtml, $alMatch) === 1) {
        return $alMatch[1];
    }
    return '';
};

/**
 * 📤 Send a page's form the way a browser does.
 */
$alPost = static function (string $alPath, array $alFields, array &$alJar) use ($alUrl, $alFormToken): array {
    $alPage = alRequest('GET', $alUrl . $alPath, [], null, $alJar);
    $alFields['csrf_token'] = $alFormToken($alPage['body']);
    return alRequest('POST', $alUrl . $alPath, ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . $alUrl], http_build_query($alFields), $alJar);
};

echo 'A. A Global Admin raises a limit, and an existing key follows at once' . PHP_EOL;
$alAdminJar = [];
$alAnswer = $alPost('/login/', ['login_submit' => '1', 'email' => 'admin@example.test', 'password' => $alPassword], $alAdminJar);
alCheck($alAnswer['status'] === 302 || $alAnswer['status'] === 303, 'the admin signs in (' . $alAnswer['status'] . ')');
$alAnswer = $alPost('/admin/reauth/', ['reauth_submit' => '1', 'current_password' => $alPassword, 'next' => '/admin/limits/'], $alAdminJar);
alCheck($alAnswer['status'] === 302 || $alAnswer['status'] === 303, 'and confirms the password (' . $alAnswer['status'] . ')');

$alPersonPath = '/admin/limits/?person=' . $alMember;
$alPage = alRequest('GET', $alUrl . $alPersonPath, [], null, $alAdminJar);
$alMissing = [];
foreach (['API calls a minute', 'API calls a day', 'API keys', 'Saved codes', 'Codes in one bulk request', 'Dynamic codes'] as $alName) {
    if (!str_contains($alPage['body'], '<h4 class="h6 mb-0">' . $alName . '</h4>')) {
        $alMissing[] = $alName;
    }
}
alCheck($alPage['status'] === 200 && $alMissing === [], 'the screen lists every limit by a plain name (missing: ' . implode(', ', $alMissing) . ')');
$alDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.team_seats', 4) WHERE `planKey` = 'pro'");
$alPage = alRequest('GET', $alUrl . $alPersonPath, [], null, $alAdminJar);
alCheck(str_contains($alPage['body'], '<h4 class="h6 mb-0">Team seats</h4>'), 'a limit added to one plan appears by itself');

/**
 * 💾 Save one number on the real screen.
 */
$alSave = static function (string $alLimit, string $alNumber, string $alReason, array &$alJar) use ($alPost, $alMember): array {
    return $alPost('/admin/limits/?person=' . $alMember . '&limit=' . $alLimit, [
        'limits_action' => 'save', 'person' => (string) $alMember, 'limit_key' => $alLimit, 'own_number' => $alNumber, 'reason' => $alReason,
    ], $alJar);
};
$alPerMin = 'api_rate_limit_per_min';
alCheck($alLimitNow($alKey) === '30', 'the key starts with the Free plan\'s 30 a minute');
$alDb->query('INSERT INTO `tblAPIRateLog` (`apiKeyID`, `requestIP`, `endpoint`) SELECT ' . $alKey['id'] . ", '127.0.0.1', 'types' FROM `tblSettings` LIMIT 30");
alCheck($alLimitNow($alKey, true) === 'status 429', 'after 30 calls in a minute it is told to wait');
$alAnswer = $alSave($alPerMin, '120', 'Go2My.Link', $alAdminJar);
alCheck($alAnswer['status'] === 302 || $alAnswer['status'] === 303, 'the admin sets 120 (' . $alAnswer['status'] . ')');
alCheck($alLimitNow($alKey, true) === '120', 'the SAME key has 120 on its next call, and is answered again');
alCheck(alValue('SELECT `rateLimitPerMin` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $alKey['id']) === '120', 'the copy on the key is refreshed for older programs');
$alPage = alRequest('GET', $alUrl . '/admin/limits/', [], null, $alAdminJar);
alCheck(str_contains($alPage['body'], 'Go2My.Link') && str_contains($alPage['body'], 'API calls a minute'), 'the list names the limit and the reason');
$alAnswer = $alSave($alPerMin, '', 'Trial over', $alAdminJar);
alCheck($alLimitNow($alKey) === '30' && alValue('SELECT `rateLimitPerMin` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $alKey['id']) === '30', 'removing it brings 30 back at once');
alCheck(alValue("SELECT CONCAT(`limitValue`, '/', `reason`) FROM `tblUserLimitOverrides` WHERE `userID` = " . $alMember) === '0/Trial over', 'the row is kept, marked as removed, with the reason');
$alPage = alRequest('GET', $alUrl . $alPersonPath, [], null, $alAdminJar);
alCheck(str_contains($alPage['body'], 'removed: Trial over'), 'the person\'s card says it was removed and why');
$alPage = alRequest('GET', $alUrl . '/admin/limits/', [], null, $alAdminJar);
alCheck(str_contains($alPage['body'], 'Nobody has their own number yet'), 'and they are no longer in the list of people with one');

// 🔑 Whatever was stored when the key was made, the plan decides.
$alOldKey = $alMakeKey($alMember, 500, 5000);
alCheck($alLimitNow($alOldKey) === '30', 'a key stored with 500 follows the plan\'s 30');
$alListed = listApiKeysForUser($alMember);
alCheck($alListed[0]['rate_limits'] === ['per_min' => 30, 'per_day' => 2000], 'the account page and API list show the same numbers');
$alDb->query('INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (' . $alMember . ", 'api_rate_limit_per_day', -1, 'IT')");
$alDb->query('UPDATE `tblUserLimitOverrides` SET `limitValue` = 200 WHERE `userID` = ' . $alMember . " AND `limitKey` = 'api_rate_limit_per_min'");
alCheck($alLimitNow($alOldKey) === '200', 'a number changed elsewhere counts on the next call too');

echo 'B. Overdue payments and lower numbers' . PHP_EOL;
$alPro = alValue("SELECT `planID` FROM `tblSubscriptionPlans` WHERE `planKey` = 'pro'");
$alDb->query('INSERT INTO `tblSubscriptions` (`userID`, `planID`, `status`) VALUES (' . $alMember . ', ' . $alPro . ", 'active')");
alCheck($alLimitNow($alKey) === '200', 'on a plan with 120, the raised 200 still applies');
$alDb->query('UPDATE `tblUserLimitOverrides` SET `limitValue` = 60 WHERE `userID` = ' . $alMember . " AND `limitKey` = 'api_rate_limit_per_min'");
alCheck($alLimitNow($alKey) === '120', 'a number below the plan\'s changes nothing: 120, and a new plan counts at once');
$alDb->query('UPDATE `tblUserLimitOverrides` SET `limitValue` = 200 WHERE `userID` = ' . $alMember . " AND `limitKey` = 'api_rate_limit_per_min'");
$alDb->query("UPDATE `tblSubscriptions` SET `status` = 'past_due' WHERE `userID` = " . $alMember);
alCheck($alLimitNow($alKey) === '30', 'while a payment is overdue the raise is ignored (the starting plan\'s 30)');
$alDb->query('DELETE FROM `tblSubscriptions` WHERE `userID` = ' . $alMember);

echo 'C. Who may change it' . PHP_EOL;
$alAudits = "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'entitlement.update' AND `entityKey` = '" . $alMember . "'";
$alBefore = alValue($alAudits);
$alAnswer = $alSave('saved_codes', '80', '', $alAdminJar);
alCheck($alAnswer['status'] === 200 && str_contains($alAnswer['body'], 'Write a short reason') && str_contains($alAnswer['body'], 'value="80"') && alValue($alAudits) === $alBefore, 'without a reason nothing is saved, and the number typed is kept');
$alSave('saved_codes', '80', 'More room', $alAdminJar);
alCheck((int) alValue($alAudits) === (int) $alBefore + 1 && alValue("SELECT `limitValue` FROM `tblUserLimitOverrides` WHERE `limitKey` = 'saved_codes'") === '80', 'with one it is saved, with a change-log row');
$alAnswer = $alSave('no_such_limit', '80', 'Typo', $alAdminJar);
alCheck(str_contains($alAnswer['body'], 'That limit was not recognised'), 'a limit no plan has is refused');
$alPlainJar = [];
$alPost('/login/', ['login_submit' => '1', 'email' => 'plain@example.test', 'password' => $alPassword], $alPlainJar);
$alAnswer = $alSave('saved_codes', '900', 'Me too', $alPlainJar);
alCheck($alAnswer['status'] === 404 && alValue("SELECT `limitValue` FROM `tblUserLimitOverrides` WHERE `limitKey` = 'saved_codes'") === '80', 'a member who is not an admin gets "not found" and changes nothing');
$alAsAdmin = ['userID' => $alUsers['admin'], 'email' => 'admin@example.test', 'displayName' => ''];
$alRefused = adminSetUserLimitOverride(['userID' => $alUsers['plain']], $alMember, 'saved_codes', 900, 'Me too');
alCheck($alRefused['ok'] === false && str_contains($alRefused['message'], 'Only a Global Admin'), 'nor through the function behind the screen');
siteCopyValuesPretend('alpha');
$alRefused = adminSetUserLimitOverride($alAsAdmin, $alMember, 'saved_codes', 900, 'From alpha');
alCheck($alRefused['ok'] === false && str_contains($alRefused['message'], 'test site'), 'a test site cannot change a real member');
siteCopyValuesPretend(null);
$alDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.code_keep_longest_days', 90) WHERE `planKey` = 'free'");
$alPage = alRequest('GET', $alUrl . $alPersonPath . '&limit=code_keep_longest_days', [], null, $alAdminJar);
alCheck(str_contains($alPage['body'], 'Longest time an unsaved code is kept') && !str_contains($alPage['body'], 'id="change-limit"'), 'a limit that belongs to the plan alone is shown without a form');
$alRefused = adminSetUserLimitOverride($alAsAdmin, $alMember, 'code_keep_longest_days', 900, 'Longer');
alCheck($alRefused['ok'] === false && str_contains($alRefused['message'], 'belongs to the plan'), 'and cannot be saved for one person');

echo 'D. The plan cannot be read' . PHP_EOL;
$alDb->query('UPDATE `tblAPIKeys` SET `rateLimitPerMin` = 77 WHERE `apiKeyID` = ' . $alKey['id']);
foreach (['tblSubscriptionPlans', 'tblSubscriptions'] as $alTable) {
    $alDb->query('RENAME TABLE `' . $alTable . '` TO `' . $alTable . '_away`');
    alCheck($alLimitNow($alKey) === '77', $alTable . ' not readable: the key keeps the 77 stored on it (' . $alLimitNow($alKey) . ')');
    $alDb->query('RENAME TABLE `' . $alTable . '_away` TO `' . $alTable . '`');
}
$alFreeLimits = alValue("SELECT `limitsJSON` FROM `tblSubscriptionPlans` WHERE `planKey` = 'free'");
$alDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = 'null' WHERE `planKey` = 'free'");
alCheck($alLimitNow($alKey) === '77', 'damaged plan limits: the same');
$alDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = '" . $alDb->real_escape_string($alFreeLimits) . "' WHERE `planKey` = 'free'");
alCheck($alLimitNow($alKey) === '200', 'readable again: the account\'s own numbers are back');

echo 'E. A flood of refused calls' . PHP_EOL;
$alErrorRows = 'SELECT COUNT(*) FROM `tblErrorLog`';
$alLogRows   = 'SELECT COUNT(*) FROM `tblAPIRateLog`';
$alEnded     = $alMakeKey($alMember, 30, 2000);
$alDb->query('UPDATE `tblAPIKeys` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE `apiKeyID` = ' . $alEnded['id']);
$alOff = $alMakeKey($alMember, 30, 2000);
$alDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `apiKeyID` = ' . $alOff['id']);
$alSuspended = $alMakeKey($alUsers['plain'], 30, 2000);
$alDb->query("UPDATE `tblUsers` SET `status` = 'suspended' WHERE `userID` = " . $alUsers['plain']);

/**
 * 🌊 Send many calls; count the answers, and how a working key fared midway.
 *
 * @return array{answers: array<int, int>, working: array<int, int>}
 */
$alFlood = static function (int $alTimes, string $alMethod, string $alPath, array $alHeaders, ?string $alBody) use ($alUrl, $alKey): array {
    $alAnswers = [];
    $alWorking = [];
    $alJar     = [];
    for ($alCall = 1; $alCall <= $alTimes; $alCall++) {
        $alStatus = alRequest($alMethod, $alUrl . $alPath, $alHeaders, $alBody, $alJar)['status'];
        $alAnswers[$alStatus] = ($alAnswers[$alStatus] ?? 0) + 1;
        if ($alCall % 250 === 0) {
            $alWorking[] = alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: ' . $alKey['raw']], null, $alJar)['status'];
        }
    }
    ksort($alAnswers);
    return ['answers' => $alAnswers, 'working' => $alWorking];
};
$alJson   = 'Content-Type: application/json';
$alFloods = [
    // [name, how many, method, path, headers, body]
    ['an unknown key', 1000, 'GET', '/api/v1/types', ['X-API-Key: cuercode_' . str_repeat('0', 40)], null],
    ['an ended key', 1000, 'POST', '/api/v1/generate', ['X-API-Key: ' . $alEnded['raw'], $alJson], '{}'],
    ['no key, where one is needed', 1000, 'POST', '/api/v1/generate', [$alJson], '{}'],
    ['no key, where none is needed', 1000, 'GET', '/api/v1/types', [], null],
    ['a switched-off key', 50, 'GET', '/api/v1/types', ['X-API-Key: ' . $alOff['raw']], null],
    ['a key of a suspended account', 50, 'GET', '/api/v1/types', ['X-API-Key: ' . $alSuspended['raw']], null],
    ['an unknown key on /auth/*', 50, 'POST', '/api/v1/auth/logout', ['X-API-Key: cuercode_' . str_repeat('1', 40), $alJson], '{}'],
    ['a wrong form token', 50, 'POST', '/api/v1/generate', ['X-CSRF-Token: wrong', $alJson], '{}'],
    ['an unknown address', 50, 'GET', '/api/v1/no-such-thing', [], null],
    ['a wrong method', 50, 'DELETE', '/api/v1/types', [], null],
];
foreach ($alFloods as [$alName, $alTimes, $alMethod, $alPath, $alHeaders, $alBody]) {
    $alDb->query('DELETE FROM `tblAPIRateLog`');
    $alErrorsBefore = (int) alValue($alErrorRows);
    $alStarted      = microtime(true);
    $alResult       = $alFlood($alTimes, $alMethod, $alPath, $alHeaders, $alBody);
    $alMinutes      = (int) ceil((microtime(true) - $alStarted) / 60);
    $alNewErrors    = (int) alValue($alErrorRows) - $alErrorsBefore;
    $alNewRows      = (int) alValue($alLogRows . ' WHERE `apiKeyID` IS NULL');
    // 🔢 10 a minute, so a slow run may pass one more minute's worth.
    alCheck($alNewErrors === 0 && $alNewRows <= 10 * ($alMinutes + 1) && !isset($alResult['answers'][200]) === ($alName !== 'no key, where none is needed'), $alTimes . ' calls with ' . $alName . ': ' . $alNewErrors . ' error rows, ' . $alNewRows . ' request-log rows (' . json_encode($alResult['answers']) . ')');
    if ($alTimes >= 1000) {
        alCheck($alResult['working'] === [200, 200, 200, 200], '...and a working key from the same address kept working (' . implode(' ', $alResult['working']) . ')');
    }
}
$alDb->query('DELETE FROM `tblAPIRateLog`');
$alErrorsBefore = (int) alValue($alErrorRows);
$alDb->query('RENAME TABLE `tblQRCodeTypes` TO `tblQRCodeTypes_away`');
$alAnswer = alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: ' . $alKey['raw']], null, $alNone);
$alDb->query('RENAME TABLE `tblQRCodeTypes_away` TO `tblQRCodeTypes`');
alCheck($alAnswer['status'] === 500 && (int) alValue($alErrorRows) > $alErrorsBefore, 'a real fault (500 ' . $alAnswer['code'] . ') is still logged');
$alErrorsBefore = (int) alValue($alErrorRows);
$alDb->query('RENAME TABLE `tblAPIKeys` TO `tblAPIKeys_away`');
$alAnswer = alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: ' . $alKey['raw']], null, $alNone);
$alDb->query('RENAME TABLE `tblAPIKeys_away` TO `tblAPIKeys`');
alCheck($alAnswer['status'] === 503 && (int) alValue($alErrorRows) > $alErrorsBefore, 'and so is a 503 (' . $alAnswer['code'] . ')');

echo 'F. Keys over plain HTTP' . PHP_EOL;
$alUsed = 'SELECT `lastUsedAt` FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $alKey['id'];
$alAdminKey = $alMakeKey($alUsers['admin'], 30, 2000);
foreach (['live', 'alpha'] as $alCopy) {
    // 🌐 CUERCODE_DEV_REQUIRE_HTTPS switches the exemption of PHP's own web
    //    server off, so this is the rule a real server follows.
    [$alPlainServer, $alPlainUrl]   = $alServe(['CUERCODE_DEV_REQUIRE_HTTPS' => '1', 'CUERCODE_DEV_SITE_COPY' => $alCopy]);
    [$alSecureServer, $alSecureUrl] = $alServe(['CUERCODE_DEV_REQUIRE_HTTPS' => '1', 'CUERCODE_IT_HTTPS' => '1', 'CUERCODE_DEV_SITE_COPY' => $alCopy]);
    $alDb->query('DELETE FROM `tblAPIRateLog`');
    $alDb->query("UPDATE `tblAPIKeys` SET `lastUsedAt` = '2026-01-02 03:04:05'");
    $alErrorsBefore = (int) alValue($alErrorRows);
    $alSeen = [];
    foreach ([['GET', '/types', null], ['POST', '/generate', '{}'], ['GET', '/health', null], ['POST', '/auth/logout', '{}'], ['GET', '/no-such-thing', null]] as [$alMethod, $alPath, $alBody]) {
        foreach (['X-Forwarded-Proto: https', 'X-Forwarded-Proto: http'] as $alClaim) {
            $alAnswer = alRequest($alMethod, $alPlainUrl . '/api/v1' . $alPath, ['X-API-Key: ' . $alAdminKey['raw'], $alClaim, $alJson], $alBody, $alNone);
            $alSeen[] = $alAnswer['status'] . ' ' . $alAnswer['code'];
        }
    }
    alCheck(array_values(array_unique($alSeen)) === ['403 HTTPS_REQUIRED'] && str_contains($alAnswer['body'], 'exposed'), $alCopy . ': over plain HTTP the key is refused on every address (' . implode(', ', array_unique($alSeen)) . ')');
    alCheck(alValue('SELECT COUNT(*) FROM `tblAPIKeys` WHERE `lastUsedAt` <> \'2026-01-02 03:04:05\'') === '0' && (int) alValue($alErrorRows) === $alErrorsBefore && alValue($alLogRows) === '0', $alCopy . ': its "last used" did not change, and nothing was logged');
    $alAnswer = alRequest('GET', $alSecureUrl . '/api/v1/types', ['X-API-Key: ' . $alAdminKey['raw']], null, $alNone);
    alCheck($alAnswer['status'] === 200 && alValue('SELECT `lastUsedAt` > \'2026-02-01\' FROM `tblAPIKeys` WHERE `apiKeyID` = ' . $alAdminKey['id']) === '1', $alCopy . ': over HTTPS it works, and "last used" changes (' . $alAnswer['status'] . ' ' . $alAnswer['code'] . ')');
    $alAnswer = alRequest('GET', $alPlainUrl . '/api/v1/types', [], null, $alNone);
    if ($alCopy === 'live') {
        alCheck($alAnswer['status'] === 200, 'live: a call without a key is not affected');
    } else {
        alCheck($alAnswer['code'] === 'TEST_SITE_TESTERS_ONLY', 'alpha: a call without a key is for testers only, as before');
        $alAnswer = alRequest('GET', $alSecureUrl . '/api/v1/types', ['X-API-Key: ' . $alKey['raw']], null, $alNone);
        alCheck($alAnswer['code'] === 'TEST_SITE_TESTERS_ONLY', 'alpha: over HTTPS a key of somebody who is not a tester is refused as before');
    }
    itWebServerStop($alPlainServer);
    itWebServerStop($alSecureServer);
}

echo 'G. The limits on the settings screen' . PHP_EOL;
$alPage = alRequest('GET', $alUrl . '/admin/settings/', [], null, $alAdminJar);
if (!str_contains($alPage['body'], 'name="f[api_rate_limit_refused_key_per_min]"')) {
    // 🔐 The password was confirmed a while ago: do it again.
    $alPost('/admin/reauth/', ['reauth_submit' => '1', 'current_password' => $alPassword, 'next' => '/admin/settings/'], $alAdminJar);
    $alPage = alRequest('GET', $alUrl . '/admin/settings/', [], null, $alAdminJar);
}
// ✂️ The part of the page from this section's own field to its form's end.
$alForm = (string) strstr((string) strstr($alPage['body'], 'name="section" value="api"'), '</form>', true);
preg_match('/name="fp" value="([^"]*)"/', $alForm, $alMatch);
$alFields = ['settings_action' => 'save_section', 'section' => 'api', 'fp' => $alMatch[1] ?? ''];
preg_match_all('/name="f\[(api_rate_limit_[a-z_]+)\]"/', $alForm, $alNames);
alCheck(count(array_unique($alNames[1])) === 6, 'the section has all six limits (' . count(array_unique($alNames[1])) . ')');
$alNumbers = ['api_rate_limit_anonymous_per_min' => '4', 'api_rate_limit_anonymous_per_day' => '50', 'api_rate_limit_csrf_per_min' => '25', 'api_rate_limit_csrf_per_day' => '900', 'api_rate_limit_refused_key_per_min' => '3', 'api_rate_limit_refused_key_per_day' => '40'];
$alPost('/admin/settings/', $alFields + ['f' => ['api_rate_limit_refused_key_per_min' => '0'] + $alNumbers], $alAdminJar);
alCheck(alValue("SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` = 'api_rate_limit_refused_key_per_min'") === '0', 'a limit of 0 is refused');
$alAnswer = $alPost('/admin/settings/', $alFields + ['f' => $alNumbers], $alAdminJar);
$alSaved  = $alDb->query("SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `settingKey` LIKE 'api\\_rate\\_limit\\_%' ORDER BY `settingKey`")->fetch_all(MYSQLI_ASSOC);
$alSaved  = array_column($alSaved, 'settingValue', 'settingKey');
ksort($alNumbers);
ksort($alSaved);
alCheck($alSaved === $alNumbers, 'all six are saved (' . $alAnswer['status'] . ')');
alCheck((int) alValue("SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` LIKE 'setting%'") >= 1, 'with a change-log row');
$alDb->query('DELETE FROM `tblAPIRateLog`');
$alSeen = [];
for ($alCall = 0; $alCall < 5; $alCall++) {
    $alSeen[] = alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: cuercode_' . str_repeat('0', 40)], null, $alNone)['status'];
}
alCheck($alSeen === [401, 401, 401, 429, 429], 'the refused-key limit of 3 applies from the next call (' . implode(' ', $alSeen) . ')');
$alSeen = [];
for ($alCall = 0; $alCall < 5; $alCall++) {
    $alSeen[] = alRequest('GET', $alUrl . '/api/v1/types', [], null, $alNone)['status'];
}
alCheck($alSeen === [200, 200, 200, 200, 429], 'and so does the limit of 4 without a key (' . implode(' ', $alSeen) . ')');
$alPage = alRequest('GET', $alUrl . '/developers/errors/', [], null, $alNone);
alCheck(str_contains($alPage['body'], '4 requests/minute, 50 requests/day') && str_contains($alPage['body'], '25 requests/minute, 900 requests/day') && str_contains($alPage['body'], '3 requests/minute, 40 requests/day'), 'the developer page shows the limits as they are set');

// 🧪 A test site: the stricter of live's value and its own.
$alOwn = $alDb->prepare("INSERT INTO `tblSiteCopyValues` (`siteCopy`, `dataKind`, `rowKey`, `valueText`) VALUES ('alpha', 'setting', ?, ?)");
foreach (['api_rate_limit_refused_key_per_min' => '2', 'api_rate_limit_anonymous_per_min' => '900'] as $alName => $alNumber) {
    $alOwn->bind_param('ss', $alName, $alNumber);
    $alOwn->execute();
}
siteCopyValuesPretend('alpha');
clearConfigCache();
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php';
alCheck(apiRefusedKeyRateLimits() === ['perMin' => 2, 'perDay' => 40] && apiLimitSetting('api_rate_limit_anonymous_per_min') === 4, 'on alpha its stricter 2 applies, and its looser 900 does not (live\'s 4 does)');
siteCopyValuesPretend(null);
clearConfigCache();
alCheck(apiRefusedKeyRateLimits() === ['perMin' => 3, 'perDay' => 40], 'live is not affected');

echo 'H. Review fixes' . PHP_EOL;
$alDb->query('DELETE FROM `tblAPIRateLog`');
$alDb->query('DELETE FROM `tblUserLimitOverrides`');
$alFreeLimits = alValue("SELECT `limitsJSON` FROM `tblSubscriptionPlans` WHERE `planKey` = 'free'");
$alDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_REMOVE(`limitsJSON`, '$.api_rate_limit_per_min') WHERE `planKey` = 'free'");
$alDb->query('UPDATE `tblAPIKeys` SET `rateLimitPerMin` = 77 WHERE `apiKeyID` = ' . $alKey['id']);
$alErrorsBefore = (int) alValue($alErrorRows);
$alSeen = [$alLimitNow($alKey), $alLimitNow($alKey), $alLimitNow($alKey)];
alCheck($alSeen === ['77', '77', '77'], 'a plan with no per-minute limit: the key keeps its stored 77 (' . implode(' ', $alSeen) . ')');
alCheck((int) alValue($alErrorRows) === $alErrorsBefore + 1, 'and the set-up fault is logged once, not on every call (' . ((int) alValue($alErrorRows) - $alErrorsBefore) . ')');
$alDb->query('UPDATE `tblAPIKeys` SET `rateLimitPerMin` = 0 WHERE `apiKeyID` = ' . $alKey['id']);
alCheck($alLimitNow($alKey) === '60', 'a key stored with 0 is not left blocked (60)');
featuresCacheStore('clearAll');
alCheck(resolveClampedApiKeyRateLimits($alMember) === [60, 1000], 'a key made meanwhile would be stored with the ordinary 60 and 1000, not 0');
$alDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = '" . $alDb->real_escape_string($alFreeLimits) . "' WHERE `planKey` = 'free'");
alCheck($alLimitNow($alKey) === '30', 'the limit put back applies again');

$alDb->query('DELETE FROM `tblAPIRateLog`');
$alAnswer = alRequest('GET', $alUrl . '/api/v1/health', ['X-API-Key: cuercode_' . str_repeat('0', 40)], null, $alNone);
alCheck(($alAnswer['headers']['x-ratelimit-limit'] ?? '') === '4', '/health with a wrong key has the limit of a call without a key (' . ($alAnswer['headers']['x-ratelimit-limit'] ?? '') . ')');

$alDb->query('DELETE FROM `tblAPIRateLog`');
$alNarrow = $alMakeKey($alMember, 30, 2000);
$alDb->query('DELETE FROM `tblUserLimitOverrides`');
$alErrorsBefore = (int) alValue($alErrorRows);
$alSeen = [];
for ($alCall = 0; $alCall < 45; $alCall++) {
    $alSeen[] = alRequest('DELETE', $alUrl . '/api/v1/qrcodes/00000000-0000-4000-8000-000000000000', ['X-API-Key: ' . $alNarrow['raw']], null, $alNone)['status'];
}
$alCounts = array_count_values($alSeen);
alCheck($alCounts === [403 => 30, 429 => 15] && (int) alValue($alErrorRows) - $alErrorsBefore === 30, 'a missing scope counts against the key: 30 answered and logged, then 429 (' . json_encode($alCounts) . ')');

$alErrorsBefore = (int) alValue($alErrorRows);
// 🔌 Sent by hand: the address must arrive with its ".." untouched.
$alSocket = stream_socket_client('tcp://' . substr($alUrl, 7));
fwrite($alSocket, "GET /api/v1/../x HTTP/1.1\r\nHost: " . substr($alUrl, 7) . "\r\nConnection: close\r\n\r\n");
$alRaw = (string) stream_get_contents($alSocket);
fclose($alSocket);
alCheck(str_contains($alRaw, 'BAD_REQUEST') && (int) alValue($alErrorRows) === $alErrorsBefore, 'a "../" address is refused and not logged as an error');

$alDb->query('DELETE FROM `tblActivityLog` WHERE `activityType` = \'api_key_refused\'');
foreach (['off' => $alOff, 'ended' => $alEnded, 'suspended' => $alSuspended] as $alWhich => $alDead) {
    $alDb->query('DELETE FROM `tblAPIRateLog`');
    for ($alCall = 0; $alCall < 3; $alCall++) {
        alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: ' . $alDead['raw']], null, $alNone);
    }
    $alRows = 'SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` = \'api_key_refused\' AND `entityID` = ' . $alDead['id'];
    alCheck(alValue($alRows) === '1', 'key ' . $alWhich . ': used 3 times, recorded once (' . alValue($alRows) . ')');
}
$alDb->query('UPDATE `tblActivityLog` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 25 HOUR) WHERE `activityType` = \'api_key_refused\'');
$alDb->query('DELETE FROM `tblAPIRateLog`');
alRequest('GET', $alUrl . '/api/v1/types', ['X-API-Key: ' . $alOff['raw']], null, $alNone);
alCheck(alValue('SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` = \'api_key_refused\' AND `entityID` = ' . $alOff['id']) === '2', 'and again after a day');
alCheck(alValue('SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityDetail` LIKE \'%cuercode\\_%\' AND `activityType` = \'api_key_refused\'') === '0', 'the key itself is never written');

$alDb->query('INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (' . $alMember . ", 'gone_limit', 9, 'Old plan')");
$alPage = alRequest('GET', $alUrl . $alPersonPath . '&limit=gone_limit', [], null, $alAdminJar);
if (!str_contains($alPage['body'], 'id="limits-reason"')) {
    $alPost('/admin/reauth/', ['reauth_submit' => '1', 'current_password' => $alPassword, 'next' => '/admin/limits/'], $alAdminJar);
    $alPage = alRequest('GET', $alUrl . $alPersonPath . '&limit=gone_limit', [], null, $alAdminJar);
}
alCheck(str_contains($alPage['body'], '<h4 class="h6 mb-0">Gone limit</h4>') && str_contains($alPage['body'], 'No plan has this limit now') && !str_contains($alPage['body'], 'id="limits-number"'), 'a number for a limit no plan has is shown, with removal only');
$alRefused = adminSetUserLimitOverride($alAsAdmin, $alMember, 'gone_limit', 12, 'More');
alCheck($alRefused['ok'] === false, 'it cannot be changed to another number');
$alPost('/admin/limits/?person=' . $alMember . '&limit=gone_limit', ['limits_action' => 'save', 'person' => (string) $alMember, 'limit_key' => 'gone_limit', 'remove' => '1', 'reason' => 'Tidy'], $alAdminJar);
alCheck(alValue("SELECT CONCAT(`limitValue`, '/', `reason`) FROM `tblUserLimitOverrides` WHERE `limitKey` = 'gone_limit'") === '0/Tidy', 'and is removed on the screen, the row kept');

// 📦 "No limit" for bulk: 26 items are taken (25 was the old answer).
$alDb->query('INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (' . $alMember . ", 'bulk_batch_size', -1, 'IT')");
$alBulkKey = $alMakeKey($alMember, 30, 2000);
$alDb->query('UPDATE `tblAPIKeys` SET `permissions` = \'["bulk"]\' WHERE `apiKeyID` = ' . $alBulkKey['id']);
$alItems = array_fill(0, 26, ['type' => 'url', 'input' => ['url' => 'https://example.test/']]);
$alAnswer = alRequest('POST', $alUrl . '/api/v1/bulk-generate', ['X-API-Key: ' . $alBulkKey['raw'], $alJson], (string) json_encode(['items' => $alItems]), $alNone);
alCheck($alAnswer['status'] === 200, '26 items with "no limit" are made (' . $alAnswer['status'] . ' ' . $alAnswer['code'] . ')');

// 🧹 Stop the server and remove the database and the logs.
itWebServerStop($alServer);
$alDb->query('DROP DATABASE `' . $alDbName . '`');
if ($alFailed > 0) {
    echo $alFailed . ' check(s) failed. Server logs: ' . implode(' ', $alLogs) . PHP_EOL;
    exit(1);
}
foreach ($alLogs as $alLog) {
    unlink($alLog);
}
echo 'All checks passed.' . PHP_EOL;
exit(0);
