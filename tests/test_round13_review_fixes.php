<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-thirteen check findings, fixed (#195)
 * ==============================================================================
 *
 * Path: tests/test_round13_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), one block per finding of the independent
 * check of bbc7866..abe6244 (.claude/plans/launch-round13-review-report.md),
 * for the parts that need no database. The parts that do (deletion, the
 * tidy step, requests at the same moment, a database account that cannot see
 * a table) are proved in tests/integration/round_thirteen_fixes_real_mysql.php.
 *
 *   M1  A kept record of a made picture never holds an uploaded logo's
 *       picture: the word "upload" stands in for it, logos of the site's own
 *       and emoji stay, and upgrade 0019 cleans the records made before.
 *       Changing the style of a saved code made with an uploaded logo, without
 *       sending the logo again, is refused (400 LOGO_NOT_KEPT), not drawn
 *       without it.
 *
 *   M2  Every place a code becomes "failed" (never made) forgets its kept
 *       style; the tidy step and "Download my data" forget older ones; the
 *       download reads each kept style on its own (the database half, with
 *       the memory measured, is in the real-database script).
 *
 *   M3  Choosing PDF gives a real PDF (it was SVG text): colours and round
 *       or dotted modules drawn as shapes, a logo, a frame or a see-through
 *       background as the preview's picture on a PDF page of its size; a
 *       print layout says plainly what it leaves out (and keeps no empty
 *       space for a logo it does not draw); the API answer carries it as a
 *       data address (a binary PDF cannot travel in JSON as it is). The
 *       pictures were also read by two QR readers outside the repository.
 *
 *   L1  A create whose call to Go2My.Link was under way when the member
 *       deleted their account reads the deletion record again and is
 *       switched off at once (proved in the real-database script).
 *
 *   L2  A see-through colour (8 digits, not ending ff) is refused for the
 *       code, its markers, its background and its frame, on every code and
 *       on a dynamic code's kept style; a fully solid one still works.
 *
 *   L3  The hourly picture limit is counted, and the picture recorded, under
 *       the member's lock; the limit is a Global Admin setting (the race
 *       itself is proved with six processes in the real-database script).
 *
 *   L4  Only error 1054 or 1146 means "upgrade not applied, no codes"; a
 *       database account that may not read the table is "could not tell"
 *       (proved with a real restricted account in the real-database script).
 *
 *   L5  A dynamic code's style that measured unreadable is refused: a code
 *       or marker colour under 4.5 to 1 against the background (it was 3),
 *       and round or dotted modules with a logo under 150 pixels.
 *
 *   L6  The tidy step leaves a waiting code waiting when its owner's account
 *       could not be read (it used to settle it "switched off by owner").
 *
 *   I3  POST /generate with type dynamic_url says "dynamic codes are off"
 *       before it judges the style.
 *   I4  The spacing slip in fn_dynamic_qr_monitor.php is gone.
 *
 *   NO DATABASE IS OPENED: the record is caught by a stand-in dbQuery() in a
 *   child process.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#195)
 * @see         web/CueRCode.net/_functions/fn_qr_generate.php - qrOptionsForStorage()
 */

requireLibraryAutoloader();
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
requireFn('fn_api_qrcodes.php');
requireFn('fn_migrations.php');
requireFn('fn_dynamic_qr_style.php');

// ==============================================================================
// 🧰 Helpers
// ==============================================================================

/**
 * 🧪 Run PHP in a child process with the test bootstrap loaded; its output.
 *
 * @param string $r13Snippet PHP code (no opening tag)
 * @return string What the child printed (STDOUT, then STDERR)
 */
