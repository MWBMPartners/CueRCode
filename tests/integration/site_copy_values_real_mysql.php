<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: each test copy's own settings (#210 P3)
 * ==============================================================================
 *
 * Path: tests/integration/site_copy_values_real_mysql.php
 *
 * The live site and the test sites (alpha, beta, rc) share one database. This
 * proves on a real MySQL/MariaDB server, against one throwaway database built
 * from install.sql + seed_data.sql + the upgrades:
 *
 *   A. Before upgrade 0040: the live copy reads and saves as before, and its
 *      Go2My.Link pacing counts as before (no paceKey column); a test copy
 *      shows live's values except its own addresses, keys and switches (left
 *      unset), always uses practice money, saves nothing, and has a banner.
 *   B. Upgrade 0040 applies (a table and a column, nothing else).
 *   C. The live copy never reads tblSiteCopyValues (the server's own query
 *      log is searched), and its values are unchanged.
 *   D. 'own' settings: alpha saves its own website address and Go2My.Link key
 *      (stored encrypted, never as typed); live and beta do not see them; the
 *      audit rows name the copy ("alpha:<key>").
 *   E. 'follow' settings: alpha follows live until it changes one, keeps its
 *      own after live changes, and "Use live value" puts it back (audited).
 *      An 'own' setting cannot "use live".
 *   F. 'shared' settings and the payment mode: refused on alpha; alpha reads
 *      live's shared value; the payment mode is always practice money.
 *   G. Every direct reader goes through the layer: the locked admin loader,
 *      the dynamic switch, the human-check command-line switch, plans'
 *      currency settings and the mail token cache all use alpha's own values
 *      on alpha and never write live's row.
 *   H. Pacing (round-twenty-one L7): alpha's key has its own count and its
 *      own "wait"; neither pauses the other; live's rows keep paceKey ''.
 *   I. The table missing after the upgrade (renamed away): live unaffected;
 *      alpha shows live values, keeps 'own' unset, saves nothing, banner.
 *   J. The REAL /admin/settings/ page as alpha (child process, CUERCODE_DEV_SITE_COPY=alpha):
 *      "this copy / live" lines, the "Use live value" button, the list of
 *      unset 'own' settings, read-only shared settings; the button works.
 *   K-N. Round twenty-five and #210 part 2 (email only from live, stricter
 *      limits, live's key counts with live, unset own settings are off).
 *   P. #210 package B: alpha's own plan name, sale status and price amount
 *      (live's rows never change - fingerprinted before and after), the
 *      pricing list per copy, live-only actions refused, one person's own
 *      limit refused (decision 0078), the stricter limit and features when
 *      something is made or counted, "Use live values", and live as before.
 *   R. Round 27 L2: an API key's stored rate limits are always live's (made
 *      or re-synced on alpha), and alpha holds the key to its stricter own.
 *   (Section P also proves round 27 M1: two plans' prices with one key.)
 *   O. Decision 0085: a copy that cannot tell which copy it is uses none of
 *      live's own settings (email, keys, addresses, payment mode), asks no
 *      outside service, refuses sign-in plainly, saves nothing, and shows a
 *      signed-in Global Admin one red warning; live is unaffected.
 *
 * Exit codes: 0 every scenario passed | 1 a scenario failed | 2 refused.
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run unless
 *    the name starts with "cuercode_it_". It never reads auth_creds.php; no
 *    real Go2My.Link or Microsoft call is made. It switches the THROWAWAY
 *    server's general query log on for scenario C and off again.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 P3)
 * @see         web/CueRCode.net/_functions/fn_site_copy_values.php
 * @see         tests/integration/admin_settings_real_mysql.php - the pattern copied here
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

$svSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🔧 One CUERCODE_IT_DB_* value ('' when unset).
 */
function svEnv(string $svKey): string
{
    $svValue = getenv('CUERCODE_IT_DB_' . $svKey);
    if ($svValue === false) {
        return '';
    }
    return $svValue;
}

/**
 * 🗄️ Define the site's database constants for the test server (before any
 *    site code loads). A child process gets the parent's encryption key.
 */
function svDefineDatabase(string $svDbName): void
{
    $svPort = svEnv('PORT');
    if ($svPort === '') {
        $svPort = '3306';
    }
    define('DB_HOST', svEnv('HOST'));
    define('DB_PORT', (int) $svPort);
    define('DB_USER', svEnv('USER'));
    define('DB_PASS', svEnv('PASS'));
    define('DB_NAME', $svDbName);

    $svKey = getenv('CUERCODE_IT_ENCRYPTION_KEY');
    if ($svKey === false || $svKey === '') {
        $svKey = bin2hex(random_bytes(16));
    }
    define('ENCRYPTION_KEY', $svKey);
}

$svArguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD mode: render the REAL /admin/settings/ page (the copy comes from
//    CUERCODE_DEV_SITE_COPY, set by the parent - the real identity rule)
// php <this file> --render-page <db> <base64 json {userID, token, method, post, csrf}>
// ==============================================================================
if (isset($svArguments[0]) && $svArguments[0] === '--render-page') {
    $svChildDb = '';
    if (isset($svArguments[1])) {
        $svChildDb = $svArguments[1];
    }
    if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $svChildDb) !== 1 || !isset($svArguments[2])) {
        fwrite(STDERR, 'Refusing: bad arguments.' . PHP_EOL);
        exit(9);
    }
    $svRequest = json_decode((string) base64_decode($svArguments[2], true), true);
    if (!is_array($svRequest)) {
        fwrite(STDERR, 'Refusing: bad request.' . PHP_EOL);
        exit(9);
    }

    svDefineDatabase($svChildDb);
    $_SERVER['HTTP_HOST']       = 'alpha.cuercode.test';
    $_SERVER['REQUEST_METHOD']  = $svRequest['method'];
    $_SERVER['REQUEST_URI']     = '/admin/settings/';
    $_SERVER['SCRIPT_NAME']     = '/admin/settings/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $svSiteRoot . 'public_html/admin/settings/index.php';
    $_SERVER['REMOTE_ADDR']     = '203.0.113.9';
    $_SERVER['HTTP_USER_AGENT'] = 'integration-test';

    require_once $svSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    restore_error_handler();
    restore_exception_handler();

    ini_set('session.save_path', sys_get_temp_dir());
    session_id('cuercode' . bin2hex(random_bytes(8)));
    session_start();
    $_SESSION[CUERCODE_SESSION_TOKEN_KEY]   = $svRequest['token'];
    $_SESSION[CUERCODE_CSRF_SESSION_KEY]    = $svRequest['csrf'];
    $_SESSION[CUERCODE_CSRF_TIMESTAMP_KEY]  = time();
    $_SESSION['cuercode_admin_reauth'] = [
        'userID'      => (int) $svRequest['userID'],
        'sessionHash' => hash('sha256', (string) $svRequest['token']),
        'confirmedAt' => time(),
        'lastUsedAt'  => time(),
    ];
    $_POST = $svRequest['post'];

    register_shutdown_function(static function (): void {
        $svFlash = [];
        if (isset($_SESSION['cuercode_admin_flash'])) {
            $svFlash = $_SESSION['cuercode_admin_flash'];
        }
        echo PHP_EOL . '@@STATE@@' . json_encode(['flash' => $svFlash, 'copy' => siteCopyCurrent()]) . PHP_EOL;
    });

    require $svSiteRoot . 'public_html' . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'settings' . DIRECTORY_SEPARATOR . 'index.php';
    exit(0);
}

// ==============================================================================
// 🛡️ Safety - only ever a throwaway database named cuercode_it_*
// ==============================================================================
$svBaseName = svEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $svBaseName) !== 1) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (svEnv('HOST') === '' || svEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$svDbName = $svBaseName . '_copies';
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $svDbName) !== 1 || strlen($svDbName) > 64) {
    fwrite(STDERR, 'Refusing: the derived database name is not safe.' . PHP_EOL);
    exit(2);
}
$svPort = svEnv('PORT');
if ($svPort === '') {
    $svPort = '3306';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ⏳ Wait for the server (up to 120 seconds).
$svServer   = null;
$svDeadline = microtime(true) + 120;
$svLastError = '';
while ($svServer === null && microtime(true) < $svDeadline) {
    try {
        $svServer = new \mysqli(svEnv('HOST'), svEnv('USER'), svEnv('PASS'), '', (int) $svPort);
    } catch (\Throwable $svError) {
        $svLastError = $svError->getMessage();
        usleep(500000);
    }
}
if ($svServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $svLastError . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $svServer->server_info . PHP_EOL;

// 🧱 A fresh database: install.sql + seed_data.sql.
$svServer->query('DROP DATABASE IF EXISTS `' . $svDbName . '`');
$svServer->query('CREATE DATABASE `' . $svDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$svServer->select_db($svDbName);
$svServer->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $svSqlFile) {
    $svServer->multi_query((string) file_get_contents($svSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $svSqlFile));
    do {
        $svStored = $svServer->store_result();
        if ($svStored instanceof \mysqli_result) {
            $svStored->free();
        }
    } while ($svServer->more_results() && $svServer->next_result());
}

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$svChecks = [];
$svCheckCount = 0;

/**
 * 📝 Record one check and print it.
 */
function svCheck(string $svScenario, bool $svPassed, string $svWhat): void
{
    $GLOBALS['svCheckCount']++;
    if (!isset($GLOBALS['svChecks'][$svScenario])) {
        $GLOBALS['svChecks'][$svScenario] = true;
    }
    if (!$svPassed) {
        $GLOBALS['svChecks'][$svScenario] = false;
        echo '    FAIL ';
    } else {
        echo '    ok   ';
    }
    echo $svWhat . PHP_EOL;
}

/**
 * 🔎 One row from the test database (the test's own connection, prepared).
 */
function svRow(\mysqli $svDb, string $svSql, string $svTypes = '', array $svParams = []): ?array
{
    $svStatement = $svDb->prepare($svSql);
    if ($svTypes !== '') {
        $svStatement->bind_param($svTypes, ...$svParams);
    }
    $svStatement->execute();
    $svFetched = $svStatement->get_result()->fetch_assoc();
    $svStatement->close();
    return $svFetched;
}

/**
 * 🔢 A single number from the test database.
 */
function svCount(\mysqli $svDb, string $svSql, string $svTypes = '', array $svParams = []): int
{
    $svFetched = svRow($svDb, $svSql, $svTypes, $svParams);
    if ($svFetched === null) {
        return -1;
    }
    return (int) array_values($svFetched)[0];
}

/**
 * 💾 live's raw row of one setting.
 */
function svLive(\mysqli $svDb, string $svKey): ?array
{
    return svRow($svDb, 'SELECT `settingValue`, `isSensitive`, `updatedAt` FROM `tblSettings` WHERE `settingKey` = ?', 's', [$svKey]);
}

/**
 * 💾 A test copy's raw row of one setting.
 */
function svCopyRow(\mysqli $svDb, string $svCopy, string $svKey): ?array
{
    return svRow($svDb, "SELECT `valueText`, `valueType`, `isEncrypted` FROM `tblSiteCopyValues` WHERE `siteCopy` = ? AND `dataKind` = 'setting' AND `rowKey` = ?", 'ss', [$svCopy, $svKey]);
}

/**
 * 🔁 Read a setting fresh, as one copy.
 */
function svAs(string $svCopy, string $svKey, mixed $svDefault = null): mixed
{
    siteCopyValuesPretend($svCopy);
    siteCopyValuesLoad(true);
    clearConfigCache();
    $svValue = getConfig($svKey, $svDefault);
    clearConfigCache();
    return $svValue;
}

/**
 * 🖼️ Run the REAL /admin/settings/ page in a child process as one copy.
 *
 * @return array{exit: int, html: string, err: string, state: array}
 */
function svRenderPage(string $svDb, string $svCopy, array $svRequest): array
{
    $svCommand = [PHP_BINARY, __FILE__, '--render-page', $svDb, base64_encode((string) json_encode($svRequest))];
    $svEnvironment = ['CUERCODE_IT_ENCRYPTION_KEY' => ENCRYPTION_KEY, 'CUERCODE_DEV_SITE_COPY' => $svCopy] + getenv();
    $svProcess = proc_open($svCommand, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $svPipes, null, $svEnvironment);
    if (!is_resource($svProcess)) {
        return ['exit' => -1, 'html' => '', 'err' => 'proc_open failed', 'state' => []];
    }
    fclose($svPipes[0]);
    $svOut = (string) stream_get_contents($svPipes[1]);
    fclose($svPipes[1]);
    $svErr = (string) stream_get_contents($svPipes[2]);
    fclose($svPipes[2]);
    $svExit = proc_close($svProcess);

    $svState = [];
    $svHtml  = $svOut;
    $svMarker = strrpos($svOut, '@@STATE@@');
    if ($svMarker !== false) {
        $svHtml = substr($svOut, 0, $svMarker);
        $svDecoded = json_decode(trim(substr($svOut, $svMarker + strlen('@@STATE@@'))), true);
        if (is_array($svDecoded)) {
            $svState = $svDecoded;
        }
    }

    return ['exit' => $svExit, 'html' => $svHtml, 'err' => $svErr, 'state' => $svState];
}

// 👤 A Global Admin and a real session for the page child.
$svAdminEmail = 'copies-admin@it.cuercode.invalid';
$svInsert = $svServer->prepare("INSERT INTO `tblUsers` (`email`, `emailVerifiedAt`, `passwordHash`, `displayName`, `status`, `roleID`) VALUES (?, '2026-11-01 09:00:00', 'x', 'IT copies admin', 'active', 1)");
$svInsert->bind_param('s', $svAdminEmail);
$svInsert->execute();
$svAdminID = (int) $svServer->insert_id;
$svInsert->close();
$svSessionToken = bin2hex(random_bytes(32));
$svInsert = $svServer->prepare('INSERT INTO `tblUserSessions` (`sessionID`, `userID`, `expiresAt`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))');
$svInsert->bind_param('si', $svSessionToken, $svAdminID);
$svInsert->execute();
$svInsert->close();

// 🚀 The real site code, in this process, against the test database.
svDefineDatabase($svDbName);
require_once $svSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin_settings.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin_plans.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_install_checks.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_dynamic_qr_takedown.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_abuse_reports.php';
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_keys.php';
restore_error_handler();
restore_exception_handler();
ini_set('display_errors', 'stderr');

$svAdmin = ['userID' => $svAdminID, 'email' => $svAdminEmail, 'displayName' => 'IT copies admin', 'sessionHash' => hash('sha256', $svSessionToken), 'hasPassword' => true];

// 📂 Every upgrade but 0040 (and 0070, which adds a column to its table), in a private folder (removed at the end).
$svOlderDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_upgrades_' . bin2hex(random_bytes(6));
mkdir($svOlderDir, 0700);
foreach (glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $svFile) {
    if (!str_starts_with(basename($svFile), '0040_') && !str_starts_with(basename($svFile), '0070_')) {
        copy($svFile, $svOlderDir . DIRECTORY_SEPARATOR . basename($svFile));
    }
}
$svOlder = migrationRun(getDB(), 'apply', 'it', $svOlderDir, migrationDefaultInstallSqlPath());
foreach (glob($svOlderDir . DIRECTORY_SEPARATOR . '*.php') as $svFile) {
    unlink($svFile);
}
rmdir($svOlderDir);
adminTableExists('tblAdminAuditLog', true);

// ==============================================================================
// A. Before upgrade 0040
// ==============================================================================
echo PHP_EOL . 'A. Before upgrade 0040' . PHP_EOL;
svCheck('A', $svOlder['status'] === 'ok' && svCount($svServer, "SELECT COUNT(*) FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSiteCopyValues'") === 0, 'every upgrade but 0040 applied; no tblSiteCopyValues yet');
$svLiveSiteUrl = (string) svLive($svServer, 'site_url')['settingValue'];
svCheck('A', svAs('live', 'site_url') === $svLiveSiteUrl && svAs('live', 'email_from_name') === (string) svLive($svServer, 'email_from_name')['settingValue'], 'live reads its values as before');
svCheck('A', adminSaveSetting(['key' => 'email_from_name'], 'Live Sender', $svAdmin)['outcome'] === 'saved' && svAs('live', 'email_from_name') === 'Live Sender', 'live saves as before');
svCheck('A', svAs('alpha', 'site_url', 'DEFAULT') === '', 'alpha: the website address (own) is not borrowed from live, nor the caller\'s default: it is off (#210 part 2)');
svCheck('A', svAs('alpha', 'email_from_name') === 'Live Sender', 'alpha: a following setting shows live\'s value');
svCheck('A', svAs('alpha', 'paypal_mode') === 'sandbox', 'alpha: the payment mode is practice money');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
svCheck('A', siteCopyValuesProblem() === 'missing' && str_contains(siteCopyValuesBanner(), 'upgrade 0040'), 'alpha: the banner says upgrade 0040 is missing');
$svRefused = adminSaveSetting(['key' => 'email_from_name'], 'Alpha Sender', $svAdmin);
svCheck('A', $svRefused['outcome'] === 'refused' && str_contains($svRefused['message'], 'cannot read its own settings'), 'alpha: a save is refused, saying why');
svCheck('A', setConfig('email_from_name', 'Alpha Sender') === false && configReadRows(['email_from_name'], 'FOR UPDATE') === null, 'alpha: setConfig() and the locked reader refuse');
svCheck('A', (string) svLive($svServer, 'email_from_name')['settingValue'] === 'Live Sender', 'alpha: live\'s row is untouched');
siteCopyValuesPretend('live');
// ⏳ Live pacing before the upgrade: the old way (no paceKey column).
$svPace = go2mylinkPaceTake('member', ['paceTag' => '']);
svCheck('A', $svPace['ok'] === true && svCount($svServer, 'SELECT COUNT(*) FROM `tblGo2MyLinkCalls`') === 1, 'live: a call is counted as before the upgrade');
$svPace = go2mylinkPaceTake('member', ['paceTag' => 'abcdef0123456789']);
svCheck('A', $svPace['ok'] === false && $svPace['reason'] === 'busy', 'a test copy\'s key cannot be counted apart before the upgrade, so its call is held back');

// ==============================================================================
// B. Upgrade 0040
// ==============================================================================
echo PHP_EOL . 'B. Upgrade 0040' . PHP_EOL;
$svFull = migrationRun(getDB(), 'apply', 'it', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
$svApplied = [];
foreach ($svFull['migrations'] as $svMigration) {
    if ($svMigration['outcome'] === 'applied') {
        $svApplied[] = $svMigration['key'] . ':' . $svMigration['stepsRun'];
    }
}
svCheck('B', $svFull['status'] === 'ok' && $svApplied === ['0040_site_copy_values:2', '0070_removed_records:3'], 'upgrade 0040 applied with its 2 steps, and 0070 (got ' . implode(', ', $svApplied) . ')');
svCheck('B', svCount($svServer, "SELECT COUNT(*) FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblGo2MyLinkCalls' AND `COLUMN_NAME` = 'paceKey' AND `COLUMN_DEFAULT` IN ('', '''''')") === 1, 'tblGo2MyLinkCalls.paceKey exists with the default \'\'');
svCheck('B', (string) svRow($svServer, 'SELECT `paceKey` FROM `tblGo2MyLinkCalls` LIMIT 1')['paceKey'] === '', 'live\'s earlier row reads as live\'s (paceKey \'\')');

// ==============================================================================
// C. The live copy never reads tblSiteCopyValues
// ==============================================================================
echo PHP_EOL . 'C. Live never reads the test copies\' table' . PHP_EOL;
siteCopyValuesPretend('live');
$svOldOutput = (string) svRow($svServer, 'SELECT @@GLOBAL.log_output AS `o`')['o'];
$svOldGeneral = (string) svRow($svServer, 'SELECT @@GLOBAL.general_log AS `g`')['g'];
$svServer->query("SET GLOBAL log_output = 'TABLE'");
$svServer->query('TRUNCATE TABLE `mysql`.`general_log`');
$svServer->query('SET GLOBAL general_log = 1');
$svThread = (int) dbQuery('SELECT CONNECTION_ID() AS `id`', '', [])->get_result()->fetch_assoc()['id'];
clearConfigCache();
siteCopyValuesLoad(true);
getConfig('site_url');
getConfig('go2mylink_api_key');
configStoredValueState('turnstile_secret_key');
adminSettingsLoadRows(array_keys(adminSettingsRegistry()));
adminSettingsDynamicWatchedFingerprint();
adminPlansCurrencySettings(true);
siteCopySettingSaveRefusal('email_from_name');
$svServer->query('SET GLOBAL general_log = 0');
$svLogged = svCount($svServer, 'SELECT COUNT(*) FROM `mysql`.`general_log` WHERE `thread_id` = ?', 'i', [$svThread]);
$svReadsTable = svCount($svServer, "SELECT COUNT(*) FROM `mysql`.`general_log` WHERE `thread_id` = ? AND CAST(`argument` AS CHAR) LIKE '%tblSiteCopyValues%'", 'i', [$svThread]);
$svServer->query('TRUNCATE TABLE `mysql`.`general_log`');
$svServer->query("SET GLOBAL log_output = '" . $svServer->real_escape_string($svOldOutput) . "'");
$svGeneralBack = '0';
if (strtoupper($svOldGeneral) === 'ON' || $svOldGeneral === '1') {
    $svGeneralBack = '1';
}
$svServer->query('SET GLOBAL general_log = ' . $svGeneralBack);
svCheck('C', $svLogged > 5 && $svReadsTable === 0, 'the server\'s query log shows live\'s readers ran (' . $svLogged . ' entries) and none named tblSiteCopyValues');
svCheck('C', svAs('live', 'site_url') === $svLiveSiteUrl && svAs('live', 'paypal_mode') === (string) svLive($svServer, 'paypal_mode')['settingValue'], 'live\'s values are unchanged, its payment mode is its own');

// ==============================================================================
// D. 'own' settings
// ==============================================================================
echo PHP_EOL . 'D. A test copy\'s own settings' . PHP_EOL;
$svAlphaKey = 'g2ml_' . bin2hex(random_bytes(4)) . '_' . substr(bin2hex(random_bytes(22)), 0, 43);
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
svCheck('D', siteCopyValuesProblem() === '' && siteCopyValuesBanner() === '', 'alpha: its own settings can be read, no banner');
$svSaved = adminSaveSetting(['key' => 'site_url'], 'https://alpha.cuercode.net', $svAdmin);
svCheck('D', $svSaved['outcome'] === 'saved' && svAs('alpha', 'site_url') === 'https://alpha.cuercode.net', 'alpha saves its own website address and reads it back');
svCheck('D', svAs('live', 'site_url') === $svLiveSiteUrl && (string) svLive($svServer, 'site_url')['settingValue'] === $svLiveSiteUrl, 'live\'s address is unchanged (row and getConfig())');
svCheck('D', svAs('beta', 'site_url', 'DEFAULT') === '', 'beta does not see alpha\'s address, never live\'s, and never the code default (#210 part 2: unset = off)');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
$svSaved = adminSaveSetting(['key' => 'go2mylink_api_key'], $svAlphaKey, $svAdmin);
$svRaw = svCopyRow($svServer, 'alpha', 'go2mylink_api_key');
svCheck('D', $svSaved['outcome'] === 'saved' && $svRaw !== null && (int) $svRaw['isEncrypted'] === 1 && !str_contains((string) $svRaw['valueText'], $svAlphaKey) && strlen((string) $svRaw['valueText']) > 40, 'alpha\'s Go2My.Link key is stored encrypted (the typed key is not in the row)');
svCheck('D', svAs('alpha', 'go2mylink_api_key') === $svAlphaKey && svAs('live', 'go2mylink_api_key', '') !== $svAlphaKey, 'alpha reads its key; live does not');
$svAudit = svRow($svServer, "SELECT `entityKey`, `changesJSON` FROM `tblAdminAuditLog` WHERE `action` = 'setting.secret_set' ORDER BY `auditID` DESC LIMIT 1");
svCheck('D', $svAudit !== null && $svAudit['entityKey'] === 'alpha:go2mylink_api_key' && !str_contains((string) $svAudit['changesJSON'], $svAlphaKey), 'the audit row names the copy ("alpha:go2mylink_api_key") and holds no key');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
$svCleared = adminSaveSetting(['key' => 'go2mylink_api_key'], '', $svAdmin);
$svRaw = svCopyRow($svServer, 'alpha', 'go2mylink_api_key');
svCheck('D', $svCleared['outcome'] === 'saved' && $svRaw !== null && (string) $svRaw['valueText'] === '' && (int) $svRaw['isEncrypted'] === 1, 'removing alpha\'s key empties its row, still marked as a secret');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
svCheck('D', adminSaveSetting(['key' => 'go2mylink_api_key'], $svAlphaKey, $svAdmin)['outcome'] === 'saved' && svAs('alpha', 'go2mylink_api_key') === $svAlphaKey, 'alpha can set its key again after removing it');

// ==============================================================================
// E. 'follow' settings and "Use live value"
// ==============================================================================
echo PHP_EOL . 'E. Following live' . PHP_EOL;
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
svCheck('E', svAs('alpha', 'email_from_name') === 'Live Sender', 'alpha follows live\'s sender name');
siteCopyValuesPretend('alpha');
svCheck('E', adminSaveSetting(['key' => 'email_from_name'], 'Alpha Sender', $svAdmin)['outcome'] === 'saved', 'alpha changes it');
siteCopyValuesPretend('live');
svCheck('E', adminSaveSetting(['key' => 'email_from_name'], 'Live Sender Two', $svAdmin)['outcome'] === 'saved', 'live changes its own');
svCheck('E', svAs('alpha', 'email_from_name') === 'Alpha Sender' && svAs('live', 'email_from_name') === 'Live Sender Two' && svAs('beta', 'email_from_name') === 'Live Sender Two', 'alpha keeps its own; live and beta show live\'s');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
$svUse = adminSettingsUseLiveValue($svAdmin, 'email_from_name');
svCheck('E', $svUse['ok'] === true && $svUse['changed'] === true && svCopyRow($svServer, 'alpha', 'email_from_name') === null && svAs('alpha', 'email_from_name') === 'Live Sender Two', '"Use live value" drops alpha\'s own value; alpha follows live again');
$svAudit = svRow($svServer, "SELECT `entityKey`, `changesJSON` FROM `tblAdminAuditLog` WHERE `action` = 'setting.use_live' ORDER BY `auditID` DESC LIMIT 1");
svCheck('E', $svAudit !== null && $svAudit['entityKey'] === 'alpha:email_from_name' && json_decode((string) $svAudit['changesJSON'], true) == ['email_from_name' => ['old' => 'Alpha Sender', 'new' => 'Live Sender Two']], 'it is audited as setting.use_live, naming alpha, old and new');
siteCopyValuesPretend('alpha');
$svUse = adminSettingsUseLiveValue($svAdmin, 'site_url');
svCheck('E', $svUse['ok'] === false && svAs('alpha', 'site_url') === 'https://alpha.cuercode.net', 'an own setting (website address) cannot "use live"');
siteCopyValuesPretend('live');
svCheck('E', adminSettingsUseLiveValue($svAdmin, 'email_from_name')['ok'] === false, 'live has no "use live value"');

// ==============================================================================
// F. 'shared' settings and the payment mode
// ==============================================================================
echo PHP_EOL . 'F. Shared settings and practice money' . PHP_EOL;
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
$svRefused = adminSaveSetting(['key' => 'email_queue_retention_days'], '12', $svAdmin);
svCheck('F', $svRefused['outcome'] === 'refused' && str_contains($svRefused['message'], 'only be changed on the live site'), 'alpha cannot change a keeping period (shared), and is told why');
svCheck('F', setConfig('link_check_cap_per_day', '5') === false && svCount($svServer, "SELECT COUNT(*) FROM `tblSiteCopyValues` WHERE `rowKey` IN ('email_queue_retention_days', 'link_check_cap_per_day')") === 0, 'setConfig() refuses a shared setting on alpha too; nothing stored');
siteCopyValuesPretend('live');
adminSaveSetting(['key' => 'email_queue_retention_days'], '40', $svAdmin);
svCheck('F', svAs('alpha', 'email_queue_retention_days') === 40, 'alpha reads live\'s keeping period');
siteCopyValuesPretend('alpha');
$svRefused = adminSaveSetting(['key' => 'paypal_mode'], 'live', $svAdmin);
svCheck('F', $svRefused['outcome'] === 'refused' && str_contains($svRefused['message'], 'practice money'), 'alpha cannot choose real payments');
siteCopyValuesPretend('live');
adminSaveSetting(['key' => 'paypal_mode'], 'live', $svAdmin);
svCheck('F', svAs('live', 'paypal_mode') === 'live' && svAs('alpha', 'paypal_mode') === 'sandbox', 'with live on real payments, alpha still uses practice money');

// ==============================================================================
// G. The direct readers go through the layer
// ==============================================================================
echo PHP_EOL . 'G. Every reader goes through the layer' . PHP_EOL;
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
getDB()->begin_transaction();
$svLocked = adminSettingsLoadRows(['site_url', 'email_from_name'], true);
getDB()->commit();
svCheck('G', is_array($svLocked) && $svLocked['site_url']['value'] === 'https://alpha.cuercode.net' && $svLocked['site_url']['siteCopy']['source'] === 'copy' && $svLocked['email_from_name']['siteCopy']['source'] === 'live', 'the locked admin loader reads alpha\'s own rows (and says where each value comes from)');
svCheck('G', adminSettingsDynamicSwitchedOnNow() === false, 'the dynamic switch reads alpha\'s own (unset = off)');
siteCopyValuesPretend('live');
dbQuery("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'dynamic_qr_enabled'", '', [])->close();
svCheck('G', adminSettingsDynamicSwitchedOnNow() === true, '(with live switched on, live reads on)');
siteCopyValuesPretend('alpha');
svCheck('G', adminSettingsDynamicSwitchedOnNow() === false && svAs('alpha', 'dynamic_qr_enabled', false) === false, '...while alpha still reads its own: off');
dbQuery("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'dynamic_qr_enabled'", '', [])->close();
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
$svLiveProvider = (string) svLive($svServer, 'bot_protection_provider')['settingValue'];
$svCli = humanCheckCliSaveChoice('none', 'cli:it');
// 🔒 #210 round 25 M2: the human-check provider is shared (it protects the
//    shared accounts), so the command-line switch is refused on alpha.
svCheck('G', $svCli['ok'] === false && svCopyRow($svServer, 'alpha', 'bot_protection_provider') === null && (string) svLive($svServer, 'bot_protection_provider')['settingValue'] === $svLiveProvider, 'the human-check command-line switch on alpha is refused: the provider is shared (round 25 M2), and live\'s is unchanged');
svCheck('G', svCount($svServer, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `actorType` = 'cli' AND `entityKey` = 'alpha:bot_protection_provider' AND `outcome` = 'success'") === 0, '...and no successful change is recorded for alpha');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
adminSaveSetting(['key' => 'billing_currencies'], 'GBP,EUR', $svAdmin);
siteCopyValuesPretend('alpha');
$svCurrencies = adminPlansCurrencySettings(true);
siteCopyValuesPretend('live');
$svLiveCurrencies = adminPlansCurrencySettings(true);
svCheck('G', $svCurrencies['ok'] && $svCurrencies['offered'] === ['GBP', 'EUR'] && $svLiveCurrencies['offered'] !== ['GBP', 'EUR'], 'the plans screen\'s currency reader uses alpha\'s own list on alpha, live\'s on live');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
svCheck('G', setConfig('graph_token_cache', '{"access_token":"alpha-token","expires_at":9999999999}', ['group' => 'email', 'type' => 'json', 'isSensitive' => true, 'isEditable' => false]) === true, 'the mail token cache is written on alpha');
$svTokenRow = svCopyRow($svServer, 'alpha', 'graph_token_cache');
svCheck('G', $svTokenRow !== null && (int) $svTokenRow['isEncrypted'] === 1 && !str_contains((string) $svTokenRow['valueText'], 'alpha-token') && (string) svLive($svServer, 'graph_token_cache')['settingValue'] !== (string) $svTokenRow['valueText'], '...into alpha\'s own row, encrypted; live\'s cache row untouched');
$svToken = svAs('alpha', 'graph_token_cache');
svCheck('G', is_array($svToken) && $svToken['access_token'] === 'alpha-token' && svAs('live', 'graph_token_cache', []) === [], 'alpha reads its token back; live does not see it');
siteCopyValuesPretend('alpha');
svCheck('G', adminSettingsClearCache('graph_token_cache') === true && svCopyRow($svServer, 'alpha', 'graph_token_cache') === null, 'forgetting the token on alpha removes alpha\'s row only');

// ==============================================================================
// H. Pacing per key (round-twenty-one L7)
// ==============================================================================
echo PHP_EOL . 'H. Pacing per Go2My.Link key' . PHP_EOL;
dbQuery('DELETE FROM `tblGo2MyLinkCalls`', '', [])->close();
dbQuery('DELETE FROM `tblGo2MyLinkCallHours`', '', [])->close();
siteCopyValuesPretend('alpha');
$svAlphaTag = go2mylinkPaceTag(['apiBaseUrl' => 'https://go2my.link/api/v1', 'apiKey' => $svAlphaKey]);
svCheck('H', preg_match('/^[0-9a-f]{16}$/', $svAlphaTag) === 1 && go2mylinkPaceTag(['apiBaseUrl' => 'x', 'apiKey' => 'y'], 'live') === '', 'alpha\'s tag is a 16-character one-way code; live\'s is empty');
$svSmall = ['perMinute' => 3, 'priorityReserve' => 0, 'memberReserve' => 0, 'stopReserve' => 0];
foreach ([1, 2, 3] as $svCall) {
    go2mylinkPaceTake('member', ['paceTag' => $svAlphaTag, 'paceSettings' => $svSmall]);
}
$svFull = go2mylinkPaceTake('member', ['paceTag' => $svAlphaTag, 'paceSettings' => $svSmall]);
$svLiveCall = go2mylinkPaceTake('member', ['paceTag' => '', 'paceSettings' => $svSmall]);
svCheck('H', $svFull['ok'] === false && $svFull['reason'] === 'full' && $svLiveCall['ok'] === true, 'alpha\'s full minute does not hold live back');
svCheck('H', svCount($svServer, "SELECT COUNT(*) FROM `tblGo2MyLinkCalls` WHERE `paceKey` = ''") === 1 && svCount($svServer, 'SELECT COUNT(*) FROM `tblGo2MyLinkCalls` WHERE `paceKey` = ?', 's', [$svAlphaTag]) === 3, 'the rows say whose count they are');
svCheck('H', svCount($svServer, 'SELECT COALESCE(SUM(`calls`), 0) FROM `tblGo2MyLinkCallHours`') === 1, 'only live\'s call is counted in the day');
go2mylinkPaceNoteRetryAfter(600, ['paceTag' => $svAlphaTag]);
$svLiveCall = go2mylinkPaceTake('priority', ['paceTag' => '']);
$svAlphaCall = go2mylinkPaceTake('priority', ['paceTag' => $svAlphaTag]);
svCheck('H', $svLiveCall['ok'] === true && $svAlphaCall['ok'] === false && $svAlphaCall['reason'] === 'paused', 'a "wait" given to alpha\'s key pauses alpha only');
svCheck('H', go2mylinkPaceState()['pauseLeft'] === 0, 'live\'s admins are not alerted about alpha\'s wait');
go2mylinkPaceNoteRetryAfter(600, ['paceTag' => '']);
$svBetaTag = go2mylinkPaceTag(['apiBaseUrl' => 'https://go2my.link/api/v1', 'apiKey' => 'other-key'], 'beta');
svCheck('H', go2mylinkPaceTake('member', ['paceTag' => '', 'paceSettings' => $svSmall])['reason'] === 'paused' && go2mylinkPaceTake('member', ['paceTag' => $svBetaTag, 'paceSettings' => $svSmall])['ok'] === true, 'a "wait" given to live pauses live only, not another key');

// ==============================================================================
// I. The table unreadable after the upgrade
// ==============================================================================
echo PHP_EOL . 'I. The table missing after the upgrade' . PHP_EOL;
$svServer->query('RENAME TABLE `tblSiteCopyValues` TO `tblSiteCopyValuesAway`');
siteCopyValuesPretend('live');
siteCopyValuesLoad(true);
svCheck('I', svAs('live', 'site_url') === $svLiveSiteUrl && adminSaveSetting(['key' => 'email_from_name'], 'Live Sender Three', $svAdmin)['outcome'] === 'saved', 'live reads and saves as usual');
svCheck('I', svAs('alpha', 'site_url', 'DEFAULT') === '' && svAs('alpha', 'email_from_name') === 'Live Sender Three' && svAs('alpha', 'go2mylink_api_key', '') === '', 'alpha shows live\'s values but keeps its own addresses and keys unset (never live\'s)');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
svCheck('I', siteCopyValuesBanner() !== '' && adminSaveSetting(['key' => 'email_from_name'], 'X', $svAdmin)['outcome'] === 'refused' && adminSettingsLoadRows(['email_from_name'], true) === null, 'alpha shows the banner and refuses every save');
$svAwayPage = svRenderPage($svDbName, 'alpha', ['userID' => $svAdminID, 'token' => $svSessionToken, 'method' => 'GET', 'post' => [], 'csrf' => str_repeat('c', 64)]);
svCheck('I', str_contains($svAwayPage['html'], 'id="admin-copy-values-banner"') && str_contains($svAwayPage['html'], 'upgrade 0040') && !str_contains($svAwayPage['html'], 'Save email settings'), 'the real page as alpha shows the red banner and no save buttons');
$svServer->query('RENAME TABLE `tblSiteCopyValuesAway` TO `tblSiteCopyValues`');
siteCopyValuesPretend('live');
siteCopyValuesLoad(true);

// ==============================================================================
// J. The real page as alpha
// ==============================================================================
echo PHP_EOL . 'J. The real /admin/settings/ page as alpha' . PHP_EOL;
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
adminSaveSetting(['key' => 'email_from_name'], 'Alpha Sender', $svAdmin);
siteCopyValuesPretend('live');
$svBase = ['userID' => $svAdminID, 'token' => $svSessionToken, 'method' => 'GET', 'post' => [], 'csrf' => str_repeat('b', 64)];
$svPage = svRenderPage($svDbName, 'alpha', $svBase);
svCheck('J', $svPage['exit'] === 0 && isset($svPage['state']['copy']) && $svPage['state']['copy'] === 'alpha' && str_contains($svPage['html'], '<h1'), 'the page renders as the alpha copy (identity from CUERCODE_DEV_SITE_COPY) ' . substr($svPage['err'], 0, 300));
svCheck('J', str_contains($svPage['html'], 'id="copy-email_from_name"') && str_contains($svPage['html'], 'Live: Live Sender Three.') && str_contains($svPage['html'], 'name="use_live" value="email_from_name"'), 'a changed following setting shows "this test site / live" and a "Use live value" button');
svCheck('J', str_contains($svPage['html'], 'id="settings-copy-unset"') && str_contains($svPage['html'], '<li>Send emails</li>') && !str_contains($svPage['html'], $svAlphaKey), 'the unset own settings are listed; no key is on the page');
svCheck('J', (bool) preg_match('/<fieldset disabled><div class="mb-4">[^<]*<label for="f-email_queue_retention_days"/', $svPage['html']), 'a shared setting is shown read-only');
svCheck('J', str_contains($svPage['html'], 'Settings, plans and prices saved here apply to this test site only'), 'the admin notice says settings, plans and prices here apply to this test site only');
// ⏎ Round 25 L1: Enter presses a form's FIRST submit button, which must be a
//    plain save, never "Use live value".
$svFirstButtons = [];
if (preg_match_all('/<form method="POST" action="\/admin\/settings\/" novalidate data-admin-dirty-check>(.*?)<\/form>/s', $svPage['html'], $svForms) > 0) {
    foreach ($svForms[1] as $svForm) {
        if (preg_match('/<button type="submit"[^>]*>/', $svForm, $svFirst) === 1) {
            $svFirstButtons[] = $svFirst[0];
        }
    }
}
$svUseLiveFirst = array_filter($svFirstButtons, static function (string $svButton): bool {
    return str_contains($svButton, 'use_live');
});
svCheck('J', count($svFirstButtons) > 3 && $svUseLiveFirst === [], 'in every settings form the first submit button saves (Enter never presses "Use live value"; ' . count($svFirstButtons) . ' forms)');
$svPost = ['csrf_token' => $svBase['csrf'], 'settings_action' => 'save_section', 'section' => 'email', 'use_live' => 'email_from_name'];
$svUsed = svRenderPage($svDbName, 'alpha', array_merge($svBase, ['method' => 'POST', 'post' => $svPost]));
svCheck('J', svCopyRow($svServer, 'alpha', 'email_from_name') === null && str_contains((string) json_encode($svUsed['state']), 'follows the live value again'), 'pressing "Use live value" on the page drops alpha\'s own value');
$svLivePage = svRenderPage($svDbName, 'live', $svBase);
svCheck('J', $svLivePage['exit'] === 0 && !str_contains($svLivePage['html'], 'id="copy-') && !str_contains($svLivePage['html'], 'use_live'), 'the live page has no test-site lines or buttons');

// ==============================================================================
// K. Round 25 M1: only the live copy puts email in the shared queue
// ==============================================================================
echo PHP_EOL . 'K. Round twenty-five: email only from live' . PHP_EOL;
$svQueueBefore = svCount($svServer, 'SELECT COUNT(*) AS `c` FROM `tblEmailQueue`');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
clearConfigCache();
$svEmailOn = adminSaveSetting(['key' => 'email_enabled'], '1', $svAdmin);
svCheck('K', $svEmailOn['outcome'] === 'saved' && svAs('alpha', 'email_enabled') === true, 'alpha switches its own email on');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
clearConfigCache();
$svQueuedAlpha = queueEmail('member@example.invalid', 'verification', ['verificationUrl' => 'https://alpha.example.invalid/v', 'displayName' => 'A']);
siteCopyValuesPretend('unknown');
$svQueuedUnknown = queueEmail('member@example.invalid', 'verification', ['verificationUrl' => 'https://example.invalid/v', 'displayName' => 'A']);
svCheck('K', $svQueuedAlpha === false && $svQueuedUnknown === false && svCount($svServer, 'SELECT COUNT(*) AS `c` FROM `tblEmailQueue`') === $svQueueBefore, 'with its email switch on, alpha still queues nothing (nor does an unknown copy): live\'s job would send it with live\'s account');
siteCopyValuesPretend('live');
clearConfigCache();
$svQueuedLive = queueEmail('member@example.invalid', 'verification', ['verificationUrl' => 'https://example.invalid/v', 'displayName' => 'A']);
svCheck('K', is_int($svQueuedLive) && svCount($svServer, 'SELECT COUNT(*) AS `c` FROM `tblEmailQueue`') === $svQueueBefore + 1, 'the live copy queues as before');

// ==============================================================================
// L. Round 25 M2: a test copy cannot loosen limits on shared data
// ==============================================================================
echo PHP_EOL . 'L. Round twenty-five: the stricter limit applies' . PHP_EOL;
siteCopyValuesPretend('live');
clearConfigCache();
svCheck('L', adminSaveSetting(['key' => 'dynamic_code_changes_per_day'], '10', $svAdmin)['outcome'] === 'saved', 'live sets "times one code may be changed a day" to 10');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
clearConfigCache();
$svLooser = adminSaveSetting(['key' => 'dynamic_code_changes_per_day'], '50', $svAdmin);
svCheck('L', $svLooser['outcome'] === 'saved' && svAs('alpha', 'dynamic_code_changes_per_day') === 10, 'alpha saves a looser 50, but live\'s stricter 10 applies on alpha (got ' . var_export(svAs('alpha', 'dynamic_code_changes_per_day'), true) . ')');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
clearConfigCache();
$svStricter = adminSaveSetting(['key' => 'dynamic_code_changes_per_day'], '3', $svAdmin);
svCheck('L', $svStricter['outcome'] === 'saved' && svAs('alpha', 'dynamic_code_changes_per_day') === 3 && svAs('live', 'dynamic_code_changes_per_day') === 10, 'alpha\'s stricter 3 applies on alpha; live keeps 10');
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
clearConfigCache();
$svSuspendReports = adminSaveSetting(['key' => 'abuse_auto_suspend_reports'], '1', $svAdmin);
svCheck('L', $svSuspendReports['outcome'] !== 'saved' && svCopyRow($svServer, 'alpha', 'abuse_auto_suspend_reports') === null, 'alpha cannot set "reports that suspend a code" (shared: it decides about real codes)');
$svReportsBefore = svCount($svServer, 'SELECT COUNT(*) AS `c` FROM `tblAbuseReports`');
siteCopyValuesPretend('alpha');
$svSuspendAlpha = dynamicQrSuspend(999999, ['type' => 'admin', 'admin' => $svAdmin], 'Test from alpha', ['notify' => false, 'applyNow' => false]);
$svRestoreAlpha = dynamicQrRestore(999999, $svAdmin, 'Test from alpha');
$svReportAlpha  = abuseReportSubmit(['code' => 'Abc1234', 'category' => 'phishing', 'details' => 'Test from alpha'], ['ip' => '192.0.2.10', 'counted' => true]);
svCheck('L', $svSuspendAlpha['outcome'] === 'refused' && str_contains($svSuspendAlpha['message'], 'decision 0078') && $svRestoreAlpha['outcome'] === 'refused' && $svReportAlpha['stored'] === false && svCount($svServer, 'SELECT COUNT(*) AS `c` FROM `tblAbuseReports`') === $svReportsBefore, 'on alpha, suspending, lifting and reporting a code are refused (decision 0078: no test accounts yet)');
siteCopyValuesPretend('live');
$svSuspendLive = dynamicQrSuspend(999999, ['type' => 'admin', 'admin' => $svAdmin], 'Test from live', ['notify' => false, 'applyNow' => false]);
svCheck('L', $svSuspendLive['outcome'] !== 'refused' || !str_contains($svSuspendLive['message'], 'decision 0078'), 'on live the same suspension is not refused for being a test site (' . $svSuspendLive['outcome'] . ')');

// ==============================================================================
// M. Round 25 L3: a test copy using live's Go2My.Link key counts with live
// ==============================================================================
echo PHP_EOL . 'M. Round twenty-five: live\'s key, live\'s count' . PHP_EOL;
$svLiveKey = 'g2ml_' . bin2hex(random_bytes(4)) . '_' . substr(bin2hex(random_bytes(22)), 0, 43);
siteCopyValuesPretend('live');
clearConfigCache();
svCheck('M', adminSaveSetting(['key' => 'go2mylink_api_key'], $svLiveKey, $svAdmin)['outcome'] === 'saved', 'live saves its Go2My.Link key');
siteCopyValuesPretend('alpha');
$svLivePace = go2mylinkLivePaceSettings(true);
svCheck('M', $svLivePace['apiKey'] === $svLiveKey && $svLivePace['apiBaseUrl'] !== '', 'a test copy can tell live\'s Go2My.Link address and key (shared database and encryption key)');
svCheck('M', go2mylinkPaceTag(['apiBaseUrl' => $svLivePace['apiBaseUrl'], 'apiKey' => $svLiveKey], 'alpha') === '', 'alpha using live\'s address and key is counted with live (so live\'s wait holds it too)');
svCheck('M', strlen(go2mylinkPaceTag(['apiBaseUrl' => $svLivePace['apiBaseUrl'], 'apiKey' => $svAlphaKey], 'alpha')) === 16, 'alpha with its own key keeps its own count');
siteCopyValuesPretend('live');

// ==============================================================================
// N. #210 part 2: on a test copy an unset own setting is OFF, never a code default
// ==============================================================================
echo PHP_EOL . 'N. Unset own settings are off on a test copy' . PHP_EOL;
siteCopyValuesPretend('beta');
siteCopyValuesLoad(true);
svCheck('N', svAs('beta', 'go2mylink_api_base_url', CUERCODE_GO2MYLINK_DEFAULT_API_URL) === '', 'beta, nothing set: the Go2My.Link address is empty, never the production default');
svCheck('N', svAs('beta', 'dynamic_redirect_base_url', CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE) === '', 'beta: the short-link address is empty, never live\'s QRmy.Link');
svCheck('N', svAs('beta', 'api_cors_allowed_origins', '*') === '', 'beta: the API\'s allowed origins are none, never "*"');
svCheck('N', svAs('beta', 'site_url', 'https://cuercode.net') === '', 'beta: the website address is empty, never the live one');
svCheck('N', svAs('beta', 'email_enabled', true) === false && svAs('beta', 'debug_mode', true) === false && svAs('beta', 'dynamic_qr_enabled', true) === false, 'beta: email, debug output and dynamic codes are off whatever default a caller gives');
siteCopyValuesPretend('beta');
siteCopyValuesLoad(true);
clearConfigCache();
svCheck('N', adminSaveSetting(['key' => 'go2mylink_api_key'], $svAlphaKey, $svAdmin)['outcome'] === 'saved', 'beta enters only its own Go2My.Link key');
siteCopyValuesPretend('beta');
siteCopyValuesLoad(true);
clearConfigCache();
$svBetaGo2 = go2mylinkReadSettings(null, null, 'beta');
svCheck('N', $svBetaGo2['apiBaseUrl'] === '' && $svBetaGo2['problem'] === 'not_configured', 'beta with a key but no address of its own is "not set up": it never calls production Go2My.Link (' . $svBetaGo2['problem'] . ')');
siteCopyValuesPretend('beta');
clearConfigCache();
$svBetaGroup = getConfigGroup('redirects');
svCheck('N', array_key_exists('go2mylink_api_base_url', $svBetaGroup) && $svBetaGroup['go2mylink_api_base_url'] === '', 'beta: a whole group lists the unset own setting as empty (so no caller fallback is used)');
clearConfigCache();
svCheck('N', buildAccountActionUrl('verify-email', 'tok') === '/verify-email?token=tok', 'beta: an emailed link never points at the live site');
// 🟢 Live: exactly as before (its row, or the caller's default when it has none).
siteCopyValuesPretend('live');
clearConfigCache();
$svLiveCors = svLive($svServer, 'api_cors_allowed_origins');
$svLiveCorsExpected = '*';
if ($svLiveCors !== null) {
    $svLiveCorsExpected = (string) $svLiveCors['settingValue'];
}
$svLiveG2 = svLive($svServer, 'go2mylink_api_base_url');
svCheck('N', svAs('live', 'api_cors_allowed_origins', '*') === $svLiveCorsExpected && $svLiveG2 !== null && svAs('live', 'go2mylink_api_base_url', 'X') === (string) $svLiveG2['settingValue'], 'live reads its rows exactly as before');
svCheck('N', svAs('live', 'no_such_setting_' . bin2hex(random_bytes(3)), 'DEFAULT') === 'DEFAULT', 'live still gets the caller\'s default for a setting it has no row for');
svCheck('N', str_starts_with(buildAccountActionUrl('verify-email', 'tok'), rtrim((string) svLive($svServer, 'site_url')['settingValue'], '/') . '/verify-email'), 'live\'s emailed links as before');

// ==============================================================================
// O. Decision 0085: a copy that cannot tell which copy it is
// ==============================================================================
echo PHP_EOL . 'O. Decision 0085: an unsure copy uses no own setting and calls nothing' . PHP_EOL;
siteCopyValuesPretend('live');
clearConfigCache();
$svLiveEmailWas = svLive($svServer, 'email_enabled');
svCheck('O', adminSaveSetting(['key' => 'email_enabled'], '1', $svAdmin)['outcome'] === 'saved' && svAs('live', 'email_enabled') === true, 'live switches its email on');
svCheck('O', svAs('unknown', 'email_enabled', true) === false, 'an unknown copy: email is off whatever live says or a caller defaults to');
svCheck('O', svAs('unknown', 'go2mylink_api_key', 'X') === '' && svAs('live', 'go2mylink_api_key') === $svLiveKey, 'an unknown copy: live\'s Go2My.Link key is not used (live still reads it)');
svCheck('O', svAs('unknown', 'site_url', 'https://cuercode.net') === '' && svAs('unknown', 'paypal_mode', 'live') === '', 'an unknown copy: no website address and no payment mode (never live\'s)');
svCheck('O', svAs('unknown', 'email_from_name') === svAs('live', 'email_from_name'), 'an unknown copy: a following setting shows live\'s value');
siteCopyValuesPretend('unknown');
clearConfigCache();
svCheck('O', configStoredValueState('go2mylink_api_key') === 'missing', 'an unknown copy: live\'s stored key counts as "not entered" there');
$svUnknownGo2 = go2mylinkReadSettings(null, null, 'unknown');
svCheck('O', $svUnknownGo2['problem'] === 'copy_unknown' && $svUnknownGo2['apiKey'] === '', 'an unknown copy: Go2My.Link is refused for the real reason, with no key in hand');
svCheck('O', getGraphAccessToken() === null, 'an unknown copy: no Microsoft token is asked for');
$svHcCalls = 0;
$svHcUnknown = humanCheckVerifyRequest(['cf-turnstile-response' => 'tok'], [
    'purpose' => 'login',
    'transport' => static function (string $url, array $fields, int $timeout) use (&$svHcCalls): array {
        $svHcCalls++;
        return ['ok' => true, 'status' => 200, 'body' => '{"success":true}', 'error' => ''];
    },
]);
svCheck('O', $svHcUnknown['ok'] === false && $svHcUnknown['reason'] === 'copy_unknown' && $svHcCalls === 0, 'an unknown copy: sign-in is refused plainly and no human-check provider is asked');
siteCopyValuesPretend('unknown');
clearConfigCache();
svCheck('O', setConfig('email_from_name', 'From unknown') === false && svAs('live', 'email_from_name') !== 'From unknown', 'an unknown copy saves nothing');
$svUnknownPage = svRenderPage($svDbName, 'unknown', $svBase);
svCheck('O', $svUnknownPage['exit'] === 0 && str_contains($svUnknownPage['html'], 'id="site-copy-unknown-banner"') && str_contains($svUnknownPage['html'], 'takes no payments') && substr_count($svUnknownPage['html'], 'cannot tell which copy it is (live, alpha, beta or rc)') === 1, 'the real settings page on an unknown copy shows a Global Admin the red warning, once');
$svLiveBanner = svRenderPage($svDbName, 'live', $svBase);
svCheck('O', $svLiveBanner['exit'] === 0 && !str_contains($svLiveBanner['html'], 'site-copy-unknown-banner'), 'the live page has no such warning');
siteCopyValuesPretend('live');
clearConfigCache();
$svEmailRestore = '0';
if ($svLiveEmailWas !== null) {
    $svEmailRestore = (string) $svLiveEmailWas['settingValue'];
}
adminSaveSetting(['key' => 'email_enabled'], $svEmailRestore, $svAdmin);

// ==============================================================================
// P. #210 package B: each test copy's own plans and prices
// ==============================================================================
echo PHP_EOL . 'P. Package B: a test copy\'s own plans and prices; live\'s rows never change' . PHP_EOL;
require_once $svSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_admin_limits.php';

/**
 * 🧮 Everything in live's plan, price and own-limit rows, as one fingerprint.
 */
function svPlanTablesPrint(\mysqli $svDb): string
{
    $svText = '';
    foreach (['tblSubscriptionPlans' => 'planID', 'tblPlanPricePoints' => 'pricePointID', 'tblUserLimitOverrides' => 'userID'] as $svTable => $svOrder) {
        $svResult = $svDb->query('SELECT * FROM `' . $svTable . '` ORDER BY `' . $svOrder . '`');
        $svText .= $svTable . json_encode($svResult->fetch_all(MYSQLI_ASSOC));
    }
    return hash('sha256', $svText);
}

siteCopyValuesPretend('live');
clearConfigCache();
featuresCacheStore('clearAll');
$svPro = svRow($svServer, "SELECT `planID`, `planName`, `limitsJSON`, `featuresJSON` FROM `tblSubscriptionPlans` WHERE `planKey` = 'pro'");
$svProID = (int) $svPro['planID'];
$svLivePrint = svPlanTablesPrint($svServer);

// ✏️ The plan form, as alpha: alpha's own name and order; live's row untouched.
siteCopyValuesPretend('alpha');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
$svAlphaPlan = adminPlansLoadPlan($svProID, false)['row'];
$svUpdate = adminPlansUpdate($svAdmin, $svProID, adminPlansFormFingerprint($svAlphaPlan), ['plan_name' => 'Pro on alpha']);
svCheck('P', $svUpdate['ok'] === true && str_contains($svUpdate['message'], 'this test site only'), 'alpha saves a plan\'s name for itself (' . $svUpdate['message'] . ')');
$svOwnPlan = svCopyRow($svServer, 'alpha', 'pro');
$svOwnPlanRow = svRow($svServer, "SELECT `valueText` FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` = 'plan' AND `rowKey` = 'pro'");
svCheck('P', $svOwnPlanRow !== null && json_decode((string) $svOwnPlanRow['valueText'], true) === ['planName' => 'Pro on alpha'], 'alpha keeps only what differs from live: ' . (string) ($svOwnPlanRow['valueText'] ?? 'nothing'));
svCheck('P', adminPlansLoadPlan($svProID, false)['row']['planName'] === 'Pro on alpha', 'alpha\'s plan screen shows its own name');
$svAudit = svRow($svServer, "SELECT `entityKey` FROM `tblAdminAuditLog` WHERE `action` = 'plan.update' ORDER BY `auditID` DESC LIMIT 1");
svCheck('P', $svAudit !== null && $svAudit['entityKey'] === 'alpha:pro', 'the change log names the copy (alpha:pro)');
siteCopyValuesPretend('live');
svCheck('P', adminPlansLoadPlan($svProID, false)['row']['planName'] === $svPro['planName'], 'live still shows live\'s name');

// 🏷️ Off sale on alpha only (a plan no setting depends on): alpha's pricing
//    list leaves it out, live's keeps it.
siteCopyValuesPretend('live');
$svLiveShown = listPublicPlansForDisplay();
$svSettingPlans = (array) adminPlansSettingPlanKeys(false);
$svOffKey = '';
$svOffID  = 0;
foreach ($svLiveShown as $svShown) {
    if ($svOffKey === '' && adminPlansProtectedReason((string) $svShown['planKey'], $svSettingPlans) === '') {
        $svOffKey = (string) $svShown['planKey'];
        $svOffID  = (int) $svShown['planID'];
    }
}
siteCopyValuesPretend('alpha');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
$svOff = adminPlansSetOnSale($svAdmin, $svOffID, adminPlansFormFingerprint((array) adminPlansLoadPlan($svOffID, false)['row']), false, true);
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
$svAlphaKeys = array_column(listPublicPlansForDisplay(), 'planKey');
siteCopyValuesPretend('live');
$svLiveKeys = array_column(listPublicPlansForDisplay(), 'planKey');
svCheck('P', $svOffKey !== '' && $svOff['ok'] === true && !in_array($svOffKey, $svAlphaKeys, true) && in_array($svOffKey, $svLiveKeys, true), 'off sale on alpha: alpha\'s pricing page leaves ' . $svOffKey . ' out, live\'s still shows it (' . $svOff['message'] . ')');
siteCopyValuesPretend('alpha');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
$svBackOn = adminPlansSetOnSale($svAdmin, $svOffID, adminPlansFormFingerprint((array) adminPlansLoadPlan($svOffID, false)['row']), true, false);
svCheck('P', $svBackOn['ok'] === true && svRow($svServer, "SELECT `valueText` FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` = 'plan' AND `rowKey` = ?", 's', [$svOffKey]) === null, 'back on sale on alpha: the same as live again, so alpha keeps no value for it');

// 💷 A price amount on alpha only.
siteCopyValuesPretend('alpha');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PRICE, true);
$svAlphaPrices = (array) adminPlansLoadPrices($svProID, false);
$svMonthly = null;
foreach ($svAlphaPrices as $svPrice) {
    if ((string) $svPrice['priceGroupKey'] === 'monthly' && (int) $svPrice['isActive'] === 1 && $svMonthly === null) {
        $svMonthly = $svPrice;
    }
}
$svCurrencies = adminPlansCurrencySettings();
$svAmounts = [];
foreach ($svCurrencies['offered'] as $svCurrency) {
    $svAmounts[$svCurrency] = '';
    foreach ($svAlphaPrices as $svPrice) {
        if ((string) $svPrice['priceGroupKey'] === 'monthly' && (int) $svPrice['isActive'] === 1 && (string) $svPrice['currency'] === $svCurrency) {
            $svAmounts[$svCurrency] = rtrim(rtrim((string) $svPrice['amount'], '0'), '.');
        }
    }
}
svCheck('P', $svMonthly !== null, 'Pro has a monthly price to change (' . (string) ($svMonthly['priceKey'] ?? 'none') . ')');
if ($svMonthly !== null) {
    $svAmounts[(string) $svMonthly['currency']] = '1.23';
    $svPriceSave = adminPricesSaveGroup($svAdmin, $svProID, 'monthly', adminPlansPricesFingerprint($svAlphaPrices), ['amount' => $svAmounts, 'valid_from_date' => '', 'valid_from_time' => '', 'valid_until_date' => '', 'valid_until_time' => '', 'recommended' => (string) (int) $svMonthly['isDefault']]);
    siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PRICE, true);
    $svAlphaAfter = [];
    foreach ((array) adminPlansLoadPrices($svProID, false) as $svPrice) {
        $svAlphaAfter[(string) $svPrice['priceKey']] = (string) $svPrice['amount'];
    }
    svCheck('P', $svPriceSave['ok'] === true && isset($svAlphaAfter[(string) $svMonthly['priceKey']]) && (float) $svAlphaAfter[(string) $svMonthly['priceKey']] === 1.23, 'alpha saves its own monthly amount (' . $svPriceSave['message'] . ')');
    $svNewCurrency = '';
    foreach ($svAmounts as $svCurrency => $svAmount) {
        if ($svAmount === '' && $svNewCurrency === '') {
            $svNewCurrency = $svCurrency;
        }
    }
    if ($svNewCurrency !== '') {
        $svAddAmounts = $svAmounts;
        $svAddAmounts[$svNewCurrency] = '2.00';
        $svAdd = adminPricesSaveGroup($svAdmin, $svProID, 'monthly', adminPlansPricesFingerprint((array) adminPlansLoadPrices($svProID, false)), ['amount' => $svAddAmounts, 'recommended' => (string) (int) $svMonthly['isDefault']] + ['valid_from_date' => '', 'valid_from_time' => '', 'valid_until_date' => '', 'valid_until_time' => '']);
        svCheck('P', $svAdd['ok'] === false && str_contains($svAdd['message'], 'live site'), 'alpha cannot add a price in a new currency (it would be a live row)');
    }
}

// 🚫 What only live does: refused on alpha, and nothing changes.
siteCopyValuesPretend('alpha');
$svFp = adminPlansFormFingerprint(adminPlansLoadPlan($svProID, false)['row']);
$svCreate  = adminPlansCreate($svAdmin, ['plan_key' => 'alpha_made', 'plan_kind' => 'ordinary', 'plan_name' => 'Made on alpha']);
$svDelete  = adminPlansDelete($svAdmin, $svProID, $svFp, true);
$svVersion = adminPlansNewVersion($svAdmin, $svProID, $svFp, 'pro_v9', true);
$svOwnLimit = adminSetUserLimitOverride($svAdmin, $svAdminID, 'dynamic_codes', 50, 'Test from alpha');
svCheck('P', $svCreate['ok'] === false && $svDelete['ok'] === false && $svVersion['ok'] === false && str_contains($svCreate['message'], 'only be done on the live site'), 'alpha cannot create, delete or copy a plan');
svCheck('P', $svOwnLimit['ok'] === false && str_contains($svOwnLimit['message'], 'decision 0078'), 'alpha cannot set one person\'s own limit (decision 0078)');

// ⚖️ The stricter limit when something is made or counted (D-086).
siteCopyValuesPretend('alpha');
$svLiveLimits = json_decode((string) $svPro['limitsJSON'], true);
$svLiveFeatures = json_decode((string) $svPro['featuresJSON'], true);
$svOwnLimits = $svLiveLimits;
$svOwnLimits['dynamic_codes'] = 1;
$svOwnLimits['api_keys'] = (int) $svLiveLimits['api_keys'] + 100;
$svOwnFeatures = $svLiveFeatures;
$svOwnFeatures['dynamic_qr'] = false;
siteCopyKindSave(CUERCODE_SITE_COPY_KIND_PLAN, 'pro', ['planName' => 'Pro on alpha', 'isActive' => '0', 'limitsJSON' => json_encode($svOwnLimits), 'featuresJSON' => json_encode($svOwnFeatures)]);
featuresCacheStore('clearAll');
$svAlphaGate = planByKey('pro');
siteCopyValuesPretend('live');
featuresCacheStore('clearAll');
$svLiveGate = planByKey('pro');
svCheck('P', $svAlphaGate['limits']['dynamic_codes'] === 1 && $svAlphaGate['limits']['api_keys'] === (int) $svLiveLimits['api_keys'] && $svAlphaGate['features']['dynamic_qr'] === false, 'on alpha the stricter applies: its lower code limit, live\'s lower key limit, its feature switched off');
svCheck('P', $svLiveGate['limits'] == $svLiveLimits && $svLiveGate['features'] == $svLiveFeatures && $svLiveGate['planName'] === $svPro['planName'], 'live\'s plan is exactly live\'s');
siteCopyValuesPretend('alpha');
$svPerson = adminLimitsFindPerson($svAdminID, 'dynamic_codes');
svCheck('P', is_array($svPerson) && array_key_exists('livePlanNumber', $svPerson), 'the limits page has this test site\'s number and live\'s');

// 🧮 After all that, live's plan, price and own-limit rows are exactly as they were.
svCheck('P', svPlanTablesPrint($svServer) === $svLivePrint, 'live\'s plans, prices and people\'s own limits did not change at all');

// ↩️ "Use live values": alpha's plan and prices follow live again.
siteCopyValuesPretend('alpha');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PRICE, true);
$svUseLive = adminPlansUseLive($svAdmin, $svProID, adminPlansFormFingerprint(adminPlansLoadPlan($svProID, false)['row']));
$svLeft = svCount($svServer, "SELECT COUNT(*) AS `c` FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` IN ('plan', 'price') AND `rowKey` NOT LIKE 'ended:%'");
$svUseAudit = svRow($svServer, "SELECT `entityKey` FROM `tblAdminAuditLog` WHERE `action` = 'plan.use_live' ORDER BY `auditID` DESC LIMIT 1");
svCheck('P', $svUseLive['ok'] === true && $svLeft === 0 && $svUseAudit !== null && $svUseAudit['entityKey'] === 'alpha:pro', 'Use live values drops alpha\'s plan and price values, audited as plan.use_live naming alpha (' . $svUseLive['message'] . ')');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
svCheck('P', adminPlansLoadPlan($svProID, false)['row']['planName'] === $svPro['planName'], 'alpha shows live\'s plan again');
// 🗃️ #237: what was dropped is kept, under a key nothing asks for, dated.
$svEnded = svRow($svServer, "SELECT * FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` = 'plan' AND `rowKey` LIKE 'ended:%:pro' ORDER BY `siteCopyValueID` DESC LIMIT 1");
svCheck('P', $svEnded !== null && $svEnded['rowKey'] === 'ended:' . $svEnded['siteCopyValueID'] . ':pro' && $svEnded['valueText'] !== null && $svEnded['removedAt'] !== null, '#237: alpha\'s dropped plan values are kept, dated');
siteCopyKindSave(CUERCODE_SITE_COPY_KIND_PLAN, 'pro', ['planName' => 'Alpha once more']);
svCheck('P', adminPlansLoadPlan($svProID, false)['row']['planName'] === 'Alpha once more', '#237: alpha can have a value of its own again');
siteCopyKindSave(CUERCODE_SITE_COPY_KIND_PLAN, 'pro', []);
svCheck('P', adminPlansLoadPlan($svProID, false)['row']['planName'] === $svPro['planName'] && svCount($svServer, "SELECT COUNT(*) FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` = 'plan' AND `rowKey` LIKE 'ended:%:pro'") >= 2, '#237: and drop it again; both records are kept');
siteCopySettingWrite('sso_google_client_secret', encryptValue('a-secret-value'), 'string', true);
svCheck('P', siteCopySettingRemove('sso_google_client_secret') === true && svCopyRow($svServer, 'alpha', 'sso_google_client_secret') === null && svCount($svServer, "SELECT COUNT(*) FROM `tblSiteCopyValues` WHERE `rowKey` LIKE 'ended:%:sso_google_client_secret' AND `valueText` IS NULL AND `removedAt` IS NOT NULL") === 1, '#237: a secret that is dropped is emptied; its record is kept');

// 🔑 Round 27 M1: a price key is unique only WITHIN a plan. Another plan
//    with a price of the same key must never get Pro's change, and "Use
//    live values" on Pro must never remove the other plan's own change.
if ($svMonthly !== null) {
    $svTwin = svRow($svServer, 'SELECT `pricePointID`, `planID`, `amount`, `currency`, `isDefault` FROM `tblPlanPricePoints` WHERE `priceKey` = ? AND `planID` <> ? AND `isActive` = 1 ORDER BY `planID` LIMIT 1', 'si', [(string) $svMonthly['priceKey'], $svProID]);
    svCheck('P', $svTwin !== null, 'round 27 M1: another plan has a price with Pro\'s monthly key (' . (string) $svMonthly['priceKey'] . ')');
    if ($svTwin !== null) {
        $svTwinPlan = (int) $svTwin['planID'];
        /** 💷 Save one plan's monthly prices on alpha with one currency's amount changed. */
        $svSaveMonthly = static function (int $svPlan, string $svCurrency, string $svAmount) use ($svAdmin): array {
            $svRows = (array) adminPlansLoadPrices($svPlan, false);
            $svAll  = [];
            $svDefault = '0';
            foreach (adminPlansCurrencySettings()['offered'] as $svCode) {
                $svAll[$svCode] = '';
            }
            foreach ($svRows as $svRow) {
                if ((string) $svRow['priceGroupKey'] === 'monthly' && (int) $svRow['isActive'] === 1) {
                    $svAll[(string) $svRow['currency']] = rtrim(rtrim((string) $svRow['amount'], '0'), '.');
                    $svDefault = (string) (int) $svRow['isDefault'];
                }
            }
            $svAll[$svCurrency] = $svAmount;
            return adminPricesSaveGroup($svAdmin, $svPlan, 'monthly', adminPlansPricesFingerprint($svRows), ['amount' => $svAll, 'valid_from_date' => '', 'valid_from_time' => '', 'valid_until_date' => '', 'valid_until_time' => '', 'recommended' => $svDefault]);
        };
        /** 💷 One plan's amount for a price key, as alpha shows it. */
        $svAmountOn = static function (int $svPlan, string $svKey): string {
            siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PRICE, true);
            foreach ((array) adminPlansLoadPrices($svPlan, false) as $svRow) {
                if ((string) $svRow['priceKey'] === $svKey) {
                    return (string) $svRow['amount'];
                }
            }
            return '';
        };
        siteCopyValuesPretend('alpha');
        $svProSave = $svSaveMonthly($svProID, (string) $svMonthly['currency'], '1.11');
        svCheck('P', $svProSave['ok'] === true && (float) $svAmountOn($svProID, (string) $svMonthly['priceKey']) === 1.11, 'round 27 M1: alpha changes Pro\'s monthly price (' . $svProSave['message'] . ')');
        svCheck('P', (float) $svAmountOn($svTwinPlan, (string) $svMonthly['priceKey']) === (float) $svTwin['amount'], 'round 27 M1: the other plan\'s price with the same key keeps live\'s amount on alpha');
        $svTwinSave = $svSaveMonthly($svTwinPlan, (string) $svTwin['currency'], '7.77');
        svCheck('P', $svTwinSave['ok'] === true && (float) $svAmountOn($svTwinPlan, (string) $svMonthly['priceKey']) === 7.77 && (float) $svAmountOn($svProID, (string) $svMonthly['priceKey']) === 1.11, 'round 27 M1: each plan keeps its own change on alpha');
        $svProUseLive = adminPlansUseLive($svAdmin, $svProID, adminPlansFormFingerprint(adminPlansLoadPlan($svProID, false)['row']));
        svCheck('P', $svProUseLive['ok'] === true && (float) $svAmountOn($svProID, (string) $svMonthly['priceKey']) === (float) $svMonthly['amount'] && (float) $svAmountOn($svTwinPlan, (string) $svMonthly['priceKey']) === 7.77, 'round 27 M1: "Use live values" on Pro leaves the other plan\'s own change in place');
        svCheck('P', svCount($svServer, "SELECT COUNT(*) FROM `tblSiteCopyValues` WHERE `dataKind` = 'price' AND `rowKey` = ?", 's', [$svTwinPlan . ':' . (string) $svMonthly['priceKey']]) === 1, 'round 27 M1: the change is kept under "<planID>:<priceKey>"');
        adminPlansUseLive($svAdmin, $svTwinPlan, adminPlansFormFingerprint(adminPlansLoadPlan($svTwinPlan, false)['row']));
        siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PRICE, true);
    }
}

