<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - A real test database for the scripts about links
 * ==============================================================================
 *
 * Path: tests/lib/link_database.php
 *
 * What link_address_real_mysql.php and web_links_real_mysql.php share: the
 * guard, a fresh database with every upgrade (or all but the newest ones), the
 * site's start-up, content keys, accounts, settings, and the printing of
 * checks. The pretend outside services are in link_services_in_process.php.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'link_services_in_process.php';

$GLOBALS['ldChecks'] = 0;
$GLOBALS['ldFailed'] = 0;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $ldKey
 * @return string
 */
function ldEnv(string $ldKey): string
{
    $ldValue = getenv('CUERCODE_IT_DB_' . $ldKey);
    if ($ldValue === false) {
        return '';
    }
    return $ldValue;
}

/**
 * 🏷️ The full name of this script's database, or stop with exit 2.
 *
 * @param string $ldSuffix
 * @return string
 */
function ldName(string $ldSuffix): string
{
    if (preg_match('/^cuercode_it_[a-z0-9_]+$/', ldEnv('NAME')) !== 1 || ldEnv('HOST') === '' || ldEnv('USER') === '') {
        fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
        exit(2);
    }
    return ldEnv('NAME') . '_' . $ldSuffix;
}

/**
 * 🔌 A connection of its own (no database chosen).
 *
 * @return \mysqli
 */
