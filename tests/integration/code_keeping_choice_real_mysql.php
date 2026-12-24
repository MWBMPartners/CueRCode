<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: accounts and apps choose keeping times (#232)
 * ==============================================================================
 *
 * Path: tests/integration/code_keeping_choice_real_mysql.php
 *
 * Retention plan, stage 6. Against a real MySQL or MariaDB server and over
 * real HTTP, with two accounts and their API keys:
 *   - "keep_days" on generate, barcode and save: used, and refused with the
 *     allowed range when it is outside it;
 *   - a plan's own longest time, and a plan without one (the site's applies);
 *   - the account's choice, through the API and through the page's own form;
 *     nothing changes the date of a code already made;
 *   - listing, showing and deleting codes made but not saved, and that one
 *     account can never list, see or delete another's;
 *   - the job deletes a code saved for a set time, and no other saved code;
 *   - "Download my data" and erasing; the privacy page and the backup period.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_", and keeps its pictures in a
 *    temporary folder of its own, never in this checkout's _uploads.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_choice CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/code_keeping_choice_real_mysql.php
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

$kcSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function kcEnv(string $kcKey): string
{
    $kcValue = getenv('CUERCODE_IT_DB_' . $kcKey);
    if ($kcValue === false) {
        return '';
    }
    return $kcValue;
}

$kcBase = kcEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $kcBase) !== 1 || kcEnv('HOST') === '' || kcEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$kcDbName = $kcBase . '_choice';
$kcPort   = kcEnv('PORT');
if ($kcPort === '') {
    $kcPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

// 📁 A picture folder of our own.
$kcUploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_kc_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($kcUploads, 0700);
mkdir($kcUploads . 'qrcodes', 0700);
$kcUploads = realpath($kcUploads) . DIRECTORY_SEPARATOR;

define('DB_HOST', kcEnv('HOST'));
define('DB_PORT', (int) $kcPort);
define('DB_USER', kcEnv('USER'));
define('DB_PASS', kcEnv('PASS'));
define('DB_NAME', $kcDbName);
define('ENCRYPTION_KEY', bin2hex(random_bytes(32)));
define('CUERCODE_UPLOADS_DIR', $kcUploads);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$kcDb = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
$kcDb->query("SET time_zone = '+00:00'");
$kcDb->query('DROP DATABASE IF EXISTS `' . $kcDbName . '`');
$kcDb->query('CREATE DATABASE `' . $kcDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$kcDb->select_db($kcDbName);
foreach (['install.sql', 'seed_data.sql'] as $kcSqlFile) {
    $kcDb->multi_query((string) file_get_contents($kcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $kcSqlFile));
    do {
        $kcStored = $kcDb->store_result();
        if ($kcStored instanceof mysqli_result) {
            $kcStored->free();
        }
    } while ($kcDb->more_results() && $kcDb->next_result());
}

require_once $kcSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';

$kcFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function kcCheck(bool $kcPassed, string $kcWhat): void
{
    if ($kcPassed) {
        echo '    ok   ' . $kcWhat . PHP_EOL;
    } else {
        $GLOBALS['kcFailed']++;
        echo '    FAIL ' . $kcWhat . PHP_EOL;
    }
}

/**
 * 🌐 One request; cookies are kept in the given jar.
 *
 * @param array<int, string>    $kcHeaders
 * @param array<string, string> $kcJar
 * @return array{status: int, body: string, json: array<string, mixed>, data: array<string, mixed>, code: string}
 */
function kcRequest(string $kcMethod, string $kcPath, array $kcHeaders, ?string $kcBody, array &$kcJar): array
{
    if ($kcJar !== []) {
        $kcPairs = [];
        foreach ($kcJar as $kcName => $kcValue) {
            $kcPairs[] = $kcName . '=' . $kcValue;
        }
        $kcHeaders[] = 'Cookie: ' . implode('; ', $kcPairs);
    }
    $kcHttp = ['method' => $kcMethod, 'header' => implode("\r\n", $kcHeaders), 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($kcBody !== null) {
        $kcHttp['content'] = $kcBody;
    }
    $kcAnswer = (string) file_get_contents('http://' . $GLOBALS['kcAddress'] . $kcPath, false, stream_context_create(['http' => $kcHttp]));
    $kcStatus = 0;
    foreach ($http_response_header as $kcLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $kcLine, $kcMatch) === 1) {
            $kcStatus = (int) $kcMatch[1];
        }
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $kcLine, $kcMatch) === 1) {
            $kcJar[$kcMatch[1]] = $kcMatch[2];
        }
    }
    $kcJson = json_decode($kcAnswer, true);
    if (!is_array($kcJson)) {
        $kcJson = [];
    }
    $kcData = [];
    if (isset($kcJson['data']) && is_array($kcJson['data'])) {
        $kcData = $kcJson['data'];
    }
    return ['status' => $kcStatus, 'body' => $kcAnswer, 'json' => $kcJson, 'data' => $kcData, 'code' => (string) ($kcJson['error_code'] ?? '')];
}