// 🟢 Live saves its own plan rows exactly as before.
siteCopyValuesPretend('live');
$svLiveSave = adminPlansUpdate($svAdmin, $svProID, adminPlansFormFingerprint(adminPlansLoadPlan($svProID, false)['row']), ['plan_name' => 'Pro live renamed']);
svCheck('P', $svLiveSave['ok'] === true && svRow($svServer, 'SELECT `planName` FROM `tblSubscriptionPlans` WHERE `planID` = ?', 'i', [$svProID])['planName'] === 'Pro live renamed' && svCount($svServer, "SELECT COUNT(*) AS `c` FROM `tblSiteCopyValues` WHERE `dataKind` = 'plan' AND `rowKey` NOT LIKE 'ended:%'") === 0, 'live writes its own plan row, as before, and nothing for a test copy');

// ==============================================================================
// R. Round 27 L2: API key rate limits on rows every copy shares
// ==============================================================================
echo PHP_EOL . 'R. API key rate limits (round 27 L2)' . PHP_EOL;
siteCopyValuesPretend('live');
featuresCacheStore('clear', 'user:' . $svAdminID);
$svKeyPlan = planForUser($svAdminID);
$svLiveMin = limitFor('api_rate_limit_per_min', $svAdminID);
$svLiveDay = limitFor('api_rate_limit_per_day', $svAdminID);
svCheck('R', $svLiveMin > 2 && $svLiveDay > 2, 'live\'s plan "' . (string) $svKeyPlan['planKey'] . '" allows ' . $svLiveMin . ' a minute and ' . $svLiveDay . ' a day');
// 🧪 alpha's own stricter numbers for that plan (as its plan screen would keep them).
$svStricter = $svKeyPlan['limits'];
$svStricter['api_rate_limit_per_min'] = 2;
$svStricter['api_rate_limit_per_day'] = 2;
$svStricterJson = (string) json_encode(['limitsJSON' => (string) json_encode($svStricter)]);
$svPlanKeyR = (string) $svKeyPlan['planKey'];
$svServer->query("DELETE FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` = 'plan'");
$svInsertR = $svServer->prepare("INSERT INTO `tblSiteCopyValues` (`siteCopy`, `dataKind`, `rowKey`, `valueText`, `valueType`, `isEncrypted`) VALUES ('alpha', 'plan', ?, ?, 'json', 0)");
$svInsertR->bind_param('ss', $svPlanKeyR, $svStricterJson);
$svInsertR->execute();
$svInsertR->close();
$svServer->query("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, `isActive`) VALUES ('" . str_repeat('ab', 32) . "', 'cqr_it', 'IT key', " . $svAdminID . ", '[]', 1, 1, 1)");