function r13RunChild(string $r13Snippet): string
{
    $r13Program = '<?php' . PHP_EOL
        . 'require ' . var_export(CUERCODE_TEST_REPO_ROOT . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
        . $r13Snippet . PHP_EOL;
    $r13File = tempnam(sys_get_temp_dir(), 'cuercode_r13_');
    if ($r13File === false) {
        return 'tempnam failed';
    }
    file_put_contents($r13File, $r13Program);

    $r13Pipes = [];
    $r13Proc  = proc_open([PHP_BINARY, $r13File], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r13Pipes);
    $r13Out   = '';
    if (is_resource($r13Proc)) {
        fclose($r13Pipes[0]);
        $r13Out = (string) stream_get_contents($r13Pipes[1]) . (string) stream_get_contents($r13Pipes[2]);
        fclose($r13Pipes[1]);
        fclose($r13Pipes[2]);
        proc_close($r13Proc);
    }
    @unlink($r13File);
    if (str_contains($r13Out, 'CUERCODE-DEPRECATION:')) {
        assertTrue(false, 'a child process raised a deprecation: ' . substr($r13Out, 0, 300));
    }

    return $r13Out;
}

/** @var string A small real PNG (8 x 8, red) as an uploaded logo's data address. */
$r13LogoImage = imagecreatetruecolor(8, 8);
imagefill($r13LogoImage, 0, 0, imagecolorallocate($r13LogoImage, 200, 20, 20));
ob_start();
imagepng($r13LogoImage);
$r13LogoUri = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());

// ==============================================================================
// M1. A kept record never holds an uploaded logo's picture
// ==============================================================================

assertTrue(function_exists('qrOptionsForStorage'), 'M1: qrOptionsForStorage() exists');
if (function_exists('qrOptionsForStorage')) {
    $r13Stored = qrOptionsForStorage(['fg_color' => '#112233', 'logo' => $r13LogoUri, 'logo_data' => $r13LogoUri, 'logo_mime' => 'image/png', 'logo_size_pct' => 20]);
    assertEquals(['fg_color' => '#112233', 'logo' => 'upload', 'logo_mime' => 'image/png', 'logo_size_pct' => 20], $r13Stored, 'M1: an uploaded logo is kept only as the word "upload" (both copies of its picture go; its type and size stay)');
    assertEquals(['logo' => 5, 'fg_color' => '#000000'], qrOptionsForStorage(['logo' => 5, 'fg_color' => '#000000']), 'M1: a logo of the site\'s own (a number) is kept as it is');
    assertEquals(['logo' => 'emoji:1f600'], qrOptionsForStorage(['logo' => 'emoji:1f600']), 'M1: an emoji logo is kept as it is');
    assertEquals(['logo' => 'upload'], qrOptionsForStorage(['logo' => 'upload', 'logo_data' => $r13LogoUri]), 'M1: a second copy beside the word "upload" goes too');
}

// 💾 The record generateQRCode() really writes (a stand-in dbQuery() catches it).
$r13Record = r13RunChild(
    '$GLOBALS["r13Saved"] = [];' . PHP_EOL
    . <<<'PHP'
function dbQuery(string $sql, string $types = '', array $params = [])
{
    if (str_starts_with($sql, 'INSERT INTO `tblQRCodes`')) {
        $GLOBALS['r13Saved'][] = $params[3];
    }
    return new class {
        public int $insert_id = 7;
        public function get_result()
        {
            return new class {
                public function fetch_assoc(): ?array
                {
                    return ['typeID' => 1];
                }
            };
        }
        public function close(): bool
        {
            return true;
        }
    };
}
requireLibraryAutoloader();
requireFn('fn_api_generate.php');
loadQRGenerationFunctions();
PHP
    . PHP_EOL . '$r13Logo = ' . var_export($r13LogoUri, true) . ';' . PHP_EOL
    . <<<'PHP'
$r13Made = generateQRCode('url', ['url' => 'https://example.com/m1'], ['format' => 'png', 'logo' => $r13Logo, 'logo_data' => $r13Logo, 'logo_mime' => 'image/png', 'save_file' => false]);
echo '@@M1@@' . json_encode(['ok' => $r13Made['success'], 'saved' => $GLOBALS['r13Saved']]) . PHP_EOL;
PHP
);
$r13RecordAt = strrpos($r13Record, '@@M1@@');
$r13Saved    = null;
if ($r13RecordAt !== false) {
    $r13Saved = json_decode(trim(substr($r13Record, $r13RecordAt + 6)), true);
}
assertTrue(is_array($r13Saved) && $r13Saved['ok'] === true && count($r13Saved['saved']) === 1, 'M1: a picture with an uploaded logo is made and recorded once (' . substr($r13Record, 0, 200) . ')');
$r13SavedJson = '';
if (is_array($r13Saved) && isset($r13Saved['saved'][0])) {
    $r13SavedJson = (string) $r13Saved['saved'][0];
}
assertFalse(str_contains($r13SavedJson, 'data:image') || str_contains($r13SavedJson, 'logo_data'), 'M1: the record kept with the picture holds no copy of the uploaded logo\'s picture');
assertContains('"logo":"upload"', $r13SavedJson, 'M1: the record still says an uploaded logo was used');

