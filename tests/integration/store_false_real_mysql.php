<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: "store": false keeps nothing
 * ==============================================================================
 *
 * Path: tests/integration/store_false_real_mysql.php
 *
 * Retention plan, stage 1. Over real HTTP (PHP's built-in server,
 * human_check_http_router.php) against a real MySQL or MariaDB server, each
 * request carries a phrase found nowhere else:
 *   - /generate and /barcode with "store": false, and /bulk-generate (ZIP and
 *     label sheet) however it is asked, add no row to tblQRCodes, add no
 *     picture file, leave the phrase in no table, and log no code id;
 *   - leaving "store" out (the control) does keep the row, file and phrase,
 *     so the search itself is known to work;
 *   - a wrong "store" and a dynamic code with false are refused;
 *   - a request that FAILS leaves what was sent in no table either (the
 *     caller still gets the full message), and a list where text belongs is
 *     refused with 400.
 * The picture files it makes are removed.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_store CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/store_false_real_mysql.php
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

$sfSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function sfEnv(string $sfKey): string
{
    $sfValue = getenv('CUERCODE_IT_DB_' . $sfKey);
    if ($sfValue === false) {
        return '';
    }
    return $sfValue;
}

$sfBase = sfEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $sfBase) !== 1 || sfEnv('HOST') === '' || sfEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$sfDbName = $sfBase . '_store';
$sfPort   = sfEnv('PORT');
if ($sfPort === '') {
    $sfPort = '3306';
}
$sfKeyText = bin2hex(random_bytes(16));
define('DB_HOST', sfEnv('HOST'));
define('DB_PORT', (int) $sfPort);
define('DB_USER', sfEnv('USER'));
define('DB_PASS', sfEnv('PASS'));
define('DB_NAME', $sfDbName);
define('ENCRYPTION_KEY', $sfKeyText);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$sfDb = new mysqli(sfEnv('HOST'), sfEnv('USER'), sfEnv('PASS'), '', (int) $sfPort);
$sfDb->query('DROP DATABASE IF EXISTS `' . $sfDbName . '`');
$sfDb->query('CREATE DATABASE `' . $sfDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$sfDb->select_db($sfDbName);
$sfDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $sfSqlFile) {
    $sfDb->multi_query((string) file_get_contents($sfSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $sfSqlFile));
    do {
        $sfStored = $sfDb->store_result();
        if ($sfStored instanceof mysqli_result) {
            $sfStored->free();
        }
    } while ($sfDb->more_results() && $sfDb->next_result());
}

require_once $sfSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';

// 🧱 install.sql is the starting point; the upgrades add the newer columns.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
$sfUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
// 🔑 #236: a key follows its account's plan, so give the Free plan room for the calls below.
$sfDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 500, '$.api_rate_limit_per_day', 5000) WHERE `planKey` = 'free'");
if (($sfUpgrade['status'] ?? '') !== 'ok') {
    fwrite(STDERR, 'The database upgrades did not apply: ' . json_encode($sfUpgrade) . PHP_EOL);
    exit(1);
}

$sfFailed = 0;

/**
 * 📝 Record one check and print it.
 */
function sfCheck(bool $sfPassed, string $sfWhat): void
{
    if ($sfPassed) {
        echo '    ok   ' . $sfWhat . PHP_EOL;
    } else {
        $GLOBALS['sfFailed']++;
        echo '    FAIL ' . $sfWhat . PHP_EOL;
    }
}

/**
 * 🔤 One row from the test database.
 *
 * @return array<string, mixed>
 */
function sfRow(mysqli $sfDb, string $sfSql): array
{
    $sfRow = $sfDb->query($sfSql)->fetch_assoc();
    if (!is_array($sfRow)) {
        return [];
    }
    return $sfRow;
}

/**
 * 🌐 One request; cookies are kept in the given jar.
 *
 * @param array<int, string>    $sfHeaders
 * @param array<string, string> $sfJar
 * @return array{status: int, body: string, json: array<string, mixed>}
 */
function sfRequest(string $sfMethod, string $sfUrl, array $sfHeaders, ?string $sfBody, array &$sfJar): array
{
    if ($sfJar !== []) {
        $sfPairs = [];
        foreach ($sfJar as $sfName => $sfValue) {
            $sfPairs[] = $sfName . '=' . $sfValue;
        }
        $sfHeaders[] = 'Cookie: ' . implode('; ', $sfPairs);
    }
    $sfHttp = ['method' => $sfMethod, 'header' => implode("\r\n", $sfHeaders), 'ignore_errors' => true, 'timeout' => 60];
    if ($sfBody !== null) {
        $sfHttp['content'] = $sfBody;
    }
    $sfAnswer = (string) file_get_contents($sfUrl, false, stream_context_create(['http' => $sfHttp]));
    $sfStatus = 0;
    foreach ($http_response_header as $sfLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $sfLine, $sfMatch) === 1) {
            $sfStatus = (int) $sfMatch[1];
        }
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $sfLine, $sfMatch) === 1) {
            $sfJar[$sfMatch[1]] = $sfMatch[2];
        }
    }
    $sfJson = json_decode($sfAnswer, true);
    if (!is_array($sfJson)) {
        $sfJson = [];
    }
    return ['status' => $sfStatus, 'body' => $sfAnswer, 'json' => $sfJson];
}