siteCopyValuesPretend('alpha');
siteCopyKindRows(CUERCODE_SITE_COPY_KIND_PLAN, true);
featuresCacheStore('clear', 'user:' . $svAdminID);
featuresCacheStore('clear', 'plan:alpha:' . $svPlanKeyR);
svCheck('R', limitFor('api_rate_limit_per_min', $svAdminID) === 2, 'alpha\'s own limit is the stricter 2 a minute');
svCheck('R', resolveClampedApiKeyRateLimits($svAdminID) === [$svLiveMin, $svLiveDay], 'a key made on alpha is stored with LIVE\'s numbers, never alpha\'s');
svCheck('R', syncApiKeyLimitsForUser($svAdminID) === true && svCount($svServer, 'SELECT COUNT(*) FROM `tblAPIKeys` WHERE `userID` = ? AND `rateLimitPerMin` = ? AND `rateLimitPerDay` = ?', 'iii', [$svAdminID, $svLiveMin, $svLiveDay]) >= 1, 'a re-sync run on alpha writes live\'s numbers onto the shared key rows');
svCheck('R', apiKeyCopyRateLimits($svAdminID, $svLiveMin, $svLiveDay) === [2, 2], 'on alpha the key is held to the stricter 2 and 2');
svCheck('R', apiKeyRateLimitsNow($svAdminID, 9, 9) === [2, 2], 'plan 1.4: ...and that is what a call with the key gets there');
siteCopyValuesPretend('live');
featuresCacheStore('clear', 'user:' . $svAdminID);
svCheck('R', apiKeyCopyRateLimits($svAdminID, $svLiveMin, $svLiveDay) === [$svLiveMin, $svLiveDay], 'on live the same key has live\'s numbers: alpha\'s never reach live');
svCheck('R', apiKeyRateLimitsNow($svAdminID, 9, 9) === [$svLiveMin, $svLiveDay], 'plan 1.4: ...whatever was stored on the key');
$svServer->query("DELETE FROM `tblSiteCopyValues` WHERE `siteCopy` = 'alpha' AND `dataKind` = 'plan'");

