<?php
/**
 * ==============================================================================
 * 🎨 CueRCode - Dynamic QR codes: the picture style kept with each code (decision 0054, #167)
 * ==============================================================================
 *
 * Path: _functions/fn_dynamic_qr_style.php
 *
 * WHAT THIS IS (plain English):
 *   Decision 0054: a dynamic code made on the generator page looks like the
 *   preview the member designed there - the same colours, logo (including an
 *   emoji centre icon) and frame. A dynamic code's picture is not always drawn
 *   at once (it may wait for its link-safety check, or be finished later by
 *   the tidy step, and the member can make a new picture at any time), so the
 *   chosen style is KEPT WITH THE CODE (tblQRRedirects.styleJSON, upgrade
 *   0015) and every picture of the code is drawn from it.
 *
 *   The style is checked when it is saved AND every time it is used, by the
 *   generator's own checks (buildCustomizationFromRequest(),
 *   applyAccessiblePreset(), rejectUnsafeBase64SvgLogo(),
 *   validateCustomization(), the logo size and pixel limits), and drawn by
 *   the same engine (generateQRCode(), through dynamicQrDrawPicture()). On top
 *   of those, because a dynamic code is printed and takes one of a member's
 *   few places:
 *     - only the style fields below are kept (never a format, a pinned
 *       version, a gradient or anything else);
 *     - the logo can only be one of the site's own logos (by number), one of
 *       its emoji, or a picture the member uploaded - never a file path or a
 *       web address;
 *     - the colours must stand out from the background: at least 4.5 to 1
 *       (#195 L5, measured; it was the accessible preset's 3 to 1) for the
 *       code and for the corner markers, dark on light;
 *     - the choices measured unreadable are refused: a logo over 25% of the
 *       width, no quiet zone, round or dotted modules with a logo in a
 *       picture under 150 pixels (dynamicQrStyleUnreadableChoice());
 *     - a logo always makes the error correction "H" (the generator already
 *       does this when it draws).
 *   Every refusal comes before any place is taken. The rules come from
 *   decoding the engine's own pictures with two independent QR readers.
 *
 * The style holds no personal details beyond an uploaded logo; it is part of
 * "Download my data" and is removed when the account is deleted.
 *
 * House rules: full multi-line PHP (no ??, ternaries or arrow functions),
 * MySQLi prepared statements through dbQuery(), every SQL name in back-quotes.
 * Nothing here calls errorResponse()/successResponse() (both exit).
 *
 * @package     CueRCode
 * @subpackage  Dynamic QR
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (decision 0054, #167)
 * @see         _functions/fn_api_generate.php - buildCustomizationFromRequest(), validateCustomization()
 * @see         _functions/fn_api_redirects.php - dynamicQrDrawPicture()
 * @see         docs/decisions/0054-generator-dynamic-codes-use-the-chosen-style.md
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $dynamicStyleScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $dynamicStyleScriptFilename = '';
}
if (basename($dynamicStyleScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}

// 🧾 #208 M3: readers here note a failed database read (fn_read_failures.php),
//    so "Download my data" can tell a complete download from a partial one.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_read_failures.php';
unset($dynamicStyleScriptFilename);

// ==============================================================================
// 📦 What this file builds on
// ==============================================================================
if (!function_exists('buildCustomizationFromRequest')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_generate.php';
}
// 🎨 validateColor(): validateCustomization() skips the colour check when it is
//    not loaded, and a dynamic code's colours must always be checked.
if (!function_exists('validateColor')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_validation.php';
}
// 🔎 dynamicQrUpgradeColumnsReady() (one helper for "has this upgrade been applied").
if (!function_exists('dynamicQrUpgradeColumnsReady')) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_api_redirects.php';
}

// ==============================================================================
// 🔧 Constants
// ==============================================================================

/** @var array<int, string> The only customisation fields a dynamic code keeps (decision 0054). */
if (!defined('CUERCODE_DYNAMIC_STYLE_KEYS')) {
    define('CUERCODE_DYNAMIC_STYLE_KEYS', [
        'fg_color', 'bg_color', 'marker_color', 'transparent',
        'pattern', 'marker_border', 'marker_center',
        'logo', 'logo_data', 'logo_mime', 'logo_size_pct',
        'frame_style', 'frame_label', 'frame_color',
        'ecc', 'quiet_zone', 'preset', 'size', 'pdf_layout',
    ]);
}