// ✏️ PATCH of a saved code made with an uploaded logo.
assertTrue(function_exists('qrPatchNeedsLogoAgain'), 'M1: qrPatchNeedsLogoAgain() exists');
if (function_exists('qrPatchNeedsLogoAgain')) {
    assertTrue(qrPatchNeedsLogoAgain(['logo' => 'upload', 'fg_color' => '#333333']), 'M1: restyling a code whose record says "upload", without the logo, needs the logo again (refused, not drawn without it)');
    assertFalse(qrPatchNeedsLogoAgain(['logo' => 'upload', 'logo_data' => $r13LogoUri]), 'M1: with the logo sent again it is drawn');
    assertFalse(qrPatchNeedsLogoAgain(['logo' => '', 'fg_color' => '#333333']) || qrPatchNeedsLogoAgain(['logo' => 5]), 'M1: no logo, or another logo, is fine');
}
$r13PatchSource = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_qrcodes.php');
$r13PatchBody   = substr($r13PatchSource, (int) strpos($r13PatchSource, 'function handlePatchQRCode('));
assertTrue(strpos($r13PatchBody, 'qrPatchNeedsLogoAgain($mergedRaw)') !== false && strpos($r13PatchBody, 'qrPatchNeedsLogoAgain($mergedRaw)') < strpos($r13PatchBody, 'buildCustomizationFromRequest($mergedRaw)'), 'M1: PATCH /qrcodes/{uuid} asks before the new customisation is built');
assertContains("'LOGO_NOT_KEPT'", $r13PatchBody, 'M1: and refuses with 400 LOGO_NOT_KEPT');
assertContains('json_encode(qrOptionsForStorage($customization)', $r13PatchBody, 'M1: a PATCH keeps the new choices without the logo\'s picture');

// 🧱 Upgrade 0019: valid, and only touches records still holding an upload.
$r13UpgradeFile = CUERCODE_SITE_ROOT . '_includes' . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . '0019_forget_uploaded_logo_pictures.php';
$r13Upgrade     = ['steps' => [['table' => '', 'sql' => ''], ['table' => '', 'sql' => '']]];
if (is_file($r13UpgradeFile)) {
    $r13Upgrade = require $r13UpgradeFile;
}
assertTrue(is_file($r13UpgradeFile), 'M1: upgrade 0019 exists');
assertEquals([], migrationValidateDefinition($r13Upgrade, '0019_forget_uploaded_logo_pictures'), 'M1: upgrade 0019 passes the upgrade runner\'s own checks');
assertTrue(count($r13Upgrade['steps']) === 2 && $r13Upgrade['steps'][0]['table'] === 'tblQRCodes' && $r13Upgrade['steps'][1]['table'] === 'tblQRCodes', 'M1: upgrade 0019 has two steps, both on the picture records');
assertContains("LIKE 'data:%'", $r13Upgrade['steps'][0]['sql'], 'M1: step 1 only matches a logo that is a picture');
assertContains("JSON_CONTAINS_PATH(`qrOptions`, 'one', '$.logo_data') = 1", $r13Upgrade['steps'][1]['sql'], 'M1: step 2 only matches a record with a second copy');