/**
 * 🔑 One API request with an account's key ('' = no key at all).
 *
 * @param array<string, mixed>|null $kcBody
 * @return array{status: int, body: string, json: array<string, mixed>, data: array<string, mixed>, code: string}
 */
function kcApi(string $kcWho, string $kcMethod, string $kcRoute, ?array $kcBody = null): array
{
    $kcHeaders = ['Content-Type: application/json'];
    if ($kcWho !== '') {
        $kcHeaders[] = 'X-API-Key: ' . $GLOBALS['kcKeys'][$kcWho];
    }
    $kcText = null;
    if ($kcBody !== null) {
        $kcText = (string) json_encode($kcBody);
    }
    $kcJar = [];
    return kcRequest($kcMethod, '/api/v1/' . $kcRoute, $kcHeaders, $kcText, $kcJar);
}

/**
 * ✨ Make a code with an account's key; its id.
 *
 * @param array<string, mixed> $kcMore
 */
function kcMake(string $kcWho, array $kcMore = []): string
{
    $kcMade = kcApi($kcWho, 'POST', 'generate', array_merge(['type' => 'url', 'input' => ['url' => 'https://example.com/' . bin2hex(random_bytes(6))]], $kcMore));
    return (string) ($kcMade['data']['uuid'] ?? '');
}

/**
 * 🔤 One code's record ([] when there is none), with "days" from making to deleting.
 *
 * @return array<string, mixed>
 */
function kcRow(string $kcUuid): array
{
    $kcStmt = $GLOBALS['kcDb']->prepare('SELECT *, TIMESTAMPDIFF(DAY, `createdAt`, `keepUntil`) AS `days` FROM `tblQRCodes` WHERE `qrUUID` = ?');
    $kcStmt->bind_param('s', $kcUuid);
    $kcStmt->execute();
    $kcFound = $kcStmt->get_result()->fetch_assoc();
    if (!is_array($kcFound)) {
        return [];
    }
    return $kcFound;
}

/**
 * 🗓️ The rule and the days of a code, to compare in one go.
 *
 * @return array{0: string|null, 1: int|null}
 */
function kcKept(string $kcUuid): array
{
    $kcFound = kcRow($kcUuid);
    return [$kcFound['keepRule'] ?? 'no record', $kcFound['days'] ?? null];
}

/**
 * 🎚️ Save (or with null, remove) a setting directly.
 */
function kcSetting(string $kcKey, ?string $kcValue): void
{
    $kcStmt = $GLOBALS['kcDb']->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ?');
    $kcStmt->bind_param('s', $kcKey);
    $kcStmt->execute();
    if ($kcValue !== null) {
        $kcStmt = $GLOBALS['kcDb']->prepare("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES (?, ?, 'integer')");
        $kcStmt->bind_param('ss', $kcKey, $kcValue);
        $kcStmt->execute();
    }
}

/**
 * 💳 Give (or with null, take away) every plan's own longest time.
 */
function kcPlanLimit(?int $kcDays): void
{
    $kcSql = "JSON_REMOVE(`limitsJSON`, '$.code_keep_longest_days')";
    if ($kcDays !== null) {
        $kcSql = "JSON_SET(`limitsJSON`, '$.code_keep_longest_days', " . $kcDays . ')';
    }
    $GLOBALS['kcDb']->query('UPDATE `tblSubscriptionPlans` SET `limitsJSON` = ' . $kcSql);
}

echo 'A. Set-up' . PHP_EOL;
$kcUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
// 🔑 #236: a key follows its account's plan, so give the Free plan room for the calls below.
$kcDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 500, '$.api_rate_limit_per_day', 5000) WHERE `planKey` = 'free'");
kcCheck(($kcUpgrade['status'] ?? '') === 'ok', 'the upgrades apply');

// 👥 Two accounts with a key each, and a key that belongs to nobody.
$kcPassword = 'Correct-Horse-' . bin2hex(random_bytes(6));
$kcHash     = password_hash($kcPassword, PASSWORD_ARGON2ID);
$kcUsers    = [];
$kcKeys     = [];
foreach (['ada', 'bob', 'nobody'] as $kcWho) {
    $kcUserId = null;
    if ($kcWho !== 'nobody') {
        $kcEmail = $kcWho . '@example.test';
        $kcStmt  = $kcDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES (?, ?, 'active', NOW())");
        $kcStmt->bind_param('ss', $kcEmail, $kcHash);
        $kcStmt->execute();
        $kcUserId = (int) $kcStmt->insert_id;
        $kcUsers[$kcWho] = $kcUserId;
    }
    $kcKeys[$kcWho] = 'cuercode_' . bin2hex(random_bytes(20));
    $kcHashed = hashAPIKey($kcKeys[$kcWho]);
    $kcPrefix = substr($kcKeys[$kcWho], 0, 12);
    $kcScopes = '["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write"]';
    $kcStmt   = $kcDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 5000, 50000)');
    $kcStmt->bind_param('ssis', $kcHashed, $kcPrefix, $kcUserId, $kcScopes);
    $kcStmt->execute();
}

