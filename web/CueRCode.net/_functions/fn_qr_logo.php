<?php
/**
 * ==============================================================================
 * 🖼️ CueRCode - Logo Overlay for QR Codes
 * ==============================================================================
 *
 * Path: _functions/fn_qr_logo.php
 *
 * Provides functions for overlaying logos (brand marks, icons, images) onto
 * generated QR codes. Supports both raster (PNG, JPG, GIF, WEBP) and vector
 * (SVG) QR code outputs.
 *
 * Logos can come from three sources:
 *   1. Predefined logos stored in tblPredefinedLogos (referenced by numeric ID)
 *   2. Base64-encoded uploads (data: URIs from the browser)
 *   3. Server file paths (for pre-uploaded logos)
 *
 * For raster QR codes, the logo is overlaid using GD library functions with
 * alpha channel preservation. For SVG QR codes, a base64-encoded <image>
 * element is inserted into the SVG markup.
 *
 * @package     CueRCode
 * @subpackage  QR Generation
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       Phase 2
 * @see         https://www.php.net/manual/en/book.image.php GD library documentation
 * @see         https://www.php.net/manual/en/function.imagecreatefromstring.php
 * @see         https://www.php.net/manual/en/function.imagecopyresampled.php
 * @see         https://developer.mozilla.org/en-US/docs/Web/SVG/Element/image SVG image element
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFilenameValue = $_SERVER['SCRIPT_FILENAME'];
} else {
    $scriptFilenameValue = '';
}
if (basename($scriptFilenameValue) === basename(__FILE__)) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied.');
}

// 🔀 #151: cuercodeClampInt() (PHP 8.6 clamp() where it exists, max(min()) otherwise).
//    Loaded here as well as by bootstrap.php so this file works when loaded on its
//    own (the tests and the cron runner do that). require_once does nothing twice.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_compat.php';
// 🙈 logErrorKind(): a failure is logged by its kind, never its message.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_log_mask.php';

// ==============================================================================
// 🛡️ Resource limits for logo decode/processing (F-005)
// ==============================================================================
// Caps applied BEFORE any heavy image work (base64 decode -> disk -> GD) to
// prevent decompression / pixel "bombs": a small upload that decodes to a huge
// byte blob, or a tiny file that declares enormous pixel dimensions and would
// blow up memory when GD allocates the canvas. These are conservative, defensive
// caps that comfortably accommodate any real brand logo. Each is overridable via
// a define() set earlier (e.g. in bootstrap/config) so the owner can tune them
// without editing this file. Values follow this workstream's brief (2 MB decoded,
// 4096×4096 px); the SECURITY register's looser suggestion (8 MB / 8000²) can be
// adopted by defining the constants below.
// @see https://www.php.net/manual/en/function.getimagesize.php
if (!defined('CUERCODE_LOGO_MAX_DECODED_BYTES')) {
    // 📏 Max decoded image size in bytes (2 MB).
    define('CUERCODE_LOGO_MAX_DECODED_BYTES', 2 * 1024 * 1024);
}
if (!defined('CUERCODE_LOGO_MAX_WIDTH')) {
    // 📐 Max image width in pixels.
    define('CUERCODE_LOGO_MAX_WIDTH', 4096);
}
if (!defined('CUERCODE_LOGO_MAX_HEIGHT')) {
    // 📐 Max image height in pixels.
    define('CUERCODE_LOGO_MAX_HEIGHT', 4096);
}

// 📏 Decision 0068 (#205): the most pixels an uploaded PICTURE logo (PNG,
//    JPEG, GIF, WebP) may have on its longer side. A Global Admin sets it on
//    /admin/settings/ ("QR code generator"); the default is 2000. The
//    website's generator makes a larger picture smaller in the visitor's
//    browser before sending it; without JavaScript, and through the
//    programming interface, a larger picture is refused in plain words
//    (LOGO_TOO_LARGE). Vector (SVG) logos are not limited by it. The
//    4096 limits above stay as the outer bound (and for SVG canvases).
if (!defined('CUERCODE_SETTING_LOGO_MAX_SIDE')) {
    define('CUERCODE_SETTING_LOGO_MAX_SIDE', 'logo_max_side_px');
}
if (!defined('CUERCODE_LOGO_MAX_SIDE_DEFAULT')) {
    define('CUERCODE_LOGO_MAX_SIDE_DEFAULT', 2000);
}
if (!defined('CUERCODE_LOGO_MAX_SIDE_MIN')) {
    define('CUERCODE_LOGO_MAX_SIDE_MIN', 100);
}
if (!defined('CUERCODE_LOGO_MAX_SIDE_MAX')) {
    define('CUERCODE_LOGO_MAX_SIDE_MAX', 4096);
}

// ==============================================================================
// 📦 #208 M1: room in a request for the largest logo
// ==============================================================================
// WHY (plain English). The programming interface used to refuse any request
// over 256 KB, but the logo limit is 2 MB, and the website sends its logo
// through the same programming interface. A photo logo made smaller in the
// browser (often 0.5 to 2 MB) was therefore refused with a technical message
// on both the preview and the download (round-nineteen check, M1).
//
// Now the request limit for the few routes that carry ONE picture (making a
// code, the preview, bulk generation, changing a saved code, a profile
// picture) is WORKED OUT FROM the logo limit, so the two can never disagree
// again: a request may be as large as the largest logo written out as text
// (base64 is 4 characters for every 3 bytes), plus an eighth for characters
// some JSON writers escape ("/" becomes "\/"), plus 64 KB for everything
// else - about 3.1 MB for the 2 MB logo limit. Every other route keeps the
// ordinary limit (256 KB, setting api_max_request_body_bytes).
//
// Memory, measured on PHP 8.4.27 with GD built in (where picture memory
// counts towards the 128 MB limit), 2026-11-30: the request's text is let go
// as soon as it is decoded (api/v1/index.php), so it adds nothing while the
// code is drawn; a 2000 x 2000 logo of almost 2 MB adds about 18 MB to a
// 3,000-pixel PNG with a frame (77 MB without a logo, 95 MB with it). A body
// of that size made only of tiny JSON pieces (1.6 million zeros) would cost
// 32 MB just to decode, so a body over the ordinary limit may hold at most
// CUERCODE_API_LARGE_BODY_MAX_PARTS pieces (brackets and commas): decoding
// the worst such body costs 6.3 MB, and a real request has a few dozen.
if (!defined('CUERCODE_API_ORDINARY_BODY_BYTES')) {
    // 📏 The ordinary request limit when no setting is saved (256 KB).
    define('CUERCODE_API_ORDINARY_BODY_BYTES', 262144);
}
if (!defined('CUERCODE_API_BODY_OTHER_FIELDS_BYTES')) {
    // 📏 Room for everything in a picture-carrying request except the picture.
    define('CUERCODE_API_BODY_OTHER_FIELDS_BYTES', 65536);
}
if (!defined('CUERCODE_API_LARGE_BODY_MAX_PARTS')) {
    // 🧱 Most brackets and commas in a body over the ordinary limit.
    define('CUERCODE_API_LARGE_BODY_MAX_PARTS', 16384);
}

/**
 * 📦 The largest request that can carry one logo of the largest allowed size
 *    (CUERCODE_LOGO_MAX_DECODED_BYTES), in bytes (#208 M1). PURE.
 *
 * @return int About 3.1 MB for the 2 MB logo limit
 */
function apiPictureRequestBodyBytes(): int
{
    // 🔢 A data address writes 3 bytes as 4 characters (base64).
    $base64Length = (int) (ceil(CUERCODE_LOGO_MAX_DECODED_BYTES / 3) * 4);

    // ➕ An eighth more for escaped characters, and the rest of the request.
    return $base64Length + intdiv($base64Length, 8) + CUERCODE_API_BODY_OTHER_FIELDS_BYTES;
}

/**
 * 📏 The request limit for one route (#208 M1). PURE.
 *
 * @param int  $configured     The api_max_request_body_bytes setting (0 or less = the default)
 * @param bool $carriesPicture The route takes an uploaded logo or profile picture
 * @return int Bytes
 */
function apiRequestBodyLimit(int $configured, bool $carriesPicture): int
{
    $limit = $configured;
    if ($limit <= 0) {
        $limit = CUERCODE_API_ORDINARY_BODY_BYTES;
    }

    // 🖼️ A route that takes a picture always has room for the largest one.
    if ($carriesPicture) {
        $limit = max($limit, apiPictureRequestBodyBytes());
    }

    return $limit;
}

/**
 * 🧱 Does a request body over the ordinary limit hold too many JSON pieces
 *    (#208 M1)? Counts brackets and commas, which a logo's base64 text never
 *    contains. A body within the ordinary limit is never refused here. PURE.
 *
 * @param string $rawBody        The request body as received
 * @param int    $ordinaryLimit  apiRequestBodyLimit($configured, false)
 * @return bool True when it must be refused
 */
function apiRequestBodyHasTooManyParts(string $rawBody, int $ordinaryLimit): bool
{
    if (strlen($rawBody) <= $ordinaryLimit) {
        return false;
    }

    $parts = substr_count($rawBody, '{') + substr_count($rawBody, '[') + substr_count($rawBody, ',');

    return $parts > CUERCODE_API_LARGE_BODY_MAX_PARTS;
}

/**
 * 🗣️ A number of bytes in plain words ("256 KB", "3.1 MB", "2 MB"). PURE.
 *
 * @param int $bytes
 * @return string
 */
function qrPlainBytes(int $bytes): string
{
    if ($bytes < 1048576) {
        return (string) max(1, (int) round($bytes / 1024)) . ' KB';
    }

    // 📌 One decimal place, without a trailing ".0" ("2 MB", "3.1 MB").
    $megabytes = round($bytes / 1048576, 1);
    if ($megabytes === floor($megabytes)) {
        return (string) (int) $megabytes . ' MB';
    }

    return number_format($megabytes, 1) . ' MB';
}

/**
 * 🗣️ The plain refusal for a request that is too large (#208 M1). PURE.
 *
 * @param int  $limit          The route's limit in bytes
 * @param bool $carriesPicture The route takes a picture
 * @return string
 */
function apiRequestTooLargeMessage(int $limit, bool $carriesPicture): string
{
    if ($carriesPicture) {
        return 'What you sent is too large: the most this accepts is ' . qrPlainBytes($limit)
            . ', which is room for one logo or picture of up to ' . qrPlainBytes(CUERCODE_LOGO_MAX_DECODED_BYTES)
            . '. Send a smaller picture (the website makes large pictures smaller for you), or one picture shared by every code.';
    }

    return 'What you sent is too large: the most this accepts is ' . qrPlainBytes($limit) . '.';
}

/**
 * 📏 The most pixels an uploaded picture logo may have on its longer side
 *    (decision 0068, setting logo_max_side_px). A missing, non-numeric or
 *    out-of-range value means the default (2000).
 *
 * @param callable|null $configGetter fn(string $key, mixed $default): mixed; null uses getConfig()
 * @return int
 */
function qrLogoMaxSide(?callable $configGetter = null): int
{
    $raw = '';
    if ($configGetter !== null) {
        $raw = $configGetter(CUERCODE_SETTING_LOGO_MAX_SIDE, '');
    } elseif (function_exists('getConfig')) {
        $raw = getConfig(CUERCODE_SETTING_LOGO_MAX_SIDE, '');
    }
    $raw = trim((string) $raw);
    if ($raw === '' || !ctype_digit($raw)) {
        return CUERCODE_LOGO_MAX_SIDE_DEFAULT;
    }
    $value = (int) $raw;
    if ($value < CUERCODE_LOGO_MAX_SIDE_MIN || $value > CUERCODE_LOGO_MAX_SIDE_MAX) {
        return CUERCODE_LOGO_MAX_SIDE_DEFAULT;
    }

    return $value;
}

/**
 * 🗣️ The plain refusal for a picture logo over the limit (decision 0068).
 *
 * @param int $width  The picture's width in pixels
 * @param int $height Its height
 * @param int $limit  qrLogoMaxSide()
 * @return string
 */
function qrLogoTooLargeMessage(int $width, int $height, int $limit): string
{
    return 'The logo picture is ' . $width . ' x ' . $height . ' pixels. The largest allowed is '
        . $limit . ' pixels wide or high. Make it smaller and try again (the website does this for you when JavaScript is on), or use an SVG logo.';
}

/**
 * 🗣️ The plain refusal for a logo file over the byte limit (#208 M1). PURE.
 *
 * @param int $bytes The file's size once decoded
 * @return string
 */
function qrLogoTooManyBytesMessage(int $bytes): string
{
    // 📌 Rounded UP to two decimal places, so a file just over the limit
    //    never reads as the same number as the limit ("2.05 MB", not "2 MB").
    $megabytes = ceil($bytes / 1048576 * 100) / 100;

    return 'The logo file is ' . number_format($megabytes, 2) . ' MB. The largest allowed is ' . qrPlainBytes(CUERCODE_LOGO_MAX_DECODED_BYTES)
        . '. Make it smaller and try again (the website does this for you when JavaScript is on), or use an SVG logo.';
}

/**
 * 📏 Is an uploaded picture logo (a base64 data address in logo_data or
 *    logo) wider or taller than the limit? The plain refusal, or null
 *    (decision 0068). Reads only the picture's header, in memory. SVG logos,
 *    site logos, emoji and anything that is not a readable picture are left
 *    to the other checks (null here).
 *
 * @param array<string, mixed> $customization
 * @return string|null
 */
function rejectOversizedBase64Logo(array $customization): ?string
{
    $candidates = [];
    foreach (['logo_data', 'logo'] as $field) {
        if (isset($customization[$field]) && is_string($customization[$field])) {
            $candidates[] = $customization[$field];
        }
    }

    $limit = qrLogoMaxSide();
    foreach ($candidates as $candidate) {
        if (preg_match('/^data:image\/[a-zA-Z0-9+.-]+;base64,(.+)$/s', $candidate, $match) !== 1) {
            continue;
        }
        // 📦 #208 M1: a picture over the byte limit is refused in plain words.
        //    (Through the old 256 KB request limit it could never arrive; now a
        //    request has room for slightly more than the limit, and such a
        //    logo used to be left out of the code without a word.)
        //    Checked on the text's length first, so nothing is decoded.
        //    Round twenty, Info: base64 wrapped onto lines (spaces and line
        //    breaks, which the decoder skips) is counted WITHOUT them, so a
        //    picture just under the limit is no longer refused early.
        $base64Text    = rtrim($match[1]);
        $spacing       = strlen($base64Text) - strlen((string) preg_replace('/[\s]+/', '', $base64Text));
        $decodedLength = intdiv((strlen($base64Text) - $spacing) * 3, 4) - substr_count(substr($base64Text, -2), '=');
        if ($decodedLength > CUERCODE_LOGO_MAX_DECODED_BYTES) {
            return qrLogoTooManyBytesMessage($decodedLength);
        }
        $bytes = base64_decode($match[1], true);
        if ($bytes === false) {
            continue;
        }
        $info = @getimagesizefromstring($bytes);
        if (qrLogoRasterMime($info) === null) {
            continue;
        }
        $width  = (int) $info[0];
        $height = (int) $info[1];
        if ($width > $limit || $height > $limit) {
            return qrLogoTooLargeMessage($width, $height, $limit);
        }
    }

    return null;
}

