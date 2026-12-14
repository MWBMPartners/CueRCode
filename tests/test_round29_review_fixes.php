<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Round-twenty-nine check findings (#210)
 * ==============================================================================
 *
 * Path: tests/test_round29_review_fixes.php
 *
 * WHAT THIS PROVES (plain English):
 *
 *   H1  The API router takes its route from the address's PATH, the same
 *       reading the test-site gate judges, never from the query text (where
 *       "?route=generate" used to win over the path "/api/v1/auth/login").
 *   M1  Google or Microsoft sign-in on any copy but live never makes a new
 *       account; signing in to an existing one is unchanged.
 *   L1  A test site with no human-check keys of its own does not run its
 *       forms unchecked: sign-in for Global Admins only, the rest refused.
 *   L3  The gate refuses API calls in the API's usual reply shape.
 *   M3  (tests/test_site_copy_upgrades.php) the add-only upgrade check.
 *   M2  (tests/test_test_site_lock.php) an unsure test folder stays closed.
 *
 *   Real Apache with PHP proves H1 and M2 end to end:
 *   tools/deploy/test-sftp-deploy.sh, section G. NO DATABASE IS OPENED.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-12-01 (#210 round 29)
 */

requireFn('fn_site_copy_values.php');
requireFn('fn_human_check.php');

// ==============================================================================
// H1 One reading of the route, from the path only
// ==============================================================================
$r29Routes = [
    '/api/v1/generate'                              => 'generate',
    '/api/v1/auth/login?route=generate'             => 'auth/login',
    '/api/v1//auth/login?route=generate'            => 'auth/login',
    '/api/v1/auth/logout?route=generate&x=1'        => 'auth/logout',
    '/api/v1/download/abc-123'                      => 'download/abc-123',
    '/api/v1/'                                      => '',
    '/api/v1/index.php?route=generate'              => '',
    '/api/v1/%61uth/login'                          => 'auth/login',
];
foreach ($r29Routes as $r29Uri => $r29Route) {
    assertEquals($r29Route, apiRouteFromRequestUri($r29Uri), 'H1: ' . $r29Uri . ' is the route "' . $r29Route . '"');
}
assertTrue(apiRouteFromRequestUri('/api/v1/auth/../generate') === null, 'H1: a ".." part cannot be trusted (400)');
assertTrue(apiRouteFromRequestUri('/api/v1/auth/%2e%2e/generate') === null, 'H1: ...nor an encoded one');
foreach (array_keys($r29Routes) as $r29Uri) {
    $r29Decision = siteCopyTesterGateDecision('alpha', $r29Uri, null);
    $r29Open     = in_array(apiRouteFromRequestUri($r29Uri), ['auth/login', 'auth/logout'], true);
    assertEquals($r29Open, $r29Decision['allow'], 'H1: the gate and the router agree on ' . $r29Uri);
}
$r29Router = (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php');
assertContains('$route = apiRouteFromRequestUri($_SERVER[\'REQUEST_URI\']);', $r29Router, 'H1: the router reads the route from the path');
assertFalse(str_contains($r29Router, '$_GET[\'route\']'), 'H1: the router never reads ?route=');
assertContains("'\$route = apiRouteFromRequestUri('", (string) file_get_contents(CUERCODE_TEST_REPO_ROOT . 'tools' . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'sftp-deploy.sh'), 'H1: the upload opens a test site only to a program with this fix');

// ==============================================================================
// M1 No new accounts by Google or Microsoft sign-in off live
// ==============================================================================
$r29Oauth   = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_oauth.php');
$r29Refuse  = strpos($r29Oauth, "'errorCode' => 'TEST_SITE_NO_NEW_ACCOUNTS'");
$r29Insert  = strpos($r29Oauth, "'INSERT INTO `tblUsers`");
$r29Create  = strpos($r29Oauth, "case 'create_new':");
assertTrue($r29Refuse !== false && $r29Insert !== false && $r29Create !== false && $r29Create < $r29Refuse && $r29Refuse < $r29Insert, 'M1: a new account is refused on any copy but live, before the account is made');
assertContains("if (\$oauthCopy !== 'live') {", $r29Oauth, 'M1: only live makes one (a test site and an unsure copy do not)');

// ==============================================================================
// L1 A test site without its own human-check keys
// ==============================================================================
assertTrue(humanCheckTestSiteWithoutKeys('auto', 'alpha'), 'L1: alpha with the check on but no keys of its own is caught');
assertFalse(humanCheckTestSiteWithoutKeys('none', 'beta'), 'L1: switched off everywhere ("none") is left alone');
assertFalse(humanCheckTestSiteWithoutKeys('auto', 'live'), 'L1: live is unchanged');
assertEquals('', humanCheckAdminOnlyRefusal(['ok' => true, 'reason' => 'off'], 'anyone@example.invalid'), 'L1: an ordinary result never limits sign-in');
$r29NoKeys = humanCheckResult('test_site_no_keys', '');
assertTrue($r29NoKeys['ok'] === false && $r29NoKeys['errorCode'] === 'HUMAN_CHECK_UNAVAILABLE', 'L1: every other protected form is refused there');
$r29Human = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_human_check.php');
assertContains("\$adminOnly['adminOnly'] = true;", $r29Human, 'L1: sign-in is let through for Global Admins only');
assertContains('humanCheckAdminOnlyRefusal($humanCheck, $postedEmail)', (string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'login' . DIRECTORY_SEPARATOR . 'index.php'), 'L1: the sign-in page asks before any password is tried');
assertContains('humanCheckAdminOnlyRefusal($humanCheck, (string) $email)', (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_accounts.php'), 'L1: so does the API sign-in');

// ==============================================================================
// L3 The gate's API refusal in the usual shape
// ==============================================================================
$r29Accounts = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_site_copy_accounts.php');
assertContains("echo json_encode(['success' => false, 'message' => \$reason, 'data' => new \\stdClass(), 'error_code' => \$errorCode]", $r29Accounts, 'L3: success, message, data and error_code, as errorResponse() writes them');
$r29Spec = json_decode((string) file_get_contents(CUERCODE_SITE_ROOT . 'public_html' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'openapi.json'), true);
$r29Codes = $r29Spec['components']['schemas']['ErrorResponse']['x-error-codes'] ?? [];
foreach (['TEST_SITE_TESTERS_ONLY', 'TEST_SITE_CLOSED', 'BAD_REQUEST'] as $r29Code) {
    assertTrue(in_array($r29Code, $r29Codes, true), 'L3: openapi.json documents ' . $r29Code);
}
