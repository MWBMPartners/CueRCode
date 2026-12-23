<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Picture formats are capped at 3,000 pixels (decision 0070, #207)
 * ==============================================================================
 *
 * Path: tests/test_picture_size_cap.php
 *
 * WHAT THIS PROVES (plain English), for the owner's decision 0070 ("Cap
 * PNG-type at 3,000 ... with a note suggesting SVG or PDF for bigger prints
 * (both stay at 4,000). A Global Admin can raise the cap if the web host
 * copes."):
 *   1. The cap is a Global Admin setting (picture_max_size_px, default 3000,
 *      500 to 4000; anything else means the default), on /admin/settings/.
 *   2. PNG, JPEG, GIF and WebP asked for above the cap are drawn AT the cap
 *      with a plain note suggesting SVG or PDF; SVG and PDF are not capped.
 *      Applied where pictures are drawn (generateQRCode(), PATCH redraw), so
 *      it holds for the API, the website with and without JavaScript, bulk
 *      generation (a note line in the manifest), dynamic codes' pictures and
 *      styles kept with a larger size.
 *   3. A code is never drawn larger than the size asked for: the scale now
 *      comes from the code's REAL module count (a 3,000-pixel request used
 *      to be drawn up to 3,485 pixels, which with a frame and a logo ran out
 *      of 128 MB on PHP 8.4 with GD built in).
 *   4. The generator page says the cap (with and without JavaScript) and its
 *      script moves the size slider's top with the format; openapi.json
 *      documents it.
 *   Memory at 128 MB with GD built in, every format with a frame and a logo,
 *   was measured in Docker (see the #207 entry in CHANGELOG.md).
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#207, decision 0070)
 * @see         docs/decisions/0070-picture-formats-are-capped-at-3000-dots.md
 */

requireLibraryAutoloader();
requireFn('fn_validation.php');
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
requireFn('fn_admin_settings.php');

$pcPublic = CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR;

/**
 * ⚙️ A stand-in settings reader.
 *
 * @param array<string, string> $pcValues
 * @return callable
 */
function pcGetter(array $pcValues): callable
{
    return static function (string $pcKey, mixed $pcDefault = null) use ($pcValues): mixed {
        if (array_key_exists($pcKey, $pcValues)) {
            return $pcValues[$pcKey];
        }
        return $pcDefault;
    };
}

// ==============================================================================
// 1. The setting
// ==============================================================================
assertEquals(3000, qrPictureMaxSize(pcGetter([])), 'decision 0070: picture formats are capped at 3000 pixels by default');
assertEquals(4000, qrPictureMaxSize(pcGetter(['picture_max_size_px' => '4000'])), 'decision 0070: a Global Admin can raise it to 4000');
assertEquals(500, qrPictureMaxSize(pcGetter(['picture_max_size_px' => '500'])), '...or lower it to 500');
foreach (['4001', '499', 'lots', '', '-5', '3e3'] as $pcBad) {
    assertEquals(3000, qrPictureMaxSize(pcGetter(['picture_max_size_px' => $pcBad])), 'a setting of "' . $pcBad . '" means the default');
}
$pcField = null;
foreach (adminSettingsRegistry() as $pcEntry) {
    if ($pcEntry['key'] === 'picture_max_size_px') {
        $pcField = $pcEntry;
    }
}
assertTrue(is_array($pcField), 'decision 0070: the cap is on the Global Admin settings screen');
if (is_array($pcField)) {
    assertEquals(['generator', 'int', 500, 4000, 3000, true], [$pcField['section'], $pcField['kind'], $pcField['min'], $pcField['max'], $pcField['default'], $pcField['rowOptional']], 'decision 0070: a whole number, 500 to 4000, default 3000, in the "QR code generator" section (no database upgrade: the default applies until it is saved)');
    assertContains('with a note suggesting SVG or PDF', (string) $pcField['help'], 'its help says what happens to a larger code');
}

// ==============================================================================
// 2. Drawn at the cap, with a note; SVG and PDF not capped
// ==============================================================================
$pcCapped = qrCapPictureSize(['format' => 'png', 'size' => 4000], 3000);
assertEquals(3000, $pcCapped['customization']['size'], 'decision 0070: a 4000-pixel PNG is drawn at 3000');
assertEquals('PNG pictures are made at most 3,000 pixels wide, so the code in this one was drawn no larger than that (a frame and its label are added around it). For a bigger print, choose SVG or PDF: they can be up to 4,000 pixels and stay sharp at any size.', $pcCapped['note'], 'decision 0070: ...with a plain note suggesting SVG or PDF (round twenty Info: true with a frame too)');
assertContains('JPEG pictures are made at most', (string) qrCapPictureSize(['format' => 'jpg', 'size' => 3500], 3000)['note'], '...naming the format (JPG said as JPEG)');
foreach (['gif', 'webp', 'jpeg'] as $pcFormat) {
    assertEquals(3000, qrCapPictureSize(['format' => $pcFormat, 'size' => 4000], 3000)['customization']['size'], 'decision 0070: ' . strtoupper($pcFormat) . ' is capped too');
}
foreach (['svg', 'pdf'] as $pcFormat) {
    assertEquals(['customization' => ['format' => $pcFormat, 'size' => 4000], 'note' => null], qrCapPictureSize(['format' => $pcFormat, 'size' => 4000], 3000), 'decision 0070: ' . strtoupper($pcFormat) . ' stays at up to 4000, with no note');
}
assertEquals(null, qrCapPictureSize(['format' => 'png', 'size' => 3000], 3000)['note'], 'a size within the cap is left alone');
assertEquals(3500, qrCapPictureSize(['format' => 'png', 'size' => 4000], 3500)['customization']['size'], 'the Global Admin\'s cap is used');

// 🎯 Where every picture is drawn.
$pcLongUrl = ['url' => 'https://cuercode.net/' . str_repeat('a', 896)];
// 🧠 #212 L1: the 3,000-pixel PNG is drawn in a fresh PHP with the site's
//    own memory limit (128M, public_html/.htaccess), as one web request
//    draws it; in this process it ran the suite out of memory where GD's
//    picture memory counts against the limit (PHP 8.4 images).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';
$pcTmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_pc_' . bin2hex(random_bytes(6));
mkdir($pcTmpDir, 0700, true);
$pcRun = testRunPhpChild(
    '$png = generateQRCode(\'url\', ' . var_export($pcLongUrl, true) . ', [\'format\' => \'png\', \'size\' => 4000, \'save_file\' => false]);' . PHP_EOL
    . '$width = 0;' . PHP_EOL
    . 'if ($png[\'success\'] === true) {' . PHP_EOL
    . '    $info = getimagesizefromstring((string) base64_decode(substr((string) $png[\'data\'], (int) strpos((string) $png[\'data\'], \',\') + 1)));' . PHP_EOL
    . '    if (is_array($info)) {' . PHP_EOL
    . '        $width = (int) $info[0];' . PHP_EOL
    . '    }' . PHP_EOL
    . '}' . PHP_EOL
    . 'echo \'@@RESULT@@\' . json_encode([\'width\' => $width, \'notes\' => $png[\'notes\']]);' . PHP_EOL,
    '128M',
    $pcTmpDir
);
@rmdir($pcTmpDir);
$pcPngWidth = 0;
$pcPngNotes = [];
if (is_array($pcRun['result'])) {
    $pcPngWidth = (int) $pcRun['result']['width'];
    $pcPngNotes = (array) $pcRun['result']['notes'];
}
assertTrue($pcRun['exit'] === 0 && $pcPngWidth <= 3000 && $pcPngWidth > 2500, 'decision 0070: generateQRCode() draws a PNG asked for at 4000 no wider than 3000, within the site\'s 128 MB (' . $pcPngWidth . ' pixels; ' . $pcRun['out'] . ')');
assertTrue(in_array(qrPictureCapNote('png', 3000), $pcPngNotes, true), '...and its answer carries the note (shown by the website, the API, the no-JavaScript form and dynamic codes)');
$pcSvg = generateQRCode('url', $pcLongUrl, ['format' => 'svg', 'size' => 4000, 'save_file' => false]);
assertTrue($pcSvg['success'] && $pcSvg['notes'] === [], 'decision 0070: an SVG asked for at 4000 is made with no note');
foreach (['fn_qr_generate.php' => '$pictureCap    = qrCapPictureSize($customization);', 'fn_api_qrcodes.php' => '$pictureCap    = qrCapPictureSize($customization);', 'fn_dynamic_qr_member.php' => "\$ready .= ' ' . implode(' ', \$drawn['notes']);", 'fn_api_bulk.php' => "\$manifestLines[] = '      note: ' . (string) \$itemNote;"] as $pcFile => $pcNeedle) {
    assertContains($pcNeedle, (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $pcFile), 'decision 0070: ' . $pcFile . ' applies the cap or passes its note on (drawing / PATCH redraw / a dynamic code\'s new picture / a bulk manifest)');
}

// 📦 Bulk generation, in a separate PHP (it streams its answer and exits).
$pcChild = testTempPath('cuercode_pc_bulk_', '.php');
file_put_contents($pcChild, '<?php' . PHP_EOL
    . 'require ' . var_export(CUERCODE_TEST_REPO_ROOT . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
    . 'requireLibraryAutoloader(); requireFn("fn_response.php"); requireFn("fn_validation.php"); requireFn("fn_api_generate.php"); requireFn("fn_api_bulk.php");' . PHP_EOL
    . 'handleBulkGenerate(["method" => "anonymous"], ["customization" => ["format" => "gif", "size" => 3600], "items" => [["type" => "url", "input" => ["url" => "https://cuercode.net/bulk-cap"]]]]);' . PHP_EOL);
$pcZip = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pcChild) . ' 2>/dev/null');
@unlink($pcChild);
$pcManifest = '';
if (str_starts_with($pcZip, "PK\x03\x04")) {
    $pcZipFile = testTempPath('cuercode_pc_zip_', '.zip');
    file_put_contents($pcZipFile, $pcZip);
    $pcArchive = new \ZipArchive();
    if ($pcArchive->open($pcZipFile) === true) {
        $pcManifest = (string) $pcArchive->getFromName('manifest.txt');
        $pcArchive->close();
    }
    @unlink($pcZipFile);
}
assertContains("[001] OK      type=url        file=001-url.gif\n      note: GIF pictures are made at most 3,000 pixels wide", $pcManifest, 'decision 0070: bulk generation makes the GIF at the cap and says so under its manifest line');