$kcSocket  = stream_socket_server('tcp://127.0.0.1:0');
$kcAddress = (string) stream_socket_get_name($kcSocket, false);
fclose($kcSocket);
$kcLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-choice-');
$kcServer = itWebServerStart(['-S', $kcAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $kcLog, array_merge(getenv(), [
    'CUERCODE_IT_HC_DB'          => $kcDbName,
    'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY,
    'CUERCODE_IT_UPLOADS_DIR'    => $kcUploads,
    'CUERCODE_DEV_SITE_COPY'     => 'live',
]));
if ($kcServer === null) {
    fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
    exit(1);
}
$kcDeadline = microtime(true) + 20;
while (!itWebServerAnswers($kcAddress) && microtime(true) < $kcDeadline) {
    usleep(50000);
}

// ------------------------------------------------------------------------
echo 'B. keep_days when a code is made' . PHP_EOL;
$kcMade = kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 7]);
$kcWeek = (string) ($kcMade['data']['uuid'] ?? '');
kcCheck($kcMade['status'] === 200 && kcKept($kcWeek) === ['chosen', 7], 'generate, 7 days: ' . json_encode(kcKept($kcWeek)));
kcCheck(($kcMade['data']['keep_until'] ?? '') === apiDateTime((string) kcRow($kcWeek)['keepUntil']), 'the answer says when it is deleted: ' . (string) ($kcMade['data']['keep_until'] ?? ''));
$kcMade = kcApi('ada', 'POST', 'barcode', ['symbology' => 'code128', 'data' => 'KEEP', 'keep_days' => 400]);
kcCheck(kcKept((string) ($kcMade['data']['uuid'] ?? '')) === ['chosen', 400] && is_string($kcMade['data']['keep_until'] ?? null), 'barcode, 400 days (' . $kcMade['status'] . ')');
$kcMade    = kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => -1]);
$kcForever = (string) ($kcMade['data']['uuid'] ?? '');
kcCheck(kcKept($kcForever) === ['chosen', null] && array_key_exists('keep_until', $kcMade['data']) && $kcMade['data']['keep_until'] === null, '-1: until deleted');
$kcPlain = kcMake('ada');
kcCheck(kcKept($kcPlain) === ['account', 30], 'left out: the site\'s 30 days');

$kcCount   = static function () use ($kcDb): int {
    return (int) $kcDb->query('SELECT COUNT(*) FROM `tblQRCodes`')->fetch_row()[0];
};
$kcBefore  = $kcCount();
$kcRefusal = kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 3651]);
kcCheck($kcRefusal['status'] === 400 && $kcRefusal['code'] === 'KEEP_DAYS_OUT_OF_RANGE' && str_contains((string) $kcRefusal['json']['message'], '1 to 3650 days'), 'too long: refused, and the message gives the range: ' . (string) ($kcRefusal['json']['message'] ?? ''));
kcCheck([$kcRefusal['data']['shortest_days'] ?? null, $kcRefusal['data']['longest_days'] ?? null, $kcRefusal['data']['until_deleted_allowed'] ?? null] === [1, 3650, true]
    || [$kcRefusal['json']['shortest_days'] ?? null, $kcRefusal['json']['longest_days'] ?? null, $kcRefusal['json']['until_deleted_allowed'] ?? null] === [1, 3650, true], 'and so do its fields');
foreach ([['30', 'INVALID_KEEP_DAYS'], [0, 'INVALID_KEEP_DAYS'], [1.5, 'INVALID_KEEP_DAYS'], [null, 'INVALID_KEEP_DAYS'], [-2, 'INVALID_KEEP_DAYS']] as [$kcBad, $kcCode]) {
    foreach (['generate' => ['type' => 'url', 'input' => ['url' => 'https://example.com/']], 'barcode' => ['symbology' => 'code128', 'data' => 'KEEP']] as $kcRoute => $kcBody) {
        $kcRefusal = kcApi('ada', 'POST', $kcRoute, $kcBody + ['keep_days' => $kcBad]);
        kcCheck($kcRefusal['status'] === 400 && $kcRefusal['code'] === $kcCode, $kcRoute . ', keep_days ' . json_encode($kcBad) . ': ' . $kcRefusal['code']);
    }
}
$kcRefusal = kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 5, 'store' => false]);
kcCheck($kcRefusal['code'] === 'KEEP_DAYS_NOT_POSSIBLE', 'with store false: ' . $kcRefusal['code']);
$kcVisitor = [];
$kcHome    = kcRequest('GET', '/', [], null, $kcVisitor);
preg_match('/name="csrf-token"\s+content="([^"]+)"/', $kcHome['body'], $kcMatch);
$kcRefusal = kcRequest('POST', '/api/v1/generate', ['Content-Type: application/json', 'X-CSRF-Token: ' . ($kcMatch[1] ?? '')], '{"type":"url","input":{"url":"https://example.com/"},"keep_days":5}', $kcVisitor);
kcCheck($kcRefusal['status'] === 401 && $kcRefusal['code'] === 'AUTH_REQUIRED', 'a visitor with no account cannot choose: ' . $kcRefusal['code']);
kcCheck($kcCount() === $kcBefore, 'and none of these made anything');
kcCheck(kcKept(kcMake('nobody', ['keep_days' => 5])) === ['chosen', 5] && kcApi('nobody', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 3651])['code'] === 'KEEP_DAYS_OUT_OF_RANGE', 'a key that belongs to no account can, within the site\'s limits');

