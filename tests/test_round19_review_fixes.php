<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-nineteen check findings (#208)
 * ==============================================================================
 *
 * Path: tests/test_round19_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), for the round-nineteen independent check
 * (.claude/plans/launch-round19-review-report.md):
 *
 *   M1  A logo up to the stated logo limit works end to end. The request
 *       limit for the routes that take a picture is worked out from the logo
 *       limit, so the two cannot disagree: the largest logo, written as JSON
 *       in the largest way (PHP's "\/" for "/"), fits. A body over the
 *       ordinary limit must be one picture with a short request (at most
 *       16,384 brackets and commas). Refusals are in plain words. A logo
 *       file over 2 MB is refused (422 LOGO_TOO_LARGE), never dropped. The
 *       browser shrinker tries smaller copies (WebP, a lower-quality JPEG,
 *       a JPEG only for a picture with no see-through pixel) until one fits.
 *       The same over real HTTP: tests/integration/logo_uploads_real_mysql.php.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#208)
 * @see         .claude/plans/launch-round19-review-report.md
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'node_runner.php';
requireLibraryAutoloader();
requireFn('fn_validation.php');
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();

$r19Public = CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR;

// ==============================================================================
// M1. The request limit is worked out from the logo limit
// ==============================================================================

// 📦 The largest logo: 2 MB of picture-like bytes (a compressed picture is
//    as varied as random bytes, so about one base64 character in 64 is a
//    "/"), sent the way PHP's json_encode() writes it by default ("/" as "\/").
mt_srand(208);
$r19LargestLogo = '';
while (strlen($r19LargestLogo) < CUERCODE_LOGO_MAX_DECODED_BYTES) {
    $r19LargestLogo .= pack('N', mt_rand());
}
$r19LargestLogo = substr($r19LargestLogo, 0, CUERCODE_LOGO_MAX_DECODED_BYTES);
$r19LargestRequest = (string) json_encode([
    'type' => 'url',
    'input' => ['url' => 'https://cuercode.net/' . str_repeat('a', 2000)],
    'customization' => ['format' => 'png', 'size' => 4000, 'logo' => 'upload', 'logo_mime' => 'image/png', 'frame_style' => 'banner-bottom', 'frame_label' => str_repeat('b', 120), 'logo_data' => 'data:image/png;base64,' . base64_encode($r19LargestLogo)],
]);
assertTrue(strlen($r19LargestLogo) === CUERCODE_LOGO_MAX_DECODED_BYTES && substr_count($r19LargestRequest, '\\/') > 30000, 'sanity: a logo of exactly 2 MB, its "/" written as "\\/" (' . number_format(strlen($r19LargestRequest)) . ' bytes)');
assertTrue(strlen($r19LargestRequest) > 2 * CUERCODE_API_ORDINARY_BODY_BYTES * 4, 'M1: such a request is far over the ordinary 256 KB limit (the website\'s photo logos were refused for this)');
assertTrue(strlen($r19LargestRequest) <= apiRequestBodyLimit(0, true), 'M1: the request limit of a route that takes a picture has room for the largest logo, however it is written (' . number_format(apiRequestBodyLimit(0, true)) . ' bytes)');
assertEquals(3211265, apiPictureRequestBodyBytes(), 'M1: that limit is the logo limit as text, an eighth more, and 64 KB (about 3.1 MB)');
assertEquals(CUERCODE_API_ORDINARY_BODY_BYTES, apiRequestBodyLimit(0, false), 'M1: every other route keeps the ordinary 256 KB');
assertEquals(100000, apiRequestBodyLimit(100000, false), '...or the Global Admin\'s own setting');
assertEquals(apiPictureRequestBodyBytes(), apiRequestBodyLimit(100000, true), 'M1: a smaller setting never takes away the room for the largest logo');
assertEquals(8000000, apiRequestBodyLimit(8000000, true), '...and a larger setting is kept');
assertFalse(apiRequestBodyHasTooManyParts($r19LargestRequest, CUERCODE_API_ORDINARY_BODY_BYTES), 'M1: the largest real request is one picture with a short request');
assertFalse(apiRequestBodyHasTooManyParts('[' . rtrim(str_repeat('0,', 100000), ',') . ']', CUERCODE_API_ORDINARY_BODY_BYTES), 'M1: a body within 256 KB is never refused for its pieces (as before)');
assertTrue(apiRequestBodyHasTooManyParts('[' . rtrim(str_repeat('0,', 200000), ',') . ']', CUERCODE_API_ORDINARY_BODY_BYTES), 'M1: a 400 KB body of 200,000 tiny pieces is refused (decoding 3 MB of them costs 32 MB)');
assertEquals(['256 KB', '2 MB', '3.1 MB'], [qrPlainBytes(262144), qrPlainBytes(2097152), qrPlainBytes(apiPictureRequestBodyBytes())], 'M1: sizes are said in plain words');
assertEquals('What you sent is too large: the most this accepts is 256 KB.', apiRequestTooLargeMessage(262144, false), 'M1: the refusal says the limit in plain words (it used to say "262144 bytes")');
assertContains('room for one logo or picture of up to 2 MB', apiRequestTooLargeMessage(apiPictureRequestBodyBytes(), true), '...and, where a picture is taken, how large a picture fits');

// 🔀 The router uses it for exactly the routes that take a picture.
$r19Router = (string) file_get_contents($r19Public . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php');
// 🧾 Round twenty, M1: the route table itself is LOADED (a text search
//    found 'carriesPicture' where the router never reads it, inside the
//    PATCH route's requiredScope list). Only the route-level key counts.
$r19RoutesStart = (int) strpos($r19Router, '$routes = [');
$r19RoutesText  = substr($r19Router, $r19RoutesStart + strlen('$routes = '), (int) strpos($r19Router, "\n];", $r19RoutesStart) - $r19RoutesStart - strlen('$routes = ') + 2);
$r19Routes = eval('return ' . $r19RoutesText . ';');
$r19PictureRoutes = [];
foreach ((array) $r19Routes as $r19Route) {
    if (isset($r19Route['carriesPicture']) && $r19Route['carriesPicture'] === true) {
        $r19PictureRoutes[] = (string) $r19Route['pattern'];
    }
    if (isset($r19Route['requiredScope']) && is_array($r19Route['requiredScope'])) {
        assertFalse(array_key_exists('carriesPicture', $r19Route['requiredScope']), 'round twenty M1: "carriesPicture" is never inside a requiredScope list (' . (string) $r19Route['pattern'] . ')');
    }
}
sort($r19PictureRoutes);
assertEquals(['account/profile', 'bulk-generate', 'generate', 'preview', 'qrcodes/{uuid}'], $r19PictureRoutes, 'M1: the routes that take a logo or profile picture are marked (and only those)');
assertContains('$maxBodyBytes        = apiRequestBodyLimit($configuredBodyBytes, $routeCarriesPicture);', $r19Router, 'M1: the router works its limit out from the logo limit');
assertTrue(strpos($r19Router, "(int) \$_SERVER['CONTENT_LENGTH'] > \$maxBodyBytes") < strpos($r19Router, "\$rawInput = file_get_contents('php://input', false, null, 0, \$maxBodyBytes + 1);"), 'M1: a body the sender says is too large is refused before it is read into memory (and, round twenty L5, at most one byte past the limit is ever read)');
assertContains('apiRequestBodyHasTooManyParts($rawInput, $ordinaryBodyBytes)', $r19Router, 'M1: a large body of tiny pieces is refused');
assertContains("unset(\$rawInput);", $r19Router, 'M1: the text is let go once decoded');
assertContains('handleBulkGenerate($auth, $requestBody);', $r19Router, 'M1: bulk generation is given the decoded body (not read and decoded a second time)');
assertFalse(str_contains($r19Router, "'Request body too large. Maximum allowed size is '"), 'M1: the technical "262144 bytes" message is gone');

// 📏 A logo file over 2 MB is refused in plain words (it could not arrive
//    through 256 KB; now it can, and it used to be left out without a word).
$r19Over = rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode(str_repeat('x', 2097152 + 52000))]);
assertEquals('The logo file is 2.05 MB. The largest allowed is 2 MB. Make it smaller and try again (the website does this for you when JavaScript is on), or use an SVG logo.', $r19Over, 'M1: a logo file of 2.05 MB is refused, saying both sizes (rounded up, never "2 MB" for a file over 2 MB)');
assertEquals(null, rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"></svg>')]), 'M1: a small logo is not refused for its bytes');
assertEquals('LOGO_TOO_LARGE', qrPrepareCustomization(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode(str_repeat('x', 2097153))])['errorCode'], 'M1: POST /generate and the no-JavaScript form refuse it with 422 LOGO_TOO_LARGE');