// ==============================================================================
// M2. A code that was never made keeps no style
// ==============================================================================
$r13Redirects = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');
$r13Save      = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrSaveCreateState('), 2000);
assertContains("if (\$changed && \$state === 'failed') {", $r13Save, 'M2: saving a create as "failed" ...');
assertContains('dynamicQrForgetStyleOfFailedCode($redirectId);', $r13Save, 'M2: ... forgets that code\'s style');
$r13Tidy = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrTidyPendingRows('), 4000);
assertContains('dynamicQrForgetStylesOfFailedCodes();', $r13Tidy, 'M2: the every-minute tidy step forgets older ones');
$r13LinkChecks = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php');
assertEquals(2, substr_count($r13LinkChecks, "dynamicQrForgetStyleOfFailedCode((int) \$row['redirectID']);"), 'M2: both places the link-check queue marks a waiting code "not made" forget its style');
assertEquals(substr_count($r13LinkChecks, "SET `syncState` = 'failed'"), substr_count($r13LinkChecks, "dynamicQrForgetStyleOfFailedCode((int) \$row['redirectID']);"), 'M2: ... and there is no other');
$r13Member = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_member.php');
$r13Export = substr($r13Member, (int) strpos($r13Member, 'function dynamicQrMemberExportCodes('), 6000);
assertTrue(!str_contains($r13Export, "'`styleJSON`'") && str_contains($r13Export, 'dynamicQrStyleTextOf((int) $row[\'redirectID\'])'), 'M2: "Download my data" reads each kept style on its own, never all at once');
assertContains('dynamicQrForgetStylesOfFailedCodes(null, $userId, PHP_INT_MAX);', $r13Export, 'M2: ... after forgetting the member\'s never-made codes\' styles');

// ==============================================================================
// M3. Choosing PDF gives a real PDF that looks like the preview
// ==============================================================================

/**
 * 📄 The PDF bytes inside a generate answer's data address ('' when it is not one).
 *
 * @param array<string, mixed> $r13Result
 * @return string
 */
function r13PdfBytes(array $r13Result): string
{
    $r13Prefix = 'data:application/pdf;base64,';
    if (!isset($r13Result['data']) || !is_string($r13Result['data']) || !str_starts_with($r13Result['data'], $r13Prefix)) {
        return '';
    }
    return (string) base64_decode(substr($r13Result['data'], strlen($r13Prefix)), true);
}

assertEquals('fpdf', mapOutputFormat('pdf')['outputType'], 'M3: PDF names the library\'s PDF writer (it was empty, so the library wrote SVG)');
$r13PdfCases = [
    'plain'       => [[], false],
    'colours'     => [['fg_color' => '#1a1a6e', 'bg_color' => '#fff8e0', 'marker_color' => '#8b0000'], false],
    'round'       => [['pattern' => 'round'], false],
    'dot markers' => [['pattern' => 'dot', 'marker_border' => 'round', 'marker_center' => 'circle'], false],
    'logo'        => [['logo' => $r13LogoUri, 'logo_size_pct' => 20], true],
    'frame'       => [['frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME'], true],
    'see-through' => [['transparent' => true], true],
];
foreach ($r13PdfCases as $r13Label => $r13Case) {
    $r13Custom = buildCustomizationFromRequest(array_merge(['format' => 'pdf', 'size' => 400], $r13Case[0]));
    $r13Custom['save_file'] = false;
    $r13Made = generateQRCode('url', ['url' => 'https://example.com/m3'], $r13Custom);
    $r13Pdf  = r13PdfBytes($r13Made);
    assertTrue($r13Made['success'] === true && $r13Made['mimeType'] === 'application/pdf' && str_starts_with($r13Pdf, '%PDF-') && str_contains($r13Pdf, '%%EOF') && !str_contains($r13Pdf, '<svg'), 'M3 (' . $r13Label . '): a real PDF document, as a data address');
    assertEquals($r13Case[1], str_contains($r13Pdf, '/Subtype /Image'), 'M3 (' . $r13Label . '): ' . ($r13Case[1] ? 'the preview\'s picture is placed on the page (a logo, frame or see-through background)' : 'drawn as shapes (sharp at any print size)'));
    assertEquals($r13Case[1], qrPdfNeedsPicture($r13Custom), 'M3 (' . $r13Label . '): qrPdfNeedsPicture() agrees');
}
// 📐 The page is the picture's size, so nothing is cropped or squashed.
$r13Framed = buildCustomizationFromRequest(['format' => 'pdf', 'size' => 400, 'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME']);
$r13Framed['save_file'] = false;
$r13FramedPng = $r13Framed;
$r13FramedPng['format'] = 'png';
$r13PngMade = generateQRCode('url', ['url' => 'https://example.com/m3'], $r13FramedPng);
$r13PngSize = getimagesizefromstring((string) base64_decode(substr((string) $r13PngMade['data'], strlen('data:image/png;base64,'))));
$r13FramedPdf = r13PdfBytes(generateQRCode('url', ['url' => 'https://example.com/m3'], $r13Framed));
$r13Media = [];
preg_match('#/MediaBox \[0 0 ([0-9.]+) ([0-9.]+)\]#', $r13FramedPdf, $r13Media);
assertTrue(isset($r13Media[2]) && (int) round((float) $r13Media[1]) === $r13PngSize[0] && (int) round((float) $r13Media[2]) === $r13PngSize[1], 'M3: a framed PDF\'s page is exactly the size of the framed PNG (' . json_encode([$r13Media[1] ?? null, $r13Media[2] ?? null, $r13PngSize[0], $r13PngSize[1]]) . ')');
// 🔳 Round modules are drawn round in the PDF too (CueRCode's PDF writer).
assertEquals('CueRCodeQRFpdf', buildQROptions(['format' => 'pdf', 'pattern' => 'round', 'payload' => 'x'])->outputInterface, 'M3: round modules in a PDF use CueRCode\'s writer, which draws them round');
assertTrue(qrFinderShapesNeeded('round', 'square', 'square', 'pdf') && !qrFinderShapesNeeded('square', 'square', 'square', 'pdf'), 'M3: ... with square markers too; square modules keep the library\'s writer');
// ♿ Print layouts: plain squares, said plainly, no empty space for a logo.
foreach (['accessible_caption', 'tactile', 'avery_5160', 'avery_l7160'] as $r13Layout) {
    $r13Custom = buildCustomizationFromRequest(['format' => 'pdf', 'pdf_layout' => $r13Layout, 'logo' => $r13LogoUri, 'frame_style' => 'banner-bottom', 'pattern' => 'round']);
    $r13Custom['save_file'] = false;
    $r13Made = generateQRCode('url', ['url' => 'https://example.com/m3/' . $r13Layout], $r13Custom);
    assertTrue(str_starts_with(r13PdfBytes($r13Made), '%PDF-') && $r13Made['notes'] === [CUERCODE_QR_PRINT_LAYOUT_NOTE], 'M3 (' . $r13Layout . '): a real PDF, and the answer says plainly that the logo, frame and round modules are left out');
    $r13Plain = generateQRCode('url', ['url' => 'https://example.com/m3/' . $r13Layout], ['format' => 'pdf', 'pdf_layout' => $r13Layout, 'save_file' => false]);
    assertEquals([], $r13Plain['notes'], 'M3 (' . $r13Layout . '): nothing to say when nothing was left out');
}
$r13Stripped = qrPrintLayoutCustomization(['logo' => 5, 'logo_size_pct' => 20, 'frame_style' => 'rounded', 'pattern' => 'dot', 'fg_color' => '#123456', 'ecc' => 'Q']);
assertTrue($r13Stripped['leftOut'] === true && $r13Stripped['customization'] === ['fg_color' => '#123456', 'ecc' => 'Q'], 'M3: a print layout keeps the dark colour and error correction, and nothing it cannot draw (so no space is kept for a logo)');
assertContains('left out', CUERCODE_QR_PRINT_LAYOUT_NOTE, 'M3: the note says plainly what is left out');
// 🗣️ The API and the page say it too.
$r13Generate = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
assertEquals(4, substr_count($r13Generate, "\$responseData['notes'] = \$result['notes'];"), 'M3: POST /generate (ordinary and dynamic codes) answers the notes, since #212 L4 so does POST /preview, and since #225 POST /barcode (why nothing was kept)');
$r13Index = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'index.php');
assertContains("echo htmlspecialchars(CUERCODE_QR_PRINT_LAYOUT_NOTE, ENT_QUOTES, 'UTF-8');", $r13Index, 'M3: the generator page says it next to the PDF print layout choice');
$r13Js = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'cuercode-generator.js');
assertContains('response.data.notes.forEach(function (note) {', $r13Js, 'M3: and shows the answer\'s notes after a download');
$r13PatchRender = substr($r13PatchSource, (int) strpos($r13PatchSource, 'function regenerateQrOutputForPatch('), 9000);
assertContains('qrPdfFromPicture($qrOutput, $pdfPageScale)', $r13PatchRender, 'M3: PATCH /qrcodes/{uuid} draws a real PDF the same way');

