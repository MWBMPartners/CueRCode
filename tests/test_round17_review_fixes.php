<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-seventeen check findings, fixed (#206)
 * ==============================================================================
 *
 * Path: tests/test_round17_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), for the findings of the independent check
 * of 504ca21..c41df6a (.claude/plans/launch-round17-review-report.md). M1
 * (old cached scripts) has its own file, tests/test_asset_versions.php.
 *
 *   M2  An SVG logo that states its width and height is taken on PHP 8.5
 *       and 8.6 exactly as on PHP 8.4 (from 8.5, PHP's picture-measuring
 *       function also recognises SVG, and the old code then refused it or
 *       left it out without a word). A file SENT as a PNG that is really an
 *       SVG is still refused. Run this file on PHP 8.4 and on 8.5 or later.
 *
 *   M3  The no-JavaScript generator form has the same limit as the
 *       generator's script calls to the programming interface (per minute
 *       and per day, per visitor address, in the same log), checked
 *       BEFORE anything is drawn; over the limit the visitor gets a plain
 *       "wait a little" and status 429. Proved with a stand-in database in a
 *       separate PHP process (so nothing here is affected).
 *
 *   L1  "Download my data": a part that cannot be written as JSON is no
 *       longer written as `null` (bad text bytes are replaced; anything
 *       else stops the download), and the download is made in full before
 *       anything is sent, so a failure part-way is an error answer, never a
 *       cut-off file sent as "200 OK". Proved with stand-ins in separate
 *       PHP processes.
 *
 *   L2  The no-JavaScript generator always answers, in plain words: a form
 *       too large for the server, an out-of-date form token and a missing
 *       generator each get a message (they showed nothing); a check's
 *       message is escaped once, not twice (colour "x" used to show as
 *       &amp;quot;); a QR library message ("code length overflow ...") is
 *       never shown, a plain reason is.
 *
 *   L3  A one-line note about a setting sits directly above that setting:
 *       no one-line doc-comment note is followed straight away by another
 *       note (the one about the widest drawn logo had been pushed away from it
 *       by a new block). Checked in every site code file.
 *
 *   Older findings from the same list:
 *     - an XML data download is named ".xml", not ".json";
 *     - changing the QR version refreshes the preview;
 *     - the tests leave no files in the temporary folder (tempnam()'s empty
 *       file and the test session's file used to stay behind, about twenty
 *       a run): checked by running a sample of the tests that did.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#206)
 * @see         .claude/plans/launch-round17-review-report.md
 */

requireFn('fn_validation.php');
requireFn('fn_qr_logo.php');
requireFn('fn_api_generate.php');

// ==============================================================================
// M2. SVG logos on PHP 8.5 and 8.6
// ==============================================================================

// 📐 An SVG that states its size: from PHP 8.5 getimagesizefromstring()
//    measures it (IMAGETYPE_SVG); before that it returned false.
$r17SizedSvg = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL
    . '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
    . '<circle cx="32" cy="32" r="30" fill="#2c7a7b"/></svg>';
$r17Measured = @getimagesizefromstring($r17SizedSvg);
if (defined('IMAGETYPE_SVG')) {
    assertTrue(is_array($r17Measured) && $r17Measured[2] === IMAGETYPE_SVG, 'sanity (PHP ' . PHP_VERSION . '): this PHP measures an SVG that states its size, the case M2 is about');
} else {
    assertFalse($r17Measured, 'sanity (PHP ' . PHP_VERSION . '): this PHP does not measure SVG; the same answers are expected anyway');
}

assertEquals('image/svg+xml', detectEmbeddableLogoMime($r17SizedSvg), 'M2 (PHP ' . PHP_VERSION . '): an SVG logo that states its size is recognised as SVG');
assertEquals('image/svg+xml', detectEmbeddableLogoMime('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"></svg>'), 'M2: ...and one that does not, as before');
// 📌 IMAGETYPE_SVG is 21 on PHP 8.5 and later (the constant does not exist before).
assertEquals(null, qrLogoRasterMime([64, 64, 21, 'width="64" height="64"']), 'M2: an "SVG" answer from the measuring function is not a raster kind');
assertEquals('image/png', qrLogoRasterMime([1, 1, IMAGETYPE_PNG]), 'M2: a PNG answer is');
assertEquals(null, qrLogoRasterMime(false), 'M2: no answer is not a raster kind');

