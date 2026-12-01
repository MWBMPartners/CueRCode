<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The generator page without JavaScript (#198)
 * ==============================================================================
 *
 * Path: tests/test_generator_no_script.php
 *
 * WHAT THIS PROVES (plain English): before #198 the generator's form closed
 * after the content fields, so a visitor without JavaScript always got the
 * default PNG whatever they chose, the option tabs could not be opened, and a
 * note wrongly said the emoji buttons worked. Now (checked on the page's
 * source; the headless-browser run with scripts off and on, 320-1920 px,
 * light and dark, is described in the #198 entry of CHANGELOG.md):
 *   - every option control belongs to the form (form="qr-form") and the
 *     form says the options came with it (generator_options);
 *   - each picture-button picker that needs a script has a plain list of the
 *     same name in <noscript>, placed AFTER the script's hidden field, so
 *     the list's choice is the one the server reads; the two sliders get
 *     number boxes the same way;
 *   - controls that only work with a script are marked cuercode-needs-js and
 *     hidden by the stylesheet when the head script has not marked the page
 *     "cuercode-js"; the tabs' contents are shown one after another;
 *   - the page says plainly what needs JavaScript (other code types, emoji
 *     logos) and has its own "Make my QR code" button;
 *   - the server maps and checks every field (test_round15_review_fixes.php).
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#198)
 * @see         web/CueRCode.net/public_html/index.php
 */

$nsDs    = DIRECTORY_SEPARATOR;
$nsPage  = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $nsDs . 'index.php');
$nsCss   = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $nsDs . 'assets' . $nsDs . 'css' . $nsDs . 'cuercode.css');
$nsHead  = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . $nsDs . 'assets' . $nsDs . 'js' . $nsDs . 'cuercode-head.js');

// 🧩 The options part of the page (from the tabs to the preview column).
$nsOptions = substr($nsPage, (int) strpos($nsPage, 'id="qr-customize-card"'), (int) strpos($nsPage, 'Right Column: Preview + Download') - (int) strpos($nsPage, 'id="qr-customize-card"'));
assertTrue(strlen($nsOptions) > 10000, 'set-up: the options part of the page was found');

// ==============================================================================
// 1. Every option control belongs to the form
// ==============================================================================
preg_match_all('/<(input|select|textarea)\b[^>]*\bname="([a-z_]+)"[^>]*>/s', $nsOptions, $nsControls, PREG_SET_ORDER);
$nsUnattached = [];
foreach ($nsControls as $nsControl) {
    if (!str_contains($nsControl[0], 'form="qr-form"')) {
        $nsUnattached[] = $nsControl[2];
    }
}
assertTrue(count($nsControls) >= 25, 'set-up: the option controls were found (' . count($nsControls) . ')');
assertEquals([], $nsUnattached, '#198: every named option control belongs to the generator form (form="qr-form"), so it is sent without JavaScript');
$nsNames = array_unique(array_column($nsControls, 2));
sort($nsNames);
foreach (['fg_color', 'bg_color', 'marker_color', 'transparent_bg', 'pattern', 'marker_border', 'marker_center', 'logo_upload', 'logo_size', 'logo', 'frame_style', 'frame_label', 'frame_color', 'output_format', 'pdf_layout', 'output_size', 'ecc_level', 'quiet_zone', 'qr_version', 'preset', 'scan_distance_cm'] as $nsName) {
    assertTrue(in_array($nsName, $nsNames, true), '#198: the option "' . $nsName . '" is on the form');
}
assertContains('<input type="hidden" name="generator_options" value="1">', $nsPage, '#198: the form says its options came with it (an unticked box then means "off")');
// 🧰 ...and the server reads every one of them.
$nsServer = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
$nsMapper = substr($nsServer, (int) strpos($nsServer, 'function noScriptGeneratorRawCustomization('), 6000);
foreach ($nsNames as $nsName) {
    if ($nsName === 'logo_upload') {
        // 📤 A file: read by the page from $_FILES and handed over as bytes.
        assertContains("\$_FILES['logo_upload']['tmp_name']", $nsPage, '#198: the page reads an uploaded logo file (and passes its bytes on)');
        continue;
    }
    assertContains("'" . $nsName . "'", $nsMapper, '#198: noScriptGeneratorRawCustomization() reads "' . $nsName . '"');
}