/**
 * 🧠 Is there room for this many more bytes under PHP's memory limit, as it
 *    stands for this request? An unlimited limit (-1) always has room.
 *
 * @param int $bytes
 * @return bool
 * @see https://www.php.net/manual/en/ini.core.php#ini.memory-limit
 */
function qrMemoryRoomFor(int $bytes): bool
{
    $setting = trim((string) ini_get('memory_limit'));
    if ($setting === '' || $setting === '-1') {
        return true;
    }

    // 📏 "128M", "1G", "512K" or a plain number of bytes.
    $limit  = (int) $setting;
    $suffix = strtoupper(substr($setting, -1));
    if ($suffix === 'G') {
        $limit = $limit * 1073741824;
    } elseif ($suffix === 'M') {
        $limit = $limit * 1048576;
    } elseif ($suffix === 'K') {
        $limit = $limit * 1024;
    }
    if ($limit <= 0) {
        return true;
    }

    return memory_get_usage() + $bytes <= $limit;
}

/**
 * ✂️ Make an uploaded picture logo smaller on the server, keeping its shape
 *    and see-through parts (#208 L2). ONLY for a logo the site already
 *    keeps: a dynamic code's style saved before decision 0068 may hold a
 *    picture of 2,001 to 4,096 pixels, which the code's owner cannot send
 *    again. New logos are never shrunk here (decision 0068: the visitor's
 *    browser does it; the API refuses).
 *
 * A JPEG stays a JPEG (quality 90); anything else becomes a PNG with its
 * see-through parts, or a WebP (also see-through) when the PNG would be over
 * the byte limit and this PHP can write WebP.
 *
 * Memory: the original picture is held in full (4 bytes a pixel; a PNG
 * twice while it is read) and released before the code is drawn. It is only
 * tried when that fits (qrMemoryRoomFor()); measured on PHP 8.4.27 with GD
 * built in at 128 MB, see the #208 notes in CHANGELOG.md.
 *
 * @param string $dataUri 'data:image/...;base64,...'
 * @param int    $maxSide The longest side wanted (qrLogoMaxSide())
 * @return string|null The smaller picture's data address, or null when it
 *                     cannot be made (not a picture, too large to open, or
 *                     still over the byte limit)
 * @see https://www.php.net/manual/en/function.imagecopyresampled.php
 */
function qrLogoShrinkDataUri(string $dataUri, int $maxSide): ?string
{
    if (!extension_loaded('gd') || preg_match('/^data:image\/[a-zA-Z0-9+.-]+;base64,(.+)$/s', $dataUri, $match) !== 1) {
        return null;
    }
    $bytes = base64_decode($match[1], true);
    if (!is_string($bytes) || strlen($bytes) > CUERCODE_LOGO_MAX_DECODED_BYTES) {
        return null;
    }

    // 🔎 The header first: only a raster picture within the older outer limit.
    $info = @getimagesizefromstring($bytes);
    $mime = qrLogoRasterMime($info);
    if ($mime === null) {
        return null;
    }
    $width  = (int) $info[0];
    $height = (int) $info[1];
    if ($width > CUERCODE_LOGO_MAX_WIDTH || $height > CUERCODE_LOGO_MAX_HEIGHT || $width < 1 || $height < 1) {
        return null;
    }
    if ($width <= $maxSide && $height <= $maxSide) {
        return $dataUri;
    }

    // 🧠 Opening it must fit in this request's memory. Measured on PHP 8.4.27
    //    with GD built in: a picture costs 4 bytes a pixel once open, and
    //    GD's PNG reader holds a second full copy while it reads (a 4096 x
    //    4096 PNG needs 128 MB just to open, which never fits in 128 MB).
    //    When it does not fit, nothing is tried (a fatal "out of memory"
    //    would give the member a blank error) and the code is drawn in the
    //    plain style with the plain reason, as before.
    $openCost = $width * $height * 4;
    if ($mime === 'image/png') {
        $openCost = $openCost * 2;
    }
    $newCost = (int) ceil($maxSide * $maxSide * 4);
    if (!qrMemoryRoomFor($openCost + $newCost + 8 * 1048576)) {
        return null;
    }

    $source = @imagecreatefromstring($bytes);
    unset($bytes);
    if ($source === false) {
        return null;
    }

    // 📐 The longer side becomes $maxSide; the other keeps the shape.
    $scale     = $maxSide / max($width, $height);
    $newWidth  = max(1, (int) round($width * $scale));
    $newHeight = max(1, (int) round($height * $scale));

    $target = imagecreatetruecolor($newWidth, $newHeight);
    // 🫥 Start fully see-through, and copy see-through parts as they are.
    imagealphablending($target, false);
    imagesavealpha($target, true);
    imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
    imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    unset($source);

    $tries = [['image/png', 'imagepng', 9]];
    if ($mime === 'image/jpeg') {
        $tries = [['image/jpeg', 'imagejpeg', 90]];
    } elseif (function_exists('imagewebp')) {
        $tries[] = ['image/webp', 'imagewebp', 90];
    }
    foreach ($tries as $try) {
        ob_start();
        $written = $try[1]($target, null, $try[2]);
        $encoded = (string) ob_get_clean();
        if ($written === true && $encoded !== '' && strlen($encoded) <= CUERCODE_LOGO_MAX_DECODED_BYTES) {
            return 'data:' . $try[0] . ';base64,' . base64_encode($encoded);
        }
    }

    return null;
}

/**
 * 🧐 Is an uploaded logo (a base64 data address in logo_data or logo)
 *    something the drawing can use: a PNG, JPEG, GIF, WebP or SVG, as it says
 *    it is? The plain refusal, or null (#208, round nineteen: a damaged
 *    picture used to give a code without its logo and no word). Reads only
 *    the picture's header, in memory. Anything that is not a data address
 *    (a site logo, an emoji) is left to the other checks.
 *
 * @param array<string, mixed> $customization
 * @return string|null
 */
function rejectUnreadableBase64Logo(array $customization): ?string
{
    foreach (['logo_data', 'logo'] as $field) {
        if (!isset($customization[$field]) || !is_string($customization[$field])) {
            continue;
        }
        if (preg_match('/^data:image\/([a-zA-Z0-9+.-]+);base64,(.+)$/s', $customization[$field], $match) !== 1) {
            // 🗣️ Round twenty, L1 (#208): any OTHER data address (another
            //    kind of file, extra parts such as ";charset=", or not in
            //    base64) used to be dropped without a word, giving a code
            //    with no logo. Only "data:image/...;base64,..." can be drawn.
            if (stripos(ltrim($customization[$field]), 'data:') === 0) {
                return 'The logo was not sent as a picture file the site can use. Send it as "data:image/<kind>;base64,<the picture>", with nothing else in between (the website does this for you).';
            }
            continue;
        }
        $bytes = base64_decode($match[2], true);
        $kind  = null;
        if (is_string($bytes)) {
            $kind = detectEmbeddableLogoMime($bytes);
        }
        // 📌 A picture sent as a PNG (or JPEG...) must really be one: the
        //    drawing refuses an SVG sent under a picture's name, as on PHP 8.4.
        if ($kind === 'image/svg+xml' && strtolower($match[1]) !== 'svg+xml') {
            $kind = null;
        }
        // 🖼️ Round twenty, M3 (#208): a good header is not enough - a
        //    damaged picture behind it drew a code with an empty square and
        //    no word. A picture is now really opened, as the drawing will
        //    open it, when that fits in memory (the pixel limit keeps it
        //    within about 16 MB; a larger kept logo is left to the drawing's
        //    own memory-aware path, #208 L2).
        if ($kind !== null && $kind !== 'image/svg+xml' && is_string($bytes) && !qrLogoOpensAsPicture($bytes)) {
            $kind = null;
        }
        if ($kind === null) {
            return 'The logo could not be read as a PNG, JPEG, GIF, WebP or SVG picture. It may be damaged, or another kind of file with a picture\'s name. Open it in a picture program, save it again, and try again.';
        }
    }

    return null;
}

/**
 * 🖼️ Does this picture (PNG, JPEG, GIF or WebP) really open, as the drawing
 *    will open it (round twenty, M3, #208)? True also when it is too large
 *    to try within the memory left (then the drawing's own checks decide).
 *    The opened copy is released at once.
 *
 * @param string $bytes The picture file's bytes
 * @return bool
 */
function qrLogoOpensAsPicture(string $bytes): bool
{
    // ♻️ Round twenty, L4: bulk generation sends one shared logo with every
    //    item; it is opened once a request, not once an item.
    static $answers = [];
    $fingerprint = hash('sha256', $bytes);
    if (isset($answers[$fingerprint])) {
        return $answers[$fingerprint];
    }
    $answers[$fingerprint] = qrLogoOpensAsPictureNow($bytes);

    return $answers[$fingerprint];
}

/**
 * 🛡️ #212 round 23 M1: may a picture with this header be opened here? GD
 *    makes room for the WHOLE picture its header names before it reads a
 *    single dot, so a file of a few bytes can ask for gigabytes. This reads
 *    only the header (getimagesizefromstring()), and says yes only for a
 *    picture within the logo limits (CUERCODE_LOGO_MAX_WIDTH and _HEIGHT)
 *    whose opening fits in the memory left, and, when $width and $height are
 *    given, whose header names exactly that size.
 *
 * @param string   $bytes  A picture file's bytes
 * @param int|null $width  The size the picture must have (null = any within the limits)
 * @param int|null $height
 * @return bool
 * @see https://www.php.net/manual/en/function.getimagesizefromstring.php
 */
function qrPictureHeaderFits(string $bytes, ?int $width = null, ?int $height = null): bool
{
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info)) {
        return false;
    }
    $realWidth  = (int) $info[0];
    $realHeight = (int) $info[1];
    if ($realWidth < 1 || $realHeight < 1 || $realWidth > CUERCODE_LOGO_MAX_WIDTH || $realHeight > CUERCODE_LOGO_MAX_HEIGHT) {
        return false;
    }
    if (($width !== null && $realWidth !== $width) || ($height !== null && $realHeight !== $height)) {
        return false;
    }

    // 🧠 4 bytes a dot once open, and a second copy while some readers work.
    return qrMemoryRoomFor($realWidth * $realHeight * 8 + 8388608);
}

/**
 * 🎞️ An animated WebP's FIRST FRAME as a still PNG, at the picture's full
 *    size (#212 L2). GD cannot open an animated WebP at all, so a logo the
 *    documents promise is "drawn from its first frame" was refused as
 *    damaged. Any other picture gives null (it is used as it is).
 *
 *    How: the WebP file is a list of "chunks" (Google's WebP container
 *    format). The first animation frame (ANMF) holds an ordinary still
 *    picture (VP8 or VP8L, with an ALPH chunk for see-through parts), which
 *    is copied into a still WebP of its own, opened with GD, and placed
 *    where the frame sits on the animation's canvas (the rest stays
 *    see-through). Every length is checked against the file, so a damaged
 *    or crafted file gives null, never a read past the end.
 *
 * @param string $bytes A picture file's bytes
 * @return string|null PNG bytes, or null when not an animated WebP (or its frame cannot be read)
 * @see https://developers.google.com/speed/webp/docs/riff_container
 */
function qrLogoWebpFirstFrame(string $bytes): ?string
{
    // 🔎 RIFF....WEBPVP8X, with the "animation" flag (bit 2 of byte 20).
    if (strlen($bytes) < 30 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 8) !== 'WEBPVP8X' || (ord($bytes[20]) & 0x02) === 0) {
        return null;
    }
    $u24 = static function (string $data, int $at): int {
        return ord($data[$at]) | (ord($data[$at + 1]) << 8) | (ord($data[$at + 2]) << 16);
    };
    $canvasWidth  = 1 + $u24($bytes, 24);
    $canvasHeight = 1 + $u24($bytes, 27);
    if ($canvasWidth > CUERCODE_LOGO_MAX_WIDTH || $canvasHeight > CUERCODE_LOGO_MAX_HEIGHT || !qrMemoryRoomFor($canvasWidth * $canvasHeight * 10 + 8388608)) {
        return null;
    }

    // 🧱 The chunks: four letters, a 4-byte length, the data, padded to even.
    $chunks = static function (string $data, int $from, int $to): array {
        $found = [];
        $at    = $from;
        while ($at + 8 <= $to) {
            $length = unpack('V', substr($data, $at + 4, 4))[1];
            if ($length < 0 || $at + 8 + $length > $to) {
                return [];
            }
            $found[] = ['name' => substr($data, $at, 4), 'at' => $at, 'length' => $length];
            $at += 8 + $length + ($length % 2);
        }
        return $found;
    };

    $frame = null;
    foreach ($chunks($bytes, 12, strlen($bytes)) as $chunk) {
        if ($chunk['name'] === 'ANMF' && $chunk['length'] >= 24) {
            $frame = $chunk;
            break;
        }
    }
    if ($frame === null) {
        return null;
    }

    // 🎞️ The frame: where it sits, its size, then its own chunks.
    $start  = $frame['at'] + 8;
    $left   = 2 * $u24($bytes, $start);
    $top    = 2 * $u24($bytes, $start + 3);
    $width  = 1 + $u24($bytes, $start + 6);
    $height = 1 + $u24($bytes, $start + 9);
    $alpha  = '';
    $image  = '';
    $kind   = '';
    foreach ($chunks($bytes, $start + 16, $start + $frame['length']) as $part) {
        $whole = substr($bytes, $part['at'], 8 + $part['length'] + ($part['length'] % 2));
        if ($part['name'] === 'ALPH' && $alpha === '') {
            $alpha = $whole;
        } elseif (($part['name'] === 'VP8 ' || $part['name'] === 'VP8L') && $image === '') {
            $image = $whole;
            $kind  = $part['name'];
        }
    }
    if ($image === '' || $left + $width > $canvasWidth || $top + $height > $canvasHeight) {
        return null;
    }

    // 🖼️ A still WebP of the frame: a lossy one with see-through parts needs
    //    the extended header (VP8X, "has alpha") before its ALPH chunk.
    $body = $image;
    if ($kind === 'VP8 ' && $alpha !== '') {
        $header = chr(0x10) . "\x00\x00\x00" . substr(pack('V', $width - 1), 0, 3) . substr(pack('V', $height - 1), 0, 3);
        $body   = 'VP8X' . pack('V', 10) . $header . $alpha . $image;
    }
    $still = 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;

    // 🛡️ Round 23 M1: the still picture inside the frame carries its OWN size.
    //    A frame that says 10 x 10 can hold a picture that says 16383 x 16383,
    //    and opening that made GD ask for about 2 GB (a 142-byte file, from the
    //    public preview). Its header must name exactly the frame's size.
    if (!qrPictureHeaderFits($still, $width, $height)) {
        return null;
    }

    try {
        $opened = @imagecreatefromstring($still);
    } catch (\Throwable $e) {
        return null;
    }
    if (!($opened instanceof \GdImage) || imagesx($opened) !== $width || imagesy($opened) !== $height) {
        return null;
    }

    // 🧩 On the full canvas, see-through around the frame.
    $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);
    imagealphablending($canvas, false);
    imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
    imagecopy($canvas, $opened, $left, $top, 0, 0, $width, $height);
    unset($opened);
    imagesavealpha($canvas, true);
    ob_start();
    imagepng($canvas);
    $png = (string) ob_get_clean();
    unset($canvas);

    if ($png === '') {
        return null;
    }

    return $png;
}

