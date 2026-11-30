<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The drawing engine's readability fixes (#194), without QR readers
 * ==============================================================================
 *
 * Path: tests/test_qr_drawing.php
 *
 * #194 was measured with two independent QR readers (zxing-cpp and OpenCV,
 * run outside the repository; PNG directly, SVG drawn with resvg, PDF with
 * MuPDF; each reader at 8 picture sizes). Those readers are NOT part of this
 * repository, so this file guards the fixes by what can be checked in plain
 * PHP:
 *
 *   1. which styles use the solid corner markers (round or dotted modules
 *      only; square modules stay exactly as the library draws them);
 *   2. the nearest readable shapes for circle, extra-rounded and diamond;
 *   3. each marker's geometry keeps 1:1:3:1:1 across its middle, with the
 *      measured corner radius;
 *   4. the drawn picture: a rounded marker's ring is SOLID (the bug drew it
 *      as separate dots with gaps between), measured on real PNG pixels;
 *   5. SVG: round modules get one solid background; a framed SVG draws the
 *      code at the size asked for (it shrank to two fifths of the frame);
 *   6. the logo size actually drawn (at most 35% wide, logo and white space
 *      together at most 39%), and styles up to 30% are unchanged;
 *   7. PDF and the other raster formats use the new writers and still draw.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#194)
 * @see         web/CueRCode.net/_functions/fn_qr_finder_shapes.php
 * @see         web/CueRCode.net/_functions/fn_qr_finder_shapes_classes.php
 */

requireLibraryAutoloader();
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
requireFn('fn_qr_finder_shapes.php');

// ==============================================================================
// 1. Which styles use the solid markers
// ==============================================================================
foreach (['png', 'svg', 'pdf'] as $qdFormat) {
    assertFalse(qrFinderShapesNeeded('square', 'circle', 'diamond', $qdFormat), 'square modules (' . $qdFormat . '): the library\'s own drawing is kept, whatever the marker choice (never changed)');
    assertTrue(qrFinderShapesNeeded('round', 'round', 'square', $qdFormat) && qrFinderShapesNeeded('dot', 'square', 'circle', $qdFormat), 'round or dotted modules with a non-square marker (' . $qdFormat . '): solid markers');
}
assertFalse(qrFinderShapesNeeded('round', 'square', 'square', 'png'), 'round modules with square markers in PNG: unchanged (it was already readable)');
assertTrue(qrFinderShapesNeeded('round', 'square', 'square', 'svg'), 'round modules in SVG: CueRCode\'s writer (for the solid background)');

// ==============================================================================
// 2. The nearest readable shapes
// ==============================================================================
assertEquals(['border' => 'round', 'centre' => 'round', 'adjusted' => true], qrFinderShapeChoice('circle', 'diamond'), 'a circle border and a diamond centre are drawn as the nearest shapes both readers read: rounded');
assertEquals(['border' => 'round', 'centre' => 'circle', 'adjusted' => true], qrFinderShapeChoice('extra-rounded', 'circle'), 'extra-rounded is drawn rounded; a circle centre as chosen');
assertEquals(['border' => 'round', 'centre' => 'square', 'adjusted' => false], qrFinderShapeChoice('round', 'square'), 'rounded and square are drawn as chosen');
assertContains('cannot be read by every phone', CUERCODE_QR_MARKER_ADJUSTED_NOTE, 'the adjustment is explained in plain words');

// ==============================================================================
// 3. Geometry: solid shapes, 1:1:3:1:1 across the middle, the measured radius
// ==============================================================================
/**
 * 🎨 The tone painted last at a point of one marker (shapes in drawing order).
 *
 * @param array<int, array<string, mixed>> $shapes
 * @param float                            $x
 * @param float                            $y
 * @return string dark | light | dot | none
 */
