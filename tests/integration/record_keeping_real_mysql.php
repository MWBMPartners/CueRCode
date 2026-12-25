<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: records are kept, details are not (#237)
 * ==============================================================================
 *
 * Path: tests/integration/record_keeping_real_mysql.php
 *
 * Decision 0120, against a real MySQL or MariaDB server:
 *   A. everything that lets somebody in (a session, an API key, a password-reset
 *      link, an email-check link, an emailed sign-in request) works while it is
 *      live and is REFUSED once it is flagged as ended, though the record stays;
 *   B. erasing an account keeps the records and leaves no internet address,
 *      browser name, key name or administrator's remark in any table; another
 *      account is untouched, and nothing of the erased one lets anybody in;
 *   C. the once-a-day clean-up empties addresses only in sessions and reset
 *      links that ended longer ago than the period, on live only, and a second
 *      run changes nothing;
 *   D. the hourly and daily counts are no longer removed;
 *   E. each switch-off writes its date, once, and one from before the upgrade
 *      stays "not known";
 *   F. a linked sign-in flagged as ended signs nobody in, is not listed, is
 *      not counted as a way in, and is not removed;
 *   G. accounts that never confirmed their address are emptied after the set
 *      number of days, and nobody else is.
 * It also runs A to D on a database without upgrades 0062 and 0063.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database, and refuses to run (exit 2)
 *    unless the name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_records CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/record_keeping_real_mysql.php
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

$rkSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function rkEnv(string $rkKey): string
{
    $rkValue = getenv('CUERCODE_IT_DB_' . $rkKey);
    if ($rkValue === false) {
        return '';
    }
    return $rkValue;
}

$rkBase = rkEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $rkBase) !== 1 || rkEnv('HOST') === '' || rkEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$rkDbName = $rkBase . '_records';
$rkPort   = rkEnv('PORT');
if ($rkPort === '') {
    $rkPort = '3306';
}
putenv('CUERCODE_DEV_SITE_COPY=live');

$rkConstants = [
    'DB_HOST'        => rkEnv('HOST'),
    'DB_PORT'        => (int) $rkPort,
    'DB_USER'        => rkEnv('USER'),
    'DB_PASS'        => rkEnv('PASS'),
    'DB_NAME'        => $rkDbName,
    'ENCRYPTION_KEY' => bin2hex(random_bytes(32)),
];
foreach ($rkConstants as $rkConstant => $rkValue) {
    define($rkConstant, $rkValue);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$rkDb = new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);