// ==============================================================================
// 3. Never drawn larger than the size asked for
// ==============================================================================
foreach ([343 => 'M', 175 => 'H', 896 => 'M'] as $pcPad => $pcEcc) {
    $pcPayload = buildQRPayload('url', ['url' => 'https://cuercode.net/' . str_repeat('a', $pcPad)]);
    $pcOptions = buildQROptions(['format' => 'png', 'size' => 3000, 'ecc' => $pcEcc, 'payload' => $pcPayload]);
    $pcSide = qrRealModulesPerSide($pcPayload, mapEccLevel($pcEcc), -1, true);
    assertTrue($pcSide > 0 && $pcSide * $pcOptions->scale <= 3000, '#207: a 3000-pixel code holding ' . strlen($pcPayload) . ' characters (error correction ' . $pcEcc . ') is drawn ' . ($pcSide * $pcOptions->scale) . ' pixels wide, not more than asked (the estimate drew up to 3,485)');
}
assertEquals(0, qrRealModulesPerSide('', mapEccLevel('M'), -1, true), 'nothing to measure without a payload (the estimate is used)');

// ==============================================================================
// 4. The page, its script and the API description
// ==============================================================================
$pcPage = (string) file_get_contents($pcPublic . 'index.php');
assertContains('data-max-picture="<?php echo (int) $defaults[\'max_picture_size\']; ?>"', $pcPage, 'the size slider knows the picture cap');
assertContains('PNG, JPEG, GIF and WebP go up to <?php echo number_format((int) $defaults[\'max_picture_size\']); ?> pixels. For a bigger print choose SVG or PDF', $pcPage, 'decision 0070: the page says the cap and suggests SVG or PDF, with and without JavaScript');
$pcScript = (string) file_get_contents($pcPublic . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js');
assertContains("applySizeLimitForFormat(format);\n\n        triggerPreview();", $pcScript, 'the slider\'s top follows the chosen format');
$pcOpenApi = (string) file_get_contents($pcPublic . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json');
assertTrue(is_array(json_decode($pcOpenApi, true)), 'openapi.json is valid JSON');
assertContains('**PNG, JPEG, GIF and WebP are made at most 3000 pixels by default** (a Global Admin setting of up to 4000', $pcOpenApi, 'decision 0070: the API description of size says the cap and the note');