// ==============================================================================
// S. #210 P6: test-site email only to testers; job limits; human-check health
// ==============================================================================
echo PHP_EOL . 'S. #210 P6: email only to testers, job time limits, human-check health per copy' . PHP_EOL;
$svMailParams = ['verificationUrl' => 'https://example.invalid/v', 'displayName' => 'A'];
siteCopyValuesPretend('alpha');
siteCopyValuesLoad(true);
$svBefore = svCount($svServer, 'SELECT COUNT(*) FROM `tblEmailQueue`');
svCheck('S', queueEmail('tester@example.com', 'verification', $svMailParams) === false && svCount($svServer, 'SELECT COUNT(*) FROM `tblEmailQueue`') === $svBefore, 'alpha with nobody listed queues nothing');
$svSaved = adminSaveSetting(['key' => 'test_site_email_testers'], "Tester@Example.com\nsecond@example.com", $svAdmin);
svCheck('S', $svSaved['outcome'] === 'saved' && (string) (svCopyRow($svServer, 'alpha', 'test_site_email_testers')['valueText'] ?? '') === 'tester@example.com, second@example.com', 'alpha saves its own list of testers, tidied (got ' . $svSaved['outcome'] . ')');
svCheck('S', svLive($svServer, 'test_site_email_testers') === null, 'live\'s settings get no list');
$svQueued = queueEmail('TESTER@example.com', 'verification', $svMailParams);
$svRow = svRow($svServer, 'SELECT `siteCopy`, `subject` FROM `tblEmailQueue` WHERE `emailID` = ?', 'i', [(int) $svQueued]);
svCheck('S', is_int($svQueued) && is_array($svRow) && $svRow['siteCopy'] === 'alpha' && str_starts_with((string) $svRow['subject'], '[ALPHA] '), 'alpha queues an email to a listed tester, tagged alpha, subject starting [ALPHA]');
$svBefore = svCount($svServer, 'SELECT COUNT(*) FROM `tblEmailQueue`');
svCheck('S', queueEmail('member@example.com', 'verification', $svMailParams) === false && svCount($svServer, 'SELECT COUNT(*) FROM `tblEmailQueue`') === $svBefore, 'alpha skips a real member (nothing queued)');
svCheck('S', svCount($svServer, "SELECT COUNT(*) FROM `tblActivityLog` WHERE `activityType` = 'email_skipped' AND `activityDetail` LIKE '%not on it (decision 0075)%'") >= 1, 'the skip and its reason are recorded in the activity log');
siteCopyValuesPretend('beta');
siteCopyValuesLoad(true);
// 🧹 The settings cache belongs to one request (one copy); clear it on a switch.
clearConfigCache();
svCheck('S', emailTesterList() === [] && queueEmail('tester@example.com', 'verification', $svMailParams) === false, 'beta never borrows alpha\'s list: nobody is listed there');
siteCopyValuesPretend('live');
clearConfigCache();
$svQueued = queueEmail('member@example.com', 'verification', $svMailParams);
$svRow = svRow($svServer, 'SELECT `siteCopy`, `subject` FROM `tblEmailQueue` WHERE `emailID` = ?', 'i', [(int) $svQueued]);
svCheck('S', is_int($svQueued) && is_array($svRow) && $svRow['siteCopy'] === 'live' && !str_starts_with((string) $svRow['subject'], '['), 'live queues to anyone, subject unchanged');
svCheck('S', siteCopyJobLimits() === ['minuteMinutes' => 10, 'dailyHours' => 26, 'takeoverHours' => 48], 'with nothing saved the job limits are 10 minutes, 26 hours, 48 hours');
svCheck('S', adminSaveSetting(['key' => 'test_site_job_minute_minutes'], '30', $svAdmin)['outcome'] === 'saved', 'a Global Admin on live saves the every-minute limit');
siteCopyValuesPretend('alpha');
clearConfigCache('test_site_job_minute_minutes');
svCheck('S', siteCopyJobLimits()['minuteMinutes'] === 30, 'alpha uses live\'s saved limit');
svCheck('S', adminSaveSetting(['key' => 'test_site_job_minute_minutes'], '60', $svAdmin)['outcome'] === 'refused', 'alpha cannot change it (a shared setting)');
humanCheckStateTableReady(true);
svCheck('S', humanCheckStateWrite(humanCheckHealthKey('turnstile'), 'down') === true, 'alpha remembers its own provider result');
siteCopyValuesPretend('live');
svCheck('S', humanCheckCachedHealth('turnstile') === 'up' && svRow($svServer, "SELECT `stateValue` FROM `tblHumanCheckState` WHERE `stateKey` = 'alpha:health:turnstile'")['stateValue'] === 'down', 'alpha\'s "down" is kept under alpha\'s name and never reaches live');
$svServer->query("DELETE FROM `tblSiteCopyValues` WHERE `rowKey` = 'test_site_email_testers'");