function ldConnect(): \mysqli
{
    $ldPort = ldEnv('PORT');
    if ($ldPort === '') {
        $ldPort = '3306';
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return new \mysqli(ldEnv('HOST'), ldEnv('USER'), ldEnv('PASS'), '', (int) $ldPort);
}

/**
 * 🚀 Start the site against this database (which must exist).
 *
 * @param string                $ldName
 * @param string                $ldEncryptionKey
 * @param array<string, string> $ldContentKeys
 * @return void
 */
function ldStartSite(string $ldName, string $ldEncryptionKey, array $ldContentKeys): void
{
    $ldPort = ldEnv('PORT');
    if ($ldPort === '') {
        $ldPort = '3306';
    }
    define('DB_HOST', ldEnv('HOST'));
    define('DB_PORT', (int) $ldPort);
    define('DB_USER', ldEnv('USER'));
    define('DB_PASS', ldEnv('PASS'));
    define('DB_NAME', $ldName);
    define('ENCRYPTION_KEY', $ldEncryptionKey);
    define('CUERCODE_CONTENT_KEYS', $ldContentKeys);
    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    restore_error_handler();
    restore_exception_handler();
}

/**
 * 🧱 A new, empty database with the starting tables and rows.
 *
 * @param string $ldName
 * @return void
 */
function ldCreate(string $ldName): void
{
    $ldDb = ldConnect();
    $ldDb->query('DROP DATABASE IF EXISTS `' . $ldName . '`');
    $ldDb->query('CREATE DATABASE `' . $ldName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $ldDb->select_db($ldName);
    $ldDb->query("SET time_zone = '+00:00'");
    $ldSql = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR;
    foreach (['install.sql', 'seed_data.sql'] as $ldFile) {
        $ldDb->multi_query((string) file_get_contents($ldSql . $ldFile));
        do {
            $ldStored = $ldDb->store_result();
            if ($ldStored instanceof \mysqli_result) {
                $ldStored->free();
            }
        } while ($ldDb->more_results() && $ldDb->next_result());
    }
    $ldDb->close();
}

/**
 * ⬆️ Apply the upgrades: all of them, or only those before the given one (to
 *    see that the site still works before it is applied).
 *
 * @param string $ldBefore File name of the first one to leave out ('' = none)
 * @return string 'ok' or what went wrong
 */
function ldUpgrade(string $ldBefore = ''): string
{
    require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
    $ldFolder = migrationDefaultDirectory();
    $ldCopy   = '';
    if ($ldBefore !== '') {
        $ldCopy = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_it_upgrades_' . bin2hex(random_bytes(6));
        mkdir($ldCopy, 0700);
        foreach ((array) glob($ldFolder . DIRECTORY_SEPARATOR . '*.php') as $ldFile) {
            if (strcmp(basename((string) $ldFile), $ldBefore) < 0) {
                copy((string) $ldFile, $ldCopy . DIRECTORY_SEPARATOR . basename((string) $ldFile));
            }
        }
        $ldFolder = $ldCopy;
    }
    $ldResult = migrationRun(getDB(), 'apply', 'test', $ldFolder, migrationDefaultInstallSqlPath());
    if ($ldCopy !== '') {
        foreach ((array) glob($ldCopy . DIRECTORY_SEPARATOR . '*.php') as $ldFile) {
            unlink((string) $ldFile);
        }
        rmdir($ldCopy);
    }
    if ($ldResult['status'] === 'ok') {
        return 'ok';
    }
    return (string) json_encode($ldResult);
}

/**
 * 📝 Record one check and print it.
 *
 * @param bool   $ldPassed
 * @param string $ldWhat
 * @return void
 */
function ldCheck(bool $ldPassed, string $ldWhat): void
{
    $GLOBALS['ldChecks']++;
    if ($ldPassed) {
        echo '    ok   ' . $ldWhat . PHP_EOL;
        return;
    }
    $GLOBALS['ldFailed']++;
    echo '    FAIL ' . $ldWhat . PHP_EOL;
}

/**
 * 📖 Rows from the test database, exactly as stored.
 *
 * @param string            $ldSql
 * @param string            $ldTypes
 * @param array<int, mixed> $ldValues
 * @return array<int, array<string, mixed>>
 */
function ldRows(string $ldSql, string $ldTypes = '', array $ldValues = []): array
{
    $ldStmt = dbQuery($ldSql, $ldTypes, $ldValues);
    $ldRows = $ldStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $ldStmt->close();
    return $ldRows;
}

/**
 * 🔢 The first value of the first row.
 *
 * @param string            $ldSql
 * @param string            $ldTypes
 * @param array<int, mixed> $ldValues
 * @return mixed
 */
function ldValue(string $ldSql, string $ldTypes = '', array $ldValues = []): mixed
{
    $ldRows = ldRows($ldSql, $ldTypes, $ldValues);
    if ($ldRows === []) {
        return null;
    }
    return array_values($ldRows[0])[0];
}

/**
 * 🗄️ Run a statement.
 *
 * @param string            $ldSql
 * @param string            $ldTypes
 * @param array<int, mixed> $ldValues
 * @return void
 */
function ldRun(string $ldSql, string $ldTypes = '', array $ldValues = []): void
{
    $ldStmt = dbQuery($ldSql, $ldTypes, $ldValues);
    $ldStmt->close();
}

/**
 * ⚙️ Save a setting (made if missing) and forget the remembered ones.
 *
 * @param string $ldKey
 * @param string $ldValue
 * @return void
 */
function ldSetting(string $ldKey, string $ldValue): void
{
    ldRun("INSERT INTO `tblSettings` (`settingGroup`, `settingKey`, `settingValue`, `settingType`, `isSensitive`, `isEditable`, `description`) VALUES ('test', ?, ?, 'string', 0, 1, 'integration test') ON DUPLICATE KEY UPDATE `settingValue` = ?", 'sss', [$ldKey, $ldValue, $ldValue]);
    clearConfigCache();
}

/**
 * 👤 A new, confirmed account with room for editable codes.
 *
 * @param string $ldWho
 * @param int    $ldRole 1 = Global Admin
 * @return int
 */
function ldUser(string $ldWho, int $ldRole = 3): int
{
    $ldEmail = 'ld-' . $ldWho . '@ld.cuercode.invalid';
    ldRun(
        "INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, 'active', '2026-11-01 09:00:00', ?, ?)",
        'ssis',
        [$ldEmail, password_hash('Ld-pass-' . $ldWho, PASSWORD_DEFAULT), $ldRole, 'LD ' . $ldWho]
    );
    $ldId = (int) ldValue('SELECT `userID` FROM `tblUsers` WHERE `email` = ?', 's', [$ldEmail]);
    ldRun("INSERT INTO `tblUserLimitOverrides` (`userID`, `limitKey`, `limitValue`, `reason`) VALUES (?, 'dynamic_codes', 50, 'integration test')", 'i', [$ldId]);
    featuresCacheStore('clear', 'limit_override:' . $ldId . ':dynamic_codes');
    return $ldId;
}

/**
 * 🔎 The tables (and columns) that hold this text anywhere.
 *
 * @param string $ldText
 * @return array<int, string>
 */
function ldWhere(string $ldText): array
{
    $ldFound = [];
    foreach (ldRows('SELECT `TABLE_NAME` AS `t`, `COLUMN_NAME` AS `c` FROM `INFORMATION_SCHEMA`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `DATA_TYPE` IN (\'char\', \'varchar\', \'tinytext\', \'text\', \'mediumtext\', \'longtext\', \'json\')') as $ldColumn) {
        $ldCount = (int) ldValue('SELECT COUNT(*) FROM `' . $ldColumn['t'] . '` WHERE CAST(`' . $ldColumn['c'] . '` AS CHAR) LIKE ?', 's', ['%' . addcslashes($ldText, '\\%_') . '%']);
        if ($ldCount > 0) {
            $ldFound[] = $ldColumn['t'] . '.' . $ldColumn['c'];
        }
    }
    sort($ldFound);
    return $ldFound;
}

/**
 * 🏁 Drop the database, print the result and stop.
 *
 * @param string $ldName
 * @return never
 */
function ldFinish(string $ldName): never
{
    $ldDb = ldConnect();
    $ldDb->query('DROP DATABASE IF EXISTS `' . $ldName . '`');
    $ldDb->close();
    echo PHP_EOL . $GLOBALS['ldChecks'] . ' checks. ';
    if ($GLOBALS['ldFailed'] === 0) {
        echo 'All checks passed.' . PHP_EOL;
        exit(0);
    }
    echo $GLOBALS['ldFailed'] . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
