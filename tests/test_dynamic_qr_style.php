<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - A dynamic code keeps the style chosen for it (decision 0054, #167)
 * ==============================================================================
 *
 * Path: tests/test_dynamic_qr_style.php
 *
 * Covers, without a database:
 *   1. Only the style fields are kept (never the format, a pinned version or
 *      a gradient), and what is kept reads back to the same drawing settings.
 *   2. The logo: an emoji of the site's set, or an uploaded picture, is kept;
 *      a file path, a web address, an unknown emoji or a too-large picture is
 *      refused before any place is taken.
 *   3. The scannability guards: the code and its corner markers must stand out
 *      from the background (3 to 1, dark on light); rounded corner markers
 *      with round or dotted modules, a logo over 25% and no quiet zone are
 *      refused (each measured unreadable with real QR readers); the accessible
 *      preset's own refusal; a logo always draws with error correction "H".
 *   4. A kept style that no longer passes the checks, or cannot be read, is
 *      drawn in the plain style and says why.
 *   5. Source checks for what needs a database: the style is saved with the
 *      new row, read for every later picture, removed at account deletion,
 *      and included in "Download my data"; the generator page sends it;
 *      openapi.json and upgrade 0015.
 * The real-database behaviour is section S of
 * tests/integration/dynamic_qr_real_mysql.php and section P of
 * tests/integration/link_checks_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (decision 0054, #167)
 * @see         web/CueRCode.net/_functions/fn_dynamic_qr_style.php
 */

requireFn('fn_dynamic_qr_member.php');
requireFn('fn_dynamic_qr_style.php');
loadQRGenerationFunctions();

$dsRead = static function (string $dsPath): string {
    return (string) file_get_contents(CUERCODE_SITE_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $dsPath));
};

/**
 * 🖼️ A small PNG as a data address (drawn with GD).
 *
 * @param int $dsSize Width and height in pixels
 * @return string
 */
function dsPngDataUri(int $dsSize): string
{
    $dsImage = imagecreatetruecolor($dsSize, $dsSize);
    imagefill($dsImage, 0, 0, imagecolorallocate($dsImage, 220, 30, 60));
    ob_start();
    imagepng($dsImage);
    $dsBytes = (string) ob_get_clean();
    return 'data:image/png;base64,' . base64_encode($dsBytes);
}

// ==============================================================================
// 1. Only the style fields
// ==============================================================================
$dsOut = dynamicQrStyleCheck([
    'fg_color' => '#1a237e', 'bg_color' => '#ffffff', 'pattern' => 'round', 'marker_border' => 'square', 'marker_center' => 'square',
    'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME', 'frame_color' => '#1a237e',
    'format' => 'webp', 'version' => 3, 'gradient' => ['type' => 'linear'], 'save_file' => false, 'scan_distance_cm' => 100, 'surprise' => 'x',
], 'png');
assertTrue($dsOut['ok'], 'a style with colours, a round pattern, marker shapes and a frame is accepted');
foreach (['format', 'version', 'gradient', 'save_file', 'scan_distance_cm', 'surprise'] as $dsDropped) {
    assertFalse(array_key_exists($dsDropped, $dsOut['style']), 'not kept with the code: ' . $dsDropped);
}
assertEquals('#1a237e', $dsOut['style']['fg_color'], 'the code colour is kept');
assertEquals('round', $dsOut['style']['pattern'], 'the pattern is kept');
assertEquals('banner-bottom', $dsOut['style']['frame_style'], 'the frame is kept');
assertEquals('SCAN ME', $dsOut['style']['frame_label'], '...with its words');
assertEquals('png', $dsOut['customization']['format'], 'the picture is drawn in the format asked for each time');
$dsBack = dynamicQrStyleCustomization(dynamicQrStyleEncode($dsOut['style']), 'svg');
assertTrue($dsBack['styled'] && $dsBack['problem'] === '', 'the kept style reads back');
foreach (['fg_color', 'bg_color', 'pattern', 'marker_border', 'marker_center', 'frame_style', 'frame_label', 'frame_color'] as $dsKey) {
    assertEquals($dsOut['customization'][$dsKey], $dsBack['customization'][$dsKey], '...to the same drawing setting: ' . $dsKey);
}
assertEquals('svg', $dsBack['customization']['format'], '...in the new picture\'s format');
assertEquals(null, dynamicQrStyleEncode([]), 'no style is kept as nothing (the plain style)');
$dsPlain = dynamicQrStyleFromPostedText('', 'png');
assertTrue($dsPlain['ok'] && $dsPlain['style'] === [], 'an empty style field from the page means the plain style');

// ==============================================================================
// 2. The logo
// ==============================================================================
$dsEmoji = dynamicQrStyleCheck(['logo' => 'emoji:1f600', 'logo_size_pct' => 22], 'png');
assertTrue($dsEmoji['ok'] && $dsEmoji['style']['logo'] === 'emoji:1f600' && $dsEmoji['style']['logo_size_pct'] === 22, 'an emoji centre icon of the site\'s set is kept');
foreach ([
    '/etc/passwd'                       => 'a file path',
    '../../config.php'                  => 'a relative path',
    'https://example.com/logo.png'      => 'a web address',
    'emoji:ffffff'                      => 'an emoji the site does not have',
    'emoji:../../x'                     => 'a malformed emoji',
    'upload'                            => '"upload" without a picture',
] as $dsLogo => $dsWhat) {
    $dsRefused = dynamicQrStyleCheck(['logo' => $dsLogo], 'png');
    assertTrue(!$dsRefused['ok'] && $dsRefused['errorCode'] === 'LOGO_NOT_ALLOWED' && $dsRefused['httpCode'] === 422, 'refused as a logo: ' . $dsWhat);
}
$dsArrayLogo = dynamicQrStyleCheck(['logo' => ['/etc/passwd']], 'png');
assertTrue($dsArrayLogo['ok'] && !isset($dsArrayLogo['style']['logo']), 'a logo sent as a list is ignored (only plain values are read)');
$dsTempBefore = count((array) glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_logo_*'));
$dsUpload = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => dsPngDataUri(64), 'logo_mime' => 'image/png'], 'png');
assertEquals($dsTempBefore, count((array) glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cuercode_logo_*')), 'checking an uploaded logo leaves no temporary copy behind');
assertTrue($dsUpload['ok'] && $dsUpload['style']['logo'] === 'upload' && str_starts_with((string) $dsUpload['style']['logo_data'], 'data:image/png;base64,'), 'an uploaded picture is kept with the code (as the member\'s own picture)');
assertTrue(str_starts_with((string) $dsUpload['customization']['logo'], 'data:image/png;base64,'), '...and drawn from');
$dsUploadAgain = dynamicQrStyleCustomization(dynamicQrStyleEncode($dsUpload['style']), 'png');
assertTrue($dsUploadAgain['styled'] && str_starts_with((string) $dsUploadAgain['customization']['logo'], 'data:image/png;base64,'), '...also when read back for a later picture');
$dsDirect = dynamicQrStyleCheck(['logo' => dsPngDataUri(32)], 'png');
assertTrue($dsDirect['ok'] && $dsDirect['style']['logo'] === 'upload', 'a picture sent as the logo itself (the API allows it) is kept the same way');
// 🧠 #206 (older finding): this used a 4100-pixel picture, which alone needs
//    about 64 MB to make and ran out of memory on PHP 8.4 with GD built in
//    (128 MB). The limit is now 2000 (decision 0068), so 2100 is over it.
$dsHuge = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => dsPngDataUri(2100)], 'png');
assertTrue(!$dsHuge['ok'] && $dsHuge['errorCode'] === 'LOGO_TOO_LARGE', 'a picture over the generator\'s size limit is refused before any place is taken (decision 0068: LOGO_TOO_LARGE, plain words)');
$dsOverDefault = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => dsPngDataUri(2001)], 'png');
assertTrue(!$dsOverDefault['ok'] && $dsOverDefault['errorCode'] === 'LOGO_TOO_LARGE' && str_contains((string) $dsOverDefault['message'], '2001 x 2001 pixels'), 'decision 0068: 2001 pixels is over the default limit of 2000, and the message says how big the picture is');
$dsBadSvg = dynamicQrStyleCheck(['logo' => 'upload', 'logo_data' => 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], 'png');
assertTrue(!$dsBadSvg['ok'] && $dsBadSvg['errorCode'] === 'LOGO_SVG_REJECTED', 'an SVG logo with a script is refused by the generator\'s own check');

