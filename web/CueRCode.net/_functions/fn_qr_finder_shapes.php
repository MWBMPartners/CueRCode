<?php
/**
 * ==============================================================================
 * 🔳 CueRCode - Corner markers drawn as solid shapes, and a solid SVG background (#194)
 * ==============================================================================
 *
 * Path: _functions/fn_qr_finder_shapes.php
 *
 * WHAT THIS IS (plain English):
 *   A QR code has three large "corner markers" (finder patterns) that a
 *   phone looks for first: a dark ring 7 modules wide, a light ring inside
 *   it, and a dark 3-by-3 centre. The generator offers round or dotted
 *   modules and rounded, extra-rounded or circular marker borders and
 *   rounded, circular or diamond marker centres. The QR library draws a
 *   rounded marker by drawing each of its modules as a separate DOT, which
 *   breaks the ring apart; measured with two independent QR readers
 *   (zxing-cpp and OpenCV), those codes could not be read (#194). The
 *   library also draws an SVG code with round modules with no background:
 *   only the light modules, as dots, so on any page that is not white the
 *   gaps show through.
 *
 *   This file fixes the DRAWING, for PNG, JPEG, GIF, WebP, SVG and PDF:
 *     - each corner marker is drawn as SOLID shapes in the chosen style
 *       (a rounded or circular dark ring, a light ring, and a square,
 *       rounded, circular or diamond centre), keeping the 1:1:3:1:1
 *       proportions a phone measures across its middle;
 *     - an SVG with round or dotted modules gets one solid background.
 *   It is used ONLY for those cases (qrFinderShapesNeeded()); every other
 *   style is drawn exactly as before by the library's own classes.
 *
 *   The library is not edited: these are small subclasses of its output
 *   classes, loaded only when the library is (buildQROptions() asks for
 *   them), plus pure helpers the tests check without any reader.
 *
 * House rules: full multi-line PHP; detailed comments.
 *
 * @package     CueRCode
 * @subpackage  QRGeneration
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#194)
 * @see         _functions/fn_qr_options.php - buildQROptions(), which chooses these classes
 * @see         _libraries/chillerlan/php-qrcode/src/Output/ - the classes extended here
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $finderShapesScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $finderShapesScriptFilename = '';
}
if (basename($finderShapesScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($finderShapesScriptFilename);

// ==============================================================================
// 📐 Pure helpers (no library needed)
// ==============================================================================

/** @var string What the generator says when a marker choice is drawn as the nearest readable shape (#194). */
if (!defined('CUERCODE_QR_MARKER_ADJUSTED_NOTE')) {
    define('CUERCODE_QR_MARKER_ADJUSTED_NOTE', 'With round or dotted modules, circle and extra-rounded corner markers are drawn rounded, and a diamond centre is drawn as a rounded square, because the fully round and diamond shapes cannot be read by every phone.');
}

/**
 * 🔎 Does this style need the solid corner markers (or the solid SVG
 *    background)? Only round or dotted modules: with square modules the
 *    library already draws every marker solid (and the marker choices have
 *    never changed how such a code looks, so they are left exactly as they
 *    were). PURE.
 *
 * @param string $pattern square | round | dot
 * @param string $border  square | round | circle | extra-rounded
 * @param string $centre  square | round | circle | diamond
 * @param string $format  png, jpg, gif, webp, svg or pdf
 * @return bool
 */
function qrFinderShapesNeeded(string $pattern, string $border, string $centre, string $format): bool
{
    if ($pattern !== 'round' && $pattern !== 'dot') {
        return false;
    }
    if ($format === 'svg' || $format === 'pdf') {
        // 🖼️ Round SVG modules always get the solid background, and round
        //    PDF modules are drawn round (#195 M3: the library's PDF writer
        //    draws every module as a square).
        return true;
    }

    return ($border !== 'square' || $centre !== 'square');
}

/**
 * 🔁 The marker shapes actually DRAWN for a choice (#194). Measured with
 *    two independent QR readers (zxing-cpp and OpenCV) on PNG, SVG and PDF:
 *    a rounded border (corner radius 0.75 of a module) and a rounded or circular
 *    centre are read by both; a fully circular or extra-rounded border, and
 *    a diamond centre, are not read by one of them. Those choices are
 *    therefore drawn as the nearest readable shape - a rounded border, a
 *    rounded centre - and the generator says so (CUERCODE_QR_MARKER_ADJUSTED_NOTE).
 *    PURE.
 *
 * @param string $border
 * @param string $centre
 * @return array{border: string, centre: string, adjusted: bool}
 */
function qrFinderShapeChoice(string $border, string $centre): array
{
    $drawBorder = $border;
    if ($border === 'circle' || $border === 'extra-rounded') {
        $drawBorder = 'round';
    }
    $drawCentre = $centre;
    if ($centre === 'diamond') {
        $drawCentre = 'round';
    }

    return ['border' => $drawBorder, 'centre' => $drawCentre, 'adjusted' => ($drawBorder !== $border || $drawCentre !== $centre)];
}

/**
 * 📐 The shapes that draw ONE corner marker, in module units inside its 7 x 7
 *    box, in drawing order: the box cleared to the light colour, the dark
 *    outer shape, the light inner shape, the dark centre. Every shape is
 *    solid. Along the middle row and column the dark-light-dark-light-dark
 *    widths stay 1:1:3:1:1, which is what a phone measures. PURE.
 *
 *   border: square (sharp), round (corner radius 0.75), extra-rounded (2.5),
 *           circle (a ring); centre: square, round (radius 0.75), circle,
 *           diamond (its points on the middle of each side).
 *
 * @param string $border
 * @param string $centre
 * @return array<int, array{kind: string, tone: string, x: float, y: float, w: float, h: float, r: float}>
 *         kind: rect (with corner radius r), circle, diamond; tone: dark, light, dot
 */
