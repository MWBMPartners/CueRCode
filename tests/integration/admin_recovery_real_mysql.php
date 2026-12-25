<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: emergency admin recovery (#234)
 * ==============================================================================
 *
 * Path: tests/integration/admin_recovery_real_mysql.php
 *
 * Over real HTTP (PHP's built-in server, human_check_http_router.php) against
 * a real MySQL or MariaDB server:
 *   A. the page is an ordinary 404 with no file, with a bad file, without
 *      HTTPS and on a test copy, and a POST then changes nothing;
 *   B. with a good file: the page, its headers, the form's security token,
 *      another site's form, a weak or mistyped password (not counted);
 *   C. wrong codes: counted, a limit for one address that never holds up the
 *      right code, never cancelling the file, and at most 20 written to the change log;
 *   D. an address that is not a working Global Admin: one answer for all, the
 *      file cancelled, and refused if uploaded again;
 *   E. a real recovery, with the human check broken and the email queue
 *      missing: password, lock, every other way in, the change log, signed
 *      in, other accounts untouched, the file gone and refused if uploaded
 *      again; then one with email working: every Global Admin is told;
 *   F. nothing is kept when the change log cannot be written or the file
 *      cannot be removed;
 *   G. at the same moment (separate processes): one right code works once;
 *      eight wrong ones are all counted and the file stays;
 *   H. no code or password is in any log.
 *
 * It puts a recovery file in this checkout's own _auth_keys/ folder (never
 * committed) and removes it again; it refuses to start if one is there.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_recovery CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/admin_recovery_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#234)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$raSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$raFile     = $raSiteRoot . '_auth_keys' . DIRECTORY_SEPARATOR . 'admin-recovery.txt';

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function raEnv(string $raKey): string
{
    $raValue = getenv('CUERCODE_IT_DB_' . $raKey);
    if ($raValue === false) {
        return '';
    }
    return $raValue;
}

$raDbName = raEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $raDbName) !== 1 || raEnv('HOST') === '' || raEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$raPort = raEnv('PORT');
if ($raPort === '') {
    $raPort = '3306';
}
$raKeyText = (string) getenv('CUERCODE_IT_ENCRYPTION_KEY');
if ($raKeyText === '') {
    $raKeyText = bin2hex(random_bytes(16));
}
if (!isset($argv[4])) {
    putenv('CUERCODE_DEV_SITE_COPY=live');
} else {
    putenv('CUERCODE_DEV_SITE_COPY=' . $argv[4]);
}
define('DB_HOST', raEnv('HOST'));
define('DB_PORT', (int) $raPort);
define('DB_USER', raEnv('USER'));
define('DB_PASS', raEnv('PASS'));
define('DB_NAME', $raDbName);
define('ENCRYPTION_KEY', $raKeyText);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==============================================================================
// 👶 Child mode: one attempt at the same moment as its siblings (G)
// php <this file> --attempt <visitor address> <start time> [copy], "code password" on stdin
// ==============================================================================
if (isset($argv[1]) && $argv[1] === '--attempt') {
    $raWords = explode(' ', trim((string) stream_get_contents(STDIN)));
    require_once $raSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_recovery.php';
    $_SERVER['REMOTE_ADDR'] = $argv[2];
    while (microtime(true) < (float) $argv[3]) {
        usleep(1000);
    }
    echo adminRecoveryAttempt(['HTTPS' => 'on'], $raWords[0], $raWords[1], $raWords[1])['outcome'];
    exit(0);
}

if (file_exists($raFile) || is_link($raFile)) {
    fwrite(STDERR, 'Refusing to run: there is already a file at ' . $raFile . '.' . PHP_EOL);
    exit(2);
}
register_shutdown_function(static function () use ($raFile): void {
    @unlink($raFile);
});