// ------------------------------------------------------------------------
echo 'C. The limits: the site\'s, and a plan\'s own' . PHP_EOL;
kcSetting('code_keep_longest_days', '100');
kcCheck(kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 101])['code'] === 'KEEP_DAYS_OUT_OF_RANGE' && kcKept(kcMake('ada', ['keep_days' => 100])) === ['chosen', 100],
    'a plan without its own limit follows the site setting (100)');
kcPlanLimit(14);
$kcRefusal = kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 15]);
kcCheck($kcRefusal['code'] === 'KEEP_DAYS_OUT_OF_RANGE' && str_contains($kcRefusal['body'], '1 to 14 days'), 'a plan\'s own 14 days: 15 is refused');
kcCheck(kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => -1])['code'] === 'KEEP_DAYS_OUT_OF_RANGE', 'and so is "until deleted"');
kcCheck(kcKept(kcMake('ada', ['keep_days' => 14])) === ['chosen', 14] && kcKept(kcMake('ada')) === ['account', 14], '14 is accepted, and the default is held to it');
kcPlanLimit(365);
kcCheck(kcKept(kcMake('ada', ['keep_days' => 365])) === ['chosen', 365], 'a plan may allow more than the site setting');
kcPlanLimit(0);
kcCheck(kcKept(kcMake('ada')) === ['account', 30], 'a nonsense 0 in a plan is no limit of its own, never "delete at once"');
kcPlanLimit(null);
$kcDb->query('RENAME TABLE `tblSubscriptions` TO `tblSubscriptions_away`');
$kcRefusal = kcApi('ada', 'POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/'], 'keep_days' => 5]);
kcCheck($kcRefusal['status'] === 503, 'a plan that cannot be read: a time asked for is refused (' . $kcRefusal['status'] . ')');
$kcUndated = kcMake('ada');
$kcDb->query('RENAME TABLE `tblSubscriptions_away` TO `tblSubscriptions`');
kcCheck($kcUndated !== '' && kcRow($kcUndated)['keepUntil'] === null, 'and a code made without one gets no date, so it is kept');
kcSetting('code_keep_longest_days', null);

// ------------------------------------------------------------------------
echo 'D. The account\'s own choice' . PHP_EOL;
$kcVisit = static function (array &$kcJar, string $kcPath = '/account/'): array {
    $kcPage = kcRequest('GET', $kcPath, [], null, $kcJar);
    $kcPage['token'] = '';
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $kcPage['body'], $kcMatch) === 1) {
        $kcPage['token'] = $kcMatch[1];
    }
    return $kcPage;
};
$kcSignIn = static function (string $kcEmail) use ($kcVisit, $kcPassword): array {
    $kcJar  = [];
    $kcPage = $kcVisit($kcJar, '/');
    kcRequest('POST', '/api/v1/auth/login', ['Content-Type: application/json', 'X-CSRF-Token: ' . $kcPage['token']], (string) json_encode(['email' => $kcEmail, 'password' => $kcPassword]), $kcJar);
    return $kcJar;
};
$kcAdaJar = $kcSignIn('ada@example.test');
$kcPage   = $kcVisit($kcAdaJar);
kcCheck($kcPage['status'] === 200 && str_contains($kcPage['body'], 'id="unsaved-section"') && str_contains($kcPage['body'], '<strong id="keep-now-words">for 30 days</strong>'), 'the account page says what applies now');
$kcPatch = static function (mixed $kcDays) use (&$kcAdaJar, $kcPage): array {
    return kcRequest('PATCH', '/api/v1/account/profile', ['Content-Type: application/json', 'X-CSRF-Token: ' . $kcPage['token']], (string) json_encode(['code_keep_days' => $kcDays]), $kcAdaJar);
};
$kcChoice = static function () use ($kcDb, $kcUsers): mixed {
    return $kcDb->query('SELECT `codeKeepDays` FROM `tblUsers` WHERE `userID` = ' . $kcUsers['ada'])->fetch_row()[0];
};
$kcOldDate = kcRow($kcPlain)['keepUntil'];
$kcAnswer  = $kcPatch(90);
kcCheck($kcAnswer['status'] === 200 && (int) $kcChoice() === 90, 'chosen through the API: 90 days (' . $kcAnswer['status'] . ')');
kcCheck(kcKept(kcMake('ada')) === ['account', 90], 'a code made with their key is now kept 90 days');
kcCheck(kcKept(kcMake('ada', ['keep_days' => 3])) === ['chosen', 3], 'keep_days on a request still wins');
kcCheck(kcRow($kcPlain)['keepUntil'] === $kcOldDate, 'a code already made keeps its date');
kcCheck(kcKept(kcMake('bob')) === ['account', 30], 'another account is not affected');
$kcAnswer = $kcPatch(5000);
kcCheck($kcAnswer['status'] === 400 && $kcAnswer['code'] === 'KEEP_DAYS_OUT_OF_RANGE' && str_contains($kcAnswer['body'], '1 to 3,650 days') && (int) $kcChoice() === 90, 'outside the limits: refused with the range, and the old choice stays');
$kcAnswer = $kcPatch('90');
kcCheck($kcAnswer['code'] === 'INVALID_KEEP_DAYS' && (int) $kcChoice() === 90, 'not a number: refused');
kcCheck(kcApi('ada', 'PATCH', 'account/profile', ['code_keep_days' => 5])['status'] === 403 && (int) $kcChoice() === 90, 'an API key cannot change it');
$kcPatch(-1);
kcCheck(kcKept(kcMake('ada')) === ['account', null], 'until deleted');
kcSetting('code_keep_until_deleted_allowed', '0');
kcCheck(kcKept(kcMake('ada')) === ['account', 3650] && $kcPatch(-1)['code'] === 'KEEP_DAYS_OUT_OF_RANGE', 'no longer allowed: the longest time applies, and it cannot be chosen again');
kcCheck(str_contains($kcVisit($kcAdaJar)['body'], 'You chose to keep them until you delete them, but'), 'and the page says so');
kcSetting('code_keep_until_deleted_allowed', null);