/** @var float Least contrast between the code (and its corner markers) and the background (#195 L5, measured: greys at 3.0, 3.5 and 4.0 to 1 were not read by one of two QR readers at some sizes, with a frame or a logo; 4.3 and 4.5 to 1 were read at every size tried, like black). */
if (!defined('CUERCODE_DYNAMIC_STYLE_MIN_CONTRAST')) {
    define('CUERCODE_DYNAMIC_STYLE_MIN_CONTRAST', 4.5);
}

/** @var int Narrowest picture of a dynamic code with round or dotted modules AND a logo, in pixels (#195 L5, measured: at 100 one of two QR readers failed every such style; from 150 both read them). */
if (!defined('CUERCODE_DYNAMIC_STYLE_MIN_SIZE_ROUND_LOGO')) {
    define('CUERCODE_DYNAMIC_STYLE_MIN_SIZE_ROUND_LOGO', 150);
}

/** @var int Largest logo on a dynamic code, as a percentage of its width (25% decoded in every combination measured, #167). */
if (!defined('CUERCODE_DYNAMIC_STYLE_MAX_LOGO_PCT')) {
    define('CUERCODE_DYNAMIC_STYLE_MAX_LOGO_PCT', 25);
}

/** @var int Largest stored style, in bytes (an uploaded logo is at most 2 MB, about 2.8 MB written out). */
if (!defined('CUERCODE_DYNAMIC_STYLE_MAX_BYTES')) {
    define('CUERCODE_DYNAMIC_STYLE_MAX_BYTES', 3 * 1024 * 1024);
}

// ==============================================================================
// ✅ Checking a style
// ==============================================================================

/**
 * ✅ Check a style (from the generator page, the API's "customization", or
 *    read back from a code) and turn it into the generator's customisation
 *    for one picture. The same checks every time (decision 0054: validated on
 *    write AND on read).
 *
 * @param array<string, mixed> $raw    The style fields (anything else is ignored)
 * @param string               $format The picture's format (png, svg, pdf...)
 * @return array{ok: bool, httpCode: int, errorCode: string, message: string, style: array<string, mixed>, customization: array<string, mixed>}
 *         style: what is kept with the code; customization: ready for dynamicQrDrawPicture()
 */
