<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - The smaller faults from the browser pass (#219)
 * ==============================================================================
 *
 * Path: tests/test_browser_pass_low_219.php
 *
 * WHAT THIS PROVES (plain English): the Low items of the #219 browser pass,
 * where a check can be made without a browser: content that used to make broken
 * codes, wording, keyboard use and small page behaviour. The real-browser run
 * is recorded on #219.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#219)
 */

requireFn('fn_qr_payloads.php');
requireFn('fn_admin_plans.php');

$bpDs   = DIRECTORY_SEPARATOR;
$bpSite = CUERCODE_SITE_ROOT;
$bpRead = static function (string $path) use ($bpSite): string {
    return (string) file_get_contents($bpSite . str_replace('/', DIRECTORY_SEPARATOR, $path));
};

// 5: content that used to make broken codes.
assertThrows(static function (): void {
    buildQRPayload('url', ['url' => 'https://example.com/a page']);
}, 'Low 5: a web address with a space is refused', InvalidArgumentException::class);
assertEquals('hello world', buildQRPayload('text', ['text' => 'hello world']), 'Low 5: plain text keeps its spaces');
assertEquals('mailto:a@example.com', buildQRPayload('email', ['email' => 'a@example.com', 'subject' => '', 'body' => '']), 'Low 5: an email code has no empty parts');
assertEquals('bitcoin:addr1', buildQRPayload('bitcoin', ['address' => 'addr1', 'amount' => '', 'label' => '', 'message' => '']), 'Low 5: a Bitcoin code has no empty parts');
assertEquals('tel:+442012345678', buildQRPayload('phone', ['phone' => '+44 20 1234 5678']), 'Low 5: a phone code has no spaces');

// 4: the price box's name is said once.
$bpSummary = adminPlansErrorSummaryHtml(['amount_USD' => 'US dollar (USD): that was not understood.'], ['amount_USD' => 'US dollar (USD)'], 'f-');
assertEquals(1, substr_count($bpSummary, 'US dollar (USD)'), 'Low 4: the error summary names the box once');
assertFalse(str_contains($bpRead('_functions/fn_dynamic_qr_changes.php'), "' time(s) a day."), 'Low 4: "once a day", not "1 time(s) a day"');
assertFalse(str_contains($bpRead('public_html/account/index.php'), 'SSO identity'), 'Low 4: no "SSO identity"');

// 1, 2, 7, 16: styles.
$bpCss = $bpRead('public_html/assets/css/cuercode.css');
assertContains('.navbar .nav-link:not(.dropdown-toggle)::after {', $bpCss, 'Low 1: the underline rule leaves the dropdown caret alone');
assertContains('--bs-btn-disabled-color: var(--cuercode-primary);', $bpCss, 'Low 2: a disabled outline button keeps the brand colour');
assertMatches('/footer a \\{\\s*display: inline-block;\\s*white-space: nowrap;/', $bpCss, 'Low 7: footer links do not break');
assertContains('cuercode-section-nav', $bpRead('_includes/developers_nav.php'), 'Low 16: the developer side menu is compact on phones');

// 3, 6, 8, 9, 11, 17: pages.
$bpHome = $bpRead('public_html/index.php');
assertContains("\$savedCode['typeLabel']", $bpRead('public_html/account/index.php'), 'Low 3: saved codes show the type\'s name for people');
assertContains('value="<?php echo htmlspecialchars($noScriptTypedUrl,', $bpHome, 'Low 6: the typed address stays in the box without JavaScript');
assertFalse(str_contains($bpHome, '<span class="d-none d-sm-inline">'), 'Low 8: the tab names show on phones');
assertFalse(str_contains($bpHome, 'aria-label="Colors"'), 'Low 8: spoken names match the shown ones');
assertContains('Skip the list of types', $bpHome, 'Low 11: keyboard users can skip the type buttons');
foreach (['samples', 'recipes', 'quickstart', 'errors', 'authentication'] as $bpPage) {
    $bpGuide = $bpRead('public_html/developers/' . $bpPage . '/index.php');
    assertEquals(substr_count($bpGuide, '<pre'), substr_count($bpGuide, 'tabindex="0" aria-label="Code example"'), 'Low 9: every code box on ' . $bpPage . ' can be reached by keyboard');
}
assertFalse(str_contains($bpRead('public_html/attributions/index.php'), 'href="http://'), 'Low 17: no http:// link on attributions');

// 12, 13, 14, 15: behaviour.
requireFn('fn_auth.php');
assertFalse(accountLinkIsDead('reset', ''), 'Low 12: no token, nothing to say');
assertFalse(accountLinkIsDead('other', 'abc'), 'Low 12: only the two kinds of link');
assertContains("accountLinkIsDead('reset', \$rawToken)", $bpRead('public_html/reset-password/index.php'), 'Low 12: the reset page checks the link first');
assertContains("accountLinkIsDead('verify', \$rawToken)", $bpRead('public_html/verify-email/index.php'), 'Low 12: so does the confirmation page');
assertContains("exit('Not found.');", $bpRead('public_html/infoAppVer.php'), 'Low 13: the version file is not a blank page');
assertContains('#^/api/docs(/(index(\\.php)?)?)?(\\?|$)#', $bpRead('_functions/fn_site_copy_accounts.php'), 'Low 14: a test site refuses its documentation page with a page');
assertContains('adminRedirect(\'/admin/limits/?person=\' . $limitsPerson);', $bpRead('public_html/admin/limits/index.php'), 'Low 15: the saved message is in view');

// 🧹 Free this file's variables (later tests measure the memory left).
unset($bpCss, $bpDs, $bpGuide, $bpHome, $bpPage, $bpRead, $bpSite, $bpSummary);