function qdToneAt(array $shapes, float $x, float $y): string
{
    $tone = 'none';
    foreach ($shapes as $shape) {
        $sx = (float) $shape['x'];
        $sy = (float) $shape['y'];
        $w  = (float) $shape['w'];
        $h  = (float) $shape['h'];
        $inside = false;
        if ($shape['kind'] === 'circle') {
            $inside = ((($x - $sx - $w / 2) ** 2) + (($y - $sy - $h / 2) ** 2)) <= ($w / 2) ** 2;
        } elseif ($shape['kind'] === 'diamond') {
            $inside = (abs($x - $sx - $w / 2) / ($w / 2) + abs($y - $sy - $h / 2) / ($h / 2)) <= 1.0;
        } elseif ($x >= $sx && $x <= $sx + $w && $y >= $sy && $y <= $sy + $h) {
            $r = (float) $shape['r'];
            $cx = max($sx + $r, min($x, $sx + $w - $r));
            $cy = max($sy + $r, min($y, $sy + $h - $r));
            $inside = (($x - $cx) ** 2 + ($y - $cy) ** 2) <= $r * $r + 1e-9;
        }
        if ($inside) {
            $tone = (string) $shape['tone'];
        }
    }
    if ($tone === 'dot') {
        return 'dark';
    }
    return $tone;
}
foreach (['square', 'round'] as $qdBorder) {
    foreach (['square', 'round', 'circle'] as $qdCentre) {
        $qdShapes = qrFinderShapeList($qdBorder, $qdCentre);
        $qdRow = '';
        $qdCol = '';
        foreach ([0.5, 1.5, 2.5, 3.5, 4.5, 5.5, 6.5] as $qdAt) {
            $qdRow .= qdToneAt($qdShapes, $qdAt, 3.5)[0];
            $qdCol .= qdToneAt($qdShapes, 3.5, $qdAt)[0];
        }
        assertTrue($qdRow === 'dldddld' && $qdCol === 'dldddld', 'marker ' . $qdBorder . '/' . $qdCentre . ': dark, light, dark x3, light, dark across the middle both ways (1:1:3:1:1)');
        assertEquals('dark', qdToneAt($qdShapes, 3.5, 0.2), 'marker ' . $qdBorder . '/' . $qdCentre . ': its ring is solid along each side');
    }
}
$qdRound = qrFinderShapeList('round', 'square');
assertTrue((float) $qdRound[1]['r'] <= 0.75 && (float) $qdRound[1]['r'] > 0.0, 'a rounded border\'s corner radius is the measured one (0.75 of a module; rounder failed one reader at some sizes)');
assertEquals([[4, 4], [22, 4], [4, 22]], qrFinderOrigins(33, 4), 'the three markers sit in three corners, inside the quiet zone (25 modules + 4 each side)');

// ==============================================================================
// 4. The drawn PNG: a rounded marker's ring is solid
// ==============================================================================
$qdPng = generateQRCode('url', ['url' => 'https://QRmy.Link/Ab3dE9x'], ['format' => 'png', 'pattern' => 'dot', 'marker_border' => 'round', 'marker_center' => 'circle', 'size' => 800, 'save_file' => false]);
assertTrue($qdPng['success'] === true, 'a PNG with dots and rounded markers is drawn');
$qdImage = imagecreatefromstring((string) base64_decode(substr((string) $qdPng['data'], strpos((string) $qdPng['data'], ',') + 1)));
$qdWidth = imagesx($qdImage);
$qdModule = $qdWidth / 33;
$qdDarkAt = static function (float $mx, float $my) use ($qdImage, $qdModule): bool {
    $rgb = imagecolorat($qdImage, (int) floor($mx * $qdModule), (int) floor($my * $qdModule));
    return ((($rgb >> 16) & 255) + (($rgb >> 8) & 255) + ($rgb & 255)) < 384;
};
$qdGaps = 0;
for ($qdStep = 0; $qdStep <= 40; $qdStep++) {
    // ⬛ Along the middle of the top side of the top-left ring, between its
    //    rounded corners, every point must be dark (dots left gaps here).
    if (!$qdDarkAt(4 + 1.0 + 5.0 * $qdStep / 40, 4.5)) {
        $qdGaps++;
    }
}
assertEquals(0, $qdGaps, 'the drawn PNG: the top side of a rounded marker\'s ring is solid, with no gaps between dots (the #194 fault)');
$qdRun = '';
foreach ([0.5, 1.5, 2.5, 3.5, 4.5, 5.5, 6.5] as $qdAt) {
    $qdRun .= $qdDarkAt(4 + $qdAt, 4 + 3.5) ? 'd' : 'l';
}
assertEquals('dldddld', $qdRun, 'the drawn PNG: 1:1:3:1:1 across the middle of the marker');