// 👤 One account with a key.
$sfHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID);
$sfStmt = $sfDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('store@example.test', ?, 'active', NOW())");
$sfStmt->bind_param('s', $sfHash);
$sfStmt->execute();
$sfUserId = (int) $sfStmt->insert_id;
$sfRaw    = 'cuercode_' . bin2hex(random_bytes(20));
$sfHash   = hashAPIKey($sfRaw);
$sfPrefix = substr($sfRaw, 0, 12);
$sfScopes = '["generate","preview","download","bulk","dynamic"]';
$sfStmt   = $sfDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`) VALUES (?, ?, ?, ?, 500, 5000)');
$sfStmt->bind_param('ssis', $sfHash, $sfPrefix, $sfUserId, $sfScopes);
$sfStmt->execute();

// 🖥️ The web server.
$sfSocket  = stream_socket_server('tcp://127.0.0.1:0');
$sfAddress = (string) stream_socket_get_name($sfSocket, false);
fclose($sfSocket);
$sfLog       = (string) tempnam(sys_get_temp_dir(), 'cuer-store-');
$sfServerEnv = getenv();
$sfServerEnv['CUERCODE_IT_HC_DB']          = $sfDbName;
$sfServerEnv['CUERCODE_IT_ENCRYPTION_KEY'] = $sfKeyText;
$sfServerEnv['CUERCODE_DEV_SITE_COPY']     = 'live';
$sfServer = itWebServerStart(['-S', $sfAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'], $sfLog, $sfServerEnv);
if ($sfServer === null) {
    fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
    exit(1);
}
$sfDeadline = microtime(true) + 20;
while (!itWebServerAnswers($sfAddress) && microtime(true) < $sfDeadline) {
    usleep(50000);
}

$sfJar  = [];
$sfPost = static function (string $sfRoute, array $sfBody) use ($sfAddress, $sfRaw, &$sfJar): array {
    $sfHeaders = ['X-API-Key: ' . $sfRaw, 'Content-Type: application/json'];
    return sfRequest('POST', 'http://' . $sfAddress . '/api/v1/' . $sfRoute, $sfHeaders, (string) json_encode($sfBody), $sfJar);
};
$sfFolder = $sfSiteRoot . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . '*.*';
$sfFiles  = static function () use ($sfFolder): array {
    return (array) glob($sfFolder);
};
$sfFilesAtStart = $sfFiles();
$sfRows = static function () use ($sfDb): int {
    return (int) sfRow($sfDb, 'SELECT COUNT(*) AS `n` FROM `tblQRCodes`')['n'];
};

/**
 * 🔎 The tables holding the phrase in any column of any row.
 *
 * @return array<int, string>
 */
function sfTablesHolding(mysqli $sfDb, string $sfPhrase): array
{
    $sfFound = [];
    foreach ($sfDb->query("SELECT `TABLE_NAME`, `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE()")->fetch_all(MYSQLI_ASSOC) as $sfColumn) {
        $sfNeedle = '%' . $sfPhrase . '%';
        $sfStmt   = $sfDb->prepare('SELECT COUNT(*) FROM `' . $sfColumn['TABLE_NAME'] . '` WHERE CAST(`' . $sfColumn['COLUMN_NAME'] . '` AS CHAR CHARACTER SET utf8mb4) LIKE ?');
        $sfStmt->bind_param('s', $sfNeedle);
        $sfStmt->execute();
        if ((int) $sfStmt->get_result()->fetch_row()[0] > 0) {
            $sfFound[] = $sfColumn['TABLE_NAME'];
        }
    }
    return array_values(array_unique($sfFound));
}

/**
 * 📋 How many log entries for making a code name a record or a code id.
 */
function sfNamedLogEntries(mysqli $sfDb): int
{
    $sfRow = sfRow($sfDb, "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `activityType` IN ('qr_generated', 'barcode_generated', 'api_generate', 'api_barcode_generate', 'api_bulk_generate') AND (`entityID` IS NOT NULL OR CAST(`additionalData` AS CHAR) LIKE '%uuid%')");
    return (int) $sfRow['n'];
}

