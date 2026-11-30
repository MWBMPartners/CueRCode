<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-fifteen check findings (#197)
 * ==============================================================================
 *
 * Path: tests/test_round15_review_fixes.php
 *
 * WHAT THIS PROVES (plain English), each part shown failing on the code
 * before its fix:
 *   M1  Large PDFs stay inside a 128 MB PHP memory limit: a 4,000-pixel PDF
 *       with a big logo, a frame, a see-through background and round
 *       modules is made in a separate PHP with memory_limit=128M. Its
 *       picture is drawn at most 2,000 pixels wide and enlarged on the page;
 *       round modules no longer use a canvas ten times wider when that would
 *       be huge (about 1 GB at 1,500 pixels before); FPDF gets the picture
 *       from memory, so no temporary file exists; and a temporary logo file
 *       is deleted even when PHP stops part-way (a fatal error).
 *   L1  GET /formats and openapi.json say what a PDF can really show.
 *   L2  The website's no-JavaScript form goes through the same checks as
 *       POST /generate (qrPrepareCustomization()), with every option mapped.
 *   PATCH /qrcodes/{uuid} records only the PDF layout it really drew, and
 *       says so.
 * The data download (M2) needs a database: tests/integration/
 * round_thirteen_fixes_real_mysql.php, section "#197 M2".
 *
 * Where GD's own memory is not counted by PHP (a GD built outside PHP, as
 * Homebrew's), the 128 MB runs still check everything PHP counts; GD built
 * into PHP ("bundled", as the official Docker images) counts all of it.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#197)
 * @see         .claude/plans/launch-round15-review-report.md
 */

requireLibraryAutoloader();
foreach (['fn_validation.php', 'fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_accessible_pdf.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_qr_finder_shapes.php', 'fn_qr_generate.php', 'fn_api_generate.php', 'fn_api_types.php', 'fn_api_qrcodes.php'] as $r15File) {
    requireFn($r15File);
}

$r15Ds        = DIRECTORY_SEPARATOR;
$r15Functions = CUERCODE_FUNCTIONS_DIR;
$r15Scratch   = sys_get_temp_dir() . $r15Ds . 'cuercode_r15_' . bin2hex(random_bytes(6));
mkdir($r15Scratch, 0700, true);

/**
 * 🧹 Remove a folder this test made, and everything in it.
 *
 * @param string $r15Dir
 * @return void
 */
function r15RemoveDir(string $r15Dir): void
{
    if (!is_dir($r15Dir)) {
        return;
    }
    foreach ((array) scandir($r15Dir) as $r15Entry) {
        if ($r15Entry === '.' || $r15Entry === '..') {
            continue;
        }
        $r15Path = $r15Dir . DIRECTORY_SEPARATOR . $r15Entry;
        if (is_dir($r15Path)) {
            r15RemoveDir($r15Path);
        } else {
            @unlink($r15Path);
        }
    }
    @rmdir($r15Dir);
}

/**
 * ▶️ Run a PHP snippet in a separate PHP with the given memory limit and
 *    temporary folder; the snippet starts with the test bootstrap and the
 *    QR generation functions loaded. Prints its answer after @@RESULT@@.
 *
 * @param string $r15Code   PHP code (no opening tag)
 * @param string $r15Memory memory_limit, for example '128M'
 * @param string $r15TmpDir The child's temporary folder (TMPDIR)
 * @return array{exit: int, result: mixed, out: string}
 */
function r15Child(string $r15Code, string $r15Memory, string $r15TmpDir): array
{
    $r15Root   = dirname(__DIR__);
    $r15Script = $r15TmpDir . DIRECTORY_SEPARATOR . 'child_' . bin2hex(random_bytes(4)) . '.php';
    $r15Boot   = '<?php' . PHP_EOL
        . 'require ' . var_export($r15Root . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php', true) . ';' . PHP_EOL
        . 'requireLibraryAutoloader();' . PHP_EOL
        . "foreach (['fn_validation.php', 'fn_qr_payloads.php', 'fn_qr_options.php', 'fn_qr_accessible_pdf.php', 'fn_qr_logo.php', 'fn_qr_frames.php', 'fn_qr_finder_shapes.php', 'fn_qr_generate.php', 'fn_api_generate.php'] as \$f) { requireFn(\$f); }" . PHP_EOL
        . 'unlink(__FILE__);' . PHP_EOL;
    file_put_contents($r15Script, $r15Boot . $r15Code);
    $r15Env           = getenv();
    $r15Env['TMPDIR'] = $r15TmpDir;
    $r15Pipes         = [];
    $r15Proc          = proc_open([PHP_BINARY, '-d', 'memory_limit=' . $r15Memory, '-d', 'display_errors=stderr', $r15Script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r15Pipes, $r15Root, $r15Env);
    fclose($r15Pipes[0]);
    $r15Out = (string) stream_get_contents($r15Pipes[1]);
    $r15Err = (string) stream_get_contents($r15Pipes[2]);
    fclose($r15Pipes[1]);
    fclose($r15Pipes[2]);
    $r15Exit = proc_close($r15Proc);
    @unlink($r15Script);
    $r15Result = null;
    $r15At     = strrpos($r15Out, '@@RESULT@@');
    if ($r15At !== false) {
        $r15Result = json_decode(trim(substr($r15Out, $r15At + strlen('@@RESULT@@'))), true);
    }

    return ['exit' => $r15Exit, 'result' => $r15Result, 'out' => trim(substr($r15Out . ' ' . $r15Err, -400))];
}

/**
 * 📂 The files in a folder (names only), without this test's own scripts.
 *
 * @param string $r15Dir
 * @return array<int, string>
 */
function r15FilesIn(string $r15Dir): array
{
    $r15Names = [];
    foreach ((array) scandir($r15Dir) as $r15Entry) {
        if ($r15Entry !== '.' && $r15Entry !== '..' && !str_starts_with((string) $r15Entry, 'child_') && !str_starts_with((string) $r15Entry, 'logo_')) {
            $r15Names[] = (string) $r15Entry;
        }
    }

    return $r15Names;
}

// ==============================================================================
// M1. The PDF picture size, the round-module canvas, no temporary files
// ==============================================================================

assertEquals(['size' => 800, 'pageScale' => 1.0], qrPdfPicturePlan([]), 'M1: no size asked: the picture is drawn at the usual 800 pixels, page scale 1');
assertEquals(['size' => 2000, 'pageScale' => 1.0], qrPdfPicturePlan(['size' => 2000]), 'M1: up to 2,000 pixels the picture is drawn at the size asked for');
assertEquals(['size' => 2000, 'pageScale' => 2.0], qrPdfPicturePlan(['size' => 4000]), 'M1: 4,000 pixels asked: drawn at 2,000 and enlarged twice on the page');

assertTrue(qrCircleUpscaleFits(20, 200), 'M1: at a scale of 20 or more the library does not enlarge, so nothing to limit');
assertTrue(qrCircleUpscaleFits(5, 29), 'M1: a small code may still use the smoother ten-times canvas (about 1,900 pixels)');
assertFalse(qrCircleUpscaleFits(18, 89), 'M1: a 1,500-pixel code with a long address does not (it needed about 1 GB)');
$r15LongPayload = 'https://example.com/m1/' . str_repeat('a', 400);
$r15Round       = buildQROptions(['format' => 'png', 'pattern' => 'round', 'size' => 1500, 'payload' => $r15LongPayload]);
assertFalse($r15Round->gdImageUseUpscale, 'M1: buildQROptions() switches the ten-times canvas off for a 1,500-pixel round code with a long address');
$r15Small = buildQROptions(['format' => 'png', 'pattern' => 'round', 'size' => 200, 'payload' => 'https://e.com']);
assertTrue($r15Small->gdImageUseUpscale, 'M1: ...and keeps it for a small round code');

$r15PdfFn = substr((string) file_get_contents($r15Functions . 'fn_qr_generate.php'), (int) strpos((string) file_get_contents($r15Functions . 'fn_qr_generate.php'), 'function qrPdfFromPicture('), 2500);
assertFalse(str_contains($r15PdfFn, 'tempnam(') || str_contains($r15PdfFn, 'file_put_contents('), 'M1: qrPdfFromPicture() writes no temporary file (FPDF reads the picture from memory)');

// 📄 A picture on a PDF page, in a child with its own empty temporary folder.
$r15PdfTmp = $r15Scratch . $r15Ds . 'pdf';
mkdir($r15PdfTmp, 0700);
$r15PdfRun = r15Child(
    '$im = imagecreatetruecolor(300, 200); imagesavealpha($im, true); imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127)); ob_start(); imagepng($im); $png = (string) ob_get_clean();'
    . '$pdf = qrPdfFromPicture($png, 2.0); preg_match("#/MediaBox \\[0 0 ([0-9.]+) ([0-9.]+)\\]#", $pdf, $m);'
    . 'echo "@@RESULT@@" . json_encode(["pdf" => str_starts_with($pdf, "%PDF-") && str_contains($pdf, "/SMask"), "w" => $m[1] ?? null, "h" => $m[2] ?? null]);',
    '128M',
    $r15PdfTmp
);
assertTrue(is_array($r15PdfRun['result']) && $r15PdfRun['result']['pdf'] === true, 'M1: a see-through PNG becomes a real PDF with its see-through layer (' . $r15PdfRun['out'] . ')');
assertEquals(['600.00', '400.00'], [$r15PdfRun['result']['w'] ?? null, $r15PdfRun['result']['h'] ?? null], 'M1: page scale 2: a 300 x 200 picture fills a 600 x 400 point page');
assertEquals([], r15FilesIn($r15PdfTmp), 'M1: no temporary file is left in the temporary folder');

// 💥 A temporary logo file is deleted even when PHP stops with a fatal error.
$r15CrashTmp = $r15Scratch . $r15Ds . 'crash';
mkdir($r15CrashTmp, 0700);
$r15CrashRun = r15Child(
    '$im = imagecreatetruecolor(64, 64); ob_start(); imagepng($im); $png = (string) ob_get_clean();'
    . '$path = getLogoPath("data:image/png;base64," . base64_encode($png));'
    . 'fwrite(STDERR, "logo file: " . (is_string($path) && is_file($path) ? "made" : "missing") . PHP_EOL);'
    . '$grow = []; while (true) { $grow[] = str_repeat("x", 1048576); }',
    '24M',
    $r15CrashTmp
);
assertContains('logo file: made', $r15CrashRun['out'], 'M1 set-up: the child really made a temporary logo file');
assertContains('Allowed memory size', $r15CrashRun['out'], 'M1 set-up: ...and then stopped with "out of memory"');
assertEquals([], r15FilesIn($r15CrashTmp), 'M1: after the fatal error no temporary logo file is left (deleted at shutdown)');

// 🧠 128 MB: a 4,000-pixel PDF with everything that needs a picture.
$r15LogoFile = $r15Scratch . $r15Ds . 'logo_3000.txt';
$r15LogoRun  = r15Child(
    '$side = 3000; $im = imagecreatetruecolor($side, $side); imagesavealpha($im, true); imagealphablending($im, false);'
    . 'imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127)); imagefilledellipse($im, 1500, 1500, 2990, 2990, imagecolorallocatealpha($im, 200, 30, 60, 0));'
    . 'mt_srand(7); for ($i = 0; $i < 40000; $i++) { imagesetpixel($im, mt_rand(0, $side - 1), mt_rand(0, $side - 1), imagecolorallocatealpha($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 60))); }'
    . 'ob_start(); imagepng($im, null, 9); file_put_contents(' . var_export($r15LogoFile, true) . ', "data:image/png;base64," . base64_encode((string) ob_get_clean())); echo "@@RESULT@@true";',
    '-1',
    $r15Scratch
);
assertTrue(is_file($r15LogoFile) && filesize($r15LogoFile) > 100000, 'M1 set-up: a 3,000 x 3,000 logo for the memory test (' . $r15LogoRun['out'] . ')');

$r15BigTmp = $r15Scratch . $r15Ds . 'big';
mkdir($r15BigTmp, 0700);
$r15BigRun = r15Child(
    '$logo = (string) file_get_contents(' . var_export($r15LogoFile, true) . ');'
    . '$c = buildCustomizationFromRequest(["format" => "pdf", "size" => 4000, "logo" => $logo, "logo_size_pct" => 20, "frame_style" => "banner-bottom", "frame_label" => "SCAN ME", "transparent" => true, "pattern" => "round"]);'
    . '$c["save_file"] = false; unset($logo);'
    . '$r = generateQRCode("url", ["url" => ' . var_export($r15LongPayload, true) . '], $c);'
    . '$pdf = base64_decode(substr((string) ($r["data"] ?? ""), (int) strpos((string) ($r["data"] ?? ""), ",") + 1));'
    . 'preg_match("#/MediaBox \\[0 0 ([0-9.]+) ([0-9.]+)\\]#", $pdf, $m);'
    . 'echo "@@RESULT@@" . json_encode(["ok" => $r["success"] ?? false, "error" => $r["error"] ?? null, "pdf" => str_starts_with($pdf, "%PDF-"), "image" => str_contains($pdf, "/Subtype /Image"), "w" => (float) ($m[1] ?? 0), "peakMb" => (int) round(memory_get_peak_usage(true) / 1048576), "gd" => gd_info()["GD Version"]]);',
    '128M',
    $r15BigTmp
);
assertTrue(is_array($r15BigRun['result']) && $r15BigRun['result']['ok'] === true && $r15BigRun['result']['pdf'] === true && $r15BigRun['result']['image'] === true, 'M1: a 4,000-pixel PDF with a 3,000-pixel logo, a frame, a see-through background and round modules is made within 128 MB (' . json_encode($r15BigRun['result']) . ' ' . $r15BigRun['out'] . ')');
assertTrue(is_array($r15BigRun['result']) && $r15BigRun['result']['w'] >= 3800, 'M1: ...and its page still has the size asked for (about 4,000 points wide; the picture is enlarged)');
assertEquals([], r15FilesIn($r15BigTmp), 'M1: ...and leaves no temporary file');

// 🔵 128 MB: a 1,500-pixel round PNG with a long address (the ten-times canvas).
$r15RoundTmp = $r15Scratch . $r15Ds . 'round';
mkdir($r15RoundTmp, 0700);
$r15RoundRun = r15Child(
    '$c = buildCustomizationFromRequest(["format" => "png", "size" => 1500, "pattern" => "round"]); $c["save_file"] = false;'
    . '$r = generateQRCode("url", ["url" => ' . var_export($r15LongPayload, true) . '], $c);'
    . 'echo "@@RESULT@@" . json_encode(["ok" => $r["success"] ?? false, "peakMb" => (int) round(memory_get_peak_usage(true) / 1048576)]);',
    '128M',
    $r15RoundTmp
);
assertTrue(is_array($r15RoundRun['result']) && $r15RoundRun['result']['ok'] === true, 'M1: a 1,500-pixel round PNG with a long address is made within 128 MB (' . json_encode($r15RoundRun['result']) . ' ' . $r15RoundRun['out'] . ')');

// ==============================================================================
// L1. GET /formats and openapi.json say what a PDF can show
// ==============================================================================

$r15Formats = [];
foreach (apiQrOutputFormats() as $r15Format) {
    $r15Formats[$r15Format['format']] = $r15Format;
}
assertTrue(isset($r15Formats['pdf']) && $r15Formats['pdf']['supports_logo'] === true && $r15Formats['pdf']['supports_frame'] === true && $r15Formats['pdf']['supports_transparency'] === true, 'L1: GET /formats says a PDF can have a logo, a frame and a see-through background (#195 M3 made it so)');
assertFalse(str_contains($r15Formats['pdf']['description'] ?? '', 'vector-based'), 'L1: ...and no longer calls every PDF "vector-based"');
$r15Spec = json_decode((string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $r15Ds . 'api' . $r15Ds . 'v1' . $r15Ds . 'openapi.json'), true);
$r15SpecText = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $r15Ds . 'api' . $r15Ds . 'v1' . $r15Ds . 'openapi.json');
$r15Example = $r15Spec['paths']['/formats']['get']['responses']['200']['content']['application/json']['examples']['success']['value']['data']['formats'] ?? null;
assertEquals(apiQrOutputFormats(), $r15Example, 'L1: openapi.json\'s GET /formats example is exactly what the API answers');
assertFalse(str_contains($r15SpecText, 'Not applied to PDF output') || str_contains($r15SpecText, 'ignored for JPEG and PDF'), 'L1: openapi.json no longer says frames and see-through backgrounds are left out of PDFs');
assertContains('at most 2,000 pixels wide and enlarged', $r15SpecText, 'M1: openapi.json says how big a PDF\'s picture is drawn');

// ==============================================================================
// L2. The no-JavaScript form: every option mapped, the same checks as the API
// ==============================================================================

$r15Post = [
    'output_format' => 'svg', 'output_size' => '600', 'ecc_level' => 'Q',
    'fg_color' => '#123456', 'bg_color' => '#fffff0', 'marker_color' => '#000000',
    'pattern' => 'round', 'marker_border' => 'circle', 'marker_center' => 'round',
    'frame_style' => 'banner-bottom', 'frame_label' => 'Menu', 'frame_color' => '#2c7a7b',
    'transparent_bg' => 'on', 'pdf_layout' => 'standard', 'logo' => '3', 'logo_size' => '25',
    'qr_version' => '7', 'preset' => 'on', 'scan_distance_cm' => '150', 'generator_options' => '1',
];
$r15Mapped = noScriptGeneratorRawCustomization($r15Post, null, UPLOAD_ERR_NO_FILE, '#000000');
assertEquals(null, $r15Mapped['error'], 'L2: a full form maps without a problem');
assertEquals(
    ['format' => 'svg', 'size' => 600, 'ecc' => 'Q', 'logo_size_pct' => 25, 'version' => 7, 'fg_color' => '#123456', 'bg_color' => '#fffff0', 'pattern' => 'round', 'marker_border' => 'circle', 'marker_center' => 'round', 'frame_style' => 'banner-bottom', 'frame_label' => 'Menu', 'frame_color' => '#2c7a7b', 'pdf_layout' => 'standard', 'scan_distance_cm' => '150', 'transparent' => true, 'quiet_zone' => false, 'preset' => 'accessible', 'logo' => 3],
    $r15Mapped['raw'],
    'L2: every option on the form reaches the API\'s field (the marker colour left where it started follows the code colour; an unticked quiet zone is off)'
);
$r15Picked = noScriptGeneratorRawCustomization(['marker_color' => '#ff0000', 'qr_version' => 'auto', 'quiet_zone' => 'on', 'generator_options' => '1'], null, UPLOAD_ERR_NO_FILE, '#000000');
assertTrue(($r15Picked['raw']['marker_color'] ?? null) === '#ff0000' && !isset($r15Picked['raw']['version']) && $r15Picked['raw']['quiet_zone'] === true, 'L2: a chosen marker colour is kept, "auto" leaves the version to the library, a ticked quiet zone is on');
$r15Bare = noScriptGeneratorRawCustomization(['url' => 'https://example.com'], null, UPLOAD_ERR_NO_FILE, '#000000');
assertTrue(!isset($r15Bare['raw']['quiet_zone']) && !isset($r15Bare['raw']['transparent']), 'L2: when the options were not sent with the form, a missing tick box is not taken as "off" (the quiet zone stays on)');
$r15Png = (static function (): string {
    $im = imagecreatetruecolor(8, 8);
    ob_start();
    imagepng($im);
    return (string) ob_get_clean();
})();
$r15Upload = noScriptGeneratorRawCustomization(['logo' => '3'], $r15Png, UPLOAD_ERR_OK, '#000000');
assertTrue(($r15Upload['raw']['logo'] ?? null) === 'upload' && ($r15Upload['raw']['logo_mime'] ?? null) === 'image/png' && str_starts_with((string) ($r15Upload['raw']['logo_data'] ?? ''), 'data:image/png;base64,'), 'L2: an uploaded logo file is sent as the API\'s uploaded logo (and wins over a listed logo)');
assertContains('PNG, JPEG, GIF, WebP or SVG', (string) noScriptGeneratorRawCustomization([], '<?php echo 1;', UPLOAD_ERR_OK, '#000000')['error'], 'L2: a file that is not a picture is refused in plain words');
assertContains('could not be uploaded', (string) noScriptGeneratorRawCustomization([], null, UPLOAD_ERR_INI_SIZE, '#000000')['error'], 'L2: an upload the server refused is said plainly');
assertTrue(!isset(noScriptGeneratorRawCustomization(['logo' => '../../etc/passwd'], null, UPLOAD_ERR_NO_FILE, '#000000')['raw']['logo']), 'L2: only a site logo\'s number is taken as a listed logo');

$r15Bad = qrPrepareCustomization(noScriptGeneratorRawCustomization(['fg_color' => '#00000000'], null, UPLOAD_ERR_NO_FILE, '#000000')['raw']);
assertEquals('INVALID_CUSTOMIZATION', $r15Bad['errorCode'], 'L2: a see-through colour from the form is refused, as by the API (decision 0065)');
$r15Bad = qrPrepareCustomization(noScriptGeneratorRawCustomization(['fg_color' => 'red; x'], null, UPLOAD_ERR_NO_FILE, '#000000')['raw']);
assertEquals('INVALID_CUSTOMIZATION', $r15Bad['errorCode'], 'L2: a colour that is not a colour is refused');
$r15Good = qrPrepareCustomization(noScriptGeneratorRawCustomization($r15Post, null, UPLOAD_ERR_NO_FILE, '#000000')['raw']);
assertTrue($r15Good['error'] === null && ($r15Good['customization']['ecc'] ?? null) === 'H', 'L2: a good form passes, and the accessible preset is applied (error correction H)');

$r15Index = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $r15Ds . 'index.php');
assertContains('$noScriptPrepared = qrPrepareCustomization($noScriptForm[\'raw\']);', $r15Index, 'L2: the page runs the form through qrPrepareCustomization()');
assertFalse(str_contains($r15Index, '$customization = [' . "\n" . "            'format'       => \$postFormat,"), 'L2: the page no longer builds its own unchecked customisation');

// ==============================================================================
// PATCH /qrcodes/{uuid} records only the layout it draws
// ==============================================================================

$r15Layout = qrPatchDrawnLayout(['format' => 'pdf', 'pdf_layout' => 'tactile', 'fg_color' => '#000000']);
assertTrue($r15Layout['customization']['pdf_layout'] === 'standard' && $r15Layout['note'] === CUERCODE_QR_PATCH_LAYOUT_NOTE, 'PATCH: a PDF asked for (or kept) in the tactile layout is recorded as Standard, and the answer says why');
$r15Layout = qrPatchDrawnLayout(['format' => 'pdf', 'pdf_layout' => 'standard']);
assertTrue($r15Layout['customization']['pdf_layout'] === 'standard' && $r15Layout['note'] === null, 'PATCH: a Standard PDF: nothing to say');
$r15Layout = qrPatchDrawnLayout(['format' => 'png', 'pdf_layout' => 'avery_5160']);
assertTrue(!isset($r15Layout['customization']['pdf_layout']) && $r15Layout['note'] === null, 'PATCH: a PNG keeps no PDF layout at all');
$r15Patch = (string) file_get_contents($r15Functions . 'fn_api_qrcodes.php');
assertTrue(strpos($r15Patch, '$patchLayout   = qrPatchDrawnLayout($customization);') < strpos($r15Patch, '$renderResult = regenerateQrOutputForPatch('), 'PATCH: the layout is settled before the picture is drawn and the record kept');
assertContains("'notes'      => \$patchNotes,", $r15Patch, 'PATCH: the answer carries the notes');
assertContains('"notes": {', (string) substr($r15SpecText, (int) strpos($r15SpecText, '"PatchQrCodeResponse": {'), 2500), 'PATCH: openapi.json describes the notes');

r15RemoveDir($r15Scratch);
