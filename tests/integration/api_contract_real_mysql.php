<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Real-database check: real API answers against openapi.json (#230)
 * ==============================================================================
 *
 * Path: tests/integration/api_contract_real_mysql.php
 *
 * WHAT IT DOES (plain English):
 *   Calls the JSON API over real HTTP against a real MySQL or MariaDB server,
 *   and compares every JSON answer with its description in openapi.json
 *   (tests/lib/openapi_check.php): the status must be listed, and the answer
 *   may hold no field that is not listed, of no other type, and no null where
 *   null is not allowed. It fails if a route in openapi.json was never called.
 *
 *   It also checks, over the same API:
 *     - a dynamic code switched off on Go2My.Link reads
 *       "stopped_by_link_service" (and in "Download my data");
 *     - an empty "data" is sent as {} and not [];
 *     - a refused key is limited by address (429), in a count of its own;
 *     - while the database cannot be reached, a key is answered 503, not 401.
 *
 * WHAT IT CANNOT SEE: only the answers it asks for. A field sent only in a
 *   case not tried here (some error cases, a queued link check) is not seen.
 *
 * Go2My.Link and Google Web Risk are the stand-in servers in tests/lib/ on
 * 127.0.0.1. Nothing is sent anywhere else. The picture files it makes are
 * removed.
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_".
 *
 * Run (see tests/README.md):
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=3306 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_contract CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/api_contract_real_mysql.php
 *
 * Exit codes: 0 all passed | 1 a check failed or crashed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-23 (#230)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

$acSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;
$acLib      = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR;

/**
 * 🌍 One CUERCODE_IT_DB_* value ('' when unset).
 */
function acEnv(string $acKey): string
{
    $acValue = getenv('CUERCODE_IT_DB_' . $acKey);
    if ($acValue === false) {
        return '';
    }
    return $acValue;
}

$acBase = acEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $acBase) !== 1 || acEnv('HOST') === '' || acEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST, _USER and a _NAME starting with "cuercode_it_".' . PHP_EOL);
    exit(2);
}
$acDbName = $acBase . '_contract';
$acPort   = acEnv('PORT');
if ($acPort === '') {
    $acPort = '3306';
}
$acKeyText = bin2hex(random_bytes(16));
define('DB_HOST', acEnv('HOST'));
define('DB_PORT', (int) $acPort);
define('DB_USER', acEnv('USER'));
define('DB_PASS', acEnv('PASS'));
define('DB_NAME', $acDbName);
define('ENCRYPTION_KEY', $acKeyText);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$acDb = new mysqli(acEnv('HOST'), acEnv('USER'), acEnv('PASS'), '', (int) $acPort);
$acDb->query('DROP DATABASE IF EXISTS `' . $acDbName . '`');
$acDb->query('CREATE DATABASE `' . $acDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$acDb->select_db($acDbName);
$acDb->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $acSqlFile) {
    $acDb->multi_query((string) file_get_contents($acSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $acSqlFile));
    do {
        $acStored = $acDb->store_result();
        if ($acStored instanceof mysqli_result) {
            $acStored->free();
        }
    } while ($acDb->more_results() && $acDb->next_result());
}

require_once $acSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';
restore_error_handler();
restore_exception_handler();
require_once $acLib . 'web_server.php';
require_once $acLib . 'test_tls.php';
require_once $acLib . 'openapi_check.php';

// 🧱 install.sql is the starting point; the upgrades add the newer columns.
require_once CUERCODE_FUNCTIONS_DIR . 'fn_migrations.php';
$acUpgrade = migrationRun(getDB(), 'apply', 'test', migrationDefaultDirectory(), migrationDefaultInstallSqlPath());
// 🔑 #236: a key follows its account's plan, so give the Free plan room for the calls below.
$acDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_rate_limit_per_min', 500, '$.api_rate_limit_per_day', 5000) WHERE `planKey` = 'free'");
if (($acUpgrade['status'] ?? '') !== 'ok') {
    fwrite(STDERR, 'The database upgrades did not apply: ' . json_encode($acUpgrade) . PHP_EOL);
    exit(1);
}

