<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check for the FIRST Global Admin (#210)
 * ==============================================================================
 *
 * Path: tests/integration/first_admin_real_mysql.php
 *
 * tests/test_first_admin.php proves the decisions without a database. This
 * script proves, against one throwaway database set up the way the installer
 * sets up a brand-new shared database (install.sql, seed_data.sql and every
 * numbered upgrade, no accounts at all), that `admin_access.php first-admin`:
 *
 *   A. starts from a database with no accounts and no Global Admin;
 *   B. refuses, changing nothing: on a copy that cannot tell which copy it is
 *      (decision 0085); from a pipe (no terminal), even with a password piped
 *      in, which is never echoed; for an email address that already has an
 *      account;
 *   C. makes nothing at all when it fails part-way (a database trigger forces
 *      the audit row to fail: no account is left behind), and refuses while
 *      another first-admin run holds the lock;
 *   D. the REAL command in a pretend terminal on the ALPHA copy: the name,
 *      the typed confirmation, a weak password, a mismatch and a good one;
 *      the typing never appears; the account is active, its email checked,
 *      role Global Admin, the typed password works and the admin gate lets it
 *      in; ONE admin.grant audit row by "cli:<user>", tagged alpha, saying the
 *      account was created, with no password or hash in it;
 *   E. once any account holds the role (working, suspended or deleted), every
 *      further run is refused and nothing is made; `list` shows the admin;
 *   F. four runs at the SAME moment (separate processes) on a database with
 *      no Global Admin: exactly one succeeds, the other three are refused,
 *      and exactly one account is made - with the server's usual isolation
 *      level and again with "read committed", where only the named lock
 *      keeps it to one;
 *   G. no password typed or piped during the run, and no stored hash,
 *      appears in the audit log, the activity log or the error log.
 *
 * Not covered: a real DreamHost shell (the copy comes from
 * CUERCODE_DEV_SITE_COPY here, the real identity rule for a checkout).
 *
 * It is NOT run by tests/run.php (which only picks up tests/test_*.php). How
 * to run it: tools/ci/run-integration-tests.sh, or by hand against a
 * throwaway server:
 *
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=33114 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_first_admin CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/first_admin_real_mysql.php
 *
 * ⚠️ SAFETY: it creates and DROPS the whole database named in
 *    CUERCODE_IT_DB_NAME and refuses (exit 2) unless that name starts with
 *    "cuercode_it_". It never reads _auth_keys/auth_creds.php. Passwords are
 *    random for each run and never printed.
 *
 * Exit codes: 0 every scenario passed | 1 a scenario failed or crashed |
 * 2 refused (unsafe database name, missing settings, server unreachable).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210)
 * @see         tests/test_first_admin.php
 * @see         tests/integration/admin_access_real_mysql.php - the pattern copied here
 * @see         web/CueRCode.net/_includes/cli/admin_access.php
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

$fiSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🔧 One CUERCODE_IT_DB_* value ('' when unset).
 */
function fiEnv(string $fiKey): string
{
    $fiValue = getenv('CUERCODE_IT_DB_' . $fiKey);
    if ($fiValue === false) {
        return '';
    }
    return $fiValue;
}

/**
 * 🗄️ Define the site's database constants for the test server (before any
 *    site code loads, so db_connect.php never looks for auth_creds.php).
 */
function fiDefineDatabase(string $fiDbName): void
{
    $fiPort = fiEnv('PORT');
    if ($fiPort === '') {
        $fiPort = '3306';
    }
    define('DB_HOST', fiEnv('HOST'));
    define('DB_PORT', (int) $fiPort);
    define('DB_USER', fiEnv('USER'));
    define('DB_PASS', fiEnv('PASS'));
    define('DB_NAME', $fiDbName);
    define('ENCRYPTION_KEY', bin2hex(random_bytes(16)));
}

/**
 * 🛡️ Is this a throwaway test database name?
 */
function fiSafeName(string $fiName): bool
{
    return preg_match('/^cuercode_it_[a-z0-9_]+$/', $fiName) === 1 && strlen($fiName) <= 64;
}

$fiArguments = array_slice($argv, 1);

/**
 * 🔎 The value of one --name=value argument ('' when absent).
 */