/** @var string #212 L4: said when an SVG logo cannot be drawn into a picture on this server. */
if (!defined('CUERCODE_QR_SVG_LOGO_PICTURE_NOTE')) {
    define('CUERCODE_QR_SVG_LOGO_PICTURE_NOTE', 'Your logo is an SVG drawing, and this server cannot draw SVG logos into PNG, JPEG, GIF, WebP or PDF files, so this code was made without it (with no empty space in the middle). Choose SVG as the format to include your logo, or upload the logo as a PNG, JPEG, GIF or WebP picture.');
}

/** @var string #212 L4: said when any logo could not be drawn after all (its space stays empty). */
if (!defined('CUERCODE_QR_LOGO_NOT_DRAWN_NOTE')) {
    define('CUERCODE_QR_LOGO_NOT_DRAWN_NOTE', 'Your logo could not be drawn on this picture, so the space kept for it in the middle is empty. The code still reads. Try SVG as the format, or upload the logo again as a PNG or JPEG picture.');
}

/**
 * 🖼️ #212 L4: is this logo an SVG drawing that this server cannot draw into
 *    a picture (PNG, JPEG, GIF, WebP, or the picture inside a PDF)? GD has no
 *    SVG reader; loadLogoImage() uses a PNG twin (every site logo and emoji
 *    has one) or the Imagick extension. Without either, the code used to be
 *    drawn with the logo's space kept and nothing in it, and no word.
 *    Reads only the logo's first bytes or its file name; writes nothing.
 *
 * @param mixed $logoInput The customisation's logo (a site logo's number, emoji:..., a data address or a path)
 * @return bool
 */
function qrLogoSvgCannotBePictured(mixed $logoInput): bool
{
    // 🧰 Imagick can draw SVG (loadLogoImage() step 2); if that still fails,
    //    the drawing says so (CUERCODE_QR_LOGO_NOT_DRAWN_NOTE).
    if (extension_loaded('imagick')) {
        return false;
    }
    if (!is_string($logoInput) && !is_int($logoInput)) {
        return false;
    }

    // 📦 An uploaded logo (a data address): is it an SVG?
    if (is_string($logoInput) && stripos(ltrim($logoInput), 'data:') === 0) {
        if (preg_match('/^data:image\/([a-zA-Z0-9+.-]+);base64,(.+)$/s', trim($logoInput), $match) !== 1) {
            return false;
        }
        $bytes = base64_decode($match[2], true);
        if (!is_string($bytes)) {
            return false;
        }
        return detectEmbeddableLogoMime($bytes) === 'image/svg+xml';
    }

    // 📁 A site logo, an emoji or a kept file: an .svg with no PNG twin.
    $path = getLogoPath($logoInput);
    if ($path === null || strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) !== 'svg') {
        return false;
    }
    $twin = pathinfo($path, PATHINFO_DIRNAME) . DIRECTORY_SEPARATOR . pathinfo($path, PATHINFO_FILENAME) . '.png';

    return !is_file($twin);
}

/**
 * 🖼️ #212 L4: leave a logo out of a PICTURE when this server cannot draw it
 *    (qrLogoSvgCannotBePictured()), so the code has no empty square, and say
 *    so. SVG output always keeps it (the logo is put in as it is).
 *
 * @param array<string, mixed> $customization
 * @param string               $drawFormat    The format actually drawn (a PDF with a logo is drawn as PNG)
 * @return array{customization: array<string, mixed>, note: string|null}
 */
function qrLeaveOutUndrawableLogo(array $customization, string $drawFormat): array
{
    if ($drawFormat === 'svg' || empty($customization['logo']) || !qrLogoSvgCannotBePictured($customization['logo'])) {
        return ['customization' => $customization, 'note' => null];
    }
    unset($customization['logo'], $customization['logo_data'], $customization['logo_mime']);

    return ['customization' => $customization, 'note' => CUERCODE_QR_SVG_LOGO_PICTURE_NOTE];
}

/**
 * 🖼️ qrLogoOpensAsPicture()'s work, without the memory of earlier answers.
 *
 * @param string $bytes
 * @return bool
 */
function qrLogoOpensAsPictureNow(string $bytes): bool
{
    // 🎞️ #212 L2: an animated WebP is drawn from its first frame.
    $firstFrame = qrLogoWebpFirstFrame($bytes);
    if ($firstFrame !== null) {
        $bytes = $firstFrame;
    }

    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || (int) $info[0] <= 0 || (int) $info[1] <= 0) {
        return false;
    }
    $side = qrLogoMaxSide();
    if ((int) $info[0] > $side || (int) $info[1] > $side || !qrMemoryRoomFor((int) $info[0] * (int) $info[1] * 5 + 8388608)) {
        return true;
    }

    try {
        $opened = @imagecreatefromstring($bytes);
    } catch (\Throwable $e) {
        return false;
    }
    if (!($opened instanceof \GdImage)) {
        return false;
    }
    unset($opened);

    return true;
}

/**
 * 🛂 Every check on an uploaded logo, in one place (#208 M2), with the error
 *    code each refusal is answered with (422):
 *      1. an SVG with active content                  - LOGO_SVG_REJECTED (F-024)
 *      2. a file over the byte limit, or a picture
 *         wider or taller than the pixel limit        - LOGO_TOO_LARGE (decision 0068)
 *      3. not a readable PNG, JPEG, GIF, WebP or SVG  - LOGO_NOT_USABLE
 *    Used by making a code, the preview, changing a saved code, a dynamic
 *    code's style, the no-JavaScript form and each item of bulk generation
 *    (which used to leave a refused logo out of its codes without a word).
 *
 * @param array<string, mixed> $customization After buildCustomizationFromRequest()
 * @return array{errorCode: string, message: string}|null Null when there is nothing to refuse
 */
function qrUploadedLogoRefusal(array $customization): ?array
{
    $svgProblem = rejectUnsafeBase64SvgLogo($customization);
    if ($svgProblem !== null) {
        return ['errorCode' => 'LOGO_SVG_REJECTED', 'message' => $svgProblem];
    }

    $sizeProblem = rejectOversizedBase64Logo($customization);
    if ($sizeProblem !== null) {
        return ['errorCode' => 'LOGO_TOO_LARGE', 'message' => $sizeProblem];
    }

    $readProblem = rejectUnreadableBase64Logo($customization);
    if ($readProblem !== null) {
        return ['errorCode' => 'LOGO_NOT_USABLE', 'message' => $readProblem];
    }

    return null;
}

// ==============================================================================
// 🖼️ overlayLogoOnRaster() - Overlay logo on raster QR code image
// ==============================================================================

/**
 * 🖼️ Overlay a logo image onto a raster (GD-based) QR code image
 *
 * Loads the QR code image from a binary string, loads the logo from a file
 * path, resizes the logo to the target percentage of the QR dimensions,
 * centers it, and composites it onto the QR code.
 *
 * Optionally adds a white circular or rounded padding area behind the logo
 * for better visibility against the dark QR code modules.
 *
 * The result is returned as a binary image string in the specified format.
 *
 * @param string $qrImageData The raw QR code image data (binary string)
 * @param string $logoPath    Absolute path to the logo image file
 * @param array  $config      Logo configuration:
 *   - 'size_pct'     (int)    Logo size as percentage of QR code width (default: 20)
 *   - 'padding'      (bool)   Whether to add white padding behind logo (default: true)
 *   - 'padding_pct'  (int)    Padding size as percentage of logo size (default: 15)
 *   - 'padding_shape'(string) Padding shape: 'circle', 'rounded', 'square' (default: 'circle')
 *   - 'output_format'(string) Output format: 'png', 'jpg', 'gif', 'webp' (default: 'png')
 *
 * @return string The composited image as a binary string in the specified format
 *
 * @throws \RuntimeException If GD library is not available or image processing fails
 *
 * @see https://www.php.net/manual/en/function.imagecreatefromstring.php
 * @see https://www.php.net/manual/en/function.imagecopyresampled.php
 * @see https://www.php.net/manual/en/function.imagesavealpha.php
 * @see https://www.php.net/manual/en/function.imagealphablending.php
 *
 * @example
 *   $qrWithLogo = overlayLogoOnRaster(
 *       $qrImageData,
 *       '/path/to/logo.png',
 *       ['size_pct' => 20, 'padding' => true, 'padding_shape' => 'circle']
 *   );
 */
function overlayLogoOnRaster(string $qrImageData, string $logoPath, array $config = []): string
{
    // ✅ Verify GD library is available
    // @see https://www.php.net/manual/en/book.image.php
    if (!extension_loaded('gd')) {
        throw new \RuntimeException(
            'GD library is required for raster logo overlay but is not installed. '
            . 'Enable the php-gd extension in your PHP configuration.'
        );
    }

    // 📌 Extract configuration with defaults
    if (isset($config['size_pct'])) {
        $sizePctRaw = (int) $config['size_pct'];
    } else {
        $sizePctRaw = 20;
    }
    $sizePct = cuercodeClampInt($sizePctRaw, 5, 40);

    if (isset($config['padding'])) {
        $addPadding = (bool) $config['padding'];
    } else {
        $addPadding = true;
    }

    if (isset($config['padding_pct'])) {
        $paddingPctRaw = (int) $config['padding_pct'];
    } else {
        $paddingPctRaw = 15;
    }
    $paddingPct = cuercodeClampInt($paddingPctRaw, 0, 50);

    // 🖼️ #194: the size and white space actually drawn, so the code stays
    //    readable (qrLogoDrawnSize(), fn_qr_options.php).
    if (function_exists('qrLogoDrawnSize')) {
        $drawnPadding = 0;
        if ($addPadding) {
            $drawnPadding = $paddingPct;
        }
        $drawnLogo = qrLogoDrawnSize($sizePct, $drawnPadding);
        $sizePct   = $drawnLogo['size'];
        if ($addPadding) {
            $paddingPct = $drawnLogo['padding'];
        }
    }

    if (isset($config['padding_shape'])) {
        $paddingShapeValue = $config['padding_shape'];
    } else {
        $paddingShapeValue = 'circle';
    }
    $paddingShape = strtolower(trim($paddingShapeValue));

    if (isset($config['output_format'])) {
        $outputFormatValue = $config['output_format'];
    } else {
        $outputFormatValue = 'png';
    }
    $outputFormat = strtolower(trim($outputFormatValue));

    // ==================================================================
    // 📷 Load the QR code image from binary string
    // @see https://www.php.net/manual/en/function.imagecreatefromstring.php
    // ==================================================================
    $qrImage = @imagecreatefromstring($qrImageData);

    if ($qrImage === false) {
        throw new \RuntimeException(
            'Failed to load QR code image data. The image data may be corrupted or in an unsupported format.'
        );
    }

    // 📌 Enable alpha blending for proper transparency handling
    // @see https://www.php.net/manual/en/function.imagealphablending.php
    imagealphablending($qrImage, true);
    // @see https://www.php.net/manual/en/function.imagesavealpha.php
    imagesavealpha($qrImage, true);

    // 📌 Get QR code dimensions
    // @see https://www.php.net/manual/en/function.imagesx.php
    $qrWidth  = imagesx($qrImage);
    $qrHeight = imagesy($qrImage);

    // ==================================================================
    // 🖼️ Load the logo image
    // @see https://www.php.net/manual/en/function.imagecreatefromstring.php
    // ==================================================================
    $logoImage = loadLogoImage($logoPath);

    if ($logoImage === null) {
        // ⚠️ Logo could not be loaded - return original QR code unchanged
        if (function_exists('logError')) {
            logError(
                'warning',
                'Logo image could not be loaded',
                'Path: ' . $logoPath
            );
        }

        // 📌 Return original QR image as string
        return renderGdImageToString($qrImage, $outputFormat);
    }

    // 📌 Get logo dimensions
    $logoOrigWidth  = imagesx($logoImage);
    $logoOrigHeight = imagesy($logoImage);

    // ==================================================================
    // 📐 Calculate logo target size
    // The logo should be {sizePct}% of the QR code width/height.
    // Aspect ratio is preserved (fit within the target area).
    // ==================================================================
    $targetLogoWidth  = (int) round($qrWidth * ($sizePct / 100));
    $targetLogoHeight = (int) round($qrHeight * ($sizePct / 100));

    // 📌 Preserve aspect ratio: fit within target dimensions
    // @see https://www.php.net/manual/en/function.min.php
    $scaleX = $targetLogoWidth / max(1, $logoOrigWidth);
    $scaleY = $targetLogoHeight / max(1, $logoOrigHeight);
    $scale  = min($scaleX, $scaleY);

    $scaledLogoWidth  = max(1, (int) round($logoOrigWidth * $scale));
    $scaledLogoHeight = max(1, (int) round($logoOrigHeight * $scale));

    // ==================================================================
    // 📍 Calculate centering position
    // The logo is placed at the exact center of the QR code.
    // ==================================================================
    $logoX = (int) round(($qrWidth - $scaledLogoWidth) / 2);
    $logoY = (int) round(($qrHeight - $scaledLogoHeight) / 2);

    // ==================================================================
    // ⬜ Draw padding/background behind the logo (if enabled)
    // This creates a white area behind the logo for better visibility.
    // @see https://www.php.net/manual/en/function.imagefilledellipse.php
    // @see https://www.php.net/manual/en/function.imagefilledrectangle.php
    // ==================================================================
    if ($addPadding) {
        $paddingX = (int) round($scaledLogoWidth * ($paddingPct / 100));
        $paddingY = (int) round($scaledLogoHeight * ($paddingPct / 100));

        // 📌 Allocate white colour for the padding background
        // @see https://www.php.net/manual/en/function.imagecolorallocate.php
        $white = imagecolorallocate($qrImage, 255, 255, 255);

        if ($paddingShape === 'circle') {
            // ⭕ Circular padding behind logo
            // @see https://www.php.net/manual/en/function.imagefilledellipse.php
            $ellipseWidth  = $scaledLogoWidth + ($paddingX * 2);
            $ellipseHeight = $scaledLogoHeight + ($paddingY * 2);
            $centerX       = $logoX + (int) round($scaledLogoWidth / 2);
            $centerY       = $logoY + (int) round($scaledLogoHeight / 2);

            imagefilledellipse(
                $qrImage,
                $centerX,
                $centerY,
                $ellipseWidth,
                $ellipseHeight,
                $white
            );
        } elseif ($paddingShape === 'rounded') {
            // 🔲 Rounded rectangle padding behind logo
            // GD doesn't have a native rounded rect function, so we draw
            // a rectangle and circles at the corners.
            $padLeft   = $logoX - $paddingX;
            $padTop    = $logoY - $paddingY;
            $padRight  = $logoX + $scaledLogoWidth + $paddingX;
            $padBottom = $logoY + $scaledLogoHeight + $paddingY;
            $radius    = min($paddingX, $paddingY);

            // 📌 Draw the main rectangle
            // @see https://www.php.net/manual/en/function.imagefilledrectangle.php
            imagefilledrectangle($qrImage, $padLeft + $radius, $padTop, $padRight - $radius, $padBottom, $white);
            imagefilledrectangle($qrImage, $padLeft, $padTop + $radius, $padRight, $padBottom - $radius, $white);

            // 📌 Draw corner circles for rounded effect
            // @see https://www.php.net/manual/en/function.imagefilledellipse.php
            imagefilledellipse($qrImage, $padLeft + $radius, $padTop + $radius, $radius * 2, $radius * 2, $white);
            imagefilledellipse($qrImage, $padRight - $radius, $padTop + $radius, $radius * 2, $radius * 2, $white);
            imagefilledellipse($qrImage, $padLeft + $radius, $padBottom - $radius, $radius * 2, $radius * 2, $white);
            imagefilledellipse($qrImage, $padRight - $radius, $padBottom - $radius, $radius * 2, $radius * 2, $white);
        } else {
            // ⬜ Square padding behind logo
            // @see https://www.php.net/manual/en/function.imagefilledrectangle.php
            imagefilledrectangle(
                $qrImage,
                $logoX - $paddingX,
                $logoY - $paddingY,
                $logoX + $scaledLogoWidth + $paddingX,
                $logoY + $scaledLogoHeight + $paddingY,
                $white
            );
        }
    }

    // ==================================================================
    // 🖼️ Overlay the logo onto the QR code
    // Uses imagecopyresampled() for high-quality resampling with alpha
    // channel preservation.
    // @see https://www.php.net/manual/en/function.imagecopyresampled.php
    // ==================================================================
    imagecopyresampled(
        $qrImage,           // Destination image (QR code)
        $logoImage,          // Source image (logo)
        $logoX,              // Destination X (centered)
        $logoY,              // Destination Y (centered)
        0,                   // Source X (full logo)
        0,                   // Source Y (full logo)
        $scaledLogoWidth,    // Destination width (scaled)
        $scaledLogoHeight,   // Destination height (scaled)
        $logoOrigWidth,      // Source width (original)
        $logoOrigHeight      // Source height (original)
    );

    // 🧠 #207 (decision 0070): the full-size logo (up to 2000 x 2000, 16 MB)
    //    is released before the picture is written out, which (for PNG)
    //    needs a full extra copy of the code's picture.
    unset($logoImage);

    // ==================================================================
    // 📦 Render the final image to a binary string
    // ==================================================================
    $result = renderGdImageToString($qrImage, $outputFormat);

    // 🧹 $qrImage and $logoImage are released automatically once this
    // function returns and nothing refers to them any more - imagedestroy()
    // was removed deliberately (#117): it has done NOTHING since PHP 8.0
    // (GD images are objects, freed like any other object) and PHP 8.5
    // prints a "deprecated" warning every time it is called. Do not add it
    // back.
    return $result;
}