$rkDb->query("SET time_zone = '+00:00'");
$rkDb->query('DROP DATABASE IF EXISTS `' . $rkDbName . '`');
$rkDb->query('CREATE DATABASE `' . $rkDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$rkDb->select_db($rkDbName);
foreach (['install.sql', 'seed_data.sql'] as $rkSqlFile) {
    $rkDb->multi_query((string) file_get_contents($rkSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $rkSqlFile));
    do {
        $rkStored = $rkDb->store_result();
        if ($rkStored instanceof mysqli_result) {
            $rkStored->free();
        }
    } while ($rkDb->more_results() && $rkDb->next_result());
}

// 🍪 A browser session for this process, before anything is printed.
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_save_path(sys_get_temp_dir());
session_start();

require_once $rkSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
foreach (['fn_migrations.php', 'fn_auth.php', 'fn_oauth.php', 'fn_encryption.php', 'fn_api_auth.php', 'fn_api_keys.php', 'fn_api_account.php', 'fn_no_script_route.php', 'fn_link_checks.php', 'fn_dynamic_qr_member.php', 'fn_go2mylink.php', 'fn_code_retention.php', 'fn_record_keeping.php', 'fn_api_redirects.php', 'fn_admin.php', 'fn_admin_plans.php'] as $rkFile) {
    require_once CUERCODE_FUNCTIONS_DIR . $rkFile;
}

$rkFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function rkCheck(bool $rkPassed, string $rkWhat): void
{
    if ($rkPassed) {
        echo '    ok   ' . $rkWhat . PHP_EOL;
    } else {
        $GLOBALS['rkFailed']++;
        echo '    FAIL ' . $rkWhat . PHP_EOL;
    }
}

/**
 * 🔢 One number from the database.
 */
function rkCount(string $rkSql): int
{
    return (int) $GLOBALS['rkDb']->query($rkSql)->fetch_row()[0];
}

/**
 * 🔤 The first row of a query ([] when there is none).
 *
 * @return array<string, mixed>
 */
function rkRow(string $rkSql): array
{
    $rkFound = $GLOBALS['rkDb']->query($rkSql)->fetch_assoc();
    if (!is_array($rkFound)) {
        return [];
    }
    return $rkFound;
}

/**
 * 🔎 The tables in which this text is found anywhere.
 *
 * @return array<int, string>
 */
function rkFind(string $rkText): array
{
    $rkFound = [];
    foreach ($GLOBALS['rkDb']->query('SHOW TABLES')->fetch_all() as $rkTable) {
        $rkRows = $GLOBALS['rkDb']->query('SELECT * FROM `' . $rkTable[0] . '`')->fetch_all(MYSQLI_ASSOC);
        if (str_contains((string) json_encode($rkRows, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $rkText)) {
            $rkFound[] = $rkTable[0];
        }
    }
    return $rkFound;
}

/**
 * 👤 A confirmed account with everything that lets somebody in, each kept
 *    with this account's own address and browser name.
 *
 * @return array<string, mixed>
 */
function rkAccount(string $rkName, string $rkIp, string $rkBrowser): array
{
    $rkDb       = $GLOBALS['rkDb'];
    $rkPassword = 'Rk-pass-' . $rkName . '-1';
    $rkEmail    = $rkName . '@records.example.test';
    $rkStmt     = $rkDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `displayName`) VALUES (?, ?, 'active', NOW(), ?)");
    $rkStmt->execute([$rkEmail, password_hash($rkPassword, PASSWORD_DEFAULT), 'Name of ' . $rkName]);
    $rkId = (int) $rkStmt->insert_id;

    $rkMade = ['id' => $rkId, 'password' => $rkPassword, 'email' => $rkEmail, 'ip' => $rkIp, 'browser' => $rkBrowser];
    foreach (['session', 'oldSession'] as $rkOne) {
        $rkMade[$rkOne] = bin2hex(random_bytes(32));
        $rkDb->prepare('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `ipAddress`, `userAgent`, `expiresAt`) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))')
            ->execute([$rkMade[$rkOne], $rkId, $rkIp, $rkBrowser]);
    }
    $rkDb->query("UPDATE `tblUserSessions` SET `revokedAt` = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE `sessionID` = '" . $rkMade['oldSession'] . "'");

    $rkMade['key']  = 'cuercode_' . bin2hex(random_bytes(20));
    $rkMade['name'] = 'Key named by ' . $rkName;
    $rkDb->prepare("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`) VALUES (?, ?, ?, ?, '[\"generate\"]')")
        ->execute([hashAPIKey($rkMade['key']), substr($rkMade['key'], 0, 12), $rkMade['name'], $rkId]);

    foreach (['reset', 'usedReset'] as $rkOne) {
        $rkMade[$rkOne] = bin2hex(random_bytes(32));
        $rkDb->prepare('INSERT INTO `tblPasswordResets` (`userID`, `tokenHash`, `expiresAt`, `requestIP`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), ?)')
            ->execute([$rkId, hashToken($rkMade[$rkOne]), $rkIp]);
    }
    $rkDb->query("UPDATE `tblPasswordResets` SET `usedAt` = '2026-12-01 08:00:00' WHERE `tokenHash` = '" . hashToken($rkMade['usedReset']) . "'");
    $rkMade['verify'] = bin2hex(random_bytes(32));
    $rkDb->prepare('INSERT INTO `tblEmailVerifications` (`userID`, `tokenHash`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))')
        ->execute([$rkId, hashToken($rkMade['verify'])]);
    $rkMade['signIn'] = bin2hex(random_bytes(32));
    $rkDb->prepare("INSERT INTO `tblEmailSignInRequests` (`userID`, `tokenHash`, `bindingHash`, `requestIP`, `userAgent`, `status`, `expiresAt`) VALUES (?, ?, ?, ?, ?, 'waiting', DATE_ADD(NOW(), INTERVAL 15 MINUTE))")
        ->execute([$rkId, hashToken($rkMade['signIn']), hashToken('binding-' . $rkName), $rkIp, $rkBrowser]);
    $rkDb->prepare("INSERT INTO `tblLinkTrust` (`subjectType`, `subjectID`, `status`, `reason`, `grantedAt`) VALUES ('user', ?, 'trusted', ?, UTC_TIMESTAMP())")
        ->execute([$rkId, 'Remark about ' . $rkName]);

    return $rkMade;
}

/**
 * 🍪 Is this session token somebody signed in?
 */
function rkSignedIn(string $rkToken): bool
{
    $_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $rkToken;
    $rkUser = currentUser(false);
    unset($_SESSION[CUERCODE_SESSION_TOKEN_KEY]);
    return $rkUser !== null;
}

/**
 * 🔑 Does this API key work?
 */
function rkKeyWorks(string $rkKey): bool
{
    return validateAPIKey($rkKey)['valid'] === true;
}

/**
 * 🎫 Can this emailed sign-in link still be used?
 */
function rkSignInLinkWorks(string $rkToken): bool
{
    return noScriptSignInPreview($rkToken)['state'] === 'usable';
}

// 🧱 Parts A to D run twice: before upgrades 0062 and 0063 (this process
//    starts itself again with --before for that) and with every upgrade.
$rkBeforeDates = in_array('--before', $argv, true);
$rkUpgradesDir = migrationDefaultDirectory();
if ($rkBeforeDates) {
    $rkUpgradesDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_rk_' . bin2hex(random_bytes(6));
    mkdir($rkUpgradesDir, 0700);
    foreach ((array) glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $rkFile) {
        if (basename((string) $rkFile) < '0062') {
            copy((string) $rkFile, $rkUpgradesDir . DIRECTORY_SEPARATOR . basename((string) $rkFile));
        }
    }
}
$rkUpgraded = migrationRun(getDB(), 'apply', 'test', $rkUpgradesDir, migrationDefaultInstallSqlPath());
$rkWhich    = 'every upgrade is applied';
if ($rkBeforeDates) {
    foreach ((array) glob($rkUpgradesDir . DIRECTORY_SEPARATOR . '*.php') as $rkFile) {
        unlink((string) $rkFile);
    }
    rmdir($rkUpgradesDir);
    $rkWhich = 'every upgrade before 0062 is applied';
}
rkCheck($rkUpgraded['status'] === 'ok' && recordColumnReady('tblUsers', 'expiredAt') === !$rkBeforeDates, $rkWhich . ' (' . $rkUpgraded['status'] . ')');

// ------------------------------------------------------------------------
echo 'A. A kept record that has ended lets nobody in' . PHP_EOL;
$rkOne = rkAccount('flagged', '198.51.100.21', 'FlaggedBrowser/1.0');
rkCheck(rkSignedIn($rkOne['session']), 'a live session is signed in');
rkCheck(!rkSignedIn($rkOne['oldSession']), 'a session flagged as ended is not');
$rkDb->query("UPDATE `tblUserSessions` SET `revokedAt` = NOW() WHERE `sessionID` = '" . $rkOne['session'] . "'");
rkCheck(!rkSignedIn($rkOne['session']) && authLockLiveSessionForUser($rkOne['id'], $rkOne['session']) === false, 'nor is the same session once it is flagged, for reading or for changing anything');
$rkDb->query("UPDATE `tblUserSessions` SET `revokedAt` = NULL, `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `sessionID` = '" . $rkOne['session'] . "'");
rkCheck(!rkSignedIn($rkOne['session']), 'nor one that has run out');

rkCheck(rkKeyWorks($rkOne['key']), 'a live API key works');
$rkDb->query('UPDATE `tblAPIKeys` SET `isActive` = 0 WHERE `userID` = ' . $rkOne['id']);
rkCheck(!rkKeyWorks($rkOne['key']), 'one flagged as switched off does not');
$rkDb->query('UPDATE `tblAPIKeys` SET `isActive` = 1, `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `userID` = ' . $rkOne['id']);
rkCheck(!rkKeyWorks($rkOne['key']), 'nor one that has expired');

rkCheck(rkSignInLinkWorks($rkOne['signIn']), 'a live emailed sign-in link works');
foreach (['used', 'cancelled'] as $rkState) {
    $rkDb->query("UPDATE `tblEmailSignInRequests` SET `status` = '" . $rkState . "' WHERE `userID` = " . $rkOne['id']);
    rkCheck(!rkSignInLinkWorks($rkOne['signIn']) && noScriptSignInApprove($rkOne['signIn'], '198.51.100.21', 'x')['outcome'] === 'invalid', 'one flagged as ' . $rkState . ' does not');
}

$rkHashNow = rkRow('SELECT `passwordHash` FROM `tblUsers` WHERE `userID` = ' . $rkOne['id'])['passwordHash'];
$rkRefused = resetPasswordWithToken($rkOne['usedReset'], 'Another-Pass-77x!');
rkCheck($rkRefused['success'] === false && rkRow('SELECT `passwordHash` FROM `tblUsers` WHERE `userID` = ' . $rkOne['id'])['passwordHash'] === $rkHashNow, 'a reset link flagged as used changes no password (' . $rkRefused['errorCode'] . ')');
$rkWorked = resetPasswordWithToken($rkOne['reset'], 'Another-Pass-77x!');
rkCheck($rkWorked['success'] === true && resetPasswordWithToken($rkOne['reset'], 'Another-Pass-88x!')['success'] === false, 'a live one does, once (' . json_encode($rkWorked['errorCode']) . ')');

$rkDb->query("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`) VALUES ('waiting@records.example.test', '" . password_hash('Waiting-1', PASSWORD_DEFAULT) . "', 'pending')");
$rkWaiting = (int) $rkDb->insert_id;
foreach (['flagged', 'live'] as $rkState) {
    $rkToken = bin2hex(random_bytes(32));
    $rkDb->query('INSERT INTO `tblEmailVerifications` (`userID`, `tokenHash`, `expiresAt`) VALUES (' . $rkWaiting . ", '" . hashToken($rkToken) . "', DATE_ADD(NOW(), INTERVAL 1 HOUR))");
    if ($rkState === 'flagged') {
        $rkDb->query('UPDATE `tblEmailVerifications` SET `usedAt` = NOW() WHERE `userID` = ' . $rkWaiting);
    }
    $rkAnswer = verifyEmailToken($rkToken, 'Waiting-1');
    rkCheck($rkAnswer['success'] === ($rkState === 'live'), 'an email-check link that is ' . $rkState . ': ' . json_encode($rkAnswer['errorCode']));
}

// ------------------------------------------------------------------------
echo 'B. Erasing an account' . PHP_EOL;
$rkGone = rkAccount('erased', '203.0.113.77', 'ErasedBrowser/9.9');
$rkStay = rkAccount('staying', '192.0.2.55', 'StayingBrowser/3.3');
$rkDb->query('INSERT INTO `tblScanTotalRefreshes` (`userID`, `refreshHour`, `totalsAsked`) VALUES (' . $rkGone['id'] . ", '2026-01-01 10:00:00', 3)");
// 🗓️ Two codes of its own: one that expired and was emptied before, one with
//    a last day still to come.
$rkDb->query("INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `userID`, `qrPayload`, `qrOptions`, `keepRule`, `keepUntil`, `deletedAt`) SELECT '11111111-1111-4111-8111-111111111111', MIN(`typeID`), " . $rkGone['id'] . ", '', '{}', 'account', '2026-02-03 04:05:06', '2026-02-03 04:06:00' FROM `tblQRCodeTypes`");
$rkDb->query("INSERT INTO `tblQRCodes` (`qrUUID`, `qrTypeID`, `userID`, `qrPayload`, `qrOptions`, `keepRule`, `keepUntil`) SELECT '22222222-2222-4222-8222-222222222222', MIN(`typeID`), " . $rkGone['id'] . ", 'secret contents', '{}', 'account', DATE_ADD(NOW(), INTERVAL 9 DAY) FROM `tblQRCodeTypes`");
$rkKept = ['tblQRCodes', 'tblUserSessions', 'tblAPIKeys', 'tblPasswordResets', 'tblEmailVerifications', 'tblEmailSignInRequests', 'tblLinkTrust', 'tblScanTotalRefreshes', 'tblUsers'];
$rkBefore = [];
foreach ($rkKept as $rkTable) {
    $rkBefore[$rkTable] = rkCount('SELECT COUNT(*) FROM `' . $rkTable . '`');
}
$rkDb->query('INSERT INTO `tblPasswordResets` (`userID`, `tokenHash`, `expiresAt`, `requestIP`) VALUES (' . $rkGone['id'] . ", '" . hashToken('ran-out') . "', DATE_SUB(NOW(), INTERVAL 1 DAY), NULL)");
$rkBefore['tblPasswordResets']++;
rkCheck(rkSignedIn($rkGone['session']) && rkKeyWorks($rkGone['key']) && rkSignInLinkWorks($rkGone['signIn']), 'before: its session, key and sign-in link all work');
// 📝 Real activity lines, written the way the site writes them: by the signed-in
//    person, and about them. Then the erasure runs in the same "request".
$_SERVER['REMOTE_ADDR']              = $rkGone['ip'];
$_SERVER['HTTP_USER_AGENT']          = $rkGone['browser'];
$_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $rkGone['session'];
logActivity('rk_by_them', 'Something they did');
unset($_SESSION[CUERCODE_SESSION_TOKEN_KEY]);
logActivity('rk_about_them', 'Something about them', 'user', $rkGone['id']);
$_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $rkGone['session'];
rkCheck(rkCount("SELECT COUNT(*) FROM `tblActivityLog` WHERE `requestIP` = '" . $rkGone['ip'] . "' AND (`userID` = " . $rkGone['id'] . " OR `entityID` = " . $rkGone['id'] . ')') === 2, 'before: two activity lines hold its address');
// 🚨 #237: and lines of the real error logger, from its page and from its key.
logError('warning', 'rk_error_by_them', 'Something went wrong for them');
requestActorApiAuth(['authenticated' => true, 'method' => 'api_key', 'apiKeyId' => 1, 'apiKeyUserId' => $rkGone['id']]);
logError('warning', 'rk_error_by_key', 'Something went wrong for their app');
requestActorApiAuth(null, true);
$_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $rkStay['session'];
$_SERVER['REMOTE_ADDR']               = $rkStay['ip'];
$_SERVER['HTTP_USER_AGENT']           = $rkStay['browser'];
logError('warning', 'rk_error_by_other', 'Something went wrong for somebody else');
$_SESSION[CUERCODE_SESSION_TOKEN_KEY] = $rkGone['session'];
$_SERVER['REMOTE_ADDR']               = $rkGone['ip'];
$_SERVER['HTTP_USER_AGENT']           = $rkGone['browser'];
rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` LIKE 'rk\\_error\\_by\\_%' AND `userID` = " . $rkGone['id'] . " AND `requestIP` = '" . $rkGone['ip'] . "' AND `userAgent` = '" . $rkGone['browser'] . "' AND `requestHeaders` LIKE '%ErasedBrowser%'") === 2, 'before: two error lines name the account and hold its address and browser name');
$rkRefusedErase = eraseUserAccount($rkGone['id'], 'not the password', true, 'switch_off');
rkCheck($rkRefusedErase['success'] === false && activityLogOmitVisitorDetails() === false, 'an erasure that is refused leaves later lines as they were');
$rkErased = eraseUserAccount($rkGone['id'], $rkGone['password'], true, 'switch_off');
logError('warning', 'rk_error_after', 'A later error of the same request');
rkCheck($rkErased['success'] === true, 'the account is erased (' . json_encode($rkErased['errorCode']) . ')');
logActivity('rk_after', 'A later line of the same request', 'user', $rkGone['id']);
unset($_SESSION[CUERCODE_SESSION_TOKEN_KEY], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);
activityLogOmitVisitorDetails(false);
rkCheck(rkCount("SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` IN ('rk_by_them', 'rk_about_them', 'account_erased', 'rk_after') AND `requestIP` IS NULL AND `userAgent` IS NULL") === 4, 'its activity lines, account_erased and any later line have no address or browser name');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` IN ('rk_error_by_them', 'rk_error_by_key', 'rk_error_after') AND `requestIP` IS NULL AND `userAgent` IS NULL AND `requestHeaders` IS NULL AND `errorDetail` <> ''") === 3, 'its error lines, and a later one, have no address, browser name or headers, and still say what went wrong');
if (!$rkBeforeDates) {
    rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` IN ('rk_error_by_them', 'rk_error_by_key') AND `detailsRemovedAt` IS NOT NULL") === 2, 'and the date that was done');
}
rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` = 'rk_error_by_other' AND `userID` = " . $rkStay['id'] . " AND `requestIP` = '" . $rkStay['ip'] . "' AND `userAgent` = '" . $rkStay['browser'] . "' AND `requestHeaders` IS NOT NULL") === 1, 'another account\'s error line is untouched');
foreach ($rkKept as $rkTable) {
    rkCheck(rkCount('SELECT COUNT(*) FROM `' . $rkTable . '`') === $rkBefore[$rkTable], $rkTable . ': every record is still there');
}
foreach (['internet address' => $rkGone['ip'], 'browser name' => $rkGone['browser'], 'key name' => $rkGone['name'], 'email address' => $rkGone['email'], 'name' => 'Name of erased', 'administrator\'s remark' => 'Remark about erased'] as $rkWhat => $rkText) {
    $rkWhere = rkFind($rkText);
    rkCheck($rkWhere === [], 'its ' . $rkWhat . ' is in no table ' . implode(', ', $rkWhere));
}
rkCheck(!rkSignedIn($rkGone['session']) && !rkSignedIn($rkGone['oldSession']), 'none of its sessions is signed in');
rkCheck(!rkKeyWorks($rkGone['key']), 'its API key does not work');
rkCheck(!rkSignInLinkWorks($rkGone['signIn']) && rkRow('SELECT `status` FROM `tblEmailSignInRequests` WHERE `userID` = ' . $rkGone['id'])['status'] === 'cancelled', 'its emailed sign-in link does not');
rkCheck(resetPasswordWithToken($rkGone['reset'], 'Another-Pass-77x!')['success'] === false && verifyEmailToken($rkGone['verify'], $rkGone['password'])['success'] === false, 'nor do its reset and email-check links');
rkCheck(rkCount('SELECT COUNT(*) FROM `tblPasswordResets` WHERE `userID` = ' . $rkGone['id'] . ' AND `usedAt` IS NULL AND `expiresAt` > NOW()') === 0
    && rkCount("SELECT COUNT(*) FROM `tblPasswordResets` WHERE `tokenHash` = '" . hashToken('ran-out') . "' AND `usedAt` IS NULL") === 1 && rkCount("SELECT COUNT(*) FROM `tblPasswordResets` WHERE `userID` = " . $rkGone['id'] . " AND `usedAt` = '2026-12-01 08:00:00'") === 1, 'a link that had ended before keeps the date it ended, and one that had run out is not marked as used');
$rkCodes = $rkDb->query('SELECT `qrPayload`, `keepUntil`, `deletedAt` FROM `tblQRCodes` WHERE `userID` = ' . $rkGone['id'] . ' ORDER BY `qrUUID`')->fetch_all(MYSQLI_ASSOC);
rkCheck($rkCodes[0] === ['qrPayload' => '', 'keepUntil' => '2026-02-03 04:05:06', 'deletedAt' => '2026-02-03 04:06:00'], 'a code that had expired keeps the dates it expired and was deleted');
rkCheck($rkCodes[1]['qrPayload'] === '' && $rkCodes[1]['keepUntil'] === null && $rkCodes[1]['deletedAt'] !== null, 'one that had not expired says only when it was deleted');
$rkOldEnd = rkRow("SELECT TIMESTAMPDIFF(HOUR, `revokedAt`, NOW()) AS `hours` FROM `tblUserSessions` WHERE `sessionID` = '" . $rkGone['oldSession'] . "'");
rkCheck((int) $rkOldEnd['hours'] >= 71, 'and so does a session');
rkCheck(rkRow("SELECT `status` FROM `tblLinkTrust` WHERE `subjectID` = " . $rkGone['id'])['status'] === 'removed', 'its trust is flagged as removed');
rkCheck(rkSignedIn($rkStay['session']) && rkKeyWorks($rkStay['key']) && rkSignInLinkWorks($rkStay['signIn']), 'another account\'s session, key and link still work');
rkCheck(rkFind($rkStay['ip']) !== [] && rkFind($rkStay['name']) === ['tblAPIKeys'] && rkFind('Remark about staying') === ['tblLinkTrust'], 'and keep their details');

// ------------------------------------------------------------------------
echo 'C. The once-a-day clean-up' . PHP_EOL;
/**
 * 🎫 A session that ended so many days ago, in one of two ways.
 */
function rkEndedSession(int $rkUser, int $rkDays, bool $rkRevoked): string
{
    $rkToken = bin2hex(random_bytes(32));
    $rkEnd   = 'DATE_SUB(NOW(), INTERVAL ' . $rkDays . ' DAY)';
    if ($rkRevoked) {
        $GLOBALS['rkDb']->query("INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `ipAddress`, `userAgent`, `expiresAt`, `revokedAt`) VALUES ('" . $rkToken . "', " . $rkUser . ", '192.0.2.99', 'OldBrowser', DATE_ADD(NOW(), INTERVAL 5 DAY), " . $rkEnd . ')');
    } else {
        $GLOBALS['rkDb']->query("INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `ipAddress`, `userAgent`, `expiresAt`) VALUES ('" . $rkToken . "', " . $rkUser . ", '192.0.2.99', 'OldBrowser', " . $rkEnd . ')');
    }
    return $rkToken;
}
/**
 * 🔎 Does this session still have its address?
 */
function rkHasDetails(string $rkToken): bool
{
    $rkFound = rkRow("SELECT `ipAddress`, `userAgent` FROM `tblUserSessions` WHERE `sessionID` = '" . $rkToken . "'");
    return $rkFound['ipAddress'] !== null && $rkFound['userAgent'] !== null;
}
$rkOldRevoked = rkEndedSession($rkStay['id'], 91, true);
$rkOldRunOut  = rkEndedSession($rkStay['id'], 91, false);
$rkNewRevoked = rkEndedSession($rkStay['id'], 89, true);
$rkDb->query('INSERT INTO `tblPasswordResets` (`userID`, `tokenHash`, `expiresAt`, `usedAt`, `requestIP`) VALUES '
    . '(' . $rkStay['id'] . ", '" . hashToken('old') . "', DATE_SUB(NOW(), INTERVAL 91 DAY), NULL, '192.0.2.98'), "
    . '(' . $rkStay['id'] . ", '" . hashToken('new') . "', DATE_SUB(NOW(), INTERVAL 89 DAY), NULL, '192.0.2.97')");
// 👤 An account erased by an earlier version, which left these behind.
$rkDb->query("INSERT INTO `tblUsers` (`email`, `status`, `erasedAt`) VALUES ('deleted-x@deleted.invalid', 'deleted', NOW())");
$rkOlderErased = (int) $rkDb->insert_id;
$rkLeftBehind  = rkEndedSession($rkOlderErased, 1, true);
$rkDb->query("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `isActive`) VALUES (REPEAT('b', 64), 'cuercode_bbb', 'Left behind name', " . $rkOlderErased . ", '[]', 0)");

rkCheck(recordKeepingRun('alpha')['skipped'] === 'not_live' && recordKeepingRun('unknown')['skipped'] === 'not_live' && rkHasDetails($rkOldRevoked), 'a test site, or a copy that cannot tell which it is, changes nothing');
rkCheck(recordKeepingIsDue('alpha') === false, 'and it is never due there');
getDB()->query('SET timestamp = ' . (time() + 8000));
$rkClock = recordKeepingRun('live');
getDB()->query('SET timestamp = DEFAULT');
rkCheck($rkClock['skipped'] === 'clock' && rkHasDetails($rkOldRevoked), 'nor does live while the clocks disagree');

$rkLive = rkRow("SELECT * FROM `tblUserSessions` WHERE `sessionID` = '" . $rkStay['session'] . "'");
$rkRows = rkCount('SELECT COUNT(*) FROM `tblUserSessions`');
$rkRun  = recordKeepingRun('live', 1);
rkCheck($rkRun['ok'] && !$rkRun['more'] && $rkRun['done'] === ['erased_sessions' => 1, 'erased_key_names' => 1, 'ended_sessions' => 2, 'ended_reset_links' => 1, 'ended_sign_in_requests' => 0, 'api_rate_marks' => 0, 'no_script_marks' => 0, 'unconfirmed_accounts' => 0, 'retry_labels' => 0, 'app_references' => 0], 'it empties what is due, one at a time: ' . json_encode($rkRun));
rkCheck(!rkHasDetails($rkOldRevoked) && !rkHasDetails($rkOldRunOut), 'a session that ended 91 days ago, either way, has no address or browser name');
rkCheck(rkHasDetails($rkNewRevoked), 'one that ended 89 days ago keeps them');
rkCheck(rkRow("SELECT * FROM `tblUserSessions` WHERE `sessionID` = '" . $rkStay['session'] . "'") === $rkLive, 'a live one is untouched');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblPasswordResets` WHERE `requestIP` = '192.0.2.98'") === 0 && rkCount("SELECT COUNT(*) FROM `tblPasswordResets` WHERE `requestIP` = '192.0.2.97'") === 1, 'the same for reset links');
rkCheck(!rkHasDetails($rkLeftBehind) && rkFind('Left behind name') === [], 'what an earlier version left behind for an erased account is gone');
rkCheck(rkCount('SELECT COUNT(*) FROM `tblUserSessions`') === $rkRows, 'and no record was removed');
rkCheck(array_sum(recordKeepingRun('live')['done']) === 0, 'a second run changes nothing');
$rkDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('activity_visitor_details_retention_days', '10', 'integer') ON DUPLICATE KEY UPDATE `settingValue` = '10'");
rkCheck(recordKeepingIsDue('live') === true && recordKeepingIsDue('live') === false, 'it is due once a day');
$rkDb->query("UPDATE `tblHumanCheckState` SET `checkedAt` = DATE_SUB(NOW(), INTERVAL 25 HOUR) WHERE `stateKey` LIKE '%record_keeping_ran'");
rkCheck(recordKeepingIsDue('live') === true, 'and again the next day');
codeRetentionNote(CUERCODE_JOB_RECORD_KEEPING_KEY, CUERCODE_RECORD_KEEPING_NOTE_MORE, 'live');
rkCheck(recordKeepingIsDue('live') === true, 'or the next minute while there is more to do');

// ------------------------------------------------------------------------
echo 'D. Counts are kept' . PHP_EOL;
dynamicQrTakeScanTotalPlace($rkStay['id'], 5);
$rkDb->query("INSERT INTO `tblGo2MyLinkCallHours` (`callHour`, `calls`) VALUES ('2026-01-01 10:00:00', 4)");
go2mylinkPaceNoteHour(false);
rkCheck(rkCount("SELECT COUNT(*) FROM `tblScanTotalRefreshes` WHERE `refreshHour` = '2026-01-01 10:00:00'") === 1, 'an old hour of scan totals is still there after a new one is counted');
rkCheck(rkCount('SELECT COUNT(*) FROM `tblGo2MyLinkCallHours`') === 2, 'and an old hour of calls to Go2My.Link');

// ------------------------------------------------------------------------
echo 'D2. Old records lose their personal details and stay (stage 3)' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_email.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_url_reputation.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_changes.php';
/**
 * 🔎 One value.
 */
function rkValue(string $rkSql): mixed
{
    return array_values(rkRow($rkSql))[0];
}
/**
 * 🧽 Does every one of these records say when it was emptied? (Before upgrade
 *    0062 there is no such date.)
 */
function rkDated(string $rkTable, string $rkWhere): bool
{
    if ($GLOBALS['rkBeforeDates']) {
        return true;
    }
    return rkCount('SELECT COUNT(*) FROM `' . $rkTable . '` WHERE ' . $rkWhere . ' AND `detailsRemovedAt` IS NULL') === 0;
}
$rkEmail = static function (string $rkTo, string $rkState, int $rkTries, int $rkDays) use ($rkDb): int {
    $rkDb->query('INSERT INTO `tblEmailQueue` (`toAddress`, `toName`, `templateKey`, `paramsJSON`, `subject`, `status`, `attempts`, `lastError`, `createdAt`, `updatedAt`) VALUES '
        . "('" . $rkTo . "', 'Olga Old', 'receipt', '{\"a\":1}', 'Olga subject', '" . $rkState . "', " . $rkTries . ", 'Olga error', DATE_SUB(NOW(), INTERVAL " . $rkDays . ' DAY), DATE_SUB(NOW(), INTERVAL ' . $rkDays . ' DAY))');
    return (int) $rkDb->insert_id;
};
$rkSent    = $rkEmail('olga@old.example.test', 'sent', 1, 31);
$rkErased  = $rkEmail('deleted-7@deleted.invalid', 'sent', 1, 31);
$rkGaveUp  = $rkEmail('olga@old.example.test', 'failed', 5, 91);
$rkFresh   = $rkEmail('new@old.example.test', 'sent', 1, 29);
$rkTryAgain = $rkEmail('wait@old.example.test', 'failed', 2, 400);
if (!$rkBeforeDates) {
    // 👋 Emptied when its account was erased, but for a placeholder and the subject.
    $rkDb->query('UPDATE `tblEmailQueue` SET `detailsRemovedAt` = \'2026-12-01 00:00:00\' WHERE `emailID` = ' . $rkErased);
}
$rkUpdated = rkValue('SELECT `updatedAt` FROM `tblEmailQueue` WHERE `emailID` = ' . $rkSent);
$rkAll     = rkCount('SELECT COUNT(*) FROM `tblEmailQueue`');
rkCheck(emptyFinishedEmailQueueRows(30, 1) === 1 && emptyFinishedEmailQueueRows(30, 500) === 1 && emptyGivenUpEmailQueueRows(90, 500) === 1, 'emails: the old finished ones are emptied, at most as many as asked for');
rkCheck(emptyFinishedEmailQueueRows(30, 500) === 0 && emptyGivenUpEmailQueueRows(90, 500) === 0 && rkCount('SELECT COUNT(*) FROM `tblEmailQueue`') === $rkAll, 'a second run changes nothing, and no record was removed');
foreach ([$rkSent => 'sent', $rkErased => 'sent', $rkGaveUp => 'failed'] as $rkId => $rkState) {
    $rkNow = rkRow('SELECT * FROM `tblEmailQueue` WHERE `emailID` = ' . $rkId);
    rkCheck([$rkNow['toAddress'], $rkNow['toName'], $rkNow['subject'], $rkNow['paramsJSON'], $rkNow['lastError'], $rkNow['status'], $rkNow['templateKey']] === ['', null, '', null, null, $rkState, 'receipt'] && rkDated('tblEmailQueue', '`emailID` = ' . $rkId), 'emptied: only the kind of email, how it ended and its dates are left (' . $rkState . ')');
}
rkCheck(rkValue('SELECT `updatedAt` FROM `tblEmailQueue` WHERE `emailID` = ' . $rkSent) === $rkUpdated, 'when the email ended can still be read');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblEmailQueue` WHERE `emailID` IN (" . $rkFresh . ', ' . $rkTryAgain . ") AND `toName` = 'Olga Old' AND `paramsJSON` IS NOT NULL") === 2, 'a recent one, and an old one still waiting for another try, are untouched');

// 📋 The activity log's email entries, among other entries.
$rkEntry = static function (string $rkType, string $rkEntity, string $rkDetail, int $rkDays) use ($rkDb): int {
    $rkDb->prepare("INSERT INTO `tblActivityLog` (`activityType`, `entityType`, `activityDetail`, `additionalData`, `requestIP`, `userAgent`, `createdAt`) VALUES (?, ?, ?, '{\"to\":\"olga@old.example.test\"}', '192.0.2.77', 'OlgaBrowser', DATE_SUB(NOW(), INTERVAL ? DAY))")
        ->execute([$rkType, $rkEntity, $rkDetail, $rkDays]);
    return (int) $rkDb->insert_id;
};
$rkDb->query('DELETE FROM `tblActivityLog`');
$rkLines = [
    'old1'   => $rkEntry('email_sent', 'email', 'To: olga@old.example.test | Subject: Hello | sent', 40),
    'other'  => $rkEntry('email_sent', 'user', 'To: olga@old.example.test | not an email entry', 40),
    'old2'   => $rkEntry('email_sent', 'email', 'To: olga@old.example.test | Subject: Hello | refused olga@old.example.test', 39),
    'failed' => $rkEntry('email_failed', 'email', 'To: olga@old.example.test | Subject: Hello | failed', 39),
    'odd'    => $rkEntry('email_skipped', 'email', 'olga@old.example.test in another form', 38),
    // 👋 Its account was erased before: only the address was taken out then.
    'erased' => $rkEntry('email_sent', 'email', 'To: [address removed] | Subject: Hello | sent', 38),
    'new'    => $rkEntry('email_sent', 'email', 'To: olga@old.example.test | Subject: Hello | sent', 5),
    'late'   => $rkEntry('email_sent', 'email', 'To: olga@old.example.test | Subject: Hello | sent', 41),
];
$rkDb->query("DELETE FROM `tblSettings` WHERE `settingKey` IN ('activity_email_details_cleared_to', 'error_log_details_cleared_to')");
rkCheck(emptyOldEmailActivityRows(30, 90, 2) === 2 && emptyOldEmailActivityRows(30, 90, 2) === 2 && emptyOldEmailActivityRows(30, 90, 2) === 0, 'email entries: a few at a time, each once');
$rkText = static function (string $rkWhich) use ($rkLines): array {
    return array_values(rkRow('SELECT `activityDetail`, `requestIP`, `userAgent` FROM `tblActivityLog` WHERE `activityID` = ' . $rkLines[$rkWhich]));
};
rkCheck($rkText('old1') === ['[details removed]', null, null] && $rkText('old2') === $rkText('old1') && $rkText('odd') === $rkText('old1') && $rkText('erased') === $rkText('old1'), 'the whole text is gone (address, subject, outcome), and so are the internet address and browser name');
rkCheck(rkValue('SELECT GROUP_CONCAT(`activityType` ORDER BY `activityID`) FROM `tblActivityLog` WHERE `activityID` IN (' . $rkLines['old1'] . ', ' . $rkLines['odd'] . ')') === 'email_sent,email_skipped', 'that an email was sent or skipped stays');
rkCheck(rkDated('tblActivityLog', '`activityID` IN (' . $rkLines['old1'] . ', ' . $rkLines['old2'] . ', ' . $rkLines['odd'] . ')') && rkCount('SELECT COUNT(*) FROM `tblActivityLog` WHERE `additionalData` IS NOT NULL AND `activityID` IN (' . $rkLines['old1'] . ', ' . $rkLines['old2'] . ', ' . $rkLines['odd'] . ')') === 0, 'the extra data is gone too, and the entry says when');
rkCheck($rkText('failed')[1] === '192.0.2.77' && $rkText('new')[1] === '192.0.2.77' && $rkText('other')[1] === '192.0.2.77', 'a failed one keeps it for the longer time; a recent one and other entries are untouched');
rkCheck($rkText('late')[1] === '192.0.2.77', 'one written out of time order waits...');
$rkDb->query('UPDATE `tblActivityLog` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 95 DAY) WHERE `activityID` IN (' . $rkLines['new'] . ', ' . $rkLines['failed'] . ')');
rkCheck(emptyOldEmailActivityRows(30, 90, 500) === 3 && $rkText('late')[1] === null && rkCount('SELECT COUNT(*) FROM `tblActivityLog`') === 8, '...and is not missed; no entry was removed');

// ⚠️ The error log.
$rkDb->query('DELETE FROM `tblErrorLog`');
$rkFault = "INSERT INTO `tblErrorLog` (`errorSeverity`, `errorCode`, `errorTitle`, `errorDetail`, `errorBacktrace`, `requestURL`, `requestMethod`, `requestHeaders`, `requestIP`, `userAgent`, `userID`, `sessionID`, `fileName`, `lineNumber`, `additionalData`, `createdAt`) VALUES ('error', ?, ?, 'Olga', 'Olga', '/olga', 'GET', '{}', '192.0.2.77', 'OlgaBrowser', " . $rkStay['id'] . ", 'olga', '/a.php', 7, '{\"a\":\"olga\"}', DATE_SUB(NOW(), INTERVAL ? DAY))";
foreach ([['1062', 'A plain title', 91], ['1062', 'Uncaught Exception: Duplicate entry Olga', 91], ['1062', 'Fatal Error: Uncaught Olga', 91], ['E_WARNING', 'Undefined array key "Olga"', 91], ['E_ERROR', 'Fatal Error: Uncaught Olga', 91], [null, 'No code', 91], ['E_WARNING', 'A recent one', 89]] as $rkCase) {
    $rkDb->prepare($rkFault)->execute($rkCase);
}
rkCheck(emptyOldErrorLogRows(90, 4) === 4 && emptyOldErrorLogRows(90, 4) === 2 && emptyOldErrorLogRows(90, 4) === 0, 'error log: a few at a time, each once');
rkCheck(rkValue("SELECT GROUP_CONCAT(`errorTitle` ORDER BY `errorID` SEPARATOR '/') FROM `tblErrorLog`") === 'A plain title/Uncaught Exception/Fatal Error/E_WARNING/E_ERROR/No code/A recent one'
    && rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE COALESCE(`errorDetail`, `errorBacktrace`, `requestURL`, `requestHeaders`, `requestIP`, `userAgent`, `userID`, `sessionID`, `additionalData`) IS NULL AND `fileName` = '/a.php' AND `lineNumber` = 7") === 6 && rkValue("SELECT GROUP_CONCAT(COALESCE(`errorCode`, '-') ORDER BY `errorID`) FROM `tblErrorLog`") === '1062,1062,1062,E_WARNING,E_ERROR,-,E_WARNING'
    && rkDated('tblErrorLog', "`errorTitle` <> 'A recent one'"), 'only when, how serious, the title, the code and the place are left; a quoted message is cut from the title, and one that is only a message becomes the name of its code');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` = 'A recent one' AND `requestIP` = '192.0.2.77' AND `errorDetail` = 'Olga'") === 1, 'a recent one keeps everything');

// 🔗 Link checks, harmful addresses and the change history of a code.
$rkDb->query("INSERT INTO `tblQRRedirects` (`shortCode`, `destinationURL`, `ownerUserID`) VALUES ('rkStage3', 'https://live.example.test/', " . $rkStay['id'] . ')');
$rkLink = (int) $rkDb->insert_id;
foreach ([['safe', 8, 'olga-old'], ['safe', 6, 'olga-new'], ['waiting', 400, 'olga-wait']] as $rkCase) {
    $rkDecided = 'NULL';
    if ($rkCase[0] !== 'waiting') {
        $rkDecided = 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $rkCase[1] . ' DAY)';
    }
    $rkDb->query("INSERT INTO `tblLinkCheckQueue` (`redirectID`, `destinationURL`, `occasion`, `requestedByUserID`, `status`, `lastReason`, `decidedAt`) VALUES (" . $rkLink . ", 'https://" . $rkCase[2] . ".example.test/', 'change', " . $rkStay['id'] . ", '" . $rkCase[0] . "', 'checked', " . $rkDecided . ')');
}
rkCheck(linkCheckEmptyClosedEntries(5000, ['queueKeepDays' => 7]) === 1 && linkCheckEmptyClosedEntries(5000, ['queueKeepDays' => 7]) === 0, 'link checks: a finished one older than 7 days is emptied, once');
rkCheck(rkValue('SELECT GROUP_CONCAT(CONCAT(`status`, `destinationURL`) ORDER BY `queueID`) FROM `tblLinkCheckQueue` WHERE `redirectID` = ' . $rkLink) === 'safe,safehttps://olga-new.example.test/,waitinghttps://olga-wait.example.test/' && rkDated('tblLinkCheckQueue', "`destinationURL` = ''"), 'its outcome stays; a newer one and one still waiting are untouched');
rkCheck(linkCheckForgetClosedForErasedOwners(5000, $rkStay['id']) === 1 && rkValue("SELECT GROUP_CONCAT(`destinationURL` SEPARATOR '') FROM `tblLinkCheckQueue` WHERE `redirectID` = " . $rkLink) === 'https://olga-wait.example.test/', 'erasing its owner empties every finished one at once');
foreach ([[91, 90], [89, 88]] as $rkCase) {
    $rkDb->query("INSERT INTO `tblLinkSafetyHits` (`urlHash`, `destinationURL`, `provider`, `threatTypes`, `occasion`, `redirectID`, `userID`, `expiresAt`, `canonicalHash`, `pageHash`, `createdAt`) VALUES (REPEAT('a', 64), 'https://olga-bad.example.test/', 'webrisk', 'MALWARE', 'create', " . $rkLink . ', ' . $rkStay['id'] . ', DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $rkCase[1] . " DAY), REPEAT('b', 64), REPEAT('c', 64), DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . $rkCase[0] . ' DAY))');
}
rkCheck(urlReputationEmptyOldHits(90, 1000) === 1 && urlReputationEmptyOldHits(90, 1000) === 0, 'harmful addresses: one older than 90 days is emptied, once');
$rkHits = [rkRow('SELECT * FROM `tblLinkSafetyHits` ORDER BY `hitID` LIMIT 1'), rkRow('SELECT * FROM `tblLinkSafetyHits` ORDER BY `hitID` DESC LIMIT 1')];
rkCheck([$rkHits[0]['urlHash'], $rkHits[0]['destinationURL'], $rkHits[0]['userID'], $rkHits[0]['canonicalHash'], $rkHits[0]['pageHash'], $rkHits[0]['threatTypes']] === ['', '', null, null, null, 'MALWARE'] && $rkHits[1]['userID'] !== null && $rkHits[1]['pageHash'] !== null && rkDated('tblLinkSafetyHits', "`destinationURL` = ''"), 'no address, fingerprint or account is left in it, only what was found; a newer one is untouched');
$rkDb->query('INSERT INTO `tblDynamicCodeChangeHistory` (`redirectID`, `changeKind`, `leftAddressHash`, `changedAt`) VALUES '
    . '(' . $rkLink . ", 'address', REPEAT('d', 64), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 400 DAY)), (" . $rkLink . ", 'switch_off', NULL, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 400 DAY)), (" . $rkLink . ", 'address', REPEAT('e', 64), UTC_TIMESTAMP())");
rkCheck(dynamicQrEmptyOldChangeHistory() === 1 && dynamicQrEmptyOldChangeHistory() === 0 && rkCount('SELECT COUNT(*) FROM `tblDynamicCodeChangeHistory` WHERE `redirectID` = ' . $rkLink) === 3 && rkCount('SELECT COUNT(*) FROM `tblDynamicCodeChangeHistory` WHERE `leftAddressHash` IS NOT NULL') === 1 && rkDated('tblDynamicCodeChangeHistory', "`changeKind` = 'address' AND `leftAddressHash` IS NULL"), 'change history: the old fingerprint goes, once; every change stays');

// 📧 Emailed sign-in requests.
$rkDb->query("INSERT INTO `tblEmailSignInRequests` (`userID`, `tokenHash`, `bindingHash`, `requestIP`, `userAgent`, `status`, `expiresAt`) VALUES (" . $rkStay['id'] . ", REPEAT('1', 64), REPEAT('2', 64), '192.0.2.77', 'OlgaBrowser', 'used', DATE_SUB(NOW(), INTERVAL 25 HOUR)), (" . $rkStay['id'] . ", REPEAT('3', 64), REPEAT('4', 64), '192.0.2.77', 'OlgaBrowser', 'used', DATE_SUB(NOW(), INTERVAL 23 HOUR))");
rkCheck(recordKeepingRun('live')['done']['ended_sign_in_requests'] === 1 && recordKeepingRun('live')['done']['ended_sign_in_requests'] === 0
    && rkRow("SELECT `requestIP`, `userAgent`, `status` FROM `tblEmailSignInRequests` WHERE `tokenHash` = REPEAT('1', 64)") === ['requestIP' => '', 'userAgent' => '', 'status' => 'used']
    && rkCount("SELECT COUNT(*) FROM `tblEmailSignInRequests` WHERE `requestIP` = '192.0.2.77'") === 1 && rkDated('tblEmailSignInRequests', "`tokenHash` = REPEAT('1', 64)"), 'an emailed sign-in request is emptied a day after it ran out, once, and stays');

// 🧪 A test site's own queue job leaves all of this to live.
siteCopyValuesPretend('alpha');
$rkGateway = emailQueueDatabaseGateway();
siteCopyValuesPretend(null);
rkCheck([$rkGateway['purgeFinished'], $rkGateway['purgeGivenUp'], $rkGateway['purgeEmailLog'], $rkGateway['purgeErrorLog']] === array_fill(0, 4, 'emailQueueHousekeepingLiveOnly'), 'a test site empties none of them');

if (!$rkBeforeDates) {
    // 🔎 Upgrade 0069: the search goes to records that still hold an address.
    foreach ([
        'idx_email_queue_details' => "SELECT `emailID` FROM `tblEmailQueue` WHERE `status` IN ('sent', 'skipped') AND `toAddress` > '' AND `createdAt` < DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 500",
        'idx_link_queue_address'  => "SELECT `queueID` FROM `tblLinkCheckQueue` WHERE `destinationURL` = CONCAT('la1:', 'x')",
        'idx_safety_hit_address'  => "SELECT `hitID` FROM `tblLinkSafetyHits` WHERE `destinationURL` = CONCAT('la1:', 'x')",
    ] as $rkIndex => $rkSql) {
        rkCheck(str_contains((string) rkRow('EXPLAIN ' . $rkSql)['possible_keys'], $rkIndex), 'the search can use ' . $rkIndex);
    }
}

if ($rkBeforeDates) {
    // 🕰️ Old enough to be emptied, but there is nowhere to record it yet.
    $rkDb->query("INSERT INTO `tblUsers` (`email`, `status`, `createdAt`) VALUES ('early@records.example.test', 'pending', DATE_SUB(NOW(), INTERVAL 400 DAY))");
    rkCheck(recordKeepingRun('live')['done']['unconfirmed_accounts'] === 0 && rkFind('early@records.example.test') === ['tblUsers'] && recordUnconfirmedPrivacyDays() === null, 'before the upgrade no unconfirmed account is emptied, and the privacy page does not say so');
    $rkDb->query('DROP DATABASE `' . $rkDbName . '`');
    session_destroy();
    exit((int) ($rkFailed > 0));
}

// ------------------------------------------------------------------------
echo 'E. Dates of switching off' . PHP_EOL;
rkCheck(rkCount('SELECT COUNT(*) FROM `tblUserSessions` WHERE `userID` = ' . $rkGone['id'] . ' AND `detailsRemovedAt` IS NULL') === 0
    && rkCount('SELECT COUNT(*) FROM `tblPasswordResets` WHERE `userID` = ' . $rkGone['id'] . ' AND `detailsRemovedAt` IS NULL') === 0
    && rkCount('SELECT COUNT(*) FROM `tblEmailSignInRequests` WHERE `userID` = ' . $rkGone['id'] . ' AND `detailsRemovedAt` IS NULL') === 0, 'erasing dates the emptying of sessions, reset links and sign-in requests');
rkCheck(rkRow("SELECT `endedReason` FROM `tblPasswordResets` WHERE `tokenHash` = '" . hashToken($rkGone['reset']) . "'")['endedReason'] === 'account_erased'
    && rkRow("SELECT `endedReason` FROM `tblPasswordResets` WHERE `tokenHash` = '" . hashToken($rkGone['usedReset']) . "'")['endedReason'] === null, 'its open link says why it ended; one that had ended before does not claim a reason');
rkCheck(rkRow('SELECT `removedAt` FROM `tblLinkTrust` WHERE `subjectID` = ' . $rkGone['id'])['removedAt'] !== null, 'its trust says when it was removed');
rkCheck(rkRow("SELECT `endedReason` FROM `tblPasswordResets` WHERE `tokenHash` = '" . hashToken($rkOne['reset']) . "'")['endedReason'] === 'used'
    && rkCount('SELECT COUNT(*) FROM `tblEmailVerifications` WHERE `userID` = ' . $rkOne['id'] . " AND `endedReason` = 'cancelled'") === 1, 'a reset says its link was used and that the other links were cancelled');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblEmailVerifications` WHERE `userID` = " . $rkWaiting . " AND `endedReason` = 'used'") === 1, 'a confirmed address says its link was used');
$rkDb->query("INSERT INTO `tblUsers` (`email`, `status`) VALUES ('again@records.example.test', 'pending')");
$rkAgain = (int) $rkDb->insert_id;
issueEmailVerificationLink($rkAgain, 'again@records.example.test', null, true);
issueEmailVerificationLink($rkAgain, 'again@records.example.test', null, true);
$rkLinks = $rkDb->query('SELECT `usedAt`, `endedReason` FROM `tblEmailVerifications` WHERE `userID` = ' . $rkAgain . ' ORDER BY `verificationID`')->fetch_all(MYSQLI_ASSOC);
rkCheck(count($rkLinks) === 2 && $rkLinks[0]['endedReason'] === 'replaced' && $rkLinks[1]['usedAt'] === null && $rkLinks[1]['endedReason'] === null, 'a newer link marks the earlier one as replaced');

// 🔌 A dynamic code: switched off twice, then on.
$rkDb->query("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`) VALUES ('33333333-3333-4333-8333-333333333333', 'RkA1234', 'active', " . $rkStay['id'] . ", 'https://example.com/rk', 1), ('44444444-4444-4444-8444-444444444444', 'RkB1234', 'active', " . $rkStay['id'] . ", 'https://example.com/rk', 0)");
$rkFirst = (int) $rkDb->insert_id;
dynamicQrTidyMarkOff($rkFirst);
dynamicQrTidyMarkOff($rkFirst + 1);
$rkOff = rkRow('SELECT `isActive`, `deactivatedAt` FROM `tblQRRedirects` WHERE `redirectID` = ' . $rkFirst);
rkCheck((int) $rkOff['isActive'] === 0 && $rkOff['deactivatedAt'] !== null, 'switching a dynamic code off writes the date');
rkCheck(rkRow('SELECT `deactivatedAt` FROM `tblQRRedirects` WHERE `redirectID` = ' . ($rkFirst + 1))['deactivatedAt'] === null, 'one that was off already gets no false date');
$rkDb->query("UPDATE `tblQRRedirects` SET `deactivatedAt` = '2026-06-01 00:00:00' WHERE `redirectID` = " . $rkFirst);
dynamicQrTidyMarkOff($rkFirst);
rkCheck(rkRow('SELECT `deactivatedAt` FROM `tblQRRedirects` WHERE `redirectID` = ' . $rkFirst)['deactivatedAt'] === '2026-06-01 00:00:00', 'and a second switch-off keeps the first date');
$rkDb->query('UPDATE `tblQRRedirects` SET ' . recordSwitchDateSql('tblQRRedirects', true) . '`isActive` = 1 WHERE `redirectID` = ' . $rkFirst);
rkCheck(rkRow('SELECT `deactivatedAt` FROM `tblQRRedirects` WHERE `redirectID` = ' . $rkFirst)['deactivatedAt'] === null, 'switching it on empties the date');

// 💷 Plans and prices: words for the screens.
$rkPlan = (int) rkRow("SELECT `planID` FROM `tblPlanPricePoints` WHERE `isActive` = 1 LIMIT 1")['planID'];
$rkPrices = $rkDb->query('SELECT `pricePointID` FROM `tblPlanPricePoints` WHERE `planID` = ' . $rkPlan . ' AND `isActive` = 1 ORDER BY `pricePointID` LIMIT 2')->fetch_all(MYSQLI_ASSOC);
$rkDb->query('UPDATE `tblPlanPricePoints` SET ' . recordSwitchDateSql('tblPlanPricePoints', false) . '`isActive` = 0 WHERE `pricePointID` = ' . (int) $rkPrices[0]['pricePointID']);
$rkDb->query('UPDATE `tblPlanPricePoints` SET `isActive` = 0 WHERE `pricePointID` = ' . (int) $rkPrices[1]['pricePointID']);
$rkOffDates = adminPlansOffDates('tblPlanPricePoints', $rkPlan);
rkCheck(str_contains(adminPlansOffWords($rkOffDates, (int) $rkPrices[0]['pricePointID'], 'Europe/London'), gmdate('Y')) && adminPlansOffWords($rkOffDates, (int) $rkPrices[1]['pricePointID'], 'Europe/London') === 'Taken off sale: date not known.', 'a retired price shows its date, an old one "not known"');
$rkNote = rkRow("SELECT `createdAt`, `checkedAt` FROM `tblHumanCheckState` WHERE `stateKey` = '" . CUERCODE_JOB_RECORD_KEEPING_KEY . "'");
rkCheck($rkNote['createdAt'] !== null, 'a new working note says when it was first made');

// ------------------------------------------------------------------------
echo 'F. A linked sign-in that has ended' . PHP_EOL;
$rkLinked = rkAccount('linked', '192.0.2.61', 'LinkedBrowser');
$rkDb->query('INSERT INTO `tblUserOAuth` (`userID`, `provider`, `providerSubjectID`) VALUES (' . $rkLinked['id'] . ", 'google', 'rk-google'), (" . $rkLinked['id'] . ", 'microsoft', 'rk-microsoft')");
$rkSignIn = static function (string $rkProvider, string $rkSubject, string $rkEmail): array {
    return applyOAuthAccountLink($rkProvider, $rkSubject, $rkEmail, true, 'Somebody', null, null);
};
rkCheck(($rkSignIn('google', 'rk-google', $rkLinked['email'])['data']['userID'] ?? 0) === $rkLinked['id'], 'a linked sign-in works');
rkCheck(rkRow("SELECT `lastUsedAt` FROM `tblUserOAuth` WHERE `providerSubjectID` = 'rk-google'")['lastUsedAt'] === null, 'checking it alone does not say it was used (no session yet)');
oauthNoteLinkUsed((int) $rkSignIn('google', 'rk-google', $rkLinked['email'])['data']['oauthID']);
rkCheck(rkRow("SELECT `lastUsedAt` FROM `tblUserOAuth` WHERE `providerSubjectID` = 'rk-google'")['lastUsedAt'] !== null, 'once a session is issued, when it was last used is noted');
rkCheck(countLinkedOAuthProvidersForUser($rkLinked['id']) === 2, 'two are counted');
$rkDb->query("UPDATE `tblUserOAuth` SET `endedAt` = NOW(), `endedReason` = 'test' WHERE `providerSubjectID` = 'rk-google'");
$rkRowBefore = rkRow("SELECT * FROM `tblUserOAuth` WHERE `providerSubjectID` = 'rk-google'");
$rkUsersNow  = rkCount('SELECT COUNT(*) FROM `tblUsers`');
foreach ([$rkLinked['email'], 'new-person@records.example.test'] as $rkEmail) {
    $rkAnswer = $rkSignIn('google', 'rk-google', $rkEmail);
    rkCheck($rkAnswer['success'] === false && $rkAnswer['errorCode'] === 'SSO_LINK_ENDED' && $rkAnswer['data'] === [], 'flagged as ended it signs nobody in (' . $rkEmail . ')');
}
$rkAnswer = applyOAuthAccountLink('google', 'rk-google', $rkStay['email'], true, null, null, $rkStay['id']);
rkCheck($rkAnswer['success'] === false && $rkAnswer['errorCode'] === 'SSO_LINK_ENDED', 'nor can another account take it');
rkCheck(rkCount('SELECT COUNT(*) FROM `tblUsers`') === $rkUsersNow && rkRow("SELECT * FROM `tblUserOAuth` WHERE `providerSubjectID` = 'rk-google'") === $rkRowBefore, 'no account is made and the record is as it was');
rkCheck(array_column(listLinkedOAuthProvidersForUser($rkLinked['id']), 'provider') === ['microsoft'] && countLinkedOAuthProvidersForUser($rkLinked['id']) === 1, 'it is not listed and not counted');
rkCheck(unlinkOAuthProviderForUser($rkLinked['id'], (int) $rkRowBefore['oauthID'])['success'] === false && rkRow("SELECT * FROM `tblUserOAuth` WHERE `providerSubjectID` = 'rk-google'") === $rkRowBefore, 'unlinking cannot remove the kept record');
$rkDb->query('UPDATE `tblUsers` SET `passwordHash` = NULL WHERE `userID` = ' . $rkLinked['id']);
$rkLast = (int) rkRow("SELECT `oauthID` FROM `tblUserOAuth` WHERE `providerSubjectID` = 'rk-microsoft'")['oauthID'];
rkCheck(unlinkOAuthProviderForUser($rkLinked['id'], $rkLast)['success'] === false && ($rkSignIn('microsoft', 'rk-microsoft', $rkLinked['email'])['data']['userID'] ?? 0) === $rkLinked['id'], 'and does not count as another way in: the last working one cannot be removed');

// 🔗 #237 stage 4: ending a link, linking it again, and erasing the account.
$rkDb->query('UPDATE `tblUsers` SET `passwordHash` = \'x\' WHERE `userID` = ' . $rkLinked['id']);
$rkDb->query("UPDATE `tblUserOAuth` SET `tokensEncrypted` = 'secret-tokens' WHERE `oauthID` = " . $rkLast);
rkCheck(unlinkOAuthProviderForUser($rkLinked['id'], $rkLast)['success'] === true, 'a link can be ended while there is a password');
$rkKept = rkRow('SELECT * FROM `tblUserOAuth` WHERE `oauthID` = ' . $rkLast);
rkCheck(str_starts_with($rkKept['providerSubjectID'], 'ended:' . $rkLast . ':') && $rkKept['tokensEncrypted'] === null && $rkKept['endedAt'] !== null && $rkKept['endedReason'] === 'unlinked' && (int) $rkKept['endedByUserID'] === $rkLinked['id'] && $rkKept['detailsRemovedAt'] === null, 'its record stays, dated, with why and by whom, without tokens or identity');
rkCheck(rkFind('rk-microsoft') === [], 'the identity itself is in no table');
rkCheck(unlinkOAuthProviderForUser($rkLinked['id'], $rkLast)['success'] === false && rkRow('SELECT * FROM `tblUserOAuth` WHERE `oauthID` = ' . $rkLast) === $rkKept, 'ending it twice changes nothing');
oauthNoteLinkUsed($rkLast);
rkCheck(rkRow('SELECT * FROM `tblUserOAuth` WHERE `oauthID` = ' . $rkLast) === $rkKept, 'nor does noting a use of it');
rkCheck($rkSignIn('microsoft', 'rk-microsoft', $rkLinked['email'])['errorCode'] === 'SSO_EMAIL_COLLISION', 'the identity signs nobody in: it must be linked from the account first');
foreach ([$rkKept['providerSubjectID'], strtoupper($rkKept['providerSubjectID'])] as $rkFake) {
    rkCheck($rkSignIn('microsoft', $rkFake, 'fake@records.example.test')['errorCode'] === 'SSO_LINK_ENDED', 'an identity that looks like an ended record is refused');
}
$rkLinkTo = static function (int $rkUserID, string $rkProvider, string $rkSubject): array {
    return applyOAuthAccountLink($rkProvider, $rkSubject, null, true, null, 'new-tokens', $rkUserID, rkRow('SELECT `sessionsValidFrom` FROM `tblUsers` WHERE `userID` = ' . $rkUserID)['sessionsValidFrom']);
};
rkCheck($rkLinkTo($rkStay['id'], 'microsoft', 'rk-microsoft')['success'] === true && $rkSignIn('microsoft', 'rk-microsoft', $rkStay['email'])['data']['userID'] === $rkStay['id'], 'another account may link the freed identity');
rkCheck($rkLinkTo($rkLinked['id'], 'microsoft', 'rk-microsoft')['errorCode'] === 'SSO_ALREADY_LINKED_ELSEWHERE' && rkRow('SELECT * FROM `tblUserOAuth` WHERE `oauthID` = ' . $rkLast) === $rkKept, 'and then the first account cannot take it back');
rkCheck($rkLinkTo($rkLinked['id'], 'microsoft', 'rk-second')['success'] === true, 'the first account can link Microsoft again');
$rkAgain = rkRow('SELECT * FROM `tblUserOAuth` WHERE `oauthID` = ' . $rkLast);
rkCheck($rkAgain['providerSubjectID'] === 'rk-second' && $rkAgain['endedAt'] === null && $rkAgain['endedReason'] === null && $rkAgain['endedByUserID'] === null && $rkAgain['lastUsedAt'] === null && $rkAgain['tokensEncrypted'] === 'new-tokens' && rkCount('SELECT COUNT(*) FROM `tblUserOAuth` WHERE `userID` = ' . $rkLinked['id'] . " AND `provider` = 'microsoft'") === 1, 'the same record is used again');
rkCheck($rkSignIn('microsoft', 'rk-second', $rkLinked['email'])['data']['userID'] === $rkLinked['id'], 'and signs them in');
rkCheck($rkLinkTo($rkLinked['id'], 'microsoft', 'rk-third')['success'] === false && $rkSignIn('microsoft', 'rk-second', $rkLinked['email'])['data']['userID'] === $rkLinked['id'], 'a working link is never replaced by another');
$rkDb->query('INSERT INTO `tblWebAuthnCredentials` (`userID`, `credentialID`, `publicKey`, `nickname`, `transports`) VALUES (' . $rkLinked['id'] . ", 'rk-credential', 'rk-public-key', 'rk-nickname', '[\"usb\"]')");
$rkDb->query("UPDATE `tblUserOAuth` SET `providerSubjectID` = 'rk-google-2', `endedAt` = NULL, `endedReason` = NULL WHERE `providerSubjectID` = 'rk-google'");
$rkEnd = static function (int $rkUserID): array {
    $GLOBALS['rkDb']->begin_transaction();
    $rkCounts = accountRemoveOtherWaysIn($rkUserID, true);
    $GLOBALS['rkDb']->commit();
    return $rkCounts;
};
$rkCounts = $rkEnd($rkLinked['id']);
rkCheck($rkCounts['linked_sign_ins_removed'] === 2 && $rkCounts['passkeys_removed'] === 1 && rkFind('rk-second') === [] && rkFind('rk-public-key') === [] && rkFind('rk-credential') === [], 'a reset ends both links and the passkey');
rkCheck(rkCount('SELECT COUNT(*) FROM `tblUserOAuth` WHERE `userID` = ' . $rkLinked['id'] . " AND `endedReason` = 'access_reset' AND `endedAt` IS NOT NULL") === 2 && rkRow('SELECT `endedReason`, `nickname` FROM `tblWebAuthnCredentials` WHERE `userID` = ' . $rkLinked['id']) === ['endedReason' => 'access_reset', 'nickname' => 'rk-nickname'], 'the records stay and say why');
$rkRows = static function (int $rkUserID): array {
    return [rkRow('SELECT GROUP_CONCAT(CONCAT_WS(\'|\', `oauthID`, `providerSubjectID`, `endedAt`, `endedReason`, `updatedAt`)) AS `x` FROM `tblUserOAuth` WHERE `userID` = ' . $rkUserID), rkRow('SELECT * FROM `tblWebAuthnCredentials` WHERE `userID` = ' . $rkUserID)];
};
$rkThen   = $rkRows($rkLinked['id']);
$rkCounts = $rkEnd($rkLinked['id']);
rkCheck($rkCounts['linked_sign_ins_removed'] === 0 && $rkCounts['passkeys_removed'] === 0 && $rkRows($rkLinked['id']) === $rkThen, 'a second reset changes nothing');
$rkDb->begin_transaction();
recordForgetSignIns($rkLinked['id'], 'account_erased');
$rkDb->commit();
rkCheck(rkCount('SELECT COUNT(*) FROM `tblUserOAuth` WHERE `userID` = ' . $rkLinked['id'] . " AND `providerSubjectID` = CONCAT('ended:', `oauthID`, ':') AND `detailsRemovedAt` IS NOT NULL AND `endedReason` = 'access_reset'") === 2, 'erasing also takes the fingerprint, and keeps why it first ended');
$rkKey = rkRow('SELECT * FROM `tblWebAuthnCredentials` WHERE `userID` = ' . $rkLinked['id']);
rkCheck($rkKey['credentialID'] === 'ended:' . $rkKey['webauthnID'] . ':' && $rkKey['nickname'] === null && $rkKey['transports'] === null && $rkKey['detailsRemovedAt'] !== null, 'and the name of the passkey');

// ⏮️ Before upgrade 0063 (no dates to write): ended all the same.
$rkAfter = [];
foreach (['tblUserOAuth' => ['lastUsedAt', 'updatedAt', 'endedAt', 'endedReason', 'endedByUserID', 'detailsRemovedAt'], 'tblWebAuthnCredentials' => ['updatedAt', 'endedAt', 'endedReason', 'endedByUserID', 'detailsRemovedAt']] as $rkTable => $rkColumns) {
    $rkAfter[$rkTable] = $rkDb->query('SHOW CREATE TABLE `' . $rkTable . '`')->fetch_row()[1];
    foreach ($rkDb->query("SELECT DISTINCT `CONSTRAINT_NAME` FROM `information_schema`.`KEY_COLUMN_USAGE` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '" . $rkTable . "' AND `COLUMN_NAME` = 'endedByUserID' AND `REFERENCED_TABLE_NAME` IS NOT NULL")->fetch_all() as $rkKeyName) {
        $rkDb->query('ALTER TABLE `' . $rkTable . '` DROP FOREIGN KEY `' . $rkKeyName[0] . '`');
    }
    foreach ($rkColumns as $rkColumn) {
        $rkDb->query('ALTER TABLE `' . $rkTable . '` DROP COLUMN `' . $rkColumn . '`');
    }
}
recordColumnReady('', '', true);
$rkOlder = rkAccount('older', '192.0.2.62', 'OlderBrowser');
rkCheck($rkLinkTo($rkOlder['id'], 'google', 'rk-older')['success'] === true && $rkSignIn('google', 'rk-older', $rkOlder['email'])['data']['userID'] === $rkOlder['id'], 'before upgrade 0063 linking and signing in work');
$rkOlderId = (int) rkRow('SELECT `oauthID` FROM `tblUserOAuth` WHERE `userID` = ' . $rkOlder['id'])['oauthID'];
rkCheck(unlinkOAuthProviderForUser($rkOlder['id'], $rkOlderId)['success'] === true && listLinkedOAuthProvidersForUser($rkOlder['id']) === [] && $rkSignIn('google', 'rk-older', $rkOlder['email'])['success'] === false && rkFind('rk-older') === [], 'ending a link works');
rkCheck($rkLinkTo($rkOlder['id'], 'google', 'rk-older')['success'] === true && $rkSignIn('google', 'rk-older', $rkOlder['email'])['data']['userID'] === $rkOlder['id'], 'linking it again works');
rkCheck($rkEnd($rkOlder['id'])['linked_sign_ins_removed'] === 1 && countLinkedOAuthProvidersForUser($rkOlder['id']) === 0, 'a reset ends it');
$rkDb->begin_transaction();
recordForgetSignIns($rkOlder['id'], 'account_erased');
$rkDb->commit();
rkCheck(rkRow('SELECT `providerSubjectID` FROM `tblUserOAuth` WHERE `oauthID` = ' . $rkOlderId)['providerSubjectID'] === 'ended:' . $rkOlderId . ':', 'and erasing empties it');
foreach ($rkAfter as $rkTable => $rkCreate) {
    $rkDb->query('SET FOREIGN_KEY_CHECKS = 0');
    $rkDb->query('DROP TABLE `' . $rkTable . '`');
    $rkDb->query($rkCreate);
    $rkDb->query('SET FOREIGN_KEY_CHECKS = 1');
}
recordColumnReady('', '', true);

// ------------------------------------------------------------------------
echo 'G. Accounts never confirmed' . PHP_EOL;
/**
 * ⌛ An account that signed up so many days ago.
 */
function rkSignedUp(string $rkName, int $rkDays, string $rkExtra = ''): int
{
    $rkDb = $GLOBALS['rkDb'];
    $rkDb->query("INSERT INTO `tblUsers` (`email`, `passwordHash`, `displayName`, `firstName`, `lastName`, `status`, `createdAt`) VALUES ('" . $rkName . "@waiting.example.test', '" . password_hash('Waiting-pass-1', PASSWORD_DEFAULT) . "', 'Display " . $rkName . "', 'First " . $rkName . "', 'Last " . $rkName . "', 'pending', DATE_SUB(NOW(), INTERVAL " . $rkDays . ' DAY))');
    $rkId = (int) $rkDb->insert_id;
    if ($rkExtra !== '') {
        $rkDb->query('UPDATE `tblUsers` SET ' . $rkExtra . ' WHERE `userID` = ' . $rkId);
    }
    return $rkId;
}
$rkDb->query("DELETE FROM `tblUsers` WHERE `email` = 'again@records.example.test'");
$rkOld     = rkSignedUp('old', 98);
$rkYoung   = rkSignedUp('young', 89);
$rkAdmin   = rkSignedUp('admin', 400, '`roleID` = 1');
$rkActive  = rkSignedUp('active', 400, "`status` = 'active', `emailVerifiedAt` = NOW()");
$rkSeen    = rkSignedUp('confirmed', 400, '`emailVerifiedAt` = NOW()');
$rkBanned  = rkSignedUp('suspended', 400, "`status` = 'suspended'");
$_SERVER['REMOTE_ADDR'] = '192.0.2.44';
logActivity('rk_signed_up', 'They signed up', 'user', $rkOld);
requestActorApiAuth(['authenticated' => true, 'method' => 'api_key', 'apiKeyId' => 1, 'apiKeyUserId' => $rkOld]);
logError('warning', 'rk_error_unconfirmed', 'Something went wrong for them');
requestActorApiAuth(null, true);
unset($_SERVER['REMOTE_ADDR']);
rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` = 'rk_error_unconfirmed' AND `userID` = " . $rkOld . " AND `requestIP` = '192.0.2.44'") === 1, 'before: an error line names the unconfirmed account and holds its address');
$rkOldLink = bin2hex(random_bytes(32));
$rkDb->query('INSERT INTO `tblEmailVerifications` (`userID`, `tokenHash`, `expiresAt`) VALUES (' . $rkOld . ", '" . hashToken($rkOldLink) . "', DATE_ADD(NOW(), INTERVAL 1 HOUR))");
$rkDb->query("INSERT INTO `tblEmailQueue` (`toAddress`, `toName`, `templateKey`, `subject`, `status`, `sentAt`) VALUES ('old@waiting.example.test', 'Display old', 'email_verification', 'Confirm', 'sent', NOW()), ('old@waiting.example.test', 'Display old', 'email_verification', 'Confirm', 'queued', NULL)");
$rkUserRow = static function (int $rkId): array {
    return rkRow('SELECT * FROM `tblUsers` WHERE `userID` = ' . $rkId);
};
// ⏳ Due, but a link we sent still works: left for at most 7 days more.
$rkHolding = [];
foreach (['verify' => 'tblEmailVerifications', 'reset' => 'tblPasswordResets'] as $rkKind => $rkTable) {
    $rkHolding[$rkKind] = rkSignedUp('holding-' . $rkKind, 96);
    $rkDb->query('INSERT INTO `' . $rkTable . '` (`userID`, `tokenHash`, `expiresAt`) VALUES (' . $rkHolding[$rkKind] . ", '" . hashToken('holding-' . $rkKind) . "', DATE_ADD(NOW(), INTERVAL 1 HOUR))");
}
$rkOthers = [$rkYoung, $rkAdmin, $rkActive, $rkSeen, $rkBanned, $rkHolding['verify'], $rkHolding['reset']];
$rkThen   = array_map($rkUserRow, $rkOthers);

rkCheck(recordKeepingRun('beta')['skipped'] === 'not_live' && $rkUserRow($rkOld)['status'] === 'pending', 'a test site empties no account');
$rkDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('unconfirmed_account_keep_days', 'soon', 'integer')");
rkCheck(recordKeepingRun('live')['done']['unconfirmed_accounts'] === 0 && $rkUserRow($rkOld)['status'] === 'pending' && recordUnconfirmedPrivacyDays() === null, 'nor does live when the stored number of days makes no sense');
$rkDb->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'unconfirmed_account_keep_days'");
rkCheck(recordUnconfirmedPrivacyDays() === 90, 'with nothing saved it is 90 days');
$rkUsersNow = rkCount('SELECT COUNT(*) FROM `tblUsers`');
$rkRun      = recordKeepingRun('live');
$rkNow      = $rkUserRow($rkOld);
rkCheck($rkRun['ok'] && $rkRun['done']['unconfirmed_accounts'] === 1 && $rkNow['status'] === 'deleted' && $rkNow['expiredAt'] !== null && $rkNow['erasedAt'] !== null && $rkNow['passwordHash'] === null, 'after 91 days it is emptied and dated as expired ' . json_encode($rkRun));
foreach (['old@waiting.example.test', 'Display old', 'First old', 'Last old'] as $rkText) {
    $rkWhere = rkFind($rkText);
    rkCheck($rkWhere === [], '"' . $rkText . '" is in no table ' . implode(', ', $rkWhere));
}
rkCheck(rkCount("SELECT COUNT(*) FROM `tblActivityLog` WHERE `entityType` = 'user' AND `entityID` = " . $rkOld . " AND (`requestIP` IS NOT NULL OR `userAgent` IS NOT NULL)") === 0
    && rkCount("SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` = 'account_expired' AND `entityID` = " . $rkOld) === 1, 'its activity lines have no address or browser name');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` = 'rk_error_unconfirmed' AND `requestIP` IS NULL AND `userAgent` IS NULL AND `requestHeaders` IS NULL AND `detailsRemovedAt` IS NOT NULL") === 1, 'nor has its error line, which stays');
