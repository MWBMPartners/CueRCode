<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Barcode tiles on the generator (H1, #219)
 * ==============================================================================
 *
 * Path: tests/test_barcode_generator_ui.php
 *
 * WHAT THIS PROVES (plain English): choosing a barcode on the home page used
 * to fail with a developer message, because the page sent it to the QR code
 * endpoints. Now:
 *   - every barcode type is recognised, and /generate and /preview refuse it
 *     in plain words naming the barcode endpoint to use;
 *   - every tile in the starting data has a barcode symbology behind it;
 *   - every barcode type makes a PNG and an SVG from its example value;
 *   - refusals are whole plain sentences (no byte ranges or library text);
 *   - the page's script sends barcodes to /barcode and /barcode/preview and
 *     hides the QR-only controls; without JavaScript the page says barcodes
 *     cannot be made there.
 * The real-browser run (every tile, previews, downloads decoded by a reader)
 * is recorded on #219.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 * @see         web/CueRCode.net/_functions/fn_barcode_generate.php
 * @see         web/CueRCode.net/public_html/assets/js/cuercode-generator.js
 */

requireFn('fn_barcode_generate.php');

$buDs     = DIRECTORY_SEPARATOR;
$buPublic = CUERCODE_SITE_ROOT . 'public_html' . $buDs;
$buPage   = (string) file_get_contents($buPublic . 'index.php');
$buScript = (string) file_get_contents($buPublic . 'assets' . $buDs . 'js' . $buDs . 'cuercode-generator.js');
$buSeed   = (string) file_get_contents(CUERCODE_SITE_ROOT . '_includes' . $buDs . 'sql' . $buDs . 'seed_data.sql');

// 🧭 Which names are barcodes.
assertEquals('ean13', barcodeSymbologyForTypeName('barcode_ean13'), 'H1: the tile name "barcode_ean13" is recognised as a barcode');
assertEquals('code128', barcodeSymbologyForTypeName(' Code128 '), 'H1: the bare symbology name is recognised too');
assertTrue(barcodeSymbologyForTypeName('url') === null && barcodeSymbologyForTypeName('gs1_product') === null && barcodeSymbologyForTypeName('barcode_nothing') === null, 'H1: QR types and unknown names are not barcodes');
$buMessage = barcodeWrongEndpointMessage('pdf417', '/api/v1/barcode/preview');
assertContains('PDF417 is a barcode, not a QR code.', $buMessage, 'H1: the refusal says plainly what was sent');
assertContains('POST /api/v1/barcode/preview', $buMessage, 'H1: ...names the right endpoint');
assertContains('"symbology": "pdf417"', $buMessage, 'H1: ...and what to send there');

$buHandlers = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
assertContains('apiRefuseBarcodeType($typeName, \'/api/v1/barcode\')', $buHandlers, 'H1: /generate refuses barcode types');
assertContains('apiRefuseBarcodeType($typeName, \'/api/v1/barcode/preview\')', $buHandlers, 'H1: /preview refuses barcode types');

// 🧱 Every barcode tile in the starting data has a symbology, and each type
//    draws both formats from its own example value.
preg_match_all('/\\(\'barcode_([a-z0-9]+)\', .*?\\[(\\{"name":"data".*?\\})\\]\'/s', $buSeed, $buRows, PREG_SET_ORDER);
assertEquals(11, count($buRows), 'set-up: the eleven barcode rows were found in the starting data');
$buExamples = ['codabar' => '12345-67'];
foreach ($buRows as $buRow) {
    $buSymbology = $buRow[1];
    assertTrue(isset(CUERCODE_BARCODE_SYMBOLOGIES[$buSymbology]), 'H1: the tile barcode_' . $buSymbology . ' has a symbology behind it');
    $buField   = json_decode($buRow[2], true);
    $buExample = $buExamples[$buSymbology] ?? (string) ($buField['placeholder'] ?? '');
    foreach (['svg', 'png'] as $buFormat) {
        $buValue    = normalizeBarcodeData($buSymbology, $buExample);
        $buRendered = renderBarcodeToOutput($buSymbology, $buValue, $buFormat, ['show_text' => true]);
        $buStart    = $buFormat === 'png' ? "\x89PNG" : '<?xml';
        assertTrue(str_starts_with($buRendered['output'], $buStart), 'H1: ' . $buSymbology . ' draws a ' . strtoupper($buFormat) . ' from "' . $buExample . '"');
    }
}

// 🗣️ Refusals are plain sentences.
$buBad = generateBarcodePreview('ean13', '5901234123450');
assertContains('check digit, and it does not match: it should be 7, not 0.', (string) $buBad['error'], 'H1: a wrong check digit is explained plainly');
$buLong = generateBarcodePreview('aztec', str_repeat('é', 1020));
assertEquals(barcodeVisitorRenderError('aztec'), $buLong['error'], 'H1: content the drawing library refuses gets plain words, not the library message');

// 🖥️ The page and its script.
assertContains("var path = purpose === 'preview' ? '/barcode/preview' : '/barcode';", $buScript, 'H1: the script sends barcodes to the barcode endpoints');
assertContains("$('#qr-customize-card').toggleClass('d-none', isBarcode);", $buScript, 'H1: the QR-only controls are hidden for barcodes');
assertContains("$('#qr-dynamic-card').toggleClass('d-none', isBarcode);", $buScript, 'H1: ...including the dynamic-link card');
assertContains('id="barcode-plain-note"', $buPage, 'H1: the barcode options say in plain words what does not apply');
preg_match('/<select class="form-select" id="barcode-format">(.*?)<\/select>/s', $buPage, $buSelect);
preg_match_all('/value="([a-z]+)"/', $buSelect[1] ?? '', $buOffered);
assertEquals(['svg', 'png'], $buOffered[1], 'H1: only the formats the barcode service makes are offered');
assertContains('without JavaScript this page cannot make barcodes', $buPage, 'H1: without JavaScript the page says barcodes cannot be made there');

// 🧹 Free this file's variables (later tests measure the memory left).
unset($buBad, $buDs, $buExample, $buExamples, $buField, $buFormat, $buHandlers, $buLong, $buMessage, $buOffered, $buPage, $buPublic, $buRendered, $buRow, $buRows, $buScript, $buSeed, $buSelect, $buStart, $buSymbology, $buValue);