$acSpec = json_decode((string) file_get_contents($acSiteRoot . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json'), true, 512, JSON_THROW_ON_ERROR);

$acFailed = 0;
$acCalled = [];   // 📋 "METHOD /path" => true once any answer came
$acGood   = [];   // 📋 "METHOD /path" => true once a 2xx answer was checked
$acMade   = [];   // 🖼️ code UUIDs whose picture files are removed at the end

/**
 * 📝 Record one check and print it.
 */
function acCheck(bool $acPassed, string $acWhat): void
{
    if ($acPassed) {
        echo '    ok   ' . $acWhat . PHP_EOL;
    } else {
        $GLOBALS['acFailed']++;
        echo '    FAIL ' . $acWhat . PHP_EOL;
    }
}

/**
 * 🔤 One row from the test database.
 *
 * @return array<string, mixed>
 */
function acRow(mysqli $acDb, string $acSql): array
{
    $acRow = $acDb->query($acSql)->fetch_assoc();
    if (!is_array($acRow)) {
        return [];
    }
    return $acRow;
}

/**
 * 🌐 One request; cookies are kept in the given jar.
 *
 * @param array<int, string>    $acHeaders
 * @param array<string, string> $acJar
 * @return array{status: int, type: string, body: string, json: array<string, mixed>}
 */
function acRequest(string $acMethod, string $acUrl, array $acHeaders, ?string $acBody, array &$acJar): array
{
    if ($acJar !== []) {
        $acPairs = [];
        foreach ($acJar as $acName => $acValue) {
            $acPairs[] = $acName . '=' . $acValue;
        }
        $acHeaders[] = 'Cookie: ' . implode('; ', $acPairs);
    }
    $acHttp = ['method' => $acMethod, 'header' => implode("\r\n", $acHeaders), 'ignore_errors' => true, 'timeout' => 90];
    if ($acBody !== null) {
        $acHttp['content'] = $acBody;
    }
    // 📌 fopen() and stream_get_meta_data() give the status and headers on
    //    every supported PHP version, with nothing deprecated on any of them.
    $acStream = fopen($acUrl, 'r', false, stream_context_create(['http' => $acHttp]));
    if ($acStream === false) {
        return ['status' => 0, 'type' => '', 'body' => '', 'json' => []];
    }
    $acLines  = (array) (stream_get_meta_data($acStream)['wrapper_data'] ?? []);
    $acAnswer = (string) stream_get_contents($acStream);
    fclose($acStream);
    $acStatus = 0;
    $acType   = '';
    foreach ($acLines as $acLine) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $acLine, $acMatch) === 1) {
            $acStatus = (int) $acMatch[1];
        }
        if (preg_match('/^Content-Type:\s*([^;]+)/i', $acLine, $acMatch) === 1) {
            $acType = strtolower(trim($acMatch[1]));
        }
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $acLine, $acMatch) === 1) {
            $acJar[$acMatch[1]] = $acMatch[2];
        }
    }
    $acJson = json_decode($acAnswer, true);
    if (!is_array($acJson)) {
        $acJson = [];
    }
    return ['status' => $acStatus, 'type' => $acType, 'body' => $acAnswer, 'json' => $acJson];
}

// 🖥️ The stand-ins for Go2My.Link and Web Risk, over real HTTPS.
$acDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_ac_' . bin2hex(random_bytes(6));
mkdir($acDir, 0700);
$acTls = testTlsMakeCertificates($acDir);
if ($acTls['ok'] !== true) {
    fwrite(STDERR, 'No test certificate: ' . $acTls['error'] . PHP_EOL);
    exit(1);
}
$acGo2Key  = 'g2ml_ItTestAb_' . str_repeat('k', 43);
$acRiskKey = 'AIzaItTestKey' . str_repeat('s', 26);
$acStandIns = [];
$acStandIn = static function (string $acScript, string $acKey) use ($acLib, $acTls, $acDir, &$acStandIns): int {
    $acPipes = [];
    $acProcess = proc_open(
        [PHP_BINARY, $acLib . $acScript, $acTls['certFile'], $acTls['keyFile'], $acDir . DIRECTORY_SEPARATOR . $acScript . '.log', $acKey],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $acDir . DIRECTORY_SEPARATOR . $acScript . '.err', 'w']],
        $acPipes
    );
    if (!is_resource($acProcess)) {
        return 0;
    }
    // 📌 The stand-in stops itself when its standard input closes.
    $acStandIns[] = [$acProcess, $acPipes];
    stream_set_timeout($acPipes[1], 10);
    if (preg_match('/^PORT (\d+)/', (string) fgets($acPipes[1]), $acMatch) !== 1) {
        return 0;
    }
    return (int) $acMatch[1];
};
$acGo2Port  = $acStandIn('go2mylink_standin_server.php', $acGo2Key);
$acRiskPort = $acStandIn('webrisk_standin_server.php', $acRiskKey);
if ($acGo2Port === 0 || $acRiskPort === 0) {
    fwrite(STDERR, 'A stand-in server could not be started.' . PHP_EOL);
    exit(1);
}

$acSettings = [
    'site_url'                    => 'https://cuercode.net',
    'dynamic_redirect_base_url'   => 'https://QRmy.Link',
    'go2mylink_api_base_url'      => 'https://127.0.0.1:' . $acGo2Port . '/ok/api/v1',
    'go2mylink_api_key'           => $acGo2Key,
    'link_safety_webrisk_api_key' => $acRiskKey,
    'dynamic_qr_enabled'          => '1',
];
foreach ($acSettings as $acName => $acValue) {
    $acOptions = [];
    if (str_contains($acName, 'api_key')) {
        $acOptions = ['isSensitive' => true];
    }
    if ($acName === 'dynamic_qr_enabled') {
        $acOptions = ['type' => 'boolean'];
    }
    if (setConfig($acName, $acValue, $acOptions) !== true) {
        fwrite(STDERR, 'The setting ' . $acName . ' could not be saved.' . PHP_EOL);
        exit(1);
    }
}