function dynamicQrStyleCheck(array $raw, string $format): array
{
    // 📌 Each refusal is written as 'errorCode' => 'X' so the API's error
    //    catalogue check (tests/test_error_catalogue.php) finds every code.
    $refuse = static function (array $facts): array {
        return ['ok' => false, 'httpCode' => (int) $facts['httpCode'], 'errorCode' => (string) $facts['errorCode'], 'message' => (string) $facts['message'], 'style' => [], 'customization' => []];
    };

    loadQRGenerationFunctions();

    // 🧺 1. Only the style fields; everything else is dropped.
    $kept = [];
    foreach (CUERCODE_DYNAMIC_STYLE_KEYS as $key) {
        if (array_key_exists($key, $raw) && (is_scalar($raw[$key]) || $raw[$key] === null)) {
            $kept[$key] = $raw[$key];
        }
    }

    // 📏 2. The generator's own length limit on the frame wording.
    $tooLong = validateRequestFieldLengths(['customization' => $kept]);
    if ($tooLong !== null) {
        return $refuse(['httpCode' => 400, 'errorCode' => 'FIELD_TOO_LONG', 'message' => $tooLong]);
    }

    // 🖼️ 3. The logo: the site's own logo, its emoji, or an uploaded picture.
    $logoKind = dynamicQrStyleLogoKind($kept);
    if ($logoKind === 'not_allowed') {
        return $refuse(['httpCode' => 422, 'errorCode' => 'LOGO_NOT_ALLOWED', 'message' => 'A dynamic code\'s logo must be one of our logos or emoji, or a picture you upload. Choose another logo, or none.']);
    }
    if ($logoKind === 'none') {
        unset($kept['logo'], $kept['logo_data'], $kept['logo_mime']);
    } elseif ($logoKind === 'upload' && (!isset($kept['logo_data']) || !is_string($kept['logo_data']) || $kept['logo_data'] === '')) {
        // 📌 A data address given as the logo itself (the API allows it).
        $kept['logo_data'] = (string) $kept['logo'];
        $kept['logo']      = 'upload';
    } elseif ($logoKind === 'upload') {
        $kept['logo'] = 'upload';
    } else {
        unset($kept['logo_data'], $kept['logo_mime']);
    }

    // 🧱 4. The generator's own builder and checks, in its own order.
    $kept['format'] = $format;
    $customization  = buildCustomizationFromRequest($kept);
    unset($kept['format']);
    if (function_exists('applyAccessiblePreset')) {
        $customization = applyAccessiblePreset($customization);
    }
    if (isset($customization['_accessible_meta']) && is_array($customization['_accessible_meta'])) {
        $meta = $customization['_accessible_meta'];
        unset($customization['_accessible_meta']);
        if (isset($meta['contrast_level']) && $meta['contrast_level'] === 'fail') {
            return $refuse(['httpCode' => 422, 'errorCode' => 'ACCESSIBLE_CONTRAST_TOO_LOW', 'message' => 'Accessible preset rejected: the foreground/background contrast ratio (' . $meta['contrast_ratio'] . ':1) is below the WCAG minimum of 3:1 required for the accessible preset. Choose a higher-contrast foreground/background colour pair.']);
        }
    }
    // 🛂 #208 M2: the same logo checks as making any code
    //    (qrUploadedLogoRefusal(), fn_qr_logo.php): LOGO_SVG_REJECTED,
    //    LOGO_TOO_LARGE (decision 0068) or LOGO_NOT_USABLE.
    $logoRefusal = qrUploadedLogoRefusal($customization);
    if ($logoRefusal !== null) {
        return $refuse(['httpCode' => 422, 'errorCode' => $logoRefusal['errorCode'], 'message' => $logoRefusal['message']]);
    }
    $problem = validateCustomization($customization);
    if ($problem !== null) {
        return $refuse(['httpCode' => 400, 'errorCode' => 'INVALID_CUSTOMIZATION', 'message' => $problem]);
    }

    // 🖼️ 5. An uploaded logo must pass the generator's size and pixel limits
    //    now (when drawing, a logo that fails is silently left out).
    if ($logoKind === 'upload') {
        if (!isset($customization['logo']) || !is_string($customization['logo']) || !dynamicQrStyleUploadedLogoUsable($customization['logo'])) {
            return $refuse(['httpCode' => 422, 'errorCode' => 'LOGO_NOT_USABLE', 'message' => 'The uploaded logo could not be used: it must be a PNG, JPEG, GIF, WebP or safe SVG picture of at most ' . qrPlainBytes(CUERCODE_LOGO_MAX_DECODED_BYTES) . ', and a picture (not SVG) at most ' . qrLogoMaxSide() . ' pixels wide or high.']);
        }
    }

    // 🌗 6. The code and its corner markers must stand out from the background.
    $background = '#ffffff';
    if (isset($customization['bg_color']) && is_string($customization['bg_color']) && $customization['bg_color'] !== '') {
        $background = $customization['bg_color'];
    }
    $foreground = '#000000';
    if (isset($customization['fg_color']) && is_string($customization['fg_color']) && $customization['fg_color'] !== '') {
        $foreground = $customization['fg_color'];
    }
    $pairs = ['code' => $foreground];
    if (isset($customization['marker_color']) && is_string($customization['marker_color']) && $customization['marker_color'] !== '') {
        $pairs['corner markers'] = $customization['marker_color'];
    }
    foreach ($pairs as $what => $colour) {
        $ratio = qrContrastRatio($colour, $background);
        if ($ratio < CUERCODE_DYNAMIC_STYLE_MIN_CONTRAST) {
            return $refuse(['httpCode' => 422, 'errorCode' => 'STYLE_CONTRAST_TOO_LOW', 'message' => 'The colours of the ' . $what . ' and the background are too close (' . number_format($ratio, 2) . ' to 1; at least ' . number_format(CUERCODE_DYNAMIC_STYLE_MIN_CONTRAST, 1) . ' to 1 is needed), so phones may not be able to read the code. Choose a darker colour for the ' . $what . ' or a lighter background.']);
        }
        // 🌓 Dark on light: a light code on a dark background is read by
        //    some phone readers but not others (one of the two readers used to
        //    measure this could not read it).
        if (qrRelativeLuminance(hexToRgb($colour)) > qrRelativeLuminance(hexToRgb($background))) {
            return $refuse(['httpCode' => 422, 'errorCode' => 'STYLE_NOT_SCANNABLE', 'message' => 'The ' . $what . ' must be darker than the background (a light code on a dark background cannot be read by every phone). Swap the two colours.']);
        }
    }

    // 🔍 7. Other choices that measured unreadable (round or dotted modules
    //    with rounded corner markers; a logo over a quarter of the width;
    //    no quiet zone round the code).
    $unreadable = dynamicQrStyleUnreadableChoice($customization);
    if ($unreadable !== '') {
        return $refuse(['httpCode' => 422, 'errorCode' => 'STYLE_NOT_SCANNABLE', 'message' => $unreadable]);
    }

    // 💾 What is kept: the checked values, never the format.
    $style = [];
    foreach (CUERCODE_DYNAMIC_STYLE_KEYS as $key) {
        if (array_key_exists($key, $customization)) {
            $style[$key] = $customization[$key];
        }
    }
    if ($logoKind === 'upload') {
        $style['logo']      = 'upload';
        $style['logo_data'] = $customization['logo'];
    }

    return ['ok' => true, 'httpCode' => 200, 'errorCode' => '', 'message' => '', 'style' => $style, 'customization' => $customization];
}

