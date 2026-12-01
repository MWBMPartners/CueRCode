<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Logos up to the logo limit work end to end, over real HTTP (#208)
 * ==============================================================================
 *
 * Path: tests/integration/logo_uploads_real_mysql.php
 *
 * WHAT THIS PROVES (plain English), with the real site code answering real
 * HTTP requests (PHP's built-in web server, tests/integration/human_check_http_router.php)
 * against a throwaway database:
 *
 *   A. #208 M1 - the request limit and the logo limit agree. A logo of
 *      almost 2 MB (a 2000 x 2000 photo-like JPEG, the largest the website's
 *      shrinker sends), written as JSON by PHP (which writes "/" as "\/", the
 *      largest way of writing it), is drawn by POST /api/v1/preview and
 *      POST /api/v1/generate, the way the website sends it (session and
 *      X-CSRF-Token). Before the fix both answered 413 "Request body too
 *      large. Maximum allowed size is 262144 bytes."
 *   B. #208 M1 - refusals are in plain words: a body over the picture limit,
 *      a large body made of many tiny JSON pieces, a large body on a route
 *      that takes no picture (all 413 PAYLOAD_TOO_LARGE, never "bytes"), and
 *      a logo file just over 2 MB (422 LOGO_TOO_LARGE; it used to be left out
 *      of the code without a word once it could arrive).
 *   C. #208 M1 - a signed-in member's profile picture of about 1.5 MB is
 *      taken by PATCH /api/v1/account/profile (it had the same 256 KB limit).
 *   D. #208 M1 - POST /api/v1/bulk-generate with one shared logo of almost
 *      2 MB makes every code with the logo; #208 M2 - an item whose logo is
 *      over the pixel limit is a FAILED manifest line saying why (it used to
 *      be made without its logo and reported "OK").
 *   E. #208 M3 - "Download my data" (GET /api/v1/account/export and the
 *      /account/export/ page) answers 500 with a plain message, never a
 *      complete-looking partial file, when one part (here the API keys
 *      table) cannot be read; and works again once it can. A table whose
 *      upgrade is not applied yet is not a failure (checked too).
 *   F. #207, decision 0070 - POST /api/v1/generate with a PNG asked for at
 *      4,000 pixels (with the largest logo and a frame, on 128 MB) answers
 *      200 with a picture no wider than 3,000 and the plain note suggesting
 *      SVG or PDF; an SVG at 4,000 has no note.
 *   G. Round twenty (#208): M1 PATCH /api/v1/qrcodes/{uuid} with a 1.5 MB
 *      logo answers 200 (was 413); M3 a PNG with a good header and a damaged
 *      picture is refused 422 LOGO_NOT_USABLE (was an empty square); L1 other
 *      data addresses are refused in plain words (were dropped silently).
 *
 * It is NOT run by tests/run.php. tools/ci/run-integration-tests.sh runs it
 * (CI and deploy). By hand (Docker example):
 *     docker run -d --rm --name cuercode-it-logo -e MYSQL_ALLOW_EMPTY_PASSWORD=yes \
 *       -p 127.0.0.1:33208:3306 mysql:8.4
 *     CUERCODE_IT_DB_HOST=127.0.0.1 CUERCODE_IT_DB_PORT=33208 \
 *     CUERCODE_IT_DB_NAME=cuercode_it_logo CUERCODE_IT_DB_USER=root CUERCODE_IT_DB_PASS= \
 *       php tests/integration/logo_uploads_real_mysql.php
 *     docker stop cuercode-it-logo
 *
 * ⚠️ SAFETY: it creates and DROPS a whole database and refuses to run (exit 2)
 *    unless the database name starts with "cuercode_it_". It never reads
 *    _auth_keys/auth_creds.php; the encryption key is random for each run.
 *    The web server runs with curl_init switched off, so nothing outside this
 *    machine is ever called.
 *
 * Exit codes: 0 every scenario passed | 1 a scenario failed | 2 refused.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#208)
 * @see         .claude/plans/launch-round19-review-report.md
 * @see         web/CueRCode.net/_functions/fn_qr_logo.php - apiRequestBodyLimit()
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

$luSiteRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'CueRCode.net' . DIRECTORY_SEPARATOR;

/**
 * 🔧 One CUERCODE_IT_DB_* value ('' when unset).
 *
 * @param string $luKey
 * @return string
 */
function luEnv(string $luKey): string
{
    $luValue = getenv('CUERCODE_IT_DB_' . $luKey);
    if ($luValue === false) {
        return '';
    }
    return $luValue;
}

// ==============================================================================
// 🛡️ Step 1: safety - only a throwaway database named cuercode_it_*
// ==============================================================================
$luDbName = luEnv('NAME');
if (preg_match('/^cuercode_it_[a-z0-9_]+$/', $luDbName) !== 1 || strlen($luDbName) > 64) {
    fwrite(STDERR, 'Refusing to run: CUERCODE_IT_DB_NAME must start with "cuercode_it_" (this script creates and drops a whole database).' . PHP_EOL);
    exit(2);
}
if (luEnv('HOST') === '' || luEnv('USER') === '') {
    fwrite(STDERR, 'Refusing to run: set CUERCODE_IT_DB_HOST and CUERCODE_IT_DB_USER.' . PHP_EOL);
    exit(2);
}
$luPort = luEnv('PORT');
if ($luPort === '') {
    $luPort = '3306';
}
if (!function_exists('imagecreatetruecolor') || !function_exists('curl_init')) {
    fwrite(STDERR, 'Refusing to run: this PHP needs GD and cURL.' . PHP_EOL);
    exit(2);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==============================================================================
// ⏳ Step 2: wait for the server, then a fresh database
// ==============================================================================
$luServer    = null;
$luDeadline  = microtime(true) + 120;
$luLastError = '';
while ($luServer === null && microtime(true) < $luDeadline) {
    try {
        // 🔕 @: the "still starting" warnings while the server boots are expected.
        $luServer = @new \mysqli(luEnv('HOST'), luEnv('USER'), luEnv('PASS'), '', (int) $luPort);
    } catch (\Throwable $luError) {
        $luLastError = $luError->getMessage();
        usleep(500000);
    }
}
if ($luServer === null) {
    fwrite(STDERR, 'Refusing: the test database server could not be reached (' . $luLastError . ').' . PHP_EOL);
    exit(2);
}
echo 'Server: ' . $luServer->server_info . PHP_EOL;

$luServer->query('DROP DATABASE IF EXISTS `' . $luDbName . '`');
$luServer->query('CREATE DATABASE `' . $luDbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$luServer->select_db($luDbName);
$luServer->query("SET time_zone = '+00:00'");
foreach (['install.sql', 'seed_data.sql'] as $luSqlFile) {
    $luServer->multi_query((string) file_get_contents($luSiteRoot . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . $luSqlFile));
    do {
        $luStored = $luServer->store_result();
        if ($luStored instanceof \mysqli_result) {
            $luStored->free();
        }
    } while ($luServer->more_results() && $luServer->next_result());
}
// 🔢 Generous API limits, so the run never trips the per-visitor rate limit.
$luServer->query("UPDATE `tblSettings` SET `settingValue` = '1000' WHERE `settingKey` IN ('api_rate_limit_anonymous_per_min', 'api_rate_limit_anonymous_per_day', 'api_rate_limit_csrf_per_min', 'api_rate_limit_csrf_per_day')");

// ==============================================================================
// 🧰 Helpers
// ==============================================================================
$luChecks = [];

/**
 * 📝 Record one check and print it.
 *
 * @param string $luScenario
 * @param bool   $luPassed
 * @param string $luWhat
 * @return void
 */
function luCheck(string $luScenario, bool $luPassed, string $luWhat): void
{
    if (!isset($GLOBALS['luChecks'][$luScenario])) {
        $GLOBALS['luChecks'][$luScenario] = true;
    }
    if (!$luPassed) {
        $GLOBALS['luChecks'][$luScenario] = false;
        echo '    FAIL ';
    } else {
        echo '    ok   ';
    }
    echo $luWhat . PHP_EOL;
}

/**
 * 🌐 One HTTP request to the test web server (cookies kept in $jar). A JSON
 *    body is written by PHP's json_encode() with its default flags, which
 *    write "/" as "\/" - the largest way a client may write a logo.
 *
 * @param string      $luMethod GET, POST or PATCH
 * @param string      $luUrl
 * @param string      $luJar    Cookie file
 * @param array       $luForm   Form fields (when no JSON)
 * @param string|null $luRaw    The exact JSON text to send, or null
 * @param array       $luHeaders
 * @return array{status: int, body: string, json: array|null, headers: array<int, string>}
 */
function luHttp(string $luMethod, string $luUrl, string $luJar, array $luForm = [], ?string $luRaw = null, array $luHeaders = []): array
{
    $luHandle = curl_init($luUrl);
    $luResponseHeaders = [];
    $luOptions = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE     => $luJar,
        CURLOPT_COOKIEJAR      => $luJar,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($luCurl, string $luLine) use (&$luResponseHeaders): int {
            $luTrimmed = trim($luLine);
            if ($luTrimmed !== '') {
                $luResponseHeaders[] = $luTrimmed;
            }
            return strlen($luLine);
        },
    ];
    if ($luMethod !== 'GET') {
        $luOptions[CURLOPT_CUSTOMREQUEST] = $luMethod;
        if ($luRaw !== null) {
            $luOptions[CURLOPT_POSTFIELDS] = $luRaw;
            $luHeaders[] = 'Content-Type: application/json';
            // 📌 No "Expect: 100-continue" pause for large bodies.
            $luHeaders[] = 'Expect:';
        } else {
            $luOptions[CURLOPT_POSTFIELDS] = http_build_query($luForm);
        }
    }
    $luOptions[CURLOPT_HTTPHEADER] = $luHeaders;
    curl_setopt_array($luHandle, $luOptions);
    $luBody = (string) curl_exec($luHandle);
    $luStatus = (int) curl_getinfo($luHandle, CURLINFO_HTTP_CODE);
    $luDecoded = json_decode($luBody, true);
    if (!is_array($luDecoded)) {
        $luDecoded = null;
    }
    return ['status' => $luStatus, 'body' => $luBody, 'json' => $luDecoded, 'headers' => $luResponseHeaders];
}

/**
 * 🔑 The CSRF token printed in a page.
 *
 * @param string $luHtml
 * @return string
 */
function luCsrf(string $luHtml): string
{
    if (preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $luHtml, $luMatch) === 1) {
        return $luMatch[1];
    }
    return '';
}

/**
 * 📷 A photo-like JPEG (smooth colours with fine grain, which compresses like
 *    a photograph) of the given size, made as close to $luTargetBytes as the
 *    JPEG quality allows without going over $luMaxBytes. A 200 x 200 grainy
 *    tile is laid over a gradient, so making it is quick.
 *
 * @param int $luWidth
 * @param int $luHeight
 * @param int $luTargetBytes
 * @param int $luMaxBytes
 * @return string The JPEG file's bytes
 */
function luPhotoJpeg(int $luWidth, int $luHeight, int $luTargetBytes, int $luMaxBytes): string
{
    mt_srand(208);
    $luTile = imagecreatetruecolor(200, 200);
    for ($luY = 0; $luY < 200; $luY++) {
        for ($luX = 0; $luX < 200; $luX++) {
            $luGrain = mt_rand(0, 90);
            imagesetpixel($luTile, $luX, $luY, imagecolorallocate($luTile, 60 + $luGrain, 90 + intdiv($luGrain, 2), 120 + intdiv($luGrain, 3)));
        }
    }
    $luImage = imagecreatetruecolor($luWidth, $luHeight);
    for ($luY = 0; $luY < $luHeight; $luY += 200) {
        for ($luX = 0; $luX < $luWidth; $luX += 200) {
            imagecopy($luImage, $luTile, $luX, $luY, 0, 0, 200, 200);
        }
    }
    // 🌅 A soft gradient over the grain, so no two tiles look alike.
    imagealphablending($luImage, true);
    for ($luY = 0; $luY < $luHeight; $luY += 4) {
        $luShade = imagecolorallocatealpha($luImage, (int) (255 * $luY / $luHeight), 40, 255 - (int) (255 * $luY / $luHeight), 80);
        imagefilledrectangle($luImage, 0, $luY, $luWidth - 1, $luY + 3, $luShade);
    }

    $luBest = '';
    for ($luQuality = 95; $luQuality >= 20; $luQuality -= 5) {
        ob_start();
        imagejpeg($luImage, null, $luQuality);
        $luBytes = (string) ob_get_clean();
        if (strlen($luBytes) <= $luMaxBytes) {
            $luBest = $luBytes;
            break;
        }
    }

    // 📏 Round twenty, L2 (#208): how many bytes GD's JPEG writer makes
    //    differs between builds (PHP 8.4's image made a smaller file, so the
    //    set-up check failed there). The file is padded to exactly
    //    $luTargetBytes with JPEG comment blocks (FF FE, at most 65,533 bytes
    //    each) just after its start mark: every reader skips them, and the
    //    size no longer depends on the build.
    if ($luBest !== '' && strlen($luBest) < $luTargetBytes && $luTargetBytes <= $luMaxBytes) {
        $luNeed = $luTargetBytes - strlen($luBest);
        // 🧮 n blocks of 4 bytes each plus their text; under 4 bytes short is left as it is.
        if ($luNeed >= 4) {
            $luBlocks  = (int) ceil($luNeed / 65537);
            $luText    = $luNeed - 4 * $luBlocks;
            $luPadding = '';
            for ($luBlock = 0; $luBlock < $luBlocks; $luBlock++) {
                $luData = intdiv($luText, $luBlocks);
                if ($luBlock < $luText % $luBlocks) {
                    $luData++;
                }
                $luPadding .= "\xFF\xFE" . pack('n', $luData + 2) . str_repeat('#', $luData);
            }
            $luBest = substr($luBest, 0, 2) . $luPadding . substr($luBest, 2);
        }
    }

    return $luBest;
}

/**
 * 🧱 A PNG of grain with no repeats (it hardly compresses), at least
 *    $luMinBytes long: for a logo just over the byte limit.
 *
 * @param int $luMinBytes
 * @return string
 */
function luNoisePng(int $luMinBytes): string
{
    mt_srand(2081);
    $luSide = (int) ceil(sqrt($luMinBytes / 3)) + 4;
    $luImage = imagecreatetruecolor($luSide, $luSide);
    for ($luY = 0; $luY < $luSide; $luY++) {
        for ($luX = 0; $luX < $luSide; $luX++) {
            imagesetpixel($luImage, $luX, $luY, mt_rand(0, 0xFFFFFF));
        }
    }
    ob_start();
    imagepng($luImage, null, 9);

    return (string) ob_get_clean();
}

// ==============================================================================
// 🌐 Start the real web server (curl_init switched off in it)
// ==============================================================================
$luServerLog = tempnam(sys_get_temp_dir(), 'cuercode_it_lu_server_');
$luHttpPort = 0;
$luProbe = stream_socket_server('tcp://127.0.0.1:0');
if ($luProbe !== false) {
    $luName = stream_socket_get_name($luProbe, false);
    $luHttpPort = (int) substr((string) $luName, strrpos((string) $luName, ':') + 1);
    fclose($luProbe);
}
$luEncryptionKey = bin2hex(random_bytes(16));
$luRouter = __DIR__ . DIRECTORY_SEPARATOR . 'human_check_http_router.php';
$luWebEnv = ['CUERCODE_IT_HC_DB' => $luDbName, 'CUERCODE_IT_ENCRYPTION_KEY' => $luEncryptionKey] + getenv();
// 🛑 Started through tests/lib/web_server.php, so the server is stopped
//    however this script ends. 128 MB, as on the shared host.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'web_server.php';
$luWeb = itWebServerStart(
    ['-d', 'disable_functions=curl_init', '-d', 'memory_limit=128M', '-d', 'post_max_size=12M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $luServerLog, '-S', '127.0.0.1:' . $luHttpPort, '-t', $luSiteRoot . 'public_html', $luRouter],
    $luServerLog . '.out',
    $luWebEnv
);
$luBase = 'http://127.0.0.1:' . $luHttpPort;
$luUp = false;
$luWait = microtime(true) + 15;
while (!$luUp && microtime(true) < $luWait) {
    $luSocket = @fsockopen('127.0.0.1', $luHttpPort, $luErrNo, $luErrStr, 0.2);
    if ($luSocket !== false) {
        fclose($luSocket);
        $luUp = true;
    } else {
        usleep(100000);
    }
}
echo 'Web server on ' . $luBase . ': ' . ($luUp ? 'up' : 'NOT up') . PHP_EOL;

// 🔑 A visitor's session and its form token, as the generator page gives them.
$luJar = (string) tempnam(sys_get_temp_dir(), 'cuercode_it_lu_jar_');
$luPage = luHttp('GET', $luBase . '/', $luJar);
$luToken = luCsrf($luPage['body']);
$luApiHeaders = ['X-CSRF-Token: ' . $luToken];

// 📷 The largest logo the website's shrinker sends: 2000 x 2000, just under 2 MB.
$luPhoto = luPhotoJpeg(2000, 2000, 1900000, 2097152 - 4096);
$luPhotoUri = 'data:image/jpeg;base64,' . base64_encode($luPhoto);

/**
 * 🧾 A /generate or /preview request, written as JSON with PHP's defaults.
 *
 * @param string|null $luLogoUri
 * @param array       $luExtra More customisation fields
 * @return string
 */
function luRequest(?string $luLogoUri, array $luExtra = []): string
{
    $luCustomization = array_merge(['format' => 'png', 'size' => 600], $luExtra);
    if ($luLogoUri !== null) {
        $luCustomization['logo'] = 'upload';
        $luCustomization['logo_data'] = $luLogoUri;
        $luCustomization['logo_mime'] = 'image/jpeg';
    }

    return (string) json_encode(['type' => 'url', 'input' => ['url' => 'https://cuercode.net/logo-test'], 'customization' => $luCustomization]);
}

// ==============================================================================
// A. A logo of almost 2 MB is drawn by the preview and the download
// ==============================================================================
echo PHP_EOL . 'A. #208 M1: the largest logo the website sends, end to end' . PHP_EOL;
$luBody = luRequest($luPhotoUri);
luCheck('A', $luToken !== '' && strlen($luPhoto) > 1500000 && strlen($luPhoto) <= 2097152 && strlen($luBody) > 2500000, 'the test logo: a 2000 x 2000 photo-like JPEG of ' . number_format(strlen($luPhoto)) . ' bytes, a request of ' . number_format(strlen($luBody)) . ' bytes with "/" written as "\\/"');
$luPlain = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], luRequest(null), $luApiHeaders);
$luPreview = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], $luBody, $luApiHeaders);
$luPreviewImage = '';
if (is_array($luPreview['json']) && isset($luPreview['json']['data']['image'])) {
    $luPreviewImage = (string) $luPreview['json']['data']['image'];
}
$luPlainImage = '';
if (is_array($luPlain['json']) && isset($luPlain['json']['data']['image'])) {
    $luPlainImage = (string) $luPlain['json']['data']['image'];
}
luCheck('A', $luPreview['status'] === 200 && str_starts_with($luPreviewImage, 'data:image/png;base64,'), 'POST /api/v1/preview with it: 200 and a picture (was 413 "Maximum allowed size is 262144 bytes") - status ' . $luPreview['status'] . ' ' . substr($luPreview['body'], 0, 160));
luCheck('A', $luPlainImage !== '' && $luPreviewImage !== '' && $luPreviewImage !== $luPlainImage, '...and the logo is really in it (the picture differs from the same code without a logo)');
$luGenerate = luHttp('POST', $luBase . '/api/v1/generate', $luJar, [], $luBody, $luApiHeaders);
$luGenerateImage = '';
if (is_array($luGenerate['json']) && isset($luGenerate['json']['data']['image'])) {
    $luGenerateImage = (string) $luGenerate['json']['data']['image'];
}
luCheck('A', $luGenerate['status'] === 200 && str_starts_with($luGenerateImage, 'data:image/png;base64,'), 'POST /api/v1/generate (the download) with it: 200 and a picture - status ' . $luGenerate['status'] . ' ' . substr($luGenerate['body'], 0, 160));