// 📝 The no-JavaScript form takes it (it was "must be a PNG, JPEG, GIF, WebP or SVG picture").
$r17Form = noScriptGeneratorRawCustomization(['qr_type' => 'url'], $r17SizedSvg, UPLOAD_ERR_OK, '#000000');
assertEquals(null, $r17Form['error'], 'M2 (PHP ' . PHP_VERSION . '): the no-JavaScript form accepts an SVG logo that states its size');
assertEquals('image/svg+xml', $r17Form['raw']['logo_mime'] ?? '', 'M2: ...as an SVG');

// 🖼️ An SVG code embeds it (it was left out without a word).
$r17LogoFile = tempnam(sys_get_temp_dir(), 'cuercode_r17_');
if (is_string($r17LogoFile)) {
    file_put_contents($r17LogoFile, $r17SizedSvg);
    $r17Base = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200"><rect width="200" height="200" fill="#ffffff"/></svg>';
    $r17WithLogo = overlayLogoOnSVG($r17Base, $r17LogoFile, ['size_pct' => 20]);
    @unlink($r17LogoFile);
    assertContains('data:image/svg+xml;base64,', $r17WithLogo, 'M2 (PHP ' . PHP_VERSION . '): an SVG code embeds an SVG logo that states its size');
}

// 🚫 A file SENT as a PNG that is really an SVG is still refused (on PHP 8.4
//    getimagesize() could not read it; from 8.5 it reads it as an SVG).
$r17SavedAsPng = saveBase64LogoToTemp('data:image/png;base64,' . base64_encode($r17SizedSvg));
if (is_string($r17SavedAsPng)) {
    @unlink($r17SavedAsPng);
}
assertEquals(null, $r17SavedAsPng, 'M2 (PHP ' . PHP_VERSION . '): an SVG sent as a PNG is refused, not kept as a ".png" that drawing then drops');

// ✅ A real SVG sent as an SVG is kept (and removed again here).
$r17SavedAsSvg = saveBase64LogoToTemp('data:image/svg+xml;base64,' . base64_encode($r17SizedSvg));
assertTrue(is_string($r17SavedAsSvg) && str_ends_with($r17SavedAsSvg, '.svg'), 'M2: an SVG sent as an SVG is kept as an SVG');
if (is_string($r17SavedAsSvg)) {
    @unlink($r17SavedAsSvg);
}

// ==============================================================================
// M3. A limit for the no-JavaScript generator
// ==============================================================================