$sfPhrase = 'sfphrase' . bin2hex(random_bytes(6));
$sfUrl    = ['type' => 'url', 'input' => ['url' => 'https://example.com/' . $sfPhrase]];
$sfFrame  = ['customization' => ['frame_style' => 'banner-bottom', 'frame_label' => $sfPhrase]];

echo 'A. Nothing is kept' . PHP_EOL;
$sfRowsBefore = $sfRows();
$sfCases      = [
    'generate'      => ['generate', $sfUrl + $sfFrame + ['store' => false]],
    'barcode'       => ['barcode', ['symbology' => 'code128', 'data' => $sfPhrase, 'store' => false]],
    'bulk'          => ['bulk-generate', ['items' => [$sfUrl + $sfFrame]]],
    'bulk (stored)' => ['bulk-generate', ['items' => [$sfUrl], 'store' => true]],
    'label sheet'   => ['bulk-generate', ['items' => [$sfUrl], 'customization' => ['format' => 'pdf', 'pdf_layout' => 'avery_5160']]],
];
foreach ($sfCases as $sfName => [$sfRoute, $sfBody]) {
    $sfAnswer = $sfPost($sfRoute, $sfBody);
    sfCheck($sfAnswer['status'] === 200, $sfName . ': answered ' . $sfAnswer['status']);
    if (!str_starts_with($sfRoute, 'bulk')) {
        $sfData = $sfAnswer['json']['data'] ?? [];
        sfCheck(($sfData['image'] ?? '') !== '' && array_key_exists('uuid', $sfData) && $sfData['uuid'] === null && $sfData['download_url'] === null && $sfData['stored'] === false, $sfName . ': a picture, no id, no address, stored false');
    }
}
sfCheck($sfRows() === $sfRowsBefore, 'no row was added to tblQRCodes');
sfCheck($sfFiles() === $sfFilesAtStart, 'no picture file was added');
$sfHeld = sfTablesHolding($sfDb, $sfPhrase);
sfCheck($sfHeld === [], 'the phrase is in no table (' . implode(', ', $sfHeld) . ')');
sfCheck((int) sfRow($sfDb, "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `activityType` IN ('api_generate', 'api_barcode_generate')")['n'] === 2, 'the requests are still logged');
sfCheck(sfNamedLogEntries($sfDb) === 0, 'no log entry names a record or a code id');