// 👤 One account with a key that may do everything.
$acPassword = 'Correct-Horse-' . bin2hex(random_bytes(6));
$acHash     = password_hash($acPassword, PASSWORD_ARGON2ID);
$acStmt     = $acDb->prepare("INSERT INTO `tblUsers` (`email`, `passwordHash`, `status`, `emailVerifiedAt`) VALUES ('owner@example.test', ?, 'active', NOW())");
$acStmt->bind_param('s', $acHash);
$acStmt->execute();
$acUserId = (int) $acStmt->insert_id;
$acMakeKey = static function (string $acScopes) use ($acDb, $acUserId): string {
    $acRaw    = 'cuercode_' . bin2hex(random_bytes(20));
    $acHashed = hashAPIKey($acRaw);
    $acPrefix = substr($acRaw, 0, 12);
    $acStmt   = $acDb->prepare('INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `userID`, `permissions`, `rateLimitPerMin`, `rateLimitPerDay`, `lastUsedAt`) VALUES (?, ?, ?, ?, 500, 5000, NOW())');
    $acStmt->bind_param('ssis', $acHashed, $acPrefix, $acUserId, $acScopes);
    $acStmt->execute();
    return $acRaw;
};
$acKey      = ['X-API-Key: ' . $acMakeKey('["generate","preview","download","save","qrcodes:read","qrcodes:write","bulk","dynamic"]')];
$acWeakKey  = ['X-API-Key: ' . $acMakeKey('[]')];
$acWrongKey = ['X-API-Key: cuercode_' . str_repeat('0', 40)];