// ==============================================================================
// T. #210 P7: upgrades from a test site (decision 0074), the installer (0082)
// ==============================================================================
echo PHP_EOL . 'T. #210 P7: upgrades from a test site, and the setup page' . PHP_EOL;
// 📂 Every real upgrade (all applied above) plus two made-up ones: 0098 only
//    adds a table; 0099 changes existing rows. Removed at the end.
$svUpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_p7_' . bin2hex(random_bytes(6));
mkdir($svUpDir, 0700);
foreach (glob(migrationDefaultDirectory() . DIRECTORY_SEPARATOR . '*.php') as $svFile) {
    copy($svFile, $svUpDir . DIRECTORY_SEPARATOR . basename($svFile));
}
file_put_contents($svUpDir . DIRECTORY_SEPARATOR . '0098_it_add_only.php', "<?php\nreturn ['key' => '0098_it_add_only', 'description' => 'IT add only', 'steps' => [['type' => 'create_table', 'table' => 'tblItP7', 'sql' => 'CREATE TABLE IF NOT EXISTS `tblItP7` (`a` INT NULL)']]];\n");
file_put_contents($svUpDir . DIRECTORY_SEPARATOR . '0099_it_changes_rows.php', "<?php\nreturn ['key' => '0099_it_changes_rows', 'description' => 'IT changes rows', 'steps' => [['type' => 'update_if_unchanged', 'table' => 'tblSettings', 'sql' => \"UPDATE `tblSettings` SET `description` = 'IT P7' WHERE `settingKey` = 'it_p7_none'\"]]];\n");
$svInstallSql = migrationDefaultInstallSqlPath();
$svT = migrationRun(getDB(), 'apply', 'it', $svUpDir, $svInstallSql, ['copy' => 'unknown', 'backupConfirmed' => true]);
svCheck('T', $svT['status'] === 'copy_refused' && svCount($svServer, "SELECT COUNT(*) FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblItP7'") === 0, 'an unknown copy applies nothing, even with a backup confirmed');
$svT = migrationRun(getDB(), 'apply', 'it', $svUpDir, $svInstallSql, ['copy' => 'alpha']);
svCheck('T', $svT['status'] === 'copy_refused' && str_contains($svT['error'], 'backup') && svCount($svServer, "SELECT COUNT(*) FROM `tblSchemaMigrations` WHERE `migrationKey` LIKE '009%'") === 0, 'alpha applies nothing without a confirmed backup');
$svT = migrationRun(getDB(), 'status', 'status', $svUpDir, $svInstallSql, ['copy' => 'alpha']);
$svOutcomes = [];
foreach ($svT['migrations'] as $svMigration) {
    $svOutcomes[$svMigration['key']] = $svMigration['outcome'];
}
svCheck('T', $svOutcomes === ['0098_it_add_only' => 'pending', '0099_it_changes_rows' => 'waits_for_live'], 'alpha\'s status: 0098 can be applied, 0099 waits for the live site');
$svT = migrationRun(getDB(), 'apply', 'it', $svUpDir, $svInstallSql, ['copy' => 'alpha', 'backupConfirmed' => true]);
$svLedger = svRow($svServer, "SELECT `appliedBy` FROM `tblSchemaMigrations` WHERE `migrationKey` = '0098_it_add_only'");
svCheck('T', $svT['status'] === 'ok' && is_array($svLedger) && $svLedger['appliedBy'] === 'alpha:it', 'alpha, with a backup confirmed, applies the add-only upgrade; the ledger says "alpha:it"');
svCheck('T', svCount($svServer, "SELECT COUNT(*) FROM `tblSchemaMigrations` WHERE `migrationKey` = '0099_it_changes_rows'") === 0 && str_contains(implode(' ', migrationFormatReport('apply', $svT)), 'wait for the live site'), 'the upgrade that changes rows is not applied from alpha, and the report says it waits for live');
$svT = migrationRun(getDB(), 'apply', 'it', $svUpDir, $svInstallSql, ['copy' => 'live']);
$svLedger = svRow($svServer, "SELECT `appliedBy` FROM `tblSchemaMigrations` WHERE `migrationKey` = '0099_it_changes_rows'");
svCheck('T', $svT['status'] === 'ok' && is_array($svLedger) && $svLedger['appliedBy'] === 'it', 'live applies it as before, with no new question; its "applied by" is unchanged');
foreach (glob($svUpDir . DIRECTORY_SEPARATOR . '*.php') as $svFile) {
    unlink($svFile);
}
rmdir($svUpDir);
$svServer->query("DELETE FROM `tblSchemaMigrations` WHERE `migrationKey` IN ('0098_it_add_only', '0099_it_changes_rows')");
$svServer->query('DROP TABLE IF EXISTS `tblItP7`');
svCheck('T', installCountDatabaseTables(getDB()) > 30, 'the setup page counts the tables of a database in use');
$svEmptyName = $svDbName . '_empty';
$svServer->query('CREATE DATABASE `' . $svEmptyName . '`');
$svEmpty = new \mysqli(svEnv('HOST'), svEnv('USER'), svEnv('PASS'), $svEmptyName, (int) svEnv('PORT'));
svCheck('T', installCountDatabaseTables($svEmpty) === 0 && installSiteCopyRefusal('alpha', installCountDatabaseTables($svEmpty)) === '', 'an empty database counts 0, so alpha\'s setup page may run there');
svCheck('T', str_contains(installSiteCopyRefusal('alpha', installCountDatabaseTables(getDB())), 'decision 0082'), 'alpha\'s setup page refuses the database in use');
$svEmpty->close();
$svServer->query('DROP DATABASE IF EXISTS `' . $svEmptyName . '`');

