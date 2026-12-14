<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty check findings (#208, #207): the parts with no database
 * ==============================================================================
 *
 * Path: tests/test_round20_review_fixes.php
 *
 *   M1  PATCH /api/v1/qrcodes/{uuid} takes the larger request limit: the
 *       route table is LOADED, and 'carriesPicture' is a route key there.
 *   M2  A code is drawn at the nearest whole scale: never up to 49% smaller
 *       than asked at small sizes, and never past the format's cap.
 *   M3  A picture with a good header and a damaged body is refused.
 *   L1  Other data addresses are refused in plain words, not dropped.
 *   L3  A cancelled file dialog or a wrong file kind is a new logo choice.
 *   L5  The body is read only up to one byte past the limit.
 *   Info  wrapped base64 is counted without its line breaks; the cap note
 *       is true with a frame; the bulk description gives the right limit.
 *
 * Real HTTP is proved by section G of tests/integration/logo_uploads_real_mysql.php,
 * and M2's sizes and reads were measured against 17244db with two QR readers
 * (see CHANGELOG.md).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (round twenty, #208)
 */

requireLibraryAutoloader();
requireFn('fn_validation.php');
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();

$r20Public = CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR;

// ==============================================================================
// ✅ M1: the route table, loaded
// ==============================================================================
$r20Router = (string) file_get_contents($r20Public . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php');
$r20Start  = (int) strpos($r20Router, '$routes = [');
$r20Text   = substr($r20Router, $r20Start + strlen('$routes = '), (int) strpos($r20Router, "\n];", $r20Start) - $r20Start - strlen('$routes = ') + 2);
$r20Routes = eval('return ' . $r20Text . ';');
$r20Patch  = null;
foreach ((array) $r20Routes as $r20Route) {
    if ($r20Route['pattern'] === 'qrcodes/{uuid}') {
        $r20Patch = $r20Route;
    }
}
assertTrue(is_array($r20Patch) && isset($r20Patch['carriesPicture']) && $r20Patch['carriesPicture'] === true, 'M1: the loaded route qrcodes/{uuid} carries a picture (its request limit has room for a logo)');
assertTrue(is_array($r20Patch) && !array_key_exists('carriesPicture', (array) $r20Patch['requiredScope']), 'M1: ...as a route key, not inside requiredScope where the router never reads it');
assertEquals('qrcodes:write', $r20Patch['requiredScope']['PATCH'], 'M1: PATCH still needs qrcodes:write');

// ==============================================================================
// ✅ M2: the nearest whole scale, within the cap
// ==============================================================================
assertEquals(3, qrScaleForSize(200, 69, 3000), 'M2: 200 pixels for 69 modules: scale 3 (207 pixels), not 2 (138)');
assertEquals(2, qrScaleForSize(150, 81, 3000), 'M2: 150 for 81 modules: scale 2 (162), not 1 (81)');
assertEquals(42, qrScaleForSize(3000, 70, 3000), 'M2: rounding up past the cap (43 x 70 = 3010) rounds down instead (42 x 70 = 2940)');
assertEquals(1, qrScaleForSize(50, 177, 3000), 'M2: never below 1');
assertEquals(50, qrScaleForSize(4000, 25, 4000), 'M2: never above 50');
assertEquals(3000, qrDrawingCeiling('png'), 'M2: a PNG may be drawn up to the picture cap (3,000 by default)');
assertEquals(4000, qrDrawingCeiling('svg'), 'M2: SVG and PDF up to 4,000');
$r20Small = generateQRCode('text', ['text' => str_repeat('Lorem ipsum ', 50)], ['format' => 'png', 'size' => 200, 'save_file' => false]);
$r20Info  = getimagesizefromstring((string) base64_decode(substr((string) $r20Small['data'], (int) strpos((string) $r20Small['data'], ',') + 1)));
assertTrue(is_array($r20Info) && $r20Info[0] >= 170 && $r20Info[0] <= 230, 'M2: a 600-character text code asked for at 200 pixels is about 200 wide (' . (int) $r20Info[0] . '; 4a08814 drew 101)');
// 🧠 #212 L1: the 3,000-pixel picture is drawn in a fresh PHP with the
//    site's own memory limit (128M, public_html/.htaccess), as one web
//    request would draw it. Drawn in this process it ran the whole suite out
//    of memory on PHP builds whose GD counts picture memory (PHP 8.4 images).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';
$r20TmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_r20_' . bin2hex(random_bytes(6));
mkdir($r20TmpDir, 0700, true);
$r20Big = testRunPhpChild(
    '$big = generateQRCode(\'text\', [\'text\' => str_repeat(\'Lorem ipsum \', 50)], [\'format\' => \'png\', \'size\' => 3000, \'save_file\' => false]);' . PHP_EOL
    . '$width = 0;' . PHP_EOL
    . 'if ($big[\'success\'] === true) {' . PHP_EOL
    . '    $info = getimagesizefromstring((string) base64_decode(substr((string) $big[\'data\'], (int) strpos((string) $big[\'data\'], \',\') + 1)));' . PHP_EOL
    . '    if (is_array($info)) {' . PHP_EOL
    . '        $width = (int) $info[0];' . PHP_EOL
    . '    }' . PHP_EOL
    . '}' . PHP_EOL
    . 'echo \'@@RESULT@@\' . json_encode([\'width\' => $width, \'peakMB\' => (int) round(memory_get_peak_usage(true) / 1048576)]);' . PHP_EOL,
    '128M',
    $r20TmpDir
);
@rmdir($r20TmpDir);
$r20BigWidth = 0;
if (is_array($r20Big['result'])) {
    $r20BigWidth = (int) $r20Big['result']['width'];
}
assertTrue($r20Big['exit'] === 0 && $r20BigWidth > 2500 && $r20BigWidth <= 3000, 'M2: ...and at 3,000 it is still never wider than 3,000, drawn within the site\'s 128 MB (' . $r20BigWidth . ' wide; ' . $r20Big['out'] . ')');

// ==============================================================================
// ✅ M3 and L1: pictures that do not open, other data addresses
// ==============================================================================
$r20Image = imagecreatetruecolor(40, 40);
imagefill($r20Image, 0, 0, imagecolorallocate($r20Image, 20, 90, 160));
ob_start();
imagepng($r20Image);
$r20Png = (string) ob_get_clean();
$r20Broken = substr($r20Png, 0, 40) . str_repeat("\x00", strlen($r20Png) - 40);
assertTrue(getimagesizefromstring($r20Broken) !== false, 'M3 set-up: the damaged PNG still has a good header');
assertContains('could not be read', (string) rejectUnreadableBase64Logo(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode($r20Broken)]), 'M3: a damaged picture behind a good header is refused');
assertEquals(null, rejectUnreadableBase64Logo(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode($r20Png)]), 'M3: the same picture undamaged is fine');
assertEquals('LOGO_NOT_USABLE', qrPrepareCustomization(['logo' => 'upload', 'logo_data' => 'data:image/png;base64,' . base64_encode($r20Broken)])['errorCode'], 'M3: making a code answers 422 LOGO_NOT_USABLE');
foreach (['data:image/svg+xml,%3Csvg%2F%3E', 'data:image/png;charset=utf-8;base64,' . base64_encode($r20Png), 'data:text/plain;base64,SGk='] as $r20Other) {
    $r20Prepared = qrPrepareCustomization(['logo' => 'upload', 'logo_data' => $r20Other]);
    assertTrue($r20Prepared['errorCode'] === 'LOGO_NOT_USABLE' && str_contains((string) $r20Prepared['error'], 'data:image/<kind>;base64'), 'L1: "' . substr($r20Other, 0, 30) . '..." is refused in plain words, not dropped');
}

// ==============================================================================
// ✅ L3, L5: source checks
// ==============================================================================
$r20Generator = (string) file_get_contents($r20Public . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js');
$r20Upload = substr($r20Generator, (int) strpos($r20Generator, 'function handleLogoUpload('), 3000);
assertTrue(strpos($r20Upload, 'logoChoiceNumber += 1;') < strpos($r20Upload, '/* 📌 No file selected - do nothing */') && strpos($r20Upload, 'logoChoiceNumber += 1;') < strpos($r20Upload, 'allowedLogoTypes.indexOf('), 'L3: a cancelled dialog or a wrong kind of file counts as the latest choice, before either early return');
assertContains("file_get_contents('php://input', false, null, 0, \$maxBodyBytes + 1)", $r20Router, 'L5: the body is read only up to one byte past the limit');

// ==============================================================================
// ✅ Info
// ==============================================================================
$r20Wrapped = 'data:image/png;base64,' . chunk_split(base64_encode(str_repeat('x', CUERCODE_LOGO_MAX_DECODED_BYTES - 100)), 76, "\r\n");
assertFalse(str_contains((string) rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => $r20Wrapped]), 'The largest allowed'), 'Info: base64 wrapped onto lines, just under the limit, is not refused for its size');
assertContains('a frame and its label are added around it', qrPictureCapNote('png', 3000), 'Info: the cap note is true with a frame');
assertFalse(str_contains(qrPictureCapNote('png', 3000), 'so this one is 3,000 pixels'), 'Info: it never says "this one is 3,000 pixels"');
assertContains('about 3.1 MB, room for one shared logo', (string) file_get_contents($r20Public . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json'), 'Info: the bulk description gives its real request limit');
