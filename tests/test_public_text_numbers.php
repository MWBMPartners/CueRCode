<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - No project numbers in public text (M7, #219)
 * ==============================================================================
 *
 * Path: tests/test_public_text_numbers.php
 *
 * WHAT THIS PROVES (plain English): the public API description (shown on the
 * developer pages) carries no decision, issue, work-package or database
 * upgrade numbers, and the polish check refuses them from now on.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 * @see         tools/check_site_polish.php - check 13b
 */

$pnSpec  = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json');
$pnCheck = (string) file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'check_site_polish.php');

assertTrue(preg_match('/const POLISH_INTERNAL_NUMBER_PATTERN = (.+);/', $pnCheck, $pnLine) === 1, 'M7: the polish check has the internal-number rule');
// 🔎 The same rule, read from the check itself.
$pnPattern = '';
foreach (token_get_all('<?php ' . ($pnLine[1] ?? "''") . ';') as $pnToken) {
    if (is_array($pnToken) && $pnToken[0] === T_CONSTANT_ENCAPSED_STRING) {
        $pnPattern = str_replace(['\\\\', "\\'"], ['\\', "'"], substr($pnToken[1], 1, -1));
    }
}
foreach (['(decision 0047)', 'See #210.', '(#206 L2)', 'Dynamic codes (WP4c)', 'database upgrade 0003'] as $pnBad) {
    assertEquals(1, preg_match($pnPattern, $pnBad), 'M7: the rule catches "' . $pnBad . '"');
}
foreach (['"#000000"', "'#333'", '/account/#api-keys-section', '&#39;', 'bg=#212529'] as $pnGood) {
    assertEquals(0, preg_match($pnPattern, $pnGood), 'M7: ...and leaves "' . $pnGood . '" alone');
}
assertEquals(0, preg_match($pnPattern, $pnSpec, $pnFound), 'M7: openapi.json holds no project numbers ' . json_encode($pnFound));

// 🧹 Free this file's variables (later tests measure the memory left).
unset($pnBad, $pnCheck, $pnFound, $pnGood, $pnLine, $pnPattern, $pnSpec, $pnToken);