// ==============================================================================
// L1. A create finished after its owner deleted the account is switched off
// ==============================================================================
$r13Redirects = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');
$r13Create    = substr($r13Redirects, (int) strpos($r13Redirects, 'function createDynamicRedirectForOwner('), 11000);
$r13MadeAt    = strpos($r13Create, '$made = dynamicQrCreateOnGo2MyLink(');
$r13LateAt    = strpos($r13Create, "dynamicQrErasureStateOf((int) \$row['redirectID']) === 'due'");
$r13OkAt      = strpos($r13Create, "'Dynamic QR code created successfully.'");
assertTrue($r13MadeAt !== false && $r13LateAt !== false && $r13OkAt !== false && $r13MadeAt < $r13LateAt && $r13LateAt < $r13OkAt, 'L1: when Go2My.Link has answered, the create reads the deletion record again before it says "made" (the real-database script proves the switch-off)');
assertContains('dynamicQrSwitchOffAfterLateErasure($ownerUserId, $options);', $r13Create, 'L1: a code due to be switched off is switched off at once');

// ==============================================================================
// L2. See-through colours are refused
// ==============================================================================
foreach (['fg_color', 'bg_color', 'marker_color', 'frame_color'] as $r13ColourKey) {
    $r13Problem = validateCustomization([$r13ColourKey => '#00000000']);
    assertTrue(is_string($r13Problem) && str_contains($r13Problem, 'See-through colours can make the code invisible'), 'L2: a see-through ' . $r13ColourKey . ' (#00000000) is refused in plain words');
    assertEquals(null, validateCustomization([$r13ColourKey => '#000000ff']), 'L2: a fully solid 8-digit ' . $r13ColourKey . ' (#000000ff) is still accepted');
}
assertEquals(null, validateCustomization(['fg_color' => '#1a1a6e', 'bg_color' => '#fff']), 'L2: ordinary 6- and 3-digit colours are unchanged');
$r13SeeThroughStyle = dynamicQrStyleCheck(['fg_color' => '#00000010'], 'svg');
assertTrue($r13SeeThroughStyle['ok'] === false && $r13SeeThroughStyle['errorCode'] === 'INVALID_CUSTOMIZATION', 'L2: a dynamic code\'s style with a see-through code colour is refused before any place is taken');

