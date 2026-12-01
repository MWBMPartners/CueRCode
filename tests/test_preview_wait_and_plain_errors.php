<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Preview waiting and plain error words (M4 and M5, #219)
 * ==============================================================================
 *
 * Path: tests/test_preview_wait_and_plain_errors.php
 *
 * WHAT THIS PROVES (plain English):
 *   - M4: clicking through design choices used to hit the 30-a-minute preview
 *     limit and show a technical message. The page now waits for a pause,
 *     does not ask twice for the same picture, and when told to wait says
 *     when it will try again. The limit numbers are unchanged.
 *   - M5: when a code cannot be made, the answer is a plain sentence, never
 *     the drawing library's own text.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */

requireFn('fn_api_auth.php');
requireFn('fn_api_generate.php');
requireFn('fn_qr_options.php');
requireFn('fn_qr_payloads.php');
requireFn('fn_qr_generate.php');

// ==============================================================================
// ⏳ M4: the wait said in everyday words
// ==============================================================================
foreach ([0 => 'about 1 minute', 1 => '1 second', 45 => '45 seconds', 60 => 'about 1 minute', 61 => 'about 2 minutes', 3600 => 'about 1 hour', 7200 => 'about 2 hours'] as $pwSeconds => $pwWords) {
    assertEquals($pwWords, plainWaitWords($pwSeconds), 'M4: ' . $pwSeconds . ' seconds is "' . $pwWords . '"');
}

$pwDs     = DIRECTORY_SEPARATOR;
$pwPublic = CUERCODE_SITE_ROOT . 'public_html' . $pwDs;
$pwRouter = (string) file_get_contents($pwPublic . 'api' . $pwDs . 'v1' . $pwDs . 'index.php');
$pwScript = (string) file_get_contents($pwPublic . 'assets' . $pwDs . 'js' . $pwDs . 'cuercode-generator.js');
$pwAuth   = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_auth.php');

assertContains("'Too many requests just now. Please try again in ' . plainWaitWords(", $pwRouter, 'M4: the 429 answer says when to try again');
assertContains("['retry_after' => (int) \$rateCheck['retryAfter']]", $pwRouter, 'M4: ...and gives the seconds for programs');
assertContains("getConfig('api_rate_limit_csrf_per_min', 30)", $pwAuth, 'M4: the website\'s per-minute limit is still 30');
assertContains("getConfig('api_rate_limit_csrf_per_day', 1000)", $pwAuth, 'M4: ...and the daily limit still 1000');
assertContains('var PREVIEW_PAUSE_MS = 1000;', $pwScript, 'M4: the preview waits for a one-second pause');
assertContains('}, PREVIEW_PAUSE_MS);', $pwScript, 'M4: ...which the delayed trigger uses');
assertContains('if (requestKey === shownPreviewKey) {', $pwScript, 'M4: the picture on screen is not asked for again');
assertContains('startPreviewWait(CueRCode.retryAfterSeconds(xhr));', $pwScript, 'M4: told to wait, the page waits as long as asked');
assertContains('the preview will update by itself in ', $pwScript, 'M4: ...and says so in plain words');

// ==============================================================================
// 🗣️ M5: no library text reaches the visitor
// ==============================================================================
$pwLong = generatePreview('text', ['text' => str_repeat('long text ', 300)], ['ecc' => 'H']);
assertFalse($pwLong['success'], 'set-up: 3,000 characters do not fit one QR code at level H');
$pwMessage = apiQrFailureMessage($pwLong);
assertEquals('There is too much content for one QR code. Use shorter content, a lower error-correction level, or leave the QR version on automatic.', $pwMessage, 'M5: too much text is explained plainly');
$pwUnknown = generatePreview('no_such_type', ['x' => 'y'], []);
assertEquals('That kind of QR code is not known. Please choose another type.', apiQrFailureMessage($pwUnknown), 'M5: an unknown type is explained plainly');
assertEquals('The QR code could not be made. Please try again.', apiQrFailureMessage(['error' => 'Fatal: bits 123 > 99']), 'M5: with no plain words, a general sentence is used, never the raw error');
$pwHandlers = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_generate.php');
assertFalse(str_contains($pwHandlers, "'QR code preview failed: '") || str_contains($pwHandlers, "'QR code generation failed: '"), 'M5: neither endpoint passes the raw error on');

// 🧹 Free this file's variables (later tests measure the memory left).
unset($pwAuth, $pwDs, $pwHandlers, $pwLong, $pwMessage, $pwPublic, $pwRouter, $pwScript, $pwSeconds, $pwUnknown, $pwWords);