// ==============================================================================
// B. Refusals in plain words
// ==============================================================================
echo PHP_EOL . 'B. #208 M1: what is refused, and how it is said' . PHP_EOL;
$luTooBig = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], luRequest('data:image/jpeg;base64,' . str_repeat('QUJD', 850000)), $luApiHeaders);
$luTooBigMessage = '';
if (is_array($luTooBig['json']) && isset($luTooBig['json']['message'])) {
    $luTooBigMessage = (string) $luTooBig['json']['message'];
}
luCheck('B', $luTooBig['status'] === 413 && ($luTooBig['json']['error_code'] ?? '') === 'PAYLOAD_TOO_LARGE' && str_contains($luTooBigMessage, '3.1 MB') && str_contains($luTooBigMessage, 'logo or picture of up to 2 MB') && !str_contains($luTooBigMessage, 'bytes'), 'a 3.4 MB request: 413 PAYLOAD_TOO_LARGE in plain words ("' . $luTooBigMessage . '")');

$luPieces = '{"type":"url","input":{"url":"https://cuercode.net/x"},"customization":{"format":"png"},"padding":[' . rtrim(str_repeat('0,', 200000), ',') . ']}';
$luPieceAnswer = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], $luPieces, $luApiHeaders);
luCheck('B', $luPieceAnswer['status'] === 413 && str_contains((string) ($luPieceAnswer['json']['message'] ?? ''), 'not one picture with a short request'), 'a 400 KB request made of 200,000 tiny JSON pieces: 413, plain words (decoding it would cost far more memory than a picture) - status ' . $luPieceAnswer['status']);