rkCheck(rkCount('SELECT COUNT(*) FROM `tblUsers`') === $rkUsersNow && $rkNow['createdAt'] !== null, 'its record stays, with the date it was made');
rkCheck(rkCount("SELECT COUNT(*) FROM `tblEmailQueue` WHERE `status` = 'queued' AND `toAddress` LIKE 'deleted-%'") === 0, 'no waiting email is sent to it');
rkCheck(verifyEmailToken($rkOldLink, 'Waiting-pass-1')['success'] === false && loginUser('old@waiting.example.test', 'Waiting-pass-1', '192.0.2.5', 'x')['success'] === false && $rkUserRow($rkOld)['status'] === 'deleted', 'its link and password no longer work');
rkCheck(rkRow('SELECT `endedReason` FROM `tblEmailVerifications` WHERE `userID` = ' . $rkOld)['endedReason'] === 'account_expired', 'the link says why');
rkCheck(array_map($rkUserRow, $rkOthers) === $rkThen, 'untouched: 89 days old, a Global Admin, an active account, a confirmed address, a suspended account, and two with a link that still works');
rkCheck(recordKeepingRun('live')['done']['unconfirmed_accounts'] === 0 && $rkUserRow($rkOld) === $rkNow, 'a second run changes nothing');
rkCheck(registerUser('old@waiting.example.test', 'Correct-Horse-91!')['success'] === true && rkCount("SELECT COUNT(*) FROM `tblUsers` WHERE `email` = 'old@waiting.example.test' AND `status` = 'pending'") === 1, 'the person can sign up again');
$rkDb->query('UPDATE `tblEmailVerifications` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `userID` = ' . $rkHolding['verify']);
rkCheck(recordKeepingRun('live')['done']['unconfirmed_accounts'] === 1 && $rkUserRow($rkHolding['verify'])['status'] === 'deleted' && $rkUserRow($rkHolding['reset'])['status'] === 'pending', 'once its link has run out it is emptied');
$rkDb->query('UPDATE `tblUsers` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 98 DAY) WHERE `userID` = ' . $rkHolding['reset']);
rkCheck(recordKeepingRun('live')['done']['unconfirmed_accounts'] === 1 && $rkUserRow($rkHolding['reset'])['status'] === 'deleted', 'after 7 extra days it is emptied although a link still works');
$rkDb->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `settingType`) VALUES ('unconfirmed_account_keep_days', '30', 'integer')");
rkCheck(recordKeepingRun('live')['done']['unconfirmed_accounts'] === 1 && $rkUserRow($rkYoung)['status'] === 'deleted', 'a shorter time set by a Global Admin is followed');
// 🏁 Confirmed between being found and being emptied: left alone.
$rkLate = rkSignedUp('late', 91, "`status` = 'active', `emailVerifiedAt` = NOW()");
rkCheck(recordUnconfirmedExpire($rkLate, 30) === false && $rkUserRow($rkLate)['email'] === 'late@waiting.example.test', 'somebody who confirms at the last moment keeps their account');