function fiArgument(array $fiList, string $fiName): string
{
    foreach ($fiList as $fiItem) {
        if (str_starts_with($fiItem, '--' . $fiName . '=')) {
            return substr($fiItem, strlen($fiName) + 3);
        }
    }
    return '';
}

// ==============================================================================
// 👶 Child mode 1: the REAL _includes/cli/admin_access.php
// php <this file> --run-admin-cli --db=<name> <admin_access arguments...>
// ==============================================================================
if (isset($fiArguments[0]) && $fiArguments[0] === '--run-admin-cli') {
    $fiChildDb = '';
    if (isset($fiArguments[1])) {
        $fiChildDb = fiArgument([$fiArguments[1]], 'db');
    }
    if (!fiSafeName($fiChildDb)) {
        fwrite(STDERR, 'Refusing: --db must be a cuercode_it_ test database.' . PHP_EOL);
        exit(9);
    }
    fiDefineDatabase($fiChildDb);
    $_SERVER['argv'] = array_merge(['admin_access.php'], array_slice($fiArguments, 2));
    require $fiSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'cli' . DIRECTORY_SEPARATOR . 'admin_access.php';
    // admin_access.php always exits itself.
    exit(99);
}

// ==============================================================================
// 👶 Child mode 2: one of several first-admin runs started at the same moment
// php <this file> --run-race --db=<name> --email=<address> --start=<unix time> [--isolation=rc]
// Prints one line: RACE-RESULT:{"exit":int,"message":string}
// ==============================================================================
if (isset($fiArguments[0]) && $fiArguments[0] === '--run-race') {
    $fiRaceDb    = fiArgument($fiArguments, 'db');
    $fiRaceEmail = fiArgument($fiArguments, 'email');
    $fiRaceAt    = (float) fiArgument($fiArguments, 'start');
    if (!fiSafeName($fiRaceDb) || $fiRaceEmail === '') {
        fwrite(STDERR, 'Refusing: bad arguments.' . PHP_EOL);
        exit(9);
    }
    fiDefineDatabase($fiRaceDb);
    require_once $fiSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $fiSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin.php';
    restore_error_handler();
    restore_exception_handler();

    // 🔑 Hashed BEFORE the shared start time, so every run reaches the
    //    database at the same moment.
    // 🔐 --isolation=rc: this run's transactions use "read committed".
    if (fiArgument($fiArguments, 'isolation') === 'rc') {
        getDB()->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $fiRaceHash = hashPassword('Race-' . bin2hex(random_bytes(10)));
    while (microtime(true) < $fiRaceAt) {
        usleep(1000);
    }
    $fiRaceOutcome = adminCliCreateFirstAdmin($fiRaceEmail, 'Race runner', 'cli:integration-race', $fiRaceHash, siteCopyCurrent());
    echo 'RACE-RESULT:' . json_encode(['exit' => $fiRaceOutcome['exitCode'], 'message' => $fiRaceOutcome['message']]) . PHP_EOL;
    exit(0);
}

// ==============================================================================
// 🛡️ Step 1: safety - only ever a throwaway database named cuercode_it_*
// ==============================================================================
$fiDbName = fiEnv('NAME');
if (!fiSafeName($fiDbName)) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (fiEnv('HOST') === '' || fiEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER (and CUERCODE_IT_DB_PORT / CUERCODE_IT_DB_PASS if needed).' . PHP_EOL);
    exit(2);
}

// 🏷️ This process acts as the live copy (the runner sets this; a run by hand may not).
if (getenv('CUERCODE_DEV_SITE_COPY') === false || trim((string) getenv('CUERCODE_DEV_SITE_COPY')) === '') {
    putenv('CUERCODE_DEV_SITE_COPY=live');
}

$fiPort = fiEnv('PORT');
if ($fiPort === '') {
    $fiPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==============================================================================
// ⏳ Step 2: wait for the server (up to 120 seconds)
// ==============================================================================
$fiServer    = null;
$fiDeadline  = microtime(true) + 120;
$fiLastError = '';
while ($fiServer === null && microtime(true) < $fiDeadline) {
    try {
        $fiServer = new \mysqli(fiEnv('HOST'), fiEnv('USER'), fiEnv('PASS'), '', (int) $fiPort);
    } catch (\Throwable $fiError) {
        $fiLastError = $fiError->getMessage();
        usleep(500000);
    }
}
if ($fiServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $fiLastError . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $fiServer->server_info . PHP_EOL;

// ==============================================================================
// 🧱 Step 3: a brand-new shared database, as the installer leaves it
// ==============================================================================
$fiServer->query('DROP DATABASE IF EXISTS `' . $fiDbName . '`');
$fiServer->query('CREATE DATABASE `' . $fiDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$fiServer->select_db($fiDbName);
$fiServer->query("SET time_zone = '+00:00'");

foreach (['install.sql', 'seed_data.sql'] as $fiSqlFile) {
    $fiSql = (string) file_get_contents($fiSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $fiSqlFile);
    $fiServer->multi_query($fiSql);
    do {
        $fiStored = $fiServer->store_result();
        if ($fiStored instanceof \mysqli_result) {
            $fiStored->free();
        }
    } while ($fiServer->more_results() && $fiServer->next_result());
    echo 'Loaded ' . $fiSqlFile . '.' . PHP_EOL;
}

fiDefineDatabase($fiDbName);
require_once $fiSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $fiSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'pretend_terminal.php';
restore_error_handler();
restore_exception_handler();
ini_set('display_errors', 'stderr');

adminLoadMigrationEngine();
$fiUpgrade = migrationApplyPending(getDB(), 'cli:integration', false);
echo 'Database upgrades: ' . $fiUpgrade['status'] . PHP_EOL;

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$fiChecks = [];

/**
 * 📝 Record one check and print it.
 */
function fiCheck(string $fiScenario, bool $fiPassed, string $fiWhat): void
{
    if (!isset($GLOBALS['fiChecks'][$fiScenario])) {
        $GLOBALS['fiChecks'][$fiScenario] = true;
    }
    if (!isset($GLOBALS['fiCheckCount'])) {
        $GLOBALS['fiCheckCount'] = 0;
    }
    $GLOBALS['fiCheckCount']++;
    if (!$fiPassed) {
        $GLOBALS['fiChecks'][$fiScenario] = false;
        echo '    FAIL ';
    } else {
        echo '    ok   ';
    }
    echo $fiWhat . PHP_EOL;
}

/**
 * 🌱 The environment for a child acting as $fiCopy (never a cron declaration).
 *
 * @return array<string, string>
 */
function fiChildEnv(string $fiCopy): array
{
    $fiEnvironment = getenv();
    unset($fiEnvironment['CUERCODE_SITE_COPY']);
    $fiEnvironment['CUERCODE_DEV_SITE_COPY'] = $fiCopy;
    return $fiEnvironment;
}

/**
 * 💻 Run the REAL admin_access.php as a child process acting as $fiCopy,
 *    with $fiStdin piped in (so NOT a terminal).
 *
 * @return array{exit: int, out: string, err: string}
 */
function fiCli(string $fiDb, array $fiCliArguments, string $fiCopy, string $fiStdin = ''): array
{
    $fiCommand = array_merge([PHP_BINARY, __FILE__, '--run-admin-cli', '--db=' . $fiDb], $fiCliArguments);
    $fiPipes   = [];
    $fiProcess = proc_open($fiCommand, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $fiPipes, null, fiChildEnv($fiCopy));
    if (!is_resource($fiProcess)) {
        return ['exit' => -1, 'out' => '', 'err' => 'proc_open failed'];
    }
    fwrite($fiPipes[0], $fiStdin);
    fclose($fiPipes[0]);
    $fiOut = (string) stream_get_contents($fiPipes[1]);
    fclose($fiPipes[1]);
    $fiErr = (string) stream_get_contents($fiPipes[2]);
    fclose($fiPipes[2]);
    return ['exit' => proc_close($fiProcess), 'out' => $fiOut, 'err' => $fiErr];
}

/**
 * 🔢 A COUNT(*) from the test database (raw connection, prepared).
 */
function fiCount(\mysqli $fiDb, string $fiSql, string $fiTypes = '', array $fiParams = []): int
{
    $fiStatement = $fiDb->prepare($fiSql);
    if ($fiTypes !== '') {
        $fiStatement->bind_param($fiTypes, ...$fiParams);
    }
    $fiStatement->execute();
    $fiRow = $fiStatement->get_result()->fetch_row();
    $fiStatement->close();
    if (!is_array($fiRow)) {
        return -1;
    }
    return (int) $fiRow[0];
}

/**
 * 🔎 One row from the test database (raw connection, prepared).
 */
function fiRow(\mysqli $fiDb, string $fiSql, string $fiTypes = '', array $fiParams = []): ?array
{
    $fiStatement = $fiDb->prepare($fiSql);
    if ($fiTypes !== '') {
        $fiStatement->bind_param($fiTypes, ...$fiParams);
    }
    $fiStatement->execute();
    $fiRow = $fiStatement->get_result()->fetch_assoc();
    $fiStatement->close();
    return $fiRow;
}

/** 📸 How many accounts exist, and how many hold the Global Admin role. */
$fiState = static function () use ($fiServer): string {
    return fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers`') . ' account(s), '
        . fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `roleID` = 1') . ' holding the role, '
        . fiCount($fiServer, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'admin.grant'") . ' grant row(s)';
};

$fiOwnerEmail = 'owner@it-first-admin.cuercode.invalid';
$fiPassword   = 'Owner-First-' . bin2hex(random_bytes(8));
$fiTyped      = [$fiPassword];

// ==============================================================================
// A. A brand-new shared database
// ==============================================================================
echo PHP_EOL . 'A. A brand-new shared database' . PHP_EOL;
fiCheck('A', $fiUpgrade['status'] === 'ok', 'every database upgrade applied, as the installer does (status ' . $fiUpgrade['status'] . ')');
fiCheck('A', $fiState() === '0 account(s), 0 holding the role, 0 grant row(s)', 'no accounts and no Global Admin: ' . $fiState());

// ==============================================================================
// B. Refusals that change nothing
// ==============================================================================
echo PHP_EOL . 'B. Refusals that change nothing' . PHP_EOL;
$fiBefore = $fiState();

$fiRun = fiCli($fiDbName, ['first-admin', $fiOwnerEmail], 'not-a-copy');
fiCheck('B', $fiRun['exit'] === 2 && str_contains($fiRun['err'], 'cannot tell which copy it is'), 'B1 a copy that cannot tell which copy it is: exit 2, says why (got ' . $fiRun['exit'] . ')');
fiCheck('B', $fiState() === $fiBefore, 'B1 ...nothing changed');

$fiPiped = 'Piped-First-' . bin2hex(random_bytes(6));
$fiTyped[] = $fiPiped;
$fiRun = fiCli($fiDbName, ['first-admin', $fiOwnerEmail], 'alpha', "Piped Name\n" . $fiOwnerEmail . "\n" . $fiPiped . "\n" . $fiPiped . "\n");
fiCheck('B', $fiRun['exit'] === 2 && str_contains($fiRun['err'], 'not a terminal'), 'B2 from a PIPE on alpha: exit 2, "not a terminal" (got ' . $fiRun['exit'] . ': ' . trim(substr($fiRun['err'], 0, 160)) . ')');
fiCheck('B', !str_contains($fiRun['out'], 'Your name'), 'B2 ...refused before any question is asked');
fiCheck('B', !str_contains($fiRun['out'] . $fiRun['err'], $fiPiped), 'B2 ...the piped password is never echoed');
fiCheck('B', $fiState() === $fiBefore, 'B2 ...nothing changed');

$fiTakenEmail = 'taken@it-first-admin.cuercode.invalid';
$fiTakenInsert = $fiServer->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `displayName`, `status`) VALUES (?, ?, 'Someone else', 'pending')");
$fiTakenHash = password_hash('Taken-' . bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
$fiTakenInsert->bind_param('ss', $fiTakenEmail, $fiTakenHash);
$fiTakenInsert->execute();
$fiTakenInsert->close();
$fiBefore = $fiState();
$fiTakenRowBefore = fiRow($fiServer, 'SELECT * FROM `tblUsers` WHERE `email` = ?', 's', [$fiTakenEmail]);
$fiRun = fiCli($fiDbName, ['first-admin', $fiTakenEmail], 'alpha');
fiCheck('B', $fiRun['exit'] === 2 && str_contains($fiRun['err'], 'already has an account'), 'B3 an email address that already has an account: exit 2, never taken over (got ' . $fiRun['exit'] . ')');
fiCheck('B', $fiState() === $fiBefore && fiRow($fiServer, 'SELECT * FROM `tblUsers` WHERE `email` = ?', 's', [$fiTakenEmail]) === $fiTakenRowBefore, 'B3 ...nothing changed, that account included');
fiCheck('B', $fiBefore === '1 account(s), 0 holding the role, 0 grant row(s)', 'B3 an ordinary account existing does not count as a Global Admin: ' . $fiBefore);

// ==============================================================================
// C. All or nothing, and one run at a time
// ==============================================================================
echo PHP_EOL . 'C. All or nothing, and one run at a time' . PHP_EOL;
$fiForcedEmail = 'forced@it-first-admin.cuercode.invalid';
$fiForcedHash  = hashPassword('Forced-' . bin2hex(random_bytes(8)));
$fiServer->query('DROP TRIGGER IF EXISTS `fiForcedFailure`');
$fiServer->query("CREATE TRIGGER `fiForcedFailure` BEFORE INSERT ON `tblAdminAuditLog` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure for the integration test'");
$fiForced = adminCliCreateFirstAdmin($fiForcedEmail, 'Forced', 'cli:integration-test', $fiForcedHash, 'alpha');
$fiServer->query('DROP TRIGGER IF EXISTS `fiForcedFailure`');
fiCheck('C', $fiForced['exitCode'] === 1 && str_contains($fiForced['message'], 'Nothing was changed'), 'C1 the audit row fails (the last step): exit 1, "Nothing was changed" (got ' . $fiForced['exitCode'] . ')');
fiCheck('C', $fiState() === $fiBefore && fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `email` = ?', 's', [$fiForcedEmail]) === 0, 'C1 ...no account was left behind');

$fiLockSql = 'SELECT GET_LOCK(' . migrationLockNameSqlExpression() . ', 0)';
$fiLockStatement = $fiServer->prepare($fiLockSql);
$fiLockName = CUERCODE_ADMIN_FIRST_ADMIN_LOCK_NAME;
$fiLockStatement->bind_param('s', $fiLockName);
$fiLockStatement->execute();
$fiLockHeld = $fiLockStatement->get_result()->fetch_row();
$fiLockStatement->close();
fiCheck('C', is_array($fiLockHeld) && (int) $fiLockHeld[0] === 1, 'C2 set-up: another connection holds the first-admin lock');
$fiBusy = adminCliCreateFirstAdmin($fiForcedEmail, 'Busy', 'cli:integration-test', $fiForcedHash, 'alpha', 1);
fiCheck('C', $fiBusy['exitCode'] === 2 && str_contains($fiBusy['message'], 'another first-admin run'), 'C2 while another run holds the lock: exit 2, says so (got ' . $fiBusy['exitCode'] . ')');
fiCheck('C', $fiState() === $fiBefore, 'C2 ...nothing changed');
$fiServer->query("SELECT RELEASE_ALL_LOCKS()");

// ==============================================================================
// D. The real command in a pretend terminal, on the ALPHA copy
// ==============================================================================
echo PHP_EOL . 'D. The real command, typed at a (pretend) terminal on alpha' . PHP_EOL;
$fiWeak = 'password';
$fiTyped[] = $fiPassword . 'x';
$fiTty = testPretendTerminalRun(
    [PHP_BINARY, __FILE__, '--run-admin-cli', '--db=' . $fiDbName, 'first-admin', $fiOwnerEmail],
    [
        ['Your name', 'Owner Person'],
        ['Type the email address again', $fiOwnerEmail],
        ['New password:', $fiWeak],
        ['Type the new password again:', $fiWeak],
        ['New password:', $fiPassword],
        ['Type the new password again:', $fiPassword . 'x'],
        ['New password:', $fiPassword],
        ['Type the new password again:', $fiPassword],
    ],
    fiChildEnv('alpha')
);

if ($fiTty === null) {
    echo '    NOT RUN: no usable `script` tool for a pretend terminal on this machine; the account is made in-process instead.' . PHP_EOL;
    if (getenv('CUERCODE_IT_REQUIRE_ALL') === '1') {
        fiCheck('D', false, 'CUERCODE_IT_REQUIRE_ALL=1: the pretend-terminal run is required here');
    }
    $fiMade = adminCliCreateFirstAdmin($fiOwnerEmail, 'Owner Person', 'cli:integration-test', hashPassword($fiPassword), 'alpha');
    fiCheck('D', $fiMade['exitCode'] === 0, 'in-process: the first Global Admin was made');
} else {
    fiCheck('D', $fiTty['exit'] === 0, 'exit 0 (got ' . $fiTty['exit'] . '; answered ' . $fiTty['stepsDone'] . ' of 8 prompts)');
    if ($fiTty['exit'] !== 0) {
        echo '      output: ' . substr(preg_replace('/\s+/', ' ', $fiTty['out']), -600) . PHP_EOL;
    }
    fiCheck('D', $fiTty['stepsDone'] === 8, 'every prompt appeared, in order (name, email again, then the password three times)');
    fiCheck('D', str_contains($fiTty['out'], 'No Global Admin exists yet'), 'it says why it may run (no Global Admin exists yet)');
    fiCheck('D', str_contains($fiTty['out'], 'alpha copy'), 'it says which copy it runs on');
    fiCheck('D', str_contains($fiTty['out'], 'did not match'), 'a mismatched second typing is refused and asked again');
    fiCheck('D', str_contains($fiTty['out'], 'the first Global Admin'), 'it reports the account was made the first Global Admin');
    foreach ([$fiPassword, $fiPassword . 'x'] as $fiSecret) {
        fiCheck('D', !str_contains($fiTty['out'], $fiSecret), 'a typed password never appears on the screen');
    }
}

$fiMadeRow = fiRow($fiServer, 'SELECT `userID`, `roleID`, `status`, `emailVerifiedAt`, `displayName`, `passwordHash` FROM `tblUsers` WHERE `email` = ?', 's', [$fiOwnerEmail]);
fiCheck('D', $fiMadeRow !== null, 'the account exists');
$fiMadeID = 0;
if ($fiMadeRow !== null) {
    $fiMadeID = (int) $fiMadeRow['userID'];
    fiCheck('D', (int) $fiMadeRow['roleID'] === 1 && $fiMadeRow['status'] === 'active' && $fiMadeRow['emailVerifiedAt'] !== null, 'role Global Admin, active, email address checked (no email needed)');
    fiCheck('D', $fiMadeRow['displayName'] === 'Owner Person', 'the typed name is stored');
    fiCheck('D', verifyPassword($fiPassword, (string) $fiMadeRow['passwordHash']), 'the typed password signs in');
    fiCheck('D', !verifyPassword($fiWeak, (string) $fiMadeRow['passwordHash']), 'the refused weak password does not');
    fiCheck('D', adminAccessDecision(['userID' => $fiMadeID], adminLoadAccessRow($fiMadeID)) === 'admin', 'the admin area gate lets it in');
}
fiCheck('D', fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `roleID` = 1') === 1, 'exactly one account holds the role');

$fiAudit = fiRow($fiServer, "SELECT `actorType`, `actorUserID`, `actorLabel`, `entityType`, `entityKey`, `outcome`, `changesJSON`, `reason`, `siteCopy` FROM `tblAdminAuditLog` WHERE `action` = 'admin.grant'");
fiCheck('D', fiCount($fiServer, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'admin.grant'") === 1, 'exactly ONE admin.grant audit row');
if ($fiAudit !== null) {
    fiCheck('D', $fiAudit['actorType'] === 'cli' && $fiAudit['actorUserID'] === null && str_starts_with((string) $fiAudit['actorLabel'], 'cli:'), 'by the command line, as "cli:<user>"');
    fiCheck('D', $fiAudit['entityType'] === 'user' && (int) $fiAudit['entityKey'] === $fiMadeID && $fiAudit['outcome'] === 'success', 'about the new account, success');
    fiCheck('D', str_contains((string) $fiAudit['changesJSON'], 'account_created') && str_contains((string) $fiAudit['reason'], 'First Global Admin'), 'it says the account was created as the first Global Admin');
    if ($fiTty !== null) {
        fiCheck('D', $fiAudit['siteCopy'] === 'alpha', 'tagged with the copy it was made on (alpha)');
    }
}
fiCheck('D', fiCount($fiServer, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'admin.first_seen'") === 0, 'no "first seen" warning row is needed for it later (it has its grant row)');

// ==============================================================================
// E. Once a Global Admin exists, never again
// ==============================================================================
echo PHP_EOL . 'E. Once any account holds the role, every run is refused' . PHP_EOL;
$fiBefore = $fiState();
$fiOtherEmail = 'other@it-first-admin.cuercode.invalid';
foreach (['live', 'alpha', 'beta', 'rc'] as $fiCopy) {
    $fiRun = fiCli($fiDbName, ['first-admin', $fiOtherEmail], $fiCopy);
    fiCheck('E', $fiRun['exit'] === 2 && str_contains($fiRun['err'], 'already holds the Global Admin role'), 'on ' . $fiCopy . ': exit 2, a Global Admin already exists (got ' . $fiRun['exit'] . ')');
}
foreach (['suspended', 'deleted', 'pending'] as $fiStatus) {
    $fiServer->query("UPDATE `tblUsers` SET `status` = '" . $fiStatus . "' WHERE `userID` = " . $fiMadeID);
    $fiRefused = adminCliCreateFirstAdmin($fiOtherEmail, 'Other', 'cli:integration-test', $fiForcedHash, 'live');
    fiCheck('E', $fiRefused['exitCode'] === 2, 'the only role holder is ' . $fiStatus . ': still refused (exit ' . $fiRefused['exitCode'] . ')');
}
$fiServer->query("UPDATE `tblUsers` SET `status` = 'active' WHERE `userID` = " . $fiMadeID);
fiCheck('E', $fiState() === $fiBefore && fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `email` = ?', 's', [$fiOtherEmail]) === 0, 'nothing was made: ' . $fiState());
$fiRun = fiCli($fiDbName, ['list'], 'alpha');
fiCheck('E', $fiRun['exit'] === 0 && str_contains($fiRun['out'], '1 working Global Admin(s).') && !str_contains($fiRun['out'], $fiOwnerEmail), 'list on alpha shows the one working Global Admin, address partly hidden');

// ==============================================================================
// F. Four runs at the same moment (each isolation level a host may use)
// ==============================================================================
/**
 * 🏁 Start four first-admin runs (separate processes) at the same moment on a
 *    database with no Global Admin, and check exactly one wins.
 *
 * @param string $fiLabel     Shown in each check, and part of the emails
 * @param string $fiIsolation '' (the server's own, "repeatable read") or 'rc'
 */
function fiRace(\mysqli $fiServer, string $fiDb, string $fiLabel, string $fiIsolation): void
{
    // 🔁 Back to "no Global Admin anywhere" (the role taken off, as by hand).
    $fiServer->query('UPDATE `tblUsers` SET `roleID` = NULL');
    fiCheck('F', fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `roleID` = 1') === 0, $fiLabel . ': set-up, no account holds the role');

    $fiStart  = microtime(true) + 4.0;
    $fiRacers = [];
    for ($fiRacer = 1; $fiRacer <= 4; $fiRacer++) {
        $fiRacerPipes = [];
        $fiRacerProcess = proc_open(
            [PHP_BINARY, __FILE__, '--run-race', '--db=' . $fiDb, '--email=race-' . $fiLabel . '-' . $fiRacer . '@it-first-admin.cuercode.invalid', '--start=' . sprintf('%.3F', $fiStart), '--isolation=' . $fiIsolation],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $fiRacerPipes,
            null,
            fiChildEnv('live')
        );
        fclose($fiRacerPipes[0]);
        $fiRacers[] = ['process' => $fiRacerProcess, 'pipes' => $fiRacerPipes];
    }

    $fiExits = [];
    $fiRefusedMessages = 0;
    $fiNoAnswer = '';
    foreach ($fiRacers as $fiRacerEntry) {
        $fiRacerOut = (string) stream_get_contents($fiRacerEntry['pipes'][1]);
        $fiRacerErr = (string) stream_get_contents($fiRacerEntry['pipes'][2]);
        fclose($fiRacerEntry['pipes'][1]);
        fclose($fiRacerEntry['pipes'][2]);
        proc_close($fiRacerEntry['process']);
        $fiRacerAt = strpos($fiRacerOut, 'RACE-RESULT:');
        $fiOutcome = null;
        if ($fiRacerAt !== false) {
            $fiOutcome = json_decode(trim(substr($fiRacerOut, $fiRacerAt + strlen('RACE-RESULT:'))), true);
        }
        if (!is_array($fiOutcome) || !isset($fiOutcome['exit'])) {
            $fiExits[] = -1;
            $fiNoAnswer .= ' ' . substr($fiRacerOut . ' ' . $fiRacerErr, 0, 300);
            continue;
        }
        $fiExits[] = (int) $fiOutcome['exit'];
        if ((int) $fiOutcome['exit'] === 2 && str_contains((string) $fiOutcome['message'], 'already holds the Global Admin role')) {
            $fiRefusedMessages++;
        }
    }
    sort($fiExits);

    fiCheck('F', $fiExits === [0, 2, 2, 2], $fiLabel . ': exactly one run succeeded and three were refused (exit codes ' . json_encode($fiExits) . ')' . $fiNoAnswer);
    fiCheck('F', $fiRefusedMessages === 3, $fiLabel . ': each refused run says a Global Admin already exists (' . $fiRefusedMessages . ' of 3)');
    fiCheck('F', fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `roleID` = 1') === 1, $fiLabel . ': exactly one account holds the role');
    fiCheck('F', fiCount($fiServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `email` LIKE ?', 's', ['race-' . $fiLabel . '-%']) === 1, $fiLabel . ': exactly one account was made (the refused runs made none)');
}

echo PHP_EOL . 'F. Four first-admin runs at the same moment' . PHP_EOL;
fiRace($fiServer, $fiDbName, 'server-default', '');
// 🔐 With "read committed" (a setting some hosts use), the locked read alone
//    does not stop two runs both seeing "no Global Admin"; only the named
//    lock does. This round fails if the lock is ever removed.
fiRace($fiServer, $fiDbName, 'read-committed', 'rc');

// ==============================================================================
// G. No password or hash in any log
// ==============================================================================
echo PHP_EOL . 'G. No password or hash in any log' . PHP_EOL;
$fiLogs = '';
foreach (['tblAdminAuditLog' => 'CONCAT_WS(\'|\', `actorLabel`, `changesJSON`, `reason`)', 'tblActivityLog' => 'CONCAT_WS(\'|\', `activityType`, `activityDetail`, `additionalData`)', 'tblErrorLog' => 'CONCAT_WS(\'|\', `errorTitle`, `errorDetail`)'] as $fiTable => $fiColumns) {
    try {
        $fiResult = $fiServer->query('SELECT ' . $fiColumns . ' AS `text` FROM `' . $fiTable . '`');
        while (($fiLogRow = $fiResult->fetch_assoc()) !== null) {
            $fiLogs .= (string) $fiLogRow['text'] . "\n";
        }
    } catch (\Throwable $fiLogError) {
        fiCheck('G', false, 'could not read ' . $fiTable . ' (' . $fiLogError->getMessage() . ')');
    }
}
foreach ($fiTyped as $fiIndex => $fiSecret) {
    fiCheck('G', !str_contains($fiLogs, $fiSecret), 'typed or piped password #' . ($fiIndex + 1) . ' is in no log');
}
if ($fiMadeRow !== null) {
    fiCheck('G', !str_contains($fiLogs, (string) $fiMadeRow['passwordHash']), 'the stored password hash is in no log');
}

// ==============================================================================
// 🧹 Clean up and report
// ==============================================================================
$fiServer->query('DROP DATABASE IF EXISTS `' . $fiDbName . '`');

echo PHP_EOL;
$fiAllPassed = true;
foreach ($GLOBALS['fiChecks'] as $fiScenario => $fiPassed) {
    if ($fiPassed) {
        echo 'Scenario ' . $fiScenario . ': passed' . PHP_EOL;
    } else {
        echo 'Scenario ' . $fiScenario . ': FAILED' . PHP_EOL;
        $fiAllPassed = false;
    }
}
echo (int) $GLOBALS['fiCheckCount'] . ' checks.' . PHP_EOL;

if ($fiAllPassed) {
    exit(0);
}
exit(1);