// 🚫 Without JavaScript: the page's own form.
$kcPost = static function (array $kcFields, bool $kcWithToken = true) use (&$kcAdaJar, $kcPage): string {
    if ($kcWithToken) {
        $kcFields['csrf_token'] = $kcPage['token'];
    }
    return kcRequest('POST', '/account/', ['Content-Type: application/x-www-form-urlencoded'], http_build_query($kcFields), $kcAdaJar)['body'];
};
$kcBody = $kcPost(['keep_choice_submit' => '1', 'keep_choice' => 'days', 'keep_days_number' => '45']);
kcCheck((int) $kcChoice() === 45 && str_contains($kcBody, 'Your choice is saved') && str_contains($kcBody, 'for 45 days'), 'the form: 45 days');
$kcBody = $kcPost(['keep_choice_submit' => '1', 'keep_choice' => 'days', 'keep_days_number' => '9999']);
kcCheck((int) $kcChoice() === 45 && str_contains($kcBody, 'from 1 to 3,650 days'), 'the form: outside the limits, the range is given');
$kcPost(['keep_choice_submit' => '1', 'keep_choice' => 'site'], false);
kcCheck((int) $kcChoice() === 45, 'the form without its token changes nothing');
$kcPost(['keep_choice_submit' => '1', 'keep_choice' => 'site']);
kcCheck($kcChoice() === null, 'the form: as the site does');

// ------------------------------------------------------------------------
echo 'E. Codes made and not saved: listing, seeing, deleting' . PHP_EOL;
$kcBobs = kcMake('bob');
$kcList = kcApi('ada', 'GET', 'qrcodes?saved=false&per_page=100');
$kcMine = array_column($kcList['data']['items'] ?? ($kcList['data']['qrcodes'] ?? []), null, 'uuid');
kcCheck($kcList['status'] === 200 && isset($kcMine[$kcWeek], $kcMine[$kcPlain], $kcMine[$kcForever]), 'their own unsaved codes are listed (' . count($kcMine) . ')');
kcCheck(!isset($kcMine[$kcBobs]) && isset($kcMine[$kcWeek]) && $kcMine[$kcWeek]['saved'] === false && $kcMine[$kcWeek]['keep_until'] === apiDateTime((string) kcRow($kcWeek)['keepUntil']), 'never another\'s; each with its date');
kcCheck((kcApi('ada', 'GET', 'qrcodes')['data']['pagination']['total'] ?? null) === 0, 'the usual list still has saved ones only');
kcCheck(kcApi('ada', 'GET', 'qrcodes?saved=maybe')['status'] === 400, 'saved=maybe is refused');
$kcNobody = kcApi('nobody', 'GET', 'qrcodes?saved=false');
kcCheck($kcNobody['status'] === 401 || $kcNobody['data'] === [], 'a key with no account lists nothing (' . $kcNobody['status'] . ')');
kcCheck(kcApi('ada', 'GET', 'qrcodes/' . $kcWeek)['status'] === 200, 'the maker reads one');
$kcUnknown = kcApi('bob', 'GET', 'qrcodes/' . '123e4567-e89b-42d3-a456-426614174000');
foreach (['bob', 'nobody'] as $kcWho) {
    foreach (['GET', 'DELETE'] as $kcMethod) {
        $kcOther = kcApi($kcWho, $kcMethod, 'qrcodes/' . $kcWeek);
        kcCheck(in_array($kcOther['status'], [401, 404], true) && kcRow($kcWeek)['deletedAt'] === null, $kcMethod . ' by ' . $kcWho . ': ' . $kcOther['status']);
        if ($kcWho === 'bob') {
            kcCheck([$kcOther['status'], $kcOther['code'], $kcOther['json']['message'] ?? ''] === [404, $kcUnknown['code'], $kcUnknown['json']['message'] ?? ''], 'the same answer as for a code that does not exist');
        }
    }
}
kcCheck(kcApi('bob', 'PATCH', 'qrcodes/' . $kcWeek, ['label' => 'x'])['status'] === 404 && kcApi('bob', 'POST', 'save', ['uuid' => $kcWeek])['status'] === 404, 'nor changed or saved by another account');