// ==============================================================================
// L3. The hourly picture limit is counted under the lock, and an admin sets it
// ==============================================================================
$r13Draw     = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrDrawPicture('), 3500);
$r13LockAt   = strpos($r13Draw, 'acquireDynamicCodeLimitLock($ownerId)');
$r13CountAt  = strpos($r13Draw, 'dynamicQrPicturesDrawnLastHour($ownerId)');
$r13LogAt    = strpos($r13Draw, "logActivity('dynamic_code_picture'");
$r13FreeAt   = strpos($r13Draw, 'releaseDynamicCodeLimitLock($ownerId)');
assertTrue($r13LockAt !== false && $r13CountAt !== false && $r13LogAt !== false && $r13FreeAt !== false && $r13LockAt < $r13CountAt && $r13CountAt < $r13LogAt && $r13LogAt < $r13FreeAt, 'L3: the lock is taken, then the pictures of the last hour are counted, then this one is recorded, then the lock is let go');
$r13ForOwner = substr($r13Member, (int) strpos($r13Member, 'function dynamicQrDrawPictureForOwner('), 6000);
assertFalse(str_contains(substr($r13ForOwner, 0, (int) strpos($r13ForOwner, 'dynamicQrDrawPicture($row')), 'dynamicQrPicturesDrawnLastHour('), 'L3: nothing is counted before the lock any more');
requireFn('fn_admin_settings.php');
$r13Fields = adminSettingsFieldsForSection('dynamic');
assertTrue(isset($r13Fields['dynamic_code_pictures_per_hour']) && $r13Fields['dynamic_code_pictures_per_hour']['default'] === 30 && $r13Fields['dynamic_code_pictures_per_hour']['min'] === 1 && $r13Fields['dynamic_code_pictures_per_hour']['max'] === 1000 && $r13Fields['dynamic_code_pictures_per_hour']['section'] === 'dynamic', 'L3: a Global Admin sets the hourly picture limit (1 to 1000, 30 until saved)');

// ==============================================================================
// L4. "Missing" only from the database's own error number
// ==============================================================================
assertTrue(dynamicQrErrorMeansMissing(new \mysqli_sql_exception('Unknown column', 1054)) && dynamicQrErrorMeansMissing(new \mysqli_sql_exception('No such table', 1146)), 'L4: error 1054 (no such column) or 1146 (no such table) means the upgrade is not applied');
assertFalse(dynamicQrErrorMeansMissing(new \mysqli_sql_exception('SELECT command denied', 1142)) || dynamicQrErrorMeansMissing(new \mysqli_sql_exception('Server has gone away', 2006)) || dynamicQrErrorMeansMissing(new \RuntimeException('x', 1146)), 'L4: a missing permission, a lost connection or any other failure is "could not tell", never "no codes"');
$r13Count = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrCountHeldCodes('), 2500);
assertTrue(str_contains($r13Count, 'dynamicQrErrorMeansMissing($e)') && !str_contains($r13Count, 'INFORMATION_SCHEMA'), 'L4: the count of codes decides "missing" from the error, never from the dictionary of columns (which hides a table the account may not read)');

// ==============================================================================
// L5. The dynamic-code styles measured unreadable are refused
// ==============================================================================
$r13GreyBanner = dynamicQrStyleCheck(['fg_color' => '#949494', 'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME', 'frame_color' => '#000000'], 'png');
assertTrue($r13GreyBanner['ok'] === false && $r13GreyBanner['errorCode'] === 'STYLE_CONTRAST_TOO_LOW', 'L5: grey at 3 to 1 with a black banner (not read by one reader) is refused');
$r13SmallRound = dynamicQrStyleCheck(['pattern' => 'round', 'size' => 100, 'logo' => 'upload', 'logo_data' => $r13LogoUri, 'logo_size_pct' => 25], 'png');
assertTrue($r13SmallRound['ok'] === false && $r13SmallRound['errorCode'] === 'STYLE_NOT_SCANNABLE' && str_contains($r13SmallRound['message'], 'at least 150 pixels'), 'L5: round modules with a logo at 100 pixels (not read by one reader) are refused in plain words');
foreach ([['pattern' => 'dot', 'size' => 150, 'logo' => 'upload', 'logo_data' => $r13LogoUri, 'logo_size_pct' => 25], ['pattern' => 'round', 'size' => 100], ['pattern' => 'square', 'size' => 100, 'logo' => 'upload', 'logo_data' => $r13LogoUri, 'logo_size_pct' => 25], ['fg_color' => '#767676', 'frame_style' => 'banner-bottom', 'frame_label' => 'SCAN ME', 'frame_color' => '#000000']] as $r13Readable) {
    assertTrue(dynamicQrStyleCheck($r13Readable, 'png')['ok'] === true, 'L5: still allowed (read by both readers): ' . json_encode(array_diff_key($r13Readable, ['logo_data' => 1])));
}

// ==============================================================================
// L6. The tidy step never switches a code off after a failed account read
// ==============================================================================
$r13TidyBody = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrTidyPendingRows('), 9000);
// 🧩 #209: the account is read in dynamicQrSettleTargetFor(), whose "wait" word the tidy step notes.
$r13TargetBody = substr($r13Redirects, (int) strpos($r13Redirects, 'function dynamicQrSettleTargetFor('), 3000);
assertTrue(str_contains($r13TargetBody, "if (!\$account['readable']) {") && str_contains($r13TargetBody, "\$answer['wait'] = 'account_unreadable';") && str_contains($r13TidyBody, "dynamicQrNoteSyncError(\$redirectId, \$target['wait']);") && !str_contains($r13TidyBody . $r13TargetBody, '!dynamicQrOwnerMayActNow($ownerId)'), 'L6: an account that could not be read leaves the code waiting (noted "account_unreadable"), never settled switched off (the real-database script proves it with an account that cannot read tblUsers)');

// ==============================================================================
// I3, I4
// ==============================================================================
$r13GenerateDyn = substr($r13Generate, (int) strpos($r13Generate, 'function handleGenerateDynamic('));
$r13GenerateDyn = substr($r13GenerateDyn, 0, (int) strpos($r13GenerateDyn, "\n}\n"));
$r13OffAt   = strpos($r13GenerateDyn, '!dynamicQrMasterSwitchOn()');
$r13StyleAt = strpos($r13GenerateDyn, 'dynamicQrStyleCheck(');
assertTrue($r13OffAt !== false && $r13StyleAt !== false && $r13OffAt < $r13StyleAt, 'I3: "dynamic codes are not available" (503) is answered before any style problem');
$r13Monitor = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_dynamic_qr_monitor.php');
assertFalse(str_contains($r13Monitor, '$intro =['), 'I4: no "=[" spacing slip in the monitoring email\'s code');

// ==============================================================================
// 📱 The PDF print layout choice fits a 320-pixel phone screen
// ==============================================================================
$r13LayoutSelect = '';
if (preg_match('#<select class="form-select" id="opt-pdf-layout"[^>]*>(.*?)</select>#s', $r13Index, $r13LayoutMatch) === 1) {
    $r13LayoutSelect = $r13LayoutMatch[1];
}
preg_match_all('#<option value="([a-z0-9_]+)"[^>]*>([^<]*)</option>#', $r13LayoutSelect, $r13LayoutOptions, PREG_SET_ORDER);
assertEquals(['standard', 'accessible_caption', 'tactile', 'avery_5160', 'avery_l7160'], array_column($r13LayoutOptions, 1), 'the five PDF print layouts are offered');
foreach ($r13LayoutOptions as $r13LayoutOption) {
    // 📏 Measured in WebKit and Edge at 320 px: 212 px of room in the box;
    //    the widest of these 23 characters takes 177 px (the old ones, up to
    //    63 characters, took 457 px and ran past the box's edge).
    assertTrue(mb_strlen(html_entity_decode($r13LayoutOption[2])) <= 24, 'the "' . $r13LayoutOption[2] . '" choice is short enough to fit the box on a 320-pixel screen');
}
assertContains('id="pdf-layout-help"', $r13Index, 'what each layout holds is listed under the box');

// ==============================================================================
// 🎨 Every dark module takes the chosen colour (seen while checking M3)
// ==============================================================================
$r13Red = generateQRCode('url', ['url' => 'https://example.com/red'], ['format' => 'png', 'size' => 300, 'fg_color' => '#cc0000', 'bg_color' => '#ffffff', 'save_file' => false]);
$r13RedImage = imagecreatefromstring((string) base64_decode(substr((string) $r13Red['data'], strlen('data:image/png;base64,'))));
$r13Black = 0;
if ($r13RedImage !== false) {
    for ($r13Y = 0; $r13Y < imagesy($r13RedImage); $r13Y++) {
        for ($r13X = 0; $r13X < imagesx($r13RedImage); $r13X++) {
            $r13Rgb = imagecolorsforindex($r13RedImage, imagecolorat($r13RedImage, $r13X, $r13Y));
            if ($r13Rgb['red'] < 60 && $r13Rgb['green'] < 60 && $r13Rgb['blue'] < 60) {
                $r13Black++;
            }
        }
    }
}
assertTrue($r13RedImage !== false && $r13Black === 0, 'a red code has no black pixel: the fixed dark module beside the bottom-left marker is red too (' . $r13Black . ' black pixels)');