// ==============================================================================
// 📐 overlayLogoOnSVG() - Overlay logo on SVG QR code
// ==============================================================================

/**
 * 📐 Overlay a logo image onto an SVG QR code
 *
 * Parses the SVG content to find the viewBox dimensions, base64-encodes
 * the logo image, and inserts an <image> element centered within the SVG.
 *
 * @param string $svgContent The SVG markup string
 * @param string $logoPath   Absolute path to the logo image file
 * @param array  $config     Logo configuration:
 *   - 'size_pct'     (int) Logo size as percentage of SVG dimensions (default: 20)
 *
 * @return string The modified SVG markup with embedded logo
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/SVG/Element/image
 * @see https://www.php.net/manual/en/function.base64-encode.php
 * @see https://www.php.net/manual/en/function.preg-match.php
 *
 * @example
 *   $svgWithLogo = overlayLogoOnSVG(
 *       $svgContent,
 *       '/path/to/logo.png',
 *       ['size_pct' => 20]
 *   );
 */
function overlayLogoOnSVG(string $svgContent, string $logoPath, array $config = []): string
{
    // 📌 Extract configuration with defaults
    if (isset($config['size_pct'])) {
        $svgSizePctRaw = (int) $config['size_pct'];
    } else {
        $svgSizePctRaw = 20;
    }
    $sizePct = cuercodeClampInt($svgSizePctRaw, 5, 40);
    // 🖼️ #194: at most 35% wide, so the code stays readable (no white space in SVG).
    if (function_exists('qrLogoDrawnSize')) {
        $sizePct = qrLogoDrawnSize($sizePct, 0)['size'];
    }

    // ==================================================================
    // 📐 Parse SVG viewBox to get dimensions
    // The viewBox attribute defines the SVG's coordinate system.
    // Format: viewBox="minX minY width height"
    // @see https://developer.mozilla.org/en-US/docs/Web/SVG/Attribute/viewBox
    // ==================================================================
    $svgWidth  = 0;
    $svgHeight = 0;

    // 📌 Try to extract from viewBox attribute
    // @see https://www.php.net/manual/en/function.preg-match.php
    if (preg_match('/viewBox\s*=\s*"([^"]+)"/', $svgContent, $viewBoxMatch) === 1) {
        $viewBoxParts = preg_split('/[\s,]+/', trim($viewBoxMatch[1]));
        if (count($viewBoxParts) >= 4) {
            $svgWidth  = (float) $viewBoxParts[2];
            $svgHeight = (float) $viewBoxParts[3];
        }
    }

    // 📌 Fallback: try width/height attributes
    if ($svgWidth <= 0 || $svgHeight <= 0) {
        if (preg_match('/\bwidth\s*=\s*"([0-9.]+)"/', $svgContent, $wMatch) === 1) {
            $svgWidth = (float) $wMatch[1];
        }
        if (preg_match('/\bheight\s*=\s*"([0-9.]+)"/', $svgContent, $hMatch) === 1) {
            $svgHeight = (float) $hMatch[1];
        }
    }

    // ❌ Cannot determine SVG dimensions
    if ($svgWidth <= 0 || $svgHeight <= 0) {
        if (function_exists('logError')) {
            logError(
                'warning',
                'Cannot determine SVG dimensions for logo overlay',
                'SVG content does not contain viewBox or width/height attributes.'
            );
        }
        return $svgContent;
    }

    // ==================================================================
    // 🖼️ Load and base64-encode the logo image
    // @see https://www.php.net/manual/en/function.file-get-contents.php
    // @see https://www.php.net/manual/en/function.base64-encode.php
    // ==================================================================
    $logoData = @file_get_contents($logoPath);

    if ($logoData === false) {
        if (function_exists('logError')) {
            logError('warning', 'Logo file not readable for SVG overlay', 'Path: ' . $logoPath);
        }
        return $svgContent;
    }

    // 🔒 Independent review (Codex C5 finding 1, 2026-11-25): only embed the
    //    file if its CONTENT is really an image, and label it by what the
    //    content is. Before this, any readable file was embedded with
    //    whatever type mime_content_type() guessed (text/plain included), so
    //    a non-image could be read back through the QR code.
    $logoMime = detectEmbeddableLogoMime($logoData);

    if ($logoMime === null) {
        if (function_exists('logError')) {
            logError('warning', 'Logo file is not a PNG, JPEG, GIF, WebP or SVG image - not embedded in the SVG QR code', 'Path: ' . $logoPath);
        }
        return $svgContent;
    }

    // 📌 Base64-encode the logo data for embedding in SVG
    // @see https://www.php.net/manual/en/function.base64-encode.php
    $logoBase64 = base64_encode($logoData);
    $dataUri    = 'data:' . $logoMime . ';base64,' . $logoBase64;

    // ==================================================================
    // 📐 Calculate logo position and size within the SVG
    // ==================================================================
    $logoWidth  = $svgWidth * ($sizePct / 100);
    $logoHeight = $svgHeight * ($sizePct / 100);
    $logoX      = ($svgWidth - $logoWidth) / 2;
    $logoY      = ($svgHeight - $logoHeight) / 2;

    // ==================================================================
    // 📋 Build the SVG <image> element
    // @see https://developer.mozilla.org/en-US/docs/Web/SVG/Element/image
    // ==================================================================
    $imageElement = '  <image'
        . ' x="' . round($logoX, 2) . '"'
        . ' y="' . round($logoY, 2) . '"'
        . ' width="' . round($logoWidth, 2) . '"'
        . ' height="' . round($logoHeight, 2) . '"'
        . ' href="' . htmlspecialchars($dataUri, ENT_QUOTES, 'UTF-8') . '"'
        . ' preserveAspectRatio="xMidYMid meet"'
        . '/>' . PHP_EOL;

    // ==================================================================
    // 📌 Insert the <image> element before the closing </svg> tag
    // @see https://www.php.net/manual/en/function.str-replace.php
    // ==================================================================
    $modifiedSvg = str_replace('</svg>', $imageElement . '</svg>', $svgContent);

    return $modifiedSvg;
}

// ==============================================================================
// 🔎 detectEmbeddableLogoMime() - what kind of image is this, by its content?
// ==============================================================================

/**
 * 🔎 Decide, from the file's CONTENT (never its name), whether a logo may be
 *    embedded in an SVG QR code, and with which image type
 *    (independent review, Codex C5 finding 1, 2026-11-25).
 *
 * Raster images are recognised by their header (getimagesizefromstring(),
 * which reads only the first bytes). An SVG is recognised by its first real
 * element being <svg> once any byte-order mark, XML declaration, comments and
 * white space are skipped. Anything else - text, PHP, HTML, a session file -
 * returns null and must not be embedded.
 *
 * 🐘 #206 M2: from PHP 8.5, getimagesizefromstring() ALSO recognises an SVG
 *    that states its width and height (IMAGETYPE_SVG). Before this fix that
 *    answer was treated as "an image of a kind we do not take", so on PHP
 *    8.5 and 8.6 such SVG logos were refused (API, no-JavaScript form) or
 *    silently left out (SVG codes). Now only the four raster kinds count as
 *    raster; any other answer goes on to the same SVG test as on PHP 8.4,
 *    so every PHP version gives the same answer for the same bytes.
 *
 * @param string $bytes The file's contents
 *
 * @return string|null 'image/png', 'image/jpeg', 'image/gif', 'image/webp',
 *                     'image/svg+xml', or null when it is none of these
 *
 * @see https://www.php.net/manual/en/function.getimagesizefromstring.php
 */
function detectEmbeddableLogoMime(string $bytes): ?string
{
    if ($bytes === '') {
        return null;
    }

    // 🖼️ Raster: the header decides (one of the four raster kinds only).
    $rasterMime = qrLogoRasterMime(@getimagesizefromstring($bytes));
    if ($rasterMime !== null) {
        return $rasterMime;
    }

    // ✏️ SVG: skip a byte-order mark, the XML declaration, comments and
    //    white space, then the first element must be <svg.
    $start = $bytes;

    if (str_starts_with($start, "\xEF\xBB\xBF")) {
        $start = substr($start, 3);
    }

    $start = (string) preg_replace('/^(\s+|<\?xml\b[^>]*\?>|<!--.*?-->)*/s', '', $start);

    if (preg_match('/^<svg[\s>\/]/i', $start) === 1) {
        return 'image/svg+xml';
    }

    return null;
}

/**
 * 🖼️ The raster kind a getimagesize()/getimagesizefromstring() answer names,
 *    or null when it is not one of the four raster kinds a logo may be
 *    (#206 M2). PHP 8.5 and later also answer for SVG (IMAGETYPE_SVG); that
 *    is NOT a raster kind, so it gives null here like any other answer.
 *
 * @param array<int|string, mixed>|false $imageInfo What getimagesize() returned
 * @return string|null 'image/png', 'image/jpeg', 'image/gif', 'image/webp' or null
 * @see https://www.php.net/manual/en/function.getimagesize.php
 */
function qrLogoRasterMime(array|false $imageInfo): ?string
{
    if (!is_array($imageInfo) || !isset($imageInfo[2])) {
        return null;
    }

    $rasterTypes = [
        IMAGETYPE_PNG  => 'image/png',
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_GIF  => 'image/gif',
        IMAGETYPE_WEBP => 'image/webp',
    ];
    if (isset($rasterTypes[$imageInfo[2]])) {
        return $rasterTypes[$imageInfo[2]];
    }

    return null;
}

// ==============================================================================
// 🧹 cleanUpLogoPath() - delete a logo temp file once it has been used
// ==============================================================================

/**
 * 🧹 Make sure a temporary file is gone when this request ends, however it
 *    ends (#197 M1).
 *
 * The usual clean-up runs in a `finally` block, but a fatal error (for
 * example running out of memory while a large picture is drawn) skips every
 * `finally` block. PHP still runs shutdown functions after a fatal error, so
 * each path given here is deleted then if it still exists. One shutdown
 * function serves every path; a path already deleted is simply skipped.
 *
 * @param string $path Absolute path of a temporary file this request made
 * @return void
 * @see https://www.php.net/manual/en/function.register-shutdown-function.php
 */
function qrDeleteTempFileAtShutdown(string $path): void
{
    static $paths = null;
    if ($paths === null) {
        $paths = new \ArrayObject();
        register_shutdown_function(static function () use ($paths): void {
            foreach ($paths as $pendingPath) {
                if (is_string($pendingPath) && is_file($pendingPath)) {
                    @unlink($pendingPath);
                }
            }
        });
    }
    $paths[$path] = $path;
}