// ==============================================================================
// 3. Scannability
// ==============================================================================
$dsLow = dynamicQrStyleCheck(['fg_color' => '#bbbbbb', 'bg_color' => '#ffffff'], 'png');
assertTrue(!$dsLow['ok'] && $dsLow['errorCode'] === 'STYLE_CONTRAST_TOO_LOW' && str_contains($dsLow['message'], 'phones may not be able to read'), 'light grey on white (1.9 to 1): refused in plain words');
$dsMarker = dynamicQrStyleCheck(['fg_color' => '#000000', 'marker_color' => '#f5f5f5', 'bg_color' => '#ffffff'], 'png');
assertTrue(!$dsMarker['ok'] && $dsMarker['errorCode'] === 'STYLE_CONTRAST_TOO_LOW' && str_contains($dsMarker['message'], 'corner markers'), 'corner markers that vanish into the background: refused');
$dsInverted = dynamicQrStyleCheck(['fg_color' => '#ffffff', 'bg_color' => '#1a237e'], 'png');
assertTrue(!$dsInverted['ok'] && $dsInverted['errorCode'] === 'STYLE_NOT_SCANNABLE' && str_contains($dsInverted['message'], 'darker than the background'), 'white on dark blue (light on dark, which one QR reader could not read): refused');
// 🌗 #195 L5: the line was 3 to 1; greys at 3.0, 3.5 and 4.0 to 1 were not
//    read by one of two QR readers at some sizes, so it is 4.5 to 1 now.
$dsAtLine = dynamicQrStyleCheck(['fg_color' => '#767676', 'bg_color' => '#ffffff'], 'png');
assertTrue($dsAtLine['ok'] && qrContrastRatio('#767676', '#ffffff') >= 4.5, 'grey at 4.5 to 1 (#767676 on white: ' . round(qrContrastRatio('#767676', '#ffffff'), 2) . ', decoded by both QR readers at every size measured) is allowed');
$dsBelowLine = dynamicQrStyleCheck(['fg_color' => '#949494', 'bg_color' => '#ffffff'], 'png');
assertTrue(!$dsBelowLine['ok'] && $dsBelowLine['errorCode'] === 'STYLE_CONTRAST_TOO_LOW' && str_contains($dsBelowLine['message'], 'at least 4.5 to 1'), 'grey at 3 to 1 (#949494 on white: ' . round(qrContrastRatio('#949494', '#ffffff'), 2) . ', allowed before #195 and not read by one reader with a frame) is refused, naming the line');
foreach ([
    'a logo over 25% of the width'         => ['logo' => 'emoji:1f600', 'logo_size_pct' => 26],
    'no quiet zone'                        => ['quiet_zone' => false],
] as $dsWhat => $dsUnreadable) {
    $dsNo = dynamicQrStyleCheck($dsUnreadable, 'png');
    assertTrue(!$dsNo['ok'] && $dsNo['errorCode'] === 'STYLE_NOT_SCANNABLE' && $dsNo['httpCode'] === 422, 'measured unreadable, so refused: ' . $dsWhat);
}
foreach ([
    'square modules with circle markers'   => ['marker_border' => 'circle', 'marker_center' => 'diamond'],
    'round modules with square markers'    => ['pattern' => 'round'],
    'round modules with circle markers (#194: drawn solid, as the nearest readable shape)' => ['pattern' => 'round', 'marker_border' => 'circle'],
    'dots with a diamond centre (#194)'    => ['pattern' => 'dot', 'marker_center' => 'diamond'],
    'a logo at 25%'                        => ['logo' => 'emoji:1f600', 'logo_size_pct' => 25],
] as $dsWhat => $dsReadable) {
    assertTrue(dynamicQrStyleCheck($dsReadable, 'png')['ok'], 'measured readable, so allowed: ' . $dsWhat);
}
$dsAccessible = dynamicQrStyleCheck(['preset' => 'accessible', 'fg_color' => '#777777', 'bg_color' => '#888888'], 'png');
assertTrue(!$dsAccessible['ok'] && $dsAccessible['errorCode'] === 'ACCESSIBLE_CONTRAST_TOO_LOW', 'the accessible preset\'s own refusal applies');
$dsAccessibleOk = dynamicQrStyleCheck(['preset' => 'accessible', 'fg_color' => '#000000', 'bg_color' => '#ffffff', 'ecc' => 'L'], 'png');
assertTrue($dsAccessibleOk['ok'] && $dsAccessibleOk['customization']['ecc'] === 'H', '...and its error correction "H"');
$dsBadColour = dynamicQrStyleCheck(['fg_color' => 'red; x'], 'png');
assertTrue(!$dsBadColour['ok'] && $dsBadColour['errorCode'] === 'INVALID_CUSTOMIZATION', 'a colour that is not a colour: the generator\'s own refusal');
$dsLong = dynamicQrStyleCheck(['frame_style' => 'banner-bottom', 'frame_label' => str_repeat('x', CUERCODE_API_MAX_FRAME_LABEL_LEN + 1)], 'png');
assertTrue(!$dsLong['ok'] && $dsLong['errorCode'] === 'FIELD_TOO_LONG', 'frame words over the generator\'s limit are refused');
$dsGenerate = $dsRead('_functions/fn_qr_generate.php');
assertContains("if (!empty(\$customization['logo'])) {", $dsGenerate, 'the shared engine raises the error correction for any logo...');
assertContains("\$customization['ecc'] = 'H';", $dsGenerate, '...to "H" (so a logo never makes a dynamic code unreadable)');