$luBarcode = luHttp('POST', $luBase . '/api/v1/barcode', $luJar, [], (string) json_encode(['symbology' => 'code128', 'data' => 'X', 'padding' => str_repeat('a', 300000)]), $luApiHeaders);
luCheck('B', $luBarcode['status'] === 413 && str_contains((string) ($luBarcode['json']['message'] ?? ''), 'the most this accepts is 256 KB'), 'a 300 KB request to a route that takes no picture (/barcode) is still refused at 256 KB, in plain words - status ' . $luBarcode['status']);

$luBadJson = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], '{"type":', $luApiHeaders);
luCheck('B', $luBadJson['status'] === 400 && ($luBadJson['json']['error_code'] ?? '') === 'INVALID_JSON', 'broken JSON is still answered 400 INVALID_JSON (the request text is now let go once decoded) - status ' . $luBadJson['status']);

$luNoise = luNoisePng(2097152 + 20000);
$luOver = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], luRequest('data:image/png;base64,' . base64_encode($luNoise)), $luApiHeaders);
$luOverMessage = (string) ($luOver['json']['message'] ?? '');
luCheck('B', $luOver['status'] === 422 && ($luOver['json']['error_code'] ?? '') === 'LOGO_TOO_LARGE' && str_contains($luOverMessage, 'The largest allowed is 2 MB'), 'a logo file of ' . number_format(strlen($luNoise)) . ' bytes (just over 2 MB): 422 LOGO_TOO_LARGE in plain words ("' . $luOverMessage . '"), not a code silently without its logo');