// 🧪 A separate PHP with a stand-in database: dbQuery() counts what was
//    written, and the counting queries answer with that number.
$r17RateChild = tempnam(sys_get_temp_dir(), 'cuercode_r17_');
$r17RateOut   = '';
if (is_string($r17RateChild)) {
    file_put_contents($r17RateChild, '<?php' . PHP_EOL . <<<'PHPCHILD'
$GLOBALS['r17Written'] = [];
$GLOBALS['r17Config']  = ['api_rate_limit_csrf_per_min' => 3, 'api_rate_limit_csrf_per_day' => 1000];
function getConfig($key, $default = null)
{
    if (array_key_exists($key, $GLOBALS['r17Config'])) {
        return $GLOBALS['r17Config'][$key];
    }
    return $default;
}
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if (str_starts_with($sql, 'INSERT')) {
        $GLOBALS['r17Written'][] = $params;
    }
    return new class (count($GLOBALS['r17Written'])) {
        public function __construct(private int $count)
        {
        }
        public function get_result()
        {
            return new class ($this->count) {
                public function __construct(private int $count)
                {
                }
                public function fetch_assoc()
                {
                    return ['requestCount' => $this->count];
                }
            };
        }
        public function close()
        {
        }
    };
}
PHPCHILD
        . PHP_EOL . 'require ' . var_export(CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php', true) . ';' . PHP_EOL
        . '$answers = [];' . PHP_EOL
        . 'for ($i = 0; $i < 5; $i++) { $answers[] = generatorFormRateCheck("203.0.113.9"); }' . PHP_EOL
        . 'echo json_encode(["answers" => $answers, "written" => $GLOBALS["r17Written"], "limits" => apiCsrfRateLimits()]);' . PHP_EOL);
    $r17RateOut = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r17RateChild) . ' 2>&1');
    @unlink($r17RateChild);
}
$r17Rate = json_decode($r17RateOut, true);
assertTrue(is_array($r17Rate), 'M3 set-up: the stand-in run answered (' . substr($r17RateOut, 0, 200) . ')');
if (is_array($r17Rate)) {
    assertEquals(['perMin' => 3, 'perDay' => 1000], $r17Rate['limits'], 'M3: the limits are the API\'s website-call settings (api_rate_limit_csrf_per_min / _per_day)');
    $r17Allowed = [];
    foreach ($r17Rate['answers'] as $r17Answer) {
        $r17Allowed[] = $r17Answer['allowed'];
    }
    assertEquals([true, true, true, false, false], $r17Allowed, 'M3: with a limit of 3 a minute, the fourth and fifth codes are refused');
    assertEquals(60, $r17Rate['answers'][3]['retryAfter'], 'M3: ...with "try again in 60 seconds"');
    assertEquals(3, count($r17Rate['written']), 'M3: only the allowed requests are written to the log');
    assertEquals([null, '203.0.113.9', 'generate-form'], $r17Rate['written'][0], 'M3: ...in the same log as the script calls, by visitor address, as "generate-form"');
}

// 📄 The generator page asks before it draws anything, and says so plainly.
$r17Index = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'index.php');
$r17RateAt = strpos($r17Index, '$noScriptRate = generatorFormRateCheck(getClientIP());');
$r17DrawAt = strpos($r17Index, '$generatedResult = generateQRCode($postType, $inputData, $noScriptPrepared[\'customization\'], true, null, null, true);');
assertTrue($r17RateAt !== false && $r17DrawAt !== false && $r17RateAt < $r17DrawAt, 'M3: the no-JavaScript form checks the limit before any code is drawn');
assertContains("if (!\$noScriptRate['allowed']) {\n            http_response_code(429);", $r17Index, 'M3: over the limit the answer is status 429');
assertContains('Please wait a little and try again.', $r17Index, 'M3: ...with a plain message');
$r17Auth = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php');
assertContains("\$result['rateLimits']    = apiCsrfRateLimits();", $r17Auth, 'M3: the API\'s website calls read their limits from the same place');

// ==============================================================================
// L1. "Download my data" is complete, or an error
// ==============================================================================

/**
 * 🧪 Run accountExportBuffered() in a separate PHP whose stand-in database
 *    answers "nothing" and whose dynamic codes are the given PHP code (a
 *    generator body). Returns what the child printed, decoded.
 *
 * @param string $r17CodesBody PHP statements for the stand-in code list (yield ...)
 * @return array<string, mixed>|null
 */