// ==============================================================================
// U. #210 P8: test accounts, testers and the test-site gate (decisions 0076-0078)
// ==============================================================================
echo PHP_EOL . 'U. #210 P8: test accounts, testers and the gate' . PHP_EOL;
siteCopyAccountsReady(true);
svCheck('U', siteCopyAccountsReady() && svCount($svServer, "SELECT COUNT(*) FROM `tblSchemaMigrations` WHERE `migrationKey` = '0043_test_accounts_and_testers'") === 1, 'upgrade 0043 is applied by the normal upgrade run');
svCheck('U', svCount($svServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `isTestAccount` <> 0 OR `testerSites` <> \'\'') === 0, 'nobody starts as a test account or a tester');
$svUserStmt = $svServer->prepare("INSERT INTO `tblUsers` (`email`, `emailVerifiedAt`, `passwordHash`, `displayName`, `status`, `roleID`) VALUES (?, '2026-11-01 09:00:00', 'x', 'IT member', 'active', 3)");
$svTestEmail = 'test-account@it.cuercode.invalid';
$svUserStmt->bind_param('s', $svTestEmail);
$svUserStmt->execute();
$svTestUser = (int) $svServer->insert_id;
$svRealEmail = 'real-member@it.cuercode.invalid';
$svUserStmt->bind_param('s', $svRealEmail);
$svUserStmt->execute();
$svRealUser = (int) $svServer->insert_id;
$svUserStmt->close();
siteCopyValuesPretend('alpha');
svCheck('U', !siteCopyAccountSetTestMarks($svAdmin, $svTestUser, true, ['alpha'], 'IT')['ok'] && svCount($svServer, 'SELECT COUNT(*) FROM `tblUsers` WHERE `isTestAccount` = 1') === 0, 'alpha cannot mark an account (live only)');
siteCopyValuesPretend('live');
$svMarked = siteCopyAccountSetTestMarks($svAdmin, $svTestUser, true, ['alpha', 'gamma'], 'IT tester');
svCheck('U', $svMarked['ok'] && (string) svRow($svServer, 'SELECT `testerSites` FROM `tblUsers` WHERE `userID` = ?', 'i', [$svTestUser])['testerSites'] === 'alpha', 'live marks a test account ticked for alpha (an unknown name is dropped)');
svCheck('U', svCount($svServer, "SELECT COUNT(*) FROM `tblAdminAuditLog` WHERE `action` = 'user.test_marks' AND `entityKey` = ?", 's', [(string) $svTestUser]) === 1, 'the change is in the admin change log');
$svTestFacts = siteCopyAccountFacts($svTestUser);
$svRealFacts = siteCopyAccountFacts($svRealUser);
$svAdminFacts = siteCopyAccountFacts($svAdminID);
svCheck('U', siteCopyTesterGateDecision('alpha', '/account/', $svTestFacts)['allow'] && !siteCopyTesterGateDecision('beta', '/account/', $svTestFacts)['allow'], 'the tester may open alpha but not beta');
svCheck('U', !siteCopyTesterGateDecision('alpha', '/account/', $svRealFacts)['allow'] && siteCopyTesterGateDecision('rc', '/admin/', $svAdminFacts)['allow'], 'an unticked member is refused; a Global Admin opens every test site');
svCheck('U', siteCopyMemberActionRefusal('alpha', $svTestUser) === '' && str_contains(siteCopyMemberActionRefusal('alpha', $svRealUser), 'decision 0078') && siteCopyMemberActionRefusal('live', $svRealUser) === '', 'alpha acts on the test account only; live on anyone');
svCheck('U', siteCopyAccountDeletionRefusal($svTestUser, 'beta') === '' && str_contains(siteCopyAccountDeletionRefusal($svRealUser, 'beta'), 'decision 0076'), 'a test site may delete only the test account');
siteCopyValuesPretend('alpha');
$svErase = eraseUserAccount($svRealUser, 'irrelevant', true);
siteCopyValuesPretend('live');
svCheck('U', $svErase['errorCode'] === 'TEST_SITE_REAL_ACCOUNT' && (string) svRow($svServer, 'SELECT `status` FROM `tblUsers` WHERE `userID` = ?', 'i', [$svRealUser])['status'] === 'active', 'deleting a real account from alpha is refused and nothing changes');
$svKeyRaw = 'cuercode_' . str_repeat('c', 40);
$svKeyStmt = $svServer->prepare("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, `isActive`) VALUES (?, 'cqr_u', 'IT U key', ?, '[]', 1, 1, 1)");
$svKeyHash = hashAPIKey($svKeyRaw);
$svKeyStmt->bind_param('si', $svKeyHash, $svTestUser);
$svKeyStmt->execute();
$svKeyStmt->close();
svCheck('U', siteCopyApiKeyOwner($svKeyRaw) === $svTestUser && siteCopyApiKeyOwner('cuercode_' . str_repeat('d', 40)) === null, 'an API key is traced to its owner for the gate (an unknown key to nobody)');