function qrFinderShapeList(string $border, string $centre): array
{
    $outerRadius = 0.0;
    $innerRadius = 0.0;
    $ring        = 'rect';
    if ($border === 'round') {
        // 📏 Measured (#194): corners rounder than this are not read by one
        //    of the two readers at every picture size.
        $outerRadius = 0.75;
        $innerRadius = 0.5;
    } elseif ($border === 'extra-rounded') {
        $outerRadius = 2.5;
        $innerRadius = 1.75;
    } elseif ($border === 'circle') {
        $ring = 'circle';
    }

    $centreKind   = 'rect';
    $centreRadius = 0.0;
    if ($centre === 'round') {
        $centreRadius = 0.75;
    } elseif ($centre === 'circle') {
        $centreKind = 'circle';
    } elseif ($centre === 'diamond') {
        $centreKind = 'diamond';
    }

    return [
        ['kind' => 'rect', 'tone' => 'light', 'x' => 0.0, 'y' => 0.0, 'w' => 7.0, 'h' => 7.0, 'r' => 0.0],
        ['kind' => $ring, 'tone' => 'dark', 'x' => 0.0, 'y' => 0.0, 'w' => 7.0, 'h' => 7.0, 'r' => $outerRadius],
        ['kind' => $ring, 'tone' => 'light', 'x' => 1.0, 'y' => 1.0, 'w' => 5.0, 'h' => 5.0, 'r' => $innerRadius],
        ['kind' => $centreKind, 'tone' => 'dot', 'x' => 2.0, 'y' => 2.0, 'w' => 3.0, 'h' => 3.0, 'r' => $centreRadius],
    ];
}

/**
 * 📍 The top-left module of each of the three corner markers, in matrix
 *    units (the matrix includes the quiet zone). PURE.
 *
 * @param int $size       The matrix size, quiet zone included
 * @param int $quietZone  Modules of quiet zone on each side (0 when off)
 * @return array<int, array{0: int, 1: int}>
 */
function qrFinderOrigins(int $size, int $quietZone): array
{
    $far = $size - $quietZone - 7;

    return [[$quietZone, $quietZone], [$far, $quietZone], [$quietZone, $far]];
}

/**
 * 🖊️ One shape as SVG markup, in matrix units, with its fill. PURE.
 *
 * @param array<string, mixed> $shape  From qrFinderShapeList()
 * @param int                  $ox     The marker's left module
 * @param int                  $oy     The marker's top module
 * @param string               $fill   A colour (escaped here)
 * @return string
 */
function qrFinderShapeSvg(array $shape, int $ox, int $oy, string $fill): string
{
    $x    = $ox + (float) $shape['x'];
    $y    = $oy + (float) $shape['y'];
    $w    = (float) $shape['w'];
    $h    = (float) $shape['h'];
    $safe = htmlspecialchars($fill, ENT_QUOTES, 'UTF-8');

    if ($shape['kind'] === 'circle') {
        return '<circle class="qr-finder-shape" cx="' . ($x + $w / 2) . '" cy="' . ($y + $h / 2) . '" r="' . ($w / 2) . '" fill="' . $safe . '"/>';
    }
    if ($shape['kind'] === 'diamond') {
        $points = ($x + $w / 2) . ',' . $y . ' ' . ($x + $w) . ',' . ($y + $h / 2) . ' ' . ($x + $w / 2) . ',' . ($y + $h) . ' ' . $x . ',' . ($y + $h / 2);
        return '<polygon class="qr-finder-shape" points="' . $points . '" fill="' . $safe . '"/>';
    }

    return '<rect class="qr-finder-shape" x="' . $x . '" y="' . $y . '" width="' . $w . '" height="' . $h . '" rx="' . (float) $shape['r'] . '" ry="' . (float) $shape['r'] . '" fill="' . $safe . '"/>';
}

/**
 * 🏭 The QR renderer for these options: CueRCode's (which uses the solid
 *    corner-marker writers buildQROptions() chose) for CueRCodeQROptions,
 *    otherwise the library's own, unchanged.
 *
 * @param \chillerlan\QRCode\QROptions $options From buildQROptions()
 * @return \chillerlan\QRCode\QRCode
 */
function qrCodeRendererFor(\chillerlan\QRCode\QROptions $options): \chillerlan\QRCode\QRCode
{
    if (qrFinderShapeClassesLoad() && $options instanceof CueRCodeQROptions) {
        return new CueRCodeQRCode($options);
    }

    return new \chillerlan\QRCode\QRCode($options);
}

/**
 * 📦 Load the output classes below, once the QR library is loaded (they
 *    extend its classes). Safe to call more than once.
 *
 * @return bool True when they are available
 */
function qrFinderShapeClassesLoad(): bool
{
    if (class_exists('CueRCodeQRMarkupSVG', false)) {
        return true;
    }
    if (!class_exists(\chillerlan\QRCode\Output\QRMarkupSVG::class)) {
        return false;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_qr_finder_shapes_classes.php';

    return class_exists('CueRCodeQRMarkupSVG', false);
}