function r17RunExport(string $r17CodesBody): ?array
{
    $r17File = tempnam(sys_get_temp_dir(), 'cuercode_r17_');
    if (!is_string($r17File)) {
        return null;
    }
    file_put_contents($r17File, '<?php' . PHP_EOL . <<<'PHPCHILD'
function dbQuery(string $sql, string $types = '', array $params = [])
{
    return new class {
        public function get_result()
        {
            return new class {
                public function fetch_assoc()
                {
                    return null;
                }
                public function fetch_all($mode = 0)
                {
                    return [];
                }
            };
        }
        public function close()
        {
        }
    };
}
$GLOBALS['r17Logged'] = [];
function logError($level, $message, $detail = '')
{
    $GLOBALS['r17Logged'][] = $message;
}
function dynamicQrMemberExportCodes($userID, $logos)
{
    return [];
}
function webLinkMemberExportEach($userID)
{
    yield from [];
}
function linkReviewFlagsForExport($userID)
{
    return [];
}
function dynamicQrMemberExportLogosEach($logos)
{
    yield from [];
}
PHPCHILD
        . PHP_EOL . 'function dynamicQrMemberExportCodesEach($userID, $logos) { ' . $r17CodesBody . ' }' . PHP_EOL
        . 'require ' . var_export(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php', true) . ';' . PHP_EOL
        . '$buffer = accountExportBuffered(7);' . PHP_EOL
        . '$text = null;' . PHP_EOL
        . 'if ($buffer !== null) { $text = stream_get_contents($buffer); fclose($buffer); }' . PHP_EOL
        . 'echo json_encode(["text" => $text, "logged" => $GLOBALS["r17Logged"]], JSON_INVALID_UTF8_SUBSTITUTE);' . PHP_EOL);
    $r17Out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r17File) . ' 2>&1');
    @unlink($r17File);
    $r17Decoded = json_decode($r17Out, true);
    if (!is_array($r17Decoded)) {
        return ['text' => null, 'logged' => ['child said: ' . substr($r17Out, 0, 300)]];
    }
    return $r17Decoded;
}

// ✅ All well: a complete JSON document.
$r17Good = r17RunExport('yield ["code" => "a"]; yield ["code" => "b"];');
$r17GoodDoc = json_decode((string) ($r17Good['text'] ?? ''), true);
assertTrue(is_array($r17GoodDoc) && count($r17GoodDoc['dynamic_qr_codes'] ?? []) === 2, 'L1: a working download is one complete JSON document with every code (' . json_encode($r17Good['logged'] ?? []) . ')');

// 🔤 Text that is not valid UTF-8 is kept (bad bytes replaced), not turned into null.
$r17BadText = r17RunExport('yield ["code" => "a", "label" => "caf\xE9"];');
$r17BadTextDoc = json_decode((string) ($r17BadText['text'] ?? ''), true);
assertEquals("caf\u{FFFD}", $r17BadTextDoc['dynamic_qr_codes'][0]['label'] ?? 'missing', 'L1: a label with a bad byte is kept, with the bad byte shown as a replacement character (it used to make the whole code "null")');

// 🚫 A part that cannot be written at all stops the download: no file.
$r17Nan = r17RunExport('yield ["code" => "a"]; yield ["code" => "b", "ratio" => NAN];');
assertTrue(is_array($r17Nan) && array_key_exists('text', $r17Nan) && $r17Nan['text'] === null, 'L1: a code that cannot be written as JSON gives no download at all (it used to be written as "null" in a file that looked complete)');
assertTrue(in_array('Account export failed part-way; nothing was sent', $r17Nan['logged'] ?? [], true), 'L1: ...and the reason is logged');

// 🚫 A failure part-way (here the third code) gives no file either.
$r17Midway = r17RunExport('yield ["code" => "a"]; yield ["code" => "b"]; throw new \RuntimeException("database went away");');
assertTrue(is_array($r17Midway) && array_key_exists('text', $r17Midway) && $r17Midway['text'] === null && $r17Midway['logged'] === ['Account export failed part-way; nothing was sent'], 'L1: a failure part-way gives no download (it used to send a cut-off file with "200 OK")');

// 📄 Both ways in answer with an error when that happens.
$r17ExportPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'account' . DIRECTORY_SEPARATOR . 'export' . DIRECTORY_SEPARATOR . 'index.php');
assertContains("\$exportBuffer = accountExportBuffered((int) \$currentUserId);\nif (\$exportBuffer === null) {\n    http_response_code(500);", $r17ExportPage, 'L1: the download page answers 500 with a plain message when the download could not be made');
assertFalse(str_contains($r17ExportPage, 'accountExportWrite((int) $currentUserId'), 'L1: the download page no longer writes straight to the visitor');
$r17AccountFns = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
assertContains("errorResponse('Your data download could not be made just now. Please try again later.', 500, 'EXPORT_FAILED');", $r17AccountFns, 'L1: GET /api/v1/account/export answers 500 EXPORT_FAILED the same way');
assertFalse(str_contains($r17AccountFns, "return 'null';"), 'L1: no part is ever written as a silent "null"');