/**
 * 🧹 Delete the temporary file getLogoPath() made from a base64 logo, once the
 *    QR code has been drawn (independent review, Codex C5 finding 3,
 *    2026-11-25 - before this, every base64 logo left a file behind in the
 *    temp folder for ever, so repeated requests could fill it up).
 *
 * Deliberately narrow - it deletes ONLY when ALL of these hold:
 *   - the logo input was a data URI (so getLogoPath() wrote a temp file for
 *     THIS request - predefined, emoji and uploaded logos are never touched);
 *   - the path is directly inside the system temp folder;
 *   - the file name starts with saveBase64LogoToTemp()'s own prefix.
 * Call it in a `finally` block straight after the last use of the path.
 *
 * @param mixed       $logoInput The logo value from the request
 * @param string|null $logoPath  What getLogoPath() returned for it
 *
 * @return void
 */
function cleanUpLogoPath(mixed $logoInput, ?string $logoPath): void
{
    if ($logoPath === null || $logoPath === '') {
        return;
    }

    if (!is_string($logoInput) || !str_starts_with($logoInput, 'data:')) {
        return;
    }

    $tempFolder = realpath(sys_get_temp_dir());
    $fileFolder = realpath(dirname($logoPath));

    if ($tempFolder === false || $fileFolder === false || $tempFolder !== $fileFolder) {
        return;
    }

    if (!str_starts_with(basename($logoPath), 'cuercode_logo_')) {
        return;
    }

    if (is_file($logoPath)) {
        @unlink($logoPath);
    }
}

// ==============================================================================
// 📂 getLogoPath() - Resolve a logo input to an absolute file path
// ==============================================================================

/**
 * 📂 Resolve a logo input to an absolute file path on the server
 *
 * Handles FOUR types of logo inputs:
 *   1. Numeric ID: looks up a predefined logo in tblPredefinedLogos
 *   2. `emoji:<codepoint-seq>` string: resolves a vendored Twemoji asset
 *      (Issue #67 - native emoji centre-icon picker)
 *   3. Base64 data URI: decodes and saves to a temporary file
 *   4. File path string: validates that the file exists
 *
 * @param mixed $logoInput The logo identifier (int ID, string base64, or string path)
 *
 * @return string|null The resolved absolute file path, or null if unresolvable
 *
 * @see https://www.php.net/manual/en/function.is-numeric.php
 * @see https://www.php.net/manual/en/function.base64-decode.php
 * @see https://www.php.net/manual/en/function.tempnam.php
 * @see getEmojiLogoPath() - Case 2 (Issue #67)
 *
 * @example
 *   // Predefined logo by ID
 *   $path = getLogoPath(5);
 *   // Returns: '/var/www/CueRCode/_uploads/logos/predefined/logo-5.png'
 *
 *   // Emoji centre-icon (Issue #67)
 *   $path = getLogoPath('emoji:1f600');
 *   // Returns: '/var/www/CueRCode/public_html/assets/img/emoji/1f600.svg'
 *
 *   // Base64 upload
 *   $path = getLogoPath('data:image/png;base64,iVBOR...');
 *   // Returns: '/tmp/cuercode_logo_xyz123.png'
 *
 *   // Direct file path
 *   $path = getLogoPath('/var/www/uploads/my-logo.png');
 *   // Returns: '/var/www/uploads/my-logo.png'
 */
function getLogoPath(mixed $logoInput): ?string
{
    // ❌ Handle null/empty input
    if ($logoInput === null || $logoInput === '' || $logoInput === false) {
        return null;
    }

    // ==================================================================
    // 🔢 Case 1: Numeric ID - look up predefined logo from database
    // @see https://www.php.net/manual/en/function.is-numeric.php
    // ==================================================================
    if (is_numeric($logoInput)) {
        return getLogoPathFromDatabase((int) $logoInput);
    }

    // 📌 Ensure input is a string for remaining checks
    if (!is_string($logoInput)) {
        return null;
    }

    // ==================================================================
    // 🙂 Case 2: `emoji:<codepoint-seq>` - native UTF emoji centre-icon
    //    (Issue #67). Checked BEFORE the base64/file-path cases below since
    //    it has its own unambiguous 'emoji:' prefix and its own dedicated,
    //    STRICTLY-validated resolver (getEmojiLogoPath()).
    // @see getEmojiLogoPath()
    // ==================================================================
    if (str_starts_with($logoInput, 'emoji:')) {
        return getEmojiLogoPath(substr($logoInput, strlen('emoji:')));
    }

    // ==================================================================
    // 📦 Case 3: Base64 data URI - decode and save to temporary file
    // Format: data:image/{type};base64,{encoded_data}
    // @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/Data_URIs
    // ==================================================================
    if (strpos($logoInput, 'data:') === 0) {
        return saveBase64LogoToTemp($logoInput);
    }

    // ==================================================================
    // 📁 Case 4: File path - validate existence WITH base-directory containment
    //
    // 🔒 SECURITY (F-017): the 'logo' value here is REQUEST-supplied
    //    (customization.logo flows straight from the API/form into this
    //    function — see buildCustomizationFromRequest()). A bare realpath()
    //    with no base check would happily resolve an attacker-controlled
    //    absolute or traversal path (e.g. '/etc/passwd', '../../config.php')
    //    and hand it to the GD/SVG overlay, leaking file contents (bounded to
    //    image-parseable files by GD, but still a least-privilege defect).
    //
    //    Containment: the resolved real path MUST live inside the allowed
    //    uploads/logos directory. We mirror the traversal guard used by the
    //    download handler (fn_api_download.php): realpath() the candidate,
    //    realpath() the base, and reject anything that does not begin with
    //    "<base>/".
    //
    // 🔒 Independent review (Codex C5 finding 1, 2026-11-25): the system temp
    //    folder USED to be a second allowed base "in case a base64 temp file's
    //    path was round-tripped". Nothing does that - Case 3 above returns the
    //    temp path straight to its caller - but allowing it let a request
    //    name ANY readable file in the temp folder (other sites' uploads,
    //    session files...) and, for an SVG QR code, get its bytes back inside
    //    the image. A request-supplied path may now only point into
    //    uploads/logos.
    // @see https://www.php.net/manual/en/function.realpath.php
    // @see https://www.php.net/manual/en/function.file-exists.php
    // @see fn_api_download.php - identical realpath-under-base containment guard
    // ==================================================================
    if (is_string($logoInput) && strlen($logoInput) > 0) {
        // 📌 Build the set of allowed base directories the logo MUST resolve
        //    under. Each entry is realpath()-resolved so symlinks in the base
        //    itself are normalised before comparison.
        $allowedBases = [];

        // 🗂️ Primary allowed base: the uploads/logos directory.
        if (defined('CUERCODE_UPLOADS_DIR')) {
            $logosBase = realpath(CUERCODE_UPLOADS_DIR . 'logos');
            if ($logosBase !== false) {
                $allowedBases[] = $logosBase;
            }
        }

        // 📌 Candidate 1: the raw input, resolved as-is. (An absolute path or a
        //    path relative to CWD; only accepted if it lands inside a base.)
        // 📌 Candidate 2: the input resolved relative to uploads/logos, which
        //    is how predefined logo FILENAMES (e.g. 'brand-mark.png') resolve.
        $candidates = [];

        $rawReal = realpath($logoInput);
        if ($rawReal !== false) {
            $candidates[] = $rawReal;
        }

        if (defined('CUERCODE_UPLOADS_DIR')) {
            $uploadsReal = realpath(
                CUERCODE_UPLOADS_DIR . 'logos' . DIRECTORY_SEPARATOR . $logoInput
            );
            if ($uploadsReal !== false) {
                $candidates[] = $uploadsReal;
            }
        }

        // 🔒 Accept the FIRST candidate that (a) is a real existing file and
        //    (b) is contained within one of the allowed base directories.
        foreach ($candidates as $candidatePath) {
            if (!file_exists($candidatePath) || !is_file($candidatePath)) {
                continue;
            }

            if (isPathWithinAllowedBase($candidatePath, $allowedBases)) {
                return $candidatePath;
            }
        }

        // ❌ A non-empty path was supplied but resolved OUTSIDE every allowed
        //    base (or did not exist). Treat this as a blocked traversal /
        //    containment failure and fall through to the null return + log.
        if (function_exists('logError')) {
            logError(
                'error',
                'Logo file-path containment check failed (F-017 guard)',
                // 🙈 Not the value: it is what the person sent.
                'Input length: ' . strlen($logoInput)
            );
        }
    }

    // ❌ Could not resolve logo path. 🙈 Only what kind of value it was, never
    //    the value: it is what the person sent.
    if (function_exists('logError')) {
        logError(
            'warning',
            'Logo path could not be resolved',
            'Value type: ' . gettype($logoInput)
        );
    }

    return null;
}

// ==============================================================================
// 🔒 isPathWithinAllowedBase() - Base-directory containment check (F-017)
// ==============================================================================

/**
 * 🔒 Determine whether an ALREADY-RESOLVED real path sits inside one of the
 *    allowed base directories.
 *
 * This is the containment primitive behind the F-017 logo-path guard. It does
 * NOT resolve the candidate itself — callers must pass a realpath()-resolved,
 * existing path (so symlinks/.. are already normalised). Each base is compared
 * with a trailing directory separator appended, so that a sibling directory
 * sharing a name PREFIX (e.g. '/uploads/logos-evil' vs base '/uploads/logos')
 * cannot satisfy the check. An exact match of the base directory itself is not
 * accepted (we only allow files strictly *under* a base).
 *
 * @param string   $resolvedPath  A realpath()-resolved, existing file path.
 * @param string[] $allowedBases  realpath()-resolved base directories.
 *
 * @return bool True if $resolvedPath is contained within any allowed base.
 *
 * @see https://www.php.net/manual/en/function.str-starts-with.php
 * @see fn_api_download.php - the original strpos()-based traversal guard
 */
function isPathWithinAllowedBase(string $resolvedPath, array $allowedBases): bool
{
    foreach ($allowedBases as $base) {
        // 📌 Skip empty/false bases (a base whose realpath() failed).
        if (!is_string($base) || $base === '') {
            continue;
        }

        // 📌 Anchor the comparison to "<base>/" so prefix-collision siblings
        //    are rejected and only true descendants match.
        // @see https://www.php.net/manual/en/function.str-starts-with.php
        $prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (str_starts_with($resolvedPath, $prefix)) {
            return true;
        }
    }

    return false;
}

// ==============================================================================
// 🗂️ resolvePredefinedLogoPath() - Resolve a predefined logo filename to a
//     contained, absolute file path (Issue #65 fix)
// ==============================================================================

/**
 * 🗂️ Resolve a predefined logo's stored filename to an absolute, base-contained
 *    file path
 *
 * Extracted out of getLogoPathFromDatabase() as its own small, pure(ish)
 * function so the CORE "which directory actually holds predefined logo
 * files, and how do we safely resolve a stored filename into it" logic is
 * independently unit-testable WITHOUT a database connection (see
 * tests/test_qr_logo.php - this is the function that proves Issue #65's fix,
 * since getLogoPathFromDatabase() itself needs a live/mocked dbQuery() the
 * DB-independent test harness deliberately never provides).
 *
 * 🐛 ISSUE #65 (predefined centre-logos are dead at runtime): predefined
 *    logos (tblPredefinedLogos, seeded by _includes/sql/seed_data.sql, see
 *    the comment directly above that INSERT: "These logos correspond to
 *    SVG/PNG files in public_html/assets/img/logos/") ship as STATIC SITE
 *    ASSETS under public_html/assets/img/logos/ - they are NOT user uploads
 *    and were NEVER written under the uploads/logos tree. Before this fix,
 *    ONLY CUERCODE_UPLOADS_DIR . 'logos' was checked, so EVERY predefined
 *    logo lookup resolved to a path outside the (only) allowed base and was
 *    silently rejected by the containment guard -> getLogoPathFromDatabase()
 *    always returned null -> the logo was silently dropped from every QR
 *    code that referenced one, with no visible error to the end user.
 *
 *    Fix: the real assets/img/logos directory is now tried FIRST (that is
 *    where every predefined logo actually lives), then uploads/logos as a
 *    secondary base (kept for defence-in-depth / forward-compatibility, in
 *    case a future predefined entry is ever placed there instead).
 *
 * 🔒 SECURITY - the B-051/F-017 containment guard is preserved UNCHANGED and
 *    applied to BOTH candidate bases: every candidate is realpath()-resolved
 *    and MUST land inside one of the allowed base directories
 *    (isPathWithinAllowedBase()) before being returned. logoFileName is
 *    admin-curated (tblPredefinedLogos is not writable via any public API),
 *    not request-supplied, but a malformed stored value (e.g. containing
 *    '../../' traversal segments) still cannot escape either base - this
 *    function does not weaken that guard in any way, it only widens WHERE
 *    (which base directories) a legitimately-contained file may be found.
 *
 * @param string $logoFileName The stored `logoFileName` value from
 *                              tblPredefinedLogos (e.g. 'facebook.svg').
 *
 * @return string|null Absolute, base-contained file path, or null if the
 *                      filename is empty, does not exist under either
 *                      allowed base, or resolves outside containment.
 *
 * @see getLogoPathFromDatabase() - the DB-lookup caller of this function
 * @see isPathWithinAllowedBase() - the shared realpath-under-base primitive
 * @see https://www.php.net/manual/en/function.realpath.php
 *
 * @example
 *   $path = resolvePredefinedLogoPath('facebook.svg');
 *   // Returns: '/.../web/CueRCode.net/public_html/assets/img/logos/facebook.svg'
 */
