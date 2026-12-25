<?php
/**
 * ==============================================================================
 * 🧪 CueRCode - Whole-feature review of dynamic QR: M1-M3 and the Lows (#209)
 * ==============================================================================
 *
 * Path: tests/test_review_209_findings.php
 *
 *   M1  Go2My.Link's newer refusals are recognised (link limit for one
 *       person, a plan without API access, a paused key, too many wrong
 *       keys, and two more 503s it sends before doing anything).
 *   M2  A scan total Go2My.Link counts only within a window keeps that
 *       window and is shown as "since <day>", never as an all-time total.
 *   M3  No help text says an unanswered link-safety check is let through.
 *   L1  The email job's line says when a stuck code is listed in the email.
 *   L2  "Switch it back on whenever you like" is gone.
 *   L3  A go-live-first link found harmful keeps the verdict "unsafe".
 *   L4  The abuse email says whether the owner was really emailed.
 *   L5  A create refused for the limit is refused before the link-safety check.
 *   L6  A code switched off ON Go2My.Link is not shown as "Working".
 *   L9  The settings intro no longer says the member screens are being built.
 *   L10 The old design file is marked retired.
 *   L11 The destination refusals are in plain words.
 *   L12 "Confirm password" in the admin menu comes back to the same page.
 *
 * The database parts (L5, L7, M2, L6 end to end) are proved by section E of
 * tests/integration/dynamic_qr_review_fixes_real_mysql.php.
 *
 * @package     CueRCode
 * @subpackage  Tests
 * @copyright   2025-2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-30 (#209)
 */

requireFn('fn_dynamic_qr_monitor.php');
requireFn('fn_admin.php');

$rvRepo = dirname(__DIR__) . DIRECTORY_SEPARATOR;

// ==============================================================================
// ✅ M1: the newer refusals
// ==============================================================================
$rvReply = static function (int $rvStatus, string $rvMessage, ?string $rvField = null, int $rvRetry = 0): array {
    return go2mylinkNormaliseReply(['ok' => true, 'status' => $rvStatus, 'retryAfter' => $rvRetry, 'sent' => true,
        'body' => (string) json_encode(['status' => 'error', 'error' => ['code' => $rvStatus, 'message' => $rvMessage, 'field' => $rvField]])]);
};
$rvBare = static function (int $rvStatus, string $rvMessage): array {
    return go2mylinkNormaliseReply(['ok' => true, 'status' => $rvStatus, 'sent' => true,
        'body' => (string) json_encode(['status' => 'error', 'error' => ['code' => $rvStatus, 'message' => $rvMessage]])]);
};
assertEquals('link_limit', go2mylinkResultFromReply($rvReply(403, 'You have reached the Free plan\'s limit of 3 switched-on links of your own. To make room, switch off a link you no longer need.', 'destination_url'), [201], true)['reason'], 'M1: one person\'s link limit (field destination_url) is the link limit');
assertEquals('plan_no_api', go2mylinkResultFromReply($rvReply(403, 'The current plan does not include API access, so API keys cannot be created or used.'), [200], false)['reason'], 'M1: a plan without API access is named');
assertEquals('key_paused', go2mylinkResultFromReply($rvReply(401, 'This API key is paused until the account that owns it sets a new password.'), [200], false)['reason'], 'M1: a key paused for a password reset is named');
assertEquals('key_paused', go2mylinkResultFromReply($rvReply(401, 'This API key is paused until the account that owns it confirms its email address.'), [200], false)['reason'], 'M1: a key paused for an unconfirmed address is named');
assertEquals('auth_failed', go2mylinkResultFromReply($rvReply(401, 'Invalid or expired API key.'), [200], false)['reason'], 'M1: a wrong key is still auth_failed');
$rvBad = go2mylinkResultFromReply($rvReply(429, 'Too many failed authentication attempts from this address. Try again shortly.', null, 30), [200], false);
assertTrue($rvBad['reason'] === 'too_many_bad_keys' && $rvBad['retryAfter'] === 30, 'M1: Go2My.Link\'s wrong-key guard is named, with its wait');
foreach (['We could not check whether the plan includes API access. Please try again shortly.', 'The link was not created: other links were being saved at the same moment. Please try again.'] as $rvBefore) {
    $rvNothing = go2mylinkResultFromReply($rvBare(503, $rvBefore), [201], true);
    assertTrue($rvNothing['reason'] === 'unavailable' && $rvNothing['outcomeUnknown'] === false, 'M1: this 503 comes before Go2My.Link does anything, so a create is known NOT made: ' . substr($rvBefore, 0, 40));
}
assertTrue(go2mylinkResultFromReply($rvBare(503, 'Something else went wrong.'), [201], true)['outcomeUnknown'] === true, 'M1: any other 503 may still hide a change that was made');