echo 'B. Refusals' . PHP_EOL;
$sfAnswer = $sfPost('generate', $sfUrl + ['store' => 'false']);
sfCheck($sfAnswer['status'] === 400 && ($sfAnswer['json']['error_code'] ?? '') === 'INVALID_STORE', 'a "store" that is not true or false: 400');
$sfAnswer = $sfPost('generate', ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/'], 'store' => false]);
sfCheck($sfAnswer['status'] === 400 && ($sfAnswer['json']['error_code'] ?? '') === 'STORE_REQUIRED', 'a dynamic code with store false: 400');
sfCheck($sfRows() === $sfRowsBefore && (int) sfRow($sfDb, 'SELECT COUNT(*) AS `n` FROM `tblQRRedirects`')['n'] === 0, 'nothing was made');

echo 'C. Control: leaving "store" out keeps the code' . PHP_EOL;
foreach ([['generate', $sfUrl + $sfFrame], ['barcode', ['symbology' => 'code128', 'data' => $sfPhrase]]] as [$sfRoute, $sfBody]) {
    $sfAnswer = $sfPost($sfRoute, $sfBody);
    sfCheck($sfAnswer['status'] === 200 && is_string($sfAnswer['json']['data']['uuid'] ?? null) && !isset($sfAnswer['json']['data']['stored']), $sfRoute . ': an id, as before');
}
sfCheck($sfRows() === $sfRowsBefore + 2, 'two rows were added');
sfCheck(count($sfFiles()) === count($sfFilesAtStart) + 2, 'two picture files were added');
sfCheck(in_array('tblQRCodes', sfTablesHolding($sfDb, $sfPhrase), true), 'and the search does find the phrase');
sfCheck(sfNamedLogEntries($sfDb) > 0, 'and the log check does see ids');

echo 'D. A failed request leaves nothing that was sent either' . PHP_EOL;
// 🔢 A barcode whose refusal quotes it: 13 digits, the last one wrong.
$sfDigits = '29' . (string) random_int(1000000000, 9999999999);
$sfSum    = 0;
for ($sfI = 0; $sfI < 12; $sfI++) {
    $sfSum += (int) $sfDigits[$sfI] * (1 + 2 * ($sfI % 2));
}
$sfDigits .= (string) ((11 - ($sfSum % 10)) % 10);
$sfWord = 'sffail' . bin2hex(random_bytes(6));
$sfWeb  = ['type' => 'url', 'input' => ['url' => 'https://example.com/']];
$sfDate = ['type' => 'calendar', 'input' => ['title' => 'x', 'start_date' => $sfWord]];
$sfBad  = [
    'unknown type'        => ['generate', ['type' => $sfWord, 'input' => ['text' => 'x'], 'store' => false]],
    'bad date'            => ['generate', $sfDate + ['store' => false]],
    'bad date, preview'   => ['preview', $sfDate],
    'bad colour'          => ['generate', $sfWeb + ['customization' => ['fg_color' => $sfWord], 'store' => false]],
    'bad colour, preview' => ['preview', $sfWeb + ['customization' => ['fg_color' => $sfWord]]],
    'bad version'         => ['generate', $sfWeb + ['customization' => ['version' => $sfWord], 'store' => false]],
    'long field'          => ['generate', ['type' => 'url', 'input' => [$sfWord => str_repeat('a', 20000)], 'store' => false]],
    'logo not found'      => ['generate', $sfWeb + ['customization' => ['logo' => $sfWord], 'store' => false]],
    'bad emoji logo'      => ['generate', $sfWeb + ['customization' => ['logo' => 'emoji:' . $sfWord], 'store' => false]],
    'bad barcode'         => ['barcode', ['symbology' => 'ean13', 'data' => $sfDigits, 'store' => false]],
    'bad barcode preview' => ['barcode/preview', ['symbology' => 'ean13', 'data' => $sfDigits]],
    'unknown symbology'   => ['barcode', ['symbology' => $sfWord, 'data' => 'x', 'store' => false]],
    'bulk, bad items'     => ['bulk-generate', ['items' => [$sfDate, ['type' => $sfWord, 'input' => ['text' => 'x']]]]],
    'bulk, no input'      => ['bulk-generate', ['items' => [['type' => $sfWord]]]],
    'label sheet, bad'    => ['bulk-generate', ['items' => [$sfDate], 'customization' => ['format' => 'pdf', 'pdf_layout' => 'avery_5160']]],
];
$sfErrorRows = (int) sfRow($sfDb, 'SELECT COUNT(*) AS `n` FROM `tblErrorLog`')['n'];
foreach ($sfBad as $sfName => [$sfRoute, $sfBody]) {
    $sfAnswer = $sfPost($sfRoute, $sfBody);
    sfCheck($sfAnswer['status'] < 500, $sfName . ': answered ' . $sfAnswer['status']);
}
sfCheck((int) sfRow($sfDb, 'SELECT COUNT(*) AS `n` FROM `tblErrorLog`')['n'] > $sfErrorRows, 'the failures are still logged');
foreach (['the phrase' => $sfWord, 'the barcode digits' => $sfDigits] as $sfName => $sfNeedle) {
    $sfHeld = sfTablesHolding($sfDb, $sfNeedle);
    sfCheck($sfHeld === [], $sfName . ' of a failed request is in no table (' . implode(', ', $sfHeld) . ')');
}
$sfAnswer = $sfPost('generate', $sfDate);
sfCheck($sfAnswer['status'] === 422 && str_contains((string) ($sfAnswer['json']['message'] ?? ''), $sfWord), 'the caller is still told the whole message');
sfCheck(sfTablesHolding($sfDb, $sfWord) === [], 'and with "store" left out it is still not logged');

echo 'E. A list where text belongs: 400, not 500' . PHP_EOL;
foreach (['format', 'ecc', 'frame_style', 'pattern', 'fg_color', 'frame_label'] as $sfKey) {
    foreach (['generate', 'preview'] as $sfRoute) {
        $sfAnswer = $sfPost($sfRoute, $sfWeb + ['customization' => [$sfKey => ['a']]]);
        sfCheck($sfAnswer['status'] === 400 && ($sfAnswer['json']['error_code'] ?? '') === 'INVALID_CUSTOMIZATION', $sfRoute . ', ' . $sfKey . ' as a list: ' . $sfAnswer['status']);
    }
}
$sfAnswer = $sfPost('bulk-generate', ['items' => [$sfWeb + ['customization' => ['ecc' => ['a']]], $sfWeb]]);
sfCheck($sfAnswer['status'] === 200, 'bulk with one such item: ' . $sfAnswer['status']);

// 🧹 The pictures the control made.
foreach (array_diff($sfFiles(), $sfFilesAtStart) as $sfFile) {
    unlink($sfFile);
}
itWebServerStop($sfServer);
unlink($sfLog);
$sfDb->query('DROP DATABASE `' . $sfDbName . '`');

if ($sfFailed > 0) {
    echo PHP_EOL . $sfFailed . ' check(s) FAILED.' . PHP_EOL;
    exit(1);
}
echo PHP_EOL . 'All checks passed.' . PHP_EOL;
exit(0);