function resolvePredefinedLogoPath(string $logoFileName): ?string
{
    // ❌ Nothing to resolve.
    if ($logoFileName === '') {
        return null;
    }

    // 📌 Ordered list of candidate base directories to try, FIRST match wins.
    //    Each entry is the UN-resolved base path; it is realpath()-resolved
    //    per-candidate below so a missing directory on a given deployment is
    //    simply skipped rather than raising an error.
    $candidateBaseDirs = [];

    // 🖼️ Issue #65 fix: the REAL home of predefined logo files.
    if (defined('CUERCODE_SITE_ROOT')) {
        $candidateBaseDirs[] = CUERCODE_SITE_ROOT
            . 'public_html' . DIRECTORY_SEPARATOR
            . 'assets' . DIRECTORY_SEPARATOR
            . 'img' . DIRECTORY_SEPARATOR
            . 'logos';
    }

    // 🗂️ Secondary/legacy base: the user-uploads logos directory.
    if (defined('CUERCODE_UPLOADS_DIR')) {
        $candidateBaseDirs[] = CUERCODE_UPLOADS_DIR . 'logos';
    }

    // 🔎 Try each candidate base in order; return the FIRST resolved,
    //    existing, base-contained file.
    foreach ($candidateBaseDirs as $baseDir) {
        // 📌 Resolve the allowed base once (normalises symlinks/.. in the
        //    base itself). A base that does not exist on this deployment
        //    (realpath() returns false) is simply skipped, not fatal.
        $allowedBase = realpath($baseDir);

        if ($allowedBase === false) {
            continue;
        }

        // 📌 Resolve the candidate file (base directory + stored filename).
        $fullPath     = $baseDir . DIRECTORY_SEPARATOR . $logoFileName;
        $resolvedReal = realpath($fullPath);

        if ($resolvedReal !== false
            && file_exists($resolvedReal)
            && is_file($resolvedReal)
            && isPathWithinAllowedBase($resolvedReal, [$allowedBase])
        ) {
            return $resolvedReal;
        }
    }

    // ❌ The stored filename did not resolve to an existing, contained file
    //    under ANY candidate base.
    return null;
}

// ==============================================================================
// 🗄️ getLogoPathFromDatabase() - Look up predefined logo by ID
// ==============================================================================

/**
 * 🗄️ Look up a predefined logo file path from the database
 *
 * Queries tblPredefinedLogos for the specified logo ID and returns
 * the absolute file path if the logo exists and its file is accessible.
 *
 * @param int $logoId The predefined logo ID from tblPredefinedLogos
 *
 * @return string|null Absolute file path, or null if not found
 *
 * @see https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 * @see resolvePredefinedLogoPath() - the (Issue #65-fixed) resolution logic
 */
function getLogoPathFromDatabase(int $logoId): ?string
{
    // ✅ Verify database function is available
    if (!function_exists('dbQuery')) {
        return null;
    }

    try {
        // 📌 NOTE: tblPredefinedLogos stores only the filename (logoFileName);
        //     there is no stored absolute-path column. The path is constructed
        //     at runtime from the predefined logos directory + logoFileName.
        $stmt = dbQuery(
            "SELECT `logoFileName` "
            . "FROM `tblPredefinedLogos` "
            . "WHERE `logoID` = ? "
            . "AND `isActive` = 1 "
            . "LIMIT 1",
            'i',
            [$logoId]
        );

        $result = $stmt->get_result();
        $row    = $result->fetch_assoc();
        $stmt->close();

        if ($row === null) {
            return null;
        }

        // 📌 Build the absolute path from the stored filename. The schema only
        //     stores logoFileName; the directory is resolved at runtime.
        if (isset($row['logoFileName'])) {
            $logoFileName = $row['logoFileName'];
        } else {
            $logoFileName = '';
        }

        if ($logoFileName === '') {
            return null;
        }

        // 📌 Resolve the stored filename against the allowed predefined-logo
        //    base directories (assets/img/logos FIRST, then uploads/logos as
        //    a secondary/legacy base). See resolvePredefinedLogoPath()'s own
        //    doc block for the full Issue #65 fix rationale.
        //
        // 🔒 B-051 (defence-in-depth): even though logoFileName comes from a DB
        //    row (admin-controlled, not request-supplied), an admin could set a
        //    malformed value containing traversal segments ('../../config.php')
        //    or an absolute path. resolvePredefinedLogoPath() runs the SAME
        //    realpath-under-base containment guard added in cycle 5 for the
        //    request-supplied logo path (Case 4 of getLogoPath()) against EVERY
        //    candidate base, so a stored value can never escape either
        //    directory.
        // @see resolvePredefinedLogoPath() - the extracted, unit-tested resolver
        // @see getLogoPath() - Case 4 containment guard (F-017)
        // @see isPathWithinAllowedBase()
        $resolvedPath = resolvePredefinedLogoPath($logoFileName);

        if ($resolvedPath !== null) {
            return $resolvedPath;
        }

        // ❌ Stored filename resolved outside every allowed base (or did not
        //    exist under any of them): block it and log, rather than
        //    returning an escaping path or failing silently.
        if (function_exists('logError')) {
            logError(
                'error',
                'Predefined logo path containment check failed (B-051 guard / #65)',
                'Logo ID: ' . $logoId . ' | Stored filename: '
                . mb_substr((string) $logoFileName, 0, 200)
            );
        }

        return null;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError(
                'warning',
                'Predefined logo lookup failed',
                'Logo ID: ' . $logoId . ' | ' . logErrorKind($e)
            );
        }
        return null;
    }
}

// ==============================================================================
// 🙂 getEmojiLogoPath() / resolveEmojiLogoPath() - Native emoji centre-icons
//    (Issue #67)
// ==============================================================================

/**
 * 🙂 Resolve an `emoji:<codepoint-seq>` logo input to a validated codepoint
 *    sequence and hand it to resolveEmojiLogoPath()
 *
 * This is the getLogoPath() Case 2 entry point. It STRICTLY validates the
 * incoming codepoint-sequence shape BEFORE any filesystem access - the
 * sequence is REQUEST-supplied (a client can send any string after
 * 'emoji:'), so it must be treated exactly as untrusted as the Case 4 file
 * path input, even though the eventual lookup only ever reads from a small,
 * repo-controlled asset directory (there is no way to reach outside it via
 * a string that fails this regex - see resolveEmojiLogoPath()'s own
 * containment guard for the second, independent layer of defence).
 *
 * Accepted shape: 1-7 groups of 2-6 lowercase hex digits, hyphen-joined -
 * this matches EVERY Twemoji codepoint-sequence filename actually vendored
 * under public_html/assets/img/emoji/ (single codepoints like '1f600', and
 * multi-codepoint sequences like flags '1f1fa-1f1f8' or ZWJ combos), while
 * rejecting anything else outright (uppercase hex, path separators,
 * traversal segments, empty segments, more than 7 groups, etc.) with NO
 * filesystem lookup at all for a malformed value.
 *
 * @param string $codepointSeq The raw string AFTER the 'emoji:' prefix has
 *                               been stripped by getLogoPath().
 *
 * @return string|null Absolute, base-contained path to the resolved SVG
 *                       asset, or null if the sequence is malformed or does
 *                       not resolve to a vendored emoji.
 *
 * @see resolveEmojiLogoPath() - the actual filesystem resolution + containment guard
 * @see getLogoPath() - Case 2, the caller
 *
 * @example
 *   $path = getEmojiLogoPath('1f600');
 *   // Returns: '/.../public_html/assets/img/emoji/1f600.svg'
 *
 *   $path = getEmojiLogoPath('../../etc/passwd');
 *   // Returns: null (regex rejects it before any filesystem access)
 */
function getEmojiLogoPath(string $codepointSeq): ?string
{
    // 🔒 STRICT format validation, no filesystem access on failure. Mirrors
    //    the exact contract documented in the #67 design brief: 2-6 hex
    //    digits per codepoint group, 1-7 groups, hyphen-joined, lowercase
    //    only (Twemoji filenames are always lowercase - an uppercase or
    //    mixed-case value can never match a real vendored file, so it is
    //    rejected here rather than lowercased and allowed through, keeping
    //    the accepted shape unambiguous and easy to reason about).
    // @see https://www.php.net/manual/en/function.preg-match.php
    if (preg_match('/^[0-9a-f]{2,6}(-[0-9a-f]{2,6}){0,6}$/', $codepointSeq) !== 1) {
        if (function_exists('logError')) {
            logError(
                'warning',
                'Emoji logo rejected: malformed codepoint sequence (#67 guard)',
                ''
            );
        }
        return null;
    }

    return resolveEmojiLogoPath($codepointSeq);
}

/**
 * 🙂 Resolve a VALIDATED emoji codepoint sequence to an absolute,
 *    base-contained file path under the vendored emoji assets directory
 *
 * Extracted as its own small, pure(ish) function - mirroring
 * resolvePredefinedLogoPath()'s own convention exactly - so the "which
 * directory holds the emoji assets, and how do we safely resolve a
 * codepoint sequence into it" logic is independently unit-testable WITHOUT
 * a database connection (there is no database involvement anywhere in the
 * emoji path - the whole feature is filesystem-indexed by design, see
 * tools/emoji_index.php's doc block).
 *
 * ASSET LAYOUT (Issue #67 design decision): every vendored emoji ships as a
 * SAME-BASENAME SVG + PNG pair living in the SAME flat directory
 * (public_html/assets/img/emoji/<seq>.svg and .png) - e.g. '1f600.svg' +
 * '1f600.png' for grinning face. This DELIBERATELY mirrors the Issue #65
 * "PNG twin" convention loadLogoImage() already implements for predefined
 * logos: this function only ever returns the .svg path (the canonical,
 * highest-fidelity form), and loadLogoImage() transparently substitutes the
 * same-directory, same-basename .png twin when a RASTER (PNG/JPG/GIF/WEBP)
 * QR output needs it - meaning loadLogoImage() and overlayLogoOnRaster()/
 * overlayLogoOnSVG() needed ZERO code changes to support emoji logos; only
 * the path-resolution layer (this function + getEmojiLogoPath()) is new.
 *
 * 🔒 SECURITY (F-017, new allowed base): a validated codepoint sequence is
 *    still REQUEST-supplied input, so the SAME realpath-under-base
 *    containment guard used everywhere else in this file
 *    (isPathWithinAllowedBase()) applies here too, against a NEW allowed
 *    base: public_html/assets/img/emoji/. This is defence-in-depth on top
 *    of getEmojiLogoPath()'s regex - even if the regex were ever loosened
 *    by a future edit, a candidate path that resolves outside this base
 *    directory is still rejected.
 *
 * @param string $codepointSeq An ALREADY-VALIDATED codepoint sequence (see
 *                               getEmojiLogoPath()'s regex guard - this
 *                               function does not re-validate the shape).
 *
 * @return string|null Absolute, base-contained path to the '<seq>.svg'
 *                       asset, or null if it does not exist under the
 *                       emoji assets base or resolves outside containment.
 *
 * @see getEmojiLogoPath() - the STRICT format-validating caller
 * @see resolvePredefinedLogoPath() - the analogous Issue #65 resolver this mirrors
 * @see isPathWithinAllowedBase() - the shared realpath-under-base primitive
 * @see loadLogoImage() - the Issue #65 PNG-twin lookup this asset layout reuses unchanged
 *
 * @example
 *   $path = resolveEmojiLogoPath('1f600');
 *   // Returns: '/.../web/CueRCode.net/public_html/assets/img/emoji/1f600.svg'
 */
function resolveEmojiLogoPath(string $codepointSeq): ?string
{
    // ❌ Nothing to resolve.
    if ($codepointSeq === '') {
        return null;
    }

    // 📌 The single allowed base for emoji assets. Unlike predefined logos
    //    there is no "legacy uploads" secondary base to check - emoji are
    //    NEVER user-uploaded, they are exclusively repo-vendored assets.
    if (!defined('CUERCODE_SITE_ROOT')) {
        return null;
    }

    $emojiBaseDir = CUERCODE_SITE_ROOT
        . 'public_html' . DIRECTORY_SEPARATOR
        . 'assets' . DIRECTORY_SEPARATOR
        . 'img' . DIRECTORY_SEPARATOR
        . 'emoji';

    // 📌 Resolve the allowed base once (normalises symlinks/.. in the base
    //    itself). A missing directory (e.g. a deployment that has not yet
    //    synced the emoji assets) is simply "not found", not fatal.
    $allowedBase = realpath($emojiBaseDir);

    if ($allowedBase === false) {
        return null;
    }

    // 📌 Resolve the candidate SVG file (base directory + '<seq>.svg').
    //    Only '.svg' is ever RETURNED here - loadLogoImage()'s existing
    //    PNG-twin lookup (Issue #65) transparently substitutes the
    //    same-basename '.png' twin for raster QR output, exactly as it
    //    already does for predefined logos.
    $fullPath     = $emojiBaseDir . DIRECTORY_SEPARATOR . $codepointSeq . '.svg';
    $resolvedReal = realpath($fullPath);

    if ($resolvedReal !== false
        && file_exists($resolvedReal)
        && is_file($resolvedReal)
        && isPathWithinAllowedBase($resolvedReal, [$allowedBase])
    ) {
        return $resolvedReal;
    }

    // ❌ The requested codepoint sequence is not a vendored emoji (or
    //    resolved outside containment) - null, never a fatal.
    return null;
}

// ==============================================================================
// 📦 saveBase64LogoToTemp() - Decode base64 data URI and save to temp file
// ==============================================================================

/**
 * 📦 Decode a base64 data URI and save it to a temporary file
 *
 * Parses the data URI format, decodes the base64 content, and writes
 * it to a temporary file that can be used as a logo source.
 *
 * @param string   $dataUri The base64 data URI (e.g., 'data:image/png;base64,...')
 * @param int|null $maxSide Most pixels on a picture's longer side; null means
 *                          qrLogoMaxSide() (decision 0068). SVG is not limited by it.
 *
 * @return string|null Path to the temporary file, or null on failure
 *
 * @see https://www.php.net/manual/en/function.base64-decode.php
 * @see https://www.php.net/manual/en/function.tempnam.php
 * @see https://www.php.net/manual/en/function.file-put-contents.php
 */