// ==============================================================================
// ✅ M2: a windowed total
// ==============================================================================
$rvLink = ['short_code' => 'Ab3dE9x', 'destination_url' => 'https://example.com/', 'is_active' => true, 'click_count' => 40];
assertEquals('', go2mylinkLinkFromData($rvLink)['clickCountSince'], 'M2: no click_count_since: an all-time count');
assertEquals('', go2mylinkLinkFromData($rvLink + ['click_count_since' => null])['clickCountSince'], 'M2: click_count_since null: an all-time count');
assertEquals('2026-11-01 00:00:00', go2mylinkLinkFromData($rvLink + ['click_count_since' => '2026-11-01 00:00:00'])['clickCountSince'], 'M2: a window start is kept');
assertEquals(null, go2mylinkLinkFromData($rvLink + ['click_count_since' => 'last month']), 'M2: a window that cannot be read is not this shape (never read as all-time)');
$rvSince = dynamicQrMemberScanText(['scanTotal' => 40, 'scanTotalAt' => null, 'scanTotalSince' => '2026-11-01 00:00:00']);
assertTrue(str_contains($rvSince, '40 scans since 1 Nov 2026') && !str_contains($rvSince, 'in total'), 'M2: the member sees "40 scans since 1 Nov 2026", not "in total"');
assertContains('40 scans in total', dynamicQrMemberScanText(['scanTotal' => 40, 'scanTotalAt' => null, 'scanTotalSince' => null]), 'M2: an all-time total is still "in total"');

// ==============================================================================
// ✅ M3, L9: help texts
// ==============================================================================
$rvSettings = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_admin_settings.php');
assertFalse(str_contains($rvSettings, 'the destination is let through'), 'M3: the settings help no longer says an unanswered check lets a destination through');
assertContains('it waits in a queue', $rvSettings, 'M3: it says the destination waits');
assertFalse(str_contains((string) file_get_contents($rvRepo . 'PROJECT_STATUS.md'), 'no answer = let through'), 'M3: PROJECT_STATUS no longer says so either');
assertFalse(str_contains($rvSettings, 'are still being built'), 'L9: the dynamic section no longer says the member screens are being built');

// ==============================================================================
// ✅ L1, L2, L4, L6: words
// ==============================================================================
$rvStuck = implode(' ', dynamicQrApplyErasureSwitchOffLines(['ok' => true, 'skipped' => '', 'looked' => 0, 'off' => 0, 'waiting' => 0, 'admin' => 0, 'failed' => 0, 'stuck' => 2]));
assertTrue(str_contains($rvStuck, 'listed in the next daily') && str_contains($rvStuck, '/admin/held-codes/') && !str_contains($rvStuck, 'each is listed'), 'L1: the job says a stuck code is listed in the NEXT email once due an hour, and where held codes are');
$rvRow = ['syncState' => 'active', 'isActive' => 0, 'disabledReason' => 'owner', 'suspendedAt' => null, 'redirectUUID' => '0b7c4f8e-1a2b-4c3d-8e9f-0a1b2c3d4e5f', 'shortCode' => 'Ab3dE9x',
          'destinationURL' => 'https://example.com/', 'previousDestinationURL' => null, 'destinationUpdatedAt' => null, 'createdAt' => '2026-11-30 10:00:00', 'updatedAt' => '2026-11-30 10:00:00'];