/**
 * 🔍 A style choice that makes a printed code unreadable, in plain words, or
 *    '' when there is none. PURE. Each rule comes from decoding pictures the
 *    site's own engine drew, with two independent QR readers (zxing-cpp and
 *    OpenCV), in PNG and SVG (2026-11-29, #167):
 *      - (round or dotted modules with rounded corner markers used to be
 *        refused here: the drawing engine drew the corner squares as separate
 *        dots. #194 fixed the drawing - solid corner markers, the nearest
 *        readable shape for circle, extra-rounded and diamond choices - and
 *        both readers read every such combination, so it is allowed now);
 *      - a logo wider than CUERCODE_DYNAMIC_STYLE_MAX_LOGO_PCT % of the code:
 *        at 30% with dots one reader failed, at 35% both failed; 25% passed
 *        every combination tried;
 *      - no quiet zone (the blank margin the QR standard requires): one
 *        reader failed;
 *      - (#195 L5, 2026-11-29) round or dotted modules with a logo in a
 *        picture under CUERCODE_DYNAMIC_STYLE_MIN_SIZE_ROUND_LOGO pixels:
 *        one reader failed every such style at 100.
 *
 * @param array<string, mixed> $customization Built by buildCustomizationFromRequest()
 * @return string
 */
function dynamicQrStyleUnreadableChoice(array $customization): string
{
    if (!empty($customization['logo']) && isset($customization['logo_size_pct']) && (int) $customization['logo_size_pct'] > CUERCODE_DYNAMIC_STYLE_MAX_LOGO_PCT) {
        return 'The logo can cover at most ' . CUERCODE_DYNAMIC_STYLE_MAX_LOGO_PCT . '% of the width of a dynamic code, or phones may not be able to read it. Make the logo smaller.';
    }

    if (isset($customization['quiet_zone']) && $customization['quiet_zone'] === false) {
        return 'A dynamic code needs the blank margin (quiet zone) round it, or some phones cannot read it. Switch the quiet zone back on.';
    }

    // 📏 #195 L5: small pictures with round or dotted modules and a logo.
    $pattern = '';
    if (isset($customization['pattern']) && is_string($customization['pattern'])) {
        $pattern = strtolower(trim($customization['pattern']));
    }
    $size = 800;
    if (isset($customization['size'])) {
        $size = (int) $customization['size'];
    }
    if (!empty($customization['logo']) && ($pattern === 'round' || $pattern === 'dot') && $size < CUERCODE_DYNAMIC_STYLE_MIN_SIZE_ROUND_LOGO) {
        return 'With round or dotted modules and a logo, a dynamic code must be at least ' . CUERCODE_DYNAMIC_STYLE_MIN_SIZE_ROUND_LOGO . ' pixels wide, or phones may not be able to read it. Make it bigger, or choose square modules.';
    }

    return '';
}