// 📄 Documented.
$r19OpenApi = (string) file_get_contents($r19Public . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json');
assertTrue(is_array(json_decode($r19OpenApi, true)), 'openapi.json is valid JSON');
assertContains('about 3.1 MB, 3,211,265 bytes', $r19OpenApi, 'M1: the API description gives the picture routes\' limit');
assertContains('at most 16,384 brackets and commas', $r19OpenApi, '...and the rule for large bodies');

// ==============================================================================
// M1. The browser shrinker tries smaller copies until one fits
// ==============================================================================
$r19Node = testNodeBinary();
if ($r19Node === '') {
    assertTrue(true, 'NOTE: Node.js was not found, so the shrinker checks were skipped here (they run where Node.js is installed, including GitHub\'s ubuntu-latest runners)');
} else {
    $r19Harness = <<<'JS'
'use strict';
const source = require('fs').readFileSync(process.argv[2], 'utf8');
function base64Of(bytes) { return 'A'.repeat(Math.ceil(bytes / 3) * 4); }
function run(file, picture, canvasSays) {
  const tried = [];
  const window = {
    createImageBitmap: () => Promise.resolve({ width: picture.w, height: picture.h, close: () => {} }),
    Image: function () {},
    document: { createElement: () => {
      const canvas = { width: 0, height: 0 };
      canvas.getContext = () => ({
        drawImage: () => {},
        getImageData: () => { const data = new Uint8ClampedArray(16).fill(255); if (canvasSays.seeThrough) { data[7] = 0; } return { data }; }
      });
      canvas.toDataURL = (type, quality) => {
        tried.push(type + (type === 'image/png' ? '' : ' ' + quality));
        if (type === 'image/webp' && !canvasSays.webp) { return 'data:image/png;base64,' + base64Of(canvasSays.png); }
        const bytes = canvasSays[type.slice(6) + (type === 'image/png' ? '' : String(quality))];
        return 'data:' + type + ';base64,' + base64Of(bytes === undefined ? 9e9 : bytes);
      };
      return canvas;
    } }
  };
  global.FileReader = function () {};
  new Function('window', source)(window);
  return new Promise((resolve) => window.CueRCodeLogoShrink.prepare(file, { maxSide: 2000, maxBytes: 2097152 }, (answer) => resolve({ ok: answer.ok, mime: answer.mime, message: answer.message, tried })));
}
(async () => {
  const MB = 1048576;
  const out = {};
  // An 8000 x 8000 photo saved as PNG: its 2000-pixel PNG is 6 MB.
  out.webp = await run({ name: 'p.png', type: 'image/png', size: 57 * MB }, { w: 8000, h: 8000 }, { png: 6 * MB, webp: true, 'webp0.92': 0.7 * MB });
  // The same in a browser that cannot make WebP: no see-through pixel, so a JPEG.
  out.jpegForOpaque = await run({ name: 'p.png', type: 'image/png', size: 57 * MB }, { w: 8000, h: 8000 }, { png: 6 * MB, webp: false, 'jpeg0.92': 2.5 * MB, 'jpeg0.85': 1.6 * MB });
  // A see-through logo in such a browser: never a JPEG; refused in plain words.
  out.seeThrough = await run({ name: 'l.png', type: 'image/png', size: 30 * MB }, { w: 6000, h: 6000 }, { png: 6 * MB, webp: false, seeThrough: true, 'jpeg0.92': 1 * MB });
  // A large JPEG photo whose 0.92 copy is over 2 MB: a lower quality is used.
  out.jpegQuality = await run({ name: 'p.jpg', type: 'image/jpeg', size: 10 * MB }, { w: 8000, h: 8000 }, { 'jpeg0.92': 2.4 * MB, 'jpeg0.85': 1.9 * MB });
  console.log(JSON.stringify(out));
})();
JS;
    $r19Run = testRunNodeScript($r19Node, $r19Harness, [$r19Public . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-logo-shrink.js']);
    $r19Out = json_decode($r19Run['out'], true);
    assertTrue(is_array($r19Out), 'the shrinker ran under Node.js (' . substr($r19Run['err'] . $r19Run['out'], 0, 300) . ')');
    if (is_array($r19Out)) {
        assertEquals([true, 'image/webp', ['image/png', 'image/webp 0.92']], [$r19Out['webp']['ok'], $r19Out['webp']['mime'], $r19Out['webp']['tried']], 'M1: an 8000 x 8000 photo saved as PNG (6 MB at 2000 pixels) is sent as a WebP copy that fits, keeping see-through parts');
        assertEquals([true, 'image/jpeg', ['image/png', 'image/webp 0.92', 'image/webp 0.8', 'image/webp 0.6', 'image/jpeg 0.92', 'image/jpeg 0.85']], [$r19Out['jpegForOpaque']['ok'], $r19Out['jpegForOpaque']['mime'], $r19Out['jpegForOpaque']['tried']], 'M1: in a browser that cannot make WebP, a picture with no see-through pixel is sent as a JPEG that fits (it used to be refused)');
        assertEquals(false, $r19Out['seeThrough']['ok'], 'M1: a picture WITH see-through pixels is never made a JPEG (decision 0068 keeps see-through parts)...');
        assertFalse(in_array('image/jpeg 0.92', $r19Out['seeThrough']['tried'], true), '...no JPEG copy is even made');
        assertContains('is still larger than 2 MB. Please choose a simpler or smaller picture.', (string) $r19Out['seeThrough']['message'], '...and the visitor is told in plain words');
        assertEquals([true, 'image/jpeg', ['image/jpeg 0.92', 'image/jpeg 0.85']], [$r19Out['jpegQuality']['ok'], $r19Out['jpegQuality']['mime'], $r19Out['jpegQuality']['tried']], 'M1: a JPEG photo whose first copy is over 2 MB is sent at a lower quality that fits (it used to be refused)');
    }
}

// ==============================================================================
// M3. "Download my data" answers an error when any part cannot be read
// ==============================================================================

/**
 * 🧪 Make a member's data download in a separate PHP, with the REAL readers
 *    (fn_api_account.php, fn_api_keys.php, fn_oauth.php,
 *    fn_dynamic_qr_member.php, fn_link_checks.php...) and a stand-in
 *    database that holds one subscription and one dynamic code (so every
 *    part is read) and refuses every read that names $r19FailTable.
 *
 * @param string $r19FailTable A table name ('' for none)
 * @param string $r19Format    'json' (the buffered download) or 'xml' (the XML answer's collection)
 * @return array{complete: bool, said: string}
 */
function r19RunExport(string $r19FailTable, string $r19Format = 'json'): array
{
    $r19Child = testTempPath('cuercode_r19_export_', '.php');
    file_put_contents($r19Child, '<?php' . PHP_EOL
        . 'require ' . var_export(CUERCODE_TEST_REPO_ROOT . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
        . '$GLOBALS["r19Fail"] = ' . var_export($r19FailTable, true) . ';' . PHP_EOL
        . <<<'PHPCHILD'
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if ($GLOBALS['r19Fail'] !== '' && str_contains($sql, '`' . $GLOBALS['r19Fail'] . '`')) {
        throw new \RuntimeException('stand-in: ' . $GLOBALS['r19Fail'] . ' cannot be read');
    }
    $rows = [];
    if (str_contains($sql, 'INFORMATION_SCHEMA`.`COLUMNS')) {
        $rows = [['found' => count($params) - 1]];
    } elseif (str_contains($sql, 'INFORMATION_SCHEMA`.`TABLES')) {
        $rows = [['found' => count($params)]];
    } elseif (str_contains($sql, 'FROM `tblSubscriptions`')) {
        $rows = [['subscriptionID' => 3, 'planKey' => 'free', 'planName' => 'Free', 'status' => 'active', 'currentPeriodStart' => null, 'currentPeriodEnd' => null, 'provider' => null, 'providerSubscriptionRef' => null, 'createdAt' => '2026-11-01 00:00:00', 'updatedAt' => '2026-11-01 00:00:00']];
    } elseif (str_contains($sql, 'FROM `tblQRRedirects` WHERE `ownerUserID`') && !str_contains($sql, "'automatic'")) {
        $rows = [['redirectID' => 9, 'redirectUUID' => '11111111-2222-4333-8444-555555555555', 'shortCode' => 'abc', 'syncState' => 'synced', 'lastSyncError' => null, 'qrID' => null, 'ownerUserID' => 7, 'ownerOrgID' => null, 'destinationURL' => 'https://example.com/', 'previousDestinationURL' => null, 'destinationUpdatedAt' => null, 'updatedByUserID' => 7, 'isActive' => 1, 'disabledReason' => null, 'suspendedAt' => null, 'suspendedByUserID' => null, 'scheduledStartAt' => null, 'expiresAt' => null, 'isDualFunction' => 0, 'hitCount' => 0, 'createdAt' => '2026-11-01 00:00:00', 'updatedAt' => '2026-11-01 00:00:00', 'scanTotal' => 4, 'scanTotalAt' => null, 'erasureChoice' => null, 'erasureSwitchOffDueAt' => null, 'styled' => 1]];
    } elseif (str_contains($sql, 'SELECT `styleJSON`')) {
        $rows = [['styleJSON' => '{"fg_color":"#111111"}']];
    }
    return new class ($rows) {
        public int $affected_rows = 0;
        public function __construct(private array $rows)
        {
        }
        public function get_result()
        {
            return new class ($this->rows) {
                public function __construct(private array $rows)
                {
                }
                public function fetch_assoc()
                {
                    return array_shift($this->rows);
                }
                public function fetch_all($mode = 0)
                {
                    return $this->rows;
                }
            };
        }
        public function close()
        {
        }
    };
}
function logError($level, $message, $detail = '')
{
}
foreach (['fn_api_account.php', 'fn_api_keys.php', 'fn_oauth.php', 'fn_dynamic_qr_member.php', 'fn_link_checks.php'] as $r19File) {
    requireFn($r19File);
}
if ($argv[1] === 'xml') {
    $r19Before = function_exists('readFailureCount') ? readFailureCount() : 0;
    $r19Data = collectAccountExportData(7);
    $r19After = function_exists('readFailureCount') ? readFailureCount() : 0;
    echo json_encode(['complete' => $r19After === $r19Before, 'said' => substr(json_encode($r19Data), 0, 200)]);
} else {
    $r19Buffer = accountExportBuffered(7);
    $r19Text = '';
    if ($r19Buffer !== null) {
        $r19Text = (string) stream_get_contents($r19Buffer);
    }
    echo json_encode(['complete' => $r19Buffer !== null, 'said' => substr($r19Text, 0, 200)]);
}
PHPCHILD
    );
    $r19Out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r19Child) . ' ' . escapeshellarg($r19Format) . ' 2>&1');
    @unlink($r19Child);
    $r19Decoded = json_decode($r19Out, true);
    if (!is_array($r19Decoded)) {
        return ['complete' => true, 'said' => 'child said: ' . substr($r19Out, 0, 300)];
    }
    return $r19Decoded;
}

$r19Whole = r19RunExport('');
assertTrue($r19Whole['complete'] && str_contains((string) $r19Whole['said'], '"profile"'), 'M3: with every part readable the download is made (' . $r19Whole['said'] . ')');
foreach ([
    'tblUsers' => 'the profile',
    'tblQRCodes' => 'the saved codes',
    'tblUserSessions' => 'the sessions',
    'tblSubscriptions' => 'the subscriptions',
    'tblPayments' => 'a subscription\'s payments',
    'tblUserOAuth' => 'the linked sign-in accounts',
    'tblAPIKeys' => 'the API keys',
    'tblQRRedirects' => 'the dynamic codes (and their kept styles and logos)',
    'tblLinkCheckQueue' => 'a dynamic code\'s waiting link check',
    'tblDynamicCodeCoolingOff' => 'a dynamic code\'s cooling-off',
    'tblLinkReviewFlags' => 'the review flags',
    'INFORMATION_SCHEMA' => 'whether the database upgrades are there',
] as $r19Table => $r19Part) {
    $r19Partial = r19RunExport($r19Table);
    assertFalse($r19Partial['complete'], 'M3: when ' . $r19Part . ' cannot be read (' . $r19Table . '), there is no download (it used to be a complete-looking file without them): ' . $r19Partial['said']);
}
$r19Xml = r19RunExport('tblAPIKeys', 'xml');
assertFalse($r19Xml['complete'], 'M3: the XML answer notices it too');
$r19AccountFns = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
assertContains("if (readFailureCount() !== \$failuresBefore) {\n            if (function_exists('logError')) {\n                logError('error', 'Account export failed part-way; nothing was sent', 'A part could not be read from the database (XML)');", $r19AccountFns, 'M3: ...and GET /account/export answers it with 500 EXPORT_FAILED, as the JSON download does');

// ==============================================================================
// M2. Bulk generation and label sheets refuse a refused logo per item, plainly
// ==============================================================================

/**
 * 🖼️ A PNG data address of the given size (see-through background).
 *
 * @param int $r19Width
 * @param int $r19Height
 * @return string
 */
function r19Png(int $r19Width, int $r19Height): string
{
    $r19Image = imagecreatetruecolor($r19Width, $r19Height);
    imagesavealpha($r19Image, true);
    imagealphablending($r19Image, false);
    imagefill($r19Image, 0, 0, imagecolorallocatealpha($r19Image, 0, 0, 0, 127));
    imagefilledellipse($r19Image, intdiv($r19Width, 2), intdiv($r19Height, 2), intdiv($r19Width, 2), intdiv($r19Height, 2), imagecolorallocatealpha($r19Image, 30, 90, 160, 0));
    ob_start();
    imagepng($r19Image);

    return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
}

/**
 * 🧪 Run handleBulkGenerate() in a separate PHP (it streams its answer and
 *    exits) and give back what it printed.
 *
 * @param array<string, mixed> $r19Request
 * @return string
 */
function r19RunBulk(array $r19Request): string
{
    $r19Child = testTempPath('cuercode_r19_bulk_', '.php');
    $r19Data  = testTempPath('cuercode_r19_bulk_', '.json');
    file_put_contents($r19Data, (string) json_encode($r19Request));
    file_put_contents($r19Child, '<?php' . PHP_EOL
        . 'require ' . var_export(CUERCODE_TEST_REPO_ROOT . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
        . 'requireLibraryAutoloader(); requireFn("fn_response.php"); requireFn("fn_validation.php"); requireFn("fn_api_generate.php"); requireFn("fn_api_bulk.php");' . PHP_EOL
        . 'handleBulkGenerate(["method" => "anonymous"], json_decode((string) file_get_contents(' . var_export($r19Data, true) . '), true));' . PHP_EOL);
    $r19Out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r19Child) . ' 2>/dev/null');
    @unlink($r19Child);
    @unlink($r19Data);

    return $r19Out;
}