// ==============================================================================
// L2. The no-JavaScript generator always answers, in plain words
// ==============================================================================
requireLibraryAutoloader();
loadQRGenerationFunctions();

// 🔤 Escaped once: the message is plain text; the page escapes it.
$r17ColourError = (string) validateCustomization(['fg_color' => '"red"', 'size' => 400]);
assertContains('Invalid foreground colour: "red".', $r17ColourError, 'L2: a check\'s message is plain text (it was HTML-escaped here AND by the page, so a visitor saw &amp;quot;)');
assertFalse(str_contains($r17ColourError, '&quot;'), 'L2: ...with no HTML escape codes in it');
assertContains('&quot;red&quot;', htmlspecialchars($r17ColourError, ENT_QUOTES, 'UTF-8'), 'L2: escaped once by the page, a visitor sees "red" again');
assertContains('Input field "a<b" is too long.', (string) validateRequestFieldLengths(['input' => ['a<b' => str_repeat('x', CUERCODE_API_MAX_INPUT_FIELD_LEN + 1)]]), 'L2: the field-length message is plain text too');

// 🗣️ A library message is never shown to a visitor.
$r17Overflow = generateQRCode('text', ['text' => str_repeat('x', 500)], ['format' => 'png', 'size' => 200, 'version' => 1, 'ecc' => 'L']);
assertFalse($r17Overflow['success'], 'L2 set-up: 500 characters do not fit a version-1 code');
assertContains('overflow', (string) $r17Overflow['error'], 'L2: the full library reason is still kept for the log and the programming interface');
assertEquals('There is too much content for one QR code. Use shorter content, a lower error-correction level, or leave the QR version on automatic.', $r17Overflow['visitorError'], 'L2: a visitor is told plainly that there is too much content');
$r17NoUrl = generateQRCode('url', ['url' => ''], ['format' => 'png', 'size' => 200]);
assertTrue(is_string($r17NoUrl['visitorError']) && $r17NoUrl['visitorError'] !== '' && !str_contains($r17NoUrl['visitorError'], 'Failed to build'), 'L2: our own content check is shown in its own words (' . (string) $r17NoUrl['visitorError'] . ')');
assertEquals('The QR code could not be made with these settings. Please try different settings.', qrGenerationVisitorError(new \RuntimeException('GD: imagecreatetruecolor(): Argument #1 must be greater than 0'), 'drawing'), 'L2: any other library message becomes a plain sentence');
assertEquals('The PDF could not be made. Please try again, or choose PNG or SVG.', qrGenerationVisitorError(new \RuntimeException('FPDF error: x'), 'pdf'), 'L2: ...also for a PDF');
assertEquals('The content could not be turned into a QR code. Please check it and try again.', qrGenerationVisitorError(new \TypeError('Argument #2 ($x) must be of type array'), 'input'), 'L2: a PHP error while reading the content is not shown either');

// 📄 The page never stays silent, and shows the plain reason.
$r17Page = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'index.php');
assertContains("if (\$_SERVER['REQUEST_METHOD'] === 'POST' && empty(\$_POST) && isset(\$_SERVER['CONTENT_LENGTH']) && (int) \$_SERVER['CONTENT_LENGTH'] > 0) {\n    http_response_code(413);", $r17Page, 'L2: a form too large for the server is answered (413), not ignored');
assertContains("if (\$_SERVER['REQUEST_METHOD'] === 'POST' && !empty(\$_POST)) {", $r17Page, 'L2: any posted form is answered, with or without a type');
assertContains("if (!\$csrfValid) {\n        // 🛡️ #206 L2", $r17Page, 'L2: an out-of-date form token gets a message');
assertContains("'The QR code maker is not available just now. Please try again later.'", $r17Page, 'L2: a missing generator gets a message');
assertContains("\$generatedResult['error'] = \$noScriptVisitorError;", $r17Page, 'L2: a failed code shows the visitor\'s words, not the library\'s');
assertContains("echo htmlspecialchars(\$generatedResult['error'], ENT_QUOTES, 'UTF-8');", $r17Page, 'L2: ...escaped once, where it is shown');

