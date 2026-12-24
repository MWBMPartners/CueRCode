<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: keeping times and real deletion (#232)
 * ==============================================================================
 *
 * Path: tests/integration/code_retention_real_mysql.php
 *
 * Retention plan, stage 4. Against a real MySQL or MariaDB server, over real
 * HTTP and with the real job in its own PHP:
 *   - a code whose date has passed goes with every file of it; one whose date
 *     has not, a saved one, a dynamic one and one with no date stay;
 *   - settings that cannot be read, or make no sense, change nothing;
 *   - a picture that cannot be removed is tried again;
 *   - saving and deleting at the same moment never leaves half a code;
 *   - a test copy never deletes live's codes; a second run changes nothing;
 *   - a shorter time brings waiting dates forward, a longer one does not;
 *   - a member's own delete clears contents and picture at once;
 *   - the daily sweep: leftovers go, but nothing does when the database only
 *     partly matches the pictures (an older backup was restored);
 *   - clocks that disagree stop everything;
 *   - the dry run and the every-minute job.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_", and keeps its pictures in a
 *    temporary folder of its own, never in this checkout's _uploads.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_retention CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/code_retention_real_mysql.php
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

$rtSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function rtEnv(string $rtKey): string
{
    $rtValue = getenv('CUERCODE_IT_DB_' . $rtKey);
    if ($rtValue === false) {
        return '';
    }
    return $rtValue;
}

$rtBase = rtEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $rtBase) !== 1 || rtEnv('HOST') === '' || rtEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$rtDbName = $rtBase . '_retention';
$rtPort   = rtEnv('PORT');
if ($rtPort === '') {
    $rtPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

// 📁 A picture folder of our own.
$rtUploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_rt_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
mkdir($rtUploads, 0700);
mkdir($rtUploads . 'qrcodes', 0700);
$rtUploads = realpath($rtUploads) . DIRECTORY_SEPARATOR;
$rtQr      = $rtUploads . 'qrcodes' . DIRECTORY_SEPARATOR;

$rtConstants = [
    'DB_HOST'              => rtEnv('HOST'),
    'DB_PORT'              => (int) $rtPort,
    'DB_USER'              => rtEnv('USER'),
    'DB_PASS'              => rtEnv('PASS'),
    'DB_NAME'              => $rtDbName,
    'ENCRYPTION_KEY'       => bin2hex(random_bytes(32)),
    'CUERCODE_UPLOADS_DIR' => $rtUploads,
];
foreach ($rtConstants as $rtConstant => $rtValue) {
    define($rtConstant, $rtValue);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * 🔌 A connection of the test's own, on the site's clock (UTC).
 */
function rtConnect(string $rtDatabase): mysqli
{
    $rtNew = new mysqli(DB_HOST, DB_USER, DB_PASS, $rtDatabase, DB_PORT);
    $rtNew->query("SET time_zone = '+00:00'");
    return $rtNew;
}

$rtDb = rtConnect('');
$rtDb->query('DROP DATABASE IF EXISTS `' . $rtDbName . '`');
$rtDb->query('CREATE DATABASE `' . $rtDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$rtDb->select_db($rtDbName);
foreach (['install.sql', 'seed_data.sql'] as $rtSqlFile) {
    $rtDb->multi_query((string) file_get_contents($rtSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $rtSqlFile));
    do {
        $rtStored = $rtDb->store_result();
        if ($rtStored instanceof mysqli_result) {
            $rtStored->free();
        }
    } while ($rtDb->more_results() && $rtDb->next_result());
}

require_once $rtSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_code_retention.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_request_actor.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php';
loadQRGenerationFunctions();

$rtFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function rtCheck(bool $rtPassed, string $rtWhat): void
{
    if ($rtPassed) {
        echo '    ok   ' . $rtWhat . PHP_EOL;
    } else {
        $GLOBALS['rtFailed']++;
        echo '    FAIL ' . $rtWhat . PHP_EOL;
    }
}

/**
 * 🔤 The record of one code ([] when there is none).
 *
 * @return array<string, mixed>
 */
function rtRow(string $rtUuid): array
{
    $rtFound = $GLOBALS['rtDb']->query("SELECT * FROM `tblQRCodes` WHERE `qrUUID` = '" . $GLOBALS['rtDb']->real_escape_string($rtUuid) . "'")->fetch_assoc();
    if (!is_array($rtFound)) {
        return [];
    }
    return $rtFound;
}

/**
 * 🗃️ Has this code been deleted as it should be (decision 0120)? Its bare
 *    record is there with the date it was deleted, no contents and no mark of
 *    a picture still to remove. ($rtExpired: and the date it expired.)
 */
function rtGone(string $rtUuid, bool $rtExpired = true): bool
{
    $rtFound = rtRow($rtUuid);
    return $rtFound !== [] && $rtFound['deletedAt'] !== null && $rtFound['qrPayload'] === '' && $rtFound['qrOptions'] === '{}'
        && $rtFound['qrInputData'] === null && $rtFound['contentSealed'] === null && $rtFound['qrLabel'] === null
        && $rtFound['requestIP'] === null && $rtFound['userAgent'] === null && $rtFound['qrFilePath'] === null
        && (!$rtExpired || ($rtFound['keepUntil'] !== null && $rtFound['createdAt'] !== null));
}

/**
 * 📁 The names of one code's files.
 *
 * @return array<int, string>
 */
function rtFiles(string $rtUuid): array
{
    clearstatcache();
    return array_map('basename', (array) glob($GLOBALS['rtQr'] . $rtUuid . '.*'));
}

/**
 * 📸 Everything that a run could change, as one text.
 */
function rtPicture(): string
{
    clearstatcache();
    return json_encode($GLOBALS['rtDb']->query('SELECT * FROM `tblQRCodes` ORDER BY `qrID`')->fetch_all(MYSQLI_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE)
        . json_encode(scandir($GLOBALS['rtQr']));
}

/**
 * ✨ A code made with no account (this process is nobody).
 */
function rtMake(): string
{
    $rtMade = generateQRCode('url', ['url' => 'https://example.com/' . bin2hex(random_bytes(6))], buildCustomizationFromRequest(['format' => 'png']));
    return (string) $rtMade['uuid'];
}

/**
 * 🕰️ Move a code into the past: made so many days ago, kept 30 days from then.
 */
function rtAge(string $rtUuid, int $rtDays): void
{
    $GLOBALS['rtDb']->query('UPDATE `tblQRCodes` SET `createdAt` = DATE_SUB(NOW(), INTERVAL ' . $rtDays . ' DAY), `updatedAt` = DATE_SUB(NOW(), INTERVAL ' . $rtDays . ' DAY), '
        . "`keepUntil` = DATE_ADD(DATE_SUB(NOW(), INTERVAL " . $rtDays . " DAY), INTERVAL 30 DAY) WHERE `qrUUID` = '" . $rtUuid . "'");
}

/**
 * ✏️ Change columns of one code directly.
 */
function rtSet(string $rtUuid, string $rtSql): void
{
    $GLOBALS['rtDb']->query('UPDATE `tblQRCodes` SET ' . $rtSql . " WHERE `qrUUID` = '" . $rtUuid . "'");
}

/**
 * 🎚️ Save (or with null, remove) a setting directly.
 */
function rtSetting(string $rtKey, ?string $rtValue): void
{
    $GLOBALS['rtDb']->query("DELETE FROM `tblSettings` WHERE `settingKey` = '" . $rtKey . "'");
    if ($rtValue !== null) {
        $GLOBALS['rtDb']->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('" . $rtKey . "', '" . $rtValue . "', 'integer')");
    }
}

/**
 * 🏃 Start one of the site's command-line programs in its own PHP.
 *
 * @param array<int, string> $rtArguments
 * @return array{process: resource, pipes: array<int, resource>}
 */
function rtStart(string $rtProgram, array $rtArguments): array
{
    $rtCode = '';
    foreach ($GLOBALS['rtConstants'] as $rtName => $rtValue) {
        $rtCode .= 'define(' . var_export($rtName, true) . ', ' . var_export($rtValue, true) . ');';
    }
    $rtCode .= '$_SERVER["argv"] = ' . var_export(array_merge(['program'], $rtArguments), true) . '; require ' . var_export(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . $rtProgram, true) . ';';
    $rtPipes   = [];
    $rtProcess = proc_open([PHP_BINARY, '-r', $rtCode], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $rtPipes);
    return ['process' => $rtProcess, 'pipes' => $rtPipes];
}

/**
 * 🏁 Wait for it.
 *
 * @param array{process: resource, pipes: array<int, resource>} $rtStarted
 * @return array{output: string, exit: int}
 */
function rtFinish(array $rtStarted): array
{
    $rtOutput = (string) stream_get_contents($rtStarted['pipes'][1]);
    fclose($rtStarted['pipes'][1]);
    return ['output' => trim($rtOutput), 'exit' => proc_close($rtStarted['process'])];
}

$rtTool = 'cli' . DIRECTORY_SEPARATOR . 'code_retention.php';
$rtJob  = 'cron' . DIRECTORY_SEPARATOR . 'process_email_queue.php';

/**
 * 🌐 Start a request to the API; rtAnswer() waits for it.
 *
 * @param array<string, mixed>|null $rtBody
 * @return array{multi: CurlMultiHandle, handle: CurlHandle}
 */
function rtSend(string $rtMethod, string $rtRoute, ?array $rtBody = null): array
{
    $rtHandle = curl_init('http://' . $GLOBALS['rtAddress'] . '/api/v1/' . $rtRoute);
    curl_setopt_array($rtHandle, [
        CURLOPT_CUSTOMREQUEST  => $rtMethod,
        CURLOPT_HTTPHEADER     => ['X-API-Key: ' . $GLOBALS['rtRaw'], 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY          => '',
        CURLOPT_TIMEOUT        => 60,
    ]);
    if ($rtBody !== null) {
        curl_setopt($rtHandle, CURLOPT_POSTFIELDS, (string) json_encode($rtBody));
    }
    $rtMulti = curl_multi_init();
    curl_multi_add_handle($rtMulti, $rtHandle);
    curl_multi_exec($rtMulti, $rtRunning);
    return ['multi' => $rtMulti, 'handle' => $rtHandle];
}

/**
 * 🌐 Let a request work for up to so many seconds; true when it has finished.
 *
 * @param array{multi: CurlMultiHandle, handle: CurlHandle} $rtSent
 */
function rtPump(array $rtSent, float $rtSeconds): bool
{
    $rtUntil = microtime(true) + $rtSeconds;
    do {
        curl_multi_exec($rtSent['multi'], $rtRunning);
        if ($rtRunning === 0) {
            return true;
        }
        curl_multi_select($rtSent['multi'], 0.05);
    } while (microtime(true) < $rtUntil);
    return false;
}

/**
 * 🌐 The answer.
 *
 * @param array{multi: CurlMultiHandle, handle: CurlHandle} $rtSent
 * @return array{status: int, json: array<string, mixed>}
 */
function rtAnswer(array $rtSent): array
{
    rtPump($rtSent, 60);
    $rtJson = json_decode((string) curl_multi_getcontent($rtSent['handle']), true);
    if (!is_array($rtJson)) {
        $rtJson = [];
    }
    return ['status' => (int) curl_getinfo($rtSent['handle'], CURLINFO_RESPONSE_CODE), 'json' => $rtJson];
}

/**
 * 🚧 A file where the picture folder should be: it cannot be listed.
 */
function rtBlock(bool $rtOn): void
{
    $rtFolder = rtrim($GLOBALS['rtQr'], DIRECTORY_SEPARATOR);
    if ($rtOn) {
        rename($rtFolder, $rtFolder . '.aside');
        file_put_contents($rtFolder, 'x');
    } else {
        unlink($rtFolder);
        rename($rtFolder . '.aside', $rtFolder);
    }
    clearstatcache();
}

// ------------------------------------------------------------------------
echo 'A. Before upgrade 0047, and the dates new codes get' . PHP_EOL;
$rtDb->query('DROP TABLE IF EXISTS `tblContentKeys`');
rtCheck(codeRetentionRun()['skipped'] === 'upgrade', 'before the upgrade the job does nothing');
$rtUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
// 🔑 #236: a key follows its account's plan, so give the Free plan room for the calls below.
$rtDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 500, '$.api_rate_limit_per_day', 5000) WHERE `planKey` = 'free'");
rtCheck(($rtUpgrade['status'] ?? '') === 'ok', 'the upgrades apply');

$rtHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID);
$rtStmt = $rtDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('retention@example.test', ?, 'active', NOW())");
$rtStmt->bind_param('s', $rtHash);
$rtStmt->execute();
$rtUserId = (int) $rtStmt->insert_id;
$rtRaw    = 'cuercode_' . bin2hex(random_bytes(20));
$rtPrefix = substr($rtRaw, 0, 12);
$rtHashed = hashAPIKey($rtRaw);
$rtScopes = '["generate","preview","download","bulk","save","qrcodes:read","qrcodes:write"]';
$rtStmt   = $rtDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 5000, 50000)');
$rtStmt->bind_param('ssis', $rtHashed, $rtPrefix, $rtUserId, $rtScopes);
$rtStmt->execute();
$rtDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.saved_codes', -1)");

$rtSocket  = stream_socket_server('tcp://127.0.0.1:0');
$rtAddress = (string) stream_socket_get_name($rtSocket, false);
fclose($rtSocket);
$rtLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-retention-');
$rtServer = itWebServerStart(['-S', $rtAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $rtLog, array_merge(getenv(), [
    'CUERCODE_IT_HC_DB'          => $rtDbName,
    'CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY,
    'CUERCODE_IT_UPLOADS_DIR'    => $rtUploads,
    'CUERCODE_DEV_SITE_COPY'     => 'live',
    'PHP_CLI_SERVER_WORKERS'     => '4',
]));
if ($rtServer === null) {
    fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
    exit(1);
}
$rtDeadline = microtime(true) + 20;
while (!itWebServerAnswers($rtAddress) && microtime(true) < $rtDeadline) {
    usleep(50000);
}

/**
 * ✨ A code made with the account's key.
 */
function rtMakeAccount(): string
{
    $rtMade = rtAnswer(rtSend('POST', 'generate', ['type' => 'url', 'input' => ['url' => 'https://example.com/' . bin2hex(random_bytes(6))]]));
    return (string) ($rtMade['json']['data']['uuid'] ?? '');
}

/**
 * 📏 A code's keeping time in days (null: no date).
 */
function rtDays(string $rtUuid): ?int
{
    $rtFound = $GLOBALS['rtDb']->query("SELECT TIMESTAMPDIFF(DAY, `createdAt`, `keepUntil`) FROM `tblQRCodes` WHERE `qrUUID` = '" . $rtUuid . "'")->fetch_row();
    if ($rtFound[0] === null) {
        return null;
    }
    return (int) $rtFound[0];
}

$rtAnon = rtMake();
rtCheck(rtRow($rtAnon)['keepRule'] === 'anonymous' && rtDays($rtAnon) === 30, 'no account: 30 days');
$rtAccount = rtMakeAccount();
rtCheck(rtRow($rtAccount)['keepRule'] === 'account' && rtDays($rtAccount) === 30, 'an account: 30 days');
$rtSaved = rtMakeAccount();
$rtAsked = rtAnswer(rtSend('POST', 'save', ['uuid' => $rtSaved]));
rtCheck(in_array($rtAsked['status'], [200, 201], true) && rtRow($rtSaved)['keepRule'] === 'saved' && rtDays($rtSaved) === null, 'saved: no date (' . $rtAsked['status'] . ')');
rtSetting('code_keep_anonymous_days', 'soon');
$rtNonsense = rtMake();
rtCheck(rtRow($rtNonsense)['keepUntil'] === null && rtRow($rtNonsense)['keepRule'] === null, 'a time that makes no sense: the code is made, with no date');
rtSetting('code_keep_anonymous_days', null);

// ------------------------------------------------------------------------
echo 'B. What goes and what stays' . PHP_EOL;
$rtOld = rtMake();
rtAge($rtOld, 31);
foreach (['.svg', '.0a1b2c3d.png', '.0a1b2c3d.png.tmp', '.1a1b2c3d.png.sealed'] as $rtEnd) {
    file_put_contents($rtQr . $rtOld . $rtEnd, 'x');
}
file_put_contents($rtQr . $rtOld . '.png.bak', 'not ours');
$rtYoung = rtMake();
rtAge($rtYoung, 29);
$rtOldAccount = rtMakeAccount();
rtAge($rtOldAccount, 31);
rtSet($rtSaved, "`createdAt` = DATE_SUB(NOW(), INTERVAL 400 DAY)");
$rtOlderProgram = rtMake();
rtAge($rtOlderProgram, 31);
rtSet($rtOlderProgram, '`userID` = ' . $rtUserId);
$rtLinked = rtMake();
rtAge($rtLinked, 31);
$rtDb->query("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `qrID`) VALUES ('" . generateUUIDv4() . "', 'rtShort1', 'active', " . $rtUserId . ", 'https://example.com/dyn', 1, " . (int) rtRow($rtLinked)['qrID'] . ')');
$rtDynamicType = rtMake();
rtAge($rtDynamicType, 31);
rtSet($rtDynamicType, "`qrTypeID` = (SELECT `typeID` FROM `tblQRCodeTypes` WHERE `typeName` = 'dynamic_url')");
$rtNoRule = rtMake();
rtAge($rtNoRule, 31);
rtSet($rtNoRule, '`keepRule` = NULL');
$rtNoDate = rtMake();
rtAge($rtNoDate, 400);
rtSet($rtNoDate, '`keepUntil` = NULL, `keepRule` = NULL');

// 👀 The dry run first: counts only, nothing changed.
$rtBefore = rtPicture();
$rtDry    = rtFinish(rtStart($rtTool, ['--dry-run']));
rtCheck($rtDry['exit'] === 0 && str_contains($rtDry['output'], '2 code(s) would be deleted now') && rtPicture() === $rtBefore, 'a dry run counts and changes nothing (' . $rtDry['output'] . ')');
rtCheck(!str_contains($rtDry['output'], $rtOld), 'and names no code');
$rtBad = rtFinish(rtStart($rtTool, ['--dryrun']));
rtCheck($rtBad['exit'] === 2 && rtPicture() === $rtBefore, 'a mistyped option does nothing');

$rtRun = codeRetentionRun();
rtCheck($rtRun['ok'] && $rtRun['deleted'] === 2 && $rtRun['stuck'] === 0, 'two codes are deleted ' . json_encode($rtRun));
rtCheck(rtGone($rtOld) && rtFiles($rtOld) === [$rtOld . '.png.bak'], 'the 31-day-old one is gone with every file of it, and no other file');
rtCheck(rtGone($rtOldAccount) && rtFiles($rtOldAccount) === [], 'so is an account\'s unsaved one');
$rtStays = ['29 days old' => $rtYoung, 'saved' => $rtSaved, 'saved by an older program, date left behind' => $rtOlderProgram, 'the picture of a dynamic code' => $rtLinked, 'of the dynamic type' => $rtDynamicType, 'no known rule' => $rtNoRule, 'no date' => $rtNoDate];
foreach ($rtStays as $rtName => $rtUuid) {
    rtCheck(rtRow($rtUuid) !== [] && rtRow($rtUuid)['deletedAt'] === null && rtRow($rtUuid)['qrPayload'] !== '' && count(rtFiles($rtUuid)) === 1, 'kept: ' . $rtName);
}
$rtBefore = rtPicture();
rtCheck(codeRetentionRun()['deleted'] === 0 && rtPicture() === $rtBefore, 'a second run changes nothing');

// 🗃️ Kept records never crowd out new ones: 300 already deleted, one new, and
//    a run that takes only one.
for ($rtAt = 0; $rtAt < 300; $rtAt++) {
    $rtDb->query("INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `qrPayload`, `qrOptions`, `keepRule`, `keepUntil`, `deletedAt`, `createdAt`) SELECT UUID(), `qrTypeID`, '', '{}', 'anonymous', DATE_SUB(NOW(), INTERVAL 40 DAY), DATE_SUB(NOW(), INTERVAL 40 DAY), DATE_SUB(NOW(), INTERVAL 70 DAY) FROM `tblQRCodes` WHERE `qrUUID` = '" . $rtOld . "'");
}
$rtCrowded = rtMake();
rtAge($rtCrowded, 31);
$rtRun = codeRetentionRun(false, null, 1);
rtCheck($rtRun['due'] === 1 && $rtRun['deleted'] === 1 && $rtRun['kept'] === 0 && rtGone($rtCrowded), '300 kept records do not keep a new one waiting ' . json_encode($rtRun));
$rtDb->query("DELETE FROM `tblQRCodes` WHERE `deletedAt` < DATE_SUB(NOW(), INTERVAL 39 DAY)");

// 🔗 A dynamic code's picture is never due, not even once it is set aside.
rtSet($rtLinked, '`deletedAt` = NOW()');
rtCheck(codeRetentionRun()['deleted'] === 0 && rtRow($rtLinked)['qrPayload'] !== '', 'even set aside, a dynamic code\'s picture is not this job\'s');
$rtCounts = $rtDb->query('SELECT COUNT(*) FROM `tblQRRedirects` WHERE `qrID` IS NOT NULL')->fetch_row();
rtCheck((int) $rtCounts[0] === 1, 'and the dynamic code is still linked');

// 🔢 A limit on one run.
$rtMany = [];
for ($rtAt = 0; $rtAt < 5; $rtAt++) {
    $rtMany[] = rtMake();
    rtAge($rtMany[$rtAt], 31);
}
rtCheck(codeRetentionRun(false, null, 3)['deleted'] === 3 && codeRetentionRun()['deleted'] === 2, 'a run deletes no more than its limit; the next takes the rest');

// ------------------------------------------------------------------------
echo 'C. Settings that cannot be read, and shorter or longer times' . PHP_EOL;
$rtWaiting = rtMake();
rtAge($rtWaiting, 5);
$rtWaitingAccount = rtMakeAccount();
rtAge($rtWaitingAccount, 5);
$rtBefore = rtPicture();
$rtDb->query('RENAME TABLE `tblSettings` TO `tblSettingsAway`');
$rtRun = codeRetentionRun();
$rtWork = codeKeepForNew('url', ['userID' => null, 'apiKeyID' => null]);
$rtDb->query('RENAME TABLE `tblSettingsAway` TO `tblSettings`');
rtCheck($rtRun['forward'] === 0 && $rtRun['deleted'] === 0 && rtPicture() === $rtBefore, 'settings that cannot be read change no date and delete nothing');
rtCheck($rtWork === ['rule' => null, 'days' => null], 'and a new code gets no date');
foreach (['', '0', '-1', 'abc', '3651'] as $rtValue) {
    rtSetting('code_keep_anonymous_days', $rtValue);
    rtCheck(codeRetentionRun()['forward'] === 0 && rtPicture() === $rtBefore, 'nor does a time of "' . $rtValue . '"');
}
rtSetting('code_keep_anonymous_days', '10');
$rtUpdated = rtRow($rtWaiting)['updatedAt'];
$rtDry     = codeRetentionRun(true);
rtCheck($rtDry['forward'] > 0 && rtDays($rtWaiting) === 30, 'a dry run only counts the dates it would bring forward');
$rtRun = codeRetentionRun();
rtCheck($rtRun['forward'] === $rtDry['forward'] && rtDays($rtWaiting) === 10 && rtRow($rtWaiting)['updatedAt'] === $rtUpdated, 'a shorter time brings waiting dates forward');
rtCheck(rtGone($rtYoung), 'and a code already older than it goes');
rtCheck(rtDays($rtWaitingAccount) === 30, 'an account holder\'s date does not change');
rtCheck(codeRetentionRun()['forward'] === 0, 'once is enough');
rtSetting('code_keep_anonymous_days', '60');
rtCheck(codeRetentionRun()['forward'] === 0 && rtDays($rtWaiting) === 10, 'a longer time does not change codes already made');
$rtLonger = rtMake();
rtCheck(rtDays($rtLonger) === 60, 'only new ones');
rtSetting('code_keep_anonymous_days', null);
rtCheck(codeRetentionRun()['forward'] === 0 && rtDays($rtLonger) === 60, 'and a default that nobody saved shortens nothing');

// ------------------------------------------------------------------------
echo 'D. Pictures that cannot be removed' . PHP_EOL;
$rtStuck = rtMake();
rtAge($rtStuck, 31);
rtBlock(true);
$rtRun = codeRetentionRun();
rtBlock(false);
rtCheck($rtRun['stuck'] === 1 && $rtRun['deleted'] === 0, 'the folder is out of reach: the code is stuck, not deleted');
$rtLeft = rtRow($rtStuck);
rtCheck($rtLeft !== [] && $rtLeft['deletedAt'] !== null && $rtLeft['qrPayload'] === '' && $rtLeft['qrFilePath'] !== null && count(rtFiles($rtStuck)) === 1, 'its contents are gone, the record and its mark stay');
rtCheck(codeRetentionStatus()['overdue'] === 1, 'an admin sees one overdue');
rtCheck(rtAnswer(rtSend('POST', 'save', ['uuid' => $rtStuck]))['status'] === 404, 'it can no longer be saved');
rtCheck(codeRetentionRun()['deleted'] === 1 && codeRetentionStatus()['overdue'] === 0 && rtGone($rtStuck) && rtFiles($rtStuck) === [], 'the next run finishes it');
rtCheck(rtAnswer(rtSend('POST', 'save', ['uuid' => $rtStuck]))['status'] === 404 && rtAnswer(rtSend('GET', 'download/' . $rtStuck))['status'] === 404, 'the kept record is not a code any more: Save and download say "not found"');

// 🔁 Stuck for longer than the few days looked at every minute: the hourly
//    look at all of them still removes it.
$rtLong = rtMake();
rtAge($rtLong, 31);
rtBlock(true);
codeRetentionRun();
rtBlock(false);
rtSet($rtLong, '`deletedAt` = DATE_SUB(NOW(), INTERVAL 9 DAY)');
$rtQuick = [codeRetentionRun()['deleted'], dynamicQrRetryErasedPictureFiles(true, false)['tried']];
rtCheck($rtQuick === [0, 0] && codeRetentionStatus()['overdue'] === 1 && count(rtFiles($rtLong)) === 1, 'a picture stuck for days is not looked for every minute, but an admin still sees it ' . json_encode($rtQuick));
rtCheck(dynamicQrRetryErasedPictureFiles(true, true)['removed'] === 1 && rtGone($rtLong) && rtFiles($rtLong) === [], '...and the hourly look removes it');

// 🗑️ A code whose picture could not be written is set aside, not removed.
$rtUnwritten = rtMake();
qrDiscardUnkeptCode((int) rtRow($rtUnwritten)['qrID']);
rtCheck(rtRow($rtUnwritten)['deletedAt'] !== null && rtRow($rtUnwritten)['qrPayload'] === '' && rtRow($rtUnwritten)['qrFilePath'] !== null, 'a code that could not be kept: emptied, its record stays with the mark for its files');
dynamicQrRetryErasedPictureFiles(true, false);
rtCheck(rtGone($rtUnwritten, false) && rtFiles($rtUnwritten) === [], '...and the next minute removes what was written of its picture');

// ------------------------------------------------------------------------
echo 'E. Saving and deleting at the same moment' . PHP_EOL;
$rtOther = rtConnect($rtDbName);
// 💾 The save is first: its statement has run but is not finished.
$rtRaceSave = rtMake();
rtAge($rtRaceSave, 31);
$rtOther->begin_transaction();
$rtOther->query('UPDATE `tblQRCodes` SET `userID` = ' . $rtUserId . ", `keepUntil` = NULL, `keepRule` = 'saved' WHERE `qrUUID` = '" . $rtRaceSave . "'");
$rtStarted = rtStart($rtTool, []);
sleep(2);
$rtStillGoing = proc_get_status($rtStarted['process'])['running'];
$rtOther->commit();
$rtDone = rtFinish($rtStarted);
rtCheck($rtStillGoing && rtRow($rtRaceSave)['deletedAt'] === null && rtRow($rtRaceSave)['qrPayload'] !== '' && count(rtFiles($rtRaceSave)) === 1, 'the save wins: the job waited, looked again and kept the code (' . $rtDone['output'] . ')');
// 🗑️ The deletion is first.
$rtRaceDelete = rtMake();
rtAge($rtRaceDelete, 31);
$rtOther->begin_transaction();
$rtOther->query("UPDATE `tblQRCodes` SET `deletedAt` = NOW(), `qrPayload` = '', `qrOptions` = '{}' WHERE `qrUUID` = '" . $rtRaceDelete . "'");
$rtSent    = rtSend('POST', 'save', ['uuid' => $rtRaceDelete]);
$rtWaited  = !rtPump($rtSent, 2);
$rtOther->commit();
$rtAnswered = rtAnswer($rtSent);
rtCheck($rtWaited && $rtAnswered['status'] === 404 && rtRow($rtRaceDelete)['userID'] === null, 'the deletion wins: Save answers "not found" (' . $rtAnswered['status'] . ')');
codeRetentionRun();
rtCheck(rtGone($rtRaceDelete) && rtFiles($rtRaceDelete) === [], 'and the code goes');
// 🏁 For real, many times over.
$rtHalf    = 0;
$rtOutcome = ['saved' => 0, 'gone' => 0];
for ($rtRound = 0; $rtRound < 12; $rtRound++) {
    $rtUuid = rtMake();
    rtAge($rtUuid, 31);
    $rtStarted = rtStart($rtTool, []);
    usleep(20000 * $rtRound);
    $rtAnswered = rtAnswer(rtSend('POST', 'save', ['uuid' => $rtUuid]));
    rtFinish($rtStarted);
    $rtNow = rtRow($rtUuid);
    if (in_array($rtAnswered['status'], [200, 201], true) && $rtNow !== [] && $rtNow['deletedAt'] === null && $rtNow['qrPayload'] !== '' && count(rtFiles($rtUuid)) === 1) {
        $rtOutcome['saved']++;
    } elseif ($rtAnswered['status'] === 404 && rtGone($rtUuid) && rtFiles($rtUuid) === []) {
        $rtOutcome['gone']++;
    } else {
        $rtHalf++;
        echo '    status ' . $rtAnswered['status'] . ' ' . json_encode($rtNow) . PHP_EOL;
    }
}
rtCheck($rtHalf === 0, '12 real races: every code is whole or gone ' . json_encode($rtOutcome));

// ------------------------------------------------------------------------
echo 'F. Test copies' . PHP_EOL;
$rtLiveCode = rtMake();
rtAge($rtLiveCode, 31);
$rtAlphaCode = rtMake();
rtAge($rtAlphaCode, 31);
rtSet($rtAlphaCode, "`siteCopy` = 'alpha'");
$rtLiveWaiting = rtMake();
rtSetting('code_keep_anonymous_days', '10');
$rtRun = codeRetentionRun(false, 'alpha');
rtCheck($rtRun['deleted'] === 1 && rtGone($rtAlphaCode) && rtRow($rtLiveCode)['deletedAt'] === null && count(rtFiles($rtLiveCode)) === 1, 'alpha deletes its own code and leaves live\'s');
rtCheck(rtDays($rtLiveWaiting) === 30, 'and does not bring live\'s dates forward');
rtSetting('code_keep_anonymous_days', null);
rtCheck(codeRetentionRun(false, 'unknown')['skipped'] === 'copy_unknown' && rtRow($rtLiveCode) !== [], 'a copy that cannot tell which it is does nothing');
rtCheck(codeRetentionSweepStrayFiles('alpha')['skipped'] === 'not_live', 'and only live sweeps');

// ------------------------------------------------------------------------
echo 'G. The every-minute job, and what an admin sees' . PHP_EOL;
$rtJobDone = rtFinish(rtStart($rtJob, ['--check']));
rtCheck(rtRow($rtLiveCode) !== [], 'the job\'s --check deletes nothing');
$rtJobDone = rtFinish(rtStart($rtJob, []));
rtCheck(rtGone($rtLiveCode) && rtFiles($rtLiveCode) === [] && str_contains($rtJobDone['output'], '1 code(s) whose time had passed were deleted'), 'the job deletes it (exit ' . $rtJobDone['exit'] . ')');
$rtStatus = codeRetentionStatus();
rtCheck($rtStatus['lastRun']['ago'] < 60 && $rtStatus['lastDeleted']['value'] === '1' && $rtStatus['overdue'] === 0, 'the last run, the number deleted and none overdue are shown');

// ------------------------------------------------------------------------
echo 'H. A member deletes a saved code' . PHP_EOL;
$rtMine = rtMakeAccount();
rtAnswer(rtSend('POST', 'save', ['uuid' => $rtMine, 'label' => 'My label']));
file_put_contents($rtQr . $rtMine . '.0a1b2c3d.svg', 'x');
$rtAnswered = rtAnswer(rtSend('DELETE', 'qrcodes/' . $rtMine));
$rtBare     = rtRow($rtMine);
rtCheck($rtAnswered['status'] === 200 && $rtBare['deletedAt'] !== null && $rtBare['qrPayload'] === '' && $rtBare['qrOptions'] === '{}' && $rtBare['qrLabel'] === null && $rtBare['qrFilePath'] === null && $rtBare['keepUntil'] === null && rtFiles($rtMine) === [], 'contents, label and pictures go at once and a bare record stays');
codeRetentionRun();
rtCheck(rtRow($rtMine) === $rtBare, 'the job leaves the bare record alone');
rtCheck(rtAnswer(rtSend('DELETE', 'qrcodes/' . $rtMine))['status'] === 404, 'deleting it again: not found');
$rtTheirs = rtMake();
rtCheck(codeRetentionDeleteSaved((int) rtRow($rtTheirs)['qrID'], $rtUserId) === false && rtRow($rtTheirs)['deletedAt'] === null, 'nobody else\'s code can be deleted this way');

// ------------------------------------------------------------------------
echo 'I. Leftover pictures' . PHP_EOL;
$rtLongAgo = time() - 3 * 86400;

/**
 * 🖼️ Put a picture file in the folder, last changed at a given time.
 */
function rtPut(string $rtName, int $rtWhen, string $rtBytes = 'x'): void
{
    file_put_contents($GLOBALS['rtQr'] . $rtName, $rtBytes);
    touch($GLOBALS['rtQr'] . $rtName, $rtWhen);
}

/**
 * 🖼️ Is it still there?
 */
function rtThere(string $rtName): bool
{
    clearstatcache();
    return is_file($GLOBALS['rtQr'] . $rtName);
}

// 🧽 A clean start: a good number of codes, all made long ago but one.
array_map('unlink', (array) glob($rtQr . '*'));
$rtDb->query('DELETE FROM `tblQRRedirects`');
$rtDb->query('DELETE FROM `tblQRCodes`');
$rtDb->query('DELETE FROM `tblAPIRateLog`');
$rtKept = [];
for ($rtAt = 0; $rtAt < 20; $rtAt++) {
    $rtKept[$rtAt] = rtMake();
    rtSet($rtKept[$rtAt], '`createdAt` = DATE_SUB(NOW(), INTERVAL ' . (10 + $rtAt) . ' DAY)');
    touch($rtQr . $rtKept[$rtAt] . '.png', time() - (10 + $rtAt) * 86400);
}
$rtNewest = rtMake();

// 🧹 One lone stray.
$rtStrayOld = generateUUIDv4() . '.png';
$rtStrayNew = generateUUIDv4() . '.png';
rtPut($rtStrayOld, $rtLongAgo);
rtPut($rtStrayNew, time() - 86400);
rtPut('logo.png', $rtLongAgo);
$rtSwept = codeRetentionSweepStrayFiles();
rtCheck($rtSwept['ok'] && $rtSwept['removed'] === 1 && $rtSwept['warning'] === '' && !rtThere($rtStrayOld), 'an old picture with no record is removed ' . json_encode($rtSwept));
$rtAll = true;
foreach (array_merge($rtKept, [$rtNewest]) as $rtUuid) {
    $rtAll = $rtAll && rtThere($rtUuid . '.png');
}
rtCheck(rtThere($rtStrayNew) && rtThere('logo.png') && $rtAll, 'a recent one, every one with a record and a file of another name are kept');
unlink($rtQr . $rtStrayNew);

// 🕰️ Newer than the newest code in the database: kept, until a newer code exists.
rtSet($rtNewest, '`createdAt` = DATE_SUB(NOW(), INTERVAL 5 DAY)');
rtPut($rtStrayOld, $rtLongAgo);
$rtSwept = codeRetentionSweepStrayFiles();
rtCheck($rtSwept['ok'] && $rtSwept['removed'] === 0 && $rtSwept['unknown'] === 1 && rtThere($rtStrayOld), 'a stray newer than the newest code is kept');
$rtNewer = rtMake();
rtSet($rtNewer, '`createdAt` = DATE_ADD(NOW(), INTERVAL 1 YEAR)');
rtCheck(codeRetentionSweepStrayFiles()['removed'] === 0 && rtThere($rtStrayOld), 'a code dated in the future does not count as newer');
rtSet($rtNewer, '`createdAt` = NOW()');
rtCheck(codeRetentionSweepStrayFiles()['removed'] === 1 && !rtThere($rtStrayOld), 'once a newer code has been made it goes');

// 💾 An older backup was restored: the records of the newest codes are missing,
//    and people have made new codes since. $rtNewer is such a new one.
$rtDb->query('CREATE TABLE `rtBackup` AS SELECT * FROM `tblQRCodes`');
$rtLost = array_slice($rtKept, 0, 6);
$rtDb->query("DELETE FROM `tblQRCodes` WHERE `qrUUID` IN ('" . implode("','", $rtLost) . "')");
$rtSpareName = $rtKept[10] . '.0a1b2c3d.png';
rtPut($rtSpareName, $rtLongAgo);
$rtBefore = json_encode(scandir($rtQr));
foreach ([500, 1, 7] as $rtBatch) {
    $rtSwept = codeRetentionSweepStrayFiles(null, $rtBatch);
    clearstatcache();
    rtCheck($rtSwept['ok'] && $rtSwept['removed'] === 0 && $rtSwept['unknown'] === 6 && str_contains($rtSwept['warning'], '6 of 23') && json_encode(scandir($rtQr)) === $rtBefore, 'a partly matching database (6 of 23 unknown, ' . $rtBatch . ' at a time): not one file is removed, and it warns ' . json_encode($rtSwept));
}
$rtDb->query('DELETE FROM `tblQRCodes`');
$rtSwept = codeRetentionSweepStrayFiles();
rtCheck($rtSwept['removed'] === 0 && $rtSwept['warning'] !== '' && json_encode(scandir($rtQr)) === $rtBefore, 'an empty database: the same');
$rtDb->query('INSERT INTO `tblQRCodes` SELECT * FROM `rtBackup`');
$rtDb->query('DROP TABLE `rtBackup`');
unlink($rtQr . $rtSpareName);

// 🔀 Files of codes that are still live, or set aside.
$rtLive = $rtKept[1];
rtPut($rtLive . '.0a1b2c3d.png', $rtLongAgo);
rtPut($rtLive . '.1a1b2c3d.png.tmp', $rtLongAgo);
rtPut($rtLive . '.2a1b2c3d.png', time() - 86400);
$rtNoPath = $rtKept[2];
rtSet($rtNoPath, "`qrFilePath` = NULL, `qrOutputFormat` = 'PNG'");
rtPut($rtNoPath . '.0a1b2c3d.png', $rtLongAgo);
$rtMissing = $rtKept[3];
rtSet($rtMissing, "`qrFilePath` = 'qrcodes/" . $rtMissing . ".9a1b2c3d.png'");
$rtOddPath = $rtKept[4];
rtSet($rtOddPath, "`qrFilePath` = '/somewhere/else/" . $rtOddPath . ".9a1b2c3d.png'");
$rtOlderPath = $rtKept[5];
rtSet($rtOlderPath, "`qrFilePath` = '/home/old/_uploads/qrcodes/" . $rtOlderPath . ".png'");
$rtEmptyFile = $rtKept[6];
rtSet($rtEmptyFile, "`qrFilePath` = 'qrcodes/" . $rtEmptyFile . ".9a1b2c3d.png'");
rtPut($rtEmptyFile . '.9a1b2c3d.png', $rtLongAgo, '');
$rtAside = $rtKept[7];
rtSet($rtAside, '`deletedAt` = NOW()');
rtPut($rtAside . '.0a1b2c3d.png.sealed', $rtLongAgo);
rtPut($rtAside . '.1a1b2c3d.png', time() - 86400);
$rtShared = $rtKept[8];
rtSet($rtShared, '`deletedAt` = NOW()');
rtSet($rtKept[9], "`qrFilePath` = '/home/old/_uploads/qrcodes/" . $rtShared . ".png'");
$rtForeign = generateUUIDv4() . '.png';
rtPut($rtForeign, $rtLongAgo);
rtSet($rtKept[11], "`qrFilePath` = 'qrcodes/" . $rtForeign . "'");
$rtSwept = codeRetentionSweepStrayFiles();
rtCheck($rtSwept['ok'] && $rtSwept['warning'] === '' && $rtSwept['unknown'] === 0 && $rtSwept['removed'] === 5, 'files that codes no longer use are removed ' . json_encode($rtSwept));
rtCheck(rtThere($rtLive . '.png') && !rtThere($rtLive . '.0a1b2c3d.png') && !rtThere($rtLive . '.1a1b2c3d.png.tmp') && rtThere($rtLive . '.2a1b2c3d.png'), 'a live code keeps the picture it names, and any other under 2 days old');
rtCheck(rtThere($rtNoPath . '.png') && !rtThere($rtNoPath . '.0a1b2c3d.png'), 'one that names none keeps the picture downloads look for');
rtCheck(rtThere($rtMissing . '.png'), 'the picture it names is missing: its other picture is kept');
rtCheck(rtThere($rtOddPath . '.png') && rtThere($rtEmptyFile . '.png'), 'so is one whose path makes no sense, or whose named picture is empty');
rtCheck(rtThere($rtOlderPath . '.png'), 'an older full path counts as naming the file');
rtCheck(!rtThere($rtAside . '.png') && !rtThere($rtAside . '.0a1b2c3d.png.sealed') && rtThere($rtAside . '.1a1b2c3d.png'), 'a set-aside code\'s old files go');
rtCheck(rtThere($rtShared . '.png') && rtThere($rtForeign), 'a file that another live record names is kept');
rtCheck(rtThere($rtKept[9] . '.png') && rtThere($rtKept[11] . '.png'), 'and so is the own picture of a code that names another code\'s file');

// 🧯 Records that cannot be read.
rtPut($rtStrayOld, $rtLongAgo);
$rtDb->query('RENAME TABLE `tblQRCodes` TO `tblQRCodesAway`');
$rtSwept = codeRetentionSweepStrayFiles();
$rtDb->query('RENAME TABLE `tblQRCodesAway` TO `tblQRCodes`');
rtCheck($rtSwept['ok'] === false && $rtSwept['removed'] === 0 && rtThere($rtStrayOld), 'records that cannot be read: nothing is removed');

// ------------------------------------------------------------------------
echo 'J. Clocks that disagree' . PHP_EOL;
$rtDb->query('UPDATE `tblQRCodes` SET `keepUntil` = NULL, `keepRule` = NULL');
$rtClock = rtMake();
rtAge($rtClock, 31);
$rtClockWaits = rtMake();
rtAge($rtClockWaits, 12);
rtSetting('code_keep_anonymous_days', '20');
$rtLogged = static function () use ($rtDb): int {
    return (int) $rtDb->query("SELECT COUNT(*) FROM `tblErrorLog` WHERE CONCAT_WS(' ', `errorTitle`, `errorDetail`) LIKE '%clocks disagree%'")->fetch_row()[0];
};
foreach (['two hours ahead' => 7200, 'a year ahead' => 31536000, 'two hours behind' => -7200] as $rtName => $rtOff) {
    getDB()->query('SET timestamp = ' . (time() + $rtOff));
    $rtBefore       = rtPicture();
    $rtLoggedBefore = $rtLogged();
    $rtDry          = codeRetentionRun(true);
    $rtRun          = codeRetentionRun();
    $rtSwept        = codeRetentionSweepStrayFiles();
    $rtShown        = codeRetentionStatus();
    getDB()->query('SET timestamp = DEFAULT');
    rtCheck($rtDry['skipped'] === 'clock' && $rtRun['skipped'] === 'clock' && $rtRun['deleted'] === 0 && $rtRun['forward'] === 0 && $rtSwept['skipped'] === 'clock' && $rtSwept['warning'] !== '' && $rtSwept['removed'] === 0 && rtPicture() === $rtBefore,
        'the database\'s clock is ' . $rtName . ': no code, date or picture changes');
    rtCheck($rtShown['lastRun']['value'] === 'clock' && ($rtLoggedBefore > 0 || $rtLogged() > 0), 'an admin sees it, and it is logged');
}
getDB()->query("SET time_zone = '+05:00'");
$rtBefore = rtPicture();
$rtRun    = codeRetentionRun();
getDB()->query("SET time_zone = '+00:00'");
rtCheck($rtRun['skipped'] === 'clock' && rtPicture() === $rtBefore, 'nor when the connection is not on UTC');
$rtDb->query("DELETE FROM `tblHumanCheckState` WHERE `stateKey` LIKE '%code_sweep_ran'");
getDB()->query('SET timestamp = ' . (time() + 31536000));
codeRetentionSweepIsDue();
getDB()->query('SET timestamp = DEFAULT');
rtCheck(codeRetentionSweepIsDue() === true, 'a note made while the clock was a year ahead does not put the sweep off for a year');
getDB()->query('SET timestamp = ' . (time() + 1800));
$rtRun = codeRetentionRun();
getDB()->query('SET timestamp = DEFAULT');
rtCheck($rtRun['skipped'] === '' && $rtRun['deleted'] === 1 && $rtRun['forward'] > 0 && rtGone($rtClock) && rtDays($rtClockWaits) === 20, 'half an hour apart is near enough: the work is done ' . json_encode($rtRun));
rtCheck(codeRetentionRun()['ok'] && codeRetentionStatus()['lastRun']['value'] === 'ran', 'and the warning is gone');
rtSetting('code_keep_anonymous_days', null);
$rtDb->query("DELETE FROM `tblHumanCheckState` WHERE `stateKey` LIKE '%code_sweep_ran'");
rtCheck(codeRetentionSweepIsDue() === true && codeRetentionSweepIsDue() === false, 'it runs once a day');

// 🧹 Put everything back.
itWebServerStop($rtServer);
unlink($rtLog);
array_map('unlink', (array) glob($rtQr . '*'));
rmdir($rtQr);
rmdir($rtUploads);
$rtOther->close();
$rtDb->query('DROP DATABASE `' . $rtDbName . '`');

if ($rtFailed > 0) {
    echo PHP_EOL . $rtFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