// ==============================================================================
// C. A profile picture of about 1.5 MB
// ==============================================================================
echo PHP_EOL . 'C. #208 M1: a signed-in member\'s profile picture' . PHP_EOL;
$luEmail = 'logo-member@it.cuercode.invalid';
$luPassword = 'Correct-Horse-' . bin2hex(random_bytes(4));
$luHash = password_hash($luPassword, PASSWORD_DEFAULT);
$luInsert = $luServer->prepare("INSERT INTO `tblUsers` (`email`, `emailVerifiedAt`, `passwordHash`, `displayName`, `status`, `roleID`) VALUES (?, '2026-11-01 09:00:00', ?, 'Logo member', 'active', 3)");
$luInsert->bind_param('ss', $luEmail, $luHash);
$luInsert->execute();
$luMemberId = (int) $luServer->insert_id;
$luInsert->close();
$luMemberJar = (string) tempnam(sys_get_temp_dir(), 'cuercode_it_lu_member_');
$luLoginPage = luHttp('GET', $luBase . '/login/', $luMemberJar);
luHttp('POST', $luBase . '/login/', $luMemberJar, ['csrf_token' => luCsrf($luLoginPage['body']), 'login_submit' => '1', 'email' => $luEmail, 'password' => $luPassword]);
$luAccountPage = luHttp('GET', $luBase . '/account/', $luMemberJar);
$luMemberToken = luCsrf($luAccountPage['body']);
$luAvatar = luPhotoJpeg(1600, 1600, 1500000, 1600000);
$luProfile = luHttp('PATCH', $luBase . '/api/v1/account/profile', $luMemberJar, [], (string) json_encode(['display_name' => 'Logo member', 'avatar_base64' => 'data:image/jpeg;base64,' . base64_encode($luAvatar)]), ['X-CSRF-Token: ' . $luMemberToken]);
luCheck('C', $luAccountPage['status'] === 200 && $luProfile['status'] === 200, 'PATCH /api/v1/account/profile with a ' . number_format(strlen($luAvatar)) . '-byte picture: 200 (was 413) - status ' . $luProfile['status'] . ' ' . substr($luProfile['body'], 0, 160));

