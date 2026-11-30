<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Large logo pictures: shrunk in the browser, refused otherwise (decision 0068)
 * ==============================================================================
 *
 * Path: tests/test_logo_size_limit.php
 *
 * WHAT THIS PROVES (plain English), for #205 and the owner's decision 0068
 * ("shrink non-vector based images larger than 2000px width or height to
 * 2000px in the users browser, keeping the same aspect ratio and alpha
 * transparency detail. Vector based images ... the pixel limit/resize doesnt
 * apply to them"):
 *   1. The limit is a Global Admin setting (logo_max_side_px, default 2000,
 *      100 to 4096; anything else means the default), on /admin/settings/.
 *   2. Without JavaScript and through the programming interface, a PNG,
 *      JPEG, GIF or WebP logo wider or taller than the limit is refused in
 *      plain words (422 LOGO_TOO_LARGE), wherever a logo is taken: making a
 *      code, the preview, changing a saved code, a dynamic code's style, the
 *      no-JavaScript form. An SVG logo is never refused for its pixels.
 *   3. The profile-picture upload keeps its older 4096 limit (decision 0068
 *      is about logos only).
 *   4. In the browser (cuercode-logo-shrink.js, run under Node.js with a
 *      stand-in canvas): a 4000 x 3000 PNG becomes 2000 x 1500 PNG (shape
 *      and see-through parts kept), a JPEG stays a JPEG, an SVG is not
 *      touched, a picture within the limit is sent unchanged, and a
 *      picture the browser cannot open is sent as it is with a warning.
 *      The real drawing (pixels, transparency, the site's security policy)
 *      was checked in headless Chrome; see the #205 notes.
 *   5. The generator page loads the shrinker, passes the limit, and says
 *      the limit in plain words (with and without JavaScript); the API
 *      description documents it.
 *
 *   NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#205, decision 0068)
 * @see         docs/decisions/0068-large-logos-are-shrunk-in-the-browser.md
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'node_runner.php';
requireLibraryAutoloader();
requireFn('fn_validation.php');
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
requireFn('fn_admin_settings.php');

/**
 * 🖼️ A PNG data address of the given size (with a see-through background).
 *
 * @param int $lsWidth
 * @param int $lsHeight
 * @param string $lsType 'png' or 'jpeg'
 * @return string
 */
function lsPicture(int $lsWidth, int $lsHeight, string $lsType = 'png'): string
{
    $lsImage = imagecreatetruecolor($lsWidth, $lsHeight);
    imagesavealpha($lsImage, true);
    imagealphablending($lsImage, false);
    imagefill($lsImage, 0, 0, imagecolorallocatealpha($lsImage, 0, 0, 0, 127));
    ob_start();
    if ($lsType === 'jpeg') {
        imagejpeg($lsImage);
    } else {
        imagepng($lsImage);
    }
    $lsBytes = (string) ob_get_clean();

    return 'data:image/' . $lsType . ';base64,' . base64_encode($lsBytes);
}

/**
 * ⚙️ A stand-in settings reader.
 *
 * @param array<string, string> $lsValues
 * @return callable
 */
function lsGetter(array $lsValues): callable
{
    return static function (string $lsKey, mixed $lsDefault = null) use ($lsValues): mixed {
        if (array_key_exists($lsKey, $lsValues)) {
            return $lsValues[$lsKey];
        }
        return $lsDefault;
    };
}

// ==============================================================================
// 1. The setting
// ==============================================================================
assertEquals(2000, qrLogoMaxSide(lsGetter([])), 'decision 0068: the limit is 2000 pixels by default');
assertEquals(1500, qrLogoMaxSide(lsGetter(['logo_max_side_px' => '1500'])), 'decision 0068: a Global Admin can change it');
assertEquals(4096, qrLogoMaxSide(lsGetter(['logo_max_side_px' => '4096'])), '...up to 4096 (the older outer limit)');
foreach (['99', '4097', 'lots', '', '-5', '1.5e3'] as $lsBad) {
    assertEquals(2000, qrLogoMaxSide(lsGetter(['logo_max_side_px' => $lsBad])), 'a setting of "' . $lsBad . '" means the default');
}
$lsField = null;
foreach (adminSettingsRegistry() as $lsEntry) {
    if ($lsEntry['key'] === 'logo_max_side_px') {
        $lsField = $lsEntry;
    }
}
assertTrue(is_array($lsField), 'decision 0068: the limit is on the Global Admin settings screen');
if (is_array($lsField)) {
    assertEquals(['generator', 'int', 100, 4096, 2000, true], [$lsField['section'], $lsField['kind'], $lsField['min'], $lsField['max'], $lsField['default'], $lsField['rowOptional']], 'decision 0068: a whole number, 100 to 4096, default 2000, in the "QR code generator" section (no database upgrade: the default applies until it is saved)');
}

// ==============================================================================
// 2. Refused plainly without JavaScript and through the API
// ==============================================================================
assertEquals(null, rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => lsPicture(2000, 2000)]), 'a 2000 x 2000 picture is allowed');
assertEquals(null, rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => lsPicture(2000, 50)]), '...and so is a long thin one within the limit');
$lsWide = rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => lsPicture(2001, 40)]);
assertEquals('The logo picture is 2001 x 40 pixels. The largest allowed is 2000 pixels wide or high. Make it smaller and try again (the website does this for you when JavaScript is on), or use an SVG logo.', $lsWide, 'decision 0068: one pixel too wide is refused, in plain words that say the sizes');
assertTrue(is_string(rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => lsPicture(30, 2600, 'jpeg')])), '...a JPEG too tall is refused too');
assertTrue(is_string(rejectOversizedBase64Logo(['logo' => lsPicture(2100, 2100)])), '...also when the picture is sent as the logo itself');
$lsBigSvg = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="5000" height="5000" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4" fill="#123456"/></svg>');
assertEquals(null, rejectOversizedBase64Logo(['logo' => 'upload', 'logo_data' => $lsBigSvg]), 'decision 0068: an SVG logo is never refused for its pixels (on every PHP version)');
assertEquals(null, rejectOversizedBase64Logo(['logo' => 7]), 'a site logo is not checked here');