// ==============================================================================
// L3. A note sits above what it describes
// ==============================================================================
$r17Orphans = [];
$r17CodeFiles = array_merge(
    (array) glob(CUERCODE_SITE_ROOT . '_functions' . DIRECTORY_SEPARATOR . '*.php'),
    (array) glob(CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . '*.php')
);
foreach ($r17CodeFiles as $r17CodeFile) {
    $r17Lines = file((string) $r17CodeFile, FILE_IGNORE_NEW_LINES);
    if (!is_array($r17Lines)) {
        continue;
    }
    for ($r17Line = 0; $r17Line < count($r17Lines) - 1; $r17Line++) {
        // 📌 A whole one-line note ("/** ... */") with another note straight after it.
        if (preg_match('/^\s*\/\*\*.*\*\/\s*$/', $r17Lines[$r17Line]) === 1 && preg_match('/^\s*\/\*\*/', $r17Lines[$r17Line + 1]) === 1) {
            $r17Orphans[] = basename((string) $r17CodeFile) . ' line ' . ($r17Line + 1);
        }
    }
}
assertTrue(count($r17CodeFiles) > 40, 'L3 sanity: the site code files were found (' . count($r17CodeFiles) . ')');
assertEquals([], $r17Orphans, 'L3: no one-line note is cut off from what it describes by another note');
$r17Options = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_qr_options.php');
assertContains("/** @var int The widest a centre logo is drawn, in per cent of the code's width (#194, measured). */\nif (!defined('CUERCODE_QR_LOGO_MAX_DRAWN_PCT')) {", $r17Options, 'L3: the widest-logo note sits directly above its setting');

// ==============================================================================
// Older findings
// ==============================================================================

// 📄 An XML data download is named .xml.
$r17Account = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php');
assertContains("if (\$exportAsXml) {\n            header('Content-Disposition: attachment; filename=\"cuercode-data-export.xml\"');", $r17Account, 'older: an XML data download is saved as cuercode-data-export.xml (it was named .json)');

// 🔄 Choosing a QR version refreshes the preview.
$r17Generator = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js');
assertTrue(preg_match("/\\\$\\('#opt-version'\\)\\.on\\('change', function \\(\\) \\{\\s*triggerPreview\\(\\);\\s*\\}\\);/", $r17Generator) === 1, 'older: changing the QR version asks for a new preview');

// 🧹 Tests leave nothing in the temporary folder: run, in a separate PHP with
//    its OWN empty temporary folder, three test files that used to leave
//    files (an empty tempnam() file each, and a session file).
$r17TempFolder = testTempPath('cuercode_r17_dir_', '');
@unlink($r17TempFolder);
if (@mkdir($r17TempFolder, 0700)) {
    $r17Runner = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CUERCODE_TEST_REPO_ROOT . 'tests' . DIRECTORY_SEPARATOR . 'run.php');
    $r17Left   = [];
    foreach (['test_predefined_logo_png', 'test_php_runtime_guards', 'test_core'] as $r17Sample) {
        shell_exec('TMPDIR=' . escapeshellarg($r17TempFolder . DIRECTORY_SEPARATOR) . ' NO_COLOR=1 ' . $r17Runner . ' --filter=' . escapeshellarg($r17Sample) . ' 2>&1');
    }
    foreach ((array) scandir($r17TempFolder) as $r17Entry) {
        if ($r17Entry !== '.' && $r17Entry !== '..') {
            $r17Left[] = (string) $r17Entry;
            @unlink($r17TempFolder . DIRECTORY_SEPARATOR . $r17Entry);
        }
    }
    @rmdir($r17TempFolder);
    assertEquals([], $r17Left, 'older: the tests that used to leave temporary files (and a session file) leave none');
} else {
    assertTrue(false, 'older set-up: a private temporary folder could be made');
}