// ==============================================================================
// V. #210 P8: the test sites' share of the daily link checks (decision 0088),
//    and abuse reports on a test site (decision 0078)
// ==============================================================================
echo PHP_EOL . 'V. #210 P8: the test sites\' share of the link checks, and reports' . PHP_EOL;
svCheck('V', linkCheckUpgrade0044Ready(true) && svCount($svServer, "SELECT COUNT(*) FROM `tblSchemaMigrations` WHERE `migrationKey` = '0044_link_check_test_sites_share'") === 1, 'upgrade 0044 is applied by the normal upgrade run');
siteCopyValuesPretend('live');
svCheck('V', adminSaveSetting(['key' => 'link_check_cap_per_day'], '100', $svAdmin)['outcome'] === 'saved' && adminSaveSetting(['key' => 'link_check_queue_reserve_percent'], '0', $svAdmin)['outcome'] === 'saved', 'live sets 100 checks a day, no room kept for the queue');
$svLc = linkCheckSettings();
svCheck('V', $svLc['testSitesSharePercent'] === 10 && $svLc['testSitesLimit'] === 10 && $svLc['directLimit'] === 50, 'the test sites\' share starts at 10% (10 of 100); new links may use 50');
siteCopyValuesPretend('alpha');
svCheck('V', adminSaveSetting(['key' => 'link_check_test_sites_share_percent'], '40', $svAdmin)['outcome'] === 'refused', 'alpha cannot change the test sites\' share (shared, live only)');
$svServer->query('DELETE FROM `tblLinkCheckUsage`');
$svAlphaDays = [];
for ($svI = 0; $svI < 12; $svI++) {
    $svAlphaDays[] = linkCheckBudget('reserve', 'create', '', $svLc);
}
siteCopyValuesPretend('beta');
$svBetaDay = linkCheckBudget('reserve', 'create', '', $svLc);
$svBetaRecheck = linkCheckBudget('reserve', 'recheck', '', $svLc);
$svUsage = svRow($svServer, 'SELECT `newChecks`, `recheckChecks`, `testChecks` FROM `tblLinkCheckUsage` WHERE `usageDate` = UTC_DATE()');
svCheck('V', count(array_filter($svAlphaDays)) === 10 && $svBetaDay === '' && $svBetaRecheck === '' && (int) $svUsage['testChecks'] === 10 && (int) $svUsage['newChecks'] === 10, 'alpha gets 10 checks and then waits; beta, sharing the group, gets none (new or re-check); counted once in the day\'s total');
siteCopyValuesPretend('live');
$svLiveDays = [];
for ($svI = 0; $svI < 41; $svI++) {
    $svLiveDays[] = linkCheckBudget('reserve', 'create', '', $svLc);
}
$svLiveRecheck = linkCheckBudget('reserve', 'recheck', '', $svLc);
svCheck('V', count(array_filter($svLiveDays)) === 40 && $svLiveRecheck !== '', 'live uses the rest of the new-link share (40) and its re-check share as before; the test sites never had more than their 10');
siteCopyValuesPretend('alpha');
linkCheckBudget('release', 'create', (string) $svAlphaDays[0], $svLc);
$svUsage = svRow($svServer, 'SELECT `newChecks`, `testChecks` FROM `tblLinkCheckUsage` WHERE `usageDate` = UTC_DATE()');
svCheck('V', (int) $svUsage['testChecks'] === 9 && (int) $svUsage['newChecks'] === 49, 'a check alpha gives back returns to the group and the day');
$svMemberDay = linkCheckBudget('reserve', 'create', '', $svLc, $svTestUser);
$svMemberAgain = linkCheckBudget('reserve', 'create', '', $svLc, $svTestUser);
$svMemberUsed = svRow($svServer, 'SELECT `checks` FROM `tblLinkCheckMemberUsage` WHERE `userID` = ? AND `usageDate` = UTC_DATE()', 'i', [$svTestUser]);
svCheck('V', $svMemberDay !== '' && $svMemberAgain === '' && (int) $svMemberUsed['checks'] === 1, 'a member on alpha: one check from the group\'s last place; the next waits and the member\'s own count is given back (allowances unchanged)');
$svServer->query('ALTER TABLE `tblLinkCheckUsage` DROP COLUMN `testChecks`');
linkCheckUpgrade0044Ready(true);
$svBefore0044 = linkCheckBudget('reserve', 'recheck', '', $svLc);
siteCopyValuesPretend('live');
$svLiveBefore0044 = linkCheckBudget('reserve', 'recheck', '', $svLc);
$svServer->query('ALTER TABLE `tblLinkCheckUsage` ADD COLUMN `testChecks` INT UNSIGNED NOT NULL DEFAULT 0');
svCheck('V', $svBefore0044 === '' && $svLiveBefore0044 !== '' && linkCheckUpgrade0044Ready(true), 'before upgrade 0044 a test site makes no check (live is unchanged)');