// ------------------------------------------------------------------------
echo 'H. Marks that only count (decision 0123)' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php';
$rkDb->query("INSERT INTO `tblAPIRateLog` (`apiKeyID`, `requestIP`, `endpoint`, `requestedAt`) VALUES (NULL, '203.0.113.171', 'types', DATE_SUB(NOW(), INTERVAL 25 HOUR)), (NULL, '203.0.113.172', 'types', DATE_SUB(NOW(), INTERVAL 23 HOUR))");
$rkDb->query("INSERT INTO `tblNoScriptRequests` (`purpose`, `emailHash`, `requestIP`, `emailSent`, `createdAt`) VALUES ('login', SHA2('mark-one', 256), '203.0.113.173', 1, DATE_SUB(NOW(), INTERVAL 49 HOUR)), ('login', SHA2('mark-two', 256), '203.0.113.174', 1, DATE_SUB(NOW(), INTERVAL 47 HOUR))");
$rkMarks = static function (): array {
    return [rkCount('SELECT COUNT(*) FROM `tblAPIRateLog`'), rkCount('SELECT COUNT(*) FROM `tblNoScriptRequests`')];
};
$rkBefore = $rkMarks();
rkCheck(recordMarksTidy('api_rate_marks') === 1 && recordMarksTidy('no_script_marks') === 1, 'one of each is past its time');
rkCheck(rkFind('203.0.113.171') === [] && rkFind('203.0.113.173') === [] && rkFind(hash('sha256', 'mark-one')) === [], 'its address and email fingerprint are gone');
rkCheck(rkFind('203.0.113.172') !== [] && rkFind('203.0.113.174') !== [] && rkFind(hash('sha256', 'mark-two')) !== [], 'a younger one keeps them, so the limits still count it');
rkCheck($rkMarks() === $rkBefore, 'every mark is still there');
rkCheck(recordMarksTidy('api_rate_marks') === 0 && recordMarksTidy('no_script_marks') === 0, 'a second round changes nothing');
$rkDb->query("INSERT INTO `tblAPIRateLog` (`apiKeyID`, `requestIP`, `endpoint`, `requestedAt`) VALUES (NULL, '203.0.113.175', 'types', DATE_SUB(NOW(), INTERVAL 30 HOUR))");
$rkRun = recordKeepingRun('live');
rkCheck($rkRun['ok'] && $rkRun['done']['api_rate_marks'] === 1 && $rkRun['done']['no_script_marks'] === 0, 'the daily clean-up does it too ' . json_encode($rkRun['done']));

$rkDb->query('DROP DATABASE `' . $rkDbName . '`');
session_destroy();
echo PHP_EOL;
// 👶 Parts A to D again, on a database without the two upgrades.
echo PHP_EOL . 'Again, before upgrades 0062 and 0063' . PHP_EOL;
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --before 2>&1', $rkExit);
rkCheck($rkExit === 0, 'the site works the same before the upgrades (exit ' . $rkExit . ')');
if ($rkFailed > 0) {
    echo $rkFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo 'All checks passed.' . PHP_EOL;
exit(0);