$rvOff = dynamicQrMemberStateFacts($rvRow, 'We act within one working day.', 'abuse@cuercode.net');
assertTrue($rvOff['state'] === 'switched_off' && !str_contains($rvOff['explanation'], 'whenever you like') && str_contains($rvOff['explanation'], 'checked for safety first'), 'L2: switching back on is described honestly');
$rvRow['redirectID'] = 8;
$rvPlain  = static function (array $lines): string {
    return implode(' ', array_filter($lines, 'is_string'));
};
$rvNotice = dynamicQrSuspensionNotices($rvRow + ['ownerUserID' => 7], 'https://QRmy.Link/Ab3dE9x', 'Reports.', 'automatically', 'Promise.', 'abuse@cuercode.net', [], false);
assertTrue(str_contains($rvPlain($rvNotice['abuse']['lines']), 'owner was NOT emailed') && !str_contains($rvPlain($rvNotice['abuse']['lines']), 'has been told'), 'L4: when the owner was not emailed, the abuse email says so');
assertContains('owner has been emailed', $rvPlain(dynamicQrSuspensionNotices($rvRow + ['ownerUserID' => 7], 'https://QRmy.Link/Ab3dE9x', 'Reports.', 'automatically', 'Promise.', 'abuse@cuercode.net')['abuse']['lines']), 'L4: ...and says it when they were');
$rvStopped = dynamicQrMemberStateFacts(array_merge($rvRow, ['isActive' => 1, 'disabledReason' => null, 'monitorDifference' => 'switched_off']), 'P.', 'abuse@cuercode.net');
assertTrue($rvStopped['state'] === 'stopped_by_link_service' && $rvStopped['label'] === 'Not working just now', 'L6: a code switched off on Go2My.Link is "Not working just now", not "Working"');
assertEquals('active', dynamicQrMemberStateFacts(array_merge($rvRow, ['isActive' => 1, 'disabledReason' => null, 'monitorDifference' => null]), 'P.', 'abuse@cuercode.net')['state'], 'L6: with no difference it is working');

// ==============================================================================
// ✅ L3, L5: source checks
// ==============================================================================
$rvChecks = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_link_checks.php');
$rvHarmful = substr($rvChecks, (int) strpos($rvChecks, 'function linkCheckLiveEntryFoundHarmful('), 2000);
assertTrue(strpos($rvHarmful, "dynamicQrNoteSafety(\$redirectId, 'unsafe', \$destination);") !== false && strpos($rvHarmful, "dynamicQrNoteSafety(\$redirectId, 'unsafe', \$destination);") < strpos($rvHarmful, 'dynamicQrSuspend('), 'L3: the verdict is noted "unsafe" before the suspension');
$rvApi = (string) file_get_contents(CUERCODE_FUNCTIONS_DIR . 'fn_api_redirects.php');
$rvCreate = substr($rvApi, (int) strpos($rvApi, 'function createDynamicRedirectForOwner('), 6000);
assertTrue(strpos($rvCreate, 'dynamicQrLimitPreCheck($ownerUserId)') !== false && strpos($rvCreate, 'dynamicQrLimitPreCheck($ownerUserId)') < strpos($rvCreate, 'dynamicQrCheckDestinationSafety('), 'L5: the limit is checked before the link-safety check');

// ==============================================================================
// ✅ L10, L11, L12
// ==============================================================================
assertTrue(str_starts_with((string) file_get_contents($rvRepo . '.dev-team' . DIRECTORY_SEPARATOR . 'dynamic_dualfn_design.md'), '> **RETIRED'), 'L10: the old design file is marked retired');
$rvPlain = ['ftp://example.com/x' => 'Only web addresses starting with https://', 'https://user:pass@example.com/' => 'user name or password', 'https://10.0.0.1/' => 'private or reserved network address', 'example' => 'not a full web address'];
foreach ($rvPlain as $rvUrl => $rvWords) {
    $rvCheck = validateRedirectDestination($rvUrl);
    assertTrue($rvCheck['valid'] === false && str_contains((string) $rvCheck['error'], $rvWords), 'L11: ' . $rvUrl . ' is refused in plain words: ' . $rvWords);
}
$rvRefusals = implode(' ', array_map(static function (string $rvUrl): string {
    return (string) validateRedirectDestination($rvUrl)['error'];
}, ['ftp://example.com/x', 'https://user:pass@example.com/', 'https://10.0.0.1/', 'example', 'https://[::1]/', '']));
foreach (['scheme', 'credentials', 'loopback', 'link-local', 'non-ASCII', 'well-formed', 'parsed', 'redirect layer', 'URL'] as $rvJargon) {
    assertFalse(str_contains($rvRefusals, $rvJargon), 'L11: no "' . $rvJargon . '" in the refusals');
}
$_SERVER['REQUEST_URI'] = '/admin/abuse/?page=2';
$adminActive = 'abuse';
ob_start();
include CUERCODE_INCLUDES_DIR . 'admin_nav.php';
$rvNav = (string) ob_get_clean();
assertContains('href="/admin/reauth/?next=%2Fadmin%2Fabuse%2F"', $rvNav, 'L12: "Confirm password" brings the admin back to the page they were on');