/**
 * 🖼️ Which kind of logo a style asks for. PURE apart from the look-ups that
 *    prove a logo number or emoji exists.
 *
 * @param array<string, mixed> $kept
 * @return string none | predefined | emoji | upload | not_allowed
 */
function dynamicQrStyleLogoKind(array $kept): string
{
    if (!array_key_exists('logo', $kept) || $kept['logo'] === null || $kept['logo'] === '' || $kept['logo'] === false) {
        return 'none';
    }
    $logo = $kept['logo'];

    if (is_int($logo) || (is_string($logo) && preg_match('/^[1-9][0-9]{0,9}$/', $logo) === 1)) {
        if (getLogoPathFromDatabase((int) $logo) !== null) {
            return 'predefined';
        }
        return 'not_allowed';
    }
    if (!is_string($logo)) {
        return 'not_allowed';
    }
    if (str_starts_with($logo, 'emoji:')) {
        if (getEmojiLogoPath(substr($logo, strlen('emoji:'))) !== null) {
            return 'emoji';
        }
        return 'not_allowed';
    }
    if (strtolower(trim($logo)) === 'upload' && isset($kept['logo_data']) && is_string($kept['logo_data']) && preg_match('#^data:image/[a-zA-Z0-9.+-]+;base64,#', $kept['logo_data']) === 1) {
        return 'upload';
    }
    if (preg_match('#^data:image/[a-zA-Z0-9.+-]+;base64,#', $logo) === 1) {
        return 'upload';
    }

    // 🚫 Anything else - a file path, a web address - is never a dynamic code's logo.
    return 'not_allowed';
}

/**
 * 🖼️ Does an uploaded logo pass the generator's own decoding and its size and
 *    pixel limits (saveBase64LogoToTemp())? The temporary copy is removed again.
 *
 * @param string $dataUri
 * @return bool
 */
function dynamicQrStyleUploadedLogoUsable(string $dataUri): bool
{
    $path = saveBase64LogoToTemp($dataUri);
    if ($path === null) {
        return false;
    }
    cleanUpLogoPath($dataUri, $path);

    return true;
}

// ==============================================================================
// 💾 Keeping and reading the style
// ==============================================================================

/**
 * 🔎 Has upgrade 0015 (tblQRRedirects.styleJSON) been applied?
 *
 * @param bool $forget
 * @return bool
 */
function dynamicQrUpgrade0015Ready(bool $forget = false): bool
{
    return dynamicQrUpgradeColumnsReady('0015', ['styleJSON'], $forget);
}

/** @var int Codes never made whose kept style one tidy run forgets at most (#195 M2). */
if (!defined('CUERCODE_DYNAMIC_STYLE_FORGET_BATCH')) {
    define('CUERCODE_DYNAMIC_STYLE_FORGET_BATCH', 100);
}

/**
 * 🧹 Forget the kept style (and any uploaded logo in it) of codes that were
 *    never made ("failed") (#195 M2). Such a code never works, does not count
 *    towards the limit and never has a picture drawn, so nothing needs its
 *    style; kept, each could hold up to about 2.7 MB for ever, and a member's
 *    "Download my data" ran out of memory at about 30 of them. Called where
 *    a code becomes "failed", by the every-minute tidy step (older rows, and
 *    any missed), and before a member's data is gathered for the download.
 *    Best effort: never throws; nothing to do before upgrade 0015.
 *
 * @param int|null $redirectId  Only this code (null = any)
 * @param int|null $ownerUserId Only this member's codes (null = anyone's)
 * @param int      $batch       Most codes at once
 * @return int How many codes' styles were forgotten
 */