// ==============================================================================
// 4. A kept style that cannot be used
// ==============================================================================
$dsBroken = dynamicQrStyleCustomization('{not json', 'png');
assertTrue(!$dsBroken['styled'] && $dsBroken['problem'] !== '' && $dsBroken['customization']['fg_color'] === '#000000', 'an unreadable kept style: the plain style, with the reason');
$dsStale = dynamicQrStyleCustomization((string) json_encode(['fg_color' => '#eeeeee', 'bg_color' => '#ffffff']), 'png');
assertTrue(!$dsStale['styled'] && str_contains($dsStale['problem'], 'can no longer be used'), 'a kept style that no longer passes the checks: the plain style, with the reason (checked on read as well as on write)');
$dsPathKept = dynamicQrStyleCustomization((string) json_encode(['logo' => '/etc/passwd']), 'png');
assertTrue(!$dsPathKept['styled'] && !isset($dsPathKept['customization']['logo']), 'a file path written into a kept style by hand is never drawn');
assertEquals(null, dynamicQrStyleForExport(str_repeat('x', CUERCODE_DYNAMIC_STYLE_MAX_BYTES + 1)), 'an oversized kept style is never read');

// ==============================================================================
// 5. Source checks
// ==============================================================================
$dsApi = $dsRead('_functions/fn_api_redirects.php');
$dsReserve = substr($dsApi, (int) strpos($dsApi, 'function dynamicQrReserveRow('));
$dsReserve = substr($dsReserve, 0, (int) strpos($dsReserve, "\n}\n"));
assertEquals(1, substr_count($dsReserve, '`styleJSON`'), 'the style is saved with the new row by the one insert used for both kinds (made now, and waiting for its check; #193 L2 joined the two)');
// 🏷️ #210 P4: the copy's tag and the stored short-link address go first (upgrade 0042).
assertContains("VALUES (\" . \$copyTag['mark'] . \$baseMark . \"?, ?, '\" . \$state . \"', ?, ?, 1, ?)", $dsReserve, '...whose state is "pending" or "unlinked"');
$dsMember = $dsRead('_functions/fn_dynamic_qr_member.php');
$dsDraw = substr($dsMember, (int) strpos($dsMember, 'function dynamicQrDrawPictureForOwner('));
$dsDraw = substr($dsDraw, 0, (int) strpos($dsDraw, "\n}\n"));
assertContains('dynamicQrStyleCustomization(dynamicQrStyleTextOf((int) $row[\'redirectID\']), $format)', $dsDraw, 'every later picture (and "Make a new picture") is drawn from the kept style, checked again');
assertFalse(str_contains($dsDraw, "buildCustomizationFromRequest(['format' => \$format])"), '...never the plain style by default');
$dsMark = substr($dsMember, (int) strpos($dsMember, 'function dynamicQrMarkOwnerErased('));
$dsMark = substr($dsMark, 0, (int) strpos($dsMark, "\n}\n"));
assertContains('`styleJSON` = NULL', $dsMark, 'the style (and any uploaded logo) is removed at account deletion');
$dsExport = substr($dsMember, (int) strpos($dsMember, 'function dynamicQrMemberExportCodesEach('));
$dsExport = substr($dsExport, 0, (int) strpos($dsExport, "\n}\n"));
assertContains("\$view['style']", $dsExport, '"Download my data" includes each code\'s style');
$dsAction = substr($dsMember, (int) strpos($dsMember, 'function dynamicQrMemberAction('));
$dsAction = substr($dsAction, 0, (int) strpos($dsAction, "\n}\n"));
$dsStyleAt  = strpos($dsAction, 'dynamicQrStyleFromPostedText(');
$dsCreateAt = strpos($dsAction, 'createDynamicRedirectForOwner($userId, $destination, $options)');
assertTrue($dsStyleAt !== false && $dsCreateAt !== false && $dsStyleAt < $dsCreateAt, 'the page checks the style BEFORE the code is made (a bad style never takes a place)');
$dsGen = $dsRead('_functions/fn_api_generate.php');
$dsDyn = substr($dsGen, (int) strpos($dsGen, 'function handleGenerateDynamic('));
$dsDyn = substr($dsDyn, 0, (int) strpos($dsDyn, "\n}\n"));
assertTrue(strpos($dsDyn, 'dynamicQrStyleCheck(') !== false && strpos($dsDyn, 'dynamicQrStyleCheck(') < strpos($dsDyn, 'createDynamicRedirectForOwner('), 'the API checks the same style the same way, before the code is made');
assertContains("dynamicQrDrawPicture(\$codeRow, \$styleCheck['customization'])", $dsDyn, '...and draws its first picture from it (so every picture matches)');
$dsPage = $dsRead('public_html/index.php');
assertContains('name="style_json"', $dsPage, 'the generator page\'s dynamic form carries the chosen style');
$dsJs = $dsRead('public_html/assets/js/cuercode-generator.js');
assertContains("\$('#qr-dynamic-style').val(JSON.stringify(collectCustomization()))", $dsJs, '...filled from the same settings the preview uses');
$dsSpec = json_decode($dsRead('public_html/api/v1/openapi.json'), true);
foreach (['LOGO_NOT_ALLOWED', 'LOGO_NOT_USABLE', 'STYLE_CONTRAST_TOO_LOW', 'STYLE_NOT_SCANNABLE'] as $dsCode) {
    assertTrue(in_array($dsCode, $dsSpec['components']['schemas']['ErrorResponse']['x-error-codes'], true), 'openapi.json catalogues ' . $dsCode);
}
// 🔢 M7 (#219): decision numbers left the public description, so its words are checked.
assertContains('The chosen style is kept with a dynamic code', (string) $dsSpec['paths']['/generate']['post']['description'], 'openapi.json describes the kept style for dynamic codes');
$dsUpgrade = require CUERCODE_INCLUDES_DIR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0015_dynamic_code_style.php';
assertEquals('0015_dynamic_code_style', $dsUpgrade['key'], 'upgrade 0015 has its key');
assertEquals('add_column:styleJSON', $dsUpgrade['steps'][0]['type'] . ':' . $dsUpgrade['steps'][0]['name'], 'upgrade 0015 adds the style column');
assertEquals(1, count($dsUpgrade['steps']), '...and nothing else');
