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
$r19PictureRoutes = [];
if (preg_match_all("/'pattern'\\s*=>\\s*'([^']+)',(?:(?!'pattern').)*?'carriesPicture'\\s*=>\\s*true/s", $r19Router, $r19Found) > 0) {
    $r19PictureRoutes = $r19Found[1];
}
sort($r19PictureRoutes);
assertEquals(['account/profile', 'bulk-generate', 'generate', 'preview', 'qrcodes/{uuid}'], $r19PictureRoutes, 'M1: the routes that take a logo or profile picture are marked (and only those)');
assertContains('$maxBodyBytes        = apiRequestBodyLimit($configuredBodyBytes, $routeCarriesPicture);', $r19Router, 'M1: the router works its limit out from the logo limit');
assertTrue(strpos($r19Router, "(int) \$_SERVER['CONTENT_LENGTH'] > \$maxBodyBytes") < strpos($r19Router, "\$rawInput = file_get_contents('php://input');"), 'M1: a body the sender says is too large is refused before it is read into memory');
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