function dynamicQrForgetStylesOfFailedCodes(?int $redirectId = null, ?int $ownerUserId = null, int $batch = CUERCODE_DYNAMIC_STYLE_FORGET_BATCH): int
{
    if (!function_exists('dbQuery') || $batch < 1 || !dynamicQrUpgrade0015Ready()) {
        return 0;
    }

    $where  = '';
    $types  = '';
    $params = [];
    if ($redirectId !== null) {
        $where   .= ' AND `redirectID` = ?';
        $types   .= 'i';
        $params[] = $redirectId;
    }
    if ($ownerUserId !== null) {
        $where   .= ' AND `ownerUserID` = ?';
        $types   .= 'i';
        $params[] = $ownerUserId;
    }
    $types   .= 'i';
    $params[] = $batch;

    try {
        $stmt = dbQuery(
            "UPDATE `tblQRRedirects` /* any kind of link */ SET `styleJSON` = NULL WHERE `syncState` = 'failed' AND `styleJSON` IS NOT NULL" . $where . ' LIMIT ?',
            $types,
            $params
        );
        $forgotten = (int) $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError('warning', 'The kept style of dynamic codes that were never made could not be forgotten (tried again later)', get_class($e));
        }
        return 0;
    }

    return $forgotten;
}

/**
 * 💾 A checked style as stored text (null for none, or when it is too big).
 *
 * @param array<string, mixed>|null $style From dynamicQrStyleCheck()
 * @return string|null
 */
function dynamicQrStyleEncode(?array $style): ?string
{
    if ($style === null || $style === []) {
        return null;
    }
    $text = json_encode($style, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($text) || strlen($text) > CUERCODE_DYNAMIC_STYLE_MAX_BYTES) {
        return null;
    }

    return $text;
}

/**
 * 🔎 The stored style of one code, as plain text (null for none, before
 *    upgrade 0015, or when the database cannot be read). Both forms are read:
 *    plain, and encrypted (decision 0113).
 *
 * @param int $redirectId
 * @return string|null
 *
 * @throws ContentStoreException When an encrypted style cannot be opened: it
 *                               is never treated as "no style".
 */
