<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: the second sign-in step (#218, 0139)
 * ==============================================================================
 *
 * Path: tests/integration/second_step_real_mysql.php
 *
 * Against a real MySQL or MariaDB server:
 *   A. before upgrade 0072 all is as it was: signing in, a password reset, and
 *      nothing can be turned on;
 *   B. turning it on with an app: only after "confirm it is you", recovery
 *      codes, other sign-ins end;
 *   C. the gate: password, Google/Microsoft, the emailed link: no session, by
 *      any of them; a session that did not pass is refused everywhere;
 *   D. app codes: each works once, also at the same moment (separate
 *      processes); wrong ones are all counted and the waits grow;
 *   E. recovery codes: during a wait, once, also at the same moment;
 *   F. passkeys, with a pretend device; a copied one is refused;
 *   G. a password reset keeps the step; a half sign-in from before it fails;
 *   H. removing, turning off, replacing codes, and Global Admins who must
 *      keep it; I. the ways back; J. erasing an account; K. no secret is
 *      stored readable or logged.
 * The pages are tested over HTTP by second_step_http_real_mysql.php.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_x CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/second_step_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-26 (#218)
 */

if (PHP_SAPI !== 'cli') {
    exit('Access denied.');
}
putenv('CUERCODE_DEV_SITE_COPY=live');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'link_database.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'pretend_passkey.php';

$ssName = ldName('second_step');
$ssKey  = (string) getenv('CUERCODE_IT_ENCRYPTION_KEY');
if ($ssKey === '') {
    $ssKey = bin2hex(random_bytes(16));
}
$_SERVER['REMOTE_ADDR']     = '192.0.2.10';
$_SERVER['HTTP_USER_AGENT'] = 'second-step-test';
$_SERVER['HTTP_HOST']       = 'cuercode.net';

// ==============================================================================
// 👶 Child mode: one answer at the same moment as its siblings
// php <this file> --answer <userID> <app|recovery> <start time>, the code on stdin
// ==============================================================================
if (isset($argv[1]) && $argv[1] === '--answer') {
    $ssCode = trim((string) stream_get_contents(STDIN));
    ldStartSite($ssName, $ssKey, []);
    getDB();
    while (microtime(true) < (float) $argv[4]) {
        usleep(500);
    }
    if ($argv[3] === 'app') {
        echo secondStepCheckAppCode((int) $argv[2], $ssCode)['reason'];
    } else {
        echo secondStepCheckRecoveryCode((int) $argv[2], $ssCode)['reason'];
    }
    exit(0);
}

// 🍪 A real PHP session, in a folder of its own, without cookies.
$ssFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_sessions_' . bin2hex(random_bytes(6));
mkdir($ssFolder, 0700);
register_shutdown_function(static function () use ($ssFolder): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    array_map('unlink', (array) glob($ssFolder . DIRECTORY_SEPARATOR . '*'));
    rmdir($ssFolder);
});
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_save_path($ssFolder);
session_start();
// 📤 session_regenerate_id() refuses once something was printed, so what is
//    printed waits in memory until the end.
ob_start();

ldCreate($ssName);
ldStartSite($ssName, $ssKey, []);
echo 'Server: ' . ldValue('SELECT VERSION()') . PHP_EOL;

/**
 * 🧹 A new browser.
 */
function ssBrowser(): void
{
    $_SESSION = [];
}

/**
 * 🔑 Sign in with the password of an ldUser() account.
 *
 * @return array<string, mixed>
 */
function ssPassword(string $ssWho, string $ssPassword = ''): array
{
    if ($ssPassword === '') {
        $ssPassword = 'Ld-pass-' . $ssWho;
    }
    return loginUser('ld-' . $ssWho . '@ld.cuercode.invalid', $ssPassword, '192.0.2.10', 'second-step-test');
}

/**
 * 🔢 The code an account's app shows now. The mark of the last used one is
 *    taken back, so the test need not wait half a minute each time.
 */
function ssAppCode(int $ssUserID, bool $ssForget = true): string
{
    if ($ssForget) {
        ldRun('UPDATE `tblSecondStepApps` SET `lastUsedStep` = 0 WHERE `userID` = ? AND `endedAt` IS NULL', 'i', [$ssUserID]);
    }
    $ssSecret = decryptValue((string) ldValue('SELECT `secretEncrypted` FROM `tblSecondStepApps` WHERE `userID` = ? AND `endedAt` IS NULL', 'i', [$ssUserID]));
    return totpCodeForCounter($ssSecret, intdiv(time(), CUERCODE_TOTP_PERIOD));
}

/**
 * ❌ A code that is certainly wrong now and in the next minute.
 */
function ssWrongCode(int $ssUserID): string
{
    $ssSecret = decryptValue((string) ldValue('SELECT `secretEncrypted` FROM `tblSecondStepApps` WHERE `userID` = ? AND `endedAt` IS NULL', 'i', [$ssUserID]));
    for ($ssTry = 100000; ; $ssTry++) {
        if (totpMatchingPeriod($ssSecret, (string) $ssTry, time()) < 0 && totpMatchingPeriod($ssSecret, (string) $ssTry, time() + 60) < 0) {
            return (string) $ssTry;
        }
    }
}

/**
 * 🎫 How many sessions were written for this account?
 */
function ssSessions(int $ssUserID): int
{
    return (int) ldValue('SELECT COUNT(*) FROM `tblUserSessions` WHERE `userID` = ?', 'i', [$ssUserID]);
}

/**
 * 🔢 The wrong-code count.
 */
function ssWrongCount(int $ssUserID): int
{
    return (int) ldValue('SELECT `secondStepFailedCount` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssUserID]);
}

/**
 * ⏳ Forget the waits and counts (between parts).
 */
function ssForgetWrong(int $ssUserID): void
{
    ldRun('UPDATE `tblUsers` SET `secondStepFailedCount` = 0, `secondStepLockedUntil` = NULL WHERE `userID` = ?', 'i', [$ssUserID]);
    ldRun("DELETE FROM `tblAPIRateLog` WHERE `endpoint` = 'page/second-step'");
}

/**
 * 👥 Give the same answer (or these answers) at the same moment.
 *
 * @param array<int, string> $ssCodes
 * @return array<string, int> Outcome => how often
 */
function ssTogether(int $ssUserID, string $ssMethod, array $ssCodes, string $ssKey): array
{
    $ssStart = (string) (microtime(true) + 1.5);
    $ssRuns  = [];
    $ssEnv   = getenv();
    $ssEnv['CUERCODE_IT_ENCRYPTION_KEY'] = $ssKey;
    foreach ($ssCodes as $ssCode) {
        $ssPipes = [];
        $ssRun   = proc_open([PHP_BINARY, __FILE__, '--answer', (string) $ssUserID, $ssMethod, $ssStart], [['pipe', 'r'], ['pipe', 'w']], $ssPipes, null, $ssEnv);
        fwrite($ssPipes[0], $ssCode);
        fclose($ssPipes[0]);
        $ssRuns[] = [$ssRun, $ssPipes[1]];
    }
    $ssSeen = [];
    foreach ($ssRuns as $ssRun) {
        $ssSeen[] = 'answer:' . trim((string) stream_get_contents($ssRun[1]));
        fclose($ssRun[1]);
        proc_close($ssRun[0]);
    }
    return array_count_values($ssSeen);
}

/**
 * ➕ Turn the step on with an app, as the account page does.
 *
 * @return array<string, mixed>
 */
function ssTurnOnWithApp(int $ssUserID, string $ssWho): array
{
    ssBrowser();
    ssPassword($ssWho);
    secondStepConfirm($ssUserID, ['current_password' => 'Ld-pass-' . $ssWho]);
    $ssSecret = secondStepAppSetUp($ssUserID, true);
    return secondStepAddApp($ssUserID, totpCodeForCounter($ssSecret, intdiv(time(), CUERCODE_TOTP_PERIOD)), 'My phone');
}

// ==============================================================================
echo 'A. Before the upgrade' . PHP_EOL;
ldCheck(ldUpgrade('0072_') === 'ok', 'every upgrade before 0072 applies');
recordColumnReady('', '', true);
ldSetting('site_url', 'https://cuercode.net');
$ssMember = ldUser('member');
$ssOther  = ldUser('other');
$ssAdmin  = ldUser('admin', 1);
ssBrowser();
$ssResult = ssPassword('member');
ldCheck($ssResult['success'] && isset($ssResult['data']['user']['email']) && currentUser() !== null && currentUser()['secondStepOn'] === false, 'signing in works as before');
ldCheck(ldValue('SELECT `lastLoginAt` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]) !== null, '...and is dated');
ldCheck(secondStepReady() === false && secondStepIsOn($ssMember) === false && secondStepRequiredForAdmins() === false, 'the step is off, and cannot be required');
ldCheck(secondStepConfirmNeeds($ssMember) === null && secondStepChange($ssMember, static fn(): array => secondStepAnswer(''))['reason'] === 'unavailable', 'nothing can be turned on');
ldRun("INSERT INTO `tblWebAuthnCredentials` (`userID`, `credentialID`, `publicKey`) VALUES (?, 'old-record', 'x')", 'i', [$ssMember]);
getDB()->begin_transaction();
$ssRemoved = accountRemoveOtherWaysIn($ssMember, true, true);
getDB()->commit();
ldCheck($ssRemoved['passkeys_removed'] === 1 && !array_key_exists('second_step_turned_off', $ssRemoved), 'a password reset ends passkeys, as before');
ssBrowser();
ssPassword('member');
$ssOldSession = $_SESSION;
ssBrowser();
ssPassword('member');

// ==============================================================================
echo 'B. Turning it on' . PHP_EOL;
ldCheck(ldUpgrade() === 'ok', 'upgrade 0072 applies');
recordColumnReady('', '', true);
ldCheck(currentUser() !== null && secondStepIsOn($ssMember) === false, 'whoever was signed in stays signed in');
$ssSecret = secondStepAppSetUp($ssMember, true);
$ssNow    = totpCodeForCounter($ssSecret, intdiv(time(), CUERCODE_TOTP_PERIOD));
ldCheck(secondStepAddApp($ssMember, $ssNow, 'x')['reason'] === 'confirm', 'not before "confirm it is you"');
ldCheck(secondStepConfirmNeeds($ssMember) === ['password' => true, 'signInAgain' => false, 'step' => false], 'the password is asked for');
ldCheck(secondStepConfirm($ssMember, ['current_password' => 'nonsense'])['reason'] === 'wrong' && !secondStepConfirmed($ssMember), 'a wrong password does not confirm');
ldCheck((int) ldValue('SELECT `failedLoginCount` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]) === 1, '...and is counted as a wrong sign-in');
ldCheck(secondStepConfirm($ssMember, ['current_password' => 'Ld-pass-member'])['ok'] && secondStepConfirmed($ssMember) && !secondStepConfirmed($ssOther), 'the right one does, for this account only');
ldCheck(secondStepAddApp($ssMember, '000000', 'x')['reason'] === 'wrong' && secondStepIsOn($ssMember) === false, 'a wrong first code turns nothing on');
ldCheck(!str_contains((string) json_encode($_SESSION), totpBase32Encode($ssSecret)) && !str_contains(serialize($_SESSION), $ssSecret), 'the new secret waits encrypted');
$ssThis  = $_SESSION;
ssBrowser();
ssPassword('member');
$ssElsewhere = $_SESSION;
$_SESSION    = $ssThis;
$ssAdded = secondStepAddApp($ssMember, $ssNow, "My\nphone");
ldCheck($ssAdded['ok'] && count($ssAdded['codes']) === 10 && secondStepIsOn($ssMember) === true, 'the first right code turns it on and gives 10 recovery codes');
$ssCodes = $ssAdded['codes'];
ldCheck(currentUser() !== null && currentUser()['secondStepOn'] === true && authLockLiveSessionForUser($ssMember), 'this sign-in goes on');
$_SESSION = $ssElsewhere;
ldCheck(currentUser() === null && !authLockLiveSessionForUser($ssMember), 'a sign-in elsewhere ended');
$_SESSION = $ssOldSession;
ldCheck(currentUser() === null, '...and one from before the upgrade too');
$_SESSION = $ssThis;
ldCheck(secondStepMethods($ssMember)['apps'][0]['nickname'] === 'My phone' && secondStepMethods($ssMember)['codesLeft'] === 10, 'the list shows it');
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblEmailQueue` WHERE `toAddress` = 'ld-member@ld.cuercode.invalid' AND `templateKey` = 'dynamic_qr_notice'") === 1, 'the owner is told by email');
ssBrowser();
ssPassword('other');
ldCheck(currentUser() !== null, 'an account without the step signs in as before');

// ==============================================================================
echo 'C. The gate' . PHP_EOL;
ssBrowser();
ssPassword('other');
$ssBefore = ssSessions($ssMember);
ldRun('UPDATE `tblUsers` SET `lastLoginAt` = NULL WHERE `userID` = ?', 'i', [$ssMember]);
$ssResult = ssPassword('member');
ldCheck($ssResult['success'] && $ssResult['data'] === ['second_step_required' => true, 'second_step_url' => '/login/second-step/'], 'the password gives only "one more step", and nothing about the account');
ldCheck(ssSessions($ssMember) === $ssBefore && currentUser() === null, 'no session was made, and whoever was signed in here is not any more');
ldCheck(ldValue('SELECT `lastLoginAt` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]) === null, '...and no sign-in is dated');
$ssMark = (string) ldValue('SELECT `sessionsValidFrom` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]);
ssBrowser();
ldCheck(issueUserSession($ssMember, '192.0.2.10', 'x', $ssMark) === CUERCODE_SECOND_STEP_WAITING && ssSessions($ssMember) === $ssBefore && currentUser() === null, 'the same for Google, Microsoft and the emailed link (issueUserSession())');
ldCheck(secondStepNextPage('/my-codes/') === '/login/second-step/' && secondStepWaiting()['next'] === '/my-codes/', 'the way on is remembered');
$ssNoStep = authWriteUserSession($ssMember, '192.0.2.10', 'x', $ssMark, '');
ldCheck($ssNoStep !== '' && currentUser() === null && !authLockLiveSessionForUser($ssMember), 'a session that did not pass the step is refused, whoever made it');
ldRun('UPDATE `tblUserSessions` SET `secondStepAt` = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE `sessionID` = ?', 's', [$ssNoStep]);
ldCheck(currentUser() === null && !authLockLiveSessionForUser($ssMember), '...also when it was passed before the step was last turned on');
ssBrowser();
ldCheck(secondStepSignIn('app', ['second_step_code' => ssAppCode($ssMember)])['reason'] === 'start_again' && currentUser() === null, 'a right code without the first half signs nobody in');
ssPassword('member');
$_SESSION[CUERCODE_SECOND_STEP_WAITING_KEY]['startedAt'] -= 601;
ldCheck(secondStepSignIn('app', ['second_step_code' => ssAppCode($ssMember)])['reason'] === 'start_again', 'nor more than 10 minutes after it');

// ==============================================================================
echo 'D. App codes' . PHP_EOL;
ssBrowser();
ssPassword('member');
secondStepNextPage('/my-codes/');
$ssNow    = ssAppCode($ssMember);
$ssResult = secondStepSignIn('app', ['second_step_code' => $ssNow]);
ldCheck($ssResult['ok'] && $ssResult['next'] === '/my-codes/' && currentUser()['userID'] === $ssMember && secondStepWaiting() === null, 'the right code signs in');
ldCheck(ldValue('SELECT `secondStepMethod` FROM `tblUserSessions` WHERE `sessionID` = ?', 's', [$_SESSION[CUERCODE_SESSION_TOKEN_KEY]]) === 'app' && ldValue('SELECT `lastLoginAt` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]) !== null, '...which is noted and dated');
ssBrowser();
ssPassword('member');
ldCheck(secondStepSignIn('app', ['second_step_code' => $ssNow])['reason'] === 'used' && currentUser() === null && ssWrongCount($ssMember) === 0, 'the same code does not work twice (and is not counted as wrong)');
$ssSeen = ssTogether($ssMember, 'app', array_fill(0, 6, ssAppCode($ssMember)), $ssKey);
ldCheck($ssSeen === ['answer:' => 1, 'answer:used' => 5] || $ssSeen === ['answer:used' => 5, 'answer:' => 1], 'six at the same moment with one code: one gets in ' . json_encode($ssSeen));
$ssWrong = ssWrongCode($ssMember);
$ssSeen  = ssTogether($ssMember, 'app', array_fill(0, 8, $ssWrong), $ssKey);
ldCheck(ssWrongCount($ssMember) === 5 && ($ssSeen['answer:locked'] ?? 0) === 3, 'eight wrong ones at the same moment: five are counted, then the account waits ' . json_encode($ssSeen));
$ssWait = (int) ldValue('SELECT TIMESTAMPDIFF(SECOND, NOW(), `secondStepLockedUntil`) FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]);
ldCheck($ssWait > 800 && $ssWait <= 900, '...15 minutes');
ldCheck(secondStepCheckAppCode($ssMember, ssAppCode($ssMember))['reason'] === 'locked', 'the right code is refused too meanwhile');
ldRun('UPDATE `tblUsers` SET `secondStepLockedUntil` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `userID` = ?', 'i', [$ssMember]);
secondStepCheckAppCode($ssMember, $ssWrong);
ldCheck(ssWrongCount($ssMember) === 6 && secondStepCheckAppCode($ssMember, ssAppCode($ssMember))['reason'] === 'locked', 'after the wait, one more wrong one closes it again');
ldRun('UPDATE `tblUsers` SET `secondStepFailedCount` = 19, `secondStepLockedUntil` = NULL WHERE `userID` = ?', 'i', [$ssMember]);
secondStepCheckAppCode($ssMember, $ssWrong);
ldCheck((int) ldValue('SELECT TIMESTAMPDIFF(MINUTE, NOW(), `secondStepLockedUntil`) FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]) >= 1439, 'the 20th closes it for a day');
ldCheck((int) ldValue("SELECT COUNT(*) FROM `tblEmailQueue` WHERE `toAddress` = 'ld-member@ld.cuercode.invalid' AND `subject` LIKE '%rong sign-in codes%'") === 2, 'the owner is told at the 5th and the 20th');
ssForgetWrong($ssMember);
ssBrowser();
ssPassword('member');
for ($ssTry = 1; $ssTry <= 10; $ssTry++) {
    ldRun('UPDATE `tblUsers` SET `secondStepFailedCount` = 0, `secondStepLockedUntil` = NULL WHERE `userID` = ?', 'i', [$ssMember]);
    $ssResult = secondStepSignIn('app', ['second_step_code' => $ssWrong]);
}
ldCheck($ssResult['reason'] === 'start_again' && secondStepWaiting() === null, 'after 10 wrong tries the password is needed again');
ldRun("INSERT INTO `tblAPIRateLog` (`apiKeyID`, `requestIP`, `endpoint`, `requestedAt`) SELECT NULL, `requestIP`, `endpoint`, NOW() FROM `tblAPIRateLog` WHERE `endpoint` = 'page/second-step' UNION ALL SELECT NULL, `requestIP`, `endpoint`, NOW() FROM `tblAPIRateLog` WHERE `endpoint` = 'page/second-step'");
ssPassword('member');
ldCheck(secondStepSignIn('recovery', ['second_step_code' => $ssCodes[9]])['reason'] === 'limited' && currentUser() === null, 'after 30 from one address in an hour nothing is looked at');
ssForgetWrong($ssMember);
$ssStoredKey = ldValue('SELECT `secretEncrypted` FROM `tblSecondStepApps` WHERE `userID` = ? AND `endedAt` IS NULL', 'i', [$ssMember]);
ldRun("UPDATE `tblSecondStepApps` SET `secretEncrypted` = 'spoiled' WHERE `userID` = ? AND `endedAt` IS NULL", 'i', [$ssMember]);
ldCheck(secondStepCheckAppCode($ssMember, '123456')['reason'] === 'unavailable', 'a secret that cannot be opened lets nobody in');

// ==============================================================================
echo 'E. Recovery codes' . PHP_EOL;
ssBrowser();
ssPassword('member');
ldRun('UPDATE `tblUsers` SET `secondStepFailedCount` = 5, `secondStepLockedUntil` = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE `userID` = ?', 'i', [$ssMember]);
$ssResult = secondStepSignIn('recovery', ['second_step_code' => strtolower($ssCodes[0])]);
ldCheck($ssResult['ok'] && currentUser() !== null && ssWrongCount($ssMember) === 0, 'one works while app codes are refused or cannot be checked');
ldRun('UPDATE `tblSecondStepApps` SET `secretEncrypted` = ? WHERE `userID` = ? AND `endedAt` IS NULL', 'si', [$ssStoredKey, $ssMember]);
ldCheck(secondStepCheckRecoveryCode($ssMember, $ssCodes[0])['reason'] === 'wrong' && secondStepMethods($ssMember)['codesLeft'] === 9, 'once');
ldCheck(secondStepCheckRecoveryCode($ssOther, $ssCodes[1])['reason'] === 'wrong', 'only for its own account');
$ssSeen = ssTogether($ssMember, 'recovery', array_fill(0, 6, $ssCodes[1]), $ssKey);
ldCheck($ssSeen['answer:'] === 1 && $ssSeen['answer:wrong'] === 5, 'six at the same moment with one code: one gets in');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblSecondStepRecoveryCodes` WHERE `userID` = ? AND `usedAt` IS NOT NULL AND `codeHash` IS NULL', 'i', [$ssMember]) === 2, 'used ones stay on record, emptied');

// ==============================================================================
echo 'F. Passkeys' . PHP_EOL;
$ssDevice = pretendPasskeyMake('ES256', 'cuercode.net');
$ssEncode = static function (array $ssParts): array {
    $ssPost = [];
    foreach ($ssParts as $ssPart => $ssBytes) {
        $ssPost[$ssPart] = passkeyBase64UrlEncode($ssBytes);
    }
    return $ssPost;
};
$ssUse = static function (array $ssDevice, int $ssUserID, string $ssPurpose, int $ssCount) use ($ssEncode): array {
    $ssAnswer = pretendPasskeyUse($ssDevice, secondStepChallengeMake($ssPurpose, $ssUserID), 'https://cuercode.net', $ssCount);
    return $ssEncode(['passkey_id' => $ssDevice['id'], 'passkey_client_data' => $ssAnswer['clientData'], 'passkey_authenticator_data' => $ssAnswer['authenticatorData'], 'passkey_signature' => $ssAnswer['signature']]);
};
$ssNew = static function (array $ssDevice, int $ssUserID) use ($ssEncode): array {
    $ssAnswer = pretendPasskeyRegister($ssDevice, secondStepChallengeMake('new', $ssUserID), 'https://cuercode.net');
    return $ssEncode(['passkey_client_data' => $ssAnswer['clientData'], 'passkey_attestation' => $ssAnswer['attestation']]) + ['nickname' => 'Laptop', 'passkey_transports' => 'internal,<b>'];
};
ldCheck(secondStepConfirm($ssMember, ['current_password' => 'Ld-pass-member'])['ok'], 'confirming needs only the password just after the step');
$ssResult = secondStepAddPasskey($ssMember, $ssNew($ssDevice, $ssMember));
ldCheck($ssResult['ok'] && $ssResult['codes'] === [] && count(secondStepMethods($ssMember)['passkeys']) === 1, 'a passkey is added; the recovery codes stay');
ldCheck(ldValue('SELECT `transports` FROM `tblWebAuthnCredentials` WHERE `userID` = ? AND `endedAt` IS NULL', 'i', [$ssMember]) === 'internal', '...and only known words are kept');
ldCheck(secondStepAddPasskey($ssMember, $ssNew($ssDevice, $ssMember))['reason'] === 'refused', 'not twice');
ssBrowser();
ssPassword('member');
$ssAnswer = $ssUse($ssDevice, $ssMember, 'sign_in', 1);
$ssResult = secondStepSignIn('passkey', $ssAnswer);
ldCheck($ssResult['ok'] && currentUser()['userID'] === $ssMember, 'it signs in');
ssBrowser();
ssPassword('member');
ldCheck(secondStepSignIn('passkey', $ssAnswer)['reason'] === 'expired', 'the same answer again finds no question');
secondStepChallengeMake('sign_in', $ssMember);
ldCheck(secondStepSignIn('passkey', $ssAnswer)['reason'] === 'wrong' && currentUser() === null, '...nor fits a new one');
ldCheck(secondStepSignIn('passkey', $ssUse($ssDevice, $ssMember, 'sign_in', 1))['reason'] === 'wrong' && (int) ldValue("SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` = 'second_step_passkey_count'") === 1, 'a count that does not go up is refused and logged');
ldCheck(secondStepSignIn('passkey', $ssUse($ssDevice, $ssMember, 'confirm', 2))['reason'] === 'expired', 'an answer to "confirm it is you" does not sign in');
$ssStranger = pretendPasskeyMake('ES256', 'cuercode.net');
ldCheck(secondStepSignIn('passkey', $ssUse($ssStranger, $ssMember, 'sign_in', 2))['reason'] === 'wrong', 'nor does a device the account does not know');
$_SERVER['HTTP_HOST'] = 'alpha.cuercode.net';
ldCheck(secondStepSignIn('passkey', $ssUse($ssDevice, $ssMember, 'sign_in', 2))['reason'] === 'wrong', 'nor one for another copy of the site');
$_SERVER['HTTP_HOST'] = 'cuercode.net';
ssForgetWrong($ssMember);

// ==============================================================================
echo 'G. A password reset' . PHP_EOL;
ssBrowser();
ssPassword('member');
$ssHalf = $_SESSION;
$ssLink = bin2hex(random_bytes(32));
ldRun('INSERT INTO `tblPasswordResets` (`userID`, `tokenHash`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))', 'is', [$ssMember, hash('sha256', $ssLink)]);
ldRun('UPDATE `tblUsers` SET `secondStepFailedCount` = 5, `secondStepLockedUntil` = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE `userID` = ?', 'i', [$ssMember]);
$ssResult = resetPasswordWithToken($ssLink, 'New-pass-member-1!');
ldCheck($ssResult['success'] && str_contains((string) $ssResult['message'], 'second sign-in step is still on'), 'the reset works and says the step stays on');
ldCheck(secondStepIsOn($ssMember) === true && count(secondStepMethods($ssMember)['passkeys']) === 1 && count(secondStepMethods($ssMember)['apps']) === 1, 'app and passkey are kept');
ldCheck(ssWrongCount($ssMember) === 5 && ldValue('SELECT `secondStepLockedUntil` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssMember]) === null, 'the wait is over, the count is not');
$_SESSION = $ssHalf;
ldCheck(secondStepSignIn('app', ['second_step_code' => ssAppCode($ssMember)])['reason'] === 'start_again' && currentUser() === null, 'a half sign-in with the old password can not be finished');
ssBrowser();
$ssResult = ssPassword('member', 'New-pass-member-1!');
ldCheck(($ssResult['data']['second_step_required'] ?? false) === true && currentUser() === null, 'the new password alone does not sign in');

// ==============================================================================
echo 'H. Removing' . PHP_EOL;
ldCheck(secondStepSignIn('app', ['second_step_code' => ssAppCode($ssMember)])['ok'], 'signed in again');
$ssAppID     = (int) secondStepMethods($ssMember)['apps'][0]['secondStepAppID'];
$ssPasskeyID = (int) secondStepMethods($ssMember)['passkeys'][0]['webauthnID'];
ldCheck(secondStepRemove($ssMember, 'app', $ssAppID)['reason'] === 'confirm' && secondStepTurnOff($ssMember)['reason'] === 'confirm', 'nothing without "confirm it is you"');
ldRun('UPDATE `tblUserSessions` SET `secondStepAt` = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE `sessionID` = ?', 's', [$_SESSION[CUERCODE_SESSION_TOKEN_KEY]]);
ldRun('UPDATE `tblUsers` SET `secondStepOnAt` = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE `userID` = ?', 'i', [$ssMember]);
ldCheck(secondStepConfirmNeeds($ssMember)['step'] === true && secondStepConfirm($ssMember, ['current_password' => 'New-pass-member-1!'])['ok'] === false, 'some minutes later the step is asked for again, not only the password');
ldCheck(secondStepConfirm($ssMember, ['current_password' => 'New-pass-member-1!', 'second_step_method' => 'passkey'] + $ssUse($ssDevice, $ssMember, 'confirm', 2))['ok'], '...a passkey does it');
$ssResult = secondStepReplaceRecoveryCodes($ssMember);
ldCheck($ssResult['ok'] && count($ssResult['codes']) === 10 && secondStepCheckRecoveryCode($ssMember, $ssCodes[5])['reason'] === 'wrong', 'new recovery codes end the old ones');
ldCheck(secondStepRemove($ssOther, 'app', $ssAppID)['ok'] === false, 'another account cannot remove it');
ldCheck(secondStepRemove($ssMember, 'app', $ssAppID)['ok'] && secondStepIsOn($ssMember) === true, 'removing one of two leaves the step on');
ldCheck(secondStepRemove($ssMember, 'passkey', $ssPasskeyID)['ok'] && secondStepIsOn($ssMember) === false && secondStepMethods($ssMember)['codesLeft'] === 0, 'removing the last turns it off, codes too');
ldCheck(ldRows('SELECT `endedReason`, `secretEncrypted` FROM `tblSecondStepApps` WHERE `userID` = ?', 'i', [$ssMember]) === [['endedReason' => 'unlinked', 'secretEncrypted' => null]], 'the record stays, without its secret');
ldCheck(currentUser() !== null, 'still signed in');

$ssResult = ssTurnOnWithApp($ssAdmin, 'admin');
ldCheck($ssResult['ok'], 'a Global Admin turns it on');
ldSetting('admin_second_step_required', '1');
$ssAppID = (int) secondStepMethods($ssAdmin)['apps'][0]['secondStepAppID'];
ldCheck(secondStepRequiredForAdmins() && secondStepTurnOff($ssAdmin)['reason'] === 'refused' && secondStepRemove($ssAdmin, 'app', $ssAppID)['reason'] === 'refused' && secondStepIsOn($ssAdmin) === true, 'once required, an admin cannot turn it off');
$ssOwn = pretendPasskeyMake('RS256', 'cuercode.net');
ldCheck(secondStepAddPasskey($ssAdmin, $ssNew($ssOwn, $ssAdmin))['ok'] && secondStepRemove($ssAdmin, 'app', $ssAppID)['ok'], '...but can add a passkey and then remove the app');
ldCheck(secondStepMustKeep($ssMember) === false, 'members are not affected');

// ==============================================================================
echo 'I. The ways back' . PHP_EOL;
getDB()->begin_transaction();
$ssRemoved = accountRemoveOtherWaysIn($ssAdmin, true);
getDB()->commit();
ldCheck(($ssRemoved['second_step_turned_off'] ?? 0) === 1 && $ssRemoved['passkeys_removed'] === 1 && secondStepIsOn($ssAdmin) === false, 'the recovery file and the command line turn the step off, passkeys and all');
ssBrowser();
ssPassword('admin');
ldCheck(currentUser() !== null, '...and the admin can sign in');

// ==============================================================================
echo 'J. Erasing' . PHP_EOL;
require_once CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php';
ssTurnOnWithApp($ssOther, 'other');
$ssResult = eraseUserAccount($ssOther, 'Ld-pass-other', true);
ldCheck($ssResult['success'] && ldRows('SELECT `endedReason`, `secretEncrypted`, `nickname`, (`detailsRemovedAt` IS NOT NULL) AS `emptied` FROM `tblSecondStepApps` WHERE `userID` = ?', 'i', [$ssOther]) === [['endedReason' => 'account_erased', 'secretEncrypted' => null, 'nickname' => null, 'emptied' => 1]], 'the app\'s record is emptied');
ldCheck((int) ldValue('SELECT COUNT(*) FROM `tblSecondStepRecoveryCodes` WHERE `userID` = ? AND `codeHash` IS NOT NULL', 'i', [$ssOther]) === 0 && ldValue('SELECT `secondStepOnAt` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ssOther]) === null, '...and the recovery codes');

// ==============================================================================
echo 'K. Secrets' . PHP_EOL;
ldCheck(ldWhere(totpBase32Encode($ssSecret)) === [] && ldWhere(bin2hex($ssSecret)) === [], 'no app secret is stored readable');
ldCheck(ldWhere($ssCodes[0]) === [] && ldWhere(recoveryCodeClean($ssCodes[3])) === [], 'no recovery code is');

ldFinish($ssName);