function saveBase64LogoToTemp(string $dataUri, ?int $maxSide = null): ?string
{
    // 📏 Decision 0068: a picture logo's longest side (the admin setting,
    //    2000 by default). The profile-picture upload passes the older
    //    4096 limit, which decision 0068 does not change.
    if ($maxSide === null) {
        $maxSide = qrLogoMaxSide();
    }

    // 📌 Parse the data URI format: data:{mime};base64,{data}
    // @see https://www.php.net/manual/en/function.preg-match.php
    if (preg_match('/^data:image\/([a-zA-Z0-9+.-]+);base64,(.+)$/s', $dataUri, $matches) !== 1) {
        if (function_exists('logError')) {
            logError('warning', 'Invalid base64 data URI format for logo', '');
        }
        return null;
    }

    $imageType  = strtolower($matches[1]);
    $base64Data = $matches[2];

    // 📌 Map MIME sub-type to file extension
    $extensionMap = [
        'png'     => 'png',
        'jpeg'    => 'jpg',
        'jpg'     => 'jpg',
        'gif'     => 'gif',
        'webp'    => 'webp',
        'svg+xml' => 'svg',
    ];

    if (isset($extensionMap[$imageType])) {
        $extension = $extensionMap[$imageType];
    } else {
        $extension = 'png';
    }

    // 📌 Decode the base64 data
    // @see https://www.php.net/manual/en/function.base64-decode.php
    $imageData = base64_decode($base64Data, true);

    if ($imageData === false) {
        if (function_exists('logError')) {
            logError('warning', 'Failed to decode base64 logo data', '');
        }
        return null;
    }

    // 🛡️ F-005: enforce the decoded-byte cap BEFORE touching the disk or GD.
    //    A small base64 payload can decode to a large blob; rejecting here
    //    (in-memory, pre-write) avoids spending I/O on an over-size logo.
    // @see CUERCODE_LOGO_MAX_DECODED_BYTES (defined at the top of this file)
    if (strlen($imageData) > CUERCODE_LOGO_MAX_DECODED_BYTES) {
        if (function_exists('logError')) {
            logError(
                'warning',
                'Base64 logo rejected: decoded size exceeds limit (F-005)',
                'Decoded bytes: ' . strlen($imageData)
                . ' | Limit: ' . CUERCODE_LOGO_MAX_DECODED_BYTES
            );
        }
        return null;
    }

    // 🎞️ #212 L2: an animated WebP is drawn (and embedded in an SVG code)
    //    from its first frame, as the documents say: GD cannot open the
    //    animation itself. The frame is kept as a still PNG.
    $firstFrame = qrLogoWebpFirstFrame($imageData);
    if ($firstFrame !== null) {
        $imageData = $firstFrame;
        $extension = 'png';
    }

    // 🛡️ F-024 (#52): screen SVG content for active/script vectors using the
    //    SAME shared screener the multipart $_FILES upload path uses
    //    (screenSvgLogoContent(), fn_validation.php). BEFORE this fix, the
    //    base64 data-URI path enforced ONLY the F-005 size/pixel caps above,
    //    so an unscreened malicious SVG logo could reach the QR's own SVG
    //    output verbatim via overlayLogoOnSVG() (which embeds the RAW logo
    //    bytes as a nested <image href="data:image/svg+xml;base64,...">).
    //
    //    Runs whenever the declared extension is 'svg' (from the data URI's
    //    MIME sub-type) OR — defensively — whenever the decoded bytes sniff
    //    as SVG regardless of the declared MIME (a mislabelled sub-type must
    //    not bypass the screen). Deliberately placed BEFORE any disk I/O
    //    (tempnam()/file_put_contents() below) so a rejected payload never
    //    touches the filesystem at all.
    //
    //    Raster logos (PNG/JPG/GIF/WEBP) are entirely unaffected — this
    //    block is a no-op for them, and the existing F-005 byte/pixel caps
    //    above still apply to every format exactly as before.
    // @see screenSvgLogoContent() (fn_validation.php) - the shared screener
    // @see overlayLogoOnSVG() (this file) - where unscreened bytes would land
    // @see rejectUnsafeBase64SvgLogo() (this file) - the API-facing 422 pre-check
    $looksLikeSvg = ($extension === 'svg') || (stripos($imageData, '<svg') !== false);

    if ($looksLikeSvg) {
        if (function_exists('screenSvgLogoContent')) {
            $svgScreen = screenSvgLogoContent($imageData);

            if ($svgScreen['valid'] === false) {
                if (function_exists('logError')) {
                    logError(
                        'warning',
                        'Base64 logo rejected: unsafe SVG content (F-024)',
                        ''
                    );
                }
                return null;
            }
        } else {
            // ⚠️ fn_validation.php is not loaded, so the screener is
            //    unavailable. FAIL CLOSED for SVG rather than silently
            //    accepting unscreened active content — raster logos are
            //    unaffected by this else-branch entirely.
            if (function_exists('logError')) {
                logError(
                    'error',
                    'Base64 SVG logo rejected: screenSvgLogoContent() unavailable (fail-closed, F-024)',
                    ''
                );
            }
            return null;
        }
    }

    // 📌 Create a temporary file with the appropriate extension
    // @see https://www.php.net/manual/en/function.tempnam.php
    // @see https://www.php.net/manual/en/function.sys-get-temp-dir.php
    $tempDir  = sys_get_temp_dir();
    $tempFile = tempnam($tempDir, 'cuercode_logo_');

    if ($tempFile === false) {
        if (function_exists('logError')) {
            logError('error', 'Failed to create temporary file for logo', '');
        }
        return null;
    }

    // 📌 Rename with the correct extension
    $tempFileWithExt = $tempFile . '.' . $extension;
    rename($tempFile, $tempFileWithExt);

    // 🧹 #197 M1: gone at the end of the request even if PHP stops part-way
    //    (a fatal error skips cleanUpLogoPath()'s finally block).
    qrDeleteTempFileAtShutdown($tempFileWithExt);

    // 📌 Write the decoded image data to the temp file
    // @see https://www.php.net/manual/en/function.file-put-contents.php
    $bytesWritten = file_put_contents($tempFileWithExt, $imageData);

    if ($bytesWritten === false) {
        // 🧹 Clean up the empty temp file
        @unlink($tempFileWithExt);

        if (function_exists('logError')) {
            logError('error', 'Failed to write logo data to temporary file', 'Path: ' . $tempFileWithExt);
        }
        return null;
    }

    // 🛡️ F-005: enforce the pixel-dimension cap BEFORE the image is handed to
    //    GD (loadLogoImage / overlayLogoOnRaster). getimagesize() reads only the
    //    header to learn declared width/height, so a tiny file claiming enormous
    //    dimensions (a "pixel bomb") is caught here without GD ever allocating a
    //    multi-gigabyte canvas. SVG is XML-based and not measurable by
    //    getimagesize() (it returns false), so the pixel check is skipped for
    //    SVG — its size is already bounded by the decoded-byte cap above.
    // @see https://www.php.net/manual/en/function.getimagesize.php
    // @see CUERCODE_LOGO_MAX_WIDTH / CUERCODE_LOGO_MAX_HEIGHT (top of this file)
    if ($extension !== 'svg') {
        $dimensions = @getimagesize($tempFileWithExt);

        // 🐘 #206 M2: on PHP 8.5 and later getimagesize() also measures an
        //    SVG. A file sent as a raster type must really BE one of the four
        //    raster kinds (as on PHP 8.4), or GD would later fail on it and
        //    the logo would be dropped without a word.
        if (qrLogoRasterMime($dimensions) === null) {
            $dimensions = false;
        }

        if ($dimensions === false) {
            // ⚠️ Not a parseable raster image (corrupt or spoofed). Reject and
            //    clean up rather than let GD attempt to load garbage.
            @unlink($tempFileWithExt);

            if (function_exists('logError')) {
                logError(
                    'warning',
                    'Base64 logo rejected: not a valid image (getimagesize failed) (F-005)',
                    'Path: ' . $tempFileWithExt
                );
            }
            return null;
        }

        $logoWidth  = (int) $dimensions[0];
        $logoHeight = (int) $dimensions[1];

        if ($logoWidth > $maxSide
            || $logoHeight > $maxSide
            || $logoWidth > CUERCODE_LOGO_MAX_WIDTH
            || $logoHeight > CUERCODE_LOGO_MAX_HEIGHT
        ) {
            // 🧹 Over-size pixel dimensions — discard the temp file and reject.
            @unlink($tempFileWithExt);

            if (function_exists('logError')) {
                logError(
                    'warning',
                    'Base64 logo rejected: pixel dimensions exceed limit (F-005)',
                    'Dimensions: ' . $logoWidth . 'x' . $logoHeight
                    . ' | Limit: ' . $maxSide . ' on the longer side (decision 0068)'
                );
            }
            return null;
        }
    }

    return $tempFileWithExt;
}

// ==============================================================================
// 🔍 screenBase64LogoDataUri() - Pure pre-check: is this a malicious SVG? (F-024)
// ==============================================================================

/**
 * 🔍 Pre-screen a base64 logo data URI for malicious SVG content, WITHOUT
 *    writing anything to disk
 *
 * A pure, read-only companion to saveBase64LogoToTemp()'s in-line SVG screen
 * (above): it decodes the data URI in memory only and, if the content is SVG
 * (declared MIME `image/svg+xml` OR sniffed `<svg` content regardless of the
 * declared MIME), runs it through the SAME shared screenSvgLogoContent()
 * screener (fn_validation.php) used by both logo intake paths.
 *
 * This exists so the JSON API handlers (fn_api_generate.php, fn_api_qrcodes.php)
 * can reject a malicious SVG logo EARLY, with a distinct, actionable HTTP 422
 * `LOGO_SVG_REJECTED` error — rather than the request silently succeeding
 * with the logo quietly dropped (which is what happens further downstream if
 * saveBase64LogoToTemp() alone returns null: the generation pipeline's logo
 * overlay step treats a null logo path as "no logo" and continues).
 *
 * Non-SVG data URIs, and anything that is not a well-formed
 * `data:image/...;base64,...` string, are left alone here (returns null) —
 * saveBase64LogoToTemp() handles the normal decode-failure / size-cap paths
 * for those on its own.
 *
 * @param string $dataUri Candidate `data:image/...;base64,...` string (or any
 *                         other string — non-matching input returns null).
 *
 * @return string|null A human-readable rejection reason if unsafe SVG content
 *                      was found, or null if the input is safe / not an SVG
 *                      data URI / not decodable here.
 *
 * @see screenSvgLogoContent() (fn_validation.php) - the shared screener
 * @see saveBase64LogoToTemp() (this file) - the actual write-path enforcement
 * @see rejectUnsafeBase64SvgLogo() (this file) - the customization-shaped wrapper
 */
function screenBase64LogoDataUri(string $dataUri): ?string
{
    // 📌 Same data-URI shape saveBase64LogoToTemp() expects.
    if (preg_match('/^data:image\/([a-zA-Z0-9+.-]+);base64,(.+)$/s', trim($dataUri), $matches) !== 1) {
        return null;
    }

    $subtype = strtolower($matches[1]);

    // 📌 Decode in memory only - no filesystem I/O for this pre-check.
    // @see https://www.php.net/manual/en/function.base64-decode.php
    $decoded = base64_decode($matches[2], true);

    if ($decoded === false) {
        // ❌ Not decodable here; saveBase64LogoToTemp() rejects invalid base64
        //    itself when the real decode is attempted.
        return null;
    }

    // 📌 Treat as SVG if the declared MIME sub-type says so, OR the decoded
    //    bytes sniff as SVG regardless of what the MIME sub-type claims (a
    //    mislabelled sub-type must not bypass the screen).
    $looksLikeSvg = ($subtype === 'svg+xml') || (stripos($decoded, '<svg') !== false);

    if (!$looksLikeSvg) {
        return null;
    }

    if (!function_exists('screenSvgLogoContent')) {
        // ⚠️ fn_validation.php not loaded — fail closed for SVG rather than
        //    silently accept unscreened active content.
        return 'SVG safety screening is unavailable; SVG logo rejected as a precaution.';
    }

    $screen = screenSvgLogoContent($decoded);

    if ($screen['valid'] === false) {
        return (string) $screen['error'];
    }

    return null;
}

// ==============================================================================
// 🚫 rejectUnsafeBase64SvgLogo() - API-facing customization pre-check (F-024)
// ==============================================================================

/**
 * 🚫 Check a built customization array for a malicious base64 SVG logo
 *
 * Thin wrapper around screenBase64LogoDataUri() that knows the SHAPE of the
 * customization array produced by fn_api_generate.php's
 * buildCustomizationFromRequest(): a logo can arrive as EITHER
 * `customization['logo_data']` (the companion field sent alongside
 * `logo === 'upload'`) OR directly as `customization['logo']` (a client MAY
 * supply a `data:image/...;base64,...` string there directly — getLogoPath()
 * Case 2 accepts that shape too). Both are checked so neither entry point
 * can bypass the screen.
 *
 * Intended to be called by every JSON API handler that reaches
 * validateCustomization() — handleGenerate()/handlePreview()
 * (fn_api_generate.php) and the PATCH /qrcodes/{uuid} handler
 * (fn_api_qrcodes.php) — immediately BEFORE that call, so a malicious SVG
 * logo is rejected with a clear, distinct HTTP 422 `LOGO_SVG_REJECTED`
 * instead of falling through to a generic 400 `INVALID_CUSTOMIZATION` or
 * (worse) silently generating a logo-less QR code.
 *
 * @param array $customization The built customization array (post
 *                              buildCustomizationFromRequest()).
 *
 * @return string|null A ready-to-display rejection message, or null if no
 *                      unsafe SVG logo was found.
 *
 * @see screenBase64LogoDataUri() (this file) - the actual decode + screen
 * @see fn_api_generate.php - handleGenerate(), handlePreview()
 * @see fn_api_qrcodes.php  - the PATCH /qrcodes/{uuid} handler
 */
function rejectUnsafeBase64SvgLogo(array $customization): ?string
{
    $candidates = [];

    if (isset($customization['logo_data']) && is_string($customization['logo_data'])) {
        $candidates[] = $customization['logo_data'];
    }

    if (isset($customization['logo']) && is_string($customization['logo'])) {
        $candidates[] = $customization['logo'];
    }

    foreach ($candidates as $candidate) {
        if (!function_exists('screenBase64LogoDataUri')) {
            break;
        }

        $reason = screenBase64LogoDataUri($candidate);

        if ($reason !== null) {
            return 'Logo rejected: the SVG logo contains disallowed active content ('
                . $reason . ') Use a clean SVG or a raster image (PNG/JPG/GIF/WEBP) instead.';
        }
    }

    return null;
}

// ==============================================================================
// 📷 loadLogoImage() - Load a logo image file into a GD resource
// ==============================================================================