// 🖥️ The web server, and a second one that cannot reach the database.
$acServerEnv = getenv();
foreach (array_keys($acServerEnv) as $acName) {
    if (preg_match('/^(https?|all)_proxy$/i', (string) $acName) === 1) {
        unset($acServerEnv[$acName]);
    }
}
$acServerEnv['CUERCODE_IT_HC_DB']            = $acDbName;
$acServerEnv['CUERCODE_IT_ENCRYPTION_KEY']   = $acKeyText;
$acServerEnv['CUERCODE_DEV_SITE_COPY']       = 'live';
$acServerEnv['CUERCODE_IT_WEBRISK_ENDPOINT'] = 'https://127.0.0.1:' . $acRiskPort . '/safe/v1/uris:search';
$acLogs = [];
$acServe = static function (array $acEnvironment) use ($acTls, &$acLogs): array {
    $acSocket  = stream_socket_server('tcp://127.0.0.1:0');
    $acAddress = (string) stream_socket_get_name($acSocket, false);
    fclose($acSocket);
    $acLog    = (string) tempnam(sys_get_temp_dir(), 'cuer-contract-');
    $acLogs[] = $acLog;
    $acServer = itWebServerStart(
        ['-d', 'curl.cainfo=' . $acTls['caFile'], '-S', $acAddress, __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php'],
        $acLog,
        $acEnvironment
    );
    if ($acServer === null) {
        fwrite(STDERR, 'The web server could not be started.' . PHP_EOL);
        exit(1);
    }
    $acDeadline = microtime(true) + 20;
    while (!itWebServerAnswers($acAddress) && microtime(true) < $acDeadline) {
        usleep(50000);
    }
    return [$acServer, 'http://' . $acAddress];
};
[$acServer, $acUrl] = $acServe($acServerEnv);

/**
 * 🔎 One call, checked against openapi.json.
 *
 * @param string             $acOperation "METHOD /path" exactly as openapi.json writes the path
 * @param string             $acAddress   The path to ask for (after /api/v1)
 * @param int                $acExpect    The status that must come back
 * @param array<int, string> $acHeaders
 * @param mixed              $acBody      An array sent as JSON, a string sent as is, or null
 * @return array{status: int, type: string, body: string, json: array<string, mixed>}
 */
$acCall = static function (string $acOperation, string $acAddress, int $acExpect, array $acHeaders, mixed $acBody = null, ?array &$acJar = null, ?string $acServerUrl = null) use (&$acUrl, $acSpec, $acDb, &$acCalled, &$acGood, &$acMade): array {
    [$acMethod, $acPath] = explode(' ', $acOperation, 2);
    if ($acJar === null) {
        $acJar = [];
    }
    if (is_array($acBody)) {
        $acBody = (string) json_encode($acBody);
    }
    $acTypeGiven = false;
    foreach ($acHeaders as $acHeader) {
        if (stripos($acHeader, 'Content-Type:') === 0) {
            $acTypeGiven = true;
        }
    }
    if ($acBody !== null && !$acTypeGiven) {
        $acHeaders[] = 'Content-Type: application/json';
    }
    // ⏱️ The limits are tested on purpose at the end; elsewhere each call
    //    starts with a clean count.
    $acDb->query('DELETE FROM `tblAPIRateLog`');
    $acAnswer = acRequest($acMethod, ($acServerUrl ?? $acUrl) . '/api/v1' . $acAddress, $acHeaders, $acBody, $acJar);
    $acCalled[$acOperation] = true;

    $acProblems = [];
    if ($acAnswer['status'] !== $acExpect) {
        $acProblems[] = 'answered ' . $acAnswer['status'] . ', expected ' . $acExpect . ': ' . substr($acAnswer['body'], 0, 400);
    }
    $acOp = $acSpec['paths'][$acPath][strtolower($acMethod)] ?? null;
    if ($acOp === null) {
        $acProblems[] = 'the route is not in openapi.json';
    } elseif (!isset($acOp['responses'][(string) $acAnswer['status']])) {
        $acProblems[] = 'status ' . $acAnswer['status'] . ' is not listed';
    } else {
        $acDescribed = oaResolve($acSpec, $acOp['responses'][(string) $acAnswer['status']]);
        if (!isset($acDescribed['content'][$acAnswer['type']])) {
            $acProblems[] = 'the content type ' . $acAnswer['type'] . ' is not listed for ' . $acAnswer['status'];
        } elseif ($acAnswer['type'] === 'application/json') {
            $acValue = json_decode($acAnswer['body']);
            if (!$acValue instanceof stdClass) {
                $acProblems[] = 'the body is not a JSON object';
            } else {
                $acProblems = array_merge($acProblems, oaCheck($acSpec, $acDescribed['content']['application/json']['schema'], $acValue));
            }
        }
    }
    if ($acProblems === [] && $acAnswer['status'] < 300) {
        $acGood[$acOperation] = true;
    }
    if (isset($acAnswer['json']['data']['uuid'])) {
        $acMade[] = (string) $acAnswer['json']['data']['uuid'];
    }
    acCheck($acProblems === [], $acOperation . ' -> ' . $acExpect . ($acProblems === [] ? '' : PHP_EOL . '           ' . implode(PHP_EOL . '           ', array_slice($acProblems, 0, 25))));

    return $acAnswer;
};

$acUrlCode = ['type' => 'url', 'input' => ['url' => 'https://example.com/']];
$acNoUuid  = '123e4567-e89b-42d3-a456-426614174000';

echo 'A. Public routes' . PHP_EOL;
$acCall('GET /health', '/health', 200, []);
$acCall('GET /types', '/types', 200, []);
$acCall('GET /types', '/types', 401, $acWrongKey);
$acCall('GET /formats', '/formats', 200, []);
$acCall('GET /formats', '/formats', 401, $acWrongKey);

echo 'B. Making pictures' . PHP_EOL;
$acAnswer = $acCall('POST /generate', '/generate', 200, $acKey, $acUrlCode);
$acUuid = (string) ($acAnswer['json']['data']['uuid'] ?? '');
$acCall('POST /generate', '/generate', 200, $acKey, $acUrlCode + ['customization' => ['format' => 'svg', 'frame' => 'simple', 'frame_label' => 'Scan me']]);
$acCall('POST /generate', '/generate', 200, $acKey, $acUrlCode + ['customization' => ['format' => 'pdf', 'pdf_layout' => 'caption', 'fg_color' => '#112233', 'bg_color' => '#ffffff', 'module_style' => 'dots']]);
$acCall('POST /generate', '/generate', 400, $acKey, ['type' => 'nothing', 'input' => []]);
$acCall('POST /generate', '/generate', 400, $acKey, '{not json');
$acCall('POST /generate', '/generate', 401, [], $acUrlCode);
$acCall('POST /generate', '/generate', 401, $acWrongKey, $acUrlCode);
$acCall('POST /generate', '/generate', 403, $acWeakKey, $acUrlCode);
$acCall('POST /generate', '/generate', 415, array_merge($acKey, ['Content-Type: text/plain']), 'x');
$acCall('POST /generate', '/generate', 200, $acKey, $acUrlCode + ['store' => false]);
$acCall('POST /generate', '/generate', 400, $acKey, $acUrlCode + ['store' => 'no']);
$acCall('POST /generate', '/generate', 400, $acKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/'], 'store' => false]);
$acCall('POST /barcode', '/barcode', 200, $acKey, ['symbology' => 'code128', 'data' => 'CUERCODE', 'store' => false]);
$acCall('POST /barcode', '/barcode', 400, $acKey, ['symbology' => 'code128', 'data' => 'CUERCODE', 'store' => 0]);
$acCall('POST /bulk-generate', '/bulk-generate', 400, $acKey, ['items' => [$acUrlCode], 'store' => 'no']);
$acCall('POST /preview', '/preview', 200, $acKey, $acUrlCode);
$acCall('POST /barcode', '/barcode', 200, $acKey, ['symbology' => 'code128', 'data' => 'CUERCODE']);
$acCall('POST /barcode', '/barcode', 422, $acKey, ['symbology' => 'ean13', 'data' => 'abc']);
$acCall('POST /barcode/preview', '/barcode/preview', 200, $acKey, ['symbology' => 'code128', 'data' => 'CUERCODE']);
$acCall('POST /bulk-generate', '/bulk-generate', 200, $acKey, ['items' => [$acUrlCode]]);
$acCall('POST /bulk-generate', '/bulk-generate', 400, $acKey, ['items' => []]);
$acCall('POST /bulk-generate', '/bulk-generate', 401, $acWrongKey, ['items' => [$acUrlCode]]);
$acCall('GET /download/{uuid}', '/download/' . $acUuid, 200, $acKey);
$acCall('GET /download/{uuid}', '/download/' . $acNoUuid, 404, $acKey);
$acCall('GET /download/{uuid}', '/download/nothing', 400, $acKey);

echo 'B2. What the key is and may do' . PHP_EOL;
$acAnswer = $acCall('GET /me', '/me', 200, $acKey);
acCheck(($acAnswer['json']['data']['site_copy'] ?? '') === 'live' && !str_contains($acAnswer['body'], '@') && !str_contains($acAnswer['body'], substr($acKey[0], -20)), 'it says "live", and holds no email address and not the key');
$acCall('GET /me', '/me', 200, $acWeakKey);
$acCall('GET /me', '/me', 401, []);
$acCall('GET /me', '/me', 401, $acWrongKey);

echo 'C. Saved codes' . PHP_EOL;
$acCall('GET /qrcodes', '/qrcodes', 200, $acKey);
$acCall('POST /save', '/save', 201, $acKey, ['uuid' => $acUuid, 'label' => 'Menu']);
$acCall('POST /save', '/save', 200, $acKey, ['uuid' => $acUuid]);
$acCall('POST /save', '/save', 404, $acKey, ['uuid' => $acNoUuid]);
$acCall('GET /qrcodes', '/qrcodes', 200, $acKey);
$acCall('GET /qrcodes/{uuid}', '/qrcodes/' . $acUuid, 200, $acKey);
$acCall('GET /qrcodes/{uuid}', '/qrcodes/' . $acNoUuid, 404, $acKey);
$acCall('PATCH /qrcodes/{uuid}', '/qrcodes/' . $acUuid, 200, $acKey, ['label' => 'New name', 'is_public' => true]);
$acCall('PATCH /qrcodes/{uuid}', '/qrcodes/' . $acUuid, 200, $acKey, ['customization' => ['fg_color' => '#003366']]);
$acCall('PATCH /qrcodes/{uuid}', '/qrcodes/' . $acUuid, 400, $acKey, []);
$acDelete = $acCall('DELETE /qrcodes/{uuid}', '/qrcodes/' . $acUuid, 200, $acKey);
acCheck(preg_match('/"data":\s*\{\s*\}/', $acDelete['body']) === 1, 'an empty "data" is sent as {}, not []');
$acCall('DELETE /qrcodes/{uuid}', '/qrcodes/' . $acUuid, 404, $acKey);

echo 'D. Dynamic codes' . PHP_EOL;
$acAnswer = $acCall('POST /generate', '/generate', 200, $acKey, ['type' => 'dynamic_url', 'input' => ['destination_url' => 'https://example.com/menu']]);
$acDynamic = (string) ($acAnswer['json']['data']['dynamic']['uuid'] ?? '');
$acDestination = '/qrcodes/' . $acDynamic . '/destination';
$acAnswer = $acCall('GET /qrcodes/{uuid}/destination', $acDestination, 200, $acKey);
acCheck(($acAnswer['json']['data']['state'] ?? '') === 'active', 'a new code reads "active"');
$acCall('PATCH /qrcodes/{uuid}/destination', $acDestination, 200, $acKey, ['destination_url' => 'https://example.com/new-menu']);
$acCall('PATCH /qrcodes/{uuid}/destination', $acDestination, 200, $acKey, ['active' => false]);
$acCall('PATCH /qrcodes/{uuid}/destination', $acDestination, 200, $acKey, ['active' => true]);
$acCall('PATCH /qrcodes/{uuid}/destination', $acDestination, 400, $acKey, ['destination_url' => 'not an address']);
$acCall('PATCH /qrcodes/{uuid}/destination', $acDestination, 403, $acWeakKey, ['active' => false]);
$acCall('GET /qrcodes/{uuid}/destination', '/qrcodes/' . $acNoUuid . '/destination', 404, $acKey);
// 🔍 What the daily comparison writes when Go2My.Link has switched it off.
$acDb->query("UPDATE `tblQRRedirects` SET `monitorDifference` = 'switched_off', `monitorComparedAt` = UTC_TIMESTAMP() WHERE `redirectUUID` = '" . $acDb->real_escape_string($acDynamic) . "'");
$acAnswer = $acCall('GET /qrcodes/{uuid}/destination', $acDestination, 200, $acKey);
acCheck(($acAnswer['json']['data']['state'] ?? '') === 'stopped_by_link_service', 'switched off on Go2My.Link: the API says "stopped_by_link_service" (said "' . (string) ($acAnswer['json']['data']['state'] ?? '') . '")');

echo 'E. Sign-up and sign-in' . PHP_EOL;
$acVisit = static function (array &$acJar) use (&$acUrl): array {
    $acPage = acRequest('GET', $acUrl . '/', [], null, $acJar);
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $acPage['body'], $acMatch) !== 1) {
        return ['X-CSRF-Token: missing'];
    }
    return ['X-CSRF-Token: ' . $acMatch[1]];
};
/**
 * 🔑 The one-time token in the newest queued email to an address.
 */