// ==============================================================================
// D. Bulk generation with one shared logo of almost 2 MB
// ==============================================================================
echo PHP_EOL . 'D. #208 M1: bulk generation with a shared logo' . PHP_EOL;
$luBulkBody = (string) json_encode([
    'customization' => ['format' => 'png', 'size' => 400, 'logo' => 'upload', 'logo_data' => $luPhotoUri, 'logo_mime' => 'image/jpeg'],
    'items' => [
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/bulk-1']],
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/bulk-2']],
    ],
]);
$luBulk = luHttp('POST', $luBase . '/api/v1/bulk-generate', $luJar, [], $luBulkBody, $luApiHeaders);
$luManifest = '';
if ($luBulk['status'] === 200 && str_starts_with($luBulk['body'], "PK\x03\x04")) {
    $luZipFile = (string) tempnam(sys_get_temp_dir(), 'cuercode_it_lu_zip_');
    file_put_contents($luZipFile, $luBulk['body']);
    $luZip = new \ZipArchive();
    if ($luZip->open($luZipFile) === true) {
        $luManifest = (string) $luZip->getFromName('manifest.txt');
        $luZip->close();
    }
    @unlink($luZipFile);
}
luCheck('D', str_contains($luManifest, 'Succeeded: 2  Failed: 0'), 'POST /api/v1/bulk-generate, two codes sharing a ' . number_format(strlen($luPhoto)) . '-byte logo: a ZIP with both - status ' . $luBulk['status'] . ' ' . substr(str_replace("\n", ' | ', $luManifest), -60));

