<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Tests: on a test copy an unset own setting is OFF (#210 part 2)
 * ==============================================================================
 *
 * Path: tests/test_site_copy_off_defaults.php
 *
 * On a test copy (alpha, beta, rc), an 'own' setting (decision 0083) that is
 * not set must switch what it controls off. No code default may point a
 * test copy at a production service or a permissive value: a code default is
 * live's (the production Go2My.Link address, the live short domain and
 * website address, CORS "*"). Live is unchanged. The parts that need no
 * database are here; getConfig() on a real database (and live unchanged) is
 * section N of tests/integration/site_copy_values_real_mysql.php.
 *
 * NO DATABASE IS OPENED. Nothing connects anywhere.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#210 part 2)
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_auth.php');
requireFn('fn_oauth.php');
requireFn('fn_dynamic_qr_takedown.php');
requireFn('fn_email.php');

// ==============================================================================
// 🔌 Which settings use "off" instead of a code default
// ==============================================================================
foreach (['go2mylink_api_base_url', 'go2mylink_api_key', 'dynamic_redirect_base_url', 'site_url', 'api_cors_allowed_origins', 'email_enabled', 'debug_mode', 'trusted_proxy_ips', 'graph_token_cache', 'sso_google_client_id'] as $offKey) {
    assertTrue(siteCopySettingDefaultIsOff($offKey, 'alpha'), 'on alpha the own setting ' . $offKey . ' is off when unset (never the code default)');
    assertFalse(siteCopySettingDefaultIsOff($offKey, 'live'), 'on live ' . $offKey . ' keeps its code default, as before');
}
assertFalse(siteCopySettingDefaultIsOff('email_from_name', 'beta'), 'a following setting still follows live on a test copy');
assertTrue(siteCopySettingDefaultIsOff('go2mylink_api_base_url', 'unknown'), 'decision 0085: an unknown copy uses no own setting (never live\'s address)');
assertFalse(siteCopySettingDefaultIsOff('email_from_name', 'unknown'), 'decision 0085: an unknown copy still follows live for a following setting');

// 🔌 (What "off" is for each type - configOffValue() - is checked with the
//    real getConfig() in section N of site_copy_values_real_mysql.php: loading
//    fn_config.php here would give later test files a getConfig().)

// 🔌 A live address code falls back to
assertEquals('https://cuercode.net', siteCopyLiveFallback('https://cuercode.net', 'live'), 'live falls back to its address as before');
assertEquals('', siteCopyLiveFallback('https://cuercode.net', 'unknown'), 'decision 0085: an unknown copy never falls back to a live address');
foreach (['alpha', 'beta', 'rc'] as $offCopy) {
    assertEquals('', siteCopyLiveFallback('https://cuercode.net', $offCopy), $offCopy . ' never falls back to a live address');
}

// ==============================================================================
// 🔗 The places that used to fall back to live addresses
// ==============================================================================
siteCopyValuesPretend('beta');
assertEquals('/verify-email?token=abc', buildAccountActionUrl('verify-email', 'abc'), 'beta without its own website address: an emailed link never points at the live site');
assertEquals('/auth/callback/google', ssoRedirectUri('google'), 'beta: a sign-in callback never points at the live site');
assertEquals('Ab3dE9x', dynamicQrPrintedAddress(['shortCode' => 'Ab3dE9x']), 'beta without its own short-link address: a notice names the bare code, never a live QRmy.Link address');
assertContains('not set on this test site', (string) emailQueueSiteAddressWarning(''), 'beta\'s admin warning says the address is not set there (no fallback to live)');
siteCopyValuesPretend('live');
assertEquals('https://cuercode.net/verify-email?token=abc', buildAccountActionUrl('verify-email', 'abc'), 'live falls back as before');
assertEquals('https://cuercode.net/auth/callback/google', ssoRedirectUri('google'), 'live callback as before');
assertEquals('https://QRmy.Link/Ab3dE9x', dynamicQrPrintedAddress(['shortCode' => 'Ab3dE9x']), 'live printed address as before');
assertContains('fall back to https://cuercode.net', (string) emailQueueSiteAddressWarning(''), 'live\'s admin warning as before');
siteCopyValuesPretend(null);

$offPayloads = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_qr_payloads.php');
$offRedirects = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');
// 🔗 #210 P4: the picture uses the stored address, else dynamicQrConfiguredShortLinkBase(), which has no live fallback on a test copy.
assertContains('$baseUrl = dynamicQrShortLinkBaseOf($row);', $offPayloads, 'a dynamic code\'s picture is printed from dynamicQrShortLinkBaseOf() (#210 P4)');
assertContains('$base = siteCopyLiveFallback(CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE);', (string) substr($offRedirects, (int) strpos($offRedirects, 'function dynamicQrConfiguredShortLinkBase(')), 'a dynamic code\'s picture on a test copy has no live short-link fallback (refused as "not set up")');
assertContains('$base = siteCopyLiveFallback(CUERCODE_GO2MYLINK_DEFAULT_SHORT_LINK_BASE);', $offRedirects, 'the API\'s short_url on a test copy has no live fallback');