$lsPrepared = qrPrepareCustomization(['logo' => 'upload', 'logo_data' => lsPicture(2100, 1000), 'logo_mime' => 'image/png']);
assertEquals([422, 'LOGO_TOO_LARGE'], [$lsPrepared['status'], $lsPrepared['errorCode']], 'POST /generate and the no-JavaScript form refuse it: 422 LOGO_TOO_LARGE');
assertContains('2100 x 1000 pixels', (string) $lsPrepared['error'], '...saying how big it is');
$lsPng2100 = (string) base64_decode(substr(lsPicture(2100, 1000), strlen('data:image/png;base64,')), true);
$lsNoScript = noScriptGeneratorRawCustomization(['qr_type' => 'url'], $lsPng2100, UPLOAD_ERR_OK, '#000000');
assertEquals(null, $lsNoScript['error'], 'the no-JavaScript form reads the uploaded picture...');
assertEquals('LOGO_TOO_LARGE', qrPrepareCustomization($lsNoScript['raw'])['errorCode'], '...and the same check refuses it');
$lsStyle = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => lsPicture(2100, 10)], 'png');
assertTrue(!$lsStyle['ok'] && $lsStyle['errorCode'] === 'LOGO_TOO_LARGE', 'a dynamic code\'s style refuses it the same way');
// 🛂 #208 M2: the size check is one of the logo checks made in one place
//    (qrUploadedLogoRefusal()), called wherever a logo is taken.
assertContains('$sizeProblem = rejectOversizedBase64Logo($customization);', (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_qr_logo.php'), 'qrUploadedLogoRefusal() checks the size along with the unsafe-SVG check');
foreach (['fn_api_generate.php' => 2, 'fn_api_qrcodes.php' => 1, 'fn_dynamic_qr_style.php' => 1, 'fn_api_bulk.php' => 1] as $lsFile => $lsTimes) {
    assertEquals($lsTimes, substr_count((string) file_get_contents(CUERCODE_FUNCTIONS_DIR . $lsFile), 'qrUploadedLogoRefusal($customization)'), $lsFile . ' runs the logo checks (making a code / the preview / changing a saved code / a dynamic code\'s style / bulk items)');
}

// 🧹 Drawing never keeps a picture over the limit either.
$lsSaved = saveBase64LogoToTemp(lsPicture(2001, 10));
if (is_string($lsSaved)) {
    @unlink($lsSaved);
}
assertEquals(null, $lsSaved, 'a picture over the limit is not kept for drawing');

// ==============================================================================
// 3. Profile pictures keep the older limit
// ==============================================================================
$lsAvatar = saveBase64LogoToTemp(lsPicture(3000, 10), 4096);
assertTrue(is_string($lsAvatar), 'with the profile picture\'s limit (4096) a 3000-pixel picture is still taken');
if (is_string($lsAvatar)) {
    @unlink($lsAvatar);
}
assertContains('saveBase64LogoToTemp($dataUri, max(CUERCODE_LOGO_MAX_WIDTH, CUERCODE_LOGO_MAX_HEIGHT));', (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_account.php'), 'the profile picture upload passes the older 4096 limit');

// ==============================================================================
// 5. The page, the scripts and the API description
// ==============================================================================
$lsPage = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'index.php');
assertContains("\$pageJS          = ['/assets/js/cuercode-logo-shrink.js', '/assets/js/cuercode-generator.js'];", $lsPage, 'the generator page loads the shrinker before the generator script');
assertContains("'max_logo_side'  => \$defaultMaxLogoSide,", $lsPage, 'the page passes the limit to the script');
assertContains('is made smaller in your browser before it is sent, keeping its shape and see-through parts. SVG logos are not changed.', $lsPage, 'with JavaScript the page says what will happen');
assertContains('<noscript>A picture (not SVG) may be at most', $lsPage, 'without JavaScript the page says the limit');
$lsGenerator = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js');
assertContains('window.CueRCodeLogoShrink.prepare(file, { maxSide: maxSide, maxBytes: maxSize }, function (answer) {', $lsGenerator, 'the generator sends the logo through the shrinker');
$lsShrinkFile = CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-logo-shrink.js';
$lsShrink = (string) file_get_contents($lsShrinkFile);
assertFalse(str_contains($lsShrink, 'createObjectURL('), 'the shrinker never opens a "blob:" address (the site policy refuses those pictures; found in headless Chrome)');
$lsOpenApi = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json');
assertContains('"LOGO_TOO_LARGE",', $lsOpenApi, 'the API description lists LOGO_TOO_LARGE');
assertContains('may be at most 2000 pixels wide or high by default', $lsOpenApi, 'the API description of logo_data says the limit');

// ==============================================================================
// 4. The shrinker's choices, under Node.js with a stand-in canvas
// ==============================================================================
$lsNode = testNodeBinary();
if ($lsNode === '') {
    assertTrue(true, 'NOTE: Node.js was not found, so the shrinker\'s behaviour checks were skipped here (they run where Node.js is installed, including GitHub\'s ubuntu-latest runners)');
    return;
}

$lsHarness = <<<'JS'
'use strict';
const source = require('fs').readFileSync(process.argv[2], 'utf8');
const out = {};
function run(file, picture, options) {
  const drawn = [];
  const bitmapCalls = [];
  const window = {
    createImageBitmap: (f) => { bitmapCalls.push(f.name); return picture === null ? Promise.reject(new Error('cannot open')) : Promise.resolve({ width: picture.w, height: picture.h, close: () => {} }); },
    Image: function () { const self = this; setTimeout(() => { if (self.onerror) { self.onerror(); } }, 0); },
    document: { createElement: () => {
      const canvas = { width: 0, height: 0 };
      canvas.getContext = () => ({ drawImage: (img, x, y, w, h) => { drawn.push([w, h]); } });
      canvas.toDataURL = (type) => 'data:' + (type === 'image/webp' ? 'image/png' : type) + ';base64,QUJD';
      return canvas;
    } }
  };
  global.FileReader = function () { const self = this; this.readAsDataURL = (f) => { setTimeout(() => self.onload({ target: { result: 'data:' + f.type + ';base64,T1JJRw==' } }), 0); }; };
  new Function('window', source)(window);
  return new Promise((resolve) => window.CueRCodeLogoShrink.prepare(file, options, (answer) => resolve({ answer, drawn, bitmapCalls })));
}
(async () => {
  const opts = { maxSide: 2000, maxBytes: 2097152 };
  out.png = await run({ name: 'a.png', type: 'image/png', size: 900000 }, { w: 4000, h: 3000 }, opts);
  out.jpeg = await run({ name: 'b.jpg', type: 'image/jpeg', size: 900000 }, { w: 3000, h: 4000 }, opts);
  out.gif = await run({ name: 'c.gif', type: 'image/gif', size: 900000 }, { w: 2500, h: 1000 }, opts);
  out.small = await run({ name: 'd.png', type: 'image/png', size: 9000 }, { w: 2000, h: 1200 }, opts);
  out.svg = await run({ name: 'e.svg', type: 'image/svg+xml', size: 9000 }, { w: 9000, h: 9000 }, opts);
  out.broken = await run({ name: 'f.png', type: 'image/png', size: 9000 }, null, opts);
  out.limit1500 = await run({ name: 'g.png', type: 'image/png', size: 9000 }, { w: 3000, h: 600 }, { maxSide: 1500, maxBytes: 2097152 });
  out.tooBigSmallPicture = await run({ name: 'h.png', type: 'image/png', size: 3000000 }, { w: 100, h: 100 }, opts);
  console.log(JSON.stringify(out));
})();
JS;
$lsRun = testRunNodeScript($lsNode, $lsHarness, [$lsShrinkFile]);
$lsOut = json_decode($lsRun['out'], true);
assertTrue(is_array($lsOut), 'the shrinker ran under Node.js (' . substr($lsRun['err'] . $lsRun['out'], 0, 300) . ')');
if (is_array($lsOut)) {
    assertEquals([true, true, 'image/png', ['width' => 2000, 'height' => 1500]], [$lsOut['png']['answer']['ok'], $lsOut['png']['answer']['shrunk'], $lsOut['png']['answer']['mime'], $lsOut['png']['answer']['to']], 'decision 0068: a 4000 x 3000 PNG is made 2000 x 1500 (same shape) and stays a PNG (see-through parts kept)');
    assertEquals([[2000, 1500]], $lsOut['png']['drawn'], '...drawn once at that size');
    assertContains('Your logo was 4000 x 3000 pixels, so it was made smaller (2000 x 1500)', $lsOut['png']['answer']['message'], '...and the visitor is told');
    assertEquals(['image/jpeg', ['width' => 1500, 'height' => 2000]], [$lsOut['jpeg']['answer']['mime'], $lsOut['jpeg']['answer']['to']], 'a JPEG stays a JPEG (it has no see-through parts), 1500 x 2000');
    assertEquals(['image/png', ['width' => 2000, 'height' => 800]], [$lsOut['gif']['answer']['mime'], $lsOut['gif']['answer']['to']], 'a GIF becomes a PNG (keeps see-through parts), 2000 x 800');
    assertContains('only its first frame is used', $lsOut['gif']['answer']['message'], '...and the visitor is told an animation keeps only its first frame');
    assertEquals([true, false, 'data:image/png;base64,T1JJRw==', []], [$lsOut['small']['answer']['ok'], $lsOut['small']['answer']['shrunk'], $lsOut['small']['answer']['dataUrl'], $lsOut['small']['drawn']], 'a picture within the limit is sent exactly as chosen');
    assertEquals([true, false, 'data:image/svg+xml;base64,T1JJRw==', [], []], [$lsOut['svg']['answer']['ok'], $lsOut['svg']['answer']['shrunk'], $lsOut['svg']['answer']['dataUrl'], $lsOut['svg']['drawn'], $lsOut['svg']['bitmapCalls']], 'decision 0068: an SVG is never opened, measured or changed');
    assertEquals([true, 'warning'], [$lsOut['broken']['answer']['ok'], $lsOut['broken']['answer']['level']], 'a picture the browser cannot open is sent as it is (the server checks it)...');
    assertContains('could not open this picture to check its size', $lsOut['broken']['answer']['message'], '...and the visitor is told so');
    assertEquals(['width' => 1500, 'height' => 300], $lsOut['limit1500']['answer']['to'], 'the Global Admin\'s limit is used (1500)');
    assertEquals(false, $lsOut['tooBigSmallPicture']['answer']['ok'], 'a small picture over the byte limit is still refused before sending');
}