// ✂️ M2: an item whose own logo is over 2000 pixels.
$luWide = imagecreatetruecolor(2100, 300);
imagefill($luWide, 0, 0, imagecolorallocate($luWide, 20, 90, 160));
ob_start();
imagepng($luWide);
$luWideUri = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
$luMixed = luHttp('POST', $luBase . '/api/v1/bulk-generate', $luJar, [], (string) json_encode([
    'customization' => ['format' => 'png', 'size' => 300],
    'items' => [
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/bulk-wide'], 'customization' => ['logo' => 'upload', 'logo_data' => $luWideUri]],
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/bulk-plain']],
    ],
]), $luApiHeaders);
$luMixedManifest = '';
if ($luMixed['status'] === 200 && str_starts_with($luMixed['body'], "PK\x03\x04")) {
    $luZipFile = (string) tempnam(sys_get_temp_dir(), 'cuercode_it_lu_zip_');
    file_put_contents($luZipFile, $luMixed['body']);
    $luZip = new \ZipArchive();
    if ($luZip->open($luZipFile) === true) {
        $luMixedManifest = (string) $luZip->getFromName('manifest.txt');
        $luZip->close();
    }
    @unlink($luZipFile);
}
luCheck('D', str_contains($luMixedManifest, '[001] FAILED  type=url  reason=Logo refused (LOGO_TOO_LARGE): The logo picture is 2100 x 300 pixels.') && str_contains($luMixedManifest, '[002] OK'), 'M2: an item with a 2100-pixel logo is a FAILED line saying why; the next item is made - ' . substr(str_replace("\n", ' | ', $luMixedManifest), 0, 260));