/**
 * 📷 Load a logo image file into a GD image resource
 *
 * Detects the image type and uses the appropriate GD function to load it.
 * Supports PNG, JPEG, GIF, and WEBP directly via GD. SVG is handled by the
 * dedicated SVG fallback chain below - GD itself has NO vector renderer and
 * cannot rasterise SVG under any circumstances.
 *
 * For all loaded images, alpha blending and save-alpha are configured
 * for proper transparency compositing.
 *
 * ------------------------------------------------------------------------
 * 🐛 ISSUE #65 - the "PNG twin" convention for raster SVG logo overlay
 * ------------------------------------------------------------------------
 * All 26 predefined logos (public_html/assets/img/logos/*.svg) are vector
 * SVG files. GD (imagecreatefromstring() and every imagecreatefromXXX()
 * sibling) can only decode RASTER formats - there is no SVG parser or
 * rasteriser anywhere inside GD - so handing GD an SVG file has always
 * silently failed here, and the overlay step (overlayLogoOnRaster(),
 * governed by $logoImage === null at its call site) silently dropped the
 * logo from every PNG/JPEG/GIF/WEBP QR code output. The SVG-output path
 * (overlayLogoOnSVG()) is UNAFFECTED - it embeds the raw SVG bytes as a
 * nested <image> element and never touches GD - and remains the fully
 * working path for predefined logos today.
 *
 * To make RASTER output work too, without a mandatory native-code
 * dependency, this function now tries, IN ORDER, whenever the resolved
 * logo path ends in '.svg':
 *
 *   1. A "PNG twin" file - a PNG with the SAME basename living in the SAME
 *      directory (e.g. 'facebook.svg' -> 'facebook.png'). This is the
 *      PREFERRED, ZERO-RUNTIME-DEPENDENCY mechanism: run the bundled CLI
 *      tool `tools/render_logo_pngs.php` ONCE, on any machine that has an
 *      SVG rasteriser (Imagick, rsvg-convert, Inkscape, etc. - this
 *      environment has none of those), to generate a PNG twin for every
 *      predefined logo. From then on raster QR output "just works" with no
 *      runtime SVG rasterisation cost or dependency at all.
 *   2. The PHP `imagick` extension, IF loaded at request time
 *      (extension_loaded('imagick')) - rasterises the SVG on the fly via
 *      Imagick's librsvg-backed SVG delegate. This is a graceful bonus for
 *      hosts that happen to have Imagick installed; it is NEVER required.
 *   3. Otherwise: this is a NON-SILENT failure. A clear, actionable warning
 *      is logged via logError() explaining exactly what is missing (a PNG
 *      twin or the imagick extension) and null is returned, so the caller
 *      (overlayLogoOnRaster()) falls back to returning the QR code
 *      completely unmodified - the QR code itself STAYS FULLY VALID and
 *      SCANNABLE, it simply renders without the logo overlay, and the
 *      reason is now discoverable in the error log instead of being an
 *      invisible no-op.
 *
 * @param string $logoPath Absolute path to the logo image file
 *
 * @return \GdImage|null The loaded GD image resource, or null on failure
 *
 * @see https://www.php.net/manual/en/function.imagecreatefrompng.php
 * @see https://www.php.net/manual/en/function.imagecreatefromjpeg.php
 * @see https://www.php.net/manual/en/function.imagecreatefromgif.php
 * @see https://www.php.net/manual/en/function.imagecreatefromwebp.php
 * @see https://www.php.net/manual/en/function.exif-imagetype.php
 * @see https://www.php.net/manual/en/book.imagick.php
 * @see tools/render_logo_pngs.php - the PNG-twin generator CLI tool
 * @see overlayLogoOnSVG() - the unaffected, already-working SVG-output path
 */
function loadLogoImage(string $logoPath): ?\GdImage
{
    // ❌ Verify the file exists
    if (!file_exists($logoPath) || !is_file($logoPath)) {
        return null;
    }

    // ==================================================================
    // 🖼️ SVG handling (Issue #65) - GD cannot rasterise SVG at all, so any
    //     '.svg' path is routed through the PNG-twin / Imagick fallback
    //     chain documented in this function's doc block ABOVE, rather than
    //     being handed to GD (which would just fail).
    //
    //     Detection is by FILE EXTENSION (not MIME sniffing): every logo
    //     path reaching this function has already been through either
    //     resolvePredefinedLogoPath() (predefined logos - filenames are
    //     admin-curated), resolveEmojiLogoPath() (emoji centre-icons -
    //     Issue #67), or getLogoPath()'s Case 4 containment guard (uploaded
    //     logos) - all of which resolve real, existing files by their
    //     actual on-disk name, so the extension is trustworthy here.
    // ==================================================================
    $pathExtension = strtolower((string) pathinfo($logoPath, PATHINFO_EXTENSION));

    if ($pathExtension === 'svg') {
        // ------------------------------------------------------------
        // 1️⃣ Fallback 1: a same-basename PNG twin in the SAME directory.
        // ------------------------------------------------------------
        $pngTwinPath = pathinfo($logoPath, PATHINFO_DIRNAME)
            . DIRECTORY_SEPARATOR
            . pathinfo($logoPath, PATHINFO_FILENAME)
            . '.png';

        if (file_exists($pngTwinPath) && is_file($pngTwinPath)) {
            // ✅ Re-enter this SAME function with the PNG twin's path so the
            //    normal PNG-detection/GD-load logic below handles it exactly
            //    like any other raster logo (single code path, no duplication).
            return loadLogoImage($pngTwinPath);
        }

        // ------------------------------------------------------------
        // 2️⃣ Fallback 2: rasterise on the fly via the Imagick extension,
        //    ONLY if it is actually loaded in this PHP build/config.
        // ------------------------------------------------------------
        if (extension_loaded('imagick')) {
            try {
                // @see https://www.php.net/manual/en/imagick.readimageblob.php
                $svgBytes = @file_get_contents($logoPath);

                // 📐 Independent review (Codex C5 finding 2, 2026-11-25):
                //    measure the canvas the SVG asks for BEFORE Imagick draws
                //    it. A tiny file can declare an enormous canvas, and
                //    Imagick would try to allocate all of it. The intake
                //    screener already refuses such uploads; this also covers
                //    any SVG file on disk. Too big, or unreadable: skip.
                if ($svgBytes !== false && function_exists('measureSvgLogoCanvas')) {
                    $svgCanvas = measureSvgLogoCanvas($svgBytes);

                    if ($svgCanvas['ok'] !== true
                        || $svgCanvas['width'] > CUERCODE_LOGO_MAX_WIDTH
                        || $svgCanvas['height'] > CUERCODE_LOGO_MAX_HEIGHT
                    ) {
                        if (function_exists('logError')) {
                            logError(
                                'warning',
                                'SVG logo not rasterised: its canvas is too large or cannot be measured (Codex C5-2)',
                                'Path: ' . $logoPath
                            );
                        }
                        return null;
                    }
                } elseif ($svgBytes !== false) {
                    // 🔒 Fail closed: without the measuring function
                    //    (fn_validation.php not loaded) the size is unknown.
                    $svgBytes = false;
                }

                if ($svgBytes !== false) {
                    $imagickInstance = new \Imagick();

                    // 📌 Explicitly declare the source format as SVG so
                    //     Imagick's librsvg delegate is used even though we
                    //     are reading raw bytes rather than a '.svg' file
                    //     path directly.
                    // @see https://www.php.net/manual/en/imagick.setformat.php
                    $imagickInstance->setFormat('svg');
                    $imagickInstance->readImageBlob($svgBytes);

                    // 📌 Rasterise to 32-bit PNG (preserves alpha transparency)
                    //     before handing the bytes to GD.
                    // @see https://www.php.net/manual/en/imagick.setimageformat.php
                    $imagickInstance->setImageFormat('png32');
                    // 🐞 Found 2026-11-25 while checking Codex C5-2 on a real
                    //    ImageMagick 7.1.1: the setFormat('svg') above also
                    //    fixes the OUTPUT format there, so without this line
                    //    getImageBlob() hands back the SVG text, GD cannot
                    //    read it, and every raster QR code with an SVG logo
                    //    silently lost its logo. Harmless on ImageMagick 6.
                    // @see https://www.php.net/manual/en/imagick.setformat.php
                    $imagickInstance->setFormat('png32');
                    $rasterisedPngBytes = $imagickInstance->getImageBlob();

                    // 🧹 Free the Imagick object's native resources.
                    $imagickInstance->clear();
                    $imagickInstance->destroy();

                    // @see https://www.php.net/manual/en/function.imagecreatefromstring.php
                    $imagickResult = @imagecreatefromstring($rasterisedPngBytes);

                    if ($imagickResult instanceof \GdImage) {
                        // 📌 Configure alpha blending exactly as the normal
                        //     raster path does below, then return directly
                        //     (this bypasses the exif/mime detection block,
                        //     which is irrelevant to an in-memory blob).
                        imagealphablending($imagickResult, true);
                        imagesavealpha($imagickResult, true);
                        return $imagickResult;
                    }
                }
            } catch (\Throwable $e) {
                // ⚠️ Imagick rasterisation failed (malformed SVG, missing
                //    librsvg delegate, etc.) - fall through to the
                //    non-silent warning + null return below rather than
                //    throwing out of this function.
                if (function_exists('logError')) {
                    logError(
                        'warning',
                        'Imagick SVG rasterisation failed for logo overlay',
                        'Path: ' . $logoPath . ' | ' . logErrorKind($e)
                    );
                }
            }
        }

        // ------------------------------------------------------------
        // 3️⃣ NEITHER fallback is available: do NOT silently drop the logo.
        //    Log a clear, actionable warning and return null so the caller
        //    (overlayLogoOnRaster()) skips the overlay and returns the QR
        //    code UNCHANGED (still fully valid/scannable) - the difference
        //    from before this fix is that the reason is now DISCOVERABLE.
        // ------------------------------------------------------------
        if (function_exists('logError')) {
            logError(
                'warning',
                'Raster SVG logo overlay skipped: no PNG twin and no Imagick extension (#65)',
                'Path: ' . $logoPath . ' | Generate a PNG twin via '
                . '`php tools/render_logo_pngs.php` (in an environment with an '
                . 'SVG rasteriser) or enable the php-imagick extension so SVG '
                . 'logos can be rasterised for raster (PNG/JPG/GIF/WEBP) QR '
                . 'output. SVG-output QR codes are unaffected - they already '
                . 'embed the logo via overlayLogoOnSVG().'
            );
        }

        return null;
    }

    // 🛡️ Round 23 M1: never open a picture whose header names more than the
    //    logo limits or the memory left (GD makes room for the whole picture
    //    first). This covers every file that reaches here - site logos,
    //    emoji, kept uploads - not only fresh uploads, which were checked.
    //    An animated WebP's header names its canvas, also checked here; its
    //    frame is checked again by qrLogoWebpFirstFrame().
    $headerBytes = @file_get_contents($logoPath);
    if (!is_string($headerBytes) || !qrPictureHeaderFits($headerBytes)) {
        return null;
    }
    unset($headerBytes);

    // 📌 Detect the image type using exif_imagetype() or mime_content_type()
    // @see https://www.php.net/manual/en/function.exif-imagetype.php
    $imageType = null;

    if (function_exists('exif_imagetype')) {
        $imageType = @exif_imagetype($logoPath);
    }

    // 📌 Fallback: use mime_content_type
    if ($imageType === false || $imageType === null) {
        $mimeType = '';
        if (function_exists('mime_content_type')) {
            $mimeType = @mime_content_type($logoPath);
        }

        // 📌 Map MIME type to IMAGETYPE_* constant
        $mimeMap = [
            'image/png'  => IMAGETYPE_PNG,
            'image/jpeg' => IMAGETYPE_JPEG,
            'image/gif'  => IMAGETYPE_GIF,
            'image/webp' => IMAGETYPE_WEBP,
        ];

        if (isset($mimeMap[$mimeType])) {
            $imageType = $mimeMap[$mimeType];
        } else {
            $imageType = null;
        }
    }

    // 📌 Load the image using the appropriate GD function
    $logoImage = null;

    try {
        if ($imageType === IMAGETYPE_PNG) {
            // @see https://www.php.net/manual/en/function.imagecreatefrompng.php
            $logoImage = @imagecreatefrompng($logoPath);
        } elseif ($imageType === IMAGETYPE_JPEG) {
            // @see https://www.php.net/manual/en/function.imagecreatefromjpeg.php
            $logoImage = @imagecreatefromjpeg($logoPath);
        } elseif ($imageType === IMAGETYPE_GIF) {
            // @see https://www.php.net/manual/en/function.imagecreatefromgif.php
            $logoImage = @imagecreatefromgif($logoPath);
        } elseif ($imageType === IMAGETYPE_WEBP) {
            // @see https://www.php.net/manual/en/function.imagecreatefromwebp.php
            $logoImage = @imagecreatefromwebp($logoPath);
            // 🎞️ #212 L2: an animated WebP (GD cannot open it) is drawn from its first frame.
            if (!($logoImage instanceof \GdImage)) {
                $firstFrame = qrLogoWebpFirstFrame((string) @file_get_contents($logoPath));
                if ($firstFrame !== null) {
                    $logoImage = @imagecreatefromstring($firstFrame);
                }
            }
        } else {
            // 📌 Fallback: try imagecreatefromstring() for unknown types
            // @see https://www.php.net/manual/en/function.imagecreatefromstring.php
            $fileData  = @file_get_contents($logoPath);
            if ($fileData !== false) {
                $logoImage = @imagecreatefromstring($fileData);
            }
        }
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError(
                'warning',
                'Failed to load logo image via GD',
                'Path: ' . $logoPath . ' | ' . logErrorKind($e)
            );
        }
        return null;
    }

    if ($logoImage === false || $logoImage === null) {
        return null;
    }

    // 📌 Configure alpha blending for proper transparency compositing
    // @see https://www.php.net/manual/en/function.imagealphablending.php
    imagealphablending($logoImage, true);
    // @see https://www.php.net/manual/en/function.imagesavealpha.php
    imagesavealpha($logoImage, true);

    return $logoImage;
}

// ==============================================================================
// 📦 renderGdImageToString() - Render a GD image to a binary string
// ==============================================================================

/**
 * 📦 Render a GD image resource to a binary string in the specified format
 *
 * Uses output buffering to capture the image output function's result
 * as a string instead of writing to stdout.
 *
 * @param \GdImage $image  The GD image resource to render
 * @param string   $format The output format: 'png', 'jpg', 'gif', 'webp'
 *
 * @return string The image data as a binary string
 *
 * @see https://www.php.net/manual/en/function.ob-start.php
 * @see https://www.php.net/manual/en/function.ob-get-clean.php
 * @see https://www.php.net/manual/en/function.imagepng.php
 * @see https://www.php.net/manual/en/function.imagejpeg.php
 *
 * @example
 *   $pngData = renderGdImageToString($image, 'png');
 *   $jpgData = renderGdImageToString($image, 'jpg');
 */
function renderGdImageToString(\GdImage $image, string $format = 'png'): string
{
    // 📌 Start output buffering to capture image output
    // @see https://www.php.net/manual/en/function.ob-start.php
    ob_start();

    // 📌 Render the image in the specified format
    if ($format === 'jpg' || $format === 'jpeg') {
        // @see https://www.php.net/manual/en/function.imagejpeg.php
        imagejpeg($image, null, 90);
    } elseif ($format === 'gif') {
        // @see https://www.php.net/manual/en/function.imagegif.php
        imagegif($image);
    } elseif ($format === 'webp') {
        // @see https://www.php.net/manual/en/function.imagewebp.php
        imagewebp($image, null, 90);
    } else {
        // 📌 Default: PNG with maximum compression
        // @see https://www.php.net/manual/en/function.imagepng.php
        imagepng($image, null, 9);
    }

    // 📌 Capture the buffered output and return it
    // @see https://www.php.net/manual/en/function.ob-get-clean.php
    $output = ob_get_clean();

    if ($output !== false) {
        return $output;
    } else {
        return '';
    }
}