// 🙂 A form sent with JavaScript on may carry the script's emoji choice.
requireFn('fn_api_generate.php');
assertEquals('emoji:1f600', noScriptGeneratorRawCustomization(['logo' => 'emoji:1f600'], null, UPLOAD_ERR_NO_FILE, '#000000')['raw']['logo'] ?? null, '#198: an emoji chosen by the script is sent on');
assertTrue(!isset(noScriptGeneratorRawCustomization(['logo' => 'emoji:../x'], null, UPLOAD_ERR_NO_FILE, '#000000')['raw']['logo']), '#198: ...but nothing else that starts "emoji:"');

// ==============================================================================
// 2. Script-only pickers: a plain list of the same name, after the hidden field
// ==============================================================================
$nsScriptIds = ['pattern' => 'opt-pattern', 'marker_border' => 'opt-marker-border', 'marker_center' => 'opt-marker-center', 'frame_style' => 'opt-frame-style', 'logo' => 'opt-logo', 'logo_size' => 'opt-logo-size', 'output_size' => 'opt-size'];
foreach (['pattern' => 'opt-pattern-list', 'marker_border' => 'opt-marker-border-list', 'marker_center' => 'opt-marker-center-list', 'frame_style' => 'opt-frame-style-list', 'logo' => 'opt-logo-list', 'logo_size' => 'opt-logo-size-number', 'output_size' => 'opt-size-number'] as $nsName => $nsListId) {
    $nsHidden = strpos($nsPage, 'id="' . $nsScriptIds[$nsName] . '"');
    $nsList   = strpos($nsPage, 'id="' . $nsListId . '" name="' . $nsName . '" form="qr-form"');
    $nsNoscript = strrpos(substr($nsPage, 0, (int) $nsList), '<noscript>');
    assertTrue($nsHidden !== false && $nsList !== false && $nsHidden < $nsList && $nsNoscript !== false && $nsNoscript > $nsHidden, '#198: "' . $nsName . '" has a no-JavaScript ' . $nsListId . ' in <noscript>, after the script\'s own field (so its value is read)');
}
foreach (['qr-type-grid', 'pattern-grid', 'marker-border-grid', 'marker-center-grid', 'predefined-logo-grid', 'frame-grid', 'qr-preview-container'] as $nsWidget) {
    assertTrue(preg_match('/<[a-z]+ (?:class="[^"]*cuercode-needs-js[^"]*" id="' . preg_quote($nsWidget, '/') . '"|id="' . preg_quote($nsWidget, '/') . '" class="[^"]*cuercode-needs-js[^"]*")/', $nsPage) === 1, '#198: the script-only "' . $nsWidget . '" is hidden without JavaScript');
}
assertTrue(preg_match('/<button type="submit" form="qr-form" class="btn btn-primary btn-lg">/', $nsPage) === 1, '#198: the page has its own "Make my QR code" button for the form');
assertFalse(str_contains($nsPage, 'Every emoji') || str_contains($nsPage, 'every emoji button below is a REAL'), '#198: the wrong note "every emoji below still works" is gone');
assertContains('Emoji logos need JavaScript.', $nsPage, '#198: ...and the page says plainly that emoji logos need JavaScript');
assertContains('The other types need', $nsPage, '#198: ...and that only a web-address code can be made without it');
assertFalse(str_contains($nsPage, 'id="frame-label-group" style="display: none;"'), '#198: the frame label is no longer hidden by a fixed style (the script hides it)');

// ==============================================================================
// 3. The head script marks pages with scripts; the stylesheet does the rest
// ==============================================================================
// 🏷️ #206 M1: the mark moved from the head script into the header itself
//    (an old cached head script could leave it off a new page).
requireFn('fn_assets.php');
assertEquals("document.documentElement.classList.add('cuercode-js');", CUERCODE_SCRIPT_MARK_JS, '#198: the "scripts run" script marks the page "cuercode-js"');
assertContains('<script><?php echo CUERCODE_SCRIPT_MARK_JS; ?></script>', (string) file_get_contents(dirname(__DIR__) . '/web/CueRCode.net/_includes/header.php'), '#206 M1: the header writes the mark inline, before the head script');
assertFalse(str_contains($nsHead, "classList.add('cuercode-js')"), '#206 M1: the head script no longer sets the mark (so a cached copy cannot be relied on)');
assertContains('html:not(.cuercode-js) .cuercode-needs-js', $nsCss, '#198: without the mark, script-only controls are hidden');
assertContains('html:not(.cuercode-js) #customize-tab-content > .tab-pane', $nsCss, '#198: ...and every tab\'s options are shown');
assertContains('html.cuercode-js .cuercode-js-starts-hidden', $nsCss, '#198: the frame label and colour start hidden only when the script runs');
