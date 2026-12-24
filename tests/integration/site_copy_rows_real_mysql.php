<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: which copy wrote each row (#210 P4)
 * ==============================================================================
 *
 * Path: tests/integration/site_copy_rows_real_mysql.php
 *
 * The live site and the test sites (alpha, beta, rc) share one database. This
 * proves on a real MySQL/MariaDB server, against one throwaway database built
 * from install.sql + seed_data.sql + the upgrades:
 *
 *   A. Before upgrade 0042: live queues email, makes a code, files a report
 *      and writes its logs EXACTLY as before (the server's own query log is
 *      searched: no statement of live's names the new column); a test copy
 *      makes no code, queues no email and files no report, but still writes
 *      its log lines; a code reads back as live's.
 *   B. Upgrade 0042 applies (nine steps, additions only); every row already
 *      there is live's.
 *   C. After it: every copy names itself in each of the six tables; a code
 *      keeps the short-link address it was made with and is printed from
 *      it, whatever the setting says later; an unknown copy's log lines say
 *      "unknown" and it files no report.
 *   D. A copy never changes or draws another copy's code (live and alpha,
 *      both ways; also the picture's text itself); the member's list says
 *      where each was made; scan totals only ask about this copy's codes.
 *
 * Exit codes: 0 every scenario passed | 1 a scenario failed | 2 refused.
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run unless
 *    the name starts with "cuercode_it_". It never reads auth_creds.php; no
 *    outside service is called. It switches the THROWAWAY server's general
 *    query log on for scenario A and off again.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 P4)
 * @see         web/CueRCode.net/_functions/fn_site_copy_rows.php
 * @see         tests/integration/site_copy_values_real_mysql.php - the pattern copied here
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
$srDbName = $srBaseName . '_rows';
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

// ==============================================================================
// A. Before upgrade 0042
// ==============================================================================
echo PHP_EOL . 'A. Before upgrade 0042' . PHP_EOL;
srCheck('A', $srOlder['status'] === 'ok' && srCount($srServer, "SELECT COUNT(*) FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = 'siteCopy' AND `TABLE_NAME` NOT IN ('tblQRCodes', 'tblAPIRetryLabels', 'tblLinkAddresses')") === 1, 'every upgrade but 0042 applied; no siteCopy column but tblSiteCopyValues\' own (and those of upgrades 0047, 0061 and 0065)');
srCheck('A', siteCopyRowsReady() === false, 'the code sees upgrade 0042 as not applied');

$srOldOutput  = (string) srRow($srServer, 'SELECT @@GLOBAL.log_output AS `o`')['o'];
$srServer->query("SET GLOBAL log_output = 'TABLE'");
$srServer->query('TRUNCATE TABLE `mysql`.`general_log`');
$srServer->query('SET GLOBAL general_log = 1');
$srThread = (int) getDB()->thread_id;

srAs('live');
$srLiveWrites = srWriteEverything($srAdmin, 'livebefore');
logError('warning', 'Integration live-before error line', '');
$srLiveCode = srMakeCode('live', $srMemberID, 'https://example.com/live-before');

$srServer->query('SET GLOBAL general_log = 0');
$srLiveInserts = [];
$srLogStatement = $srServer->prepare("SELECT CAST(`argument` AS CHAR) AS `a` FROM `mysql`.`general_log` WHERE `thread_id` = ? AND CAST(`argument` AS CHAR) LIKE 'INSERT INTO `tbl%'");
$srLogStatement->bind_param('i', $srThread);
$srLogStatement->execute();
foreach ($srLogStatement->get_result()->fetch_all(MYSQLI_ASSOC) as $srLogged) {
    $srLiveInserts[] = (string) $srLogged['a'];
}
$srLogStatement->close();
$srServer->query('TRUNCATE TABLE `mysql`.`general_log`');
$srServer->query("SET GLOBAL log_output = '" . $srServer->real_escape_string($srOldOutput) . "'");

$srLiveTagged = 0;
$srLiveTables = [];
foreach ($srLiveInserts as $srStatementText) {
    if (str_contains($srStatementText, 'siteCopy') || str_contains($srStatementText, 'shortLinkBase')) {
        $srLiveTagged++;
    }
    if (preg_match('/^INSERT INTO `(tbl[A-Za-z]+)`/', $srStatementText, $srMatch) === 1) {
        $srLiveTables[$srMatch[1]] = true;
    }
}
ksort($srLiveTables);
srCheck('A', isset($srLiveTables['tblEmailQueue'], $srLiveTables['tblQRRedirects'], $srLiveTables['tblAbuseReports'], $srLiveTables['tblActivityLog'], $srLiveTables['tblErrorLog'], $srLiveTables['tblAdminAuditLog']), 'live wrote to all six tables (' . implode(', ', array_keys($srLiveTables)) . ')');
srCheck('A', $srLiveTagged === 0, 'none of live\'s ' . count($srLiveInserts) . ' INSERT statements names siteCopy or shortLinkBase: live writes exactly as before the change');
srCheck('A', is_int($srLiveWrites['email']) && $srLiveWrites['audit'] === true && $srLiveWrites['report']['stored'] === true && $srLiveCode['ok'] === true, 'and every one of live\'s writes succeeded (' . json_encode(['email' => $srLiveWrites['email'], 'activity' => $srLiveWrites['activity'], 'audit' => $srLiveWrites['audit'], 'report' => $srLiveWrites['report']['stored'], 'code' => $srLiveCode['ok']]) . ')');
$srLiveRow = fetchRedirectRowById((int) $srLiveCode['row']['redirectID']);
srCheck('A', $srLiveRow !== null && siteCopyRowCopyOf($srLiveRow) === 'live' && $srLiveRow['shortLinkBase'] === null, 'a code read before the upgrade is live\'s, with no stored address');
srCheck('A', dynamicQrPublicView(array_merge($srLiveRow, ['syncState' => 'active']))['short_url'] === 'https://qrmy.test/' . $srLiveRow['shortCode'], '...and is shown with the setting\'s address, as before');

srAs('alpha');
$srCountsBefore = [
    srCount($srServer, 'SELECT COUNT(*) FROM `tblEmailQueue`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblQRRedirects`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblAbuseReports`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblActivityLog`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblAdminAuditLog`'),
];
$srAlphaWrites = srWriteEverything($srAdmin, 'alphabefore');
$srAlphaCode   = srMakeCode('alpha', $srMemberID, 'https://example.com/alpha-before');
srAs('alpha');
$srAlphaCreate = createDynamicRedirectForOwner($srMemberID, 'https://example.com/alpha-create');
$srCountsAfter = [
    srCount($srServer, 'SELECT COUNT(*) FROM `tblEmailQueue`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblQRRedirects`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblAbuseReports`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblActivityLog`'),
    srCount($srServer, 'SELECT COUNT(*) FROM `tblAdminAuditLog`'),
];
srCheck('A', $srAlphaWrites['email'] === false && $srCountsAfter[0] === $srCountsBefore[0], 'alpha queues no email (it would be sent as live\'s)');
srCheck('A', $srAlphaCode['ok'] === false && str_contains((string) $srAlphaCode['message'], 'upgrade 0042') && $srCountsAfter[1] === $srCountsBefore[1], 'alpha makes no code at the insert (it would look like live\'s): ' . (string) $srAlphaCode['message']);
srCheck('A', $srAlphaCreate['ok'] === false && $srAlphaCreate['errorCode'] === 'DYNAMIC_QR_UNAVAILABLE' && str_contains((string) $srAlphaCreate['message'], 'upgrade 0042'), '...and the member\'s request is refused before any link check or call');
srCheck('A', $srAlphaWrites['report']['stored'] === false && $srCountsAfter[2] === $srCountsBefore[2], 'alpha files no abuse report');
srCheck('A', $srAlphaWrites['audit'] === true && $srCountsAfter[3] > $srCountsBefore[3] && $srCountsAfter[4] === $srCountsBefore[4] + 1, 'alpha still writes its activity and admin change-log lines (never acted on) ' . json_encode([$srAlphaWrites['activity'], $srAlphaWrites['audit'], $srCountsBefore, $srCountsAfter]));

// ==============================================================================
// B. Upgrade 0042
// ==============================================================================
echo PHP_EOL . 'B. Upgrade 0042' . PHP_EOL;
srAs('live');
$srFull    = migrationRun(getDB(), 'apply', 'it', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
$srApplied = [];
foreach ($srFull['migrations'] as $srMigration) {
    if ($srMigration['outcome'] === 'applied') {
        $srApplied[] = $srMigration['key'] . ':' . $srMigration['stepsRun'];
    }
}
siteCopyRowsReady(true);
srCheck('B', $srFull['status'] === 'ok' && $srApplied === ['0042_site_copy_row_tags:9'], 'upgrade 0042 applied with its 9 steps (got ' . implode(', ', $srApplied) . ')');
srCheck('B', siteCopyRowsReady() === true, 'the code sees it');
$srNotLive = 0;
foreach (['tblEmailQueue', 'tblQRRedirects', 'tblAbuseReports', 'tblActivityLog', 'tblErrorLog', 'tblAdminAuditLog'] as $srTable) {
    $srNotLive += srCount($srServer, 'SELECT COUNT(*) FROM `' . $srTable . "` WHERE `siteCopy` <> 'live'");
}
srCheck('B', $srNotLive === 0, 'every row already there is live\'s (the default)');
srCheck('B', srCount($srServer, 'SELECT COUNT(*) FROM `tblQRRedirects` WHERE `shortLinkBase` IS NOT NULL') === 0, 'no code made before it has a stored address');

// ==============================================================================
// C. After upgrade 0042
// ==============================================================================
echo PHP_EOL . 'C. After upgrade 0042' . PHP_EOL;
srAs('live');
$srLiveAfter = srWriteEverything($srAdmin, 'liveafter');
logError('warning', 'Integration live-after error line', '');
$srLiveNew = srMakeCode('live', $srMemberID, 'https://example.com/live-after');
srCheck('C', is_int($srLiveAfter['email']) && srNewestCopy($srServer, 'tblEmailQueue', 'emailID') === 'live', 'live\'s email names live');
srCheck('C', srNewestCopy($srServer, 'tblActivityLog', 'activityID') === 'live' && srNewestCopy($srServer, 'tblAdminAuditLog', 'auditID') === 'live' && srNewestCopy($srServer, 'tblErrorLog', 'errorID') === 'live', 'live\'s log lines name live');
srCheck('C', $srLiveAfter['report']['stored'] === true && srNewestCopy($srServer, 'tblAbuseReports', 'reportID') === 'live', 'live\'s report names live');
$srLiveNewRow = fetchRedirectRowById((int) $srLiveNew['row']['redirectID']);
srCheck('C', $srLiveNew['ok'] === true && $srLiveNewRow['siteCopy'] === 'live' && $srLiveNewRow['shortLinkBase'] === 'https://qrmy.test', 'live\'s new code names live and keeps its address');

srAs('alpha');
$srAlphaAfter = srWriteEverything($srAdmin, 'alphaafter');
logError('warning', 'Integration alpha-after error line', '');
$srAlphaNew = srMakeCode('alpha', $srMemberID, 'https://example.com/alpha-after');
srCheck('C', srNewestCopy($srServer, 'tblActivityLog', 'activityID') === 'alpha' && srNewestCopy($srServer, 'tblAdminAuditLog', 'auditID') === 'alpha' && srNewestCopy($srServer, 'tblErrorLog', 'errorID') === 'alpha', 'alpha\'s log lines name alpha');
$srAlphaRow = null;
if ($srAlphaNew['ok'] === true) {
    $srAlphaRow = fetchRedirectRowById((int) $srAlphaNew['row']['redirectID']);
}
srCheck('C', $srAlphaRow !== null && $srAlphaRow['siteCopy'] === 'alpha' && $srAlphaRow['shortLinkBase'] === 'https://alpha.qrmy.test', 'alpha\'s new code names alpha and keeps alpha\'s short-link address');

// 🖨️ Printed from the stored address, whatever the setting says later.
$srServer->query("UPDATE `tblQRRedirects` SET `syncState` = 'active' WHERE `redirectID` IN (" . (int) $srLiveNewRow['redirectID'] . ', ' . (int) ($srAlphaRow['redirectID'] ?? 0) . ', ' . (int) $srLiveRow['redirectID'] . ')');
setConfig('dynamic_redirect_base_url', 'https://changed-later.qrmy.test');
srAs('alpha');
dynamicQrPayloadPermit('grant', (string) $srAlphaRow['redirectUUID']);
$srPrinted = '';
try {
    $srPrinted = buildPayload_dynamic_url(['redirect_uuid' => (string) $srAlphaRow['redirectUUID']]);
} catch (\Throwable $srError) {
    $srPrinted = 'refused: ' . $srError->getMessage();
}
srCheck('C', $srPrinted === 'https://alpha.qrmy.test/' . $srAlphaRow['shortCode'], 'alpha\'s code is printed from the address it was made with, after alpha\'s setting changed (' . $srPrinted . ')');
srCheck('C', dynamicQrPublicView(fetchRedirectRowById((int) $srAlphaRow['redirectID']))['short_url'] === 'https://alpha.qrmy.test/' . $srAlphaRow['shortCode'], '...and shown with it');
srAs('live');
dynamicQrPayloadPermit('grant', (string) $srLiveRow['redirectUUID']);
$srPrintedOld = '';
try {
    $srPrintedOld = buildPayload_dynamic_url(['redirect_uuid' => (string) $srLiveRow['redirectUUID']]);
} catch (\Throwable $srError) {
    $srPrintedOld = 'refused: ' . $srError->getMessage();
}
srCheck('C', $srPrintedOld === 'https://qrmy.test/' . $srLiveRow['shortCode'], 'a code made before the upgrade is still printed from live\'s setting, as before (' . $srPrintedOld . ')');

srAs('unknown');
$srUnknownWrites = srWriteEverything($srAdmin, 'unknownafter');
srCheck('C', srNewestCopy($srServer, 'tblActivityLog', 'activityID') === 'unknown', 'an unknown copy\'s log lines say "unknown"');
srCheck('C', $srUnknownWrites['report']['stored'] === false && $srUnknownWrites['email'] === false, 'an unknown copy files no report and queues no email');
srCheck('C', srCount($srServer, "SELECT COUNT(*) FROM `tblQRRedirects` WHERE `siteCopy` = 'unknown'") === 0 && dynamicQrReserveRow($srMemberID, 'https://example.com/unknown')['ok'] === false, 'an unknown copy makes no code');

// ==============================================================================
// D. Another copy's code is never changed or drawn
// ==============================================================================
echo PHP_EOL . 'D. Another copy\'s code' . PHP_EOL;
srAs('live');
$srLiveChangesAlpha = dynamicQrChangeForOwner($srMemberID, (string) $srAlphaRow['redirectUUID'], ['active' => false]);
srCheck('D', $srLiveChangesAlpha['ok'] === false && $srLiveChangesAlpha['errorCode'] === 'MADE_ON_OTHER_SITE' && $srLiveChangesAlpha['httpCode'] === 409 && str_contains((string) $srLiveChangesAlpha['message'], 'alpha test site'), 'live refuses to change alpha\'s code (409 MADE_ON_OTHER_SITE)');
$srLiveDrawsAlpha = dynamicQrDrawPictureForOwner($srMemberID, (string) $srAlphaRow['redirectUUID'], 'png');
srCheck('D', $srLiveDrawsAlpha['ok'] === false && $srLiveDrawsAlpha['errorCode'] === 'MADE_ON_OTHER_SITE', 'live refuses to draw alpha\'s code');
dynamicQrPayloadPermit('grant', (string) $srAlphaRow['redirectUUID']);
$srLivePrintsAlpha = '';
try {
    $srLivePrintsAlpha = buildPayload_dynamic_url(['redirect_uuid' => (string) $srAlphaRow['redirectUUID']]);
} catch (\Throwable $srError) {
    $srLivePrintsAlpha = 'refused: ' . $srError->getMessage();
}
srCheck('D', str_starts_with($srLivePrintsAlpha, 'refused: ') && str_contains($srLivePrintsAlpha, 'alpha test site'), 'the picture\'s text itself refuses alpha\'s code on live (second lock)');
srAs('alpha');
$srAlphaChangesLive = dynamicQrChangeForOwner($srMemberID, (string) $srLiveNewRow['redirectUUID'], ['active' => false]);
srCheck('D', $srAlphaChangesLive['errorCode'] === 'MADE_ON_OTHER_SITE' && str_contains((string) $srAlphaChangesLive['message'], 'the live site'), 'alpha refuses to change live\'s code');
srCheck('D', dynamicQrDrawPictureForOwner($srMemberID, (string) $srLiveNewRow['redirectUUID'], 'png')['errorCode'] === 'MADE_ON_OTHER_SITE', 'alpha refuses to draw live\'s code');
srCheck('D', srCount($srServer, "SELECT COUNT(*) FROM `tblQRRedirects` WHERE `isActive` = 1 AND `redirectID` IN (?, ?)", 'ii', [(int) $srAlphaRow['redirectID'], (int) $srLiveNewRow['redirectID']]) === 2, 'neither code was switched off');

$srList = dynamicQrMemberListCodes($srMemberID, 50, 0);
$srListCopies = [];
foreach ((array) $srList as $srListed) {
    $srListCopies[] = siteCopyRowCopyOf($srListed);
}
sort($srListCopies);
srCheck('D', $srListCopies === ['alpha', 'live', 'live'], 'the member\'s list holds every code with where it was made (' . implode(', ', $srListCopies) . ')');

srAs('beta');
$srOwnSql = siteCopyRowOwnSql();
srCheck('D', srCount($srServer, 'SELECT COUNT(*) FROM `tblQRRedirects` WHERE `ownerUserID` = ?' . $srOwnSql['sql'], 'i' . $srOwnSql['types'], array_merge([$srMemberID], $srOwnSql['params'])) === 0, 'beta\'s own-copy condition finds none of live\'s or alpha\'s codes');
srAs('alpha');
$srOwnSql = siteCopyRowOwnSql();
srCheck('D', srCount($srServer, 'SELECT COUNT(*) FROM `tblQRRedirects` WHERE `ownerUserID` = ?' . $srOwnSql['sql'], 'i' . $srOwnSql['types'], array_merge([$srMemberID], $srOwnSql['params'])) === 1, 'alpha\'s finds only alpha\'s code');

// ==============================================================================
// E. Round 28 L2: a test site's own code is settled there (decision 0078)
// ==============================================================================
echo PHP_EOL . 'E. Round 28 L2: a test site settles its own codes' . PHP_EOL;
$srAlphaCode = (int) srRow($srServer, "SELECT `redirectID` FROM `tblQRRedirects` WHERE `siteCopy` = 'alpha' ORDER BY `redirectID` LIMIT 1")['redirectID'];
$srLiveCode  = (int) srRow($srServer, "SELECT `redirectID` FROM `tblQRRedirects` WHERE `siteCopy` = 'live' AND `ownerUserID` = ? ORDER BY `redirectID` LIMIT 1", 'i', [$srMemberID])['redirectID'];
srAs('alpha');
srCheck('E', $srAlphaCode > 0 && siteCopyCodeActionRefusal($srAlphaCode) === '', 'alpha may suspend, lift or settle the code made on alpha (a real member\'s)');
srCheck('E', $srLiveCode > 0 && str_contains(siteCopyCodeActionRefusal($srLiveCode), 'decision 0078'), 'alpha still refuses the same member\'s live code');
srAs('beta');
srCheck('E', str_contains(siteCopyCodeActionRefusal($srAlphaCode), 'decision 0078'), 'beta cannot act on alpha\'s code');
srAs('live');
srCheck('E', siteCopyCodeActionRefusal($srLiveCode) === '', 'live acts on its own code as before');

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
echo '  NOT RUN: a real browser; a real Go2My.Link call; a real server folder named alpha (the copy is pretended here, as the other copy tests do)' . PHP_EOL;

if ($srAllPassed) {
    exit(0);
}
exit(1);