$acToken = static function (string $acEmail, string $acParam) use ($acDb): string {
    $acRow = acRow($acDb, "SELECT `paramsJSON` FROM `tblEmailQueue` WHERE `toAddress` = '" . $acDb->real_escape_string($acEmail) . "' ORDER BY `emailID` DESC LIMIT 1");
    $acParams = json_decode((string) ($acRow['paramsJSON'] ?? ''), true);
    parse_str((string) parse_url((string) ($acParams[$acParam] ?? ''), PHP_URL_QUERY), $acQuery);
    return (string) ($acQuery['token'] ?? '');
};
$acAnon = [];
$acAnonHeaders = $acVisit($acAnon);
$acCall('POST /auth/register', '/auth/register', 201, $acAnonHeaders, ['email' => 'new@example.test', 'password' => $acPassword, 'display_name' => 'New person'], $acAnon);
$acCall('POST /auth/register', '/auth/register', 422, $acAnonHeaders, ['email' => 'nothing', 'password' => 'x'], $acAnon);
$acCall('POST /auth/register', '/auth/register', 403, [], ['email' => 'x@example.test', 'password' => $acPassword]);
$acCall('POST /auth/verify-email', '/auth/verify-email', 200, $acAnonHeaders, ['token' => $acToken('new@example.test', 'verificationUrl'), 'password' => $acPassword], $acAnon);
$acCall('POST /auth/verify-email', '/auth/verify-email', 400, $acAnonHeaders, ['token' => 'wrong'], $acAnon);
$acCall('POST /auth/request-password-reset', '/auth/request-password-reset', 200, $acAnonHeaders, ['email' => 'new@example.test'], $acAnon);
$acCall('POST /auth/reset-password', '/auth/reset-password', 200, $acAnonHeaders, ['token' => $acToken('new@example.test', 'resetUrl'), 'new_password' => $acPassword . '-2'], $acAnon);
$acCall('POST /auth/reset-password', '/auth/reset-password', 400, $acAnonHeaders, ['token' => 'wrong', 'new_password' => $acPassword], $acAnon);
$acCall('POST /auth/login', '/auth/login', 401, $acAnonHeaders, ['email' => 'new@example.test', 'password' => 'wrong-password'], $acAnon);