// ==============================================================================
// E. "Download my data" is complete, or an error
// ==============================================================================
echo PHP_EOL . 'E. #208 M3: "Download my data" when one part cannot be read' . PHP_EOL;
// 🔑 The member has one API key (its secret is never in the download).
$luKeyHash = hash('sha256', 'test-key-' . bin2hex(random_bytes(8)));
$luInsertKey = $luServer->prepare("INSERT INTO `tblAPIKeys` (`apiKeyHash`, `apiKeyPrefix`, `apiKeyName`, `userID`, `permissions`) VALUES (?, 'cuercode_ab', 'Download test key', ?, JSON_ARRAY('generate'))");
$luInsertKey->bind_param('si', $luKeyHash, $luMemberId);
$luInsertKey->execute();
$luInsertKey->close();
$luPageWhole = luHttp('GET', $luBase . '/account/export/', $luMemberJar);
$luPageDoc = json_decode($luPageWhole['body'], true);
luCheck('E', $luPageWhole['status'] === 200 && is_array($luPageDoc) && isset($luPageDoc['api_keys']) && count($luPageDoc['api_keys']) === 1, 'the /account/export/ page\'s download includes the member\'s API key (it never loaded the API-key reader, so "api_keys" was always empty) - status ' . $luPageWhole['status']);
$luExport = luHttp('GET', $luBase . '/api/v1/account/export', $luMemberJar, [], null, ['X-CSRF-Token: ' . $luMemberToken]);
luCheck('E', $luExport['status'] === 200 && is_array($luExport['json']) && isset($luExport['json']['data']['api_keys']), 'with everything readable: 200 and the whole download - status ' . $luExport['status']);
// 🔧 A table that EXISTS but cannot be read: a view over a table that has
//    since gone (error 1356). A missing table (1146) would not do: that
//    means "upgrade not applied yet", which is not a failed read.
$luServer->query('RENAME TABLE `tblAPIKeys` TO `tblAPIKeys_hidden_by_test`');
$luServer->query('CREATE VIEW `tblAPIKeys` AS SELECT * FROM `tblAPIKeys_hidden_by_test`');
$luServer->query('RENAME TABLE `tblAPIKeys_hidden_by_test` TO `tblAPIKeys_gone_by_test`');
$luBroken = luHttp('GET', $luBase . '/api/v1/account/export', $luMemberJar, [], null, ['X-CSRF-Token: ' . $luMemberToken]);
luCheck('E', $luBroken['status'] === 500 && ($luBroken['json']['error_code'] ?? '') === 'EXPORT_FAILED' && !str_contains($luBroken['body'], '"api_keys"'), 'with the API keys unreadable: GET /api/v1/account/export answers 500 EXPORT_FAILED (it used to be 200 with "api_keys": [] in a complete-looking file) - status ' . $luBroken['status']);
$luBrokenXml = luHttp('GET', $luBase . '/api/v1/account/export?format=xml', $luMemberJar, [], null, ['X-CSRF-Token: ' . $luMemberToken]);
luCheck('E', $luBrokenXml['status'] === 500 && str_contains($luBrokenXml['body'], 'EXPORT_FAILED'), '...the XML answer too - status ' . $luBrokenXml['status']);
$luBrokenPage = luHttp('GET', $luBase . '/account/export/', $luMemberJar);
luCheck('E', $luBrokenPage['status'] === 500 && !str_contains($luBrokenPage['body'], '"api_keys"'), '...and the /account/export/ page answers 500 with its plain message - status ' . $luBrokenPage['status']);
$luServer->query('DROP VIEW `tblAPIKeys`');
$luServer->query('RENAME TABLE `tblAPIKeys_gone_by_test` TO `tblAPIKeys`');
$luAgain = luHttp('GET', $luBase . '/api/v1/account/export', $luMemberJar, [], null, ['X-CSRF-Token: ' . $luMemberToken]);
luCheck('E', $luAgain['status'] === 200, 'once the table is back, the download works again - status ' . $luAgain['status']);

// ==============================================================================
// F. Picture formats are capped at 3,000 pixels
// ==============================================================================
echo PHP_EOL . 'F. #207, decision 0070: the picture-format cap over real HTTP' . PHP_EOL;
$luCapBody = (string) json_encode(['type' => 'url', 'input' => ['url' => 'https://cuercode.net/' . str_repeat('a', 497)], 'customization' => ['format' => 'png', 'size' => 4000, 'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME', 'logo' => 'upload', 'logo_data' => $luPhotoUri, 'logo_mime' => 'image/jpeg']]);
$luCap = luHttp('POST', $luBase . '/api/v1/generate', $luJar, [], $luCapBody, $luApiHeaders);
$luCapWidth = 0;
if (is_array($luCap['json']) && isset($luCap['json']['data']['image'])) {
    $luCapImage = (string) $luCap['json']['data']['image'];
    $luCapInfo = @getimagesizefromstring((string) base64_decode(substr($luCapImage, (int) strpos($luCapImage, ',') + 1), true));
    if (is_array($luCapInfo)) {
        $luCapWidth = (int) $luCapInfo[0];
    }
}
$luCapNotes = '';
if (is_array($luCap['json']) && isset($luCap['json']['data']['notes']) && is_array($luCap['json']['data']['notes'])) {
    $luCapNotes = implode(' ', $luCap['json']['data']['notes']);
}
luCheck('F', $luCap['status'] === 200 && $luCapWidth > 2500 && $luCapWidth <= 3100 && str_contains($luCapNotes, 'PNG pictures are made at most 3,000 pixels wide') && str_contains($luCapNotes, 'choose SVG or PDF'), 'a PNG asked for at 4000 with a 2 MB logo and a frame: 200, drawn at the cap (' . $luCapWidth . ' pixels with its frame) with the plain note - status ' . $luCap['status'] . ' ' . substr($luCap['body'], 0, 120));
$luSvgCap = luHttp('POST', $luBase . '/api/v1/generate', $luJar, [], (string) json_encode(['type' => 'url', 'input' => ['url' => 'https://cuercode.net/svg'], 'customization' => ['format' => 'svg', 'size' => 4000]]), $luApiHeaders);
luCheck('F', $luSvgCap['status'] === 200 && !isset($luSvgCap['json']['data']['notes']), 'an SVG asked for at 4000 is made with no note - status ' . $luSvgCap['status']);