function dynamicQrStyleTextOf(int $redirectId): ?string
{
    if (!dynamicQrUpgrade0015Ready()) {
        return null;
    }

    try {
        $stmt = dbQuery('SELECT `styleJSON`, `redirectUUID` FROM `tblQRRedirects` /* any kind of link */ WHERE `redirectID` = ? LIMIT 1', 'i', [$redirectId]);
        $row  = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (\Throwable $e) {
        readFailureNote($e); // 🧾 #208 M3: "Download my data" must not look complete without this part
        return null;
    }

    if (!is_array($row) || !is_string($row['styleJSON']) || $row['styleJSON'] === '') {
        return null;
    }

    require_once __DIR__ . DIRECTORY_SEPARATOR . 'fn_content_store.php';
    $uuid = '';
    if (isset($row['redirectUUID'])) {
        $uuid = (string) $row['redirectUUID'];
    }

    return contentStoreOpenStyle($row['styleJSON'], $uuid);
}

/**
 * 🎨 The customisation for a new picture of a code: its kept style, checked
 *    again (decision 0054), in the chosen format. A code without a style, or
 *    whose kept style no longer passes the checks (for example its logo was
 *    removed from the site), is drawn in the plain style and says so. A kept
 *    logo picture over today's pixel limit (kept before decision 0068) is
 *    made smaller on the server first, so the style still applies (#208 L2).
 *
 * @param string|null $styleText From dynamicQrStyleTextOf()
 * @param string      $format    png | svg | pdf
 * @return array{customization: array<string, mixed>, styled: bool, problem: string}
 *         problem: '' | the plain-words reason the kept style was not used
 */
function dynamicQrStyleCustomization(?string $styleText, string $format): array
{
    $plain = buildCustomizationFromRequest(['format' => $format]);

    if ($styleText === null || $styleText === '') {
        return ['customization' => $plain, 'styled' => false, 'problem' => ''];
    }

    $decoded = null;
    if (strlen($styleText) <= CUERCODE_DYNAMIC_STYLE_MAX_BYTES) {
        $decoded = json_decode($styleText, true);
    }
    if (!is_array($decoded)) {
        return ['customization' => $plain, 'styled' => false, 'problem' => 'The style saved with this code could not be read.'];
    }

    $checked = dynamicQrStyleCheck($decoded, $format);

    // ✂️ #208 L2: a style kept before decision 0068 may hold a logo picture
    //    of 2,001 to 4,096 pixels, now over the limit. Its owner cannot send
    //    it again, so it is made smaller here (shape and see-through parts
    //    kept) and checked again, instead of the code falling back to the
    //    plain style. At the sizes a logo is drawn (at most 35% of the code)
    //    the picture looks the same.
    if ($checked['ok'] !== true && $checked['errorCode'] === 'LOGO_TOO_LARGE') {
        $logoField = 'logo_data';
        if (!isset($decoded['logo_data']) || !is_string($decoded['logo_data'])) {
            $logoField = 'logo';
        }
        if (isset($decoded[$logoField]) && is_string($decoded[$logoField])) {
            $smaller = qrLogoShrinkDataUri($decoded[$logoField], qrLogoMaxSide());
            if ($smaller !== null) {
                $decoded[$logoField] = $smaller;
                $checked = dynamicQrStyleCheck($decoded, $format);
            }
        }
    }

    if ($checked['ok'] !== true) {
        if (function_exists('logError')) {
            logError('warning', 'A dynamic code\'s saved style no longer passes the checks; drawn in the plain style', 'errorCode: ' . $checked['errorCode']);
        }
        return ['customization' => $plain, 'styled' => false, 'problem' => 'The style saved with this code can no longer be used (' . $checked['message'] . ')'];
    }

    return ['customization' => $checked['customization'], 'styled' => true, 'problem' => ''];
}

/**
 * 📤 The kept style for "Download my data": the stored fields as they are
 *    (an uploaded logo included, as the member's own picture), or null.
 *
 * @param string|null $styleText
 * @return array<string, mixed>|null
 */
function dynamicQrStyleForExport(?string $styleText): ?array
{
    if ($styleText === null || $styleText === '' || strlen($styleText) > CUERCODE_DYNAMIC_STYLE_MAX_BYTES) {
        return null;
    }
    $decoded = json_decode($styleText, true);
    if (!is_array($decoded)) {
        return null;
    }

    $style = [];
    foreach (CUERCODE_DYNAMIC_STYLE_KEYS as $key) {
        if (array_key_exists($key, $decoded)) {
            $style[$key] = $decoded[$key];
        }
    }

    return $style;
}

/**
 * 🧾 A style sent as text by the generator page's form (style_json), checked;
 *    an empty field means the plain style.
 *
 * @param mixed  $field  The posted field
 * @param string $format The first picture's format
 * @return array dynamicQrStyleCheck()'s answer; style [] for the plain style
 */
function dynamicQrStyleFromPostedText(mixed $field, string $format): array
{
    if ($field === null || $field === '') {
        return ['ok' => true, 'httpCode' => 200, 'errorCode' => '', 'message' => '', 'style' => [], 'customization' => buildCustomizationFromRequest(['format' => $format])];
    }
    if (!is_string($field) || strlen($field) > CUERCODE_DYNAMIC_STYLE_MAX_BYTES) {
        return ['ok' => false, 'httpCode' => 400, 'errorCode' => 'INVALID_CUSTOMIZATION', 'message' => 'The chosen style could not be read. Reload the page and try again.', 'style' => [], 'customization' => []];
    }
    $decoded = json_decode($field, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'httpCode' => 400, 'errorCode' => 'INVALID_CUSTOMIZATION', 'message' => 'The chosen style could not be read. Reload the page and try again.', 'style' => [], 'customization' => []];
    }

    return dynamicQrStyleCheck($decoded, $format);
}