$kcFirst = $kcVisit($kcAdaJar)['body'];
$kcLast  = $kcVisit($kcAdaJar, '/account/?unsaved_page=99')['body'];
kcCheck(str_contains($kcFirst, 'Page 1 of 2') && str_contains($kcLast, 'Page 2 of 2') && !str_contains($kcFirst, $kcWeek) && str_contains($kcLast, $kcWeek), 'the account page lists them too, newest first; past the end shows the last page');
kcCheck(!str_contains($kcFirst . $kcLast, $kcBobs) && str_contains($kcFirst . $kcLast, 'Kept until you delete it') && str_contains($kcLast, 'Kept until ' . siteFormatDatabaseTime((string) kcRow($kcWeek)['keepUntil'], 'j M Y')), 'never another\'s, and each with its date');
$kcPreview = kcRequest('GET', '/account/qr-preview/?uuid=' . $kcWeek, [], null, $kcAdaJar);
kcCheck($kcPreview['status'] === 200 && str_starts_with($kcPreview['body'], "\x89PNG"), 'with a picture (' . $kcPreview['status'] . ')');
$kcBobJar = $kcSignIn('bob@example.test');
$kcNoJar  = [];
kcCheck(kcRequest('GET', '/account/qr-preview/?uuid=' . $kcWeek, [], null, $kcBobJar)['status'] === 404 && kcRequest('GET', '/account/qr-preview/?uuid=' . $kcWeek, [], null, $kcNoJar)['status'] === 404, 'which nobody else sees');
kcCheck(kcRequest('GET', '/account/qr-preview/?uuid=' . $kcBobs, [], null, $kcBobJar)['status'] === 200, 'but Bob does see his own');

$kcFiles = static function (string $kcUuid) use ($kcUploads): int {
    clearstatcache();
    return count((array) glob($kcUploads . 'qrcodes' . DIRECTORY_SEPARATOR . $kcUuid . '.*'));
};
$kcPost(['delete_unsaved_submit' => '1', 'uuid' => $kcBobs]);
kcCheck(kcRow($kcBobs)['deletedAt'] === null && $kcFiles($kcBobs) === 1, 'the page\'s form cannot delete another\'s');
$kcPost(['save_unsaved_submit' => '1', 'uuid' => $kcBobs]);
kcCheck(kcRow($kcBobs)['userID'] === null, 'nor save it');
$kcAnswer = kcApi('ada', 'DELETE', 'qrcodes/' . $kcWeek);
$kcGone   = kcRow($kcWeek);
kcCheck($kcAnswer['status'] === 200 && $kcGone['deletedAt'] !== null && $kcGone['qrPayload'] === '' && $kcGone['qrFilePath'] === null && $kcGone['keepUntil'] === null && $kcFiles($kcWeek) === 0, 'the maker deletes it: contents and picture go at once');
kcCheck(kcApi('ada', 'DELETE', 'qrcodes/' . $kcWeek)['status'] === 404, 'again: not found');
$kcBody = $kcPost(['delete_unsaved_submit' => '1', 'uuid' => $kcForever]);
kcCheck(kcRow($kcForever)['deletedAt'] !== null && str_contains($kcBody, 'QR code deleted.'), 'and by the page\'s form');
$kcBody = $kcPost(['save_unsaved_submit' => '1', 'uuid' => $kcPlain]);
kcCheck((int) kcRow($kcPlain)['userID'] === $kcUsers['ada'] && kcKept($kcPlain) === ['saved', null] && str_contains($kcBody, 'QR code saved.'), 'the form saves one: until deleted');
$kcPost(['delete_unsaved_submit' => '1', 'uuid' => $kcPlain]);
kcCheck(kcRow($kcPlain)['deletedAt'] === null, 'a saved code is not deleted by the form for unsaved ones');

// 🔗 A dynamic code's picture is not one of these.
$kcDynamic = kcMake('ada');
$kcDb->query("INSERT INTO `tblQRRedirects` (`redirectUUID`, `ownerUserID`, `qrID`, `destinationURL`, `shortCode`, `syncState`, `isActive`) VALUES (UUID(), " . $kcUsers['ada'] . ', ' . (int) kcRow($kcDynamic)['qrID'] . ", 'https://example.com/kept', 'kept1', 'active', 1)");
$kcList = kcApi('ada', 'GET', 'qrcodes?saved=false&per_page=100');
kcCheck(!str_contains($kcList['body'], $kcDynamic) && kcApi('ada', 'DELETE', 'qrcodes/' . $kcDynamic)['status'] === 404 && kcRow($kcDynamic)['deletedAt'] === null, 'a dynamic code\'s picture is neither listed nor deleted');