// ==============================================================================
// 🧱 A fresh database, as the installer leaves it, with every upgrade
// ==============================================================================
$raDb = new mysqli(raEnv('HOST'), raEnv('USER'), raEnv('PASS'), '', (int) $raPort);
echo 'Server: ' . $raDb->server_info . PHP_EOL;
$raDb->query('DROP DATABASE IF EXISTS `' . $raDbName . '`');
$raDb->query('CREATE DATABASE `' . $raDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$raDb->select_db($raDbName);
$raDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $raSqlFile) {
    $raDb->multi_query((string) file_get_contents($raSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $raSqlFile));
    do {
        $raStored = $raDb->store_result();
        if ($raStored instanceof mysqli_result) {
            $raStored->free();
        }
    } while ($raDb->more_results() && $raDb->next_result());
}

require_once $raSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
require_once CUERCODE_FUNCTIONS_DIR . 'fn_admin_recovery.php';
adminLoadMigrationEngine();
$raUpgrade = migrationApplyPending(getDB(), 'cli:integration', false);
if ($raUpgrade['status'] !== 'ok') {
    fwrite(STDERR, 'The upgrades did not apply.' . PHP_EOL);
    exit(1);
}

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$raFailed  = 0;
$raCount   = 0;
$raSecrets = [];

/**
 * 📝 Record one check and print it.
 */
function raCheck(bool $raPassed, string $raWhat): void
{
    $GLOBALS['raCount']++;
    if ($raPassed) {
        echo '    ok   ' . $raWhat . PHP_EOL;
    } else {
        $GLOBALS['raFailed']++;
        echo '    FAIL ' . $raWhat . PHP_EOL;
    }
}

/**
 * 🔤 One value from the test database ('' when none).
 */
function raValue(mysqli $raDb, string $raSql): string
{
    $raRow = $raDb->query($raSql)->fetch_row();
    if (!is_array($raRow)) {
        return '';
    }
    return (string) $raRow[0];
}

/**
 * 🎲 A new secret, remembered for the check that no log holds it.
 */
function raSecret(): string
{
    $raMade = bin2hex(random_bytes(32));
    $GLOBALS['raSecrets'][] = $raMade;
    return $raMade;
}

/**
 * 📄 Put a recovery file in place.
 */
function raPut(string $raCode, string $raEmail, int $raSeconds = 1800): void
{
    file_put_contents(
        $GLOBALS['raFile'],
        "CueRCode admin recovery file v1\ncode-sha256: " . hash('sha256', $raCode) . "\nemail: " . $raEmail
            . "\nexpires-utc: " . gmdate('Y-m-d\TH:i:s\Z', time() + $raSeconds) . "\n"
    );
}

/**
 * 🌐 One request from the visitor address 127.0.0.$raFrom; cookies kept in the jar.
 *
 * @param array<string, string>      $raJar
 * @param array<string, string>|null $raForm Null = GET
 * @param array<int, string>         $raHeaders
 * @return array{status: int, body: string, headers: string}
 */
function raRequest(string $raUrl, array &$raJar, ?array $raForm = null, int $raFrom = 1, array $raHeaders = []): array
{
    $raPairs = [];
    foreach ($raJar as $raName => $raValue) {
        $raPairs[] = $raName . '=' . $raValue;
    }
    if ($raPairs !== []) {
        $raHeaders[] = 'Cookie: ' . implode('; ', $raPairs);
    }
    $raHttp = ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0];
    if ($raForm !== null) {
        $raHttp['method']  = 'POST';
        $raHttp['content'] = http_build_query($raForm);
        $raHeaders[]       = 'Content-Type: application/x-www-form-urlencoded';
    }
    $raHttp['header'] = implode("\r\n", $raHeaders);

    $raBody = (string) file_get_contents($raUrl, false, stream_context_create(['http' => $raHttp, 'socket' => ['bindto' => '127.0.0.' . $raFrom . ':0']]));
    preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $raMatch);
    foreach ($http_response_header as $raLine) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $raLine, $raCookie) === 1) {
            $raJar[$raCookie[1]] = $raCookie[2];
        }
    }
    return ['status' => (int) $raMatch[1], 'body' => $raBody, 'headers' => implode("\n", $http_response_header)];
}

/**
 * 📤 Open the page and send its form.
 *
 * @param array<string, string> $raJar
 * @param array<string, string> $raChange Fields to send differently
 * @param array<int, string>    $raHeaders
 * @return array{status: int, body: string, headers: string}
 */