// ==============================================================================
// G. Round twenty (#208): PATCH with a large logo, damaged pictures, other data addresses
// ==============================================================================
echo PHP_EOL . 'G. Round twenty: a saved code redrawn with a large logo; pictures that do not open; other data addresses' . PHP_EOL;
// 💾 M1: Logo member saves a code, then redraws it with a 1.5 MB logo.
$luSaved = luHttp('POST', $luBase . '/api/v1/generate', $luMemberJar, [], luRequest(null), ['X-CSRF-Token: ' . $luMemberToken]);
$luSavedUuid = '';
if (is_array($luSaved['json']) && isset($luSaved['json']['data']['uuid'])) {
    $luSavedUuid = (string) $luSaved['json']['data']['uuid'];
}
$luClaim = luHttp('POST', $luBase . '/api/v1/save', $luMemberJar, [], (string) json_encode(['uuid' => $luSavedUuid]), ['X-CSRF-Token: ' . $luMemberToken]);
$luLogo15 = luPhotoJpeg(1600, 1600, 1500000, 1600000);
$luPatchBody = (string) json_encode(['customization' => ['format' => 'png', 'size' => 600, 'logo' => 'upload', 'logo_data' => 'data:image/jpeg;base64,' . base64_encode($luLogo15), 'logo_mime' => 'image/jpeg']]);
$luPatch = luHttp('PATCH', $luBase . '/api/v1/qrcodes/' . $luSavedUuid, $luMemberJar, [], $luPatchBody, ['X-CSRF-Token: ' . $luMemberToken]);
luCheck('G', $luSavedUuid !== '' && strlen($luPatchBody) > 1900000 && $luPatch['status'] === 200, 'M1: PATCH /api/v1/qrcodes/{uuid} with a ' . number_format(strlen($luLogo15)) . '-byte logo (a ' . number_format(strlen($luPatchBody)) . '-byte request): 200 (was 413) - status ' . $luPatch['status'] . ' ' . substr($luPatch['body'], 0, 160));

// 🖼️ M3: a PNG with a good header and a damaged body is refused, not drawn as an empty square.
$luGoodPng = luNoisePng(20000);
$luBroken = substr($luGoodPng, 0, 64) . str_repeat("\x00", strlen($luGoodPng) - 64);
$luBrokenAnswer = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], luRequest('data:image/png;base64,' . base64_encode($luBroken)), $luApiHeaders);
luCheck('G', $luBrokenAnswer['status'] === 422 && ($luBrokenAnswer['json']['error_code'] ?? '') === 'LOGO_NOT_USABLE', 'M3: a PNG whose header is fine but whose picture is damaged: 422 LOGO_NOT_USABLE (was 200 with an empty square) - status ' . $luBrokenAnswer['status']);
$luGoodAnswer = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], luRequest('data:image/png;base64,' . base64_encode($luGoodPng)), $luApiHeaders);
luCheck('G', $luGoodAnswer['status'] === 200, 'M3: the same picture undamaged is drawn - status ' . $luGoodAnswer['status']);

// 🗣️ L1: another kind of data address is refused in plain words, not dropped.
foreach (['data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E', 'data:image/png;charset=utf-8;base64,' . base64_encode($luGoodPng), 'data:text/plain;base64,SGVsbG8='] as $luOther) {
    $luOtherAnswer = luHttp('POST', $luBase . '/api/v1/preview', $luJar, [], luRequest($luOther), $luApiHeaders);
    luCheck('G', $luOtherAnswer['status'] === 422 && ($luOtherAnswer['json']['error_code'] ?? '') === 'LOGO_NOT_USABLE' && str_contains((string) ($luOtherAnswer['json']['message'] ?? ''), 'data:image/<kind>;base64'), 'L1: ' . substr($luOther, 0, 36) . '...: 422 in plain words (was a code with no logo) - status ' . $luOtherAnswer['status']);
}

// ==============================================================================
// 🧹 Clean up and report
// ==============================================================================
$luServer->query('DROP DATABASE IF EXISTS `' . $luDbName . '`');
@unlink($luJar);
@unlink($luMemberJar);
$luLogText = (string) @file_get_contents($luServerLog);
@unlink($luServerLog);
@unlink($luServerLog . '.out');
if (str_contains($luLogText, 'Allowed memory size')) {
    luCheck('Z', false, 'the web server ran out of memory: ' . substr($luLogText, 0, 300));
}

echo PHP_EOL . 'Results:' . PHP_EOL;
$luAllPassed = true;
foreach ($luChecks as $luScenario => $luPassed) {
    if ($luPassed) {
        echo '  PASS  ' . $luScenario . PHP_EOL;
    } else {
        echo '  FAIL  ' . $luScenario . PHP_EOL;
        $luAllPassed = false;
    }
}
if ($luAllPassed) {
    exit(0);
}
exit(1);