$acSignIn = static function (array &$acJar) use ($acVisit, $acCall, $acPassword): array {
    $acHeaders = $acVisit($acJar);
    $acCall('POST /auth/login', '/auth/login', 200, $acHeaders, ['email' => 'owner@example.test', 'password' => $acPassword], $acJar);
    return $acVisit($acJar);
};
$acOther = [];
$acSignIn($acOther);
$acCall('POST /auth/logout', '/auth/logout', 200, $acVisit($acOther), [], $acOther);
$acOther = [];
$acSignIn($acOther); // 📌 A second session, to end from the first.
$acJar = [];
$acCsrf = $acSignIn($acJar);

echo 'F. API keys' . PHP_EOL;
$acCall('GET /keys', '/keys', 200, $acCsrf, null, $acJar);
$acDb->query("UPDATE `tblSubscriptionPlans` SET `limitsJSON` = JSON_SET(`limitsJSON`, '$.api_keys', 20)");
$acAnswer = $acCall('POST /keys', '/keys', 201, $acCsrf, ['name' => 'Contract', 'scopes' => ['generate']], $acJar);
$acKeyId = (int) ($acAnswer['json']['data']['id'] ?? 0);
$acCall('POST /keys', '/keys', 201, $acCsrf, ['name' => 'No scopes'], $acJar);
$acCall('POST /keys', '/keys', 400, $acCsrf, ['name' => ''], $acJar);
$acCall('POST /keys', '/keys', 403, $acKey, ['name' => 'By key']);
$acCall('GET /keys', '/keys', 200, $acCsrf, null, $acJar);
$acCall('GET /keys', '/keys', 401, []);
$acCall('POST /keys/{id}/rotate', '/keys/' . $acKeyId . '/rotate', 200, $acCsrf, [], $acJar);
$acCall('POST /keys/{id}/rotate', '/keys/999999/rotate', 404, $acCsrf, [], $acJar);
$acCall('DELETE /keys/{id}', '/keys/' . $acKeyId, 200, $acCsrf, null, $acJar);
$acCall('DELETE /keys/{id}', '/keys/999999', 404, $acCsrf, null, $acJar);

echo 'G. The account' . PHP_EOL;
$acCall('PATCH /account/profile', '/account/profile', 200, $acCsrf, ['display_name' => 'Owner'], $acJar);
$acCall('PATCH /account/profile', '/account/profile', 403, $acKey, ['display_name' => 'By key']);
$acAnswer = $acCall('GET /account/sessions', '/account/sessions', 200, $acCsrf, null, $acJar);
$acEnd = '';
foreach ($acAnswer['json']['data']['sessions'] ?? [] as $acSession) {
    if (empty($acSession['is_current'])) {
        $acEnd = (string) $acSession['id'];
    }
}
$acCall('DELETE /account/sessions/{id}', '/account/sessions/' . $acEnd, 200, $acCsrf, null, $acJar);
$acCall('DELETE /account/sessions/{id}', '/account/sessions/' . str_repeat('a', 64), 404, $acCsrf, null, $acJar);

// 📤 A saved and an unsaved code, so the data download has some of each.
$acAnswer = $acCall('POST /generate', '/generate', 200, $acKey, $acUrlCode);
$acCall('POST /save', '/save', 201, $acKey, ['uuid' => (string) ($acAnswer['json']['data']['uuid'] ?? '')]);
$acExport = $acCall('GET /account/export', '/account/export', 200, $acCsrf, null, $acJar);
$acStates = array_column($acExport['json']['data']['dynamic_qr_codes'] ?? [], 'state');
acCheck(in_array('stopped_by_link_service', $acStates, true), 'the data download says "stopped_by_link_service" too');
$acCall('GET /account/export', '/account/export', 403, $acKey);

