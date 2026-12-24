<?php

/**
 * ==============================================================================
 * 🧪 CueRCode - Routine API refusals, keys over plain HTTP, API limits (#236)
 * ==============================================================================
 *
 * Path: tests/test_api_routine_refusals.php
 *
 * The parts with no database or web server. The same over real HTTP:
 * tests/integration/api_limits_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-24 (#236)
 */

requireFn('fn_response.php');
requireFn('fn_client_ip.php');
requireFn('fn_api_auth.php');
requireFn('fn_site_copy_values.php');

// 🚪 What is not written to the error log.
foreach (['INVALID_API_KEY', 'AUTH_REQUIRED', 'INVALID_CSRF_TOKEN', 'CSRF_INVALID', 'HTTPS_REQUIRED', 'RATE_LIMIT_EXCEEDED', 'ENDPOINT_NOT_FOUND', 'METHOD_NOT_ALLOWED'] as $rrCode) {
    assertTrue(apiRefusalIsRoutine(403, $rrCode), $rrCode . ' is a routine refusal');
    assertFalse(apiRefusalIsRoutine(500, $rrCode), $rrCode . ' with a 500 is a fault');
}
foreach ([[500, ''], [503, 'SERVICE_UNAVAILABLE'], [500, 'HANDLER_NOT_FOUND'], [400, 'MISSING_FIELD'], [403, 'INSUFFICIENT_SCOPE'], [404, 'NOT_FOUND'], [400, '']] as [$rrStatus, $rrCode]) {
    assertFalse(apiRefusalIsRoutine($rrStatus, $rrCode), $rrStatus . ' ' . $rrCode . ' is still logged');
}

// 🔒 Keys over plain HTTP.
$rrKey = ['HTTP_X_API_KEY' => 'cuercode_x'];
assertTrue(apiKeySentOverPlainHttp($rrKey, 'fpm-fcgi'), 'a key with no HTTPS flag is refused');
assertTrue(apiKeySentOverPlainHttp($rrKey + ['HTTPS' => 'off'], 'fpm-fcgi'), 'HTTPS "off" is refused');
assertTrue(apiKeySentOverPlainHttp($rrKey + ['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_CF_VISITOR' => '{"scheme":"https"}', 'HTTP_X_FORWARDED_SSL' => 'on', 'REMOTE_ADDR' => '173.245.48.1'], 'fpm-fcgi'), 'a header saying https is not believed, even from Cloudflare');
assertFalse(apiKeySentOverPlainHttp($rrKey + ['HTTPS' => 'on'], 'fpm-fcgi'), 'over HTTPS it is let through');
assertFalse(apiKeySentOverPlainHttp([], 'fpm-fcgi'), 'no key: nothing to refuse');
assertFalse(apiKeySentOverPlainHttp(['HTTP_X_API_KEY' => ''], 'fpm-fcgi'), 'an empty key header: the same');
assertFalse(apiKeySentOverPlainHttp($rrKey, 'cli-server'), 'PHP\'s own test web server is exempt');
assertTrue(apiKeySentOverPlainHttp($rrKey, 'cli-server', true), '...unless a test asks for the real rule');
assertContains('exposed', apiKeyPlainHttpMessage(), 'the answer says the key is exposed');
assertEquals('Yes', requestHttpsCheck(['HTTPS' => 'on'])['row']['value'], 'the admin check says Yes over HTTPS');
assertContains('Full', (string) requestHttpsCheck([])['warning'], '...and names the Cloudflare setting when not');

// 📍 The API's own check comes before the route and the key are read.
$rrRouter = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . '..' . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php');
assertTrue(strpos($rrRouter, 'if (apiKeyMustBeRefusedForPlainHttp())') < strpos($rrRouter, '$auth = authenticateAPIRequest();'), 'the HTTPS check runs before the key is looked up');
$rrGate = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_accounts.php');
assertTrue(strpos($rrGate, 'if (apiKeyMustBeRefusedForPlainHttp())') < strpos($rrGate, '$owner = siteCopyApiKeyOwner($_SERVER'), 'and before the testers\' gate looks it up');

// 🚦 The limits: one list, defaults, bounds, stricter on a test site.
foreach (apiLimitSettings() as $rrSetting => $rrFacts) {
    assertEquals('lower', siteCopySettingStricterKeys()[$rrSetting] ?? '', $rrSetting . ': a test site uses the stricter value');
    assertTrue($rrFacts['default'] >= 1 && $rrFacts['default'] <= $rrFacts['max'], $rrSetting . ': its default is allowed');
}
$rrChild = <<<'CODE'
requireFn('fn_api_auth.php');
function getConfig(string $key, mixed $default = null): mixed { return $GLOBALS['rrStored']; }
$rrOut = [];
foreach (['7', 7, '1000', '0', '-1', '1001', 'abc', '', null, '7.5'] as $rrStored) {
    $rrOut[] = apiLimitSetting('api_rate_limit_refused_key_per_min');
}
echo '@@RESULT@@' . json_encode($rrOut);
CODE;
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'child_php.php';
assertEquals([7, 7, 1000, 10, 10, 10, 10, 10, 10, 10], testRunPhpChild($rrChild, '128M', sys_get_temp_dir())['result'], 'a value outside 1 to the most allowed counts as the default');
