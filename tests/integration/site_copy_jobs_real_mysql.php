<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: each copy runs its own jobs (#210 P5)
 * ==============================================================================
 *
 * Path: tests/integration/site_copy_jobs_real_mysql.php
 *
 * The live site and the test sites share one database. This proves on a real
 * MySQL/MariaDB server, against one throwaway database (install.sql +
 * seed_data.sql + the upgrades), with each copy pretended in turn:
 *
 *   A. Before upgrade 0042: live's jobs see every row, as before; a test
 *      copy's jobs refuse to start (they could only act on live's rows).
 *   B. After it, the email queue: each copy finds, claims and counts only
 *      its own emails; the clean-up empties old records on live only (a
 *      test copy's clean-up steps change nothing).
 *   C. Takedowns, deleted accounts' codes and the re-check: each copy's step
 *      picks only its own codes; a takedown of another copy's code is left
 *      waiting (never sent with this copy's Go2My.Link details); live's
 *      re-check also takes over another copy's code once it is 48 hours
 *      overdue; CueRCode's own suspension works on a test copy, an admin's
 *      is refused there.
 *   D. Locks: live's held lock does not stop alpha's, and the other way
 *      round; each copy's "last ran" note is its own.
 *   E. A test copy lets no code go live while its jobs are not running
 *      (switching off still works); once both jobs ran, it may.
 *   F. Live's watch emails the Global Admins about a test copy with an
 *      overdue takedown or stopped jobs.
 *
 * Exit codes: 0 every scenario passed | 1 a scenario failed | 2 refused.
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run unless
 *    the name starts with "cuercode_it_". It never reads auth_creds.php; no
 *    outside service is called (Go2My.Link and Google are not set up here).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P5)
 * @see         web/CueRCode.net/_functions/fn_site_copy_rows.php
 * @see         tests/integration/site_copy_rows_real_mysql.php - the set-up copied here
 */

// ==============================================================================
// 🚫 Command line only - the first statement
// ==============================================================================
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$srSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🔧 One CUERCODE_IT_DB_* value ('' when unset).
 */
function srEnv(string $srKey): string
{
    $srValue = getenv('CUERCODE_IT_DB_' . $srKey);
    if ($srValue === false) {
        return '';
    }
    return $srValue;
}

// ==============================================================================
// 🛡️ Safety - only ever a throwaway database named cuercode_it_*
// ==============================================================================
$srBaseName = srEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $srBaseName) !== 1) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (srEnv('HOST') === '' || srEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$srDbName = $srBaseName . '_jobs';
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $srDbName) !== 1 || strlen($srDbName) > 64) {
    fwrite(STDERR, 'Refusing: the derived database name is not safe.' . PHP_EOL);
    exit(2);
}
$srPort = srEnv('PORT');
if ($srPort === '') {
    $srPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ⏳ Wait for the server (up to 120 seconds).
$srServer    = null;
$srDeadline  = microtime(true) + 120;
$srLastError = '';
while ($srServer === null && microtime(true) < $srDeadline) {
    try {
        $srServer = new \mysqli(srEnv('HOST'), srEnv('USER'), srEnv('PASS'), '', (int) $srPort);
    } catch (\Throwable $srError) {
        $srLastError = $srError->getMessage();
        usleep(500000);
    }
}
if ($srServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $srLastError . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $srServer->server_info . PHP_EOL;

// 🧱 A fresh database: install.sql + seed_data.sql.
$srServer->query('DROP DATABASE IF EXISTS `' . $srDbName . '`');
$srServer->query('CREATE DATABASE `' . $srDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$srServer->select_db($srDbName);
$srServer->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $srSqlFile) {
    $srServer->multi_query((string) file_get_contents($srSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $srSqlFile));
    do {
        $srStored = $srServer->store_result();
        if ($srStored instanceof \mysqli_result) {
            $srStored->free();
        }
    } while ($srServer->more_results() && $srServer->next_result());
}

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$srChecks     = [];
$srCheckCount = 0;

/**
 * 📝 Record one check and print it.
 */
function srCheck(string $srScenario, bool $srPassed, string $srWhat): void
{
    $GLOBALS['srCheckCount']++;
    if (!isset($GLOBALS['srChecks'][$srScenario])) {
        $GLOBALS['srChecks'][$srScenario] = true;
    }
    if (!$srPassed) {
        $GLOBALS['srChecks'][$srScenario] = false;
        echo '    FAIL ';
    } else {
        echo '    ok   ';
    }
    echo $srWhat . PHP_EOL;
}

/**
 * 🔎 One row from the test database (the test's own connection, prepared).
 */
function srRow(\mysqli $srDb, string $srSql, string $srTypes = '', array $srParams = []): ?array
{
    $srStatement = $srDb->prepare($srSql);
    if ($srTypes !== '') {
        $srStatement->bind_param($srTypes, ...$srParams);
    }
    $srStatement->execute();
    $srFetched = $srStatement->get_result()->fetch_assoc();
    $srStatement->close();
    return $srFetched;
}

/**
 * 🔢 A single number from the test database.
 */
function srCount(\mysqli $srDb, string $srSql, string $srTypes = '', array $srParams = []): int
{
    $srFetched = srRow($srDb, $srSql, $srTypes, $srParams);
    if ($srFetched === null) {
        return -1;
    }
    return (int) array_values($srFetched)[0];
}

/**
 * 🏷️ Act as one copy from now on (forgetting what was read for another).
 */
function srAs(string $srCopy): void
{
    siteCopyValuesPretend($srCopy);
    siteCopyValuesLoad(true);
    clearConfigCache();
}

/**
 * 🧾 The siteCopy value of the newest row of a table ('' when none or no column).
 */
function srNewestCopy(\mysqli $srDb, string $srTable, string $srId): string
{
    $srFetched = srRow($srDb, 'SELECT `siteCopy` FROM `' . $srTable . '` ORDER BY `' . $srId . '` DESC LIMIT 1');
    if ($srFetched === null) {
        return '';
    }
    return (string) $srFetched['siteCopy'];
}

// 👤 A member who may make dynamic codes, and a Global Admin for the change log.
$srInsert = $srServer->prepare("INSERT INTO `tblUsers` (`email`, `emailVerifiedAt`, `passwordHash`, `displayName`, `status`, `roleID`) VALUES (?, '2026-11-01 09:00:00', 'x', ?, 'active', ?)");
$srMemberEmail = 'rows-member@it.cuercode.invalid';
$srMemberName  = 'IT rows member';
$srRole        = 3;
$srInsert->bind_param('ssi', $srMemberEmail, $srMemberName, $srRole);
$srInsert->execute();
$srMemberID = (int) $srServer->insert_id;
$srAdminEmail = 'rows-admin@it.cuercode.invalid';
$srAdminName  = 'IT rows admin';
$srRole       = 1;
$srInsert->bind_param('ssi', $srAdminEmail, $srAdminName, $srRole);
$srInsert->execute();
$srAdminID = (int) $srServer->insert_id;
$srInsert->close();

// 🚀 The real site code, in this process, against the test database.
define('DB_HOST', srEnv('HOST'));
define('DB_PORT', (int) $srPort);
define('DB_USER', srEnv('USER'));
define('DB_PASS', srEnv('PASS'));
define('DB_NAME', $srDbName);
define('ENCRYPTION_KEY', bin2hex(random_bytes(16)));
$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT'] = 'integration-test';
require_once $srSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $srSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin.php';
require_once $srSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $srSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_member.php';
require_once $srSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
require_once $srSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
require_once $srSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_qr_payloads.php';
restore_error_handler();
restore_exception_handler();
ini_set('display_errors', 'stderr');

$srAdmin = ['userID' => $srAdminID, 'email' => $srAdminEmail];

// 📂 Every upgrade but 0042, in a private folder (removed at the end).
$srOlderDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_upgrades_' . bin2hex(random_bytes(6));
mkdir($srOlderDir, 0700);
foreach (glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $srFile) {
    if (!str_starts_with(basename($srFile), '0042_')) {
        copy($srFile, $srOlderDir . DIRECTORY_SEPARATOR . basename($srFile));
    }
}
$srOlder = migrationRun(getDB(), 'apply', 'it', $srOlderDir, migrationDefaultInstallSqlPath());
foreach (glob($srOlderDir . DIRECTORY_SEPARATOR . '*.php') as $srFile) {
    unlink($srFile);
}
rmdir($srOlderDir);
siteCopyRowsReady(true);
adminTableExists('tblAdminAuditLog', true);

// 🔌 Dynamic codes switched on, with each copy's own short-link address.
srAs('live');
setConfig('dynamic_qr_enabled', '1');
setConfig('dynamic_redirect_base_url', 'https://qrmy.test');
srAs('alpha');
setConfig('dynamic_qr_enabled', '1');
setConfig('dynamic_redirect_base_url', 'https://alpha.qrmy.test');
srAs('live');

/**
 * 💾 Make a code with the real insert (dynamicQrReserveRow()), as one copy.
 *
 * @return array The outcome
 */
function srMakeCode(string $srCopy, int $srOwner, string $srDestination): array
{
    srAs($srCopy);
    return dynamicQrReserveRow($srOwner, $srDestination);
}

/**
 * 📝 One of each log line and an email, as the current copy.
 */
function srWriteEverything(array $srAdmin, string $srWhat): array
{
    return [
        'activity' => logActivity('it_rows_' . $srWhat, 'Integration ' . $srWhat),
        'audit'    => adminAuditWrite(adminAuditEntryForAdmin($srAdmin, 'setting.update', 'setting', 'it_rows_' . $srWhat, 'success')),
        'email'    => queueEmail('rows-' . $srWhat . '@it.cuercode.invalid', 'verification', ['verification_url' => 'https://cuercode.test/verify-email/?token=x', 'display_name' => 'IT']),
        'report'   => abuseReportSubmit(['code' => 'Zz' . substr(md5($srWhat), 0, 5), 'category' => 'other', 'details' => '', 'email' => ''], ['ip' => '203.0.113.' . strlen($srWhat), 'counted' => false]),
    ];
}

/**
 * 💾 A code straight into the table (the test's own connection), as one
 *    copy (null = no siteCopy column yet). Returns its redirectID.
 */
function sjCode(\mysqli $sjDb, ?string $sjCopy, int $sjOwner, string $sjExtraSql = ''): int
{
    $sjUuid  = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
    $sjShort = 'J' . bin2hex(random_bytes(3));
    if ($sjCopy === null) {
        $sjStatement = $sjDb->prepare("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `safetyCheckedAt`) VALUES (?, ?, 'active', ?, 'https://example.com/j', 1, UTC_TIMESTAMP())");
        $sjStatement->bind_param('ssi', $sjUuid, $sjShort, $sjOwner);
    } else {
        $sjStatement = $sjDb->prepare("INSERT INTO `tblQRRedirects` (`siteCopy`, `redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `safetyCheckedAt`) VALUES (?, ?, ?, 'active', ?, 'https://example.com/j', 1, UTC_TIMESTAMP())");
        $sjStatement->bind_param('sssi', $sjCopy, $sjUuid, $sjShort, $sjOwner);
    }
    $sjStatement->execute();
    $sjId = (int) $sjDb->insert_id;
    $sjStatement->close();
    if ($sjExtraSql !== '') {
        $sjDb->query('UPDATE `tblQRRedirects` SET ' . $sjExtraSql . ' WHERE `redirectID` = ' . $sjId);
    }
    return $sjId;
}

/**
 * 📧 An email row straight into the queue, as one copy (null = no column).
 */
function sjEmail(\mysqli $sjDb, ?string $sjCopy, string $sjStatus = 'queued', string $sjAgeSql = 'NOW()'): int
{
    $sjColumn = '';
    $sjMark   = '';
    if ($sjCopy !== null) {
        $sjColumn = '`siteCopy`, ';
        $sjMark   = "'" . $sjDb->real_escape_string($sjCopy) . "', ";
    }
    $sjDb->query('INSERT INTO `tblEmailQueue` (' . $sjColumn . "`toAddress`, `templateKey`, `paramsJSON`, `subject`, `status`, `nextAttemptAt`, `createdAt`) VALUES (" . $sjMark . "'jobs@it.cuercode.invalid', 'verification', NULL, 'IT', '" . $sjDb->real_escape_string($sjStatus) . "', NOW(), " . $sjAgeSql . ')');
    return (int) $sjDb->insert_id;
}

// ==============================================================================
// A. Before upgrade 0042
// ==============================================================================
echo PHP_EOL . 'A. Before upgrade 0042' . PHP_EOL;
srCheck('A', $srOlder['status'] === 'ok' && siteCopyRowsReady() === false, 'every upgrade but 0042 applied');
$sjOldEmails = [sjEmail($srServer, null), sjEmail($srServer, null)];
srAs('live');
srCheck('A', siteCopyJobDatabaseRefusal() === '', 'live\'s jobs start, as before');
srCheck('A', findDueEmailQueueIDs(50) === $sjOldEmails, 'live\'s email job sees every waiting email, as before');
foreach (['alpha', 'beta', 'rc'] as $sjCopy) {
    srAs($sjCopy);
    srCheck('A', str_contains(siteCopyJobDatabaseRefusal(), 'upgrade 0042'), $sjCopy . '\'s jobs refuse to start (they could only act on live\'s rows)');
}
srAs('alpha');
srCheck('A', findDueEmailQueueIDs(50) === [], '...and alpha\'s email step would find nothing anyway');

// ==============================================================================
// B. The email queue after upgrade 0042
// ==============================================================================
echo PHP_EOL . 'B. The email queue, each copy its own' . PHP_EOL;
srAs('live');
$sjFull = migrationRun(getDB(), 'apply', 'it', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
siteCopyRowsReady(true);
srCheck('B', $sjFull['status'] === 'ok' && siteCopyRowsReady() === true, 'upgrade 0042 applied');
$sjAlphaEmail = sjEmail($srServer, 'alpha');
$sjBetaEmail  = sjEmail($srServer, 'beta');
srAs('alpha');
srCheck('B', siteCopyJobDatabaseRefusal() === '', 'alpha\'s jobs may start now');
srCheck('B', findDueEmailQueueIDs(50) === [$sjAlphaEmail] && countDueEmailQueueRows() === 1, 'alpha finds and counts only its own email');
srCheck('B', claimEmailQueueRow($sjOldEmails[0]) === false && claimEmailQueueRow($sjBetaEmail) === false, 'alpha cannot claim live\'s or beta\'s email');
srCheck('B', claimEmailQueueRow($sjAlphaEmail) === true, '...but claims its own');
srAs('live');
srCheck('B', findDueEmailQueueIDs(50) === $sjOldEmails && countDueEmailQueueRows() === 2, 'live finds and counts only live\'s (the rows from before the upgrade are live\'s)');
srCheck('B', claimEmailQueueRow($sjBetaEmail) === false, 'live cannot claim beta\'s email');
$srServer->query("UPDATE `tblEmailQueue` SET `status` = 'sent', `sentAt` = NOW() - INTERVAL 200 DAY, `createdAt` = NOW() - INTERVAL 200 DAY, `updatedAt` = NOW() - INTERVAL 200 DAY WHERE `emailID` IN (" . $sjOldEmails[1] . ', ' . $sjBetaEmail . ')');
srAs('beta');
$sjBetaGateway = emailQueueDatabaseGateway();
srCheck('B', $sjBetaGateway['purgeFinished'](30, 100) === 0 && srCount($srServer, "SELECT COUNT(*) FROM `tblEmailQueue` WHERE `emailID` = ? AND `toAddress` <> ''", 'i', [$sjBetaEmail]) === 1, 'beta\'s clean-up empties nothing (not even its own old email: the keeping periods are shared, live cleans)');
srAs('live');
$sjLiveGateway = emailQueueDatabaseGateway();
$sjPurged = $sjLiveGateway['purgeFinished'](30, 100);
srCheck('B', $sjPurged === 2 && srCount($srServer, "SELECT COUNT(*) FROM `tblEmailQueue` WHERE `emailID` IN (?, ?) AND `toAddress` = ''", 'ii', [$sjOldEmails[1], $sjBetaEmail]) === 2, 'live\'s clean-up empties every copy\'s old email (' . var_export($sjPurged, true) . ')');

// ==============================================================================
// C. Takedowns, deleted accounts' codes and the re-check
// ==============================================================================
echo PHP_EOL . 'C. Each copy looks after its own codes' . PHP_EOL;
$sjSuspended = "`suspendedAt` = UTC_TIMESTAMP() - INTERVAL 30 MINUTE, `suspendedByUserID` = NULL";
$sjLiveDown  = sjCode($srServer, 'live', $srMemberID, $sjSuspended);
$sjAlphaDown = sjCode($srServer, 'alpha', $srMemberID, $sjSuspended);
$sjNoGo2     = ['go2mylink' => ['settings' => ['problem' => 'not_configured']]];
srAs('live');
$sjLiveStep = dynamicQrApplyPendingSuspensions($sjNoGo2);
srAs('alpha');
$sjAlphaStep = dynamicQrApplyPendingSuspensions($sjNoGo2);
srCheck('C', $sjLiveStep['waiting'] === 1 && $sjAlphaStep['waiting'] === 1, 'each copy\'s takedown step picks only its own suspended code (live ' . $sjLiveStep['waiting'] . ', alpha ' . $sjAlphaStep['waiting'] . ')');
srAs('live');
$sjCross = dynamicQrApplySuspension($sjAlphaDown);
srCheck('C', $sjCross['outcome'] === 'waiting' && $sjCross['reason'] === 'other_copy', 'live leaves alpha\'s takedown waiting (never sent with live\'s Go2My.Link details)');
srCheck('C', srCount($srServer, 'SELECT COUNT(*) FROM `tblQRRedirects` WHERE `redirectID` = ? AND `suspensionAppliedAt` IS NULL', 'i', [$sjAlphaDown]) === 1, '...and it is not marked as sent');
$sjLiftAlpha = dynamicQrRestore($sjAlphaDown, $srAdmin, 'IT lift', ['go2mylink' => ['settings' => ['problem' => 'not_configured']]]);
srCheck('C', $sjLiftAlpha['ok'] === false && str_contains($sjLiftAlpha['message'], 'alpha test site'), 'live refuses to lift alpha\'s suspension (it would point alpha\'s link back)');

if (dynamicQrUpgrade0011Ready()) {
    $sjErased = '`ownerErasedAt` = UTC_TIMESTAMP() - INTERVAL 1 DAY, `erasureChoice` = \'off\', `erasureSwitchOffDueAt` = UTC_TIMESTAMP() - INTERVAL 1 HOUR';
    sjCode($srServer, 'live', $srMemberID, $sjErased);
    sjCode($srServer, 'beta', $srMemberID, $sjErased);
    sjCode($srServer, 'beta', $srMemberID, $sjErased);
    srAs('beta');
    $sjBetaErase = dynamicQrApplyErasureSwitchOffs($sjNoGo2);
    srAs('live');
    $sjLiveErase = dynamicQrApplyErasureSwitchOffs($sjNoGo2);
    srCheck('C', $sjBetaErase['looked'] === 2 && $sjLiveErase['looked'] === 1, 'each copy switches off only its own deleted-account codes (beta ' . $sjBetaErase['looked'] . ', live ' . $sjLiveErase['looked'] . ')');
}

$sjFresh = sjCode($srServer, 'alpha', $srMemberID, '`safetyCheckedAt` = UTC_TIMESTAMP() - INTERVAL 30 HOUR');
$sjStale = sjCode($srServer, 'alpha', $srMemberID, '`safetyCheckedAt` = UTC_TIMESTAMP() - INTERVAL 60 HOUR');
$sjLiveDue = sjCode($srServer, 'live', $srMemberID, '`safetyCheckedAt` = UTC_TIMESTAMP() - INTERVAL 30 HOUR');
$sjNoRisk = ['linkSafety' => ['settings' => ['providers' => [], 'webrisk_api_key' => '']]];
srAs('alpha');
$sjAlphaRecheck = dynamicQrRecheckSafety($sjNoRisk);
srAs('live');
$sjLiveRecheck = dynamicQrRecheckSafety($sjNoRisk);
srCheck('C', $sjAlphaRecheck['skipped'] === 'not_configured' && $sjAlphaRecheck['left'] === 2, 'alpha\'s re-check is due for its own two codes (' . json_encode($sjAlphaRecheck['left']) . ')');
srCheck('C', $sjLiveRecheck['left'] === 2, 'live\'s re-check is due for its own code AND alpha\'s code 60 hours overdue, not alpha\'s 30-hour one (' . json_encode($sjLiveRecheck['left']) . ')');

srAs('alpha');
$sjSystem = dynamicQrSuspend($sjFresh, ['type' => 'system', 'label' => 'link-safety re-check'], 'IT: found harmful', ['notify' => false, 'applyNow' => false]);
srCheck('C', $sjSystem['ok'] === true, 'CueRCode\'s own automatic suspension works on alpha\'s code (' . $sjSystem['message'] . ')');
// 🔗 Round 28 L2: an admin on alpha may suspend a code made ON ALPHA (it
//    exists only there), but still not a live code of a real member.
$sjLiveOne = sjCode($srServer, 'live', $srMemberID, '`safetyCheckedAt` = UTC_TIMESTAMP()');
$sjByAdmin = dynamicQrSuspend($sjLiveOne, ['type' => 'admin', 'admin' => $srAdmin], 'IT: admin', ['notify' => false, 'applyNow' => false]);
srCheck('C', $sjByAdmin['ok'] === false && str_contains($sjByAdmin['message'], 'decision 0078'), 'an admin\'s suspension of a real member\'s live code is still refused on a test site');
$sjByAdmin = dynamicQrSuspend($sjStale, ['type' => 'admin', 'admin' => $srAdmin], 'IT: admin', ['notify' => false, 'applyNow' => false]);
srCheck('C', $sjByAdmin['ok'] === true, 'round 28 L2: an admin on alpha may suspend alpha\'s own code (' . $sjByAdmin['message'] . ')');

// ==============================================================================
// D. Locks and "last ran" notes per copy
// ==============================================================================
echo PHP_EOL . 'D. Locks and notes per copy' . PHP_EOL;
$sjHash   = (string) srRow($srServer, "SELECT LEFT(SHA2(COALESCE(DATABASE(), ''), 256), 32) AS `h`")['h'];
$sjHolder = new \mysqli(srEnv('HOST'), srEnv('USER'), srEnv('PASS'), $srDbName, (int) $srPort);
$sjLiveLock = CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX . $sjHash;
$sjHolder->query("SELECT GET_LOCK('" . $sjHolder->real_escape_string($sjLiveLock) . "', 0)");
srAs('live');
srCheck('D', dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, true) === false, 'live\'s every-minute lock is busy while another live run holds it');
srAs('alpha');
srCheck('D', dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, true) === true, '...but alpha\'s is its own, so alpha runs');
dynamicQrJobLock(CUERCODE_DYNAMIC_MINUTE_LOCK_PREFIX, false);
$sjHolder->query("SELECT RELEASE_LOCK('" . $sjHolder->real_escape_string($sjLiveLock) . "')");
$sjHolder->query("SELECT GET_LOCK('alpha:" . $sjHolder->real_escape_string(CUERCODE_EMAIL_QUEUE_LOCK_PREFIX . $sjHash) . "', 0)");
srCheck('D', acquireEmailQueueRunLock() === false, 'alpha\'s email lock held elsewhere: alpha waits');
srAs('live');
srCheck('D', acquireEmailQueueRunLock() === true, '...while live\'s email job runs');
releaseEmailQueueRunLock();
$sjHolder->close();
srAs('beta');
dynamicQrMinuteStepsRan();
srCheck('D', srCount($srServer, "SELECT COUNT(*) FROM `tblHumanCheckState` WHERE `stateKey` = 'beta:job:dynamic_minute_ran'") === 1 && srCount($srServer, "SELECT COUNT(*) FROM `tblHumanCheckState` WHERE `stateKey` = 'job:dynamic_minute_ran'") === 0, 'beta\'s "ran" note is its own; live\'s is untouched');

// ==============================================================================
// E. No code goes live on a test copy whose jobs are not running
// ==============================================================================
echo PHP_EOL . 'E. A test copy whose jobs are not running' . PHP_EOL;
srAs('rc');
setConfig('dynamic_qr_enabled', '1');
srAs('rc');
$sjRcMake = createDynamicRedirectForOwner($srMemberID, 'https://example.com/rc');
srCheck('E', $sjRcMake['ok'] === false && $sjRcMake['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE' && str_contains((string) $sjRcMake['message'], 'timed jobs are not running'), 'rc makes no code while its jobs have never run');
$sjRcCode = sjCode($srServer, 'rc', $srMemberID);
$sjRcUuid = (string) srRow($srServer, 'SELECT `redirectUUID` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$sjRcCode])['redirectUUID'];
$sjRcDest = dynamicQrChangeForOwner($srMemberID, $sjRcUuid, ['destination_url' => 'https://example.com/rc-new']);
srCheck('E', $sjRcDest['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE' && str_contains((string) $sjRcDest['message'], 'timed jobs are not running'), '...nor gives one a new destination');
$sjRcOff = dynamicQrChangeForOwner($srMemberID, $sjRcUuid, ['active' => false], $sjNoGo2);
srCheck('E', !str_contains((string) $sjRcOff['message'], 'timed jobs are not running'), '...but switching it off is not held back (' . $sjRcOff['errorCode'] . ')');
siteCopyJobNoteRan(CUERCODE_JOB_MINUTE_RAN_KEY);
srCheck('E', str_contains(siteCopyJobsRunningRefusal(), 'daily job'), 'the every-minute job alone is not enough: the daily re-check must run too');
siteCopyJobNoteRan(CUERCODE_JOB_DAILY_RAN_KEY);
srCheck('E', siteCopyJobsRunningRefusal() === '', 'once both have run, rc may let codes go live');
srAs('live');
srCheck('E', siteCopyJobsRunningRefusal() === '', 'live is never held back');

// ==============================================================================
// F. Live's watch on the test copies
// ==============================================================================
echo PHP_EOL . 'F. Live watches the test copies' . PHP_EOL;
$srServer->query("UPDATE `tblHumanCheckState` SET `checkedAt` = NOW() - INTERVAL 2 HOUR WHERE `stateKey` = 'beta:job:dynamic_minute_ran'");
$sjQueuedBefore = srCount($srServer, 'SELECT COUNT(*) FROM `tblEmailQueue`');
srAs('live');
$sjWatch = dynamicQrCopyJobsWatch(['due' => static function (string $key, int $seconds): bool {
    return true;
}]);
$sjWatchText = implode(' | ', $sjWatch['lines']);
srCheck('F', str_contains($sjWatchText, 'The alpha test site: 1 suspended code(s) still wait for their takedown'), 'alpha\'s overdue takedown is said');
srCheck('F', str_contains($sjWatchText, 'The beta test site: its timed jobs are not running'), 'beta\'s stopped jobs with working codes are said');
srCheck('F', !str_contains($sjWatchText, 'release-candidate test site: its timed jobs'), 'rc, whose jobs run, is not');
srCheck('F', $sjWatch['sent'] >= 2 && srCount($srServer, "SELECT COUNT(*) FROM `tblEmailQueue` WHERE `siteCopy` = 'live' AND `toAddress` = ?", 's', [$srAdminEmail]) >= 2 && srCount($srServer, 'SELECT COUNT(*) FROM `tblEmailQueue`') > $sjQueuedBefore, 'every Global Admin is emailed, from live (' . $sjWatch['sent'] . ')');
$sjQuiet = dynamicQrCopyJobsWatch();
$sjQuiet = dynamicQrCopyJobsWatch();
srCheck('F', $sjQuiet['sent'] === 0, 'at most once every 6 hours for each test site');

// ==============================================================================
// 🏁 Clean up and report
// ==============================================================================
siteCopyValuesPretend(null);
$srServer->query('DROP DATABASE IF EXISTS `' . $srDbName . '`');
$srServer->close();

echo PHP_EOL . 'Summary (' . $srCheckCount . ' checks):' . PHP_EOL;
$srAllPassed = true;
foreach ($srChecks as $srScenario => $srPassed) {
    if ($srPassed) {
        echo '  PASS ' . $srScenario . PHP_EOL;
    } else {
        echo '  FAIL ' . $srScenario . PHP_EOL;
        $srAllPassed = false;
    }
}
echo '  NOT RUN: a real Go2My.Link or Google call; the cron files end to end on a real server folder named alpha (the copy is pretended here, as the other copy tests do)' . PHP_EOL;

if ($srAllPassed) {
    exit(0);
}
exit(1);