// ==============================================================================
// 5. SVG: a solid background for round modules; frames keep the code's size
// ==============================================================================
$qdSvg = generateQRCode('url', ['url' => 'https://QRmy.Link/Ab3dE9x'], ['format' => 'svg', 'pattern' => 'round', 'marker_border' => 'square', 'marker_center' => 'square', 'save_file' => false]);
assertTrue($qdSvg['success'] === true && preg_match('/<rect class="qr-background" x="0" y="0" width="33" height="33" fill="#ffffff"\/>/', (string) $qdSvg['data']) === 1, 'an SVG with round modules has one solid background behind them (the gaps no longer show the page through)');
assertTrue(strpos((string) $qdSvg['data'], 'qr-background') < strpos((string) $qdSvg['data'], '<path'), '...drawn first, behind the modules');
$qdSquareSvg = generateQRCode('url', ['url' => 'https://QRmy.Link/Ab3dE9x'], ['format' => 'svg', 'save_file' => false]);
assertFalse(str_contains((string) $qdSquareSvg['data'], 'qr-background'), 'an SVG with square modules is drawn exactly as before');
$qdShapesSvg = generateQRCode('url', ['url' => 'https://QRmy.Link/Ab3dE9x'], ['format' => 'svg', 'pattern' => 'dot', 'marker_border' => 'round', 'marker_center' => 'circle', 'save_file' => false]);
assertEquals(12, substr_count((string) $qdShapesSvg['data'], 'class="qr-finder-shape"'), 'an SVG with rounded markers draws each of the three as four solid shapes');
foreach (['banner-top', 'simple', 'bottom-label'] as $qdFrame) {
    $qdFramed = generateQRCode('url', ['url' => 'https://QRmy.Link/Ab3dE9x'], ['format' => 'svg', 'frame_style' => $qdFrame, 'frame_label' => 'SCAN ME', 'size' => 600, 'save_file' => false]);
    assertTrue(preg_match('/<svg x="[0-9.]+" y="[0-9.]+" width="600" height="600">/', (string) $qdFramed['data']) === 1, 'a framed SVG (' . $qdFrame . ') draws the code at the size asked for (600), not at its 33 module units (it shrank to two fifths of the frame)');
}

// ==============================================================================
// 6. The logo size actually drawn
// ==============================================================================
foreach ([[20, 15, 20, 15], [30, 15, 30, 15], [32, 15, 32, 10], [35, 15, 35, 5], [40, 15, 35, 5], [40, 0, 35, 0], [25, 50, 25, 28]] as $qdCase) {
    $qdDrawn = qrLogoDrawnSize($qdCase[0], $qdCase[1]);
    assertTrue($qdDrawn['size'] === $qdCase[2] && $qdDrawn['padding'] === $qdCase[3] && $qdDrawn['size'] * (100 + 2 * $qdDrawn['padding']) <= 3900, 'a ' . $qdCase[0] . '% logo with ' . $qdCase[1] . '% white space is drawn at ' . $qdCase[2] . '% with ' . $qdCase[3] . '% (together at most 39% of the width, measured)');
}
assertFalse(qrLogoDrawnSize(30, 15)['adjusted'], 'logos up to 30% with the usual 15% white space are drawn exactly as before');
assertContains('35%', CUERCODE_QR_LOGO_ADJUSTED_NOTE, 'the adjustment is explained in plain words');

// ==============================================================================
// 7. PDF and the other raster formats
// ==============================================================================
foreach (['pdf' => 'CueRCodeQRFpdf', 'jpg' => 'CueRCodeQRGdImageJPEG', 'gif' => 'CueRCodeQRGdImageGIF', 'webp' => 'CueRCodeQRGdImageWEBP'] as $qdFormat => $qdWriter) {
    $qdOptions = buildQROptions(['format' => $qdFormat, 'pattern' => 'round', 'marker_border' => 'extra-rounded', 'marker_center' => 'diamond', 'payload' => 'https://QRmy.Link/Ab3dE9x']);
    // 🐘 #212 L1: some PHP builds have GD without WebP (the php:8.4 Docker
    //    image used for the 8.4 checks): there only the writer choice is checked.
    if ($qdFormat === 'webp' && !function_exists('imagewebp')) {
        assertEquals($qdWriter, $qdOptions->outputInterface, 'webp: CueRCode\'s writer (' . $qdWriter . ') is chosen (this PHP\'s GD cannot write WebP, so it is not drawn here)');
        continue;
    }
    $qdDrawnOut = generateQRCode('url', ['url' => 'https://QRmy.Link/Ab3dE9x'], ['format' => $qdFormat, 'pattern' => 'round', 'marker_border' => 'extra-rounded', 'marker_center' => 'diamond', 'save_file' => false]);
    assertTrue($qdOptions->outputInterface === $qdWriter && $qdDrawnOut['success'] === true && strlen((string) $qdDrawnOut['data']) > 200, $qdFormat . ': CueRCode\'s writer (' . $qdWriter . ') draws the solid markers');
}
$qdPlain = buildQROptions(['format' => 'png', 'pattern' => 'square', 'marker_border' => 'circle', 'payload' => 'x']);
assertFalse(str_starts_with((string) $qdPlain->outputInterface, 'CueRCode'), 'square modules keep the library\'s own writer');