// ------------------------------------------------------------------------
echo 'F. Saved for a set time, and what the job deletes' . PHP_EOL;
$kcTimed  = kcMake('ada');
$kcAnswer = kcApi('ada', 'POST', 'save', ['uuid' => $kcTimed, 'keep_days' => 10]);
kcCheck($kcAnswer['status'] === 201 && kcKept($kcTimed) === ['saved', 10] && ($kcAnswer['data']['keep_until'] ?? null) === apiDateTime((string) kcRow($kcTimed)['keepUntil']), 'saved for 10 days');
kcApi('ada', 'POST', 'save', ['uuid' => $kcTimed, 'label' => 'Named']);
kcCheck(kcKept($kcTimed) === ['saved', 10] && kcRow($kcTimed)['qrLabel'] === 'Named', 'saved again without a time: the date stays');
$kcBad = kcMake('ada');
$kcAnswer = kcApi('ada', 'POST', 'save', ['uuid' => $kcBad, 'keep_days' => 4000]);
kcCheck($kcAnswer['code'] === 'KEEP_DAYS_OUT_OF_RANGE' && kcRow($kcBad)['userID'] === null, 'outside the range: nothing is saved');
$kcEver = kcMake('ada');
kcPlanLimit(14);
kcCheck(kcApi('ada', 'POST', 'save', ['uuid' => $kcEver, 'keep_days' => -1])['status'] === 201 && kcKept($kcEver) === ['saved', null], 'a saved code may always be kept until deleted, whatever the plan');
kcPlanLimit(null);
$kcChosen = kcMake('ada', ['keep_days' => 200]);
$kcLeft   = kcMake('ada');
foreach ([$kcTimed, $kcEver, $kcPlain, $kcLeft, $kcDynamic] as $kcUuid) {
    $kcDb->query("UPDATE `tblQRCodes` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 60 DAY), `keepUntil` = DATE_SUB(`keepUntil`, INTERVAL 60 DAY) WHERE `qrUUID` = '" . $kcUuid . "'");
}
// ⏩ An admin shortens every number: no date of an account's code may move.
$kcDates = static function () use ($kcDb): string {
    return json_encode($kcDb->query("SELECT `qrUUID`, `keepUntil` FROM `tblQRCodes` WHERE `keepUntil` > NOW() ORDER BY `qrID`")->fetch_all());
};
$kcDatesBefore = $kcDates();
foreach (['code_keep_anonymous_days' => '1', 'code_keep_account_days' => '1', 'code_keep_longest_days' => '1'] as $kcName => $kcValue) {
    kcSetting($kcName, $kcValue);
}
$kcRun = codeRetentionRun();
foreach (['code_keep_anonymous_days', 'code_keep_account_days', 'code_keep_longest_days'] as $kcName) {
    kcSetting($kcName, null);
}
kcCheck($kcRun['ok'] && $kcRun['deleted'] === 2 && kcRow($kcTimed)['deletedAt'] !== null && kcRow($kcTimed)['qrPayload'] === '' && kcRow($kcLeft)['deletedAt'] !== null && kcRow($kcLeft)['keepUntil'] !== null && $kcFiles($kcTimed) === 0, 'the job deletes the code saved for a set time and the one never saved, both past their dates: ' . json_encode($kcRun));
kcCheck(kcRow($kcEver)['deletedAt'] === null && kcRow($kcPlain)['deletedAt'] === null && kcRow($kcDynamic)['deletedAt'] === null, 'and no code saved until deleted, nor a dynamic one');
kcCheck($kcDates() === $kcDatesBefore && kcKept($kcChosen) === ['chosen', 200], 'an admin\'s shorter times move no account\'s date');