function raSend(array &$raJar, string $raCode, string $raPassword, int $raFrom = 1, array $raChange = [], array $raHeaders = []): array
{
    $raUrl  = $GLOBALS['raUrl'] . '/admin-recovery/';
    $raPage = raRequest($raUrl, $raJar, null, $raFrom);
    $raToken = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $raPage['body'], $raMatch) === 1) {
        $raToken = $raMatch[1];
    }
    $raForm = array_merge(['csrf_token' => $raToken, 'recovery_code' => $raCode, 'new_password' => $raPassword, 'new_password_confirm' => $raPassword], $raChange);
    return raRequest($raUrl, $raJar, $raForm, $raFrom, $raHeaders);
}

/**
 * 👤 Make an account; returns its number.
 */
function raAccount(mysqli $raDb, string $raEmail, string $raPassword, ?int $raRole, string $raStatus = 'active', bool $raChecked = true): int
{
    $raHash     = password_hash($raPassword, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
    $raVerified = null;
    if ($raChecked) {
        $raVerified = '2026-01-01 00:00:00';
    }
    $raStmt = $raDb->prepare('INSERT INTO `tblUsers` (`email`, `passwordHash`, `roleID`, `status`, `emailVerifiedAt`) VALUES (?, ?, ?, ?, ?)');
    $raStmt->bind_param('ssiss', $raEmail, $raHash, $raRole, $raStatus, $raVerified);
    $raStmt->execute();
    return (int) $raStmt->insert_id;
}

/**
 * 🚪 Give an account one of each way in, and a sign-in lock.
 */
function raWaysIn(mysqli $raDb, int $raUserID): void
{
    $raTag = bin2hex(random_bytes(16));
    $raDb->query("INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES ('" . $raTag . $raTag . "', " . $raUserID . ', DATE_ADD(NOW(), INTERVAL 1 DAY))');
    $raDb->query("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`) VALUES ('" . $raTag . "', 'cuercode_abc', " . $raUserID . ')');
    $raDb->query("INSERT INTO `tblPasswordResets` (`userID`, `tokenHash`, `expiresAt`) VALUES (" . $raUserID . ", '" . $raTag . $raTag . "', DATE_ADD(NOW(), INTERVAL 1 HOUR))");
    $raDb->query("INSERT INTO `tblUserOAuth` (`userID`, `provider`, `providerSubjectID`) VALUES (" . $raUserID . ", 'google', '" . $raTag . "')");
    $raDb->query("INSERT INTO `tblWebAuthnCredentials` (`userID`, `credentialID`, `publicKey`) VALUES (" . $raUserID . ", '" . $raTag . "', 'x')");
    $raDb->query('UPDATE `tblUsers` SET `failedLoginCount` = 5, `lockedUntil` = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE `userID` = ' . $raUserID);
}

/**
 * 🔢 How many ways in are left, in the order raWaysIn() makes them.
 */
function raWaysLeft(mysqli $raDb, int $raUserID): string
{
    return raValue($raDb, 'SELECT CONCAT_WS(\',\', '
        . '(SELECT COUNT(*) FROM `tblUserSessions` WHERE `userID` = ' . $raUserID . ' AND `revokedAt` IS NULL), '
        . '(SELECT COUNT(*) FROM `tblAPIKeys` WHERE `userID` = ' . $raUserID . ' AND `isActive` = 1), '
        . '(SELECT COUNT(*) FROM `tblPasswordResets` WHERE `userID` = ' . $raUserID . ' AND `usedAt` IS NULL), '
        . '(SELECT COUNT(*) FROM `tblUserOAuth` WHERE `userID` = ' . $raUserID . ' AND `providerSubjectID` NOT LIKE \'ended:%\'), '
        . '(SELECT COUNT(*) FROM `tblWebAuthnCredentials` WHERE `userID` = ' . $raUserID . ' AND `credentialID` NOT LIKE \'ended:%\'))');
}

/**
 * 🧾 Everything about the accounts that a refusal must leave alone.
 */
function raAccounts(mysqli $raDb): string
{
    return (string) json_encode($raDb->query('SELECT `userID`, `email`, `passwordHash`, `roleID`, `status`, `emailVerifiedAt`, `failedLoginCount`, `lockedUntil` FROM `tblUsers` ORDER BY `userID`')->fetch_all());
}

/**
 * 🖥️ Start a web server acting as one copy; returns its address.
 */
function raServer(string $raCopy, bool $raHttps): string
{
    $raSocket  = stream_socket_server('tcp://127.0.0.1:0');
    $raAddress = (string) stream_socket_get_name($raSocket, false);
    fclose($raSocket);
    $raServerEnv = getenv();
    $raServerEnv['CUERCODE_IT_HC_DB']          = DB_NAME;
    $raServerEnv['CUERCODE_IT_ENCRYPTION_KEY'] = ENCRYPTION_KEY;
    $raServerEnv['CUERCODE_DEV_SITE_COPY']     = $raCopy;
    $raServerEnv['CUERCODE_IT_HTTPS']          = (string) (int) $raHttps;
    $raStarted = itWebServerStart(['-d', 'disable_functions=curl_init', '-S', $raAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $GLOBALS['raLog'], $raServerEnv);
    $raDeadline = microtime(true) + 20;
    while ($raStarted !== null && !itWebServerAnswers($raAddress) && microtime(true) < $raDeadline) {
        usleep(50000);
    }
    return 'http://' . $raAddress;
}

$raOldPassword = raSecret();
$raOwner = raAccount($raDb, 'owner@example.test', $raOldPassword, 1);
$raOther = raAccount($raDb, 'second-admin@example.test', $raOldPassword, 1);
raAccount($raDb, 'member@example.test', $raOldPassword, null);
raAccount($raDb, 'role-two@example.test', $raOldPassword, 2);
raAccount($raDb, 'suspended@example.test', $raOldPassword, 1, 'suspended');
raAccount($raDb, 'deleted@example.test', $raOldPassword, 1, 'deleted');
raAccount($raDb, 'waiting@example.test', $raOldPassword, 1, 'pending', false);
raWaysIn($raDb, $raOwner);
raWaysIn($raDb, $raOther);

$raLog = (string) tempnam(sys_get_temp_dir(), 'cuer-recovery-');
$raUrl = raServer('live', true);
$raFormMark = 'name="recovery_code"';

// ==============================================================================
echo 'A. No page without a valid file' . PHP_EOL;
// ==============================================================================
$raBefore = raAccounts($raDb);
$raJar    = [];
$raCode   = raSecret();
$raNew    = raSecret();
$raIsMissing = static function (array $raAnswer) use ($raFormMark): bool {
    return $raAnswer['status'] === 404 && !str_contains($raAnswer['body'], $raFormMark) && str_contains($raAnswer['body'], "We can't find that page");
};
raCheck($raIsMissing(raRequest($raUrl . '/admin-recovery/', $raJar)), 'no file: the ordinary 404 page');
raCheck($raIsMissing(raSend($raJar, $raCode, $raNew)), 'no file: a POST is a 404 too');
raCheck(raValue($raDb, 'SELECT COUNT(*) FROM `tblErrorLog`') === '0', 'no file: nothing is logged');
raPut($raCode, 'owner@example.test', 7200);
raCheck($raIsMissing(raRequest($raUrl . '/admin-recovery/', $raJar)), 'two hours ahead: 404');
raRequest($raUrl . '/admin-recovery/', $raJar);
raCheck(raValue($raDb, "SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorTitle` = 'Admin recovery file refused'") === '1', 'the reason is in the error log, once however often it is asked');
raPut($raCode, 'owner@example.test', -1);
raCheck($raIsMissing(raRequest($raUrl . '/admin-recovery/', $raJar)), 'run out: 404');
file_put_contents($raFile, "<?php echo 'run';\n");
$raAnswer = raRequest($raUrl . '/admin-recovery/', $raJar);
raCheck($raIsMissing($raAnswer) && !str_contains($raAnswer['body'], "echo 'run'"), 'not a recovery file: 404, neither run nor shown');

raPut($raCode, 'owner@example.test');
$raDb->query('RENAME TABLE `tblAdminAuditLog` TO `tblAdminAuditLog_away`');
raCheck($raIsMissing(raRequest($raUrl . '/admin-recovery/', $raJar)), 'a good file but no change log to write to: 404');
$raDb->query('RENAME TABLE `tblAdminAuditLog_away` TO `tblAdminAuditLog`');
$raPlain = raServer('live', false);
raCheck($raIsMissing(raRequest($raPlain . '/admin-recovery/', $raJar, null, 1, ['X-Forwarded-Proto: https'])), 'a good file without HTTPS: 404, whatever the visitor claims');
$raAlpha = raServer('alpha', true);
$raAnswer = raRequest($raAlpha . '/admin-recovery/', $raJar, ['recovery_code' => $raCode, 'new_password' => $raNew, 'new_password_confirm' => $raNew]);
raCheck($raAnswer['status'] !== 200 && !str_contains($raAnswer['body'], $raFormMark) && is_file($raFile), 'a good file on a test copy: no page, and the file is not used (answered ' . $raAnswer['status'] . ')');
raCheck(raAccounts($raDb) === $raBefore, 'no account changed');

// ==============================================================================
echo 'B. The page and its form' . PHP_EOL;
// ==============================================================================
$raPage = raRequest($raUrl . '/admin-recovery/', $raJar);
raCheck($raPage['status'] === 200 && str_contains($raPage['body'], $raFormMark), 'a good file: the form is shown');
raCheck(preg_match('/^Cache-Control: .*no-store/mi', $raPage['headers']) === 1 && preg_match('/^X-Robots-Tag: noindex/mi', $raPage['headers']) === 1 && preg_match('/^X-Frame-Options: DENY/mi', $raPage['headers']) === 1, 'never stored, indexed or framed');
raCheck(!str_contains($raPage['body'], 'owner@example.test') && !str_contains($raPage['body'], hash('sha256', $raCode)), 'the page does not show the address or the hash');
raCheck(raSend($raJar, $raCode, $raNew, 1, ['csrf_token' => 'x'])['status'] === 403, 'a wrong form token is refused');
$raEmptyJar = [];
raCheck(raRequest($raUrl . '/admin-recovery/', $raEmptyJar, ['recovery_code' => $raCode, 'new_password' => $raNew, 'new_password_confirm' => $raNew])['status'] === 403, 'no form token is refused');
raCheck(raSend($raJar, $raCode, $raNew, 1, [], ['Origin: https://evil.example'])['status'] === 403, "another website's form is refused");
raCheck(raSend($raJar, ' ', $raNew)['status'] === 422, 'an empty code is a slip');
raCheck(raSend($raJar, $raCode, 'short')['status'] === 422, 'right code, short password: asked again');
raCheck(raSend($raJar, $raCode, $raNew, 1, ['new_password_confirm' => 'different'])['status'] === 422, 'right code, two different passwords: asked again');
raCheck(raValue($raDb, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `entityType` = 'recovery_file'") === '0' && is_file($raFile) && raAccounts($raDb) === $raBefore, 'none of these is counted, uses the file or changes an account');

// ==============================================================================
echo 'C. Wrong codes' . PHP_EOL;
// ==============================================================================
foreach ([1, 2, 3] as $raTry) {
    $raAnswer = raSend($raJar, raSecret(), $raNew);
    raCheck($raAnswer['status'] === 403 && !str_contains($raAnswer['body'], 'minutes'), 'wrong code ' . $raTry . ' is refused, with no wait promised');
}
$raAnswer = raSend($raJar, raSecret(), $raNew);
raCheck($raAnswer['status'] === 429 && is_file($raFile) && str_contains($raAnswer['body'], 'The right code still works'), 'after three, a fourth wrong one from this address is told "too many"');
raCheck(raValue($raDb, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `entityType` = 'recovery_file'") === '3', 'and is not written to the change log');
raCheck(raSend($raJar, $raCode, 'short')['status'] === 422 && is_file($raFile), 'but the right code is accepted from the same address at once');
// 🧍 Strangers at seven more addresses, three wrong codes each: 24 in all.
$raRefused = 0;
for ($raFrom = 21; $raFrom <= 27; $raFrom++) {
    $raJar2 = [];
    for ($raTry = 1; $raTry <= 3; $raTry++) {
        $raAnswer = raSend($raJar2, raSecret(), $raNew, $raFrom);
        if ($raAnswer['status'] === 403 && str_contains($raAnswer['body'], 'not right') && str_contains($raAnswer['body'], $raFormMark)) {
            $raRefused++;
        }
    }
}
raCheck($raRefused === 21 && is_file($raFile), 'wrong codes from many addresses are all refused, and the file stays (' . $raRefused . ')');
raCheck(raValue($raDb, "SELECT CONCAT(COUNT(*), ' ', MIN(`action`), ' ', MAX(`action`)) FROM `tblAdminAuditLog` WHERE `entityType` = 'recovery_file'") === '20 admin.recovery_failed admin.recovery_failed', 'the change log holds the first 20 of them and no cancelling');
$raJar2 = [];
raCheck(raSend($raJar2, $raCode, 'short', 28)['status'] === 422 && is_file($raFile), 'the owner\'s right code is still accepted, from another address');
raCheck(raAccounts($raDb) === $raBefore, 'no account changed');

// ==============================================================================
echo 'D. Not a working Global Admin' . PHP_EOL;
// ==============================================================================
$raBodies = [];
foreach (['nobody', 'member', 'role-two', 'suspended', 'deleted', 'waiting'] as $raWho) {
    $raCode = raSecret();
    raPut($raCode, $raWho . '@example.test');
    $raJarD   = [];
    $raAnswer = raSend($raJarD, $raCode, $raNew, 4);
    preg_match('/Nothing was changed, and the recovery file[^<]*/', $raAnswer['body'], $raMatch);
    $raBodies[] = $raAnswer['status'] . ($raMatch[0] ?? 'no message');
    raCheck(!file_exists($raFile) && raAccounts($raDb) === $raBefore, $raWho . ': refused, nothing changed, the file is cancelled');
}
raCheck(raValue($raDb, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'admin.recovery_cancelled'") === '6', 'each cancelling is in the change log');
raPut($raCode, 'waiting@example.test');
$raJarD = [];
raCheck($raIsMissing(raRequest($raUrl . '/admin-recovery/', $raJarD, null, 4)) && $raIsMissing(raSend($raJarD, $raCode, $raNew, 4)), 'a cancelled file uploaded again: 404');
raCheck(count(array_unique($raBodies)) === 1 && str_starts_with($raBodies[0], '403Nothing'), 'the answer is the same for all six');

// ==============================================================================
echo 'E. A real recovery' . PHP_EOL;
// ==============================================================================
// 🤖 The human check is on but cannot work, and the email queue is missing.
setConfig('turnstile_site_key', '1x00000000000000000000AA');
setConfig('turnstile_secret_key', '1x0000000000000000000000000000000AA');
$raDb->query('RENAME TABLE `tblEmailQueue` TO `tblEmailQueue_away`');
$raJarLogin = [];
preg_match('/name="csrf_token" value="([^"]+)"/', raRequest($raUrl . '/login/', $raJarLogin)['body'], $raMatch);
raRequest($raUrl . '/login/', $raJarLogin, ['csrf_token' => $raMatch[1], 'login_submit' => '1', 'email' => 'member@example.test', 'password' => $raOldPassword]);
raCheck(raRequest($raUrl . '/account/', $raJarLogin)['status'] === 302, 'the ordinary sign-in form is closed, even with the right password');
$raOthersBefore = raValue($raDb, 'SELECT CONCAT_WS(\'|\', `passwordHash`, `failedLoginCount`, `lockedUntil`) FROM `tblUsers` WHERE `userID` = ' . $raOther);

$raCode = raSecret();
$raNew  = raSecret();
raPut($raCode, 'OWNER@example.test');
$raJarE   = [];
$raAnswer = raSend($raJarE, $raCode, $raNew, 5);
raCheck($raAnswer['status'] === 200 && str_contains($raAnswer['body'], 'Your new password is set'), 'the right code works although the human check and the email queue are broken');
raCheck(!file_exists($raFile), 'the file is deleted');
$raHash = raValue($raDb, 'SELECT `passwordHash` FROM `tblUsers` WHERE `userID` = ' . $raOwner);
raCheck(password_verify($raNew, $raHash) && !password_verify($raOldPassword, $raHash), 'the new password works and the old one does not');
raCheck(raValue($raDb, 'SELECT CONCAT_WS(\',\', `roleID`, `status`, `failedLoginCount`, `lockedUntil` IS NULL) FROM `tblUsers` WHERE `userID` = ' . $raOwner) === '1,active,0,1', 'the sign-in lock is cleared; role and status are as they were');
raCheck(raWaysLeft($raDb, $raOwner) === '1,0,0,0,0', 'every other way in is gone; the one session is the new one');
raCheck(raRequest($raUrl . '/admin/', $raJarE)['status'] === 200, 'signed in: the admin area opens');
raCheck(raWaysLeft($raDb, $raOther) === '1,1,1,1,1' && raValue($raDb, 'SELECT CONCAT_WS(\'|\', `passwordHash`, `failedLoginCount`, `lockedUntil`) FROM `tblUsers` WHERE `userID` = ' . $raOther) === $raOthersBefore, 'the other Global Admin is untouched');
raCheck(raValue($raDb, 'SELECT COUNT(*) FROM `tblUsers` WHERE `roleID` = 1') === '5', 'no admin was made');
$raAudit = (string) json_encode($raDb->query("SELECT * FROM `tblAdminAuditLog` WHERE `action` = 'admin.recovery'")->fetch_all(MYSQLI_ASSOC));
raCheck(substr_count($raAudit, 'auditID') === 1 && str_contains($raAudit, hash('sha256', $raCode)) && str_contains($raAudit, 'api_keys_turned_off'), 'one change-log row says what was done');
raPut($raCode, 'owner@example.test');
$raJarAgain = [];
raCheck($raIsMissing(raRequest($raUrl . '/admin-recovery/', $raJarAgain, null, 6)) && $raIsMissing(raSend($raJarAgain, $raCode, $raNew, 6)), 'the used file uploaded again: 404');

$raDb->query('RENAME TABLE `tblEmailQueue_away` TO `tblEmailQueue`');
$raCode = raSecret();
raPut($raCode, 'owner@example.test');
$raJarE = [];
raCheck(raSend($raJarE, $raCode, $raNew, 6)['status'] === 200, 'a new file works again');
raCheck(raValue($raDb, 'SELECT GROUP_CONCAT(`toAddress` ORDER BY `toAddress`) FROM `tblEmailQueue`') === 'owner@example.test,second-admin@example.test', 'with email working, every working Global Admin is told, and nobody else');

// ==============================================================================
echo 'F. All or nothing' . PHP_EOL;
// ==============================================================================
$raBefore = raAccounts($raDb);
$raWays   = raWaysLeft($raDb, $raOther);
$raCode   = raSecret();
raPut($raCode, 'second-admin@example.test');
$raDb->query("CREATE TRIGGER `raRefuse` BEFORE INSERT ON `tblAdminAuditLog` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
$raJarF = [];
raCheck(raSend($raJarF, $raCode, $raNew, 7)['status'] === 503 && raAccounts($raDb) === $raBefore && raWaysLeft($raDb, $raOther) === $raWays, 'the change log cannot be written: nothing is kept');
$raAnswer = raSend($raJarF, raSecret(), $raNew, 7);
raCheck($raAnswer['status'] === 503 && str_contains($raAnswer['body'], 'Try again in a minute') && is_file($raFile), 'a wrong code that cannot be counted: try again, and the file stays');
$raDb->query('DROP TRIGGER `raRefuse`');
raCheck(raSend($raJarF, $raCode, 'short', 7)['status'] === 422, 'and the right code is accepted once the change log works again');

$raStuck = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuer-recovery-stuck-' . bin2hex(random_bytes(6));
mkdir($raStuck);
$raAnswer = adminRecoveryReset(hash('sha256', raSecret()), 'second-admin@example.test', hashPassword($raNew), $raStuck);
rmdir($raStuck);
raCheck($raAnswer['outcome'] === 'failed' && raAccounts($raDb) === $raBefore && raWaysLeft($raDb, $raOther) === $raWays && raValue($raDb, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'admin.recovery'") === '2', 'the file cannot be removed: nothing is kept');

// ==============================================================================
echo 'G. At the same moment' . PHP_EOL;
// ==============================================================================
$raTogether = static function (array $raCodes, string $raCopy = 'live') use ($raNew, $raKeyText): array {
    $raStart    = sprintf('%.3f', microtime(true) + 1.5);
    $raChildEnv = ['CUERCODE_IT_ENCRYPTION_KEY' => $raKeyText] + getenv();
    $raChildren = [];
    foreach ($raCodes as $raNumber => $raChildCode) {
        $raProcess = proc_open([PHP_BINARY, __FILE__, '--attempt', '198.51.100.' . ($raNumber + 1), $raStart, $raCopy], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $GLOBALS['raLog'], 'a']], $raPipes, null, $raChildEnv);
        fwrite($raPipes[0], $raChildCode . ' ' . $raNew);
        fclose($raPipes[0]);
        $raChildren[] = [$raProcess, $raPipes[1]];
    }
    $raOutcomes = [];
    foreach ($raChildren as $raChild) {
        $raOutcomes[] = (string) stream_get_contents($raChild[1]);
        proc_close($raChild[0]);
    }
    sort($raOutcomes);
    return $raOutcomes;
};
$raCode = raSecret();
raPut($raCode, 'second-admin@example.test');
$raOutcomes = array_merge($raTogether([$raCode], 'alpha'), $raTogether([$raCode], 'unknown'));
raCheck($raOutcomes === ['not_found', 'not_found'] && is_file($raFile), "the page's own rule, behind the testers-only gate: a test copy, or one unsure which copy it is, refuses the right code (" . implode(' ', $raOutcomes) . ')');

$raHeld = $raDb->prepare('SELECT GET_LOCK(' . migrationLockNameSqlExpression() . ', 0)');
$raHeld->execute([CUERCODE_ADMIN_RECOVERY_LOCK_NAME]);
$raHeldAnswer = $raHeld->get_result()->fetch_row();
$raJarG = [];
raCheck((int) $raHeldAnswer[0] === 1 && raSend($raJarG, $raCode, $raNew, 8)['status'] === 503 && is_file($raFile), 'while another attempt holds the lock, even the right code waits');
$raDb->query('SELECT RELEASE_ALL_LOCKS()');

$raOutcomes = $raTogether(array_fill(0, 6, $raCode));
raCheck(count(array_keys($raOutcomes, 'done', true)) === 1 && count(array_diff($raOutcomes, ['done', 'not_found', 'busy'])) === 0, 'six with the right code: one works (' . implode(' ', $raOutcomes) . ')');

$raCode = raSecret();
raPut($raCode, 'second-admin@example.test');
$raOutcomes = $raTogether([raSecret(), raSecret(), raSecret(), raSecret(), raSecret(), raSecret(), raSecret(), raSecret()]);
$raCounted  = raValue($raDb, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'admin.recovery_failed' AND `entityKey` = '" . hash('sha256', $raCode) . "'");
raCheck($raCounted === '8' && is_file($raFile) && $raOutcomes === array_fill(0, 8, 'wrong'), 'eight wrong codes: all counted, and the file stays (' . implode(' ', $raOutcomes) . ')');
unlink($raFile);

// ==============================================================================
echo 'H. No secret in any log' . PHP_EOL;
// ==============================================================================
$raLogs = (string) file_get_contents($raLog);
foreach (['tblAdminAuditLog', 'tblActivityLog', 'tblErrorLog', 'tblEmailQueue', 'tblAPIRateLog'] as $raTable) {
    $raLogs .= json_encode($raDb->query('SELECT * FROM `' . $raTable . '`')->fetch_all(), JSON_INVALID_UTF8_SUBSTITUTE);
}
$raFound = 0;
foreach ($raSecrets as $raOne) {
    if (str_contains($raLogs, $raOne)) {
        $raFound++;
    }
}
raCheck(strlen($raLogs) > 1000 && $raFound === 0, count($raSecrets) . ' codes and passwords: none is in a log table, the email queue or the server log');

unlink($raLog);
echo PHP_EOL . $raCount . ' checks, ' . $raFailed . ' failed.' . PHP_EOL;
if ($raFailed > 0) {
    exit(1);
}
exit(0);
