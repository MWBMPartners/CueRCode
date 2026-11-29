<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: deleting an account with upgrades missing (#190 Low 1)
 * ==============================================================================
 *
 * Path: tests/integration/account_erasure_upgrades_real_mysql.php
 *
 * The round-eleven review found that deleting an account was refused for
 * EVERY member until upgrade 0007 was applied (the count of dynamic codes
 * read a column that 0007 adds). This proves, against a real MySQL or
 * MariaDB server, that a member can delete their account on a database with
 * any of these sets of upgrades applied:
 *
 *   - none at all, then 0001 only, 0001-0002, ... up to every upgrade (each
 *     "prefix" - the order upgrades are really applied in);
 *   - every upgrade but one, for each upgrade in turn - when the others still
 *     apply without it (an upgrade that needs an earlier one is reported as
 *     "not a set the site can be in", and skipped).
 *
 * In each set, on a fresh database (install.sql, seed_data.sql, then only
 * those upgrades):
 *   1. a member with NO dynamic codes deletes their account: it works, the
 *      account is anonymised and marked deleted;
 *   2. when 0007 is in the set, a member WITH a dynamic code: with 0011 too,
 *      it works and the code records the deletion; without 0011 it is refused
 *      with 503 UPGRADE_WAITING and nothing is changed (by design: the choice
 *      of what happens to the codes needs 0011's columns).
 *
 * Each set runs in a child process of this script (the site's start-up reads
 * the database name once per process). Nothing is sent anywhere.
 *
 * ⚠️ SAFETY: it creates and DROPS whole databases. It refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_"; every database it
 *    makes is that name plus a short suffix. Connection details come only
 *    from CUERCODE_IT_DB_* environment variables.
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_erasure_upgrades CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/account_erasure_upgrades_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (round-eleven review, Low 1, #190)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$aeuSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$aeuMigrationsDir = $aeuSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations';

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $aeuKey
 * @return string
 */
function aeuEnv(string $aeuKey): string
{
    $aeuValue = getenv('CUERCODE_IT_DB_' . $aeuKey);
    if ($aeuValue === false) {
        return '';
    }
    return $aeuValue;
}

/**
 * 🔢 The port to use (3306 when unset).
 *
 * @return int
 */
function aeuPort(): int
{
    $aeuPort = aeuEnv('PORT');
    if ($aeuPort === '') {
        return 3306;
    }
    return (int) $aeuPort;
}

$aeuArguments = array_slice($argv, 1);

// ==============================================================================
// 👶 CHILD: one set of upgrades on one database
// php <this file> --child <db> <comma-separated upgrade keys, or "-" for none>
// ==============================================================================
if (isset($aeuArguments[0]) && $aeuArguments[0] === '--child') {
    if (!isset($aeuArguments[1], $aeuArguments[2]) || preg_match('/^cuercode_it_[a-z0-9_]+$/', $aeuArguments[1]) !== 1 || preg_match('/^(-|[0-9a-z_]+(,[0-9a-z_]+)*)$/', $aeuArguments[2]) !== 1) {
        exit(9);
    }
    define('DB_HOST', aeuEnv('HOST'));
    define('DB_PORT', aeuPort());
    define('DB_USER', aeuEnv('USER'));
    define('DB_PASS', aeuEnv('PASS'));
    define('DB_NAME', $aeuArguments[1]);
    define('ENCRYPTION_KEY', bin2hex(random_bytes(16)));
    require_once $aeuSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    require_once $aeuSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_migrations.php';
    require_once $aeuSiteRoot . '_functions' . DIRECTORY_SEPARATOR . 'fn_api_account.php';
    restore_error_handler();
    restore_exception_handler();
    ini_set('display_errors', 'stderr');

    $aeuAnswer = ['upgrades' => 'ok', 'plain' => null, 'withCode' => null];

    // 🗂️ Only the chosen upgrade files, in a private folder of their own.
    $aeuKeys = [];
    if ($aeuArguments[2] !== '-') {
        $aeuKeys = explode(',', $aeuArguments[2]);
    }
    $aeuDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_aeu_' . bin2hex(random_bytes(6));
    mkdir($aeuDir, 0700);
    foreach ($aeuKeys as $aeuKey) {
        copy($aeuMigrationsDir . DIRECTORY_SEPARATOR . $aeuKey . '.php', $aeuDir . DIRECTORY_SEPARATOR . $aeuKey . '.php');
    }
    try {
        $aeuRun = migrationRun(getDB(), 'apply', 'test', $aeuDir, migrationDefaultInstallSqlPath());
        if ($aeuRun['status'] !== 'ok') {
            $aeuAnswer['upgrades'] = (string) $aeuRun['status'];
        }
    } catch (\Throwable $aeuError) {
        $aeuAnswer['upgrades'] = 'crashed: ' . get_class($aeuError);
    }
    foreach ($aeuKeys as $aeuKey) {
        @unlink($aeuDir . DIRECTORY_SEPARATOR . $aeuKey . '.php');
    }
    @rmdir($aeuDir);

    /**
     * 👤 A new member; returns their number.
     *
     * @param string $aeuName
     * @return int
     */
    $aeuUser = static function (string $aeuName): int {
        $aeuEmail = 'aeu-' . $aeuName . '@aeu.cuercode.invalid';
        $aeuStmt  = dbQuery(
            "INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`, `roleID`, `displayName`) VALUES (?, ?, 'active', '2026-11-01 09:00:00', 3, ?)",
            'sss',
            [$aeuEmail, password_hash('Aeu-pass-' . $aeuName, PASSWORD_DEFAULT), 'AEU ' . $aeuName]
        );
        $aeuId = (int) $aeuStmt->insert_id;
        $aeuStmt->close();
        return $aeuId;
    };

    /**
     * 🔎 One member's status and email after the attempt.
     *
     * @param int $aeuId
     * @return array<string, mixed>
     */
    $aeuAccount = static function (int $aeuId): array {
        $aeuStmt = dbQuery('SELECT `status`, `email` FROM `tblUsers` WHERE `userID` = ?', 'i', [$aeuId]);
        $aeuRow  = $aeuStmt->get_result()->fetch_assoc();
        $aeuStmt->close();
        return $aeuRow;
    };

    if ($aeuAnswer['upgrades'] === 'ok') {
        // 1️⃣ A member with no dynamic codes.
        $aeuPlain = $aeuUser('plain');
        $aeuOut   = eraseUserAccount($aeuPlain, 'Aeu-pass-plain', true, 'switch_off');
        $aeuNow   = $aeuAccount($aeuPlain);
        $aeuAnswer['plain'] = [
            'success'   => $aeuOut['success'],
            'errorCode' => $aeuOut['errorCode'],
            'status'    => $aeuNow['status'],
            'erasedOk'  => ($aeuNow['email'] === 'deleted-' . $aeuPlain . '@deleted.invalid'),
        ];

        // 2️⃣ With 0007: a member with one working dynamic code.
        if (in_array('0007_dynamic_qr_go2mylink', $aeuKeys, true)) {
            $aeuOwner = $aeuUser('owner');
            $aeuCode  = dbQuery(
                "INSERT INTO `tblQRRedirects` (`redirectUUID`, `shortCode`, `syncState`, `ownerUserID`, `destinationURL`, `isActive`) VALUES (?, 'Aeu1234', 'active', ?, 'https://example.com/aeu', 1)",
                'si',
                [strtolower(generateUUIDv4ForTest()), $aeuOwner]
            );
            $aeuCodeId = (int) $aeuCode->insert_id;
            $aeuCode->close();
            $aeuOut  = eraseUserAccount($aeuOwner, 'Aeu-pass-owner', true, 'keep_forever');
            $aeuNow  = $aeuAccount($aeuOwner);
            $aeuMark = null;
            if (dynamicQrUpgrade0011Ready(true)) {
                $aeuMarkStmt = dbQuery('SELECT `ownerErasedAt` FROM `tblQRRedirects` WHERE `redirectID` = ?', 'i', [$aeuCodeId]);
                $aeuMark     = $aeuMarkStmt->get_result()->fetch_assoc()['ownerErasedAt'];
                $aeuMarkStmt->close();
            }
            $aeuAnswer['withCode'] = [
                'success'   => $aeuOut['success'],
                'errorCode' => $aeuOut['errorCode'],
                'status'    => $aeuNow['status'],
                'marked'    => ($aeuMark !== null),
                'has0011'   => in_array('0011_account_deletion_dynamic_codes', $aeuKeys, true),
            ];
        }
    }

    echo '@@RESULT@@' . json_encode($aeuAnswer) . PHP_EOL;
    exit(0);
}

/**
 * 🆔 A random UUID v4 for a test row (the site's own generator is only
 *    loaded with the drawing engine).
 *
 * @return string
 */
function generateUUIDv4ForTest(): string
{
    $aeuBytes    = random_bytes(16);
    $aeuBytes[6] = chr((ord($aeuBytes[6]) & 0x0f) | 0x40);
    $aeuBytes[8] = chr((ord($aeuBytes[8]) & 0x3f) | 0x80);
    $aeuHex      = bin2hex($aeuBytes);
    return substr($aeuHex, 0, 8) . '-' . substr($aeuHex, 8, 4) . '-' . substr($aeuHex, 12, 4) . '-' . substr($aeuHex, 16, 4) . '-' . substr($aeuHex, 20);
}

// ==============================================================================
// 🛡️ Safety
// ==============================================================================
$aeuDbName = aeuEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $aeuDbName) !== 1 || strlen($aeuDbName) > 56) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" and be at most 56 characters (this script creates and drops whole databases).' . PHP_EOL);
    exit(2);
}
if (aeuEnv('HOST') === '' || aeuEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$aeuServer   = null;
$aeuDeadline = microtime(true) + 120;
$aeuLastErr  = '';
while ($aeuServer === null && microtime(true) < $aeuDeadline) {
    try {
        $aeuServer = new \mysqli(aeuEnv('HOST'), aeuEnv('USER'), aeuEnv('PASS'), '', aeuPort());
    } catch (\Throwable $aeuError) {
        $aeuLastErr = $aeuError->getMessage();
        usleep(500000);
    }
}
if ($aeuServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $aeuLastErr . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $aeuServer->server_info . PHP_EOL;

// ==============================================================================
// 🧰 The sets of upgrades to try
// ==============================================================================
$aeuAll = [];
foreach ((array) glob($aeuMigrationsDir . DIRECTORY_SEPARATOR . '[0-9][0-9][0-9][0-9]_*.php') as $aeuFile) {
    $aeuAll[] = basename((string) $aeuFile, '.php');
}
sort($aeuAll, SORT_STRING);

$aeuSets = [];
for ($aeuCount = 0; $aeuCount <= count($aeuAll); $aeuCount++) {
    $aeuSets['first ' . $aeuCount] = array_slice($aeuAll, 0, $aeuCount);
}
foreach ($aeuAll as $aeuSkip) {
    $aeuSets['all but ' . substr($aeuSkip, 0, 4)] = array_values(array_diff($aeuAll, [$aeuSkip]));
}

$GLOBALS['aeuChecks']   = 0;
$GLOBALS['aeuFailures'] = 0;

/**
 * ✅ One check.
 *
 * @param bool   $aeuPassed
 * @param string $aeuWhat
 * @return void
 */
function aeuCheck(bool $aeuPassed, string $aeuWhat): void
{
    $GLOBALS['aeuChecks']++;
    if (!$aeuPassed) {
        $GLOBALS['aeuFailures']++;
        echo '    FAIL ' . $aeuWhat . PHP_EOL;
        return;
    }
    echo '    ok   ' . $aeuWhat . PHP_EOL;
}

$aeuInstall = (string) file_get_contents($aeuSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'install.sql');
$aeuSeed    = (string) file_get_contents($aeuSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'seed_data.sql');
$aeuSkipped = 0;
$aeuIndex   = 0;

echo PHP_EOL . 'Deleting an account with only some upgrades applied (' . count($aeuSets) . ' sets of ' . count($aeuAll) . ' upgrades)' . PHP_EOL;
foreach ($aeuSets as $aeuLabel => $aeuKeys) {
    $aeuIndex++;
    $aeuDb = $aeuDbName . '_' . sprintf('%02d', $aeuIndex);

    // 🗄️ A fresh database: install.sql and seed_data.sql only.
    $aeuServer->query('DROP DATABASE IF EXISTS `' . $aeuDb . '`');
    $aeuServer->query('CREATE DATABASE `' . $aeuDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $aeuServer->select_db($aeuDb);
    foreach ([$aeuInstall, $aeuSeed] as $aeuSql) {
        $aeuServer->multi_query($aeuSql);
        do {
            $aeuStored = $aeuServer->store_result();
            if ($aeuStored instanceof \mysqli_result) {
                $aeuStored->free();
            }
        } while ($aeuServer->more_results() && $aeuServer->next_result());
    }

    $aeuKeyList = '-';
    if ($aeuKeys !== []) {
        $aeuKeyList = implode(',', $aeuKeys);
    }
    $aeuPipes = [];
    $aeuProc  = proc_open([PHP_BINARY, __FILE__, '--child', $aeuDb, $aeuKeyList], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $aeuPipes, null, getenv());
    fclose($aeuPipes[0]);
    $aeuOut = (string) stream_get_contents($aeuPipes[1]);
    $aeuErr = (string) stream_get_contents($aeuPipes[2]);
    fclose($aeuPipes[1]);
    fclose($aeuPipes[2]);
    proc_close($aeuProc);
    $aeuServer->query('DROP DATABASE IF EXISTS `' . $aeuDb . '`');

    $aeuMarker = strrpos($aeuOut, '@@RESULT@@');
    if ($aeuMarker === false) {
        aeuCheck(false, $aeuLabel . ': the child crashed: ' . substr(trim($aeuErr . ' ' . $aeuOut), 0, 400));
        continue;
    }
    $aeuResult = json_decode(trim(substr($aeuOut, $aeuMarker + 10)), true);
    if ($aeuResult['upgrades'] !== 'ok') {
        // 🧩 The others need the missing one: the site can never be in this state.
        $aeuSkipped++;
        echo '    --   ' . $aeuLabel . ': not a set the site can be in (the upgrades stop: ' . $aeuResult['upgrades'] . ')' . PHP_EOL;
        continue;
    }
    $aeuPlain = $aeuResult['plain'];
    aeuCheck($aeuPlain['success'] === true && $aeuPlain['status'] === 'deleted' && $aeuPlain['erasedOk'] === true, $aeuLabel . ': a member with no dynamic codes deletes their account (' . json_encode($aeuPlain['errorCode']) . ')');
    if ($aeuResult['withCode'] !== null) {
        $aeuWith = $aeuResult['withCode'];
        if ($aeuWith['has0011'] === true) {
            aeuCheck($aeuWith['success'] === true && $aeuWith['status'] === 'deleted' && $aeuWith['marked'] === true, $aeuLabel . ': a member with a dynamic code deletes their account; the code records it');
        } else {
            aeuCheck($aeuWith['success'] === false && $aeuWith['errorCode'] === 'UPGRADE_WAITING' && $aeuWith['status'] === 'active', $aeuLabel . ': a member with a dynamic code is asked to wait for upgrade 0011 (503 UPGRADE_WAITING), nothing changed');
        }
    }
}
$aeuServer->close();

aeuCheck($aeuSkipped < count($aeuSets), 'at least one set ran (' . (count($aeuSets) - $aeuSkipped) . ' ran, ' . $aeuSkipped . ' cannot happen)');

echo PHP_EOL . $GLOBALS['aeuChecks'] . ' checks. ';
if ($GLOBALS['aeuFailures'] === 0) {
    echo 'ALL CHECKS PASSED' . PHP_EOL;
    exit(0);
}
echo $GLOBALS['aeuFailures'] . ' CHECK(S) FAILED' . PHP_EOL;
exit(1);