// 📣 Reports on a test site: about a test account's code, or a code made on
//    that test site; never about a real member's live code.
$svCodeStmt = $svServer->prepare("INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`, `siteCopy`) VALUES (?, ?, 'active', ?, 'https://example.com/v', 1, ?)");
foreach ([['0c1d2e3f-0000-4000-8000-0000000000f1', 'SvTest1', $svTestUser, 'live'], ['0c1d2e3f-0000-4000-8000-0000000000f2', 'SvReal1', $svRealUser, 'live'], ['0c1d2e3f-0000-4000-8000-0000000000f3', 'SvAlph1', $svRealUser, 'alpha']] as $svCode) {
    $svCodeStmt->bind_param('ssis', $svCode[0], $svCode[1], $svCode[2], $svCode[3]);
    $svCodeStmt->execute();
}
$svCodeStmt->close();
$svReport = static function (string $svShort): array {
    static $svIp = 10;
    $svIp++;
    return abuseReportSubmit(['code' => $svShort, 'category' => 'other', 'details' => 'IT V', 'email' => ''], ['ip' => '198.51.100.' . $svIp, 'counted' => false]);
};
siteCopyValuesPretend('alpha');
$svOnTest = $svReport('SvTest1');
$svOnReal = $svReport('SvReal1');
$svOnAlpha = $svReport('SvAlph1');
$svOnNone = $svReport('SvNone1');
svCheck('V', abuseReportCopyRefusal('SvTest1') === '' && $svOnTest['stored'] && (string) svRow($svServer, 'SELECT `siteCopy` FROM `tblAbuseReports` WHERE `reportID` = ?', 'i', [$svOnTest['reportID']])['siteCopy'] === 'alpha', 'a tester on alpha reports a test account\'s code: stored, tagged alpha');
svCheck('V', $svOnAlpha['stored'] && abuseReportCopyRefusal('SvAlph1') === '', '...and a code made on alpha itself (round 28 L2)');
svCheck('V', !$svOnReal['stored'] && str_contains(abuseReportCopyRefusal('SvReal1'), 'decision 0078') && !$svOnNone['stored'] && abuseReportCopyRefusal('SvNone1') !== '', 'a real member\'s live code, or a code that does not exist, is not reported from alpha (the page says why)');
siteCopyValuesPretend('beta');
svCheck('V', abuseReportCopyRefusal('SvAlph1') !== '', 'beta cannot report a code alpha made for a real member');
siteCopyValuesPretend('live');
$svOnLive = $svReport('SvReal1');
svCheck('V', $svOnLive['stored'] && abuseReportCopyRefusal('SvReal1') === '' && abuseReportCopyRefusal('SvNone1') === '', 'live: reports as before');

// ==============================================================================
// 🏁 Clean up and report
// ==============================================================================
siteCopyValuesPretend(null);
$svServer->query('DROP DATABASE IF EXISTS `' . $svDbName . '`');
$svServer->close();

echo PHP_EOL . 'Summary (' . $svCheckCount . ' checks):' . PHP_EOL;
$svAllPassed = true;
foreach ($svChecks as $svScenario => $svPassed) {
    if ($svPassed) {
        echo '  PASS ' . $svScenario . PHP_EOL;
    } else {
        echo '  FAIL ' . $svScenario . PHP_EOL;
        $svAllPassed = false;
    }
}
echo '  NOT RUN: a real browser; a real Go2My.Link, Microsoft or PayPal call; a real server folder named alpha (the identity comes from CUERCODE_DEV_SITE_COPY here)' . PHP_EOL;

if ($svAllPassed) {
    exit(0);
}
exit(1);