/**
 * 📦 The manifest inside a bulk ZIP ('' when it is not a ZIP).
 *
 * @param string $r19Zip
 * @return string
 */
function r19Manifest(string $r19Zip): string
{
    if (!str_starts_with($r19Zip, "PK\x03\x04")) {
        return '';
    }
    $r19File = testTempPath('cuercode_r19_zip_', '.zip');
    file_put_contents($r19File, $r19Zip);
    $r19Archive = new \ZipArchive();
    $r19Text = '';
    if ($r19Archive->open($r19File) === true) {
        $r19Text = (string) $r19Archive->getFromName('manifest.txt');
        $r19Archive->close();
    }
    @unlink($r19File);

    return $r19Text;
}

$r19BigLogo = r19Png(2100, 900);
$r19SmallLogo = r19Png(300, 300);
$r19ZipManifest = r19Manifest(r19RunBulk([
    'customization' => ['format' => 'png', 'size' => 300, 'logo' => 'upload', 'logo_data' => $r19BigLogo, 'logo_mime' => 'image/png'],
    'items' => [
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/a']],
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/b'], 'customization' => ['logo_data' => $r19SmallLogo]],
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/c'], 'customization' => ['logo_data' => 'data:image/png;base64,' . base64_encode('this is not a picture')]],
    ],
]));
assertContains('[001] FAILED  type=url  reason=Logo refused (LOGO_TOO_LARGE): The logo picture is 2100 x 900 pixels. The largest allowed is 2000 pixels wide or high.', $r19ZipManifest, 'M2: a bulk item whose logo is over 2000 pixels is a FAILED line saying why (it used to be made WITHOUT its logo and reported "OK")');
assertContains('[002] OK', $r19ZipManifest, 'M2: ...the next item, with a logo within the limit, is made as before');
assertContains('[003] FAILED  type=url  reason=Logo refused (LOGO_NOT_USABLE): The logo could not be read as a PNG, JPEG, GIF, WebP or SVG picture.', $r19ZipManifest, 'M2: a damaged logo fails its item in plain words too');
assertContains('Succeeded: 1  Failed: 2', $r19ZipManifest, 'M2: the totals count them as failed');