$acNewPassword = $acPassword . '-changed';
$acCall('POST /account/change-password', '/account/change-password', 401, $acCsrf, ['current_password' => 'wrong-password', 'new_password' => $acNewPassword], $acJar);
$acCall('POST /account/change-password', '/account/change-password', 200, $acCsrf, ['current_password' => $acPassword, 'new_password' => $acNewPassword], $acJar);
$acPassword = $acNewPassword;
$acJar = [];
$acHeaders = $acVisit($acJar);
$acCall('POST /auth/login', '/auth/login', 200, $acHeaders, ['email' => 'owner@example.test', 'password' => $acPassword], $acJar);
$acCsrf = $acVisit($acJar);

echo 'H. A refused key has a limit of its own, by address' . PHP_EOL;
foreach (['GET /types' => ['/types', null], 'POST /generate' => ['/generate', (string) json_encode($acUrlCode)]] as $acOperation => [$acAddress, $acBody]) {
    [$acMethod] = explode(' ', $acOperation);
    $acDb->query('DELETE FROM `tblAPIRateLog`');
    $acHeaders = array_merge($acWrongKey, ['Content-Type: application/json']);
    $acNone = [];
    $acStatuses = [];
    for ($acTry = 0; $acTry < 11; $acTry++) {
        $acStatuses[] = acRequest($acMethod, $acUrl . '/api/v1' . $acAddress, $acHeaders, $acBody, $acNone)['status'];
    }
    acCheck($acStatuses === array_merge(array_fill(0, 10, 401), [429]), $acOperation . ': ten refused keys answer 401, the next 429 (' . implode(' ', $acStatuses) . ')');
    $acGoodStatus = acRequest($acMethod, $acUrl . '/api/v1' . $acAddress, array_merge($acKey, ['Content-Type: application/json']), $acBody, $acNone)['status'];
    acCheck($acGoodStatus === 200, $acOperation . ': a working key from the same address is not held back (' . $acGoodStatus . ')');
}

// 🚫 The refused entries above must not count against anybody else.
$acDb->query('DELETE FROM `tblAPIRateLog`');
$acNone = [];
for ($acTry = 0; $acTry < 10; $acTry++) {
    acRequest('GET', $acUrl . '/api/v1/types', $acWrongKey, null, $acNone);
}
$acLogged = $acDb->query("SELECT COUNT(*) FROM `tblAPIRateLog` WHERE `apiKeyID` IS NULL AND `endpoint` = 'api/refused-key'")->fetch_row();
acCheck((int) $acLogged[0] === 10, 'refused keys are logged under their own name (' . $acLogged[0] . ')');
$acAnswer = acRequest('GET', $acUrl . '/api/v1/types', [], null, $acNone);
acCheck($acAnswer['status'] === 200, 'after ten refused keys an anonymous visitor is still answered (' . $acAnswer['status'] . ')');
$acStatus = acRequest('POST', $acUrl . '/api/v1/generate', array_merge($acCsrf, ['Content-Type: application/json']), (string) json_encode($acUrlCode), $acJar)['status'];
acCheck($acStatus === 200, 'so is the website (' . $acStatus . ')');

// 🔑 And the other way round: a used-up anonymous allowance does not turn
//    "your key is wrong" into "too many requests".
$acDb->query('DELETE FROM `tblAPIRateLog`');
$acDb->query("INSERT INTO `tblAPIRateLog` (`apiKeyID`, `requestIP`, `endpoint`, `requestedAt`) SELECT NULL, '127.0.0.1', 'types', NOW() FROM `tblSettings` LIMIT 10");
acCheck(acRequest('GET', $acUrl . '/api/v1/types', [], null, $acNone)['status'] === 429, 'the anonymous allowance is used up');
$acStatus = acRequest('GET', $acUrl . '/api/v1/types', $acWrongKey, null, $acNone)['status'];
acCheck($acStatus === 401, 'a refused key from the same address is still told it is wrong (' . $acStatus . ')');

// 🚪 The /auth/* routes refuse the key themselves (403): counted apart too.
$acDb->query('DELETE FROM `tblAPIRateLog`');
$acHeaders = array_merge($acWrongKey, ['Content-Type: application/json']);
$acStatuses = [];
for ($acTry = 0; $acTry < 11; $acTry++) {
    $acStatuses[] = acRequest('POST', $acUrl . '/api/v1/auth/logout', $acHeaders, '{}', $acNone)['status'];
}
acCheck($acStatuses === array_merge(array_fill(0, 10, 403), [429]), 'POST /auth/logout: ten refused keys answer 403, the next 429 (' . implode(' ', $acStatuses) . ')');
$acStatus = acRequest('GET', $acUrl . '/api/v1/types', [], null, $acNone)['status'];
acCheck($acStatus === 200, 'and they use up none of the anonymous allowance (' . $acStatus . ')');
$acDb->query('DELETE FROM `tblAPIRateLog`');

