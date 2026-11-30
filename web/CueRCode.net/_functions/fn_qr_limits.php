<?php
/**
 * ==============================================================================
 * 📐 CueRCode - The largest picture-format code (decision 0070, #207)
 * ==============================================================================
 *
 * Path: _functions/fn_qr_limits.php
 *
 * WHY (plain English). A code drawn as a picture (PNG, JPEG, GIF, WebP) is
 * held in memory pixel by pixel while it is made. Measured on PHP 8.4 with
 * the picture library built in, a 4,000-pixel PNG runs out of the 128 MB a
 * shared host gives one request (#207). The owner decided (decision 0070):
 * picture formats are capped at 3,000 pixels by default, a Global Admin
 * setting (picture_max_size_px, at most 4,000); SVG and PDF stay at 4,000,
 * since they are drawn as shapes and stay sharp at any print size.
 *
 * The cap is applied where every picture is DRAWN (generateQRCode() and the
 * saved-code redraw, PATCH /qrcodes/{uuid}), so it holds on every way in:
 * the website with and without JavaScript, the API, bulk generation, dynamic
 * codes' pictures and styles kept with a larger size. A larger size is drawn
 * at the cap with a plain note suggesting SVG or PDF; it is never refused,
 * so a style kept before the cap still draws.
 *
 * Loading this file defines constants and functions only.
 *
 * @package     CueRCode
 * @subpackage  QR Generation
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#207, decision 0070)
 * @see         docs/decisions/0070-picture-formats-are-capped-at-3000-dots.md
 */

// ==============================================================================
// 🚫 Direct access protection - the same pattern as every other _functions file
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $qrLimitsScript = $_SERVER['SCRIPT_FILENAME'];
} else {
    $qrLimitsScript = '';
}
if (basename($qrLimitsScript) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

/** @var string tblSettings key - the largest picture-format code (decision 0070; no seeded row, the default applies until saved). */
if (!defined('CUERCODE_SETTING_PICTURE_MAX_SIZE')) {
    define('CUERCODE_SETTING_PICTURE_MAX_SIZE', 'picture_max_size_px');
}
/** @var int Its default (decision 0070). */
if (!defined('CUERCODE_PICTURE_MAX_SIZE_DEFAULT')) {
    define('CUERCODE_PICTURE_MAX_SIZE_DEFAULT', 3000);
}
/** @var int The smallest a Global Admin may set it to. */
if (!defined('CUERCODE_PICTURE_MAX_SIZE_MIN')) {
    define('CUERCODE_PICTURE_MAX_SIZE_MIN', 500);
}
/** @var int The largest a Global Admin may set it to (the size limit of every format). */
if (!defined('CUERCODE_PICTURE_MAX_SIZE_MAX')) {
    define('CUERCODE_PICTURE_MAX_SIZE_MAX', 4000);
}

/**
 * 📐 The largest picture-format code, in pixels (decision 0070, setting
 *    picture_max_size_px). A missing, non-numeric or out-of-range value
 *    means the default (3000).
 *
 * @param callable|null $configGetter fn(string $key, mixed $default): mixed; null uses getConfig()
 * @return int
 */
function qrPictureMaxSize(?callable $configGetter = null): int
{
    $raw = '';
    if ($configGetter !== null) {
        $raw = $configGetter(CUERCODE_SETTING_PICTURE_MAX_SIZE, '');
    } elseif (function_exists('getConfig')) {
        $raw = getConfig(CUERCODE_SETTING_PICTURE_MAX_SIZE, '');
    }
    $raw = trim((string) $raw);
    if ($raw === '' || !ctype_digit($raw)) {
        return CUERCODE_PICTURE_MAX_SIZE_DEFAULT;
    }
    $value = (int) $raw;
    if ($value < CUERCODE_PICTURE_MAX_SIZE_MIN || $value > CUERCODE_PICTURE_MAX_SIZE_MAX) {
        return CUERCODE_PICTURE_MAX_SIZE_DEFAULT;
    }

    return $value;
}

/**
 * 🖼️ Is this output format a picture (PNG, JPEG, GIF, WebP), rather than
 *    shapes (SVG, PDF)? PURE.
 *
 * @param string $format
 * @return bool
 */
function qrFormatIsPicture(string $format): bool
{
    return in_array(strtolower(trim($format)), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true);
}

/**
 * 🗣️ The plain note for a picture drawn at the cap (decision 0070). PURE.
 *
 * @param string $format The picture's format
 * @param int    $cap    qrPictureMaxSize()
 * @return string
 */
function qrPictureCapNote(string $format, int $cap): string
{
    $name = strtoupper(strtolower(trim($format)));
    if ($name === 'JPG') {
        $name = 'JPEG';
    }

    // 🗣️ Round twenty, Info (#208): never "this one is 3,000 pixels" - a
    //    frame and its label are added around the code (3,048 x 3,088 with a
    //    bottom label), and a short code may be drawn smaller than the cap.
    return $name . ' pictures are made at most ' . number_format($cap) . ' pixels wide, so the code in this one was drawn no larger than that'
        . ' (a frame and its label are added around it). For a bigger print, choose SVG or PDF: they can be up to ' . number_format(CUERCODE_PICTURE_MAX_SIZE_MAX)
        . ' pixels and stay sharp at any size.';
}

/**
 * ✂️ A customisation with a picture format's size brought down to the cap,
 *    and the note to give when it was (decision 0070). SVG and PDF, and a
 *    size within the cap, are left as they are.
 *
 * @param array<string, mixed> $customization
 * @param int|null             $cap Null uses qrPictureMaxSize()
 * @return array{customization: array<string, mixed>, note: string|null}
 */
function qrCapPictureSize(array $customization, ?int $cap = null): array
{
    $format = 'png';
    if (isset($customization['format']) && is_string($customization['format'])) {
        $format = $customization['format'];
    }
    if (!qrFormatIsPicture($format) || !isset($customization['size']) || !is_numeric($customization['size'])) {
        return ['customization' => $customization, 'note' => null];
    }

    if ($cap === null) {
        $cap = qrPictureMaxSize();
    }
    if ((int) $customization['size'] <= $cap) {
        return ['customization' => $customization, 'note' => null];
    }

    $customization['size'] = $cap;

    return ['customization' => $customization, 'note' => qrPictureCapNote($format, $cap)];
}