$r19Sheet = r19RunBulk([
    'customization' => ['format' => 'pdf', 'pdf_layout' => 'avery_5160', 'logo' => 'upload', 'logo_data' => $r19BigLogo],
    'items' => [
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/a']],
        ['type' => 'url', 'input' => ['url' => 'https://cuercode.net/b']],
    ],
]);
assertContains('BULK_AVERY_ALL_FAILED', $r19Sheet, 'M2: a label sheet whose every item has a refused logo answers 422 BULK_AVERY_ALL_FAILED...');
assertContains('Item 1: Logo refused (LOGO_TOO_LARGE): The logo picture is 2100 x 900 pixels.', $r19Sheet, '...and now says why, item by item (it used to say only "None of the requested items could be generated")');
$r19BulkSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_bulk.php');
assertContains("header('X-Bulk-Failed-Items: ' . implode(',', \$failedItems));", $r19BulkSource, 'M2: a label sheet with some items left off names them (X-Bulk-Failed-Items)');
assertContains('X-Bulk-Failed-Items', $r19OpenApi . (string) file_get_contents($r19Public . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json'), 'M2: documented in openapi.json');

// 🧐 The same refusal for a damaged or mislabelled logo everywhere else.
$r19Damaged = qrPrepareCustomization(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode("\x89PNG not really")]);
assertEquals([422, 'LOGO_NOT_USABLE'], [$r19Damaged['status'], $r19Damaged['errorCode']], 'M2: POST /generate refuses a damaged logo (422 LOGO_NOT_USABLE) instead of making the code without it');
$r19SvgAsPng = qrPrepareCustomization(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle cx="4" cy="4" r="3"/></svg>')]);
assertEquals('LOGO_NOT_USABLE', $r19SvgAsPng['errorCode'], 'M2: ...and an SVG sent as a PNG (the drawing refuses it)');
assertEquals(null, qrUploadedLogoRefusal(['logo' => 'upload', 'logo_data' => $r19SmallLogo]), 'M2: a good logo passes every check');
assertEquals(null, qrUploadedLogoRefusal(['logo' => 'upload', 'logo_data' => 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle cx="4" cy="4" r="3"/></svg>')]), 'M2: ...and so does a safe SVG');

// ==============================================================================
// L1. A late shrink result no longer replaces a later logo choice
// ==============================================================================
$r19Generator = (string) file_get_contents($r19Public . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js');
assertContains("if (thisChoice !== logoChoiceNumber) {\n                return;\n            }", $r19Generator, 'L1: a picture that finishes shrinking after another choice is dropped (checked in headless Edge: an 8000 x 8000 photo, then a site logo straight away - the old code ended with the photo, the new with the site logo)');
assertEquals(4, substr_count($r19Generator, 'logoChoiceNumber += 1;'), 'L1: every logo choice counts as the latest (an upload, a site logo, an emoji, "remove")');

// ==============================================================================
// L2. A kept dynamic style with a 2,001-4,096 pixel logo still applies
// ==============================================================================
requireFn('fn_dynamic_qr_member.php');
requireFn('fn_dynamic_qr_style.php');
$r19KeptLogo = r19Png(3000, 1500);
$r19Kept = dynamicQrStyleCustomization((string) json_encode(['logo' => 'upload', 'logo_data' => $r19KeptLogo, 'logo_size_pct' => 20, 'fg_color' => '#111111']), 'png');
assertTrue($r19Kept['styled'] === true && $r19Kept['problem'] === '', 'L2: a dynamic code whose kept style has a 3000 x 1500 logo (allowed before decision 0068) is still drawn in its style (it used to fall back to the plain style) - ' . $r19Kept['problem']);
$r19KeptUri = '';
if (isset($r19Kept['customization']['logo']) && is_string($r19Kept['customization']['logo'])) {
    $r19KeptUri = $r19Kept['customization']['logo'];
}
$r19KeptInfo = @getimagesizefromstring((string) base64_decode(substr($r19KeptUri, (int) strpos($r19KeptUri, ',') + 1), true));
assertTrue(is_array($r19KeptInfo) && $r19KeptInfo[0] === 2000 && $r19KeptInfo[1] === 1000 && $r19KeptInfo[2] === IMAGETYPE_PNG, 'L2: ...with its logo made 2000 x 1000 on the server (same shape), still a PNG');
$r19KeptImage = @imagecreatefromstring((string) base64_decode(substr($r19KeptUri, (int) strpos($r19KeptUri, ',') + 1), true));
assertTrue($r19KeptImage !== false && ((imagecolorat($r19KeptImage, 5, 5) >> 24) & 0x7F) === 127, 'L2: ...keeping its see-through parts');
$r19New = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => $r19KeptLogo], 'png');
assertEquals('LOGO_TOO_LARGE', $r19New['errorCode'], 'L2: a NEW style with such a logo is still refused (decision 0068: the browser shrinks, the API refuses)');
assertEquals(null, qrLogoShrinkDataUri('data:image/png;base64,' . base64_encode('not a picture at all'), 2000), 'L2: the server shrinker gives nothing back for something that is not a picture');
$r19Room = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -r ' . escapeshellarg('require ' . var_export(CUERCODE_FUNCTIONS_DIR . 'fn_qr_logo.php', true) . '; echo json_encode([qrMemoryRoomFor(1048576), qrMemoryRoomFor(4096 * 4096 * 4 * 2)]);') . ' 2>&1');
assertEquals('[true,false]', trim($r19Room), 'L2: with 128 MB, a 4096 x 4096 PNG (128 MB to open with GD built in, measured) is not even tried - the code is drawn in the plain style with the reason, never a blank "out of memory" error; a small picture has room');

// ==============================================================================
// L3. Asset versions come from the folder serving the page
// ==============================================================================
// 📌 A file name no other test asks for (cuercodeAssetUrl() remembers each
//    address for the rest of the run).
$r19Served = testTempPath('cuercode_r19_docroot_', '');
@unlink($r19Served);
mkdir($r19Served . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js', 0700, true);
file_put_contents($r19Served . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-round19-check.js', 'console.log("the alpha copy");');
$r19SavedRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
$_SERVER['DOCUMENT_ROOT'] = $r19Served;
requireFn('fn_assets.php');
assertEquals($r19Served . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-round19-check.js', cuercodeAssetFilePath('/assets/js/cuercode-round19-check.js'), 'L3: an alpha or beta copy\'s page fingerprints the script in ITS OWN folder (it used to read the live copy\'s file)');
assertEquals(cuercodeAssetFingerprint($r19Served . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-round19-check.js'), substr(cuercodeAssetUrl('/assets/js/cuercode-round19-check.js'), -12), 'L3: ...so the address changes when that copy\'s script changes');
assertContains('public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'css', cuercodeAssetFilePath('/assets/css/cuercode.css'), 'L3: a file that copy does not have falls back to the public folder, as before');
if ($r19SavedRoot === null) {
    unset($_SERVER['DOCUMENT_ROOT']);
} else {
    $_SERVER['DOCUMENT_ROOT'] = $r19SavedRoot;
}
@unlink($r19Served . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-round19-check.js');
@rmdir($r19Served . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js');
@rmdir($r19Served . DIRECTORY_SEPARATOR . 'assets');
@rmdir($r19Served);

// ==============================================================================
// Wording and documentation notes
// ==============================================================================
$r19Page = (string) file_get_contents($r19Public . 'index.php');
assertFalse(str_contains($r19Page, 'at most 2 MB'), 'wording: the generator page no longer writes the logo limit as a second "2 MB"; it says the one number (qrPlainBytes())');
assertFalse(str_contains((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php'), 'at most 2 MB'), 'wording: ...nor does the no-JavaScript form\'s logo check');
$r19SmallPng = (string) base64_decode(substr($r19SmallLogo, strlen('data:image/png;base64,')), true);
$r19NoScript = noScriptGeneratorRawCustomization(['qr_type' => 'url'], $r19SmallPng . str_repeat("\0", 2097152 + 52000 - strlen($r19SmallPng)), UPLOAD_ERR_OK, '#000000');
assertContains('The logo file is 2.05 MB. The largest allowed is 2 MB.', (string) $r19NoScript['error'], 'wording: the no-JavaScript form says how large the file is');
assertContains('The `message` of every answer is plain text', (string) file_get_contents($r19Public . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json'), 'documentation: the API says its messages are plain text (escape them before showing them in a page)');
assertContains('RewriteRule ^favicon\.ico$ assets/img/branding/favicon.ico [L]', (string) file_get_contents($r19Public . '.htaccess'), 'the browser\'s own /favicon.ico request is answered (checked on Apache 2.4 in Docker: 200, the site icon)');
assertContains('alpha             ->  <service folder>/alpha/', (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . '.github' . DIRECTORY_SEPARATOR . 'workflows' . DIRECTORY_SEPARATOR . 'deploy.yml'), 'documentation: deploy.yml says each branch has its own full copy (#210 P2 replaced the shared private folders this check used to warn about)');