// ------------------------------------------------------------------------
echo 'F2. A key with "save" but not "qrcodes:write"' . PHP_EOL;
$kcKeys['saver'] = 'cuercode_' . bin2hex(random_bytes(20));
$kcHashed = hashAPIKey($kcKeys['saver']);
$kcPrefix = substr($kcKeys['saver'], 0, 12);
$kcScopes = '["generate","save"]';
$kcStmt   = $kcDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 5000, 50000)');
$kcStmt->bind_param('ssis', $kcHashed, $kcPrefix, $kcUsers['ada'], $kcScopes);
$kcStmt->execute();
$kcMine   = kcMake('saver');
$kcAnswer = kcApi('saver', 'POST', 'save', ['uuid' => $kcMine, 'label' => 'First', 'keep_days' => 9]);
kcCheck($kcAnswer['status'] === 201 && kcKept($kcMine) === ['saved', 9] && kcRow($kcMine)['qrLabel'] === 'First', 'a first save may name it and choose a time');
$kcState = static function () use ($kcMine): array {
    $kcNow = kcRow($kcMine);
    return [$kcNow['qrLabel'], (int) $kcNow['isPublic'], $kcNow['keepUntil'], $kcNow['keepRule'], $kcNow['updatedAt']];
};
$kcWas = $kcState();
foreach ([['keep_days' => 1], ['keep_days' => 9], ['keep_days' => -1], ['label' => 'Other'], ['label' => ''], ['is_public' => true], ['label' => 'First', 'is_public' => true]] as $kcChange) {
    $kcAnswer = kcApi('saver', 'POST', 'save', ['uuid' => $kcMine] + $kcChange);
    kcCheck($kcAnswer['status'] === 403 && $kcAnswer['code'] === 'INSUFFICIENT_SCOPE' && $kcState() === $kcWas, 'refused, nothing changed: ' . json_encode($kcChange) . ' (' . $kcAnswer['status'] . ')');
}
foreach ([[], ['label' => 'First'], ['is_public' => false]] as $kcSame) {
    $kcAnswer = kcApi('saver', 'POST', 'save', ['uuid' => $kcMine] + $kcSame);
    kcCheck($kcAnswer['status'] === 200 && $kcState() === $kcWas, 'saving again with nothing to change: ' . json_encode($kcSame) . ' (' . $kcAnswer['status'] . ')');
}
$kcAnswer = kcApi('ada', 'POST', 'save', ['uuid' => $kcMine, 'keep_days' => -1]);
kcCheck($kcAnswer['status'] === 200 && kcKept($kcMine) === ['saved', null], 'a key with "qrcodes:write" may change it');
kcCheck(kcApi('saver', 'POST', 'save', ['uuid' => $kcMine, 'keep_days' => -1])['status'] === 200, '-1 on a code already kept until deleted changes nothing');

// ------------------------------------------------------------------------
echo 'G. Download my data, erasing, and the public pages' . PHP_EOL;
$kcPatch(120);
kcApi('ada', 'POST', 'save', ['uuid' => $kcBad, 'keep_days' => 20]);
$kcText = '';
accountExportWrite($kcUsers['ada'], static function (string $kcPiece) use (&$kcText): void {
    $kcText .= $kcPiece;
});
$kcExport  = (array) json_decode($kcText, true);
$kcSaved   = array_column($kcExport['saved_qr_codes'] ?? [], 'keep_until', 'uuid');
$kcUnsaved = array_column($kcExport['unsaved_qr_codes'] ?? [], 'keep_until', 'uuid');
kcCheck(($kcExport['profile']['code_keep_days'] ?? null) === 120 && ($kcSaved[$kcBad] ?? null) === apiDateTime((string) kcRow($kcBad)['keepUntil']) && array_key_exists($kcPlain, $kcSaved) && $kcSaved[$kcPlain] === null
    && ($kcUnsaved[$kcChosen] ?? null) === apiDateTime((string) kcRow($kcChosen)['keepUntil']), 'the data download has the choice and every date');
$kcErased = eraseUserAccount($kcUsers['ada'], $kcPassword, true, 'switch_off');
kcCheck($kcErased['success'] === true && $kcChoice() === null, 'erasing removes the choice (' . $kcErased['message'] . ')');
$kcRow = kcRow($kcChosen);
kcCheck($kcRow['deletedAt'] !== null && $kcRow['qrPayload'] === '', 'and the unsaved codes');

// 💾 Decision 0114: backups are mentioned only once their period is known.
$kcPrivacy = static function () use (&$kcNoJar): array {
    $kcSeen = kcRequest('GET', '/privacy', [], null, $kcNoJar);
    return [$kcSeen['status'], str_contains($kcSeen['body'], '1 to 3,650 days, or until you delete them'), str_contains($kcSeen['body'], 'may remain in our database backups for up to 14&nbsp;days'), preg_match('/backup/i', strip_tags(substr($kcSeen['body'], (int) strpos($kcSeen['body'], 'Data Retention')))) === 1];
};
foreach (['nothing' => null, 'a blank' => '', 'nonsense' => 'x'] as $kcName => $kcValue) {
    kcSetting('backup_keep_days', $kcValue);
    kcCheck(codeKeepBackupDays() === null && $kcPrivacy() === [200, true, false, false], 'backup period, ' . $kcName . ' saved: the privacy page gives the choice of times and says nothing about backups ' . json_encode($kcPrivacy()));
}
kcSetting('backup_keep_days', '14');
kcCheck(codeKeepBackupDays() === 14 && $kcPrivacy() === [200, true, true, true], 'set to 14: it says so ' . json_encode($kcPrivacy()));

// 🧹 Put everything back.
itWebServerStop($kcServer);
unlink($kcLog);
array_map('unlink', (array) glob($kcUploads . 'qrcodes' . DIRECTORY_SEPARATOR . '*'));
rmdir($kcUploads . 'qrcodes');
rmdir($kcUploads);
$kcDb->query('DROP DATABASE `' . $kcDbName . '`');

if ($kcFailed > 0) {
    echo PHP_EOL . $kcFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
