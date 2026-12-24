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
 *   D. the hourly and daily counts are no longer removed.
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
foreach (['fn_migrations.php', 'fn_auth.php', 'fn_oauth.php', 'fn_encryption.php', 'fn_api_auth.php', 'fn_api_keys.php', 'fn_api_account.php', 'fn_no_script_route.php', 'fn_link_checks.php', 'fn_dynamic_qr_member.php', 'fn_go2mylink.php', 'fn_code_retention.php', 'fn_record_keeping.php'] as $rkFile) {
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

$rkUpgraded = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
rkCheck($rkUpgraded['status'] === 'ok', 'every upgrade is applied (' . $rkUpgraded['status'] . ')');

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
rkCheck(rkSignedIn($rkGone['session']) && rkKeyWorks($rkGone['key']) && rkSignInLinkWorks($rkGone['signIn']), 'before: its session, key and sign-in link all work');
$rkErased = eraseUserAccount($rkGone['id'], $rkGone['password'], true, 'switch_off');
rkCheck($rkErased['success'] === true, 'the account is erased (' . json_encode($rkErased['errorCode']) . ')');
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
rkCheck(rkCount('SELECT COUNT(*) FROM `tblPasswordResets` WHERE `userID` = ' . $rkGone['id'] . ' AND `usedAt` IS NULL') === 0 && rkCount("SELECT COUNT(*) FROM `tblPasswordResets` WHERE `userID` = " . $rkGone['id'] . " AND `usedAt` = '2026-12-01 08:00:00'") === 1, 'a link that had ended before keeps the date it ended');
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
rkCheck($rkRun['ok'] && !$rkRun['more'] && $rkRun['done'] === ['erased_sessions' => 1, 'erased_key_names' => 1, 'ended_sessions' => 2, 'ended_reset_links' => 1], 'it empties what is due, one at a time: ' . json_encode($rkRun));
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

$rkDb->query('DROP DATABASE `' . $rkDbName . '`');
session_destroy();
echo PHP_EOL;
if ($rkFailed > 0) {
    echo $rkFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo 'All checks passed.' . PHP_EOL;
exit(0);