echo 'I. The database cannot be reached' . PHP_EOL;
$acDownEnv = $acServerEnv;
$acDownEnv['CUERCODE_IT_DB_PORT'] = '1';
[$acDownServer, $acDownUrl] = $acServe($acDownEnv);
$acNone = [];
$acOutage = [
    ['POST /generate', '/generate', $acUrlCode],
    ['POST /preview', '/preview', $acUrlCode],
    ['POST /barcode', '/barcode', ['symbology' => 'code128', 'data' => 'A']],
    ['POST /barcode/preview', '/barcode/preview', ['symbology' => 'code128', 'data' => 'A']],
    ['POST /bulk-generate', '/bulk-generate', ['items' => [$acUrlCode]]],
    ['GET /download/{uuid}', '/download/' . $acUuid, null],
    ['GET /types', '/types', null],
    ['GET /formats', '/formats', null],
    ['GET /me', '/me', null],
    ['POST /save', '/save', ['uuid' => $acUuid]],
    ['GET /qrcodes', '/qrcodes', null],
    ['GET /qrcodes/{uuid}', '/qrcodes/' . $acUuid, null],
    ['PATCH /qrcodes/{uuid}', '/qrcodes/' . $acUuid, ['label' => 'x']],
    ['DELETE /qrcodes/{uuid}', '/qrcodes/' . $acUuid, null],
    ['GET /qrcodes/{uuid}/destination', $acDestination, null],
    ['PATCH /qrcodes/{uuid}/destination', $acDestination, ['active' => false]],
    ['PATCH /account/profile', '/account/profile', ['display_name' => 'x']],
    ['GET /account/sessions', '/account/sessions', null],
    ['GET /account/export', '/account/export', null],
    ['GET /keys', '/keys', null],
    ['POST /auth/logout', '/auth/logout', []],
];
foreach ($acOutage as [$acOperation, $acAddress, $acBody]) {
    if ($acBody === []) {
        $acBody = '{}';
    }
    $acAnswer = $acCall($acOperation, $acAddress, 503, $acKey, $acBody, $acNone, $acDownUrl);
    if (($acAnswer['json']['error_code'] ?? '') !== 'SERVICE_UNAVAILABLE') {
        acCheck(false, $acOperation . ': the error code is SERVICE_UNAVAILABLE (' . (string) ($acAnswer['json']['error_code'] ?? '') . ')');
    }
}
$acCall('GET /health', '/health', 503, $acKey, null, $acNone, $acDownUrl);
itWebServerStop($acDownServer);

echo 'J. Erasing the account, and the limit answer' . PHP_EOL;
$acCall('POST /account/erase', '/account/erase', 400, $acCsrf, ['current_password' => $acPassword], $acJar);
$acCall('POST /account/erase', '/account/erase', 200, $acCsrf, ['current_password' => $acPassword, 'confirm' => true, 'dynamic_codes' => 'keep_forever'], $acJar);
$acDb->query('DELETE FROM `tblAPIRateLog`');
$acDb->query("INSERT INTO `tblAPIRateLog` (`apiKeyID`, `requestIP`, `endpoint`, `requestedAt`) SELECT NULL, '127.0.0.1', 'types', NOW() FROM `tblSettings` LIMIT 10");
$acNone = [];
$acAnswer = acRequest('GET', $acUrl . '/api/v1/types', [], null, $acNone);
acCheck($acAnswer['status'] === 429 && oaCheck($acSpec, oaResolve($acSpec, $acSpec['paths']['/types']['get']['responses']['429'])['content']['application/json']['schema'], json_decode($acAnswer['body'])) === [], 'GET /types -> 429, as described');

echo 'K. Every route was tried' . PHP_EOL;
// 🌐 Browser sign-in pages: not routes of the JSON API.
$acNotRoutes = ['/auth/{provider}', '/auth/callback/{provider}'];
// 📦 Their successful answer is a file, not JSON.
foreach ($acSpec['paths'] as $acPath => $acItem) {
    if (in_array($acPath, $acNotRoutes, true)) {
        continue;
    }
    foreach (['get', 'post', 'put', 'patch', 'delete'] as $acVerb) {
        if (!isset($acItem[$acVerb])) {
            continue;
        }
        $acOperation = strtoupper($acVerb) . ' ' . $acPath;
        if (!isset($acCalled[$acOperation]) || !isset($acGood[$acOperation])) {
            acCheck(false, $acOperation . ': no successful answer was checked');
        }
    }
}

// 🧹 Stop the servers, remove the pictures made, the database and the files.
itWebServerStop($acServer);
foreach ($acStandIns as [$acProcess, $acPipes]) {
    fclose($acPipes[0]);
    fclose($acPipes[1]);
    proc_close($acProcess);
}
foreach ($acMade as $acCode) {
    foreach ((array) glob($acSiteRoot . '_uploads' . DIRECTORY_SEPARATOR . 'qrcodes' . DIRECTORY_SEPARATOR . $acCode . '.*') as $acFile) {
        unlink($acFile);
    }
}
testTlsRemove($acDir);
$acDb->query('DROP DATABASE `' . $acDbName . '`');
if ($acFailed > 0) {
    echo $acFailed . ' check(s) failed. Server logs: ' . implode(' ', $acLogs) . PHP_EOL;
    exit(1);
}
foreach ($acLogs as $acLog) {
    unlink($acLog);
}
echo 'All checks passed.' . PHP_EOL;
exit(0);
